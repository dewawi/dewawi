#!/usr/bin/env python3
"""eBay upload server through isolated Apache, PHP and MariaDB with a simulated SFTP library (no network): the
administrator setup page, write-only password, server key confirmation, CSRF and tenant checks, the upload with key check,
no secrets in pages or logs, and the pages in Chromium at 1280 and 390 px. DEWAWI_EBAY_SHOTS=<dir> keeps screenshots."""
import base64
import grp
import hashlib
import http.client
import importlib.util
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import signal
import socket
import subprocess
import tempfile
import time
from urllib.parse import urlencode

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
apache = shutil.which('apache2')
if not apache:
    raise SystemExit('Apache is required for this HTTP regression test')
PASSWORD = 'isolated-ebay-test-only'
DATABASE = 'dewawi_ebay_http_test'
SHOTS = os.environ.get('DEWAWI_EBAY_SHOTS')
browser_status = 'NOT checked (chromedriver unavailable)'
checks = 0
# Synthetic secrets of this run; none may appear in a page, a log or the session files.
LEGACY = 'legacy-plain-sftp-' + os.urandom(4).hex()
FIRST = 'Erstes Pässwort 🔑 ' + os.urandom(4).hex()
SECOND = 'Zweites "Passwort" <x> ' + os.urandom(4).hex()
secrets = {PASSWORD, LEGACY, FIRST, SECOND}


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


def php(script, *args):
    return subprocess.run(['php', '-r', script, '--', *args], check=True, capture_output=True, text=True).stdout


def key_line(seed):
    blob = (11).to_bytes(4, 'big') + b'ssh-ed25519' + (32).to_bytes(4, 'big') + hashlib.sha256(seed.encode()).digest()
    fingerprint = 'SHA256:' + base64.b64encode(hashlib.sha256(blob).digest()).decode().rstrip('=')
    return 'ssh-ed25519 ' + base64.b64encode(blob).decode(), fingerprint


