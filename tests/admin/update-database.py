"""M2G: real MariaDB state, controller, maintenance and M1, without private files."""
import concurrent.futures
import html
import hashlib
import json
import re
import runpy
import shutil
import subprocess
import sys
import tempfile
import time
from pathlib import Path


def run(c):
    check, sql, request, source, work = [c[k] for k in ['check', 'sql', 'request', 'source', 'work']]
    Forms = runpy.run_path(str(c['ROOT']/'tests/admin/update-hosting.py'))['Forms']
    start = c['checks']
    config = source/'configs/database.ini'
    shutil.copyfile(c['ROOT']/'tools/update-hosting.php', source/'tools/update-hosting.php')
    sql("CREATE USER dbupdates@localhost IDENTIFIED BY 'db-test'; CREATE USER dbread@localhost IDENTIFIED BY 'db-test'; CREATE USER dbcreate@localhost IDENTIFIED BY 'db-test'; CREATE USER dbexact@localhost IDENTIFIED BY 'db-test'")

    def configure(user='dbupdates', extra=''):
        text = '[production]\nsystemUpdates.mode=database\nsystemUpdates.phpCliPath="'+shutil.which('php')+'"\nresources.db.adapter=Pdo_Mysql\n'
        values = {'host':'localhost', 'unix_socket':str(work/'mysql.sock'), 'username':user, 'password':'db-test', 'dbname':c['database'], 'charset':'utf8mb4'}
        text += ''.join('resources.db.params.'+k+'="'+v+'"\n' for k,v in values.items()) + extra
        for p in [config, source/'configs/operator.ini']: p.write_text(text); p.chmod(0o600)

    def fresh(content='CREATE TABLE db_marker (id int PRIMARY KEY);', full=False, baseline=True):
        if config.exists(): config.unlink()
        (source/'configs/operator.ini').write_text('[production]\nsystemUpdates.mode=worker\n')
        c['new_case'](content, full=full, baseline=baseline)
        sql('SET GLOBAL read_only=0; GRANT ALL ON '+c['database']+'.* TO dbupdates@localhost; GRANT SELECT ON '+c['database']+'.* TO dbread@localhost; GRANT SELECT,CREATE ON '+c['database']+'.* TO dbcreate@localhost')
        configure(); c['browser'] = c['client']()

    tokens = {}

    def get(query='', agent=None):
        status, body, _ = request('/admin/updates/index'+query, agent=agent)
        check(status == 200 and 'UPDATES_' not in body, 'Database overview failed: '+str(status)+' '+body[-1200:])
        seen = re.search(r'name="csrf" value="([0-9a-f]+)"', body)
        if seen: tokens[id(agent or c['browser'])] = seen[1]
        return body

    def fields(action, query='', agent=None):
        body = get(query, agent); forms = Forms(body).forms
        check(action in forms, 'Missing '+action+' form: '+body[-2000:])
        return forms[action]

    def token(query='', agent=None):
        # The status reload form only appears where a manual reload is useful; any update form carries the session token.
        # Without any open action the page shows no form; the session token stays valid.
        get(query, agent); return {'csrf': tokens[id(agent or c['browser'])]}

    def post(action, data=None, expected=302, query='', agent=None):
        if data is None: data = token(query, agent) if action == 'check' else fields(action, query, agent)
        status, body, _ = request('/admin/updates/'+action+query, data, agent)
        # The refusal the page names comes first: the end of the body is only the step list of a long plan.
        refusal = ' | '.join(html.unescape(re.sub(r'<[^>]+>', '', m)).strip() for m in re.findall(r'role="alert"[^>]*>(.*?)</(?:p|div)>', body, re.S))
        check(status == expected, action+' returned '+str(status)+' instead of '+str(expected)+' ('+(refusal or 'no refusal shown')+'): '+body[-1800:]+'\nServer log: '+(work/'http.log').read_text()[-3000:])
        return data

    def evidence():
        data = fields('run'); data.update(confirm='1', writers='1', backup='', restore='')
        return data

    def cli_args(data):
        return ['php',str(source/'tools/update-hosting.php'),'--config='+str(config),'--environment=production','--command=execute','--request='+data['job']]

    def writable():
        # Ordinary request that writes; the fixture row is removed again so later probes stay comparable.
        status = request('/ordinary-write')[0]
        sql('DELETE FROM tenant_fixture WHERE id=99', c['database'])
        return status == 200

    def paused():
        return sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id='maintenance'", c['database']) == '1'

    def assert_state(expected):
        check('data-update-state="'+expected+'"' in get(), 'Expected durable request status '+expected)

    def designate():
        # After 038 the server operator designates an operator (docs/operators.md); before 038 the column does not exist.
        if sql("SHOW COLUMNS FROM user LIKE 'systemoperator'", c['database']): sql('UPDATE user SET systemoperator=1 WHERE id=42', c['database'])

    def technical(data, operator=True):
        post('run', data)
        assert_state('approved')
        body = get()
        check('id="update-command"' in body, 'Approved command missing')
        command = html.unescape(re.search(r'<textarea[^>]*id="update-command"[^>]*>(.*?)</textarea>', body, re.S)[1])
        import shlex
        args = shlex.split(command)
        check(args[1:] == cli_args(data)[1:] and Path(args[0]).resolve() == Path(shutil.which('php')).resolve(), 'Command does not match trusted installation')
        result = subprocess.run(args, capture_output=True, text=True)
        check(result.returncode == 0 and 'completed and verified' in result.stdout, 'Technical execution failed: '+result.stderr)
        if operator: designate()
        assert_state('completed')
        return result

    if '--patch-only' in sys.argv:
        runpy.run_path(str(c['ROOT']/'tests/admin/update-patch.py'))['run'](c, locals())
        return
    if '--operator-tool-only' in sys.argv:
        runpy.run_path(str(c['ROOT']/'tests/admin/update-operator-tool.py'))['run'](c, locals())
        return
    mode=subprocess.check_output(['php','-r','require $argv[1]."/library/DEEC/UpdateMaintenance.php"; echo DEEC_UpdateMaintenance::mode([]);',str(source)],text=True)
    check(mode=='database','Unconfigured installation does not select database storage')
    orphan_base=work/'orphan-reports'; orphan_base.mkdir()
    orphan=(orphan_base/('dewawi-updates-'+hashlib.sha256(str(source).encode()).hexdigest()[:32])); orphan.mkdir()
    probe='require $argv[1]."/library/DEEC/UpdateMaintenance.php";putenv("DEWAWI_GOBD_REPORT_DIR=".$argv[2]);try{DEEC_UpdateMaintenance::enter(["mode"=>"database"],false,$argv[1]);}catch(Throwable $e){echo $e->getMessage();}'
    check(subprocess.check_output(['php','-r',probe,str(source),str(orphan_base)],text=True)=='storage_conflict','Orphaned legacy state bypasses early fence')
    fresh()
    for _ in range(2): get()
    check(sql("SHOW TABLES LIKE 'dewawi_system_update'", c['database']) == '', 'GET creates database state')
    # The page itself must not ask for a password; global client messages may mention one.
    check(not re.search(r'<input[^>]+type="password"|name="password"', get()), 'Password requested')
    for user in ['dbupdates', 'dbread']:
        configure(user); post('check')
        sql('DELETE FROM tenant_fixture WHERE id=99', c['database'])
        check(not sql("SHOW TABLES LIKE 'dewawi_system_update'", c['database']), 'Read-only check creates update state')
        check(request('/ordinary-write')[0] == 200, 'Read-only check activates maintenance')
    sql('DELETE FROM tenant_fixture WHERE id=99', c['database'])
    configure()
    for role in ['reader','guest','inactive','deleted','mismatch']:
        for action in ['index','check','prepare','run','cancel','smtp']:
            status = request('/admin/updates/'+action+'?role='+role+'&direct=1', None if action=='index' else {})[0]
            check(status == 403, 'Unauthorized database action '+role+' '+action)
    for tenant in [7,8,9]: get('?tenant='+str(tenant))
    invalid = fields('prepare'); invalid['csrf']='forged'; post('prepare', invalid, 403)
    check(sql("SHOW TABLES LIKE 'dewawi_system_update'", c['database']) == '', 'Invalid CSRF creates state')
    post('prepare'); data=evidence()
    check(writable() and not paused(), 'Preparation paused the application')
    check(subprocess.run(cli_args(data),capture_output=True,text=True).returncode != 0, 'CLI without stored approval executed SQL')
    check(sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id LIKE 'accepted:%' OR id LIKE 'approval:%'",c['database'])=='0', 'Unapproved CLI invented acceptance or approval')
    for key in ['confirm', 'writers']:
        missing = {k:v for k,v in data.items() if k != key}; post('run',missing,403)
        post('run',dict(data,**{key:'0'}),409)
    for bad in [dict(data,backup='x'*161),dict(data,restore='invalid;reference')]: post('run',bad,409)
    bad = dict(data); del bad['backup']; bad['backup[]'] = 'not a scalar'; post('run',bad,409)
    check(not sql("SHOW TABLES LIKE 'db_marker'", c['database']), 'Missing approval/write pause or invalid optional reference permits SQL')
    other = c['client'](); otherdata=fields('prepare',agent=other); post('run',dict(data,csrf=otherdata['csrf']),403,agent=other)
    # Browser execution is limited to the verified 10.5.29+/10.11.14+ branches (tools/updates/DATABASE.md); other supported
    # servers must route the same plan to the terminal, which completes it. The browser checks below need such a branch.
    version = sql('SELECT VERSION()'); release = tuple(map(int, version.split('-')[0].split('.')))
    if not (release[:2] == (10, 5) and release[2] >= 29 or release[:2] == (10, 11) and release[2] >= 14):
        reason = re.search(r"'UPDATES_DB_REASON_SERVER' => '([^']*)'", (source/'languages/de_DE/admin/updates.php').read_text())[1]
        body = html.unescape(get())
        check('<p><strong>Ausführung im Browser</strong></p>' not in body and reason in body, 'Server '+version+' not routed to the terminal')
        technical(data)
        check(sql("SHOW TABLES LIKE 'db_marker'",c['database'])=='db_marker' and writable(), 'Terminal route on '+version+' incomplete')
        print('SKIP: browser execution on MariaDB '+version+' (only 10.5.29+/10.11.14+); terminal route verified')
        return
    saved = fields('cancel'); post('run',data)
    check(sql("SHOW TABLES LIKE 'db_marker'",c['database'])=='db_marker','Catalog SQL not executed')
    check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'",c['database'])=='completed','M1 completion absent')
    post('run',data,403)
    check(request('/ordinary-write')[0]==200,'Successful migration leaves maintenance')
    identity=sql("SELECT payload FROM dewawi_system_update WHERE id='control'",c['database'])
    body = get(); check(not re.search(r'action="[^"]*/prepare"', body) and 'data-update-head="current"' in body, 'Nothing pending still offers preparation')
    post('prepare', token()); check(sql("SELECT payload FROM dewawi_system_update WHERE id='control'",c['database'])==identity,'Check resets identity')
    check(not (source/'configs/update-storage.json').exists(), 'Database mode writes private locator')

    fresh(full=True,baseline=False); get(); post('prepare')
    check(not sql("SHOW TABLES LIKE 'dewawi_schema_migration'",c['database']),'Inspection registers schema')
    data=evidence(); del data['backup']; del data['restore']
    check('historical' not in data and 'historical_reference' not in data, 'Retired historical controls still submitted')
    for key in ['confirm', 'writers']:
        post('run',{k:v for k,v in data.items() if k != key},403)
        post('run',dict(data,**{key:'0'}),409)
    check(not sql("SHOW TABLES LIKE 'dewawi_schema_migration'",c['database']), 'Missing baseline approval or write pause created history')
    post('run',data)
    approval=json.loads(sql("SELECT payload FROM dewawi_system_update WHERE id='approval:"+data['job']+"'",c['database']))
    check(approval['backup'] is None and approval['restore'] is None, 'Omitted references fabricated backup/restore evidence')
    check('historical' not in approval and 'historical_reference' not in approval, 'Schema registration invented historical claims')
    assert_state('completed')
    check('id="updates-baseline-notice"' in get(), 'Schema-only notice disappeared after baseline registration')
    check(sql('SELECT migration_id FROM dewawi_schema_migration',c['database'])=='baseline/1.1.8','Registration ran feature SQL')
    post('prepare'); check('shop-shipping.sql' in get(),'Shipping is not next after registration'); post('cancel')

    # CLI baseline registration needs neither historical fields nor backup notes.
    fresh(full=True,baseline=False); post('prepare',query='?limit=10'); data=evidence()
    technical(data)
    approval_before=sql("SELECT payload FROM dewawi_system_update WHERE id='approval:"+data['job']+"'",c['database'])
    check(json.loads(approval_before)['backup'] is None and json.loads(approval_before)['restore'] is None, 'Empty CLI references treated as evidence')
    check(sql('SELECT migration_id FROM dewawi_schema_migration',c['database'])=='baseline/1.1.8','CLI baseline ran feature SQL')
    check('historical' not in json.loads(approval_before) and 'historical_reference' not in json.loads(approval_before), 'CLI inferred historical attestations')

    # Stored legacy attestations and independent references are retained verbatim.
    fresh(full=True,baseline=False); post('prepare',query='?limit=10'); data=evidence(); post('run',data)
    sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.historical','1','$.historical_reference','independent operating record 118') WHERE id='approval:"+data['job']+"'",c['database'])
    legacy=sql("SELECT payload FROM dewawi_system_update WHERE id='approval:"+data['job']+"'",c['database'])
    get()
    check(sql("SELECT payload FROM dewawi_system_update WHERE id='approval:"+data['job']+"'",c['database'])==legacy, 'Inspection rewrote legacy historical attestation')
    result=subprocess.run(cli_args(data),capture_output=True,text=True)
    check(result.returncode==0, 'Legacy baseline approval no longer executes: '+result.stderr)
    assert_state('completed')
    history=sql('SELECT * FROM dewawi_schema_migration',c['database'])
    post('check')
    check(sql("SELECT payload FROM dewawi_system_update WHERE id='approval:"+data['job']+"'",c['database'])==legacy, 'CLI/status rewrote independent historical evidence')
    check(sql('SELECT * FROM dewawi_schema_migration',c['database'])==history, 'Status rewrote existing baseline history')

    # Stale forms are accepted without preserving new historical verification claims.
    fresh(full=True,baseline=False); post('prepare'); data=evidence()
    post('run',dict(data,historical='1',historical_reference='legacy form operating record'))
    proof=json.loads(sql("SELECT payload FROM dewawi_system_update WHERE id='approval:"+data['job']+"'",c['database']))
    check('historical' not in proof and 'historical_reference' not in proof, 'Stale form created historical verification flags')
    assert_state('completed')

    # Removing an attestation must not weaken full schema or fingerprint checks.
    for transport in ['http','cli']:
        fresh(full=True,baseline=False); post('prepare',query='?limit=10' if transport=='cli' else '')
        data=evidence()
        if transport=='cli': post('run',data)
        sql('ALTER TABLE shop DROP COLUMN timezone',c['database'])
        if transport=='cli':
            result=subprocess.run(cli_args(data),capture_output=True,text=True)
            check(result.returncode!=0, 'CLI registered an incompatible baseline')
        else: post('run',data,409)
        check(not sql("SHOW TABLES LIKE 'dewawi_schema_migration'",c['database']), 'Incompatible baseline fabricated history')
        check(writable() and not paused(), 'Refused baseline start left the application paused')
        check(sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id LIKE 'accepted:%'",c['database'])=='0', 'Invalid baseline reached SQL acceptance')

    fresh(full=True,baseline=False); post('prepare',query='?limit=10'); data=evidence(); post('run',data)
    sql('ALTER TABLE tenant_fixture ADD COLUMN changed_fingerprint int',c['database'])
    result=subprocess.run(cli_args(data),capture_output=True,text=True)
    check(result.returncode!=0 and not sql("SHOW TABLES LIKE 'dewawi_schema_migration'",c['database']), 'Changed schema fingerprint reused baseline approval')



    # Nonempty optional notes remain usable, immutable and identical for both routes.
    for content in ['CREATE TABLE db_marker (id int);', 'CREATE TABLE db_marker (id int); INSERT INTO db_marker VALUES (1);']:
        fresh(content); post('prepare'); data=evidence()
        data.update(backup='backup operating record 2026',restore='restore operating record 2026')
        post('run',data)
        approval_before=sql("SELECT payload FROM dewawi_system_update WHERE id='approval:"+data['job']+"'",c['database'])
        proof=json.loads(approval_before)
        check(proof['backup']==data['backup'] and proof['restore']==data['restore'], 'Supplied optional notes not retained exactly')
        if 'INSERT' in content:
            post('run',dict(data,backup='changed operating record'),403)
            result=subprocess.run(cli_args(data),capture_output=True,text=True)
            check(result.returncode==0, 'CLI rejected existing nonempty optional references: '+result.stderr)
            check(sql("SELECT payload FROM dewawi_system_update WHERE id='approval:"+data['job']+"'",c['database'])==approval_before, 'CLI rewrote retained approval information')
        assert_state('completed')

    for values in [{}, {'backup':'  ', 'restore':''}, {'backup':'optional backup record'}, {'restore':'optional restore record'}]:
        fresh('CREATE TABLE optional_notes (id int); INSERT INTO optional_notes VALUES (1);')
        post('prepare'); data=evidence(); del data['backup']; del data['restore']; data.update(values)
        post('run',data)
        before=sql("SELECT payload FROM dewawi_system_update WHERE id='approval:"+data['job']+"'",c['database'])
        proof=json.loads(before)
        for key in ['backup','restore']:
            expected=values.get(key)
            if expected is not None and not expected.strip(): expected=None
            check(proof[key] == expected, 'Missing/empty/individual optional note not represented truthfully')
        result=subprocess.run(cli_args(data),capture_output=True,text=True)
        check(result.returncode==0,'CLI rejected missing/empty/individual optional notes: '+result.stderr)
        check(sql("SELECT payload FROM dewawi_system_update WHERE id='approval:"+data['job']+"'",c['database'])==before, 'CLI replaced optional information')
        assert_state('completed')

    runpy.run_path(str(c['ROOT']/'tests/admin/update-database-plan.py'))['run'](c, locals())
    runpy.run_path(str(c['ROOT']/'tests/admin/update-database-ui.py'))['run'](c, locals())
    runpy.run_path(str(c['ROOT']/'tests/admin/update-database-start.py'))['run'](c, locals())
    runpy.run_path(str(c['ROOT']/'tests/admin/update-patch.py'))['run'](c, locals())

    # A current fresh schema can contain unrecorded feature objects. Never infer completion.
    fresh(baseline=False); sql('DROP TABLE user,permission,tenant_fixture',c['database'])
    sql((c['ROOT']/'install/config/structure.sql').read_text(),c['database'])
    sql("INSERT INTO user (id,password,clientid,admin,systemoperator,activated,deleted) VALUES (42,'fixture',7,1,1,1,0)",c['database'])
    c['catalog'](None)
    post('prepare'); post('run',evidence()); post('prepare',expected=409)
    check(sql('SELECT migration_id FROM dewawi_schema_migration',c['database'])=='baseline/1.1.8','Fresh schema inferred an executed feature from existing tables')

    fresh('ALTER TABLE tenant_fixture ADD COLUMN extra_field int;'); sql('ALTER TABLE tenant_fixture ADD COLUMN extra_field int',c['database'])
    post('prepare',expected=409)
    check(sql('SELECT COUNT(*) FROM dewawi_schema_migration',c['database'])=='1','Existing column inferred feature completion')

    fresh(full=True,baseline=False); sql('ALTER TABLE shop DROP COLUMN timezone',c['database'])
    post('prepare',expected=409)
    check(not sql("SHOW TABLES LIKE 'dewawi_schema_migration'",c['database']),'Incomplete schema registered')

    fresh(); configure('dbread'); post('prepare',expected=409)
    check(not sql("SHOW TABLES LIKE 'dewawi_system_update'",c['database']),'Read-only account creates state')
    configure('dbcreate'); post('prepare',expected=409)
    check(not sql("SHOW TABLES LIKE 'dewawi_system_update'",c['database']),'CREATE without metadata write privileges creates partial state')
    configure(); post('prepare'); data=evidence(); sql('UPDATE user SET admin=0 WHERE id=42',c['database']); post('run',data,403)
    check(not sql("SHOW TABLES LIKE 'db_marker'",c['database']),'Revoked admin executes')

    fresh(); csrf=fields('prepare'); configure(extra='resources.db.params.persistent=1\n'); post('prepare',csrf,409)
    check(not sql("SHOW TABLES LIKE 'dewawi_system_update'",c['database']),'Persistent execution connection creates state')

    fresh(); post('prepare'); data=evidence(); sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.expires',1) WHERE id LIKE 'job:%'",c['database']); post('run',data,403)
    fresh(); post('prepare'); data=evidence(); sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.database','bad') WHERE id='control'",c['database']); post('run',data,409)
    check(not sql("SHOW TABLES LIKE 'db_marker'",c['database']),'Identity mismatch executes')

    fresh(); post('prepare'); data=evidence()
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        statuses=list(pool.map(lambda _: request('/admin/updates/run',data)[0],range(2)))
    check(sorted(statuses) in ([302,403],[302,409]),'Parallel requests execute twice: '+str(statuses))
    check(sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id LIKE 'accepted:%'",c['database'])=='1','Duplicate accepted requests')

    fresh('CREATE TABLE sql_failure (id impossible_type);'); post('prepare'); data=evidence(); post('run',data,409)
    check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'",c['database'])=='failed','SQL failure not recorded')
    check(request('/ordinary-write')[0]==503,'Failed SQL releases maintenance'); post('prepare',{'csrf':data['csrf']},409)

    fresh(); configure(extra='systemUpdates.statePath="'+str(work/'lost-old-state')+'"\n'); get()
    check('name="csrf"' not in get(),'Existing legacy configuration ignored')

    fresh(); post('prepare'); data=evidence(); configure(extra='systemUpdates.statePath="'+str(work/'mixed-state')+'"\n')
    post('run',data,409); check(not paused(),'Refused start under a mixed configuration paused the application')
    sql("INSERT INTO dewawi_system_update VALUES ('maintenance','{\"id\":\""+'c'*32+"\",\"since\":1}')",c['database'])
    check(request('/ordinary-write')[0]==503,'Mixed update state bypassed maintenance')
    sql("DELETE FROM dewawi_system_update WHERE id='maintenance'",c['database'])
    config.write_text(config.read_text().replace('systemUpdates.mode=database','systemUpdates.mode=shared'))
    mixed=subprocess.run(['php',str(source/'tools/update-hosting.php'),'--config='+str(config),'--environment=production','--command=init'],capture_output=True,text=True)
    check(mixed.returncode!=0 and not (work/'mixed-state').exists(),'Legacy CLI ignored database state')

    fresh()
    legacy_path=work/'legacy-cli-state'
    config.write_text(config.read_text().replace('systemUpdates.mode=database','systemUpdates.mode=shared')+'systemUpdates.statePath="'+str(legacy_path)+'"\n')
    legacy=subprocess.run(['php',str(source/'tools/update-hosting.php'),'--config='+str(config),'--environment=production','--command=init'],capture_output=True,text=True)
    check(legacy.returncode==0 and (legacy_path/'control.json').exists(),'Legacy CLI without database state no longer initializes: '+legacy.stderr)

    fresh(); post('prepare'); data=evidence()
    sql("UPDATE dewawi_system_update SET payload='{\"format\":1}' WHERE id='control'",c['database'])
    post('run',data,409); check(request('/ordinary-write')[0]==503,'Corrupt control bypassed maintenance')

    fresh(); post('prepare'); data=evidence()
    sql('REVOKE CREATE ON '+c['database']+'.* FROM dbupdates@localhost')
    post('run',data,409)
    check(writable() and not paused(),'Refused start (missing DDL rights) left the application paused')
    check(sql("SELECT COUNT(*) FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'",c['database'])=='0','Missing rights started a migration')

    fresh('CREATE TABLE alternative_marker (id int); INSERT INTO alternative_marker VALUES (1);'); post('prepare'); data=evidence(); post('run',data)
    cli=['php',str(source/'tools/update-hosting.php'),'--config='+str(config),'--environment=production','--command=execute','--request='+data['job']]
    result=subprocess.run(cli,capture_output=True,text=True)
    check(result.returncode==0,'Approved technical alternative failed: '+result.stderr)
    check(sql('SELECT id FROM alternative_marker',c['database'])=='1','Technical alternative did not use M1')

    # Privileges as the plan needs them, like the worker: the update state needs SELECT, INSERT and DELETE, this step CREATE;
    # INDEX, DROP, ALTER and REFERENCES are not demanded. The grant on the escaped name applies, not a broader pattern.
    fresh('CREATE TABLE exact_marker (id int); INSERT INTO exact_marker VALUES (1);'); escaped=c['database'].replace('_','\\_')
    sql('GRANT SELECT, INSERT, UPDATE, CREATE ON `'+escaped+'`.* TO dbexact@localhost; GRANT ALL ON `'+c['database'].split('_')[0]+'%`.* TO dbexact@localhost')
    configure('dbexact')
    for locale,text in [('de_DE','Fehlende Rechte: <code>DELETE</code>'),('en_US','Missing privileges: <code>DELETE</code>')]:
        status,body,_=request('/admin/updates/prepare?locale='+locale,fields('prepare','?locale='+locale))
        check(status==409 and text in body and 'UPDATES_' not in body,'Missing DELETE not named: '+locale+' '+body[-1500:])
    check(not sql("SHOW TABLES LIKE 'dewawi_system_update'",c['database']),'Refused preparation created state')
    sql('GRANT DELETE ON `'+escaped+'`.* TO dbexact@localhost'); post('prepare'); data=evidence(); post('run',data)
    sql('REVOKE DELETE ON `'+escaped+'`.* FROM dbexact@localhost')
    result=subprocess.run(cli_args(data),capture_output=True,text=True)
    check(result.returncode==1 and '[rights]' in result.stderr and '(missing: DELETE)' in result.stderr and 'executed no migration' in result.stderr,'Terminal does not name the missing privilege: '+result.stderr)
    check(sql("SELECT COUNT(*) FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'",c['database'])=='0' and writable() and not paused(),'Refused terminal start changed the installation')
    sql('GRANT DELETE ON `'+escaped+'`.* TO dbexact@localhost'); result=subprocess.run(cli_args(data),capture_output=True,text=True)
    check(result.returncode==0 and sql('SELECT id FROM exact_marker',c['database'])=='1','Update did not run with exactly its privileges: '+result.stderr)
    # Grants of the account, of its active default role and of PUBLIC (MariaDB 10.11) add up: no privilege is reported
    # missing that one of them grants, while an inactive role grants nothing.
    fresh('CREATE TABLE role_marker (id int); INSERT INTO role_marker VALUES (1);'); escaped=c['database'].replace('_','\\_')
    public=tuple(map(int,sql('SELECT VERSION()').split('-')[0].split('.')[:2]))>=(10,11)
    sql("CREATE ROLE IF NOT EXISTS dbupdater; CREATE ROLE IF NOT EXISTS dbinactive; CREATE USER IF NOT EXISTS dbrole@localhost IDENTIFIED BY 'db-test'"
        +'; GRANT SELECT ON `'+escaped+'`.* TO dbrole@localhost; GRANT INSERT, UPDATE ON `'+escaped+'`.* TO dbupdater; GRANT DELETE ON `'+escaped+'`.* TO dbinactive'
        +'; GRANT dbupdater TO dbrole@localhost; GRANT dbinactive TO dbrole@localhost; SET DEFAULT ROLE dbupdater FOR dbrole@localhost')
    configure('dbrole')
    status,body,_=request('/admin/updates/prepare',fields('prepare'))
    check(status==409 and 'Fehlende Rechte: <code>DELETE, CREATE</code>' in body,'Role grants not added, or an inactive role counted: '+body[-1500:])
    sql('GRANT CREATE ON `'+escaped+'`.* TO '+('PUBLIC' if public else 'dbupdater')+'; GRANT DELETE ON `'+escaped+'`.* TO dbupdater')
    post('prepare'); data=evidence(); post('run',data); result=subprocess.run(cli_args(data),capture_output=True,text=True)
    check(result.returncode==0 and sql('SELECT id FROM role_marker',c['database'])=='1','Update did not run with privileges of its role'+(' and PUBLIC' if public else '')+': '+result.stderr)
    if public: sql('REVOKE CREATE ON `'+escaped+'`.* FROM PUBLIC')

    fresh('CREATE TABLE before_kill (id int); INSERT INTO before_kill SELECT SLEEP(20); CREATE TABLE after_kill (id int);'); post('prepare'); data=evidence(); post('run',data)
    cli=['php',str(source/'tools/update-hosting.php'),'--config='+str(config),'--environment=production','--command=execute','--request='+data['job']]
    running=subprocess.Popen(cli,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
    try:
        for _ in range(150):
            if sql("SELECT statement_number FROM dewawi_schema_migration WHERE status='started'",c['database'])=='2': break
            time.sleep(.03)
        else: raise AssertionError('No started marker before interruption')
        check(subprocess.run(cli,capture_output=True,timeout=8).returncode!=0,'Parallel technical executor acquired gate')
    finally:
        running.kill(); running.wait(timeout=10)
        for row in sql('SHOW PROCESSLIST').splitlines():
            cells=row.split('\t')
            if len(cells)>7 and cells[1]=='dbupdates' and cells[7].startswith('INSERT INTO before_kill'): sql('KILL '+cells[0])
    post('run',data,409)
    check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'",c['database'])=='started','Interrupted history reset')
    check(not sql("SHOW TABLES LIKE 'after_kill'",c['database']),'Interrupted SQL resumed')
    check(request('/ordinary-write')[0]==503,'Interrupted process releases maintenance')

    # A separate process holds a shared request lease (a running request or worker): preparation and approval do not
    # wait for it; the start drains it only boundedly, then lifts its pause again and keeps the approval usable.
    fresh(); post('prepare'); post('cancel')
    php='set_include_path($argv[1]."/library".PATH_SEPARATOR.get_include_path());spl_autoload_register(function($c){if($p=stream_resolve_include_path(str_replace("_","/",$c).".php"))require_once $p;});$c=(new Zend_Config_Ini($argv[1]."/configs/database.ini","production"))->toArray();require $argv[1]."/library/DEEC/UpdateDatabase.php";DEEC_UpdateDatabase::enter($c["resources"]["db"],false);echo "leased\\n";flush();sleep(12);'
    lease=subprocess.Popen(['php','-r',php,str(source)],stdout=subprocess.PIPE,text=True)
    try:
        check(lease.stdout.readline().strip()=='leased','Shared DB lease not held'); post('prepare'); data=evidence()
        started=time.monotonic(); post('run',data,409)
        check(time.monotonic()-started < 11, 'Browser start waited for the lease without bound')
        check(not paused() and sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id LIKE 'accepted:%'",c['database'])=='0', 'Busy start kept its pause or reached acceptance')
    finally: lease.terminate(); lease.wait(timeout=10)
    check(writable(), 'Busy start left the application paused')
    assert_state('approved'); body=get()
    check('data-update-head="start"' in body and 'id="update-command"' in body, 'Busy start offers neither a browser retry nor the terminal')
    post('run',{'csrf':data['csrf'],'job':data['job']})
    assert_state('completed'); check(writable() and not paused(), 'Retried start did not end its own maintenance')

    # A persisted accepted record without a result represents process interruption.
    fresh(); post('prepare'); data=evidence()
    # The start marker of an accepted execution keeps blocking after its drain deadline.
    sql("INSERT INTO dewawi_system_update VALUES ('accepted:"+data['job']+"','{\"at\":1}'),('maintenance','{\"id\":\""+'a'*32+"\",\"since\":1,\"job\":\""+data['job']+"\",\"until\":1}')",c['database'])
    post('run',data,409); check(request('/ordinary-write')[0]==503,'Interrupted job ignored')

    # Closing the HTTP client after acceptance must not invent failure or success.
    fresh('ALTER TABLE tenant_fixture ADD COLUMN after_disconnect int;'); post('prepare'); data=evidence()
    import http.client, urllib.parse, urllib.request
    lease=subprocess.Popen(['mariadb','--no-defaults','--socket='+str(work/'mysql.sock'),'-uroot','--batch','--skip-column-names','--unbuffered',c['database'],'-e','START TRANSACTION; SELECT balance FROM tenant_fixture WHERE id=7; DO SLEEP(2); COMMIT'],stdout=subprocess.PIPE,text=True)
    connection = None
    try:
        check(lease.stdout.readline().strip() == '100', 'Metadata lease not acquired')
        req = urllib.request.Request(c['origin']+'/admin/updates/run')
        for handler in c['browser'].handlers:
            if hasattr(handler, 'cookiejar'): handler.cookiejar.add_cookie_header(req)
        target = urllib.parse.urlsplit(c['origin'])
        connection = http.client.HTTPConnection(target.hostname,target.port)
        connection.request('POST','/admin/updates/run',urllib.parse.urlencode(data),{'Content-Type':'application/x-www-form-urlencoded','Cookie':req.get_header('Cookie','')})
        for _ in range(100):
            if sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id='accepted:"+data['job']+"'",c['database']) == '1': break
            time.sleep(.01)
        else: raise AssertionError('Disconnected HTTP request was not accepted')
        connection.close(); connection = None
        lease.wait(timeout=5)
        for _ in range(100):
            if sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id='result:"+data['job']+"'",c['database']) == '1': break
            time.sleep(.03)
        else: raise AssertionError('HTTP request did not retain its result after disconnect')
        assert_state('completed')
        check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'",c['database']) == 'completed', 'Browser disconnect fabricated success')
    finally:
        if connection: connection.close()
        if lease.poll() is None: lease.terminate(); lease.wait()

    # Eligibility is specific to the next step, never to the largest unrelated table.
    def big_table(name):
        sql('CREATE TABLE '+name+' (id int PRIMARY KEY, payload longblob) ENGINE=InnoDB', c['database'])
        sql('INSERT INTO '+name+' VALUES '+','.join('('+str(n)+",REPEAT('x',1048576))" for n in range(12)), c['database'])
        sql('ANALYZE TABLE '+name, c['database'])
        check(int(sql("SELECT DATA_LENGTH+INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='"+name+"'", c['database'])) > 8*1024*1024, 'Large fixture too small')

    for content in ['CREATE TABLE db_marker (id int PRIMARY KEY);', 'ALTER TABLE tenant_fixture ADD COLUMN extra_field int DEFAULT 0;']:
        fresh(content); big_table('unrelated_large'); post('prepare'); data=evidence(); assert_state('prepared')
        check('id="update-command"' not in get(), 'Command shown before approval')
        post('run', data); assert_state('completed')
        check(request('/ordinary-write')[0] == 200, 'Independent large table blocked short migration')

    # An instant column addition takes constant time, so the affected table's size no longer decides the route.
    fresh('ALTER TABLE affected_large ADD COLUMN extra_field int;'); big_table('affected_large')
    post('prepare'); data=evidence()
    check('Größenbegrenzung' not in get(), 'Instant addition still limited by table size')
    started=time.monotonic(); post('run', data); assert_state('completed')
    check(time.monotonic()-started < 8 and request('/ordinary-write')[0] == 200, 'Instant addition on a large table slow or kept maintenance')
    instant = runpy.run_path(str(c['ROOT']/'tests/admin/update-database-instant.py'))['run'](c, locals())
    runpy.run_path(str(c['ROOT']/'tests/admin/update-database-references.py'))['run'](c, {**locals(), **instant})

    for content in ['ALTER TABLE tenant_fixture ADD KEY balance_lookup (balance);',
                    'ALTER TABLE tenant_fixture MODIFY COLUMN balance bigint;',
                    'UPDATE tenant_fixture SET balance=balance+1;',
                    'CREATE TABLE db_marker (id int, FOREIGN KEY (id) REFERENCES tenant_fixture(id));',
                    'CREATE TABLE db_marker (id int) AS SELECT * FROM tenant_fixture;',
                    'ALTER TABLE tenant_fixture ADD COLUMN extra_field int DEFAULT (SLEEP(2));']:
        fresh(content); post('prepare'); data=evidence(); post('run', data); assert_state('approved')
        check(sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id LIKE 'accepted:%'", c['database']) == '0', 'Unsafe statement executed in browser')
        check(writable() and not paused(), 'Terminal approval paused the application')
        post('cancel'); assert_state('cancelled')
        check(subprocess.run(cli_args(data), capture_output=True).returncode != 0, 'Cancelled approval reused by CLI')

    fresh(); post('prepare', query='?limit=10'); data=evidence(); post('run', data); assert_state('approved')
    check(not sql("SHOW TABLES LIKE 'db_marker'", c['database']), 'Low PHP limit allowed HTTP execution')
    post('cancel')
    fresh(); post('prepare', query='?limit=30'); data=evidence(); post('run',data); assert_state('completed')

    # The browser route needs a PHP limit of 30 s (25 s left at the start) or none; ini_set() and set_time_limit() are read alike.
    reason = re.search(r"'UPDATES_DB_REASON_TIME' => '([^']*)'", (source/'languages/de_DE/admin/updates.php').read_text())[1]
    for query, http in [('?limit=0', True), ('?limit=30', True), ('', True), ('?timer=30', True), ('?limit=29', False), ('?timer=29', False)]:
        fresh(); body = html.unescape(get(query))
        check(('<p><strong>Ausführung im Browser</strong></p>' in body) == http and (reason in body) != http, 'Route for PHP limit '+(query or 'default')+' not '+('browser' if http else 'terminal'))
    fresh(); post('prepare', query='?limit=29'); data=evidence(); post('run', data); assert_state('approved')
    check(not sql("SHOW TABLES LIKE 'db_marker'", c['database']) and sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id LIKE 'accepted:%'", c['database']) == '0', 'PHP limit below 30 s allowed HTTP execution')
    post('cancel')
    fresh(); post('prepare', query='?limit=0'); data=evidence(); post('run', data, query='?limit=0'); assert_state('completed')

    # Insufficient remaining time after approval is named as such and still exposes the CLI alternative.
    fresh(); post('prepare'); data=evidence()
    status, body, _ = request('/admin/updates/run?limit=30&elapsed=6', data)
    texts = {key: re.search(r"'UPDATES_DB_ERROR_"+key+"' => '([^']*)'", (source/'languages/de_DE/admin/updates.php').read_text())[1] for key in ['TIME', 'ALTERNATIVE']}
    check(status == 409 and texts['TIME'] in html.unescape(body) and texts['ALTERNATIVE'] not in html.unescape(body), 'Time refusal not named as such')
    assert_state('approved')
    check('id="update-command"' in get(), 'Approved but unstarted HTTP request has no terminal alternative')
    result=subprocess.run(cli_args(data),capture_output=True,text=True)
    check(result.returncode == 0, 'Unstarted HTTP approval could not use CLI')
    assert_state('completed')

    # Version policy is checked independently of the installed server version.
    # This probes classification only; it does not claim real 10.5 execution.
    fresh()
    probe = r'''set_include_path($argv[1].'/library'.PATH_SEPARATOR.get_include_path());spl_autoload_register(function($c){if($p=stream_resolve_include_path(str_replace('_','/',$c).'.php'))require_once $p;});require $argv[1].'/tools/updates/Database.php';class VersionPolicyAdapter extends Zend_Db_Adapter_Pdo_Mysql {public string $version;public function fetchOne($sql,$bind=[]) {return $sql==='SELECT VERSION()'?$this->version:parent::fetchOne($sql,$bind);}}$c=(new Zend_Config_Ini($argv[1].'/configs/database.ini','production'))->toArray();$db=new VersionPolicyAdapter($c['resources']['db']['params']);$u=new DewawiDatabaseUpdates($db,$argv[1]);$out=[];foreach(['10.5.29-MariaDB','10.11.14-MariaDB','10.5.28-MariaDB','10.11.13-MariaDB','11.4.8-MariaDB','8.0.40'] as $v){$db->version=$v;$out[$v]=$u->suitability(['pending'=>['1.1.8-1.1.9/001-test.sql']])['http'];}echo json_encode($out);'''
    versions=json.loads(subprocess.check_output(['php','-r',probe,str(source)],text=True))
    check(list(versions.values()) == [True,True,False,False,False,False], 'Unexpected version eligibility: '+str(versions))

    # Existing account-level SQL limits must not be raised by the CLI guard.
    fresh('INSERT INTO tenant_fixture SELECT 99,SLEEP(2);')
    sql('ALTER USER dbupdates@localhost WITH MAX_STATEMENT_TIME 0.1')
    try:
        post('prepare'); data=evidence(); post('run',data)
        started=time.monotonic(); result=subprocess.run(cli_args(data),capture_output=True,text=True,timeout=5)
        check(result.returncode != 0 and time.monotonic()-started < 2, 'CLI raised an existing SQL statement limit')
        assert_state('failed')
        check(request('/ordinary-write')[0] == 503, 'Statement timeout released maintenance')
    finally: sql('ALTER USER dbupdates@localhost WITH MAX_STATEMENT_TIME 0')

    # Terminal runs wait (bounded) for a short foreign transaction on the affected table instead of failing after
    # the browser's three seconds; a wait that reaches its bound changed nothing and stays for manual review.
    def hold(seconds):
        holder = subprocess.Popen(['mariadb','--no-defaults','--socket='+str(work/'mysql.sock'),'-uroot','--batch','--skip-column-names','--unbuffered',c['database'],'-e','START TRANSACTION; SELECT COUNT(*) FROM tenant_fixture; DO SLEEP('+str(seconds)+'); COMMIT'],stdout=subprocess.PIPE,text=True)
        check(holder.stdout.readline().strip().isdigit(), 'Foreign transaction not open')
        return holder
    lock_change = 'ALTER TABLE tenant_fixture ADD COLUMN cli_wait int; UPDATE tenant_fixture SET cli_wait = 1;'
    fresh(lock_change); post('prepare'); data=evidence(); post('run',data)
    holder = hold(6)
    try:
        started = time.monotonic(); result = subprocess.run(cli_args(data),capture_output=True,text=True,timeout=60)
        check(result.returncode == 0 and time.monotonic()-started > 4, 'Terminal run did not wait for the foreign transaction: '+result.stderr)
    finally: holder.wait(timeout=30)
    assert_state('completed')
    check(sql("SELECT CONCAT(status, ':', error_code IS NULL) FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'",c['database']) == 'completed:1', 'Waited terminal run not completed')
    check(sql('SELECT MIN(cli_wait) FROM tenant_fixture',c['database']) == '1', 'Waited terminal run incomplete')
    # The binding of the database is checked again before every statement: a binding changed while a statement waits
    # stops the run after that statement, before the next one, and keeps maintenance for review.
    # The data step keeps this plan on the terminal.
    fresh('ALTER TABLE tenant_fixture ADD COLUMN cli_bound int; UPDATE tenant_fixture SET cli_bound = 1;'); post('prepare'); data=evidence(); post('run',data)
    holder = hold(20)
    try:
        run = subprocess.Popen(cli_args(data),stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
        # Only once the first statement is running and waits for the foreign transaction.
        waited = time.monotonic()
        while sql("SELECT CONCAT(status, ':', statement_number) FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'",c['database']) != 'started:1' and time.monotonic()-waited < 15 and run.poll() is None: time.sleep(.05)
        started = sql("SELECT CONCAT(status, ':', statement_number) FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'",c['database'])
        sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.database','bad') WHERE id='control'",c['database'])
        out, err = run.communicate(timeout=60)
    finally: holder.wait(timeout=30)
    check(started == 'started:1', 'First statement not waiting for the foreign transaction: '+started+' '+out+err)
    check(run.returncode != 0 and sql("SHOW COLUMNS FROM tenant_fixture LIKE 'cli_bound'",c['database']) and sql('SELECT COUNT(*) FROM tenant_fixture WHERE cli_bound IS NOT NULL',c['database']) == '0',
          'Changed database binding did not stop the run between its statements: '+out+err)
    check(sql("SELECT CONCAT(status, ':', statement_number) FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'",c['database']) in ('failed:2', 'started:2'), 'Stop after a changed binding not recorded for review')
    check(request('/ordinary-write')[0] == 503, 'Changed binding released maintenance')
    default_wait = sql('SELECT @@global.lock_wait_timeout')
    fresh(lock_change); post('prepare'); data=evidence(); post('run',data)
    sql('SET GLOBAL lock_wait_timeout = 2')
    holder = hold(8)
    try:
        started = time.monotonic(); result = subprocess.run(cli_args(data),capture_output=True,text=True,timeout=60)
        check(result.returncode != 0 and time.monotonic()-started < 7, 'Stricter server lock wait not kept')
    finally: holder.wait(timeout=30); sql('SET GLOBAL lock_wait_timeout = '+default_wait)
    check(sql("SELECT CONCAT(status, ':', statement_number, ':', error_code) FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'",c['database']) == 'failed:1:lock_wait_timeout', 'Lock timeout not recorded for review')
    check(not sql("SHOW COLUMNS FROM tenant_fixture LIKE 'cli_wait'",c['database']), 'Statement that gave up changed the table')
    assert_state('failed')
    check(request('/ordinary-write')[0] == 503, 'Lock timeout released maintenance')
    check(subprocess.run(cli_args(data),capture_output=True).returncode != 0, 'Failed request started again')

    # Explicit CLI configuration and a matching active environment are required.
    fresh('UPDATE tenant_fixture SET balance=balance+1;'); post('prepare'); data=evidence()
    check('id="update-command"' not in get(), 'Unapproved terminal command exposed')
    post('run',data)
    valid_config = config.read_text()
    configure(extra='systemUpdates.phpCliPath="/missing/php-cli"\n')
    check('systemUpdates.phpCliPath' in get() and 'id="update-command"' not in get(), 'Missing interpreter guessed')
    configure()
    config.write_text(config.read_text().replace('dbname="'+c['database']+'"','dbname="wrong_binding"'))
    check('id="update-command"' not in get(), 'Different configuration database used for command')
    config.write_text(valid_config)
    check('db-test' not in get(), 'Database credentials disclosed')
    config.rename(config.with_suffix('.hidden'))
    check('id="update-command"' not in get(), 'Missing configuration guessed')
    config.with_suffix('.hidden').rename(config)
    other = c['client']()
    check('id="update-command"' not in get(agent=other), 'Different session inherited terminal approval')
    post('run', dict(data, shell='whoami'), 403)
    post('cancel')

    # Approval expiry is a start deadline, not a deadline between CLI statements.
    fresh('CREATE TABLE slow_cli (id int); INSERT INTO slow_cli SELECT SLEEP(8); CREATE TABLE after_expiry (id int);')
    post('prepare'); data=evidence(); post('run',data)
    sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.until',UNIX_TIMESTAMP()+3) WHERE id='approval:"+data['job']+"'",c['database'])
    running=subprocess.Popen(cli_args(data),stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
    try:
        for _ in range(100):
            if sql("SELECT statement_number FROM dewawi_schema_migration WHERE status='started'",c['database']) == '2': break
            time.sleep(.03)
        else: raise AssertionError('Slow approved execution did not start')
        assert_state('running')
        check(request('/ordinary-write')[0] == 503, 'Running CLI released maintenance')
        check(subprocess.run(cli_args(data), capture_output=True, timeout=8).returncode != 0, 'Concurrent CLI accepted')
        running.communicate(timeout=10)
        check(running.returncode == 0, 'Expiry aborted an already accepted CLI execution')
    finally:
        if running.poll() is None: running.kill(); running.wait()
    assert_state('completed'); post('check'); assert_state('completed')
    check(sql("SHOW TABLES LIKE 'after_expiry'",c['database']) == 'after_expiry', 'Remaining approved statement skipped')
    check(subprocess.run(cli_args(data),capture_output=True).returncode != 0, 'Expired completed request reauthorized')
    result_record = sql("SELECT payload FROM dewawi_system_update WHERE id='result:"+data['job']+"'",c['database'])
    sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.at',1) WHERE id='result:"+data['job']+"'",c['database'])
    assert_state('manual_review')
    sql("UPDATE dewawi_system_update SET payload="+"'"+result_record+"'"+" WHERE id='result:"+data['job']+"'",c['database'])
    assert_state('completed')
    sql("DELETE FROM dewawi_system_update WHERE id='result:"+data['job']+"'",c['database'])
    assert_state('interrupted')
    post('prepare', {'csrf':data['csrf']}, 409)
    check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id LIKE '%001-test.sql'",c['database']) == 'completed', 'Missing result changed history')

    fresh('UPDATE tenant_fixture SET balance=balance+1;'); post('prepare'); data=evidence(); post('run',data)
    sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.until',1) WHERE id LIKE 'approval:%'",c['database'])
    assert_state('expired')
    check(subprocess.run(cli_args(data),capture_output=True).returncode != 0, 'Expired approval started CLI')
    check(sql('SELECT balance FROM tenant_fixture WHERE id=7',c['database'])=='100', 'Expired request changed data')

    # Neither a completed result alone nor a partial history can prove success.
    fresh(); post('prepare'); data=evidence()
    sql("INSERT INTO dewawi_system_update VALUES ('accepted:"+data['job']+"','{\"at\":1}'),('result:"+data['job']+"','{\"status\":\"completed\"}')",c['database'])
    assert_state('manual_review'); post('cancel',{'csrf':data['csrf']},409)

    # A lost execution connection leaves the started record and blocks all retries.
    fresh('CREATE TABLE lost_connection (id int); INSERT INTO lost_connection SELECT SLEEP(20); CREATE TABLE after_loss (id int);')
    post('prepare'); data=evidence(); post('run',data)
    running=subprocess.Popen(cli_args(data),stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
    try:
        for _ in range(150):
            rows=[row.split('\t') for row in sql('SHOW PROCESSLIST').splitlines()]
            ids=[row[0] for row in rows if len(row)>7 and row[1]=='dbupdates' and row[7].startswith('INSERT INTO lost_connection')]
            if ids: break
            time.sleep(.03)
        else: raise AssertionError('No executing connection to disconnect')
        assert_state('running'); sql('KILL '+ids[0])
        running.communicate(timeout=10)
        check(running.returncode != 0, 'Lost execution connection reported CLI success')
    finally:
        if running.poll() is None: running.kill(); running.wait()
    assert_state('interrupted')
    check(not sql("SHOW TABLES LIKE 'after_loss'",c['database']), 'Connection loss resumed SQL')
    check(request('/ordinary-write')[0]==503, 'Connection loss released maintenance')
    post('prepare',{'csrf':data['csrf']},409)

    chrome=shutil.which('chromium') or shutil.which('google-chrome'); check(bool(chrome),'Chromium missing')
    for locale in ['de_DE','en_US']:
        for width in [1280,390,320]:
            fresh()
            script='''const f=document.querySelector('iframe');let stage=0;const e=[];f.onload=()=>setTimeout(()=>{try{const d=f.contentDocument,w=f.contentWindow;if(d.documentElement.scrollWidth>w.innerWidth)e.push('overflow '+stage);if(d.body.textContent.includes('UPDATES_'))e.push('translation');if(d.querySelector('[name=historical],[name=historical_reference]'))e.push('retired historical input');if(!d.querySelector('#updates-baseline-notice'))e.push('schema-only notice');const main=d.querySelector('main').cloneNode(true);main.querySelectorAll('details').forEach(x=>x.remove());if(/\\bM[12]G?\\b/.test(main.textContent))e.push('internal protocol in main UI');if(d.querySelector('[type=password]'))e.push('password');if([...d.querySelectorAll('details')].some(x=>x.open))e.push('details');if([...d.querySelectorAll('form')].some(x=>x.dataset.autosave!=='false'))e.push('autosave');if(stage===0){if(d.querySelector('form[action$="/check"]'))e.push('needless status reload');stage++}if(stage===1){if(d.querySelector('form[action$="/run"]'))e.push('check prepared SQL');const form=d.querySelector('form[action$="/prepare"]');if(!form)throw Error('prepare');stage++;form.requestSubmit();return}if(stage===2){const form=d.querySelector('form[action$="/run"]');if(!form)throw Error('approval');if(form.checkValidity())e.push('missing operational confirmation');for(const name of ['backup','restore']){const field=form.querySelector('[name='+name+']');if(field.required||field.value||!field.closest('details')||field.closest('details').open)e.push('optional reference');const optional=field.closest('details');optional.open=true;field.focus();if(d.activeElement!==field||d.documentElement.scrollWidth>w.innerWidth)e.push('expanded optional reference');optional.open=false;}for(const name of ['writers','confirm'])form.querySelector('[name='+name+']').checked=true;const checkbox=form.querySelector('[name=confirm]');checkbox.focus();if(d.activeElement!==checkbox||!form.checkValidity())e.push('confirmation');stage++;form.requestSubmit();return}const head=d.querySelector('[data-update-head]').dataset.updateHead;if(d.querySelector('form[action$="/run"]')||!d.querySelector('[data-update-state="completed"]')||!['current','pending','pending_one'].includes(head)||(head==='current')===!!d.querySelector('form[action$="/prepare"]'))e.push('execution incomplete '+head);document.querySelector('#metrics').textContent=JSON.stringify(e)}catch(error){document.querySelector('#metrics').textContent=JSON.stringify([String(error)])}},300)'''
            (work/'browser.html').write_text('<iframe style="width:'+str(width)+'px;height:2000px;border:0" src="/admin/updates/index?locale='+locale+'"></iframe><pre id="metrics"></pre><script>'+script+'</script>')
            with tempfile.TemporaryDirectory(prefix='dewawi-m2g-chrome-') as profile:
                result=subprocess.run([chrome,'--headless','--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--user-data-dir='+profile,'--virtual-time-budget=8000','--dump-dom',c['origin']+'/browser.html'],capture_output=True,text=True,timeout=30)
            metrics=re.findall(r'<pre id="metrics">(.*?)</pre>',result.stdout,re.S)
            check(result.returncode==0 and metrics and json.loads(html.unescape(metrics[-1]))==[],'Browser '+locale+' '+str(width)+': '+str(metrics))
            check(sql('SELECT status FROM dewawi_schema_migration WHERE migration_id LIKE "%001-test.sql"',c['database'])=='completed','Native browser did not execute catalog migration')
            fresh(full=True,baseline=False)
            (work/'browser.html').write_text('<iframe style="width:'+str(width)+'px;height:2000px;border:0" src="/admin/updates/index?locale='+locale+'"></iframe><pre id="metrics"></pre><script>'+script+'</script>')
            with tempfile.TemporaryDirectory(prefix='dewawi-m2g-baseline-chrome-') as profile:
                result=subprocess.run([chrome,'--headless','--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--user-data-dir='+profile,'--virtual-time-budget=10000','--window-size='+str(width+32)+',2400','--screenshot=/tmp/dewawi-schema-baseline-'+locale+'-'+str(width)+'.png','--dump-dom',c['origin']+'/browser.html'],capture_output=True,text=True,timeout=30)
            metrics=re.findall(r'<pre id="metrics">(.*?)</pre>',result.stdout,re.S)
            check(result.returncode==0 and metrics and json.loads(html.unescape(metrics[-1]))==[], 'Schema baseline browser '+locale+' '+str(width)+': '+str(metrics))
            check(sql('SELECT migration_id FROM dewawi_schema_migration',c['database'])=='baseline/1.1.8', 'Browser baseline executed feature SQL or skipped registration')
            proof=json.loads(sql("SELECT payload FROM dewawi_system_update WHERE id LIKE 'approval:%'",c['database']))
            check('historical' not in proof and 'historical_reference' not in proof, 'Browser stored historical verification claims')
            fresh('UPDATE tenant_fixture SET balance=balance+1;')
            script = """const f=document.querySelector('iframe');let stage=0;const e=[];f.onload=()=>setTimeout(()=>{const d=f.contentDocument,w=f.contentWindow;try{if(d.documentElement.scrollWidth>w.innerWidth)e.push('overflow '+stage);if(stage===0){stage++;d.querySelector('form[action$="/prepare"]').requestSubmit();return}if(stage===1){const form=d.querySelector('form[action$="/run"]');for(const name of ['backup','restore']){const field=form.querySelector('[name='+name+']');if(field.required||field.value||!field.closest('details')||field.closest('details').open)e.push('optional reference');const optional=field.closest('details');optional.open=true;field.focus();if(d.activeElement!==field||d.documentElement.scrollWidth>w.innerWidth)e.push('expanded optional reference');optional.open=false;}for(const name of ['writers','confirm'])form.querySelector('[name='+name+']').checked=true;stage++;form.requestSubmit();return}const field=d.querySelector('#update-command'),button=d.querySelector('[data-update-copy="update-command"]');if(!field||!button||d.querySelector('form[action$="/run"]'))throw Error('approved command UI');Object.defineProperty(w.navigator,'clipboard',{value:undefined});Object.defineProperty(d,'execCommand',{value:()=>false});button.click();if(field.selectionStart!==0||field.selectionEnd!==field.value.length)e.push('copy selection');if(!button.parentElement.querySelector(':scope > [data-update-copy-status]').textContent)e.push('copy feedback');if(!d.querySelector('form[action$="/check"]'))e.push('status reload');document.querySelector('#metrics').textContent=JSON.stringify(e)}catch(error){document.querySelector('#metrics').textContent=JSON.stringify([String(error)])}},500)"""
            (work/'browser.html').write_text('<iframe style="width:'+str(width)+'px;height:2000px;border:0" src="/admin/updates/index?locale='+locale+'"></iframe><pre id="metrics"></pre><script>'+script+'</script>')
            with tempfile.TemporaryDirectory(prefix='dewawi-m2g-copy-chrome-') as profile:
                result=subprocess.run([chrome,'--headless','--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--user-data-dir='+profile,'--virtual-time-budget=7000','--window-size='+str(width+32)+',2400','--screenshot=/tmp/dewawi-updates-terminal-'+locale+'-'+str(width)+'.png','--dump-dom',c['origin']+'/browser.html'],capture_output=True,text=True,timeout=30)
            metrics=re.findall(r'<pre id="metrics">(.*?)</pre>',result.stdout,re.S)
            check(result.returncode==0 and metrics and json.loads(html.unescape(metrics[-1]))==[], 'Terminal/copy '+locale+' '+str(width)+': '+str(metrics))
    print('PASS: '+str(c['checks']-start)+' M2G database setup, approval, M1, maintenance, rights, legacy and browser checks')


if __name__ == '__main__':
    raise SystemExit(subprocess.call([sys.executable,'-B',str(Path(__file__).with_name('update-worker.py')),'--database-only']))
