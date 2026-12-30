<?php

// Shared CSV reading and validation of the product imports; the import pages read a CSV file as a one-sheet workbook.
class Items_Service_CsvImport
{
	const MAX_BYTES = 10240000;
	const MAX_ROWS = 50000;
	const MAX_COLUMNS = 128;
	const MAX_CELLS = 400000;

	// Price rule actions of attribute and option rows; an empty value or 0 means no rule.
	const PRICE_RULE_ACTIONS = ['bypercent', 'byfixed', 'topercent', 'tofixed'];

	// $known matches column names regardless of case like the workbook import; $columns receives the header names.
	// $rename gives the field of a column name (Items_Service_ExcelImport::column()); $renamed receives field => name of the
	// columns it renamed.
	public static function read($stream, string $separator, string $enclosure, array $required, ?Items_Service_ImportValidation $validation = null, ?callable $known = null, ?array &$columns = null, ?callable $rename = null, ?array &$renamed = null): array
	{
		$ownReport = $validation === null;
		$validation = $validation ?? new Items_Service_ImportValidation();
		if(!is_resource($stream) || !stream_get_meta_data($stream)['seekable'] || !in_array($separator, [',', ';'], true) || !in_array($enclosure, ['"', "'"], true)) throw new RuntimeException('Invalid CSV input or delimiters');
		$size = fstat($stream)['size'] ?? 0;
		if($size > self::MAX_BYTES) $validation->abort('limit');
		try { $header = self::record($stream, $separator, $enclosure, 1); }
		catch(InvalidArgumentException $e) { $validation->abort('parser'); }
		if(!$header) $validation->abort('header');
		if(count($header) > self::MAX_COLUMNS) $validation->abort('limit');
		$map = [];
		$renamed = [];
		$headerErrors = false;
		foreach($header as $index => $column) {
			$column = trim($column);
			if($column === '') continue;
			if(!mb_check_encoding($column, 'UTF-8') || strpos($column, "\0") !== false) $validation->abort('header');
			if($rename && ($name = $rename($column)) !== $column) { $renamed[$name] = $column; $column = $name; }
			$lower = mb_strtolower($column);
			if($known && $lower !== $column && (in_array($lower, Items_Service_ExcelImport::CORE, true) || $known($lower))) $column = $lower;
			if(isset($map[$column])) { $validation->add(['_line' => 1], $column, 'duplicate_header'); $headerErrors = true; }
			$map[$column] = $index;
		}
		foreach($required as $field) if(!isset($map[$field])) { $validation->add(['_line' => 1], $field, 'missing_column'); $headerErrors = true; }
		$columns = array_map('strval', array_keys($map));
		$rows = [];
		$line = 1;
		$headerEnd = ftell($stream);
		rewind($stream);
		$physical = 1 + preg_match_all('/\r\n|\r|\n/', fread($stream, $headerEnd));
		$cells = 0;
		while(true) {
			$validation->resources();
			$start = ftell($stream);
			try { $record = self::record($stream, $separator, $enclosure, ++$line); }
			catch(InvalidArgumentException $e) { $validation->abort('parser'); }
			if($record === false) break;
			$end = ftell($stream);
			fseek($stream, $start);
			$raw = fread($stream, $end - $start);
			$row = ['_line' => $line, '_physicalLine' => $physical];
			$physical += preg_match_all('/\r\n|\r|\n/', $raw);
			if(count(array_filter($record, static fn($value) => trim((string)$value) !== '')) === 0) continue;
			$validation->detected(count($rows) + 1);
			$cells += count($record);
			if(count($rows) >= self::MAX_ROWS || $cells > self::MAX_CELLS || $end > self::MAX_BYTES) $validation->abort('limit');
			if(count($record) !== count($header)) {
				$validation->add($row, '', 'structure');
				$row['_invalid'] = true;
			} elseif(!$headerErrors) {
				foreach($map as $field => $index) {
					$value = $record[$index];
					if(!mb_check_encoding($value, 'UTF-8') || strpos($value, "\0") !== false) {
						$validation->add($row, $field, 'encoding');
						$row['_invalid'] = true;
					} elseif(!in_array($field, ['_line', '_physicalLine', '_invalid'], true)) $row[$field] = $value;
				}
			}
			$rows[] = $row;
		}
		$validation->setRows($rows, $required[0]);
		if($headerErrors) $validation->abort('header');
		if(!$rows) $validation->abort('empty');
		if($ownReport) $validation->finish();
		return $rows;
	}

