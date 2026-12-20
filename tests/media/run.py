"""Public media of websites (B6) on a disposable MariaDB and a disposable installation folder: the service checks
(public_media.php), then over loopback HTTP with the real ACL and CSRF plugins and headless Chromium (flow.py), and the
documents before their update on a second database without their tables. Synthetic data only; nothing reaches a network."""
from pathlib import Path
import os
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import time

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

sys.dont_write_bytecode = True
root = Path(__file__).resolve().parents[2]
work = Path(tempfile.mkdtemp(prefix='dewawi-media-'))
server = web = old = None
try:
    for name in ['files', 'media', 'cache']:
        (work/name).mkdir()
    # The database writes its temporary tables below the disposable folder, never into a shared /tmp.
    (work/'dbtmp').mkdir()
    subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir='+str(work/'data'), '--tmpdir='+str(work), '--auth-root-authentication-method=normal', '--skip-test-db'], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    server = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir='+str(work/'data'), '--socket='+str(work/'mysql.sock'), '--skip-networking', '--tmpdir='+str(work/'dbtmp'),
                               '--pid-file='+str(work/'server.pid'), '--log-error='+str(work/'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    client = ['mariadb', '--no-defaults', '--socket='+str(work/'mysql.sock'), '-uroot']
    for _ in range(100):
        if server.poll() is not None:
            raise RuntimeError((work/'server.log').read_text())
        if subprocess.run(client + ['-e', 'SELECT 1'], capture_output=True).returncode == 0:
            break
        time.sleep(.1)
    print('Isolated server: ' + subprocess.check_output(client + ['-N', '-e', 'SELECT VERSION()'], text=True).strip(), flush=True)
    # A fresh installation schema, and one as before the update of the documents (1.1.9: without the tables of migration 035).
    for database in ['media_test', 'media_old']:
        subprocess.run(client + ['-e', f'CREATE DATABASE {database}'], check=True)
        subprocess.run(client + [database], stdin=(root/'install/config/structure.sql').open('rb'), check=True)
    tables = subprocess.check_output(client + ['-N', '-e', "SELECT GROUP_CONCAT(TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'media_old' AND TABLE_NAME LIKE 'library%'"], text=True).strip()
    subprocess.run(client + ['media_old', '-e', f'SET FOREIGN_KEY_CHECKS = 0; DROP TABLE {tables}; SET FOREIGN_KEY_CHECKS = 1;'], check=True)
    env = dict(os.environ, DEWAWI_MEDIA_TEST=str(work))
    subprocess.run(['php', str(root/'tests/media/public_media.php')], check=True, env=env)

    def free_port():
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            return sock.getsockname()[1]
    ports = [free_port(), free_port()]
    web = subprocess.Popen(['php', '-S', f'127.0.0.1:{ports[0]}', str(root/'tests/media/router.php')], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    old = subprocess.Popen(['php', '-S', f'127.0.0.1:{ports[1]}', str(root/'tests/media/router.php')], env=dict(env, DEWAWI_MEDIA_DB='media_old'), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for port in ports:
        for _ in range(100):
            with socket.socket() as sock:
                if sock.connect_ex(('127.0.0.1', port)) == 0:
                    break
            time.sleep(.05)
    subprocess.run([sys.executable, str(root/'tests/media/flow.py'), str(work), f'http://127.0.0.1:{ports[0]}', f'http://127.0.0.1:{ports[1]}'], check=True, env=env)
    log = work/'php.log'
    if log.exists() and log.read_text().strip():
        print(log.read_text())
except subprocess.CalledProcessError as error:
    log = work/'php.log'
    if log.exists():
        print(log.read_text()[-6000:])
    raise SystemExit(error.returncode)
finally:
    for process in [web, old]:
        if process is not None:
            process.terminate()
            process.wait(timeout=20)
    if server is not None:
        server.terminate()
        server.wait(timeout=20)
    if os.environ.get('DEWAWI_MEDIA_KEEP'):
        print('Kept: ' + str(work))
    else:
        shutil.rmtree(work)
