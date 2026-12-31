from pathlib import Path
import shutil
import signal
import subprocess
import sys
import tempfile
import time

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

suite = sys.argv[1] if len(sys.argv) > 1 else 'attribute-import-db.php'
if suite not in ('attribute-import-db.php', 'product-import-db.php', 'product-excel-db.php', 'product-roundtrip-db.php', 'product-export-db.php', 'product-archive-db.php', 'product-volume-db.php', 'product-volume-large-db.php'):
    raise SystemExit('Unknown isolated import suite')

work = Path(tempfile.mkdtemp(prefix='dewawi-attribute-import-db-'))
server = None

try:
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
        ['mariadbd', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--socket=' + socket, '--skip-networking', '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'],
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )

    for _ in range(100):
        if server.poll() is not None:
            raise RuntimeError((work / 'server.log').read_text())
        if Path(socket).exists() and subprocess.run(['mariadb-admin', '--no-defaults', '--socket=' + socket, '--user=root', 'ping'], capture_output=True).returncode == 0:
            break
        time.sleep(0.1)
    else:
        raise RuntimeError('Isolated MariaDB not ready: ' + (work / 'server.log').read_text())

    result = subprocess.run(
        ['php', str(Path(__file__).with_name(suite)), socket],
        stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT,
        text=True,
    )
    print(result.stdout, end='')
    if result.returncode == 0 and suite in ('product-import-db.php', 'product-excel-db.php'):
        result = subprocess.run([sys.executable, '-B', str(Path(__file__).with_name('public-visibility-http.py')), socket])
    if result.returncode == 0 and suite in ('product-import-db.php', 'product-excel-db.php'):
        result = subprocess.run([sys.executable, str(Path(__file__).with_name('product-import-http.py')), socket])
    if result.returncode == 0 and suite == 'product-excel-db.php':
        result = subprocess.run([sys.executable, str(Path(__file__).with_name('product-excel-http.py')), socket])
    raise SystemExit(result.returncode)
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=20)
    shutil.rmtree(work)
