<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Run after the real editor regression: php tests/documents/editor-html.php /tmp/editor-report.json
$report = json_decode(file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
ob_start(); require dirname(__DIR__).'/security/editor-html.php'; ob_end_clean();
$start = $checks;
$root = dirname(__DIR__, 2);
require_once $root.'/library/DEEC/Pdf/Renderer.php';
class EditorHtmlPdf extends DEEC_Pdf_Renderer
{
    public int $imageCalls = 0;
}
$image = tempnam(sys_get_temp_dir(), 'dewawi-editor-image-');
try {
    foreach ($report['results'] as $row) {
        editorCheck(empty($row['errors']) && $row['version'] === '8.11.1', 'Editor report failed');
        $locale = str_replace('-', '_', $row['locale']);
        Zend_Registry::set('Zend_Locale', new Zend_Locale($locale));
        $form = new DEEC_Form();
        $form->addElement(['name' => 'body', 'type' => 'textarea', 'format' => $schema]);
        $db = new EditorSaveFixture(); $historical = $db->stored[43];
        $result = (new DEEC_Service_FormSaveService())->save($form, $db, 42, ['body' => $row['rich_html']], true);
        editorCheck($result['ok'] && $db->writes === 1, 'Real editor HTML did not persist');
        $stored = $db->stored[42]['body'];
        foreach (['Code ä 日本語', 'color: #123456', 'https://example.invalid/reference', 'Existing image', 'marker-icon.png'] as $token) editorCheck(str_contains(html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $token), 'Real editor content lost: '.$token);
        $translator = new DEEC_Translate($locale); $translator->loadModule('sales');
        $renderer = (new DEEC_Pdf())->setTranslator($translator);
        $pdf = new EditorHtmlPdf('Editor fixture',[$image],[$image]);
        // Map the known browser fixture URL to a local test image; stored HTML stays unchanged.
        copy($root.'/library/Leaflet/images/marker-icon.png', $image);
        $dom = new DOMDocument(); $dom->loadHTML('<?xml encoding="utf-8" ?>'.$stored);
        $sourceImage = $dom->getElementsByTagName('img')->item(0)->getAttribute('src');
        editorCheck(str_ends_with($sourceImage, '/library/Leaflet/images/marker-icon.png'), 'Unexpected fixture image URL');
        $html = str_replace($sourceImage, $image, $stored);
        $payload = ['meta'=>['module'=>'sales','controller'=>'invoice'],'document'=>['header'=>$html,'footer'=>$html],
            'template'=>[],'clientId'=>0,'positions'=>[],'positionSets'=>[],'options'=>[],'optionSets'=>[],'attributesByGroup'=>[],
            'settings'=>['showFooter'=>true,'showPrices'=>false],'extra'=>[]];
        (new ReflectionMethod(DEEC_Pdf::class, 'renderPayload'))->invoke($renderer,$pdf,$payload);
        $bytes = $pdf->bytes();
        $process = proc_open(['pdfimages','-list','-'],[['pipe','r'],['pipe','w'],['pipe','w']],$images);
        fwrite($images[0],$bytes); fclose($images[0]);
        $listing = stream_get_contents($images[1]); fclose($images[1]);
        $imageErrors = stream_get_contents($images[2]); fclose($images[2]);
        if (proc_close($process) !== 0) throw new RuntimeException('Cannot inspect rendered editor images: '.$imageErrors);
        $pdf->imageCalls = count(preg_grep('/^\s*\d+\s+\d+\s+image\b/',explode("\n",$listing)));
        editorCheck($pdf->imageCalls >= 2, 'Native PDF did not render both editor images');
        editorCheck(str_starts_with($bytes, '%PDF-'), 'Invalid editor PDF');
        $pipes = []; $process = proc_open(['pdftotext', '-', '-'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        fwrite($pipes[0], $bytes); fclose($pipes[0]);
        $text = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
        editorCheck(proc_close($process) === 0, 'PDF text extraction failed: '.$errors);
        editorCheck(substr_count($text, 'Code ä') === 2 && substr_count($text, 'Link') === 2, 'PDF header/footer lost real editor text');
        editorCheck($db->stored[42]['body'] === $stored && $db->stored[43] === $historical, 'PDF rendering changed current/historical stored HTML');
    }
} finally {
    if (is_file($image)) unlink($image);
}
echo 'PASS: '.($checks - $start)." real TinyMCE HTML → form/filter/persistence → DE/EN native PDF header/footer checks\n";
