<?php

/**
 * Technical values of one manufacturer table (PIM-132 Q3): which column holds which attribute, unit and operating point,
 * and the values of its cells with their source; read-only. The rows come assigned to items (Q4); the preview and the
 * takeover through the attribute import belong to the caller, so nothing here writes.
 *
 * - An attribute comes only from the 'attribute' area of a reviewed format rule (its header texts compared folded, with
 *   attrkey, unit and condition named by the rule) or, without a rule, from header levels that name exactly the title of
 *   a template line of the item's technical group, at most one catalog unit (Items_Service_AttributeUnits::fromText) and
 *   at most one condition of the tenant by the exact title of its latest revision. A column whose header names no
 *   template line is no attribute column; one that also names something else is unclear. Nothing is guessed: no similar
 *   title, no unit taken from the template (except for units without symbol, such as a ratio), no condition parameters
 *   read from a text, no condition created.
 * - The template line of the attribute at its point gives title, group and data type: the line of that condition, else
 *   the line of the key without condition if its condition kind, if any, matches. A value without point needs a line
 *   without condition kind.
 * - A cell gives a value only when the reader found it clear: a number with a decimal comma or point and at most the
 *   unit of its column; empty and '-' give none, never 0. A possible thousands separator, two numbers, another unit or a
 *   choice the line does not offer is unclear. Under the number format of a rule a number reads as
 *   Items_Service_SourceFormat::plain() reads it, with thousands signs in that format only. One point of an item named
 *   twice in a table, as in the two language blocks of a data sheet, is taken once where both say the same (once()), else
 *   unclear in both places.
 * - Models as columns (rule 'models'): every column with an item is one model and the attribute of a row comes from its
 *   label, the cells of the columns without item; a row never takes the label or a value of another row.
 * Every value keeps its page, box and cell id as its source, and the unit of its template line (lineunit) beside the unit
 * it is read in.
 */
final class Items_Service_SourceAttributes
{
	// The texts of a cell that state that there is no value.
	private const NONE = ['', '-', '–', '—'];

	// A header text of more words is not split into title, unit and condition (SEC-Q3a-1): it names something only as a
	// whole.
	private const HEADER_WORDS = 16;

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;

	public function __construct()
	{
		$this->db = Zend_Db_Table::getDefaultAdapter();
		$this->clientId = (int)Zend_Registry::get('Client')['id'];
	}

