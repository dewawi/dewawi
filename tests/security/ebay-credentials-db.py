"""eBay credential encryption, conversion and SFTP host key checks with a disposable MariaDB and simulated SFTP clients only.

The PHP part runs from a mirror installation below the disposable directory, so key file, network policy, logs and the
operator tool use only that directory. No network connection is opened."""
from pathlib import Path
import shutil
import signal
import subprocess
import tempfile
import time

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
# Last commit with the mail credential class before eBay used it: its formats must stay readable in both directions.
PREVIOUS = '2fc6225c'
work = Path(tempfile.mkdtemp(prefix='dewawi-ebay-credentials-db-'))
server = None
try:
    app = work / 'app'
    for name in ['configs', 'logs', 'files/ebay/7/0/7', 'application/cli', 'tools']:
        (app / name).mkdir(parents=True)
    for name in ['library', 'languages', 'install']:
        (app / name).symlink_to(root / name, target_is_directory=True)
    for entry in (root / 'application').iterdir():
        if entry.name != 'cli':
            (app / 'application' / entry.name).symlink_to(entry, target_is_directory=entry.is_dir())
    shutil.copy(root / 'application/cli/ebay-credentials.php', app / 'application/cli/ebay-credentials.php')
    for name in ['tools/updates', 'tools/migrations']:
        (app / name).symlink_to(root / name, target_is_directory=True)
    previous = subprocess.check_output(['git', 'show', PREVIOUS + ':library/DEEC/Mail/Credentials.php'], cwd=root, text=True)
    renamed = previous.replace('final class DEEC_Mail_Credentials\n', 'final class DEEC_Mail_Credentials_Previous\n', 1)
    if renamed == previous or 'DEEC_Mail_Credentials::' in renamed:
        raise SystemExit('Previous credential class cannot be loaded beside the current one')
    (work / 'previous-credentials.php').write_text(renamed)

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
    (app / 'configs/database.ini').write_text('[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\n'
                                              f'resources.db.params.unix_socket = "{socket}"\nresources.db.params.username = root\nresources.db.params.password = ""\n'
                                              'resources.db.params.dbname = ebay_credentials\nresources.db.params.charset = utf8mb4\n')

    result = subprocess.run(['php', str(Path(__file__).with_suffix('.php')), str(work)], text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    print(result.stdout)
    if result.returncode:
        raise SystemExit(result.returncode)
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=20)
    shutil.rmtree(work)
