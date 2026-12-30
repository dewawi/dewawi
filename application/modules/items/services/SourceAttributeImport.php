<?php

// Technical attribute values from the tables of a manufacturer document read on the source path (PIM-132 Q3): a reviewed
// format rule of area attribute (Items_Service_SourceFormat) names the column or row of the item numbers and the
// attributes, and Items_Service_SourceAttributes reads the values of clear cells. Only values of existing items of the
// rule's manufacturer change, after the preview and its confirmation, through the attribute import in mode add
// (Items_Model_DbTable_Itematr): other attributes and other operating points of an item stay; no item, condition,
// template line or price is created or changed.
// - Items are found like the rows of a price list (Items_Service_ItemIdentity): by the number column of each row, or with
//   models as columns (rule models) by the model numbers in the column titles (row 0) or in the cells of that row. A
//   number without a unique item and every cell the reader finds unclear is held back with its reason. A model row without
//   label may name sizes or other model names only (field model): they find their items through the alias of type model only.
// - A number is converted to the unit of its template line; the import pairs each value with the stored one
//   (resolveImportIdentities()) and refuses what it cannot pair, which is held back. A value equal to the stored one changes
//   nothing. A value that would replace a checked value, a value from another document or data set
//   (Items_Service_AttributeReview::conflict()) or a value someone entered by hand is a conflict and held back: it is
//   changed on the item page only.
// - A value written is of origin document with the version and page it comes from, unchecked; its display text is empty,
//   and the replaced row stays as history.
// - The file must be read, its version readable by the user, not withdrawn and not followed by a later version (document()).
final class Items_Service_SourceAttributeImport
{
	// Why a value or a number is held back; each has its text ITEMS_SOURCE_ATTRIBUTE_REASON_<reason>, an import refusal
	// (reason import) the text of the import (ITEMS_IMPORT_REASON_<code>).
	public const REASONS = ['unclear', 'identifier', 'missing', 'ambiguous', 'identity', 'manufacturer', 'gtin', 'import', 'point_twice', 'item_group', 'cell_unclear', 'header_unknown',
		'several', 'attribute_ambiguous', 'unit_ambiguous', 'condition_ambiguous', 'condition_unknown', 'unit_unknown', 'attribute_not_in_template', 'condition_line', 'condition_missing', 'condition_kind',
		'datatype', 'unit_mismatch', 'unit_missing', 'text_long', 'choice', 'number', 'unit_cell', 'number_thousands', 'decimal_ambiguous', 'decimal_format'];
	// What the value does: new (no stored value), change, same (already stored) or conflict (checked, source, manual).
	public const STATES = ['new', 'change', 'same', 'conflict'];
	public const CONFLICTS = ['checked', 'source', 'manual'];
	public const SHOWN = 200;
	private const IDENTIFIERS = ['sku', 'manufacturersku'];
	private const TABLES = ['client', 'item', 'itemalias', 'itematr', 'itematrset', 'itematrcondition', 'productimportlog', 'productimportitem'];

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;

	public function __construct()
	{
		$items = new Items_Model_DbTable_Item();
		$this->db = $items->getAdapter();
		$this->clientId = $items->getClientId();
	}

	/**
	 * The preview of file $fileId under rule $formatId; nothing is written: summary, changes (per item its values with
	 * attribute, point, old and new value, the value as read, state and conflict), held (page, cell, identifier, sku of a found item, reason, code
	 * of an import refusal), heldcount, elsewhere (manufacturers of unmatched numbers), tables, partial, rule and fingerprint.
	 */
	public function preview(int $fileId, int $formatId): array
	{
		return array_diff_key($this->plan($fileId, $formatId, ''), ['attributes' => true, 'import' => true, 'written' => true, 'touched' => true, 'sha256' => true, 'new' => true]);
	}

	/**
	 * The model numbers of file $fileId under rule $formatId that name no item, for proposing new items of the rule's
	 * manufacturer (P-C): new (page, cell, identifier, field sku|manufacturersku|model and table of each number once, at its
	 * first place; never a number held back for another reason), manufacturerid, series (of the rule, or null), document
	 * (jobid, fileid) and context, the fingerprint of the preview, which covers them. They stay held back as missing in the
	 * preview. With $lock they are read under the locks save() takes.
	 */
	public function newModels(int $fileId, int $formatId, bool $lock = false): array
	{
		return $this->plan($fileId, $formatId, $lock ? ' FOR UPDATE' : '')['new'];
	}

