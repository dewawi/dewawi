<?php

// Run with: python3 tests/items/source-prices-db.py (isolated MariaDB and installation folder only).
// List prices from manufacturer documents read on the source path (Items_Service_SourceFormat, Items_Service_SourcePrices):
// format rules with their schema, revisions, review and rights; tables chosen only by the rule; rows held back with their
// reason; preview without writes and saving through the price list import with its fingerprint; another list of the same
// version; the state, rights and version of the document; purchase and sales prices never change. Synthetic PDFs only.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$work = $argv[1] ?? '';
if (!preg_match('#^/tmp/dewawi-source-prices-db-[a-zA-Z0-9_]+$#D', $work) || !is_dir($work)) { echo "SKIP: start the isolated database with python3 tests/items/source-prices-db.py\n"; exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
define('BASE_PATH', $work);
define('APPLICATION_PATH', $root . '/application');
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require $root . '/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($root): void {
	$path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php');
	if (!$path && preg_match('/^([A-Z][a-z]+)_(Model|Service)_(\w+)$/D', $class, $parts)) $path = $root . '/application/' . ($parts[1] === 'Application' ? '' : 'modules/' . strtolower($parts[1]) . '/')
		. strtolower($parts[2]) . 's/' . str_replace('_', '/', $parts[3]) . '.php';
	if ($path && is_file($path)) require_once $path;
});
require __DIR__ . '/pdf-table-fixtures.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });

$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage(); } }

$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $work . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'source_prices_test', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
$required = static function (string $table) use ($db): array {
	$values = [];
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values[$column['COLUMN_NAME']] = str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '');
	}
	return $values;
};

