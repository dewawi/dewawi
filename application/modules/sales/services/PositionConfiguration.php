<?php

// Item option rules (Items_Service_OptionRules) applied to the positions of a sales document, per main position: its
// sub-positions are the chosen options when their code names exactly one option of the main position's item and their item
// is that option's item. Other sub-positions (free texts, other articles) are not part of the configuration. Options are
// read from the item client of the current client, so items of other clients never match.
class Sales_Service_PositionConfiguration
{
	public const DOCUMENTS = ['quote'];

	private array $options = [];

	public function __construct(private int $itemClientId) {}

	public static function forCurrentClient(): self
	{
		$client = Zend_Registry::isRegistered('Client') ? (array)Zend_Registry::get('Client') : [];
		return new self(!empty($client['parentid']) ? (int)($client['modules']['items'] ?? 0) : (int)($client['id'] ?? 0));
	}

	// [master id => ['master' => row, 'positions' => [id => row], 'conflicts' => …, 'missing' => …, 'open' => [id => code],
	// 'unknown' => [id => code], 'ambiguous' => [id => code]] for main positions with item options or kept wishes. `open` are
	// chosen options without a decided price (0 or empty while the option is not standard equipment); `unknown` unpriced
	// sub-positions of the item that name no option of it any more (a customer wish kept in a draft, also when the item has no
	// options left); `ambiguous` unpriced sub-positions of the item whose code names several of its options.
	public function evaluate(iterable $positions): array
	{
		$masters = $children = $result = [];
		foreach($positions as $position) {
			$row = is_array($position) ? $position : (method_exists($position, 'toArray') ? $position->toArray() : (array)$position);
			if(empty($row['masterid'])) $masters[(int)$row['id']] = $row; else $children[(int)$row['masterid']][(int)$row['id']] = $row;
		}
		foreach($masters as $id => $master) {
			// Only main positions with item sub-positions can hold a configuration; others need no option lookup.
			if(!array_filter($children[$id] ?? [], static fn(array $child): bool => trim((string)($child['sku'] ?? '')) !== '' && (int)($child['itemid'] ?? 0) > 0)) continue;
			// Items of other clients are never evaluated; an own item without options keeps its wishes open.
			$options = $this->options((int)($master['itemid'] ?? 0));
			if($options === null) continue;
			$chosen = $unknown = $ambiguous = [];
			$byCode = [];
			foreach($options as $option) $byCode[trim((string)$option['sku'])][] = $option;
			foreach($children[$id] ?? [] as $childId => $child) {
				$code = trim((string)($child['sku'] ?? ''));
				$matches = $byCode[$code] ?? [];
				$itemId = (int)($child['itemid'] ?? 0);
				if($code === '' || $itemId < 1) continue;
				if(count($matches) === 1 && in_array($itemId, [(int)$matches[0]['itemid'], (int)$master['itemid']], true)) $chosen[$childId] = $code;
				// Without a price it is a kept wish for an option that no longer exists or is no longer unique, never a free
				// position; the item itself as a sub-position is not an option.
				elseif($itemId === (int)$master['itemid'] && $code !== trim((string)($master['sku'] ?? '')) && (!is_numeric($child['price'] ?? null) || (float)$child['price'] == 0.0)) {
					if($matches) $ambiguous[$childId] = $code; else $unknown[$childId] = $code;
				}
			}
			if(!$chosen && !$unknown && !$ambiguous) continue;
			$configuration = Items_Service_OptionRules::configuration($options, $chosen);
			$open = [];
			foreach($chosen as $childId => $code) {
				$price = $children[$id][$childId]['price'] ?? null;
				$status = Items_Service_OptionRules::priceStatus($configuration['options'][$code]['price'] ?? null);
				if(!isset($configuration['conflicts'][$childId]) && $status !== 'included' && (!is_numeric($price) || (float)$price == 0.0)) $open[$childId] = $code;
			}
			$result[$id] = ['master' => $master, 'positions' => $children[$id] ?? [], 'chosen' => $chosen, 'conflicts' => $configuration['conflicts'], 'missing' => $configuration['missing'],
				'open' => $open, 'unknown' => $unknown, 'ambiguous' => $ambiguous, 'options' => $configuration['options'], 'contents' => $configuration['contents']];
		}
		return $result;
	}

