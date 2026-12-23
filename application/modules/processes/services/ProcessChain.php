<?php

/**
 * Processes and documents of the same business case, for the mail assignment (M-02f): which process carries the number
 * of a document, and which documents and tasks belong to a process. Only unique relations count: a document whose number
 * several documents of its type carry in their tenant names no process, and a document that several processes carry is
 * reported as ambiguous, never resolved to one of them. Read only.
 *
 * Processes are read with their view permission in the tenant that owns processes, documents with the view permission of
 * their type in the tenant that owns their module (DEEC_Document_Chain), tasks in the tenant that owns tasks; deleted
 * records never count.
 */
final class Processes_Service_ProcessChain
{
	// Document numbers a process carries (column => type).
	public const NUMBERS = Application_Service_DocumentContext::TASK_NUMBERS;
	// Documents asked for per type; processes read per type (more makes the type not determinable); tasks of a process.
	public const DOCUMENT_LIMIT = 50;
	public const PROCESS_LIMIT = 200;
	public const TASK_LIMIT = 50;

	private Zend_Db_Adapter_Abstract $db;
	private DEEC_Permission $permission;
	private DEEC_Document_Chain $chain;
	private array $user;
	private array $client;

	public function __construct(?Zend_Db_Adapter_Abstract $db = null)
	{
		$this->db = $db ?? Zend_Db_Table::getDefaultAdapter();
		$this->user = (array)Zend_Registry::get('User');
		$this->client = (array)Zend_Registry::get('Client');
		$this->permission = new DEEC_Permission($this->user);
		$this->chain = new DEEC_Document_Chain($this->db);
	}

	/**
	 * The process each document belongs to, by "type:id" of the given documents (type => ids): ['process' => [id, title,
	 * contactid (customer number), state, owner]] when exactly one visible process carries its number, ['ambiguous' =>
	 * count] when several do. Documents without a unique number, without a process or not visible are left out.
	 */
	public function processesFor(array $documents): array
	{
		if (!$this->permission->hasActionPermission('processes', 'process', 'view')) return [];
		$owner = $this->owner('processes');
		$result = [];
		foreach ($documents as $type => $ids) {
			$columns = array_keys(array_filter(self::NUMBERS, fn($numberType) => $numberType === $type));
			$ids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array)$ids), fn($id) => $id > 0))), 0, self::DOCUMENT_LIMIT);
			if (!$columns || !$ids || !$this->chain->visible($type)) continue;
			$documentOwner = $this->owner(DEEC_Document_Chain::TYPES[$type]);
			$numbers = array_map('intval', $this->db->fetchPairs($this->db->select()->from($type, ['id', $type . 'id'])->where('clientid = ?', $documentOwner)
				->where('deleted = 0')->where('id IN (?)', $ids)->where($type . 'id > 0')));
			if (!$numbers) continue;
			// A number several documents of the type carry names no document, so no process either.
			$unique = array_map('intval', $this->db->fetchCol($this->db->select()->from($type, [$type . 'id'])->where('clientid = ?', $documentOwner)->where('deleted = 0')
				->where($type . 'id IN (?)', array_values($numbers))->group($type . 'id')->having('COUNT(*) = 1')));
			$numbers = array_filter($numbers, fn($number) => in_array($number, $unique, true));
			if (!$numbers) continue;
			$conditions = array_map(fn($column) => $this->db->quoteInto($column . ' IN (?)', array_values($numbers)), $columns);
			$processes = $this->db->fetchAll($this->db->select()->from('process', array_merge(['id', 'title', 'contactid', 'state'], $columns))->where('clientid = ?', $owner)
				->where('deleted = 0')->where('(' . implode(' OR ', $conditions) . ')')->order('id')->limit(self::PROCESS_LIMIT + 1));
			// More processes than read could hide a second one of a number: nothing of the type is certain then.
			if (count($processes) > self::PROCESS_LIMIT) continue;
			foreach ($numbers as $id => $number) {
				$carrying = array_values(array_filter($processes, function (array $process) use ($columns, $number) {
					foreach ($columns as $column) if ((int)$process[$column] === $number) return true;
					return false;
				}));
				if (count($carrying) > 1) {
					$result[$type . ':' . $id] = ['ambiguous' => count($carrying)];
				} elseif ($carrying) {
					$result[$type . ':' . $id] = ['process' => ['id' => (int)$carrying[0]['id'], 'title' => (string)$carrying[0]['title'], 'contactid' => (int)$carrying[0]['contactid'],
						'state' => (int)$carrying[0]['state'], 'owner' => $owner]];
				}
			}
		}
		return $result;
	}

	/**
	 * What belongs to a process the user may see: the process itself, the documents of its business case resolved from the
	 * numbers it carries (only unique ones, each type with its view permission) and its linked tasks (task.processid).
	 * A list of [type, id, number, title, owner]; empty when the process is not visible.
	 */
	public function objects(int $processId): array
	{
		if ($processId <= 0 || !$this->permission->hasActionPermission('processes', 'process', 'view')) return [];
		$owner = $this->owner('processes');
		$process = $this->db->fetchRow($this->db->select()->from('process', array_merge(['id', 'title'], array_keys(self::NUMBERS)))->where('id = ?', $processId)
			->where('clientid = ?', $owner)->where('deleted = 0'));
		if (!$process) return [];
		$objects = [['type' => 'process', 'id' => (int)$process['id'], 'number' => (int)$process['id'], 'title' => (string)$process['title'], 'owner' => $owner]];
		$seeds = [];
		foreach (self::NUMBERS as $column => $type) if ((int)$process[$column] > 0) $seeds[$type][] = (int)$process[$column];
		if ($seeds) {
			foreach ($this->chain->resolve($seeds)['documents'] as $type => $rows) {
				$documentOwner = $this->owner(DEEC_Document_Chain::TYPES[$type]);
				foreach ($rows as $row) $objects[] = ['type' => $type, 'id' => $row['id'], 'number' => $row['number'], 'title' => (string)$row['title'], 'owner' => $documentOwner];
			}
		}
		// Tasks have no permission entry of their own: the ACL default applies, as for the tasks of the related information.
		if (!$this->permission->hasModule('tasks') || $this->permission->hasActionPermission('tasks', 'task', 'view')) {
			$taskOwner = $this->owner('tasks');
			$tasks = $this->db->fetchAll($this->db->select()->from('task', ['id', 'title'])->where('processid = ?', $processId)->where('clientid = ?', $taskOwner)
				->where('deleted = 0')->order('id')->limit(self::TASK_LIMIT));
			foreach ($tasks as $task) $objects[] = ['type' => 'task', 'id' => (int)$task['id'], 'number' => (int)$task['id'], 'title' => (string)$task['title'], 'owner' => $taskOwner];
		}
		return $objects;
	}

	private function owner(string $module): int
	{
		return (int)($this->client['modules'][$module] ?? $this->user['clientid']);
	}
}
