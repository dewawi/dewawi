<?php

// Item fields from the tables of a manufacturer document read on the source path (Q5): a reviewed format rule of area item
// (Items_Service_SourceFormat) chooses the tables and columns, and only fields of FIELDS of existing items change, after
// the preview and its confirmation, through the item import (Items_Model_DbTable_Item::prepareImport and saveImport).
// Never a price, status, category, shop, tax, stock or manufacturer field; no item is created.
// - Rows are matched like a price list of the rule's manufacturer (Items_Service_ItemIdentity); a row without a unique item,
//   with an unclear cell, a text too long or a number that is no plain amount is held back with its reason, the rest stays
//   importable. Rows of one item with the same values count once with a hint; rows with other values are all held back.
// - Lengths and weights are given in the units of the rule and stored in cm and kg; a value with more decimals than stored
//   is held back, never rounded. Thousands signs are read only under the number format of the rule, and 1.250 or 1,250
//   without decimals is held back as ambiguous (Items_Service_SourceFormat::plain()). An empty cell changes nothing.
// - Every field taken over is recorded in sourcejobvalue (R9): the latest record of an item and field is the last value
//   taken from a source. A stored value that differs from it was changed by hand: a source value equal to the last one keeps
//   that correction, another one is a conflict and held back; without a record nothing is assumed.
// - The file must be read, its version readable by the user, not withdrawn and not followed by a later version (document()).
final class Items_Service_SourceItems
{
	public const FIELDS = ['sku', 'manufacturersku', 'title', 'description', 'gtin', 'manufacturergtin', 'ctn', 'origincountry', 'length', 'width', 'height', 'weight', 'packlength', 'packwidth', 'packheight', 'packweight'];
	// The fields given in a unit of the rule, by kind, and each unit as the power of ten to the stored cm or kg.
	public const KINDS = ['length' => ['length', 'width', 'height', 'packlength', 'packwidth', 'packheight'], 'weight' => ['weight', 'packweight']];
	public const UNITS = ['length' => ['mm' => -1, 'cm' => 0, 'm' => 2], 'weight' => ['g' => -3, 'kg' => 0]];
	// Why a row is held back; each has its text ITEMS_IMPORT_REASON_<reason>.
	public const REASONS = ['unclear', 'identifier', 'text', 'decimal', 'decimal_currency', 'decimal_ambiguous', 'decimal_format', 'decimal_unformatted', 'number_negative', 'missing', 'ambiguous', 'identity', 'manufacturer', 'gtin', 'duplicate_identity'];
	// What the source value does to a field: change, same (already stored), kept (a correction by hand stays) or conflict.
	public const STATES = ['change', 'same', 'kept', 'conflict'];
	public const SHOWN = 200;
	private const IDENTIFIERS = ['sku', 'manufacturersku'];
	private const LENGTH = 255;
	private const CHUNK = 500;
	private const TABLES = ['client', 'item', 'itemalias', 'sourcejobvalue', 'productimportlog', 'productimportitem'];

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private Items_Model_DbTable_Item $items;

	public function __construct()
	{
		$this->items = new Items_Model_DbTable_Item();
		$this->db = $this->items->getAdapter();
		$this->clientId = $this->items->getClientId();
	}

	public static function allowed(): bool
	{
		return (new DEEC_Permission((array)Zend_Registry::get('User')))->hasPermission('items', 'item', 'edit');
	}

	/**
	 * The preview of file $fileId under rule $formatId; nothing is written: summary, changes (per item the fields with their
	 * old, new and last source value, state, whether the stored value was changed by hand since, and a code hint), held
	 * (rows held back with line, page, identifier, reason, other lines or items), heldcount, elsewhere (manufacturers of
	 * unmatched numbers), tables, sources (line => page, table, row), partial, rule and fingerprint.
	 */
	public function preview(int $fileId, int $formatId): array
	{
		return array_diff_key($this->plan($fileId, $formatId, ''), ['entries' => true, 'document' => true, 'new' => true]);
	}

