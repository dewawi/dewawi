<?php

class Items_LedgerController extends DEEC_Controller_Action
{
	// Item (also by its SKU), warehouse, kind, quantity and reason: what a booking moves and why.
	private const BOOKING_FIELDS = ['itemid', 'sku', 'warehouseid', 'type', 'quantity', 'reason'];

	protected function buildIndexView(): void
	{
		$query = new Items_Model_MovementQuery();

		$this->buildListView([
			'viewKey' => 'ledgers',
			'list' => 'Items_Model_List_Movements',
			'toolbar' => 'Items_Form_ToolbarMovements',
			'items' => [$query, 'fetch'],
			'exportable' => true,
			'selectable' => false,
		]);
	}

	protected function getCreateData(): array
	{
		$warehouseDb = new Application_Model_DbTable_Warehouse();
		$warehouse = $warehouseDb->getDefault();

		$data = [
			'itemid' => 0,
			'type' => 'inflow',
			'reason' => 'correction',
			'quantity' => 0,
			'warehouseid' => $warehouse ? (int)$warehouse['id'] : 0,
			'ledgerdate' => date('Y-m-d H:i:s'),
		];

		$itemId = (int)$this->_getParam('itemid', 0);

		if($itemId > 0 && (new Items_Model_DbTable_Item())->getById($itemId)) {
			$data['itemid'] = $itemId;
		}

		$type = (string)$this->_getParam('type', '');
		if(in_array($type, ['inflow', 'outflow'], true)) $data['type'] = $type;

		$reasons = ['receipt', 'delivery', 'returncustomer', 'returnsupplier', 'transfer', 'inventory', 'damage', 'loss', 'scrap', 'correction', 'initial'];
		$reason = (string)$this->_getParam('reason', '');
		if(in_array($reason, $reasons, true)) $data['reason'] = $reason;

		$warehouseId = max(0, (int)$this->_getParam('warehouseid', 0));
		if($warehouseId > 0 && $warehouseDb->getById($warehouseId)) $data['warehouseid'] = $warehouseId;

		return $data;
	}

	protected function beforeCreate(array $data): array
	{
		if(
			empty($data['itemid'])
			&& empty($data['sku'])
		) {
			return $data;
		}

		return $this->getStockService()
			->prepareCreateData($data);
	}

