<?php

class Tasks_TaskController extends DEEC_Controller_Action
{
	public function addAction()
	{
		if($this->_getParam('sourcequote') === null) {
			// Tasks have no permission column yet; copying contact data still requires the contact read permission, and a
			// task of a process requires a process the user may see.
			if((int)$this->_getParam('contactid', 0) > 0 && !(new DEEC_Permission((array)$this->_user))->hasActionPermission('contacts', 'contact', 'view')) {
				return $this->_forward('forbidden', 'error', 'default');
			}
			if($this->_getParam('processid') !== null && !(new Processes_Service_TaskLink())->process((int)$this->_getParam('processid'))) {
				return $this->_forward('forbidden', 'error', 'default');
			}
			return parent::addAction();
		}

		$id = filter_var($this->_getParam('sourcequote'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$permission = new DEEC_Permission((array)$this->_user);
		if(empty($this->_user['id']) || !$permission->hasActionPermission('sales', 'quote', 'view')
			|| ($permission->hasModule('tasks') && !$permission->hasActionPermission('tasks', 'task', 'add'))) {
			throw new Zend_Controller_Action_Exception('Forbidden', 403);
		}

		$quoteDb = new Sales_Model_DbTable_Quote();
		$quoteDb->setClientId((int)$this->_user['clientid']);
		$quote = $id ? $quoteDb->getById($id) : null;
		if(!$quote) throw new Zend_Controller_Action_Exception('Quote not found', 404);
		$quote = (new Sales_Service_QuoteMonitoring())->enrich([$quote])[0];
		if(empty($quote['monitoring_followup_date'])) throw new Zend_Controller_Action_Exception('Quote follow-up unavailable', 409);

		$client = Zend_Registry::get('Client');
		$contactClient = !empty($client['parentid']) ? (int)($client['modules']['contacts'] ?? 0) : (int)$this->_user['clientid'];
		$contactDb = new Contacts_Model_DbTable_Contact();
		$contact = $contactDb->fetchRow($contactDb->select()->where('contactid = ?', (int)$quote['contactid'])
			->where('clientid = ?', $contactClient)->where('deleted = ?', 0));
		if(!$contact || $contactClient <= 0) throw new Zend_Controller_Action_Exception('Contact not found', 404);

		$formData = $this->getEditForm();
		$form = $formData['form'];
		foreach($form->getElements() as $name => $element) {
			if(($element['format']['type'] ?? '') === 'date') $form->setElementData($name, ['attribs' => ['data-format' => 'yyyy-mm-dd']]);
		}
		$defaults = array_intersect_key($quote, $form->getElements());
		unset($defaults['id']);
		$defaults['title'] = sprintf($this->view->translate('FEEDBACK_QUOTE_TASK_TITLE'), (int)$quote['quoteid']);
		$defaults['quoteid'] = (int)$quote['quoteid'];
		$defaults['contactid'] = (int)$contact->contactid;
		$defaults['duedate'] = max(date('Y-m-d'), $quote['monitoring_followup_date']);
		$defaults['responsible'] = (int)$this->_user['id'];
		$defaults['state'] = 100;
		$defaults['deliverystatus'] = 'deliveryIsWaiting';
		$defaults['paymentstatus'] = 'waitingForPayment';
		$form->setValues($defaults);

		$request = $this->getRequest();
		if($request->isPost() && $request->getPost('create_followup') === '1' && $form->isValid((array)$request->getPost())) {
			$data = $form->getFilteredValues();
			unset($data['id']);
			$data['quoteid'] = $defaults['quoteid'];
			$data['contactid'] = $defaults['contactid'];
			$data['state'] = 100;
			$db = $this->getDb()->setClientId((int)$this->_user['clientid']);
			$adapter = $db->getAdapter();
			try {
				$adapter->beginTransaction();
				$id = $db->create($this->beforeCreate($data));
				$this->afterCreate($id, $data);
				$adapter->commit();
			} catch (Exception $e) {
				$adapter->rollBack();
				throw $e;
			}
			return $this->_helper->redirector->gotoSimple('edit', 'task', 'tasks', ['id' => $id]);
		}

		$this->view->assign(['form' => $form, 'quoteFollowup' => true, 'options' => $formData['options']]);
		$this->_helper->viewRenderer->setRender('edit');
	}

	protected function buildIndexView(): void
	{
		$this->buildListView([
			'viewKey' => 'tasks',
			'list' => 'Tasks_Model_List_Tasks',
			'entity' => Tasks_Model_Entity_Task::listConfig(),
		]);
	}

	protected function getCreateData(): array
	{
		$contactId = (int)$this->_getParam('contactid', 0);
		$quoteId = (int)$this->_getParam('quoteid', 0);

		$currencies = new Application_Model_DbTable_Currency();
		$currency = $currencies->getPrimaryCurrency();

		$data = [
			'title' => $this->view->translate('TASKS_NEW_TASK'),
			'deliverystatus' => 'deliveryIsWaiting',
			'paymentstatus' => 'waitingForPayment',
			'currency' => $currency['code'],
			'state' => 100,
		];

		if($quoteId > 0) $data['quoteid'] = $quoteId;

		// A task of a process: its customer and the documents it names, linked to it (checked in addAction()).
		$process = (new Processes_Service_TaskLink())->process((int)$this->_getParam('processid', 0));
		if($process) {
			return ['processid' => $process['id']] + array_filter(array_intersect_key($process, array_flip(Processes_Service_TaskLink::COPY)), fn($value) => $value !== null && $value !== '') + $data;
		}

		if($contactId > 0) {
			$contactDataFactory = new Contacts_Service_ContactDataFactory();
			$data = array_merge($data, $contactDataFactory->getContactData($contactId));
		}

		return $data;
	}

	public function getAction()
	{
		header('Content-type: application/json');
		$this->_helper->viewRenderer->setNoRender();
		$this->_helper->getHelper('layout')->disableLayout();

		$element = $this->_getParam('element', null);

		$form = new Tasks_Form_Toolbar();

		if(isset($form->$element)) {
			$this->_helper->Options->getOptions($form);
			echo Zend_Json::encode($form->$element->getMultiOptions());
		} else {
			echo Zend_Json::encode([
				'message' => $this->view->translate('MESSAGES_ELEMENT_DOES_NOT_EXISTS')
			]);
		}
	}

	protected function getPositions($taskIDs)
	{
		$positions = [];

		if(!empty($taskIDs)) {
			$positionsDb = new Tasks_Model_DbTable_Taskpos();
			$positionsObject = $positionsDb->getPositions($taskIDs);

			$previous = [];

			foreach($positionsObject as $position) {
				if(!isset($previous[$position->parentid])) {
					$previous[$position->parentid] = [
						'ordering' => 0,
						'quantity' => 1,
						'deliverystatus' => '',
						'deliverydate' => null,
						'supplierorderstatus' => '',
					];
				}

				if(
					$previous[$position->parentid]['ordering']
					&& $previous[$position->parentid]['deliverystatus'] == $position->deliverystatus
					&& $previous[$position->parentid]['deliverydate'] == $position->deliverydate
					&& $previous[$position->parentid]['supplierorderstatus'] == $position->supplierorderstatus
				) {
					$positions[$position->parentid][$position->ordering] =
						$positions[$position->parentid][$previous[$position->parentid]['ordering']];

					$positions[$position->parentid][$position->ordering]['quantity'] =
						$previous[$position->parentid]['quantity'] + 1;

					unset($positions[$position->parentid][$previous[$position->parentid]['ordering']]);
				} else {
					$positions[$position->parentid][$position->ordering]['deliverystatus'] =
						$position->deliverystatus;

					if($position->deliverydate) {
						$positions[$position->parentid][$position->ordering]['deliverydate'] =
							$position->deliverydate;
					}

					if($position->itemtype == 'deliveryItem') {
						$positions[$position->parentid][$position->ordering]['supplierorderstatus'] =
							$position->supplierorderstatus;
					}
				}

				$previous[$position->parentid] = [
					'ordering' => $position->ordering ? $position->ordering : 0,
					'quantity' => isset($positions[$position->parentid][$position->ordering]['quantity'])
						? $positions[$position->parentid][$position->ordering]['quantity']
						: 1,
					'deliverystatus' => $position->deliverystatus ? $position->deliverystatus : '',
					'deliverydate' => $position->deliverydate ? $position->deliverydate : null,
					'supplierorderstatus' => $position->supplierorderstatus ? $position->supplierorderstatus : '',
				];
			}
		}

		return $positions;
	}
	// The processes the user may link the task with; without the view permission of processes the field is left out.
	protected function getEditForm(): array
	{
		$formData = parent::getEditForm();
		$link = new Processes_Service_TaskLink();
		if(!$link->allowed()) {
			$formData['form']->removeElement('processid');
			return $formData;
		}
		$id = (int)$this->_getParam('id', 0);
		$row = $id > 0 ? $this->getDb()->getById($id) : null;
		$formData['form']->addOptions('processid', $link->options((int)($row['contactid'] ?? 0), (int)($row['processid'] ?? 0)));
		return $formData;
	}

	// No link (0) is stored as none; a process the user may not see is never stored.
	protected function beforeCreate(array $data): array
	{
		if(array_key_exists('processid', $data) && !(new Processes_Service_TaskLink())->process((int)$data['processid'])) unset($data['processid']);
		return $data;
	}

	protected function beforeEditSave(array $values, array $row): array
	{
		if(array_key_exists('processid', $values)) {
			if((int)$values['processid'] <= 0) $values['processid'] = null;
			elseif(!(new Processes_Service_TaskLink())->process((int)$values['processid'])) throw new DomainException('Process not available');
		}
		return $values;
	}

	protected function afterDelete(int $id, array $row): void
	{
		(new Tasks_Model_DbTable_Taskpos())->setClientId((int)$row['clientid'])->deletePositionsByParentId($id, false);
	}

	protected function buildEditViewModel(int $id, array $row): array
	{
		return parent::buildEditViewModel($id, $row) + ['documentContext' => $this->getDocumentContext($row)];
	}

	protected function getViewAssigns(array $row, $form): array
	{
		return parent::getViewAssigns($row, $form) + ['documentContext' => $this->getDocumentContext($row)];
	}

	// The documents the task names, their open tasks, the open emails of the task, its contact and process (partials/document-context.phtml).
	private function getDocumentContext(array $row): array
	{
		$seeds = [];
		foreach (Application_Service_DocumentContext::TASK_NUMBERS as $column => $type) if ((int)($row[$column] ?? 0) > 0) $seeds[$type][] = (int)$row[$column];
		return (new Application_Service_DocumentContext())->build($seeds, ['current' => ['type' => 'task', 'id' => (int)$row['id']], 'contact' => (int)($row['contactid'] ?? 0),
			'process' => (int)($row['processid'] ?? 0), 'matters' => ['type' => 'task', 'id' => (int)$row['id']], 'casematters' => true]);
	}

}
