<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Synthetic native-renderer fixtures only; no database, customer data or archived PDFs.
// php tests/documents/pdf-pagination.php /tmp/dewawi-pdf-pagination-local
// python3 tests/documents/pdf-pagination.py /tmp/dewawi-pdf-pagination-local
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
$output = $argv[1] ?? '';
$measure = ($argv[2] ?? '') === '--measure';
if (!preg_match('~^/tmp/dewawi-pdf-pagination-[a-zA-Z0-9_/-]+$~D', $output) || str_contains($output, '..') || file_exists($output)) throw new InvalidArgumentException('Choose a new disposable pagination directory');
mkdir($output, 0700, true);
define('BASE_PATH', $output);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function(string $class): void {
    if ($path = stream_resolve_include_path(str_replace('_', '/', $class).'.php')) require_once $path;
});
require_once $root.'/library/DEEC/Pdf/Renderer.php';

class PaginationPdf extends DEEC_Pdf_Renderer
{
    public array $texts = [];
    public array $lines = [];
    public array $htmlBlocks = [];
    public ?int $termsPage = null;
    protected function recordText(string $text, float $x, float $y, float $width, float $height): void {
        $this->texts[] = compact('text', 'x', 'y', 'width', 'height') + ['page' => $this->page->getPageID()+1];
    }
    protected function line(float $x1, float $y1, float $x2, float $y2): void {
        $this->lines[] = compact('x1', 'y1', 'x2', 'y2') + ['page' => $this->page->getPageID()+1];
        parent::line($x1, $y1, $x2, $y2);
    }
    protected function html(?string $html, float $x = 15, float $width = 180, float $size = 9, string $style = ''): void {
        $start = ['page' => $this->page->getPageID()+1, 'y' => $this->y];
        parent::html($html, $x, $width, $size, $style);
        $this->htmlBlocks[] = ['start' => $start, 'end' => ['page' => $this->page->getPageID()+1, 'y' => $this->y]];
    }
    public function terms(array $payload, callable $translate, float $y): void {
        (new ReflectionProperty(DEEC_Pdf_Renderer::class, 'payload'))->setValue($this, $payload);
        $this->translate = $translate;
        $this->y = $y;
        $this->text('POSITIONS END', 15, $y-4, 100);
        $this->termsPage = (new ReflectionMethod(DEEC_Pdf_Renderer::class, 'totals'))->invoke($this);
        (new ReflectionMethod(DEEC_Pdf_Renderer::class, 'footers'))->invoke($this);
    }
}
function paginationFooter(int $lines): string {
    return '<p>'.implode('<br>', array_map(static fn($i) => sprintf('TERM%03d Synthetic payment and delivery conditions.', $i), range(1, $lines))).'</p>';
}
function paginationPayload(string $locale, string $type): array {
    return ['meta' => ['module' => in_array($type, ['purchaseorder', 'quoterequest']) ? 'purchases' : ($type === 'process' ? 'processes' : 'sales'), 'controller' => $type],
        'clientId' => 7, 'document' => [$type.'id' => 9001, $type.'date' => '2026-12-09', 'contactid' => 900001,
            'billingname1' => 'SYNTHETIC BUYER', 'billingstreet' => 'Example Street 1', 'billingcity' => 'Example City',
            'language' => $locale, 'subtotal' => '300,00 EUR', 'taxgroups' => [19 => '57,00 EUR'], 'total' => '357,00 EUR', 'footer' => paginationFooter(3)],
        'template' => ['company' => 'SYNTHETIC COMPANY'], 'positions' => [], 'positionSets' => [], 'options' => [], 'optionSets' => [], 'attributesByGroup' => [],
        'settings' => ['showPrices' => true, 'showTotals' => true, 'showFooter' => true, 'showHeader' => true],
        'extra' => ['footers' => [['column' => 1, 'width' => 180, 'text' => 'FIXED COMPANY FOOTER']]]];
}
$manifest = [];
foreach (['de_DE', 'en_US'] as $locale) {
    Zend_Registry::set('Zend_Locale', new Zend_Locale($locale));
    foreach (['short', 'example', 'partial', 'totals-next', 'long', 'empty', 'empty-markup', 'disabled', 'no-prices', 'no-totals', 'mixed-tax', 'leading-empty', 'styled-empty', 'formatting', 'short-paragraph', 'short-paragraph-fit', 'heading', 'boundary-fit', 'boundary-next', 'template-footer'] as $name) {
        $payload = paginationPayload($locale, 'salesorder');
        $y = 157.0;
        $footer = &$payload['document']['footer'];
        if ($name === 'example') $footer = paginationFooter(23);
        if ($name === 'partial') { $footer = paginationFooter(35); $y = 205; }
        if ($name === 'totals-next') $y = 250;
        if ($name === 'long') $footer = paginationFooter(180);
        if ($name === 'empty') $footer = '';
        if ($name === 'empty-markup') $footer = ' <p>&nbsp;</p><p><br></p>';
        if ($name === 'disabled') $payload['settings']['showFooter'] = false;
        if ($name === 'no-prices') $payload['settings']['showPrices'] = false;
        if ($name === 'no-totals') $payload['settings']['showTotals'] = false;
        if ($name === 'mixed-tax') $payload['document'] = array_replace($payload['document'], ['taxgroups' => [19 => '19,00 EUR', 7 => '7,00 EUR', '7.7' => '7,70 EUR'], 'prepayment_raw' => 100, 'prepayment' => '100,00 EUR', 'balance' => '233,70 EUR']);
        if ($name === 'leading-empty') $footer = str_repeat('<p>&nbsp;</p>', 4).'<p><br></p>'.paginationFooter(23);
        if ($name === 'styled-empty') $footer = '<p style="height:12mm">&nbsp;</p>'.paginationFooter(3);
        if ($name === 'formatting') $footer = '<p style="color:#123456;margin-bottom:10mm"><strong>TERM001</strong> <a href="https://example.invalid/terms">Reference</a></p><p>TERM002</p>';
        if ($name === 'short-paragraph') { $footer = paginationFooter(3); $y = 237; }
        if ($name === 'short-paragraph-fit') { $footer = paginationFooter(3); $y = 224; }
        if ($name === 'heading') { $footer = '<h3>HEADING</h3>'.paginationFooter(20); $y = 232; }
        if ($name === 'boundary-fit') { $y = 247; $footer = ''; }
        if ($name === 'boundary-next') { $y = 247.1; $footer = ''; }
        if ($name === 'template-footer') { unset($payload['document']['footer']); $payload['template']['footer'] = paginationFooter(3); }
        unset($footer);
        $translator = new DEEC_Translate($locale); $translator->loadModule($payload['meta']['module']);
        $pdf = new PaginationPdf();
        $pdf->terms($payload, fn($key) => $translator->t($key), $y);
        $key = $locale.'-'.$name;
        file_put_contents($output.'/'.$key.'.pdf', $pdf->bytes());
        $manifest[$key] = ['case' => $name, 'locale' => $locale, 'inputY' => $y, 'pages' => count($pdf->page->getPages()), 'texts' => $pdf->texts, 'lines' => $pdf->lines, 'html' => $pdf->htmlBlocks];
    }
    // Real render() path for all commercial types and the shared process renderer.
    foreach (['quote', 'salesorder', 'invoice', 'creditnote', 'deliveryorder', 'reminder', 'purchaseorder', 'quoterequest', 'process'] as $type) {
        $payload = paginationPayload($locale, $type);
        $payload['document']['footer'] = paginationFooter(23);
        foreach ([1, 2] as $id) $payload['positions'][] = (object)['id' => $id, 'masterid' => 0, 'possetid' => 0, 'itemid' => 0, 'sku' => 'SYN-'.$id,
            'title' => 'Synthetic product '.$id, 'description' => implode("\n", array_fill(0, 3, 'Synthetic technical description.')), 'quantity' => '1', 'uom' => 'pcs', 'price' => '150,00 EUR', 'total' => '150,00 EUR'];
        $translator = new DEEC_Translate($locale); $translator->loadModule($payload['meta']['module']);
        $pdf = new PaginationPdf(); $before = serialize($payload);
        $pdf->render($payload, fn($key) => $translator->t($key));
        if (serialize($payload) !== $before) throw new RuntimeException('Rendering mutated input');
        $key = $locale.'-'.$type;
        file_put_contents($output.'/'.$key.'.pdf', $pdf->bytes());
        $manifest[$key] = ['case' => 'document', 'locale' => $locale, 'pages' => count($pdf->page->getPages()), 'texts' => $pdf->texts, 'lines' => $pdf->lines, 'html' => $pdf->htmlBlocks];
    }
    foreach (['cover', 'cover-no-totals', 'cover-totals-next'] as $name) {
        $positions = $payload['positions'];
        $payload = paginationPayload($locale, 'quote');
        $payload['positions'] = $positions;
        $payload['positions'][0]->itemid = 42;
        $payload['positions'][0]->description = 'Synthetic product';
        $payload['document']['footer'] = paginationFooter(80);
        $payload['settings'] += ['showCover' => true, 'showOptions' => true, 'showIncludedOptions' => true, 'showImages' => true, 'showPositionImages' => true];
        if ($name === 'cover-no-totals') {
            $payload['settings']['showPrices'] = false;
            $payload['document']['header'] = str_repeat('Synthetic introductory line<br>', 48);
            $payload['document']['footer'] = '<h3>HEADING</h3>'.paginationFooter(80);
        }
        if ($name === 'cover-totals-next') $payload['document']['header'] = str_repeat('Synthetic introductory line<br>', 42);
        $payload['optionSets'] = [1 => [(object)['id' => 9, 'title' => 'OPTION SET']]];
        $payload['options'] = [1 => [9 => [(object)['sku' => 'OPT', 'title' => 'OPTIONAL EQUIPMENT', 'description' => 'Synthetic optional description', 'price' => '25,00 EUR']]]];
        $imageDir = $output.'/media/7/0/7/images';
        if (!is_dir($imageDir)) mkdir($imageDir, 0700, true);
        $image = imagecreatetruecolor(100, 50); imagefill($image, 0, 0, imagecolorallocate($image, 200, 220, 240));
        imagepng($image, $imageDir.'/synthetic.png'); imagedestroy($image);
        $payload['extra'] += ['items' => [42 => ['shopdescription' => '<p>PRODUCT DESCRIPTION</p>']], 'media' => [42 => [['url' => 'synthetic.png', 'title' => 'GALLERY IMAGE']]]];
        $translator = new DEEC_Translate($locale); $translator->loadModule('sales');
        $pdf = new PaginationPdf('Synthetic cover', [$imageDir], [$imageDir]);
        $pdf->render($payload, fn($key) => $translator->t($key));
        $key = $locale.'-'.$name;
        file_put_contents($output.'/'.$key.'.pdf', $pdf->bytes());
        $manifest[$key] = ['case' => $name, 'locale' => $locale, 'pages' => count($pdf->page->getPages()), 'texts' => $pdf->texts, 'lines' => $pdf->lines, 'html' => $pdf->htmlBlocks];
    }
}
file_put_contents($output.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
echo 'Generated '.count($manifest).' synthetic PDFs in '.$output."\n";
if (!$measure) {
    foreach ($manifest as $key => $row) {
        $box = array_values(array_filter($row['lines'], static fn($line) => $line['x1'] === 120.0 && $line['x2'] === 195.0));
        if (in_array($row['case'], ['no-prices', 'no-totals']) && $box) throw new RuntimeException('Hidden totals rendered: '.$key);
        if ($box && count(array_unique(array_column($box, 'page'))) !== 1) throw new RuntimeException('Totals split: '.$key);
        foreach ($box as $line) if ($line['y1'] > 269.001) throw new RuntimeException('Totals cross body boundary: '.$key);
    }
    // A group summary belongs to the terms range even if the total box moves on.
    $payload = paginationPayload('en_US', 'quote');
    $payload['positionSets'] = [1 => ['title' => 'First group', 'subtotal' => '100,00 EUR'], 2 => ['title' => 'Second group', 'subtotal' => '200,00 EUR']];
    $pdf = new PaginationPdf();
    $pdf->terms($payload, fn($key) => $translator->t($key), 235);
    $box = array_values(array_filter($pdf->lines, static fn($line) => $line['x1'] === 120.0 && $line['x2'] === 195.0));
    if ($pdf->termsPage !== 1 || $box[0]['page'] !== 2) throw new RuntimeException('TOC terms range omitted the group summary');
    echo "PASS: totals visibility, block integrity and lower page boundary\n";
}
