#!/usr/bin/env python3
"""Run every suite of tests/suites.json at one commit through tests/run.py: stage 3, or stage 4 with --release.

    python3 -B tests/run-all.py --commit <rev> --out <dir> [--workers 1] [--matrix <file>] [--release] [--ci] [--priority normal]
        [--manifest <draft.json>] [--first <keys>] [--only <keys>] [--reuse]

Each run is a fresh test copy of the commit (tests/run.py --commit); exclusive suites and the serial variants of tests/run.py
take the ordinary lock, all others a pilot slot. --matrix names a JSON object of MariaDB installations, {"10.6": {"DEWAWI_MARIADB_TEST_BASEDIR": ..., ...}},
under which the matrix suites run once more each. Suites marked repeats are left out, because the suites they repeat run
on their own, and so are paid checks; --release adds the stage 4 suites and calls. Every run is started with --fresh:
stage 3 is meant to show order- and date-dependent failures, so it takes over no earlier result; with --reuse, only for evidence of
stages 1 and 2, a passing run with the same fingerprint is taken over (tests/README.md), except for security and HTTP suites. The results go to <dir>/results.json, with one log per run; a run that
is already there is not repeated, so an interrupted run continues where it stopped. Exit code 0 only if every run passed
or skipped.
"""
import argparse
import hashlib
import importlib.util
import json
import os
import re
import secrets
import shutil
import signal
import subprocess
import sys
import threading
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

signal.signal(signal.SIGTERM, signal.default_int_handler)
ROOT = Path(__file__).resolve().parents[1]


# The lock of a run is decided as tests/run.py decides it, so a serial variant such as update-worker.py --database-only
# takes the ordinary lock even though its suite has slot calls too.
_spec = importlib.util.spec_from_file_location('dewawi_runner', ROOT / 'tests/run.py')
RUNNER = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(RUNNER)
TMP = re.compile(r'\{tmp:(dewawi-[A-Za-z0-9_-]+)\}')


def security(path, options):
    """A suite of tests/security or of the security block: a skip of it is a failure unless it is marked may_skip."""
    return path.startswith('tests/security/') or bool(options.get('security'))


