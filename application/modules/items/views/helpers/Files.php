<?php
/**
 * The files of an item: its documents (RecordDocuments) and the older files of the file manager (images, data sheets,
 * technical sources), which stay reachable until they are taken over.
 */
class Zend_View_Helper_Files extends Zend_View_Helper_Abstract{

	public function Files() {
		$v = $this->view;

		if (empty($v->dirwritable)) {
			return '';
		}

		$src = $v->baseUrl() . '/library/FileManager/dialog.php?lang=de&type=0';

		return $v->RecordDocuments((string)$v->module, (string)$v->controller, $v->id ?? 0)
			. '<h3>' . $v->escape($v->translate('RECORDDOCS_OLDER_FILES')) . '</h3>'
			. '<iframe src="' . $v->escape($src) . '" width="100%" height="700px"></iframe>';
	}
}
