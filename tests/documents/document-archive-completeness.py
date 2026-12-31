from pathlib import Path
import shutil
import signal
import subprocess
import tempfile
import time

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

# Only the disposable socket server below is used; no installed database is contacted.
work = Path(tempfile.mkdtemp(prefix='dewawi-document-completeness-'))
server = None
try:
    init = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'),
                           '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'],
                          stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    if init.returncode:
        raise RuntimeError(init.stdout)
    socket = str(work / 'mysql.sock')
    server = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir=' + str(work / 'data'),
                               '--socket=' + socket, '--skip-networking', '--tmpdir=' + str(work), '--pid-file=' + str(work / 'server.pid'),
                               '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=32M',
                               '--innodb-log-file-size=8M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(100):
        if server.poll() is not None:
            raise RuntimeError((work / 'server.log').read_text())
        if (work / 'mysql.sock').exists() and subprocess.run(['mariadb-admin', '--no-defaults', '--socket=' + str(work / 'mysql.sock'), '--user=root', 'ping'], capture_output=True).returncode == 0:
            break
        time.sleep(0.1)
    else:
        raise RuntimeError('Isolated MariaDB not ready: ' + (work / 'server.log').read_text())
    result = subprocess.run(['php', '-d', 'error_reporting=8191', str(Path(__file__).with_suffix('.php')), socket],
                            stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    print(result.stdout)
    raise SystemExit(result.returncode)
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=20)
    shutil.rmtree(work)
