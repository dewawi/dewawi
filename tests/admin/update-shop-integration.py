"""Real default update UI -> registered feature catalog -> existing checkout/ERP fixtures."""
import json
import runpy
import shutil
import subprocess
import sys
import time
from pathlib import Path


def run(c):
    check, sql, request, source, work = [c[k] for k in ['check', 'sql', 'request', 'source', 'work']]
    Forms = runpy.run_path(str(c['ROOT']/'tests/admin/update-hosting.py'))['Forms']
    start = c['checks']
    shutil.copyfile(c['ROOT']/'tools/update-hosting.php', source/'tools/update-hosting.php')
    c['new_case'](full=True, baseline=False)
    database = c['database']
    sql('SET GLOBAL read_only=0')
    sql('GRANT ALL ON '+database+'.* TO executor@localhost')
    config = '[production]\nsystemUpdates.mode=database\nresources.db.adapter=Pdo_Mysql\n'
    values = {'host': 'localhost', 'unix_socket': str(work/'mysql.sock'), 'username': 'executor',
              'password': 'private-worker-secret', 'dbname': database, 'charset': 'utf8mb4'}
    config += ''.join('resources.db.params.'+k+'="'+v+'"\n' for k, v in values.items())
    for name in ['database.ini', 'operator.ini']:
        path = source/'configs'/name
        path.write_text(config)
        path.chmod(0o600)
    c['browser'] = c['client']()

    def fields(action, query=''):
        status, body, _ = request('/admin/updates/index'+query)
        check(status == 200, 'Overview failed: '+body[-1500:])
        forms = Forms(body).forms
        check(action in forms, 'Missing '+action+' form')
        return forms[action]

    def post(action, data=None, expected=302):
        status, body, _ = request('/admin/updates/'+action, fields(action) if data is None else data)
        check(status == expected, action+' failed: '+str(status)+' '+body[-1500:])

    def evidence():
        return dict(fields('run'), confirm='1', writers='1', backup='synthetic backup reference',
                    restore='synthetic restore drill', historical='1', historical_reference='synthetic baseline verification')

    before = sql('SHOW TABLES', database)
    fields('check'); fields('check')
    check(sql('SHOW TABLES', database) == before, 'GET set up update infrastructure or history')
    for role in ['guest', 'reader', 'inactive', 'deleted', 'mismatch']:
        for action in ['index', 'check', 'prepare', 'run']:
            check(request('/admin/updates/'+action+'?role='+role+'&direct=1', None if action == 'index' else {})[0] == 403,
                  'Unauthorized shared update entry: '+role+'/'+action)
    post('check', dict(fields('check'), csrf='invalid'), 403)
    check(sql('SHOW TABLES', database) == before, 'CSRF failure mutated schema')
    post('check')
    check(sql('SHOW TABLES', database) == before, 'Read-only check mutated schema')
    post('prepare')
    check(request('/ordinary-write')[0] == 503, 'Baseline preparation did not fence writes')
    post('run', dict(evidence(), historical='0'), 409)
    post('run', evidence())
    check(sql('SELECT migration_id FROM dewawi_schema_migration', database) == 'baseline/1.1.8', 'Baseline ran feature SQL')
    check(request('/ordinary-write')[0] == 200, 'Baseline completion did not release writes')
    sql('DELETE FROM tenant_fixture WHERE id=99', database)
    registry = c['registry']
    catalog = json.loads(registry.read_text())
    ids = [t['from']+'-'+t['to']+'/'+m['file'] for t in catalog['transitions'] for m in t['migrations']]
    for migration in ids:
        post('prepare')
        data = evidence()
        check(migration in request('/admin/updates/index')[1], 'Registered next migration not shown: '+migration)
        check(request('/ordinary-write')[0] == 503, 'Feature preparation did not fence writes')
        check(request('/admin/updates/run?role=reader&direct=1', data)[0] == 403, 'Revoked role ran migration')
        post('run', dict(data, csrf='invalid'), 403)
        if migration.endswith('005-email-suppression.sql'):
            post('run', data, 409)
            cli = ['php', str(source/'tools/update-hosting.php'), '--config='+str(source/'configs/database.ini'), '--environment=production', '--command=execute', '--request='+data['job']]
            result = subprocess.run(cli, capture_output=True, text=True)
            check(result.returncode == 0, 'Supervised suppression execution failed: '+result.stderr)
        else:
            post('run', data)
        check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id='"+migration+"'", database) == 'completed', 'Missing completion: '+migration)
        post('run', data, 409 if migration.endswith('005-email-suppression.sql') else 403)
        check(request('/ordinary-write')[0] == 200, 'Feature completion did not release writes')
        sql('DELETE FROM tenant_fixture WHERE id=99', database)
    history = sql('SELECT migration_id,checksum,status,statement_number,completed_at FROM dewawi_schema_migration ORDER BY migration_id', database)
    post('check'); post('check')
    check(sql('SELECT migration_id,checksum,status,statement_number,completed_at FROM dewawi_schema_migration ORDER BY migration_id', database) == history, 'Current check replayed or changed history')
    check(sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id='maintenance'", database) == '0', 'Successful catalog left maintenance')

    # Reuse the same upgraded database, without importing the development schema.
    for name in ['shop-orders-db.php', 'shop-checkout-shipping-db.php', 'shop-checkout-tax-db.php']:
        subprocess.run(['php', str(c['ROOT']/'tests/security'/name), str(work/'mysql.sock'), database], check=True)
    check(sql('SELECT migration_id,checksum,status,statement_number,completed_at FROM dewawi_schema_migration ORDER BY migration_id', database) == history, 'Shop flow mutated migration history')

    # Keep the successful installation intact; interruption has its own disposable case.
    (source/'configs/database.ini').unlink()
    (source/'configs/operator.ini').write_text('[production]\nsystemUpdates.mode=worker\n')
    c['new_case']('CREATE TABLE integration_before_stop (id int); INSERT INTO integration_before_stop SELECT SLEEP(20); CREATE TABLE integration_after_stop (id int);')
    previous = database; database = c['database']
    sql('SET GLOBAL read_only=0; GRANT ALL ON '+database+'.* TO executor@localhost')
    for name in ['database.ini', 'operator.ini']:
        (source/'configs'/name).write_text(config.replace('dbname="'+previous+'"', 'dbname="'+database+'"'))
    post('prepare'); data = evidence(); post('run', data, 409)
    command = ['php', str(source/'tools/update-hosting.php'), '--config='+str(source/'configs/database.ini'), '--environment=production', '--command=execute', '--request='+data['job']]
    process = subprocess.Popen(command, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    try:
        for _ in range(150):
            if sql("SELECT statement_number FROM dewawi_schema_migration WHERE status='started'", database) == '2': break
            time.sleep(.03)
        else: raise AssertionError('No durable interruption marker')
    finally:
        process.kill(); process.wait(timeout=10)
        for row in sql('SHOW PROCESSLIST').splitlines():
            cells = row.split('\t')
            if len(cells) > 7 and cells[1] == 'executor' and cells[7].startswith('INSERT INTO integration_before_stop'): sql('KILL '+cells[0])
    check(request('/ordinary-write')[0] == 503, 'Interrupted update released writes')
    post('run', data, 409); post('cancel', {'csrf': data['csrf']}, 409)
    check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'", database) == 'started', 'Interrupted history hidden or retried')
    check(not sql("SHOW TABLES LIKE 'integration_after_stop'", database), 'Interrupted migration resumed')
    print('PASS: '+str(c['checks']-start)+' shared update/shop integration checks plus existing checkout, shipping and tax/ERP regressions')


if __name__ == '__main__':
    raise SystemExit(subprocess.call([sys.executable, '-B', str(Path(__file__).with_name('update-worker.py')), '--shop-integration']))
