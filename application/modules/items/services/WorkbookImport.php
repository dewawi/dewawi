<?php

class Items_Service_WorkbookImport
{
	const TABLES = ['item' => 'item', 'attribute' => 'itematr', 'option' => 'itemopt', 'relation' => 'itemrelation', 'document' => 'libraryuse', 'supplier' => 'itemsupplier', 'term' => 'supplierterms'];
	const IDENTITY = ['item' => 'sku', 'attribute' => 'sku', 'option' => 'parentsku', 'relation' => 'sku', 'document' => 'sku', 'supplier' => 'sku', 'term' => 'supplier'];
	// An empty cell keeps the stored value of an existing item; a field chosen in the preview clears it instead, except these.
	const NEVER_CLEARED = ['sku', 'id', 'title', 'taxid', 'lifecycle', 'currency'];
	// Lists an item import changes: 'add' adds and updates the listed entries and keeps the others, 'replace' replaces the list.
	const MODES = ['attributes', 'options', 'images', 'downloads', 'relations', 'documents', 'suppliers', 'terms'];
	// Lists that 'clear' empties as well: it replaces the listed lists like 'replace' and empties the stored list of each
	// existing item of the item sheet that has no row on the list's sheet. List => sheet.
	const EMPTIED = ['attributes' => 'attribute', 'options' => 'option'];
	const FINANCIAL = ['price', 'cost', 'specialprice', 'taxid'];
	// A price change of more than this percentage, or to 0, is listed first as a striking change (PD-03 E5).
	const DEVIATION = 10;
	const DETAILS = 500;
	const EMPTIED_SKUS = 5;
	// References shown by their name in the preview: field => [table, label column].
	const REFERENCES = ['catid' => ['category', 'title'], 'shopcatid' => ['category', 'title'], 'shopid' => ['shop', 'title'], 'manufacturerid' => ['manufacturer', 'name'], 'brandid' => ['brand', 'name'], 'seriesid' => ['category', 'title'], 'uomid' => ['uom', 'title'], 'warehouseid' => ['warehouse', 'title']];
	const TEXT = 80;
	private static array $columns = [];
	private $adapter;
	private int $clientId;
	private Items_Model_DbTable_Item $items;
	private Items_Model_DbTable_Itematr $attributes;
	private Items_Model_DbTable_Itemopt $options;

	public function __construct()
	{
		$this->items = new Items_Model_DbTable_Item();
		$this->adapter = $this->items->getAdapter();
		$this->clientId = $this->items->getClientId();
		$this->attributes = (new Items_Model_DbTable_Itematr(['db' => $this->adapter]))->setClientId($this->clientId);
		$this->options = (new Items_Model_DbTable_Itemopt(['db' => $this->adapter]))->setClientId($this->clientId);
	}

