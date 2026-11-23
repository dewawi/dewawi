<?php

class Items_Form_WorkbookImport extends Items_Form_Import
{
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

	public function upload(): array
	{
		$files = $this->file->getTransferAdapter()->getFileInfo();
		if(count($files) !== 1) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
		$file = reset($files);
		if(($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
		return ['bytes' => file_get_contents($file['tmp_name']), 'extension' => strtolower(pathinfo($file['name'], PATHINFO_EXTENSION))];
	}
}
