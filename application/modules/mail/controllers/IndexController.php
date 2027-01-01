<?php

class Mail_IndexController extends Zend_Controller_Action
{
	// Cookie of the rows per page of this device (Mail_Model_Inbox::PAGE_SIZES), not shared with the lists of the ERP.
	private const PAGE_COOKIE = 'mail-limit';

	private ?Mail_Model_Inbox $inbox = null;

	public function init()
	{
		$this->view->assign(['module' => 'mail', 'controller' => 'index', 'action' => $this->getRequest()->getActionName(), 'title' => $this->view->translate('MAIL_INBOX'),
			'user' => Zend_Registry::get('User')]);
		$this->view->headLink()->appendStylesheet($this->view->baseUrl('/css/mail.css') . '?v=' . substr(hash_file('sha256', APPLICATION_PATH . '/../css/mail.css'), 0, 12));
		$this->view->headScript()->appendFile($this->view->baseUrl('/js/mail.js') . '?v=' . substr(hash_file('sha256', APPLICATION_PATH . '/../js/mail.js'), 0, 12));
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
		try { $this->inbox = new Mail_Model_Inbox(); } catch (RuntimeException $exception) { $this->inbox = null; }
		// Rows per page as this device chose them (indexAction(), js/mail.js), the same for every list of this request.
		$this->inbox?->pageSize((int)filter_var($this->getRequest()->getCookie(self::PAGE_COOKIE), FILTER_VALIDATE_INT));
		$this->view->self = (DEEC_Mail_Access::context() ?? [0, 0])[1];
	}

	private function id(string $name, bool $optional = false): ?int
	{
		$value = $this->_getParam($name);
		if ($optional && ($value === null || $value === '')) return null;
		$id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
		if ($id === false) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		return $id;
	}

	private function inbox(): Mail_Model_Inbox
	{
		if (!$this->inbox) throw new RuntimeException('MAIL_DENIED', 403);
		return $this->inbox;
	}

	public function indexAction()
	{
		try {
			// A chosen number of rows per page (the form of the list without scripts) only sets the device's cookie, then
			// the same list starts again at its first page.
			if ($this->getRequest()->getQuery('limit') !== null) {
				$size = filter_var($this->getRequest()->getQuery('limit'), FILTER_VALIDATE_INT);
				if (in_array($size, Mail_Model_Inbox::PAGE_SIZES, true)) setcookie(self::PAGE_COOKIE, (string)$size, ['expires' => time() + 365 * 86400,
					'path' => $this->getRequest()->getBaseUrl() ?: '/', 'secure' => $this->getRequest()->isSecure(), 'samesite' => 'Lax']);
				return $this->back(['action' => 'index'] + array_diff_key($this->context($this->getRequest()->getQuery()), ['page' => 1, 'after' => 1, 'before' => 1]));
			}
			$mailboxes = $this->inbox()->mailboxes();
			[$mailboxId, $folder] = $this->entry($mailboxes);
			$page = filter_var($this->_getParam('page', 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
			$filter = Mail_Model_Inbox::filter($this->getRequest()->getParams());
			// Without a view, search or filter the INBOX list leaves out the messages to tidy up, on every page (rest()).
			$listFilter = Mail_Model_Inbox::rest($filter, $folder);
			$anchor = $this->inbox()->anchor($this->getRequest()->getParams(), $listFilter);
			// An INBOX list (one or all) counts what is open per rank and what can be tidied up, for every view; its start
			// view (all messages, first page, no search or filter) shows the first open matters and the latest messages to
			// tidy up above the rest, all of it built in one pass (start()). The tidy view lists every message to tidy up,
			// with their groups. None of it requests an AI check.
			$inbox = $folder === null || $folder['folder'] === Mail_Service_Folders::INBOX;
			$view = $inbox && $filter['view'] === '' && $page === 1 && !Mail_Model_Inbox::narrowed($filter) ? $this->inbox()->start($mailboxId, $folder, $filter, $this->zone()) : null;
			$list = $view['list'] ?? $this->inbox()->messages($mailboxId, $page, $listFilter, $this->zone(), $folder, $anchor);
			$folders = $this->inbox()->folders($mailboxes);
			$start = $inbox && $filter['view'] === '' && $list['page'] === 1 && !Mail_Model_Inbox::narrowed($filter);
			$first = $view['first'] ?? ($start ? $this->inbox()->first($mailboxId, $folder, $filter, $this->zone()) : []);
			$tidyFirst = $view['tidyFirst'] ?? ($start ? $this->inbox()->tidyFirst($mailboxId, $folder, $filter, $this->zone()) : []);
			$rows = array_merge($first, $tidyFirst, $list['rows']);
			$tidy = $view['tidy'] ?? ($inbox ? $this->inbox()->tidy($mailboxId, $folder, $filter, $this->zone(), $filter['view'] === 'tidy' && $filter['group'] === '' ? Mail_Model_Inbox::TIDY_GROUPS : 0) : null);
			$this->view->assign(['mailboxes' => $mailboxes, 'mailboxId' => $mailboxId, 'folder' => $folder, 'folders' => $folders, 'filter' => $filter, 'list' => $list, 'pageSize' => $this->inbox()->pageSize(), 'first' => $first,
				'listRest' => $listFilter['rest'], 'tidyFirst' => $tidyFirst, 'tidyMove' => $tidyFirst ? $this->inbox()->moveOffer($mailboxId, $folder, ['view' => 'tidy', 'group' => '', 'rank' => ''] + $filter, $this->zone()) : null, 'zone' => $this->zone(),
				'notice' => $notice = $this->notice(), 'next' => $notice === 'work_done' ? $this->next($mailboxId, $folder, $filter, (string)$this->getRequest()->getQuery('pos', ''), null) : null, 'write' => $this->writer(), 'hints' => $hints = $this->inbox()->hints($rows), 'phones' => $this->phones($rows, $hints), 'checks' => $this->inbox()->checks($rows), 'prepared' => $this->inbox()->prepared($rows), 'ai' => $ai = $this->inbox()->aiShown($mailboxes),
				'preparable' => $ai && $inbox && $this->inbox()->preparable($mailboxId),
				'triage' => $triage = $view['triage'] ?? ($inbox ? $this->inbox()->triage($mailboxId, $folder, $filter, $this->zone()) : null),
				'elsewhere' => $this->elsewhere($mailboxes, $mailboxId, $folder, $filter, $triage),
				'tidy' => $tidy, 'groupMoves' => $tidy ? $this->inbox()->groupMoves($mailboxId, $folder, $tidy['groups'], $filter, $this->zone()) : [],
				'groupKeeps' => $tidy ? $this->inbox()->groupKeeps($tidy['groups'], $filter, $this->zone()) : [], 'kept' => $this->kept(), 'decided' => $this->decision(),
				// A group shown by itself: its messages to check only because their series is not checked yet, to release.
				'groupRelease' => $inbox && $filter['view'] === 'tidy' && $filter['group'] !== '' ? ($this->inbox()->groupKeeps([['id' => $filter['group'], 'mailboxid' => (int)strtok($filter['group'], '.')]], $filter, $this->zone(), 'release')[$filter['group']] ?? null) : null,
				'bulk' => $filter['view'] === '' ? $this->inbox()->bulkOffer($mailboxId, $folder, $filter, $this->zone()) : null,
				// The AI checks of the INBOX of the place in numbers (Mail_Model_Inbox::aiStatus()).
				'aiStatus' => $inbox ? $this->inbox()->aiStatus($mailboxId, $folder) : null,
				'move' => $this->inbox()->moveOffer($mailboxId, $folder, $listFilter, $this->zone()), 'moved' => $this->moved(), 'checkable' => $this->inbox()->checkable($rows),
				// The number a refused move of all had offered (only a number to name, nothing is taken from it).
				'was' => ($was = filter_var($this->_getParam('was'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => Mail_Model_Inbox::MOVE_IDS]])) === false ? null : $was,
				'anchor' => $anchor !== null && $list['page'] > 1 ? [$anchor[0] => (string)$this->_getParam($anchor[0])] : [],
				// The people of the worker filter, and the object of the assignment filter as the user may see it now.
				'workers' => $this->inbox()->workers($folder ? (int)$folder['id'] : $mailboxId),
				'object' => $filter['object'] !== '' ? (new Mail_Service_Links())->origin($filter['object']) : null,
				'uncheckable' => $this->inbox()->uncheckable($rows), 'checked' => $this->checked(), 'replyable' => $this->replyable($rows), 'previews' => $this->inbox()->previews(array_column($rows, 'id')), 'conversations' => $this->inbox()->conversations(array_column($rows, 'id')), 'rowMoves' => $this->inbox()->rowMoves($rows)]
				+ $this->status($mailboxes, $this->retrieval($mailboxes, $folders, $mailboxId, $folder))
				// The state the automatic update of the list starts from (stateAction()).
				+ ['live' => ['state' => $this->stateDigest($mailboxId, $folder, $filter, $view['state'] ?? null), 'url' => $this->stateUrl($mailboxId, $folder, $filter), 'context' => implode(':', array_reverse(DEEC_Mail_Access::context() ?? [0, 0]))]]);
			if ($folder === null) $this->recent()->inbox = $mailboxId ?? 'all';
		} catch (Exception $exception) { $this->failure($exception); }
	}

	/**
	 * Place of the list. The list without any parameter (the menu entry) opens the inbox shown last in this session (one
	 * mailbox or all inboxes), else the user's own personal mailbox, else all inboxes; a remembered mailbox counts only
	 * while the user is still its member. A link with parameters shows exactly its place; "Alle Posteingänge" is all=1.
	 */
	private function entry(array $mailboxes): array
	{
		if (array_diff_key($this->getRequest()->getParams(), ['module' => 1, 'controller' => 1, 'action' => 1]) !== []) return $this->place();
		$last = $this->recent()->inbox ?? null;
		if ($last === 'all' || in_array($last, array_map('intval', array_column($mailboxes, 'id')), true)) return [$last === 'all' ? null : $last, null];
		foreach ($mailboxes as $mailbox) if ($mailbox['type'] === 'personal' && (int)$mailbox['owneruserid'] === $this->view->self) return [(int)$mailbox['id'], null];
		return [null, null];
	}

	/**
	 * What is open in all inboxes of the user when their personal mailbox, shown with nothing open in its start or open view
	 * without a search or filter, is not the only one: the number of "Alle Posteingänge › Was ist offen?" (one count, over
	 * the same scope), null in every other case and then without a query.
	 */
	private function elsewhere(array $mailboxes, ?int $mailboxId, ?array $folder, array $filter, ?array $triage): ?int
	{
		$place = $mailboxId !== null && $folder === null ? current(array_filter($mailboxes, static fn(array $mailbox) => (int)$mailbox['id'] === $mailboxId)) : false;
		if (!$place || $place['type'] !== 'personal' || !in_array($filter['view'], ['', 'open'], true) || $filter['since'] || Mail_Model_Inbox::narrowed($filter)
			|| $triage === null || Mail_Model_Inbox::tasks($triage['ranks']) > 0 || !in_array('shared', array_column($mailboxes, 'type'), true)) return null;
		return Mail_Model_Inbox::tasks($this->inbox()->ranks(null, null, $filter, $this->zone())) ?: null;
	}

	// Inbox last shown to this user in this tenant, for this session only.
	private function recent(): Zend_Session_Namespace
	{
		[$clientId, $userId] = DEEC_Mail_Access::context() ?? [0, 0];
		return new Zend_Session_Namespace('Mail_' . $userId . '_' . $clientId);
	}

	/**
	 * Numbers to call back for listed messages whose AI check read a call back and no written reply, where people decided
	 * nothing else (Mail_Service_Links::phones()). @return array<int, array{number: string, dial: string}>
	 */
	private function phones(array $rows, array $hints): array
	{
		$calls = array_filter($rows, static function (array $row) use ($hints): bool {
			$kinds = explode(',', (string)($hints[(int)$row['id']]['replykind'] ?? ''));
			return ($row['need'] ?? null) === null && in_array('rueckruf', $kinds, true) && !in_array('schriftlich', $kinds, true);
		});
		return $calls ? (new Mail_Service_Links())->phones(array_values($calls)) : [];
	}

	// Mailboxes of listed messages from which this user can answer now (a usable sender), so a row offers "Antworten" only
	// where the editor would accept it; one check per mailbox, not per row.
	private function replyable(array $rows): array
	{
		$sources = [];
		foreach ($rows as $row) $sources[(int)$row['mailboxid']] ??= (int)$row['id'];
		if (!$sources) return [];
		try { $compose = new Mail_Service_Compose(); } catch (RuntimeException $exception) { return []; }
		$usable = [];
		foreach ($sources as $mailboxId => $id) {
			try { $usable[$mailboxId] = (bool)array_filter($compose->allowed('reply', $compose->source($id)), static fn(array $identity) => $identity['problem'] === null); }
			catch (RuntimeException $exception) { $usable[$mailboxId] = false; }
		}
		return $usable;
	}

	// Selected place of the list: a folder (which implies its mailbox), otherwise the INBOX of one or all mailboxes.
	private function place(?array $values = null): array
	{
		$values ??= $this->getRequest()->getParams();
		$valid = static fn($value) => $value === null || $value === '' ? null : (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) ?: false);
		[$mailboxId, $folderId] = [$valid($values['mailbox'] ?? null), $valid($values['folder'] ?? null)];
		if ($mailboxId === false || $folderId === false) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$folder = $folderId !== null ? $this->inbox()->folder($folderId) : null;
		return [$folder ? (int)$folder['id'] : $mailboxId, $folder];
	}

