<?php

// The product data export in the import format (PD-01 D): the items of the tenant or of a category with their attributes,
// options and media as an xlsx workbook or as CSV files with a manifest, or as JSON Lines to pass on (not imported). Columns
// come only from Items_Service_ProductProfiles; every file stays within the limits under which the import reads it again.
class Items_Service_ProductExport
{
	const FORMATS = ['xlsx', 'csv', 'jsonl'];

	// Excel keeps at most this many characters (UTF-16 code units) in a cell and cuts or "repairs" longer values.
	const XLSX_CELL_CHARACTERS = 32767;

	private const CHUNK = 500;

	// The attribute channel of each profile (Items_Service_AttributeVisibility) apart from full, which checks none: the
	// AI export is public; the exchange files general, technical and prices keep values at reference conditions that are
	// not released (PIM-132 E-5). Any other profile reads the AI channel.
	private const ATTRIBUTE_CHANNELS = ['ai' => 'ai', 'general' => 'exchange', 'technical' => 'exchange', 'prices' => 'exchange'];

	// The editing rules at the top of the hints sheet, as text keys of a label and its _NOTE.
	private const HINT_RULES = ['ITEMS_EXPORT_HINT_PURPOSE', 'ITEMS_EXPORT_HINT_SKU', 'ITEMS_EXPORT_HINT_EMPTY', 'ITEMS_EXPORT_HINT_ATTRIBUTES', 'ITEMS_EXPORT_HINT_READONLY'];

	// The import reads a worksheet of at most this many bytes before compression (Items_Service_ExcelImport::checkZip()).
	private const XLSX_SHEET_BYTES = 25165824;

	private $adapter;
	private int $clientId;

	// The item and column of a value too long for an Excel cell, after ITEMS_EXPORT_CELL_LIMIT.
	public ?array $refused = null;

	// The supplier terms already written to the file: a term applies to several items, but has one row.
	private array $written = [];

	// The rights are those of the item page, which shows every exported value: the route requires the item view right.
	public function __construct($adapter, int $clientId)
	{
		$this->adapter = $adapter;
		$this->clientId = $clientId;
	}

	// Checks the choice and returns what write() exports; a refusal is an InvalidArgumentException with a text key.
	// $selection are the item ids of a list selection (Items_Service_ItemSelection::resolve() with variants) instead of a category.
	public function plan(string $profile, string $format, string $category, ?array $selection = null, string $manufacturer = ''): array
	{
		if(!in_array($profile, Items_Service_ProductProfiles::PROFILES, true)) throw new InvalidArgumentException('ITEMS_EXPORT_PROFILE_INVALID');
		if(!in_array($format, self::FORMATS, true)) throw new InvalidArgumentException('ITEMS_EXPORT_FORMAT_INVALID');
		if($selection !== null && $category !== '') throw new InvalidArgumentException('ITEMS_EXPORT_CATEGORY_INVALID');
		if($selection !== null && $manufacturer !== '') throw new InvalidArgumentException('ITEMS_EXPORT_MANUFACTURER_INVALID');
		$categories = $category === '' ? null : $this->categories($category);
		$manufacturerId = $manufacturer === '' ? 0 : $this->manufacturer($manufacturer);
		// The items of the category (with its subcategories) and of the manufacturer, both if both are chosen. Variants follow
		// their item as rows of their own, also when they keep no category or manufacturer of their own; the import finds them
		// by SKU and never changes their assignment. Variants of a deleted item stay out with it.
		$scope = fn(string $alias): string => ($categories === null ? '' : ' AND '.$alias.'.catid IN ('.implode(',', $categories).')').($manufacturerId ? ' AND '.$alias.'.manufacturerid = '.$manufacturerId : '');
		$parents = 'SELECT p.id FROM item p WHERE p.clientid = '.$this->clientId.' AND p.deleted = 0 AND IFNULL(p.parentid, 0) = 0'.$scope('p');
		$filter = 'i.clientid = '.$this->clientId.' AND i.deleted = 0 AND ((IFNULL(i.parentid, 0) = 0'.$scope('i').') OR i.parentid IN ('.$parents.'))';
		if($selection !== null) $filter .= ' AND i.id IN ('.(implode(',', array_map('intval', $selection)) ?: '0').')';
		$ids = array_map('intval', $this->adapter->fetchCol('SELECT i.id FROM item i WHERE '.$filter.' ORDER BY IF(IFNULL(i.parentid, 0) = 0, i.id, i.parentid), IFNULL(i.parentid, 0) <> 0, i.id'));
		if(!$ids) throw new InvalidArgumentException('ITEMS_EXPORT_EMPTY');
		$itemColumns = array_keys($this->adapter->describeTable('item'));
		$sheets = [];
		$references = [];
		$makers = null;
		foreach(Items_Service_ProductProfiles::sheets($profile) as $sheet) {
			// The suppliers and their terms are purchase data of contacts: the sheet leaves whole with both rights or not at all.
			if(in_array($sheet, ['suppliers', 'terms'], true) && (!DEEC_Permission::purchasePrices('view') || !$this->mayViewContacts())) continue;
			$columns = Items_Service_ProductProfiles::profile($profile, $sheet, Items_Service_ProductProfiles::columns($sheet, $itemColumns));
			if($sheet === 'items') {
				// Purchase data and manufacturer list prices leave only with the right to view purchase prices.
				if(!DEEC_Permission::purchasePrices('view')) $columns = array_values(array_diff($columns, Items_Model_Entity_Item::PURCHASE_FIELDS, Items_Service_ProductProfiles::LIST_PRICES));
				// The production partner is a contact: it leaves only with the right to view contacts, as on the item page.
				if(!$this->mayViewContacts()) $columns = array_values(array_diff($columns, ['producer']));
				$columns = $this->mediaColumns($columns, $filter);
				foreach(Items_Service_ProductProfiles::ALIASES as $alias => $field) {
					if(!in_array($alias, $columns, true)) continue;
					[$references[$alias], $open] = $this->names($alias, array_map('intval', $this->adapter->fetchCol('SELECT DISTINCT i.'.$field.' FROM item i WHERE '.$filter.' AND i.'.$field.' <> 0')));
					// A reference without a unique name is named by its stored ID beside the name, only in its rows (VM-66).
					if($open) { array_splice($columns, array_search($alias, $columns, true) + 1, 0, [$field]); $references[$field] = array_fill_keys($open, true); }
				}
				$columns = Items_Service_ProductProfiles::translations($profile, $columns, array_keys((new Items_Service_ItemText($this->clientId, $this->adapter))->languages()));
			}
			// The source data set of a value is technical data: it leaves only with the right to view it, as on the item page.
			if($sheet === 'attributes' && !$this->mayViewDatasets()) $columns = array_values(array_diff($columns, ['sourcedataset']));
			// The manufacturer of attributes and options by its name as on the items sheet, with the stored ID beside it in the
			// rows whose name is not unique (VM-55).
			if(in_array($sheet, ['attributes', 'options'], true) && in_array('manufacturer', $columns, true)) {
				$used = fn(string $table): string => 'SELECT e.manufacturerid FROM '.$table.' e WHERE e.clientid = '.$this->clientId.' AND e.deleted = 0 AND e.manufacturerid <> 0 AND e.parentid IN (SELECT i.id FROM item i WHERE '.$filter.')';
				if($makers === null) { [$names, $open] = $this->names('manufacturer', array_map('intval', $this->adapter->fetchCol($used('itematr').' UNION '.$used('itemopt')))); $makers = [$names, array_fill_keys($open, true)]; }
				if($makers[1]) array_splice($columns, array_search('manufacturer', $columns, true) + 1, 0, ['manufacturerid']);
			}
			$sheets[$sheet] = $columns;
		}
		// The attribute templates of the items' technical groups, for reading in a workbook or CSV archive of the full profile,
		// only if one has a line; JSON Lines hold one item per line and leave them out.
		if($profile === 'full' && $format !== 'jsonl' && $this->templateLines($ids)) $sheets['templates'] = Items_Service_ProductProfiles::TEMPLATE_COLUMNS;
		// The missing public attributes of the AI export, as soon as an item's group has a public template line; JSON Lines
		// carry them per item.
		if($profile === 'ai' && array_filter($this->templateLines($ids), [self::class, 'gapLine'])) $sheets['gaps'] = Items_Service_ProductProfiles::GAP_COLUMNS;
		// The hints on editing the AI export in a workbook or CSV archive, in the language of the user.
		if($profile === 'ai' && $format !== 'jsonl') $sheets['hints'] = Items_Service_ProductProfiles::HINT_COLUMNS;
		$locale = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate')->getLocale() : 'de_DE';
		return ['profile' => $profile, 'format' => $format, 'category' => $categories ? $categories[0] : null, 'ids' => $ids, 'sheets' => $sheets, 'references' => $references, 'makers' => $makers, 'locale' => $locale];
	}

