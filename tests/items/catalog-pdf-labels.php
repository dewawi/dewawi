<?php

// The column heads of the item list PDF (catalog) come from the document labels in the language of the user, without a
// database: German "Art.-Nr.", English "SKU", next to description and unit price (VM-05).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
define('BASE_PATH', sys_get_temp_dir() . '/dewawi-catalog-' . getmypid());
set_include_path($root . '/library' . PATH_SEPARATOR . $root . '/vendor/shardj/zf1-future/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class): void { if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path; });

final class CatalogFixtureView extends Zend_View
{
	public array $labels = [];
	public function translate($key) { return $this->labels[$key] ?? $key; }
	public function baseUrl($file = null) { return ''; }
}

$checks = 0;
$check = static function(bool $ok, string $message) use (&$checks): void { if (!$ok) throw new RuntimeException($message); $checks++; };
foreach (['de_DE' => ['Art.-Nr.', 'Artikelbezeichnung', 'Einzelpreis'], 'en_US' => ['SKU', null, null]] as $locale => $expected) {
	$labels = (static fn(string $file): array => include $file)($root . '/languages/' . $locale . '/default/document.php');
	$view = new CatalogFixtureView();
	$view->labels = $labels;
	$view->itemlist = ['title' => 'Synthetic list', 'subtitle' => ''];
	$view->client = ['id' => '100', 'company' => 'Synthetic GmbH', 'website' => 'example.invalid'];
	$view->template = [];
	$view->options = ['categories' => [7 => ['id' => 7, 'title' => 'Synthetic category', 'description' => '']]];
	$view->itemlists = [7 => [['id' => 1, 'catid' => 7, 'sku' => 'CAT-1', 'title' => 'Synthetic item', 'price' => '12.50']]];
	$view->params = [];
	$view->footers = [];
	$view->itemAttributes = [];
	$pdf = new DEEC_Pdf_ItemRenderer('Synthetic', [], []);
	$pdf->catalog($view);
	$path = tempnam(sys_get_temp_dir(), 'dewawi-catalog-');
	file_put_contents($path, $pdf->bytes());
	try {
		$process = proc_open(['pdftotext', '-layout', $path, '-'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$text = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
		$check(proc_close($process) === 0, $error);
	} finally { unlink($path); }
	$line = array_values(array_filter(explode("\n", $text), static fn(string $line): bool => str_contains($line, $labels['DOCUMENTS_DESCRIPTION'])))[0] ?? '';
	$head = preg_split('/\s{2,}/', trim($line));
	$check($head[0] === $expected[0], "$locale: the item number column is headed " . json_encode($head));
	$check($head[1] === $labels['DOCUMENTS_DESCRIPTION'] && end($head) === $labels['DOCUMENTS_PRICE_SINGLE'], "$locale: the column heads are " . json_encode($head));
	if ($expected[1] !== null) $check($head[1] === $expected[1] && end($head) === $expected[2], "$locale: German heads expected, got " . json_encode($head));
	$check(!preg_match('/\bDOCUMENTS_[A-Z_]+\b/', $text), "$locale: the PDF shows a raw label key");
	$check(str_contains($text, 'CAT-1') && str_contains($text, 'Synthetic item'), "$locale: the item row is missing");
}
echo 'PASS: ' . $checks . " item list PDF column head checks in de_DE and en_US\n";
