"""Two or three reservations of one call of a tenant's daily limit at the same moment (Mail_Service_Suggest::reserve()
and Mail_Service_AiWorker::reserve(), as requests of an immediate reply suggestion or check whose slots were taken
together, or a request beside the cron) never deadlock: another connection holds the day's usage row (existing, and
the first of a day still uncommitted) until all wait for it and then lets them go at the same moment, also by rolling
the first row of the day back (a reservation that found the limit reached); all end without a database error, one
after the other. Runs the real code of both services on synthetic days, so no counter
of a real day changes. Synthetic data only; nothing reaches a network."""
from pathlib import Path
import json
import os
import queue
import re
import subprocess
import sys
import threading
import time

work = Path(sys.argv[1]).resolve()
if not re.fullmatch(r'/tmp/dewawi-mail-[a-zA-Z0-9_]+', str(work)):
    raise RuntimeError('Only the disposable local mail fixture is accepted')
root = Path(__file__).resolve().parents[2]
env = dict(os.environ, DEWAWI_MAIL_TEST=str(work))
bootstrap = 'require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); '
DAYS = ['2099-01-01', '2099-01-02']
checks = 0


def check(ok, message):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(message)


def php(code):
    result = subprocess.run(['php'], input='<?php ' + bootstrap + code, capture_output=True, text=True, env=env, timeout=120)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


class Connection:
    """A database connection of its own that runs one statement per line."""

    def __init__(self):
        self.process = subprocess.Popen(['php', '-r', bootstrap + 'while (($sql = fgets(STDIN)) !== false) { $db->query(trim($sql)); echo "ok\\n"; }'],
                                        stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True, env=env)

    def run(self, sql):
        self.process.stdin.write(sql + '\n')
        self.process.stdin.flush()
        check(self.process.stdout.readline().strip() == 'ok', 'Holder: ' + sql)

    def close(self):
        self.process.stdin.close()
        self.process.wait(timeout=20)


def reservation(kind, day, results):
    # The private reservation of the service, as process() calls it for a queued item (id 0: none is started, so the
    # reservation ends after the usage row was read for update, without changing it).
    call = {'suggest': "(new ReflectionMethod(Mail_Service_Suggest::class, 'reserve'))->invoke(null, $db, ['clientid' => 1, 'id' => 0, 'generation' => 0], $day, $access)",
            'worker': "(new ReflectionMethod(Mail_Service_AiWorker::class, 'reserve'))->invoke(new Mail_Service_AiWorker($db), ['clientid' => 1, 'id' => 0, 'state' => 'queued', 'generation' => 0, 'origin' => 'manual'], $day, $access)"}[kind]
    result = subprocess.run(['php'], input='<?php ' + bootstrap + f"$day = {json.dumps(day)}; $access = ['keyid' => $db->fetchOne('SELECT SHA2(credential, 256) FROM mailaiaccess WHERE clientid = 1')];"
                            f" try {{ echo json_encode({call}); }} catch (Zend_Db_Exception $e) {{ echo json_encode('error ' . ($e->getPrevious() instanceof PDOException ? $e->getPrevious()->errorInfo[1] : $e->getCode())); }}",
                            capture_output=True, text=True, env=env, timeout=120)
    results.put(result.stdout.strip() or result.stderr.strip()[-300:])


access = php("echo json_encode($db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1'));")
try:
    php("$now = gmdate('Y-m-d H:i:s'); $db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 1000, ?, ?, ?, 4)'"
        " . ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 1000, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',"
        " [DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-reserve-' . bin2hex(random_bytes(12))), $now, $now]);"
        f" $db->query('DELETE FROM mailaiusage WHERE clientid = 1 AND day IN (?, ?)', {json.dumps(DAYS)}); echo 'null';")
    scenarios = [(kinds, existing, 'COMMIT') for kinds in [('suggest', 'suggest'), ('worker', 'worker'), ('suggest', 'worker')] for existing in (True, False)]
    scenarios += [(('suggest', 'worker', 'worker'), True, 'COMMIT'), (('suggest', 'worker', 'worker'), False, 'COMMIT'), (('suggest', 'worker', 'worker'), False, 'ROLLBACK'),
                  (('worker', 'worker'), False, 'ROLLBACK')]
    for kinds, existing, end in scenarios:
        day = DAYS[0] if existing else DAYS[1]
        if existing:
            php(f"$db->query('INSERT INTO mailaiusage (clientid, day, calls) VALUES (1, ?, 7)', [{json.dumps(day)}]); echo 'null';")
        holder = Connection()
        holder.run('BEGIN')
        holder.run(f"SELECT calls FROM mailaiusage WHERE clientid = 1 AND day = '{day}' FOR UPDATE" if existing else f"INSERT INTO mailaiusage (clientid, day, calls) VALUES (1, '{day}', 7)")
        results = queue.Queue()
        threads = [threading.Thread(target=reservation, args=(kind, day, results)) for kind in kinds]
        for thread in threads:
            thread.start()
        waiting = 0
        for _ in range(200):
            # Waiting in the statement on the usage row (information_schema.INNODB_TRX does not show these waits as LOCK WAIT).
            waiting = php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND COMMAND = \\'Query\\' AND INFO LIKE ?', ['INSERT%mailaiusage%{day}%']));")
            if waiting == len(kinds):
                break
            time.sleep(.05)
        check(waiting == len(kinds), f'All reservations wait for the usage row: {waiting} {[results.get_nowait() for _ in range(results.qsize())]}')
        # All are let go at the same moment.
        holder.run(end)
        holder.close()
        for thread in threads:
            thread.join(timeout=120)
        ended = sorted(results.get_nowait() for _ in kinds)
        label = ' and '.join(kinds) + (' on the existing row of the day' if existing else ' on the first row of a day')
        label += ' rolled back' if end == 'ROLLBACK' else ''
        check(ended == ['"gone"'] * len(kinds), f'No deadlock, {label}: {ended}')
        # A first row rolled back is gone; the reservations, which start nothing, leave none either.
        check(php(f"echo json_encode((int)$db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = 1 AND day = ?', [{json.dumps(day)}]));") == (0 if end == 'ROLLBACK' else 7), f'The count stays, {label}')
        php(f"$db->query('DELETE FROM mailaiusage WHERE clientid = 1 AND day = ?', [{json.dumps(day)}]); echo 'null';")
    print(f'PASS: {checks} checks of two and three reservations of the daily limit at the same moment')
finally:
    php(f"$db->query('DELETE FROM mailaiusage WHERE clientid = 1 AND day IN (?, ?)', {json.dumps(DAYS)}); $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');"
        f" foreach (json_decode({json.dumps(json.dumps(access))}, true) as $row) $db->insert('mailaiaccess', $row); echo 'null';")
