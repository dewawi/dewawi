<?php

class Items_Service_StockPlanning
{
	protected Items_Model_DbTable_Stockplanning $_planningDb;
	protected Items_Model_DbTable_Itemstock $_stockDb;
	protected bool $_readOnly = false;

	// Pages of other modules pass the owner of the items module, which holds the stock of a child tenant's items.
	// Such an instance only reads availability: postings and other changes keep the tenant of the request.
	public function __construct(?int $clientId = null)
	{
		$this->_planningDb = new Items_Model_DbTable_Stockplanning();
		$this->_stockDb = new Items_Model_DbTable_Itemstock();
		if($clientId !== null) {
			$this->_planningDb->setClientId($clientId);
			$this->_stockDb->setClientId($clientId);
			$this->_readOnly = true;
		}
	}

	protected function requireWritable(): void
	{
		if($this->_readOnly) throw new LogicException('Stock planning for a given tenant is read-only');
	}

	public function validate(array $data, int $excludeId = 0, bool $checkAvailability = true): array
	{
		$this->requireWritable();
		$type = (string)($data['type'] ?? '');
		$status = (string)($data['status'] ?? 'draft');
		$itemId = (int)($data['itemid'] ?? 0);
		$warehouseId = (int)($data['warehouseid'] ?? 0);
		$quantity = round((float)($data['quantity'] ?? 0), 4);
		$fulfilled = round((float)($data['fulfilled'] ?? 0), 4);

		if(!in_array($type, ['incoming', 'reservation'], true)) {
			throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_TYPE');
		}
		if(!in_array($status, ['draft', 'planned', 'completed', 'cancelled', 'released'], true)) {
			throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_STATUS');
		}
		if($quantity < 0 || $fulfilled < 0 || $fulfilled > $quantity) {
			throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_QUANTITY');
		}
		if($status === 'completed' && $fulfilled < $quantity) {
			throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_STATUS');
		}

		if($itemId > 0) {
			$item = (new Items_Model_DbTable_Item())->getById($itemId);
			if(!$item) throw new InvalidArgumentException('MESSAGES_ITEM_NOT_FOUND');
		}
		if($warehouseId > 0) {
			$warehouse = (new Application_Model_DbTable_Warehouse())
				->setClientId($this->_planningDb->getClientId())
				->getById($warehouseId);
			if(!$warehouse) throw new InvalidArgumentException('MESSAGES_WAREHOUSE_REQUIRED');
		}

		$this->validateContact((int)($data['contactid'] ?? 0));
		$this->validateReference($data, $itemId);
		$this->validateLinkedPlanning($data, $excludeId);

		if($status !== 'planned') return $data;
		if($itemId <= 0) throw new InvalidArgumentException('MESSAGES_ITEM_NOT_FOUND');
		if($warehouseId <= 0) throw new InvalidArgumentException('MESSAGES_WAREHOUSE_REQUIRED');
		if($quantity <= 0) throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_QUANTITY');
		if(empty($data['planningdate'])) throw new InvalidArgumentException('ITEMS_PLANNING_DATE_REQUIRED');

		$this->validateDate((string)$data['planningdate']);
		$this->validateDuplicate($data, $excludeId);

		if($type === 'reservation' && $checkAvailability) {
			$availability = $this->getAvailability(
				$itemId,
				$warehouseId,
				(string)$data['planningdate'],
				$quantity - $fulfilled,
				$excludeId
			);

			if($availability['shortage'] > 0 && empty($data['allowoverbooking'])) {
				throw new RuntimeException(
					'ITEMS_PLANNING_SHORTAGE:' . number_format($availability['shortage'], 4, '.', '')
				);
			}
		}

		return $data;
	}