	// A preview only prepares plans and reads locked state; it never executes a write/rollback simulation.
	// Every mapped area is checked even after errors elsewhere; checks needing unreliable data are skipped and reported.
	public function process(array $workbook, array $mapping, ?string $confirmation = null, array $clear = [], bool $existing = false, array $modes = []): array
	{
		$clear = array_values(array_unique(array_filter($clear, static fn($field) => is_string($field) && self::clearable($field))));
		$modes = self::modes($modes);
		$rows = (new Items_Service_ExcelImport())->rows($workbook, $mapping);
		// Translated website texts have a plan of their own (Items_Service_TextImport); the item columns never see them.
		$texts = new Items_Service_TextImport($this->adapter, $this->clientId);
		[$rows['item'], $textRows] = $texts->split($rows['item']);
		// Model names become aliases of the items (Items_Service_AliasImport); the item columns never see them either.
		$aliases = new Items_Service_AliasImport($this->adapter, $this->clientId);
		[$rows['item'], $aliasRows] = Items_Service_AliasImport::split($rows['item']);
		// Open rows of a manufacturer price list (Items_Service_PriceList::OPEN_COLUMNS) still without an own item number stay out:
		// the file comes back whole, and only its rows with a number are imported.
		$open = [];
		foreach($rows['item'] as $key => $row) if(trim((string)($row['sku'] ?? '')) === '' && trim((string)($row['pricelistline'] ?? '')) !== '') { $open[] = $row; unset($rows['item'][$key]); }
		$rows['item'] = array_values($rows['item']);
		$tables = array_values(array_unique(array_merge($this->items->importTables($rows['item']), ['itematr', 'itematrset', 'itemopt', 'itemoptset', 'media', 'category', 'shop', 'taxrate', 'currency', 'manufacturer', 'brand', 'deliverytime', 'uom', 'warehouse'])));
		if(in_array('ebaylisting', $tables, true)) $tables[] = 'ebayaccount';
		if($mapping['relation'] !== '') $tables[] = 'itemrelation';
		// The stored suppliers are part of the locked state and so of the fingerprint.
		if($mapping['supplier'] !== '') $tables[] = 'itemsupplier';
		if($mapping['term'] !== '') $tables[] = 'supplierterms';
		if($textRows) $tables[] = 'itemtext';
		if($aliasRows) $tables[] = 'itemalias';
		// The documents sheet uses and publishes documents of the library; one instance stages the copies of this import.
		// An empty sheet (as in a full export without documents) changes nothing and needs no library.
		$documents = $mapping['document'] !== '' && $rows['document'] ? new Application_Service_DocumentList($this->adapter, $this->clientId) : null;
		$import = function() use ($workbook, $mapping, $rows, $tables, $confirmation, $clear, $existing, $modes, $documents, $texts, $textRows, $aliases, $aliasRows, $open) {
			// Relation and document writes lock the tenant row before items (Items_Service_ItemRelation), supplier terms before
			// their rows: so does the import, before the state below locks the rows of the items and terms.
			if($mapping['relation'] !== '' || $mapping['term'] !== '' || $documents) $this->adapter->fetchOne('SELECT id FROM client WHERE id = ? FOR UPDATE', [$this->clientId]);
			$state = $this->state($tables);
			// A DEWAWI product data export holds stored texts: their placeholders are taken over literally, not resolved.
			$literal = !empty($workbook['export']);
			// Attribute values an AI export brings back new or changed are stored as from AI and unchecked.
			$ai = $literal && ($workbook['profile'] ?? null) === 'ai';
			$sheets = $checks = [];
			$rounded = [];
			foreach($mapping as $type => $name) {
				if($name === '') continue;
				$sheets[$type] = $workbook['sheets'][$name];
				$checks[$type] = ['validation' => (new Items_Service_ImportValidation())->defer(), 'skipped' => 0];
				$checks[$type]['validation']->setRows($rows[$type], self::IDENTITY[$type]);
				if($type === 'item' && $open) {
					foreach($open as $row) $checks[$type]['validation']->checked($row);
					$lines = Items_Service_ImportReport::ranges(array_column($open, '_line'));
					$checks[$type]['validation']->notice($open[0], 'sku', 'pricelist_open', ['count' => (string)count($open), 'rows' => $lines['text'].($lines['more'] ? ' …' : '')]);
				}
				$byLine = array_column($rows[$type], null, '_line');
				foreach($sheets[$type]['errors'] as $error) $checks[$type]['validation']->add(($byLine[$error['line']] ?? ['_line' => $error['line']]) + [$error['field'] => ''], $error['field'], $error['reason'], array_intersect_key($error, ['cell' => true, 'function' => true]));
				$rows[$type] = $this->round($type, $name, $rows[$type], $sheets[$type]['numeric'], $rounded);
			}
			[$identities, $ambiguous, $spaced] = $this->identities($rows);
			$reliable = $mapping['item'] === '' || $sheets['item']['identities'];
			$unlisted = $this->unlisted($rows, $sheets, $identities);
			$attributes = $items = $options = $emptied = $relations = $documentPlan = $supplierPlan = $termPlan = $textPlan = $aliasPlan = [];
			$aborted = false;
			try {
				// Attributes: references must be planned in this import or exist in the effective tenant.
				$attributeState = 'none'; $unreliable = [];
				if(isset($checks['attribute'])) {
					$check = $this->references('attribute', $rows['attribute'], $identities, $ambiguous, $spaced, $reliable, $checks['attribute']);
					// Choices follow the technical group the item sheet assigns, also to a new item.
					$groups = isset($checks['item']) ? $this->items->importGroups($rows['item'], $identities, $clear) : [];
					$attributes = $this->attributes->prepareImport($check, $identities, $checks['attribute']['validation'], !$literal, self::listMode($modes['attributes']), $groups, $ai);
					$emptied['attributes'] = $this->attributes->previewImport(array_fill_keys(array_keys($unlisted['attributes']), []), 'replace', !Items_Model_DbTable_Itematr::listsInternal($attributes));
					// Emptied lists are planned like an empty list in the file, so that values of the item use none of them.
					if($modes['attributes'] === 'clear') foreach($emptied['attributes']['emptied'] as $id) $attributes[$id] = [];
					// Unreadable attribute identities could belong to any item, so all incoming attribute values are unreliable.
					$attributeState = $sheets['attribute']['identities'] ? 'checked' : 'unknown';
					foreach($rows['attribute'] as $row) if(isset($identities[$row['sku']]) && $checks['attribute']['validation']->rowFailed($row)) $unreliable[$identities[$row['sku']]['id']] = true;
				}
				$attributeValues = [];
				foreach($attributes as $id => $list) if(!isset($unreliable[$id])) $attributeValues[$id] = array_column($list, 'description', 'title');
				if(isset($checks['item'])) {
					$bySku = []; $check = [];
					foreach($identities as $sku => $item) if(isset($attributeValues[$item['id']])) $bySku[$sku] = $attributeValues[$item['id']];
					foreach($rows['item'] as $row) {
						if(empty($row['_invalid']) && ($row['sku'] === 'FORM_CALC' || isset($spaced[$row['sku']]))) {
							$checks['item']['validation']->add($row, 'sku', $row['sku'] === 'FORM_CALC' ? 'reserved_sku' : 'sku_space');
							$checks['item']['validation']->checked($row);
						} elseif(empty($row['_invalid']) && $this->dependent($row, array_keys($row), $attributeState === 'unknown' || isset($unreliable[$identities[$row['sku']]['id'] ?? 0]))) $checks['item']['skipped']++;
						else $check[] = $row;
					}
					$items = $this->items->prepareImport($check, $bySku, $checks['item']['validation'], $clear, $existing, $modes, !$literal);
					if($textRows) $textPlan = $texts->prepare($textRows, $identities, array_flip(array_column($check, '_line')), $checks['item']['validation'], $clear);
					if($aliasRows) $aliasPlan = $aliases->prepare($aliasRows, $items, $identities, $checks['item']['validation']);
				}
				// New parents without incoming attributes have an explicitly empty placeholder set.
				foreach($identities as $item) if($item['id'] < 0 && !isset($attributeValues[$item['id']]) && !isset($unreliable[$item['id']])) $attributeValues[$item['id']] = [];
				if(isset($checks['option'])) {
					$check = [];
					foreach($this->references('option', $rows['option'], $identities, $ambiguous, $spaced, $reliable, $checks['option']) as $row) {
						if(empty($row['_invalid']) && $this->dependent($row, ['sku'], $attributeState === 'unknown' || isset($unreliable[$identities[$row['parentsku']]['id'] ?? 0]))) $checks['option']['skipped']++;
						else $check[] = $row;
					}
					$options = $this->options->prepareImport($check, $identities, $attributeValues, $checks['option']['validation'], self::listMode($modes['options']), !$literal);
					$emptied['options'] = $this->options->previewImport(array_fill_keys(array_keys($unlisted['options']), []), 'replace');
					if($modes['options'] === 'clear') foreach($emptied['options']['emptied'] as $id) $options[$id] = [];
				}
				if(isset($checks['relation'])) $relations = (new Items_Service_RelationImport($this->adapter, $this->clientId))->prepare($rows['relation'], $identities, $ambiguous, $spaced, $reliable, $checks['relation']['validation'], $modes['relations'], $checks['relation']['skipped']);
				if(isset($checks['supplier'])) $supplierPlan = (new Items_Service_SupplierImport($this->clientId))->prepare($rows['supplier'], $identities, $ambiguous, $spaced, $reliable, $checks['supplier']['validation'], $modes['suppliers'], $checks['supplier']['skipped']);
				if(isset($checks['term'])) $termPlan = (new Items_Service_TermImport($this->adapter, $this->clientId))->prepare($rows['term'], $checks['term']['validation'], $modes['terms'], array_column(array_column($supplierPlan['suppliers'] ?? [], 'values'), 'contactid'));
				if($documents) $documentPlan = $documents->prepare($rows['document'], $identities, $ambiguous, $spaced, $reliable, $checks['document']['validation'], $modes['documents'], $checks['document']['skipped']);
			} catch(Items_Service_ImportValidation $e) {
				// A resource limit stops all further checks; the remaining areas are reported as unchecked.
				$aborted = true;
			}
			$report = new Items_Service_ImportValidation();
			foreach($checks as $type => $check) {
				$sheet = $sheets[$type];
				$report->sheet($type, $mapping[$type], $check['validation'], $sheet['total'], $aborted && $check['validation']->report()['checked'] < $sheet['total'] ? $sheet['total'] - $check['validation']->report()['checked'] : $check['skipped'], (int)$sheet['header'], $type === 'option' ? array_column($rows['option'], 'parentsku', '_line') : []);
			}
			$result = $report->report();
			if($result['errorCount'] || !$result['complete']) throw $report;
			$formulas = $retained = $similar = $values = [];
			$summary = $this->summary($items, $attributes, $options, $modes, $formulas, $retained, $similar, $values, $emptied, $identities);
			if(isset($checks['relation'])) $summary += Items_Service_RelationImport::summary($relations);
			if(isset($checks['supplier'])) $summary += Items_Service_SupplierImport::summary($supplierPlan);
			if(isset($checks['term'])) $summary += Items_Service_TermImport::summary($termPlan);
			if($textRows) $summary += Items_Service_TextImport::summary($textPlan);
			if($aliasRows) $summary += Items_Service_AliasImport::summary($aliasPlan);
			// The library rows the documents plan relies on, locked after the tenant and the items, are part of the fingerprint.
			$documentState = [];
			if(isset($checks['document'])) {
				$lists = static fn(string $key): int => count(array_unique(array_column($documentPlan[$key] ?? [], 'item')));
				$summary += Application_Service_DocumentList::summary($documentPlan) + ['documentLists' => count($documentPlan['items'] ?? []), 'retainedDocumentLists' => $lists('retained'), 'removedDocumentLists' => $lists('remove')];
				if($documents) $documentState = $documents->state($documentPlan);
			}
			// Hash the normalized scope as well as the exact upload and the complete locked input state, row by row, so that no
			// serialized copy of the whole import is held.
			$context = hash_init('sha256');
			self::hash($context, [$this->clientId, $workbook['sha256'], $literal, $ai, $mapping, $clear, $existing, $modes, $rows, $textRows, $aliasRows, $rounded, $state, $this->mediaState($items), $items, $attributes, $options, $relations, $documentPlan, $documentState, $supplierPlan, $termPlan, $textPlan, $aliasPlan, $summary], 3);
			$fingerprint = hash_final($context);
			if($confirmation !== null) {
				if(!hash_equals($fingerprint, $confirmation)) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
				$created = [];
				$this->items->saveImport($items, $rows['item'], $created, $modes);
				$resolved = [];
				foreach($identities as $item) if($item['id'] < 0) $resolved[$item['id']] = $created[$item['sku']];
				$this->attributes->saveImport($attributes, $resolved, self::listMode($modes['attributes']), true);
				$this->options->saveImport($options, $resolved, self::listMode($modes['options']));
				if($relations) (new Items_Service_RelationImport($this->adapter, $this->clientId))->save($relations, $resolved);
				if($supplierPlan) (new Items_Service_SupplierImport($this->clientId))->save($supplierPlan, $resolved);
				if($termPlan) (new Items_Service_TermImport($this->adapter, $this->clientId))->save($termPlan);
				if($textPlan) $texts->save($textPlan, $resolved);
				if($aliasPlan) $aliases->save($aliasPlan, $resolved);
				if($documents) $documents->save($documentPlan, $resolved);
				// The log names the uploaded file (SHA-256 and format; without an upload the read workbook) and the items of the file.
				if(Items_Service_ImportLog::changed($summary)) (new Items_Service_ImportLog($this->adapter, $this->clientId))->write($workbook['source'] ?? ['sha256' => $workbook['sha256'], 'format' => ''], $mapping, $modes, $summary, array_merge(array_column($identities, 'id'), array_values($resolved)));
			}
			$notices = [];
			foreach($checks as $type => $check) foreach($check['validation']->notices()['notices'] as $notice) $notices[] = ['sheet' => $mapping[$type]] + $notice;
			$count = array_sum(array_map(static fn($check) => $check['validation']->notices()['count'], $checks));
			$changes = $this->changes($items, $mapping['item'], $rows['item'], $textPlan, $aliasPlan);
			[$changes['attributes'], $changes['count']['attributes']] = $this->attributeChanges($values, $mapping['attribute'] ?? '');
			return ['summary' => $summary, 'rounded' => $rounded, 'changes' => $changes, 'notices' => ['count' => $count, 'notices' => $notices], 'clear' => $clear, 'existing' => $existing, 'modes' => $modes, 'formulas' => $formulas, 'retained' => $retained, 'similar' => $similar, 'literal' => $literal, 'ai' => $ai, 'publications' => Application_Service_DocumentList::publications($documentPlan), 'fingerprint' => $fingerprint, 'saved' => $confirmation !== null];
		};
		try {
			// The log and library tables are only checked to be transactional: DocumentList::state() locks and hashes exactly the rows the
			// plan relies on, while state() locks whole tables of the tenant (all accounts, for instance, whose login time changes).
			$result = Items_Service_CsvImport::transaction($this->adapter, $this->clientId, array_merge($tables, ['productimportlog', 'productimportitem'], $documents ? ['libraryuse', 'librarydocument', 'libraryversion', 'libraryfolder', 'libraryplace', 'user', 'permission'] : []), $import);
			// Staged copies become public downloads only after the import's commit; those that cannot be placed are named.
			if($documents && $result['saved']) $result['unplaced'] = $documents->commit();
			return $result;
		} finally {
			$documents?->discard();
		}
	}

