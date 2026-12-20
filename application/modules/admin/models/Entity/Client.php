<?php

class Admin_Model_Entity_Client
{
	public static function listConfig(): array
	{
		$user = Zend_Registry::get('User');
		$operator = DEEC_SystemOperator::allowed();

		return [
			'tableClass' => 'Admin_Model_DbTable_Client',
			'alias' => 'c',

			// The tenants the model gives this account (Admin_Model_DbTable_Client::scopeColumns()).
			'clientFilter' => !$operator,
			'clientColumns' => $operator ? ['id', 'parentid'] : Admin_Model_DbTable_Client::scopeColumns(),
			'clientId' => (int)$user['clientid'],

			'search' => [
				'id',
				'parentid',
				'company',
				'address',
				'postcode',
				'city',
				'country',
				'email',
				'website',
			],

			'orders' => [
				'id',
				'parentid',
				'company',
				'postcode',
				'city',
				'country',
				'email',
				'website',
				'activated',
				'created',
				'modified',
			],
		];
	}
}
