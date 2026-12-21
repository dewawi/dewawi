<?php

/**
 * The documents of a record in its mask (Application_Service_RecordDocuments): a block loaded in the page with the
 * dialog to choose from the documents. Empty where the user may not see the record's documents.
 */
class Zend_View_Helper_RecordDocuments extends Zend_View_Helper_Abstract
{
	public function RecordDocuments(string $module, string $controller, $id): string
	{
		$id = (int)$id;
		if ($id <= 0 || !Application_Service_RecordDocuments::open($module, $controller, $id)) return '';
		$versioned = fn(string $file) => $this->view->baseUrl($file) . '?v=' . substr(hash_file('sha256', APPLICATION_PATH . '/..' . $file), 0, 12);
		$this->view->headLink()->appendStylesheet($versioned('/css/documents.css'));
		$this->view->headScript()->appendFile($versioned('/js/document-import.js'))->appendFile($versioned('/js/record-documents.js'));
		$e = fn($value) => $this->view->escape((string)$value);
		$dialog = 'dw-record-documents-' . $module . '-' . $controller . '-' . $id;
		$url = $this->view->url(['controller' => 'documents', 'action' => 'record'], 'default', true) . '?' . http_build_query(['record' => $module . '/' . $controller, 'recordid' => $id]);
		return '<section class="dw-record-documents" data-record-documents="' . $e($url) . '" data-dialog="' . $e($dialog) . '" aria-busy="true">'
			. '<h3 class="dw-record-documents__title">' . $e($this->view->translate('RECORDDOCS_TITLE')) . '</h3><p class="dw-documents-muted">' . $e($this->view->translate('RECORDDOCS_LOADING')) . '</p></section>'
			. '<div id="' . $e($dialog) . '" class="popup_block dw-record-documents-dialog"><h3>' . $e($this->view->translate('RECORDDOCS_FROM_LIBRARY')) . '</h3><div data-record-documents-dialog-body></div></div>';
	}
}