	// Numeric cells of decimal columns are rounded to the column scale after formula evaluation; text and identities stay unchanged.
	private function round(string $type, string $sheet, array $rows, array $numeric, array &$rounded): array
	{
		if(!$numeric) return $rows;
		$scales = [];
		foreach(Items_Service_CsvImport::columns($this->adapter, self::TABLES[$type]) as $field => $column) if(preg_match('/^decimal\(\d+,(\d+)\)/', $column['COLUMN_TYPE'], $match)) $scales[$field] = (int)$match[1];
		foreach($rows as $index => $row) {
			if(!empty($row['_invalid'])) continue;
			foreach($numeric[$row['_line']] ?? [] as $field => $true) {
				if(!isset($scales[$field])) continue;
				$value = Items_Service_ExcelImport::round($row[$field], $scales[$field]);
				if($value === $row[$field]) continue;
				$rounded[] = ['sheet' => $sheet, 'line' => $row['_line'], 'identifier' => $row[self::IDENTITY[$type]], 'field' => $field, 'scale' => $scales[$field], 'original' => $row[$field], 'value' => $value];
				$rows[$index][$field] = $value;
			}
		}
		return $rows;
	}

	// Rows whose item reference cannot be decided reliably are skipped instead of reported as unknown.
	private function references(string $type, array $rows, array $identities, array $ambiguous, array $spaced, bool $reliable, array &$check): array
	{
		$field = self::IDENTITY[$type];
		$result = [];
		foreach($rows as $row) {
			$sku = $row[$field];
			if(empty($row['_invalid']) && (isset($ambiguous[$sku]) || isset($spaced[$sku]))) {
				$check['validation']->add($row, $field, isset($ambiguous[$sku]) ? 'ambiguous_sku' : 'sku_space');
				$check['validation']->checked($row);
			} elseif(empty($row['_invalid']) && !$reliable && trim($sku) !== '' && $sku !== 'FORM_CALC' && !isset($identities[$sku])) $check['skipped']++;
			else $result[] = $row;
		}
		return $result;
	}

