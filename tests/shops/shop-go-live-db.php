<?php
// Called by shop-shipping-db.py against its disposable socket; no application credentials.
if (PHP_SAPI !== 'cli' || !preg_match('~^/tmp/dewawi-migrations-shipping-[^/]+/mysql.sock$~D', $argv[1] ?? '')) exit(1);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
define('BASE_PATH', dirname($argv[1])); define('APPLICATION_PATH', $root . '/application');
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	$parts = explode('_', $class); if (count($parts) < 3) return;
	$module = array_shift($parts); $base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
	$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php'; if (is_file($path)) require_once $path;
});
set_error_handler(static function(int $severity, string $message, string $file, int $line): bool { if (!(error_reporting() & $severity)) return false; throw new ErrorException($message, 0, $severity, $file, $line); });
$db = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $argv[1], 'username' => 'root', 'password' => '', 'dbname' => 'shipping_upgrade', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Session::setOptions(['save_path' => BASE_PATH . '/sessions', 'use_cookies' => false]);
$admin = ['id' => 42, 'clientid' => 7, 'admin' => 1];
Zend_Registry::set('User', $admin); Zend_Registry::set('Client', ['id' => 7]);
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
Zend_Auth::getInstance()->getStorage()->write((object)['id' => 42]);
$checks = 0;
function checkLive(bool $value, string $message): void { global $checks; $checks++; if (!$value) throw new RuntimeException($message); }
function deniedLive(callable $fn, int $code): void {
	try { $fn(); } catch (DomainException $e) { checkLive($e->getCode() === $code, 'Wrong rejection'); return; }
	throw new RuntimeException('Expected denial');
}
function statusesLive(array $report): array { return array_column($report['checks'], 'status', 'key'); }
$db->insert('client', ['id' => 7, 'country' => 'DE', 'activated' => 1]);
// The administrator of the HTTP fixture exists as an active account, as the website e-mails check it.
$db->insert('user', ['id' => 42, 'username' => 'fixture-admin', 'password' => '', 'name' => 'Fixture operator', 'admin' => 1, 'clientid' => 7, 'activated' => 1, 'deleted' => 0]);
$db->insert('language', ['code' => 'de_DE', 'name' => 'Deutsch', 'clientid' => 7]);
$db->insert('taxrate', ['id' => 71, 'name' => 'Fixture tax', 'rate' => '19', 'clientid' => 7]);
$shop = ['id' => 51, 'clientid' => 7, 'title' => 'Synthetic go-live shop', 'url' => 'https://readiness.example.invalid/shop', 'activated' => 1, 'indexable' => 1,
	'catalogenabled' => 1, 'checkoutenabled' => 1, 'contactenabled' => 1, 'language' => 'de_DE', 'timezone' => 'Europe/Berlin', 'shippingcurrency' => 'EUR',
	'emailsender' => 'shop@example.invalid', 'smtphost' => 'smtp.example.invalid', 'smtpuser' => 'synthetic'];
