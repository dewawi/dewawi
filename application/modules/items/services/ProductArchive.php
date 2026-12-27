<?php

// Reads a product data CSV-ZIP (Items_Service_ProductWorkbook, format csv) as a workbook of the import. The archive holds
// only its manifest and the CSV files of the fixed sheets; each entry is checked from the central directory before it is
// read into memory, and nothing is extracted. Any deviation refuses the whole archive. The manifest only describes the
// files: it grants nothing, and the import choices stay those of the preview.
class Items_Service_ProductArchive
{
	const MANIFEST = 'manifest.json';
	const MANIFEST_BYTES = 65536;
	// Uncompressed bytes per compressed byte; export files compress about 20:1.
	const RATIO = 200;
	// The CSV dialect the export writes (DEEC_List::writeCsvRows with reversible formula protection).
	const CSV = ['separator' => ';', 'enclosure' => '"', 'bom' => true, 'apostrophe' => 'reversible'];
	// CSV file per sheet key and the import area it holds.
	const SHEETS = ['items' => 'item', 'attributes' => 'attribute', 'options' => 'option', 'relations' => 'relation', 'documents' => 'document', 'suppliers' => 'supplier', 'terms' => 'term'];
	// Read-only CSV files of the export by key and sheet title: accepted, never imported and listed under "readonly" in the manifest.
	const READ_ONLY = ['templates' => 'Merkmalsvorlagen', 'gaps' => 'Lücken', 'hints' => 'Hinweise'];

	public function read(string $path, callable $known): array
	{
		$zip = new ZipArchive();
		if(!is_file($path) || filesize($path) > Items_Service_ExcelImport::MAX_BYTES || $zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) self::refuse('file');
		try { $files = $this->entries($zip); }
		finally { $zip->close(); }
		$manifest = $this->manifest($files);
		$sheets = $warnings = [];
		$selected = array_fill_keys(array_keys(Items_Service_ExcelImport::REQUIRED), Items_Service_ExcelImport::NONE);
		foreach(self::SHEETS as $key => $area) {
			if(!isset($files[$key.'.csv'])) continue;
			$bytes = $files[$key.'.csv'];
			// The header is the manifest's column list, literally and after the byte order mark the export writes; a sheet
			// the export wrote without records holds nothing else and is not imported.
			$stream = fopen('php://temp', 'w+');
			fwrite($stream, $bytes);
			rewind($stream);
			try {
				$header = str_starts_with($bytes, "\xEF\xBB\xBF") ? Items_Service_CsvImport::record($stream, ';', '"', 1) : false;
				$rest = stream_get_contents($stream);
			} catch(InvalidArgumentException $e) { $header = false; }
			finally { fclose($stream); }
			if($header !== $manifest['sheets'][$key]['columns']) self::refuse('columns', $key.'.csv');
			if($manifest['rows'][$key] === 0) {
				if(trim($rest) !== '') self::refuse('rows', $key.'.csv');
				continue;
			}
			$name = Items_Service_ProductWorkbook::TITLES[$key];
			[$sheets[$name], $found] = Items_Service_CsvImport::sheet($bytes, $name, ';', '"', $area, $known, true);
			// The manifest counts the records the export wrote: a shortened or extended file is refused.
			if($sheets[$name]['total'] !== $manifest['rows'][$key]) self::refuse('rows', $key.'.csv');
			$warnings = array_merge($warnings, $found);
			$selected[$area] = $name;
		}
		foreach(self::READ_ONLY as $key => $title) if(isset($files[$key.'.csv'])) Items_Service_ExcelImport::readOnly($warnings, $title);
		$workbook = ['sheets' => $sheets, 'warnings' => array_values($warnings), 'sha256' => hash_file('sha256', $path), 'export' => true, 'profile' => Items_Service_ExcelImport::profile($manifest)];
		$workbook['areas'] = (new Items_Service_ExcelImport())->areas($workbook, $selected);
		return $workbook;
	}

