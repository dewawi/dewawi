<?php

// Shared validation for the three legacy product CSV import paths.
class Items_Service_CsvImport
{
	public static function read($stream, string $separator, string $enclosure, array $required): array
	{
		if(!is_resource($stream) || !stream_get_meta_data($stream)['seekable'] || !in_array($separator, [',', ';'], true) || !in_array($enclosure, ['"', "'"], true)) throw new InvalidArgumentException('Invalid CSV input or delimiters');
		$header = self::record($stream, $separator, $enclosure, 1);
		if(!$header) throw new InvalidArgumentException('CSV header is missing');
		$map = [];
		foreach($header as $index => $column) {
			$column = trim($column);
			if($column === '') continue;
			if(!mb_check_encoding($column, 'UTF-8') || strpos($column, "\0") !== false) throw new InvalidArgumentException('Invalid CSV header encoding');
			if(isset($map[$column])) throw new InvalidArgumentException('Duplicate CSV column: '.$column);
			$map[$column] = $index;
		}
		foreach($required as $field) if(!isset($map[$field])) throw new InvalidArgumentException('Missing CSV column: '.$field);
		$rows = [];
		$line = 1;
		while(($record = self::record($stream, $separator, $enclosure, ++$line)) !== false) {
			if(count(array_filter($record, static fn($value) => trim((string)$value) !== '')) === 0) continue;
			if(count($record) !== count($header)) throw new InvalidArgumentException('CSV row '.$line.': incorrect column count');
			$row = [];
			foreach($map as $field => $index) {
				$value = $record[$index];
				if(!mb_check_encoding($value, 'UTF-8') || strpos($value, "\0") !== false) throw new InvalidArgumentException('CSV row '.$line.': invalid encoding');
				$row[$field] = $value;
			}
			foreach($required as $field) if(trim($row[$field]) === '') throw new InvalidArgumentException('CSV row '.$line.': missing '.$field);
			$row['_line'] = $line;
			$rows[] = $row;
		}
		if(!$rows) throw new InvalidArgumentException('CSV contains no data rows');
		return $rows;
	}

