"""Run E1A inbox checks with a disposable MariaDB, a loopback PHP fixture and headless Chromium only."""
from pathlib import Path
import os
import shutil
import socket
import subprocess
import tempfile
import time

root = Path(__file__).resolve().parents[2]
work = Path(tempfile.mkdtemp(prefix='dewawi-mail-'))
server = web = None
try:
    # The CLI runs from a mirror so its private storage is created below the disposable directory.
    for name in ['library', 'application', 'languages']:
        (work/name).symlink_to(root/name, target_is_directory=True)
    (work/'files').mkdir()
    (work/'tools').mkdir()
    shutil.copy(root/'tools/mail-import.php', work/'tools/mail-import.php')
    subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir='+str(work/'data'), '--auth-root-authentication-method=normal', '--skip-test-db'], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    server = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir='+str(work/'data'), '--socket='+str(work/'mysql.sock'), '--skip-networking', '--pid-file='+str(work/'server.pid'), '--log-error='+str(work/'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    client = ['mariadb', '--no-defaults', '--socket='+str(work/'mysql.sock'), '-uroot']
    for _ in range(100):
        if server.poll() is not None:
            raise RuntimeError((work/'server.log').read_text())
        if subprocess.run(client + ['-e', 'SELECT 1'], capture_output=True).returncode == 0:
            break
        time.sleep(.1)
    print('Isolated server: ' + subprocess.check_output(client + ['-N', '-e', 'SELECT VERSION()'], text=True).strip(), flush=True)
    subprocess.run(client + ['-e', 'CREATE DATABASE mail_test'], check=True)
    # Fresh installation schema, exactly as the installer imports it.
    subprocess.run(client + ['mail_test'], stdin=(root/'install/config/structure.sql').open('rb'), check=True)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    address = f'http://127.0.0.1:{port}'
    env = dict(os.environ, DEWAWI_MAIL_TEST=str(work), DEWAWI_MAIL_REMOTE=address)
    subprocess.run(['php', str(root/'tests/mail/inbox.php')], check=True, env=env)
    with (work/'http.log').open('w') as log:
        web = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', str(root/'tests/mail/router.php')], env=env, stdout=log, stderr=log)
        time.sleep(.4)
        result = subprocess.run(['python3', str(root/'tests/mail/workflow.py'), str(work), address])
        if result.returncode:
            print('\n'.join(line for line in (work/'http.log').read_text().splitlines() if not any(noise in line for noise in ['Accepted', 'Closing'])))
            raise SystemExit(result.returncode)
finally:
    for service in [web, server]:
        if service:
            service.terminate()
            service.wait(timeout=20)
    if os.environ.get('DEWAWI_MAIL_KEEP'):
        print('Kept fixture: ' + str(work))
    else:
        shutil.rmtree(work)
