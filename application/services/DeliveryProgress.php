<?php

/**
 * Delivery progress of the sales orders of a business case, derived from their delivery notes: per item ordered,
 * delivered (issued delivery notes, returns as negative quantities subtracted) and open quantities. Only relations that
 * exist and are unique count: a delivery note belongs to the sales order whose number it carries, a position to the order
 * position of the same item and unit. Whatever cannot be assigned that way makes the order "unclear" and shows no
 * quantities: positions without an item, units that differ, delivered items the order does not contain, more returned
 * than delivered, or an issued delivery note of the case that names no order of it. Order numbers several orders carry
 * never reach it: DEEC_Document_Chain leaves them out.
 *
 * Read only: it never writes a status, the manual delivery status of a process or task stays as it is. Sales orders and
 * delivery notes are read with their view permission in the tenant that owns sales, without deleted ones.
 */
final class Application_Service_DeliveryProgress
{
	// Orders shown; items shown per order.
	public const ORDER_LIMIT = 5;
	public const ITEM_LIMIT = 10;

	private Zend_Db_Adapter_Abstract $db;
	private DEEC_Permission $permission;
	private int $owner;

	public function __construct(?Zend_Db_Adapter_Abstract $db = null)
	{
		$this->db = $db ?? Zend_Db_Table::getDefaultAdapter();
		$user = (array)Zend_Registry::get('User');
		$client = (array)Zend_Registry::get('Client');
		$this->permission = new DEEC_Permission($user);
		$this->owner = (int)($client['modules']['sales'] ?? $user['clientid']);
	}