	/** The first layout of $rule's models that fits a table of $tables, for the rule editor to start from (KO P-B), or null. */
	public static function fitting(array $tables, array $rule): ?array
	{
		foreach(Items_Service_SourceFormat::layouts($rule['models'] ?? null) as $layout) foreach($tables as $table) if(self::layout($table, ['models' => $layout] + $rule)[0] === 'used') return $layout;
		return null;
	}

	/**
	 * Takes over the reviewed preview: the same reading and plan under the import lock must give $fingerprint. Writes the new
	 * and changed values through the attribute import. Returns the counts of the summary.
	 */
	public function save(int $fileId, int $formatId, string $fingerprint): array
	{
		self::require();
		return Items_Service_CsvImport::transaction($this->db, $this->clientId, self::TABLES, function() use ($fileId, $formatId, $fingerprint) {
			$this->db->fetchOne('SELECT id FROM client WHERE id = ? FOR UPDATE', [$this->clientId]);
			$plan = $this->plan($fileId, $formatId, ' FOR UPDATE');
			if(!hash_equals($plan['fingerprint'], $fingerprint)) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
			if(!$plan['written']) throw new InvalidArgumentException('ITEMS_SOURCE_NOTHING');
			$plan['import']->saveImport($plan['attributes'], [], 'add');
			$log = (new Items_Service_ImportLog($this->db, $this->clientId))->source($plan['sha256'], 'attribute', 'sourceValues', $plan['written'], $plan['touched']);
			return $plan['summary'] + ['log' => $log];
		});
	}

