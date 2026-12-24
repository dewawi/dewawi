<?php

class Items_Service_Stock
{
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
		if($targetWarehouseId <= 0) throw new Items_Service_StockError('ITEMS_LEDGER_TRANSFER_TARGET_REQUIRED');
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
		$quantity = $this->getSignedQuantity($ledger);

		$this->_stockDb->changeQuantity(
			(int)$ledger['itemid'],
			(int)$ledger['warehouseid'],
			$quantity
		);
	}

	public function revert(array $ledger): void
	{
		$quantity = -$this->getSignedQuantity($ledger);

		$this->_stockDb->changeQuantity(
			(int)$ledger['itemid'],
			(int)$ledger['warehouseid'],
			$quantity
		);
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
