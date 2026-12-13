"""Complete M2G plans using the existing disposable MariaDB/HTTP fixture."""
import json
import html
import re
import secrets
import shlex
import shutil
import tempfile
import subprocess
import time


def run(c, h):
    check, sql, source, work = [c[k] for k in ['check', 'sql', 'source', 'work']]
    fresh, get, post, evidence, technical, cli_args, state, fields = [h[k] for k in ['fresh','get','post','evidence','technical','cli_args','assert_state','fields']]

    def records():
        return sql('SELECT migration_id FROM dewawi_schema_migration ORDER BY migration_id',c['database']).splitlines()

    def synthetic(parts):
        fresh()
        root=source/'install/config/migrations'
        for path in root.glob('*/*.sql'): path.unlink()
        entries=[]
        for number,content in enumerate(parts,1):
            name=f'{number:03d}-batch.sql'; (root/'1.1.8-1.1.9'/name).write_text(content)
            entries.append({'file':name,'depends':[]})
        (root/'registry.json').write_text(json.dumps({'transitions':[{'from':'1.1.8','to':'1.1.9','migrations':entries}]}))

    def run_cli(data, success=True):
        result=subprocess.run(cli_args(data),capture_output=True,text=True,timeout=15)
        check((result.returncode==0)==success,'Plan CLI outcome: '+result.stderr)
        return result

    def job_states():
        probe = r'''set_include_path($argv[1].'/library'.PATH_SEPARATOR.get_include_path());spl_autoload_register(function($c){if($p=stream_resolve_include_path(str_replace('_','/',$c).'.php'))require_once $p;});require $argv[1].'/tools/updates/Database.php';$c=(new Zend_Config_Ini($argv[1].'/configs/database.ini','production'))->toArray();$db=Zend_Db::factory('Pdo_Mysql',$c['resources']['db']['params']);$updates=new DewawiDatabaseUpdates($db,$argv[1]);$method=new ReflectionMethod($updates,'jobState');$states=[];foreach((new DEEC_UpdateDatabase($db))->jobs() as $job)$states[$job['id']]=$method->invoke($updates,$job);echo json_encode($states,JSON_THROW_ON_ERROR);'''
        return json.loads(subprocess.check_output(['php','-r',probe,str(source)],text=True))

    # The actual published catalog executes with one approval and one command.
    shipped=[m['file'] for t in json.loads((c['ROOT']/'install/config/migrations/registry.json').read_text())['transitions'] for m in t['migrations']]
    fresh(full=True); post('prepare'); data=evidence()
    body=get()
    check(len(shipped)>=7 and all('/'+name in body for name in shipped), 'Complete actual plan not shown')
    technical(data)
    check(len(records())==len(shipped)+1 and sql('SELECT version FROM email_suppression_state WHERE id=1',c['database'])=='1' and sql("SHOW TABLES LIKE 'mailattachment'",c['database'])=='mailattachment', 'Complete catalog execution omitted steps')
    check(sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id LIKE 'approval:%'",c['database'])=='1','Catalog required multiple approvals')
    check(f'data-update-progress="{len(shipped)}"' in get(),'Complete plan progress omitted migrations')
    check(c['request']('/ordinary-write')[0]==200,'Complete plan retained maintenance')
    before=sql('SELECT * FROM dewawi_schema_migration ORDER BY migration_id',c['database'])
    replay=run_cli(data,False)
    check('[confirmation]' in replay.stderr and 'executed no migration' in replay.stderr, 'Replay of a completed request is not explained: '+replay.stderr)
    check(not re.search(r'action="[^"]*/prepare"', get()), 'Nothing pending still offers preparation')
    post('prepare', h['token']())
    check(sql('SELECT * FROM dewawi_schema_migration ORDER BY migration_id',c['database'])==before,'Empty plan or replay rewrote completed history')
    check('name="job"' not in get(),'Empty plan offers approval')

    # First upgrade with plaintext SMTP passwords (1.1.8 data, an old session): the schema completes through 003 and 004,
    # but maintenance stays until the operator converted the passwords inside it and released normal operation.
    fresh(full=True)
    marker='PLAIN-'+secrets.token_hex(6)
    uid=sql('SELECT id FROM user WHERE activated=1 AND deleted=0 ORDER BY id LIMIT 1',c['database']).strip()
    sql(f"UPDATE user SET smtphost='mail.test', smtpuser='u{uid}@mail.test', smtppass='{marker}' WHERE id={uid}",c['database'])
    sessions=source/'session'; sessions.mkdir(exist_ok=True)
    old_session='Zend_Auth|a:1:{s:7:"storage";O:8:"stdClass":2:{s:2:"id";i:'+uid+';s:8:"smtppass";s:'+str(len(marker))+':"'+marker+'";}}'
    (sessions/'sess_old').write_text(old_session)
    post('prepare'); data=evidence(); post('run',data)
    result=run_cli(data)
    check('Maintenance stays active' in result.stdout and len(records())==len(shipped)+1,'Schema update did not report the retained maintenance: '+result.stdout)
    check(c['request']('/ordinary-write')[0]==503,'Plaintext SMTP passwords released maintenance after the schema update')
    body=get()
    check('data-smtp-readiness="blocked"' in body and not re.search(r'action="[^"]*/cancel"',body),'Release offered before the conversion')
    post('cancel',h['token'](),409)
    check(c['request']('/ordinary-write')[0]==503,'Refused release ended maintenance')
    commands=html.unescape(re.search(r'id="update-smtp-command"[^>]*>(.*?)</textarea>',body,re.S)[1]).splitlines()
    maintenance=json.loads(sql("SELECT payload FROM dewawi_system_update WHERE id='maintenance'",c['database']))['id']
    check(len(commands)==3 and all('--maintenance='+maintenance in line for line in commands),'Operator commands not bound to the maintenance')
    def tool(command):
        done=subprocess.run(command,shell=True,capture_output=True,text=True,timeout=60)
        check(marker not in done.stdout+done.stderr,'SMTP tool printed a password')
        return done.returncode,json.loads(done.stdout or done.stderr)
    code,ready=tool(commands[0])
    check(code==0 and set(ready['blocking'])=={'conversion','sessions'},'Readiness before conversion: '+json.dumps(ready['blocking']))
    code,inventory=tool(commands[1])
    convert=commands[2].replace(' --execute=<inventory_sha256> --approve-file=<path>','')
    code,refused=tool(convert.replace(maintenance,'f'*32)+' --execute='+inventory['inventory_sha256'])
    check(code==1 and refused['error']=='maintenance_mismatch' and sql(f'SELECT smtppass FROM user WHERE id={uid}',c['database']).strip()==marker,'Conversion outside the active maintenance')
    code,converted=tool(convert+' --execute='+inventory['inventory_sha256'])
    check(code==0 and converted['sessions']=={'cleaned':1,'failed':0} and converted['readiness']['status']=='attention','Conversion inside maintenance: '+json.dumps(converted.get('readiness')))
    check(marker not in (sessions/'sess_old').read_text() and sql(f"SELECT CONCAT(COALESCE(smtppass,''),'|',LEFT(smtpcredential,3)) FROM user WHERE id={uid}",c['database']).strip()=='|v2:','Plaintext left after conversion')
    stored=sql(f'SELECT smtpcredential FROM user WHERE id={uid}',c['database'])
    code,repeated=tool(convert+' --execute='+tool(commands[1])[1]['inventory_sha256'])
    check(code==0 and sql(f'SELECT smtpcredential FROM user WHERE id={uid}',c['database'])==stored,'Repeated conversion re-encrypted a row')
    check(c['request']('/ordinary-write')[0]==503,'Conversion ended maintenance')
    release=fields('cancel')
    check(release.get('smtp_accept')==converted['readiness']['digest'],'Acceptance of the open items not offered')
    post('cancel',{'csrf':release['csrf']},409)
    check(c['request']('/ordinary-write')[0]==503,'Release without acceptance ended maintenance')
    post('cancel',release)
    check(c['request']('/ordinary-write')[0]==200,'Explicit release did not end maintenance')
    check(sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id LIKE 'smtp-release:%'",c['database']).strip()=='1','Release not recorded')
    # Plaintext restored later (older backup): maintenance can be activated for the conversion although no migration is pending.
    sql(f"UPDATE user SET smtppass='{marker}', smtpcredential=NULL WHERE id={uid}",c['database'])
    check('data-smtp-readiness="blocked"' in get(),'Restored plaintext not reported')
    post('prepare')
    check(c['request']('/ordinary-write')[0]==503 and len(records())==len(shipped)+1,'Maintenance for the conversion not activated')
    body=get(); commands=html.unescape(re.search(r'id="update-smtp-command"[^>]*>(.*?)</textarea>',body,re.S)[1]).splitlines()
    convert=commands[2].replace(' --execute=<inventory_sha256> --approve-file=<path>','')
    code,converted=tool(convert+' --execute='+tool(commands[1])[1]['inventory_sha256'])
    check(code==0 and converted['readiness']['blocking']==[],'Second conversion')
    post('cancel',fields('cancel'))
    check(c['request']('/ordinary-write')[0]==200,'Accepted items needed a new acceptance')
    for path in sessions.glob('sess_*'): path.unlink()

    # A pre-batch CLI must reject a new batch instead of silently executing only 001.
    fresh(full=True); post('prepare'); data=evidence(); post('run',data)
    adapter=source/'tools/updates/Database.php'; current=adapter.read_bytes()
    try:
        adapter.write_bytes(subprocess.check_output(['git','show','5e09814b:tools/updates/Database.php'],cwd=c['ROOT']))
        run_cli(data,False)
        check(len(records())==1,'Old CLI partially executed a new full-plan approval')
    finally: adapter.write_bytes(current)
    run_cli(data); state('completed')

    # Retained baseline and legacy single-step requests stay completed after later migrations.
    fresh(full=True,baseline=False); post('prepare'); baseline=evidence(); post('run',baseline)
    state('completed')
    post('prepare'); data=evidence()
    sql("UPDATE dewawi_system_update SET payload=JSON_REMOVE(payload,'$.scope','$.plan.m2g_scope') WHERE id='job:"+data['job']+"'",c['database'])
    post('run',data)
    sql("UPDATE dewawi_system_update SET payload=JSON_REMOVE(payload,'$.scope','$.plan') WHERE id='approval:"+data['job']+"'",c['database'])
    run_cli(data)
    check(len(records())==2 and records()[0].endswith('001-shop-shipping.sql'),'Legacy single request executed additional migrations')
    state('completed')
    check(set(job_states().values())=={'completed'},'Later 001 invalidated the retained baseline request')
    before=sql('SELECT * FROM dewawi_schema_migration ORDER BY migration_id',c['database'])
    saved=sql("SELECT * FROM dewawi_system_update WHERE id NOT IN ('gate','maintenance','control') ORDER BY id",c['database'])
    post('prepare'); rest=evidence()
    check(len(json.loads(sql("SELECT payload FROM dewawi_system_update WHERE id='job:"+rest['job']+"'",c['database']))['plan']['pending'])==len(shipped)-1,'Remainder does not contain exactly the migrations after 001')
    technical(rest)
    check(len(records())==len(shipped)+1,'Plan after baseline + 001 did not process the remaining migrations')
    check(set(job_states().values())=={'completed'},'Remainder invalidated a completed baseline or single-step request')
    check(sql("SELECT * FROM dewawi_schema_migration WHERE migration_id='baseline/1.1.8' OR migration_id LIKE '%001-shop-shipping.sql' ORDER BY migration_id",c['database'])==before,'Later plan rewrote completed baseline or 001 history')
    retained=','.join("'"+kind+':'+job['job']+"'" for job in [baseline,data] for kind in ['job','approval','accepted','result'])
    check(sql('SELECT * FROM dewawi_system_update WHERE id IN ('+retained+') ORDER BY id',c['database'])==saved,'Later plan rewrote retained request evidence')

    # Later rows are excluded from old starting digests, but still fully validated.
    completed_history=sql('SELECT * FROM dewawi_schema_migration ORDER BY migration_id',c['database'])
    later="migration_id LIKE '%005-email-suppression.sql'"
    checksum=sql('SELECT checksum FROM dewawi_schema_migration WHERE '+later,c['database'])
    sql("UPDATE dewawi_schema_migration SET checksum=REPEAT('0',64) WHERE "+later,c['database'])
    check(set(job_states().values())=={'manual_review'},'Old completed requests ignored corrupt later history')
    post('prepare',{'csrf':rest['csrf']},409)
    sql("UPDATE dewawi_schema_migration SET checksum='"+checksum+"' WHERE "+later,c['database'])
    sql("CREATE TABLE saved_second_history AS SELECT * FROM dewawi_schema_migration WHERE migration_id LIKE '%002-shop-shipping-tax.sql'",c['database'])
    check(sql('SELECT COUNT(*) FROM saved_second_history',c['database'])=='1','Missing dependency fixture row')
    sql("DELETE FROM dewawi_schema_migration WHERE migration_id LIKE '%002-shop-shipping-tax.sql'",c['database'])
    check(set(job_states().values())=={'manual_review'},'Old completed requests ignored a missing later predecessor')
    post('prepare',{'csrf':rest['csrf']},409)
    sql('INSERT INTO dewawi_schema_migration SELECT * FROM saved_second_history',c['database'])
    check(set(job_states().values())=={'completed'},'Negative fixtures did not restore the completed request evidence')
    check(sql('SELECT * FROM dewawi_schema_migration ORDER BY migration_id',c['database'])==completed_history,'Negative fixtures did not restore the exact history')

    print('PASS: one-command full catalog and legacy single-step compatibility',flush=True)

    # Future conflicts are found before approval; all steps are checked again in M1.
    fresh(full=True); sql('ALTER TABLE address ADD KEY geocoding_due (clientid)',c['database'])
    post('prepare',expected=409)
    check(len(records())==1 and not sql("SHOW TABLES LIKE 'shopshippingclass'",c['database']),'Future target conflict allowed earlier DDL')

    synthetic(['CREATE TABLE batch_first (id int);','CREATE TABLE batch_second (id int);'])
    post('prepare'); data=evidence(); post('run',data); state('completed')
    check(len(records())==3,'Eligible browser plan did not execute every migration')

    for content in ['CREATE TABLE batch_second (id impossible_type);','INSERT INTO batch_first VALUES (1);']:
        synthetic(['CREATE TABLE batch_first (id int PRIMARY KEY); INSERT INTO batch_first VALUES (1);',content,'CREATE TABLE must_not_run (id int);'])
        post('prepare'); data=evidence(); post('run',data); run_cli(data,False)
        state('failed')
        check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id LIKE '%001-batch.sql'",c['database'])=='completed','Failed plan lost successful prefix')
        check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id LIKE '%002-batch.sql'",c['database'])=='failed','DDL/DML failure not recorded')
        check('data-update-progress="1"' in get(),'Failed plan progress lost verified prefix')
        check(not sql("SHOW TABLES LIKE 'must_not_run'",c['database']),'Plan continued after SQL failure')
        post('prepare',{'csrf':data['csrf']},409); run_cli(data,False)
        check(c['request']('/ordinary-write')[0]==503,'Failed plan released maintenance')
        # Completion requires every target, even if the result claims success.
        sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.status','completed') WHERE id='result:"+data['job']+"'",c['database'])
        state('manual_review')

    synthetic(['CREATE TABLE batch_first (id int); INSERT INTO batch_first VALUES (1);','CREATE TABLE batch_second (id int);'])
    post('prepare'); data=evidence(); post('run',data)
    path=source/'install/config/migrations/1.1.8-1.1.9/002-batch.sql'; path.write_text(path.read_text()+'\n')
    run_cli(data,False)
    check(len(records())==1,'Changed approved checksum executed SQL')

    for mutation in ['scope','order','registry']:
        synthetic(['CREATE TABLE batch_first (id int); INSERT INTO batch_first VALUES (1);','CREATE TABLE batch_second (id int);'])
        post('prepare'); data=evidence(); post('run',data)
        if mutation=='scope': sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.scope','single') WHERE id='job:"+data['job']+"'",c['database'])
        elif mutation=='order':
            sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.plan.pending',JSON_ARRAY('1.1.8-1.1.9/002-batch.sql','1.1.8-1.1.9/001-batch.sql')) WHERE id='job:"+data['job']+"'",c['database'])
        else:
            path=source/'install/config/migrations/registry.json'; registry=json.loads(path.read_text()); registry['transitions'][0]['migrations'].reverse(); path.write_text(json.dumps(registry))
        run_cli(data,False)
        check(len(records())==1,'Changed scope/order/catalog executed migration SQL')

    print('PASS: complete-plan browser, DDL/DML failure, scope/order/checksum binding',flush=True)

    # A test-only pause in the copied runner creates a deterministic clean boundary.
    runner=source/'tools/migrations/Migrator.php'; original=runner.read_text()
    try:
        for conflict in [False,True]:
            synthetic(['CREATE TABLE batch_first (id int); INSERT INTO batch_first VALUES (1);','CREATE TABLE batch_second (id int); INSERT INTO batch_second VALUES (2);'])
            marker=work/'plan-boundary'; release=work/'plan-continue'
            for path in [marker,release]:
                if path.exists(): path.unlink()
            hook="\n            if ($id === '1.1.8-1.1.9/001-batch.sql') { file_put_contents("+json.dumps(str(marker))+", 'ready'); while (!is_file("+json.dumps(str(release))+")) usleep(20000); }"
            needle='$this->validateHistory($this->history());'
            check(original.count(needle)==1,'Boundary fixture cannot locate post-completion verification')
            runner.write_text(original.replace(needle,needle+hook))
            post('prepare'); data=evidence(); post('run',data)
            running=subprocess.Popen(cli_args(data),stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
            try:
                for _ in range(150):
                    if marker.exists(): break
                    time.sleep(.03)
                else: raise AssertionError('No completed-prefix boundary')
                state('running'); check('data-update-progress="1"' in get(),'Running plan progress not read from M1')
                if not conflict:
                    snapshot=sql('SELECT * FROM dewawi_system_update ORDER BY id',c['database'])
                    script="""const f=document.querySelector('iframe');let loads=0;f.onload=()=>setTimeout(()=>{loads++;if(loads<2)return;const d=f.contentDocument,e=[];if(!d.querySelector('[data-update-running]')||!d.querySelector('[data-update-progress="1"]'))e.push('running prefix');if(d.querySelector('form[action$="/run"]'))e.push('execution offered while running');document.querySelector('#metrics').textContent=JSON.stringify(e)},100);"""
                    (work/'browser.html').write_text('<iframe src="/admin/updates/index?locale=de_DE"></iframe><pre id="metrics"></pre><script>'+script+'</script>')
                    with tempfile.TemporaryDirectory(prefix='dewawi-plan-progress-chrome-') as profile:
                        chrome=shutil.which('chromium') or shutil.which('google-chrome')
                        result=subprocess.run([chrome,'--headless','--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--user-data-dir='+profile,'--virtual-time-budget=6500','--dump-dom',c['origin']+'/browser.html'],capture_output=True,text=True,timeout=30)
                    metrics=re.findall(r'<pre id="metrics">(.*?)</pre>',result.stdout,re.S)
                    check(result.returncode==0 and metrics and metrics[-1] and json.loads(html.unescape(metrics[-1]))==[], 'Read-only running browser refresh failed: '+str(metrics))
                    check(sql('SELECT * FROM dewawi_system_update ORDER BY id',c['database'])==snapshot and len(records())==2,'Status refresh wrote update state or started migration 002')
                check(subprocess.run(cli_args(data),capture_output=True,timeout=8).returncode!=0,'Concurrent plan executor acquired the gate')
                check(post('prepare',{'csrf':data['csrf']},409) is not None,'Concurrent admin preparation was accepted')
                if conflict:
                    sql('CREATE TABLE batch_second (id int)',c['database']); release.write_text('continue')
                    running.communicate(timeout=10); check(running.returncode!=0,'Late target conflict was not checked before migration 002')
                else: running.kill(); running.wait(timeout=10)
            finally:
                if running.poll() is None: running.kill(); running.wait()
                runner.write_text(original)
            state('partial')
            result_before=sql("SELECT payload FROM dewawi_system_update WHERE id='result:"+data['job']+"'",c['database'])
            if result_before:
                sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.status','completed') WHERE id='result:"+data['job']+"'",c['database'])
            else:
                sql("INSERT INTO dewawi_system_update VALUES ('result:"+data['job']+"','{\"status\":\"completed\",\"at\":"+str(int(time.time()))+"}')",c['database'])
            state('manual_review'); post('prepare',{'csrf':data['csrf']},409)
            if result_before: sql("UPDATE dewawi_system_update SET payload='"+result_before+"' WHERE id='result:"+data['job']+"'",c['database'])
            else: sql("DELETE FROM dewawi_system_update WHERE id='result:"+data['job']+"'",c['database'])
            state('partial')
            first=sql("SELECT * FROM dewawi_schema_migration WHERE migration_id LIKE '%001-batch.sql'",c['database'])
            check(len(records())==2 and 'data-update-progress="1"' in get(),'Boundary interruption created an ambiguous or false completion')
            post('cancel',{'csrf':data['csrf']},409); run_cli(data,False)
            check(c['request']('/ordinary-write')[0]==503,'Clean prefix released maintenance before remainder approval')
            if conflict:
                post('prepare',{'csrf':data['csrf']},409)
                continue
            post('prepare'); rest=evidence()
            check(rest['job']!=data['job'],'Remainder reused accepted request ID')
            post('cancel',{'csrf':rest['csrf']},409)
            check(c['request']('/ordinary-write')[0]==503,'Prepared remainder released the original plan maintenance')
            check(sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id LIKE 'approval:%'",c['database'])=='1','Preparation automatically approved remainder')
            check(subprocess.run(cli_args(rest),capture_output=True).returncode!=0,'Unapproved remainder executed')
            sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.expires',1) WHERE id='job:"+rest['job']+"'",c['database'])
            state('expired'); run_cli(rest,False)
            post('prepare'); renewed=evidence()
            check(renewed['job']!=rest['job'], 'Expired remainder was reauthorized')
            technical(renewed)
            check(len(records())==3 and sql('SELECT id FROM batch_second',c['database'])=='2','Remainder not executed')
            check(sql("SELECT * FROM dewawi_schema_migration WHERE migration_id LIKE '%001-batch.sql'",c['database'])==first,'Remainder repeated completed prefix')
            check(c['request']('/ordinary-write')[0]==200,'Verified remainder success retained maintenance')
            run_cli(data,False)
    finally: runner.write_text(original)
