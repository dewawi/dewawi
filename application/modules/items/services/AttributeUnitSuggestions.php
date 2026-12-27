<?php

// Units for numbers stored before units were recorded (PIM-132 K3a): a number without unitcode whose display text (uom)
// names exactly one unit of the catalog gets that unit as a suggestion, never more. A value stored before types were
// recorded (datatype NULL) counts as such a number when it reads as one without doubt (AttributeIdentity::value()); it
// then becomes a number with that unit, its value in number form ("12,5" as "12.5"). Nothing is written without a
// person confirming it, one value on the item page (AttributeSettings, field unitsuggestion) or all values of one display
// text here. The display texts, the origin and the check stay as they are; a checked value shows as changed since its
// check, because type, value and unit are part of what a check covers. Nothing is converted.
class Items_Service_AttributeUnitSuggestions
{
	public const LIMIT = 500;

	// A value SQL reads as a number as AttributeIdentity::value('number') does: one decimal separator at most, no
	// leading zero, and not a group of thousands like "1.500" that might mean 1.5 or 1500.
	private const NUMBER = '^-?(0|[1-9][0-9]*)([.,][0-9]+)?$';
	private const THOUSANDS = '^-?[1-9][0-9]{0,2}[.,][0-9]{3}$';

	private Items_Model_DbTable_Item $itemDb;
	private Zend_Db_Adapter_Abstract $db;
	private Application_Controller_Action_Helper_Access $access;

	public function __construct()
	{
		$this->itemDb = new Items_Model_DbTable_Item();
		$this->db = $this->itemDb->getAdapter();
		$this->access = Zend_Controller_Action_HelperBroker::getStaticHelper('Access');
	}

	// The columns confirming the suggestion writes for a stored value (unitcode, and for a value without type also datatype
	// and the value in number form), or null if it has none: a number, or a value without type that reads as one, without
	// unit, whose display text names exactly one unit.
	public static function forRow(array $row): ?array
	{
		if(($row['unitcode'] ?? null) !== null || !in_array($row['datatype'] ?? null, [null, 'number'], true)) return null;
		$code = Items_Service_AttributeUnits::fromText((string)($row['uom'] ?? ''));
		if($code === null) return null;
		if($row['datatype'] === 'number') return ['unitcode' => $code];
		// Spaces around the value go, as SQL TRIM() drops them (candidates()); any other white space keeps it a text.
		$plain = trim((string)($row['value'] ?? ''), ' ');
		if($plain === '' || preg_match('/\s/u', $plain)) return null;
		try {
			$value = Items_Service_AttributeIdentity::value('number', $plain);
		} catch(Items_Service_ImportValueError $error) {
			return null;
		}
		return ['datatype' => 'number'] + ($value !== $row['value'] ? ['value' => $value] : []) + ['unitcode' => $code];
	}

	// The display texts of the tenant's numbers without unit, most frequent first: the text, the unit it names (null when
	// it names none or not without doubt), how many values and items carry it, how many of those values are checked and
	// how many have no type yet and become numbers.
	public function overview(): array
	{
		$this->requirePermission('view');
		$groups = [];
		foreach($this->db->fetchAll('SELECT BINARY a.uom AS uom, COUNT(*) AS attributes, COUNT(DISTINCT a.parentid) AS items, SUM(a.reviewed IS NOT NULL) AS checked, SUM(a.datatype IS NULL) AS untyped'
			. ' FROM itematr a JOIN item i ON i.id = a.parentid AND i.clientid = a.clientid AND i.deleted = 0 WHERE ' . $this->candidates() . ' GROUP BY BINARY a.uom ORDER BY attributes DESC, uom', [$this->clientId()]) as $row) {
			$code = Items_Service_AttributeUnits::fromText((string)$row['uom']);
			$groups[] = ['uom' => (string)$row['uom'], 'unitcode' => $code, 'unitSymbol' => $code === null ? null : Items_Service_AttributeUnits::symbol($code),
				'attributes' => (int)$row['attributes'], 'items' => (int)$row['items'], 'checked' => (int)$row['checked'], 'untyped' => (int)$row['untyped']];
		}
		return $groups;
	}

