#!/usr/bin/env python3
"""Stock ledger bookings through the regular application: isolated Apache, PHP and MariaDB with the real index.php, Bootstrap
and plugin chain (ACL, CSRF, tenant). A transfer books an outflow at the source and an inflow at the target warehouse that
refer to each other; it needs a target of the tenant other than the source, keeps what was entered when refused, cannot
be changed in item, warehouse, quantity, kind or reason nor copied, keeps the date of both halves equal and is deleted as
a whole. Ordinary bookings work as before. No booking, change, copy, deletion, transfer or delivery of a reservation
takes the stock of a warehouse below zero and the refusal names item, warehouse, stock and shortage; only a correction
with a comment by a user who may edit the stock ledger may. The stock of another tenant counts for nothing. Synthetic
data only; nothing leaves the loopback."""
from datetime import datetime
import base64
import importlib.util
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
import sys
import tempfile
import time
from urllib.parse import urlencode
from zoneinfo import ZoneInfo

# A timeout or kill sends SIGTERM: run the cleanup below as on an interrupt.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
apache = shutil.which('apache2')
if not apache:
    raise SystemExit('Apache is required for this test')
PASSWORD = 'isolated-ledger-bookings-test-only'
DATABASE = 'dewawi_ledger_bookings_test'
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-ledger-bookings-'))
database = server = php_log = None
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

    # Tenant 1 with the warehouses Nord and Süd and two items with 10 and 5 in Nord; the foreign tenant 2 with its own warehouse.
    # Emil (2001) may work with items and edit the stock ledger, Karl (2002) may book but not edit the stock ledger.
    hashed = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', PASSWORD], check=True, capture_output=True, text=True).stdout
    seed = php(r'''
$db->query("SET SESSION sql_mode = ''");
foreach (['permission', 'user', 'warehouse'] as $table) $db->query('DELETE FROM ' . $table);
$db->query("INSERT INTO client (id, parentid, company, deleted) VALUES (2, 0, 'Fremder Mandant', 0)");
$db->query("INSERT INTO config (id, timezone, language, clientid) VALUES (2, 'Europe/Berlin', 'de_DE', 2)");
$all = ['view', 'add', 'edit', 'delete'];
foreach ([2001 => ['emil', $all], 2002 => ['karl', ['view', 'add', 'delete']]] as $id => [$name, $ledger]) {
	$row('user', ['id' => $id, 'username' => 'lb-' . $name, 'password' => HASH, 'name' => ucfirst($name) . ' Test', 'email' => $name . '@firma.test', 'admin' => 0, 'clientid' => 1, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => 1, 'deleted' => 0, 'default' => json_encode(['index' => ['view']]), 'items' => json_encode(['item' => $all, 'ledger' => $ledger, 'stockplanning' => $all])]);
}
$ids = [];
foreach (['north' => [1, 'NORD', 'Nord', 1], 'south' => [1, 'SUED', 'Süd', 0], 'foreign' => [2, 'FREMD', 'Fremdes Lager', 1]] as $key => [$client, $code, $title, $default]) {
	$ids[$key] = $row('warehouse', ['code' => $code, 'title' => $title, 'default' => $default, 'clientid' => $client, 'activated' => 1, 'deleted' => 0]);
}
$ids['item'] = $row('item', ['sku' => 'LB-1', 'title' => 'Verdichter LB', 'clientid' => 1, 'deleted' => 0]);
$ids['other'] = $row('item', ['sku' => 'LB-2', 'title' => 'Ventil LB', 'clientid' => 1, 'deleted' => 0]);
// Booked as since 1.1.5: the stock rows exist from the first booking on (an old booking without them follows below, VM-33).
$ids['initial'] = $row('ledger', ['itemid' => $ids['item'], 'warehouseid' => $ids['north'], 'type' => 'inflow', 'reason' => 'initial', 'quantity' => 10, 'ledgerdate' => '2026-12-01 10:00:00', 'clientid' => 1, 'deleted' => 0, 'created' => '2026-12-01 10:00:00']);
foreach ([$ids['item'] => 10, $ids['other'] => 5] as $itemId => $quantity) $row('itemstock', ['itemid' => $itemId, 'warehouseid' => $ids['north'], 'quantity' => $quantity, 'reserved' => 0, 'incoming' => 0, 'clientid' => 1, 'deleted' => 0, 'created' => '2026-12-01 10:00:00']);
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
            self.headers = {name.lower(): value for name, value in response.getheaders()}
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

    def token(session, path='/items/ledger/index'):
        return re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', session.request('GET', path)[2]).group(1)

    def stock():
        return {(int(item), int(warehouse)): float(quantity) for item, warehouse, quantity in
                (line.split('\t') for line in sql('SELECT itemid, warehouseid, quantity FROM itemstock WHERE clientid = 1 AND deleted = 0').splitlines())}

    def ledger():
        return [line.split('\t') for line in sql('SELECT id, itemid, warehouseid, type, reason, quantity, referencemodule, referencetype, referenceid, ledgerdate, deleted FROM ledger ORDER BY id').splitlines()]

    item, other, north, south, foreign = seed['item'], seed['other'], seed['north'], seed['south'], seed['foreign']
    emil = login('lb-emil')
    xhr = lambda csrf: {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': csrf}

    # The booking form offers the target warehouse of the tenant (not the foreign one), shown for a transfer only.
    status, _, body = emil.request('GET', '/items/ledger/add/reason/transfer')
    check(status == 200 and 'name="targetwarehouseid"' in body and '<span aria-current="page">Neu</span>' in body, f'add page: {status}')
    target_select = re.search(r'<select[^>]*name="targetwarehouseid".*?</select>', body, re.S).group(0)
    check('>Süd<' in target_select and 'Fremdes Lager' not in target_select, 'target warehouses: ' + target_select)
    csrf = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', body).group(1)

    def book(fields, positions, session=None):
        sent = {'_csrf': csrf, 'ledgerdate': '2026-12-24 09:30:00', 'comment': 'Umlagerung Test', **fields}
        for index, (item_id, quantity) in enumerate(positions):
            sent[f'positions[{index}][itemid]'] = str(item_id)
            sent[f'positions[{index}][sku]'] = ''
            sent[f'positions[{index}][quantity]'] = quantity
        return (session or emil).request('POST', '/items/ledger/add', sent)

    # Refused transfers book nothing and keep the form with what was entered: no target, the source as target, a foreign or
    # unknown target (VM-22: these two led to the general error page).
    before, before_stock = ledger(), stock()
    for target, message in [('', 'Bitte wählen Sie das Ziellager der Umlagerung.'), (str(north), 'Lager und Ziellager einer Umlagerung müssen verschieden sein.'),
                            (str(foreign), 'Bitte wählen Sie das Ziellager der Umlagerung.'), ('999999', 'Bitte wählen Sie das Ziellager der Umlagerung.')]:
        status, location, body = book({'reason': 'transfer', 'type': 'inflow', 'warehouseid': str(north), 'targetwarehouseid': target}, [(item, '3,5')])
        check(status == 200 and message in text(body), f'transfer to {target!r}: {status} {location} {text(body)[-300:]}')
        check('value="3,5"' in body and 'Umlagerung Test' in body, f'transfer to {target!r}: the entered values are lost')
    check(ledger() == before and stock() == before_stock, 'a refused transfer booked something')

    # A transfer of two items: per item an outflow at Nord and an inflow at Süd, referring to each other, whatever kind was sent.
    status, location, _ = book({'reason': 'transfer', 'type': 'inflow', 'warehouseid': str(north), 'targetwarehouseid': str(south)}, [(item, '4'), (other, '1,5')])
    check(status == 302 and re.search(r'/items/ledger(/index)?$', location), f'transfer: {status} {location}')
    rows = ledger()[len(before):]
    check(len(rows) == 4, f'transfer rows: {rows}')
    for out, into, item_id, quantity in [(rows[0], rows[1], item, '4.0000'), (rows[2], rows[3], other, '1.5000')]:
        check(out[1:9] == [str(item_id), str(north), 'outflow', 'transfer', quantity, 'items', 'ledger', into[0]], f'outflow: {out}')
        check(into[1:9] == [str(item_id), str(south), 'inflow', 'transfer', quantity, 'items', 'ledger', out[0]], f'inflow: {into}')
        check(out[9] == into[9] == '2026-12-24 09:30:00', f'transfer dates: {out[9]} {into[9]}')
    check(stock() == {(item, north): 6.0, (item, south): 4.0, (other, north): 3.5, (other, south): 1.5}, f'stock after the transfer: {stock()}')
    out_id, in_id = int(rows[0][0]), int(rows[1][0])

    # Item, warehouse, quantity, kind and reason of a half stay; references are not changed by editing; the date and the
    # comment can be changed, the date for both halves.
    csrf = token(emil, f'/items/ledger/edit/id/{out_id}')
    for field, value in [('quantity', '5'), ('warehouseid', str(south)), ('type', 'inflow'), ('reason', 'correction'), ('itemid', str(other))]:
        status, _, body = emil.request('POST', f'/items/ledger/edit/id/{out_id}', {field: value}, xhr(csrf))
        answer = json.loads(body)
        check(status == 200 and answer.get('ok') is False and 'lassen sich nicht ändern' in answer.get('message', ''), f'edit {field} of a transfer: {status} {body[:300]}')
    status, _, body = emil.request('POST', f'/items/ledger/edit/id/{out_id}', {'quantity': '4,0000', 'comment': 'Neu sortiert', 'referenceid': '0', 'referencetype': ''}, xhr(csrf))
    check(status == 200 and json.loads(body).get('ok') is True, f'edit the comment of a transfer: {status} {body[:300]}')
    status, _, body = emil.request('POST', f'/items/ledger/edit/id/{in_id}', {'ledgerdate': '2026-12-23 08:00:00'}, xhr(token(emil, f'/items/ledger/edit/id/{in_id}')))
    check(status == 200 and json.loads(body).get('ok') is True, f'edit the date of a transfer: {status} {body[:300]}')
    rows = {int(row[0]): row for row in ledger()}
    check(rows[out_id][6:9] == ['items', 'ledger', str(in_id)] and rows[in_id][6:9] == ['items', 'ledger', str(out_id)], 'references changed by editing')
    check(rows[out_id][9] == rows[in_id][9] == '2026-12-23 08:00:00', f'transfer dates after editing: {rows[out_id][9]} {rows[in_id][9]}')
    check(sql(f'SELECT comment FROM ledger WHERE id = {out_id}') == 'Neu sortiert', 'transfer comment not saved')
    check(stock()[(item, north)] == 6.0 and stock()[(item, south)] == 4.0, f'stock changed by editing a transfer: {stock()}')
    sql('UPDATE ledger SET locked = 0, lockedtime = NULL')

    # An ordinary booking becomes no transfer by editing, and a transfer is not copied.
    csrf = token(emil, f'/items/ledger/edit/id/{seed["initial"]}')
    status, _, body = emil.request('POST', f'/items/ledger/edit/id/{seed["initial"]}', {'reason': 'transfer'}, xhr(csrf))
    check(json.loads(body).get('ok') is False and 'neue Buchung mit Ziellager' in json.loads(body).get('message', ''), f'reason transfer by editing: {body[:300]}')
    count = len(ledger())
    status, _, body = emil.request('POST', f'/items/ledger/copy/id/{out_id}', {}, xhr(csrf))
    check(status == 200 and json.loads(body).get('ok') is False and 'nicht kopiert' in json.loads(body).get('message', ''), f'copy of a transfer: {status} {body[:300]}')
    check(len(ledger()) == count and stock()[(item, north)] == 6.0, 'a copy of a transfer was booked')
    sql('UPDATE ledger SET locked = 0, lockedtime = NULL')

    # The movement list names the counter entry and offers no copy of a transfer.
    status, _, body = emil.request('GET', '/items/ledger/index')
    check(status == 200 and f'Gegenbuchung #{in_id}' in text(body) and f'Gegenbuchung #{out_id}' in text(body), f'movement list: {status} {text(body)[-500:]}')
    copies = lambda record: re.search(rf'data-action="copy"[^>]*data-id="{record}"|data-id="{record}"[^>]*data-action="copy"', body)
    check(copies(seed['initial']) and not copies(out_id) and not copies(in_id), 'the movement list offers a copy of a transfer, or none of an ordinary booking')

    # Deleting one half deletes the transfer and reverts both halves once.
    status, _, body = emil.request('POST', '/items/ledger/delete', {'ids[]': str(in_id), '_delete_json': '1'}, xhr(token(emil)))
    answer = json.loads(body)
    check(status == 200 and answer.get('ok') is True and sorted(answer.get('deletedIds', [])) == sorted([out_id, in_id]), f'delete a transfer: {status} {body[:300]}')
    rows = {int(row[0]): row for row in ledger()}
    check(rows[out_id][10] == rows[in_id][10] == '1', 'transfer halves not deleted')
    check(stock()[(item, north)] == 10.0 and stock()[(item, south)] == 0.0, f'stock after deleting the transfer: {stock()}')

    # Ordinary bookings as before: an outflow, its copy and its deletion change the stock once each.
    csrf = token(emil, '/items/ledger/add')
    status, location, _ = book({'reason': 'delivery', 'type': 'outflow', 'warehouseid': str(north)}, [(item, '2')])
    check(status == 302, f'ordinary booking: {status} {location}')
    booked = int(ledger()[-1][0])
    check(ledger()[-1][1:9] == [str(item), str(north), 'outflow', 'delivery', '2.0000', 'NULL', 'NULL', 'NULL'] and stock()[(item, north)] == 8.0, f'ordinary booking: {ledger()[-1]} {stock()}')
    status, _, body = emil.request('POST', f'/items/ledger/copy/id/{booked}', {}, xhr(csrf))
    check(json.loads(body).get('ok') is True and stock()[(item, north)] == 6.0, f'copy of an ordinary booking: {body[:200]} {stock()}')
    status, _, body = emil.request('POST', '/items/ledger/delete', {'ids[]': str(booked), '_delete_json': '1'}, xhr(csrf))
    check(json.loads(body).get('deletedIds') == [booked] and stock()[(item, north)] == 8.0, f'delete an ordinary booking: {body[:200]} {stock()}')

    # Below zero only by a correction with a comment by a user who may edit the stock ledger. The stock of another tenant
    # for the same item and warehouse ids counts for nothing and stays as it is.
    sql(f"INSERT INTO itemstock (itemid, warehouseid, quantity, reserved, incoming, clientid, deleted) VALUES ({item}, {north}, 100, 0, 0, 2, 0)")
    karl = login('lb-karl')
    check(stock()[(item, north)] == 8.0, f'stock before the checks: {stock()}')
    short = lambda available, missing, hint=False: f'Der Bestand reicht nicht: LB-1 im Lager Nord, verfügbar {available}, es fehlen {missing}.' + (' Eine Korrektur unter 0 braucht einen Kommentar.' if hint else '')

    def refused(status, body, message, what):
        check(status == 200 and message in text(body), f'{what}: {status} {text(body)[-400:]}')

    count = len(ledger())
    status, _, body = book({'reason': 'delivery', 'type': 'outflow', 'warehouseid': str(north), 'comment': 'Lieferung'}, [(item, '9')])
    refused(status, body, short('8', '1'), 'delivery beyond the stock')
    status, _, body = book({'reason': 'correction', 'type': 'outflow', 'warehouseid': str(north), 'comment': ' '}, [(item, '9')])
    refused(status, body, short('8', '1', True), 'correction below zero without a comment')
    csrf = token(karl, '/items/ledger/add')
    status, _, body = book({'reason': 'correction', 'type': 'outflow', 'warehouseid': str(north), 'comment': 'Zählfehler'}, [(item, '9')], karl)
    refused(status, body, short('8', '1'), 'correction below zero without the right to edit the stock ledger')
    check(len(ledger()) == count and stock()[(item, north)] == 8.0, 'a refused booking changed the stock')
    csrf = token(emil, '/items/ledger/add')
    status, _, body = book({'reason': 'correction', 'type': 'outflow', 'warehouseid': str(north), 'comment': 'Zählfehler'}, [(item, '9')])
    check(status == 302 and stock()[(item, north)] == -1.0, f'correction below zero: {status} {stock()}')
    status, _, body = book({'reason': 'scrap', 'type': 'outflow', 'warehouseid': str(north), 'comment': 'Ausschuss'}, [(item, '0,5')])
    refused(status, body, short('0', '0,5'), 'outflow from a negative stock')
    status, _, body = book({'reason': 'correction', 'type': 'outflow', 'warehouseid': str(foreign), 'comment': 'Zählfehler'}, [(item, '1')])
    check(status >= 400 and stock()[(item, north)] == -1.0, f'correction in a foreign warehouse: {status}')
    check(sql(f'SELECT quantity FROM itemstock WHERE clientid = 2') == '100.0000', 'the stock of the foreign tenant changed')
    status, _, _ = book({'reason': 'receipt', 'type': 'inflow', 'warehouseid': str(north), 'comment': 'Eingang'}, [(item, '6')])
    receipt = int(ledger()[-1][0])
    check(status == 302 and stock()[(item, north)] == 5.0, f'receipt into a negative stock: {status} {stock()}')

    # Edits book the difference: down to zero, not below; the refusal comes back to the field.
    csrf = token(emil, f'/items/ledger/edit/id/{receipt}')
    status, _, body = emil.request('POST', f'/items/ledger/edit/id/{receipt}', {'quantity': '1'}, xhr(csrf))
    check(json.loads(body).get('ok') is True and stock()[(item, north)] == 0.0, f'edit the receipt down to zero: {body[:300]} {stock()}')
    status, _, body = emil.request('POST', f'/items/ledger/edit/id/{receipt}', {'quantity': '0,5'}, xhr(csrf))
    answer = json.loads(body)
    check(answer.get('ok') is False and answer.get('message') == short('0', '0,5'), f'edit the receipt below zero: {body[:300]}')
    check(sql(f'SELECT quantity FROM ledger WHERE id = {receipt}') == '1.0000' and stock()[(item, north)] == 0.0, 'a refused edit changed the booking or the stock')
    sql('UPDATE ledger SET locked = 0, lockedtime = NULL')

    # Deleting the receipt does not take the stock below zero; the list names that reason (VM-24: it showed only that the
    # booking cannot be deleted, as global.js shows registered keys only).
    status, _, body = emil.request('POST', '/items/ledger/delete', {'ids[]': str(receipt), '_delete_json': '1'}, xhr(csrf))
    answer = json.loads(body)
    check(answer.get('ok') is False and answer.get('blockedReasons', {}).get(str(receipt)) == 'MESSAGES_LEDGER_DELETE_STOCK', f'delete a receipt the stock no longer holds: {body[:300]}')
    status, _, page = emil.request('GET', '/items/ledger/index')
    check('MESSAGES_LEDGER_DELETE_STOCK' in page and 'danach unter null' in page, 'the list does not know the text of a stock refusal')
    check(ledger()[-1][10] == '0' and stock()[(item, north)] == 0.0, 'a refused deletion changed the stock')

    # A transfer takes no more than the source holds, and is not deleted once its target no longer holds it.
    status, _, body = book({'reason': 'transfer', 'warehouseid': str(north), 'targetwarehouseid': str(south)}, [(item, '3')])
    refused(status, body, short('0', '3'), 'transfer beyond the stock')
    book({'reason': 'receipt', 'type': 'inflow', 'warehouseid': str(north), 'comment': 'Eingang'}, [(item, '5')])
    book({'reason': 'transfer', 'warehouseid': str(north), 'targetwarehouseid': str(south)}, [(item, '4')])
    out_id, in_id = int(ledger()[-2][0]), int(ledger()[-1][0])
    book({'reason': 'delivery', 'type': 'outflow', 'warehouseid': str(south), 'comment': 'Lieferung'}, [(item, '3')])
    check(stock()[(item, north)] == 1.0 and stock()[(item, south)] == 1.0, f'stock before deleting the transfer: {stock()}')
    status, _, body = emil.request('POST', f'/items/ledger/copy/id/{ledger()[-1][0]}', {}, xhr(csrf))
    check(json.loads(body).get('ok') is False and 'im Lager Süd, verfügbar 1, es fehlen 2.' in json.loads(body).get('message', ''), f'copy of an outflow beyond the stock: {body[:300]}')
    status, _, body = emil.request('POST', '/items/ledger/delete', {'ids[]': str(out_id), '_delete_json': '1'}, xhr(csrf))
    answer = json.loads(body)
    check(answer.get('ok') is False and not answer.get('deletedIds') and answer.get('blockedReasons', {}).get(str(out_id)) == 'MESSAGES_LEDGER_DELETE_STOCK', f'delete a used transfer: {body[:400]}')
    rows = {int(row[0]): row for row in ledger()}
    check(rows[out_id][10] == rows[in_id][10] == '0' and stock()[(item, south)] == 1.0, 'a half of a used transfer was deleted')
    sql('UPDATE ledger SET locked = 0, lockedtime = NULL')

    # A booking from before the stock was kept (VM-33) never entered it: neither deleted from the list nor changed in its
    # quantity, though the stock would allow it; the reason reaches the list. A comment may still change.
    other = seed['other']
    old = int(php(f"echo $row('ledger', ['itemid' => {other}, 'warehouseid' => {north}, 'type' => 'inflow', 'reason' => 'receipt', 'quantity' => 3, 'ledgerdate' => '2020-01-01 08:00:00', 'clientid' => 1, 'deleted' => 0, 'created' => '2020-01-01 08:00:00']);"))
    uncounted = 'Diese Lagerbuchung stammt aus der Zeit vor der Bestandsführung und hat den Bestand nie verändert.'
    held = stock()[(other, north)]
    check(held >= 3, f'stock before the old booking: {stock()}')
    status, _, body = emil.request('POST', '/items/ledger/delete', {'ids[]': str(old), '_delete_json': '1'}, xhr(token(emil)))
    answer = json.loads(body)
    check(answer.get('ok') is False and answer.get('blockedReasons', {}).get(str(old)) == 'MESSAGES_LEDGER_UNCOUNTED' and not answer.get('deletedIds'), f'delete an old booking: {body[:300]}')
    status, _, page = emil.request('GET', '/items/ledger/index')
    check('MESSAGES_LEDGER_UNCOUNTED' in page and 'vor der Bestandsf' in page, 'the list does not know the text of the old booking')
    csrf = token(emil, f'/items/ledger/edit/id/{old}')
    status, _, body = emil.request('POST', f'/items/ledger/edit/id/{old}', {'quantity': '2'}, xhr(csrf))
    answer = json.loads(body)
    check(answer.get('ok') is False and answer.get('message', '').startswith(uncounted), f'edit the quantity of an old booking: {body[:300]}')
    status, _, body = emil.request('POST', f'/items/ledger/edit/id/{old}', {'comment': 'Altbestand geprüft'}, xhr(csrf))
    check(json.loads(body).get('ok') is True, f'edit the comment of an old booking: {body[:300]}')
    check(sql(f'SELECT quantity, deleted, comment FROM ledger WHERE id = {old}') == '3.0000\t0\tAltbestand geprüft' and stock()[(other, north)] == held, 'the old booking or the stock changed')
    sql('UPDATE ledger SET locked = 0, lockedtime = NULL')

    # Delivering a reservation takes no more than the stock holds, also when the reservation may overbook; the refusal says
    # what makes the way free.
    reservation = int(php(r"""$db->insert('stockplanning', ['type' => 'reservation', 'itemid' => ITEM, 'warehouseid' => NORTH, 'quantity' => 5, 'planningdate' => '2026-12-24', 'status' => 'planned', 'allowoverbooking' => 1, 'clientid' => 1, 'deleted' => 0]); echo (int)$db->lastInsertId();""".replace('ITEM', str(item)).replace('NORTH', str(north))))
    status, _, body = emil.request('POST', f'/items/stockplanning/apply/id/{reservation}', {'operation': 'fulfill', 'quantity': '2', 'ledgerdate': '2026-12-24'}, xhr(csrf))
    check(json.loads(body).get('ok') is False and json.loads(body).get('message') == 'Der Bestand reicht für diese Auslieferung nicht: LB-1 im Lager Nord, verfügbar 1, es fehlen 1. Buchen Sie zuerst einen Zugang oder eine Korrektur mit Kommentar.', f'deliver an overbookable reservation beyond the stock: {body[:300]}')
    check(stock()[(item, north)] == 1.0 and sql(f'SELECT fulfilled FROM stockplanning WHERE id = {reservation}') == '0.0000', 'a refused delivery changed the stock or the reservation')
    status, _, body = emil.request('POST', f'/items/stockplanning/apply/id/{reservation}', {'operation': 'fulfill', 'quantity': '1', 'ledgerdate': '2026-12-24'}, xhr(csrf))
    check(json.loads(body).get('ok') is True and stock()[(item, north)] == 0.0, f'deliver a reservation from the stock: {body[:300]} {stock()}')

    # English text of the refusal.
    check(emil.request('POST', '/users/user/language', {'language': 'en_US'}, xhr(csrf))[0] == 200, 'language change refused')
    status, _, body = book({'reason': 'delivery', 'type': 'outflow', 'warehouseid': str(north)}, [(item, '1')])
    refused(status, body, 'Not enough stock: LB-1 in warehouse Nord, available 0, short by 1.', 'English refusal')
    check(emil.request('POST', '/users/user/language', {'language': 'de_DE'}, xhr(csrf))[0] == 200, 'language change refused')

    # Stocktake: the count list of a warehouse with the expected stock, as page and CSV; the counted quantities give the
    # differences to check, which are booked with reason inventory by a user who may edit the stock ledger.
    today = datetime.now(ZoneInfo('Europe/Berlin')).strftime('%Y-%m-%d')
    german = lambda day: '.'.join(reversed(day.split('-')))
    sql(f"UPDATE item SET inventory = 1 WHERE id = {other}")
    sql(f"UPDATE item SET title = '=SUMME(A1)' WHERE id = {other}")
    current = stock()
    other_expected = ('%g' % current[(other, north)]).replace('.', ',')
    page = f'/items/ledger/add/reason/inventory/warehouseid/{north}'
    status, _, body = emil.request('GET', page)
    rows_of = lambda body: {int(m.group(1)): text(m.group(2)).strip() for m in re.finditer(r'<tr data-stocktake-item="(\d+)"[^>]*>(.*?)</tr>', body, re.S)}
    check(status == 200 and f'Zählliste Nord zum {german(today)}' in text(body), f'stocktake page: {status} {text(body)[-400:]}')
    # The breadcrumbs name the stocktake, not the new booking whose route serves it (VM-25).
    check('<span aria-current="page">Inventur</span>' in body and '<span aria-current="page">Neu</span>' not in body, 'the stocktake breadcrumbs do not end in Inventur')
    listed = rows_of(body)
    check(set(listed) == {item, other} and listed[item].startswith('LB-1 Verdichter LB 0') and 'name="counts[' in body, f'stocktake rows: {listed}')
    status, _, body = emil.request('GET', f'/items/ledger/add/reason/inventory/warehouseid/{north}/keyword/LB-2')
    check(set(rows_of(body)) == {other}, f'stocktake keyword filter: {rows_of(body)}')
    status, _, body = emil.request('GET', f'/items/ledger/add/reason/inventory?warehouseid={north}&date={today}&format=csv')
    check(status == 200 and emil.headers.get('content-type', '').startswith('text/csv') and f'inventur-NORD-{today}.csv' in emil.headers.get('content-disposition', ''), f'stocktake CSV: {status} {emil.headers}')
    lines = body.lstrip('﻿').splitlines()
    check(body.startswith('﻿') and lines[0].endswith(';Sollbestand;Gezählt') and lines[0].count(';') == 3 and lines[1] == 'LB-1;"Verdichter LB";0;' and lines[2] == f"LB-2;'=SUMME(A1);{other_expected};", f'stocktake CSV content: {lines}')
    # A past cut-off leaves out the bookings after it; a future or impossible date falls back to today.
    status, _, body = emil.request('GET', f'{page}/date/2026-12-02')
    later = float(sql(f"SELECT COALESCE(SUM(CASE WHEN type = 'outflow' THEN -quantity ELSE quantity END), 0) FROM ledger WHERE itemid = {item} AND warehouseid = {north} AND deleted = 0 AND clientid = 1 AND ledgerdate > '2026-12-02 23:59:59'"))
    expected_then = ('%g' % round(current[(item, north)] - later, 4)).replace('.', ',')
    check('Zählliste Nord zum 02.12.2026' in text(body) and rows_of(body)[item].endswith(' ' + expected_then), f'stocktake at a past date: {rows_of(body)} {expected_then}')
    for day in ['2099-01-01', '2026-02-30']:
        status, _, body = emil.request('GET', f'{page}/date/{day}')
        check('Der Stichtag ist ungültig oder liegt in der Zukunft' in text(body) and f'Zählliste Nord zum {german(today)}' in text(body), f'stocktake at {day}: {text(body)[-300:]}')
    status, _, body = emil.request('GET', f'/items/ledger/add/reason/inventory/warehouseid/{foreign}')
    check(status == 200 and 'Bitte wählen Sie ein Lager.' in text(body) and not rows_of(body) and 'Fremdes Lager' not in body, f'stocktake of a foreign warehouse: {status} {text(body)[-300:]}')

    def count(fields, counts, session=None, seen=None):
        sent = {'_csrf': token(session) if session else csrf, 'stocktake': '1', 'warehouseid': str(north), 'date': today, **fields}
        sent.update({f'counts[{key}]': value for key, value in counts.items()})
        sent.update({f'seen[{key}]': value for key, value in (seen or {}).items()})
        return (session or emil).request('POST', '/items/ledger/add/reason/inventory', sent)
    count_before = len(ledger())
    status, _, body = count({'step': 'preview'}, {item: '-1', other: 'viel'})
    check(status == 200 and 'als Zahl ab 0' in text(body) and body.count('aria-invalid="true"') == 2 and 'value="viel"' in body, f'invalid counts: {status} {text(body)[-300:]}')
    status, _, body = count({'step': 'preview'}, {item: '', other: ''})
    check('mindestens eine gezählte Menge' in text(body), f'nothing counted: {text(body)[-300:]}')
    status, _, body = count({'step': 'preview'}, {item: '2,5', other: other_expected})
    preview = rows_of(body)
    check(status == 200 and preview[item].endswith('0 2,5 +2,5') and preview[other].endswith(f'{other_expected} {other_expected} 0') and 'Differenzen buchen (1)' in text(body), f'stocktake preview: {preview} {text(body)[-300:]}')
    seen = dict(re.findall(r'name="seen\[(\d+)\]" value="([^"]*)"', body))
    check(seen == {str(item): '0', str(other): ('%g' % current[(other, north)])}, f'stocktake seen: {seen}')
    # Karl may count and check but not book; a stale expected stock, a foreign item and a foreign warehouse book nothing.
    karl = login('lb-karl')
    status, _, body = count({'step': 'preview'}, {item: '2,5'}, karl)
    check(status == 200 and 'Recht „Lagerbuch bearbeiten“' in text(body) and 'value="book"' not in body, f'stocktake preview without the right to edit: {text(body)[-300:]}')
    status, _, body = count({'step': 'book'}, {item: '2,5'}, karl, {item: '0'})
    check(status == 200 and 'Recht „Lagerbuch bearbeiten“' in text(body), f'stocktake booking without the right to edit: {status} {text(body)[-300:]}')
    status, _, body = count({'step': 'book'}, {item: '2,5'}, seen={item: '1'})
    check(status == 200 and 'Der Sollbestand hat sich seit der Prüfung geändert (LB-1).' in text(body), f'stocktake with a changed expected stock: {status} {text(body)[-300:]}')
    status, _, body = count({'step': 'book'}, {item: '2,5', 999999: '1'}, seen={item: '0', 999999: '0'})
    check(status == 200 and 'Artikel konnte nicht gefunden werden.' in text(body), f'stocktake with an unknown item: {status} {text(body)[-300:]}')
    status, location, body = count({'step': 'book', 'warehouseid': str(foreign)}, {item: '2,5'}, seen={item: '0'})
    check(status == 200 and 'Bitte wählen Sie ein Lager.' in text(body), f'stocktake booking in a foreign warehouse: {status} {location}')
    check(len(ledger()) == count_before and stock() == current, 'a refused stocktake booked something')
    # Booking: one entry for the difference, dated at the cut-off, then the list again with the result.
    status, location, _ = count({'step': 'book', 'comment': 'Zählung A'}, {item: '2,5', other: other_expected}, seen={item: '0', other: '%g' % current[(other, north)]})
    check(status == 302 and f'/items/ledger/add/reason/inventory/warehouseid/{north}/date/{today}' in location, f'stocktake booking: {status} {location}')
    added = ledger()[count_before:]
    check(len(added) == 1 and added[0][1:9] == [str(item), str(north), 'inflow', 'inventory', '2.5000', 'NULL', 'NULL', 'NULL'] and added[0][9].startswith(today), f'stocktake entries: {added}')
    check(sql(f'SELECT comment FROM ledger WHERE id = {added[0][0]}') == f'Inventur {german(today)} Zählung A', 'stocktake comment')
    check(stock()[(item, north)] == current[(item, north)] + 2.5 and stock()[(other, north)] == current[(other, north)], f'stock after the stocktake: {stock()}')
    status, _, body = emil.request('GET', location.replace('http://localhost', ''))
    check('Inventurdifferenzen gebucht: 1.' in text(body) and rows_of(body)[item].endswith(' 2,5'), f'stocktake result: {text(body)[-400:]}')
    # A second count of the day books the difference to the new expected stock, also downwards, and names the earlier entries.
    status, _, body = count({'step': 'preview'}, {item: '1'})
    check('schon 1 Inventurbuchungen' in text(body) and rows_of(body)[item].endswith('2,5 1 -1,5'), f'second stocktake preview: {text(body)[-400:]}')
    status, _, _ = count({'step': 'book'}, {item: '1'}, seen={item: '2.5'})
    check(status == 302 and ledger()[-1][3:6] == ['outflow', 'inventory', '1.5000'] and stock()[(item, north)] == current[(item, north)] + 1.0, f'second stocktake: {ledger()[-1]} {stock()}')
    sql(f"UPDATE item SET title = 'Ventil LB' WHERE id = {other}")

    # The form on a phone and on a desktop: a transfer asks for the target instead of the kind.
    spec = importlib.util.spec_from_file_location('ledger_browser', root / 'tests/site/accessibility-http.py')
    browser = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(browser)
    driver = browser.WebDriver()
    errors = []
    try:
        origin = f'http://127.0.0.1:{port}'
        driver.navigate(origin + '/users/user/login')
        for name, value in emil.cookies.items():
            driver.add_cookie(name, value)
        def open_page(path):
            driver.navigate(origin + path)
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
        def visible(selector):
            return driver.execute('var e=document.querySelector(arguments[0]);return !!e&&e.getClientRects().length>0&&getComputedStyle(e).visibility!=="hidden"', [selector])
        def wide():
            return driver.execute('return document.documentElement.scrollWidth')
        def shot(name):
            if os.environ.get('DEWAWI_SCREENSHOTS'):
                Path(os.environ['DEWAWI_SCREENSHOTS'], name).write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
        def click_text(selector, label):
            driver.execute('var m=[...document.querySelectorAll(arguments[0])].filter(e=>e.textContent.trim()===arguments[1]);if(m.length)m[0].setAttribute("data-dw-probe","1")', [selector, label])
            driver.click('[data-dw-probe="1"]')
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            open_page('/items/ledger/add')
            if width == 1280:
                # The day the date picker writes is booked as that day, also when editing; an unreadable date is refused.
                driver.click('[name="ledgerdate"]')
                driver.wait('return !!document.querySelector(".datepicker-container:not(.datepicker-hide)")')
                click_text('.datepicker-container:not(.datepicker-hide) li[data-view="day"]:not(.muted):not(.disabled)', '20')
                picked = driver.execute('return document.querySelector("[name=ledgerdate]").value')
                day = '-'.join(reversed(picked.split('.')))
                check(re.fullmatch(r'20\.\d\d\.\d{4}', picked), f'date picker value: {picked!r}')
                status, location, body = book({'reason': 'receipt', 'type': 'inflow', 'warehouseid': str(north), 'ledgerdate': picked}, [(item, '1')])
                check(status == 302 and ledger()[-1][4:6] == ['receipt', '1.0000'] and ledger()[-1][9] == day + ' 00:00:00', f'booking with the picked date {picked!r}: {status} {text(body)[-300:]} {ledger()[-1]}')
                receipt = int(ledger()[-1][0])
                count = len(ledger())
                status, location, body = book({'reason': 'receipt', 'type': 'inflow', 'warehouseid': str(north), 'ledgerdate': 'morgen'}, [(item, '1')])
                check(status == 200 and 'Bitte geben Sie das Buchungsdatum als Datum ein' in text(body) and 'value="morgen"' in body and len(ledger()) == count, f'booking with an invalid date: {status} {text(body)[-300:]}')
                edit_csrf = token(emil, f'/items/ledger/edit/id/{receipt}')
                status, _, body = emil.request('POST', f'/items/ledger/edit/id/{receipt}', {'ledgerdate': '21.12.2026'}, xhr(edit_csrf))
                check(status == 200 and json.loads(body).get('ok') is True and sql(f'SELECT ledgerdate FROM ledger WHERE id = {receipt}') == '2026-12-21 00:00:00', f'edit with a picked date: {status} {body[:300]}')
                status, _, body = emil.request('POST', f'/items/ledger/edit/id/{receipt}', {'ledgerdate': 'morgen'}, xhr(edit_csrf))
                check(json.loads(body).get('ok') is not True and sql(f'SELECT ledgerdate FROM ledger WHERE id = {receipt}') == '2026-12-21 00:00:00', f'edit with an invalid date: {status} {body[:300]}')
                sql('UPDATE ledger SET locked = 0, lockedtime = NULL')
                open_page('/items/ledger/add')
            check(not visible('[name="targetwarehouseid"]') and visible('[name="type"]'), f'{width} px: target shown before a transfer')
            driver.execute('var s=document.querySelector("[name=reason]");s.value="transfer";s.dispatchEvent(new Event("change",{bubbles:true}))')
            check(visible('[name="targetwarehouseid"]') and not visible('[name="type"]'), f'{width} px: no target for a transfer')
            check(wide() <= width, f'{width} px: the form is wider than the screen')
            shot(f'ledger-transfer-{width}.png')
            errors += driver.execute('return window.dwErrors')
            # The stocktake: count list, then the differences to book, within the screen.
            open_page(f'/items/ledger/add/reason/inventory/warehouseid/{north}')
            check(wide() <= width, f'{width} px: the count list is wider than the screen')
            driver.execute('var e=document.querySelector(arguments[0]);e.value="4";e.dispatchEvent(new Event("input",{bubbles:true}))', [f'[name="counts[{item}]"]'])
            shot(f'stocktake-list-{width}.png')
            errors += driver.execute('return window.dwErrors')
            click_text('button', 'Differenzen prüfen')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("button[value=book]")', 10)
            check(visible('button[value="book"]') and 'Differenzen buchen (1)' in driver.execute('return document.querySelector("button[value=book]").textContent') and visible(f'tr[data-stocktake-item="{item}"]'), f'{width} px: no differences to book')
            check(wide() <= width, f'{width} px: the differences are wider than the screen')
            shot(f'stocktake-preview-{width}.png')
    finally:
        driver.close()
    check(not errors, f'script errors: {errors}')

    log = php_log.read_text() if php_log.exists() else ''
    check('Fatal error' not in log and 'Uncaught' not in log, 'PHP errors: ' + log[-2000:])
    print(f'PASS: {checks} checks of stock ledger bookings, transfers and stocktakes through the real application')
finally:
    if sys.exc_info()[0] and php_log and php_log.exists():
        print('PHP log:\n' + php_log.read_text()[-6000:], file=sys.stderr)
    if server and server.poll() is None:
        os.killpg(server.pid, 15)
        server.wait(timeout=10)
    if database and database.poll() is None:
        database.terminate()
        database.wait(timeout=30)
    shutil.rmtree(work, ignore_errors=True)
