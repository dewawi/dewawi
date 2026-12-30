<?php

// Accessories and spare parts of one device from a manufacturer document read on the source path (P-D, VM-165): a reviewed
// format rule of area relation (Items_Service_SourceFormat) names the column of the part numbers, optionally quantity and
// "recommended", and whether the parts are spare parts or accessories. A spare-part list names its device only in its
// heading or file name, so the device is chosen once per file; it is proposed only when exactly one item of the rule's
// manufacturer fits a number in the file name.
// - Parts are matched like a price list of the rule's manufacturer (Items_Service_ItemIdentity); a row without a unique
//   item, with an unclear cell or naming the device itself is held back with its reason. Rows of one part count once when
//   they agree, else all are held back.
// - Relations are only added (Items_Service_ItemRelation::add, from the device to the part), never changed or removed; one
//   that exists is counted. Accessories and spare parts apply at once, they need no confirmation (ItemRelation::CONFIRMED).
//   The note names the document, page, quantity and whether the part is recommended. No price is read.
// - The file must be read, its version readable by the user, not withdrawn and not followed by a later version (document()).
final class Items_Service_SourceRelations
{
	public const FIELDS = ['sku', 'manufacturersku', 'quantity', 'recommended'];
	public const TYPES = ['sparepart', 'accessory'];
	// Why a row is held back; each has its text ITEMS_IMPORT_REASON_<reason>.
	public const REASONS = ['unclear', 'identifier', 'missing', 'ambiguous', 'identity', 'manufacturer', 'gtin', 'part_twice', 'device'];
	public const SHOWN = 200;
	// The answers of a "recommended" column, compared without case (yes in Italian, English, German, French, Spanish, or a mark).
	private const YES = ['si', 'sì', 'sí', 'yes', 'y', 'ja', 'j', 'oui', 'x', '1', '●', '•', '✓', '✔'];
	private const NO = ['no', 'n', 'nein', 'non', '0', '-', '–'];
	private const IDENTIFIERS = ['sku', 'manufacturersku'];
	private const QUANTITY = 20;
	private const FILENAME = 150;
	private const TABLES = ['client', 'item', 'itemalias', 'itemrelation'];

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;

	public function __construct()
	{
		$items = new Items_Model_DbTable_Item();
		$this->db = $items->getAdapter();
		$this->clientId = $items->getClientId();
	}

	public static function allowed(): bool
	{
		return Items_Service_SourceItems::allowed();
	}

	/**
	 * The device proposed for file $fileId under rule $formatId: the number of the one item of the rule's manufacturer that
	 * a part of the file name names (written as stored, or otherwise as P-E allows, or as its model name), else ''.
	 */
	public function proposal(int $fileId, int $formatId): string
	{
		self::require();
		$formats = new Items_Service_SourceFormat();
		$format = $formats->rule($formatId, 'relation');
		$name = (string)preg_replace('/\.pdf$/i', '', $formats->document($fileId, $format)['filename']);
		// Each run of one to three words of the name, as the separators of a number may also part the name.
		$words = array_values(array_filter(preg_split('/[\s\-_.\/]+/u', $name) ?: [], 'strlen'));
		$rows = [];
		foreach($words as $start => $word) for($length = 1; $length <= 3 && $start + $length <= count($words); $length++) $rows[] = ['sku' => '', 'manufacturersku' => implode('-', array_slice($words, $start, $length)), 'gtin' => ''];
		if(!$rows) return '';
		$found = (new Items_Service_ItemIdentity($this->db, $this->clientId))->resolve($rows, $format['manufacturerid'], '', []);
		$ids = array_values(array_unique(array_column(array_filter($found['results'], static fn(array $result): bool => $result['state'] === 'unique'), 'itemid')));
		if(count($ids) !== 1) return '';
		$item = $found['items'][$ids[0]];
		return (string)($item['manufacturersku'] !== '' ? $item['manufacturersku'] : $item['sku']);
	}

	/**
	 * The preview of file $fileId under rule $formatId for the device named by $device (its item or manufacturer number or
	 * model name); nothing is written: summary, device (id, sku, title), type, relations (part, quantity, recommended, note,
	 * state new or existing), held (line, page, identifier, reason, other lines or items), heldcount, tables, partial, rule
	 * and fingerprint. $text translates a key with arguments, for the note.
	 */
	public function preview(int $fileId, int $formatId, string $device, callable $text): array
	{
		return array_diff_key($this->plan($fileId, $formatId, $device, $text, ''), ['document' => true]);
	}

