<?php

class Admin_Form_Menu extends DEEC_Form
{
	// Positions the website layout renders (layouts/scripts/site.phtml); other stored values stay selectable as they are.
	public const POSITIONS = ['' => 'ADMIN_MENU_POSITION_NONE', 'header' => 'ADMIN_MENU_POSITION_HEADER',
		'header-actions' => 'ADMIN_MENU_POSITION_HEADER_ACTIONS', 'footer' => 'ADMIN_MENU_POSITION_FOOTER'];

	public function __construct()
	{
		$this->addElement([
			'name' => 'id',
			'type' => 'hidden',
			'format' => ['type' => 'int'],
			'wrap' => false,
		]);

		$this->addElement([
			'name' => 'shopid',
			'type' => 'select',
			'label' => 'ADMIN_SHOP',
			'options' => [
				'0' => 'ADMIN_SHOP',
			],
			'source' => 'shop',
			'default' => '0',
			'tab' => 'settings',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'title',
			'type' => 'text',
			'label' => 'ADMIN_TITLE',
			'format' => ['type' => 'string'],
			'attribs' => [
				'size' => 12,
			],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'position',
			'type' => 'select',
			'label' => 'ADMIN_MENU_POSITION',
			'description' => 'ADMIN_MENU_POSITION_INFO',
			'options' => self::POSITIONS,
			'default' => '',
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'language',
			'type' => 'select',
			'label' => 'ADMIN_LANGUAGE',
			'options' => [],
			'source' => 'language',
			'default' => '',
			'tab' => 'settings',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'activated',
			'type' => 'checkbox',
			'label' => 'ADMIN_ACTIVATED',
			'format' => ['type' => 'int'],
			'default' => 0,
			'tab' => 'overview',
			'col' => 3,
		]);
	}
}
