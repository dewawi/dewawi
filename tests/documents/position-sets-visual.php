<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Synthetic project payloads only: actual Calculate, price rules and DEEC/native PDF rendering, no database.
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
$output = rtrim($argv[1] ?? '', '/');
if (!preg_match('~^/tmp/dewawi-positionset-review-[a-zA-Z0-9_-]+(?:/(?:before|after|baseline))?$~D', $output) || file_exists($output)) throw new RuntimeException('Use a new disposable review directory');
mkdir($output, 0700, true);
if (realpath($output) !== $output) throw new RuntimeException('Review directory must be canonical');
define('BASE_PATH', $output); mkdir($output . '/tcpdf-cache', 0700); define('K_PATH_CACHE', $output . '/tcpdf-cache/');
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	$parts = explode('_', $class); if (count($parts) < 3) return;
	$module = array_shift($parts); $base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
	$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php'; if (is_file($path)) require_once $path;
});
foreach (['Calculate', 'Currency', 'PriceRule'] as $name) require_once $root . '/application/controllers/helpers/' . $name . '.php';
$baseline = ($argv[2] ?? '') === 'baseline';
if ($baseline) require __DIR__.'/fixtures/pdf-engine-legacy.php';
else require_once $root . '/library/DEEC/Pdf/Renderer.php';
$engineReview = ($argv[2] ?? '') === 'engine-review';
if ($baseline) {
	$process = proc_open(['git', '-C', $root, 'show', 'f8ab912a:library/DEEC/Pdf.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$source = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
	if (proc_close($process) !== 0) throw new RuntimeException('Pre-grouping PDF baseline is unavailable: ' . $error);
	file_put_contents($output . '/PdfBaseline.php', $source); require $output . '/PdfBaseline.php';
}
class VisualProjectPriceRule extends Application_Controller_Action_Helper_PriceRule
{
	public function getName() { return 'PriceRule'; }
	public function getPriceRulePositions($module, $parent, $parentid, ?int $clientId = null) {
		return $parentid === 10 ? [['amount' => 8.5, 'action' => 'bypercent']] : ($parentid === 30 ? [['amount' => 250, 'action' => 'byfixed']] : []);
	}
}
Zend_Controller_Action_HelperBroker::addHelper(new Application_Controller_Action_Helper_Currency());
Zend_Controller_Action_HelperBroker::addHelper(new VisualProjectPriceRule());
$calculate = new Application_Controller_Action_Helper_Calculate();
class VisualProjectPdf extends DEEC_Pdf
{
	public function render(array $payload): string {
		$this->useDocumentLanguage($payload['document'], $payload['meta']['module']);
		$pdf = (new ReflectionMethod(DEEC_Pdf::class, 'initPdf'))->invoke($this, 'Synthetic project', $payload['document'], $payload['template']);
		$this->renderPayload($pdf, $payload);
		if (!empty($payload['reviewMark'])) $this->markCopy($pdf, $payload['reviewMark']);
		return !empty($GLOBALS['baseline']) ? $pdf->Output('', 'S') : $pdf->bytes();
	}
}
function projectPositions(string $locale, bool $grouped): array
{
	$de = $locale === 'de_DE';
	$technical = $de
		? 'Ausführung in Edelstahl 1.4404, geschweißte Rohrverbindungen und lösbare Flanschanschlüsse. Dämmung mit geschlossenzelligem Material, Mindeststärke 32 mm. Druckprüfung mit 1,5-fachem Betriebsdruck und dokumentierter Dichtheitskontrolle. Abgleich der Volumenströme, Kennzeichnung aller Medienleitungen und Übergabe der Messprotokolle.'
		: 'Stainless steel 1.4404 construction with welded joints and removable flange connections. Closed-cell insulation with a minimum thickness of 32 mm. Pressure test at 1.5 times operating pressure with documented leak checks. Balance all flow rates, label each circuit and hand over the measurement records.';
	$lines = [
		[10, 101, null, 'K-450', $de ? 'Luftgekühlter Kaltwassersatz, 450 kW' : 'Air-cooled chiller, 450 kW', 62000, 2, 19, $technical . "\n\n" . $technical],
		[11, 101, 10, 'K-HYD', $de ? 'Integriertes Hydraulikmodul mit Doppelpumpe' : 'Integrated hydraulic module with twin pump', 2400, 2, 19, $technical],
		[12, 101, 10, 'K-SOUND', $de ? 'Schalldämmhaube für Nachtbetrieb' : 'Acoustic enclosure for night operation', 1400, 2, 19, $de ? 'Absenkung des Schallleistungspegels um 6 dB(A), einschließlich Revisionsöffnungen.' : 'Sound power reduction of 6 dB(A), including service access panels.'],
		[20, 101, null, 'K-600', $de ? 'Rückkühler, 600 kW' : 'Dry cooler, 600 kW', 36000, 1, 19, $technical],
		[30, 102, null, 'H-DN150', $de ? 'Hydraulischer Verteiler DN 150' : 'Hydraulic distribution manifold DN 150', 14000, 1, 19, $technical],
		[31, 102, 30, 'H-PUMP', $de ? 'Drehzahlgeregelte Umwälzpumpe' : 'Variable-speed circulation pump', 600, 2, 19, $technical],
		[40, 102, null, 'H-PIPE', $de ? 'Edelstahlrohrleitungen und Wärmeisolierung' : 'Stainless steel pipework and thermal insulation', 49.7531, 75.3456, 19, implode("\n\n", array_fill(0, 17, $technical))],
		[50, 103, null, 'M-INSTALL', $de ? 'Montage und Baustellenkoordination' : 'Installation and site coordination', 12900, 1, 19, $technical . "\n\n" . $technical],
		[51, 103, 50, 'M-CRANE', $de ? 'Kraneinsatz zur Einbringung' : 'Crane operation for positioning', 1600, 1, 19, $technical],
		[60, 103, null, 'M-START', $de ? 'Inbetriebnahme und Einweisung' : 'Commissioning and operator training', 950, 3, 19, $technical],
		[70, 0, null, 'DOC', $de ? 'Digitale Projektdokumentation' : 'Digital project documentation', 350, 1, 7, $de ? 'Schaltpläne, Prüfprotokolle und Betriebsanleitung in digitaler Form.' : 'Electrical drawings, test records and operating instructions in digital form.'],
		[80, 0, null, 'FREIGHT', $de ? 'Transport an die Baustelle' : 'Transport to site', 1850, 1, 19, $de ? 'Transport einschließlich Transportversicherung; Entladung bauseits.' : 'Transport including insurance; unloading by customer.'],
	];
	$result = [];
	foreach ($lines as [$id, $set, $master, $sku, $title, $price, $quantity, $tax, $description]) $result[] = ['id' => $id, 'possetid' => $grouped ? $set : 0, 'masterid' => $master, 'sku' => $sku, 'title' => $title, 'description' => $description, 'price' => $price, 'quantity' => $quantity, 'taxrate' => $tax, 'currency' => 'EUR', 'uom' => $id === 40 ? 'm' : ($id === 60 ? ($de ? 'Tage' : 'days') : ($de ? 'Stk.' : 'pcs')), 'total' => 0, 'pricerulemaster' => $id === 10 ? 1 : 0, 'itemid' => $id === 10 ? 42 : 0, 'image' => ''];
	return $result;
}
// A simple synthetic plant illustration exercises cover, position and gallery images.
$imageDir = $output . '/media/7/0/7/images'; mkdir($imageDir, 0700, true);
$image = imagecreatetruecolor(900, 440); $white = imagecolorallocate($image, 255, 255, 255); $blue = imagecolorallocate($image, 27, 87, 124); $gray = imagecolorallocate($image, 225, 232, 237);
imagefill($image, 0, 0, $white); imagefilledrectangle($image, 80, 110, 805, 350, $gray); imagerectangle($image, 80, 110, 805, 350, $blue);
foreach ([220, 445, 670] as $x) { imageellipse($image, $x, 200, 120, 120, $blue); imageline($image, $x - 45, 160, $x + 45, 240, $blue); imageline($image, $x - 45, 240, $x + 45, 160, $blue); }
imagestring($image, 5, 260, 35, 'SYNTHETIC 450 kW CHILLER', $blue); imagestring($image, 4, 270, 380, 'Illustration for regression testing', $blue); imagepng($image, $imageDir . '/plant.png'); imagedestroy($image);
$manifest = ['checks' => 0, 'variants' => []];
$variants = [['sales', 'quote', true, true], ['sales', 'quote', false, true], ['sales', 'salesorder', true, true], ['sales', 'invoice', true, true], ['sales', 'deliveryorder', true, false], ['purchases', 'purchaseorder', true, true], ['processes', 'process', true, true]];
if ($engineReview) $variants = array_merge($variants, [
	['sales', 'creditnote', true, true], ['sales', 'reminder', true, true], ['purchases', 'quoterequest', true, false],
	['sales', 'invoice', true, true, 'USD', 8], ['sales', 'quote', true, true, 'CHF', 8],
	['sales', 'invoice', false, true, 'EUR', 8, true],
	['sales', 'quote', false, true, 'EUR', 7, false, 'DOCUMENTS_RECONSTRUCTED_MARK'],
	['sales', 'invoice', false, true, 'EUR', 8, true, 'DOCUMENTS_DRAFT_MARK'],
]);
foreach (['de_DE', 'en_US'] as $locale) foreach ($variants as $variant) {
	[$module, $type, $grouped, $prices] = $variant;
	$currencyCode = $variant[4] ?? 'EUR'; $clientId = $variant[5] ?? 7; $compact = $variant[6] ?? false; $mark = $variant[7] ?? '';
	if ($baseline && ($type !== 'quote' || $grouped)) continue;
	Zend_Registry::set('Zend_Locale', new Zend_Locale($locale)); Zend_Registry::set('Zend_Currency', new Zend_Currency($currencyCode, $locale));
	$de = $locale === 'de_DE'; $raw = projectPositions($locale, $grouped);
	if ($compact) $raw = array_slice($raw, 0, 1);
	foreach ($raw as &$position) $position['currency'] = $currencyCode;
	unset($position);
	$rows = new Zend_Db_Table_Rowset(['data' => $raw]);
	$document = [
		'id' => 9001,
		'clientid' => $clientId,
		'contactid' => 900001,
		$type . 'id' => 9001,
		$type . 'date' => '2026-11-23',
		'deliverydate' => '2027-02-15',
		'title' => 'Project FROST 450',
		'subject' => $de ? 'Kälteversorgung für eine synthetische Produktionshalle' : 'Cooling plant for a synthetic production facility',
		'reference' => 'SYN-PROJECT-2026-01',
		'language' => $locale,
		'currency' => $currencyCode,
		'taxfree' => 0,
		'responsible' => 'Synthetic project team',
		'billingname1' => 'SYNTHETIC PROJECT CUSTOMER',
		'billingstreet' => 'Example Avenue 12',
		'billingpostcode' => '12345',
		'billingcity' => 'Example City',
		'billingcountry' => 'DE',
		'header' => $de ? 'Projektangebot zur technischen Prüfung. Sämtliche Daten sind synthetisch.' : 'Project proposal for technical review. All data are synthetic.',
		'footer' => $de ? '<b>Verkaufsbedingungen</b><br>Zahlung: 30 % nach Beauftragung, 60 % vor Lieferung, 10 % nach Inbetriebnahme.<br>Lieferzeit: 12 Wochen nach technischer Freigabe. Gewährleistung: 24 Monate.' : '<b>Terms of sale</b><br>Payment: 30% on order, 60% before delivery, 10% after commissioning.<br>Delivery: 12 weeks after technical approval. Warranty: 24 months.'
	];
	$calculation = $calculate->calculate($document, $rows, $module, $type, $clientId, $locale); $currency = Zend_Controller_Action_HelperBroker::getStaticHelper('Currency')->getCurrency($currencyCode, 'USE_SYMBOL', $locale);
	foreach (['subtotal', 'total'] as $key) $document[$key] = $calculation['locale'][$key]; $document['taxes'] = $calculation['locale']['taxes']['total']; $document['taxgroups'] = array_diff_key($calculation['locale']['taxes'], ['total' => true]);
	foreach ($rows as $position) { $id = $position->id; $position->price = $calculation['locale'][$id]['price']; $position->total = $calculation['locale'][$id]['total']; $position->quantity = Zend_Locale_Format::toNumber($position->quantity, ['locale' => $locale, 'precision' => $id === 40 ? 4 : 0]); }
	$titles = $de ? ['Ohne Gruppe', 'Titel 01 – Kälteanlagen', 'Titel 02 – Hydraulische Installation', 'Titel 03 – Montage und Inbetriebnahme'] : ['Ungrouped', 'Title 01 – Refrigeration plant', 'Title 02 – Hydraulic installation', 'Title 03 – Installation and commissioning'];
	$sets = [];
	if ($grouped) foreach ([0, 101, 102, 103] as $index => $setId) $sets[$setId] = ['title' => $titles[$index], 'subtotal' => $calculation['sets']['locale'][$setId]];
	if (abs(array_sum($calculation['sets']['row']) - $calculation['row']['subtotal']) > .000001) throw new RuntimeException('Group totals do not reconcile');
	$manifest['checks']++;
	$cover = $type === 'quote';
	$payload = [
		'meta' => ['module' => $module, 'controller' => $type],
		'clientId' => $clientId,
		'document' => $document,
		'contact' => ['id' => 1],
		'template' => ['company' => 'SYNTHETIC ENGINEERING GmbH · Example Street 1 · Berlin', 'intro' => $de ? 'Vielen Dank für Ihre Anfrage. Wir bieten die nachstehenden Anlagen und Leistungen an.' : 'Thank you for your enquiry. We offer the following plant and services.'],
		'positions' => $rows,
		'positionSets' => $sets,
		'attributesByGroup' => [10 => [['title' => $de ? 'Technische Daten' : 'Technical data', 'attributes' => [['title' => 'Cooling capacity', 'description' => '450 kW at 7/12 °C'], ['title' => 'Electrical supply', 'description' => '400 V / 50 Hz / 3 ph'], ['title' => 'Refrigerant', 'description' => 'Synthetic specification for testing']]]]],
		'options' => $prices && $cover ? [10 => [9 => [(object)['sku' => 'STD-CONTROL', 'title' => $de ? 'Standardregelung' : 'Standard controls', 'description' => 'Included controller and local display', 'price' => 0], (object)['sku' => 'OPT-BMS', 'title' => $de ? 'Gebäudeleittechnik-Schnittstelle' : 'Building management interface', 'description' => 'BACnet/IP interface', 'price' => $currency->toCurrency(1200)]]]] : [],
		'optionSets' => $prices && $cover ? [10 => [(object)['id' => 9, 'title' => $de ? 'Maschinenausstattung' : 'Machine equipment']]] : [],
		'settings' => ['showCover' => $cover, 'showPrices' => $prices, 'showTotals' => $prices, 'showFooter' => true, 'showHeader' => true, 'showIncludedOptions' => $cover, 'showOptions' => $prices && $cover, 'showAttributes' => $cover, 'showImages' => $cover, 'showPositionImages' => $cover],
		'extra' => ['items' => [42 => ['shopdescription' => $de ? '<h2>Kälteversorgung Projekt FROST 450</h2><p>Modulare, luftgekühlte Anlage mit zwei unabhängigen Kältekreisen, drehzahlgeregelten Ventilatoren und integrierter Regelung. Die hydraulische Einbindung erfolgt über einen gemeinsamen Verteiler.</p>' : '<h2>Project FROST 450 cooling plant</h2><p>Modular air-cooled system with two independent circuits, variable-speed fans and integrated controls. Hydraulic integration uses a shared distribution manifold.</p>']], 'media' => [42 => [['url' => 'plant.png', 'title' => $de ? 'Synthetische Anlagenillustration' : 'Synthetic plant illustration']]], 'footers' => [['column' => 1, 'width' => 95, 'text' => 'SYNTHETIC ENGINEERING · Project FROST 450'], ['column' => 2, 'width' => 95, 'text' => 'Synthetic test data · No commercial document']]]
	];
	$name = $locale . '-' . $type . '-' . ($grouped ? 'grouped' : 'ungrouped') . ($prices ? '' : '-no-prices');
	if ($engineReview) {
		$name .= '-'.$currencyCode.'-tenant'.$clientId.($compact ? '-compact' : '').($mark ? '-'.$mark : '');
		$tenantImageDir = $output.'/media/'.($clientId === 7 ? '7/0/7' : '8/0/8').'/images';
		if (!is_dir($tenantImageDir)) mkdir($tenantImageDir, 0700, true);
		if ($clientId !== 7) copy($imageDir.'/plant.png', $tenantImageDir.'/plant.png');
		$logoDir = $output.'/files/images'; if (!is_dir($logoDir)) mkdir($logoDir, 0700, true);
		copy($imageDir.'/plant.png', $logoDir.'/review-logo-'.$clientId.'.png');
		$payload['template']['logo'] = 'review-logo-'.$clientId.'.png';
		$payload['template']['company'] = 'SYNTHETIC TENANT '.$clientId.' · Example Street 1 · Berlin';
		$payload['reviewMark'] = $mark;
		$payload['document']['header'] = '<h2 style="color: #123456">Synthetic HTML ä Ω – €</h2><p><strong>Bold</strong> <em>Italic</em> <a href="https://example.invalid/">Reference</a></p>';
		if ($compact) $payload['settings']['showAttributes'] = $payload['settings']['showImages'] = false;
	}
	file_put_contents($output . '/' . $name . '.pdf', (new VisualProjectPdf())->render($payload));
	$manifest['variants'][] = ['name' => $name, 'locale' => $locale, 'type' => $type, 'prices' => $prices, 'grouped' => $grouped, 'currency' => $currencyCode, 'clientid' => $clientId, 'mark' => $mark, 'compact' => $compact, 'groups' => $sets, 'document_totals' => array_intersect_key($document, array_flip(['subtotal', 'taxes', 'total'])), 'calculation' => $calculation['row'], 'positions' => $raw];
}
file_put_contents($output . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n");
echo 'PASS: ' . $manifest['checks'] . ' Calculate reconciliations; ' . count($manifest['variants']) . " synthetic project PDFs written to $output\n";
