#!/usr/bin/env python3
"""Check tests/run-all.py on stub suites in a scratch repository with locks of its own; the shared test lock is not used.

    python3 -B tests/infrastructure/run-all.py
"""
import importlib.util
import json
import re
import os
import shutil
import signal
import subprocess
import sys
import tempfile
import time
from pathlib import Path

signal.signal(signal.SIGTERM, signal.default_int_handler)

TESTS = Path(__file__).resolve().parents[1]
STUB = '''import os, sys
mode = sys.argv[1]
print('args', sys.argv[1:], 'env', os.environ.get('DEWAWI_RUN_ALL_CHECK'))
[os.makedirs(arg) for arg in sys.argv[1:] if arg.startswith('/tmp/dewawi-run-all-check-tmp-')]
if mode == 'fail': sys.exit(3)
if mode == 'hang': import time; time.sleep(600)
print('SKIP: not here' if mode == 'skip' else 'PASS: stub')
'''
SUITES = {
    'about': 'stub suites',
    'suites': {
        'tests/a.py': {},
        'tests/b.py': {'runs': [['pass', 'x'], ['pass', 'y']], 'local_args': ['--local']},
        'tests/c.py': {'matrix': True, 'exclusive': True},
        'tests/d.py': {'repeats': True},
        'tests/e.py': {'release': True, 'release_runs': [['pass', 'r']]},
        'tests/g.py': {'paid': True},
        'tests/w.py': {'runs': [['pass', '{work}/out'], ['pass', '{tmp:dewawi-run-all-check-tmp-}']]},
        'tests/f.py': {},
    },
    'parts': {}, 'other': {},
}
ARGUMENTS = {'tests/a.py': 'pass', 'tests/b.py': '', 'tests/c.py': 'pass', 'tests/d.py': 'pass', 'tests/e.py': 'pass', 'tests/f.py': 'skip', 'tests/g.py': 'pass', 'tests/w.py': ''}
failures = []


def check(condition, message):
    if not condition:
        failures.append(message)


# A serial variant takes the ordinary lock, its other calls a slot, as tests/run.py decides it.
spec = importlib.util.spec_from_file_location('dewawi_run_all', TESTS / 'run-all.py')
run_all_module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(run_all_module)
planned = {run['key']: run['exclusive'] for run in run_all_module.plan({'suites': {'tests/admin/update-worker.py': {'runs': [['--database-only'], ['--patch-only']]}}}, {}, False, False)}
check(planned == {'python3 -B tests/admin/update-worker.py --database-only': True, 'python3 -B tests/admin/update-worker.py --patch-only': False},
      f'A serial variant is planned in a slot or its other calls take the lock: {planned}')

