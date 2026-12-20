<?php

class Admin_Model_DbTable_Client extends DEEC_Model_DbTable_Entity
{
	protected $_name = 'client';

	protected function prepareCreateData(array $data): array
	{
		if (!DEEC_SystemOperator::allowed()) {
			$data['parentid'] = (int)$this->_user['clientid'];
		} else {
			$data['parentid'] = $this->parent($data['parentid'] ?? 0);
		}

		$data['created'] = $this->_date;
		$data['createdby'] = $this->getUserId();

		return $data;
	}

	/**
	 * A changed parent is checked (parent()); an unchanged one is not, so a tenant of an older, deeper hierarchy keeps its
	 * other data editable.
	 */
	public function updateById(int $id, array $data): void
	{
		if (DEEC_SystemOperator::allowed() && array_key_exists('parentid', $data)) {
			$current = $this->getAdapter()->fetchOne('SELECT parentid FROM client WHERE id = ? FOR UPDATE', [$id]);
			if ((string)$data['parentid'] !== (string)$current) $data['parentid'] = $this->parent($data['parentid'], $id);
		}

		parent::updateById($id, $data);
	}

	protected function prepareUpdateData(array $data): array
	{
		// Only the operator places tenants in the hierarchy and switches them on or off.
		if (!DEEC_SystemOperator::allowed()) {
			unset($data['parentid'], $data['activated']);
		}

		return parent::prepareUpdateData($data);
	}

	/**
	 * Choices for the parent of tenant $id: for the operator none and every main tenant except the tenant itself, also the
	 * current parent where an older hierarchy has another one; for others only the current parent.
	 */
	public function parentOptions(int $id): array
	{
		$row = $this->getById($id);
		if (!$row) return [];
		$current = (int)$row['parentid'];
		$db = $this->getAdapter();
		$rows = DEEC_SystemOperator::allowed()
			? $db->fetchAll('SELECT id, company FROM client WHERE (parentid = 0 AND deleted = 0 AND id <> ?) OR id = ? ORDER BY company, id', [$id, $current])
			: $db->fetchAll('SELECT id, company FROM client WHERE id = ?', [$current]);
		$names = array_count_values(array_map(static fn(array $client): string => (string)$client['company'], $rows));
		$options = DEEC_SystemOperator::allowed() || !$current ? [0 => 'ADMIN_CLIENT_NO_PARENT'] : [];
		foreach ($rows as $client) $options[(int)$client['id']] = (string)$client['company'] . ($names[(string)$client['company']] > 1 ? ' (' . (int)$client['id'] . ')' : '');
		return $options;
	}

	/**
	 * Columns that tie a tenant to the selected one for an administrator who is not the operator: in its home tenant the
	 * tenant and its children, in a child tenant only that tenant. The children of a child are not administered by the
	 * account (DEEC_SystemOperator::administers()), also where an older hierarchy has them.
	 */
	public static function scopeColumns(): array
	{
		$user = Zend_Registry::get('User');
		return isset($user['homeclientid']) && (int)$user['homeclientid'] === (int)$user['clientid'] ? ['id', 'parentid'] : ['id'];
	}

	protected function getAccessWhere(): array
	{
		if (DEEC_SystemOperator::allowed()) {
			return [];
		}

		$clientId = (int)$this->_user['clientid'];
		$where = array_map(fn(string $column): string => $this->getAdapter()->quoteInto($column . ' = ?', $clientId), self::scopeColumns());

		return ['(' . implode(' OR ', $where) . ')'];
	}

	/**
	 * A valid parent for tenant $id (NULL: a new one): none (0), or an existing main tenant other than the tenant itself,
	 * and only for a tenant without children of its own, so the hierarchy keeps two levels. The locking reads in the
	 * transaction of the save make a parallel change of the same tenants wait and then see this one.
	 */
	private function parent($value, ?int $id = null): int
	{
		$parent = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
		if ($parent === 0) return 0;
		$db = $this->getAdapter();
		$row = $parent === false || $parent === $id ? false : $db->fetchRow('SELECT parentid, deleted FROM client WHERE id = ? FOR UPDATE', [$parent]);
		if (!$row || (int)$row['deleted'] !== 0 || (int)$row['parentid'] !== 0
			|| $id !== null && $db->fetchOne('SELECT 1 FROM client WHERE parentid = ? AND deleted = 0 LIMIT 1 FOR UPDATE', [$id])) {
			throw new DomainException('MESSAGES_CLIENT_PARENT_INVALID');
		}

		return $parent;
	}
}
