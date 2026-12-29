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
	 * The heads of the read tables in reading order, each text once: [text, tables, examples]. With $models (the row of the
	 * model numbers, 0 for the column heads) the row labels instead, and the label of the model row first.
	 */
	public static function heads(array $tables, ?int $models): array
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
			// The model row names the label of the numbers in its first filled column; columns with a model number hold values,
			// the others the label of each row, as Items_Service_SourceAttributes reads them.
			$texts = [];
			if($models === 0) foreach($table['columns'] as $column) $texts[$column['column']] = trim((string)$column['title']);
			else foreach($table['rows'] as $row) if((int)$row['row'] === $models) foreach($row['cells'] as $cell) if($cell['column'] !== null) $texts[$cell['column']] = trim((string)$cell['text']);
			$texts = array_filter($texts, 'strlen');
			if(!$texts) continue;
			ksort($texts);
			$label = reset($texts);
			$valued = array_keys(array_filter($texts, static fn(string $text) => $text !== $label));
			$add($label, $number, array_slice(array_values(array_diff_key($texts, [array_key_first($texts) => true])), 0, self::EXAMPLES));
			foreach($table['rows'] as $row) {
				if($models > 0 && (int)$row['row'] <= $models) continue;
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

	/** The meanings a head can have in area $area: field => text key; for attributes only the item numbers. */
	public static function fields(string $area): array
	{
		$label = static fn(string $field) => match($field) { 'sku' => 'ITEMS_SKU', 'manufacturersku' => 'ITEMS_PRICELIST_COLUMN_manufacturersku', default => ($area === 'pricelist' ? 'ITEMS_PRICELIST_COLUMN_' : 'ITEMS_SOURCE_FIELD_').$field };
		$fields = match($area) { 'pricelist' => Items_Service_PriceList::FIELDS, 'item' => Items_Service_SourceItems::FIELDS, 'attribute' => ['sku', 'manufacturersku'] };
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
		return ['attributes' => $attributes, 'conditions' => $conditions];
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
			if(isset($meanings[$same])) $shown[] = $index;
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
		if($base) {
			$here = array_flip(array_map([Items_Service_SourceFormat::class, 'same'], $heads));
			foreach($base['columns'] as $field => $texts) foreach($texts as $head) if(!isset($here[Items_Service_SourceFormat::same($head)])) $entries[] = [$head, $field, null, null];
			foreach($base['attributes'] ?? [] as $entry) foreach($entry['headers'] as $head) if(!isset($here[Items_Service_SourceFormat::same($head)])) $entries[] = [$head, 'attr:'.$entry['attrkey'], $entry['unit'] ?? null, $entry['condition'] ?? null];
		}
		$columns = $attributes = [];
		foreach($entries as [$head, $meaning, $unit, $condition]) {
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
		if($area === 'pricelist') return $rule + ['basis' => 'net', 'currency' => $text($data['currency'] ?? '') ?: null, 'priceunit' => (int)($data['priceunit'] ?? 1), 'number' => $number, 'columns' => $columns];
		if($area === 'item') {
			$units = [];
			foreach(Items_Service_SourceItems::KINDS as $kind => $fields) if(array_intersect($fields, array_keys($columns))) $units[$kind] = $text($list('units')[$kind] ?? '');
			return $rule + ['units' => $units, 'number' => $number, 'columns' => $columns];
		}
		return $rule + ['number' => $number, 'columns' => $columns, 'attributes' => array_values($attributes), 'models' => ($row = self::models($data['models'] ?? null)) === null ? null : ['row' => $row]];
	}

	/** The row of the model numbers the form names: null for one row per item, 0 for the column heads, else the row. */
	public static function models($value): ?int
	{
		return is_string($value) && preg_match('/^\d{1,3}$/D', $value) ? (int)$value : null;
	}

	/**
	 * What a stored rule of the area says about each head, to start from: [meaning, unit, condition] by the folded head text,
	 * the settings of the area and the models row.
	 */
	public static function start(?array $rule): array
	{
		$meanings = [];
		if($rule) {
			foreach($rule['columns'] as $field => $texts) foreach($texts as $head) $meanings[Items_Service_SourceFormat::same($head)] = [$field, null, null];
			foreach($rule['attributes'] ?? [] as $entry) foreach($entry['headers'] as $head) $meanings[Items_Service_SourceFormat::same($head)] = ['attr:'.$entry['attrkey'], $entry['unit'] ?? null, $entry['condition'] ?? null];
		}
		return ['meanings' => $meanings, 'number' => $rule['number'] ?? null, 'units' => $rule['units'] ?? [], 'currency' => $rule['currency'] ?? null, 'priceunit' => $rule['priceunit'] ?? 1,
			'models' => $rule['models']['row'] ?? null];
	}
}
