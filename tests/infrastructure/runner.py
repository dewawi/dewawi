#!/usr/bin/env python3
"""Check tests/run.py on stub suites in a scratch repository with locks of its own; the shared test lock is not used.

    python3 -B tests/infrastructure/runner.py
"""
import fcntl
import json
import os
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import time
from pathlib import Path

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

RUNNER = Path(__file__).resolve().parents[1] / 'run.py'
STUB = '''import os, subprocess, sys, tempfile, time
mode = sys.argv[1]
if mode == 'pass': print('PASS: fine')
elif mode == 'skip': print('PASS: part'); print('SKIP: other part')
elif mode == 'fail': print('PASS: part'); sys.exit(3)
elif mode == 'flaky': print('PASS: part'); sys.exit(0 if os.environ.get('STUB_FLAKY') == 'pass' else 3)
elif mode == 'slot': print('slot', os.environ.get('DEWAWI_TEST_SLOT')); time.sleep(float(sys.argv[2]) if len(sys.argv) > 2 else 0); print('PASS: slot')
elif mode == 'leave':
    directory = tempfile.mkdtemp(prefix='dewawi-runner-check-')
    subprocess.Popen([sys.executable, '-c', 'import time; time.sleep(600)', directory], start_new_session=True)
    print('PASS: left', directory)
elif mode == 'hang': time.sleep(600)
elif mode == 'orphans':
    # Five descendants end after their parent did; the runner adopts them as subreaper and has to collect them during the run.
    for _ in range(5):
        subprocess.run([sys.executable, '-c', 'import subprocess, sys; subprocess.Popen([sys.executable, "-c", "import time; time.sleep(0.2)"])'])
    time.sleep(3)
    runner = str(os.getppid())
    zombies = 0
    for entry in filter(str.isdigit, os.listdir('/proc')):
        try:
            state, parent = open(f'/proc/{entry}/stat').read().rsplit(')', 1)[1].split()[:2]
        except OSError:
            continue
        zombies += state == 'Z' and parent == runner
    print(f'PASS: {zombies} zombies')
elif mode == 'counted': print('PASS: 4 first checks'); print('PASS: 7 checks in all')
elif mode == 'named': print('PASS e6-values-proof (12 checks)')
elif mode == 'uncounted': print('PASS: isolated rollback and 2 concurrent requests at 390px')
elif mode == 'trailing': print('PASS: HTTP guards; 851 checks on 10.11')
elif mode == 'checks': print('step'); print('OK (3 checks)')
elif mode == 'checks-fail': print('OK (3 checks)'); sys.exit(1)
elif mode == 'ok-early': print('OK (3 checks)'); print('more output')
elif mode == 'unittest': print('.' * 2); print('-' * 70); print('Ran 2 tests in 0.001s'); print(); print('OK')
elif mode == 'unittest-skip': print('Ran 2 tests in 0.001s'); print(); print('OK (skipped=1)')
elif mode == 'bare-ok': print('OK')
elif mode == 'zero-checks': print('OK (0 checks)')
elif mode == 'unittest-zero': print('Ran 0 tests in 0.000s'); print(); print('OK')
elif mode in ('json', 'json-failed', 'json-nested', 'json-zero', 'json-text-count'):
    import json
    document = {'status': 'passed', 'checks': 2} if mode == 'json' else {'status': 'passed', 'checks': 0} if mode == 'json-zero' else {'status': 'passed', 'checks': '3'} if mode == 'json-text-count' else {'status': 'failed'} if mode == 'json-failed' else {'results': [{'status': 'passed'}]}
    print('{"note": "earlier object"}'); print(json.dumps(document, indent=2))
'''
# The mail suite and its timing suite: they print what they got and end with the exit code they are told.
MAIL_STUB = '''import os, sys, time
name = 'timing' if sys.argv[0].endswith('timing.py') else 'mail'
print(name, 'timing=' + os.environ.get('DEWAWI_MAIL_TIMING', '-'), 'slot=' + os.environ.get('DEWAWI_TEST_SLOT', '-'), flush=True)
time.sleep(float(os.environ.get('STUB_' + name.upper() + '_SLEEP', '0')))
print('PASS: 1 ' + name + ' check')
sys.exit(int(os.environ.get('STUB_' + name.upper() + '_EXIT', '0')))
'''
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-runner-'))
try:
    shared = work / 'shared'
    for name in ['tests/stub.py', 'tests/security/repo-data.py', 'tests/security/auth-http.py', 'tests/items/technical-data.py', 'tests/translations/acceptance-suites.py']:
        (shared / name).parent.mkdir(parents=True, exist_ok=True)
        (shared / name).write_text(STUB)
    for name in ['tests/mail/run.py', 'tests/mail/timing.py']:
        (shared / name).parent.mkdir(parents=True, exist_ok=True)
        (shared / name).write_text(MAIL_STUB)
    for name in ['tests/admin/update-worker.py', 'tests/admin/update-database.py']:
        (shared / name).parent.mkdir(parents=True, exist_ok=True)
        (shared / name).write_text("print('PASS: fine')\n")
    (shared / 'tests/run.py').write_bytes(RUNNER.read_bytes())
    git = ['git', '-C', str(shared), '-c', 'user.name=runner check', '-c', 'user.email=runner@check.invalid']
    subprocess.run(['git', 'init', '-q', str(shared)], check=True)
    subprocess.run(git + ['add', '-A'], check=True)
    subprocess.run(git + ['commit', '-q', '-m', 'stub suites'], check=True)

    def run(*arguments, options=()):
        result = subprocess.run([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--fresh', '--timeout', '5', '--grace', '2', *options, '--', *arguments],
                                capture_output=True, text=True, timeout=120)
        return result.returncode, result.stdout, result.stderr

    for mode, code, status in [('pass', 0, 'PASS'), ('skip', 77, 'SKIP'), ('silent', 78, 'NO-PASS'), ('fail', 3, 'FAIL'), ('hang', 124, 'TIMEOUT')]:
        returned, _, errors = run('python3', 'tests/stub.py', mode)
        check(returned == code and f'run: {status}:' in errors, f'{mode}: expected {status} ({code}), got {returned}: {errors[-500:]}')

    # Closing formats count only as the end of the output and only as a complete pass; the exit code still decides first.
    for mode, code, status, closing in [('checks', 0, 'PASS', 'checks'), ('unittest', 0, 'PASS', 'unittest'), ('json', 0, 'PASS', 'json'),
                                        ('unittest-skip', 77, 'SKIP', 'unittest-skip'), ('checks-fail', 1, 'FAIL', 'checks'), ('ok-early', 78, 'NO-PASS', None),
                                        ('bare-ok', 78, 'NO-PASS', None), ('json-failed', 78, 'NO-PASS', None), ('json-nested', 78, 'NO-PASS', None),
                                        ('zero-checks', 78, 'NO-PASS', None), ('unittest-zero', 78, 'NO-PASS', None), ('json-zero', 78, 'NO-PASS', None), ('json-text-count', 78, 'NO-PASS', None)]:
        returned, _, errors = run('python3', 'tests/stub.py', mode)
        logged = json.loads((shared / '.git/dewawi-test-runs.jsonl').read_text().splitlines()[-1])
        check(returned == code and f'run: {status}:' in errors and logged['status'] == status and logged.get('closing') == closing,
              f'{mode}: expected {status} ({code}) with closing {closing}, got {returned}, {logged.get("closing")}: {errors[-500:]}')
        check(logged.get('checks') == {'checks': 3, 'checks-fail': 3, 'unittest': 2, 'json': 2}.get(mode), f'{mode}: wrong check count in the run log: {logged.get("checks")}')

    # The run log keeps the values of the listed variables, of other DEWAWI_* variables only their names, the check count
    # of the last PASS line and the version of the mariadbd a suite would start.
    result = subprocess.run([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--fresh', '--timeout', '5', '--', 'python3', 'tests/stub.py', 'counted'],
                            capture_output=True, text=True, timeout=120, env=dict(os.environ, TZ='Europe/Berlin', DEWAWI_RUNNER_CHECK_PASSWORD='not-in-the-log'))
    raw = (shared / '.git/dewawi-test-runs.jsonl').read_text().splitlines()[-1]
    logged = json.loads(raw)
    version = subprocess.run(['mariadbd', '--version'], capture_output=True, text=True).stdout.split()[2] if shutil.which('mariadbd') else None
    check(result.returncode == 0 and logged['env'].get('TZ') == 'Europe/Berlin' and 'DEWAWI_RUNNER_CHECK_PASSWORD' in logged['env_names'] and 'not-in-the-log' not in raw
          and logged.get('checks') == 7 and logged.get('mariadb') == version, f'Run log without variables, check count or MariaDB version: {raw} {result.stderr[-500:]}')

    returned, _, errors = run('tests/stub.py', 'pass')
    check(returned == 126 and 'cannot start tests/stub.py' in errors and 'run: FAIL: exit 126' in errors, f'A script without interpreter is not refused before the lock: {errors[-500:]}')

    returned, output, errors = run('python3', 'tests/stub.py', 'slot', options=['--pilot'])
    check(returned == 0 and 'slot 1' in output, f'A pilot run does not get slot 1: {output} {errors[-500:]}')

    # Two slot runs overlap (the queue lets the second one go within a poll); a third waits. With dewawi-tests-single-slot they use slot 1 one after the other.
    def slots(count, pause):
        started = [subprocess.Popen([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--fresh', '--pilot', '--', 'python3', 'tests/stub.py', 'slot', str(pause)],
                                    stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True) for _ in range(count)]
        return [(process.wait(timeout=120), *process.communicate()) for process in started]
    begun = time.monotonic()
    results = slots(3, 3)
    waited = [float(re.search(r'lock_wait_s ([0-9.]+)', errors).group(1)) for _, _, errors in results]
    check(all(code == 0 for code, _, _ in results) and {out.split()[1] for _, out, _ in results} == {'1', '2'} and max(sorted(waited)[:2]) < 1 and sorted(waited)[2] >= 2,
          f'Three slot runs did not run two at a time: {results}')
    git_dir = shared / '.git'
    (git_dir / 'dewawi-tests-single-slot').touch()
    begun = time.monotonic()
    results = slots(2, 2)
    (git_dir / 'dewawi-tests-single-slot').unlink()
    check(all(code == 0 and 'slot 1' in out for code, out, _ in results) and time.monotonic() - begun >= 4, f'The single slot switch did not serialize the slot runs: {results}')

    # dewawi-tests-slots sets the number of slots for the approved measurement (at most four); the single slot switch
    # still wins, and anything else in the file means two.
    for content, count in [('3', 3), ('4\n', 4)]:
        (git_dir / 'dewawi-tests-slots').write_text(content)
        results = slots(count + 1, 5)  # the runs behind the next one in line look once a second, so the last slots fill within ~1 s
        waited = sorted(float(re.search(r'lock_wait_s ([0-9.]+)', errors).group(1)) for _, _, errors in results)
        logged = [json.loads(line) for line in (git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines()[-(count + 1):]]
        check(all(code == 0 for code, _, _ in results) and {out.split()[1] for _, out, _ in results} == {str(n) for n in range(1, count + 1)}
              and waited[count - 1] < 2 and waited[count] >= 3 and all(entry.get('slots') == count for entry in logged),
              f'{count} slots from dewawi-tests-slots did not run {count} at a time: {waited} {results}')
    (git_dir / 'dewawi-tests-single-slot').touch()
    results = slots(2, 1)
    (git_dir / 'dewawi-tests-single-slot').unlink()
    check(all(code == 0 and 'slot 1' in out for code, out, _ in results), f'The single slot switch did not win over dewawi-tests-slots: {results}')
    for content in ('5', 'three', '0'):
        (git_dir / 'dewawi-tests-slots').write_text(content)
        results = slots(3, 3)
        check({out.split()[1] for _, out, _ in results} == {'1', '2'}, f'dewawi-tests-slots {content!r} did not mean two slots: {results}')
    (git_dir / 'dewawi-tests-slots').unlink()

    # An exclusive run that waits for a slot run keeps later slot runs out: it starts before them, not after.
    def start(name, pilot):
        return subprocess.Popen([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--fresh', *(['--pilot'] if pilot else []), '--', 'python3', 'tests/stub.py', 'slot', '4' if name == 'first' else '0', name],
                                stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    first = start('first', True)
    time.sleep(1)
    exclusive = start('exclusive', False)
    time.sleep(1)
    later = start('later', True)
    results = [(process.wait(timeout=120), *process.communicate()) for process in (first, exclusive, later)]
    began = {entry['command'][-1]: entry['began_at'] for entry in map(json.loads, (shared / '.git' / 'dewawi-test-runs.jsonl').read_text().splitlines()) if entry['command'][-1] in ('first', 'exclusive', 'later')}
    check(all(code == 0 for code, _, _ in results) and began['first'] < began['exclusive'] < began['later'], f'A waiting exclusive run was overtaken by a later slot run: {began} {results}')

    # The queue lets the waiting runs start by priority, then in the order they came; --queue shows it.
    (git_dir / 'dewawi-tests-single-slot').touch()
    def queued(name, pilot, priority, pause='0'):
        return subprocess.Popen([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--fresh', '--priority', priority, *(['--pilot'] if pilot else []), '--', 'python3', 'tests/stub.py', 'slot', pause, name],
                                stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    processes = [queued('blocker', False, 'normal', '5')]
    for name, pilot, priority in [('normal-1', True, 'normal'), ('normal-2', True, 'normal'), ('focus', True, 'focus'), ('fix', True, 'fix'), ('acceptance', False, 'acceptance')]:
        time.sleep(0.6)
        processes.append(queued(name, pilot, priority))
    time.sleep(1)
    shown = subprocess.run([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--queue'], capture_output=True, text=True, timeout=60).stdout
    results = [(process.wait(timeout=120), *process.communicate()) for process in processes]
    (git_dir / 'dewawi-tests-single-slot').unlink()
    began = {entry['command'][-1]: entry['began_at'] for entry in map(json.loads, (git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines()) if entry['command'][-1] in ('blocker', 'normal-1', 'normal-2', 'focus', 'fix', 'acceptance')}
    order = sorted(began, key=began.get)
    check(all(code == 0 for code, _, _ in results) and order == ['blocker', 'acceptance', 'fix', 'focus', 'normal-1', 'normal-2'], f'Queue order {order} {results}')
    lines = shown.splitlines()
    check(lines[:1] == ['1 running, 5 waiting'] and [line.split()[1] for line in lines[1:]] == ['normal', 'acceptance', 'fix', 'focus', 'normal', 'normal'] and lines[1].split()[0] == 'running',
          f'--queue did not show the running run and the waiting ones in order: {shown}')
    check(json.loads((git_dir / 'dewawi-tests-queue.json').read_text()) == [], 'Tickets left in the queue')

    # A normal run that has waited 30 minutes is ordered with the focus runs by arrival, so it is not starved by later focus
    # runs, never above them; acceptance and fix still go first. Its ticket is backdated here instead of waiting half an hour.
    (git_dir / 'dewawi-tests-single-slot').touch()
    processes = [queued('blocker-4', False, 'normal', '5')]
    time.sleep(0.6)
    processes.append(queued('aged', True, 'normal'))
    for _ in range(50):
        if any(ticket['command'].endswith(' aged') for ticket in json.loads((git_dir / 'dewawi-tests-queue.json').read_text())):
            break
        time.sleep(0.1)
    with open(git_dir / 'dewawi-tests-queue.lock', 'a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        tickets = json.loads((git_dir / 'dewawi-tests-queue.json').read_text())
        for ticket in tickets:
            if ticket['command'].endswith(' aged'):
                ticket['enqueued'] -= 31 * 60
        (git_dir / 'dewawi-tests-queue.json').write_text(json.dumps(tickets))
    for name, priority in [('focus-later', 'focus'), ('normal-later', 'normal'), ('fix-later', 'fix'), ('acceptance-later', 'acceptance')]:
        time.sleep(0.6)
        processes.append(queued(name, True, priority))
    time.sleep(1)
    shown = subprocess.run([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--queue'], capture_output=True, text=True, timeout=60).stdout
    results = [(process.wait(timeout=120), *process.communicate()) for process in processes]
    (git_dir / 'dewawi-tests-single-slot').unlink()
    entries = {entry['command'][-1]: entry for entry in map(json.loads, (git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines())
               if entry['command'][-1] in ('blocker-4', 'aged', 'focus-later', 'normal-later', 'fix-later', 'acceptance-later')}
    order = sorted(entries, key=lambda name: entries[name]['began_at'])
    check(all(code == 0 for code, _, _ in results) and order == ['blocker-4', 'acceptance-later', 'fix-later', 'aged', 'focus-later', 'normal-later'], f'Aged queue order {order} {results}')
    check(entries.get('aged', {}).get('aged_after_s') == 1800 and 'aged_after_s' not in entries.get('normal-later', {}) and 'normal+' in shown,
          f'The aged run is not marked in the run log or --queue: {entries.get("aged")} {shown}')

    # A run that waits behind a lock holder without a ticket (the bare flock line, runners before the queue) logs who it is:
    # PID, working directory, program, test scripts and Claude session of their paths; no other command line words.
    session = '0123abcd-4567-89ab-cdef-0123456789ab'
    holder = subprocess.Popen(['flock', str(git_dir / 'dewawi-tests.lock'), sys.executable, '-c', 'import time; time.sleep(8)  # not-in-the-log',
                               f'/tmp/claude-1001/project/{session}/tests/x/holder.py', 'X=not-in-the-log tests/x/other.py'], cwd=str(work))
    time.sleep(1)
    returned, _, errors = run('python3', 'tests/stub.py', 'pass', options=['--timeout', '30'])
    holder.wait(timeout=30)
    raw = (git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines()[-1]
    noted = json.loads(raw).get('untracked_holders', [])
    summary = subprocess.run([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--summary'], capture_output=True, text=True, timeout=60).stdout
    check(returned == 0 and [(entry['pid'], entry['program'], entry['locks'], entry['session'], entry['cwd']) for entry in noted]
          == [(holder.pid, 'flock', ['dewawi-tests.lock'], session, str(work))] and 'not-in-the-log' not in raw
          and noted[0]['scripts'] == [f'/tmp/claude-1001/project/{session}/tests/x/holder.py', 'tests/x/other.py']
          and f'session {session}  in {work}' in summary, f'Lock holder without ticket not logged as expected: {noted} {summary[-500:]} {errors[-300:]}')

    # Runners of an older version stay in memory while they wait. The aging is written into the queue file, so a runner that
    # knows no aging (the queue of 8b884a7d) and a current one see the same order: an aged normal run of the old runner
    # ahead of a later focus run of the current one does not leave both waiting for each other.
    old_runner = work / 'old-runner' / 'tests' / 'run.py'
    old_runner.parent.mkdir(parents=True)
    shown = subprocess.run(['git', '-C', str(RUNNER.parents[1]), 'show', '8b884a7d:tests/run.py'], capture_output=True, text=True)
    check(shown.returncode == 0, 'The runner of 8b884a7d is needed for the mixed version check; run it in a full clone: ' + shown.stderr.strip())
    old_runner.write_text(shown.stdout)
    (git_dir / 'dewawi-tests-single-slot').touch()
    blocker = queued('blocker-5', False, 'normal', '4')
    time.sleep(0.6)
    old = subprocess.Popen([sys.executable, '-B', str(old_runner), '--shared', str(shared), '--pilot', '--', 'python3', 'tests/stub.py', 'slot', '0', 'old-aged'],
                           stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    for _ in range(50):
        if any(ticket['command'].endswith(' old-aged') for ticket in json.loads((git_dir / 'dewawi-tests-queue.json').read_text())):
            break
        time.sleep(0.1)
    with open(git_dir / 'dewawi-tests-queue.lock', 'a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        tickets = json.loads((git_dir / 'dewawi-tests-queue.json').read_text())
        for ticket in tickets:
            if ticket['command'].endswith(' old-aged'):
                ticket['enqueued'] -= 31 * 60
        (git_dir / 'dewawi-tests-queue.json').write_text(json.dumps(tickets))
    time.sleep(0.6)
    current = queued('focus-current', True, 'focus')
    try:
        ended = [process.wait(timeout=60) for process in (blocker, old, current)]
    except subprocess.TimeoutExpired:
        ended = None
        for process in (blocker, old, current):
            process.send_signal(signal.SIGINT)  # own runners: they remove their tickets and stop their suites
        for process in (blocker, old, current):
            process.wait(timeout=60)
    (git_dir / 'dewawi-tests-single-slot').unlink()
    entries = {entry['command'][-1]: entry for entry in map(json.loads, (git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines())
               if entry['command'][-1] in ('old-aged', 'focus-current')}
    check(ended == [0, 0, 0] and set(entries) == {'old-aged', 'focus-current'} and entries['old-aged']['began_at'] < entries['focus-current']['began_at'],
          f'An old and a current runner waited for each other: {ended} {sorted(entries)}')

    # A waiting run whose ticket went missing puts it back and starts; entries that are no ticket are dropped, not fatal.
    blocker = queued('blocker-3', False, 'normal', '3')
    time.sleep(1)
    waiting = queued('lost-ticket', False, 'normal')
    time.sleep(1)
    (git_dir / 'dewawi-tests-queue.json').write_text('[]')
    check(blocker.wait(timeout=60) == 0 and waiting.wait(timeout=30) == 0, 'A run whose ticket was removed did not start after the blocker')
    for broken in ['[{"foo": 1}]', '{"pid": 1}', '[1, "x", {"pid": "1", "start": 1, "priority": "normal", "enqueued": 1, "state": "waiting"}, {"pid": 1, "start": 1, "priority": "urgent", "enqueued": 1, "state": "waiting"}]', 'not json']:
        (git_dir / 'dewawi-tests-queue.json').write_text(broken)
        returned, _, errors = run('python3', 'tests/stub.py', 'pass')
        shown = subprocess.run([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--queue'], capture_output=True, text=True, timeout=60)
        check(returned == 0 and shown.returncode == 0 and json.loads((git_dir / 'dewawi-tests-queue.json').read_text()) == [], f'Broken queue {broken}: {returned} {errors[-300:]} {shown.stderr[-300:]}')

    # A ticket of a process that is gone does not hold up the queue; an interrupted waiting run leaves the queue.
    (git_dir / 'dewawi-tests-queue.json').write_text(json.dumps([{'pid': 2 ** 22 + 1, 'start': 1, 'priority': 'acceptance', 'pilot': False, 'command': 'gone',
                                                                   'commit': '0', 'enqueued': 1.0, 'state': 'waiting'}]))
    returned, _, errors = run('python3', 'tests/stub.py', 'pass')
    check(returned == 0 and json.loads((git_dir / 'dewawi-tests-queue.json').read_text()) == [], f'A stale ticket held up the queue: {errors[-500:]}')
    blocker = queued('blocker-2', False, 'normal', '4')
    time.sleep(1)
    waiting = queued('interrupted', False, 'normal')
    time.sleep(1.5)
    waiting.send_signal(signal.SIGINT)
    waited = waiting.wait(timeout=60)
    tickets = [ticket['command'] for ticket in json.loads((git_dir / 'dewawi-tests-queue.json').read_text())]
    check(waited == 130 and not any('interrupted' in command for command in tickets) and any('blocker-2' in command for command in tickets), f'Interrupted waiting run: {waited} {tickets}')
    check(blocker.wait(timeout=60) == 0, 'The blocker failed')

    # Every run that held a lock is in the shared run log, and --summary evaluates it.
    log = [json.loads(line) for line in (git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines()]
    check(len(log) >= 10 and all({'status', 'began_at', 'ended_at', 'suite_s', 'low_memory_mb', 'low_tmp_free_mb'} <= set(entry) for entry in log if entry['status'] != 'INTERRUPTED'), f'Incomplete run log: {log[-1]}')
    summary = subprocess.run([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--summary'], capture_output=True, text=True, timeout=60)
    check(summary.returncode == 0 and f'{len(log)} runs' in summary.stdout and 'at most 4 at the same time' in summary.stdout and 'tests/stub.py' in summary.stdout
          and 'lock wait median' in summary.stdout and re.search(r'tests/stub.py .* 7  ', summary.stdout),
          f'Summary of the run log: {summary.stdout} {summary.stderr}')

    # The serial suites are refused in a slot before anything is cloned or locked, also when named by an absolute path.
    for suite in ['tests/security/auth-http.py', './tests/items/technical-data.py', 'tests/translations/acceptance-suites.py', 'tests/mail/timing.py', str(shared / 'tests/security/auth-http.py')]:
        returned, output, errors = run('python3', '-B', suite, 'pass', options=['--pilot'])
        check(returned == 2 and 'start it without --pilot' in errors and len(errors.splitlines()) == 1 and not output, f'--pilot accepted the serial suite {suite}: {returned} {errors[-500:]}')
        returned, _, errors = run('python3', '-B', suite, 'pass')
        check(returned == 0 and 'run: PASS:' in errors, f'The serial suite {suite} does not run under the ordinary lock: {errors[-500:]}')
    # update-worker.py is serial only with --database-only, whose catalog step has a fixed 15 s limit; its other variants keep the slots.
    for arguments, serial in [(['tests/admin/update-worker.py', '--database-only'], True), (['tests/admin/update-database.py'], True), (['tests/admin/update-worker.py', '--patch-only'], False)]:
        returned, _, errors = run('python3', '-B', *arguments, options=['--pilot'])
        check((returned == 2 and 'start it without --pilot' in errors) if serial else (returned == 0 and 'run: PASS:' in errors), f'--pilot for {arguments}: {returned} {errors[-500:]}')
        if serial:
            returned, _, errors = run('python3', '-B', *arguments)
            check(returned == 0 and 'run: PASS:' in errors, f'{arguments} does not run under the ordinary lock: {errors[-500:]}')

    # A slot run of the mail suite leaves its wall-clock limits to tests/mail/timing.py, which follows under the ordinary lock
    # in the same copy; the call passes only if both pass. Without --pilot the mail suite checks everything itself.
    def mail(options=('--pilot',), **variables):
        result = subprocess.run([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--fresh', '--timeout', '20', '--grace', '2', *options, '--', 'python3', '-B', 'tests/mail/run.py'],
                                capture_output=True, text=True, timeout=120, env=dict(os.environ, **variables))
        logged = [json.loads(line) for line in (git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines()[-2:]]
        return result.returncode, result.stdout, result.stderr, logged
    before = len((git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines())
    returned, output, errors, logged = mail()
    check(returned == 0 and 'mail timing=separate slot=1' in output and 'timing timing=- slot=-' in output and output.index('mail timing') < output.index('timing timing')
          and len((git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines()) == before + 2
          and logged[0]['pilot'] and logged[0]['env'].get('DEWAWI_MAIL_TIMING') == 'separate' and logged[0]['status'] == 'PASS'
          and not logged[1]['pilot'] and 'DEWAWI_MAIL_TIMING' not in logged[1]['env'] and logged[1]['command'][-1] == 'tests/mail/timing.py' and logged[1]['status'] == 'PASS',
          f'The timing suite does not follow a slot run of the mail suite: {returned} {output} {errors[-800:]} {logged}')
    returned, output, errors, logged = mail(STUB_TIMING_EXIT='1')
    check(returned == 1 and logged[1]['status'] == 'FAIL' and logged[1]['command'][-1] == 'tests/mail/timing.py', f'A failing timing suite does not fail the call: {returned} {errors[-500:]}')
    returned, output, errors, logged = mail(STUB_MAIL_EXIT='3')
    check(returned == 3 and 'timing timing' not in output and logged[1]['command'][-1] == 'tests/mail/run.py' and logged[1]['status'] == 'FAIL', f'The timing suite ran after a failed mail suite: {returned} {output}')
    returned, output, errors, logged = mail(options=(), DEWAWI_MAIL_TIMING='separate')
    check(returned == 0 and 'mail timing=- slot=-' in output and 'timing timing' not in output and 'DEWAWI_MAIL_TIMING' not in logged[1]['env'],
          f'An ordinary run of the mail suite does not check everything itself: {returned} {output}')
    interrupted = subprocess.Popen([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--fresh', '--timeout', '20', '--grace', '2', '--pilot', '--', 'python3', '-B', 'tests/mail/run.py'],
                                   stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, env=dict(os.environ, STUB_TIMING_SLEEP='30'))
    for _ in range(100):
        if any(ticket['command'].endswith('tests/mail/timing.py') and ticket['state'] == 'running' for ticket in json.loads((git_dir / 'dewawi-tests-queue.json').read_text() or '[]')):
            break
        time.sleep(0.2)
    interrupted.send_signal(signal.SIGTERM)
    returned = interrupted.wait(timeout=60)
    check(returned not in (0, 77) and not any(ticket['command'].endswith('tests/mail/timing.py') for ticket in json.loads((git_dir / 'dewawi-tests-queue.json').read_text() or '[]')),
          f'A call stopped during the timing suite passed or left its ticket: {returned} {interrupted.communicate()}')

    # A passing run is taken over for the same fingerprint (tree with uncommitted files, command, variables, versions,
    # runner) for a week; anything else runs. The taken over result is logged apart and names the run it relies on.
    def plain(*arguments, options=(), copy=None, **variables):
        command = [sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--timeout', '5', '--grace', '2', *(['--in', str(copy)] if copy else []), *options, '--', *arguments]
        result = subprocess.run(command, capture_output=True, text=True, timeout=120, env=dict(os.environ, **variables))
        return result.returncode, result.stderr, len((git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines())
    reused_log = git_dir / 'dewawi-test-reused.jsonl'
    copy = work / 'reuse-copy'
    subprocess.run(['git', 'clone', '-q', str(shared), str(copy)], check=True)
    # The same tree in another copy has the same fingerprint, so start from a run of its own.
    _, _, ran = plain('python3', 'tests/stub.py', 'checks', options=['--fresh'], copy=copy)
    first = json.loads((git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines()[-1])
    returned, errors, now = plain('python3', 'tests/stub.py', 'checks', copy=copy)
    taken = json.loads(reused_log.read_text().splitlines()[-1]) if reused_log.exists() else {}
    # The takeover names the run id of the run it relies on (its line in the run log), also in the closing status line.
    check(returned == 0 and now == ran and f'taken over from run {ran} of' in errors and re.search(rf'^run: PASS: .*reused_run {ran}\b', errors, re.M)
          and taken.get('reused_run') == ran and taken.get('reused_from') == first['began_at'] and taken.get('fingerprint') == first['fingerprint'] and taken.get('checks') == 3,
          f'A passing run with the same fingerprint is not taken over: {returned} {errors[-500:]} {taken}')
    returned, errors, now = plain('python3', 'tests/stub.py', 'checks', options=['--fresh'], copy=copy)
    check(returned == 0 and now == ran + 1 and 'taken over' not in errors, f'--fresh did not run the suite: {errors[-300:]}')
    # Each difference runs the suite once; a repeat of that state is taken over.
    for label, arguments, variables, change, undo in [
            ('another TZ', ('checks',), {'TZ': 'Asia/Tokyo'}, None, None),
            ('another DEWAWI_ value', ('checks',), {'DEWAWI_RUNNER_CHECK_X': '1'}, None, None),
            ('a changed file', ('checks',), {}, lambda: (copy / 'tests/stub.py').write_text(STUB + '\n# changed\n'), lambda: (copy / 'tests/stub.py').write_text(STUB)),
            ('an untracked file', ('checks',), {}, lambda: (copy / 'tests/new.txt').write_text('new'), lambda: (copy / 'tests/new.txt').unlink()),
            ('another command', ('counted',), {}, None, None)]:
        if change:
            change()
        _, _, before = plain('python3', 'tests/stub.py', 'pass', options=['--fresh'], copy=copy)
        returned, errors, after = plain('python3', 'tests/stub.py', *arguments, copy=copy, **variables)
        check(returned == 0 and after == before + 1 and 'taken over' not in errors, f'{label}: an earlier run with another fingerprint was taken over: {errors[-300:]}')
        returned, errors, again = plain('python3', 'tests/stub.py', *arguments, copy=copy, **variables)
        check(returned == 0 and again == after and 'taken over' in errors, f'{label}: a repeat of the same state is not taken over: {errors[-300:]}')
        if undo:
            undo()
    # Each difference by itself gives another fingerprint than the first run.
    prints = {json.loads(line)['fingerprint'] for line in (git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines()[ran:]}
    check(len(prints) >= 7, f'Differences in variables, files or command do not change the fingerprint: {len(prints)}')
    returned, errors, before = plain('python3', 'tests/stub.py', 'fail', copy=copy)
    returned, errors, after = plain('python3', 'tests/stub.py', 'fail', copy=copy)
    check(returned == 3 and after == before + 1, f'A failed run was taken over: {errors[-300:]}')
    plain('python3', 'tests/security/repo-data.py', 'pass', copy=copy)
    returned, errors, before = plain('python3', 'tests/security/repo-data.py', 'pass', copy=copy)
    returned, errors, after = plain('python3', 'tests/security/repo-data.py', 'pass', copy=copy)
    check(after == before + 1 and 'taken over' not in errors, f'A suite with inputs outside the copy was taken over: {errors[-300:]}')
    # A later failure with the same fingerprint is not hidden by an earlier pass.
    _, _, before = plain('python3', 'tests/stub.py', 'flaky', options=['--fresh'], copy=copy, STUB_FLAKY='pass')
    plain('python3', 'tests/stub.py', 'flaky', options=['--fresh'], copy=copy, STUB_FLAKY='fail')
    returned, errors, after = plain('python3', 'tests/stub.py', 'flaky', copy=copy, STUB_FLAKY='pass')
    check(after == before + 2 and 'taken over' not in errors, f'A pass was taken over across a later failure with the same fingerprint: {errors[-300:]}')
    # An acceptance run always runs.
    plain('python3', 'tests/stub.py', 'checks', copy=copy)
    returned, errors, before = plain('python3', 'tests/stub.py', 'checks', copy=copy)
    returned, errors, after = plain('python3', 'tests/stub.py', 'checks', options=['--priority', 'acceptance'], copy=copy)
    check('taken over' in plain('python3', 'tests/stub.py', 'checks', copy=copy)[1] and after == before + 1 and 'taken over' not in errors, f'An acceptance run was taken over: {errors[-300:]}')
    # Ignored files of the copy, such as its configuration, count with their content.
    (copy / '.gitignore').write_text('configs/site.ini\n')
    (copy / 'configs').mkdir(exist_ok=True)
    (copy / 'configs/site.ini').write_text('a = 1\n')
    plain('python3', 'tests/stub.py', 'checks', options=['--fresh'], copy=copy)
    returned, errors, before = plain('python3', 'tests/stub.py', 'checks', copy=copy)
    check('taken over' in errors, f'A repeat with the same ignored files is not taken over: {errors[-300:]}')
    (copy / 'configs/site.ini').write_text('a = 2\n')
    returned, errors, after = plain('python3', 'tests/stub.py', 'checks', copy=copy)
    check(after == before + 1 and 'taken over' not in errors, f'A run with a changed ignored configuration was taken over: {errors[-300:]}')
    # Only a script of the copy started by its interpreter is taken over: no wrapper, inline code or path outside the copy,
    # because what such a command reads is not in the fingerprint.
    wrapper = work / 'outside-wrapper.sh'
    wrapper.write_text('#!/bin/sh\nexec python3 tests/stub.py checks\n')
    for label, arguments in [('an outside script', ('sh', str(wrapper))), ('an interpreter by its path', ('/usr/bin/python3', 'tests/stub.py', 'checks')), ('a script by its absolute path', ('python3', str(work / 'reuse-copy/../reuse-copy/tests/stub.py'), 'checks')),
                             ('inline code', ('python3', '-c', 'import runpy, sys; sys.argv = ["tests/stub.py", "checks"]; runpy.run_path("tests/stub.py")')),
                             ('a shell string', ('sh', '-c', 'python3 tests/stub.py checks')),
                             ('an argument outside', ('python3', 'tests/stub.py', 'checks', str(wrapper))),
                             ('an option value outside', ('python3', 'tests/stub.py', 'checks', f'--input={wrapper}')),
                             ('an outside directory', ('python3', 'tests/stub.py', 'checks', '..'))]:
        plain(*arguments, copy=copy)
        returned, errors, before = plain(*arguments, copy=copy)
        returned, errors, after = plain(*arguments, copy=copy)
        check(after == before + 1 and 'taken over' not in errors, f'{label}: the run was taken over: {returned} {errors[-300:]}')
    # Nor is a run whose variables bring in inputs beside the copy: an overlay directory is read before the copy's own tree.
    overlay = work / 'overlay'
    (overlay / 'library').mkdir(parents=True)
    (overlay / 'library/x.php').write_text('<?php // 1\n')
    plain('python3', 'tests/stub.py', 'checks', copy=copy, DEWAWI_TEST_OVERLAY=str(overlay))
    (overlay / 'library/x.php').write_text('<?php // 2\n')
    for variables in ({'DEWAWI_TEST_OVERLAY': str(overlay)}, {'DEWAWI_RUNNER_CHECK_INPUT': f'{work}{os.pathsep}x'}, {'DEWAWI_RUNNER_CHECK_INPUT': '../overlay'}, {'PYTHONPATH': 'tests'}):
        returned, errors, before = plain('python3', 'tests/stub.py', 'checks', copy=copy, **variables)
        returned, errors, after = plain('python3', 'tests/stub.py', 'checks', copy=copy, **variables)
        check(after == before + 1 and 'taken over' not in errors, f'{sorted(variables)}: a run with inputs beside the copy through a variable was taken over: {errors[-300:]}')
    # A pilot run is taken over like any other: the slot it got is not part of the fingerprint.
    # A state of its own, so only the pilot run can be taken over.
    (copy / 'tests/pilot.txt').write_text('pilot')
    plain('python3', 'tests/stub.py', 'checks', options=['--fresh', '--pilot'], copy=copy)
    returned, errors, after = plain('python3', 'tests/stub.py', 'checks', options=['--pilot'], copy=copy)
    check('taken over' in errors, f'A repeat of a pilot run is not taken over: {errors[-300:]}')
    (copy / 'tests/pilot.txt').unlink()
    # Older than a week, the run is not taken over.
    returned, errors, before = plain('python3', 'tests/stub.py', 'checks', options=['--fresh'], copy=copy)
    lines = (git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines()
    old = json.loads(lines[-1]); old['ended_at'] -= 8 * 24 * 3600
    (git_dir / 'dewawi-test-runs.jsonl').write_text('\n'.join(lines[:-1] + [json.dumps(old)]) + '\n')
    returned, errors, after = plain('python3', 'tests/stub.py', 'checks', copy=copy)
    check(returned == 0 and after == before + 1 and 'taken over' not in errors, f'A run older than a week was taken over: {errors[-300:]}')

    # A chain (--steps) runs its steps one after another under one ticket; each step is a run of its own with its own run
    # log line, in the slot the chain holds. A mutant step counts only as a FAIL whose output has its marker; the chain
    # stops at the first step that does not turn out as expected and names the rest as not run.
    def chain_run(lines, options=(), copy_options=('--fresh',)):
        steps_file = work / 'steps.txt'
        steps_file.write_text('\n'.join(lines) + '\n')
        result = subprocess.run([sys.executable, '-B', str(RUNNER), '--shared', str(shared), *copy_options, '--timeout', '5', '--grace', '2', *options, '--steps', str(steps_file)],
                                capture_output=True, text=True, timeout=180)
        return result.returncode, result.stderr
    def logged_since(count):
        return [json.loads(line) for line in (git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines()[count:]]
    count = len((git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines())
    returned, errors = chain_run(['python3 -B tests/stub.py pass', '# a comment', '', 'python3 -B tests/stub.py checks', 'expect-fail "PASS: part" -- python3 -B tests/stub.py fail'], ['--pilot'])
    entries = logged_since(count)
    check(returned == 0 and 'run: chain PASS: 3 of 3 steps as expected' in errors and [entry['status'] for entry in entries] == ['PASS', 'PASS', 'FAIL']
          and len({entry.get('chain_parent') for entry in entries}) == 1 and None not in {entry.get('chain_parent') for entry in entries}
          and {entry.get('slot') for entry in entries} == {1} and all(entry['lock_wait_s'] < 1 for entry in entries) and errors.count('got the lock') == 1,
          f'A chain did not run its steps in one slot with a run log line each: {entries} {errors[-800:]}')
    check(json.loads((git_dir / 'dewawi-tests-queue.json').read_text()) == [], 'A chain left its ticket in the queue')
    count = len((git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines())
    returned, errors = chain_run(['python3 -B tests/stub.py pass', 'python3 -B tests/stub.py fail', 'python3 -B tests/stub.py pass'], ['--pilot'])
    check(returned == 1 and 'step 2/3 NOT as expected: FAIL' in errors and 'step 3/3 not run' in errors and 'chain FAIL: 1 of 3' in errors and len(logged_since(count)) == 2,
          f'A chain went on after a failing step or reported it as passed: {errors[-800:]}')
    for lines, reason in [(['expect-fail "no such check" -- python3 -B tests/stub.py fail'], 'marker not found'),
                          (['expect-fail "PASS: part" -- python3 -B tests/stub.py pass'], 'PASS, expected FAIL'),
                          (['expect-fail "slot" -- python3 -B tests/stub.py slot 30'], 'TIMEOUT, expected FAIL')]:
        returned, errors = chain_run(lines, ['--pilot'])
        check(returned == 1 and reason in errors and 'chain FAIL' in errors, f'{lines}: a mutant step that did not fail at its check counted: {errors[-800:]}')
    for lines, reason in [(['python3 -B tests/security/auth-http.py pass'], 'runs only under the ordinary lock'), (['python3 -B tests/mail/run.py'], 'not in a chain'),
                          (['expect-fail -- python3 -B tests/stub.py fail'], 'expect-fail needs a marker'), (['# nothing'], 'no steps')]:
        returned, errors = chain_run(lines, ['--pilot'])
        check(returned == 2 and reason in errors, f'{lines}: the chain was not refused before it queued: {returned} {errors[-500:]}')
    returned, _, errors = run('python3', 'tests/stub.py', 'pass', options=['--held', '1'])
    check(returned == 2 and 'does not hold that lock' in errors, f'A step outside a chain ran in a lock it does not hold: {errors[-500:]}')
    # Between steps the chain lets a run go first that would start before a new ticket of its priority (mail first).
    (git_dir / 'dewawi-tests-single-slot').touch()
    steps_file = work / 'steps.txt'
    steps_file.write_text('python3 -B tests/stub.py slot 3 chain-1\npython3 -B tests/stub.py slot 0 chain-2\n')
    chained = subprocess.Popen([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--fresh', '--pilot', '--steps', str(steps_file)], stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
    time.sleep(1.5)
    focus = queued('focus-between', True, 'focus')
    results = [(process.wait(timeout=120), *process.communicate()) for process in (chained, focus)]
    (git_dir / 'dewawi-tests-single-slot').unlink()
    began = {entry['command'][-1]: entry['began_at'] for entry in map(json.loads, (git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines()) if entry['command'][-1] in ('chain-1', 'chain-2', 'focus-between')}
    check(all(code == 0 for code, _, _ in results) and sorted(began, key=began.get) == ['chain-1', 'focus-between', 'chain-2'] and 'gives its lock to a waiting run' in results[0][2],
          f'A chain kept its slot while a focus run waited: {began} {results[0][2][-600:]}')
    # Each step is taken over or not by the ordinary rules; --fresh runs every step.
    chain_run(['python3 -B tests/stub.py checks'], ['--pilot', '--in', str(copy)], copy_options=())
    returned, errors = chain_run(['python3 -B tests/stub.py checks'], ['--pilot', '--in', str(copy)], copy_options=())
    check(returned == 0 and 'PASS (taken over)' in errors, f'A passing step was not taken over by its fingerprint: {errors[-500:]}')
    returned, errors = chain_run(['python3 -B tests/stub.py checks'], ['--pilot', '--in', str(copy)])
    check(returned == 0 and 'taken over' not in errors, f'A step of a --fresh chain was taken over: {errors[-500:]}')

    # The runner of a test copy cloned from the shared checkout waits for the locks of the shared checkout and logs there.
    clone = work / 'clone'
    subprocess.run(['git', 'clone', '-q', str(shared), str(clone)], check=True)
    logged = len((git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines())
    result = subprocess.run([sys.executable, '-B', str(clone / 'tests/run.py'), '--fresh', '--in', str(clone), '--timeout', '5', '--', 'python3', 'tests/stub.py', 'pass'], capture_output=True, text=True, timeout=120)
    check(result.returncode == 0 and len((git_dir / 'dewawi-test-runs.jsonl').read_text().splitlines()) == logged + 1 and not (clone / '.git' / 'dewawi-tests.lock').exists(),
          f'The runner of a clone used locks of its own: {result.stderr[-500:]}')

    # What the suite leaves behind in its own process session or a session of its own, and its new directory, is removed.
    returned, output, errors = run('python3', 'tests/stub.py', 'orphans')
    check(returned == 0 and 'PASS: 0 zombies' in output and 'leftover_processes 0' in errors, f'Ended adopted descendants are not collected during the run: {output} {errors[-500:]}')

    returned, output, errors = run('python3', 'tests/stub.py', 'leave')
    left = Path(output.split('PASS: left ', 1)[1].strip()) if 'PASS: left ' in output else None
    check(returned == 0 and left and not left.exists() and 'leftover_processes 1' in errors, f'Leftovers of the run remain: {output} {errors[-500:]}')
    check(not subprocess.run(['pgrep', '-f', str(left)], capture_output=True).stdout, 'A process of the run survived it')

    # The count of a PASS line is "N checks"/"N assertions" or the number right after the mark, never a digit of a name
    # or a width (VM-117). Last, as the summary and take-over checks above read the earlier runs of the log.
    for mode, count in [('named', 12), ('uncounted', None), ('trailing', 851)]:
        returned, _, errors = run('python3', 'tests/stub.py', mode)
        logged = json.loads((shared / '.git/dewawi-test-runs.jsonl').read_text().splitlines()[-1])
        check(returned == 0 and logged['status'] == 'PASS' and logged.get('checks') == count, f'{mode}: wrong check count in the run log: {logged.get("checks")}')
finally:
    shutil.rmtree(work, ignore_errors=True)

print(f'PASS: {checks} runner checks: status and exit codes, closing formats, check counts, variables and MariaDB version in the run log, start check, two slots, exclusive runs not overtaken, single slot switch, slot count file, queue by priority and arrival, aging of normal runs also beside runners without aging, lock holders without ticket logged, lost, broken, stale and interrupted tickets, locks of the shared checkout from a clone, run log and summary, serial suites refused in a slot, the timing suite after a slot run of the mail suite, chains in one slot with mutant steps and yielding, passing runs taken over by fingerprint, never past a later failure, for acceptance, with changed ignored files or with paths outside the copy, ended descendants collected during the run, cleanup')