	/**
	 * List context carried from the list into a message and back: place, filter and page, validated again on each use. A
	 * place that is no longer valid (another folder, a withdrawn release) is dropped. all=1 marks the combined list of all
	 * inboxes, which has no place of its own; it only keeps the way back and never widens what a list or an action covers.
	 * pos is the place of the row a message was opened at in an open view, for the next open one (next()). $list receives
	 * the place and filter as validated.
	 */
	private function context(array $values, ?array &$list = null): array
	{
		try { [$mailboxId, $folder] = $this->place($values); } catch (RuntimeException $exception) { [$mailboxId, $folder] = [null, null]; }
		if ($folder === null && $mailboxId !== null && !$this->inbox()->member($mailboxId)) $mailboxId = null;
		$filter = Mail_Model_Inbox::filter($values);
		$page = filter_var($values['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 100000]]) ?: null;
		// The anchor of a later page (Mail_Model_Inbox::anchor()), only in the form the list's order accepts.
		$anchor = $page !== null ? $this->inbox()->anchor($values, Mail_Model_Inbox::rest($filter, $folder)) : null;
		$all = ($values['all'] ?? '') === '1' && $folder === null && $mailboxId === null && ($values['folder'] ?? '') === '' && ($values['mailbox'] ?? '') === '';
		// The ERP object a message was opened from, shown as way back only when the user may see it, and its history page.
		['origin' => $origin, 'back' => $back] = Mail_Service_Links::way($values);
		$position = $filter['view'] === 'open' && $this->inbox()->anchor(['after' => $values['pos'] ?? null], $filter) !== null ? (string)$values['pos'] : null;
		$list = ['mailbox' => $folder ? null : $mailboxId, 'folder' => $folder, 'filter' => $filter];
		return array_filter(['folder' => $folder ? (int)$folder['folderid'] : null, 'mailbox' => $folder ? null : $mailboxId, 'all' => $all ? '1' : null, 'q' => $filter['q'], 'unread' => $filter['unread'] ? '1' : null,
			'attachments' => $filter['attachments'] ? '1' : null, 'unanswered' => $filter['unanswered'] ? '1' : null, 'unlinked' => $filter['unlinked'] ? '1' : null, 'removed' => $filter['removed'] ? '1' : null, 'from' => $filter['from'], 'to' => $filter['to'],
			'sender' => $filter['sender'], 'recipient' => $filter['recipient'], 'linked' => $filter['linked'], 'object' => $filter['object'], 'followup' => $filter['followup'] ? '1' : null,
			'marked' => $filter['marked'] ? '1' : null, 'worker' => $filter['worker'], 'work' => $filter['work'], 'aiurgent' => $filter['aiurgent'] ? '1' : null, 'aireply' => $filter['aireply'] ? '1' : null, 'aicategory' => $filter['aicategory'], 'aistate' => $filter['aistate'], 'prepared' => $filter['prepared'] ? '1' : null, 'view' => $filter['view'],
			'since' => $filter['since'] ? '1' : null, 'rank' => $filter['rank'], 'group' => $filter['group'], 'page' => $page, 'pos' => $position, 'origin' => $origin, 'back' => $back]
			+ ($anchor !== null ? [$anchor[0] => (string)$values[$anchor[0]]] : []),
			static fn($value) => $value !== null && $value !== '');
	}

	// Retrieval state of the place: the selected folder, else the INBOX of the mailbox or of every listed one (all of them
	// mailboxes this user is a member of).
	private function retrieval(array $mailboxes, array $folders, ?int $mailboxId, ?array $folder): ?array
	{
		$items = $folder !== null ? array_filter($folders[(int)$folder['id']] ?? [], static fn(array $item) => (int)$item['id'] === (int)$folder['folderid'])
			: array_filter(array_merge([], ...array_values($mailboxId !== null ? [$folders[$mailboxId] ?? []] : $folders)), static fn(array $item) => $item['name'] === Mail_Service_Folders::INBOX);
		return Mail_Service_Folders::retrieval(array_column($mailboxes, null, 'id'), $items, time());
	}

	// Sync problems of the member mailboxes, the retrieval state of the place and the worker state; administrators see the
	// setup hints, managers of a mailbox the way to its details, nobody sees secrets.
	private function status(array $mailboxes, ?array $retrieval): array
	{
		$problems = $importing = [];
		foreach ($mailboxes as $mailbox) {
			$state = Mail_Service_Mailbox::status($mailbox);
			if ($state === 'importing') $importing[] = $mailbox;
			elseif ($mailbox['imaphost'] && (int)$mailbox['syncenabled'] && (int)$mailbox['syncblocked']) $problems[] = ['status' => $state] + $mailbox;
		}
		$service = null;
		try { $service = new Mail_Service_Mailbox(); } catch (RuntimeException $exception) {}
		$syncing = (bool)array_filter($mailboxes, static fn($mailbox) => $mailbox['imaphost'] && (int)$mailbox['syncenabled']);
		if ($retrieval) $retrieval['manage'] = $service && $service->manages($retrieval['mailbox']);
		return ['problems' => $problems, 'importing' => $importing, 'manage' => $service && $service->available(), 'retrieval' => $retrieval,
			'worker' => $syncing ? (new Mail_Model_Worker(Mail_Model_Database::adapter()))->banner($service && $service->admin()) : null];
	}

	// Read state changes are POST requests with the CSRF token (Application_Plugin_Csrf); opening a message changes nothing.
	private function post(): void
	{
		if (!$this->getRequest()->isPost()) throw new RuntimeException('MAIL_NOT_FOUND', 405);
	}

	public function readAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			$this->inbox()->mark($id, true);
			$context = $this->context($this->getRequest()->getPost());
		} catch (Exception $exception) { return $this->failure($exception); }
		if ($this->getRequest()->isXmlHttpRequest()) {
			$this->_helper->viewRenderer->setNoRender(true);
			$this->_helper->layout->disableLayout();
			// With the unread numbers per folder, which the navigation of a list shows.
			$this->getResponse()->setHeader('Content-Type', 'application/json', true)->setBody(json_encode(['seen' => true, 'unread' => (object)array_map(static fn(array $folders) => (object)$folders, $this->inbox()->unread())], JSON_THROW_ON_ERROR));
			return;
		}
		$this->back(['action' => 'message', 'id' => $id] + $context);
	}

