<?php
/**
* Class inserts neccery code for initialize file manager
*/
class Zend_View_Helper_FileManager extends Zend_View_Helper_Abstract{

	public function FileManager() {

		$client = Zend_Registry::get('Client');
		$user = Zend_Registry::get('User');
		$defaultNamespace = new Zend_Session_Namespace('FileManager');

		$previousFolder = $defaultNamespace->subfolder ?? '';
		$fileOwnerId = (int)$client['id'];
		$defaultNamespace->subfolder = 'uploads/' . (new DEEC_Directory())->getShortUrl($client['id']);
		$defaultNamespace->fldr = '';
		$defaultNamespace->writable = true;

		if($this->view->module == 'contacts') {

			$fileOwnerId = (int)($client['modules']['contacts'] ?? $client['id']);
			$clientid = $fileOwnerId;
			$dir1 = substr($clientid, 0, 1);
			if(strlen($clientid) > 1) $dir2 = substr($clientid, 1, 1);
			else $dir2 = '0';

			$id = $this->view->id;
			$dir3 = substr($id, 0, 1);
			if(strlen($id) > 1) $dir4 = substr($id, 1, 1);
			else $dir4 = '0';

			$url = $dir1.'/'.$dir2.'/'.$clientid.'/'.$dir3.'/'.$dir4.'/'.$id;

			$defaultNamespace->view_type = '1'; //detailed list
			$defaultNamespace->subfolder = 'contacts/'.$url;
		} elseif($this->view->module == 'campaigns') {

			$clientid = $client['id'];
			$dir1 = substr($clientid, 0, 1);
			if(strlen($clientid) > 1) $dir2 = substr($clientid, 1, 1);
			else $dir2 = '0';

			if($this->view->id) {
				$id = $this->view->id;
				$dir3 = substr($id, 0, 1);
				if(strlen($id) > 1) $dir4 = substr($id, 1, 1);
				else $dir4 = '0';
				$url = 'campaigns/'.$dir1.'/'.$dir2.'/'.$clientid.'/'.$dir3.'/'.$dir4.'/'.$id;
			} else {
				$url = 'uploads/' . (new DEEC_Directory())->getShortUrl($client['id']);
				$defaultNamespace->writable = false;
			}

			$defaultNamespace->view_type = '1'; //detailed list
			$defaultNamespace->subfolder = $url;

		} elseif($this->view->module == 'sales' || $this->view->module == 'purchases' || $this->view->module == 'processes') {

			$clientid = $client['id'];
			$dir1 = substr($clientid, 0, 1);
			if(strlen($clientid) > 1) $dir2 = substr($clientid, 1, 1);
			else $dir2 = '0';

			if(isset($this->view->contact['id']) && $this->view->contact['id']) {
				$id = $this->view->contact['id'];
				$dir3 = substr($id, 0, 1);
				if(strlen($id) > 1) $dir4 = substr($id, 1, 1);
				else $dir4 = '0';
				$url = 'contacts/'.$dir1.'/'.$dir2.'/'.$clientid.'/'.$dir3.'/'.$dir4.'/'.$id;
			} else {
				$url = 'uploads/' . (new DEEC_Directory())->getShortUrl($client['id']);
				$defaultNamespace->writable = false;
			}

			$defaultNamespace->view_type = '1'; //detailed list
			$defaultNamespace->subfolder = $url;

		} elseif($this->view->module == 'items') {

			$fileOwnerId = (int)($client['modules']['items'] ?? $client['id']);
			$clientid = $fileOwnerId;
			$dir1 = substr($clientid, 0, 1);
			if(strlen($clientid) > 1) $dir2 = substr($clientid, 1, 1);
			else $dir2 = '0';

			$id = $this->view->id;
			$dir3 = substr($id, 0, 1);
			if(strlen($id) > 1) $dir4 = substr($id, 1, 1);
			else $dir4 = '0';

			$url = $dir1.'/'.$dir2.'/'.$clientid.'/'.$dir3.'/'.$dir4.'/'.$id;

			$defaultNamespace->view_type = '0'; //boxes
			$defaultNamespace->subfolder = 'items/'.$url;

		} elseif($this->view->module == 'users') {
			$defaultNamespace->subfolder .= '/users/' . (int)$user['id'];
		} elseif($this->view->module == 'admin') {

			$clientid = $client['id'];
			$dir1 = substr($clientid, 0, 1);
			if(strlen($clientid) > 1) $dir2 = substr($clientid, 1, 1);
			else $dir2 = '0';

			$url = $dir1.'/'.$dir2.'/'.$clientid.'/';

			$defaultNamespace->view_type = '0'; //boxes
			$defaultNamespace->subfolder = 'uploads/'.$url;

		}
		if ($previousFolder !== $defaultNamespace->subfolder) unset($defaultNamespace->clipboard, $defaultNamespace->clipboard_action);
		$defaultNamespace->context = [
			'id' => (int)$this->view->id,
			'userid' => (int)$user['id'], 'clientid' => (int)$user['clientid'], 'ownerid' => $fileOwnerId,
			'module' => (string)$this->view->module, 'controller' => (string)$this->view->controller, 'action' => (string)$this->view->action,
		];
		if (empty($defaultNamespace->csrf_token)) $defaultNamespace->csrf_token = bin2hex(random_bytes(32));
	}

	/**
	 * The older files of a record below its documents: the frame of the manager in the folder FileManager() set, only
	 * where that folder holds something the manager lists (new files go to the documents). Never the tenant's general
	 * uploads, which the manager refuses for records.
	 */
	public function older(): string
	{
		$session = new Zend_Session_Namespace('FileManager');
		$folder = trim((string)($session->subfolder ?? ''), '/');
		$context = (array)($session->context ?? []);
		// Only the folder FileManager() set for this page's record, never one another page left in the session.
		if (($context['module'] ?? '') !== (string)$this->view->module || ($context['controller'] ?? '') !== (string)$this->view->controller || ($context['id'] ?? 0) !== (int)$this->view->id) return '';
		if ($folder === '' || str_starts_with($folder, 'uploads/') || !is_dir(BASE_PATH . '/files/' . $folder)) return '';
		$names = [];
		foreach (new DirectoryIterator(BASE_PATH . '/files/' . $folder) as $entry) {
			if (!$entry->isDot() && $entry->getFilename()[0] !== '.' && $entry->getFilename() !== 'config.php') $names[] = $entry->getFilename();
		}
		// The contact's issued documents lie in its folder too; the manager hides them there (the tab lists them itself).
		if ($names && ($context['module'] ?? '') === 'contacts') $names = array_diff($names, (new Contacts_Model_DbTable_Emailattachment())->getContactDocumentFilenames((int)($context['id'] ?? 0)));
		if (!$names) return '';
		return '<h3>' . $this->view->escape($this->view->translate('RECORDDOCS_OLDER_FILES')) . '</h3><iframe src="' . $this->view->baseUrl()
			. '/library/FileManager/dialog.php?lang=de&type=0" width="100%" height="700px"></iframe>';
	}
}



