from pathlib import Path
import os, tempfile, subprocess, time, shutil
import signal

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

# Run the real installer against a disposable server, never an existing database.
work = Path(tempfile.mkdtemp(prefix='dewawi-install-db-'))
server = None
try:
    historical = subprocess.run(['git', 'show', '1.1.7:install/config/structure.sql'], cwd=Path(__file__).resolve().parents[2], check=True, capture_output=True)
    (work/'structure-1.1.7.sql').write_bytes(historical.stdout)
    (work/'update-1.1.7-1.1.8.sql').write_bytes(subprocess.check_output(['git', 'show', '1.1.8:install/config/update-1.1.7-1.1.8.sql'], cwd=Path(__file__).resolve().parents[2]))
    # DEWAWI_MARIADB_TEST_BASEDIR runs the import on another MariaDB installation, as in migrations.py.
    basedir = Path(os.environ['DEWAWI_MARIADB_TEST_BASEDIR']).resolve() if os.environ.get('DEWAWI_MARIADB_TEST_BASEDIR') else None
    base_args = ['--basedir='+str(basedir)] if basedir else []
    init = subprocess.run([str(basedir/'scripts/mariadb-install-db') if basedir else 'mariadb-install-db', '--no-defaults'] + base_args + ['--datadir='+str(work/'data'), '--tmpdir='+str(work), '--auth-root-authentication-method=normal', '--skip-test-db'], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    if init.returncode:
        raise RuntimeError(init.stdout)
    socket = str(work/'mysql.sock')
    server = subprocess.Popen([str(basedir/'bin/mariadbd') if basedir else 'mariadbd', '--no-defaults'] + base_args + ['--datadir='+str(work/'data'), '--socket='+socket, '--skip-networking', '--tmpdir='+str(work), '--pid-file='+str(work/'server.pid'), '--log-error='+str(work/'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    client = ['mariadb', '--no-defaults', '--socket='+socket, '-uroot', '--batch', '--skip-column-names', '-e']
    # Wait until the server answers a query, as in migrations.py; a server that never answers stops the run.
    for attempt in range(100):
        if server.poll() is not None:
            raise RuntimeError((work/'server.log').read_text())
        if subprocess.run(client + ['SELECT 1'], capture_output=True).returncode == 0:
            break
        time.sleep(0.1)
    else:
        raise RuntimeError('Isolated server not ready\n' + (work/'server.log').read_text())
    print('Isolated server: ' + subprocess.run(client + ['SELECT VERSION()'], capture_output=True, text=True, check=True).stdout.strip(), flush=True)
    for script in [Path(__file__).with_suffix('.php'), Path(__file__).parent.parent/'admin/uom.php', Path(__file__).parent.parent/'admin/client-initializer.php']:
        result = subprocess.run(['php', str(script), socket, str(work)], text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
        print(result.stdout)
        if result.returncode:
            if (work/'php-error.log').exists(): print((work/'php-error.log').read_text())
            raise SystemExit(result.returncode)
finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=20)
    shutil.rmtree(work)
