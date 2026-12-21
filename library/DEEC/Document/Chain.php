<?php

/**
 * The documents of one business case, derived from the document numbers they carry: a sales order names the number of
 * its quote, a delivery note those of its order and invoice, a reminder that of its invoice, and so on. Starting from
 * known numbers, every document that has one of them or names one belongs to the case, and its own numbers extend the
 * case. Several delivery notes, invoices, credit notes or purchase orders appear as they exist; nothing is inferred.
 *
 * Read only. Each document type is read with its view permission, in the tenant that owns its module's data
 * (DEEC_Permission::getObjectContext() resolves the same tenant) and without deleted documents; a type the user may not
 * see neither appears nor extends the case. A number that more than one document of its type carries in that tenant is
 * ambiguous: it is neither resolved nor followed, and is reported as such.
 */
class DEEC_Document_Chain
{
	// Document types in the order of a business case, with their module.
	public const TYPES = [
		'quoterequest' => 'purchases', 'quote' => 'sales', 'salesorder' => 'sales', 'purchaseorder' => 'purchases',
		'deliveryorder' => 'sales', 'invoice' => 'sales', 'creditnote' => 'sales', 'reminder' => 'sales',
	];
	// Numbers of other documents a document type carries (column => type of the number).
	public const REFERENCES = [
		'quoterequest' => ['quoteid' => 'quote', 'salesorderid' => 'salesorder', 'invoiceid' => 'invoice'],
		'quote' => [],
		'salesorder' => ['quoteid' => 'quote'],
		'purchaseorder' => ['quoteid' => 'quote', 'salesorderid' => 'salesorder', 'invoiceid' => 'invoice', 'quoterequestid' => 'quoterequest'],
		'deliveryorder' => ['quoteid' => 'quote', 'salesorderid' => 'salesorder', 'invoiceid' => 'invoice'],
		'invoice' => ['quoteid' => 'quote', 'salesorderid' => 'salesorder', 'deliveryorderid' => 'deliveryorder'],
		'creditnote' => ['quoteid' => 'quote', 'salesorderid' => 'salesorder', 'invoiceid' => 'invoice'],
		'reminder' => ['invoiceid' => 'invoice'],
	];
	// Rounds of extension by default: quote → order → delivery note/invoice → credit note/reminder.
	public const ROUNDS = 4;
	// Safety bound of documents read per type and round.
	private const READ_LIMIT = 100;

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

	/** Seeds of a document row of the given type: its own number and the numbers it names. @return array<string, int[]> */
	public static function seeds(string $type, array $row): array
	{
		$seeds = [];
		foreach ([$type . 'id' => $type] + (self::REFERENCES[$type] ?? []) as $column => $other) {
			$number = (int)($row[$column] ?? 0);
			if ($number > 0) $seeds[$other][] = $number;
		}
		return $seeds;
	}

	/** Whether the current user may see documents of the type (and so whether resolve() reads it). */
	public function visible(string $type): bool
	{
		return isset(self::TYPES[$type]) && $this->permission->hasActionPermission(self::TYPES[$type], $type, 'view');
	}

