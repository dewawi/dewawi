#!/usr/bin/env python3
"""What is current for a contact (Contacts_Service_ContactOverview) through the regular application: isolated Apache,
PHP and MariaDB with the real index.php, Bootstrap and plugin chain (ACL, CSRF, tenant), then Chromium (chromedriver) in
German and English at 1280 and 390 px. Checks open tasks, quotes, processes, drafts, shop inquiries and messages per
permission, mailbox membership and tenant (parent, child, foreign), a contact without anything current, the way to all
entries in the tabs, tasks in the history, bounded output and page times with 3,000 historical documents. Synthetic data
only; nothing leaves the loopback. Screenshots are kept with DEWAWI_OVERVIEW_SCREENSHOTS=<directory>."""
import base64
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
import statistics
import subprocess
import tempfile
import time
from urllib.parse import urlencode

# A timeout or kill sends SIGTERM: run the cleanup below as on an interrupt.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
apache = shutil.which('apache2')
if not apache or not shutil.which('chromedriver'):
    raise SystemExit('Apache and chromedriver are required for this test')
PASSWORD = 'isolated-contact-overview-test-only'
DATABASE = 'dewawi_contact_overview_test'
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-contact-overview-'))
database = server = driver = None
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

    # Tenant 1 with child tenant 3 (shares contacts, keeps its own quotes and tasks) and the foreign tenant 2.
    # Anna (2001) has all rights and is a member of the shared mailbox "Info"; Otto (2003) only views contacts and quotes and
    # has no mailbox; Berta (2006) has a personal mailbox; Kim (2008) works in the child tenant; Fritz (2005) in tenant 2.
    # Contact 3001 (number 31001) has a little of everything and 3,000 historical documents; 3002 has nothing current.
    hashed = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', PASSWORD], check=True, capture_output=True, text=True).stdout
    seed = php(r'''
date_default_timezone_set('Europe/Berlin'); // dates as the application sees them (config.timezone of the tenants)
$db->query("SET SESSION sql_mode = ''");
$now = gmdate('Y-m-d H:i:s');
$day = static fn(int $days) => date('Y-m-d', strtotime($days . ' days'));
foreach (['permission', 'user'] as $table) $db->query('DELETE FROM ' . $table);
$db->query("INSERT INTO client (id, parentid, company, deleted) VALUES (2, 0, 'Fremder Mandant', 0), (3, 1, 'Kindmandant', 0)");
$db->query("INSERT INTO config (id, timezone, language, clientid) VALUES (2, 'Europe/Berlin', 'de_DE', 2), (3, 'Europe/Berlin', 'de_DE', 3)");
$all = ['view', 'add', 'edit', 'delete'];
$full = ['default' => ['index' => ['view']], 'contacts' => ['contact' => $all], 'sales' => array_fill_keys(['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'reminder'], $all),
	'purchases' => array_fill_keys(['quoterequest', 'purchaseorder'], $all), 'processes' => ['process' => $all]];
$viewer = ['default' => ['index' => ['view']], 'contacts' => ['contact' => ['view']], 'sales' => ['quote' => ['view']]];
$nocontacts = ['default' => ['index' => ['view']], 'sales' => ['quote' => ['view']], 'processes' => ['process' => ['view']]];
$nosales = ['default' => ['index' => ['view']], 'contacts' => ['contact' => ['view']], 'processes' => ['process' => ['view']]];
foreach ([2001 => ['anna', 1, $full], 2003 => ['otto', 1, $viewer], 2010 => ['nora', 1, $nocontacts], 2006 => ['berta', 1, $full], 2008 => ['kim', 3, $viewer], 2005 => ['fritz', 2, $full], 2012 => ['paul', 1, $nosales]] as $id => [$name, $client, $rights]) {
	$row('user', ['id' => $id, 'username' => 'ov-' . $name, 'password' => HASH, 'name' => ucfirst($name) . ' Test', 'email' => $name . '@firma.test', 'admin' => 0, 'clientid' => $client, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0] + array_map('json_encode', $rights));
}
foreach ([3001 => [31001, 'Kälte & Söhne GmbH', 1], 3002 => [31002, 'Ruhig AG', 1], 3901 => [31001, 'Fremde GmbH', 2]] as $id => [$number, $name, $client]) {
	$row('contact', ['id' => $id, 'contactid' => $number, 'catid' => 0, 'name1' => $name, 'clientid' => $client, 'deleted' => 0]);
	$row('address', ['parentid' => $id, 'module' => 'contacts', 'controller' => 'contact', 'type' => 'billing', 'city' => 'Kassel', 'clientid' => $client, 'deleted' => 0]);
}
// Tasks: overdue, today, later and without a day are open; completed, cancelled, deleted, foreign and child ones are not Anna's.
$task = static fn(string $title, ?string $due, array $values = []) => $row('task', $values + ['contactid' => 31001, 'title' => $title, 'duedate' => $due, 'responsible' => 2001, 'state' => 100, 'clientid' => 1, 'deleted' => 0]);
$task('Rückruf überfällig', $day(-3)); $task('Angebot nachfassen heute', $day(0)); $task('Wartung planen', $day(5)); $task('Ohne Termin', null);
$task('Erledigte Aufgabe', $day(-1), ['completed' => 1, 'state' => 105]); $task('Stornierte Aufgabe', $day(-1), ['cancelled' => 1, 'state' => 106]);
$task('Gelöschte Aufgabe', $day(-1), ['deleted' => 1]); $task('Fremdaufgabe', $day(-1), ['clientid' => 2]); $task('Kindaufgabe', $day(1), ['clientid' => 3]);
// Processes: two open, one completed, one cancelled.
foreach ([['Projekt Kühlhaus', 0, 101], ['Projekt Tiefkühlraum', 0, 100], ['Altes Projekt', 1, 105], ['Abgebrochenes Projekt', 0, 106]] as [$title, $completed, $state])
	$row('process', ['title' => $title, 'contactid' => 31001, 'completed' => $completed, 'cancelled' => $state === 106 ? 1 : 0, 'state' => $state, 'responsibleid' => 2001, 'clientid' => 1, 'deleted' => 0]);
// Quotes: sent ten days ago (follow-up due), not sent, continued by an issued sales order, cancelled, a draft, a child one.
$quote = static fn(array $values) => $row('quote', $values + ['contactid' => 31001, 'billingname1' => 'Kälte & Söhne GmbH', 'quotedate' => $day(-12), 'state' => 105, 'clientid' => 1, 'deleted' => 0]);
$sent = $quote(['quoteid' => 41001, 'title' => 'Kühlzelle']);
$quote(['quoteid' => 41002, 'title' => 'Kühlregal', 'quotedate' => $day(-2)]);
$quote(['quoteid' => 41003, 'title' => 'Weitergeführt']);
$row('salesorder', ['salesorderid' => 51003, 'quoteid' => 41003, 'contactid' => 31001, 'title' => 'Auftrag Weitergeführt', 'state' => 105, 'clientid' => 1, 'deleted' => 0]);
$quote(['quoteid' => 41004, 'title' => 'Storniertes Angebot', 'cancelled' => 1, 'state' => 106]);
$quote(['quoteid' => null, 'title' => 'Entwurf Kühlturm', 'quotedate' => null, 'state' => 100]);
$quote(['quoteid' => 61001, 'title' => 'Kindangebot', 'clientid' => 3]);
$row('salesorder', ['salesorderid' => null, 'contactid' => 31001, 'title' => 'Auftrag in Arbeit', 'state' => 100, 'clientid' => 1, 'deleted' => 0, 'modified' => $day(-1) . ' 10:00:00']);
$row('purchaseorder', ['purchaseorderid' => null, 'contactid' => 31001, 'title' => 'Bestellung in Arbeit', 'state' => 100, 'clientid' => 1, 'deleted' => 0]);
$row('invoice', ['invoiceid' => null, 'contactid' => 31001, 'title' => 'Fremde Rechnung', 'state' => 100, 'clientid' => 2, 'deleted' => 0]);
// 3,000 historical documents of the contact: cancelled quotes and issued invoices.
$db->beginTransaction();
for ($i = 0; $i < 1500; $i++) {
	$db->insert('quote', ['quoteid' => 30000 + $i, 'contactid' => 31001, 'title' => 'Historisches Angebot ' . $i, 'quotedate' => '2020-01-01', 'state' => 106, 'cancelled' => 1, 'clientid' => 1, 'deleted' => 0]);
	$db->insert('invoice', ['invoiceid' => 70000 + $i, 'contactid' => 31001, 'title' => 'Historische Rechnung ' . $i, 'invoicedate' => '2021-01-01', 'state' => 105, 'clientid' => 1, 'deleted' => 0]);
}
$db->commit();
// Shop inquiries: one new of the contact, one completed, one of another tenant with the same internal ID.
$inquiries = [];
foreach ([['new', 1], ['completed', 1], ['new', 2]] as $i => [$status, $client])
	$inquiries[] = $row('shopinquirydata', ['formid' => 1, 'shopid' => 1, 'token' => 'ov-' . $i, 'data' => '{}', 'status' => $status, 'contactid' => 3001, 'quoteid' => 0, 'clientid' => $client, 'created' => $day(-1) . ' 09:00:00', 'deleted' => 0]);
// Messages: a sending of the contact and of quote 41001 from DEWAWI, two of the shared mailbox "Info" and one of Berta's
// personal mailbox assigned to the contact.
$mail = static fn(int $document, string $module, string $controller, string $subject, string $sentAt) => $row('emailmessage', ['contactid' => 3001, 'documentid' => $document, 'module' => $module, 'controller' => $controller,
	'sender' => 'info@firma.test', 'recipient' => 'max@kaelte.test', 'subject' => $subject, 'body' => 'Anbei', 'clientid' => 1, 'messagesent' => $sentAt, 'messagesentby' => 2001, 'response' => 'sent', 'deliverystatus' => 'accepted', 'deleted' => 0]);
$mail(0, 'contacts', 'contact', 'Allgemeine Information', $day(-20) . ' 09:00:00');
$mail($sent, 'sales', 'quote', 'Ihr Angebot 41001', $day(-10) . ' 09:00:00');
$box = static function (array $values) use ($db, $now): int { $db->insert('mailbox', $values + ['created' => $now]); return (int)$db->lastInsertId(); };
$info = $box(['clientid' => 1, 'name' => 'Info', 'address' => 'info@firma.test', 'type' => 'shared']);
$own = $box(['clientid' => 1, 'name' => 'Berta privat', 'address' => 'berta@firma.test', 'type' => 'personal', 'owneruserid' => 2006]);
foreach ([[$info, 2001], [$own, 2006]] as [$mailbox, $user]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $mailbox, 'userid' => $user, 'canwork' => 1, 'created' => $now]);
$messages = [];
foreach ([[$info, 'Rückfrage Kühlzelle', 2], [$info, 'Liefertermin Kühlregal', 1], [$own, 'Privat Berta', 0]] as $i => [$mailbox, $subject, $hours]) {
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'overview' . $i), 'source' => 'import', 'folder' => 'INBOX', 'subject' => $subject,
		'fromname' => 'Max Mustermann', 'fromaddress' => 'max@kaelte.test', 'recipients' => json_encode([['name' => '', 'address' => 'info@firma.test']]), 'bodytext' => $subject, 'searchtext' => $subject,
		'receivedutc' => gmdate('Y-m-d H:i:s', time() - $hours * 3600), 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/overview/' . $i, 'rawsize' => 1, 'rawsha256' => str_repeat('a', 64), 'created' => $now]);
	$messages[$subject] = (int)$db->lastInsertId();
	$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $messages[$subject], 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => 3001, 'created' => $now, 'createdby' => 2001]);
}
echo json_encode(['messages' => $messages, 'inquiry' => $inquiries[0]]);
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
    base = f'http://localhost:{port}'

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

    # The overview as the page shows it: per category its total and the texts of its entries.
    def overview(page):
        block = re.search(r'<details class="dw-contact-overview".*?</details>', page, re.S)
        if not block:
            return None
        found = {}
        for key, body in re.findall(r'data-contact-overview-section-key="([a-z]+)".*?>(.*?)</section>', block.group(0), re.S):
            total = int(re.search(r'dw-contact-overview__count">(\d+)<', body).group(1))
            items = [re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', item)).strip() for item in re.findall(r'<li class="dw-contact-overview__item">(.*?)</li>', body, re.S)]
            found[key] = (total, items)
        return found

    def page(session, path):
        status, location, body = session.request('GET', path)
        check(status == 200, f'{path}: {status} {location}')
        return body

    # Rows the pages must never change (opening an edit page only locks the contact).
    def records():
        return sql('SELECT COUNT(*), MAX(modified) FROM task; SELECT COUNT(*), MAX(modified) FROM process; SELECT COUNT(*), MAX(modified) FROM quote; SELECT COUNT(*) FROM salesorder; '
                   'SELECT COUNT(*) FROM emailmessage; SELECT COUNT(*) FROM mailmessagelink; SELECT COUNT(*), MAX(modified) FROM shopinquirydata; SELECT COUNT(*) FROM mailmessageuser')
    unchanged = records()

    # Anna: everything of tenant 1 she may see, never foreign, child, finished or someone else's personal mail.
    anna = login('ov-anna')
    body = page(anna, '/contacts/contact/edit/id/3001')
    seen = overview(body)
    check(seen is not None and list(seen) == ['tasks', 'quotes', 'processes', 'drafts', 'inquiries', 'messages'], f'Anna: categories {seen and list(seen)}')
    check(seen['tasks'][0] == 4 and [item.split(' ')[0] for item in seen['tasks'][1]] == ['Rückruf', 'Angebot', 'Wartung'], f'Anna: tasks {seen["tasks"]}')
    check('überfällig' in seen['tasks'][1][0] and 'heute fällig' in seen['tasks'][1][1] and 'zuständig: Anna Test' in seen['tasks'][1][0], f'Anna: task due states {seen["tasks"][1]}')
    check(seen['quotes'][0] == 2 and seen['quotes'][1][0].startswith('Angebot 41002 Versand prüfen') and seen['quotes'][1][1].startswith('Angebot 41001 Nachfassen'), f'Anna: quotes {seen["quotes"]}')
    check(re.search(r'dw-badge--cancelled">Nachfassen<', body) and re.search(r'dw-badge--warning">Versand prüfen<', body), 'Anna: quote badges keep the monitoring colours')
    check(seen['processes'][0] == 2 and {item.split(' in Bearbeitung')[0].split(' erstellt')[0] for item in seen['processes'][1]} == {'Projekt Kühlhaus', 'Projekt Tiefkühlraum'}, f'Anna: processes {seen["processes"]}')
    check(seen['drafts'][0] == 3 and any('Bestellung' in item for item in seen['drafts'][1]) and not any('Fremde' in item for item in seen['drafts'][1]), f'Anna: drafts {seen["drafts"]}')
    check(seen['inquiries'][0] == 1, f'Anna: inquiries {seen["inquiries"]}')
    check(seen['messages'][0] == 4 and seen['messages'][1][0].startswith('Liefertermin Kühlregal') and not any('Privat' in item for item in seen['messages'][1]), f'Anna: messages {seen["messages"]}')
    check(f"/mail/index/message/id/{seed['messages']['Liefertermin Kühlregal']}?origin=contact%3A3001" in body, 'Anna: the message opens in the mailbox with the way back')
    for word in ['Fremdaufgabe', 'Kindaufgabe', 'Erledigte Aufgabe', 'Stornierte Aufgabe', 'Gelöschte Aufgabe', 'Kindangebot', 'Weitergeführt', 'Storniertes Angebot', 'Altes Projekt', 'Abgebrochenes Projekt', 'Privat Berta', 'Fremde Rechnung']:
        check(word not in re.search(r'<details class="dw-contact-overview".*?</details>', body, re.S).group(0), f'Anna: {word} shown')
    check(body.count('data-contact-overview-tab') == 3 and 'data-contact-overview-section="tasks"' in body, 'Anna: show-all links only for categories with more than three')
    actions = re.search(r'<div id="actions".*?</div>', body, re.S)
    actions = actions.group(0) if actions else ''
    check('Aufgabe erstellen' in actions and 'Vorgang erstellen' in actions and re.search(r'data-method="post" href="[^"]*/tasks/task/add/[^"]*contactid/3001', actions)
          and re.search(r'data-method="post" href="[^"]*/processes/process/add/[^"]*contactid/3001', actions), 'Anna: actions to create a task and a process: ' + actions[-1500:])
    # Other pages of the contacts module offer no documents for "the contact" of their own ID (a shop inquiry is no contact).
    status, _, source = anna.request('GET', f"/contacts/inquiry/edit/id/{seed['inquiry']}")
    check(status == 200 and 'id="actions"' in source and f"contactid/{seed['inquiry']}\"" not in source and 'Angebot erstellen' not in re.search(r'<div id="actions".*?</div>', source, re.S).group(0), f'Inquiry page offers documents for a contact of its ID: {status}')
    history = page(anna, '/contacts/contact/history/id/3001')
    panel = re.search(r'id="tab-history-tasks".*?(?=id="tab-history-|\Z)', history, re.S)
    pdf = re.compile(r'class="[^"]*\bpdf\b')
    check(panel and not pdf.search(panel.group(0)) and pdf.search(history), 'History: tasks offer no PDF, documents still do')
    check(re.search(r'href="#tab-history-tasks">\s*Aufgaben\s*<', history) and 'Fremdaufgabe' not in history and 'Kindaufgabe' not in history and history.count('Erledigte Aufgabe') == 1, 'History: tasks of the contact in tenant 1')
    print('PASS: Anna sees tasks, quotes, processes, drafts, inquiries and messages of tenant 1, bounded, with the way to all of them')

    # Otto: quotes and quote drafts only, sendings without mailbox messages, no tasks of others hidden by permission
    # (tasks keep the ACL default), no processes, sales orders or purchase orders.
    otto = login('ov-otto')
    status, location, _ = otto.request('GET', '/contacts/contact/edit/id/3001')
    check(status in (302, 403) or 'dw-contact-overview' not in _, f'Otto opened the edit page: {status}')
    seen = overview(page(otto, '/contacts/contact/view/id/3001'))
    check(set(seen) == {'tasks', 'quotes', 'drafts', 'inquiries', 'messages'} and seen['drafts'][0] == 1 and seen['messages'][0] == 2, f'Otto: {seen}')
    check(not any('Kühlregal' in item and 'Liefertermin' in item for item in seen['messages'][1]), 'Otto: mailbox messages without membership')
    source = page(otto, '/contacts/contact/view/id/3001')
    for word in ['Vorgang erstellen', 'Offene Vorgänge', 'Projekt Kühlhaus', 'Auftrag in Arbeit', 'Bestellung in Arbeit', 'Rückfrage Kühlzelle', 'Liefertermin', 'Privat Berta']:
        check(word not in source, f'Otto: {word} in the page source')
    # Nora may view quotes and processes but not contacts: neither the contact nor anything of it.
    nora = login('ov-nora')
    for path in ['/contacts/contact/view/id/3001', '/contacts/contact/edit/id/3001', '/contacts/contact/history/id/3001']:
        status, location, source = nora.request('GET', path)
        check(status in (302, 403, 404) or ('Kälte' not in source and 'Projekt Kühlhaus' not in source and 'Rückruf' not in source), f'Nora: {path} {status}')
    print('PASS: view rights only: quotes, quote drafts and sendings, nothing of processes, orders, purchases or mailboxes; without contact rights nothing')

    # Kim in the child tenant: the shared contact with the child's own task and quote only.
    kim = login('ov-kim')
    seen = overview(page(kim, '/contacts/contact/view/id/3001'))
    check(seen and seen['tasks'][0] == 1 and 'Kindaufgabe' in seen['tasks'][1][0] and seen['quotes'][0] == 1 and '61001' in seen['quotes'][1][0] and 'inquiries' not in seen, f'Kim: {seen}')
    # Fritz in tenant 2 reaches neither contact 3001 nor anything of it; his own contact with the same number shows his task.
    fritz = login('ov-fritz')
    status, location, body = fritz.request('GET', '/contacts/contact/view/id/3001')
    check(status != 200 or ('Kälte' not in body and 'Rückruf' not in body), f'Fritz opened a foreign contact: {status}')
    seen = overview(page(fritz, '/contacts/contact/edit/id/3901'))
    check(seen and seen['tasks'][0] == 1 and 'Fremdaufgabe' in seen['tasks'][1][0] and 'quotes' not in seen and seen.get('drafts', (0,))[0] == 1, f'Fritz: {seen}')
    # A contact without anything current shows no block at all.
    check(overview(page(anna, '/contacts/contact/edit/id/3002')) is None, 'Contact without anything current shows the overview')
    print('PASS: child tenant, foreign tenant and a contact without anything current')

    # The quote list offers the follow-up task as a posted link: the CSRF plugin rejects a GET add, the POST opens the
    # prefilled task form without creating anything yet.
    quote = int(sql("SELECT id FROM quote WHERE clientid = 1 AND quoteid = 41001"))
    target = f'/tasks/task/add/sourcequote/{quote}'
    listing = page(anna, '/sales/quote/index')
    check(f'<a data-method="post" href="{target}"' in listing and f'<a href="{target}"' not in listing, 'Quote list: follow-up task link is not posted')
    status, _, _ = anna.request('GET', target)
    check(status == 405, f'Quote list: GET task add answered {status}')
    token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', listing)
    status, location, form = anna.request('POST', target, {'_csrf': token.group(1) if token else ''})
    check(status == 200 and 'name="create_followup"' in form and '41001' in form, f'Quote list: posted task add {status} {location}')
    # Paul may view contacts and processes but no quotes: no quote in his overview, no list, no task form from a quote.
    paul = login('ov-paul')
    source = page(paul, '/contacts/contact/view/id/3001')
    seen = overview(source)
    check(seen and 'quotes' not in seen and 'processes' in seen and '41001' not in source and 'Kühlzelle' not in source, f'Paul: {seen}')
    status, _, listing = paul.request('GET', '/sales/quote/index')
    check(status != 200 or target not in listing, f'Paul: quote list {status}')
    token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', source)
    status, _, form = paul.request('POST', target, {'_csrf': token.group(1) if token else ''})
    check(status == 403 and 'create_followup' not in form, f'Paul: posted task add from a quote {status}')
    print('PASS: follow-up task from the quote list is posted with the CSRF token and opens the prefilled form; without quote rights 403')

    check(records() == unchanged, 'Opening the pages changed records')
    # Page times (median of five) with 3,000 historical documents, against the quiet contact.
    def timed(path):
        values = []
        for _ in range(5):
            start = time.perf_counter()
            page(anna, path)
            values.append(time.perf_counter() - start)
        return statistics.median(values)
    times = {'edit 3001': timed('/contacts/contact/edit/id/3001'), 'edit 3002': timed('/contacts/contact/edit/id/3002'), 'history 3001': timed('/contacts/contact/history/id/3001')}
    print('Times: ' + ', '.join(f'{name} {value * 1000:.0f} ms' for name, value in times.items()))
    log = php_log.read_text() if php_log.exists() else ''
    check('Fatal error' not in log and 'Uncaught' not in log and 'Contact overview' not in log, 'PHP errors: ' + log[-2000:])

    # Chromium: Anna's edit page in German and English at 1280 and 390 px.
    spec = importlib.util.spec_from_file_location('overview_browser', root / 'tests/site/accessibility-http.py')
    browser_module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(browser_module)
    driver = browser_module.WebDriver()
    shots = work / 'shots'
    shots.mkdir()

    def js(script, *args):
        return driver.execute(script, list(args))

    def shot(name):
        size = js('return [document.documentElement.scrollWidth, Math.max(document.documentElement.scrollHeight, document.body.scrollHeight)]')
        image = driver.command('POST', '/goog/cdp/execute', {'cmd': 'Page.captureScreenshot', 'params': {'format': 'png', 'captureBeyondViewport': True,
                                                                                                         'clip': {'x': 0, 'y': 0, 'width': size[0], 'height': min(size[1], 5000), 'scale': 1}}})
        (shots / f'{name}.png').write_bytes(base64.b64decode(image['data']))

    def sign_in(username, locale):
        driver.command('DELETE', '/cookie')
        driver.navigate(base + '/users/user/login')
        js("document.querySelector('[name=username]').value = arguments[0]; document.querySelector('[name=password]').value = arguments[1]; document.querySelector('#user button[type=submit]').click();", username, PASSWORD)
        driver.wait("return document.readyState === 'complete' && !document.querySelector('[name=password]')", 15)
        status = js("var token = document.querySelector('meta[name=dewawi-csrf-token]').content;"
                    "return fetch('/users/user/language', {method: 'POST', headers: {'X-DEWAWI-CSRF': token, 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded'}, body: 'language=' + arguments[0]}).then(function (r) { return r.status; });", locale)
        check(status == 200, f'Language change for {username} refused: {status}')

    words = {'de_DE': ['Aktuell', 'Offene Aufgaben', 'Alle anzeigen (4)'], 'en_US': ['Current', 'Open tasks', 'Show all (4)']}
    for locale in ['de_DE', 'en_US']:
        for width in [1280, 390]:
            label = f'{locale} {width}'
            sign_in('ov-anna', locale)
            driver.emulate_viewport(width)
            driver.navigate(base + '/contacts/contact/edit/id/3001')
            driver.wait('return !!window.jQuery && jQuery.active === 0', 15)
            state = js("var d = document.querySelector('[data-contact-overview]'); return d ? {open: d.open, text: d.innerText, line: d.querySelector('.dw-contact-overview__line') ? d.querySelector('.dw-contact-overview__line').innerText : '',"
                       " overflow: document.documentElement.scrollWidth - window.innerWidth, field: document.querySelector('#contact-overview-form [name=name1]') ? 1 : 0} : null")
            check(state and state['field'] == 1, f'{label}: overview or form missing: {state}')
            check(state['open'] == (width > 767), f'{label}: overview open state {state["open"]}')
            check(state['overflow'] <= 0, f'{label}: horizontal overflow {state["overflow"]}')
            if width > 767:
                check(all(word in state['text'] for word in words[locale]), f'{label}: texts {state["text"][:300]}')
            else:
                check(words[locale][1] in state['line'], f'{label}: summary line {state["line"]}')
            shot(f'overview-{locale}-{width}')
            if width < 768:
                js("document.querySelector('[data-contact-overview] > summary').click()")
                driver.wait("return document.querySelector('[data-contact-overview]').open", 5)
                shot(f'overview-{locale}-{width}-open')
            # The way to all tasks: the history tab with its tasks section, the focus inside it.
            js("document.querySelector('[data-contact-overview-section=\"tasks\"]').click()")
            driver.wait("var p = document.getElementById('tab-history-tasks'); return !!p && document.getElementById('tabhistory').classList.contains('is-active') && p.classList.contains('is-active') && document.activeElement === p", 10)
            check(js("return document.getElementById('tab-history-tasks').innerText.indexOf('Wartung planen') >= 0"), f'{label}: tasks in the history')
            shot(f'history-tasks-{locale}-{width}')
    sign_in('ov-otto', 'de_DE')
    driver.emulate_viewport(1280)
    driver.navigate(base + '/contacts/contact/view/id/3001')
    check(js("return !!document.querySelector('[data-contact-overview]') && !document.querySelector('[data-contact-overview-section-key=processes]')"), 'Otto: read view')
    shot('overview-view-otto')
    if os.environ.get('DEWAWI_OVERVIEW_SCREENSHOTS'):
        shutil.copytree(shots, os.environ['DEWAWI_OVERVIEW_SCREENSHOTS'], dirs_exist_ok=True)
    log = php_log.read_text() if php_log.exists() else ''
    check('Fatal error' not in log and 'Uncaught' not in log and 'Contact overview' not in log, 'PHP errors: ' + log[-2000:])
    print(f'PASS: {checks} checks of the contact overview through the real application (permissions, tenants, DE/EN, 1280/390 px)')
finally:
    if driver:
        driver.close()
    if server and server.poll() is None:
        os.killpg(server.pid, 15)
        server.wait(timeout=10)
    if database and database.poll() is None:
        database.terminate()
        database.wait(timeout=30)
    shutil.rmtree(work, ignore_errors=True)
