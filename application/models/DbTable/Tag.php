<?php

class Application_Model_DbTable_Tag extends DEEC_Model_DbTable_Entity
{
	protected $_name = 'tag';

	public static function internalController(string $module): string
	{
		if (!in_array($module, ['contacts', 'items'], true)) throw new DomainException('MESSAGES_TAG_CONTEXT_INVALID');
		return $module === 'contacts' ? 'contact' : 'item';
	}

	public static function isInternal(array $row): bool
	{
		return in_array([$row['module'] ?? '', $row['controller'] ?? ''], [['contacts', 'contact'], ['items', 'item']], true)
			&& (int)($row['shopid'] ?? 0) === 0;
	}

	public static function normalizeName(string $title): string
	{
		if (!extension_loaded('intl') || !extension_loaded('mbstring')) throw new RuntimeException('Internal tags require intl and mbstring');
		if (!mb_check_encoding($title, 'UTF-8')) throw new DomainException('MESSAGES_TAG_NAME_INVALID');
		$title = Normalizer::normalize($title, Normalizer::FORM_C);
		$title = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $title);
		// The existing utf8/utf8mb3 VARCHAR(255) must never truncate or replace input.
		if ($title === '' || mb_strlen($title, 'UTF-8') > 255 || preg_match('/[\p{C}\x{10000}-\x{10FFFF}]/u', $title)) throw new DomainException('MESSAGES_TAG_NAME_INVALID');
		// Default-ignorable letter fillers and Braille blank cannot form a visible name.
		foreach (mb_str_split($title, 1, 'UTF-8') as $character) {
			if ($character !== "\u{2800}" && preg_match('/[\p{L}\p{N}\p{P}\p{S}]/u', $character)
				&& !IntlChar::hasBinaryProperty(IntlChar::ord($character), IntlChar::PROPERTY_DEFAULT_IGNORABLE_CODE_POINT)) return $title;
		}
		throw new DomainException('MESSAGES_TAG_NAME_INVALID');
	}

	public static function nameKey(string $title): string
	{
		return Normalizer::normalize(mb_convert_case(self::normalizeName($title), MB_CASE_FOLD, 'UTF-8'), Normalizer::FORM_C);
	}

	public function lockCatalog(string $module): void
	{
		self::internalController($module);
		$db = $this->getAdapter();
		if (!$db->getConnection()->inTransaction()) throw new LogicException('Tag catalog lock requires a transaction');
		// One existing owner row serializes both internal catalogs until commit/rollback.
		if (!$db->fetchOne('SELECT id FROM client WHERE id = ? AND deleted = 0 FOR UPDATE', [$this->getClientId()])) {
			throw new DomainException('MESSAGES_TAG_CONTEXT_INVALID');
		}
	}

	public function transaction(string $module, callable $operation)
	{
		$db = $this->getAdapter();
		$own = !$db->getConnection()->inTransaction();
		if ($own) $db->beginTransaction();
		try {
			$this->lockCatalog($module);
			$result = $operation();
			if ($own) $db->commit();
			return $result;
		} catch (Throwable $error) {
			if ($own) $db->rollBack();
			throw $error;
		}
	}

	public function getCatalog(string $module, string $query = '', bool $forUpdate = false): array
	{
		$controller = self::internalController($module);
		$queryKey = $query === '' ? '' : self::nameKey($query);
		if ($forUpdate) $this->lockCatalog($module);
		$select = $this->select()->where('clientid = ?', $this->getClientId())->where('module = ?', $module)
			->where('controller = ?', $controller)->where('shopid = ?', 0)->where('deleted = ?', 0)->order('id ASC')->forUpdate($forUpdate);
		$out = [];
		foreach ($this->fetchAll($select) as $row) {
			try { $key = self::nameKey((string)$row['title']); }
			catch (DomainException $error) { continue; }
			if ($queryKey !== '' && mb_strpos($key, $queryKey, 0, 'UTF-8') === false) continue;
			$out[(int)$row['id']] = (string)$row['title'];
		}
		return $out;
	}

	public function selectInternal(int $id, string $module, bool $forUpdate = false): array
	{
		$controller = self::internalController($module);
		$row = $forUpdate ? $this->getByIdForUpdate($id) : $this->getById($id);
		if (!$row || $row['module'] !== $module || $row['controller'] !== $controller || (int)$row['shopid'] !== 0) {
			throw new DomainException('MESSAGES_TAG_INVALID');
		}
		self::normalizeName((string)$row['title']);
		return $row;
	}

	public function createConfirmed(string $title, string $module): int
	{
		$title = self::normalizeName($title);
		if ((int)(Zend_Registry::get('User')['clientid'] ?? 0) !== $this->getClientId()) {
			throw new DomainException('MESSAGES_TAG_CREATE_SHARED_DENIED');
		}
		return $this->transaction($module, function() use ($title, $module): int {
			$matches = [];
			$key = self::nameKey($title);
			foreach ($this->getCatalog($module, '', true) as $id => $existing) {
				if (self::nameKey($existing) === $key) $matches[] = $id;
			}
			if (count($matches) > 1) throw new DomainException('MESSAGES_TAG_NAME_CONFLICT');
			if ($matches) return $matches[0];
			return parent::create(['shopid' => 0, 'title' => $title, 'module' => $module, 'controller' => self::internalController($module)]);
		});
	}

	public function findOrCreate(string $title, string $module, string $controller): int
	{
		throw new DomainException('MESSAGES_TAG_CONFIRM_REQUIRED');
	}

	public function addTag($data)
	{
		if (self::isInternal($data)) throw new DomainException('MESSAGES_TAG_CONFIRM_REQUIRED');
		return parent::create($data);
	}

	public function getTags($module, $controller, ?int $shopId = null)
	{
		if (self::isInternal(['module' => $module, 'controller' => $controller, 'shopid' => $shopId ?? 0])) return $this->getCatalog($module);
		$where = [$this->getAdapter()->quoteInto('module = ?', $module), $this->getAdapter()->quoteInto('controller = ?', $controller),
			$this->getAdapter()->quoteInto('clientid = ?', $this->getClientId()), $this->getAdapter()->quoteInto('deleted = ?', 0)];
		if ($shopId !== null) $where[] = $this->getAdapter()->quoteInto('shopid = ?', $shopId);
		$out = [];
		foreach ($this->fetchAll($where) as $row) $out[$row['id']] = $row['title'];
		return $out;
	}

	public function getSelectOptions(string $module = '', string $controller = ''): array
	{
		$request = Zend_Controller_Front::getInstance()->getRequest();
		return $this->getTags($module ?: $request->getModuleName(), $controller ?: $request->getControllerName());
	}
}