	/**
	 * The case of the given numbers (type => numbers). 'documents' lists the visible documents by type, issued ones by
	 * date and then drafts; 'numbers' tells for every number of a visible type the case knows whether a document has it
	 * ('found'), whether several documents share it ('ambiguous') or neither ('missing'). $rounds bounds the extension:
	 * 1 reads the documents that have or name the given numbers only (their direct relations).
	 * @return array{documents: array<string, array[]>, numbers: array<string, array<int, string>>}
	 */
	public function resolve(array $seeds, int $rounds = self::ROUNDS): array
	{
		$rounds = max(1, min(self::ROUNDS, $rounds));
		$types = array_values(array_filter(array_keys(self::TYPES), fn($type) => $this->visible($type)));
		$blocked = [];
		// An ambiguous number found on the way is blocked and the case resolved again without it.
		for ($attempt = 0; $attempt < 3; $attempt++) {
			[$rows, $numbers] = $this->collect($types, $seeds, $blocked, $rounds);
			$ambiguous = $this->ambiguous($rows);
			if (!$ambiguous) break;
			foreach ($ambiguous as $type => $values) foreach ($values as $number) $blocked[$type][$number] = true;
		}
		foreach ($blocked as $type => $values) {
			foreach (array_keys($values) as $number) {
				$numbers[$type][$number] = 'ambiguous';
				foreach ($rows[$type] ?? [] as $id => $row) if ((int)$row['number'] === $number) unset($rows[$type][$id]);
			}
		}

		$documents = [];
		foreach (self::TYPES as $type => $module) {
			if (empty($rows[$type])) continue;
			$list = array_values($rows[$type]);
			usort($list, fn($a, $b) => [(int)$a['number'] <= 0, (string)$a['date'], (int)$a['id']] <=> [(int)$b['number'] <= 0, (string)$b['date'], (int)$b['id']]);
			$edit = $this->permission->hasActionPermission($module, $type, 'edit');
			foreach ($list as &$row) {
				$row['id'] = (int)$row['id'];
				$row['number'] = (int)$row['number'];
				$row['cancelled'] = !empty($row['cancelled']) || (int)$row['state'] === 106;
				$row += ['type' => $type, 'module' => $module, 'controller' => $type, 'draft' => $row['number'] <= 0,
					'action' => $edit && !DEEC_Permission::isDocumentReadonly($module, $type, [$type . 'id' => $row['number']] + $row) ? 'edit' : 'view'];
			}
			unset($row);
			$documents[$type] = $list;
		}
		$numbers = array_intersect_key($numbers, array_flip($types));
		return ['documents' => $documents, 'numbers' => $numbers];
	}

	/** @return array{0: array, 1: array} rows by type and id, known numbers by type ('found' or 'missing') */
	private function collect(array $types, array $seeds, array $blocked, int $rounds): array
	{
		$numbers = [];
		foreach ($seeds as $type => $values) {
			if (!isset(self::TYPES[$type])) continue;
			foreach ((array)$values as $number) if ((int)$number > 0 && empty($blocked[$type][(int)$number])) $numbers[$type][(int)$number] = 'missing';
		}
		$rows = [];
		for ($round = 0; $round < $rounds; $round++) {
			$added = false;
			foreach ($types as $type) {
				$conditions = [];
				if (!empty($numbers[$type])) $conditions[] = $this->db->quoteInto('d.' . $type . 'id IN (?)', array_keys($numbers[$type]));
				foreach (self::REFERENCES[$type] as $column => $other) {
					if (!empty($numbers[$other])) $conditions[] = $this->db->quoteInto('d.' . $column . ' IN (?)', array_keys($numbers[$other]));
				}
				if (!$conditions) continue;
				$columns = array_merge(['id', 'number' => $type . 'id', 'date' => $type . 'date', 'title', 'state', 'completed', 'cancelled', 'total', 'currency', 'contactid'],
					array_keys(self::REFERENCES[$type]));
				$select = $this->db->select()->from(['d' => $type], $columns)
					->where('d.clientid = ?', $this->owner(self::TYPES[$type]))->where('d.deleted = 0')
					->where('(' . implode(' OR ', $conditions) . ')')
					->order('d.id')->limit(self::READ_LIMIT);
				foreach ($this->db->fetchAll($select) as $row) {
					$number = (int)$row['number'];
					if ($number > 0 && !empty($blocked[$type][$number])) continue;
					if ($number > 0) {
						if (!isset($numbers[$type][$number])) $added = true;
						$numbers[$type][$number] = 'found';
					}
					foreach (self::REFERENCES[$type] as $column => $other) {
						$reference = (int)($row[$column] ?? 0);
						if ($reference > 0 && empty($blocked[$other][$reference]) && !isset($numbers[$other][$reference])) {
							$numbers[$other][$reference] = 'missing';
							$added = true;
						}
					}
					$rows[$type][(int)$row['id']] = $row;
				}
			}
			if (!$added) break;
		}
		return [$rows, $numbers];
	}

	/** Numbers that more than one document of their type carries. @return array<string, int[]> */
	private function ambiguous(array $rows): array
	{
		$ambiguous = [];
		foreach ($rows as $type => $list) {
			$counts = array_count_values(array_filter(array_map(fn($row) => (int)$row['number'], $list)));
			foreach ($counts as $number => $count) if ($count > 1) $ambiguous[$type][] = (int)$number;
		}
		return $ambiguous;
	}

	// Tenant that owns a module's data, as DEEC_Permission::getObjectContext() resolves it.
	private function owner(string $module): int
	{
		return (int)($this->client['modules'][$module] ?? $this->user['clientid']);
	}
}
