<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Actual shared renderer and TCPDF, synthetic documents; no application database or stored PDFs.
ob_start(); require __DIR__ . '/pdf.php'; ob_end_clean();
$start = $checks;
Zend_Registry::set('Zend_Locale', new Zend_Locale('en_US'));
class PositionSetPdf extends DEEC_Pdf_Renderer
{
    public array $texts = [];
    public int $imageCalls = 0;
    private bool $record = true;
    protected function image(string $path, float $x, float $y, float $width, float $height = 0, float $maxHeight = 0, string $link = ''): void { $this->imageCalls++; parent::image($path,$x,$y,$width,$height,$maxHeight,$link); }
    protected function recordText(string $text, float $x, float $y, float $width, float $height): void
    {
        if ($this->record) $this->texts[] = ['text'=>$text,'page'=>$this->page->getPageID()+1,'y'=>round($y,3)];
    }
    protected function tableHeader(): void { $this->record = false; parent::tableHeader(); $this->record = true; }
}

function groupPdfPosition(int $id, int $setId = 0, int $masterId = 0): object
{
	return (object)['id' => $id, 'masterid' => $masterId, 'possetid' => $setId, 'title' => 'Product ' . $id, 'sku' => 'SKU-' . $id, 'description' => 'Description ' . $id, 'quantity' => '2', 'uom' => 'pcs', 'price' => '50.00 EUR', 'total' => '100.00 EUR', 'itemid' => 0, 'image' => ''];
}
function renderGroupPositions(DEEC_Pdf $renderer, array $positions, array $sets, bool $prices = true, float $startY = 35): PositionSetPdf
{
    $pdf = new PositionSetPdf();
    foreach (['y'=>$startY,'table'=>true,'translate'=>fn($key)=>$renderer->translate($key),'payload'=>['positions'=>$positions,'positionSets'=>$sets,'options'=>[],'optionSets'=>[],
        'settings'=>['showPrices'=>$prices,'showAttributes'=>false,'showOptions'=>false,'showPositionImages'=>false]]] as $key=>$value) {
        (new ReflectionProperty(DEEC_Pdf_Renderer::class,$key))->setValue($pdf,$value);
    }
    (new ReflectionMethod(PositionSetPdf::class,'tableHeader'))->invoke($pdf);
    (new ReflectionMethod(DEEC_Pdf_Renderer::class,'positions'))->invoke($pdf);
    if ($prices) {
        // The summary precedes the total box; isolate it without adding financial totals to this fixture.
        $method = new ReflectionMethod(DEEC_Pdf_Renderer::class,'summary');
        $method->invoke($pdf,$sets);
    }
	return $pdf;
}
function pdfPlainText(PositionSetPdf $pdf): string
{
	$pipes = []; $process = proc_open(['pdftotext', '-', '-'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
	fwrite($pipes[0], $pdf->bytes()); fclose($pipes[0]);
	$text = stream_get_contents($pipes[1]); fclose($pipes[1]); $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
	check(proc_close($process) === 0, 'Cannot extract PDF text: ' . $errors);
	return $text;
}
$cases = ['A' => [groupPdfPosition(10), groupPdfPosition(11, 0, 10)],
	'B' => [groupPdfPosition(30, 3), groupPdfPosition(10, 1), groupPdfPosition(11, 1, 10), groupPdfPosition(20, 2)],
	'C' => [groupPdfPosition(30, 3), groupPdfPosition(10, 1), groupPdfPosition(11, 1, 10), groupPdfPosition(20, 0)]];
$sets = [1 => ['title' => 'First group', 'subtotal' => '200.00 EUR'], 2 => ['title' => 'Second group', 'subtotal' => '100.00 EUR'], 3 => ['title' => 'Third group', 'subtotal' => '100.00 EUR']];
foreach (['sales' => ['quote', 'salesorder', 'invoice', 'creditnote', 'deliveryorder', 'reminder'], 'purchases' => ['quoterequest', 'purchaseorder'], 'processes' => ['process']] as $module => $types) {
	foreach ($types as $type) foreach (['de_DE', 'en_US'] as $locale) {
		$translator = new DEEC_Translate($locale); $translator->loadModule($module);
		$renderer = (new DEEC_Pdf())->setTranslator($translator);
		$serviceClass = ucfirst($module) . '_Service_DocumentPayloadService';
		require_once $root . '/application/modules/' . $module . '/services/DocumentPayloadService.php';
		$defaults = (new ReflectionMethod($serviceClass, 'buildPdfSettings'))->invoke(new $serviceClass(), [], $type);
		foreach ($cases as $name => $positions) foreach (array_unique([(bool)$defaults['showPrices'], false, true]) as $prices) {
			$groups = $name === 'A' ? [] : $sets;
			if ($name === 'C') { $groups[2]['subtotal'] = '0.00 EUR'; $groups[0] = ['title' => '', 'subtotal' => '100.00 EUR']; }
			$pdf = renderGroupPositions($renderer, $positions, $groups, $prices);
			$texts = array_column($pdf->texts, 'text');
			foreach ($positions as $position) check(count(array_filter($texts, static fn($text) => $text === $position->title)) === 1, 'PDF omitted/duplicated product: ' . $type . '/' . $name);
			check(in_array('1.1', $texts, true), 'PDF lost child numbering');
			if ($groups) {
				foreach ($groups as $setId => $group) {
					$title = $setId ? $group['title'] : $translator->t('DOCUMENTS_UNGROUPED');
					check(count(array_filter($texts, static fn($text) => $text === $title)) === ($prices ? 2 : 1), 'PDF group heading/summary missing or duplicated');
				}
				check(array_search('Product 10', $texts, true) < array_search('Product 30', $texts, true), 'PDF ignored group order');
				check(count(array_filter($texts, static fn($text) => $text === $translator->t('DOCUMENTS_GROUP_SUBTOTAL'))) === ($prices ? count($groups) : 0), 'Wrong number of group subtotals');
			} else {
				check(!in_array($translator->t('DOCUMENTS_GROUP_SUBTOTAL'), $texts, true) && !in_array($translator->t('DOCUMENTS_GROUP_SUMMARY'), $texts, true), 'Ungrouped PDF gained grouping layout');
			}
			$plain = pdfPlainText($pdf);
			check(!preg_match('/\bDOCUMENTS_[A-Z_]+\b/', $plain), 'Untranslated PDF group labels');
			if (!$prices) check(!str_contains($plain, 'EUR') && !str_contains($plain, $translator->t('DOCUMENTS_GROUP_SUMMARY')), 'No-price PDF leaked amounts');
		}
	}
}
// A heading close to the page boundary must share a page with the beginning of the first master.
$translator = new DEEC_Translate('en_US'); $translator->loadModule('sales'); $renderer = (new DEEC_Pdf())->setTranslator($translator);
foreach ([250, 263] as $y) {
	$position = groupPdfPosition(10, 1); $position->description = str_repeat('Long multiline position description. ', 700);
	$pdf = renderGroupPositions($renderer, [$position, groupPdfPosition(11, 1, 10)], [1 => $sets[1]], true, $y);
	$title = array_values(array_filter($pdf->texts, static fn($row) => $row['text'] === 'First group'))[0];
	$product = array_values(array_filter($pdf->texts, static fn($row) => $row['text'] === 'Product 10'))[0];
	check($title['page'] === $product['page'], 'Group title was orphaned at a page boundary');
	check(count($pdf->page->getPages()) >= 3, 'Long group fixture did not cross multiple pages');
	$text = pdfPlainText($pdf);
	check(str_contains($text, 'Product 11') && str_contains($text, 'Subtotal (net)') && substr_count($text, '200.00 EUR') === 1, 'Multipage group lost child/subtotal');
}
// Keep the established DEEC cover, machine content, options, images and terms around grouped rows.
$imageDirectory = BASE_PATH . '/media/7/0/7/images'; mkdir($imageDirectory, 0775, true);
$master = groupPdfPosition(10, 1); $master->itemid = 42;
$included = (object)['sku' => 'INC', 'title' => 'Included fixture', 'description' => 'Included description', 'price' => 0];
$optional = (object)['sku' => 'OPT', 'title' => 'Optional fixture', 'description' => 'Optional description', 'price' => '25.00 EUR'];
foreach (['de_DE', 'en_US'] as $locale) {
	$translator = new DEEC_Translate($locale); $translator->loadModule('sales'); $renderer = (new DEEC_Pdf())->setTranslator($translator);
	$pdf = new PositionSetPdf('',[$imageDirectory],[$imageDirectory]);
	// Reuse a local synthetic image without accessing application media.
	check(copy($root . '/library/Leaflet/images/marker-icon.png', $imageDirectory . '/fixture.png'), 'Cannot copy synthetic PDF image');
	$payload = ['meta' => ['module' => 'sales', 'controller' => 'quote'], 'clientId' => 7,
		'document' => ['title' => 'Machine fixture', 'quoteid' => 123, 'quotedate' => '2026-11-23', 'deliverydate' => null, 'contactid' => 12, 'billingname1' => 'Synthetic buyer', 'subtotal' => '300.00 EUR', 'taxes' => '57.00 EUR', 'taxrate' => 19, 'total' => '357.00 EUR', 'footer' => '<p>Fixture sales conditions</p>'],
		'template' => [], 'contact' => [], 'positions' => [$master, groupPdfPosition(11, 1, 10), groupPdfPosition(20, 2)],
		'positionSets' => [1 => $sets[1], 2 => $sets[2]], 'options' => [10 => [9 => [$included, $optional]]], 'optionSets' => [10 => [(object)['id' => 9, 'title' => 'Machine options']]],
		'attributesByGroup' => [10 => [['title' => 'Machine attributes', 'attributes' => [['title' => 'Power', 'description' => '10 kW']]]]],
		'settings' => ['showCover' => 1, 'showPrices' => 1, 'showTotals' => 1, 'showFooter' => 1, 'showHeader' => 0, 'showIncludedOptions' => 1, 'showOptions' => 1, 'showAttributes' => 1, 'showImages' => 1, 'showPositionImages' => 1],
		'extra' => ['items' => [42 => ['shopdescription' => '<p>Machine product description</p>']], 'media' => [42 => [['url' => 'fixture.png', 'title' => 'Fixture product image']]]]];
	(new ReflectionMethod(DEEC_Pdf::class, 'renderPayload'))->invoke($renderer, $pdf, $payload);
	$imageCalls = $pdf->imageCalls; $pages = count($pdf->page->getPages());
	$text = preg_replace('/\s+/u', ' ', pdfPlainText($pdf));
	foreach (['Machine product description', 'Included fixture', 'Optional fixture', 'Machine attributes', '10 kW', 'Fixture sales conditions', 'Fixture product image', '357.00 EUR'] as $expected) check(str_contains($text, $expected), 'Grouped DEEC PDF lost existing content: ' . $expected);
	check($imageCalls >= 3 && $pages >= 5, 'Grouped DEEC PDF lost cover/position/gallery images or sections');
	check(strpos($text, $translator->t('DOCUMENTS_GROUP_SUMMARY')) < strpos($text, '357.00 EUR'), 'Group summary follows the existing total box');
}
// Empty groups remain visible without inventing accounting positions.
$pdf = renderGroupPositions($renderer, [], [1 => ['title' => 'Empty fixture', 'subtotal' => '0.00 EUR']]);
check(in_array('Empty fixture', array_column($pdf->texts, 'text'), true), 'Empty group heading disappeared');
// Match the locale used when recording the pre-change layout fixture.
$translator = new DEEC_Translate('en_US'); $translator->loadModule('sales'); $renderer = (new DEEC_Pdf())->setTranslator($translator);
// Capture the baseline text coordinates once from the pre-change renderer, then compare future runs.
$baselineFile = __DIR__ . '/fixtures/position-sets-ungrouped.json';
$actual = [];
foreach ([true, false] as $prices) {
	$pdf = renderGroupPositions($renderer, $cases['A'], [], $prices);
	$actual[$prices ? 'prices' : 'no_prices'] = $pdf->texts;
}
check($actual === json_decode(file_get_contents($baselineFile), true, 512, JSON_THROW_ON_ERROR), 'Ungrouped PDF text/layout differs from the pre-change baseline');
echo 'PASS: ' . ($checks - $start) . " native PDF position set checks; nine document defaults, DE/EN, A/B/C, price suppression, page breaks and ungrouped layout baseline\n";
