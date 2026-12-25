<?php

class Items_Model_List_Stocks extends DEEC_List
{
	protected function buildColumns()
	{
		$columns = [
			[
				'name' => 'sku',
				'label' => 'ITEMS_SKU',
				'type' => 'text',
				'class' => 'dw-col-sku',
			],
			[
				'name' => 'itemtitle',
				'label' => 'ITEMS_TITLE',
				'type' => 'text',
				'class' => 'dw-col-title',
			],
			[
				'name' => 'warehousecode',
				'label' => 'ITEMS_WAREHOUSE_CODE',
				'type' => 'text',
			],
			[
				'name' => 'warehousetitle',
				'label' => 'ITEMS_WAREHOUSE',
				'type' => 'text',
			],
			[
				'name' => 'quantity',
				'label' => 'ITEMS_STOCK_QUANTITY',
				'type' => 'number',
			],
			[
				'name' => 'reserved',
				'label' => 'ITEMS_STOCK_RESERVED',
				'type' => 'number',
			],
			[
				'name' => 'available',
				'label' => 'ITEMS_STOCK_AVAILABLE',
				'type' => 'number',
			],
			[
				'name' => 'incoming',
				'label' => 'ITEMS_STOCK_INCOMING',
				'type' => 'number',
			],
			[
				'name' => 'forecastavailable',
				'label' => 'ITEMS_STOCK_FORECAST_AVAILABLE',
				'type' => 'number',
			],
			[
				'name' => 'cost',
				'label' => 'ITEMS_COST',
				'type' => 'currency',
			],
			[
				'name' => 'stockvalue',
				'label' => 'ITEMS_STOCK_VALUE',
				'type' => 'currency',
				'summary' => 'sum',
			],
		];
		if(DEEC_Permission::purchasePrices('view')) return $columns;
		return array_values(array_filter($columns, static fn($column) => !in_array($column['name'], Items_Model_Entity_Stock::PURCHASE_FIELDS, true)));
	}
}
