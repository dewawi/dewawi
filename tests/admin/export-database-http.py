#!/usr/bin/env python3
"""CSV/SQL export through the real front controller: isolated Apache with mod_php (memory_limit=128M, max_execution_time=3,
so a step lasts one second), MariaDB with structure.sql and data.sql, synthetic messages, Chromium at desktop and phone
width. Start, running status, continuation by the page and after leaving it, download, export of one table, failure and
abandoned messages, access protection, CSRF and invalid tables, job files that are no downloads (also without the dot rule
of .htaccess, as under nginx), and the background processing (application/cli/database-export.php): continuation with the
page closed, its hint on the page and an export whose administrator lost the right. The item and stock list exports: CSV
with BOM, semicolons and RFC 4180 quoting, no formula run from a cell, unchanged columns, only the own tenant's rows, the
item quantity as the stock of the own warehouses, and no file after a failed export. The product data export of the Excel
import page: POST with CSRF only, download headers and marker, items and variants of the own (or for a child tenant the
parent's) tenant, the AI profile without purchase data, every profile under the item view right, refusals explained on
the import page, a log line without content and the form at desktop and phone width.
DEWAWI_EXPORT_SHOTS=<directory> stores screenshots.

python3 -B tests/admin/export-database-http.py
"""
import base64
import csv
import grp
import html
import http.client
import importlib.util
import io
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import time
from urllib.parse import urlencode
import zipfile

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

ROOT = Path(__file__).resolve().parents[2]
PASSWORD = 'isolated-export-test-only'
DATABASE = 'dewawi_export_http'
SHOTS = os.environ.get('DEWAWI_EXPORT_SHOTS')
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


