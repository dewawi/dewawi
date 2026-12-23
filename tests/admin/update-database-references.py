"""U3B: new empty tables with foreign keys in the browser, engine refusals, changes before the start and the actual catalog."""
import hashlib
import json
import subprocess
import time
from pathlib import Path


def run(c, h):
    check, sql, request, source, work = [c[k] for k in ['check', 'sql', 'request', 'source', 'work']]
    fresh, get, post, evidence, cli_args, state, writable, paused = [h[k] for k in ['fresh', 'get', 'post', 'evidence', 'cli_args', 'assert_state', 'writable', 'paused']]
    catalog, columns, route, history, accepted, browser_run, refused_start, terminal_flow = [h[k] for k in ['catalog', 'columns', 'route', 'history', 'accepted', 'browser_run', 'refused_start', 'terminal_flow']]
    parent = ("CREATE TABLE ref_parent (id int(11) NOT NULL AUTO_INCREMENT, clientid int(11) NOT NULL, code varchar(8) NOT NULL DEFAULT 'a', uid int(10) unsigned DEFAULT NULL,"
              " PRIMARY KEY (id), UNIQUE KEY client_id (clientid, id), KEY code (code)) ENGINE=InnoDB; INSERT INTO ref_parent (clientid) VALUES (7), (8);"
              " CREATE TABLE ref_other (id int PRIMARY KEY, pid int, CONSTRAINT ref_taken FOREIGN KEY (pid) REFERENCES tenant_fixture (id)) ENGINE=InnoDB;")
    child = ("CREATE TABLE ref_child (id int(11) NOT NULL AUTO_INCREMENT, clientid int(11) NOT NULL, parentid int(11) NOT NULL, tenantid int(11) DEFAULT NULL,"
             " PRIMARY KEY (id), KEY client_parent (clientid, parentid),"
             " CONSTRAINT ref_child_parent FOREIGN KEY (clientid, parentid) REFERENCES ref_parent (clientid, id) ON DELETE CASCADE ON UPDATE RESTRICT,"
             " CONSTRAINT ref_child_tenant FOREIGN KEY (tenantid) REFERENCES tenant_fixture (id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;")
    folder = ("CREATE TABLE ref_folder (id int(11) NOT NULL AUTO_INCREMENT, parentid int(11) DEFAULT NULL, childid int(11) NOT NULL, PRIMARY KEY (id),"
              " CONSTRAINT ref_folder_parent FOREIGN KEY (parentid) REFERENCES ref_folder (id) ON DELETE RESTRICT ON UPDATE RESTRICT,"
              " CONSTRAINT ref_folder_child FOREIGN KEY (childid) REFERENCES ref_child (id) ON DELETE NO ACTION) ENGINE=InnoDB;")

    def setup(): sql(parent, c['database'])

    def constraints():
        return sql("SELECT GROUP_CONCAT(CONCAT(CONSTRAINT_NAME,':',REFERENCED_TABLE_NAME,':',DELETE_RULE,':',UPDATE_RULE) ORDER BY CONSTRAINT_NAME) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME LIKE 'ref\\_%'", c['database'])

    def refused(query):
        return subprocess.run(['mariadb', '--no-defaults', '--socket='+str(work/'mysql.sock'), '-uroot', c['database']], input=query, capture_output=True, text=True).returncode != 0

    def hold(query, seconds):
        holder = subprocess.Popen(['mariadb', '--no-defaults', '--socket='+str(work/'mysql.sock'), '-uroot', c['database'], '-e', 'START TRANSACTION; '+query+' DO SLEEP('+str(seconds)+'); COMMIT'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(100):
            if 'SLEEP('+str(seconds)+')' in sql('SHOW FULL PROCESSLIST'): break
            time.sleep(.03)
        return holder

    # References to an existing table (single and composite), to the table itself and to a table created earlier in the
    # plan, followed by an instant addition: one browser run; the constraints exist and are enforced.
    catalog([('001-references-create.sql', child+'\n'+folder), ('002-references-extend.sql', 'ALTER TABLE ref_child ADD COLUMN note varchar(20) NULL AFTER parentid;')]); setup()
    check(route() == 'http', 'New tables with verified foreign keys not eligible')
    browser_run('id,clientid,parentid,note,tenantid', 'ref_child')
    check(constraints() == 'ref_child_parent:ref_parent:CASCADE:RESTRICT,ref_child_tenant:tenant_fixture:SET NULL:RESTRICT,ref_folder_child:ref_child:NO ACTION:RESTRICT,ref_folder_parent:ref_folder:RESTRICT:RESTRICT,ref_taken:tenant_fixture:RESTRICT:RESTRICT', 'Foreign keys not created as defined: '+constraints())
    check(refused('INSERT INTO ref_child (clientid, parentid) VALUES (7, 999)') and refused('INSERT INTO ref_folder (parentid, childid) VALUES (999, 1)'), 'Foreign keys not enforced')
    sql('INSERT INTO ref_child (clientid, parentid, tenantid) VALUES (7, 1, 8); DELETE FROM tenant_fixture WHERE id=8; DELETE FROM ref_parent WHERE id=1', c['database'])
    check(sql('SELECT COUNT(*) FROM ref_child', c['database']) == '0', 'Referential actions not applied')

    # Definitions the engine refuses, or that are outside the verified form, stay on the terminal before any approval.
    for content, reason in [('CREATE TABLE ref_bad (id int PRIMARY KEY, pid bigint, CONSTRAINT ref_bad_p FOREIGN KEY (pid) REFERENCES ref_parent (id));', 'prerequisites'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, pid int unsigned, CONSTRAINT ref_bad_p FOREIGN KEY (pid) REFERENCES ref_parent (id));', 'prerequisites'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, u int unsigned, CONSTRAINT ref_bad_p FOREIGN KEY (u) REFERENCES ref_parent (uid));', 'prerequisites'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, a int, b int, CONSTRAINT ref_bad_p FOREIGN KEY (a, b) REFERENCES ref_parent (id, clientid));', 'prerequisites'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, a int, CONSTRAINT ref_bad_p FOREIGN KEY (a) REFERENCES ref_parent (nope));', 'prerequisites'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, a int, CONSTRAINT ref_bad_p FOREIGN KEY (a) REFERENCES ref_missing (id));', 'prerequisites'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, a int, CONSTRAINT ref_taken FOREIGN KEY (a) REFERENCES ref_parent (id));', 'prerequisites'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, a int, b int, CONSTRAINT ref_bad_p FOREIGN KEY (a) REFERENCES ref_parent (id), CONSTRAINT ref_bad_p FOREIGN KEY (b) REFERENCES ref_parent (id));', 'prerequisites'),
                            ("CREATE TABLE ref_bad (id int PRIMARY KEY, c varchar(8), CONSTRAINT ref_bad_p FOREIGN KEY (c) REFERENCES ref_parent (code));", 'prerequisites'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, a int NOT NULL, CONSTRAINT ref_bad_p FOREIGN KEY (a) REFERENCES ref_parent (id) ON DELETE SET NULL);', 'ddl'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, a int, CONSTRAINT ref_bad_p FOREIGN KEY (a) REFERENCES ref_parent (id) ON DELETE SET DEFAULT);', 'ddl'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, a int, CONSTRAINT ref_bad_p FOREIGN KEY (a) REFERENCES ref_parent (id) MATCH FULL);', 'ddl'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, a int, FOREIGN KEY (a) REFERENCES ref_parent (id));', 'ddl'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, a int REFERENCES ref_parent (id));', 'ddl'),
                            ('CREATE TABLE ref_bad (id int PRIMARY KEY, a int, CONSTRAINT ref_bad_p FOREIGN KEY (a) REFERENCES ref_parent (id)) ENGINE=MyISAM;', 'ddl'),
                            ('ALTER TABLE ref_parent ADD CONSTRAINT ref_bad_p FOREIGN KEY (uid) REFERENCES tenant_fixture (id);', 'ddl')]:
        fresh(content); setup()
        check(route() == reason, 'Expected '+reason+' for '+content+': '+route())
    for definition in ['(id int PRIMARY KEY) ENGINE=MyISAM', '(id int PRIMARY KEY) PARTITION BY HASH(id) PARTITIONS 2']:
        fresh('CREATE TABLE ref_bad (id int PRIMARY KEY, a int, CONSTRAINT ref_bad_p FOREIGN KEY (a) REFERENCES ref_special (id));')
        sql('CREATE TABLE ref_special '+definition, c['database'])
        check(route() == 'prerequisites', 'Unsupported referenced table eligible: '+definition)
    # The terminal still runs definitions the engine accepts but the browser does not verify.
    terminal_flow('CREATE TABLE ref_bad (id int PRIMARY KEY, a int, FOREIGN KEY (a) REFERENCES ref_parent (id));', 'ddl', True, setup)
    # Creation order: a reference to a table created only later in the plan names that step.
    catalog([('001-references-early.sql', 'CREATE TABLE ref_early (id int PRIMARY KEY, lateid int, CONSTRAINT ref_early_late FOREIGN KEY (lateid) REFERENCES ref_late (id));'), ('002-references-late.sql', 'CREATE TABLE ref_late (id int PRIMARY KEY);')])
    body = get()
    check(route(body) == 'prerequisites' and '<span data-update-route-step>(References early)</span>' in body, 'Reference to a later table not refused with its step')

    # Changed between preparation and start: no acceptance, the approved terminal alternative stays available.
    for change in ['ALTER TABLE ref_parent DROP KEY client_id', 'CREATE TABLE ref_clash (id int PRIMARY KEY, pid int, CONSTRAINT ref_child_tenant FOREIGN KEY (pid) REFERENCES tenant_fixture (id))']:
        fresh(child); setup(); post('prepare'); data = evidence()
        sql(change, c['database'])
        post('run', data); state('approved')
        check(accepted() == '0' and not paused() and writable() and 'id="update-command"' in get() and not sql("SHOW TABLES LIKE 'ref_child'", c['database']), 'Changed prerequisite reached acceptance: '+change)
        post('cancel'); state('cancelled')

    # Open transactions on the referenced tables do not delay the new table (no lock on them); a later instant addition
    # on a table held by a transaction gives up after the bounded wait: the verified prefix stays, nothing is replayed.
    catalog([('001-references-create.sql', child), ('002-references-extend.sql', 'ALTER TABLE tenant_fixture ADD COLUMN note int;')]); setup()
    check(route() == 'http', 'Partial plan route')
    post('prepare'); data = evidence()
    holder = hold("SELECT COUNT(*) FROM ref_parent; UPDATE tenant_fixture SET balance=balance WHERE id=7; SELECT COUNT(*) FROM tenant_fixture;", 15)
    try:
        started = time.monotonic(); refused_start(data, 'id,balance')
        check(time.monotonic()-started < 12, 'Lock wait not bounded')
    finally: holder.terminate(); holder.wait(timeout=10)
    check(history('001-references-create.sql') == 'completed' and history('002-references-extend.sql') == 'failed' and constraints().count('ref_child_') == 2, 'Partial plan history or schema wrong')
    check(sql("SELECT COUNT(*) FROM dewawi_schema_migration WHERE migration_id LIKE '%001-references-create.sql'", c['database']) == '1', 'Completed step recorded twice')
    fresh(child); setup(); post('prepare'); data = evidence()
    holder = hold("SELECT COUNT(*) FROM ref_parent; UPDATE tenant_fixture SET balance=balance WHERE id=7;", 15)
    try:
        started = time.monotonic(); post('run', data); state('completed')
        check(time.monotonic()-started < 8 and writable() and not paused(), 'Open transactions on referenced tables delayed the new table')
    finally: holder.terminate(); holder.wait(timeout=10)

    # Mixed plan: data transfer after the new tables needs the terminal; the page names that step.
    catalog([('001-references-create.sql', child), ('002-references-data.sql', 'UPDATE tenant_fixture SET balance=balance+1;')]); setup()
    body = get()
    check(route(body) == 'data' and '<span data-update-route-step>(References data)</span>' in body, 'Mixed plan route or step missing')
    post('prepare'); data = evidence(); post('run', data); state('approved')
    check(accepted() == '0' and subprocess.run(cli_args(data), capture_output=True, timeout=60).returncode == 0 and constraints().count('ref_child_') == 2, 'Mixed plan terminal run failed')

    # The actual catalog, step by step from release 1.1.8: each step takes the route the page names; the browser runs every
    # eligible one. The resulting schema equals one technical run of the complete catalog.
    registry = json.loads(c['original_catalog'])
    steps = [(t['from']+'-'+t['to'], m) for t in registry['transitions'] for m in t['migrations']]
    root = source/'install/config/migrations'

    def publish(count):
        for path in root.glob('*/*.sql'): path.unlink()
        chosen, transitions = {d+'/'+m['file'] for d, m in steps[:count]}, []
        for t in registry['transitions']:
            kept = [m for m in t['migrations'] if t['from']+'-'+t['to']+'/'+m['file'] in chosen]
            if kept: transitions.append(dict(t, migrations=kept))
        for name in chosen: (root/name).write_bytes(c['original_files'][Path(name)])
        (root/'registry.json').write_text(json.dumps(dict(registry, transitions=transitions)))

    def schema():
        rows = [sql("SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME NOT LIKE 'dewawi\\_%' ORDER BY 1, 3", c['database']),
                sql("SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME NOT LIKE 'dewawi\\_%' ORDER BY 1, 2, 3", c['database']),
                sql("SELECT r.CONSTRAINT_NAME, r.TABLE_NAME, r.REFERENCED_TABLE_NAME, r.DELETE_RULE, r.UPDATE_RULE, k.COLUMN_NAME, k.REFERENCED_COLUMN_NAME, k.ORDINAL_POSITION FROM information_schema.REFERENTIAL_CONSTRAINTS r JOIN information_schema.KEY_COLUMN_USAGE k ON k.CONSTRAINT_SCHEMA=r.CONSTRAINT_SCHEMA AND k.CONSTRAINT_NAME=r.CONSTRAINT_NAME AND k.TABLE_NAME=r.TABLE_NAME WHERE r.CONSTRAINT_SCHEMA=DATABASE() ORDER BY 1, 8", c['database'])]
        return hashlib.sha256('\n'.join(rows).encode()).hexdigest()

    fresh(full=True); routes = {}
    for count in range(1, len(steps)+1):
        publish(count); step = steps[count-1][0]+'/'+steps[count-1][1]['file']
        routes[step] = route()
        post('prepare'); data = evidence(); post('run', data)
        if routes[step] == 'http': state('completed')
        else:
            state('approved')
            result = subprocess.run(cli_args(data), capture_output=True, text=True, timeout=120)
            check(result.returncode == 0, 'Terminal step failed: '+step+' '+result.stderr)
        if step.endswith('/038-user-system-operator.sql'):
            # Nobody is operator after 038: maintenance stays until the server operator designates one.
            check(history(steps[count-1][1]['file']) == 'completed' and paused() and not writable(), 'Maintenance ended without a designated operator')
            sql('UPDATE user SET systemoperator=1 WHERE id=42', c['database'])
        check(history(steps[count-1][1]['file']) == 'completed' and writable() and not paused(), 'Catalog step not completed: '+step)
    walked = schema()
    browser = sorted(s for s, r in routes.items() if r == 'http')
    for step in ['1.1.8-1.1.9/007-mail-inbox.sql', '1.1.9-1.2.0/018-mail-ai-hints.sql', '1.1.9-1.2.0/019-mail-ai-access.sql', '1.1.9-1.2.0/022-mail-move.sql', '1.1.9-1.2.0/023-mail-ai-failures.sql', '1.1.9-1.2.0/027-mail-follow-up.sql', '1.1.9-1.2.0/028-mail-reply-suggestion.sql', '1.1.9-1.2.0/031-mail-knowledge.sql', '1.1.9-1.2.0/037-page-drafts.sql']:
        check(step in browser, 'Catalog step with new tables and foreign keys not run in the browser: '+step+' '+str(routes.get(step)))
    print('U3B catalog routes: '+', '.join(s+'='+r for s, r in routes.items()))
    # Migrations after the newest release snapshot, prepared as one plan over that release, take the route the page names
    # (the browser only if every step is eligible, unless the plan is too large) and give the schema of the walk.
    newest = max((json.loads(f.read_text()) for f in (source/'tools/migrations/snapshots').glob('*.json')), key=lambda s: tuple(map(int, s['version'].split('.'))))
    released = len(newest['migrations'])
    check([m['id'] for m in newest['migrations']] == [d+'/'+m['file'] for d, m in steps[:released]], 'Snapshot '+newest['version']+' does not cover the catalog prefix')
    development = [d+'/'+m['file'] for d, m in steps[released:]]
    print('U3B development after '+newest['version']+': '+(', '.join(s+'='+routes[s] for s in development) or 'none'))
    if development:
        # A fresh case restores the whole catalog; only then is the released part published.
        fresh(full=True); publish(released); post('prepare'); data = evidence(); post('run', data); state('approved')
        check(subprocess.run(cli_args(data), capture_output=True, timeout=300).returncode == 0, 'Technical run of the released catalog failed')
        sql('UPDATE user SET systemoperator=1 WHERE id=42', c['database'])
        check(writable() and not paused(), 'Maintenance of the released catalog run stayed after the designation')
        publish(len(steps)); body = get(); plan = route(body)
        pending = '1 Datenbank-Update ausstehend' if len(development) == 1 else str(len(development))+' Datenbank-Updates ausstehend'
        eligible = all(routes[s] == 'http' for s in development)
        check(pending in body and ((plan == 'http') == eligible or eligible and plan == 'extent'), 'Development plan over '+newest['version']+' shows '+plan+' for '+str({s: routes[s] for s in development}))
        post('prepare'); data = evidence(); post('run', data)
        if plan == 'http': state('completed')
        else:
            state('approved')
            check(subprocess.run(cli_args(data), capture_output=True, timeout=300).returncode == 0, 'Terminal run of the development plan failed')
        check(writable() and not paused() and schema() == walked, 'The development plan over '+newest['version']+' produced another schema than the step-by-step walk')
    publish(len(steps)); fresh(full=True); post('prepare'); data = evidence(); post('run', data); state('approved')
    check(subprocess.run(cli_args(data), capture_output=True, timeout=300).returncode == 0 and schema() == walked, 'Browser steps produced a schema other than the technical run')
