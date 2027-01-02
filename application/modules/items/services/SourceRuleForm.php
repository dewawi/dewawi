<?php

/**
 * The format rule of one area built on the take-over page from the tables of a read file (Items_Service_SourceTakeoverPage,
 * step rule): the column heads found, or with models as columns the row labels, each with examples and the meaning the
 * user gives it, and the settings of the area. The rule is checked and stored by Items_Service_SourceFormat; nothing here
 * decides what a column means.
 */
final class Items_Service_SourceRuleForm
{
	// Head texts shown with at most this many example values each.
	private const EXAMPLES = 3;
	// At most this many heads found by the search are listed, besides those with a meaning: the page stays workable and its
	// form far below the input limit of PHP (max_input_vars, often 1000) for any number of heads (VM-138).
	public const SHOWN = 60;

	/**
	 * The heads of the read tables in reading order, each text once: [text, tables, examples]. With $models (models(): the row
	 * of the model numbers, 0 for the column heads) the row labels instead, and the label of the model row first; a model row
	 * without label (bare) has none, so its first entry is the model numbers themselves, with the text '' (KO L2).
	 */
	public static function heads(array $tables, ?array $models): array
	{
		$heads = [];
		$add = static function(string $text, int $table, array $examples) use (&$heads): void {
			$text = trim((string)preg_replace('/\s+/u', ' ', $text));
			if($text === '') return;
			$key = Items_Service_SourceFormat::same($text);
			$heads[$key] ??= ['text' => $text, 'tables' => [], 'examples' => []];
			if(!in_array($table, $heads[$key]['tables'], true)) $heads[$key]['tables'][] = $table;
			foreach($examples as $example) if(count($heads[$key]['examples']) < self::EXAMPLES && ($example = trim($example)) !== '' && !in_array($example, $heads[$key]['examples'], true)) $heads[$key]['examples'][] = $example;
		};
		foreach($tables as $table) {
			$number = (int)$table['table'];
			if($models === null) {
				foreach($table['columns'] as $column) {
					$cells = [];
					foreach($table['rows'] as $row) foreach($row['cells'] as $cell) if($cell['column'] === $column['column']) $cells[] = (string)$cell['text'];
					$add((string)$column['title'], $number, $cells);
				}
				continue;
			}
			// The model row names the label of the numbers in its first filled column, or without label only numbers; columns with
			// a model number hold values, the others the label of each row, as Items_Service_SourceAttributes reads them.
			$texts = self::modelRow($table, $models['row']);
			if(!$texts) continue;
			if($models['bare']) {
				$valued = array_keys($texts);
				$heads[''] ??= ['text' => '', 'tables' => [], 'examples' => []];
				if(!in_array($number, $heads['']['tables'], true)) $heads['']['tables'][] = $number;
				foreach($texts as $text) if(count($heads['']['examples']) < self::EXAMPLES && !in_array($text, $heads['']['examples'], true)) $heads['']['examples'][] = $text;
			} else {
				$label = reset($texts);
				$valued = array_keys(array_filter($texts, static fn(string $text) => $text !== $label));
				$add($label, $number, array_slice(array_values(array_diff_key($texts, [array_key_first($texts) => true])), 0, self::EXAMPLES));
			}
			foreach($table['rows'] as $row) {
				if($models['row'] > 0 && (int)$row['row'] <= $models['row']) continue;
				$parts = $values = [];
				foreach($row['cells'] as $cell) {
					if($cell['column'] === null) continue;
					if(in_array($cell['column'], $valued, true)) $values[] = (string)$cell['text'];
					else $parts[] = (string)$cell['text'];
				}
				$add(implode(' ', $parts), $number, $values);
			}
		}
		return array_values($heads);
	}

	/** The filled texts of the model row $row of a table (0: its column heads) by column, in column order. */
	public static function modelRow(array $table, int $row): array
	{
		$texts = [];
		if($row === 0) foreach($table['columns'] as $column) $texts[$column['column']] = trim((string)$column['title']);
		else foreach($table['rows'] as $line) if((int)$line['row'] === $row) foreach($line['cells'] as $cell) if($cell['column'] !== null) $texts[$cell['column']] = trim((string)$cell['text']);
		$texts = array_filter($texts, 'strlen');
		ksort($texts);
		return $texts;
	}

