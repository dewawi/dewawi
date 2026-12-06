<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Usage: php pdf-engine-probe.php legacy|facade|native ROOT_OR_VENDOR FONTS OUTPUT
error_reporting(E_ALL & ~E_DEPRECATED);
[$script, $mode, $root, $fonts, $output] = $argv;
if (!in_array($mode, ['legacy', 'facade', 'native'], true) || !preg_match('~^/tmp/dewawi-pdf-engine-probe-[a-zA-Z0-9_-]+$~D', $output) || file_exists($output)) throw new RuntimeException('Use a new isolated probe directory');
mkdir($output, 0700);
if ($mode === 'legacy') {
    require $root.'/library/Tcpdf/config/tcpdf_config.php';
    require $root.'/library/Tcpdf/tcpdf.php';
} else {
    define('K_PATH_FONTS', realpath($fonts).'/');
    define('K_TCPDF_EXTERNAL_CONFIG', true);
    require $root.'/autoload.php';
    if ($mode === 'facade') require $root.'/tecnickcom/tcpdf/tcpdf.php';
}
$report = ['mode' => $mode, 'php' => PHP_VERSION];
if ($mode === 'facade') {
    class PdfProbePolicy extends TCPDF { public function options(): array { return $this->fileOptions(); } }
    $report['default_file_policy'] = (new PdfProbePolicy())->options();
}
if ($mode === 'native') {
    $pdf = new Com\Tecnick\Pdf\Tcpdf();
    $pdf->addPage();
    $font = $pdf->font->insert($pdf->pon, 'freesans', '', 12);
    $pdf->page->addContent($font['out']);
    $pdf->page->addContent($pdf->getTextCell('Synthetic native PDF ä Ω €', -1, 15, 30, 170, 12));
    $bytes = $pdf->getOutPDFString();
    file_put_contents($output.'/native.pdf', $bytes);
    $used = ['AddPage', 'MultiCell', 'Cell', 'SetFont', 'GetY', 'SetY', 'SetMargins', 'SetAutoPageBreak', 'writeHTML', 'Image', 'Output'];
    $reflection = new ReflectionClass($pdf);
    $report['valid_pdf'] = str_starts_with($bytes, '%PDF-') && str_ends_with(rtrim($bytes), '%%EOF');
    $report['missing_legacy_methods'] = array_values(array_filter($used, static fn($name) => !$reflection->hasMethod($name)));
} else {
    $pdf = new TCPDF(); $pdf->setPrintHeader(false); $pdf->setPrintFooter(false); $pdf->AddPage();
    $pdf->SetFont('freesans', '', 9); $pdf->Write(5, 'Synthetic archive path fixture');
    $target = $output.'/.pdf-staging-123'; file_put_contents($target, '');
    $pdf->Output($target, 'F');
    $report['staging'] = ['requested_path' => $target, 'requested_bytes' => filesize($target), 'produced_files' => array_map('basename', glob($output.'/*'))];
    $report['staging']['preserved'] = filesize($target) > 12 && str_starts_with(file_get_contents($target), '%PDF-');
    $pdf = new TCPDF(); $pdf->setPrintHeader(false); $pdf->setPrintFooter(false);
    $pdf->SetMargins(15, 30, 15); $pdf->SetAutoPageBreak(true, 28); $pdf->AddPage();
    $pdf->SetFont('freesans', '', 9); $pdf->setCellPaddings(0, 2, 0, 0); $pdf->SetY(268);
    $report['columns'] = [];
    foreach ([[15, 'COLUMN ONE'], [60, 'COLUMN TWO'], [105, 'EUR 10.00']] as [$x, $text]) {
        $pdf->MultiCell(40, 0, $text, 0, 'L', false, 0, $x, 268);
        $report['columns'][] = ['page' => $pdf->getPage(), 'pages' => $pdf->getNumPages(), 'y' => $pdf->GetY()];
    }
    $report['column_pages'] = $pdf->getNumPages();
    file_put_contents($output.'/columns.pdf', $pdf->Output('', 'S'));
}
file_put_contents($output.'/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n";