	/**
	 * Takes over the reviewed preview: the same reading and plan under the import lock must give $fingerprint. Adds the new
	 * relations and returns the counts of the summary.
	 */
	public function save(int $fileId, int $formatId, string $device, callable $text, string $fingerprint): array
	{
		self::require();
		return Items_Service_CsvImport::transaction($this->db, $this->clientId, self::TABLES, function() use ($fileId, $formatId, $device, $text, $fingerprint) {
			$this->db->fetchOne('SELECT id FROM client WHERE id = ? FOR UPDATE', [$this->clientId]);
			$plan = $this->plan($fileId, $formatId, $device, $text, ' FOR UPDATE');
			if(!hash_equals($plan['fingerprint'], $fingerprint)) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
			$new = array_filter($plan['all'], static fn(array $relation): bool => $relation['state'] === 'new');
			if(!$new) throw new InvalidArgumentException('ITEMS_SOURCE_NOTHING');
			$relations = new Items_Service_ItemRelation();
			foreach($new as $relation) $relations->add($plan['device']['id'], $relation['itemid'], $plan['type'], '', '', $relation['note']);
			return $plan['summary'];
		});
	}

	private function plan(int $fileId, int $formatId, string $device, callable $text, string $lock): array
	{
		self::require();
		$formats = new Items_Service_SourceFormat();
		$format = $formats->rule($formatId, 'relation');
		$document = $formats->document($fileId, $format);
		[$lines, $tables] = Items_Service_SourceFormat::lines($document['tables'], $format['rule'], static fn(array $columns) => (bool)array_intersect_key($columns, array_flip(self::IDENTIFIERS)));
		if(!$lines) throw new DomainException('ITEMS_SOURCE_NO_TABLE');
		$identity = new Items_Service_ItemIdentity($this->db, $this->clientId);
		$chosen = $this->device($identity, trim($device), $format['manufacturerid'], $lock);
		$held = []; $entries = [];
		foreach($lines as $line) {
			$values = array_map('trim', $line['values']);
			$identifier = ($values['sku'] ?? '') !== '' ? $values['sku'] : ($values['manufacturersku'] ?? '');
			$row = ['line' => $line['line'], 'page' => $line['page'], 'identifier' => mb_substr($identifier, 0, 255)];
			$reason = $line['unclear'] ? 'unclear' : ($identifier === '' ? 'identifier' : null);
			if($reason !== null) { $held[] = $row + ['reason' => $reason]; continue; }
			$quantity = preg_replace('/\s+/u', ' ', $values['quantity'] ?? '');
			$entries[] = $row + ['sku' => $values['sku'] ?? '', 'manufacturersku' => $values['manufacturersku'] ?? '', 'gtin' => '',
				'quantity' => mb_strlen($quantity) <= self::QUANTITY && !preg_match('/[\x00-\x1f\x7f]/', $quantity) ? $quantity : '', 'recommended' => self::recommended($values['recommended'] ?? '')];
		}
		['results' => $matches, 'items' => $found, 'keys' => $keys] = $identity->resolve($entries, $format['manufacturerid'], $lock);
		$groups = [];
		foreach($entries as $index => $entry) {
			$match = $matches[$index];
			$reason = match(true) { $match['state'] === 'unique' && $match['itemid'] === $chosen['id'] => 'device', $match['state'] === 'unique' => null,
				default => ['new' => 'missing', 'ambiguous' => 'ambiguous'][$match['state']] ?? $match['reason'] };
			if($reason === null) { $groups[$match['itemid']][] = $entry; continue; }
			$held[] = array_intersect_key($entry, array_flip(['line', 'page', 'identifier'])) + ['reason' => $reason] + ($reason === 'ambiguous' ? ['items' => array_map(static fn($id) => ['id' => $id, 'sku' => (string)$found[$id]['sku']], $match['items'])] : []);
		}
		$existing = $this->existing($chosen['id'], $format['rule']['type'], array_keys($groups), $lock);
		$name = mb_substr((string)$document['filename'], 0, self::FILENAME);
		$summary = ['rows' => count($lines), 'new' => 0, 'existing' => 0, 'duplicates' => 0, 'held' => 0, 'missing' => 0];
		$relations = [];
		foreach($groups as $id => $group) {
			// Rows of one part count once when they agree; with another quantity or recommendation none is chosen.
			if(count(array_unique(array_map(static fn(array $row) => json_encode([$row['quantity'], $row['recommended']], JSON_THROW_ON_ERROR), $group))) > 1) {
				foreach($group as $row) $held[] = array_intersect_key($row, array_flip(['line', 'page', 'identifier'])) + ['reason' => 'part_twice', 'lines' => array_values(array_diff(array_column($group, 'line'), [$row['line']]))];
				continue;
			}
			$entry = $group[0];
			$note = implode(' · ', array_filter([$text('ITEMS_SOURCE_RELATION_NOTE', [$name, (int)$entry['page']]), $entry['quantity'] !== '' ? $text('ITEMS_SOURCE_RELATION_NOTE_QUANTITY', [$entry['quantity']]) : '',
				$entry['recommended'] ? $text('ITEMS_SOURCE_RELATION_NOTE_RECOMMENDED') : '']));
			$state = isset($existing[$id]) ? 'existing' : 'new';
			$summary[$state]++;
			$summary['duplicates'] += count($group) - 1;
			$relations[] = ['line' => $entry['line'], 'page' => $entry['page'], 'itemid' => $id, 'sku' => (string)$found[$id]['sku'], 'title' => (string)$found[$id]['title'], 'quantity' => $entry['quantity'],
				'recommended' => $entry['recommended'], 'note' => mb_substr($note, 0, 255), 'state' => $state, 'duplicates' => array_column(array_slice($group, 1), 'line')];
		}
		usort($held, static fn(array $a, array $b) => $a['line'] <=> $b['line']);
		$summary['held'] = count($held);
		$summary['missing'] = count(array_filter($held, static fn(array $row) => $row['reason'] === 'missing'));
		$context = ['format' => [$format['id'], $format['sha256']], 'version' => $document['versionid'], 'file' => $document['fileid'], 'partial' => $document['partial'], 'device' => $chosen, 'type' => $format['rule']['type']];
		$fingerprint = hash('sha256', json_encode([$context, $relations, $held, $tables, $summary, $existing, ...$keys], JSON_THROW_ON_ERROR));
		return ['summary' => $summary, 'device' => $chosen, 'type' => $format['rule']['type'], 'relations' => array_slice($relations, 0, self::SHOWN), 'all' => $relations, 'held' => array_slice($held, 0, self::SHOWN),
			'heldcount' => count($held), 'tables' => $tables, 'partial' => $document['partial'], 'rule' => ['id' => $format['id'], 'name' => $format['name'], 'revision' => $format['revision']],
			'fingerprint' => $fingerprint, 'document' => $document];
	}