	// Placeholders other than the row's own columns need attribute values; unreliable values must not be guessed.
	private function dependent(array $row, array $own, bool $unreliable): bool
	{
		if(!$unreliable) return false;
		$map = [];
		foreach($own as $key) $map['#'.$key.'#'] = '';
		foreach($row as $field => $value) if(is_string($value) && $field !== '_line' && preg_match('/#[^#]+#/', strtr($value, $map))) return true;
		return false;
	}

	private function identities(array $rows): array
	{
		$skus = [];
		// Supplier terms name suppliers, not items.
		foreach(array_diff_key(self::IDENTITY, ['term' => true]) as $type => $field) $skus = array_merge($skus, array_column($rows[$type], $field));
		$skus = array_merge($skus, array_column($rows['relation'], 'relatedsku'));
		$skus = array_values(array_filter(array_unique($skus), static fn($sku) => trim($sku) !== '' && $sku !== 'FORM_CALC'));
		$probe = new Items_Service_ImportValidation();
		$items = Items_Service_CsvImport::items($this->adapter, $this->clientId, $skus, $probe);
		$ambiguous = array_fill_keys($probe->ambiguousSkus(), true);
		$keys = Items_Service_CsvImport::skuKeys($this->adapter, $skus);
		// Spaces around a SKU are refused unless an existing item has exactly this SKU; they never create a second item.
		$spaced = [];
		foreach($skus as $sku) if(trim($sku) !== $sku && (!isset($items[$sku]) || $items[$sku]['sku'] !== $sku)) $spaced[$sku] = true;
		$items = array_diff_key($items, $spaced);
		$new = []; $id = 0;
		foreach($rows['item'] as $row) {
			$sku = $row['sku'];
			if(trim($sku) === '' || $sku === 'FORM_CALC' || isset($items[$sku]) || isset($ambiguous[$sku]) || isset($spaced[$sku]) || isset($new[$keys[$sku]])) continue;
			$new[$keys[$sku]] = ['id' => --$id, 'sku' => $sku];
		}
		foreach($skus as $sku) if(!isset($items[$sku]) && isset($new[$keys[$sku]])) $items[$sku] = $new[$keys[$sku]];
		return [$items, $ambiguous, $spaced];
	}

