<?php

class Admin_BrandController extends DEEC_Controller_AdminAction
{
	protected function buildIndexView(): void
	{
		$this->buildListView([
			'viewKey' => 'brands',
			'list' => 'Admin_Model_List_Brands',
			'entity' => Admin_Model_Entity_Brand::listConfig(),
		]);
	}

	protected function getCreateData(): array
	{
		return [
			'name' => $this->view->translate('ADMIN_NEW_BRAND'),
		];
	}
}
