<?php

// Comparison and visibility of the technical attributes of one item of the tenant (PD-02 P1, P2, P3): key, data type,
// unit, reference condition, source data set and level of each attribute and the level of each group, as the item page
// shows and saves them one field at a time. Every write
// holds the item lock and then the row lock; a key is fixed once set, a second value of a key on the item gets the next
// free instance. Every answer says per output channel whether it shows the attribute and why, in words.
class Items_Service_AttributeSettings
{
	// The output channels the item page explains, in this order; the feed shows no attributes at all.
	public const CHANNELS = ['website', 'search', 'inquiry', 'documents', 'marketplace', 'ai'];
	public const FIELDS = ['attrkey', 'visibility', 'datatype', 'unitcode', 'unitsuggestion', 'conditionid', 'sourcedatasetid', 'source'];

	private Items_Model_DbTable_Item $itemDb;
	private Zend_Db_Adapter_Abstract $db;
	private ?DEEC_Translate $translate;

	public function __construct()
	{
		$this->itemDb = new Items_Model_DbTable_Item();
		$this->db = $this->itemDb->getAdapter();
		$this->translate = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate') : null;
	}

	// Groups of the item in their order with their attributes, and the attributes without group (id 0), for the first
	// display: every value the page shows, the key preview and the keys of the tenant used for the same title.
	public function forItem(int $itemId): array
	{
		$this->requirePermission('view');
		$groups = [0 => ['id' => 0, 'title' => $this->text('ITEMS_ATTRIBUTE_NO_GROUP'), 'visibility' => null, 'attributes' => []]];
		foreach($this->db->fetchAll('SELECT id, title, visibility FROM itematrset WHERE clientid = ? AND parentid = ? AND deleted = 0 ORDER BY ordering, id', [$this->clientId(), $itemId]) as $set) {
			$groups[(int)$set['id']] = ['id' => (int)$set['id'], 'title' => (string)$set['title'], 'visibility' => $set['visibility'], 'attributes' => []];
		}
		$rows = $this->db->fetchAll('SELECT id, atrsetid, title, value, description, uom, attrkey, instancekey, datatype, unitcode, conditionid, sourcedatasetid, visibility, origin, sourceclientid, sourceversionid, sourcepage, reviewed, reviewedby, reviewhash, '
			. Items_Service_AttributeVisibility::conditionPublic('itematr') . ' AS ' . Items_Service_AttributeVisibility::CONDITION_FIELD
			. ' FROM itematr WHERE clientid = ? AND parentid = ? AND deleted = 0 ORDER BY ordering, id', [$this->clientId(), $itemId]);
		$suggestions = $this->suggestions(array_column($rows, 'title'));
		$conditions = (new Items_Service_AttributeConditions())->byIds(array_column($rows, 'conditionid'));
		$sources = $this->sources($itemId);
		$review = ['reviewers' => $this->reviewers(array_column($rows, 'reviewedby')), 'documents' => $this->documents($itemId, $rows)];
		foreach($rows as $row) {
			$group = $groups[(int)$row['atrsetid']] ?? $groups[0];
			$groups[$group['id']]['attributes'][] = $this->attribute($row, $group, $suggestions, $conditions, $sources, $review);
		}
		// Titles in further languages (VM-187): an attribute by its key, a group by its title, both for the whole tenant.
		$titles = new Items_Service_AttributeTitles();
		$texts = $titles->forNames(array_column($rows, 'attrkey'), array_column(array_slice($groups, 1, null, true), 'title'));
		foreach($groups as &$group) {
			$group['titleTexts'] = $group['id'] ? $texts['group'][Items_Service_AttributeTitles::groupName($group['title'])] ?? [] : [];
			foreach($group['attributes'] as &$attribute) $attribute['titleTexts'] = $texts['attribute'][(string)$attribute['attrkey']] ?? [];
			unset($attribute);
		}
		unset($group);
		$ungrouped = $groups[0];
		unset($groups[0]);
		if($ungrouped['attributes']) $groups[] = $ungrouped;
		// The values a check of the item list leads to (PIM-132 K2): a counted value of a template line with unit that has
		// none, and the values of a contradiction.
		$template = (new Items_Service_AttributeTemplates())->forItem($itemId);
		$units = array_column($rows, 'unitcode', 'id');
		$checks = [];
		foreach($template['lines'] as $line) if($line['unitcode'] !== null) foreach($line['present'] as $id) if(($units[$id] ?? null) === null) $checks[$id][] = 'unit';
		foreach(Items_Service_ProductChecks::contradicting($rows, $this->clientId()) as $id) $checks[$id][] = 'conflict';
		return ['groups' => array_values($groups), 'levels' => $this->levels(), 'datatypes' => $this->datatypes(), 'units' => $this->units(),
			'template' => $template, 'titleLanguages' => $titles->languages(), 'conditions' => $this->conditions(), 'checks' => array_map(static fn(array $list): string => implode(' ', array_unique($list)), $checks), 'sources' => $sources === null ? null : array_values(array_filter($sources, static fn(array $source): bool => $source['usable']))];
	}

