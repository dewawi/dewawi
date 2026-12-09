<?php

// Synthetic itematr contract; no real machine equipment or source CSV is asserted.
function bergcoldAttributeCsv(array $machines): string
{
	$stream = fopen('php://temp', 'w+'); fputcsv($stream, ['sku', 'title', 'description', 'set'], ';');
	foreach($machines as $sku => [$compressor, $count, $circuits, $refrigerant]) {
		fputcsv($stream, [$sku, 'Auslegungsverfahren', 'bergcold', 'Maschinenaufbau'], ';');
		foreach(['Verdichtermodell' => $compressor, 'Verdichteranzahl' => $count, 'Kältekreisläufe' => $circuits, 'Kältemittel' => $refrigerant, 'Aufstellung' => 'synthetic indoor'] as $title => $value) fputcsv($stream, [$sku, $title, $value, 'Technische Daten'], ';');
	}
	rewind($stream); $csv = stream_get_contents($stream); fclose($stream); return $csv;
}

function bergcoldImportAttributes(array $machines): void
{
	$stream = fopen('php://temp', 'w+'); fwrite($stream, bergcoldAttributeCsv($machines)); rewind($stream);
	try { (new Items_Model_DbTable_Itematr())->importCsv($stream, ';'); } finally { fclose($stream); }
}

function bergcoldAttributeArchive(int $itemId, stdClass $record): array
{
	$dir = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl($itemId, (new Items_Service_TechnicalDataset())->ownerForRead());
	if(!is_dir($dir)) mkdir($dir, 0775, true);
	$record->data->condition_set = 'Ausgewählte Bedingungen';
	file_put_contents($dir.'/attributes.json', Items_Service_TechnicalJson::encode((object)['format' => 'dewawi-technical-import', 'format_version' => 1, 'datasets' => [$record]]));
	$files = new Items_Service_TechnicalFiles(); $preview = $files->preview($itemId, 'attributes.json');
	$ref = $files->create($itemId, 'attributes.json', 'compressor_polynomial', hash('sha256', Items_Service_TechnicalJson::encode($preview)));
	$files->activate($ref);
	return ['reference' => $ref, 'record' => $files->read($ref)->datasets[0]];
}