	public function getAvailability(
		int $itemId,
		int $warehouseId,
		?string $date = null,
		float $requestedQuantity = 0,
		int $excludeId = 0
	): array {
		$targetDate = $date ?: date('Y-m-d');
		$this->validateDate($targetDate);
		$stock = $this->_stockDb->getByItemWarehouse($itemId, $warehouseId);
		$events = $this->_planningDb->getOpenEvents($itemId, $warehouseId, $excludeId);

		$result = $this->calculateAvailability(
			(float)$stock['quantity'],
			$events,
			$targetDate,
			$requestedQuantity
		);
		$result['reserved'] = (float)$stock['reserved'];
		$result['incoming'] = (float)$stock['incoming'];
		$result['currentAvailable'] = $result['physical'] - $result['reserved'];

		return $result;
	}

	// Public availability for the shop feed and product pages: only a status and the date of a confirmed receipt, never
	// quantities, warehouses or documents. An item blocked for sale is out of stock; an item without stock management has
	// none. Otherwise the calculation of getAvailability for one piece over all warehouses: available today, from the
	// date of a confirmed receipt (backorder), or not at all. Loaded in fixed queries per 1000 items.
	public function publicAvailability(array $itemIds): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn(int $id): bool => $id > 0)));
		$db = $this->_stockDb->getAdapter();
		$clientId = (int)$this->_stockDb->getClientId();
		$today = date('Y-m-d');
		$result = [];
		foreach(array_chunk($ids, 1000) as $chunk) {
			$items = $db->fetchAll($db->select()->from('item', ['id', 'inventory', 'salesenabled'])->where('id IN (?)', $chunk)->where('clientid = ?', $clientId)->where('deleted = ?', 0));
			$stock = $db->fetchPairs($db->select()->from('itemstock', ['itemid', 'quantity' => new Zend_Db_Expr('SUM(quantity)')])->where('itemid IN (?)', $chunk)->where('clientid = ?', $clientId)->where('deleted = ?', 0)->group('itemid'));
			$events = [];
			foreach($db->fetchAll($db->select()->from('stockplanning', ['itemid', 'id', 'type', 'planningdate', 'dateconfirmed', 'quantity', 'fulfilled', 'remaining' => new Zend_Db_Expr('quantity - fulfilled')])
				->where('itemid IN (?)', $chunk)->where('clientid = ?', $clientId)->where('status = ?', 'planned')->where('quantity > fulfilled')->where('deleted = ?', 0)) as $event) {
				$events[(int)$event['itemid']][] = $event;
			}
			foreach($items as $item) {
				$id = (int)$item['id'];
				if(Items_Model_Entity_Item::tradeBlocked($item, 'sales')) {
					$result[$id] = ['status' => 'out_of_stock', 'date' => null];
					continue;
				}
				if((int)$item['inventory'] < 1) continue;
				$date = $this->calculateAvailability((float)($stock[$id] ?? 0), $events[$id] ?? [], $today, 1)['earliestDate'];
				$result[$id] = $date === null ? ['status' => 'out_of_stock', 'date' => null] : ($date === $today ? ['status' => 'in_stock', 'date' => null] : ['status' => 'backorder', 'date' => $date]);
			}
		}
		return $result;
	}

	public function calculateAvailability(
		float $physical,
		array $events,
		string $targetDate,
		float $requestedQuantity = 0
	): array {
		$this->validateDate($targetDate);
		$today = date('Y-m-d');
		$timeline = [[
			'date' => $today,
			'type' => 'stock',
			'quantity' => $physical,
			'forecast' => $physical,
		]];
		$available = $physical;
		$futureReservations = 0.0;
		$openIncoming = 0.0;
		$grouped = [];

		foreach($events as $event) {
			$type = (string)$event['type'];
			$remaining = max(0, (float)($event['remaining'] ?? ((float)$event['quantity'] - (float)$event['fulfilled'])));
			if($remaining <= 0) continue;

			$date = (string)($event['planningdate'] ?? '');
			if($type === 'incoming') {
				$openIncoming += $remaining;
				if(empty($event['dateconfirmed']) || $date === '') continue;
			} elseif($type === 'reservation') {
				$futureReservations += $remaining;
				if($date === '') $date = $today;
			} else {
				continue;
			}

			$effectiveDate = $date < $today ? $today : $date;
			$grouped[$effectiveDate][] = [
				'id' => (int)($event['id'] ?? 0),
				'type' => $type,
				'quantity' => $remaining,
			];
		}

		ksort($grouped);
		$earliestDate = null;
		foreach($grouped as $eventDate => $dateEvents) {
			usort($dateEvents, static function(array $left, array $right): int {
				return ($left['type'] === 'incoming' ? 0 : 1) <=> ($right['type'] === 'incoming' ? 0 : 1)
					?: $left['id'] <=> $right['id'];
			});

			foreach($dateEvents as $event) {
				$signed = $event['type'] === 'incoming' ? $event['quantity'] : -$event['quantity'];
				$available += $signed;
				$timeline[] = [
					'date' => $eventDate,
					'type' => $event['type'],
					'quantity' => $signed,
					'forecast' => $available,
					'id' => $event['id'],
				];
			}

			if($earliestDate === null && $requestedQuantity > 0 && $available >= $requestedQuantity) {
				$earliestDate = $eventDate;
			}
		}

		if($requestedQuantity > 0) {
			$todayAvailable = $physical;
			foreach($timeline as $row) {
				if($row['date'] === $today && $row['type'] !== 'stock') $todayAvailable = $row['forecast'];
			}
			if($todayAvailable >= $requestedQuantity) $earliestDate = $today;
		}

		$targetProjected = $physical;
		$targetAvailable = $physical;
		foreach($timeline as $row) {
			if($row['type'] === 'stock' || $row['date'] > $targetDate) continue;
			if($row['type'] === 'incoming') $targetProjected += (float)$row['quantity'];
			$targetAvailable = (float)$row['forecast'];
		}

		return [
			'physical' => $physical,
			'openIncoming' => $openIncoming,
			'futureReservations' => $futureReservations,
			'projectedStock' => $targetProjected,
			'available' => $targetAvailable,
			'shortage' => (float)max(0, $requestedQuantity - $targetAvailable),
			'earliestDate' => $earliestDate,
			'timeline' => $timeline,
		];
	}

	public function fulfill(int $id, float $quantity, ?string $ledgerDate = null, ?string $expectedType = null): int
	{
		$this->requireWritable();
		$quantity = round($quantity, 4);
		if($quantity <= 0) throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_QUANTITY');
		$db = $this->_planningDb;
		$adapter = $db->getAdapter();
		$adapter->beginTransaction();

		try {
			$row = $db->getByIdForUpdate($id);
			if(!$row || $row['status'] !== 'planned') throw new RuntimeException('ITEMS_PLANNING_NOT_OPEN');
			if($expectedType !== null && $row['type'] !== $expectedType) throw new RuntimeException('ITEMS_PLANNING_INVALID_OPERATION');
			$remaining = round((float)$row['quantity'] - (float)$row['fulfilled'], 4);
			if($quantity > $remaining) throw new InvalidArgumentException('ITEMS_PLANNING_QUANTITY_EXCEEDS_REMAINING');

			$ledgerData = [
				'itemid' => (int)$row['itemid'],
				'warehouseid' => (int)$row['warehouseid'],
				'type' => $row['type'] === 'incoming' ? 'inflow' : 'outflow',
				'reason' => $row['type'] === 'incoming' ? 'receipt' : 'delivery',
				'quantity' => $quantity,
				'ledgerdate' => $ledgerDate ?: date('Y-m-d H:i:s'),
				'referencemodule' => 'items',
				'referencetype' => 'stockplanning',
				'referenceid' => $id,
				'referencepositionid' => null,
				'comment' => (string)($row['comment'] ?? ''),
			];
			$stock = new Items_Service_Stock();
			$ledgerData = $stock->prepareCreateData($ledgerData);
			$ledgerDb = new Items_Model_DbTable_Ledger();
			$ledgerId = $ledgerDb->create($ledgerData);
			$ledger = $ledgerDb->getById($ledgerId);
			if(!$ledger) throw new RuntimeException('MESSAGES_LEDGER_NOT_FOUND');
			$stock->apply($ledger);

			$fulfilled = round((float)$row['fulfilled'] + $quantity, 4);
			$db->updateById($id, [
				'fulfilled' => $fulfilled,
				'status' => $fulfilled >= (float)$row['quantity'] ? 'completed' : 'planned',
			]);
			$this->sync((int)$row['itemid'], (int)$row['warehouseid']);
			$adapter->commit();
			return $ledgerId;
		} catch(Throwable $exception) {
			$adapter->rollBack();
			throw $exception;
		}
	}

	public function revertFulfillment(array $ledger): void
	{
		$this->requireWritable();
		if(($ledger['referencemodule'] ?? '') !== 'items' || ($ledger['referencetype'] ?? '') !== 'stockplanning') return;
		$id = (int)($ledger['referenceid'] ?? 0);
		if($id <= 0) return;

		$row = $this->_planningDb->getByIdForUpdate($id);
		if(!$row) return;
		$fulfilled = max(0, (float)$row['fulfilled'] - (float)$ledger['quantity']);
		$status = $row['status'] === 'completed' ? 'planned' : $row['status'];
		$this->_planningDb->updateById($id, ['fulfilled' => $fulfilled, 'status' => $status]);
		$this->sync((int)$row['itemid'], (int)$row['warehouseid']);
	}

	public function sync(int $itemId, int $warehouseId): void
	{
		$this->requireWritable();
		if($itemId > 0 && $warehouseId > 0) $this->_stockDb->syncPlanningTotals($itemId, $warehouseId);
	}

	public function lockScope(int $itemId, int $warehouseId): void
	{
		$this->requireWritable();
		if($itemId > 0 && $warehouseId > 0) $this->_stockDb->lockPlanningScope($itemId, $warehouseId);
	}

	protected function validateDate(string $date): void
	{
		$value = DateTime::createFromFormat('!Y-m-d', $date);
		$errors = DateTime::getLastErrors();
		if(!$value || ($errors && ($errors['warning_count'] || $errors['error_count'])) || $value->format('Y-m-d') !== $date) {
			throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_DATE');
		}
	}

	protected function validateContact(int $contactId): void
	{
		if($contactId <= 0) return;
		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		if(!$permission->hasActionPermission('contacts', 'contact', 'view')) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
		$client = Zend_Registry::get('Client');
		$contactClientId = (int)($client['modules']['contacts'] ?? $client['id']);
		$contact = (new Contacts_Model_DbTable_Contact())->setClientId($contactClientId)->getById($contactId);
		if(!$contact) throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_CONTACT');
	}

	public const REFERENCE_LIMIT = 20;

	/**
	 * Stock planning of documents for other pages (one source with the item's availability tab). $refs: "module:type" =>
	 * [document id => number] for 'sales:salesorder' and 'purchases:purchaseorder', ids the caller already resolved with
	 * view permission. Reads in the tenant this service was built for (the owner of items); null without the permission
	 * to view stock planning or without a reference. Returns:
	 * - entries: draft, planned and completed entries of the references, open before completed, by date, at most
	 *   REFERENCE_LIMIT; total counts all. A planned reservation with a remaining quantity carries its availability.
	 * - stock: per item and warehouse of the entries the stock as on the item page (physical, reserved, free), the open
	 *   receipts split into planned (date not confirmed) and confirmed, the quantity already received of partly received
	 *   ones, and for the remaining quantity of the documents' planned reservations the shortage and earliest date.
	 *   physical, reserved and free are left out without the permission to view items or stock.
	 *   Only receipts with a confirmed date count towards the earliest date. Quantities in the item's unit.
	 * - unplanned: the references without any entry ("module:type" => [id => number]).
	 */
	public function forReferences(array $refs, string $today): ?array
	{
		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		if(!$permission->hasActionPermission('items', 'stockplanning', 'view')) return null;
		$this->validateDate($today);
		$refs = array_map(static fn($numbers) => array_filter((array)$numbers, static fn($id) => (int)$id > 0, ARRAY_FILTER_USE_KEY),
			array_intersect_key($refs, ['sales:salesorder' => true, 'purchases:purchaseorder' => true]));
		// Documents the user may not view stay out even if a caller passes them.
		$refs = array_filter($refs, static function($numbers, $key) use ($permission) {
			[$module, $type] = explode(':', $key);
			return $numbers && $permission->hasActionPermission($module, $type, 'view');
		}, ARRAY_FILTER_USE_BOTH);
		if(!$refs) return null;

		$db = $this->_planningDb->getAdapter();
		$conditions = [];
		foreach($refs as $key => $numbers) {
			[$module, $type] = explode(':', $key);
			$conditions[] = $db->quoteInto('(s.referencemodule = ' . $db->quote($module) . ' AND s.referencetype = ' . $db->quote($type) . ' AND s.referenceid IN (?))', array_map('intval', array_keys($numbers)));
		}
		$owner = $this->_planningDb->getClientId();
		// Only entries of an item of the owner tenant; the warehouse of the same tenant, if any.
		$select = $db->select()->from(['s' => 'stockplanning'], ['id', 'type', 'status', 'itemid', 'warehouseid', 'quantity', 'fulfilled', 'planningdate', 'dateconfirmed',
				'referencemodule', 'referencetype', 'referenceid', 'referencepositionid'])
			->join(['i' => 'item'], 'i.id = s.itemid AND i.clientid = s.clientid AND i.deleted = 0', ['sku', 'itemtitle' => 'title'])
			->joinLeft(['w' => 'warehouse'], 'w.id = s.warehouseid AND w.clientid = s.clientid', ['warehouse' => 'title'])
			->where('s.clientid = ?', $owner)->where('s.deleted = 0')->where('s.status IN (?)', ['draft', 'planned', 'completed'])->where('(' . implode(' OR ', $conditions) . ')');

		$planned = [];
		foreach($db->fetchAll((clone $select)->reset(Zend_Db_Select::COLUMNS)->reset(Zend_Db_Select::ORDER)->columns(['s.referencemodule', 's.referencetype', 's.referenceid'])->distinct()) as $row) {
			$planned[$row['referencemodule'] . ':' . $row['referencetype']][(int)$row['referenceid']] = true;
		}
		$unplanned = [];
		foreach($refs as $key => $numbers) if($missing = array_diff_key($numbers, $planned[$key] ?? [])) $unplanned[$key] = $missing;
		$total = (int)$db->fetchOne((clone $select)->reset(Zend_Db_Select::COLUMNS)->columns(['total' => new Zend_Db_Expr('COUNT(*)')]));
		if(!$total) return ['total' => 0, 'entries' => [], 'stock' => [], 'unplanned' => $unplanned];

		$rows = $db->fetchAll($select->order(new Zend_Db_Expr("s.status = 'completed'"))->order(new Zend_Db_Expr('s.planningdate IS NULL'))->order('s.planningdate ASC')->order('s.id ASC')->limit(self::REFERENCE_LIMIT));
		$entries = $stock = [];
		foreach($rows as $row) {
			$key = $row['referencemodule'] . ':' . $row['referencetype'];
			foreach(['id', 'itemid', 'warehouseid', 'referenceid', 'referencepositionid'] as $field) $row[$field] = (int)$row[$field];
			foreach(['quantity', 'fulfilled'] as $field) $row[$field] = (float)$row[$field];
			$row['warehouse'] = (string)$row['warehouse'];
			$remaining = max(0.0, round($row['quantity'] - $row['fulfilled'], 4));
			$row += ['number' => (int)($refs[$key][$row['referenceid']] ?? 0), 'remaining' => $remaining,
				'partial' => $row['fulfilled'] > 0 && $remaining > 0, 'availability' => null];
			$date = (string)($row['planningdate'] ?? '');
			$date = $date !== '' && $date > $today ? $date : $today;
			if($row['status'] === 'planned' && $remaining > 0 && $row['type'] === 'reservation' && $row['warehouse'] !== '') {
				$availability = $this->getAvailability($row['itemid'], $row['warehouseid'], $date, $remaining, $row['id']);
				$row['availability'] = ['shortage' => (float)$availability['shortage'], 'earliestDate' => $availability['earliestDate']];
			}
			if($row['warehouse'] !== '') {
				$pair = $row['itemid'] . ':' . $row['warehouseid'];
				$stock[$pair] ??= ['itemid' => $row['itemid'], 'warehouseid' => $row['warehouseid'], 'sku' => $row['sku'], 'itemtitle' => $row['itemtitle'],
					'warehouse' => $row['warehouse'], 'reservations' => [], 'requested' => 0.0, 'date' => $today];
				if($row['availability'] !== null) {
					$stock[$pair]['reservations'][$row['id']] = true;
					$stock[$pair]['requested'] += $remaining;
					$stock[$pair]['date'] = max($stock[$pair]['date'], $date);
				}
			}
			$entries[] = $row;
		}

		$showStock = $permission->hasActionPermission('items', 'item', 'view') || $permission->hasActionPermission('items', 'stock', 'view');
		foreach($stock as &$values) {
			$current = $this->_stockDb->getByItemWarehouse($values['itemid'], $values['warehouseid']);
			$events = $this->_planningDb->getOpenEvents($values['itemid'], $values['warehouseid']);
			$values += ['physical' => (float)$current['quantity'], 'reserved' => (float)$current['reserved'], 'free' => (float)$current['quantity'] - (float)$current['reserved'],
				'incoming_planned' => 0.0, 'incoming_confirmed' => 0.0, 'incoming_partial' => 0.0, 'shortage' => 0.0, 'earliestDate' => null];
			foreach($events as $event) {
				if($event['type'] !== 'incoming') continue;
				$values[empty($event['dateconfirmed']) ? 'incoming_planned' : 'incoming_confirmed'] += (float)$event['remaining'];
				$values['incoming_partial'] += (float)$event['fulfilled'];
			}
			// The documents' own reservations are what is asked for, so they do not count against it.
			if($values['requested'] > 0) {
				$others = array_filter($events, static fn(array $event) => !isset($values['reservations'][(int)$event['id']]));
				$availability = $this->calculateAvailability($values['physical'], $others, $values['date'], $values['requested']);
				$values['shortage'] = (float)$availability['shortage'];
				$values['earliestDate'] = $availability['earliestDate'];
			}
			unset($values['reservations']);
			if(!$showStock) unset($values['physical'], $values['reserved'], $values['free']);
		}
		unset($values);

		return ['total' => $total, 'entries' => $entries, 'stock' => array_values($stock), 'unplanned' => $unplanned];
	}

	// Numbers of the referenced orders the user may view: "module:type:id" => number (0 for an order without number yet).
	public function referenceNumbers(array $rows): array
	{
		$fields = ['sales:salesorder' => 'salesorderid', 'purchases:purchaseorder' => 'purchaseorderid'];
		$ids = [];
		foreach($rows as $row) {
			$key = $row['referencemodule'] . ':' . $row['referencetype'];
			if(isset($fields[$key]) && (int)$row['referenceid'] > 0) $ids[$key][(int)$row['referenceid']] = true;
		}

		$numbers = [];
		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		$client = Zend_Registry::get('Client');
		$db = Zend_Db_Table::getDefaultAdapter();
		foreach($ids as $key => $list) {
			[$module, $type] = explode(':', $key);
			if(!$permission->hasActionPermission($module, $type, 'view')) continue;
			$select = $db->select()->from($type, ['id', $fields[$key]])->where('id IN (?)', array_keys($list))
				->where('clientid = ?', (int)($client['modules'][$module] ?? $client['id']))->where('deleted = 0');
			foreach($db->fetchPairs($select) as $id => $number) $numbers[$key . ':' . $id] = (int)$number;
		}

		return $numbers;
	}

	protected function validateReference(array $data, int $itemId): void
	{
		$module = trim((string)($data['referencemodule'] ?? ''));
		$type = trim((string)($data['referencetype'] ?? ''));
		$referenceId = (int)($data['referenceid'] ?? 0);
		$positionId = (int)($data['referencepositionid'] ?? 0);
		if($module === '' && $type === '' && $referenceId === 0 && $positionId === 0) return;

		$allowed = [
			'purchases:purchaseorder' => ['Purchases_Model_DbTable_Purchaseorder', 'Purchases_Model_DbTable_Purchaseorderpos'],
			'sales:salesorder' => ['Sales_Model_DbTable_Salesorder', 'Sales_Model_DbTable_Salesorderpos'],
		];
		$key = $module . ':' . $type;
		if(!isset($allowed[$key]) || $referenceId <= 0) throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_REFERENCE');
		$expectedReference = ($data['type'] ?? '') === 'incoming' ? 'purchases:purchaseorder' : 'sales:salesorder';
		if($key !== $expectedReference) throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_REFERENCE');

		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		if(!$permission->hasActionPermission($module, $type, 'view')) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
		$client = Zend_Registry::get('Client');
		$clientId = (int)($client['modules'][$module] ?? $client['id']);
		[$documentClass, $positionClass] = $allowed[$key];
		$document = (new $documentClass())->setClientId($clientId)->getById($referenceId);
		if(!$document) throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_REFERENCE');

		if($positionId > 0) {
			$position = (new $positionClass())->setClientId($clientId)->getById($positionId);
			if(!$position || (int)$position['parentid'] !== $referenceId || ($itemId > 0 && (int)$position['itemid'] !== $itemId)) {
				throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_REFERENCE_POSITION');
			}
			$item = $itemId > 0 ? (new Items_Model_DbTable_Item())->getById($itemId) : null;
			if($item && !empty($position['uom']) && !empty($item['uomid'])) {
				$uom = (new Application_Model_DbTable_Uom())
					->setClientId($this->_planningDb->getClientId())
					->getById((int)$item['uomid']);
				if($uom && trim((string)$position['uom']) !== trim((string)$uom['title'])) {
					throw new InvalidArgumentException('ITEMS_PLANNING_UOM_MISMATCH');
				}
			}
		}
	}

	protected function validateLinkedPlanning(array $data, int $excludeId): void
	{
		$linkId = (int)($data['linkedplanningid'] ?? 0);
		if($linkId <= 0) return;
		if(($data['type'] ?? '') !== 'reservation') throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_LINK');
		$link = $this->_planningDb->getById($linkId);
		if(!$link || $linkId === $excludeId || $link['type'] !== 'incoming'
			|| (int)$link['itemid'] !== (int)($data['itemid'] ?? 0)
			|| (int)$link['warehouseid'] !== (int)($data['warehouseid'] ?? 0)) {
			throw new InvalidArgumentException('ITEMS_PLANNING_INVALID_LINK');
		}
	}

	protected function validateDuplicate(array $data, int $excludeId): void
	{
		$positionId = (int)($data['referencepositionid'] ?? 0);
		$external = trim((string)($data['externalnumber'] ?? ''));
		if($positionId <= 0 && $external === '') return;

		$select = $this->_planningDb->select()
			->from('stockplanning', ['id'])
			->where('type = ?', (string)$data['type'])
			->where('itemid = ?', (int)$data['itemid'])
			->where('warehouseid = ?', (int)$data['warehouseid'])
			->where('clientid = ?', $this->_planningDb->getClientId())
			->where('status IN (?)', ['draft', 'planned'])
			->where('deleted = ?', 0)
			->limit(1);
		if($positionId > 0) {
			$select->where('referencemodule = ?', (string)$data['referencemodule'])
				->where('referencetype = ?', (string)$data['referencetype'])
				->where('referenceid = ?', (int)$data['referenceid'])
				->where('referencepositionid = ?', $positionId);
		} else {
			$select->where('externalnumber = ?', $external);
		}
		if($excludeId > 0) $select->where('id != ?', $excludeId);
		if($this->_planningDb->fetchRow($select)) throw new RuntimeException('ITEMS_PLANNING_DUPLICATE');
	}
}