	// Gives the unit the display text names to its numbers without unit, at most LIMIT values per call, in id order; the
	// unit is worked out here again, never taken from the request. Values of items another person has open are left for a
	// later call. Returns how many were given the unit, how many were left on locked items and how many remain.
	public function confirm(string $uom): array
	{
		$this->requirePermission('edit');
		$code = Items_Service_AttributeUnits::fromText($uom);
		if($code === null) throw new DomainException('ITEMS_ATTRIBUTE_UNIT_NO_SUGGESTION');
		$this->db->beginTransaction();
		try {
			$rows = $this->db->fetchAll('SELECT a.id, a.parentid, a.datatype, a.value, a.uom, a.unitcode, i.locked, i.lockedtime FROM itematr a JOIN item i ON i.id = a.parentid AND i.clientid = a.clientid AND i.deleted = 0'
				. ' WHERE ' . $this->candidates() . ' AND BINARY a.uom = ? ORDER BY a.id LIMIT ' . (self::LIMIT + 1) . ' FOR UPDATE', [$this->clientId(), $uom]);
			$more = count($rows) > self::LIMIT;
			$rows = array_slice($rows, 0, self::LIMIT);
			$userId = $this->userId();
			// Values with the same change are written together: the typed numbers, and the values without type by their number form.
			$changes = [];
			$confirmed = 0;
			$locked = 0;
			foreach($rows as $row) {
				if($this->access->isLocked($row['locked'] ?? 0, $row['lockedtime'] ?? null, $userId)) {
					$locked++;
					continue;
				}
				$change = self::forRow($row);
				if($change === null || $change['unitcode'] !== $code) continue;
				$changes[json_encode($change)] ??= [$change, []];
				$changes[json_encode($change)][1][] = (int)$row['id'];
				$confirmed++;
			}
			foreach($changes as [$change, $ids]) {
				$this->db->update('itematr', $change + ['modified' => date('Y-m-d H:i:s'), 'modifiedby' => $userId], [$this->db->quoteInto('id IN (?)', $ids), 'clientid = ?' => $this->clientId()]);
			}
			$remaining = (int)$this->db->fetchOne('SELECT COUNT(*) FROM itematr a JOIN item i ON i.id = a.parentid AND i.clientid = a.clientid AND i.deleted = 0 WHERE ' . $this->candidates() . ' AND BINARY a.uom = ?', [$this->clientId(), $uom]);
			$this->db->commit();
		} catch(Throwable $error) {
			$this->db->rollBack();
			throw $error;
		}
		return ['unitcode' => $code, 'confirmed' => $confirmed, 'locked' => $locked, 'remaining' => $remaining, 'more' => $more];
	}

	// Numbers of the tenant without unit that carry a display text, and values without type that read as numbers (as
	// forRow() reads them); the first placeholder is the tenant.
	private function candidates(): string
	{
		return "a.clientid = ? AND a.deleted = 0 AND a.unitcode IS NULL AND a.uom IS NOT NULL AND TRIM(a.uom) <> ''"
			. " AND (a.datatype = 'number' OR (a.datatype IS NULL AND TRIM(a.value) REGEXP '" . self::NUMBER . "' AND TRIM(a.value) NOT REGEXP '" . self::THOUSANDS . "' AND TRIM(a.value) NOT REGEXP '[[:space:]]'))";
	}

	private function requirePermission(string $action): void
	{
		if(!(new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission('items', 'item', $action)) throw new DomainException('MESSAGES_ACCESS_DENIED');
	}

	private function clientId(): int
	{
		return (int)$this->itemDb->getClientId();
	}

	private function userId(): int
	{
		return (int)(((array)Zend_Registry::get('User'))['id'] ?? 0);
	}
}
