"""U3A: instant column additions in the browser, engine restrictions and fail-closed routing on the disposable M2G fixture."""
import html
import json
import re
import shutil
import subprocess
import tempfile
import time


def run(c, h):
    check, sql, request, source, work = [c[k] for k in ['check', 'sql', 'request', 'source', 'work']]
    fresh, get, post, evidence, cli_args, state, writable, paused, big_table = [h[k] for k in ['fresh', 'get', 'post', 'evidence', 'cli_args', 'assert_state', 'writable', 'paused', 'big_table']]
    terminal, browser = 'Ausführung im Terminal durch den Betreiber</strong> – ', '<strong>Ausführung im Browser</strong>'
    reasons = {'ddl': 'Tabellenkopien, Indexaufbau', 'prerequisites': 'Erforderliche Tabellen-', 'data': 'Der Schritt übernimmt', 'extent': 'Der Umfang ist'}

    def catalog(parts):
        # Named steps of one transition; the page names the step that needs the terminal.
        fresh()
        root = source/'install/config/migrations'
        for path in root.glob('*/*.sql'): path.unlink()
        for name, content in parts: (root/'1.1.8-1.1.9'/name).write_text(content)
        (root/'registry.json').write_text(json.dumps({'transitions': [{'from': '1.1.8', 'to': '1.1.9', 'migrations': [{'file': name, 'depends': []} for name, _ in parts]}]}))

    def columns(table):
        return sql("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='"+table+"'", c['database'])

    def route(body=None):
        body = body or get()
        if '<p>'+browser+'</p>' in body: return 'http'
        for reason, text in reasons.items():
            if terminal+text in body: return reason
        raise AssertionError('No route shown: '+body[-1500:])

    def history(name):
        return sql("SELECT status FROM dewawi_schema_migration WHERE migration_id LIKE '%"+name+"'", c['database'])

    def accepted():
        return sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id LIKE 'accepted:%'", c['database'])

    def browser_run(expect_columns=None, table='tenant_fixture'):
        post('prepare'); data = evidence(); started = time.monotonic(); post('run', data); state('completed')
        check(time.monotonic()-started < 8 and writable() and not paused(), 'Instant browser run slow or left maintenance')
        if expect_columns: check(columns(table) == expect_columns, 'Column order after browser run: '+columns(table))
        return data

    def refused_start(data, expected_columns, table='tenant_fixture', status=409):
        # The engine refused the statement atomically: history failed, nothing added, maintenance kept, no automatic retry.
        post('run', data, status)
        check(columns(table) == expected_columns, 'Refused DDL changed the table: '+columns(table))
        check(request('/ordinary-write')[0] == 503, 'Refused DDL released maintenance')
        before = sql('SELECT COUNT(*), MAX(statement_number) FROM dewawi_schema_migration', c['database'])
        post('run', data, 409)
        check(sql('SELECT COUNT(*), MAX(statement_number) FROM dewawi_schema_migration', c['database']) == before, 'Failed migration replayed')

    def terminal_flow(content, reason, cli=True, setup=None):
        fresh(content)
        if setup: setup()
        check(route() == reason, 'Expected terminal '+reason+' for '+content+': '+route())
        post('prepare'); data = evidence(); post('run', data); state('approved')
        check(accepted() == '0' and writable() and not paused(), 'Ineligible step reached browser acceptance: '+content)
        check('id="update-command"' in get(), 'Terminal command missing: '+content)
        if cli:
            result = subprocess.run(cli_args(data), capture_output=True, text=True, timeout=60)
            check(result.returncode == 0, 'Terminal alternative failed: '+content+' '+result.stderr+' '+sql("SELECT migration_id, error_code FROM dewawi_schema_migration WHERE status<>'completed'", c['database']))
            state('completed')
        else: post('cancel'); state('cancelled')

    def layout():
        # Rendered route line in Chromium, de/en at desktop and phone width: visible step name, no overflow, no raw key.
        chrome = shutil.which('chromium') or shutil.which('google-chrome'); check(bool(chrome), 'Chromium missing')
        for locale in ['de_DE', 'en_US']:
            for width, height in [(1280, 900), (390, 844)]:
                script = """const f=document.querySelector('iframe');f.onload=()=>setTimeout(()=>{const d=f.contentDocument,w=f.contentWindow,e=[];try{if(d.documentElement.scrollWidth>w.innerWidth)e.push('overflow');if(d.body.textContent.includes('UPDATES_'))e.push('translation');const s=d.querySelector('[data-update-route-step]');if(!s)e.push('step');else{const r=s.getBoundingClientRect();if(r.width<=0||r.right>w.innerWidth+1)e.push('step-visible')}}catch(x){e.push(String(x))}document.querySelector('#metrics').textContent=JSON.stringify(e)},400)"""
                (work/'browser.html').write_text('<body style="margin:0"><iframe style="width:'+str(width)+'px;height:'+str(height)+'px;border:0" src="/admin/updates/index?locale='+locale+'"></iframe><pre id="metrics"></pre><script>'+script+'</script></body>')
                with tempfile.TemporaryDirectory(prefix='dewawi-u3a-chrome-') as profile:
                    result = subprocess.run([chrome, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', '--user-data-dir='+profile, '--virtual-time-budget=6000', '--window-size='+str(width)+','+str(height+200), '--screenshot=/tmp/dewawi-updates-u3a-'+locale+'-'+str(width)+'.png', '--dump-dom', c['origin']+'/browser.html'], capture_output=True, text=True, timeout=30)
                metrics = re.findall(r'<pre id="metrics">(.*?)</pre>', result.stdout, re.S)
                check(result.returncode == 0 and metrics and json.loads(html.unescape(metrics[-1])) == [], 'Route layout '+locale+' '+str(width)+': '+str(metrics))

    # Multiple additions with positions, character set and collation run in one instant statement.
    fresh("ALTER TABLE tenant_fixture ADD COLUMN note varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL AFTER id, ADD code char(3) NOT NULL DEFAULT 'EUR' FIRST, ADD COLUMN changed datetime DEFAULT NULL, ADD COLUMN remark mediumtext NOT NULL;")
    check(route() == 'http', 'Multi-column addition not eligible')
    browser_run('code,id,note,balance,changed,remark')
    check(sql("SELECT CONCAT(code,'|',COALESCE(note,'-'),'|',balance) FROM tenant_fixture WHERE id=7", c['database']) == 'EUR|-|100', 'Existing rows lost values')
    check(sql("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tenant_fixture' AND COLUMN_NAME='note'", c['database']) == 'utf8mb4_unicode_ci', 'Collation not applied')

    # A large affected table: constant-time addition, independent of its size.
    fresh('ALTER TABLE instant_large ADD COLUMN state tinyint unsigned NOT NULL DEFAULT 0 FIRST, ADD COLUMN label varchar(20) NULL AFTER id;'); big_table('instant_large')
    check(route() == 'http', 'Large table excluded from instant addition')
    browser_run('state,id,label,payload', 'instant_large')

    # A table created earlier in the same plan is known with its columns; a later step may position relative to them.
    catalog([('001-instant-create.sql', 'CREATE TABLE instant_created (id int PRIMARY KEY, name varchar(20));'), ('002-instant-extend.sql', 'ALTER TABLE instant_created ADD COLUMN code char(2) NULL AFTER id;')])
    check(route() == 'http', 'Plan with created table and later addition not eligible')
    browser_run('id,code,name', 'instant_created')

    # Statement forms outside the instant scope or with unverifiable targets stay on the terminal.
    for content, reason, cli in [('ALTER TABLE tenant_fixture ADD COLUMN extra int, ADD KEY extra_lookup (extra);', 'ddl', True),
                                 ('ALTER TABLE tenant_fixture ADD COLUMN extra int AFTER missing_column;', 'prerequisites', False),
                                 ('ALTER TABLE tenant_fixture ADD COLUMN extra int, ADD COLUMN extra int;', 'prerequisites', False),
                                 ('ALTER TABLE tenant_fixture ADD COLUMN extra int, ALGORITHM=COPY;', 'ddl', True)]:
        terminal_flow(content, reason, cli)
    for content, reason in [('ALTER TABLE tenant_fixture ADD COLUMN balance int;', 'prerequisites'),
                            ('ALTER TABLE tenant_fixture ADD COLUMN extra int AUTO_INCREMENT UNIQUE;', 'ddl'),
                            ('ALTER TABLE tenant_fixture ADD COLUMN extra int AS (balance*2) STORED;', 'ddl'),
                            ('ALTER TABLE tenant_fixture ADD COLUMN extra varchar(20) CHARACTER SET unknown_set;', 'ddl'),
                            ('ALTER TABLE tenant_fixture ADD COLUMN extra varchar(20) COLLATE latin1_bogus;', 'ddl'),
                            ('ALTER TABLE tenant_fixture DROP COLUMN balance;', 'ddl'),
                            ('ALTER TABLE tenant_fixture ADD COLUMN extra int, DROP COLUMN balance;', 'ddl'),
                            ('ALTER TABLE instant_missing ADD COLUMN extra int;', 'prerequisites')]:
        fresh(content); check(route() == reason, 'Expected '+reason+' for '+content+': '+route())

    # Table properties the engine or the checks exclude; the terminal alternative still completes.
    # System-versioned tables refuse ALTER TABLE even on the terminal unless the operator allows it
    # (system_versioning_alter_history); the route stays the terminal and the request is cancelled here.
    for definition, reason, cli in [('(id int PRIMARY KEY, body text, FULLTEXT KEY body_search (body))', 'ddl', True),
                                    ('(id int PRIMARY KEY, area point NOT NULL, SPATIAL KEY area_lookup (area))', 'ddl', True),
                                    ('(id int PRIMARY KEY, a int, g int AS (a + 1) VIRTUAL, UNIQUE KEY g_lookup (g))', 'ddl', True),
                                    ('(id int PRIMARY KEY, a int, g int AS (a + 1) VIRTUAL)', 'ddl', True),
                                    ('(id int PRIMARY KEY) PARTITION BY HASH(id) PARTITIONS 2', 'ddl', True),
                                    ('(id int PRIMARY KEY) ROW_FORMAT=COMPRESSED', 'prerequisites', True),
                                    ('(id int PRIMARY KEY) WITH SYSTEM VERSIONING', 'prerequisites', False),
                                    ('(id int PRIMARY KEY) ENGINE=MyISAM', 'prerequisites', True)]:
        terminal_flow('ALTER TABLE instant_special ADD COLUMN extra int;', reason, cli, lambda d=definition: sql('CREATE TABLE instant_special '+d, c['database']))
        check(columns('instant_special').endswith(',extra') == cli, 'Terminal alternative result wrong: '+definition)
    for definition in ['(id int PRIMARY KEY) ROW_FORMAT=REDUNDANT', '(id int PRIMARY KEY) ROW_FORMAT=COMPACT', '(id int PRIMARY KEY, parent int, FOREIGN KEY (parent) REFERENCES tenant_fixture(id))',
                       '(id int PRIMARY KEY, a int, g int AS (a + 1) STORED, KEY g_lookup (g))']:
        fresh('ALTER TABLE instant_special ADD COLUMN extra int AFTER id;'); sql('CREATE TABLE instant_special '+definition, c['database'])
        check(route() == 'http', 'Supported table excluded: '+definition)
        browser_run(table='instant_special'); check(columns('instant_special').startswith('id,extra'), 'Position ignored: '+definition)

    # Server setting for instant additions: positions need add_drop_reorder, any addition needs more than never.
    try:
        for setting, content, reason in [('add_last', 'ALTER TABLE tenant_fixture ADD COLUMN extra int AFTER id;', 'prerequisites'),
                                         ('add_last', 'ALTER TABLE tenant_fixture ADD COLUMN extra int;', 'http'),
                                         ('never', 'ALTER TABLE tenant_fixture ADD COLUMN extra int;', 'prerequisites')]:
            sql("SET GLOBAL innodb_instant_alter_column_allowed='"+setting+"'"); fresh(content)
            check(route() == reason, 'Instant setting '+setting+' route: '+route())
            if reason == 'http': browser_run('id,balance,extra')
        # Changed between preparation and start: no acceptance, the approved terminal alternative completes.
        sql("SET GLOBAL innodb_instant_alter_column_allowed='add_drop_reorder'")
        fresh('ALTER TABLE tenant_fixture ADD COLUMN extra int FIRST;'); post('prepare'); data = evidence()
        sql("SET GLOBAL innodb_instant_alter_column_allowed='add_last'")
        post('run', data); state('approved')
        check(accepted() == '0' and not paused() and 'id="update-command"' in get(), 'Changed instant setting reached acceptance')
        check(subprocess.run(cli_args(data), capture_output=True, timeout=60).returncode == 0 and columns('tenant_fixture') == 'extra,id,balance', 'Terminal alternative after setting change failed')
    finally: sql("SET GLOBAL innodb_instant_alter_column_allowed='add_drop_reorder'")

    # A FULLTEXT index added after the approval moves the start to the terminal.
    fresh('ALTER TABLE tenant_fixture ADD COLUMN note varchar(20) NULL;'); post('prepare'); data = evidence()
    sql('ALTER TABLE tenant_fixture ADD COLUMN body text, ADD FULLTEXT KEY body_search (body)', c['database'])
    post('run', data); state('approved')
    check(accepted() == '0' and 'id="update-command"' in get() and terminal+reasons['ddl'] in get(), 'Changed table reached browser acceptance')
    check(subprocess.run(cli_args(data), capture_output=True, timeout=60).returncode == 0, 'Terminal alternative after table change failed')

    # A dropped FULLTEXT index leaves a hidden FTS_DOC_ID that only PROCESS can see. Without it the explicit INSTANT
    # algorithm makes the engine refuse the statement before any change; it never copies the table.
    def hidden(): sql('CREATE TABLE fts_hidden (id int PRIMARY KEY, body text, FULLTEXT KEY body_search (body)); ALTER TABLE fts_hidden DROP KEY body_search; INSERT INTO fts_hidden VALUES (1,NULL)', c['database'])
    fresh('ALTER TABLE fts_hidden ADD COLUMN extra int;'); hidden()
    check(route() == 'http', 'Hidden document id unexpectedly visible without PROCESS')
    post('prepare'); data = evidence(); refused_start(data, 'id,body', 'fts_hidden')
    check(history('001-test.sql') == 'failed' and 'data-update-state="failed"' in get(), 'Engine refusal not recorded as failed')
    sql('GRANT PROCESS ON *.* TO dbupdates@localhost')
    try:
        fresh('ALTER TABLE fts_hidden ADD COLUMN extra int;'); hidden()
        check(route() == 'ddl', 'Hidden document id not detected with PROCESS')
    finally: sql('REVOKE PROCESS ON *.* FROM dbupdates@localhost')

    # Partial failure of a complete plan: the verified first step stays, the refused second step blocks without replay.
    catalog([('001-instant-first.sql', 'ALTER TABLE tenant_fixture ADD COLUMN first_extra int;'), ('002-instant-second.sql', 'ALTER TABLE fts_hidden ADD COLUMN extra int;')]); hidden()
    check(route() == 'http', 'Partial plan route')
    post('prepare'); data = evidence(); refused_start(data, 'id,body', 'fts_hidden')
    check(history('001-instant-first.sql') == 'completed' and history('002-instant-second.sql') == 'failed' and columns('tenant_fixture') == 'id,balance,first_extra', 'Partial plan history or schema wrong')
    check('data-update-progress="1"' in get(), 'Partial plan progress lost verified prefix')

    # An open transaction holds the table's metadata lock: the addition gives up after the bounded wait, nothing changes.
    fresh('ALTER TABLE tenant_fixture ADD COLUMN extra int;'); post('prepare'); data = evidence()
    holder = subprocess.Popen(['mariadb', '--no-defaults', '--socket='+str(work/'mysql.sock'), '-uroot', c['database'], '-e', 'START TRANSACTION; SELECT COUNT(*) FROM tenant_fixture; DO SLEEP(15); COMMIT'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        for _ in range(100):
            if 'SLEEP(15)' in sql('SHOW FULL PROCESSLIST'): break
            time.sleep(.03)
        started = time.monotonic(); refused_start(data, 'id,balance')
        check(time.monotonic()-started < 12, 'Metadata lock wait not bounded')
    finally: holder.terminate(); holder.wait(timeout=10)
    check(history('001-test.sql') == 'failed', 'Lock timeout not recorded as failed')

    # Mixed plan: the page names the reason and the first step that needs the terminal; one approval covers the plan.
    catalog([('001-instant-columns.sql', 'ALTER TABLE tenant_fixture ADD COLUMN note varchar(20) NULL;'), ('002-instant-data.sql', "UPDATE tenant_fixture SET note='checked';")])
    body = get()
    check(route(body) == 'data' and '<span data-update-route-step>(Instant data)</span>' in body, 'Mixed plan route or step name missing')
    english = get('?locale=en_US')
    check('Execute in terminal by the operator</strong> – This step transfers' in english and '(Instant data)' in english, 'English route reason missing')
    layout()
    post('prepare'); data = evidence(); post('run', data); state('approved')
    check(accepted() == '0' and '<span data-update-route-step>(Instant data)</span>' in get(), 'Mixed plan reached acceptance or lost its step name')
    check(subprocess.run(cli_args(data), capture_output=True, timeout=60).returncode == 0 and sql("SELECT GROUP_CONCAT(note) FROM tenant_fixture", c['database']) == 'checked,checked', 'Mixed plan terminal run failed')

    # Shared with the U3B module (tests/admin/update-database-references.py).
    return {'catalog': catalog, 'columns': columns, 'route': route, 'history': history, 'accepted': accepted, 'browser_run': browser_run, 'refused_start': refused_start, 'terminal_flow': terminal_flow}
