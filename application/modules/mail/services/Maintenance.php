<?php

/**
 * Explicit maintenance of stored mail data for one tenant (application/cli/mail-maintenance.php), never part of an update or
 * a request: a dry run counts only, a run with apply changes what the count named and reports each change by its ids and
 * values, never content. Repeatable: a second run finds nothing to change.
 */
final class Mail_Service_Maintenance
{
	private const BATCH = 500;

	public function __construct(private Zend_Db_Adapter_Abstract $db, private int $client) {}

	/**
	 * The day of each AI deadline of a shown result read again from its stored words (Mail_Service_Deadline, after languages
	 * were added), in the time zone of the tenant: no AI call. A deadline people confirmed or removed for the message
	 * (mailfollow.deadlineset, for the team or a person) stays as it is, and so does its AI day. A result the worker replaces
	 * meanwhile is left alone.
	 * @return array{task: string, apply: bool, checked: int, changes: int, unchanged: int, confirmed: int, changed?: list<array{id: int, message: int, from: ?string, to: ?string}>}
	 */
	public function deadlines(bool $apply): array
	{
		$zone = Mail_Service_Deadline::zone($this->db, $this->client);
		$confirmed = 'EXISTS (SELECT 1 FROM mailfollow f WHERE f.clientid = a.clientid AND f.mailmessageid = a.mailmessageid AND f.deadlineset = 1)';
		$result = ['task' => 'deadlines', 'apply' => $apply, 'checked' => 0, 'changes' => 0, 'unchanged' => 0,
			'confirmed' => (int)$this->db->fetchOne("SELECT COUNT(*) FROM mailai a WHERE a.clientid = ? AND a.checked IS NOT NULL AND a.deadline IS NOT NULL AND $confirmed", [$this->client])];
		if ($apply) $result['changed'] = [];
		$last = 0;
		do {
			$rows = $this->db->fetchAll("SELECT a.id, a.mailmessageid, a.deadline, a.duedate, m.receivedutc FROM mailai a JOIN mailmessage m ON m.clientid = a.clientid AND m.id = a.mailmessageid"
				. " WHERE a.clientid = ? AND a.id > ? AND a.checked IS NOT NULL AND a.deadline IS NOT NULL AND NOT $confirmed ORDER BY a.id LIMIT " . self::BATCH, [$this->client, $last]);
			foreach ($rows as $row) {
				$last = (int)$row['id'];
				$result['checked']++;
				$day = Mail_Service_Deadline::resolve((string)$row['deadline'], (string)$row['receivedutc'], $zone);
				if ($day === $row['duedate']) { $result['unchanged']++; continue; }
				if (!$apply) { $result['changes']++; continue; }
				$changed = $this->db->query("UPDATE mailai SET duedate = ? WHERE clientid = ? AND id = ? AND checked IS NOT NULL AND deadline = ? AND duedate <=> ?",
					[$day, $this->client, $last, $row['deadline'], $row['duedate']])->rowCount();
				if (!$changed) continue;
				$result['changes']++;
				$result['changed'][] = ['id' => $last, 'message' => (int)$row['mailmessageid'], 'from' => $row['duedate'], 'to' => $day];
			}
		} while (count($rows) === self::BATCH);
		return $result;
	}
}
