<?php

class Items_Model_DbTable_Itematr extends DEEC_Model_DbTable_Position
{
	protected $_name = 'itematr';

	protected string $setField = 'atrsetid';
	// The technical groups the running import assigns, by planned item ID (see prepareImport()).
	private array $importGroups = [];
	// Whether the running import stores new and changed values as from AI (an AI export file, see prepareImport()).
	private bool $importAi = false;
	// The document version the running import reads its values from, see importDocument().
	private ?array $importDocument = null;

	// Stored attribute values an import writes; columns missing in the import are stored as NULL.
	const IMPORT_FIELDS = ['sku', 'title', 'value', 'image', 'description', 'price', 'taxrate', 'priceruleamount', 'priceruleaction', 'quantity', 'total', 'currency', 'uom', 'manufacturerid', 'manufacturersku',
		'attrkey', 'instancekey', 'datatype', 'unitcode', 'condition', 'sourcedataset', 'visibility'];
	// Identity, data type, unit, reference condition, source data set and visibility of an attribute (PD-02 P1–P3): an empty
	// or missing cell keeps the stored value in every mode, also for the new row of a changed value, and the identity can
	// never be cleared. setvisibility is the visibility of the row's group.
	const KEPT_FIELDS = ['attrkey', 'instancekey', 'datatype', 'unitcode', 'condition', 'sourcedataset', 'visibility'];
	// Columns that name a stored reference by its reference text (Items_Service_AttributeReferences), and the column it is
	// stored in. Files never carry the internal ids.
	const REFERENCES = ['condition' => 'conditionid', 'sourcedataset' => 'sourcedatasetid'];
	// Names of attributes and options that the import resolves to their stored ID column and label, as the name columns of
	// the items sheet (Items_Model_DbTable_Item::IMPORT_NAME_REFERENCES); the AI export names the manufacturer (VM-55).
	const IMPORT_NAMES = ['manufacturer' => ['manufacturerid', 'name']];
	// Columns of the exports that the import knows and ignores: origin and check of a value (PE-7a, full profile) and the
	// public text of its reference condition (PIM-132 E-5, AI profile) are never imported.
	const EXPORT_ONLY = ['origin', 'reviewstate', 'reviewed', 'conditiontext'];

	public function importCsv($stream, string $separator = ',', string $enclosure = '"', ?Items_Service_ImportValidation $validation = null): array
	{
		$validation = $validation ?? new Items_Service_ImportValidation();
		$rows = Items_Service_CsvImport::read($stream, $separator, $enclosure, ['sku', 'title'], $validation);
		return Items_Service_CsvImport::transaction($this->getAdapter(), $this->getClientId(), ['itematr', 'itematrset'], function() use ($rows, $validation) {
			return $this->saveImport($this->prepareImport($rows, null, $validation));
		});
	}

	// A value takes the form of its stored data type in every write, as on the item page and in the import (PD-02 P1): a
	// number with a point, a boolean 1 or 0. Anything else is refused with the reason and never stored. The caller holds
	// the row lock.
	public function updatePosition(int $id, array $data): void
	{
		if(array_key_exists('value', $data) && $data['value'] !== null && trim((string)$data['value']) !== '') {
			$row = $this->getAdapter()->fetchRow('SELECT parentid, attrkey, datatype FROM itematr WHERE id = ? AND clientid = ?', [$id, $this->getClientId()]);
			$datatype = $row['datatype'] ?? null;
			if(is_string($datatype) && $datatype !== '') {
				try {
					$data['value'] = Items_Service_AttributeIdentity::value($datatype, (string)$data['value']);
				} catch(Items_Service_ImportValueError $error) {
					throw $this->conflict('ITEMS_ATTRIBUTE_INVALID_' . strtoupper(substr($error->reason, strlen('attribute_'))));
				}
				// A choice takes only a code the template of the item's group allows (PD-02 P4).
				if($datatype === 'enum' && !array_key_exists($data['value'], (new Items_Service_AttributeTemplates())->choices((int)$row['parentid'], (string)$row['attrkey']) ?? [])) {
					throw $this->conflict('ITEMS_ATTRIBUTE_INVALID_CHOICE');
				}
			}
		}
		parent::updatePosition($id, $data);
	}