	/**
	 * The values of $table (a table of Items_Service_Source::result(), or a sheet in its shape) for $items: row number =>
	 * item id, or with models as columns column => item id or null (a model without its item, whose cells are no label).
	 * $rule is the 'attribute' area of a reviewed format rule or null.
	 * @return array{values: list<array>, unclear: list<array>, twice: list<string>}
	 */
	public function values(array $table, ?array $rule, array $items): array
	{
		if(!(new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission('items', 'item', 'view')) throw new DomainException('MESSAGES_ACCESS_DENIED');
		$groups = $this->groups(array_values($items));
		$lines = $this->lines(array_values(array_unique(array_filter($groups))));
		$conditions = $this->conditions();
		$values = $unclear = [];
		$number = $rule['number'] ?? null;
		$add = static function(int $item, array $cell, array $meaning, array $value) use (&$values, &$unclear): void {
			$source = ['page' => $cell['page'], 'box' => $cell['box'], 'id' => $cell['id']];
			if(isset($value['unclear'])) $unclear[] = ['item' => $item, 'reason' => $value['unclear']] + $source;
			elseif(!isset($value['none'])) $values[] = ['item' => $item] + array_diff_key($meaning, ['allowed' => 0]) + ['value' => $value['value'], 'source' => $source];
		};
		$known = $reported = [];
		$meaning = function(int $item, string $place, callable $read) use ($groups, $lines, &$known): array|string|null {
			return $known[$groups[$item]][$place] ??= $read($lines[$groups[$item]] ?? []);
		};
		// An item without technical group (or not of the tenant) is named once per row or model column.
		$grouped = static function(int $item, array $cell, string $place) use ($groups, &$unclear, &$reported): bool {
			if(($groups[$item] ?? null) !== null) return true;
			if(!isset($reported[$place])) $unclear[] = ['item' => $item, 'reason' => 'item_group', 'page' => $cell['page'], 'box' => $cell['box'], 'id' => $cell['id']];
			$reported[$place] = true;
			return false;
		};
		if(isset($rule['models'])) {
			foreach($table['rows'] as $row) {
				$label = self::fold(implode(' ', array_map(static fn(array $cell): string => $cell['text'], array_filter($row['cells'], static fn(array $cell): bool => $cell['column'] !== null && !array_key_exists($cell['column'], $items)))));
				foreach($row['cells'] as $cell) {
					$item = $cell['column'] === null ? null : ($items[$cell['column']] ?? null);
					if($item === null || !$grouped($item, $cell, 'column:' . $cell['column'])) continue;
					$found = $meaning($item, 'label:' . $label, fn(array $lines) => $this->byRule($rule, $label, $lines, $conditions));
					if($found !== null) $add($item, $cell, is_array($found) ? $found : [], is_array($found) ? self::cell($cell, $found, $number) : ['unclear' => $found]);
				}
			}
		} else {
			$columns = array_column($table['columns'], null, 'column');
			foreach($table['rows'] as $row) {
				$item = $items[$row['row']] ?? null;
				if($item === null) continue;
				foreach($row['cells'] as $cell) {
					if(!$grouped($item, $cell, 'row:' . $row['row'])) break;
					if($cell['column'] === null) { $unclear[] = ['item' => $item, 'reason' => 'cell_unclear', 'page' => $cell['page'], 'box' => $cell['box'], 'id' => $cell['id']]; continue; }
					$header = $columns[$cell['column']]['header'] ?? [];
					$found = $meaning($item, 'column:' . $cell['column'], fn(array $lines) => $rule === null ? $this->byHeader($header, $lines, $conditions) : $this->byRule($rule, self::fold(implode(' ', $header)), $lines, $conditions));
					if($found !== null) $add($item, $cell, is_array($found) ? $found : [], is_array($found) ? self::cell($cell, $found, $number) : ['unclear' => $found]);
				}
			}
		}
		// One point of an item twice in a table: the same value once, differing values in neither place.
		[$values, $twice] = self::once($values);
		foreach($twice as $value) foreach(array_merge([$value['source']], $value['also']) as $source) $unclear[] = ['item' => $value['item'], 'reason' => 'point_twice'] + $source;
		// The points this table contradicts itself on: another table of the document gives none of them either (PRO, KO VM-162).
		return ['values' => $values, 'unclear' => $unclear, 'twice' => array_values(array_unique(array_map([self::class, 'point'], $twice)))];
	}

	/** The point of an item a value is of: item, attribute and condition. */
	public static function point(array $value): string
	{
		return $value['item'] . ':' . $value['attrkey'] . ':' . $value['conditionid'];
	}

	/**
	 * Values of the same point of an item (item, attribute, condition) named more than once, in one table or in several (KO
	 * VM-162, PRO): the same value read in the same unit is taken once, from its first place in reading order, the others
	 * kept beside it in 'also'; differing values or units, or a line of several values (multivalue), whose equal cells may be
	 * two instances, decide in none of their places. Values may already have 'also'. Returns [taken, twice], in reading order.
	 */
	public static function once(array $values): array
	{
		$key = [self::class, 'point'];
		$normal = static fn(array $value): array => [$value['datatype'], (string)$value['unitcode'], $value['datatype'] === 'number' ? self::canonical((string)$value['value']) : (string)$value['value']];
		$groups = [];
		foreach($values as $value) $groups[$key($value)][] = $value;
		$taken = $twice = [];
		foreach($values as $value) {
			$group = $groups[$key($value)];
			if($group === null) continue;
			$groups[$key($value)] = null;
			$first = $group[0] + ['also' => []];
			if(count($group) > 1 && ($first['multivalue'] || array_filter($group, static fn(array $other): bool => $normal($other) !== $normal($first)))) {
				foreach($group as $other) $twice[] = $other + ['also' => []];
				continue;
			}
			foreach(array_slice($group, 1) as $other) $first['also'] = array_merge($first['also'], [$other['source']], $other['also'] ?? []);
			$taken[] = $first;
		}
		return [$taken, $twice];
	}

	// A plain number as one text per amount: 12.50, 12.5 and 012.5 are 12.5.
	private static function canonical(string $number): string
	{
		if(!preg_match('/^(-?)0*(\d+?)(?:\.(\d*?)0*)?$/D', $number, $match)) return $number;
		$whole = $match[2] === '' ? '0' : $match[2];
		$text = $whole . (($match[3] ?? '') !== '' ? '.' . $match[3] : '');
		return ($match[1] === '-' && $text !== '0' ? '-' : '') . $text;
	}

	// The meaning of a column from its header levels: null (no attribute column), a reason, or attribute, unit and point.
	private function byHeader(array $levels, array $lines, array $conditions): array|string|null
	{
		// What one text names: exactly one of a template title, a unit or a condition title, else nothing.
		$name = static function(string $text) use ($lines, $conditions): ?array {
			$folded = self::fold($text);
			$named = array_values(array_unique(array_column(array_filter($lines, static fn(array $line): bool => self::fold($line['title']) === $folded), 'attrkey')));
			$unit = Items_Service_AttributeUnits::fromText($text);
			$point = $conditions['titles'][$folded] ?? [];
			if(count(array_filter([$named !== [], $unit !== null, $point !== []])) !== 1) return null;
			return $named ? ['title', $named] : ($unit !== null ? ['unit', $unit] : ['point', $point]);
		};
		// A text that names nothing as a whole may be a title followed by a unit or condition, e.g. "Heizleistung kW": split
		// at a space only where both sides name something, and only if exactly one split does. Each rest is split once, so
		// overlapping names of the tenant cost polynomial time, not exponential.
		$splits = [];
		$split = static function(string $text) use (&$split, &$splits, $name): ?array {
			if(array_key_exists($text, $splits)) return $splits[$text];
			if($found = $name($text)) return $splits[$text] = [$found];
			$ways = [];
			$spaces = array_keys(array_filter(mb_str_split($text), static fn(string $char): bool => $char === ' '));
			if(count($spaces) < self::HEADER_WORDS) foreach($spaces as $at) {
				$left = $name(mb_substr($text, 0, $at));
				$right = $left ? $split(mb_substr($text, $at + 1)) : null;
				if($right) $ways[] = array_merge([$left], $right);
				if(count($ways) > 1) break;
			}
			return $splits[$text] = count($ways) === 1 ? $ways[0] : null;
		};
		$titles = $units = $points = [];
		$other = false;
		foreach($levels as $level) foreach(self::parts((string)$level) as $part) {
			$found = $split($part);
			if($found === null) { $other = true; continue; }
			foreach($found as [$type, $value]) {
				if($type === 'title') $titles[] = $value;
				elseif($type === 'unit') $units[] = $value;
				else $points[] = $value;
			}
		}
		if(!$titles) return null;
		if($other) return 'header_unknown';
		if(count($titles) > 1 || count($titles[0]) > 1) return 'attribute_ambiguous';
		if(count($units) > 1) return 'unit_ambiguous';
		if(count($points) > 1 || $points && count($points[0]) > 1) return 'condition_ambiguous';
		return $this->meaning($titles[0][0], $units[0] ?? null, $points[0][0] ?? null, $lines);
	}

	// The meaning of a column header or row label by the rule: the entry whose header texts name it, or null.
	private function byRule(array $rule, string $label, array $lines, array $conditions): array|string|null
	{
		foreach((array)($rule['attributes'] ?? []) as $entry) {
			if(!in_array($label, array_map(static fn($text): string => self::fold((string)$text), (array)($entry['headers'] ?? [])), true)) continue;
			$condition = null;
			if(($entry['condition'] ?? null) !== null) {
				$condition = $conditions['references'][(string)$entry['condition']] ?? null;
				if(!$condition) return 'condition_unknown';
			}
			$unit = $entry['unit'] ?? null;
			if($unit !== null && !Items_Service_AttributeUnits::known((string)$unit)) return 'unit_unknown';
			return $this->meaning((string)$entry['attrkey'], $unit, $condition, $lines);
		}
		return null;
	}

	// Attribute, unit and point checked against the template line they belong to.
	private function meaning(string $attrkey, ?string $unit, ?array $condition, array $lines): array|string
	{
		$own = array_values(array_filter($lines, static fn(array $line): bool => $line['attrkey'] === $attrkey));
		if(!$own) return 'attribute_not_in_template';
		$exact = $condition ? array_values(array_filter($own, static fn(array $line): bool => $line['conditionkey'] === $condition['conditionkey'])) : [];
		$general = array_values(array_filter($own, static fn(array $line): bool => $line['conditionkey'] === ''));
		$line = $exact[0] ?? $general[0] ?? null;
		if(!$line) return $condition ? 'condition_line' : 'condition_missing';
		// A point needs a line of that condition or of a condition kind; a line without kind takes no point from a table.
		if($condition && !$exact && $line['conditionkind'] === null) return 'condition_line';
		if($condition && $line['conditionkind'] !== null && $line['conditionkind'] !== $condition['kind']) return 'condition_kind';
		if(!$condition && $line['conditionkind'] !== null) return 'condition_missing';
		if($line['datatype'] === 'boolean') return 'datatype';
		if($line['datatype'] !== 'number' && $unit !== null) return 'unit_mismatch';
		if($line['datatype'] === 'number' && $line['unitcode'] !== null) {
			// A unit without symbol (a count, a ratio) is not written in a header.
			if($unit === null && Items_Service_AttributeUnits::symbol($line['unitcode']) === '') $unit = $line['unitcode'];
			if($unit === null) return 'unit_missing';
			if(!Items_Service_AttributeUnits::convertible($unit, $line['unitcode'])) return 'unit_mismatch';
		}
		return ['attrkey' => $attrkey, 'set' => $line['settitle'], 'title' => $line['title'], 'datatype' => $line['datatype'], 'unitcode' => $unit, 'lineunit' => $line['unitcode'],
			'condition' => $condition ? $condition['conditionkey'] . '@' . $condition['revision'] : null, 'conditionid' => $condition ? (int)$condition['id'] : null, 'allowed' => $line['allowed'],
			'multivalue' => (int)$line['multivalue'] === 1];
	}

	// The value of a clear cell for its meaning: ['value' => text], ['none' => true] or ['unclear' => reason]; numbers under
	// the number format $number of the rule, if any.
	private static function cell(array $cell, array $meaning, ?array $number): array
	{
		if($cell['state'] !== 'ok') return ['unclear' => 'cell_unclear'];
		$text = trim((string)preg_replace('/\s+/u', ' ', (string)$cell['text']));
		if(in_array($text, self::NONE, true)) return ['none' => true];
		if($meaning['datatype'] === 'text') return mb_strlen($text) > 255 ? ['unclear' => 'text_long'] : ['value' => $text];
		if($meaning['datatype'] === 'enum') {
			foreach((array)$meaning['allowed'] as $code => $label) if(self::fold((string)$code) === self::fold($text) || self::fold((string)$label) === self::fold($text)) return ['value' => (string)$code];
			return ['unclear' => 'choice'];
		}
		$read = self::number($text, $number);
		if($read !== null) return $read;
		// A number with its unit in the cell, only the unit of its column.
		if(!preg_match('/^(\S+) (\S+)$/u', $text, $match)) return ['unclear' => 'number'];
		$unit = Items_Service_AttributeUnits::fromText($match[2]);
		if($unit === null) return ['unclear' => 'number'];
		if($unit !== $meaning['unitcode']) return ['unclear' => 'unit_cell'];
		return self::number($match[1], $number) ?? ['unclear' => 'number'];
	}

	// A plain decimal number as text with a point, or null; 1.500 or 1,500 may be a thousand and is unclear. Under a number
	// format the reading of Items_Service_SourceFormat::plain(), its reason when it holds a number back.
	private static function number(string $text, ?array $format = null): ?array
	{
		$text = str_replace('−', '-', $text);
		if($format !== null) {
			try {
				$plain = Items_Service_SourceFormat::plain($text, $format, 0, 'value');
			} catch(Items_Service_ImportValueError $error) {
				return in_array($error->reason, ['decimal_ambiguous', 'decimal_format'], true) ? ['unclear' => $error->reason] : null;
			}
			return preg_match('/^[+-]?\d+(?:\.\d+)?$/D', $plain) ? ['value' => ltrim($plain, '+')] : null;
		}
		if(!preg_match('/^([+-]?)(\d+)(?:([.,])(\d+))?$/', $text, $match)) return null;
		if(isset($match[3]) && strlen($match[4]) === 3 && $match[2] !== '0') return ['unclear' => 'number_thousands'];
		return ['value' => ($match[1] === '-' ? '-' : '') . $match[2] . (isset($match[3]) ? '.' . $match[4] : '')];
	}

	// A header level and the bracketed parts after a space at its end: "Heizleistung [kW] (A7/W35)" is three parts, while
	// "dB(A)" stays one.
	private static function parts(string $level): array
	{
		$level = trim((string)preg_replace('/\s+/u', ' ', $level));
		$parts = [];
		while(preg_match('/^(.*\S)\s+[\[(]([^\[\]()]+)[\])]$/u', $level, $match)) {
			array_unshift($parts, trim($match[2]));
			$level = $match[1];
		}
		if($level !== '') array_unshift($parts, $level);
		return $parts;
	}

	private static function fold(string $text): string
	{
		return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $text)));
	}

	// The technical group of each item of the tenant, id => group id or null.
	private function groups(array $itemIds): array
	{
		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
		if(!$itemIds) return [];
		return array_map(static fn($group) => $group === null ? null : (int)$group, $this->db->fetchPairs('SELECT id, techgroupid FROM item WHERE clientid = ? AND deleted = 0 AND ' . $this->db->quoteInto('id IN (?)', $itemIds), [$this->clientId]));
	}

	// The template lines of each technical group of the tenant, group id => lines.
	private function lines(array $groupIds): array
	{
		if(!$groupIds) return [];
		$lines = [];
		foreach($this->db->fetchAll("SELECT t.categoryid, l.attrkey, l.settitle, l.title, l.datatype, l.allowed_json, l.unitcode, l.conditionkind, l.conditionkey, l.multivalue FROM category g JOIN itematrtemplate t ON t.clientid = g.clientid AND t.categoryid = g.id AND t.deleted = 0"
			. ' JOIN itematrtemplateline l ON l.clientid = t.clientid AND l.templateid = t.id AND l.deleted = 0'
			. " WHERE g.clientid = ? AND g.type = 'technical' AND g.deleted = 0 AND " . $this->db->quoteInto('g.id IN (?)', $groupIds) . ' ORDER BY l.ordering, l.id', [$this->clientId]) as $row) {
			$lines[(int)$row['categoryid']][] = ['allowed' => $row['allowed_json'] === null ? null : (array)json_decode($row['allowed_json'], true)] + $row;
		}
		return $lines;
	}

	// The conditions of the tenant that are not removed: by reference key@revision, and by the folded title of the latest
	// revision of each key (a list, as two keys may share a title).
	private function conditions(): array
	{
		$references = $latest = [];
		foreach($this->db->fetchAll('SELECT id, conditionkey, revision, kind, title FROM itematrcondition WHERE clientid = ? AND deleted = 0 ORDER BY conditionkey, revision', [$this->clientId]) as $row) {
			$references[$row['conditionkey'] . '@' . (int)$row['revision']] = $row;
			$latest[$row['conditionkey']] = $row;
		}
		$titles = [];
		foreach($latest as $row) $titles[self::fold((string)$row['title'])][] = $row;
		return ['references' => $references, 'titles' => $titles];
	}
}
