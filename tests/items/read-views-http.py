#!/usr/bin/env python3
"""Read-only pages of items, stock ledger entries, price rules, item lists and variants through the regular application: isolated Apache, PHP
and MariaDB with the real index.php, Bootstrap and plugin chain (ACL, CSRF, tenant). A user who may only view them opens
the view page of each with no writable field, lands on that view page with a read-only hint instead of a refusal when
opening the edit page, is still refused when saving, adding or calling it by script, gets "not found"
for a record of a foreign tenant without seeing its title, and an editor opens the edit page as before. Synthetic data
only; nothing leaves the loopback."""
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

# A timeout or kill sends SIGTERM: run the cleanup below as on an interrupt.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
apache = shutil.which('apache2')
if not apache:
    raise SystemExit('Apache is required for this test')
PASSWORD = 'isolated-read-views-test-only'
DATABASE = 'dewawi_read_views_test'
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-read-views-'))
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

    # Tenant 1 and the foreign tenant 2, each with an item, a stock ledger entry, a price rule and an item list. Rita (2001) may only
    # view items, ledger entries, price rules and item lists; Emil (2002) and Erik (2004) may edit them; Nina (2003) has no
    # item rights.
    hashed = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', PASSWORD], check=True, capture_output=True, text=True).stdout
    seed = php(r'''
$db->query("SET SESSION sql_mode = ''");
foreach (['permission', 'user'] as $table) $db->query('DELETE FROM ' . $table);
$db->query("INSERT INTO client (id, parentid, company, deleted) VALUES (2, 0, 'Fremder Mandant', 0)");
$db->query("INSERT INTO config (id, timezone, language, clientid) VALUES (2, 'Europe/Berlin', 'de_DE', 2)");
$all = ['view', 'add', 'edit', 'delete'];
foreach ([2001 => ['rita', ['view']], 2002 => ['emil', $all], 2003 => ['nina', []], 2004 => ['erik', $all]] as $id => [$name, $rights]) {
	$row('user', ['id' => $id, 'username' => 'rv-' . $name, 'password' => HASH, 'name' => ucfirst($name) . ' Test', 'email' => $name . '@firma.test', 'admin' => 0, 'clientid' => 1, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => 1, 'deleted' => 0, 'default' => json_encode(['index' => ['view']]),
		'items' => json_encode(['item' => $rights, 'ledger' => $rights, 'pricerule' => $rights])]);
}
$ids = [];
foreach ([1 => 'Eigener', 2 => 'Fremder'] as $client => $label) {
	$item = $row('item', ['sku' => 'RV-' . $client, 'title' => $label . ' Verdichter', 'clientid' => $client, 'deleted' => 0]);
	$ids[$client] = ['item' => $item,
		'ledger' => $row('ledger', ['itemid' => $item, 'warehouseid' => 0, 'type' => 'in', 'reason' => 'correction', 'quantity' => 3, 'ledgerdate' => '2026-12-01 10:00:00',
			'comment' => $label . ' Lagerzugang', 'clientid' => $client, 'deleted' => 0]),
		'pricerule' => $row('pricerule', ['title' => $label . ' Rabatt', 'amount' => 5, 'action' => 'bypercent', 'clientid' => $client, 'activated' => 1, 'deleted' => 0]),
		'variant' => $row('item', ['sku' => 'RV-' . $client . '-V', 'title' => $label . ' Variante', 'parentid' => $item, 'clientid' => $client, 'deleted' => 0]),
		'itemlist' => $row('itemlist', ['title' => $label . ' Preisliste', 'templateid' => 0, 'language' => 'de_DE', 'clientid' => $client, 'deleted' => 0])];
}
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

    # Fields of the page content a user could change: inputs, selects and text areas that are neither hidden nor
    # read-only or disabled. The header search of the layout is not part of the record.
    def writable(body):
        content = body.split('id="content"', 1)[-1]
        found = []
        for tag, attributes in re.findall(r'<(input|select|textarea)\b([^>]*)>', content):
            kind = re.search(r'\btype="([^"]*)"', attributes)
            if tag == 'input' and kind and kind.group(1) in ('hidden', 'submit', 'button', 'reset'):
                continue
            if re.search(r'(?:^|\s)(readonly|disabled)(?=[\s=/]|$)', attributes):
                continue
            name = re.search(r'\bname="([^"]*)"', attributes)
            found.append(tag + ':' + (name.group(1) if name else '?'))
        return found

    def text(body):
        return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', re.sub(r'<(script|style)\b.*?</\1>', ' ', body, flags=re.S)))

    def follow(session, path):
        status, location, body = session.request('GET', path)
        hops = []
        while status in (301, 302, 303) and len(hops) < 5:
            hops.append(location)
            status, location, body = session.request('GET', re.sub(r'^https?://[^/]+', '', location))
        return status, hops, body

    def records():
        return sql('SELECT COUNT(*), MAX(modified), SUM(deleted) FROM item; SELECT COUNT(*), MAX(modified), SUM(deleted) FROM ledger; SELECT COUNT(*), MAX(modified), SUM(deleted) FROM pricerule; SELECT COUNT(*), MAX(modified), SUM(deleted) FROM itemlist;')

    own, foreign = seed['1'], seed['2']
    titles = {'item': ('Eigener Verdichter', 'Fremder Verdichter'), 'ledger': ('Eigener Lagerzugang', 'Fremder Lagerzugang'), 'pricerule': ('Eigener Rabatt', 'Fremder Rabatt'), 'itemlist': ('Eigener Preisliste', 'Fremder Preisliste')}
    before = records()
    rita, emil, nina, erik = login('rv-rita'), login('rv-emil'), login('rv-nina'), login('rv-erik')
    READ_ONLY, DENIED = 'Sie haben hier nur Lesezugriff.', 'Zugriff verweigert'
    for controller in ['item', 'ledger', 'pricerule', 'itemlist']:
        mine, theirs = titles[controller]
        # (a) The reader sees the record on its view page, and nothing on it can be changed.
        path = f'/items/{controller}/view/id/{own[controller]}'
        status, location, body = rita.request('GET', path)
        check(status == 200, f'{path}: {status} {location}')
        check('Ein Fehler ist aufgetreten' not in body and 'An error occurred' not in body, f'{path}: error page')
        check(mine in body, f'{path}: the record {mine} is not shown')
        check(writable(body) == [], f'{path}: writable fields for a reader: {writable(body)}')
        # (b) The edit page leads the reader to the view page instead of the error page.
        status, hops, body = follow(rita, f'/items/{controller}/edit/id/{own[controller]}')
        check(status == 200 and hops and hops[0].endswith(path), f'{controller} edit for a reader: {status} {hops}')
        check(mine in body and writable(body) == [] and 'Ein Fehler ist aufgetreten' not in body, f'{controller} edit for a reader: not the view page')
        # Reading is allowed there: a neutral hint, not a refusal, also right after a refusal of the item before.
        check('dw-alert--info' in body and READ_ONLY in text(body) and DENIED not in text(body), f'{controller} edit for a reader: no read-only hint or a refusal')
        # Saving, adding and script calls stay refused, with the refusal (POST and XHR keep their 403).
        edit = f'/items/{controller}/edit/id/{own[controller]}'
        token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', body).group(1)
        status, _, _ = rita.request('POST', edit, {'_csrf': token, 'title': 'Geändert', 'comment': 'Geändert'})
        check(status == 403, f'{controller} save by form for a reader: {status}')
        for method in ['GET', 'POST']:
            status, _, _ = rita.request(method, edit, {'title': 'Geändert'} if method == 'POST' else None, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': token})
            check(status == 403, f'{controller} {method} by script for a reader: {status}')
        status, hops, body = follow(rita, f'/items/{controller}/add')
        check(status == 200 and hops and hops[-1].endswith(f'/items/{controller}') and DENIED in text(body) and READ_ONLY not in text(body), f'{controller} add for a reader: {status} {hops}')
        # Without the right to view, the page is refused and says so.
        for action in ['view', 'edit']:
            status, _, body = nina.request('GET', f'/items/{controller}/{action}/id/{own[controller]}', None, {'Accept': 'text/html'})
            check(status == 403 and 'fehlt Ihnen die Berechtigung' in body and mine not in body, f'{controller} {action} without rights: {status}')
        # (c) A record of the foreign tenant is not found, on its view and its edit page, for the reader and the editor.
        # A record that does not exist answers like a foreign one: the plugin decides without looking it up.
        for user, session in [('reader', rita), ('editor', emil)]:
            for action, record in [('view', foreign[controller]), ('edit', foreign[controller]), ('edit', 999999)]:
                foreign_path = f'/items/{controller}/{action}/id/{record}'
                status, hops, body = follow(session, foreign_path)
                check(theirs not in body, f'{foreign_path} ({user}): the foreign record is shown')
                check(status in (200, 403, 404) and 'nicht gefunden' in text(body), f'{foreign_path} ({user}): {status} {hops}, no "not found" message')
        # (d) The editor opens the edit page as before, with its fields.
        path = f'/items/{controller}/edit/id/{own[controller]}'
        status, location, body = emil.request('GET', path)
        check(status == 200 and mine in body, f'{path} (editor): {status} {location}')
        check(len(writable(body)) > 0, f'{path} (editor): no writable fields')
        # The open edit page locks the record (as its script does); another editor is told who works on it, as plain text.
        if controller == 'item':
            token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', body).group(1)
            check(emil.request('POST', f'/items/item/lock/id/{own["item"]}', {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': token})[0] == 200, 'item lock refused')
            status, hops, body = follow(erik, path)
            check(hops and 'Der Eintrag wird von Emil Test bearbeitet.' in text(body) and '&lt;b&gt;' not in body and '<b>' not in text(body), f'{path} locked by another editor: {status} {hops} {text(body)[-300:]}')
        sql(f'UPDATE {controller} SET locked = 0, lockedtime = NULL')
    # A variant is an item: its view page is the item view page, also for a reader who opens the variant edit endpoint,
    # and a variant of the foreign tenant is not found.
    for user, session, source in [('reader', rita, 'view'), ('reader', rita, 'edit'), ('editor', emil, 'view')]:
        path = f'/items/item/view/id/{own["variant"]}'
        status, hops, body = follow(session, f'/items/variant/{source}/id/{own["variant"]}')
        check(status == 200 and hops and hops[-1].endswith(path), f'variant {source} ({user}): {status} {hops}')
        check('Eigener Variante' in body and 'MESSAGES_' not in text(body) and 'Ein Fehler ist aufgetreten' not in body, f'variant {source} ({user}): not the item page')
        check(writable(body) == [], f'variant {source} ({user}): writable fields {writable(body)}')
        status, hops, body = follow(session, f'/items/variant/{source}/id/{foreign["variant"]}')
        check('Fremder Variante' not in body and 'nicht gefunden' in text(body), f'foreign variant {source} ({user}): {status} {hops}')
    # The hint in English, and the redirected edit page is still logged as refused.
    token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', rita.request('GET', f'/items/item/view/id/{own["item"]}')[2]).group(1)
    check(rita.request('POST', '/users/user/language', {'language': 'en_US'}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': token})[0] == 200, 'language change refused')
    status, hops, body = follow(rita, f'/items/item/edit/id/{own["item"]}')
    check(status == 200 and 'You have read-only access here.' in text(body) and 'Access denied' not in text(body), f'English read-only hint: {status} {hops}')
    log = php_log.read_text() if php_log.exists() else ''
    check(all(f'NO_PERMIT/items/{controller}/edit' in log for controller in ['item', 'ledger', 'pricerule', 'itemlist']), 'redirected edit pages not logged as refused')
    # Viewing changes no record (the edit page of the editor only locks it).
    check(records() == before, f'records changed: {before} -> {records()}')
    log = php_log.read_text() if php_log.exists() else ''
    check('Fatal error' not in log and 'Uncaught' not in log, 'PHP errors: ' + log[-2000:])
    print(f'PASS: {checks} checks of the read-only item, ledger, price rule, item list and variant pages through the real application (reader, editor, refusals, foreign tenant)')
finally:
    if server and server.poll() is None:
        os.killpg(server.pid, 15)
        server.wait(timeout=10)
    if database and database.poll() is None:
        database.terminate()
        database.wait(timeout=30)
    shutil.rmtree(work, ignore_errors=True)
