<?php

class Admin_Model_List_Shops extends DEEC_List
{
	protected function buildColumns()
	{
		return [
			[
				'name' => 'id',
				'label' => 'ADMIN_ID',
				'type' => 'link',
				'class' => 'dw-col-id',
				'empty_hide' => true,
			],
			[
				'name' => 'title',
				'label' => 'ADMIN_SITE_TITLE',
				'type' => 'text',
				'class' => 'dw-col-title',
			],
			[
				'name' => 'url',
				'label' => 'ADMIN_SITE_URL',
				'type' => 'text',
				'class' => 'dw-col-url',
			],
			[
				'name' => 'mode',
				'label' => 'ADMIN_SITE_MODE',
				'type' => 'callback',
				'class' => 'dw-col-mode',
				'callback' => fn($shop): string => $this->escape($this->translate('ADMIN_SITE_MODE_' . self::mode($shop, fn(string $field) => $this->getFieldValue($shop, $field)))),
			],
			[
				'name' => 'activated',
				'label' => 'ADMIN_PAGE_STATUS',
				'type' => 'callback',
				'class' => 'dw-col-activated',
				'callback' => fn($shop): string => !empty($this->getFieldValue($shop, 'activated'))
					? '<span class="dw-badge dw-badge--released">' . $this->escape($this->translate('ADMIN_SITE_STATUS_ONLINE')) . '</span>'
					: '<span class="dw-badge dw-badge--default">' . $this->escape($this->translate('ADMIN_SITE_STATUS_OFFLINE')) . '</span>',
			],
			[
				'name' => 'actions',
				'label' => '',
				'type' => 'actions',
				'class' => 'dw-col-actions',
				'elements' => [
					[
						'name' => 'copy',
						'show' => function ($shop, $element, $list) {
							return $list->hasPermission('admin');
						},
					],
					[
						'name' => 'delete',
						'show' => function ($shop, $element, $list) {
							return $list->hasPermission('admin');
						},
					],
				],
			],
		];
	}

	// Operating mode of a website, as named in its overview: shop, catalogue with or without inquiries, or company website.
	public static function mode($shop, callable $value): string
	{
		if (!empty($value('checkoutenabled'))) return 'SHOP';
		if (empty($value('catalogenabled'))) return 'COMPANY';
		return !empty($value('inquiryenabled')) ? 'CATALOG_INQUIRY' : 'CATALOG';
	}
}