	public function addAction()
	{
		$request = $this->getRequest();
		if((string)$this->_getParam('reason', '') === 'inventory' && ($request->isGet() || $request->getPost('stocktake'))) return $this->stocktake();
		$data = $this->getCreateData();

		$formData = $this->getEditForm();
		$form = $formData['form'];
		$form->addElement(['name' => 'targetwarehouseid', 'type' => 'select', 'label' => 'ITEMS_LEDGER_TARGET_WAREHOUSE',
			'options' => ['' => ''] + (array)($form->getElement('warehouseid')['options'] ?? []), 'format' => ['type' => 'int']]);

		$locale = Zend_Registry::get('Zend_Locale');
		$form->setLocale($locale);

		if(!$request->isPost()) {
			$item = !empty($data['itemid'])
				? (new Items_Model_DbTable_Item())->getById((int)$data['itemid'])
				: null;

			$form->setValues(
				DEEC_Display::rowToFormValues(
					$form,
					$data,
					$locale
				)
			);

			$this->view->assign([
				'form' => $form,
				'options' => $formData['options'],
				'positions' => [['itemid' => $item ? (int)$item['id'] : 0, 'sku' => $item ? (string)$item['sku'] : '', 'title' => $item ? (string)$item['title'] : '', 'quantity' => '']],
			]);

			$this->assignMessages();

			return;
		}

		$post = (array)$request->getPost();
		$positions = (array)($post['positions'] ?? []);

		$common = $form->getFilteredValuesPartial([
			'warehouseid' => $post['warehouseid'] ?? null,
			'type' => $post['type'] ?? null,
			'reason' => $post['reason'] ?? null,
			'ledgerdate' => $post['ledgerdate'] ?? null,
			'comment' => $post['comment'] ?? null,
		]);
		$transfer = ($common['reason'] ?? '') === 'transfer';

		$db = $this->getDb();
		$adapter = $db->getAdapter();
		$stock = $this->getStockService();

		try {
			$adapter->beginTransaction();
			if(trim((string)($post['ledgerdate'] ?? '')) !== '' && empty($common['ledgerdate'])) throw new Items_Service_StockError('ITEMS_LEDGER_DATE_INVALID');

			$created = 0;

			foreach($positions as $position) {
				$position = (array)$position;
				$positionValues = $form->getFilteredValuesPartial([
					'itemid' => $position['itemid'] ?? null,
					'sku' => $position['sku'] ?? null,
					'quantity' => $position['quantity'] ?? null,
				]);

				if(
					empty($positionValues['itemid'])
					&& empty($positionValues['sku'])
					&& empty($positionValues['quantity'])
				) {
					continue;
				}

				$ledger = array_merge(
					$common,
					[
						'itemid' => (int)($positionValues['itemid'] ?? 0),
						'sku' => (string)($positionValues['sku'] ?? ''),
						'quantity' => $positionValues['quantity'] ?? null,
					]
				);

				if($transfer) {
					$stock->transfer($ledger, (int)($post['targetwarehouseid'] ?? 0));
					$created++;
					continue;
				}

				$ledger = $stock->prepareCreateData($ledger);

				$id = $db->create($ledger);
				$row = $db->getById($id);

				if(!$row) {
					throw new Exception(
						'MESSAGES_LEDGER_NOT_FOUND'
					);
				}

				$stock->apply($row);

				$created++;
			}

			if($created === 0) {
				throw new Exception(
					'MESSAGES_LEDGER_POSITION_REQUIRED'
				);
			}

			$adapter->commit();
		} catch(Exception $e) {
			$adapter->rollBack();
			if(!$e instanceof Items_Service_StockError) throw $e;

			// Nothing is booked: the form keeps what was entered and says what to change.
			$form->setValues(array_intersect_key($post, array_flip(['warehouseid', 'targetwarehouseid', 'type', 'reason', 'ledgerdate', 'comment'])));
			$this->view->assign([
				'form' => $form,
				'options' => $formData['options'],
				'positions' => array_map(static fn($position): array => [
					'itemid' => (int)($position['itemid'] ?? 0),
					'sku' => (string)($position['sku'] ?? ''),
					'title' => (string)($position['title'] ?? ''),
					'quantity' => (string)($position['quantity'] ?? ''),
				], array_values(array_filter($positions, 'is_array'))) ?: [['itemid' => 0, 'sku' => '', 'title' => '', 'quantity' => '']],
				'messages' => [$this->translateError($e)],
			]);

			return;
		}

		return $this->_helper->redirector->gotoSimple(
			'index',
			'ledger'
		);
	}

	protected function afterCreate(
		int $id,
		array $data
	): void {
		$ledger = $this->getDb()->getById($id);

		if(!$ledger) {
			throw new Exception(
				'MESSAGES_LEDGER_NOT_FOUND'
			);
		}

		$this->getStockService()->apply($ledger);
	}

	protected function prepareEditRow(array $row): array
	{
		if(!empty($row['itemid'])) {
			$itemDb = new Items_Model_DbTable_Item();
			$item = $itemDb->getById((int)$row['itemid']);

			if($item) {
				$row['sku'] = $item['sku'];
			}
		}

		return $row;
	}

	protected function beforeEditSave(
		array $values,
		array $row
	): array {
		return $this->withPublicErrors(function() use ($values, $row): array {
			// The references are kept by the bookings themselves (planning, transfer), never by editing.
			$values = array_diff_key($values, array_flip(['referencemodule', 'referencetype', 'referenceid', 'referencepositionid', 'reversalid']));
			$changed = $this->getChangedBookingFields($values, $row);
			if(in_array('reason', $changed, true) && $values['reason'] === 'transfer') throw new Items_Service_StockError('ITEMS_LEDGER_TRANSFER_ADD_ONLY');

			$planning = ($row['referencemodule'] ?? '') === 'items' && ($row['referencetype'] ?? '') === 'stockplanning';
			$transfer = Items_Model_DbTable_Ledger::counterpartId($row) > 0;
			if($planning || $transfer) {
				$fixed = $transfer ? self::BOOKING_FIELDS : array_diff(self::BOOKING_FIELDS, ['reason']);
				if(array_intersect($changed, $fixed)) throw new Items_Service_StockError($transfer ? 'ITEMS_LEDGER_TRANSFER_IMMUTABLE' : 'ITEMS_PLANNING_LEDGER_IMMUTABLE');

				return array_diff_key($values, array_flip($fixed));
			}

			if (array_intersect(array_keys($values), ['itemid', 'warehouseid', 'sku', 'quantity', 'type'])) $this->getStockService()->prepareCreateData(array_replace($row, $values));
			if(array_key_exists('sku', $values)) {
				$values['itemid'] = $this->getStockService()
					->resolveItem($values);

				unset($values['sku']);
			}

			return $values;
		});
	}

