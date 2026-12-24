<?php

require __DIR__.'/map-bootstrap.php';
$checks = 0;
function autoCheck(bool $condition, string $message): void { global $checks; if (!$condition) throw new RuntimeException($message); $checks++; }
require_once $root.'/tools/migrations/Inspector.php';
$freshColumns = $db->fetchAll('SHOW COLUMNS FROM address');
$db->query('ALTER TABLE address DROP INDEX geocoding_due');
foreach (['geoversion', 'geostatus', 'geoattempts', 'geonext', 'geoaccuracy'] as $column) $db->query('ALTER TABLE address DROP COLUMN '.$column);
$db->query('DROP TABLE contact_geocoding_quota');
$legacy = $db->fetchAll('SELECT id, latitude, longitude, geoupdated FROM address ORDER BY id');
$geo = new Contacts_Model_AutomaticGeocoding($db);
$contact = (int)$db->fetchOne("SELECT parentid FROM address WHERE module='contacts' AND controller='contact' AND type='billing' AND deleted=0 AND clientid=1 LIMIT 1");
autoCheck($geo->status($contact, 1)['status'] === 'schema_required', 'Missing schema lacks an actionable status');
$model = (new Contacts_Model_DbTable_Address())->setClientId(1);
$selected = $geo->selected($contact, 1);
$before = $db->fetchAll('SELECT * FROM address ORDER BY id');
try { $model->updateById((int)$selected['id'], ['city' => 'Must roll back']); throw new RuntimeException('Missing schema accepted a postal change'); }
catch (Zend_Db_Statement_Exception $error) {}
autoCheck($before === $db->fetchAll('SELECT * FROM address ORDER BY id'), 'Failed auto-save changed addresses or coordinates');
$migration = file_get_contents($root.'/install/config/migrations/1.1.8-1.1.9/004-contact-geocoding.sql');
foreach (DewawiMigrationInspector::statements($migration) as $statement) $db->query($statement)->closeCursor();
autoCheck($legacy === $db->fetchAll('SELECT id, latitude, longitude, geoupdated FROM address ORDER BY id'), 'Migration changed historical positions');
$migratedColumns = array_column($db->fetchAll('SHOW COLUMNS FROM address'), null, 'Field');
foreach ($freshColumns as $column) autoCheck($migratedColumns[$column['Field']] === $column, 'Fresh/upgrade column definition differs');
autoCheck(array_column($db->fetchAll("SHOW INDEX FROM address WHERE Key_name = 'geocoding_due'"), 'Column_name') === ['clientid', 'geostatus', 'geonext'], 'Due index differs after migration');

