<?php

// Synthetic tenants, accounts, records and library documents of the record documents checks. 4101 administrates tenant 41
// (library manager, all rights); 4102 may view, add and edit contacts and items, without documents rights; 4103
// only views contacts; 4201 administrates tenant 42. Tasks 4131 (tenant 41) and 4231 (tenant 42),
// process 4141, issued documents of contact 4111. No real data.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$required = static function (string $table) use ($db): array {
	$values = [];
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values[$column['COLUMN_NAME']] = str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '');
	}
	return $values;
};
foreach ([41, 42] as $client) $db->insert('client', ['id' => $client, 'parentid' => 0, 'company' => 'Mandant ' . $client, 'activated' => 1]);
$all = ['view', 'add', 'edit', 'delete'];
foreach ([4101 => [41, 1, $all, null], 4102 => [41, 0, ['view', 'add', 'edit'], null], 4103 => [41, 0, ['view'], ['documents' => ['view']]], 4201 => [42, 1, $all, null]] as $id => [$client, $admin, $rights, $default]) {
	$db->insert('user', ['id' => $id, 'name' => 'Konto ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
	$db->insert('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0, 'contacts' => json_encode(['contact' => $rights]), 'items' => json_encode(['item' => $rights]), 'processes' => json_encode(['process' => $rights]),
		'sales' => $id === 4103 ? null : json_encode(['invoice' => $rights, 'quote' => $rights]), 'default' => $default ? json_encode($default) : null]);
}
// The child tenant 43 of tenant 41, administrated by 4301 (tests/library/removal.php: it works on the tasks of 41).
$db->insert('client', ['id' => 43, 'parentid' => 41, 'company' => 'Mandant 43', 'activated' => 1]);
$db->insert('user', ['id' => 4301, 'name' => 'Konto 4301', 'password' => 'fixture', 'clientid' => 43, 'admin' => 1, 'activated' => 1, 'deleted' => 0]);
if ($db->fetchOne("SHOW COLUMNS FROM user LIKE 'systemoperator'")) $db->update('user', ['systemoperator' => 1], 'id = 4101');
foreach ([4111 => 41, 4211 => 42] as $id => $client) $db->insert('contact', ['id' => $id, 'contactid' => $id, 'catid' => 0, 'name1' => 'Synthetischer Kunde ' . $id, 'clientid' => $client, 'deleted' => 0] + $required('contact'));
$db->insert('item', ['id' => 4121, 'sku' => 'SYN-4121', 'title' => 'Synthetischer Artikel', 'clientid' => 41, 'deleted' => 0] + $required('item'));
$db->insert('process', ['id' => 4141, 'contactid' => 0, 'title' => 'Synthetischer Vorgang', 'clientid' => 41, 'deleted' => 0] + $required('process'));
// Issued documents of contact 4111 for its files tab (a page at a time, newest first): 60 invoices; a draft quote, a deleted
// invoice and an invoice of tenant 42 with the same contact number stay out. 4103 has no sales rights and sees none.
for ($i = 1; $i <= 63; $i++) $db->insert('invoice', ['id' => 5000 + $i, 'invoiceid' => 70000 + $i, 'contactid' => 4111, 'title' => 'Rechnung ' . $i, 'invoicedate' => date('Y-m-d', strtotime('2026-01-01 +' . $i . ' days')),
	'state' => 105, 'filename' => 'invoice-' . (70000 + $i) . '.pdf', 'clientid' => $i === 63 ? 42 : 41, 'deleted' => $i === 62 ? 1 : 0] + $required('invoice'));
$db->insert('quote', ['id' => 5101, 'quoteid' => null, 'contactid' => 4111, 'title' => 'Entwurf', 'state' => 100, 'clientid' => 41, 'deleted' => 0] + $required('quote'));
// A completed campaign of tenant 41: documents are still added to it and taken off, its state stays.
$db->insert('campaign', ['id' => 4151, 'title' => 'Abgeschlossene Aktion', 'state' => 105, 'completed' => 1, 'clientid' => 41, 'deleted' => 0] + $required('campaign'));
foreach ([4131 => 41, 4231 => 42] as $id => $client) $db->insert('task', ['id' => $id, 'contactid' => 0, 'title' => 'Synthetische Aufgabe ' . $id, 'clientid' => $client, 'deleted' => 0] + $required('task'));

libraryActor(4101);
$manager = Application_Service_Documents::home();
$folder = $manager->createFolder(null, 'Datenblätter');
$manager->folderRules($folder, ['readers' => 'staff', 'answers' => '', 'external' => '', 'send' => '1']);
foreach (['Datenblatt Pumpe P1', 'Montageanleitung P1'] as $title) $manager->add($title . '.txt', 'text/plain', "$title\nSynthetische Testunterlage.", 'text', $folder);
echo "Fixtures ready\n";
