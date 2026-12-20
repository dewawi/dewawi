"""Website preview tokens (DEEC_Site_Preview) and the preview resolution of inactive websites with a disposable MariaDB.

Run with: python3 -B tests/security/site-preview-db.py. The PHP part uses a key file, configs/site.ini and the database
below the disposable directory only; no web server and no network connection."""
from pathlib import Path
import shutil
import signal
import subprocess
import tempfile
import time

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
work = Path(tempfile.mkdtemp(prefix='dewawi-site-preview-db-'))
server = None
try:
    (work / 'app/configs').mkdir(parents=True)
    init = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'],
                          stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    if init.returncode:
        print(init.stdout)
        raise SystemExit(init.returncode)
    socket = str(work / 'mysql.sock')
    server = subprocess.Popen(['mariadbd', '--no-defaults', '--user=root', '--datadir=' + str(work / 'data'), '--socket=' + socket, '--skip-networking',
                               '--tmpdir=' + str(work),
                               '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'],
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(100):
        if server.poll() is not None:
            print((work / 'server.log').read_text())
            raise SystemExit('Isolated MariaDB failed to start')
        if Path(socket).exists() and subprocess.run(['mariadb-admin', '--no-defaults', '--socket=' + socket, '--user=root', 'ping'], capture_output=True).returncode == 0:
            break
        time.sleep(0.1)
    result = subprocess.run(['php', str(Path(__file__).with_suffix('.php')), str(work)], text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    print(result.stdout)
    if result.returncode:
        raise SystemExit(result.returncode)
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=20)
    shutil.rmtree(work)
