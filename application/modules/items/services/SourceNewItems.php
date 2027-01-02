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
// - Models of a table of the attribute rule that name no item (Items_Service_SourceAttributeImport::newModels(), P-C) are
//   proposed the same way: by their item number, or their manufacturer number by the same choice, titled with the series
//   of the rule and the number and assigned to that series. A model named only by its size or model name gets an item
//   number only when the user chooses so for this takeover and the rule names a series: series, '-' and the name; the name
//   stays the model name and becomes the item's alias of type model, by which the next reading finds it. Otherwise, under a
//   rule with a series, it is held back like a row without number; under a rule without a series it is proposed with an
//   empty item number (enter), taken only once the user enters one, and keeps its name as alias the same way. A model whose number a row of the item rule also names is proposed by that row
//   only. Models the manufacturer's items, their series and aliases already name never get here (ItemIdentity).
// - Each proposed item number can be changed before the confirmation. A number entered that is not usable, that another
//   item or a former number carries, that is missing for a model to enter or that the confirmation uses twice refuses the whole confirmation with those rows
//   named, nothing created; an entered number is not recorded as read from the document.
final class Items_Service_SourceNewItems
{
	// Why a row gets no proposal; each has its text ITEMS_SOURCE_NEW_REASON_<reason>.
	public const REASONS = ['nosku', 'title', 'unclear', 'value', 'sku_taken', 'gtin_taken', 'duplicate_identity'];
	public const SHOWN = 200;
	private const TABLES = ['client', 'item', 'itemalias', 'sourcejobvalue', 'category', 'taxrate', 'productimportlog', 'productimportitem'];
	private const CHUNK = 500;

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private Items_Model_DbTable_Item $items;
	private ?Closure $reader;
	private ?Closure $models;