	public static function record($stream, string $separator, string $enclosure, int $line)
	{
		if($line === 1) {
			$start = ftell($stream);
			if(fread($stream, 3) !== "\xEF\xBB\xBF") fseek($stream, $start);
		}
		$start = ftell($stream);
		$record = fgetcsv($stream, 0, $separator, $enclosure);
		if($record === false) {
			if(!feof($stream)) throw new InvalidArgumentException('CSV read failed at row '.$line);
			return false;
		}
		$end = ftell($stream);
		fseek($stream, $start);
		$raw = fread($stream, $end - $start);
		$quote = preg_quote($enclosure, '~');
		$sep = preg_quote($separator, '~');
		$field = '(?:'.$quote.'(?:[^'.$quote.'\\\\]++|\\\\.|'.$quote.$quote.')*'.$quote.'|[^'.$quote.$sep.'\r\n]*)';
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

	public static function columns($adapter, string $table): array
	{
		return $adapter->fetchAssoc('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, CHARACTER_MAXIMUM_LENGTH, CHARACTER_OCTET_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
	}

	public static function values(array $row, array $columns, int $line): array
	{
		foreach($row as $field => $value) {
			$column = $columns[$field];
			if($value === null) continue;
			if(!mb_check_encoding((string)$value, 'UTF-8') || strpos((string)$value, "\0") !== false) throw new InvalidArgumentException('CSV row '.$line.': invalid '.$field);
			$type = $column['COLUMN_TYPE'];
			if(str_starts_with($type, 'decimal')) {
				if(trim($value) === '') { $row[$field] = null; continue; }
				$row[$field] = self::decimal($value, $line, $field);
			} elseif(preg_match('/^(?:tinyint|int)\b/', $type)) {
				if($value === '' && $column['IS_NULLABLE'] === 'YES') { $row[$field] = null; continue; }
				if(!preg_match('/^[+-]?\d+$/D', (string)$value) || (float)$value > 2147483647 || (float)$value < -2147483648 || (str_starts_with($type, 'tinyint') && !in_array((string)$value, ['0', '1'], true))) throw new InvalidArgumentException('CSV row '.$line.': invalid integer '.$field);
				$row[$field] = (int)$value;
			} elseif(mb_strlen($value, 'UTF-8') > ($column['CHARACTER_MAXIMUM_LENGTH'] ?? 255) || strlen($value) > ($column['CHARACTER_OCTET_LENGTH'] ?? 1020)
				|| (in_array($column['CHARACTER_SET_NAME'], ['utf8', 'utf8mb3'], true) && preg_match('/[\x{10000}-\x{10FFFF}]/u', $value))) throw new InvalidArgumentException('CSV row '.$line.': oversized or unsupported '.$field);
		}
		return $row;
	}

	public static function decimal(string $value, int $line, string $field): string
	{
		$value = str_replace(',', '.', trim($value));
		if(!preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/D', $value) || abs((float)$value) >= 100000000 || (strpos($value, '.') !== false && strlen(rtrim(substr(strrchr($value, '.'), 1), '0')) > 4)) throw new InvalidArgumentException('CSV row '.$line.': invalid decimal '.$field);
		return $value;
	}

	public static function discount(array $row, string $discount, int $line): array
	{
		if(trim($discount) === '') return $row;
		$discount = self::decimal($discount, $line, 'dewawidiscount');
		if($discount < 0 || $discount > 100 || (!isset($row['price']) && (float)$discount !== 0.0)) throw new InvalidArgumentException('CSV row '.$line.': invalid price discount');
		if(isset($row['price'])) $row['price'] = number_format($row['price'] * (100 - $discount) / 100, 4, '.', '');
		return $row;
	}

	public static function priceRule(array $row, int $line): void
	{
		if(isset($row['priceruleaction']) && !in_array($row['priceruleaction'], ['', '0', 'bypercent', 'byfixed', 'topercent', 'tofixed'], true)) throw new InvalidArgumentException('CSV row '.$line.': invalid price rule action');
		if(($row['priceruleaction'] ?? '') === 'bypercent' && isset($row['priceruleamount']) && ($row['priceruleamount'] < 0 || $row['priceruleamount'] > 100)) throw new InvalidArgumentException('CSV row '.$line.': invalid price rule discount');
	}

	public static function placeholders(array $row, array $values): array
	{
		$map = [];
		foreach($values as $key => $value) if($key !== '' && $value !== null && (string)$value !== '') $map['#'.$key.'#'] = (string)$value;
		foreach($row as $field => $value) if(is_string($value)) $row[$field] = strtr($value, $map);
		return $row;
	}

	public static function items($adapter, int $clientId, array $skus): array
	{
		$items = [];
		foreach(array_chunk(array_values(array_unique($skus)), 500) as $chunk) {
			$requested = implode(' UNION ALL ', array_fill(0, count($chunk), 'SELECT ? AS sku'));
			$rows = $adapter->fetchAll('SELECT i.*, requested.sku AS _import_sku FROM item i JOIN ('.$requested.') requested ON i.sku = requested.sku WHERE i.deleted = 0 AND i.clientid = ? FOR UPDATE', array_merge($chunk, [$clientId]));
			foreach($rows as $item) {
				$sku = $item['_import_sku'];
				unset($item['_import_sku']);
				if(isset($items[$sku])) throw new InvalidArgumentException('Ambiguous existing item SKU: '.$sku);
				$items[$sku] = $item;
			}
		}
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

	public static function currency(string $value, array $currencies, int $line): string
	{
		if($value === '') return '';
		foreach($currencies as $currency) if($value === $currency['code'] || $value === $currency['code'].' ('.$currency['symbol'].')') return $currency['code'];
		throw new InvalidArgumentException('CSV row '.$line.': unknown currency');
	}
}
