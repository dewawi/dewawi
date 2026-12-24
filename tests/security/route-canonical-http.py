#!/usr/bin/env python3
"""Real routing, ACL, CSRF and dispatch of canonical and non-canonical route names through isolated Apache, PHP and MariaDB."""
import grp
import http.client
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
MARKER = 'synthetic-route-log-marker'
PASSWORD = 'isolated-route-test-only'
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


# Dispatcher checks; a private case-insensitive tmpfs adds the "lo-g" filesystem case where the kernel allows it.
unit = str(Path(__file__).with_name('route-canonical.php'))
with tempfile.TemporaryDirectory(prefix='dewawi-route-casefold-') as folded:
    mount = 'mount -t tmpfs -o casefold tmpfs "$1" && chattr +F "$1"'
    casefold = subprocess.run(['unshare', '-rm', 'sh', '-c', mount, 'sh', folded], capture_output=True).returncode == 0
    command = ['unshare', '-rm', 'sh', '-c', mount + ' && DEWAWI_CASEFOLD_DIR="$1" exec php "$2"', 'sh', folded, unit] if casefold else ['php', unit]
    result = subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True)
    print(result.stdout, end='', flush=True)
    if result.returncode:
        raise SystemExit(result.returncode)

work = Path(tempfile.mkdtemp(prefix='dewawi-route-canonical-'))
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
    subprocess.run(client + ['-e', 'CREATE DATABASE dewawi_route_test CHARACTER SET utf8mb4'], check=True)
    for name in ['structure.sql', 'data.sql']:
        with open(root / 'install/config' / name, 'rb') as sql:
            subprocess.run(client + ['dewawi_route_test'], stdin=sql, check=True)
    password = subprocess.check_output(['php', '-r', f"echo password_hash('{PASSWORD}', PASSWORD_DEFAULT);"], text=True)

    def sql(statement):
        return subprocess.run(client + ['dewawi_route_test', '-e', statement], check=True, capture_output=True, text=True).stdout.strip()

    # Synthetic tenant 1: active administrator, operator of the installation, clerk with contact and quote permissions only, one contact, one website.
    sql(f"""UPDATE user SET username = 'route-admin', password = '{password}', email = 'admin@example.invalid' WHERE id = 1;
        INSERT INTO user (id, username, password, name, email, admin, clientid, activated, deleted) VALUES (2, 'route-clerk', '{password}', 'Route Clerk', 'clerk@example.invalid', 0, 1, 1, 0);
        INSERT INTO user (id, username, password, name, email, admin, systemoperator, clientid, activated, deleted) VALUES (3, 'route-operator', '{password}', 'Route Operator', 'operator@example.invalid', 1, 1, 1, 1, 0);
        INSERT INTO permission (id, userid, clientid, `default`, contacts, sales, deleted) VALUES (2, 2, 1, '{{"index":["view"]}}', '{{"contact":["view","edit"]}}', '{{"quote":["view","edit"]}}', 0);
        INSERT INTO permission (id, userid, clientid, `default`, contacts, deleted) VALUES (3, 3, 1, '{{"index":["view"]}}', '{{"contact":["view"]}}', 0);
        INSERT INTO contact (id, contactid, catid, name1, clientid, deleted) VALUES (1, 1001, 0, 'Route Contact', 1, 0);
        INSERT INTO shop (id, url, title, clientid, activated, deleted, catalogenabled, indexable) VALUES (5, 'http://shop.example.invalid', 'Route Shop', 1, 1, 0, 1, 1);""")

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
                                               'resources.db.params.password = ""\nresources.db.params.dbname = dewawi_route_test\nresources.db.params.charset = utf8mb4\n')
    # The eBay log of tenant 1; opencart.log stays on older installations after the OpenCart connector was removed and
    # must stay unreachable.
    for name in ['ebay-1.log', 'opencart.log']:
        (site / 'logs' / name).write_text(MARKER + '\n')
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

    def rejections():
        # One line per refusal (ErrorController); the Acl refuses non-canonical names with a router exception.
        return php_log.read_text().count('(Zend_Controller_Router_Exception)') if php_log.exists() else 0

    class Browser:
        def __init__(self):
            self.cookies = {}
            self.csrf = None

        def request(self, method, path, fields=None, ajax=False, csrf=True, host='localhost'):
            headers = {'Host': host, 'User-Agent': 'DEWAWI isolated route test'}
            if self.cookies:
                headers['Cookie'] = '; '.join(f'{name}={value}' for name, value in self.cookies.items())
            if ajax:
                headers['X-Requested-With'] = 'XMLHttpRequest'
            if csrf and self.csrf:
                headers['X-DEWAWI-CSRF'] = self.csrf
            body = None
            if method == 'POST':
                body = urlencode(fields or {}, doseq=True)
                headers['Content-Type'] = 'application/x-www-form-urlencoded'
            connection = http.client.HTTPConnection('127.0.0.1', port, timeout=30)
            connection.request(method, path, body, headers)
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
            return response.status, response.getheader('Location') or '', payload

    def login(username):
        browser = Browser()
        status, _, page = browser.request('GET', '/users/user/login')
        token = re.search(r'name="_csrf" value="([a-f0-9]{64})"', page)
        check(status == 200 and 'name="password"' in page and token, 'Login form unavailable')
        status, location, _ = browser.request('POST', '/users/user/login', {'_csrf': token.group(1), 'username': username, 'password': PASSWORD, 'stayLoggedIn': '0'})
        check(status == 302 and '/users/user/login' not in location, f'Login failed for {username}: {status} {location}')
        status, _, _ = browser.request('GET', '/contacts/contact/index')
        check(status == 200 and browser.csrf, f'Authenticated page or CSRF token unavailable for {username}')
        return browser

    def rejected(browser, method, path, ajax=False, csrf=True, fields=None):
        before = rejections()
        status, location, page = browser.request(method, path, fields or ({'probe': '1'} if method == 'POST' else None), ajax=ajax, csrf=csrf)
        check(status == 404 and not location and rejections() == before + 1 and MARKER not in page, f'Non-canonical route was not a 404: {method} {path}: {status} {location}')
        if ajax:
            check(json.loads(page) == {'ok': False, 'message': 'Page not found'}, f'AJAX 404 is not the standard JSON error: {path}')
        else:
            check(re.search(r'<h2>(?:Seite nicht gefunden|Page not found)</h2>', page) is not None, f'HTML 404 is not the standard error page: {path}')
        return page

    def accepted(browser, method, path, status_expected, ajax=False, csrf=True, fields=None, host='localhost'):
        before = rejections()
        status, location, page = browser.request(method, path, fields, ajax=ajax, csrf=csrf, host=host)
        check(rejections() == before and status == status_expected, f'Canonical route changed: {method} {path}: {status} {location}')
        return location, page

    def contact():
        return sql('SELECT name1 FROM contact WHERE id = 1')

    variants = ['/ebay/Log/index', '/ebay/LOG/index', '/ebay/log-/index', '/ebay/l_og/index', '/EBAY/log/index', '/Ebay/log',
                '/shops/Log/index', '/shops/LOG/index', '/shops/log-/index', '/admin/User/index', '/Admin/user/index', '/admin/user/Index',
                '/admin/Updates/index', '/mail/Index/index', '/default/Trash/add', '/Users/user/login', '/users/User/login', '/users/user/LOGIN']

    # Guests: login, public routes and the login redirect keep working; spellings never reach a controller.
    guest = Browser()
    accepted(guest, 'GET', '/users/user/login', 200)
    location, _ = accepted(guest, 'GET', '/contacts/contact/index', 302)
    check(location.endswith('/users/user/login/url/contacts%7Ccontact%7Cindex'), 'Guest login redirect changed: ' + location)
    # Amazon SNS posts bounces and complaints without a session: the webhook answers itself (400 without a message) and
    # only accepts messages signed for a configured topic; other methods keep the login redirect.
    accepted(guest, 'POST', '/email-delivery', 400, csrf=False)
    accepted(guest, 'POST', '/campaigns/feedback', 400, csrf=False)
    accepted(guest, 'GET', '/email-delivery', 302)
    topic = 'arn:aws:sns:eu-central-1:000000000000:dewawi-route-test'
    sql(f"""UPDATE config SET sesfeedbacktopicarn = '{topic}' WHERE clientid = 1;
        INSERT INTO emailmessage (id, contactid, module, controller, documentid, recipient, subject, response, clientid, deleted)
        VALUES (1, 1, 'contacts', 'contact', 1, 'route.recipient@example.invalid', 'Route message', 'sent', 1, 0);""")

    def delivery(payload):
        # Raw JSON as SNS sends it; the certificate URL is never on an SNS host, so nothing leaves the machine.
        connection = http.client.HTTPConnection('127.0.0.1', port, timeout=30)
        connection.request('POST', '/email-delivery', json.dumps(payload), {'Host': 'localhost', 'Content-Type': 'text/plain; charset=UTF-8'})
        response = connection.getresponse()
        body = response.read()
        connection.close()
        return response.status, response.getheader('Location') or '', body

    state = lambda: sql("SELECT CONCAT_WS('|', response, COALESCE(providermessageid, ''), COALESCE(deliverystatus, ''), (SELECT COUNT(*) FROM email_suppression)) FROM emailmessage WHERE id = 1")
    before = state()
    bounce = json.dumps({'notificationType': 'Bounce', 'mail': {'messageId': 'route-provider-1', 'headers': [{'name': 'X-DEWAWI-Emailmessage-ID', 'value': '1'}]},
                         'bounce': {'bounceType': 'Permanent', 'bouncedRecipients': [{'emailAddress': 'route.recipient@example.invalid'}]}})
    forged = {'Type': 'Notification', 'MessageId': 'route-1', 'TopicArn': topic, 'Message': bounce, 'Timestamp': '2026-12-20T00:00:00.000Z',
              'SignatureVersion': '1', 'Signature': 'AAAA', 'SigningCertURL': 'https://sns.eu-central-1.amazonaws.com.example.invalid/SimpleNotificationService-x.pem'}
    for name, payload, expected in [('unknown topic', dict(forged, TopicArn=topic + '-other'), 403), ('forged signature', forged, 403),
                                    ('unsigned', {key: value for key, value in forged.items() if key != 'Signature'}, 403), ('no topic', {'Type': 'Notification'}, 400)]:
        status, location, _ = delivery(payload)
        check(status == expected and not location, f'SNS webhook answered {status} {location} for {name}')
    check(state() == before, 'Unverified SNS message changed the delivery state or the suppression list')
    accepted(guest, 'GET', '/library/FileManager/dialog.php', 403)
    for path in variants:
        rejected(guest, 'GET', path)
        rejected(guest, 'POST', path, ajax=True, csrf=False)

    # Clerk without eBay, shop log, administration and mail rights.
    clerk = login('route-clerk')
    accepted(clerk, 'GET', '/contacts/contact/edit/id/1', 200)
    _, page = accepted(clerk, 'POST', '/contacts/contact/edit/id/1', 200, ajax=True, fields={'name1': 'Auto-saved contact'})
    check(json.loads(page)['ok'] is True and contact() == 'Auto-saved contact', 'Regular auto-save failed')
    accepted(clerk, 'POST', '/contacts/contact/edit/id/1', 403, ajax=True, csrf=False, fields={'name1': 'Without token'})
    check(contact() == 'Auto-saved contact', 'Auto-save without CSRF token changed the contact')
    for path in ['/contacts/contact/EDIT/id/1', '/contacts/contact/Edit/id/1', '/contacts/Contact/edit/id/1', '/Contacts/contact/edit/id/1']:
        for csrf in [True, False]:
            rejected(clerk, 'POST', path, ajax=True, csrf=csrf, fields={'name1': 'Variant spelling'})
    check(contact() == 'Auto-saved contact', 'Variant spelling changed the contact')
    for path in ['/ebay/log/index', '/admin/user/index', '/admin/updates/index']:
        _, page = accepted(clerk, 'GET', path, 403)
        check(MARKER not in page, 'Restricted log content returned: ' + path)
    # Shop log and shop accounts were removed with the OpenCart connector: nobody reaches them.
    for path in ['/shops/log/index', '/shops/account/index', '/shops/account/edit/id/1']:
        _, page = accepted(clerk, 'GET', path, 404)
        check(MARKER not in page, 'Removed shop page answered: ' + path)
    accepted(clerk, 'POST', '/tasks/task/delete', 403, ajax=True, fields={'id': '1'})
    for path in variants + ['/ebay/Log/index/id/1', '/shops/Log/search', '/tasks/task/DELETE', '/tasks/task/de_lete', '/mail/mailbox/Index']:
        rejected(clerk, 'GET', path)
        rejected(clerk, 'POST', path, ajax=True)
    # On a case-sensitive filesystem "lo-g" names a missing LogController class file and stays the dispatcher's 404.
    status, _, page = clerk.request('GET', '/ebay/lo-g/index')
    check(status == 404 and MARKER not in page, 'Hyphenated controller spelling reached the eBay log')
    accepted(clerk, 'POST', '/users/user/logout', 302, fields={})
    accepted(clerk, 'GET', '/contacts/contact/index', 302)

    # Administrators keep the logs, administration and system updates under their exact names only.
    admin = login('route-admin')
    _, page = accepted(admin, 'GET', '/ebay/log/index', 200)
    check(MARKER in page, 'Administrator lost eBay log access')
    for path in ['/shops/log/index', '/shops/account/index', '/shops/account/add', '/shops/account/edit/id/1']:
        for method in ['GET', 'POST']:
            # Creating needs POST before any controller is looked up, so a GET of add stays 405.
            expected = 405 if method == 'GET' and path.endswith('/add') else 404
            _, page = accepted(admin, method, path, expected, ajax=method == 'POST', fields={'probe': '1'} if method == 'POST' else None)
            check(MARKER not in page, 'Removed shop page answered the administrator: ' + path)
    operator = login('route-operator')
    _, page = accepted(operator, 'GET', '/ebay/log/index', 200)
    check(MARKER in page, 'Operator lost eBay log access')
    for path in ['/shops/log/index', '/shops/account/index']:
        _, page = accepted(operator, 'GET', path, 404)
        check(MARKER not in page, 'Removed shop page answered the operator: ' + path)
    accepted(admin, 'GET', '/admin/user/index', 200)
    accepted(admin, 'GET', '/admin/updates/index', 200)
    accepted(admin, 'GET', '/mail/index/index', 200)
    for path in variants:
        rejected(admin, 'GET', path)
        rejected(admin, 'POST', path, ajax=True)

    # Website routes on a site host are unchanged.
    visitor = Browser()
    accepted(visitor, 'GET', '/robots.txt', 200, host='shop.example.invalid')
    accepted(visitor, 'GET', '/sitemap.xml', 200, host='shop.example.invalid')
    problems = [line for line in php_log.read_text().splitlines() if re.search(r'PHP (?:Warning|Notice|Fatal|Parse)', line)]
    check(not problems, 'PHP problems logged: ' + '\n'.join(problems[:5]))
    print(f'PASS: {checks} Apache route checks: canonical guest, clerk and administrator routes, auto-save, CSRF, login and logout unchanged; '
          f'non-canonical spellings answered with 404 before ACL, CSRF and dispatch; case-insensitive filesystem {"checked" if casefold else "NOT checked (casefold tmpfs unavailable)"}')
finally:
    if server is not None:
        os.killpg(server.pid, 15)
        server.wait(timeout=20)
    if database is not None:
        database.terminate()
        database.wait(timeout=20)
    shutil.rmtree(work)
