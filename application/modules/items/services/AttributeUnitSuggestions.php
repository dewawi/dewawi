<?php

// Units for numbers stored before units were recorded (PIM-132 K3a): a number without unitcode whose display text (uom)
// names exactly one unit of the catalog gets that unit as a suggestion, never more. Nothing is written without a person
// confirming it, one value on the item page (AttributeSettings, field unitcode) or all values of one display text here.
// The value, its display text, its origin and its check stay as they are; a checked value shows as changed since its
// check, because the unit is part of what a check covers. Nothing is converted.
class Items_Service_AttributeUnitSuggestions
{
	public const LIMIT = 500;

	private Items_Model_DbTable_Item $itemDb;
	private Zend_Db_Adapter_Abstract $db;
	private Application_Controller_Action_Helper_Access $access;

	public function __construct()
	{
		$this->itemDb = new Items_Model_DbTable_Item();
		$this->db = $this->itemDb->getAdapter();
		$this->access = Zend_Controller_Action_HelperBroker::getStaticHelper('Access');
	}

	// The display texts of the tenant's numbers without unit, most frequent first: the text, the unit it names (null when
	// it names none or not without doubt), how many values and items carry it, and how many of those values are checked.
	public function overview(): array
	{
		$this->requirePermission('view');
		$groups = [];
		foreach($this->db->fetchAll('SELECT BINARY a.uom AS uom, COUNT(*) AS attributes, COUNT(DISTINCT a.parentid) AS items, SUM(a.reviewed IS NOT NULL) AS checked'
			. ' FROM itematr a JOIN item i ON i.id = a.parentid AND i.clientid = a.clientid AND i.deleted = 0 WHERE ' . $this->candidates() . ' GROUP BY BINARY a.uom ORDER BY attributes DESC, uom', [$this->clientId()]) as $row) {
			$code = Items_Service_AttributeUnits::fromText((string)$row['uom']);
			$groups[] = ['uom' => (string)$row['uom'], 'unitcode' => $code, 'unitSymbol' => $code === null ? null : Items_Service_AttributeUnits::symbol($code),
				'attributes' => (int)$row['attributes'], 'items' => (int)$row['items'], 'checked' => (int)$row['checked']];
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
			$rows = $this->db->fetchAll('SELECT a.id, a.parentid, i.locked, i.lockedtime FROM itematr a JOIN item i ON i.id = a.parentid AND i.clientid = a.clientid AND i.deleted = 0'
				. ' WHERE ' . $this->candidates() . ' AND BINARY a.uom = ? ORDER BY a.id LIMIT ' . (self::LIMIT + 1) . ' FOR UPDATE', [$this->clientId(), $uom]);
			$more = count($rows) > self::LIMIT;
			$rows = array_slice($rows, 0, self::LIMIT);
			$userId = $this->userId();
			$ids = [];
			$locked = 0;
			foreach($rows as $row) {
				if($this->access->isLocked($row['locked'] ?? 0, $row['lockedtime'] ?? null, $userId)) $locked++;
				else $ids[] = (int)$row['id'];
			}
			if($ids) $this->db->update('itematr', ['unitcode' => $code, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $userId], [$this->db->quoteInto('id IN (?)', $ids), 'clientid = ?' => $this->clientId()]);
			$remaining = (int)$this->db->fetchOne('SELECT COUNT(*) FROM itematr a JOIN item i ON i.id = a.parentid AND i.clientid = a.clientid AND i.deleted = 0 WHERE ' . $this->candidates() . ' AND BINARY a.uom = ?', [$this->clientId(), $uom]);
			$this->db->commit();
		} catch(Throwable $error) {
			$this->db->rollBack();
			throw $error;
		}
		return ['unitcode' => $code, 'confirmed' => count($ids), 'locked' => $locked, 'remaining' => $remaining, 'more' => $more];
	}

	// Numbers of the tenant without unit that carry a display text; the first placeholder is the tenant.
	private function candidates(): string
	{
		return "a.clientid = ? AND a.deleted = 0 AND a.datatype = 'number' AND a.unitcode IS NULL AND a.uom IS NOT NULL AND TRIM(a.uom) <> ''";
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
