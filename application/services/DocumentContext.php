<?php

/**
 * What belongs together with a process, document or task: the documents of its business case, the open tasks that refer
 * to them and, when asked, the latest messages of the record. Read only and derived from relations that exist: the case
 * starts from document numbers (seeds) and follows the numbers documents carry (DEEC_Document_Chain, with the view
 * permission and tenant of each document type). No payment or other state is inferred: every document shows its own
 * state; the delivery progress of sales orders is derived from their delivery notes only where it is unique. Rendered by partials/document-context.phtml.
 */
final class Application_Service_DocumentContext
{
	public const LIMIT = 3;
	// Documents shown per type; a case with more names how many more there are.
	public const DOCUMENT_LIMIT = 10;
	// Stock planning entries shown; a case with more names how many more there are.
	public const STOCK_LIMIT = 10;
	// Stock planning entries refer to the sales order they reserve for and the purchase order they expect (type => reference).
	private const STOCK_REFERENCES = ['salesorder' => 'sales:salesorder', 'purchaseorder' => 'purchases:purchaseorder'];
	// Document numbers a task carries (column => type).
	public const TASK_NUMBERS = [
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
	 * The case of a record the current request may open (checked by the caller).
	 * $seeds: type => document numbers (DEEC_Document_Chain::seeds()). $options:
	 * - current: ['type' => document type or 'task', 'id' => id]: the record itself; a document stays in its list marked
	 *   current and is not counted, a task is left out of the tasks.
	 * - contact: the contact number the record carries (its contactid column); shown as link when the user may view
	 *   contacts and exactly one contact of the owner tenant has it.
	 * - process: the process a task names (task.processid); shown as link when the user may see it (Processes_Service_TaskLink).
	 * - processtasks: the id of the process whose linked tasks (task.processid) belong to the open tasks as well.
	 * - messages: ['documentid', 'module', 'controller', 'contactid'] to list the latest messages of the record.
	 * - matters: ['type', 'id'] of the record (Mail_Service_Links target) to list its open mail matters.
	 * - casematters: true to count the open mail matters of the other documents of the case and of the process of the record
	 *   (Mail_Service_Links::mattersFor()): the process a task names (option process), else the one process that carries
	 *   the number of the current document (Processes_Service_ProcessChain); none on the page of a process.
	 * - tasks, delivery, stock: false to leave them out; rounds: chain rounds (DEEC_Document_Chain::ROUNDS by default).
	 * 'documents' holds the visible types with total and active (not cancelled) other documents and rows; 'unresolved'
	 * the seed numbers of a visible type that no document has ('missing') or several have ('ambiguous'); 'failed' is set
	 * when a part could not be read. 'empty' tells that nothing but the record itself and its contact was found.
	 * 'delivery' holds the delivery progress of the sales orders of the case (Application_Service_DeliveryProgress).
	 * 'stock' holds the stock planning entries of the sales and purchase orders of the case.
	 * 'matters' holds the open mail matters of the record as the open view of the inbox ranks them.
	 * 'casematters' holds per other document of the case (and its process) with open mail matters their number and highest rank.
	 * @return array{documents: array, unresolved: array, tasks: ?array, delivery: ?array, stock: ?array, matters: ?array, casematters: ?array, messages: ?array, contact: ?array, process: ?array, failed: bool, empty: bool, today: string}
	 */
	public function build(array $seeds, array $options = []): array
	{
		$current = (array)($options['current'] ?? []);
		$currentType = (string)($current['type'] ?? '');
		$currentId = (int)($current['id'] ?? 0);
		$result = ['documents' => [], 'unresolved' => [], 'tasks' => null, 'delivery' => null, 'stock' => null, 'matters' => null, 'casematters' => null, 'messages' => null, 'contact' => null, 'process' => null, 'failed' => false, 'empty' => true, 'today' => $this->today];
		$numbers = $found = $chain = [];
		try {
			$chain = (new DEEC_Document_Chain($this->db))->resolve($seeds, (int)($options['rounds'] ?? DEEC_Document_Chain::ROUNDS));
			$numbers = $chain['numbers'];
			foreach ($chain['documents'] as $type => $rows) $found[$type] = array_column($rows, 'number', 'id');
			foreach ($chain['documents'] as $type => $rows) {
				$shown = [];
				$total = $active = 0;
				foreach ($rows as $row) {
					$row['current'] = $type === $currentType && $row['id'] === $currentId;
					if (!$row['current']) {
						$total++;
						if (!$row['cancelled']) $active++;
					}
					if ($row['current'] || $total <= self::DOCUMENT_LIMIT) $shown[] = $row;
				}
				$result['documents'][$type] = ['total' => $total, 'active' => $active, 'rows' => $shown];
			}
			foreach ($seeds as $type => $values) {
				foreach (array_unique(array_map('intval', (array)$values)) as $number) {
					$state = $numbers[$type][$number] ?? null;
					if ($state === 'missing' || $state === 'ambiguous') $result['unresolved'][] = ['type' => $type, 'number' => $number, 'state' => $state];
				}
			}
		} catch (Throwable $error) {
			error_log('Document context documents: ' . $error->getMessage());
			$result['failed'] = true;
		}
		$readers = [];
		if ((int)($options['contact'] ?? 0) > 0) $readers['contact'] = fn() => $this->contact((int)$options['contact']);
		if ((int)($options['process'] ?? 0) > 0) $readers['process'] = fn() => (new Processes_Service_TaskLink($this->db))->process((int)$options['process']);
		if (($options['tasks'] ?? true) !== false) $readers['tasks'] = fn() => $this->tasks($numbers, $currentType === 'task' ? $currentId : 0, (int)($options['processtasks'] ?? 0));
		if (($options['delivery'] ?? true) !== false && !empty($chain['documents']['salesorder']))
			$readers['delivery'] = fn() => (new Application_Service_DeliveryProgress($this->db))->orders(array_map(fn($row) => ['current' => $currentType === 'salesorder' && $row['id'] === $currentId] + $row, $chain['documents']['salesorder']), $chain['documents']['deliveryorder'] ?? []);
		if (($options['stock'] ?? true) !== false) $readers['stock'] = fn() => $this->stock($found);
		if (!empty($options['matters'])) $readers['matters'] = fn() => $this->matters((array)$options['matters']);
		// After the process reader: the process of a task is the one it names and the user may see.
		if (!empty($options['casematters'])) $readers['casematters'] = function () use (&$result, $chain, $currentType, $currentId, $options) {
			return $this->caseMatters($chain['documents'] ?? [], $currentType, $currentId, (int)($options['process'] ?? 0) > 0 ? $result['process'] : $this->documentProcess($currentType, $currentId));
		};
		if (!empty($options['messages'])) $readers['messages'] = fn() => $this->messages((array)$options['messages']);
		foreach ($readers as $key => $reader) {
			try {
				$result[$key] = $reader();
			} catch (Throwable $error) {
				error_log('Document context ' . $key . ': ' . $error->getMessage());
				$result['failed'] = true;
			}
		}
		$result['empty'] = !array_filter($result['documents'], fn($section) => $section['total'] > 0) && !$result['unresolved'] && !$result['tasks'] && !$result['delivery'] && !$result['stock'] && !$result['matters'] && !$result['casematters'] && !$result['messages'] && !$result['failed'];
		return $result;
	}

	// Permission; modules without a permission entry (tasks) keep the ACL default, as the contact overview does.
	private function allowed(string $module, string $controller, string $action = 'view'): bool
	{
		return !$this->permission->hasModule($module) || $this->permission->hasActionPermission($module, $controller, $action);
	}

	/** The contact with this number in the tenant that owns contacts, when the user may view contacts; nothing if ambiguous. */
	private function contact(int $number): ?array
	{
		if (!$this->permission->hasActionPermission('contacts', 'contact', 'view')) return null;
		$owner = (int)($this->client['modules']['contacts'] ?? $this->user['clientid']);
		$rows = $this->db->fetchAll($this->db->select()->from('contact', ['id', 'name1', 'name2'])
			->where('contactid = ?', $number)->where('clientid = ?', $owner)->where('deleted = 0')->limit(2));
		if (count($rows) !== 1) return null;
		return ['id' => (int)$rows[0]['id'], 'number' => $number, 'name' => trim($rows[0]['name1'] . ' ' . $rows[0]['name2']),
			'action' => $this->permission->hasActionPermission('contacts', 'contact', 'edit') ? 'edit' : 'view'];
	}

	/**
	 * Open tasks that refer to a document of the case by its number or are linked to the process, the due ones first; due
	 * counts those due today or earlier. Only numbers of documents the case found (visible, unambiguous) are followed.
	 */
	private function tasks(array $numbers, int $exclude, int $process): ?array
	{
		if (!$this->allowed('tasks', 'task')) return null;
		$conditions = $process > 0 ? [$this->db->quoteInto('processid = ?', $process)] : [];
		foreach (self::TASK_NUMBERS as $column => $type) {
			$found = array_keys(array_filter($numbers[$type] ?? [], fn($state) => $state === 'found'));
			if ($found) $conditions[] = $this->db->quoteInto($column . ' IN (?)', $found);
		}
		if (!$conditions) return null;
		$owner = (int)($this->client['modules']['tasks'] ?? $this->user['clientid']);
		$select = $this->db->select()->from('task', ['id', 'title', 'duedate', 'responsible'])
			->where('clientid = ?', $owner)->where('deleted = 0')->where('completed = 0')->where('cancelled = 0')->where('state NOT IN (?)', [105, 106])
			->where('(' . implode(' OR ', $conditions) . ')');
		if ($exclude > 0) $select->where('id <> ?', $exclude);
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

	/**
	 * Stock planning of the case from Items_Service_StockPlanning::forReferences(), the source of the item's availability
	 * tab: reservations for its sales orders and receipts of its purchase orders (by the ids of documents the chain found,
	 * so with their view permission), in the tenant that owns items. Entries open the planning; per item and warehouse the
	 * stock (with the right to view items or stock), the open receipts and the shortage of the case's reservations; orders
	 * without planning are named. Nothing when the case has no planning at all.
	 */
	private function stock(array $found): ?array
	{
		$references = [];
		foreach (self::STOCK_REFERENCES as $type => $key) if (!empty($found[$type])) $references[$key] = $found[$type];
		if (!$references) return null;
		$owner = (int)($this->client['modules']['items'] ?? $this->user['clientid']);
		$planning = (new Items_Service_StockPlanning($owner))->forReferences($references, $this->today);
		if (!$planning || !$planning['total']) return null;
		$action = $this->permission->hasActionPermission('items', 'stockplanning', 'edit') ? 'edit' : 'view';
		$rows = array_map(fn($row) => ['module' => 'items', 'controller' => 'stockplanning', 'action' => $action] + $row, array_slice($planning['entries'], 0, self::STOCK_LIMIT));
		// The physical stock belongs to the item and the stock list; the planning alone shows only need, receipts and shortage.
		$items = $planning['stock'];
		if (!$this->permission->hasActionPermission('items', 'item', 'view') && !$this->permission->hasActionPermission('items', 'stock', 'view'))
			$items = array_map(fn($item) => array_diff_key($item, ['physical' => true, 'reserved' => true, 'free' => true]), $items);
		return ['total' => $planning['total'], 'rows' => $rows, 'items' => $items, 'unplanned' => $planning['unplanned']];
	}

	/**
	 * Open mail matters of the record (Mail_Service_Links::matters()): messages assigned to it that the open view of the
	 * inbox lists for the user, with its rank; the service applies mailbox access, view permission and tenant.
	 */
	private function matters(array $object): ?array
	{
		if (!DEEC_Mail_Access::context()) return null;
		$object = ['type' => (string)($object['type'] ?? ''), 'id' => (int)($object['id'] ?? 0)];
		$open = (new Mail_Service_Links())->matters($object, self::LIMIT);
		return $open['total'] ? ['total' => (int)$open['total'], 'rows' => $open['rows'], 'origin' => $object['type'] . ':' . $object['id']] : null;
	}

	/**
	 * Open mail matters of the other documents of the case and of the record's process (Mail_Service_Links::mattersFor(),
	 * with the same access and rights as matters()): per one that has any, its number and the highest rank, the most pressing first.
	 */
	private function caseMatters(array $documents, string $currentType, int $currentId, ?array $process): ?array
	{
		if (!DEEC_Mail_Access::context()) return null;
		$rows = [];
		foreach (array_intersect_key($documents, Mail_Service_Links::TYPES) as $type => $list)
			foreach ($list as $row) if (!($type === $currentType && $row['id'] === $currentId)) $rows[$type . ':' . $row['id']] = ['type' => $type] + $row;
		if ($process && $currentType !== 'process') $rows['process:' . $process['id']] = ['type' => 'process', 'id' => (int)$process['id'], 'title' => (string)$process['title'],
			'module' => 'processes', 'controller' => 'process', 'action' => $process['action']];
		if (!$rows) return null;
		$found = [];
		foreach ((new Mail_Service_Links())->mattersFor(array_map(fn($row) => ['type' => $row['type'], 'id' => $row['id']], array_values($rows))) as $key => $open)
			if (isset($rows[$key]) && in_array($open['rank'], Mail_Model_Inbox::OPEN_RANKS, true)) $found[] = $rows[$key] + ['open' => (int)$open['total'], 'rank' => $open['rank']];
		usort($found, fn($a, $b) => array_search($a['rank'], Mail_Model_Inbox::OPEN_RANKS, true) <=> array_search($b['rank'], Mail_Model_Inbox::OPEN_RANKS, true));
		return $found ? ['total' => array_sum(array_column($found, 'open')), 'rows' => $found] : null;
	}

	// The one process that carries the number of the current document, as the user may open it; none when several do.
	private function documentProcess(string $type, int $id): ?array
	{
		if (!isset(DEEC_Document_Chain::TYPES[$type]) || $id <= 0) return null;
		$found = (new Processes_Service_ProcessChain($this->db))->processesFor([$type => [$id]])[$type . ':' . $id]['process'] ?? null;
		return $found ? (new Processes_Service_TaskLink($this->db))->process($found['id']) : null;
	}

	/** The latest messages of the record as its messages tab lists them (Contacts_Model_Get, Mail_Service_Links), with the same permissions. */
	private function messages(array $params): ?array
	{
		$get = new Contacts_Model_Get();
		$params = ['documentid' => (int)($params['documentid'] ?? 0), 'module' => (string)($params['module'] ?? ''), 'controller' => (string)($params['controller'] ?? ''),
			'contactid' => (int)($params['contactid'] ?? 0)];
		$history = $get->communication($params + ['limit' => self::LIMIT]);
		// The origin leads from an opened mailbox message back to the record.
		return $history['total'] ? ['total' => $history['total'], 'rows' => $history['rows'], 'origin' => $get->historyOrigin($params)] : null;
	}
}
