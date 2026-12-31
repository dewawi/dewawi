<?php

// The texts of the item list PDF (catalog) come from the labels in the language of the user, without a database: the column
// heads (German "Art.-Nr.", English "SKU", VM-05), the notes on the cover and a price on request (VM-217).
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
	$labels = (static fn(string $file): array => include $file)($root . '/languages/' . $locale . '/default/document.php')
		+ (static fn(string $file): array => include $file)($root . '/languages/' . $locale . '/items/item.php');
	$view = new CatalogFixtureView();
	$view->labels = $labels;
	$view->itemlist = ['title' => 'Synthetic list', 'subtitle' => ''];
	$view->client = ['id' => '100', 'company' => 'Synthetic GmbH', 'website' => 'example.invalid'];
	$view->template = [];
	$view->options = ['categories' => [7 => ['id' => 7, 'title' => 'Synthetic category', 'description' => '']]];
	$view->itemlists = [7 => [['id' => 1, 'catid' => 7, 'sku' => 'CAT-1', 'title' => 'Synthetic item', 'price' => '12.50'],
		['id' => 2, 'catid' => 7, 'sku' => 'CAT-2', 'title' => 'Priced on request', 'price' => '0.0000']]];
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
	$cover = explode("\f", $text)[0];
	$flat = preg_replace('/\s+/u', ' ', $cover);
	$check(str_contains($flat, sprintf($labels['ITEMS_CATALOG_DISCLAIMER'], 'Synthetic GmbH')) && str_contains($flat, sprintf($labels['ITEMS_CATALOG_TERMS'], 'example.invalid')), "$locale: the notes of the cover are " . json_encode(trim($flat), JSON_UNESCAPED_UNICODE));
	$request = array_values(preg_grep('/CAT-2/', explode("\n", $text)))[0] ?? '';
	$check(str_contains($request, $labels['ITEMS_CATALOG_ON_REQUEST']), "$locale: the price on request reads " . json_encode($request, JSON_UNESCAPED_UNICODE));
	if ($locale === 'en_US') $check(!preg_match('/Angaben|Gewähr|AGB|Anfrage/u', $text), "en_US: German text in the PDF");
}
echo 'PASS: ' . $checks . " item list PDF label checks (column heads, cover notes, price on request) in de_DE and en_US\n";
