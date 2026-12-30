"""Exercise the real development catalog on the existing isolated M1 harness."""
import re
import json
import subprocess


def run(c):
    root, work, registry_root = [c[k] for k in ['ROOT', 'work', 'registry_root']]
    check, sql, cli, create, catalog = [c[k] for k in ['check', 'sql', 'cli', 'create', 'catalog']]
    registry = json.loads((root/'install/config/migrations/registry.json').read_text())
    entries = registry['transitions'][0]['migrations']
    ids = [t['from']+'-'+t['to']+'/'+entry['file'] for t in registry['transitions'] for entry in t['migrations']]
    # Published bytes, registry prefixes, snapshot references and bundles: tests/install/catalog-static.py (stage 1).

    def actual(count=len(ids)):
        transitions = []
        for t in registry['transitions']:
            folder = root/'install/config/migrations'/(t['from']+'-'+t['to'])
            if count > 0 or not transitions: transitions.append((t['from'], t['to'], [(e['file'], (folder/e['file']).read_text(), e['depends']) for e in t['migrations'][:max(count, 0)]]))
            count -= len(t['migrations'])
        catalog(transitions)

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
    sql("INSERT INTO email (parentid,email,password,clientid,suppressed) VALUES (4,'released@example.invalid','fixture',7,0),(5,'free@example.invalid','fixture',7,0)", 'catalog_full')
    sql("INSERT INTO user (id,password,admin,clientid,activated,deleted) VALUES (2,'fixture',0,1,1,0),(3,'fixture',1,1,0,1)", 'catalog_full')
    cli('catalog_full', 'baseline')
    check(json.loads(cli('catalog_full', 'plan').stdout)['pending'] == ids, 'Full release plans all real migrations in order')
    cli('catalog_full', 'apply')
    before = history('catalog_full'); cli('catalog_full', 'apply')
    check(history('catalog_full') == before, 'Registered real migrations never replay')
    check(sql('SELECT version FROM email_suppression_state WHERE id=1', 'catalog_full').stdout.strip() == '1', 'Backfill readiness recorded')
    check(sql('SELECT COUNT(*) FROM email_suppression_event', 'catalog_full').stdout.strip() == '1', 'Deleted legacy suppression audited once')
    check(sql('SELECT GROUP_CONCAT(suppressed ORDER BY parentid) FROM email', 'catalog_full').stdout.strip() == '1,1,0,0,0', 'Backfill preserves released/unsuppressed addresses and isolates tenants')
    check(sql("SELECT COUNT(*) FROM email_suppression WHERE email IN ('released@example.invalid','free@example.invalid')", 'catalog_full').stdout.strip() == '0', 'Backfill does not invent suppression for unsuppressed source rows')
    sql('CREATE DATABASE catalog_fresh'); sql((root/'install/config/structure.sql').read_text(), 'catalog_fresh')
    check(schema('catalog_full') == schema('catalog_fresh'), 'Actual 001-007, 1.2.0/001-038, 1.2.1/001, 1.2.2/001-004, 1.3.0/001-004, 1.3.1/001-016 and 1.3.3/001-009 upgrade equals entire fresh schema')
    check(sql("SELECT COUNT(*) FROM permission WHERE mail IS NOT NULL", 'catalog_full').stdout.strip() == '0', '1.2.0/001 grants no mail permission')
    # 038 replaces the column 036 filled from the administrator flag: nobody is an operator until one is designated.
    check('`operator`' not in sql('SHOW CREATE TABLE user', 'catalog_full').stdout and sql('SELECT GROUP_CONCAT(systemoperator ORDER BY id) FROM user', 'catalog_full').stdout.strip() == '0,0,0', '038 makes no administrator an operator')
    ready = '''set_include_path($argv[1]."/library".PATH_SEPARATOR.get_include_path());spl_autoload_register(function($c){if($p=stream_resolve_include_path(str_replace("_","/",$c).".php"))require_once $p;});$config=(new Zend_Config_Ini($argv[2],"test"))->resources->db->toArray();echo DEEC_UpdateDatabase::operatorReady(Zend_Db::factory($config["adapter"],$config["params"]))?1:0;'''
    def operator_ready(name): return subprocess.run(['php', '-r', ready, str(root), str(work/(name+'.ini'))], capture_output=True, text=True).stdout
    check(operator_ready('catalog_full') == '0', 'Normal operation waits for a designated operator after 038')
    sql('UPDATE user SET systemoperator = 1 WHERE id = 3 AND admin = 1', 'catalog_full')
    check(operator_ready('catalog_full') == '0', 'An inactive or deleted administrator is no designated operator')
    sql('UPDATE user SET systemoperator = 1 WHERE id = 1 AND admin = 1 AND activated = 1 AND deleted = 0', 'catalog_full')
    check(operator_ready('catalog_full') == '1', 'The designation of an active administrator releases normal operation')
    (work/'catalog_fresh.ini').write_text((work/'catalog_full.ini').read_text().replace('dbname = catalog_full', 'dbname = catalog_fresh'))
    cli('catalog_fresh', 'baseline'); before = history('catalog_fresh')
    check('ambiguous' in cli('catalog_fresh', 'apply', success=False).stderr, 'Fresh target schema is not replayed or inferred as completed')
    check(history('catalog_fresh') == before, 'Fresh target receives no invented feature history')

    # Installations that already ran 1.2.0 up to 025, 028, 029, 030 or 031 take the rest in order; a suggestion of 028 stays as
    # it was, a written one of 029 keeps its text and note and gets no basis (so it counts as written on a changed basis), one of
    # 030 keeps its basis and gets no sources and no rights marker (written without documents); nothing is released. Company
    # knowledge of 031 keeps its versions, releases and log and the reach it had (everyone with access to email, kept as 'email'), without a guessed folder.
    # Draft files of 033 (uploaded copies and forwarded parts) stay as they are; none becomes a document reference.
    fresh = schema('catalog_fresh')
    for name, done in [('mail_from_twentyfive', 25), ('mail_from_twentyeight', 28), ('mail_from_twentynine', 29), ('mail_from_thirty', 30), ('mail_from_thirtyone', 31), ('mail_from_thirtytwo', 32), ('mail_from_thirtythree', 33), ('mail_from_thirtyfour', 34), ('mail_from_release', 38), ('from_release_one_two_one', 39), ('from_release_one_two_two', 43), ('from_one_three_zero_one', 44), ('from_one_three_zero_two', 45), ('from_one_three_zero_three', 46), ('from_release_one_three_zero', 47), ('from_one_three_one_one', 48), ('from_one_three_one_five', 52), ('from_release_one_three_one', 63)]:
        actual(len(entries) + done); create(name); cli(name, 'baseline'); cli(name, 'apply'); actual()
        if done == 28:
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO mailsuggest (clientid,mailboxid,mailmessageid,userid,rawsha256,tone,state,requested) VALUES (7,1,1,1,REPEAT('a',64),'short','queued','2026-12-18 08:00:00')", name)
        if done == 29:
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO mailsuggest (clientid,mailboxid,mailmessageid,userid,rawsha256,tone,instruction,state,text,requested) VALUES (7,1,1,1,REPEAT('a',64),'short','Lieferzeit offen','done','Guten Tag','2026-12-18 08:00:00')", name)
        if done == 30:
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO mailsuggest (clientid,mailboxid,mailmessageid,userid,rawsha256,tone,state,basis,text,requested) VALUES (7,1,1,1,REPEAT('a',64),'short','done',REPEAT('b',64),'Guten Tag','2026-12-18 08:00:00')", name)
        if done == 31:
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO client (id) VALUES (7),(8); INSERT INTO mailknowledge (id,clientid,title,created,createdby) VALUES (1,7,'Katalog K40','2026-12-01 08:00:00',1),(2,8,'Preisliste','2026-12-01 08:00:00',2);"
                " INSERT INTO mailknowledgefile (id,clientid,knowledgeid,label,filename,contenttype,size,sha256,status,pages,audience,external,revision,created,createdby,modified,modifiedby)"
                " VALUES (1,7,1,'2','k40.pdf','application/pdf',10,REPEAT('c',64),'ok',2,'customer',1,3,'2026-12-01 08:00:00',1,'2026-12-01 08:00:00',1),(2,8,2,'','preise.txt','text/plain',5,REPEAT('d',64),'ok',1,'internal',0,1,'2026-12-01 08:00:00',2,'2026-12-01 08:00:00',2);"
                " INSERT INTO mailknowledgelog (clientid,fileid,action,actor,created) VALUES (7,1,'released',1,'2026-12-01 09:00:00')", name)
        if done == 32:
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO client (id) VALUES (7),(8); INSERT INTO mailknowledge (id,clientid,title,readers,created,createdby) VALUES (1,7,'Datenblatt K40','staff','2026-12-01 08:00:00',1);"
                " INSERT INTO mailknowledgefolder (id,clientid,name,readers,send,created,createdby,modified,modifiedby) VALUES (1,7,'Maxa','staff',1,'2026-12-01 08:00:00',1,'2026-12-01 08:00:00',1);"
                " INSERT INTO mailknowledgeplace (clientid,knowledgeid,folderid,created,createdby) VALUES (7,1,1,'2026-12-01 08:00:00',1)", name)
        if done == 33:
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO maildraftfile (id,clientid,draftid,mailattachmentid,filename,contenttype,size,sha256,path,created)"
                " VALUES (1,7,1,NULL,'Angebot.pdf','application/pdf',31,REPEAT('e',64),'files/mail/x/draft/1/e','2026-12-01 08:00:00'),(2,7,1,5,'Weitergeleitet.pdf','application/pdf',12,REPEAT('f',64),NULL,'2026-12-01 08:00:00')", name)
        if done == 34:
            # Two tenants with the same bytes, a document in a folder and a package, a withdrawn version, its text and log and a draft bound to a version.
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO client (id) VALUES (7),(8); INSERT INTO mailknowledge (id,clientid,title,readers,send,created,createdby) VALUES (4,7,'Datenblatt K40','staff',1,'2026-12-01 08:00:00',1),(9,8,'Preisliste','email',NULL,'2026-12-02 08:00:00',2);"
                " INSERT INTO mailknowledgefile (id,clientid,knowledgeid,label,language,filename,contenttype,size,sha256,status,pages,audience,external,send,withdrawn,revision,created,createdby,modified,modifiedby) VALUES"
                " (5,7,4,'DE','de','k40.pdf','application/pdf',10,REPEAT('a',64),'ok',1,'customer',1,1,NULL,4,'2026-12-01 08:00:00',1,'2026-12-03 08:00:00',1),"
                " (6,7,4,'EN','en','k40-en.pdf','application/pdf',11,REPEAT('b',64),'ok',1,NULL,NULL,NULL,'2026-12-04 08:00:00',2,'2026-12-01 09:00:00',1,'2026-12-04 08:00:00',1),"
                " (8,8,9,'','de','preise.xlsx','application/zip',12,REPEAT('a',64),'stored',0,NULL,NULL,NULL,NULL,1,'2026-12-02 08:00:00',2,'2026-12-02 08:00:00',2);"
                " INSERT INTO mailknowledgefolder (id,clientid,name,readers,send,created,createdby,modified,modifiedby) VALUES (3,7,'Bergcold','staff',1,'2026-12-01 08:00:00',1,'2026-12-01 08:00:00',1);"
                " INSERT INTO mailknowledgefolder (id,clientid,parentid,name,created,createdby,modified,modifiedby) VALUES (4,7,3,'alt','2026-12-01 08:00:00',1,'2026-12-01 08:00:00',1);"
                " INSERT INTO mailknowledgeplace (clientid,knowledgeid,folderid,created,createdby) VALUES (7,4,4,'2026-12-01 08:00:00',1);"
                " INSERT INTO mailknowledgepassage (clientid,fileid,page,text,terms) VALUES (7,5,1,'K40 Seite',' K40 ');"
                " INSERT INTO mailknowledgelog (clientid,fileid,knowledgeid,folderid,action,actor,created) VALUES (7,6,4,NULL,'withdrawn',1,'2026-12-04 08:00:00');"
                " INSERT INTO mailknowledgepackage (id,clientid,name,created,createdby,modified,modifiedby) VALUES (2,7,'K40 Angebot','2026-12-01 08:00:00',1,'2026-12-01 08:00:00',1);"
                " INSERT INTO mailknowledgepackageitem (clientid,packageid,knowledgeid,position,created,createdby) VALUES (7,2,4,1,'2026-12-01 08:00:00',1);"
                " INSERT INTO maildraftfile (id,clientid,draftid,knowledgefileid,knowledgerevision,filename,contenttype,size,sha256,created) VALUES (3,7,1,5,4,'k40.pdf','application/pdf',10,REPEAT('a',64),'2026-12-05 08:00:00')", name)
        if done == 38:
            # The released 1.2.0 catalog: a written suggestion keeps everything and starts without notes or earlier version.
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO mailsuggest (clientid,mailboxid,mailmessageid,userid,rawsha256,tone,instruction,state,basis,text,requested) VALUES (7,1,1,1,REPEAT('a',64),'short','Lieferzeit offen','done',REPEAT('b',64),'Guten Tag','2026-12-18 08:00:00')", name)
        if done == 39:
            # The released 1.2.1 catalog: existing websites, items, tasks and file versions keep their rows and get only empty or default values.
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO shop (id,clientid) VALUES (3,7); INSERT INTO item (id,catid,shopid,clientid) VALUES (4,1,3,7); INSERT INTO task (id,state,clientid) VALUES (5,1,7);"
                " INSERT INTO libraryversion (id,clientid,knowledgeid,filename,contenttype,size,sha256,status,created,createdby,modified,modifiedby) VALUES (6,7,1,'k40.pdf','application/pdf',10,REPEAT('a',64),'ok','2026-12-01 08:00:00',1,'2026-12-01 08:00:00',1)", name)
        if done in (43, 44, 45):
            # The released 1.2.2 catalog and the states after 001 and 002: a stored message, its folder with the read state compared
            # and the worker's heartbeat keep their rows; nothing is counted, marked or checked yet.
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO mailmessage (id,clientid,mailboxid,sourcekey,source,receivedutc,attachmentcount,parsestatus,rawpath,rawsize,rawsha256,created)"
                " VALUES (7,7,1,REPEAT('c',64),'imap','2026-12-01 08:00:00',2,'complete','files/mail/x',1,REPEAT('d',64),'2026-12-01 08:00:00'); INSERT INTO mailworker (id,started,finished) VALUES (1,'2026-12-23 08:00:00',NULL);"
                " INSERT INTO mailfolder (id,clientid,mailboxid,name,flagmodseq,flagsync,created) VALUES (8,7,1,'INBOX',42,'2026-12-23 07:00:00','2026-12-01 08:00:00');"
                " INSERT INTO item (id,catid,shopid,shopcatid,shopenabled,clientid,lifecycle) VALUES (9,1,3,2,1,7,'discontinued')", name)
        if done == 46:
            # The state after 003: an archived item released as archive page keeps its row; no relation is invented.
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO item (id,catid,shopid,clientid,lifecycle,archivepublic) VALUES (10,1,0,7,'discontinued',1)", name)
        if done == 47:
            # The released 1.3.0 catalog: an item with numbers and a relation keeps its rows; no generation or alias is invented.
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO item (id,catid,shopid,clientid,sku,manufacturersku,gtin,specialprice) VALUES (11,1,0,7,'A-11','M-11','4006381333931',79.9),(12,1,0,7,'A-12','',NULL,NULL);"
                " INSERT INTO itemrelation (clientid,itemid,relateditemid,type,created) VALUES (7,11,12,'successor','2026-12-25 08:00:00')", name)
            # A public download and a gallery image of 1.3.0 keep their rows; no kind, language, revision or validity is invented.
            sql("INSERT INTO media (id,parentid,module,controller,type,title,url,ordering,clientid) VALUES (21,11,'items','item','download','Datenblatt','datenblatt.pdf',1,7),(22,11,'items','item','image','Foto','foto.jpg',1,7)", name)
        if done == 48:
            # The state after 001: an item with shop title, shop description and generation keeps them; no meta text is invented.
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO item (id,catid,shopid,clientid,title,shoptitle,shopdescriptionshort,generation) VALUES (13,1,0,7,'K13','Kaelte K13','<p>Leise</p>','G2')", name)
        if done == 52:
            # Attributes before 006: the same title twice on one item, a removed copy and an internal marker group keep their rows; no key or level is invented.
            sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO itematrset (id,parentid,title,clientid) VALUES (21,14,'Auslegungsverfahren',7),(22,14,'Technik',7);"
                " INSERT INTO itematr (id,parentid,atrsetid,title,value,ordering,clientid,deleted) VALUES (31,14,22,'Anschluss','G 1/2',1,7,0),(32,14,22,'Anschluss','G 3/4',2,7,0),(33,14,22,'Anschluss','G 1',3,7,1),(34,14,21,'Verfahren','A',1,7,0)", name)
        check(json.loads(cli(name, 'plan').stdout)['pending'] == ids[len(entries) + done:], 'Upgrade from 1.2.0/%03d plans the rest in order: ' % done + name)
        cli(name, 'apply')
        check(schema(name) == fresh and json.loads(cli(name, 'plan').stdout)['pending'] == [], 'Upgrade from 1.2.0/%03d equals the fresh schema: ' % done + name)
        check(sql("SELECT (SELECT COUNT(*) FROM sourceformat) + (SELECT COUNT(*) FROM sourcejob) + (SELECT COUNT(*) FROM sourcejobfile) + (SELECT COUNT(*) FROM sourcejobblock)", name).stdout.strip() == '0', '1.3.1-1.3.3/001 creates the source processing tables empty: ' + name)
        check(sql("SELECT COUNT(*) FROM sourcejobvalue", name).stdout.strip() == '0', '1.3.1-1.3.3/004 creates the record of item fields taken over empty: ' + name)
        check(sql("SELECT COUNT(*) FROM itematrconditiontext", name).stdout.strip() == '0', '1.3.1-1.3.3/008 creates the condition wording in further languages empty: ' + name)
        check(sql("SELECT COUNT(*) FROM itematrtitletext", name).stdout.strip() == '0', '1.3.1-1.3.3/009 creates the attribute and group titles in further languages empty: ' + name)
        if done == 39:
            check(sql("SELECT CONCAT_WS('|', (SELECT COALESCE(favicon, 'n') FROM shop WHERE id = 3), (SELECT CONCAT_WS(',', lifecycle, COALESCE(discontinuedate, 'n'), COALESCE(brandid, 'n'), COALESCE(seriesid, 'n')) FROM item WHERE id = 4),"
                      " (SELECT COALESCE(processid, 'n') FROM task WHERE id = 5), (SELECT COALESCE(mailmessageid, 'n') FROM libraryversion WHERE id = 6), (SELECT COUNT(*) FROM brand) + (SELECT COUNT(*) FROM itemlifecyclelog))", name).stdout.strip()
                  == 'n|active,n,n,n|n|n|0', '1.2.1-1.2.2 keeps existing rows with empty or default values and invents no brand or status history')
        if done in (43, 44, 45):
            # 003 gives no existing item an archive page, not even a discontinued one still assigned to its website.
            check(sql("SELECT CONCAT_WS('|', (SELECT CONCAT_WS(',', lifecycle, shopenabled, archivepublic) FROM item WHERE id = 9), (SELECT COUNT(*) FROM item))", name).stdout.strip()
                  == 'discontinued,1,0|1', '1.2.2-1.3.0/003 keeps items unchanged, publishes no archive page and adds no row: ' + name)
            check(sql("SELECT CONCAT_WS('|', (SELECT CONCAT_WS(',', attachmentcount, COALESCE(filecount, 'n'), COALESCE(serverdeleted, 'n')) FROM mailmessage WHERE id = 7), (SELECT CONCAT_WS(',', started, COALESCE(filecursor, 'n')) FROM mailworker),"
                      " (SELECT CONCAT_WS(',', flagmodseq, flagsync, COALESCE(deletedsync, 'n')) FROM mailfolder WHERE id = 8), (SELECT COUNT(*) FROM mailmessage) + (SELECT COUNT(*) FROM mailworker) + (SELECT COUNT(*) FROM mailfolder))", name).stdout.strip()
                  == '2,n,n|2026-12-23 08:00:00,n|42,2026-12-23 07:00:00,n|3', '1.2.2-1.3.0/001-002 keep messages, folders and the worker state, count, mark and check nothing and add no row: ' + name)
        if done in (43, 44, 45, 46):
            check(sql("SELECT COUNT(*) FROM itemrelation", name).stdout.strip() == '0', '1.2.2-1.3.0/004 creates the relations table empty: ' + name)
        if done == 46:
            check(sql("SELECT CONCAT_WS('|', (SELECT CONCAT_WS(',', lifecycle, archivepublic, deleted) FROM item WHERE id = 10), (SELECT COUNT(*) FROM item))", name).stdout.strip()
                  == 'discontinued,1,0|1', '1.2.2-1.3.0/004 keeps the items unchanged and invents no relation: ' + name)
        if done in (43, 44, 45, 46, 47, 48):
            check(sql("SELECT COUNT(*) FROM item WHERE metatitle IS NOT NULL OR metadescription IS NOT NULL", name).stdout.strip() == '0',
                  '1.3.0-1.3.1/003 leaves every meta title and description empty: ' + name)
            check(sql("SELECT COUNT(*) FROM item WHERE specialpricefrom IS NOT NULL OR specialpriceuntil IS NOT NULL", name).stdout.strip() == '0', '1.3.0-1.3.1/004 leaves every special price period open: ' + name)
            check(sql("SELECT COUNT(*) FROM item WHERE purchaseenabled IS NOT NULL OR salesenabled IS NOT NULL", name).stdout.strip() == '0',
                  '1.3.0-1.3.1/005 blocks no item for purchase or sale: ' + name)
            check(sql("SELECT CONCAT_WS('|', (SELECT COUNT(*) FROM pricelist), (SELECT COUNT(*) FROM itemprice))", name).stdout.strip() == '0|0', '1.3.0-1.3.1/007 creates the price list and list price tables empty: ' + name)
            check(sql("SELECT COUNT(*) FROM item WHERE producerid IS NOT NULL", name).stdout.strip() == '0', '1.3.0-1.3.1/008 names no production partner for any item: ' + name)
            check(sql("SELECT CONCAT_WS('|', (SELECT COUNT(*) FROM itemsupplier), (SELECT COUNT(*) FROM supplierterms))", name).stdout.strip() == '0|0', '1.3.0-1.3.1/009 creates the supplier tables empty: ' + name)
            check(sql("SELECT CONCAT_WS('|', (SELECT COUNT(*) FROM productimportlog), (SELECT COUNT(*) FROM productimportitem))", name).stdout.strip() == '0|0', '1.3.0-1.3.1/010 creates the import log tables empty: ' + name)
            check(sql("SELECT COUNT(*) FROM shop WHERE feedcondition IS NOT NULL", name).stdout.strip() == '0', '1.3.0-1.3.1/011 states no feed condition for any website: ' + name)
            check(sql("SELECT COUNT(*) FROM itemtext", name).stdout.strip() == '0', '1.3.0-1.3.1/012 creates the item text table empty: ' + name)
            check(sql("SELECT CONCAT_WS('|', (SELECT COUNT(*) FROM mailsuggest WHERE origin IS NOT NULL), (SELECT COUNT(*) FROM mailaiaccess WHERE autosuggest <> 0), (SELECT COUNT(*) FROM mailbox WHERE autosuggest <> 0))", name).stdout.strip() == '0|0|0',
                  '1.3.0-1.3.1/013 prepares no reply: every suggestion asked for, both switches off: ' + name)
            check(sql("SELECT COUNT(*) FROM itematr WHERE unitcode IS NOT NULL", name).stdout.strip() == '0', '1.3.0-1.3.1/014 sets no attribute unit: ' + name)
            check(sql("SELECT (SELECT COUNT(*) FROM itematrcondition) + (SELECT COUNT(*) FROM itematr WHERE conditionid IS NOT NULL OR sourcedatasetid IS NOT NULL OR origin IS NOT NULL OR sourceversionid IS NOT NULL OR reviewed IS NOT NULL)", name).stdout.strip() == '0', '1.3.0-1.3.1/015 sets no condition, source or check: ' + name)
            check(sql("SELECT (SELECT COUNT(*) FROM itematrtemplate) + (SELECT COUNT(*) FROM itematrtemplateline) + (SELECT COUNT(*) FROM item WHERE techgroupid IS NOT NULL)", name).stdout.strip() == '0', '1.3.0-1.3.1/016 adds no template and assigns no group: ' + name)
        if done == 48:
            check(sql("SELECT CONCAT_WS('|', (SELECT CONCAT_WS(',', title, shoptitle, shopdescriptionshort, generation) FROM item WHERE id = 13), (SELECT COUNT(*) FROM item))", name).stdout.strip()
                  == 'K13,Kaelte K13,<p>Leise</p>,G2|1', '1.3.0-1.3.1/003 keeps the item texts unchanged and adds no row: ' + name)
        if done in (43, 44, 45, 46, 47):
            check(sql("SELECT CONCAT_WS('|', (SELECT COUNT(*) FROM item WHERE generation IS NOT NULL), (SELECT COUNT(*) FROM itemalias))", name).stdout.strip() == '0|0',
                  '1.3.0-1.3.1/001 leaves every generation empty and creates the alias table empty: ' + name)
        if done == 47:
            check(sql("SELECT CONCAT_WS('|', (SELECT GROUP_CONCAT(CONCAT_WS(',', id, sku, manufacturersku, COALESCE(gtin, 'n')) ORDER BY id SEPARATOR ';') FROM item), (SELECT CONCAT_WS(',', itemid, relateditemid, type) FROM itemrelation))", name).stdout.strip()
                  == '11,A-11,M-11,4006381333931;12,A-12,,n|11,12,successor', '1.3.0-1.3.1/001 keeps items and relations unchanged: ' + name)
            check(sql("SELECT GROUP_CONCAT(CONCAT_WS(',', id, parentid, type, title, url, ordering, clientid, deleted, COALESCE(doctype, 'n'), COALESCE(language, 'n'), COALESCE(revision, 'n'), COALESCE(validfrom, 'n'), COALESCE(validuntil, 'n')) ORDER BY id SEPARATOR ';') FROM media", name).stdout.strip()
                  == '21,11,download,Datenblatt,datenblatt.pdf,1,7,0,n,n,n,n,n;22,11,image,Foto,foto.jpg,1,7,0,n,n,n,n,n', '1.3.0-1.3.1/002 keeps media rows unchanged and leaves every new fact empty: ' + name)
            check(sql("SELECT GROUP_CONCAT(COALESCE(specialprice, 'n') ORDER BY id) FROM item", name).stdout.strip() == '79.9000,n', '1.3.0-1.3.1/004 keeps the stored special prices: ' + name)
            # 005: no existing item becomes blocked for purchase or sale.
            check(sql("SELECT GROUP_CONCAT(CONCAT_WS(',', id, COALESCE(purchaseenabled, 'n'), COALESCE(salesenabled, 'n')) ORDER BY id SEPARATOR ';') FROM item", name).stdout.strip()
                  == '11,n,n;12,n,n', '1.3.0-1.3.1/005 leaves the purchase and sales approval of every item unset: ' + name)
        if done >= 43:
            check(sql("SELECT CONCAT_WS('|', (SELECT COUNT(*) FROM itematr WHERE attrkey IS NOT NULL OR instancekey IS NOT NULL OR datatype IS NOT NULL OR visibility IS NOT NULL OR activekey IS NOT NULL), (SELECT COUNT(*) FROM itematrset WHERE visibility IS NOT NULL))", name).stdout.strip() == '0|0',
                  '1.3.0-1.3.1/006 sets no attribute key, data type or visibility: ' + name)
        if done == 52:
            check(sql("SELECT GROUP_CONCAT(CONCAT_WS(',', id, atrsetid, title, value, deleted) ORDER BY id SEPARATOR ';') FROM itematr", name).stdout.strip()
                  == '31,22,Anschluss,G 1/2,0;32,22,Anschluss,G 3/4,0;33,22,Anschluss,G 1,1;34,21,Verfahren,A,0', '1.3.0-1.3.1/006 keeps repeated, removed and internal attributes unchanged: ' + name)
        if done == 38:
            check(sql("SELECT CONCAT_WS('|', tone, state, instruction, text, basis = REPEAT('b',64), COALESCE(notes, 'none'), COALESCE(previous, 'none')) FROM mailsuggest", name).stdout.strip() == 'short|done|Lieferzeit offen|Guten Tag|1|none|none', 'A suggestion of 1.2.0 keeps its data and gets no notes or earlier version')
        if done == 28:
            check(sql("SELECT CONCAT_WS('|', tone, state, COALESCE(instruction, 'none'), COALESCE(basis, 'none')) FROM mailsuggest", name).stdout.strip() == 'short|queued|none|none', 'A suggestion of 028 keeps its data and gets no note')
        if done == 29:
            check(sql("SELECT CONCAT_WS('|', tone, state, instruction, text, COALESCE(basis, 'none')) FROM mailsuggest", name).stdout.strip() == 'short|done|Lieferzeit offen|Guten Tag|none', 'A suggestion of 029 keeps text and note and gets no basis')
        if done == 30:
            check(sql("SELECT CONCAT_WS('|', state, text, basis = REPEAT('b',64), COALESCE(sources, 'none'), COALESCE(rights, 'none')) FROM mailsuggest", name).stdout.strip() == 'done|Guten Tag|1|none|none', 'A suggestion of 030 keeps its basis, without sources or rights marker')
            check(sql("SELECT (SELECT COUNT(*) FROM mailaisource) + (SELECT COUNT(*) FROM libraryversion) + (SELECT COUNT(*) FROM librarycontent) + (SELECT COUNT(*) FROM mailattachmenttext)", name).stdout.strip() == '0', 'The update releases nothing and creates no rows')
        if done == 31:
            kept = sql("SELECT GROUP_CONCAT(CONCAT_WS('|', k.id, k.readers, COALESCE(k.answers, 'n'), COALESCE(k.external, 'n'), COALESCE(k.send, 'n'), k.manufacturer = '', k.doctype = '', k.unclear = '', f.audience, f.external, COALESCE(f.send, 'n'), f.revision) ORDER BY k.id)"
                       " FROM librarydocument k JOIN libraryversion f ON f.knowledgeid = k.id", name).stdout.strip()
            check(kept == '1|email|n|n|n|1|1|1|customer|1|n|3,2|email|n|n|n|1|1|1|internal|0|n|1', 'Knowledge of 031: same releases and revisions, the reach it had, nothing else decided: ' + kept)
            check(sql("SELECT CONCAT((SELECT COUNT(*) FROM libraryfolder), '|', (SELECT COUNT(*) FROM libraryplace), '|', (SELECT CONCAT_WS(',', fileid, action, COALESCE(knowledgeid, 'n'), COALESCE(folderid, 'n')) FROM librarylog))", name).stdout.strip() == '0|0|1,released,n,n',
                  'No guessed folders or places; the log stays as it was')
        if done == 32:
            check(sql("SELECT CONCAT((SELECT COUNT(*) FROM librarypackage), '|', (SELECT COUNT(*) FROM librarypackageitem), '|', (SELECT CONCAT_WS(',', k.readers, f.name, f.send) FROM librarydocument k JOIN libraryplace p ON p.knowledgeid = k.id JOIN libraryfolder f ON f.id = p.folderid))", name).stdout.strip() == '0|0|staff,Maxa,1',
                  'Documents of 032 keep their folders and decisions; no package is created')
        if done == 33:
            check(sql("SELECT GROUP_CONCAT(CONCAT_WS('|', id, filename, COALESCE(mailattachmentid, 'n'), COALESCE(path, 'n'), COALESCE(knowledgefileid, 'n'), COALESCE(knowledgerevision, 'n')) ORDER BY id) FROM maildraftfile", name).stdout.strip()
                  == '1|Angebot.pdf|n|files/mail/x/draft/1/e|n|n,2|Weitergeleitet.pdf|5|n|n|n', 'Draft files of 033 stay as they were; none becomes a document')
        if done == 34:
            versions = sql("SELECT GROUP_CONCAT(CONCAT_WS('|', v.id, v.clientid, v.knowledgeid, v.language, v.sha256 = REPEAT('a',64), COALESCE(v.audience, 'n'), COALESCE(v.send, 'n'), COALESCE(v.withdrawn, 'n'), v.revision, d.readers, COALESCE(d.record, 'n'), c.id IS NOT NULL) ORDER BY v.id)"
                           " FROM libraryversion v JOIN librarydocument d ON d.id = v.knowledgeid LEFT JOIN librarycontent c ON c.clientid = v.clientid AND c.sha256 = v.sha256 AND c.size = v.size", name).stdout.strip()
            check(versions == '5|7|4|de|1|customer|1|n|4|staff|n|1,6|7|4|en|0|n|n|2026-12-04 08:00:00|2|staff|n|1,8|8|9|de|1|n|n|n|1|email|n|1',
                  'Versions of 034 keep ids, tenants, languages, hashes, releases, withdrawal and revisions, each with its content: ' + versions)
            check(sql("SELECT CONCAT((SELECT GROUP_CONCAT(CONCAT_WS('|', clientid, size, contenttype) ORDER BY clientid, sha256) FROM librarycontent), '#', (SELECT COUNT(*) FROM libraryuse))", name).stdout.strip()
                  == '7|10|application/pdf,7|11|application/pdf,8|12|application/zip#0', 'One content per tenant and hash, also for the same bytes in two tenants; no use is invented')
            check(sql("SELECT CONCAT_WS('#', (SELECT GROUP_CONCAT(CONCAT_WS('|', id, COALESCE(parentid, 'n'), name) ORDER BY id) FROM libraryfolder), (SELECT CONCAT_WS('|', knowledgeid, folderid) FROM libraryplace),"
                      " (SELECT CONCAT_WS('|', fileid, page, text) FROM librarypassage), (SELECT CONCAT_WS('|', fileid, knowledgeid, action) FROM librarylog), (SELECT CONCAT_WS('|', p.name, i.knowledgeid) FROM librarypackage p JOIN librarypackageitem i ON i.packageid = p.id),"
                      " (SELECT CONCAT_WS('|', d.id, d.knowledgefileid, d.knowledgerevision, v.filename) FROM maildraftfile d JOIN libraryversion v ON v.id = d.knowledgefileid))", name).stdout.strip()
                  == '3|n|Bergcold,4|3|alt#4|4#5|1|K40 Seite#6|4|withdrawn#K40 Angebot|4#3|5|4|k40.pdf', 'Folders, places, text, log, packages and the draft bound to its version stay under the new names')
            check('foreign key' in sql("INSERT INTO libraryversion (clientid,knowledgeid,filename,contenttype,size,sha256,status,created,createdby,modified,modifiedby) VALUES (7,4,'x.pdf','application/pdf',1,REPEAT('9',64),'ok',NOW(),1,NOW(),1)", name, success=False).stderr.lower(),
                  'A version needs a recorded content of its own tenant')

    selection_sql = (root/'install/config/migrations'/ids[5]).read_text()
    selection_first = re.search(r'CREATE TABLE `selectionconfiguration`.*?;', selection_sql, re.S)[0]
    mail_first = re.search(r'CREATE TABLE `mailbox`.*?;', (root/'install/config/migrations'/ids[6]).read_text(), re.S)[0]
    imap_first = re.search(r'ALTER TABLE `permission`.*?;', (root/'install/config/migrations'/ids[7]).read_text(), re.S)[0]
    drafts = re.sub(r'--[^\n]*', '', (root/'install/config/migrations'/ids[43]).read_text())
    drafts_first = re.search(r'CREATE TABLE `pagedraft`.*?;', drafts, re.S)[0]
    for name, existing, count in [('selection_partial', selection_first, 5), ('selection_conflict', 'CREATE TABLE selectionrevision (id int PRIMARY KEY);', 5), ('mail_partial', mail_first, 6), ('mail_conflict', 'CREATE TABLE mailattachment (id int PRIMARY KEY);', 6),
                                  ('imap_partial', imap_first, 7), ('imap_column', 'ALTER TABLE mailmessage ADD COLUMN searchtext text;', 7), ('imap_index', 'ALTER TABLE mailbox ADD KEY sync_due (clientid);', 7), ('imap_conflict', 'CREATE TABLE mailworker (id int PRIMARY KEY);', 7),
                                  ('drafts_partial', drafts_first, 43), ('drafts_complete', drafts, 43), ('drafts_conflict', 'CREATE TABLE pagedraftblock (id int PRIMARY KEY);', 43),
                                  ('brand_conflict', 'CREATE TABLE brand (id int PRIMARY KEY);', 47), ('suggest_column', 'ALTER TABLE mailsuggest ADD COLUMN notes text;', 45), ('task_column', 'ALTER TABLE task ADD COLUMN processid int;', 48),
                                  ('search_fulltext', 'ALTER TABLE mailmessage ADD FULLTEXT KEY message_search (subject);', 8),
                                  ('bulk_constraint', 'CREATE TABLE fk_target (id int PRIMARY KEY); CREATE TABLE fk_probe (id int, CONSTRAINT mailai_bulk FOREIGN KEY (id) REFERENCES fk_target (id));', 26)]:
        prepared(name, count=count)
        before = history(name)
        sql(existing, name)
        state = schema(name)
        check('ambiguous' in cli(name, 'apply', success=False).stderr, 'Unrecorded selection/mail objects block before DDL: '+name)
        check(history(name) == before and schema(name) == state, 'Selection/mail conflict changes no schema or migration history: '+name)

    # Duplicate IMAP locations make the third 1.2.0/001 statement fail after earlier DDL committed.
    prepared('imap_failed', count=7)
    sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO mailbox (id,clientid,name,address,created) VALUES (1,7,'Box','box@example.invalid','2026-01-01 00:00:00')", 'imap_failed')
    for n in (1, 2):
        sql("SET FOREIGN_KEY_CHECKS=0; INSERT INTO mailmessage (clientid,mailboxid,sourcekey,source,folder,uidvalidity,uid,receivedutc,parsestatus,rawpath,rawsize,rawsha256,created) VALUES (7,1,REPEAT('%d',64),'imap','INBOX',1,1,'2026-01-01 00:00:00','complete','x',1,REPEAT('a',64),'2026-01-01 00:00:00')" % n, 'imap_failed')
    check('migration_failed' in cli('imap_failed', 'apply', success=False).stderr, 'Interrupted 1.2.0/001 is reported as failed')
    check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id = '1.1.9-1.2.0/001-mail-imap-sync.sql'", 'imap_failed').stdout.strip() == 'failed', 'Failed 1.2.0/001 durably recorded')
    state = schema('imap_failed')
    check('unresolved_migration' in cli('imap_failed', 'apply', success=False).stderr and schema('imap_failed') == state, 'Failed 1.2.0/001 is never retried automatically')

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

    # 036 interrupted after its first or second statement: nobody becomes an operator (only 038 adds the read column),
    # active administrators keep the update page as in 1.1.9, nothing retries.
    load = '''set_include_path($argv[1]."/library".PATH_SEPARATOR.get_include_path());spl_autoload_register(function($c){if($p=stream_resolve_include_path(str_replace("_","/",$c).".php"))require_once $p;});$config=(new Zend_Config_Ini($argv[2],"test"))->resources->db->toArray();$db=Zend_Db::factory($config["adapter"],$config["params"]);'''
    interrupt = load+'''require $argv[1]."/tools/migrations/Migrator.php";$m=new DewawiSqlMigrator($db,$argv[1]."/install/config/migrations");$m->locked(function()use($m,$db,$argv){$m->apply(null,function()use($db,$argv){if($db->fetchOne("SELECT statement_number FROM dewawi_schema_migration WHERE status='started'")==$argv[3])exit(77);});});'''
    operators = load+'''foreach($db->fetchAll("SELECT * FROM user ORDER BY id") as $u)echo DEEC_SystemOperator::account($u)?1:0,DEEC_SystemOperator::updater($u,true)?1:0;echo DEEC_UpdateDatabase::operatorReady($db)?1:0;'''
    for stop, values in [(2, 'null,null,null'), (3, '1,0,1')]:
        name = 'operator_after_%d' % (stop - 1)
        prepared(name, count=42)
        sql("INSERT INTO user (id,password,admin,clientid,activated) VALUES (2,'fixture',0,1,1),(3,'fixture',1,1,0)", name)
        result = subprocess.run(['php', '-r', interrupt, str(c['mirror']), str(work/(name+'.ini')), str(stop)], capture_output=True, text=True)
        check(result.returncode == 77, '036 interrupted after statement %d: %s' % (stop - 1, result.stderr))
        check(sql("SELECT status,statement_number FROM dewawi_schema_migration WHERE migration_id = '1.1.9-1.2.0/036-user-operator.sql'", name).stdout.strip() == 'started\t%d' % stop, '036 interruption retains its M1 state: '+name)
        check(sql("SELECT GROUP_CONCAT(IFNULL(operator,'null') ORDER BY id) FROM user", name).stdout.strip() == values, '036 interruption leaves the expected operator values: '+name)
        result = subprocess.run(['php', '-r', operators, str(c['mirror']), str(work/(name+'.ini'))], capture_output=True, text=True)
        check(result.stdout == '0100001', 'Only the active administrator keeps the update page, nobody is an operator, after an interrupted 036: '+name+' '+result.stdout+result.stderr)
        before = history(name)
        check('unresolved_migration' in cli(name, 'apply', success=False).stderr and history(name) == before, 'Interrupted 036 waits for manual review: '+name)

    prepared('geo_registered', count=4); before = history('geo_registered'); coordinates = positions('geo_registered')
    cli('geo_registered', 'apply')
    check(positions('geo_registered') == coordinates, 'Successful complete catalog preserves historical positions')
    check(before.splitlines()[-1] in history('geo_registered').splitlines(), 'Already completed geocoding history preserved')

    historical_update = subprocess.check_output(['git', 'show', '9a4be649:install/config/update-1.1.7-1.1.8.sql'], cwd=root).decode()
    historical_email = '-- BEGIN durable email suppression'+historical_update.split('-- BEGIN durable email suppression', 1)[1]
    ddl = historical_email.split('-- Deleted rows', 1)[0]
    partial_backfill = historical_email.split('INSERT INTO `email_suppression_event`', 1)[0]

    def email_snapshot(name):
        return schema(name), subprocess.check_output(['mariadb-dump', '--no-defaults', '--socket='+c['db_socket'], '-uroot', '--no-create-info', '--skip-comments', '--compact', '--order-by-primary', name])

    # Exercise the real application release operation and, separately, 005's DML invariants.
    php_email = r'''set_include_path($argv[1]."/library".PATH_SEPARATOR.get_include_path());spl_autoload_register(function($c){if($p=stream_resolve_include_path(str_replace("_","/",$c).".php"))require_once $p;});$db=new PDO("mysql:unix_socket=".$argv[2].";dbname=".$argv[3],"root","",[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES'");if($argv[4]==="release"){(new DEEC_Emailsuppression($db))->release(7,"released@example.invalid","Verified synthetic release",42);}else{require $argv[1]."/tools/migrations/Inspector.php";$statements=DewawiMigrationInspector::statements(file_get_contents($argv[1]."/install/config/migrations/1.1.8-1.1.9/005-email-suppression.sql"));foreach(array_slice($statements,5,3)as $statement)$db->query($statement)->closeCursor();}'''

    def email_operation(name, mode):
        subprocess.run(['php', '-r', php_email, str(root), c['db_socket'], name, mode], check=True, capture_output=True, text=True)

    email_cases = [
        ('email_column', 'ALTER TABLE emailmessage ADD COLUMN senderclientid int DEFAULT NULL;'),
        ('email_table', re.search(r'CREATE TABLE IF NOT EXISTS `email_suppression` .*?;', historical_email, re.S)[0]),
        ('email_ddl', ddl),
        ('email_no_audit', partial_backfill),
        ('email_complete', historical_email),
        ('email_released', historical_email),
    ]
    for name, preinstalled in email_cases:
        prepared(name, count=4)
        sql("INSERT INTO email (parentid,email,password,clientid,suppressed,suppressionreason,deleted) VALUES (1,'BLOCKED@example.invalid','fixture',7,1,'manual',1),(2,'released@example.invalid','fixture',7,1,'manual',0),(3,'blocked@example.invalid','fixture',8,0,NULL,0)", name)
        sql(preinstalled, name)
        if name == 'email_released':
            email_operation(name, 'release')
        before = history(name), email_snapshot(name)
        for _ in range(2):
            check('ambiguous' in cli(name, 'apply', success=False).stderr, 'Historical manual email state blocked before DDL/DML: '+name)
        check((history(name), email_snapshot(name)) == before, 'Historical schema, source data, suppression, release, audit, marker and history unchanged: '+name)
        check(sql("SELECT COUNT(*) FROM dewawi_schema_migration WHERE migration_id LIKE '%005-%'", name).stdout.strip() == '0', 'Manual email block receives no invented history: '+name)
        if name == 'email_no_audit':
            # Isolated final-statement check, not a recovery path: missing audit must reject readiness.
            marker = (root/'install/config/migrations'/ids[4]).read_text().split('-- M1 uses strict SQL mode', 1)[1]
            marker = marker[marker.index('INSERT INTO `email_suppression_state`'):]
            check(sql("SET SESSION sql_mode='STRICT_ALL_TABLES';\n"+marker, name, success=False).returncode != 0, '005 final marker rejects missing audit evidence')
            check(not sql('SELECT * FROM email_suppression_state', name).stdout.strip(), 'Missing audit never permits a readiness marker')
        if name == 'email_released':
            durable = sql('SELECT * FROM email_suppression ORDER BY clientid,email', name).stdout
            audit = sql('SELECT * FROM email_suppression_event ORDER BY id', name).stdout
            # Test the actual DML clauses on an obsolete source without invoking/replaying M1.
            sql("UPDATE email SET suppressed=1,deleted=1 WHERE clientid=7 AND email='released@example.invalid'", name)
            email_operation(name, 'backfill-dml')
            check(sql('SELECT * FROM email_suppression ORDER BY clientid,email', name).stdout == durable, '005 DML preserves durable suppression/release fields, actor, reason and timestamps')
            check(sql('SELECT * FROM email_suppression_event ORDER BY id', name).stdout == audit, '005 DML does not duplicate or replace existing audit records')
            check(sql("SELECT suppressed,suppressionreason,suppresseddate FROM email WHERE clientid=7 AND email='released@example.invalid'", name).stdout.strip() == '0\tNULL\tNULL', '005 DML cannot resurrect a proven release from deleted obsolete source')

    prepared('email_invalid', count=4)
    sql("INSERT INTO email (parentid,email,password,clientid,suppressed) VALUES (1,'ü@example.invalid','fixture',7,1)", 'email_invalid')
    check('migration_failed' in cli('email_invalid', 'apply', success=False).stderr, 'Unsupported normalization cannot record M1 success')
    check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id LIKE '%005-%'", 'email_invalid').stdout.strip() == 'failed', 'Failed email completion durably blocked')
    check(not sql('SELECT * FROM email_suppression_state', 'email_invalid').stdout.strip(), 'Failed backfill never enables dispatch')
    check('unresolved_migration' in cli('email_invalid', 'apply', success=False).stderr, 'Failed backfill never retried')
    catalog()
    print('PASS: real 001-007, 1.2.0/001-038, 1.2.1/001, 1.2.2/001-004, 1.3.0/001-004, 1.3.1/001-016 and 1.3.3/001-009 catalog, complete schema equality, unrecorded/partial/fresh states, DDL interruption, coordinate preservation and suppression backfill', flush=True)
