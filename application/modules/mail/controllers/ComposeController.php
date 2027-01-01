<?php

/**
 * Writing, answering and forwarding email (Mail_Service_Compose, Mail_Service_Send): the author's private drafts, the
 * editor and the attempts. Every change is a POST with the session CSRF token (Application_Plugin_Csrf); the pages
 * (index, edit, view) change nothing.
 */
class Mail_ComposeController extends Zend_Controller_Action
{
	private const NOTICES = ['saved', 'discarded', 'uploaded', 'unfiled', 'conflict', 'closed', 'again', 'resend', 'copied', 'adopted', 'attached', 'renewed'];
	private const POSTS = ['save', 'upload', 'attach', 'renew', 'unfile', 'discard', 'adopt', 'send', 'again', 'copy', 'contacts', 'hints'];

	private ?Mail_Service_Compose $compose = null;
	private ?Application_Service_Documents $documents = null;
	private ?Mail_Model_Inbox $inbox = null;

	public function init()
	{
		$this->view->assign(['module' => 'mail', 'controller' => 'compose', 'action' => $this->getRequest()->getActionName(), 'title' => $this->view->translate('MAIL_COMPOSE'),
			'user' => Zend_Registry::get('User')]);
		$this->view->headLink()->appendStylesheet($this->view->baseUrl('/css/mail.css') . '?v=' . substr(hash_file('sha256', APPLICATION_PATH . '/../css/mail.css'), 0, 12));
		$this->view->headScript()->appendFile($this->view->baseUrl('/js/mail.js') . '?v=' . substr(hash_file('sha256', APPLICATION_PATH . '/../js/mail.js'), 0, 12));
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
		try { $this->compose = new Mail_Service_Compose(); } catch (RuntimeException $exception) { $this->compose = null; }
	}

	private function compose(): Mail_Service_Compose
	{
		if (!$this->compose) throw new RuntimeException('MAIL_DENIED', 403);
		return $this->compose;
	}

	private function post(): void
	{
		if (!$this->getRequest()->isPost()) throw new RuntimeException('MAIL_NOT_FOUND', 405);
	}

