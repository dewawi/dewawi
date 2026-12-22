<?php

/**
 * The tenant's documents ("Unterlagen", Application_Service_Documents): folders, search, documents with their versions and the
 * original files, for readers to find and read, for managers also to file and decide. A function of the tenant of its own:
 * reachable with the permission default/documents (view: read, edit: manage) or as an administrator, without a mailbox
 * and without access to the AI.
 * Pages and downloads are GET and change nothing; every change is a POST with the session CSRF token
 * (Application_Plugin_Csrf), answered by a redirect to the folder or document, or, when a move would let staff read or
 * use more than before, by a page that asks to confirm. Files are only served through fileAction() after the check.
 */
class DocumentsController extends Zend_Controller_Action
{
	private const NOTICES = ['folder_created', 'folder_renamed', 'folder_moved', 'rules_saved', 'placed', 'moved', 'unplaced', 'details_saved', 'uploaded', 'withdrawn', 'assigned',
		'package_created', 'package_added', 'package_removed', 'package_renamed', 'package_dissolved', 'nothing'];
	private const POSTS = ['folder', 'place', 'rules', 'details', 'upload', 'import', 'withdraw', 'assign', 'packages', 'use'];
	// A folder import: entries checked at once, files and bytes sent in one part at most (also below the PHP limits).
	public const IMPORT_FILES = 5000;
	private const IMPORT_PART = 10;
	private const IMPORT_BYTES = 20971520;
	// Files served in the browser instead of downloaded: kinds the browser shows without running anything of the file.
	private const INLINE = ['application/pdf', 'image/png', 'image/jpeg', 'text/plain'];

	private ?Application_Service_Documents $documents = null;

	public function init()
	{
		// The document page is no record with an action panel: the layout keeps the full width for it.
		$action = $this->getRequest()->getActionName();
		$this->view->assign(['module' => 'default', 'controller' => 'documents', 'action' => $action === 'view' ? 'document' : $action, 'title' => $this->view->translate('DOCUMENTS')]);
		foreach (['css/documents.css' => 'appendStylesheet', 'js/document-import.js' => 'appendFile', 'js/documents.js' => 'appendFile'] as $file => $method) {
			$helper = $method === 'appendStylesheet' ? $this->view->headLink() : $this->view->headScript();
			$helper->$method($this->view->baseUrl('/' . $file) . '?v=' . substr(hash_file('sha256', APPLICATION_PATH . '/../' . $file), 0, 12));
		}
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
		$documents = Application_Service_Documents::home();
		if ($documents && $documents->page()) $this->documents = $documents;
	}

	private function documents(): Application_Service_Documents
	{
		if (!$this->documents) throw new RuntimeException('DOCSTORE_DENIED', 403);
		return $this->documents;
	}

	/** A folder (folder: an id, 0 for the documents without folder, none for the top) or the hits of a search (q). */
	public function indexAction()
	{
		try {
			$this->get();
			$documents = $this->documents();
			$query = trim((string)$this->_getParam('q', ''));
			$folder = $this->id('folder', true, 0);
			$this->view->assign(['tree' => $documents->tree(), 'unplaced' => $documents->unplaced(), 'packages' => (new Application_Service_DocumentPackages($documents->db(), $documents))->all(), 'manager' => $documents->manager(), 'query' => $query,
				'hits' => $query !== '' ? $documents->search($query) : null, 'current' => $query !== '' ? null : $documents->folder($folder), 'folderid' => $folder, 'notice' => $this->notice(), 'limits' => self::importLimits()]);
		} catch (Exception $exception) { $this->failure($exception); }
	}

	/** A document with its versions, the text read of one version (file) and where it lies. */
	public function viewAction()
	{
		try {
			$this->get();
			$documents = $this->documents();
			$document = $documents->document($this->id('id'));
			$shown = $this->id('file', true) ?? ($document['version']['id'] ?? null);
			if ($shown !== null && !in_array((int)$shown, array_map('intval', array_column($document['all'], 'id')), true)) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
			$this->view->assign(['document' => $document, 'shown' => $shown, 'pages' => $shown !== null ? $documents->pages((int)$shown) : [], 'manager' => $documents->manager(),
				'tree' => $documents->manager() ? $documents->tree() : [], 'from' => $this->id('folder', true, 0), 'notice' => $this->notice()]);
		} catch (Exception $exception) { $this->failure($exception); }
	}

