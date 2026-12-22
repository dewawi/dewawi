#!/usr/bin/env python3
"""Download sets of the contacts' downloads (contacts/download add and edit) through the regular application: isolated
Apache, PHP and MariaDB with the real index.php, Bootstrap and plugin chain (ACL, CSRF, tenant). The set field offers the
download sets of the selected tenant (not deleted ones, none of another tenant), the edit page shows the stored set, a
change is saved, and a set of another tenant is refused when adding, when saving the field and when replacing the file;
a user of the other tenant sees only its own set. In Chromium, a new download is added with the save button of the add
page at desktop and phone width. Synthetic data only; nothing leaves the loopback."""
import grp
import importlib.util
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

# A timeout or kill sends SIGTERM: run the cleanup below as on an interrupt.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
apache = shutil.which('apache2')
if not apache:
    raise SystemExit('Apache is required for this test')
PASSWORD = 'isolated-download-sets-test-only'
DATABASE = 'dewawi_download_sets_test'
checks = 0


def check(condition, message):
    global checks
    if not condition:
        log = work / 'php.log'
        raise AssertionError(message + ('\n' + log.read_text()[-3000:] if log.exists() else ''))
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-download-sets-'))
database = server = None
try:
    init = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'],
                          stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    if init.returncode:
        raise SystemExit(init.stdout)
    sock = str(work / 'mysql.sock')
    (work / 'dbtmp').mkdir()
    database = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir=' + str(work / 'data'), '--socket=' + sock, '--skip-networking', '--tmpdir=' + str(work / 'dbtmp'),
                                 '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=64M', '--innodb-log-file-size=16M'],
                                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(100):
        if database.poll() is not None:
            raise SystemExit((work / 'server.log').read_text())
        if Path(sock).exists() and subprocess.run(['mariadb-admin', '--no-defaults', '--socket=' + sock, '--user=root', 'ping'], capture_output=True).returncode == 0:
            break
        time.sleep(0.1)
    client = ['mariadb', '--no-defaults', '--socket=' + sock, '--user=root', '--batch', '--skip-column-names', '--default-character-set=utf8mb4']
    subprocess.run(client + ['-e', f'CREATE DATABASE {DATABASE} CHARACTER SET utf8mb4'], check=True)
    for name in ['structure.sql', 'data.sql']:
        with open(root / 'install/config' / name, 'rb') as sql_file:
            subprocess.run(client + [DATABASE], stdin=sql_file, check=True)

    def sql(statement):
        return subprocess.run(client + [DATABASE, '-e', statement], check=True, capture_output=True, text=True).stdout.rstrip('\n')

    def php(code):
        script = ('<?php error_reporting(E_ALL & ~E_DEPRECATED); set_include_path(' + json.dumps(str(root / 'library')) + ');'
                  ' spl_autoload_register(static function ($class) { if ($path = stream_resolve_include_path(str_replace("_", "/", $class) . ".php")) require_once $path; });'
                  f" $db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => {json.dumps(sock)}, 'username' => 'root', 'password' => '', 'dbname' => '{DATABASE}', 'charset' => 'utf8mb4']);"
                  ' $row = static function (string $table, array $values) use ($db): int {'
                  "  foreach ($db->fetchAll(\"SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'\", [$table]) as $column) {"
                  "   $values += [$column['COLUMN_NAME'] => match (true) { str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) => 0,"
                  "    in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) => '2026-01-01 00:00:00', default => '' }]; }"
                  '  $db->insert($table, $values); return (int)$db->lastInsertId(); };' + code)
        result = subprocess.run(['php'], input=script, capture_output=True, text=True, timeout=300)
        if result.returncode:
            raise RuntimeError(result.stdout + result.stderr)
        return json.loads(result.stdout or 'null')

    # Tenant 1 with two sets, a deleted one and a download in the second set; tenant 2 with a set and a download of its own.
    # Dora (3101, tenant 1) and Fritz (3201, tenant 2) may view, add and edit contacts, which includes their downloads.
    hashed = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', PASSWORD], check=True, capture_output=True, text=True).stdout
    seed = php(r'''
$db->query("SET SESSION sql_mode = ''");
foreach (['permission', 'user'] as $table) $db->query('DELETE FROM ' . $table);
$db->query("INSERT INTO client (id, parentid, company, deleted) VALUES (2, 0, 'Fremder Mandant', 0)");
$db->query("INSERT INTO config (id, timezone, language, clientid) VALUES (2, 'Europe/Berlin', 'de_DE', 2)");
foreach ([3101 => ['dora', 1], 3201 => ['fritz', 2]] as $id => [$name, $client]) {
	$row('user', ['id' => $id, 'username' => 'ds-' . $name, 'password' => HASH, 'name' => ucfirst($name) . ' Test', 'email' => $name . '@firma.test', 'admin' => 0, 'clientid' => $client, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0, 'default' => json_encode(['index' => ['view']]), 'contacts' => json_encode(['contact' => ['view', 'add', 'edit']])]);
}
$set = static fn(int $client, string $title, int $deleted = 0) => $row('downloadset', ['title' => $title, 'clientid' => $client, 'deleted' => $deleted]);
$ids = ['brochures' => $set(1, 'Prospekte'), 'prices' => $set(1, 'Preislisten'), 'old' => $set(1, 'Altes Set', 1), 'foreign' => $set(2, 'Fremdes Set')];
$ids['download'] = $row('download', ['setid' => $ids['prices'], 'parentid' => 0, 'title' => 'Preisliste 2026', 'filename' => 'preisliste.pdf', 'filesize' => 9, 'clientid' => 1, 'deleted' => 0]);
$ids['theirs'] = $row('download', ['setid' => $ids['foreign'], 'parentid' => 0, 'title' => 'Fremde Datei', 'filename' => 'fremd.pdf', 'filesize' => 9, 'clientid' => 2, 'deleted' => 0]);
echo json_encode($ids);
'''.replace('HASH', "'" + hashed + "'"))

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
LoadModule mime_module "{modules}/mod_mime.so"
LoadModule php_module "{modules}/libphp8.3.so"
TypesConfig /etc/mime.types
StartServers 2
MinSpareServers 2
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

    class Session:
        def __init__(self):
            self.cookies = {}

        def request(self, method, path, fields=None, headers=None):
            sent = {'Host': 'localhost', **(headers or {})}
            if self.cookies:
                sent['Cookie'] = '; '.join(f'{name}={value}' for name, value in self.cookies.items())
            body = None
            if fields is not None:
                body = urlencode(fields, doseq=True)
                sent['Content-Type'] = 'application/x-www-form-urlencoded'
            connection = http.client.HTTPConnection('127.0.0.1', port, timeout=120)
            connection.request(method, path, body, sent)
            response = connection.getresponse()
            payload = response.read().decode('utf-8', 'replace')
            connection.close()
            for name, value in response.getheaders():
                if name.lower() == 'set-cookie':
                    key, _, content = value.partition(';')[0].partition('=')
                    if content in ('', 'deleted'):
                        self.cookies.pop(key, None)
                    else:
                        self.cookies[key] = content
            return response.status, response.getheader('Location') or '', payload

    def login(username):
        session = Session()
        _, _, page = session.request('GET', '/users/user/login')
        token = re.search(r'name="_csrf" value="([a-f0-9]{64})"', page)
        status, location, _ = session.request('POST', '/users/user/login', {'username': username, 'password': PASSWORD, 'stayLoggedIn': '0', '_csrf': token.group(1) if token else ''})
        check(status == 302 and '/users/user/login' not in location, f'Login failed for {username}: {status} {location}')
        return session

    def text(body):
        return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', re.sub(r'<(script|style)\b.*?</\1>', ' ', body, flags=re.S)))

    def follow(session, path):
        status, location, body = session.request('GET', path)
        hops = []
        while status in (301, 302, 303) and len(hops) < 5:
            hops.append(location)
            status, location, body = session.request('GET', re.sub(r'^https?://[^/]+', '', location))
        return status, hops, body

    PDF = b'%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n'

    def multipart(session, path, fields, filename, content):
        boundary = 'dewawi-download-sets'
        parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode() for name, value in fields.items()]
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="file[]"; filename="{filename}"\r\nContent-Type: application/pdf\r\n\r\n'.encode() + content + b'\r\n')
        body = b''.join(parts) + f'--{boundary}--\r\n'.encode()
        headers = {'Host': 'localhost', 'Content-Type': f'multipart/form-data; boundary={boundary}', 'Cookie': '; '.join(f'{k}={v}' for k, v in session.cookies.items())}
        connection = http.client.HTTPConnection('127.0.0.1', port, timeout=120)
        connection.request('POST', path, body, headers)
        response = connection.getresponse()
        payload = response.read().decode('utf-8', 'replace')
        connection.close()
        return response.status, response.getheader('Location') or '', payload

    def options(body):
        select = re.search(r'<select[^>]*name="setid"[^>]*>(.*?)</select>', body, re.S)
        check(select is not None, 'No set field on the page')
        return [(value, re.sub(r'\s+', ' ', label).strip(), 'selected' in attributes)
                for attributes, value, label in re.findall(r'<option([^>]*?value="([^"]*)"[^>]*)>(.*?)</option>', select.group(1), re.S)]

    def token(body):
        found = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', body) or re.search(r'name="_csrf" value="([a-f0-9]{64})"', body)
        check(found is not None, 'No CSRF token on the page')
        return found.group(1)

    def stored():
        return sql('SELECT id, setid, title, filename, clientid FROM download ORDER BY id')

    ids = seed
    own_sets = [('0', 'nicht kategorisiert'), (str(ids['brochures']), 'Prospekte'), (str(ids['prices']), 'Preislisten')]
    dora, fritz = login('ds-dora'), login('ds-fritz')

    # (a) Adding: the field offers the sets of the tenant, nothing deleted or foreign.
    status, location, body = dora.request('GET', '/contacts/download/add')
    check(status == 200, f'add page: {status} {location}')
    check([(value, label) for value, label, _ in options(body)] == own_sets, f'add page offers {options(body)}')
    check('Fremdes Set' not in body and 'Altes Set' not in body, 'The add page names a foreign or deleted set')
    # A set of the other tenant is refused when adding: nothing is stored.
    before = stored()
    status, location, body = multipart(dora, '/contacts/download/add', {'title': 'Katalog', 'setid': str(ids['foreign']), '_csrf': token(body)}, 'katalog.pdf', PDF)
    check(status in (200, 400) and stored() == before and not list((site / 'files').rglob('katalog.pdf')), f'A foreign set is accepted when adding: {status} {location} {stored()}')
    status, location, body = dora.request('GET', '/contacts/download/add')
    status, location, _ = multipart(dora, '/contacts/download/add', {'title': 'Katalog', 'setid': str(ids['brochures']), '_csrf': token(body)}, 'katalog.pdf', PDF)
    added = sql("SELECT setid, clientid FROM download WHERE title = 'Katalog'")
    check(status == 302 and added == f"{ids['brochures']}\t1" and (site / 'files/downloads/1/0/1/katalog.pdf').read_bytes() == PDF, f'Adding with an own set: {status} {location} {added}')
    # A file the downloads do not take leads back to the form with a message, not to an error page.
    before = stored()
    status, location, body = dora.request('GET', '/contacts/download/add')
    status, location, _ = multipart(dora, '/contacts/download/add', {'title': 'Skript', 'setid': str(ids['brochures']), '_csrf': token(body)}, 'skript.pdf', b'<?php echo 1;')
    check(status == 302 and location.endswith('/contacts/download/add') and stored() == before, f'A refused file: {status} {location}')
    status, _, body = dora.request('GET', '/contacts/download/add')
    check(status == 200 and 'Bitte überprüfen Sie Ihre Eingaben.' in text(body) and options(body), 'The refused file is not explained on the add page')

    # (b) Editing: the stored set is selected; a change is saved, a foreign set is not.
    path = f"/contacts/download/edit/id/{ids['download']}"
    status, location, body = dora.request('GET', path)
    check(status == 200 and [(v, l) for v, l, _ in options(body)] == own_sets, f'edit page offers {options(body)}')
    check([v for v, _, chosen in options(body) if chosen] == [str(ids['prices'])], f'The stored set is not selected: {options(body)}')
    csrf = token(body)
    status, _, answer = dora.request('POST', path, {'setid': str(ids['brochures'])}, {'X-DEWAWI-CSRF': csrf, 'X-Requested-With': 'XMLHttpRequest'})
    check(status == 200 and sql(f"SELECT setid FROM download WHERE id = {ids['download']}") == str(ids['brochures']), f'Changing the set is not saved: {status} {answer[:200]}')
    for refused in [ids['foreign'], ids['old'], 999999]:
        status, _, answer = dora.request('POST', path, {'setid': str(refused)}, {'X-DEWAWI-CSRF': csrf, 'X-Requested-With': 'XMLHttpRequest'})
        check(sql(f"SELECT setid FROM download WHERE id = {ids['download']}") == str(ids['brochures']) and '"setid"' not in answer, f'The set {refused} is accepted when saving the field: {status} {answer[:200]}')
    before = stored()
    status, location, _ = multipart(dora, path, {'MAX_FILE_SIZE': '10240000', 'title': 'Preisliste 2026', 'setid': str(ids['foreign']), '_csrf': csrf}, 'neu.pdf', PDF)
    check(status == 302 and location.endswith(path) and stored() == before and not list((site / 'files').rglob('neu.pdf')), f'A foreign set is accepted when replacing the file: {status} {location} {stored()}')
    status, location, body = dora.request('GET', path)
    check(status == 200 and 'Bitte überprüfen Sie Ihre Eingaben.' in text(body), 'The refusal is not explained on the edit page')
    # Replacing the file with an own set takes the file and the set.
    status, location, _ = multipart(dora, path, {'MAX_FILE_SIZE': '10240000', 'title': 'Preisliste 2027', 'setid': str(ids['prices']), '_csrf': token(body)}, 'neu.pdf', PDF)
    replaced = sql(f"SELECT setid, title, filename FROM download WHERE id = {ids['download']}")
    check(status == 302 and replaced == f"{ids['prices']}\tPreisliste 2027\tneu.pdf", f'Replacing the file: {status} {location} {replaced}')
    status, location, body = dora.request('GET', path)
    check([v for v, _, chosen in options(body) if chosen] == [str(ids['prices'])], f'The replaced set is not selected: {options(body)}')
    sql('UPDATE download SET locked = 0, lockedtime = NULL')

    # (c) The other tenant: its own set only, and the download of tenant 1 is not found.
    status, location, body = fritz.request('GET', '/contacts/download/add')
    check(status == 200 and [(v, l) for v, l, _ in options(body)] == [('0', 'nicht kategorisiert'), (str(ids['foreign']), 'Fremdes Set')], f'tenant 2 add page offers {options(body)}')
    status, location, body = follow(fritz, path)
    check('Preisliste 2027' not in body and 'Prospekte' not in body, f'tenant 2 sees the download of tenant 1: {status} {location}')

    # (d) In the browser a new download is added with the save button of the add page, at desktop and phone width.
    spec = importlib.util.spec_from_file_location('download_sets_browser', root / 'tests/site/accessibility-http.py')
    browser = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(browser)
    driver = browser.WebDriver()
    try:
        base = f'http://localhost:{port}'
        driver.navigate(base + '/users/user/login')
        for name, value in dora.cookies.items():
            driver.add_cookie(name, value)
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.navigate(base + '/contacts/download/add')
            state = driver.execute('var b=document.querySelector("form#download [type=submit]"); if(!b) return null; b.scrollIntoView({block:"center"}); var r=b.getBoundingClientRect(); return {left:r.left, right:r.right, height:r.height, width:innerWidth, overflow:document.documentElement.scrollWidth>innerWidth+1, hit:document.elementFromPoint(r.left+r.width/2, r.top+r.height/2)===b};')
            check(state is not None, f'The add page has no save button at {width} px')
            check(state['left'] >= 0 and state['right'] <= state['width'] + 1 and state['height'] > 0 and state['hit'] and not state['overflow'], f'The save button is not usable at {width} px: {state}')
            upload = work / f'prospekt-{width}.pdf'
            upload.write_bytes(PDF)
            driver.command('POST', f"/element/{driver.element('form#download [name=title]')}/value", {'text': f'Prospekt {width}'})
            driver.execute('var s=document.querySelector("form#download [name=setid]"); s.value=arguments[0]; s.dispatchEvent(new Event("change", {bubbles:true}));', [str(ids['prices'])])
            driver.command('POST', f"/element/{driver.element('form#download input[type=file]')}/value", {'text': str(upload)})
            driver.click('form#download [type=submit]')
            driver.wait('return !/\\/download\\/add/.test(location.pathname) && document.readyState === "complete"', 15)
            added = sql(f"SELECT setid, clientid, filename FROM download WHERE title = 'Prospekt {width}'")
            check(added == f"{ids['prices']}\t1\tprospekt-{width}.pdf" and (site / f'files/downloads/1/0/1/prospekt-{width}.pdf').read_bytes() == PDF, f'Adding with the save button at {width} px: {added}')
    finally:
        driver.close()

    log = php_log.read_text() if php_log.exists() else ''
    check('Fatal error' not in log and 'Uncaught' not in log, 'PHP errors: ' + log[-2000:])
    print(f'PASS: {checks} checks of the download sets of the contacts\' downloads through the real application (own and foreign tenant)')
finally:
    if server and server.poll() is None:
        os.killpg(server.pid, 15)
        server.wait(timeout=10)
    if database and database.poll() is None:
        database.terminate()
        database.wait(timeout=30)
    shutil.rmtree(work, ignore_errors=True)
