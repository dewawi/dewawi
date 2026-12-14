<?php

// Generates the Excel example template for option data and rules (docs/option-rules-template.xlsx): an importable
// "Optionen" sheet for several machines whose option data columns are formulas on one "Baureihenregeln" row per option
// code, so a rule is maintained once for a whole series. Article numbers are placeholders; no prices, titles or
// assignments beyond the prepared MAG package definition are invented. Development tool: php tools/option-rules-template.php [path]

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

if(PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
$path = $argv[1] ?? dirname(__DIR__).'/docs/option-rules-template.xlsx';

$machines = ['MUSTER-ANLAGE-1', 'MUSTER-ANLAGE-2', 'MUSTER-ANLAGE-3'];
// Series rules per option code: set (option group), title, delivery mode, alternatives group, recommended, technical
// reference, includes, excludes, requires. MAG is the standard complete package; its final contents and all prices are
// maintained later.
$rules = [
	'P2' => ['Hydraulik', 'P2', '', 'Pumpe', '', 'hydraulic_pump', '', '', ''],
	'P3' => ['Hydraulik', 'P3', '', 'Pumpe', '', 'hydraulic_pump', '', '', ''],
	'AF1P' => ['Ausstattung', 'AF1P', '', '', '', '', '', '', ''],
	'FRS' => ['Ausstattung', 'FRS', '', '', '', '', '', '', ''],
	'KFA' => ['Ausstattung', 'KFA', '', '', '', '', '', '', ''],
	'KCF' => ['Ausstattung', 'KCF', '', '', '', '', '', '', ''],
	'MAG' => ['Pakete', 'MAG Standard-Komplettpaket', '', '', '', '', 'P3; AF1P; FRS; KFA; KCF', '', ''],
];

$book = new Spreadsheet();
$book->getProperties()->setCreator('DEWAWI')->setTitle('Optionsdaten und Optionsregeln – Beispielvorlage');

$options = $book->getActiveSheet()->setTitle('Optionen');
$options->fromArray(['parentsku', 'set', 'sku', 'title', 'price', 'deliverymode', 'configgroup', 'recommended', 'technicalref', 'includes', 'excludes', 'requires'], null, 'A1');
$row = 2;
foreach($machines as $machine) {
	$line = 2;
	foreach($rules as $code => $rule) {
		// Group, title and option data follow the series rules; TRIM keeps empty rule cells empty instead of 0.
		$options->fromArray([$machine, '=TRIM(Baureihenregeln!B'.$line.')', $code, '=TRIM(Baureihenregeln!C'.$line.')', null], null, 'A'.$row);
		foreach(['F' => 'D', 'G' => 'E', 'H' => 'F', 'I' => 'G', 'J' => 'H', 'K' => 'I', 'L' => 'J'] as $column => $source) $options->setCellValue($column.$row, '=TRIM(Baureihenregeln!'.$source.$line.')');
		$row++; $line++;
	}
}
foreach(range('A', 'L') as $column) $options->getColumnDimension($column)->setWidth($column === 'J' ? 30 : 18);
$options->getStyle('A1:L1')->getFont()->setBold(true);
$options->freezePane('A2');

$series = $book->createSheet()->setTitle('Baureihenregeln');
$series->fromArray(['Code', 'Gruppe', 'Titel', 'Lieferart', 'Alternativgruppe', 'Empfohlen', 'Technische Referenz', 'Enthält', 'Nicht kombinierbar mit', 'Erfordert'], null, 'A1');
$line = 2;
foreach($rules as $code => $rule) $series->fromArray(array_merge([$code], $rule), '', 'A'.$line++, true);
foreach(range('A', 'J') as $column) $series->getColumnDimension($column)->setWidth($column === 'H' ? 30 : 18);
$series->getStyle('A1:J1')->getFont()->setBold(true);
$series->freezePane('A2');

$notes = $book->createSheet()->setTitle('Hinweise');
foreach([
	'Beispielvorlage für Optionsdaten und Optionsregeln (Import unter Artikel > Import, Bereich Optionen).',
	'Blatt „Optionen“ wird importiert: eine Zeile je Maschine (parentsku) und Option (sku). Die Artikelnummern MUSTER-ANLAGE-1 bis -3 sind Platzhalter für vorhandene Maschinen.',
	'Gruppe, Titel und Optionsdaten stehen je Code einmal im Blatt „Baureihenregeln“ und gelten über Formeln für alle Maschinen der Baureihe.',
	'Neue Maschine: Zeilenblock kopieren und parentsku ändern. Eine Regel ändern: nur die Zelle im Blatt „Baureihenregeln“ ändern.',
	'Spalte price bleibt leer, bis Preise gepflegt sind (Option „auf Anfrage“). 0 bedeutet Standardausstattung, -1 auf Anfrage, -2 nicht lieferbar.',
	'deliverymode: factory (werkseitig montiert), accessory (Zubehör, lose geliefert), service (Dienstleistung) oder leer.',
	'configgroup: technische Alternativgruppe; Optionen einer Gruppe schließen einander aus, eine Standardoption der Gruppe wird ersetzt.',
	'recommended: 1 für empfohlen, sonst leer. technicalref: registrierte technische Referenz, z. B. hydraulic_pump oder hydraulic_pump:P3.',
	'includes (Paketinhalt), excludes (nicht kombinierbar) und requires (Anforderung): Codes derselben Maschine, durch Semikolon getrennt; in requires Alternativen mit |, z. B. P2|P3.',
	'MAG ist als Standard-Komplettpaket vorbereitet (P3, AF1P, FRS, KFA, KCF). Endgültige Zusammensetzung, Titel und Preise werden später gepflegt.',
	'Fehlt eine Spalte der Optionsdaten im Import, bleiben die gespeicherten Werte erhalten; eine leere Zelle löscht den Wert bewusst.',
] as $index => $text) $notes->setCellValue('A'.($index + 1), $text);
$notes->getColumnDimension('A')->setWidth(140);

$book->setActiveSheetIndex(0);
(new Xlsx($book))->setPreCalculateFormulas(true)->save($path);
echo $path."\n";
