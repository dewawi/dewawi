<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/inventory.php');
exec($command, $lines, $status);
if ($status !== 0) throw new RuntimeException('Inventory failed');
$current = json_decode(implode("\n", $lines), true, 512, JSON_THROW_ON_ERROR);
$baseline = json_decode(file_get_contents(__DIR__ . '/baseline.json'), true, 512, JSON_THROW_ON_ERROR);
if (array_column($current['routes'], 'route') !== array_column($baseline['routes'], 'route')) throw new RuntimeException('Deletion routes changed without an explicit inventory classification');
$targets = DEEC_Controller_Action::getDeleteTargets();
$documented = file_get_contents(__DIR__ . '/status.md');
$families = [];
foreach ($current['routes'] as &$route) {
	[$module, $controller] = explode('/', $route['route']);
	require_once $root . '/' . $route['file'];
	$method = new ReflectionMethod($route['class'], 'deleteAction');
	if ($method->getDeclaringClass()->getName() !== $route['implementation']) throw new RuntimeException('Static/runtime inheritance mismatch: ' . $route['route']);
	if (in_array($controller, $targets[$module] ?? [], true)) {
		if ($route['implementation'] !== DEEC_Controller_Action::class) throw new RuntimeException('Registered target bypasses shared deletion: ' . $route['route']);
		$family = 'pipeline';
	} elseif ($route['implementation'] === DEEC_Controller_Action::class) {
		$family = 'unregistered';
	} elseif ($controller === 'position') {
		$family = 'position';
	} elseif ($controller === 'positionset') {
		$family = 'group';
	} elseif ($controller === 'pricerulepos') {
		$family = 'price';
	} elseif (in_array($module, ['items', 'ebay', 'shops'], true) || ($module === 'admin' && $controller === 'export')) {
		$source = implode('', array_slice(file($root . '/' . $route['file']), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
		if (!str_contains($source, 'setHttpResponseCode(403)') || preg_match('/->(?:delete\w*|update|insert)\s*\(/', $source)) throw new RuntimeException('Unverified legacy deletion became mutable: ' . $route['route']);
		$family = 'blocked';
	} else {
		$family = 'special';
	}
	if (!str_contains($documented, '| `' . $route['route'] . '` |')) throw new RuntimeException('Undocumented deletion route: ' . $route['route']);
	$route['family'] = $family;
	$families[$family] = ($families[$family] ?? 0) + 1;
}
unset($route);
ksort($families);
$trash = file_get_contents($root . '/application/controllers/TrashController.php');
if (preg_match('/_Model_|beginTransaction|deleteBy|canDelete|afterDelete/', $trash)) throw new RuntimeException('Compatibility endpoint regained its own model/business deletion logic');
$report = ['counts' => $current['counts'], 'families' => $families, 'routes' => $current['routes']];
if (($argv[1] ?? '') === '--write') file_put_contents(__DIR__ . '/current-routes.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
elseif (json_decode(file_get_contents(__DIR__ . '/current-routes.json'), true, 512, JSON_THROW_ON_ERROR) !== $report) throw new RuntimeException('Current inventory snapshot is stale; run coverage.php --write after reviewing the changes');
echo 'PASS: ' . count($current['routes']) . ' classified routes, ' . array_sum(array_map('count', $targets)) . ' canonical targets and model-free compatibility; ' . json_encode($families) . "\n";
