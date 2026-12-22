"""CSV/SQL database export (admin/export) in steps: isolated MariaDB, synthetic data, temporary files only.

python3 -B tests/admin/export-database.py                 functional test (formats, steps, interruptions, failures)
python3 -B tests/admin/export-database.py --large=110000  load test: about 50 KB per message (110000 = about 5 GB), every
                                                          step in its own PHP process with memory_limit=128M and
                                                          max_execution_time=30, as one request of mod_php
"""
import csv
import io
import json
from pathlib import Path
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import time
import zipfile

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

ROOT = Path(__file__).resolve().parents[2]


def start_database(work, pool='32M'):
    init = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'],
                          stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    if init.returncode:
        raise SystemExit(init.stdout)
    socket = work / 'mysql.sock'
    server = subprocess.Popen(['mariadbd', '--no-defaults', '--user=root', '--datadir=' + str(work / 'data'), '--socket=' + str(socket), '--skip-networking', '--tmpdir=' + str(work),
                               '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=' + pool, '--innodb-log-file-size=64M',
                               '--max-allowed-packet=64M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(100):
        if server.poll() is not None:
            raise SystemExit((work / 'server.log').read_text())
        if socket.exists() and subprocess.run(['mariadb-admin', '--no-defaults', '--socket=' + str(socket), '--user=root', 'ping'], capture_output=True).returncode == 0:
            return server
        time.sleep(0.1)
    raise SystemExit('Isolated MariaDB did not start')


def verify_archives(directory):
    archives = sorted(directory.glob('export-*.zip'))
    for archive in archives:
        with zipfile.ZipFile(archive) as package:
            bad = package.testzip()
            if bad is not None:
                raise SystemExit(f'{archive.name}: CRC error in {bad}')
        tested = subprocess.run(['unzip', '-tq', str(archive)], capture_output=True, text=True)
        if tested.returncode:
            raise SystemExit(f'{archive.name}: {tested.stdout}{tested.stderr}')
    return len(archives)


LIMITS = ['-d', 'memory_limit=128M', '-d', 'max_execution_time=30']


def load(work, rows):
    script = str(ROOT / 'tests/admin/export-database-load.php')
    started = time.time()
    seeded = json.loads(subprocess.run(['php', script, str(work), 'seed', str(rows)], check=True, capture_output=True, text=True).stdout)
    print(f"Seeded {seeded['rows']} exported messages, {seeded['bytes'] / 2**20:.0f} MiB message text, in {time.time() - started:.0f} s")
    started = time.time()
    legacy = subprocess.run(['php', *LIMITS, script, str(work), 'legacy', 'csv'], capture_output=True, text=True)
    reason = (re.search(r'(Allowed memory size[^\n]*|Maximum execution time[^\n]*)', legacy.stdout + legacy.stderr) or [None])[0]
    print(f'Previous export (ff2fd139) with the same limits: exit {legacy.returncode} after {time.time() - started:.1f} s: {reason or (legacy.stdout + legacy.stderr)[-300:]}')
    if legacy.returncode == 0:
        raise SystemExit('The previous export unexpectedly succeeded; the load is not representative')
    directory = work / 'app/files/export/1/0/100'
    for kind, table in [('csv', None), ('sql', None), ('csv', 'emailmessage')]:
        steps, peak, longest, started = 0, 0, 0, time.time()
        while True:
            step = subprocess.run(['php', *LIMITS, script, str(work), 'step', kind, *([table] if table else [])], capture_output=True, text=True)
            if step.returncode:
                raise SystemExit(f'{kind} step {steps + 1} failed: {step.stdout}{step.stderr}')
            state = json.loads(step.stdout)
            steps += 1
            peak, longest = max(peak, state['peak']), max(longest, state['seconds'])
            if state['status'] != 'running':
                break
        duration = time.time() - started
        if state['status'] != 'done':
            raise SystemExit(f'{kind} export ended with {state}')
        archive = directory / state['file']
        started = time.time()
        if table and not re.fullmatch(rf'export-\d{{8}}-\d{{6}}(-\d+)?-{table}-{kind}\.zip', archive.name):
            raise SystemExit(f'{kind} export of {table} has the wrong name {archive.name}')
        with zipfile.ZipFile(archive) as package:
            if table and package.namelist() != [f'export_{table}.{kind}']:
                raise SystemExit(f'{kind} export of {table} contains {package.namelist()}')
            entry = package.getinfo(f'export_emailmessage.{kind}')
            if package.testzip() is not None:
                raise SystemExit(f'{kind}: CRC error')
            with package.open(entry) as stream:
                text = io.TextIOWrapper(stream, encoding='utf-8-sig' if kind == 'csv' else 'utf-8', newline='')
                if kind == 'csv':
                    csv.field_size_limit(2**31 - 1)
                    reader = csv.reader(text, delimiter=';')
                    header = next(reader)
                    ids = [int(row[header.index('id')]) for row in reader if row[header.index('module')] != 'mail' or sys.exit('private mail exported')]
                else:
                    ids = [int(line.split('VALUES (', 1)[1].split(',', 1)[0].strip("'")) for line in text]
        if ids != sorted(set(ids)) or len(ids) != seeded['rows']:
            raise SystemExit(f'{kind}: {len(ids)} rows, expected {seeded["rows"]} in ascending id order without duplicates')
        print(f'PASS {kind}{" of table " + table if table else ""}: {seeded["rows"]} messages, entry {entry.file_size / 2**20:.0f} MiB ({"ZIP64" if entry.file_size >= 2**32 else "ZIP"}), '
              f'archive {archive.stat().st_size / 2**20:.0f} MiB; {steps} steps in {duration:.0f} s, longest step {longest:.1f} s, '
              f'peak memory {peak / 2**20:.1f} MiB of 128 MiB; archive read and checked in {time.time() - started:.0f} s')
    background(work, script, seeded)


def check_archive(archive, rows):
    with zipfile.ZipFile(archive) as package:
        if package.testzip() is not None:
            raise SystemExit(f'{archive.name}: CRC error')
        with package.open('export_emailmessage.csv') as stream:
            reader = csv.reader(io.TextIOWrapper(stream, encoding='utf-8-sig', newline=''), delimiter=';')
            header = next(reader)
            ids = [int(row[header.index('id')]) for row in reader]
    if ids != sorted(set(ids)) or len(ids) != rows:
        raise SystemExit(f'{archive.name}: {len(ids)} rows, expected {rows} in ascending id order without duplicates')


def background(work, script, seeded):
    """The CSV export of all tables by the background processing (application/cli/database-export.php, as cron would run it
    every minute with memory_limit=128M), in a mirror of the installation; one run is killed in the middle of a step."""
    mirror = work / 'mirror'
    (mirror / 'application/cli').mkdir(parents=True)
    (mirror / 'configs').mkdir()
    for name in ['library', 'install']:
        (mirror / name).symlink_to(ROOT / name, target_is_directory=True)
    shutil.copy(ROOT / 'application/cli/database-export.php', mirror / 'application/cli/database-export.php')
    (mirror / 'configs/database.ini').write_text(f'[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\nresources.db.params.unix_socket = "{work}/mysql.sock"\n'
                                                 'resources.db.params.username = root\nresources.db.params.password = ""\nresources.db.params.dbname = dewawi_export_load\nresources.db.params.charset = utf8mb4\n')
    subprocess.run(['php', script, str(work), 'queue', 'csv'], check=True, capture_output=True, text=True)
    worker = ['/usr/bin/time', '-f', '%M %e', 'php', '-d', 'memory_limit=128M', str(mirror / 'application/cli/database-export.php'), '--mode=run', '--seconds=50']
    runs, peak, longest, started = [], 0, 0, time.time()
    # A run killed in the middle of a step (as by an operating system restart): the next run repeats that step.
    killed = subprocess.Popen(worker[3:], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    time.sleep(15)
    killed.kill()
    killed.wait()
    while True:
        run = subprocess.run(worker, capture_output=True, text=True)
        memory, seconds = run.stderr.strip().splitlines()[-1].split()
        if run.returncode or run.stderr.strip().count('\n'):
            raise SystemExit(f'Background run failed: {run.stdout}{run.stderr}')
        result = json.loads(run.stdout)
        runs.append(result)
        peak, longest = max(peak, int(memory)), max(longest, float(seconds))
        if result['errors'] or result['failed'] or result['steps'] == 0 or len(runs) > 40:
            break
    duration = time.time() - started
    archives = sorted((mirror / 'files/export/1/0/100').glob('export-*-csv.zip'))
    if sum(r['done'] for r in runs) != 1 or len(archives) != 1 or list((mirror / 'files/export/1/0/100').glob('.export-*')):
        raise SystemExit(f'Background processing did not finish the export once: {runs} {archives}')
    check_started = time.time()
    check_archive(archives[0], seeded['rows'])
    print(f'PASS csv by the background processing: {seeded["rows"]} messages, archive {archives[0].stat().st_size / 2**20:.0f} MiB; one run killed after 15 s, then '
          f'{len(runs)} runs of at most 50 s with {sum(r["steps"] for r in runs)} steps, {duration:.0f} s in all, longest run {longest:.0f} s, '
          f'peak resident memory {peak / 1024:.1f} MiB (PHP memory_limit 128M); archive read and checked in {time.time() - check_started:.0f} s')


def main():
    large = next((int(arg.split('=', 1)[1]) for arg in sys.argv[1:] if arg.startswith('--large=')), None)
    work = Path(tempfile.mkdtemp(prefix='dewawi-export-db-'))
    server = None
    try:
        if large:
            server = start_database(work, '512M')
            load(work, large)
            return 0
        server = start_database(work)
        result = subprocess.run(['php', '-d', 'memory_limit=128M', str(ROOT / 'tests/admin/export-database.php'), str(work)], text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
        print(result.stdout.strip())
        if result.returncode:
            raise SystemExit(result.returncode)
        count = verify_archives(work / 'app/files/export/7/0/7')
        print(f'PASS: {count} published archives read completely by Python zipfile and unzip')
    finally:
        if server is not None:
            server.terminate()
            server.wait(timeout=30)
        shutil.rmtree(work)


if __name__ == '__main__':
    sys.exit(main())