	private function id(string $name, bool $optional = false, int $min = 1): ?int
	{
		$value = $this->_getParam($name);
		if ($optional && ($value === null || $value === '')) return null;
		$id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => 2147483647]]);
		if ($id === false) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		return $id;
	}

	/** Own open drafts and the latest attempts. */
	public function indexAction()
	{
		try {
			$compose = $this->compose();
			$notice = (string)$this->_getParam('notice', '');
			$send = new Mail_Service_Send($compose);
			// Both lists page independently; each link keeps the other list's page.
			$drafts = $this->pages('page', $compose->draftCount(), Mail_Service_Compose::DRAFTS_PAGE);
			$sends = $this->pages('sent', $send->sentCount(), Mail_Service_Send::RECENT_PAGE);
			$this->view->assign(['drafts' => $compose->drafts('open', $drafts['page']), 'sends' => $send->recent($sends['page']), 'draftpages' => $drafts, 'sendpages' => $sends,
				'identities' => $compose->identities(), 'zone' => $this->zone(), 'notice' => in_array($notice, self::NOTICES, true) ? $notice : null]);
		} catch (Exception $exception) { $this->failure($exception); }
	}

	// Page of a list from its parameter, within the existing pages; total and number of pages for the navigation.
	private function pages(string $name, int $total, int $size): array
	{
		$pages = max(1, (int)ceil($total / $size));
		$page = filter_var($this->_getParam($name, 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
		return ['page' => min($page, $pages), 'pages' => $pages, 'total' => $total];
	}

	/**
	 * The editor: an own draft (id), or a new message (kind new, reply, replyall or forward of source). A new one is
	 * stored with the author's first change only; until then nothing exists.
	 */
	public function editAction()
	{
		try {
			$compose = $this->compose();
			$id = $this->id('id', true);
			if ($id !== null) {
				$draft = $compose->draft($id);
				if ($draft['state'] === 'sending' || $draft['state'] === 'sent') {
					$send = $compose->db()->fetchOne('SELECT id FROM mailsend WHERE clientid = ? AND draftid = ? AND userid = ? ORDER BY id DESC LIMIT 1', [$compose->clientId(), $id, $compose->userId()]);
					if ($send !== false) return $this->go('view', ['id' => (int)$send]);
				}
				if ($draft['state'] === 'discarded') return $this->go('index', ['notice' => 'closed']);
				if ($draft['state'] !== 'open') throw new RuntimeException('MAIL_NOT_FOUND', 404);
				// The original is no longer readable (membership or folder withdrawn): only the author's own text and files are shown.
				if ($draft['sourceid'] !== null && !$compose->readable($id)) {
					$this->view->assign(['draft' => $draft, 'own' => Mail_Service_Compose::ownText((string)$draft['body']), 'files' => array_values(array_filter($draft['files'], fn(array $file) => $file['mailattachmentid'] === null)),
						'error' => $this->error()]);
					return $this->_helper->viewRenderer->setScriptAction('orphan');
				}
				$draft['identity'] = Mail_Service_Compose::identityKey($draft);
			} else {
				$kind = (string)$this->_getParam('kind', 'new');
				$sourceId = $this->id('source', $kind === 'new');
				try {
					$values = $compose->prefill($kind, $sourceId, is_string($this->_getParam('identity')) ? $this->_getParam('identity') : null);
				} catch (RuntimeException $exception) {
					if ($exception->getMessage() !== 'MAIL_COMPOSE_DENIED') throw $exception;
					return $this->denied($compose->allowed($kind, $sourceId !== null ? $compose->source($sourceId) : null));
				}
				// The editor's key for this message (Mail_Service_Compose::claim()): every request before the id is known names it.
				$draft = ['id' => 0, 'revision' => 0, 'token' => Mail_Service_Compose::token(), 'files' => [], 'state' => 'open', 'targets' => null] + $values;
				// Answers already sent when the editor opens; one sent later (also before the first save) needs the author's follow-up.
				if ($draft['sourceid'] !== null) $draft['seen'] = $compose->latest((int)$draft['sourceid']);
			}
			$source = $draft['sourceid'] !== null ? $compose->source((int)$draft['sourceid']) : null;
			$identities = $compose->allowed((string)$draft['kind'], $source);
			$linkable = array_values(array_filter(array_map(fn(array $identity) => $compose->linkable($identity['mailboxid']) ? $identity['key'] : null, $identities)));
			$this->view->assign(['draft' => $draft, 'source' => $source, 'identities' => $identities, 'linkable' => $linkable, 'targets' => $this->targets($draft, $source),
				'forwardable' => $id === null && $draft['kind'] === 'forward' ? $compose->forwardable($source) : [], 'replies' => $source ? Mail_Service_Send::replies($compose->db(), $compose->clientId(), (int)$source['id']) : [],
				'notice' => $this->notice(), 'error' => $this->error(), 'self' => $compose->userId(), 'hints' => $this->hints($compose->notices($draft)),
				// A suggestion taken into this draft whose sources were withdrawn or changed since: the text stays, a review is asked for.
				'stale' => $id !== null && (new Mail_Service_Suggest($compose->db()))->stale($id),
				// A prepared reply taken into this draft: the way to the next one (M4-3).
				'nextPrepared' => $id !== null ? $this->nextPrepared($id) : null, 'carry' => $this->carried(),
				// Documents: the choice for readers of them, and per attached document whether it can still be sent as attached.
				'documents' => $this->documents()->reader(), 'documentStates' => $this->documentStates($draft['files']),
				'documentLanguage' => str_starts_with((string)Zend_Registry::get('Zend_Locale'), 'en') ? 'en' : 'de']);
		} catch (Exception $exception) { $this->failure($exception); }
	}

	// After a reply prepared for this user was taken into draft $draftId: the next message with one ready (Mail_Model_Inbox::
	// nextPrepared()), so a backlog can be worked through one after the other; null otherwise or when none is left.
	private function nextPrepared(int $draftId): ?int
	{
		$compose = $this->compose();
		$taken = $compose->db()->fetchOne('SELECT mailmessageid FROM mailsuggest WHERE clientid = ? AND userid = ? AND draftid = ? AND origin IS NOT NULL', [$compose->clientId(), $compose->userId(), $draftId]);
		return $taken !== false ? $this->inbox()->nextPrepared((int)$taken, $this->zone()) : null;
	}

	// One inbox model per request, so the place and the next message check the membership once.
	private function inbox(): Mail_Model_Inbox
	{
		return $this->inbox ??= new Mail_Model_Inbox();
	}

	/**
	 * The open view a message was answered from (reply, reply all, forward on its page opened there, with the place of its
	 * row, pos): its context as Mail_Model_Inbox::context() validates it, from the address of each step of the editor and
	 * of the attempt, checked again on each use and never stored. The ERP object of a message opened from there is left
	 * out, so it never becomes a link target of the draft. Empty without such a place, and then without a query, as for
	 * any other list. $list receives the place and filter as validated.
	 */
	private function carried(?array &$list = null): array
	{
		$query = $this->getRequest()->getQuery();
		$context = ($query['view'] ?? null) === 'open' && isset($query['pos']) ? $this->inbox()->context($query, $list) : [];
		return isset($context['pos']) ? array_diff_key($context, ['origin' => 1, 'back' => 1]) : [];
	}

	// Per attached document (draft file id) its state now and, when a newer version replaces it, that version.
	private function documentStates(array $files): array
	{
		$states = [];
		foreach ($files as $file) {
			if ($file['knowledgefileid'] === null) continue;
			$checked = $this->documents()->sendable((int)$file['knowledgefileid'], (int)$file['knowledgerevision']);
			$states[(int)$file['id']] = ['state' => $checked['state'], 'version' => $checked['version'], 'replacement' => $checked['replacement'] !== null ? $this->documents()->sendable($checked['replacement'])['version'] : null];
		}
		return $states;
	}

	/**
	 * Assignments the author can choose for the sent message: those already chosen, the source message's assignments
	 * as suggestions (never chosen in advance: an answer belongs to its conversation without them) and the ERP object
	 * the editor was opened from, chosen in advance. Only objects the user may see.
	 */
	private function targets(array $draft, ?array $source): array
	{
		$links = new Mail_Service_Links($this->compose()->db());
		$chosen = Mail_Service_Links::keys(array_filter(explode(',', (string)$draft['targets'])));
		$offered = $chosen;
		if ($source) foreach ($links->links((int)$source['id'])['targets'] as $target) $offered[] = [$target['type'], (int)$target['id']];
		$origin = $this->_getParam('origin');
		if ((int)$draft['id'] === 0 && is_string($origin) && ($key = Mail_Service_Links::keys([$origin]))) [$offered[], $chosen[]] = [$key[0], $key[0]];
		$visible = $links->targets(array_map(fn(array $key) => [$key[0], $links->owner($key[0]), $key[1]], $offered));
		$chosen = array_map(fn(array $key) => $key[0] . ':' . $key[1], $chosen);
		return array_map(fn(array $target) => $target + ['key' => $target['type'] . ':' . $target['id'], 'chosen' => in_array($target['type'] . ':' . $target['id'], $chosen, true)], array_values($visible));
	}

	// Input of the editor form (the same fields for saving and sending).
	private function input(): array
	{
		$post = $this->getRequest()->getPost();
		$input = array_intersect_key($post, array_flip(['kind', 'sourceid', 'seen', 'identity', 'recipients', 'cc', 'bcc', 'subject', 'body']));
		$input['targets'] = is_array($post['targets'] ?? null) ? array_values(array_filter($post['targets'], 'is_string')) : [];
		return $input;
	}

	/**
	 * Saves the editor (autosave and the save button). Scripts receive the new id and revision; a stale revision (other
	 * window, late response) is answered with 409 and never overwrites the newer state.
	 */
	public function saveAction()
	{
		try {
			$this->post();
			$id = $this->id('id', false, 0);
			$input = $this->input();
			$stored = null;
			if ($id === 0 && Mail_Service_Compose::blank($input)) $result = ['id' => 0, 'revision' => 0];
			elseif ($id === 0) { [$created, $revision, $stored] = $this->stored(); $result = ['id' => $created, 'revision' => $revision]; }
			else $result = $this->compose()->save($id, (int)$this->id('revision', false, 0), $input);
		} catch (Exception $exception) { return $this->draftFailure($exception); }
		// The editor's message was sent or discarded meanwhile: scripts stop (a different state is kept as a new draft).
		if ($stored === 'closed' || $stored === 'copied') {
			if ($this->getRequest()->isXmlHttpRequest()) return $this->draftFailure(new RuntimeException($stored === 'closed' ? 'MAIL_DRAFT_CLOSED' : 'MAIL_DRAFT_CONFLICT', $stored === 'closed' ? 410 : 409));
			return $this->go('edit', ['id' => $result['id']] + ($stored === 'copied' ? ['notice' => 'copied'] : []));
		}
		if ($this->getRequest()->isXmlHttpRequest()) return $this->json(['ok' => true, 'saved' => gmdate('c')] + $result);
		$this->go('edit', ($result['id'] ? ['id' => $result['id']] : ['kind' => 'new']) + ['notice' => 'saved']);
	}

	/**
	 * Stores the posted editor state before another step (attachment, removal, sending) and returns the draft, the
	 * revision holding it and how a new message was stored (Mail_Service_Compose::claim()): by its editor's token (null),
	 * already closed with the same state ('closed'), as a new draft because its message was closed meanwhile ('copied')
	 * or without a valid token ('resend': a form from before the token, or a changed one). @return array{0: int, 1: int, 2: ?string}
	 */
	private function stored(): array
	{
		$id = (int)$this->id('id', false, 0);
		if ($id !== 0) return [$id, $this->compose()->current($id, (int)$this->id('revision', false, 0), $this->input()), null];
		$token = $this->getRequest()->getPost('token');
		if (!is_string($token) || !preg_match(Mail_Service_Compose::TOKEN, $token)) return [...array_values($this->compose()->save(0, 0, $this->input())), 'resend'];
		// A save of the editor's script never stores a copy of a closed message (a late autosave does not bring it back).
		$draft = $this->compose()->claim($token, $this->input(), !$this->getRequest()->isXmlHttpRequest());
		return [$draft['id'], $draft['revision'], ['copy' => 'copied', 'closed' => 'closed'][$draft['state']] ?? null];
	}

	// The file selected in the editor, or null when none was chosen.
	private function file(): ?array
	{
		$file = $_FILES['file'] ?? null;
		if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
		if (!is_string($file['name'] ?? null) || !is_string($file['tmp_name'] ?? null) || $file['error'] !== UPLOAD_ERR_OK) throw new DomainException('MAIL_COMPOSE_UPLOAD_INVALID');
		return $file;
	}

	public function uploadAction()
	{
		try {
			$this->post();
			$file = $this->file();
			if (!$file) throw new DomainException('MAIL_COMPOSE_UPLOAD_INVALID');
			[$id, $revision] = $this->stored();
			$this->compose()->upload($id, $revision, basename(str_replace('\\', '/', $file['name'])), $file['tmp_name']);
		} catch (Exception $exception) { return $this->draftFailure($exception, $id ?? null); }
		// The editor's script uploads in the background and opens the editor with the file once it is attached.
		if ($this->getRequest()->isXmlHttpRequest()) return $this->json(['ok' => true, 'id' => $id]);
		$this->go('edit', ['id' => $id, 'notice' => 'uploaded']);
	}

	// The author's view of the tenant's documents (Application_Service_Documents), once per request.
	private function documents(): Application_Service_Documents
	{
		$compose = $this->compose();
		return $this->documents ??= new Application_Service_Documents($compose->db(), $compose->clientId(), $compose->userId());
	}

	/**
	 * The documents the author may attach, for the editor's choice (JSON, GET only): found by a search (manufacturer,
	 * item number, term), in a folder or in a package, each with the version proposed for the language and whether it
	 * can be attached and if not why (Application_Service_Documents::sendable()); nothing the author may not read.
	 */
	public function documentsAction()
	{
		try {
			if (!in_array($this->getRequest()->getMethod(), ['GET', 'HEAD'], true)) throw new RuntimeException('MAIL_NOT_FOUND', 405);
			$documents = $this->documents();
			if (!$this->compose()->available() || !$documents->reader()) throw new RuntimeException('MAIL_DENIED', 403);
			$language = in_array($this->_getParam('language'), ['de', 'en'], true) ? $this->_getParam('language') : null;
			$query = is_string($this->_getParam('q')) ? trim($this->_getParam('q')) : '';
			$package = $this->id('package', true);
			$folder = $this->id('folder', true, 0);
			$answer = ['language' => $language, 'query' => $query, 'path' => [], 'folders' => [], 'packages' => [], 'items' => [], 'partial' => false, 'title' => null];
			// Folders and packages are part of the documents page (read permission); the earlier company knowledge is only searched.
			if ($documents->page()) $answer['packages'] = array_map(static fn(array $row) => ['id' => (int)$row['id'], 'name' => $row['name']], (new Application_Service_DocumentPackages($this->compose()->db(), $documents))->all());
			if ($package !== null) {
				if (!$documents->page()) throw new RuntimeException('MAIL_NOT_FOUND', 404);
				$chosen = (new Application_Service_DocumentPackages($this->compose()->db(), $documents))->package($package, $language);
				$answer['title'] = $chosen['name'];
				$answer['partial'] = $chosen['partial'];
				foreach ($chosen['items'] as $item) $answer['items'][] = $this->documentItem($item['document'], $language);
			} elseif ($query !== '') {
				foreach ($documents->search($query) as $hit) if ($entry = $documents->entry((int)$hit['id'])) $answer['items'][] = $this->documentItem($entry, $language);
			} elseif ($documents->page()) {
				$shown = $documents->folder($folder);
				$answer['path'] = $shown['path'];
				$answer['folders'] = $shown['folders'];
				foreach ($shown['documents'] as $summary) if ($entry = $documents->entry((int)$summary['id'])) $answer['items'][] = $this->documentItem($entry, $language);
			}
			$this->json($answer);
		} catch (Exception $exception) {
			$code = DEEC_UpdateDatabase::unavailable($this->getResponse(), $exception, $exception instanceof RuntimeException && in_array($exception->getCode(), [403, 404, 405], true) ? $exception->getCode() : 500);
			if ($code === 500) error_log('Mail compose documents failed: ' . get_class($exception));
			$this->getResponse()->setHttpResponseCode($code);
			if ($code === 405) $this->getResponse()->setHeader('Allow', 'GET, HEAD', true);
			$this->json(['ok' => false, 'message' => $this->view->translate([403 => 'MAIL_DENIED', 500 => 'MAIL_FAILED', 503 => 'ERROR_UPDATE_PENDING'][$code] ?? 'MAIL_NOT_FOUND')]);
		}
	}

	// One document of the choice: its details, the proposed version (or the versions to choose from) and its state.
	private function documentItem(array $entry, ?string $language): array
	{
		$chosen = Application_Service_DocumentPackages::choose($entry['all'], $language);
		$version = function (array $version, string $state) {
			if (in_array($state, ['ok', 'language'], true)) {
				$checked = $this->documents()->sendable((int)$version['id'])['state'];
				if ($checked !== 'ok') $state = $checked;
			}
			$text = $state === 'language' ? sprintf($this->view->translate('MAIL_COMPOSE_DOCUMENT_STATE_LANGUAGE'), strtoupper((string)$version['language'])) : ($state === 'ok' ? '' : $this->view->translate('MAIL_COMPOSE_DOCUMENT_STATE_' . strtoupper($state)));
			return ['id' => (int)$version['id'], 'filename' => $version['filename'], 'label' => $version['label'], 'language' => strtoupper((string)$version['language']), 'size' => (int)$version['size'],
				'sizeText' => $this->view->HumanFileSize((int)$version['size']), 'attachable' => in_array($state, ['ok', 'language'], true), 'state' => $state, 'text' => $text];
		};
		$versions = $chosen['version'] ? [$version($chosen['version'], $chosen['state'])] : array_map(fn(array $row) => $version($row, 'ok'), $chosen['versions']);
		return ['id' => (int)$entry['id'], 'title' => $entry['title'], 'details' => implode(' · ', array_filter([$entry['manufacturer'], $entry['model'], $entry['itemnumber']])),
			'place' => $entry['places'] ? implode(' › ', $entry['places'][0]['path']) : '', 'state' => $chosen['state'], 'versions' => $versions,
			'text' => $chosen['state'] === 'missing' ? $this->view->translate('MAIL_COMPOSE_DOCUMENT_STATE_MISSING') : ($chosen['state'] === 'ambiguous' ? $this->view->translate('MAIL_COMPOSE_DOCUMENT_STATE_AMBIGUOUS') : '')];
	}

	/** Attaches the chosen documents (versions) to the shown draft, all or none (Mail_Service_Compose::attachDocuments()). */
	public function attachAction()
	{
		try {
			$this->post();
			$chosen = $this->getRequest()->getPost('documents');
			if (!is_array($chosen) || !$chosen) throw new DomainException('MAIL_COMPOSE_DOCUMENTS_NONE');
			[$id, $revision] = $this->stored();
			$this->compose()->attachDocuments($id, $revision, $chosen, $this->documents());
		} catch (Exception $exception) { return $this->draftFailure($exception, $id ?? null); }
		$this->go('edit', ['id' => $id, 'notice' => 'attached']);
	}

	/** Brings an attached document up to date by the author's choice (Mail_Service_Compose::renewDocument()). */
	public function renewAction()
	{
		try {
			$this->post();
			$renew = (int)$this->id('renew');
			[$id, $revision] = $this->stored();
			$this->compose()->renewDocument($id, $revision, $renew, $this->documents());
		} catch (Exception $exception) { return $this->draftFailure($exception, $id ?? null); }
		$this->go('edit', ['id' => $id, 'notice' => 'renewed']);
	}

	/** Continues a draft whose original may no longer be read as a new message with the author's own text (Mail_Service_Compose::adopt()). */
	public function adoptAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			$this->compose()->adopt($id, (int)$this->id('revision'));
		} catch (Exception $exception) { return $this->draftFailure($exception, $id ?? null); }
		$this->go('edit', ['id' => $id, 'notice' => 'adopted']);
	}

	public function unfileAction()
	{
		try {
			$this->post();
			$remove = (int)$this->id('remove');
			[$id, $revision] = $this->stored();
			$this->compose()->removeFile($id, $revision, $remove);
		} catch (Exception $exception) { return $this->draftFailure($exception, $id ?? null); }
		$this->go('edit', ['id' => $id, 'notice' => 'unfiled']);
	}

	public function discardAction()
	{
		try {
			$this->post();
			$this->compose()->discard($this->id('id'), (int)$this->id('revision'));
		} catch (Exception $exception) { return $this->draftFailure($exception); }
		if ($this->getRequest()->isXmlHttpRequest()) return $this->json(['ok' => true]);
		$this->go('index', ['notice' => 'discarded']);
	}

	/**
	 * Sends exactly the posted editor state: stored first as the next revision when it differs from the saved one, then
	 * that revision is sent once. A repeated request returns the known attempt.
	 */
	public function sendAction()
	{
		try {
			$this->post();
			$compose = $this->compose();
			$id = (int)$this->id('id', false, 0);
			$revision = (int)$this->id('revision', false, 0);
			$known = $id ? $compose->db()->fetchOne('SELECT id FROM mailsend WHERE clientid = ? AND draftid = ? AND revision = ? AND userid = ?', [$compose->clientId(), $id, $revision, $compose->userId()]) : false;
			if ($known !== false) $send = (new Mail_Service_Send($compose))->send($id, $revision);
			// A form that does not know its draft yet names it by the editor's token; an earlier save of the same editor that
			// overlaps (a late autosave) changes the revision meanwhile, and this request, the author's last state, is
			// stored again on top of it, at most three times.
			for ($try = 0, $retry = $known === false && $id === 0; $known === false; $try++) {
				[$id, $revision, $stored] = $this->stored();
				// The same release again: its known attempt or running state (the editor of a closed draft leads there).
				if ($stored === 'closed') return $this->go('edit', ['id' => $id]);
				// Without the editor's token a repeated request could not be told from a second message, and the state of a
				// message sent meanwhile is a new draft: both are stored and shown, never sent with this request.
				if ($stored !== null) return $this->go('edit', ['id' => $id, 'notice' => $stored]);
				// A selected file that was not attached yet is not part of the shown message: nothing is sent.
				if ($this->file()) throw new DomainException('MAIL_COMPOSE_UPLOAD_PENDING');
				try { $send = (new Mail_Service_Send($compose))->send($id, $revision, $this->getRequest()->getPost('followup') === '1'); break; }
				catch (RuntimeException $exception) { if (!$retry || $try === 2 || $exception->getMessage() !== 'MAIL_DRAFT_CONFLICT') throw $exception; }
			}
		} catch (Exception $exception) { return $this->draftFailure($exception, $id ?? null); }
		$this->go('view', ['id' => (int)$send['id']]);
	}

	/** The outcome of an attempt for its author. */
	public function viewAction()
	{
		try {
			$sender = new Mail_Service_Send($this->compose());
			$send = $sender->status($this->id('id'));
			// The files as handed over, once the message may have reached a recipient (before that the draft holds them).
			try { $files = in_array($send['state'], [...Mail_Service_Send::SENT, 'unclear'], true) ? $sender->files((int)$send['id']) : []; }
			catch (RuntimeException $exception) { $files = null; }
			// Opened from the history of an ERP object (contacts/email): the way back there, as for a mailbox message.
			$way = Mail_Service_Links::way($this->getRequest()->getQuery());
			// Answered from Was ist offen?: once the server accepted the message, the open one after its row there, the
			// answered message left out; a prepared reply keeps its own way on (nextPrepared).
			$carry = $this->carried($list);
			$prepared = $this->nextPrepared((int)$send['draftid']);
			$next = $carry && $send['state'] === 'accepted' && $prepared === null && $send['sourceid'] !== null
				? $this->inbox()->following($list['mailbox'], $list['folder'], $list['filter'], $this->zone(), $carry['pos'], (int)$send['sourceid']) : null;
			// At the end of the first matters: where the way through the open view without a decision starts.
			$undecided = $next === false && isset($carry['first']) ? $this->inbox()->firstUndecided($list['mailbox'], $list['folder'], ['rank' => '', 'group' => ''] + $list['filter'], $this->zone(), (int)$send['sourceid']) : null;
			$this->view->assign(['send' => $send, 'files' => $files, 'notice' => $this->notice(), 'zone' => $this->zone(), 'nextPrepared' => $prepared, 'carry' => $carry, 'next' => $next, 'undecided' => $undecided,
				'origin' => $way['origin'] !== null ? (new Mail_Service_Links())->origin($way['origin']) : null, 'way' => array_filter($way)]);
		} catch (Exception $exception) { $this->failure($exception); }
	}

	/** A file of an own sent message, from its stored copy (Mail_Service_Send::file()); only by GET or HEAD. */
	public function fileAction()
	{
		try {
			if (!in_array($this->getRequest()->getMethod(), ['GET', 'HEAD'], true)) throw new RuntimeException('MAIL_NOT_FOUND', 405);
			$file = (new Mail_Service_Send($this->compose()))->file($this->id('id'), $this->id('part'));
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		Mail_Model_Database::download($this->getResponse(), $file['filename'], $file['content'], $this->getRequest()->getMethod() === 'HEAD');
	}

	/** A new draft from a partial or unclear attempt, by the author's explicit choice. */
	public function againAction()
	{
		try {
			$this->post();
			$id = (new Mail_Service_Send($this->compose()))->again($this->id('id'));
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->go('edit', ['id' => $id, 'notice' => 'again']);
	}

	/** The refused copy in Sent written again, by the author's explicit choice; the message itself is not sent again. */
	public function copyAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			(new Mail_Service_Send($this->compose()))->copyAgain($id);
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->go('view', ['id' => $id]);
	}

	/** Recipient suggestions from visible contacts; the search text comes only with the POST body. */
	public function contactsAction()
	{
		// The search action name counts as a read action for the CSRF plugin, so the method is checked here.
		if (!$this->getRequest()->isPost()) return $this->jsonFailure(new RuntimeException('MAIL_NOT_FOUND', 405));
		try {
			$query = $this->getRequest()->getPost('q');
			$rows = $this->compose()->contacts(is_string($query) ? $query : '');
		} catch (Exception $exception) { $rows = []; }
		$this->json(['ok' => true, 'contacts' => array_map(fn(array $row) => ['address' => (string)$row['address'], 'name' => (string)$row['name'], 'number' => (string)$row['number']], $rows)]);
	}

	/** Suppression hints for the shown addresses (Mail_Service_Compose::notices()); the editor asks after each change. */
	public function hintsAction()
	{
		try {
			$this->post();
			$compose = $this->compose();
			if (!$compose->available()) throw new RuntimeException('MAIL_DENIED', 403);
			$request = $this->getRequest();
			$this->json(['ok' => true, 'hints' => $this->hints($compose->notices(['recipients' => $request->getPost('recipients'), 'cc' => $request->getPost('cc'), 'bcc' => $request->getPost('bcc')]))]);
		} catch (Exception $exception) { $this->jsonFailure($exception); }
	}

	private function hints(array $notices): array
	{
		return array_map(fn(array $notice) => $notice + ['text' => $this->view->translate('MAIL_COMPOSE_HINT_' . strtoupper($notice['state']))], $notices);
	}

	private function json(array $data): void
	{
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		$this->getResponse()->setHeader('Content-Type', 'application/json', true)->setBody(json_encode($data));
	}

	/**
	 * Failures of a change to a draft: an outdated or closed draft and invalid input are shown in the editor (scripts get
	 * the key and its text); rights and missing objects as for every page.
	 */
	private function draftFailure(Exception $exception, ?int $id = null)
	{
		$id ??= $this->id('id', true, 0) ?: null;
		$code = $exception instanceof DomainException ? 422 : ($exception instanceof RuntimeException ? (int)$exception->getCode() : 500);
		$key = in_array($code, [409, 410, 422], true) ? $exception->getMessage() : null;
		if ($key === null || !preg_match('/^(MAIL|MESSAGES)_[A-Z_]+$/D', $key)) return $this->getRequest()->isXmlHttpRequest() ? $this->jsonFailure($exception) : $this->failure($exception);
		if ($this->getRequest()->isXmlHttpRequest()) {
			$this->getResponse()->setHttpResponseCode($code);
			return $this->json(['ok' => false, 'error' => $key, 'message' => $this->view->translate($key)]);
		}
		// Sent or discarded meanwhile: the draft's latest attempt or the list.
		if ($code === 410) return $id ? $this->go('edit', ['id' => $id]) : $this->go('index', ['notice' => 'closed']);
		if ($id === null) return $this->failure(new RuntimeException('MAIL_NOT_FOUND', 404));
		$this->go('edit', ['id' => $id, 'error' => $key]);
	}

	private function jsonFailure(Exception $exception): void
	{
		$code = DEEC_UpdateDatabase::unavailable($this->getResponse(), $exception, $exception instanceof RuntimeException && in_array($exception->getCode(), [403, 404, 405], true) ? $exception->getCode() : 500);
		if ($code === 500) error_log('Mail compose failed: ' . get_class($exception));
		$this->getResponse()->setHttpResponseCode($code);
		if ($code === 405) $this->getResponse()->setHeader('Allow', 'POST', true);
		$this->json(['ok' => false, 'message' => $this->view->translate([403 => 'MAIL_DENIED', 500 => 'MAIL_FAILED', 503 => 'ERROR_UPDATE_PENDING'][$code] ?? 'MAIL_NOT_FOUND')]);
	}

	private function go(string $action, array $query = []): void
	{
		$id = $query['id'] ?? null;
		unset($query['id']);
		// The list a message was answered from goes on to the editor and the attempt, checked again (carried()).
		if ($action !== 'index') $query += $this->carried();
		$url = $this->view->url(['module' => 'mail', 'controller' => 'compose', 'action' => $action] + ($id ? ['id' => $id] : []), 'default', true);
		$this->_helper->redirector->gotoUrl($url . ($query ? '?' . http_build_query($query) : ''), ['prependBase' => false]);
	}

	private function notice(): ?string
	{
		$notice = (string)$this->_getParam('notice', '');
		return in_array($notice, self::NOTICES, true) ? $notice : null;
	}

	// A message key of a refused change, shown in the editor; only known keys of this module.
	private function error(): ?string
	{
		$error = (string)$this->_getParam('error', '');
		return preg_match('/^(MAIL_(COMPOSE|SENDER|DRAFT|REPLY|SEND)_[A-Z_]+|MESSAGES_[A-Z_]+)$/D', $error) ? $error : null;
	}

	private function zone(): DateTimeZone
	{
		$config = Zend_Registry::isRegistered('Config') ? Zend_Registry::get('Config') : [];
		try { return new DateTimeZone((string)($config['timezone'] ?? 'UTC')); } catch (Exception $exception) { return new DateTimeZone('UTC'); }
	}

	// No usable sender for a new message, reply or forward: the page names the reason of each allowed sender (as the
	// drafts page does), or, without any sender for it, how writing from a message becomes possible; who may write is unchanged.
	private function denied(array $identities): void
	{
		$this->getResponse()->setHttpResponseCode(403);
		$this->view->assign(['mailError' => $this->view->translate($identities ? 'MAIL_COMPOSE_NO_SENDER' : 'MAIL_COMPOSE_DENIED'), 'mailReasons' => $identities
			? array_map(fn(array $identity) => ($identity['mailboxid'] !== null ? $identity['mailbox'] . ': ' : '') . $this->view->translate(Mail_Service_Compose::problemKey((string)$identity['problem'])), $identities)
			: [$this->view->translate('MAIL_COMPOSE_DENIED_NEXT')]]);
		$this->_helper->viewRenderer->setRender('error');
	}

	private function failure(Exception $exception): void
	{
		$code = DEEC_UpdateDatabase::unavailable($this->getResponse(), $exception, $exception instanceof RuntimeException && in_array($exception->getCode(), [403, 404, 405, 409], true) ? $exception->getCode() : 500);
		if ($code === 500) error_log('Mail compose failed: ' . get_class($exception));
		$this->getResponse()->setHttpResponseCode($code);
		if ($code === 405) $this->getResponse()->setHeader('Allow', in_array($this->getRequest()->getActionName(), self::POSTS, true) ? 'POST' : 'GET, HEAD', true);
		// A conflict names its reason (e.g. MAIL_ATTACHMENT_UNVERIFIED); nothing else of an exception is shown.
		$this->view->mailError = $this->view->translate($code === 409 && preg_match('/^MAIL_[A-Z_]+$/D', $exception->getMessage()) ? $exception->getMessage() : ([403 => 'MAIL_DENIED', 500 => 'MAIL_FAILED', 503 => 'ERROR_UPDATE_PENDING'][$code] ?? 'MAIL_NOT_FOUND'));
		$this->_helper->viewRenderer->setRender('error');
	}
}