	/**
	 * The rows of file $fileId under rule $formatId whose identifier names no item and that have no other reason to be held
	 * back, for proposing new items of the rule's manufacturer (Items_Service_SourceNewItems): new (line, page, sku,
	 * manufacturersku, gtin and the read values as the preview reads them), manufacturerid, elsewhere (as in the preview),
	 * document (jobid, fileid) and context (rule, version, file). They stay held back as missing in the preview, and its
	 * fingerprint covers them. With $lock the rows are read under the locks save() takes.
	 */
	public function newRows(int $fileId, int $formatId, bool $lock = false): array
	{
		$plan = $this->plan($fileId, $formatId, $lock ? ' FOR UPDATE' : '');
		return $plan['new'] + ['elsewhere' => $plan['elsewhere'], 'document' => ['jobid' => $plan['document']['jobid'], 'fileid' => $plan['document']['fileid']]];
	}

	/**
	 * Takes over the reviewed preview: the same reading and plan under the import lock must give $fingerprint. Writes the
	 * changed fields through the item import and records each field taken over. Returns the counts of the summary.
	 */
	public function save(int $fileId, int $formatId, string $fingerprint): array
	{
		self::require();
		return Items_Service_CsvImport::transaction($this->db, $this->clientId, self::TABLES, function() use ($fileId, $formatId, $fingerprint) {
			$this->db->fetchOne('SELECT id FROM client WHERE id = ? FOR UPDATE', [$this->clientId]);
			$plan = $this->plan($fileId, $formatId, ' FOR UPDATE');
			if(!hash_equals($plan['fingerprint'], $fingerprint)) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
			$rows = []; $records = []; $touched = [];
			foreach($plan['entries'] as $entry) {
				$changed = array_filter($entry['fields'], static fn(array $field) => $field['state'] === 'change');
				if($changed) { $rows[] = ['_line' => $entry['line'], 'sku' => $entry['sku']] + array_map(static fn(array $field) => $field['new'], $changed); $touched[] = $entry['itemid']; }
				foreach($entry['fields'] as $name => $field) if(in_array($field['state'], ['change', 'same'], true) && $field['new'] !== $field['last']) $records[] = [$entry['itemid'], $name, $field['new'], $entry['page']];
			}
			if(!$rows && !$records) throw new InvalidArgumentException('ITEMS_SOURCE_NOTHING');
			$identities = [];
			if($rows) $this->items->saveImport($this->items->prepareImport($rows, [], null, [], true, [], false), $rows, $identities);
			$now = date('Y-m-d H:i:s');
			$user = (int)((array)Zend_Registry::get('User'))['id'];
			foreach($records as [$itemId, $field, $value, $page]) $this->db->insert('sourcejobvalue', ['clientid' => $this->clientId, 'jobid' => $plan['document']['jobid'], 'fileid' => $plan['document']['fileid'],
				'itemid' => $itemId, 'field' => $field, 'value' => $value, 'page' => $page ?: null, 'created' => $now, 'createdby' => $user]);
			$log = (new Items_Service_ImportLog($this->db, $this->clientId))->source($plan['document']['sha256'], 'item', 'sourceFields', $plan['summary']['fields'], $touched);
			return $plan['summary'] + ['log' => $log];
		});
	}