def main():
    apache = shutil.which('apache2')
    if not apache or not shutil.which('chromedriver'):
        raise SystemExit('Apache and chromedriver are required for this test')
    work = Path(tempfile.mkdtemp(prefix='dewawi-export-http-'))
    database = server = driver = None
    try:
        init = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'],
                              stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
        if init.returncode:
            raise SystemExit(init.stdout)
        sock = str(work / 'mysql.sock')
        database = subprocess.Popen(['mariadbd', '--no-defaults', '--user=root', '--datadir=' + str(work / 'data'), '--socket=' + sock, '--skip-networking', '--tmpdir=' + str(work),
                                     '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=128M', '--innodb-log-file-size=64M'],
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
            with open(ROOT / 'install/config' / name, 'rb') as sql_file:
                subprocess.run(client + [DATABASE], stdin=sql_file, check=True)

        def sql(statement):
            return subprocess.run(client + [DATABASE, '-e', statement], check=True, capture_output=True, text=True).stdout.strip()

        hashed = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', PASSWORD], check=True, capture_output=True, text=True).stdout
        sql("INSERT INTO client (id, company, country) VALUES (2, 'Fremd', 'DE'); DELETE FROM user;")
        for uid, name, admin, tenant in [(1, 'export-admin', 1, 1), (2, 'export-clerk', 0, 1), (3, 'export-foreign', 1, 2), (4, 'export-second', 1, 1)]:
            sql(f"INSERT INTO user (id, username, password, name, email, admin, systemoperator, clientid, activated, deleted) VALUES ({uid}, '{name}', '{hashed}', '{name}', '{name}@example.invalid', {admin}, 0, {tenant}, 1, 0)")
        sql("""INSERT INTO permission (userid, clientid, `default`, contacts, deleted) VALUES (2, 1, '{"index":["view"]}', '{"contact":["view"]}', 0)""")
        # About 150 MB of messages of tenant 1, so that the export needs several steps of one second; mail module rows are private.
        data = 'CONCAT(' + ', '.join(['TO_BASE64(RANDOM_BYTES(1024))'] * 40) + ')'
        sql(f"INSERT INTO emailmessage (clientid, contactid, documentid, module, controller, recipient, subject, body) SELECT IF(seq % 10 = 0, 2, 1), seq, 0, "
            f"IF(seq % 9 = 0, 'mail', 'contacts'), 'email', CONCAT('kunde', seq, '@example.invalid'), CONCAT('Betreff ', seq), {data} FROM seq_1_to_2700")
        sql("INSERT INTO contact (contactid, catid, name1, clientid) VALUES (1001, 0, 'Exportkunde; \"Test\"', 1), (2001, 0, 'Fremdkunde', 2)")

        site = work / 'site'
        for folder in ['cache', 'session', 'logs', 'files', 'media', 'configs']:
            (site / folder).mkdir(parents=True)
        for name in ['library', 'languages', 'templates', 'js', 'css', 'images']:
            (site / name).symlink_to(ROOT / name, target_is_directory=True)
        # The background processing locates its installation from its own path, so it runs from a copy inside the site.
        (site / 'application/cli').mkdir(parents=True)
        for entry in (ROOT / 'application').iterdir():
            if entry.name != 'cli':
                (site / 'application' / entry.name).symlink_to(entry, target_is_directory=entry.is_dir())
        shutil.copy(ROOT / 'application/cli/database-export.php', site / 'application/cli/database-export.php')
        for name in ['application.ini', 'version.php']:
            (site / 'configs' / name).symlink_to(ROOT / 'configs' / name)
        shutil.copy(ROOT / 'index.php', site / 'index.php')
        shutil.copy(ROOT / '.htaccess', site / '.htaccess')
        (site / 'configs/database.ini').write_text('[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\nresources.db.params.username = root\n'
                                                   f'resources.db.params.password = ""\nresources.db.params.dbname = {DATABASE}\nresources.db.params.charset = utf8mb4\n')
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            port = probe.getsockname()[1]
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
DocumentRoot "{site}"
php_admin_value pdo_mysql.default_socket "{sock}"
php_admin_value error_log "{php_log}"
php_admin_flag log_errors on
php_admin_value memory_limit 128M
php_admin_value max_execution_time 3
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
        base = f'http://localhost:{port}'

        class Session:
            """HTTP client with its own cookies and the CSRF token of the last page."""
            def __init__(self):
                self.cookies, self.csrf = {}, None

            def request(self, method, path, fields=None, csrf=True):
                headers = {'Host': 'localhost'}
                if self.cookies:
                    headers['Cookie'] = '; '.join(f'{k}={v}' for k, v in self.cookies.items())
                body = None
                if method == 'POST':
                    # A list of pairs keeps repeated names such as ids[].
                    fields = list(fields.items()) if isinstance(fields, dict) else list(fields or [])
                    if csrf and self.csrf and '_csrf' not in dict(fields):
                        fields.append(('_csrf', self.csrf))
                    body = urlencode(fields)
                    headers['Content-Type'] = 'application/x-www-form-urlencoded'
                connection = http.client.HTTPConnection('127.0.0.1', port, timeout=60)
                connection.request(method, path, body, headers)
                response = connection.getresponse()
                payload = response.read()
                connection.close()
                for name, value in response.getheaders():
                    if name.lower() == 'set-cookie':
                        key, _, content = value.partition(';')[0].partition('=')
                        self.cookies[key] = content
                token = re.search(rb'name="dewawi-csrf-token" content="([a-f0-9]{64})"', payload)
                if token:
                    self.csrf = token.group(1).decode()
                self.headers = {name.lower(): value for name, value in response.getheaders()}
                return response.status, response.getheader('Location') or '', payload

            def upload(self, path, fields, files):
                """Multipart POST with the CSRF token of the last page and the cookies of the session."""
                boundary = 'dewawi-export-isolated-boundary'
                body = bytearray()
                for name, value in dict(fields, _csrf=self.csrf or '').items():
                    body += f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode()
                for name, filename, data in files:
                    body += f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"; filename="{filename}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + data + b'\r\n'
                body += f'--{boundary}--\r\n'.encode()
                headers = {'Host': 'localhost', 'Content-Type': f'multipart/form-data; boundary={boundary}', 'Cookie': '; '.join(f'{k}={v}' for k, v in self.cookies.items())}
                connection = http.client.HTTPConnection('127.0.0.1', port, timeout=60)
                connection.request('POST', path, bytes(body), headers)
                response = connection.getresponse()
                payload = response.read()
                connection.close()
                return response.status, response.getheader('Location') or '', payload

            def login(self, username):
                _, _, page = self.request('GET', '/users/user/login')
                token = re.search(rb'name="_csrf" value="([a-f0-9]{64})"', page).group(1).decode()
                status, location, _ = self.request('POST', '/users/user/login', {'_csrf': token, 'username': username, 'password': PASSWORD, 'stayLoggedIn': '0'}, csrf=False)
                check(status == 302 and 'login' not in location, f'Login of {username} failed: {status} {location}')
                self.request('GET', '/admin/export/index')
                return self

        exports = site / 'files/export'

        def archives():
            return sorted(exports.rglob('export-*.zip'))

        def jobs():
            return sorted(exports.rglob('.export-*'))

        def php_errors():
            return php_log.read_text() if php_log.exists() else ''

        spec = importlib.util.spec_from_file_location('export_browser', ROOT / 'tests/site/accessibility-http.py')
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        driver = module.WebDriver()

        def page_state():
            for _ in range(100):
                try:
                    return driver.execute("""if (document.readyState !== 'complete' || !document.querySelector('#content')) return null;
                        const alerts = [...document.querySelectorAll('.dw-alert')].map(a => [a.className.match(/dw-alert--(\\w+)/)[1], [...a.querySelectorAll('li, p')].map(x => x.innerText.trim()).join(' ')]);
                        return {path: location.pathname, alerts, running: document.querySelectorAll('[data-export-job]').length,
                            next: !!document.querySelector('form[data-export-next]'), untranslated: /ADMIN_EXPORT/.test(document.body.innerText),
                            fits: document.documentElement.scrollWidth <= innerWidth,
                            links: [...document.querySelectorAll('a[download]')].map(a => a.getAttribute('href'))}""") or time.sleep(0.1)
                except RuntimeError:
                    time.sleep(0.1)
            raise AssertionError('Export page did not load')

        def shot(name):
            if SHOTS:
                Path(SHOTS, name + '.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))

        def until(condition, seconds=90):
            seen = []
            deadline = time.time() + seconds
            while time.time() < deadline:
                state = page_state()
                seen.append(state)
                if condition(state):
                    return state, seen
                time.sleep(0.2)
            raise AssertionError(f'Export page did not reach the expected state: {seen[-1]} {php_errors()[-2000:]}')

        def click_export(kind, table=''):
            driver.execute("""const select = document.querySelector('#export-table');
                select.value = arguments[1];
                select.dispatchEvent(new Event('change'));
                document.querySelector('.dw-export-list a[href*="/type/' + arguments[0] + '"]').click()""", [kind, table])
            time.sleep(0.3)

        # The table choice: labelled, all tables by default, readable names with the table name, only exported tables.
        def selection():
            return driver.execute("""const select = document.querySelector('#export-table');
                const label = document.querySelector('label[for=export-table]');
                const box = select.getBoundingClientRect();
                return {label: label && label.innerText.trim(), value: select.value, hint: document.getElementById(select.getAttribute('aria-describedby')).innerText,
                    options: [...select.options].map(o => [o.value, o.text]), before: !!(select.compareDocumentPosition(document.querySelector('.dw-export-list')) & 4),
                    inside: box.left >= 0 && box.right <= innerWidth}""")

        # The continue button of a running export is shown whole, on one line and within the page.
        def continue_button():
            return driver.execute("""const button = document.querySelector('[data-export-job] button[type=submit]');
                if (!button) return null;
                button.scrollIntoView({block: 'center'});
                const box = button.getBoundingClientRect(), alert = button.closest('.dw-alert').getBoundingClientRect();
                const range = document.createRange();
                range.selectNodeContents(button);
                const lines = new Set([...range.getClientRects()].map(r => Math.round(r.top))).size;
                return {text: button.innerText.trim(), whole: box.left >= alert.left && box.right <= alert.right && box.left >= 0 && box.right <= innerWidth && box.top >= 0 && box.bottom <= innerHeight,
                    oneLine: lines === 1 && button.scrollWidth <= button.clientWidth + 1, lines, scroll: button.scrollWidth, client: button.clientWidth, width: box.width, height: box.height,
                    visible: getComputedStyle(button).visibility === 'visible' && box.width > 40}""")

        driver.navigate(base + '/users/user/login')
        driver.execute("document.querySelector('[name=username]').value = 'export-admin'; document.querySelector('[name=password]').value = arguments[0];", [PASSWORD])
        driver.click('#user button[type=submit]')
        time.sleep(1)
        admin = Session().login('export-admin')

        for width in [1280, 390]:
            driver.emulate_viewport(width, 900)
            driver.navigate(base + '/admin/export/index')
            choice = selection()
            exported = [line.split()[0] for line in sql("SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'clientid' ORDER BY 1").splitlines()]
            values = [value for value, _ in choice['options']]
            check(choice['label'] == 'Tabelle' and choice['value'] == '' and choice['options'][0] == ['', 'Alle Tabellen'] and choice['before'] and choice['inside']
                  and ['emailmessage', 'E-Mail-Nachrichten (emailmessage)'] in choice['options'] and ['item', 'Artikel (item)'] in choice['options']
                  and ['brand', 'Marken (brand)'] in choice['options'] and ['itemlifecyclelog', 'Verlauf des Artikelstatus (itemlifecyclelog)'] in choice['options']
                  and 'Datenbanktabelle' in choice['hint'] and set(values[1:]) <= set(exported) and not {'user', 'dewawi_schema_migration', 'client', ''} & set(values[1:])
                  and len(values) > 60 and [text for _, text in choice['options'][1:]] == sorted((text for _, text in choice['options'][1:]), key=lambda t: t.casefold().replace('ü', 'u').replace('ä', 'a').replace('ö', 'o')),
                  f'Table choice wrong at {width}px: {choice}')
            before = archives()
            click_export('csv')
            running, _ = until(lambda s: s['running'] == 1)
            button = continue_button()
            check(button and button['text'] == 'Fortsetzen' and button['whole'] and button['oneLine'] and button['visible'], f'Continue button not shown whole at {width}px: {button}')
            text = ' '.join(t for kind, t in running['alerts'] if kind == 'info')
            check(re.search(r'CSV-Export wird erstellt \(gestartet [0-9-]+ [0-9:]+\): \d+ von \d+ Tabellen abgeschlossen, [0-9.]+ Datensätze exportiert\.', text)
                  and 'Seite geöffnet lassen' in text and running['next'] and not running['untranslated'] and running['fits'], f'Running export not shown at {width}px: {running}')
            shot(f'export-running-{width}')
            done, seen = until(lambda s: s['running'] == 0 and any(kind == 'success' for kind, _ in s['alerts']))
            check(len([s for s in seen if s['running']]) >= 2, f'Export did not continue over several page steps at {width}px')
            check(['success', 'Export erfolgreich erstellt.'] in done['alerts'] and done['fits'] and not done['untranslated'], f'Finished export not reported at {width}px: {done}')
            new = sorted(set(archives()) - set(before))
            check(len(new) == 1 and not jobs() and any(new[0].name in link for link in done['links']), f'Finished export not listed at {width}px: {new} {done["links"]}')
            shot(f'export-done-{width}')
            status, _, content = admin.request('GET', next(link for link in done['links'] if new[0].name in link))
            with zipfile.ZipFile(io.BytesIO(content)) as package:
                check(status == 200 and package.testzip() is None and 'export_emailmessage.csv' in package.namelist(), 'Download of the export failed')
                messages = package.read('export_emailmessage.csv').decode()
                check(messages.count('@example.invalid') == int(sql("SELECT COUNT(*) FROM emailmessage WHERE clientid = 1 AND module <> 'mail'")) and 'Fremdkunde' not in package.read('export_contact.csv').decode(),
                      'Downloaded export has wrong rows')

        # One table at phone width: same steps and status, the archive holds that table only and names it.
        driver.emulate_viewport(390, 844)
        driver.navigate(base + '/admin/export/index')
        before = archives()
        click_export('sql', 'emailmessage')
        running, _ = until(lambda s: s['running'] == 1)
        text = ' '.join(t for kind, t in running['alerts'] if kind == 'info')
        check(re.search(r'SQL-Export – E-Mail-Nachrichten \(emailmessage\) wird erstellt \(gestartet [0-9-]+ [0-9:]+\): 0 von 1 Tabellen abgeschlossen', text) and running['fits'], f'Running table export not shown: {running}')
        button = continue_button()
        check(button and button['whole'] and button['oneLine'] and button['visible'], f'Continue button not shown whole at 390px: {button}')
        shot('export-table-running-390')
        done, seen = until(lambda s: s['running'] == 0 and any(kind == 'success' for kind, _ in s['alerts']))
        new = sorted(set(archives()) - set(before))
        check(len([s for s in seen if s['running']]) >= 2 and len(new) == 1 and re.fullmatch(r'export-\d{8}-\d{6}(-\d+)?-emailmessage-sql\.zip', new[0].name) and not jobs()
              and any(new[0].name in link for link in done['links']), f'Table export not finished and listed: {new} {done}')
        shot('export-table-done-390')
        status, _, content = admin.request('GET', next(link for link in done['links'] if new[0].name in link))
        with zipfile.ZipFile(io.BytesIO(content)) as package:
            check(status == 200 and package.testzip() is None and package.namelist() == ['export_emailmessage.sql'], f'Table export holds other tables: {package.namelist()}')
            statements = package.read('export_emailmessage.sql').decode().splitlines()
            check(len(statements) == int(sql("SELECT COUNT(*) FROM emailmessage WHERE clientid = 1 AND module <> 'mail'")) and all(line.startswith('INSERT INTO `emailmessage`') for line in statements), 'Table export has wrong rows')
        # Tables outside the export, unknown or crafted names: a message, no job and no file.
        before = archives()
        for table in ['user', 'dewawi_schema_migration', 'mailaiaccess', 'client', 'inventory', '../contact', 'contact/../user', 'Contact', 'contact ', 'contact%00', 'contact\'']:
            status, location, _ = admin.request('POST', '/admin/export/export/type/csv', {'table': table})
            check(status == 302 and re.search(r'/admin/export(/index)?$', location) and archives() == before and not jobs(), f'Invalid table {table!r} was accepted: {status} {location}')
        status, location, _ = admin.request('POST', '/admin/export/export/type/csv', {'table[]': 'contact'})
        check(status == 302 and archives() == before and not jobs(), f'Table list accepted: {status} {location}')
        _, _, page = admin.request('GET', '/admin/export/index')
        check('Diese Tabelle kann nicht exportiert werden.'.encode() in page, 'Invalid table not reported')

        # Leaving the page stops the export; it goes on when the export page is opened again.
        driver.emulate_viewport(1280, 900)
        driver.navigate(base + '/admin/export/index')
        before = archives()
        click_export('sql')
        until(lambda s: s['running'] == 1)
        driver.navigate('about:blank')
        time.sleep(4)
        state = json.loads(next(iter(jobs())).joinpath('state.json').read_text())
        time.sleep(3)
        check(len(jobs()) == 1 and json.loads(jobs()[0].joinpath('state.json').read_text()) == state and archives() == before, 'Export went on or was published without the page')
        driver.navigate(base + '/admin/export/index')
        done, _ = until(lambda s: s['running'] == 0 and any(kind == 'success' for kind, _ in s['alerts']))
        check(len(set(archives()) - set(before)) == 1 and not jobs(), 'Interrupted export was not finished after returning')

        # The export file cannot be stored: a clear message, nothing published.
        target = next(p for p in exports.rglob('*') if p.is_dir() and list(p.glob('export-*.zip')))
        before = archives()
        target.chmod(0o500)
        try:
            click_export('csv')
            failed, _ = until(lambda s: any(kind == 'danger' for kind, _ in s['alerts']))
        finally:
            target.chmod(0o755)
        check(any('Die Exportdatei konnte nicht gespeichert werden' in t for _, t in failed['alerts']) and archives() == before and not jobs(), f'Storage failure not reported: {failed}')
        shot('export-storage-failed-1280')

        # An abandoned export is reported once, in the user's language, and removed.
        sql("UPDATE config SET language = 'en_US' WHERE clientid = 1")
        driver.navigate(base + '/admin/export/index')
        click_export('sql')
        until(lambda s: s['running'] == 1)
        driver.navigate('about:blank')
        time.sleep(1.5)
        job = jobs()[0] / 'state.json'
        state = json.loads(job.read_text())
        state['updated'] -= 86401
        job.write_text(json.dumps(state))
        driver.navigate(base + '/admin/export/index')
        abandoned = page_state()
        check(['warning', 'An export was cancelled because it was not continued for 24 hours. Please start the export again and keep this page open until it is finished.'] in abandoned['alerts']
              and not jobs() and not abandoned['untranslated'], f'Abandoned export not reported: {abandoned}')
        driver.navigate(base + '/admin/export/index')
        check(not any(kind == 'warning' for kind, _ in page_state()['alerts']), 'Abandoned export reported twice')
        sql("UPDATE config SET language = 'de_DE' WHERE clientid = 1")

        # Access: the step needs POST, the CSRF token, an administrator and the job's own tenant.
        driver.navigate(base + '/admin/export/index')
        click_export('csv')
        until(lambda s: s['running'] == 1)
        driver.navigate('about:blank')
        time.sleep(1.5)
        job = jobs()[0]
        state = (job / 'state.json').read_text()
        ident = job.name.removeprefix('.export-')
        check(admin.request('GET', '/admin/export/process')[0] == 405, 'Step accepted GET')
        check(admin.request('POST', '/admin/export/process', {'job': ident, '_csrf': 'invalid'})[0] == 403, 'Step accepted an invalid CSRF token')
        clerk = Session().login('export-clerk')
        status, location, _ = clerk.request('POST', '/admin/export/process', {'job': ident})
        check(status in (302, 403) and 'admin/export' not in location, f'Non-administrator reached the export step: {status} {location}')
        status, location, _ = clerk.request('POST', '/admin/export/export/type/csv')
        check(status in (302, 403) and 'admin/export' not in location and len(jobs()) == 1, 'Non-administrator started an export')
        foreign = Session().login('export-foreign')
        status, location, page = foreign.request('POST', '/admin/export/process', {'job': ident})
        check(status == 302 and re.search(r'/admin/export(/index)?$', location), f'Foreign step: {status} {location}')
        _, _, page = foreign.request('GET', '/admin/export/index')
        check((job / 'state.json').read_text() == state and b'data-export-job' not in page and b'Exportkunde' not in page, 'Another tenant saw or continued the export')
        status, _, _ = admin.request('POST', '/admin/export/process', {'job': ident})
        check(status == 302 and (job / 'state.json').read_text() != state, 'Own step did not continue the export')
        driver.navigate(base + '/admin/export/index')
        until(lambda s: s['running'] == 0 and any(kind == 'success' for kind, _ in s['alerts']))
        check(not jobs() and 'Fatal' not in php_errors() and 'Allowed memory' not in php_errors(), 'PHP errors: ' + php_errors()[-2000:])

        # Files of a running export are no downloads, for no one, also where the web server lets dot paths through to the
        # front controller (nginx has no .htaccess); a published archive only for administrators of its tenant.
        driver.navigate(base + '/admin/export/index')
        click_export('csv')
        until(lambda s: s['running'] == 1)
        driver.navigate('about:blank')
        time.sleep(1.5)
        job = jobs()[0]
        (job / 'lock').touch()
        published = archives()[0]
        rules = (site / '.htaccess').read_text()
        dot_rule = 'RewriteRule (^|/)\\.(?!well-known(?:/|$)) - [F,NC]\n'
        check(dot_rule in rules, 'Dot rule of .htaccess not found')
        for variant in [rules, rules.replace(dot_rule, '')]:
            (site / '.htaccess').write_text(variant)
            try:
                for session, own in [(admin, True), (foreign, False), (clerk, False)]:
                    for name in ['state.json', 'export.zip', 'lock']:
                        status, _, body = session.request('GET', '/' + str((job / name).relative_to(site)))
                        check(status != 200 and b'clientid' not in body and not body.startswith(b'PK'), f'Job file {name} served ({status}, own={own}, dot rule={variant == rules})')
                    status, _, body = session.request('GET', '/' + str(published.relative_to(site)))
                    check((status == 200 and body.startswith(b'PK')) if own else (status != 200 and not body.startswith(b'PK')), f'Published archive access wrong ({status}, own={own})')
            finally:
                (site / '.htaccess').write_text(rules)
        driver.navigate(base + '/admin/export/index')
        until(lambda s: s['running'] == 0 and any(kind == 'success' for kind, _ in s['alerts']))

        # Background processing: with the page closed, cron runs finish the export; the page then says that it may be closed.
        worker = ['php', '-d', 'pdo_mysql.default_socket=' + sock, str(site / 'application/cli/database-export.php'), '--mode=run', '--seconds=10']

        def background():
            runs = []
            while True:
                run = subprocess.run(worker, capture_output=True, text=True, timeout=60)
                check(run.returncode == 0 and not run.stderr and json.loads(run.stdout)['status'] == 'ok', f'Background run failed: {run.stdout}{run.stderr}')
                runs.append(json.loads(run.stdout))
                if runs[-1]['steps'] == 0 or len(runs) > 20:
                    return runs

        driver.navigate(base + '/admin/export/index')
        before = archives()
        click_export('sql')
        until(lambda s: s['running'] == 1)
        driver.navigate('about:blank')
        runs = background()
        check(sum(r['done'] for r in runs) == 1 and len(set(archives()) - set(before)) == 1 and not jobs(), f'Background processing did not finish the export: {runs}')
        status, _, content = admin.request('GET', '/' + str(sorted(set(archives()) - set(before))[0].relative_to(site)))
        with zipfile.ZipFile(io.BytesIO(content)) as package:
            check(status == 200 and package.testzip() is None and 'export_emailmessage.sql' in package.namelist(), 'Export of the background processing not downloadable')
        for width in [1280, 390]:
            driver.emulate_viewport(width, 900)
            driver.navigate(base + '/admin/export/index')
            click_export('csv', 'emailmessage')
            running, _ = until(lambda s: s['running'] == 1)
            text = ' '.join(t for kind, t in running['alerts'] if kind == 'info')
            button = continue_button()
            check('Der Export läuft auch im Hintergrund weiter, diese Seite kann geschlossen werden.' in text and 'Seite geöffnet lassen' not in text and running['fits']
                  and button and button['whole'] and button['oneLine'], f'Background hint not shown at {width}px: {running} {button}')
            shot(f'export-background-{width}')
            until(lambda s: s['running'] == 0 and any(kind == 'success' for kind, _ in s['alerts']))
        # The administrator who started an export loses the right: the next run stops it, the page reports it once.
        second = Session().login('export-second')
        status, _, _ = second.request('POST', '/admin/export/export/type/csv')
        check(status == 302 and len(jobs()) == 1, 'Second administrator could not start an export')
        sql('UPDATE user SET admin = 0 WHERE id = 4')
        runs = background()
        check(runs[0]['revoked'] == 1 and runs[0]['steps'] == 0 and len(jobs()) == 1, f'Export of a former administrator went on: {runs}')
        driver.emulate_viewport(1280, 900)
        driver.navigate(base + '/admin/export/index')
        revoked = page_state()
        check(['danger', 'Ein Export wurde abgebrochen, weil die Person, die ihn gestartet hat, diese Firma nicht mehr verwaltet. Bitte den Export bei Bedarf erneut starten.'] in revoked['alerts']
              and not jobs() and revoked['running'] == 0, f'Revoked export not reported: {revoked}')
        shot('export-revoked-1280')
        driver.navigate(base + '/admin/export/index')
        check(not any(kind == 'danger' for kind, _ in page_state()['alerts']), 'Revoked export reported twice')

        # The item and stock list exports: CSV for Excel and RFC 4180 readers without formulas run from a cell, their columns
        # unchanged, downloadable by the administrator, and only with the rows of the own tenant. The item quantity is the
        # physical stock of the item over the own tenant's warehouses: no deleted or foreign stock rows, a variant its own.
        sql("INSERT INTO warehouse (id, code, title, clientid) VALUES (2, 'FW', 'Fremdlager', 2), (3, 'L2', 'Außenlager', 1); UPDATE warehouse SET code = '@L1' WHERE id = 1;"
            "INSERT INTO item (id, parentid, catid, shopid, sku, title, price, clientid, deleted) VALUES "
            "(9001, 0, 0, 0, 'EXP-1', CONCAT(' =HYPERLINK(\"http://example.invalid\";\"x\")', CHAR(10), 'Maß ', CHAR(92), '\"x\"; Ende'), -1.5, 1, 0), "
            "(9002, 0, 0, 0, 'FREMD-1', 'Fremdartikel', 1, 2, 0), (9003, 0, 0, 0, 'EXP-0', 'Ohne Bestand', 2, 1, 0), (9004, 9001, 0, 0, 'EXP-1-V', 'Variante', 3, 1, 0);"
            "INSERT INTO itemstock (itemid, warehouseid, quantity, reserved, incoming, clientid, deleted) VALUES (9001, 1, -3, 1, NULL, 1, 0), (9001, 3, 5.25, 2, 4, 1, 0), "
            "(9004, 3, 100, 0, 0, 1, 1), (9004, 1, 7, 0, 0, 1, 0), (9001, 2, 1000, 0, 0, 2, 0), (9002, 2, 5, 0, 0, 2, 0)")
        listed = {}
        for target, prefix in [('items', 'items'), ('stocks', 'stock')]:
            before = set(exports.rglob(prefix + '-*.csv'))
            status, location, _ = admin.request('POST', '/admin/export/export', {'type': 'list', 'target': target})
            new = sorted(set(exports.rglob(prefix + '-*.csv')) - before)
            check(status == 302 and re.search(r'/admin/export(/index)?$', location) and len(new) == 1, f'List export {target} not created: {status} {location} {new} {php_errors()[-2000:]}')
            status, _, content = admin.request('GET', '/' + str(new[0].relative_to(site)))
            check(status == 200 and content == new[0].read_bytes() and content.startswith(b'\xef\xbb\xbf') and content.count(b'\xef\xbb\xbf') == 1, f'List export {target} not downloadable as UTF-8 with BOM')
            check(b'FREMD' not in content and b'Fremd' not in content and b'1000' not in content, f'List export {target} contains another tenant')
            listed[target] = list(csv.reader(io.StringIO(content[3:].decode('utf-8'), newline=''), delimiter=';', quotechar='"', doublequote=True, strict=True))
        items, stock = listed['items'], listed['stocks']
        title = '\' =HYPERLINK("http://example.invalid";"x")\nMaß \\"x"; Ende'
        check(items[0] == ['id', 'sku', 'gtin', 'title', 'description', 'quantity', 'price', 'currency', 'taxid', 'manufacturersku', 'manufacturergtin',
                           'length', 'width', 'height', 'weight', 'category', 'tags'] and all(len(row) == 17 for row in items), f'Item list export columns changed: {items[:1]}')
        rows = {row[1]: row for row in items[1:]}
        check(rows['EXP-1'][3] == title and rows['EXP-1'][6] == '-1.5000', f'Item list export not protected or changed: {rows.get("EXP-1")}')
        check([rows[sku][5] for sku in ['EXP-1', 'EXP-1-V', 'EXP-0']] == ['2.2500', '7.0000', '0.0000'], f'Item stock quantity wrong: {[rows[sku][5] for sku in ["EXP-1", "EXP-1-V", "EXP-0"]]}')
        check(stock[0] == ['SKU', 'Title', 'Warehouse code', 'Warehouse', 'Quantity', 'Reserved', 'Available', 'Incoming', 'Cost', 'Stock value']
              and all(len(row) == 10 for row in stock), f'Stock list export columns changed: {stock[:1]}')
        row = next(row for row in stock if row[3] == 'Hauptlager' and row[0] == 'EXP-1')
        check(row[:8] == ['EXP-1', title, "'@L1", 'Hauptlager', '-3.0000', '1.0000', '-4.0000', ''], f'Stock list export not protected or changed: {row}')
        # An export that cannot be written leaves no file and shows no technical details (a second later: a new file name).
        folder = new[0].parent
        time.sleep(1.1)
        folder.chmod(0o555)
        try:
            status, _, body = admin.request('POST', '/admin/export/export', {'type': 'list', 'target': 'items'})
        finally:
            folder.chmod(0o755)
        check(status == 500 and not any(word in body for word in [b'Unable', b'SQL', b'itemstock', b'files/export']) and len(list(exports.rglob('items-*.csv'))) == 1,
              f'Failed item list export: {status} {body[:300]}')

        # The product data export of the Excel import page (PD-01 D): POST with CSRF only, a private download in the import
        # format with the items and variants of the tenant whose items the user reads, every profile under the item view right.
        sql("INSERT INTO client (id, parentid, company, country) VALUES (3, 1, 'Kind', 'DE');"
            f"INSERT INTO user (id, username, password, name, email, admin, systemoperator, clientid, activated, deleted) VALUES (5, 'export-items', '{hashed}', 'export-items', "
            f"'export-items@example.invalid', 0, 0, 1, 1, 0), (6, 'export-child', '{hashed}', 'export-child', 'export-child@example.invalid', 1, 0, 3, 1, 0);"
            """INSERT INTO permission (userid, clientid, `default`, items, deleted) VALUES (5, 1, '{"index":["view"]}', '{"item":["view","edit"]}', 0), """
            """(6, 3, '{"index":["view"]}', '{"item":["view","edit"],"pricerule":["view"]}', 0), (3, 2, '{"index":["view"]}', '{"item":["view","edit"],"pricerule":["view"]}', 0)""")

        def items_session(username):
            session = Session().login(username)
            session.request('GET', '/items/item/import?format=excel')
            return session

        def product_items(session, profile='ai'):
            status, _, content = session.request('POST', '/items/item/productexport', {'profile': profile, 'format': 'csv', 'category': ''})
            check(status == 200 and session.headers.get('content-type') == 'application/zip', f'Product export {profile} not delivered: {status} {content[:300]} {php_errors()[-1500:]}')
            with zipfile.ZipFile(io.BytesIO(content)) as package:
                names = package.namelist()
                text = package.read('items.csv').decode('utf-8')
            check(text.startswith('﻿') and names[-1] == 'manifest.json', f'Product export archive wrong: {names}')
            rows = list(csv.reader(io.StringIO(text[1:], newline=''), delimiter=';', quotechar='"', doublequote=True, strict=True))
            return rows[0], [dict(zip(rows[0], [value[1:] if value.startswith("'") else value for value in row])) for row in rows[1:]]

        status, _, _ = admin.request('GET', '/items/item/productexport')
        check(status == 405, f'Product export answered GET: {status}')
        for fields, csrf in [({'profile': 'full', 'format': 'xlsx', '_csrf': 'invalid'}, True), ({'profile': 'full', 'format': 'xlsx'}, False)]:
            status, _, body = admin.request('POST', '/items/item/productexport', fields, csrf)
            check(status == 403 and not body.startswith(b'PK'), f'Product export accepted an invalid or missing CSRF token: {status}')
        status, _, body = admin.request('POST', '/items/item/productexport', {'profile': 'full', 'format': 'xlsx', 'category': ''})
        headers = admin.headers
        check(status == 200 and headers.get('content-type') == 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
              and re.fullmatch(r'attachment; filename="produktdaten-full-\d{4}-\d{2}-\d{2}\.xlsx"', headers.get('content-disposition', ''))
              and 'no-store' in headers.get('cache-control', '') and headers.get('x-content-type-options') == 'nosniff' and headers.get('content-length') == str(len(body)),
              f'Product workbook headers wrong: {status} {headers}')
        with zipfile.ZipFile(io.BytesIO(body)) as book:
            sheet = book.read('xl/worksheets/sheet1.xml').decode() + book.read('xl/sharedStrings.xml').decode()
            marker = book.read('docProps/custom.xml').decode()
        check('EXP-1-V' in sheet and 'FREMD' not in sheet and 'name="dewawi-product-data"' in marker and '&quot;profile&quot;:&quot;full&quot;' in marker, 'Product workbook content or marker wrong')
        check(re.search(r'Product data export: user 1, tenant 1, profile full, \d+ items', php_errors()) and 'HYPERLINK' not in php_errors(), 'Full product export not logged without content')
        columns, rows = product_items(admin)
        skus = [row['sku'] for row in rows]
        check(not {'cost', 'margin', 'notes', 'info', 'priceruleamount'} & set(columns) and 'FREMD-1' not in skus and skus.index('EXP-1-V') == skus.index('EXP-1') + 1 and 'EXP-0' in skus,
              f'AI product export columns or items wrong: {columns} {skus}')
        check(next(row for row in rows if row['sku'] == 'EXP-1')['title'] == title[1:], 'Product export changed a title')
        # JSON Lines: one object per item with its lists, the stored values without formula protection, only to pass on.
        status, _, body = admin.request('POST', '/items/item/productexport', {'profile': 'ai', 'format': 'jsonl', 'category': ''})
        headers = admin.headers
        lines = [json.loads(line) for line in body.decode('utf-8').split('\n')[:-1]] if status == 200 and body.endswith(b'\n') and not body.startswith(b'\xef\xbb\xbf') else []
        check(headers.get('content-type') == 'application/x-ndjson; charset=UTF-8' and re.fullmatch(r'attachment; filename="produktdaten-ai-\d{4}-\d{2}-\d{2}\.jsonl"', headers.get('content-disposition', ''))
              and headers.get('content-length') == str(len(body)) and [line['sku'] for line in lines] == skus and b'FREMD' not in body,
              f'Product JSON Lines wrong: {status} {headers} {body[:300]}')
        check(next(line for line in lines if line['sku'] == 'EXP-1')['title'] == next(row for row in rows if row['sku'] == 'EXP-1')['title'] and list(lines[0])[-3:] == ['attributes', 'options', 'relations']
              and not {'cost', 'margin', 'notes', 'info'} & set(lines[0]), 'Product JSON Lines changed a value or carry excluded columns')
        check([row['sku'] for row in product_items(items_session('export-child'))[1]] == skus, 'Child tenant does not export the shared items of its parent')
        check([row['sku'] for row in product_items(foreign)[1]] == ['FREMD-1'], 'Foreign tenant export wrong')
        items_user = items_session('export-items')
        check([row['sku'] for row in product_items(items_user, 'full')[1]] == skus, 'Item user cannot export the full profile')
        for session, fields, text in [(items_user, {'profile': 'admin', 'format': 'xlsx'}, 'Bitte einen Inhalt für den Export wählen.'), (admin, {'profile': 'full', 'format': 'json'}, 'Bitte ein Format für den Export wählen.')]:
            status, location, body = session.request('POST', '/items/item/productexport', fields)
            check(status == 302 and location.endswith('/items/item/import?format=excel') and not body.startswith(b'PK'), f'Refused product export not returned to the import page: {status} {location}')
            check(text.encode() in session.request('GET', '/items/item/import?format=excel')[2], f'Refusal not explained: {text}')
        # A value longer than an Excel cell refuses the workbook and names the item and the column.
        sql("UPDATE item SET description = REPEAT('a', 32768) WHERE id = 9003")
        status, location, _ = admin.request('POST', '/items/item/productexport', {'profile': 'text', 'format': 'xlsx'})
        page = admin.request('GET', '/items/item/import?format=excel')[2]
        check(status == 302 and 'Artikel EXP-0 hat in der Spalte description mehr als 32.767 Zeichen'.encode() in page, f'Excel cell limit not explained: {status} {location}')
        sql("UPDATE item SET description = NULL WHERE id = 9003")
        # A selection of the item list: the chosen items with their variants or all matches of the list filter, only of the
        # own tenant; a refusal returns to the list with its reason, a selection over the import limit is refused whole.
        def list_skus(fields, session=None):
            session = session or admin
            status, _, body = session.request('POST', '/items/item/productexport', [('profile', 'ai'), ('format', 'jsonl'), ('category', '')] + fields)
            check(status == 200 and session.headers.get('content-type') == 'application/x-ndjson; charset=UTF-8', f'List selection export not delivered: {fields} {status} {body[:300]} {php_errors()[-1500:]}')
            return [json.loads(line)['sku'] for line in body.decode('utf-8').split('\n')[:-1]]
        check(list_skus([('scope', 'ids'), ('ids[]', '9001'), ('ids[]', '9002')]) == ['EXP-1', 'EXP-1-V'], 'Selected items not exported with their variants only')
        check(list_skus([('scope', 'ids'), ('ids[]', '9004')]) == ['EXP-1-V'], 'A selected variant is not exported alone')
        check(list_skus([('scope', 'filter'), ('filter[keyword]', 'Ohne Bestand')]) == ['EXP-0'], 'Filter matches not exported')
        check(list_skus([('scope', 'filter'), ('filter[keyword]', ''), ('filter[lifecycle]', 'all')]) == skus, 'All filter matches differ from the tenant export')
        check(list_skus([('scope', 'filter'), ('filter[keyword]', ''), ('filter[lifecycle]', 'all')], items_session('export-child')) == skus, 'Child tenant does not export the filter matches of its parent')
        check(list_skus([('scope', 'filter'), ('filter[keyword]', ''), ('filter[lifecycle]', 'all')], foreign) == ['FREMD-1'], 'Foreign tenant filter export wrong')
        for fields, text in [([('scope', 'ids'), ('ids[]', '9002')], 'Die Auswahl enthält keine Artikel.'), ([('scope', 'ids'), ('ids[0][]', '9001')], 'Die Auswahl ließ sich nicht lesen.'),
                             ([('scope', 'ids'), ('ids', '9001')], 'Die Auswahl ließ sich nicht lesen.'), ([('scope', 'filter'), ('filter[keyword][]', 'EXP')], 'Die Auswahl ließ sich nicht lesen.')]:
            status, location, body = admin.request('POST', '/items/item/productexport', [('profile', 'ai'), ('format', 'xlsx')] + fields)
            check(status == 302 and location.endswith('/items/item/index') and not body.startswith(b'PK'), f'Refused list export not returned to the list: {fields} {status} {location}')
            check(text.encode() in admin.request('GET', '/items/item/index')[2], f'List export refusal not explained: {text}')
        sql("INSERT INTO item (catid, shopid, sku, title, clientid, deleted) SELECT 0, 0, CONCAT('MASS-', seq), 'Masse', 1, 0 FROM seq_1_to_49999")
        try:
            status, location, _ = admin.request('POST', '/items/item/productexport', [('profile', 'status'), ('format', 'xlsx'), ('scope', 'filter'), ('filter[keyword]', ''), ('filter[lifecycle]', 'all')])
            page = admin.request('GET', '/items/item/index')[2]
        finally:
            sql("DELETE FROM item WHERE sku LIKE 'MASS-%'")
        check(status == 302 and f'umfasst mit Varianten {49999 + len(skus)} Artikel; ein Export nimmt höchstens 49999 auf'.encode() in page, f'Selection over the import limit not refused: {status} {location}')
        status, _, body = clerk.request('POST', '/items/item/productexport', [('profile', 'ai'), ('format', 'jsonl'), ('scope', 'ids'), ('ids[]', '9001')])
        check(status == 403 and b'EXP-1' not in body, f'List export without item right: {status}')
        status, _, body = clerk.request('POST', '/items/item/productexport', {'profile': 'ai', 'format': 'csv'})
        check(status == 403 and not body.startswith(b'PK'), f'Product export without item right: {status}')
        # The own CSV-ZIP goes back through the import page unchanged: the preview says that placeholders stay text and
        # nothing is written before the confirmation. A changed archive is refused with its reason, the archive of another
        # tenant writes to neither tenant, and without the item right the upload is refused.
        def zip_upload(session, filename, data):
            page = session.request('GET', '/items/item/import?format=excel')[2]
            token = re.search(rb'name="import_csrf" value="([^"]+)"', page)
            return session.upload('/items/item/import?format=excel', {'import_csrf': token.group(1).decode() if token else 'none', 'step': 'upload'}, [('file', filename, data)])

        def item_tables():
            return sql('CHECKSUM TABLE item, itematr, itematrset, itemopt, itemoptset, media')

        status, _, package = admin.request('POST', '/items/item/productexport', {'profile': 'full', 'format': 'csv', 'category': ''})
        check(status == 200 and package.startswith(b'PK'), f'Full CSV export not delivered: {status}')
        before = item_tables()
        status, _, page = zip_upload(admin, 'produktdaten.zip', package)
        text = html.unescape(page.decode())
        check(status == 200 and 'Platzhalter wie #Name#' in text and 'name="confirmation"' in text and 'role="alert"' not in text and 'ITEMS_' not in text and item_tables() == before,
              f'Own CSV-ZIP preview wrong: {status} {text[:3000]} {php_errors()[-1500:]}')
        changed = io.BytesIO()
        with zipfile.ZipFile(io.BytesIO(package)) as original, zipfile.ZipFile(changed, 'w', zipfile.ZIP_DEFLATED) as copy:
            for entry in original.infolist():
                copy.writestr(entry.filename, original.read(entry.filename))
            copy.writestr('__MACOSX/<b>x</b>.csv', 'x')
        status, _, page = zip_upload(admin, 'geaendert.zip', changed.getvalue())
        check(status == 200 and 'Unerwarteter oder doppelter Eintrag (__MACOSX/&lt;b&gt;x&lt;/b&gt;.csv)' in page.decode() and '<b>x</b>' not in page.decode() and 'name="confirmation"' not in page.decode()
              and 'ITEMS_' not in page.decode() and item_tables() == before, f'Changed CSV-ZIP not refused with its reason: {status} {page.decode()[:3000]}')
        status, _, page = zip_upload(foreign, 'fremd.zip', package)
        check(status == 200 and 'name="confirmation"' not in page.decode() and item_tables() == before, f'CSV-ZIP of another tenant previewed or wrote: {status} {page.decode()[:3000]}')
        status, _, page = zip_upload(clerk, 'produktdaten.zip', package)
        check(status in (302, 403) and b'name="confirmation"' not in page and item_tables() == before, f'CSV-ZIP upload without item right: {status}')
        # The refusal and the hint as the page shows them: the real form posts the archive in Chromium, in German and
        # English at desktop and phone width; the entry name stays text, nothing overflows and nothing is written.
        zip_page = """const [bytes, name] = arguments;
            return (async () => {
                const form = document.querySelector('form#upload');
                if (!form) return 'no form';
                const data = new FormData(form);
                data.set('_csrf', document.querySelector('meta[name="dewawi-csrf-token"]').content);
                data.set('file', new File([Uint8Array.from(atob(bytes), c => c.charCodeAt(0))], name, {type: 'application/zip'}));
                const response = await fetch(location.href, {method: 'POST', body: data, credentials: 'same-origin'});
                const html = await response.text();
                document.open(); document.write(html); document.close();
                return response.status;
            })();"""
        zip_state = """const alert = document.querySelector('[role=alert]');
            const hint = [...document.querySelectorAll('small')].find(element => element.textContent.includes('#Name#'));
            return {alert: alert ? alert.innerText.trim() : null, hint: hint ? hint.innerText.trim() : null, bold: !!document.querySelector('[role=alert] b'),
                confirm: !!document.querySelector('[name=confirmation]'), fits: document.documentElement.scrollWidth <= innerWidth, untranslated: /ITEMS_/.test(document.body.innerText)}"""
        texts = {'de_DE': ('Platzhalter wie #Name#', 'Grund: Unerwarteter oder doppelter Eintrag (__MACOSX/<b>x</b>.csv)'),
                 'en_US': ('placeholders such as #Name#', 'Reason: Unexpected or duplicate entry (__MACOSX/<b>x</b>.csv)')}
        for language, (hint, reason) in texts.items():
            sql(f"UPDATE config SET language = '{language}' WHERE clientid = 1")
            for width in [1280, 390]:
                driver.emulate_viewport(width, 900)
                for name, data, expected in [('produktdaten.zip', package, 'hint'), ('geaendert.zip', changed.getvalue(), 'alert')]:
                    driver.navigate(base + '/items/item/import?format=excel')
                    status = driver.execute(zip_page, [base64.b64encode(data).decode(), name])
                    driver.wait("return document.readyState === 'complete'", 10)
                    state = driver.execute(zip_state)
                    shown = state['hint'] and hint in state['hint'] and state['confirm'] and not state['alert'] if expected == 'hint' else state['alert'] and reason in state['alert'] and not state['bold'] and not state['confirm']
                    check(status == 200 and shown and state['fits'] and not state['untranslated'] and item_tables() == before, f'CSV-ZIP {expected} wrong in {language} at {width}px: {status} {state}')
                    shot(f'product-import-zip-{expected}-{language}-{width}')
        sql("UPDATE config SET language = 'de_DE' WHERE clientid = 1")
        for width in [1280, 390]:
            driver.emulate_viewport(width, 900)
            driver.navigate(base + '/items/item/import?format=excel')
            form = driver.execute("""const form = document.querySelector('#product-export + p + form, section[aria-labelledby=product-export] form');
                if (!form) return null;
                document.querySelector('#product-export').scrollIntoView({block: 'start'});
                const box = form.getBoundingClientRect();
                const more = document.querySelector('#product-export-formats');
                return {hint: document.querySelector('#product-export-hint').innerText, more: more && {open: more.open, summary: more.querySelector('summary').innerText.trim(), text: more.querySelector('p').textContent}, first: document.querySelector('#export-profile').getBoundingClientRect().bottom <= innerHeight, csrf: !!form.querySelector('input[name=_csrf]'), profiles: form.querySelectorAll('select[name=profile] option').length, formats: [...form.querySelectorAll('select[name=format] option')].map(o => o.value), labels: [...form.querySelectorAll('label')].map(l => l.innerText.trim()),
                    fits: document.documentElement.scrollWidth <= innerWidth && box.right <= innerWidth, untranslated: /ITEMS_EXPORT/.test(document.body.innerText)}""")
            # VM-120: the hint says which content is meant for outside the company; the first field stays on the first screen.
            check(form and 'Zur Weitergabe außerhalb des Unternehmens ist nur der Inhalt „Für externe KI“ gedacht.' in form['hint'] and form['first'], f'Product export hint wrong at {width}px: {form}')
            # VM-172: the explanations of formats and variants wait closed under their summary; the hint keeps only the rule.
            check(form and form['more'] and not form['more']['open'] and form['more']['summary'] == 'Mehr zu den Formaten' and 'JSON Lines' in form['more']['text'] and 'Varianten' in form['more']['text']
                  and 'JSON Lines' not in form['hint'], f'Product export formats wrong at {width}px: {form}')
            check(form and form['csrf'] and form['profiles'] == 7 and form['formats'] == ['xlsx', 'csv', 'jsonl'] and form['labels'] == ['Inhalt', 'Artikel', 'Format'] and form['fits'] and not form['untranslated'], f'Product export form wrong at {width}px: {form}')
            shot(f'product-export-{width}')
        # The export dialog of the item list: the selection or all filter matches, profile and format, posted as a form
        # with the session token; the submission is caught before it leaves, the download itself is checked above.
        driver.command('POST', '/goog/cdp/execute', {'cmd': 'Page.addScriptToEvaluateOnNewDocument', 'params': {'source':
            "window.dwTestErrors = []; addEventListener('error', e => dwTestErrors.push(String(e.message))); addEventListener('unhandledrejection', e => dwTestErrors.push(String(e.reason)));"
            "addEventListener('submit', e => { if (e.target.matches('[data-item-export-form]')) { window.dwExportPosted = [...new FormData(e.target)]; e.preventDefault(); } });"}})
        for width in [1280, 390]:
            driver.emulate_viewport(width, 900)
            driver.navigate(base + '/items/item/index?lifecycle=all&keyword=EXP')
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('[data-select-id]')", 10)
            opened = []
            for selected in [[], ['9001']]:
                driver.execute("document.querySelectorAll('[data-select-id]').forEach(box => { if (box.checked !== arguments[0].includes(box.value)) box.click(); });"
                               "if (window.modalWindowClose) modalWindowClose(true); document.querySelector('[data-action=productexport]').click();", [selected])
                driver.wait("return getComputedStyle(document.querySelector('#itemProductExport')).display !== 'none'", 5)
                opened.append(driver.execute("""const d = document.querySelector('#itemProductExport'), r = d.getBoundingClientRect(), ids = d.querySelector('[name=scope][value=ids]');
                    return {ids: ids.checked, disabled: ids.disabled, filter: d.querySelector('[name=scope][value=filter]').checked, label: d.querySelector('[data-item-export-selected]').textContent,
                        hint: d.querySelector('.dw-item-bulk-dialog__hint').innerText, profile: d.querySelector('[name=profile]').value, formats: [...d.querySelectorAll('[name=format] option')].map(o => o.value),
                        inside: r.left >= 0 && r.right <= innerWidth + 1, overflow: d.scrollWidth - d.clientWidth, page: document.documentElement.scrollWidth - innerWidth,
                        labelled: [...d.querySelectorAll('select, input')].filter(f => f.offsetParent).every(f => f.labels && f.labels.length > 0),
                        focus: d.contains(document.activeElement), raw: /\b(ITEMS|MESSAGES)_[A-Z_]{3,}\b/.test(d.innerText), errors: window.dwTestErrors};"""))
                shot(f'item-list-export-{len(selected)}-{width}')
            none, one = opened
            check(not none['ids'] and none['disabled'] and none['filter'] and none['label'] == 'Ausgewählte Artikel (0)' and one['ids'] and not one['disabled'] and one['label'] == 'Ausgewählte Artikel (1)',
                  f'List export dialog scope wrong at {width}px: {opened}')
            check(all(state['hint'].endswith('Zur Weitergabe außerhalb des Unternehmens ist nur der Inhalt „Für externe KI“ gedacht.') and state['profile'] == 'general' and state['formats'] == ['xlsx', 'csv', 'jsonl'] and state['inside'] and state['overflow'] <= 1 and state['page'] <= 1
                      and state['labelled'] and state['focus'] and not state['raw'] and not state['errors'] for state in opened), f'List export dialog layout wrong at {width}px: {opened}')
            posted = []
            for scope in ['ids', 'filter']:
                driver.execute("window.dwExportPosted = null; const d = document.querySelector('#itemProductExport'); d.querySelector('[name=scope][value=' + arguments[0] + ']').click();"
                               "d.querySelector('[name=format]').value = 'csv'; d.querySelector('[type=submit]').click();", [scope])
                driver.wait("return !!window.dwExportPosted", 5)
                posted.append(driver.execute("return window.dwExportPosted;"))
                driver.execute("document.querySelector('[data-action=productexport]').click();")
                driver.wait("return getComputedStyle(document.querySelector('#itemProductExport')).display !== 'none'", 5)
            # The list refresh renders the list with the dialog again; the export then works with the new dialog.
            driver.execute("modalWindowClose(true); window.dwExportDialog = document.querySelector('#itemProductExport'); search();")
            driver.wait("return document.querySelector('#itemProductExport') !== window.dwExportDialog && !!document.querySelector('[data-select-id]') && document.querySelector('#content').getAttribute('aria-busy') !== 'true'", 10)
            driver.execute("window.dwExportPosted = null; document.querySelectorAll('[data-select-id]').forEach(box => { if (box.checked !== (box.value === '9001')) box.click(); });"
                           "document.querySelector('[data-action=productexport]').click();")
            driver.wait("return getComputedStyle(document.querySelector('#itemProductExport')).display !== 'none'", 5)
            driver.execute("const d = document.querySelector('#itemProductExport'); d.querySelector('[name=scope][value=ids]').click(); d.querySelector('[type=submit]').click();")
            driver.wait("return !!window.dwExportPosted", 5)
            refreshed = driver.execute("return window.dwExportPosted;")
            check([value for name, value in refreshed if name == 'ids[]'] == ['9001'] and dict(refreshed).get('_csrf') and dict(refreshed)['scope'] == 'ids'
                  and not driver.execute("return window.dwTestErrors;"), f'List export after the list refresh wrong at {width}px: {refreshed}')
            byids, byfilter = [dict(entries) | {'pairs': entries} for entries in posted]
            check(byids['scope'] == 'ids' and [value for name, value in byids['pairs'] if name == 'ids[]'] == ['9001'] and byids['profile'] == 'general' and byids['format'] == 'csv'
                  and re.fullmatch(r'[a-f0-9]{64}', byids.get('_csrf', '')) and not any(name.startswith('filter[') for name, _ in byids['pairs']), f'List export posts the selection wrong at {width}px: {byids}')
            check(byfilter['scope'] == 'filter' and byfilter.get('filter[keyword]') == 'EXP' and byfilter.get('filter[lifecycle]') == 'all' and 'ids[]' not in byfilter and byfilter.get('_csrf'),
                  f'List export posts the filter wrong at {width}px: {byfilter}')
        check('Fatal' not in php_errors() and 'Allowed memory' not in php_errors(), 'PHP errors: ' + php_errors()[-2000:])
        print(f'PASS: {checks} checks: real front controller (Apache, mod_php, 128M, 3 s), Chromium 1280/390 px, start, status, '
              f'continuation, leaving and returning, download, table export, invalid tables, storage failure, abandoned export, access, CSRF, tenants, '
              f'job files with and without the dot rule, background processing, a revoked administrator, the item and stock list exports and the product data export of the import page and the item list')
    finally:
        if driver is not None:
            driver.close()
        if server is not None:
            os.killpg(server.pid, 15)
            server.wait(timeout=20)
        if database is not None:
            database.terminate()
            database.wait(timeout=30)
        shutil.rmtree(work)


if __name__ == '__main__':
    sys.exit(main())
