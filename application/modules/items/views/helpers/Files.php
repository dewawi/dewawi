<?php
/**
 * The files of an item: its documents (RecordDocuments) and the older files of the file manager (images, data sheets,
 * technical sources), which stay reachable until they are taken over; the documents also where the older folder cannot
 * be written.
 */
class Zend_View_Helper_Files extends Zend_View_Helper_Abstract{

	public function Files() {
		$v = $this->view;
		$documents = $v->RecordDocuments((string)$v->module, (string)$v->controller, $v->id ?? 0);
		if (empty($v->dirwritable)) return $documents;

		$src = $v->baseUrl() . '/library/FileManager/dialog.php?lang=de&type=0';

		return $documents
			. '<h3>' . $v->escape($v->translate('RECORDDOCS_OLDER_FILES')) . '</h3>'
			. '<iframe src="' . $v->escape($src) . '" width="100%" height="700px"></iframe>';
	}
}