	private function plan(int $fileId, int $formatId, string $lock): array
	{
		self::require();
		$formats = new Items_Service_SourceFormat();
		$format = $formats->rule($formatId, 'item');
		$document = $formats->document($fileId, $format);
		[$lines, $tables] = Items_Service_SourceFormat::lines($document['tables'], $format['rule'], static fn(array $columns) => array_intersect_key($columns, array_flip(self::IDENTIFIERS)) && array_diff_key($columns, array_flip(self::IDENTIFIERS)));
		if(!$lines) throw new DomainException('ITEMS_SOURCE_NO_TABLE');
		$columns = Items_Service_CsvImport::columns($this->db, 'item');
		$held = []; $entries = []; $sources = []; $open = [];
		foreach($lines as $line) {
			$sources[$line['line']] = ['page' => $line['page'], 'table' => $line['table'], 'row' => $line['row']];
			$values = array_map('trim', $line['values']);
			$identifier = ($values['sku'] ?? '') !== '' ? $values['sku'] : ($values['manufacturersku'] ?? '');
			$reason = $line['unclear'] ? 'unclear' : ($identifier === '' ? 'identifier' : null);
			$fields = [];
			foreach(array_diff_key($values, array_flip(self::IDENTIFIERS)) as $field => $value) {
				if($reason !== null) break;
				if($value === '') continue;
				[$fields[$field], $reason] = self::value($field, $value, $format['rule'], $columns[$field], $line['line']);
			}
			$row = ['line' => $line['line'], 'page' => $line['page'], 'identifier' => mb_substr($identifier, 0, self::LENGTH)];
			// A row with a number that gives nothing to take over, no other field or an unclear cell or value, may still be a part
			// without an item: it is named among the new items with its reason, never proposed (DAT HWA1).
			if($identifier !== '' && ($reason === null && !$fields || $reason !== null && $reason !== 'identifier'))
				$open[] = $row + ['sku' => $values['sku'] ?? '', 'manufacturersku' => $values['manufacturersku'] ?? '', 'gtin' => '', 'reason' => $reason === null ? 'title' : ($reason === 'unclear' ? 'unclear' : 'value')];
			if($reason === null && !$fields) continue;
			if($reason !== null) { $held[] = $row + ['reason' => $reason]; continue; }
			$entries[] = $row + ['sku' => $values['sku'] ?? '', 'manufacturersku' => $values['manufacturersku'] ?? '', 'gtin' => $fields['gtin'] ?? '', 'values' => $fields];
		}
		$identity = new Items_Service_ItemIdentity($this->db, $this->clientId);
		['results' => $matches, 'items' => $found, 'keys' => $keys] = $identity->resolve($entries, $format['manufacturerid'], $lock);
		$groups = []; $numbers = []; $proposals = [];
		foreach($entries as $index => $entry) {
			$match = $matches[$index];
			if($match['state'] === 'unique') { $groups[$match['itemid']][] = $entry; continue; }
			if($match['state'] === 'new') $proposals[] = array_intersect_key($entry, array_flip(['line', 'page', 'sku', 'manufacturersku', 'gtin', 'values']));
			$reason = ['new' => 'missing', 'ambiguous' => 'ambiguous'][$match['state']] ?? $match['reason'];
			$held[] = array_intersect_key($entry, array_flip(['line', 'page', 'identifier'])) + ['reason' => $reason] + ($reason === 'ambiguous' ? ['items' => array_map(static fn($id) => ['id' => $id, 'sku' => (string)$found[$id]['sku']], $match['items'])] : []);
			if($reason === 'missing' && $entry['manufacturersku'] !== '') $numbers[] = $entry['manufacturersku'];
		}
		$ids = array_keys($groups);
		$items = $this->stored($ids, array_keys(array_diff_key($format['rule']['columns'], array_flip(self::IDENTIFIERS))), $lock);
		$last = $this->last($ids, $lock);
		$summary = ['rows' => count($lines), 'items' => 0, 'changed' => 0, 'fields' => 0, 'unchanged' => 0, 'kept' => 0, 'conflicts' => 0, 'duplicates' => 0, 'held' => 0, 'missing' => 0];
		$changes = []; $plan = [];
		foreach($groups as $id => $group) {
			// Rows of one item with the same values count once; with other values none is chosen (4a/4b).
			if(count(array_unique(array_map(static fn(array $row) => json_encode($row['values'], JSON_THROW_ON_ERROR), $group))) > 1) {
				foreach($group as $row) $held[] = array_intersect_key($row, array_flip(['line', 'page', 'identifier'])) + ['reason' => 'duplicate_identity', 'lines' => array_values(array_diff(array_column($group, 'line'), [$row['line']]))];
				continue;
			}
			$entry = $group[0];
			$item = $items[$id];
			$fields = [];
			foreach($entry['values'] as $field => $new) {
				$old = self::canonical($item[$field], $columns[$field]);
				$previous = $last[$id][$field] ?? null;
				$manual = $previous !== null && $previous['value'] !== $old;
				$state = $new === $old ? 'same' : (!$manual ? 'change' : ($new === $previous['value'] ? 'kept' : 'conflict'));
				$fields[$field] = ['old' => $old, 'new' => $new, 'last' => $previous['value'] ?? null, 'record' => $previous['id'] ?? null, 'state' => $state, 'manual' => $manual,
					'hint' => Items_Service_ProductCodes::hints([$field => $new])[$field] ?? null];
				if($state !== 'same') $summary[['change' => 'fields', 'kept' => 'kept', 'conflict' => 'conflicts'][$state]]++;
			}
			$summary['items']++;
			if(array_filter($fields, static fn(array $field) => $field['state'] === 'change')) $summary['changed']++;
			elseif(!array_filter($fields, static fn(array $field) => $field['state'] !== 'same')) $summary['unchanged']++;
			$summary['duplicates'] += count($group) - 1;
			$plan[] = ['line' => $entry['line'], 'page' => $entry['page'], 'itemid' => $id, 'sku' => (string)$item['sku'], 'title' => (string)$item['title'], 'fields' => $fields, 'duplicates' => array_column(array_slice($group, 1), 'line')];
		}
		usort($held, static fn(array $a, array $b) => $a['line'] <=> $b['line']);
		$summary['held'] = count($held);
		$summary['missing'] = count(array_filter($held, static fn(array $row) => $row['reason'] === 'missing'));
		$summary['check'] = $summary['missing'] > 0 && 2 * $summary['missing'] > count($entries);
		$elsewhere = $numbers ? $identity->elsewhere($numbers, $format['manufacturerid']) : [];
		// Of those only the rows without an item of the manufacturer are open new items.
		$opened = $open ? $identity->resolve($open, $format['manufacturerid'], $lock) : ['results' => [], 'keys' => []];
		$open = array_values(array_map(static fn(array $row) => array_intersect_key($row, array_flip(['line', 'page', 'identifier', 'reason'])), array_filter($open, static fn(array $row, int $index) => $opened['results'][$index]['state'] === 'new', ARRAY_FILTER_USE_BOTH)));
		foreach($plan as $entry) if(count($changes) < self::SHOWN && ($entry['duplicates'] || array_filter($entry['fields'], static fn(array $field) => $field['state'] !== 'same' || $field['hint'] !== null))) $changes[] = $entry;
		ksort($items);
		ksort($last);
		$context = ['format' => [$format['id'], $format['sha256']], 'version' => $document['versionid'], 'file' => $document['fileid'], 'partial' => $document['partial']];
		$fingerprint = hash('sha256', json_encode([$context, $plan, $held, $proposals, $tables, $sources, $summary, $items, $last, ...$keys, ...($open ? [$open, ...$opened['keys']] : [])], JSON_THROW_ON_ERROR));
		return ['summary' => $summary, 'changes' => $changes, 'held' => array_slice($held, 0, self::SHOWN), 'heldcount' => count($held), 'elsewhere' => $elsewhere, 'tables' => $tables, 'sources' => $sources,
			'partial' => $document['partial'], 'rule' => ['id' => $format['id'], 'name' => $format['name'], 'revision' => $format['revision']], 'fingerprint' => $fingerprint, 'entries' => $plan, 'document' => $document,
			'new' => ['new' => $proposals, 'open' => $open, 'manufacturerid' => (int)$format['manufacturerid'], 'context' => $context]];
	}

