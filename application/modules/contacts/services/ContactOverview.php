<?php

/**
 * What is current for a contact, shown above its overview tab: open tasks, open processes, issued quotes that are still
 * open (Sales_Service_QuoteMonitoring decides their next step), open mail matters (Mail_Service_Links::matters()),
 * documents in progress (drafts), open shop inquiries, the latest messages (Contacts_Model_Get::communication()) and the
 * newest documents (Application_Service_RecordDocuments).
 * Read only and bounded: each category is read with the view permission of its module in the tenant that owns that
 * module's data, as the history does, and returns at most LIMIT entries with their total; a category the user may not
 * see is left out entirely, also from the counts. No payment, delivery or other state is inferred from incomplete data.
 */
class Contacts_Service_ContactOverview
{
	public const LIMIT = 3;
	// Delivery notes and invoices count as current for this many days after their date.
	public const RECENT_DAYS = 90;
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
		$readers = ['tasks' => fn() => $this->tasks($number), 'mail' => fn() => $this->mail($id), 'quotes' => fn() => $this->quotes($number), 'orders' => fn() => $this->orders($number),
			'billing' => fn() => $this->billing($number), 'processes' => fn() => $this->processes($number), 'drafts' => fn() => $this->drafts($number),
			'inquiries' => fn() => $this->inquiries($id), 'messages' => fn() => $this->messages($id), 'documents' => fn() => $this->documents($id)];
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
		$select = $this->db->select()->from('process', ['id', 'title', 'state', 'responsibleid', 'deliverystatus', 'paymentstatus'])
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

	/**
	 * Issued sales orders not yet continued by an issued invoice that names their number, newest first; an order whose number
	 * another order of the tenant also carries stays listed (the link is not unique). Without the invoice view nothing may
	 * tell whether an order was invoiced: then the orders of the last RECENT_DAYS days. Each row has the follow-up documents
	 * the user may see (DEEC_Document_Chain): issued or draft delivery notes, draft invoices.
	 */
	private function orders(int $number): ?array
	{
		if ($number <= 0 || !$this->permission->hasActionPermission('sales', 'salesorder', 'view')) return null;
		$invoices = $this->permission->hasActionPermission('sales', 'invoice', 'view');
		$select = $this->db->select()->from(['s' => 'salesorder'], ['id', 'salesorderid', 'title', 'salesorderdate', 'deliverydate', 'state', 'completed', 'cancelled'])
			->where('s.clientid = ?', $this->owner('sales'))->where('s.contactid = ?', $number)->where('s.deleted = 0')
			->where('COALESCE(s.salesorderid, 0) > 0')->where('s.cancelled = 0')->where('s.state <> 106');
		if ($invoices) $select->where('NOT EXISTS (SELECT 1 FROM invoice i WHERE i.clientid = s.clientid AND i.salesorderid = s.salesorderid AND i.deleted = 0'
			. ' AND COALESCE(i.invoiceid, 0) > 0 AND i.cancelled = 0 AND i.state <> 106) OR EXISTS (SELECT 1 FROM salesorder o WHERE o.clientid = s.clientid'
			. ' AND o.salesorderid = s.salesorderid AND o.deleted = 0 AND o.id <> s.id)');
		else $select->where('s.salesorderdate >= ?', $this->since());
		$total = $this->count($select);
		if (!$total) return null;
		$rows = $this->db->fetchAll($select->order('s.salesorderdate DESC')->order('s.id DESC')->limit(self::LIMIT));
		$chain = (new DEEC_Document_Chain($this->db))->resolve(['salesorder' => array_map('intval', array_column($rows, 'salesorderid'))], 1);
		$deliveries = $this->permission->hasActionPermission('sales', 'deliveryorder', 'view');
		foreach ($rows as &$row) {
			$order = (int)$row['salesorderid'];
			// Issued documents are read only: they open in their view.
			$row += ['module' => 'sales', 'controller' => 'salesorder', 'action' => 'view', 'steps' => []];
			// A number carried by several orders names none of them: no follow-up is shown as theirs.
			if (($chain['numbers']['salesorder'][$order] ?? '') === 'ambiguous') { $row['ambiguous'] = true; continue; }
			$follow = fn(string $type) => array_values(array_filter($chain['documents'][$type] ?? [], fn($document) => (int)$document['salesorderid'] === $order && empty($document['cancelled'])));
			if ($deliveries) {
				$issued = array_values(array_filter($follow('deliveryorder'), fn($document) => empty($document['draft'])));
				if ($issued) $row['steps']['delivery'] = ['done', $issued[0]['number']];
				elseif ($follow('deliveryorder')) $row['steps']['delivery'] = ['draft', null];
				// A delivery note left out for its ambiguous number may be this order's: then nothing is said about delivery.
				elseif (!in_array('ambiguous', $chain['numbers']['deliveryorder'] ?? [], true)) $row['steps']['delivery'] = ['none', null];
			}
			if ($invoices && array_filter($follow('invoice'), fn($document) => $document['draft'])) $row['steps']['invoice'] = ['draft', null];
		}
		unset($row);
		return ['total' => $total, 'rows' => $rows, 'open' => $invoices];
	}

