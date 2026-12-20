"""Run the automatic geocoding worker with disposable SQL and mocked HTTP only."""
from pathlib import Path
import os
import signal
import socket
import json
import urllib.request
import urllib.error
import subprocess
import tempfile
import time

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)


root = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='dewawi-contact-map-') as directory:
    work = Path(directory)
    server = web = None
    try:
        subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
        server = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir=' + str(work / 'data'), '--socket=' + str(work / 'mysql.sock'), '--skip-networking', '--tmpdir=' + str(work), '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'database.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(100):
            if server.poll() is not None:
                raise RuntimeError((work / 'database.log').read_text())
            ready = subprocess.run(['mariadb', '--no-defaults', '--socket=' + str(work / 'mysql.sock'), '-uroot', '-e', 'SELECT 1'], capture_output=True)
            if ready.returncode == 0:
                break
            time.sleep(.1)
        else:
            raise RuntimeError('Disposable MariaDB did not start')
        subprocess.run(['mariadb', '--no-defaults', '--socket=' + str(work / 'mysql.sock'), '-uroot', '-e', 'CREATE DATABASE contact_map_test'], check=True)
        env = dict(os.environ, DEWAWI_CONTACT_MAP_TEST=str(work))
        (work / 'cache/contact').mkdir(parents=True)
        for name in ['map.php', 'automatic-geocoding.php']:
            subprocess.run(['php', '-d', 'memory_limit=512M', '-d', 'allow_url_fopen=0', str(root / 'tests/contacts' / name)], check=True, env=env)
        with socket.socket() as listener:
            listener.bind(('127.0.0.1', 0))
            port = listener.getsockname()[1]
        origin = 'http://127.0.0.1:' + str(port)
        with (work / 'http.log').open('w') as log:
            web = subprocess.Popen(['php', '-S', '127.0.0.1:' + str(port), str(root / 'tests/contacts/automatic-geocoding-router.php')], env=env, stdout=log, stderr=log)
            time.sleep(.3)
            fixture = json.loads((work / 'automatic-fixture.json').read_text())
            endpoint = origin + '/erp/contacts/address/geocodingstatus/parentid/' + str(fixture['contact'])
            for suffix, expected in [('', 200), ('?tenant=2', 200), ('?tenant=3', 404), ('?denied=1', 403)]:
                try:
                    response = urllib.request.urlopen(endpoint + suffix)
                except urllib.error.HTTPError as error:
                    response = error
                assert response.status == expected, (suffix, response.status, response.read().decode())
            subprocess.run(['python3', str(root / 'tests/contacts/automatic-geocoding-browser.py'), origin], check=True, env=env)
    except Exception:
        if (work / 'http.log').exists():
            print((work / 'http.log').read_text())
        raise
    finally:
        if web is not None:
            web.terminate()
            web.wait(timeout=20)
        if server is not None:
            server.terminate()
            server.wait(timeout=20)