	// The most items a list selection may name for $format: the rows of a file that the import reads again.
	public function selectionLimit(string $format): int
	{
		return $this->limits($format)['rows'];
	}

	// Writes the archive of $plan to $stream; a file over the import limits is refused before anything is returned.
	public function write(array $plan, $stream): void
	{
		$limits = $this->limits($plan['format']);
		if($plan['format'] === 'jsonl') { $this->writeLines($plan, $stream, $limits); return; }
		$this->written = [];
		$workbook = new Items_Service_ProductWorkbook($stream, $plan['format']);
		// A workbook names the formats that hold more: CSV files have their limits per sheet.
		$refusal = $plan['format'] === 'xlsx' ? 'ITEMS_EXPORT_LIMIT_XLSX' : 'ITEMS_EXPORT_LIMIT';
		$start = ftell($stream);
		$cells = 0;
		$counts = [];
		foreach($plan['sheets'] as $sheet => $columns) {
			if(count($columns) > $limits['columns']) throw new InvalidArgumentException($refusal);
			if(!$limits['workbook']) $cells = 0;
			$workbook->sheet($sheet, $columns);
			$key = array_search($sheet === 'options' ? 'parentsku' : 'sku', $columns, true);
			$cells += $plan['format'] === 'xlsx' ? count($columns) : 0;
			$line = 1;
			// The templates and hints sheets list each template or column once, not once per chunk of items.
			foreach(in_array($sheet, ['templates', 'hints'], true) ? [$plan['ids']] : array_chunk($plan['ids'], self::CHUNK) as $ids) {
				foreach($this->rows($sheet, $ids, $columns, $plan) as $row) {
					$cells += $plan['format'] === 'xlsx' ? count(array_filter($row, static fn($value) => $value !== null && $value !== '')) : count($row);
					if(++$line - 1 > $limits['rows'] || $cells > $limits['cells']) throw new InvalidArgumentException($refusal);
					// Never cut silently: a value Excel would shorten refuses the workbook and names its item and column.
					if($plan['format'] === 'xlsx') foreach($row as $index => $value) {
						$value = (string)($value ?? '');
						if(strlen($value) <= self::XLSX_CELL_CHARACTERS || strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) / 2 <= self::XLSX_CELL_CHARACTERS) continue;
						$this->refused = ['sku' => $key === false ? '' : (string)$row[$key], 'column' => $columns[$index]];
						throw new InvalidArgumentException('ITEMS_EXPORT_CELL_LIMIT');
					}
					$workbook->row($row, $line);
					if($workbook->bytes() > $limits['bytes'] || $workbook->stringBytes() > $limits['strings']) throw new InvalidArgumentException($refusal);
				}
			}
			$counts[$sheet] = $line - 1;
		}
		$workbook->finish($this->manifest($plan, $counts));
		if($plan['format'] === 'xlsx' && ftell($stream) - $start > $limits['file']) throw new InvalidArgumentException($refusal);
	}

	// What the import reads of one file: data rows and cells per sheet (CSV, also for JSON Lines) or workbook, columns and
	// uncompressed bytes per sheet, and for a workbook its shared strings (with a small reserve for their frame) and file
	// size.
	protected function limits(string $format): array
	{
		return $format === 'xlsx'
			? ['rows' => Items_Service_ExcelImport::MAX_ROWS - 1, 'cells' => Items_Service_ExcelImport::MAX_CELLS, 'columns' => Items_Service_ExcelImport::MAX_COLUMNS, 'bytes' => self::XLSX_SHEET_BYTES, 'strings' => Items_Service_ExcelImport::MAX_SHARED_STRINGS - 1024, 'file' => Items_Service_ExcelImport::MAX_BYTES, 'workbook' => true]
			: ['rows' => Items_Service_CsvImport::MAX_ROWS, 'cells' => Items_Service_CsvImport::MAX_CELLS, 'columns' => Items_Service_CsvImport::MAX_COLUMNS, 'bytes' => Items_Service_CsvImport::MAX_BYTES, 'strings' => PHP_INT_MAX, 'file' => PHP_INT_MAX, 'workbook' => false];
	}

	// One JSON object per item in the order of the other formats, with the keys of the items sheet and the entries of the other
	// sheets of the profile nested under their sheet name. Values are as stored: text, numbers as text, null for NULL, and
	// without formula protection, because nothing reads the file as a spreadsheet. The limits are those of the CSV files.
	private function writeLines(array $plan, $stream, array $limits): void
	{
		$start = ftell($stream);
		$lists = array_diff_key($plan['sheets'], ['items' => true]);
		$rows = $cells = array_fill_keys(array_keys($plan['sheets']), 0);
		foreach($plan['sheets'] as $columns) if(count($columns) > $limits['columns']) throw new InvalidArgumentException('ITEMS_EXPORT_LIMIT');
		$count = static function(string $sheet, array $row) use(&$rows, &$cells, $limits): void {
			if(++$rows[$sheet] > $limits['rows'] || ($cells[$sheet] += count($row)) > $limits['cells']) throw new InvalidArgumentException('ITEMS_EXPORT_LIMIT');
		};
		foreach(array_chunk($plan['ids'], self::CHUNK) as $ids) {
			$entries = [];
			foreach($lists as $sheet => $columns) foreach($this->rows($sheet, $ids, $columns, $plan) as $id => $row) {
				$count($sheet, $row);
				$entries[$id][$sheet][] = array_combine($columns, $row);
			}
			foreach($this->rows('items', $ids, $plan['sheets']['items'], $plan) as $id => $row) {
				$count('items', $row);
				$line = array_combine($plan['sheets']['items'], $row);
				foreach($lists as $sheet => $columns) $line[$sheet] = $entries[$id][$sheet] ?? [];
				fwrite($stream, json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
				if(ftell($stream) - $start > $limits['bytes'] * count($plan['sheets'])) throw new InvalidArgumentException('ITEMS_EXPORT_LIMIT');
			}
		}
	}

	// The marker of the file: it only describes the format and grants nothing on import.
	public function manifest(array $plan, array $counts): array
	{
		$ids = array_keys(array_diff_key($plan['references'], Items_Service_ProductProfiles::ALIASES));
		return [
			'format' => Items_Service_ProductWorkbook::PROPERTY,
			'version' => 1,
			'profile' => $plan['profile'],
			// Profiles other than the full export leave internal attributes out (from PD-02 P1 through their visibility).
			'attributes' => $plan['profile'] === 'full' ? 'all' : 'public',
			// Lists of attributes and options other than the full export leave out columns or rows: their import adds, never replaces.
			'lists' => $plan['profile'] === 'full' ? 'complete' : 'partial',
			'csv' => $plan['format'] === 'csv' ? ['separator' => ';', 'enclosure' => '"', 'bom' => true, 'apostrophe' => 'reversible'] : null,
			'references' => $ids,
			'sheets' => array_map(static fn($columns) => ['columns' => $columns], array_diff_key($plan['sheets'], Items_Service_ProductArchive::READ_ONLY)),
			'rows' => array_diff_key($counts, Items_Service_ProductArchive::READ_ONLY),
			// Files of the archive that no import reads (attribute templates, gaps and hints).
			...(($readOnly = array_keys(array_intersect_key(Items_Service_ProductArchive::READ_ONLY, $plan['sheets']))) ? ['readonly' => $readOnly] : []),
			'created' => date('Y-m-d'),
		];
	}

	// The category with its subcategories; a category of another tenant or type is refused.
	private function categories(string $category): array
	{
		$all = (new Application_Model_DbTable_Category(['db' => $this->adapter]))->setClientId($this->clientId)->getCategories('item');
		if(!preg_match('/^[1-9]\d*$/D', $category) || !isset($all[(int)$category])) throw new InvalidArgumentException('ITEMS_EXPORT_CATEGORY_INVALID');
		$ids = [(int)$category];
		for($index = 0; $index < count($ids); $index++) foreach($all as $id => $row) if((int)$row['parentid'] === $ids[$index] && !in_array((int)$id, $ids, true)) $ids[] = (int)$id;
		return $ids;
	}

	// A manufacturer of the tenant that is not removed; another tenant's, a removed or an unknown one is refused.
	private function manufacturer(string $manufacturer): int
	{
		if(!preg_match('/^[1-9]\d*$/D', $manufacturer) || !$this->adapter->fetchOne('SELECT id FROM manufacturer WHERE id = ? AND clientid = ? AND deleted = 0', [(int)$manufacturer, $this->clientId])) throw new InvalidArgumentException('ITEMS_EXPORT_MANUFACTURER_INVALID');
		return (int)$manufacturer;
	}

	// Media patterns become numbered columns, as many as the item with the most files of the kind needs, each number with
	// the parts of its kind in the order of the profile (a download with its facts).
	private function mediaColumns(array $columns, string $filter): array
	{
		$counts = $this->adapter->fetchPairs('SELECT m.type, MAX(m.files) FROM (SELECT m.type, COUNT(*) AS files FROM media m JOIN item i ON i.id = m.parentid AND i.clientid = m.clientid WHERE '.$filter.' AND m.module = ? AND m.controller = ? AND m.deleted = 0 AND m.type IN (?, ?) GROUP BY m.type, m.parentid) m GROUP BY m.type', ['items', 'item', 'image', 'download']);
		$parts = $result = [];
		foreach($columns as $column) if(preg_match('/^(image|media)\{n\}([a-z]+)$/D', $column, $match)) $parts[$match[1]][] = $match[2];
		foreach($columns as $column) {
			if(!preg_match('/^(image|media)\{n\}url$/D', $column, $match)) { if(!str_contains($column, '{n}')) $result[] = $column; continue; }
			for($n = 1; $n <= (int)($counts[$match[1] === 'image' ? 'image' : 'download'] ?? 0); $n++) foreach($parts[$match[1]] as $part) $result[] = $match[1].$n.$part;
		}
		return $result;
	}

	// [names, open] of the stored references $used of the exported rows: the name or path of each that the import resolves,
	// and the IDs of those without a unique name, which the file names by their ID beside the name. An ambiguous name is
	// still written, as the import accepts it beside its ID; a removed reference or one whose name would not read back
	// unchanged has none.
	private function names(string $alias, array $used): array
	{
		$field = Items_Service_ProductProfiles::ALIASES[$alias];
		if(!$used) return [[], []];
		$table = Items_Model_DbTable_Item::IMPORT_REFERENCES[$field][0];
		$rows = array_column(Items_Service_CsvImport::references($this->adapter, $this->clientId, $table), null, 'id');
		// As in the import, a series is named by its title among the active series, categories by their path.
		if($alias === 'series') $rows = array_filter($rows, static fn(array $row): bool => $row['type'] === 'series' && (int)$row['activated'] === 1);
		$names = $open = [];
		foreach($used as $id) {
			if(!isset($rows[$id])) { $open[] = $id; continue; }
			if($alias === 'category' || $alias === 'shopcategory') {
				$type = $alias === 'category' ? 'item' : 'shop';
				$name = $this->path($rows, $id, $type);
				if($name === null) { $open[] = $id; $name = $this->path($rows, $id, $type, false); }
			} else {
				$label = Items_Model_DbTable_Item::IMPORT_NAME_REFERENCES[$alias][1];
				$name = (string)$rows[$id][$label];
				$same = array_filter($rows, static fn($row) => $label === 'rate' ? (float)$row[$label] === (float)$name : (string)$row[$label] === $name);
				if(count($same) !== 1 || trim($name) !== $name || $name === '') $open[] = $id;
				if(trim($name) !== $name || $name === '') $name = null;
			}
			$names[$id] = $name;
		}
		return [$names, $open];
	}

	// The path "A > B" that the import resolves to exactly this category, or null. Not $unique: the path the import
	// compares with the category's ID beside it, also where a title repeats under one parent; null where a title would not
	// read back unchanged.
	private function path(array $rows, int $id, string $type, bool $unique = true): ?string
	{
		$titles = [];
		for($current = $id, $depth = 0; $current !== 0; $current = (int)$rows[$current]['parentid']) {
			$row = $rows[$current] ?? null;
			if(!$row || $row['type'] !== $type || ++$depth > 32 || (string)$row['title'] === '') return null;
			if($unique ? str_contains((string)$row['title'], ' > ') : trim((string)$row['title']) !== (string)$row['title']) return null;
			$siblings = array_filter($rows, static fn($other) => (int)$other['parentid'] === (int)$row['parentid'] && $other['title'] === $row['title'] && $other['type'] === $type && ($type !== 'shop' || (int)$other['shopid'] === (int)$row['shopid']));
			if($unique && count($siblings) !== 1) return null;
			array_unshift($titles, (string)$row['title']);
		}
		return implode(' > ', $titles);
	}

	// The rows of one sheet for a chunk of items, by item id, in the order the import gives back unchanged; null where nothing
	// is stored.
	// The right to view contacts, as the item page asks for it before it names a contact.
	private function mayViewContacts(): bool
	{
		return Zend_Registry::isRegistered('User') && (new DEEC_Permission((array)Zend_Registry::get('User')))->hasPermission('contacts', 'contact', 'view');
	}

	// [key => path] of the given technical groups (key => category id) of the tenant; a group that is removed, no longer
	// technical or not named by a unique path is missing.
	private function technicalGroups(array $groups): array
	{
		if(!$groups) return [];
		$rows = array_column(Items_Service_CsvImport::references($this->adapter, $this->clientId, 'category'), null, 'id');
		$paths = [];
		foreach($groups as $key => $id) if(isset($rows[(int)$id]) && ($path = $this->path($rows, (int)$id, 'technical')) !== null) $paths[$key] = $path;
		return $paths;
	}

	// The lines of the live templates of the technical groups of the given items, in template and line order, each with the
	// path of its group; a group without a unique path stays out with its template.
	private function templateLines(array $ids): array
	{
		$groups = [];
		foreach(array_chunk($ids, self::CHUNK) as $chunk) $groups += array_flip(array_map('intval', $this->adapter->fetchCol('SELECT DISTINCT techgroupid FROM item WHERE clientid = ? AND deleted = 0 AND techgroupid IS NOT NULL AND id IN ('.implode(',', $chunk).')', [$this->clientId])));
		$paths = $this->technicalGroups(array_combine(array_keys($groups), array_keys($groups)));
		if(!$paths) return [];
		$lines = $this->adapter->fetchAll('SELECT t.categoryid, l.* FROM itematrtemplate t JOIN itematrtemplateline l ON l.templateid = t.id AND l.clientid = t.clientid AND l.deleted = 0'
			.' WHERE t.clientid = ? AND t.deleted = 0 AND t.categoryid IN ('.implode(',', array_keys($paths)).') ORDER BY t.ordering, t.id, l.ordering, l.id', [$this->clientId]);
		return array_map(static fn($line) => ['path' => $paths[(int)$line['categoryid']]] + $line, $lines);
	}

	// A gap of the AI export: a public template line without a reference condition. A line bound to an operating point stays
	// out until the AI export names its condition in words (PIM-132 L10); its key never leaves in the AI profile.
	private static function gapLine(array $line): bool
	{
		return $line['visibility'] === 'public' && $line['conditionkey'] === '';
	}

	private function mayViewDatasets(): bool
	{
		return Zend_Registry::isRegistered('User') && (new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission('items', 'technicaldataset', 'view');
	}

	// The contact client of the exported items (Items_Service_ItemSupplier::contactClient()), if it is the user's; else 0.
	private function contactClient(): int
	{
		$owner = (new Application_Model_DbTable_Client())->fetchRow(['id = ?' => $this->clientId]);
		$clientId = $owner ? Items_Service_ItemSupplier::contactClient(Application_Model_DbTable_Client::modules($owner->toArray())) : 0;
		return $clientId > 0 && Zend_Registry::isRegistered('Client') && $clientId === Items_Service_ItemSupplier::contactClient(Zend_Registry::get('Client')) ? $clientId : 0;
	}

	// The rows of the hints sheet: the editing rules, then label and note of each column of the other data sheets in file
	// order. A numbered media column and a translation column take the hint of their pattern (image{n}url, shoptitle:{language}).
	private function hints(array $plan): Generator
	{
		$translate = new DEEC_Translate($plan['locale']);
		$translate->loadModule('items');
		$language = substr($translate->getLocale(), 0, 2);
		$hints = require dirname(__DIR__).'/data/field-hints.php';
		foreach(self::HINT_RULES as $rule) yield 0 => [null, null, $translate->t($rule), $translate->t($rule.'_NOTE')];
		foreach(array_diff_key($plan['sheets'], Items_Service_ProductArchive::READ_ONLY) as $sheet => $columns) foreach($columns as $column) {
			$translation = Items_Service_ProductProfiles::translation($column);
			$key = isset($hints[$sheet][$column]) ? $column : ($translation ? $translation['field'].':{language}' : preg_replace('/^(image|media)\d+([a-z]+)$/D', '$1{n}$2', $column));
			$hint = $hints[$sheet][$key] ?? null;
			yield 0 => [$plan['format'] === 'csv' ? $sheet.'.csv' : Items_Service_ProductWorkbook::TITLES[$sheet], $column, $hint['label'][$language] ?? $column, $hint['note'][$language] ?? null];
		}
	}

	private function rows(string $sheet, array $ids, array $columns, array $plan): Generator
	{
		if($sheet === 'templates') {
			foreach($this->templateLines($ids) as $line) yield (int)$line['categoryid'] => array_map(static fn($column) => match($column) {
				'technicalgroup' => $line['path'],
				'choices' => $line['datatype'] === 'enum' ? $line['allowed_json'] : null,
				default => $line[$column] }, $columns);
			return;
		}
		if($sheet === 'hints') {
			yield from $this->hints($plan);
			return;
		}
		$in = implode(',', $ids);
		if($sheet === 'gaps') {
			// Per item in export order the gap lines of its live group that it has no value for, by the rule of the templates.
			$lines = [];
			foreach(array_filter($this->templateLines($ids), [self::class, 'gapLine']) as $line) $lines[(int)$line['categoryid']][] = $line;
			$present = Items_Service_AttributeTemplates::present($this->adapter, $this->clientId, $ids, array_merge(...array_values($lines)));
			$items = $this->adapter->fetchAssoc('SELECT id, sku, techgroupid FROM item WHERE clientid = ? AND deleted = 0 AND techgroupid IS NOT NULL AND id IN ('.$in.')', [$this->clientId]);
			foreach($ids as $id) foreach(isset($items[$id]) ? $lines[(int)$items[$id]['techgroupid']] ?? [] : [] as $line) {
				if(isset($present[$id][(int)$line['id']])) continue;
				// A choice lists only its stored codes: the labels leave in the AI export only after PIM-132 P3b.
				yield $id => array_map(static fn($column) => match($column) { 'sku' => $items[$id]['sku'], 'choices' => $line['datatype'] === 'enum' ? json_encode(array_map('strval', array_keys(json_decode($line['allowed_json'], true))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, default => $line[$column] }, $columns);
			}
			return;
		}
		$items = $this->adapter->fetchAssoc('SELECT * FROM item WHERE clientid = ? AND deleted = 0 AND id IN ('.$in.')', [$this->clientId]);
		if($sheet === 'items') {
			$media = [];
			foreach($this->adapter->fetchAll('SELECT parentid, type, url, title, ordering, '.implode(', ', Application_Service_Documents::DOWNLOAD_FACTS).' FROM media WHERE clientid = ? AND module = ? AND controller = ? AND deleted = 0 AND type IN (?, ?) AND parentid IN ('.$in.') ORDER BY parentid, ordering, id', [$this->clientId, 'items', 'item', 'image', 'download']) as $file) {
				$media[$file['parentid']][$file['type'] === 'image' ? 'image' : 'media'][] = $file;
			}
			// Values the import only reads: the SKU of a variant's parent, the address of the item on its website (the first
			// slug, as the shop takes it) and the title of its shipping class there. A parent, slug or class of another
			// tenant or website, or a removed one, leaves the cell empty.
			$read = [];
			// The model names of the items (aliases of type model, Items_Service_AliasImport), as the import reads them. A name
			// with the separator would read back as two: it stays out, and the import, which never removes a name, keeps it.
			if(in_array(Items_Service_AliasImport::COLUMN, $columns, true)) foreach($this->adapter->fetchAll("SELECT itemid, value FROM itemalias WHERE clientid = ? AND type = 'model' AND deleted = 0 AND itemid IN (".$in.') ORDER BY itemid, value, id', [$this->clientId]) as $alias) {
				if(str_contains($alias['value'], Items_Service_AliasImport::SEPARATOR)) continue;
				$read[Items_Service_AliasImport::COLUMN][$alias['itemid']] = isset($read[Items_Service_AliasImport::COLUMN][$alias['itemid']]) ? $read[Items_Service_AliasImport::COLUMN][$alias['itemid']].Items_Service_AliasImport::SEPARATOR.' '.$alias['value'] : $alias['value'];
			}
			if(in_array('variantof', $columns, true)) $read['variantof'] = $this->adapter->fetchPairs('SELECT i.id, p.sku FROM item i JOIN item p ON p.id = i.parentid AND p.clientid = i.clientid AND p.deleted = 0 WHERE i.clientid = ? AND i.id IN ('.$in.')', [$this->clientId]);
			if(in_array('slug', $columns, true)) foreach($this->adapter->fetchAll("SELECT s.entityid, s.slug FROM slug s JOIN item i ON i.id = s.entityid AND i.clientid = s.clientid AND i.shopid = s.shopid WHERE s.clientid = ? AND s.module = 'shops' AND s.controller = 'item' AND s.deleted = 0 AND i.shopid > 0 AND s.entityid IN (".$in.') ORDER BY s.id', [$this->clientId]) as $slug) $read['slug'][$slug['entityid']] ??= $slug['slug'];
			if(in_array('shippingclass', $columns, true)) $read['shippingclass'] = $this->adapter->fetchPairs('SELECT i.id, c.title FROM item i JOIN shopitemshipping a ON a.itemid = i.id AND a.clientid = i.clientid AND a.shopid = i.shopid AND a.deleted = 0'
				.' JOIN shopshippingclass c ON c.id = a.classid AND c.clientid = a.clientid AND c.shopid = a.shopid AND c.deleted = 0 WHERE i.clientid = ? AND i.shopid > 0 AND i.id IN ('.$in.')', [$this->clientId]);
			// The production partner by number and name as the item page shows it, only a contact of the items' contact client
			// that is not removed and only while that is the user's contact client.
			if(in_array('producer', $columns, true) && ($contacts = $this->contactClient()) > 0) {
				foreach($this->adapter->fetchAll('SELECT i.id, c.contactid, c.name1, c.name2 FROM item i JOIN contact c ON c.id = i.producerid AND c.clientid = ? AND c.deleted = 0 WHERE i.clientid = ? AND i.id IN ('.$in.')', [$contacts, $this->clientId]) as $producer) {
					$read['producer'][$producer['id']] = trim($producer['contactid'].' · '.$producer['name1'].' '.$producer['name2']);
				}
			}
			// The path of the item's technical group; a removed, retyped or ambiguous group leaves the cell empty, never its id.
			if(in_array('technicalgroup', $columns, true)) $read['technicalgroup'] = $this->technicalGroups($this->adapter->fetchPairs('SELECT id, techgroupid FROM item WHERE clientid = ? AND techgroupid IS NOT NULL AND id IN ('.$in.')', [$this->clientId]));
			$listPrices = array_intersect($columns, Items_Service_ProductProfiles::LIST_PRICES) ? (new Items_Service_PriceList($this->adapter, $this->clientId))->current($ids) : [];
			$listFields = ['listprice' => 'amount', 'listpricecurrency' => 'currency', 'listpriceunit' => 'priceunit', 'listpricedate' => 'validfrom'];
			// Translated texts of the tenant's items for every website of a language; a language without a website stays out.
			$translated = array_filter(array_combine($columns, array_map([Items_Service_ProductProfiles::class, 'translation'], $columns)));
			$texts = $translated ? (new Items_Service_ItemText($this->clientId, $this->adapter))->forItems($ids) : [];
			foreach($ids as $id) {
				if(!isset($items[$id])) continue;
				$item = $items[$id];
				$row = [];
				foreach($columns as $column) {
					if(isset($listFields[$column])) $row[] = isset($listPrices[$id]) ? (string)$listPrices[$id][$listFields[$column]] : null;
					elseif(preg_match('/^(image|media)(\d+)(url|title|ordering|'.implode('|', Application_Service_Documents::DOWNLOAD_FACTS).')$/D', $column, $match)) $row[] = $media[$id][$match[1]][$match[2] - 1][$match[3]] ?? null;
					elseif(isset(Items_Service_ProductProfiles::ALIASES[$column], $plan['references'][$column])) $row[] = $plan['references'][$column][(int)$item[Items_Service_ProductProfiles::ALIASES[$column]]] ?? null;
					elseif(isset($plan['references'][$column])) $row[] = isset($plan['references'][$column][(int)$item[$column]]) ? (string)$item[$column] : null;
					elseif(isset($read[$column])) $row[] = $read[$column][$id] ?? null;
					elseif(isset($translated[$column])) $row[] = $texts[$id][$translated[$column]['language']][$translated[$column]['field']] ?? null;
					else $row[] = $item[$column] ?? null;
				}
				yield $id => $row;
			}
			return;
		}
		if($sheet === 'documents') {
			// The documents of the library each item uses, as its documents block shows them to the user (full profile only).
			// The import finds the item by its SKU, so items without one or with a repeated SKU have no rows.
			$bySku = [];
			foreach($items as $id => $item) $bySku[(string)$item['sku']][] = (int)$id;
			$entries = [];
			foreach((new Application_Service_DocumentList($this->adapter, $this->clientId))->export(array_keys($items)) as $row) {
				$entry = array_combine(Application_Service_DocumentList::FIELDS, $row);
				if($entry['sku'] !== '' && count($bySku[$entry['sku']] ?? []) === 1) $entries[$bySku[$entry['sku']][0]][] = array_map(static fn($column) => $entry[$column], $columns);
			}
			foreach($ids as $id) foreach($entries[$id] ?? [] as $row) yield $id => $row;
			return;
		}
		if($sheet === 'suppliers') {
			// The suppliers of each item as its suppliers tab lists them, the usual one first. A supplier whose contact is removed
			// or not of the contact client stays out, as the import keeps such a row; the import finds the item by its SKU.
			$suppliers = (new Items_Service_ItemSupplier())->forItems(array_keys($items));
			foreach($ids as $id) foreach(isset($items[$id]) && (string)$items[$id]['sku'] !== '' ? $suppliers[$id] ?? [] : [] as $supplier) {
				if($supplier['contactnumber'] === null) continue;
				yield $id => array_map(static fn($column) => match($column) { 'sku' => $items[$id]['sku'], 'supplier' => $supplier['contactnumber'], 'suppliername' => $supplier['supplier'], default => $supplier[$column] }, $columns);
			}
			return;
		}
		if($sheet === 'terms') {
			// The terms of the items' suppliers (Items_Service_SupplierTerms::forItems()): a workbook or CSV file lists each once,
			// under the first exported item it applies to, and then those that apply to none of them, so that 'replace' of a
			// partial export removes nothing the file did not show; JSON Lines name a term under every item it applies to. The
			// scope target is named as the import resolves it; a name the import cannot resolve exactly makes its row fail there
			// instead of widening the term. A term whose supplier contact is removed or foreign, or whose target is removed or
			// not the tenant's, stays out, and the import keeps it.
			$names = [];
			foreach(Items_Service_TermImport::SCOPES as $column => $field) $names[$column] = array_column(Items_Service_CsvImport::references($this->adapter, $this->clientId, $column), null, 'id');
			$names['category'] = array_filter($names['category'], static fn(array $category): bool => $category['type'] === 'item');
			$listed = static fn(array $term): bool => $term['contactnumber'] !== null && !array_filter(Items_Service_TermImport::SCOPES, static fn(string $field, string $column): bool => $term[$field] !== null && !isset($names[$column][$term[$field]]), ARRAY_FILTER_USE_BOTH);
			$row = fn(array $term): array => array_map(fn($column) => match($column) {
				'supplier' => $term['contactnumber'], 'suppliername' => $term['supplier'],
				'manufacturer', 'brand' => $term[Items_Service_TermImport::SCOPES[$column]] === null ? null : (string)$names[$column][$term[Items_Service_TermImport::SCOPES[$column]]]['name'],
				'category' => $term['catid'] === null ? null : $this->path($names['category'], (int)$term['catid'], 'item') ?? (string)$names['category'][$term['catid']]['title'],
				default => $term[$column] }, $columns);
			$terms = array_filter((new Items_Service_SupplierTerms())->forItems(array_keys($items)), $listed);
			foreach($ids as $id) foreach($terms as $termId => $term) {
				if(!in_array($id, $term['itemids'], true) || ($plan['format'] !== 'jsonl' && isset($this->written[$termId]))) continue;
				$this->written[$termId] = true;
				yield $id => $row($term);
			}
			if($plan['format'] !== 'jsonl') foreach($terms as $termId => $term) {
				if(isset($this->written[$termId])) continue;
				$this->written[$termId] = true;
				yield (int)reset($ids) => $row($term);
			}
			return;
		}
		if($sheet === 'relations') {
			// Relations to removed or foreign items stay out, as on the item page; expired ones belong to the round trip. The AI
			// export leaves out relations that need a confirmation and have none, so that no unconfirmed compatibility, successor
			// or replacement reads as one. Each item's relations follow in type order and in the order of the item page, which
			// the import keeps when the file lists them so.
			$entries = [];
			foreach($this->adapter->fetchAll('SELECT r.itemid, r.type, t.sku AS relatedsku, r.validfrom, r.validuntil, r.note, r.approved FROM itemrelation r JOIN item t ON t.id = r.relateditemid AND t.clientid = r.clientid AND t.deleted = 0'
				.' WHERE r.clientid = ? AND r.deleted = 0 AND r.itemid IN ('.$in.')'.($plan['profile'] === 'ai' ? $this->adapter->quoteInto(' AND (r.type NOT IN (?) OR r.approved = 1)', Items_Service_ItemRelation::CONFIRMED) : '')
				.' ORDER BY r.itemid, '.$this->adapter->quoteInto('FIELD(r.type, ?)', Items_Service_ItemRelation::TYPES).', r.ordering, t.sku, r.id', [$this->clientId]) as $entry) $entries[$entry['itemid']][] = $entry;
			// The import finds both items by SKU, so a relation of an item without one cannot be written back.
			foreach($ids as $id) foreach(isset($items[$id]) && (string)$items[$id]['sku'] !== '' ? $entries[$id] ?? [] : [] as $entry) {
				if((string)$entry['relatedsku'] === '') continue;
				yield $id => array_map(static fn($column) => $column === 'sku' ? $items[$id]['sku'] : $entry[$column], $columns);
			}
			return;
		}
		[$table, $sets, $setField, $key] = $sheet === 'attributes' ? ['itematr', 'itematrset', 'atrsetid', 'sku'] : ['itemopt', 'itemoptset', 'optsetid', 'parentsku'];
		// Groups in their order, the entries of each group in theirs; the import numbers both again in file order.
		$entries = [];
		// With the release of the reference condition (PIM-132 E-5) and its wording, which only a released one shows.
		$level = $sheet === 'attributes' ? ', s.id AS _setid, s.visibility AS _setvisibility, '.Items_Service_AttributeVisibility::conditionPublic('e').' AS '.Items_Service_AttributeVisibility::CONDITION_FIELD
			.', c.title AS _conditiontitle, c.basis AS _conditionbasis' : '';
		$conditions = $sheet === 'attributes' ? ' LEFT JOIN itematrcondition c ON c.id = e.conditionid AND c.clientid = e.clientid' : '';
		foreach($this->adapter->fetchAll('SELECT e.*, s.title AS _set'.$level.' FROM '.$table.' e LEFT JOIN '.$sets.' s ON s.id = e.'.$setField.' AND s.clientid = e.clientid AND s.deleted = 0'.$conditions.' WHERE e.clientid = ? AND e.deleted = 0 AND e.parentid IN ('.$in.') ORDER BY s.ordering, s.id, e.ordering, e.id', [$this->clientId]) as $entry) $entries[$entry['parentid']][] = $entry;
		// Reference condition and source data set by key@revision, never by id, read once for all rows (PD-02 P3).
		$references = $sheet === 'attributes' && array_intersect(['condition', 'sourcedataset'], $columns) ? (new Items_Service_AttributeReferences($this->adapter, $this->clientId))->references(array_merge([], ...array_values($entries))) : [];
		foreach($ids as $id) foreach(isset($items[$id]) ? $entries[$id] ?? [] : [] as $entry) {
			// The one place where attributes are read: only the full export contains every attribute, the other profiles only
			// public ones (Items_Service_AttributeVisibility, channel of ATTRIBUTE_CHANNELS); the AI profile so leaves out the
			// values at reference conditions that are not released (Items_Service_ProductProfiles::aiOmitted()).
			if($sheet === 'attributes' && $plan['profile'] !== 'full'
				&& !Items_Service_AttributeVisibility::visible(self::ATTRIBUTE_CHANNELS[$plan['profile']] ?? 'ai', $entry, $entry['_setid'] === null ? null : ['visibility' => $entry['_setvisibility']])) continue;
			$row = [];
			foreach($columns as $column) {
				if($column === $key) $row[] = $items[$entry['parentid']]['sku'];
				elseif($column === 'set') $row[] = $entry['_set'] ?? null;
				elseif($column === 'setvisibility') $row[] = $entry['_setvisibility'] ?? null;
				elseif($column === 'condition') $row[] = $references['conditions'][$entry['conditionid']] ?? null;
				elseif($column === Items_Service_ProductProfiles::CONDITION_TEXT) $row[] = $entry['conditionid'] === null ? null
					: Items_Service_AttributeConditions::publicText(['title' => $entry['_conditiontitle'], 'basis' => $entry['_conditionbasis']]);
				elseif($column === 'sourcedataset') $row[] = $references['datasets'][$entry['sourcedatasetid']] ?? null;
				elseif($column === 'reviewstate') $row[] = Items_Service_AttributeReview::state($entry) ?: null;
				elseif($column === 'reviewed') $row[] = $entry['reviewed'] === null ? null : substr($entry['reviewed'], 0, 16);
				elseif($column === 'manufacturer') $row[] = $plan['makers'][0][(int)$entry['manufacturerid']] ?? null;
				elseif($column === 'manufacturerid' && isset($plan['makers'])) $row[] = isset($plan['makers'][1][(int)$entry['manufacturerid']]) ? (string)$entry['manufacturerid'] : null;
				else $row[] = $entry[$column] ?? null;
			}
			yield (int)$entry['parentid'] => $row;
		}
	}
}
