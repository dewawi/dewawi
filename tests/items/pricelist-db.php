<?php

// Run with: python3 tests/items/pricelist-db.py (isolated MariaDB only).
// Items_Service_PriceList: manufacturer price lists with rights, header checks, matching, preview, saving under the import
// lock, fingerprint, withdrawal and tenant isolation.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-pricelist-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/pricelist-db.py\n";
	exit;
}

error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require_once $root . '/vendor/autoload.php';

spl_autoload_register(static function(string $class) use ($root): void {
	if($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) {
		require_once $path;
		return;
	}
	$parts = explode('_', $class);
	if(count($parts) < 3) return;
	$module = array_shift($parts);
	$base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
	$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
	if(is_file($path)) require_once $path;
});
$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}
function refused(callable $call, string $class, string $message): bool
{
	try {
		$call();
	} catch(Throwable $error) {
		return $error instanceof $class && $error->getMessage() === $message;
	}
	return false;
}
// The reasons of a refused list: [line, field, reason] of each error.
function reasons(callable $call): array
{
	try {
		$call();
	} catch(Items_Service_ImportValidation $error) {
		return array_map(static fn($e) => [$e['record'], $e['field'], $e['reason']], $error->report()['errors']);
	}
	return [];
}

$socket = $argv[1];
$bootstrap = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bootstrap->exec('CREATE DATABASE dewawi_pricelist_test');
$bootstrap = null;
$config = ['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_pricelist_test', 'charset' => 'utf8mb4'];
$adapter = new Zend_Db_Adapter_Pdo_Mysql($config);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['client', 'item', 'permission', 'itemalias', 'itemsupplier', 'manufacturer', 'currency', 'pricelist', 'itemprice'] as $table) {
	if(!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)
		&& !preg_match('/CREATE TABLE `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
foreach([7, 8, 9] as $id) $adapter->insert('client', ['id' => $id, 'parentid' => $id === 9 ? 7 : 0]);
$tenant = static function(int $client = 7, int $user = 42): void {
	Zend_Registry::set('Client', ['id' => $client, 'parentid' => $client === 9 ? 7 : 0, 'modules' => $client === 9 ? ['items' => 7] : []]);
	Zend_Registry::set('User', ['id' => $user, 'clientid' => $client]);
};
$tenant();
$adapter->insert('manufacturer', ['id' => 3, 'name' => 'Kälte AG', 'clientid' => 7]);
$adapter->insert('manufacturer', ['id' => 4, 'name' => 'Andere GmbH', 'clientid' => 7]);
$adapter->insert('manufacturer', ['id' => 5, 'name' => 'Gelöscht', 'clientid' => 7, 'deleted' => 1]);
$adapter->insert('manufacturer', ['id' => 9, 'name' => 'Fremd', 'clientid' => 8]);
foreach([['EUR', 7, 1], ['CHF', 7, 2], ['USD', 8, 1], ['GBP', 9, 1]] as [$code, $client, $ordering]) $adapter->insert('currency', ['code' => $code, 'name' => $code, 'symbol' => $code, 'ordering' => $ordering, 'clientid' => $client]);
$item = static function(int $id, array $values = []) use ($adapter): void {
	$adapter->insert('item', $values + ['id' => $id, 'sku' => 'A-' . $id, 'title' => 'Artikel ' . $id, 'catid' => 0, 'parentid' => 0, 'shopid' => 0, 'clientid' => 7, 'manufacturerid' => 3, 'manufacturersku' => 'M-' . $id,
		'currency' => 'EUR', 'cost' => 11.5, 'price' => 99, 'lifecycle' => 'active']);
};
$item(1, ['gtin' => '4006381333931']);
$item(2);
$item(3, ['manufacturerid' => 4, 'manufacturersku' => 'M-1']); // the same number at another manufacturer
$item(4, ['currency' => 'CHF']);
$item(5, ['manufacturersku' => 'DUP']);
$item(6, ['manufacturersku' => 'DUP']);
$item(7, ['deleted' => 1]);
$item(8, ['clientid' => 8, 'manufacturerid' => 9]);
$item(9);
$item(10, ['gtin' => '4006381333931']);
$item(11, ['manufacturerid' => 0, 'manufacturersku' => '']);
$item(12, ['clientid' => 9, 'manufacturerid' => 0]);
$adapter->insert('itemalias', ['clientid' => 7, 'itemid' => 2, 'type' => 'manufacturersku', 'value' => 'OLD-2', 'created' => '2026-12-01 08:00:00']);
$adapter->insert('itemalias', ['clientid' => 7, 'itemid' => 9, 'type' => 'manufacturersku', 'value' => 'GONE-9', 'created' => '2026-12-01 08:00:00', 'deleted' => 1]);
$itemState = static fn(): array => $adapter->fetchAll('SELECT * FROM item ORDER BY id');
$items = $itemState();
$permission = static function(array $items) use ($adapter): void {
	$adapter->delete('permission', 'userid = 42');
	$adapter->insert('permission', ['userid' => 42, 'items' => json_encode($items), 'clientid' => 7]);
};

$csv = static fn(array $lines): string => implode("\r\n", $lines) . "\r\n";
$read = static function(string $bytes, string $name = 'liste.csv'): array {
	$reader = Items_Service_PriceList::reader();
	$workbook = Items_Service_CsvImport::workbook($bytes, $name, ';', '"', 'pricelist', [Items_Service_PriceList::class, 'known'], $reader);
	$sheet = $reader->mapping($workbook)['pricelist'];
	return [$reader->rows($workbook, ['pricelist' => $sheet])['pricelist'], $workbook['sheets'][$sheet]['errors'], $workbook['warnings']];
};
$header = ['title' => 'Preisliste 2027', 'manufacturerid' => '3', 'version' => 'V1', 'pricedate' => '2027-01-01', 'currency' => 'EUR', 'priceunit' => '1', 'basis' => 'net'];

// Without the edit right for purchase prices, or with it but without the edit right for items, nothing is read or written.
// Permissions without their own entry for purchase prices keep following the item rights.
$prices = new Items_Service_PriceList();
foreach([['item' => ['view', 'edit'], 'purchaseprice' => []], ['item' => ['view', 'edit'], 'purchaseprice' => ['view']], ['item' => ['view'], 'purchaseprice' => ['view', 'edit']]] as $rights) {
	$permission($rights);
	foreach([fn() => $prices->header($header), fn() => $prices->manufacturers(), fn() => $prices->preview([], [], ''), fn() => $prices->save([], [], '', '', ''), fn() => $prices->withdraw(1), fn() => $prices->next(1)] as $call)
		check(refused($call, DomainException::class, 'MESSAGES_ACCESS_DENIED'), 'Price list allowed with ' . json_encode($rights));
}
$permission(['item' => ['view'], 'purchaseprice' => ['view']]);
check($prices->lists() === [] && $prices->current([1]) === [] && $prices->history(1) === [], 'Lists hidden from the view right for purchase prices');
$permission(['item' => ['view'], 'purchaseprice' => []]);
check(refused(fn() => $prices->lists(), DomainException::class, 'MESSAGES_ACCESS_DENIED') && refused(fn() => $prices->current([1]), DomainException::class, 'MESSAGES_ACCESS_DENIED') && refused(fn() => $prices->history(1), DomainException::class, 'MESSAGES_ACCESS_DENIED'), 'Lists shown without the right for purchase prices');
$permission(['item' => ['view', 'edit'], 'purchaseprice' => ['view', 'edit']]);

// The header: a gross list is refused, every value is checked against the tenant; manufacturers and currencies are its own.
check($prices->manufacturers() === [4 => 'Andere GmbH', 3 => 'Kälte AG'], 'Manufacturers ' . json_encode($prices->manufacturers()));
check($prices->currencies() === ['EUR', 'CHF'], 'Currencies ' . json_encode($prices->currencies()));
check($prices->header($header) === ['title' => 'Preisliste 2027', 'manufacturerid' => 3, 'version' => 'V1', 'pricedate' => '2027-01-01', 'currency' => 'EUR', 'priceunit' => 1], 'Header ' . json_encode($prices->header($header)));
check($prices->header(['version' => ' ', 'title' => ' Liste '] + $header)['version'] === null, 'Empty version stored');
foreach([
	[['basis' => 'gross'], 'ITEMS_PRICELIST_GROSS'], [['basis' => 'other'], 'ITEMS_PRICELIST_GROSS'],
	[['title' => ' '], 'ITEMS_PRICELIST_TITLE'], [['title' => "Liste\x01"], 'ITEMS_PRICELIST_TITLE'], [['title' => str_repeat('ä', 256)], 'ITEMS_PRICELIST_TITLE'], [['title' => ['x']], 'ITEMS_PRICELIST_TITLE'],
	[['version' => str_repeat('v', 65)], 'ITEMS_PRICELIST_VERSION'],
	[['manufacturerid' => '9'], 'ITEMS_PRICELIST_MANUFACTURER'], [['manufacturerid' => '5'], 'ITEMS_PRICELIST_MANUFACTURER'], [['manufacturerid' => '3x'], 'ITEMS_PRICELIST_MANUFACTURER'], [['manufacturerid' => ''], 'ITEMS_PRICELIST_MANUFACTURER'],
	[['pricedate' => '2027-02-30'], 'ITEMS_PRICELIST_DATE'], [['pricedate' => '01.01.2027'], 'ITEMS_PRICELIST_DATE'], [['pricedate' => '2027-1-1'], 'ITEMS_PRICELIST_DATE'],
	[['currency' => 'USD'], 'ITEMS_PRICELIST_CURRENCY'], [['currency' => 'eur'], 'ITEMS_PRICELIST_CURRENCY'],
	[['priceunit' => '5'], 'ITEMS_PRICELIST_UNIT'], [['priceunit' => '1.0'], 'ITEMS_PRICELIST_UNIT'],
] as [$change, $message]) check(refused(fn() => $prices->header($change + $header), DomainException::class, $message), 'Header accepted ' . json_encode($change));
$header = $prices->header($header);

// Unreadable rows block the list before any item is read: negative, unreadable or over-precise prices, rows without number.
foreach([
	[['manufacturersku;listprice', 'M-1;-1'], [[2, 'listprice', 'price_negative']]],
	[['manufacturersku;listprice', 'M-1;1.234,50'], [[2, 'listprice', 'decimal_thousands']]],
	[['manufacturersku;listprice', 'M-1;1,23456'], [[2, 'listprice', 'decimal']]],
	[['manufacturersku;listprice', 'M-1;12 EUR'], [[2, 'listprice', 'decimal_currency']]],
	[['manufacturersku;sku;listprice', ';;5'], [[2, 'manufacturersku', 'required']]],
	// The GTIN only cross-checks a match: a row with the GTIN of an item but no part number or SKU matches nothing.
	[['manufacturersku;sku;gtin;listprice', ';;4006381333931;5'], [[2, 'manufacturersku', 'required']]],
	[['manufacturersku;listprice;levy', 'M-1;5;-1'], [[2, 'levy', 'levy_negative']]],
	[['manufacturersku;listprice;levy', 'M-1;5;1,23456'], [[2, 'levy', 'decimal']]],
] as [$lines, $expected]) {
	[$rows, $errors] = $read($csv($lines));
	check(reasons(fn() => $prices->preview($rows, $header, str_repeat('a', 64), $errors)) === $expected, 'Refused rows ' . json_encode([$lines, reasons(fn() => $prices->preview($rows, $header, str_repeat('a', 64), $errors))]));
}
// One item named twice with other prices: both rows are held back with each other's line, none is chosen and the rest of
// the list stays importable; rows that differ only in a column that is not taken count once.
[$rows, $errors] = $read($csv(['manufacturersku;sku;listprice', 'M-1;;5', ';a-1;6', 'M-2;;7']));
$twice = $prices->preview($rows, $header, str_repeat('a', 64), $errors);
check($twice['conflicts'] === [['line' => 2, 'identifier' => 'M-1', 'reason' => 'duplicate_identity', 'lines' => [3]], ['line' => 3, 'identifier' => 'a-1', 'reason' => 'duplicate_identity', 'lines' => [2]]]
	&& array_column($twice['prices'], 'itemid') === [2] && $twice['summary']['conflicts'] === 2, 'One item with two prices ' . json_encode([$twice['conflicts'], $twice['prices']]));
check(array_map(static fn($row) => [$row['line'], $row['reason'], $row['lines']], $twice['open']) === [[2, 'duplicate_identity', [3]], [3, 'duplicate_identity', [2]]], 'Open rows of one item with two prices ' . json_encode($twice['open']));
[$rows, $errors] = $read($csv(['manufacturersku;sku;listprice;title', 'M-1;;5;Kühler', ';a-1;5,00;Kühler, andere Schreibweise']));
$twice = $prices->preview($rows, $header, str_repeat('a', 64), $errors);
check(array_map(static fn($p) => [$p['line'], $p['itemid'], $p['duplicates']], $twice['prices']) === [[2, 1, [3]]] && $twice['conflicts'] === [] && $twice['summary']['duplicates'] === 1, 'One item with the same price twice ' . json_encode($twice['prices']));
check(refused(fn() => $read($csv(['manufacturersku;rabatt', 'M-1;5'])), Items_Service_ImportValidation::class, 'CSV validation incomplete (header): CSV row 1: missing_column listprice'), 'A list without listprice column');

// The preview names new prices and reports rows without item, with several items, with conflicts or without price, each on
// its own; the items a row could mean are the tenant's own. It writes nothing.
$file = $csv(['manufacturersku;sku;gtin;listprice;title;rabatt', 'M-1;;4006381333931;100,00;Kühler;', ' old-2 ;;;50.5;;', 'M-4;;;20;;', 'DUP;;;10;;', 'M-7;;;10;;', 'M-8;;;10;;', ';A-3;;30;;',
	'M-2;A-1;;40;;', 'M-10;;96385074;12;;', ';A-11;;0;;', 'M-12;;;;;', 'GONE-9;;;5;;', ';A-12;;5;;']);
[$rows, $errors, $warnings] = $read($file);
check(array_column($warnings, 'column') === ['rabatt'], 'Unknown column not reported ' . json_encode($warnings));
$sha = hash('sha256', $file);
$preview = $prices->preview($rows, $header, $sha, $errors);
check($preview['summary'] === ['rows' => 13, 'new' => 4, 'changed' => 0, 'unchanged' => 0, 'missing' => 4, 'ambiguous' => 1, 'conflicts' => 3, 'empty' => 1, 'deviations' => 0, 'zero' => 1, 'currency' => 1,
	'levies' => 0, 'levychanges' => 0, 'duplicates' => 0, 'trimmed' => 1, 'spelled' => 0, 'unlisted' => 4, 'check' => false, 'known' => false], 'Summary ' . json_encode($preview['summary']));
check(array_map(static fn($p) => [$p['line'], $p['itemid'], $p['amount'], $p['state'], $p['zero'], $p['currency']], $preview['prices']) === [[2, 1, '100.0000', 'new', false, false], [3, 2, '50.5000', 'new', false, false], [4, 4, '20.0000', 'new', false, true], [11, 11, '0.0000', 'new', true, false]], 'Prices ' . json_encode($preview['prices']));
check($preview['ambiguous'] === [['line' => 5, 'identifier' => 'DUP', 'items' => [['id' => 5, 'sku' => 'A-5'], ['id' => 6, 'sku' => 'A-6']]]], 'Ambiguous ' . json_encode($preview['ambiguous']));
check($preview['conflicts'] === [['line' => 8, 'identifier' => 'A-3', 'reason' => 'manufacturer'], ['line' => 9, 'identifier' => 'A-1', 'reason' => 'identity'], ['line' => 10, 'identifier' => 'M-10', 'reason' => 'gtin']], 'Conflicts ' . json_encode($preview['conflicts']));
check(array_column($preview['missing'], 'identifier') === ['M-7', 'M-8', 'GONE-9', 'A-12'], 'Missing ' . json_encode($preview['missing']));
check(count($preview['shown']) === 4 && preg_match('/^[0-9a-f]{64}$/D', $preview['fingerprint']), 'Shown rows and fingerprint');
// The open rows for their file: every unclear row and every row without item in the order of the list, with the numbers,
// the price as written, the title and the reason; the items a row could mean are named by their numbers.
check(array_map(static fn($row) => [$row['line'], $row['sku'], $row['manufacturersku'], $row['listprice'], $row['title'], $row['reason'], $row['items'] ?? null], $preview['open']) === [
	[5, '', 'DUP', '10', '', 'ambiguous', ['A-5', 'A-6']], [6, '', 'M-7', '10', '', 'missing', null], [7, '', 'M-8', '10', '', 'missing', null], [8, 'A-3', '', '30', '', 'manufacturer', null],
	[9, 'A-1', 'M-2', '40', '', 'identity', null], [10, '', 'M-10', '12', '', 'gtin', null], [13, '', 'GONE-9', '5', '', 'missing', null], [14, 'A-12', '', '5', '', 'missing', null]], 'Open rows ' . json_encode($preview['open']));
check($adapter->fetchOne('SELECT COUNT(*) FROM pricelist') . $adapter->fetchOne('SELECT COUNT(*) FROM itemprice') === '00', 'The preview wrote');

// The page shows at most SHOWN rows of a kind; the file of open rows has them all, each with its own title.
$many = Items_Service_PriceList::SHOWN + 3;
[$manyRows, $manyErrors] = $read($csv(array_merge(['manufacturersku;listprice;title'], array_map(static fn($n) => 'NEU-' . $n . ';' . $n . ';Gerät ' . $n, range(1, $many)))));
$bounded = $prices->preview($manyRows, $header, str_repeat('b', 64), $manyErrors);
check(count($bounded['missing']) === Items_Service_PriceList::SHOWN && $bounded['summary']['missing'] === $many && count($bounded['open']) === $many && end($bounded['open'])['title'] === 'Gerät ' . $many
	&& end($bounded['open'])['manufacturersku'] === 'NEU-' . $many, 'Open rows beyond the shown ones ' . json_encode([count($bounded['missing']), count($bounded['open'])]));

// A change of a matched item, its alias or its stored prices between preview and confirmation refuses the list unwritten.
foreach([
	[static fn() => $adapter->update('item', ['gtin' => '96385074'], 'id = 1'), static fn() => $adapter->update('item', ['gtin' => '4006381333931'], 'id = 1')],
	[static fn() => $adapter->insert('itemalias', ['id' => 50, 'clientid' => 7, 'itemid' => 9, 'type' => 'manufacturersku', 'value' => 'M-7', 'created' => '2026-12-01 08:00:00']), static fn() => $adapter->delete('itemalias', 'id = 50')],
	[static fn() => $adapter->update('item', ['manufacturerid' => 3], 'id = 11'), static fn() => $adapter->update('item', ['manufacturerid' => 0], 'id = 11')],
] as [$change, $undo]) {
	$change();
	check(refused(fn() => $prices->save($rows, $header, $sha, 'liste.csv', $preview['fingerprint']), InvalidArgumentException::class, 'ITEMS_EXCEL_CHANGED'), 'A changed state was saved');
	$undo();
}
check($adapter->fetchOne('SELECT COUNT(*) FROM pricelist') . $adapter->fetchOne('SELECT COUNT(*) FROM itemprice') === '00', 'A refused confirmation wrote');

// The confirmed list stores the list and one price per matched item; nothing else of an item changes.
$saved = $prices->save($rows, $header, $sha, 'liste.csv', $preview['fingerprint']);
check($saved['pricelistid'] === 1 && $saved['new'] === 4, 'Saved ' . json_encode($saved));
check($adapter->fetchRow('SELECT clientid, title, manufacturerid, contactid, version, pricedate, currency, priceunit, filename, sha256, state, createdby, deleted FROM pricelist')
	=== ['clientid' => '7', 'title' => 'Preisliste 2027', 'manufacturerid' => '3', 'contactid' => null, 'version' => 'V1', 'pricedate' => '2027-01-01', 'currency' => 'EUR', 'priceunit' => '1', 'filename' => 'liste.csv', 'sha256' => $sha, 'state' => 'active', 'createdby' => '42', 'deleted' => '0'], 'Stored list');
check($adapter->fetchAll('SELECT clientid, itemid, type, amount, currency, priceunit, validfrom, validuntil, pricelistid, createdby, deleted FROM itemprice ORDER BY id') === array_map(static fn($i, $a) =>
	['clientid' => '7', 'itemid' => (string)$i, 'type' => 'listprice', 'amount' => $a, 'currency' => 'EUR', 'priceunit' => '1', 'validfrom' => '2027-01-01', 'validuntil' => null, 'pricelistid' => '1', 'createdby' => '42', 'deleted' => '0'], [1, 2, 4, 11], ['100.0000', '50.5000', '20.0000', '0.0000']), 'Stored prices');
check($itemState() === $items, 'An item changed with its list price');

// A later list compares with the stored prices: changed, unchanged and new; more than 10 % is marked, never refused.
$file2 = $csv(['manufacturersku;listprice', 'M-1;120', 'M-2;50,50', 'M-9;7', 'M-4;21,5']);
[$rows2, $errors2] = $read($file2);
$header2 = $prices->header(['title' => 'Preisliste 2027 II', 'pricedate' => '2027-03-01', 'version' => ''] + $header + ['basis' => 'net']);
$preview2 = $prices->preview($rows2, $header2, hash('sha256', $file2), $errors2);
check(array_intersect_key($preview2['summary'], array_flip(['new', 'changed', 'unchanged', 'deviations', 'currency'])) === ['new' => 1, 'changed' => 2, 'unchanged' => 1, 'deviations' => 1, 'currency' => 1], 'Second summary ' . json_encode($preview2['summary']));
check(array_map(static fn($p) => [$p['itemid'], $p['state'], $p['deviation'], $p['previous']['amount'] ?? null], $preview2['prices']) === [[1, 'changed', true, '100.0000'], [2, 'unchanged', false, '50.5000'], [9, 'new', false, null], [4, 'changed', false, '20.0000']], 'Second prices ' . json_encode($preview2['prices']));
check(array_column($preview2['shown'], 'itemid') === [1, 9, 4], 'Unchanged prices shown');
// Zeros beyond the four stored places leave a price unchanged.
$file2b = $csv(['manufacturersku;listprice', 'M-2;50,500000', 'M-4;20.00000000']);
[$rows2b, $errors2b] = $read($file2b);
check(array_map(static fn($p) => [$p['itemid'], $p['state'], $p['amount']], $prices->preview($rows2b, $header2, hash('sha256', $file2b), $errors2b)['prices']) === [[2, 'unchanged', '50.5000'], [4, 'unchanged', '20.0000']], 'Trailing zeros changed a price');
$prices->save($rows2, $header2, hash('sha256', $file2), 'liste-2.csv', $preview2['fingerprint']);
check($adapter->fetchOne('SELECT COUNT(*) FROM itemprice WHERE pricelistid = 2') === '4', 'Unchanged prices not recorded with their list');
check($prices->preview($rows, $header, $sha, $errors)['summary']['known'] === true, 'A known file not recognized');

// Per unit and in another currency: prices are compared per piece and never converted.
$file3 = $csv(['sku;listprice', 'A-1;1300']);
[$rows3] = $read($file3);
// (A later list: another file of the same version and date would be held back as a conflict.)
$preview3 = $prices->preview($rows3, ['priceunit' => 10, 'pricedate' => '2027-04-01'] + $header2, hash('sha256', $file3));
check($preview3['prices'][0]['state'] === 'changed' && $preview3['prices'][0]['deviation'] === false, 'Price per unit compared per piece ' . json_encode($preview3['prices']));
$preview3 = $prices->preview($rows3, ['currency' => 'CHF', 'pricedate' => '2027-04-01'] + $header2, hash('sha256', $file3));
check($preview3['prices'][0]['deviation'] === false && $preview3['prices'][0]['currency'] === true, 'Other currency compared ' . json_encode($preview3['prices']));

// While another import holds the tenant's import lock, saving and withdrawing wait and then refuse; nothing changes.
$other = new PDO('mysql:unix_socket=' . $socket . ';dbname=dewawi_pricelist_test', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$lock = Items_Service_CsvImport::lockName($adapter, 7);
$other->query('SELECT GET_LOCK(' . $other->quote($lock) . ', 0)');
check(refused(fn() => $prices->withdraw(2), RuntimeException::class, 'Another product import is running; please retry'), 'Withdrawn beside a running import');
$other->query('SELECT RELEASE_LOCK(' . $other->quote($lock) . ')');
check($adapter->fetchOne('SELECT GROUP_CONCAT(state ORDER BY id) FROM pricelist') === 'active,active', 'Lists changed beside a running import');

// The withdrawal applies to the latest list of a manufacturer while no later list priced its items; it keeps the prices.
$lists = $prices->lists();
check(array_map(static fn($l) => [(int)$l['id'], $l['manufacturer'], (int)$l['prices'], $l['state'], $l['withdrawable']], $lists) === [[2, 'Kälte AG', 4, 'active', true], [1, 'Kälte AG', 4, 'active', false]], 'Lists ' . json_encode($lists));
check(refused(fn() => $prices->withdraw(1), DomainException::class, 'ITEMS_PRICELIST_LATER'), 'An earlier list withdrawn');
check(array_map(static fn($p) => [$p['amount'], $p['pricelistid']], $prices->current([1, 2, 4, 9, 99])) === [1 => ['120.0000', 2], 2 => ['50.5000', 2], 4 => ['21.5000', 2], 9 => ['7.0000', 2]], 'Current prices of two active lists ' . json_encode($prices->current([1, 2, 4, 9])));
check(array_map(static fn($p) => [$p['amount'], $p['pricelistid'], $p['state'], $p['current']], $prices->history(1)) === [['120.0000', '2', 'active', true], ['100.0000', '1', 'active', false]], 'History of two lists ' . json_encode($prices->history(1)));
$prices->withdraw(2);
// With the newer list withdrawn the older list's prices apply again; an item only the newer list priced has none.
check(array_map(static fn($p) => [$p['amount'], $p['pricelistid']], $prices->current([1, 2, 4, 9])) === [1 => ['100.0000', 1], 2 => ['50.5000', 1], 4 => ['20.0000', 1]], 'Current prices after the withdrawal ' . json_encode($prices->current([1, 2, 4, 9])));
check(array_map(static fn($p) => [$p['pricelistid'], $p['state'], $p['current']], $prices->history(1)) === [['2', 'withdrawn', false], ['1', 'active', true]] && $prices->history(9)[0]['current'] === false, 'History after the withdrawal ' . json_encode($prices->history(1)));
check($adapter->fetchOne('SELECT CONCAT_WS(",", state, modifiedby) FROM pricelist WHERE id = 2') === 'withdrawn,42' && $adapter->fetchOne('SELECT COUNT(*) FROM itemprice WHERE pricelistid = 2 AND deleted = 0') === '4', 'Withdrawn list');
check(refused(fn() => $prices->withdraw(2), DomainException::class, 'ITEMS_PRICELIST_NOT_FOUND') && refused(fn() => $prices->withdraw(99), DomainException::class, 'ITEMS_PRICELIST_NOT_FOUND'), 'A withdrawn or unknown list withdrawn');
check(array_column($prices->preview($rows2, $header2, hash('sha256', $file2), $errors2)['prices'], 'previous', 'itemid')[1]['amount'] === '100.0000', 'The previous price does not apply again');
// The page offered the withdrawal, then a later list of another manufacturer priced one of its items: refused under the lock.
check($prices->lists()[1]['withdrawable'] === true, 'List 1 not withdrawable after list 2 was withdrawn');
$adapter->insert('pricelist', ['id' => 3, 'clientid' => 7, 'title' => 'Andere', 'manufacturerid' => 4, 'pricedate' => '2027-04-01', 'currency' => 'EUR', 'sha256' => str_repeat('c', 64), 'created' => '2027-04-01 08:00:00']);
$adapter->insert('itemprice', ['clientid' => 7, 'itemid' => 11, 'type' => 'listprice', 'amount' => 1, 'currency' => 'EUR', 'pricelistid' => 3, 'created' => '2027-04-01 08:00:00']);
check(refused(fn() => $prices->withdraw(1), DomainException::class, 'ITEMS_PRICELIST_LATER'), 'A list with later prices withdrawn');
$adapter->delete('itemprice', 'pricelistid = 3');
$adapter->delete('pricelist', 'id = 3');
// Without an active list an item has no list price, never 0.
$prices->withdraw(1);
check($prices->current([1, 2, 4, 9]) === [], 'Current prices without an active list');
check(array_map(static fn($p) => [$p['itemid'], $p['state'], $p['previous']], $prices->preview($rows2, $header2, hash('sha256', $file2), $errors2)['prices']) === [[1, 'new', null], [2, 'new', null], [9, 'new', null], [4, 'new', null]], 'A withdrawn list still prices its items');

// Tenants: a child tenant and a foreign tenant see and price only their own items and lists.
$tenant(9);
$child = new Items_Service_PriceList();
check($child->manufacturers() === [] && $child->currencies() === ['GBP'] && $child->lists() === [], 'Child tenant sees the parent tenant');
check(refused(fn() => $child->header($header), DomainException::class, 'ITEMS_PRICELIST_MANUFACTURER') && refused(fn() => $child->withdraw(1), DomainException::class, 'ITEMS_PRICELIST_NOT_FOUND'), 'Child tenant used a list of the parent tenant');
$adapter->insert('manufacturer', ['id' => 20, 'name' => 'Kind', 'clientid' => 9]);
$childHeader = $child->header(['manufacturerid' => 20, 'currency' => 'GBP'] + $header + ['basis' => 'net']);
check(array_column($child->preview($rows, $childHeader, $sha, $errors)['prices'], 'itemid') === [12], 'Child tenant priced foreign items');
$tenant(8);
check(array_column((new Items_Service_PriceList())->preview($rows, ['manufacturerid' => 9] + $header, $sha, $errors)['prices'], 'itemid') === [8], 'Foreign tenant priced items of tenant 7');
$tenant();

// An Excel workbook: the price sheet is found by its listprice column beside a cover sheet.
$book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
$book->getActiveSheet()->setTitle('Deckblatt')->fromArray([['Kälte AG'], ['Preisliste 2027']]);
$book->createSheet()->setTitle('Tabelle2')->fromArray([['Hinweis'], ['manufacturersku', 'listprice'], ['M-1', 101.25], ['M-9', '=3+4']]);
$path = tempnam(sys_get_temp_dir(), 'dewawi-pricelist-');
(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
$reader = Items_Service_PriceList::reader();
$workbook = $reader->read($path, 'xlsx', [], [Items_Service_PriceList::class, 'known']);
unlink($path);
$xlsxRows = $reader->rows($workbook, $reader->mapping($workbook))['pricelist'];
check($reader->mapping($workbook) === ['pricelist' => 'Tabelle2'] && array_map(static fn($r) => [$r['_line'], $r['manufacturersku'], $r['listprice']], $xlsxRows) === [[3, 'M-1', '101.25'], [4, 'M-9', '7']], 'Workbook rows ' . json_encode($xlsxRows));
check(array_column($prices->preview($xlsxRows, $header, str_repeat('b', 64), $workbook['sheets']['Tabelle2']['errors'])['prices'], 'amount') === ['101.2500', '7.0000'], 'Workbook prices');
// Usual column names of manufacturer lists are read as their fields, in CSV and Excel, and named with the preview; a list
// number is the manufacturer's, never the own item number. Two names of one field are refused like a doubled column.
$aliased = Items_Service_CsvImport::workbook($csv(['Bestellnummer;EAN;Listenpreis;Bezeichnung', 'M-1;4006381333931;99,50;Kühler']), 'liste.csv', ';', '"', 'pricelist', [Items_Service_PriceList::class, 'known'], Items_Service_PriceList::reader());
$sheet = $aliased['sheets']['liste.csv'];
check($sheet['columns'] === ['manufacturersku', 'gtin', 'listprice', 'title'] && $sheet['renamed'] === ['manufacturersku' => 'Bestellnummer', 'gtin' => 'EAN', 'listprice' => 'Listenpreis', 'title' => 'Bezeichnung'] && $aliased['warnings'] === [],
	'Usual column names ' . json_encode([$sheet['columns'], $sheet['renamed'] ?? null, $aliased['warnings']]));
check(array_map(static fn($p) => [$p['itemid'], $p['amount']], $prices->preview($sheet['rows'], $header, str_repeat('c', 64), $sheet['errors'])['prices']) === [[1, '99.5000']], 'Prices under usual column names');
check(reasons(fn() => $read($csv(['Artikelnummer;Herstellernummer;Preis', 'M-1;M-1;5']))) === [[1, 'manufacturersku', 'duplicate_header'], [0, '', 'fatal_header']], 'Two names of one field accepted ' . json_encode(reasons(fn() => $read($csv(['Artikelnummer;Herstellernummer;Preis', 'M-1;M-1;5'])))));
// A net price or a discount of a dealer list is no list price: such a column stays unread, with the usual notice.
$dealer = Items_Service_CsvImport::workbook($csv(['Bestellnummer;Listenpreis;Nettopreis;Net price;Sconto', 'M-1;99,50;80;80;20']), 'haendler.csv', ';', '"', 'pricelist', [Items_Service_PriceList::class, 'known'], Items_Service_PriceList::reader());
$sheet = $dealer['sheets']['haendler.csv'];
check($sheet['columns'] === ['manufacturersku', 'listprice', 'Nettopreis', 'Net price', 'Sconto'] && array_column($dealer['warnings'], 'column') === ['Nettopreis', 'Net price', 'Sconto'] && $sheet['rows'][0]['listprice'] === '99,50',
	'Net prices read as list prices ' . json_encode([$sheet['columns'], $dealer['warnings'], $sheet['rows'][0] ?? null]));
foreach(['Nettopreis', 'Net price'] as $name) check(refused(fn() => $read($csv(['Bestellnummer;' . $name, 'M-1;80'])), Items_Service_ImportValidation::class, 'CSV validation incomplete (header): CSV row 1: missing_column listprice'), 'A list with only a ' . $name . ' column read');
check(!isset($read($csv(['sku;listprice', 'A-1;5']))[0][0]['manufacturersku']) && !array_key_exists('renamed', Items_Service_CsvImport::workbook($csv(['sku;listprice', 'A-1;5']), 'l.csv', ';', '"', 'pricelist', [Items_Service_PriceList::class, 'known'], Items_Service_PriceList::reader())['sheets']['l.csv']), 'Technical names renamed');
$book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
$book->getActiveSheet()->setTitle('Preise')->fromArray([['Kälte AG 2027'], ['Art.-Nr.', 'Preis'], ['M-1', 12]]);
$path = tempnam(sys_get_temp_dir(), 'dewawi-pricelist-');
(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
$workbook = $reader->read($path, 'xlsx', [], [Items_Service_PriceList::class, 'known']);
unlink($path);
$xlsxRows = $reader->rows($workbook, $reader->mapping($workbook))['pricelist'];
check($workbook['sheets']['Preise']['renamed'] === ['manufacturersku' => 'Art.-Nr.', 'listprice' => 'Preis'] && array_map(static fn($r) => [$r['_line'], $r['manufacturersku'], $r['listprice']], $xlsxRows) === [[3, 'M-1', '12']], 'Workbook under usual column names ' . json_encode($xlsxRows));
// The product import keeps its areas and its own column names: its header rows are still found by sku and parentsku.
check((new Items_Service_ExcelImport())->column('Artikelnummer') === 'Artikelnummer' && (new Items_Service_ExcelImport())->column('Preis') === 'Preis', 'The product import reads usual price list names');
check(array_keys((new Items_Service_ExcelImport())->required()) === ['item', 'attribute', 'option', 'relation', 'document', 'supplier', 'term'], 'Product import areas changed');

// Italian and versioned column names: a list price column may carry the version of the list, other columns may not, and a
// numbered column is no version. The product import keeps its names.
$reader = Items_Service_PriceList::reader();
check(array_map([$reader, 'column'], ['Codice articolo', 'Descrizione articolo', 'Listino 2027', 'Listino 2027_1_1', 'Listenpreis netto 2027', 'Prezzo di listino 4.2027', 'Contributo RAEE', 'Valuta', 'Preis 2', 'Bezeichnung 2027', 'Sconto 2027'])
	=== ['manufacturersku', 'title', 'listprice', 'listprice', 'listprice', 'listprice', 'levy', 'currency', 'Preis 2', 'Bezeichnung 2027', 'Sconto 2027'] && (new Items_Service_ExcelImport())->column('Listino 2027') === 'Listino 2027', 'Versioned column names');
// Field names of usual Italian ERP exports.
check(array_map([$reader, 'column'], ['CodArt', 'DesArt', 'DesArt1', 'ValRAEE']) === ['manufacturersku', 'title', 'title', 'levy'], 'ERP column names');
[$rows] = $read($csv(['CodArt;DesArt1;Listino;ValRAEE', 'M-1;Kühler;99;1,25']));
check(array_map(static fn($r) => [$r['manufacturersku'], $r['listprice'], $r['levy']], $rows) === [['M-1', '99', '1,25']], 'ERP column rows ' . json_encode($rows));
check(reasons(fn() => $read($csv(['Codice articolo;Listino 2027;Listino 2028', 'M-1;5;6']))) === [[1, 'listprice', 'duplicate_header'], [0, '', 'fatal_header']], 'Two versions of the list price accepted');
$book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
$book->getActiveSheet()->fromArray([['Codice articolo', 'Descrizione', 'Listino 2027_1', 'Valuta', 'Einheit', 'Kategorie RAEE', 'Contributo RAEE', 'Sconto'], ['M-1', 'Kühler', 100, 'EUR', 'Stk', 'R1', 2.5, null]]);
$path = tempnam(sys_get_temp_dir(), 'dewawi-pricelist-');
(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
$workbook = $reader->read($path, 'xlsx', [], [Items_Service_PriceList::class, 'known']);
unlink($path);
$sheet = $workbook['sheets'][$reader->mapping($workbook)['pricelist']];
check($sheet['columns'] === ['manufacturersku', 'title', 'listprice', 'currency', 'Einheit', 'Kategorie RAEE', 'levy', 'Sconto'] && array_column($workbook['warnings'], 'column') === ['Einheit', 'Kategorie RAEE', 'Sconto'], 'Italian list columns ' . json_encode([$sheet['columns'], $workbook['warnings']]));

// A recycling fee (RAEE, WEEE) is a price of its own beside the list price, never added to it; a fee of 0 is none. A row in
// another currency than the list is held back; an empty one is the list's. Spaces around a number are cut and named.
[$rows, $errors] = $read($csv(['Codice articolo;Descrizione;Listino 2027;Valuta;Contributo RAEE', 'M-1;Kühler;100;EUR;2,50', ' M-2 ;Kühler 2;50;;', 'M-4;X;20;CHF;', 'M-9;A;7;EUR;0', 'M-9;A anders;7;eur;', 'M-10;B;12;EUR;1', 'M-10;B;13;EUR;1']));
$levied = $prices->preview($rows, $header, str_repeat('d', 64), $errors);
check(array_map(static fn($p) => [$p['line'], $p['itemid'], $p['amount'], $p['levy'], $p['state'], $p['trimmed'], $p['duplicates']], $levied['prices'])
	=== [[2, 1, '100.0000', '2.5000', 'new', false, []], [3, 2, '50.0000', null, 'new', true, []], [5, 9, '7.0000', null, 'new', false, [6]]], 'Prices with fees ' . json_encode($levied['prices']));
check($levied['conflicts'] === [['line' => 4, 'identifier' => 'M-4', 'reason' => 'listcurrency'], ['line' => 7, 'identifier' => 'M-10', 'reason' => 'duplicate_identity', 'lines' => [8]], ['line' => 8, 'identifier' => 'M-10', 'reason' => 'duplicate_identity', 'lines' => [7]]], 'Conflicts with fees ' . json_encode($levied['conflicts']));
check(array_intersect_key($levied['summary'], array_flip(['new', 'conflicts', 'levies', 'levychanges', 'duplicates', 'trimmed'])) === ['new' => 3, 'conflicts' => 3, 'levies' => 1, 'levychanges' => 0, 'duplicates' => 1, 'trimmed' => 1], 'Summary with fees ' . json_encode($levied['summary']));
$saved = $prices->save($rows, $header, str_repeat('d', 64), 'listino.csv', $levied['fingerprint']);
check($adapter->fetchAll('SELECT itemid, type, amount, currency FROM itemprice WHERE pricelistid = ? ORDER BY itemid, type', [$saved['pricelistid']]) === [['itemid' => '1', 'type' => 'levy', 'amount' => '2.5000', 'currency' => 'EUR'],
	['itemid' => '1', 'type' => 'listprice', 'amount' => '100.0000', 'currency' => 'EUR'], ['itemid' => '2', 'type' => 'listprice', 'amount' => '50.0000', 'currency' => 'EUR'], ['itemid' => '9', 'type' => 'listprice', 'amount' => '7.0000', 'currency' => 'EUR']], 'Stored fees');
check($adapter->fetchOne('SELECT COUNT(*) FROM itemprice WHERE itemid = 10 OR itemid = 4 AND pricelistid = ?', [$saved['pricelistid']]) === '0' && (int)$prices->lists()[0]['prices'] === 3 && $itemState() === $items, 'Held-back rows or a fee priced an item');
check(array_map(static fn($p) => [$p['amount'], $p['levy']], $prices->current([1, 2])) === [1 => ['100.0000', '2.5000'], 2 => ['50.0000', null]], 'Current prices with fees ' . json_encode($prices->current([1, 2])));
// The next version compares the fee on its own: an unchanged list price with another fee is shown as such.
[$rows, $errors] = $read($csv(['Codice articolo;Listino 2027_2;Contributo RAEE', 'M-1;100;3', 'M-2;50;', 'M-9;7;1,5']));
$next = $prices->preview($rows, ['title' => 'Listino II', 'pricedate' => '2027-07-01'] + $header, str_repeat('e', 64), $errors);
check(array_map(static fn($p) => [$p['itemid'], $p['state'], $p['levy'], $p['previous']['levy'], $p['levychange']], $next['prices']) === [[1, 'unchanged', '3.0000', '2.5000', true], [2, 'unchanged', null, null, false], [9, 'unchanged', '1.5000', null, true]]
	&& array_column($next['shown'], 'itemid') === [1, 9] && $next['summary']['levychanges'] === 2, 'Changed fees ' . json_encode($next['prices']));
$prices->save($rows, ['title' => 'Listino II', 'pricedate' => '2027-07-01'] + $header, str_repeat('e', 64), 'listino-2.csv', $next['fingerprint']);
check(array_map(static fn($p) => [$p['amount'], $p['levy'], $p['current']], $prices->history(1)) === [['100.0000', '3.0000', true], ['120.0000', null, false], ['100.0000', '2.5000', false], ['100.0000', null, false]], 'History with fees ' . json_encode($prices->history(1)));

// A row without an item whose number, current or former, belongs to items of another manufacturer of the tenant names that
// manufacturer, so the chosen one can be checked; numbers of another tenant, of deleted items or of a list that matches name none.
$item(13, ['manufacturerid' => 4, 'manufacturersku' => 'ELSE-13']);
$item(14, ['manufacturerid' => 4, 'manufacturersku' => 'ELSE-14', 'deleted' => 1]);
$adapter->insert('itemalias', ['clientid' => 7, 'itemid' => 3, 'type' => 'manufacturersku', 'value' => 'OLD-3', 'created' => '2026-12-01 08:00:00']);
foreach([[['ELSE-13;5', 'M-2;5'], [4 => 'Andere GmbH']], [['OLD-3;5'], [4 => 'Andere GmbH']], [['M-8;5', 'ELSE-14;5', 'M-2;5'], []]] as [$lines, $expected]) {
	[$rows, $errors] = $read($csv(array_merge(['manufacturersku;listprice'], $lines)));
	$checked = $prices->preview($rows, $header, str_repeat('f', 64), $errors);
	check($checked['elsewhere'] === $expected, 'Other manufacturers ' . json_encode([$lines, $checked['elsewhere']]));
}

// The next version of a list starts from its header: title, manufacturer, currency and unit of the tenant's own list, never
// those of another tenant; a manufacturer the tenant no longer has is left for the user to choose.
check($prices->next(1) === ['title' => 'Preisliste 2027', 'manufacturerid' => 3, 'currency' => 'EUR', 'priceunit' => 1], 'Next version ' . json_encode($prices->next(1)));
$adapter->insert('pricelist', ['id' => 90, 'clientid' => 8, 'title' => 'Fremd', 'manufacturerid' => 9, 'pricedate' => '2027-01-01', 'currency' => 'USD', 'sha256' => str_repeat('f', 64), 'created' => '2026-12-01 08:00:00']);
$adapter->insert('pricelist', ['id' => 91, 'clientid' => 7, 'title' => 'Alt', 'manufacturerid' => 5, 'pricedate' => '2026-01-01', 'currency' => 'GBP', 'priceunit' => 10, 'sha256' => str_repeat('e', 64), 'created' => '2026-12-01 08:00:00']);
check(refused(fn() => $prices->next(90), DomainException::class, 'ITEMS_PRICELIST_NOT_FOUND') && refused(fn() => $prices->next(999), DomainException::class, 'ITEMS_PRICELIST_NOT_FOUND'), 'Next version of a foreign or missing list');
check($prices->next(91) === ['title' => 'Alt', 'priceunit' => 10], 'Next version kept a manufacturer or currency the tenant has not: ' . json_encode($prices->next(91)));
$adapter->delete('pricelist', 'id IN (90, 91)');

// Two files of one version of a list (same manufacturer, version and price date), such as its spreadsheet and its PDF: a row
// whose price differs from the other file's is held back and neither price is chosen, the rest of the list stays importable;
// the same price, another version or another price date is no conflict, and after the other list is withdrawn the row
// imports. A list price never changes the purchase or sales price of an item (E-2).
$money = static fn(): array => $adapter->fetchAll('SELECT id, cost, price FROM item WHERE id IN (1, 2, 9) ORDER BY id');
$before = $money();
$version = ['title' => 'Liste X', 'version' => 'X1', 'pricedate' => '2028-01-01'] + $header;
[$rows, $errors] = $read($csv(['manufacturersku;listprice', 'M-1;200', 'M-2;300']));
$first = $prices->save($rows, $version, str_repeat('1', 64), 'liste-x.xlsx', $prices->preview($rows, $version, str_repeat('1', 64), $errors)['fingerprint']);
[$rows, $errors] = $read($csv(['manufacturersku;listprice', 'M-1;200', 'M-2;310', 'M-9;30']));
$twin = $prices->preview($rows, $version, str_repeat('2', 64), $errors);
check($twin['conflicts'] === [['line' => 3, 'identifier' => 'M-2', 'reason' => 'version_price', 'lists' => ['Liste X X1']]] && array_column($twin['prices'], 'itemid') === [1, 9] && $twin['summary']['conflicts'] === 1,
	'Another file of the same version with another price: ' . json_encode([$twin['conflicts'], $twin['prices']]));
foreach([['version' => 'X2'], ['version' => null], ['pricedate' => '2028-02-01']] as $other) check(!$prices->preview($rows, $other + $version, str_repeat('2', 64), $errors)['conflicts'], 'Another version is a conflict: ' . json_encode($other));
check(!$prices->preview($rows, $version, str_repeat('1', 64), $errors)['conflicts'], 'The same file again is a conflict');
// The other list is compared per piece and with its fee and currency (SEC note 28.12.).
[$tens, $tenErrors] = $read($csv(['manufacturersku;listprice', 'M-1;2000', 'M-2;3000']));
check(!$prices->preview($tens, ['priceunit' => 10] + $version, str_repeat('2', 64), $tenErrors)['conflicts'], 'The same price per piece in another price unit is a conflict');
[$fees, $feeErrors] = $read($csv(['manufacturersku;listprice;levy', 'M-1;200;5', 'M-2;300;']));
check(array_column($prices->preview($fees, $version, str_repeat('2', 64), $feeErrors)['conflicts'], 'identifier') === ['M-1'], 'Another recycling fee of the same version is no conflict');
check(array_column($prices->preview($tens, ['currency' => 'CHF', 'priceunit' => 10] + $version, str_repeat('2', 64), $tenErrors)['conflicts'], 'reason') === ['version_price', 'version_price'], 'Another currency of the same version is no conflict');
$saved = $prices->save($rows, $version, str_repeat('2', 64), 'liste-x.pdf', $twin['fingerprint']);
check($adapter->fetchPairs('SELECT itemid, amount FROM itemprice WHERE pricelistid = ? ORDER BY itemid', [$saved['pricelistid']]) === ['1' => '200.0000', '9' => '30.0000'] && $prices->current([2])[2]['amount'] === '300.0000',
	'A conflicting price of the same version was taken over');
check($money() === $before, 'A list price changed a purchase or sales price: ' . json_encode($money()));
$prices->withdraw($saved['pricelistid']);
$prices->withdraw($first['pricelistid']);
check(!$prices->preview($rows, $version, str_repeat('3', 64), $errors)['conflicts'], 'A withdrawn list of the same version still holds rows back');
// Most rows without an item: the manufacturer is to be checked (a hint only).
foreach([[['M-1;5', 'NONE-1;5', 'NONE-2;5'], true], [['M-1;5', 'M-2;5', 'NONE-1;5'], false], [['M-1;5'], false]] as [$lines, $expected]) {
	[$rows, $errors] = $read($csv(array_merge(['manufacturersku;listprice'], $lines)));
	check($prices->preview($rows, $header, str_repeat('4', 64), $errors)['summary']['check'] === $expected, 'Manufacturer check ' . json_encode($lines));
}

// A number written otherwise than the item's (P-E), the same for every manufacturer: case, spaces and - . / _ do not count, nor
// leading zeros of a number of digits only; it names an item only if exactly one of the manufacturer's items fits, and only
// where no item fits exactly. A suffix or another item's supplier number is a hint of a row without item, never a match.
$item(30, ['manufacturersku' => 'KV-002.1']);
$item(31, ['manufacturersku' => '00123']);
$item(32, ['manufacturersku' => 'A0123']);
$item(33, ['manufacturersku' => 'AB-12']);
$item(34, ['manufacturersku' => 'AB12']);
$item(35, ['manufacturersku' => 'KV-500']);
$item(36, ['manufacturersku' => 'Z-36']);
$item(37, ['manufacturersku' => 'XY_9', 'clientid' => 8]); // another tenant, the list's manufacturer id
$item(38, ['manufacturersku' => 'QQ-38', 'manufacturerid' => 4]);
$adapter->insert('itemalias', ['clientid' => 7, 'itemid' => 32, 'type' => 'manufacturersku', 'value' => 'FR-32.A', 'created' => '2026-12-30 08:00:00']);
$adapter->insert('itemsupplier', ['clientid' => 7, 'itemid' => 36, 'contactid' => 1, 'suppliersku' => 'LS-777', 'created' => '2026-12-30 08:00:00']);
$adapter->insert('itemsupplier', ['clientid' => 8, 'itemid' => 8, 'contactid' => 1, 'suppliersku' => 'LS-888', 'created' => '2026-12-30 08:00:00']);
[$rows, $errors] = $read($csv(['manufacturersku;listprice', 'kv 002 1;10', '123;11', 'A123;12', 'AB 12;13', 'ab12;14', 'KV-500-R32;15', 'LS-777;16', 'fr 32 a;17', 'XY9;18', 'LS-888;19', 'qq38;20']));
$spelled = $prices->preview($rows, $header, str_repeat('5', 64), $errors);
check(array_map(static fn($p) => [$p['line'], $p['itemid'], $p['spelled']], $spelled['prices']) === [[2, 30, ['kv 002 1', 'KV-002.1']], [3, 31, ['123', '00123']], [6, 34, null], [9, 32, ['fr 32 a', 'FR-32.A']]]
	&& $spelled['summary']['spelled'] === 3, 'Numbers written otherwise: ' . json_encode([$spelled['prices'], $spelled['summary']]));
check($spelled['ambiguous'] === [['line' => 5, 'identifier' => 'AB 12', 'items' => [['id' => 33, 'sku' => 'A-33'], ['id' => 34, 'sku' => 'A-34']]]], 'Two items written alike are both named: ' . json_encode($spelled['ambiguous']));
check($spelled['missing'] === [['line' => 4, 'identifier' => 'A123'], ['line' => 7, 'identifier' => 'KV-500-R32', 'similar' => ['id' => '35', 'sku' => 'A-35', 'title' => 'Artikel 35']],
	['line' => 8, 'identifier' => 'LS-777', 'supplier' => ['id' => '36', 'sku' => 'A-36', 'title' => 'Artikel 36']], ['line' => 10, 'identifier' => 'XY9'], ['line' => 11, 'identifier' => 'LS-888'], ['line' => 12, 'identifier' => 'qq38']],
	'Rows without item and their hints: ' . json_encode($spelled['missing']));
check($spelled['elsewhere'] === [4 => 'Andere GmbH'], 'Another manufacturer of a number written otherwise: ' . json_encode($spelled['elsewhere']));
$identity = new Items_Service_ItemIdentity($adapter, 7);
check(array_map([Items_Service_ItemIdentity::class, 'normal'], ['121.0', '0121*', '0109 T **', 'KV-002.1', '12.50', 'X*Y']) === ['121', '121', '0109t', 'kv0021', '1250', 'x*y'],
	'Footnote stars and a spreadsheet\'s .0 do not count, other dots are separators');
$plain = $identity->resolve([['sku' => '', 'manufacturersku' => 'M-1', 'gtin' => '']], 3);
check(count($plain['keys']) === 2 && $plain['results'][0] === ['state' => 'unique', 'itemid' => 1] && $plain['hinted'] === [], 'A list matched exactly keeps its keys: ' . json_encode($plain));
$permission(['item' => ['view', 'edit'], 'purchaseprice' => []]);
check(!isset($identity->resolve([['sku' => '', 'manufacturersku' => 'LS-777', 'gtin' => '']], 3)['results'][0]['supplier']), 'A supplier number was named without the right to see purchase data');
$permission(['item' => ['view', 'edit'], 'purchaseprice' => ['view', 'edit']]);
// The preview page names both writings of a number, escaped and each replaced once: a number of the list that reads
// like a placeholder stays as written.
$translate = new DEEC_Translate('de_DE');
$translate->loadModule('items');
Zend_Registry::set('DEEC_Translate', $translate);
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
Zend_Controller_Front::getInstance()->setRequest(new Zend_Controller_Request_Http());
Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
$view = new Zend_View();
$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
$view->setScriptPath($root . '/application/modules/items/views/scripts');
$first = array_key_first(array_filter($spelled['shown'], static fn(array $price): bool => $price['spelled'] !== null));
check($first !== null, 'No price written otherwise shown');
$spelled['shown'][$first]['spelled'] = ['{item} <b>', 'KV-002.1 & {list}'];
[$view->priceListPreview, $view->priceListHeader] = [$spelled, $header];
$html = $view->render('partials/pricelist-preview.phtml');
$span = static fn(string $text): string => '<span style="white-space: nowrap">' . $text . '</span>';
check(str_contains($html, 'Liste „' . $span('{item} &lt;b&gt;') . '“, Artikel „' . $span('KV-002.1 &amp; {list}') . '“') && !str_contains($html, '<b>') && !preg_match('/ITEMS_[A-Z_]+/', $html), 'Both writings of a number on the preview page: ' . $html);

echo 'PASS: ' . $checks . " price list checks on isolated MariaDB (rights, header, matching, conflicts, preview, fingerprint, saving, withdrawal, lock, tenants, workbook)\n";
