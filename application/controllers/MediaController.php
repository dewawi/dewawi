<?php

class MediaController extends DEEC_Controller_Action
{
	public function init()
	{
		if ($this->getRequest()->getActionName() === 'manager') return;
		parent::init();
	}

	public function managerAction()
	{
		// The legacy manager includes share configuration and translation globals.
		global $config, $session, $lang_vars, $ftp, $descending;
		$this->disableView();
		$request = $this->getRequest();
		$manager = $this->_getParam('managerName');
		$script = $this->_getParam('managerScript');
		if (!in_array($manager, ['FileManager', 'MediaManager'], true) || !in_array($script, ['dialog', 'upload', 'execute', 'ajax_calls', 'force_download'], true)) return $this->rejectManager(404);
		if (!Zend_Auth::getInstance()->hasIdentity() || !Zend_Registry::isRegistered('User')) return $this->rejectManager(403);

		$user = Zend_Registry::get('User');
		$client = Zend_Registry::get('Client');
		$managerSession = new Zend_Session_Namespace($manager);
		$context = $managerSession->context ?? [];
		if (($context['userid'] ?? 0) !== (int)$user['id'] || ($context['clientid'] ?? 0) !== (int)$user['clientid']) return $this->rejectManager(403);
		$module = $context['module'] ?? '';
		$controller = $context['controller'] ?? '';
		$owner = $client['modules'][$module] ?? $client['id'];
		if (($context['ownerid'] ?? 0) !== (int)$owner || ($manager === 'MediaManager' && $module !== 'admin')) return $this->rejectManager(403);
		// The folders of these modules belong to one item or contact, checked below: no other page of them opens one.
		if ($manager === 'FileManager' && in_array($module, ['items', 'contacts'], true) && !in_array([$module, $context['controller'] ?? ''], [['items', 'item'], ['contacts', 'contact']], true)) return $this->rejectManager(403);
		$permission = new DEEC_Permission($user);
		$route = new Zend_Controller_Request_Simple($context['action'] ?? '', $controller, $module);
		$controller = $permission->resolveController($route);
		if ($module === 'admin' ? empty($user['admin']) : ($permission->hasModule($module) && !$permission->hasRoutePermission($route))) return $this->rejectManager(403);
		$writable = !empty($managerSession->writable) && ($module === 'admin' || !$permission->hasModule($module) || $permission->hasPermission($module, $controller, 'edit'));
		$managerSession->writable = $writable;

		$method = $request->getMethod();
		$action = $_GET['action'] ?? '';
		if (!in_array($method, ['GET', 'HEAD', 'POST'], true) || (in_array($script, ['upload', 'execute', 'force_download'], true) && $method !== 'POST')) {
			$this->getResponse()->setHeader('Allow', in_array($script, ['upload', 'execute', 'force_download'], true) ? 'POST' : 'GET, HEAD, POST', true);
			return $this->rejectManager(405);
		}
		if ($method === 'POST') {
			$token = $request->getHeader('X-CSRF-Token') ?: ($_POST['csrf_token'] ?? '');
			if (!is_string($token) || empty($managerSession->csrf_token) || !hash_equals($managerSession->csrf_token, $token)) return $this->rejectManager(403);
		}
		$writes = in_array($script, ['upload', 'execute'], true) || ($script === 'dialog' && (isset($_POST['submit']) || isset($_POST['url']))) || ($script === 'ajax_calls' && in_array($action, ['save_img', 'extract'], true));
		if ($writes && ($method !== 'POST' || !$writable)) return $this->rejectManager(403);
		if ($script === 'ajax_calls' && $method !== 'POST' && !in_array($action, ['new_file_form', 'media_preview', 'cad_preview', 'get_file'], true)) return $this->rejectManager(405);

		$folder = trim((string)($managerSession->subfolder ?? ''), '/');
		$base = BASE_PATH . ($manager === 'FileManager' ? '/files/' : '/media/');
		if ($manager === 'FileManager' && str_starts_with($folder, 'uploads/') && $module !== 'admin'
			&& ($module !== 'users' || $controller !== 'user' || ($context['id'] ?? 0) !== (int)$user['id'] || $folder !== 'uploads/' . (new DEEC_Directory())->getShortUrl($user['clientid']) . '/users/' . (int)$user['id'])) return $this->rejectManager(403);
		if ($manager === 'FileManager' && in_array([$module, $context['controller'] ?? ''], [['items', 'item'], ['contacts', 'contact']], true)) {
			$parent = (new Contacts_Model_DbTable_Emailattachment())->getParentContext($context['id'] ?? 0, $module, $context['controller'], $writable ? 'edit' : 'view');
			if (!$parent || $parent['clientid'] !== (int)$owner || $folder !== $module . '/' . (new DEEC_Directory())->getUrl($context['id'], $parent['clientid'])) return $this->rejectManager(403);
			// Only the authorized article or contact root may be prepared before stored-file checks.
			$scope = $base . $folder;
			try { DEEC_Emailattachment::checkPath($scope); } catch (Exception $exception) { return $this->rejectManager(403); }
			if (realpath($base) !== rtrim($base, '/')) return $this->rejectManager(403);
			if (!is_dir($scope)) {
				if ($script !== 'dialog' || !$writable) return $this->rejectManager(403);
				if (!@mkdir($scope, 0775, true) && !is_dir($scope)) throw new RuntimeException('Unable to create file manager directory.');
			}
		}
		if ($folder === '' || $folder === 'uploads' || !$this->isManagerPath($base, '', $folder)) return $this->rejectManager(403);
		$managerSession->hidden_files = [];
		if ($manager === 'FileManager' && $module === 'contacts' && $controller === 'contact' && ($context['id'] ?? 0) > 0
			&& $folder === 'contacts/' . (new DEEC_Directory())->getUrl((string)$context['id'], (string)$owner)) {
			$managerSession->hidden_files = (new Contacts_Model_DbTable_Emailattachment())->getContactDocumentFilenames((int)$context['id']);
		}
		$scope = $base . $folder;
		if (!is_dir($scope)) {
			if ($script !== 'dialog' || !$writable) return $this->rejectManager(404);
			if (!mkdir($scope, 0775, true)) throw new RuntimeException('Unable to create file manager directory.');
		}
		$thumbs = BASE_PATH . '/cache/thumbs/' . ($manager === 'FileManager' ? 'files/' : 'media/') . $folder;
		DEEC_Emailattachment::checkPath($thumbs);
		if ($script === 'dialog' && !is_dir($thumbs) && !@mkdir($thumbs, 0775, true) && !is_dir($thumbs)) throw new RuntimeException('Unable to create file manager thumbnail directory.');
		foreach (['path', 'fldr', 'paths'] as $field) {
			foreach ((array)($_POST[$field] ?? []) as $path) {
				if (!is_string($path) || !$this->isManagerPath($base, $folder, $path, $writes ? 'edit' : 'view')) return $this->rejectManager(403);
			}
		}
		if (isset($_GET['file']) && (!is_string($_GET['file']) || !$this->isManagerPath($base, $folder, $_GET['file']))) return $this->rejectManager(403);
		foreach (['name', 'names'] as $field) {
			foreach ((array)($_POST[$field] ?? []) as $name) {
				// The managers send an empty name with deletions, which address their target by path alone.
				if ($name === '') continue;
				if (!is_string($name) || !DEEC_Directory::validUploadName(rawurldecode($name))) return $this->rejectManager(403);
				if (is_string($_POST['path'] ?? null) && !$this->isManagerPath($base, $folder, rtrim($_POST['path'], '/') . '/' . $name, $writes ? 'edit' : 'view')) return $this->rejectManager(403);
			}
		}
		foreach ((array)($_FILES['files']['name'] ?? []) as $key => $name) {
			if (!is_string($name) || !DEEC_Directory::validStoredUpload($name, (string)($_FILES['files']['tmp_name'][$key] ?? '')) || !is_string($_POST['fldr'] ?? null) || !$this->isManagerPath($base, $folder, rtrim($_POST['fldr'], '/') . '/' . $name, 'edit')) return $this->rejectManager(403);
		}
		if (!empty($managerSession->clipboard['path']) && !$this->isManagerPath($base, $folder, $managerSession->clipboard['path'])) unset($managerSession->clipboard, $managerSession->clipboard_action);
		if ($script === 'execute' && $action === 'paste_clipboard' && !empty($managerSession->clipboard['path'])
			&& (!is_string($_POST['path'] ?? null) || !$this->isManagerPath($base, $folder, rtrim($_POST['path'], '/') . '/' . basename($managerSession->clipboard['path']), 'edit'))) return $this->rejectManager(403);
		if ($script === 'ajax_calls' && $action === 'extract' && (!is_string($_POST['path'] ?? null) || !$this->canExtractManagerArchive($base, $folder, $_POST['path']))) return $this->rejectManager(403);
		$directories = $script === 'execute' && in_array($action, ['delete_files', 'delete_folder', 'rename_folder', 'chmod'], true) ? array_merge((array)($_POST['path'] ?? []), (array)($_POST['paths'] ?? [])) : [];
		if ($script === 'execute' && $action === 'paste_clipboard' && !empty($managerSession->clipboard['path'])) $directories[] = $managerSession->clipboard['path'];
		foreach ($directories as $path) {
			if (!is_dir($base . $path)) continue;
			$entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . $path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
			$count = 0;
			foreach ($entries as $entry) {
				$relative = substr($entry->getPathname(), strlen($base));
				$required = $action === 'delete_folder' ? 'delete' : ($action === 'paste_clipboard' && $managerSession->clipboard_action === 'copy' ? 'view' : 'edit');
				if (++$count > 1000 || !$this->isManagerPath($base, $folder, $relative, $required)) return $this->rejectManager(403);
			}
		}
		if ($script === 'dialog') {
			$relative = $_GET['fldr'] ?? ($managerSession->fldr ?? '');
			if (!is_string($relative) || !$this->isManagerPath($base, $folder, $folder . '/' . $relative) || !is_dir($scope . '/' . $relative)) $relative = '';
			$_GET['fldr'] = $managerSession->fldr = $relative;
			unset($_COOKIE['last_position']);
		}

		define('DEWAWI_FILE_MANAGER', $manager);
		$managerSession->verify = 'RESPONSIVEfilemanager';
		$directory = getcwd();
		chdir(BASE_PATH . '/library/' . $manager);
		$bufferLevel = ob_get_level();
		$download = null;
		$server = array_intersect_key($_SERVER, array_flip(['SCRIPT_FILENAME', 'SCRIPT_NAME', 'PHP_SELF']));
		$_SERVER['SCRIPT_FILENAME'] = getcwd() . '/' . $script . '.php';
		$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $request->getBaseUrl() . '/library/' . $manager . '/' . $script . '.php';
		// Legacy scripts now own the output; sent headers must not be queued for a second send.
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true)->setHeader('X-Content-Type-Options', 'nosniff', true)->sendHeaders()->clearHeaders()->clearRawHeaders();
		try {
			if (in_array($script, ['upload', 'dialog'], true) && isset($_POST['url'])) {
				try {
					if (!is_string($_POST['url'])) throw new InvalidArgumentException('Invalid download URL');
					$download = $this->getUrlDownload()->receive($_POST['url']);
					register_shutdown_function(static function () use ($download): void { if (is_file($download['path'])) unlink($download['path']); });
					if (!DEEC_Directory::validStoredUpload($download['name'], $download['path']) || !is_string($_POST['fldr'] ?? null) || !$this->isManagerPath($base, $folder, rtrim($_POST['fldr'], '/') . '/' . $download['name'], 'edit')) throw new InvalidArgumentException('Invalid downloaded file');
					define('DEWAWI_URL_UPLOAD', $download['path']);
					$_FILES['files'] = ['name' => [$download['name']], 'tmp_name' => [$download['path']], 'size' => [$download['size']], 'type' => [(new finfo(FILEINFO_MIME_TYPE))->file($download['path'])], 'error' => [UPLOAD_ERR_OK]];
					unset($_POST['url']);
				} catch (Throwable $exception) {
					error_log((string)$exception);
					$this->getResponse()->setHttpResponseCode(400)->setHeader('Content-Type', 'application/json; charset=UTF-8', true)->setBody(json_encode(['error' => 'The file could not be downloaded.']));
					return;
				}
			}
			if ($script === 'dialog') ob_start();
			require $script . '.php';
			if ($script === 'dialog') {
				while (ob_get_level() > $bufferLevel + 1) ob_end_flush();
				$html = ob_get_clean();
				$this->view->addHelperPath(dirname(__DIR__) . '/views/helpers');
				$this->view->TinyMCE($session['language'] ?? 'en');
				$scripts = '<script>window.dewawiFileManagerToken=' . json_encode($managerSession->csrf_token) . ';window.dewawiFileManagerBase=' . json_encode($request->getBaseUrl().'/library/'.$manager.'/', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script><script src="' . htmlspecialchars($request->getBaseUrl(), ENT_QUOTES, 'UTF-8') . '/js/filemanager.js?v=' . substr(hash_file('sha256', dirname(__DIR__, 2).'/js/filemanager.js'), 0, 12) . '"></script>';
				$scripts .= $this->view->headScript();
				$this->getResponse()->setBody(str_replace('</head>', $scripts . '</head>', $html));
			} else {
				while (ob_get_level() > $bufferLevel) ob_end_flush();
			}
		} finally {
			if ($download && is_file($download['path'])) unlink($download['path']);
			$_SERVER = array_replace($_SERVER, $server);
			chdir($directory);
		}
	}