	// The bytes of every entry by name, read only after its central directory record passed all checks.
	private function entries(ZipArchive $zip): array
	{
		$allowed = array_merge([self::MANIFEST], array_map(static fn($key) => $key.'.csv', array_keys(self::SHEETS + self::READ_ONLY)));
		// An archiver's additions (such as __MACOSX/) are named before their count; only a bounded number of names is read.
		for($index = 0; $index < min($zip->numFiles, count($allowed) + 1); $index++) {
			$name = $zip->getNameIndex($index, ZipArchive::FL_UNCHANGED);
			if($name === false) self::refuse('file');
			if(!in_array($name, $allowed, true)) self::refuse('entry', $name);
		}
		if($zip->numFiles < 2 || $zip->numFiles > count($allowed)) self::refuse('count');
		$files = [];
		$total = 0;
		for($index = 0; $index < $zip->numFiles; $index++) {
			$entry = $zip->statIndex($index, ZipArchive::FL_UNCHANGED);
			if($entry === false || !$zip->getExternalAttributesIndex($index, $system, $attributes, ZipArchive::FL_UNCHANGED)) self::refuse('file');
			$name = $entry['name'];
			$size = $entry['size'];
			$total += $size;
			if(!in_array($name, $allowed, true) || isset($files[$name])) self::refuse('entry', $name);
			if($entry['encryption_method'] !== ZipArchive::EM_NONE) self::refuse('encrypted', $name);
			if(!in_array($entry['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)) self::refuse('compression', $name);
			// No symbolic link or other special file of a Unix archive.
			if($system === ZipArchive::OPSYS_UNIX && !in_array(($attributes >> 16) & 0170000, [0, 0100000], true)) self::refuse('link', $name);
			if(($entry['comp_method'] === ZipArchive::CM_STORE && $entry['comp_size'] !== $size) || $size > ($name === self::MANIFEST ? self::MANIFEST_BYTES : Items_Service_CsvImport::MAX_BYTES)
				|| $total > 3 * Items_Service_CsvImport::MAX_BYTES || $size > max(1, $entry['comp_size']) * self::RATIO) self::refuse('size', $name);
			// One byte more than recorded shows an entry that is longer than its central directory says.
			$bytes = $zip->getFromIndex($index, $size + 1);
			if(!is_string($bytes) || strlen($bytes) !== $size) self::refuse('size', $name);
			$files[$name] = $bytes;
		}
		if(!isset($files[self::MANIFEST])) self::refuse('manifest');
		return $files;
	}

	// The manifest with the sheets of the archive: the format and dialect of the export, the columns and record counts.
	private function manifest(array $files): array
	{
		try { $manifest = json_decode($files[self::MANIFEST], true, 8, JSON_THROW_ON_ERROR); }
		catch(JsonException $e) { self::refuse('manifest'); }
		$keys = array_values(array_filter(array_keys(self::SHEETS), static fn($key) => isset($files[$key.'.csv'])));
		$valid = is_array($manifest) && ($manifest['format'] ?? null) === Items_Service_ProductWorkbook::PROPERTY && ($manifest['version'] ?? null) === 1
			&& ($manifest['csv'] ?? null) === self::CSV && is_array($manifest['sheets'] ?? null) && is_array($manifest['rows'] ?? null)
			&& $keys && array_keys($manifest['sheets']) === $keys
			&& ($manifest['readonly'] ?? []) === array_values(array_filter(array_keys(self::READ_ONLY), static fn($key) => isset($files[$key.'.csv'])));
		if($valid) foreach($keys as $key) {
			$columns = $manifest['sheets'][$key]['columns'] ?? null;
			if(!is_array($columns) || !$columns || !array_is_list($columns) || array_filter($columns, static fn($column) => !is_string($column)) || !is_int($manifest['rows'][$key] ?? null)) $valid = false;
		}
		if(!$valid) self::refuse('manifest');
		return $manifest;
	}

	// The refusal names its reason and the entry concerned; an entry name of the archive is shortened text, escaped on output.
	private static function refuse(string $reason, string $entry = ''): never
	{
		$entry = mb_substr(preg_replace('/[\x00-\x1f\x7f]/', '', mb_check_encoding($entry, 'UTF-8') ? $entry : mb_convert_encoding($entry, 'UTF-8', 'ISO-8859-1')), 0, 80);
		throw new InvalidArgumentException('ITEMS_ZIP_INVALID ITEMS_ZIP_REASON ITEMS_ZIP_REASON_'.$reason.($entry === '' ? '' : ' ('.$entry.')'));
	}
}
