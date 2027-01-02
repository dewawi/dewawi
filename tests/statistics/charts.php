<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('BASE_PATH', dirname(__DIR__, 2));
set_include_path(BASE_PATH.'/library'.PATH_SEPARATOR.get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance();
require BASE_PATH.'/application/modules/statistics/models/Abstract.php';
foreach (['Quote', 'Customer', 'Turnover'] as $model) require BASE_PATH.'/application/modules/statistics/models/'.$model.'.php';

error_reporting(E_ALL);
set_error_handler(static function ($severity, $message, $file, $line) {
	throw new ErrorException($message, 0, $severity, $file, $line);
});

// No application bootstrap, database connection or customer data is used.
class Sales_Model_DbTable_Quote {}
class Sales_Model_DbTable_Invoice {}
class Sales_Model_DbTable_Creditnote {}

trait ChartSyntheticData
{
	public array $documents = [];

	protected function fetchData($db, string $type, array $client, array $params, array $options, array $period): array
	{
		return $this->documents[$type] ?? [];
	}
}

class ChartQuoteFixture extends Statistics_Model_Quote { use ChartSyntheticData; }
class ChartCustomerFixture extends Statistics_Model_Customer { use ChartSyntheticData; }
class ChartTurnoverFixture extends Statistics_Model_Turnover { use ChartSyntheticData; }

$checks = 0;
$images = [];
$results = [];

function chartCheck(bool $condition, string $message): void
{
	global $checks;
	if (!$condition) throw new RuntimeException($message);
	$checks++;
}

function chartPng(string $name, string $encoded, int $width, int $height): void
{
	global $images;
	$png = base64_decode($encoded, true);
	chartCheck($png !== false && substr($png, 0, 8) === "\x89PNG\r\n\x1a\n", $name.': invalid PNG/base64');
	$offset = 8;
	$types = [];
	while ($offset < strlen($png)) {
		$length = unpack('N', substr($png, $offset, 4))[1];
		$type = substr($png, $offset + 4, 4);
		$data = substr($png, $offset + 4, $length + 4);
		chartCheck(hash('crc32b', $data, true) === substr($png, $offset + 8 + $length, 4), $name.': invalid chunk CRC');
		$types[] = $type;
		$offset += $length + 12;
	}
	chartCheck($offset === strlen($png) && $types[0] === 'IHDR' && end($types) === 'IEND' && in_array('IDAT', $types, true), $name.': incomplete PNG or trailing output');
	$image = imagecreatefromstring($png);
	chartCheck($image !== false && imagesx($image) === $width && imagesy($image) === $height, $name.': incorrect dimensions');
	$colors = [];
	for ($y = 0; $y < $height; $y += 3) for ($x = 0; $x < $width; $x += 3) $colors[imagecolorat($image, $x, $y)] = true;
	chartCheck(count($colors) > 1, $name.': blank image');
	imagedestroy($image);
	$images[$name] = hash('sha256', $png);
}

Zend_Registry::set('User', ['id' => 1]);
Zend_Registry::set('Client', ['id' => 1]);
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
Zend_Locale::disableCache(true);
Zend_Registry::set('Zend_Currency', new Zend_Currency('EUR', 'de_DE'));

$names = ['Müller & Söhne – €', 'Élodie Großhandel', 'Übergröße für Händler'];
$documents = [];
foreach (['quote', 'invoice', 'creditnote'] as $type) {
	foreach ([1 => 120.0, 2 => 240.0, 3 => 360.0] as $month => $amount) {
		$date = '2024-0'.$month.'-15';
		$documents[$type]['20240'.$month][] = (object)[
			'id' => $month, 'cid' => $month, 'contactid' => $month, 'catid' => $month === 3 ? 0 : $month,
			'name1' => $names[$month - 1], $type.'id' => 'TEST-'.$month, $type.'date' => $date,
			'subtotal' => $type === 'creditnote' ? 12.0 : $amount, 'total' => $amount * 1.19, 'prepayment' => 0,
		];
	}
}
$params = ['daterange' => 'custom', 'from' => '2024-01-01', 'to' => '2024-03-31'];
$options = ['categories' => [1 => ['title' => 'Büro & Geräte', 'parentid' => 0], 2 => ['title' => 'Küche – Zubehör', 'parentid' => 0]]];

ob_start();
foreach (['Quote', 'Customer', 'Turnover'] as $kind) {
	$class = 'Chart'.$kind.'Fixture';
	$height = $kind === 'Turnover' ? 400 : 600;
	foreach (['populated', 'empty', 'empty-all'] as $scenario) {
		$model = new $class();
		$model->documents = $scenario === 'populated' ? $documents : [];
		$rows = $model->createCharts(1000, $height, 'Nicht zugeordnet – übrige', 'Keine Daten verfügbar', $scenario === 'empty-all' ? [] : $params, $options);
		$results[$kind.'/'.$scenario] = $rows;
		if ($kind === 'Turnover') {
			chartCheck(count($rows) === 3, 'Turnover return contract changed');
			if ($scenario === 'populated') {
				chartCheck($rows[1]['invoicesTotal'] === 720.0 && $rows[1]['creditnotesTotal'] === 36.0, 'Turnover totals changed');
				$model->createYearlyChart([2023 => ['netTurnover' => -120], 2024 => ['netTurnover' => 684]], 1000, 400);
			} else {
				chartCheck($rows === [[], [], []], 'Empty turnover contract changed');
				$model->createYearlyChart([], 1000, 400);
			}
			$expected = $scenario === 'populated' ? ['turnover', 'turnover-category', 'turnover-yearly'] : ['turnover', 'turnover-category'];
		} else {
			chartCheck(count($rows) === ($scenario === 'populated' ? 3 : 0), $kind.': incorrect customer count');
			if ($rows) chartCheck($rows[0]['name1'] === $names[2] && mb_check_encoding($rows[0]['name1'], 'UTF-8'), $kind.': ranking or Unicode changed');
			$expected = $scenario === 'populated' ? [strtolower($kind)] : [];
		}
		chartCheck(array_keys($model->getChartImages()) === $expected, $kind.': image keys changed');
		foreach ($model->getChartImages() as $key => $encoded) chartPng($kind.'/'.$scenario.'/'.$key, $encoded, 1000, $height);
	}
}

// The dashboard uses a narrower turnover chart through the same public method.
$dashboard = new ChartTurnoverFixture();
$dashboard->documents = $documents;
$dashboard->createCharts(750, 400, 'Übrige', 'Keine Daten', $params, $options);
foreach ($dashboard->getChartImages() as $key => $encoded) chartPng('dashboard/'.$key, $encoded, 750, 400);

// Exercise all polygon fill sites, including recursive shadows and both arrowheads.
foreach ([false, true] as $shadow) {
	$draw = new pChart\pDraw(240, 120);
	$draw->setShadow($shadow, ['X' => 2, 'Y' => 2, 'Color' => new pChart\pColor(0, 0, 0, 20)]);
	$draw->drawPolygon([10, 10, 70, 10, 40, 60], ['Color' => new pChart\pColor(50, 100, 200)]);
	$draw->drawArrow(90, 30, 210, 90, ['TwoHeads' => true, 'FillColor' => new pChart\pColor(200, 50, 100)]);
	chartPng('primitives/shadow-'.(int)$shadow, $draw->toBase64(), 240, 120);
}

// Confirm Unicode text actually reaches GD and produces different glyph pixels.
foreach (['unicode' => 'Müller – Grüße €', 'ascii' => 'Muller - Grusse EUR'] as $label => $text) {
	$draw = new pChart\pDraw(300, 60);
	$draw->setFontProperties(['FontName' => BASE_PATH.'/library/pChart/fonts/Cairo-Regular.ttf', 'FontSize' => 15, 'Color' => new pChart\pColor(0)]);
	$draw->drawText(10, 35, $text);
	chartPng('text/'.$label, $draw->toBase64(), 300, 60);
}
chartCheck($images['text/unicode'] !== $images['text/ascii'], 'Unicode and ASCII renderings unexpectedly match');
chartCheck(ob_get_clean() === '', 'Rendering leaked output into the response');

// Every failed check has thrown before this point; the status closes the output in the runner's JSON format.
echo json_encode(['checks' => $checks, 'images' => $images, 'rows_sha256' => hash('sha256', serialize($results)), 'status' => 'passed'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
