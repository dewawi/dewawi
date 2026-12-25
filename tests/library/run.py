"""Documents of records in their masks on a disposable MariaDB and a disposable installation folder: over loopback HTTP
with the real ACL and CSRF plugins and in headless Chromium (flow.py), then the services (the documents sheet of the product
import: item-documents.php, item-documents-import.php). Synthetic data only; nothing reaches a network.
DEWAWI_LIBRARY_KEEP=1 keeps the folder (screenshots, logs). --performance [documents folders records own-files issued] times the choice
of documents on a large synthetic stock instead (performance.php)."""
from pathlib import Path
import os
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

sys.dont_write_bytecode = True
root = Path(__file__).resolve().parents[2]
subprocess.run(['php', str(root/'tests/library/legacy.php')], check=True)
work = Path(tempfile.mkdtemp(prefix='dewawi-library-'))
server = web = None
try:
    for name in ['files', 'media', 'cache', 'dbtmp']:
        (work/name).mkdir()
    # The database writes its temporary tables below the disposable folder, never into a shared /tmp.
    subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir='+str(work/'data'), '--tmpdir='+str(work), '--auth-root-authentication-method=normal', '--skip-test-db'], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    server = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir='+str(work/'data'), '--socket='+str(work/'mysql.sock'), '--skip-networking', '--tmpdir='+str(work/'dbtmp'),
                               '--pid-file='+str(work/'server.pid'), '--log-error='+str(work/'server.log'), '--innodb-buffer-pool-size=64M', '--innodb-log-file-size=16M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    client = ['mariadb', '--no-defaults', '--socket='+str(work/'mysql.sock'), '-uroot']
    for _ in range(100):
        if server.poll() is not None:
            raise RuntimeError((work/'server.log').read_text())
        if subprocess.run(client + ['-e', 'SELECT 1'], capture_output=True).returncode == 0:
            break
        time.sleep(.1)
    print('Isolated server: ' + subprocess.check_output(client + ['-N', '-e', 'SELECT VERSION()'], text=True).strip(), flush=True)
    subprocess.run(client + ['-e', 'CREATE DATABASE library_test'], check=True)
    subprocess.run(client + ['library_test'], stdin=(root/'install/config/structure.sql').open('rb'), check=True)
    env = dict(os.environ, DEWAWI_LIBRARY_TEST=str(work))
    subprocess.run(['php', str(root/'tests/library/fixtures.php')], check=True, env=env)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    # Several workers: a page loads its styles and scripts while the import sends its parts. Ready once the server on the
    # port answers with this run's folder: a neighbouring run that took the port in between does not.
    web = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', str(root/'tests/library/router.php')], env=dict(env, PHP_CLI_SERVER_WORKERS='4'), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(200):
        if web.poll() is not None:
            raise RuntimeError(f'The test server did not start on port {port}')
        try:
            with urllib.request.urlopen(f'http://127.0.0.1:{port}/ping', timeout=2) as answer:
                if answer.read().decode() == work.name:
                    break
            raise RuntimeError(f'Port {port} is served by another run')
        except urllib.error.HTTPError:
            raise RuntimeError(f'Port {port} is served by another run')
        except (urllib.error.URLError, ConnectionError):
            time.sleep(.05)
    else:
        raise RuntimeError(f'The test server on port {port} does not answer')
    if '--performance' in sys.argv:
        # A large synthetic stock: the services, then the choice of a record over HTTP (median of five).
        subprocess.run(['php', str(root/'tests/library/performance.php')] + [a for a in sys.argv[1:] if a != '--performance'], check=True, env=env)
        import http.cookiejar
        import statistics
        import urllib.request
        opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        base = f'http://127.0.0.1:{port}'
        opener.open(base + '/record?actor=4101&record=contacts/contact&id=4111').read()
        for name, query in [('record block', None), ('choice, top', ''), ('choice, a folder', '&folder=%d' % int(subprocess.check_output(client + ['-N', 'library_test', '-e', "SELECT MIN(id) FROM libraryfolder WHERE name = 'Bereich 7'"], text=True))),
                            ('choice, search', '&q=Pumpe'), ('choice, rare text', '&q=Sonderpr%C3%BCfung'), ('choice, fitting', '&related=1'),
                            ('issued documents, first page', '/contacts/contact/documentfiles/id/4111'), ('issued documents, page 50', '/contacts/contact/documentfiles/id/4111?page=50')]:
            url = base + ('/record?actor=4101&record=contacts/contact&id=4111' if query is None else query if query.startswith('/') else '/documents/pick?record=contacts/contact&recordid=4111' + query)
            times, size = [], 0
            for _ in range(5):
                started = time.perf_counter()
                request = urllib.request.Request(url, headers={'X-Requested-With': 'XMLHttpRequest'})
                with opener.open(request) as response:
                    size = len(response.read())
                    status = response.status
                times.append((time.perf_counter() - started) * 1000)
            print(f'HTTP {name}: {statistics.median(times):.0f} ms, {size // 1024} KiB, status {status}', flush=True)
    else:
        subprocess.run([sys.executable, str(root/'tests/library/flow.py'), str(work), f'http://127.0.0.1:{port}'] + sys.argv[1:], check=True, env=env)
        subprocess.run(['php', str(root/'tests/library/latest.php')], check=True, env=env)
        subprocess.run(['php', str(root/'tests/library/removal.php')], check=True, env=env)
        subprocess.run(['php', str(root/'tests/library/item-documents.php')], check=True, env=env)
        subprocess.run(['php', str(root/'tests/library/item-documents-import.php')], check=True, env=env)
        subprocess.run(['php', str(root/'tests/library/origin.php'), f'http://127.0.0.1:{port}'], check=True, env=env)
    log = work/'php.log'
    if log.exists() and log.read_text().strip():
        print(log.read_text())
except subprocess.CalledProcessError as error:
    log = work/'php.log'
    if log.exists():
        print(log.read_text()[-6000:])
    raise SystemExit(error.returncode)
finally:
    if web is not None:
        web.terminate()
        web.wait(timeout=20)
    if server is not None:
        server.terminate()
        server.wait(timeout=20)
    if os.environ.get('DEWAWI_LIBRARY_KEEP'):
        print('Kept: ' + str(work))
    else:
        shutil.rmtree(work)