$db->insert('shop', $shop);
// The shop password is stored only encrypted, bound to this shop and its server (configs/mail-credentials.key of the fixture).
@mkdir(BASE_PATH . '/configs', 0700);
$db->update('shop', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'shop', $shop, 'fixture-secret-never-render')], 'id = 51');
$db->insert('page', ['clientid' => 7, 'shopid' => 51, 'parentid' => 0, 'type' => 'home', 'title' => 'Home', 'activated' => 1]);
$db->insert('menu', ['clientid' => 7, 'shopid' => 51, 'title' => 'Navigation', 'activated' => 1]);
$db->insert('category', ['id' => 151, 'parentid' => 0, 'clientid' => 7, 'shopid' => 51, 'title' => 'Products', 'type' => 'shop', 'activated' => 1]);
foreach (['checkout', 'contact', 'inquiry'] as $type) $db->insert('emailtemplate', ['userid' => 0, 'clientid' => 7, 'module' => 'shops', 'controller' => $type, 'subject' => 'Fixture', 'body' => 'Fixture']);
$shipping = new Shops_Service_ShippingConfiguration();
$save = static function(string $kind, array $data, int $id = 0) use ($shipping): int {
	$result = $shipping->save(51, $kind, $id, $data); checkLive(!$result['errors'], json_encode($result)); return $result['id'];
};
$parcel = $save('classes', ['title' => 'Parcel', 'active' => 1, 'combine_same_class' => 1, 'require_packweight' => 1]);
$pallet = $save('classes', ['title' => 'Pallet', 'active' => 1, 'combine_same_class' => 1]);
$zone = $save('zones', ['title' => 'Germany', 'countries' => ['DE'], 'active' => 1]);
$rateData = ['title' => 'Rate', 'classid' => $parcel, 'zoneid' => $zone, 'currency' => 'EUR', 'active' => 1, 'model' => 'fixed', 'amount' => '10'];
$tariff = $save('tariffs', $rateData);
$save('tariffs', array_replace($rateData, ['classid' => $pallet, 'amount' => '100']));
$assignment = 0;
mkdir(BASE_PATH . '/media/7/0/7/images', 0777, true);
file_put_contents(BASE_PATH . '/media/7/0/7/images/fixture.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
foreach ([501 => $parcel, 502 => $pallet] as $id => $class) {
	$db->insert('item', ['id' => $id, 'clientid' => 7, 'shopid' => 51, 'catid' => 0, 'shopcatid' => 151, 'shopenabled' => 1, 'price' => '100', 'currency' => 'EUR', 'taxid' => 71, 'packweight' => '5']);
	$assigned = $save('assignments', ['itemid' => $id, 'classid' => $class, 'active' => 1, 'packages_per_unit' => 1, 'separate' => 0]);
	if ($id === 501) $assignment = $assigned;
	$db->insert('media', ['clientid' => 7, 'parentid' => $id, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => 'fixture.png']);
}
$service = new Admin_Service_ShopReadiness();
$report = $service->inspect(51); $states = statusesLive($report);
checkLive($report['technicalStatus'] === 'ready' && $report['status'] === 'warning', 'Complete fixture must be technically ready but require manual acceptance: ' . json_encode($report));
checkLive($states['freight'] === 'ready' && $states['images'] === 'ready', 'Multiple groups or public image failed');
// Notifications need a password that still belongs to this shop and server; plaintext or a changed server does not count.
checkLive($states['notifications'] === 'ready', 'Encrypted shop password not recognized');
foreach ([['smtphost' => 'other.example.invalid'], ['smtpcredential' => null, 'smtppass' => 'fixture-secret-never-render'], ['smtpcredential' => 'v2:changed']] as $change) {
	$before = $db->fetchRow('SELECT smtphost, smtppass, smtpcredential FROM shop WHERE id = 51');
	$db->update('shop', $change, 'id = 51');
	checkLive(statusesLive($service->inspect(51))['notifications'] === 'blocked', 'Unusable shop password reported ready: ' . implode(',', array_keys($change)));
	$db->update('shop', $before, 'id = 51');
}
checkLive($states['entitlements'] === 'warning' && $states['legal'] === 'warning' && $states['operations'] === 'warning', 'Synthetic setup certified manual acceptance');
// The shop administration sees only the state of the password; a copy never takes the password over.
$shopDb = new Admin_Model_DbTable_Shop();
$shopRow = $shopDb->getById(51);
checkLive($shopRow['smtpstate'] === 'ready' && $shopRow['smtppass'] === '' && !array_key_exists('smtpcredential', $shopRow) && !array_key_exists('smtpbinding', $shopRow), 'Shop administration row exposes SMTP secrets');
$copy = $shopDb->copyById(51);
$copied = $db->fetchRow('SELECT smtphost, smtpuser, smtppass, smtpcredential FROM shop WHERE id = ?', [$copy]);
checkLive($copied['smtpcredential'] === null && (string)$copied['smtppass'] === '' && $copied['smtphost'] === 'smtp.example.invalid' && $shopDb->getById($copy)['smtpstate'] === 'none', 'Shop copy took over the SMTP password: ' . json_encode(array_keys(array_filter($copied))));
$db->delete('shop', ['id = ?' => $copy]);
$values = DEEC_Mail_Smtp::values($db, 'shop', $shopRow, ['smtppass' => str_repeat('ü', 362) . 'x']);
checkLive(strlen((string)$values['smtpcredential']) <= 1024 && $values['smtppass'] === null && !isset($values['smtpbinding']), 'Longest shop password does not fit');
foreach ([[['smtppass' => str_repeat('ü', 363)], 'MESSAGES_SMTP_PASSWORD_TOO_LONG'], [['smtpuser' => '', 'smtppass' => 'x'], 'MESSAGES_SMTP_ACCOUNT_INCOMPLETE']] as [$change, $error]) {
	try { DEEC_Mail_Smtp::values($db, 'shop', $shopRow, $change); checkLive(false, 'Accepted: ' . $error); }
	catch (DomainException $e) { checkLive($e->getMessage() === $error, 'Wrong shop password error: ' . $e->getMessage()); }
}

// Reads must preserve all business rows, including historical snapshots and configuration.
$db->insert('shoporder', ['clientid' => 7, 'shopid' => 51, 'orderid' => 'C5A-OLD', 'invoiceid' => 0, 'total' => 10, 'snapshot' => '{"version":1,"historical":"unchanged"}']);
$before = [];
foreach (['shop', 'item', 'shoporder', 'shopshippingtariff', 'shopitemshipping', 'shopinquirydata'] as $table) $before[$table] = $db->fetchAll('SELECT * FROM ' . $db->quoteIdentifier($table) . ' ORDER BY id');
$service->inspect(51);
foreach ($before as $table => $rows) checkLive($db->fetchAll('SELECT * FROM ' . $db->quoteIdentifier($table) . ' ORDER BY id') === $rows, 'Readiness mutated ' . $table);

foreach ([['checkoutenabled' => 0], ['checkoutenabled' => 0, 'inquiryenabled' => 1]] as $changes) {
	$db->update('shop', $changes, 'id = 51');
	if (!empty($changes['inquiryenabled'])) $db->insert('shopinquiryform', ['shopid' => 51, 'clientid' => 7, 'quotetemplateid' => 0, 'fields' => '{"first":[{"name":"email","type":"email"}]}']);
	$report = $service->inspect(51); $states = statusesLive($report);
	// A website without ordering is a deliberate operating mode: checkout itself is fulfilled, manual acceptance keeps the overall warning.
	checkLive($report['status'] === 'warning' && $states['checkout'] === 'ready' && !isset($states['freight']) && !isset($states['payment_methods']), 'Non-ordering shop incorrectly released or blocked by rates');
	$variants = array_column($report['checks'], 'variant', 'key');
	checkLive($variants['checkout'] === 'off' && $variants['legal'] === 'site' && $variants['journey'] === 'site', 'Non-ordering shop explained as a shop');
	if (!empty($changes['inquiryenabled'])) checkLive($states['inquiry'] === 'ready', 'Valid inquiry-only shop blocked');
}
$db->update('shop', ['catalogenabled' => 0, 'checkoutenabled' => 1], 'id = 51');
checkLive(statusesLive($service->inspect(51))['checkout'] === 'blocked', 'Checkout without catalog released');
$db->update('shop', ['catalogenabled' => 1, 'checkoutenabled' => 1, 'inquiryenabled' => 0, 'shippingcurrency' => null], 'id = 51');
checkLive(statusesLive($service->inspect(51))['legacy'] === 'blocked', 'Unknown legacy shipping released');
$db->update('shop', ['shippingcurrency' => 'EUR'], 'id = 51');
$db->update('shopitemshipping', ['active' => 0], ['id = ?' => $assignment]);
checkLive(statusesLive($service->inspect(51))['freight'] === 'blocked', 'Missing assignment released');
$db->update('shopitemshipping', ['active' => 1], ['id = ?' => $assignment]);
$db->update('shopshippingtariff', ['active' => 0], ['id = ?' => $tariff]);
checkLive(statusesLive($service->inspect(51))['freight'] === 'blocked', 'Missing tariff released');
$db->update('shopshippingtariff', ['active' => 1, 'model' => 'manual', 'parameters' => '{}'], ['id = ?' => $tariff]);
checkLive(statusesLive($service->inspect(51))['freight'] === 'blocked', 'Manual freight released');
$db->update('shopshippingtariff', ['model' => 'fixed', 'parameters' => '{"amount":"10"}'], ['id = ?' => $tariff]);
$db->update('item', ['packweight' => null], 'id = 501');
checkLive(statusesLive($service->inspect(51))['freight'] === 'blocked', 'Missing packaging released');
$db->update('item', ['packweight' => 5, 'currency' => 'USD'], 'id = 501');
checkLive(statusesLive($service->inspect(51))['prices'] === 'blocked', 'Unsupported currency released');
// Without price a product is shown on request: no price error, not orderable, and a dead end only without product inquiries.
$db->update('item', ['currency' => 'EUR', 'price' => '0'], 'id = 501');
$report = $service->inspect(51); $states = statusesLive($report);
checkLive($states['prices'] === 'ready' && $states['price_request'] === 'blocked' && array_column(liveCheck($report, 'price_request')['findings'], 'id') === [501]
	&& str_starts_with(liveCheck($report, 'availability')['detail'], '1 / '), 'Product without price treated as price error, orderable or without dead-end blocker');
$db->update('shop', ['inquiryenabled' => 1], 'id = 51');
checkLive(statusesLive($service->inspect(51))['price_request'] === 'warning', 'Product without price blocked despite product inquiries');
$db->update('shop', ['checkoutenabled' => 0], 'id = 51');
$states = statusesLive($service->inspect(51));
checkLive(!isset($states['price_request']) && $states['prices'] === 'ready', 'Catalog without checkout asks for prices');
$db->update('shop', ['checkoutenabled' => 1, 'inquiryenabled' => 0], 'id = 51');
$db->update('item', ['price' => '100'], 'id = 501');
$db->update('item', ['currency' => 'EUR', 'taxid' => 999], 'id = 501');
checkLive(statusesLive($service->inspect(51))['taxes'] === 'blocked', 'Unknown tax released');
$db->update('item', ['taxid' => 71, 'shopcatid' => 999], 'id = 501');
checkLive(statusesLive($service->inspect(51))['categories'] === 'blocked', 'Foreign/missing category released');
$db->update('item', ['shopcatid' => 151], 'id = 501');
$db->update('media', ['url' => '../private.png'], 'parentid = 501');
checkLive(statusesLive($service->inspect(51))['images'] === 'warning', 'Non-public image released');
$db->update('media', ['url' => 'fixture.png'], 'parentid = 501');
copy(BASE_PATH . '/media/7/0/7/images/fixture.png', BASE_PATH . '/media/7/0/7/images/fixture.log');
$db->update('media', ['url' => 'fixture.log'], 'parentid = 501');
checkLive(statusesLive($service->inspect(51))['images'] === 'warning', 'Publisher-denied image extension released');
$db->update('media', ['url' => 'fixture.png'], 'parentid = 501');
symlink(BASE_PATH . '/media/7/0/7/images/fixture.png', BASE_PATH . '/media/7/0/7/images/link.png');
$db->update('media', ['url' => 'link.png'], 'parentid = 501');
checkLive(statusesLive($service->inspect(51))['images'] === 'warning', 'Non-public symlink crashed or passed the image check');
$db->update('media', ['url' => 'fixture.png'], 'parentid = 501');
$db->update('shopshippingtariff', ['parameters' => 'invalid JSON'], ['id = ?' => $tariff]);
checkLive(statusesLive($service->inspect(51))['shipping_config'] === 'blocked', 'Invalid tariff JSON released');
$db->update('shopshippingtariff', ['parameters' => '{"amount":"10"}'], ['id = ?' => $tariff]);
$db->insert('country', ['clientid' => 7, 'code' => 'ZZ', 'name' => 'Synthetic invalid region', 'language' => 'de_DE']);
foreach (['Deutschland', '', 'ZZ'] as $country) {
	$db->update('client', ['country' => $country], 'id = 7');
	checkLive(statusesLive($service->inspect(51))['country'] === 'blocked', 'Invalid tenant country released');
}
$db->update('client', ['country' => 'DE'], 'id = 7');

// Each shipping table and representative missing columns are detected before shipping data reads.
$db->getProfiler()->setEnabled(true);
foreach (Shops_Service_ShippingConfiguration::TABLES as $table) {
	$db->query('RENAME TABLE ' . $db->quoteIdentifier($table) . ' TO ' . $db->quoteIdentifier($table . '_missing'));
	$db->getProfiler()->clear();
	$report = $service->inspect(51);
	checkLive(statusesLive($report)['schema'] === 'blocked', 'Missing table released: ' . $table);
	foreach ($db->getProfiler()->getQueryProfiles() ?: [] as $profile) checkLive(!preg_match('/\b(?:FROM|JOIN)\s+`?' . $table . '`?\b/i', $profile->getQuery()), 'Queried missing table: ' . $table);
	Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 51, 'clientid' => 7], [], ['cart', 'checkout']));
	$result = $shipping->calculateCheckout([['itemid' => 501, 'quantity' => '1']], ['country' => 'DE']);
	checkLive($result['status'] === 'quote_required' && empty($result['legacy']) && $result['reasons'] === ['shipping_schema_missing'], 'Configured checkout failed open on absent table');
	if ($table === 'shopshippingclass') {
		$db->update('shop', ['checkoutenabled' => 0], 'id = 51');
		checkLive(statusesLive($service->inspect(51))['schema'] === 'warning', 'Website-only shop with absent schema crashed or required ordering release');
		$db->update('shop', ['checkoutenabled' => 1], 'id = 51');
	}
	$db->query('RENAME TABLE ' . $db->quoteIdentifier($table . '_missing') . ' TO ' . $db->quoteIdentifier($table));
}
foreach (['shop' => ['shippingcurrency', 'pickupenabled'], 'item' => ['packweight'], 'shopshippingtariff' => ['parameters']] as $table => $fields) foreach ($fields as $field) {
	$db->query('ALTER TABLE ' . $db->quoteIdentifier($table) . ' RENAME COLUMN ' . $db->quoteIdentifier($field) . ' TO ' . $db->quoteIdentifier($field . '_missing'));
	checkLive(statusesLive($service->inspect(51))['schema'] === 'blocked', 'Missing column released: ' . $field);
	if ($field === 'shippingcurrency') {
		$result = $shipping->calculateCheckout([['itemid' => 501, 'quantity' => '1']], ['country' => 'DE']);
		checkLive(!empty($result['legacy']), 'Pre-migration legacy compatibility removed');
	}
	$db->query('ALTER TABLE ' . $db->quoteIdentifier($table) . ' RENAME COLUMN ' . $db->quoteIdentifier($field . '_missing') . ' TO ' . $db->quoteIdentifier($field));
}
$db->getProfiler()->setEnabled(false);