	protected function getChangedBookingFields(array $values, array $row): array
	{
		$changed = [];
		foreach(self::BOOKING_FIELDS as $field) {
			if(!array_key_exists($field, $values)) continue;
			$same = match($field) {
				'itemid', 'warehouseid' => (int)$values[$field] === (int)($row[$field] ?? 0),
				'quantity' => abs((float)$values[$field] - (float)($row[$field] ?? 0)) < 0.00005,
				default => (string)$values[$field] === (string)($row[$field] ?? ''),
			};
			if(!$same) $changed[] = $field;
		}

		return $changed;
	}

	protected function afterEditSave(
		int $id,
		array $values,
		array $oldRow
	): void {
		// Both halves of a transfer keep the same date.
		$counterpart = Items_Model_DbTable_Ledger::counterpartId($oldRow);
		if($counterpart > 0 && array_key_exists('ledgerdate', $values) && ($newRow = $this->getDb()->getById($id))) {
			$this->getDb()->updateById($counterpart, ['ledgerdate' => $newRow['ledgerdate']]);
		}

		$stockFields = [
			'itemid',
			'warehouseid',
			'type',
			'quantity',
		];

		if(!array_intersect(array_keys($values), $stockFields)) {
			return;
		}

		$newRow = $this->getDb()->getById($id);

		if(!$newRow) {
			throw new Exception(
				'MESSAGES_LEDGER_NOT_FOUND'
			);
		}

		$stock = $this->getStockService();
		$this->withPublicErrors(function() use ($stock, $oldRow, $newRow): void {
			$old = $this->isStockBookingComplete($oldRow);
			$new = $this->isStockBookingComplete($newRow);
			if($old && $new) $stock->replace($oldRow, $newRow);
			elseif($old) $stock->revert($oldRow, $newRow);
			elseif($new) $stock->apply($newRow);
		});
	}

	protected function isStockBookingComplete(array $row): bool
	{
		return !empty($row['itemid'])
			&& !empty($row['warehouseid'])
			&& !empty($row['type'])
			&& (float)($row['quantity'] ?? 0) > 0;
	}

	public function copyAction()
	{
		try {
			return parent::copyAction();
		} catch(Items_Service_StockError $error) {
			return $this->_helper->json(['ok' => false, 'message' => $this->translateError($error)]);
		}
	}

	protected function afterCopy(
		int $oldId,
		int $newId,
		array $oldRow,
		array $newRow
	): void {
		if(($oldRow['referencemodule'] ?? '') === 'items' && ($oldRow['referencetype'] ?? '') === 'stockplanning') {
			throw new Items_Service_StockError('ITEMS_PLANNING_LEDGER_COPY_NOT_ALLOWED');
		}
		if(Items_Model_DbTable_Ledger::counterpartId($oldRow) > 0) throw new Items_Service_StockError('ITEMS_LEDGER_TRANSFER_COPY_NOT_ALLOWED');
		if(!$newRow) {
			return;
		}

		$this->getStockService()->apply($newRow);
	}

	// A transfer is deleted as a whole: with each half its other half, each reverted once.
	protected function deleteRows(array $ids): array
	{
		$db = $this->getDb();
		foreach($ids as $id) {
			$row = $db->getById((int)$id);
			if($row && ($counterpart = Items_Model_DbTable_Ledger::counterpartId($row)) > 0) $ids[] = $counterpart;
		}

		return parent::deleteRows(array_values(array_unique($ids)));
	}

	protected function getDeleteBlockReason(array $row): ?string
	{
		$reason = $this->getBookingDeleteBlockReason($row);
		$counterpart = Items_Model_DbTable_Ledger::counterpartId($row);
		if($reason !== null || $counterpart <= 0) return $reason;

		// Once the other half is deleted it no longer counts; until then both halves can only go together.
		$other = $this->getDb()->getById($counterpart);
		return $other ? $this->getBookingDeleteBlockReason($other) : null;
	}