	/**
	 * Progress of the given sales orders (rows of DEEC_Document_Chain::resolve(): id, number, cancelled, action) against
	 * their delivery notes; $deliveries are the delivery note rows of the same case (to find those naming no order of it).
	 * Null without view permission for sales orders or delivery notes, or without an issued, active order that has
	 * positions or delivery notes.
	 * @return ?array{total: int, unassigned: int, orders: list<array>}
	 */
	public function orders(array $orders, array $deliveries): ?array
	{
		if (!$this->permission->hasActionPermission('sales', 'salesorder', 'view') || !$this->permission->hasActionPermission('sales', 'deliveryorder', 'view')) return null;
		$orders = array_values(array_filter($orders, fn($row) => (int)$row['number'] > 0 && empty($row['cancelled'])));
		if (!$orders) return null;
		$numbers = array_map(fn($row) => (int)$row['number'], $orders);
		// Issued delivery notes of the case that name no order of it cannot be assigned: no order is certain then.
		$unassigned = count(array_filter($deliveries, fn($row) => (int)$row['number'] > 0 && empty($row['cancelled']) && !in_array((int)($row['salesorderid'] ?? 0), $numbers, true)));
		$notes = $this->db->fetchAll($this->db->select()->from('deliveryorder', ['id', 'number' => 'deliveryorderid', 'salesorderid', 'state', 'cancelled'])
			->where('clientid = ?', $this->owner)->where('deleted = 0')->where('salesorderid IN (?)', $numbers));
		$notes = array_values(array_filter($notes, fn($row) => empty($row['cancelled']) && (int)$row['state'] !== 106));
		$ordered = $this->positions('salesorderpos', array_map(fn($row) => (int)$row['id'], $orders));
		$delivered = $this->positions('deliveryorderpos', array_map(fn($row) => (int)$row['id'], array_filter($notes, fn($row) => (int)$row['number'] > 0)));

		$result = [];
		foreach ($orders as $order) {
			$own = array_filter($notes, fn($row) => (int)$row['salesorderid'] === (int)$order['number']);
			// An order without positions and delivery notes has nothing to tell.
			if (empty($ordered[(int)$order['id']]) && !$own) continue;
			$issued = array_filter($own, fn($row) => (int)$row['number'] > 0);
			$reasons = [];
			if ($unassigned) $reasons[] = 'unassigned';
			$items = [];
			foreach ($ordered[(int)$order['id']] ?? [] as $position) {
				if ($position['itemid'] <= 0) { $reasons[] = 'noitem'; continue; }
				if ($position['quantity'] < 0) $reasons[] = 'negative';
				$item = &$items[$position['itemid']];
				$item ??= ['itemid' => $position['itemid'], 'sku' => $position['sku'], 'title' => $position['title'], 'uom' => $position['uom'], 'ordered' => 0.0, 'delivered' => 0.0, 'returned' => 0.0];
				if ($item['uom'] !== $position['uom']) $reasons[] = 'uom';
				$item['ordered'] += $position['quantity'];
				unset($item);
			}
			foreach ($issued as $note) {
				foreach ($delivered[(int)$note['id']] ?? [] as $position) {
					if ($position['itemid'] <= 0) { $reasons[] = 'noitem'; continue; }
					if (!isset($items[$position['itemid']])) { $reasons[] = 'extra'; continue; }
					if ($items[$position['itemid']]['uom'] !== $position['uom']) $reasons[] = 'uom';
					if ($position['quantity'] < 0) $items[$position['itemid']]['returned'] -= $position['quantity'];
					$items[$position['itemid']]['delivered'] += $position['quantity'];
				}
			}
			// More returned than delivered tells of a relation the documents do not show.
			foreach ($items as $item) if (round($item['delivered'], 4) < 0) $reasons[] = 'negative';
			$reasons = array_values(array_unique($reasons));
			$row = ['id' => (int)$order['id'], 'number' => (int)$order['number'], 'action' => $order['action'] ?? 'view', 'module' => 'sales', 'controller' => 'salesorder', 'current' => !empty($order['current']),
				'notes' => count($issued), 'drafts' => count($own) - count($issued), 'reasons' => $reasons, 'status' => 'unclear', 'items' => [], 'more' => 0];
			if (!$reasons && $items) {
				foreach ($items as &$item) {
					$item = array_map(fn($value) => is_float($value) ? round($value, 4) : $value, $item);
					$item['open'] = max(0.0, round($item['ordered'] - $item['delivered'], 4));
					$item['over'] = max(0.0, round($item['delivered'] - $item['ordered'], 4));
				}
				unset($item);
				$sent = array_sum(array_map(fn($item) => max(0.0, $item['delivered']), $items));
				$open = array_sum(array_column($items, 'open'));
				$row['status'] = $open <= 0 ? 'complete' : ($sent > 0 ? 'partial' : 'open');
				$row['items'] = array_slice(array_values($items), 0, self::ITEM_LIMIT);
				$row['more'] = max(0, count($items) - self::ITEM_LIMIT);
			} elseif (!$reasons) {
				$row['reasons'] = ['empty'];
			}
			$result[] = $row;
		}
		return $result ? ['total' => count($result), 'unassigned' => $unassigned, 'orders' => array_slice($result, 0, self::ORDER_LIMIT)] : null;
	}

	/** Positions of the given documents in the owner tenant by document: item, unit (trimmed, case kept), quantity, sku and title. */
	private function positions(string $table, array $parents): array
	{
		if (!$parents) return [];
		$rows = $this->db->fetchAll($this->db->select()->from($table, ['parentid', 'itemid', 'sku', 'title', 'uom', 'quantity'])
			->where('clientid = ?', $this->owner)->where('deleted = 0')->where('parentid IN (?)', $parents)->order(['parentid', 'ordering', 'id']));
		$positions = [];
		foreach ($rows as $row) {
			$positions[(int)$row['parentid']][] = ['itemid' => (int)$row['itemid'], 'sku' => (string)$row['sku'], 'title' => (string)$row['title'],
				'uom' => trim((string)$row['uom']), 'quantity' => round((float)$row['quantity'], 4)];
		}
		return $positions;
	}
}