	// The value of a field as it would be stored (canonical()), or the reason it cannot be: [value, null] or [null, reason].
	private static function value(string $field, string $value, array $rule, array $column, int $line): array
	{
		if(!str_starts_with($column['COLUMN_TYPE'], 'decimal')) {
			if(preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) return [null, 'text'];
			try {
				Items_Service_CsvImport::values([$field => $value], [$field => $column], $line);
			} catch(Items_Service_ImportValueError $error) {
				return [null, 'text'];
			}
			return [$value, null];
		}
		// A plain number may have more decimals than stored while its unit is not the stored one (0,12345 m); the limits apply
		// to the stored value.
		try {
			$number = Items_Service_SourceFormat::plain($value, $rule['number'], $line, $field);
		} catch(Items_Service_ImportValueError $error) {
			return [null, in_array($error->reason, self::REASONS, true) ? $error->reason : 'decimal'];
		}
		if(str_starts_with($number, '-') && (float)$number != 0) return [null, 'number_negative'];
		$kind = in_array($field, self::KINDS['weight'], true) ? 'weight' : 'length';
		$number = self::shift(ltrim($number, '+-'), self::UNITS[$kind][$rule['units'][$kind]]);
		return $number === null ? [null, 'decimal'] : [$number, null];
	}

	// A plain decimal times 10^$exponent as stored in decimal(12,4) (four decimals), or null when it does not fit exactly.
	private static function shift(string $number, int $exponent): ?string
	{
		[$whole, $fraction] = array_pad(explode('.', $number, 2), 2, '');
		$digits = $whole.$fraction;
		$point = strlen($whole) + $exponent;
		if($point < 0) { $digits = str_repeat('0', -$point).$digits; $point = 0; }
		$digits = str_pad($digits, $point, '0');
		$whole = ltrim(substr($digits, 0, $point), '0');
		$fraction = rtrim(substr($digits, $point), '0');
		if(strlen($fraction) > 4 || strlen($whole) > 8) return null;
		return ($whole === '' ? '0' : $whole).'.'.str_pad($fraction, 4, '0');
	}

