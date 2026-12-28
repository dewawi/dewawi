<?php

// List prices from the tables of a manufacturer document read on the source path (Q5a): a reviewed format rule
// (Items_Service_SourceFormat) chooses the tables and columns, and the rows go through the preview and saving of the
// manufacturer price lists (Items_Service_PriceList), with its fingerprint, matching and rules. So only list prices of
// the rule's manufacturer change, each with the new list as source, never a purchase, supplier or sales price.
// - A table is used only when its headers name each field of the rule in exactly one column; nothing is taken by the
//   order of the text, and a table with models as columns names no item, so it is not used.
// - A row whose number or price cell is unclear, whose price is no plain amount (a text, a sign, "ab", several values)
//   or is negative is held back with its reason; the other rows stay importable. An empty price gives no price, never 0.
// - The file must be read (done, or partial: then nothing is said about items it does not name), its version still
//   readable by the user, not withdrawn and not followed by a later version of its document.
// - Every row keeps its page, table and row of the document as its source in the preview.
final class Items_Service_SourcePrices
{
	// Why a row is held back; each has its text ITEMS_IMPORT_REASON_<reason>.
	public const REASONS = ['unclear', 'decimal', 'decimal_currency', 'decimal_thousands', 'price_negative', 'levy_negative', 'identifier', 'text'];
	// Rows held back shown in the preview; the count stays exact.
	public const SHOWN = 200;
	private const IDENTIFIERS = ['sku', 'manufacturersku'];
	private const LENGTH = 255;
	// A header of the price column that names a gross price (4d): only a hint, the price type comes from the rule.
	private const GROSS = '/\b(?:brutto|gross|lordo)\b|\binkl\.?\s*mwst|\bincl\.?\s*vat|\biva\s+inclusa/iu';

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;

	public function __construct()
	{
		$items = new Items_Model_DbTable_Item();
		$this->db = $items->getAdapter();
		$this->clientId = $items->getClientId();
	}

	/**
	 * The preview of the list prices of file $fileId under rule $formatId with the header $data of the price list import
	 * (title, version, price date; currency only when the rule names none); nothing is written. The preview of the price
	 * list with the rows held back, the tables used and not used, the source of each line, the header and the hints.
	 */
	public function preview(int $fileId, int $formatId, array $data): array
	{
		$read = $this->read($fileId, $formatId, $data);
		return $read['prices']->preview($read['rows'], $read['header'], $read['sha256'], [], $read['context']) + $read['shown'];
	}

	/** Saves the reviewed preview: the same reading and plan under the import lock must give $fingerprint. */
	public function save(int $fileId, int $formatId, array $data, string $fingerprint): array
	{
		$read = $this->read($fileId, $formatId, $data);
		return $read['prices']->save($read['rows'], $read['header'], $read['sha256'], $read['filename'], $fingerprint, $read['context']);
	}

	private function read(int $fileId, int $formatId, array $data): array
	{
		$prices = new Items_Service_PriceList();
		if(!Items_Service_PriceList::allowed()) throw new DomainException('MESSAGES_ACCESS_DENIED');
		$format = (new Items_Service_SourceFormat())->rule($formatId);
		$rule = $format['rule'];
		$file = $this->db->fetchRow('SELECT f.id, f.sourceclientid, f.versionid, f.sha256, j.manufacturerid FROM sourcejobfile f JOIN sourcejob j ON j.clientid = f.clientid AND j.id = f.jobid WHERE f.clientid = ? AND f.id = ?', [$this->clientId, $fileId]);
		if(!$file) throw new DomainException('ITEMS_SOURCE_NOT_FOUND');
		if($file['manufacturerid'] !== null && (int)$file['manufacturerid'] !== $format['manufacturerid']) throw new DomainException('ITEMS_SOURCE_RULE_MANUFACTURER');
		// The version as the user may use it now; result() checks the read right again and the checksums of the parts.
		$documents = Application_Service_Documents::home();
		$version = $documents && $documents->clientId() === (int)$file['sourceclientid'] ? Items_Service_Source::version($documents, (int)$file['versionid']) : 'rights';
		if(!is_array($version) || !hash_equals($file['sha256'], $version['sha256'])) throw new DomainException($version === 'withdrawn' ? 'ITEMS_SOURCE_WITHDRAWN' : 'ITEMS_SOURCE_NOT_FOUND');
		$later = $this->db->fetchOne('SELECT l.id FROM libraryversion v JOIN libraryversion l ON l.clientid = v.clientid AND l.knowledgeid = v.knowledgeid AND l.id <> v.id AND l.revision > v.revision AND l.withdrawn IS NULL WHERE v.clientid = ? AND v.id = ? LIMIT 1',
			[(int)$file['sourceclientid'], (int)$file['versionid']]);
		if($later) throw new DomainException('ITEMS_SOURCE_OUTDATED');
		$result = (new Items_Service_Source())->result($fileId);
		if(!($result['state'] === 'done' && $result['complete'] || $result['state'] === 'partial')) throw new DomainException('ITEMS_SOURCE_UNREAD');
		$header = $prices->header(array_merge($data, ['basis' => 'net', 'manufacturerid' => $format['manufacturerid'], 'priceunit' => $rule['priceunit']], $rule['currency'] === null ? [] : ['currency' => $rule['currency']]));
		[$rows, $held, $tables, $sources, $gross] = self::rows($result['tables'], $rule);
		if(!$rows && !$held) throw new DomainException('ITEMS_SOURCE_NO_TABLE');
		$partial = $result['state'] === 'partial';
		$context = ['format' => [$format['id'], $format['sha256']], 'version' => (int)$file['versionid'], 'partial' => $partial, 'held' => $held, 'tables' => $tables, 'sources' => $sources, 'gross' => $gross];
		$filename = (string)$this->db->fetchOne('SELECT filename FROM libraryversion WHERE clientid = ? AND id = ?', [(int)$file['sourceclientid'], (int)$file['versionid']]);
		return ['prices' => $prices, 'rows' => $rows, 'header' => $header, 'sha256' => $file['sha256'], 'filename' => $filename, 'context' => $context,
			'shown' => ['held' => array_slice($held, 0, self::SHOWN), 'heldcount' => count($held), 'tables' => $tables, 'sources' => $sources, 'gross' => $gross, 'partial' => $partial, 'header' => $header,
				'rule' => ['id' => $format['id'], 'name' => $format['name'], 'revision' => $format['revision']]]];
	}

