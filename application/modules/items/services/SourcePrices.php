<?php

// List prices from the tables of a manufacturer document read on the source path (Q5a): a reviewed format rule
// (Items_Service_SourceFormat) chooses the tables and columns, and the rows go through the preview and saving of the
// manufacturer price lists (Items_Service_PriceList), with its fingerprint, matching and rules. So only list prices of
// the rule's manufacturer change, each with the new list as source, never a purchase, supplier or sales price.
// - A table is used only when its headers name each field of the rule in exactly one column; nothing is taken by the
//   order of the text, and a table with models as columns names no item, so it is not used.
// - A row whose number or price cell is unclear, whose price is no plain amount (a text, a sign, "ab", several values)
//   or is negative is held back with its reason; the other rows stay importable. An empty price gives no price, never 0.
//   Thousands signs are read only under the number format the rule names (Items_Service_SourceFormat::amount()), and the
//   price list import gets the plain amount.
// - The file must be read (done, or partial: then nothing is said about items it does not name), its version still
//   readable by the user, not withdrawn and not followed by a later version of its document.
// - Every row keeps its page, table and row of the document as its source in the preview.
final class Items_Service_SourcePrices
{
	// Why a row is held back; each has its text ITEMS_IMPORT_REASON_<reason>.
	public const REASONS = ['unclear', 'decimal', 'decimal_currency', 'decimal_ambiguous', 'decimal_format', 'decimal_unformatted', 'price_negative', 'levy_negative', 'identifier', 'text'];
	// Rows held back shown in the preview; the count stays exact.
	public const SHOWN = 200;
	private const IDENTIFIERS = ['sku', 'manufacturersku'];
	private const LENGTH = 255;
	// A header of the price column that names a gross price (4d): only a hint, the price type comes from the rule.
	private const GROSS = '/\b(?:brutto|gross|lordo)\b|\binkl\.?\s*mwst|\bincl\.?\s*vat|\biva\s+inclusa/iu';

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
		$owner = new Items_Model_DbTable_Item();
		$log = fn(array $items, array $summary): ?int => (new Items_Service_ImportLog($owner->getAdapter(), $owner->getClientId()))->source($read['sha256'], 'pricelist', 'sourcePrices', $summary['new'] + $summary['changed'] + $summary['unchanged'], $items);
		return $read['prices']->save($read['rows'], $read['header'], $read['sha256'], $read['filename'], $fingerprint, $read['context'], $log);
	}

	private function read(int $fileId, int $formatId, array $data): array
	{
		$prices = new Items_Service_PriceList();
		if(!Items_Service_PriceList::allowed()) throw new DomainException('MESSAGES_ACCESS_DENIED');
		$formats = new Items_Service_SourceFormat();
		$format = $formats->rule($formatId, 'pricelist');
		$rule = $format['rule'];
		$document = $formats->document($fileId, $format);
		// A document without a table of the rule says so before its header is asked for (KO VM-142).
		[$rows, $held, $tables, $sources, $gross] = self::rows($document['tables'], $rule);
		if(!$rows && !$held) throw new DomainException('ITEMS_SOURCE_NO_TABLE');
		$header = $prices->header(array_merge($data, ['basis' => 'net', 'manufacturerid' => $format['manufacturerid'], 'priceunit' => $rule['priceunit']], $rule['currency'] === null ? [] : ['currency' => $rule['currency']]));
		$partial = $document['partial'];
		$context = ['format' => [$format['id'], $format['sha256']], 'version' => $document['versionid'], 'partial' => $partial, 'held' => $held, 'tables' => $tables, 'sources' => $sources, 'gross' => $gross];
		return ['prices' => $prices, 'rows' => $rows, 'header' => $header, 'sha256' => $document['sha256'], 'filename' => $document['filename'], 'context' => $context,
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
		[$lines, $used, $titles] = Items_Service_SourceFormat::lines($tables, $rule, static fn(array $columns) => isset($columns['listprice']) && array_intersect_key($columns, array_flip(self::IDENTIFIERS)));
		$gross = (bool)array_filter($titles, static fn(array $title) => preg_match(self::GROSS, $title['listprice']));
		$rows = []; $held = []; $sources = [];
		foreach($lines as ['line' => $line, 'page' => $page, 'table' => $table, 'row' => $row, 'values' => $values, 'unclear' => $unclear]) {
			$sources[$line] = ['page' => $page, 'table' => $table, 'row' => $row];
			$identifier = trim($values['sku'] ?? '') !== '' ? trim($values['sku']) : trim($values['manufacturersku'] ?? '');
			$reason = $unclear ? 'unclear' : self::invalid($values, $identifier, $line, $rule['number']);
			if($reason !== null) { $held[] = ['line' => $line, 'page' => $page, 'identifier' => mb_substr($identifier, 0, self::LENGTH), 'reason' => $reason]; continue; }
			$rows[] = $values + ['_line' => $line];
		}
		return [$rows, $held, $used, $sources, $gross];
	}

	// Why a row cannot give a price, or null: no item number beside a price, a text too long, a price or fee that is no
	// plain amount under the number format $number or is negative. A valid price or fee becomes its plain amount.
	private static function invalid(array &$values, string $identifier, int $line, ?array $number): ?string
	{
		foreach($values as $value) if(mb_strlen(trim($value)) > self::LENGTH) return 'text';
		if($identifier === '') return 'identifier';
		foreach(['listprice' => 'price_negative', 'levy' => 'levy_negative'] as $field => $negative) {
			$value = trim($values[$field] ?? '');
			if($value === '') continue;
			try {
				$amount = $values[$field] = Items_Service_SourceFormat::amount($value, $number, $line, $field);
			} catch(Items_Service_ImportValueError $error) {
				return in_array($error->reason, self::REASONS, true) ? $error->reason : 'decimal';
			}
			if(str_starts_with($amount, '-') && (float)$amount != 0) return $negative;
		}
		return null;
	}
}