$db->insert('client', ['id' => 8, 'country' => 'DE', 'activated' => 1]);
$db->insert('shop', ['id' => 52, 'clientid' => 8, 'activated' => 1, 'url' => $shop['url']]);
checkLive(statusesLive($service->inspect(51))['host'] === 'blocked', 'Ambiguous host released');
$db->update('client', ['deleted' => 1], 'id = 8');
$statuses = statusesLive($service->inspect(51));
checkLive($statuses['host'] === 'ready' && ($statuses['url_conflict'] ?? '') === 'blocked', 'Address of a deleted tenant released');
$db->update('client', ['deleted' => 0], 'id = 8');
deniedLive(fn() => $service->inspect(52), 404);
$db->update('shop', ['deleted' => 1], 'id = 52');
checkLive((new DEEC_Site_Resolver())->resolveByHost('readiness.example.invalid', ['requestPath' => '/shop/'])->getSiteId() === 51, 'Deleted active shop still conflicts with host');
$db->insert('shop', ['id' => 53, 'clientid' => 8, 'activated' => 1, 'deleted' => 1, 'url' => 'https://deleted.example.invalid']);
checkLive((new DEEC_Site_Resolver())->resolveByHost('deleted.example.invalid') === null, 'Deleted shop is publicly accessible');
foreach ([['admin' => 0], ['id' => 0]] as $changes) {
	Zend_Registry::set('User', array_replace($admin, $changes)); deniedLive(fn() => $service->inspect(51), 403);
}
Zend_Registry::set('User', $admin);
Zend_Registry::set('Client', ['id' => 8]); deniedLive(fn() => $service->inspect(51), 404);
Zend_Registry::set('Client', ['id' => 7, 'modules' => ['shops' => 8]]);
checkLive(statusesLive($service->inspect(51))['modules'] === 'blocked', 'Mismatched shop module owner released');
Zend_Registry::set('Client', ['id' => 7, 'modules' => ['shops' => 7, 'items' => 7, 'admin' => 7]]);
Zend_Registry::set('User', array_replace($admin, ['clientid' => 9]));
checkLive($service->inspect(51)['technicalStatus'] === 'ready', 'Explicit inherited administration denied');
Zend_Registry::set('Client', ['id' => 7, 'modules' => ['shops' => 7, 'items' => 7]]);
checkLive(statusesLive($service->inspect(51))['modules'] === 'blocked', 'Item sharing granted administrative configuration access');
Zend_Registry::set('Client', ['id' => 7]); Zend_Registry::set('User', $admin);
checkLive($service->inspect(51)['technicalStatus'] === 'ready', 'Fixture not restored');
$db->insert('taxrate', ['id' => 72, 'name' => 'Reduced fixture', 'rate' => 7, 'clientid' => 7]);
$db->update('item', ['taxid' => 72], 'id = 502');
checkLive(statusesLive($service->inspect(51))['tax_policy'] === 'blocked', 'Mixed rates released without a confirmed tax profile');
$originalTariffs = $db->fetchAll('SELECT id, parameters FROM shopshippingtariff WHERE shopid = 51');
$db->update('shopshippingtariff', ['parameters' => '{"amount":"0"}'], 'shopid = 51');
checkLive($service->inspect(51)['technicalStatus'] === 'ready', 'Explicit zero freight with known mixed item taxes incorrectly requires a positive-freight allocation profile');
foreach ($originalTariffs as $originalTariff) $db->update('shopshippingtariff', ['parameters' => $originalTariff['parameters']], ['id = ?' => $originalTariff['id']]);
$shipping->save(51, 'settings', 0, ['currency' => 'EUR', 'pickup' => 0, 'taxpolicy' => Shops_Service_ShippingConfiguration::TAX_POLICY]);
checkLive(statusesLive($service->inspect(51))['tax_policy'] === 'ready', 'Approved domestic profile not recognized');
$db->update('shopshippingzone', ['countries' => '["DE","AT"]'], ['id = ?' => $zone]);
$foreignReport = $service->inspect(51);
checkLive(statusesLive($foreignReport)['tax_destinations'] === 'warning', 'A foreign zone was treated as international tax approval');
checkLive(in_array('AT', array_column($foreignReport['checks'], 'detail'), true), 'Foreign country requiring inquiry was not identified');
$db->update('shopshippingzone', ['countries' => '["DE"]'], ['id = ?' => $zone]);
$db->query('ALTER TABLE shop RENAME COLUMN shippingtaxpolicy TO shippingtaxpolicy_absent');
checkLive(statusesLive($service->inspect(51))['tax_policy'] === 'blocked', 'Missing optional tax migration released mixed rates');
checkLive(!$shipping->choices(51)['taxPolicyAvailable'], 'Missing tax schema still offers profile activation');
$rejected = $shipping->save(51, 'settings', 0, ['currency' => 'EUR', 'pickup' => 0, 'taxpolicy' => Shops_Service_ShippingConfiguration::TAX_POLICY]);
checkLive(($rejected['errors']['taxpolicy'] ?? '') === 'SHIPPING_TAX_SCHEMA_MISSING', 'Tax profile wrote into an absent column');
checkLive(!$shipping->save(51, 'settings', 0, ['currency' => 'EUR', 'pickup' => 0])['errors'], 'Missing optional tax column broke existing shipping settings');
$db->query('ALTER TABLE shop RENAME COLUMN shippingtaxpolicy_absent TO shippingtaxpolicy');
$db->update('item', ['taxid' => 71], 'id = 502');
// Editorial findings describe public records, independently of cart eligibility.
Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
function liveCheck(array $report, string $key): array {
	foreach ($report['checks'] as $check) if ($check['key'] === $key) return $check;
	throw new RuntimeException('Missing readiness check ' . $key);
}
$report = $service->inspect(51);
checkLive(liveCheck($report, 'item_titles')['total'] === 2 && liveCheck($report, 'item_descriptions')['total'] === 2, 'Empty public item text was not reported');
checkLive($report['technicalStatus'] === 'ready' && liveCheck($report, 'item_titles')['editorial'], 'Editorial findings became technical blockers');
$db->update('permission', ['items' => '{"item":["view"]}'], 'userid = 42');
checkLive(liveCheck($service->inspect(51), 'item_titles')['findings'][0]['route'] === null, 'Item edit link ignores missing edit permission');
$db->update('permission', ['items' => '{"item":["view","edit"]}'], 'userid = 42');
checkLive(liveCheck($service->inspect(51), 'item_titles')['findings'][0]['route'] === ['module' => 'items', 'controller' => 'item', 'action' => 'edit', 'id' => 501], 'Item edit link targets the wrong record');
$longTitle = str_repeat('Long ä & <script>fixture</script> ', 7);
$db->insert('item', ['id' => 503, 'clientid' => 7, 'shopid' => 51, 'shopcatid' => 151, 'catid' => 0, 'shopenabled' => 0,
	'title' => $longTitle, 'price' => 100, 'currency' => 'EUR', 'shopdescription' => '<p>&nbsp; &#8203;<br></p>', 'shopdescriptionshort' => '<div> </div>', 'description' => 'Hidden fallback']);
