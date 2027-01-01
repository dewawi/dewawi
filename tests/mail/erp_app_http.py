#!/usr/bin/env python3
"""E2 through the regular application: isolated Apache, PHP and MariaDB with the real index.php, Bootstrap, plugin chain
(ACL, CSRF), the real mail, quote, contact, task, process and shop inquiry pages and their tabs, driven by Chromium
(chromedriver) in German and English at 1280 and 390 px. Synthetic data only; nothing leaves the loopback. The Apache
access log is the network record: one click on a messages tab must load the history once. Screenshots are kept with
DEWAWI_MAIL_SCREENSHOTS=<directory>."""
import base64
import grp
import hashlib
import http.client
import signal
import urllib.error
import urllib.parse
import importlib.util
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
import time
from datetime import datetime
from zoneinfo import ZoneInfo
from urllib.parse import urlencode

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
apache = shutil.which('apache2')
if not apache or not shutil.which('chromedriver'):
    raise SystemExit('Apache and chromedriver are required for this test')
PASSWORD = 'isolated-mail-erp-test-only'
DATABASE = 'dewawi_mail_erp_test'
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-mail-erp-'))
database = server = driver = smtp = None
try:
    init = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    if init.returncode:
        raise SystemExit(init.stdout)
    sock = str(work / 'mysql.sock')
    (work / 'dbtmp').mkdir()
    database = subprocess.Popen(['mariadbd', '--no-defaults', '--user=root', '--datadir=' + str(work / 'data'), '--socket=' + sock, '--skip-networking', '--tmpdir=' + str(work / 'dbtmp'),
                                 '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'],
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
        result = subprocess.run(['php'], input=script, capture_output=True, text=True, timeout=120)
        if result.returncode:
            raise RuntimeError(result.stdout + result.stderr)
        return json.loads(result.stdout or 'null')

    # Tenant 1: Anna (2001) handles the shared mailbox "Info" and owns a personal one; Lea (2002) reads "Info" and may
    # only view quotes; Otto (2003) sees contacts and quotes without any mailbox; the administrator (2004) has no
    # membership; Fritz (2005) works in tenant 2. Contact 31001 with contact person Max, quote 41123 (numbered, read
    # view) with a sending record and 30 older assigned messages, task 4101 and shop inquiry 4201 without a customer.
    hashed = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', PASSWORD], check=True, capture_output=True, text=True).stdout
    seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$db->query("SET SESSION sql_mode = ''");
foreach (['permission', 'user'] as $table) $db->query('DELETE FROM ' . $table);
$db->query("INSERT INTO client (id, parentid, company, deleted) VALUES (2, 0, 'Zweiter Mandant', 0)");
$db->query("INSERT INTO config (id, timezone, language, clientid) VALUES (2, 'Europe/Berlin', 'de_DE', 2)");
// Regular rights as the user administration grants them: no separate shop inquiry entry (contacts/contact covers it).
$editor = ['default' => ['index' => ['view']], 'contacts' => ['contact' => ['view', 'add', 'edit']], 'sales' => ['quote' => ['view', 'edit']], 'processes' => ['process' => ['view', 'edit']]];
$viewer = ['default' => ['index' => ['view']], 'contacts' => ['contact' => ['view']], 'sales' => ['quote' => ['view']]];
// Berta (2006) and Paul (2007) join "Info" for the messages sent from the editor: Berta edits, Paul may only send.
foreach ([2001 => ['anna', 1, 0, $editor], 2002 => ['lea', 1, 0, $viewer], 2003 => ['otto', 1, 0, $viewer], 2004 => ['admin', 1, 1, $editor], 2005 => ['fritz', 2, 0, $editor],
	2006 => ['berta', 1, 0, $editor], 2007 => ['paul', 1, 0, $editor]] as $id => [$name, $client, $admin, $rights]) {
	$row('user', ['id' => $id, 'username' => 'mail-' . $name, 'password' => HASH, 'name' => ucfirst($name) . ' Test', 'email' => $name . '@firma.test', 'admin' => $admin, 'clientid' => $client, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0] + array_map('json_encode', $rights));
}
$db->query("UPDATE increment SET contactid = 31100 WHERE clientid = 1");
$row('contact', ['id' => 3001, 'contactid' => 31001, 'catid' => 0, 'name1' => 'Kälte & Söhne GmbH', 'clientid' => 1, 'deleted' => 0]);
$row('address', ['parentid' => 3001, 'module' => 'contacts', 'controller' => 'contact', 'type' => 'billing', 'city' => 'Kassel', 'clientid' => 1, 'deleted' => 0]);
$row('contactperson', ['id' => 3011, 'parentid' => 3001, 'module' => 'contacts', 'controller' => 'contact', 'firstname' => 'Max', 'lastname' => 'Mustermann', 'clientid' => 1, 'deleted' => 0]);
$row('email', ['module' => 'contacts', 'controller' => 'contactperson', 'parentid' => 3011, 'email' => 'max@kaelte.test', 'password' => 'fixture', 'clientid' => 1, 'deleted' => 0]);
// The same service address at two companies: never chosen automatically.
foreach ([3002 => [31002, 'Frost AG', 'Fulda'], 3003 => [31003, 'Eis GmbH', 'Erfurt']] as $id => [$number, $name, $city]) {
	$row('contact', ['id' => $id, 'contactid' => $number, 'catid' => 0, 'name1' => $name, 'clientid' => 1, 'deleted' => 0]);
	$row('address', ['parentid' => $id, 'module' => 'contacts', 'controller' => 'contact', 'type' => 'billing', 'city' => $city, 'clientid' => 1, 'deleted' => 0]);
	$row('email', ['module' => 'contacts', 'controller' => 'contact', 'parentid' => $id, 'email' => 'service@doppelt.test', 'password' => 'fixture', 'clientid' => 1, 'deleted' => 0]);
}
$quote = ['quoteid' => 41123, 'contactid' => 31001, 'title' => 'Kühlzelle', 'billingname1' => 'Kälte & Söhne GmbH', 'quotedate' => '2026-12-01', 'state' => 105, 'clientid' => 1, 'deleted' => 0];
// References: 4001 carries the number of 4002 as its reference, 4002 a project code; 4003 is a saved draft without number.
$row('quote', ['id' => 4001, 'reference' => '41124'] + $quote);
$row('quote', ['id' => 4002, 'quoteid' => 41124, 'title' => 'Tiefkühlraum', 'reference' => 'KH-2026-77'] + $quote);
$row('quote', ['id' => 4003, 'quoteid' => 0, 'title' => 'Entwurf Kühlregal', 'state' => 100, 'quotedate' => null] + $quote);
$row('quote', ['id' => 4091, 'quoteid' => 41123, 'title' => 'Fremdes Angebot', 'billingname1' => 'Fremd', 'clientid' => 2] + $quote);
$row('task', ['id' => 4101, 'contactid' => 0, 'title' => 'Rückruf Kühlraum', 'taskdate' => '2026-12-08', 'clientid' => 1, 'deleted' => 0]);
$row('process', ['id' => 4301, 'title' => 'Projekt Kühlhaus', 'contactid' => 0, 'clientid' => 1, 'deleted' => 0]);
$row('shopinquirydata', ['id' => 4201, 'formid' => 1, 'shopid' => 1, 'token' => 'erp-flow', 'data' => '{}', 'status' => 'new', 'contactid' => 0, 'quoteid' => 0, 'clientid' => 1, 'created' => '2026-12-09 10:00:00', 'deleted' => 0]);
// Sending records of both quotes and the shop inquiry's notification, which stays in the inquiry's own list.
foreach ([[8001, 4001, 'Ihr Angebot 41123', '2026-12-01 09:00:00', 'sales', 'quote'], [8002, 4002, 'Ihr Angebot 41124', '2026-12-02 09:00:00', 'sales', 'quote'],
	[8003, 4201, 'Ihre Shop-Anfrage', '2026-12-09 10:01:00', 'shops', 'inquiry']] as [$id, $document, $subject, $sent, $module, $controller]) {
	$row('emailmessage', ['id' => $id, 'contactid' => $module === 'sales' ? 3001 : 0, 'documentid' => $document, 'module' => $module, 'controller' => $controller, 'sender' => 'info@firma.test', 'recipient' => 'max@kaelte.test',
		'subject' => $subject, 'body' => 'Anbei', 'clientid' => 1, 'messagesent' => $sent, 'messagesentby' => 2001, 'response' => 'sent', 'deliverystatus' => 'accepted', 'deleted' => 0]);
}
$box = static function (array $values) use ($db, $now): int { $db->insert('mailbox', $values + ['created' => $now]); return (int)$db->lastInsertId(); };
$info = $box(['clientid' => 1, 'name' => 'Info', 'address' => 'info@firma.test', 'type' => 'shared']);
$own = $box(['clientid' => 1, 'name' => 'Anna privat', 'address' => 'anna@firma.test', 'type' => 'personal', 'owneruserid' => 2001]);
$foreign = $box(['clientid' => 2, 'name' => 'Info Zwei', 'address' => 'info@zwei.test', 'type' => 'shared']);
foreach ([[1, $info, 2001, 1], [1, $own, 2001, 0], [1, $info, 2002, 0], [2, $foreign, 2005, 1]] as [$client, $mailbox, $user, $canWork]) {
	$db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $mailbox, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
}
$n = 0;
$add = static function (int $mailbox, string $subject, string $received, array $values = []) use ($db, $now, &$n): int {
	$n++;
	$db->insert('mailmessage', $values + ['clientid' => 1, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'erpflow' . $n), 'source' => 'import', 'folder' => 'INBOX', 'subject' => $subject,
		'fromname' => 'Max Mustermann', 'fromaddress' => 'max@kaelte.test', 'recipients' => json_encode([['name' => '', 'address' => 'info@firma.test']]), 'bodytext' => 'Guten Tag, ' . $subject,
		'searchtext' => $subject . ' Guten Tag', 'receivedutc' => $received, 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/erpflow/' . $n, 'rawsize' => 1,
		'rawsha256' => str_repeat('a', 64), 'created' => $now]);
	return (int)$db->lastInsertId();
};
$at = static fn(string $day, int $minutes) => gmdate('Y-m-d H:i:s', strtotime($day . ' UTC') + $minutes * 60);
// 30 earlier messages assigned to quote 41123: two history pages; the oldest has an emoji and HTML in its subject.
for ($i = 0; $i < 30; $i++) {
	$id = $add($info, 'Frühere Abstimmung ' . $i . ($i ? '' : ' – Kälte 😀 <b>fett</b>'), $at('2026-11-01 08:00:00', $i * 60));
	$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $id, 'targettype' => 'quote', 'targetclientid' => 1, 'targetid' => 4001, 'created' => $now, 'createdby' => 2001]);
}
// One request per browser run, each on page 2 of the search "Kühlzelle" across all inboxes (50 newer hits on page 1),
// plus a message to assign from the quote, from the task and from the inquiry.
$runs = [];
foreach (['de_DE', 'en_US'] as $l => $locale) foreach ([1280, 390] as $w => $width) {
	$k = $l * 2 + $w;
	$runs[$locale . $width] = ['request' => $add($info, 'Rückfrage zu Angebot 41123 Kühlzelle (' . $locale . ' ' . $width . ')', $at('2026-12-10 08:00:00', $k)),
		'extra' => $add($info, 'Nachtrag Maße ' . $locale . ' ' . $width, $at('2026-12-09 08:00:00', $k)),
		// Assigned to the company and its contact person, to the draft, and sent to two unknown recipients.
		'contact' => $add($info, 'Kontaktfrage ' . $locale . ' ' . $width, $at('2026-12-08 08:00:00', $k)),
		'draft' => $add($info, 'Entwurfsfrage ' . $locale . ' ' . $width, $at('2026-12-07 08:00:00', $k)),
		'two' => $add($info, 'Angebot an zwei Empfänger ' . $locale . ' ' . $width, $at('2026-12-06 08:00:00', $k), ['fromname' => 'Info', 'fromaddress' => 'info@firma.test',
			'recipients' => json_encode([['name' => '', 'address' => 'erste-' . $k . '@empfang.test'], ['name' => 'Zora Zweite', 'address' => 'zweite-' . $k . '@empfang.test']])])];
	foreach ([['contact', 3001], ['contactperson', 3011]] as [$type, $target]) $db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $runs[$locale . $width]['contact'], 'targettype' => $type, 'targetclientid' => 1, 'targetid' => $target, 'created' => $now, 'createdby' => 2001]);
	$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $runs[$locale . $width]['draft'], 'targettype' => 'quote', 'targetclientid' => 1, 'targetid' => 4003, 'created' => $now, 'createdby' => 2001]);
}
for ($i = 0; $i < 50; $i++) $add($info, 'Kühlzelle Rundschreiben ' . $i, $at('2026-12-12 08:00:00', $i));
$personal = $add($own, 'Privat: Angebot 41123', $at('2026-12-11 08:00:00', 0));
$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $personal, 'targettype' => 'quote', 'targetclientid' => 1, 'targetid' => 4001, 'created' => $now, 'createdby' => 2001]);
$ambiguous = $add($info, 'Wartungsvertrag', $at('2026-12-11 09:00:00', 0), ['fromname' => 'Service', 'fromaddress' => 'service@doppelt.test']);
$unknown = $add($info, 'Anfrage Kühlraum', $at('2026-12-11 10:00:00', 0), ['fromname' => 'Nora Neu', 'fromaddress' => 'nora@neu.test']);
$call = $add($info, 'Bitte um Rückruf', $at('2026-12-11 11:00:00', 0), ['fromname' => '', 'fromaddress' => 'anonym@extern.test']);
$shop = $add($info, 'Frage zur Shop-Anfrage', $at('2026-12-11 12:00:00', 0), ['fromname' => '', 'fromaddress' => 'kunde@shop.test']);
$revoked = $add($info, 'Angebot 41124 Rückfrage', $at('2026-12-11 13:00:00', 0));
// For the replies from the editor: a shop question without any assignment, the folder Sent of "Info" (not shared yet).
$delivery = $add($info, 'Frage zur Lieferzeit', $at('2026-12-11 14:00:00', 0), ['fromname' => '', 'fromaddress' => 'kunde@shop.test']);
$row('mailfolder', ['clientid' => 1, 'mailboxid' => $info, 'name' => 'Sent', 'role' => 'sent', 'specialuse' => 1, 'syncenabled' => 0]);
$db->insert('mailmessage', ['clientid' => 2, 'mailboxid' => $foreign, 'sourcekey' => hash('sha256', 'erpflow-foreign'), 'source' => 'import', 'folder' => 'INBOX', 'subject' => 'Fremde Rückfrage zu Angebot 41123',
	'fromname' => 'Max Mustermann', 'fromaddress' => 'max@kaelte.test', 'recipients' => '[]', 'bodytext' => 'Fremd', 'searchtext' => 'Fremd', 'receivedutc' => $now, 'seenatimport' => 0,
	'parsestatus' => 'complete', 'rawpath' => 'files/mail/erpflow/foreign', 'rawsize' => 1, 'rawsha256' => str_repeat('b', 64), 'created' => $now]);