	// A stored value in the form source values are compared and recorded in: a decimal with four decimals, a text as it is,
	// no value as ''.
	private static function canonical($value, array $column): string
	{
		if($value === null || $value === '') return '';
		return str_starts_with($column['COLUMN_TYPE'], 'decimal') ? number_format((float)$value, 4, '.', '') : (string)$value;
	}

	// The fields read of the given items (id => item).
	private function stored(array $ids, array $fields, string $lock): array
	{
		$items = [];
		$select = implode(', ', array_map(fn(string $field) => 'i.'.$this->db->quoteIdentifier($field), array_unique(['id', 'sku', 'title', ...$fields])));
		foreach(array_chunk(array_map('intval', $ids), self::CHUNK) as $chunk) foreach($this->db->fetchAll('SELECT '.$select.' FROM item i WHERE i.clientid = ? AND i.deleted = 0 AND i.id IN ('.implode(', ', $chunk).') ORDER BY i.id'.$lock, [$this->clientId]) as $item) $items[(int)$item['id']] = $item;
		return $items;
	}

	// The latest record of each field of the given items (itemid => field => id, value).
	private function last(array $ids, string $lock): array
	{
		$last = [];
		foreach(array_chunk(array_map('intval', $ids), self::CHUNK) as $chunk) {
			$rows = $this->db->fetchAll('SELECT v.id, v.itemid, v.field, v.value FROM sourcejobvalue v WHERE v.clientid = ? AND v.itemid IN ('.implode(', ', $chunk).')'
				.' AND v.id = (SELECT MAX(l.id) FROM sourcejobvalue l WHERE l.clientid = v.clientid AND l.itemid = v.itemid AND l.field = v.field) ORDER BY v.itemid, v.field'.$lock, [$this->clientId]);
			foreach($rows as $row) $last[(int)$row['itemid']][$row['field']] = ['id' => (int)$row['id'], 'value' => $row['value']];
		}
		return $last;
	}

	private static function require(): void
	{
		if(!self::allowed()) throw new DomainException('MESSAGES_ACCESS_DENIED');
	}
}