	private function state(array $writeTables): string
	{
		$tables = $writeTables;
		sort($tables);
		$hash = hash_init('sha256');
		foreach($tables as $table) {
			hash_update($hash, $table);
			$stmt = $this->adapter->query('SELECT * FROM '.$this->adapter->quoteIdentifier($table).' WHERE clientid = ? ORDER BY id FOR UPDATE', [$this->clientId]);
			while($row = $stmt->fetch()) hash_update($hash, serialize($row));
			$stmt->closeCursor();
		}
		return hash_final($hash);
	}

	private function mediaState(array $items): array
	{
		$client = (string)$this->clientId;
		$base = realpath(BASE_PATH).'/media/'.$client[0].'/'.(strlen($client) > 1 ? $client[1] : '0').'/'.$client;
		$files = [];
		foreach($items as [$item, $data, $media]) foreach($media as $type => $entries) foreach($entries as $entry) {
			$path = $base.($type === 'image' ? '/images/' : '/downloads/').$entry['url'];
			if(isset($files[$path])) continue;
			$hash = hash_file('sha256', $path);
			if($hash === false) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
			$files[$path] = $hash;
		}
		return $files;
	}

	// $retained lists per item the stored attribute and option titles that 'add' keeps because the file does not list them,
	// $similar the new attribute titles that differ from a stored one of their group only in case or spacing, $values the
	// stored attribute values the file changes (see attributeChanges()).
	// $emptied holds per list the preview of emptying the stored lists of the items without a row on its sheet.
	private function summary(array $items, array $attributes, array $options, array $modes, array &$formulas, array &$retained, array &$similar, array &$values, array $emptied, array $identities): array
	{
		$result = ['newItems' => 0, 'changedItems' => 0, 'unchangedItems' => 0, 'attributes' => array_sum(array_map('count', $attributes)), 'options' => array_sum(array_map('count', $options)), 'attributeLists' => count($attributes), 'unchangedAttributeLists' => 0, 'optionLists' => count($options), 'unchangedOptions' => 0, 'changedAttributes' => 0, 'movedAttributes' => 0, 'removedAttributes' => 0, 'removedAttributeLists' => 0, 'removedAttributeGroups' => 0, 'retainedAttributes' => 0, 'retainedAttributeLists' => 0, 'removedOptions' => 0, 'removedOptionLists' => 0, 'removedOptionGroups' => 0, 'retainedOptions' => 0, 'retainedOptionLists' => 0, 'imageLists' => 0, 'retainedImages' => 0, 'retainedImageLists' => 0, 'removedImages' => 0, 'removedImageLists' => 0, 'downloadLists' => 0, 'retainedDownloads' => 0, 'retainedDownloadLists' => 0, 'removedDownloads' => 0, 'removedDownloadLists' => 0, 'optionsPriced' => 0, 'optionsIncluded' => 0, 'optionsOnRequest' => 0, 'optionsUnavailable' => 0];
		foreach($items as [$item, $data, $media, $listing, $plan]) {
			$result[!$item ? 'newItems' : ($plan['unchanged'] ? 'unchangedItems' : 'changedItems')]++;
			foreach($media as $type => $entries) $result[$type === 'image' ? 'imageLists' : 'downloadLists']++;
			// The media plan of an existing item counts the stored entries the chosen mode keeps or removes.
			foreach($plan['media'] ?? [] as $list => $counts) foreach(['kept' => 'retained', 'removed' => 'removed'] as $count => $prefix) if($counts[$count]) {
				$name = $prefix.($list === 'images' ? 'Image' : 'Download');
				$result[$name.'s'] += $counts[$count];
				$result[$name.'Lists']++;
			}
		}
		$plan = $this->attributes->previewImport($attributes, self::listMode($modes['attributes']), true);
		$result['unchangedAttributeLists'] = $plan['unchangedLists'];
		$result['changedAttributes'] = $plan['changed'];
		$result['movedAttributes'] = $plan['moved'];
		$result['removedAttributes'] = $plan['removed'];
		$result['removedAttributeLists'] = $plan['removedLists'];
		$result['removedAttributeGroups'] = $plan['removedGroups'];
		$result['retainedAttributes'] = $plan['retained'];
		$result['retainedAttributeLists'] = $plan['retainedLists'];
		$formulas = $plan['formulas'];
		$values = $plan['values'];
		$details = ['attributes' => $plan['details']];
		$spelling = $plan['spelling'];
		$plan = $this->options->previewImport($options, self::listMode($modes['options']));
		$result['unchangedOptions'] = $plan['unchanged'];
		$result['removedOptions'] = $plan['removed'];
		$result['removedOptionLists'] = $plan['removedLists'];
		$result['removedOptionGroups'] = $plan['removedGroups'];
		$result['retainedOptions'] = $plan['retained'];
		$result['retainedOptionLists'] = $plan['retainedLists'];
		$details['options'] = $plan['details'];
		$ids = array_slice(array_unique(array_merge(array_keys($details['attributes']), array_keys($details['options']), array_column($spelling, 0))), 0, self::DETAILS);
		$skus = $ids ? $this->adapter->fetchPairs('SELECT id, sku FROM item WHERE clientid = ? AND id IN ('.implode(',', array_fill(0, count($ids), '?')).')', array_merge([$this->clientId], $ids)) : [];
		foreach($details as $list => $entries) foreach($entries as $itemId => $titles) if(isset($skus[$itemId])) $retained[] = ['list' => $list, 'sku' => $skus[$itemId], 'titles' => $titles];
		foreach($spelling as [$itemId, $group, $title, $stored]) if(isset($skus[$itemId])) $similar[] = ['sku' => $skus[$itemId], 'group' => $group, 'title' => $title, 'stored' => $stored];
		// Items without a row on a list's sheet whose stored list 'clear' empties: entries, items and the first SKUs.
		$skus = array_column($identities, 'sku', 'id');
		foreach(array_keys(self::EMPTIED) as $list) {
			$name = 'emptied'.ucfirst($list);
			$plan = $emptied[$list] ?? ['removed' => 0, 'emptied' => []];
			$result[$name] = $plan['removed'];
			$result[$name.'Lists'] = count($plan['emptied']);
			$result[$name.'Skus'] = array_map(static fn(int $id): string => (string)$skus[$id], array_slice($plan['emptied'], 0, self::EMPTIED_SKUS));
		}
		$states = ['priced' => 'optionsPriced', 'included' => 'optionsIncluded', 'on_request' => 'optionsOnRequest', 'unavailable' => 'optionsUnavailable'];
		foreach($options as $list) foreach($list as $option) $result[$states[Items_Model_DbTable_Itemopt::priceState($option['price'] ?? null)]]++;
		return $result;
	}

