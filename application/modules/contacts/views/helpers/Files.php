<?php
/**
 * The files of a contact: its documents (RecordDocuments), the files of its issued documents and the older files of the
 * file manager, which stay reachable until they are taken over (where its folder can be written).
 */
class Zend_View_Helper_Files extends Zend_View_Helper_Abstract
{
	public function Files()
	{
		$documents = $this->view->partial('contact/document-files.phtml', [
			'documentFiles' => (array)($this->view->documentFiles ?? []),
		]);
		$older = empty($this->view->dirwritable) ? '' : '<h3>' . $this->view->escape($this->view->translate('RECORDDOCS_OLDER_FILES')) . '</h3><iframe src="'
			. $this->view->baseUrl()
			. '/library/FileManager/dialog.php?lang=de&type=0" width="100%" height="700px"></iframe>';

		return $this->view->RecordDocuments('contacts', 'contact', $this->view->id ?? 0) . $documents . $older;
	}
}
