#!/usr/bin/env python3
"""What belongs to a process (Processes_Service_ProcessContext with DEEC_Document_Chain) through the regular application:
isolated Apache, PHP and MariaDB with the real index.php, Bootstrap and plugin chain (ACL, CSRF, tenant), then Chromium
(chromedriver) in German and English at 1280 and 390 px. Checks the document chain of a case by its numbers (partial
deliveries, cancelled document, draft, credit note, reminder, purchase order, quote request), deleted documents, the
foreign and the child tenant with the same numbers, ambiguous and missing numbers, open tasks referring to the case,
messages of the process with mailbox membership and a personal mailbox, roles without the view permission of a document
type, a process without anything related, unchanged records and page times. Synthetic data only; nothing leaves the
loopback. Screenshots are kept with DEWAWI_PROCESS_CONTEXT_SCREENSHOTS=<directory>."""
import base64
import datetime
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
PASSWORD = 'isolated-process-context-test-only'
DATABASE = 'dewawi_process_context_test'
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-process-context-'))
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

    # Tenant 1 with child tenant 3 (shares contacts, keeps its own documents and processes) and the foreign tenant 2,
    # both with the same document numbers as tenant 1. Anna (2001) has all rights and is a member of the shared mailbox
    # "Info"; Berta (2006) has a personal mailbox with a message assigned to the process; Otto (2003) views processes,
    # contacts and quotes only; Nora (2010) views processes only; Paul (2012) has sales but no purchases; Kim (2008) works
    # in the child tenant, Fritz (2005) in tenant 2.
    hashed = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', PASSWORD], check=True, capture_output=True, text=True).stdout
    seed = php(r'''
date_default_timezone_set('Europe/Berlin');
$db->query("SET SESSION sql_mode = ''");
$now = gmdate('Y-m-d H:i:s');
$day = static fn(int $days) => date('Y-m-d', strtotime($days . ' days'));
foreach (['permission', 'user'] as $table) $db->query('DELETE FROM ' . $table);
$db->query("INSERT INTO client (id, parentid, company, deleted) VALUES (2, 0, 'Fremder Mandant', 0), (3, 1, 'Kindmandant', 0)");
$db->query("INSERT INTO config (id, timezone, language, clientid) VALUES (2, 'Europe/Berlin', 'de_DE', 2), (3, 'Europe/Berlin', 'de_DE', 3)");
$all = ['view', 'add', 'edit', 'delete'];
$sales = array_fill_keys(['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'reminder'], $all);
$full = ['default' => ['index' => ['view']], 'contacts' => ['contact' => $all], 'sales' => $sales, 'purchases' => array_fill_keys(['quoterequest', 'purchaseorder'], $all), 'processes' => ['process' => $all],
	'items' => ['item' => ['view'], 'stockplanning' => $all]];
$child = ['default' => ['index' => ['view']], 'contacts' => ['contact' => ['view']], 'sales' => ['quote' => ['view'], 'salesorder' => ['view']], 'processes' => ['process' => ['view']],
	'items' => ['item' => ['view'], 'stockplanning' => ['view']]];
$otto = ['default' => ['index' => ['view']], 'contacts' => ['contact' => ['view']], 'sales' => ['quote' => ['view']], 'processes' => ['process' => ['view']]];
$nora = ['default' => ['index' => ['view']], 'processes' => ['process' => ['view']]];
$paul = ['default' => ['index' => ['view']], 'contacts' => ['contact' => ['view']], 'sales' => $sales, 'processes' => ['process' => $all], 'items' => ['item' => ['view'], 'stockplanning' => ['view']]];
$lena = ['default' => ['index' => ['view']], 'contacts' => ['contact' => ['view']]];
foreach ([2001 => ['anna', 1, $full], 2006 => ['berta', 1, $full], 2003 => ['otto', 1, $otto], 2010 => ['nora', 1, $nora], 2012 => ['paul', 1, $paul], 2008 => ['kim', 3, $child], 2005 => ['fritz', 2, $full],
	2014 => ['lena', 1, $lena]] as $id => [$name, $client, $rights]) {
	$row('user', ['id' => $id, 'username' => 'pc-' . $name, 'password' => HASH, 'name' => ucfirst($name) . ' Test', 'email' => $name . '@firma.test', 'admin' => 0, 'clientid' => $client, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0] + array_map('json_encode', $rights));
}
foreach ([3001 => [31001, 'Kälte & Söhne GmbH', 1], 3901 => [31001, 'Fremde GmbH', 2]] as $id => [$number, $name, $client])
	$row('contact', ['id' => $id, 'contactid' => $number, 'catid' => 0, 'name1' => $name, 'clientid' => $client, 'deleted' => 0]);
$doc = static fn(string $type, ?int $number, array $values = []) => $row($type, $values + [$type . 'id' => $number, 'contactid' => 31001, 'title' => '', $type . 'date' => $day(-20),
	'state' => $number ? 105 : 100, 'total' => 1190, 'currency' => 'EUR', 'clientid' => 1, 'deleted' => 0]);
// The case of process 1: quote, order, two partial deliveries and a cancelled one, invoice and a draft invoice, credit
// note, reminder, purchase order and quote request. A deleted invoice, an unrelated order and foreign/child documents
// with the same numbers do not belong to it.
$doc('quote', 41001, ['title' => 'Kühlzelle', 'quotedate' => $day(-40)]);
$doc('salesorder', 51001, ['quoteid' => 41001, 'title' => 'Auftrag Kühlzelle', 'salesorderdate' => $day(-30)]);
$doc('deliveryorder', 61001, ['salesorderid' => 51001, 'quoteid' => 41001, 'title' => 'Erste Teillieferung', 'deliveryorderdate' => $day(-20)]);
$doc('deliveryorder', 61002, ['salesorderid' => 51001, 'title' => 'Zweite Teillieferung', 'deliveryorderdate' => $day(-10)]);
$doc('deliveryorder', 61003, ['salesorderid' => 51001, 'title' => 'Stornierte Lieferung', 'state' => 106, 'cancelled' => 1]);
$doc('invoice', 71001, ['salesorderid' => 51001, 'deliveryorderid' => 61001, 'title' => 'Rechnung Teil 1', 'invoicedate' => $day(-19)]);
$doc('invoice', null, ['salesorderid' => 51001, 'title' => 'Rechnungsentwurf Rest', 'invoicedate' => null]);
$doc('invoice', 71002, ['salesorderid' => 51001, 'title' => 'Gelöschte Rechnung', 'deleted' => 1]);
$doc('creditnote', 81001, ['invoiceid' => 71001, 'title' => 'Gutschrift Kulanz']);
$doc('reminder', 91001, ['invoiceid' => 71001, 'title' => 'Erste Mahnung']);
$doc('purchaseorder', 95001, ['salesorderid' => 51001, 'title' => 'Bestellung Verdampfer']);
$doc('quoterequest', 96001, ['quoteid' => 41001, 'title' => 'Anfrage Verdampfer']);
$doc('salesorder', 51999, ['title' => 'Fremdes Projekt']);
$doc('invoice', 71003, ['salesorderid' => 51001, 'title' => 'Rechnung Fremdmandant', 'clientid' => 2]);
$doc('salesorder', 51001, ['title' => 'Auftrag Fremdmandant', 'clientid' => 2]);
$doc('quote', 41001, ['title' => 'Angebot Kindmandant', 'clientid' => 3]);
// Process 2: an order number two orders carry (and a delivery note of it); process 3: nothing related.
$doc('salesorder', 52000, ['title' => 'Doppelte Nummer A']);
$doc('salesorder', 52000, ['title' => 'Doppelte Nummer B']);
$doc('deliveryorder', 62000, ['salesorderid' => 52000, 'title' => 'Lieferung zur doppelten Nummer']);
// A standalone order and a standalone draft: nothing but themselves.
$doc('salesorder', 53000, ['title' => 'Einzelauftrag']);
$doc('salesorder', null, ['title' => 'Einzelentwurf']);
$process = static fn(array $values) => $row('process', $values + ['contactid' => 31001, 'state' => 101, 'responsibleid' => 2001, 'clientid' => 1, 'deleted' => 0]);
$p1 = $process(['title' => 'Projekt Kühlzelle', 'deliverystatus' => 'deliveryIsWaiting', 'quoteid' => 41001, 'salesorderid' => 51001, 'invoiceid' => 71001, 'prepaymentinvoiceid' => 79999, 'notes' => "Zeile 1\nZeile 2"]);
$p2 = $process(['title' => 'Projekt doppelte Nummer', 'salesorderid' => 52000]);
$p3 = $process(['title' => 'Eigenständiger Vorgang']);
$p4 = $process(['title' => 'Kindvorgang', 'quoteid' => 41001, 'clientid' => 3]);
$p5 = $process(['title' => 'Fremdvorgang', 'salesorderid' => 51001, 'clientid' => 2]);
// Tasks referring to numbers of the case: overdue, today; completed, deleted, foreign and unrelated ones are not shown.
$task = static fn(string $title, array $values) => $row('task', $values + ['contactid' => 31001, 'title' => $title, 'responsible' => 2001, 'state' => 100, 'clientid' => 1, 'deleted' => 0]);
$task('Kunde zur Lieferung anrufen', ['quoteid' => 41001, 'duedate' => $day(-2)]);
$task('Zahlungseingang prüfen', ['invoiceid' => 71001, 'duedate' => $day(0)]);
$task('Montage planen', ['salesorderid' => 51001, 'duedate' => $day(7), 'info' => "Info <img src=x onerror=alert('xss-task-info')>", 'notes' => "Notiz\nzweite Zeile"]);
$task('Erledigte Aufgabe', ['salesorderid' => 51001, 'completed' => 1, 'state' => 105]);
$task('Gelöschte Aufgabe', ['salesorderid' => 51001, 'deleted' => 1]);
$task('Fremdaufgabe', ['salesorderid' => 51001, 'clientid' => 2]);
$task('Andere Aufgabe', ['salesorderid' => 51999]);
$task('Aufgabe zur doppelten Nummer', ['salesorderid' => 52000]);
// Tasks linked to a process (task.processid): an open and a completed one of the independent process 3; a tenant 2 task
// naming the same process ID and a tenant 1 task naming the tenant 2 process 5 are linked to nothing visible.
$task('Vorgangsaufgabe', ['processid' => $p3, 'duedate' => $day(3)]);
$task('Erledigte Vorgangsaufgabe', ['processid' => $p3, 'completed' => 1, 'state' => 105]);
$task('Fremde Verknüpfung', ['processid' => $p3, 'clientid' => 2]);
$task('Falsche Verknüpfung', ['processid' => $p5]);
// Stock planning of the case in the tenant that owns items (1, also for the child tenant 3): a reservation for order
// 51001 that the stock does not cover until the confirmed receipt of purchase order 95001, a draft; cancelled and
// deleted entries are not shown. A reservation of the child's order 57000 lives in tenant 1 as well. Tenant 1 entries
// for the foreign order and a tenant 2 entry with a tenant 1 item show nowhere.
$id = static fn(string $type, int $number, int $client) => (int)$db->fetchOne('SELECT id FROM ' . $type . ' WHERE ' . $type . 'id = ? AND clientid = ? AND deleted = 0', [$number, $client]);
$doc('salesorder', 57000, ['title' => 'Kindauftrag', 'clientid' => 3]);
$row('item', ['id' => 5001, 'sku' => 'KV-100', 'title' => 'Verdampfer', 'clientid' => 1, 'deleted' => 0]);
$row('warehouse', ['id' => 7001, 'code' => 'HL', 'title' => 'Hauptlager', 'clientid' => 1]);
$row('itemstock', ['itemid' => 5001, 'warehouseid' => 7001, 'quantity' => 4, 'reserved' => 10, 'incoming' => 6, 'clientid' => 1, 'deleted' => 0]);
$plan = static fn(string $type, string $module, string $controller, int $reference, array $values) => $row('stockplanning', $values + ['type' => $type, 'itemid' => 5001, 'warehouseid' => 7001,
	'referencemodule' => $module, 'referencetype' => $controller, 'referenceid' => $reference, 'status' => 'planned', 'clientid' => 1, 'deleted' => 0]);
$plan('reservation', 'sales', 'salesorder', $id('salesorder', 51001, 1), ['quantity' => 10, 'fulfilled' => 2, 'planningdate' => $day(5)]);
$plan('incoming', 'purchases', 'purchaseorder', $id('purchaseorder', 95001, 1), ['quantity' => 6, 'fulfilled' => 0, 'planningdate' => $day(10), 'dateconfirmed' => 1]);
$plan('reservation', 'sales', 'salesorder', $id('salesorder', 51001, 1), ['quantity' => 1, 'status' => 'draft']);
$plan('reservation', 'sales', 'salesorder', $id('salesorder', 51001, 1), ['quantity' => 3, 'status' => 'cancelled', 'planningdate' => $day(3)]);
$plan('reservation', 'sales', 'salesorder', $id('salesorder', 51001, 1), ['quantity' => 3, 'deleted' => 1, 'planningdate' => $day(3)]);
$plan('reservation', 'sales', 'salesorder', $id('salesorder', 51001, 2), ['quantity' => 99, 'status' => 'draft', 'comment' => 'Fremdreservierung']);
$plan('reservation', 'sales', 'salesorder', $id('salesorder', 51001, 2), ['quantity' => 98, 'planningdate' => $day(3), 'clientid' => 2]);
$plan('reservation', 'sales', 'salesorder', $id('salesorder', 57000, 3), ['quantity' => 2, 'planningdate' => $day(2)]);
// A second item of the case that only has a receipt (nothing reserved), switched on for the browser check of several items.
$row('item', ['id' => 5009, 'sku' => 'KV-200', 'title' => 'Kondensator', 'clientid' => 1, 'deleted' => 0]);
$row('itemstock', ['itemid' => 5009, 'warehouseid' => 7001, 'quantity' => 20, 'reserved' => 0, 'incoming' => 4, 'clientid' => 1, 'deleted' => 0]);
$plan('incoming', 'purchases', 'purchaseorder', $id('purchaseorder', 95001, 1), ['itemid' => 5009, 'quantity' => 4, 'fulfilled' => 0, 'planningdate' => $day(8), 'dateconfirmed' => 1, 'deleted' => 1, 'comment' => 'Zweiter Artikel']);
// Delivery progress. Order 51001: 8 + 2 KV-100 and 5 kg refrigerant; delivered 4 and 5 kg, then 3 with 1 returned; the
// cancelled delivery note does not count. Standalone orders: a position without item, a different unit, an item the
// order does not contain, an excess delivery with a draft note, a delivery note naming only the quote, nothing delivered.
$pos = static fn(string $table, int $parent, ?int $item, float $quantity, string $uom = 'Stk', int $client = 1) => $row($table, ['parentid' => $parent, 'itemid' => $item, 'possetid' => 0,
	'sku' => $item === 5001 ? 'KV-100' : ($item ? 'KM-1' : ''), 'title' => $item === 5001 ? 'Verdampfer' : ($item ? 'Kältemittel' : 'Montage'), 'quantity' => $quantity, 'uom' => $uom, 'clientid' => $client, 'deleted' => 0]);
$pos('salesorderpos', $id('salesorder', 51001, 1), 5001, 8);
$pos('salesorderpos', $id('salesorder', 51001, 1), 5001, 2);
$pos('salesorderpos', $id('salesorder', 51001, 1), 5002, 5, 'kg');
$pos('deliveryorderpos', $id('deliveryorder', 61001, 1), 5001, 4);
$pos('deliveryorderpos', $id('deliveryorder', 61001, 1), 5002, 5, 'kg');
$pos('deliveryorderpos', $id('deliveryorder', 61002, 1), 5001, 3);
$pos('deliveryorderpos', $id('deliveryorder', 61002, 1), 5001, -1);
$pos('deliveryorderpos', (int)$db->fetchOne("SELECT id FROM deliveryorder WHERE title = 'Stornierte Lieferung'"), 5001, 10);
$pos('salesorderpos', $id('salesorder', 51001, 2), 5001, 99, 'Stk', 2);
foreach ([58001 => ['Lieferung ohne Artikel', [[null, 1], [5001, 1]], [[5001, 1]]], 58002 => ['Abweichende Einheit', [[5001, 10]], [[5001, 10, 'm']]],
	58003 => ['Fremder Artikel', [[5001, 1]], [[5002, 1]]], 58004 => ['Mehrlieferung', [[5001, 2]], [[5001, 3]]], 58006 => ['Noch nicht geliefert', [[5001, 3]], null]] as $number => [$title, $ordered, $delivered]) {
	$order = $doc('salesorder', $number, ['title' => $title]);
	foreach ($ordered as $position) $pos('salesorderpos', $order, $position[0], $position[1]);
	if ($delivered === null) continue;
	$note = $doc('deliveryorder', $number + 10000, ['salesorderid' => $number, 'title' => 'Lieferung ' . $title]);
	foreach ($delivered as $position) $pos('deliveryorderpos', $note, $position[0], $position[1], $position[2] ?? 'Stk');
}
$pos('deliveryorderpos', $doc('deliveryorder', null, ['salesorderid' => 58004, 'title' => 'Lieferentwurf Mehrlieferung']), 5001, 1);
$pos('salesorderpos', $doc('salesorder', 58005, ['quoteid' => 48005, 'title' => 'Ohne Auftragsbezug']), 5001, 1);
$pos('deliveryorderpos', $doc('deliveryorder', 68005, ['quoteid' => 48005, 'title' => 'Lieferung nur zum Angebot']), 5001, 1);
// Messages of process 1: a sending from DEWAWI, one of the shared mailbox "Info", one of Berta's personal mailbox; one of
// "Info" assigned to the same process ID of tenant 2, which is no message of process 1.
$row('emailmessage', ['contactid' => 31001, 'documentid' => $p1, 'module' => 'processes', 'controller' => 'process', 'sender' => 'info@firma.test', 'recipient' => 'max@kaelte.test',
	'subject' => 'Ihr Projekt Kühlzelle', 'body' => 'Anbei', 'clientid' => 1, 'messagesent' => $day(-5) . ' 09:00:00', 'messagesentby' => 2001, 'response' => 'sent', 'deliverystatus' => 'accepted', 'deleted' => 0]);
$box = static function (array $values) use ($db, $now): int { $db->insert('mailbox', $values + ['created' => $now]); return (int)$db->lastInsertId(); };
$info = $box(['clientid' => 1, 'name' => 'Info', 'address' => 'info@firma.test', 'type' => 'shared']);
$own = $box(['clientid' => 1, 'name' => 'Berta privat', 'address' => 'berta@firma.test', 'type' => 'personal', 'owneruserid' => 2006]);
foreach ([[$info, 2001], [$own, 2006]] as [$mailbox, $user]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $mailbox, 'userid' => $user, 'canwork' => 1, 'created' => $now]);
$messages = [];
foreach ([[$info, 'Liefertermin Kühlzelle', 1], [$own, 'Privat Berta', 0], [$info, 'Anderer Mandant', 2]] as $i => [$mailbox, $subject, $hours]) {
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'process' . $i), 'source' => 'import', 'folder' => 'INBOX', 'subject' => $subject,
		'fromname' => 'Max Mustermann', 'fromaddress' => 'max@kaelte.test', 'recipients' => json_encode([['name' => '', 'address' => 'info@firma.test']]), 'bodytext' => $subject, 'searchtext' => $subject,
		'receivedutc' => gmdate('Y-m-d H:i:s', time() - $hours * 3600), 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/process/' . $i, 'rawsize' => 1, 'rawsha256' => str_repeat('a', 64), 'created' => $now]);
	$messages[$subject] = (int)$db->lastInsertId();
	$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $messages[$subject], 'targettype' => 'process', 'targetclientid' => $subject === 'Anderer Mandant' ? 2 : 1, 'targetid' => $p1, 'created' => $now, 'createdby' => 2001]);
}
// An open matter: Anna works on the delivery date in the shared mailbox, the team waits for the customer since yesterday's
// follow-up. Berta's unread personal message is one to check.
$db->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 2001], ['id = ?' => $messages['Liefertermin Kühlzelle']]);
$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $info, 'mailmessageid' => $messages['Liefertermin Kühlzelle'], 'userid' => 0, 'need' => 'waiting', 'waitingon' => 'customer',
	'followup' => $day(-1), 'revision' => 1, 'changedby' => 2001, 'changed' => $now]);
// Open emails of a document and a task page: a question on quote 41001 to answer, a date for the assembly task to work on.
foreach (['Rückfrage Angebot' => ['quote', (int)$db->fetchOne('SELECT id FROM quote WHERE quoteid = 41001 AND clientid = 1'), 'reply'],
	'Termin Montage' => ['task', (int)$db->fetchOne("SELECT id FROM task WHERE title = 'Montage planen' AND clientid = 1"), 'internal']] as $subject => [$type, $target, $need]) {
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $info, 'sourcekey' => hash('sha256', 'record' . $subject), 'source' => 'import', 'folder' => 'INBOX', 'subject' => $subject,
		'fromname' => 'Max Mustermann', 'fromaddress' => 'max@kaelte.test', 'recipients' => json_encode([['name' => '', 'address' => 'info@firma.test']]), 'bodytext' => $subject, 'searchtext' => $subject,
		'receivedutc' => gmdate('Y-m-d H:i:s', time() - 3 * 3600), 'seenatimport' => 1, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/record/' . $type, 'rawsize' => 1, 'rawsha256' => str_repeat('a', 64), 'created' => $now]);
	$messages[$subject] = (int)$db->lastInsertId();
	$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $messages[$subject], 'targettype' => $type, 'targetclientid' => 1, 'targetid' => $target, 'created' => $now, 'createdby' => 2001]);
	$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $info, 'mailmessageid' => $messages[$subject], 'userid' => 0, 'need' => $need, 'revision' => 1, 'changedby' => 2001, 'changed' => $now]);
}
// 2,000 historical documents of the contact that belong to other cases.
$db->beginTransaction();
for ($i = 0; $i < 1000; $i++) {
	$db->insert('salesorder', ['salesorderid' => 20000 + $i, 'quoteid' => 10000 + $i, 'contactid' => 31001, 'title' => 'Historischer Auftrag ' . $i, 'state' => 105, 'clientid' => 1, 'deleted' => 0]);
	$db->insert('invoice', ['invoiceid' => 30000 + $i, 'salesorderid' => 20000 + $i, 'contactid' => 31001, 'title' => 'Historische Rechnung ' . $i, 'state' => 105, 'clientid' => 1, 'deleted' => 0]);
}
$db->commit();
echo json_encode(['p1' => $p1, 'p2' => $p2, 'p3' => $p3, 'p4' => $p4, 'p5' => $p5, 'messages' => $messages]);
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

    # The block as the page shows it: per section its count and the texts of its entries, the notices and the summary line.
    def context(page):
        block = re.search(r'<details class="dw-document-context".*?</details>', page, re.S)
        if not block:
            return None
        text = lambda html: re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', html)).strip()
        found = {'_block': block.group(0), '_notices': [text(n) for n in re.findall(r'<p class="dw-document-context__notice">(.*?)</p>', block.group(0), re.S)]}
        for key, body in re.findall(r'data-document-context-section="([a-z]+)".*?>(.*?)</section>', block.group(0), re.S):
            total = int(re.search(r'dw-document-context__count">(\d+)<', body).group(1))
            found[key] = (total, [text(item) for item in re.findall(r'<li class="dw-document-context__item[^"]*"[^>]*>(.*?)</li>', body, re.S)])
        return found

    def page(session, path):
        status, location, body = session.request('GET', path)
        check(status == 200, f'{path}: {status} {location}')
        return body

    def refused(session, path):
        status, location, body = session.request('GET', path)
        return status in (302, 403, 404) or 'Projekt Kühlzelle' not in body

    p1, p2, p3, p4, p5 = (seed[key] for key in ['p1', 'p2', 'p3', 'p4', 'p5'])
    ORDER = 'Auftragsbestätigung/ Proformarechnung'

    # Rows the pages must never change (opening an edit page only locks the process).
    def records():
        return sql(' '.join(f'SELECT COUNT(*), MAX(modified), SUM(state), SUM(deleted) FROM {table};' for table in
                            ['quote', 'salesorder', 'deliveryorder', 'invoice', 'creditnote', 'reminder', 'purchaseorder', 'quoterequest', 'task'])
                   + ' SELECT COUNT(*), MAX(modified), SUM(quantity), SUM(deleted) FROM salesorderpos; SELECT COUNT(*), MAX(modified), SUM(quantity), SUM(deleted) FROM deliveryorderpos;'
                   + ' SELECT COUNT(*), MAX(modified), SUM(quantity), SUM(fulfilled), GROUP_CONCAT(status ORDER BY id), SUM(deleted) FROM stockplanning;'
                   + ' SELECT COUNT(*), MAX(modified), SUM(quantity), SUM(reserved), SUM(incoming), SUM(deleted) FROM itemstock;'
                   + ' SELECT COUNT(*), MAX(modified), SUM(state), GROUP_CONCAT(deliverystatus ORDER BY id) FROM process; SELECT COUNT(*) FROM emailmessage; SELECT COUNT(*) FROM mailmessagelink; SELECT COUNT(*) FROM mailmessageuser;'
                   + ' SELECT COUNT(*), SUM(seenatimport), GROUP_CONCAT(CONCAT_WS(\':\', workstate, workuserid, mark) ORDER BY id) FROM mailmessage;'
                   + ' SELECT COUNT(*), GROUP_CONCAT(CONCAT_WS(\':\', need, waitingon, followup, revision) ORDER BY id) FROM mailfollow')
    unchanged = records()

    # Anna: the whole case of tenant 1 in business order, each document with its own state; never deleted, foreign,
    # child or unrelated documents; the missing prepayment invoice named; tasks of the case; messages she may read.
    anna = login('pc-anna')
    body = page(anna, f'/processes/process/edit/id/{p1}')
    seen = context(body)
    check(seen is not None and [key for key in seen if not key.startswith('_')] == ['documents', 'delivery', 'tasks', 'matters', 'casematters', 'stock', 'messages'], f'Anna: sections {seen and list(seen)}')
    # Open emails of the other documents of the case: the question on quote 41001, as a count with its rank, never its
    # subject; the task's own email belongs to no document of the case.
    check(seen['casematters'] == (1, ['Angebot 41001 Antwort nötig offene E-Mails: 1']) and 'dw-badge dw-badge--warning' in seen['_block']
          and 'Rückfrage Angebot' not in seen['_block'] and 'Termin Montage' not in seen['_block'], f'Anna: open emails in the case {seen.get("casematters")}')
    total, items = seen['documents']
    check(total == 11 and len(items) == 11, f'Anna: documents {seen["documents"]}')
    order = [next((label for label in ['Anfrage', 'Angebot', ORDER, 'Bestellung', 'Lieferschein', 'Rechnung', 'Gutschrift', 'Mahnung'] if item.startswith(label)), item) for item in items]
    check(order == ['Anfrage', 'Angebot', ORDER, 'Bestellung', 'Lieferschein', 'Lieferschein', 'Lieferschein', 'Rechnung', 'Rechnung', 'Gutschrift', 'Mahnung'], f'Anna: order {order}')
    for expected in ['Anfrage 96001', 'Angebot 41001 fertiggestellt', ORDER + ' 51001', 'Bestellung 95001', 'Lieferschein 61001', 'Lieferschein 61002', 'Lieferschein 61003 storniert',
                     'Rechnung 71001', 'Rechnung (Entwurf) erstellt', 'Gutschrift 81001', 'Mahnung 91001']:
        check(any(item.startswith(expected) for item in items), f'Anna: {expected} missing in {items}')
    check(re.search(r'class="dw-document-context__item is-cancelled" data-document-type="deliveryorder"', seen['_block']), 'Anna: cancelled delivery note not marked')
    check(re.search(r'1\.190,00\s*€', seen['_block']) and 'Erste Teillieferung' in seen['_block'], 'Anna: totals and titles of the documents')
    quote = int(sql('SELECT id FROM quote WHERE clientid = 1 AND quoteid = 41001'))
    draft = int(sql("SELECT id FROM invoice WHERE clientid = 1 AND invoiceid IS NULL AND title = 'Rechnungsentwurf Rest'"))
    check(f'href="/sales/quote/view/id/{quote}"' in seen['_block'] and f'href="/sales/invoice/edit/id/{draft}"' in seen['_block'], 'Anna: issued documents open read only, drafts for editing')
    check(seen['_notices'] == ['Belegnummer eingetragen, aber kein Beleg vorhanden: Rechnung 79999'], f'Anna: notices {seen["_notices"]}')
    for word in ['Gelöschte Rechnung', 'Fremdmandant', 'Fremdes Projekt', 'Kindmandant', 'Historisch', '51999', 'Erledigte Aufgabe', 'Gelöschte Aufgabe', 'Fremdaufgabe', 'Andere Aufgabe', 'Privat Berta']:
        check(word not in seen['_block'], f'Anna: {word} shown')
    check(seen['tasks'][0] == 3 and [item.split(' ')[0] for item in seen['tasks'][1]] == ['Kunde', 'Zahlungseingang', 'Montage'], f'Anna: tasks {seen["tasks"]}')
    check('überfällig' in seen['tasks'][1][0] and 'heute fällig' in seen['tasks'][1][1] and 'Verantwortlich: Anna Test' in seen['tasks'][1][0], f'Anna: task states {seen["tasks"][1]}')
    # Stock: per item and warehouse the stock, what the case still needs (8 of the reservation for the order, as 2 of the
    # stock are reserved for the child's order before) and its shortage until the confirmed receipt of the purchase order;
    # then the entries: the reservation, that receipt and the draft; never cancelled, deleted or foreign entries.
    day = lambda days: (datetime.date.today() + datetime.timedelta(days=days)).strftime('%d.%m.%Y')
    check(seen['stock'][0] == 3 and len(seen['stock'][1]) == 4, f'Anna: stock {seen["stock"]}')
    item, reservation, receipt, draft_plan = seen['stock'][1]
    check(item == f'KV-100 Verdampfer Fehlmenge 6 Hauptlager · Bestand 4 · reserviert 10 · Bedarf 8 · Zulauf bestätigt 6 · ausreichend ab {day(10)} (nur bestätigte Zugänge)'
          and re.search(r'data-stock-item="5001:7001"', seen['_block']), f'Anna: item stock {item}')
    check(reservation.startswith('Reservierung 10 geplant') and 'KV-100' not in reservation and 'frei' not in item, f'Anna: entry named by its kind, the item once above it, no negative free quantity: {reservation}')
    for expected in ['davon 2 erledigt', f'{ORDER} 51001', 'Hauptlager', f'am {day(5)}']:
        check(expected in reservation, f'Anna: reservation without {expected!r}: {reservation}')
    check('Fehlmenge' not in reservation and 'ausreichend' not in reservation, f'Anna: availability belongs to the item, not the entry: {reservation}')
    check(receipt.startswith('Zulauf 6 geplant') and 'Bestellung 95001' in receipt and f'am {day(10)}' in receipt and 'unbestätigt' not in receipt
          and 'Fehlmenge' not in receipt, f'Anna: receipt {receipt}')
    check('Entwurf' in draft_plan and 'Reservierung 1' in draft_plan and 'Fehlmenge' not in draft_plan and 'ausreichend' not in draft_plan, f'Anna: draft planning {draft_plan}')
    check(all(word not in ' '.join(seen['stock'][1]) for word in ['Reservierung 99', 'Reservierung 98', 'Reservierung 3', 'Reservierung 2', 'Kindauftrag']), 'Anna: foreign, cancelled, deleted or child stock planning shown')
    check('Ohne Lagerplanung' not in seen['_block'], 'Anna: every order of the case is planned')
    check(re.search(r'href="/items/stockplanning/edit/id/\d+"', seen['_block']), 'Anna: planning entries open for editing')
    # Without the receipt the purchase order has no stock planning: it is named, the item has no receipt and no date.
    receipt_filter = "type = 'incoming' AND referencetype = 'purchaseorder' AND clientid = 1 AND deleted = 0"
    receipt_id = sql(f'SELECT id FROM stockplanning WHERE {receipt_filter}')
    sql(f'UPDATE stockplanning SET deleted = 1 WHERE id = {int(receipt_id)}')
    try:
        unplanned = context(page(anna, f'/processes/process/edit/id/{p1}'))
    finally:
        sql(f'UPDATE stockplanning SET deleted = 0 WHERE id = {int(receipt_id)}')
    check(unplanned['stock'][0] == 2 and unplanned['stock'][1][0].endswith('Bedarf 8 · mit bestätigten Zugängen kein Termin absehbar') and 'Zulauf' not in unplanned['stock'][1][0]
          and re.search(r'data-document-context-stock="unplanned">Ohne Lagerplanung: Bestellung 95001</p>', unplanned['_block']), f'Anna: order without planning {unplanned["stock"]}')
    # Delivery progress of order 51001: partial, per item delivered of ordered, open and returned; in the shipping tab above
    # the manual delivery status, which stays as it is.
    check(seen['delivery'][0] == 1 and re.search(r'data-delivery-status="partial"', seen['_block']), f'Anna: delivery {seen["delivery"]}')
    progress = re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', re.search(r'data-delivery-progress>(.*?)</ul>\s*</li>', seen['_block'], re.S).group(1)))
    for expected in [f'{ORDER} 51001', 'teilweise geliefert', 'Lieferscheine: 2', 'KV-100 Verdampfer: 6 von 10 Stk geliefert · offen 4 Stk · zurückgeliefert 1 Stk', 'KM-1 Kältemittel: 5 von 5 kg geliefert']:
        check(expected in progress, f'Anna: delivery progress without {expected!r}: {progress}')
    check('Mehrlieferung' not in progress and 'Kältemittel: 5 von 5 kg geliefert ·' not in progress, f'Anna: delivery progress {progress}')
    shipping = re.search(r'<section class="dw-document-context dw-document-context--delivery" data-delivery-progress-shipping>(.*?)</section>', body, re.S)
    check(shipping and 'teilweise geliefert' in shipping.group(1) and '6 von 10 Stk geliefert' in shipping.group(1), 'Anna: the shipping tab shows the delivery progress')
    status = re.search(r'<select[^>]*name="deliverystatus"[^>]*>.*?</select>', body, re.S)
    check(status and re.search(r'<option value="deliveryIsWaiting"[^>]*selected', status.group(0)), 'Anna: the manual delivery status keeps its value')
    check(seen['messages'][0] == 2 and seen['messages'][1][0].startswith('Liefertermin Kühlzelle') and seen['messages'][1][1].startswith('Ihr Projekt Kühlzelle'), f'Anna: messages {seen["messages"]}')
    check(f"/mail/index/message/id/{seed['messages']['Liefertermin Kühlzelle']}?origin=process%3A{p1}" in seen['_block'], 'Anna: the message opens in the mailbox with the way back')
    check('href="#tabmessages" data-contact-overview-tab' in seen['_block'], 'Anna: a sending leads to the messages tab')
    # Open emails: the matter of the shared mailbox she may read, due by its follow-up, with what the team waits for and who
    # works on it; never Berta's personal message.
    matter = seen['matters'][1][0] if seen['matters'][1] else ''
    check(seen['matters'][0] == 1 and len(seen['matters'][1]) == 1 and 'Anderer Mandant' not in seen['_block'], f'Anna: open emails {seen["matters"]}')
    for expected in ['Liefertermin Kühlzelle', 'Fällig', f'Wiedervorlage: {day(-1)}', 'Wir warten auf den Kunden', 'in Bearbeitung bei Anna Test', 'Max Mustermann', 'Info']:
        check(expected in matter, f'Anna: open email without {expected!r}: {matter}')
    check(re.search(r'data-mail-rank="due">\s*<a href="/mail/index/message/id/' + str(seed['messages']['Liefertermin Kühlzelle']) + r'\?origin=process%3A' + str(p1) + '"', seen['_block'])
          and 'dw-badge dw-badge--cancelled' in seen['_block'], 'Anna: the open email opens in the mailbox with the way back and a due badge')
    check(re.search(r'Offene E-Mails: 1', seen['_block']), 'Anna: the summary line counts the open emails')
    for asset in ['document-context.css', 'contact-overview.js']:
        href = re.search(r'(?:href|src)="([^"]*/' + re.escape(asset) + r'\?v=[0-9a-f]+)"', body)
        check(href and anna.request('GET', href.group(1))[0] == 200, f'Anna: {asset} is not loaded by the page')
    check(re.search(r'<textarea[^>]*name="notes"[^>]*>Zeile 1\s*\nZeile 2</textarea>', body) or re.search(r'<textarea[^>]*name="notes"[^>]*>\s*Zeile 1\r?\nZeile 2', body), 'Anna: the notes field keeps its text')
    view = context(page(anna, f'/processes/process/view/id/{p1}'))
    check(view and view['documents'][0] == 11 and view['tasks'][0] == 3 and view['messages'][0] == 2 and view['matters'][0] == 1 and 'data-contact-overview-tab' not in view['_block'], 'Anna: view page shows the same case without tab links')
    # An ambiguous number resolves to nothing and extends nothing; a process without anything related shows no block.
    seen = context(page(anna, f'/processes/process/edit/id/{p2}'))
    check(seen and seen['_notices'] == [f'Belegnummer mehrfach vergeben, daher nicht zugeordnet: {ORDER} 52000'] and 'documents' not in seen and 'tasks' not in seen, f'Anna: ambiguous number {seen}')
    check(all(word not in seen['_block'] for word in ['Doppelte Nummer', 'Lieferung zur doppelten', 'Aufgabe zur doppelten']), 'Anna: documents of an ambiguous number shown')
    seen = context(page(anna, f'/processes/process/edit/id/{p3}'))
    check(seen and [key for key in seen if not key.startswith('_')] == ['tasks'] and seen['tasks'][0] == 1 and seen['tasks'][1][0].startswith('Vorgangsaufgabe'),
          f'Anna: the independent process shows only its linked task {seen}')
    print('PASS: Anna sees the whole case of tenant 1 in business order with partial deliveries, drafts, cancelled documents, tasks and messages; ambiguous and missing numbers named')

    # Berta: her personal mailbox message, not the shared mailbox she is no member of.
    seen = context(page(login('pc-berta'), f'/processes/process/edit/id/{p1}'))
    check(seen['messages'][0] == 2 and any(item.startswith('Privat Berta') for item in seen['messages'][1]) and 'Liefertermin' not in seen['_block'], f'Berta: messages {seen["messages"]}')
    check(seen['matters'][0] == 1 and seen['matters'][1][0].startswith('Privat Berta Zu prüfen') and 'Berta privat' in seen['matters'][1][0], f'Berta: open emails {seen.get("matters")}')
    # Otto views quotes only: the quote, its task and the sending; no other document type, no hint of one.
    otto = login('pc-otto')
    check(refused(otto, f'/processes/process/edit/id/{p1}') or 'dw-document-context' not in otto.request('GET', f'/processes/process/edit/id/{p1}')[2], 'Otto: edit page')
    seen = context(page(otto, f'/processes/process/view/id/{p1}'))
    check(seen and seen['documents'] == (1, ['Angebot 41001 fertiggestellt ' + seen['documents'][1][0].split('fertiggestellt ', 1)[1]]) and seen['_notices'] == [], f'Otto: documents {seen}')
    check(seen['tasks'][0] == 1 and seen['tasks'][1][0].startswith('Kunde zur Lieferung anrufen') and 'Liefertermin' not in seen['_block'] and 'Privat' not in seen['_block'], f'Otto: tasks and messages {seen}')
    check('matters' not in seen and 'Offene E-Mails' not in seen['_block'], 'Otto: open emails without a mailbox')
    for word in ['51001', '61001', '71001', '79999', '81001', '91001', '95001', '96001', 'Lieferschein', 'Gutschrift', 'Mahnung', 'Zahlungseingang', 'Montage']:
        check(word not in seen['_block'], f'Otto: {word} in the block')
    # Nora views processes only: no block at all, so nothing tells of documents, tasks or messages.
    source = page(login('pc-nora'), f'/processes/process/view/id/{p1}')
    check('dw-document-context' not in source and 'Kunde zur Lieferung' not in source and 'Liefertermin' not in source, 'Nora: the block appears without document rights')
    # Paul has sales but no purchases: the case without purchase order and quote request.
    seen = context(page(login('pc-paul'), f'/processes/process/edit/id/{p1}'))
    check(seen['documents'][0] == 9 and 'Bestellung' not in seen['_block'] and 'Anfrage 96001' not in seen['_block'] and '95001' not in seen['_block'], f'Paul: {seen["documents"]}')
    check('matters' not in seen and 'Liefertermin' not in seen['_block'], 'Paul: open emails without a mailbox')
    print('PASS: view rights per document type: Otto quotes only, Nora nothing, Paul without purchases; personal mailbox for its owner only; open emails only with membership')

    # Kim in the child tenant: her process with the child's own quote of the same number; not process 1.
    kim = login('pc-kim')
    seen = context(page(kim, f'/processes/process/view/id/{p4}'))
    check(seen and seen['documents'][0] == 1 and 'Angebot Kindmandant' in seen['_block'] and 'Kühlzelle' not in seen['_block'], f'Kim: {seen and seen["documents"]}')
    check(refused(kim, f'/processes/process/view/id/{p1}'), 'Kim opened a process of the parent tenant')
    # Fritz in tenant 2: his order and invoice with the same numbers and his task; never tenant 1.
    fritz = login('pc-fritz')
    seen = context(page(fritz, f'/processes/process/edit/id/{p5}'))
    check(seen and seen['documents'][0] == 2 and 'Auftrag Fremdmandant' in seen['_block'] and 'Rechnung Fremdmandant' in seen['_block'] and seen['tasks'][0] == 1 and 'Fremdaufgabe' in seen['_block'], f'Fritz: {seen}')
    check(all(word not in seen['_block'] for word in ['Kühlzelle', 'Teillieferung', '61001', 'Kunde zur Lieferung', 'Liefertermin', 'Anderer Mandant']) and 'matters' not in seen, 'Fritz: tenant 1 in his block')
    check(refused(fritz, f'/processes/process/edit/id/{p1}') and refused(fritz, f'/processes/process/view/id/{p1}'), 'Fritz opened a process of tenant 1')
    print('PASS: child and foreign tenant with the same numbers see their own documents and tasks only')

    # Open emails on document and task pages: only those assigned to the record itself, with membership; never those of
    # another record of the case.
    task = int(sql("SELECT id FROM task WHERE title = 'Montage planen' AND clientid = 1"))
    seen = context(page(anna, f'/sales/quote/view/id/{quote}'))
    check(seen and seen.get('matters', (0, []))[0] == 1 and seen['matters'][1][0].startswith('Rückfrage Angebot Antwort nötig')
          and f"/mail/index/message/id/{seed['messages']['Rückfrage Angebot']}?origin=quote%3A{quote}" in seen['_block'], f'Anna: open emails of the quote {seen and seen.get("matters")}')
    check('Termin Montage' not in seen['_block'] and 'Liefertermin Kühlzelle' not in seen['_block'], 'Anna: the quote shows open emails of other records')
    # The open emails of the case: the process that carries the quote's number, with its due matter; the quote itself not again.
    check(seen.get('casematters') == (1, ['Vorgang Projekt Kühlzelle Fällig offene E-Mails: 1']) and f'/processes/process/edit/id/{p1}' in seen['_block'],
          f'Anna: open emails in the case of the quote {seen.get("casematters")}')
    seen = context(page(anna, f'/tasks/task/edit/id/{task}'))
    check(seen and seen.get('matters', (0, []))[0] == 1 and seen['matters'][1][0].startswith('Termin Montage Bearbeiten')
          and f"origin=task%3A{task}" in seen['_block'] and 'Rückfrage Angebot' not in seen['_block'], f'Anna: open emails of the task {seen and seen.get("matters")}')
    check(seen.get('casematters') == (1, ['Angebot 41001 Antwort nötig offene E-Mails: 1']), f'Anna: open emails in the case of the task {seen.get("casematters")}')
    check('Termin Montage' in (context(page(anna, f'/tasks/task/edit/id/{task}')) or {'_block': ''})['_block'], 'Anna: the task page shows its open email')
    seen = context(page(anna, f'/sales/salesorder/view/id/{int(sql("SELECT id FROM salesorder WHERE salesorderid = 51001 AND clientid = 1"))}'))
    check(seen and 'matters' not in seen, f'Anna: the order shows open emails it has none of {seen and seen.get("matters")}')
    check(seen.get('casematters') == (2, ['Vorgang Projekt Kühlzelle Fällig offene E-Mails: 1', 'Angebot 41001 Antwort nötig offene E-Mails: 1']),
          f'Anna: open emails in the case of the order, the most pressing first {seen.get("casematters")}')
    seen = context(page(otto, f'/sales/quote/view/id/{quote}'))
    check(seen and 'matters' not in seen and 'casematters' not in seen and 'Rückfrage Angebot' not in seen['_block'], 'Otto: open emails of the quote without a mailbox')
    source = page(login('pc-berta'), f'/sales/quote/view/id/{quote}')
    check('Rückfrage Angebot' not in source, 'Berta: open emails of a mailbox she is no member of')
    # Berta counts what she may read: the message of her personal mailbox at the process, not the team's.
    check((context(source) or {}).get('casematters') == (1, ['Vorgang Projekt Kühlzelle Zu prüfen offene E-Mails: 1']), f'Berta: open emails in the case {(context(source) or {}).get("casematters")}')
    check(refused(fritz, f'/sales/quote/view/id/{quote}') or 'Rückfrage Angebot' not in fritz.request('GET', f'/sales/quote/view/id/{quote}')[2], 'Fritz: open emails of a quote of tenant 1')
    print('PASS: open emails on document and task pages: assigned to the record, with mailbox membership, nothing for others')

    # The shared entry for document and task pages (Application_Service_DocumentContext), as the sales, purchases and
    # task pages call it: the current record marked and not counted, the contact passed through, nothing for a record
    # without relations, an ambiguous own number named, invisible types neither named nor followed to tasks.
    def document_context(username, code):
        prelude = r"""
date_default_timezone_set('Europe/Berlin');
$base = BASE;
spl_autoload_register(static function ($class) use ($base) {
	foreach (['Application_Model_DbTable_' => '/application/models/DbTable/', 'Application_Service_' => '/application/services/', 'Items_Model_DbTable_' => '/application/modules/items/models/DbTable/',
		'Items_Service_' => '/application/modules/items/services/', 'Processes_Service_' => '/application/modules/processes/services/'] as $prefix => $folder)
		if (str_starts_with($class, $prefix) && is_file($file = $base . $folder . substr($class, strlen($prefix)) . '.php')) require_once $file;
});
Zend_Db_Table::setDefaultAdapter($db);
$user = $db->fetchRow('SELECT * FROM user WHERE username = ?', [USERNAME]);
Zend_Registry::set('User', $user);
Zend_Registry::set('Client', Application_Model_DbTable_Client::modules($db->fetchRow('SELECT * FROM client WHERE id = ?', [(int)$user['clientid']])));
$id = static fn(string $type, string $title) => (int)$db->fetchOne('SELECT id FROM ' . $type . ' WHERE title = ? AND clientid = 1', [$title]);
$record = static fn(string $type, string $title) => $db->fetchRow('SELECT * FROM ' . $type . ' WHERE title = ?', [$title]);
$build = static fn(string $title, array $options = [], string $type = 'salesorder') => (new Application_Service_DocumentContext($db))->build(DEEC_Document_Chain::seeds($type, $record($type, $title)),
	$options + ['current' => ['type' => $type, 'id' => (int)$record($type, $title)['id']], 'contact' => (int)$record($type, $title)['contactid']]);
$summary = static fn(array $context) => ['empty' => $context['empty'], 'contact' => $context['contact'], 'unresolved' => $context['unresolved'],
	'stock' => $context['stock'] ? array_map(fn($row) => [$row['type'], (float)$row['quantity'], $row['status'], $row['number'], $row['availability']], $context['stock']['rows']) : null,
	'stock_items' => $context['stock'] ? array_map(fn($item) => [$item['itemid'], $item['warehouseid'], $item['requested'], $item['physical'] ?? null, $item['free'] ?? null, $item['incoming_confirmed'], $item['shortage']], $context['stock']['items']) : null,
	'unplanned' => $context['stock']['unplanned'] ?? null,
	'tasks' => $context['tasks'] ? array_column($context['tasks']['rows'], 'title') : null,
	'delivery' => $context['delivery'] ? array_map(fn($order) => [$order['number'], $order['status'], $order['reasons'], $order['notes'], $order['drafts'],
		array_map(fn($item) => [$item['itemid'], $item['uom'], $item['ordered'], $item['delivered'], $item['returned'], $item['open'], $item['over']], $order['items'])], $context['delivery']['orders']) : null,
	'documents' => array_map(fn($section) => ['total' => $section['total'], 'rows' => array_map(fn($row) => [$row['number'], $row['current']], $section['rows'])], $context['documents'])];
"""
        return php(prelude.replace('BASE', json.dumps(str(root))).replace('USERNAME', json.dumps(username)) + code)

    result = document_context('pc-anna', r"""
echo json_encode([
	'case' => $summary($build('Auftrag Kühlzelle')),
	'single' => $summary($build('Einzelauftrag', ['contact' => 0])),
	'single_contact' => $summary($build('Einzelauftrag')),
	'draft' => $summary($build('Einzelentwurf')),
	'ambiguous' => $summary($build('Doppelte Nummer A')),
	'task' => $summary((new Application_Service_DocumentContext($db))->build(['salesorder' => [51001]], ['current' => ['type' => 'task', 'id' => $id('task', 'Montage planen')]])),
]);""")
    case = result['case']
    check(case['documents']['salesorder'] == {'total': 0, 'rows': [[51001, True]]} and sum(section['total'] for section in case['documents'].values()) == 10, f'Document context: current order {case["documents"]}')
    check(sum(row[1] for section in case['documents'].values() for row in section['rows']) == 1 and case['empty'] is False, 'Document context: exactly one current row')
    check(case['contact'] == {'id': 3001, 'number': 31001, 'name': 'Kälte & Söhne GmbH', 'action': 'edit'} and case['tasks'] == ['Kunde zur Lieferung anrufen', 'Zahlungseingang prüfen', 'Montage planen'], f'Document context: contact and tasks {case}')
    check(result['single']['empty'] is True and result['single']['documents']['salesorder']['total'] == 0 and result['single']['contact'] is None, f'Document context: standalone order {result["single"]}')
    check(result['single_contact']['empty'] is True and result['single_contact']['contact']['id'] == 3001, 'Document context: standalone order keeps its contact')
    check(result['draft']['empty'] is True and result['draft']['unresolved'] == [], f'Document context: standalone draft {result["draft"]}')
    check(result['ambiguous']['empty'] is False and result['ambiguous']['unresolved'] == [{'type': 'salesorder', 'number': 52000, 'state': 'ambiguous'}] and result['ambiguous']['tasks'] is None
          and result['ambiguous']['documents'] == [], f'Document context: ambiguous own number {result["ambiguous"]}')
    check(result['task']['tasks'] == ['Kunde zur Lieferung anrufen', 'Zahlungseingang prüfen'], f'Document context: the current task is left out {result["task"]}')
    # Otto sees quotes only: the order he cannot see is neither named nor followed to its task.
    result = document_context('pc-otto', r"""echo json_encode(['case' => $summary($build('Auftrag Kühlzelle')), 'ambiguous' => $summary($build('Doppelte Nummer A'))]);""")
    check(result['case']['contact'] == {'id': 3001, 'number': 31001, 'name': 'Kälte & Söhne GmbH', 'action': 'view'}, f'Document context: Otto may view the contact only {result["case"]["contact"]}')
    check(list(result['case']['documents']) == ['quote'] and result['case']['unresolved'] == [] and result['case']['tasks'] == ['Kunde zur Lieferung anrufen'], f'Document context: Otto {result["case"]}')
    check(result['ambiguous']['empty'] is True and result['ambiguous']['unresolved'] == [], f'Document context: Otto and an invisible ambiguous number {result["ambiguous"]}')
    # Nora may view neither contacts nor sales: no name, no link, nothing at all. Fritz gets the contact of his tenant with
    # the same number, Kim in the child tenant the shared contact of the parent next to the child's own quote.
    result = document_context('pc-nora', r"""echo json_encode($summary($build('Auftrag Kühlzelle')));""")
    check(result['empty'] is True and result['contact'] is None and result['documents'] == [] and result['unresolved'] == [], f'Document context: Nora {result}')
    result = document_context('pc-fritz', r"""echo json_encode($summary($build('Auftrag Fremdmandant')));""")
    check(result['contact'] and result['contact']['id'] == 3901 and result['contact']['name'] == 'Fremde GmbH' and list(result['documents']) == ['salesorder', 'invoice']
          and 'Kühlzelle' not in json.dumps(result, ensure_ascii=False), f'Document context: Fritz {result}')
    result = document_context('pc-kim', r"""echo json_encode($summary($build('Angebot Kindmandant', [], 'quote')));""")
    check(result['contact'] and result['contact']['id'] == 3001 and result['empty'] is True and list(result['documents']) == ['quote'] and result['tasks'] is None, f'Document context: Kim {result}')
    # Stock: Kim's order is reserved in the parent tenant that owns items, covered by its stock; the foreign tenant sees
    # neither the tenant 1 entry for its order nor its own entry for an item of tenant 1; without stock rights nothing.
    result = document_context('pc-kim', r"""echo json_encode($summary($build('Kindauftrag')));""")
    check(result['stock'] == [['reservation', 2.0, 'planned', 57000, {'shortage': 0.0, 'earliestDate': result['stock'][0][4]['earliestDate']}]] and result['empty'] is False, f'Document context: Kim stock {result}')
    check(result['stock_items'] == [[5001, 7001, 2.0, 4.0, -6.0, 6.0, 0.0]] and not result['unplanned'], f'Document context: Kim item stock {result["stock_items"]}')
    result = document_context('pc-fritz', r"""echo json_encode($summary($build('Auftrag Fremdmandant')));""")
    check(result['stock'] is None, f'Document context: Fritz stock {result["stock"]}')
    # Paul may plan stock and view sales but no purchases: the receipt of purchase order 95001, whose id equals that of the
    # visible sales order 51001, stays hidden (type and id are matched in pairs).
    check(sql("SELECT id FROM purchaseorder WHERE purchaseorderid = 95001 AND clientid = 1") == sql("SELECT id FROM salesorder WHERE salesorderid = 51001 AND clientid = 1"),
          'Fixture: purchase order 95001 and sales order 51001 must share their id')
    result = document_context('pc-paul', r"""echo json_encode($summary($build('Auftrag Kühlzelle')));""")
    check(result['stock'] and [row[0] for row in result['stock']] == ['reservation', 'reservation'] and [row[2] for row in result['stock']] == ['planned', 'draft'], f'Document context: Paul stock {result["stock"]}')
    check(not result['unplanned'], f'Document context: Paul is not told about the purchase order he cannot see {result["unplanned"]}')
    # Without the right to view items or the stock list Paul still sees need and shortage of the case, but not the stock.
    result = document_context('pc-paul', r"""$db->beginTransaction();
$db->query('UPDATE permission SET items = ? WHERE userid = 2012', [json_encode(['stockplanning' => ['view']])]);
$context = $build('Auftrag Kühlzelle');
$db->rollBack();
echo json_encode($summary($context) + ['keys' => array_keys($context['stock']['items'][0])]);""")
    check(result['stock_items'] == [[5001, 7001, 8.0, None, None, 6.0, 6.0]] and not {'physical', 'reserved', 'free'} & set(result['keys']) and len(result['stock']) == 2,
          f'Document context: stock levels need the item or stock view right {result["stock_items"]} {result["keys"]}')
    for username in ['pc-otto', 'pc-nora']:
        result = document_context(username, r"""echo json_encode($summary($build('Auftrag Kühlzelle')));""")
        check(result['stock'] is None, f'Document context: {username} without stock rights sees {result["stock"]}')
    result = document_context('pc-anna', r"""echo json_encode($summary($build('Auftrag Kühlzelle', ['stock' => false])) + ['ok' => true]);""")
    check(result['stock'] is None, 'Document context: stock left out on request')
    # Mail assignment (M-02f): a document names a process only when exactly one visible process carries its unique number;
    # what belongs to a process are its visible case documents and linked tasks. Extra rows for the ambiguous, deleted and
    # prepayment cases live in a transaction that is rolled back.
    chain_code = r"""
$chain = new Processes_Service_ProcessChain($db);
$named = static function (array $titles) use ($chain, $record): array {
	$documents = $names = $result = [];
	foreach ($titles as $title => $type) {
		$row = $record($type, $title);
		$documents[$type][] = (int)$row['id'];
		$names[$type . ':' . $row['id']] = $title;
	}
	foreach ($chain->processesFor($documents) as $key => $entry) $result[$names[$key]] = isset($entry['process']) ? [$entry['process']['title'], $entry['process']['owner'], $entry['process']['contactid']] : $entry;
	return $result;
};
$process = static fn(string $title) => (int)$db->fetchOne('SELECT id FROM process WHERE title = ?', [$title]);
$objects = static fn(string $title) => array_map(fn($object) => [$object['type'], $object['number'], $object['owner']], $chain->objects($process($title)));
$documents = ['Kühlzelle' => 'quote', 'Auftrag Kühlzelle' => 'salesorder', 'Rechnung Teil 1' => 'invoice', 'Gutschrift Kulanz' => 'creditnote', 'Erste Teillieferung' => 'deliveryorder',
	'Doppelte Nummer A' => 'salesorder', 'Einzelauftrag' => 'salesorder', 'Einzelentwurf' => 'salesorder', 'Auftrag Fremdmandant' => 'salesorder', 'Angebot Kindmandant' => 'quote'];
"""
    result = document_context('pc-anna', chain_code + r"""
$result = ['for' => $named($documents), 'p1' => $objects('Projekt Kühlzelle'), 'p3' => $objects('Eigenständiger Vorgang'), 'p5' => $objects('Fremdvorgang')];
$db->query("SET SESSION sql_mode = ''");
$db->beginTransaction();
$db->insert('process', ['title' => 'Zweiter Vorgang Kühlzelle', 'quoteid' => 41001, 'contactid' => 31001, 'state' => 101, 'clientid' => 1, 'deleted' => 0]);
$db->insert('process', ['title' => 'Gelöschter Vorgang', 'salesorderid' => 53000, 'contactid' => 31001, 'state' => 101, 'clientid' => 1, 'deleted' => 1]);
$db->insert('invoice', ['invoiceid' => 79999, 'title' => 'Anzahlungsrechnung', 'contactid' => 31001, 'state' => 105, 'clientid' => 1, 'deleted' => 0]);
$result['extra'] = $named(['Kühlzelle' => 'quote', 'Einzelauftrag' => 'salesorder', 'Anzahlungsrechnung' => 'invoice']);
$result['deleted'] = $objects('Gelöschter Vorgang');
$db->rollBack();
// Crafted input: unknown type keys are ignored, ids are read as integers only, invalid process ids give nothing.
$invoice = (int)$record('invoice', 'Rechnung Teil 1')['id'];
$result['crafted'] = [$chain->processesFor(["quote`; DROP TABLE process; --" => [$invoice], 'contact' => [$invoice], 'quoterequest' => [$invoice], 'invoice' => [$invoice . ' OR 1=1', -5, 0, 'x']]),
	$chain->processesFor(['invoice' => [$invoice]]), $chain->objects(-1), $chain->objects(0)];
echo json_encode($result);""")
    kuehlzelle = ['Projekt Kühlzelle', 1, 31001]
    check(result['for'] == {'Kühlzelle': kuehlzelle, 'Auftrag Kühlzelle': kuehlzelle, 'Rechnung Teil 1': kuehlzelle}, f'Process chain: processes of documents {result["for"]}')
    check(result['extra'] == {'Kühlzelle': {'ambiguous': 2}, 'Anzahlungsrechnung': kuehlzelle}, f'Process chain: ambiguous, deleted and prepayment {result["extra"]}')
    check(result['deleted'] == [], f'Process chain: a deleted process has objects {result["deleted"]}')
    crafted, plain, none, zero = result['crafted']
    check(plain and crafted == plain and none == [] and zero == [], f'Process chain: crafted input {result["crafted"]}')
    chain_case = sorted(tuple(row) for row in result['p1'])
    check(result['p1'][0] == ['process', int(sql("SELECT id FROM process WHERE title = 'Projekt Kühlzelle'")), 1] and chain_case == sorted([('process', result['p1'][0][1], 1),
          ('quoterequest', 96001, 1), ('quote', 41001, 1), ('salesorder', 51001, 1), ('purchaseorder', 95001, 1), ('deliveryorder', 61001, 1), ('deliveryorder', 61002, 1),
          ('deliveryorder', 61003, 1), ('invoice', 71001, 1), ('invoice', 0, 1), ('creditnote', 81001, 1), ('reminder', 91001, 1)]), f'Process chain: objects of process 1 {result["p1"]}')
    check([row[0] for row in result['p3']] == ['process', 'task', 'task'] and all(row[2] == 1 for row in result['p3']), f'Process chain: linked tasks of process 3 {result["p3"]}')
    check(result['p5'] == [], f'Process chain: Anna sees the process of tenant 2 {result["p5"]}')
    # Rights and tenants: Otto sees quotes only, Nora no documents, Lena no processes; Kim and Fritz only their tenant.
    chain_seen = {username: document_context(username, chain_code + r"""echo json_encode(['for' => $named($documents), 'p1' => $objects('Projekt Kühlzelle'), 'p4' => $objects('Kindvorgang'),
	'p5' => $objects('Fremdvorgang')]);""") for username in ['pc-otto', 'pc-nora', 'pc-lena', 'pc-kim', 'pc-fritz']}
    for username in chain_seen:
        chain_seen[username]['for'] = chain_seen[username]['for'] or {}  # an empty PHP array comes as a JSON list
    check(chain_seen['pc-otto']['for'] == {'Kühlzelle': kuehlzelle} and [row[0] for row in chain_seen['pc-otto']['p1']] == ['process', 'quote'], f'Process chain: Otto {chain_seen["pc-otto"]}')
    check(chain_seen['pc-nora']['for'] == {} and [row[0] for row in chain_seen['pc-nora']['p1']] == ['process'], f'Process chain: Nora {chain_seen["pc-nora"]}')
    check(chain_seen['pc-lena'] == {'for': {}, 'p1': [], 'p4': [], 'p5': []}, f'Process chain: Lena without the process view {chain_seen["pc-lena"]}')
    check(chain_seen['pc-kim']['for'] == {'Angebot Kindmandant': ['Kindvorgang', 3, 31001]} and chain_seen['pc-kim']['p1'] == [] and chain_seen['pc-kim']['p5'] == []
          and chain_seen['pc-kim']['p4'] == [['process', chain_seen['pc-kim']['p4'][0][1], 3], ['quote', 41001, 3]], f'Process chain: Kim {chain_seen["pc-kim"]}')
    check(chain_seen['pc-fritz']['for'] == {'Auftrag Fremdmandant': ['Fremdvorgang', 2, 31001]} and chain_seen['pc-fritz']['p1'] == [] and chain_seen['pc-fritz']['p4'] == []
          and sorted(tuple(row) for row in chain_seen['pc-fritz']['p5'][1:]) == [('invoice', 71003, 2), ('salesorder', 51001, 2)], f'Process chain: Fritz {chain_seen["pc-fritz"]}')
    print('PASS: process chain for mail assignment: one visible process per unique document number, ambiguous named, the case and linked tasks of a process; rights and tenants')
    # Delivery progress: certain only with unique relations; reasons instead of numbers otherwise; nothing without the
    # view permission of delivery notes; never documents of another tenant.
    result = document_context('pc-anna', r"""echo json_encode(array_map(fn($title) => $summary($build($title))['delivery'], ['case' => 'Auftrag Kühlzelle', 'noitem' => 'Lieferung ohne Artikel',
	'uom' => 'Abweichende Einheit', 'extra' => 'Fremder Artikel', 'over' => 'Mehrlieferung', 'unassigned' => 'Ohne Auftragsbezug', 'open' => 'Noch nicht geliefert', 'single' => 'Einzelauftrag']));""")
    check(result['case'] == [[51001, 'partial', [], 2, 0, [[5001, 'Stk', 10, 6, 1, 4, 0], [5002, 'kg', 5, 5, 0, 0, 0]]]], f'Delivery: order 51001 {result["case"]}')
    for name, reasons in [('noitem', ['noitem']), ('uom', ['uom']), ('extra', ['extra']), ('unassigned', ['unassigned'])]:
        check(result[name] and result[name][0][1] == 'unclear' and result[name][0][2] == reasons and result[name][0][5] == [], f'Delivery: {name} {result[name]}')
    check(result['over'] == [[58004, 'complete', [], 1, 1, [[5001, 'Stk', 2, 3, 0, 0, 1]]]], f'Delivery: excess delivery with a draft {result["over"]}')
    check(result['open'] == [[58006, 'open', [], 0, 0, [[5001, 'Stk', 3, 0, 0, 3, 0]]]] and result['single'] is None, f'Delivery: nothing delivered, standalone order {result["open"]} {result["single"]}')
    for username, title in [('pc-kim', 'Kindauftrag'), ('pc-otto', 'Auftrag Kühlzelle')]:
        result = document_context(username, f"echo json_encode($summary($build('{title}'))['delivery']);")
        check(result is None, f'Delivery: {username} sees {result}')
    result = document_context('pc-fritz', r"""echo json_encode($summary($build('Auftrag Fremdmandant'))['delivery']);""")
    check(result == [[51001, 'open', [], 0, 0, [[5001, 'Stk', 99, 0, 0, 99, 0]]]], f'Delivery: Fritz counts delivery notes of tenant 1 {result}')
    result = document_context('pc-paul', r"""echo json_encode($summary($build('Auftrag Kühlzelle'))['delivery']);""")
    check(result and result[0][1] == 'partial', f'Delivery: Paul {result}')
    print('PASS: shared document context: current document marked and not counted, current task left out, contact only with view right and of the owner tenant, stock planning of the items owner with rights, nothing for standalone records, own ambiguous number named, invisible types neither named nor followed')

    # The process list names the next step of each process: its open task due first, linked or naming a unique document
    # number of the process itself of a type the user may view, with the number of more; nothing for an ambiguous number.
    def next_steps(session):
        body = page(session, '/processes/process')
        steps = {}
        for row in re.findall(r'<tr[^>]*>.*?</tr>', body, re.S):
            process = re.search(r'/processes/process/(?:edit|view)/id/(\d+)"', row)
            cell = re.search(r'<td[^>]*dw-col-next-step[^>]*>(.*?)</td>', row, re.S)
            if process and cell: steps[int(process.group(1))] = re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', cell.group(1))).strip()
        return steps
    steps = next_steps(anna)
    check(steps.get(p1, '').startswith('Kunde zur Lieferung anrufen überfällig') and steps[p1].endswith('2 weitere Aufgaben') and steps.get(p2) == ''
          and steps.get(p3, '').startswith('Vorgangsaufgabe') and 'weitere' not in steps[p3] and p5 not in steps, f'Anna: next steps {steps}')
    steps = next_steps(otto)
    check(steps.get(p1) and steps[p1].startswith('Kunde zur Lieferung anrufen') and 'weitere' not in steps[p1], f'Otto: next steps of quotes only {steps}')
    steps = next_steps(fritz)
    check(steps.get(p5, '').startswith('Fremdaufgabe') and 'Vorgangsaufgabe' not in ' '.join(steps.values()), f'Fritz: next steps {steps}')
    print('PASS: process list: the next step of each process from its linked tasks and its own unique document numbers, per right and tenant')

    # The read-only view of a task: the fields of its edit page with nothing to write, its related information, documents
    # and messages; stored markup stays text. Tasks of another, a child tenant and deleted ones stay closed.
    viewed = int(sql("SELECT id FROM task WHERE title = 'Montage planen' AND clientid = 1"))
    body = page(anna, f'/tasks/task/view/id/{viewed}')
    form = re.search(r'<form id="[^"]*".*?</form>', body, re.S)
    fields = re.findall(r'<(?:input|textarea|select)\b[^>]*>', form.group(0)) if form else []
    writable = [field for field in fields if not re.search(r'type="hidden"|\sreadonly\b|\sdisabled\b', field)]
    check(form and len(fields) > 20 and writable == [], f'Task view: writable fields {writable[:3]}')
    check(re.search(r'<input[^>]*name="title"[^>]*value="Montage planen"', body) and re.search(r'<textarea[^>]*name="notes"[^>]*>\s*Notiz\nzweite Zeile</textarea>', body),
          'Task view: title and notes of the task')
    check(all(re.search(r'<label class="dw-label" for="[^"]*' + name + r'">Name 2</label>', body) for name in ['billingname2', 'shippingname2']), 'Task view: the second name lines have no label')
    check('xss-task-info' in body and "<img src=x onerror=alert('xss-task-info')>" not in body and 'id="positions"' not in body, 'Task view: stored markup or the old positions table')
    seen = context(body)
    check(seen and 'Auftrag Kühlzelle' in seen['_block'] and 'id="emailmessages"' in body and 'data-record-documents=' in body, f'Task view: related information, documents, messages {seen and list(seen)}')
    seen = context(page(login('pc-nora'), f'/tasks/task/view/id/{viewed}'))
    check(not seen or ('Auftrag Kühlzelle' not in seen['_block'] and '/contacts/contact/' not in seen['_block']), f'Task view: Nora sees documents or the contact {seen}')
    deleted = int(sql("SELECT id FROM task WHERE title = 'Gelöschte Aufgabe'"))
    for session, task_id, name in [(fritz, viewed, 'Fritz'), (kim, viewed, 'Kim'), (anna, deleted, 'Anna, deleted task'), (Session(), viewed, 'signed out')]:
        status, location, body = session.request('GET', f'/tasks/task/view/id/{task_id}')
        check(status in (302, 403, 404) and 'Montage planen' not in body and 'Gelöschte Aufgabe' not in body, f'Task view: {name} {status} {location}')
    print('PASS: task view: the fields of the edit page read-only with related information, documents and messages; tenants, rights and deleted tasks')

    check(records() == unchanged, 'Opening the pages changed records')

    # Tasks of a process (task.processid): the task shows its process, the form offers the open processes of its customer
    # in the tenant; a process of another tenant is neither offered, stored nor shown; without the process view no field.
    linked = int(sql("SELECT id FROM task WHERE title = 'Vorgangsaufgabe' AND clientid = 1"))
    wrong = int(sql("SELECT id FROM task WHERE title = 'Falsche Verknüpfung'"))
    body = page(anna, f'/tasks/task/edit/id/{linked}')
    check(re.search(r'data-document-context-process>[^<]*<a href="/processes/process/edit/id/' + str(p3) + '">Eigenständiger Vorgang</a>', body), 'Anna: the task links its process')
    select = re.search(r'<select[^>]*name="processid"[^>]*>(.*?)</select>', body, re.S)
    offered = [int(value) for value in re.findall(r'<option value="(\d+)"', select.group(1))] if select else []
    check(select and re.search(r'<option value="' + str(p3) + '" selected', select.group(1)) and offered[0] == 0 and sorted(offered[1:]) == sorted([p1, p2, p3]),
          f'Anna: processes offered {offered}')
    token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', body).group(1)
    save = lambda session, task, value, token: json.loads(session.request('POST', f'/tasks/task/edit/id/{task}', {'processid': str(value)}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': token})[2])
    linkof = lambda task: sql(f'SELECT IFNULL(processid, 0) FROM task WHERE id = {task}')
    check(save(anna, linked, p5, token).get('ok') is False and linkof(linked) == str(p3), 'Anna: a process of another tenant was stored')
    check(save(anna, linked, p1, token).get('ok') is True and linkof(linked) == str(p1), 'Anna: linking the task with process 1')
    check(save(anna, linked, 0, token).get('ok') is True and linkof(linked) == '0', 'Anna: removing the link')
    check(save(anna, linked, p3, token).get('ok') is True and linkof(linked) == str(p3), 'Anna: linking the task again')
    body = page(anna, f'/tasks/task/edit/id/{wrong}')
    check('data-document-context-process' not in body and f'<option value="{p5}"' not in body and 'Fremdvorgang' not in body, 'Anna: a link to a process of another tenant is shown')
    seen = context(page(fritz, f'/processes/process/edit/id/{p5}'))
    check('Falsche Verknüpfung' not in seen['_block'] and 'Fremde Verknüpfung' not in seen['_block'], 'Fritz: tasks of tenant 1 linked to his process')
    lena = login('pc-lena')
    task = int(sql("SELECT id FROM task WHERE title = 'Zahlungseingang prüfen' AND clientid = 1"))
    body = page(lena, f'/tasks/task/edit/id/{task}')
    check('name="processid"' not in body and 'data-document-context-process' not in body, 'Lena: the process field without the process view')
    lena_token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', body).group(1)
    save(lena, task, p1, lena_token)
    check(linkof(task) == '0', 'Lena: linked a task without the process view')
    # A task created from process 1 takes over its customer and documents and is linked to it; not for another tenant.
    body = page(anna, f'/processes/process/edit/id/{p1}')
    check(f'data-method="post" href="/tasks/task/add/processid/{p1}" data-process-task-add' in body, 'Anna: the process offers to create a task')
    count = lambda: int(sql('SELECT COUNT(*) FROM task'))
    before = count()
    status, location, _ = anna.request('GET', f'/tasks/task/add/processid/{p1}')
    check(status == 405 and count() == before, f'Anna: a task created by GET {status}')
    token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', body).group(1)
    status, location, _ = anna.request('POST', f'/tasks/task/add/processid/{p1}', {'_csrf': token})
    created = sql('SELECT CONCAT_WS(",", processid, contactid, quoteid, salesorderid, invoiceid, prepaymentinvoiceid, clientid, state) FROM task ORDER BY id DESC LIMIT 1')
    check(status == 302 and '/tasks/task/edit/id/' in location and count() == before + 1 and created == f'{p1},31001,41001,51001,71001,79999,1,100', f'Anna: task of process 1 {status} {location} {created}')
    seen = context(page(anna, f'/processes/process/edit/id/{p1}'))
    check(seen['tasks'][0] == 4, f'Anna: the new task of process 1 {seen["tasks"]}')
    for session, name in [(fritz, 'Fritz'), (login('pc-kim'), 'Kim'), (lena, 'Lena')]:
        source = page(session, '/tasks/task/index')
        token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', source).group(1)
        before = count()
        status, location, _ = session.request('POST', f'/tasks/task/add/processid/{p1}', {'_csrf': token})
        check(count() == before and '/tasks/task/edit/' not in (location or ''), f'{name}: created a task of process 1 {status} {location}')
    print('PASS: tasks of a process: linked optionally, offered and stored only within the tenant and with the process view, created from the process')

    def timed(path):
        values = []
        for _ in range(5):
            start = time.perf_counter()
            page(anna, path)
            values.append(time.perf_counter() - start)
        return statistics.median(values)
    times = {'edit case': timed(f'/processes/process/edit/id/{p1}'), 'edit independent': timed(f'/processes/process/edit/id/{p3}'), 'view case': timed(f'/processes/process/view/id/{p1}')}
    print('Times: ' + ', '.join(f'{name} {value * 1000:.0f} ms' for name, value in times.items()))
    log = php_log.read_text() if php_log.exists() else ''
    check('Fatal error' not in log and 'Uncaught' not in log and 'Document context' not in log, 'PHP errors: ' + log[-2000:])

    # Chromium: Anna's edit page in German and English at 1280 and 390 px; the way to the messages tab.
    spec = importlib.util.spec_from_file_location('context_browser', root / 'tests/site/accessibility-http.py')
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

    layout = []
    words = {'de_DE': ['Zusammenhang', 'Belege', 'Offene Aufgaben', 'Lieferschein 61002', 'storniert', 'Offene E-Mails im Vorgang', 'offene E-Mails: 1'],
             'en_US': ['Related', 'Documents', 'Open tasks', '61002', 'cancelled', 'Open emails in this case', 'open emails: 1']}
    for locale in ['de_DE', 'en_US']:
        for width in [1280, 390]:
            label = f'{locale} {width}'
            sign_in('pc-anna', locale)
            driver.emulate_viewport(width)
            driver.navigate(base + f'/processes/process/edit/id/{p1}')
            driver.wait('return !!window.jQuery && jQuery.active === 0', 15)
            js("window.__errors = []; window.addEventListener('error', function (e) { window.__errors.push(String(e.message)); });")
            state = js("var d = document.querySelector('[data-document-context]'); return d ? {open: d.open, text: d.innerText, overflow: document.documentElement.scrollWidth - window.innerWidth,"
                       " notes: document.querySelector('#tabOverview [name=notes], #taboverview [name=notes]') ? 1 : 0, first: document.querySelector('#taboverview .dw-document-context') ? 1 : 0} : null")
            check(state and state['open'] and state['notes'] == 1 and state['first'] == 1, f'{label}: block or notes field missing: {state}')
            check(state['overflow'] <= 0, f'{label}: horizontal overflow {state["overflow"]}')
            check(all(word.lower() in state['text'].lower() for word in words[locale]), f'{label}: texts {state["text"][:400]}')
            # Every section stays inside the block, also at 390 px where the block is narrower than 280 px.
            sections = js("var b = document.querySelector('[data-document-context]').getBoundingClientRect(); return Array.from(document.querySelectorAll('.dw-document-context__section'))"
                          ".filter(function (s) { return s.offsetWidth > 0; }).map(function (s) { var r = s.getBoundingClientRect(); return [s.getAttribute('data-document-context-section'), Math.round(r.left - b.left), Math.round(b.right - r.right)]; })")
            check(sections and all(left >= 0 and right >= 0 for _, left, right in sections), f'{label}: sections leave the block {sections}')
            # Each entry of the open emails in the case stays on the page with its link, rank and count.
            entries = js("return Array.from(document.querySelectorAll('[data-document-context-section=casematters] li')).map(function (li) { var r = li.getBoundingClientRect(), b = li.closest('[data-document-context]').getBoundingClientRect();"
                         " return {inside: r.left >= 0 && r.right <= window.innerWidth, badge: !!li.querySelector('.dw-badge'), link: !!li.querySelector('a[href]'), item: [Math.round(r.left), Math.round(r.right)], block: [Math.round(b.left), Math.round(b.right)]}; })")
            layout.append((label, entries))
            shot(f'context-{locale}-{width}')
            # The sending leads to the messages tab, which loads the history of the process.
            js("document.querySelector('[data-document-context-section=messages] a[data-contact-overview-tab]').click()")
            driver.wait("var p = document.getElementById('tabmessages'); return !!p && p.classList.contains('is-active') && document.getElementById('emailmessages').innerText.indexOf('Ihr Projekt Kühlzelle') >= 0", 15)
            check(js('return window.__errors') == [], f'{label}: window errors {js("return window.__errors")}')
            if width == 1280:
                shot(f'messages-{locale}-{width}')
            # The shipping tab shows the derived delivery progress above the shipping address.
            js("document.querySelector('a[href=\"#tabshipping\"]').click()")
            driver.wait("var p = document.getElementById('tabshipping'); return !!p && p.classList.contains('is-active')", 10)
            state = js("var s = document.querySelector('#tabshipping [data-delivery-progress-shipping]'); return s ? {text: s.innerText, shown: s.offsetHeight > 0, overflow: document.documentElement.scrollWidth - window.innerWidth} : null")
            check(state and state['shown'] and '51001' in state['text'] and state['overflow'] <= 0, f'{label}: delivery progress in the shipping tab {state}')
            shot(f'shipping-{locale}-{width}')
            # The process list with its next step, and a task of a process with its process.
            driver.navigate(base + '/processes/process')
            driver.wait('return !!window.jQuery && jQuery.active === 0 && !!document.querySelector(".dw-col-next-step")', 15)
            state = js("return {text: Array.from(document.querySelectorAll('td.dw-col-next-step')).map(function (c) { return c.innerText; }).join('|'), overflow: document.documentElement.scrollWidth - window.innerWidth}")
            check('Kunde zur Lieferung anrufen' in state['text'] and 'Vorgangsaufgabe' in state['text'] and state['overflow'] <= 0, f'{label}: process list {state}')
            shot(f'list-{locale}-{width}')
            driver.navigate(base + f'/tasks/task/edit/id/{linked}')
            driver.wait('return !!window.jQuery && jQuery.active === 0', 15)
            js("window.__errors = []; window.addEventListener('error', function (e) { window.__errors.push(String(e.message)); });")
            state = js("var s = document.querySelector('[name=processid]'); return {value: s ? s.value : null, link: !!document.querySelector('[data-document-context-process] a'), overflow: document.documentElement.scrollWidth - window.innerWidth}")
            check(state['value'] == str(p3) and state['link'] and state['overflow'] <= 0 and js('return window.__errors') == [], f'{label}: task of a process {state}')
            shot(f'task-{locale}-{width}')
            # Documents and tasks name the open emails of their case with the rank in the page's language.
            chips = {'de_DE': ['Fällig', 'Antwort nötig'], 'en_US': ['Due', 'Reply needed']}[locale]
            for path, expected in [(f'/sales/quote/view/id/{quote}', ['Projekt Kühlzelle', chips[0]]), (f'/tasks/task/edit/id/{viewed}', ['41001', chips[1]])]:
                driver.navigate(base + path)
                driver.wait('return !!window.jQuery && jQuery.active === 0', 15)
                text = js("var s = document.querySelector('[data-document-context-section=casematters]'); return s ? s.textContent.replace(/\\s+/g, ' ') : ''")
                check(all(word in text for word in expected) and js('return document.documentElement.scrollWidth - window.innerWidth') <= 0, f'{label}: open emails in the case on {path}: {text}')
    print(f'Open emails in the case per language and width: {layout}')
    check(all(entries and all(entry['inside'] and entry['badge'] and entry['link'] for entry in entries) for _, entries in layout), f'Open emails in the case leave the page: {layout}')
    # The read-only task view on desktop and phone: no error, no overflow, the messages loaded, nothing written or locked.
    before = sql('SELECT COUNT(*), MAX(modified), SUM(locked) FROM task')
    for width in [1280, 390]:
        sign_in('pc-anna', 'de_DE')
        driver.emulate_viewport(width)
        driver.navigate(base + f'/tasks/task/view/id/{viewed}')
        driver.wait('return !!window.jQuery && jQuery.active === 0', 15)
        js("window.__errors = []; window.addEventListener('error', function (e) { window.__errors.push(String(e.message)); });")
        driver.wait("return document.getElementById('emailmessages').getAttribute('aria-busy') !== 'true' && jQuery.active === 0", 15)
        state = js("var t = document.querySelector('[name=title]'); return {title: t ? t.value : null, readonly: t ? t.readOnly : null, context: !!document.querySelector('[data-document-context]'),"
                   " overflow: document.documentElement.scrollWidth - window.innerWidth}")
        check(state['title'] == 'Montage planen' and state['readonly'] and state['context'] and state['overflow'] <= 0 and js('return window.__errors') == [], f'Task view {width}: {state}')
        check('Angebot 41001' in js("var s = document.querySelector('[data-document-context-section=casematters]'); return s ? s.textContent : ''"), f'Task view {width}: open emails in the case')
        shot(f'task-view-de_DE-{width}')
    check(sql('SELECT COUNT(*), MAX(modified), SUM(locked) FROM task') == before, 'Task view: viewing changed or locked tasks')
    # The stock section with two items on desktop and phone: an item short of stock with its reservations (no negative free
    # quantity) and one with only a receipt (nothing reserved); the entries name their item.
    second = int(sql("SELECT id FROM stockplanning WHERE comment = 'Zweiter Artikel'"))
    sql(f'UPDATE stockplanning SET deleted = 0 WHERE id = {second}')
    try:
        for width in [1280, 390]:
            sign_in('pc-anna', 'de_DE')
            driver.emulate_viewport(width)
            driver.navigate(base + f'/processes/process/edit/id/{p1}')
            driver.wait('return !!window.jQuery && jQuery.active === 0', 15)
            js("window.__errors = []; window.addEventListener('error', function (e) { window.__errors.push(String(e.message)); });")
            state = js("var s = document.querySelector('[data-document-context-section=stock]'); return s ? {items: Array.from(s.querySelectorAll('[data-stock-item]')).map(function (i) { return i.innerText.replace(/\\s+/g, ' ').trim(); }),"
                       " entries: Array.from(s.querySelectorAll('[data-stock-type]')).map(function (i) { return i.innerText.replace(/\\s+/g, ' ').trim(); }), overflow: document.documentElement.scrollWidth - window.innerWidth} : null")
            check(state and len(state['items']) == 2 and len(state['entries']) == 4 and state['overflow'] <= 0 and js('return window.__errors') == [], f'Stock with two items {width}: {state}')
            short, receipt_only = sorted(state['items'])
            check(short.startswith('KV-100 Verdampfer Fehlmenge 6') and 'reserviert 10' in short and 'frei' not in short, f'Stock {width}: item short of stock {short}')
            check(receipt_only.startswith('KV-200 Kondensator') and 'Bestand 20 · frei 20 · Zulauf bestätigt 4' in receipt_only and 'reserviert' not in receipt_only and 'Fehlmenge' not in receipt_only, f'Stock {width}: item with a receipt only {receipt_only}')
            check(all(entry.split(' ')[0] in ('Reservierung', 'Zulauf') and ('KV-100 Verdampfer' in entry or 'KV-200 Kondensator' in entry) for entry in state['entries']), f'Stock {width}: entries name their item {state["entries"]}')
            shot(f'stock-items-de_DE-{width}')
    finally:
        sql(f'UPDATE stockplanning SET deleted = 1 WHERE id = {second}')
    if os.environ.get('DEWAWI_PROCESS_CONTEXT_SCREENSHOTS'):
        shutil.copytree(shots, os.environ['DEWAWI_PROCESS_CONTEXT_SCREENSHOTS'], dirs_exist_ok=True)
    log = php_log.read_text() if php_log.exists() else ''
    check('Fatal error' not in log and 'Uncaught' not in log and 'Document context' not in log, 'PHP errors: ' + log[-2000:])
    print(f'PASS: {checks} checks of the process context through the real application (chain, permissions, tenants, DE/EN, 1280/390 px)')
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
