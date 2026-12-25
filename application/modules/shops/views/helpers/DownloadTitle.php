<?php

// The escaped title of a public download with its kind and revision, e.g. "Datenblatt KW 90 (Datenblatt, Rev. B)".
class Zend_View_Helper_DownloadTitle extends Zend_View_Helper_Abstract
{
	public function DownloadTitle(array $file): string
	{
		$doctype = (string)($file['doctype'] ?? '');
		// A revision stored as "Rev. B" is shown once as such, not as "Rev. Rev. B".
		$revision = trim((string)preg_replace('/^rev\b\.?\s*/i', '', trim((string)($file['revision'] ?? ''))));
		$facts = array_filter([
			in_array($doctype, Application_Service_Documents::DOCTYPES, true) ? $this->view->translate('DOCSTORE_KIND_' . strtoupper($doctype)) : '',
			$revision !== '' ? sprintf($this->view->translate('SHOPS_DOWNLOAD_REVISION'), $revision) : '',
		]);
		return $this->view->escape((string)($file['title'] ?? '')) . ($facts ? ' (' . $this->view->escape(implode(', ', $facts)) . ')' : '');
	}
}