	private function plan(int $fileId, int $formatId, string $lock): array
	{
		self::require();
		$formats = new Items_Service_SourceFormat();
		$format = $formats->rule($formatId, 'attribute');
		$document = $formats->document($fileId, $format);
		$document['sourceclientid'] = (int)$this->db->fetchOne('SELECT sourceclientid FROM sourcejobfile WHERE clientid = ? AND id = ?', [$this->clientId, $document['fileid']]);
		$rule = $format['rule'];
		$held = []; $entries = []; $tables = []; $layouts = [];
		foreach($document['tables'] as $table) {
			[$state, $numbers, $layout, $fitting] = self::numbers($table, $rule);
			$tables[] = ['table' => (int)$table['table'], 'pages' => $table['pages'], 'state' => $state];
			$layouts[(int)$table['table']] = $layout;
			// Two layouts of the rule that fit and name other models: the table is held back, naming their rows (KO P-B).
			if($state === 'layouts') $held[] = ['page' => (int)$table['pages'][0], 'cell' => 't' . (int)$table['table'], 'identifier' => '', 'reason' => 'layouts', 'rows' => array_column($fitting, 'row')];
			foreach($numbers as $number) {
				$identifier = $number['sku'] !== '' ? $number['sku'] : ($number['manufacturersku'] !== '' ? $number['manufacturersku'] : $number['model']);
				$reason = $number['unclear'] ? 'unclear' : ($identifier === '' ? 'identifier' : null);
				$row = ['page' => $number['page'], 'cell' => $number['cell'], 'identifier' => mb_substr($identifier, 0, 255)];
				if($reason !== null) $held[] = $row + ['reason' => $reason];
				else $entries[] = $row + ['table' => (int)$table['table'], 'place' => $number['place'], 'sku' => $number['sku'], 'manufacturersku' => $number['manufacturersku'], 'model' => $number['model'], 'gtin' => ''];
			}
		}
		if(!array_filter($tables, static fn(array $table): bool => in_array($table['state'], ['used', 'layouts'], true))) throw new DomainException('ITEMS_SOURCE_NO_TABLE');
		$identity = new Items_Service_ItemIdentity($this->db, $this->clientId);
		// Sizes and other model names of the documents name items through their alias of type model, of the rule's series if it
		// names one (KO VM-160); a name of several items stays held back as ambiguous.
		$model = ['series' => $rule['series'] ?? null];
		['results' => $matches, 'items' => $found, 'keys' => $keys] = $identity->resolve($entries, $format['manufacturerid'], $lock, $model);
		// A model column without its item stays a model column (null): its cells are no row label.
		// A cell naming several numbers of items found, as "SA-120 / SA-120-E", is held back as such, not as a number without its
		// item (KO VM-141); nothing is guessed. Its parts are looked up as the field the cell stands for.
		$parts = [];
		foreach($entries as $index => $entry) {
			if($matches[$index]['state'] !== 'new') continue;
			$field = self::field($entry);
			foreach(preg_split('/\s*[\/,;]\s*/u', $entry['identifier'], -1, PREG_SPLIT_NO_EMPTY) as $n => $part) $parts[$index.':'.$n] = ['sku' => '', 'manufacturersku' => '', 'model' => '', 'gtin' => '', $field => $part];
		}
		$several = [];
		foreach($parts ? $identity->resolve($parts, $format['manufacturerid'], $lock, $model)['results'] : [] as $key => $part) if($part['state'] !== 'new') $several[(int)$key] = ($several[(int)$key] ?? 0) + 1;
		// A value held back names its item by the number the document gives it, with the item number of the item found (KO VM-132).
		// A number without item is proposed as a new item once, at its first place (P-C).
		$places = []; $missing = []; $named = []; $new = [];
		foreach($entries as $index => $entry) {
			$match = $matches[$index];
			$places[$entry['table']][$entry['place']] = $match['state'] === 'unique' ? (int)$match['itemid'] : null;
			if($match['state'] === 'unique') { $named[(int)$match['itemid']] ??= $entry['identifier']; continue; }
			$reason = ['new' => ($several[$index] ?? 0) > 1 ? 'several' : 'missing', 'ambiguous' => 'ambiguous'][$match['state']] ?? $match['reason'];
			$held[] = array_intersect_key($entry, array_flip(['page', 'cell', 'identifier'])) + ['reason' => $reason];
			if($reason === 'missing' && $entry['manufacturersku'] !== '') $missing[] = $entry['manufacturersku'];
			if($reason === 'missing') $new[self::field($entry).':'.Items_Service_ItemIdentity::normal($entry['identifier'])] ??= array_intersect_key($entry, array_flip(['page', 'cell', 'identifier', 'table'])) + ['field' => self::field($entry)];
		}
		// The values of each table for its items; one point of an item in two tables, as the two language blocks of a data
		// sheet, is taken once where both say the same, else decides in neither (KO VM-162).
		$reader = new Items_Service_SourceAttributes();
		$values = $contested = [];
		foreach($document['tables'] as $table) {
			if(!isset($places[(int)$table['table']])) continue;
			$result = $reader->values($table, ['models' => $layouts[(int)$table['table']]] + $rule, $rule['models'] === null ? array_filter($places[(int)$table['table']]) : $places[(int)$table['table']]);
			foreach($result['unclear'] as $cell) $held[] = ['page' => $cell['page'], 'cell' => $cell['id'], 'identifier' => $named[$cell['item']], 'sku' => (string)$found[$cell['item']]['sku'], 'reason' => $cell['reason']];
			foreach($result['values'] as $value) $values[] = $value;
			foreach($result['twice'] as $point) $contested[$point] = true;
		}
		[$read, $twice] = Items_Service_SourceAttributes::once($values);
		// A point one table contradicts itself on is held back in every table: one contradiction decides it nowhere.
		$twice = array_merge($twice, array_filter($read, static fn(array $value): bool => isset($contested[Items_Service_SourceAttributes::point($value)])));
		$read = array_values(array_filter($read, static fn(array $value): bool => !isset($contested[Items_Service_SourceAttributes::point($value)])));
		foreach($twice as $value) foreach(array_merge([$value['source']], $value['also']) as $source) $held[] = ['page' => $source['page'], 'cell' => $source['id'], 'identifier' => $named[$value['item']], 'sku' => (string)$found[$value['item']]['sku'], 'reason' => 'point_twice'];
		// The rows of the attribute import, a number in the unit of its template line; the import pairs them with the stored
		// values, refuses what it cannot pair and gives each value the stored form of its data type.
		$rows = [];
		foreach($read as $index => $value) {
			[$number, $unit] = [$value['value'], $value['unitcode']];
			if($value['datatype'] === 'number' && $value['lineunit'] !== null && $unit !== $value['lineunit']) [$number, $unit] = [Items_Service_AttributeUnits::convert($number, $unit, $value['lineunit']), $value['lineunit']];
			// A value written replaces the display text of the stored one (description, uom).
			$rows[] = ['_line' => $index + 1, '_page' => $value['source']['page'], 'sku' => (string)$found[$value['item']]['sku'], 'set' => $value['set'], 'title' => $value['title'], 'value' => $number,
				'description' => '', 'uom' => '', 'attrkey' => $value['attrkey'], 'datatype' => $value['datatype'], 'unitcode' => (string)$unit, 'condition' => (string)$value['condition']];
		}
		$items = [];
		foreach(array_unique(array_column($read, 'item')) as $id) $items[(string)$found[$id]['sku']] = ['id' => $id, 'sku' => (string)$found[$id]['sku']];
		$import = new Items_Model_DbTable_Itematr();
		$import->importDocument($document['sourceclientid'], $document['versionid']);
		$validation = (new Items_Service_ImportValidation())->defer();
		$attributes = $rows ? $import->prepareImport($rows, $items, $validation, false, 'add') : [];
		$refused = [];
		foreach($validation->report()['errors'] as $error) $refused[$error['record']] ??= $error['reason'];
		$stored = $this->stored(array_keys($attributes), $lock);
		$conditions = $this->conditions(array_filter(array_column($read, 'conditionid')));
		$choices = $this->choices(array_keys($attributes));
		$summary = ['values' => count($read), 'items' => 0, 'new' => 0, 'changed' => 0, 'unchanged' => 0, 'conflicts' => 0, 'held' => 0, 'missing' => 0];
		$changes = []; $written = 0; $touched = [];
		foreach($attributes as $itemId => &$list) {
			$entry = ['itemid' => $itemId, 'sku' => (string)$found[$itemId]['sku'], 'title' => (string)$found[$itemId]['title'], 'values' => []];
			foreach($list as &$row) {
				$value = $read[$row['_line'] - 1];
				// A choice is shown by its label in the item's template, as on the item page; the code stays the value.
				$label = static fn(array $shown): array => $shown + ['label' => $value['datatype'] === 'enum' ? (($choices[$itemId][$value['attrkey']] ?? [])[$shown['value']] ?? null) : null];
				$old = isset($row['_stored']) ? $stored[$row['_stored']] : null;
				// What the import stores: a field the row does not give stays as stored (mode add).
				$after = static fn(string $field) => array_key_exists($field, $row) ? $row[$field] : ($old[$field] ?? null);
				$incoming = ['value' => $after('value'), 'unitcode' => $after('unitcode'), 'datatype' => $after('datatype'), 'conditionid' => $after('conditionid'), 'origin' => 'document',
					'sourceclientid' => $document['sourceclientid'], 'sourceversionid' => $document['versionid'], 'sourcepage' => $value['source']['page']];
				$same = $old && $old['datatype'] === $incoming['datatype'] && (string)$old['unitcode'] === (string)$incoming['unitcode'] && (int)$old['conditionid'] === (int)$incoming['conditionid']
					&& ($incoming['datatype'] === 'number' ? self::number((string)$old['value']) === self::number((string)$incoming['value']) : (string)$old['value'] === (string)$incoming['value']);
				$conflict = $same || !$old ? null : (Items_Service_AttributeReview::conflict($old, $incoming) ?? ($old['origin'] === 'manual' ? 'manual' : null));
				$state = $same ? 'same' : ($conflict ? 'conflict' : ($old ? 'change' : 'new'));
				$summary[['new' => 'new', 'change' => 'changed', 'same' => 'unchanged', 'conflict' => 'conflicts'][$state]]++;
				$entry['values'][] = ['line' => $row['_line'], 'page' => $value['source']['page'], 'cell' => $value['source']['id'], 'attrkey' => $value['attrkey'], 'set' => $value['set'], 'title' => $value['title'],
					'condition' => $value['conditionid'] === null ? null : ($conditions[$value['conditionid']] ?? $value['condition']), 'datatype' => $incoming['datatype'],
					'old' => $old ? $label(self::show($old['value'], $old['unitcode'], $old['description'])) : null, 'new' => $label(self::show($incoming['value'], $incoming['unitcode'])),
					'read' => $value['unitcode'] !== $incoming['unitcode'] ? self::show($value['value'], $value['unitcode']) : null, 'state' => $state, 'conflict' => $conflict,
					'also' => array_map(static fn(array $source): array => ['page' => $source['page'], 'cell' => $source['id']], $value['also'])];
				if(!$old || $state === 'change') { $written++; $touched[$itemId] = true; continue; }
				// An unchanged or contradicting value stays exactly as stored: the row names the stored one only, so the import
				// keeps it without a write.
				$row = array_intersect_key($row, array_flip(['sku', 'parentid', 'itemid', '_stored', '_line', '_page'])) + ['set' => $old['settitle'], 'title' => $old['title'], 'attrkey' => $old['attrkey'], 'instancekey' => $old['instancekey'], 'conditionid' => $old['conditionid']];
			}
			unset($row);
			$summary['items']++;
			if(count($changes) < self::SHOWN && array_filter($entry['values'], static fn(array $value): bool => $value['state'] !== 'same')) $changes[] = $entry;
		}
		unset($list);
		foreach($rows as $row) if(isset($refused[$row['_line']])) {
			$value = $read[$row['_line'] - 1];
			$held[] = ['page' => $value['source']['page'], 'cell' => $value['source']['id'], 'identifier' => $named[$value['item']], 'sku' => $row['sku'], 'reason' => 'import', 'code' => $refused[$row['_line']]];
		}
		usort($held, static fn(array $a, array $b): int => [$a['page'], $a['cell']] <=> [$b['page'], $b['cell']]);
		$summary['held'] = count($held);
		$summary['missing'] = count(array_filter($held, static fn(array $row): bool => $row['reason'] === 'missing'));
		$elsewhere = $missing ? $identity->elsewhere($missing, $format['manufacturerid']) : [];
		$context = ['format' => [$format['id'], $format['sha256']], 'version' => $document['versionid'], 'file' => $document['fileid'], 'partial' => $document['partial']];
		$fingerprint = hash('sha256', json_encode([$context, $tables, $read, $attributes, $held, $summary, $stored, $found, ...$keys], JSON_THROW_ON_ERROR));
		return ['summary' => $summary, 'changes' => $changes, 'held' => array_slice($held, 0, self::SHOWN), 'heldcount' => count($held), 'elsewhere' => $elsewhere, 'tables' => $tables, 'partial' => $document['partial'],
			'rule' => ['id' => $format['id'], 'name' => $format['name'], 'revision' => $format['revision']], 'fingerprint' => $fingerprint, 'attributes' => $attributes, 'import' => $import, 'written' => $written, 'touched' => array_keys($touched), 'sha256' => $document['sha256'],
			'new' => ['new' => array_values($new), 'manufacturerid' => (int)$format['manufacturerid'], 'series' => $rule['series'] ?? null, 'document' => ['jobid' => $document['jobid'], 'fileid' => $document['fileid']], 'context' => $fingerprint]];
	}

