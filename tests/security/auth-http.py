#!/usr/bin/env python3
"""Login, password and session security through isolated Apache, PHP and MariaDB: login CSRF, uniform failures, login
targets, legacy hashes and safe rehashing, attempt limits across addresses and parallel requests, password changes by users
and administrators, session fixation, logout, server-side session limits and remember-me, and what is logged. DEWAWI_AUTH_REPORT=1 runs every section and lists all failures instead of stopping."""
import base64
import concurrent.futures
import grp
import hashlib
import html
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
import statistics
import subprocess
import tempfile
import time
import traceback
from urllib.parse import urlencode

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
apache = shutil.which('apache2')
if not apache:
    raise SystemExit('Apache is required for this HTTP regression test')
PASSWORD = 'isolated-auth-test-only'
DATABASE = 'dewawi_auth_test'
REPORT = os.environ.get('DEWAWI_AUTH_REPORT') == '1'
# Optional directory for screenshots of the browser checks.
SHOTS = os.environ.get('DEWAWI_AUTH_SHOTS')
browser_status = 'NOT checked (chromedriver unavailable)'
user_browser_status = 'NOT checked (chromedriver unavailable)'
TEXTS = {
    'failed': ('Benutzername oder Passwort ungültig.', 'Invalid username or password.'),
    'expired': ('Die Anmeldeseite war zu lange geöffnet.', 'The login page was open for too long.'),
    'limited': ('Zu viele fehlgeschlagene Anmeldeversuche.', 'Too many failed login attempts.'),
    'invalid': ('Bitte überprüfen Sie Ihre Eingaben.', 'Please check your entries.'),
    'session_expired': ('Ihre Sitzung ist abgelaufen.', 'Your session has expired.'),
    'password_changed': ('Das Passwort Ihres Kontos wurde geändert.', 'The password of your account was changed.'),
}
LEGACY = hashlib.md5(PASSWORD.encode()).hexdigest()
MAGIC = hashlib.md5(b'240610708').hexdigest()
checks = 0
# Synthetic secrets of this run; none of them may appear in a log.
secrets = {PASSWORD}


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


def php(script, *args):
    return subprocess.run(['php', '-r', script, '--', *args], check=True, capture_output=True, text=True).stdout


def hashed(value, cost=None):
    return php("echo password_hash($argv[1], PASSWORD_BCRYPT, $argv[2] ? ['cost' => (int)$argv[2]] : []);", value, str(cost or ''))


def verifies(value, stored):
    return php("echo password_verify($argv[1], $argv[2]) ? (password_needs_rehash($argv[2], PASSWORD_DEFAULT) ? 'old' : 'yes') : 'no';", value, stored) == 'yes'