	/** The meanings a head can have in area $area: field => text key; for attributes only the item numbers. */
	public static function fields(string $area): array
	{
		$label = static fn(string $field) => match($field) { 'sku' => 'ITEMS_SKU', 'manufacturersku' => 'ITEMS_PRICELIST_COLUMN_manufacturersku', default => ($area === 'pricelist' ? 'ITEMS_PRICELIST_COLUMN_' : 'ITEMS_SOURCE_FIELD_').$field };
		$fields = match($area) { 'pricelist' => Items_Service_PriceList::FIELDS, 'item' => Items_Service_SourceItems::FIELDS, 'attribute' => ['sku', 'manufacturersku'], 'relation' => Items_Service_SourceRelations::FIELDS };
		return array_combine($fields, array_map($label, $fields));
	}

	/**
	 * The attributes of the tenant's attribute templates a head can name, attrkey => title, unit and condition kind, and the
	 * conditions by key@revision => title (the newest revision of each key that is not removed).
	 */
	public static function catalog(Zend_Db_Adapter_Abstract $db, int $clientId): array
	{
		$attributes = [];
		foreach($db->fetchAll('SELECT l.attrkey, l.title, l.unitcode, l.conditionkind FROM itematrtemplateline l JOIN itematrtemplate t ON t.clientid = l.clientid AND t.id = l.templateid AND t.deleted = 0'
			.' WHERE l.clientid = ? AND l.deleted = 0 ORDER BY l.title, l.attrkey, l.id', [$clientId]) as $line) $attributes[$line['attrkey']] ??= ['title' => $line['title'], 'unit' => $line['unitcode'], 'kind' => $line['conditionkind']];
		$revisions = $db->fetchPairs('SELECT conditionkey, MAX(revision) FROM itematrcondition WHERE clientid = ? AND deleted = 0 GROUP BY conditionkey', [$clientId]);
		$conditions = [];
		foreach((new Items_Service_AttributeConditions())->latest(array_keys($revisions)) as $key => $condition) if($condition['active']) $conditions[$key.'@'.$revisions[$key]] = $condition['title'] ?: $condition['label'];
		return ['attributes' => $attributes, 'conditions' => $conditions, 'series' => self::series($db, $clientId)];
	}

	/** The series of the tenant (Z-01), id => title, to limit the model names of a rule to the items of one. */
	public static function series(Zend_Db_Adapter_Abstract $db, int $clientId): array
	{
		return array_map('strval', $db->fetchPairs("SELECT id, title FROM category WHERE clientid = ? AND type = 'series' AND deleted = 0 ORDER BY title, id", [$clientId]));
	}

	/**
	 * The meanings proposed for the heads of a new rule of area $area (KO A2): a head whose folded text is exactly the label
	 * of one field ($text translates its text key) or, with $catalog, the title of one attribute, or that title with the
	 * symbol of its unit as the editor lists it (then with that unit). A head with the texts of several meanings, and a
	 * meaning several heads would take, are left to the user. [meaning, unit, null] by folded head text, as start() gives.
	 */
	public static function proposed(array $heads, string $area, ?array $catalog, callable $text): array
	{
		$names = [];
		foreach(self::fields($area) as $field => $label) $names[Items_Service_SourceFormat::same($text($label))][$field] = null;
		foreach($catalog['attributes'] ?? [] as $key => $attribute) {
			$names[Items_Service_SourceFormat::same($attribute['title'])]['attr:'.$key] = null;
			$symbol = isset(Items_Service_AttributeUnits::UNITS[$attribute['unit'] ?? '']) ? Items_Service_AttributeUnits::symbol($attribute['unit']) : '';
			if($symbol !== '') $names[Items_Service_SourceFormat::same($attribute['title'].' ('.$symbol.')')]['attr:'.$key] = $attribute['unit'];
		}
		$proposed = [];
		foreach($heads as $head) {
			$same = Items_Service_SourceFormat::same($head['text']);
			if($same !== '' && count($names[$same] ?? []) === 1) $proposed[$same] = [array_key_first($names[$same]), current($names[$same]), null];
		}
		$taken = array_count_values(array_column($proposed, 0));
		return array_filter($proposed, static fn(array $meaning): bool => $taken[$meaning[0]] === 1);
	}

