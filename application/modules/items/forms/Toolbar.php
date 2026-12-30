<?php

class Items_Form_Toolbar extends DEEC_Form
{
	public function __construct()
	{
		$this->addElement([
			'name' => 'add',
			'type' => 'button',
			'label' => 'TOOLBAR_NEW',
			'toolbar' => 'actions',
			'wrap' => false,
			'attribs' => ['class' => 'add'],
		]);

		$this->addElement([
			'name' => 'edit',
			'type' => 'button',
			'label' => 'TOOLBAR_EDIT',
			'toolbar' => 'actions',
			'wrap' => false,
			'attribs' => ['class' => 'edit'],
		]);

		$this->addElement([
			'name' => 'copy',
			'type' => 'button',
			'label' => 'TOOLBAR_COPY',
			'toolbar' => 'actions',
			'wrap' => false,
			'attribs' => ['class' => 'copy'],
		]);

		$this->addElement([
			'name' => 'delete',
			'type' => 'button',
			'label' => 'TOOLBAR_DELETE',
			'toolbar' => 'actions',
			'wrap' => false,
			'attribs' => ['class' => 'delete'],
		]);

		$this->addElement([
			'name' => 'apply',
			'type' => 'button',
			'label' => 'TOOLBAR_APPLY',
			'toolbar' => 'actions',
			'wrap' => false,
			'attribs' => ['class' => 'apply'],
		]);

		$this->addElement([
			'name' => 'filter',
			'type' => 'button',
			'label' => 'TOOLBAR_FILTER',
			'toolbar' => 'actions',
			'wrap' => false,
			'attribs' => ['class' => 'filter'],
		]);

		$this->addElement([
			'name' => 'reset',
			'type' => 'button',
			'label' => 'TOOLBAR_RESET',
			'toolbar' => 'actions',
			'wrap' => false,
			'attribs' => ['class' => 'reset'],
		]);

		$this->addElement([
			'name' => 'keyword',
			'type' => 'text',
			'default' => '',
			'toolbar' => 'search',
			'wrap' => false,
			'format' => ['type' => 'string'],
			'attribs' => ['class' => 'keyword'],
		]);

		$this->addElement([
			'name' => 'clear',
			'type' => 'button',
			'toolbar' => 'search',
			'wrap' => false,
			'attribs' => [
				'class' => 'clear nolabel',
				'rel' => 'keyword',
			],
		]);

		$this->addElement([
			'name' => 'catid',
			'type' => 'select',
			'default' => 'all',
			'options' => [
				'all' => 'CATEGORIES_ALL',
			],
			'source' => 'category:item',
			'filter' => true,
			'toolbar' => 'search',
			'wrap' => false,
			'format' => ['type' => 'string'],
			'attribs' => ['class' => 'hidden-sm'],
		]);

		$this->addElement([
			'name' => 'order',
			'type' => 'radio',
			'label' => 'TOOLBAR_ORDER',
			'default' => 'modified',
			'options' => [
				'modified' => 'TOOLBAR_MODIFIED',
				'created' => 'TOOLBAR_CREATED',
				'title' => 'TOOLBAR_TITLE',
			],
			'filter' => true,
			'toolbar' => 'filters',
			'wrap' => false,
			'format' => ['type' => 'string'],
		]);

		$this->addElement([
			'name' => 'sort',
			'type' => 'radio',
			'label' => 'TOOLBAR_SORT',
			'default' => 'DESC',
			'options' => [
				'ASC' => 'TOOLBAR_ASC',
				'DESC' => 'TOOLBAR_DESC',
			],
			'filter' => true,
			'toolbar' => 'filters',
			'wrap' => false,
			'format' => ['type' => 'string'],
		]);

		$this->addElement([
			'name' => 'country',
			'type' => 'select',
			'label' => 'TOOLBAR_COUNTRY',
			'default' => '0',
			'options' => [
				'0' => 'TOOLBAR_ALL_COUNTRIES',
			],
			'source' => 'country',
			'filter' => true,
			'toolbar' => 'filters',
			'wrap' => false,
			'format' => ['type' => 'string'],
		]);

		$this->addElement([
			'name' => 'tagid',
			'type' => 'select',
			'label' => 'TOOLBAR_TAGS',
			'default' => '0',
			'options' => [
				'0' => 'TOOLBAR_ALL',
			],
			'source' => 'tag',
			'filter' => true,
			'toolbar' => 'filters',
			'wrap' => false,
			'format' => ['type' => 'int'],
		]);

		$request = class_exists('Zend_Controller_Front') ? Zend_Controller_Front::getInstance()->getRequest() : null;
		// Product filters belong to the item list and its selection, not to price rules or other lists of this toolbar.
		if (get_class($this) === self::class && (!$request || ($request->getModuleName() === 'items' && $request->getControllerName() === 'item'))) {
			$this->addElement([
				'name' => 'lifecycle',
				'type' => 'select',
				'label' => 'ITEMS_LIFECYCLE',
				'default' => 'current',
				'options' => ['current' => 'ITEMS_LIFECYCLE_CURRENT', 'all' => 'ITEMS_LIFECYCLE_ALL'] + Items_Model_DbTable_Item::lifecycles(),
				'filter' => true,
				'toolbar' => 'filters',
				'wrap' => false,
				'format' => ['type' => 'string'],
			]);

			$this->addElement([
				'name' => 'brandid',
				'type' => 'select',
				'label' => 'ITEMS_BRAND',
				'default' => '0',
				'options' => ['0' => 'ITEMS_BRANDS_ALL'],
				'source' => 'brand',
				'filter' => true,
				'toolbar' => 'filters',
				'wrap' => false,
				'format' => ['type' => 'int'],
			]);

			$this->addElement([
				'name' => 'manufacturerid',
				'type' => 'select',
				'label' => 'ITEMS_MANUFACTURER',
				'default' => '0',
				'options' => ['0' => 'ITEMS_MANUFACTURERS_ALL'],
				'source' => 'manufacturer',
				'filter' => true,
				'toolbar' => 'filters',
				'wrap' => false,
				'format' => ['type' => 'int'],
			]);

			$this->addElement([
				'name' => 'seriesid',
				'type' => 'select',
				'label' => 'ITEMS_SERIES',
				'default' => 'all',
				'options' => ['all' => 'ITEMS_SERIES_ALL'],
				'source' => 'category:series',
				'filter' => true,
				'toolbar' => 'filters',
				'wrap' => false,
				'format' => ['type' => 'string'],
			]);

			$this->addElement([
				'name' => 'techgroupid',
				'type' => 'select',
				'label' => 'ITEMS_TECHGROUP',
				'default' => 'all',
				'options' => ['all' => 'ITEMS_TECHGROUP_ALL', 'none' => 'ITEMS_TECHGROUP_NONE'],
				'source' => 'category:technical',
				'filter' => true,
				'toolbar' => 'filters',
				'wrap' => false,
				'format' => ['type' => 'string'],
			]);

			// Items with stock, for example the remaining stock of items being phased out, or below their minimum stock.
			$this->addElement([
				'name' => 'stock',
				'type' => 'select',
				'label' => 'ITEMS_STOCK_FILTER',
				'default' => '0',
				'options' => ['0' => 'ITEMS_STOCK_FILTER_ALL', 'available' => 'ITEMS_STOCK_FILTER_AVAILABLE', 'belowminimum' => 'ITEMS_STOCK_FILTER_BELOW_MINIMUM'],
				'filter' => true,
				'toolbar' => 'filters',
				'wrap' => false,
				'format' => ['type' => 'string'],
			]);

			// Data quality hints of the item list, its refresh and its CSV export, not of the item selection: all items, items
			// with any hint or with the hint of one rule, by severity.
			if (!$request || ($request->getActionName() !== 'select' && $request->getParam('context_action') !== 'select')) {
				$checks = ['0' => 'ITEMS_CHECK_NONE', Items_Service_ProductChecks::ANY => 'ITEMS_CHECK_ANY'];
				foreach (array_keys(Items_Service_ProductChecks::rules()) as $rule) $checks[$rule] = 'ITEMS_CHECK_' . $rule;
				$this->addElement([
					'name' => 'check',
					'type' => 'select',
					'label' => 'ITEMS_CHECK',
					'default' => '0',
					'options' => $checks,
					'filter' => true,
					'toolbar' => 'filters',
					'wrap' => false,
					'format' => ['type' => 'string'],
				]);
				// The items of one import or take-over, only from a link (the result of a take-over from a manufacturer document)
				// and shown as its chip; never kept for the next visit of the list.
				$this->addElement([
					'name' => 'importlog',
					'type' => 'hidden',
					'label' => 'ITEMS_IMPORTLOG',
					'default' => '',
					'filter' => true,
					'toolbar' => 'filters',
					'wrap' => false,
					'format' => ['type' => 'string'],
				]);
			}

			// Bulk change of the item list and its refreshed results, not of the item selection; its fields are shown in the
			// dialog of the list page, not in the toolbar.
			if (!$request || $request->getActionName() === 'index' || ($request->getActionName() === 'search' && $request->getParam('context_action') !== 'select')) {
				$this->addElement([
					'name' => 'bulkedit',
					'type' => 'button',
					'label' => 'ITEMS_BULK_EDIT',
					'toolbar' => 'actions',
					'wrap' => false,
					'icon' => 'edit',
					'iconFormat' => 'svg',
					'attribs' => ['class' => 'bulkedit'],
				]);
				$keep = ['' => 'ITEMS_BULK_KEEP'];
				$this->addElement(['name' => 'bulk-lifecycle', 'type' => 'select', 'label' => 'ITEMS_LIFECYCLE', 'default' => '', 'options' => $keep + Items_Model_DbTable_Item::lifecycles(), 'toolbar' => 'bulk-dialog', 'format' => ['type' => 'string']]);
				$this->addElement(['name' => 'bulk-discontinue', 'type' => 'select', 'label' => 'ITEMS_DISCONTINUE_DATE', 'default' => '', 'options' => $keep + ['set' => 'ITEMS_BULK_DATE_SET', 'clear' => 'ITEMS_BULK_DATE_CLEAR'], 'toolbar' => 'bulk-dialog', 'format' => ['type' => 'string']]);
				$this->addElement(['name' => 'bulk-discontinuedate', 'type' => 'text', 'label' => 'ITEMS_BULK_DATE', 'default' => '', 'attribs' => ['class' => 'datePicker', 'autocomplete' => 'off'], 'toolbar' => 'bulk-dialog', 'format' => ['type' => 'string']]);
				$this->addElement(['name' => 'bulk-archivepublic', 'type' => 'select', 'label' => 'ITEMS_ARCHIVE_PUBLIC', 'default' => '', 'options' => $keep + ['1' => 'ITEMS_BULK_ARCHIVE_ON', '0' => 'ITEMS_BULK_ARCHIVE_OFF'], 'toolbar' => 'bulk-dialog', 'format' => ['type' => 'string']]);
				$this->addElement(['name' => 'bulk-brandid', 'type' => 'select', 'label' => 'ITEMS_BRAND', 'default' => '', 'options' => $keep + ['0' => 'ITEMS_NONE'], 'source' => 'brand', 'toolbar' => 'bulk-dialog', 'format' => ['type' => 'string']]);
				$this->addElement(['name' => 'bulk-seriesid', 'type' => 'select', 'label' => 'ITEMS_SERIES', 'default' => '', 'options' => $keep + ['0' => 'ITEMS_NONE'], 'source' => 'category:series', 'toolbar' => 'bulk-dialog', 'format' => ['type' => 'string']]);
				$this->addElement(['name' => 'bulk-techgroupid', 'type' => 'select', 'label' => 'ITEMS_TECHGROUP', 'default' => '', 'options' => $keep + ['0' => 'ITEMS_NONE'], 'source' => 'category:technical', 'toolbar' => 'bulk-dialog', 'format' => ['type' => 'string']]);
				foreach(['purchaseenabled' => 'ITEMS_BULK_PURCHASE_ENABLED', 'salesenabled' => 'ITEMS_BULK_SALES_ENABLED'] as $name => $label) {
					$this->addElement(['name' => 'bulk-'.$name, 'type' => 'select', 'label' => $label, 'default' => '', 'options' => $keep + ['allow' => 'ITEMS_TRADE_ALLOWED', '0' => 'ITEMS_TRADE_BLOCKED'], 'toolbar' => 'bulk-dialog', 'format' => ['type' => 'string']]);
				}
				// Product data export of the selection or of all matches; profile and format are chosen in its dialog.
				$this->addElement([
					'name' => 'productexport',
					'type' => 'button',
					'label' => 'ITEMS_EXPORT_BUTTON',
					'toolbar' => 'actions',
					'wrap' => false,
					'icon' => 'export',
					'iconFormat' => 'svg',
					'attribs' => ['class' => 'productexport'],
				]);
			}
		}

		if ($request && $request->getModuleName() === 'items' && in_array($request->getControllerName(), ['item', 'pricerule'], true) && get_class($this) === self::class && in_array($request->getActionName(), ['index', 'search', 'select', 'edit', 'view'], true)) {
			foreach (['add' => 'add', 'edit' => 'edit', 'copy' => 'copy', 'delete' => 'delete', 'filter' => 'filter', 'reset' => 'reset'] as $name => $icon) {
				$this->setElementData($name, ['icon' => $icon, 'iconFormat' => 'svg']);
			}
			$this->setElementData('clear', ['label' => 'CLEAR', 'icon' => 'clear', 'iconFormat' => 'svg', 'iconOnly' => true]);
			$this->useStandardButtonIcons(['apply']);
			if ($request->getControllerName() === 'item' && ($request->getActionName() === 'select' || ($request->getActionName() === 'search' && $request->getParam('context_action') === 'select'))) {
				$this->setElementData('apply', ['icon' => 'apply', 'iconFormat' => 'svg']);
			}
		}
	}
}
