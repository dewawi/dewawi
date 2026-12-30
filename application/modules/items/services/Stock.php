<?php

class Items_Service_Stock
{
	// A booking's creation time is taken when its model is built, its stock row's when the row is written later in the same
	// request; a booking up to this many seconds before the first stock row of its tenant is therefore counted (VM-166).
	private const UNCOUNTED_MARGIN_S = 60;

	protected Items_Model_DbTable_Item $_itemDb;
	protected Items_Model_DbTable_Itemstock $_stockDb;

	public function __construct()
	{
		$this->_itemDb = new Items_Model_DbTable_Item();
		$this->_stockDb = new Items_Model_DbTable_Itemstock();
	}

	public function prepareCreateData(array $data): array
	{
		$item = $this->findItem($data);

		$data['itemid'] = (int)$item['id'];

		unset($data['sku']);

		if(empty($data['ledgerdate'])) {
			$data['ledgerdate'] = date('Y-m-d H:i:s');
		}

		$this->validate($data);

		return $data;
	}

	/**
	 * Transfers the quantity of $data from its warehouse to $targetWarehouseId: an outflow at the source and an inflow at
	 * the target, both with reason transfer and referring to each other. Returns the ids of both entries.
	 */
	public function transfer(array $data, int $targetWarehouseId): array
	{
		$source = $this->prepareCreateData(array_replace($data, ['type' => 'outflow', 'reason' => 'transfer', 'referencemodule' => 'items', 'referencetype' => 'ledger', 'referenceid' => 0]));
		// The target is one of the tenant's warehouses; a foreign or unknown one is refused like a missing one, as the form offers neither.
		if($targetWarehouseId <= 0 || !(new Application_Model_DbTable_Warehouse())->setClientId($this->_itemDb->getClientId())->getById($targetWarehouseId)) throw new Items_Service_StockError('ITEMS_LEDGER_TRANSFER_TARGET_REQUIRED');
		if($targetWarehouseId === (int)$source['warehouseid']) throw new Items_Service_StockError('ITEMS_LEDGER_TRANSFER_SAME_WAREHOUSE');
		$target = $this->prepareCreateData(array_replace($source, ['type' => 'inflow', 'warehouseid' => $targetWarehouseId]));

		$ledgerDb = new Items_Model_DbTable_Ledger();
		$sourceId = $ledgerDb->create($source);
		$targetId = $ledgerDb->create(array_replace($target, ['referenceid' => $sourceId]));
		$ledgerDb->updateById($sourceId, ['referenceid' => $targetId]);
		foreach([$sourceId, $targetId] as $id) {
			$row = $ledgerDb->getById($id);
			if(!$row) throw new Exception('MESSAGES_LEDGER_NOT_FOUND');
			$this->apply($row);
		}

		return [$sourceId, $targetId];
	}

	public function apply(array $ledger): void
	{
		$this->change($ledger, $this->getSignedQuantity($ledger), $ledger);
	}

	// Takes a booking back; $context is the booking that causes it (an edit) if not the booking itself (a deletion).
	public function revert(array $ledger, ?array $context = null): void
	{
		$this->assertCounted($ledger);
		$this->change($ledger, -$this->getSignedQuantity($ledger), $context ?? $ledger);
	}

	// An edited booking: one change of its stock while item and warehouse stay, else taken back from the old and booked to the new.
	public function replace(array $old, array $new): void
	{
		if((int)$old['itemid'] !== (int)$new['itemid'] || (int)$old['warehouseid'] !== (int)$new['warehouseid']) {
			$this->revert($old, $new);
			$this->apply($new);
			return;
		}
		// Saving a booking unchanged in its stock (a comment, a date) changes no stock, also for an old booking.
		$delta = $this->getSignedQuantity($new) - $this->getSignedQuantity($old);
		if(round($delta, 4) == 0) return;
		$this->assertCounted($old);
		$this->change($new, $delta, $new);
	}

	// Refuses taking $ledger back when that would leave too little stock (see check()).
	public function assertRevertable(array $ledger): void
	{
		$this->assertCounted($ledger);
		$this->check($ledger, -$this->getSignedQuantity($ledger), $ledger);
	}

	protected function change(array $ledger, float $delta, array $context): void
	{
		$this->check($ledger, $delta, $context);
		$this->_stockDb->changeQuantity((int)$ledger['itemid'], (int)$ledger['warehouseid'], $delta);
	}

