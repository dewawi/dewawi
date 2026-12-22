<?php

/**
 * The next step of each process of a list page: its open task that is due first, and how many more open tasks it has.
 * A task belongs to a process when it is linked to it (task.processid) or names one of the document numbers the process
 * itself carries, of a type the user may view and that exactly one document of that type has in the tenant that owns
 * it (the direct relations of Application_Service_DocumentContext; documents found further along the case are left to
 * the related information of the process). Read only, in a bounded number of queries for the whole page.
 */
final class Processes_Service_NextSteps
{
	private Zend_Db_Adapter_Abstract $db;
	private DEEC_Permission $permission;
	private array $user;
	private array $client;

	public function __construct(?Zend_Db_Adapter_Abstract $db = null)
	{
		$this->db = $db ?? Zend_Db_Table::getDefaultAdapter();
		$this->user = (array)Zend_Registry::get('User');
		$this->client = (array)Zend_Registry::get('Client');
		$this->permission = new DEEC_Permission($this->user);
	}

	/**
	 * Per process id: ['task' => [id, title, duedate, due (overdue|today|future|undated), action], 'more' => open tasks
	 * besides it]; processes without an open task are left out. $processes are list rows with id and the number columns.
	 */
	public function forProcesses(array $processes): array
	{
		if (!$processes || ($this->permission->hasModule('tasks') && !$this->permission->hasActionPermission('tasks', 'task', 'view'))) return [];
		$numbers = [];
		foreach ($processes as $process) {
			foreach (Application_Service_DocumentContext::TASK_NUMBERS as $column => $type) {
				if ((int)($process[$column] ?? 0) > 0) $numbers[$type][(int)$process[$column]] = true;
			}
		}
		$unique = $this->unique($numbers);
		$conditions = [$this->db->quoteInto('processid IN (?)', array_map(fn($process) => (int)$process['id'], $processes))];
		foreach (Application_Service_DocumentContext::TASK_NUMBERS as $column => $type) {
			if (!empty($unique[$type])) $conditions[] = $this->db->quoteInto($column . ' IN (?)', array_keys($unique[$type]));
		}
		$owner = (int)($this->client['modules']['tasks'] ?? $this->user['clientid']);
		$columns = array_merge(['id', 'title', 'duedate', 'processid'], array_keys(Application_Service_DocumentContext::TASK_NUMBERS));
		$tasks = $this->db->fetchAll($this->db->select()->from('task', $columns)->where('clientid = ?', $owner)->where('deleted = 0')->where('completed = 0')
			->where('cancelled = 0')->where('state NOT IN (?)', [105, 106])->where('(' . implode(' OR ', $conditions) . ')')
			->order(new Zend_Db_Expr('duedate IS NULL'))->order('duedate ASC')->order('id DESC'));
		$today = date('Y-m-d');
		$action = !$this->permission->hasModule('tasks') || $this->permission->hasActionPermission('tasks', 'task', 'edit') ? 'edit' : 'view';
		$steps = [];
		foreach ($processes as $process) {
			// The unique numbers of the process by type; a task names them in any column of that type (invoice or prepayment).
			$own = [];
			foreach (Application_Service_DocumentContext::TASK_NUMBERS as $column => $type) {
				$number = (int)($process[$column] ?? 0);
				if (isset($unique[$type][$number])) $own[$type][$number] = true;
			}
			$own = array_filter($tasks, function (array $task) use ($process, $own) {
				if ((int)$task['processid'] === (int)$process['id']) return true;
				foreach (Application_Service_DocumentContext::TASK_NUMBERS as $column => $type) if (isset($own[$type][(int)$task[$column]])) return true;
				return false;
			});
			if (!$own) continue;
			$task = reset($own);
			$day = (string)($task['duedate'] ?? '');
			$steps[(int)$process['id']] = ['task' => ['id' => (int)$task['id'], 'title' => (string)$task['title'], 'duedate' => $day, 'action' => $action,
				'due' => $day === '' || $day < '1000-01-01' ? 'undated' : ($day < $today ? 'overdue' : ($day === $today ? 'today' : 'future'))], 'more' => count($own) - 1];
		}
		return $steps;
	}

	/** Numbers of visible types that exactly one undeleted document has in the tenant that owns its module. */
	private function unique(array $numbers): array
	{
		$unique = [];
		foreach ($numbers as $type => $values) {
			$module = DEEC_Document_Chain::TYPES[$type];
			if (!$this->permission->hasActionPermission($module, $type, 'view')) continue;
			$owner = (int)($this->client['modules'][$module] ?? $this->user['clientid']);
			$found = $this->db->fetchCol($this->db->select()->from($type, [$type . 'id'])->where('clientid = ?', $owner)->where('deleted = 0')
				->where($type . 'id IN (?)', array_keys($values))->group($type . 'id')->having('COUNT(*) = 1'));
			foreach ($found as $number) $unique[$type][(int)$number] = true;
		}
		return $unique;
	}
}