work = Path(tempfile.mkdtemp(prefix='dewawi-ebay-http-'))
database = server = None
try:
    init = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    if init.returncode:
        raise SystemExit(init.stdout)
    sock = str(work / 'mysql.sock')
    database = subprocess.Popen(['mariadbd', '--no-defaults', '--user=root', '--datadir=' + str(work / 'data'), '--socket=' + sock, '--skip-networking',
                                 '--tmpdir=' + str(work),
                                 '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'],
                                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(100):
        if database.poll() is not None:
            raise SystemExit((work / 'server.log').read_text())
        if Path(sock).exists() and subprocess.run(['mariadb-admin', '--no-defaults', '--socket=' + sock, '--user=root', 'ping'], capture_output=True).returncode == 0:
            break
        time.sleep(0.1)
    client = ['mariadb', '--no-defaults', '--socket=' + sock, '--user=root', '--batch', '--skip-column-names']
    subprocess.run(client + ['-e', f'CREATE DATABASE {DATABASE} CHARACTER SET utf8mb4'], check=True)
    for name in ['structure.sql', 'data.sql']:
        with open(root / 'install/config' / name, 'rb') as sql_file:
            subprocess.run(client + [DATABASE], stdin=sql_file, check=True)

    def sql(statement):
        return subprocess.run(client + [DATABASE, '-e', statement], check=True, capture_output=True, text=True).stdout.strip()

    def account(column, ident=1):
        return sql(f'SELECT IFNULL({column}, "NULL") FROM ebayaccount WHERE id = {ident}')

    # Tenant 1: administrator and clerk. Accounts: 1 with a plaintext password of an earlier version, 2 of tenant 2,
    # 3 without upload server.
    modern = php("echo password_hash($argv[1], PASSWORD_DEFAULT);", PASSWORD)
    sql("DELETE FROM user; "
        f"INSERT INTO user (id, username, password, name, email, admin, clientid, activated, deleted) VALUES (1, 'ebay-admin', '{modern}', 'Ebay Admin', 'admin@example.invalid', 1, 1, 1, 0); "
        f"INSERT INTO user (id, username, password, name, email, admin, clientid, activated, deleted) VALUES (2, 'ebay-clerk', '{modern}', 'Ebay Clerk', 'clerk@example.invalid', 0, 1, 1, 0); "
        """INSERT INTO permission (id, userid, clientid, `default`, deleted) VALUES (102, 2, 1, '{"index":["view"]}', 0);""")
    sql("INSERT INTO ebayaccount (id, clientid, userid, locale, ftphost, ftpport, ftpusername, ftptoken) VALUES "
        f"(1, 1, 'shop-seller', 'de_DE', '203.0.113.10', '22', 'seller', '{LEGACY}'), "
        "(2, 2, 'foreign-seller', 'de_DE', 'foreign.example.invalid', '22', 'foreign-user', 'foreign-plain-secret'), "
        "(3, 1, 'fresh-seller', 'de_DE', NULL, NULL, NULL, NULL)")
    secrets.add('foreign-plain-secret')

    site = work / 'site'
    for folder in ['cache', 'session', 'logs', 'files/ebay/1/0/1', 'media', 'configs', 'vendor']:
        (site / folder).mkdir(parents=True)
    for name in ['application', 'library', 'languages', 'templates', 'js', 'css', 'images']:
        (site / name).symlink_to(root / name, target_is_directory=True)
    for name in ['application.ini', 'version.php']:
        (site / 'configs' / name).symlink_to(root / 'configs' / name)
    shutil.copy(root / 'index.php', site / 'index.php')
    shutil.copy(root / '.htaccess', site / '.htaccess')
    (site / 'configs/database.ini').write_text('[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\nresources.db.params.username = root\n'
                                               f'resources.db.params.password = ""\nresources.db.params.dbname = {DATABASE}\nresources.db.params.charset = utf8mb4\n')
    # Upload servers of this fixture live in a documentation network only this installation allows.
    (site / 'configs/mail.ini').write_text('[network]\nallow[] = 203.0.113.0/24\n')
    (site / 'files/ebay/1/0/1/product-shop-seller.zip').write_bytes(b'synthetic archive')
    # Simulated phpseclib 3 in vendor/: presents the key of configs/sftp-stub.json and records calls (password as hash).
    calls_file = work / 'sftp-calls.jsonl'
    stub_config = site / 'configs/sftp-stub.json'
    (site / 'vendor/autoload.php').write_text("<?php\nspl_autoload_register(static function ($class) { if ($class === 'phpseclib3\\\\Net\\\\SFTP') require __DIR__ . '/sftp.php'; });\n")
    (site / 'vendor/sftp.php').write_text('''<?php

namespace phpseclib3\\Net;

class SFTP
{
	const SOURCE_LOCAL_FILE = 1;
	private string $host;

	private static function config(): array { return json_decode(file_get_contents(BASE_PATH . '/configs/sftp-stub.json'), true); }
	private static function record(array $call): void { file_put_contents(self::config()['calls'], json_encode($call) . "\\n", FILE_APPEND); }

	public function __construct($host, $port = 22, $timeout = 10) { $this->host = (string)$host; self::record(['connect', $this->host, $port]); }
	public function getServerPublicHostKey() { self::record(['hostkey']); return self::config()['key']; }
	public function login($username, $password) { self::record(['login', $username, hash('sha256', $password)]); return true; }
	public function put($remote, $local, $mode = 0) { self::record(['put', $remote, basename($local), $mode]); return true; }
	public function disconnect() { self::record(['disconnect']); }
}
''')
    server_key, server_fingerprint = key_line('server-one')
    other_key, other_fingerprint = key_line('server-two')

    def present(key):
        stub_config.write_text(json.dumps({'key': key, 'calls': str(calls_file)}))

    def calls():
        lines = calls_file.read_text().splitlines() if calls_file.exists() else []
        calls_file.unlink(missing_ok=True)
        return [json.loads(line) for line in lines]

    present(server_key)

    with socket.socket() as port_socket:
        port_socket.bind(('127.0.0.1', 0))
        port = port_socket.getsockname()[1]
    modules = Path('/usr/lib/apache2/modules')
    php_log = work / 'php.log'
    (work / 'apache.conf').write_text(f'''
ServerRoot "{work}"
DefaultRuntimeDir "{work}"
PidFile "{work}/apache.pid"
Listen 127.0.0.1:{port}
ServerName localhost
User {pwd.getpwuid(os.getuid()).pw_name}
Group {grp.getgrgid(os.getgid()).gr_name}
ErrorLog "{work}/error.log"
LogLevel warn
LoadModule mpm_prefork_module "{modules}/mod_mpm_prefork.so"
LoadModule authz_core_module "{modules}/mod_authz_core.so"
LoadModule rewrite_module "{modules}/mod_rewrite.so"
LoadModule php_module "{modules}/libphp8.3.so"
StartServers 4
MinSpareServers 4
DocumentRoot "{site}"
php_admin_value pdo_mysql.default_socket "{sock}"
php_admin_value mysqli.default_socket "{sock}"
php_admin_value error_log "{php_log}"
php_admin_flag log_errors on
<Directory "{site}">
    AllowOverride All
    Options FollowSymLinks
    Require all granted
</Directory>
<FilesMatch "\\.php$">
    SetHandler application/x-httpd-php
</FilesMatch>
''')
    server = subprocess.Popen([apache, '-f', str(work / 'apache.conf'), '-DFOREGROUND'], stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, start_new_session=True)
    for _ in range(100):
        if server.poll() is not None:
            raise SystemExit(server.communicate()[1].decode())
        try:
            with socket.create_connection(('127.0.0.1', port), timeout=0.1):
                break
        except OSError:
            time.sleep(0.05)

    pages = []

    class Browser:
        def __init__(self):
            self.cookies = {}
            self.csrf = None

        def request(self, method, path, fields=None, csrf=True):
            sent = {'Host': 'localhost', 'User-Agent': 'DEWAWI isolated eBay test'}
            if self.cookies:
                sent['Cookie'] = '; '.join(f'{name}={value}' for name, value in self.cookies.items())
            if csrf and self.csrf and method == 'POST':
                sent['X-DEWAWI-CSRF'] = self.csrf
            body = None
            if method == 'POST':
                body = urlencode(fields or {}, doseq=True)
                sent['Content-Type'] = 'application/x-www-form-urlencoded'
            connection = http.client.HTTPConnection('127.0.0.1', port, timeout=60)
            connection.request(method, path, body, sent)
            response = connection.getresponse()
            payload = response.read().decode('utf-8', 'replace')
            connection.close()
            for name, value in response.getheaders():
                if name.lower() == 'set-cookie':
                    cookie, _, _ = value.partition(';')
                    key, _, content = cookie.partition('=')
                    if content in ('', 'deleted'):
                        self.cookies.pop(key, None)
                    else:
                        self.cookies[key] = content
            token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', payload)
            if token:
                self.csrf = token.group(1)
            check(response.status != 500, f'Application error for {method} {path}: {payload[:300]} {php_log.read_text()[-2000:] if php_log.exists() else ""}')
            pages.append(payload)
            return response.status, response.getheader('Location') or '', payload

        def follow(self, location):
            return self.request('GET', re.sub(r'^https?://[^/]+', '', location))

    def login(username):
        browser = Browser()
        status, _, page = browser.request('GET', '/users/user/login')
        token = re.search(r'name="_csrf" value="([a-f0-9]{64})"', page)
        status, location, page = browser.request('POST', '/users/user/login', {'username': username, 'password': PASSWORD, 'stayLoggedIn': '0', '_csrf': token.group(1) if token else ''}, csrf=False)
        check(status == 302 and '/users/user/login' not in location, f'Login failed for {username}: {status} {location}')
        browser.request('GET', '/ebay/account')
        check(browser.csrf, 'No CSRF token for ' + username)
        return browser

    def messages(page):
        # Flash messages: one alert list per message type.
        return re.sub(r'\s+', ' ', ' '.join(re.findall(r'<div class="dw-alert[^"]*"[^>]*>\s*<ul>(.*?)</ul>', page, re.S)))

    admin = login('ebay-admin')
    clerk = login('ebay-clerk')

    # Lists: state per account, setup link only for administrators, foreign accounts absent, no upload before readiness.
    status, _, page = admin.request('GET', '/ebay/account')
    check(status == 200 and 'Upload-Server' in page and page.count('/ebay/account/view/id/') == 2 and 'Umstellung ausstehend' in page and 'Nicht eingerichtet' in page, 'Account list without upload server states')
    check('foreign-seller' not in page and '/ebay/account/view/id/2' not in page, 'Foreign account listed')
    status, _, page = clerk.request('GET', '/ebay/account')
    check(status == 200 and 'Umstellung ausstehend' in page and '/ebay/account/view/id/' not in page, 'Clerk sees the setup link')
    status, _, page = admin.request('GET', '/ebay/index')
    check(status == 200 and '/ebay/index/upload/accountid/1' not in page and 'Umstellung ausstehend' in page and 'data-method="post" href="/ebay/index/sync/accountid/1"' in page, 'Upload offered before the server is ready')
    # Upload through a forged or old link stays refused; the plaintext password is never sent.
    status, location, page = admin.request('POST', '/ebay/index/upload/accountid/1', {})
    status, _, page = admin.follow(location)
    check('noch nicht bestätigt' in messages(page) and calls() == [] and account('uploaded') == 'NULL', 'Upload with a plaintext password or unconfirmed server: ' + messages(page))
    check(admin.request('GET', '/ebay/index/upload/accountid/1')[0] == 405 and admin.request('POST', '/ebay/index/upload/accountid/1', {}, csrf=False)[0] == 403, 'Upload without POST or CSRF token')

    # Setup page: administrators of the own tenant only.
    status, _, page = admin.request('GET', '/ebay/account/view/id/1')
    check(status == 200 and 'value="203.0.113.10"' in page and 'value="seller"' in page and 'name="password" type="password" autocomplete="new-password"' in page and 'value=""' in page, 'Setup page fields')
    check('unverschlüsselt' in page and 'Gespeichertes Passwort entfernen' in page and 'Serverschlüssel abrufen' in page and 'Noch kein Serverschlüssel bestätigt' in page, 'Setup page states')
    for path, code in [('/ebay/account/view/id/2', 404), ('/ebay/account/view/id/999', 404), ('/ebay/account/view/id/abc', 404), ('/ebay/account/view', 404)]:
        status, _, page = admin.request('GET', path)
        check(status == code and 'foreign' not in page and 'name="password"' not in page, f'Foreign or unknown account page: {path} {status}')
    status, _, page = clerk.request('GET', '/ebay/account/view/id/1')
    check(status == 403 and 'Nur Administratoren' in page and '203.0.113.10' not in page, 'Clerk opened the setup page')
    before = sql('SELECT * FROM ebayaccount ORDER BY id')
    for browser, path, fields, code in [(clerk, '/ebay/account/server/id/1', {'ftphost': '203.0.113.66', 'ftpport': '22', 'ftpusername': 'x', 'password': 'p'}, 403),
                                        (clerk, '/ebay/account/hostkey/id/1', {'step': 'fetch'}, 403),
                                        (admin, '/ebay/account/server/id/2', {'ftphost': '203.0.113.66', 'ftpport': '22', 'ftpusername': 'x', 'password': 'p'}, 404),
                                        (admin, '/ebay/account/hostkey/id/2', {'step': 'fetch'}, 404)]:
        status, _, _ = browser.request('POST', path, fields)
        check(status == code, f'Server change not refused: {path} {status}')
    check(admin.request('GET', '/ebay/account/server/id/1')[0] == 405 and admin.request('POST', '/ebay/account/server/id/1', {'ftphost': '203.0.113.66', 'ftpusername': 'x', 'password': 'p'}, csrf=False)[0] == 403
          and admin.request('POST', '/ebay/account/hostkey/id/1', {'step': 'fetch'}, csrf=False)[0] == 403, 'Server change without POST or CSRF token')
    check(sql('SELECT * FROM ebayaccount ORDER BY id') == before and calls() == [], 'Refused requests changed accounts or connected')

    # Validation keeps the entered settings, never the password.
    for fields, message in [({'ftphost': 'bad host', 'ftpport': '22', 'ftpusername': 'seller'}, 'gültigen öffentlichen Servernamen'), ({'ftphost': '203.0.113.10', 'ftpport': '70000', 'ftpusername': 'seller'}, 'Port zwischen'),
                            ({'ftphost': '203.0.113.10', 'ftpport': '22', 'ftpusername': ''}, 'gültigen Benutzernamen'), ({'ftphost': '203.0.113.20', 'ftpport': '22', 'ftpusername': 'seller'}, 'Passwort neu eingeben')]:
        status, _, page = admin.request('POST', '/ebay/account/server/id/1', fields)
        check(status == 422 and message in page and f'value="{fields["ftphost"]}"' in page and FIRST not in page, 'Validation result: ' + message)
    check(sql('SELECT * FROM ebayaccount ORDER BY id') == before and calls() == [], 'Invalid settings were saved or connected')

    # Saving the password encrypts it, removes the plaintext and shows the server key right away (without login).
    status, location, _ = admin.request('POST', '/ebay/account/server/id/1', {'ftphost': '203.0.113.10', 'ftpport': '22', 'ftpusername': 'seller', 'password': FIRST})
    check(status == 302 and location.endswith('/ebay/account/view/id/1'), 'Saving did not return to the setup page')
    check(account('ftptoken') == 'NULL' and account('ftpcredential').startswith('v2:') and FIRST not in sql('SELECT * FROM ebayaccount'), 'Password not stored encrypted')
    check(calls() == [['connect', '203.0.113.10', 22], ['hostkey'], ['disconnect']], 'Key retrieval after saving logged in or failed')
    status, _, page = admin.follow(location)
    check('Upload-Server gespeichert' in messages(page) and server_fingerprint in page and 'Diesem Schlüssel vertrauen' in page and 'Server nicht bestätigt' in page, 'Fetched key not offered for confirmation')
    check('verschlüsselt gespeichert' in page and 'Gespeichertes Passwort entfernen' in page and 'v2:' not in page, 'Stored password state')
    # Only exactly the fetched key is confirmed.
    status, location, _ = admin.request('POST', '/ebay/account/hostkey/id/1', {'step': 'trust', 'fingerprint': other_fingerprint})
    status, _, page = admin.follow(location)
    check(account('ftphostkey') == 'NULL' and 'nicht mehr gültig' in messages(page), 'Another key than the fetched one was confirmed')
    status, location, _ = admin.request('POST', '/ebay/account/hostkey/id/1', {'step': 'trust', 'fingerprint': server_fingerprint})
    status, _, page = admin.follow(location)
    check(account('ftphostkey') == f'203.0.113.10 22 ssh-ed25519 {server_fingerprint}' and 'Serverschlüssel bestätigt' in messages(page) and 'Bereit' in page, 'Fetched key not confirmed')
    check('Diesem Schlüssel vertrauen' not in page and f'ssh-ed25519 {server_fingerprint}' in page, 'Confirmed key not shown')

    # Upload: key check before login, own password, own archive.
    status, _, page = admin.request('GET', '/ebay/index')
    check('data-method="post" href="/ebay/index/upload/accountid/1"' in page, 'Upload not offered for the ready server')
    status, location, _ = admin.request('POST', '/ebay/index/upload/accountid/1', {})
    status, _, page = admin.follow(location)
    check(calls() == [['connect', '203.0.113.10', 22], ['hostkey'], ['login', 'seller', hashlib.sha256(FIRST.encode()).hexdigest()], ['put', '/store/product/product-shop-seller.zip', 'product-shop-seller.zip', 1], ['disconnect']]
          and account('uploaded') != 'NULL', 'Upload with the confirmed key')
    # A changed server key stops the upload before the login; the administrator can confirm a legitimate change.
    present(other_key)
    sql('UPDATE ebayaccount SET uploaded = NULL WHERE id = 1')
    status, location, _ = clerk.request('POST', '/ebay/index/upload/accountid/1', {})
    status, _, page = clerk.follow(location)
    check('anderen als dem bestätigten Schlüssel' in messages(page) and calls() == [['connect', '203.0.113.10', 22], ['hostkey'], ['disconnect']] and account('uploaded') == 'NULL', 'Changed server key received the password')
    status, location, _ = admin.request('POST', '/ebay/account/hostkey/id/1', {'step': 'fetch'})
    status, _, page = admin.follow(location)
    check(calls() == [['connect', '203.0.113.10', 22], ['hostkey'], ['disconnect']] and 'anderen Schlüssel als den bestätigten' in page and other_fingerprint in page and server_fingerprint in page, 'Changed key not marked on the setup page')
    # The fetched key is bound to the settings it was fetched for.
    sql("UPDATE ebayaccount SET ftpport = '2222' WHERE id = 1")
    status, location, _ = admin.request('POST', '/ebay/account/hostkey/id/1', {'step': 'trust', 'fingerprint': other_fingerprint})
    check(account('ftphostkey').endswith(server_fingerprint), 'Key confirmed after the settings changed')
    sql("UPDATE ebayaccount SET ftpport = '22' WHERE id = 1")
    admin.request('POST', '/ebay/account/hostkey/id/1', {'step': 'fetch'})
    calls()
    status, location, _ = admin.request('POST', '/ebay/account/hostkey/id/1', {'step': 'trust', 'fingerprint': other_fingerprint})
    check(account('ftphostkey') == f'203.0.113.10 22 ssh-ed25519 {other_fingerprint}', 'Legitimate key change not confirmed')
    status, location, _ = clerk.request('POST', '/ebay/index/upload/accountid/1', {})
    check(len(calls()) == 5 and account('uploaded') != 'NULL', 'Upload after the confirmed key change')

    # A changed server needs the password again and drops the confirmation; other settings keep everything.
    admin.request('POST', '/ebay/account/edit/id/1', {'locale': 'en_US'})
    check(account('ftphostkey') != 'NULL' and account('ftpcredential').startswith('v2:'), 'Other settings dropped the password or key')
    sealed = account('ftpcredential')
    status, location, _ = admin.request('POST', '/ebay/account/server/id/1', {'ftphost': '203.0.113.10', 'ftpport': '22', 'ftpusername': 'seller', 'password': ''})
    check(status == 302 and account('ftpcredential') == sealed and account('ftphostkey') != 'NULL' and calls() == [], 'Saving unchanged settings changed the password, key or connected')
    present(server_key)
    status, location, _ = admin.request('POST', '/ebay/account/server/id/1', {'ftphost': '203.0.113.20', 'ftpport': '22', 'ftpusername': 'seller', 'password': SECOND})
    check(account('ftphostkey') == 'NULL' and account('ftpcredential') != sealed and calls() == [['connect', '203.0.113.20', 22], ['hostkey'], ['disconnect']], 'Changed server kept the confirmation or logged in')
    status, _, page = admin.follow(location)
    check(server_fingerprint in page and 'Diesem Schlüssel vertrauen' in page and SECOND not in page and 'Server nicht bestätigt' in page, 'Changed server not offered for confirmation')
    status, location, _ = admin.request('POST', '/ebay/index/upload/accountid/1', {})
    check(calls() == [], 'Upload to an unconfirmed changed server')
    # Removing the password.
    status, location, _ = admin.request('POST', '/ebay/account/server/id/1', {'ftphost': '203.0.113.20', 'ftpport': '22', 'ftpusername': 'seller', 'password': '', 'remove': '1'})
    calls()
    status, _, page = admin.follow(location)
    check(account('ftpcredential') == 'NULL' and 'Passwort fehlt' in page and 'Gespeichertes Passwort entfernen' not in page, 'Password not removed')
    # First setup of an account without server: one save shows the key to confirm.
    status, _, page = admin.request('GET', '/ebay/account/view/id/3')
    check('Bitte zuerst Server' in page and 'Serverschlüssel abrufen' not in page and 'Nicht eingerichtet' in page, 'Empty account setup page')
    status, location, _ = admin.request('POST', '/ebay/account/server/id/3', {'ftphost': '203.0.113.30', 'ftpport': '', 'ftpusername': 'fresh', 'password': FIRST})
    status, _, page = admin.follow(location)
    check(account('ftpport', 3) == '22' and server_fingerprint in page and calls() == [['connect', '203.0.113.30', 22], ['hostkey'], ['disconnect']], 'First setup did not show the server key')
    # Private networks are refused unless the installation allows them.
    status, location, _ = admin.request('POST', '/ebay/account/server/id/3', {'ftphost': '10.1.2.3', 'ftpport': '22', 'ftpusername': 'fresh', 'password': FIRST})
    status, _, page = admin.follow(location)
    check('nicht erlaubten Netz' in messages(page) and calls() == [], 'Private network contacted: ' + messages(page))
    admin.request('POST', '/ebay/account/server/id/3', {'ftphost': '203.0.113.30', 'ftpport': '22', 'ftpusername': 'fresh', 'password': FIRST})
    check(len(calls()) == 3, 'Key retrieval after returning to the public server')
    (site / 'files/ebay/1/0/1/product-fresh-seller.zip').write_bytes(b'synthetic archive')

    # No secret in pages, logs or sessions; the foreign account is unchanged.
    check(account('ftptoken', 2) == 'foreign-plain-secret' and account('ftpcredential', 2) == 'NULL', 'Foreign account changed')
    collected = '\n'.join(pages)
    for value in secrets:
        check(value not in collected, 'Secret in a page')
    logs = ''.join(path.read_text(errors='replace') for path in [php_log, work / 'error.log', site / 'logs/ebay-1.log'] if path.exists())
    logs += ''.join(path.read_text(errors='replace') for path in (site / 'session').glob('*'))
    for value in secrets | {sealed}:
        check(value not in logs, 'Secret in a log or session file')
    check('Upload for account 1' in (site / 'logs/ebay-1.log').read_text(), 'Upload results not logged')

    # Browser: pages, focus order and layout at 1280 and 390 px.
    def section_browser():
        global browser_status
        if not shutil.which('chromedriver'):
            return
        spec = importlib.util.spec_from_file_location('ebay_browser', root / 'tests/site/accessibility-http.py')
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        driver = module.WebDriver()
        base = f'http://localhost:{port}'

        def shot(name):
            if SHOTS:
                Path(SHOTS).mkdir(parents=True, exist_ok=True)
                Path(SHOTS, name + '.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))

        try:
            driver.navigate(base + '/users/user/login')
            driver.execute("document.querySelector('[name=username]').value = 'ebay-admin'; document.querySelector('[name=password]').value = arguments[0]; window.dwSubmitted = true;", [PASSWORD])
            driver.click('#user button[type=submit]')
            driver.wait("return !window.dwSubmitted && document.readyState === 'complete'", 10)
            # Account 1 without password on a new server; account 3 with a fetched but unconfirmed key.
            for width in [1280, 390]:
                driver.emulate_viewport(width)
                driver.navigate(base + '/ebay/account')
                check(sorted(driver.execute("return [...document.querySelectorAll('td.uploadserver .dw-badge')].map(b => b.textContent.trim())")) == ['Passwort fehlt', 'Server nicht bestätigt'],
                      'Badges in the account list')
                # The account and overview tables were already wider than small screens before this column (existing list layout).
                shot(f'ebay-accounts-{width}')
                driver.navigate(base + '/ebay/account/view/id/3')
                present(server_key)
                driver.execute("document.querySelector('form[action$=\"/hostkey/id/3\"] [name=step][value=fetch]').form.submit()")
                driver.wait("return document.readyState === 'complete' && /Diesem Schlüssel vertrauen|Trust this key/.test(document.body.innerText)", 10)
                calls()
                check(driver.execute('return document.documentElement.scrollWidth <= innerWidth + 1'), f'Setup page overflows at {width} px: ' + json.dumps(driver.execute(
                    "return [document.documentElement.scrollWidth, [...document.querySelectorAll('body *')].filter(e => e.getBoundingClientRect().right > innerWidth + 1).slice(0, 12).map(e => e.tagName + '.' + e.className + ':' + Math.round(e.getBoundingClientRect().right))]")))
                check(driver.execute("var p = document.getElementById('ebay-password'); return p.type === 'password' && p.value === '' && document.querySelector('label[for=ebay-password]') !== null"), 'Password field state')
                check(driver.execute("return getComputedStyle(document.querySelector('.dw-badge')).display !== 'none' && document.querySelector('code').textContent.includes(arguments[0])", [server_fingerprint]), 'Fingerprint not visible')
                shot(f'ebay-setup-confirm-{width}')
                driver.navigate(base + '/ebay/index')
                shot(f'ebay-overview-{width}')
            # Confirming in the browser (CSRF token added to the native form).
            driver.emulate_viewport(1280)
            driver.navigate(base + '/ebay/account/view/id/3')
            driver.click("form[action$='/hostkey/id/3'] button.dw-btn--primary")
            driver.wait("var m = document.getElementById('messages'); return document.readyState === 'complete' && !!m && /Serverschlüssel bestätigt/.test(m.innerText)", 10)
            check(account('ftphostkey', 3).endswith(server_fingerprint), 'Browser confirmation not stored')
            shot('ebay-setup-ready-1280')
            driver.navigate(base + '/ebay/index')
            driver.click("a[href='/ebay/index/upload/accountid/3']")
            driver.wait("var m = document.getElementById('messages'); return document.readyState === 'complete' && ['/ebay', '/ebay/', '/ebay/index'].includes(location.pathname) && !!m", 10)
            check(len(calls()) == 5 and account('uploaded', 3) != 'NULL' and re.search('hochgeladen|uploaded', driver.execute('return document.getElementById("messages").innerText'), re.I), 'Upload from the browser')
            shot('ebay-overview-after-upload-1280')
            browser_status = 'checked in Chromium'
        finally:
            driver.close()

    section_browser()
    print(f'PASS: {checks} eBay upload server checks: administrator setup, write-only password, key confirmation and change, CSRF, tenant isolation, '
          f'upload with key check, no secrets in pages, logs or sessions; browser {browser_status}')
finally:
    if server is not None:
        os.killpg(server.pid, 15)
        server.wait(timeout=20)
    if database is not None:
        database.terminate()
        database.wait(timeout=20)
    shutil.rmtree(work)
