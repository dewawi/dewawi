from pathlib import Path
import shutil
import signal
import subprocess
import tempfile
import time

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

# Isolated MariaDB without networking; mail delivery is simulated and only temporary files are written.
root = Path(__file__).resolve().parents[2]
work = Path(tempfile.mkdtemp(prefix='dewawi-campaign-security-'))
server = None
try:
    init = subprocess.run(
        ['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'],
        stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT,
        text=True,
    )
    if init.returncode:
        print(init.stdout)
        raise SystemExit(init.returncode)

    socket = str(work / 'mysql.sock')
    server = subprocess.Popen(
        [
            'mariadbd', '--no-defaults', '--user=root', '--datadir=' + str(work / 'data'), '--socket=' + socket,
            '--skip-networking', '--tmpdir=' + str(work), '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'server.log'),
            '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M',
            # The legacy mail storage (also used by the cron) expects the non-strict mode of the existing email tests.
            '--sql-mode=',
        ],
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    for _ in range(100):
        if server.poll() is not None:
            print((work / 'server.log').read_text())
            raise SystemExit('Isolated MariaDB failed to start')
        if Path(socket).exists():
            ready = subprocess.run(['mariadb-admin', '--no-defaults', '--socket=' + socket, '--user=root', 'ping'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            if ready.returncode == 0:
                break
        time.sleep(0.1)
    else:
        raise SystemExit('Isolated MariaDB not ready: ' + (work / 'server.log').read_text())

    client = ['mariadb', '--no-defaults', '--socket=' + socket, '--user=root']
    subprocess.run(client + ['-e', 'CREATE DATABASE dewawi_campaign_test CHARACTER SET utf8mb4'], check=True)
    with open(root / 'install/config/structure.sql', 'rb') as schema:
        subprocess.run(client + ['dewawi_campaign_test'], stdin=schema, check=True)

    result = subprocess.run(['php', str(Path(__file__).with_suffix('.php')), str(work)], text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    print(result.stdout, flush=True)
    if result.returncode:
        raise SystemExit(result.returncode)
    # Chromium check of the rendered edit page with the real auto-save script and the recorded controller responses.
    result = subprocess.run(['python3', str(Path(__file__).with_name('campaign-security-ui.py')), str(work)], text=True)
    if result.returncode:
        raise SystemExit(result.returncode)
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=20)
    shutil.rmtree(work)
