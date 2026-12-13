<?php

class Purchases_Form_Purchaseorder extends DEEC_Form
{
	public function __construct()
	{
		$this->addElement([
			'name' => 'id',
			'type' => 'hidden',
			'format' => ['type' => 'int'],
			'wrap' => false,
		]);

		$this->addElement([
			'name' => 'purchaseorderid',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_PURCHASE_ORDER_ID',
			'format' => ['type' => 'string'],
			'attribs' => [
				'readonly' => 'readonly',
			],
			'tab' => 'overview',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'title',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_TITLE',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255],
			'tab' => 'overview',
			'col' => 9,
		]);

		$this->addElement([
			'name' => 'subject',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_SUBJECT',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'reference',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_REFERENCE',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'quoteid',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_QUOTE_ID',
			'format' => ['type' => 'string'],
			'tab' => 'overview',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'quotedate',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_QUOTE_DATE',
			'format' => [
				'type' => 'date',
				'pattern' => 'Y-m-d',
				'displayPattern' => 'd.m.Y',
			],
			'attribs' => [
				'class' => 'datePicker',
			],
			'tab' => 'overview',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'salesorderid',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_SALES_ORDER_ID',
			'format' => ['type' => 'string'],
			'tab' => 'overview',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'salesorderdate',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_SALES_ORDER_DATE',
			'format' => [
				'type' => 'date',
				'pattern' => 'Y-m-d',
				'displayPattern' => 'd.m.Y',
			],
			'attribs' => [
				'class' => 'datePicker',
			],
			'tab' => 'overview',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'deliverydate',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_DELIVERY_DATE',
			'format' => [
				'type' => 'date',
				'pattern' => 'Y-m-d',
				'displayPattern' => 'd.m.Y',
			],
			'attribs' => [
				'class' => 'datePicker',
			],
			'tab' => 'overview',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'currency',
			'type' => 'select',
			'label' => 'PURCHASE_ORDERS_CURRENCY',
			'required' => true,
			'options' => [],
			'tab' => 'overview',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'responsibleid',
			'type' => 'select',
			'label' => 'PURCHASE_ORDERS_RESPONSIBLE',
			'source' => 'user',
			'options' => ['' => ''],
			'format' => ['type' => 'int'],
			'tab' => 'overview',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'paymentmethod',
			'type' => 'select',
			'label' => 'PURCHASE_ORDERS_PAYMENT_METHOD',
			'options' => ['' => 'PURCHASE_ORDERS_NONE'],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'shippingmethod',
			'type' => 'select',
			'label' => 'PURCHASE_ORDERS_SHIPPING_METHOD',
			'options' => ['' => 'PURCHASE_ORDERS_NONE'],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'info',
			'type' => 'textarea',
			'label' => 'PURCHASE_ORDERS_INFO',
			'format' => ['type' => 'string'],
			'attribs' => [
				'cols' => 50,
				'rows' => 10,
			],
			'tab' => 'overview',
			'col' => 12,
		]);

		$this->addElement([
			'name' => 'notes',
			'type' => 'textarea',
			'label' => 'PURCHASE_ORDERS_NOTES',
			'format' => ['type' => 'string'],
			'attribs' => [
				'cols' => 45,
				'rows' => 6,
			],
			'tab' => 'overview',
			'col' => 12,
		]);

		$this->addElement([
			'name' => 'header',
			'type' => 'textarea',
			'label' => 'PURCHASE_ORDERS_HEADER',
			'format' => ['type' => 'string'],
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
			'label' => 'PURCHASE_ORDERS_FOOTER',
			'format' => ['type' => 'string'],
			'attribs' => [
				'cols' => 75,
				'rows' => 18,
				'class' => 'editor',
			],
			'tab' => 'overview',
			'col' => 12,
		]);

		$this->addElement([
			'name' => 'select',
			'type' => 'button',
			'label' => 'TOOLBAR_SELECT',
			'attribs' => [
				'class' => 'select poplight',
				'rel' => 'addCustomer',
			],
			'tab' => 'customer',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'contactid',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_CONTACT_ID',
			'format' => ['type' => 'string'],
			'attribs' => [
				'class' => 'autocomplete',
				'data-autocomplete-source' => '/contacts/contact/suggest',
				'data-autocomplete-apply' => 'contact',
				'data-autocomplete-apply-url' => '/contacts/contact/get',
				'data-autocomplete-min-length' => 2,
				'data-autocomplete-skip-autosave' => 1,
			],
			'tab' => 'customer',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'contactpersonid',
			'type' => 'select',
			'label' => 'PURCHASE_ORDERS_CONTACT_PERSON',
			'options' => ['' => 'PURCHASE_ORDERS_NONE'],
			'format' => ['type' => 'int'],
			'tab' => 'customer',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'billingname1',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_CONTACT_NAME',
			'format' => ['type' => 'string'],
			'attribs' => [
				'class' => 'autocomplete',
				'data-autocomplete-source' => '/contacts/contact/suggest',
				'data-autocomplete-apply' => 'contact',
				'data-autocomplete-apply-url' => '/contacts/contact/get',
				'data-autocomplete-min-length' => 2,
				'data-autocomplete-skip-autosave' => 1,
			],
			'tab' => 'customer',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'billingname2',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_CONTACT_NAME2',
			'format' => ['type' => 'string'],
			'tab' => 'customer',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'billingdepartment',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_CONTACT_DEPARTMENT',
			'format' => ['type' => 'string'],
			'tab' => 'customer',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'billingstreet',
			'type' => 'textarea',
			'label' => 'PURCHASE_ORDERS_CONTACT_STREET',
			'format' => ['type' => 'string'],
			'attribs' => [
				'cols' => 30,
				'rows' => 3,
			],
			'tab' => 'customer',
			'col' => 12,
		]);

		$this->addElement([
			'name' => 'billingpostcode',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_CONTACT_POSTCODE',
			'format' => ['type' => 'string'],
			'tab' => 'customer',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'billingcity',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_CONTACT_CITY',
			'format' => ['type' => 'string'],
			'tab' => 'customer',
			'col' => 5,
		]);

		$this->addElement([
			'name' => 'billingcountry',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_CONTACT_COUNTRY',
			'format' => ['type' => 'string'],
			'tab' => 'customer',
			'col' => 4,
		]);

		$this->addElement([
			'name' => 'vatin',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_VATIN',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255],
			'tab' => 'customer',
			'col' => 4,
		]);

		$this->addElement([
			'name' => 'taxfree',
			'type' => 'checkbox',
			'label' => 'PURCHASE_ORDERS_TAX_FREE',
			'format' => ['type' => 'int'],
			'tab' => 'customer',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'shippingname1',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_SHIPPING_NAME',
			'format' => ['type' => 'string'],
			'tab' => 'shipping',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'shippingname2',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_SHIPPING_NAME2',
			'format' => ['type' => 'string'],
			'tab' => 'shipping',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'shippingdepartment',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_SHIPPING_DEPARTMENT',
			'format' => ['type' => 'string'],
			'tab' => 'shipping',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'shippingstreet',
			'type' => 'textarea',
			'label' => 'PURCHASE_ORDERS_SHIPPING_STREET',
			'format' => ['type' => 'string'],
			'attribs' => [
				'cols' => 30,
				'rows' => 3,
			],
			'tab' => 'shipping',
			'col' => 12,
		]);

		$this->addElement([
			'name' => 'shippingpostcode',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_SHIPPING_POSTCODE',
			'format' => ['type' => 'string'],
			'tab' => 'shipping',
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'shippingcity',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_SHIPPING_CITY',
			'format' => ['type' => 'string'],
			'tab' => 'shipping',
			'col' => 5,
		]);

		$this->addElement([
			'name' => 'shippingcountry',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_SHIPPING_COUNTRY',
			'format' => ['type' => 'string'],
			'tab' => 'shipping',
			'col' => 4,
		]);

		$this->addElement([
			'name' => 'shippingphone',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_SHIPPING_PHONE',
			'format' => ['type' => 'string'],
			'tab' => 'shipping',
			'col' => 4,
		]);

		$this->addElement([
			'name' => 'templateid',
			'type' => 'select',
			'label' => 'PURCHASE_ORDERS_TEMPLATE',
			'source' => 'template',
			'options' => [],
			'tab' => 'finish',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'pdfshowprices',
			'type' => 'checkbox',
			'label' => 'PURCHASE_ORDERS_PDF_SHOW_PRICES',
			'format' => ['type' => 'int'],
			'tab' => 'finish',
			'default' => 1,
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'pdfshowdiscounts',
			'type' => 'checkbox',
			'label' => 'PURCHASE_ORDERS_PDF_SHOW_DISCOUNTS',
			'format' => ['type' => 'int'],
			'tab' => 'finish',
			'default' => 0,
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'pdfshowoptions',
			'type' => 'checkbox',
			'label' => 'PURCHASE_ORDERS_PDF_SHOW_OPTIONS',
			'format' => ['type' => 'int'],
			'tab' => 'finish',
			'default' => 0,
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'pdfshowattributes',
			'type' => 'checkbox',
			'label' => 'PURCHASE_ORDERS_PDF_SHOW_ATTRIBUTES',
			'format' => ['type' => 'int'],
			'tab' => 'finish',
			'default' => 0,
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'pdfshowcover',
			'type' => 'checkbox',
			'label' => 'PURCHASE_ORDERS_PDF_SHOW_COVER',
			'format' => ['type' => 'int'],
			'tab' => 'finish',
			'default' => 0,
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'pdfshowimages',
			'type' => 'checkbox',
			'label' => 'PURCHASE_ORDERS_PDF_SHOW_IMAGES',
			'format' => ['type' => 'int'],
			'tab' => 'finish',
			'default' => 0,
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'pdfshowpositionimages',
			'type' => 'checkbox',
			'label' => 'PURCHASE_ORDERS_PDF_SHOW_POSITION_IMAGES',
			'format' => ['type' => 'int'],
			'tab' => 'finish',
			'default' => 0,
			'col' => 3,
		]);

		$this->addElement([
			'name' => 'language',
			'type' => 'select',
			'label' => 'PURCHASE_ORDERS_LANGUAGE',
			'source' => 'language',
			'options' => [],
			'tab' => 'finish',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'state',
			'type' => 'text',
			'label' => 'PURCHASE_ORDERS_STATE',
			'source' => 'state',
			'format' => ['type' => 'string'],
			'tab' => 'finish',
			'col' => 3,
		]);

		$this->useStandardButtonIcons();
	}
}
