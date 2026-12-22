"""U1: database update overview, names, plan route, SQL preview, error categories and layout, on the disposable M2G fixture."""
import datetime
import hashlib
import html
import json
import re
import shutil
import subprocess
import tempfile
import time
import zoneinfo


def run(c, h):
    check, sql, request, source, work = [c[k] for k in ['check', 'sql', 'request', 'source', 'work']]
    fresh, get, post, evidence, token, cli_args, state, writable, paused = [h[k] for k in ['fresh', 'get', 'post', 'evidence', 'token', 'cli_args', 'assert_state', 'writable', 'paused']]
    prepare_form = re.compile(r'action="[^"]*/prepare"')

    def head(body):
        return re.search(r'data-update-head="([a-z_]+)"', body)[1]

    def page(query=''):
        return request('/admin/updates/index'+query)

    def hold_gate(seconds):
        # A running request or worker holds the shared gate row; this emulates it with a separate connection.
        holder = subprocess.Popen(['mariadb', '--no-defaults', '--socket='+str(work/'mysql.sock'), '-uroot', c['database']], stdin=subprocess.PIPE, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, text=True)
        holder.stdin.write("BEGIN; SELECT id FROM dewawi_system_update WHERE id='gate' LOCK IN SHARE MODE; SELECT SLEEP("+str(seconds)+"); COMMIT;\n"); holder.stdin.close()
        for _ in range(100):
            if 'LOCK IN SHARE MODE' in sql('SHOW FULL PROCESSLIST') or 'SLEEP(' in sql('SHOW FULL PROCESSLIST'): break
            time.sleep(.03)
        time.sleep(.2)
        return holder

    # Complete real catalog: one plan, translated names, unreleased development steps, original SQL, read-only GET.
    fresh(full=True)
    registry = json.loads((c['ROOT']/'install/config/migrations/registry.json').read_text())
    shipped = [(t['from']+'-'+t['to']+'/'+m['file'], t['to']) for t in registry['transitions'] for m in t['migrations']]
    body = get()
    check(sql("SHOW TABLES LIKE 'dewawi_system_update'", c['database']) == '' and request('/ordinary-write')[0] == 200, 'Overview created update state or maintenance')
    check(head(body) == 'pending' and str(len(shipped))+' Datenbank-Updates ausstehend' in body, 'Pending headline missing')
    check(body.count('data-update-head=') == 1 and '<h2' not in body.split('class="dw-system-updates"', 1)[1], 'Duplicate update headings')
    check(len(prepare_form.findall(body)) == 1 and 'action="/admin/updates/check"' not in body and not re.search(r'action="[^"]*/check"', body), 'Prepare/check offer wrong in pending state')
    main, details = body.split('class="dw-system-updates__details"', 1)
    for name in ['E-Mail-Posteingang: Datenbankgrundlage', 'E-Mail-Posteingang: IMAP-Abruf und Synchronisation', 'E-Mail-Posteingang: Volltextsuche', 'Shop: Versandklassen, Lieferzonen und Tarife']:
        check(name in main, 'Translated migration name missing: '+name)
    # The route names the actual reason and the first step that needs the terminal, not the plan's overall extent.
    route = re.search(r'<p><strong>([^<]+)</strong> – ([^<]+?) <span data-update-route-step>\(([^<]+)\)</span></p>\s*<form method="post" action="[^"]*/prepare"', main)
    check(route and route[1] == 'Ausführung im Terminal durch den Betreiber' and route[2].startswith('Tabellenkopien, Indexaufbau') and route[3] == 'Shop: Versandklassen, Lieferzonen und Tarife', 'Plan route not shown once before the primary action')
    # Steps up to the code label belong to its release; only the transitions of the next version are marked as unreleased.
    released = re.search(r"'([0-9.]+)'", (source/'configs/version.php').read_text())[1]
    version = lambda v: tuple(map(int, v.split('.')))
    development = [(i, to) for i, to in shipped if version(to) > version(released)]
    check(main.count('Unveröffentlicht (') == len(development) and all(main.count('Unveröffentlicht (' + to + ')') == sum(1 for _, t in development if t == to) for _, to in development)
          and ('Entwicklungsstand im installierten Code</dt><dd>' + shipped[-1][1] + ' (unveröffentlicht)' in main if development else 'Entwicklungsstand im installierten Code' not in main)
          and 'Veröffentlichte Anwendungsversion</dt><dd>' + released in main, 'Released catalog marked as unreleased or development steps unmarked')
    for migration, _ in shipped:
        raw = (source/'install/config/migrations'/migration).read_bytes()
        check(hashlib.sha256(raw).hexdigest() in main and '<code>'+migration+'</code>' in main, 'SQL source identity missing: '+migration)
        shown = re.search(r'<code>'+re.escape(migration)+r'</code>.*?<textarea[^>]*readonly[^>]*>(.*?)</textarea>', main, re.S)
        check(shown and html.unescape(shown[1]) == raw.decode(), 'SQL preview differs from the catalog file: '+migration)
    check(main.count('data-update-copy="update-sql-') == len(shipped) and '<details class="dw-system-updates__sql" open' not in main, 'SQL previews not closed or not copyable')
    check('id="updates-baseline-notice"' in details and 'id="updates-baseline-notice"' not in main, 'Registered baseline notice not limited to details')
    en = get('?locale=en_US')
    check('Email inbox: IMAP retrieval and synchronization' in en and 'Email inbox: full-text search' in en and en.split('class="dw-system-updates__details"', 1)[0].count('Unreleased (') == len(development) and 'database updates pending' in en, 'English overview incomplete')
    # Code still labelled with the previous release: the steps of the newer transition are development steps.
    label = source/'configs/version.php'; released_label = label.read_bytes()
    label.write_text("<?php\n\nreturn '1.1.9';\n")
    try:
        older, older_en = (get(q).split('class="dw-system-updates__details"', 1)[0] for q in ('', '?locale=en_US'))
        unreleased = [i for i, to in shipped if to != '1.1.9']
        check(len(unreleased) >= 2 and older.count('Unveröffentlicht (') == len(unreleased) and older.count('Unveröffentlicht (1.2.0)') == sum(1 for _, to in shipped if to == '1.2.0') and older_en.count('Unreleased (') == len(unreleased), 'Unreleased development steps not marked')
        check('Entwicklungsstand im installierten Code</dt><dd>' + shipped[-1][1] + ' (unveröffentlicht)' in older and 'Veröffentlichte Anwendungsversion</dt><dd>1.1.9' in older, 'Version distinction missing')
    finally:
        label.write_bytes(released_label)
    check(get().split('class="dw-system-updates__details"', 1)[0].count('Unveröffentlicht (') == len(development), 'Restored release label marks other steps as unreleased')
    # Every catalog step has a translated name in both languages; the file description is only a fallback.
    for migration, _ in shipped:
        slug = re.sub(r'^[0-9]+-', '', migration.rsplit('/', 1)[1][:-4]).replace('-', ' ')
        check('<strong>'+slug[0].upper()+slug[1:]+'</strong>' not in main+en, 'Migration name not translated: '+migration)
    check(sql("SHOW TABLES LIKE 'dewawi_system_update'", c['database']) == '', 'Localized GET created update state')
    for role in ['reader', 'guest', 'inactive', 'deleted', 'mismatch']:
        status, denied, _ = request('/admin/updates/index?role='+role+'&direct=1')
        check(status == 403 and 'CREATE TABLE' not in denied and 'update-sql-' not in denied, 'SQL preview disclosed to '+role)

    # One pending step with hostile SQL text: escaped, readable fallback name, browser route, no development badge.
    hostile = "-- </textarea><script>alert('sql')</script> & ok\nCREATE TABLE ui_marker (id int PRIMARY KEY);"
    fresh(hostile); body = get()
    check(head(body) == 'pending_one' and '1 Datenbank-Update ausstehend' in body and '<strong>Test</strong>' in body, 'Single pending headline or fallback name missing')
    check("<script>alert('sql')" not in body and '&lt;/textarea&gt;&lt;script&gt;alert(\'sql\')&lt;/script&gt; &amp; ok' in body, 'SQL preview not escaped')
    check('dw-badge' not in body and 'Entwicklungsstand im installierten Code' not in body, 'Released step marked as development state')
    check(re.search(r'<p><strong>Ausführung im Browser</strong></p>', body) is not None, 'Browser route for short plan missing')
    check('>Update vorbereiten</button>' in body, 'Single pending update not prepared in the singular')
    check(hashlib.sha256(hostile.encode()).hexdigest() in body, 'Checksum of displayed SQL missing')
    # Preparation leaves the application running, keeps the SQL preview and states the draft validity in the application
    # time zone, announces the later write pause and shows no maintenance message.
    post('prepare'); check(writable() and not paused(), 'Preparation paused the application')
    body = get('?tz=Europe/Berlin')
    check(head(body) == 'approval' and 'id="update-sql-' in body and '&lt;/textarea&gt;' in body, 'SQL preview missing in the prepared request')
    deadline = int(json.loads(sql("SELECT payload FROM dewawi_system_update WHERE id LIKE 'job:%'", c['database']))['expires'])
    local = datetime.datetime.fromtimestamp(deadline, zoneinfo.ZoneInfo('Europe/Berlin')).strftime('%d.%m.%Y %H:%M %Z')
    check('Vorbereitung gültig bis '+local in body and '(noch etwa 30 Min.)' in body, 'Draft validity not in the application time zone: '+local)
    check('Vorbereitung gültig bis' in get() and ' UTC' in get(), 'UTC application zone not stated')
    check('Bis zum Start bleibt die Anwendung normal nutzbar' in body and 'Wartung aktiv' not in body, 'Write pause not announced, or maintenance shown without maintenance')
    check(re.search(r'action="[^"]*/cancel"', body) and 'Auftrag ohne Ausführung verwerfen' in body, 'Unstarted request cannot be discarded')
    for _ in range(2): get(); post('check')
    check(int(json.loads(sql("SELECT payload FROM dewawi_system_update WHERE id LIKE 'job:%'", c['database']))['expires']) == deadline, 'Status reads extended the draft')
    check('mail-credentials.key' in body and 'dewawi_schema_migration' in body and 'files/mail' in body, 'Backup scope incomplete')
    check('<details><summary>Was gehört in die Sicherung?</summary>' in body, 'Backup scope not collapsed')
    post('run', evidence()); body = get()
    check(head(body) == 'current' and not prepare_form.search(body) and 'dw-alert dw-alert--success' in body and 'data-update-state="completed"' in body, 'Success not shown clearly')
    check(not re.search(r'action="[^"]*/check"', body) and 'id="update-sql-' not in body, 'Settled state offers status reload or SQL')
    check(re.search(r'Test — Erfolgreich · \d\d\.\d\d\.\d{4} \d\d:\d\d UTC', body) is not None, 'Completed update time missing')
    check(re.search(r'Test — Erfolgreich · \d\d\.\d\d\.\d{4} \d\d:\d\d CE[S]?T', get('?tz=Europe/Berlin')) is not None, 'Completion time ignores the application time zone')

    # A failed step blocks further updates, keeps its SQL inspectable and never offers preparation.
    fresh('CREATE TABLE ui_failure (id impossible_type);'); post('prepare'); post('run', evidence(), 409)
    body = get()
    check(head(body) == 'review' and not prepare_form.search(body) and 'impossible_type' in body and 'id="update-sql-' in body, 'Failed step not reviewable')
    check('Fehlgeschlagen – manuelle Prüfung erforderlich' in body and 'Wartung aktiv' in body, 'Failure or maintenance state unclear')
    # The failure says what to do next; steps blocked only as its consequence stay in the technical details.
    main = body.split('dw-system-updates__details')[0]
    check(all(text in main for text in ['So geht der technische Betreiber vor:', 'nicht erneut starten', 'Sicherung von vor dem Lauf', 'Historieneinträge nie löschen', 'Danach diese Seite neu laden'])
          and 'Historie insgesamt blockiert' not in main and 'Historie insgesamt blockiert' in body, 'Failure without next steps, or consequences listed as failures')
    check('What the technical operator does:' in get('?locale=en_US'), 'English failure steps missing')

    # A running request or worker never blocks preparation or approval; the browser start reports a busy gate as temporary.
    statements = ''.join('CREATE TABLE ui_extent_'+str(n)+' (id int);' for n in range(11))
    fresh('CREATE TABLE ui_busy (id int);'); post('prepare'); post('cancel')
    holder = hold_gate(12)
    try:
        post('prepare'); data = evidence()
        status, body, _ = request('/admin/updates/run', data)
        check(status == 409 and 'gerade beschäftigt' in body and 'Prüfung fehlgeschlagen' not in body and 'Jetzt im Browser starten' in body, 'Busy gate reported as failure: '+str(status))
        check(not paused(), 'Busy browser start kept its pause')
    finally: holder.wait(timeout=20)
    check(writable() and not sql("SHOW TABLES LIKE 'ui_busy'", c['database']), 'Busy start paused the application or executed')
    post('run', {'csrf': data['csrf'], 'job': data['job']}); state('completed')
    fresh(statements); post('prepare'); data = evidence(); post('run', data); state('approved')
    check(writable() and not paused(), 'Terminal approval paused the application')
    body = get()
    check(head(body) == 'terminal' and body.index('id="update-command"') < body.index('<p>Enthaltene Updates') and re.search(r'action="[^"]*/check"', body), 'Terminal step not leading with command and status reload')
    check('Start spätestens' in body and 'Wartung aktiv' not in body, 'Approved start window missing or maintenance shown without maintenance')
    # Another update step holding the M1 lock makes the terminal start busy: nothing accepted, no pause left behind.
    lock = subprocess.Popen(['mariadb', '--no-defaults', '--socket='+str(work/'mysql.sock'), '-uroot', c['database']], stdin=subprocess.PIPE, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, text=True)
    lock.stdin.write("SELECT GET_LOCK(CONCAT('dewawi-migrate:', LEFT(SHA2(LOWER(DATABASE()), 256), 40)), 5); SELECT SLEEP(8);\n"); lock.stdin.close()
    time.sleep(.5)
    try:
        result = subprocess.run(cli_args(data), capture_output=True, text=True, timeout=30)
        check(result.returncode == 1 and '[busy]' in result.stderr and 'executed no migration' in result.stderr, 'CLI busy gate not explained: '+result.stderr)
    finally: lock.wait(timeout=20)
    check(sql("SELECT COUNT(*) FROM dewawi_system_update WHERE id LIKE 'accepted:%'", c['database']) == '0' and not sql("SHOW TABLES LIKE 'ui_extent_0'", c['database']) and not paused(), 'Busy CLI accepted, executed or kept its pause')
    # A running request or worker is awaited by the terminal start: writes continue until the start, then pause.
    holder = hold_gate(5)
    try:
        before = writable()
        running = subprocess.Popen(cli_args(data), stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        for _ in range(100):
            if paused(): break
            time.sleep(.03)
        check(before and paused() and request('/ordinary-write')[0] == 503, 'Draining start did not pause new requests')
        out, err = running.communicate(timeout=60)
    finally: holder.wait(timeout=20)
    check(running.returncode == 0 and 'completed and verified' in out and sql("SHOW TABLES LIKE 'ui_extent_10'", c['database']) == 'ui_extent_10', 'CLI success not reported after verification: '+err)
    check(writable() and not paused(), 'Verified terminal success kept maintenance')
    again = subprocess.run(cli_args(data), capture_output=True, text=True, timeout=30)
    check(again.returncode == 1 and '[confirmation]' in again.stderr, 'Replayed completed request not refused clearly')

    # Expired approvals and missing privileges are named as such.
    fresh(); post('prepare'); data = evidence()
    sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.expires',1) WHERE id LIKE 'job:%'", c['database'])
    status, body, _ = request('/admin/updates/run', data)
    check(status == 403 and 'Startfreigabe ist abgelaufen' in body, 'Expired approval not explained')
    post('cancel', token())
    fresh(); h['configure']('dbcreate')
    status, body, _ = request('/admin/updates/prepare', token())
    check(status == 409 and 'fehlen Rechte, die dieses Update braucht' in body and 'Fehlende Rechte: <code>INSERT, DELETE</code>' in body and sql("SHOW TABLES LIKE 'dewawi_system_update'", c['database']) == '', 'Missing privileges not explained: '+str(status))
    h['configure']()

    # Layout: the primary action is reachable without scrolling on phones; the update status precedes the admin menu.
    chrome = shutil.which('chromium') or shutil.which('google-chrome'); check(bool(chrome), 'Chromium missing')
    fresh(full=True)
    for locale in ['de_DE', 'en_US']:
        for width, height in [(1280, 900), (390, 844)]:
            script = """const f=document.querySelector('iframe');f.onload=()=>setTimeout(()=>{const d=f.contentDocument,w=f.contentWindow,e=[];try{const b=d.querySelector('form[action$="/prepare"] button').getBoundingClientRect(),main=d.querySelector('main'),side=d.querySelector('.dw-page-sidebar');if(b.bottom>w.innerHeight)e.push('action below fold '+b.bottom);if(d.documentElement.scrollWidth>w.innerWidth)e.push('overflow');if(side&&side.getBoundingClientRect().top<main.getBoundingClientRect().top&&w.innerWidth<1200)e.push('menu first');if([...d.querySelectorAll('details')].some(x=>x.open))e.push('details open');if(d.body.textContent.includes('UPDATES_'))e.push('translation');const t=d.querySelector('.dw-system-updates__sql textarea');t.closest('details').open=true;if(t.getBoundingClientRect().width>w.innerWidth)e.push('sql width')}catch(x){e.push(String(x))}document.querySelector('#metrics').textContent=JSON.stringify(e)},400)"""
            (work/'browser.html').write_text('<body style="margin:0"><iframe style="width:'+str(width)+'px;height:'+str(height)+'px;border:0" src="/admin/updates/index?locale='+locale+'"></iframe><pre id="metrics"></pre><script>'+script+'</script></body>')
            with tempfile.TemporaryDirectory(prefix='dewawi-u1-chrome-') as profile:
                result = subprocess.run([chrome, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', '--user-data-dir='+profile, '--virtual-time-budget=6000', '--window-size='+str(width)+','+str(height+200), '--screenshot=/tmp/dewawi-updates-u1-'+locale+'-'+str(width)+'.png', '--dump-dom', c['origin']+'/browser.html'], capture_output=True, text=True, timeout=30)
            metrics = re.findall(r'<pre id="metrics">(.*?)</pre>', result.stdout, re.S)
            check(result.returncode == 0 and metrics and json.loads(html.unescape(metrics[-1])) == [], 'Layout '+locale+' '+str(width)+': '+str(metrics))
    check(sql("SHOW TABLES LIKE 'dewawi_system_update'", c['database']) == '', 'Browser overview changed update state')
