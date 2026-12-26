<?php

// Attribute templates per technical product group of the tenant (PD-02 P4): a group is a category of type `technical`;
// its template lists the attributes the group expects, with key, group title, title, data type, allowed values of a
// choice, unit, default level of new values (internal unless set), several values, filter, comparison and the kind of
// reference condition required. A template only pre-fills and lists gaps: it never writes or changes a value, and a
// change of the template changes no item. A removed or retyped group counts as no group.
class Items_Service_AttributeTemplates
{
	public const DATATYPES = ['text', 'number', 'boolean', 'enum'];
	private const LINE = 'id, attrkey, settitle, title, datatype, allowed_json, unitcode, visibility, multivalue, filterable, comparable, conditionkind, ordering';

	private Items_Model_DbTable_Item $itemDb;
	private Zend_Db_Adapter_Abstract $db;
	private ?DEEC_Translate $translate;

	public function __construct()
	{
		$this->itemDb = new Items_Model_DbTable_Item();
		$this->db = $this->itemDb->getAdapter();
		$this->translate = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate') : null;
	}

	// The template of a group with its lines in order, and the choices the form offers.
	public function forGroup(int $groupId): array
	{
		$this->requirePermission('view');
		$group = $this->group($groupId);
		$template = $this->db->fetchRow('SELECT id, title FROM itematrtemplate WHERE clientid = ? AND categoryid = ? AND deleted = 0', [$this->clientId(), $groupId]);
		$settings = new Items_Service_AttributeSettings();
		$kinds = [];
		foreach(array_keys(Items_Service_AttributeConditionKinds::KINDS) as $kind) $kinds[$kind] = $this->text('ITEMS_CONDITION_KIND_' . strtoupper($kind));
		return ['group' => $group, 'template' => $template ? ['id' => (int)$template['id'], 'title' => (string)$template['title']] : null,
			'lines' => $template ? $this->lines((int)$template['id']) : [], 'units' => $settings->units(), 'levels' => array_slice($settings->levels(), 1, null, true), 'kinds' => $kinds,
			'datatypes' => array_combine(self::DATATYPES, array_map(fn(string $type): string => $this->text('ITEMS_ATTRIBUTE_DATATYPE_' . strtoupper($type)), self::DATATYPES))];
	}

	// Adds ($lineId 0) or changes a line of the group's template; the template is created with the first line. A key
	// stays once set, as at the item.
	public function saveLine(int $groupId, int $lineId, array $input): array
	{
		$this->requirePermission('edit');
		return $this->transaction(function() use ($groupId, $lineId, $input) {
			$group = $this->group($groupId, true);
			$line = self::normalizeLine($input);
			$now = date('Y-m-d H:i:s');
			$templateId = (int)$this->db->fetchOne('SELECT id FROM itematrtemplate WHERE clientid = ? AND categoryid = ? FOR UPDATE', [$this->clientId(), $groupId]);
			if(!$templateId) {
				$this->db->insert('itematrtemplate', ['clientid' => $this->clientId(), 'categoryid' => $groupId, 'title' => $group['title'], 'created' => $now, 'createdby' => $this->userId()]);
				$templateId = (int)$this->db->lastInsertId();
			} else {
				$this->db->update('itematrtemplate', ['deleted' => 0], ['id = ?' => $templateId, 'clientid = ?' => $this->clientId(), 'deleted = 1']);
			}
			if($lineId > 0) {
				$current = $this->db->fetchRow('SELECT attrkey FROM itematrtemplateline WHERE id = ? AND clientid = ? AND templateid = ? AND deleted = 0 FOR UPDATE', [$lineId, $this->clientId(), $templateId]);
				if(!$current) throw new DomainException('ITEMS_TEMPLATE_LINE_NOT_FOUND');
				if($current['attrkey'] !== $line['attrkey']) throw new DomainException('ITEMS_ATTRIBUTE_KEY_FIXED');
				$this->db->update('itematrtemplateline', $line + ['modified' => $now, 'modifiedby' => $this->userId()], ['id = ?' => $lineId, 'clientid = ?' => $this->clientId()]);
			} else {
				// A removed line of the same key comes back with the new settings, as the key is unique per template.
				$removed = (int)$this->db->fetchOne('SELECT id FROM itematrtemplateline WHERE clientid = ? AND templateid = ? AND attrkey = ? AND deleted = 1 FOR UPDATE', [$this->clientId(), $templateId, $line['attrkey']]);
				try {
					if($removed) {
						$this->db->update('itematrtemplateline', $line + ['deleted' => 0, 'modified' => $now, 'modifiedby' => $this->userId()], ['id = ?' => $removed, 'clientid = ?' => $this->clientId()]);
						$lineId = $removed;
					} else {
						$this->db->insert('itematrtemplateline', $line + ['clientid' => $this->clientId(), 'templateid' => $templateId, 'created' => $now, 'createdby' => $this->userId()]);
						$lineId = (int)$this->db->lastInsertId();
					}
				} catch(Zend_Db_Exception $error) {
					for($cause = $error; $cause; $cause = $cause->getPrevious()) if(str_contains($cause->getMessage(), 'client_template_key')) throw new DomainException('ITEMS_TEMPLATE_KEY_TAKEN');
					throw $error;
				}
			}
			foreach($this->lines($templateId) as $saved) if($saved['id'] === $lineId) return $saved;
			throw new DomainException('ITEMS_TEMPLATE_LINE_NOT_FOUND');
		});
	}

