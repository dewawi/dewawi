<?php

class Application_Model_DbTable_Client extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'client';

	protected $_date = null;

	protected $_user = null;

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
	}

	public function getClient()
	{
		$id = (int)$this->_user['clientid'];
		$row = $this->fetchRow('id = ' . $id);
		if (!$row) {
			throw new Exception("Could not find row $id");
		}
		return $row->toArray();
	}

	/**
	 * A selected tenant with the tenants that own its modules' data (a child tenant shares contacts and items of its parent).
	 * 'selected' keeps the selected tenant where a module's request later sets 'id' to the owner of its data.
	 */
	public static function modules(array $client): array
	{
		$client['selected'] = (int)$client['id'];
		if ($client['parentid']) $client['modules'] = ['contacts' => $client['parentid'], 'items' => $client['parentid'], 'sales' => $client['id'], 'purchases' => $client['id'],
			'processes' => $client['id'], 'statistics' => $client['id']];
		return $client;
	}

	public function getClients($parentid)
	{
		return $this->getSwitchableClients();
	}

	public function getSwitchableClients(): array
	{
		return $this->scope(true);
	}

	/**
	 * Tenants the account administers, such as home tenants it may give its users: those it may switch to except the
	 * parent of its tenant, none for an account that is no administrator (DEEC_SystemOperator::administers()).
	 */
	public function getAdministeredClients(): array
	{
		return $this->scope(false);
	}

	private function scope(bool $switching): array
	{
		// Anchor access to the persisted account, not the selected session client.
		$userDb = new Users_Model_DbTable_User();
		$user = $userDb->getActiveUserById((int)$this->_user['id']);
		if(!$user || !$switching && empty($user['admin'])) return [];

		$select = $this->select()->where('deleted = ?', 0);

		// Every tenant for the operator; others, tenant administrators included, their own tenant, its children and its parent
		// if that is a main tenant: a parent of an older, deeper hierarchy would open the data it shares from its own parent.
		if(!DEEC_SystemOperator::account($user)) {
			$clientid = (int)$user['clientid'];
			$home = $this->fetchRow($this->select()->where('id = ?', $clientid)->where('deleted = ?', 0));
			if(!$home) return [];

			$adapter = $this->getAdapter();
			$scope = [
				$adapter->quoteInto('id = ?', $clientid),
				$adapter->quoteInto('parentid = ?', $clientid),
			];
			if($switching && (int)$home->parentid > 0) $scope[] = '(' . $adapter->quoteInto('id = ?', (int)$home->parentid) . ' AND parentid = 0)';
			$select->where('(' . implode(' OR ', $scope) . ')');
		}

		$data = $this->fetchAll($select);
		$clients = array();
		foreach($data as $client) {
			$clients[$client->id] = $client->company;
		}
		return $clients;
	}
}