	// Also refused: taking back a receipt the stock no longer holds.
	protected function getBookingDeleteBlockReason(array $row): ?string
	{
		$reason = parent::getDeleteBlockReason($row);
		if($reason !== null || !$this->isStockBookingComplete($row)) return $reason;
		// A key the list shows as it is (global.js): the booking predates the stock and stays (VM-33).
		if($this->getStockService()->isUncounted($row)) return 'MESSAGES_LEDGER_UNCOUNTED';
		// A key the list shows as it is (global.js), also for a transfer whose other half the stock no longer holds (VM-24).
		try {
			$this->getStockService()->assertRevertable($row);
		} catch(Items_Service_StockError $error) {
			return 'MESSAGES_LEDGER_DELETE_STOCK';
		}

		return null;
	}

	protected function afterDelete(
		int $id,
		array $row
	): void {
		$this->getStockService()->revert($row);
		(new Items_Service_StockPlanning())->revertFulfillment($row);
	}

	/**
	 * Stocktake (reason inventory): the count list of a warehouse at a cut-off date with the expected stock, to print, as
	 * CSV or to fill in; then the differences to check and to book. The list needs the rights to view and add stock ledger
	 * entries, booking the differences the right to edit them.
	 */
	protected function stocktake()
	{
		$permission = new DEEC_Permission((array)$this->_user);
		if(!$permission->hasActionPermission('items', 'ledger', 'view')) throw new Zend_Controller_Action_Exception('Forbidden', 403);
		$request = $this->getRequest();
		$service = new Items_Service_Stocktake();
		$warehouseDb = new Application_Model_DbTable_Warehouse();
		$warehouseId = (int)$this->_getParam('warehouseid', 0) ?: (int)($warehouseDb->getDefault()['id'] ?? 0);
		$warehouse = $service->warehouse($warehouseId);
		$messages = [];
		$date = (string)$this->_getParam('date', date('Y-m-d'));
		if(!($cutoff = $service->cutoff($date))) {
			$messages[] = 'ITEMS_STOCKTAKE_DATE_INVALID';
			$cutoff = $service->cutoff($date = date('Y-m-d'));
		}
		$catid = (int)$this->_getParam('catid', 0);
		$keyword = trim((string)$this->_getParam('keyword', ''));
		[$counts, $invalid] = $this->parseCounts((array)$request->getPost('counts', []));
		$step = $request->isPost() ? (string)$request->getPost('step', '') : '';
		$canBook = $permission->hasActionPermission('items', 'ledger', 'edit');
		$comment = trim((string)$request->getPost('comment', ''));
		$this->view->assign([
			'warehouses' => $warehouseDb->getSelectOptions(), 'warehouseid' => $warehouse ? $warehouseId : 0, 'date' => $date, 'catid' => $catid, 'keyword' => $keyword,
			'categories' => (new Application_Model_DbTable_Category())->getSelectOptions('item'), 'canBook' => $canBook, 'raw' => (array)$request->getPost('counts', []),
			'invalid' => $invalid, 'comment' => $comment, 'rows' => [], 'more' => false,
		]);
		$this->_helper->viewRenderer->setScriptAction('stocktake');
		$this->view->breadcrumbAction = 'ITEMS_STOCKTAKE';
		if(!$warehouse) {
			$this->view->messages = $warehouseId > 0 ? ['ITEMS_STOCKTAKE_WAREHOUSE_REQUIRED'] : $messages;
			return;
		}
		$this->view->warehouse = $warehouse;

		if($invalid) $messages[] = 'ITEMS_STOCKTAKE_COUNT_INVALID';
		elseif(in_array($step, ['preview', 'book'], true) && !$counts) $messages[] = 'ITEMS_STOCKTAKE_NOTHING_COUNTED';
		elseif(in_array($step, ['preview', 'book'], true)) {
			if($step === 'book' && !$canBook) $messages[] = 'ITEMS_STOCKTAKE_EDIT_REQUIRED';
			elseif($step === 'book') {
				$adapter = $this->getDb()->getAdapter();
				$adapter->beginTransaction();
				try {
					$booked = $service->book($warehouseId, $cutoff, $counts, array_map('floatval', (array)$request->getPost('seen', [])),
						trim($this->view->translate('ITEMS_STOCKTAKE_COMMENT', [date('d.m.Y', strtotime($cutoff))]) . ' ' . $comment));
					$adapter->commit();
					$this->_flashMessenger->addMessage(['type' => 'success', 'message' => $this->view->translate('ITEMS_STOCKTAKE_BOOKED', [$booked])]);
					return $this->_helper->redirector->gotoSimple('add', 'ledger', 'items', array_filter(['reason' => 'inventory', 'warehouseid' => $warehouseId, 'date' => $date, 'catid' => $catid, 'keyword' => $keyword]));
				} catch(Items_Service_StockError $error) {
					$adapter->rollBack();
					$messages[] = $this->translateError($error);
				} catch(Throwable $error) {
					$adapter->rollBack();
					throw $error;
				}
			}
			// The differences as they stand now; booking checks that the expected stock did not change meanwhile.
			$expected = $service->expected(array_keys($counts), $warehouseId, $cutoff);
			$preview = [];
			foreach($service->items(array_keys($counts)) as $itemId => $item) {
				$preview[] = $item + ['itemid' => (int)$itemId, 'expected' => $expected[$itemId], 'counted' => $counts[$itemId], 'difference' => round($counts[$itemId] - $expected[$itemId], 4)];
			}
			$this->view->assign(['preview' => $preview, 'booked' => $service->booked($warehouseId, $cutoff), 'messages' => $messages]);
			return;
		}

		$list = $service->rows($warehouseId, $cutoff, ['categoryids' => $service->categoryIds($catid), 'keyword' => $keyword]);
		if($list['more']) $messages[] = $this->view->translate('ITEMS_STOCKTAKE_LIMIT', [Items_Service_Stocktake::LIMIT]);
		if((string)$this->_getParam('format', '') === 'csv') return $this->sendStocktakeCsv($warehouse, $date, $list['rows']);
		$this->view->assign(['rows' => $list['rows'], 'more' => $list['more'], 'messages' => array_merge($this->_flashMessenger->getMessages(), $messages)]);
	}

