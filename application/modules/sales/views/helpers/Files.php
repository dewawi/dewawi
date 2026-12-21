<?php
/**
 * The files of a sales document: its documents (RecordDocuments) and the older files of the file manager in the folder
 * of its contact, which stay reachable until they are taken over.
 */
class Zend_View_Helper_Files extends Zend_View_Helper_Abstract
{
	public function Files()
	{
		$directory = trim((string)($this->view->contactUrl ?? ''));
		// Without a contact the manager has no folder for the document (it refuses the tenant's general uploads).
		if (empty($this->view->contact['id'])) return $this->view->RecordDocuments((string)$this->view->module, (string)$this->view->controller, $this->view->id ?? 0);

		return $this->view->RecordDocuments((string)$this->view->module, (string)$this->view->controller, $this->view->id ?? 0)
			. '<h3>' . $this->view->escape($this->view->translate('RECORDDOCS_OLDER_FILES')) . '</h3><iframe src="'
			. $this->view->baseUrl()
			. '/library/FileManager/dialog.php?lang=de&type=0&directory='
			. $directory
			. '" width="100%" height="700px"></iframe>';
	}
}