	public function removeLine(int $groupId, int $lineId): void
	{
		$this->requirePermission('edit');
		$this->transaction(function() use ($groupId, $lineId) {
			$this->group($groupId, true);
			$removed = $this->db->update('itematrtemplateline', ['deleted' => 1, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()],
				['id = ?' => $lineId, 'clientid = ?' => $this->clientId(), 'deleted = 0', 'templateid IN (SELECT id FROM itematrtemplate WHERE clientid = ' . $this->clientId() . ' AND categoryid = ' . $groupId . ')']);
			if(!$removed) throw new DomainException('ITEMS_TEMPLATE_LINE_NOT_FOUND');
			return [];
		});
	}

	// What the template of the item's group expects and what the item has: per line the values of the key, missing or
	// present, and hints where a value differs (type, unit, required condition, several values). Never a change. An item
	// outside the tenant has no group, as it has no attributes for the caller.
	public function forItem(int $itemId): array
	{
		$this->requirePermission('view');
		$item = $this->db->fetchRow('SELECT id, techgroupid FROM item WHERE id = ? AND clientid = ? AND deleted = 0', [$itemId, $this->clientId()]);
		if(!$item || $item['techgroupid'] === null) return ['group' => null, 'removedGroup' => false, 'lines' => [], 'gaps' => 0];
		$group = $this->db->fetchRow("SELECT id, title FROM category WHERE id = ? AND clientid = ? AND type = 'technical' AND deleted = 0", [(int)$item['techgroupid'], $this->clientId()]);
		if(!$group) return ['group' => null, 'removedGroup' => true, 'lines' => [], 'gaps' => 0];
		$templateId = (int)$this->db->fetchOne('SELECT id FROM itematrtemplate WHERE clientid = ? AND categoryid = ? AND deleted = 0', [$this->clientId(), (int)$group['id']]);
		$values = [];
		foreach($this->db->fetchAll('SELECT a.id, a.attrkey, a.datatype, a.unitcode, a.conditionid, c.kind FROM itematr a LEFT JOIN itematrcondition c ON c.id = a.conditionid AND c.clientid = a.clientid '
			. 'WHERE a.clientid = ? AND a.parentid = ? AND a.deleted = 0 AND a.attrkey IS NOT NULL ORDER BY a.ordering, a.id', [$this->clientId(), $itemId]) as $value) {
			$values[$value['attrkey']][] = $value;
		}
		$lines = [];
		$gaps = 0;
		foreach($templateId ? $this->lines($templateId) : [] as $line) {
			$present = $values[$line['attrkey']] ?? [];
			$hints = [];
			foreach($present as $value) {
				// A value without stored type is text.
				if(($value['datatype'] ?? 'text') !== $line['datatype']) $hints['datatype'] = $this->text('ITEMS_TEMPLATE_HINT_DATATYPE');
				if($line['unitcode'] !== null && $value['unitcode'] !== null && !Items_Service_AttributeUnits::convertible($value['unitcode'], $line['unitcode'])) $hints['unit'] = $this->text('ITEMS_TEMPLATE_HINT_UNIT');
				if($line['unitcode'] !== null && $value['unitcode'] === null) $hints['unitmissing'] = $this->text('ITEMS_TEMPLATE_HINT_UNIT_MISSING');
				if($line['conditionkind'] !== null && $value['kind'] !== $line['conditionkind']) $hints['condition'] = $this->text('ITEMS_TEMPLATE_HINT_CONDITION');
			}
			if(count($present) > 1 && !$line['multivalue']) $hints['multivalue'] = $this->text('ITEMS_TEMPLATE_HINT_MULTIVALUE');
			if(!$present) $gaps++;
			$lines[] = $line + ['present' => array_map(static fn(array $value): int => (int)$value['id'], $present), 'missing' => !$present, 'hints' => array_values($hints)];
		}
		return ['group' => ['id' => (int)$group['id'], 'title' => (string)$group['title']], 'removedGroup' => false, 'lines' => $lines, 'gaps' => $gaps];
	}

