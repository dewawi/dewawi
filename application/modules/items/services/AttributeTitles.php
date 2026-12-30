<?php

// Titles of attributes and attribute groups in further languages (VM-187), once per tenant: an attribute by its key, a
// group by its main-language title, trimmed and compared exactly (case and inner spaces count, as the import groups the
// groups of an item by their exact title). A translation changes only the shown title; lookups by title, keys, filters
// and comparisons keep the main-language wording, and without a translation the main-language title stays. The further
// languages are those of reference conditions (Items_Service_AttributeConditions::languages()).
class Items_Service_AttributeTitles
{
	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private ?array $languages = null;

	public function __construct()
	{
		$items = new Items_Model_DbTable_Item();
		$this->db = $items->getAdapter();
		$this->clientId = (int)$items->getClientId();
	}

	// The name a group title is translated under: the title without surrounding spaces, compared exactly.
	public static function groupName(string $title): string
	{
		return trim($title);
	}

	// The translations of the given attribute keys and group titles of tenant $clientId in $language, for output:
	// ['attribute' => [key => title], 'group' => [name => title]]. Without a language, or nothing to translate, no query.
	public static function titles(int $clientId, ?string $language, array $keys, array $groups): array
	{
		$found = ['attribute' => [], 'group' => []];
		$language = $language === null ? '' : Items_Service_ItemText::locale($language);
		if(!preg_match(Items_Service_ItemText::LANGUAGE, $language)) return $found;
		foreach(self::find(Zend_Db_Table::getDefaultAdapter(), $clientId, $keys, $groups, $language) as $row) $found[$row['kind']][$row['name']] = $row['title'];
		return $found;
	}

	// The title an attribute shows: its translation by key, otherwise $main.
	public static function attribute(array $titles, ?string $key, string $main): string
	{
		return $key !== null && isset($titles['attribute'][$key]) ? $titles['attribute'][$key] : $main;
	}

	// The title a group shows: its translation by its trimmed main-language title, otherwise $main.
	public static function group(array $titles, string $main): string
	{
		return $titles['group'][self::groupName($main)] ?? $main;
	}

	// The further languages a title can be given in: [code => name], empty with the main language only.
	public function languages(): array
	{
		return $this->languages ??= (new Items_Service_AttributeConditions())->languages();
	}

	// All translations of the given keys and group titles of the tenant, for the item page: [kind => [name => [language =>
	// title]]].
	public function forNames(array $keys, array $groups): array
	{
		$found = ['attribute' => [], 'group' => []];
		if(!$this->languages()) return $found;
		foreach(self::find($this->db, $this->clientId, $keys, $groups) as $row) $found[$row['kind']][$row['name']][$row['language']] = $row['title'];
		return $found;
	}

	// Saves the title of attribute or group $id of item $itemId in $language: an attribute under its key, a group under its
	// trimmed title, for every item of the tenant; an empty value removes the translation. The caller holds the item's
	// lock. Returns the translations of that key or group title by language.
	public function save(int $itemId, string $kind, int $id, string $language, string $value): array
	{
		if(!(new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission('items', 'item', 'edit')) throw new DomainException('MESSAGES_ACCESS_DENIED');
		$language = Items_Service_ItemText::locale($language);
		if(!isset($this->languages()[$language])) throw new DomainException('ITEMS_CONDITION_INVALID_LANGUAGE');
		$value = trim($value);
		if(!mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > 255 || preg_match('/[\x00-\x1F\x7F]/u', $value)) throw new DomainException('ITEMS_ATTRIBUTE_TITLE_INVALID');
		if($kind === 'attribute') {
			$row = $this->db->fetchRow('SELECT attrkey FROM itematr WHERE id = ? AND clientid = ? AND parentid = ? AND deleted = 0', [$id, $this->clientId, $itemId]);
			if(!$row) throw new DomainException('ITEMS_ATTRIBUTE_NOT_FOUND');
			if($row['attrkey'] === null) throw new DomainException('ITEMS_ATTRIBUTE_TITLE_NO_KEY');
			$name = (string)$row['attrkey'];
		} elseif($kind === 'group') {
			$name = self::groupName((string)$this->db->fetchOne('SELECT title FROM itematrset WHERE id = ? AND clientid = ? AND parentid = ? AND deleted = 0', [$id, $this->clientId, $itemId]));
			if($name === '') throw new DomainException('ITEMS_ATTRIBUTE_GROUP_NOT_FOUND');
		} else {
			throw new DomainException('MESSAGES_INVALID_REQUEST');
		}
		$user = (int)(((array)Zend_Registry::get('User'))['id'] ?? 0);
		$this->db->beginTransaction();
		try {
			$where = ['clientid = ?' => $this->clientId, 'kind = ?' => $kind, 'name = ?' => $name, 'language = ?' => $language];
			$stored = $this->db->fetchRow('SELECT id, title FROM itematrtitletext WHERE clientid = ? AND kind = ? AND name = ? AND language = ? FOR UPDATE', array_values($where));
			if($value === '') {
				if($stored) $this->db->delete('itematrtitletext', ['id = ?' => (int)$stored['id'], 'clientid = ?' => $this->clientId]);
			} elseif(!$stored) {
				$this->db->insert('itematrtitletext', ['clientid' => $this->clientId, 'kind' => $kind, 'name' => $name, 'language' => $language, 'title' => $value, 'created' => date('Y-m-d H:i:s'), 'createdby' => $user]);
			} elseif($stored['title'] !== $value) {
				$this->db->update('itematrtitletext', ['title' => $value, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $user], ['id = ?' => (int)$stored['id'], 'clientid = ?' => $this->clientId]);
			}
			$this->db->commit();
		} catch(Throwable $error) {
			$this->db->rollBack();
			throw $error;
		}
		return $this->forNames($kind === 'attribute' ? [$name] : [], $kind === 'group' ? [$name] : [])[$kind][$name] ?? [];
	}

	// The stored rows of the given keys and group titles of tenant $clientId, in one language or all.
	private static function find(Zend_Db_Adapter_Abstract $db, int $clientId, array $keys, array $groups, ?string $language = null): array
	{
		$names = ['attribute' => array_values(array_unique(array_filter(array_map('strval', $keys), 'strlen'))),
			'group' => array_values(array_unique(array_filter(array_map(static fn($title): string => self::groupName((string)$title), $groups), 'strlen')))];
		$parts = $bind = [];
		foreach($names as $kind => $list) {
			if(!$list) continue;
			$parts[] = '(kind = ? AND name IN (' . implode(',', array_fill(0, count($list), '?')) . '))';
			array_push($bind, $kind, ...$list);
		}
		if(!$parts) return [];
		$sql = 'SELECT kind, name, language, title FROM itematrtitletext WHERE clientid = ?' . ($language === null ? '' : ' AND language = ?') . ' AND (' . implode(' OR ', $parts) . ') ORDER BY kind, name, language';
		return $db->fetchAll($sql, array_merge([$clientId], $language === null ? [] : [$language], $bind));
	}
}
