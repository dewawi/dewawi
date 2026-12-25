<?php

class Items_Form_ToolbarStock extends Items_Form_Toolbar
{
	public function setHistoricalMode(): void
	{
		unset($this->elements['availabilitydate'], $this->elements['availabilitystatus']);
	}

	public function __construct()
	{
		parent::__construct();
		$listActions = array_intersect_key(
			$this->elements,
			array_flip(['filter', 'reset'])
		);

		foreach(['add', 'edit', 'copy', 'delete', 'apply', 'filter', 'reset', 'country', 'tagid'] as $name) {
			unset($this->elements[$name]);
		}

		$this->addElement([
			'name' => 'ledger',
			'type' => 'button',
			'label' => 'ITEMS_STOCK_ACTION_LEDGER',
			'toolbar' => 'actions',
			'wrap' => false,
			'attribs' => [
				'class' => 'add',
				'data-action' => 'add',
				'data-route-module' => 'items',
				'data-route-controller' => 'ledger',
			],
		]);

		$this->addElement([
			'name' => 'incoming',
			'type' => 'button',
			'label' => 'ITEMS_PLANNING_NEW_INCOMING',
			'toolbar' => 'actions',
			'wrap' => false,
			'attribs' => [
				'class' => 'add',
				'data-action' => 'add',
				'data-route-module' => 'items',
				'data-route-controller' => 'stockplanning',
				'data-route-type' => 'incoming',
			],
		]);

		$this->addElement([
			'name' => 'reservation',
			'type' => 'button',
			'label' => 'ITEMS_PLANNING_NEW_RESERVATION',
			'toolbar' => 'actions',
			'wrap' => false,
			'attribs' => [
				'class' => 'add',
				'data-action' => 'add',
				'data-route-module' => 'items',
				'data-route-controller' => 'stockplanning',
				'data-route-type' => 'reservation',
			],
		]);

		$this->addElement([
			'name' => 'stocktake',
			'type' => 'button',
			'label' => 'ITEMS_STOCKTAKE',
			'toolbar' => 'actions',
			'wrap' => false,
			'attribs' => [
				'class' => 'add',
				'data-action' => 'add',
				'data-route-module' => 'items',
				'data-route-controller' => 'ledger',
				'data-route-reason' => 'inventory',
			],
		]);

		$this->addElement([
			'name' => 'planning',
			'type' => 'button',
			'label' => 'ITEMS_MOVEMENTS',
			'toolbar' => 'actions',
			'wrap' => false,
			'attribs' => [
				'class' => 'view',
				'data-action' => 'index',
				'data-route-module' => 'items',
				'data-route-controller' => 'ledger',
			],
		]);

		foreach($listActions as $name => $element) {
			$this->elements[$name] = $element;
		}

		$this->addElement([
			'name' => 'manufacturerid',
			'type' => 'select',
			'label' => 'ITEMS_MANUFACTURER',
			'default' => '0',
			'options' => [
				'0' => 'ITEMS_MANUFACTURERS_ALL',
			],
			'source' => 'manufacturer',
			'filter' => true,
			'toolbar' => 'filters',
			'wrap' => false,
			'format' => ['type' => 'int'],
		]);

		$this->addElement([
			'name' => 'stockstatus',
			'type' => 'select',
			'label' => 'ITEMS_STOCK_STATUS',
			'default' => 'all',
			'options' => [
				'all' => 'ITEMS_STOCK_STATUS_ALL',
				'positive' => 'ITEMS_STOCK_STATUS_POSITIVE',
				'zero' => 'ITEMS_STOCK_STATUS_ZERO',
				'negative' => 'ITEMS_STOCK_STATUS_NEGATIVE',
			],
			'filter' => true,
			'toolbar' => 'filters',
			'wrap' => false,
			'format' => ['type' => 'string'],
		]);

		$this->addElement([
			'name' => 'stockdate',
			'type' => 'text',
			'label' => 'ITEMS_STOCK_DATE',
			'default' => '',
			'filter' => true,
			'toolbar' => 'filters',
			'wrap' => false,
			'format' => [
				'type' => 'date',
				'pattern' => 'Y-m-d',
			],
			'attribs' => [
				'class' => 'datePicker',
			],
		]);

		$this->addElement([
			'name' => 'availabilitydate',
			'type' => 'text',
			'label' => 'ITEMS_STOCK_AVAILABILITY_DATE',
			'default' => date('Y-m-d'),
			'filter' => true,
			'toolbar' => 'filters',
			'wrap' => false,
			'format' => ['type' => 'date', 'pattern' => 'Y-m-d'],
			'attribs' => ['class' => 'datePicker'],
		]);

		$this->addElement([
			'name' => 'availabilitystatus',
			'type' => 'select',
			'label' => 'ITEMS_STOCK_AVAILABILITY_STATUS',
			'default' => 'all',
			'options' => [
				'all' => 'ITEMS_STOCK_STATUS_ALL',
				'positive' => 'ITEMS_STOCK_STATUS_POSITIVE',
				'zero' => 'ITEMS_STOCK_STATUS_ZERO',
				'negative' => 'ITEMS_STOCK_STATUS_NEGATIVE',
			],
			'filter' => true,
			'toolbar' => 'filters',
			'wrap' => false,
			'format' => ['type' => 'string'],
		]);

		$this->addElement([
			'name' => 'warehouseid',
			'type' => 'select',
			'label' => 'ITEMS_WAREHOUSE',
			'default' => '0',
			'options' => [
				'0' => 'TOOLBAR_ALL',
			],
			'source' => 'warehouse',
			'filter' => true,
			'toolbar' => 'filters',
			'wrap' => false,
			'format' => ['type' => 'int'],
		]);

		$this->addElement([
			'name' => 'order',
			'type' => 'radio',
			'label' => 'TOOLBAR_ORDER',
			'default' => 'modified',
			'options' => array_diff_key([
			    'modified' => 'TOOLBAR_MODIFIED',
			    'sku' => 'ITEMS_SKU',
			    'itemtitle' => 'ITEMS_TITLE',
			    'warehousecode' => 'ITEMS_WAREHOUSE_CODE',
			    'warehousetitle' => 'ITEMS_WAREHOUSE',
			    'quantity' => 'ITEMS_STOCK_QUANTITY',
			    'reserved' => 'ITEMS_STOCK_RESERVED',
			    'available' => 'ITEMS_STOCK_AVAILABLE',
			    'incoming' => 'ITEMS_STOCK_INCOMING',
			    'forecastavailable' => 'ITEMS_STOCK_FORECAST_AVAILABLE',
			    'cost' => 'ITEMS_COST',
			    'stockvalue' => 'ITEMS_STOCK_VALUE',
			], DEEC_Permission::purchasePrices('view') ? [] : array_flip(Items_Model_Entity_Stock::PURCHASE_FIELDS)),
			'filter' => true,
			'toolbar' => 'filters',
			'wrap' => false,
			'format' => ['type' => 'string'],
		]);

		$request = class_exists('Zend_Controller_Front') ? Zend_Controller_Front::getInstance()->getRequest() : null;
		if ($request && get_class($this) === self::class && $request->getModuleName() === 'items' && $request->getControllerName() === 'stock'
			&& ($request->getActionName() === 'index' || ($request->getActionName() === 'search' && $request->getParam('context_action', 'index') === 'index'))) {
			foreach (['ledger' => 'add', 'incoming' => 'add', 'reservation' => 'add', 'stocktake' => 'add', 'planning' => 'view'] as $name => $icon) {
				$this->setElementData($name, ['icon' => $icon, 'iconFormat' => 'svg']);
			}
			$this->useStandardButtonIcons();
		}
	}
}
