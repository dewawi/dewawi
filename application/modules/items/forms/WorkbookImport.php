<?php

class Items_Form_WorkbookImport extends Items_Form_Import
{
	const FILE_ERROR = 'ITEMS_EXCEL_FILE';

	public function init()
	{
		parent::init();
		$this->removeElement('separator');
		$this->removeElement('delimiter');
		$this->file->removeValidator('Extension');
		// A ZIP is the CSV form of a product data export (Items_Service_ProductArchive).
		$this->file->addValidator('Extension', false, 'xls,xlsx,zip');
		$this->file->setAttrib('accept', '.xls,.xlsx,.zip');
		$this->submit->setLabel('ITEMS_EXCEL_PREVIEW')->setAttrib('class', 'dw-btn');
	}
}