// Tenant 7 with its administrator 71 (library manager), 73 (items and documents view: reads only what is decided for
// staff) and 75 (items and documents, purchase prices only to view); the foreign tenant 8 with 81.
foreach ([7, 8] as $client) $db->insert('client', ['id' => $client, 'parentid' => 0, 'company' => 'Mandant ' . $client, 'activated' => 1] + $required('client'));
$items = json_encode(['item' => ['view', 'add', 'edit']]);
$viewing = json_encode(['item' => ['view', 'add', 'edit'], 'purchaseprice' => ['view']]);
foreach ([71 => [7, 1, $items, null], 73 => [7, 0, $items, ['documents' => ['view']]], 75 => [7, 0, $viewing, ['documents' => ['edit']]], 81 => [8, 1, $items, null]] as $id => [$client, $admin, $rights, $default]) {
	$db->insert('user', ['id' => $id, 'name' => 'Konto ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0] + $required('user'));
	$db->insert('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0, 'items' => $rights, 'default' => $default ? json_encode($default) : null]);
}
$as = static function (int $user, int $client = 0) use ($db): void {
	$client = $client ?: (int)$db->fetchOne('SELECT clientid FROM user WHERE id = ?', [$user]);
	Zend_Auth::getInstance()->getStorage()->write((object)['id' => $user, 'clientid' => $client]);
	Zend_Registry::set('User', ['id' => $user, 'clientid' => $client, 'admin' => (int)$db->fetchOne('SELECT admin FROM user WHERE id = ?', [$user])]);
	Zend_Registry::set('Client', ['id' => $client, 'parentid' => 0, 'modules' => []]);
};
foreach ([[3, 7, 0], [4, 7, 1], [5, 8, 0]] as [$id, $client, $deleted]) $db->insert('manufacturer', ['id' => $id, 'name' => 'Hersteller ' . $id, 'clientid' => $client, 'deleted' => $deleted] + $required('manufacturer'));

// A library version with its stored content: tenant, bytes, content type, record document, withdrawn.
$document = 0;
$version = static function (int $client, string $bytes, array $values = []) use ($db, &$document): int {
	$sha = hash('sha256', $bytes);
	$path = DEEC_Storage::library($client, $sha);
	if (!is_file(BASE_PATH . '/' . $path)) {
		if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
		file_put_contents(BASE_PATH . '/' . $path, $bytes);
	}
	$db->query('INSERT IGNORE INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (?, ?, ?, ?, NOW())', [$client, $sha, strlen($bytes), $values['type'] ?? 'application/pdf']);
	$db->insert('librarydocument', ['clientid' => $client, 'title' => 'Katalog ' . ++$document, 'record' => $values['record'] ?? null, 'recordid' => isset($values['record']) ? 1 : null, 'readers' => $values['readers'] ?? null,
		'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
	$db->insert('libraryversion', ['clientid' => $client, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'katalog.pdf', 'contenttype' => $values['type'] ?? 'application/pdf', 'size' => $values['size'] ?? strlen($bytes),
		'sha256' => $sha, 'status' => 'ok', 'withdrawn' => $values['withdrawn'] ?? null, 'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
	return (int)$db->lastInsertId();
};
foreach ([[7, 'EUR'], [7, 'CHF'], [8, 'EUR']] as $index => [$client, $code]) $db->insert('currency', ['clientid' => $client, 'code' => $code, 'name' => $code, 'symbol' => $code, 'ordering' => $index] + $required('currency'));
$item = static function (int $id, string $number, int $manufacturer = 3, int $client = 7) use ($db, $required): void {
	$db->insert('item', ['id' => $id, 'clientid' => $client, 'sku' => 'A-' . $id, 'title' => 'Artikel ' . $id, 'manufacturerid' => $manufacturer, 'manufacturersku' => $number, 'currency' => 'EUR', 'cost' => 500, 'price' => 900, 'deleted' => 0] + $required('item'));
};
foreach ([1 => 'MX-10', 2 => 'MX-12', 3 => 'MX-14', 4 => 'MX-16', 5 => 'MX-18', 6 => 'MX-20', 7 => 'MX-22', 8 => 'MX-24'] as $id => $number) $item($id, $number);
$item(9, 'OT-1', 4);
$item(10, 'MX-10', 5, 8);
$money = static fn(): array => $db->fetchAll('SELECT id, cost, price FROM item ORDER BY id');
$prices = static fn(): array => [(int)$db->fetchOne('SELECT COUNT(*) FROM pricelist'), (int)$db->fetchOne('SELECT COUNT(*) FROM itemprice'), (int)$db->fetchOne('SELECT COUNT(*) FROM itemsupplier')];
$before = $money();

// --- Format rules: the fixed schema, never a purchase or sales price --------------------------------------------------
$rule = ['version' => 1, 'area' => 'pricelist', 'basis' => 'net', 'currency' => 'EUR', 'priceunit' => 1,
	'columns' => ['manufacturersku' => [' Codice '], 'listprice' => ['Listino 2028'], 'levy' => ['RAEE'], 'title' => ['Descrizione']]];
$checked = Items_Service_SourceFormat::check($rule);
check($checked['columns'] === ['manufacturersku' => ['Codice'], 'listprice' => ['Listino 2028'], 'levy' => ['RAEE'], 'title' => ['Descrizione']] && array_keys($checked) === ['version', 'area', 'basis', 'currency', 'priceunit', 'number', 'columns'] && $checked['number'] === null, 'The checked rule ' . json_encode($checked));
// A rule may name the number format of its amounts (KO 29.12.): a decimal and a different thousands sign.
check(Items_Service_SourceFormat::check(['number' => ['decimal' => ',', 'thousands' => '.']] + $rule)['number'] === ['decimal' => ',', 'thousands' => '.'] && Items_Service_SourceFormat::check(['number' => ['decimal' => '.', 'thousands' => "'"]] + $rule)['number'] === ['decimal' => '.', 'thousands' => "'"], 'A rule with a number format');
check(Items_Service_SourceFormat::check(['currency' => null] + $rule)['currency'] === null && Items_Service_SourceFormat::check(['columns' => ['sku' => ['Art.-Nr.'], 'listprice' => ['Preis']]] + $rule)['columns'] === ['sku' => ['Art.-Nr.'], 'listprice' => ['Preis']], 'A rule without currency, with the own item number');
$columns = $rule['columns'];
foreach ([['version' => 2], ['version' => '1'], ['area' => 'item'], ['basis' => 'gross'], ['basis' => null], ['priceunit' => 5], ['priceunit' => '1'], ['currency' => 'eur'], ['currency' => 'EURO'], ['formula' => 'x'],
	['columns' => []], ['columns' => ['manufacturersku' => ['Codice']]], ['columns' => ['listprice' => ['Listino']]], ['columns' => ['cost' => ['EK']] + $columns], ['columns' => ['price' => ['VK']] + $columns],
	['columns' => ['discount' => ['Sconto']] + $columns], ['columns' => ['listprice' => ['Listino', 'codice']] + $columns], ['columns' => ['listprice' => ['']] + $columns], ['columns' => ['listprice' => ['  ']] + $columns],
	['columns' => ['listprice' => array_map(static fn($n) => "Listino $n", range(1, 11))] + $columns], ['columns' => ['listprice' => ['a' => 'Listino']] + $columns], ['columns' => ['listprice' => 'Listino'] + $columns],
	['columns' => ['listprice' => ["Listino\x01"]] + $columns], ['columns' => ['listprice' => [str_repeat('x', 256)]] + $columns], ['columns' => ['listprice' => [1]] + $columns],
	['number' => 'de'], ['number' => ['decimal' => ',', 'thousands' => ',']], ['number' => ['decimal' => ';', 'thousands' => '.']], ['number' => ['decimal' => ',', 'thousands' => '_']], ['number' => ['decimal' => ',']],
	['number' => ['thousands' => '.', 'decimal' => ',']], ['number' => ['decimal' => ',', 'thousands' => '.', 'x' => 1]], ['number' => ['decimal' => ',', 'thousands' => null]]] as $change) {
	check(fails(static fn() => Items_Service_SourceFormat::check(array_merge($rule, $change))) === 'ITEMS_SOURCE_RULE', 'Refused rule ' . json_encode($change));
}
$as(71);
$formats = new Items_Service_SourceFormat();
$first = $formats->save(3, 'Listino', $rule);
check($formats->save(3, ' Listino ', ['columns' => ['manufacturersku' => ['Codice'], 'listprice' => ['Listino 2028'], 'levy' => ['RAEE'], 'title' => ['Descrizione']]] + $rule) === $first, 'The same rule again gives its revision');
check(fails(static fn() => $formats->rule($first, 'pricelist')) === 'ITEMS_SOURCE_RULE_NOT_FOUND', 'An unreviewed rule is not used');
$formats->review($first);
$formats->review($first);
check($formats->rule($first, 'pricelist')['rule'] === $checked && $formats->rule($first, 'pricelist')['revision'] === 1 && $db->fetchOne('SELECT reviewedby FROM sourceformat WHERE id = ?', [$first]) === '71', 'Reviewed by the user, once');
$second = $formats->save(3, 'Listino', ['currency' => null] + $rule);
check($second !== $first && $db->fetchCol('SELECT revision FROM sourceformat WHERE name = ? ORDER BY revision', ['Listino']) === ['1', '2'] && $formats->rule($first, 'pricelist')['rule'] === $checked, 'A changed rule is the next revision; the first stays');
check(fails(static fn() => $formats->save(5, 'Listino', $rule)) === 'ITEMS_SOURCE_MANUFACTURER' && fails(static fn() => $formats->save(99, 'Listino', $rule)) === 'ITEMS_SOURCE_MANUFACTURER', 'A rule for a manufacturer of another tenant or none');
check(fails(static fn() => $formats->save(3, ' ', $rule)) === 'ITEMS_SOURCE_RULE_NAME' && fails(static fn() => $formats->save(3, str_repeat('n', 129), $rule)) === 'ITEMS_SOURCE_RULE_NAME', 'A rule needs a name');
check(array_column($formats->rules(3), 'revision') === ['2', '1'] && $formats->rules(4) === [], 'The rules of a manufacturer, latest first');
$as(81);
check(fails(static fn() => (new Items_Service_SourceFormat())->rule($first, 'pricelist')) === 'ITEMS_SOURCE_RULE_NOT_FOUND' && (new Items_Service_SourceFormat())->rules() === [], 'Another tenant sees no rule');
check(fails(static fn() => (new Items_Service_SourceFormat())->remove($first)) === 'ITEMS_SOURCE_RULE_NOT_FOUND', 'Another tenant removes no rule');
$as(75);
foreach ([static fn() => (new Items_Service_SourceFormat())->save(3, 'Listino', $rule), static fn() => (new Items_Service_SourceFormat())->review($second), static fn() => (new Items_Service_SourceFormat())->rule($first, 'pricelist'),
	static fn() => (new Items_Service_SourceFormat())->remove($first)] as $call) check(fails($call) === 'MESSAGES_ACCESS_DENIED', 'Rules without the edit right for purchase prices');
check((new Items_Service_SourceFormat())->rules() === [], 'Price rules are not listed without the edit right for purchase prices');
$as(71);
// A rule changed in the database is no longer the reviewed one.
$db->query("UPDATE sourceformat SET mapping_json = REPLACE(mapping_json, 'RAEE', 'IVA') WHERE id = ?", [$first]);
check(fails(static fn() => $formats->rule($first, 'pricelist')) === 'ITEMS_SOURCE_RULE_NOT_FOUND', 'A changed rule is refused');
$db->query("UPDATE sourceformat SET mapping_json = REPLACE(mapping_json, 'IVA', 'RAEE') WHERE id = ?", [$first]);

// --- A price list document read by the worker -------------------------------------------------------------------------
$columns = [20, 60, 100, 140];
$catalog = PdfTableFixtures::pdf([
	array_merge([[20, 20, 'Preisliste Kaelte 2028']], PdfTableFixtures::table($columns, 40, [['Codice', 'Descrizione', 'Listino 2028', 'RAEE'], ['MX-10', 'Kuehler', '1250,00', null], ['MX-12', 'Kuehler', '980,50', '2,50'],
		['MX-14', 'Kuehler', 'auf Anfrage', null], ['MX-16', 'Kuehler', '-5', null], ['MX-99', 'Fremd', '10', null], [null, 'Ohne', '15', null], ['MX-18', 'Kuehler', '100', null], ['MX-18', 'Kuehler', '110', null],
		['MX-12', 'Kuehler', '980,50', '2,50'], ['MX-22', 'Kuehler', 'ab 120,00', null]])),
	PdfTableFixtures::table($columns, 40, [['MX-20', 'Kuehler', '300', '1,00'], ['MX-24', 'Kuehler', '', null]]),
	PdfTableFixtures::table([20, 70, 120], 40, [['Modell', 'MX-10', 'MX-12'], ['Leistung kW', '10', '12'], ['Gewicht kg', '95', '98']]),
]);
$source = new Items_Service_Source();
$job = $source->create('Preisliste 2028', 3);
$catalogVersion = $version(7, $catalog);
$file = $source->capture($job, $catalogVersion);
$sheet = ['title' => 'Kälte 2028', 'version' => '2028', 'pricedate' => '2028-01-01', 'currency' => 'CHF'];
$sources = new Items_Service_SourcePrices();
check(fails(static fn() => $sources->preview($file, $first, $sheet)) === 'ITEMS_SOURCE_UNREAD', 'A file not read yet gives no prices');
$run = (new Items_Service_SourceWorker($db))->run(60);
check($run['done'] === 1 && $db->fetchOne('SELECT state FROM sourcejobfile WHERE id = ?', [$file]) === 'done', 'The worker read the list: ' . json_encode($run));

// The preview: only the table whose headers the rule names (over both its pages), never the table with models as columns;
// rows held back with their reason, the rest as in the price list import; nothing written.
$preview = $sources->preview($file, $first, $sheet);
check($preview['tables'] === [['table' => 1, 'pages' => [1, 2], 'state' => 'used'], ['table' => 2, 'pages' => [3], 'state' => 'columns']], 'Tables chosen by the rule: ' . json_encode($preview['tables']));
check(array_map(static fn($row) => [$row['line'], $row['page'], $row['identifier'], $row['reason']], $preview['held']) === [[3, 1, 'MX-14', 'decimal'], [4, 1, 'MX-16', 'price_negative'], [6, 1, '', 'identifier'], [10, 1, 'MX-22', 'decimal']]
	&& $preview['heldcount'] === 4, 'Rows held back: ' . json_encode($preview['held']));
check(array_map(static fn($p) => [$p['line'], $p['itemid'], $p['amount'], $p['levy'], $p['state'], $p['duplicates']], $preview['prices']) === [[1, 1, '1250.0000', null, 'new', []], [2, 2, '980.5000', '2.5000', 'new', [9]], [11, 6, '300.0000', '1.0000', 'new', []]],
	'Prices: ' . json_encode($preview['prices']));
check(array_map(static fn($row) => [$row['line'], $row['reason']], $preview['conflicts']) === [[7, 'duplicate_identity'], [8, 'duplicate_identity']] && array_column($preview['missing'], 'line') === [5] && $preview['summary']['empty'] === 1,
	'Conflicts, rows without item and without price: ' . json_encode([$preview['conflicts'], $preview['missing'], $preview['summary']]));
check($preview['sources'][11] === ['page' => 2, 'table' => 1, 'row' => 11] && $preview['sources'][1] === ['page' => 1, 'table' => 1, 'row' => 1], 'Each line keeps its page, table and row: ' . json_encode($preview['sources']));
check($preview['header'] === ['title' => 'Kälte 2028', 'manufacturerid' => 3, 'version' => '2028', 'pricedate' => '2028-01-01', 'currency' => 'EUR', 'priceunit' => 1] && !$preview['partial'] && !$preview['gross'] && $preview['summary']['unlisted'] === 5,
	'The header comes from the rule (currency, unit, manufacturer), title, version and date from the user: ' . json_encode([$preview['header'], $preview['summary']]));
check($prices() === [0, 0, 0] && $money() === $before, 'The preview wrote something');

// Another list of the same version (its spreadsheet) with another price for an item: that row is held back, neither price
// is chosen; after the spreadsheet is withdrawn it imports (KO 28.12.).
$lists = new Items_Service_PriceList();
$spreadsheet = [['manufacturersku' => 'MX-10', 'listprice' => '1200', '_line' => 2], ['manufacturersku' => 'MX-12', 'listprice' => '980,50', 'levy' => '2,50', '_line' => 3]];
$header = $preview['header'];
$excel = $lists->save($spreadsheet, $header, str_repeat('a', 64), 'listino.xlsx', $lists->preview($spreadsheet, $header, str_repeat('a', 64))['fingerprint']);
$twin = $sources->preview($file, $first, $sheet);
check(array_map(static fn($row) => [$row['line'], $row['reason'], $row['lists'] ?? null], $twin['conflicts']) === [[1, 'version_price', ['Kälte 2028 2028']], [7, 'duplicate_identity', null], [8, 'duplicate_identity', null]]
	&& array_column($twin['prices'], 'itemid') === [2, 6] && $twin['prices'][0]['state'] === 'unchanged', 'Another file of the same version with another price: ' . json_encode([$twin['conflicts'], $twin['prices']]));
check(fails(static fn() => $sources->save($file, $first, $sheet, $preview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED' && $prices()[0] === 1, 'A preview from before the other list was saved');
$lists->withdraw($excel['pricelistid']);
$preview = $sources->preview($file, $first, $sheet);
check(!array_filter($preview['conflicts'], static fn($row) => $row['reason'] === 'version_price') && array_column($preview['prices'], 'itemid') === [1, 2, 6], 'After the other list is withdrawn the row imports');

// Saving: the same reading under the lock; a changed header or rule is another preview.
check(fails(static fn() => $sources->save($file, $first, ['version' => '2028b'] + $sheet, $preview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED' && $prices()[0] === 1, 'Another header was saved under the preview');
check(fails(static fn() => $sources->save($file, $second, $sheet, $preview['fingerprint'])) === 'ITEMS_SOURCE_RULE_NOT_FOUND', 'An unreviewed revision is used');
$logged = static fn(?int $log, int $of): ?array => ($row = $db->fetchRow('SELECT format, areas, counts, sha256, clientid FROM productimportlog WHERE id = ?', [(int)$log]))
	&& $row['clientid'] === '7' && $row['sha256'] === $db->fetchOne('SELECT sha256 FROM sourcejobfile WHERE id = ?', [$of])
	? [$row['format'], $row['areas'], $row['counts'], $db->fetchCol('SELECT itemid FROM productimportitem WHERE clientid = 7 AND logid = ? ORDER BY itemid', [(int)$log])] : null;
$entries = static fn(): int => (int)$db->fetchOne('SELECT COUNT(*) FROM productimportlog');
// B2: the spreadsheet list above keeps no log entry; the take-over keeps one with exactly its priced items.
check($entries() === 0, 'A price list from a spreadsheet was logged');
$saved = $sources->save($file, $first, $sheet, $preview['fingerprint']);
check($logged($saved['log'], $file) === ['source', 'pricelist', '{"sourcePrices":' . ($saved['new'] + $saved['changed'] + $saved['unchanged']) . '}', ['1', '2', '6']] && $entries() === 1,
	'The price take-over is logged with its items: ' . json_encode($logged($saved['log'], $file)));
$list = $db->fetchRow('SELECT title, manufacturerid, version, pricedate, currency, priceunit, filename, sha256, state FROM pricelist WHERE id = ?', [$saved['pricelistid']]);
check($list === ['title' => 'Kälte 2028', 'manufacturerid' => '3', 'version' => '2028', 'pricedate' => '2028-01-01', 'currency' => 'EUR', 'priceunit' => '1', 'filename' => 'katalog.pdf', 'sha256' => hash('sha256', $catalog), 'state' => 'active'], 'The list with the document as source: ' . json_encode($list));
check($db->fetchAll('SELECT itemid, type, amount FROM itemprice WHERE pricelistid = ? ORDER BY itemid, type', [$saved['pricelistid']]) === [['itemid' => '1', 'type' => 'listprice', 'amount' => '1250.0000'], ['itemid' => '2', 'type' => 'levy', 'amount' => '2.5000'],
	['itemid' => '2', 'type' => 'listprice', 'amount' => '980.5000'], ['itemid' => '6', 'type' => 'levy', 'amount' => '1.0000'], ['itemid' => '6', 'type' => 'listprice', 'amount' => '300.0000']], 'The prices taken over');
// E-2: list prices only; purchase price, sales price and supplier prices of the items stay as they were.
check($money() === $before && $prices()[2] === 0, 'A list price changed a purchase, sales or supplier price: ' . json_encode($money()));
check(fails(static fn() => $sources->save($file, $first, $sheet, $preview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED' && $entries() === 1, 'The same preview saved twice');
$again = $sources->preview($file, $first, $sheet);
check($again['summary']['known'] && $again['summary']['unchanged'] === 3 && array_column($again['shown'], 'itemid') === [2], 'The same document again: known, nothing changes, only the hint on the double row stays shown: ' . json_encode([$again['summary'], $again['shown']]));

// --- The document, its state and the rights again ---------------------------------------------------------------------
$db->update('sourcejobfile', ['state' => 'partial', 'error' => 'scan'], ['id = ?' => $file]);
$partial = $sources->preview($file, $first, $sheet);
check($partial['partial'] && $partial['summary']['unlisted'] === null, 'A document not read to its end says nothing about items it does not name');
$db->update('sourcejobfile', ['state' => 'failed', 'error' => 'defect'], ['id = ?' => $file]);
check(fails(static fn() => $sources->preview($file, $first, $sheet)) === 'ITEMS_SOURCE_UNREAD', 'A failed file gives no prices');
$db->update('sourcejobfile', ['state' => 'done', 'error' => null], ['id = ?' => $file]);
$knowledge = (int)$db->fetchOne('SELECT knowledgeid FROM libraryversion WHERE id = ?', [$catalogVersion]);
$db->insert('librarycontent', ['clientid' => 7, 'sha256' => str_repeat('b', 64), 'size' => 1, 'contenttype' => 'application/pdf', 'created' => '2026-01-02 10:00:00']);
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => $knowledge, 'filename' => 'katalog-2.pdf', 'contenttype' => 'application/pdf', 'size' => 1, 'sha256' => str_repeat('b', 64), 'status' => 'ok', 'revision' => 2,
	'created' => '2026-01-02 10:00:00', 'createdby' => 71, 'modified' => '2026-01-02 10:00:00', 'modifiedby' => 71]);
$later = (int)$db->lastInsertId();
check(fails(static fn() => $sources->preview($file, $first, $sheet)) === 'ITEMS_SOURCE_OUTDATED', 'A version followed by a later one of its document');
$db->update('libraryversion', ['withdrawn' => '2026-01-03 10:00:00'], ['id = ?' => $later]);
check($sources->preview($file, $first, $sheet)['fingerprint'] !== '', 'A withdrawn later version does not count');
$db->update('libraryversion', ['withdrawn' => '2026-01-03 10:00:00'], ['id = ?' => $catalogVersion]);
check(fails(static fn() => $sources->preview($file, $first, $sheet)) === 'ITEMS_SOURCE_WITHDRAWN', 'A withdrawn version gives no prices');
$db->update('libraryversion', ['withdrawn' => null], ['id = ?' => $catalogVersion]);
$db->insert('manufacturer', ['id' => 6, 'name' => 'Hersteller 6', 'clientid' => 7, 'deleted' => 0] + $required('manufacturer'));
$other = $formats->save(6, 'Andere', $rule);
$formats->review($other);
check(fails(static fn() => $sources->preview($file, $other, $sheet)) === 'ITEMS_SOURCE_RULE_MANUFACTURER', 'A rule of another manufacturer than the case');
$none = $formats->save(3, 'Leer', ['columns' => ['manufacturersku' => ['Artikel'], 'listprice' => ['Preis']]] + $rule);
$formats->review($none);
check(fails(static fn() => $sources->preview($file, $none, $sheet)) === 'ITEMS_SOURCE_NO_TABLE', 'No table fits the rule: none is chosen');
check(fails(static fn() => $sources->preview(999999, $first, $sheet)) === 'ITEMS_SOURCE_NOT_FOUND' && fails(static fn() => $sources->preview($file, 999999, $sheet)) === 'ITEMS_SOURCE_RULE_NOT_FOUND', 'Unknown file or rule');
check(fails(static fn() => $sources->preview($file, $first, ['pricedate' => '2028-02-30'] + $sheet)) === 'ITEMS_PRICELIST_DATE', 'The header is checked as in the price list import');
$as(73);
check(fails(static fn() => (new Items_Service_SourcePrices())->preview($file, $first, $sheet)) === 'ITEMS_SOURCE_NOT_FOUND', 'Staff who do not read the document get no prices');
$as(75);
check(fails(static fn() => (new Items_Service_SourcePrices())->preview($file, $first, $sheet)) === 'MESSAGES_ACCESS_DENIED', 'Without the edit right for purchase prices');
$as(81);
check(fails(static fn() => (new Items_Service_SourcePrices())->preview($file, $first, $sheet)) === 'ITEMS_SOURCE_RULE_NOT_FOUND', 'Another tenant uses no rule of the tenant');
$as(71);
$formats->remove($first);
check(fails(static fn() => $sources->preview($file, $first, $sheet)) === 'ITEMS_SOURCE_RULE_NOT_FOUND' && fails(static fn() => $formats->remove($first)) === 'ITEMS_SOURCE_RULE_NOT_FOUND', 'A removed rule is not used');

// --- Unclear cells, tables with two columns for one field, gross headers (the reading of the rows) ----------------------
$column = static fn(int $index, string $title): array => ['column' => $index, 'x0' => 100.0 * $index, 'x1' => 100.0 * $index + 90, 'header' => [$title], 'title' => $title];
$cell = static fn(?int $index, string $text, string $state = 'ok', ?array $box = null): array => ['id' => 'x', 'column' => $index, 'text' => $text, 'page' => 4, 'box' => $box ?? [100.0 * $index + 5, 0, 100.0 * $index + 50, 9], 'state' => $state];
$tables = [['table' => 1, 'pages' => [4], 'continued' => false, 'columns' => [$column(0, 'Codice'), $column(1, 'Listino 2028'), $column(2, 'Note')], 'rows' => [
	['row' => 1, 'page' => 4, 'cells' => [$cell(0, 'MX-10'), $cell(1, '10', 'unclear')]],
	['row' => 2, 'page' => 4, 'cells' => [$cell(0, 'MX-12'), $cell(null, '12 Hinweis', 'unclear', [105, 0, 280, 9])]],
	['row' => 3, 'page' => 4, 'cells' => [$cell(0, 'MX-14'), $cell(1, '14'), $cell(null, 'a b', 'unclear', [205, 0, 290, 9])]],
	['row' => 4, 'page' => 4, 'cells' => [$cell(0, 'MX-16', 'unclear'), $cell(1, '16')]],
	['row' => 5, 'page' => 4, 'cells' => [$cell(0, str_repeat('M', 256)), $cell(1, '18')]],
	['row' => 6, 'page' => 4, 'cells' => [$cell(0, 'MX-20'), $cell(1, '20 EUR')]],
	['row' => 7, 'page' => 4, 'cells' => [$cell(0, 'MX-22'), $cell(1, '1.250,00')]],
]], ['table' => 2, 'pages' => [5], 'continued' => false, 'columns' => [$column(0, 'Codice'), $column(1, 'Listino 2028'), $column(2, 'Listino  2028')], 'rows' => [['row' => 1, 'page' => 5, 'cells' => [$cell(0, 'MX-30'), $cell(1, '1')]]]],
['table' => 3, 'pages' => [6], 'continued' => false, 'columns' => [$column(0, 'CODICE'), $column(1, 'listino 2028 lordo')], 'rows' => [['row' => 1, 'page' => 6, 'cells' => [$cell(0, 'MX-40'), $cell(1, '1')]]]]];
$gross = ['columns' => ['manufacturersku' => ['Codice'], 'listprice' => ['Listino 2028', 'Listino 2028 lordo']]] + $rule;
[$rows, $held, $used, $lines, $grossHint] = Items_Service_SourcePrices::rows($tables, Items_Service_SourceFormat::check($gross));
check(array_map(static fn($row) => [$row['line'], $row['identifier'] === str_repeat('M', 255) ? 'long' : $row['identifier'], $row['reason']], $held) === [[1, 'MX-10', 'unclear'], [2, 'MX-12', 'unclear'], [4, 'MX-16', 'unclear'], [5, 'long', 'text'], [6, 'MX-20', 'decimal_currency'], [7, 'MX-22', 'decimal_unformatted']],
	'Unclear cells, long texts and amounts that are no plain number are held back: ' . json_encode($held));
check(array_column($rows, 'manufacturersku') === ['MX-14', 'MX-40'] && array_column($used, 'state') === ['used', 'ambiguous', 'used'] && $grossHint && $lines[3] === ['page' => 4, 'table' => 1, 'row' => 3],
	'An unclear cell outside the columns read does not count; two columns for one field make a table unusable; a gross header is named: ' . json_encode([$rows, $used, $grossHint]));

// Thousands signs only under the number format of the rule (KO 29.12., TST 3a/4a/4b on the PDF path): "1.250,00" was
// held back as decimal_thousands before; now a rule naming decimal comma and thousands point takes it as 1250.00, and the
// price list import gets the plain amount. Without a format it stays held back (above, decimal_unformatted); forms that
// do not fit exactly or are ambiguous stay held back with their reason, and nothing is guessed.
$amounts = static function(?array $number, array $cells) use ($column, $cell, $rule): array {
	$rows = [];
	foreach (array_values($cells) as $index => $text) $rows[] = ['row' => $index + 1, 'page' => 4, 'cells' => [$cell(0, 'N-' . ($index + 1)), $cell(1, $text)]];
	[$taken, $held] = Items_Service_SourcePrices::rows([['table' => 1, 'pages' => [4], 'continued' => false, 'columns' => [$column(0, 'Codice'), $column(1, 'Listino 2028')], 'rows' => $rows]],
		Items_Service_SourceFormat::check(['number' => $number, 'columns' => ['manufacturersku' => ['Codice'], 'listprice' => ['Listino 2028']]] + $rule));
	return array_column($taken, 'listprice', 'manufacturersku') + array_column($held, 'reason', 'identifier');
};
$german = $amounts(['decimal' => ',', 'thousands' => '.'], ['1.250,00', '12.345.678,90', '980,50', '300', '1.250,5', '1.250', '1,250', '1.250.000', '1.25,00', '1,250.00', '1250.00', '1 250,00', '1.250,00 €', 'ab 1.250,00', '-1.250,00', '1.250,00/1.300,00']);
check($german === ['N-1' => '1250.00', 'N-2' => '12345678.90', 'N-3' => '980.50', 'N-4' => '300', 'N-5' => '1250.5', 'N-6' => 'decimal_ambiguous', 'N-7' => 'decimal_ambiguous', 'N-8' => 'decimal_format',
	'N-9' => 'decimal_format', 'N-10' => 'decimal_format', 'N-11' => 'decimal_format', 'N-12' => 'decimal_format', 'N-13' => 'decimal_currency', 'N-14' => 'decimal', 'N-15' => 'price_negative', 'N-16' => 'decimal'],
	'Amounts under decimal comma and thousands point: exact groups with decimals are taken, the rest held back with its reason: ' . json_encode($german));
// A rule that names the apostrophe or the space as thousands sign also groups whole amounts with it, strictly in threes
// (KO 29.12., E-7 F2: prices too); under any other rule or none such a number stays held back, without a rule as no
// number or one with an unnamed thousands sign.
$swiss = $amounts(['decimal' => '.', 'thousands' => "'"], ["1'250.00", "1\u{2019}250.00", '980.50', '980,50', "1'250", "1'25.00", "12'50"]);
$spaced = $amounts(['decimal' => ',', 'thousands' => ' '], ["1 250,00", "1\u{a0}250,00", "1\u{202f}250,00", '1.250,00', '1 250', '1 2500']);
$other = $amounts(['decimal' => '.', 'thousands' => ','], ["1'250", '1 250']);
$none = $amounts(null, ["1'250", '1 250']);
check($swiss === ['N-1' => '1250.00', 'N-2' => '1250.00', 'N-3' => '980.50', 'N-5' => '1250', 'N-4' => 'decimal_format', 'N-6' => 'decimal_format', 'N-7' => 'decimal_format']
	&& $spaced === ['N-1' => '1250.00', 'N-2' => '1250.00', 'N-3' => '1250.00', 'N-5' => '1250', 'N-4' => 'decimal_format', 'N-6' => 'decimal_format']
	&& $other === ['N-1' => 'decimal_format', 'N-2' => 'decimal_format'] && $none === ['N-1' => 'decimal', 'N-2' => 'decimal_unformatted'],
	'Apostrophe and space as thousands sign, also typographic, no-break and in whole amounts, only under a rule naming them: ' . json_encode([$swiss, $spaced, $other, $none]));

// Every reason a row is held back for has its text in every language.
foreach (['de_DE', 'en_US'] as $language) {
	$texts = require $root . '/languages/' . $language . '/items/import.php';
	check(!array_diff(array_map(static fn($reason) => 'ITEMS_IMPORT_REASON_' . $reason, Items_Service_SourcePrices::REASONS), array_keys($texts)), "A reason without its text in $language");
}

echo 'PASS: ' . $checks . " source price checks on isolated MariaDB (rules, review, rights, tables, held rows, preview, same version, saving, E-2, document state)\n";