	public function unreadAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			$this->inbox()->mark($id, false);
			$message = $this->inbox()->message($id);
			$context = $this->context($this->getRequest()->getPost());
		} catch (Exception $exception) { return $this->failure($exception); }
		$context = $this->home($message, $context);
		$this->back(['action' => 'index'] + $context + ['notice' => 'unread']);
	}

	// Marks the unread messages of the current list (folder or mailbox and filter) as read.
	public function readallAction()
	{
		try {
			$this->post();
			[$mailboxId, $folder] = $this->place($this->getRequest()->getPost());
			// An invalid request filter would widen the action to every message of the list; refused instead of ignored.
			$work = $this->getRequest()->getPost('work', '');
			if ($work !== '' && !in_array($work, Mail_Model_Inbox::WORK_FILTERS, true) || Mail_Model_Inbox::invalidAiFilter($this->getRequest()->getPost())) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$filter = Mail_Model_Inbox::filter($this->getRequest()->getPost());
			$this->inbox()->markAll($mailboxId, $filter, $this->zone(), $folder);
			$context = $this->context($this->getRequest()->getPost());
		} catch (Exception $exception) { return $this->failure($exception); }
		unset($context['page'], $context['after'], $context['before']);
		$this->back(['action' => 'index'] + $context + ['notice' => 'readall']);
	}

	/**
	 * Check of existing messages of the list (one shared INBOX, its filter over all pages) as it was shown: the newest
	 * message shown and the digest of the selection fix it. A filter that would be ignored is refused; a changed selection
	 * is not started and the list shows the current one. Nothing is sent here.
	 */
	public function bulkAction()
	{
		try {
			$this->post();
			$post = $this->getRequest()->getPost();
			[$mailboxId, $folder] = $this->place($post);
			$number = static fn($value) => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
			[$upto, $digest] = [$number($post['upto'] ?? null), $post['digest'] ?? null];
			if ($upto === false || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest) || Mail_Model_Inbox::invalidFilter($post)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$context = $this->context($post);
			try {
				$this->inbox()->bulkStart($mailboxId, $folder, Mail_Model_Inbox::filter($post), $this->zone(), $upto, $digest);
				$notice = 'ai_bulk';
			} catch (DomainException $exception) { $notice = ['MAIL_AI_BULK_NONE' => 'ai_bulk_none', 'MAIL_AI_BULK_SHARE' => 'ai_bulk_share'][$exception->getMessage()] ?? 'ai_bulk_changed'; }
		} catch (Exception $exception) { return $this->failure($exception); }
		unset($context['page'], $context['after'], $context['before']);
		$this->back(['action' => 'index'] + $context + ['notice' => $notice]);
	}

	/**
	 * Antworten vorbereiten (M4-2) for the open view of an INBOX list: GET shows which replies would be prepared for this
	 * user now and why the others are left out (Mail_Model_Inbox::prepareOffer()); it requests nothing. POST starts exactly
	 * that selection (prepareStart(), bound to the newest message and the digest shown) and goes back to the list. Nothing
	 * is sent and nothing goes into a draft.
	 */
	public function prepareAction()
	{
		try {
			$values = $this->getRequest()->isPost() ? $this->getRequest()->getPost() : $this->getRequest()->getQuery();
			[$mailboxId, $folder] = $this->place($values);
			if (Mail_Model_Inbox::invalidFilter($values)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$filter = Mail_Model_Inbox::filter($values);
			$context = $this->context($values);
			if (!$this->getRequest()->isPost()) {
				if (!in_array($this->getRequest()->getMethod(), ['GET', 'HEAD'], true)) throw new RuntimeException('MAIL_NOT_FOUND', 405);
				$offer = $this->inbox()->prepareOffer($mailboxId, $folder, $filter, $this->zone());
				if ($offer === null) throw new RuntimeException('MAIL_NOT_FOUND', 404);
				return $this->view->assign(['offer' => $offer, 'context' => $context, 'mailboxId' => $mailboxId, 'folder' => $folder, 'mailboxes' => $this->inbox()->mailboxes()]);
			}
			$number = static fn($value) => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
			[$upto, $digest] = [$number($values['upto'] ?? null), $values['digest'] ?? null];
			if ($upto === false || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			try {
				$result = $this->inbox()->prepareStart($mailboxId, $folder, $filter, $this->zone(), $upto, $digest);
				$notice = $result['dropped'] ? 'prepare_partial' : 'prepare_started';
			} catch (DomainException $exception) { $notice = ['MAIL_PREPARE_NONE' => 'prepare_none', 'MAIL_PREPARE_LIMIT' => 'prepare_limit'][$exception->getMessage()] ?? 'prepare_changed'; }
		} catch (Exception $exception) { return $this->failure($exception); }
		unset($context['page'], $context['after'], $context['before']);
		$this->back(['action' => 'index'] + $context + ['notice' => $notice]);
	}

	/**
	 * Durchsicht abschließen: messages of the list's place up to the newest one shown (upto) count as reviewed by this user;
	 * later arrivals stay new. Back to the list with its view and filter.
	 */
	public function reviewAction()
	{
		try {
			$this->post();
			$post = $this->getRequest()->getPost();
			[$mailboxId, $folder] = $this->place($post);
			$upto = filter_var($post['upto'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
			if ($upto === false) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$context = $this->context($post);
			// A narrowed list showed only part of the messages: finishing the review there would hide the others.
			$narrowed = Mail_Model_Inbox::narrowed(Mail_Model_Inbox::filter($post)) || Mail_Model_Inbox::invalidFilter($post);
			if (!$narrowed) $this->inbox()->review($mailboxId, $folder, $upto);
		} catch (Exception $exception) { return $this->failure($exception); }
		unset($context['page'], $context['after'], $context['before']);
		$this->back(['action' => 'index'] + $context + ['notice' => $narrowed ? 'review_narrowed' : 'reviewed']);
	}

	/**
	 * Marks a message as important, as kept („Behalten“ of a message to tidy up: no longer suggested, without urgency), to
	 * tidy up („Zum Aufräumen“: suggested, nothing open), as done (personal mailbox) or removes the mark; one click, back to the list at the same place, view, filter and page.
	 */
	public function markAction()
	{
		$script = $this->getRequest()->isXmlHttpRequest();
		try {
			$this->post();
			$id = $this->id('id');
			$mark = (string)$this->getRequest()->getPost('mark', '');
			$this->inbox()->flag($id, $mark);
			if ($script) return $this->markJson($mark, $this->getRequest()->getPost());
			$context = $this->home($this->inbox()->message($id), $this->context($this->getRequest()->getPost()));
		} catch (Exception $exception) { return $script ? $this->jsonFailure($exception) : $this->failure($exception); }
		$this->back(['action' => 'index'] + $context + ['notice' => 'mark_' . $mark]);
	}

	/**
	 * A mark set from a script of the list („Behalten“ and its undo, js/mail.js): the short text and the new move offers of
	 * the page the request names (its list, and the start view's messages to tidy up), each only its numbers and digest,
	 * so the page keeps its selection over all pages without reloading, and the numbers of the list (listCounts()).
	 */
	private function markJson(string $mark, array $values): void
	{
		try {
			[$mailboxId, $folder] = $this->place($values);
			$filter = Mail_Model_Inbox::filter($values);
			$offer = fn(array $listFilter) => ($found = $this->inbox()->moveOffer($mailboxId, $folder, $listFilter, $this->zone())) ? array_intersect_key($found, array_flip(['count', 'doubts', 'upto', 'digest'])) : null;
			$offers = ['list' => $offer(Mail_Model_Inbox::rest($filter, $folder)), 'tidy' => $offer(['view' => 'tidy', 'group' => '', 'rank' => ''] + $filter)];
		} catch (RuntimeException $exception) { $offers = null; }
		$this->json(['ok' => true, 'mark' => $mark, 'message' => $this->view->translate('MAIL_NOTICE_MARK_' . strtoupper($mark)), 'offers' => $offers, 'counts' => $this->listCounts($values)]);
	}

	/**
	 * "Behalten" for a whole tidy group (Mail_Model_Inbox::keepGroup()): its messages as the page counted them (view tidy,
	 * group, upto, digest), or with mark release "Freigeben" of those not checked yet; the session remembers them for the
	 * undo. Back to the page the group was shown on.
	 */
	public function keepgroupAction()
	{
		try {
			$this->post();
			$post = $this->getRequest()->getPost();
			$upto = filter_var($post['upto'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
			$digest = $post['digest'] ?? null;
			$mark = $post['mark'] ?? 'keep';
			if ($upto === false || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest) || !in_array($mark, Mail_Model_Inbox::GROUP_MARKS, true) || Mail_Model_Inbox::invalidFilter($post))
				throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$context = $this->context($post);
			try {
				$this->recent()->kept = ['ids' => $this->inbox()->keepGroup(Mail_Model_Inbox::filter($post), $this->zone(), $upto, $digest, $mark), 'at' => time(), 'mark' => $mark];
				$outcome = ['kept' => '1'];
			} catch (DomainException $exception) { $outcome = ['notice' => $mark . '_changed']; }
		} catch (Exception $exception) { return $this->failure($exception); }
		$view = is_string($post['listview'] ?? null) ? $post['listview'] : '';
		// A released group stays shown: its messages can now be moved together.
		$this->back(['action' => 'index'] + ['view' => $view === 'tidy' ? 'tidy' : null] + ($mark === 'release' && isset($outcome['kept']) ? ['group' => $context['group'] ?? null] : [])
			+ array_diff_key($context, ['view' => 1, 'group' => 1, 'page' => 1, 'after' => 1, 'before' => 1]) + $outcome);
	}

	// Undoes the user's last "Behalten" or "Freigeben" of a group within KEEP_UNDO seconds; back to the list.
	public function keepbackAction()
	{
		try {
			$this->post();
			$context = $this->context($this->getRequest()->getPost());
			$kept = $this->recent()->kept;
			unset($this->recent()->kept);
			$mark = is_array($kept) && ($kept['mark'] ?? 'keep') === 'release' ? 'release' : 'keep';
			$notice = is_array($kept) && time() - (int)$kept['at'] <= self::KEEP_UNDO && $this->inbox()->unkeep((array)$kept['ids'], $mark) ? $mark . '_back' : 'keep_gone';
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->back(['action' => 'index'] + $context + ['notice' => $notice]);
	}

	// The user's last "Behalten" or "Freigeben" of a group, named in the list address (kept=1) and still to undo: the mark and
	// the number of messages.
	private function kept(): ?array
	{
		$kept = $this->_getParam('kept') === '1' ? $this->recent()->kept : null;
		return is_array($kept) && time() - (int)$kept['at'] <= self::KEEP_UNDO ? ['mark' => ($kept['mark'] ?? 'keep') === 'release' ? 'release' : 'keep', 'count' => count((array)$kept['ids'])] : null;
	}

	// Stops the checks of existing messages of the list's mailbox, or of the list of all inboxes; back to the list.
	public function bulkstopAction()
	{
		try {
			$this->post();
			$post = $this->getRequest()->getPost();
			[$mailboxId, $folder] = $this->place($post);
			// Without a place: the checks of the list of all inboxes, in the mailboxes this user may edit.
			$this->inbox()->bulkStop($folder ? (int)$folder['id'] : $mailboxId);
			$context = $this->context($post);
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->back(['action' => 'index'] + $context + ['notice' => 'ai_bulk_stopped']);
	}

	/**
	 * Shared processing of a request: one click, no dialog. The revision of the state the user saw guards against outdated
	 * views; a conflict shows the message with its current state. After „done“ the list follows, otherwise the message.
	 */
	public function workAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			$action = (string)$this->getRequest()->getPost('op', '');
			$revision = filter_var($this->getRequest()->getPost('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967295]]);
			if ($revision === false) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$target = $action === 'assign' ? $this->id('user') : null;
			$context = $this->context($this->getRequest()->getPost());
			// Taken up in a row of the list or at the top of the message page: the state shown, so undo() can restore it.
			$return = $action === 'take' ? $this->returnTo($this->getRequest()->getPost()) : null;
			$before = $return !== null ? array_intersect_key($this->inbox()->message($id), array_flip(['workstate', 'workuserid', 'workby', 'workchanged', 'workrevision'])) : null;
			try {
				if ($before !== null && (int)$before['workrevision'] !== $revision) throw new RuntimeException('MAIL_WORK_CONFLICT', 409);
				$this->inbox()->work($id, $action, $revision, $target);
				$notice = 'work_' . $action;
			} catch (RuntimeException $exception) {
				if ($exception->getCode() !== 409) throw $exception;
				$notice = 'conflict';
			}
			if ($return !== null) {
				$message = $this->inbox()->message($id);
				return $this->decide($message, $context, $this->getRequest()->getPost(), $notice, $notice === 'work_take' ? ['kind' => 'work', 'before' => $before, 'revision' => (int)$message['workrevision']] : null, $return);
			}
			if ($notice === 'work_done') $context = $this->home($this->inbox()->message($id), $context);
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->back(($notice === 'work_done' ? ['action' => 'index'] : ['action' => 'message', 'id' => $id]) + $context + ['notice' => $notice]);
	}

	/**
	 * The matter of a message as people decide it and follow-ups (Mail_Service_Follow): what is to be done, the deadline,
	 * the team's or a private follow-up. Bound to the revision of the matter the page showed; a conflict shows the message
	 * with the current state. Back to the message, or with return=list (a decision taken in a row of the open view or of the
	 * first matters) back to that list and with return=message (at the top of the message page) back to the message, each
	 * with the outcome and "Rückgängig" (decide()). op undo takes back the user's last such decision (undo()).
	 */
	public function followAction()
	{
		try {
			$this->post();
			$post = $this->getRequest()->getPost();
			$id = $this->id('id');
			$text = static fn(string $name): string => is_string($post[$name] ?? null) ? $post[$name] : '';
			if ($text('op') === 'undo') return $this->undo($id, $post);
			$revision = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967295]]);
			if ($revision === false) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$context = $this->context($post);
			$message = $this->inbox()->message($id);
			$return = $this->returnTo($post);
			$scope = $text('scope') ?: 'team';
			$follow = new Mail_Service_Follow($this->zone());
			// What the team's matter held, so a decision of a row can be taken back; only while it is the state the row showed.
			$before = $return !== null && $scope === 'team' ? $follow->before($message, $text('op')) : null;
			// The need comes as one choice: waiting carries with whom we wait (waiting.customer).
			[$value, $waitingon] = $text('op') === 'need' ? array_pad(explode('.', $text('value'), 2), 2, '') : [$text('value'), ''];
			try {
				if ($before !== null && $before['revision'] !== $revision) throw new RuntimeException('MAIL_FOLLOW_CONFLICT', 409);
				$notice = $follow->change($message, $text('op'), $value, $revision, $waitingon, $scope);
			} catch (RuntimeException $exception) {
				if ($exception->getCode() !== 409 && $exception->getMessage() !== 'MAIL_FOLLOW_DATE') throw $exception;
				$notice = $exception->getCode() === 409 ? 'conflict' : 'follow_date';
			}
			$undo = $before !== null && $notice === 'follow_' . $text('op') ? ['kind' => 'follow', 'op' => $text('op'), 'values' => $before['values'], 'revision' => $follow->revision($message)] : null;
		} catch (Exception $exception) { return $this->failure($exception); }
		if ($return !== null) return $this->decide($message, $context, $post, $notice, $undo, $return);
		$this->back(['action' => 'message', 'id' => $id] + $context + ['notice' => $notice]);
	}

	// Where a decision with its outcome and "Rückgängig" returns to (decide(), undo()): the list it was taken in (list) or the
	// page of its message (message); null for any other value, whose form returns to the message with its notice alone.
	private function returnTo(array $post): ?string
	{
		return in_array($post['return'] ?? null, ['list', 'message'], true) ? $post['return'] : null;
	}

	/**
	 * After a decision taken in a row or at the top of the message page ($return, returnTo()): back to the same list (its
	 * place, filter and page as context() validated them) or to the message with that context, the outcome kept in the
	 * session for indexAction() and messageAction() (decision()) with what undo() may take back, and the page opened at the
	 * notice (#mail-decided: in the list before the row that followed it, nextrow, or at its top).
	 */
	private function decide(array $message, array $context, array $post, string $notice, ?array $undo, string $return): void
	{
		$next = $return === 'list' ? filter_var($post['nextrow'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) ?: null : null;
		$this->recent()->decided = ['id' => (int)$message['id'], 'notice' => $notice, 'undo' => $undo, 'next' => $next, 'at' => time()];
		$this->back(($return === 'list' ? ['action' => 'index'] + $this->home($message, $context) : ['action' => 'message', 'id' => (int)$message['id']] + $context) + ['decided' => (int)$message['id']], 'mail-decided');
	}

	/**
	 * "Rückgängig" of the notice after a decision of a row: takes back exactly what decide() recorded for this message, within
	 * KEEP_UNDO seconds, bound to the revision the decision left, so a change made since by anyone stays (decided_changed).
	 * The values come from the session, never from the request; the rights are checked again. Back to the list, or with
	 * return=message to the message (returnTo()).
	 */
	private function undo(int $id, array $post): void
	{
		$decided = $this->recent()->decided;
		$undo = is_array($decided) && $decided['id'] === $id && time() - (int)$decided['at'] <= self::KEEP_UNDO ? $decided['undo'] : null;
		unset($this->recent()->decided);
		$home = $context = $this->context($post);
		$notice = 'decided_gone';
		if ($undo !== null) {
			$message = $this->inbox()->message($id);
			try {
				if ($undo['kind'] === 'follow') (new Mail_Service_Follow($this->zone()))->restore($message, $undo['op'], $undo['values'], $undo['revision']);
				else $this->inbox()->workBack($id, $undo['revision'], $undo['before']);
				$notice = 'decided_back';
			} catch (RuntimeException $exception) {
				if ($exception->getCode() !== 409) throw $exception;
				$notice = 'decided_changed';
			}
			$home = $this->home($message, $context);
		}
		if ($this->returnTo($post) === 'message') $this->back(['action' => 'message', 'id' => $id] + $context + ['notice' => $notice]);
		else $this->back(['action' => 'index'] + $home + ['notice' => $notice], $notice === 'decided_back' ? 'mail-row-' . $id : '');
	}

	/**
	 * The decision of a row the list address names (decided=id), as decide() kept it in this user's session and within
	 * KEEP_UNDO seconds: its outcome, whether it can be taken back, the row it stands before, and where the message is now
	 * (Mail_Model_Inbox::rankOf(): its rank in Was ist offen?, null when it is not open any more).
	 */
	private function decision(): ?array
	{
		$id = filter_var($this->_getParam('decided'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$decided = $id ? $this->recent()->decided : null;
		if (!is_array($decided) || $decided['id'] !== $id || time() - (int)$decided['at'] > self::KEEP_UNDO) return null;
		try { $message = $this->inbox()->message($id); } catch (RuntimeException $exception) { return null; }
		return ['id' => $id, 'notice' => (string)$decided['notice'], 'undo' => $decided['undo'] !== null, 'next' => $decided['next'], 'subject' => (string)$message['subject'],
			'rank' => $this->inbox()->rankOf($message, $this->zone())];
	}

	/**
	 * Antwort vorschlagen (op request, with a tone), Vorschlag überarbeiten (op revise: a quick change by name or a change
	 * as free text) and In Antwortentwurf übernehmen (op take, with the chosen draft as
	 * target; "Mit n Anlagen übernehmen" (attach 1) also with the documents checked, "Nur Text übernehmen" without them):
	 * Mail_Service_Suggest, all bound to the suggestion the page showed (generation). A request or revision is written at once
	 * (Mail_Service_Suggest::now(), the cron takes it when that is not possible now); a script of the page receives the
	 * section, otherwise back to the message. Taking it puts it into the chosen reply draft and opens that draft in the
	 * editor, as does a suggestion taken before. Otherwise back to the message, which says why. Nothing is sent. GET: the
	 * section as it is now (the page reads it again while a suggestion is being written); it changes nothing.
	 */
	public function suggestAction()
	{
		try {
			if (in_array($this->getRequest()->getMethod(), ['GET', 'HEAD'], true)) {
				$message = $this->inbox()->message($this->id('id'));
				return $this->section('suggest', $message, $this->context($this->getRequest()->getQuery()));
			}
			$this->post();
			$post = $this->getRequest()->getPost();
			$id = $this->id('id');
			$context = $this->context($post);
			$message = $this->inbox()->message($id);
			$suggest = new Mail_Service_Suggest();
			$op = is_string($post['op'] ?? null) ? $post['op'] : '';
			$generation = is_scalar($post['generation'] ?? null) && preg_match('/^\d{1,9}$/D', (string)$post['generation']) ? (int)$post['generation'] : -1;
			if ($op === 'request' || $op === 'revise') {
				$shown = is_string($post['shown'] ?? null) ? $post['shown'] : '';
				try {
					// A quick change (Kürzer, Einfacher, …) goes as its wording in the user's language; free text as typed.
					$quick = is_string($post['quick'] ?? null) && in_array($post['quick'], Mail_Service_Suggest::QUICK, true) ? $this->view->translate('MAIL_SUGGEST_QUICK_' . strtoupper($post['quick']) . '_NOTE') : null;
					$notice = $op === 'revise' ? $suggest->revise($message, $generation, $quick ?? (is_string($post['change'] ?? null) ? $post['change'] : ''), $shown)
						: $suggest->request($message, is_string($post['tone'] ?? null) ? $post['tone'] : '', $generation, is_string($post['instruction'] ?? null) ? $post['instruction'] : '', $shown, ($post['anyway'] ?? null) === '1');
				} catch (DomainException $exception) { $notice = $op === 'revise' ? 'suggest_change' : 'suggest_instruction'; }
				if ($notice === 'suggest_requested') $notice = match ($this->now(static fn(Zend_Db_Adapter_Abstract $db, int $clientId, int $userId, callable $providers): string
					=> Mail_Service_Suggest::now($db, $clientId, $userId, (int)$message['id'], $providers))) {
					// Written, failed or ended: the section shows how; otherwise it shows that and why it waits.
					'done', 'failed', 'manual', 'discarded', 'kept' => null, 'key' => 'suggest_key', 'busy' => 'suggest_busy', default => $notice };
				if ($this->getRequest()->isXmlHttpRequest()) return $this->section('suggest', $message, $context, $notice);
			}
			elseif ($op === 'take') {
				try {
					$files = ($post['attach'] ?? null) === '1' && is_array($post['documents'] ?? null) ? array_values(array_filter($post['documents'], 'is_string')) : null;
					$draft = $suggest->take($message, $generation, is_string($post['target'] ?? null) ? $post['target'] : '', $files);
					$this->_helper->redirector->gotoUrl($this->view->url(['module' => 'mail', 'controller' => 'compose', 'action' => 'edit', 'id' => $draft['id']], 'default', true), ['prependBase' => false]);
					return;
				} catch (DomainException $exception) {
					$notice = match ($exception->getMessage()) {
						'MAIL_SUGGEST_SENDER' => 'suggest_sender', 'MAIL_SUGGEST_CHANGED' => 'suggest_changed', 'MAIL_SUGGEST_BASIS' => 'suggest_basis', 'MAIL_SUGGEST_CHOOSE' => 'suggest_choose',
						// A document no longer offered as shown, or too much together: nothing taken, the page shows the current choice.
						'MAIL_SUGGEST_DOCUMENTS' => 'suggest_documents', 'MAIL_COMPOSE_ATTACHMENTS_TOO_LARGE' => 'suggest_documents_large',
						// A draft that cannot take more text.
						default => 'suggest_draft',
					};
				} catch (RuntimeException $exception) {
					// The chosen draft changed or was closed meanwhile: the suggestion stays, the page shows the drafts as they are.
					if (!in_array($exception->getCode(), [409, 410], true)) throw $exception;
					$notice = 'suggest_draft_changed';
				}
			} else throw new RuntimeException('MAIL_NOT_FOUND', 404);
		} catch (Throwable $exception) { return $this->failure($exception); }
		$this->back(['action' => 'message', 'id' => $id] + $context + ['notice' => $notice]);
	}

	/**
	 * Runs what the user waits for at once (Mail_Service_AiWorker::interactive()) with the user's tenant and the providers
	 * of its own access, after the session is written, so the user's further requests do not wait for the call.
	 * @param callable(Zend_Db_Adapter_Abstract, int, int, callable): string $work
	 * @return string what $work returns; off where everything is left to the cron (Mail_Service_Ai::providers())
	 */
	private function now(callable $work): string
	{
		[$clientId, $userId] = DEEC_Mail_Access::context();
		$db = Mail_Model_Database::adapter();
		$providers = Mail_Service_Ai::providers($db);
		if ($providers === null) return 'off';
		Zend_Session::writeClose(false);
		return $work($db, $clientId, $userId, $providers);
	}

	/**
	 * The AI hint (ai) or the reply suggestion (suggest) of a message as a section of its page, as it is now, for a script
	 * of the page; never cached. $notice: what a request of the script led to.
	 */
	private function section(string $part, array $message, array $context, ?string $notice = null): void
	{
		$values = $part === 'ai' ? ['ai' => $this->inbox()->hint($message)] : ['suggest' => (new Mail_Service_Suggest())->state($message), 'knowledge' => $this->knowledge() ? ['query' => '', 'hits' => null] : null];
		if (reset($values) === null) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$this->view->assign($values + ['message' => $message, 'zone' => $this->zone(), 'context' => $this->home($message, $context), 'sectionNotice' => $notice]);
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		$this->getResponse()->setHeader('Cache-Control', 'no-store', true)->setBody($this->view->render('index/' . $part . '.phtml'));
	}

	/**
	 * Mit KI prüfen / Erneut versuchen / Erneut mit KI prüfen / Jetzt prüfen: requests the AI hint of a message of an INBOX
	 * whose hints are shown (editors of a shared, the owner of a personal mailbox), only from the state the page showed
	 * (seen): a repeated click or an old form changes nothing. A check of this message is made at once
	 * (Mail_Service_AiWorker::now(), the cron takes it when that is not possible now). A script of the page receives the
	 * section, otherwise back to the message, which shows the state.
	 */
	public function analyseAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			$outcome = $this->inbox()->analyse($id, false, self::seen($this->getRequest()->getPost('seen')) ?? '');
			$context = $this->context($this->getRequest()->getPost());
			if (in_array($outcome, ['requested', 'repeated'], true)) $this->now(static fn(Zend_Db_Adapter_Abstract $db, int $clientId, int $userId, callable $providers): string
				=> (new Mail_Service_AiWorker($db))->now($clientId, $userId, $id, $providers));
			if ($this->getRequest()->isXmlHttpRequest()) return $this->section('ai', $this->inbox()->message($id), $context);
		} catch (Throwable $exception) { return $this->failure($exception); }
		$this->back(['action' => 'message', 'id' => $id] + $context);
	}

	/**
	 * Mit KI prüfen for the messages ticked in the list (Mail_Model_Inbox::check()): only ticked rows the list offered to
	 * check (with the state it showed for each, seen[id]), never rows ticked for moving only and never "all pages", which
	 * is for moving only; new ones, failed ones and results again as shown, several within the share of the daily limit.
	 * Independent of the move permission. Read state and folders stay; back to the list at the same place, filter and page
	 * with the counts.
	 */
	public function checkAction()
	{
		try {
			$this->post();
			$post = $this->getRequest()->getPost();
			$picked = self::picks($post['pick'] ?? null);
			if (!$picked || count($picked) > Mail_Model_Inbox::SHOWN || !is_array($post['seen'] ?? [])) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$context = $this->context($post);
			$seen = [];
			foreach ($picked as $id) if (($shown = self::seen($post['seen'][$id] ?? null)) !== null) $seen[$id] = $shown;
			// More rows to check than one click checks: nothing is requested, the list says so (js/mail.js says it before sending).
			if (count($seen) > Mail_Model_Inbox::PICKABLE) return $this->back(['action' => 'index'] + $context + ['notice' => 'ai_select_many']);
			try {
				if (($post['everything'] ?? '') === '1') throw new DomainException('MAIL_AI_SELECT_ALL');
				$outcome = ['checked' => implode('-', $this->inbox()->check($seen))];
			} catch (DomainException $exception) {
				if (!in_array($exception->getMessage(), ['MAIL_AI_SELECT_SHARE', 'MAIL_AI_SELECT_NONE', 'MAIL_AI_SELECT_ALL'], true)) throw $exception;
				$outcome = ['notice' => strtolower(substr($exception->getMessage(), 5))];
			}
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->back(['action' => 'index'] + $context + $outcome);
	}

	// State of an AI check a page showed (Mail_Model_Inbox::seen()), null when missing or invalid.
	private static function seen($value): ?string
	{
		return is_string($value) && preg_match('/^(?:0|[1-9][0-9]{0,9}-[a-z]{4,9})$/D', $value) ? $value : null;
	}

	// Candidates to check that a move of all adds (add=id,id,…): message ids, each once, at most Mail_Service_Move::MAX; anything else is refused.
	private static function added(string $value): array
	{
		if ($value === '') return [];
		$ids = explode(',', $value);
		if (count($ids) > Mail_Service_Move::MAX || preg_grep('/^[1-9][0-9]{0,9}$/D', $ids, PREG_GREP_INVERT) || count(array_unique($ids)) !== count($ids)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$ids = array_map('intval', $ids);
		if (max($ids) > 2147483647) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		return $ids;
	}

	// Distinct message ids of ticked rows, null when the value is no list.
	private static function picks($values): ?array
	{
		return is_array($values) ? array_values(array_unique(array_filter(array_map(static fn($value) => is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) : false, $values)))) : null;
	}

	// Current AI hint section of a message for the bounded refresh while a check waits or runs; reads nothing else and marks nothing as read.
	public function hintAction()
	{
		try {
			if (!in_array($this->getRequest()->getMethod(), ['GET', 'HEAD'], true)) throw new RuntimeException('MAIL_NOT_FOUND', 405);
			$message = $this->inbox()->message($this->id('id'));
			$this->section('ai', $message, $this->context($this->getRequest()->getQuery()));
		} catch (Throwable $exception) { $this->failure($exception); }
	}

	// Longest text of a message unfolded in the list; the message page shows all of it.
	private const EXPAND_TEXT = 20000;
	// How long the "Behalten" of a group can be undone.
	private const KEEP_UNDO = 900;

	/**
	 * A message unfolded in its list (js/mail.js): its whole text as plain text (the text part, else the text of its HTML),
	 * its files (opened through attachmentAction), the latest other entries of its conversation in the user's mailboxes
	 * and whether the user has a reply suggestion of it; every way to the message page keeps the list context. Like the
	 * message page the request changes nothing: the script marks an unread message read through readAction.
	 */
	public function expandAction()
	{
		try {
			if (!in_array($this->getRequest()->getMethod(), ['GET', 'HEAD'], true)) throw new RuntimeException('MAIL_NOT_FOUND', 405);
			$message = $this->inbox()->message($this->id('id'));
			$text = trim((string)$message['bodytext']) !== '' ? (string)$message['bodytext'] : trim(Mail_Service_Ai::visible((string)$message['bodyhtml']));
			$thread = $this->inbox()->thread($message);
			$history = array_slice(array_values(array_filter($thread, static fn(array $row) => (int)$row['id'] !== (int)$message['id'])), -2);
			try { $suggested = (new Mail_Service_Suggest())->available($message); } catch (RuntimeException $exception) { $suggested = false; }
			$context = $this->home($message, $this->context($this->getRequest()->getQuery()));
			$this->view->assign(['message' => $message, 'text' => mb_substr($text, 0, self::EXPAND_TEXT, 'UTF-8'), 'cut' => mb_strlen($text, 'UTF-8') > self::EXPAND_TEXT, 'zone' => $this->zone(),
				'context' => $context, 'unverified' => $this->inbox()->unverifiedAttachments($message), 'history' => $history,
				'lines' => $this->inbox()->previews(array_column($history, 'id')), 'thread' => count($thread), 'suggested' => $suggested, 'reply' => $this->quick($message, $thread)]);
			$this->_helper->viewRenderer->setNoRender(true);
			$this->_helper->layout->disableLayout();
			$this->getResponse()->setBody($this->view->render('index/expand.phtml'));
		} catch (Throwable $exception) { $this->failure($exception); }
	}

	/**
	 * What the unfolded message offers for answering it in the list (Mail_Service_Compose::quick()): the reply with what it
	 * is bound to, a fresh editor token (only a random value: nothing is stored before the reply is sent), the follow-ups
	 * the user may take now (done, waiting with the counterpart when it is certain and the day: +3 working days, the AI's
	 * day as a proposal while its hints are shown), or the open draft, or null when only the editor can answer it.
	 */
	private function quick(array $message, array $thread): ?array
	{
		try {
			$compose = new Mail_Service_Compose();
			$quick = $compose->quick($compose->source((int)$message['id']), $thread);
		} catch (RuntimeException $exception) { return null; }
		if ($quick['state'] !== 'ready') return $quick;
		$follow = new Mail_Service_Follow($this->zone());
		$matter = $follow->matter($message);
		$state = $follow->state($message);
		$today = $follow->today()->format('Y-m-d');
		$ai = $state['ai'] !== null && $state['ai']['duedate'] !== null && $state['ai']['duedate'] >= $today ? (string)$state['ai']['duedate'] : null;
		return $quick + ['token' => Mail_Service_Compose::token(), 'seen' => $compose->latest((int)$message['id']), 'done' => $this->inbox()->finishable($message, (int)$message['workrevision']),
			'workrevision' => (int)$message['workrevision'], 'wait' => $matter['canedit'], 'followrevision' => $matter['revision'], 'waitingon' => $matter['canedit'] ? $follow->counterpart($message, $quick['to']) : null,
			'day' => $follow->workdays(3), 'today' => $today, 'aiday' => $ai];
	}

	/**
	 * Answers a message from its unfolded row (Mail_Service_Compose::quick()): the author's text in front of the reply
	 * the row showed, bound to it (bound: sender, recipients, subject, the original and its conversation; seen: the
	 * answers known then). Nothing else comes from the form: no recipients, sender, subject or files. The follow-up
	 * (after: done, wait with waitingon and day, or none) is checked before sending, and nothing is sent when it would be
	 * refused; the reply is then stored as the draft of the row's editor token and sent through Mail_Service_Send::send(),
	 * the one way of sending (a repeated request finds that draft and its attempt, and changes nothing more). The follow-up
	 * is taken only when the message was accepted by every recipient, with the right and revision checked then; when it
	 * fails the reply stays sent and the message open, with the reason: nothing is ever sent again. A script receives JSON
	 * (replyJson()), otherwise back to the list.
	 */
	public function replyAction()
	{
		try {
			$this->post();
			$post = $this->getRequest()->getPost();
			$id = $this->id('id');
			$string = static fn(string $name): string => is_string($post[$name] ?? null) ? $post[$name] : '';
			$number = static fn(string $name) => filter_var($post[$name] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967295]]);
			$after = $string('after');
			[$seen, $revision] = [$number('seen'), $number($after === 'wait' ? 'followrevision' : 'workrevision')];
			if (!in_array($after, ['done', 'wait', 'none'], true) || !preg_match(Mail_Service_Compose::TOKEN, $string('token')) || !preg_match('/^[0-9a-f]{64}$/D', $string('bound'))
				|| $seen === false || ($after !== 'none' && $revision === false)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$message = $this->inbox()->message($id);
			$context = $this->home($message, $this->context($post));
			$compose = new Mail_Service_Compose();
			$quick = $compose->quick($compose->source($id), $this->inbox()->thread($message));
			if ($quick['state'] !== 'ready' || !hash_equals($quick['bound'], $string('bound'))) return $this->replied($context, $id, 'changed');
			try { $text = Mail_Service_Compose::replyText($string('text')); }
			catch (DomainException $exception) { return $this->replied($context, $id, 'refused', ['reason' => $exception->getMessage(), 'field' => 'text']); }
			$follow = new Mail_Service_Follow($this->zone());
			$waitingon = '';
			// The follow-up as it would be taken now: a predictable refusal sends nothing. A repeated request of a message sent
			// already (a second click, a lost answer) skips it: the follow-up went with the first attempt, which is reported.
			if (!$compose->closed($string('token'))) try {
				if ($after === 'done' && !$this->inbox()->finishable($message, (int)$revision)) throw new RuntimeException($message['mailboxtype'] === 'shared' && !(int)$message['canwork'] ? 'MAIL_DENIED' : 'MAIL_WORK_CONFLICT', 409);
				if ($after === 'wait') {
					$waitingon = $follow->counterpart($message, $quick['to']) ?? $string('waitingon');
					$follow->check($message, $waitingon, $string('day'), (int)$revision);
				}
			} catch (RuntimeException $exception) {
				$reason = ['MAIL_FOLLOW_WAITINGON' => 'MAIL_REPLY_WAITINGON', 'MAIL_FOLLOW_DATE' => 'MAIL_REPLY_DAY_INVALID', 'MAIL_DENIED' => 'MAIL_REPLY_FOLLOW_DENIED'][$exception->getMessage()] ?? 'MAIL_REPLY_FOLLOW_CHANGED';
				return $this->replied($context, $id, 'refused', ['reason' => $reason, 'field' => ['MAIL_REPLY_WAITINGON' => 'waitingon', 'MAIL_REPLY_DAY_INVALID' => 'day'][$reason] ?? null]);
			}
			$values = $quick['values'];
			$values['body'] = $text . substr($values['body'], strlen('<p></p>'));
			// Text and quotation together may still exceed the length limit: refused before anything is stored.
			try { $draft = $compose->claim($string('token'), $values + ['seen' => (string)$seen]); }
			catch (DomainException $exception) { return $this->replied($context, $id, 'refused', ['reason' => $exception->getMessage(), 'field' => 'text']); }
			// The token's message was sent already with another text, or changed meanwhile: kept as a draft, never sent from here.
			if ($draft['state'] === 'copy') return $this->replied($context, $id, 'changed', ['draft' => $draft['id']]);
			try { $send = (new Mail_Service_Send($compose))->send($draft['id'], $draft['revision']); }
			catch (RuntimeException | DomainException $exception) {
				if ($exception instanceof RuntimeException && !in_array($exception->getCode(), [409, 410], true)) throw $exception;
				return $this->replied($context, $id, 'refused', ['reason' => $exception->getMessage(), 'draft' => $draft['id']]);
			}
			$result = ['send' => (int)$send['id'], 'to' => implode(', ', $quick['to'])];
			// A repeated request (the draft was closed with this very state) reports the attempt and takes nothing again.
			if ($send['state'] !== 'accepted' || $draft['state'] === 'closed') return $this->replied($context, $id, $send['state'] === 'accepted' ? 'sent' : 'open', $result + ['reason' => 'MAIL_REPLY_UNCONFIRMED']);
			try {
				if ($after === 'done') $this->inbox()->finish($message, (int)$revision);
				if ($after === 'wait') $follow->wait($message, $waitingon, $string('day'), (int)$revision);
			} catch (RuntimeException $exception) {
				return $this->replied($context, $id, 'open', $result + ['reason' => $exception->getCode() === 403 ? 'MAIL_REPLY_FOLLOW_DENIED' : 'MAIL_REPLY_FOLLOW_CHANGED']);
			}
			return $this->replied($context, $id, ['done' => 'done', 'wait' => 'wait', 'none' => 'sent'][$after], $result + ($after === 'wait' ? ['day' => $string('day')] : []));
		} catch (Exception $exception) {
			if ($this->getRequest()->isXmlHttpRequest()) return $this->jsonFailure($exception);
			return $this->failure($exception);
		}
	}

	/**
	 * The outcome of a reply from the list: done, wait or sent (sent and the follow-up taken), open (sent, the message
	 * stays open: reason), refused or changed (nothing sent; a draft that was stored is opened in the editor).
	 */
	private function replied(array $context, int $id, string $state, array $result = []): void
	{
		$t = fn(string $key) => $this->view->translate($key);
		$day = isset($result['day']) ? (new IntlDateFormatter((string)Zend_Registry::get('Zend_Locale'), IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE, $this->zone()->getName()))
			->format(new DateTimeImmutable($result['day'], $this->zone())) : '';
		$text = match ($state) {
			'done' => sprintf($t('MAIL_REPLY_DONE'), $result['to']),
			'wait' => sprintf($t('MAIL_REPLY_WAIT'), $result['to'], $day),
			'sent' => sprintf($t('MAIL_REPLY_SENT'), $result['to']),
			'open' => sprintf($t('MAIL_REPLY_OPEN'), $result['to']) . ' ' . $t($result['reason']),
			'changed' => $t('MAIL_REPLY_CHANGED'),
			// The sending refusals that name it already.
			default => (in_array($result['reason'], ['MAIL_REPLY_RUNNING', 'MAIL_REPLY_RESPONSIBLE'], true) ? '' : $t('MAIL_REPLY_NOT_SENT') . ' ') . $t($result['reason']),
		};
		$url = fn(string $action, array $params) => $this->view->url(['module' => 'mail', 'controller' => 'compose', 'action' => $action] + $params, 'default', true);
		$view = isset($result['send']) ? $url('view', ['id' => $result['send']]) : null;
		$editor = isset($result['send']) ? null : (isset($result['draft']) ? $url('edit', ['id' => $result['draft']]) : $url('edit', []) . '?' . http_build_query(['kind' => 'reply', 'source' => $id]));
		if ($this->getRequest()->isXmlHttpRequest()) {
			$this->json(['ok' => in_array($state, ['done', 'wait', 'sent', 'open'], true), 'state' => $state, 'message' => $text, 'view' => $view, 'editor' => $editor, 'field' => $result['field'] ?? null]);
			return;
		}
		// Without scripts (the row is unfolded only with them) back to the list, which names the outcome.
		$this->back(['action' => 'index'] + $context + ['notice' => 'reply_' . $state]);
	}

	/**
	 * Moves messages on the mail server (Mail_Service_Move): one message (id, from its page or a row of a list, only from
	 * the location shown: at) or messages of the list (all over all pages with upto and digest, or the ticked ones) into
	 * the target role. The move runs at once when no retrieval holds the mailbox, otherwise with the next one; the list
	 * shows its outcome, a script of the list receives it as JSON (moveJson()).
	 */
	public function moveAction()
	{
		$script = $this->getRequest()->isXmlHttpRequest();
		try {
			$this->post();
			$post = $this->getRequest()->getPost();
			$text = static fn(string $name) => is_string($post[$name] ?? null) ? $post[$name] : '';
			if (!in_array($text('target'), Mail_Service_Move::TARGETS, true)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$context = $this->context($post);
			$one = ($post['id'] ?? '') !== '';
			try {
				if ($one) {
					$message = $this->inbox()->message($this->id('id'));
					$context = $this->home($message, $context);
					$job = $this->inbox()->moveMessage((int)$message['id'], $text('target'), $text('token'), $text('at') !== '' ? $text('at') : null);
				} else {
					[$mailboxId, $folder] = $this->place($post);
					$shown = self::picks(explode(',', $text('shown')));
					$picked = self::picks($post['pick'] ?? []);
					if ($picked === null || count($picked) > Mail_Service_Move::MAX) throw new RuntimeException('MAIL_NOT_FOUND', 404);
					$job = $this->inbox()->moveStart($mailboxId, $folder, Mail_Model_Inbox::rest(Mail_Model_Inbox::filter($post), $folder), $this->zone(), ['target' => $text('target'), 'token' => $text('token'),
						'all' => $text('everything') === '1', 'upto' => (int)filter_var($text('upto'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647, 'default' => 0]]),
						'digest' => $text('digest'), 'shown' => array_slice($shown, 0, Mail_Model_Inbox::SHOWN), 'picked' => $picked, 'except' => array_slice(self::picks(explode(',', $text('except'))), 0, Mail_Service_Move::MAX),
						'add' => self::added($text('add'))]);
				}
			} catch (DomainException $exception) {
				if (!in_array($exception->getMessage(), ['MAIL_MOVE_NONE', 'MAIL_MOVE_DELETED', 'MAIL_MOVE_CHANGED', 'MAIL_MOVE_MAX', 'MAIL_MOVE_MIXED'], true)) throw $exception;
				$notice = strtolower(substr($exception->getMessage(), 5));
				if ($script) return $this->json(['ok' => false, 'state' => 'changed', 'message' => $this->view->translate($one ? 'MAIL_ROW_MOVE_' . strtoupper(substr($notice, 5)) : 'MAIL_NOTICE_' . strtoupper($notice))]);
				// A changed list names how many the move of all offered and offers now.
				$was = $notice === 'move_changed' && $text('everything') === '1' && preg_match('/^(0|[1-9][0-9]{0,4})$/D', $text('count')) ? ['was' => $text('count')] : [];
				return $this->back(['action' => 'index'] + $context + ['notice' => $notice] + $was);
			}
			$this->moveNow($job['mailboxes'] ?? [$job['mailbox']]);
		} catch (Exception $exception) { return $script ? $this->jsonFailure($exception) : $this->failure($exception); }
		if ($script) return $this->moveJson($job['jobs'] ?? [$job['job']], $post);
		// One message leaves the page it was on; moving many can empty later pages. A tidy group moved from the start view or
		// the tidy overview returns there, not to its own list.
		if (!$one && in_array($text('listview'), ['start', 'tidy'], true)) $context = ['view' => $text('listview') === 'tidy' ? 'tidy' : null] + array_diff_key($context, ['view' => 1, 'group' => 1]);
		$this->back(['action' => 'index'] + ($one ? $context : array_diff_key($context, ['page' => 1, 'after' => 1, 'before' => 1])) + ['moved' => implode(',', $job['jobs'] ?? [$job['job']])]);
	}

	// Executes the moves now in the mailboxes of one request, one after the other while the time of one execution lasts;
	// the others run with the next retrieval.
	private function moveNow(array $mailboxes): void
	{
		$started = microtime(true);
		foreach ($mailboxes as $mailbox) {
			if (microtime(true) - $started >= Mail_Service_Move::NOW) break;
			$this->inbox()->moveNow((int)$mailbox);
		}
	}

	// Jobs named in a request (move=id or move=id,id,…, at most one per mailbox of a move of all inboxes); null otherwise.
	private static function jobList($value): ?array
	{
		if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}(,[1-9][0-9]{0,9}){0,' . (Mail_Model_Inbox::MOVE_PLACES - 1) . '}$/D', $value)) return null;
		$ids = array_values(array_unique(array_map('intval', explode(',', $value))));
		return max($ids) <= 2147483647 ? $ids : null;
	}

	// Moves the messages of an executed move back to the folder they came from; back to the list with its outcome.
	public function movebackAction()
	{
		$script = $this->getRequest()->isXmlHttpRequest();
		try {
			$this->post();
			$token = $this->getRequest()->getPost('token');
			$ids = self::jobList($this->getRequest()->getPost('move'));
			$tokens = is_string($token) ? explode(',', $token) : [];
			if ($ids === null || count($tokens) !== count($ids)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$job = count($ids) === 1 ? $this->inbox()->moveBack($ids[0], $tokens[0]) : $this->inbox()->moveBackAll($ids, $tokens);
			$context = $this->context($this->getRequest()->getPost());
			$this->moveNow($job['mailboxes'] ?? [$job['mailbox']]);
		} catch (DomainException $exception) {
			if ($exception->getMessage() !== 'MAIL_MOVE_NONE') return $script ? $this->jsonFailure($exception) : $this->failure($exception);
			if ($script) return $this->json(['ok' => false, 'state' => 'changed', 'message' => $this->view->translate('MAIL_NOTICE_MOVE_GONE')]);
			return $this->back(['action' => 'index'] + $this->context($this->getRequest()->getPost()) + ['notice' => 'move_gone']);
		} catch (Exception $exception) { return $script ? $this->jsonFailure($exception) : $this->failure($exception); }
		// Part of a move of all inboxes no longer where the move put it: the outcome names what came back and says so.
		$part = ($job['skipped'] ?? 0) > 0;
		if ($script) return $this->moveJson($job['jobs'] ?? [$job['job']], $this->getRequest()->getPost(), $part);
		$this->back(['action' => 'index'] + array_diff_key($context, ['page' => 1, 'after' => 1, 'before' => 1]) + ['moved' => implode(',', $job['jobs'] ?? [$job['job']])] + ($part ? ['notice' => 'move_back_part'] : []));
	}

	/**
	 * State of a shown list for its automatic update (js/mail.js): a short digest of what the list shows this user at its
	 * place with its filter (Mail_Model_Inbox::state()), never contents. Only the page's own user in its tenant asks
	 * (context); rights and place are checked on every request, after them the session answers the same list again from
	 * its one remembered state within 20 seconds.
	 */
	public function stateAction()
	{
		try {
			if (!in_array($this->getRequest()->getMethod(), ['GET', 'HEAD'], true)) throw new RuntimeException('MAIL_NOT_FOUND', 405);
			$inbox = $this->inbox();
			[$clientId, $userId] = DEEC_Mail_Access::context() ?? [0, 0];
			if ($this->getRequest()->getQuery('context') !== $userId . ':' . $clientId) throw new RuntimeException('MAIL_DENIED', 403);
			$values = $this->getRequest()->getQuery();
			[$mailboxId, $folder] = $this->place($values);
			if ($folder === null && $mailboxId !== null && !$inbox->member($mailboxId)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$filter = Mail_Model_Inbox::filter($values);
			$key = json_encode([$userId, $clientId, $mailboxId, $folder['folderid'] ?? null, $filter]);
			$recent = $this->recent();
			$kept = $recent->state ?? null;
			if (!is_array($kept) || $kept['key'] !== $key || time() - $kept['at'] >= 20) $recent->state = $kept = ['key' => $key, 'at' => time(), 'state' => $this->stateDigest($mailboxId, $folder, $filter)];
			$this->json(['state' => $kept['state']]);
		} catch (Exception $exception) { $this->jsonFailure($exception); }
	}

	// $state: the state start() read with the start view, else read here.
	private function stateDigest(?int $mailboxId, ?array $folder, array $filter, ?string $state = null): string
	{
		return substr(hash('sha256', $state ?? $this->inbox()->state($mailboxId, $folder, $filter, $this->zone())), 0, 16);
	}

	// Address of the state of the list (stateAction()): its place as the page shows it and its filter.
	private function stateUrl(?int $mailboxId, ?array $folder, array $filter): string
	{
		$query = ['folder' => $folder ? (int)$folder['folderid'] : null, 'mailbox' => $folder ? null : $mailboxId];
		foreach ($filter as $name => $value) $query[$name] = is_bool($value) ? ($value ? '1' : null) : $value;
		$query = http_build_query(array_filter($query, static fn($value) => $value !== null && $value !== ''), '', '&', PHP_QUERY_RFC3986);
		return $this->view->url(['module' => 'mail', 'controller' => 'index', 'action' => 'state'], 'default', true) . ($query !== '' ? '?' . $query : '');
	}

	// Outcome of a move of this user for a script of the list that waits for it (GET move=id).
	public function moveresultAction()
	{
		try {
			$ids = self::jobList($this->_getParam('move'));
			if ($ids === null) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			return $this->moveJson($ids, $this->getRequest()->getQuery());
		} catch (Exception $exception) { return $this->jsonFailure($exception); }
	}

	/**
	 * Outcome of a move of this user as JSON for a script of the list: state done, waiting (for a retrieval or a comparison),
	 * unclear or failed (with the reason), a short text, the move back while it is possible, the new numbers of the list
	 * (place and filter of the request) and of unread messages per folder and, for an INBOX list, per rank and of the
	 * tidy-up groups. Other moves are not found.
	 */
	private function moveJson(array $jobIds, array $values, bool $part = false): void
	{
		$result = $this->inbox()->moveResults($jobIds);
		if (!$result) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$state = $result['waiting'] ? 'waiting' : ($result['unclear'] ? 'unclear' : ($result['remaining'] ? 'failed' : 'done'));
		$target = (string)($result['target']['role'] ?? '') === '' && $result['target']['name'] === Mail_Service_Folders::INBOX ? 'inbox' : (string)($result['target']['role'] ?? '');
		$message = match ($state) {
			// Several messages (a tidy group) with their number and the folder, one message in a word.
			'done' => $result['moved'] > 1 ? sprintf($this->view->translate($result['restore'] ? 'MAIL_MOVED_BACK' : 'MAIL_MOVED'), Mail_Service_Folders::label($result['target'], fn(string $key) => $this->view->translate($key)), $result['moved'])
				: $this->view->translate($result['restore'] ? 'MAIL_ROW_MOVED_BACK' : (in_array($target, Mail_Service_Move::TARGETS, true) ? 'MAIL_ROW_MOVED_' . strtoupper($target) : 'MAIL_ROW_MOVED')),
			'waiting' => $this->view->translate('MAIL_ROW_MOVE_WAITING'),
			'unclear' => $this->view->translate('MAIL_ROW_MOVE_UNCLEAR'),
			default => implode(' ', array_map(fn(string $reason) => $this->view->translate('MAIL_MOVE_REASON_' . strtoupper($reason)), array_keys($result['remaining']))),
		};
		$this->json(['ok' => $state !== 'failed', 'job' => $result['id'], 'state' => $state, 'moved' => $result['moved'], 'message' => $message . ($part ? ' ' . $this->view->translate('MAIL_NOTICE_MOVE_BACK_PART') : ''),
			'back' => $result['back'] ? ['move' => $result['backid'] ?? $result['id'], 'token' => $result['token']] : null, 'counts' => $this->listCounts($values)]);
	}

	/**
	 * The numbers of the list the request names after a change from a script (a move, „Behalten“), as the page shows them:
	 * its total (a list without the messages to tidy up counts them too) and the unread per folder; of an INBOX list also what
	 * is open per rank and what can be tidied up. null where the place is no longer offered.
	 */
	private function listCounts(array $values): ?array
	{
		try {
			[$mailboxId, $folder] = $this->place($values);
			$filter = Mail_Model_Inbox::filter($values);
			$listFilter = Mail_Model_Inbox::rest($filter, $folder);
			$counts = ['total' => $this->inbox()->total($mailboxId, $folder, $listFilter, $this->zone()), 'unread' => (object)array_map(static fn(array $folders) => (object)$folders, $this->inbox()->unread())];
			if ($folder === null || $folder['folder'] === Mail_Service_Folders::INBOX) {
				$ranks = [];
				$byRank = $this->inbox()->ranks($mailboxId, $folder, $filter, $this->zone());
				foreach ($byRank as $rank => $number) if (isset(Mail_Model_Inbox::OPEN_RANKS[$rank])) $ranks[Mail_Model_Inbox::OPEN_RANKS[$rank]] = $number;
				$tidy = $this->inbox()->tidy($mailboxId, $folder, $filter, $this->zone(), 0);
				// The first number is that of the actual open tasks; waiting and those to review have their own.
				$counts += ['open' => Mail_Model_Inbox::tasks($byRank), 'ranks' => (object)$ranks, 'tidy' => $tidy['total'], 'single' => $tidy['single']];
				// The start view also counts what is done and what is pure information.
				if (($values['view'] ?? '') === '') $counts += $this->inbox()->settled($mailboxId, $folder, $filter, $this->zone());
				if ($listFilter['rest']) $counts['total'] += $tidy['total'];
			}
			return $counts;
		} catch (RuntimeException $exception) { return null; }
	}

	private function json(array $data, int $code = 200): void
	{
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		$this->getResponse()->setHttpResponseCode($code)->setHeader('Content-Type', 'application/json', true)->setHeader('Cache-Control', 'no-store', true)
			->setBody(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
	}

	// A failed request of a script: the code and a short text, without details.
	private function jsonFailure(Exception $exception): void
	{
		$code = DEEC_UpdateDatabase::unavailable($this->getResponse(), $exception, $exception instanceof RuntimeException && in_array($exception->getCode(), [403, 404, 405], true) ? $exception->getCode() : 500);
		if ($code === 500) error_log('Mail action failed: ' . get_class($exception));
		if ($code === 405) $this->getResponse()->setHeader('Allow', $this->getRequest()->getActionName() === 'state' ? 'GET, HEAD' : 'POST', true);
		$this->json(['ok' => false, 'state' => 'error', 'message' => $this->view->translate([403 => 'MAIL_DENIED', 500 => 'MAIL_ROW_FAILED', 503 => 'ERROR_UPDATE_PENDING'][$code] ?? 'MAIL_NOT_FOUND')], $code);
	}

	// Counts of the user's Mit KI prüfen named in the list address (checked=new-repeat-pending-skipped).
	private function checked(): ?array
	{
		$value = $this->_getParam('checked');
		return is_string($value) && preg_match('/^(\d{1,3})-(\d{1,3})-(\d{1,3})-(\d{1,3})$/D', $value, $match) ? array_combine(['new', 'repeat', 'pending', 'skipped'], array_map('intval', array_slice($match, 1))) : null;
	}

	// Outcome of a move of this user named in the list address (moved=id); other moves show nothing.
	private function moved(): ?array
	{
		$ids = self::jobList($this->_getParam('moved'));
		return $ids ? $this->inbox()->moveResults($ids) : null;
	}

	// The owner of a personal mailbox retrieves a folder that is not retrieved automatically; back to that folder.
	public function folderAction()
	{
		try {
			$this->post();
			$folder = $this->inbox()->folder($this->id('folder'));
			if (!$this->mailboxes()) throw new RuntimeException('MAIL_DENIED', 403);
			$this->mailboxes()->folder((int)$folder['id'], (int)$folder['folderid'], true);
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->back(['action' => 'index', 'folder' => (int)$folder['folderid'], 'notice' => 'folder']);
	}

	/**
	 * Confirms, corrects or removes assignments of a message (add[] and remove[] as type:id) on the version of the
	 * assignments the user saw (state). Scripts of ERP pages receive JSON, forms return to the message with its context.
	 */
	public function linkAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			$post = $this->getRequest()->getPost();
			if (!is_array($post['add'] ?? []) || !is_array($post['remove'] ?? []) || !is_string($post['state'] ?? null)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$add = Mail_Service_Links::keys($post['add'] ?? []);
			$remove = Mail_Service_Links::keys($post['remove'] ?? []);
			if (!$add && !$remove) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$context = $this->context($post);
			$notice = $this->linked(fn(Mail_Service_Links $links) => $links->change($id, $post['state'], $add, $remove), $add && $remove ? 'link_corrected' : ($add ? 'link_added' : 'link_removed'));
		} catch (Exception $exception) { return $this->linkFailure($exception); }
		$this->linkResult($id, $notice, $context);
	}

	/**
	 * Creates a contact, or a contact person of an existing contact, for an address of the message and links it in one
	 * transaction. Nothing is created before this request: cancelling the form leaves no data behind.
	 */
	public function contactAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			$post = $this->getRequest()->getPost();
			if (!is_string($post['state'] ?? null)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$context = $this->context($post);
			try {
				$text = static fn(string $name) => is_string($post[$name] ?? '') ? trim((string)preg_replace('/\s+/u', ' ', $post[$name] ?? '')) : null;
				$values = ['name1' => $text('name1'), 'firstname' => $text('firstname'), 'lastname' => $text('lastname')];
				$roles = $post['roles'] ?? [];
				$parent = $this->id('parent', true);
				$address = DEEC_Filter::email(is_string($post['address'] ?? null) ? $post['address'] : '');
				if (in_array(null, $values, true) || !is_array($roles) || array_diff($roles, Mail_Service_Links::ROLES) || $address === null || !DEEC_Filter::isValidEmail($address)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
				foreach ($values as $value) if (mb_strlen($value, 'UTF-8') > 255) throw new RuntimeException('MAIL_LINK_INVALID', 422);
				if ($parent === null ? $values['name1'] === '' || !$roles : $values['lastname'] === '') throw new RuntimeException('MAIL_LINK_INVALID', 422);
				$notice = $this->linked(fn(Mail_Service_Links $links) => (bool)$links->create($id, $post['state'], $address, $values + ['parent' => $parent ?? 0, 'roles' => array_values(array_unique($roles))]),
					$parent === null ? 'contact_created' : 'person_created');
			} catch (RuntimeException $exception) {
				if ($exception->getCode() !== 422) throw $exception;
				$notice = 'link_invalid';
			}
		} catch (Exception $exception) { return $this->linkFailure($exception); }
		$this->linkResult($id, $notice, $context);
	}

	// Runs a change of the assignments; an outdated view or an address known meanwhile become notices on the message.
	private function linked(callable $change, string $notice): string
	{
		try {
			return $change(new Mail_Service_Links()) ? $notice : 'link_unchanged';
		} catch (RuntimeException $exception) {
			if ($exception->getCode() !== 409) throw $exception;
			return $exception->getMessage() === 'MAIL_LINK_KNOWN' ? 'link_known' : 'link_conflict';
		}
	}

	private function linkResult(int $id, string $notice, array $context): void
	{
		if ($this->getRequest()->isXmlHttpRequest()) {
			$this->_helper->viewRenderer->setNoRender(true);
			$this->_helper->layout->disableLayout();
			$this->getResponse()->setHeader('Content-Type', 'application/json', true)->setBody(json_encode(['ok' => !in_array($notice, ['link_conflict', 'link_known', 'link_invalid'], true), 'notice' => $notice,
				'message' => $this->view->translate('MAIL_NOTICE_' . strtoupper($notice))]));
			return;
		}
		$this->back(['action' => 'message', 'id' => $id] + $context + ['notice' => $notice]);
	}

	private function linkFailure(Exception $exception)
	{
		if (!$this->getRequest()->isXmlHttpRequest()) {
			// A right withdrawn since the page was shown: back to the still visible message, which shows what the user may do.
			if ($exception instanceof RuntimeException && $exception->getMessage() === 'MAIL_LINK_DENIED') return $this->back(['action' => 'message', 'id' => $this->id('id')] + $this->context($this->getRequest()->getPost()) + ['notice' => 'link_denied']);
			return $this->failure($exception);
		}
		$code = DEEC_UpdateDatabase::unavailable($this->getResponse(), $exception, $exception instanceof RuntimeException && in_array($exception->getCode(), [403, 404, 405], true) ? $exception->getCode() : 500);
		if ($code === 500) error_log('Mail link failed: ' . get_class($exception));
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		$this->getResponse()->setHttpResponseCode($code)->setHeader('Content-Type', 'application/json', true)
			->setBody(json_encode(['ok' => false, 'message' => $this->view->translate([403 => 'MAIL_LINK_DENIED', 503 => 'ERROR_UPDATE_PENDING'][$code] ?? 'MAIL_LINK_FAILED')]));
	}

	// Writing for this user: whether a sender is usable and the number of own open drafts; null when writing is not possible.
	private function writer(): ?array
	{
		try {
			$compose = new Mail_Service_Compose();
			$drafts = $compose->draftCount();
			return $compose->available() || $drafts ? ['available' => $compose->available(), 'drafts' => $drafts] : null;
		} catch (RuntimeException $exception) { return null; }
	}

	/**
	 * Answering a message: the kinds this reader may write from it (only with the send permission of its mailbox's sender)
	 * and who answered it already, which every reader sees (without content or recipients).
	 */
	private function answers(array $message): array
	{
		$replies = Mail_Service_Send::replies(Mail_Model_Database::adapter(), (int)$message['clientid'], (int)$message['id']);
		try {
			$compose = new Mail_Service_Compose();
			$usable = array_filter($compose->allowed('reply', $compose->source((int)$message['id'])), static fn(array $identity) => $identity['problem'] === null);
		} catch (RuntimeException $exception) { $usable = []; }
		return ['answer' => $usable ? ['reply', 'replyall', 'forward'] : [], 'replies' => $replies];
	}

	private function mailboxes(): ?Mail_Service_Mailbox
	{
		try { return new Mail_Service_Mailbox(); } catch (RuntimeException $exception) { return null; }
	}

	// Without a list context (a direct link) the way back leads to the folder of the message.
	private function home(array $message, array $context): array
	{
		if (isset($context['folder']) || isset($context['mailbox']) || isset($context['all']) || isset($context['origin'])) return $context;
		return ($message['folderid'] !== null ? ['folder' => (int)$message['folderid']] : ['mailbox' => (int)$message['mailboxid']]) + $context;
	}

	// Redirects to an action of this controller with $params as its query; $anchor is a fixed id of that page, never input.
	private function back(array $params, string $anchor = ''): void
	{
		$query = array_diff_key($params, ['action' => 1, 'id' => 1]);
		$url = $this->view->url(['module' => 'mail', 'controller' => 'index', 'action' => $params['action']] + (isset($params['id']) ? ['id' => $params['id']] : []), 'default', true);
		$this->_helper->redirector->gotoUrl($url . ($query ? '?' . http_build_query($query) : '') . ($anchor !== '' ? '#' . $anchor : ''), ['prependBase' => false]);
	}

	private function notice(): ?string
	{
		$notice = (string)$this->_getParam('notice', '');
		return in_array($notice, ['unread', 'readall', 'folder', 'work_done', 'ai_bulk', 'ai_bulk_none', 'ai_bulk_changed', 'ai_bulk_share', 'ai_bulk_stopped', 'reviewed', 'review_narrowed', 'mark_important', 'mark_keep', 'mark_tidy', 'mark_done', 'mark_clear', 'keep_changed', 'keep_back', 'keep_gone', 'release_changed', 'release_back', 'move_none', 'move_back_part', 'move_deleted', 'move_changed', 'move_max', 'move_gone', 'move_mixed', 'ai_select_share', 'ai_select_none', 'ai_select_all', 'ai_select_many', 'prepare_started', 'prepare_partial', 'prepare_none', 'prepare_limit', 'prepare_changed', 'reply_done', 'reply_wait', 'reply_sent', 'reply_open', 'reply_changed', 'reply_refused', 'decided_back', 'decided_changed', 'decided_gone'], true) ? $notice : null;
	}

	public function messageAction()
	{
		try {
			$message = $this->inbox()->message($this->id('id'));
			$html = $message['bodyhtml'] !== null ? DEEC_Mail_Html::sanitize($message['bodyhtml']) : null;
			if ($html !== null && trim(strip_tags($html['html'], '<img>')) === '') $html = null;
			$format = $html !== null && $this->_getParam('format') !== 'text' ? 'html' : 'text';
			$context = $this->home($message, $this->context($this->getRequest()->getQuery(), $list));
			$notice = (string)$this->_getParam('notice', '');
			$unverified = $this->inbox()->unverifiedAttachments($message);
			// Attachments that may be checked locally, and a search of the company knowledge (GET, no AI call).
			$checks = $message['attachments'] ? (new Mail_Service_AttachmentText())->suitable($message, $unverified) : [];
			$knowledge = $this->knowledge();
			$query = is_string($this->getRequest()->getQuery('knowledge')) ? trim($this->getRequest()->getQuery('knowledge')) : '';
			// The reply suggestion, or why none can be requested for want of a sender.
			$suggest = new Mail_Service_Suggest();
			$suggestion = $suggest->state($message);
			$follow = (new Mail_Service_Follow($this->zone()))->state($message);
			// Its row in Was ist offen? with the decisions the list offers there (index/decisions.phtml), for those who may decide.
			$row = $this->inbox()->openRow($message, $this->zone());
			$this->view->assign(['checks' => array_column($checks, null, 'id'), 'pointer' => $checks && Mail_Service_AttachmentText::pointsToAttachment($message),
				'knowledge' => $knowledge ? ['query' => $query, 'hits' => $query !== '' ? $knowledge->search($query) : null] : null]);
			$this->view->assign(['message' => $message, 'html' => $html, 'format' => $format, 'zone' => $this->zone(), 'id' => (int)$message['id'], 'unverified' => $unverified,
				'context' => $context, 'editors' => $this->inbox()->editors($message), 'ai' => $this->inbox()->hint($message), 'moves' => $this->inbox()->moveTargets($message), 'tidy' => $this->inbox()->tidyState($message),
				'follow' => $follow, 'row' => $row, 'prepared' => $row ? $this->inbox()->prepared([$row]) : [], 'decided' => $this->decision(), 'suggest' => $suggestion, 'suggestBlocked' => $suggestion === null ? $suggest->blocked($message) : null,
				'delivery' => $this->inbox()->delivery($message), 'deliveryReports' => $this->inbox()->deliveryReports($message),
				'next' => $this->next($list['mailbox'], $list['folder'], $list['filter'], $context['pos'] ?? '', (int)$message['id']),
				'notice' => in_array($notice, ['work_take', 'work_reopen', 'work_release', 'work_assign', 'conflict', 'attachment_checked', 'decided_back', 'decided_changed', 'decided_gone', ...self::FILE_NOTICES, ...self::FOLLOW_NOTICES, ...self::SUGGEST_NOTICES, ...self::LINK_NOTICES], true) ? $notice : null] + $this->assignments($message, $context) + $this->answers($message));
			if ($format === 'html') $this->view->srcdoc = DEEC_Mail_Html::document($html['html'], str_replace('_', '-', (string)Zend_Registry::get('Zend_Locale')));
		} catch (Exception $exception) { $this->failure($exception); }
	}

	/**
	 * The open message after the place a message was opened at in an open view of the list (pos, Mail_Model_Inbox::nextOpen()):
	 * only a message of that list, as it is now; false at its end, null without such a place.
	 * @return array{id: int, subject: ?string, position: string}|false|null
	 */
	private function next(?int $mailboxId, ?array $folder, array $filter, string $position, ?int $current): array|false|null
	{
		$anchor = $filter['view'] === 'open' ? $this->inbox()->anchor(['after' => $position], $filter) : null;
		return $anchor !== null ? ($this->inbox()->nextOpen($mailboxId, $folder, $filter, $this->zone(), $anchor[1], $current) ?? false) : null;
	}

	private const FOLLOW_NOTICES = ['follow_need', 'follow_deadline', 'follow_followup', 'follow_unchanged', 'follow_date'];
	private const SUGGEST_NOTICES = ['suggest_requested', 'suggest_key', 'suggest_busy', 'suggest_pending', 'suggest_sender', 'suggest_draft', 'suggest_changed', 'suggest_basis', 'suggest_choose', 'suggest_draft_changed', 'suggest_instruction', 'suggest_updated', 'suggest_documents', 'suggest_documents_large', 'suggest_change', 'suggest_full', 'suggest_colleague'];
	private const FILE_NOTICES = ['file_added', 'file_version', 'file_unchanged', 'file_skipped'];
	private const LINK_NOTICES = ['link_added', 'link_removed', 'link_corrected', 'link_unchanged', 'link_conflict', 'link_known', 'link_invalid', 'link_denied', 'contact_created', 'person_created'];

	/**
	 * Assignments of a message, the conversation and, for users who may change them, suggestions and the search (find,
	 * kind; replace: the assignment a result replaces; person: the address a new contact person gets). The search text
	 * comes only with the POST of the search form and a new contact person's address by its position among the message's
	 * addresses, so names and addresses stay out of URLs, the browser history and the access log. A failure here leaves
	 * the message readable.
	 */
	private function assignments(array $message, array $context): array
	{
		$request = $this->getRequest();
		$values = ($request->isPost() ? $request->getPost() : []) + $request->getQuery();
		$text = static fn(string $name) => is_string($values[$name] ?? null) ? trim($values[$name]) : '';
		$find = $request->isPost() ? $text('find') : '';
		try {
			$links = new Mail_Service_Links();
			$current = $links->links((int)$message['id']);
			$thread = $this->inbox()->thread($message);
			$kind = isset(Mail_Service_Links::TYPES[$text('kind')]) ? $text('kind') : '';
			$replace = $person = null;
			foreach ($current['targets'] as $target) if ($text('replace') === $target['type'] . ':' . $target['id']) $replace = $target;
			$addresses = $current['canlink'] ? array_keys($links->addresses($message)) : [];
			$position = filter_var($text('person'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => count($addresses) ?: 1]]);
			if ($position && isset($addresses[$position - 1])) [$person, $kind] = [['address' => $addresses[$position - 1], 'position' => $position], 'contact'];
			$origin = isset($context['origin']) ? $links->origin($context['origin']) : null;
			return ['links' => $current, 'thread' => $thread, 'overview' => $this->inbox()->overview($thread), 'suggestions' => $current['canlink'] ? $links->suggestions($message, $thread) : null, 'find' => $find, 'kind' => $kind,
				'results' => $current['canlink'] && $find !== '' ? $links->search($kind, $find) : null, 'replace' => $replace, 'person' => $person, 'origin' => $origin,
				'types' => array_values(array_filter(array_keys(Mail_Service_Links::TYPES), [$links, 'allowed'])), 'filing' => $this->filing($current['targets'])];
		} catch (Exception $exception) {
			if ($exception instanceof RuntimeException && $exception->getCode() === 404) throw $exception;
			error_log('Mail assignments failed: ' . get_class($exception));
			return ['links' => null, 'thread' => [], 'overview' => null, 'origin' => null];
		}
	}

	/**
	 * Anhang prüfen: reads the text of an attachment the user may download, locally and without any AI call
	 * (Mail_Service_AttachmentText), and returns to the message, which shows what could be read.
	 */
	public function attachmentcheckAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			$context = $this->context($this->getRequest()->getPost());
			$text = new Mail_Service_AttachmentText();
			$text->check($id);
			$message = (int)Mail_Model_Database::adapter()->fetchOne('SELECT mailmessageid FROM mailattachment WHERE id = ?', [$id]);
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->back(['action' => 'message', 'id' => $message] + $context + ['notice' => 'attachment_checked']);
	}

	/**
	 * Files an attachment among the documents of a record the message is assigned to (Application_Service_RecordDocuments):
	 * only the verified original bytes, only to an assigned record whose documents the user may add to. A file of the same
	 * name and content there stays as it is, other content becomes its new version. The record's rights decide who sees
	 * the file; the message, its assignments and the mailbox stay unchanged.
	 */
	public function fileAction()
	{
		try {
			$this->post();
			$file = $this->inbox()->attachment($this->id('attachment'));
			$context = $this->context($this->getRequest()->getPost());
			[[$type, $id]] = Mail_Service_Links::keys([$this->_getParam('target')]);
			$target = array_filter($this->filing((new Mail_Service_Links())->links($file['message'])['targets']), static fn(array $row) => $row['type'] === $type && $row['id'] === $id);
			if (!$target) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$record = Application_Service_RecordDocuments::open(Mail_Service_Links::TYPES[$type][0], Mail_Service_Links::TYPES[$type][1], $id);
			if (!$record) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$result = $record->upload($file['filename'], $file['contenttype'], $file['content'], $file['message'])['result'];
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->back(['action' => 'message', 'id' => $file['message']] + $context + ['notice' => 'file_' . $result]);
	}

	// Assigned records whose documents this user may add to (the right of the record's own files tab), for filing there.
	private function filing(array $targets): array
	{
		return array_values(array_filter($targets, static function (array $row): bool {
			[$module, $controller] = Mail_Service_Links::TYPES[$row['type']];
			$record = Application_Service_RecordDocuments::open($module, $controller, $row['id']);
			return $record !== null && $record->may('upload');
		}));
	}

	/**
	 * A passage of the tenant's company knowledge (Mail_Service_Knowledge) for users who may read it: what a suggestion
	 * names as its source or the search found. Read only, no AI call; withdrawn versions are not shown.
	 */
	public function knowledgeAction()
	{
		try {
			if (!in_array($this->getRequest()->getMethod(), ['GET', 'HEAD'], true)) throw new RuntimeException('MAIL_NOT_FOUND', 405);
			$knowledge = $this->knowledge();
			if (!$knowledge) throw new RuntimeException('MAIL_DENIED', 403);
			$passage = $knowledge->passage($this->id('id'));
			if (!$passage) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$this->view->assign(['passage' => $passage, 'back' => $this->id('message', true), 'documents' => $knowledge->page()]);
		} catch (Exception $exception) { $this->failure($exception); }
	}

	// The company knowledge for the current user, or null when the user may not read it.
	private function knowledge(): ?Mail_Service_Knowledge
	{
		$context = DEEC_Mail_Access::context();
		$db = Mail_Model_Database::adapter();
		return $context && Mail_Service_Knowledge::reader($db, ...$context) ? new Mail_Service_Knowledge($db, ...$context) : null;
	}

	public function attachmentAction()
	{
		try {
			if (!in_array($this->getRequest()->getMethod(), ['GET', 'HEAD'], true)) throw new RuntimeException('MAIL_NOT_FOUND', 405);
			$file = $this->inbox()->attachment($this->id('id'));
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		Mail_Model_Database::download($this->getResponse(), $file['filename'], $file['content'], $this->getRequest()->getMethod() === 'HEAD');
	}

	private function zone(): DateTimeZone
	{
		$config = Zend_Registry::isRegistered('Config') ? Zend_Registry::get('Config') : [];
		try { return new DateTimeZone((string)($config['timezone'] ?? 'UTC')); } catch (Exception $exception) { return new DateTimeZone('UTC'); }
	}

	private function failure(Throwable $exception): void
	{
		$code = DEEC_UpdateDatabase::unavailable($this->getResponse(), $exception, $exception instanceof RuntimeException && in_array($exception->getCode(), [403, 404, 405, 409], true) ? $exception->getCode() : 500);
		// A request of the AI (a check, a reply suggestion) that failed changed nothing the message page would not show: back there.
		$ai = in_array($this->getRequest()->getActionName(), ['analyse', 'hint', 'suggest'], true);
		// Message content and SQL values stay out of diagnostics.
		if ($code === 500) error_log('Mail view failed: ' . get_class($exception));
		$this->getResponse()->setHttpResponseCode($code);
		if ($code === 405) $this->getResponse()->setHeader('Allow', in_array($this->getRequest()->getActionName(), ['suggest', 'prepare'], true) ? 'GET, HEAD, POST' : (in_array($this->getRequest()->getActionName(), ['read', 'unread', 'readall', 'folder', 'work', 'link', 'contact', 'analyse', 'bulk', 'bulkstop', 'review', 'mark', 'move', 'moveback', 'check', 'follow', 'attachmentcheck', 'file', 'reply'], true) ? 'POST' : 'GET, HEAD'), true);
		$this->view->mailError = $this->view->translate([403 => 'MAIL_DENIED', 409 => 'MAIL_ATTACHMENT_UNVERIFIED', 500 => $ai ? 'MAIL_AI_REQUEST_FAILED' : 'MAIL_FAILED', 503 => 'ERROR_UPDATE_PENDING'][$code] ?? 'MAIL_NOT_FOUND');
		$id = $this->getRequest()->getParam('id');
		$this->view->mailBack = $ai && $code === 500 && is_scalar($id) && preg_match('/^[1-9]\d{0,9}$/D', (string)$id) ? (int)$id : null;
		$this->_helper->viewRenderer->setRender('error');
	}
}
