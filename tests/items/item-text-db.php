<?php

// Run with: python3 tests/items/item-text-db.py (isolated MariaDB only).
// Items_Service_ItemText for import and export: validate() checks without writing, save() joins an open transaction,
// forItems() reads the texts for every website of a language of many items in chunks, only of the tenant.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-item-text-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/item-text-db.py\n";
	exit;
}

error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());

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
function checkText(bool $condition, string $message): void
{
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}

function refused(callable $work): string
{
	try { $work(); } catch(Throwable $e) { return $e->getMessage(); }
	return '';
}

$socket = $argv[1];
$bootstrap = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bootstrap->exec('CREATE DATABASE dewawi_item_text_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_item_text_test', 'charset' => 'utf8mb4']);
$adapter->query('CREATE TABLE item (id INT PRIMARY KEY, clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$adapter->query('CREATE TABLE shop (id INT PRIMARY KEY, title VARCHAR(255), url VARCHAR(255), language VARCHAR(16), clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$adapter->query('CREATE TABLE language (id INT PRIMARY KEY, code VARCHAR(16), ordering INT, clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$schema = file_get_contents($root . '/install/config/structure.sql');
checkText((bool)preg_match('/CREATE TABLE `itemtext` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $table), 'itemtext table missing in structure.sql');
// The structure's foreign key to item needs the full item table; the reader and writer only need the columns.
$adapter->query(preg_replace('/,\s*CONSTRAINT `itemtext_item`[^,)]*\([^)]*\)[^,)]*\([^)]*\)[^,)]*/', '', $table[0]));

foreach([[1, 7, 0], [2, 7, 0], [3, 7, 1], [4, 8, 0]] as [$id, $client, $deleted]) $adapter->insert('item', ['id' => $id, 'clientid' => $client, 'deleted' => $deleted]);
foreach([[1, 'Shop DE', 'de-DE', 7, 0], [2, 'Shop EN', 'en-US', 7, 0], [3, 'Shop EN 2', 'en_US', 7, 0], [4, 'Gone', 'fr_FR', 7, 1], [5, 'Foreign', 'nl_NL', 8, 0]] as [$id, $title, $language, $client, $deleted]) {
	$adapter->insert('shop', ['id' => $id, 'title' => $title, 'url' => '', 'language' => $language, 'clientid' => $client, 'deleted' => $deleted]);
}
foreach([[1, 'de_DE', 1, 7], [2, 'en_US', 2, 7], [3, 'nl_NL', 1, 8]] as [$id, $code, $ordering, $client]) $adapter->insert('language', ['id' => $id, 'code' => $code, 'ordering' => $ordering, 'clientid' => $client]);

$texts = new Items_Service_ItemText(7, $adapter);
checkText($texts->master() === 'de_DE' && $texts->languages() === ['en_US' => [2 => 'Shop EN', 3 => 'Shop EN 2']], 'Master language or website languages wrong: ' . json_encode($texts->languages()));

// validate(): the stored form of the values, nothing written, a refused language, website or value names the reason.
$valid = $texts->validate('en-US', 0, ['shoptitle' => ' Chiller ', 'shopdescription' => '<p>Text <script>x()</script></p>', 'metatitle' => '', 'title' => 'ignored']);
checkText($valid === ['shoptitle' => 'Chiller', 'shopdescription' => '<p>Text </p>', 'metatitle' => null], 'Validated values wrong: ' . json_encode($valid));
checkText((int)$adapter->fetchOne('SELECT COUNT(*) FROM itemtext') === 0, 'validate() wrote a row');
checkText(refused(fn() => $texts->validate('de_DE', 0, ['shoptitle' => 'x'])) === 'ITEMS_TEXT_LANGUAGE_INVALID', 'Master language accepted as translation');
checkText(refused(fn() => $texts->validate('fr_FR', 0, ['shoptitle' => 'x'])) === 'ITEMS_TEXT_LANGUAGE_INVALID', 'Language of a removed website accepted');
checkText(refused(fn() => $texts->validate('en_US', 5, ['shoptitle' => 'x'])) === 'ITEMS_TEXT_SHOP_INVALID', 'Foreign website accepted');
checkText(refused(fn() => $texts->validate('en_US', 0, ['shoptitle' => ['x']])) === 'ITEMS_TEXT_INVALID', 'Non-text value accepted');
checkText(refused(fn() => $texts->validate('en_US', 0, ['shoptitle' => str_repeat('a', 256)])) === 'ITEMS_TEXT_TOO_LONG', 'Too long title accepted');

// save() inside the import's transaction: it joins it, so a rollback leaves nothing and a commit keeps the rows.
$adapter->beginTransaction();
checkText($texts->save(1, 'en_US', 0, ['shoptitle' => 'One'], 5) && $adapter->getConnection()->inTransaction(), 'save() did not join the open transaction');
$adapter->rollBack();
checkText((int)$adapter->fetchOne('SELECT COUNT(*) FROM itemtext') === 0, 'Rolled back import kept a translation');
$adapter->beginTransaction();
$texts->save(1, 'en_US', 0, ['shoptitle' => 'One', 'metadescription' => 'Meta one'], 5);
$texts->save(1, 'en_US', 2, ['shoptitle' => 'One for shop 2'], 5);
$texts->save(2, 'en_US', 0, ['shopdescription' => '<p>Two</p>'], 5);
$adapter->commit();
checkText(refused(fn() => $texts->save(3, 'en_US', 0, ['shoptitle' => 'x'], 5)) === 'ITEMS_TEXT_ITEM_MISSING' && refused(fn() => $texts->save(4, 'en_US', 0, ['shoptitle' => 'x'], 5)) === 'ITEMS_TEXT_ITEM_MISSING', 'Deleted or foreign item accepted');
$adapter->insert('itemtext', ['clientid' => 8, 'itemid' => 4, 'language' => 'en_US', 'shopid' => 0, 'shoptitle' => 'Foreign', 'created' => date('Y-m-d H:i:s'), 'createdby' => 1, 'modifiedby' => 0]);

// forItems(): only rows for every website of the language, only of the tenant, all fields with null where empty.
$read = $texts->forItems([2, 1, 1, 4, 0, -3, 99]);
checkText(array_keys($read) === [1, 2], 'Items of forItems() wrong: ' . json_encode($read));
checkText($read[1] === ['en_US' => ['shoptitle' => 'One', 'shopdescriptionshort' => null, 'shopdescription' => null, 'metatitle' => null, 'metadescription' => 'Meta one']], 'Texts of item 1 wrong or include a website row: ' . json_encode($read[1]));
checkText($read[2]['en_US']['shopdescription'] === '<p>Two</p>' && $texts->forItems([]) === [], 'Texts of item 2 or empty input wrong');

// Chunks: 2,500 ids take three queries and still return every item.
foreach(range(10, 2509) as $id) $adapter->insert('item', ['id' => $id, 'clientid' => 7]);
$adapter->query("INSERT INTO itemtext (clientid, itemid, language, shopid, shoptitle, created, createdby, modifiedby) SELECT 7, id, 'en_US', 0, CONCAT('T', id), NOW(), 1, 0 FROM item WHERE id >= 10");
$profiler = $adapter->getProfiler(); $profiler->setEnabled(true);
$many = $texts->forItems(range(10, 2509));
checkText(count($many) === 2500 && $many[2509]['en_US']['shoptitle'] === 'T2509' && $profiler->getTotalNumQueries() === 3, 'Chunked read wrong: ' . count($many) . ' items, ' . $profiler->getTotalNumQueries() . ' queries');

echo "PASS: item-text-db, {$checks} checks\n";
