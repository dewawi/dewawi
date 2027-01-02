<?php

// Accessories and spare parts of devices from a manufacturer document read on the source path (P-D, VM-165, P-D2): a
// reviewed format rule of area relation (Items_Service_SourceFormat) names the column of the part numbers, optionally
// quantity and "recommended", and whether the parts are spare parts or accessories. The devices (mode()):
// - file: a spare-part list names its device only in its heading or file name, so the device is chosen once per file;
//   it is proposed only when exactly one item of the rule's manufacturer fits a number in the file name;
// - column: a column "fits" names one or more devices per part (separated by comma, semicolon or line break); a rule may
//   also read, each switched on by itself (fitting, decision 14): devices joined by hyphens ("0140-0147", list) and an
//   empty cell as all devices the list names (all); a relation read so names how (via);
// - matrix: every device is a column whose head names it, a mark or a quantity in a cell lets the part fit it; other
//   heads are named as not read; a row repeating a head of the rule starts a second head in the table, whose columns may
//   name other devices (another series below the first), so it and the rows below it are held back (matrix_head);
// - description: a column "devicetext", such as the description, names the device of each part among other words (P-D3);
//   see described();
// - heading: the section title above the rows (DEEC_Pdf_Tables, "1.1.1 Ventilatori (Mod. 0140-0147)") names the devices of
//   each row below it among other words (devices: heading, decision 14 form C); see headed().
// A device text naming no or several items of the manufacturer holds back its parts with the reason.
// - Parts are matched like a price list of the rule's manufacturer (Items_Service_ItemIdentity); a row without a unique
//   item, with an unclear cell or naming the device itself is held back with its reason. Rows of one part of one device
//   count once when they agree, else all are held back.
// - Relations are only added (Items_Service_ItemRelation::add, from the device to the part), never changed or removed; one
//   that exists is counted. Accessories and spare parts apply at once, they need no confirmation (ItemRelation::CONFIRMED).
//   The note names the document, page, quantity and whether the part is recommended. No price is read.
// - The file must be read, its version readable by the user, not withdrawn and not followed by a later version (document()).
final class Items_Service_SourceRelations
{
	public const FIELDS = ['sku', 'manufacturersku', 'quantity', 'recommended', 'fits', 'devicetext'];
	public const TYPES = ['sparepart', 'accessory'];
	// The other ways a "fits" column may name the devices, each switched on by itself in a rule (decision 14), in this order.
	public const FITTING = ['list', 'all'];
	// The length of the text naming where the document says that an empty cell means all devices of the list.
	public const EVIDENCE = 160;
	// The pieces between hyphens of a word of a "fits" text that are looked up in their runs, and the words of a text that
	// are (listed(), VM-232); a longer text is not taken apart.
	private const PIECES = 8;
	private const WORDS = 12;
	// Why a row is held back; each has its text ITEMS_IMPORT_REASON_<reason>.
	public const REASONS = ['unclear', 'identifier', 'missing', 'ambiguous', 'identity', 'manufacturer', 'gtin', 'part_twice', 'device', 'fits_empty', 'device_missing', 'device_ambiguous', 'device_none', 'device_several', 'device_partial', 'fits_several', 'list_unclear', 'matrix_head', 'heading_none', 'heading_unclear'];
	public const SHOWN = 200;
	// The answers of a "recommended" column, compared without case (yes in Italian, English, German, French, Spanish, or a mark).
	private const YES = ['si', 'sì', 'sí', 'yes', 'y', 'ja', 'j', 'oui', 'x', '1', '●', '•', '✓', '✔'];
	private const NO = ['no', 'n', 'nein', 'non', '0', '-', '–'];
	private const IDENTIFIERS = ['sku', 'manufacturersku'];
	// The longest run of words of a description that is read as one name, such as "i-HWAK/V4+ 0121".
	private const RUN = 3;
	private const QUANTITY = 20;
	private const FILENAME = 150;
	private const TABLES = ['client', 'item', 'itemalias', 'itemrelation', 'productimportlog', 'productimportitem'];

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
			foreach($new as $relation) $relations->add($relation['device']['id'], $relation['itemid'], $plan['type'], '', '', $relation['note']);
			$items = array_merge(...array_map(static fn(array $relation): array => [$relation['device']['id'], $relation['itemid']], $new));
			$log = (new Items_Service_ImportLog($this->db, $this->clientId))->source($plan['document']['sha256'], 'relation', 'sourceParts', count($new), $items);
			return $plan['summary'] + ['log' => $log];
		});
	}

	private function plan(int $fileId, int $formatId, string $device, callable $text, string $lock): array
	{
		self::require();
		$formats = new Items_Service_SourceFormat();
		$format = $formats->rule($formatId, 'relation');
		$rule = $format['rule'];
		$mode = self::mode($rule);
		$document = $formats->document($fileId, $format);
		[$lines, $tables] = Items_Service_SourceFormat::lines($document['tables'], $rule, static fn(array $columns) => (bool)array_intersect_key($columns, array_flip(self::IDENTIFIERS)));
		if(!$lines) throw new DomainException('ITEMS_SOURCE_NO_TABLE');
		$identity = new Items_Service_ItemIdentity($this->db, $this->clientId);
		$chosen = null;
		if($mode === 'file') {
			if(trim($device) === '') throw new DomainException('ITEMS_SOURCE_RELATION_DEVICE');
			$chosen = $this->devices($identity, [trim($device)], $format['manufacturerid'], $lock)[trim($device)];
			if(isset($chosen['reason'])) throw new DomainException($chosen['reason'] === 'device_ambiguous' ? 'ITEMS_SOURCE_RELATION_DEVICE_AMBIGUOUS' : 'ITEMS_SOURCE_RELATION_DEVICE_MISSING');
		}
		// With devices as columns: per table read, the columns whose head names an item of the manufacturer; other heads
		// besides those of the rule are named as not read.
		[$matrix, $unread] = $mode === 'matrix' ? $this->matrix($identity, $document['tables'], $tables, $rule, $format['manufacturerid'], $lock) : [[], []];
		$held = []; $entries = []; $texts = [];
		$fitting = $mode === 'column' ? ($rule['fitting'] ?? []) : [];
		$all = in_array('all', $fitting, true);
		// With devices as columns, the heads of the rule by field and the tables in which a row repeated one (second head).
		$heads = $mode === 'matrix' ? array_map(static fn(array $texts): array => array_flip(array_map([Items_Service_SourceFormat::class, 'same'], $texts)), $rule['columns']) : [];
		$second = [];
		foreach($lines as $line) {
			$values = array_map('trim', $line['values']);
			// With an empty cell as all devices of the list, every device text of the list decides which those are, also of a row
			// held back (all()).
			if($all) $texts += array_fill_keys(self::split($values['fits'] ?? ''), true);
			$identifier = ($values['sku'] ?? '') !== '' ? $values['sku'] : ($values['manufacturersku'] ?? '');
			$row = ['line' => $line['line'], 'page' => $line['page'], 'identifier' => mb_substr($identifier, 0, 255)];
			$second[$line['table']] = ($second[$line['table']] ?? false) || (bool)array_filter($values, static fn(string $value, string $field): bool => $value !== '' && isset($heads[$field][Items_Service_SourceFormat::same($value)]), ARRAY_FILTER_USE_BOTH);
			if($second[$line['table']]) { $held[] = $row + ['reason' => 'matrix_head']; continue; }
			$reason = $line['unclear'] ? 'unclear' : ($identifier === '' ? 'identifier' : null);
			if($reason !== null) { $held[] = $row + ['reason' => $reason]; continue; }
			$quantity = self::quantity($values['quantity'] ?? '');
			// The devices of the row, each with its quantity: the one of the file, those the row names, or its marked columns.
			$fits = match($mode) {
				'file' => [$chosen['text'] => $quantity],
				'column' => array_fill_keys(self::split($values['fits'] ?? ''), $quantity),
				'matrix' => self::marks($document['tables'], $line, $matrix[$line['table']] ?? [], $quantity),
				'description' => ($values['devicetext'] ?? '') === '' ? [] : [$values['devicetext'] => $quantity],
				'heading' => ($line['heading'] ?? '') === '' ? [] : [$line['heading'] => $quantity],
			};
			foreach($fits as $name => $value) if($value === false) { $held[] = $row + ['reason' => 'unclear', 'fits' => (string)$name]; unset($fits[$name]); }
			$empty = !$fits && !array_filter($held, static fn(array $done) => $done['line'] === $line['line']);
			if(!$fits && !($empty && $all)) { if($mode !== 'file' && $empty) $held[] = $row + ['reason' => $mode === 'heading' ? 'heading_none' : 'fits_empty']; continue; }
			$texts += array_fill_keys(array_map('strval', array_keys($fits)), true);
			$entries[] = $row + ['sku' => $values['sku'] ?? '', 'manufacturersku' => $values['manufacturersku'] ?? '', 'gtin' => '', 'fits' => $fits, 'recommended' => self::recommended($values['recommended'] ?? '')]
				+ ($fits ? [] : ['all' => $quantity]);
		}
		$devices = match($mode) { 'file' => [$chosen['text'] => $chosen], 'column' => $this->listed($identity, array_keys($texts), $format['manufacturerid'], in_array('list', $fitting, true), $lock), 'matrix' => array_column(array_merge(...array_values(array_map('array_values', $matrix))), null, 'text'),
			'description' => $this->described($identity, array_keys($texts), $format['manufacturerid'], $rule['series'] ?? null, $lock), 'heading' => $this->headed($identity, array_keys($texts), $format['manufacturerid'], $lock) };
		$listed = $all ? self::all($devices, $document['partial']) : null;
		// Where a held row shows the device text: as "fits" before it, a description or section title as it stands, nothing with
		// one per file.
		$where = static fn(string $name): array => match($mode) { 'file' => [], 'description' => ['described' => mb_substr($name, 0, 255)], 'heading' => ['heading' => mb_substr($name, 0, 255)], default => ['fits' => $name] };
		['results' => $matches, 'items' => $found, 'keys' => $keys] = $identity->resolve($entries, $format['manufacturerid'], $lock);
		$groups = [];
		foreach($entries as $index => $entry) {
			$match = $matches[$index];
			$base = array_intersect_key($entry, array_flip(['line', 'page', 'identifier']));
			if($match['state'] !== 'unique') {
				$reason = ['new' => 'missing', 'ambiguous' => 'ambiguous'][$match['state']] ?? $match['reason'];
				$held[] = $base + ['reason' => $reason] + ($reason === 'ambiguous' ? ['items' => array_map(static fn($id) => ['id' => $id, 'sku' => (string)$found[$id]['sku']], $match['items'])] : []);
				continue;
			}
			// Each device of the part with its quantity and how it was read: as named, from a list joined by hyphens or as all
			// devices of the list for an empty cell (via).
			$targets = [];
			if(isset($entry['all'])) {
				if($listed === null) { $held[] = $base + ['reason' => 'list_unclear']; continue; }
				foreach($listed as $target) $targets[] = [$target['text'], $entry['all'], $target, ['all']];
			}
			foreach($entry['fits'] as $name => $quantity) {
				$name = (string)$name;
				$target = $mode === 'description' ? self::pick($devices[$name], $match['itemid'], $name) : $devices[$name];
				foreach($target['list'] ?? [$target] as $one) $targets[] = [$name, $quantity, $one, isset($target['list']) ? [$mode === 'heading' ? 'heading' : 'list', $name] : null];
			}
			foreach($targets as [$name, $quantity, $target, $via]) {
				$reason = $target['reason'] ?? ($target['id'] === $match['itemid'] ? 'device' : null);
				if($reason !== null) { $held[] = $base + ['reason' => $reason] + $where($via === null ? $name : $target['text']); continue; }
				$groups[$target['id'].':'.$match['itemid']][] = ['device' => $target, 'part' => $match['itemid'], 'quantity' => $quantity, 'via' => $via] + $entry;
			}
		}
		// An empty cell read as all devices is a meaning the rule assumes: the preview and the notes say where the document
		// states it, or that it rests on the confirmation.
		$assumed = isset($rule['evidence']) ? $text('ITEMS_SOURCE_RELATION_EVIDENCE', [$rule['evidence']]) : $text('ITEMS_SOURCE_RELATION_EVIDENCE_NONE');
		$existing = $this->existing(array_unique(array_map(static fn(array $group) => $group[0]['device']['id'], $groups)), $rule['type'], array_unique(array_map(static fn(array $group) => $group[0]['part'], $groups)), $lock);
		$name = mb_substr((string)$document['filename'], 0, self::FILENAME);
		$summary = ['rows' => count($lines), 'new' => 0, 'existing' => 0, 'duplicates' => 0, 'held' => 0, 'missing' => 0, 'devices' => 0];
		$relations = [];
		foreach($groups as $key => $group) {
			// Rows of one part of a device count once when they agree; with another quantity or recommendation none is chosen.
			if(count(array_unique(array_map(static fn(array $row) => json_encode([$row['quantity'], $row['recommended']], JSON_THROW_ON_ERROR), $group))) > 1) {
				foreach($group as $row) $held[] = array_intersect_key($row, array_flip(['line', 'page', 'identifier'])) + ['reason' => 'part_twice', 'lines' => array_values(array_diff(array_column($group, 'line'), [$row['line']]))]
					+ $where($row['device']['text']);
				continue;
			}
			$entry = $group[0];
			$id = $entry['part'];
			$note = implode(' · ', array_filter([$text('ITEMS_SOURCE_RELATION_NOTE', [$name, (int)$entry['page']]), $entry['quantity'] !== '' ? $text('ITEMS_SOURCE_RELATION_NOTE_QUANTITY', [$entry['quantity']]) : '',
				$entry['recommended'] ? $text('ITEMS_SOURCE_RELATION_NOTE_RECOMMENDED') : '', $entry['via'] ? $text('ITEMS_SOURCE_RELATION_VIA_'.$entry['via'][0], array_slice($entry['via'], 1)) : '',
				$entry['via'] === ['all'] ? $assumed : '']));
			$state = isset($existing[$key]) ? 'existing' : 'new';
			$summary[$state]++;
			$summary['duplicates'] += count($group) - 1;
			$relations[] = ['line' => $entry['line'], 'page' => $entry['page'], 'itemid' => $id, 'sku' => (string)$found[$id]['sku'], 'title' => (string)$found[$id]['title'], 'quantity' => $entry['quantity'],
				'recommended' => $entry['recommended'], 'note' => mb_substr($note, 0, 255), 'state' => $state, 'duplicates' => array_column(array_slice($group, 1), 'line'),
				'device' => array_intersect_key($entry['device'], array_flip(['id', 'sku', 'title']))] + ($entry['via'] ? ['via' => $entry['via']] : []);
		}
		usort($held, static fn(array $a, array $b) => [$a['line'], $a['fits'] ?? $a['described'] ?? $a['heading'] ?? ''] <=> [$b['line'], $b['fits'] ?? $b['described'] ?? $b['heading'] ?? '']);
		$summary['held'] = count($held);
		$summary['missing'] = count(array_filter($held, static fn(array $row) => $row['reason'] === 'missing'));
		$summary['devices'] = count(array_unique(array_column(array_column($relations, 'device'), 'id')));
		$context = ['format' => [$format['id'], $format['sha256']], 'version' => $document['versionid'], 'file' => $document['fileid'], 'partial' => $document['partial'], 'device' => $chosen, 'type' => $rule['type'],
			'devices' => $devices, 'unread' => $unread];
		$fingerprint = hash('sha256', json_encode([$context, $relations, $held, $tables, $summary, $existing, ...$keys], JSON_THROW_ON_ERROR));
		return ['summary' => $summary, 'mode' => $mode, 'device' => $chosen, 'type' => $rule['type'], 'unread' => $unread, 'relations' => array_slice($relations, 0, self::SHOWN), 'all' => $relations,
			'held' => array_slice($held, 0, self::SHOWN), 'heldcount' => count($held), 'tables' => $tables, 'partial' => $document['partial'],
			'assumed' => in_array(['all'], array_column($relations, 'via'), true) ? ['evidence' => $rule['evidence'] ?? null] : null,
			'rule' => ['id' => $format['id'], 'name' => $format['name'], 'revision' => $format['revision']], 'fingerprint' => $fingerprint, 'document' => $document];
	}

	// The items of the manufacturer that the texts name as devices, by text: by item number, else by manufacturer number or
	// model name (also written otherwise); a text naming none or several gives its reason (device_missing,
	// device_ambiguous). An item of another manufacturer is not the device of this document.
	private function devices(Items_Service_ItemIdentity $identity, array $texts, int $manufacturer, string $lock): array
	{
		$texts = array_values(array_unique(array_map('strval', $texts)));
		if(!$texts) return [];
		$bySku = $identity->resolve(array_map(static fn(string $text) => ['sku' => $text, 'manufacturersku' => '', 'gtin' => ''], $texts), $manufacturer, $lock);
		$byNumber = $identity->resolve(array_map(static fn(string $text) => ['sku' => '', 'manufacturersku' => $text, 'gtin' => ''], $texts), $manufacturer, $lock, []);
		$devices = [];
		foreach($texts as $index => $text) {
			$devices[$text] = ['reason' => 'device_missing'];
			foreach([$bySku, $byNumber] as $found) {
				$result = $found['results'][$index];
				if($result['state'] === 'ambiguous') { $devices[$text] = ['reason' => 'device_ambiguous']; break; }
				if($result['state'] !== 'unique') continue;
				$item = $found['items'][$result['itemid']];
				$devices[$text] = ['id' => (int)$result['itemid'], 'sku' => (string)$item['sku'], 'title' => (string)$item['title'], 'text' => $text];
				break;
			}
		}
		return $devices;
	}

	// The devices of the texts of a column "fits" (devices()); a text naming no item whose parts name several items of the
	// manufacturer joins several devices or a range, as "0140-0147" (DAT, HP.04), and holds back its part as such
	// (fits_several): it is not read which devices it means, unless $lists reads devices joined by hyphens (chain()). The
	// parts are the words between spaces, slashes and dashes other than the hyphen (spaces around a hyphen do not count), and
	// each run of their pieces between hyphens, so that "FH-12-FH-15" names FH-12 and FH-15; of at most WORDS words.
	private function listed(Items_Service_ItemIdentity $identity, array $texts, int $manufacturer, bool $lists, string $lock): array
	{
		$devices = $this->devices($identity, $texts, $manufacturer, $lock);
		$parts = [];
		foreach($devices as $text => $device) if(($device['reason'] ?? '') === 'device_missing') {
			$words = array_filter(preg_split('/[\s\/‐‑–—]+/u', self::hyphens((string)$text)) ?: [], 'strlen');
			if(count($words) > self::WORDS) continue;
			foreach($words as $word) {
				$pieces = array_slice(explode('-', $word), 0, self::PIECES);
				for($start = 0; $start < count($pieces); $start++) for($end = $start; $end < count($pieces); $end++) $parts[$text][] = implode('-', array_slice($pieces, $start, $end - $start + 1));
			}
			$parts[$text] = array_values(array_unique(array_filter($parts[$text] ?? [], 'strlen')));
		}
		$found = $this->devices($identity, $parts ? array_merge(...array_values($parts)) : [], $manufacturer, $lock);
		foreach($parts as $text => $list) if(count(array_unique(array_filter(array_map(static fn(string $part) => $found[$part]['id'] ?? null, $list)))) > 1)
			$devices[$text] = ($lists ? self::chain((string)$text, $found) : null) ?? ['reason' => 'fits_several'];
		return $devices;
	}

	// A text with the spaces around its hyphens removed, as "0140 - 0147" is written for "0140-0147".
	private static function hyphens(string $text): string
	{
		return (string)preg_replace('/\s*-\s*/u', '-', trim($text));
	}

	// The devices a text names when it joins them by hyphens only ("0140-0147", "FH-12-FH-15"), each of its pieces part of
	// exactly one name of a device of $found (the runs listed() looked up) and in only one way: ['list' => devices by id,
	// 'text'], else null. Another sign between them (a dash for a range, a slash, a space), a piece naming no device or two
	// ways of reading the pieces give null: the part is held back.
	private static function chain(string $text, array $found): ?array
	{
		$text = self::hyphens($text);
		$pieces = explode('-', $text);
		if(preg_match('/[\s\/‐‑–—]/u', $text) || count($pieces) < 2 || count($pieces) > self::PIECES || in_array('', $pieces, true)) return null;
		$covers = [];
		$walk = static function(int $start, array $taken) use (&$walk, &$covers, $pieces, $found): void {
			if($start === count($pieces)) { $covers[] = $taken; return; }
			for($end = $start; $end < count($pieces); $end++) if(isset($found[$run = implode('-', array_slice($pieces, $start, $end - $start + 1))]['id'])) $walk($end + 1, [...$taken, $found[$run]]);
		};
		$walk(0, []);
		$list = count($covers) === 1 ? array_column($covers[0], null, 'id') : [];
		if(count($list) < 2) return null;
		ksort($list);
		return ['list' => array_values($list), 'text' => $text];
	}

	// All devices of the list for an empty cell (all): those its device texts name, by id, when each names one device or a
	// list of them; a text naming none or several, or a file read only in part, leaves them unclear (null).
	private static function all(array $devices, bool $partial): ?array
	{
		$all = [];
		foreach($devices as $device) {
			if(isset($device['reason'])) return null;
			foreach($device['list'] ?? [$device] as $one) $all[$one['id']] = $one;
		}
		if($partial || !$all) return null;
		ksort($all);
		return array_values($all);
	}

	// The device columns of the tables read under a rule with devices as columns: [table => [column => device]], and the
	// other heads besides those of the rule, which name no single item of the manufacturer and are not read.
	private function matrix(Items_Service_ItemIdentity $identity, array $read, array $tables, array $rule, int $manufacturer, string $lock): array
	{
		$known = [];
		foreach($rule['columns'] as $headers) foreach($headers as $header) $known[Items_Service_SourceFormat::same($header)] = true;
		$used = array_column(array_filter($tables, static fn(array $table) => $table['state'] === 'used'), 'table');
		$heads = [];
		foreach($read as $table) if(in_array((int)$table['table'], $used, true)) foreach($table['columns'] as $column) {
			$title = trim((string)preg_replace('/\s+/u', ' ', (string)$column['title']));
			if($title !== '' && !isset($known[Items_Service_SourceFormat::same($title)])) $heads[(int)$table['table']][(int)$column['column']] = $title;
		}
		$devices = $this->devices($identity, $heads ? array_merge(...array_values(array_map('array_values', $heads))) : [], $manufacturer, $lock);
		$matrix = []; $unread = [];
		foreach($heads as $table => $columns) foreach($columns as $column => $title) {
			if(isset($devices[$title]['id'])) $matrix[$table][$column] = $devices[$title];
			else $unread[$title] = true;
		}
		return [$matrix, array_keys($unread)];
	}

	// What each text naming the devices of its part among other words names (P-D3), by text: the items of the manufacturer
	// that runs of 1 to RUN whole words name uniquely ('unique', id => true), the item sets of runs naming several items
	// ('ambiguous') and the items a part of a word names ('partial', id => true), as of "0121" in "0121–0161"; 'items' holds
	// the items read. The words are those between spaces, without the punctuation around them (an inch sign after a digit
	// stays). A run is read as an item number and as a manufacturer number (also written otherwise), as written, and as a
	// model name of the rule's series if it has one, else of the manufacturer. A run with a word of a measure
	// (Items_Service_AttributeUnits::measures(), user 31.12.: "Dichtung 25 mm", "DN 25", "2,5 mm²") is never a model name
	// and names a number only exactly as written; without a series a run of digits only is no model name (KO: "25").
	// pick() decides.
	private function described(Items_Service_ItemIdentity $identity, array $texts, int $manufacturer, ?int $series, string $lock): array
	{
		$digits = static fn(string $name): bool => (bool)preg_match('/^[\d\s.,\/\-‐‑–—]+$/uD', $name);
		$named = $runs = [];
		foreach($texts as $text) {
			$words = self::words((string)$text);
			$measures = Items_Service_AttributeUnits::measures($words);
			// Each name with whether it may be a model name here and whether it is part of a measure; the parts of a word only to
			// find names within it.
			$found = ['unique' => [], 'partial' => []];
			foreach($words as $start => $word) {
				for($length = 1; $length <= self::RUN && $start + $length <= count($words); $length++) {
					$run = implode(' ', array_slice($words, $start, $length));
					$measure = (bool)array_intersect_key($measures, array_flip(range($start, $start + $length - 1)));
					$found['unique'][] = [$run, !$measure && ($series !== null || !$digits($run)), $measure];
				}
				$split = array_values(array_filter(preg_split('/[-‐‑–—\/]+/u', $word) ?: [], 'strlen'));
				if(count($split) > 1) foreach($split as $part) $found['partial'][] = [$part, !isset($measures[$start]) && ($series !== null || !$digits($part)), isset($measures[$start])];
			}
			$runs[(string)$text] = $found;
		}
		$names = array_values(array_unique(array_merge([], ...array_map(static fn(array $found): array => array_column(array_merge($found['unique'], $found['partial']), 0), array_values($runs)))));
		$models = array_values(array_unique(array_merge([], ...array_map(static fn(array $found): array => array_column(array_filter(array_merge($found['unique'], $found['partial']), static fn(array $name): bool => $name[1]), 0), array_values($runs)))));
		$read = $items = [];
		foreach([['sku', $names, null], ['manufacturersku', $names, null], ['model', $models, ['series' => $series]]] as [$field, $list, $model]) {
			if(!$list) continue;
			$result = $identity->resolve(array_map(static fn(string $name): array => [$field => $name] + ['sku' => '', 'manufacturersku' => '', 'gtin' => ''], $list), $manufacturer, $lock, $model);
			foreach($list as $index => $name) $read[$field][$name] = $result['results'][$index] + ['items' => []];
			$items += $result['items'];
		}
		// Only items of the manufacturer: an item number of an item without manufacturer names no device in free text.
		$own = static fn(int $id): bool => (int)($items[$id]['manufacturerid'] ?? 0) === $manufacturer;
		foreach($runs as $text => $found) {
			$entry = ['unique' => [], 'ambiguous' => [], 'partial' => [], 'items' => []];
			foreach($found as $kind => $list) foreach($list as [$name, $model, $measure]) foreach(array_merge([$read['sku'][$name], $read['manufacturersku'][$name]], $model ? [$read['model'][$name]] : []) as $result) {
				if($measure && isset($result['via'])) continue;
				if($result['state'] === 'unique' && $own((int)$result['itemid'])) $entry[$kind][(int)$result['itemid']] = true;
				elseif($result['state'] === 'ambiguous' && $kind === 'unique' && ($ids = array_values(array_filter(array_map('intval', $result['items']), $own)))) $entry['ambiguous'][] = $ids;
			}
			foreach(array_merge(array_keys($entry['unique'] + $entry['partial']), ...$entry['ambiguous']) as $id) if(isset($items[$id])) $entry['items'][$id] = $items[$id];
			ksort($entry['unique']); ksort($entry['partial']); ksort($entry['items']);
			$named[$text] = $entry;
		}
		return $named;
	}

	// The words of a text between spaces, without the punctuation around them; an inch sign after a digit stays.
	private static function words(string $text): array
	{
		return array_values(array_filter(array_map(static fn(string $word): string => (string)preg_replace(['/^[\p{Ps}\p{Pi}"\',;:!?]+/u', '/(?<!\d)["\']+$|[\p{Pe}\p{Pf},;:!?.]+$/u'], '', $word),
			preg_split('/\s+/u', $text) ?: []), 'strlen'));
	}

	// The devices each section title names (form C), by title: the items of the manufacturer its words name as a description
	// does (described(), without series), and the devices a word joins by hyphens as a list of them (chain(), as "Mod.
	// 0140-0147-0260"), as ['list' => devices by id] with the title as their text. A title naming no item gives
	// heading_none. One naming an item in a way not read as such (a range "0140–0147" or "FH-12–FH-15", a piece of a word)
	// or with a run naming several items names its devices not clearly (heading_unclear): its rows are held back.
	private function headed(Items_Service_ItemIdentity $identity, array $texts, int $manufacturer, string $lock): array
	{
		$texts = array_values(array_unique(array_map('strval', $texts)));
		$plain = array_combine($texts, array_map([self::class, 'hyphens'], $texts));
		$named = $this->described($identity, array_values(array_unique($plain)), $manufacturer, null, $lock);
		// The runs of each word: its pieces between dashes and slashes, and the runs of their parts between hyphens.
		$words = []; $lookup = [];
		foreach($plain as $text => $clean) foreach(self::words($clean) as $word) {
			$runs = [];
			foreach(preg_split('/[\/‐‑–—]+/u', $word) ?: [] as $segment) {
				$pieces = array_slice(explode('-', $segment), 0, self::PIECES);
				for($start = 0; $start < count($pieces); $start++) for($end = $start; $end < count($pieces); $end++) $runs[] = implode('-', array_slice($pieces, $start, $end - $start + 1));
			}
			$words[$text][$word] = array_values(array_unique(array_filter($runs, 'strlen')));
			$lookup = array_merge($lookup, $words[$text][$word]);
		}
		$found = $this->devices($identity, array_values(array_unique($lookup)), $manufacturer, $lock);
		// Only items of the manufacturer name a device in a title, as in a description.
		$ids = array_values(array_filter(array_map(static fn(array $device): int => (int)($device['id'] ?? 0), $found)));
		$own = $ids ? array_flip(array_map('intval', $this->db->fetchCol('SELECT id FROM item WHERE clientid = ? AND manufacturerid = ? AND id IN ('.implode(', ', $ids).')'.$lock, [$this->clientId, $manufacturer]))) : [];
		foreach($found as $run => $device) if(isset($device['id']) && !isset($own[$device['id']])) unset($found[$run]);
		$headings = [];
		foreach($plain as $text => $clean) {
			$entry = $named[$clean];
			$list = $mentioned = [];
			$unclear = (bool)$entry['ambiguous'];
			foreach(array_keys($entry['unique']) as $id) $list[$id] = ['id' => $id, 'sku' => (string)$entry['items'][$id]['sku'], 'title' => (string)$entry['items'][$id]['title']];
			foreach($words[$text] ?? [] as $word => $runs) {
				foreach(self::chain((string)$word, $found)['list'] ?? [] as $device) $list[$device['id']] = array_intersect_key($device, array_flip(['id', 'sku', 'title']));
				foreach($runs as $run) if(isset($found[$run]['id'])) $mentioned[$found[$run]['id']] = true; elseif(($found[$run]['reason'] ?? '') === 'device_ambiguous') $unclear = true;
			}
			ksort($list);
			$headings[$text] = $unclear || array_diff_key($entry['partial'], $list) || array_diff_key($mentioned, $list) ? ['reason' => 'heading_unclear']
				: ($list ? ['list' => array_map(static fn(array $device): array => $device + ['text' => $text], array_values($list))] : ['reason' => 'heading_none']);
		}
		return $headings;
	}

	// The device of part $part that a text names (described()), or the reason it is held: the part itself is never its own
	// device; an item only part of a word names (such as a range) holds it back (device_partial), as do several items
	// (device_several), a run naming several items of which none is the one named (device_ambiguous), or none (device_none).
	private static function pick(array $named, int $part, string $text): array
	{
		$unique = array_diff(array_keys($named['unique']), [$part]);
		$sets = array_map(static fn(array $ids): array => array_values(array_diff($ids, [$part])), $named['ambiguous']);
		foreach($sets as $ids) if(count($ids) === 1) $unique[] = $ids[0];
		$unique = array_values(array_unique($unique));
		if(array_diff(array_keys($named['partial']), $unique, [$part])) return ['reason' => 'device_partial'];
		if(count($unique) > 1) return ['reason' => 'device_several'];
		if(!$unique) return ['reason' => array_filter($sets, static fn(array $ids): bool => count($ids) > 1) ? 'device_ambiguous' : 'device_none'];
		foreach($sets as $ids) if(count($ids) > 1 && !in_array($unique[0], $ids, true)) return ['reason' => 'device_ambiguous'];
		$item = $named['items'][$unique[0]];
		return ['id' => $unique[0], 'sku' => (string)$item['sku'], 'title' => (string)$item['title'], 'text' => $text];
	}

	// The marked devices of a row of a matrix, device text => quantity: a number is the quantity, a mark (x, ●, yes) takes
	// the quantity of the row, an empty cell or a no names no device; anything else, or a cell not read for sure, is
	// false (unclear).
	private static function marks(array $read, array $line, array $columns, string $quantity): array
	{
		$cells = [];
		foreach($read as $table) if((int)$table['table'] === $line['table']) foreach($table['rows'] as $row) if((int)$row['row'] === $line['row']) foreach($row['cells'] as $cell) if($cell['column'] !== null) $cells[(int)$cell['column']] = $cell;
		$fits = [];
		foreach($columns as $column => $device) {
			$cell = $cells[$column] ?? null;
			$value = trim((string)($cell['text'] ?? ''));
			if($value === '') continue;
			if($cell['state'] !== 'ok') { $fits[$device['text']] = false; continue; }
			if(preg_match('/^\d{1,6}(?:[.,]\d{1,3})?$/D', $value)) { if((float)str_replace(',', '.', $value) > 0) $fits[$device['text']] = $value; continue; }
			$mark = self::recommended($value);
			if($mark === true) $fits[$device['text']] = $quantity;
			elseif($mark === null) $fits[$device['text']] = false;
		}
		return $fits;
	}

	// The devices a "fits" cell names: separated by comma, semicolon, a line break or a slash between spaces; a slash
	// within a number keeps the number whole.
	private static function split(string $value): array
	{
		return array_values(array_unique(array_filter(array_map(static fn(string $part) => mb_substr(trim($part), 0, 255), preg_split('/\s*[,;\n]\s*|\s+\/\s+/u', $value) ?: []), 'strlen')));
	}

	// A quantity cell as text, empty when longer than QUANTITY or with control characters.
	private static function quantity(string $value): string
	{
		$value = (string)preg_replace('/\s+/u', ' ', trim($value));
		return mb_strlen($value) <= self::QUANTITY && !preg_match('/[\x00-\x1f\x7f]/', $value) ? $value : '';
	}

	/**
	 * Where a relation rule finds the devices: one per file (file), a column of the rows (column), a text of the rows naming
	 * them (description) or columns (matrix).
	 */
	public static function mode(array $rule): string
	{
		return isset($rule['columns']['fits']) ? 'column' : (isset($rule['columns']['devicetext']) ? 'description' : ($rule['devices'] ?? 'file'));
	}

	// The relations of the type that exist between the devices and the parts ("device:part" => true).
	private function existing(array $devices, string $type, array $parts, string $lock): array
	{
		if(!$devices || !$parts) return [];
		$rows = $this->db->fetchAll('SELECT itemid, relateditemid FROM itemrelation WHERE clientid = '.$this->clientId.' AND type = '.$this->db->quote($type).' AND deleted = 0'
			.$this->db->quoteInto(' AND itemid IN (?)', array_map('intval', array_values($devices))).$this->db->quoteInto(' AND relateditemid IN (?)', array_map('intval', array_values($parts))).' ORDER BY itemid, relateditemid'.$lock);
		$existing = [];
		foreach($rows as $row) $existing[(int)$row['itemid'].':'.(int)$row['relateditemid']] = true;
		return $existing;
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
