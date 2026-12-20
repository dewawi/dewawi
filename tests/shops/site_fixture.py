"""Disposable full installation for website tests: fresh schema in a temporary MariaDB, a mirror of the
working copy with its own configs and storage, the real front controller on a loopback PHP server, and an
HTTP client that logs in through the real login form. Nothing outside the temporary directory is written."""
from pathlib import Path
import http.cookiejar
import json
import os
import re
import shutil
import signal
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

ROOT = Path(__file__).resolve().parents[2]
PASSWORD = 'Fixture-Site-Pass-71'
ROUTER = r'''<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('~^/(?:css|js|images|library/(?:jQuery|Bootstrap|TinyMCE|FileManager)|vendor)/~', $path) && !preg_match('/\.php/i', $path) && is_file(__DIR__ . $path)) return false;
$_SERVER['SCRIPT_NAME'] = '/index.php'; $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
require __DIR__ . '/index.php';
'''


def free_port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]


class Site:
    """Starts the installation; ERP requests use 127.0.0.1, public site requests use localhost."""

    def __init__(self):
        self.work = Path(tempfile.mkdtemp(prefix='dewawi-site-'))
        self.db = self.web = None
        try:
            self._start()
        except BaseException:
            self.close()
            raise

    def _start(self):
        mirror = self.work / 'm'
        mirror.mkdir()
        for name in ['application', 'library', 'languages', 'css', 'js', 'images', 'vendor', 'install', 'tools']:
            (mirror / name).symlink_to(ROOT / name, target_is_directory=True)
        for name in ['configs', 'cache', 'files', 'media', 'logs', 'session', 'templates']:
            (mirror / name).mkdir()
        shutil.copy(ROOT / 'index.php', mirror / 'index.php')
        for name in ['application.ini', 'version.php']:
            shutil.copy(ROOT / 'configs' / name, mirror / 'configs' / name)
        (mirror / 'router.php').write_text(ROUTER)
        self.socket = str(self.work / 'mysql.sock')
        subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(self.work / 'data'), '--tmpdir=' + str(self.work), '--auth-root-authentication-method=normal', '--skip-test-db'],
                       check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        self.db = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir=' + str(self.work / 'data'), '--socket=' + self.socket, '--skip-networking',
                                    '--tmpdir=' + str(self.work),
                                    '--pid-file=' + str(self.work / 'pid'), '--log-error=' + str(self.work / 'db.log'), '--innodb-buffer-pool-size=32M'],
                                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(150):
            try:
                self.sql('SELECT 1', db=None)
                break
            except subprocess.CalledProcessError:
                time.sleep(.1)
        self.sql('CREATE DATABASE site CHARACTER SET utf8mb4', db=None)
        for name in ['structure.sql', 'data.sql']:
            subprocess.run(['mariadb', '--no-defaults', '--socket=' + self.socket, '-uroot', 'site'], stdin=(ROOT / 'install/config' / name).open('rb'), check=True)
        hashed = subprocess.check_output(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', PASSWORD], text=True)
        self.sql("UPDATE user SET password = '%s' WHERE id = 1" % hashed)
        (mirror / 'configs/database.ini').write_text('[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\n'
                                                     'resources.db.params.unix_socket = "%s"\nresources.db.params.username = root\n'
                                                     'resources.db.params.password = ""\nresources.db.params.dbname = site\nresources.db.params.charset = utf8\n' % self.socket)
        self.port = free_port()
        self.log = (self.work / 'web.log').open('w')
        # Several workers, so concurrent requests really run in parallel.
        self.web = subprocess.Popen(['php', '-S', '127.0.0.1:%d' % self.port, 'router.php'], cwd=mirror, stdout=self.log, stderr=self.log,
                                    env={**os.environ, 'PHP_CLI_SERVER_WORKERS': '4'})
        self.erp = 'http://127.0.0.1:%d' % self.port
        self.public = 'http://localhost:%d' % self.port
        for _ in range(100):
            try:
                urllib.request.urlopen(self.erp + '/users/user/login', timeout=5)
                break
            except (urllib.error.URLError, ConnectionError):
                time.sleep(.1)

    def sql(self, query, db='site'):
        return subprocess.run(['mariadb', '--no-defaults', '--socket=' + self.socket, '-uroot', '--batch', '--skip-column-names'] + ([db] if db else []),
                              input=query, text=True, capture_output=True, check=True).stdout

    def rows(self, query):
        return [line.split('\t') for line in self.sql(query).splitlines()]

    def value(self, query):
        return self.sql(query).strip()

    def errors(self):
        return [line for line in (self.work / 'web.log').read_text(errors='replace').splitlines() if re.search(r'Fatal|Uncaught|Warning:|Notice:|Deprecated:', line)]

    def close(self):
        for process in [self.web, self.db]:
            if process:
                process.terminate()
                try:
                    process.wait(timeout=20)
                except subprocess.TimeoutExpired:
                    process.kill()
        shutil.rmtree(self.work, ignore_errors=True)


class LoopbackJar(http.cookiejar.CookieJar):
    """Browsers treat loopback as a secure context and send secure cookies there; urllib does not."""

    def extract_cookies(self, response, request):
        super().extract_cookies(response, request)
        for cookie in self:
            cookie.secure = False


class Client:
    """Session of one ERP user, with the CSRF token of the last page it read."""

    def __init__(self, site, username='admin', password=PASSWORD):
        self.site = site
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(LoopbackJar()))
        status, body = self.get('/users/user/login')
        token = re.search(r'name="_csrf" value="([0-9a-f]+)"', body).group(1)
        self.request('/users/user/login', {'_csrf': token, 'username': username, 'password': password, 'stayLoggedIn': '0', 'submit': '1'})
        self.token = ''

    def request(self, path, data=None, headers=None, base=None):
        body = urllib.parse.urlencode(data, doseq=True).encode() if data is not None else None
        request = urllib.request.Request((base or self.site.erp) + path, data=body, headers=headers or {})
        try:
            with self.opener.open(request, timeout=30) as response:
                status, text = response.status, response.read().decode('utf-8', 'replace')
        except urllib.error.HTTPError as error:
            status, text = error.code, error.read().decode('utf-8', 'replace')
        token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', text)
        if token:
            self.token = token.group(1)
        return status, text

    def get(self, path, base=None):
        return self.request(path, base=base)

    def ajax(self, path, data):
        status, text = self.request(path, data, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': self.token})
        try:
            return status, json.loads(text)
        except ValueError:
            return status, {'raw': text[:500]}

    def save(self, controller, record, values):
        """Auto-save of one edit form field set, as global.js sends it."""
        self.get('/admin/%s/edit/id/%d' % (controller, record))
        return self.ajax('/admin/%s/edit/id/%d' % (controller, record), values)


def public(site, path='/', host=None):
    request = urllib.request.Request(site.public + path, headers={'Host': host} if host else {})
    try:
        with urllib.request.urlopen(request, timeout=30) as response:
            return response.status, response.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode('utf-8', 'replace')