	/**
	 * The heads listed, by their index in $heads: those with a meaning in $meanings (by folded text) and SHOWN of those whose
	 * text contains $search, the head that is the search text first (a short head such as "A" is part of many), in reading
	 * order.
	 */
	public static function shown(array $heads, array $meanings, string $search): array
	{
		$search = Items_Service_SourceFormat::same($search);
		$shown = $exact = $found = $lead = [];
		foreach($heads as $index => $head) {
			$same = Items_Service_SourceFormat::same($head['text']);
			if($search !== '' && $same === $search) $lead[$index] = true;
			// The model numbers of a model row without label are the one head the rule cannot do without.
			if(isset($meanings[$same]) || $head['text'] === '') $shown[] = $index;
			elseif(isset($lead[$index])) $exact[] = $index;
			elseif($search === '' || str_contains($same, $search)) $found[] = $index;
		}
		$shown = array_merge($shown, array_slice(array_merge($exact, $found), 0, self::SHOWN));
		// The heads that are the search text lead, the others follow in reading order (DAT VM-139).
		usort($shown, static fn(int $a, int $b) => [!isset($lead[$a]), $a] <=> [!isset($lead[$b]), $b]);
		return $shown;
	}

	/**
	 * The rule of area $area from the form: meaning[i] (a field, or attr:<key> with unit[i] and condition[i]) for the head
	 * $heads[i] (the texts of heads() of the same file, so that the form need not repeat them), and the settings of the
	 * area. A new revision of $base keeps what it says about heads this file does not have, those of other documents of the
	 * manufacturer. Items_Service_SourceFormat::check() decides whether the rule is complete.
	 */
	public static function rule(string $area, array $data, array $heads, ?array $base = null): array
	{
		$list = static fn(string $key): array => is_array($data[$key] ?? null) ? $data[$key] : [];
		$text = static fn($value): string => is_string($value) ? trim($value) : '';
		[$meanings, $units, $conditions] = [$list('meaning'), $list('unit'), $list('condition')];
		$entries = [];
		foreach($meanings as $index => $meaning) {
			$meaning = $text($meaning);
			if(!is_int($index) || !isset($heads[$index]) || $meaning === '') continue;
			$entries[] = [$heads[$index], $meaning, $text($units[$index] ?? '') ?: null, $text($conditions[$index] ?? '') ?: null];
		}
		// Devices as columns (P-D2) or named by the section titles (decision 14, form C); otherwise one device per file, or the
		// column of the meaning "fits", or a text naming them (devicetext, P-D3).
		$devices = $text($data['devices'] ?? '');
		if($base) {
			$here = array_flip(array_map([Items_Service_SourceFormat::class, 'same'], $heads));
			// A column of the revision before that reads the devices another way than this form is not kept (DAT on P-D2).
			$chosen = array_column($entries, 1);
			$other = static fn(string $field): bool => $field === 'fits' && ($devices !== '' || in_array('devicetext', $chosen, true)) || $field === 'devicetext' && ($devices !== '' || in_array('fits', $chosen, true));
			foreach($base['columns'] as $field => $texts) if(!$other($field)) foreach($texts as $head) if(!isset($here[Items_Service_SourceFormat::same($head)])) $entries[] = [$head, $field, null, null];
			foreach($base['attributes'] ?? [] as $entry) foreach($entry['headers'] as $head) if(!isset($here[Items_Service_SourceFormat::same($head)])) $entries[] = [$head, 'attr:'.$entry['attrkey'], $entry['unit'] ?? null, $entry['condition'] ?? null];
		}
		$columns = $attributes = [];
		$field = null;
		foreach($entries as [$head, $meaning, $unit, $condition]) {
			// What the numbers of a model row without label are: the field of the models, not a column head.
			if($head === '') { $field = $meaning; continue; }
			if($area === 'attribute' && str_starts_with($meaning, 'attr:')) {
				$key = json_encode([substr($meaning, 5), $condition]);
				$attributes[$key] ??= ['headers' => [], 'attrkey' => substr($meaning, 5), 'unit' => $unit, 'condition' => $condition];
				$attributes[$key]['headers'][] = $head;
				continue;
			}
			$columns[$meaning][] = $head;
		}
		$decimal = $text($data['decimal'] ?? '');
		// The thousands sign is a choice taken as sent: trimming would turn the space into nothing (DAT E-7 F1).
		$number = $decimal === '' ? null : ['decimal' => $decimal, 'thousands' => is_string($data['thousands'] ?? null) ? $data['thousands'] : ''];
		$rule = ['version' => 1, 'area' => $area];
		$series = is_string($data['series'] ?? null) && preg_match('/^[1-9]\d{0,9}$/D', $data['series']) ? (int)$data['series'] : null;
		// The series of the model names only for a text naming the devices, the other ways of naming them only for a column
		// "fits" (decision 14), each as ticked.
		$fitting = array_values(array_intersect(Items_Service_SourceRelations::FITTING, array_filter($list('fitting'), 'is_string')));
		// Where the document says so, only for an empty cell read as all devices; empty, the preview says it rests on the confirmation.
		$evidence = in_array('all', $fitting, true) ? trim((string)preg_replace('/\s+/u', ' ', $text($data['evidence'] ?? ''))) : '';
		if($area === 'relation') return $rule + ['type' => $text($data['type'] ?? '')] + ($devices === '' ? [] : ['devices' => $devices]) + ['columns' => $columns]
			+ ($series === null || !isset($columns['devicetext']) ? [] : ['series' => $series]) + ($fitting && isset($columns['fits']) ? ['fitting' => $fitting] + ($evidence === '' ? [] : ['evidence' => $evidence]) : []);
		if($area === 'pricelist') return $rule + ['basis' => 'net', 'currency' => $text($data['currency'] ?? '') ?: null, 'priceunit' => (int)($data['priceunit'] ?? 1), 'number' => $number, 'columns' => $columns];
		if($area === 'item') {
			$units = [];
			foreach(Items_Service_SourceItems::KINDS as $kind => $fields) if(array_intersect($fields, array_keys($columns))) $units[$kind] = $text($list('units')[$kind] ?? '');
			return $rule + ['units' => $units, 'number' => $number, 'columns' => $columns];
		}
		$models = self::models($data['models'] ?? null);
		// The layout of this document comes first; a new revision keeps the other layouts of the rule it started from that the
		// form does not drop, up to LAYOUTS (KO P-B).
		$layouts = $models === null ? [] : [['row' => $models['row']] + ($models['bare'] ? ['field' => $field] : [])];
		$dropped = array_merge([self::value($models)], array_filter($list('drop'), 'is_string'));
		if($layouts) foreach(Items_Service_SourceFormat::layouts($base['models'] ?? null) as $other) if(count($layouts) < Items_Service_SourceFormat::LAYOUTS && !in_array(self::value(self::stored($other)), $dropped, true)) $layouts[] = $other;
		return $rule + ['number' => $number, 'columns' => $columns, 'attributes' => array_values($attributes), 'models' => match(count($layouts)) { 0 => null, 1 => $layouts[0], default => $layouts }]
			+ ($series === null ? [] : ['series' => $series]);
	}