mapActor();
$db->update('permission', ['contacts' => json_encode(['contact' => ['view', 'edit', 'add', 'delete']])], ['userid = ?' => 1]);
$configPath = $work.'/automatic.ini';
putenv('DEWAWI_AUTOMATIC_GEOCODING_CONFIG='.$configPath);
$approvalRows = [];
function autoConfig(bool $enabled = true, bool $approve = true): void {
	global $configPath, $approvalRows;
	$text = "[provider]\nenabled = ".($enabled ? 'true' : 'false')."\napi_key = synthetic_private_key_1234\nprocessing_approval = TEST-PROCESSING\nterms_approval = TEST-TERMS\napproval_valid_until = 4102444800\ndaily_credits = 100\ninterval_seconds = 1\n[tenant:1]\nenabled = true\napproval_reference = TEST-TENANT\n";
	if ($approve) foreach ($approvalRows as $row) $text .= '[address:'.Contacts_Model_AutomaticGeocoding::fingerprint($row)."]\npublic = true\nnon_personal = true\nnon_confidential = true\nreview_reference = TEST-REVIEW\n";
	file_put_contents($configPath, $text); chmod($configPath, 0600);
}
function autoApprove(int $id): void {
	global $db, $approvalRows;
	$approvalRows[] = $db->fetchRow('SELECT * FROM address WHERE id = ?', [$id]); autoConfig();
}
$clock = time();
class AutoTestWorker extends Contacts_Model_GeocodingWorker {
	public int $clock;
	public array $calls = [];
	public string $behavior = 'city';
	public $during = null;
	protected function now(): int { return $this->clock; }
	protected function request(array $fields, string $key): array {
		$this->calls[] = $fields;
		if ($this->during) { $callback = $this->during; $this->during = null; $callback(); }
		if ($this->behavior === 'throw') throw new RuntimeException('synthetic failure');
		if ($this->behavior === 'limit') return [429, [], $this->clock + 600];
		if ($this->behavior === 'denied') return [403, [], 0];
		if ($this->behavior === 'empty') return [200, ['type' => 'FeatureCollection', 'features' => []], 0];
		$props = ['lat' => 51.2, 'lon' => 6.7, 'country_code' => $fields['country'], 'postcode' => $fields['postcode'], 'city' => $fields['city'], 'result_type' => 'city', 'rank' => ['confidence_city_level' => 1, 'match_type' => 'match_by_city_or_disrict']];
		if ($this->behavior === 'wrong') $props['country_code'] = 'xx';
		if ($this->behavior === 'building') $props = array_replace($props, ['street' => 'test road', 'housenumber' => '12', 'result_type' => 'building', 'rank' => ['confidence' => 1, 'confidence_city_level' => 1, 'confidence_street_level' => 1, 'confidence_building_level' => 1, 'match_type' => 'full_match']]);
		return [200, ['type' => 'FeatureCollection', 'features' => [['properties' => $props, 'geometry' => ['type' => 'Point', 'coordinates' => [6.7, 51.2]]]]], 0];
	}
}
$worker = new AutoTestWorker($db, $configPath); $worker->clock = $clock;
$model = (new Contacts_Model_DbTable_Address())->setClientId(1);
function autoContact(array $data = []): int {
	global $db, $model;
	$db->insert('contact', ['clientid' => 1, 'catid' => 0, 'name1' => 'PRIVATE NAME MUST NEVER LEAVE', 'created' => '2026-01-01 00:00:00']);
	$contact = (int)$db->lastInsertId();
	return $model->createForParent($contact, 'contacts', 'contact', $data + ['type' => 'billing', 'street' => 'Test Road 12', 'postcode' => '12345', 'city' => 'Test City', 'country' => 'DE']);
}
function autoRow(int $id): array { global $db; return $db->fetchRow('SELECT * FROM address WHERE id = ?', [$id]); }
function autoRun(int $id): array {
	global $db, $worker;
	$worker->clock += 1000;
	$db->update('address', ['geonext' => 0], ['id = ?' => $id]);
	return $worker->run(1, 100);
}
autoConfig();
$id = autoContact(); autoApprove($id);
autoCheck(autoRow($id)['geostatus'] === 'blocked' && autoRow($id)['geoversion'] !== null, 'New billing address was not durably queued');
$result = autoRun($id);
autoCheck($result['external_requests'] === 1 && autoRow($id)['geoaccuracy'] === 'city', 'Approved complete address did not resolve');
autoCheck(array_keys($worker->calls[0]) === ['street', 'postcode', 'city', 'country'] && !str_contains(json_encode($worker->calls), 'PRIVATE'), 'Provider payload leaked names/IDs');
$before = autoRow($id); $model->updateById($id, ['phone' => '123']);
autoCheck(autoRow($id)['geoversion'] === $before['geoversion'] && autoRow($id)['latitude'] === $before['latitude'], 'Phone change invalidated coordinates');
$model->updateById($id, ['city' => 'Corrected City']);
autoCheck(autoRow($id)['latitude'] === null && autoRow($id)['longitude'] === null && autoRow($id)['geoupdated'] === null && autoRow($id)['geoversion'] !== $before['geoversion'], 'Postal correction did not atomically invalidate old position');
autoCheck(autoRun($id)['external_requests'] === 0 && autoRow($id)['geostatus'] === 'blocked', 'Old privacy approval authorized changed address');
autoApprove($id); autoRun($id);
$partial = autoContact(['street' => '', 'city' => '']);
autoCheck(autoRun($partial)['external_requests'] === 0 && autoRow($partial)['geostatus'] === 'incomplete', 'Incomplete address reached provider');
foreach (['street' => 'Test Road 12', 'city' => 'Test City'] as $field => $value) $model->updateById($partial, [$field => $value]);
autoApprove($partial); $worker->behavior = 'building'; autoRun($partial);
autoCheck(autoRow($partial)['geoaccuracy'] === 'building', 'Auto-save completion/building match failed');
foreach ([['12 A Street', 'SW1A 2AA', 'London', 'GB'], ['１２ 中央通り', '100-0001', '千代田区', 'JP'], ["Test\r\nRoad 12 a", 'H2X 1Y4', 'Montréal', 'CA']] as [$street, $postcode, $city, $country]) {
	$fields = DEEC_Geoapify::fields(compact('street', 'postcode', 'city', 'country'));
	autoCheck($fields !== null && $fields['city'] === DEEC_Geoapify::text($city), 'International/Unicode input rejected');
}
foreach (['empty', 'wrong'] as $behavior) {
	$target = autoContact(); autoApprove($target); $worker->behavior = $behavior; autoRun($target);
	autoCheck(autoRow($target)['geostatus'] === 'no_match' && autoRow($target)['latitude'] === null, 'Ambiguous/no-match point accepted');
	autoCheck(autoRun($target)['external_requests'] === 0, 'Permanent no-match retried endlessly');
}
$worker->behavior = 'throw'; $target = autoContact(); autoApprove($target);
for ($attempt = 1; $attempt <= 5; $attempt++) {
	autoRun($target); $row = autoRow($target);
	autoCheck((int)$row['geoattempts'] === $attempt && (int)$row['geonext'] > $worker->clock, 'Attempt/backoff was not persisted');
}
autoCheck(autoRow($target)['geostatus'] === 'unavailable' && autoRun($target)['external_requests'] === 0, 'Retry ceiling failed');
$limited = autoContact(); autoApprove($limited); $worker->behavior = 'limit'; autoRun($limited);
autoCheck(autoRow($limited)['geostatus'] === 'retry' && (int)autoRow($limited)['geonext'] === $worker->clock + 600, 'Retry-After lost');
$other = autoContact(); autoApprove($other);
autoCheck($worker->run(1, 100)['external_requests'] === 0, 'Global provider cooldown ignored');
$db->update('address', ['geostatus' => 'no_match'], ['id = ?' => $limited]);
$worker->behavior = 'city'; autoRun($other);
$stale = autoContact(); autoApprove($stale);
$worker->during = function() use ($model, $stale): void {
	$model->updateById($stale, ['city' => 'Version B']); $version = autoRow($stale)['geoversion'];
	$model->updateById($stale, ['city' => 'Test City']);
	autoCheck(autoRow($stale)['geoversion'] !== $version, 'ABA postal edits did not change revision');
};
autoRun($stale);
autoCheck(autoRow($stale)['latitude'] === null, 'Old result accepted after rapid ABA edits');
autoApprove($stale); autoRun($stale);
$old = autoRow($stale);
$second = $model->createForParent((int)$old['parentid'], 'contacts', 'contact', ['type' => 'billing', 'street' => 'Test Road 12', 'postcode' => '12345', 'city' => 'Test City', 'country' => 'DE']);
autoApprove($second); $worker->during = function() use ($model, $stale): void { $model->deleteById($stale); };
$model->updateById($stale, ['city' => 'New City']); autoApprove($stale); autoRun($stale);
autoCheck(autoRow($stale)['latitude'] === null && (int)autoRow($stale)['deleted'] === 1, 'Deleted address received result');
autoRun($second); autoCheck(autoRow($second)['latitude'] !== null, 'Replacement billing address was not processed');
$switch = autoContact(); autoApprove($switch); $switchRow = autoRow($switch);
$alt = $model->createForParent((int)$switchRow['parentid'], 'contacts', 'contact', ['type' => 'shipping', 'street' => 'Test Road 12', 'postcode' => '12345', 'city' => 'Test City', 'country' => 'DE']); autoApprove($alt);
$worker->during = function() use ($model, $switch, $alt): void { $model->updateById($switch, ['type' => 'shipping']); $model->updateById($alt, ['type' => 'billing']); };
autoRun($switch); autoCheck(autoRow($switch)['latitude'] === null, 'Address type switch accepted obsolete result'); autoRun($alt);
$revoked = autoContact(); autoApprove($revoked); $worker->during = static function(): void { autoConfig(false); }; autoRun($revoked);
autoCheck(autoRow($revoked)['latitude'] === null && autoRow($revoked)['geostatus'] === 'blocked', 'Revoked approval accepted result');
autoCheck(autoRun($revoked)['external_requests'] === 0, 'Disabled provider was called');
autoConfig();
// Independent SQL connection contends for the installation-wide worker lock.
$connection = Zend_Db::factory('Pdo_Mysql', ['unix_socket' => $work.'/mysql.sock', 'host' => 'localhost', 'username' => 'root', 'password' => '', 'dbname' => 'contact_map_test']);
$name = 'dewawi.geo.'.substr(hash('sha256', 'contact_map_test'), 0, 32);
$connection->fetchOne('SELECT GET_LOCK(?, 0)', [$name]);
autoCheck($worker->run(1, 100)['status'] === 'busy', 'Parallel worker was allowed');
$connection->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
// Tenant mismatch, parent deletion and leases are checked before accepting any point.
foreach (['clientid' => 3, 'deleted' => 1] as $field => $value) {
	$target = autoContact(); autoApprove($target); $parent = autoRow($target)['parentid'];
	$worker->during = function() use ($db, $parent, $field, $value): void { $db->update('contact', [$field => $value], ['id = ?' => $parent]); };
	autoRun($target); autoCheck(autoRow($target)['latitude'] === null, 'Changed/deleted parent received a result');
}
$historyId = (int)$db->fetchOne('SELECT id FROM address WHERE geoversion IS NULL AND latitude IS NOT NULL LIMIT 1');
$historic = autoRow($historyId); $model->updateById($historyId, ['phone' => '456']);
autoCheck(autoRow($historyId)['latitude'] === $historic['latitude'] && autoRow($historyId)['geoversion'] === null, 'Historical position requeued by nonpostal edit');
autoCheck(!str_contains(json_encode($worker->diagnose(1)), 'synthetic_private_key'), 'Diagnostics exposed credentials');
// Lease recovery, quotas, inactive-address selection and privacy defaults.
$lease = autoContact(); autoApprove($lease);
$db->update('address', ['geostatus' => 'processing', 'geoattempts' => 1, 'geonext' => $worker->clock + 120], ['id = ?' => $lease]);
autoCheck($worker->run(1, 100)['external_requests'] === 0, 'Unexpired lease was reclaimed');
$worker->clock += 121; $worker->run(1, 100);
autoCheck(autoRow($lease)['latitude'] !== null && (int)autoRow($lease)['geoattempts'] === 2, 'Expired lease was not resumed');
$quotaId = autoContact(); autoApprove($quotaId);
$db->update('contact_geocoding_quota', ['day' => gmdate('Y-m-d', $worker->clock), 'credits' => 100, 'next_at' => 0], 'id = 1');
autoCheck($worker->run(1, 100)['external_requests'] === 0 && (int)autoRow($quotaId)['geoattempts'] === 0, 'Daily budget exceeded or counted a waiting attempt');
$worker->clock = strtotime(gmdate('Y-m-d', $worker->clock).' +1 day UTC') + 1; $dayResult = $worker->run(1, 100);
autoCheck($dayResult['external_requests'] === 1, 'UTC daily budget stayed blocked');
$worker->clock += 2; $worker->run(1, 100);
autoCheck(autoRow($quotaId)['latitude'] !== null, 'UTC daily budget did not resume');
$unapproved = autoContact();
autoCheck(autoRun($unapproved)['external_requests'] === 0, 'New address inherited a contact approval');
$db->update('address', ['geostatus' => 'no_match'], ['id = ?' => $unapproved]);
$sorted = autoContact(); $sortedRow = autoRow($sorted); autoApprove($sorted);
$historicalSecond = ['parentid' => $sortedRow['parentid'], 'clientid' => 1, 'module' => 'contacts', 'controller' => 'contact', 'type' => 'billing', 'ordering' => 20, 'street' => 'Test Road 12', 'postcode' => '12345', 'city' => 'Test City', 'country' => 'DE'];
$db->insert('address', $historicalSecond); $secondId = (int)$db->lastInsertId(); autoApprove($secondId);
$worker->during = function() use ($model, $secondId): void { $model->moveOrdering($secondId, 'up'); };
autoRun($sorted);
autoCheck(autoRow($sorted)['latitude'] === null && autoRow($secondId)['geoversion'] !== null, 'Sort applied stale point or failed to queue a legacy replacement');
autoRun($secondId); autoCheck(autoRow($secondId)['latitude'] !== null, 'Sorted legacy replacement did not resolve');
$recreated = autoContact(); autoApprove($recreated); $parent = autoRow($recreated)['parentid'];
$worker->during = function() use ($db, $parent): void { $db->update('contact', ['created' => '2026-02-01 00:00:00'], ['id = ?' => $parent]); };
autoRun($recreated); autoCheck(autoRow($recreated)['latitude'] === null, 'Recreated parent accepted old result');
$db->update('address', ['geostatus' => 'no_match'], ['id = ?' => $recreated]);
$db->insert('contact', ['clientid' => 3, 'catid' => 0, 'name1' => 'Foreign']); $foreignParent = (int)$db->lastInsertId();
$foreignAddress = (new Contacts_Model_DbTable_Address())->setClientId(3)->createForParent($foreignParent, 'contacts', 'contact', ['type' => 'billing', 'street' => 'Test Road 12', 'postcode' => '12345', 'city' => 'Test City', 'country' => 'DE']); autoApprove($foreignAddress);
autoCheck($worker->run(3, 100)['external_requests'] === 0 && autoRow($foreignAddress)['latitude'] === null, 'Unreleased tenant reached provider');
autoConfig(false); $offline = autoContact(); $model->updateById($offline, ['city' => 'Saved offline']);
autoCheck(autoRow($offline)['city'] === 'Saved offline', 'Disabled provider blocked address saving');
$db->update('address', ['geostatus' => 'no_match'], ['id = ?' => $offline]);
autoConfig();

