"""Exercise the real development catalog on the existing isolated M1 harness."""
import re
import json
import subprocess


def run(c):
    root, work, registry_root = [c[k] for k in ['ROOT', 'work', 'registry_root']]
    check, sql, cli, create, catalog = [c[k] for k in ['check', 'sql', 'cli', 'create', 'catalog']]
    registry = json.loads((root/'install/config/migrations/registry.json').read_text())
    entries = registry['transitions'][0]['migrations']
    ids = ['1.1.8-1.1.9/'+entry['file'] for entry in entries]
    check(len(ids) == 5 and ids[3].endswith('004-contact-geocoding.sql'), 'Actual catalog sequence')
    for entry in entries[:3]:
        path = 'install/config/migrations/1.1.8-1.1.9/'+entry['file']
        original = subprocess.check_output(['git', 'show', '14a9d8c5:'+path], cwd=root)
        check(original == (root/path).read_bytes(), 'Existing migration bytes preserved: '+path)
    original_update = subprocess.check_output(['git', 'show', '02427c7f:install/config/update-1.1.7-1.1.8.sql'], cwd=root).decode()
    check((root/'install/config/update-1.1.7-1.1.8.sql').read_text() == original_update.split('\n-- BEGIN automatic contact geocoding')[0], 'Only appended geocoding block removed')

    def actual(count=5):
        catalog([('1.1.8', '1.1.9', [(e['file'], (root/'install/config/migrations/1.1.8-1.1.9'/e['file']).read_text(), e['depends']) for e in entries[:count]])])

    def prepared(name, count=3):
        actual(count)
        create(name)
        sql("INSERT INTO address (id, parentid, module, controller, type, clientid, latitude, longitude, geoupdated) VALUES (1,1,'contacts','contact','billing',7,51.123456789,6.987654321,'2025-01-02 03:04:05')", name)
        cli(name, 'baseline'); cli(name, 'apply')
        actual()

    def history(name):
        return sql('SELECT * FROM dewawi_schema_migration ORDER BY migration_id', name).stdout

    def positions(name):
        return sql('SELECT id,latitude,longitude,geoupdated FROM address ORDER BY id', name).stdout

    def schema(name):
        return json.loads(subprocess.check_output(['php', str(root/'tests/install/migrations/schema.php'), c['db_socket'], name], text=True))

    actual(); create('catalog_full')
    sql("INSERT INTO email (parentid,email,password,clientid,suppressed,suppressionreason,deleted) VALUES (1,' LEGACY@example.invalid ','fixture',7,1,'manual',1),(2,'legacy@example.invalid','fixture',7,0,NULL,0),(3,'legacy@example.invalid','fixture',8,0,NULL,0)", 'catalog_full')
    cli('catalog_full', 'baseline')
    check(json.loads(cli('catalog_full', 'plan').stdout)['pending'] == ids, 'Full release plans all real migrations in order')
    cli('catalog_full', 'apply')
    before = history('catalog_full'); cli('catalog_full', 'apply')
    check(history('catalog_full') == before, 'Registered real migrations never replay')
    check(sql('SELECT version FROM email_suppression_state WHERE id=1', 'catalog_full').stdout.strip() == '1', 'Backfill readiness recorded')
    check(sql('SELECT COUNT(*) FROM email_suppression_event', 'catalog_full').stdout.strip() == '1', 'Deleted legacy suppression audited once')
    check(sql('SELECT GROUP_CONCAT(suppressed ORDER BY parentid) FROM email', 'catalog_full').stdout.strip() == '1,1,0', 'Backfill synchronizes same tenant only')
    sql('CREATE DATABASE catalog_fresh'); sql((root/'install/config/structure.sql').read_text(), 'catalog_fresh')
    check(schema('catalog_full') == schema('catalog_fresh'), 'Actual 001-005 upgrade equals entire fresh schema')
    (work/'catalog_fresh.ini').write_text((work/'catalog_full.ini').read_text().replace('dbname = catalog_full', 'dbname = catalog_fresh'))
    cli('catalog_fresh', 'baseline'); before = history('catalog_fresh')
    check('ambiguous' in cli('catalog_fresh', 'apply', success=False).stderr, 'Fresh target schema is not replayed or inferred as completed')
    check(history('catalog_fresh') == before, 'Fresh target receives no invented feature history')

    geo = (root/'install/config/migrations'/ids[3]).read_text()
    parts = [s.strip()+';' for s in re.sub(r'--[^\n]*', '', geo).split(';') if s.strip()]
    cases = [
        ('geo_one', parts[0]),
        ('geo_late', parts[-1]),
        ('geo_index', 'ALTER TABLE address ADD KEY geocoding_due (clientid);'),
        ('geo_wrong', 'ALTER TABLE address ADD COLUMN geoaccuracy int;'),
        ('geo_manual', geo),
    ]
    for name, preinstalled in cases:
        prepared(name); before = history(name); coordinates = positions(name)
        sql(preinstalled, name)
        columns = sql('SHOW COLUMNS FROM address', name).stdout
        for _ in range(2):
            check('ambiguous' in cli(name, 'apply', success=False).stderr, 'Unrecorded schema blocked before DDL: '+name)
        check(history(name) == before, 'No invented/failed marker for preexisting objects: '+name)
        check(sql('SHOW COLUMNS FROM address', name).stdout == columns, 'Preflight writes no early columns: '+name)
        check(positions(name) == coordinates, 'Preflight preserves historical positions: '+name)

    prepared('geo_interrupted'); coordinates = positions('geo_interrupted')
    # Exit after M1 durably announces statement 2, between two real DDL statements.
    php = '''set_include_path($argv[1]."/library".PATH_SEPARATOR.get_include_path());spl_autoload_register(function($c){if($p=stream_resolve_include_path(str_replace("_","/",$c).".php"))require_once $p;});require $argv[1]."/tools/migrations/Migrator.php";$config=(new Zend_Config_Ini($argv[2],"test"))->resources->db->toArray();$db=Zend_Db::factory($config["adapter"],$config["params"]);$m=new DewawiSqlMigrator($db,$argv[1]."/install/config/migrations");$m->locked(function()use($m,$db){$m->apply(null,function()use($db){if($db->fetchOne("SELECT statement_number FROM dewawi_schema_migration WHERE status='started'")==2)exit(77);});});'''
    result = subprocess.run(['php', '-r', php, str(c['mirror']), str(work/'geo_interrupted.ini')], capture_output=True, text=True)
    check(result.returncode == 77, 'Actual geocoding interrupted between DDL: '+result.stderr)
    check(sql("SELECT status,statement_number FROM dewawi_schema_migration WHERE migration_id LIKE '%004-%'", 'geo_interrupted').stdout.strip() == 'started\t2', 'Actual interruption retains precise M1 state')
    check('geoversion' in sql('SHOW COLUMNS FROM address', 'geo_interrupted').stdout and 'geostatus' not in sql('SHOW COLUMNS FROM address', 'geo_interrupted').stdout, 'First DDL persisted, next DDL absent')
    before = history('geo_interrupted')
    check('unresolved_migration' in cli('geo_interrupted', 'apply', success=False).stderr, 'Interrupted geocoding is never retried')
    check(history('geo_interrupted') == before and positions('geo_interrupted') == coordinates, 'Interrupted history and coordinates unchanged')

    prepared('geo_registered', count=4); before = history('geo_registered'); coordinates = positions('geo_registered')
    cli('geo_registered', 'apply')
    check(positions('geo_registered') == coordinates, 'Successful complete catalog preserves historical positions')
    check(before.splitlines()[-1] in history('geo_registered').splitlines(), 'Already completed geocoding history preserved')

    prepared('email_manual', count=4)
    # A late existing target blocks even the first CREATE, including manual legacy upgrades.
    sql('ALTER TABLE emailmessage ADD COLUMN senderclientid int DEFAULT NULL', 'email_manual')
    before = history('email_manual')
    check('ambiguous' in cli('email_manual', 'apply', success=False).stderr, 'Unrecorded email schema blocked')
    check(history('email_manual') == before and not sql("SHOW TABLES LIKE 'email_suppression'", 'email_manual').stdout.strip(), 'No partial email DDL or invented history')

    prepared('email_invalid', count=4)
    sql("INSERT INTO email (parentid,email,password,clientid,suppressed) VALUES (1,'ü@example.invalid','fixture',7,1)", 'email_invalid')
    check('migration_failed' in cli('email_invalid', 'apply', success=False).stderr, 'Unsupported normalization cannot record M1 success')
    check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id LIKE '%005-%'", 'email_invalid').stdout.strip() == 'failed', 'Failed email completion durably blocked')
    check(not sql('SELECT * FROM email_suppression_state', 'email_invalid').stdout.strip(), 'Failed backfill never enables dispatch')
    check('unresolved_migration' in cli('email_invalid', 'apply', success=False).stderr, 'Failed backfill never retried')
    catalog()
    print('PASS: real 001-005 catalog, complete schema equality, unrecorded/partial/fresh states, DDL interruption, coordinate preservation and suppression backfill', flush=True)