	/**
	 * The rows of the price list from the tables of a file under a checked rule: [rows with _line, rows held back with
	 * line, page, identifier and reason, tables (table, pages, state used|columns|ambiguous), source of each line (page,
	 * table, row), whether a used price column names a gross price].
	 */
	public static function rows(array $tables, array $rule): array
	{
		$texts = [];
		foreach($rule['columns'] as $field => $headers) foreach($headers as $text) $texts[Items_Service_SourceFormat::same($text)] = $field;
		$rows = []; $held = []; $used = []; $sources = []; $gross = false; $line = 0;
		foreach($tables as $table) {
			$columns = [];
			foreach($table['columns'] as $column) if(isset($texts[$key = Items_Service_SourceFormat::same((string)$column['title'])])) $columns[$texts[$key]][] = $column;
			$state = array_filter($columns, static fn($found) => count($found) > 1) ? 'ambiguous' : (isset($columns['listprice']) && array_intersect_key($columns, array_flip(self::IDENTIFIERS)) ? 'used' : 'columns');
			$used[] = ['table' => (int)$table['table'], 'pages' => $table['pages'], 'state' => $state];
			if($state !== 'used') continue;
			$columns = array_map(static fn($found) => $found[0], $columns);
			if(preg_match(self::GROSS, (string)$columns['listprice']['title'])) $gross = true;
			foreach($table['rows'] as $row) {
				$values = []; $unclear = false;
				foreach($columns as $field => $column) {
					$cells = array_values(array_filter($row['cells'], static fn($cell) => $cell['column'] === $column['column']));
					$values[$field] = $cells ? (string)$cells[0]['text'] : '';
					if($cells && $cells[0]['state'] !== 'ok') $unclear = true;
				}
				// A cell over several columns may hold a value of a column read.
				foreach($row['cells'] as $cell) if($cell['column'] === null) foreach($columns as $column) if(min($cell['box'][2], $column['x1']) - max($cell['box'][0], $column['x0']) > 0) $unclear = true;
				if(!array_filter($values, static fn($value) => trim($value) !== '')) continue;
				$line++;
				$sources[$line] = ['page' => (int)$row['page'], 'table' => (int)$table['table'], 'row' => (int)$row['row']];
				$identifier = trim($values['sku'] ?? '') !== '' ? trim($values['sku']) : trim($values['manufacturersku'] ?? '');
				$reason = $unclear ? 'unclear' : self::invalid($values, $identifier, $line);
				if($reason !== null) { $held[] = ['line' => $line, 'page' => (int)$row['page'], 'identifier' => mb_substr($identifier, 0, self::LENGTH), 'reason' => $reason]; continue; }
				$rows[] = $values + ['_line' => $line];
			}
		}
		return [$rows, $held, $used, $sources, $gross];
	}

	// Why a row cannot give a price, or null: no item number beside a price, a text too long, a price or fee that is no
	// plain amount or is negative.
	private static function invalid(array $values, string $identifier, int $line): ?string
	{
		foreach($values as $value) if(mb_strlen(trim($value)) > self::LENGTH) return 'text';
		if($identifier === '') return 'identifier';
		foreach(['listprice' => 'price_negative', 'levy' => 'levy_negative'] as $field => $negative) {
			$value = trim($values[$field] ?? '');
			if($value === '') continue;
			try {
				$amount = Items_Service_CsvImport::decimal($value, $line, $field);
			} catch(Items_Service_ImportValueError $error) {
				return in_array($error->reason, self::REASONS, true) ? $error->reason : 'decimal';
			}
			if(str_starts_with($amount, '-') && (float)$amount != 0) return $negative;
		}
		return null;
	}
}