	/**
	 * Issued delivery notes and invoices of the last RECENT_DAYS days, each type with its view permission, newest first; an
	 * invoice shows its latest issued reminder (with the reminder view, and only when its number is unique). Nothing about
	 * payment: DEEC stores no payment of an invoice.
	 */
	private function billing(int $number): ?array
	{
		if ($number <= 0) return null;
		$parts = [];
		foreach (['deliveryorder' => 'deliveryorderdate', 'invoice' => 'invoicedate'] as $type => $date) {
			if (!$this->permission->hasActionPermission('sales', $type, 'view')) continue;
			$parts[] = $this->db->select()->from(['d' => $type], ['type' => new Zend_Db_Expr($this->db->quote($type)), 'id', 'number' => $type . 'id', 'day' => $date, 'title',
				'total' => $type === 'invoice' ? 'total' : new Zend_Db_Expr('NULL'), 'currency' => $type === 'invoice' ? 'currency' : new Zend_Db_Expr('NULL')])
				->where('d.clientid = ?', $this->owner('sales'))->where('d.contactid = ?', $number)->where('d.deleted = 0')->where('COALESCE(d.' . $type . 'id, 0) > 0')
				->where('d.cancelled = 0')->where('d.state <> 106')->where('d.' . $date . ' >= ?', $this->since())->assemble();
		}
		if (!$parts) return null;
		$union = '(' . implode(') UNION ALL (', $parts) . ')';
		$total = (int)$this->db->fetchOne('SELECT COUNT(*) FROM (' . $union . ') d');
		if (!$total) return null;
		$rows = $this->db->fetchAll('SELECT * FROM (' . $union . ') d ORDER BY day DESC, id DESC LIMIT ' . self::LIMIT);
		$invoices = array_map('intval', array_column(array_filter($rows, fn($row) => $row['type'] === 'invoice'), 'number'));
		$chain = $invoices && $this->permission->hasActionPermission('sales', 'reminder', 'view') ? (new DEEC_Document_Chain($this->db))->resolve(['invoice' => $invoices], 1) : null;
		foreach ($rows as &$row) {
			$row += ['module' => 'sales', 'controller' => $row['type'], 'action' => 'view', 'reminded' => null];
			if (!$chain || $row['type'] !== 'invoice' || ($chain['numbers']['invoice'][(int)$row['number']] ?? '') !== 'found') continue;
			$reminders = array_filter($chain['documents']['reminder'] ?? [], fn($reminder) => (int)$reminder['invoiceid'] === (int)$row['number'] && empty($reminder['draft']) && empty($reminder['cancelled']));
			if ($reminders) $row['reminded'] = max(array_column($reminders, 'date'));
		}
		unset($row);
		return ['total' => $total, 'rows' => $rows];
	}

	// First day that still counts as recent, in the tenant's time zone.
	private function since(): string
	{
		return (new DateTimeImmutable($this->today))->modify('-' . self::RECENT_DAYS . ' days')->format('Y-m-d');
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

	/**
	 * Open mail matters of the contact as the open view of the inbox ranks them (due, urgent, to answer, to do, waiting, to
	 * check): only messages the user reads, stored states only, no AI call (Mail_Service_Links::matters()).
	 */
	private function mail(int $id): ?array
	{
		if (!DEEC_Mail_Access::context()) return null;
		$matters = (new Mail_Service_Links())->matters(['type' => 'contact', 'id' => $id], self::LIMIT);
		return ['total' => $matters['total'], 'rows' => $matters['rows'], 'origin' => 'contact:' . $id];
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

	/**
	 * The newest documents of the contact the user reads, as its files tab lists them; documents the user does not read
	 * are neither shown nor counted, so there is no total: more tells whether the tab holds further ones.
	 */
	private function documents(int $id): ?array
	{
		$record = Application_Service_RecordDocuments::open('contacts', 'contact', $id);
		if (!$record) return null;
		$latest = $record->latest(self::LIMIT);
		return ['total' => count($latest['items']), 'rows' => $latest['items'], 'more' => $latest['more'], 'recordid' => $id];
	}
}
