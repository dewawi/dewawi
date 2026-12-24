#!/usr/bin/env python3
"""What is current for a contact (Contacts_Service_ContactOverview) through the regular application: isolated Apache,
PHP and MariaDB with the real index.php, Bootstrap and plugin chain (ACL, CSRF, tenant), then Chromium (chromedriver) in
German and English at 1280 and 390 px. Checks open tasks, open mail matters, quotes, processes, drafts, shop inquiries and messages per
permission, mailbox membership and tenant (parent, child, foreign), open sales orders with their delivery notes and draft
invoices, recent delivery notes and invoices with reminders, the stored statuses of processes, the same output without the
rights for invoices, delivery notes or reminders whatever exists of them, foreign and duplicate numbers, deleted documents,
a contact without anything current, the newest documents of the contact the user reads, the way to all entries in the tabs, the history loaded when its tab opens with its
remembered section, bounded output and page times with 3,000 historical documents. Synthetic data
only; nothing leaves the loopback. Screenshots are kept with DEWAWI_OVERVIEW_SCREENSHOTS=<directory>."""
import base64
import difflib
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
// Sales orders with only some of the documents that follow them: no invoices, no delivery notes, no reminders.
$sales = fn(array $types) => ['default' => ['index' => ['view']], 'contacts' => ['contact' => ['view']], 'sales' => array_fill_keys($types, ['view'])];
$child = $viewer;
$child['sales']['salesorder'] = ['view'];
foreach ([2001 => ['anna', 1, $full], 2003 => ['otto', 1, $viewer], 2010 => ['nora', 1, $nocontacts], 2006 => ['berta', 1, $full], 2008 => ['kim', 3, $child], 2005 => ['fritz', 2, $full], 2012 => ['paul', 1, $nosales],
	2014 => ['olga', 1, $sales(['salesorder'])], 2015 => ['ines', 1, $sales(['salesorder', 'invoice'])], 2016 => ['dora', 1, $sales(['salesorder', 'deliveryorder', 'reminder'])]] as $id => [$name, $client, $rights]) {
	$row('user', ['id' => $id, 'username' => 'ov-' . $name, 'password' => HASH, 'name' => ucfirst($name) . ' Test', 'email' => $name . '@firma.test', 'admin' => 0, 'clientid' => $client, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0] + array_map('json_encode', $rights));
}
foreach ([3001 => [31001, 'Kälte & Söhne GmbH', 1], 3002 => [31002, 'Ruhig AG', 1], 3003 => [31003, 'Doppel GmbH', 1], 3901 => [31001, 'Fremde GmbH', 2]] as $id => [$number, $name, $client]) {
	$row('contact', ['id' => $id, 'contactid' => $number, 'catid' => 0, 'name1' => $name, 'clientid' => $client, 'deleted' => 0]);
	$row('address', ['parentid' => $id, 'module' => 'contacts', 'controller' => 'contact', 'type' => 'billing', 'city' => 'Kassel', 'clientid' => $client, 'deleted' => 0]);
}
// Tasks: overdue, today, later and without a day are open; completed, cancelled, deleted, foreign and child ones are not Anna's.
$task = static fn(string $title, ?string $due, array $values = []) => $row('task', $values + ['contactid' => 31001, 'title' => $title, 'duedate' => $due, 'responsible' => 2001, 'state' => 100, 'clientid' => 1, 'deleted' => 0]);
$task('Rückruf überfällig', $day(-3)); $task('Angebot nachfassen heute', $day(0)); $task('Wartung planen', $day(5)); $task('Ohne Termin', null);
$task('Erledigte Aufgabe', $day(-1), ['completed' => 1, 'state' => 105]); $task('Stornierte Aufgabe', $day(-1), ['cancelled' => 1, 'state' => 106]);
$task('Gelöschte Aufgabe', $day(-1), ['deleted' => 1]); $task('Fremdaufgabe', $day(-1), ['clientid' => 2]); $task('Kindaufgabe', $day(1), ['clientid' => 3]);
// Processes: two open, one completed, one cancelled.
foreach ([['Projekt Kühlhaus', 0, 101, 'partialDelivered', 'waitingForPayment'], ['Projekt Tiefkühlraum', 0, 100, null, null], ['Altes Projekt', 1, 105, null, null], ['Abgebrochenes Projekt', 0, 106, null, null]] as [$title, $completed, $state, $delivery, $payment])
	$row('process', ['title' => $title, 'contactid' => 31001, 'completed' => $completed, 'cancelled' => $state === 106 ? 1 : 0, 'state' => $state, 'responsibleid' => 2001, 'clientid' => 1, 'deleted' => 0,
		'deliverystatus' => $delivery, 'paymentstatus' => $payment]);