	// The allowed values (code => label) of a choice attribute of the item as its group's template defines them; NULL if
	// the template defines no choice for the key. $groupId is the group an import assigns to the item in the same file
	// (0: none) instead of the stored one. No permission check: the caller is a checked write path of the item.
	public function choices(int $itemId, string $attrkey, ?int $groupId = null): ?array
	{
		$groupId ??= (int)$this->db->fetchOne('SELECT techgroupid FROM item WHERE id = ? AND clientid = ? AND deleted = 0', [$itemId, $this->clientId()]);
		if($groupId === 0) return null;
		$allowed = $this->db->fetchOne("SELECT l.allowed_json FROM category g JOIN itematrtemplate t ON t.clientid = g.clientid AND t.categoryid = g.id AND t.deleted = 0 "
			. "JOIN itematrtemplateline l ON l.clientid = t.clientid AND l.templateid = t.id AND l.deleted = 0 AND l.datatype = 'enum' AND l.attrkey = ? "
			. "WHERE g.id = ? AND g.clientid = ? AND g.type = 'technical' AND g.deleted = 0", [$attrkey, $groupId, $this->clientId()]);
		return $allowed === false || $allowed === null ? null : (array)json_decode($allowed, true);
	}

	// A checked template line, or the reason of the first fault; one check for the form and the import.
	public static function normalizeLine(array $input): array
	{
		$text = static fn(string $name): string => is_string($input[$name] ?? '') ? trim((string)($input[$name] ?? '')) : throw new DomainException('MESSAGES_INVALID_REQUEST');
		$flag = static function(string $name) use ($input): int {
			$value = $input[$name] ?? '0';
			if(!in_array($value, ['0', '1', 0, 1, true, false, ''], true)) throw new DomainException('MESSAGES_INVALID_REQUEST');
			return (int)(bool)$value;
		};
		$line = ['attrkey' => $text('attrkey'), 'settitle' => $text('settitle'), 'title' => $text('title'), 'datatype' => $text('datatype') ?: 'text', 'unitcode' => $text('unitcode') ?: null,
			'visibility' => $text('visibility') ?: 'internal', 'multivalue' => $flag('multivalue'), 'filterable' => $flag('filterable'), 'comparable' => $flag('comparable'),
			'conditionkind' => $text('conditionkind') ?: null, 'ordering' => (int)($input['ordering'] ?? 0)];
		if($line['attrkey'] === '' && $line['title'] !== '') $line['attrkey'] = (string)Items_Service_AttributeIdentity::keyFromTitle($line['title']);
		if(!preg_match(Items_Service_AttributeIdentity::KEY, $line['attrkey'])) throw new DomainException('ITEMS_ATTRIBUTE_INVALID_KEY');
		foreach(['title', 'settitle'] as $field) {
			if($line[$field] === '') throw new DomainException('ITEMS_TEMPLATE_TITLE_REQUIRED');
			if(!mb_check_encoding($line[$field], 'UTF-8') || mb_strlen($line[$field], 'UTF-8') > 255 || preg_match('/[\x00-\x1F\x7F]/u', $line[$field])) throw new DomainException('ITEMS_CONDITION_INVALID_TEXT');
		}
		if(!in_array($line['datatype'], self::DATATYPES, true)) throw new DomainException('ITEMS_ATTRIBUTE_INVALID_DATATYPE');
		if($line['unitcode'] !== null && (!Items_Service_AttributeUnits::known($line['unitcode']) || $line['datatype'] !== 'number')) throw new DomainException('ITEMS_ATTRIBUTE_INVALID_UNIT');
		if($line['datatype'] === 'number' && $line['unitcode'] === null) throw new DomainException('ITEMS_ATTRIBUTE_INVALID_UNIT_MISSING');
		if(!in_array($line['visibility'], ['public', 'documents', 'internal'], true)) throw new DomainException('ITEMS_ATTRIBUTE_INVALID_VISIBILITY');
		if($line['conditionkind'] !== null && !Items_Service_AttributeConditionKinds::known($line['conditionkind'])) throw new DomainException('ITEMS_CONDITION_INVALID_KIND');
		if(($line['filterable'] || $line['comparable']) && $line['datatype'] === 'text') throw new DomainException('ITEMS_TEMPLATE_TEXT_NOT_COMPARABLE');
		$line['allowed_json'] = $line['datatype'] === 'enum' ? self::allowed($input['allowed'] ?? null) : null;
		return $line;
	}