	private function conflict(string $key): DEEC_Position_ConflictException
	{
		return new DEEC_Position_ConflictException(Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate')->t($key) : $key);
	}

	// A copy is a new value: never its generated identity or its check (PE-7a), and for a keyed attribute the next free
	// instance of the same key on the item, so the active identity stays unique (PD-02 P1). The caller holds the item lock.
	protected function preparePositionCopyData(array $data): array
	{
		$data = parent::preparePositionCopyData($data);
		unset($data['activekey'], $data['reviewed'], $data['reviewedby'], $data['reviewhash']);
		if(($data['attrkey'] ?? null) !== null) {
			$data['instancekey'] = Items_Service_AttributeIdentity::nextInstance($this->getAdapter(), $this->getClientId(), (int)$data['parentid'], $data['attrkey']);
		}
		return $data;
	}

	// Values read from a document version of the tables of a manufacturer document (PIM-132 Q3): the values the import writes
	// anew are of origin document with that version and the page of their row ('_page'), and from no data set. Unchanged
	// values keep their row, origin and check.
	public function importDocument(int $sourceClientId, int $versionId): void
	{
		$this->importDocument = ['sourceclientid' => $sourceClientId, 'sourceversionid' => $versionId];
	}

	// Without $resolvePlaceholders (a DEWAWI export file) #placeholders# are text and stay as they are.
	// $mode is the list mode of the import: a changed identity of a stored attribute is refused unless replacing.
	// $groups are the technical groups the file assigns, by planned item ID (Items_Model_DbTable_Item::importGroups()).
	// $ai stores the values the import writes anew as from AI (an AI export file); unchanged values keep their origin.
	public function prepareImport(array $rows, ?array $items = null, ?Items_Service_ImportValidation $validation = null, bool $resolvePlaceholders = true, string $mode = 'replace', array $groups = [], bool $ai = false): array
	{
		$this->importGroups = $groups;
		$this->importAi = $ai;
		$validation = $validation ?? new Items_Service_ImportValidation();
		$validation->setRows($rows);
		$adapter = $this->getAdapter();
		$clientId = $this->getClientId();
		$map = [];
		foreach($rows as $row) if(empty($row['_invalid'])) { $map = $row; break; }
		$columns = $adapter->fetchAssoc("SELECT COLUMN_NAME, CHARACTER_SET_NAME, CHARACTER_MAXIMUM_LENGTH, CHARACTER_OCTET_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itematr'");
		$columns['set'] = $adapter->fetchRow("SELECT CHARACTER_SET_NAME, CHARACTER_MAXIMUM_LENGTH, CHARACTER_OCTET_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itematrset' AND COLUMN_NAME = 'title'");
		$currencies = isset($map['currency']) ? Items_Service_CsvImport::references($adapter, $clientId, 'currency') : [];
		$makers = isset($map['manufacturerid']) || isset($map['manufacturer']) ? Items_Service_CsvImport::references($adapter, $clientId, 'manufacturer') : [];
		$manufacturers = array_column($makers, 'id');
		$references = new Items_Service_AttributeReferences($adapter, (int)$clientId);
		$datasets = isset($map['sourcedataset']) ? $references->datasets(array_map('trim', array_column($rows, 'sourcedataset'))) : [];
		$conditions = isset($map['condition']) ? $references->conditions(array_map('trim', array_column($rows, 'condition'))) : [];
		// Source data sets are technical data: only who may see them names them in a file, as on the item page.
		$technical = !isset($map['sourcedataset']) || (new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission('items', 'technicaldataset', 'view');
		$attributes = $sources = [];
		$items = $items ?? Items_Service_CsvImport::items($adapter, $clientId, array_values(array_filter(array_column($rows, 'sku'), static fn($sku) => $sku !== 'FORM_CALC')), $validation);
		$current = null;
		$seen = [];
		foreach($rows as $row) {
			$validation->resources();
			if(!empty($row['_invalid'])) { $validation->checked($row); continue; }
			$source = $row;
			$identityField = 'sku';
			if(!$validation->required($row, $identityField) || $validation->failed($row, $identityField)) { $validation->checked($row); continue; }
			$line = $row['_line'];
			try {
				$row = array_intersect_key($row, array_flip(array_merge(self::IMPORT_FIELDS, array_keys(self::IMPORT_NAMES), ['set', 'setvisibility', 'dewawidiscount'])));
				if($row['sku'] === 'FORM_CALC' && (!array_key_exists('value', $row) || !array_key_exists('description', $row))) throw new Items_Service_ImportValueError('Missing FORM_CALC value or description', 'formcalc', 'value');
				$sku = $row['sku'];
				$itemId = 0;
				if($sku !== 'FORM_CALC') {
					if(empty($items[$sku])) throw new Items_Service_ImportValueError('CSV row '.$line.': unknown item SKU', 'reference_missing', 'sku');
					$itemId = (int)$items[$sku]['id'];
					$sku = $row['sku'] = $items[$sku]['sku'];
					if($itemId === 0) throw new Items_Service_ImportValueError('CSV row '.$line.': invalid item parent ID', 'reference_invalid', 'sku');
					if($resolvePlaceholders) {
						$row = Items_Service_CsvImport::placeholders($row, ['sku' => $sku]);
						$current ??= Items_Service_CsvImport::positions($adapter, $clientId, 'itematr', array_column($items, 'id'));
						foreach($current[$itemId] ?? [] as $attribute) {
							if($attribute['title'] && $attribute['description']) {
								foreach($row as $key => $value) $row[$key] = str_replace('#'.$attribute['title'].'#', $attribute['description'], $value);
							}
						}
						$validation->placeholders($row + ['_line' => $line]);
					}
				}
				$row = $this->validateImportAttribute(self::importNames($row, $makers, $line, $source, $validation), $line, $columns, $validation, $source);
				if(isset($row['currency']) && !$validation->failed($source, 'currency')) $row['currency'] = $validation->capture($source, 'currency', fn() => Items_Service_CsvImport::currency($row['currency'], $currencies, $line));
				if(!empty($row['manufacturerid']) && !in_array($row['manufacturerid'], $manufacturers)) $validation->add($source, 'manufacturerid', 'reference_missing');
				$row = $this->importKeptFields($row, $source, $validation);
				$row = $this->importReferences($row, $itemId, $conditions, $datasets, $technical, $source, $validation);
				if(array_filter(['title', 'set', 'value', 'description', ...self::KEPT_FIELDS, 'setvisibility'], static fn(string $field): bool => $validation->failed($source, $field))) { $validation->checked($source); continue; }
				$key = $sku === 'FORM_CALC'
					? [$sku, $row['title'], trim($row['description'])]
					: [$sku, $row['set'] ?? '', $row['title'], $row['value'] ?? '', $row['description'] ?? '', $row['attrkey'] ?? '', $row['instancekey'] ?? '', (string)($row['conditionid'] ?? '')];
				$key = json_encode($key);
				if(isset($seen[$key])) {
					if(!$validation->failed($seen[$key], 'title')) $validation->add($seen[$key], 'title', 'duplicate_attribute');
					throw new Items_Service_ImportValueError('CSV row '.$line.': duplicate attribute (sku, set, title, value, description)', 'duplicate_attribute', 'title');
				}
				$seen[$key] = $source;
				$row['parentid'] = $itemId;
				$row['itemid'] = $itemId;
				// The line of the file names a changed value in the preview; importPlan() takes it off the row, as the page of a
				// value from a document.
				$row['_line'] = $line;
				if($this->importDocument) $row['_page'] = $source['_page'] ?? null;
				$attributes[$itemId][] = $row;
				$sources[$itemId][] = $source;
			} catch(Items_Service_ImportValueError $e) {
				$validation->add($source, $e->field ?: $identityField, $e->reason, $e->context, $e->getMessage());
			}
			$validation->checked($source);
		}

		$this->resolveImportIdentities($attributes, $sources, $validation, $mode);
		$validation->finish();

		return $attributes;
	}

	// The reference condition and the source data set of a row (PD-02 P3), given by their references: a usable condition of
	// the tenant, an approved data set bound to the item (only with the right to see technical data); stored by id.
	private function importReferences(array $row, int $itemId, array $conditions, array $datasets, bool $technical, array $source, Items_Service_ImportValidation $validation): array
	{
		$condition = isset($row['condition']) ? trim((string)$row['condition']) : '';
		$dataset = isset($row['sourcedataset']) ? trim((string)$row['sourcedataset']) : '';
		unset($row['condition'], $row['sourcedataset']);
		if($row['sku'] === 'FORM_CALC') return $row;
		if($condition !== '' && !$validation->failed($source, 'condition')) {
			if(isset($conditions[$condition])) $row['conditionid'] = $conditions[$condition];
			else $validation->add($source, 'condition', 'attribute_condition');
		}
		if($dataset !== '' && !$validation->failed($source, 'sourcedataset')) {
			if(!$technical) $validation->add($source, 'sourcedataset', 'attribute_source_forbidden');
			elseif(in_array($itemId, $datasets[$dataset]['items'] ?? [], true)) $row['sourcedatasetid'] = $datasets[$dataset]['id'];
			else $validation->add($source, 'sourcedataset', 'attribute_sourcedataset');
		}
		return $row;
	}

	// A row of attributes or options with its names (IMPORT_NAMES) resolved into their ID columns, which are then checked as
	// a given ID: an empty name clears the reference, a name beside its filled ID follows the rule of the items sheet (VM-66).
	public static function importNames(array $row, array $manufacturers, int $line, array $source, Items_Service_ImportValidation $validation): array
	{
		foreach(self::IMPORT_NAMES as $alias => [$field, $label]) {
			if(!array_key_exists($alias, $row)) continue;
			$id = array_key_exists($field, $row) ? Items_Service_CsvImport::idCell((string)$row[$field]) : null;
			$named = $validation->capture($source, $alias, fn() => Items_Service_CsvImport::named($manufacturers, $manufacturers, $label, (string)$row[$alias], $id, $line, $alias));
			if($named !== null) $row[$field] = $named ? (string)$named : '';
			unset($row[$alias]);
		}
		return $row;
	}

	// The stored columns of import fields: references by the column they are stored in.
	private static function storedFields(array $fields): array
	{
		return array_map(static fn(string $field): string => self::REFERENCES[$field] ?? $field, $fields);
	}

	// The P1 columns of a row (PD-02 P1): an empty cell keeps the stored value, a given one is checked as on the item page.
	// Shared formulas (FORM_CALC) take no identity, data type or visibility.
	private function importKeptFields(array $row, array $source, Items_Service_ImportValidation $validation): array
	{
		$fields = [...self::KEPT_FIELDS, 'setvisibility'];
		foreach($fields as $field) if(array_key_exists($field, $row) && trim((string)$row[$field]) === '') unset($row[$field]);
		$given = array_intersect_key($row, array_flip($fields));
		if(!$given) return $row;
		if($row['sku'] === 'FORM_CALC') { $validation->add($source, (string)array_key_first($given), 'attribute_formcalc'); return $row; }
		if(isset($row['instancekey']) && !isset($row['attrkey'])) { $validation->add($source, 'instancekey', 'attribute_instance_without_key'); return $row; }
		try { $row = array_replace($row, Items_Service_AttributeIdentity::normalize(array_intersect_key($row, array_flip(self::KEPT_FIELDS)))); }
		catch(Items_Service_ImportValueError $e) { $validation->add($source, $e->field, $e->reason); }
		if(isset($row['setvisibility'])) {
			try { $row['setvisibility'] = Items_Service_AttributeVisibility::level($row['setvisibility']); }
			catch(DomainException $e) { $validation->add($source, 'setvisibility', 'attribute_visibility'); }
		}
		return $row;
	}

	// Pairs the rows of the file with the stored rows of their item (PD-02 P1) and records the pair in '_stored'. A row with
	// attrkey pairs by its identity (attrkey and instancekey), else with the only keyless stored row of its group and title,
	// which then takes the key. Rows without attrkey pair by group and title in stored order and take the key of their
	// group and title when all its stored rows share one, further rows the next free instance. Only real ambiguities and
	// contradictions are refused. Values take the form of their data type, the stored one when the file gives none. A row
	// that makes an attribute a number needs a unit (PD-02 P2); a number already stored without one stays as it is, with
	// a notice, so files exported before units existed still read back. Shared formulas (item 0) and new items have no
	// stored rows.
	// With reference conditions (PIM-132 E-6) the identity also holds the condition: a keyed row naming one pairs with the
	// stored value of its key, instance and condition, else with the one of its key and instance without condition, which
	// takes it; otherwise it is a new value at that point. A stored value of the key at another revision of the same
	// condition is refused, as revisions are switched on the conditions page only. A keyed row naming none pairs with the
	// only stored value of its key and instance, which keeps its condition; several points are refused, as is a row
	// without condition beside rows of its key with one.
	// An AI export file (PIM-132 VM-114) leaves out values by Items_Service_ProductProfiles::aiOmitted(): a row of such a
	// value, by its key and instance or by the group and title of a stored one, is refused, so the file neither names
	// nor changes it; importPlan() keeps the stored ones.
	private function resolveImportIdentities(array &$attributes, array $sources, Items_Service_ImportValidation $validation, string $mode): void
	{
		$ids = array_values(array_filter(array_keys($attributes), static fn($id): bool => $id > 0));
		[$stored, $storedSets] = $ids ? $this->importStored($ids) : [[], []];
		$lower = static fn($title): string => mb_strtolower(trim((string)$title), 'UTF-8');
		$exactTitles = array_map($lower, Items_Service_BergcoldAttributes::EXACT_TITLES);
		$exactGroups = array_map($lower, Items_Service_BergcoldAttributes::EXACT_GROUP_TITLES);
		$unit = static fn($group, $title): string => json_encode([(string)$group, (string)$title]);
		$pair = static fn(array $row): string => $row['attrkey'] . ':' . ($row['instancekey'] ?? '');
		$conditionIds = [];
		foreach([...array_merge([], ...array_values($stored)), ...array_merge([], ...array_values($attributes))] as $row) if(isset($row['conditionid'])) $conditionIds[(int)$row['conditionid']] = (int)$row['conditionid'];
		$conditionKeys = $conditionIds ? $this->getAdapter()->fetchPairs('SELECT id, conditionkey FROM itematrcondition WHERE clientid = ? AND ' . $this->getAdapter()->quoteInto('id IN (?)', array_values($conditionIds)), [$this->getClientId()]) : [];
		$released = $this->importAi ? Items_Service_AttributeVisibility::publicConditions($this->getAdapter(), $this->getClientId(), $conditionIds) : [];
		foreach($attributes as $itemId => &$rows) {
			if($itemId === 0) continue;
			$fail = static function(int $index, string $field, string $reason) use ($validation, $sources, $itemId): void { $validation->add($sources[$itemId][$index], $field, $reason); };
			$titles = array_column($storedSets[$itemId] ?? [], 'title', 'id');
			$byId = $byIdentity = $byPair = $byUnit = $used = $omittedUnits = [];
			// File rows take negative ids, so that a row at a point of its own counts as well; the release of the condition
			// it names decides for it as for a stored value (importStored()).
			$omitted = $this->importAi ? Items_Service_ProductProfiles::aiOmitted([...$stored[$itemId] ?? [], ...array_map(static fn(int $index, array $row): array => ['id' => -1 - $index, 'parentid' => $itemId,
				'attrkey' => $row['attrkey'] ?? null, 'instancekey' => $row['instancekey'] ?? null, 'conditionid' => $row['conditionid'] ?? null,
				Items_Service_AttributeVisibility::CONDITION_FIELD => isset($released[(int)($row['conditionid'] ?? 0)]) ? 1 : 0], array_keys($rows), $rows)]) : [];
			foreach($stored[$itemId] ?? [] as $row) {
				$row['_group'] = (int)$row['atrsetid'] === 0 ? '' : (string)($titles[$row['atrsetid']] ?? '');
				$byId[(int)$row['id']] = $row;
				$byUnit[$unit($row['_group'], $row['title'])][] = $row;
				if(isset($omitted[(int)$row['id']])) $omittedUnits[$unit($row['_group'], $row['title'])] = true;
				if($row['attrkey'] === null) continue;
				$byIdentity[self::importKey($row)] = $row;
				$byPair[$pair($row)][] = $row;
				$used[$row['attrkey']][] = (string)$row['instancekey'];
			}
			// Keys and instances the file names at a condition: a row of one of them without condition is ambiguous.
			$pointed = [];
			foreach($rows as $row) if(isset($row['attrkey'], $row['conditionid'])) $pointed[$pair($row)] = true;
			$files = $levels = [];
			foreach($rows as $index => $row) {
				$files[$unit($row['set'] ?? '', $row['title'])][] = $index;
				if(!isset($row['setvisibility'])) continue;
				// The level of a group is one value: a row without a group has none, rows of one group give the same.
				if(($row['set'] ?? '') === '') $fail($index, 'setvisibility', 'attribute_set_visibility_without_set');
				else $levels[$row['set']][$row['setvisibility']][] = $index;
			}
			foreach($levels as $level) if(count($level) > 1) foreach(array_merge(...array_values($level)) as $index) $fail($index, 'setvisibility', 'attribute_set_visibility_conflict');
			$claimed = $identities = [];
			$claim = static function(int $index, array $match) use (&$claimed, &$rows, $fail): void {
				if(isset($claimed[$match['id']])) { $fail($index, 'title', 'attribute_stored_twice'); return; }
				$claimed[$match['id']] = true;
				$rows[$index]['_stored'] = (int)$match['id'];
			};
			// Rows with a key first, so that rows without one leave the stored rows they take alone.
			foreach($files as $key => $indexes) {
				$keyed = array_values(array_filter($indexes, static fn(int $index): bool => isset($rows[$index]['attrkey'])));
				if(!$keyed) continue;
				if(count($keyed) < count($indexes)) { foreach(array_diff($indexes, $keyed) as $index) $fail($index, 'attrkey', 'attribute_key_mixed'); continue; }
				foreach($keyed as $index) {
					$row = $rows[$index];
					if(isset($omitted[-1 - $index])) { $fail($index, 'attrkey', 'attribute_ai_omitted'); continue; }
					$identity = self::importKey($row);
					if(isset($identities[$identity])) { $fail($index, 'attrkey', 'attribute_identity_duplicate'); continue; }
					$identities[$identity] = true;
					$used[$row['attrkey']][] = (string)($row['instancekey'] ?? '');
					$candidates = $byPair[$pair($row)] ?? [];
					if(isset($row['conditionid'])) {
						$conditionKey = $conditionKeys[(int)$row['conditionid']] ?? null;
						$revision = array_filter($candidates, static fn(array $stored): bool => $stored['conditionid'] !== null && (int)$stored['conditionid'] !== (int)$row['conditionid'] && ($conditionKeys[(int)$stored['conditionid']] ?? null) === $conditionKey);
						if($revision && !isset($byIdentity[$identity])) { $fail($index, 'condition', 'attribute_condition_revision'); continue; }
						// A stored value of the key without condition takes it, as on the item page; others are other points.
						$match = $byIdentity[$identity] ?? array_values(array_filter($candidates, static fn(array $stored): bool => $stored['conditionid'] === null && !isset($claimed[$stored['id']])))[0] ?? null;
					} elseif($this->importAi) {
						// An AI file names the released points of a key beside its value without one (KO 07a0143): its row without
						// a point takes the stored value without one that the file does not leave out. Beside only values it leaves
						// out, the row names one of them.
						$open = array_filter($candidates, static fn(array $stored): bool => !isset($omitted[(int)$stored['id']]));
						$plain = array_values(array_filter($open, static fn(array $stored): bool => $stored['conditionid'] === null));
						if($candidates && !$open) { $fail($index, 'attrkey', 'attribute_ai_omitted'); continue; }
						if(count($plain) > 1 || (!$plain && $candidates)) { $fail($index, 'condition', 'attribute_condition_ambiguous'); continue; }
						$match = $plain[0] ?? null;
					} else {
						if(isset($pointed[$pair($row)]) || count($candidates) > 1) { $fail($index, 'condition', 'attribute_condition_ambiguous'); continue; }
						$match = $candidates[0] ?? null;
					}
					if($match) {
						// The selection reads some titles exactly: such an attribute or group keeps its title.
						if(in_array($lower($match['title']), $exactTitles, true) && $lower($match['title']) !== $lower($row['title'])) { $fail($index, 'title', 'attribute_title_exact'); continue; }
						if(in_array($lower($match['_group']), $exactGroups, true) && $lower($match['_group']) !== $lower($row['set'] ?? '')) { $fail($index, 'set', 'attribute_group_exact'); continue; }
						$claim($index, $match);
						continue;
					}
					// A stored attribute of the group and title with another key keeps it: a changed identity is removing and
					// adding, which only replacing does.
					$stack = $byUnit[$key] ?? [];
					// Values of the same key at other conditions are other points, not another identity.
					$other = static fn(array $stored): bool => $stored['attrkey'] !== null && !($stored['attrkey'] === $row['attrkey'] && (string)$stored['conditionid'] !== (string)($row['conditionid'] ?? ''));
					if($mode === 'add' && array_filter($stack, $other)) { $fail($index, 'attrkey', 'attribute_identity_change'); continue; }
					$keyless = array_values(array_filter($stack, static fn(array $stored): bool => $stored['attrkey'] === null));
					if(count($keyless) > 1) { $fail($index, 'attrkey', 'attribute_key_ambiguous'); continue; }
					// A keyless stored value takes the key of one row only; further points of the file are new values.
					if(!$keyless || (isset($row['conditionid']) && isset($claimed[$keyless[0]['id']]))) continue;
					$claim($index, $keyless[0]);
					$validation->notice($sources[$itemId][$index], 'attrkey', 'attribute_key_set');
				}
			}
			foreach($files as $key => $indexes) {
				if(array_filter($indexes, static fn(int $index): bool => isset($rows[$index]['attrkey']))) continue;
				if(isset($omittedUnits[$key])) { foreach($indexes as $index) $fail($index, 'title', 'attribute_ai_omitted'); continue; }
				$stack = array_values(array_filter($byUnit[$key] ?? [], static fn(array $stored): bool => !isset($claimed[$stored['id']])));
				$keys = array_unique(array_map(static fn(array $stored): string => $stored['attrkey'] === null ? '' : self::importKey($stored), $stack));
				if(count($keys) > 1) { foreach($indexes as $index) $fail($index, 'title', 'attribute_key_mixed'); continue; }
				$attrkey = $stack[0]['attrkey'] ?? null;
				// Replacing: rows with all values of a stored row keep it. The other rows, and in mode add all rows, whose
				// absent columns come from their pair, take the remaining stored rows in their order.
				if($mode !== 'add') foreach($indexes as $index) foreach($stack as $position => $candidate) if($this->importSame($rows[$index], $candidate)) { $claim($index, $candidate); unset($stack[$position]); break; }
				foreach($indexes as $index) if(!isset($rows[$index]['_stored']) && $stack) $claim($index, array_shift($stack));
				if($attrkey === null) continue;
				foreach($indexes as $index) {
					// The attribute keeps its key; further values get the next free instance, as on the item page.
					$rows[$index]['attrkey'] = $attrkey;
					if(isset($rows[$index]['_stored'])) { $rows[$index]['instancekey'] = $byId[$rows[$index]['_stored']]['instancekey']; continue; }
					$next = 2;
					while(in_array((string)$next, $used[$attrkey] ?? [], true)) $next++;
					$rows[$index]['instancekey'] = $used[$attrkey][] = (string)$next;
					$validation->notice($sources[$itemId][$index], 'instancekey', 'attribute_instance_new', ['instance' => (string)$next]);
				}
			}
			foreach($rows as $index => $row) {
				// A refused row is not read further: its value is neither checked nor written.
				if($validation->rowFailed($sources[$itemId][$index])) continue;
				$match = isset($row['_stored']) ? $byId[$row['_stored']] : null;
				// Only a keyed value names its reference condition or source data set, as on the item page.
				if(($row['attrkey'] ?? $match['attrkey'] ?? null) === null && ($unkeyed = array_keys(array_filter(self::REFERENCES, static fn(string $field): bool => isset($row[$field]))))) {
					foreach($unkeyed as $column) $fail($index, $column, 'attribute_reference_needs_key');
					continue;
				}
				$datatype = array_key_exists('datatype', $row) ? $row['datatype'] : ($match['datatype'] ?? null);
				if($datatype === 'number' && (array_key_exists('unitcode', $row) ? $row['unitcode'] : ($match['unitcode'] ?? null)) === null) {
					if(($match['datatype'] ?? null) === 'number') $validation->notice($sources[$itemId][$index], 'unitcode', 'attribute_unit_missing');
					else { $fail($index, 'unitcode', 'attribute_unit_missing'); continue; }
				}
				// A choice exists only where the template of the item's group defines it, with its codes only (PD-02 P4).
				$choices = $datatype === 'enum' ? (new Items_Service_AttributeTemplates())->choices($itemId, (string)($row['attrkey'] ?? $match['attrkey'] ?? ''), $this->importGroups[$itemId] ?? null) : null;
				if($datatype === 'enum' && $choices === null) { $fail($index, 'datatype', 'attribute_choice_without_template'); continue; }
				if($datatype === null || !isset($row['value']) || trim((string)$row['value']) === '') continue;
				// A value DEWAWI wrote that comes back unchanged stays as stored, also where its notation reads two ways as
				// new input (PIM-132 VM-123); a new or changed value is read as entered.
				if($match && ($match['datatype'] ?? null) === $datatype && trim((string)$row['value']) === (string)$match['value']) { $rows[$index]['value'] = (string)$match['value']; continue; }
				try { $rows[$index]['value'] = Items_Service_AttributeIdentity::value($datatype, (string)$row['value']); }
				catch(Items_Service_ImportValueError $e) { $fail($index, 'value', $e->reason); continue; }
				if($datatype === 'enum' && !array_key_exists($rows[$index]['value'], $choices)) $fail($index, 'value', 'attribute_choice');
			}
		}
		unset($rows);
	}

	private static function importKey(array $row): string { return $row['attrkey'].':'.($row['instancekey'] ?? '').':'.($row['conditionid'] ?? ''); }

	// Whether a replacing file row stores exactly the values of a stored row: absent columns are empty, except identity,
	// data type and visibility, which it keeps.
	private function importSame(array $row, array $stored): bool
	{
		foreach(self::storedFields(self::IMPORT_FIELDS) as $field) {
			if(!array_key_exists($field, $row) && in_array($field, self::storedFields(self::KEPT_FIELDS), true)) continue;
			if($this->importValue($field, $row[$field] ?? null) !== $this->importValue($field, $stored[$field] ?? null)) return false;
		}
		return true;
	}


	// 'replace' from a product data file ($keepInternal) keeps the stored internal selection markers when the file lists
	// none of them, so a file without them (a partial export) never ends a participation; the CSV import replaces exactly.
	public function saveImport(array $attributes, array $identities = [], string $mode = 'replace', bool $keepInternal = false): array
	{
		Items_Service_CsvImport::requireTransaction($this->getAdapter());
		$adapter = $this->getAdapter();
		$clientId = $this->getClientId();
		$setDb = (new Items_Model_DbTable_Itematrset(['db' => $adapter]))->setClientId($clientId);
		$result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0];
		$keepInternal = $keepInternal && !self::listsInternal($attributes);
		// All rows and item references have been checked before the first write; each item's plan only uses its own stored
		// rows, read before the item's first write.
		foreach(Items_Service_CsvImport::stored($attributes, fn(array $ids): array => $this->importStored($ids), $identities) as $itemId => [$itemRows, $lists]) {
			$itemId = $identities[$itemId] ?? $itemId;
			$plan = $this->importPlan($itemId, $itemRows, $mode, $keepInternal, $lists);
			// An identical list keeps its rows, groups and IDs without any write.
			if($plan['unchanged']) { $result['unchanged'] += count($itemRows); continue; }
			if($itemId === 0) {
				// Shared formulas are written anew; 'add' only rewrites the formulas the file lists.
				$where = [$adapter->quoteInto('clientid = ?', $clientId), 'parentid = 0', $adapter->quoteInto('sku = ?', 'FORM_CALC')];
				if($mode === 'add') $where[] = $adapter->quoteInto('title IN (?)', array_values(array_unique(array_map('strval', array_column(array_column($plan['rows'], 0), 'title')))));
				$result['removed'] += $this->delete($where);
				foreach($plan['rows'] as [$row]) $this->create($row);
				$result['created'] += count($plan['rows']);
				continue;
			}
			$sets = [];
			foreach($plan['sets'] as $title => [$id, $ordering, $current, $level, $storedLevel]) {
				if(!$id) $id = (int)$setDb->addPositionSet(['parentid' => $itemId, 'title' => (string)$title, 'ordering' => $ordering, 'visibility' => $level]);
				elseif($ordering !== $current || $level !== $storedLevel) $setDb->updatePositionSet($id, ['ordering' => $ordering, 'visibility' => $level]);
				$sets[$title] = $id;
			}
			// Removed rows go first: a changed value of a keyed attribute is a new row with the same identity.
			$where = [$adapter->quoteInto('clientid = ?', $clientId), $adapter->quoteInto('parentid = ?', $itemId)];
			if($plan['removed']) $this->update(['deleted' => 1], array_merge($where, [$adapter->quoteInto('id IN (?)', $plan['removed'])]));
			foreach($plan['rows'] as [$row, $id, $current, $title]) {
				$row['atrsetid'] = $title === '' ? 0 : $sets[$title];
				if(!$id) { $this->create($this->preparePositionData($row)); $result['created']++; }
				elseif($current['_fill'] || (int)$current['ordering'] !== $row['ordering'] || (int)$current['atrsetid'] !== $row['atrsetid']) { $this->updatePosition($id, $current['_fill'] + ['ordering' => $row['ordering'], 'atrsetid' => $row['atrsetid']]); $result['updated']++; }
				else $result['unchanged']++;
			}
			$result['removed'] += count($plan['removed']);
			if($plan['removedSets']) $setDb->update(['deleted' => 1], array_merge($where, [$adapter->quoteInto('id IN (?)', $plan['removedSets'])]));
		}
		return $result;
	}

	// Counts for the import preview: unchanged lists, rows that keep their ID, kept rows and groups that move, removed rows
	// and groups, stored rows the file does not list and that stay ('add'), the names of the shared formulas that stay or
	// are removed, the IDs of the items given an empty list whose stored attributes are removed ('emptied') and the stored
	// values the file changes ('values': item ID, stored row, new row, line, group).
	public function previewImport(array $attributes, string $mode = 'replace', bool $keepInternal = false): array
	{
		$result = ['unchangedLists' => 0, 'kept' => 0, 'moved' => 0, 'removed' => 0, 'removedGroups' => 0, 'removedLists' => 0, 'changed' => 0, 'retained' => 0, 'retainedLists' => 0, 'details' => [], 'spelling' => [], 'formulas' => ['retained' => [], 'removed' => []], 'emptied' => [], 'values' => []];
		$keepInternal = $keepInternal && !self::listsInternal($attributes);
		foreach(Items_Service_CsvImport::stored($attributes, fn(array $ids): array => $this->importStored($ids)) as $itemId => [$itemRows, $lists]) {
			$plan = $this->importPlan($itemId, $itemRows, $mode, $keepInternal, $lists);
			if($plan['unchanged']) $result['unchangedLists']++;
			$result['kept'] += count(array_filter(array_column($plan['rows'], 1)));
			$result['moved'] += $plan['moved'];
			// Changed values of listed attributes replace their stored rows, which stay as history; the rest is removed.
			$result['changed'] += $plan['changed'];
			$result['removed'] += count($plan['removed']) - $plan['changed'];
			if(count($plan['removed']) > $plan['changed']) $result['removedLists']++;
			if(!$itemRows && $itemId > 0 && $plan['removed']) $result['emptied'][] = $itemId;
			$result['removedGroups'] += count($plan['removedSets']);
			$result['retained'] += count($plan['retained']);
			if($plan['retained']) $result['retainedLists']++;
			if($plan['retained'] && $itemId) $result['details'][$itemId] = array_column($plan['retained'], 'title');
			foreach($plan['values'] as $value) $result['values'][] = [$itemId, ...$value];
			// A new title that differs from a stored one of its group only in case or spacing is another attribute.
			if($itemId) foreach($plan['rows'] as [$row, $id, $match, $title]) {
				if($id) continue;
				$similar = array_filter($plan['stored'], fn(array $stored): bool => $stored['title'] !== $row['title'] && $stored['group'] === $title && self::spelling($stored['title']) === self::spelling($row['title']));
				if($similar) $result['spelling'][] = [$itemId, $title, $row['title'], reset($similar)['title']];
			}
			if($itemId === 0) {
				$listed = array_column(array_column($plan['rows'], 0), 'title');
				$stored = $this->getAdapter()->fetchCol('SELECT DISTINCT title FROM itematr WHERE clientid = ? AND parentid = 0 AND sku = ? AND deleted = 0 ORDER BY title', [$this->getClientId(), 'FORM_CALC']);
				$result['formulas']['retained'] = array_values(array_diff($stored, $listed));
				$result['formulas']['removed'] = $mode === 'add' ? [] : $result['formulas']['retained'];
				if($mode !== 'add') $result['formulas']['retained'] = [];
			}
		}
		return $result;
	}

	// Stored rows and groups of the items of one import step in one read (see Items_Service_CsvImport::positions()).
	// An AI export file reads the release of the reference conditions of the stored values (CONDITION_FIELD), by which
	// Items_Service_ProductProfiles::aiOmitted() decides what the file leaves out; without it a value counts as internal.
	protected function importStored(array $itemIds): array
	{
		$rows = Items_Service_CsvImport::positions($this->getAdapter(), $this->getClientId(), 'itematr', $itemIds);
		if($this->importAi) {
			$released = Items_Service_AttributeVisibility::publicConditions($this->getAdapter(), $this->getClientId(), array_filter(array_column(array_merge([], ...array_values($rows)), 'conditionid')));
			foreach($rows as &$list) foreach($list as &$row) $row[Items_Service_AttributeVisibility::CONDITION_FIELD] = isset($released[(int)$row['conditionid']]) ? 1 : 0;
			unset($list, $row);
		}
		return [$rows, Items_Service_CsvImport::positions($this->getAdapter(), $this->getClientId(), 'itematrset', $itemIds)];
	}

	private static function spelling(string $title): string { return mb_strtolower(preg_replace('/\s+/u', ' ', trim($title)), 'UTF-8'); }

	// Internal selection markers by key or by title, trimmed and case-insensitive like the public filters.
	private static function internal(array $row): bool { return Items_Service_AttributeVisibility::internal($row); }

	public static function listsInternal(array $attributes): bool
	{
		foreach($attributes as $itemRows) foreach($itemRows as $row) if(self::internal($row)) return true;
		return false;
	}

	// Incoming rows keep the ID of an active row of the same item with exactly the values the import would store;
	// groups keep their ID by title. Rows added outside the import lack the item SKU and item ID; these two derivable
	// fields count as the item's own and are filled in place when such a row is kept. Each stored row is kept for at most
	// one incoming row, exact matches first. 'replace' replaces the item's list. 'add' only replaces the attributes the
	// file lists (group and title; FORM_CALC by title): rows with exactly the listed values stay, changed values are new
	// rows in the position of the stored ones, which stay as history, further rows are appended, and stored attributes
	// the file does not list stay; columns the file does not contain keep the stored values of the listed attributes.
	// $keepInternal keeps the internal markers of an item with their ID, ordering and group, and that group; an AI export
	// file keeps the values it leaves out (Items_Service_ProductProfiles::aiOmitted()) the same way, in every mode.
	// $lists holds the stored rows and groups of the items, as importStored() reads them.
	protected function importPlan(int $itemId, array $itemRows, string $mode = 'replace', bool $keepInternal = false, array $lists = []): array
	{
		$adapter = $this->getAdapter();
		$setDb = (new Items_Model_DbTable_Itematrset(['db' => $adapter]))->setClientId($this->getClientId());
		if($itemId === 0) $current = $adapter->fetchAll('SELECT * FROM itematr WHERE clientid = ? AND parentid = 0 AND sku = ? AND deleted = 0 ORDER BY ordering, id', [$this->getClientId(), 'FORM_CALC']);
		else $current = $itemId > 0 ? $lists[0][$itemId] ?? $this->getPositions($itemId)->toArray() : [];
		$currentSets = $itemId > 0 ? $lists[1][$itemId] ?? $setDb->getPositionSets($itemId)->toArray() : [];
		$titles = array_column($currentSets, 'title', 'id');
		$itemSku = $itemId > 0 ? (string)($itemRows ? reset($itemRows)['sku'] : '') : '';
		$setOf = static fn(array $row): ?string => (int)$row['atrsetid'] === 0 ? '' : ($titles[$row['atrsetid']] ?? null);
		$byId = array_column($current, null, 'id');
		$listed = [];
		foreach($itemRows as $row) {
			$listed[json_encode([$itemId > 0 ? (string)($row['set'] ?? '') : '', (string)$row['title']])] = true;
			// A row paired by its key lists the attribute it changes, whatever its stored group and title.
			if(isset($byId[$row['_stored'] ?? 0])) $listed[json_encode([$setOf($byId[$row['_stored']]) ?? '', (string)$byId[$row['_stored']]['title']])] = true;
		}
		$available = $retained = $previous = $slots = [];
		// Adding keeps the values of a listed attribute at operating points no file row pairs with (PIM-132 E-6): they are
		// other points, not the attribute's changed values.
		$pairedIds = array_flip(array_map('intval', array_filter(array_column($itemRows, '_stored'))));
		$omitted = $this->importAi && $itemId > 0 ? Items_Service_ProductProfiles::aiOmitted($current) : [];
		foreach($current as $row) {
			$group = json_encode([$setOf($row) ?? '', (string)$row['title']]);
			$point = $row['attrkey'] !== null && $row['conditionid'] !== null && !isset($pairedIds[(int)$row['id']]);
			if(($mode === 'add' && (!isset($listed[$group]) || $point)) || ($keepInternal && $itemId > 0 && self::internal($row)) || isset($omitted[(int)$row['id']])) { $retained[] = $row; continue; }
			$previous[$group][] = $row;
			$row['_fill'] = [];
			if($itemSku !== '' && ($row['sku'] === null || $row['sku'] === '')) $row['_fill']['sku'] = $itemSku;
			if($itemId > 0 && (int)$row['itemid'] === 0) $row['_fill']['itemid'] = $itemId;
			$available[$slots[(int)$row['id']] = $this->importIdentity($row['_fill'] + $row, $setOf($row))][] = $byId[(int)$row['id']] = $row;
		}
		// Takes one stored row out of the rows left to keep, or NULL when another file row keeps it.
		$take = static function(int $id) use (&$available, $slots): ?array {
			foreach($available[$slots[$id] ?? ''] ?? [] as $index => $row) if((int)$row['id'] === $id) return array_splice($available[$slots[$id]], $index, 1)[0];
			return null;
		};
		foreach($available as &$list) usort($list, static fn($a, $b) => count($a['_fill']) <=> count($b['_fill']));
		unset($list);
		$sets = []; $byTitle = []; $orderings = []; $rows = []; $pairs = []; $levels = []; $values = [];
		foreach($currentSets as $set) $byTitle[(string)$set['title']] ??= $set;
		// 'replace' numbers around the kept markers, so their rows and groups need no write.
		$taken = ['sets' => [], 'rows' => []]; $setLast = [0, 0];
		$fileSets = array_map(static fn(array $row): string => (string)($row['set'] ?? ''), $itemRows);
		$setRows = array_column($currentSets, null, 'id');
		if($mode !== 'add') foreach($retained as $row) {
			$taken['rows'][$setOf($row) ?? ''][] = (int)$row['ordering'];
			if(isset($setRows[$row['atrsetid']]) && !in_array($setOf($row), $fileSets, true)) $taken['sets'][] = (int)$setRows[$row['atrsetid']]['ordering'];
		}
		$next = static function(int $ordering, array $taken): int { while(in_array(++$ordering, $taken, true)); return $ordering; };
		// A stored row or group keeps its position while it follows $last, the position and ID of the last one given in file
		// order (the order in which the lists are read, a new one last), so that an unchanged file writes nothing (PIM-132
		// VM-122); otherwise it takes the next position that no kept marker holds.
		$place = static function(array &$last, ?array $stored, array $taken) use ($next): int {
			$ordering = $stored && [(int)$stored['ordering'], (int)$stored['id']] > $last ? (int)$stored['ordering'] : $next($last[0], $taken);
			$last = [$ordering, $stored ? (int)$stored['id'] : PHP_INT_MAX];
			return $ordering;
		};
		$lastSet = $currentSets ? max(array_map('intval', array_column($currentSets, 'ordering'))) : 0;
		foreach($itemRows as $row) {
			$title = $itemId > 0 ? (string)($row['set'] ?? '') : '';
			// Columns the file does not contain keep the values of the stored row the file row is paired with (see
			// resolveImportIdentities(), shared formulas by the n-th row of the title): in mode add all of them, in mode
			// replace identity, data type and visibility.
			$group = json_encode([$title, (string)$row['title']]);
			$paired = isset($row['_stored']) ? $byId[$row['_stored']] ?? null : ($itemId === 0 && $mode === 'add' && !empty($previous[$group]) ? array_shift($previous[$group]) : null);
			if($paired) foreach(self::storedFields($mode === 'add' ? self::IMPORT_FIELDS : self::KEPT_FIELDS) as $field) if(!array_key_exists($field, $row)) $row[$field] = $paired[$field];
			// A row the import writes anew is of import origin and unchecked; a value from AI or an AI export file is from AI
			// (PE-7a). A kept row keeps its stored origin and check.
			$row['origin'] = Items_Service_AttributeReview::imported($paired, $this->importAi);
			if(isset($row['setvisibility']) && $title !== '') $levels[$title] = $row['setvisibility'];
			[$line, $page] = [(int)($row['_line'] ?? 0), $row['_page'] ?? null];
			unset($row['_stored'], $row['setvisibility'], $row['_line'], $row['_page']);
			if($title !== '' && !isset($sets[$title])) {
				$stored = $byTitle[$title] ?? null;
				// Added groups follow the stored ones; 'replace' numbers the groups in file order, a stored group keeping its
				// position while that order allows it (see $place).
				$ordering = $mode === 'add' ? ($stored ? (int)$stored['ordering'] : ++$lastSet) : $place($setLast, $stored, $taken['sets']);
				$sets[$title] = [$stored ? (int)$stored['id'] : 0, $ordering, $stored ? (int)$stored['ordering'] : null, $stored['visibility'] ?? null, $stored['visibility'] ?? null];
			}
			unset($row['set']);
			$row['parentid'] = $row['itemid'] = $itemId;
			$row['masterid'] = null;
			$row['atrsetid'] = 0;
			$key = $this->importIdentity($row, $title);
			// The paired row first; a row that only gets its key is kept in place with the key.
			$match = $paired && ($slots[(int)$paired['id']] ?? null) === $key ? $take((int)$paired['id']) : null;
			$match ??= empty($available[$key]) ? null : array_shift($available[$key]);
			if(!$match && $paired && $paired['attrkey'] === null && ($row['attrkey'] ?? null) !== null && isset($slots[(int)$paired['id']])) {
				$keyed = ['attrkey' => $row['attrkey'], 'instancekey' => $row['instancekey'] ?? null];
				$fill = $byId[(int)$paired['id']]['_fill'] + $keyed;
				if($this->importIdentity($fill + $paired, $title) === $key && ($match = $take((int)$paired['id']))) $match['_fill'] = $fill;
			}
			// A value written anew from a document is of origin document with its version and page, from no data set.
			if($this->importDocument && !$match) $row = ['origin' => 'document', 'sourcedatasetid' => null, 'sourcepage' => $page] + $this->importDocument + $row;
			$orderings[$title] ??= [0, 0];
			$row['ordering'] = $place($orderings[$title], $match, $taken['rows'][$title] ?? []);
			if($paired) $pairs[count($rows)] = (int)$paired['id'];
			// A stored value the row changes: the stored row, the new one, its line and group.
			if($paired && !$match && $itemId > 0) $values[] = [$paired, $row, $line, $title];
			$rows[] = [$row, $match ? (int)$match['id'] : 0, $match, $title];
		}
		$changed = 0;
		if($mode === 'add') {
			// Remaining stored rows of a listed attribute stay as history; its changed values are new rows in their place.
			// A changed value takes the position of its paired row, the others the positions left in their group and title.
			$spare = $positions = [];
			foreach($available as $list) foreach($list as $row) $spare[json_encode([$setOf($row) ?? '', (string)$row['title']])][] = $row;
			foreach($spare as $group => $list) {
				usort($list, static fn($a, $b) => [(int)$a['ordering'], (int)$a['id']] <=> [(int)$b['ordering'], (int)$b['id']]);
				$positions[$group] = array_column($list, 'ordering', 'id');
			}
			$position = static function(int $id) use (&$positions): ?int {
				foreach($positions as $group => $list) if(isset($list[$id])) { unset($positions[$group][$id]); return (int)$list[$id]; }
				return null;
			};
			$last = [];
			foreach($current as $row) $last[$setOf($row) ?? ''] = max($last[$setOf($row) ?? ''] ?? 0, (int)$row['ordering']);
			foreach($rows as $index => [$row, $id, $match, $title]) {
				$group = json_encode([$title, (string)$row['title']]);
				if($id) $row['ordering'] = (int)$match['ordering'];
				elseif(isset($pairs[$index]) && ($ordering = $position($pairs[$index])) !== null) { $row['ordering'] = $ordering; $changed++; }
				elseif(!empty($positions[$group])) { $row['ordering'] = $position((int)array_key_first($positions[$group])); $changed++; }
				else $row['ordering'] = $last[$title] = ($last[$title] ?? 0) + 1;
				$rows[$index] = [$row, $id, $match, $title];
			}
			$available = $spare;
		}
		$removed = [];
		foreach($available as $list) foreach($list as $row) $removed[] = (int)$row['id'];
		$removedSets = $mode === 'add' ? [] : array_values(array_diff(array_map('intval', array_column($currentSets, 'id')), array_filter(array_column($sets, 0)), array_map('intval', array_column($retained, 'atrsetid'))));
		// A group level the file gives replaces the stored one; an empty cell keeps it.
		foreach($levels as $title => $level) $sets[$title][3] = $level;
		$unchanged = !$removed && !$removedSets;
		foreach($sets as [$id, $ordering, $old, $level, $oldLevel]) if(!$id || $ordering !== $old || $level !== $oldLevel) $unchanged = false;
		foreach($rows as [$row, $id, $match, $title]) if(!$id || $match['_fill'] || (int)$match['ordering'] !== $row['ordering'] || (int)$match['atrsetid'] !== ($title === '' ? 0 : $sets[$title][0])) $unchanged = false;
		$stored = array_map(static fn(array $row): array => ['title' => (string)$row['title'], 'group' => $setOf($row) ?? ''], $current);
		// Kept rows and groups that move to another position.
		$moved = count(array_filter($rows, static fn(array $entry): bool => $entry[1] && (int)$entry[2]['ordering'] !== $entry[0]['ordering'])) + count(array_filter($sets, static fn(array $set): bool => $set[0] && $set[1] !== $set[2]));
		return ['rows' => $rows, 'sets' => $sets, 'removed' => $removed, 'removedSets' => $removedSets, 'retained' => $retained, 'stored' => $stored, 'changed' => $changed, 'unchanged' => $unchanged, 'values' => $values, 'moved' => $moved];
	}

	// Stored values compared exactly; decimals by their stored number, absent import columns as the NULL a new row gets.
	// Empty text columns equal NULL because CSV and Excel cannot tell them apart.
	protected function importIdentity(array $row, ?string $set): string
	{
		$values = [$set];
		foreach(array_merge(self::storedFields(self::IMPORT_FIELDS), ['itemid', 'masterid']) as $field) $values[] = $this->importValue($field, $row[$field] ?? null);
		return json_encode($values);
	}

	protected function importValue(string $field, $value): ?string
	{
		// decimal(12,4) values have at most 12 significant digits and convert exactly; NULL stays distinct from 0.
		if($value !== null && in_array($field, ['price', 'taxrate', 'priceruleamount', 'quantity', 'total'], true)) $value = number_format((float)$value, 4, '.', '');
		elseif($value === '' && !in_array($field, ['manufacturerid', 'itemid', 'masterid'], true)) $value = null;
		return $value === null ? null : (string)$value;
	}

	protected function validateImportAttribute(array $row, int $line, array $columns, Items_Service_ImportValidation $validation, array $source): array
	{
		foreach($row as $field => $value) {
			$column = $columns[$field] ?? [];
			if(!mb_check_encoding($value, 'UTF-8') || strpos($value, "\0") !== false
				|| mb_strlen($value, 'UTF-8') > ($column['CHARACTER_MAXIMUM_LENGTH'] ?? 255)
				|| strlen($value) > ($column['CHARACTER_OCTET_LENGTH'] ?? 1020)
				|| (in_array($column['CHARACTER_SET_NAME'] ?? '', ['utf8', 'utf8mb3'], true) && preg_match('/[\x{10000}-\x{10FFFF}]/u', $value))) {
				$validation->add($source, $field, 'text', [], 'CSV row '.$line.': invalid or oversized '.$field);
			}
		}
		foreach(['sku', 'title'] as $field) if(trim($row[$field]) === '' && !$validation->failed($source, $field)) $validation->add($source, $field, 'required');
		if($row['sku'] === 'FORM_CALC') {
			$value = trim($row['value']);
			if(!preg_match('/^[+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+)$/D', $value) || !is_finite((float)str_replace(',', '.', $value))) $validation->add($source, 'value', 'formcalc', [], 'CSV row '.$line.': invalid FORM_CALC value');
			if($row['title'] === 'referenzleistung' && trim($row['description']) === '') $validation->add($source, 'description', 'required');
		}
		foreach(['price', 'taxrate', 'priceruleamount', 'quantity', 'total', 'dewawidiscount'] as $field) {
			if(!isset($row[$field])) continue;
			if($validation->failed($source, $field)) { unset($row[$field]); continue; }
			if(trim($row[$field]) === '') $row[$field] = null;
			else {
				$value = $validation->capture($source, $field, fn() => Items_Service_CsvImport::decimal($row[$field], $line, $field));
				if($value !== null) $row[$field] = $value; else unset($row[$field]);
			}
		}
		if($validation->failed($source, 'manufacturerid')) unset($row['manufacturerid']);
		if(isset($row['manufacturerid'])) {
			if($row['manufacturerid'] === '') $row['manufacturerid'] = null;
			elseif(!ctype_digit($row['manufacturerid']) || (float)$row['manufacturerid'] > 2147483647) {
				$validation->add($source, 'manufacturerid', 'integer');
				unset($row['manufacturerid']);
			}
		}
		$row = $validation->capture($source, 'dewawidiscount', fn() => Items_Service_CsvImport::discount($row, (string)($row['dewawidiscount'] ?? ''), $line, !$validation->failed($source, 'price'))) ?? $row;
		if(!$validation->failed($source, 'priceruleaction')) $validation->capture($source, 'priceruleaction', fn() => Items_Service_CsvImport::priceRule($row, $line));
		unset($row['dewawidiscount']);
		return $row;
	}

	// The attributes of item $itemId in group $setId (0 without group) as getPositions() reads them, with the release of
	// their reference condition as Items_Service_AttributeVisibility::CONDITION_FIELD, for customer documents (E-5).
	public function getDocumentPositions(int $itemId, int $setId): array
	{
		$select = $this->select()->from($this->_name, ['*', Items_Service_AttributeVisibility::CONDITION_FIELD => new Zend_Db_Expr(Items_Service_AttributeVisibility::conditionPublic($this->_name))])
			->where('parentid = ?', $itemId)->where('clientid = ?', $this->getClientId())->where('deleted = ?', 0)->where('atrsetid = ?', $setId)
			->order('ordering ASC')->order('id ASC');
		return $this->fetchAll($select)->toArray();
	}

	public function getPositionsBySku(
		string $sku,
		?int $setId = null
	) {
		$select = $this->select()
			->where('sku = ?', $sku)
			->where('clientid = ?', $this->getClientId())
			->where('deleted = ?', 0)
			->order('ordering ASC');

		if($setId !== null) {
			$select->where(
				'atrsetid = ?',
				$setId
			);
		}

		return $this->fetchAll($select);
	}
}