	// Counted quantities by item id from the form, in the user's number format: [counts, ids of invalid entries]. Empty is not counted.
	protected function parseCounts(array $raw): array
	{
		$counts = $invalid = [];
		$locale = Zend_Registry::get('Zend_Locale');
		foreach(array_slice($raw, 0, Items_Service_Stocktake::LIMIT, true) as $itemId => $value) {
			$value = is_string($value) ? trim($value) : '';
			if((int)$itemId <= 0 || $value === '') continue;
			if(!Zend_Locale_Format::isNumber($value, ['locale' => $locale])) {
				$invalid[] = (int)$itemId;
				continue;
			}
			$number = round((float)Zend_Locale_Format::getNumber($value, ['locale' => $locale, 'precision' => 4]), 4);
			if($number < 0) $invalid[] = (int)$itemId;
			else $counts[(int)$itemId] = $number;
		}

		return [$counts, $invalid];
	}

	// The count list as CSV (semicolons, UTF-8 with BOM), the column for the counted quantity empty.
	protected function sendStocktakeCsv(array $warehouse, string $date, array $rows)
	{
		$this->disableView();
		$out = fopen('php://temp', 'w+');
		fwrite($out, "\xEF\xBB\xBF");
		fputcsv($out, array_map(fn($key) => $this->view->translate($key), ['ITEMS_SKU', 'ITEMS_TITLE', 'ITEMS_STOCKTAKE_EXPECTED', 'ITEMS_STOCKTAKE_COUNTED']), ';', '"', '');
		foreach($rows as $row) {
			fputcsv($out, [DEEC_List::neutralizeFormula((string)$row['sku']), DEEC_List::neutralizeFormula((string)$row['title']), $this->view->StockQuantity($row['expected']), ''], ';', '"', '');
		}
		rewind($out);
		$name = 'inventur-' . (preg_replace('/[^A-Za-z0-9_-]+/', '', (string)($warehouse['code'] ?? '')) ?: (int)$warehouse['id']) . '-' . $date . '.csv';
		$this->getResponse()->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
			->setHeader('Content-Disposition', 'attachment; filename="' . $name . '"', true)
			->setHeader('Cache-Control', 'no-store', true)
			->setBody(stream_get_contents($out));
		fclose($out);
	}

	protected function getStockService(): Items_Service_Stock
	{
		return new Items_Service_Stock();
	}

	/** @var string[] Texts of stock errors raised in this request, shown to the user as they are. */
	protected array $publicErrors = [];

	protected function withPublicErrors(callable $step)
	{
		try {
			return $step();
		} catch(Items_Service_StockError $error) {
			$this->publicErrors[] = $message = $this->translateError($error);
			throw new DomainException($message, 0, $error);
		}
	}

	protected function isPublicUrlError(string $message): bool
	{
		return in_array($message, $this->publicErrors, true) || parent::isPublicUrlError($message);
	}

	protected function translateError(Items_Service_StockError $error): string
	{
		return $error->text($this->view);
	}
}