$hiddenReport = $service->inspect(51);
checkLive(array_column(liveCheck($hiddenReport, 'item_descriptions')['findings'], 'id') === [501, 502], 'Hidden assigned variant produced a public content finding');
checkLive(liveCheck($hiddenReport, 'catalog')['detail'] === '2' && liveCheck($hiddenReport, 'availability')['detail'] === '2 / 3', 'Readiness conflates enabled and assigned counts');
// Enable the editorial fixture explicitly; keep long-title and escaping coverage below.
$db->update('item', ['shopenabled' => 1, 'taxid' => 71, 'packweight' => 5], 'id = 503');
$save('assignments', ['itemid' => 503, 'classid' => $parcel, 'active' => 1, 'packages_per_unit' => 1, 'separate' => 0]);
$db->insert('category', ['id' => 152, 'parentid' => 0, 'clientid' => 7, 'shopid' => 51, 'type' => 'shop', 'activated' => 0]);
foreach ([[504, 7, 51, 152, 0], [505, 8, 51, 151, 0], [506, 7, 52, 151, 0], [507, 7, 51, 151, 1]] as [$id, $owner, $site, $cat, $deleted]) {
	$db->insert('item', ['id' => $id, 'clientid' => $owner, 'shopid' => $site, 'shopcatid' => $cat, 'catid' => 0, 'shopenabled' => 1, 'price' => 100, 'currency' => 'EUR', 'deleted' => $deleted]);
}
$report = $service->inspect(51);
checkLive(array_column(liveCheck($report, 'item_descriptions')['findings'], 'id') === [501, 502, 503], 'HTML emptiness, catalog-only item or public scope is wrong');
checkLive(liveCheck($report, 'categories')['findings'][0]['id'] === 504 && liveCheck($report, 'categories')['findings'][0]['reason'] === 'category', 'Category finding lacks its specific record/reason');
checkLive(liveCheck($report, 'item_descriptions')['findings'][2]['title'] === $longTitle, 'Existing item designation lost');
$db->update('item', ['shopdescription' => '<h1>&nbsp;</h1>', 'shopdescriptionshort' => null], 'id = 503');
checkLive(liveCheck($service->inspect(51), 'item_descriptions')['total'] === 2, 'Actual renderer fallback text ignored');
$db->update('item', ['shopdescription' => '<p> </p>', 'shopdescriptionshort' => '<p>&nbsp;</p>'], 'id = 503');