// Quotes: sent ten days ago (follow-up due), not sent, continued by an issued sales order, cancelled, a draft, a child one.
$quote = static fn(array $values) => $row('quote', $values + ['contactid' => 31001, 'billingname1' => 'Kälte & Söhne GmbH', 'quotedate' => $day(-12), 'state' => 105, 'clientid' => 1, 'deleted' => 0]);
$sent = $quote(['quoteid' => 41001, 'title' => 'Kühlzelle']);
$quote(['quoteid' => 41002, 'title' => 'Kühlregal', 'quotedate' => $day(-2)]);
$quote(['quoteid' => 41003, 'title' => 'Weitergeführt']);
$row('salesorder', ['salesorderid' => 51003, 'quoteid' => 41003, 'contactid' => 31001, 'title' => 'Auftrag aus Angebot', 'state' => 105, 'clientid' => 1, 'deleted' => 0]);
$quote(['quoteid' => 41004, 'title' => 'Storniertes Angebot', 'cancelled' => 1, 'state' => 106]);
$quote(['quoteid' => null, 'title' => 'Entwurf Kühlturm', 'quotedate' => null, 'state' => 100]);
$quote(['quoteid' => 61001, 'title' => 'Kindangebot', 'clientid' => 3]);
$row('salesorder', ['salesorderid' => null, 'contactid' => 31001, 'title' => 'Auftrag in Arbeit', 'state' => 100, 'clientid' => 1, 'deleted' => 0, 'modified' => $day(-1) . ' 10:00:00']);
$row('purchaseorder', ['purchaseorderid' => null, 'contactid' => 31001, 'title' => 'Bestellung in Arbeit', 'state' => 100, 'clientid' => 1, 'deleted' => 0]);
$row('invoice', ['invoiceid' => null, 'contactid' => 31001, 'title' => 'Fremde Rechnung', 'state' => 100, 'clientid' => 2, 'deleted' => 0]);
// Sales orders and what follows them. 51010 is delivered and its invoice drafted; 51011 has a delivery note in progress (the
// issued one of tenant 2 and the deleted invoice are not its own); 51003 above has nothing (its delivery note is deleted);
// 51015 waits too; 51012 is invoiced and so done. 51020 is the number of two orders of contact 31003, invoiced and
// delivered: neither may claim them. Cancelled, deleted, child and foreign orders do not count.
$document = static fn(string $type, array $values) => $row($type, $values + ['contactid' => 31001, 'state' => 105, 'clientid' => 1, 'deleted' => 0]);
$document('salesorder', ['salesorderid' => 51010, 'title' => 'Auftrag Kühlzelle', 'salesorderdate' => $day(-5), 'deliverydate' => $day(10)]);
$document('deliveryorder', ['deliveryorderid' => 81010, 'salesorderid' => 51010, 'title' => 'Lieferung Kühlzelle', 'deliveryorderdate' => $day(-2)]);
$document('invoice', ['invoiceid' => null, 'salesorderid' => 51010, 'title' => 'Rechnung Kühlzelle', 'state' => 100]);
$document('salesorder', ['salesorderid' => 51011, 'title' => 'Auftrag Regal', 'salesorderdate' => $day(-8)]);
$document('deliveryorder', ['deliveryorderid' => null, 'salesorderid' => 51011, 'title' => 'Lieferung Regal', 'state' => 100]);
$document('deliveryorder', ['deliveryorderid' => 81011, 'salesorderid' => 51011, 'title' => 'Fremdlieferung', 'deliveryorderdate' => $day(-1), 'clientid' => 2]);
$document('invoice', ['invoiceid' => 79011, 'salesorderid' => 51011, 'title' => 'Gelöschte Rechnung', 'invoicedate' => $day(-1), 'deleted' => 1]);
$db->update('salesorder', ['salesorderdate' => $day(-3)], 'salesorderid = 51003');
$document('salesorder', ['salesorderid' => 51015, 'title' => 'Auftrag Wartung', 'salesorderdate' => $day(-15)]);
$document('deliveryorder', ['deliveryorderid' => 81003, 'salesorderid' => 51003, 'title' => 'Gelöschte Lieferung', 'deliveryorderdate' => $day(-3), 'deleted' => 1]);
$document('salesorder', ['salesorderid' => 51012, 'title' => 'Auftrag fakturiert', 'salesorderdate' => $day(-20)]);
$document('invoice', ['invoiceid' => 79012, 'salesorderid' => 51012, 'title' => 'Rechnung fakturiert', 'invoicedate' => $day(-6), 'total' => 1190, 'currency' => 'EUR']);
$document('reminder', ['reminderid' => 91012, 'invoiceid' => 79012, 'title' => 'Mahnung fakturiert', 'reminderdate' => $day(-1)]);
$document('reminder', ['reminderid' => null, 'invoiceid' => 79012, 'title' => 'Mahnentwurf', 'state' => 100]);
$document('salesorder', ['salesorderid' => 51020, 'title' => 'Doppelauftrag A', 'salesorderdate' => $day(-1), 'contactid' => 31003]);
$document('salesorder', ['salesorderid' => 51020, 'title' => 'Doppelauftrag B', 'salesorderdate' => $day(-40), 'contactid' => 31003]);
$document('invoice', ['invoiceid' => 79020, 'salesorderid' => 51020, 'title' => 'Rechnung Doppelauftrag', 'invoicedate' => $day(-4), 'total' => 238, 'currency' => 'EUR', 'contactid' => 31003]);
$document('deliveryorder', ['deliveryorderid' => 81020, 'salesorderid' => 51020, 'title' => 'Lieferung Doppelauftrag', 'deliveryorderdate' => $day(-7), 'contactid' => 31003]);
$document('invoice', ['invoiceid' => 79030, 'title' => 'Alte Rechnung', 'invoicedate' => $day(-120), 'total' => 50, 'currency' => 'EUR']);
$document('salesorder', ['salesorderid' => 51013, 'title' => 'Stornierter Auftrag', 'salesorderdate' => $day(-2), 'cancelled' => 1, 'state' => 106]);
$document('salesorder', ['salesorderid' => 51014, 'title' => 'Gelöschter Auftrag', 'salesorderdate' => $day(-2), 'deleted' => 1]);
$document('salesorder', ['salesorderid' => 61010, 'title' => 'Kindauftrag', 'salesorderdate' => $day(-2), 'clientid' => 3]);
$document('salesorder', ['salesorderid' => 51010, 'title' => 'Fremdauftrag', 'salesorderdate' => $day(-3), 'clientid' => 2]);
// A task of contact 31003 about order 51010: the order's page lists it, the task's page shows the order.
$task('Lieferung abstimmen', $day(20), ['contactid' => 31003, 'salesorderid' => 51010]);
// Campaigns for their view page: a completed one opens there only, a running one.
$row('campaign', ['id' => 801, 'title' => 'Abgeschlossene Aktion', 'state' => 105, 'completed' => 1, 'clientid' => 1, 'deleted' => 0]);
$row('campaign', ['id' => 802, 'title' => 'Laufende Aktion', 'state' => 101, 'clientid' => 1, 'deleted' => 0]);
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
// Open mail matters as people stored them: the question about the cold room awaits our answer since yesterday's deadline,
// for the delivery date we wait for the customer until a follow-up day.
$follow = static fn(string $subject, array $values) => $db->insert('mailfollow', $values + ['clientid' => 1, 'mailboxid' => $info, 'mailmessageid' => $messages[$subject], 'userid' => 0, 'changedby' => 2001, 'changed' => $now]);
$follow('Rückfrage Kühlzelle', ['need' => 'reply', 'deadlineset' => 1, 'deadline' => $day(-1)]);
$follow('Liefertermin Kühlregal', ['need' => 'waiting', 'waitingon' => 'customer', 'followup' => $day(3)]);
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
LogFormat "%{{%H:%M:%S}}t %D %>s %r" timed
CustomLog "{work}/access.log" timed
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
            if isinstance(fields, bytes):
                body = fields
            elif fields is not None:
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

    # The overview as the page shows it: per category its total and the texts of its entries; documents count only the
    # entries shown, + when the files tab holds more.
    def overview(page):
        block = re.search(r'<details class="dw-contact-overview".*?</details>', page, re.S)
        if not block:
            return None
        found = {}
        for key, body in re.findall(r'data-contact-overview-section-key="([a-z]+)".*?>(.*?)</section>', block.group(0), re.S):
            total = re.search(r'dw-contact-overview__count">(\d+\+?)<', body).group(1)
            total = total if total.endswith('+') else int(total)
            items = [re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', item)).strip() for item in re.findall(r'<li class="dw-contact-overview__item"[^>]*>(.*?)</li>', body, re.S)]
            found[key] = (total, items)
        return found

    def page(session, path):
        status, location, body = session.request('GET', path)
        check(status == 200, f'{path}: {status} {location}')
        return body

    # Rows the pages must never change (opening an edit page only locks the contact); no AI request for open mail matters.
    def records():
        return sql('SELECT COUNT(*), MAX(modified) FROM task; SELECT COUNT(*), MAX(modified) FROM process; SELECT COUNT(*), MAX(modified) FROM quote; SELECT COUNT(*) FROM salesorder; '
                   'SELECT COUNT(*) FROM emailmessage; SELECT COUNT(*) FROM mailmessagelink; SELECT COUNT(*), MAX(modified) FROM shopinquirydata; SELECT COUNT(*) FROM mailmessageuser; '
                   'SELECT COUNT(*), MAX(changed) FROM mailfollow; SELECT COUNT(*) FROM mailai; SELECT COUNT(*) FROM mailaiusage')
    unchanged = records()

    # Anna: everything of tenant 1 she may see, never foreign, child, finished or someone else's personal mail.
    anna = login('ov-anna')
    body = page(anna, '/contacts/contact/edit/id/3001')
    seen = overview(body)
    check(seen is not None and list(seen) == ['tasks', 'mail', 'quotes', 'orders', 'billing', 'processes', 'drafts', 'inquiries', 'messages'], f'Anna: categories {seen and list(seen)}')
    check(seen['tasks'][0] == 4 and [item.split(' ')[0] for item in seen['tasks'][1]] == ['Rückruf', 'Angebot', 'Wartung'], f'Anna: tasks {seen["tasks"]}')
    check('überfällig' in seen['tasks'][1][0] and 'heute fällig' in seen['tasks'][1][1] and 'zuständig: Anna Test' in seen['tasks'][1][0], f'Anna: task due states {seen["tasks"][1]}')
    check(seen['quotes'][0] == 2 and seen['quotes'][1][0].startswith('Angebot 41002 Versand prüfen') and seen['quotes'][1][1].startswith('Angebot 41001 Nachfassen'), f'Anna: quotes {seen["quotes"]}')
    check(re.search(r'dw-badge--cancelled">Nachfassen<', body) and re.search(r'dw-badge--warning">Versand prüfen<', body), 'Anna: quote badges keep the monitoring colours')
    check(seen['processes'][0] == 2 and {item.split(' in Bearbeitung')[0].split(' erstellt')[0] for item in seen['processes'][1]} == {'Projekt Kühlhaus', 'Projekt Tiefkühlraum'}, f'Anna: processes {seen["processes"]}')
    check(seen['orders'][0] == 4 and [item.split(' ')[1] for item in seen['orders'][1]] == ['51003', '51010', '51011'], f'Anna: orders {seen["orders"]}')
    check('noch kein Lieferschein' in seen['orders'][1][0] and 'Lieferschein 81010' in seen['orders'][1][1] and 'Rechnung in Bearbeitung' in seen['orders'][1][1]
          and 'Liefertermin' in seen['orders'][1][1] and 'Lieferschein in Bearbeitung' in seen['orders'][1][2] and 'Rechnung' not in seen['orders'][1][2], f'Anna: order steps {seen["orders"][1]}')
    check(re.search(r'<h3 id="dw-contact-overview-orders"[^>]*>Offene Aufträge ', body) and 'data-contact-overview-section="salesorders"' in body, 'Anna: open orders with the way to all of them')
    check(seen['billing'][0] == 2 and seen['billing'][1][0].startswith('Lieferschein 81010') and seen['billing'][1][1].startswith('Rechnung 79012 gemahnt am ')
          and '1.190,00' in seen['billing'][1][1], f'Anna: deliveries and invoices {seen["billing"]}')
    check(re.search(r'href="[^"]*/sales/invoice/view/id/\d+"', body) and re.search(r'href="[^"]*/sales/salesorder/view/id/\d+"', body), 'Anna: issued documents open in their view')
    check(any('Teillieferung erfolgt' in item and 'warten auf Zahlung' in item for item in seen['processes'][1]), f'Anna: process statuses {seen["processes"]}')
    check(seen['drafts'][0] == 6 and not any('Fremde' in item for item in seen['drafts'][1]), f'Anna: drafts {seen["drafts"]}')
    check(seen['inquiries'][0] == 1, f'Anna: inquiries {seen["inquiries"]}')
    check(seen['messages'][0] == 4 and seen['messages'][1][0].startswith('Liefertermin Kühlregal') and not any('Privat' in item for item in seen['messages'][1]), f'Anna: messages {seen["messages"]}')
    check(f"/mail/index/message/id/{seed['messages']['Liefertermin Kühlregal']}?origin=contact%3A3001" in body, 'Anna: the message opens in the mailbox with the way back')
    # Open mail matters (Mail_Service_Links::matters()): ranked as in the inbox, the due one first, stored states only.
    check(seen['mail'][0] == 2 and seen['mail'][1][0].startswith('Rückfrage Kühlzelle Fällig Frist: ') and seen['mail'][1][1].startswith('Liefertermin Kühlregal Wir warten Wiedervorlage: ')
          and 'Wir warten auf den Kunden' in seen['mail'][1][1] and all('Info' in item and 'Max Mustermann' in item for item in seen['mail'][1]), f'Anna: open mail matters {seen["mail"]}')
    check(re.search(r'<h3 id="dw-contact-overview-mail"[^>]*>Offene E-Mails ', body) and body.count(f"/mail/index/message/id/{seed['messages']['Rückfrage Kühlzelle']}?origin=contact%3A3001") == 2, 'Anna: open mail matters link to the message')
    for word in ['Fremdaufgabe', 'Kindaufgabe', 'Erledigte Aufgabe', 'Stornierte Aufgabe', 'Gelöschte Aufgabe', 'Kindangebot', 'Weitergeführt', 'Storniertes Angebot', 'Altes Projekt', 'Abgebrochenes Projekt', 'Privat Berta', 'Fremde Rechnung',
                 'Auftrag fakturiert', 'Stornierter Auftrag', 'Gelöschter Auftrag', 'Kindauftrag', 'Fremdauftrag', 'Fremdlieferung', 'Gelöschte Lieferung', 'Gelöschte Rechnung', 'Alte Rechnung', 'Doppel', '81011']:
        check(word not in re.search(r'<details class="dw-contact-overview".*?</details>', body, re.S).group(0), f'Anna: {word} shown')
    check(body.count('data-contact-overview-tab') == 5 and 'data-contact-overview-section="tasks"' in body, 'Anna: show-all links only for categories with more than three')
    actions = re.search(r'<div id="actions".*?</div>', body, re.S)
    actions = actions.group(0) if actions else ''
    check('Aufgabe erstellen' in actions and 'Vorgang erstellen' in actions and re.search(r'data-method="post" href="[^"]*/tasks/task/add/[^"]*contactid/3001', actions)
          and re.search(r'data-method="post" href="[^"]*/processes/process/add/[^"]*contactid/3001', actions), 'Anna: actions to create a task and a process: ' + actions[-1500:])
    documents = ['sales/quote', 'sales/salesorder', 'sales/invoice', 'sales/deliveryorder', 'sales/creditnote', 'sales/reminder', 'purchases/quoterequest', 'purchases/purchaseorder']
    check(all(re.search(rf'data-method="post" href="[^"]*/{path}/add/[^"]*contactid/3001"', actions) for path in documents), 'Anna: actions to create every document: ' + actions[-1500:])
    # Other pages of the contacts module offer no documents for "the contact" of their own ID (a shop inquiry is no contact).
    status, _, source = anna.request('GET', f"/contacts/inquiry/edit/id/{seed['inquiry']}")
    inquiry_actions = re.search(r'<div id="actions".*?</div>', source, re.S)
    check(status == 200 and f"contactid/{seed['inquiry']}\"" not in source and (not inquiry_actions or 'Angebot erstellen' not in inquiry_actions.group(0)), f'Inquiry page offers documents for a contact of its ID: {status}')
    # The history is loaded when its tab opens (the section chosen last is restored in the browser, see below).
    check('data-tab-load="reloadHistory"' in body and 'Verlauf wird geladen' in body and 'id="tab-history-' not in body and 'Historische Rechnung' not in body, 'Anna: the edit page renders the history')
    history = page(anna, '/contacts/contact/history/id/3001')
    active = re.findall(r'class="dw-tabs__item is-active">\s*<a class="dw-tabs__link" href="#tab-history-([a-z]+)"', history)
    check(active == ['quotes'], f'History: first section {active}')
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
    check(set(seen) == {'tasks', 'quotes', 'drafts', 'inquiries', 'messages'} and list(overview(page(otto, '/contacts/contact/view/id/3003'))) == ['tasks'] and seen['drafts'][0] == 1 and seen['messages'][0] == 2, f'Otto: {seen}')
    check(not any('Kühlregal' in item and 'Liefertermin' in item for item in seen['messages'][1]), 'Otto: mailbox messages without membership')
    source = page(otto, '/contacts/contact/view/id/3001')
    # Otto creates nothing but tasks (ACL default): the side column offers no document he could not create.
    actions = re.search(r'<div id="actions".*?</div>', source, re.S)
    actions = actions.group(0) if actions else ''
    check('Aufgabe erstellen' in actions and not re.search(r'/(sales|purchases)/[a-z]+/add/', actions) and 'Angebot erstellen' not in actions, 'Otto: actions to create documents: ' + actions[-1500:])
    for word in ['Vorgang erstellen', 'Offene Vorgänge', 'Projekt Kühlhaus', 'Auftrag in Arbeit', 'Bestellung in Arbeit', 'Rückfrage Kühlzelle', 'Liefertermin', 'Privat Berta', 'Auftrag Kühlzelle', 'Lieferung Kühlzelle', 'Rechnung fakturiert', '79012', '81010', '51010']:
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
    check(seen['orders'][0] == 1 and 'Kindauftrag' in seen['orders'][1][0] and 'billing' not in seen, f'Kim: orders {seen.get("orders")}')
    # Fritz in tenant 2 reaches neither contact 3001 nor anything of it; his own contact with the same number shows his task.
    fritz = login('ov-fritz')
    status, location, body = fritz.request('GET', '/contacts/contact/view/id/3001')
    check(status != 200 or ('Kälte' not in body and 'Rückruf' not in body), f'Fritz opened a foreign contact: {status}')
    seen = overview(page(fritz, '/contacts/contact/edit/id/3901'))
    check(seen and seen['tasks'][0] == 1 and 'Fremdaufgabe' in seen['tasks'][1][0] and 'quotes' not in seen and seen.get('drafts', (0,))[0] == 1, f'Fritz: {seen}')
    check(seen['orders'][0] == 1 and 'Fremdauftrag' in seen['orders'][1][0] and 'noch kein Lieferschein' in seen['orders'][1][0] and 'mehrfach' not in seen['orders'][1][0]
          and seen['billing'][0] == 1 and 'Lieferschein 81011' in seen['billing'][1][0], f'Fritz: orders and deliveries {seen}')
    # A contact without anything current shows no block at all.
    check(overview(page(anna, '/contacts/contact/edit/id/3002')) is None, 'Contact without anything current shows the overview')
    print('PASS: child tenant, foreign tenant and a contact without anything current')

    # A number two orders carry links neither of them to what names it; the invoice and delivery note are the contact's own.
    seen = overview(page(anna, '/contacts/contact/view/id/3003'))
    check(seen and seen['orders'][0] == 2 and all('Nummer mehrfach vergeben' in item and 'Lieferschein' not in item and 'Rechnung' not in item for item in seen['orders'][1]), f'Duplicate order numbers: {seen}')
    check(seen['billing'][0] == 2 and [item.split(' ')[0] for item in seen['billing'][1]] == ['Rechnung', 'Lieferschein'], f'Duplicate order numbers: billing {seen.get("billing")}')

    # Without the view of invoices, delivery notes or reminders nothing tells of them: the overview is the same whether
    # they exist or not (they are hidden as deleted for the second look and restored afterwards).
    def block(session, contact):
        found = re.search(r'<details class="dw-contact-overview".*?</details>', page(session, f'/contacts/contact/view/id/{contact}'), re.S)
        return found.group(0) if found else ''

    def blind(username, tables):
        session = login(username)
        before = {contact: block(session, contact) for contact in (3001, 3003)}
        hide = '; '.join(f'UPDATE {table} SET deleted = deleted + 2 WHERE clientid = 1 AND contactid IN (31001, 31003)' for table in tables)
        sql(hide)
        try:
            after = {contact: block(session, contact) for contact in (3001, 3003)}
        finally:
            sql(hide.replace('+ 2', '- 2'))
        lines = lambda blocks: [line for contact, text in blocks.items() for line in [f'## {contact}'] + text.splitlines()]
        check(before == after, f'{username}: the overview tells of {tables}:\n' + '\n'.join(difflib.unified_diff(lines(before), lines(after), lineterm='', n=1)))
        return session, {contact: overview(text) for contact, text in before.items()}

    _, seen = blind('ov-olga', ['invoice', 'deliveryorder', 'reminder'])
    check(seen[3001]['orders'][0] == 5 and 'billing' not in seen[3001] and 'Aufträge der letzten 90 Tage' in block(login('ov-olga'), 3001), f'Olga: {seen[3001]}')
    check(not any(word in ' '.join(seen[3001]['orders'][1] + seen[3003]['orders'][1]) for word in ['Lieferschein', 'Rechnung', 'gemahnt']), f'Olga: follow-ups {seen}')
    _, seen = blind('ov-ines', ['deliveryorder', 'reminder'])
    check(seen[3001]['orders'][0] == 4 and 'Rechnung in Bearbeitung' in seen[3001]['orders'][1][1] and not any('Lieferschein' in item for item in seen[3001]['orders'][1]), f'Ines: orders {seen[3001]}')
    check(seen[3001]['billing'][0] == 1 and seen[3001]['billing'][1][0].startswith('Rechnung 79012') and 'gemahnt' not in seen[3001]['billing'][1][0], f'Ines: billing {seen[3001]}')
    _, seen = blind('ov-dora', ['invoice'])
    check(seen[3001]['orders'][0] == 5 and 'Lieferschein 81010' in seen[3001]['orders'][1][1] and not any('Rechnung' in item for item in seen[3001]['orders'][1]), f'Dora: orders {seen[3001]}')
    check(seen[3001]['billing'][0] == 1 and seen[3001]['billing'][1][0].startswith('Lieferschein 81010') and seen[3003]['billing'][0] == 1, f'Dora: billing {seen}')
    print('PASS: orders, deliveries and invoices per view right without telling of the documents the user may not see; duplicate numbers')

    # Documents and tasks show what belongs with them (Application_Service_DocumentContext, partials/document-context.phtml):
    # the contact and the documents of the case, each with its own view right and tenant; the page itself is not linked.
    def related(session, path):
        found = re.search(r'<(details|div) class="dw-document-context[^"]*" data-document-context.*?</\1>', page(session, path), re.S)
        return re.sub(r'\s+', ' ', found.group(0)) if found else ''

    def number(table, value, client=1, contact=None):
        return int(sql(f"SELECT id FROM {table} WHERE clientid = {client} AND {table}id = {value} AND deleted = 0" + (f" AND contactid = {contact}" if contact else '') + ' ORDER BY id LIMIT 1'))
    order = number('salesorder', 51010)
    block = related(anna, f'/sales/salesorder/view/id/{order}')
    check('href="/contacts/contact/edit/id/3001"' in block and 'Kälte' in block, 'Order page: contact link ' + block[:400])
    check('aria-current="page"' in block and f'/sales/salesorder/view/id/{order}"' not in block and f'/sales/salesorder/edit/id/{order}"' not in block, 'Order page links itself')
    check('Lieferschein 81010' in block and '(Entwurf)' in block and 'Lieferung abstimmen' in block, 'Order page: delivery note, invoice draft and task ' + block)
    for word in ['Fremdlieferung', 'Fremdauftrag', '81011', 'Gelöschte', 'Kindauftrag']:
        check(word not in block, f'Order page shows {word}')
    draft = int(sql("SELECT id FROM invoice WHERE clientid = 1 AND salesorderid = 51010 AND invoiceid IS NULL"))
    block = related(anna, f'/sales/invoice/edit/id/{draft}')
    check(f'/sales/salesorder/view/id/{order}"' in block and 'Lieferschein 81010' in block and 'aria-current="page"' in block, 'Invoice draft page: its order ' + block[:600])
    block = related(anna, f"/sales/salesorder/view/id/{number('salesorder', 51020)}")
    check('mehrfach vergeben' in block and '79020' not in block and '81020' not in block and 'href="/contacts/contact/edit/id/3003"' in block, 'Duplicate order page ' + block)
    work_task = int(sql("SELECT id FROM task WHERE title = 'Lieferung abstimmen'"))
    block = related(anna, f'/tasks/task/edit/id/{work_task}')
    check(f'/sales/salesorder/view/id/{order}"' in block and 'Lieferschein 81010' in block and 'href="/contacts/contact/edit/id/3003"' in block and 'Lieferung abstimmen' not in block, 'Task page ' + block)
    # Olga sees the order and its contact, nothing of delivery notes, invoices or reminders, whether they exist or not.
    olga = login('ov-olga')
    before = related(olga, f'/sales/salesorder/view/id/{order}')
    hide = '; '.join(f'UPDATE {table} SET deleted = deleted + 2 WHERE clientid = 1 AND contactid IN (31001, 31003)' for table in ['invoice', 'deliveryorder', 'reminder'])
    sql(hide)
    try:
        after = related(olga, f'/sales/salesorder/view/id/{order}')
    finally:
        sql(hide.replace('+ 2', '- 2'))
    check(before == after and 'href="/contacts/contact/view/id/3001"' in before and 'Lieferschein' not in before and 'Rechnung' not in before, 'Olga: order page ' + before)
    # Fritz's order with the same number is his own case; Kim reaches the shared contact from her child tenant's order.
    block = related(fritz, f"/sales/salesorder/view/id/{number('salesorder', 51010, 2)}")
    check('href="/contacts/contact/edit/id/3901"' in block and '81010' not in block and 'Kühlzelle' not in block, 'Fritz: order page ' + block)
    block = related(kim, f"/sales/salesorder/view/id/{number('salesorder', 61010, 3)}")
    check('href="/contacts/contact/view/id/3001"' in block, 'Kim: order page ' + block)
    # Without the right for sales orders the page is closed; another tenant's order is not found.
    status, _, source = login('ov-paul').request('GET', f'/sales/salesorder/view/id/{order}')
    check(status != 200 or 'dw-document-context' not in source, f'Paul: order page {status}')
    status, _, source = fritz.request('GET', f'/sales/salesorder/view/id/{order}')
    check(status != 200 or ('Kühlzelle' not in source and '3001' not in source), f'Fritz: foreign order page {status}')
    print('PASS: documents and tasks show their contact and the documents of their case per right and tenant, the page itself unlinked')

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

    # Berta reads her personal mailbox only, not the shared one; a matter done in the shared mailbox is open no more.
    seen = overview(page(login('ov-berta'), '/contacts/contact/edit/id/3001'))
    check(seen['mail'][0] == 1 and seen['mail'][1][0].startswith('Privat Berta Zu prüfen') and 'Berta privat' in seen['mail'][1][0], f'Berta: open mail matters {seen.get("mail")}')
    sql(f"UPDATE mailmessage SET workstate = 'done' WHERE id = {seed['messages']['Liefertermin Kühlregal']}")
    try:
        seen = overview(page(anna, '/contacts/contact/edit/id/3001'))
    finally:
        sql(f"UPDATE mailmessage SET workstate = NULL WHERE id = {seed['messages']['Liefertermin Kühlregal']}")
    check(seen['mail'][0] == 1 and seen['mail'][1][0].startswith('Rückfrage Kühlzelle') and seen['messages'][0] == 4, f'Done matter still open: {seen["mail"]}')
    # A message about one of the contact's documents counts for the contact, but only while its number names this contact
    # alone: with a second contact of number 31001 the documents no longer belong to either, the direct ones stay.
    quote = php(r'''
$now = gmdate('Y-m-d H:i:s');
$info = (int)$db->fetchOne("SELECT id FROM mailbox WHERE clientid = 1 AND name = 'Info'");
$quote = (int)$db->fetchOne('SELECT id FROM quote WHERE clientid = 1 AND quoteid = 41001');
$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $info, 'sourcekey' => hash('sha256', 'overview-quote'), 'source' => 'import', 'folder' => 'INBOX', 'subject' => 'Frage zu Angebot 41001',
	'fromname' => 'Max Mustermann', 'fromaddress' => 'max@kaelte.test', 'recipients' => json_encode([['name' => '', 'address' => 'info@firma.test']]), 'bodytext' => 'Frage', 'searchtext' => 'Frage',
	'receivedutc' => $now, 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/overview/quote', 'rawsize' => 1, 'rawsha256' => str_repeat('a', 64), 'created' => $now]);
$message = (int)$db->lastInsertId();
$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $message, 'targettype' => 'quote', 'targetclientid' => 1, 'targetid' => $quote, 'created' => $now, 'createdby' => 2001]);
$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $info, 'mailmessageid' => $message, 'userid' => 0, 'need' => 'reply', 'changedby' => 2001, 'changed' => $now]);
echo json_encode($message);
''')
    try:
        seen = overview(page(anna, '/contacts/contact/edit/id/3001'))
        check(seen['mail'][0] == 3 and any(item.startswith('Frage zu Angebot 41001 Antwort nötig') for item in seen['mail'][1]), f'Message of a document of the contact: {seen["mail"]}')
        sql("INSERT INTO contact (id, contactid, catid, name1, clientid, deleted) VALUES (3004, 31001, 0, 'Gleiche Nummer GmbH', 1, 0)")
        try:
            body = page(anna, '/contacts/contact/edit/id/3001')
        finally:
            sql('DELETE FROM contact WHERE id = 3004')
        block = re.search(r'<details class="dw-contact-overview".*?</details>', body, re.S).group(0)
        check(overview(body)['mail'][0] == 2 and 'Frage zu Angebot' not in block, f'Shared number: message of a document counted {overview(body)["mail"]}')
    finally:
        sql(f'DELETE FROM mailfollow WHERE mailmessageid = {quote}; DELETE FROM mailmessagelink WHERE mailmessageid = {quote}; DELETE FROM mailmessage WHERE id = {quote}')
    print('PASS: open mail matters per mailbox membership as the inbox ranks them, done ones not, documents only by a unique number')

    # Documents of the contact (Application_Service_RecordDocuments::latest()): the newest the user reads, a withdrawn one
    # neither shown nor counted, + and the way to the files tab only when it holds more.
    def upload(session, contact, name, content):
        token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', page(session, f'/contacts/contact/edit/id/{contact}')).group(1)
        boundary = 'overview' + os.urandom(8).hex()
        payload = ''.join(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n' for key, value in [('op', 'upload'), ('_csrf', token)]).encode()
        payload += f'--{boundary}\r\nContent-Disposition: form-data; name="files[]"; filename="{name}"\r\nContent-Type: text/plain\r\n\r\n'.encode() + content.encode() + f'\r\n--{boundary}--\r\n'.encode()
        status, _, answer = session.request('POST', f'/documents/use?record=contacts%2Fcontact&recordid={contact}', payload, {'Content-Type': f'multipart/form-data; boundary={boundary}', 'X-Requested-With': 'XMLHttpRequest'})
        check(status == 200 and name.rsplit('.', 1)[0] in answer, f'Upload {name}: {status} {answer[-500:]}')
        return max(int(use) for use in re.findall(r'data-record-documents-use="(\d+)"', answer))

    def documents(session, path):
        return overview(page(session, path)).get('documents')

    def all_documents(body):
        return '<a href="#tabfiles" data-contact-overview-tab>' in body

    uses = {name: upload(anna, 3001, name + '.txt', 'Inhalt ' + name) for name in ['Aufmaß Halle', 'Wartungsplan', 'Kältebedarf']}
    body = page(anna, '/contacts/contact/edit/id/3001')
    seen = overview(body)['documents']
    check(seen[0] == 3 and [re.sub(r' TXT · \d\d\.\d\d\.\d{4}$', '', item) for item in seen[1]] == ['Kältebedarf', 'Wartungsplan', 'Aufmaß Halle'] and not all_documents(body), f'Documents: three, no more: {seen}')
    check(f'/documents/usefile?record=contacts%2Fcontact&amp;recordid=3001&amp;use={uses["Kältebedarf"]}&amp;inline=1" target="_blank" rel="noopener"' in body, 'Documents: the file opens in a new window')
    status, _, content = anna.request('GET', f'/documents/usefile?record=contacts%2Fcontact&recordid=3001&use={uses["Kältebedarf"]}&inline=1')
    check(status == 200 and content == 'Inhalt Kältebedarf', f'Documents: the linked file {status}')
    uses.update({name: upload(anna, 3001, name + '.txt', 'Inhalt ' + name) for name in ['Lageplan', 'Altes Angebot']})
    check([item.split(' TXT')[0] for item in documents(anna, '/contacts/contact/edit/id/3001')[1]] == ['Altes Angebot', 'Lageplan', 'Kältebedarf'], 'Documents: the newest first')
    token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', body).group(1)
    status, _, _ = anna.request('POST', '/documents/use?record=contacts%2Fcontact&recordid=3001', {'op': 'remove', 'use': uses['Altes Angebot'], '_csrf': token}, {'X-Requested-With': 'XMLHttpRequest'})
    check(status == 200, f'Withdrawing a document: {status}')
    body = page(anna, '/contacts/contact/edit/id/3001')
    seen = overview(body)['documents']
    check(seen[0] == '3+' and [item.split(' TXT')[0] for item in seen[1]] == ['Lageplan', 'Kältebedarf', 'Wartungsplan'] and 'Altes Angebot' not in body.split('id="tabfiles"')[0], f'Documents: withdrawn one shown {seen}')
    check(re.search(r'<a href="#tabfiles" data-contact-overview-tab>Alle Unterlagen im Reiter Dateien</a>', body) and 'Neueste Unterlagen: 3+' in body, 'Documents: the way to the files tab')
    # Otto reads the contact and so its own files; Fritz's contact of the same number has none; the quiet contact none.
    check(documents(otto, '/contacts/contact/view/id/3001')[0] == '3+' and all_documents(page(otto, '/contacts/contact/view/id/3001')), 'Otto: documents of the contact he reads')
    check('documents' not in overview(page(fritz, '/contacts/contact/edit/id/3901')) and overview(page(anna, '/contacts/contact/edit/id/3002')) is None, 'Documents of another contact shown')
    print('PASS: the newest documents of the contact, a withdrawn one neither shown nor counted, the way to the files tab when it holds more')

    check(records() == unchanged, 'Opening the pages changed records')
    # Page times (median of five) with 3,000 historical documents, against the quiet contact.
    def timed(path):
        values = []
        for _ in range(5):
            start = time.perf_counter()
            page(anna, path)
            values.append(time.perf_counter() - start)
        return statistics.median(values)
    times = {'edit 3001': timed('/contacts/contact/edit/id/3001'), 'edit 3002': timed('/contacts/contact/edit/id/3002'), 'history 3001': timed('/contacts/contact/history/id/3001'),
             'order 51010 view': timed(f'/sales/salesorder/view/id/{order}'), 'task edit': timed(f'/tasks/task/edit/id/{work_task}')}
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
        driver.clear_cookies()
        driver.navigate(base + '/users/user/login')
        js("document.querySelector('[name=username]').value = arguments[0]; document.querySelector('[name=password]').value = arguments[1]; document.querySelector('#user button[type=submit]').click();", username, PASSWORD)
        driver.wait("return document.readyState === 'complete' && !document.querySelector('[name=password]')", 15)
        status = js("var token = document.querySelector('meta[name=dewawi-csrf-token]').content;"
                    "return fetch('/users/user/language', {method: 'POST', headers: {'X-DEWAWI-CSRF': token, 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded'}, body: 'language=' + arguments[0]}).then(function (r) { return r.status; });", locale)
        check(status == 200, f'Language change for {username} refused: {status}')

    words = {'de_DE': ['Aktuell', 'Offene Aufgaben', 'Alle anzeigen (4)', 'Offene Aufträge', 'Lieferungen und Rechnungen (90 Tage)', 'Rechnung in Bearbeitung', 'gemahnt am'],
             'en_US': ['Current', 'Open tasks', 'Show all (4)', 'Open sales orders', 'Deliveries and invoices (90 days)', 'Invoice in progress', 'reminded']}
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
    # The way to all orders, then the page again: the history tab opens with the orders section the user went to.
    sign_in('ov-anna', 'de_DE')
    driver.emulate_viewport(1280)
    driver.navigate(base + '/contacts/contact/edit/id/3001')
    driver.wait('return !!window.jQuery && jQuery.active === 0', 15)
    js("document.querySelector('[data-contact-overview-section=\"salesorders\"]').click()")
    driver.wait("var p = document.getElementById('tab-history-salesorders'); return !!p && p.classList.contains('is-active') && document.activeElement === p", 10)
    driver.navigate(base + '/contacts/contact/edit/id/3001')
    driver.wait("var p = document.getElementById('tab-history-salesorders'); return !!p && p.classList.contains('is-active') && document.getElementById('tabhistory').classList.contains('is-active')", 15)
    shot('history-salesorders-reload')
    # The way to all documents: the files tab, the focus in it.
    js("document.cookie = 'tab=; path=/contacts/contact/edit; expires=Thu, 01 Jan 1970 00:00:00 GMT'")
    driver.navigate(base + '/contacts/contact/edit/id/3001')
    driver.wait('return !!window.jQuery && jQuery.active === 0', 15)
    js("document.querySelector('[data-contact-overview-section-key=documents] a[href=\"#tabfiles\"]').click()")
    driver.wait("var p = document.getElementById('tabfiles'); return !!p && p.classList.contains('is-active') && document.activeElement === p", 10)
    driver.wait("return document.getElementById('tabfiles').innerText.indexOf('Aufmaß Halle') >= 0", 15)
    # A history that cannot be loaded says so in its tab instead of loading forever (the overview tab opens first).
    js("document.cookie = 'tab=; path=/contacts/contact/edit; expires=Thu, 01 Jan 1970 00:00:00 GMT'")
    driver.navigate(base + '/contacts/contact/edit/id/3002')
    driver.wait('return !!window.jQuery && jQuery.active === 0', 15)
    js("var ajax = jQuery.ajax; jQuery.ajax = function (options) { if (String(options && options.url).indexOf('/contacts/contact/history/') >= 0) { options.error(); return; } return ajax.apply(this, arguments); };"
       "document.querySelector('.dw-tabs__link[href=\"#tabhistory\"]').click();")
    check(js("return document.getElementById('tabhistory').innerText") == 'Die Historie konnte nicht aktualisiert werden.', 'History failure: ' + str(js("return document.getElementById('tabhistory').innerText")))
    # The order page with what belongs to it, in both languages on desktop and phone.
    for locale, title in [('de_DE', 'Zusammenhang'), ('en_US', 'Related')]:
        sign_in('ov-anna', locale)
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.navigate(base + f'/sales/salesorder/view/id/{order}')
            driver.wait('return !!window.jQuery && jQuery.active === 0', 15)
            state = js("var d = document.querySelector('[data-document-context]'); return d ? {text: d.innerText, overflow: document.documentElement.scrollWidth - window.innerWidth} : null")
            check(state and title in state['text'] and '81010' in state['text'] and state['overflow'] <= 0, f'Order page {locale} {width}: {state}')
            shot(f'order-context-{locale}-{width}')
    sign_in('ov-otto', 'de_DE')
    driver.emulate_viewport(1280)
    driver.navigate(base + '/contacts/contact/view/id/3001')
    check(js("return !!document.querySelector('[data-contact-overview]') && !document.querySelector('[data-contact-overview-section-key=processes]')"), 'Otto: read view')
    shot('overview-view-otto')
    # The view pages show the files tab: the documents block and, for a contact, its issued documents a page at a time under
    # the user's rights (Otto views quotes only), never the legacy file manager (it changes files).
    for who, path, issued in [('ov-otto', '/contacts/contact/view/id/3001', True), ('ov-anna', '/campaigns/campaign/view/id/801', False), ('ov-anna', '/campaigns/campaign/view/id/802', False)]:
        for width in [1280, 390]:
            label = f'{path} {width}'
            sign_in(who, 'de_DE')
            driver.emulate_viewport(width)
            driver.navigate(base + path)
            driver.wait("return document.readyState === 'complete'", 10)
            check(js("return location.pathname") == path, f'{label}: left the view for ' + js("return location.pathname"))
            check(js("return !!document.querySelector('.dw-tabs__link[href=\"#tabfiles\"]')"), f'{label}: no files tab')
            js("document.querySelector('.dw-tabs__link[href=\"#tabfiles\"]').click()")
            driver.wait("var s = document.querySelector('#tabfiles .dw-record-documents'); return !!s && s.getAttribute('aria-busy') !== 'true'", 15)
            if issued:
                driver.wait("var b = document.querySelector('#tabfiles [data-contact-document-files]'); return !!b && b.getAttribute('data-loaded') === '1'", 15)
                check(js("return document.querySelectorAll('#tabfiles .dw-contact-document-files tbody tr').length") == 25, f'{label}: not 25 issued documents')
                check(js("return document.querySelector('#tabfiles .dw-contact-document-files').innerText.indexOf('Rechnung') < 0"), f'{label}: invoices without the right')
            check(js("return !document.querySelector('iframe[src*=\"dialog.php\"]')"), f'{label}: legacy file manager in the view')
            check(js("return document.documentElement.scrollWidth <= window.innerWidth + 1"), f'{label}: overflow')
            shot('view-files-' + path.strip('/').replace('/', '-') + f'-{width}')
    if os.environ.get('DEWAWI_OVERVIEW_SCREENSHOTS'):
        shutil.copytree(shots, os.environ['DEWAWI_OVERVIEW_SCREENSHOTS'], dirs_exist_ok=True)
    log = php_log.read_text() if php_log.exists() else ''
    check('Fatal error' not in log and 'Uncaught' not in log and 'Contact overview' not in log, 'PHP errors: ' + log[-2000:])
    print(f'PASS: {checks} checks of the contact overview through the real application (permissions, tenants, DE/EN, 1280/390 px)')
except BaseException:
    # What the server and the browser were doing when it failed (the working directory is removed below).
    if driver:
        try:
            print('Browser: ' + json.dumps(driver.execute('return [location.href, document.readyState, document.title]')))
        except Exception as error:
            print(f'Browser: no answer ({error})')
    for name in ['access.log', 'error.log', 'php.log']:
        if (work / name).exists():
            print(f'--- {name} (last lines)\n' + '\n'.join((work / name).read_text(errors='replace').splitlines()[-40:]))
    raise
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