	// The allowed values of a choice: code => label, codes as instance keys, at most 100, each label a line of text.
	private static function allowed($allowed): string
	{
		if(!is_array($allowed) || !$allowed || count($allowed) > 100) throw new DomainException('ITEMS_TEMPLATE_INVALID_CHOICES');
		$values = [];
		foreach($allowed as $code => $label) {
			$code = (string)$code;
			if(!preg_match(Items_Service_AttributeIdentity::INSTANCE, $code) || !is_string($label) || trim($label) === '' || mb_strlen($label, 'UTF-8') > 255 || preg_match('/[\x00-\x1F\x7F]/u', $label) || !mb_check_encoding($label, 'UTF-8')) {
				throw new DomainException('ITEMS_TEMPLATE_INVALID_CHOICES');
			}
			$values[$code] = trim($label);
		}
		return json_encode((object)$values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	}

	private function lines(int $templateId): array
	{
		$rows = $this->db->fetchAll('SELECT ' . self::LINE . ' FROM itematrtemplateline WHERE clientid = ? AND templateid = ? AND deleted = 0 ORDER BY ordering, id', [$this->clientId(), $templateId]);
		return array_map(static fn(array $row): array => ['id' => (int)$row['id'], 'attrkey' => $row['attrkey'], 'settitle' => (string)$row['settitle'], 'title' => (string)$row['title'],
			'datatype' => $row['datatype'], 'allowed' => $row['allowed_json'] === null ? null : (array)json_decode($row['allowed_json'], true), 'unitcode' => $row['unitcode'], 'visibility' => $row['visibility'],
			'multivalue' => (bool)$row['multivalue'], 'filterable' => (bool)$row['filterable'], 'comparable' => (bool)$row['comparable'], 'conditionkind' => $row['conditionkind'], 'ordering' => (int)$row['ordering']], $rows);
	}

	// A technical group of the tenant that is not removed; locked for a write.
	private function group(int $groupId, bool $lock = false): array
	{
		$group = $groupId > 0 ? $this->db->fetchRow("SELECT id, title FROM category WHERE id = ? AND clientid = ? AND type = 'technical' AND deleted = 0" . ($lock ? ' FOR UPDATE' : ''), [$groupId, $this->clientId()]) : null;
		if(!$group) throw new DomainException('ITEMS_TEMPLATE_GROUP_NOT_FOUND');
		return ['id' => (int)$group['id'], 'title' => (string)$group['title']];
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
