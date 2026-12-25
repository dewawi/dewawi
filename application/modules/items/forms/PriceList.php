<?php

// Upload of a manufacturer price list with its header; the page fills manufacturers and currencies of the owner tenant.
class Items_Form_PriceList extends Items_Form_Import
{
	const FILE_ERROR = 'ITEMS_EXCEL_FILE';

	public function init()
	{
		parent::init();
		$this->file->removeValidator('Extension');
		$this->file->addValidator('Extension', false, 'csv,xls,xlsx');
		$this->file->setAttrib('accept', '.csv,.xls,.xlsx');

		$form['title'] = new Zend_Form_Element_Text('title');
		$form['title']->setLabel('ITEMS_PRICELIST_FIELD_TITLE')->setRequired(true)->setAttrib('maxlength', 255)->addValidator('StringLength', false, [1, 255]);
		$form['manufacturerid'] = new Zend_Form_Element_Select('manufacturerid');
		$form['manufacturerid']->setLabel('ITEMS_PRICELIST_FIELD_MANUFACTURER')->setRequired(true)->setRegisterInArrayValidator(false);
		$form['version'] = new Zend_Form_Element_Text('version');
		$form['version']->setLabel('ITEMS_PRICELIST_FIELD_VERSION')->setAttrib('maxlength', 64)->addValidator('StringLength', false, [0, 64]);
		$form['pricedate'] = new Zend_Form_Element_Text('pricedate');
		$form['pricedate']->setLabel('ITEMS_PRICELIST_FIELD_DATE')->setRequired(true)->setValue(date('Y-m-d'));
		$form['currency'] = new Zend_Form_Element_Select('currency');
		$form['currency']->setLabel('ITEMS_PRICELIST_FIELD_CURRENCY')->setRequired(true)->setRegisterInArrayValidator(false);
		$form['priceunit'] = new Zend_Form_Element_Select('priceunit');
		$form['priceunit']->setLabel('ITEMS_PRICELIST_FIELD_UNIT')->setRequired(true)->setMultiOptions(array_combine(Items_Service_PriceList::UNITS, Items_Service_PriceList::UNITS));
		$form['basis'] = new Zend_Form_Element_Select('basis');
		$form['basis']->setLabel('ITEMS_PRICELIST_FIELD_BASIS')->setRequired(true)->setMultiOptions(['net' => 'ITEMS_PRICELIST_NET', 'gross' => 'ITEMS_PRICELIST_GROSS_OPTION']);
		$this->addElements($form);
		$this->submit->setLabel('ITEMS_EXCEL_PREVIEW')->setAttrib('class', 'dw-btn');
		// The submit button follows the header fields.
		$this->submit->setOrder(100);
	}
}