// Use active typed blocks, including children, valid images and dynamic public blocks.
$homeId = (int)$db->fetchOne('SELECT id FROM page WHERE shopid = 51 AND type = "home"');
$block = static function(string $type, array $data, int $parent = 0, int $active = 1, int $owner = 7) use ($db, $homeId): int {
	$db->insert('pageblock', ['clientid' => $owner, 'pageid' => $homeId, 'parentid' => $parent, 'type' => $type, 'data' => json_encode($data), 'activated' => $active]);
	return (int)$db->lastInsertId();
};
$hero = $block('hero', ['title' => 'Real block content']);
checkLive(liveCheck($service->inspect(51), 'page_content')['total'] === 0, 'Valid block-only home page is falsely empty');
$db->update('pageblock', ['activated' => 0], ['id = ?' => $hero]);
$block('text', ['text' => '<p>&nbsp; &#8203;</p>']);
$block('unknown', ['title' => 'Unknown block']);
$invalidBlock = $block('text', []);
$db->update('pageblock', ['data' => 'invalid JSON'], ['id = ?' => $invalidBlock]);
$block('hero', ['title' => 'Foreign block'], 0, 1, 8);
$block('text', ['text' => 'Orphan block'], 99999);
checkLive(liveCheck($service->inspect(51), 'page_content')['total'] === 1, 'Inactive, foreign, orphan or empty blocks count as page content');
$cards = $block('cards', []); $card = $block('card', ['text' => '<p>Visible child</p>'], $cards);
checkLive(liveCheck($service->inspect(51), 'page_content')['total'] === 0, 'Active nested card content ignored');
$db->update('pageblock', ['activated' => 0], ['id = ?' => $cards]);
checkLive(liveCheck($service->inspect(51), 'page_content')['total'] === 1, 'Child of inactive block treated as public');
$image = $block('image_text', ['image' => '/media/images/fixture.png']);
checkLive(liveCheck($service->inspect(51), 'page_content')['total'] === 0, 'Valid image-only block page is falsely empty');
$db->update('pageblock', ['data' => '{"image":"/media/images/missing.png"}'], ['id = ?' => $image]);
checkLive(liveCheck($service->inspect(51), 'page_content')['total'] === 1, 'Missing image makes an empty block usable');
$contactBlock = $block('contact', []);
checkLive(liveCheck($service->inspect(51), 'page_content')['total'] === 0, 'Enabled contact block falsely empty');
$db->update('shop', ['contactenabled' => 0], 'id = 51');
checkLive(liveCheck($service->inspect(51), 'page_content')['total'] === 1, 'Disabled contact block counts as content');
$db->update('shop', ['contactenabled' => 1], 'id = 51');
$db->update('pageblock', ['activated' => 0], ['id = ?' => $contactBlock]);
$db->update('page', ['content' => '<h1>&nbsp;</h1><p> &#8203; </p>'], ['id = ?' => $homeId]);
checkLive(liveCheck($service->inspect(51), 'page_content')['total'] === 1, 'Empty legacy HTML counts as content');
$db->update('page', ['content' => '<p>Legacy body</p>'], ['id = ?' => $homeId]);
checkLive(liveCheck($service->inspect(51), 'page_content')['total'] === 0, 'Legacy body ignored');
$db->insert('page', ['clientid' => 7, 'shopid' => 51, 'title' => 'Inactive page', 'activated' => 0]);
$db->insert('page', ['clientid' => 8, 'shopid' => 51, 'title' => 'Foreign page', 'activated' => 1]);

