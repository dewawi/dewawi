"""Real default update UI -> registered feature catalog -> existing checkout/ERP fixtures."""
import json
import re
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

    seen = {}

    def token():
        # The status reload form is only shown where useful; any update form of this session carries its token.
        status, body, _ = request('/admin/updates/index')
        found = re.search(r'name="csrf" value="([0-9a-f]+)"', body)
        if found: seen['csrf'] = found[1]
        return {'csrf': seen['csrf']}

    def post(action, data=None, expected=302):
        status, body, _ = request('/admin/updates/'+action, (token() if action == 'check' else fields(action)) if data is None else data)
        check(status == expected, action+' failed: '+str(status)+' '+body[-1500:])

    def evidence():
        return dict(fields('run'), confirm='1', writers='1', backup='synthetic backup reference',
                    restore='synthetic restore drill', historical='1', historical_reference='synthetic baseline verification')

    before = sql('SHOW TABLES', database)
    fields('prepare'); fields('prepare')
    check(sql('SHOW TABLES', database) == before, 'GET set up update infrastructure or history')
    for role in ['guest', 'reader', 'inactive', 'deleted', 'mismatch']:
        for action in ['index', 'check', 'prepare', 'run']:
            check(request('/admin/updates/'+action+'?role='+role+'&direct=1', None if action == 'index' else {})[0] == 403,
                  'Unauthorized shared update entry: '+role+'/'+action)
    post('check', dict(fields('prepare'), csrf='invalid'), 403)
    check(sql('SHOW TABLES', database) == before, 'CSRF failure mutated schema')
    post('check')
    check(sql('SHOW TABLES', database) == before, 'Read-only check mutated schema')
    post('prepare')
    check(request('/ordinary-write')[0] == 200, 'Baseline preparation paused the application')
    sql('DELETE FROM tenant_fixture WHERE id=99', database)
    # Database mode asks for no historical attestation and stores none (tools/updates/DATABASE.md).
    baseline = dict(evidence(), historical='0'); post('run', baseline)
    # Outside the verified browser branches (tools/updates/DATABASE.md) the baseline is registered through the approved command.
    version = sql('SELECT VERSION()'); release = tuple(map(int, version.split('-')[0].split('.')))
    if not (release[:2] == (10, 5) and release[2] >= 29 or release[:2] == (10, 11) and release[2] >= 14):
        check(not sql("SHOW TABLES LIKE 'dewawi_schema_migration'", database) or sql('SELECT COUNT(*) FROM dewawi_schema_migration', database) == '0', 'Baseline ran over HTTP on '+version)
        result = subprocess.run(['php', str(source/'tools/update-hosting.php'), '--config='+str(source/'configs/database.ini'), '--environment=production', '--command=execute', '--request='+baseline['job']], capture_output=True, text=True)
        check(result.returncode == 0, 'Supervised baseline registration failed: '+result.stdout+result.stderr)
    check(sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id LIKE 'approval:%' AND (JSON_EXISTS(payload,'$.historical') OR JSON_EXISTS(payload,'$.historical_reference'))", database) == '0', 'Database mode stored historical claims')
    check(sql('SELECT migration_id FROM dewawi_schema_migration', database) == 'baseline/1.1.8', 'Baseline ran feature SQL')
    check(request('/ordinary-write')[0] == 200, 'Baseline completion did not release writes')
    sql('DELETE FROM tenant_fixture WHERE id=99', database)
    registry = c['registry']
    catalog = json.loads(registry.read_text())
    ids = [t['from']+'-'+t['to']+'/'+m['file'] for t in catalog['transitions'] for m in t['migrations']]
    # One approval binds the complete catalog; FK/index/DML steps use the approved CLI command.
    post('prepare')
    data = evidence()
    overview = request('/admin/updates/index')[1]
    for migration in ids: check(migration in overview, 'Registered pending migration not shown: '+migration)
    check(request('/ordinary-write')[0] == 200, 'Feature preparation paused the application')
    sql('DELETE FROM tenant_fixture WHERE id=99', database)
    check(request('/admin/updates/run?role=reader&direct=1', data)[0] == 403, 'Revoked role ran migration')
    post('run', dict(data, csrf='invalid'), 403)
    post('run', data)
    check(sql("SELECT COUNT(*) FROM dewawi_schema_migration", database) == '1', 'Ineligible plan executed SQL over HTTP')
    cli = ['php', str(source/'tools/update-hosting.php'), '--config='+str(source/'configs/database.ini'), '--environment=production', '--command=execute', '--request='+data['job']]
    result = subprocess.run(cli, capture_output=True, text=True)
    check(result.returncode == 0, 'Supervised catalog execution failed: '+result.stdout+result.stderr)
    for migration in ids:
        check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id='"+migration+"'", database) == 'completed', 'Missing completion: '+migration)
    check(subprocess.run(cli, capture_output=True, text=True).returncode != 0, 'Completed approval executed twice')
    # 038 leaves nobody operator: maintenance stays until the server operator designates one.
    check(request('/ordinary-write')[0] == 503, 'Maintenance ended without a designated operator')
    sql('UPDATE user SET systemoperator=1 WHERE id=42', database)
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
    post('prepare'); data = evidence(); post('run', data)
    check(not sql("SHOW TABLES LIKE 'integration_before_stop'", database), 'Ineligible DML plan executed over HTTP')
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
