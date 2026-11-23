<?php

// Generated test values only; no manufacturer coefficients are repository fixtures.
function writeSyntheticDanfoss(string $path, string $model = 'TEST-COMPRESSOR', string $refrigerant = 'R454B', float $offset = 0): void
{
	$book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
	foreach(['Standardbedingungen', 'Ausgewählte Bedingungen'] as $index => $title) {
		$sheet = $index === 0 ? $book->getActiveSheet() : $book->createSheet();
		$sheet->setTitle($title);
		foreach(['A3' => 'Coolselector®2', 'B3' => 'synthetic test', 'A9' => 'Te [°C]', 'A10' => 'Tc [°C]', 'A13' => 'Y = C0 + C1*Te + C2*Tc + C3*Te^2 + C4*Te*Tc + C5*Tc^2 + C6*Te^3 + C7*Tc*Te^2 + C8*Te*Tc^2 + C9*Tc^3'] as $cell => $value) $sheet->setCellValue($cell, $value);
		$sheet->fromArray(['Compressor', 'Refrigerant', 'Speed [rpm]', 'Frequency [Hz]', 'Superheat [K]', 'RGT [°C]', 'Subcooling [K]', 'Poly. version'], null, 'A16');
		$sheet->fromArray([$model, $refrigerant, 2900, 50, 10, null, 0, 'synthetic-v1'], null, 'A17', true);
		$labels = $index === 0 ? ['Q [W]', 'P [W]', 'I [A]', 'T_disc [°C]'] : ['Q [kW]', 'P [kW]', 'I [A]', 'M [kg/h]', 'T_disc [°C]'];
		foreach($labels as $q => $label) {
			$start = 9 + $q * 10;
			$sheet->setCellValue([$start, 15], $label);
			for($i = 0; $i < 10; $i++) {
				$sheet->setCellValue([$start + $i, 16], 'C'.$i);
				$sheet->setCellValue([$start + $i, 17], $i === 0 ? 100 + $q + $offset : ($i + $q + 1) / 10000000);
			}
		}
	}
	try { (new PhpOffice\PhpSpreadsheet\Writer\Xls($book))->save($path); }
	finally { $book->disconnectWorksheets(); }
}
