<?php

// A tag page of a website: the fields its public page shows, nothing else.
class Admin_Form_Tag extends DEEC_Form
{
	private const HTML = [
		'type' => 'html',
		'managedMediaOnly' => true,
		'allowTags' => ['a', 'p', 'span', 'img', 'div', 'br', 'strong', 'b', 'em', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'],
		'allowAttribs' => ['href', 'src', 'title', 'alt', 'class', 'id', 'style', 'width', 'height'],
	];

	public function __construct()
	{
		$this->addElement([
			'name' => 'id',
			'type' => 'hidden',
			'format' => ['type' => 'int'],
			'wrap' => false,
		]);

		$this->addElement([
			'name' => 'title',
			'type' => 'text',
			'label' => 'ADMIN_TITLE',
			'format' => ['type' => 'string'],
			'attribs' => [
				'size' => 12,
				'maxlength' => 255,
			],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'slug',
			'type' => 'text',
			'label' => 'ADMIN_SLUG',
			'format' => ['type' => 'string'],
			'attribs' => [
				'size' => 12,
				'maxlength' => 255,
			],
			'tab' => 'overview',
			'col' => 6,
		]);
		$this->addElement([
			'name' => 'shopid',
			'type' => 'select',
			'label' => 'ADMIN_SITE',
			'options' => [
				'0' => 'ADMIN_PAGE_NO_SITE',
			],
			'source' => 'shop',
			'format' => ['type' => 'int'],
			'default' => '0',
			'tab' => 'overview',
			'col' => 6,
		]);


		$this->addElement([
			'name' => 'description',
			'type' => 'textarea',
			'label' => 'ADMIN_TAG_DESCRIPTION',
			'format' => self::HTML,
			'attribs' => [
				'cols' => 75,
				'rows' => 18,
				'class' => 'editor',
			],
			'tab' => 'overview',
			'col' => 12,
		]);

		$this->addElement([
			'name' => 'header',
			'type' => 'textarea',
			'label' => 'ADMIN_HEADER',
			'format' => self::HTML,
			'attribs' => [
				'cols' => 75,
				'rows' => 18,
				'class' => 'editor',
			],
			'tab' => 'overview',
			'col' => 12,
		]);

		$this->addElement([
			'name' => 'footer',
			'type' => 'textarea',
			'label' => 'ADMIN_CATEGORY_FOOTER',
			'format' => self::HTML,
			'attribs' => [
				'cols' => 75,
				'rows' => 18,
				'class' => 'editor',
			],
			'tab' => 'overview',
			'col' => 12,
		]);
	}
}