	/**
	 * The item numbers of a table under the rule: [state used|columns|ambiguous|layouts, numbers (place, page, cell, sku,
	 * manufacturersku, model, unclear), the layout used, the layouts that fit when they name other models (layouts)]. Without models every row is a place, its number from the column whose header is a number
	 * header of the rule; with models every column is a place, its number in the column title (row 0) or in its cell of the
	 * models row, beside the title or cell that is a number header. Each number header names one column or cell only.
	 */
	private static function numbers(array $table, array $rule): array
	{
		$layouts = Items_Service_SourceFormat::layouts($rule['models']);
		if(count($layouts) < 2) return [...self::layout($table, ['models' => $layouts[0] ?? null] + $rule), $layouts[0] ?? null, []];
		// Several layouts (KO P-B): those that fit the table. Fitting layouts that read the same models are one reading.
		$states = $used = [];
		foreach($layouts as $layout) {
			[$state, $numbers] = self::layout($table, ['models' => $layout] + $rule);
			$states[] = $state;
			if($state === 'used') $used[json_encode(array_map(static fn(array $number): array => [$number['place'], $number['sku'], $number['manufacturersku'], $number['model']], $numbers), JSON_THROW_ON_ERROR)] ??= [$layout, $numbers];
		}
		if(count($used) > 1) return ['layouts', [], null, array_column(array_values($used), 0)];
		if($used) return ['used', current($used)[1], current($used)[0], []];
		return [in_array('ambiguous', $states, true) ? 'ambiguous' : 'columns', [], null, []];
	}