	/**
	 * Whether a booking predates the stock of its tenant and so never changed it (VM-33). The stock is kept in itemstock
	 * since 1.1.5: update-1.1.4-1.1.5.sql created the table empty, so bookings made before it never entered it, and nothing
	 * marks them. Every booking since writes its stock row in the same request, at or after its own creation time. The first
	 * stock row of the tenant, less UNCOUNTED_MARGIN_S, is therefore the boundary: a booking created before it is old, as is
	 * every booking of a tenant without stock rows and one without a creation time. Taking such a booking back would
	 * subtract stock never booked. Both times come from PHP date(), so they compare as strings.
	 */
	public function isUncounted(array $ledger): bool
	{
		$start = $this->_stockDb->getAdapter()->fetchOne('SELECT DATE_SUB(MIN(created), INTERVAL '.self::UNCOUNTED_MARGIN_S.' SECOND) FROM itemstock WHERE clientid = ?', [$this->_itemDb->getClientId()]);
		return !$start || empty($ledger['created']) || (string)$ledger['created'] < (string)$start;
	}

	// An old booking is neither deleted nor changed in its stock; a commented correction books the difference instead.
	public function assertCounted(array $ledger): void
	{
		if($this->isUncounted($ledger)) throw new Items_Service_StockError('MESSAGES_LEDGER_UNCOUNTED');
	}

	/**
	 * Stock never goes below zero, except by a correction with a comment of a user who may edit the stock ledger. The stock
	 * row of item and warehouse is locked before it is read, so bookings of the same stock check one after another; the
	 * lock lasts until the transaction of the booking ends.
	 */
	protected function check(array $ledger, float $delta, array $context): void
	{
		if($delta >= 0) return;
		$itemId = (int)$ledger['itemid'];
		$warehouseId = (int)$ledger['warehouseid'];
		$available = $this->_stockDb->lockPlanningScope($itemId, $warehouseId);
		if(round($available + $delta, 4) >= 0) return;

		$correction = ($context['reason'] ?? '') === 'correction';
		$permitted = (new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission('items', 'ledger', 'edit');
		$commented = trim((string)($context['comment'] ?? '')) !== '';
		if($correction && $permitted && $commented) return;

		$item = $this->_itemDb->getById($itemId);
		$warehouse = (new Application_Model_DbTable_Warehouse())->setClientId($this->_itemDb->getClientId())->getById($warehouseId);
		// Delivering a reservation may overbook the reservation, never the stock: the text says what makes the way free.
		$delivery = ($context['referencemodule'] ?? '') === 'items' && ($context['referencetype'] ?? '') === 'stockplanning';
		throw new Items_Service_StockError($delivery ? 'ITEMS_STOCK_INSUFFICIENT_DELIVERY' : ($correction && $permitted ? 'ITEMS_STOCK_INSUFFICIENT_COMMENT' : 'ITEMS_STOCK_INSUFFICIENT'), [
			(string)($item['sku'] ?? $itemId),
			(string)($warehouse['title'] ?? $warehouseId),
			max(0.0, $available),
			round(-$delta - max(0.0, $available), 4),
		]);
	}

	protected function findItem(array $data): array
	{
		if(!empty($data['sku'])) {
			$item = $this->_itemDb->getItemBySKU(
				$data['sku']
			);

			if($item) {
				return $item;
			}
		}

		if(!empty($data['itemid'])) {
			$item = $this->_itemDb->getById(
				(int)$data['itemid']
			);

			if($item) {
				return $item;
			}
		}

		throw new Exception('MESSAGES_ITEM_NOT_FOUND');
	}

	public function resolveItem(array $data): int
	{
		$item = $this->findItem($data);

		return (int)$item['id'];
	}

	protected function validate(array $data): void
	{
		if(
			empty($data['type'])
			|| !in_array(
				$data['type'],
				['inflow', 'outflow'],
				true
			)
		) {
			throw new Exception(
				'MESSAGES_INVALID_LEDGER_TYPE'
			);
		}

		if(
			empty($data['quantity'])
			|| (float)$data['quantity'] <= 0
		) {
			throw new Exception(
				'MESSAGES_INVALID_LEDGER_QUANTITY'
			);
		}

		if(empty($data['warehouseid'])) {
			throw new Exception(
				'MESSAGES_WAREHOUSE_REQUIRED'
			);
		}
		$warehouse = (new Application_Model_DbTable_Warehouse())->setClientId($this->_itemDb->getClientId())->getById((int)$data['warehouseid']);
		if (!$warehouse) throw new Exception('MESSAGES_WAREHOUSE_REQUIRED');

		if(empty($data['reason'])) {
			throw new Exception(
				'MESSAGES_LEDGER_REASON_REQUIRED'
			);
		}
	}

	protected function getSignedQuantity(array $ledger): float
	{
		$quantity = (float)$ledger['quantity'];

		return $ledger['type'] === 'outflow'
			? -$quantity
			: $quantity;
	}
}