	/**
	 * Where the form says the values stand: null for one row per item, else the row of the model numbers (0 for the column
	 * heads) and whether it is bare, without a label of its own ('2b').
	 */
	public static function models($value): ?array
	{
		return is_string($value) && preg_match('/^(\d{1,3})(b?)$/D', $value, $match) ? ['row' => (int)$match[1], 'bare' => $match[2] === 'b'] : null;
	}

	/** The same for a stored rule: its models, a field naming a bare model row. */
	public static function stored(?array $models): ?array
	{
		return $models === null ? null : ['row' => (int)$models['row'], 'bare' => isset($models['field'])];
	}

	/** The form value of models(). */
	public static function value(?array $models): string
	{
		return $models === null ? '' : $models['row'].($models['bare'] ? 'b' : '');
	}

	/**
	 * What a stored rule of the area says about each head, to start from: [meaning, unit, condition] by the folded head text,
	 * the settings of the area and the models row; of several layouts the one $layout (KO P-B), else the first.
	 */
	public static function start(?array $rule, ?array $layout = null): array
	{
		$meanings = [];
		$layout ??= Items_Service_SourceFormat::layouts($rule['models'] ?? null)[0] ?? null;
		if($rule) {
			foreach($rule['columns'] as $field => $texts) foreach($texts as $head) $meanings[Items_Service_SourceFormat::same($head)] = [$field, null, null];
			foreach($rule['attributes'] ?? [] as $entry) foreach($entry['headers'] as $head) $meanings[Items_Service_SourceFormat::same($head)] = ['attr:'.$entry['attrkey'], $entry['unit'] ?? null, $entry['condition'] ?? null];
			if(isset($layout['field'])) $meanings[''] = [$layout['field'], null, null];
		}
		return ['meanings' => $meanings, 'number' => $rule['number'] ?? null, 'units' => $rule['units'] ?? [], 'currency' => $rule['currency'] ?? null, 'priceunit' => $rule['priceunit'] ?? 1,
			'models' => self::stored($layout), 'series' => $rule['series'] ?? null, 'type' => $rule['type'] ?? 'sparepart', 'devices' => $rule['devices'] ?? '',
			'fitting' => $rule['fitting'] ?? [], 'evidence' => $rule['evidence'] ?? ''];
	}
}