// Exercise actual status action, object access and translation; no provider data in JSON.
Zend_Layout::startMvc();
Zend_Controller_Front::getInstance()->setControllerDirectory(['contacts' => $root.'/application/modules/contacts/controllers']);
require_once $root.'/application/modules/contacts/controllers/AddressController.php';
class AutoTestController extends Contacts_AddressController { public function init() {} }
function autoStatus(int $parent, int $tenant = 1, bool $read = true): array {
	mapActor($tenant, $read);
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$request = new Zend_Controller_Request_Http(); $request->setModuleName('contacts')->setControllerName('address')->setActionName('geocodingstatus')->setParam('parentid', $parent);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	$controller = new AutoTestController($request, $response); $controller->geocodingstatusAction();
	return [$response->getHttpResponseCode(), json_decode($response->getBody(), true)];
}
$parent = (int)autoRow($id)['parentid'];
[$code, $body] = autoStatus($parent);
autoCheck($code === 200 && $body['ok'] && array_keys($body) === ['ok', 'status', 'message'], 'Status projection/translation failed');
autoCheck(autoStatus($parent, 2)[0] === 200, 'Parent-child sharing denied');
autoCheck(autoStatus($parent, 3)[0] === 404 && autoStatus($parent, 1, false)[0] === 404, 'Foreign/unauthorized contact status leaked');
mapActor();
$form = new Contacts_Form_Contact(); $form->setValue('id', $parent);
$html = $form->renderElement('address');
autoCheck(str_contains($html, 'data-contact-geocoding') && !str_contains($html, 'synthetic_private_key') && !str_contains($html, 'CONTACTS_GEO_'), 'Status did not use existing form structure');

