<?php

class Items_Model_List_Items extends DEEC_List
{
	protected function buildColumns()
	{
		return [
			[
				'name' => 'id',
				'label' => 'ITEMS_ID',
				'type' => 'link',
				'class' => 'dw-col-id',
			],
			[
				'name' => 'sku',
				'label' => 'ITEMS_SKU',
				'type' => 'callback',
				'callback' => [$this, 'renderSku'],
				'export_callback' => static fn($item, array $column, DEEC_List $list) => $list->getDisplayValue($item, $column),
				'url' => ['action' => 'edit', 'id_field' => 'id'],
				'class' => 'dw-col-sku',
			],
			[
				'name' => 'title',
				'label' => 'ITEMS_TITLE',
				'type' => 'callback',
				'callback' => [$this, 'renderTitle'],
				'export_callback' => static fn($item, array $column, DEEC_List $list) => $list->getDisplayValue($item, $column),
				'class' => 'dw-col-title',
			],
			[
				'name' => 'manufacturer',
				'label' => 'ITEMS_MANUFACTURER',
				'type' => 'callback',
				'callback' => [$this, 'renderManufacturer'],
				'export' => false,
			],
			[
				'name' => 'category',
				'label' => 'ITEMS_CATEGORY',
				'type' => 'callback',
				'callback' => [$this, 'renderCategory'],
			],
			[
				'name' => 'price',
				'label' => 'ITEMS_PRICE',
				'type' => 'currency',
			],
			[
				'name' => 'tags',
				'label' => 'ITEMS_TAGS',
				'type' => 'callback',
				'callback' => [$this, 'renderTags'],
			],
			[
				'name' => 'pin',
				'label' => '',
				'type' => 'pin',
			],
			[
				'name' => 'actions',
				'label' => '',
				'type' => 'actions',
				'elements' => [
					[
						'name' => 'apply',
						'show' => function ($item, $element, $list) {
							return $list->getContext('action') === 'select';
						},
					],
					[
						'name' => 'view',
						'show' => function ($item, $element, $list) {
							return $list->getContext('action') !== 'select';
						},
					],
					[
						'name' => 'edit',
						'show' => function ($item, $element, $list) {
							return $list->getContext('action') !== 'select';
						},
					],
					[
						'name' => 'copy',
						'show' => function ($item, $element, $list) {
							return $list->getContext('action') !== 'select';
						},
					],
					[
						'name' => 'delete',
						'show' => function ($item, $element, $list) {
							return $list->getContext('action') !== 'select';
						},
					],
				],
			],
		];
	}

	// The CSV keeps its columns: the currency follows the bare price there, while on screen the price cell names it.
	public function writeCsv($stream): void
	{
		$columns = $this->getColumns();
		$export = [];
		foreach ($columns as $column) {
			$export[] = $column;
			if ($column['name'] === 'price') $export[] = ['name' => 'currency', 'label' => 'ITEMS_CURRENCY', 'type' => 'text'];
		}
		$this->setColumns($export);
		try {
			parent::writeCsv($stream);
		} finally {
			$this->setColumns($columns);
		}
	}

	// The price cell names the currency, as the list has no currency column: Zend knows no symbol for some currencies of
	// the locale (CHF in de_DE, for example), so their code stands in for it, apart from the amount ("CHF 768.00" in en_US).
	// The format is set on a copy, so that no row or later output takes over the currency of another row.
	public function renderCurrencyValue($value, string $currencyCode = ''): string
	{
		$currency = clone Zend_Controller_Action_HelperBroker::getStaticHelper('Currency')->getCurrency();
		if ($currencyCode === '') return $this->escape($currency->toCurrency($value));
		$symbol = $currency->getSymbol($currencyCode, $currency->getLocale()) ?? $currencyCode;
		$currency->setFormat(['currency' => $currencyCode, 'symbol' => $symbol, 'display' => Zend_Currency::USE_SYMBOL]);
		$text = $currency->toCurrency($value);
		if ($symbol === $currencyCode) $text = preg_replace('/' . preg_quote($currencyCode, '/') . '(?=[-\d])/u', $currencyCode . "\u{00A0}", $text);
		return $this->escape($text);
	}

	// The item number links to the item; the manufacturer's number follows muted below it.
	public function renderSku($item, array $column): string
	{
		$number = trim((string)$this->getFieldValue($item, 'manufacturersku'));
		return $this->renderLinkCell($item, $column) . ($number === '' ? '' : '<span class="dw-item-list__sub">' . $this->escape($number) . '</span>');
	}

	// The manufacturer, below it muted the brand (only when it differs from the manufacturer) and the series; without a
	// manufacturer, brand and series are the line itself.
	public function renderManufacturer($item): string
	{
		$name = fn(string $option, string $field): string => trim((string)(((array)$this->getOption($option, []))[(int)$this->getFieldValue($item, $field)] ?? ''));
		$manufacturer = $name('manufacturerNames', 'manufacturerid');
		$brand = $name('brandNames', 'brandid');
		$series = trim((string)(((array)$this->getOption('seriesEntities', []))[(int)$this->getFieldValue($item, 'seriesid')]['title'] ?? ''));
		if (mb_strtolower($brand) === mb_strtolower($manufacturer)) $brand = '';
		$details = implode(' · ', array_filter([$brand, $series], 'strlen'));
		if ($manufacturer === '' || $details === '') return $this->escape($manufacturer . $details);
		return $this->escape($manufacturer) . '<span class="dw-item-list__sub">' . $this->escape($details) . '</span>';
	}