	// The numbers of a table under a rule with one layout or none, as numbers() describes them.
	private static function layout(array $table, array $rule): array
	{
		$texts = [];
		foreach($rule['columns'] as $field => $headers) foreach($headers as $text) $texts[Items_Service_SourceFormat::same($text)] = $field;
		$numbers = [];
		$entry = static fn($place, int $page, string $cell, string $field, string $text, bool $unclear): array
			=> ['place' => $place, 'page' => $page, 'cell' => $cell, 'sku' => '', 'manufacturersku' => '', 'model' => '', 'unclear' => $unclear, $field => trim($text)];
		if($rule['models'] === null) {
			[$lines, $used] = Items_Service_SourceFormat::lines([$table], ['columns' => $rule['columns']], static fn(array $columns): bool => (bool)$columns);
			foreach($lines as $line) {
				[$sku, $number] = [trim($line['values']['sku'] ?? ''), trim($line['values']['manufacturersku'] ?? '')];
				$cells = array_values(array_filter($table['rows'], static fn(array $row): bool => (int)$row['row'] === $line['row']))[0]['cells'];
				$cell = array_values(array_filter($cells, static fn(array $cell): bool => trim((string)$cell['text']) === ($sku !== '' ? $sku : $number)))[0]['id'] ?? 't' . (int)$table['table'] . '.r' . $line['row'];
				$numbers[] = ['place' => $line['row'], 'page' => $line['page'], 'cell' => (string)$cell, 'sku' => $sku, 'manufacturersku' => $number, 'model' => '', 'unclear' => $line['unclear']];
			}
			return [$used[0]['state'], $numbers];
		}
		$row = $rule['models']['row'];
		if($row === 0) $labels = array_map(static fn(array $column): array => ['column' => $column['column'], 'text' => (string)$column['title'], 'state' => 'ok', 'page' => (int)$table['pages'][0], 'id' => 't' . (int)$table['table'] . '.h.c' . $column['column']], $table['columns']);
		else $labels = array_values(array_filter(array_values(array_filter($table['rows'], static fn(array $line): bool => (int)$line['row'] === $row))[0]['cells'] ?? [], static fn(array $cell): bool => $cell['column'] !== null));
		// A model row without label (KO L2): every filled cell is a model number, of the field the rule names. With a label, the
		// cell the rule names as item or manufacturer number labels the others.
		$bare = isset($rule['models']['field']);
		if($bare) $label = null;
		else {
			$named = array_values(array_filter($labels, static fn(array $label): bool => isset($texts[Items_Service_SourceFormat::same($label['text'])])));
			if(!$named) return ['columns', []];
			if(count($named) > 1) return ['ambiguous', []];
			$label = $named[0]['column'];
		}
		// Models in columns only beside a row of an attribute of the rule: a price list with the same head over its numbers
		// gives no column heads as models (KO VM-142). A row's label is the text of its cells outside the model columns, as
		// the rule editor shows it, so a label beside its unit ("Cooling capacity | kW") names its attribute too.
		$heads = [];
		foreach($rule['attributes'] as $attribute) foreach($attribute['headers'] as $text) $heads[Items_Service_SourceFormat::same($text)] = true;
		$found = array_values(array_filter($labels, static fn(array $cell): bool => $cell['column'] !== $label && trim($cell['text']) !== ''));
		$models = array_column($found, 'column');
		$text = static fn(array $line): string => implode(' ', array_map(static fn(array $cell): string => (string)$cell['text'], array_filter($line['cells'], static fn(array $cell): bool => $cell['column'] !== null && !in_array($cell['column'], $models, true))));
		if($bare && !$found || !array_filter($table['rows'], static fn(array $line): bool => isset($heads[Items_Service_SourceFormat::same($text($line))]))) return ['columns', []];
		$field = $bare ? $rule['models']['field'] : $texts[Items_Service_SourceFormat::same($named[0]['text'])];
		foreach($found as $cell) $numbers[] = $entry($cell['column'], (int)$cell['page'], (string)$cell['id'], $field, $cell['text'], $cell['state'] !== 'ok');
		return ['used', $numbers];
	}