	protected function rejectManager(int $status)
	{
		$json = $this->getRequest()->getActionName() === 'delete';
		$this->getResponse()->setHttpResponseCode($status)->setHeader('Content-Type', $json ? 'application/json' : 'text/plain; charset=UTF-8', true)->setHeader('Cache-Control', 'no-store', true)->setBody($json ? json_encode(['ok' => false, 'message' => 'MESSAGES_CANNOT_BE_DELETED']) : ($status === 404 ? 'Not found' : 'Access denied'));
	}

	protected function getUrlDownload(): DEEC_UrlDownload
	{
		return new DEEC_UrlDownload();
	}

	protected function isManagerPath(string $base, string $folder, string $path, string $action = 'view'): bool
	{
		$path = rawurldecode($path);
		if (strpbrk($path, "\\\0") !== false || str_starts_with($path, '/') || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) return false;
		if ($folder !== '' && $path !== $folder && !str_starts_with($path, $folder . '/')) return false;
		if ($base === BASE_PATH . '/files/' && preg_match('~^(?:documents|mail|library|import)(?:/|$)~i', $path)) return false;
		if ($action !== 'view' && $base === BASE_PATH . '/files/' && preg_match('~^items/[0-9]/[0-9]/[1-9][0-9]*/[0-9]/[0-9]/[1-9][0-9]*/technical(?:/|$)~D', $path)) return false;
		$target = $base . $path;
		try { DEEC_Emailattachment::checkPath(rtrim($target, '/')); } catch (Exception $exception) { return false; }
		if ($base === BASE_PATH . '/files/' && !is_dir($target) && preg_match('~^(contacts|items)/~', $path)
			&& !(new Contacts_Model_DbTable_Emailattachment())->canReadStoredFile('files/' . $path, $action)) return false;
		while (!file_exists($target) && !is_link($target)) $target = dirname($target);
		$real = realpath($target);
		$root = realpath($base . $folder);
		return $real !== false && $root !== false && ($real === $root || str_starts_with($real, rtrim($root, '/') . '/'));
	}

