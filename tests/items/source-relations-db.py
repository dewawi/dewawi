"""Spare parts and accessories of devices from documents read on the source path, on a disposable MariaDB and a
disposable installation folder (source-relations-db.php), under a reviewed format rule. Synthetic PDFs only; no network."""
from pathlib import Path
import shutil
import signal
import subprocess
import tempfile
import time

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
work = Path(tempfile.mkdtemp(prefix='dewawi-source-relations-db-'))
server = None

try:
    (work / 'files').mkdir()
    (work / 'dbtmp').mkdir()
    init = subprocess.run(
        ['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'],
        stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT,
        text=True,
    )
    if init.returncode:
        raise RuntimeError(init.stdout)

    socket = str(work / 'mysql.sock')
    server = subprocess.Popen(
        ['mariadbd', '--no-defaults', '--datadir=' + str(work / 'data'), '--socket=' + socket, '--skip-networking', '--tmpdir=' + str(work / 'dbtmp'), '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=64M', '--innodb-log-file-size=16M'],
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    client = ['mariadb', '--no-defaults', '--socket=' + socket, '-uroot']
    for _ in range(100):
        if server.poll() is not None:
            raise RuntimeError((work / 'server.log').read_text())
        if subprocess.run(client + ['-e', 'SELECT 1'], capture_output=True).returncode == 0:
            break
        time.sleep(0.1)
    else:
        raise RuntimeError('Isolated MariaDB did not start')
    subprocess.run(client + ['-e', 'CREATE DATABASE source_relations_test'], check=True)
    subprocess.run(client + ['source_relations_test'], stdin=(root / 'install/config/structure.sql').open('rb'), check=True)

    # The documents of the third maker with what they name (source-third-maker-fixtures.php, DAT).
    fixtures = subprocess.run(['php', str(Path(__file__).with_name('source-third-maker-fixtures.php')), '--out=' + str(work / 'synth-f')], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    if fixtures.returncode:
        raise RuntimeError(fixtures.stdout)
    result = subprocess.run(['php', str(Path(__file__).with_suffix('.php')), str(work)], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    print(result.stdout, end='')
    raise SystemExit(result.returncode)
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=20)
    shutil.rmtree(work)