	// The field a number of the document is: item or manufacturer number, else a model name.
	private static function field(array $entry): string
	{
		return $entry['sku'] !== '' ? 'sku' : ($entry['manufacturersku'] !== '' ? 'manufacturersku' : 'model');
	}

	// A value as the preview shows it: value, the symbol of its unit and its display text.
	// The labels of the choices of the template lines of the items' technical groups: item id => attrkey => code => label.
	private function choices(array $itemIds): array
	{
		$itemIds = array_values(array_unique(array_map('intval', $itemIds)));
		if(!$itemIds) return [];
		$choices = [];
		foreach($this->db->fetchAll("SELECT i.id, l.attrkey, l.allowed_json FROM item i JOIN itematrtemplate t ON t.clientid = i.clientid AND t.categoryid = i.techgroupid AND t.deleted = 0"
			. " JOIN itematrtemplateline l ON l.clientid = t.clientid AND l.templateid = t.id AND l.deleted = 0 AND l.datatype = 'enum' AND l.allowed_json IS NOT NULL"
			. ' WHERE i.clientid = ? AND ' . $this->db->quoteInto('i.id IN (?)', $itemIds), [$this->clientId]) as $row) $choices[(int)$row['id']][$row['attrkey']] = array_map('strval', (array)json_decode($row['allowed_json'], true));
		return $choices;
	}