	// The device named by $text among the items of the manufacturer: by its item number, else its manufacturer number or
	// model name (also written otherwise); refused when it names none or several.
	private function device(Items_Service_ItemIdentity $identity, string $text, int $manufacturer, string $lock): array
	{
		if($text === '') throw new DomainException('ITEMS_SOURCE_RELATION_DEVICE');
		foreach([['sku' => $text, 'manufacturersku' => '', 'gtin' => ''], ['sku' => '', 'manufacturersku' => $text, 'gtin' => '']] as $row) {
			$found = $identity->resolve([$row], $manufacturer, $lock, $row['sku'] === '' ? [] : null);
			$result = $found['results'][0];
			if($result['state'] === 'ambiguous') throw new DomainException('ITEMS_SOURCE_RELATION_DEVICE_AMBIGUOUS');
			// An item of another manufacturer, or one whose numbers name two items, is not the device of this document.
			if($result['state'] !== 'unique') continue;
			$item = $found['items'][$result['itemid']];
			return ['id' => (int)$result['itemid'], 'sku' => (string)$item['sku'], 'title' => (string)$item['title'], 'text' => $text];
		}
		throw new DomainException('ITEMS_SOURCE_RELATION_DEVICE_MISSING');
	}

	// The parts the device already has a relation of the type to (part id => true).
	private function existing(int $device, string $type, array $parts, string $lock): array
	{
		if(!$parts) return [];
		$ids = $this->db->fetchCol($this->db->quoteInto('SELECT relateditemid FROM itemrelation WHERE clientid = '.$this->clientId.' AND itemid = '.$device.' AND type = '.$this->db->quote($type)
			.' AND deleted = 0 AND relateditemid IN (?) ORDER BY relateditemid', array_map('intval', $parts)).$lock);
		return array_fill_keys(array_map('intval', $ids), true);
	}

	// Whether a cell of the "recommended" column says yes (true), no (false) or nothing readable (null); "SI/YES" is yes.
	private static function recommended(string $value): ?bool
	{
		$words = array_values(array_filter(preg_split('/[\s\/]+/u', mb_strtolower(trim($value))) ?: [], 'strlen'));
		if(!$words) return null;
		if(!array_diff($words, self::YES)) return true;
		return !array_diff($words, self::NO) ? false : null;
	}

	private static function require(): void
	{
		if(!self::allowed()) throw new DomainException('MESSAGES_ACCESS_DENIED');
	}
}
