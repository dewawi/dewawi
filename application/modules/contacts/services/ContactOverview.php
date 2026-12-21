<?php

/**
 * What is current for a contact, shown above its overview tab: open tasks, open processes, issued quotes that are still
 * open (Sales_Service_QuoteMonitoring decides their next step), documents in progress (drafts), open shop inquiries and
 * the latest messages (Contacts_Model_Get::communication()). Read only and bounded: each category is read with the view
 * permission of its module in the tenant that owns that module's data, as the history does, and returns at most LIMIT
 * entries with their total; a category the user may not see is left out entirely, also from the counts. No payment,
 * delivery or other state is inferred from incomplete data.
 */
class Contacts_Service_ContactOverview
{
	public const LIMIT = 3;
	private const DRAFTS = [
		'sales' => ['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'reminder'],
		'purchases' => ['quoterequest', 'purchaseorder'],
	];

	private Zend_Db_Adapter_Abstract $db;
	private DEEC_Permission $permission;
	private array $user;
	private array $client;
	private string $today;

	public function __construct(?Zend_Db_Adapter_Abstract $db = null)
	{
		$this->db = $db ?? Zend_Db_Table::getDefaultAdapter();
		$this->user = (array)Zend_Registry::get('User');
		$this->client = (array)Zend_Registry::get('Client');
		$this->permission = new DEEC_Permission($this->user);
		$this->today = date('Y-m-d');
	}

	/**
	 * Sections of a contact the current request may open (a row of its tenant, checked by the caller); each with total
	 * and rows, only when it has entries. 'failed' names sections that could not be read.
	 * @return array{sections: array, failed: bool, today: string}
	 */
	public function build(array $contact): array
	{
		$id = (int)($contact['id'] ?? 0);
		$number = $this->uniqueNumber($contact);
		$readers = ['tasks' => fn() => $this->tasks($number), 'quotes' => fn() => $this->quotes($number), 'processes' => fn() => $this->processes($number),
			'drafts' => fn() => $this->drafts($number), 'inquiries' => fn() => $this->inquiries($id), 'messages' => fn() => $this->messages($id)];
		$sections = [];
		$failed = false;
		foreach ($readers as $key => $reader) {
			try {
				$section = $reader();
			} catch (Throwable $error) {
				error_log('Contact overview ' . $key . ': ' . $error->getMessage());
				$failed = true;
				continue;
			}
			if ($section && $section['total'] > 0) $sections[$key] = $section;
		}
		return ['sections' => $sections, 'failed' => $failed, 'today' => $this->today];
	}

	// Documents, tasks and processes refer to the contact number; an ambiguous number names no contact (as in the history).
	private function uniqueNumber(array $contact): int
	{
		$number = (int)($contact['contactid'] ?? 0);
		if ($number <= 0) return 0;
		$count = (int)$this->db->fetchOne('SELECT COUNT(*) FROM contact WHERE clientid = ? AND contactid = ? AND deleted = 0', [(int)$contact['clientid'], $number]);
		return $count === 1 ? $number : 0;
	}

	// Tenant that owns a module's data, as DEEC_Permission::getObjectContext() resolves it (tasks: the selected tenant).
	private function owner(string $module): int
	{
		return (int)($this->client['modules'][$module] ?? $this->user['clientid']);
	}

	// View permission; modules without a permission entry keep the ACL default, as the history of messages does.
	private function allowed(string $module, string $controller, string $action = 'view'): bool
	{
		return !$this->permission->hasModule($module) || $this->permission->hasActionPermission($module, $controller, $action);
	}

	private function action(string $module, string $controller, array $row = []): string
	{
		return $this->allowed($module, $controller, 'edit') && !DEEC_Permission::isDocumentReadonly($module, $controller, $row) ? 'edit' : 'view';
	}

	private function count(Zend_Db_Select $select): int
	{
		$count = clone $select;
		$count->reset(Zend_Db_Select::COLUMNS)->reset(Zend_Db_Select::ORDER)->columns(['total' => new Zend_Db_Expr('COUNT(*)')]);
		return (int)$this->db->fetchOne($count);
	}

	private function users(array $ids, int $clientId): array
	{
		$ids = array_values(array_filter(array_unique(array_map('intval', $ids))));
		return $ids ? $this->db->fetchPairs($this->db->select()->from('user', ['id', 'name'])->where('id IN (?)', $ids)->where('clientid = ?', $clientId)->where('deleted = 0')) : [];
	}

	/** Open tasks of the contact, the due ones first; due counts those due today or earlier. */
	private function tasks(int $number): ?array
	{
		if ($number <= 0 || !$this->allowed('tasks', 'task')) return null;
		$owner = $this->owner('tasks');
		$select = $this->db->select()->from('task', ['id', 'title', 'duedate', 'responsible'])
			->where('clientid = ?', $owner)->where('contactid = ?', $number)->where('deleted = 0')
			->where('completed = 0')->where('cancelled = 0')->where('state NOT IN (?)', [105, 106]);
		$total = $this->count($select);
		if (!$total) return null;
		$due = $this->count((clone $select)->where('duedate IS NOT NULL')->where('duedate <= ?', $this->today));
		$rows = $this->db->fetchAll($select->order(new Zend_Db_Expr('duedate IS NULL'))->order('duedate ASC')->order('id DESC')->limit(self::LIMIT));
		$names = $this->users(array_column($rows, 'responsible'), $owner);
		$action = $this->action('tasks', 'task');
		foreach ($rows as &$row) {
			$day = (string)($row['duedate'] ?? '');
			$row += ['module' => 'tasks', 'controller' => 'task', 'action' => $action, 'responsiblename' => $names[(int)$row['responsible']] ?? '',
				'due' => $day === '' || $day < '1000-01-01' ? 'undated' : ($day < $this->today ? 'overdue' : ($day === $this->today ? 'today' : 'future'))];
		}
		unset($row);
		return ['total' => $total, 'due' => $due, 'rows' => $rows];
	}

	/** Processes that are neither completed nor cancelled, last changed first. */
	private function processes(int $number): ?array
	{
		if ($number <= 0 || !$this->allowed('processes', 'process')) return null;
		$owner = $this->owner('processes');
		$select = $this->db->select()->from('process', ['id', 'title', 'state', 'responsibleid'])
			->where('clientid = ?', $owner)->where('contactid = ?', $number)->where('deleted = 0')
			->where('completed = 0')->where('cancelled = 0')->where('state NOT IN (?)', [105, 106]);
		$total = $this->count($select);
		if (!$total) return null;
		$rows = $this->db->fetchAll($select->order(new Zend_Db_Expr('COALESCE(modified, created) DESC'))->order('id DESC')->limit(self::LIMIT));
		$names = $this->users(array_column($rows, 'responsibleid'), $owner);
		$action = $this->action('processes', 'process');
		foreach ($rows as &$row) $row += ['module' => 'processes', 'controller' => 'process', 'action' => $action, 'responsiblename' => $names[(int)$row['responsibleid']] ?? ''];
		unset($row);
		return ['total' => $total, 'rows' => $rows];
	}

	/**
	 * Issued quotes that are neither cancelled nor continued by an issued sales order, invoice or delivery note: the
	 * quote list's "action required" (Sales_Service_QuoteMonitoring), newest first, each with its next step.
	 */
	private function quotes(int $number): ?array
	{
		if ($number <= 0 || !$this->allowed('sales', 'quote')) return null;
		$select = $this->db->select()->from(['q' => 'quote'], ['id', 'quoteid', 'clientid', 'title', 'quotedate', 'state', 'completed', 'cancelled', 'created', 'total', 'currency'])
			->where('q.clientid = ?', $this->owner('sales'))->where('q.contactid = ?', $number)->where('q.deleted = 0');
		Sales_Service_QuoteMonitoring::applyListFilter($select, 'action_required', [], ['alias' => 'q']);
		$total = $this->count($select);
		if (!$total) return null;
		$rows = (new Sales_Service_QuoteMonitoring())->enrich($this->db->fetchAll($select->order('q.quotedate DESC')->order('q.id DESC')->limit(self::LIMIT)));
		foreach ($rows as &$row) $row += ['module' => 'sales', 'controller' => 'quote', 'action' => $this->action('sales', 'quote', $row), 'step' => self::quoteStep($row)];
		unset($row);
		return ['total' => $total, 'rows' => $rows];
	}

	/**
	 * The next step of an open quote as label and badge tone, from the monitoring fields (same meaning and colours as the
	 * quote list): a due follow-up first, then a response, a follow-up task, a missing sending.
	 * @return array{0: string, 1: string, 2: ?string} label key, tone, date
	 */
	public static function quoteStep(array $row): array
	{
		$status = (string)($row['monitoring_status'] ?? '');
		$followup = (string)($row['monitoring_followup_state'] ?? '');
		if ($status === 'followup_draft') return ['CONTACTS_OVERVIEW_QUOTE_FOLLOWUP_DRAFT', 'warning', null];
		if ($status === 'feedback_response') {
			$action = (string)($row['monitoring_action'] ?? '');
			return [$action === 'waiting' ? 'CONTACTS_OVERVIEW_QUOTE_WAITING' : ($action === 'review_decline' ? 'CONTACTS_OVERVIEW_QUOTE_DECLINED' : 'CONTACTS_OVERVIEW_QUOTE_RESPONSE'),
				$action === 'waiting' ? 'info' : 'warning', null];
		}
		if (in_array($status, ['scheduled', 'scheduled_due'], true)) {
			$state = (string)($row['monitoring_task_due_state'] ?? '');
			return ['CONTACTS_OVERVIEW_QUOTE_SCHEDULED', $state === 'overdue' ? 'cancelled' : ($state === 'today' ? 'warning' : 'info'), $row['monitoring_task_duedate'] ?? null];
		}
		if ($status === 'not_sent') return ['CONTACTS_OVERVIEW_QUOTE_CHECK_SEND', 'warning', null];
		if (!empty($row['monitoring_followup_due'])) return ['CONTACTS_OVERVIEW_QUOTE_FOLLOW_UP', $followup === 'overdue' ? 'cancelled' : 'warning', $row['monitoring_followup_date'] ?? null];
		if ($status === 'feedback_open') return ['CONTACTS_OVERVIEW_QUOTE_FEEDBACK_OPEN', 'info', null];
		return ['CONTACTS_OVERVIEW_QUOTE_SENT', 'info', substr((string)($row['monitoring_lastsent'] ?? ''), 0, 10) ?: null];
	}

	/** Saved documents without a number (drafts) of every document type the user may see, last changed first. */
	private function drafts(int $number): ?array
	{
		if ($number <= 0) return null;
		$parts = [];
		foreach (self::DRAFTS as $module => $controllers) {
			foreach ($controllers as $controller) {
				if (!$this->permission->hasActionPermission($module, $controller, 'view')) continue;
				$parts[] = $this->db->select()->from(['d' => $controller], ['type' => new Zend_Db_Expr($this->db->quote($controller)), 'module' => new Zend_Db_Expr($this->db->quote($module)),
					'id', 'title', 'changed' => new Zend_Db_Expr('COALESCE(d.modified, d.created)')])
					->where('d.clientid = ?', $this->owner($module))->where('d.contactid = ?', $number)->where('d.deleted = 0')
					->where('COALESCE(d.' . $controller . 'id, 0) = 0')->where('d.cancelled = 0')->where('d.state <> 106')->assemble();
			}
		}
		if (!$parts) return null;
		$union = '(' . implode(') UNION ALL (', $parts) . ')';
		$total = (int)$this->db->fetchOne('SELECT COUNT(*) FROM (' . $union . ') d');
		if (!$total) return null;
		$rows = $this->db->fetchAll('SELECT * FROM (' . $union . ') d ORDER BY changed DESC, id DESC LIMIT ' . self::LIMIT);
		foreach ($rows as &$row) $row += ['controller' => $row['type'], 'action' => $this->action($row['module'], $row['type'])];
		unset($row);
		return ['total' => $total, 'rows' => $rows];
	}

	/** Shop inquiries of the contact that are new or in progress (the shop tenant keeps the internal contact ID). */
	private function inquiries(int $id): ?array
	{
		$owner = empty($this->client['parentid']) ? (int)$this->client['id'] : (int)($this->client['modules']['shops'] ?? 0);
		if ($id <= 0 || $owner <= 0 || !$this->permission->hasActionPermission('contacts', 'contact', 'view')) return null;
		$select = $this->db->select()->from('shopinquirydata', ['id', 'status', 'created'])
			->where('clientid = ?', $owner)->where('contactid = ?', $id)->where('deleted = 0')->where('status IN (?)', ['new', 'in_progress']);
		$total = $this->count($select);
		if (!$total) return null;
		$rows = $this->db->fetchAll($select->order('created DESC')->order('id DESC')->limit(self::LIMIT));
		$action = $this->permission->hasActionPermission('contacts', 'contact', 'edit') ? 'edit' : 'view';
		foreach ($rows as &$row) $row += ['module' => 'contacts', 'controller' => 'inquiry', 'action' => $action];
		unset($row);
		return ['total' => $total, 'rows' => $rows];
	}

	/** The latest messages of the contact's history as the messages tab lists them, with the same permissions. */
	private function messages(int $id): ?array
	{
		$get = new Contacts_Model_Get();
		// As the messages tab of a contact asks: without module, so sendings of the contact's documents are included.
		$params = ['contactid' => $id];
		$history = $get->communication($params + ['limit' => self::LIMIT]);
		return ['total' => $history['total'], 'rows' => $history['rows'], 'origin' => $history['total'] ? $get->historyOrigin($params) : null];
	}
}