	// The stored attribute values the file changes, old and new with their unit, and why a change needs a look before the
	// confirmation: it replaces a checked value or a value from another document or data set
	// (Items_Service_AttributeReview::conflict()), or a value someone entered by hand. The file stays authoritative; the
	// replaced row stays as history. [rows, count]; the rows are bounded like the other details.
	private function attributeChanges(array $values, string $sheet): array
	{
		$shown = array_slice($values, 0, self::DETAILS);
		$in = static fn(array $ids): string => implode(',', array_fill(0, count($ids), '?'));
		$read = fn(string $sql, array $ids): array => $ids ? $this->adapter->fetchPairs($sql.' WHERE clientid = ? AND id IN ('.$in($ids).')', array_merge([$this->clientId], $ids)) : [];
		$skus = $read('SELECT id, sku FROM item', array_values(array_unique(array_column($shown, 0))));
		$conditions = $read('SELECT id, title FROM itematrcondition', array_values(array_unique(array_filter(array_map(static fn(array $value): int => (int)($value[2]['conditionid'] ?? 0), $shown)))));
		$text = static fn($value): string => mb_strimwidth(preg_replace('/\s+/u', ' ', trim((string)$value)), 0, self::TEXT, '…', 'UTF-8');
		$show = static fn(array $row): string => $text(trim($row['value'] ?? '').' '.(trim($row['uom'] ?? '') !== '' ? $row['uom'] : ($row['unitcode'] ?? '')));
		$rows = [];
		foreach($shown as [$itemId, $stored, $row, $line, $group]) {
			[$old, $new] = [$show($stored), $show($row)];
			// A changed display text shows that text when value and unit stay.
			if($old === $new) [$old, $new] = [$text($stored['description'] ?? ''), $text($row['description'] ?? '')];
			$note = Items_Service_AttributeReview::conflict($stored, $row) ?? (($stored['origin'] ?? null) === 'manual' && $old !== $new ? 'manual' : '');
			$rows[] = ['sheet' => $sheet, 'line' => $line, 'sku' => (string)($skus[$itemId] ?? ''), 'attribute' => ($group === '' ? '' : $group.' › ').$row['title'], 'condition' => (string)($conditions[$row['conditionid'] ?? 0] ?? ''), 'old' => $old, 'new' => $new, 'note' => $note];
		}
		return [$rows, count($values)];
	}

	// Adds $value to the hash $context: arrays entry by entry down to $depth levels, each entry serialized on its own.
	private static function hash(HashContext $context, $value, int $depth): void
	{
		if(!is_array($value) || $depth === 0) { hash_update($context, serialize($value)); return; }
		hash_update($context, 'a'.count($value).':');
		foreach($value as $key => $entry) {
			hash_update($context, serialize($key));
			self::hash($context, $entry, $depth - 1);
		}
	}

