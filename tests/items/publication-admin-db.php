<?php

// Independent synthetic RENOCOLD website, not the real installation.
$db->update('user', ['admin' => 1], ['id = ?' => 50]); technicalContext(50, 500);
$db->insert('shop', ['clientid' => 500, 'title' => 'RENOCOLD synthetic test', 'url' => 'https://renocold.example.test', 'activated' => 1, 'catalogenabled' => 1, 'inquiryenabled' => 1]); $adminSite = (int)$db->lastInsertId();
$db->insert('category', ['clientid' => 500, 'shopid' => $adminSite, 'type' => 'shop', 'activated' => 1, 'title' => 'Synthetic permitted machines']); $adminCategory = (int)$db->lastInsertId();
$adminAssignments = $adminItems = [];
foreach(range(0, 4) as $index) {
 $sku = 'RENOCOLD-SYNTHETIC-'.$index;
 $db->insert('item', ['clientid' => 500, 'sku' => $sku, 'manufacturersku' => $sku, 'title' => $sku, 'shopid' => $adminSite, 'shopcatid' => $adminCategory, 'shopenabled' => 0]); $adminItems[] = (int)$db->lastInsertId();
 $adminAssignments[$sku] = ['ENV-'.array_keys($items)[$index], 1, 1, 'R454B'];
}
bergcoldImportAttributes($adminAssignments);
$unboundForm = json_decode($formRow['fields'], true); foreach(['catalog_key','catalog_revision','catalog_sha256','publication_key'] as $field) unset($unboundForm['_settings']['selection'][$field]);
$check(count(Shops_Model_FormConfig::normalize($unboundForm)) === 2, 'Unpublished form requires manual catalog hashes');
$badForm = $unboundForm; $badForm['_settings']['selection']['publication_key'] = 'forged:publication'; $reject(fn() => Shops_Model_FormConfig::normalize($badForm), 'Published form accepted missing technical bindings');
$db->insert('shopinquiryform', ['clientid' => 500, 'shopid' => $adminSite, 'title' => 'RENOCOLD sizing', 'fields' => json_encode($unboundForm)]); $adminForm = (int)$db->lastInsertId();
$admin = new Admin_Service_BergcoldPublication();
$check($admin->options($adminSite)['machines'] === [], 'Reading publication options published existing hidden assignments');
foreach($adminItems as $adminItem) {
 $itemDb = new Items_Model_DbTable_Item(); $currentAssignment = $itemDb->getById($adminItem);
 $itemDb->updateById($adminItem, (new Items_Service_ShopAssignment())->normalize(['shopcatid' => $adminCategory], $currentAssignment));
}
$options = $admin->options($adminSite);
$check(count($options['machines']) === 5 && count($options['forms']) === 1, 'RENOCOLD site choices leak other sites');
$settingsInput = ['formid' => $adminForm, 'categories' => [$adminCategory], 'fields' => ['description'], 'ranges' => ['water_outlet_degC' => ['min' => '-20', 'max' => '35'], 'ambient_degC' => ['min' => '-30', 'max' => '55'], 'required_cooling_kW' => ['min' => '0.1', 'max' => '1000']], 'rights_reference' => 'SYNTHETIC RIGHTS CONFIRMATION - NOT REAL PERMISSION', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time()+86400)];
$beforeForm = $db->fetchOne('SELECT fields FROM shopinquiryform WHERE id = ?', [$adminForm]); $beforeFiles = scandir($path);
$adminPlan = $admin->preview($adminSite, $settingsInput);
$check(count($adminPlan['binding']['prepared']['catalog']->machines) === 5 && $beforeFiles === scandir($path) && $beforeForm === $db->fetchOne('SELECT fields FROM shopinquiryform WHERE id = ?', [$adminForm]), 'Preview wrote files or form');
$reject(fn() => $admin->publish($adminSite, $adminPlan, false), 'Unconfirmed source rights published');
$reject(fn() => $admin->preview($site, $settingsInput), 'Foreign site form/category accepted');
$bad = $settingsInput; $bad['machines'] = [$entries[0]->itemid]; $reject(fn() => $admin->preview($adminSite, $bad), 'Foreign website machine selected');
$db->update('item', ['shopenabled' => 0], ['id = ?' => $adminItems[0]]); $reject(fn() => $admin->publish($adminSite, $adminPlan, true), 'Visibility changed after preview'); $db->update('item', ['shopenabled' => 1], ['id = ?' => $adminItems[0]]);
$db->query("CREATE TRIGGER publication_form_failure BEFORE UPDATE ON shopinquiryform FOR EACH ROW BEGIN IF NEW.id = ".$adminForm." THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic publication failure'; END IF; END");
try { $admin->publish($adminSite, $adminPlan, true); throw new RuntimeException('Failed publication accepted'); } catch(Zend_Db_Exception $e) { $check(true, 'Publication failure rejected'); } finally { $db->query('DROP TRIGGER publication_form_failure'); }
$check($beforeForm === $db->fetchOne('SELECT fields FROM shopinquiryform WHERE id = ?', [$adminForm]), 'Failed publication changed form');
$admin->publish($adminSite, $adminPlan, true);
$managedForm = $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ?', [$adminForm]); $managedSettings = json_decode($managedForm['fields'], true)['_settings']['selection'];
$check($managedSettings['publication_key'] !== $settings['publication_key'] && isset($managedSettings['catalog_sha256']), 'Publication bindings not generated');
$managedPath = $path.'/500-'.$adminSite.'-'.hash('sha256', $managedSettings['publication_key']).'.json'; $publishedBytes = file_get_contents($managedPath);
$scope(500, $adminSite); $managedResult = $adapter->compare($managedSettings, $input);
$check(count($managedResult['candidates']) === 3 && !$managedResult['eligible'], 'Managed publication not usable / top 3');
$manual = $adapter->compare($managedSettings, array_replace($input, ['water_outlet_degC' => '30'])); $check(!$manual['candidates'] && !$manual['invalid'], 'Operator range confused with envelope approval');
$managedValues = $values; $managedValues['bergcold_choice'] = $managedResult['candidates'][0]['choice']; $managedToken = bin2hex(random_bytes(16));
$managedSaved = $adapter->submit($managedForm, $managedValues, $managedValues, $managedToken); $stored = $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$managedSaved['id']]);
$scope(500, $site); $check(count($adapter->compare($settings, $input)['candidates']) === 3, 'New site changed existing publication');
technicalContext(50, 500);
$reject(fn() => $admin->publish($adminSite, $adminPlan, true), 'Stale publication preview reused');
$admin->revoke($adminSite, $adminForm); $scope(500, $adminSite);
$reject(fn() => $adapter->compare($managedSettings, $input), 'Managed revocation ignored');
$check(!$adapter->submit($managedForm, $managedValues, $managedValues, $managedToken)['inserted'] && $stored === $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$managedSaved['id']]), 'Revocation changed history');
$db->insert('user', ['id' => 21, 'clientid' => 200, 'admin' => 1, 'activated' => 1, 'password' => '']); technicalContext(21, 200); $reject(fn() => $admin->revoke($adminSite, $adminForm), 'Foreign tenant administration');
technicalContext(50, 500); $db->update('user', ['admin' => 0], ['id = ?' => 50]); technicalContext(50, 500); $reject(fn() => $admin->options($adminSite), 'Missing admin permission');
$db->update('user', ['admin' => 1], ['id = ?' => 50]); technicalContext(50, 500);
$selectionFixture = require __DIR__.'/publication-selection-db.php';
require __DIR__.'/publication-configuration-db.php';
$databaseFixture = require __DIR__.'/selection-publication-db.php';
file_put_contents($work.'/bergcold-admin.json', json_encode(['siteid' => $adminSite, 'formid' => $databaseFixture['browser_formid'], 'categoryid' => $adminCategory, 'publication_dir' => $path, 'catalog_dir' => $path, 'selection' => $databaseFixture]));
echo "PASS: RENOCOLD synthetic administration, category selection, generated catalog/manifest/form bindings, custom ranges, preview/rights, stale/visibility/site/tenant denial, top 3, revocation and immutable history\n";