	public function renderCategory($item): string
	{
		$categories = (array)$this->getOption('categoryEntities', []);
		$categoryId = (int)$this->getFieldValue($item, 'catid');

		if (
			$categoryId < 1
			|| empty($categories[$categoryId])
		) {
			return '';
		}

		return $this->escape(
			$categories[$categoryId]['breadcrumb'] ?? ''
		);
	}

	// The title links to the item; a status other than active follows as a badge instead of a mostly empty column,
	// so that the usual range stays easy to read and rows stay compact.
	public function renderTitle($item, array $column): string
	{
		$lifecycle = (string)$this->getFieldValue($item, 'lifecycle');
		$link = $this->renderLinkCell($item, $column);
		$variant = Items_Model_DbTable_Item::lifecycleVariant($lifecycle);
		if ($variant !== null) $link .= ' <span class="dw-badge dw-badge--' . $variant . '">' . $this->escape($this->translate(Items_Model_DbTable_Item::lifecycles()[$lifecycle])) . '</span>';
		return $link . $this->renderCheckReasons($item);
	}

	// With the check filter set, the first reason of a row follows the title, the reason of the chosen rule first; further
	// reasons are counted and named in the tooltip and for screen readers. A reason on attribute values leads to the part
	// of the attributes tab that shows it.
	public function renderCheckReasons($item): string
	{
		$flags = (array)$this->getOption('checkFlags', []);
		$id = (int)$this->getFieldValue($item, 'id');
		if (empty($flags[$id])) return '';
		$rules = array_values(array_intersect(array_keys(Items_Service_ProductChecks::RULES), $flags[$id]));
		$active = (string)$this->getOption('checkActive', '');
		if (in_array($active, $rules, true)) $rules = array_values(array_unique(array_merge([$active], $rules)));
		if (!$rules) return '';
		$reasons = array_map(fn(string $rule): string => $this->checkReason($item, $rule, $flags[$id]), $rules);
		$more = array_slice($reasons, 1);
		$first = $this->escape($reasons[0]);
		$target = Items_Service_ProductChecks::ATTRIBUTE_TARGETS[$rules[0]] ?? null;
		if ($target !== null && $this->getContext('action') !== 'select') {
			$first = '<a href="' . $this->escapeAttr($this->buildUrl($item, ['action' => 'edit']) . '?attributes=' . $target . '#tabattributes') . '">' . $first . '</a>';
		}
		$html = '<span class="dw-item-check">' . $first;
		if ($more) $html .= ' <span class="dw-item-check__more" title="' . $this->escapeAttr(implode(' · ', $more)) . '">+' . count($more)
			. '<span class="dw-item-check__rest">: ' . $this->escape(implode(' · ', $more)) . '</span></span>';
		return $html . '</span>';
	}

	private function checkReason($item, string $rule, array $flags): string
	{
		$value = fn(string $field) => $this->getFieldValue($item, $field);
		$amount = fn(string $field): string => $this->renderCurrencyValue($value($field), (string)$value('currency'));
		switch ($rule) {
			case 'S2':
				$numbers = [];
				if (in_array('S2g', $flags, true)) $numbers[] = $this->translate('ITEMS_CHECK_REASON_GTIN', [(string)$value('gtin')]);
				if (in_array('S2m', $flags, true)) $numbers[] = $this->translate('ITEMS_CHECK_REASON_MANUFACTURERGTIN', [(string)$value('manufacturergtin')]);
				return $this->translate('ITEMS_CHECK_REASON_S2', [implode(', ', $numbers)]);
			case 'S3':
				$numbers = [];
				if (in_array('S3g', $flags, true)) $numbers[] = $this->translate('ITEMS_CHECK_REASON_GTIN', [(string)$value('gtin')]);
				if (in_array('S3m', $flags, true)) $numbers[] = $this->translate('ITEMS_CHECK_REASON_MANUFACTURERSKU', [(string)$value('manufacturersku')]);
				return $this->translate('ITEMS_CHECK_REASON_S3', [implode(', ', $numbers)]);
			case 'S6':
				return $this->translate('ITEMS_CHECK_REASON_S6', [date('d.m.Y', strtotime((string)$value('discontinuedate')))]);
			case 'P2':
				$missing = array_map(fn(string $field): string => $this->translate('ITEMS_CHECK_' . strtoupper($field)), array_filter(['length', 'width', 'height'], static fn(string $field): bool => $value($field) === null));
				return $this->translate('ITEMS_CHECK_REASON_P2', [implode(', ', $missing)]);
			case 'R2':
				return $this->getOption('checkAmounts', false) ? $this->translate('ITEMS_CHECK_REASON_R2', [$amount('price'), $amount('cost')]) : $this->translate('ITEMS_CHECK_R2');
			case 'R3':
				return $this->translate('ITEMS_CHECK_REASON_R3', [$amount('specialprice'), $amount('price')]);
			case 'R5':
				return $this->translate('ITEMS_CHECK_REASON_R5', [date('d.m.Y', strtotime((string)$value('specialpricefrom'))), date('d.m.Y', strtotime((string)$value('specialpriceuntil')))]);
		}
		return $this->translate('ITEMS_CHECK_' . $rule);
	}

	public function renderTags($item): string
	{
		$tagEntities = (array)$this->getOption('tagEntities', []);
		$id = (int)$this->getFieldValue($item, 'id');

		if (empty($tagEntities[$id])) {
			return '';
		}

		$html = [];

		foreach ($tagEntities[$id] as $tag) {
			$label = is_array($tag) ? ($tag['tag'] ?? '') : (string)$tag;

			if ($label === '') {
				continue;
			}

			$html[] = '<span class="dw-badge dw-badge--info">'
				. $this->escape($label)
				. '</span>';
		}

		return implode(' ', $html);
	}
}