	// Rows with unreadable records stay in the sheet as invalid rows; their errors block the import like unreadable cells.
	public static function workbook(string $bytes, string $name, string $separator, string $enclosure, string $area, callable $known, ?Items_Service_ExcelImport $excel = null): array
	{
		$excel ??= new Items_Service_ExcelImport();
		[$sheet, $warnings] = self::sheet($bytes, $name, $separator, $enclosure, $area, $known, false, $excel);
		$workbook = ['sheets' => [$name => $sheet], 'warnings' => $warnings, 'sha256' => hash('sha256', $separator.$enclosure.$bytes)];
		$selected = array_fill_keys(array_keys($excel->required()), Items_Service_ExcelImport::NONE);
		$workbook['areas'] = $excel->areas($workbook, [$area => $name] + $selected);
		return $workbook;
	}

	// One CSV file as a worksheet of the workbook import, with its warnings. $restore reverses
	// DEEC_List::neutralizeFormula($value, true) in the data cells of a file that declares it was written so.
	public static function sheet(string $bytes, string $name, string $separator, string $enclosure, string $area, callable $known, bool $restore = false, ?Items_Service_ExcelImport $excel = null): array
	{
		$required = ($excel ?? new Items_Service_ExcelImport())->required()[$area];
		$stream = fopen('php://temp', 'w+');
		if($stream === false) throw new RuntimeException('Could not create CSV stream');
		$validation = new Items_Service_ImportValidation();
		try {
			fwrite($stream, $bytes);
			rewind($stream);
			$rows = self::read($stream, $separator, $enclosure, $required, $validation, $known, $columns, $excel ? [$excel, 'column'] : null, $renamed);
		} finally { fclose($stream); }
		if($restore) foreach($rows as &$row) foreach($row as $field => $value) if(!str_starts_with((string)$field, '_') && is_string($value)) $row[$field] = DEEC_List::restoreFormula($value);
		unset($row);
		$errors = array_map(static fn($error) => ['line' => $error['record'], 'field' => $error['field'], 'reason' => $error['reason']], $validation->report()['errors']);
		$fields = array_column($errors, 'field');
		$sheet = ['columns' => $columns, 'rows' => $rows, 'header' => 1, 'content' => true, 'errors' => $errors, 'numeric' => [], 'readable' => true, 'identities' => !in_array('', $fields, true) && !in_array($required[0], $fields, true), 'total' => count($rows)] + ($renamed ? ['renamed' => $renamed] : []);
		$warnings = [];
		foreach(Items_Service_ExcelImport::unknownColumns($columns, $rows, $area, $known) as $column) $warnings[] = ['sheet' => $name, 'column' => $column, 'message' => 'ITEMS_EXCEL_UNKNOWN_COLUMN', 'count' => 1, 'cells' => []];
		return [$sheet, $warnings];
	}

	public static function record($stream, string $separator, string $enclosure, int $line)
	{
		if($line === 1) {
			$start = ftell($stream);
			if(fread($stream, 3) !== "\xEF\xBB\xBF") fseek($stream, $start);
		}
		$start = ftell($stream);
		// RFC 4180 as every DEWAWI CSV writer: a doubled enclosure is the only escape, a backslash is text.
		$record = fgetcsv($stream, 0, $separator, $enclosure, '');
		if($record === false) {
			if(!feof($stream)) throw new InvalidArgumentException('CSV read failed at row '.$line);
			return false;
		}
		$end = ftell($stream);
		fseek($stream, $start);
		$raw = fread($stream, $end - $start);
		$quote = preg_quote($enclosure, '~');
		$sep = preg_quote($separator, '~');
		$field = '(?:'.$quote.'(?:[^'.$quote.']++|'.$quote.$quote.')*'.$quote.'|[^'.$quote.$sep.'\r\n]*)';
		if(!preg_match('~\A'.$field.'(?:'.$sep.$field.')*(?:\r\n|\n|\r)?\z~sD', $raw)) throw new InvalidArgumentException('Malformed CSV at row '.$line);
		return $record;
	}

