#!/usr/bin/env python3
"""Contact email suppression end to end through isolated Apache, PHP and MariaDB: the real index.php, Bootstrap, plugin
chain (ACL, CSRF) and contact edit page; editors, readers, administrators with view only, other tenants, invalid IDs,
missing tokens and the operation in Chromium at 1280 and 390 px. Synthetic data only, nothing leaves the loopback."""
import grp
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
PASSWORD = 'isolated-suppression-test-only'
DATABASE = 'dewawi_suppression_app_test'
ADDRESS = 'kunde@example.invalid'
browser_status = 'NOT checked (chromedriver unavailable)'
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-suppression-app-'))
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
        return subprocess.run(client + [DATABASE, '-e', statement], check=True, capture_output=True, text=True).stdout.rstrip('\n')

    # Tenant 1 owns contact 100 and its address; tenant 2 stores the same address for its own contact 200.
    # Users: 1 editor, 2 reader, 3 administrator with view only (tenant 1), 4 editor of tenant 2.
    modern = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', PASSWORD], check=True, capture_output=True, text=True).stdout
    contacts = lambda rights: json.dumps({'contact': rights})
    statements = ["SET SESSION sql_mode = ''", 'DELETE FROM permission', 'DELETE FROM user', 'DELETE FROM client WHERE id <> 1',
                  "INSERT INTO client (id, parentid, company, deleted) VALUES (2, 0, 'Second tenant', 0)"]
    for ident, username, admin, tenant, rights in [(1, 'suppression-editor', 0, 1, ['view', 'edit']), (2, 'suppression-reader', 0, 1, ['view']),
                                                   (3, 'suppression-admin', 1, 1, ['view']), (4, 'suppression-foreign', 0, 2, ['view', 'edit'])]:
        statements.append(f"INSERT INTO user (id, username, password, name, email, admin, clientid, activated, deleted) VALUES ({ident}, '{username}', '{modern}', 'User {ident}', 'user{ident}@example.invalid', {admin}, {tenant}, 1, 0)")
        statements.append(f"""INSERT INTO permission (userid, clientid, `default`, contacts, deleted) VALUES ({ident}, {tenant}, '{{"index":["view"]}}', '{contacts(rights)}', 0)""")
    for ident, tenant in [(100, 1), (200, 2)]:
        statements.append(f"INSERT INTO contact (id, contactid, catid, name1, clientid, deleted) VALUES ({ident}, {ident}, 0, 'Synthetic contact {ident}', {tenant}, 0)")
        statements.append(f"INSERT INTO email (module, controller, parentid, email, password, clientid, deleted) VALUES ('contacts', 'contact', {ident}, '{ADDRESS}', 'synthetic', {tenant}, 0)")
    sql('; '.join(statements))
    OWN = int(sql("SELECT id FROM email WHERE clientid = 1"))
    FOREIGN = int(sql("SELECT id FROM email WHERE clientid = 2"))

    def state():
        return sql('SELECT id, suppressed, IFNULL(suppressionreason, "") FROM email ORDER BY id; '
                   'SELECT clientid, email, active, reason, IFNULL(suppressedby, ""), IFNULL(releasedby, ""), IFNULL(releasereason, "") FROM email_suppression ORDER BY clientid, email; '
                   'SELECT clientid, email, action, IFNULL(reason, ""), createdby FROM email_suppression_event ORDER BY id')

    def flags():
        return dict((int(ident), (value, reason)) for ident, value, reason in (line.split('\t') for line in sql('SELECT id, suppressed, IFNULL(suppressionreason, "") FROM email').splitlines()))

    def events():
        lines = sql('SELECT clientid, action, IFNULL(reason, ""), createdby FROM email_suppression_event ORDER BY id').splitlines()
        return [tuple(line.split('\t')) for line in lines]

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

    class Browser:
        def __init__(self):
            self.cookies = {}
            self.csrf = None
            self.token = None

        def request(self, method, path, fields=None, headers=None, error=False):
            sent = {'Host': 'localhost', 'User-Agent': 'DEWAWI isolated suppression test', **(headers or {})}
            if self.cookies:
                sent['Cookie'] = '; '.join(f'{name}={value}' for name, value in self.cookies.items())
            body = None
            if fields is not None:
                body = urlencode(fields, doseq=True)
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
            check(error or response.status != 500, f'Application error for {method} {path}: {payload[:300]} {php_log.read_text()[-2000:] if php_log.exists() else ""}')
            return response.status, response.getheader('Location') or '', payload

        # The request global.js sends: AJAX, session token in the header, suppression token in the form.
        def suppression(self, fields, method='POST', header=True, error=False):
            headers = {'X-Requested-With': 'XMLHttpRequest'}
            if header:
                headers['X-DEWAWI-CSRF'] = self.csrf if header is True else header
            if method == 'GET':
                return self.request('GET', '/contacts/email/suppression?' + urlencode(fields), None, headers)
            return self.request('POST', '/contacts/email/suppression', fields, headers, error)

    def login(username):
        browser = Browser()
        status, _, page = browser.request('GET', '/users/user/login')
        token = re.search(r'name="_csrf" value="([a-f0-9]{64})"', page)
        status, location, page = browser.request('POST', '/users/user/login', {'username': username, 'password': PASSWORD, 'stayLoggedIn': '0', '_csrf': token.group(1) if token else ''})
        check(status == 302 and '/users/user/login' not in location, f'Login failed for {username}: {status} {location}')
        return browser

    def contact_page(browser, contact=100):
        status, _, page = browser.request('GET', f'/contacts/contact/edit/id/{contact}')
        control = re.search(r'<button[^>]*data-email-suppression="1"[^>]*>', page)
        if control:
            browser.token = re.search(r'data-csrf="([a-f0-9]{64})"', control.group(0)).group(1)
        return status, page, control.group(0) if control else ''

    editor, reader, admin, foreign = login('suppression-editor'), login('suppression-reader'), login('suppression-admin'), login('suppression-foreign')

    # The real contact edit page offers the control for the stored address, with both tokens.
    status, page, control = contact_page(editor)
    check(status == 200 and f'data-email-id="{OWN}"' in control and 'data-operation="suppress"' in control and editor.token and editor.csrf, f'Editor contact page without suppression control: {status} {control}')
    check(f'data-email-id="{FOREIGN}"' not in page, 'Address of another tenant shown on the contact page')
    # Users without the edit permission are sent away from the edit page and never get the control; the other tenant
    # gets it only for its own contact, with the tokens of its own session, so its refusals come from the tenant check.
    for browser in [reader, admin]:
        status, _, control = contact_page(browser)
        check(status == 302 and not control, f'Contact edit page offered without the edit permission: {status}')
        browser.request('GET', '/contacts/contact/index')
        check(browser.csrf, 'No session token for a user with view permission')
        browser.token = editor.token
    status, page, control = contact_page(foreign, 100)
    check(not control and f'data-email-id="{OWN}"' not in page, 'Contact of another tenant opened')
    status, page, control = contact_page(foreign, 200)
    check(status == 200 and f'data-email-id="{FOREIGN}"' in control and foreign.token and foreign.token != editor.token, f'Other tenant contact page without own control: {status}')

    def fields(browser, ident=OWN, operation='suppress', reason=''):
        return {'id': ident, 'operation': operation, 'reason': reason, 'csrf': browser.token}

    # Refused requests: none may change an address, a suppression or the history.
    before = state()
    guest = Browser()
    status, _, page = guest.request('GET', '/users/user/login')
    guest.token = editor.token
    cases = [
        ('reader (view only)', reader, fields(reader), {}, 403),
        ('administrator with view only', admin, fields(admin), {}, 403),
        ('editor of another tenant, own tenant address', foreign, fields(foreign), {}, 400),
        ('address of another tenant', editor, fields(editor, FOREIGN), {}, 400),
        ('id as text', editor, fields(editor, 'x'), {}, 400),
        ('id zero', editor, fields(editor, 0), {}, 400),
        # The base controller rejects a negative id in its attachment directory check before any action runs.
        ('negative id', editor, fields(editor, -OWN), {'error': True}, 500),
        ('unknown id', editor, fields(editor, 999999), {}, 400),
        ('id as list', editor, {'id[]': [OWN], 'operation': 'suppress', 'reason': '', 'csrf': editor.token}, {}, 400),
        ('missing id', editor, {'operation': 'suppress', 'reason': '', 'csrf': editor.token}, {}, 400),
        ('invalid operation', editor, fields(editor, OWN, 'delete'), {}, 400),
        ('release without reason', editor, fields(editor, OWN, 'release', '   '), {}, 400),
        ('missing suppression token', editor, {'id': OWN, 'operation': 'suppress', 'reason': ''}, {}, 400),
        ('invalid suppression token', editor, {**fields(editor), 'csrf': 'f' * 64}, {}, 400),
        ('missing session token', editor, fields(editor), {'header': False}, 403),
        ('invalid session token', editor, fields(editor), {'header': 'e' * 64}, 403),
        ('GET', editor, fields(editor), {'method': 'GET'}, 405),
    ]
    for name, browser, data, options, expected in cases:
        status, _, body = browser.suppression(data, **options)
        check(status == expected, f'{name}: status {status}, expected {expected}: {body[:200]}')
        check(status != 500 or json.loads(body) == {'ok': False, 'message': 'Application error'}, f'{name}: error details exposed: {body[:200]}')
        check(state() == before, f'{name}: state or history changed')
    status, location, _ = guest.suppression(fields(guest), header=editor.csrf)
    check(status in (302, 401, 403) and state() == before, f'Guest request not refused: {status} {location}')

    # Editor: suppress through the real route; the same address of the other tenant stays unchanged.
    status, _, body = editor.suppression(fields(editor))
    check(status == 200 and json.loads(body) == {'ok': True}, f'Editor suppression: {status} {body[:200]}')
    check(flags() == {OWN: ('1', 'manual'), FOREIGN: ('0', '')}, 'Suppression flags: ' + json.dumps(flags()))
    check(events() == [('1', 'suppress', 'manual', '1')], 'Suppression history: ' + json.dumps(events()))
    status, _, control = contact_page(editor)
    check('data-operation="release"' in control, 'Contact page does not offer the release after suppression')
    # A suppression is never lifted by a reader, without a reason or by another tenant.
    before = state()
    for name, browser, data, expected in [('reader release', reader, fields(reader, OWN, 'release', 'Synthetic reason'), 403),
                                          ('empty reason', editor, fields(editor, OWN, 'release', ''), 400),
                                          ('other tenant release', foreign, fields(foreign, OWN, 'release', 'Synthetic reason'), 400)]:
        status, _, _ = browser.suppression(data)
        check(status == expected and state() == before, f'{name}: status {status}, expected {expected}')
    status, _, body = editor.suppression(fields(editor, OWN, 'release', 'Synthetic consent renewed'))
    check(status == 200 and json.loads(body) == {'ok': True} and flags() == {OWN: ('0', ''), FOREIGN: ('0', '')}, f'Release with reason: {status} {body[:200]}')
    check(events()[-1] == ('1', 'release', 'Synthetic consent renewed', '1'), 'Release history: ' + json.dumps(events()))
    # The other tenant changes only its own copy of the same address.
    status, _, _ = foreign.suppression(fields(foreign, FOREIGN))
    check(status == 200 and flags() == {OWN: ('0', ''), FOREIGN: ('1', 'manual')}, 'Other tenant suppression')
    check(foreign.suppression(fields(foreign, FOREIGN, 'release', 'Synthetic foreign reason'))[0] == 200 and flags()[FOREIGN] == ('0', ''), 'Other tenant release')

    # Browser: the existing operation on the real contact edit page, confirmation and reason prompt, reload.
    def section_browser():
        global browser_status
        if not shutil.which('chromedriver'):
            return
        spec = importlib.util.spec_from_file_location('suppression_browser', root / 'tests/site/accessibility-http.py')
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        driver = module.WebDriver()
        base = f'http://localhost:{port}'
        button = f"document.querySelector('[data-email-suppression][data-email-id=\"{OWN}\"]')"
        try:
            driver.navigate(base + '/users/user/login')
            driver.execute("document.querySelector('[name=username]').value = 'suppression-editor'; document.querySelector('[name=password]').value = arguments[0]; window.dwSubmitted = true;", [PASSWORD])
            driver.click('#user button[type=submit]')
            driver.wait("return !window.dwSubmitted && document.readyState === 'complete'", 10)
            for width in [1280, 390]:
                driver.emulate_viewport(width)
                count = len(events())

                def operate(answer, prompt, reload):
                    # A reload is the success signal of global.js; the marker vanishes with the old page.
                    driver.execute(f"window.confirm = () => {json.dumps(answer)}; window.prompt = () => {json.dumps(prompt)}; window.dwOldPage = true; {button}.click();")
                    if reload:
                        driver.wait(f"return !window.dwOldPage && document.readyState === 'complete' && !!{button}", 10)
                    else:
                        time.sleep(0.5)

                driver.navigate(base + '/contacts/contact/edit/id/100')
                driver.wait(f"return document.readyState === 'complete' && !!{button}", 10)
                check(driver.execute(f"var b = {button}; b.scrollIntoView({{block: 'center'}}); var r = b.getBoundingClientRect(); return b.dataset.operation === 'suppress' && r.width > 0 && r.left >= 0 && r.right <= innerWidth + 1"),
                      f'{width} px: suppression control not offered or outside the viewport')
                operate(False, None, False)
                check(driver.execute(f'return {button}.dataset.operation') == 'suppress' and len(events()) == count, f'{width} px: cancelled suppression changed something')
                operate(True, None, True)
                check(driver.execute(f'return {button}.dataset.operation') == 'release' and flags()[OWN] == ('1', 'manual'), f'{width} px: suppression not stored or not shown after reload')
                operate(True, '   ', False)
                check(driver.execute(f'return {button}.dataset.operation') == 'release' and flags()[OWN] == ('1', 'manual'), f'{width} px: empty reason released the address')
                operate(True, f'Synthetic browser reason {width}', True)
                check(driver.execute(f'return {button}.dataset.operation') == 'suppress' and flags()[OWN] == ('0', ''), f'{width} px: release not stored or not shown after reload')
                check(events()[count:] == [('1', 'suppress', 'manual', '1'), ('1', 'release', f'Synthetic browser reason {width}', '1')], f'{width} px: history ' + json.dumps(events()[count:]))
            browser_status = 'checked in Chromium at 1280 and 390 px'
        finally:
            driver.close()

    section_browser()
    log = php_log.read_text() if php_log.exists() else ''
    check('Fatal error' not in log and 'Uncaught' not in log, 'PHP errors: ' + log[-2000:])
    print(f'PASS: {checks} contact email suppression checks through index.php, Bootstrap, ACL, CSRF and the contact edit page: '
          f'editor, reader, administrator with view only, other tenant, invalid IDs and tokens, GET; browser {browser_status}')
finally:
    if server and server.poll() is None:
        os.killpg(server.pid, 15)
        server.wait(timeout=10)
    if database and database.poll() is None:
        database.terminate()
        database.wait(timeout=30)
    shutil.rmtree(work, ignore_errors=True)
