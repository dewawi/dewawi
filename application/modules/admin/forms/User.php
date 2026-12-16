<?php

class Admin_Form_User extends DEEC_Form
{
	public function __construct()
	{
		$this->addElement([
			'name' => 'id',
			'type' => 'hidden',
			'format' => ['type' => 'int'],
			'wrap' => false,
		]);

		$this->addElement([
			'name' => 'username',
			'type' => 'text',
			'label' => 'ADMIN_USER_NAME',
			'format' => ['type' => 'string'],
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'password',
			'type' => 'password',
			'label' => 'ADMIN_PASSWORD',
			'format' => ['type' => 'string'],
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'name',
			'type' => 'text',
			'label' => 'ADMIN_NAME',
			'format' => ['type' => 'string'],
		]);

		$this->addElement([
			'name' => 'position',
			'type' => 'text',
			'label' => 'ADMIN_POSITION',
			'format' => ['type' => 'string'],
		]);

		$this->addElement([
			'name' => 'email',
			'type' => 'text',
			'label' => 'ADMIN_EMAIL',
			'format' => ['type' => 'string'],
			'col' => 12,
		]);

		$this->addElement([
			'name' => 'phone',
			'type' => 'text',
			'label' => 'ADMIN_PHONE',
			'format' => ['type' => 'string'],
		]);

		$this->addElement([
			'name' => 'mobile',
			'type' => 'text',
			'label' => 'ADMIN_MOBILE',
			'format' => ['type' => 'string'],
		]);

		// The tenants come from Admin_UserController::getEditForm(); a change moves the account (Admin_Model_DbTable_User).
		$this->addElement([
			'name' => 'clientid',
			'type' => 'select',
			'label' => 'ADMIN_USER_CLIENT',
			'description' => 'ADMIN_USER_CLIENT_HELP',
			'format' => ['type' => 'int'],
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'activated',
			'type' => 'checkbox',
			'label' => 'ADMIN_ACTIVATED',
			'format' => ['type' => 'int'],
			'col' => 12,
		]);
	}
}
