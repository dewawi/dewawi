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
				'type' => 'link',
				'class' => 'dw-col-sku',
			],
			[
				'name' => 'title',
				'label' => 'ITEMS_TITLE',
				'type' => 'link',
				'class' => 'dw-col-title',
			],
			[
				'name' => 'category',
				'label' => 'ITEMS_CATEGORY',
				'type' => 'callback',
				'callback' => [$this, 'renderCategory'],
			],
			[
				'name' => 'lifecycle',
				'label' => 'ITEMS_LIFECYCLE',
				'type' => 'callback',
				'callback' => [$this, 'renderLifecycle'],
			],
			[
				'name' => 'price',
				'label' => 'ITEMS_PRICE',
				'type' => 'currency',
			],
			[
				'name' => 'currency',
				'label' => 'ITEMS_CURRENCY',
				'type' => 'text',
				'class' => 'dw-col-currency',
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

	// Only a status other than active is shown, so that the usual range stays easy to read.
	public function renderLifecycle($item): string
	{
		$lifecycle = (string)$this->getFieldValue($item, 'lifecycle');
		$labels = Items_Model_DbTable_Item::lifecycles();
		if ($lifecycle === 'active' || !isset($labels[$lifecycle])) return '';
		$variant = in_array($lifecycle, ['discontinued', 'archived'], true) ? 'default' : 'warning';
		return '<span class="dw-badge dw-badge--' . $variant . '">' . $this->escape($this->translate($labels[$lifecycle])) . '</span>';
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