	/** The original of a version: as a download, or shown in the browser (inline) for PDF, PNG, JPEG and text, sandboxed. */
	public function fileAction()
	{
		try {
			$this->get();
			$file = $this->documents()->file($this->id('id'));
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->send($file);
	}

	// A file as a download, or shown in the browser (inline=1) for PDF, PNG, JPEG and text, sandboxed.
	private function send(array $file): void
	{
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		$head = $this->getRequest()->getMethod() === 'HEAD';
		$type = strtolower($file['contenttype']);
		if ($this->_getParam('inline') !== '1' || !in_array($type, self::INLINE, true)) {
			Mail_Model_Database::download($this->getResponse(), $file['filename'], $file['content'], $head);
			return;
		}
		$fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $file['filename']);
		$this->getResponse()->setHeader('Content-Type', $type === 'text/plain' ? 'text/plain; charset=utf-8' : $type, true)
			->setHeader('Content-Disposition', 'inline; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($file['filename']), true)
			->setHeader('Content-Length', (string)strlen($file['content']), true)
			->setHeader('Content-Security-Policy', "sandbox; default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; object-src 'self'", true)
			->setHeader('X-Content-Type-Options', 'nosniff', true)
			->setHeader('Cache-Control', 'private, no-store', true)
			->setBody($head ? '' : $file['content']);
	}

	/**
	 * A package of documents (id) with the version proposed per document for a language (language: de or en, else the
	 * language of the user's interface).
	 */
	public function packageAction()
	{
		try {
			$this->get();
			$documents = $this->documents();
			$language = (string)$this->_getParam('language', '');
			if (!in_array($language, Mail_Service_Knowledge::LANGUAGES, true)) {
				$translator = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate') : null;
				$language = $translator instanceof DEEC_Translate && str_starts_with($translator->getLocale(), 'en') ? 'en' : 'de';
			}
			$packages = new Application_Service_DocumentPackages($documents->db(), $documents);
			$this->view->assign(['package' => $packages->package($this->id('id'), $language), 'manager' => $documents->manager(), 'notice' => $this->notice()]);
		} catch (Exception $exception) { $this->failure($exception); }
	}

	/**
	 * Packages (managers): op create (name, ids[]: chosen documents), add (id, ids[]), remove (id, document), rename (id,
	 * name), dissolve (id). The documents themselves stay as they are.
	 */
	public function packagesAction()
	{
		$this->change(function (Application_Service_Documents $documents): array {
			$packages = new Application_Service_DocumentPackages($documents->db(), $documents);
			$op = (string)$this->_getParam('op', '');
			$package = $op === 'add' && $this->_getParam('package') === 'new' ? null : (int)$this->id($op === 'add' ? 'package' : 'id');
			switch ($op) {
				case 'add':
					if ($package === null) return ['package' => $packages->create((string)$this->_getParam('name', ''), $this->ids()), 'notice' => 'package_created'];
					$count = $packages->add($package, $this->ids());
					return ['package' => $package, 'notice' => $count ? 'package_added' : 'nothing', 'count' => $count];
				case 'remove': $packages->remove($package, (int)$this->id('document')); return ['package' => $package, 'notice' => 'package_removed'];
				case 'rename': $packages->rename($package, (string)$this->_getParam('name', '')); return ['package' => $package, 'notice' => 'package_renamed'];
				case 'dissolve': $packages->dissolve($package); return ['folder' => null, 'notice' => 'package_dissolved'];
			}
			throw new DomainException('DOCSTORE_INVALID');
		});
	}

	/** Folders: op create (name, parent), rename (id, name), move (id, parent), rules (id and the four decisions). */
	public function folderAction()
	{
		$this->change(function (Application_Service_Documents $documents): array {
			$op = (string)$this->_getParam('op', '');
			$name = is_string($this->_getParam('name')) ? $this->_getParam('name') : '';
			switch ($op) {
				case 'create': return ['folder' => $documents->createFolder($this->id('parent', true), $name), 'notice' => 'folder_created'];
				case 'rename': $documents->renameFolder($id = $this->id('id'), $name); return ['folder' => $id, 'notice' => 'folder_renamed'];
				case 'move':
					$result = $documents->moveFolder($id = $this->id('id'), $this->id('parent', true), $this->confirmed());
					return $result['done'] ? ['folder' => $id, 'notice' => 'folder_moved'] : ['confirm' => $result['wider']];
				case 'rules':
					$result = $documents->folderRules($id = $this->id('id'), $this->values(Application_Service_Documents::DECISIONS));
					return ['folder' => $id, 'notice' => 'rules_saved', 'count' => $result['documents']];
			}
			throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		});
	}

	/** Documents (ids) into a folder as well (folder), moved from one (from), or out of one (op remove, id, folder). */
	public function placeAction()
	{
		$this->change(function (Application_Service_Documents $documents): array {
			$folder = $this->id('folder');
			if ($this->_getParam('op') === 'remove') {
				$result = $documents->unplace($id = $this->id('id'), $folder, $this->confirmed());
				return $result['done'] ? ['document' => $id, 'notice' => 'unplaced'] : ['confirm' => $result['wider']];
			}
			$from = $this->_getParam('mode') === 'move' ? $this->id('from', true) : null;
			$result = $documents->place($this->ids(), $folder, $from, $this->confirmed());
			return $result['done'] ? ['folder' => $folder, 'notice' => $from !== null ? 'moved' : 'placed'] : ['confirm' => $result['wider']];
		});
	}

	/** The own decisions of the chosen documents (ids), each 'keep' unless changed. */
	public function rulesAction()
	{
		$this->change(function (Application_Service_Documents $documents): array {
			$count = $documents->documentRules($this->ids(), $this->values(Application_Service_Documents::DECISIONS, 'keep'));
			return ['back' => true, 'notice' => $count ? 'rules_saved' : 'nothing', 'count' => $count];
		});
	}

	/** Details of the chosen documents (ids): only fields given and not empty change, unless single (one document's form). */
	public function detailsAction()
	{
		$this->change(function (Application_Service_Documents $documents): array {
			$single = $this->_getParam('single') === '1';
			$values = [];
			foreach (array_merge(['title'], Application_Service_Documents::DETAILS) as $field) {
				$value = $this->_getParam($field);
				if (is_string($value) && ($single || trim($value) !== '')) $values[$field] = $value;
			}
			$count = $documents->details($this->ids(), $values, $this->_getParam('checked') === '1');
			return ['back' => true, 'notice' => $count ? 'details_saved' : 'nothing', 'count' => $count];
		});
	}

	/**
	 * Files into a folder (folder; none: the stock without folder) without script: at most Mail_Service_Knowledge::FILES
	 * new ones at a time; the page sends more and whole folders in parts through importAction().
	 */
	public function uploadAction()
	{
		$this->change(function (Application_Service_Documents $documents): array {
			$folder = $this->id('folder', true);
			$counts = ['added' => 0, 'version' => 0, 'unchanged' => 0, 'placed' => 0, 'exists' => 0, 'unsupported' => 0, 'skipped' => 0, 'failed' => 0, 'untried' => 0];
			$files = Mail_Service_Knowledge::uploads($_FILES['files'] ?? null);
			if (!$files) return ['folder' => $folder ?? 0, 'notice' => 'nothing'];
			$problem = null;
			foreach ($files as $file) {
				$name = mb_substr(basename(str_replace('\\', '/', (string)$file['name'])), 0, 255, 'UTF-8');
				if ((int)$file['error'] === UPLOAD_ERR_NO_FILE || $name === '') continue;
				if (!empty($problem['halt'])) { $counts['untried']++; continue; }
				if ($counts['added'] + $counts['version'] >= Mail_Service_Knowledge::FILES) { $counts['skipped']++; continue; }
				try { $result = $this->stored($documents, $folder, $name, $file); }
				catch (Exception $exception) { $result = $problem = $this->importFailure($exception); }
				$counts[$result['result'] === 'skipped' ? (in_array($result['reason'], ['type', 'macros', 'defect', 'empty'], true) ? 'unsupported' : 'skipped') : $result['result']]++;
			}
			return ['folder' => $folder ?? 0, 'notice' => 'uploaded', 'counts' => array_filter($counts)] + ($problem ? ['problem' => $problem['reason'], 'ref' => $problem['ref']] : []);
		});
	}

	/**
	 * Files or a chosen folder in parts, as JSON, for managers. With op check (files: a JSON list of path, size and
	 * sha) what importing would do per file, nothing sent yet; else the posted part (files[], their paths in paths[]) is
	 * stored below folder, each file with its own result. The page needs no reload: errors come as JSON too.
	 */
	public function importAction()
	{
		$this->importRun(function (): array {
			$documents = $this->documents();
			if (!$documents->manager()) throw new RuntimeException('DOCSTORE_DENIED', 403);
			$folder = $this->id('folder', true);
			if ($this->_getParam('op') !== 'check') $documents->folderExists($folder);
			return [fn(array $entries) => $documents->preview($folder, $entries), fn(string $path, array $file) => $this->stored($documents, $folder, $path, $file, true)];
		});
	}

	/**
	 * The check (op check) or one part of an import (js/document-import.js) as JSON: $target answers the preview of the
	 * chosen files and how one posted file (path, upload) is kept. Every posted file gets exactly one result, in the
	 * order sent; after an error of all files the rest of the part is not tried.
	 * @param callable(): array{0: callable(array): array, 1: callable(string, array): array} $target
	 */
	private function importRun(callable $target)
	{
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		try {
			$this->post();
			[$preview, $store] = $target();
			if ($this->_getParam('op') === 'check') {
				$entries = json_decode((string)$this->getRequest()->getPost('files', ''), true);
				if (!is_array($entries) || !array_is_list($entries) || !$entries || count($entries) > self::IMPORT_FILES) throw new DomainException('DOCSTORE_IMPORT_TOO_MANY');
				$checked = $preview(array_map(static fn($entry) => is_array($entry) ? $entry : [], $entries));
				$counts = array_count_values(array_column($checked, 'state'));
				$parts = [];
				foreach (['new', 'version', 'unchanged', 'unclear', 'skipped'] as $state) if (!empty($counts[$state])) $parts[] = sprintf($this->view->translate('DOCSTORE_IMPORT_COUNT_' . strtoupper($state)), $counts[$state]);
				return $this->json(['summary' => implode(' · ', $parts), 'files' => array_map(fn(array $file) => ['state' => $file['state'], 'reason' => $file['reason'], 'take' => $file['take'], 'same' => $file['same'], 'text' => $this->checkText($file)], $checked)]);
			}
			$paths = $this->getRequest()->getPost('paths', []);
			$files = Mail_Service_Knowledge::uploads($_FILES['files'] ?? null);
			if (!is_array($paths) || !array_is_list($paths) || !$files || count($paths) !== count($files) || count($files) > self::IMPORT_PART) throw new DomainException('DOCSTORE_INVALID');
			$results = [];
			$halt = null;
			foreach ($files as $index => $file) {
				$path = is_string($paths[$index]) ? $paths[$index] : '';
				if ($halt !== null) $result = ['result' => 'untried'];
				else {
					try { $result = $store($path, $file); }
					catch (Exception $exception) { $result = $this->importFailure($exception); }
					if (!empty($result['halt'])) $halt = $this->resultText($result);
				}
				$results[] = ['path' => $path, 'state' => $result['result'], 'reason' => $result['reason'] ?? '', 'text' => $this->resultText($result)] + (isset($result['ref']) ? ['ref' => $result['ref']] : []);
			}
			return $this->json(['files' => $results, 'halt' => $halt]);
		} catch (DomainException $exception) {
			return $this->json(['error' => $this->view->translate(preg_match('/^DOCSTORE_[A-Z_]+$/D', $exception->getMessage()) ? $exception->getMessage() : 'DOCSTORE_INVALID')], 422);
		} catch (Exception $exception) {
			$code = $exception instanceof RuntimeException && in_array($exception->getCode(), [403, 404, 405], true) ? $exception->getCode() : 500;
			if ($code === 500) error_log('Documents import failed: ' . get_class($exception));
			if ($code === 405) $this->getResponse()->setHeader('Allow', 'POST', true);
			return $this->json(['error' => $this->view->translate([403 => 'DOCSTORE_DENIED', 500 => 'DOCSTORE_FAILED'][$code] ?? 'DOCSTORE_NOT_FOUND')], $code);
		}
	}

	/** What one part may hold, for the page: files, bytes and the size of one file, below the limits of PHP. @return array{files: int, bytes: int, size: int} */
	private static function importLimits(): array
	{
		$bytes = static function (string $value): int {
			$number = (int)$value;
			return match (strtolower(substr(trim($value), -1))) { 'g' => $number * 1073741824, 'm' => $number * 1048576, 'k' => $number * 1024, default => $number };
		};
		$post = $bytes((string)ini_get('post_max_size'));
		$file = $bytes((string)ini_get('upload_max_filesize'));
		$uploads = (int)ini_get('max_file_uploads');
		// Room for the other fields and the multipart framing.
		$part = min(self::IMPORT_BYTES, $post > 0 ? $post - 65536 : self::IMPORT_BYTES);
		return ['files' => max(1, min(self::IMPORT_PART, $uploads > 0 ? $uploads : self::IMPORT_PART)), 'bytes' => max(1, $part), 'size' => max(1, min(Mail_Service_Text::SIZE, $file > 0 ? $file : Mail_Service_Text::SIZE, $part))];
	}

	// Stores one uploaded file ($name: its name, or with $path its path in the chosen folder).
	private function stored(Application_Service_Documents $documents, ?int $folder, string $name, array $file, bool $path = false): array
	{
		return self::posted($file, function (string $bytes) use ($documents, $folder, $name, $file, $path): array {
			if ($path) {
				try { return $documents->import($folder, $name, (string)$file['type'], $bytes); }
				catch (DomainException $exception) { return ['result' => 'skipped', 'reason' => $exception->getMessage() === 'DOCSTORE_DEPTH' ? 'path' : 'folder']; }
			}
			$format = Mail_Service_Text::format($name, (string)$file['type'], $bytes);
			return isset($format['reason']) ? ['result' => 'skipped', 'reason' => $format['reason']] : $documents->add($name, Mail_Service_Text::FORMATS[$format['kind']][0], $bytes, $format['kind'], $folder);
		});
	}

	// The bytes of one posted file handed to $keep, or why they are not taken: too large (size) or not arrived (lost).
	private static function posted(array $file, callable $keep): array
	{
		$error = (int)$file['error'];
		if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int)$file['size'] > Mail_Service_Text::SIZE) return ['result' => 'skipped', 'reason' => 'size'];
		if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) return ['result' => 'skipped', 'reason' => 'lost'];
		return $keep((string)file_get_contents((string)$file['tmp_name'], false, null, 0, Mail_Service_Text::SIZE + 1));
	}

	// One line per checked file: what will happen, or why it is not taken.
	private function checkText(array $file): string
	{
		$text = $this->view->translate('DOCSTORE_IMPORT_' . strtoupper($file['state']) . ($file['reason'] !== '' ? '_' . strtoupper($file['reason']) : ''));
		return $file['where'] !== '' ? sprintf($text, $file['where']) : $text;
	}

	/**
	 * A file that could not be kept, as a result (failed, reason: storage, conflict, database, data, internal, denied,
	 * gone; ref; halt: the error concerns all files, the rest is not tried). Logged for the operator with the reference,
	 * the step and the class only: no content, names, paths, SQL or messages.
	 */
	private function importFailure(Exception $exception): array
	{
		if ($exception instanceof RuntimeException && in_array($exception->getCode(), [403, 404], true)) return ['result' => 'failed', 'reason' => $exception->getCode() === 403 ? 'denied' : 'gone', 'halt' => true];
		$previous = $exception->getPrevious();
		$cause = $sqlstate = '';
		if ($exception->getMessage() === 'DOCSTORE_STORAGE') {
			[$step, $class] = ['store', $previous && $previous->getMessage() === 'STORAGE_CONFLICT' ? 'conflict' : 'storage'];
			$cause = [DEEC_Storage::PATH => 'path', DEEC_Storage::DIRECTORY => 'directory', DEEC_Storage::WRITE => 'write', DEEC_Storage::LINK => 'link'][$previous ? $previous->getCode() : 0] ?? '';
		} elseif ($exception->getMessage() === 'DOCSTORE_DATABASE') {
			for ($error = $previous; $error && $sqlstate === ''; $error = $error->getPrevious()) {
				if ($error instanceof PDOException) $sqlstate = (string)($error->errorInfo[0] ?? $error->getCode());
			}
			if (!preg_match('/^[0-9A-Z]{5}$/D', $sqlstate)) $sqlstate = '';
			// Data a column does not take or a broken relation concern this file only.
			[$step, $class] = ['record', in_array(substr($sqlstate, 0, 2), ['22', '23'], true) ? 'data' : 'database'];
		} else [$step, $class] = ['process', 'internal'];
		$ref = bin2hex(random_bytes(4));
		error_log('Documents import of a file failed: ref=' . $ref . ' step=' . $step . ' class=' . $class . ($cause !== '' ? ' cause=' . $cause : '') . ($sqlstate !== '' ? ' sqlstate=' . $sqlstate : '') . ' type=' . get_class($previous ?? $exception));
		return ['result' => 'failed', 'reason' => $class, 'ref' => $ref, 'halt' => in_array($class, ['storage', 'database'], true)];
	}

	// One line per stored file: its result with what was read, or why it was not taken.
	private function resultText(array $result): string
	{
		if ($result['result'] === 'untried') return $this->view->translate('DOCSTORE_IMPORT_UNTRIED');
		if ($result['result'] === 'failed') return sprintf($this->view->translate('DOCSTORE_IMPORT_FAILED_' . strtoupper($result['reason'])), $result['ref'] ?? '');
		if ($result['result'] === 'skipped') return $this->view->translate('DOCSTORE_IMPORT_SKIPPED_' . strtoupper($result['reason']));
		$text = $this->view->translate('DOCSTORE_IMPORT_DONE_' . strtoupper($result['result']));
		if (!in_array($result['result'], ['added', 'version'], true)) return $text;
		return $text . ' · ' . $this->view->translate(in_array($result['status'], ['ok', 'partial'], true) ? 'DOCSTORE_IMPORT_READ' : 'DOCSTORE_TEXT_' . strtoupper($result['status']));
	}

	private function json(array $data, int $code = 200): void
	{
		$this->getResponse()->setHttpResponseCode($code)->setHeader('Content-Type', 'application/json; charset=utf-8', true)
			->setBody(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}

	/** Withdraws a version for good (id, revision the page showed, confirm). */
	public function withdrawAction()
	{
		$this->change(function (Application_Service_Documents $documents): array {
			if ($this->_getParam('confirm') !== '1') throw new DomainException('DOCSTORE_CONFIRM');
			$knowledge = new Mail_Service_Knowledge($documents->db(), $documents->clientId(), $documents->userId());
			$knowledge->withdraw($this->id('id'), $this->id('revision', false, 0));
			return ['back' => true, 'notice' => 'withdrawn'];
		});
	}

	/** Makes a version (id) a version of another document (target). */
	public function assignAction()
	{
		$this->change(function (Application_Service_Documents $documents): array {
			$result = $documents->assign($this->id('id'), $target = $this->id('target'), $this->confirmed());
			return $result['done'] ? ['document' => $target, 'notice' => 'assigned'] : ['confirm' => $result['wider']];
		});
	}

	// Runs a manager's change and returns to the page with a notice, or shows what has to be confirmed.
	private function change(callable $change): void
	{
		try {
			$this->post();
			$documents = $this->documents();
			if (!$documents->manager()) throw new RuntimeException('DOCSTORE_DENIED', 403);
			$result = $change($documents);
		} catch (DomainException $exception) {
			$result = ['back' => true, 'notice' => 'error', 'error' => preg_match('/^[A-Z_]+$/D', $exception->getMessage()) ? $exception->getMessage() : 'DOCSTORE_INVALID'];
		} catch (Exception $exception) { $this->failure($exception); return; }
		if (isset($result['confirm'])) {
			$this->view->assign(['wider' => $result['confirm'], 'post' => $this->repost(), 'target' => $this->getRequest()->getActionName(), 'back' => $this->back()]);
			$this->_helper->viewRenderer->setRender('confirm');
			return;
		}
		$query = array_filter(['notice' => $result['notice'], 'error' => $result['error'] ?? null, 'count' => isset($result['count']) ? (string)$result['count'] : null,
			'counts' => isset($result['counts']) ? http_build_query($result['counts']) : null, 'problem' => $result['problem'] ?? null, 'ref' => $result['ref'] ?? null], static fn($value) => $value !== null);
		if (isset($result['document'])) $url = $this->view->url(['controller' => 'documents', 'action' => 'view', 'id' => $result['document']], 'default', true);
		elseif (isset($result['package'])) $url = $this->view->url(['controller' => 'documents', 'action' => 'package', 'id' => $result['package']], 'default', true);
		elseif (array_key_exists('folder', $result) && $result['folder'] === null) $url = $this->view->url(['controller' => 'documents', 'action' => 'index'], 'default', true);
		elseif (isset($result['folder'])) $url = $this->view->url(['controller' => 'documents', 'action' => 'index'], 'default', true) . '?folder=' . (int)$result['folder'] . '&';
		else $url = $this->back();
		$this->_helper->redirector->gotoUrl($url . (str_contains($url, '?') ? (str_ends_with($url, '&') ? '' : '&') : '?') . http_build_query($query), ['prependBase' => false]);
	}

	/**
	 * The documents of a record (record: module/controller of Application_Service_RecordDocuments::RECORDS, recordid) as a
	 * block for its mask: what the user sees of it, adding from the documents or by upload, removing. Loaded and changed
	 * in the page (no layout); every request names its record, so several records open in tabs do not mix.
	 */
	public function recordAction()
	{
		try {
			$this->get();
			$this->partial();
			$this->showRecord($this->record(), null);
		} catch (Exception $exception) { $this->partialFailure($exception); }
	}

	/**
	 * The choice from the documents for a record: a folder (folder: an id, 0 without folder, none the top), the hits of a
	 * search (q), the documents that fit the record (related=1) or the packages; documents used there already are marked.
	 */
	public function pickAction()
	{
		try {
			$this->get();
			$this->partial();
			$record = $this->record();
			$library = $record->library();
			if (!$library || !$record->may('upload')) throw new RuntimeException('DOCSTORE_DENIED', 403);
			$query = trim((string)$this->_getParam('q', ''));
			$folder = $this->id('folder', true, 0);
			$related = $this->_getParam('related') === '1';
			$current = $query === '' && !$related ? $library->folder($folder) : null;
			$documents = $current ? $current['documents'] : ($query !== '' ? $library->search($query) : array_filter($record->related()['documents']));
			$this->view->assign(['recordKey' => $record->record(), 'recordId' => (int)$this->_getParam('recordid'), 'query' => $query, 'folderid' => $folder, 'related' => $related,
				'current' => $current, 'documents' => array_values($documents), 'tree' => $library->tree(), 'unplaced' => $library->unplaced(),
				'packages' => (new Application_Service_DocumentPackages($library->db(), $library))->all(), 'used' => array_column($record->all()['items'], 'document')]);
		} catch (Exception $exception) { $this->partialFailure($exception); }
	}

	/**
	 * Changes the documents of a record (POST, CSRF token): op attach (ids, fixed: keep the version), package (id: its
	 * documents), upload (files) or remove (use). Answers with the block again and what was done. Files or a whole
	 * folder are checked (op check) and sent in parts (op import) as on the documents page, answered as JSON.
	 */
	public function useAction()
	{
		$op = (string)$this->_getParam('op', '');
		if (in_array($op, ['check', 'import'], true)) {
			$this->importRun(function (): array {
				$record = $this->record('upload');
				return [fn(array $entries) => $record->preview($entries), fn(string $path, array $file) => self::posted($file, fn(string $bytes) => $record->upload($path, (string)$file['type'], $bytes))];
			});
			return;
		}
		try {
			$this->post();
			$this->partial();
			// Removing is decided per document (RecordDocuments::remove()).
			$record = $this->record($op === 'remove' ? 'view' : 'upload');
			$counts = [];
			switch ($op) {
				case 'attach': $counts = self::available($record->attach($this->ids(), $this->_getParam('fixed') === '1')); break;
				case 'package':
					$library = $record->library();
					if (!$library) throw new RuntimeException('DOCSTORE_DENIED', 403);
					$package = (new Application_Service_DocumentPackages($library->db(), $library))->package($this->id('id'), null);
					$counts = self::available($record->attach(array_map(static fn(array $item) => (int)$item['document']['id'], $package['items'])));
					break;
				case 'upload':
					$files = Mail_Service_Knowledge::uploads($_FILES['files'] ?? null);
					if (!$files) throw new DomainException('DOCSTORE_NONE_CHOSEN');
					foreach (array_slice($files, 0, Application_Service_RecordDocuments::FILES) as $file) {
						$result = self::posted($file, fn(string $bytes) => $record->upload((string)$file['name'], (string)$file['type'], $bytes));
						$key = $result['result'] === 'version' ? 'version' : ($result['result'] === 'added' ? 'added' : ($result['result'] === 'unchanged' ? 'unchanged' : 'skipped'));
						$counts[$key] = ($counts[$key] ?? 0) + 1;
					}
					$counts['skipped'] = ($counts['skipped'] ?? 0) + max(0, count($files) - Application_Service_RecordDocuments::FILES);
					break;
				case 'remove': $counts = [$record->remove($this->id('use')) => 1]; break;
				default: throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
			}
			$this->showRecord($record, ['op' => $op, 'counts' => array_filter($counts)]);
		} catch (DomainException $exception) {
			$this->showRecord($this->record(), ['op' => 'error', 'error' => preg_match('/^DOCSTORE_[A-Z_]+$/D', $exception->getMessage()) ? $exception->getMessage() : 'DOCSTORE_INVALID']);
		} catch (Exception $exception) { $this->partialFailure($exception); }
	}

	/** A file of a record's documents (use; version: one of its versions) as a download or shown (inline=1). */
	public function usefileAction()
	{
		try {
			$this->get();
			$file = $this->record()->file($this->id('use'), $this->id('version', true));
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->send($file);
	}

	// Documents skipped when used at a record are not available to the user (not read, or withdrawn).
	private static function available(array $counts): array
	{
		return ['added' => $counts['added'], 'present' => $counts['present'], 'unavailable' => $counts['skipped']];
	}

	// The record a request names (record, recordid) for an action of it (view, upload, delete); 404 when the user may not.
	private function record(string $action = 'view'): Application_Service_RecordDocuments
	{
		[$module, $controller] = array_pad(explode('/', (string)$this->_getParam('record', ''), 2), 2, '');
		$record = Application_Service_RecordDocuments::open($module, $controller, $this->id('recordid'), 'view');
		if (!$record) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		if ($action !== 'view' && !$record->may($action)) throw new RuntimeException('DOCSTORE_DENIED', 403);
		return $record;
	}

	private function showRecord(Application_Service_RecordDocuments $record, ?array $notice): void
	{
		$this->view->assign(['recordKey' => $record->record(), 'recordId' => (int)$this->_getParam('recordid'), 'list' => $record->all(), 'canAdd' => $record->may('upload'),
			'library' => $record->library() !== null, 'related' => $record->may('upload') && $record->library() !== null && $record->related()['documents'] !== [], 'notice' => $notice, 'limits' => self::importLimits()]);
		$this->_helper->viewRenderer->setRender('record');
	}

	// A part of a page: without layout, never cached.
	private function partial(): void
	{
		$this->_helper->layout->disableLayout();
	}

	private function partialFailure(Throwable $exception): void
	{
		$this->failure($exception);
		$this->_helper->layout->disableLayout();
		$this->view->documentsPartial = true;
	}

	// The page a form came from (back, a path of this module only), else the top of the documents.
	private function back(): string
	{
		$back = (string)$this->_getParam('back', '');
		$base = $this->view->url(['controller' => 'documents', 'action' => 'index'], 'default', true);
		$root = substr($base, 0, (int)strpos($base, '/documents'));
		return preg_match('#^/documents(?:/(?:index|view/id/\d+|package/id/\d+))?(?:\?(?:folder=\d+|q=[^&\#]*|file=\d+|language=[a-z]{2}|&)*)?$#D', $back) ? $root . $back : $base;
	}

	// The posted fields again (no token: the page adds its own), for the confirmation form.
	private function repost(): array
	{
		$post = $this->getRequest()->getPost();
		unset($post['_csrf'], $post['confirm']);
		return array_filter($post, static fn($value) => is_string($value) || is_array($value) && !array_filter($value, static fn($item) => !is_string($item)));
	}

	private function confirmed(): bool { return $this->_getParam('confirm') === '1'; }

	// The chosen decisions; a missing one counts as $missing.
	private function values(array $fields, ?string $missing = null): array
	{
		$values = [];
		foreach ($fields as $field) {
			$value = $this->getRequest()->getPost($field);
			if (is_string($value)) $values[$field] = $value;
			elseif ($missing !== null) $values[$field] = $missing;
		}
		return $values;
	}

	/** @return int[] */
	private function ids(): array
	{
		$ids = $this->getRequest()->getPost('ids', []);
		if (!is_array($ids)) $ids = [$ids];
		$valid = array_filter(array_map(static fn($id) => is_string($id) ? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) : false, $ids), static fn($id) => $id !== false);
		if (!$valid) throw new DomainException('DOCSTORE_NONE_CHOSEN');
		return array_values($valid);
	}

	private function notice(): ?array
	{
		$notice = (string)$this->_getParam('notice', '');
		if ($notice === 'error') {
			$error = (string)$this->_getParam('error', '');
			// The text of an error: of the documents, or of the company knowledge for a withdrawal (Mail_Service_Knowledge).
			return ['type' => 'error', 'key' => preg_match('/^DOCSTORE_[A-Z_]+$/D', $error) ? $error : (preg_match('/^KNOWLEDGE_[A-Z_]+$/D', $error) ? 'MAIL_' . $error : 'DOCSTORE_INVALID')];
		}
		if (!in_array($notice, self::NOTICES, true)) return null;
		parse_str((string)$this->_getParam('counts', ''), $counts);
		$problem = (string)$this->_getParam('problem', '');
		$problem = in_array($problem, ['storage', 'conflict', 'database', 'data', 'internal', 'denied', 'gone'], true) ? sprintf($this->view->translate('DOCSTORE_IMPORT_FAILED_' . strtoupper($problem)), preg_replace('/[^a-f0-9]/', '', substr((string)$this->_getParam('ref', ''), 0, 8))) : null;
		return ['type' => $notice === 'nothing' ? 'info' : ($problem !== null ? 'danger' : 'success'), 'key' => $notice, 'count' => (int)$this->_getParam('count', 0), 'problem' => $problem,
			'counts' => array_map('intval', array_intersect_key(is_array($counts) ? $counts : [], array_flip(['added', 'version', 'unchanged', 'placed', 'exists', 'unsupported', 'skipped', 'failed', 'untried'])))];
	}

	private function get(): void
	{
		if (!in_array($this->getRequest()->getMethod(), ['GET', 'HEAD'], true)) throw new RuntimeException('DOCSTORE_NOT_FOUND', 405);
	}

	private function post(): void
	{
		if (!$this->getRequest()->isPost()) throw new RuntimeException('DOCSTORE_NOT_FOUND', 405);
	}

	private function id(string $name, bool $optional = false, int $min = 1): ?int
	{
		$value = $this->_getParam($name);
		if ($optional && ($value === null || $value === '')) return null;
		$id = is_scalar($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => 2147483647]]) : false;
		if ($id === false) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		return $id;
	}

	// A failure the actions do not catch themselves: the tables missing before the update are answered as unavailable.
	public function dispatch($action)
	{
		try {
			parent::dispatch($action);
		} catch (Zend_Db_Exception | PDOException $exception) {
			if (!Application_Service_Documents::pending($exception)) throw $exception;
			$this->failure($exception);
			if ($this->getRequest()->isXmlHttpRequest()) $this->_helper->layout->disableLayout();
			$this->getResponse()->setBody($this->view->render('documents/error.phtml'));
		}
	}

	private function failure(Throwable $exception): void
	{
		$pending = Application_Service_Documents::pending($exception);
		$code = $pending ? 503 : ($exception instanceof RuntimeException && in_array($exception->getCode(), [403, 404, 405, 409], true) ? $exception->getCode() : 500);
		if ($code === 500) error_log('Documents failed: ' . get_class($exception));
		$this->getResponse()->setHttpResponseCode($code);
		if ($code === 405) $this->getResponse()->setHeader('Allow', in_array($this->getRequest()->getActionName(), self::POSTS, true) ? 'POST' : 'GET, HEAD', true);
		if ($pending) $this->getResponse()->setHeader('Retry-After', '60', true)->setHeader('Cache-Control', 'no-store', true);
		$this->view->documentsPending = $pending;
		// The account that may run the update (admin/updates).
		$this->view->documentsUpdate = $pending && DEEC_SystemOperator::updatesAllowed();
		$this->view->documentsError = $this->view->translate([403 => 'DOCSTORE_DENIED', 500 => 'DOCSTORE_FAILED', 503 => 'DOCSTORE_UPDATE_PENDING'][$code] ?? 'DOCSTORE_NOT_FOUND');
		// Without access the way back to the overview would only lead here again.
		$this->view->documentsBack = $this->documents !== null;
		$this->_helper->viewRenderer->setRender('error');
	}
}
