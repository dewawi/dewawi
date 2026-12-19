<?php

/**
 * The files of a campaign: its documents (RecordDocuments) and the older files of the file manager, which stay reachable
 * until they are taken over.
 */
class Zend_View_Helper_Files extends Zend_View_Helper_Abstract
{
	public function Files(): string
	{
		return $this->view->RecordDocuments((string)$this->view->module, (string)$this->view->controller, $this->view->id ?? 0)
			. '<h3>' . $this->view->escape($this->view->translate('RECORDDOCS_OLDER_FILES')) . '</h3><iframe src="' . $this->view->baseUrl() . '/library/FileManager/dialog.php?lang=de&type=0" width="100%" height="700px"></iframe>';
	}
}
