<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Run with: php tests/items/publication.php (no database required).

$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});
require_once $root . '/application/modules/items/services/Publication.php';

$checks = 0;
function checkPublication(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if (!$condition) throw new RuntimeException($message);
}

$public = ['deleted' => 0, 'shopenabled' => 1, 'lifecycle' => 'active'];
checkPublication(Items_Service_Publication::isPublic($public), 'Enabled row is not public');
checkPublication(Items_Service_Publication::isPublic(['deleted' => '0', 'shopenabled' => '1', 'lifecycle' => 'active']), 'Database string values are not public');
checkPublication(Items_Service_Publication::isPublic(['lifecycle' => 'phasing_out'] + $public), 'Phasing out item left the current range');
foreach ([null, [], ['shopenabled' => 1], ['deleted' => 0], ['deleted' => 0, 'shopenabled' => null], ['deleted' => null, 'shopenabled' => 1],
	['deleted' => 1, 'shopenabled' => 1], ['deleted' => '1', 'shopenabled' => '1'], ['deleted' => 0, 'shopenabled' => 0], ['deleted' => 0, 'shopenabled' => '0'],
	['deleted' => 0, 'shopenabled' => true], ['deleted' => false, 'shopenabled' => 1], ['deleted' => 0, 'shopenabled' => 2], ['deleted' => '', 'shopenabled' => 1]] as $row) {
	if ($row !== null) $row += ['lifecycle' => 'active'];
	checkPublication(!Items_Service_Publication::isPublic($row), 'Row is public although a checked column is missing or not published: ' . json_encode($row));
}
// The product status only narrows the shop release: a row without it, with an unknown or a retired status is never public.
checkPublication(!Items_Service_Publication::isPublic(['deleted' => 0, 'shopenabled' => 1]), 'Row without product status is public');
foreach (['in_development', 'discontinued', 'archived', null, '', 'ACTIVE', ' active', 'unknown', 1, true] as $lifecycle) {
	checkPublication(!Items_Service_Publication::isPublic(['lifecycle' => $lifecycle] + $public), 'Product status is public: ' . json_encode($lifecycle));
}
checkPublication(!Items_Service_Publication::isPublic(['shopenabled' => 0, 'lifecycle' => 'active'] + $public), 'Product status replaced the shop release');
checkPublication(Items_Service_Publication::where() === ['deleted = 0', 'shopenabled = 1', "lifecycle IN ('active', 'phasing_out')"], 'Unaliased rule changed');
checkPublication(Items_Service_Publication::where('i') === ['i.deleted = 0', 'i.shopenabled = 1', "i.lifecycle IN ('active', 'phasing_out')"], 'Aliased rule changed');

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
$sql = Items_Service_Publication::apply($adapter->select()->from(['i' => 'item'], ['id'])->where('i.clientid = 7'), 'i')->assemble();
checkPublication(str_contains($sql, "(i.clientid = 7) AND (i.deleted = 0) AND (i.shopenabled = 1) AND (i.lifecycle IN ('active', 'phasing_out'))"), 'Rule is not added to the existing scope with AND: ' . $sql);

// The rule is the only public item check of these read paths; a local copy would drift from it.
foreach (['application/modules/shops/models/DbTable/Item.php', 'application/modules/shops/models/DbTable/Itemopt.php', 'application/modules/shops/models/Search.php',
	'application/modules/shops/services/ShippingCalculator.php', 'application/modules/shops/services/ShippingConfiguration.php', 'application/modules/shops/services/InquirySelection.php',
	'application/modules/items/services/SelectionCandidates.php', 'application/modules/items/services/SelectionStore.php', 'library/DEEC/Albis.php',
	'application/modules/admin/controllers/ShopController.php', 'application/modules/admin/services/ShopReadiness.php', 'application/modules/admin/views/helpers/SiteLinkTargets.php'] as $file) {
	$source = file_get_contents($root . '/' . $file);
	checkPublication(str_contains($source, 'Items_Service_Publication::'), 'Public read path does not use the shared rule: ' . $file);
	checkPublication(!preg_match('/shopenabled\'?\]?\s*(=|\?\?|\)|===)/', $source), 'Public read path keeps its own shopenabled check: ' . $file);
}

// The commercial product status never decides on technical data: compressor, curve and machine calculations keep their own release checks.
foreach (glob($root . '/application/modules/items/services/{Compressor,Danfoss,Technical,Thermal,Thermohydraulic,Machine,Fluid,Hydraulic,BergcoldSelection}*.php', GLOB_BRACE) as $file) {
	$source = file_get_contents($file);
	checkPublication(!str_contains($source, 'Items_Service_Publication') && !str_contains($source, 'lifecycle'), 'Technical calculation depends on the product status: ' . basename($file));
}

echo "PASS: {$checks} public item rule, missing columns, SQL scope and read path checks\n";