	// Options each main position of an item can still take as an addition, [master id => [code => true]], decided from its own
	// sub-positions only: not chosen or contained there, no conflict with its valid choice (alternatives, exclusions in both
	// directions, package contents, unavailable or incomplete packages) and every requirement met by that choice, package
	// contents or standard equipment. Codes naming several options and items of other clients are never offered.
	public function additions(iterable $positions): array
	{
		$states = $this->evaluate($positions);
		$result = [];
		foreach($positions as $position) {
			$row = is_array($position) ? $position : (method_exists($position, 'toArray') ? $position->toArray() : (array)$position);
			if(!empty($row['masterid']) || !($options = $this->options((int)($row['itemid'] ?? 0)))) continue;
			$state = $states[(int)$row['id']] ?? null;
			$chosen = $state ? array_diff_key($state['chosen'], $state['conflicts']) : [];
			$contents = $state['contents'] ?? [];
			$result[(int)$row['id']] = [];
			foreach(array_keys(Items_Service_OptionRules::configuration($options, [])['options']) as $code) {
				if(in_array($code, $chosen, true) || isset($contents[$code])) continue;
				$check = Items_Service_OptionRules::configuration($options, $chosen + ['new' => $code]);
				if(!isset($check['conflicts']['new']) && !array_filter($check['missing'], static fn(array $missing): bool => $missing['key'] === 'new')) $result[(int)$row['id']][$code] = true;
			}
		}
		return $result;
	}

	// Hard conflicts of $after that $before did not have (a change must not add one; an existing faulty draft stays
	// correctable step by step). Returns the first new conflict with its master, or null.
	public function newConflict(iterable $before, iterable $after): ?array
	{
		$signature = static fn(array $conflict): string => implode('|', [$conflict['reason'], $conflict['code'], $conflict['other'] ?? '', $conflict['via'] ?? '', $conflict['with'] ?? '']);
		$known = [];
		foreach($this->evaluate($before) as $masterId => $state) foreach($state['conflicts'] as $conflict) $known[$masterId][$signature($conflict)] = true;
		foreach($this->evaluate($after) as $masterId => $state) foreach($state['conflicts'] as $childId => $conflict) {
			// A copied main position is compared with the position it was copied from.
			if(!isset($known[$masterId][$signature($conflict)]) && !$this->knownElsewhere($known, $signature($conflict), $masterId, $before)) return ['master' => $masterId, 'position' => $childId, 'state' => $state] + $conflict;
		}
		return null;
	}

	// Deliberate replacement: the chosen sub-positions of a main position ($state from evaluate()) that adding the option
	// $code would conflict with, [position id => code] (empty when it fits as an addition), or null when the option cannot be
	// chosen even without them (unavailable, an incomplete package, chosen or contained already). Entries of an existing
	// faulty draft are never part of it, and nothing else of the draft (free texts, other articles, prices) is touched.
	// The main position the equipment choices of an inquiry belong to: the first created main position of the inquired
	// machine, so that a copy or a changed order of identical machines never takes them over.
	public static function inquiryMaster(iterable $positions, array $equipment): ?int
	{
		$master = null;
		foreach($positions as $position) {
			$row = method_exists($position, 'toArray') ? $position->toArray() : (array)$position;
			if(empty($row['masterid']) && (int)($row['itemid'] ?? 0) > 0 && (int)$row['itemid'] === (int)($equipment['machine']['itemid'] ?? 0)) $master = min($master ?? (int)$row['id'], (int)$row['id']);
		}
		return $master;
	}

	public static function replacement(array $state, string $code): ?array
	{
		$options = array_values($state['options']);
		$chosen = array_diff_key($state['chosen'], $state['conflicts']);
		if(!isset($state['options'][$code]) || in_array($code, $chosen, true) || isset($state['contents'][$code])) return null;
		// The new option first: every entry that conflicts with it is reported, never the option itself.
		$first = Items_Service_OptionRules::configuration($options, ['new' => $code] + $chosen);
		if(isset($first['conflicts']['new'])) return null;
		$drop = array_intersect_key($chosen, $first['conflicts']);
		$after = Items_Service_OptionRules::configuration($options, array_diff_key($chosen, $drop) + ['new' => $code]);
		return isset($after['conflicts']['new']) ? null : $drop;
	}

	private function knownElsewhere(array $known, string $signature, int $masterId, iterable $before): bool
	{
		foreach($before as $position) if((int)(is_array($position) ? $position['id'] : $position->id) === $masterId) return false;
		foreach($known as $conflicts) if(isset($conflicts[$signature])) return true;
		return false;
	}