	// Preview details of existing items: cleared values, empty cells that kept a stored value, financial and other changes,
	// and every new or existing item whose public visibility changes (public, archive page only or not public) or that loses
	// its website address: an active item's address then is not found, an ended item's answers "permanently removed".
	private function changes(array $items, string $sheet, array $rows, array $texts = [], array $models = []): array
	{
		$result = ['cleared' => [], 'kept' => [], 'deviation' => [], 'financial' => [], 'other' => [], 'visibility' => [], 'fields' => [], 'count' => ['cleared' => 0, 'kept' => 0, 'deviation' => 0, 'financial' => 0, 'other' => 0, 'visibility' => 0]];
		$lines = array_column($rows, '_line', 'sku');
		$taxes = array_column(Items_Service_CsvImport::references($this->adapter, $this->clientId, 'taxrate'), null, 'id');
		$names = [];
		$show = function(string $field, $value) use ($taxes, &$names): string {
			if($value === null || $value === '') return '';
			if($field === 'taxid') return isset($taxes[$value]) ? $taxes[$value]['name'].' ('.(float)$taxes[$value]['rate'].' %)' : (string)$value;
			// References show their name with the stored ID (0 is no reference), long texts their beginning.
			if(isset(self::REFERENCES[$field]) && ctype_digit((string)$value)) {
				if(!(int)$value) return '';
				[$table, $column] = self::REFERENCES[$field];
				$names[$table] ??= array_column(Items_Service_CsvImport::references($this->adapter, $this->clientId, $table), $column, 'id');
				return isset($names[$table][$value]) ? $names[$table][$value].' ('.$value.')' : (string)$value;
			}
			// Prices and other decimals show at least two and at most the four stored decimal places.
			if(is_numeric($value) && in_array($field, ['price', 'cost', 'specialprice', 'margin', 'minquantity', 'orderquantity', 'length', 'width', 'height', 'weight', 'packlength', 'packwidth', 'packheight', 'packweight'], true)) return preg_replace('/(\.\d\d\d*?)0+$/D', '$1', number_format((float)$value, 4, '.', ''));
			return mb_strimwidth(preg_replace('/\s+/u', ' ', (string)$value), 0, self::TEXT, '…', 'UTF-8');
		};
		$add = static function(string $kind, array $entry) use (&$result): void {
			if(++$result['count'][$kind] <= self::DETAILS) $result[$kind][] = $entry;
		};
		// As Items_Model_DbTable_Item::saveImport(): with shop columns in the file, a written item without shop category
		// leaves the website.
		$columns = [];
		foreach($rows as $row) if(empty($row['_invalid'])) { $columns = array_keys($row); break; }
		$leaving = [];
		if(array_intersect(['shopid', 'shopcatid', 'shopcategory'], $columns)) foreach($items as [$item, $data, $media, $listing, $plan]) {
			if(!$item || $plan['unchanged']) continue;
			$shop = array_replace($item, $data);
			if(empty($shop['shopcatid']) || (int)$shop['shopid'] <= 0) $leaving[(int)$item['id']] = in_array((string)$shop['lifecycle'], Items_Service_Publication::ENDED_LIFECYCLES, true) ? 'gone' : 'removed';
		}
		$paths = $leaving ? array_filter((new Admin_Model_DbTable_Slug(['db' => $this->adapter]))->getPathsByEntity('shops', 'item', array_keys($leaving))) : [];
		foreach($items as [$item, $data, $media, $listing, $plan]) {
			// A new item starts with the column defaults; the shop assignment has already normalized the shop release.
			$before = $item ? self::visibility($item) : '';
			$after = self::visibility(array_replace($item ?: ['deleted' => 0, 'shopenabled' => 0, 'lifecycle' => 'active', 'archivepublic' => 0], array_intersect_key($data, array_flip(['shopenabled', 'lifecycle', 'archivepublic']))));
			$path = $item ? $paths[(int)$item['id']] ?? '' : '';
			if($before !== $after && ($before !== '' || $after !== 'hidden') || $path !== '') $add('visibility', ['sheet' => $sheet, 'line' => $plan['line'] ?? $lines[$data['sku']] ?? 0, 'sku' => $data['sku'], 'old' => $before, 'new' => $after, 'path' => $path, 'address' => $path !== '' ? $leaving[(int)$item['id']] : '']);
			if(!$plan) continue;
			$base = ['sheet' => $sheet, 'line' => $plan['line'], 'sku' => $data['sku']];
			foreach($plan['changes'] as $field => [$old, $new]) {
				$cleared = $new === null || $new === '';
				$result['fields'][$field][$cleared ? 'cleared' : 'changed'] = ($result['fields'][$field][$cleared ? 'cleared' : 'changed'] ?? 0) + 1;
				if($cleared) $add('cleared', $base + ['field' => $field, 'old' => $show($field, $old), 'new' => '']);
				elseif($field === 'taxid' || !in_array($field, self::FINANCIAL, true)) $add($field === 'taxid' ? 'financial' : 'other', $base + ['field' => $field, 'old' => $show($field, $old), 'new' => $show($field, $new)]);
				else {
					// Prices name their change in percent of a stored price above 0.
					$percent = is_numeric($old) && (float)$old > 0 ? ((float)$new - (float)$old) / (float)$old * 100 : null;
					$striking = (float)$new == 0 || $percent !== null && abs($percent) > self::DEVIATION;
					$add($striking ? 'deviation' : 'financial', $base + ['field' => $field, 'old' => $show($field, $old), 'new' => $show($field, $new), 'percent' => $percent === null ? null : round($percent, 1)]);
				}
			}
			foreach($plan['empty'] as $field => $column) $result['fields'][$field]['column'] ??= $column;
			foreach($plan['kept'] as $field => $old) {
				$result['fields'][$field]['kept'] = ($result['fields'][$field]['kept'] ?? 0) + 1;
				$add('kept', $base + ['field' => $field, 'old' => $show($field, $old), 'new' => $show($field, $old)]);
			}
		}
		// Translated texts of existing items, by their column: changed, cleared and kept by an empty cell.
		foreach($texts as $entry) {
			if($entry['item'] < 0) continue;
			$base = ['sheet' => $sheet, 'line' => $entry['line'], 'sku' => $entry['sku']];
			foreach($entry['changes'] as $field => [$old, $new]) {
				$cleared = $new === null;
				$result['fields'][$field][$cleared ? 'cleared' : 'changed'] = ($result['fields'][$field][$cleared ? 'cleared' : 'changed'] ?? 0) + 1;
				$add($cleared ? 'cleared' : 'other', $base + ['field' => $field, 'old' => $show($field, $old), 'new' => $show($field, $new)]);
			}
			foreach($entry['kept'] as $field => $old) {
				$result['fields'][$field]['kept'] = ($result['fields'][$field]['kept'] ?? 0) + 1;
				$result['fields'][$field]['column'] ??= $field;
				$add('kept', $base + ['field' => $field, 'old' => $show($field, $old), 'new' => $show($field, $old)]);
			}
		}
		// Model names of existing items: the names they have and those added; names held back are notices.
		foreach($models as $entry) {
			if($entry['item'] < 0 || !$entry['add']) continue;
			$field = Items_Service_AliasImport::COLUMN;
			$result['fields'][$field]['changed'] = ($result['fields'][$field]['changed'] ?? 0) + 1;
			$add('other', ['sheet' => $sheet, 'line' => $entry['line'], 'sku' => $entry['sku'], 'field' => $field, 'old' => implode('; ', $entry['stored']), 'new' => implode('; ', array_merge($entry['stored'], $entry['add']))]);
		}
		ksort($result['fields']);
		return $result;
	}