// Real CLI against an explicitly selected disposable DB, without installation config discovery.
$schema = file_get_contents($root.'/install/config/structure.sql');
foreach (['client', 'user'] as $table) {
	if (!preg_match('/CREATE TABLE IF NOT EXISTS `'.$table.'` .*?;/s', $schema, $match)) throw new RuntimeException('Missing CLI fixture table: '.$table);
	$db->query($match[0]);
}
foreach ([1 => 0, 2 => 1, 3 => 0] as $tenant => $parent) {
	$db->insert('client', ['id' => $tenant, 'parentid' => $parent, 'activated' => 1]);
	$db->insert('user', ['id' => $tenant, 'clientid' => $tenant, 'password' => '', 'activated' => 1]);
}
$cliRoot = $work.'/cli-root'; mkdir($cliRoot.'/application/cli', 0700, true);
copy($root.'/application/cli/contact-geocoding-worker.php', $cliRoot.'/application/cli/contact-geocoding-worker.php');
symlink($root.'/library', $cliRoot.'/library');
foreach (['models', 'modules'] as $part) symlink($root.'/application/'.$part, $cliRoot.'/application/'.$part);
$db->query("CREATE USER 'automatic_readonly'@'localhost' IDENTIFIED BY ''");
$db->query('GRANT SELECT ON contact_map_test.* TO automatic_readonly@localhost');
$dbConfig = $work.'/database.ini';
file_put_contents($dbConfig, "[synthetic]\nresources.db.adapter = pdo_mysql\nresources.db.params.unix_socket = ".$work."/mysql.sock\nresources.db.params.host = localhost\nresources.db.params.username = automatic_readonly\nresources.db.params.password = \"\"\nresources.db.params.dbname = contact_map_test\nresources.db.params.charset = utf8\n");
function autoCli(array $args): array {
	global $cliRoot;
	$process = proc_open(array_merge(['php', '-d', 'allow_url_fopen=0', '-d', 'disable_functions=curl_init', $cliRoot.'/application/cli/contact-geocoding-worker.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output = stream_get_contents($pipes[1]); $errors = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); return [proc_close($process), $output, $errors];
}
$args = ['--client=1', '--user=1', '--config='.$dbConfig, '--environment=synthetic', '--geocoding-config='.$configPath];
$rowsBeforeCli = $db->fetchAll('SELECT * FROM address ORDER BY id');
[$exit, $output, $errors] = autoCli($args);
autoCheck($exit === 0 && json_decode($output, true)['external_requests'] === 0 && $errors === '', 'CLI status failed: '.$errors);
[$exit, $output, $errors] = autoCli(array_merge($args, ['--mode=review', '--contact='.(int)autoRow($id)['parentid']]));
autoCheck($exit === 0 && strlen(json_decode($output, true)['fingerprint']) === 64, 'CLI review failed');
[$exit, $output] = autoCli(array_replace($args, [0 => '--client=2', 1 => '--user=2']));
autoCheck($exit === 0 && json_decode($output, true)['statuses'] !== [], 'CLI parent-child scope failed');
[$exit, $output, $errors] = autoCli(array_replace($args, [1 => '--user=3']));
autoCheck($exit === 1 && $output === '' && !str_contains($errors, 'SELECT'), 'CLI tenant denial leaked internals');
autoCheck($rowsBeforeCli === $db->fetchAll('SELECT * FROM address ORDER BY id'), 'Status/review CLI wrote addresses');

$browserAddress = autoContact();
$db->update('address', ['latitude' => 51.2, 'longitude' => 6.7, 'geostatus' => 'available', 'geoaccuracy' => 'city'], ['id = ?' => $browserAddress]);
file_put_contents($work.'/automatic-fixture.json', json_encode(['address' => $browserAddress, 'contact' => (int)autoRow($browserAddress)['parentid']]));
echo 'PASS: '.$checks." automatic geocoding, migration, worker, ACL and form checks\n";
