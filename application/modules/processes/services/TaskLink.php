<?php

/**
 * The optional link of a task to a process (task.processid). A task names a process only when the user may view
 * processes and the process exists, undeleted, in the tenant that owns processes for the user; anything else is neither
 * stored nor shown. The link is never required, and a task without one stays as it is.
 */
final class Processes_Service_TaskLink
{
	// Process columns a new task of the process takes over: its customer and the documents it names.
	public const COPY = ['contactid', 'contactperson', 'contactpersonid', 'quoteid', 'salesorderid', 'invoiceid', 'prepaymentinvoiceid', 'deliveryorderid', 'creditnoteid', 'purchaseorderid',
		'billingname1', 'billingname2', 'billingdepartment', 'billingstreet', 'billingpostcode', 'billingcity', 'billingcountry', 'shippingname1', 'shippingname2', 'shippingdepartment',
		'shippingstreet', 'shippingpostcode', 'shippingcity', 'shippingcountry', 'shippingphone', 'vatin', 'currency'];
	// Processes offered to link a task with: the open ones of its customer, the newest first.
	public const OPTION_LIMIT = 50;

	private Zend_Db_Adapter_Abstract $db;
	private DEEC_Permission $permission;
	private int $owner;

	public function __construct(?Zend_Db_Adapter_Abstract $db = null)
	{
		$this->db = $db ?? Zend_Db_Table::getDefaultAdapter();
		$user = (array)Zend_Registry::get('User');
		$client = (array)Zend_Registry::get('Client');
		$this->permission = new DEEC_Permission($user);
		$this->owner = (int)($client['modules']['processes'] ?? $user['clientid']);
	}

	public function allowed(): bool
	{
		return $this->permission->hasActionPermission('processes', 'process', 'view');
	}

	/** The process a task may name, with the columns a new task takes over; null when the user may not see it. */
	public function process(int $id): ?array
	{
		if ($id <= 0 || !$this->allowed()) return null;
		$row = $this->db->fetchRow($this->db->select()->from('process', array_merge(['id', 'title', 'processdate', 'state'], self::COPY))
			->where('id = ?', $id)->where('clientid = ?', $this->owner)->where('deleted = 0'));
		return $row ? ['id' => (int)$row['id'], 'action' => $this->permission->hasActionPermission('processes', 'process', 'edit') ? 'edit' : 'view'] + $row : null;
	}

	/**
	 * Processes to choose for a task of the customer with this contact number: its open processes (not completed or
	 * cancelled), and the one the task names, if the user may see it. id => title (date).
	 */
	public function options(int $contact, int $current): array
	{
		if (!$this->allowed()) return [];
		$conditions = [];
		if ($contact > 0) $conditions[] = $this->db->quoteInto('(contactid = ? AND completed = 0 AND cancelled = 0 AND state NOT IN (105, 106))', $contact);
		if ($current > 0) $conditions[] = $this->db->quoteInto('id = ?', $current);
		if (!$conditions) return [];
		$rows = $this->db->fetchAll($this->db->select()->from('process', ['id', 'title', 'processdate'])->where('clientid = ?', $this->owner)->where('deleted = 0')
			->where('(' . implode(' OR ', $conditions) . ')')->order('id DESC')->limit(self::OPTION_LIMIT));
		$options = [];
		foreach ($rows as $row) {
			$date = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$row['processdate']);
			$title = trim((string)$row['title']) !== '' ? (string)$row['title'] : '#' . (int)$row['id'];
			$options[(string)(int)$row['id']] = $date && $date->format('Y') > '1000' ? $title . ' (' . $date->format('d.m.Y') . ')' : $title;
		}
		return $options;
	}
}
