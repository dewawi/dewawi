<?php

// Format rules of manufacturer documents (Q2a, table sourceformat): which columns of a table read from a document are which
// fields of a price list. A rule belongs to the owner tenant of the items and one of its manufacturers; it is data in the
// fixed schema of check(), never executed. A saved revision never changes: a changed rule is the next revision of its name,
// and only a revision a user marked as reviewed is used. Version 1 knows one price type only, the net list price of a
// manufacturer list (Q5 price types): never a purchase, supplier or sales price, never a gross list. Reading, saving and
// reviewing rules need the rights of the price list import.
final class Items_Service_SourceFormat
{
	public const VERSION = 1;
	public const AREAS = ['pricelist'];
	// Header texts per field and their length; a table column is the field when its header is one of them (same() rules).
	public const HEADERS = 10;
	private const LENGTH = 255;
	private const NAME = 128;
	private const KEYS = ['version', 'area', 'basis', 'currency', 'priceunit', 'columns'];

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private int $userId;

	public function __construct()
	{
		$items = new Items_Model_DbTable_Item();
		$this->db = $items->getAdapter();
		$this->clientId = $items->getClientId();
		$this->userId = (int)(((array)Zend_Registry::get('User'))['id'] ?? 0);
	}

	/**
	 * The rule in its one form (keys in order, header texts trimmed), or DomainException ITEMS_SOURCE_RULE: version 1, area
	 * pricelist, basis net, a price unit of the price list import, a currency code or none (then chosen in the preview), and
	 * columns of the price list fields, each with 1 to HEADERS header texts. listprice and an item number (sku or
	 * manufacturersku) are required; one header text may name only one field.
	 */
	public static function check(array $rule): array
	{
		$valid = !array_diff(array_keys($rule), self::KEYS) && ($rule['version'] ?? null) === self::VERSION && in_array($rule['area'] ?? null, self::AREAS, true) && ($rule['basis'] ?? null) === 'net'
			&& in_array($rule['priceunit'] ?? null, Items_Service_PriceList::UNITS, true) && (($rule['currency'] ?? null) === null || is_string($rule['currency']) && preg_match('/^[A-Z]{3}$/D', $rule['currency']))
			&& is_array($rule['columns'] ?? null) && $rule['columns'] && !array_diff(array_keys($rule['columns']), Items_Service_PriceList::FIELDS)
			&& isset($rule['columns']['listprice']) && (isset($rule['columns']['sku']) || isset($rule['columns']['manufacturersku']));
		if(!$valid) throw new DomainException('ITEMS_SOURCE_RULE');
		$columns = []; $seen = [];
		foreach(Items_Service_PriceList::FIELDS as $field) {
			if(!isset($rule['columns'][$field])) continue;
			$texts = $rule['columns'][$field];
			if(!is_array($texts) || !array_is_list($texts) || !$texts || count($texts) > self::HEADERS) throw new DomainException('ITEMS_SOURCE_RULE');
			foreach($texts as $text) {
				if(!is_string($text) || !mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $text) || ($text = trim($text)) === '' || mb_strlen($text) > self::LENGTH) throw new DomainException('ITEMS_SOURCE_RULE');
				if(isset($seen[self::same($text)])) throw new DomainException('ITEMS_SOURCE_RULE');
				$seen[self::same($text)] = true;
				$columns[$field][] = $text;
			}
		}
		return ['version' => self::VERSION, 'area' => $rule['area'], 'basis' => 'net', 'currency' => $rule['currency'] ?? null, 'priceunit' => $rule['priceunit'], 'columns' => $columns];
	}

	/** A header as it is compared: case and the spaces between words do not count. */
	public static function same(string $text): string
	{
		return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
	}

	/**
	 * Saves the rule as the next revision of its name for a manufacturer of the tenant, unreviewed; the same rule as the
	 * latest revision gives that one. Returns the id of the revision.
	 */
	public function save(int $manufacturerId, string $name, array $rule): int
	{
		$this->require();
		$name = trim($name);
		if($name === '' || mb_strlen($name) > self::NAME || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $name)) throw new DomainException('ITEMS_SOURCE_RULE_NAME');
		$json = json_encode(self::check($rule), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		$this->db->beginTransaction();
		try {
			if(!$this->db->fetchOne('SELECT id FROM manufacturer WHERE clientid = ? AND id = ? AND deleted = 0 FOR UPDATE', [$this->clientId, $manufacturerId])) throw new DomainException('ITEMS_SOURCE_MANUFACTURER');
			$latest = $this->db->fetchRow('SELECT id, revision, mapping_sha256 FROM sourceformat WHERE clientid = ? AND manufacturerid = ? AND name = ? ORDER BY revision DESC LIMIT 1 FOR UPDATE', [$this->clientId, $manufacturerId, $name]);
			if($latest && hash_equals($latest['mapping_sha256'], hash('sha256', $json))) $id = (int)$latest['id'];
			else {
				$now = $this->db->fetchOne('SELECT NOW()');
				$this->db->insert('sourceformat', ['clientid' => $this->clientId, 'manufacturerid' => $manufacturerId, 'name' => $name, 'kind' => 'table', 'revision' => $latest ? (int)$latest['revision'] + 1 : 1,
					'mapping_json' => $json, 'mapping_sha256' => hash('sha256', $json), 'created' => $now, 'createdby' => $this->userId, 'modified' => $now, 'modifiedby' => $this->userId]);
				$id = (int)$this->db->lastInsertId();
			}
			$this->db->commit();
			return $id;
		} catch(Throwable $error) {
			$this->db->rollBack();
			throw $error;
		}
	}

	/** Marks a revision as reviewed by the user: from now on it may be used. */
	public function review(int $id): void
	{
		$this->require();
		$set = $this->db->query('UPDATE sourceformat SET reviewed = NOW(), reviewedby = ?, modified = NOW(), modifiedby = ? WHERE clientid = ? AND id = ? AND deleted = 0 AND reviewed IS NULL', [$this->userId, $this->userId, $this->clientId, $id])->rowCount();
		if($set !== 1 && !$this->db->fetchOne('SELECT id FROM sourceformat WHERE clientid = ? AND id = ? AND deleted = 0 AND reviewed IS NOT NULL', [$this->clientId, $id])) throw new DomainException('ITEMS_SOURCE_RULE_NOT_FOUND');
	}

	/** Removes a revision from use; it stays as the record of what was read with it. */
	public function remove(int $id): void
	{
		$this->require();
		$set = $this->db->query('UPDATE sourceformat SET deleted = 1, modified = NOW(), modifiedby = ? WHERE clientid = ? AND id = ? AND deleted = 0', [$this->userId, $this->clientId, $id])->rowCount();
		if($set !== 1) throw new DomainException('ITEMS_SOURCE_RULE_NOT_FOUND');
	}

	/** The revisions in use of the tenant (of one manufacturer), latest first, with their rule. */
	public function rules(?int $manufacturerId = null): array
	{
		$this->require();
		$rows = $this->db->fetchAll('SELECT f.id, f.manufacturerid, m.name AS manufacturer, f.name, f.revision, f.mapping_json, f.reviewed, f.reviewedby, f.created, f.createdby FROM sourceformat f'
			.' JOIN manufacturer m ON m.clientid = f.clientid AND m.id = f.manufacturerid AND m.deleted = 0 WHERE f.clientid = ? AND f.deleted = 0'.($manufacturerId === null ? '' : ' AND f.manufacturerid = '.(int)$manufacturerId)
			.' ORDER BY m.name, f.name, f.revision DESC', [$this->clientId]);
		foreach($rows as &$row) $row['rule'] = self::check(json_decode($row['mapping_json'], true, 8, JSON_THROW_ON_ERROR));
		unset($row);
		return array_map(static function(array $row): array { unset($row['mapping_json']); return $row; }, $rows);
	}

	/**
	 * A reviewed revision in use, of a manufacturer of the tenant, for reading a document: id, manufacturerid, name, revision,
	 * sha256 and the checked rule.
	 */
	public function rule(int $id): array
	{
		$this->require();
		$row = $this->db->fetchRow('SELECT f.id, f.manufacturerid, f.name, f.revision, f.mapping_json, f.mapping_sha256 FROM sourceformat f JOIN manufacturer m ON m.clientid = f.clientid AND m.id = f.manufacturerid AND m.deleted = 0'
			." WHERE f.clientid = ? AND f.id = ? AND f.deleted = 0 AND f.kind = 'table' AND f.reviewed IS NOT NULL", [$this->clientId, $id]);
		if(!$row || !hash_equals($row['mapping_sha256'], hash('sha256', $row['mapping_json']))) throw new DomainException('ITEMS_SOURCE_RULE_NOT_FOUND');
		return ['id' => (int)$row['id'], 'manufacturerid' => (int)$row['manufacturerid'], 'name' => $row['name'], 'revision' => (int)$row['revision'], 'sha256' => $row['mapping_sha256'],
			'rule' => self::check(json_decode($row['mapping_json'], true, 8, JSON_THROW_ON_ERROR))];
	}

	private function require(): void
	{
		if(!Items_Service_PriceList::allowed()) throw new DomainException('MESSAGES_ACCESS_DENIED');
	}
}
