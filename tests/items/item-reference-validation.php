<?php

if(PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Run with: php tests/items/item-reference-validation.php (in-memory database).
error_reporting(E_ALL & ~E_DEPRECATED);
require_once dirname(__DIR__) . '/security/fixtures/tenant-access.php';
require_once $root . '/application/modules/items/controllers/ItemController.php';

$checks = 0;
function checkItemReference(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if(!$condition) throw new RuntimeException($message);
}

class ItemReferenceTestController extends Items_ItemController
{
	public function init() {}

	public function validateReferences(array $values, array $row): array
	{
		$this->validateReferenceValues($values, $row);
		return $values;
	}
}

$adapter = tenantAccessFixture();
Zend_Registry::set('Client', ['id' => 1, 'parentid' => 0]);
$adapter->rows += [
	'category' => [
		['id' => 10, 'type' => 'item', 'clientid' => 1, 'deleted' => 0],
		['id' => 11, 'type' => 'contact', 'clientid' => 1, 'deleted' => 0],
		['id' => 12, 'type' => 'item', 'clientid' => 9, 'deleted' => 0],
		['id' => 13, 'type' => 'series', 'clientid' => 1, 'deleted' => 0],
		['id' => 14, 'type' => 'series', 'clientid' => 9, 'deleted' => 0],
		['id' => 15, 'type' => 'series', 'clientid' => 1, 'deleted' => 1],
	],
	'brand' => [
		['id' => 80, 'clientid' => 1, 'deleted' => 0],
		['id' => 81, 'clientid' => 9, 'deleted' => 0],
		['id' => 82, 'clientid' => 1, 'deleted' => 1],
	],
	'taxrate' => [
		['id' => 20, 'clientid' => 1, 'deleted' => 0],
		['id' => 21, 'clientid' => 9, 'deleted' => 0],
	],
	'warehouse' => [
		['id' => 30, 'clientid' => 1, 'deleted' => 0, 'activated' => 1],
		['id' => 31, 'clientid' => 9, 'deleted' => 0, 'activated' => 1],
	],
	'uom' => [
		['id' => 40, 'clientid' => 1, 'deleted' => 0],
		['id' => 41, 'clientid' => 9, 'deleted' => 0],
	],
	'manufacturer' => [
		['id' => 50, 'clientid' => 1, 'deleted' => 0],
		['id' => 51, 'clientid' => 9, 'deleted' => 0],
	],
	'deliverytime' => [
		['id' => 60, 'clientid' => 1, 'deleted' => 0],
		['id' => 61, 'clientid' => 9, 'deleted' => 0],
	],
	'currency' => [
		['id' => 70, 'code' => 'EUR', 'symbol' => 'EUR', 'clientid' => 1, 'deleted' => 0],
		['id' => 71, 'code' => 'USD', 'symbol' => 'USD', 'clientid' => 9, 'deleted' => 0],
	],
];

$request = new Zend_Controller_Request_Http();
$request->setModuleName('items')->setControllerName('item')->setActionName('edit');
$controller = new ItemReferenceTestController($request, new Zend_Controller_Response_Http());
$row = [
	'catid' => 0,
	'taxid' => 0,
	'warehouseid' => 30,
	'uomid' => 0,
	'manufacturerid' => 0,
	'deliverytime' => 0,
	'deliverytimeoos' => 0,
	'currency' => 'EUR',
	'type' => 'stockItem',
	'brandid' => null,
	'seriesid' => null,
	'lifecycle' => 'active',
];
$valid = [
	'catid' => 10,
	'taxid' => 20,
	'warehouseid' => 30,
	'uomid' => 40,
	'manufacturerid' => 50,
	'deliverytime' => 60,
	'deliverytimeoos' => 60,
	'currency' => 'EUR',
	'type' => 'service',
	'brandid' => 80,
	'seriesid' => 13,
	'lifecycle' => 'phasing_out',
];
checkItemReference($controller->validateReferences($valid, $row) === $valid, 'Valid item references were rejected');

foreach([
	['catid' => 11],
	['catid' => 12],
	['taxid' => 21],
	['warehouseid' => 0],
	['warehouseid' => 31],
	['uomid' => 41],
	['manufacturerid' => 51],
	['deliverytime' => 61],
	['deliverytimeoos' => 61],
	['currency' => 'USD'],
	['type' => 'foreign'],
	['taxid' => null],
	['brandid' => 81],
	['brandid' => 82],
	['brandid' => '80'],
	['seriesid' => 10],
	['seriesid' => 14],
	['seriesid' => 15],
	['lifecycle' => 'foreign'],
	['lifecycle' => ''],
	['lifecycle' => 'ARCHIVED'],
] as $invalid) {
	try {
		$controller->validateReferences($invalid, $row);
		checkItemReference(false, 'Invalid or cross-tenant item reference was accepted');
	} catch(InvalidArgumentException $exception) {
		checkItemReference(true, '');
	}
}

checkItemReference($controller->validateReferences(['brandid' => 0, 'seriesid' => 0], $row) === ['brandid' => 0, 'seriesid' => 0], 'Removing brand or series was rejected');
foreach(Items_Model_DbTable_Item::LIFECYCLES as $lifecycle) checkItemReference($controller->validateReferences(['lifecycle' => $lifecycle], $row) === ['lifecycle' => $lifecycle], 'Product status was rejected: '.$lifecycle);

$legacy = array_replace($row, ['catid' => 999, 'currency' => 'LEGACY']);
checkItemReference($controller->validateReferences(['catid' => 999, 'currency' => 'LEGACY', 'title' => 'Saved'], $legacy)['title'] === 'Saved', 'Unchanged legacy references blocked an unrelated edit');

$form = new Items_Form_Item();
// A select posts its value as a string; only an int format casts it, so every reference the controller checks needs one (VM-170).
$schema = $form->getFormatSchema();
foreach(['catid', 'taxid', 'warehouseid', 'uomid', 'manufacturerid', 'brandid', 'seriesid', 'techgroupid', 'deliverytime', 'deliverytimeoos'] as $field) {
	checkItemReference(($schema[$field]['type'] ?? null) === 'int', "Item reference $field is not posted as an integer");
}
$posted = $form->getFilteredValuesPartial(['catid' => '10']);
checkItemReference($posted === ['catid' => 10] && $controller->validateReferences($posted, $row) === $posted, 'A posted item category was not accepted');
foreach([['catid' => '12'], ['catid' => '11'], ['catid' => '999']] as $invalid) {
	try {
		$controller->validateReferences($form->getFilteredValuesPartial($invalid), $row);
		checkItemReference(false, 'A posted foreign, non-item or missing category was accepted');
	} catch(InvalidArgumentException $exception) {
		checkItemReference(true, '');
	}
}
checkItemReference($form->getElement('warehouseid')['source'] === 'warehouse', 'Warehouse options are not loaded into the item form');
checkItemReference($form->getElement('brandid')['source'] === 'brand' && $form->getElement('seriesid')['source'] === 'category:series', 'Brand or series options are not loaded into the item form');
checkItemReference(array_keys($form->getElement('lifecycle')['options']) === Items_Model_DbTable_Item::LIFECYCLES && $form->getDefault('lifecycle') === 'active', 'Product status options or default changed');
// Brand and series follow the main item like the manufacturer; the product status is kept per variant.
checkItemReference(Items_Model_Entity_Item::isInheritedField('brandid') && Items_Model_Entity_Item::isInheritedField('seriesid') && !Items_Model_Entity_Item::isInheritedField('lifecycle') && !Items_Model_Entity_Item::isInheritedField('discontinuedate'), 'Brand, series or product status inheritance changed');

echo 'PASS: ' . $checks . " item reference, tenant and warehouse option cases\n";
