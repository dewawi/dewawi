<?php

// New items proposed from rows of a read manufacturer document that match no item (Items_Service_SourceItems::newRows(),
// ItemIdentity state new; ambiguous rows and conflicts never get here). Nothing is invented and nothing is created before
// the collective confirmation:
// - The item number is the row's own number. A row with only the manufacturer number takes it as item number only when the
//   user chooses so for this takeover; otherwise it stays listed as without item number. A number that is already an item
//   number or a former number (alias) of another item, or a GTIN another item carries, is held back, never made unique.
// - Rows of one item number with the same values count once; with other values they are all held back.
// - A new item gets the fields read from the document, the manufacturer of the rule, the category and tax rate the user
//   chooses once for all proposals, the status in development and no shop release; stock, suppliers and prices stay empty.
//   A technical group chosen as well lets the next preview of the document take over their data sheet values; without one
//   the items get none. Rows meant for another group are created in a further run, as the rows not taken stay proposed.
//   Each field taken from the document is recorded in sourcejobvalue like the fields of existing items.
final class Items_Service_SourceNewItems
{
	// Why a row gets no proposal; each has its text ITEMS_SOURCE_NEW_REASON_<reason>.
	public const REASONS = ['nosku', 'title', 'sku_taken', 'gtin_taken', 'duplicate_identity'];
	public const SHOWN = 200;
	private const TABLES = ['client', 'item', 'itemalias', 'sourcejobvalue', 'category', 'taxrate'];
	private const CHUNK = 500;

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private Items_Model_DbTable_Item $items;
	private ?Closure $reader;

	// $reader replaces the reading of the document (fileId, formatId, lock) => newRows() in tests only.
	public function __construct(?Closure $reader = null)
	{
		$this->reader = $reader;
		$this->items = new Items_Model_DbTable_Item();
		$this->db = $this->items->getAdapter();
		$this->clientId = $this->items->getClientId();
	}

	// Creating items from a document needs the rights to add and to edit items.
	public static function allowed(): bool
	{
		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		return $permission->hasPermission('items', 'item', 'add') && $permission->hasPermission('items', 'item', 'edit');
	}

	/**
	 * The proposals for file $fileId under rule $formatId; nothing is written: proposals (line, page, sku, fields, duplicate
	 * lines), held (line, page, identifier, reason, other lines or items), choice (whether rows with only a manufacturer number
	 * exist), usemanufacturersku, summary, the categories and tax rates to choose from and the fingerprint.
	 */
	public function preview(int $fileId, int $formatId, bool $useManufacturerSku): array
	{
		self::require();
		$plan = $this->plan($this->rows($fileId, $formatId, false), $useManufacturerSku, false);
		return ['proposals' => array_slice($plan['proposals'], 0, self::SHOWN), 'held' => array_slice($plan['held'], 0, self::SHOWN), 'usemanufacturersku' => $useManufacturerSku] + $this->options()
			+ array_diff_key($plan, ['proposals' => true, 'held' => true]);
	}

