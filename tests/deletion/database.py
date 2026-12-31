from pathlib import Path
import shutil
import signal
import subprocess
import tempfile
import time
import os
import socket as socket_module
import urllib.request
import importlib.util
import sys

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

work = Path(tempfile.mkdtemp(prefix='dewawi-deletion-db-'))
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
        ['mariadbd', '--no-defaults', '--datadir=' + str(work / 'data'), '--socket=' + socket, '--skip-networking', '--tmpdir=' + str(work), '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'],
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

    for name in ['database.php', 'cascades.php', 'inquiries-db.php', 'special-files.php']:
        result = subprocess.run(
            ['php', str(Path(__file__).with_name(name)), socket],
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            text=True,
        )
        print(result.stdout, end='')
        if result.returncode:
            raise SystemExit(result.returncode)

    with socket_module.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        port = probe.getsockname()[1]
    env = dict(os.environ, DEWAWI_SPECIAL_SOCKET=socket)
    with (work / 'files-http.log').open('w') as log:
        web = subprocess.Popen(['php', '-S', '127.0.0.1:' + str(port), '-t', str(work / 'files-fixture'), str(Path(__file__).with_name('special-files.php').resolve())], env=env, stdout=log, stderr=log)
        try:
            time.sleep(.3)
            spec = importlib.util.spec_from_file_location('file_browser', Path(__file__).resolve().parents[1] / 'site/accessibility-http.py')
            browser_module = importlib.util.module_from_spec(spec)
            sys.dont_write_bytecode = True
            spec.loader.exec_module(browser_module)
            driver = browser_module.WebDriver()
            try:
                for width in [1280, 390]:
                    urllib.request.urlopen('http://127.0.0.1:' + str(port) + '/reset', timeout=5).read()
                    driver.navigate('http://127.0.0.1:' + str(port) + '/frame?width=' + str(width))
                    try:
                        driver.wait("return document.querySelector('#result').textContent !== 'RUNNING'", timeout=15)
                    except Exception as error:
                        raise RuntimeError(str(error) + '\n' + (work / 'files-http.log').read_text()[-5000:]) from error
                    result = driver.execute("return document.querySelector('#result').textContent")
                    if not result.startswith('PASS:'):
                        raise RuntimeError(result + '\n' + (work / 'files-http.log').read_text()[-1600:])
                    print('PASS: file browser/ACL/HTTP/MariaDB E2E at ' + str(width) + 'px')
            finally:
                driver.close()

        finally:
            web.terminate()
            web.wait(timeout=5)

finally:
    if server is not None:
        server.terminate()
        server.wait(timeout=20)
    shutil.rmtree(work)