	private static function visibility(array $item): string
	{
		return Items_Service_Publication::isPublic($item) ? 'public' : (Items_Service_Publication::isArchivePublic($item) ? 'archive' : 'hidden');
	}

	// Fields whose empty cells may clear stored values when chosen: media titles, download facts, texts, nullable columns
	// and references.
	// $column describes the stored column ('nullable', 'text'); without it the column of the current database is read.
	public static function clearable(string $field, ?array $column = null): bool
	{
		// A translated text, `<field>:<language>`: Items_Service_TextImport reads only the languages of the tenant.
		if(Items_Service_ProductProfiles::translation($field)) return true;
		if(preg_match('/^(?:(?:image|media)\d*title|media\d*(?:'.implode('|', Application_Service_Documents::DOWNLOAD_FACTS).'))$/D', $field)) return true;
		// The technical group is cleared through its path column (technicalgroup), never by its ID.
		if($field === 'techgroupid') return true;
		if(in_array($field, self::NEVER_CLEARED, true) || in_array($field, Items_Model_DbTable_Item::IMPORT_EXCLUDED, true)) return false;
		if($column === null) {
			self::$columns['clearable'] ??= Items_Service_CsvImport::columns(Zend_Db_Table::getDefaultAdapter(), 'item');
			$stored = self::$columns['clearable'][$field] ?? null;
			if($stored === null) return false;
			$column = ['nullable' => $stored['IS_NULLABLE'] === 'YES', 'text' => $stored['CHARACTER_SET_NAME'] !== null];
		}
		return $column['nullable'] || $column['text'] || isset(Items_Model_DbTable_Item::IMPORT_REFERENCES[$field]);
	}

	// The list modes of a preview: every list is 'add' unless 'replace' (or 'clear', see EMPTIED) was chosen for it.
	public static function modes(array $modes): array
	{
		$result = [];
		foreach(self::MODES as $list) {
			$mode = $modes[$list] ?? '';
			$result[$list] = $mode === 'replace' || ($mode === 'clear' && isset(self::EMPTIED[$list])) ? $mode : 'add';
		}
		return $result;
	}

	// The mode the list models plan with: 'clear' replaces the lists, the emptied lists are planned as empty ones.
	private static function listMode(string $mode): string { return $mode === 'clear' ? 'replace' : $mode; }

	// Existing items of the item sheet without a row on the sheet of a list (see EMPTIED), by ID with their SKU. Nothing
	// is unlisted while any area's item identities cannot be read reliably.
	private function unlisted(array $rows, array $sheets, array $identities): array
	{
		$result = array_fill_keys(array_keys(self::EMPTIED), []);
		if(!isset($sheets['item'])) return $result;
		foreach($sheets as $sheet) if(!$sheet['identities']) return $result;
		$items = [];
		foreach($rows['item'] as $row) if(empty($row['_invalid']) && ($identities[$row['sku']]['id'] ?? 0) > 0) $items[(int)$identities[$row['sku']]['id']] = $identities[$row['sku']]['sku'];
		foreach(self::EMPTIED as $list => $type) {
			if(!isset($sheets[$type])) continue;
			$result[$list] = $items;
			foreach($rows[$type] as $row) unset($result[$list][(int)($identities[$row[self::IDENTITY[$type]]]['id'] ?? 0)]);
		}
		return $result;
	}

	// Known import columns per area for header matching and unknown-column notices.
	public static function known(string $column, ?string $type = null): bool
	{
		if($type === null) {
			foreach(array_keys(self::TABLES) as $area) if(self::known($column, $area)) return true;
			return false;
		}
		if($type === 'item') {
			self::$columns['item'] ??= array_keys(array_diff_key(Items_Service_CsvImport::columns(Zend_Db_Table::getDefaultAdapter(), 'item'), array_flip(Items_Model_DbTable_Item::IMPORT_EXCLUDED)));
			// The list prices of the full and prices exports are read without effect; they change only through a price list. So are
			// line and reason of the file of a price list's open rows.
			if(in_array($column, array_merge(self::$columns['item'], Items_Model_DbTable_Item::IMPORT_ALIASES, Items_Service_ProductProfiles::LIST_PRICES, Items_Service_PriceList::OPEN_COLUMNS, [Items_Service_AliasImport::COLUMN]), true) || Items_Model_DbTable_Item::mediaColumn($column)) return true;
			// A translated text of a language of the current tenant's websites (Items_Service_TextImport).
			$translation = Items_Service_ProductProfiles::translation($column);
			return $translation !== null && isset((new Items_Service_ItemText())->languages()[$translation['language']]);
		}
		// Origin and check of a value (PE-7a) of the full export are read without effect: no file checks a value.
		if($type === 'attribute') return in_array($column, array_merge(Items_Model_DbTable_Itematr::IMPORT_FIELDS, array_keys(Items_Model_DbTable_Itematr::IMPORT_NAMES), Items_Model_DbTable_Itematr::EXPORT_ONLY, ['set', 'setvisibility', 'dewawidiscount']), true);
		if($type === 'relation') return in_array($column, Items_Service_RelationImport::FIELDS, true);
		if($type === 'document') return in_array($column, Application_Service_DocumentList::FIELDS, true);
		if($type === 'supplier') return in_array($column, Items_Service_SupplierImport::FIELDS, true);
		if($type === 'term') return in_array($column, Items_Service_TermImport::FIELDS, true);
		return in_array($column, array_merge(Items_Model_DbTable_Itemopt::IMPORT_FIELDS, array_keys(Items_Model_DbTable_Itematr::IMPORT_NAMES), Items_Service_OptionRules::FIELDS, ['parentsku', 'set', 'dewawidiscount']), true);
	}
}
