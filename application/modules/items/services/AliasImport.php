<?php

// The model names of the items sheet (KO P-A, VM-160b): column `modelnames`, one or more names separated by `;`, kept as
// aliases of type model (Items_Service_ItemAlias), through which the take-over of manufacturer documents finds the items
// of sizes and model names (Items_Service_ItemIdentity). Names are only added: those an item already has stay, also when
// its cell does not list them, and an empty cell or a missing column changes nothing; names are removed on the item page.
// A name another item of the same manufacturer and series has, or that the file gives to two such items, would name two
// items: it is held back with a notice and given to neither. Written only through Items_Service_ItemAlias::add(), inside
// the import's transaction.
class Items_Service_AliasImport
{
	public const COLUMN = 'modelnames';
	public const SEPARATOR = ';';
	private const LENGTH = 255;

	public function __construct(private $adapter, private int $clientId)
	{
	}

	// Splits the item rows into the rows without the column and its cells by row.
	public static function split(array $rows): array
	{
		$names = [];
		foreach($rows as $index => $row) {
			if(!array_key_exists(self::COLUMN, $row)) continue;
			$names[$index] = array_intersect_key($row, [self::COLUMN => true, 'sku' => true, '_line' => true, '_invalid' => true]);
			unset($rows[$index][self::COLUMN]);
		}
		return [$rows, $names];
	}

	// The names of a cell, trimmed, each once (case is ignored), in the order of the cell.
	public static function names(string $cell): array
	{
		$names = [];
		foreach(explode(self::SEPARATOR, $cell) as $name) {
			$name = trim($name);
			if($name !== '') $names[mb_strtolower($name)] ??= $name;
		}
		return array_values($names);
	}

	/**
	 * The plan: [['item' => id (negative for a new item), 'sku', 'line', 'stored' => names, 'add' => names, 'held' => names]]
	 * for the item rows the item plan holds ($items, as Items_Model_DbTable_Item::prepareImport() gives them) with at least
	 * one name. The manufacturer and series of an item are those it has after the import.
	 */
	public function prepare(array $rows, array $items, array $identities, Items_Service_ImportValidation $validation): array
	{
		// By item id: a stored SKU may differ from the file's in case and still be the item.
		$scopes = [];
		foreach($items as [$item, $data]) {
			$field = static fn(string $name) => array_key_exists($name, $data) ? $data[$name] : ($item[$name] ?? null);
			$scopes[$item ? (int)$item['id'] : (int)($identities[(string)$data['sku']]['id'] ?? 0)] = (int)$field('manufacturerid').':'.(int)$field('seriesid');
		}
		$stored = $others = [];
		foreach($this->adapter->fetchAll("SELECT a.itemid, a.value, i.sku, i.manufacturerid, i.seriesid FROM itemalias a JOIN item i ON i.id = a.itemid AND i.clientid = a.clientid AND i.deleted = 0"
			." WHERE a.clientid = ? AND a.type = 'model' AND a.deleted = 0 ORDER BY a.itemid, a.value, a.id", [$this->clientId]) as $alias) {
			$stored[(int)$alias['itemid']][mb_strtolower($alias['value'])] = $alias['value'];
			$others[(int)$alias['manufacturerid'].':'.(int)$alias['seriesid']][mb_strtolower($alias['value'])][(int)$alias['itemid']] = (string)$alias['sku'];
		}
		$plan = [];
		foreach($rows as $row) {
			$sku = (string)($row['sku'] ?? '');
			if(!empty($row['_invalid']) || !isset($identities[$sku], $scopes[(int)$identities[$sku]['id']])) continue;
			$names = self::names((string)$row[self::COLUMN]);
			if(!$names) continue;
			$long = array_filter($names, static fn(string $name): bool => mb_strlen($name) > self::LENGTH);
			if($long) { $validation->add($row, self::COLUMN, 'model_name_long'); continue; }
			$id = (int)$identities[$sku]['id'];
			$own = $stored[$id] ?? [];
			$add = array_values(array_filter($names, static fn(string $name): bool => !isset($own[mb_strtolower($name)])));
			$plan[] = ['item' => $id, 'sku' => $sku, 'line' => (int)$row['_line'], 'scope' => $scopes[$id], 'stored' => array_values($own), 'add' => $add, 'held' => [], 'row' => $row];
		}
		// The items each name of a manufacturer and series would name: those that have it and those the file gives it to.
		$named = $others;
		foreach($plan as $entry) foreach($entry['add'] as $name) $named[$entry['scope']][mb_strtolower($name)][$entry['item']] = $entry['sku'];
		foreach($plan as &$entry) {
			foreach($entry['add'] as $index => $name) {
				$items = $named[$entry['scope']][mb_strtolower($name)];
				if(count($items) < 2) continue;
				unset($items[$entry['item']]);
				$validation->notice($entry['row'], self::COLUMN, 'model_name_held', ['name' => $name, 'items' => implode(', ', array_slice(array_values($items), 0, 5))]);
				$entry['held'][] = $name;
				unset($entry['add'][$index]);
			}
			$entry['add'] = array_values($entry['add']);
			unset($entry['row'], $entry['scope']);
		}
		unset($entry);
		return $plan;
	}

	// The counts of a plan for the preview: names in the file, names added and names held back.
	public static function summary(array $plan): array
	{
		$count = static fn(string $key): int => array_sum(array_map(static fn(array $entry): int => count($entry[$key]), $plan));
		return ['newModelNames' => $count('add'), 'heldModelNames' => $count('held')];
	}

	// Adds the names; $resolved maps the negative ids of new items to their ids.
	public function save(array $plan, array $resolved): void
	{
		$aliases = new Items_Service_ItemAlias();
		foreach($plan as $entry) foreach($entry['add'] as $name) $aliases->add($entry['item'] < 0 ? (int)$resolved[$entry['item']] : $entry['item'], 'model', $name);
	}
}