// Child tenant 3 of tenant 1: it shares the contacts and items of tenant 1 and keeps its own quotes, tasks, mailboxes
// and documents. Kim (2008) works in its mailbox "Kind Info" and manages its documents; Karl (2009) has neither.
$db->query("INSERT INTO client (id, parentid, company, deleted) VALUES (3, 1, 'Kindmandant', 0)");
$db->query("INSERT INTO config (id, timezone, language, clientid) VALUES (3, 'Europe/Berlin', 'de_DE', 3)");
$child = ['contacts' => ['contact' => ['view']], 'items' => ['item' => ['view']], 'sales' => ['quote' => ['view']]];
foreach ([2008 => ['kim', ['index' => ['view'], 'documents' => ['view', 'edit']]], 2009 => ['karl', ['index' => ['view']]]] as $id => [$name, $default]) {
	$row('user', ['id' => $id, 'username' => 'mail-' . $name, 'password' => HASH, 'name' => ucfirst($name) . ' Kind', 'email' => $name . '@kind.test', 'admin' => 0, 'clientid' => 3, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => 3, 'deleted' => 0] + array_map('json_encode', ['default' => $default] + $child));
}
$row('item', ['id' => 5001, 'sku' => 'DEMO-40-B', 'title' => 'Kühlaggregat K40', 'clientid' => 1, 'deleted' => 0]);
$row('quote', ['id' => 4302, 'quoteid' => 51001, 'title' => 'Kindangebot', 'clientid' => 3] + $quote);
$row('task', ['id' => 4102, 'contactid' => 31001, 'title' => 'Kindaufgabe', 'taskdate' => '2026-12-08', 'clientid' => 3, 'deleted' => 0]);
$kidbox = $box(['clientid' => 3, 'name' => 'Kind Info', 'address' => 'info@kind.test', 'type' => 'shared']);
$db->insert('mailboxuser', ['clientid' => 3, 'mailboxid' => $kidbox, 'userid' => 2008, 'canwork' => 1, 'created' => $now]);
$kid = [];
foreach ([['contact', 1, 3001, 'Kindnachricht Kontakt'], ['quote', 3, 4302, 'Kindnachricht Angebot'], ['task', 3, 4102, 'Kindnachricht Aufgabe']] as [$type, $owner, $target, $subject]) {
	$kid[$type] = $add($kidbox, $subject, $at('2026-12-11 15:00:00', count($kid)), ['clientid' => 3]);
	$db->insert('mailmessagelink', ['clientid' => 3, 'mailmessageid' => $kid[$type], 'targettype' => $type, 'targetclientid' => $owner, 'targetid' => $target, 'created' => $now, 'createdby' => 2008]);
}
foreach ([[1, 'Elternhandbuch'], [3, 'Kindhandbuch']] as [$client, $title]) {
	$document = $row('librarydocument', ['clientid' => $client, 'title' => $title, 'created' => $now, 'createdby' => 2001]);
	$db->insert('librarycontent', ['clientid' => $client, 'sha256' => hash('sha256', $title), 'size' => 1, 'contenttype' => 'application/pdf', 'created' => $now]);
	$row('libraryversion', ['clientid' => $client, 'knowledgeid' => $document, 'filename' => $title . '.pdf', 'contenttype' => 'application/pdf', 'size' => 1, 'sha256' => hash('sha256', $title), 'created' => $now, 'createdby' => 2001]);
}
echo json_encode(['runs' => $runs, 'personal' => $personal, 'ambiguous' => $ambiguous, 'unknown' => $unknown, 'call' => $call, 'shop' => $shop, 'revoked' => $revoked, 'info' => $info,
	'delivery' => $delivery, 'older' => (int)$db->fetchOne("SELECT id FROM mailmessage WHERE subject = 'Frühere Abstimmung 5'"), 'kid' => $kid]);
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
    def free_port():
        with socket.socket() as port_socket:
            port_socket.bind(('127.0.0.1', 0))
            return port_socket.getsockname()[1]
    port = free_port()
    # Synthetic SMTP submission for the messages sent from the editor (tests/mail/smtp_server.py: loopback, implicit TLS
    # with a certificate of the test CA, nothing relayed); the installation's mail settings allow only this port.
    sys.path.insert(0, str(root / 'tests/mail'))
    from imap_server import make_pki
    make_pki(work / 'pki')
    smtp_port, smtp_control = free_port(), free_port()
    smtp_account = {'user': 'info-smtp@mail.test', 'password': 'Sm tp ' + secrets.token_hex(8)}
    (work / 'smtp.json').write_text(json.dumps({'control': smtp_control, 'port': smtp_port, 'pki': str(work / 'pki'), 'ready': str(work / 'smtp.ready'),
                                                'accounts': {smtp_account['user']: hashlib.sha256(smtp_account['password'].encode()).hexdigest()}}))
    smtp = subprocess.Popen([sys.executable, '-I', str(root / 'tests/mail/smtp_server.py'), str(work / 'smtp.json')])
    for _ in range(100):
        if (work / 'smtp.ready').exists() or smtp.poll() is not None:
            break
        time.sleep(0.05)
    check((work / 'smtp.ready').exists(), 'Synthetic SMTP server did not start')
    (site / 'configs/mail.ini').write_text(f'[network]\nallow[] = 127.0.0.0/8\nsmtpports[] = {smtp_port}\n[tls]\ncafile = {work}/pki/ca.pem\n')

    def smtp_state(op='state'):
        with socket.create_connection(('127.0.0.1', smtp_control), timeout=10) as connection:
            connection.sendall((json.dumps({'op': op}) + '\n').encode())
            return json.loads(connection.makefile().readline())
    modules = Path('/usr/lib/apache2/modules')
    php_log = work / 'php.log'
    access_log = work / 'access.log'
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
LogFormat "%m %U%q %>s" plain
CustomLog "{access_log}" plain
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
    base = f'http://localhost:{port}'

    # Labels from the language files, so German and English are checked against the shipped texts.
    labels = php(r"""
$out = [];
foreach (['de_DE', 'en_US'] as $locale) {
	$t = (include 'ROOT/languages/' . $locale . '/mail/common.php') + (include 'ROOT/languages/' . $locale . '/contacts/common.php') + (include 'ROOT/languages/' . $locale . '/default/messages.php');
	$quote = $t['MAIL_LINK_TYPE_QUOTE'] . ' 41123';
	$out[$locale] = ['both' => sprintf($t['MAIL_LINK_ASSIGN_BOTH'], $quote, 'Max Mustermann'), 'back' => sprintf($t['MAIL_BACK_ORIGIN'], $quote), 'via' => $t['CONTACTS_HISTORY_VIA'],
		'removed' => $t['MAIL_NOTICE_LINK_REMOVED'], 'none' => $t['CONTACTS_HISTORY_NONE'], 'created' => $t['MAIL_NOTICE_CONTACT_CREATED'], 'ambiguous' => $t['MAIL_LINK_AMBIGUOUS'],
		'failed' => $t['MESSAGES_EMAIL_HISTORY_FAILED'], 'replace' => $t['MAIL_LINK_REPLACE'], 'denied' => $t['MAIL_LINK_DENIED'], 'added' => $t['MAIL_NOTICE_LINK_ADDED'],
		'access' => $t['MESSAGES_ACCESS_DENIED'], 'quote' => $t['MAIL_LINK_TYPE_QUOTE'], 'reference' => $t['MAIL_LINK_REFERENCE'], 'page' => $t['CONTACTS_HISTORY_PAGE'], 'found' => $t['CONTACTS_HISTORY_NONE_FOUND'],
		'person' => $t['MAIL_LINK_CREATE_PERSON'], 'personsubmit' => $t['MAIL_LINK_PERSON_SUBMIT'], 'personcreated' => $t['MAIL_NOTICE_PERSON_CREATED'], 'cancel' => $t['MAIL_CANCEL'],
		'draftback' => sprintf($t['MAIL_BACK_ORIGIN'], $t['MAIL_LINK_TYPE_QUOTE']), 'inquiry' => $t['MAIL_LINK_TYPE_INQUIRY'] . ' 4201',
		'inquiryback' => sprintf($t['MAIL_BACK_ORIGIN'], $t['MAIL_LINK_TYPE_INQUIRY'] . ' 4201'), 'contactback' => sprintf($t['MAIL_BACK_ORIGIN'], $t['MAIL_LINK_TYPE_CONTACT'] . ' 31001'),
		'reply' => $t['MAIL_COMPOSE_REPLY'], 'accepted' => $t['MAIL_SEND_STATE_ACCEPTED'], 'drafts' => $t['MAIL_DRAFTS']];
}
echo json_encode($out);
""".replace('ROOT', str(root)))

    def links(message):
        return set((kind, int(target)) for kind, target in (line.split('\t') for line in sql(f'SELECT targettype, targetid FROM mailmessagelink WHERE mailmessageid = {int(message)}').splitlines()))

    # Records the pages must never change: quotes, positions, sending records, task, process and inquiry.
    def records():
        return sql('SELECT id, quoteid, contactid, title, state, notes, modified FROM quote ORDER BY id; SELECT COUNT(*) FROM quotepos; '
                   'SELECT id, subject, messagesent, response, deliverystatus, deleted FROM emailmessage ORDER BY id; SELECT id, title, contactid, modified FROM task; '
                   'SELECT id, title, contactid, modified FROM process; SELECT id, contactid, quoteid, status FROM shopinquirydata')

    def access():
        return access_log.read_text().splitlines() if access_log.exists() else []

    class Session:
        def __init__(self):
            self.cookies = {}
            self.csrf = None

        def request(self, method, path, fields=None, headers=None):
            sent = {'Host': 'localhost', **(headers or {})}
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
                    key, _, content = value.partition(';')[0].partition('=')
                    if content in ('', 'deleted'):
                        self.cookies.pop(key, None)
                    else:
                        self.cookies[key] = content
            token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', payload)
            if token:
                self.csrf = token.group(1)
            return response.status, response.getheader('Location') or '', payload

        def history(self, fields):
            return self.request('POST', '/contacts/email/index/contactid/0', fields, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': self.csrf})

    def login(username):
        session = Session()
        _, _, page = session.request('GET', '/users/user/login')
        token = re.search(r'name="_csrf" value="([a-f0-9]{64})"', page)
        status, location, page = session.request('POST', '/users/user/login', {'username': username, 'password': PASSWORD, 'stayLoggedIn': '0', '_csrf': token.group(1) if token else ''})
        check(status == 302 and '/users/user/login' not in location, f'Login failed for {username}: {status} {location} ' + ' '.join(re.findall(r'class="dw-alert[^"]*"[^>]*>(.*?)</', page, re.S)))
        session.request('GET', '/mail')
        return session

    # HTTP through the real routes: the other tenant reaches neither the quote, its history nor the messages; the history
    # endpoint of the quote is the same for every user, filtered by mailbox access and personal ownership.
    quote = {'documentid': 4001, 'module': 'sales', 'controller': 'quote'}
    request_de = seed['runs']['de_DE1280']['request']
    fritz = login('mail-fritz')
    status, location, page = fritz.request('GET', '/sales/quote/view/id/4001')
    check(status != 200 or 'Kühlzelle' not in page, f'Other tenant opened the quote: {status} {location}')
    check('Rückfrage zu Angebot 41123' not in fritz.history(quote)[2], 'Other tenant read the quote history')
    check(fritz.request('GET', f'/mail/index/message/id/{request_de}')[0] in (403, 404), 'Other tenant opened a message of tenant 1')
    otto = login('mail-otto')
    status, _, page = otto.history(quote)
    check(status == 200 and 'Ihr Angebot 41123' in page and 'Frühere Abstimmung' not in page, 'Without a mailbox the quote history shows only the sending record')
    check(otto.request('GET', f'/mail/index/message/id/{request_de}')[0] in (302, 403, 404), 'User without a mailbox opened a message')
    admin = login('mail-admin')
    page = admin.history(quote)[2]
    check('Ihr Angebot 41123' in page and 'Frühere Abstimmung' not in page and 'Privat' not in page, 'Administrator without membership sees mailbox messages')

    # The child tenant through the real plugin chain, where contacts and items requests run with the parent as tenant:
    # its users keep their own mail in the histories of the shared contact, their quote and their task, and their own
    # documents in the menu of contact and item pages; nobody sees another tenant's messages or documents, and a session
    # switched to another tenant reaches neither mail nor documents.
    kid_contact = {'contactid': 3001}
    kid_quote = {'documentid': 4302, 'module': 'sales', 'controller': 'quote'}
    kid_task = {'documentid': 4102, 'module': 'tasks', 'controller': 'task'}
    tenant1_mail = [seed['runs']['de_DE1280']['contact'], request_de]

    def contact_history(session):
        return session.request('POST', '/contacts/email/index/contactid/3001', kid_contact, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': session.csrf})[2]

    def mails(page):
        return {kind for kind, message in seed['kid'].items() if f'/mail/index/message/id/{message}?' in page} | ({'tenant 1'} if any(f'/mail/index/message/id/{m}?' in page for m in tenant1_mail) else set())

    def menu(session, path, shown=True):
        status, _, page = session.request('GET', path)
        check(status == 200 or not shown and status in (302, 403), f'{path}: {status}')
        return bool(re.search(r'<a class="dw-nav-link[^"]*" href="[^"]*/documents(?:/index)?"', page))

    def switch(session, client):
        token = re.search(r'name="client_csrf" value="([^"]+)"', session.request('GET', '/contacts/contact/index')[2])
        status = session.request('POST', '/users/user/client', {'clientid': str(client), 'client_csrf': token.group(1) if token else ''}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': session.csrf})[0]
        check(status == 200, f'Switch to tenant {client}: {status}')

    kim, karl = login('mail-kim'), login('mail-karl')
    check(mails(contact_history(kim)) == {'contact', 'quote', 'task'}, f'Child tenant: contact history {mails(contact_history(kim))}')
    check(mails(kim.history(kid_quote)[2]) == {'quote'} and mails(kim.history(kid_task)[2]) == {'task'}, 'Child tenant: quote and task histories')
    check(kim.request('GET', f"/mail/index/message/id/{seed['kid']['contact']}")[0] == 200 and kim.request('GET', f'/mail/index/message/id/{request_de}')[0] in (403, 404), 'Child tenant: own and foreign message')
    check(menu(kim, '/contacts/contact/view/id/3001') and menu(kim, '/items/item/index') and menu(kim, '/sales/quote/view/id/4302') and menu(kim, '/mail'), 'Child tenant: documents in the menu')
    status, _, page = kim.request('GET', '/documents?q=handbuch')
    check(status == 200 and 'Kindhandbuch' in page and 'Elternhandbuch' not in page, f'Child tenant: own documents only: {status}')
    check(not mails(contact_history(karl)) and not mails(karl.history(kid_quote)[2]) and not menu(karl, '/contacts/contact/view/id/3001') and not menu(karl, '/items/item/index')
          and karl.request('GET', '/documents')[0] in (302, 403), 'Child tenant without mailbox and documents: neither')
    anna_parent = login('mail-anna')
    check(mails(contact_history(anna_parent)) == {'tenant 1'} and menu(anna_parent, '/contacts/contact/view/id/3001') is False, 'Parent tenant: own mail only, no documents right')
    # Switched sessions: Anna into the child tenant and Kim into the parent keep nothing of their home tenant's mail or documents.
    for session, target in [(anna_parent, 3), (kim, 1)]:
        switch(session, target)
        check(not mails(contact_history(session)) and session.request('GET', f"/mail/index/message/id/{seed['kid']['contact']}")[0] in (302, 403, 404)
              and session.request('GET', '/mail')[0] in (302, 403) and session.request('GET', '/documents')[0] in (302, 403) and not menu(session, '/contacts/contact/view/id/3001', False),
              f'Session switched to tenant {target}: mail or documents reachable')
    print('PASS: child tenant histories, documents menu, own and foreign mail and documents, users without rights and switched sessions through the real plugin chain')

    # Chromium on the real pages. The access log counts history requests per click.
    spec = importlib.util.spec_from_file_location('erp_browser', root / 'tests/site/accessibility-http.py')
    browser_module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(browser_module)
    driver = browser_module.WebDriver()
    shots = work / 'shots'
    shots.mkdir()

    def js(script, *args):
        return driver.execute(script, list(args))

    def wait(script, message, seconds=15):
        try:
            driver.wait(script, seconds)
        except AssertionError:
            raise AssertionError(message + ': ' + str(js("var el = document.getElementById('emailmessages') || document.body; return location.pathname + location.search + ' | ' + el.innerText.replace(/\\s+/g, ' ').slice(0, 900)")))

    def go(path):
        driver.navigate(base + path)

    # Clicks the element a script finds (or a selector) and, for navigation, waits for the next page. Inside the folded
    # assignments of a message it opens them first, as the user does.
    def click(find, navigate=True):
        script = find if find.startswith('return') else f'return document.querySelector({json.dumps(find)})'
        wait('return window.jQuery ? jQuery.active === 0 : true', 'Requests still running before clicking ' + find)
        for attempt in range(3):
            check(js(f"var el = (function () {{ {script} }})(); if (!el) return false; document.querySelectorAll('[data-erp-click]').forEach(function (e) {{ e.removeAttribute('data-erp-click'); }}); el.setAttribute('data-erp-click', '1'); var fold = el.closest('details.dw-mail-fold:not([open])'); if (fold && el.closest('summary') !== fold.querySelector(':scope > summary')) fold.open = true; el.scrollIntoView({{block: 'center'}}); window.dwOldPage = true; return true;"),
                  'Element not found: ' + find + ' on ' + str(js('return location.pathname + location.search')))
            try:
                driver.click('[data-erp-click="1"]')
                break
            except urllib.error.HTTPError:
                # The history was replaced between finding and clicking (a reload that just finished); find it again.
                if attempt == 2:
                    raise
                time.sleep(0.5)
        if navigate:
            wait("return !window.dwOldPage && document.readyState === 'complete'", 'Page did not load after clicking ' + find)

    def button(text, scope='document'):
        return f"return Array.prototype.find.call({scope}.querySelectorAll('button'), function (b) {{ return b.textContent.trim() === {json.dumps(text)}; }})"

    def url():
        return js('return location.pathname + location.search')

    def text(selector='body'):
        return js(f"var el = document.querySelector({json.dumps(selector)}); return el ? el.innerText : ''")

    def shot(name):
        size = js('return [document.documentElement.scrollWidth, Math.max(document.documentElement.scrollHeight, document.body.scrollHeight)]')
        image = driver.command('POST', '/goog/cdp/execute', {'cmd': 'Page.captureScreenshot', 'params': {'format': 'png', 'captureBeyondViewport': True,
                                                                                                         'clip': {'x': 0, 'y': 0, 'width': size[0], 'height': min(size[1], 7000), 'scale': 1}}})
        (shots / f'{name}.png').write_bytes(base64.b64decode(image['data']))

    def sign_in(username, locale):
        driver.command('DELETE', '/cookie')
        go('/users/user/login')
        js("document.querySelector('[name=username]').value = arguments[0]; document.querySelector('[name=password]').value = arguments[1];", username, PASSWORD)
        click('#user button[type=submit]')
        status = js("var token = document.querySelector('meta[name=dewawi-csrf-token]').content;"
                    "return fetch('/users/user/language', {method: 'POST', headers: {'X-DEWAWI-CSRF': token, 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded'}, body: 'language=' + arguments[0]}).then(function (r) { return r.status; });", locale)
        check(status == 200, f'Language change for {username} refused: {status}')
        go(url())

    # Opens the messages tab of an ERP page and returns the number of history requests it caused.
    def messages_tab(wait_for, message):
        # A tab remembered from an earlier visit loads with the page; count only what the click causes.
        wait('return !!window.jQuery && jQuery.active === 0', message + ' (page requests pending)')
        time.sleep(0.5)
        since = len(access())
        click('.dw-tabs__link[href="#tabmessages"]', navigate=False)
        wait(f"var el = document.getElementById('emailmessages'); return !!el && el.innerText.indexOf({json.dumps(wait_for)}) >= 0", message)
        time.sleep(0.8)
        return sum('/contacts/email/index' in line for line in access()[since:])

    def unsaved():
        return js("return document.querySelectorAll('[data-autosave-unsaved]').length")

    # On narrow screens each history entry is a card whose message uses (almost) the full card width.
    def cards_fill_width(label):
        if js('return window.innerWidth') >= 768:
            return
        ratio = js("var cell = document.querySelector('#emailmessages tbody tr td.dw-col-body'); return cell ? cell.getBoundingClientRect().width / cell.closest('tr').getBoundingClientRect().width : 0")
        check(ratio > 0.8, f'{label}: history cards squeezed on a narrow screen ({ratio:.2f} of the card width)')

    def history_search(form, value):
        if form == 'data-history-assign' and not js("return document.querySelector('#emailmessages details.dw-history-assign').open"):
            click('#emailmessages details.dw-history-assign > summary', navigate=False)
        js(f"var input = document.querySelector('#emailmessages [{form}] input[type=search], #emailmessages [{form}] input[type=text]'); input.focus(); input.value = arguments[0];"
           "input.dispatchEvent(new Event('input', {bubbles: true})); input.dispatchEvent(new Event('change', {bubbles: true}));", value)
        click(f'#emailmessages [{form}] button[type=submit]', navigate=False)
        wait('return jQuery.active === 0', 'History search did not finish')

    untouched = records()
    for locale in ['de_DE', 'en_US']:
        for width in [1280, 390]:
            label, t, run = f'{locale} {width}px', labels[locale], seed['runs'][locale + str(width)]
            request, extra = run['request'], run['extra']
            subject = f'Rückfrage zu Angebot 41123 Kühlzelle ({locale} {width})'
            name = f'{locale[:2]}-{width}'
            driver.emulate_viewport(width)
            sign_in('mail-anna', locale)
            check(js('return document.documentElement.lang') == locale.replace('_', '-'), f'{label}: language not applied')
            # 1. All inboxes, search, page 2; open the request; one click assigns the quote and the contact person.
            go('/mail?all=1&q=' + 'K%C3%BChlzelle')
            click("return Array.prototype.find.call(document.querySelectorAll('a[href*=\"page=2\"]'), function (a) { return a.href.indexOf('/message/') < 0; })")
            # The list without a mailbox is the combined list; only the message link marks it with all=1.
            check('page=2' in url() and 'mailbox=' not in url() and 'folder=' not in url(), f'{label}: page 2 of all inboxes not reached: {url()}')
            click(f'a[href*="/mail/index/message/id/{request}?"]')
            check(all(part in url() for part in ['page=2', 'all=1', 'q=']), f'{label}: message lost the list context: {url()}')
            shot(f'erp-suggest-{name}')
            click(button(t['both']))
            check(links(request) == {('quote', 4001), ('contactperson', 3011)}, f'{label}: one click did not assign quote and contact person: {links(request)}')
            check(js("return !!document.querySelector('.dw-mail-links__list a[href*=\"/sales/quote/\"]') && !!document.querySelector('.dw-mail-links__list a[href*=\"/contacts/contact/edit/id/3001\"]')"),
                  f'{label}: assigned quote and contact not offered as links')
            check(js("return Array.prototype.some.call(document.querySelectorAll('a'), function (a) { return a.href.indexOf('page=2') > 0 && a.href.indexOf('all=1') > 0 && a.href.indexOf('/message/') < 0; })"),
                  f'{label}: way back to page 2 of all inboxes lost after assigning')
            shot(f'erp-assigned-{name}')
            # 2. The real quote (read view): the messages tab loads once and shows sending record and mailbox messages.
            click('.dw-mail-links__list a[href*="/sales/quote/"]')
            check('/sales/quote/view/id/4001' in url(), f'{label}: quote link did not open the quote: {url()}')
            loads = messages_tab(subject, f'{label}: quote history without the request')
            check(loads == 1, f'{label}: one click on the messages tab loaded the history {loads} times')
            history = text('#emailmessages')
            check('Ihr Angebot 41123' in history and 'Privat: Angebot 41123' in history, f'{label}: quote history lacks the sending record or the own personal message')
            cards_fill_width(label)
            shot(f'erp-quote-history-{name}')
            since = len(access())
            click('#emailmessages [data-history-page="2"]', navigate=False)
            wait("return document.getElementById('emailmessages').innerText.indexOf('Frühere Abstimmung 0') >= 0", f'{label}: second history page not shown')
            time.sleep(0.5)
            check(sum('/contacts/email/index' in line for line in access()[since:]) == 1, f'{label}: page change loaded more than once')
            check('😀 <b>fett</b>' in text('#emailmessages') and not js("return !!document.querySelector('#emailmessages b')"), f'{label}: subject with emoji and HTML not shown as text')
            # The quote page with its history loads nothing from elsewhere.
            check(js("return performance.getEntriesByType('resource').filter(function (e) { return e.name.indexOf(location.origin + '/') !== 0; }).map(function (e) { return e.name; })") == [],
                  f'{label}: the quote page loaded resources from another origin')
            # 3. From the quote: search a mailbox message and assign it there.
            history_search('data-history-assign', f'Nachtrag Maße {locale} {width}')
            wait(f"return !!document.querySelector('#emailmessages [data-history-link=\"{extra}\"]')", f'{label}: mailbox search from the quote found nothing')
            click(f'#emailmessages [data-history-link="{extra}"]', navigate=False)
            wait(f"return document.getElementById('emailmessages').innerText.indexOf('Nachtrag Maße {locale} {width}') >= 0 && !document.querySelector('#emailmessages [data-history-link=\"{extra}\"]')",
                 f'{label}: message assigned from the quote not shown in its history')
            check(links(extra) == {('quote', 4001)}, f'{label}: assignment from the quote not stored: {links(extra)}')
            check(unsaved() == 0, f'{label}: history search marked the quote as unsaved')
            if locale == 'de_DE' and width == 1280:
                # A late answer (page 2, delayed) must not replace a newer search result.
                js("var original = $.ajax; $.ajax = function (options) { if (options.data && String(options.data.page) === '2') { var success = options.success; options.success = function (r) { setTimeout(function () { success(r); }, 1500); }; } return original.apply(this, arguments); };")
                click('#emailmessages [data-history-page="2"]', navigate=False)
                history_search('data-history-filter', 'Privat')
                time.sleep(2.5)
                late = text('#emailmessages')
                check('Privat: Angebot 41123' in late and 'Frühere Abstimmung 0' not in late, f'{label}: a late page replaced the newer search result')
                go('/sales/quote/view/id/4001')
                # A failed load says so inside the tab.
                driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.enable', 'params': {}})
                driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.setBlockedURLs', 'params': {'urls': ['*contacts/email/index*']}})
                click('.dw-tabs__link[href="#tabmessages"]', navigate=False)
                wait(f"return document.getElementById('emailmessages').innerText.indexOf({json.dumps(t['failed'])}) >= 0", f'{label}: failed history load not reported')
                shot(f'erp-quote-history-failed-{name}')
                driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.setBlockedURLs', 'params': {'urls': []}})
            check(records() == untouched, f'{label}: tabs, search or assignment changed a record or sending data')
            # 4. Open the request from the quote history and return to the quote.
            go('/sales/quote/view/id/4001')
            messages_tab(subject, f'{label}: quote history without the request')
            click(f'#emailmessages a[href*="/mail/index/message/id/{request}"]')
            check('origin=quote' in url(), f'{label}: message opened without its origin: {url()}')
            click(f"return Array.prototype.find.call(document.querySelectorAll('a'), function (a) {{ return a.textContent.trim() === {json.dumps(t['back'])}; }})")
            check('/sales/quote/view/id/4001' in url(), f'{label}: way back did not lead to the quote: {url()}')
            # 5. The real contact: its messages tab shows the request through the contact person, once per click.
            go(f'/mail/index/message/id/{request}')
            # One click, also while the assignments are folded: the assigned records are linked in their summary.
            click('.dw-mail-links__quick a[href*="/contacts/contact/edit/id/3001"]')
            loads = messages_tab(subject, f'{label}: contact history without the request')
            check(loads == 1, f'{label}: one click on the contact messages tab loaded the history {loads} times')
            history = text('#emailmessages')
            check(t['via'] in history, f'{label}: contact history does not name the object in between')
            # The long history pages; the old sending record of the quote is found by the history search.
            history_search('data-history-filter', 'Ihr Angebot')
            wait("return document.getElementById('emailmessages').innerText.indexOf('Ihr Angebot 41123') >= 0", f'{label}: contact history lacks the sending record of the quote')
            history_search('data-history-filter', 'Rückfrage')
            wait(f"return document.getElementById('emailmessages').innerText.indexOf({json.dumps(subject)}) >= 0", f'{label}: contact history search failed')
            check(unsaved() == 0, f'{label}: history search marked the contact as unsaved')
            cards_fill_width(label)
            shot(f'erp-contact-history-{name}')
            # 6. Remove one assignment on the message; the other stays.
            go(f'/mail/index/message/id/{request}')
            click("return Array.prototype.find.call(document.querySelectorAll('.dw-mail-links__list > li'), function (li) { return !!li.querySelector('a[href*=\"/contacts/contact/edit/id/3001\"]'); }).querySelector('form button')")
            check(links(request) == {('quote', 4001)} and t['removed'] in text(), f'{label}: removing the contact person changed more than that: {links(request)}')
            check(records() == untouched, f'{label}: a record or sending data changed')
            print(f'{label}: PASS: all inboxes page 2, one-click assignment, quote and contact tabs (one load each), search and assignment from the quote, way back, removal')

    # The other users and objects, in German at 1280 px and (read only) in English at 390 px.
    for locale, width in [('de_DE', 1280), ('en_US', 390)]:
        label, t, name, changes = f'{locale} {width}px', labels[locale], f'{locale[:2]}-{width}', locale == 'de_DE'
        subject = 'Rückfrage zu Angebot 41123 Kühlzelle (de_DE 1280)'
        driver.emulate_viewport(width)
        # Reader: sees the shared request at the quote, not Anna's personal message, and can assign nothing.
        sign_in('mail-lea', locale)
        go('/sales/quote/view/id/4001')
        messages_tab(subject, f'{label}: reader without the shared request at the quote')
        check('Privat: Angebot 41123' not in text('#emailmessages'), f'{label}: reader sees the personal message of another member')
        history_search('data-history-assign', 'Rückfrage')
        time.sleep(1)
        check(not js("return !!document.querySelector('#emailmessages [data-history-link]')"), f'{label}: reader offered a message to assign')
        shot(f'erp-reader-{name}')
        go(f"/mail/index/message/id/{seed['runs']['de_DE1280']['request']}")
        check(not js("return !!document.querySelector('.dw-mail-links form')") and js("return !!document.querySelector('.dw-mail-links__list a[href*=\"/sales/quote/\"]')"),
              f'{label}: reader can change assignments or does not see them')
        # Without any mailbox: the quote history keeps its sending record, mailbox messages stay hidden.
        sign_in('mail-otto', locale)
        go('/sales/quote/view/id/4001')
        messages_tab('Ihr Angebot 41123', f'{label}: user without mailbox lost the sending history')
        history = text('#emailmessages')
        check('Rückfrage zu Angebot' not in history and 'Frühere Abstimmung' not in history and 'Privat' not in history, f'{label}: user without mailbox sees mailbox messages')
        shot(f'erp-no-mailbox-{name}')
        sign_in('mail-anna', locale)
        # Task and process without a customer: own history (empty first), assignment from the task.
        since = len(access())
        go('/tasks/task/edit/id/4101')
        wait(f"var el = document.getElementById('emailmessages'); return !!el && el.innerText.indexOf({json.dumps(t['none'] if changes else 'Bitte um Rückruf')}) >= 0", f'{label}: task history not shown')
        time.sleep(0.5)
        check(sum('/contacts/email/index' in line for line in access()[since:]) == 1, f'{label}: task history not loaded exactly once')
        if changes:
            history_search('data-history-assign', 'Rückruf')
            wait(f"return !!document.querySelector('#emailmessages [data-history-link=\"{seed['call']}\"]')", f'{label}: task offers no matching message')
            click(f"#emailmessages [data-history-link=\"{seed['call']}\"]", navigate=False)
            # The candidate list names the message too; the assignment is done when its button is gone.
            wait(f"return jQuery.active === 0 && !document.querySelector('#emailmessages [data-history-link=\"{seed['call']}\"]') && document.getElementById('emailmessages').innerText.indexOf('Bitte um Rückruf') >= 0",
                 f'{label}: message assigned from the task not shown')
            check(links(seed['call']) == {('task', 4101)} and unsaved() == 0, f"{label}: task assignment not stored or the task marked unsaved: {links(seed['call'])} ")
        shot(f'erp-task-{name}')
        go('/processes/process/edit/id/4301')
        check(messages_tab(t['none'], f'{label}: process history not shown') == 1, f'{label}: process history not loaded exactly once')
        shot(f'erp-process-{name}')
        # Shop inquiry without a customer: the assigned message appears, the inquiry's notification stays in its own list.
        go('/contacts/inquiry/view/id/4201')
        wait(f"var el = document.getElementById('emailmessages'); return !!el && el.innerText.indexOf({json.dumps(t['none'] if changes else 'Frage zur Shop-Anfrage')}) >= 0", f'{label}: inquiry history not shown')
        if changes:
            history_search('data-history-assign', 'Shop-Anfrage')
            wait(f"return !!document.querySelector('#emailmessages [data-history-link=\"{seed['shop']}\"]')", f'{label}: inquiry offers no matching message')
            click(f"#emailmessages [data-history-link=\"{seed['shop']}\"]", navigate=False)
            # The candidate list names the message too; the assignment is done when its button is gone.
            wait(f"return jQuery.active === 0 && !document.querySelector('#emailmessages [data-history-link=\"{seed['shop']}\"]') && document.getElementById('emailmessages').innerText.indexOf('Frage zur Shop-Anfrage') >= 0",
                 f'{label}: message assigned from the inquiry not shown')
        check('Ihre Shop-Anfrage' not in text('#emailmessages') and links(seed['shop']) == {('inquiry', 4201)}, f'{label}: inquiry history repeats the notification or lacks the assignment')
        shot(f'erp-inquiry-{name}')
        # The same address at two companies: both offered with company and place, nothing chosen.
        go(f"/mail/index/message/id/{seed['ambiguous']}")
        page = text()
        check(t['ambiguous'] in page and all(part in page for part in ['Frost AG', 'Eis GmbH', 'Fulda', 'Erfurt']) and links(seed['ambiguous']) == set(), f'{label}: ambiguous address not offered for a choice')
        shot(f'erp-ambiguous-{name}')
        if not changes:
            continue
        # Unknown sender: create the contact from the message; it gets the next contact number and the assignment.
        go(f"/mail/index/message/id/{seed['unknown']}")
        click('.dw-mail-links__create > summary', navigate=False)
        js("document.querySelector('.dw-mail-links__create input[name=name1]').value = 'Neu Kühltechnik GmbH';")
        click('.dw-mail-links__create button[type=submit]')
        created = sql("SELECT c.id, c.contactid FROM contact c JOIN email e ON e.parentid = c.id AND e.module = 'contacts' AND e.controller = 'contact' AND e.deleted = 0 WHERE e.email = 'nora@neu.test' AND c.deleted = 0").splitlines()
        check(t['created'] in text() and len(created) == 1 and created[0].split('\t')[1] == '31100' and links(seed['unknown']) == {('contact', int(created[0].split('\t')[0]))},
              f"{label}: contact creation from the message failed: {created} {links(seed['unknown'])}")
        shot(f'erp-created-{name}')
        # Correction: the message assigned from the quote is moved to the other quote in one step.
        extra = seed['runs']['de_DE1280']['extra']
        go(f'/mail/index/message/id/{extra}')
        click("return Array.prototype.find.call(document.querySelectorAll('.dw-mail-links__list > li'), function (li) { return !!li.querySelector('a[href*=\"/sales/quote/\"]'); }).querySelector('a.dw-btn')")
        js("document.getElementById('mail-link-find').value = '41124';")
        click('form.dw-mail-links__find button[type=submit]')
        click(button(t['replace']))
        check(links(extra) == {('quote', 4002)}, f'{label}: correction did not replace the quote: {links(extra)}')
        # A right withdrawn between display and save: the click is refused and nothing is stored.
        go(f"/mail/index/message/id/{seed['revoked']}")
        sql(f"UPDATE mailboxuser SET canwork = 0 WHERE userid = 2001 AND mailboxid = {seed['info']}")
        click("return document.querySelector('.dw-mail-links form.dw-mail-inline button.dw-btn--primary')")
        page = text()
        # Back on the message with the reason; it stays readable, without controls to change assignments.
        check(links(seed['revoked']) == set() and t['denied'] in page and f"/mail/index/message/id/{seed['revoked']}" in url() and not js("return !!document.querySelector('.dw-mail-links form')"),
              f"{label}: withdrawn right not refused on the message: {links(seed['revoked'])} {url()} {page[:300]}")
        shot(f'erp-revoked-{name}')
        sql(f"UPDATE mailboxuser SET canwork = 1 WHERE userid = 2001 AND mailboxid = {seed['info']}")
        check(records() == untouched, f'{label}: a record or sending data changed')
        print(f'{label}: PASS: reader, user without mailbox, task, process, shop inquiry, ambiguous address, contact creation, correction, withdrawn right')

    def history_filter(query, start='', end=''):
        js("var f = document.querySelector('#emailmessages [data-history-filter]'); f.elements['historyq'].value = arguments[0]; f.elements['from'].value = arguments[1]; f.elements['to'].value = arguments[2];", query, start, end)
        click('#emailmessages [data-history-filter] button[type=submit]', navigate=False)
        wait('return jQuery.active === 0', 'History filter did not finish')

    # What the user sees of a history: active tab, search and dates, page and the listed mailbox messages.
    def history_view():
        wait("return !!window.jQuery && jQuery.active === 0 && !!document.querySelector('#emailmessages [data-history-filter]')", 'History not shown')
        return js("var f = document.querySelector('#emailmessages [data-history-filter]'), tab = document.querySelector('.dw-tabs__item.is-active > .dw-tabs__link'), pages = document.querySelector('#emailmessages .dw-history-pages span');"
                  "return [tab ? tab.getAttribute('href') : '', [f.elements['historyq'].value, f.elements['from'].value, f.elements['to'].value], pages ? pages.textContent.trim() : '',"
                  " Array.prototype.map.call(document.querySelectorAll('#emailmessages tr.dw-row--mailbox a.dw-email-subject__value'), function (a) { return a.textContent; })]")

    def back_link(label):
        return f"return Array.prototype.find.call(document.querySelectorAll('a'), function (a) {{ return a.textContent.trim() === {json.dumps(label)}; }})"

    def addresses_in(lines):
        return [line for line in lines if re.search(r'empfang\.test|kaelte\.test|%40|@', urllib.parse.unquote(line))]

    # The remaining E2 paths in German and English at 1280 and 390 px: regular rights for shop inquiries, the contact read
    # view and the draft with their histories, the reference field, the way back to a filtered history page (also with two
    # tabs and after a withdrawn right) and a new contact person chosen without its address in any URL.
    for locale in ['de_DE', 'en_US']:
        for width in [1280, 390]:
            label, t, run, name = f'{locale} {width}px', labels[locale], seed['runs'][locale + str(width)], f'{locale[:2]}-{width}'
            k = ['de_DE1280', 'de_DE390', 'en_US1280', 'en_US390'].index(locale + str(width))
            driver.emulate_viewport(width)
            # 1. Lea may only view contacts and quotes and has no inquiry entry: person and company open their read view
            # directly, without an access message, with the history tab; the shop inquiry shows its assigned message.
            sign_in('mail-lea', locale)
            go(f"/mail/index/message/id/{run['contact']}")
            hrefs = js("return Array.prototype.map.call(document.querySelectorAll('.dw-mail-links__list a'), function (a) { return a.getAttribute('href'); })")
            check(hrefs == ['/contacts/contact/view/id/3001', '/contacts/contact/view/id/3001'], f'{label}: reader not sent to the contact read view: {hrefs}')
            for index in [1, 0]:
                go(f"/mail/index/message/id/{run['contact']}")
                click(f"return document.querySelectorAll('.dw-mail-links__list a')[{index}]")
                check(url() == '/contacts/contact/view/id/3001' and t['access'] not in text(), f'{label}: contact read view with an access message: {url()}')
                check(messages_tab(f"Kontaktfrage {locale} {width}", f'{label}: contact read view without the message history') == 1, f'{label}: contact read view loaded the history more than once')
            check('Ihr Angebot 41123' in text('#emailmessages') and not js("return !!document.querySelector('#emailmessages a[href*=\"/contacts/contact/edit/\"], #emailmessage, #emailmessages [data-history-link]')"),
                  f'{label}: reader history lacks the sending record or offers editing, sending or assigning')
            cards_fill_width(label)
            shot(f'erp-contact-view-{name}')
            go('/contacts/inquiry/view/id/4201')
            wait("var el = document.getElementById('emailmessages'); return !!el && el.innerText.indexOf('Frage zur Shop-Anfrage') >= 0", f'{label}: reader without inquiry entry does not see the inquiry history')
            go(f"/mail/index/message/id/{seed['shop']}")
            check(js(f"return Array.prototype.some.call(document.querySelectorAll('.dw-mail-links__list a'), function (a) {{ return a.getAttribute('href') === '/contacts/inquiry/view/id/4201' && a.textContent === {json.dumps(t['inquiry'])}; }})"),
                  f'{label}: the message does not lead the reader to the inquiry')
            # The saved draft for the reader: its read view shows the history without the send form, no PDF attachment is
            # prepared and the way back returns to the same tab.
            since = len(access())
            go(f"/mail/index/message/id/{run['draft']}")
            click('.dw-mail-links__list a[href="/sales/quote/view/id/4003"]')
            check(url() == '/sales/quote/view/id/4003' and t['access'] not in text(), f'{label}: reader draft view with an access message: {url()}')
            check(messages_tab(f"Entwurfsfrage {locale} {width}", f'{label}: reader draft view without history') == 1, f'{label}: reader draft history loaded more than once')
            check(not js("return !!document.querySelector('#emailmessage, #emailmessages [data-history-link]')"), f'{label}: the reader draft view offers sending or assigning')
            click(f"#emailmessages a[href*=\"/mail/index/message/id/{run['draft']}?\"]")
            click(back_link(t['draftback']))
            check(re.fullmatch(r'/sales/quote/view/id/4003\?back=[0-9a-f]{16}', url()) and history_view()[0] == '#tabmessages' and t['access'] not in text(),
                  f'{label}: way back to the reader draft view: {url()}')
            shot(f'erp-draft-view-{name}')
            # The read view shows its usual cached preview; nothing is archived, attached, generated or saved.
            check(sql("SELECT COUNT(*) FROM emailattachment WHERE module = 'sales' AND controller = 'quote' AND documentid = 4003") == '0' and records() == untouched
                  and sql("SELECT COUNT(*) FROM documentarchive WHERE module = 'sales' AND controller = 'quote' AND documentid = 4003") == '0'
                  and not [line for line in access()[since:] if re.search(r'/sales/quote/(save|pdf|generate)', line) or line.startswith('POST /sales/quote')],
                  f'{label}: the reader draft view prepared an attachment, archived a PDF or changed a record')
            sign_in('mail-anna', locale)
            # 2. The saved draft without a number: from the message to its edit page, history tab, back to the same tab;
            # nothing in the draft changes and no PDF preview is requested.
            since = len(access())
            go(f"/mail/index/message/id/{run['draft']}")
            click('.dw-mail-links__list a[href="/sales/quote/edit/id/4003"]')
            check(messages_tab(f"Entwurfsfrage {locale} {width}", f'{label}: draft without history') == 1, f'{label}: draft history loaded more than once')
            check(not js("return !!document.querySelector('#emailmessage')"), f'{label}: the draft shows a send form')
            click(f"#emailmessages a[href*=\"/mail/index/message/id/{run['draft']}?\"]")
            click(back_link(t['draftback']))
            check(re.fullmatch(r'/sales/quote/edit/id/4003\?back=[0-9a-f]{16}', url()) and history_view()[0] == '#tabmessages' and f"Entwurfsfrage {locale} {width}" in text('#emailmessages'),
                  f'{label}: way back to the draft does not show its history: {url()}')
            shot(f'erp-draft-{name}')
            check(not [line for line in access()[since:] if re.search(r'/sales/quote/(preview|save|pdf|generate)', line) or (line.startswith('POST /sales/quote') and not re.search(r'/(lock|unlock|keepalive)/', line))],
                  f'{label}: the draft was previewed or saved: ' + str([line for line in access()[since:] if '/sales/quote' in line]))
            check(records() == untouched, f'{label}: opening the draft changed a record')
            # 3. The reference field in the manual search: a project code, and a number that is a reference elsewhere.
            go(f"/mail/index/message/id/{run['contact']}")
            for query, expected in [('KH-2026-77', [[f"{t['quote']} 41124", t['reference'] % 'KH-2026-77']]),
                                    ('41124', [[f"{t['quote']} 41124", t['reference'] % 'KH-2026-77'], [f"{t['quote']} 41123", t['reference'] % '41124']])]:
                if not js("return document.getElementById('mail-link-search').open"):
                    click('#mail-link-search > summary', navigate=False)
                js("document.getElementById('mail-link-kind').value = 'quote'; document.getElementById('mail-link-find').value = arguments[0];", query)
                click('form.dw-mail-links__find button[type=submit]')
                rows = js("return Array.prototype.map.call(document.querySelectorAll('#mail-link-search .dw-mail-links__list > li'), function (li) { return li.querySelector('.dw-mail-links__target').innerText; })")
                check(len(rows) == len(expected) and all(all(part in row for part in parts) for row, parts in zip(rows, expected)) and query not in url(), f'{label}: reference search {query}: {rows} {url()}')
            check(links(run['contact']) == {('contact', 3001), ('contactperson', 3011)}, f'{label}: the search stored an assignment')
            shot(f'erp-reference-{name}')
            # 4. Back from a message to the filtered second history page of the quote, in two tabs at the same time.
            go('/sales/quote/view/id/4001')
            messages_tab('Ihr Angebot 41123', f'{label}: quote history not shown')
            history_filter('Abstimmung', '2026-11-01', '2026-11-02')
            click('#emailmessages [data-history-page="2"]', navigate=False)
            wait(f"return document.querySelector('#emailmessages .dw-history-pages span').textContent.trim() === {json.dumps(t['page'] % (2, 2))}", f'{label}: filtered second page not shown')
            first = history_view()
            check(first[1] == ['Abstimmung', '2026-11-01', '2026-11-02'] and len(first[3]) == 5, f'{label}: filtered page 2: {first}')
            click('#emailmessages tr.dw-row--mailbox a.dw-email-subject__value')
            check('origin=quote%3A4001' in url() or 'origin=quote:4001' in url(), f'{label}: message opened without its origin: {url()}')
            check(not re.search(r'Abstimmung|2026-11|historyq|from=|page=2', url()), f'{label}: filter data in the URL: {url()}')
            tab_a = driver.command('GET', '/window')
            tab_b = driver.command('POST', '/window/new', {'type': 'tab'})['handle']
            driver.command('POST', '/window', {'handle': tab_b})
            driver.emulate_viewport(width)
            go('/sales/quote/view/id/4001')
            messages_tab('Ihr Angebot 41123', f'{label}: quote history not shown in the second tab')
            history_filter('Rückfrage')
            second = history_view()
            click('#emailmessages tr.dw-row--mailbox a.dw-email-subject__value')
            driver.command('POST', '/window', {'handle': tab_a})
            click(back_link(t['back']))
            check(re.fullmatch(r'/sales/quote/view/id/4001\?back=[0-9a-f]{16}', url()) and history_view() == first, f'{label}: first tab came back to {history_view()} instead of {first}')
            shot(f'erp-return-{name}')
            driver.command('POST', '/window', {'handle': tab_b})
            click(back_link(t['back']))
            check(history_view() == second and second[1] == ['Rückfrage', '', ''], f'{label}: second tab came back to {history_view()} instead of {second}')
            driver.command('DELETE', '/window')
            driver.command('POST', '/window', {'handle': tab_a})
            if k == 0:
                # A right withdrawn before the way back: the history is authorized again and shows what is left.
                click('#emailmessages tr.dw-row--mailbox a.dw-email-subject__value')
                sql(f"DELETE FROM mailboxuser WHERE userid = 2001 AND mailboxid = {seed['info']}")
                click(back_link(t['back']))
                restored = history_view()
                check(restored[1] == ['Abstimmung', '2026-11-01', '2026-11-02'] and restored[3] == [] and t['found'] in text('#emailmessages'), f'{label}: withdrawn membership still shows messages: {restored}')
                sql(f"INSERT INTO mailboxuser (clientid, mailboxid, userid, canwork, created) VALUES (1, {seed['info']}, 2001, 1, NOW())")
            # The same way back from the contact's history, which also lists the messages of its quotes.
            go('/contacts/contact/edit/id/3001')
            messages_tab('Ihr Angebot 41123', f'{label}: contact history not shown')
            history_filter('Abstimmung', '2026-11-01', '2026-11-02')
            click('#emailmessages [data-history-page="2"]', navigate=False)
            wait(f"return document.querySelector('#emailmessages .dw-history-pages span').textContent.trim() === {json.dumps(t['page'] % (2, 2))}", f'{label}: filtered second contact page not shown')
            contact = history_view()
            click('#emailmessages tr.dw-row--mailbox a.dw-email-subject__value')
            check('origin=contact' in url() and not re.search(r'Abstimmung|2026-11|historyq|from=|page=2', url()), f'{label}: contact message URL: {url()}')
            click("return document.querySelector('.dw-mail-pager__back')")
            check(re.fullmatch(r'/contacts/contact/edit/id/3001\?back=[0-9a-f]{16}', url()) and history_view() == contact and contact[1] == ['Abstimmung', '2026-11-01', '2026-11-02'] and contact[3],
                  f'{label}: contact came back to {history_view()} instead of {contact}')
            # 5. A new contact person for the second of two recipients: chosen by its place, searched by an email address,
            # cancelled, searched again by name and created; no address appears in a URL, request or redirect.
            since = len(access())
            go(f"/mail/index/message/id/{run['two']}")
            persons = js("return Array.prototype.map.call(document.querySelectorAll('a.dw-mail-links__person'), function (a) { return a.getAttribute('href'); })")
            check(len(persons) == 2 and not addresses_in(persons), f'{label}: person links {persons}')
            click('return document.querySelectorAll("a.dw-mail-links__person")[1]')
            check('person=2' in url() and f'zweite-{k}@empfang.test' in text('#mail-link-search'), f'{label}: second recipient not chosen: {url()}')
            js("document.getElementById('mail-link-find').value = 'max@kaelte.test';")
            click('form.dw-mail-links__find button[type=submit]')
            check('Kälte & Söhne GmbH' in text('#mail-link-search') and js("return !!document.querySelector('#mail-link-search input[name=lastname]')"), f'{label}: contact not found by an email address')
            click(back_link(t['cancel']))
            check(not js("return !!document.querySelector('#mail-link-search input[name=person]')") and sql(f"SELECT COUNT(*) FROM email WHERE email LIKE '%-{k}@empfang.test'") == '0', f'{label}: cancelling left something behind')
            click('return document.querySelectorAll("a.dw-mail-links__person")[1]')
            js("document.getElementById('mail-link-find').value = 'Kälte';")
            click('form.dw-mail-links__find button[type=submit]')
            js("document.querySelector('#mail-link-search input[name=lastname]').value = 'Zweite';")
            click(button(t['personsubmit']))
            created = sql(f"SELECT e.email, p.parentid FROM email e JOIN contactperson p ON p.id = e.parentid AND e.controller = 'contactperson' WHERE e.email LIKE '%-{k}@empfang.test' AND e.deleted = 0").splitlines()
            check(t['personcreated'] in text() and created == [f'zweite-{k}@empfang.test\t3001'], f'{label}: wrong contact person created: {created}')
            shot(f'erp-person-{name}')
            leaked = addresses_in([line.split(' ')[1] for line in access()[since:]] + [url()])
            check(not leaked, f'{label}: an address in a URL: {leaked}')
            check(records() == untouched, f'{label}: a record or sending data changed')
            print(f'{label}: PASS: contact read view, inquiry and draft read view with regular rights, draft history, reference search, filtered way back from quote (two tabs) and contact, new contact person without address in URLs')

    # E3: messages sent from the editor in the histories of the regular pages. "Info" sends over the synthetic server; Anna
    # answers a shop inquiry without a customer and a message of the quote (with a file) and a message of the draft quote;
    # the local send leads from the histories of quote and contact (two tabs, filter, period, page 2) back to the same
    # place; later its copy in Sent takes its place; then the roles are compared. Documents never change.
    def documents():
        return sql('SELECT id, quoteid, contactid, title, state, notes, modified FROM quote ORDER BY id; SELECT COUNT(*) FROM quotepos; SELECT id, title, contactid, modified FROM task; '
                   'SELECT id, title, contactid, modified FROM process; SELECT id, contactid, quoteid, status FROM shopinquirydata; SELECT COUNT(*) FROM documentarchive')

    def editor_ready():
        wait("return !!window.tinymce && !!tinymce.get('mail-body') && !!tinymce.get('mail-body').initialized && jQuery.active === 0", 'Editor not ready on ' + str(url()))

    # Writes in front of the quote, chooses assignments and sends; returns the attempt shown afterwards.
    def send_from_editor(body, targets=(), upload=None):
        editor_ready()
        if upload:
            driver.command('POST', f"/element/{driver.element('#mail-file')}/value", {'text': str(upload)})
            wait("return location.search.indexOf('notice=uploaded') >= 0 && document.readyState === 'complete'", 'File not attached')
            editor_ready()
        js("var ed = tinymce.get('mail-body'); ed.setContent(arguments[0] + ed.getContent()); ed.fire('input');", body)
        for key in targets:
            check(js("var box = document.querySelector('input[name=\"targets[]\"][value=\"' + arguments[0] + '\"]'); if (!box || box.disabled) return false; if (!box.checked) box.click(); return box.checked;", key), f'Assignment {key} not offered')
        click('[data-mail-send]')
        found = re.search(r'^/mail/compose/view/id/([0-9]+)', url())
        check(found, f'Not sent: {url()} ' + text('.dw-alert'))
        return int(found.group(1))

    def history_links():
        return js("return Array.prototype.map.call(document.querySelectorAll('#emailmessages tr.dw-row--mailbox a.dw-email-subject__value'), function (a) { return a.getAttribute('href'); })")

    info, label, t = seed['info'], 'E3 de_DE 1280px', labels['de_DE']
    section = len(access())
    unchanged = documents()
    sql(f"UPDATE mailboxuser SET cansend = 1 WHERE mailboxid = {info} AND userid = 2001; INSERT INTO mailboxuser (clientid, mailboxid, userid, canwork, cansend, created) VALUES (1, {info}, 2006, 1, 1, NOW()), (1, {info}, 2007, 0, 1, NOW())")
    admin = login('mail-admin')
    status, _, page = admin.request('POST', f'/mail/mailbox/sender/id/{info}', {'sendmode': 'own', 'sendaddress': 'info@firma.test', 'sendername': 'Info Firma', 'sendsignature': '<p>Ihr Info-Team</p>',
                                                                             'smtphost': '127.0.0.1', 'smtpport': str(smtp_port), 'smtpsecure': 'ssl', 'smtpuser': smtp_account['user'], 'smtppass': smtp_account['password'], '_csrf': admin.csrf})
    check(status == 302 and sql(f'SELECT sendmode FROM mailbox WHERE id = {info}') == 'own', f'Sender of Info not stored: {status} ' + ' '.join(re.findall(r'class="dw-alert[^"]*"[^>]*>(.*?)</', page, re.S)))
    smtp_state('reset')
    login_anna = login('mail-anna')
    today = datetime.now(ZoneInfo('Europe/Berlin')).strftime('%Y-%m-%d')
    driver.emulate_viewport(1280)
    sign_in('mail-anna', 'de_DE')
    # 1. The shop inquiry without a customer: assign the question from the inquiry, open it there, answer from "Info" with
    # the inquiry chosen (only suggested), and come back from the answer to the inquiry.
    go('/contacts/inquiry/view/id/4201')
    wait("var el = document.getElementById('emailmessages'); return !!el && !!el.querySelector('[data-history-assign]')", f'{label}: inquiry history not shown')
    history_search('data-history-assign', 'Lieferzeit')
    wait(f"return !!document.querySelector('#emailmessages [data-history-link=\"{seed['delivery']}\"]')", f'{label}: inquiry offers no matching message')
    click(f"#emailmessages [data-history-link=\"{seed['delivery']}\"]", navigate=False)
    wait(f"return jQuery.active === 0 && !document.querySelector('#emailmessages [data-history-link=\"{seed['delivery']}\"]') && !!document.querySelector('#emailmessages a[href*=\"/mail/index/message/id/{seed['delivery']}?\"]')",
         f'{label}: question assigned from the inquiry not listed')
    check(links(seed['delivery']) == {('inquiry', 4201)}, f"{label}: question not assigned to the inquiry: {links(seed['delivery'])}")
    click(f"#emailmessages a[href*=\"/mail/index/message/id/{seed['delivery']}?\"]")
    check('origin=inquiry%3A4201' in url(), f'{label}: question opened without its origin: {url()}')
    click(f"a[href*=\"/mail/compose/edit?kind=reply&source={seed['delivery']}\"]")
    editor_ready()
    check(js("var box = document.querySelector('input[name=\"targets[]\"][value=\"inquiry:4201\"]'); return !!box && !box.checked && !box.disabled"), f'{label}: the inquiry is not offered as a choice in the answer')
    shot('erp-compose-inquiry-editor-de-1280')
    answer = send_from_editor('<p>Die Lieferzeit beträgt zwei Wochen.</p>', ['inquiry:4201'])
    received = smtp_state()['messages']
    check(t['accepted'] in text() and len(received) == 1 and received[0]['to'] == ['kunde@shop.test'] and sql(f'SELECT targettype, targetid FROM mailsendlink WHERE mailsendid = {answer}') == 'inquiry\t4201',
          f"{label}: answer from Info not sent once to the asker with the inquiry: {[m.get('to') for m in received]}")
    go('/contacts/inquiry/view/id/4201')
    wait(f"return !!document.querySelector('#emailmessages a[href*=\"/mail/compose/view/id/{answer}?\"]')", f'{label}: the answer is missing in the inquiry history')
    check('Ihre Shop-Anfrage' not in text('#emailmessages'), f'{label}: the inquiry history repeats the notification')
    click(f"#emailmessages a[href*=\"/mail/compose/view/id/{answer}?\"]")
    check(re.fullmatch(rf'/mail/compose/view/id/{answer}\?origin=inquiry%3A4201&back=[0-9a-f]{{16}}', url()), f'{label}: answer opened without the way back: {url()}')
    # A history page listing only messages sent from the editor gives them the way back too.
    page = login_anna.history({'documentid': 4201, 'module': 'contacts', 'controller': 'inquiry', 'from': today, 'to': today})[2]
    check(re.search(rf'/mail/compose/view/id/{answer}\?origin=inquiry%3A4201&amp;back=[0-9a-f]{{16}}"', page) and '/mail/index/message/' not in page, f'{label}: a history of sent messages only offers no way back')
    # The mail pages carry the regular header with the user and the main menu, as every other page of the application.
    for page in [f"/mail/index/message/id/{seed['delivery']}", f'/mail/compose/view/id/{answer}', '/mail/compose', f"/mail/mailbox/view/id/{info}"]:
        status, _, html_page = admin.request('GET', page) if 'mailbox' in page else login_anna.request('GET', page)
        check(status == 200 and ('Admin Test' if 'mailbox' in page else 'Anna Test') in html_page and 'class="dw-nav-link' in html_page, f'{label}: {page} without the regular header: {status}')
    shot('erp-compose-inquiry-view-de-1280')
    click(back_link(t['inquiryback']))
    check(re.fullmatch(r'/contacts/inquiry/edit/id/4201\?back=[0-9a-f]{16}', url()), f'{label}: way back from the answer: {url()}')
    wait(f"return !!document.querySelector('#emailmessages a[href*=\"/mail/compose/view/id/{answer}?\"]')", f'{label}: back at the inquiry without the answer')
    # 2. A message of the quote answered with a file and the quote chosen: first the local send (dated before all
    # matches, so it is the last one on page 2 of the period), opened from quote and contact in two tabs.
    attachment = work / 'Aufmass-Kuehlzelle.pdf'
    attachment.write_bytes(b'%PDF-1.4\n% Aufmass\n%%EOF\n')
    go(f"/mail/index/message/id/{seed['older']}")
    click(f"a[href*=\"/mail/compose/edit?kind=reply&source={seed['older']}\"]")
    sent = send_from_editor('<p>Termin bestätigt, Aufmaß anbei.</p>', ['quote:4001'], attachment)
    subject = sql(f'SELECT e.subject FROM mailsend s JOIN emailmessage e ON e.id = s.emailmessageid WHERE s.id = {sent}')
    sql(f"UPDATE mailsend SET created = '2026-11-01 07:30:00', finished = '2026-11-01 07:30:00' WHERE id = {sent}")
    # The way in English on a narrow screen (signing in again starts a new session with its own return keys).
    driver.emulate_viewport(390)
    sign_in('mail-anna', 'en_US')
    go('/sales/quote/view/id/4001')
    messages_tab('Ihr Angebot 41123', 'E3 en_US 390px: quote history not shown')
    history_filter('Abstimmung', '2026-11-01', '2026-11-02')
    click('#emailmessages [data-history-page="2"]', navigate=False)
    wait(f"return document.querySelector('#emailmessages .dw-history-pages span').textContent.trim() === {json.dumps(labels['en_US']['page'] % (2, 2))}", 'E3 en_US 390px: filtered second page not shown')
    narrow = history_view()
    click(f'#emailmessages a[href*="/mail/compose/view/id/{sent}?"]')
    check(js('return document.documentElement.scrollWidth <= window.innerWidth'), 'E3 en_US 390px: the sent message is wider than the screen')
    shot('erp-compose-view-en-390')
    click(back_link(labels['en_US']['back']))
    check(history_view() == narrow, f'E3 en_US 390px: came back to {history_view()} instead of {narrow}')
    sign_in('mail-anna', 'de_DE')
    driver.emulate_viewport(1280)
    go('/sales/quote/view/id/4001')
    messages_tab('Ihr Angebot 41123', f'{label}: quote history not shown')
    history_filter('Abstimmung', '2026-11-01', '2026-11-02')
    click('#emailmessages [data-history-page="2"]', navigate=False)
    wait(f"return document.querySelector('#emailmessages .dw-history-pages span').textContent.trim() === {json.dumps(t['page'] % (2, 2))}", f'{label}: filtered second page not shown')
    first = history_view()
    check(first[1] == ['Abstimmung', '2026-11-01', '2026-11-02'] and len(first[3]) == 6 and first[3][-1] == subject and history_links()[-1].startswith(f'/mail/compose/view/id/{sent}?'),
          f'{label}: the local send is not the last entry of page 2: {first} {history_links()[-1:]}')
    click(f'#emailmessages a[href*="/mail/compose/view/id/{sent}?"]')
    check(re.fullmatch(rf'/mail/compose/view/id/{sent}\?origin=quote%3A4001&back=[0-9a-f]{{16}}', url()), f'{label}: local send opened without the way back or with more: {url()}')
    check(js("return Array.prototype.some.call(document.querySelectorAll('a[download]'), function (a) { return a.textContent.trim() === 'Aufmass-Kuehlzelle.pdf'; })"), f'{label}: the sent file is not offered')
    tab_a = driver.command('GET', '/window')
    tab_b = driver.command('POST', '/window/new', {'type': 'tab'})['handle']
    driver.command('POST', '/window', {'handle': tab_b})
    driver.emulate_viewport(1280)
    go('/contacts/contact/edit/id/3001')
    messages_tab('Ihr Angebot 41123', f'{label}: contact history not shown')
    history_filter('Frühere', '2026-10-31', '2026-11-03')
    click('#emailmessages [data-history-page="2"]', navigate=False)
    wait(f"return document.querySelector('#emailmessages .dw-history-pages span').textContent.trim() === {json.dumps(t['page'] % (2, 2))}", f'{label}: filtered second contact page not shown')
    contact = history_view()
    check(contact[1] == ['Frühere', '2026-10-31', '2026-11-03'] and len(contact[3]) == 6 and contact[3][-1] == subject, f'{label}: the local send is missing in the contact history: {contact}')
    click(f'#emailmessages a[href*="/mail/compose/view/id/{sent}?"]')
    check(re.fullmatch(rf'/mail/compose/view/id/{sent}\?origin=contact%3A3001&back=[0-9a-f]{{16}}', url()), f'{label}: local send opened from the contact: {url()}')
    contact_back = re.search(r'back=([0-9a-f]{16})', url()).group(1)
    driver.command('POST', '/window', {'handle': tab_a})
    click(back_link(t['back']))
    check(re.fullmatch(r'/sales/quote/view/id/4001\?back=[0-9a-f]{16}', url()) and history_view() == first, f'{label}: first tab came back to {history_view()} instead of {first}')
    shot('erp-compose-return-de-1280')
    quote_back = url()
    # Later the copy in Sent arrives (imported and assigned with Anna's rights as the worker does): once the folder is
    # shared it is listed instead of the local send, on the same place of the same page, and leads back the same way.
    copy = php(f"""echo $row('mailmessage', ['clientid' => 1, 'mailboxid' => {info}, 'sourcekey' => hash('sha256', 'erpflow-copy'), 'source' => 'import', 'folder' => 'Sent', 'subject' => {json.dumps(subject, ensure_ascii=False)},
        'fromname' => 'Info Firma', 'fromaddress' => 'info@firma.test', 'recipients' => json_encode([['name' => '', 'address' => 'max@kaelte.test']]), 'bodytext' => 'Termin bestätigt', 'searchtext' => {json.dumps(subject, ensure_ascii=False)},
        'receivedutc' => '2026-11-01 07:30:00', 'seenatimport' => 1, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/erpflow/copy', 'rawsize' => 1, 'rawsha256' => str_repeat('c', 64), 'created' => gmdate('Y-m-d H:i:s')]);""")
    sql(f"INSERT INTO mailmessagelink (clientid, mailmessageid, targettype, targetclientid, targetid, created, createdby) VALUES (1, {copy}, 'quote', 1, 4001, NOW(), 2001); UPDATE mailsend SET mailmessageid = {copy} WHERE id = {sent}")
    go(quote_back)
    check(history_view() == first and history_links()[-1].startswith(f'/mail/compose/view/id/{sent}?'), f'{label}: an unshared copy replaced the local send: {history_links()[-1:]}')
    sql(f"UPDATE mailfolder SET syncenabled = 1 WHERE mailboxid = {info} AND name = 'Sent'")
    go(quote_back)
    check(history_view() == first and history_links()[-1].startswith(f'/mail/index/message/id/{copy}?') and not [href for href in history_links() if '/mail/compose/' in href],
          f'{label}: the shared copy is not listed once instead of the local send: {history_view()} {history_links()[-2:]}')
    click(f'#emailmessages a[href*="/mail/index/message/id/{copy}?"]')
    click(back_link(t['back']))
    check(history_view() == first, f'{label}: way back from the copy: {history_view()}')
    driver.command('POST', '/window', {'handle': tab_b})
    click(back_link(t['contactback']))
    check(re.fullmatch(r'/contacts/contact/edit/id/3001\?back=[0-9a-f]{16}', url()) and history_view() == contact and not [href for href in history_links() if '/mail/compose/' in href],
          f'{label}: second tab came back to {history_view()} instead of {contact}')
    driver.command('DELETE', '/window')
    driver.command('POST', '/window', {'handle': tab_a})
    # Only the token of this object's history page restores a filter; a foreign or unknown origin offers no way back.
    go(f'/sales/quote/view/id/4001?back={contact_back}')
    check(history_view()[1] == ['', '', ''], f'{label}: the token of the contact history filtered the quote history: {history_view()}')
    anna = login('mail-anna')
    for query, expected in [(f'origin=quote:4091&back={contact_back}', None), ('origin=quote:4001&back=zz', '/sales/quote/view/id/4001'), ('origin=mail:1', None),
                            ('origin=quote:4001%22%3E%3Cscript%3E', None), (f'origin=contact:3001&back={contact_back}', f'/contacts/contact/edit/id/3001?back={contact_back}')]:
        status, _, page = anna.request('GET', f'/mail/compose/view/id/{sent}?{query}')
        ways = re.findall(r'<a class="dw-btn dw-btn--ghost" href="(/(?:sales|contacts|tasks|processes)/[^"]*)"', page)
        check(status == 200 and ways == ([expected.replace('&', '&amp;')] if expected else []) and '<script>' not in page, f'{label}: way back for {query}: {status} {ways}')
    # 3. The draft quote: an answer assigned to it is listed there; the draft gets no number, no PDF and no send form.
    since = len(access())
    run = seed['runs']['de_DE1280']
    go(f"/mail/index/message/id/{run['draft']}")
    click(f"a[href*=\"/mail/compose/edit?kind=reply&source={run['draft']}\"]")
    drafted = send_from_editor('<p>Wir melden uns mit dem Angebot.</p>', ['quote:4003'])
    go('/sales/quote/edit/id/4003')
    messages_tab(sql(f'SELECT e.subject FROM mailsend s JOIN emailmessage e ON e.id = s.emailmessageid WHERE s.id = {drafted}'), f'{label}: the answer is missing at the draft')
    check(not js("return !!document.querySelector('#emailmessage')") and documents() == unchanged
          and not [line for line in access()[since:] if re.search(r'/sales/quote/(preview|save|pdf|generate)', line) or (line.startswith('POST /sales/quote') and not re.search(r'/(lock|unlock|keepalive)/', line))],
          f'{label}: the draft quote got a send form, a number, a PDF or another change')
    shot('erp-compose-draft-de-1280')
    # 4. The roles. Paul may only send: his answer carries no assignment, even where the original suggests one.
    sign_in('mail-paul', 'de_DE')
    go(f"/mail/index/message/id/{run['contact']}")
    click(f"a[href*=\"/mail/compose/edit?kind=reply&source={run['contact']}\"]")
    editor_ready()
    check(js("var boxes = document.querySelectorAll('input[name=\"targets[]\"]'); return boxes.length > 0 && Array.prototype.every.call(boxes, function (b) { return b.disabled && !b.checked; })"), f'{label}: assignments offered to a pure sender')
    shot('erp-compose-sender-de-1280')
    paul = send_from_editor('<p>Nur gesendet.</p>')
    check(sql(f'SELECT COUNT(*) FROM mailsendlink WHERE mailsendid = {paul}') == '0', f'{label}: the pure sender assigned his answer')
    sent_folder = sql(f"SELECT id FROM mailfolder WHERE mailboxid = {info} AND name = 'Sent'")
    file_link = re.search(r'href="(/mail/compose/file/id/[0-9]+/part/[0-9]+)"', anna.request('GET', f'/mail/compose/view/id/{sent}')[2]).group(1)
    # The histories as the tabs above show them: the copy (or the local send) is the last entry of page 2.
    quote_history = {'documentid': 4001, 'module': 'sales', 'controller': 'quote', 'historyq': 'Abstimmung', 'from': '2026-11-01', 'to': '2026-11-02', 'page': '2'}
    contact_history = {'contactid': 3001, 'historyq': 'Frühere', 'from': '2026-10-31', 'to': '2026-11-03', 'page': '2'}

    def visible(session):
        quote_page, contact_page = session.history(quote_history)[2], session.request('POST', '/contacts/email/index/contactid/3001', contact_history, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': session.csrf})[2]
        return {'copy quote': f'/mail/index/message/id/{copy}?' in quote_page, 'copy contact': f'/mail/index/message/id/{copy}?' in contact_page,
                'send quote': f'/mail/compose/view/id/{sent}?' in quote_page, 'send contact': f'/mail/compose/view/id/{sent}?' in contact_page,
                'paul': f'/mail/compose/view/id/{paul}' in quote_page + contact_page,
                'message': session.request('GET', f'/mail/index/message/id/{copy}')[0], 'view': session.request('GET', f'/mail/compose/view/id/{sent}')[0],
                'file': session.request('GET', file_link)[0], 'own': session.request('GET', f'/mail/compose/view/id/{paul}')[0],
                'folder': f'/mail/index/message/id/{copy}?' in session.request('GET', f'/mail?folder={sent_folder}')[2]}

    sessions = {'Anna (author)': anna, 'Lea (reader)': login('mail-lea'), 'Berta (editor)': login('mail-berta'), 'Paul (sender only)': login('mail-paul'),
                'Admin (no membership)': admin, 'Otto (no mailbox)': login('mail-otto'), 'Fritz (other tenant)': fritz}
    member = {'copy quote': True, 'copy contact': True, 'send quote': False, 'send contact': False, 'paul': False, 'message': 200, 'view': 404, 'file': 404, 'own': 404, 'folder': True}
    outside = {'copy quote': False, 'copy contact': False, 'send quote': False, 'send contact': False, 'paul': False, 'message': 404, 'view': 404, 'file': 404, 'own': 404, 'folder': False}
    expected = {'Anna (author)': member | {'view': 200, 'file': 200}, 'Lea (reader)': member, 'Berta (editor)': member, 'Paul (sender only)': member | {'own': 200},
                'Admin (no membership)': outside, 'Otto (no mailbox)': outside, 'Fritz (other tenant)': outside}
    for name, session in sessions.items():
        seen = visible(session)
        # Without access the routes answer 403 or 404 (or the sign-in redirect), never the page.
        seen = {key: (404 if isinstance(value, int) and value in (302, 403) else value) for key, value in seen.items()}
        check(seen == expected[name], f'{label}: {name} with Sent shared: {seen}')
    check(anna.request('GET', file_link)[2].encode() == attachment.read_bytes(), f'{label}: the downloaded file differs from the sent one')
    # Sent no longer shared: the members lose the copy, the author sees the local send again.
    sql(f"UPDATE mailfolder SET syncenabled = 0 WHERE mailboxid = {info} AND name = 'Sent'")
    for name, session in sessions.items():
        seen = {key: (404 if isinstance(value, int) and value in (302, 403) else value) for key, value in visible(session).items()}
        hidden = expected[name] | {'copy quote': False, 'copy contact': False, 'message': 404, 'folder': False}
        if name == 'Anna (author)':
            hidden |= {'send quote': True, 'send contact': True}
        check(seen == hidden, f'{label}: {name} with Sent not shared: {seen}')
    sql(f"UPDATE mailfolder SET syncenabled = 1 WHERE mailboxid = {info} AND name = 'Sent'")
    # Anna leaves "Info": neither the sent message, its file nor the copy remain reachable for her; back as a member, all is there again.
    sql(f'DELETE FROM mailboxuser WHERE mailboxid = {info} AND userid = 2001')
    seen = {key: (404 if isinstance(value, int) and value in (302, 403) else value) for key, value in visible(anna).items()}
    check(seen == outside, f'{label}: Anna without membership: {seen}')
    sql(f'INSERT INTO mailboxuser (clientid, mailboxid, userid, canwork, cansend, created) VALUES (1, {info}, 2001, 1, 1, NOW())')
    check(visible(anna) == expected['Anna (author)'], f'{label}: Anna as a member again: {visible(anna)}')
    leaked = addresses_in([line.split(' ')[1] for line in access()[section:] if '/mail/compose/' in line or '?back=' in line or 'origin=' in line])
    check(not leaked and not [line for line in access()[section:] if re.search(r'origin=[^ ]*(Abstimmung|historyq|from=|2026-11)', line)], f'{label}: confidential values in a URL: {leaked}')
    check(documents() == unchanged, f'{label}: a document changed')
    print(f'{label}: PASS: shop inquiry answered from Info and back, local send from quote and contact (two tabs, filter, period, page 2) and back, the copy in its place, protected way back, draft quote unchanged, roles')

    # Opening edit pages locks the record for others and opening a message marks it read; every other write is an assignment
    # or, from the editor, a draft, its file and its sending (and the sender of "Info" set by the administrator).
    # The message page itself is posted to by its search form, which reads only.
    unknown_posts = sorted(set(line.split(' ')[1] for line in access() if line.startswith('POST ') and not re.match(r'POST /(mail/index/(link|contact|read|message/id/[0-9]+)|mail/compose/(save|send|upload|hints|contacts)|mail/mailbox/sender/id/[0-9]+|contacts/email/index|users/user/(login|language|client)|(contacts/contact|tasks/task|processes/process|sales/quote)/(lock|unlock|keepalive)/)', line)))
    check(not unknown_posts, 'Unexpected write requests: ' + ', '.join(unknown_posts))
    if os.environ.get('DEWAWI_MAIL_SCREENSHOTS'):
        shutil.copytree(shots, os.environ['DEWAWI_MAIL_SCREENSHOTS'], dirs_exist_ok=True)
    log = php_log.read_text() if php_log.exists() else ''
    check('Fatal error' not in log and 'Uncaught' not in log, 'PHP errors: ' + log[-2000:])
    print(f'PASS: {checks} checks of assignments and histories on the real mail, quote, contact, task, process and shop inquiry pages (DE/EN, 1280/390 px)')
finally:
    if driver:
        driver.close()
    if server and server.poll() is None:
        os.killpg(server.pid, 15)
        server.wait(timeout=10)
    if smtp and smtp.poll() is None:
        smtp.terminate()
        smtp.wait(timeout=10)
    if database and database.poll() is None:
        database.terminate()
        database.wait(timeout=30)
    shutil.rmtree(work, ignore_errors=True)
