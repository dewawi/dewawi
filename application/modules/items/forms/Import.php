<?php

class Items_Form_Import extends Zend_Form
{
	const FILE_ERROR = 'ITEMS_CSV_FILE';

	public function init()
	{
		$this->setName('import');
		$this->setAttrib('enctype', 'multipart/form-data');

		$form['file'] = new Zend_Form_Element_File('file');
		$form['file']->setLabel('FILE')
			->setRequired(true)
			->addValidator('Count', false, 1)
			->addValidator('Size', false, 10240000)
			->addValidator('Extension', false, 'csv');

		$session = new Zend_Session_Namespace('ItemImport');
		if(!isset($session->token)) $session->token = bin2hex(random_bytes(32));
		$token = $session->token;
		$form['import_csrf'] = new Zend_Form_Element_Hidden('import_csrf');
		$form['import_csrf']->setRequired(true)->setValue($token)->addValidator('Callback', true, ['callback' => static function($value) use ($token) {
			return is_string($value) && hash_equals($token, $value);
		}]);

		$form['separator'] = new Zend_Form_Element_Select('separator');
		$form['separator']->setLabel('ITEMS_IMPORT_FIELD_DELIMITER')
			->setRequired(true)
			->addMultiOption('comma', 'ITEMS_IMPORT_COMMA')
			->addMultiOption('semicolon', 'ITEMS_IMPORT_SEMICOLON')
			->addValidator('NotEmpty');

		$form['delimiter'] = new Zend_Form_Element_Select('delimiter');
		$form['delimiter']->setLabel('ITEMS_IMPORT_STRING_DELIMITER')
			->setRequired(true)
			->addMultiOption('double', 'ITEMS_IMPORT_DOUBLE_QUOTES')
			->addMultiOption('single', 'ITEMS_IMPORT_SINGLE_QUOTES')
			->addValidator('NotEmpty');

		$form['submit'] = new Zend_Form_Element_Submit('submit');
		$form['submit']->setLabel('UPLOAD_SUBMIT')
			->setAttrib('id', 'submitbutton');

		$this->addElements($form);
	}

	public function populate(array $values)
	{
		$values['import_csrf'] = (new Zend_Session_Namespace('ItemImport'))->token;
		return parent::populate($values);
	}

	// Read PHP's validated temporary upload directly; never retain user-named files.
	public function upload(): array
	{
		$files = $this->file->getTransferAdapter()->getFileInfo();
		if(count($files) !== 1) throw new InvalidArgumentException(static::FILE_ERROR);
		$file = reset($files);
		if(($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException(static::FILE_ERROR);
		// The client's file name only labels the worksheet of a CSV file in previews and reports.
		$name = mb_check_encoding((string)$file['name'], 'UTF-8') ? mb_substr(preg_replace('/[\x00-\x1f\x7f]/', '', basename(str_replace('\\', '/', (string)$file['name']))), 0, 120) : '';
		return ['bytes' => file_get_contents($file['tmp_name']), 'extension' => strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)), 'name' => $name !== '' ? $name : 'import.csv'];
	}
}