	/**
	 * Creates the reviewed proposals: $choice holds catid (an active item category), taxid (a tax rate of the tenant),
	 * optionally techgroupid (an active technical group), usemanufacturersku and take (the lines of the proposals to create). The same plan under the import lock must give
	 * $fingerprint.
	 */
	public function create(int $fileId, int $formatId, array $choice, string $fingerprint): array
	{
		self::require();
		$catid = self::id($choice['catid'] ?? null);
		$taxid = self::id($choice['taxid'] ?? null);
		$techgroupid = self::id($choice['techgroupid'] ?? null);
		if(!$catid || !$taxid || ($techgroupid === 0 && !in_array($choice['techgroupid'] ?? '', ['', null], true))) throw new InvalidArgumentException('ITEMS_SOURCE_NEW_REQUIRED');
		$take = array_map('intval', array_filter((array)($choice['take'] ?? []), static fn($line) => is_scalar($line) && preg_match('/^\d{1,9}$/D', (string)$line)));
		return Items_Service_CsvImport::transaction($this->db, $this->clientId, self::TABLES, function() use ($fileId, $formatId, $choice, $fingerprint, $catid, $taxid, $techgroupid, $take) {
			$this->db->fetchOne('SELECT id FROM client WHERE id = ? FOR UPDATE', [$this->clientId]);
			$source = $this->rows($fileId, $formatId, true);
			$plan = $this->plan($source, !empty($choice['usemanufacturersku']), true);
			if(!hash_equals($plan['fingerprint'], $fingerprint)) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
			if(!$this->db->fetchOne("SELECT id FROM category WHERE clientid = ? AND id = ? AND type = 'item' AND activated = 1 AND deleted = 0 FOR UPDATE", [$this->clientId, $catid])
				|| !$this->db->fetchOne('SELECT id FROM taxrate WHERE clientid = ? AND id = ? AND deleted = 0 FOR UPDATE', [$this->clientId, $taxid])
				|| ($techgroupid && !$this->db->fetchOne("SELECT id FROM category WHERE clientid = ? AND id = ? AND type = 'technical' AND activated = 1 AND deleted = 0 FOR UPDATE", [$this->clientId, $techgroupid]))) throw new InvalidArgumentException('ITEMS_SOURCE_NEW_REQUIRED');
			$proposals = array_values(array_filter($plan['proposals'], static fn(array $proposal) => in_array($proposal['line'], $take, true)));
			if(!$proposals) throw new InvalidArgumentException('ITEMS_SOURCE_NOTHING');
			$rows = array_map(static fn(array $proposal) => ['_line' => $proposal['line'], 'sku' => $proposal['sku']] + $proposal['fields'] + ['manufacturerid' => (string)$source['manufacturerid'],
				'catid' => (string)$catid, 'taxid' => (string)$taxid, 'lifecycle' => 'in_development', 'shopenabled' => '0'], $proposals);
			$identities = [];
			$result = $this->items->saveImport($this->items->prepareImport($rows, [], null, null, false, [], false), $rows, $identities);
			if($result['created'] !== count($rows)) throw new RuntimeException('Source items were not all created');
			// The import takes a technical group only by its path; the group checked above is set on the items just created. Each
			// of them must carry it afterwards, else the whole takeover is rolled back (VM-147); counted from the rows, as the
			// update counts only rows it changed.
			$ids = array_map(static fn(array $proposal) => $identities[$proposal['sku']], $proposals);
			if($techgroupid) {
				$this->db->update('item', ['techgroupid' => $techgroupid], ['clientid = ?' => $this->clientId, 'id IN (?)' => $ids]);
				if((int)$this->db->fetchOne($this->db->quoteInto('SELECT COUNT(*) FROM item WHERE id IN (?)', $ids).' AND clientid = ? AND techgroupid = ?', [$this->clientId, $techgroupid]) !== count($proposals))
					throw new RuntimeException('The technical group was not set on all new items');
			}
			$now = date('Y-m-d H:i:s');
			$user = (int)((array)Zend_Registry::get('User'))['id'];
			foreach($proposals as $proposal) foreach($proposal['fields'] as $field => $value) $this->db->insert('sourcejobvalue', ['clientid' => $this->clientId, 'jobid' => $source['document']['jobid'],
				'fileid' => $source['document']['fileid'], 'itemid' => $identities[$proposal['sku']], 'field' => $field, 'value' => $value, 'page' => $proposal['page'] ?: null, 'created' => $now, 'createdby' => $user]);
			return ['created' => count($proposals), 'skipped' => count($plan['proposals']) - count($proposals), 'held' => count($plan['held'])];
		});
	}

	// The rows without an item of the file, read by the item fields of the rule (Items_Service_SourceItems::newRows()).
	private function rows(int $fileId, int $formatId, bool $lock): array
	{
		return $this->reader ? ($this->reader)($fileId, $formatId, $lock) : (new Items_Service_SourceItems())->newRows($fileId, $formatId, $lock);
	}

	// $source: new (line, page, sku, manufacturersku, gtin, values), manufacturerid, document and context of the reading.
	private function plan(array $source, bool $useManufacturerSku, bool $lock): array
	{
		$held = []; $groups = []; $choice = false;
		foreach($source['new'] as $row) {
			$number = trim((string)$row['manufacturersku']);
			$sku = trim((string)$row['sku']);
			if($sku === '' && $number !== '') $choice = true;
			if($sku === '' && $useManufacturerSku) $sku = $number;
			$entry = ['line' => (int)$row['line'], 'page' => (int)$row['page'], 'identifier' => $sku !== '' ? $sku : $number];
			if($sku === '') { $held[] = $entry + ['reason' => 'nosku']; continue; }
			if(trim((string)($row['values']['title'] ?? '')) === '') { $held[] = $entry + ['reason' => 'title']; continue; }
			// Only the fields read; the manufacturer number of the row stays the manufacturer number.
			$fields = array_filter(array_map('strval', $row['values']), static fn(string $value) => $value !== '') + array_filter(['manufacturersku' => $number], 'strlen');
			ksort($fields);
			$groups[mb_strtolower($sku)][] = $entry + ['sku' => $sku, 'fields' => $fields];
		}
		$taken = $this->taken(array_column(array_column($groups, 0), 'sku'), array_filter(array_map(static fn(array $group) => $group[0]['fields']['gtin'] ?? '', $groups), 'strlen'), $lock);
		$proposals = [];
		foreach($groups as $key => $group) {
			$first = $group[0];
			$plain = array_intersect_key($first, array_flip(['line', 'page', 'identifier']));
			if(count(array_unique(array_map(static fn(array $row) => json_encode($row['fields'], JSON_THROW_ON_ERROR), $group))) > 1) {
				foreach($group as $row) $held[] = array_intersect_key($row, $plain) + ['reason' => 'duplicate_identity', 'lines' => array_values(array_diff(array_column($group, 'line'), [$row['line']]))];
				continue;
			}
			$reason = isset($taken['sku'][$key]) ? 'sku_taken' : (isset($first['fields']['gtin']) && isset($taken['gtin'][ltrim($first['fields']['gtin'], '0')]) ? 'gtin_taken' : null);
			if($reason !== null) {
				foreach($group as $row) $held[] = array_intersect_key($row, $plain) + ['reason' => $reason, 'items' => $reason === 'sku_taken' ? $taken['sku'][$key] : $taken['gtin'][ltrim($first['fields']['gtin'], '0')]];
				continue;
			}
			$proposals[] = ['line' => $first['line'], 'page' => $first['page'], 'sku' => $first['sku'], 'fields' => $first['fields'], 'duplicates' => array_column(array_slice($group, 1), 'line')];
		}
		usort($held, static fn(array $a, array $b) => $a['line'] <=> $b['line']);
		usort($proposals, static fn(array $a, array $b) => $a['line'] <=> $b['line']);
		$summary = ['rows' => count($source['new']), 'proposals' => count($proposals), 'held' => count($held)];
		foreach(self::REASONS as $reason) $summary[$reason] = count(array_filter($held, static fn(array $row) => $row['reason'] === $reason));
		$fingerprint = hash('sha256', json_encode([$source['context'], $source['manufacturerid'], $useManufacturerSku, $proposals, $held, $taken], JSON_THROW_ON_ERROR));
		return ['proposals' => $proposals, 'held' => $held, 'choice' => $choice, 'summary' => $summary, 'fingerprint' => $fingerprint];
	}