	public static function transaction($adapter, int $clientId, array $tables, callable $import): array
	{
		if($adapter->getConnection()->inTransaction()) throw new RuntimeException('CSV import requires its own transaction');
		$engines = $adapter->fetchPairs($adapter->quoteInto('SELECT t.TABLE_NAME, e.TRANSACTIONS FROM information_schema.TABLES t JOIN information_schema.ENGINES e ON e.ENGINE = t.ENGINE WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME IN (?)', $tables));
		if(count($engines) !== count($tables) || in_array(false, array_map(static fn($engine) => $engine === 'YES', $engines), true)) throw new RuntimeException('CSV import requires transactional tables: '.implode(', ', $tables));
		$lock = self::lockName($adapter, $clientId);
		if((int)$adapter->fetchOne('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) throw new RuntimeException('Another product import is running; please retry');
		try {
			// Keep absent-SKU and preview-state gap locks even on READ COMMITTED installations.
			$adapter->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
			$adapter->beginTransaction();
			try {
				$result = $import();
				$adapter->commit();
				return $result;
			} catch(Throwable $e) {
				$adapter->rollBack();
				throw $e;
			}
		} finally {
			$adapter->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
		}
	}

	public static function lockName($adapter, int $clientId): string
	{
		return 'itematr-import:'.sha1($adapter->fetchOne('SELECT DATABASE()').':'.$clientId);
	}

	public static function requireTransaction($adapter): void
	{
		if(!$adapter->getConnection()->inTransaction()) throw new RuntimeException('Import writes require a transaction');
	}

	// Items whose stored attributes or options an import step holds at a time.
	public const STORED_CHUNK = 100;

	// The rows of each item (item id => rows) with the stored lists $read returns for the item's chunk: rows of up to
	// STORED_CHUNK items are read together, so that memory stays bounded for large catalogs. $identities maps new items to
	// the ids they were created with.
	public static function stored(array $rows, callable $read, array $identities = []): Generator
	{
		foreach(array_chunk($rows, self::STORED_CHUNK, true) as $chunk) {
			$lists = $read(array_map(static fn($itemId) => $identities[$itemId] ?? $itemId, array_keys($chunk)));
			foreach($chunk as $itemId => $itemRows) yield $itemId => [$itemRows, $lists];
		}
	}

	// Active rows of the item position tables (itematr, itemopt and their groups) per item, ordered like getPositions():
	// one query per 500 items instead of one per item, since these tables have no index on parentid.
	public static function positions($adapter, int $clientId, string $table, array $itemIds): array
	{
		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn(int $id): bool => $id > 0)));
		$rows = array_fill_keys($itemIds, []);
		foreach(array_chunk($itemIds, 500) as $ids) foreach($adapter->fetchAll('SELECT * FROM '.$adapter->quoteIdentifier($table).' WHERE clientid = ? AND deleted = 0 AND parentid IN ('.implode(',', $ids).') ORDER BY ordering, id', [$clientId]) as $row) $rows[(int)$row['parentid']][] = $row;
		return $rows;
	}

	public static function columns($adapter, string $table): array
	{
		return $adapter->fetchAssoc('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, CHARACTER_MAXIMUM_LENGTH, CHARACTER_OCTET_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
	}

	public static function values(array $row, array $columns, int $line): array
	{
		foreach($row as $field => $value) {
			$column = $columns[$field];
			if($value === null) continue;
			if(!mb_check_encoding((string)$value, 'UTF-8') || strpos((string)$value, "\0") !== false) throw new Items_Service_ImportValueError('CSV row '.$line.': invalid '.$field, 'encoding', $field);
			$type = $column['COLUMN_TYPE'];
			if(str_starts_with($type, 'decimal')) {
				if(trim($value) === '') { $row[$field] = null; continue; }
				$row[$field] = self::decimal($value, $line, $field);
			} elseif(preg_match('/^(?:tinyint|int)\b/', $type)) {
				if($value === '' && $column['IS_NULLABLE'] === 'YES') { $row[$field] = null; continue; }
				if(!preg_match('/^[+-]?\d+$/D', (string)$value) || (float)$value > 2147483647 || (float)$value < -2147483648 || (str_starts_with($type, 'tinyint') && !in_array((string)$value, ['0', '1'], true))) throw new Items_Service_ImportValueError('CSV row '.$line.': invalid integer '.$field, 'integer', $field);
				$row[$field] = (int)$value;
			} elseif(mb_strlen($value, 'UTF-8') > ($column['CHARACTER_MAXIMUM_LENGTH'] ?? 255) || strlen($value) > ($column['CHARACTER_OCTET_LENGTH'] ?? 1020)
				|| (in_array($column['CHARACTER_SET_NAME'], ['utf8', 'utf8mb3'], true) && preg_match('/[\x{10000}-\x{10FFFF}]/u', $value))) throw new Items_Service_ImportValueError('CSV row '.$line.': oversized or unsupported '.$field, 'text', $field);
		}
		return $row;
	}

	public static function decimal(string $value, int $line, string $field): string
	{
		$raw = trim($value);
		$value = str_replace(',', '.', $raw);
		if(!preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/D', $value) || abs((float)$value) >= 100000000 || (strpos($value, '.') !== false && strlen(rtrim(substr(strrchr($value, '.'), 1), '0')) > 4)) {
			// Name the usual causes: a currency sign or a thousands separator such as 1.234,50.
			$reason = 'decimal';
			if(preg_match('/\p{Sc}|\b(?:EUR|USD|CHF|GBP)\b/iu', $raw)) $reason = 'decimal_currency';
			elseif(preg_match('/^[+-]?\d{1,3}(?:([.,\x{2019}\x{a0}\x{202f} ])\d{3})(?:\1\d{3})*(?:[.,]\d+)?$/uD', $raw, $match) && !preg_match('/^[+-]?\d{1,3}[.,]\d{3}$/D', $raw)) $reason = 'decimal_thousands';
			throw new Items_Service_ImportValueError('CSV row '.$line.': invalid decimal '.$field, $reason, $field);
		}
		return $value;
	}

	public static function discount(array $row, string $discount, int $line, bool $checkPrice = true): array
	{
		if(trim($discount) === '') return $row;
		$discount = self::decimal($discount, $line, 'dewawidiscount');
		if($discount < 0 || $discount > 100 || ($checkPrice && !isset($row['price']) && (float)$discount !== 0.0)) throw new Items_Service_ImportValueError('CSV row '.$line.': invalid price discount', 'discount', 'dewawidiscount');
		if(isset($row['price'])) $row['price'] = number_format($row['price'] * (100 - $discount) / 100, 4, '.', '');
		return $row;
	}

	public static function priceRule(array $row, int $line): void
	{
		if(isset($row['priceruleaction']) && !in_array($row['priceruleaction'], array_merge(['', '0'], self::PRICE_RULE_ACTIONS), true)) throw new Items_Service_ImportValueError('CSV row '.$line.': invalid price rule action', 'pricerule', 'priceruleaction');
		if(($row['priceruleaction'] ?? '') === 'bypercent' && isset($row['priceruleamount']) && ($row['priceruleamount'] < 0 || $row['priceruleamount'] > 100)) throw new Items_Service_ImportValueError('CSV row '.$line.': invalid price rule discount', 'discount', 'priceruleamount');
	}

	public static function placeholders(array $row, array $values): array
	{
		$map = [];
		foreach($values as $key => $value) if($key !== '' && $value !== null && (string)$value !== '') $map['#'.$key.'#'] = (string)$value;
		foreach($row as $field => $value) if(is_string($value)) $row[$field] = strtr($value, $map);
		return $row;
	}

	public static function items($adapter, int $clientId, array $skus, ?Items_Service_ImportValidation $validation = null, string $field = 'sku', string $lock = ' FOR UPDATE'): array
	{
		$items = [];
		$ambiguous = [];
		if($validation !== null) $skus = array_values(array_filter($skus, static fn($sku) => trim($sku) !== ''));
		foreach(array_chunk(array_values(array_unique($skus)), 500) as $chunk) {
			if($validation !== null) $validation->resources();
			$requested = implode(' UNION ALL ', array_fill(0, count($chunk), 'SELECT ? AS sku'));
			$rows = $adapter->fetchAll('SELECT i.*, requested.sku AS _import_sku FROM item i JOIN ('.$requested.') requested ON i.sku = requested.sku WHERE i.deleted = 0 AND i.clientid = ?'.$lock, array_merge($chunk, [$clientId]));
			if($validation !== null) $validation->resources();
			foreach($rows as $item) {
				$sku = $item['_import_sku'];
				unset($item['_import_sku']);
				if(isset($items[$sku]) || isset($ambiguous[$sku])) {
					if($validation === null) throw new InvalidArgumentException('Ambiguous existing item SKU: '.$sku);
					$ambiguous[$sku] = true;
					unset($items[$sku]);
				} else $items[$sku] = $item;
			}
		}
		foreach(array_keys($ambiguous) as $sku) $validation->ambiguous((string)$sku, $field);
		return $items;
	}

	public static function skuKeys($adapter, array $skus): array
	{
		$column = $adapter->fetchRow("SELECT CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'item' AND COLUMN_NAME = 'sku'");
		$charset = $adapter->quoteIdentifier($column['CHARACTER_SET_NAME']);
		$collation = $adapter->quoteIdentifier($column['COLLATION_NAME']);
		$keys = [];
		foreach(array_chunk(array_values(array_unique($skus)), 500) as $chunk) {
			$requested = implode(' UNION ALL ', array_fill(0, count($chunk), 'SELECT ? AS sku'));
			$keys += $adapter->fetchPairs('SELECT sku, HEX(WEIGHT_STRING(RTRIM(CONVERT(sku USING '.$charset.')) COLLATE '.$collation.')) FROM ('.$requested.') requested', $chunk);
		}
		return $keys;
	}

	public static function references($adapter, int $clientId, string $table): array
	{
		return $adapter->fetchAll('SELECT * FROM '.$adapter->quoteIdentifier($table).' WHERE clientid = ? AND deleted = 0', [$clientId]);
	}

	// A filled ID cell as the number the import stores ("05" and "+5" as "5", see values()), for comparing it with the IDs
	// of records; any other text stays as it is and fails the check of its column.
	public static function idCell(string $value): string
	{
		$value = trim($value);
		return preg_match('/^[+-]?\d{1,10}$/D', $value) ? (string)(int)$value : $value;
	}

	// The record that name $value of column $field names among $references by $label (a tax rate by its rate), as every
	// name column of the product data resolves it: 0 for an empty name, null where the filled ID $id of the ID column beside
	// it decides (VM-66). That ID must belong to one of the records of the name, also when the name alone is ambiguous; ID 0
	// (none) or another of the tenant's $records conflicts, an ID outside them is left to the check of the ID column, which
	// names no record. A name without a record, or an ambiguous one without an ID, is refused.
	public static function named(array $references, array $records, string $label, string $value, ?string $id, int $line, string $field): ?int
	{
		if($value === '') return $id === null ? 0 : null;
		$numeric = $label === 'rate' ? self::decimal($value, $line, $field) : null;
		$matches = array_map(static fn(array $reference): string => (string)$reference['id'], array_values(array_filter($references, static fn($reference) => $numeric !== null ? (float)$reference[$label] === (float)$numeric : (string)$reference[$label] === $value)));
		if(!$matches) throw new Items_Service_ImportValueError('CSV row '.$line.': unknown or ambiguous '.$field, 'reference_missing', $field);
		if($id === null || $id === '') {
			if(count($matches) !== 1) throw new Items_Service_ImportValueError('CSV row '.$line.': unknown or ambiguous '.$field, 'reference_ambiguous', $field);
			return (int)$matches[0];
		}
		if(!in_array($id, $matches, true) && ($id === '0' || in_array($id, array_map('strval', array_column($records, 'id')), true))) throw new Items_Service_ImportValueError('CSV row '.$line.': '.$field.' names another record than its ID', 'reference_conflict', $field, ['id' => $id]);
		return null;
	}

	public static function currency(string $value, array $currencies, int $line): string
	{
		if($value === '') return '';
		foreach($currencies as $currency) if($value === $currency['code'] || $value === $currency['code'].' ('.$currency['symbol'].')') return $currency['code'];
		throw new Items_Service_ImportValueError('CSV row '.$line.': unknown currency', 'reference_missing', 'currency');
	}
}