def plan(manifest, matrix, release, ci):
    runs = []
    for path, options in sorted(manifest['suites'].items()):
        if options.get('repeats') or options.get('paid') or options.get('release') and not release:
            continue
        program = ['python3', '-B', path] if path.endswith('.py') else ['php', path]
        extra = [] if ci else options.get('local_args', [])
        for arguments in options.get('runs', [[]]) + (options.get('release_runs', []) if release else []):
            command = program + arguments + extra
            run = {'key': ' '.join(command), 'command': command, 'env': {}, 'exclusive': bool(options.get('exclusive') or RUNNER.serial_word(command)),
                   'may_fail_skip': security(path, options) and not options.get('may_skip'),
                   'always_fresh': security(path, options) or 'http' in path}
            runs.append(run)
            if options.get('matrix'):
                for version, environment in sorted(matrix.items()):
                    runs.append(dict(run, key=f'mariadb {version}: ' + ' '.join(command), env=environment))
    return runs


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--commit', required=True)
    parser.add_argument('--out', required=True, type=Path)
    parser.add_argument('--workers', type=int, default=1, choices=(1, 2))
    parser.add_argument('--matrix', type=Path)
    parser.add_argument('--release', action='store_true', help='also the stage 4 suites')
    parser.add_argument('--ci', action='store_true', help='without the arguments for a developer machine (local_args)')
    parser.add_argument('--priority', default='normal', choices=('acceptance', 'fix', 'focus', 'normal'))
    parser.add_argument('--timeout', default='3600')
    parser.add_argument('--manifest', type=Path, help='a suite list to use instead of tests/suites.json of the commit (a draft)')
    parser.add_argument('--first', type=Path, help='file with run keys, one per line, to start before all others; the order changes, the runs do not')
    parser.add_argument('--only', type=Path, help='file with run keys, one per line: run only these (a block of the plan, such as the security block)')
    parser.add_argument('--reuse', action='store_true', help='take over passing runs with the same fingerprint, except security and HTTP suites')
    args = parser.parse_args()

    commit = subprocess.check_output(['git', '-C', str(ROOT), 'rev-parse', '--verify', args.commit + '^{commit}'], text=True).strip()
    manifest = json.loads(args.manifest.read_text() if args.manifest else subprocess.check_output(['git', '-C', str(ROOT), 'show', f'{commit}:tests/suites.json'], text=True))
    matrix = json.loads(args.matrix.read_text()) if args.matrix else {}
    runs = plan(manifest, matrix, args.release, args.ci)
    if args.first:
        first = {}
        for line in args.first.read_text().splitlines():
            if line.strip(): first.setdefault(line.strip(), len(first))
        unknown = set(first) - {run['key'] for run in runs}
        if unknown:
            sys.exit(f'run-all: --first names runs outside the plan: {sorted(unknown)[:3]}')
        runs.sort(key=lambda run: first.get(run['key'], len(first)))  # stable: the file's order first, then the plan's
    if args.only:
        only = {line.strip() for line in args.only.read_text().splitlines() if line.strip()}
        unknown = only - {run['key'] for run in runs}
        if unknown:
            sys.exit(f'run-all: --only names runs outside the plan: {sorted(unknown)[:3]}')
        runs = [run for run in runs if run['key'] in only]
    args.out.mkdir(parents=True, exist_ok=True)
    results_file = args.out / 'results.json'
    results = json.loads(results_file.read_text()) if results_file.exists() else {'commit': commit, 'runs': {}}
    if results['commit'] != commit:
        sys.exit(f'run-all: {results_file} belongs to {results["commit"][:8]}, not {commit[:8]}; choose another --out')
    # Each start records what it planned, so a partial, draft or reused result is not mistaken for a full stage 3 run.
    results.setdefault('plans', []).append({'at': round(time.time()), 'planned': len(runs), 'only': str(args.only) if args.only else None,
        'first': str(args.first) if args.first else None, 'manifest': str(args.manifest) if args.manifest else None,
        'manifest_sha256': hashlib.sha256(json.dumps(manifest, sort_keys=True).encode()).hexdigest(), 'reuse': args.reuse, 'ci': args.ci,
        'release': args.release, 'matrix': sorted(matrix)})
    lock = threading.Lock()
    stopping = threading.Event()
    children = set()  # the runners started here; only these are stopped on an interrupt
    print(f'run-all: {len(runs)} runs at {commit[:8]}, {len(results["runs"])} already done', flush=True)

    def start(run):
        if run['key'] in results['runs']:
            return
        name = re.sub(r'[^A-Za-z0-9._-]+', '_', run['key'])[-100:] + '-' + hashlib.sha256(run['key'].encode()).hexdigest()[:8]
        # {work} in a call is a fresh directory of its own for this call, inside --out; {tmp:dewawi-x-} a new path
        # /tmp/dewawi-x-<random> for suites that accept only such a path; the suite creates it, and it is removed afterwards.
        work = args.out / (name + '.work')
        if any('{work}' in word for word in run['command']):
            shutil.rmtree(work, ignore_errors=True)
            work.mkdir()
        fresh = {}
        command = [TMP.sub(lambda match: str(fresh.setdefault(match.group(1), Path('/tmp') / (match.group(1) + secrets.token_hex(6)))), word.replace('{work}', str(work)))
                   for word in run['command']]
        environment = {key: value for key, value in os.environ.items() if key != 'TMPDIR'} | run['env']
        began = time.time()
        with lock:
            if stopping.is_set():
                return
            child = subprocess.Popen(['python3', '-B', str(ROOT / 'tests/run.py'), *([] if run['exclusive'] else ['--pilot']), '--priority', args.priority, *(['--fresh'] if not args.reuse or run['always_fresh'] else []),
                                      '--commit', commit, '--timeout', args.timeout, '--log', str(args.out / (name + '.log')), '--', *command],
                                     env=environment, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, text=True)
            children.add(child)
        errors = child.communicate()[1]
        for path in fresh.values():
            shutil.rmtree(path, ignore_errors=True)
        status = next((line for line in reversed(errors.splitlines()) if re.match(r'run: [A-Z-]+: ', line)), '')
        with lock:
            children.discard(child)
            if stopping.is_set():
                return
            results['runs'][run['key']] = {'exit': child.returncode, 'seconds': round(time.time() - began), 'status': status[:400],
                                           **({'skip_fails': True} if run['may_fail_skip'] else {})}
            temporary = results_file.with_suffix('.tmp')
            temporary.write_text(json.dumps(results, indent=1, sort_keys=True) + '\n')
            temporary.replace(results_file)
        print(f'{child.returncode:3} {round(time.time() - began):5} s  {run["key"]}', flush=True)

    pool = ThreadPoolExecutor(args.workers)
    try:
        list(pool.map(start, runs))
    except KeyboardInterrupt:
        with lock:
            stopping.set()
            for child in children:
                child.send_signal(signal.SIGINT)  # tests/run.py stops its suite and cleans up
        pool.shutdown(wait=True, cancel_futures=True)
        print('run-all: interrupted; start it again with the same --out to continue', file=sys.stderr)
        return 130
    pool.shutdown()
    # A skip is counted and named apart; a skip of a security suite fails unless the suite list allows it (may_skip).
    skipped = sorted(key for key, result in results['runs'].items() if result['exit'] == 77)
    failed = sorted(key for key, result in results['runs'].items() if result['exit'] not in (0, 77) or result['exit'] == 77 and result.get('skip_fails'))
    passed = sum(1 for result in results['runs'].values() if result['exit'] == 0)
    results['summary'] = {'passed': passed, 'skipped': skipped, 'failed': failed}
    temporary = results_file.with_suffix('.tmp')
    temporary.write_text(json.dumps(results, indent=1, sort_keys=True) + '\n')
    temporary.replace(results_file)
    print(f'run-all: {passed} of {len(results["runs"])} runs passed, {len(skipped)} skipped' + (' (' + ', '.join(skipped) + ')' if skipped else '')
          + (', failed ' + ', '.join(failed) if failed else ''), flush=True)
    return 1 if failed else 0


if __name__ == '__main__':
    sys.exit(main())