	// Item numbers (lower case) and GTINs (without leading zeros) the tenant already uses, with the SKUs of those items: item
	// numbers of items, former numbers (aliases of type sku) and the GTINs of items.
	private function taken(array $skus, array $gtins, bool $lock): array
	{
		$taken = ['sku' => [], 'gtin' => []];
		$lock = $lock ? ' FOR UPDATE' : '';
		foreach(array_chunk(array_values(array_unique($skus)), self::CHUNK) as $chunk) {
			$rows = array_merge($this->db->fetchAll($this->db->quoteInto('SELECT i.sku AS hit, i.id, i.sku FROM item i WHERE i.clientid = '.$this->clientId.' AND i.deleted = 0 AND i.sku IN (?)', $chunk).$lock),
				$this->db->fetchAll($this->db->quoteInto('SELECT a.value AS hit, i.id, i.sku FROM itemalias a JOIN item i ON i.clientid = a.clientid AND i.id = a.itemid AND i.deleted = 0 WHERE a.clientid = '.$this->clientId." AND a.deleted = 0 AND a.type = 'sku' AND a.value IN (?)", $chunk).$lock));
			foreach($rows as $row) $taken['sku'][mb_strtolower(trim($row['hit']))][(int)$row['id']] = ['id' => (int)$row['id'], 'sku' => (string)$row['sku']];
		}
		// A GTIN is compared without leading zeros, as stored with 8, 12, 13 or 14 digits; read without a row lock, as GTIN has no
		// index and a scan would lock the tenant's items (the fingerprint still notices a change since the preview).
		$plain = array_values(array_unique(array_map(static fn(string $gtin) => ltrim($gtin, '0'), $gtins)));
		$forms = [];
		foreach($plain as $gtin) foreach([strlen($gtin), 8, 12, 13, 14] as $length) $forms[] = str_pad($gtin, $length, '0', STR_PAD_LEFT);
		$forms = array_values(array_unique($forms));
		foreach(array_chunk($forms, self::CHUNK) as $chunk) foreach($this->db->fetchAll($this->db->quoteInto('SELECT i.gtin, i.id, i.sku FROM item i WHERE i.clientid = '.$this->clientId.' AND i.deleted = 0 AND i.gtin IN (?)', $chunk)) as $row) {
			$taken['gtin'][ltrim(trim((string)$row['gtin']), '0')][(int)$row['id']] = ['id' => (int)$row['id'], 'sku' => (string)$row['sku']];
		}
		foreach($taken as &$map) { foreach($map as &$list) { ksort($list); $list = array_values($list); } unset($list); ksort($map); }
		unset($map);
		return $taken;
	}

	// The active item categories and technical groups (id => path) and tax rates (id => label) of the tenant that owns the items.
	private function options(): array
	{
		$category = (new Application_Model_DbTable_Category())->setClientId($this->clientId);
		$categories = $category->getSelectOptions('item');
		$techgroups = array_map(static fn(array $group) => (string)$group['breadcrumb'], $category->getCategories('technical'));
		$taxrates = [];
		foreach($this->db->fetchAll('SELECT id, name, rate FROM taxrate WHERE clientid = ? AND deleted = 0 ORDER BY ordering, id', [$this->clientId]) as $rate) {
			$label = Zend_Locale_Format::toNumber((float)$rate['rate'], ['locale' => Zend_Registry::get('Zend_Locale')]).' %';
			$taxrates[(int)$rate['id']] = trim((string)$rate['name']) !== '' ? $rate['name'].' ('.$label.')' : $label;
		}
		return ['categories' => $categories, 'techgroups' => $techgroups, 'taxrates' => $taxrates];
	}

	private static function id($value): int
	{
		return is_scalar($value) && preg_match('/^[1-9]\d{0,9}$/D', (string)$value) ? (int)$value : 0;
	}

	private static function require(): void
	{
		if(!self::allowed()) throw new DomainException('MESSAGES_ACCESS_DENIED');
	}
}
