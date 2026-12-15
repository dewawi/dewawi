"""Reported baseline drift reproduced with synthetic data on the isolated M1 server."""
import copy
import hashlib
import json
import subprocess


def run(c):
    root, work = c['ROOT'], c['work']
    check, sql, cli, create, catalog = [c[k] for k in ['check', 'sql', 'cli', 'create', 'catalog']]
    name = 'baseline_drift'
    transitions = json.loads((root/'install/config/migrations/registry.json').read_text())['transitions']
    catalog([(t['from'], t['to'], [(e['file'], (root/'install/config/migrations'/(t['from']+'-'+t['to'])/e['file']).read_text(), e['depends']) for e in t['migrations']]) for t in transitions])
    create(name)

    def schema():
        return json.loads(subprocess.check_output(['php', str(root/'tests/install/migrations/schema.php'), c['db_socket'], name], text=True))

    sql('''RENAME TABLE archive TO xarchive;
ALTER TABLE config DROP INDEX sesfeedbacktopicarn;
ALTER TABLE internet RENAME INDEX parentid TO contactid;
ALTER TABLE phone RENAME INDEX parentid TO contactid;
ALTER TABLE warehouse RENAME INDEX activated TO active;
ALTER TABLE item ALTER COLUMN shopid SET DEFAULT 0;
ALTER TABLE slug ALTER COLUMN entityid SET DEFAULT 0;
ALTER TABLE shopinquiryform MODIFY COLUMN quotetemplateid text DEFAULT NULL;
ALTER TABLE task DROP COLUMN contactpersonid;
ALTER TABLE user MODIFY COLUMN emailsignature longtext DEFAULT NULL;
UPDATE user SET emailsignature = '' WHERE emailsignature IS NULL;
INSERT INTO item (id,catid,clientid,shopid) VALUES (9001,0,1,0);
INSERT INTO slug (id,clientid,shopid,entityid) VALUES (9001,1,0,0);
INSERT INTO task (id,clientid,state) VALUES (9001,1,100);
INSERT INTO template (id,clientid,activated) VALUES (100,1,1);
INSERT INTO shopinquiryform (id,clientid,shopid,quotetemplateid) VALUES (9001,1,1,'100');
INSERT INTO user (id,clientid,password,emailsignature) VALUES
 (9001,1,'synthetic-no-login',REPEAT('a',65536)),
 (9002,1,'synthetic-no-login',REPEAT('ä',35000)),
 (9003,1,'synthetic-no-login',REPEAT('b',100000)),
 (9004,1,'synthetic-no-login',REPEAT('c',128430));''', name)
    before = schema()
    frozen = c['baseline_reference']['tables']
    differences = []
    for table, expected in frozen.items():
        if table not in before:
            differences.append(table); continue
        for prop in ['columns', 'indexes', 'foreign_keys']:
            for field, value in (expected[prop] or {}).items():
                if before[table][prop].get(field) != value: differences.append(table+'.'+prop+'.'+field)
    check(len(differences) == 10, 'Exactly ten reported schema deviations reproduced: '+str(differences))
    signatures = sql('SELECT id,OCTET_LENGTH(emailsignature),SHA2(emailsignature,256) FROM user ORDER BY id', name).stdout
    check(sql('SELECT SUM(OCTET_LENGTH(emailsignature)>65535),MAX(OCTET_LENGTH(emailsignature)) FROM user', name).stdout.strip() == '4\t128430', 'Four large signatures, including multibyte data, match reported byte limits')
    rejected = cli(name, 'plan', success=False).stderr
    for issue in ['archive', 'config.indexes.sesfeedbacktopicarn', 'item.columns.shopid', 'slug.columns.entityid', 'shopinquiryform.columns.quotetemplateid', 'task.columns.contactpersonid']:
        check(issue in rejected, 'Real missing/incompatible requirement still rejected: '+issue)
    for issue in ['internet.indexes.parentid', 'phone.indexes.parentid', 'warehouse.indexes.activated', 'user.columns.emailsignature']:
        check(issue not in rejected, 'Only exact known equivalents accepted: '+issue)
    check(schema() == before and c['no_history'](name), 'Compatibility check does not rewrite schema or register history')

    plan = (root/'docs/sql-baseline-1.1.8-reconcile.sql').read_text()
    check(sql(plan, name, success=False).returncode != 0 and schema() == before, 'Manual SQL plan cannot be imported blindly')
    diagnostic = (root/'docs/sql-baseline-1.1.8-check.sql').read_text()
    sql(diagnostic, name)
    check(schema() == before, 'Complete operator diagnostics execute without schema mutation')
    validation = diagnostic.split('-- BEGIN quote validation\n', 1)[1].split('-- END quote validation', 1)[0]
    check(sql(validation, name).stdout.strip() == '1\t0\t0', 'Published read-only validation accepts canonical 100')
    for value in ['NULL', "''", "'0100'", "'100x'", "'2147483648'", "'100\\n'", "'-1'"]:
        sql('UPDATE shopinquiryform SET quotetemplateid='+value+' WHERE id=9001', name)
        counts = sql(validation, name).stdout.strip().split('\t')
        check(int(counts[1]) + int(counts[2]) > 0, 'Operator preflight stops incompatible template value: '+value)
    sql("UPDATE shopinquiryform SET quotetemplateid='100' WHERE id=9001", name)
    def step(key):
        block = plan.split('-- BEGIN STEP '+key+'\n', 1)[1].split('-- END STEP '+key, 1)[0]
        return '\n'.join(line[3:] for line in block.splitlines() if line.startswith('-- '))

    forced = subprocess.run(['mariadb', '--no-defaults', '--socket='+c['db_socket'], '-uroot', '--force', name], input=plan, text=True, capture_output=True)
    check('Manual review required' in forced.stderr and schema() == before, 'Even force-import executes no candidate DDL')
    sql('CREATE DATABASE archive_collisions; CREATE VIEW archive_collisions.archive AS SELECT 1 AS id')
    check(sql(step('archive'), 'archive_collisions', success=False).returncode != 0 and sql('SELECT id FROM archive', 'archive_collisions').stdout.strip() == '1', 'Existing archive view is preserved and creation fails')
    sql('DROP VIEW archive; CREATE TABLE archive (id int PRIMARY KEY); INSERT INTO archive VALUES(7)', 'archive_collisions')
    check(sql(step('archive'), 'archive_collisions', success=False).returncode != 0 and sql('SELECT id FROM archive', 'archive_collisions').stdout.strip() == '7', 'Incompatible populated archive is preserved and creation fails')
    sql(step('session'), name)
    sql('UPDATE template SET activated=0 WHERE clientid=1 AND id<>100', name)
    lookup = diagnostic.split('-- BEGIN template lookup\n', 1)[1].split('-- END template lookup', 1)[0]
    check(sql(lookup, name).stdout.strip() == '0\n0', 'Template 100 is active, present and tenant-scoped')
    for template_id, setup in [(999, ''), (101, 'INSERT INTO template(id,clientid,activated) VALUES(101,2,1)'), (102, 'INSERT INTO template(id,clientid,activated) VALUES(102,1,0)'), (103, 'INSERT INTO template(id,clientid,activated,deleted) VALUES(103,1,1,1)')]:
        if setup: sql(setup, name)
        sql('UPDATE shopinquiryform SET quotetemplateid='+str(template_id), name)
        check(sql(lookup, name).stdout.strip() == '1\n0', 'Missing/foreign/inactive/deleted template blocks approval: '+str(template_id))
    sql("UPDATE shopinquiryform SET quotetemplateid='0'", name)
    check(sql(lookup, name).stdout.strip() == '0\n0', 'Explicit zero uses own active fallback')
    sql('UPDATE template SET activated=0 WHERE id=100', name)
    check(sql(lookup, name).stdout.strip() == '0\n1', 'Absent own active fallback is detected')
    sql('UPDATE template SET activated=1 WHERE id=100', name)
    for bad in ['NULL', "'100x'", "'2147483648'"]:
        sql('UPDATE shopinquiryform SET quotetemplateid='+bad, name)
        result = sql(step('session')+';'+step('quote'), name, success=False)
        check(result.returncode != 0 and schema() == before, 'Strict conversion fails visibly and preserves schema: '+bad)
    sql("UPDATE shopinquiryform SET quotetemplateid='100'", name)

    # Keep data, foreign keys, a trigger and a view attached to xarchive unchanged.
    sql("INSERT INTO xarchive(id,year,month,data,clientid) VALUES(1,2026,'11','synthetic archive',1); CREATE TABLE archive_dependency(id int PRIMARY KEY, archiveid int, FOREIGN KEY(archiveid) REFERENCES xarchive(id)); INSERT INTO archive_dependency VALUES(1,1); CREATE VIEW archive_fixture_view AS SELECT id FROM xarchive; CREATE TRIGGER archive_fixture_trigger BEFORE UPDATE ON xarchive FOR EACH ROW SET NEW.year=OLD.year", name)
    archive_before = schema()['xarchive']
    archive_data = sql('SELECT * FROM xarchive; SHOW CREATE TABLE archive_dependency; SHOW CREATE VIEW archive_fixture_view; SHOW CREATE TRIGGER archive_fixture_trigger', name).stdout
    created = sql(step('session')+';'+step('archive')+';SHOW WARNINGS', name)
    check(schema()['archive'] == frozen['archive'] and not created.stdout.strip(), 'New archive exactly matches the published definition without warnings')
    check(schema()['xarchive'] == archive_before and sql('SELECT * FROM xarchive; SHOW CREATE TABLE archive_dependency; SHOW CREATE VIEW archive_fixture_view; SHOW CREATE TRIGGER archive_fixture_trigger', name).stdout == archive_data, 'Populated xarchive and all dependency definitions/data remain unchanged')
    check(sql(step('archive'), name, success=False).returncode != 0, 'Repeated archive creation fails instead of silently accepting an existing object')
    check('config.indexes.sesfeedbacktopicarn' in cli(name, 'plan', success=False).stderr and c['no_history'](name), 'Interruption after committed archive creation is detected without inferred history')
    # Remove only synthetic dependency fixtures, never xarchive, before target comparison.
    sql('DROP TRIGGER archive_fixture_trigger; DROP VIEW archive_fixture_view; DROP TABLE archive_dependency', name)
    warnings = []
    for key in ['config', 'item', 'slug', 'quote', 'task']:
        warnings.append(sql(step('session')+';'+step(key)+';SHOW WARNINGS', name).stdout.strip())
    check(sql(step('session')+';'+step('config'), name, success=False).returncode != 0, 'Repeated index DDL fails visibly')
    check(sql(step('session')+';'+step('task'), name, success=False).returncode != 0, 'Repeated column DDL fails visibly')
    check(not any(warnings), 'Every approved correction completes without SQL warnings')
    subprocess.run(['php', str(root/'tests/install/migrations/baseline-writes.php'), c['db_socket'], name], check=True)

    compatible = schema()
    check(json.loads(cli(name, 'plan').stdout)['baseline'] == 'verified_not_registered' and c['no_history'](name), 'Reviewed corrections allow verification without automatic registration')
    for table, old, canonical in [('internet','contactid','parentid'), ('phone','contactid','parentid'), ('warehouse','active','activated')]:
        check(old in compatible[table]['indexes'] and canonical not in compatible[table]['indexes'], 'Existing index retained without duplicate: '+table)
    check(compatible['user']['columns']['emailsignature'][0] == 'longtext', 'No signature narrowing')
    check(sql('SELECT shopid FROM item WHERE id=9001', name).stdout.strip() == '0' and sql('SELECT entityid FROM slug WHERE id=9001', name).stdout.strip() == '0', 'Dropping defaults does not rewrite historical zero values')
    check(sql('SELECT quotetemplateid FROM shopinquiryform WHERE id=9001', name).stdout.strip() == '100', 'Template ID meaning preserved')
    check(sql('SELECT contactpersonid FROM task WHERE id=9001', name).stdout.strip() == 'NULL', 'No invented historical contact person')

    sql('ALTER TABLE config RENAME INDEX sesfeedbacktopicarn TO ses_lookup', name)
    check('config.indexes.sesfeedbacktopicarn' in cli(name, 'plan', success=False).stderr, 'Arbitrary index aliases are not accepted')
    sql('ALTER TABLE config RENAME INDEX ses_lookup TO sesfeedbacktopicarn', name)
    check(schema() == compatible, 'Alternative reviewed index rename restores definition without duplicate')

    negative = [
        ('ALTER TABLE internet DROP INDEX contactid, ADD UNIQUE KEY contactid(parentid)', 'ALTER TABLE internet DROP INDEX contactid, ADD KEY contactid(parentid)', 'internet.indexes.parentid'),
        ('ALTER TABLE phone DROP INDEX contactid, ADD KEY contactid(parentid,id)', 'ALTER TABLE phone DROP INDEX contactid, ADD KEY contactid(parentid)', 'phone.indexes.parentid'),
        ('ALTER TABLE warehouse DROP INDEX active, ADD KEY active(id)', 'ALTER TABLE warehouse DROP INDEX active, ADD KEY active(activated)', 'warehouse.indexes.activated'),
        ('ALTER TABLE internet ADD KEY parentid(id)', 'ALTER TABLE internet DROP INDEX parentid', 'internet.indexes.parentid'),
        ('ALTER TABLE user MODIFY COLUMN emailsignature longtext NOT NULL', 'ALTER TABLE user MODIFY COLUMN emailsignature longtext DEFAULT NULL', 'user.columns.emailsignature'),
        ("ALTER TABLE user MODIFY COLUMN emailsignature longtext DEFAULT ''", 'ALTER TABLE user MODIFY COLUMN emailsignature longtext DEFAULT NULL', 'user.columns.emailsignature'),
        ('ALTER TABLE user MODIFY COLUMN emailsignature longtext CHARACTER SET utf8 COLLATE utf8_bin DEFAULT NULL', 'ALTER TABLE user MODIFY COLUMN emailsignature longtext CHARACTER SET utf8 COLLATE utf8_general_ci DEFAULT NULL', 'user.columns.emailsignature'),
        ('ALTER TABLE user MODIFY COLUMN emailsignature mediumtext DEFAULT NULL', 'ALTER TABLE user MODIFY COLUMN emailsignature longtext DEFAULT NULL', 'user.columns.emailsignature'),
        ('ALTER TABLE archive MODIFY COLUMN data longtext NOT NULL', 'ALTER TABLE archive MODIFY COLUMN data text NOT NULL', 'archive.columns.data'),
    ]
    for change, restore, issue in negative:
        sql(change, name)
        check(issue in cli(name, 'plan', success=False).stderr, 'Unproven variation remains blocked: '+issue)
        check(c['no_history'](name), 'Rejected variation does not register a baseline')
        sql(restore, name)
    check(schema() == compatible, 'Every negative fixture restored exactly')

    # 1.1.9-1.2.0/015 widens the stored texts of sent messages: exactly that definition is accepted, nothing else.
    texts = [('sender', 'varchar(255)', 'varchar(255)'), ('recipient', 'text', 'varchar(255)'), ('cc', 'text', 'varchar(255)'), ('bcc', 'text', 'varchar(255)'), ('replyto', 'varchar(255)', 'varchar(255)'),
             ('subject', 'text', 'varchar(255)'), ('body', 'longtext', 'longtext')]
    widened = 'ALTER TABLE emailmessage ' + ', '.join(f'MODIFY COLUMN `{column}` {wide} CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL' for column, wide, _ in texts)
    sql(widened, name)
    check(json.loads(cli(name, 'plan').stdout)['baseline'] == 'verified_not_registered' and c['no_history'](name), 'Exact 015 definition of the sent message texts accepted')
    for change, issue in [('MODIFY COLUMN subject mediumtext CHARACTER SET utf8mb4 DEFAULT NULL', 'emailmessage.columns.subject'), ('MODIFY COLUMN cc text CHARACTER SET utf8mb4 NOT NULL', 'emailmessage.columns.cc'),
                          ('MODIFY COLUMN recipient text CHARACTER SET utf8 DEFAULT NULL', 'emailmessage.columns.recipient'), ('MODIFY COLUMN body longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL', 'emailmessage.columns.body'), ('MODIFY COLUMN attachment longtext DEFAULT NULL', 'emailmessage.columns.attachment')]:
        sql('ALTER TABLE emailmessage ' + change, name)
        check(issue in cli(name, 'plan', success=False).stderr and c['no_history'](name), 'Other variation of the sent message texts remains blocked: ' + change)
        sql(widened + ', MODIFY COLUMN attachment text DEFAULT NULL', name)
    sql('ALTER TABLE emailmessage ' + ', '.join(f'MODIFY COLUMN `{column}` {frozen} CHARACTER SET utf8 COLLATE utf8_general_ci DEFAULT NULL' for column, _, frozen in texts), name)
    check(schema() == compatible, 'Sent message texts restored exactly')

    # The approval hashes actual definitions, including aliases and wider storage, not a normalized fiction.
    php = '''set_include_path($argv[1]."/library".PATH_SEPARATOR.get_include_path());spl_autoload_register(function($c){if($p=stream_resolve_include_path(str_replace("_","/",$c).".php"))require_once $p;});require $argv[1]."/tools/migrations/Migrator.php";$cfg=(new Zend_Config_Ini($argv[2],"test"))->resources->db->toArray();$db=Zend_Db::factory($cfg["adapter"],$cfg["params"]);$m=new DewawiSqlMigrator($db,$argv[1]."/install/config/migrations");echo json_encode($m->locked(fn()=>$m->baselinePlan(str_repeat("a",32))));'''
    approved = json.loads(subprocess.check_output(['php','-r',php,str(c['mirror']),str(work/(name+'.ini'))], text=True))
    raw_hash = hashlib.sha256(json.dumps(compatible, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest()
    check(approved['schema'] == raw_hash, 'Approved fingerprint binds unchanged actual schema including compatibility variants')
    sql("CREATE USER baseline_reader@localhost IDENTIFIED BY 'synthetic-reader'; GRANT SELECT ON "+name+".* TO baseline_reader@localhost")
    (work/'baseline_reader.ini').write_text((work/(name+'.ini')).read_text().replace('username = root','username = baseline_reader').replace('password = ""','password = synthetic-reader'))
    cli('baseline_reader', 'plan')
    check(schema() == compatible and c['no_history'](name), 'SELECT-only verification is read-only with compatibility variants')
    cli(name, 'baseline'); cli(name, 'apply')
    history = sql('SELECT * FROM dewawi_schema_migration ORDER BY migration_id', name).stdout
    cli(name, 'apply')
    check(history == sql('SELECT * FROM dewawi_schema_migration ORDER BY migration_id', name).stdout, 'Actual 001-006 completed once, without automatic replay')
    check(sql('SELECT id,OCTET_LENGTH(emailsignature),SHA2(emailsignature,256) FROM user ORDER BY id', name).stdout == signatures, 'All signature bytes/hashes preserved through repairs, checks and 001-006')
    after = schema()
    normalized = copy.deepcopy(after)
    for table, old, canonical in [('internet','contactid','parentid'), ('phone','contactid','parentid'), ('warehouse','active','activated')]:
        normalized[table]['indexes'][canonical] = normalized[table]['indexes'].pop(old)
    normalized['user']['columns']['emailsignature'][0] = 'text'
    check(after['xarchive'] == archive_before and sql('SELECT COUNT(*) FROM xarchive', name).stdout.strip() == '1', 'xarchive remains intact after all six migrations')
    normalized.pop('xarchive')
    sql('CREATE DATABASE baseline_target')
    sql((root/'install/config/structure.sql').read_text(), 'baseline_target')
    target = json.loads(subprocess.check_output(['php',str(root/'tests/install/migrations/schema.php'),c['db_socket'],'baseline_target'], text=True))
    check(normalized == target, 'Final schema differs from fresh install only by preserved xarchive and the four explicitly proven compatibility variants')
    catalog()
    print('PASS: ten baseline deviations, strict compatibility negatives, reviewed repair SQL, large signature hashes, actual approval fingerprint and real 001-006 upgrade', flush=True)
