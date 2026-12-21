<?php

if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/inquiry-dynamic-form.php';
$service = new Shops_Service_InquirySelection();
$config = [1 => [['name' => 'load', 'type' => 'number', 'calculate' => ['target' => 'supply / ambient']]], 2 => [
	['name' => 'medium', 'type' => 'select', 'options' => ['Wasser', 'Wasser/Glykol']],
	['name' => 'pumpe', 'type' => 'select', 'options' => ['Ja', 'Nein', 'Extern vorgesehen']],
	['name' => 'geraeuschreduktion', 'type' => 'select', 'options' => ['Nein', 'Leise']],
	['name' => 'notes', 'type' => 'textarea'],
]];
$settings = ['selection' => ['method' => 'form_calc', 'automatic_quote' => true, 'accepted_values' => ['medium' => ['0'], 'pumpe' => ['1'], 'geraeuschreduktion' => ['0']]], 'quote' => ['tax_country' => 'DE']];
$values = ['load' => '9.8', 'supply' => 20, 'ambient' => 30, 'sku' => 'DEVICE', 'country' => 'DE', 'medium' => '0', 'pumpe' => '1', 'geraeuschreduktion' => '0'];
$suggestions = [['description' => 'DEVICE', 'value' => 9.87, 'capacity_raw' => 9.87]];
checkDynamic($service->evaluate($config, $settings, $values, $suggestions)['eligible'], 'Complete reviewed selection was blocked');
checkDynamic(!$service->evaluate($config, [], $values, $suggestions)['eligible'], 'Legacy form auto-approved without opt-in');
foreach([
	array_replace_recursive($settings, ['selection' => ['method' => 'manual']]),
	array_replace_recursive($settings, ['selection' => ['method' => 'unknown']]),
	array_replace_recursive($settings, ['selection' => ['automatic_quote' => 'true']]),
] as $invalid) checkDynamic(!$service->evaluate($config, $invalid, $values, $suggestions)['eligible'], 'Unsupported selection approved');
foreach([
	['quantity' => -1], ['load' => 10], ['load' => 'invalid'], ['sku' => 'OTHER'], ['country' => 'FR'], ['country' => ''],
	['medium' => '1'], ['glykol_anteil' => 30], ['pumpe' => '0'], ['geraeuschreduktion' => '1'], ['notes' => 'Please include a pump'], ['unknown_requirement' => 'yes'],
] as $change) checkDynamic(!$service->evaluate($config, $settings, array_replace($values, $change), $suggestions)['eligible'], 'Unverified request approved: '.json_encode($change));
checkDynamic(!$service->evaluate($config, $settings, $values, [['description' => 'DEVICE', 'value' => 9.8, 'capacity_raw' => 9.799]])['eligible'], 'Rounding approved an undersized device');
$unverifiedInput = $config;
$unverifiedInput[1][0]['calculate']['target'] .= ' / pumpe';
checkDynamic(!$service->evaluate($unverifiedInput, $settings, array_replace($values, ['pumpe' => '0']), $suggestions)['eligible'], 'Calculation input bypassed option approval');
$mapped = $settings;
$mapped['selection']['option_fields'] = ['pumpe' => ['0' => ['itemoptid' => 123, 'selection_verified' => true]]];
$result = $service->evaluate($config, $mapped, array_replace($values, ['pumpe' => '0']), $suggestions);
checkDynamic($result['eligible'] && $result['options'] === [123], 'Explicit reviewed option mapping was lost');
$mapped['selection']['option_fields']['pumpe']['0']['itemoptid'] = '123invalid';
checkDynamic(!$service->evaluate($config, $mapped, array_replace($values, ['pumpe' => '0']), $suggestions)['eligible'], 'Invalid option ID was coerced into an existing ID');
$mapped['selection']['option_fields']['pumpe']['0']['itemoptid'] = 123;
$mapped['selection']['option_fields']['pumpe']['0']['selection_verified'] = false;
checkDynamic(!$service->evaluate($config, $mapped, array_replace($values, ['pumpe' => '0']), $suggestions)['eligible'], 'Price mapping without selection approval accepted');
if(is_file('/tmp/dewawi-inquiry-referenzen/form-865.fields.json')) {
	$reference = Shops_Model_FormConfig::normalize(Shops_Model_FormConfig::decode(file_get_contents('/tmp/dewawi-inquiry-referenzen/form-865.fields.json')));
	checkDynamic(!$service->evaluate($reference, [], ['sku' => 'DEVICE', 'kuehlleistung' => 20, 'medium' => '1', 'glykol_anteil' => 30, 'pumpe' => '0'], [])['eligible'], 'Real reference was automatically approved without technical data');
}
// Cooling sizing: only water is calculated; other, unknown or unspecified media and glycol details stop the comparison
// before any published calculation is reached (no database is available here, so a reached comparison would fail).
$fluidFields = ['medium' => ['options' => ['' => 'Bitte wählen', '0' => 'Wasser', '1' => 'Wasser/Glykol', '2' => 'Water']]];
foreach([[[], false], [['medium' => '0'], false], [['medium' => '2'], false], [['medium' => '1'], true], [['medium' => ''], true], [['medium' => 'Sole'], true], [['medium' => 'water'], false],
	[['glykol_typ' => '0'], true], [['medium' => ['0']], true], [['glykol_anteil' => '0'], true], [['medium' => '0', 'glykol_anteil' => ''], false]] as [$fluidValues, $expected]) {
	checkDynamic(Shops_Service_InquirySelection::fluidReview($fluidFields, $fluidValues) === $expected, 'Fluid review: '.json_encode($fluidValues));
}
$cooling = ['requirements' => [
	['name' => 'medium', 'type' => 'select', 'required' => true, 'options' => ['' => 'Bitte wählen', '0' => 'Wasser', '1' => 'Wasser/Glykol'], 'depends' => ['1' => [['name' => 'glykol_anteil', 'type' => 'number']]]],
	['name' => 'water', 'type' => 'number', 'label' => 'Wasseraustritt', 'required' => true, 'unit' => '°C'],
	['name' => 'ambient', 'type' => 'number', 'label' => 'Umgebung', 'required' => true, 'unit' => '°C'],
	['name' => 'load', 'type' => 'number', 'label' => 'Kältebedarf', 'required' => true, 'unit' => 'kW'],
], 'contact' => [['name' => 'choice', 'type' => 'hidden'], ['name' => 'email', 'type' => 'email', 'required' => true]]];
$coolingSettings = ['selection' => ['method' => Items_Service_SelectionMethods::COOLING, 'automatic_quote' => false, 'step' => 'requirements', 'item_field' => 'choice', 'water_field' => 'water', 'ambient_field' => 'ambient', 'capacity_field' => 'load', 'catalog_key' => 'fixture:fluid', 'catalog_revision' => 1, 'catalog_sha256' => str_repeat('a', 64), 'publication_key' => 'fixture:fluid']];
$coolingValues = ['water' => '10', 'ambient' => '35', 'load' => '20'];
foreach([['medium' => '1', 'glykol_anteil' => '30'], ['medium' => '1'], ['medium' => '0', 'glykol_anteil' => '30'], ['medium' => '']] as $change) {
	$fluidResult = $service->evaluate($cooling, $coolingSettings, $coolingValues + $change, []);
	checkDynamic(in_array('fluid_not_verified', $fluidResult['reasons'], true) && !in_array('preliminary_compressor_estimate', $fluidResult['reasons'], true) && $fluidResult['candidates'] === [] && !$fluidResult['eligible'] && !$fluidResult['invalid'], 'Cooling comparison used water values for '.json_encode($change));
	checkDynamic($service->evaluate($cooling, $coolingSettings, $coolingValues + $change + ['choice' => str_repeat('a', 64)], [])['invalid'], 'Model choice accepted for unverified fluid');
}
$fluidView = new Zend_View();
$fluidView->addScriptPath($root.'/application/modules/shops/views/scripts');
$fluidView->addHelperPath($root.'/application/views/helpers', 'Zend_View_Helper');
$fluidHtml = $fluidView->partial('inquiry/bergcold.phtml', ['selection' => $fluidResult]);
$waterHtml = $fluidView->partial('inquiry/bergcold.phtml', ['selection' => ['reasons' => []] + $fluidResult]);
checkDynamic(str_contains($fluidHtml, 'SHOPS_BERGCOLD_FLUID_REVIEW') && !str_contains($fluidHtml, 'SHOPS_BERGCOLD_UNAVAILABLE') && str_contains($waterHtml, 'SHOPS_BERGCOLD_UNAVAILABLE'), 'Public fluid review message missing');
// An empty result names one customer-relevant cause: frost and medium limits first, then operating limits, then capacity.
$glycolReasons = ['reasons' => ['preliminary_fluid_correction']];
foreach([[['reasons' => [], 'limits' => ['water_freezing']], 'WATER_FREEZING'], [['reasons' => [], 'limits' => ['operating_limits']], 'OPERATING_LIMITS'], [['reasons' => [], 'limits' => ['capacity']], 'CAPACITY'],
	[['reasons' => [], 'limits' => ['unknown']], 'UNAVAILABLE'], [$glycolReasons + ['limits' => ['capacity']], 'CAPACITY'], [$glycolReasons + ['limits' => ['capacity', 'fluid_concentration']], 'FLUID_CONCENTRATION'],
	[$glycolReasons + ['limits' => ['fluid_freezing']], 'FLUID_FREEZING'], [$glycolReasons, 'FLUID_UNAVAILABLE'], [['limits' => ['capacity']] + $fluidResult, 'FLUID_REVIEW']] as [$change, $key]) {
	preg_match('/<p role="status">([^<]*)<\/p>/', $fluidView->partial('inquiry/bergcold.phtml', ['selection' => $change + $fluidResult]), $empty);
	checkDynamic(($empty[1] ?? null) === 'SHOPS_BERGCOLD_'.$key, 'Empty result text for '.json_encode($change).': '.($empty[1] ?? 'none'));
}
$unpublished = $coolingSettings; unset($unpublished['selection']['publication_key']);
$waterResult = $service->evaluate($cooling, $unpublished, $coolingValues + ['medium' => '0'], []);
checkDynamic(!in_array('fluid_not_verified', $waterResult['reasons'], true), 'Water inquiry marked for fluid review');
echo "PASS: $checks cumulative inquiry form and selection approval checks\n";