	protected function canExtractManagerArchive(string $base, string $folder, string $path): bool
	{
		if(!$this->isManagerPath($base, $folder, $path, 'edit') || !is_file($base.$path)) return false;
		$parent = dirname($path).'/'; $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
		try {
			if($extension === 'zip') {
				$zip = new ZipArchive();
				if($zip->open($base.$path, ZipArchive::RDONLY) !== true) return false;
				try {
					if($zip->numFiles > 1000) return false;
					for($i = 0; $i < $zip->numFiles; $i++) if(!$this->isArchiveEntry($base, $folder, $parent, $zip->getNameIndex($i))) return false;
				} finally { $zip->close(); }
			} elseif($extension === 'tar') {
				$archive = new PharData($base.$path); $count = 0;
				foreach(new RecursiveIteratorIterator($archive, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
					$name = substr($entry->getPathname(), strlen('phar://'.$base.$path.'/'));
					if(++$count > 1000 || $entry->isLink() || !$this->isArchiveEntry($base, $folder, $parent, $name)) return false;
				}
			}
			return true;
		} catch(Exception $e) { return false; }
	}

	// Archive entries bypass the name fixing of uploads and folder creation: every segment must be a valid upload name without
	// the markup characters '"', '<' and '>', which no Windows file name contains either.
	protected function isArchiveEntry(string $base, string $folder, string $parent, $name): bool
	{
		if(!is_string($name) || $name === '') return false;
		foreach(explode('/', rtrim($name, '/')) as $segment) if(!DEEC_Directory::validUploadName($segment) || strpbrk($segment, '"<>') !== false) return false;
		return $this->isManagerPath($base, $folder, $parent.$name, 'edit');
	}

	protected function getDbTableClass(): string
	{
		return Application_Model_DbTable_Media::class;
	}

	public function editAction()
	{
		$this->disableView();

		if (!$this->getRequest()->isXmlHttpRequest() || !$this->getRequest()->isPost()) {
			return $this->_helper->json([
				'ok' => false,
				'message' => $this->view->translate('MESSAGES_INVALID_REQUEST'),
			]);
		}

		$id = (int)$this->_getParam('id', 0);

		$mediaModel = new Application_Model_DbTable_Media();
		$media = $id > 0 ? $mediaModel->fetchRow($mediaModel->select()->where('id = ?', $id)->where('deleted = ?', 0)) : null;
		$context = $media ? $this->getMediaContext($media->module, $media->controller, (int)$media->parentid, $media->type) : null;

		if (!$context || (int)$media->clientid !== $context['clientid']) {
			return $this->_helper->json([
				'ok' => false,
				'message' => $this->view->translate('MESSAGES_RECORD_UNAVAILABLE'),
			]);
		}

		$data = [
			'title' => trim((string)$this->_getParam('title', '')),
			'description' => trim((string)$this->_getParam('description', '')),
			'target' => trim((string)$this->_getParam('target', '')),
			'ordering' => (int)$this->_getParam('ordering', 0),
			'modified' => $this->_date,
			'modifiedby' => (int)$this->_user['id'],
		];
		if ($media->type === 'download') {
			try {
				$data += $this->downloadFacts($context['clientid']);
			} catch (DomainException $exception) {
				return $this->_helper->json(['ok' => false, 'message' => $this->view->translate($exception->getMessage())]);
			}
		}

		$mediaModel->update(
			$data,
			[
				$mediaModel->getAdapter()->quoteInto('id = ?', $id),
				$mediaModel->getAdapter()->quoteInto('clientid = ?', $context['clientid']),
			]
		);

		return $this->_helper->json([
			'ok' => true,
			'id' => $id,
			'values' => $data,
		]);
	}

	public function uploadAction()
	{
		$this->disableView();

		if (!$this->getRequest()->isPost()) {
			return;
		}

		$data = $this->getRequest()->getPost();

		$module = trim((string)($data['module'] ?? ''));
		$controller = trim((string)($data['controller'] ?? ''));
		$parentId = (int)($data['parentid'] ?? 0);
		$type = trim((string)($data['type'] ?? 'image'));
		$path = trim((string)($data['path'] ?? $type), '/');
		$subfolder = trim((string)($data['subfolder'] ?? ''), '/');

		$context = $this->getMediaContext($module, $controller, $parentId, $type);
		if (!$context || $path !== $context['folder']) {
			$this->_flashMessenger->addMessage('MESSAGES_MEDIA_CONTEXT_INVALID');
			return $this->redirectBack($data, $parentId);
		}

		if (empty($_FILES['media']['name'][0])) {
			$this->_flashMessenger->addMessage('MESSAGES_UPLOAD_SELECT');
			return $this->redirectBack($data, $parentId);
		}

		$mediaPath = $this->buildClientMediaPath($context['clientid']);
		$targetPath = $path;

		if ($subfolder !== '' && $subfolder !== '0') {
			$targetPath .= '/' . $subfolder;
		}

		$uploadDir = BASE_PATH . '/media/' . $mediaPath . '/' . $targetPath . '/';
		try { DEEC_Emailattachment::checkPath(rtrim($uploadDir, '/')); } catch (Exception $exception) { return $this->rejectManager(403); }

		if (!is_dir($uploadDir)) {
			mkdir($uploadDir, 0775, true);
		}

		if (!is_writable($uploadDir)) {
			$this->_flashMessenger->addMessage('MESSAGES_DIRECTORY_IS_NOT_WRITABLE');
			return $this->redirectBack($data, $parentId);
		}

		// The media belong to the tenant of the record, also when a child tenant uploads them to a shared item.
		$mediaModel = (new Application_Model_DbTable_Media())->setClientId($context['clientid']);
		$uploaded = 0;

		foreach ($_FILES['media']['name'] as $key => $originalName) {
			if ((string)$originalName === '') {
				continue;
			}

			if ((int)($_FILES['media']['error'][$key] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
				$this->_flashMessenger->addMessage(sprintf($this->view->translate('MESSAGES_MEDIA_UPLOAD_FAILED'), $originalName));
				continue;
			}

			$fileName = $this->sanitizeFileName($originalName);
			if (!DEEC_Directory::validStoredUpload($fileName, (string)($_FILES['media']['tmp_name'][$key] ?? ''))
				|| ($type === 'image' && !str_starts_with((string)(new finfo(FILEINFO_MIME_TYPE))->file($_FILES['media']['tmp_name'][$key]), 'image/'))) {
				$this->_flashMessenger->addMessage(sprintf($this->view->translate('MESSAGES_MEDIA_FILE_INVALID'), $originalName));
				continue;
			}
			// A name still used in the old download folder stays taken, so that no older download shows the new file.
			$fileName = $this->makeUniqueFileName($uploadDir, $fileName, $path === 'downloads' ? BASE_PATH . '/media/' . $mediaPath . '/download/' . substr($targetPath, strlen($path) + 1) : null);

			$uploadFile = $uploadDir . $fileName;
			DEEC_Emailattachment::checkPath($uploadFile);
			$mediaUrl = $fileName;

			if ($subfolder !== '' && $subfolder !== '0') {
				$mediaUrl = $subfolder . '/' . $fileName;
			}

			if (!move_uploaded_file($_FILES['media']['tmp_name'][$key], $uploadFile)) {
				$this->_flashMessenger->addMessage(sprintf($this->view->translate('MESSAGES_MEDIA_UPLOAD_FAILED'), $originalName));
				continue;
			}

			$ordering = $mediaModel->getMaxOrderingByContext($module, $controller, $parentId, $type) + 1;

			$mediaModel->addMedia([
				'parentid' => $parentId,
				'module' => $module,
				'controller' => $controller,
				'type' => $type,
				'title' => $originalName,
				'url' => $mediaUrl,
				'ordering' => $ordering,
			]);

			$uploaded++;
		}

		$this->_flashMessenger->addMessage(
			$uploaded > 0 ? 'MESSAGES_MEDIA_UPLOADED' : 'MESSAGES_MEDIA_NONE'
		);

		return $this->redirectBack($data, $parentId);
	}

	// Moves a medium one place up or down among the media of the same record, type and owner (the gallery's arrows); the
	// generic sorting of DEEC_Controller_Action knows neither the record nor its owner.
	public function sortAction()
	{
		$this->disableView();
		$request = $this->getRequest();
		if (!$request->isXmlHttpRequest() || !$request->isPost()) return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_INVALID_REQUEST']);
		$id = (int)$this->_getParam('id', 0);
		$direction = $this->_getParam('direction', '');
		$mediaModel = new Application_Model_DbTable_Media();
		$media = $id > 0 && in_array($direction, ['up', 'down'], true) ? $mediaModel->fetchRow($mediaModel->select()->where('id = ?', $id)->where('deleted = ?', 0)) : null;
		$context = $media ? $this->getMediaContext($media->module, $media->controller, (int)$media->parentid, $media->type) : null;
		if (!$context || (int)$media->clientid !== $context['clientid']) return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_RECORD_UNAVAILABLE']);
		$owner = $context['clientid'];
		$adapter = $mediaModel->getAdapter();
		$adapter->beginTransaction();
		try {
			$ids = array_map('intval', $adapter->fetchCol($mediaModel->select()->from($mediaModel, ['id'])->where('clientid = ?', $owner)->where('module = ?', $media->module)
				->where('controller = ?', $media->controller)->where('parentid = ?', (int)$media->parentid)->where('type = ?', $media->type)->where('deleted = ?', 0)->order(['ordering ASC', 'id ASC'])->forUpdate()));
			$index = array_search($id, $ids, true);
			$other = $index === false ? null : $index + ($direction === 'up' ? -1 : 1);
			if ($other !== null && isset($ids[$other])) {
				[$ids[$index], $ids[$other]] = [$ids[$other], $ids[$index]];
				foreach ($ids as $position => $rowId) {
					$mediaModel->update(['ordering' => $position + 1, 'modified' => $this->_date, 'modifiedby' => (int)$this->_user['id']], [$adapter->quoteInto('id = ?', $rowId), $adapter->quoteInto('clientid = ?', $owner)]);
				}
			}
			$adapter->commit();
		} catch (Throwable $exception) {
			$adapter->rollBack();
			error_log('Media sorting failed: ' . $exception->getMessage());
			$this->getResponse()->setHttpResponseCode(500);
			return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_SORT_FAILED']);
		}
		return $this->_helper->json(['ok' => true]);
	}

	public function deleteAction()
	{
		$this->disableView();
		if (!$this->getRequest()->isPost()) {
			$this->getResponse()->setHeader('Allow', 'POST', true);
			return $this->rejectManager(405);
		}
		if (!$this->getRequest()->isXmlHttpRequest()) return $this->rejectManager(400);
		try {
			$value = $this->_getParam('id', 0);
			if (is_array($value)) throw new InvalidArgumentException('Single media ID required');
			$ids = self::normalizeDeleteIds($value);
			if (!$ids) throw new InvalidArgumentException('Media ID required');
		} catch (InvalidArgumentException $exception) { return $this->rejectManager(400); }
		$id = $ids[0];
		$mediaModel = new Application_Model_DbTable_Media();
		$media = $mediaModel->fetchRow($mediaModel->select()->where('id = ?', $id)->where('deleted = ?', 0));
		if (!$media) return $this->rejectManager(404);
		$context = $this->getMediaContext($media->module, $media->controller, (int)$media->parentid, $media->type, 'delete');
		if (!$context || (int)$media->clientid !== $context['clientid']) return $this->rejectManager(403);
		['folder' => $folder, 'clientid' => $owner] = $context;
		$path = $this->_getParam('path', '');
		if (!is_string($path) || ($path !== '' && trim($path, '/') !== $folder)) return $this->rejectManager(403);
		$mediaPath = $this->buildClientMediaPath($owner);
		$filePath = BASE_PATH . '/media/' . $mediaPath . '/' . Application_Model_DbTable_Media::fileFolder($mediaPath, $folder, $media->toArray()) . '/' . ltrim((string)$media->url, '/');
		try { DEEC_Emailattachment::checkPath($filePath); } catch (Exception $exception) { return $this->rejectManager(403); }
		$adapter = $mediaModel->getAdapter();
		$staged = null;
		$adapter->beginTransaction();
		try {
			$locked = $mediaModel->setClientId($owner)->getByIdForUpdate($id);
			if (!$locked || $locked !== $media->toArray()) throw new RuntimeException('Media changed');
			if ($this->getMediaContext($media->module, $media->controller, (int)$media->parentid, $media->type, 'delete') !== $context) throw new RuntimeException('Media access changed');
			// The file stays while another entry of its folder uses it, also one of another record kind or type (item and
			// category downloads, legacy files of items).
			$users = [];
			foreach (self::KINDS as [$module, $controller, $types]) {
				$types = array_values(array_filter($types, fn(string $type) => self::folderOf($module, $controller, $type) === $folder));
				if ($types) $users[] = $adapter->quoteInto('module = ?', $module) . ' AND ' . $adapter->quoteInto('controller = ?', $controller) . ' AND ' . $adapter->quoteInto('type IN (?)', $types);
			}
			$references = $mediaModel->fetchAll($mediaModel->select()->where('clientid = ?', $owner)->where('(' . implode(') OR (', $users) . ')')->where('url = ?', $media->url)->where('deleted = ?', 0)->forUpdate());
			if (count($references) === 1 && is_file($filePath)) {
				$staged = dirname($filePath) . '/.deleting-' . $id . '-' . bin2hex(random_bytes(16));
				if (!@rename($filePath, $staged)) throw new RuntimeException('Media could not be staged');
			}
			$mediaModel->deleteMedia($id);
			$this->reorderMedia($mediaModel, $locked);
			$adapter->commit();
		} catch (Throwable $exception) {
			try { $adapter->rollBack(); } catch (Throwable $rollback) { error_log('Media rollback failed'); }
			// Restore without replacing a path created by another writer.
			if ($staged && is_file($staged) && (!@link($staged, $filePath) || !@unlink($staged))) error_log('Media restoration failed: ' . basename($staged));
			$this->getResponse()->setHttpResponseCode(500);
			return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_CANNOT_BE_DELETED']);
		}
		if ($staged && is_file($staged) && !@unlink($staged)) error_log('Deleted media cleanup failed');
		return $this->_helper->json(['ok' => true, 'id' => $id]);
	}

	// The kind, language, revision and validity of a download as posted; empty means not stated (NULL). The language is
	// one of the tenant's languages, the kind one of the document kinds.
	protected function downloadFacts(int $clientId): array
	{
		$facts = [];
		foreach (['doctype', 'language', 'revision', 'validfrom', 'validuntil'] as $field) {
			$value = $this->_getParam($field, '');
			if (!is_string($value)) throw new DomainException('MESSAGES_INVALID_REQUEST');
			$facts[$field] = trim($value) === '' ? null : trim($value);
		}
		$languages = (new Application_Model_DbTable_Language())->setClientId($clientId)->getLanguages();
		if ($facts['doctype'] !== null && !in_array($facts['doctype'], Application_Service_Documents::DOCTYPES, true)
			|| $facts['language'] !== null && !array_key_exists($facts['language'], $languages)
			|| $facts['revision'] !== null && mb_strlen($facts['revision']) > 64) throw new DomainException('MESSAGES_INVALID_REQUEST');
		foreach (['validfrom', 'validuntil'] as $field) {
			$date = $facts[$field] === null ? null : DateTime::createFromFormat('!Y-m-d', $facts[$field]);
			if ($date === false || $date && $date->format('Y-m-d') !== $facts[$field]) throw new DomainException('MESSAGES_MEDIA_DATE_INVALID');
		}
		if ($facts['validfrom'] !== null && $facts['validuntil'] !== null && $facts['validuntil'] < $facts['validfrom']) throw new DomainException('MESSAGES_MEDIA_VALIDITY_ORDER');
		return $facts;
	}

	protected function disableView(): void
	{
		$this->_helper->viewRenderer->setNoRender();
		$this->_helper->getHelper('layout')->disableLayout();
	}

	// The folder and the tenant of the media of a record the user may $action: an item's media belong to the tenant that
	// owns the item, also for a child tenant it is shared with; shop categories and slides stay with the own tenant.
	protected function getMediaContext(string $module, string $controller, int $parentId, string $type, string $action = 'edit'): ?array
	{
		$folder = self::folderOf($module, $controller, $type);
		if (!$folder || $parentId <= 0) return null;
		if ($module === 'shops' && !empty($this->_user['admin'])) {
			$class = 'Admin_Model_DbTable_' . ucfirst($controller);
			return (new $class())->getById($parentId) ? ['folder' => $folder, 'clientid' => (int)$this->view->client['id']] : null;
		}
		if ($module === 'items') {
			$record = (new Contacts_Model_DbTable_Emailattachment())->getParentContext($parentId, $module, $controller, $action);
			return $record ? ['folder' => $folder, 'clientid' => (int)$record['clientid']] : null;
		}
		return null;
	}

	// The records with a gallery and their media types.
	private const KINDS = [['items', 'item', ['image', 'download', 'file']], ['shops', 'category', ['image', 'download']], ['shops', 'slide', ['image']]];

	// The folder of a media type of a record; types sharing a folder share its files. Downloads of items and shop
	// categories share the folder the shop publishes them from.
	protected static function folderOf(string $module, string $controller, string $type): ?string
	{
		if ($module === 'shops' && in_array($controller, ['category', 'slide'], true)) return $type === 'image' ? $controller : ($controller === 'category' && $type === 'download' ? 'downloads' : null);
		if ($module === 'items' && $controller === 'item') return $type === 'image' ? 'images' : (in_array($type, ['download', 'file'], true) ? 'downloads' : null);
		return null;
	}

	protected function buildClientMediaPath(?int $clientId = null): string
	{
		$clientId = $clientId ?? (int)$this->view->client['id'];
		$client = (string)$clientId;

		$dir1 = substr($client, 0, 1);
		$dir2 = strlen($client) > 1 ? substr($client, 1, 1) : '0';

		return $dir1 . '/' . $dir2 . '/' . $client;
	}

	protected function sanitizeFileName(string $fileName): string
	{
		$fileName = basename($fileName);
		$fileName = str_replace(['ä', 'ö', 'ü', 'Ä', 'Ö', 'Ü', 'ß'], ['ae', 'oe', 'ue', 'Ae', 'Oe', 'Ue', 'ss'], $fileName);
		$fileName = preg_replace('/[^A-Za-z0-9._-]+/', '-', $fileName);
		$fileName = trim($fileName, '-');

		return $fileName !== '' ? $fileName : 'media';
	}

	protected function makeUniqueFileName(string $uploadDir, string $fileName, ?string $legacyDir = null): string
	{
		$pathInfo = pathinfo($fileName);
		$name = $pathInfo['filename'] ?? 'media';
		$extension = isset($pathInfo['extension']) ? '.' . $pathInfo['extension'] : '';

		$uniqueName = $name . $extension;
		$counter = 1;

		while (file_exists($uploadDir . $uniqueName) || $legacyDir !== null && file_exists(rtrim($legacyDir, '/') . '/' . $uniqueName)) {
			$uniqueName = $name . '-' . $counter . $extension;
			$counter++;
		}

		return $uniqueName;
	}

	protected function reorderMedia(Application_Model_DbTable_Media $mediaModel, array $media): void
	{
		if (
			empty($media['module'])
			|| empty($media['controller'])
			|| empty($media['type'])
			|| empty($media['parentid'])
		) {
			return;
		}

		$rows = $mediaModel->getMediaByContext(
			(string)$media['module'],
			(string)$media['controller'],
			(int)$media['parentid'],
			(string)$media['type']
		);

		foreach ($rows as $index => $row) {
			$mediaModel->update(
				['ordering' => $index + 1],
				$mediaModel->getAdapter()->quoteInto('id = ?', (int)$row['id'])
			);
		}
	}

	protected function redirectBack(array $data, int $parentId)
	{
		$targetModule = isset($data['admin']) ? 'admin' : ($data['module'] ?? 'default');
		$targetController = $data['redirect_controller'] ?? $data['controller'] ?? 'index';
		$targetAction = $data['redirect_action'] ?? 'edit';

		return $this->_helper->redirector->gotoSimple(
			$targetAction,
			$targetController,
			$targetModule,
			['id' => $parentId]
		);
	}

	protected function redirectFromTarget(int $parentId)
	{
		$target = $this->_getParam('url', null);

		if ($target) {
			$url = explode('|', $target);

			if (count($url) === 3) {
				return $this->_helper->redirector->gotoSimple(
					$url[2],
					$url[1],
					$url[0],
					['id' => $parentId]
				);
			}
		}

		return $this->_helper->redirector->gotoSimple('index', 'index', 'default');
	}
}
