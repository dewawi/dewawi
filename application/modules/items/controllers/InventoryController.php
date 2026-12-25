<?php

class Items_InventoryController extends DEEC_Controller_Action
{
	protected function buildIndexView(): void
	{
		$list = $this->buildListView([
			'viewKey' => 'inventories',
			'list' => 'Items_Model_List_Inventories',
			'entity' => Items_Model_Entity_Inventory::listConfig(),
		]);
		$options = $list->getOptions();
		$ids = [];
		foreach ($list->getItems() as $item) $ids[] = (int)$item->id;
		$options['tagEntities'] = (new Application_Model_DbTable_Tagentity())->getTagEntitiesForParents('items', 'inventory', $ids);
		$list->setOptions($options);
	}

	public function addAction()
	{
		$request = $this->getRequest();
		$locale = Zend_Registry::get('Zend_Locale');
		$catid = $this->_getParam('catid', 0);

		$form = new Items_Form_Inventory();
		$toolbar = new Items_Form_Toolbar();
		$options = $this->_helper->Options->getOptions($form);

		if($request->isPost()) {
			$data = $request->getPost();
			if($form->isValid($data)) {
				$data['docid'] = 0;
				$data['doctype'] = '';
				$data['comment'] = '';
				$data['language'] = '';
				$data['warehouseid'] = 0;
				$item = new Items_Model_DbTable_Inventory();
				$item->addInventory($data);
				$this->_helper->redirector('index');
			} else {
				$form->populate($data);
			}
		}
		$this->view->form = $form;
		$this->view->toolbar = $toolbar;
	}

	public function editAction()
	{
		$request = $this->getRequest();
		$id = $this->_getParam('id', 0);
		$activeTab = $request->getCookie('tab', null);

		$itemDb = new Items_Model_DbTable_Item();
		$item = $itemDb->getItem($id);

		if(false) {
			$this->_helper->redirector->gotoSimple('view', 'item', null, array('id' => $id));
		} else {
			$lock = $this->_helper->Access->lock($id, $this->_user['id'], $item['locked'], $item['lockedtime']);
			if (is_array($lock) && empty($lock['ok'])) return $this->_helper->json($lock);

			$form = new Items_Form_Item();
			$options = $this->_helper->Options->getOptions($form);

			if($request->isPost()) {
				$this->_helper->viewRenderer->setNoRender();
				$this->_helper->getHelper('layout')->disableLayout();
				$data = $request->getPost();
				$element = key($data);
				if(isset($form->$element) && $form->isValidPartial($data)) {
					$data = array_intersect_key($data, $form->getElements());
					// Without the right to edit purchase prices neither they nor the margin derived from the price are written.
					$purchase = DEEC_Permission::purchasePrices('edit');
					$data = Items_Model_Entity_Item::withoutPurchase($data, 'edit');
					if(array_key_exists('cost', $data)) {
						$locale = Zend_Registry::get('Zend_Locale');
						$data['cost'] = Zend_Locale_Format::getNumber($data['cost'],array('precision' => 2,'locale' => $locale));
						$data['margin'] = $item['price'] - $data['cost'];
					}
					if(array_key_exists('price', $data)) {
						$locale = Zend_Registry::get('Zend_Locale');
						$data['price'] = Zend_Locale_Format::getNumber($data['price'],array('precision' => 2,'locale' => $locale));
						if($purchase) $data['margin'] = $data['price'] - $item['cost'];
					}
					if(array_key_exists('quantity', $data)) {
						$locale = Zend_Registry::get('Zend_Locale');
						$data['quantity'] = Zend_Locale_Format::getNumber($data['quantity'],array('precision' => 2,'locale' => $locale));
					}
					if(array_key_exists('margin', $data)) {
						$locale = Zend_Registry::get('Zend_Locale');
						$data['margin'] = Zend_Locale_Format::getNumber($data['margin'],array('precision' => 2,'locale' => $locale));
					}
					if(array_key_exists('weight', $data)) {
						$locale = Zend_Registry::get('Zend_Locale');
						$data['weight'] = Zend_Locale_Format::getNumber($data['weight'],array('precision' => 4,'locale' => $locale));
					}
					if($data) $itemDb->updateItem($id, $data);
				} else {
					throw new Exception('Form is invalid');
				}
			} else {
				if($id > 0) {
					$currency = $this->_helper->Currency->getCurrency($item['currency']);
					$item['cost'] = $currency->toCurrency($item['cost']);
					$item['price'] = $currency->toCurrency($item['price']);
					$item['margin'] = $currency->toCurrency($item['margin']);
					$locale = Zend_Registry::get('Zend_Locale');
					$item['weight'] = $currency->toCurrency($item['weight'],array('precision' => 4,'locale' => $locale));
					Items_Model_Entity_Item::limitPurchaseForm($form);
					$form->populate($item);

					//History
					$inventoryDb = new Items_Model_DbTable_Inventory();
					$inventory = $inventoryDb->getInventoryBySKU($item['sku']);

					//Toolbar
					$toolbar = new Items_Form_Toolbar();

					$this->view->form = $form;
					$this->view->inventory = $inventory;
					$this->view->activeTab = $activeTab;
					$this->view->toolbar = $toolbar;
				}
			}
		}
		$this->view->messages = array_merge(
			$this->_helper->flashMessenger->getMessages(),
			$this->_helper->flashMessenger->getCurrentMessages()
		);
		$this->_helper->flashMessenger->clearCurrentMessages();
	}

	public function copyAction()
	{
		$this->_helper->viewRenderer->setNoRender();
		$this->_helper->getHelper('layout')->disableLayout();

		$id = $this->_getParam('id', 0);
		$item = new Items_Model_DbTable_Item();
		$data = $item->getItem($id);
		unset($data['id']);
		$data['inventory'] = 1;
		$data['title'] = $data['title'].' 2';
		$data['modified'] = NULL;
		$data['modifiedby'] = 0;
		$data['locked'] = 0;
		$data['lockedtime'] = NULL;
		echo $itemid = $item->addItem($data);

		$this->_flashMessenger->addMessage('MESSAGES_SUCCESFULLY_COPIED');
	}

	public function deleteAction()
	{
		$this->disableView();
		// This legacy action targets the item table without a verified entity context.
		$this->getResponse()->setHttpResponseCode(403);
		return $this->_helper->json(['ok' => false, 'deletedIds' => [], 'blockedIds' => [], 'blockedReasons' => [], 'message' => 'MESSAGES_ACCESS_DENIED']);
	}

	// Stock taking lost its table in structure.sql and its menu entry; its pages answer as missing instead of failing.
	// Deletion keeps its own refusal above.
	public function preDispatch()
	{
		if ($this->getRequest()->getActionName() !== 'delete') throw new Zend_Controller_Action_Exception('Page not found', 404);
	}
}
