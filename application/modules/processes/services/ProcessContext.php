<?php

/**
 * What belongs to a process, shown above its overview tab: the documents of its business case, the open tasks that refer
 * to them and the latest messages of the process. Read only and derived from relations that exist: the case starts from
 * the document numbers the process carries (copied when it was created from a document, or entered by hand) and follows
 * the numbers documents carry (DEEC_Document_Chain, with the view permission and tenant of each document type). A
 * process without documents stays a process of its own. No delivery, payment or other state is inferred: every document
 * shows its own state.
 */
class Processes_Service_ProcessContext
{
	public const LIMIT = 3;
	// Documents shown per type; a case with more names how many more there are.
	public const DOCUMENT_LIMIT = 10;
	// Document numbers a process and a task carry (column => type).
	public const NUMBERS = [
		'quoteid' => 'quote', 'salesorderid' => 'salesorder', 'purchaseorderid' => 'purchaseorder', 'deliveryorderid' => 'deliveryorder',
		'invoiceid' => 'invoice', 'prepaymentinvoiceid' => 'invoice', 'creditnoteid' => 'creditnote',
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
	 * The case of a process the current request may open (a row of its tenant, checked by the caller). 'documents' holds
	 * the visible document types with total, active (not cancelled) and rows; 'unresolved' the numbers entered on the
	 * process of a visible type that no document has ('missing') or several have ('ambiguous'); 'tasks' and 'messages'
	 * total and rows when there are any. 'failed' is set when a part could not be read.
	 * @return array{documents: array, unresolved: array, tasks: ?array, messages: ?array, failed: bool, today: string}
	 */
	public function build(array $process): array
	{
		$result = ['documents' => [], 'unresolved' => [], 'tasks' => null, 'messages' => null, 'failed' => false, 'today' => $this->today];
		$numbers = [];
		try {
			$seeds = [];
			foreach (self::NUMBERS as $column => $type) if ((int)($process[$column] ?? 0) > 0) $seeds[$type][] = (int)$process[$column];
			$chain = (new DEEC_Document_Chain($this->db))->resolve($seeds);
			$numbers = $chain['numbers'];
			foreach ($chain['documents'] as $type => $rows) {
				$active = count(array_filter($rows, fn($row) => !$row['cancelled']));
				$result['documents'][$type] = ['total' => count($rows), 'active' => $active, 'rows' => array_slice($rows, 0, self::DOCUMENT_LIMIT)];
			}
			foreach ($seeds as $type => $values) {
				foreach (array_unique($values) as $number) {
					$state = $numbers[$type][$number] ?? null;
					if ($state === 'missing' || $state === 'ambiguous') $result['unresolved'][] = ['type' => $type, 'number' => $number, 'state' => $state];
				}
			}
		} catch (Throwable $error) {
			error_log('Process context documents: ' . $error->getMessage());
			$result['failed'] = true;
		}
		foreach (['tasks' => fn() => $this->tasks($numbers), 'messages' => fn() => $this->messages($process)] as $key => $reader) {
			try {
				$result[$key] = $reader();
			} catch (Throwable $error) {
				error_log('Process context ' . $key . ': ' . $error->getMessage());
				$result['failed'] = true;
			}
		}
		return $result;
	}

	// Permission; modules without a permission entry (tasks) keep the ACL default, as the contact overview does.
	private function allowed(string $module, string $controller, string $action = 'view'): bool
	{
		return !$this->permission->hasModule($module) || $this->permission->hasActionPermission($module, $controller, $action);
	}

	/**
	 * Open tasks that refer to a document of the case by its number, the due ones first; due counts those due today or
	 * earlier. Only numbers of documents the case found (visible, unambiguous) are followed.
	 */
	private function tasks(array $numbers): ?array
	{
		if (!$this->allowed('tasks', 'task')) return null;
		$conditions = [];
		foreach (self::NUMBERS as $column => $type) {
			$found = array_keys(array_filter($numbers[$type] ?? [], fn($state) => $state === 'found'));
			if ($found) $conditions[] = $this->db->quoteInto($column . ' IN (?)', $found);
		}
		if (!$conditions) return null;
		$owner = (int)($this->client['modules']['tasks'] ?? $this->user['clientid']);
		$select = $this->db->select()->from('task', ['id', 'title', 'duedate', 'responsible'])
			->where('clientid = ?', $owner)->where('deleted = 0')->where('completed = 0')->where('cancelled = 0')->where('state NOT IN (?)', [105, 106])
			->where('(' . implode(' OR ', $conditions) . ')');
		$count = fn(Zend_Db_Select $select) => (int)$this->db->fetchOne((clone $select)->reset(Zend_Db_Select::COLUMNS)->reset(Zend_Db_Select::ORDER)->columns(['total' => new Zend_Db_Expr('COUNT(*)')]));
		$total = $count($select);
		if (!$total) return null;
		$due = $count((clone $select)->where('duedate IS NOT NULL')->where('duedate <= ?', $this->today));
		$rows = $this->db->fetchAll($select->order(new Zend_Db_Expr('duedate IS NULL'))->order('duedate ASC')->order('id DESC')->limit(self::LIMIT));
		$ids = array_values(array_filter(array_unique(array_map('intval', array_column($rows, 'responsible')))));
		$names = $ids ? $this->db->fetchPairs($this->db->select()->from('user', ['id', 'name'])->where('id IN (?)', $ids)->where('clientid = ?', $owner)->where('deleted = 0')) : [];
		$action = $this->allowed('tasks', 'task', 'edit') ? 'edit' : 'view';
		foreach ($rows as &$row) {
			$day = (string)($row['duedate'] ?? '');
			$row += ['module' => 'tasks', 'controller' => 'task', 'action' => $action, 'responsiblename' => $names[(int)$row['responsible']] ?? '',
				'due' => $day === '' || $day < '1000-01-01' ? 'undated' : ($day < $this->today ? 'overdue' : ($day === $this->today ? 'today' : 'future'))];
		}
		unset($row);
		return ['total' => $total, 'due' => $due, 'rows' => $rows];
	}

	/** The latest messages of the process as its messages tab lists them (Contacts_Model_Get, Mail_Service_Links), with the same permissions. */
	private function messages(array $process): ?array
	{
		$get = new Contacts_Model_Get();
		$params = ['documentid' => (int)$process['id'], 'module' => 'processes', 'controller' => 'process', 'contactid' => (int)($process['contactid'] ?? 0)];
		$history = $get->communication($params + ['limit' => self::LIMIT]);
		// The origin leads from an opened mailbox message back to the process.
		return $history['total'] ? ['total' => $history['total'], 'rows' => $history['rows'], 'origin' => $get->historyOrigin($params)] : null;
	}
}