	// $reader and $models replace the reading of the document (fileId, formatId, lock) => newRows() and newModels() in tests only.
	public function __construct(?Closure $reader = null, ?Closure $models = null)
	{
		$this->reader = $reader;
		$this->models = $models;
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
	 * The proposals for file $fileId from the rows of item rule $formatId and the models of attribute rule $modelFormatId
	 * (each optional); nothing is written: proposals (line, page, sku, fields, duplicate lines; of a model its number model
	 * and cell instead of the line), held (line or model and cell, page, identifier, reason, other lines or items), choice
	 * (whether numbers with only a manufacturer number exist), usemanufacturersku, summary, the categories and tax rates to
	 * choose from, modelrule ($modelFormatId), buildsku, buildable with example (whether model names can become item numbers
	 * and how the first would read) and the fingerprint. Each proposal has its key for the choice of the confirmation.
	 */
	public function preview(int $fileId, ?int $formatId, bool $useManufacturerSku, ?int $modelFormatId = null, bool $buildSku = false): array
	{
		self::require();
		$plan = $this->plan($this->rows($fileId, $formatId, false), $this->newModels($fileId, $modelFormatId, false), $useManufacturerSku, $buildSku, false);
		return ['proposals' => array_slice($plan['proposals'], 0, self::SHOWN), 'held' => array_slice($plan['held'], 0, self::SHOWN), 'usemanufacturersku' => $useManufacturerSku, 'modelrule' => $modelFormatId, 'buildsku' => $buildSku] + $this->options()
			+ array_diff_key($plan, ['proposals' => true, 'held' => true, 'document' => true]);
	}

	/**
	 * Creates the reviewed proposals: $choice holds catid (an active item category), taxid (a tax rate of the tenant),
	 * optionally techgroupid (an active technical group), usemanufacturersku, buildsku, take (the lines of the proposals to
	 * create), models (the numbers of the model proposals to create) and sku (key => item number entered). The same plan,
	 * read again under the import lock, must give $fingerprint: only proposals of that reading are created. Numbers entered
	 * that cannot be used give conflicts (key => sku_invalid, sku_missing, sku_taken or sku_twice) and entered (key => number) instead,
	 * with nothing created.
	 */
	public function create(int $fileId, ?int $formatId, array $choice, string $fingerprint, ?int $modelFormatId = null): array
	{
		self::require();
		$catid = self::id($choice['catid'] ?? null);
		$taxid = self::id($choice['taxid'] ?? null);
		$techgroupid = self::id($choice['techgroupid'] ?? null);
		if(!$catid || !$taxid || ($techgroupid === 0 && !in_array($choice['techgroupid'] ?? '', ['', null], true))) throw new InvalidArgumentException('ITEMS_SOURCE_NEW_REQUIRED');
		$numbers = static fn($list) => array_map('intval', array_filter((array)($list ?? []), static fn($line) => is_scalar($line) && preg_match('/^\d{1,9}$/D', (string)$line)));
		$take = $numbers($choice['take'] ?? null);
		$models = $numbers($choice['models'] ?? null);
		return Items_Service_CsvImport::transaction($this->db, $this->clientId, self::TABLES, function() use ($fileId, $formatId, $modelFormatId, $choice, $fingerprint, $catid, $taxid, $techgroupid, $take, $models) {
			$this->db->fetchOne('SELECT id FROM client WHERE id = ? FOR UPDATE', [$this->clientId]);
			$source = $this->rows($fileId, $formatId, true);
			$plan = $this->plan($source, $this->newModels($fileId, $modelFormatId, true), !empty($choice['usemanufacturersku']), !empty($choice['buildsku']), true);
			if(!hash_equals($plan['fingerprint'], $fingerprint)) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
			if(!$this->db->fetchOne("SELECT id FROM category WHERE clientid = ? AND id = ? AND type = 'item' AND activated = 1 AND deleted = 0 FOR UPDATE", [$this->clientId, $catid])
				|| !$this->db->fetchOne('SELECT id FROM taxrate WHERE clientid = ? AND id = ? AND deleted = 0 FOR UPDATE', [$this->clientId, $taxid])
				|| ($techgroupid && !$this->db->fetchOne("SELECT id FROM category WHERE clientid = ? AND id = ? AND type = 'technical' AND activated = 1 AND deleted = 0 FOR UPDATE", [$this->clientId, $techgroupid]))) throw new InvalidArgumentException('ITEMS_SOURCE_NEW_REQUIRED');
			$proposals = array_values(array_filter($plan['proposals'], static fn(array $proposal) => isset($proposal['model']) ? in_array($proposal['model'], $models, true) : in_array($proposal['line'], $take, true)));
			if(!$proposals) throw new InvalidArgumentException('ITEMS_SOURCE_NOTHING');
			$skus = $this->entered($proposals, is_array($choice['sku'] ?? null) ? $choice['sku'] : []);
			if(isset($skus['conflicts'])) return ['created' => 0] + $skus;
			foreach($proposals as $index => &$proposal) $proposal['sku'] = $skus[$index];
			unset($proposal);
			$rows = array_map(static fn(array $proposal) => ['_line' => $proposal['line'], 'sku' => $proposal['sku']] + $proposal['fields'] + ['manufacturerid' => (string)$proposal['manufacturerid'],
				'catid' => (string)$catid, 'taxid' => (string)$taxid, 'lifecycle' => 'in_development', 'shopenabled' => '0'] + (isset($proposal['seriesid']) ? ['seriesid' => (string)$proposal['seriesid']] : []), $proposals);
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
			// A model name made into an item number stays the model name: the item's alias of type model, named by its file.
			if($named = array_filter($proposals, static fn(array $proposal) => isset($proposal['alias']))) {
				$file = mb_substr((string)$this->db->fetchOne('SELECT v.filename FROM sourcejobfile f JOIN libraryversion v ON v.clientid = f.sourceclientid AND v.id = f.versionid WHERE f.clientid = ? AND f.id = ?',
					[$this->clientId, $plan['document']['fileid']]), 0, 255);
				// The alias service writes for the tenant of the user, the tenant of the items here.
				$aliases = new Items_Service_ItemAlias();
				foreach($named as $proposal) $aliases->add($identities[$proposal['sku']], 'model', $proposal['alias'], '', '', $file);
			}
			$now = date('Y-m-d H:i:s');
			$user = (int)((array)Zend_Registry::get('User'))['id'];
			// The title of a model is made from the series and its number, not read: only what was read is recorded.
			foreach($proposals as $proposal) foreach(array_diff_key($proposal['fields'], isset($proposal['model']) ? ['title' => true] : []) as $field => $value) $this->db->insert('sourcejobvalue', ['clientid' => $this->clientId, 'jobid' => $plan['document']['jobid'],
				'fileid' => $plan['document']['fileid'], 'itemid' => $identities[$proposal['sku']], 'field' => $field, 'value' => $value, 'page' => $proposal['page'] ?: null, 'created' => $now, 'createdby' => $user]);
			$sha256 = (string)$this->db->fetchOne('SELECT sha256 FROM sourcejobfile WHERE clientid = ? AND id = ?', [$this->clientId, $plan['document']['fileid']]);
			$log = (new Items_Service_ImportLog($this->db, $this->clientId))->source($sha256, 'item', 'newItems', count($ids), $ids);
			return ['created' => count($proposals), 'skipped' => count($plan['proposals']) - count($proposals), 'held' => count($plan['held']), 'log' => $log];
		});
	}

	// The item number of each proposal: as proposed or as entered under its key. An entered number must be usable, not be the
	// number or a former number of an item, and no number may be used twice in the confirmation; else the conflicts by key.
	private function entered(array $proposals, array $entered): array
	{
		$skus = []; $conflicts = []; $changed = [];
		foreach($proposals as $index => $proposal) {
			$value = $entered[$proposal['key']] ?? null;
			$sku = is_string($value) ? trim($value) : $proposal['sku'];
			$skus[$index] = $sku;
			// A model proposed without a number is taken only with a number entered.
			if($sku === '') { $conflicts[$proposal['key']] = $proposal['sku'] === '' ? 'sku_missing' : 'sku_invalid'; continue; }
			if($sku === $proposal['sku']) continue;
			$changed[$index] = $sku;
			if(mb_strlen($sku) > 255 || preg_match('/[\x00-\x1F\x7F]/u', $sku) !== 0) $conflicts[$proposal['key']] = 'sku_invalid';
		}
		$taken = $changed ? $this->taken(array_values($changed), [], true)['sku'] : [];
		$count = array_count_values(array_map(static fn(string $sku) => mb_strtolower($sku), $skus));
		foreach($skus as $index => $sku) {
			$key = $proposals[$index]['key'];
			if(isset($conflicts[$key])) continue;
			if($count[mb_strtolower($sku)] > 1) $conflicts[$key] = 'sku_twice';
			elseif(isset($changed[$index]) && isset($taken[mb_strtolower($sku)])) $conflicts[$key] = 'sku_taken';
		}
		if(!$conflicts) return $skus;
		return ['conflicts' => $conflicts, 'entered' => array_combine(array_column($proposals, 'key'), $skus)];
	}

	// The rows without an item of the file, read by the item fields of the rule (Items_Service_SourceItems::newRows()); none
	// without an item rule.
	private function rows(int $fileId, ?int $formatId, bool $lock): ?array
	{
		if($formatId === null) return null;
		return $this->reader ? ($this->reader)($fileId, $formatId, $lock) : (new Items_Service_SourceItems())->newRows($fileId, $formatId, $lock);
	}

	// The model numbers without an item of the tables of attribute rule $formatId (Items_Service_SourceAttributeImport::newModels()).
	private function newModels(int $fileId, ?int $formatId, bool $lock): ?array
	{
		if($formatId === null) return null;
		return $this->models ? ($this->models)($fileId, $formatId, $lock) : (new Items_Service_SourceAttributeImport())->newModels($fileId, $formatId, $lock);
	}

	// $source: new (line, page, sku, manufacturersku, gtin, values), open (line, page, identifier, reason), manufacturerid, document and context of the reading of
	// the item rule; $models: new (page, cell, identifier, table, field), manufacturerid, series, document and context of the
	// attribute rule. Each model becomes a row of its number, titled with the series and the number; one a row names too is left
	// to that row.
	private function plan(?array $source, ?array $models, bool $useManufacturerSku, bool $buildSku, bool $lock): array
	{
		$buildable = false; $example = '';
		$rows = array_map(static fn(array $row) => $row + ['manufacturerid' => (int)$source['manufacturerid']], $source['new'] ?? []);
		if($models !== null) {
			$series = $models['series'] === null ? null : $this->db->fetchOne("SELECT title FROM category WHERE clientid = ? AND id = ? AND type = 'series' AND deleted = 0", [$this->clientId, (int)$models['series']]);
			if($series === false) throw new DomainException('ITEMS_SOURCE_RULE_SERIES_MISSING');
			$named = [];
			foreach($rows as $row) foreach(['sku', 'manufacturersku'] as $field) if(trim((string)$row[$field]) !== '') $named[mb_strtolower(trim((string)$row[$field]))] = true;
			foreach(array_values($models['new']) as $index => $model) {
				// Footnote stars of the document are no part of a name or number (ItemIdentity::normal() ignores them too); a
				// cell of stars only names no model.
				$number = preg_replace('/\s*\*+$/u', '', trim((string)$model['identifier']));
				if($number === '' || isset($named[mb_strtolower($number)])) continue;
				// A model name is unique only within the series of the rule; without a series its item number is entered in the
				// preview (enter), never made up (P-C, user decision 30.12.).
				$built = $model['field'] === 'model' && $series !== null ? $series.'-'.$number : null;
				if($built !== null && !$buildable) [$buildable, $example] = [true, $built];
				$sku = $model['field'] === 'sku' ? $number : ($buildSku && $built !== null ? $built : '');
				$rows[] = ['line' => 0, 'model' => $index + 1, 'cell' => (string)$model['cell'], 'page' => (int)$model['page'], 'sku' => $sku, 'manufacturersku' => $model['field'] === 'manufacturersku' ? $number : '',
					'identifier' => $number, 'values' => ['title' => trim($series.' '.$number)], 'manufacturerid' => (int)$models['manufacturerid']] + ($models['series'] === null ? [] : ['seriesid' => (int)$models['series']])
					+ ($model['field'] === 'model' && ($sku !== '' || $series === null) ? ['alias' => $number] : []) + ($model['field'] === 'model' && $series === null ? ['enter' => true] : []);
			}
		}
		$held = []; $groups = []; $enter = []; $choice = false;
		foreach($rows as $row) {
			$number = trim((string)$row['manufacturersku']);
			$sku = trim((string)$row['sku']);
			if($sku === '' && $number !== '') $choice = true;
			if($sku === '' && $useManufacturerSku) $sku = $number;
			$entry = ['line' => (int)$row['line'], 'page' => (int)$row['page'], 'identifier' => $sku !== '' ? $sku : ($number !== '' ? $number : (string)($row['identifier'] ?? ''))]
				+ (isset($row['model']) ? ['model' => $row['model'], 'cell' => $row['cell']] : []);
			if($sku === '' && empty($row['enter'])) { $held[] = $entry + ['reason' => 'nosku']; continue; }
			if(trim((string)($row['values']['title'] ?? '')) === '') { $held[] = $entry + ['reason' => 'title']; continue; }
			// Only the fields read; the manufacturer number of the row stays the manufacturer number.
			$fields = array_filter(array_map('strval', $row['values']), static fn(string $value) => $value !== '') + array_filter(['manufacturersku' => $number], 'strlen');
			ksort($fields);
			$entry += ['sku' => $sku, 'fields' => $fields] + array_intersect_key($row, ['manufacturerid' => true, 'seriesid' => true, 'alias' => true]);
			// A model without a number to propose: proposed with an empty item number for the user to enter.
			if($sku === '') $enter[] = $entry + ['enter' => true];
			else $groups[mb_strtolower($sku)][] = $entry;
		}
		$taken = $this->taken(array_column(array_column($groups, 0), 'sku'), array_filter(array_map(static fn(array $group) => $group[0]['fields']['gtin'] ?? '', $groups), 'strlen'), $lock);
		$proposals = [];
		foreach($groups as $key => $group) {
			$first = $group[0];
			$plain = array_intersect_key($first, array_flip(['line', 'page', 'identifier', 'model', 'cell']));
			if(count(array_unique(array_map(static fn(array $row) => json_encode($row['fields'], JSON_THROW_ON_ERROR), $group))) > 1) {
				foreach($group as $row) $held[] = array_intersect_key($row, $plain) + ['reason' => 'duplicate_identity', 'lines' => array_values(array_diff(array_column($group, 'line'), [$row['line']]))];
				continue;
			}
			$reason = isset($taken['sku'][$key]) ? 'sku_taken' : (isset($first['fields']['gtin']) && isset($taken['gtin'][ltrim($first['fields']['gtin'], '0')]) ? 'gtin_taken' : null);
			if($reason !== null) {
				foreach($group as $row) $held[] = array_intersect_key($row, $plain) + ['reason' => $reason, 'items' => $reason === 'sku_taken' ? $taken['sku'][$key] : $taken['gtin'][ltrim($first['fields']['gtin'], '0')]];
				continue;
			}
			$proposals[] = ['key' => isset($first['model']) ? 'm'.$first['model'] : 'l'.$first['line']] + array_intersect_key($first, array_flip(['line', 'page', 'model', 'cell', 'sku', 'fields', 'manufacturerid', 'seriesid', 'alias']))
				+ ['duplicates' => array_column(array_slice($group, 1), 'line')];
		}
		foreach($enter as $row) $proposals[] = ['key' => 'm'.$row['model']] + array_intersect_key($row, array_flip(['line', 'page', 'model', 'cell', 'sku', 'fields', 'manufacturerid', 'alias', 'enter'])) + ['duplicates' => []];
		// A row with a number but nothing to take over, no description or an unclear cell or value, is named with its reason,
		// unless another row proposes its number; it is never proposed, no title is made up (DAT HWA1).
		$proposed = [];
		foreach($rows as $row) foreach(['sku', 'manufacturersku'] as $field) if(trim((string)($row[$field] ?? '')) !== '') $proposed[Items_Service_ItemIdentity::normal((string)$row[$field])] = true;
		$open = array_values(array_filter($source['open'] ?? [], static fn(array $row) => !isset($proposed[Items_Service_ItemIdentity::normal((string)$row['identifier'])])));
		foreach($open as $row) $held[] = ['line' => (int)$row['line'], 'page' => (int)$row['page'], 'identifier' => (string)$row['identifier'], 'reason' => $row['reason']];
		// Rows by their line, then the models in the order of the document.
		$order = static fn(array $a, array $b) => [isset($a['model']), $a['line'], $a['model'] ?? 0] <=> [isset($b['model']), $b['line'], $b['model'] ?? 0];
		usort($held, $order);
		usort($proposals, $order);
		$summary = ['rows' => count($rows) + count($open), 'proposals' => count($proposals), 'held' => count($held)];
		foreach(self::REASONS as $reason) $summary[$reason] = count(array_filter($held, static fn(array $row) => $row['reason'] === $reason));
		$fingerprint = hash('sha256', json_encode([$source === null ? null : [$source['context'], $source['manufacturerid']], $models === null ? null : [$models['context'], $models['manufacturerid'], $models['series']],
			$useManufacturerSku, $buildSku, $proposals, $held, $taken], JSON_THROW_ON_ERROR));
		return ['proposals' => $proposals, 'held' => $held, 'choice' => $choice, 'buildable' => $buildable, 'example' => $example, 'summary' => $summary, 'fingerprint' => $fingerprint, 'document' => ($source ?? $models)['document'] ?? null];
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