// Fixed query count and bounded details over a larger synthetic, fully assigned catalog.
$db->getProfiler()->setEnabled(true); $db->getProfiler()->clear();
$service->inspect(51); $smallQueries = $db->getProfiler()->getTotalNumQueries();
$db->beginTransaction();
for ($i = 1000; $i < 2000; $i++) {
	$db->insert('item', ['id' => $i, 'clientid' => 7, 'shopid' => 51, 'shopcatid' => 151, 'catid' => 0, 'shopenabled' => 1, 'price' => 100, 'currency' => 'EUR', 'taxid' => 71, 'packweight' => 5]);
	$db->insert('shopitemshipping', ['clientid' => 7, 'shopid' => 51, 'itemid' => $i, 'classid' => $parcel, 'active' => 1, 'packages_per_unit' => 1, 'separate' => 0]);
}
for ($i = 0; $i < 100; $i++) {
	$db->insert('page', ['clientid' => 7, 'shopid' => 51, 'title' => 'Block page ' . $i, 'activated' => 1]);
	$pageId = (int)$db->lastInsertId();
	$db->insert('pageblock', ['clientid' => 7, 'pageid' => $pageId, 'parentid' => 0, 'type' => 'cards', 'data' => '{}', 'activated' => 1]);
	$parentId = (int)$db->lastInsertId();
	$db->insert('pageblock', ['clientid' => 7, 'pageid' => $pageId, 'parentid' => $parentId, 'type' => 'card', 'data' => '{"text":"<p>Visible content</p>"}', 'activated' => 1]);
}
$db->commit();
$db->getProfiler()->clear(); $started = microtime(true); $memoryBefore = memory_get_usage(true);
$largeReport = $service->inspect(51); $elapsed = microtime(true) - $started; $largeQueries = $db->getProfiler()->getTotalNumQueries();
$descriptions = liveCheck($largeReport, 'item_descriptions');
checkLive($descriptions['total'] === 1003 && count($descriptions['findings']) === 20 && $descriptions['hidden'] === 983, 'Bounded output changes full finding totals');
checkLive(array_column($descriptions['findings'], 'id') === array_merge([501,502,503], range(1000,1016)), 'Finding output order is unstable');
checkLive($largeQueries === $smallQueries, 'Readiness adds queries per item or page: ' . $smallQueries . ' -> ' . $largeQueries);
checkLive(liveCheck($largeReport, 'page_content')['total'] === 0, 'Large nested block-only page set is falsely empty');
foreach ($db->getProfiler()->getQueryProfiles() as $profile) checkLive(!preg_match('/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP)\b/i', $profile->getQuery()), 'Readiness writes business data');
echo 'METRIC: 1004 assigned items / 1004 enabled, ' . $largeQueries . ' queries (small: ' . $smallQueries . '), ' . round($elapsed, 3) . ' seconds, ' . (memory_get_peak_usage(true) - $memoryBefore) . " peak additional bytes\n";
$db->getProfiler()->setEnabled(false);
// Keep a small long-title warning in the HTTP/browser fixture, without altering test assertions.
$db->update('item', ['deleted' => 1], 'id >= 1000 AND clientid = 7');
$db->update('item', ['deleted' => 1], 'id = 504');
$db->insert('category', ['id' => 153, 'parentid' => 0, 'clientid' => 7, 'shopid' => 51, 'type' => 'shop', 'title' => 'Empty <category>', 'activated' => 1]);
$categoryFinding = liveCheck($service->inspect(51), 'empty_categories')['findings'][0];
checkLive($categoryFinding['type'] === 'category' && $categoryFinding['id'] === 153 && $categoryFinding['title'] === 'Empty <category>' && $categoryFinding['route'] === ['module' => 'admin', 'controller' => 'category', 'action' => 'edit', 'id' => 153], 'Empty category finding/link is incorrect');
$db->update('category', ['deleted' => 1], 'id = 153');
$db->update('page', ['content' => '<p> </p>'], ['id = ?' => $homeId]);
$pageFinding = liveCheck($service->inspect(51), 'page_content')['findings'][0];
checkLive($pageFinding['type'] === 'page' && $pageFinding['id'] === $homeId && $pageFinding['route'] === ['module' => 'admin', 'controller' => 'page', 'action' => 'edit', 'id' => $homeId], 'Empty page finding/link is incorrect');
$db->update('page', ['content' => '<p>Legacy body</p>'], ['id = ?' => $homeId]);
foreach (['de_DE', 'en_US'] as $locale) {
	$translator = new DEEC_Translate($locale); $translator->loadModule('admin');
	$view = new class($translator) extends Zend_View {
		public function __construct(private DEEC_Translate $translator) { parent::__construct(); }
		public function translate($key, ...$args) { return $this->translator->t($key); }
	};
	$view->setScriptPath($root . '/application/modules/admin/views/scripts');
	$view->report = $service->inspect(51);
	$view->report['checks'][0]['detail'] = '<script>synthetic</script>';
	$html = $view->render('shop/_readiness.phtml');
	checkLive(!str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;'), 'Readiness detail XSS: ' . $locale);
	checkLive(!str_contains($html, 'ADMIN_GOLIVE_'), 'Missing readiness translation: ' . $locale);
	checkLive(str_contains($html, '&lt;script&gt;fixture&lt;/script&gt;') && str_contains($html, '/items/item/edit/id/503'), 'Record designation escaping or link rendering failed: ' . $locale);
	$view->report = $largeReport;
	$html = $view->render('shop/_readiness.phtml');
	$descriptionHtml = explode('data-check="page_content"', explode('data-check="item_descriptions"', $html, 2)[1], 2)[0];
	checkLive(str_contains($descriptionHtml, '1003') && str_contains($descriptionHtml, '983') && substr_count($descriptionHtml, 'data-record-type=') === 20 && !str_contains($descriptionHtml, 'data-record-id="1017"'), 'Finding totals or hidden limit not visible: ' . $locale);
}
echo "PASS: $checks shop go-live, schema guards, read-only snapshots, isolation and deleted-host checks\n";