work = Path(tempfile.mkdtemp(prefix='dewawi-run-all-check-'))
try:
    repo = work / 'repo'
    (repo / 'tests').mkdir(parents=True)
    shutil.copy(TESTS / 'run.py', repo / 'tests/run.py')
    shutil.copy(TESTS / 'run-all.py', repo / 'tests/run-all.py')
    for path, mode in ARGUMENTS.items():
        # A suite without own arguments in the list gets its mode as the first word of its file name's run.
        (repo / path).write_text(STUB.replace("sys.argv[1]", repr(mode)) if mode else STUB)
    (repo / 'tests/suites.json').write_text(json.dumps(SUITES))
    git = ['git', '-C', str(repo), '-c', 'user.name=run-all check', '-c', 'user.email=run-all@check.invalid']
    subprocess.run(['git', 'init', '-q', str(repo)], check=True)
    subprocess.run(git + ['add', '-A'], check=True)
    subprocess.run(git + ['commit', '-q', '-m', 'stub suites'], check=True)
    matrix = work / 'matrix.json'
    matrix.write_text(json.dumps({'10.6': {'DEWAWI_RUN_ALL_CHECK': 'm106'}, '11.4': {'DEWAWI_RUN_ALL_CHECK': 'm114'}}))

    def run_all(out, *options):
        result = subprocess.run([sys.executable, '-B', str(repo / 'tests/run-all.py'), '--commit', 'HEAD', '--out', str(out), '--timeout', '30', *options],
                                capture_output=True, text=True, timeout=600)
        return result.returncode, result.stdout + result.stderr

    out = work / 'out'
    returned, output = run_all(out, '--matrix', str(matrix))
    results = json.loads((out / 'results.json').read_text())
    keys = sorted(results['runs'])
    expected = sorted(['python3 -B tests/a.py', 'python3 -B tests/b.py pass x --local', 'python3 -B tests/b.py pass y --local', 'python3 -B tests/c.py',
                       'mariadb 10.6: python3 -B tests/c.py', 'mariadb 11.4: python3 -B tests/c.py', 'python3 -B tests/f.py', 'python3 -B tests/w.py pass {work}/out',
                       'python3 -B tests/w.py pass {tmp:dewawi-run-all-check-tmp-}'])
    check(returned == 0 and keys == expected, f'Wrong runs: {returned} {keys} {output[-800:]}')
    check(results['runs'].get('python3 -B tests/f.py', {}).get('exit') == 77, f'A skip is not kept as 77: {results["runs"].get("python3 -B tests/f.py")}')
    check(results.get('summary', {}).get('skipped') == ['python3 -B tests/f.py'] and '1 skipped (python3 -B tests/f.py)' in output,
          f'A skip is not counted and named apart: {results.get("summary")} {output[-300:]}')
    # {work} becomes a fresh directory of this call inside --out.
    worklog = next((path.read_text() for path in out.glob('*w.py_pass*work*out*.log')), '')
    check(str(out) in worklog and '{work}' not in worklog and any(path.is_dir() for path in out.glob('*.work')), f'{{work}} is not a directory of the call: {worklog[-300:]}')
    # {tmp:prefix} becomes a new path /tmp/<prefix><random>, which is gone after the run.
    tmplog = next((path.read_text() for path in out.glob('*tmp_dewawi-run-all-check-tmp*.log')), '')
    named = re.findall(r'/tmp/dewawi-run-all-check-tmp-[0-9a-f]{12}', tmplog)
    check(named and not Path(named[0]).exists() and '{tmp:' not in tmplog, f'{{tmp:...}} is not a new path of the call: {tmplog[-300:]}')
    check(all(result['status'].startswith('run: ') for result in results['runs'].values()), f'Runner status lines missing: {results["runs"]}')
    logs = {path.name: path.read_text() for path in out.glob('*.log')}
    check(any('m114' in text for text in logs.values()) and any('m106' in text for text in logs.values()), f'Matrix variables not passed: {sorted(logs)}')
    logged = [json.loads(line) for line in (repo / '.git/dewawi-test-runs.jsonl').read_text().splitlines()]
    check(sum(1 for entry in logged if entry.get('slot')) == 6 and sum(1 for entry in logged if not entry.get('slot')) == 3,
          f'Exclusive suites did not take the ordinary lock: {[(entry["command"], entry.get("slot")) for entry in logged]}')

    returned, output = run_all(out, '--matrix', str(matrix))
    check(returned == 0 and len((repo / '.git/dewawi-test-runs.jsonl').read_text().splitlines()) == len(logged) and '9 already done' in output,
          f'A finished run was repeated: {output[-500:]}')

    returned, output = run_all(work / 'ci', '--ci', '--release')
    keys = sorted(json.loads((work / 'ci/results.json').read_text())['runs'])
    check(returned == 0 and 'python3 -B tests/b.py pass x' in keys and 'python3 -B tests/e.py' in keys and 'python3 -B tests/e.py pass r' in keys
          and 'python3 -B tests/d.py' not in keys and not any('tests/g.py' in key for key in keys),
          f'--ci, --release, release calls or paid checks not applied: {keys} {output[-500:]}')
    # Every run is fresh: a passing run of the same state is not taken over.
    reused = repo / '.git/dewawi-test-reused.jsonl'
    check(not reused.exists() or not reused.read_text().strip(), f'A stage 3 run was taken over: {reused.read_text()[-500:] if reused.exists() else ""}')

    # --first changes only the order, --only runs a block of the plan, a key outside the plan is refused.
    (work / 'first.txt').write_text('python3 -B tests/c.py\n')
    returned, output = run_all(work / 'first', '--first', str(work / 'first.txt'))
    order = [line.split(' s  ', 1)[1] for line in output.splitlines() if ' s  ' in line]
    check(returned == 0 and order[:1] == ['python3 -B tests/c.py'] and len(order) == 7, f'--first did not start its runs first or changed the runs: {order} {output[-500:]}')
    (work / 'only.txt').write_text('python3 -B tests/a.py\npython3 -B tests/b.py pass y --local\n')
    returned, output = run_all(work / 'only', '--only', str(work / 'only.txt'))
    keys = sorted(json.loads((work / 'only/results.json').read_text())['runs'])
    check(returned == 0 and keys == ['python3 -B tests/a.py', 'python3 -B tests/b.py pass y --local'], f'--only did not run exactly its block: {keys} {output[-500:]}')
    plans = json.loads((work / 'only/results.json').read_text()).get('plans', [])
    full = (json.loads((out / 'results.json').read_text()).get('plans') or [{}])[0]
    check(len(plans) == 1 and plans[0].get('planned') == 2 and plans[0].get('only') == str(work / 'only.txt') and plans[0].get('reuse') is False
          and full.get('planned') == 9 and 'only' in full and full['only'] is None and full.get('matrix') == ['10.6', '11.4'], f'results.json does not record what was planned: {plans} {full}')
    (work / 'unknown.txt').write_text('python3 -B tests/z.py\n')
    returned, output = run_all(work / 'unknown', '--only', str(work / 'unknown.txt'))
    check(returned != 0 and 'outside the plan' in output and not (work / 'unknown/results.json').exists(), f'A run outside the plan was accepted: {returned} {output[-300:]}')
    # --manifest takes a draft list instead of the commit's.
    (work / 'draft.json').write_text(json.dumps({'about': 'draft', 'suites': {'tests/a.py': {}}, 'parts': {}, 'other': {}}))
    returned, output = run_all(work / 'draft', '--manifest', str(work / 'draft.json'))
    keys = sorted(json.loads((work / 'draft/results.json').read_text())['runs'])
    check(returned == 0 and keys == ['python3 -B tests/a.py'], f'--manifest did not replace the suite list: {keys} {output[-500:]}')
    # --reuse takes over a passing run of the same state instead of running it again.
    before = len((repo / '.git/dewawi-test-runs.jsonl').read_text().splitlines())
    returned, output = run_all(work / 'reuse', '--reuse', '--only', str(work / 'only.txt'))
    taken = [json.loads(line) for line in reused.read_text().splitlines()] if reused.exists() else []
    statuses = [result['status'] for result in json.loads((work / 'reuse/results.json').read_text())['runs'].values()]
    check(returned == 0 and len(taken) == 2 and len((repo / '.git/dewawi-test-runs.jsonl').read_text().splitlines()) == before
          and all(re.search(r'reused_run \d+', status) for status in statuses), f'--reuse ran a passing run again or its result does not name the reused run: {taken} {statuses} {output[-500:]}')

    (repo / 'tests/a.py').write_text(STUB.replace("sys.argv[1]", "'fail'"))
    subprocess.run(git + ['commit', '-q', '-am', 'failing suite'], check=True)
    returned, output = run_all(work / 'fail')
    check(returned == 1 and 'failed python3 -B tests/a.py' in output, f'A failing suite is not reported: {returned} {output[-500:]}')
    # A skip of a security suite fails, unless the suite list allows it.
    manifest = json.loads((repo / 'tests/suites.json').read_text())
    manifest['suites'].update({'tests/security/s.py': {}, 'tests/security/m.py': {'may_skip': True}})
    (repo / 'tests/suites.json').write_text(json.dumps(manifest))
    (repo / 'tests/security').mkdir()
    for name in ('s', 'm'):
        (repo / f'tests/security/{name}.py').write_text(STUB.replace("sys.argv[1]", "'skip'"))
    subprocess.run(git + ['add', '-A'], check=True)
    subprocess.run(git + ['commit', '-q', '-m', 'skipping security suites'], check=True)
    returned, output = run_all(work / 'skip')
    summary = json.loads((work / 'skip/results.json').read_text())['summary']
    check(returned == 1 and 'python3 -B tests/security/s.py' in summary['failed'] and 'python3 -B tests/security/m.py' not in summary['failed']
          and 'python3 -B tests/security/m.py' in summary['skipped'], f'A skip of a security suite passed or may_skip failed: {summary}')
    returned, output = run_all(out)
    check(returned != 0 and 'belongs to' in output, f'Results of another commit are reused: {output[-500:]}')

    # Stopped with SIGTERM, it stops its own runners (they clean up their suites) and records no result for the stopped run.
    (repo / 'tests/a.py').write_text(STUB.replace("sys.argv[1]", "'hang'"))
    subprocess.run(git + ['commit', '-q', '-am', 'hanging suite'], check=True)
    started = subprocess.Popen([sys.executable, '-B', str(repo / 'tests/run-all.py'), '--commit', 'HEAD', '--out', str(work / 'stop'), '--timeout', '300'],
                               stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, start_new_session=True)
    for _ in range(100):
        if any('tests/a.py' in line for line in (repo / '.git/dewawi-tests-queue.json').read_text().splitlines()) if (repo / '.git/dewawi-tests-queue.json').exists() else False:
            break
        time.sleep(0.1)
    time.sleep(1)
    started.send_signal(signal.SIGTERM)
    try:
        output = started.communicate(timeout=60)[0]
    except subprocess.TimeoutExpired:
        os.killpg(started.pid, signal.SIGINT)  # its own session: run-all and the runners it started, which clean up their suites
        output = started.communicate(timeout=60)[0] + ' (did not stop on SIGTERM)'
    stopped = json.loads((repo / '.git/dewawi-test-runs.jsonl').read_text().splitlines()[-1])
    results = json.loads((work / 'stop/results.json').read_text()) if (work / 'stop/results.json').exists() else {'runs': {}}
    check(started.returncode == 130 and stopped.get('stopped') == 'interrupted' and stopped.get('leftover_processes') == 0 and 'python3 -B tests/a.py' not in results['runs'],
          f'An interrupted run-all did not stop its runner cleanly: {started.returncode} {stopped} {output[-500:]}')
finally:
    shutil.rmtree(work)

if failures:
    print('\n'.join(failures))
    print(f'FAIL: {len(failures)} run-all checks')
    sys.exit(1)
print('PASS: 22 run-all checks: suites, runs, local and CI arguments, matrix variables, exclusive and pilot locks, serial variants, repeats, paid checks, release suites and calls, fresh runs only, '
      '--first, --only and --manifest, the plan recorded, a run outside the plan refused, --reuse, '
      'skips counted apart and failing for security suites unless allowed, a fresh work directory and a new /tmp path per call, '
      'skip kept, continuation without repeats, failures reported, results bound to their commit, clean stop')