work = Path(tempfile.mkdtemp(prefix='dewawi-auth-http-'))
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

    # Synthetic tenant 1: administrator, clerk, a legacy MD5 account, deactivated and deleted accounts, an account
    # whose legacy hash is a "magic" 0e number, and one with a bcrypt hash of a lower cost than the current default.
    modern = hashed(PASSWORD)
    USERS = {
        1: ('auth-admin', modern, 1, 1, 0),
        2: ('auth-clerk', modern, 0, 1, 0),
        3: ('auth-legacy', LEGACY, 0, 1, 0),
        4: ('auth-inactive', modern, 0, 0, 0),
        5: ('auth-deleted', modern, 0, 1, 1),
        6: ('auth-magic', MAGIC, 0, 1, 0),
        7: ('auth-cheap', hashed(PASSWORD, 4), 0, 1, 0),
        # The administrator password of earlier installations, as stored by data.sql.
        8: ('auth-default', hashlib.md5(b'admin').hexdigest(), 0, 1, 0),
    }
    sql('DELETE FROM user; ' + ' '.join(
        f"INSERT INTO user (id, username, password, name, email, admin, systemoperator, clientid, activated, deleted) VALUES ({uid}, '{name}', '', "
        f"'{name.replace('-', ' ').title()}', '{name[5:]}@example.invalid', {admin}, {admin}, 1, 1, 0);" for uid, (name, _, admin, _, _) in USERS.items()))
    sql(' '.join(f"""INSERT INTO permission (id, userid, clientid, `default`, contacts, deleted) VALUES ({100 + uid}, {uid}, 1, '{{"index":["view"]}}', '{{"contact":["view","edit"]}}', 0);"""
                 for uid in USERS if uid > 1))
    sql("INSERT INTO contact (id, contactid, catid, name1, clientid, deleted) VALUES (1, 1001, 0, 'Auth Contact', 1, 0)")

    def reset_users():
        sql(' '.join(f"UPDATE user SET password = '{stored}', activated = {active}, deleted = {deleted}, modified = '2020-01-02 03:04:05', modifiedby = 0, "
                     f"locked = 0, lockedtime = NULL WHERE id = {uid};" for uid, (_, stored, _, active, deleted) in USERS.items()))

    def stored(uid):
        return sql(f'SELECT password FROM user WHERE id = {uid}')

    def modified(uid):
        return sql(f"SELECT CONCAT(IFNULL(modified, ''), '/', modifiedby) FROM user WHERE id = {uid}")

    site = work / 'site'
    for folder in ['cache', 'session', 'logs', 'files', 'media', 'configs']:
        (site / folder).mkdir(parents=True)
    for name in ['application', 'library', 'languages', 'templates', 'js', 'css', 'images']:
        (site / name).symlink_to(root / name, target_is_directory=True)
    for name in ['application.ini', 'version.php']:
        (site / 'configs' / name).symlink_to(root / 'configs' / name)
    shutil.copy(root / 'index.php', site / 'index.php')
    shutil.copy(root / '.htaccess', site / '.htaccess')
    (site / 'configs/database.ini').write_text('[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\nresources.db.params.username = root\n'
                                               f'resources.db.params.password = ""\nresources.db.params.dbname = {DATABASE}\nresources.db.params.charset = utf8mb4\n')
    throttle_state = site / 'cache/login-rate/state.json'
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
StartServers 8
MinSpareServers 8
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
    # A variable of the server's environment that the server information never shows (section_operator()).
    server = subprocess.Popen([apache, '-f', str(work / 'apache.conf'), '-DFOREGROUND'], stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, start_new_session=True,
                              env=dict(os.environ, DEWAWI_PROBE_ENVIRONMENT='probe-environment-value-6630'))
    for _ in range(100):
        if server.poll() is not None:
            raise SystemExit(server.communicate()[1].decode())
        try:
            with socket.create_connection(('127.0.0.1', port), timeout=0.1):
                break
        except OSError:
            time.sleep(0.05)

    class Browser:
        """One browser with its own cookies, connecting from its own loopback address."""
        def __init__(self, source='127.0.0.1'):
            self.cookies = {}
            self.csrf = None
            self.source = source

        def request(self, method, path, fields=None, ajax=False, csrf=True, headers=None, agent='DEWAWI isolated auth test'):
            sent = {'Host': 'localhost', 'User-Agent': agent if isinstance(agent, bytes) else agent.encode(), **(headers or {})}
            if self.cookies:
                sent['Cookie'] = '; '.join(f'{name}={value}' for name, value in self.cookies.items())
            if ajax:
                sent['X-Requested-With'] = 'XMLHttpRequest'
            if csrf and self.csrf:
                sent['X-DEWAWI-CSRF'] = self.csrf
            body = None
            if method == 'POST':
                body = urlencode(fields or {}, doseq=True)
                sent['Content-Type'] = 'application/x-www-form-urlencoded'
            connection = http.client.HTTPConnection('127.0.0.1', port, timeout=60, source_address=(self.source, 0))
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
                        secrets.add(content)
            token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', payload)
            if token:
                self.csrf = token.group(1)
                secrets.add(self.csrf)
            check(response.status != 500, f'Application error for {method} {path}: {payload[:300]} {php_log.read_text()[-2000:] if php_log.exists() else ""}')
            return response.status, response.getheader('Location') or '', payload, response

    def shows(page, key):
        return any(text in page for text in TEXTS[key])

    def login_form(browser, path='/users/user/login'):
        status, _, page, _ = browser.request('GET', path)
        check(status == 200 and 'autocomplete="username"' in page and 'autocomplete="current-password"' in page, f'Login form unavailable: {path} {status}')
        token = re.search(r'name="_csrf" value="([a-f0-9]{64})"', page)
        if token:
            secrets.add(token.group(1))
        return token.group(1) if token else ''

    def submit(browser, username, password, token, path='/users/user/login', headers=None, agent='DEWAWI isolated auth test', remember=False):
        fields = {'username': username, 'password': password, 'stayLoggedIn': '1' if remember else '0'}
        if token is not None:
            fields['_csrf'] = token
        return browser.request('POST', path, fields, headers=headers, agent=agent)

    def attempt(username, password, source='127.0.0.1', path='/users/user/login', headers=None, agent='DEWAWI isolated auth test'):
        browser = Browser(source)
        status, location, page, response = submit(browser, username, password, login_form(browser, path), path, headers, agent)
        return browser, status, location, page, response

    def authenticated(browser):
        return browser.request('GET', '/contacts/contact/index')[0] == 200

    def login(username, password=PASSWORD, source='127.0.0.1'):
        browser, status, location, page, _ = attempt(username, password, source)
        check(status == 302 and '/users/user/login' not in location, f'Login failed for {username} from {source}: {status} {location} {re.findall(r"<li[^>]*>(.*?)</li>", page)}')
        check(authenticated(browser) and browser.csrf, f'Authenticated page or CSRF token unavailable for {username}')
        return browser

    def failed(username, password, source='127.0.0.1', note=''):
        browser, status, location, page, _ = attempt(username, password, source)
        check(status == 200 and not location and shows(page, 'failed'), f'Login did not fail as expected {note}: {username} {status} {location}')
        return browser, page

    def limited(username, password, source='127.0.0.1', headers=None, note=''):
        browser, status, location, page, response = attempt(username, password, source, headers=headers)
        wait = int(response.getheader('Retry-After') or 0)
        check(status == 429 and 0 < wait <= 900 and not location and shows(page, 'limited'), f'Login was not limited {note}: {username} from {source}: {status} {location} {wait}')
        check(not authenticated(browser), f'Limited login created a session {note}: {username}')
        return wait

    def reset_throttle():
        throttle_state.unlink(missing_ok=True)

    def age_throttle(seconds):
        # Moves every stored attempt back in time instead of waiting for it.
        state = json.loads(throttle_state.read_text())
        for entry in state['entries'].values():
            entry['last'] -= seconds
        throttle_state.write_text(json.dumps(state))

    def change(browser, actual, new, confirm=None, csrf=True):
        status, _, page, _ = browser.request('POST', '/users/user/password', {'passwordactual': actual, 'passwordnew': new,
                                             'passwordconfirm': new if confirm is None else confirm}, ajax=True, csrf=csrf)
        secrets.update(value for value in (actual, new) if len(value) >= 12)
        return status, json.loads(page) if status == 200 else page

    def section_login_csrf():
        browser = Browser()
        token = login_form(browser)
        check(token, 'Login form has no request token')
        for value in [None, '', 'x', token.upper(), token + '0', token[:-1]]:
            status, location, page, _ = submit(browser, 'auth-clerk', PASSWORD, value)
            check(status == 200 and not location and shows(page, 'expired'), f'Login without its page token was accepted: {value!r} {status} {location}')
            check(PASSWORD not in page and 'value="auth-clerk"' in page, 'Login page after an expired token lost the login name or showed the password')
            check(not authenticated(browser), 'Login without its page token created a session')
        status, location, page, _ = browser.request('POST', '/users/user/login', {'_csrf[]': token, 'username': 'auth-clerk', 'password': PASSWORD})
        check(status == 200 and not location and shows(page, 'expired') and not authenticated(browser), 'Login with an array token was accepted')
        # The token of another guest session, also when posted without any session as from another site.
        other = Browser()
        foreign = login_form(other)
        for target in [browser, Browser()]:
            status, location, page, _ = submit(target, 'auth-clerk', PASSWORD, foreign)
            check(status == 200 and not location and shows(page, 'expired') and not authenticated(target), 'Login with the token of another session was accepted')
        # The token outlives a failed attempt and ends with the login.
        status, location, page, _ = submit(browser, 'auth-clerk', 'wrong-password-csrf', token)
        check(status == 200 and shows(page, 'failed'), 'Failed login with a valid token did not fail normally')
        status, location, _, _ = submit(browser, 'auth-clerk', PASSWORD, token)
        check(status == 302 and authenticated(browser), 'Login with the page token failed after an earlier failed attempt')
        check(browser.request('POST', '/users/user/logout', {})[0] == 302 and not authenticated(browser), 'Logout failed')
        status, location, page, _ = submit(browser, 'auth-clerk', PASSWORD, token)
        check(status == 200 and shows(page, 'expired') and not authenticated(browser), 'A used login token was accepted again')
        status, location, _, _ = submit(other, 'auth-clerk', PASSWORD, foreign)
        check(status == 302 and authenticated(other), 'The other session lost its own login token')

    def section_uniform_failures():
        cases = [('auth-unknown', 'unknown-password-1'), ('nobody@example.invalid', 'unknown-password-1'), ('auth-inactive', PASSWORD),
                 ('inactive@example.invalid', PASSWORD), ('auth-deleted', PASSWORD), ('deleted@example.invalid', PASSWORD),
                 ('auth-clerk', 'wrong-password-1'), ('clerk@example.invalid', 'wrong-password-1'), ('auth-legacy', 'wrong-password-1')]
        pages = {}
        for name, password in cases:
            secrets.add(password)
            browser, page = failed(name, password, note='for uniform answers')
            check(not authenticated(browser) and password not in page, f'Failed login for {name} created a session or showed the password')
            pages[name] = re.sub(r'[a-f0-9]{64}', '', page).replace('value="' + html.escape(name) + '"', 'value=""')
        variants = {page: name for name, page in pages.items()}
        check(len(variants) == 1, 'Failed logins differ between unknown, deactivated, deleted and existing accounts: ' + ', '.join(variants.values()))
        # Unknown and deactivated accounts take the same password hashing time as a wrong password.
        reset_throttle()
        samples = {name: [] for name in ['auth-unknown', 'auth-inactive', 'auth-deleted', 'auth-clerk']}
        for round_number in range(7):
            for name, values in samples.items():
                browser = Browser(f'127.0.3.{round_number + 1}')
                token = login_form(browser)
                start = time.perf_counter()
                submit(browser, name, 'timing-password-1', token)
                values.append(time.perf_counter() - start)
        medians = {name: statistics.median(values) for name, values in samples.items()}
        check(all(medians[name] > 0.5 * medians['auth-clerk'] for name in medians), 'Accounts are distinguishable by response time: '
              + ', '.join(f'{name} {value * 1000:.0f} ms' for name, value in medians.items()))

    def section_login_targets():
        _, status, start, _, _ = attempt('auth-clerk', PASSWORD)
        check(status == 302 and start and 'users/user' not in start, 'Login without a target did not lead to the start page: ' + start)
        # The page a guest asked for is opened after the login.
        guest = Browser()
        status, location, _, _ = guest.request('GET', '/contacts/contact/edit/id/1')
        check(status == 302 and location.endswith('/users/user/login/url/contacts%7Ccontact%7Cedit%7C1'), 'Guest login redirect changed: ' + location)
        path = '/users/user/login/url/contacts%7Ccontact%7Cedit%7C1'
        status, location, _, _ = submit(guest, 'auth-clerk', PASSWORD, login_form(guest, path), path)
        check(status == 302 and location.endswith('/contacts/contact/edit/id/1'), 'Login did not open the requested page: ' + location)
        _, status, location, _, _ = attempt('auth-clerk', PASSWORD, path='/users/user/login/url/contacts%7Ccontact%7Cindex')
        check(status == 302 and re.search(r'/contacts/contact(?:/index)?$', location), 'Login did not open the requested list: ' + location)
        for target in ['/url/users%7Cuser%7Clogout', '/url/users%7Cuser%7Clogin', '/url/users%7Cuser%7Csession', '/url/Contacts%7Ccontact%7Cindex',
                       '/url/contacts%7Ccontact%7Cedit%7C1x', '/url/contacts%7Ccontact%7Cedit%7C0', '/url/contacts%7Ccontact', '/url/contacts%7Ccontact%7Cedit%7C1%7C2',
                       '/url/contacts%7Ccontact%7Cedit%7C-1', '/url/contacts%7Cco_ntact%7Cindex', '/url/contacts%7Ccontact%7Cindex%7C%7C',
                       '?url=%2F%2Fevil.example%7Cx%7Cy', '?url=https%3A%2F%2Fevil.example%2F%7Cx%7Cy', '?url=contacts%7Ccontact%7Cindex%0d%0aX-Injected%3A+1']:
            browser, status, location, _, response = attempt('auth-clerk', PASSWORD, path='/users/user/login' + target)
            check(status == 302 and location == start and response.getheader('X-Injected') is None, f'Unsafe login target was followed: {target} -> {location}')
            check(authenticated(browser), 'Login with an unsafe target did not keep the session: ' + target)

    def section_hashes():
        before = modified(3)
        failed('auth-legacy', 'wrong-password-2', note='for a legacy hash')
        check(stored(3) == LEGACY, 'Failed login changed a legacy hash')
        login('auth-legacy')
        check(stored(3).startswith('$2y$') and verifies(PASSWORD, stored(3)) and modified(3) == before, 'Legacy MD5 hash was not replaced safely at login')
        login('auth-legacy')
        # PHP compares numeric strings such as "0e…" numerically; these passwords share no MD5 with the stored one.
        for number, value in enumerate(['QNKCDZO', 'aabg7XSs', '0', '0e1', MAGIC, MAGIC.upper()]):
            failed('auth-magic', value, source=f'127.0.4.{number + 1}', note='for a magic MD5 hash')
        check(stored(6) == MAGIC, 'Rejected magic hash login changed the stored hash')
        login('auth-magic', '240610708')
        check(verifies('240610708', stored(6)), 'Legacy login with a numeric MD5 was not rehashed')
        before = modified(7)
        login('auth-cheap')
        check(verifies(PASSWORD, stored(7)) and modified(7) == before, 'Outdated bcrypt cost was not rehashed at login, or the rehash changed the modification fields')
        # A rehash or change based on an outdated hash does not overwrite a password changed in the meantime.
        script = work / 'replace-password.php'
        script.write_text('''<?php
[, $root, $socket, $name] = $argv;
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function ($class) { if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path; });
require_once $root . '/application/modules/users/models/DbTable/User.php';
$db = Zend_Db::factory('Pdo_Mysql', ['unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => $name, 'charset' => 'utf8mb4']);
Zend_Db_Table_Abstract::setDefaultAdapter($db);
$table = new Users_Model_DbTable_User();
$current = $db->fetchOne('SELECT password FROM user WHERE id = 2');
$elsewhere = password_hash('changed-elsewhere-1', PASSWORD_DEFAULT);
$db->update('user', ['password' => $elsewhere, 'modifiedby' => 1], 'id = 2');
$stale = $table->replacePassword(2, $current, password_hash('stale-rehash-1', PASSWORD_DEFAULT));
$kept = $db->fetchOne('SELECT password FROM user WHERE id = 2') === $elsewhere;
$fresh = $table->replacePassword(2, $elsewhere, password_hash('fresh-change-1', PASSWORD_DEFAULT), 2);
echo json_encode(['stale' => $stale, 'kept' => $kept, 'fresh' => $fresh, 'by' => $db->fetchOne('SELECT modifiedby FROM user WHERE id = 2')]);
''')
        result = subprocess.run(['php', str(script), str(root), sock, DATABASE], capture_output=True, text=True)
        check(result.returncode == 0 and json.loads(result.stdout) == {'stale': False, 'kept': True, 'fresh': True, 'by': '2'},
              'Password replacement is not conditional on the current hash: ' + (result.stdout + result.stderr)[:500])
        check(verifies('fresh-change-1', stored(2)), 'Conditional password replacement stored the wrong hash')

    def section_throttle():
        for number in range(5):
            failed('auth-clerk', f'wrong-throttle-{number}', note=f'before the limit ({number + 1})')
        wait = limited('auth-clerk', PASSWORD, note='after five failures, even with the right password')
        check(wait <= 30, f'First waiting time too long: {wait}')
        # Forwarding headers come from the client and do not change the address.
        for headers in [{'X-Forwarded-For': '203.0.113.7'}, {'X-Real-IP': '203.0.113.7'}, {'Forwarded': 'for=203.0.113.7'}, {'Client-IP': '203.0.113.7'}]:
            limited('auth-clerk', PASSWORD, headers=headers, note='with a forwarding header ' + next(iter(headers)))
        # The restriction concerns this account from this address only.
        login('auth-clerk', source='127.0.0.2')
        login('auth-admin')
        # It ends after its waiting time; a further failure then doubles it.
        age_throttle(31)
        failed('auth-clerk', 'wrong-throttle-5', note='after the waiting time')
        wait = limited('auth-clerk', PASSWORD, note='after another failure')
        check(30 < wait <= 60, f'Second waiting time is not doubled: {wait}')
        age_throttle(61)
        login('auth-clerk')
        # Parallel requests of different sessions cannot exceed the limit.
        reset_throttle()
        browsers = [Browser() for _ in range(20)]
        tokens = [login_form(browser) for browser in browsers]
        with concurrent.futures.ThreadPoolExecutor(20) as executor:
            statuses = list(executor.map(lambda item: submit(item[0], 'auth-admin', 'wrong-parallel-1', item[1])[0], zip(browsers, tokens)))
        check(statuses.count(200) == 5 and statuses.count(429) == 15, f'Parallel failed logins exceeded the limit: {sorted(statuses)}')
        # Failures from many addresses restrict the account for unknown addresses for a limited time, but not where its user logged in before.
        reset_throttle()
        login('auth-admin', source='127.0.0.2')
        statuses = [attempt('auth-admin', f'distributed-guess-{number}', source=f'127.0.6.{number + 1}')[1] for number in range(25)]
        check(statuses == [200] * 20 + [429] * 5, f'Distributed guessing was not limited per account: {statuses}')
        wait = limited('auth-admin', PASSWORD, source='127.0.7.1', note='from a new address after distributed guessing')
        check(wait <= 30, f'Account restriction too long: {wait}')
        login('auth-admin', source='127.0.0.2')
        age_throttle(31)
        login('auth-admin', source='127.0.7.1')
        # Many failures from one shared address do not lock out users who logged in there before, nor other addresses.
        reset_throttle()
        login('auth-clerk', source='127.0.0.3')
        for number in range(50):
            failed(f'auth-unknown-{number}', 'shared-address-guess', source='127.0.0.3', note='before the address limit')
        limited('auth-unknown-50', 'shared-address-guess', source='127.0.0.3', note='after 50 failures from one address')
        limited('auth-admin', PASSWORD, source='127.0.0.3', note='for an account new to a restricted address')
        login('auth-clerk', source='127.0.0.3')
        login('auth-admin', source='127.0.0.4')
        # Without a usable storage no password is checked; the page says so and the log names the cause.
        throttle_state.parent.chmod(0o500)
        throttle_state.chmod(0o400)
        try:
            browser, status, _, page, _ = attempt('auth-clerk', PASSWORD, source='127.0.0.5')
            check(status == 503 and ('Anmeldung ist vorübergehend nicht möglich' in page or 'Login is temporarily unavailable' in page) and not authenticated(browser),
                  f'Unusable login rate storage did not refuse the login clearly: {status}')
            check('cache/login-rate must be writable' in php_log.read_text(errors='replace'), 'Unusable login rate storage not logged')
        finally:
            throttle_state.parent.chmod(0o700)
            throttle_state.chmod(0o600)
        login('auth-clerk', source='127.0.0.5')
        # The state stays in a private directory and holds no login names or addresses.
        state = throttle_state.read_text()
        check(throttle_state.parent.stat().st_mode & 0o777 == 0o700, 'Login rate directory is not private')
        check(not re.search(r'auth-|example\.invalid|127\.0\.', state) and len(json.loads(state)['entries']) < 200, 'Login rate state holds plain identities or too many entries')
        status, _, page, _ = Browser().request('GET', '/cache/login-rate/state.json')
        check(status != 200 or '"entries"' not in page, 'Login rate state is readable over HTTP')

    def section_password_change():
        browser = login('auth-clerk')
        status, _, page, _ = browser.request('GET', '/users/user/password')
        check(status == 200 and page.count('autocomplete="new-password"') == 2 and 'autocomplete="current-password"' in page and 'onpaste' not in page,
              'Password page does not support password managers')
        original = stored(2)
        for new, key in [('kurz', 'MESSAGES_PASSWORD_TOO_SHORT'), ('sieben7', 'MESSAGES_PASSWORD_TOO_SHORT'), ('Vierzehn Zeich', 'MESSAGES_PASSWORD_TOO_SHORT'),
                         ('x' * 1025, 'MESSAGES_PASSWORD_TOO_LONG'), ('Passwort1234567', 'MESSAGES_PASSWORD_COMMON'), ('123456789012345', 'MESSAGES_PASSWORD_COMMON'),
                         ('qwertzuiopasdfgh', 'MESSAGES_PASSWORD_COMMON'), ('clerkclerkclerk', 'MESSAGES_PASSWORD_COMMON'),
                         ('clerk@example.invalid', 'MESSAGES_PASSWORD_PERSONAL'), ('CLERK@EXAMPLE.INVALID', 'MESSAGES_PASSWORD_PERSONAL')]:
            status, result = change(browser, PASSWORD, new)
            check(status == 200 and result == {'saved': False, 'message': key}, f'Weak new password not rejected with {key}: {new[:20]} {result}')
        status, result = change(browser, PASSWORD, 'Ein langes neues Passwort 1', 'Ein anderes neues Passwort 1')
        check(status == 200 and result.get('saved') is not True and shows(result.get('message', ''), 'invalid'), f'Unconfirmed new password not rejected: {result}')
        status, result = change(browser, 'wrong-actual-password', 'Ein langes neues Passwort 1')
        check(status == 200 and result == {'saved': False, 'message': 'MESSAGES_PASSWORD_ACTUAL_INVALID'}, f'Wrong current password not reported: {result}')
        status, _ = change(browser, PASSWORD, 'Ein langes neues Passwort 1', csrf=False)
        check(status == 403, 'Password change without CSRF token was not rejected')
        check(stored(2) == original, 'A rejected password change stored a password')
        # Long passphrases are taken exactly, with spaces and any characters.
        new = '  Grüne Wiese über dem Fluss – 2026  '
        status, result = change(browser, PASSWORD, new)
        check(status == 200 and result == {'saved': True}, f'Valid password change failed: {result}')
        check(verifies(new, stored(2)) and not verifies(new.strip(), stored(2)) and modified(2).endswith('/2'), 'Changed password not stored exactly')
        failed('auth-clerk', PASSWORD, note='with the old password')
        login('auth-clerk', new)
        # A passphrase longer than 72 bytes counts completely, not only its first 72 bytes as with plain bcrypt.
        browser = login('auth-clerk', new)
        long = 'Über den Wolken muss die Freiheit wohl grenzenlos sein – Reinhard Mey 1974'
        secrets.add(long)
        status, result = change(browser, new, long)
        check(len(long.encode()) > 72 and result == {'saved': True} and stored(2).startswith('$dewawi-sha384$$2y$'), f'Long passphrase not accepted or its format not marked: {result}')
        failed('auth-clerk', long.encode()[:72].decode(errors='ignore') + 'Andere Fortsetzung', note='with only the first 72 bytes of the passphrase')
        failed('auth-clerk', long[:-4] + '1975', note='with another ending of the passphrase')
        browser = login('auth-clerk', long)
        status, result = change(browser, long, new)
        check(result == {'saved': True}, f'Long passphrase not usable as current password: {result}')
        # Checking the current password is limited like a login.
        for number in range(5):
            status, result = change(browser, f'wrong-actual-{number}', 'Noch ein neues Passwort 2')
            check(result == {'saved': False, 'message': 'MESSAGES_PASSWORD_ACTUAL_INVALID'}, f'Wrong current password not reported: {result}')
        status, result = change(browser, new, 'Noch ein neues Passwort 2')
        check(result == {'saved': False, 'message': 'MESSAGES_PASSWORD_LIMITED'} and verifies(new, stored(2)), f'Guessing the current password was not limited: {result}')
        # Of several sessions changing the same password at once, exactly one change applies.
        reset_throttle()
        reset_users()
        sessions = [login('auth-clerk', source=f'127.0.5.{number + 1}') for number in range(5)]
        passwords = [f'Paralleles neues Passwort {number}' for number in range(5)]
        with concurrent.futures.ThreadPoolExecutor(5) as executor:
            results = list(executor.map(lambda item: change(item[0], PASSWORD, item[1]), zip(sessions, passwords)))
        saved = [password for password, (status, result) in zip(passwords, results) if result == {'saved': True}]
        others = [(status, result) for status, result in results if result != {'saved': True}]
        check(len(saved) == 1 and verifies(saved[0], stored(2)), f'Concurrent password changes did not apply exactly one: {results}')
        # The other sessions either lost the race or had already ended because of the change.
        check(all(status == 401 or result.get('message') in ('MESSAGES_SAVE_FAILED', 'MESSAGES_PASSWORD_ACTUAL_INVALID') for status, result in others),
              f'Concurrent password change reported success wrongly: {results}')

    def section_admin_password():
        admin = login('auth-admin')
        original = stored(2)
        status, _, page, _ = admin.request('GET', '/admin/user/edit/id/2')
        check(status == 200 and original not in page, 'Administrator user page unavailable or shows the password hash')

        def save(value):
            status, _, page, _ = admin.request('POST', '/admin/user/edit/id/2', {'password': value}, ajax=True)
            check(status == 200, f'Administrator password save failed with HTTP {status}')
            return json.loads(page)

        for value, key in [('kurz', 'MESSAGES_PASSWORD_TOO_SHORT'), ('x' * 1025, 'MESSAGES_PASSWORD_TOO_LONG'), ('passwortpasswort', 'MESSAGES_PASSWORD_COMMON'),
                           ('admin', 'MESSAGES_PASSWORD_TOO_SHORT'), ('administrator', 'MESSAGES_PASSWORD_TOO_SHORT'), ('administrator123', 'MESSAGES_PASSWORD_COMMON'),
                           ('Auth-Clerk', 'MESSAGES_PASSWORD_TOO_SHORT'), ('CLERK@example.invalid', 'MESSAGES_PASSWORD_PERSONAL')]:
            result = save(value)
            check(result == {'ok': False, 'message': key}, f'Administrator could set a weak password without {key}: {result}')
        check(stored(2) == original, 'A rejected administrator password change stored a password')
        result = save('')
        check(result.get('ok') is not False and stored(2) == original, f'An empty password field changed the password: {result}')
        new = ' Vom Admin gesetzt 2026 '
        secrets.add(new)
        result = save(new)
        check(result.get('ok') is not False and verifies(new, stored(2)), f'Administrator could not set a valid password exactly: {result}')
        check('$2y$' not in json.dumps(result), 'The saved password hash was sent back to the page')
        login('auth-clerk', new)

    def client_options(page):
        found = re.search(r'<select[^>]*name="clientid"[^>]*>(.*?)</select>', page, re.S)
        return found and [(value, label, bool(selected)) for value, selected, label in re.findall(r'<option value="([^"]*)"( selected="selected"| selected)?[^>]*>([^<]*)</option>', found.group(1))]

    def user_form(page):
        # The fields the user form posts on a full save, as the page renders them (the checkbox sends its hidden 0 and, if ticked, 1).
        form = re.search(r'<form id="user-overview-form".*?</form>', page, re.S).group(0)
        fields = {}
        for tag in re.findall(r'<input\b[^>]*>', form):
            name, value = re.search(r'name="([^"]+)"', tag), re.search(r'value="([^"]*)"', tag)
            if name and ('type="checkbox"' not in tag or ' checked' in tag):
                fields.setdefault(name.group(1), []).append(html.unescape(value.group(1)) if value else '')
        fields['clientid'] = [value for value, _, selected in client_options(page) if selected]
        return fields

    def section_user_admin():
        # Full and partial saves of accounts, the home tenant and its change, the header language and the edit lock.
        sql("INSERT IGNORE INTO client (id, company, country) VALUES (2, 'Zweites Unternehmen', 'DE'), (3, 'Geschlossenes Unternehmen', 'DE');"
            " UPDATE client SET deleted = 1 WHERE id = 3;"
            " INSERT IGNORE INTO language (id, code, name, ordering, clientid) VALUES (2, 'en_US', 'English', 2, 1)")
        home = sql('SELECT company FROM client WHERE id = 1')
        admin = login('auth-admin')

        def row(uid=2):
            return sql(f"SELECT CONCAT_WS('|', clientid, name, IFNULL(phone, ''), activated, locked, IFNULL(lockedtime, '-')) FROM user WHERE id = {uid}")

        def ajax(fields, uid=2, browser=None):
            status, _, page, _ = (browser or admin).request('POST', f'/admin/user/edit/id/{uid}', fields, ajax=True)
            check(status == 200, f'Partial save of {fields} answered HTTP {status}')
            return json.loads(page)

        def full(changes, uid=2):
            status, _, page, _ = admin.request('GET', f'/admin/user/edit/id/{uid}')
            check(status == 200, f'User page {uid} unavailable: {status}')
            fields = user_form(page)
            fields.update({name: value if isinstance(value, list) else [value] for name, value in changes.items()})
            return admin.request('POST', f'/admin/user/edit/id/{uid}', fields)

        def flash(path):
            status, _, page, _ = admin.request('GET', path)
            alerts = ' '.join(re.findall(r'<div class="dw-alert dw-alert--\w+".*?</ul>', page, re.S))
            return status, re.sub(r'\s+', ' ', html.unescape(' '.join(re.findall(r'<li>(.*?)</li>', alerts, re.S)))), page

        # The form offers the home tenant with the tenants this administrator may use, and no language field without storage.
        status, _, page, _ = admin.request('GET', '/admin/user/edit/id/2')
        check(status == 200 and 'name="language"' not in page.split('id="user-overview-form"', 1)[1].split('</form>', 1)[0], 'The user form still offers a language without storage')
        check(client_options(page) == [('1', home, True), ('2', 'Zweites Unternehmen', False)], f'Home tenant choices wrong: {client_options(page)}')
        # An administrator who is not the operator assigns its own tenant and its children only (migration 1.2.0/038).
        sql('UPDATE user SET systemoperator = 0 WHERE id = 1')
        status, _, tenant_page, _ = admin.request('GET', '/admin/user/edit/id/2')
        sql('UPDATE user SET systemoperator = 1 WHERE id = 1')
        check(status == 200 and client_options(tenant_page) == [('1', home, True)], f'Tenant administrator offered foreign home tenants: {status} {client_options(tenant_page)}')
        check('Heimatmandant' in page and 'Aktiv' in page, 'Home tenant or activation field without a label')
        check(re.search(r'<select[^>]*name="clientid"[^>]*id="clientid"|<select[^>]*id="clientid"[^>]*name="clientid"', page.split('id="user-overview-form"', 1)[1]) is None,
              'The home tenant field takes the id of the client switcher in the header')

        # Full save of an existing account; an empty password keeps the stored one.
        original = stored(2)
        status, location, _, _ = full({'name': 'Vollständig Gespeichert', 'phone': '+49 30 1', 'password': ''})
        check(status == 302 and location.endswith('/admin/user/edit/id/2'), f'Full save did not return to the account: {status} {location}')
        check(row().startswith('1|Vollständig Gespeichert|+49 30 1|1|') and stored(2) == original, f'Full save stored wrong values: {row()}')
        status, message, _ = flash('/admin/user/edit/id/2')
        check(status == 200 and 'Änderungen gespeichert' in message, f'Full save without its message: {message}')

        # The user name of another account (case ignored, as at login) is refused with a message; nothing is changed.
        for name in ['auth-admin', 'AUTH-Admin ']:
            check(ajax({'username': name}) == {'ok': False, 'message': 'MESSAGES_USER_USERNAME_TAKEN'} and sql('SELECT username FROM user WHERE id = 2') == 'auth-clerk',
                  f'User name of another account accepted: {name!r}')
        status, _, page, _ = full({'username': 'auth-legacy', 'name': 'Nicht Gespeichert'})
        check(status == 200 and 'Dieser Benutzername ist bereits vergeben' in html.unescape(page) and sql('SELECT CONCAT(username, name) FROM user WHERE id = 2') == 'auth-clerkVollständig Gespeichert',
              f'Full save with a taken user name: {status}')
        check(ajax({'username': 'auth-clerk'}).get('ok') is True, 'The account\'s own user name refused')
        # A name earlier data already has twice stays saveable unchanged.
        sql("UPDATE user SET username = 'auth-clerk' WHERE id = 6")
        check(ajax({'username': 'auth-clerk', 'name': 'Doppelt Gespeichert'}).get('ok') is True and row().startswith('1|Doppelt Gespeichert|'), 'An unchanged duplicate user name blocks saving')
        sql("UPDATE user SET username = 'auth-magic' WHERE id = 6; UPDATE user SET name = 'Vollständig Gespeichert' WHERE id = 2")
        # Two accounts changed to the same new user name at once (two administrators): the second save waits for the first
        # and is refused. The first is held open in a session of its own, so the order is certain.
        hold = subprocess.Popen(client + ['--unbuffered', DATABASE], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
        hold.stdin.write("BEGIN; UPDATE user SET username = 'auth-race' WHERE id = 6; SELECT 'held';\n")
        hold.stdin.flush()
        check(hold.stdout.readline().strip() == 'held', 'The concurrent change could not be held open')
        with concurrent.futures.ThreadPoolExecutor(1) as pool:
            pending = pool.submit(ajax, {'username': 'AUTH-race'})
            time.sleep(1.5)
            waited = not pending.done()
            hold.stdin.write('COMMIT;\n')
            hold.stdin.close()
            hold.wait(10)
            answer = pending.result(30)
        check(waited and answer == {'ok': False, 'message': 'MESSAGES_USER_USERNAME_TAKEN'} and sql("SELECT GROUP_CONCAT(id) FROM user WHERE username = 'auth-race'") == '6'
              and sql('SELECT username FROM user WHERE id = 2') == 'auth-clerk', f'Concurrent saves of the same user name: waited {waited}, {answer}')
        sql("UPDATE user SET username = 'auth-magic' WHERE id = 6")
        new = 'Vollständig gesetztes Passwort 1'
        secrets.add(new)
        status, location, _, _ = full({'password': new})
        check(status == 302 and verifies(new, stored(2)) and row().startswith('1|Vollständig Gespeichert|'), 'Full save did not set the password')
        # An administrator who sets their own password by a full save stays logged in.
        own = 'Eigenes Passwort vollständig 1'
        secrets.add(own)
        status, location, _, _ = full({'password': own}, uid=1)
        check(status == 302 and verifies(own, stored(1)) and authenticated(admin), 'Full save of the own password ended the administrator\'s session')
        sql(f"UPDATE user SET password = '{hashed(PASSWORD)}' WHERE id = 1")
        admin = login('auth-admin')

        # Partial saves change exactly the posted field.
        result = ajax({'phone': '+49 30 2'})
        check(result.get('ok') is True and result.get('values') == {'phone': '+49 30 2'} and row().startswith('1|Vollständig Gespeichert|+49 30 2|1|'), f'Partial save wrong: {result}')
        result = ajax({'password': ''})
        check(result.get('ok') is True and verifies(new, stored(2)), f'An empty password field changed the password: {result}')
        for value, active in [('0', '0'), ('1', '1')]:
            result = ajax({'activated': value})
            check(result.get('ok') is True and row().split('|')[3] == active, f'Activation {value} not saved: {result}')
            check(authenticated(login('auth-clerk', new)) if active == '1' else attempt('auth-clerk', new)[1] != 302, f'Login after activation {value} wrong')

        # A new account, then edited and activated with a password.
        status, location, _, _ = admin.request('POST', '/admin/user/add', {})
        created = int(re.search(r'/admin/user/edit/id/(\d+)$', location).group(1))
        check(status == 302 and sql(f'SELECT CONCAT(clientid, activated) FROM user WHERE id = {created}') == '10', f'New account not created inactive in this tenant: {location}')
        result = ajax({'username': 'auth-new', 'email': 'new@example.invalid'}, uid=created)
        check(result.get('ok') is True, f'New account could not be edited: {result}')
        status, location, _, _ = full({'name': 'Neues Konto', 'password': 'Neues Konto Passwort 1', 'activated': ['0', '1']}, uid=created)
        secrets.add('Neues Konto Passwort 1')
        check(status == 302 and authenticated(login('auth-new', 'Neues Konto Passwort 1')), 'New account not usable after its full save')

        # The home tenant kept: a normal save that answers for the account as before.
        result = ajax({'clientid': '1'})
        check(result.get('ok') is True and result.get('values') == {'clientid': '1'} and 'redirect' not in result and row().startswith('1|'), f'Unchanged home tenant answered wrongly: {result}')
        status, location, _, _ = full({'clientid': '1'})
        check(status == 302 and location.endswith('/admin/user/edit/id/2') and row().startswith('1|'), f'Full save with the same home tenant wrong: {status} {location}')

        # Invalid and not permitted tenants are refused with a message; nothing changes (opening the page renews only
        # its edit lock time, which is left out).
        account = lambda: row().rsplit('|', 1)[0]
        before = account()
        result = ajax({'clientid': 'zwei'})
        check(result.get('ok') is False and 'clientid' in (result.get('errors') or {}), f'Invalid tenant value not refused: {result}')
        for value in ['3', '999', '0', '-1']:
            result = ajax({'clientid': value})
            check(result == {'ok': False, 'message': 'MESSAGES_USER_CLIENT_INVALID'}, f'Tenant {value} not refused: {result}')
        status, _, page, _ = full({'clientid': '3'})
        check(status == 200 and 'nicht zugeordnet werden' in html.unescape(page), f'Full save with a closed tenant not refused on the page: {status}')
        check(account() == before, f'A refused tenant changed the account: {row()}')
        clerk = login('auth-clerk', new)
        status, location, _, _ = clerk.request('POST', '/admin/user/edit/id/2', {'clientid': '2'}, ajax=True)
        check(status in (302, 403) and account() == before, f'A non-administrator could change a home tenant: {status} {location}')

        # The move by a partial save: stored, the lock released, the permissions along, mailbox memberships kept, and back to the list.
        sql("DELETE FROM mailboxuser; DELETE FROM mailbox; INSERT INTO mailbox (id, clientid, name, address, type, created) VALUES (1, 1, 'Team', 'team@example.invalid', 'shared', UTC_TIMESTAMP());"
            " INSERT INTO mailboxuser (clientid, mailboxid, userid, canwork, created) VALUES (1, 1, 2, 1, NOW())")
        admin.request('POST', '/admin/user/lock/id/2', {}, ajax=True)
        check(row().split('|')[4] == '1', 'The administrator holds no edit lock before the move')
        result = ajax({'clientid': '2'})
        check(result.get('ok') is True and result.get('redirect') == '/admin/user/index', f'The move did not answer with the list: {result}')
        check(row().startswith('2|') and row().endswith('|0|-'), f'The move was not stored or left its lock: {row()}')
        check(sql('SELECT GROUP_CONCAT(clientid) FROM permission WHERE userid = 2') == '2' and sql('SELECT CONCAT(clientid, canwork) FROM mailboxuser WHERE userid = 2') == '11',
              'The move did not take the permissions along or moved mailbox memberships')
        status, message, page = flash('/admin/user/index')
        check(status == 200 and 'Zweites Unternehmen' in message and 'auth-clerk' not in page, f'List after the move wrong: {message}')
        check(re.search(r'<option value="1"[^>]*selected', page.split('id="clientid"', 1)[1].split('</select>', 1)[0]) is not None, 'The move changed the administrator\'s tenant')
        # In this tenant the account is gone: no edit, save, lock or deletion of it.
        status, location, _, _ = admin.request('GET', '/admin/user/edit/id/2')
        check(status == 302 and re.search(r'/admin/user(/index)?$', location), f'The moved account could still be opened: {status} {location}')
        check(ajax({'name': 'Fremd'}) == {'ok': False, 'message': 'not_found'} and row().startswith('2|Vollständig Gespeichert|'), 'The moved account could still be saved here')
        admin.request('POST', '/admin/user/unlock/id/2', {}, ajax=True)
        admin.request('POST', '/admin/user/lock/id/2', {}, ajax=True)
        status, _, page, _ = admin.request('POST', '/admin/user/delete', {'ids[]': '2'}, ajax=True)
        check(row().endswith('|0|-') and sql('SELECT deleted FROM user WHERE id = 2') == '0', 'The moved account could be locked or deleted here')
        # The account itself now works in its new home tenant only.
        clerk = login('auth-clerk', new)
        status, location, _, _ = clerk.request('GET', '/contacts/contact/edit/id/1')
        check(status == 302 and authenticated(clerk), f'The moved account still reaches the old tenant\'s contact: {status} {location}')

        # The move by a full save leads to the list with the same message.
        sql("UPDATE user SET clientid = 1 WHERE id = 2; UPDATE permission SET clientid = 1 WHERE userid = 2")
        status, location, _, _ = full({'clientid': '2'})
        check(status == 302 and re.search(r'/admin/user(/index)?$', location) and row().startswith('2|') and row().endswith('|0|-'), f'Full save of the move wrong: {status} {location} {row()}')
        status, message, _ = flash('/admin/user/index')
        check('Zweites Unternehmen' in message and 'Änderungen gespeichert' not in message, f'Message after the full move wrong: {message}')
        sql("UPDATE user SET clientid = 1 WHERE id = 2; UPDATE permission SET clientid = 1 WHERE userid = 2")

        # A copy is a new, deactivated account with the permissions of its source: its own unknown password, no address and
        # no stored SMTP password of the source, and a user name no account has (copied twice: two names).
        sql("UPDATE user SET smtphost = 'smtp.example.invalid', smtpuser = 'clerk', smtppass = 'legacy-secret', smtpbinding = REPEAT('a', 64), smtpcredential = 'sealed' WHERE id = 2")
        copies = []
        for _ in range(2):
            status, _, page, _ = admin.request('POST', '/admin/user/copy/id/2', {}, ajax=True)
            result = json.loads(page) if status == 200 else {}
            check(result.get('ok') is True, f'Copy of the account refused: {status} {page[:200]}')
            copies.append(int(result['id']))
        values = [sql(f"SELECT CONCAT_WS('|', username, email, activated, clientid, admin, IFNULL(smtppass, '-'), IFNULL(smtpbinding, '-'), IFNULL(smtpcredential, '-'), smtpuser) FROM user WHERE id = {uid}")
                  for uid in copies]
        check(values == ['auth-clerk2||0|1|0|-|-|-|clerk', 'auth-clerk3||0|1|0|-|-|-|clerk'], f'Copied accounts wrong: {values}')
        check(len({stored(2), *map(stored, copies)}) == 3, 'A copy took over the password of its source')
        permissions = {sql(f"SELECT CONCAT_WS('|', clientid, `default`, contacts) FROM permission WHERE userid = {uid}") for uid in [2, *copies]}
        check(len(permissions) == 1, f'The copy did not take the permissions along: {permissions}')
        # Neither deactivated nor after an activation does the source's password open a copy.
        failed('auth-clerk2', new, note='(copy, deactivated)')
        sql(f'UPDATE user SET activated = 1 WHERE id = {copies[0]}')
        failed('auth-clerk2', new, note='(copy, activated)')
        sql(f"DELETE FROM user WHERE id IN ({copies[0]}, {copies[1]}); DELETE FROM permission WHERE userid IN ({copies[0]}, {copies[1]});"
            " UPDATE user SET smtphost = NULL, smtpuser = NULL, smtppass = NULL, smtpbinding = NULL, smtpcredential = NULL WHERE id = 2")

        # The language of the header changes the page language, also of this form.
        check(admin.request('POST', '/users/user/language', {'language': 'en_US'}, ajax=True)[0] == 200, 'Language switch refused')
        status, _, page, _ = admin.request('GET', '/admin/user/edit/id/2')
        check(status == 200 and 'Home client' in page and 'Heimatmandant' not in page and 'lang="en-US"' in page, 'Header language switch did not change the page language')
        result = ajax({'clientid': '9'})
        check(result == {'ok': False, 'message': 'MESSAGES_USER_CLIENT_INVALID'}, f'English refusal differs: {result}')
        admin.request('POST', '/users/user/language', {'language': 'de_DE'}, ajax=True)
        check('Heimatmandant' in admin.request('GET', '/admin/user/edit/id/2')[2], 'Switching back to German failed')
        sql(f"DELETE FROM user WHERE id = {created}; DELETE FROM permission WHERE userid = {created}; DELETE FROM mailboxuser; DELETE FROM mailbox;"
            " UPDATE user SET name = 'Auth Clerk', phone = NULL WHERE id = 2")

    def section_operator():
        # Operator of the installation and tenant administrators (migration 1.2.0/038) through the whole application:
        # auth-admin administers tenant 1 only, auth-operator runs the installation.
        sql("INSERT IGNORE INTO client (id, company, country) VALUES (2, 'Zweites Unternehmen', 'DE')")
        sql(f"UPDATE user SET systemoperator = 0 WHERE id = 1; INSERT INTO user (id, username, password, name, admin, systemoperator, clientid, activated, deleted) "
            f"VALUES (9, 'auth-operator', '{hashed(PASSWORD)}', 'Auth Operator', 1, 1, 1, 1, 0), (11, 'auth-admin-2', '{hashed(PASSWORD)}', 'Auth Admin 2', 1, 0, 2, 1, 0); "
            "INSERT INTO permission (id, userid, clientid, `default`, contacts, deleted) "
            """VALUES (109, 9, 1, '{"index":["view"]}', '{"contact":["view","edit"]}', 0), (111, 11, 2, '{"index":["view"]}', '{"contact":["view","edit"]}', 0)""")
        try:
            tenant = login('auth-admin')
            clients = sql('SELECT COUNT(*) FROM client')
            for path in ['/admin/updates', '/admin/storage', '/admin/info', '/admin/module']:
                status, _, page, _ = tenant.request('GET', path)
                check(status == 403 and 'phpinfo' not in page.lower(), f'Tenant administrator reached an installation function: {path} {status}')
            # The same for the administrator of another tenant, who still administers its own tenant.
            other = login('auth-admin-2')
            for path in ['/admin/storage', '/admin/info', '/admin/module']:
                status, _, page, _ = other.request('GET', path)
                check(status == 403 and 'PHP Version' not in page and 'probe-environment-value-6630' not in page, f'Administrator of another tenant reached an installation function: {path} {status}')
            check(other.request('GET', '/admin/user/index')[0] == 200, 'Administrator of another tenant lost the administration of its tenant')
            status, _, _, _ = tenant.request('POST', '/admin/client/copy/id/1', {}, ajax=True)
            check(status == 403 and sql('SELECT COUNT(*) FROM client') == clients, f'Tenant administrator copied a tenant: {status}')
            check(tenant.request('GET', '/admin/user/index')[0] == 200, 'Tenant administrator lost the administration of its tenant')
            # The operator's account is out of reach: no form, password, activation, move or deletion by a tenant administrator.
            before = sql("SELECT CONCAT_WS('|', password, activated, clientid, deleted) FROM user WHERE id = 9")
            for fields in [{'password': 'Uebernahme Versuch 1'}, {'activated': '0'}, {'clientid': '1'}]:
                status, _, page, _ = tenant.request('POST', '/admin/user/edit/id/9', fields, ajax=True)
                check(status == 200 and json.loads(page) == {'ok': False, 'message': 'MESSAGES_USER_OPERATOR_PROTECTED'}, f'Operator account changed by a tenant administrator: {fields} {page[:200]}')
            status, location, _, _ = tenant.request('GET', '/admin/user/edit/id/9')
            check(status == 302 and re.search(r'/admin/user(/index)?$', location) and sql('SELECT locked FROM user WHERE id = 9') == '0', f'Operator account opened or locked by a tenant administrator: {status} {location}')
            tenant.request('POST', '/admin/user/delete', {'ids[]': '9'}, ajax=True)
            check(sql("SELECT CONCAT_WS('|', password, activated, clientid, deleted) FROM user WHERE id = 9") == before, 'Operator account changed or deleted by a tenant administrator')
            # The operator reaches them; server information without request headers or environment.
            operator = login('auth-operator')
            for path in ['/admin/updates', '/admin/storage', '/admin/module']:
                check(operator.request('GET', path)[0] == 200, f'Operator lost an installation function: {path}')
            status, _, page, _ = operator.request('GET', '/admin/info', headers={'X-Probe-Header': 'probe-header-value-5521'})
            check(status == 200 and 'PHP Version' in page and 'probe-header-value-5521' not in page and 'HTTP_X_PROBE_HEADER' not in page
                  and 'probe-environment-value-6630' not in page and 'DEWAWI_PROBE_ENVIRONMENT' not in page, f'Server information shows request data or the environment: {status}')
            # The last active operator cannot be deactivated, also not by itself.
            status, _, page, _ = operator.request('POST', '/admin/user/edit/id/9', {'activated': '0'}, ajax=True)
            check(json.loads(page) == {'ok': False, 'message': 'MESSAGES_USER_LAST_OPERATOR'} and sql('SELECT activated FROM user WHERE id = 9') == '1', f'Last operator deactivated: {page[:200]}')
            sql('UPDATE user SET systemoperator = 1 WHERE id = 1')
            status, _, page, _ = operator.request('POST', '/admin/user/edit/id/9', {'activated': '0'}, ajax=True)
            check(json.loads(page).get('ok') is True and sql('SELECT activated FROM user WHERE id = 9') == '0', f'Operator not deactivated beside another operator: {page[:200]}')
            # Two operators deleting each other at the same time keep one: both deletions wait on held locks of the accounts,
            # then the later one counts anew and refuses the last active operator.
            sql(f"UPDATE user SET systemoperator = 0 WHERE id = 1; UPDATE user SET activated = 1, locked = 0, lockedtime = NULL WHERE id = 9; "
                f"INSERT INTO user (id, username, password, name, admin, systemoperator, clientid, activated, deleted) VALUES (10, 'auth-operator-2', '{hashed(PASSWORD)}', "
                """'Auth Operator 2', 1, 1, 1, 1, 0); INSERT INTO permission (id, userid, clientid, `default`, contacts, deleted) VALUES (110, 10, 1, '{"index":["view"]}', '{"contact":["view","edit"]}', 0)""")
            first, second = login('auth-operator'), login('auth-operator-2')
            holder = subprocess.Popen(client + ['--unbuffered', DATABASE], stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
            results = {}
            with concurrent.futures.ThreadPoolExecutor(2) as pool:
                try:
                    holder.stdin.write("BEGIN; SELECT id FROM user FORCE INDEX (PRIMARY) FOR UPDATE; SELECT 'held';\n")
                    holder.stdin.flush()
                    while (line := holder.stdout.readline()) and line.strip() != 'held': pass
                    check(line.strip() == 'held', 'Lock of the accounts not held')
                    jobs = {target: pool.submit(lambda browser, target: json.loads(browser.request('POST', '/admin/user/delete', {'ids[]': str(target)}, ajax=True)[2]), browser, target)
                            for browser, target in [(first, 10), (second, 9)]}
                    # The deletions waiting for the held accounts (a waiting statement is listed among the processes).
                    blocked = "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE COMMAND = 'Query' AND ID <> CONNECTION_ID() AND INFO LIKE '%user%FOR UPDATE'"
                    for _ in range(400):
                        if sql(blocked) == '2': break
                        time.sleep(0.05)
                    waiting = sql(blocked)
                finally:
                    holder.stdin.write('ROLLBACK;\n')
                    holder.stdin.close()
                    holder.wait(timeout=30)
                results = {target: job.result() for target, job in jobs.items()}
            reasons = [reason for result in results.values() for reason in (result.get('blockedReasons') or {}).values()]
            check(waiting == '2' and sql('SELECT COUNT(*) FROM user WHERE admin = 1 AND systemoperator = 1 AND activated = 1 AND deleted = 0') == '1'
                  and sorted(result.get('ok') for result in results.values()) == [False, True] and reasons == ['MESSAGES_USER_LAST_OPERATOR'],
                  f'Operators deleting each other left no operator or no refusal: {waiting} {results}')
            sql('DELETE FROM user WHERE id = 10; DELETE FROM permission WHERE userid = 10; UPDATE user SET activated = 0, deleted = 0 WHERE id = 9; UPDATE user SET systemoperator = 1 WHERE id = 1')
            # The state migration 036 left before 038 (its operator column copied every administrator, no systemoperator
            # column): no account is operator, an active administrator may run the update and nothing else of the installation.
            sql('ALTER TABLE user DROP COLUMN systemoperator, ADD COLUMN operator tinyint(1) NOT NULL DEFAULT 0 AFTER admin; UPDATE user SET operator = admin')
            try:
                before = login('auth-admin')
                check(before.request('GET', '/admin/updates')[0] == 200, 'Administrator cannot run the update before migration 038')
                for path in ['/admin/storage', '/admin/info', '/admin/module']:
                    status, _, page, _ = before.request('GET', path)
                    check(status == 403 and 'phpinfo' not in page.lower(), f'Operator column of 036 used before migration 038: {path} {status}')
                status, _, _, _ = before.request('POST', '/admin/client/copy/id/1', {}, ajax=True)
                check(status == 403 and sql('SELECT COUNT(*) FROM client') == clients, f'Tenant copied before migration 038: {status}')
                check(before.request('GET', '/admin/user/index')[0] == 200, 'Administrator lost its tenant before migration 038')
            finally:
                sql('ALTER TABLE user DROP COLUMN operator, ADD COLUMN systemoperator tinyint(1) NOT NULL DEFAULT 0 AFTER admin; UPDATE user SET systemoperator = 1 WHERE id = 1')
        finally:
            sql('DELETE FROM user WHERE id IN (9, 10, 11); DELETE FROM permission WHERE userid IN (9, 10, 11); UPDATE user SET systemoperator = 1 WHERE id = 1')

    def section_client_hierarchy():
        # Tenant hierarchy of two levels: a tenant administrator reaches its own tenant and its children only, also where an
        # older, deeper hierarchy gives a child children of its own; the operator places tenants below main tenants only,
        # an unchanged historical parent keeps the other data editable and can be corrected.
        sql("INSERT INTO client (id, parentid, company, country, deleted) VALUES (21, 1, 'Kind Eins', 'DE', 0), (22, 21, 'Enkel Alt', 'DE', 0), "
            "(23, 0, 'Haupt Drei', 'DE', 0), (24, 23, 'Kind Drei', 'DE', 0), (25, 0, 'Haupt Geloescht', 'DE', 1), (26, 0, 'Haupt Vier', 'DE', 0), (27, 0, 'Haupt Fuenf', 'DE', 0)")
        sql(f"UPDATE user SET systemoperator = 0 WHERE id = 1; INSERT INTO user (id, username, password, name, admin, systemoperator, clientid, activated, deleted) "
            f"VALUES (9, 'auth-operator', '{hashed(PASSWORD)}', 'Auth Operator', 1, 1, 1, 1, 0); INSERT INTO permission (id, userid, clientid, `default`, contacts, deleted) "
            """VALUES (109, 9, 1, '{"index":["view"]}', '{"contact":["view","edit"]}', 0)""")
        tree = lambda: sql('SELECT GROUP_CONCAT(CONCAT(id, ":", parentid, ":", company) ORDER BY id) FROM client WHERE id >= 21')
        clients = sql('SELECT COUNT(*) FROM client')

        def switch(browser, client):
            token = re.search(r'name="client_csrf" value="([^"]+)"', browser.request('GET', '/contacts/contact/index')[2])
            status = browser.request('POST', '/users/user/client', {'clientid': str(client), 'client_csrf': token.group(1) if token else ''}, ajax=True)[0]
            check(status == 200, f'Tenant switch to {client} failed: {status}')

        def save(browser, client, fields):
            status, _, page, _ = browser.request('POST', f'/admin/client/edit/id/{client}', fields, ajax=True)
            check(status == 200, f'Client save answered {status}: {page[:200]}')
            return json.loads(page)

        def parent_select(page):
            found = re.search(r'<select[^>]*name="parentid"[^>]*>(.*?)</select>', page, re.S)
            check(found is not None, 'Parent client field missing or not a choice')
            return found.group(0), re.findall(r'<option value="(\d+)"( selected)?>([^<]*)</option>', found.group(1))

        try:
            tenant = login('auth-admin')
            check(tenant.request('GET', '/admin/client/edit/id/21')[0] == 200, 'Tenant administrator cannot open its child tenant')
            check(tenant.request('GET', '/admin/client/edit/id/22')[0] == 302, 'Tenant administrator opened a grandchild from its home tenant')
            select, options = parent_select(tenant.request('GET', '/admin/client/edit/id/21')[2])
            check(' disabled' in select and [value for value, _, _ in options] == ['1'], f'Tenant administrator offered parent choices: {options}')
            check(save(tenant, 21, {'parentid': '23'}).get('ok') is True and tree().startswith('21:1:'), 'Tenant administrator moved a tenant in the hierarchy')
            # Selected for its administration, the child shows itself only, not the children an older hierarchy gave it.
            switch(tenant, 21)
            check(tenant.request('GET', '/admin/client/edit/id/21')[0] == 200, 'Tenant administrator cannot open the selected child tenant')
            status, location, _, _ = tenant.request('GET', '/admin/client/edit/id/22')
            check(status == 302 and '/admin/client' in location and sql('SELECT locked FROM client WHERE id = 22') == '0', f'Tenant administrator opened or locked a grandchild through the selected child: {status}')
            before = tree()
            check(save(tenant, 22, {'company': 'Uebernommen'}) == {'ok': False, 'message': 'not_found'} and tree() == before, 'Tenant administrator changed a grandchild through the selected child')
            status, _, page, _ = tenant.request('GET', '/admin/client/index')
            check(status == 200 and 'Enkel Alt' not in page, 'Client list shows a grandchild of the home tenant')
            tenant.request('GET', '/users/user/logout')
            # The edit pages opened above hold their record locks, which would refuse the operator's changes as locked.
            sql('UPDATE client SET locked = 0, lockedtime = NULL WHERE id >= 21')

            operator = login('auth-operator')
            select, options = parent_select(operator.request('GET', '/admin/client/edit/id/26')[2])
            roots = sql('SELECT GROUP_CONCAT(id ORDER BY company, id) FROM client WHERE parentid = 0 AND deleted = 0 AND id <> 26').split(',')
            check([value for value, _, _ in options] == ['0'] + roots and '23' in roots and '24' not in roots and '25' not in roots and ' disabled' not in select
                  and options[0][1] == ' selected' and 'Keiner (Hauptmandant)' in options[0][2] and ('23', '', 'Haupt Drei') in options,
                  f'Operator choices are not none and the main tenants by name: {options}')
            # Valid assignment, and back to a main tenant.
            check(save(operator, 26, {'parentid': '23'}).get('ok') is True and '26:23:' in tree(), 'Operator could not place a main tenant below another one')
            check(save(operator, 26, {'parentid': '0'}).get('ok') is True and '26:0:' in tree(), 'Operator could not make a child a main tenant again')
            # Invalid: itself, a child tenant, a deleted or missing tenant, a malformed value; a tenant with children of its own.
            before = tree()
            for client, parent in [(26, '26'), (26, '24'), (26, '25'), (26, '999999'), (23, '1'), (21, '23'), (1, '23')]:
                check(save(operator, client, {'parentid': parent}) == {'ok': False, 'message': 'MESSAGES_CLIENT_PARENT_INVALID'} and tree() == before,
                      f'Invalid parent {parent} for tenant {client} accepted')
            for parent in ['-1', 'abc']:
                check(save(operator, 26, {'parentid': parent}).get('ok') is False and tree() == before, f'Malformed parent {parent} accepted')
            status, _, page, _ = operator.request('GET', '/admin/client/edit/id/26')
            check('Der Mandant kann dort nicht eingeordnet werden' in page, 'Refusal of a parent not translated for the browser')
            # Older hierarchy: the grandchild keeps its other data editable, also when the unchanged parent is sent along,
            # shows its current parent, cannot be copied below it, and is corrected by choosing a main tenant.
            select, options = parent_select(operator.request('GET', '/admin/client/edit/id/22')[2])
            check(('21', ' selected', 'Kind Eins') in options, f'Historical parent not shown: {options}')
            check(save(operator, 22, {'company': 'Enkel Neu', 'parentid': '21'}).get('ok') is True and '22:21:Enkel Neu' in tree(), 'Tenant with a historical parent not editable')
            status, _, page, _ = operator.request('POST', '/admin/client/copy/id/22', {}, ajax=True)
            check(status == 200 and json.loads(page) == {'ok': False, 'message': 'MESSAGES_CLIENT_PARENT_INVALID'} and sql('SELECT COUNT(*) FROM client') == clients,
                  f'Tenant copied below a tenant that is no main tenant: {page[:200]}')
            check(save(operator, 22, {'parentid': '1'}).get('ok') is True and '22:1:' in tree(), 'Historical parent could not be corrected')
            status, _, page, _ = operator.request('POST', '/admin/client/copy/id/24', {}, ajax=True)
            copy = json.loads(page).get('id')
            check(status == 200 and copy and sql(f'SELECT parentid FROM client WHERE id = {int(copy)}') == '23', f'Copy of a child tenant failed: {page[:200]}')
            # Two operators placing two main tenants below each other at the same time: at most one succeeds, no loop.
            second = login('auth-operator')
            for _ in range(4):
                sql('UPDATE client SET parentid = 0 WHERE id IN (26, 27)')
                with concurrent.futures.ThreadPoolExecutor(2) as pool:
                    results = list(pool.map(lambda job: save(*job), [(operator, 26, {'parentid': '27'}), (second, 27, {'parentid': '26'})]))
                check(sql('SELECT COUNT(*) FROM client WHERE id IN (26, 27) AND parentid IN (26, 27)') != '2' and sum(bool(r.get('ok')) for r in results) <= 1,
                      f'Parallel placement created a loop: {results} {tree()}')
            sql('UPDATE client SET parentid = 0 WHERE id IN (26, 27)')
            # The choice in Chromium at desktop and phone width: label, help and names, a valid choice saved by itself, a
            # refused one explained at the field.
            if shutil.which('chromedriver'):
                spec = importlib.util.spec_from_file_location('auth_browser', root / 'tests/site/accessibility-http.py')
                module = importlib.util.module_from_spec(spec)
                spec.loader.exec_module(module)
                driver = module.WebDriver()
                base = f'http://localhost:{port}'
                field = "document.querySelector('#client-overview-form [name=parentid], form [name=parentid]')"
                try:
                    driver.navigate(base + '/users/user/login')
                    driver.execute("document.querySelector('[name=username]').value = 'auth-operator'; document.querySelector('[name=password]').value = arguments[0]; window.dwSubmitted = true;", [PASSWORD])
                    driver.click('#user button[type=submit]')
                    driver.wait("return !window.dwSubmitted && document.readyState === 'complete'", 10)
                    for width in [1280, 390]:
                        driver.emulate_viewport(width)
                        sql('UPDATE client SET parentid = 0, locked = 0 WHERE id IN (23, 26)')
                        driver.navigate(base + '/admin/client/edit/id/26')
                        state = driver.execute(f"var s = {field}, f = s.closest('.dw-field'); return {{label: f.querySelector('label').innerText, "
                                               "help: (f.querySelector('.dw-field__description') || {}).innerText || '', options: [...s.options].map(o => o.text), "
                                               "visible: s.offsetWidth > 0, fits: document.documentElement.scrollWidth <= innerWidth}")
                        check(state['label'] == 'Übergeordneter Mandant' and 'Hauptmandanten' in state['help'] and state['options'][0] == 'Keiner (Hauptmandant)'
                              and 'Haupt Drei' in state['options'] and 'Kind Drei' not in state['options'] and state['visible'] and state['fits'], f'Parent client field wrong at {width} px: {state}')
                        driver.execute(f"var s = {field}; s.value = '23'; $(s).trigger('change');")
                        for _ in range(40):
                            if sql('SELECT parentid FROM client WHERE id = 26') == '23': break
                            time.sleep(0.25)
                        driver.wait(f"return !{field}.hasAttribute('aria-busy')", 10)
                        check(sql('SELECT parentid FROM client WHERE id = 26') == '23' and not driver.execute("return !!document.querySelector('.dw-field-error')"),
                              f'Valid parent not saved at {width} px')
                        shot = os.environ.get('DEWAWI_AUTH_SHOTS')
                        if shot:
                            driver.execute(f"{field}.scrollIntoView({{block: 'center'}})")
                            Path(shot, f'client-parent-{width}.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
                        # Main tenant 23 now has a child, so it cannot be placed below another main tenant.
                        driver.navigate(base + '/admin/client/edit/id/23')
                        driver.execute(f"var s = {field}; s.value = '27'; $(s).trigger('change');")
                        # The auto-save shows the refusal below the field (markFieldError in js/global.js).
                        driver.wait("return !!document.querySelector('.dw-field-error')", 10)
                        error = driver.execute("return document.querySelector('.dw-field-error').innerText")
                        check('Der Mandant kann dort nicht eingeordnet werden' in error and sql('SELECT parentid FROM client WHERE id = 23') == '0'
                              and driver.execute('return document.documentElement.scrollWidth <= innerWidth'), f'Refused parent not explained at the field at {width} px: {error}')
                        if shot:
                            Path(shot, f'client-parent-refused-{width}.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
                finally:
                    driver.close()
        finally:
            sql('DELETE FROM client WHERE id >= 21; DELETE FROM user WHERE id = 9; DELETE FROM permission WHERE userid = 9; UPDATE user SET systemoperator = 1 WHERE id = 1')

    def section_user_browser():
        # The user form in Chromium, in German and English at desktop and phone width: labels and choices, a normal
        # auto-save, and the move to another home tenant with its return to the list.
        global user_browser_status
        if not shutil.which('chromedriver'):
            return
        spec = importlib.util.spec_from_file_location('auth_browser', root / 'tests/site/accessibility-http.py')
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        driver = module.WebDriver()
        base = f'http://localhost:{port}'
        sql("INSERT IGNORE INTO client (id, company, country) VALUES (2, 'Zweites Unternehmen', 'DE'); INSERT IGNORE INTO language (id, code, name, ordering, clientid) VALUES (2, 'en_US', 'English', 2, 1)")
        form = "document.getElementById('user-overview-form')"
        try:
            driver.navigate(base + '/users/user/login')
            driver.execute("document.querySelector('[name=username]').value = 'auth-admin'; document.querySelector('[name=password]').value = arguments[0]; window.dwSubmitted = true;", [PASSWORD])
            driver.click('#user button[type=submit]')
            driver.wait("return !window.dwSubmitted && document.readyState === 'complete'", 10)
            for language, label, moved in [('de_DE', 'Heimatmandant', 'gehört jetzt zum Mandanten „Zweites Unternehmen“'), ('en_US', 'Home client', 'now belongs to the client "Zweites Unternehmen"')]:
                driver.navigate(base + '/admin/user/index')
                driver.execute("window.dwReloaded = true; $('.dw-userbar__switchers #language').val(arguments[0]).trigger('change');", [language])
                driver.wait("return !window.dwReloaded && document.readyState === 'complete'", 10)
                for width in [1280, 390]:
                    driver.emulate_viewport(width)
                    driver.navigate(base + '/admin/user/edit/id/2')
                    state = driver.execute(f"var f = {form}, s = f.querySelector('[name=clientid]'), field = s.closest('.dw-field'); return {{"
                                           "label: field.querySelector('label').innerText, help: field.querySelector('.dw-field__description').innerText, value: s.value, "
                                           "options: [...s.options].map(o => o.text), visible: s.offsetWidth > 0, language: !!f.querySelector('[name=language]'), "
                                           "active: f.querySelector('[name=activated][type=checkbox]').closest('label').innerText.trim(), "
                                           "header: document.querySelectorAll('#clientid').length, fits: document.documentElement.scrollWidth <= innerWidth}")
                    check(state['label'] == label and state['help'] and state['value'] == '1' and state['options'] == ['Unternehmen', 'Zweites Unternehmen'] and state['visible']
                          and not state['language'] and state['active'] in ('Aktiv', 'Activated') and state['header'] == 0 and state['fits'], f'User form wrong in {language} at {width} px: {state}')
                    shot = os.environ.get('DEWAWI_AUTH_SHOTS')
                    if shot:
                        driver.execute(f"{form}.querySelector('[name=clientid]').scrollIntoView({{block: 'center'}})")
                        Path(shot, f'user-form-{language}-{width}.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
                    # A normal change saves by itself and stays on the account.
                    driver.execute(f"var p = {form}.querySelector('[name=phone]'); p.value = arguments[0]; $(p).trigger('change');", [f'+49 {width}'])
                    check(sql('SELECT phone FROM user WHERE id = 2') == f'+49 {width}' and driver.execute("return location.pathname") == '/admin/user/edit/id/2'
                          and not driver.execute("return document.querySelector('.dw-field-error') !== null"), f'Auto-save of a field failed in {language} at {width} px')
                    if (language, width) not in [('de_DE', 390), ('en_US', 1280)]:
                        continue
                    # The move: saved without a confirmation, back to the list of this tenant with the new home tenant named.
                    driver.execute(f"window.dwMoved = true; var s = {form}.querySelector('[name=clientid]'); s.value = '2'; $(s).trigger('change');")
                    driver.wait("return !window.dwMoved && document.readyState === 'complete'", 10)
                    alert = driver.execute("var a = document.querySelector('#messages .dw-alert--success'); return a ? a.innerText : ''")
                    check(driver.execute("return location.pathname") in ('/admin/user', '/admin/user/index') and moved in alert
                          and driver.execute("return document.getElementById('clientid').value") == '1' and 'auth-clerk' not in driver.execute('return document.body.innerText')
                          and sql('SELECT CONCAT(clientid, locked) FROM user WHERE id = 2') == '20' and driver.execute('return document.documentElement.scrollWidth <= innerWidth'),
                          f'Move in {language} at {width} px did not return to the list with its message: {alert}')
                    if shot:
                        Path(shot, f'user-moved-{language}-{width}.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
                    sql('UPDATE user SET clientid = 1 WHERE id = 2; UPDATE permission SET clientid = 1 WHERE userid = 2')
            driver.navigate(base + '/admin/user/index')
            driver.execute("window.dwReloaded = true; $('.dw-userbar__switchers #language').val('de_DE').trigger('change');")
            driver.wait("return !window.dwReloaded && document.readyState === 'complete'", 10)
            user_browser_status = 'checked in Chromium'
        finally:
            driver.close()
            sql("UPDATE user SET clientid = 1, phone = NULL WHERE id = 2; UPDATE permission SET clientid = 1 WHERE userid = 2")

    def section_mail_checks():
        # Checks of existing messages (E4.1b) and single checks an account requested end when the administration deactivates or
        # deletes it or moves it to another home tenant, in that save's transaction (partial and full saves); other changes and
        # other accounts' checks stay.
        sql("INSERT IGNORE INTO client (id, company, country) VALUES (2, 'Zweites Unternehmen', 'DE')")

        def seed():
            sql("DELETE FROM mailai; DELETE FROM mailaibulk; DELETE FROM mailmessage; DELETE FROM mailboxuser; DELETE FROM mailbox;"
                " INSERT INTO mailbox (id, clientid, name, address, type, aimode, created) VALUES (1, 1, 'Bestand', 'bestand@example.invalid', 'shared', 'manual', UTC_TIMESTAMP());"
                " INSERT INTO mailboxuser (clientid, mailboxid, userid, canwork, created) VALUES (1, 1, 2, 1, NOW()), (1, 1, 3, 1, NOW());"
                " INSERT INTO mailaibulk (id, clientid, mailboxid, requestedby, state, total, created) VALUES (1, 1, 1, 2, 'active', 3, UTC_TIMESTAMP()), (2, 1, 1, 3, 'active', 1, UTC_TIMESTAMP());"
                " INSERT INTO mailmessage (id, clientid, mailboxid, sourcekey, source, folder, subject, receivedutc, parsestatus, rawpath, rawsize, rawsha256, created)"
                " SELECT seq, 1, 1, SHA2(CONCAT('auth', seq), 256), 'import', 'INBOX', CONCAT('Bestand ', seq), UTC_TIMESTAMP(), 'complete', CONCAT('files/mail/auth/', seq), 1,"
                " SHA2(CONCAT('auth raw', seq), 256), UTC_TIMESTAMP() FROM seq_1_to_5;"
                " INSERT INTO mailai (clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, bulkid, state, created, requested) SELECT 1, 1, m.id, m.rawsha256, j.origin, j.requestedby, j.bulkid, j.state,"
                " UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM mailmessage m JOIN (SELECT 1 AS id, 'bulk' AS origin, 2 AS requestedby, 1 AS bulkid, 'queued' AS state UNION SELECT 2, 'bulk', 2, 1, 'waiting'"
                " UNION SELECT 3, 'bulk', 2, 1, 'running' UNION SELECT 4, 'manual', 2, NULL, 'waiting' UNION SELECT 5, 'bulk', 3, 2, 'queued') j ON j.id = m.id")

        def states():
            return sql("SELECT CONCAT((SELECT GROUP_CONCAT(CONCAT(id, ':', state, ':', IFNULL(finishedby, '-')) ORDER BY id) FROM mailaibulk), ' ',"
                       " (SELECT GROUP_CONCAT(CONCAT(mailmessageid, ':', state) ORDER BY mailmessageid) FROM mailai))")

        untouched = '1:active:-,2:active:- 1:queued,2:waiting,3:running,4:waiting,5:queued'
        ended = '1:stopped:1,2:active:- 1:discarded,2:discarded,3:discarded,4:discarded,5:queued'
        admin = login('auth-admin')

        def save(fields):
            status, _, page, _ = admin.request('POST', '/admin/user/edit/id/2', fields, ajax=True)
            check(status == 200 and json.loads(page).get('ok') is not False, f'Administrator could not save {fields}: {page[:300]}')

        seed()
        for fields in [{'name': 'Auth Clerk'}, {'activated': '1'}, {'clientid': '1'}]:
            save(fields)
            check(states() == untouched, f'A save without deactivation or move ended checks of existing messages ({fields}): {states()}')
        seed()
        save({'activated': '0'})
        check(states() == ended, f'The deactivation did not end exactly the account\'s checks of existing messages: {states()}')
        reset_users()
        check(states() == ended, f'Activating the account again revived checks: {states()}')

        # Moved to another home tenant by a partial or a full save: stored and committed with its end of the checks, and
        # the page returns to the list of this tenant.
        for full in [False, True]:
            seed()
            if full:
                _, _, page, _ = admin.request('GET', '/admin/user/edit/id/2')
                status, location, _, _ = admin.request('POST', '/admin/user/edit/id/2', {**user_form(page), 'clientid': ['2']})
                check(status == 302 and re.search(r'/admin/user(/index)?$', location), f'The full save of the move did not return to the list: {status} {location}')
            else:
                status, _, page, _ = admin.request('POST', '/admin/user/edit/id/2', {'clientid': '2'}, ajax=True)
                check(status == 200 and json.loads(page) == {'ok': True, 'id': 2, 'redirect': '/admin/user/index'}, f'The move did not answer with the list: {page[:300]}')
            check(sql('SELECT clientid FROM user WHERE id = 2') == '2' and states() == ended, f'The move to another home tenant did not end exactly the account\'s checks: {states()}')
            sql('UPDATE user SET clientid = 1 WHERE id = 2; UPDATE permission SET clientid = 1 WHERE userid = 2')
            check(states() == ended, f'Moving the account back revived checks: {states()}')
        seed()
        status, _, page, _ = admin.request('POST', '/admin/user/delete', {'ids[]': '2'}, ajax=True)
        check(status == 200 and json.loads(page).get('deletedIds') == [2] and states() == ended, f'Deleting the account did not end its checks: {page[:200]} {states()}')
        # The deletion also removed the account's permissions; later sections use the account again.
        sql('DELETE FROM mailai; DELETE FROM mailaibulk; DELETE FROM mailmessage; DELETE FROM mailboxuser; DELETE FROM mailbox; UPDATE permission SET deleted = 0 WHERE userid = 2')

    def operator_code(page):
        found = re.search(r'id="operator-code">([A-F0-9]{4}-[A-F0-9]{4}-[A-F0-9]{4})<', page)
        check(found and 'configs/password-change.txt' in page, 'Password page does not show the operator confirmation')
        return found.group(1)

    def section_default_password():
        # A login with a known default password may only replace it; nothing else is reachable meanwhile.
        browser, status, location, _, _ = attempt('auth-default', 'admin')
        check(status == 302 and location.endswith('/users/user/password'), 'Login with the default password did not lead to the password change: ' + location)
        for path in ['/contacts/contact/index', '/index/index/index', '/library/FileManager/dialog.php?type=0', '/admin/user/index', '/users/user/edit']:
            status, location, _, _ = browser.request('GET', path)
            check(status == 302 and location.endswith('/users/user/password'), f'Session with the default password reached {path}: {status} {location}')
        status, _, page, _ = browser.request('GET', '/users/user/password')
        check(status == 200 and ('bekannten Standardpasswort' in page or 'well-known default password' in page) and browser.csrf, 'Password page does not explain the required change')
        status, _, _, _ = browser.request('POST', '/contacts/contact/edit/id/1', {'name1': 'Default password write'}, ajax=True)
        check(status == 403 and sql('SELECT name1 FROM contact WHERE id = 1') == 'Auth Contact', 'Session with the default password could write data')
        for new, key in [('admin', 'MESSAGES_PASSWORD_TOO_SHORT'), ('adminadminadmin', 'MESSAGES_PASSWORD_COMMON'), ('default@example.invalid', 'MESSAGES_PASSWORD_PERSONAL')]:
            status, result = change(browser, 'admin', new)
            check(result == {'saved': False, 'message': key}, f'Default password replaced by a weak one: {new} {result}')
        # Knowing the default password is not enough: whoever replaces it must also be able to store a code on the server.
        code = operator_code(page)
        new = 'Endlich ein eigenes Passwort'
        status, result = change(browser, 'admin', new)
        check(result == {'saved': False, 'message': 'MESSAGES_PASSWORD_OPERATOR_REQUIRED'} and verifies('admin', stored(8)), f'Default password replaced without the operator: {result}')
        attacker, status, _, _, _ = attempt('auth-default', 'admin', source='127.0.9.1')
        status, _, attacker_page, _ = attacker.request('GET', '/users/user/password')
        check(operator_code(attacker_page) != code, 'Two sessions got the same operator code')
        confirmation = site / 'configs/password-change.txt'
        for content in [operator_code(attacker_page), code + 'X', '', 'x' * 300]:
            confirmation.write_text(content)
            status, result = change(browser, 'admin', new)
            check(result == {'saved': False, 'message': 'MESSAGES_PASSWORD_OPERATOR_REQUIRED'} and verifies('admin', stored(8)), f'Wrong operator confirmation accepted: {content[:20]!r} {result}')
        (work / 'outside-code.txt').write_text(code)
        confirmation.unlink()
        confirmation.symlink_to(work / 'outside-code.txt')
        status, result = change(browser, 'admin', new)
        check(result == {'saved': False, 'message': 'MESSAGES_PASSWORD_OPERATOR_REQUIRED'}, f'Operator confirmation through a link accepted: {result}')
        confirmation.unlink()
        # The session of whoever else knows the password cannot use the confirmation of the operator.
        confirmation.write_text('\n ' + code.lower().replace('-', ' ') + ' \n')
        status, result = change(attacker, 'admin', 'Uebernahme durch Unbefugte 1')
        check(result == {'saved': False, 'message': 'MESSAGES_PASSWORD_OPERATOR_REQUIRED'} and verifies('admin', stored(8)), f'Other session used the operator confirmation: {result}')
        status, result = change(browser, 'admin', new)
        check(result == {'saved': True} and verifies(new, stored(8)), f'Default password could not be replaced with the operator confirmation: {result}')
        check(not confirmation.exists(), 'Operator confirmation was not removed after use')
        check(authenticated(browser), 'Session could not continue after replacing the default password')
        check(not authenticated(attacker), 'Other session with the default password survived the replacement')
        login('auth-default', new)
        failed('auth-default', 'admin', note='with the replaced default password')
        # Logging out stays possible; other accounts and logins with their own passwords are not affected.
        reset_users()
        browser, status, location, _, _ = attempt('auth-default', 'admin')
        status, _, page, _ = browser.request('GET', '/users/user/password')
        check(status == 200, 'Default password login failed')
        first = operator_code(page)
        check(browser.request('POST', '/users/user/logout', {})[0] == 302 and not authenticated(browser), 'Logout impossible while the password change is required')
        # A code belongs to the session that showed it: the next session of the account gets another one.
        browser, status, location, _, _ = attempt('auth-default', 'admin')
        status, _, page, _ = browser.request('GET', '/users/user/password')
        code = operator_code(page)
        check(code != first, 'Operator code survived the logout')
        confirmation.write_text(first)
        status, result = change(browser, 'admin', 'Uebernahme mit altem Code 1')
        check(result == {'saved': False, 'message': 'MESSAGES_PASSWORD_OPERATOR_REQUIRED'} and verifies('admin', stored(8)), f'Code of an ended session accepted: {result}')
        # A used confirmation the web server cannot delete never confirms a later change.
        confirmation.write_text(code)
        mode = (site / 'configs').stat().st_mode & 0o777
        (site / 'configs').chmod(0o555)
        try:
            status, result = change(browser, 'admin', 'Erster Wechsel mit Bestaetigung')
        finally:
            (site / 'configs').chmod(mode)
        check(result == {'saved': True} and confirmation.exists(), f'Premise: confirmation kept when it cannot be deleted: {result}')
        reset_users()
        for source in ['127.0.0.1', '127.0.9.2']:
            later, status, _, _, _ = attempt('auth-default', 'admin', source=source)
            later.request('GET', '/users/user/password')
            status, result = change(later, 'admin', 'Zweiter Wechsel ohne Betreiber')
            check(result == {'saved': False, 'message': 'MESSAGES_PASSWORD_OPERATOR_REQUIRED'} and verifies('admin', stored(8)), f'Used operator confirmation confirmed again: {result}')
        confirmation.unlink()
        reset_users()
        login('auth-clerk')

    def session_file(browser):
        return site / 'session' / ('sess_' + browser.cookies.get('PHPSESSID', 'missing'))

    def age_session(browser, login=0, seen=0):
        # Moves the login and the last request of a session back in time instead of waiting.
        path = session_file(browser)
        data = path.read_text()
        for key, seconds in [('login', login), ('seen', seen)]:
            data, count = re.subn(rf'(s:{len(key)}:"{key}";i:)(\d+);', lambda match: f'{match.group(1)}{int(match.group(2)) - seconds};', data, count=1)
            check(count == 1, 'Session file has no login metadata')
        path.write_text(data)

    def ended(browser, key):
        # The next page of an ended session leads to the login page, which says why.
        status, location, _, _ = browser.request('GET', '/contacts/contact/index')
        check(status == 302 and '/users/user/login' in location, f'Ended session still opened a page: {status} {location}')
        status, _, page, _ = browser.request('GET', re.sub(r'^https?://[^/]+', '', location))
        check(status == 200 and shows(page, key) and not authenticated(browser), f'Login page does not explain why the session ended ({key})')

    def section_sessions():
        # Fixation: neither a guest session nor a planted unknown ID becomes the authenticated session.
        browser = Browser()
        token = login_form(browser)
        guest = browser.cookies['PHPSESSID']
        status, _, _, _ = submit(browser, 'auth-clerk', PASSWORD, token)
        check(status == 302 and browser.cookies['PHPSESSID'] != guest and not (site / 'session' / ('sess_' + guest)).exists(), 'Login kept the guest session ID')
        attacker = Browser()
        attacker.cookies['PHPSESSID'] = guest
        check(not authenticated(attacker), 'The guest session ID before the login became authenticated')
        planted = Browser()
        planted.cookies['PHPSESSID'] = 'a1b2c3d4e5f6a7b8c9d0e1f2a3'
        token = login_form(planted)
        check(planted.cookies['PHPSESSID'] != 'a1b2c3d4e5f6a7b8c9d0e1f2a3', 'An unknown session ID from a cookie was adopted')
        submit(planted, 'auth-clerk', PASSWORD, token)
        attacker.cookies['PHPSESSID'] = 'a1b2c3d4e5f6a7b8c9d0e1f2a3'
        check(authenticated(planted) and not authenticated(attacker), 'A planted session ID became authenticated')
        # The session keeps no account data, password hash or SMTP data, only the account and client.
        data = session_file(browser).read_text()
        check('auth-clerk' not in data and 'example.invalid' not in data and '$2y$' not in data and stored(2) not in data and '"clientid";i:1' in data,
              'Session file holds account data or the password hash')
        # Several windows of one session work in parallel.
        with concurrent.futures.ThreadPoolExecutor(8) as executor:
            statuses = list(executor.map(lambda _: browser.request('GET', '/contacts/contact/index')[0], range(16)))
        check(statuses == [200] * 16 and authenticated(browser), f'Parallel requests of one session failed: {statuses}')
        # Logout ends the session for good; its cookie is not accepted again.
        before = dict(browser.cookies)
        check(browser.request('POST', '/users/user/logout', {})[0] == 302 and not authenticated(browser), 'Logout failed')
        check(browser.cookies.get('PHPSESSID') != before['PHPSESSID'] and not (site / 'session' / ('sess_' + before['PHPSESSID'])).exists(), 'Logout kept the session ID')
        replay = Browser()
        replay.cookies = before
        check(not authenticated(replay), 'The session cookie from before the logout was accepted again')
        # Server-side limits: idle and absolute, with and without "stay logged in", regardless of the cookie.
        browser = login('auth-clerk')
        age_session(browser, login=3600, seen=4 * 3600 - 120)
        check(authenticated(browser), 'Session ended before its idle limit')
        age_session(browser, login=3600, seen=4 * 3600 + 60)
        ended(browser, 'session_expired')
        browser = login('auth-clerk')
        age_session(browser, login=12 * 3600 + 60, seen=60)
        ended(browser, 'session_expired')
        status, _, page, _ = Browser().request('GET', '/users/user/login')
        check(not shows(page, 'session_expired'), 'Expiry message shown to another browser')
        remembered = Browser()
        status, location, _, response = submit(remembered, 'auth-clerk', PASSWORD, login_form(remembered), remember=True)
        cookie = next(value for name, value in response.getheaders() if name.lower() == 'set-cookie' and 'PHPSESSID' in value and 'Max-Age' in value)
        check(status == 302 and abs(int(re.search(r'Max-Age=(\d+)', cookie).group(1)) - 14 * 86400) <= 5, 'Remembered login cookie does not follow the idle limit: ' + cookie)
        age_session(remembered, login=3 * 86400, seen=2 * 86400)
        check(authenticated(remembered), 'Remembered session ended after a weekend')
        age_session(remembered, login=12 * 86400, seen=14 * 86400 + 60)
        ended(remembered, 'session_expired')
        remembered = Browser()
        submit(remembered, 'auth-clerk', PASSWORD, login_form(remembered), remember=True)
        age_session(remembered, login=30 * 86400 + 60, seen=60)
        status, _, page, _ = remembered.request('POST', '/contacts/contact/edit/id/1', {'name1': 'Expired write'}, ajax=True)
        check(status == 401 and json.loads(page).get('message') == 'session_expired' and sql('SELECT name1 FROM contact WHERE id = 1') == 'Auth Contact',
              'Expired remembered session could still write')
        status, _, page, _ = remembered.request('GET', '/users/user/login')
        check(shows(page, 'session_expired'), 'Login page after an expired auto-save does not explain the expiry')
        # Sessions from before these limits stay logged in and count from now on.
        browser = login('auth-clerk')
        path = session_file(browser)
        path.write_text(re.sub(r'dewawi_auth\|a:3:\{[^}]*\}', '', path.read_text()))
        check('dewawi_auth' not in path.read_text() and authenticated(browser) and 'dewawi_auth' in path.read_text(), 'Session from before the limits was not adopted')
        # A password change ends the other sessions of the account; the changing session continues with its CSRF token.
        first, second, other = login('auth-clerk', source='127.0.9.1'), login('auth-clerk', source='127.0.9.2'), login('auth-legacy', source='127.0.9.3')
        previous = dict(first.cookies)
        status, result = change(first, PASSWORD, 'Neues Passwort für alle Fenster')
        check(result == {'saved': True}, f'Password change failed: {result}')
        check(first.cookies['PHPSESSID'] != previous['PHPSESSID'], 'Password change kept the session ID')
        status, _, page, _ = first.request('POST', '/contacts/contact/edit/id/1', {'name1': 'Written after the password change'}, ajax=True)
        check(status == 200 and json.loads(page).get('ok') is not False and sql('SELECT name1 FROM contact WHERE id = 1') == 'Written after the password change',
              'Session lost its CSRF token or access after changing its own password')
        sql("UPDATE contact SET name1 = 'Auth Contact' WHERE id = 1")
        stolen = Browser()
        stolen.cookies = previous
        check(not authenticated(stolen), 'The session ID from before the password change was accepted')
        ended(second, 'password_changed')
        check(authenticated(other), 'A password change ended sessions of another account')
        # Administrators: setting another account's password ends its sessions; setting their own keeps the current one.
        reset_users()
        clerk, admin, admin_elsewhere = login('auth-clerk'), login('auth-admin', source='127.0.9.4'), login('auth-admin', source='127.0.9.5')
        status, _, page, _ = admin.request('POST', '/admin/user/edit/id/2', {'password': 'Vom Admin neu gesetzt 1'}, ajax=True)
        check(status == 200 and json.loads(page).get('ok') is not False, 'Administrator could not set a password')
        ended(clerk, 'password_changed')
        status, _, page, _ = admin.request('POST', '/admin/user/edit/id/1', {'password': 'Eigenes Admin Passwort 1'}, ajax=True)
        check(status == 200 and json.loads(page).get('ok') is not False and verifies('Eigenes Admin Passwort 1', stored(1)), 'Administrator could not set their own password')
        check(authenticated(admin) and admin.request('GET', '/admin/user/index')[0] == 200, 'Administrator was logged out by setting their own password')
        status, _, page, _ = admin.request('POST', '/admin/user/edit/id/2', {'name': 'Auth Clerk'}, ajax=True)
        check(status == 200 and json.loads(page).get('ok') is not False, 'Administrator lost the CSRF token after setting their own password')
        ended(admin_elsewhere, 'password_changed')
        # Deactivation and revoked permissions apply to running sessions with their next request.
        reset_users()
        clerk = login('auth-clerk')
        sql('UPDATE permission SET contacts = \'{"contact":[]}\' WHERE userid = 2')
        check(clerk.request('GET', '/contacts/contact/index')[0] in (302, 403), 'Revoked permission still applied to a running session')
        sql('UPDATE permission SET contacts = \'{"contact":["view","edit"]}\' WHERE userid = 2')
        check(authenticated(clerk), 'Restored permission did not apply')
        sql('UPDATE user SET activated = 0 WHERE id = 2')
        status, location, _, _ = clerk.request('GET', '/contacts/contact/index')
        check(status == 302 and '/users/user/login' in location, 'Deactivated account kept its session')
        sql('UPDATE user SET activated = 1 WHERE id = 2')
        check(not authenticated(clerk), 'Session of a deactivated account came back after reactivation')

    def section_browser():
        global browser_status
        if not shutil.which('chromedriver'):
            return
        spec = importlib.util.spec_from_file_location('auth_browser', root / 'tests/site/accessibility-http.py')
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        driver = module.WebDriver()
        base = f'http://localhost:{port}'

        def shot(name):
            if SHOTS:
                Path(SHOTS, name + '.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))

        def text():
            return driver.execute('return document.body.innerText')

        def submit_login(username, password):
            driver.command('DELETE', '/cookie')
            driver.navigate(base + '/users/user/login')
            check(driver.execute("return ['username', 'current-password'].join() === [...document.querySelectorAll('#user input[autocomplete]')].map(e => e.autocomplete).join()"),
                  'Login form lost its password manager hints')
            driver.execute("document.querySelector('[name=username]').value = arguments[0]; document.querySelector('[name=password]').value = arguments[1]; "
                           "window.dwSubmitted = true;", [username, password])
            driver.click('#user button[type=submit]')
            driver.wait("return !window.dwSubmitted && document.readyState === 'complete'", 10)

        def fill(document, actual, new):
            # The page saves by AJAX; the click runs after the script returns, so a following navigation cannot interrupt it.
            driver.execute(document + ".querySelector('[name=passwordactual]').value = arguments[0]; " + document + ".querySelector('[name=passwordnew]').value = arguments[1]; "
                           + document + ".querySelector('[name=passwordconfirm]').value = arguments[1]; var button = " + document + ".querySelector('button.password'); "
                           "setTimeout(function () { button.click(); });", [actual, new])

        try:
            # Default password: the change is required on a page of its own and then continues to the start page.
            for width in [1280, 390]:
                reset_users()
                driver.emulate_viewport(width)
                submit_login('auth-default', 'admin')
                check(driver.execute("return location.pathname") == '/users/user/password' and ('Standardpasswort' in text() or 'default password' in text()),
                      'Browser login with the default password did not show the required change')
                check(driver.execute('return document.documentElement.scrollWidth <= innerWidth'), f'Password page overflows at {width} px')
                shot(f'password-required-{width}')
                fill('document', 'admin', 'admin1234')
                driver.wait("return /15 Zeichen|15 characters/.test(document.querySelector('#messages').innerText)", 10)
                check(driver.execute("return location.pathname") == '/users/user/password', 'Weak replacement left the password page')
                shot(f'password-required-weak-{width}')
                fill('document', 'admin', 'Im Browser gesetztes Passwort')
                driver.wait("return /Betreiber hat den Wechsel|operator has not confirmed/.test(document.querySelector('#messages').innerText)", 10)
                check(verifies('admin', stored(8)), 'Default password replaced in the browser without the operator')
                shot(f'password-required-operator-{width}')
                (site / 'configs/password-change.txt').write_text(driver.execute("return document.getElementById('operator-code').textContent"))
                fill('document', 'admin', 'Im Browser gesetztes Passwort')
                driver.wait("return location.pathname !== '/users/user/password' && document.readyState === 'complete'", 10)
                check(verifies('Im Browser gesetztes Passwort', stored(8)) and driver.execute("return location.pathname") == '/index'
                      and driver.execute("return !!document.querySelector('meta[name=dewawi-csrf-token]') && !document.querySelector('[name=password]')"),
                      'Replacing the default password in the browser did not continue to the start page')
                shot(f'start-after-replacement-{width}')
            # The profile dialog still changes the password in its frame and closes.
            driver.emulate_viewport(1280)
            submit_login('auth-clerk', PASSWORD)
            driver.navigate(base + '/users/user/edit')
            driver.click('button.password.poplight')
            frame = "document.querySelector('iframe[src$=\"/users/user/password\"]').contentDocument"
            driver.wait(f"var d = {frame}; return d && d.readyState === 'complete' && !!d.querySelector('[name=passwordnew]') && !!document.querySelector('iframe[src$=\"/users/user/password\"]').offsetParent", 10)
            shot('profile-password-dialog')
            fill(frame, PASSWORD, 'Im Dialog gesetztes Passwort')
            driver.wait("return modalWindow.current === null", 10)
            check(driver.execute("return location.pathname") == '/users/user/edit' and verifies('Im Dialog gesetztes Passwort', stored(2)), 'Password dialog in the profile no longer closes after saving')
            # Repeated failures show the waiting time on the login page, which keeps the login name for the next attempt.
            reset_throttle()
            for number in range(6):
                submit_login('auth-admin', f'browser-wrong-{number}')
            check(('Zu viele fehlgeschlagene Anmeldeversuche' in text() or 'Too many failed login attempts' in text())
                  and driver.execute("return document.querySelector('[name=username]').value === 'auth-admin' && document.querySelector('[name=password]').value === ''"),
                  'Login limit message or form state wrong in the browser')
            # Messages sit inside the login box above the form, not over its fields.
            check(driver.execute("var m = document.getElementById('messages').getBoundingClientRect(), f = document.querySelector('#user').getBoundingClientRect(), "
                                 "b = document.getElementById('login').getBoundingClientRect(); return m.bottom <= f.top && m.top >= b.top && m.right <= b.right"),
                  'Login messages overlap the form')
            shot('login-limited')
            # An expired session leads to the login page, which says why, and the next login returns to the open page.
            reset_throttle()
            reset_users()
            driver.emulate_viewport(390)
            submit_login('auth-clerk', PASSWORD)
            driver.navigate(base + '/contacts/contact/edit/id/1')
            holder = Browser()
            holder.cookies['PHPSESSID'] = driver.command('GET', '/cookie/PHPSESSID')['value']
            age_session(holder, login=3600, seen=4 * 3600 + 60)
            driver.navigate(base + '/contacts/contact/edit/id/1')
            check(driver.execute("return location.pathname").startswith('/users/user/login') and ('Ihre Sitzung ist abgelaufen' in text() or 'Your session has expired' in text())
                  and driver.execute('return document.documentElement.scrollWidth <= innerWidth'), 'Browser was not told on a fitting login page that the session expired')
            shot('session-expired-390')
            driver.execute("document.querySelector('[name=username]').value = 'auth-clerk'; document.querySelector('[name=password]').value = arguments[0]; "
                           "window.dwSubmitted = true;", [PASSWORD])
            driver.click('#user button[type=submit]')
            driver.wait("return !window.dwSubmitted && document.readyState === 'complete'", 10)
            check(driver.execute("return location.pathname") == '/contacts/contact/edit/id/1' and not re.search('Sitzung ist abgelaufen|session has expired', text()),
                  'Login after an expired session did not return to the open page')
            driver.emulate_viewport(1280)
            browser_status = 'checked in Chromium'
        finally:
            driver.close()

    def section_logs():
        agent = 'Mozilla/5.0 (Synthetic Prüfung \U0001F680 '.encode() + b'\xff\xfe) ' + ('ä' * 300).encode()
        _, status, _, _, _ = attempt('auth-admin', PASSWORD, source='127.0.8.9', agent=agent)
        check(status == 302, 'Login with a long user agent failed')
        address, length = sql('SELECT remoteip, CHAR_LENGTH(useragent) FROM usertracking ORDER BY id DESC LIMIT 1').split('\t')
        check(address == '127.0.8.0' and int(length) <= 255, f'Login tracking keeps the full address or an unbounded user agent: {address} {length}')
        check(sql('SELECT useragent FROM usertracking ORDER BY id DESC LIMIT 1').startswith('Mozilla/5.0 (Synthetic Prüfung'), 'Login tracking lost the readable user agent')
        check(all(value.endswith('.0') for value in sql('SELECT DISTINCT remoteip FROM usertracking').split()), 'Login tracking stored a full address')
        logs = (php_log.read_text() if php_log.exists() else '') + (work / 'error.log').read_text()
        logs += ''.join(path.read_text(errors='replace') for path in (site / 'logs').rglob('*') if path.is_file())
        for line in ['DEWAWI security: login failed for user 2 from 127.0.0.1', 'DEWAWI security: login failed for an unknown account from 127.0.0.1',
                     'DEWAWI security: login limited for user 2 from 127.0.0.1', 'DEWAWI security: login limited for user 1 from 127.0.6.21', 'DEWAWI security: login limited for an unknown account from 127.0.0.3']:
            check(line in logs, 'Security event not logged: ' + line)
        check(logs.count('login limited') < 15 and 'login limited for user 1 from 127.0.7.1' not in logs, 'Every refused login was logged instead of each restriction once')
        leaked = sorted(secret for secret in secrets if len(secret) >= 8 and secret in logs)
        check(not leaked, f'{len(leaked)} passwords, tokens or session ids were logged')
        check(not re.search(r'auth-unknown|nobody@example|distributed-guess|shared-address-guess', logs), 'Entered login names or passwords were logged')
        problems = [line for line in logs.splitlines() if re.search(r'PHP (?:Warning|Notice|Fatal|Parse|Deprecated)', line)]
        check(not problems, 'PHP problems logged: ' + '\n'.join(problems[:5]))

    failures = []
    for section in [section_login_csrf, section_uniform_failures, section_login_targets, section_hashes, section_throttle,
                    section_password_change, section_admin_password, section_user_admin, section_operator, section_client_hierarchy, section_user_browser, section_mail_checks, section_default_password, section_sessions, section_browser, section_logs]:
        reset_throttle()
        reset_users()
        try:
            section()
        except Exception as error:
            if not REPORT:
                raise
            failures.append(f'{section.__name__}: {type(error).__name__}: {str(error)[:400]}')
            traceback.print_exc(limit=1)
    if failures:
        raise SystemExit('FAILED sections:\n' + '\n'.join(failures))
    print(f'PASS: {checks} Apache login checks: login CSRF, uniform failures and timing, safe login targets, legacy and outdated hashes with '
          f'conditional rehash, attempt limits per account and address including parallel and distributed attempts, password changes, '
          f'required replacement of default passwords, session fixation, logout, server-side session limits, remember-me, ended sessions after '
          f'password changes, deactivation and revoked permissions, full and partial saves of accounts, home tenant choices and moves with return to the list, released locks and tenant isolation, '
          f'checks of existing messages ended by deactivation, deletion or another home tenant, '
          f'and logs; browser flows {browser_status}, user administration {user_browser_status}')
finally:
    if server is not None:
        os.killpg(server.pid, 15)
        server.wait(timeout=20)
    if database is not None:
        database.terminate()
        database.wait(timeout=20)
    shutil.rmtree(work)
