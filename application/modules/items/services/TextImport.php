<?php

// The translated website texts of the items sheet (C8): columns `<field>:<language>` (Items_Service_ProductProfiles::
// translation()) for a language of the tenant's websites that differs from its master language, the texts for every
// website of that language (Items_Service_ItemText, shopid 0). Checked by Items_Service_ItemText::validate() and written
// only through Items_Service_ItemText::save(), inside the import's transaction. A filled cell sets the text, an empty cell
// keeps the stored one unless its column was chosen to be cleared in the preview; a missing column keeps it as well. A
// column of another language is unknown and read by nobody. Texts for one website only are never touched.
class Items_Service_TextImport
{
	private $adapter;
	private int $clientId;
	private Items_Service_ItemText $texts;
	private ?array $languages = null;

	public function __construct($adapter, int $clientId)
	{
		$this->adapter = $adapter;
		$this->clientId = $clientId;
		$this->texts = new Items_Service_ItemText($clientId, $adapter);
	}

	// The translation columns among $columns that this tenant reads: [column => ['field' => ..., 'language' => ...]].
	public function columns(array $columns): array
	{
		$this->languages ??= $this->texts->languages();
		$result = [];
		foreach($columns as $column) {
			$translation = Items_Service_ProductProfiles::translation((string)$column);
			if($translation && isset($this->languages[$translation['language']])) $result[$column] = $translation;
		}
		return $result;
	}

	// Splits the item rows into the rows without the read translation columns and the translation cells by line.
	public function split(array $rows): array
	{
		$texts = [];
		foreach($rows as $index => $row) {
			$columns = $this->columns(array_keys($row));
			if(!$columns) continue;
			$texts[$index] = array_intersect_key($row, $columns + ['sku' => true, '_line' => true, '_invalid' => true]);
			$rows[$index] = array_diff_key($row, $columns);
		}
		return [$rows, $texts];
	}

	// The plan: [['item' => id (negative for a new item), 'sku', 'line', 'language', 'values', 'changes', 'kept']] for the
	// item rows the item plan checks ($lines), per language with at least one given cell; an entry without values names
	// the stored texts that empty cells kept. $clear are the chosen columns whose empty cells clear.
	public function prepare(array $rows, array $identities, array $lines, Items_Service_ImportValidation $validation, array $clear): array
	{
		$rows = array_filter($rows, static fn(array $row): bool => empty($row['_invalid']) && isset($lines[$row['_line']], $identities[$row['sku']]));
		$stored = $this->texts->forItems(array_filter(array_map(static fn(array $row): int => (int)$identities[$row['sku']]['id'], $rows), static fn(int $id): bool => $id > 0));
		$plan = [];
		foreach($rows as $row) {
			$id = (int)$identities[$row['sku']]['id'];
			$given = [];
			foreach($this->columns(array_keys($row)) as $column => $translation) {
				$value = trim((string)$row[$column]);
				if($value !== '' || in_array($column, $clear, true)) $given[$translation['language']][$column] = $translation['field'];
			}
			foreach($given as $language => $columns) {
				$values = [];
				foreach($columns as $column => $field) $values[$field] = trim((string)$row[$column]);
				$values = $validation->capture($row, array_key_first($columns), function() use ($language, $values, $columns) {
					try { return $this->texts->validate($language, 0, $values); }
					catch(Items_Service_ImportValueError $e) { throw new Items_Service_ImportValueError($e->getMessage(), $e->reason, (string)array_search($e->field, $columns, true), $e->context); }
				});
				if($values === null) continue;
				$old = $stored[$id][$language] ?? array_fill_keys(Items_Service_ItemText::FIELDS, null);
				$changes = [];
				foreach($values as $field => $value) if((string)$value !== (string)$old[$field]) $changes[$field.':'.$language] = [$old[$field], $value];
				$plan[] = ['item' => $id, 'sku' => $row['sku'], 'line' => (int)$row['_line'], 'language' => $language, 'values' => $values, 'changes' => $changes,
					'kept' => array_filter(array_map(static fn(string $field) => $old[$field], array_diff_key(self::fields($row, $language), $columns)), static fn($value): bool => $value !== null && $value !== '')];
			}
			// Empty cells of a language without any given cell kept the stored texts.
			foreach($this->columns(array_keys($row)) as $column => $translation) {
				if(isset($given[$translation['language']])) continue;
				$old = $stored[$id][$translation['language']][$translation['field']] ?? null;
				if($id > 0 && $old !== null && $old !== '') $plan[] = ['item' => $id, 'sku' => $row['sku'], 'line' => (int)$row['_line'], 'language' => $translation['language'], 'values' => [], 'changes' => [], 'kept' => [$column => $old]];
			}
		}
		return $plan;
	}

	// The counts of a plan for the preview: texts of an item and language that are created or changed, or listed unchanged.
	public static function summary(array $plan): array
	{
		$given = array_filter($plan, static fn(array $entry): bool => $entry['values'] !== []);
		$changed = array_filter($given, static fn(array $entry): bool => $entry['changes'] !== []);
		return ['translatedTexts' => count($given), 'changedTexts' => count($changed), 'unchangedTexts' => count($given) - count($changed)];
	}

	// Writes the changed texts; $resolved maps the negative ids of new items to their ids.
	public function save(array $plan, array $resolved): void
	{
		$user = (int)(Zend_Registry::get('User')['id'] ?? 0);
		foreach($plan as $entry) {
			if($entry['changes'] === []) continue;
			// save() checks the values again, as text: a cleared one is empty.
			$this->texts->save($entry['item'] < 0 ? (int)$resolved[$entry['item']] : $entry['item'], $entry['language'], 0, array_map(static fn($value): string => (string)$value, $entry['values']), $user);
		}
	}

	// The read translation columns of $row for one language: [column => field].
	private static function fields(array $row, string $language): array
	{
		$result = [];
		foreach(array_keys($row) as $column) {
			$translation = Items_Service_ProductProfiles::translation((string)$column);
			if($translation && $translation['language'] === $language) $result[$column] = $translation['field'];
		}
		return $result;
	}
}
