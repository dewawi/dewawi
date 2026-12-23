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
		$this->file->addValidator('Extension', false, 'xls,xlsx');
		$this->file->setAttrib('accept', '.xls,.xlsx');
		$this->submit->setLabel('ITEMS_EXCEL_PREVIEW')->setAttrib('class', 'dw-btn');
	}
}