	// Readable explanation with the next step; $translate(key, args) formats a translation.
	public static function describe(array $conflict, callable $translate): string
	{
		$options = $conflict['state']['options'] ?? [];
		$name = static fn(?string $code): string => $code === null ? '' : (trim((string)($options[$code]['title'] ?? '')) !== '' ? trim((string)$options[$code]['title']).' ('.$code.')' : $code);
		$code = $conflict['code']; $other = $conflict['other'] ?? null; $via = $conflict['via'] ?? null; $with = $conflict['with'] ?? null;
		return match(true) {
			in_array($conflict['reason'], ['unavailable', 'package_incomplete', 'duplicate'], true) => $translate('POSITIONS_CONFIGURATION_'.strtoupper($conflict['reason']), [$name($code)]),
			// Contents chosen again: the new option is in a chosen package, a new package contains a chosen option, or two packages share contents.
			$conflict['reason'] === 'contained' => $via === $code ? $translate('POSITIONS_CONFIGURATION_CONTAINED', [$name($code), $name($other)])
				: ($via === $other ? $translate('POSITIONS_CONFIGURATION_CONTAINS_CHOSEN', [$name($code), $name($other)]) : $translate('POSITIONS_CONFIGURATION_PACKAGES', [$name($code), $name($other), $name($via)])),
			$with !== $other => $translate('POSITIONS_CONFIGURATION_PACKAGE', [$name($code), $name($other), $name($with)]),
			$via !== $code => $translate('POSITIONS_CONFIGURATION_PACKAGE_CONTENT', [$name($code), $name($other), $name($via)]),
			default => $translate($conflict['reason'] === 'alternative' ? 'POSITIONS_CONFIGURATION_ALTERNATIVE' : 'POSITIONS_CONFIGURATION_EXCLUDED', [$name($code), $name($other)]),
		};
	}

	// Equipment requirements of the inquiry a quote was prepared from ($equipment: its documented choice) that the chosen
	// options of the machine's main position do not meet yet: answers requiring a choice in named groups (also when the
	// customer left it to the supplier), and groups left to the supplier. A group is met by a chosen option or package content
	// whose option group or alternatives group has that name. Returns ['required' => [groups…], 'supplier' => [group…]].
	public static function openInquiryChoices(?array $state, array $equipment): array
	{
		$present = [];
		foreach($state === null ? [] : array_merge(array_values(array_diff_key($state['chosen'], $state['conflicts'])), array_keys($state['contents'])) as $code) {
			foreach(['set_title', 'configgroup'] as $field) if(($name = trim((string)($state['options'][$code][$field] ?? ''))) !== '') $present[$name] = true;
		}
		$met = static fn(array $groups): bool => (bool)array_filter($groups, static fn($group): bool => isset($present[trim((string)$group)]));
		$open = ['required' => [], 'supplier' => []];
		foreach($equipment['requirements'] ?? [] as $requirement) if(($requirement['type'] ?? '') === 'answer' && !$met($requirement['groups'] ?? [])) $open['required'][] = array_values($requirement['groups'] ?? []);
		foreach($equipment['supplier'] ?? [] as $supplier) if(!$met([$supplier['group'] ?? ''])) $open['supplier'][] = (string)$supplier['group'];
		return $open;
	}

	// Options of an item of the item client; null for other or deleted items.
	private function options(int $itemId): ?array
	{
		if($itemId < 1 || $this->itemClientId < 1) return null;
		if(!array_key_exists($itemId, $this->options)) {
			$items = new Zend_Db_Table('item');
			$item = $items->fetchRow($items->select()->where('id = ?', $itemId)->where('clientid = ?', $this->itemClientId)->where('deleted = ?', 0));
			$sets = [];
			if($item) foreach((new Items_Model_DbTable_Itemoptset())->setClientId($this->itemClientId)->getPositionSets($itemId) as $set) $sets[(int)$set->id] = trim((string)$set->title);
			$this->options[$itemId] = $item ? array_map(static fn($row): array => ($row = $row->toArray()) + ['set_title' => $sets[(int)($row['optsetid'] ?? 0)] ?? ''],
				iterator_to_array((new Items_Model_DbTable_Itemopt())->setClientId($this->itemClientId)->getPositions($itemId))) : null;
		}
		return $this->options[$itemId];
	}
}
