"""U2: maintenance only for the started execution, approval window, session binding, busy and aborted starts, old/new request formats."""
import json
import re
import subprocess
import threading
import time


def run(c, h):
    check, sql, request, source, work = [c[k] for k in ['check', 'sql', 'request', 'source', 'work']]
    fresh, get, post, evidence, token, cli_args, state, writable, paused = [h[k] for k in ['fresh', 'get', 'post', 'evidence', 'token', 'cli_args', 'assert_state', 'writable', 'paused']]
    start = c['checks']

    def row(key):
        value = sql("SELECT payload FROM dewawi_system_update WHERE id='"+key+"'", c['database'])
        return json.loads(value) if value else None

    def cli(data, timeout=60):
        return subprocess.run(cli_args(data), capture_output=True, text=True, timeout=timeout)

    def hold_gate(seconds):
        holder = subprocess.Popen(['mariadb', '--no-defaults', '--socket='+str(work/'mysql.sock'), '-uroot', c['database']], stdin=subprocess.PIPE, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, text=True)
        holder.stdin.write("BEGIN; SELECT id FROM dewawi_system_update WHERE id='gate' LOCK IN SHARE MODE; SELECT SLEEP("+str(seconds)+"); COMMIT;\n"); holder.stdin.close()
        for _ in range(100):
            if 'SLEEP(' in sql('SHOW FULL PROCESSLIST'): break
            time.sleep(.03)
        return holder

    def balance():
        return sql('SELECT balance FROM tenant_fixture WHERE id=7', c['database'])

    # New request format; the start window begins with the approval, reading never extends it.
    fresh('UPDATE tenant_fixture SET balance=balance+1;'); post('prepare'); data = evidence()
    job = row('job:'+data['job'])
    check(job['maintenance'] is False and job['expires'] - int(job['created']) in (1799, 1800) and not paused() and writable(), 'Draft format, validity or pause wrong')
    sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.expires',UNIX_TIMESTAMP()+4) WHERE id='job:"+data['job']+"'", c['database'])
    post('run', data); state('approved')
    approval = row('approval:'+data['job'])
    check(approval['until'] - approval['at'] == 600 and not paused() and writable(), 'Approval window not bound to the approval, or approval paused the application')
    time.sleep(5); state('approved')
    for _ in range(2): get(); post('check')
    check(row('approval:'+data['job']) == approval, 'Status reads extended the approval')
    # Tenant switch in the same session keeps the request; another session or user never inherits it.
    check('id="update-command"' in get('?tenant=8'), 'Tenant switch lost the approved request')
    other = c['client']()
    check('id="update-command"' not in get(agent=other), 'Another session sees the approved request')
    post('run', {'csrf': token(agent=other)['csrf'], 'job': data['job']}, 403, agent=other)
    post('run', {'csrf': token('?role=tenantadmin', other)['csrf'], 'job': data['job']}, 403, query='?role=tenantadmin', agent=other)
    # Revocation before the start: refused before acceptance, nothing paused.
    sql('UPDATE user SET admin=0 WHERE id=42', c['database'])
    result = cli(data)
    check(result.returncode == 1 and '[authentication]' in result.stderr and 'executed no migration' in result.stderr, 'Revoked operator not refused: '+result.stderr)
    sql('UPDATE user SET admin=1 WHERE id=42', c['database'])
    check(not paused() and writable() and row('accepted:'+data['job']) is None and balance() == '100', 'Revoked start accepted, paused or executed')
    # The previous adapter refuses the new request before any SQL or pause (deploy web and CLI together).
    adapter = source/'tools/updates/Database.php'; current = adapter.read_bytes()
    try:
        adapter.write_bytes(subprocess.check_output(['git', 'show', '0002a048:tools/updates/Database.php'], cwd=c['ROOT']))
        old = cli(data)
    finally: adapter.write_bytes(current)
    check(old.returncode == 1 and row('accepted:'+data['job']) is None and not paused() and balance() == '100', 'Older executor accepted a new request: '+old.stderr)
    # An expired approval never allows SQL and never blocks: the next plan can be prepared at once.
    sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.until',UNIX_TIMESTAMP()-1) WHERE id='approval:"+data['job']+"'", c['database'])
    state('expired')
    result = cli(data)
    check(result.returncode == 1 and '[expired]' in result.stderr and balance() == '100' and not paused() and writable(), 'Expired approval executed or paused')
    post('prepare'); renewed = evidence()
    check(renewed['job'] != data['job'], 'Expired request reused')
    post('cancel'); state('cancelled')
    check(cli(renewed).returncode == 1 and not paused(), 'Discarded request started')

    # A request another session prepared but never started becomes obsolete once a different plan has run.
    fresh('UPDATE tenant_fixture SET balance=balance+1;'); other = c['client']()
    post('prepare', agent=other); stale = re.search(r'name="job" value="([0-9a-f]{32})"', get(agent=other))[1]
    post('prepare'); data = evidence(); post('run', data); check(cli(data).returncode == 0 and balance() == '101', 'Plan not completed')
    body = get(agent=other)
    check('UPDATES_DB_STATE_PREPARED' not in body and 'name="job" value="'+stale+'"' not in body and 'data-update-state="prepared"' not in body, 'Obsolete request still offered')
    check(cli({'job': stale}).returncode == 1 and row('accepted:'+stale) is None and balance() == '101', 'Obsolete request started')

    # A start checks the earlier executions before its marker and again inside the drained gate. Another connection that
    # changes the history or the result of an accepted execution in between is seen by the second check: the start stops
    # for review before any SQL (the checks share the parsed catalog, never the history or the request states).
    root = source/'install/config/migrations'
    for change in [None, "UPDATE dewawi_schema_migration SET checksum=REPEAT('0',64) WHERE migration_id='1.1.8-1.1.9/001-test.sql'",
                   "UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.status','failed') WHERE id='result:{first}'"]:
        fresh('UPDATE tenant_fixture SET balance=balance+1;'); post('prepare'); first = evidence(); post('run', first)
        check(cli(first).returncode == 0 and balance() == '101', 'First execution not completed')
        (root/'1.1.8-1.1.9/002-second.sql').write_text('UPDATE tenant_fixture SET balance=balance+10;')
        registry = json.loads((root/'registry.json').read_text()); registry['transitions'][0]['migrations'].append({'file': '002-second.sql', 'depends': []})
        (root/'registry.json').write_text(json.dumps(registry))
        post('prepare'); data = evidence(); post('run', data); state('approved')
        holder = hold_gate(8); seen = []
        def between():
            # The marker exists only after the first check; the held gate keeps the second one waiting.
            for _ in range(200):
                if row('maintenance'): break
                time.sleep(.025)
            seen.append(bool(row('maintenance')) and row('accepted:'+data['job']) is None)
            if change: sql(change.format(first=first['job']), c['database'])
        thread = threading.Thread(target=between); thread.start()
        try: result = cli(data, 120)
        finally: thread.join(); holder.wait(timeout=15)
        check(seen == [True], 'Change not made between the two checks of the start')
        second = sql("SELECT COUNT(*) FROM dewawi_schema_migration WHERE migration_id='1.1.8-1.1.9/002-second.sql'", c['database'])
        if change is None: check(result.returncode == 0 and balance() == '111' and second == '1', 'Start without a concurrent change failed: '+result.stderr)
        else: check(result.returncode == 1 and '[manual_review]' in result.stderr and balance() == '101' and second == '0' and row('accepted:'+data['job']) is None
                    and not paused() and writable(), 'Concurrent change between the checks not seen: '+(change or '')+' '+result.stdout+result.stderr)

    # Start markers: an active foreign start makes this start busy; a stale, never accepted marker stops blocking.
    fresh(); post('prepare'); data = evidence()
    marker = {'id': 'd'*32, 'since': int(time.time()), 'job': 'b'*32, 'until': int(time.time()) + 60}
    sql("INSERT INTO dewawi_system_update VALUES ('maintenance','"+json.dumps(marker, separators=(',', ':'))+"')", c['database'])
    check(request('/ordinary-write')[0] == 503, 'Draining start did not pause new requests')
    post('run', data, 409)
    check(row('maintenance') == marker and row('accepted:'+data['job']) is None, 'Busy start replaced a foreign marker or was accepted')
    sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.until',1) WHERE id='maintenance'", c['database'])
    check(writable(), 'Stale start marker kept blocking')
    post('run', {'csrf': data['csrf'], 'job': data['job']}); state('completed')
    check(not paused() and writable(), 'Start after a stale marker left maintenance')

    # Abort while draining: the pause ends at its drain deadline, the approval stays usable.
    fresh('UPDATE tenant_fixture SET balance=balance+1;'); post('prepare'); post('cancel')
    post('prepare'); data = evidence(); post('run', data)
    holder = hold_gate(30)
    try:
        running = subprocess.Popen(cli_args(data), stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        for _ in range(200):
            if paused(): break
            time.sleep(.03)
        check(paused() and request('/ordinary-write')[0] == 503, 'Draining start did not pause')
        state('starting')
        running.kill(); running.wait(timeout=10)
        check(paused() and row('accepted:'+data['job']) is None, 'Killed drain lost its marker or was accepted')
        # The server ends the killed start's pending three-second gate wait only at its lock timeout (MariaDB 10.5
        # checks those about once per second). A drain starts no wait it cannot finish before its deadline, so the
        # deadline is emulated only after that wait is gone; it must not outlive its bound.
        killed = time.monotonic()
        while sql("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER='dbupdates' AND INFO LIKE '%FOR UPDATE%'") != '0':
            check(time.monotonic() - killed < 5, 'Killed start left a gate wait beyond its lock timeout')
            time.sleep(.05)
        sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.until',UNIX_TIMESTAMP()-1) WHERE id='maintenance'", c['database'])
        check(writable(), 'Aborted drain blocked after its deadline')
        state('approved')
    finally: holder.kill(); holder.wait(timeout=10)
    result = cli(data)
    check(result.returncode == 0 and balance() == '101' and not paused() and writable(), 'Approval unusable after an aborted drain: '+result.stderr)

    # Abort after durable acceptance before the first SQL: protected, then continued by a new approved remainder.
    runner = source/'tools/migrations/Migrator.php'; original = runner.read_text()
    signal = work/'u2-accepted'
    hook = "\n        if (is_file(" + json.dumps(str(work/'u2-hold')) + ")) { file_put_contents(" + json.dumps(str(signal)) + ", 'ready'); sleep(30); }"
    needle = "if (!$this->locked) throw new DewawiMigrationException('migration_lock_required');\n        if (!hash_equals(self::digest($approved), self::digest($this->executionPlan($installation)))) throw new DewawiMigrationException('approved_plan_changed');"
    check(original.count(needle) == 1, 'Acceptance boundary fixture cannot locate applyApproved')
    fresh('UPDATE tenant_fixture SET balance=balance+1;'); post('prepare'); data = evidence(); post('run', data)
    try:
        runner.write_text(original.replace(needle, needle + hook)); (work/'u2-hold').write_text('1')
        running = subprocess.Popen(cli_args(data), stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        for _ in range(300):
            if signal.exists(): break
            time.sleep(.03)
        else: raise AssertionError('No acceptance boundary')
        running.kill(); running.wait(timeout=10)
    finally:
        runner.write_text(original); (work/'u2-hold').unlink(); signal.unlink(missing_ok=True)
    check(row('accepted:'+data['job']) is not None and paused() and request('/ordinary-write')[0] == 503 and balance() == '100', 'Accepted interruption released or executed')
    sql("UPDATE dewawi_system_update SET payload=JSON_SET(payload,'$.until',1) WHERE id='maintenance'", c['database'])
    check(request('/ordinary-write')[0] == 503, 'Accepted start released after its drain deadline')
    state('partial'); post('run', {'csrf': data['csrf'], 'job': data['job']}, 409)
    check(cli(data).returncode == 1 and balance() == '100', 'Accepted request started again')
    post('prepare'); rest = evidence(); post('run', rest)
    result = cli(rest)
    check(result.returncode == 0 and 'maintenance ended' in result.stdout and balance() == '101' and not paused() and writable(), 'Verified remainder did not end the interrupted start pause: '+result.stdout+result.stderr)

    # A request prepared by the previous version inside its maintenance keeps its flow; the code update releases nothing.
    fresh(); post('prepare'); post('cancel')
    try:
        adapter.write_bytes(subprocess.check_output(['git', 'show', '0002a048:tools/updates/Database.php'], cwd=c['ROOT']))
        post('prepare')
    finally: adapter.write_bytes(current)
    legacy = row('maintenance'); data = evidence()
    check(isinstance(row('job:'+data['job'])['maintenance'], dict) and legacy and 'job' not in legacy and request('/ordinary-write')[0] == 503, 'Legacy preparation fixture wrong')
    state('prepared'); get(); post('check')
    check(row('maintenance') == legacy, 'Code update released or changed existing maintenance')
    check('Wartung aktiv' in get(), 'Existing maintenance not shown')
    post('run', data); state('completed')
    check(not paused() and writable(), 'Legacy request no longer ends its own maintenance')

    # Concrete mail case (… 007-mail-inbox, 1.2.0/001-mail-imap-sync, 002-mail-search-index …): availability timeline.
    fresh(full=True)
    shipped = [t['from']+'-'+t['to']+'/'+m['file'] for t in json.loads((source/'install/config/migrations/registry.json').read_text())['transitions'] for m in t['migrations']]
    check(all(any(i.endswith(name) for i in shipped) for name in ['007-mail-inbox.sql', '001-mail-imap-sync.sql', '002-mail-search-index.sql']), 'Mail migrations missing from the catalog')
    origin = time.monotonic(); timeline = []
    def probe(label): timeline.append((label, round(time.monotonic()-origin, 2), 'available' if writable() else 'paused'))
    probe('overview'); post('prepare'); probe('prepared'); data = evidence(); post('run', data); probe('approved')
    # One thread records the maintenance row, another keeps issuing ordinary writes (status and duration).
    marks, writes = [], []; stop = threading.Event(); sampler_agent = c['client']()
    def watch():
        while not stop.is_set(): marks.append((round(time.monotonic()-origin, 2), paused())); time.sleep(.02)
    def write():
        while not stop.is_set():
            sent = time.monotonic(); status = request('/ordinary-write', agent=sampler_agent)[0]
            writes.append((round(sent-origin, 2), round(time.monotonic()-sent, 2), status))
            sql('DELETE FROM tenant_fixture WHERE id=99', c['database']); time.sleep(.05)
    threads = [threading.Thread(target=watch), threading.Thread(target=write)]
    for thread in threads: thread.start()
    try:
        launched = round(time.monotonic()-origin, 2); result = cli(data, 300); finished = round(time.monotonic()-origin, 2)
    finally:
        stop.set()
        for thread in threads: thread.join()
    # The full catalog ends with 038: maintenance stays until the server operator designates an operator.
    check(result.returncode == 0 and 'completed and verified' in result.stdout and 'no operator of the installation is designated yet' in result.stdout, 'Mail plan not completed: '+result.stdout+result.stderr)
    check(paused() and not writable(), 'Maintenance ended without a designated operator')
    h['designate'](); probe('completed')
    for migration in shipped:
        check(sql("SELECT status FROM dewawi_schema_migration WHERE migration_id='"+migration+"'", c['database']) == 'completed', 'Missing completion: '+migration)
    check([t[2] for t in timeline] == ['available', 'available', 'available', 'available'], 'Availability outside the execution: '+str(timeline))
    window = [t for t, on in marks if on]
    check(window and launched <= window[0], 'Maintenance before the execution: '+str(marks[:5]))
    check(all(status in (200, 503) for _, _, status in writes) and all(status == 200 for sent, _, status in writes if sent < launched), 'Ordinary writes failed outside the execution: '+str(writes))
    blocked = [w for w in writes if w[2] == 503]
    print('U2 mail plan timeline (s): '+', '.join(label+'@'+str(at)+' '+status for label, at, status in timeline)
          + f'; CLI {launched}–{finished}; maintenance from {window[0]} until the designation'
          + f'; ordinary writes {len(writes)}: {len(writes)-len(blocked)} ok, {len(blocked)} refused, longest wait {max(w[1] for w in writes)} s', flush=True)
    print('PASS: '+str(c['checks']-start)+' U2 execution-start maintenance, approval window, session binding, busy/aborted starts and request formats', flush=True)
