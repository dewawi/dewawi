<?php

// Run with: python3 tests/items/attribute-visibility-db.py (isolated MariaDB only).
// Items_Service_AttributeVisibility: the channel matrix of PD-02 P1, visible() and where() alike against a real database,
// and the active identity of keyed attributes (UNIQUE clientid, activekey).
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-attribute-visibility-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/attribute-visibility-db.py\n";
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
function check(bool $condition, string $message): void
{
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}

$socket = $argv[1];
$bootstrap = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bootstrap->exec('CREATE DATABASE dewawi_attribute_visibility_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_attribute_visibility_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['itematr', 'itematrset', 'itematrcondition'] as $table) {
	if(!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
$channels = array_keys(Items_Service_AttributeVisibility::CHANNELS);
check($channels === ['website', 'search', 'feed', 'marketplace', 'inquiry', 'documents', 'ai', 'exchange', 'full', 'internal'], 'The channels changed');

// Every attribute level, also the empty value that MariaDB stores for an unknown ENUM value without strict mode, in
// every group level and without group, for an ordinary title and the internal titles of the technical selection.
$adapter->query("SET SESSION sql_mode = ''");
$levels = [null, 'public', 'documents', 'internal', 'bogus'];
$groups = [0 => false];
foreach($levels as $index => $level) {
	$adapter->insert('itematrset', ['parentid' => 1, 'title' => 'Gruppe ' . $index, 'clientid' => 7, 'visibility' => $level]);
	$groups[(int)$adapter->lastInsertId()] = $level;
}
check($adapter->fetchCol("SELECT COALESCE(visibility, 'n') FROM itematrset ORDER BY id") === ['n', 'public', 'documents', 'internal', ''], 'An unknown level is not stored empty');
$titles = ['Kälteleistung', 'Auslegungsverfahren', '  AUSLEGUNGSVERFAHREN '];
foreach($groups as $groupId => $groupLevel) foreach($levels as $level) foreach($titles as $title) {
	$adapter->insert('itematr', ['parentid' => 1, 'itemid' => 1, 'atrsetid' => $groupId, 'title' => $title, 'value' => 'x', 'clientid' => 7, 'visibility' => $level]);
}
$adapter->query("SET SESSION sql_mode = DEFAULT");
$rows = $adapter->fetchAll('SELECT a.id, a.title, a.visibility, a.atrsetid, s.id AS groupid, s.visibility AS groupvisibility FROM itematr a'
	. ' LEFT JOIN itematrset s ON s.id = a.atrsetid AND s.clientid = a.clientid ORDER BY a.id');
check(count($rows) === 6 * 5 * 3, 'Matrix rows missing');

// PHP and SQL decide alike for every channel and row.
foreach($channels as $channel) {
	$php = [];
	foreach($rows as $row) {
		if(Items_Service_AttributeVisibility::visible($channel, $row, $row['groupid'] === null ? null : ['visibility' => $row['groupvisibility']])) $php[] = (int)$row['id'];
	}
	$sql = array_map('intval', $adapter->fetchCol('SELECT a.id FROM itematr a LEFT JOIN itematrset s ON s.id = a.atrsetid AND s.clientid = a.clientid WHERE '
		. Items_Service_AttributeVisibility::where($channel) . ' ORDER BY a.id'));
	check($php === $sql, "visible() and where() differ in channel $channel: " . json_encode(array_values(array_diff($php, $sql))) . ' / ' . json_encode(array_values(array_diff($sql, $php))));
	$plain = array_map('intval', $adapter->fetchCol('SELECT a.id FROM itematr a WHERE a.atrsetid = 0 AND ' . Items_Service_AttributeVisibility::where($channel, 'a', null) . ' ORDER BY a.id'));
	$expected = array_values(array_filter(array_map(static fn($row) => $row['groupid'] === null && Items_Service_AttributeVisibility::visible($channel, $row) ? (int)$row['id'] : null, $rows)));
	check($plain === $expected, "where() without group differs in channel $channel");
}

// The expected matrix of PD-02 P1, section 2.
$shows = static fn(string $channel, ?string $attribute, $group = false, string $title = 'Kälteleistung'): bool
	=> Items_Service_AttributeVisibility::visible($channel, ['title' => $title, 'visibility' => $attribute], $group === false ? null : ['visibility' => $group]);
$matrix = [
	// attribute, group => website, search, feed, marketplace, inquiry, documents, ai, exchange, full, internal
	[null, false, [1, 1, 0, 1, 1, 1, 1, 1, 1, 1]],
	[null, null, [1, 1, 0, 1, 1, 1, 1, 1, 1, 1]],
	['public', false, [1, 1, 1, 1, 1, 1, 1, 1, 1, 1]],
	['public', null, [1, 1, 1, 1, 1, 1, 1, 1, 1, 1]],
	['documents', false, [0, 0, 0, 0, 0, 1, 0, 0, 1, 1]],
	['internal', false, [0, 0, 0, 0, 0, 0, 0, 0, 1, 1]],
	['public', 'documents', [0, 0, 0, 0, 0, 1, 0, 0, 1, 1]],
	['public', 'internal', [0, 0, 0, 0, 0, 0, 0, 0, 1, 1]],
	['documents', 'public', [0, 0, 0, 0, 0, 1, 0, 0, 1, 1]],
	[null, 'public', [1, 1, 1, 1, 1, 1, 1, 1, 1, 1]],
	[null, 'internal', [0, 0, 0, 0, 0, 0, 0, 0, 1, 1]],
	['', false, [0, 0, 0, 0, 0, 0, 0, 0, 1, 1]],
	['bogus', 'public', [0, 0, 0, 0, 0, 0, 0, 0, 1, 1]],
	['public', '', [0, 0, 0, 0, 0, 0, 0, 0, 1, 1]],
];
foreach($matrix as [$attribute, $group, $expected]) foreach($channels as $index => $channel) {
	check($shows($channel, $attribute, $group) === (bool)$expected[$index], 'Matrix ' . json_encode([$channel, $attribute, $group]) . ' wrong');
}
// The marker of the technical selection stays out of every public channel and the AI export, whatever its level, but
// customer documents keep showing it when nothing is set, as before.
foreach([null, 'public'] as $attribute) foreach(['website', 'search', 'feed', 'marketplace', 'inquiry', 'ai', 'exchange'] as $channel) {
	check(!$shows($channel, $attribute, false, ' auslegungsverfahren'), "The internal marker shows in $channel at level " . json_encode($attribute));
}
check($shows('documents', null, false, 'Auslegungsverfahren') && !$shows('documents', 'public', false, 'Auslegungsverfahren') && $shows('full', 'public', 'public', 'Auslegungsverfahren'), 'Internal marker in documents or exports');
foreach(['website' => true, 'search' => true, 'marketplace' => true, 'inquiry' => true, 'ai' => true, 'exchange' => true] as $channel => $hidden) check($shows($channel, null, false, 'Auslegungsverfahren') !== $hidden, "Legacy marker rule of $channel");

// Entered levels: one of three or none; anything else is refused, never stored as public.
check(Items_Service_AttributeVisibility::level(null) === null && Items_Service_AttributeVisibility::level('') === null && Items_Service_AttributeVisibility::level('documents') === 'documents', 'Valid levels');
foreach(['Public', 'extern', ' public', 0, 1, ['public']] as $invalid) {
	$refused = false;
	try { Items_Service_AttributeVisibility::level($invalid); } catch(DomainException $error) { $refused = $error->getMessage() === 'ITEMS_ATTRIBUTE_VISIBILITY_INVALID'; }
	check($refused, 'An invalid level was accepted: ' . json_encode($invalid));
}
$unknown = false;
try { Items_Service_AttributeVisibility::visible('shop', ['title' => 'x']); } catch(InvalidArgumentException $error) { $unknown = true; }
check($unknown, 'An unknown channel was accepted');

// PIM-132 E-5: a value at a reference condition shows on public channels and in customer documents only when that
// revision is released, of the value's tenant and not removed; maintenance files, full exports and internal pages show
// it as before. A reader without the release field shows no such value there, and visible() and where() decide alike.
foreach([[1, 7, 0, 0], [2, 7, 1, 0], [3, 7, 1, 1], [4, 8, 1, 0]] as [$id, $client, $published, $deleted]) {
	$adapter->insert('itematrcondition', ['id' => $id, 'clientid' => $client, 'conditionkey' => 'c' . $id, 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'P' . $id,
		'parameters_json' => '{}', 'created' => '2026-01-01 00:00:00', 'createdby' => 1, 'published' => $published, 'deleted' => $deleted]);
}
$atCondition = [];
foreach([null, 1, 2, 3, 4] as $condition) foreach([null, 'public'] as $level) {
	$adapter->insert('itematr', ['parentid' => 20, 'itemid' => 20, 'atrsetid' => 0, 'title' => 'Kälteleistung', 'value' => '5', 'clientid' => 7, 'visibility' => $level, 'conditionid' => $condition]);
	$atCondition[(int)$adapter->lastInsertId()] = $condition;
}
$released = static fn(): array => $adapter->fetchAll('SELECT a.id, a.title, a.visibility, a.conditionid, ' . Items_Service_AttributeVisibility::conditionPublic() . ' AS ' . Items_Service_AttributeVisibility::CONDITION_FIELD
	. ' FROM itematr a WHERE a.parentid = 20 ORDER BY a.id');
$decide = static function(string $channel) use ($adapter, $released): array {
	$php = array_values(array_map(static fn(array $row): int => (int)$row['id'], array_filter($released(), static fn(array $row): bool => Items_Service_AttributeVisibility::visible($channel, $row))));
	$sql = array_map('intval', $adapter->fetchCol('SELECT a.id FROM itematr a WHERE a.parentid = 20 AND ' . Items_Service_AttributeVisibility::where($channel, 'a', null) . ' ORDER BY a.id'));
	check($php === $sql, "visible() and where() differ at conditions in channel $channel: " . json_encode([$php, $sql]));
	return $sql;
};
$withCondition = static fn(array $conditions): array => array_keys(array_filter($atCondition, static fn($condition): bool => in_array($condition, $conditions, true)));
foreach($channels as $channel) {
	// Every channel of level public or documents hides them unless named in CONDITION_EXEMPT, also a channel added later.
	$public = in_array(Items_Service_AttributeVisibility::CHANNELS[$channel], ['public', 'documents'], true) && !in_array($channel, Items_Service_AttributeVisibility::CONDITION_EXEMPT, true);
	$expected = $public ? $withCondition([null, 2]) : array_keys($atCondition);
	// The feed shows only values of level public; the others also those without level.
	if($channel === 'feed') $expected = array_values(array_filter($expected, static fn(int $id): bool => $adapter->fetchOne('SELECT visibility FROM itematr WHERE id = ?', [$id]) === 'public'));
	check($decide($channel) === $expected, "Values at conditions in channel $channel: " . json_encode($decide($channel)));
}
// publicConditions() decides for bare condition ids (rows of an import file) as conditionPublic() for the values at them:
// released, not removed and of the tenant asked for; unknown ids and repeats change nothing.
$named = static function() use ($adapter): array { $ids = array_keys(Items_Service_AttributeVisibility::publicConditions($adapter, 7, [1, 2, 3, 4, 99, 2])); sort($ids); return $ids; };
$byValues = static fn(): array => array_values(array_unique(array_map(static fn(array $row): int => (int)$row['conditionid'], array_filter($released(), static fn(array $row): bool => (int)$row[Items_Service_AttributeVisibility::CONDITION_FIELD] === 1))));
check($named() === [2] && $byValues() === [2] && Items_Service_AttributeVisibility::publicConditions($adapter, 7, []) === [] && array_keys(Items_Service_AttributeVisibility::publicConditions($adapter, 8, [4, 2])) === [4],
	'publicConditions() differs from conditionPublic(): ' . json_encode([$named(), $byValues()]));
// Marking a condition internal again or removing it takes effect at once; marking one public shows its values.
$adapter->update('itematrcondition', ['published' => 0], 'id = 2');
$adapter->update('itematrcondition', ['published' => 1], 'id = 1');
check($decide('website') === $withCondition([null, 1]) && $named() === [1], 'A released condition changed without effect');
$adapter->update('itematrcondition', ['deleted' => 1], 'id = 1');
check($decide('inquiry') === $withCondition([null]) && $decide('documents') === $withCondition([null]) && $decide('full') === array_keys($atCondition) && $named() === [], 'A removed condition still released');
check(Items_Service_AttributeVisibility::CONDITION_EXEMPT === ['exchange'], 'Channels without the release rule changed');
// Only the product data export reads the exchange channel; website, shop, search, inquiry, offers, eBay and feeds never:
// no code, view or script outside the two names the channel as a string.
$readers = [];
foreach(['application', 'library', 'js'] as $folder) foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
	$path = substr($file->getPathname(), strlen($root) + 1);
	if(preg_match('/\.(php|phtml|js)$/', $path) && !str_starts_with($path, 'library/Zend/') && preg_match("/['\"]exchange['\"]/", file_get_contents($file->getPathname()))) $readers[] = $path;
}
sort($readers);
check($readers === ['application/modules/items/services/AttributeVisibility.php', 'application/modules/items/services/ProductExport.php'], 'The exchange channel read elsewhere: ' . json_encode($readers));
// Fail closed: a row with a condition but without the release field is hidden publicly and in customer documents, and
// shown in maintenance files, full exports and internal pages.
$row = ['title' => 'Kälteleistung', 'visibility' => 'public', 'conditionid' => 2];
foreach(['website', 'search', 'feed', 'marketplace', 'inquiry', 'documents', 'ai'] as $channel) check(!Items_Service_AttributeVisibility::visible($channel, $row) && Items_Service_AttributeVisibility::visible($channel, ['conditionpublic' => 1] + $row), "Release not read in $channel");
check(Items_Service_AttributeVisibility::visible('exchange', $row) && Items_Service_AttributeVisibility::visible('full', $row) && Items_Service_AttributeVisibility::visible('internal', $row), 'A condition hides the value internally or in maintenance files');
// For people: 'condition' only when the release alone hides the value; a stricter level names the level.
check(Items_Service_AttributeVisibility::decision('website', $row) === ['visible' => false, 'source' => 'condition', 'level' => null]
	&& Items_Service_AttributeVisibility::decision('website', ['visibility' => 'internal'] + $row)['source'] === 'attribute'
	&& Items_Service_AttributeVisibility::decision('website', ['conditionpublic' => '1'] + $row)['visible'] === true
	&& Items_Service_AttributeVisibility::decision('documents', $row) === ['visible' => false, 'source' => 'condition', 'level' => null]
	&& Items_Service_AttributeVisibility::decision('full', $row)['visible'] === true, 'Decision at a condition: ' . json_encode(Items_Service_AttributeVisibility::decision('website', $row)));

// The active identity: one active row per tenant, item, key and instance; other instances, removed rows, rows
// without key and other tenants stay free.
$adapter->query('DELETE FROM itematr');
$insert = static function(array $values) use ($adapter): ?string {
	try {
		$adapter->insert('itematr', $values + ['parentid' => 5, 'itemid' => 5, 'atrsetid' => 0, 'title' => 'Anschluss', 'clientid' => 7]);
		return null;
	} catch(Zend_Db_Statement_Exception $error) {
		return str_contains($error->getMessage(), '1062') ? 'duplicate' : $error->getMessage();
	}
};
check($insert(['attrkey' => 'water_connection']) === null && $insert(['attrkey' => 'water_connection']) === 'duplicate', 'A second active row of one identity was stored');
check($insert(['attrkey' => 'water_connection', 'instancekey' => '2']) === null && $insert(['attrkey' => 'water_connection', 'instancekey' => '2']) === 'duplicate', 'A second active row of one instance was stored');
check($insert(['attrkey' => 'water_connection', 'deleted' => 1]) === null && $insert(['attrkey' => 'water_connection', 'deleted' => 1]) === null, 'Removed rows of an identity are refused');
check($insert(['attrkey' => null]) === null && $insert(['attrkey' => null]) === null, 'Rows without key are refused');
check($insert(['attrkey' => 'water_connection', 'clientid' => 8]) === null && $insert(['attrkey' => 'water_connection', 'parentid' => 6, 'itemid' => 6]) === null, 'Another tenant or item shares the identity');
// Removing the active row frees the identity for its successor, the history of a value.
$adapter->update('itematr', ['deleted' => 1], "attrkey = 'water_connection' AND instancekey IS NULL AND deleted = 0 AND clientid = 7 AND parentid = 5");
check($insert(['attrkey' => 'water_connection', 'value' => 'DN 50']) === null, 'A removed value does not free its identity');
check($adapter->fetchOne("SELECT activekey FROM itematr WHERE value = 'DN 50'") === '5:water_connection::' && $adapter->fetchOne("SELECT COUNT(*) FROM itematr WHERE activekey IS NULL") === '5', 'activekey is not the identity of active keyed rows');
// Restoring a removed row of an identity that is active again is refused, not silently doubled.
$restore = false;
try { $adapter->update('itematr', ['deleted' => 0], "attrkey = 'water_connection' AND instancekey IS NULL AND deleted = 1 AND clientid = 7 AND parentid = 5 AND value IS NULL"); } catch(Zend_Db_Statement_Exception $error) { $restore = str_contains($error->getMessage(), '1062'); }
check($restore, 'Restoring a removed row doubled an active identity');

// A position copy is a new value in strict mode: never the generated identity, a keyless row stays keyless, a keyed row
// takes the next free instance of its key on the item.
$adapter->query('SET SESSION sql_mode = DEFAULT');
Zend_Registry::set('User', ['id' => 1]);
Zend_Registry::set('Client', ['id' => 7]);
$attributesDb = new Items_Model_DbTable_Itematr();
$ids = [];
foreach([['Länge', null, null], ['Anschluss', 'water_connection', null], ['Anschluss', 'water_connection', '2']] as $index => [$title, $key, $instance]) {
	$adapter->insert('itematr', ['parentid' => 9, 'itemid' => 9, 'atrsetid' => 0, 'title' => $title, 'value' => 'v' . $index, 'ordering' => $index + 1, 'clientid' => 7, 'attrkey' => $key, 'instancekey' => $instance]);
	$ids[] = (int)$adapter->lastInsertId();
}
$copies = array_map(static fn(int $id): int => $attributesDb->copyPosition($id), $ids);
$copied = $adapter->fetchAll('SELECT title, value, COALESCE(attrkey, "-") AS attrkey, COALESCE(instancekey, "-") AS instancekey, COALESCE(activekey, "-") AS activekey, clientid FROM itematr WHERE id IN (' . implode(',', $copies) . ') ORDER BY id');
check(array_map(static fn(array $row): string => implode('|', $row), $copied) === ['Länge|v0|-|-|-|7', 'Anschluss|v1|water_connection|3|9:water_connection:3:|7', 'Anschluss|v2|water_connection|4|9:water_connection:4:|7'],
	'A position copy kept the identity or doubled it: ' . json_encode($copied));
check($adapter->fetchOne('SELECT COUNT(*) FROM itematr WHERE parentid = 9 AND deleted = 0') === '6', 'A position copy changed the copied rows');

// The position form stores a value in the form of its data type: a number with a point, a boolean 1 or 0; anything else
// is refused and leaves the stored value as it was. Rows without type keep any text.
$adapter->insert('itematr', ['parentid' => 9, 'itemid' => 9, 'atrsetid' => 0, 'title' => 'Kälteleistung', 'value' => '12.5', 'datatype' => 'number', 'ordering' => 10, 'clientid' => 7]);
$number = (int)$adapter->lastInsertId();
$adapter->insert('itematr', ['parentid' => 9, 'itemid' => 9, 'atrsetid' => 0, 'title' => 'Frostschutz', 'value' => '1', 'datatype' => 'boolean', 'ordering' => 11, 'clientid' => 7]);
$boolean = (int)$adapter->lastInsertId();
$attributesDb->updatePosition($number, ['value' => ' 13,75 ']);
check($adapter->fetchOne('SELECT value FROM itematr WHERE id = ?', [$number]) === '13.75', 'A number from the position form not stored in its form');
foreach(['12,5 kW', '1.250', '1e3', 'viel'] as $wrong) {
	try { $attributesDb->updatePosition($number, ['value' => $wrong]); $stored = true; } catch(DEEC_Position_ConflictException $error) { $stored = false; }
	check(!$stored && $adapter->fetchOne('SELECT value FROM itematr WHERE id = ?', [$number]) === '13.75', "A malformed number from the position form stored: $wrong");
}
try { $attributesDb->updatePosition($boolean, ['value' => 'ja']); $stored = true; } catch(DEEC_Position_ConflictException $error) { $stored = false; }
check(!$stored && $adapter->fetchOne('SELECT value FROM itematr WHERE id = ?', [$boolean]) === '1', 'A malformed boolean from the position form stored');
$attributesDb->updatePosition($number, ['value' => '', 'title' => 'Kälteleistung netto']);
check($adapter->fetchRow('SELECT value, title FROM itematr WHERE id = ?', [$number]) === ['value' => '', 'title' => 'Kälteleistung netto'], 'An empty number or a title not stored');
$attributesDb->updatePosition($ids[0], ['value' => '12,5 kW']);
check($adapter->fetchOne('SELECT value FROM itematr WHERE id = ?', [$ids[0]]) === '12,5 kW', 'A row without type no longer keeps its text');

// Copying a whole attribute group through its controller follows the same copy rules, as one unit.
Zend_Layout::startMvc();
Zend_Controller_Front::getInstance()->setParam('noViewRenderer', true);
Zend_Controller_Action_HelperBroker::addPath($root . '/application/modules/items/controllers/helpers', 'Application_Controller_Action_Helper');
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
require_once $root . '/application/modules/items/controllers/PositionsetController.php';
$groupCopy = new class(new Zend_Controller_Request_Http(), new Zend_Controller_Response_Http()) extends Items_PositionsetController {
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_date = date('Y-m-d H:i:s'); }
};
$adapter->insert('itematrset', ['id' => 61, 'parentid' => 11, 'title' => 'Anschlüsse', 'ordering' => 1, 'clientid' => 7]);
foreach([['Länge', null, null], ['Anschluss', 'water_connection', null], ['Anschluss', 'water_connection', '2']] as $index => [$title, $key, $instance]) {
	$adapter->insert('itematr', ['parentid' => 11, 'itemid' => 11, 'atrsetid' => 61, 'title' => $title, 'value' => 'g' . $index, 'ordering' => $index + 1, 'clientid' => 7, 'attrkey' => $key, 'instancekey' => $instance]);
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$groupCopy->getRequest()->setParams(['module' => 'items', 'controller' => 'positionset', 'action' => 'copy', 'parent' => 'item', 'type' => 'atr', 'parentid' => 11, 'id' => 61]);
Zend_Controller_Front::getInstance()->setRequest($groupCopy->getRequest())->setResponse($groupCopy->getResponse());
$groupCopy->copyAction();
$copy = json_decode($groupCopy->getResponse()->getBody(), true);
$copied = $adapter->fetchAll('SELECT title, value, COALESCE(attrkey, "-") AS attrkey, COALESCE(instancekey, "-") AS instancekey, COALESCE(activekey, "-") AS activekey FROM itematr WHERE atrsetid = ? ORDER BY ordering, id', [(int)($copy['id'] ?? 0)]);
check(!empty($copy['ok']) && (int)$copy['id'] !== 61 && array_map(static fn(array $row): string => implode('|', $row), $copied) === ['Länge|g0|-|-|-', 'Anschluss|g1|water_connection|3|11:water_connection:3:', 'Anschluss|g2|water_connection|4|11:water_connection:4:'],
	'A group copy kept the identity or doubled it: ' . json_encode([$copy, $copied]));
check($adapter->fetchOne('SELECT COUNT(*) FROM itematr WHERE parentid = 11 AND atrsetid = 61 AND deleted = 0') === '3', 'A group copy changed the copied group');

// Customer documents: attributes and groups of level documents appear, internal ones not; a group whose attributes are
// all hidden is left out, an empty group stays as before unless its level is internal (PIM-132 VM-126), and no
// "Sonstiges" group is made of hidden attributes only.
foreach([[51, 'Technik', null, 1], [52, 'Intern', 'internal', 2], [53, 'Leer', null, 3], [54, 'Nur Belege', 'documents', 4], [55, 'Leer intern', 'internal', 5], [56, 'Leer Belege', 'documents', 6],
	[57, 'Leer öffentlich', 'public', 7]] as [$id, $title, $level, $ordering]) {
	$adapter->insert('itematrset', ['id' => $id, 'parentid' => 10, 'title' => $title, 'ordering' => $ordering, 'clientid' => 7, 'visibility' => $level]);
}
foreach([[51, 'Leistung', null], [51, 'Garantie', 'documents'], [51, 'Einkauf', 'internal'], [52, 'Wartung', 'public'], [54, 'Anschluss', null], [0, 'Lager', 'internal']] as $index => [$set, $title, $level]) {
	$adapter->insert('itematr', ['parentid' => 10, 'itemid' => 10, 'atrsetid' => $set, 'title' => $title, 'description' => $title . ' Text', 'ordering' => $index, 'clientid' => 7, 'visibility' => $level]);
}
$payload = new class extends Sales_Service_DocumentPayloadService {
	public function groups(int $itemId): array { return $this->getAttributeGroups($itemId, new Items_Model_DbTable_Itematrset(), new Items_Model_DbTable_Itematr()); }
};
$groups = array_map(static fn(array $group): string => $group['title'] . ':' . implode(',', array_map(static fn($attribute): string => $attribute['title'], $group['attributes'])), $payload->groups(10));
check($groups === ['Technik:Leistung,Garantie', 'Leer:', 'Nur Belege:Anschluss', 'Leer Belege:', 'Leer öffentlich:'], 'Customer documents show other attributes: ' . json_encode($groups));

echo "PASS attribute-visibility-db ({$checks} checks)\n";