	private static function show(?string $value, ?string $unit, ?string $description = null): array
	{
		return ['value' => trim((string)$value), 'unit' => $unit !== null && Items_Service_AttributeUnits::known($unit) ? Items_Service_AttributeUnits::symbol($unit) : '', 'text' => trim((string)$description)];
	}

	// A stored number without trailing zeros, as numbers are compared.
	private static function number(string $value): string
	{
		return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
	}

	// The stored values of the items, the import pairs with (id => row with the title of its group).
	private function stored(array $itemIds, string $lock): array
	{
		$itemIds = array_values(array_filter(array_map('intval', $itemIds)));
		if(!$itemIds) return [];
		return $this->db->fetchAssoc('SELECT a.id, a.parentid, a.value, a.description, a.datatype, a.unitcode, a.attrkey, a.instancekey, a.conditionid, a.sourcedatasetid, a.sourceclientid, a.sourceversionid, a.sourcepage,'
			. " a.origin, a.reviewed, a.reviewhash, a.title, a.uom, COALESCE(s.title, '') AS settitle FROM itematr a LEFT JOIN itematrset s ON s.clientid = a.clientid AND s.id = a.atrsetid AND a.atrsetid <> 0"
			. ' WHERE a.clientid = ? AND a.deleted = 0 AND ' . $this->db->quoteInto('a.parentid IN (?)', $itemIds) . ' ORDER BY a.id' . $lock, [$this->clientId]);
	}

	// The titles of the conditions named (id => title).
	private function conditions(array $ids): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		return $ids ? $this->db->fetchPairs('SELECT id, title FROM itematrcondition WHERE clientid = ? AND ' . $this->db->quoteInto('id IN (?)', $ids), [$this->clientId]) : [];
	}

	private static function require(): void
	{
		if(!Items_Service_SourceItems::allowed()) throw new DomainException('MESSAGES_ACCESS_DENIED');
	}
}
