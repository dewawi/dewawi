<?php
/**
 * The files of a contact: its documents (RecordDocuments), the files of its issued documents (loaded with the tab) and the older files of the
 * file manager, which stay reachable until they are taken over (where its folder can be written and holds any). The view page
 * ($older false) shows no file manager: it can change files.
 */
class Zend_View_Helper_Files extends Zend_View_Helper_Abstract
{
	public function Files(bool $older = true)
	{
		// The issued documents can be many: they load (contacts.js) when the tab is shown, a page at a time.
		$id = (int)($this->view->id ?? 0);
		$documents = $id <= 0 ? '' : '<div class="dw-contact-document-files-load" data-contact-document-files="' . $this->view->escape($this->view->url(['module' => 'contacts', 'controller' => 'contact', 'action' => 'documentfiles', 'id' => $id], null, true))
			. '" data-failed="' . $this->view->escape($this->view->translate('CONTACTS_ISSUED_DOCUMENT_FILES_FAILED')) . '" aria-live="polite"><p class="dw-history-empty" role="status">'
			. $this->view->escape($this->view->translate('CONTACTS_ISSUED_DOCUMENT_FILES_LOADING')) . '</p></div>';
		$manager = !$older || empty($this->view->dirwritable) ? '' : $this->view->getHelper('FileManager')->older();

		return $this->view->RecordDocuments('contacts', 'contact', $this->view->id ?? 0) . $documents . $manager;
	}
}