	// Saves one field of an attribute of the item and returns the attribute as forItem() describes it.
	public function setAttribute(int $itemId, int $attributeId, string $field, string $value): array
	{
		$this->requirePermission('edit');
		if(!in_array($field, self::FIELDS, true)) throw new DomainException('MESSAGES_INVALID_REQUEST');
		return $this->transaction(function() use ($itemId, $attributeId, $field, $value) {
			$this->lockItem($itemId);
			$row = $this->db->fetchRow('SELECT * FROM itematr WHERE id = ? AND clientid = ? AND parentid = ? AND deleted = 0 FOR UPDATE', [$attributeId, $this->clientId(), $itemId]);
			if(!$row) throw new DomainException('ITEMS_ATTRIBUTE_NOT_FOUND');
			$change = $this->change($itemId, $row, $field, $value);
			if($change) {
				try {
					$this->db->update('itematr', $change + ['modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()], ['id = ?' => $attributeId, 'clientid = ?' => $this->clientId()]);
				} catch(Zend_Db_Exception $error) {
					// The same key, instance and condition: on a condition the operating point is taken (PIM-132 E-6).
					if(Items_Service_AttributeIdentity::duplicate($error)) throw new DomainException($field === 'conditionid' ? 'ITEMS_ATTRIBUTE_POINT_TAKEN' : 'ITEMS_ATTRIBUTE_KEY_TAKEN');
					throw $error;
				}
			}
			return $this->describe($itemId, $attributeId);
		});
	}

	// Checks ($mark) or unchecks a value of the item (PE-7a): only this action writes the check, with time and person from
	// the session and the hash of the value as it is stored now. Returns the attribute as forItem() describes it.
	public function review(int $itemId, int $attributeId, bool $mark): array
	{
		$this->requirePermission('edit');
		return $this->transaction(function() use ($itemId, $attributeId, $mark) {
			$this->lockItem($itemId);
			$row = $this->db->fetchRow('SELECT * FROM itematr WHERE id = ? AND clientid = ? AND parentid = ? AND deleted = 0 FOR UPDATE', [$attributeId, $this->clientId(), $itemId]);
			if(!$row) throw new DomainException('ITEMS_ATTRIBUTE_NOT_FOUND');
			$check = $mark ? ['reviewed' => date('Y-m-d H:i:s'), 'reviewedby' => $this->userId(), 'reviewhash' => Items_Service_AttributeReview::hash($row)] : ['reviewed' => null, 'reviewedby' => null, 'reviewhash' => null];
			$this->db->update('itematr', $check, ['id = ?' => $attributeId, 'clientid = ?' => $this->clientId()]);
			return $this->describe($itemId, $attributeId);
		});
	}

	// A new value of a line of the template of the item's group, entered on the item page: key, type, unit, level and the
	// newest revision of the line's condition come from the line as defaults (a line whose condition is removed takes
	// none), the group by its title (created if the item has none of that title), the value as
	// entered in the form of its type. Nothing is saved without a value, and the template never writes one itself. The
	// value is a hand entry (origin manual), which a document or import takes over only as a conflict (PIM-132 VM-169).
	public function addFromTemplate(int $itemId, int $lineId, string $value): array
	{
		$this->requirePermission('edit');
		return $this->transaction(function() use ($itemId, $lineId, $value) {
			$this->lockItem($itemId);
			$line = null;
			foreach((new Items_Service_AttributeTemplates())->forItem($itemId)['lines'] as $candidate) if($candidate['id'] === $lineId) $line = $candidate;
			if(!$line) throw new DomainException('ITEMS_TEMPLATE_LINE_NOT_FOUND');
			if($line['present'] && !$line['multivalue']) throw new DomainException('ITEMS_ATTRIBUTE_KEY_TAKEN');
			if($line['conditionkey'] !== '' && $line['conditionId'] === null) throw new DomainException('ITEMS_TEMPLATE_CONDITION_MISSING');
			if(trim($value) === '') throw new DomainException('ITEMS_TEMPLATE_VALUE_REQUIRED');
			$type = $line['datatype'] === 'text' ? null : $line['datatype'];
			$stored = $type === null ? trim($value) : $this->checked(['datatype' => $type, 'value' => $value])['value'];
			if($type === 'enum' && !array_key_exists($stored, $line['allowed'] ?? [])) throw new DomainException('ITEMS_ATTRIBUTE_INVALID_CHOICE');
			$setId = (int)$this->db->fetchOne('SELECT id FROM itematrset WHERE clientid = ? AND parentid = ? AND deleted = 0 AND title = ? ORDER BY ordering, id LIMIT 1', [$this->clientId(), $itemId, $line['settitle']]);
			$sets = new Items_Model_DbTable_Itematrset();
			if(!$setId) $setId = (int)$sets->addPositionSet(['parentid' => $itemId, 'title' => $line['settitle']]);
			$instance = $line['present'] ? Items_Service_AttributeIdentity::nextInstance($this->db, $this->clientId(), $itemId, $line['attrkey']) : null;
			// The text shown on the item: the entered number with its unit (keeping the user's decimal comma), the label of a choice or boolean.
			$uom = $line['unitcode'] !== null ? Items_Service_AttributeUnits::symbol($line['unitcode']) : null;
			$display = match($type) { 'enum' => (string)$line['allowed'][$stored], 'boolean' => $this->text($stored === '1' ? 'ITEMS_ATTRIBUTE_BOOLEAN_YES' : 'ITEMS_ATTRIBUTE_BOOLEAN_NO'),
				'number' => trim(trim($value) . ' ' . $uom), default => $value };
			$id = (new Items_Model_DbTable_Itematr())->addPosition(['parentid' => $itemId, 'itemid' => $itemId, 'atrsetid' => $setId, 'title' => $line['title'], 'value' => $stored, 'description' => trim($display),
				'uom' => $uom, 'attrkey' => $line['attrkey'], 'instancekey' => $instance, 'datatype' => $type,
				'unitcode' => $line['unitcode'], 'visibility' => $line['visibility'], 'conditionid' => $line['conditionId'], 'origin' => 'manual']);
			return $this->describe($itemId, $id);
		});
	}

	// Saves the level of a group of the item and returns the group with all its attributes.
	public function setGroup(int $itemId, int $groupId, string $value): array
	{
		$this->requirePermission('edit');
		return $this->transaction(function() use ($itemId, $groupId, $value) {
			$this->lockItem($itemId);
			$group = $this->db->fetchRow('SELECT id, visibility FROM itematrset WHERE id = ? AND clientid = ? AND parentid = ? AND deleted = 0 FOR UPDATE', [$groupId, $this->clientId(), $itemId]);
			if(!$group) throw new DomainException('ITEMS_ATTRIBUTE_GROUP_NOT_FOUND');
			$level = $this->level($value);
			if($level !== $group['visibility']) {
				$this->db->update('itematrset', ['visibility' => $level, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()], ['id = ?' => $groupId, 'clientid = ?' => $this->clientId()]);
			}
			foreach($this->forItem($itemId)['groups'] as $described) if($described['id'] === $groupId) return $described;
			throw new DomainException('ITEMS_ATTRIBUTE_GROUP_NOT_FOUND');
		});
	}

	// The columns a field change writes; none if the value stays.
	private function change(int $itemId, array $row, string $field, string $value): array
	{
		$value = trim($value);
		if($field === 'visibility') {
			$level = $this->level($value);
			return $level === $row['visibility'] ? [] : ['visibility' => $level];
		}
		if($field === 'unitcode') {
			// The unit of the stored number; the display text (uom) stays as entered. A unit set by a person makes the value a
			// hand entry, its source stays as what it was derived from (PIM-132).
			$code = $this->checked(['unitcode' => $value])['unitcode'];
			return $code === $row['unitcode'] ? [] : ['unitcode' => $code, 'origin' => 'manual'];
		}
		if($field === 'unitsuggestion') {
			// The unit the display text names, confirmed (PIM-132 K3a): worked out again here, the request names only the unit
			// the person saw; a value without type becomes a number with it in the same step.
			$change = Items_Service_AttributeUnitSuggestions::forRow($row);
			if($change === null || $change['unitcode'] !== $value) throw new DomainException('ITEMS_ATTRIBUTE_UNIT_NO_SUGGESTION');
			return $change;
		}
		if($field === 'conditionid' || $field === 'sourcedatasetid') {
			// Only a keyed value names what it was measured at or taken from; ids are checked within the tenant (and for a
			// source within the item), unknown and foreign ones are refused, never created.
			$id = $value === '' ? null : (preg_match('/^[1-9][0-9]{0,9}$/D', $value) ? (int)$value : throw new DomainException('ITEMS_ATTRIBUTE_INVALID_REFERENCE'));
			if($id === ($row[$field] === null ? null : (int)$row[$field])) return [];
			if($id !== null && $row['attrkey'] === null) throw new DomainException('ITEMS_ATTRIBUTE_REFERENCE_NEEDS_KEY');
			if($id !== null && $field === 'conditionid') (new Items_Service_AttributeConditions())->check($id);
			if($id !== null && $field === 'sourcedatasetid' && !($this->sources($itemId, $id)[$id]['usable'] ?? false)) throw new DomainException('ITEMS_ATTRIBUTE_SOURCE_NOT_FOUND');
			// A value taken from an approved data set is of that origin (PE-7a).
			return [$field => $id] + ($field === 'sourcedatasetid' && $id !== null ? ['origin' => 'dataset'] : []);
		}
		if($field === 'source') {
			// The document version, and page, a value was taken from (PE-7a): a version of a document the item uses and the
			// user may read, not withdrawn (Application_Service_RecordDocuments::sourceAllowed()); the value is then of
			// document origin. Empty removes the reference; ids are never created.
			if($value === '') return $row['sourceversionid'] === null ? [] : ['sourceclientid' => null, 'sourceversionid' => null, 'sourcepage' => null];
			if(!preg_match('/^([1-9][0-9]{0,9})(?::([1-9][0-9]{0,4}))?$/D', $value, $match) || (int)($match[2] ?? 0) > 65535) throw new DomainException('ITEMS_ATTRIBUTE_INVALID_REFERENCE');
			[$version, $page] = [(int)$match[1], isset($match[2]) ? (int)$match[2] : null];
			$documents = Application_Service_RecordDocuments::open('items', 'item', $itemId);
			if(!$documents || !$documents->sourceAllowed($version, $page)) throw new DomainException('ITEMS_ATTRIBUTE_DOCUMENT_NOT_FOUND');
			$change = ['sourceclientid' => (int)$this->db->fetchOne('SELECT clientid FROM libraryversion WHERE id = ? LOCK IN SHARE MODE', [$version]), 'sourceversionid' => $version, 'sourcepage' => $page, 'origin' => 'document'];
			$stored = ['sourceclientid' => $row['sourceclientid'] === null ? null : (int)$row['sourceclientid'], 'sourceversionid' => $row['sourceversionid'] === null ? null : (int)$row['sourceversionid'],
				'sourcepage' => $row['sourcepage'] === null ? null : (int)$row['sourcepage'], 'origin' => $row['origin']];
			return $change === $stored ? [] : $change;
		}
		if($field === 'datatype') {
			// Text is the type without a stored type (NULL), as for every attribute before.
			$type = $this->checked(['datatype' => $value])['datatype'];
			if($type === 'text') $type = null;
			if($type === $row['datatype']) return [];
			if($type === 'enum') {
				// A choice exists only where the template of the item's group defines it; the stored value must be one of its codes.
				$choices = $row['attrkey'] === null ? null : (new Items_Service_AttributeTemplates())->choices($itemId, $row['attrkey']);
				if($choices === null) throw new DomainException('ITEMS_ATTRIBUTE_CHOICE_WITHOUT_TEMPLATE');
				if(trim((string)$row['value']) !== '' && !array_key_exists(trim((string)$row['value']), $choices)) throw new DomainException('ITEMS_ATTRIBUTE_INVALID_CHOICE');
				return ['datatype' => 'enum'] + (trim((string)$row['value']) !== $row['value'] ? ['value' => trim((string)$row['value'])] : []);
			}
			// The stored value takes the form of its type; the display text (description) stays as entered.
			$stored = $type === null || trim((string)$row['value']) === '' ? $row['value'] : $this->checked(['datatype' => $type, 'value' => (string)$row['value']])['value'];
			return ['datatype' => $type] + ($stored !== $row['value'] ? ['value' => $stored] : []);
		}
		// A key names the property for comparison; once set it stays, a change would make another property of it.
		$key = $this->checked(['attrkey' => $value])['attrkey'];
		if($row['attrkey'] !== null) {
			if($key === $row['attrkey']) return [];
			throw new DomainException('ITEMS_ATTRIBUTE_KEY_FIXED');
		}
		if($key === null) throw new DomainException('ITEMS_ATTRIBUTE_KEY_REQUIRED');
		// An instance only where the key already has a value at the same condition (PIM-132 E-6).
		$taken = (int)$this->db->fetchOne('SELECT COUNT(*) FROM itematr WHERE clientid = ? AND parentid = ? AND attrkey = ? AND conditionid <=> ? AND deleted = 0', [$this->clientId(), $itemId, $key, $row['conditionid']]);
		return ['attrkey' => $key, 'instancekey' => $taken ? Items_Service_AttributeIdentity::nextInstance($this->db, $this->clientId(), $itemId, $key) : null];
	}

	private function checked(array $values): array
	{
		try {
			return Items_Service_AttributeIdentity::normalize($values);
		} catch(Items_Service_ImportValueError $error) {
			throw new DomainException('ITEMS_ATTRIBUTE_INVALID_' . strtoupper(substr($error->reason, strlen('attribute_'))));
		}
	}

	private function level(string $value): ?string
	{
		try {
			return Items_Service_AttributeVisibility::level(trim($value));
		} catch(DomainException $error) {
			throw new DomainException('ITEMS_ATTRIBUTE_INVALID_VISIBILITY');
		}
	}

	private function describe(int $itemId, int $attributeId): array
	{
		foreach($this->forItem($itemId)['groups'] as $group) {
			foreach($group['attributes'] as $attribute) if($attribute['id'] === $attributeId) return $attribute;
		}
		throw new DomainException('ITEMS_ATTRIBUTE_NOT_FOUND');
	}

	// The approved technical data sets bound to the item (by a technical profile of the item or a file of the item the
	// revision names), id => description; NULL without the right to see technical data. $id adds that data set, locked
	// for a write. A withdrawn or replaced revision stays listed for values that name it, but is no longer usable.
	private function sources(int $itemId, ?int $id = null): ?array
	{
		if(!(new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission('items', 'technicaldataset', 'view')) {
			if($id !== null) throw new DomainException('MESSAGES_ACCESS_DENIED');
			return null;
		}
		$where = $id === null ? '' : ' AND d.id = ' . (int)$id;
		$rows = $this->db->fetchAll('SELECT d.id, d.dataset_key, d.revision, d.dataset_type, d.manufacturer_name, d.manufacturer_revision, d.status FROM technicaldataset d WHERE d.clientid = ?' . $where
			. ' AND (EXISTS (SELECT 1 FROM itemtechnicalprofile p WHERE p.clientid = d.clientid AND p.datasetid = d.id AND p.itemid = ? AND p.status <> \'withdrawn\')'
			. " OR JSON_UNQUOTE(JSON_EXTRACT(d.payload_json, '$.record.file_ref.itemid')) = ?) ORDER BY d.dataset_key, d.revision DESC LIMIT 201" . ($id === null ? '' : ' LOCK IN SHARE MODE'),
			[$this->clientId(), $itemId, (string)$itemId]);
		$sources = [];
		foreach($rows as $source) {
			$label = trim((string)$source['manufacturer_name'] . ' ' . (string)$source['manufacturer_revision']);
			$sources[(int)$source['id']] = ['id' => (int)$source['id'], 'reference' => $source['dataset_key'] . '@' . (int)$source['revision'], 'label' => $label !== '' ? $label : $source['dataset_key'] . '@' . (int)$source['revision'], 'type' => $source['dataset_type'],
				'manufacturer' => (string)$source['manufacturer_name'], 'status' => $source['status'], 'usable' => $source['status'] === 'approved'];
		}
		return $sources;
	}

	// The conditions of the tenant a value may name, by kind.
	private function conditions(): array
	{
		$conditions = [];
		foreach((new Items_Service_AttributeConditions())->all() as $condition) {
			$conditions[$condition['kind']]['title'] = $condition['kindTitle'];
			$conditions[$condition['kind']]['conditions'][] = ['id' => $condition['id'], 'title' => $condition['title'], 'label' => $condition['label'], 'reference' => $condition['reference'], 'latest' => $condition['latest']];
		}
		return $conditions;
	}

	// Names of the accounts that checked values, only of the viewer's own client (as the import log); id => name.
	private function reviewers(array $ids): array
	{
		$ids = array_values(array_unique(array_map('intval', array_filter($ids))));
		if(!$ids) return [];
		return array_map('strval', $this->db->fetchPairs('SELECT id, name FROM user WHERE clientid = ? AND id IN (' . implode(',', $ids) . ") AND name IS NOT NULL AND name <> ''",
			[(int)(((array)Zend_Registry::get('User'))['clientid'] ?? 0)]));
	}

	// The document versions the values name, as the short line the item page shows: title, version label and page, and
	// whether the version is withdrawn or no longer current. Only versions the user may read at the item; others stay
	// unnamed. "version:page" => line.
	private function documents(int $itemId, array $rows): array
	{
		$named = array_unique(array_map(static fn(array $row): string => $row['sourceversionid'] . ':' . $row['sourcepage'], array_filter($rows, static fn(array $row): bool => $row['sourceversionid'] !== null)));
		$documents = $named ? Application_Service_RecordDocuments::open('items', 'item', $itemId) : null;
		$lines = [];
		foreach($documents ? $named : [] as $key) {
			[$version, $page] = explode(':', $key);
			$source = $documents->source((int)$version, $page === '' ? null : (int)$page);
			if(!$source) continue;
			$parts = [$source['title'], (string)$source['label'], $page === '' ? '' : $this->text('ITEMS_ATTRIBUTE_DOCUMENT_PAGE', [$page]),
				['withdrawn' => $this->text('ITEMS_ATTRIBUTE_DOCUMENT_WITHDRAWN'), 'stale' => $this->text('ITEMS_ATTRIBUTE_DOCUMENT_STALE')][$source['state']] ?? ''];
			$lines[$key] = implode(' · ', array_filter($parts, static fn(string $part): bool => $part !== ''));
		}
		return $lines;
	}

	private function attribute(array $row, array $group, array $suggestions, array $conditions = [], ?array $sources = null, array $review = []): array
	{
		$title = (string)$row['title'];
		$channels = $decisions = [];
		foreach(self::CHANNELS as $channel) {
			$decision = $decisions[$channel] = Items_Service_AttributeVisibility::decision($channel, $row, $group['id'] ? $group : null);
			$channels[] = ['key' => $channel, 'label' => $this->text('ITEMS_ATTRIBUTE_CHANNEL_' . strtoupper($channel)), 'visible' => $decision['visible'],
				'reason' => $this->reason($decision)];
		}
		$reasons = array_unique(array_column($channels, 'reason'));
		$website = $channels[0];
		// PIM-132 E-5: the condition whose release alone keeps the value off website and shop, for the hint at the value.
		$condition = $this->conditionOf($row, $conditions);
		$hidden = $decisions['website']['source'] === 'condition' && $condition && !$condition['removed'];
		$type = $row['datatype'] ?? null;
		$unit = $row['unitcode'] ?? null;
		$suggestion = Items_Service_AttributeUnitSuggestions::forRow($row);
		return ['id' => (int)$row['id'], 'title' => $title, 'value' => (string)$row['value'], 'description' => (string)$row['description'], 'uom' => (string)$row['uom'],
			'attrkey' => $row['attrkey'], 'instancekey' => $row['instancekey'], 'datatype' => $type, 'visibility' => $row['visibility'],
			'unitcode' => $unit, 'unitSymbol' => Items_Service_AttributeUnits::known($unit) ? Items_Service_AttributeUnits::symbol($unit) : '', 'unitHint' => $type === 'number' && $unit === null,
			// PIM-132 K3a: the unit the display text names without doubt, offered for confirmation, never set by itself; for a
			// value without type that reads as a number, confirming also makes it a number (unitSuggestionNumber).
			'unitSuggestion' => $suggestion['unitcode'] ?? null, 'unitSuggestionNumber' => isset($suggestion['datatype']),
			'condition' => $condition, 'source' => $this->sourceOf($row, $sources),
			'conditionInternal' => $hidden ? ['id' => $condition['id'], 'title' => $condition['title'], 'revision' => $condition['revision']] : null,
			// PE-7a: check state, when and by whom, origin and the short line of the document or data set the value comes from.
			'reviewState' => Items_Service_AttributeReview::state($row), 'reviewedAt' => ($row['reviewed'] ?? null) === null ? null : date('Y-m-d H:i', strtotime($row['reviewed'])),
			'reviewedAtText' => ($row['reviewed'] ?? null) === null ? null : $this->dateTime((string)$row['reviewed']),
			'reviewedBy' => ($row['reviewed'] ?? null) === null ? null : ($review['reviewers'][(int)$row['reviewedby']] ?? $this->text('ITEMS_ATTRIBUTE_REVIEWER_UNKNOWN')),
			'sourceKind' => $row['origin'] ?? null, 'sourceLabel' => $this->originLine($row, $sources, $review['documents'] ?? []),
			'datatypeLabel' => $this->datatypes()[in_array($type, ['number', 'boolean'], true) ? $type : ''], 'suggestedDatatype' => $type === null ? $this->suggestedType((string)$row['value']) : null,
			'keyPreview' => $row['attrkey'] === null ? Items_Service_AttributeIdentity::keyFromTitle($title) : null,
			'keySuggestions' => $row['attrkey'] === null ? ($suggestions[self::titleKey($title)] ?? []) : [],
			'channels' => $channels, 'reason' => count($reasons) === 1 ? reset($reasons) : null,
			'summary' => $this->text('ITEMS_ATTRIBUTE_SUMMARY', [$website['label'], $this->text($website['visible'] ? 'ITEMS_ATTRIBUTE_SHOWN' : 'ITEMS_ATTRIBUTE_HIDDEN'), $website['reason']])];
	}

	// The short line of the document or data set a value comes from; a hand entry names it as what it was derived from.
	private function originLine(array $row, ?array $sources, array $documents): string
	{
		$line = '';
		if(($row['sourceversionid'] ?? null) !== null) $line = $documents[$row['sourceversionid'] . ':' . $row['sourcepage']] ?? '';
		elseif(($row['sourcedatasetid'] ?? null) !== null) $line = (string)($sources[(int)$row['sourcedatasetid']]['label'] ?? '');
		return $line !== '' && ($row['origin'] ?? null) === 'manual' ? $this->text('ITEMS_ORIGIN_DERIVED', [$line]) : $line;
	}

	private function conditionOf(array $row, array $conditions): ?array
	{
		$condition = $row['conditionid'] === null ? null : ($conditions[(int)$row['conditionid']] ?? null);
		if(!$condition) return null;
		return ['id' => $condition['id'], 'title' => $condition['title'], 'basis' => $condition['basis'], 'label' => $condition['label'], 'reference' => $condition['reference'], 'revision' => $condition['revision'],
			'removed' => $condition['deleted']];
	}

	// Internal only: the source of a value as reference and state; without the right to see technical data only that
	// there is one.
	private function sourceOf(array $row, ?array $sources): ?array
	{
		if($row['sourcedatasetid'] === null) return null;
		if($sources === null) return ['id' => null, 'hidden' => true];
		$source = $sources[(int)$row['sourcedatasetid']] ?? null;
		if(!$source) return ['id' => (int)$row['sourcedatasetid'], 'reference' => null, 'withdrawn' => true];
		return ['id' => $source['id'], 'reference' => $source['reference'], 'label' => $source['label'], 'type' => $source['type'], 'manufacturer' => $source['manufacturer'], 'withdrawn' => !$source['usable']];
	}

	private function reason(array $decision): string
	{
		if($decision['source'] === 'legacy') return $this->text('ITEMS_ATTRIBUTE_REASON_LEGACY');
		if($decision['source'] === 'title') return $this->text('ITEMS_ATTRIBUTE_REASON_TITLE');
		if($decision['source'] === 'condition') return $this->text('ITEMS_ATTRIBUTE_REASON_CONDITION');
		return $this->text('ITEMS_ATTRIBUTE_REASON_' . strtoupper($decision['source']), [$this->levels()[$decision['level']]]);
	}

	// Keys used in the tenant for the same title (trimmed, case ignored), most used first.
	private function suggestions(array $titles): array
	{
		$titles = array_values(array_unique(array_filter(array_map([self::class, 'titleKey'], $titles), 'strlen')));
		if(!$titles) return [];
		$rows = $this->db->fetchAll('SELECT LOWER(TRIM(title)) AS titlekey, attrkey, COUNT(*) AS uses FROM itematr WHERE clientid = ? AND deleted = 0 AND attrkey IS NOT NULL AND '
			. $this->db->quoteInto('LOWER(TRIM(title)) IN (?)', $titles) . ' GROUP BY titlekey, attrkey ORDER BY uses DESC, attrkey', [$this->clientId()]);
		$suggestions = [];
		foreach($rows as $row) $suggestions[$row['titlekey']][] = $row['attrkey'];
		return $suggestions;
	}

	private static function titleKey(string $title): string
	{
		return mb_strtolower(trim($title), 'UTF-8');
	}

	private function suggestedType(string $value): ?string
	{
		if(trim($value) === '') return null;
		try {
			Items_Service_AttributeIdentity::value('number', $value);
			return 'number';
		} catch(Items_Service_ImportValueError $error) {
			return null;
		}
	}

	public function levels(): array
	{
		return ['' => $this->text('ITEMS_ATTRIBUTE_LEVEL_NONE'), 'public' => $this->text('ITEMS_ATTRIBUTE_LEVEL_PUBLIC'), 'documents' => $this->text('ITEMS_ATTRIBUTE_LEVEL_DOCUMENTS'),
			'internal' => $this->text('ITEMS_ATTRIBUTE_LEVEL_INTERNAL')];
	}

	// The units of the catalog by quantity in catalog order, base unit first; a unit without symbol shows its quantity.
	public function units(): array
	{
		$units = [];
		foreach(Items_Service_AttributeUnits::UNITS as $code => [$quantity, $symbol]) {
			$title = $units[$quantity]['title'] ?? $this->text('ITEMS_UNIT_QUANTITY_' . strtoupper($quantity));
			$units[$quantity]['title'] = $title;
			$units[$quantity]['units'][$code] = $symbol !== '' ? $symbol : $title;
		}
		return $units;
	}

	public function datatypes(): array
	{
		return ['' => $this->text('ITEMS_ATTRIBUTE_DATATYPE_TEXT'), 'number' => $this->text('ITEMS_ATTRIBUTE_DATATYPE_NUMBER'), 'boolean' => $this->text('ITEMS_ATTRIBUTE_DATATYPE_BOOLEAN')];
	}

	private function lockItem(int $itemId): void
	{
		if(!$this->db->fetchOne('SELECT id FROM item WHERE id = ? AND clientid = ? AND deleted = 0 FOR UPDATE', [$itemId, $this->clientId()])) throw new DomainException('ITEMS_ATTRIBUTE_NOT_FOUND');
	}

	private function transaction(callable $work): array
	{
		$this->db->beginTransaction();
		try {
			$result = $work();
			$this->db->commit();
			return $result;
		} catch(Throwable $error) {
			$this->db->rollBack();
			throw $error;
		}
	}

	// A stored time in the user's language, as dates elsewhere in DEWAWI (DEEC_Display): medium date and short time.
	private function dateTime(string $value): string
	{
		$locale = Zend_Registry::isRegistered('Zend_Locale') ? Zend_Registry::get('Zend_Locale') : null;
		$date = new Zend_Date($value, 'yyyy-MM-dd HH:mm:ss', $locale);
		return $date->toString(Zend_Date::DATE_MEDIUM, $locale) . ' ' . $date->toString(Zend_Date::TIME_SHORT, $locale);
	}

	private function text(string $key, array $values = []): string
	{
		return $this->translate ? $this->translate->t($key, $values) : $key;
	}

	private function clientId(): int
	{
		return (int)$this->itemDb->getClientId();
	}

	private function userId(): int
	{
		return (int)(((array)Zend_Registry::get('User'))['id'] ?? 0);
	}

	private function requirePermission(string $action): void
	{
		if(!(new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission('items', 'item', $action)) throw new DomainException('MESSAGES_ACCESS_DENIED');
	}
}
