<?php

class Admin_Model_Entity_Brand
{
	public static function listConfig(): array
	{
		return [
			'tableClass' => 'Admin_Model_DbTable_Brand',
			'alias' => 'b',
			'search' => ['name'],
			'orders' => ['id', 'name', 'created', 'modified'],
		];
	}
}
