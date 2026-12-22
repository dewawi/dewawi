#!/usr/bin/env python3
"""Check tests/run.py on stub suites in a scratch repository with locks of its own; the shared test lock is not used.

    python3 -B tests/infrastructure/runner.py
"""
import os
import shutil
import signal
import subprocess
import sys
import tempfile
from pathlib import Path

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

RUNNER = Path(__file__).resolve().parents[1] / 'run.py'
STUB = '''import os, subprocess, sys, tempfile, time
mode = sys.argv[1]
if mode == 'pass': print('PASS: fine')
elif mode == 'skip': print('PASS: part'); print('SKIP: other part')
elif mode == 'fail': print('PASS: part'); sys.exit(3)
elif mode == 'slot': print('slot', os.environ.get('DEWAWI_TEST_SLOT')); print('PASS: slot')
elif mode == 'leave':
    directory = tempfile.mkdtemp(prefix='dewawi-runner-check-')
    subprocess.Popen([sys.executable, '-c', 'import time; time.sleep(600)', directory], start_new_session=True)
    print('PASS: left', directory)
elif mode == 'hang': time.sleep(600)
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
    for name in ['tests/stub.py', 'tests/security/auth-http.py', 'tests/items/technical-data.py']:
        (shared / name).parent.mkdir(parents=True, exist_ok=True)
        (shared / name).write_text(STUB)
    git = ['git', '-C', str(shared), '-c', 'user.name=runner check', '-c', 'user.email=runner@check.invalid']
    subprocess.run(['git', 'init', '-q', str(shared)], check=True)
    subprocess.run(git + ['add', '-A'], check=True)
    subprocess.run(git + ['commit', '-q', '-m', 'stub suites'], check=True)

    def run(*arguments, options=()):
        result = subprocess.run([sys.executable, '-B', str(RUNNER), '--shared', str(shared), '--timeout', '5', '--grace', '2', *options, '--', *arguments],
                                capture_output=True, text=True, timeout=120)
        return result.returncode, result.stdout, result.stderr

    for mode, code, status in [('pass', 0, 'PASS'), ('skip', 77, 'SKIP'), ('silent', 78, 'NO-PASS'), ('fail', 3, 'FAIL'), ('hang', 124, 'TIMEOUT')]:
        returned, _, errors = run('python3', 'tests/stub.py', mode)
        check(returned == code and f'run: {status}:' in errors, f'{mode}: expected {status} ({code}), got {returned}: {errors[-500:]}')

    returned, _, errors = run('tests/stub.py', 'pass')
    check(returned == 126 and 'cannot start tests/stub.py' in errors and 'run: FAIL: exit 126' in errors, f'A script without interpreter is not refused before the lock: {errors[-500:]}')

    returned, output, errors = run('python3', 'tests/stub.py', 'slot', options=['--pilot'])
    check(returned == 0 and 'slot 1' in output, f'A pilot run does not get slot 1: {output} {errors[-500:]}')

    # The serial suites are refused in a slot before anything is cloned or locked, also when named by an absolute path.
    for suite in ['tests/security/auth-http.py', './tests/items/technical-data.py', str(shared / 'tests/security/auth-http.py')]:
        returned, output, errors = run('python3', '-B', suite, 'pass', options=['--pilot'])
        check(returned == 2 and 'start it without --pilot' in errors and len(errors.splitlines()) == 1 and not output, f'--pilot accepted the serial suite {suite}: {returned} {errors[-500:]}')
        returned, _, errors = run('python3', '-B', suite, 'pass')
        check(returned == 0 and 'run: PASS:' in errors, f'The serial suite {suite} does not run under the ordinary lock: {errors[-500:]}')

    # What the suite leaves behind in its own process session or a session of its own, and its new directory, is removed.
    returned, output, errors = run('python3', 'tests/stub.py', 'leave')
    left = Path(output.split('PASS: left ', 1)[1].strip()) if 'PASS: left ' in output else None
    check(returned == 0 and left and not left.exists() and 'leftover_processes 1' in errors, f'Leftovers of the run remain: {output} {errors[-500:]}')
    check(not subprocess.run(['pgrep', '-f', str(left)], capture_output=True).stdout, 'A process of the run survived it')
finally:
    shutil.rmtree(work, ignore_errors=True)

print(f'PASS: {checks} runner checks: status and exit codes, start check, pilot slot, serial suites refused in a slot, cleanup')
