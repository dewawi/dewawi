<?php

// The relations sheet of the product import: relations between items of the tenant by item number, checked as
// Items_Service_ItemRelation checks them and written only through it, inside the import's transaction (which locks the
// tenant row before the items). A relation is identified by its item, related item and type. Its period comes from the
// file, an empty cell meaning no limit; a missing column and an empty note keep the stored value. `approved` is exported
// only: the import never confirms, a new relation starts unconfirmed and a changed period withdraws a confirmation.
// The file order sets the order per item and type. 'add' keeps the stored relations the file does not list, 'replace'
// removes those of each item on the sheet.
class Items_Service_RelationImport
{
	public const FIELDS = ['sku', 'type', 'relatedsku', 'validfrom', 'validuntil', 'note', 'approved'];
	private const REASONS = ['ITEMS_RELATION_INVALID' => 'relation_type', 'ITEMS_RELATION_DATE_INVALID' => 'relation_date', 'ITEMS_RELATION_PERIOD' => 'relation_period', 'ITEMS_RELATION_NOTE_LONG' => 'relation_note'];
	private const CHUNK = 1000;
	private $adapter;
	private int $clientId;
	private Items_Service_ItemRelation $relations;

	public function __construct($adapter, int $clientId)
	{
		$this->adapter = $adapter;
		$this->clientId = $clientId;
		$this->relations = new Items_Service_ItemRelation();
	}

	// The plan of the sheet: ['relations' => [key => entry], 'remove' => [stored relations], 'items' => [item id => SKU],
	// 'retained' => [stored relations]]. $identities maps SKUs to items (new items of the file with negative ids); rows
	// with an item that cannot be decided reliably are skipped and counted in $skipped; refusals are row errors.
	public function prepare(array $rows, array $identities, array $ambiguous, array $spaced, bool $reliable, Items_Service_ImportValidation $validation, string $mode, int &$skipped): array
	{
		$resolve = static function(array $row, string $field) use ($identities, $ambiguous, $spaced, $validation): ?int {
			$sku = $row[$field];
			if(!$validation->required($row, $field)) return null;
			$reason = isset($ambiguous[$sku]) ? 'ambiguous_sku' : (isset($spaced[$sku]) ? 'sku_space' : (isset($identities[$sku]) ? null : 'reference_missing'));
			if($reason !== null) $validation->add($row, $field, $reason);
			return $reason === null ? (int)$identities[$sku]['id'] : null;
		};
		$accepted = [];
		foreach($rows as $row) {
			if(!empty($row['_invalid'])) continue;
			$unknown = array_filter(['sku', 'relatedsku'], static fn($field) => trim($row[$field]) !== '' && !isset($identities[$row[$field]]) && !isset($ambiguous[$row[$field]]) && !isset($spaced[$row[$field]]));
			if(!$reliable && $unknown) { $skipped++; continue; }
			$validation->checked($row);
			$item = $resolve($row, 'sku');
			$related = $resolve($row, 'relatedsku');
			$type = strtolower(trim($row['type']));
			if($validation->required($row, 'type') && !in_array($type, Items_Service_ItemRelation::TYPES, true)) $validation->add($row, 'type', 'relation_type');
			if($item === null || $related === null || $validation->failed($row, 'type')) continue;
			if($item === $related) { $validation->add($row, 'relatedsku', 'relation_self'); continue; }
			$accepted[] = [$row, $item, $related, $type];
		}
		$stored = $this->stored(array_values(array_unique(array_filter(array_column($accepted, 1), static fn($id) => $id > 0))));
		$relations = $groups = [];
		foreach($accepted as [$row, $item, $related, $type]) {
			$key = $item.':'.$related.':'.$type;
			if(isset($relations[$key])) { $validation->add($row, 'relatedsku', 'relation_duplicate', ['line' => (string)$relations[$key]['line']]); continue; }
			$old = $stored[$key] ?? null;
			$value = static fn(string $field): string => array_key_exists($field, $row) && ($field !== 'note' || trim($row[$field]) !== '') ? $row[$field] : (string)($old[$field] ?? '');
			$values = $this->values($row, $type, $value('validfrom'), $value('validuntil'), $value('note'), $validation);
			if($values === null) continue;
			$relations[$key] = ['line' => (int)$row['_line'], 'sku' => $row['sku'], 'item' => $item, 'related' => $related, 'type' => $type, 'stored' => $old, 'ordering' => 0] + $values;
			$groups[$item.':'.$type][] = $key;
			// The import never writes the confirmation: a differing value is named in the preview.
			$approved = $old && !($old['validfrom'] !== $values['from'] || $old['validuntil'] !== $values['until']) ? (int)$old['approved'] : 0;
			if(array_key_exists('approved', $row) && trim($row['approved']) !== '' && trim($row['approved']) !== (string)$approved) $validation->notice($row, 'approved', 'relation_approval', ['approved' => (string)$approved]);
		}
		// A successor that would follow on a variant of its item or close a circle with the stored or planned successors.
		$pairs = $lines = [];
		foreach($relations as $key => $entry) if($entry['type'] === 'successor' && !$entry['stored']) $pairs[$key] = [$entry['item'], $entry['related']];
		$rowsByLine = array_column($rows, null, '_line');
		foreach($pairs ? $this->relations->successorConflicts($pairs) : [] as $key => $conflict) {
			$validation->add($rowsByLine[$relations[$key]['line']], 'relatedsku', $conflict === 'ITEMS_RELATION_VARIANT' ? 'relation_variant' : 'relation_circle');
			unset($relations[$key]);
		}
		// The file order is the order per item and type, unless it is the stored order of the same relations.
		foreach($groups as $keys) {
			$keys = array_values(array_filter($keys, static fn($key) => isset($relations[$key])));
			$storedOrder = array_values(array_intersect(array_keys($stored), $keys));
			$keep = count($storedOrder) === count($keys) && $storedOrder === $keys;
			foreach($keys as $position => $key) $relations[$key]['ordering'] = $keep ? (int)$relations[$key]['stored']['ordering'] : $position;
		}
		$items = $remove = [];
		foreach($accepted as [$row, $item]) $items[$item] = $row['sku'];
		foreach($stored as $key => $relation) if(!isset($relations[$key]) && isset($items[(int)$relation['itemid']])) $remove[] = $relation;
		foreach($relations as $key => $entry) {
			$old = $entry['stored'];
			$relations[$key]['action'] = !$old ? 'create' : ($old['validfrom'] === $entry['from'] && $old['validuntil'] === $entry['until'] && $old['note'] === $entry['note'] && (int)$old['ordering'] === $entry['ordering'] ? 'unchanged' : 'update');
			$relations[$key]['withdrawn'] = $old && (int)$old['approved'] && ($old['validfrom'] !== $entry['from'] || $old['validuntil'] !== $entry['until']);
		}
		return ['relations' => $relations, 'items' => $items, 'remove' => $mode === 'replace' ? $remove : [], 'retained' => $mode === 'replace' ? [] : $remove];
	}

