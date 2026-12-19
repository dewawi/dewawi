<?php

class DEEC_Site_Block
{
	public static function getDefinitions(): array
	{
		return [
			'cta' => [
				'label' => 'ADMIN_PAGEBLOCK_CTA',
				'fields' => [
					[
						'name' => 'eyebrow',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_EYEBROW',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
					[
						'name' => 'title',
						'type' => 'text',
						'label' => 'ADMIN_TITLE',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
					[
						'name' => 'text',
						'type' => 'textarea',
						'label' => 'ADMIN_TEXT',
						'format' => [
							'type' => 'html',
							'allowTags' => ['a', 'p', 'br', 'strong', 'em', 'ul', 'ol', 'li'],
							'allowAttribs' => ['href', 'title', 'id', 'class', 'style'],
						],
						'attribs' => [
							'rows' => 10,
							'class' => 'editor',
						],
						'col' => 12,
					],
					[
						'name' => 'buttonlabel',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_BUTTON_TEXT',
						'format' => ['type' => 'string'],
						'col' => 6,
					],
					[
						'name' => 'buttonurl',
						'type' => 'text',
						'label' => 'ADMIN_URL',
						'format' => ['type' => 'string'],
						'attribs' => ['list' => 'site-link-targets', 'autocomplete' => 'off'],
						'description' => 'ADMIN_PAGEBLOCK_LINK_INFO',
						'col' => 6,
					],
					[
						'name' => 'buttonlabel2',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_SECOND_BUTTON_TEXT',
						'format' => ['type' => 'string'],
						'col' => 6,
					],
					[
						'name' => 'buttonurl2',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_SECOND_BUTTON_URL',
						'format' => ['type' => 'string'],
						'attribs' => ['list' => 'site-link-targets', 'autocomplete' => 'off'],
						'col' => 6,
					],
					[
						'name' => 'variant',
						'type' => 'select',
						'label' => 'ADMIN_PAGEBLOCK_VARIANT',
						'options' => [
							'default' => 'ADMIN_PAGEBLOCK_VARIANT_DEFAULT',
							'dark' => 'ADMIN_PAGEBLOCK_VARIANT_DARK',
						],
						'default' => 'default',
						'format' => ['type' => 'string'],
						'col' => 6,
					],
					[
						'name' => 'alignment',
						'type' => 'select',
						'label' => 'ADMIN_PAGEBLOCK_ALIGNMENT',
						'options' => [
							'left' => 'ADMIN_PAGEBLOCK_ALIGNMENT_LEFT',
							'center' => 'ADMIN_PAGEBLOCK_ALIGNMENT_CENTER',
						],
						'default' => 'left',
						'format' => ['type' => 'string'],
						'col' => 6,
					],
				],
			],
			'hero' => [
				'label' => 'ADMIN_PAGEBLOCK_HERO',
				'fields' => [
					[
						'name' => 'eyebrow',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_EYEBROW',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
					[
						'name' => 'title',
						'type' => 'text',
						'label' => 'ADMIN_TITLE',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
					[
						'name' => 'text',
						'type' => 'textarea',
						'label' => 'ADMIN_TEXT',
						'format' => ['type' => 'string'],
						'attribs' => ['rows' => 6],
						'col' => 12,
					],
					[
						'name' => 'image',
						'type' => 'text',
						'label' => 'ADMIN_CATEGORY_IMAGE',
						'format' => ['type' => 'string'],
						'attribs' => [
							'data-filemanager' => 'media',
						],
						'col' => 12,
					],
					[
						'name' => 'buttonlabel',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_BUTTON_TEXT',
						'format' => ['type' => 'string'],
						'col' => 6,
					],
					[
						'name' => 'buttonurl',
						'type' => 'text',
						'label' => 'ADMIN_URL',
						'format' => ['type' => 'string'],
						'attribs' => ['list' => 'site-link-targets', 'autocomplete' => 'off'],
						'description' => 'ADMIN_PAGEBLOCK_LINK_INFO',
						'col' => 6,
					],
					[
						'name' => 'buttonlabel2',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_SECOND_BUTTON_TEXT',
						'format' => ['type' => 'string'],
						'col' => 6,
					],
					[
						'name' => 'buttonurl2',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_SECOND_BUTTON_URL',
						'format' => ['type' => 'string'],
						'attribs' => ['list' => 'site-link-targets', 'autocomplete' => 'off'],
						'col' => 6,
					],
					[
						'name' => 'trust',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_TRUST',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
				],
			],
			'text' => [
				'label' => 'ADMIN_PAGEBLOCK_TEXT',
				'fields' => [
					[
						'name' => 'title',
						'type' => 'text',
						'label' => 'ADMIN_TITLE',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
					[
						'name' => 'text',
						'type' => 'textarea',
						'label' => 'ADMIN_TEXT',
						'format' => [
							'type' => 'html',
							'allowTags' => ['a', 'p', 'br', 'strong', 'em', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'h5'],
							'allowAttribs' => ['href', 'title', 'id', 'class', 'style'],
						],
						'attribs' => [
							'rows' => 12,
							'class' => 'editor',
						],
						'col' => 12,
					],
				],
			],
			'image_text' => [
				'label' => 'ADMIN_PAGEBLOCK_IMAGE_TEXT',
				'fields' => [
					[
						'name' => 'title',
						'type' => 'text',
						'label' => 'ADMIN_TITLE',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
					[
						'name' => 'text',
						'type' => 'textarea',
						'label' => 'ADMIN_TEXT',
						'format' => [
							'type' => 'html',
							'allowTags' => ['a', 'p', 'br', 'strong', 'em', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'h5'],
							'allowAttribs' => ['href', 'title', 'id', 'class', 'style'],
						],
						'attribs' => [
							'rows' => 10,
							'class' => 'editor',
						],
						'col' => 12,
					],
					[
						'name' => 'image',
						'type' => 'text',
						'label' => 'ADMIN_CATEGORY_IMAGE',
						'format' => ['type' => 'string'],
						'attribs' => [
							'data-filemanager' => 'media',
						],
						'col' => 12,
					],
					[
						'name' => 'imagealt',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_IMAGE_ALT',
						'format' => ['type' => 'string'],
						'col' => 6,
					],
					[
						'name' => 'imageposition',
						'type' => 'select',
						'label' => 'ADMIN_PAGEBLOCK_IMAGE_POSITION',
						'options' => [
							'left' => 'ADMIN_PAGEBLOCK_IMAGE_LEFT',
							'right' => 'ADMIN_PAGEBLOCK_IMAGE_RIGHT',
						],
						'default' => 'left',
						'format' => ['type' => 'string'],
						'col' => 6,
					],
				],
			],
			'contact' => [
				'label' => 'ADMIN_PAGEBLOCK_CONTACT',
				'fields' => [
					[
						'name' => 'title',
						'type' => 'text',
						'label' => 'ADMIN_TITLE',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
				],
			],
			'categories' => [
				'label' => 'ADMIN_PAGEBLOCK_CATEGORIES',
				'fields' => [
					[
						'name' => 'title',
						'type' => 'text',
						'label' => 'ADMIN_TITLE',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
				],
			],
			'cards' => [
				'label' => 'ADMIN_PAGEBLOCK_CARDS',
				'fields' => [
					[
						'name' => 'eyebrow',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_EYEBROW',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
					[
						'name' => 'title',
						'type' => 'text',
						'label' => 'ADMIN_TITLE',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
					[
						'name' => 'text',
						'type' => 'textarea',
						'label' => 'ADMIN_TEXT',
						'format' => [
							'type' => 'html',
							'allowTags' => ['a', 'p', 'br', 'strong', 'em'],
							'allowAttribs' => ['href', 'title', 'id', 'class', 'style'],
						],
						'attribs' => [
							'rows' => 6,
							'class' => 'editor',
						],
						'col' => 12,
					],
					[
						'name' => 'columns',
						'type' => 'select',
						'label' => 'ADMIN_PAGEBLOCK_COLUMNS',
						'options' => [
							'2' => '2',
							'3' => '3',
							'4' => '4',
						],
						'default' => '3',
						'format' => ['type' => 'string'],
						'col' => 6,
					],
					[
						'name' => 'buttonlabel',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_BUTTON_TEXT',
						'format' => ['type' => 'string'],
						'col' => 6,
					],
					[
						'name' => 'buttonurl',
						'type' => 'text',
						'label' => 'ADMIN_URL',
						'format' => ['type' => 'string'],
						'attribs' => ['list' => 'site-link-targets', 'autocomplete' => 'off'],
						'description' => 'ADMIN_PAGEBLOCK_LINK_INFO',
						'col' => 6,
					],
				],
			],
			'card' => [
				'label' => 'ADMIN_PAGEBLOCK_CARD',
				'parent' => 'cards',
				'fields' => [
					[
						'name' => 'eyebrow',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_EYEBROW',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
					[
						'name' => 'title',
						'type' => 'text',
						'label' => 'ADMIN_TITLE',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
					[
						'name' => 'text',
						'type' => 'textarea',
						'label' => 'ADMIN_TEXT',
						'format' => [
							'type' => 'html',
							'allowTags' => ['a', 'p', 'br', 'strong', 'em', 'ul', 'ol', 'li'],
							'allowAttribs' => ['href', 'title', 'id', 'class', 'style'],
						],
						'attribs' => [
							'rows' => 8,
							'class' => 'editor',
						],
						'col' => 12,
					],
					[
						'name' => 'image',
						'type' => 'text',
						'label' => 'ADMIN_CATEGORY_IMAGE',
						'format' => ['type' => 'string'],
						'attribs' => ['data-filemanager' => 'media'],
						'col' => 12,
					],
					[
						'name' => 'imagealt',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_IMAGE_ALT',
						'format' => ['type' => 'string'],
						'col' => 12,
					],
					[
						'name' => 'buttonlabel',
						'type' => 'text',
						'label' => 'ADMIN_PAGEBLOCK_BUTTON_TEXT',
						'format' => ['type' => 'string'],
						'col' => 6,
					],
					[
						'name' => 'buttonurl',
						'type' => 'text',
						'label' => 'ADMIN_URL',
						'format' => ['type' => 'string'],
						'attribs' => ['list' => 'site-link-targets', 'autocomplete' => 'off'],
						'description' => 'ADMIN_PAGEBLOCK_LINK_INFO',
						'col' => 6,
					],
				],
			],
		];
	}

	public static function getDefinition(string $type): array
	{
		$definitions = self::getDefinitions();

		if (!isset($definitions[$type])) {
			throw new InvalidArgumentException('Unknown site block type: ' . $type);
		}

		return $definitions[$type];
	}

	public static function getFields(string $type): array
	{
		return self::getDefinition($type)['fields'];
	}

	public static function getTypeOptions(?string $parentType = null): array
	{
		$options = [];

		foreach (self::getDefinitions() as $type => $definition) {
			$parent = (string)($definition['parent'] ?? '');

			if ($parentType === null && $parent !== '') continue;
			if ($parentType !== null && $parent !== $parentType) continue;

			$options[$type] = $definition['label'];
		}

		return $options;
	}

	public static function getFormatSchema(string $type): array
	{
		$schema = [];

		foreach (self::getFields($type) as $field) {
			if (!empty($field['format'])) {
				$schema[$field['name']] = $field['format'];
			}
		}

		return $schema;
	}
}
