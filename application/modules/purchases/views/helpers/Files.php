<?php
/**
 * The files of a record: its documents (RecordDocuments) and, where its contact's folder holds any, the older files of
 * the file manager, which stay reachable until they are taken over.
 */
class Zend_View_Helper_Files extends Zend_View_Helper_Abstract
{
	public function Files()
	{
		return $this->view->RecordDocuments((string)$this->view->module, (string)$this->view->controller, $this->view->id ?? 0) . $this->view->getHelper('FileManager')->older();
	}
}
