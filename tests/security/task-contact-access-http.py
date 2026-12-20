#!/usr/bin/env python3
"""Contact data in new tasks through isolated Apache, PHP and MariaDB: the real index.php, Bootstrap, ACL and CSRF chain.
A task copies a contact's names, addresses and VAT ID only for users with the contact read permission; readers, editors,
other tenants, child tenants sharing the parent's contacts, administrators without contact rights, invalid IDs, missing
tokens, GET and AJAX; the new task flow in Chromium at 1280 and 390 px. Synthetic data only, nothing leaves the loopback."""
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
PASSWORD = 'isolated-task-contact-test-only'
DATABASE = 'dewawi_task_contact_test'
# Values that only the contact read permission may copy into a task.
SECRETS = ['Synthetic Customer GmbH', 'Rechnungsweg 1', 'Lagerweg 2', 'DE-SYN-100', '+49 30 0000 100']
browser_status = 'NOT checked (chromedriver unavailable)'
history_status = 'not observed'
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-task-contact-'))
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

    # Tenant 1 owns contact 100; tenant 2 is its child and shares its contacts; tenant 3 is unrelated and owns contact 300.
    modern = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', PASSWORD], check=True, capture_output=True, text=True).stdout
    statements = ["SET SESSION sql_mode = ''", 'DELETE FROM permission', 'DELETE FROM user', 'DELETE FROM client WHERE id <> 1',
                  "INSERT INTO client (id, parentid, company, deleted) VALUES (2, 1, 'Child tenant', 0), (3, 0, 'Other tenant', 0)",
                  "INSERT INTO currency (code, name, symbol, ordering, clientid, deleted) VALUES ('EUR', 'Euro', 'EUR', 0, 2, 0), ('EUR', 'Euro', 'EUR', 0, 3, 0)"]
    users = {'editor': (1, 0, '["view","edit","add"]'), 'reader': (1, 0, '["view"]'), 'nocontact': (1, 0, '[]'), 'admin': (1, 1, None),
             'foreign': (3, 0, '["view"]'), 'child': (2, 0, '["view"]'), 'childnone': (2, 0, '[]')}
    for ident, (name, (tenant, admin, rights)) in enumerate(users.items(), 1):
        contacts = 'NULL' if rights is None else f"""'{{"contact":{rights}}}'"""
        statements.append(f"INSERT INTO user (id, username, password, name, email, admin, clientid, activated, deleted) VALUES ({ident}, 'task-{name}', '{modern}', 'User {ident}', 'user{ident}@example.invalid', {admin}, {tenant}, 1, 0)")
        statements.append(f"""INSERT INTO permission (userid, clientid, `default`, contacts, deleted) VALUES ({ident}, {tenant}, '{{"index":["view"]}}', {contacts}, 0)""")
    statements += [
        "INSERT INTO contact (id, contactid, catid, name1, vatin, currency, clientid, deleted) VALUES (100, 5100, 0, 'Synthetic Customer GmbH', 'DE-SYN-100', 'EUR', 1, 0), (300, 5300, 0, 'Other Tenant AG', 'XX-OTHER-300', 'EUR', 3, 0)",
        "INSERT INTO address (module, controller, parentid, type, name1, street, postcode, city, country, phone, ordering, clientid, deleted) VALUES "
        "('contacts', 'contact', 100, 'billing', '', 'Rechnungsweg 1', '10115', 'Berlin', 'DE', '', 1, 1, 0), "
        "('contacts', 'contact', 100, 'shipping', 'Synthetic Warehouse', 'Lagerweg 2', '10117', 'Berlin', 'DE', '+49 30 0000 100', 2, 1, 0), "
        "('contacts', 'contact', 300, 'billing', '', 'Fremdweg 3', '80331', 'Muenchen', 'DE', '', 1, 3, 0)",
    ]
    sql('; '.join(statements))

    def tasks():
        rows = sql('SELECT id, clientid, IFNULL(contactid, 0), IFNULL(billingname1, ""), IFNULL(billingstreet, ""), IFNULL(shippingstreet, ""), IFNULL(shippingphone, ""), IFNULL(vatin, "") FROM task ORDER BY id')
        return [line.split('\t') for line in rows.splitlines() if line]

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

        def request(self, method, path, fields=None, headers=None):
            sent = {'Host': 'localhost', 'User-Agent': 'DEWAWI isolated task contact test', **(headers or {})}
            if self.cookies:
                sent['Cookie'] = '; '.join(f'{name}={value}' for name, value in self.cookies.items())
            body = None
            if fields is not None:
                body = urlencode(fields)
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
            return response.status, response.getheader('Location') or '', payload

        # The request of the post links (form with _csrf) or, with ajax, an XHR with the session token in the header.
        def add(self, contact, ajax=False, token=True, method='POST'):
            path = '/tasks/task/add' + ('' if contact is None else f'/contactid/{contact}')
            if method != 'POST':
                return self.request(method, path)
            if ajax:
                return self.request('POST', path, {}, {'X-Requested-With': 'XMLHttpRequest', **({'X-DEWAWI-CSRF': self.csrf} if token else {})})
            return self.request('POST', path, {'_csrf': self.csrf} if token else {})

    def login(name):
        browser = Browser()
        status, _, page = browser.request('GET', '/users/user/login')
        token = re.search(r'name="_csrf" value="([a-f0-9]{64})"', page)
        status, location, _ = browser.request('POST', '/users/user/login', {'username': 'task-' + name, 'password': PASSWORD, 'stayLoggedIn': '0', '_csrf': token.group(1) if token else ''})
        check(status == 302 and '/users/user/login' not in location, f'Login failed for {name}: {status} {location}')
        status, _, _ = browser.request('GET', '/tasks/task/index')
        check(status == 200 and browser.csrf, f'Task list not available for {name}: {status}')
        return browser

    sessions = {name: login(name) for name in users}

    def created(name, contact, expected, **options):
        """A new task is created; expected names the copied contact (None: a task without contact data)."""
        before = tasks()
        status, location, body = sessions[name].add(contact, **options)
        rows = tasks()
        check(status == 302 and '/tasks/task/edit/id/' in location and len(rows) == len(before) + 1, f'{name} contact {contact}: no task created ({status} {location} {body[:200]})')
        task = rows[-1]
        tenant = str(users[name][0])
        if expected == 100:
            check(task[1:] == [tenant, '5100', 'Synthetic Customer GmbH', 'Rechnungsweg 1', 'Lagerweg 2', '+49 30 0000 100', 'DE-SYN-100'], f'{name}: contact 100 not copied: {task}')
        elif expected == 300:
            check(task[1:] == [tenant, '5300', 'Other Tenant AG', 'Fremdweg 3', 'Fremdweg 3', '', 'XX-OTHER-300'], f'{name}: contact 300 not copied: {task}')
        else:
            check(task[1] == tenant and task[2] == '0' and task[3:] == ['', '', '', '', ''], f'{name} contact {contact}: unexpected contact data in the task: {task}')
        status, _, page = sessions[name].request('GET', location.replace(f'http://localhost:{port}', ''))
        check(status == 200 and (expected != 100 or 'Synthetic Customer GmbH' in page), f'{name}: new task page {status}')
        return int(task[0])

    def refused(name, contact, expected, **options):
        before = tasks()
        status, location, body = sessions[name].add(contact, **options)
        check(status == expected and tasks() == before, f'{name} contact {contact} {options}: status {status}, expected {expected}, tasks changed: {tasks() != before}')
        check(not any(value in body for value in SECRETS), f'{name} contact {contact}: refused response shows contact data')

    # Users with the contact read permission: unchanged copy of names, addresses and VAT ID, also by XHR and in a child tenant.
    created('editor', 100, 100)
    created('reader', 100, 100)
    created('reader', 100, 100, ajax=True)
    created('child', 100, 100)
    created('foreign', 300, 300)
    # Contacts outside the user's scope and invalid IDs give a task without contact data, as before.
    for name, contact in [('editor', 300), ('foreign', 100), ('editor', 999999), ('editor', 0), ('editor', -100), ('editor', 'x'), ('editor', None)]:
        created(name, contact, None)
    # Without the contact read permission: refused before any write, without disclosing whether the contact exists.
    for name in ['nocontact', 'admin', 'childnone']:
        for contact in [100, 300, 999999]:
            refused(name, contact, 403)
        refused(name, 100, 403, ajax=True)
        # Ordinary new tasks stay available.
        created(name, None, None)
        created(name, 0, None)
        created(name, 'x', None)
    # Session token and method are checked first, for every user.
    for name in ['editor', 'nocontact']:
        refused(name, 100, 403, token=False)
        refused(name, 100, 403, ajax=True, token=False)
        refused(name, 100, 405, method='GET')
    guest = Browser()
    guest.request('GET', '/users/user/login')
    before = tasks()
    status, location, body = guest.request('POST', '/tasks/task/add/contactid/100', {})
    check(status in (302, 401, 403) and tasks() == before and not any(value in body for value in SECRETS), f'Guest request not refused: {status} {location}')

    # Browser: the real post link flow (setLocation in global.js) and the list's new task button.
    def section_browser():
        global browser_status, history_status
        if not shutil.which('chromedriver'):
            return
        spec = importlib.util.spec_from_file_location('task_contact_browser', root / 'tests/site/accessibility-http.py')
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        base = f'http://localhost:{port}'
        histories = set()
        for name in ['reader', 'nocontact']:
            driver = module.WebDriver()
            try:
                driver.navigate(base + '/users/user/login')
                driver.execute("document.querySelector('[name=username]').value = arguments[0]; document.querySelector('[name=password]').value = arguments[1]; window.dwSubmitted = true;", ['task-' + name, PASSWORD])
                driver.click('#user button[type=submit]')
                driver.wait("return !window.dwSubmitted && document.readyState === 'complete'", 10)
                for width in [1280, 390]:
                    driver.emulate_viewport(width)
                    # The list's new task button opens an empty task for every user.
                    driver.navigate(base + '/tasks/task/index')
                    count = len(tasks())
                    driver.wait("return !!Array.from(document.querySelectorAll('button.add')).find(b => b.offsetParent)", 10)
                    driver.execute("Array.from(document.querySelectorAll('button.add')).find(b => b.offsetParent).click();")
                    driver.wait("return /\\/tasks\\/task\\/edit\\/id\\/\\d+/.test(location.pathname) && document.readyState === 'complete' && !!document.querySelector('[name=title]')", 10)
                    check(len(tasks()) == count + 1 and tasks()[-1][3:] == ['', '', '', '', ''], f'{name} {width} px: new task button did not create an empty task')
                    check(driver.execute('return document.documentElement.scrollWidth <= innerWidth + 1'), f'{name} {width} px: task page overflows horizontally')
                    driver.wait("var h = document.querySelector('#emailmessages'); return !h || h.innerHTML.trim() !== ''", 10)
                    histories.add((name, driver.execute("var h = document.querySelector('#emailmessages .dw-history-empty'); return h ? h.textContent.trim() : 'loaded'")))
                    # A task for a contact through the post link flow.
                    count = len(tasks())
                    driver.execute(f"window.dwOldPage = true; setLocation(baseUrl + '/tasks/task/add/contactid/100', 'POST');")
                    driver.wait("return !window.dwOldPage && document.readyState === 'complete'", 10)
                    text = driver.execute('return document.body.innerText + document.body.innerHTML')
                    if name == 'reader':
                        check(len(tasks()) == count + 1 and tasks()[-1][3] == 'Synthetic Customer GmbH' and driver.execute("return (document.querySelector('[name=billingname1]') || {}).value") == 'Synthetic Customer GmbH',
                              f'{width} px: contact reader did not get the contact data in the new task')
                    else:
                        check(len(tasks()) == count and not any(value in text for value in SECRETS) and driver.execute('return document.documentElement.scrollWidth <= innerWidth + 1'),
                              f'{width} px: user without contact permission got contact data or a broken page')
            finally:
                driver.close()
        browser_status = 'checked in Chromium at 1280 and 390 px'
        history_status = '; '.join(f'{name}: {text}' for name, text in sorted(histories))

    section_browser()
    log = php_log.read_text() if php_log.exists() else ''
    check('Fatal error' not in log and 'Uncaught' not in log, 'PHP errors: ' + log[-2000:])
    print(f'PASS: {checks} task contact checks through index.php, Bootstrap, ACL and CSRF: contact readers and editors, child tenant, '
          f'other tenant, users and administrators without contact permission, invalid IDs, tokens, GET, XHR; browser {browser_status}; '
          f'message history on new tasks: {history_status}')
finally:
    if server and server.poll() is None:
        os.killpg(server.pid, 15)
        server.wait(timeout=10)
    if database and database.poll() is None:
        database.terminate()
        database.wait(timeout=30)
    shutil.rmtree(work, ignore_errors=True)