	// The counts of a plan for the preview.
	public static function summary(array $plan): array
	{
		$actions = array_count_values(array_column($plan['relations'] ?? [], 'action'));
		$lists = static fn(array $relations): int => count(array_unique(array_column($relations, 'itemid')));
		return ['relations' => count($plan['relations'] ?? []), 'relationLists' => count($plan['items'] ?? []), 'createdRelations' => $actions['create'] ?? 0, 'changedRelations' => $actions['update'] ?? 0,
			'unchangedRelations' => $actions['unchanged'] ?? 0, 'withdrawnApprovals' => count(array_filter(array_column($plan['relations'] ?? [], 'withdrawn'))),
			'retainedRelations' => count($plan['retained'] ?? []), 'retainedRelationLists' => $lists($plan['retained'] ?? []),
			'removedRelations' => count($plan['remove'] ?? []), 'removedRelationLists' => $lists($plan['remove'] ?? []),
			'removedConfirmedRelations' => count(array_filter(array_column($plan['remove'] ?? [], 'approved')))];
	}

	// Writes a plan; $resolved maps the placeholder ids of new items to the created ones. Removals come first, so that a
	// successor chain is checked without them.
	public function save(array $plan, array $resolved): void
	{
		foreach($plan['remove'] as $relation) $this->relations->remove((int)$relation['id']);
		$id = static fn(int $item): int => $item < 0 ? (int)$resolved[$item] : $item;
		foreach($plan['relations'] as $entry) {
			[$from, $until] = [(string)$entry['from'], (string)$entry['until']];
			if($entry['action'] === 'update') $this->relations->update((int)$entry['stored']['id'], $from, $until, $entry['note'], $entry['ordering']);
			elseif($entry['action'] === 'create') {
				$relation = $this->relations->add($id($entry['item']), $id($entry['related']), $entry['type'], $from, $until, $entry['note']);
				if($entry['ordering']) $this->relations->update($relation, $from, $until, $entry['note'], $entry['ordering']);
			}
		}
	}

	// The checked period and note as Items_Service_ItemRelation stores them; a refusal is an error of its column.
	private function values(array $row, string $type, string $from, string $until, string $note, Items_Service_ImportValidation $validation): ?array
	{
		foreach(['validfrom' => [$from, '', ''], 'validuntil' => ['', $until, ''], 'note' => ['', '', $note], '' => [$from, $until, $note]] as $field => [$checkFrom, $checkUntil, $checkNote]) {
			try { $values = Items_Service_ItemRelation::validate($type, $checkFrom, $checkUntil, $checkNote); }
			catch(DomainException | InvalidArgumentException $e) {
				$validation->add($row, $field ?: 'validuntil', self::REASONS[$e->getMessage()] ?? 'invalid');
				return null;
			}
		}
		return $values;
	}

	// The stored relations of the items whose two items exist, by key, in the order the item page shows them.
	private function stored(array $itemIds): array
	{
		$result = [];
		foreach(array_chunk($itemIds, self::CHUNK) as $chunk) {
			$select = $this->adapter->select()->from(['r' => 'itemrelation'], ['id', 'itemid', 'relateditemid', 'type', 'approved', 'validfrom', 'validuntil', 'note', 'ordering'])
				->join(['i' => 'item'], 'i.id = r.itemid AND i.clientid = r.clientid AND i.deleted = 0', [])
				->join(['t' => 'item'], 't.id = r.relateditemid AND t.clientid = r.clientid AND t.deleted = 0', ['relatedsku' => 't.sku'])
				->where('r.clientid = ?', $this->clientId)->where('r.deleted = 0')->where('r.itemid IN (?)', $chunk)
				->order(['r.itemid', 'r.type', 'r.ordering', 't.sku', 'r.id']);
			foreach($this->adapter->fetchAll($select) as $row) $result[$row['itemid'].':'.$row['relateditemid'].':'.$row['type']] = $row;
		}
		return $result;
	}
}
