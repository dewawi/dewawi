<?php
/**
 * The files of a contact: its documents (RecordDocuments), the files of its issued documents and the older files of the
 * file manager, which stay reachable until they are taken over (where its folder can be written and holds any).
 */
class Zend_View_Helper_Files extends Zend_View_Helper_Abstract
{
	public function Files()
	{
		$documents = $this->view->partial('contact/document-files.phtml', [
			'documentFiles' => (array)($this->view->documentFiles ?? []),
		]);
		$older = empty($this->view->dirwritable) ? '' : $this->view->getHelper('FileManager')->older();

		return $this->view->RecordDocuments('contacts', 'contact', $this->view->id ?? 0) . $documents . $older;
	}
}
