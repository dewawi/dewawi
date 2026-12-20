<?php

class Campaigns_CampaignController extends DEEC_Controller_Action
{
	// Campaign columns edited through the shared email form.
	protected const EMAIL_FIELDS = ['cc' => 'emailcc', 'bcc' => 'emailbcc', 'replyto' => 'emailreplyto', 'subject' => 'emailsubject', 'body' => 'emailbody'];
	// Every campaign email is copied to these addresses or answered there: they pass on recipients' data.
	protected const RECIPIENT_DATA_FIELDS = ['cc', 'bcc', 'replyto'];

	protected function buildIndexView(): void
	{
		$this->buildListView([
			'viewKey' => 'campaigns',
			'list' => 'Campaigns_Model_List_Campaigns',
			'entity' => Campaigns_Model_Entity_Campaign::listConfig(),
		]);
	}

	public function addAction()
	{
		$campaignDb = new Campaigns_Model_DbTable_Campaign();

		$id = $campaignDb->create([
			'title' => $this->view->translate('CAMPAIGNS_NEW_CAMPAIGN'),
			'state' => 100,
			'responsible' => (int)$this->_user['id'],
			'timezone' => 'Europe/Berlin',
		]);

		$this->_helper->redirector->gotoSimple('edit', 'campaign', null, ['id' => $id]);
	}

	public function editAction()
	{
		$request = $this->getRequest();
		$id = $this->_getParam('id', 0);
		//$element = $this->_getParam('element', null);
		$activeTab = $request->getCookie('tab', null);

		$campaignDb = new Campaigns_Model_DbTable_Campaign();
		$campaign = $campaignDb->getCampaign($id);

		if($campaign['completed'] || $campaign['cancelled']) {
			$this->_helper->redirector->gotoSimple('view', 'campaign', null, array('id' => $id));
		} else {
			$lock = $this->_helper->Access->lock($id, $this->_user['id'], $campaign['locked'], $campaign['lockedtime']);
			if (is_array($lock) && empty($lock['ok'])) return $this->_helper->json($lock);

			$form = new Campaigns_Form_Campaign();
			$options = $this->_helper->Options->getOptions($form);

			if($request->isPost()) {
				$this->disableView();
				return $this->saveCampaign($form, $options, $campaignDb, $campaign);
			} else {
				if($id > 0) {
					$data = $campaign;

					//Toolbar
					$toolbar = new Campaigns_Form_Toolbar();
					$options = $this->_helper->Options->getOptions($toolbar);
					$toolbar->setValue('state', $data['state']);
					$toolbarPositions = new Campaigns_Form_ToolbarPositions();

					//Get currency
					$currency = $this->_helper->Currency->getCurrency($data['currency']);
					$data['expectedrevenue'] = $currency->toCurrency($data['expectedrevenue']);
					if($data['budgetedcost']) $data['budgetedcost'] = $currency->toCurrency($data['budgetedcost']);
					if($data['actualcost']) $data['actualcost'] = $currency->toCurrency($data['actualcost']);

					// Convert to display formats
					if (!empty($data['startdate'])) {
						$data['startdate'] = date('d.m.Y H:i', strtotime($data['startdate']));
					}
					if (!empty($data['duedate'])) {
						$data['duedate'] = date('d.m.Y H:i', strtotime($data['duedate']));
					}
					if (!empty($data['startwindow'])) {
						$data['startwindow'] = substr($data['startwindow'], 0, 5);
					}

					if (!empty($data['endwindow'])) {
						$data['endwindow'] = substr($data['endwindow'], 0, 5);
					}

					//Get email form
					$emailForm = new Contacts_Form_Emailmessage();

					//Get email templates
					/*$emailtemplateDb = new Contacts_Model_DbTable_Emailtemplate();
					if($emailtemplate = $emailtemplateDb->getEmailtemplate('contacts', 'contact')) {
						if($emailtemplate['cc']) $emailForm->cc->setValue($emailtemplate['cc']);
						if($emailtemplate['bcc']) $emailForm->bcc->setValue($emailtemplate['bcc']);
						if($emailtemplate['replyto']) $emailForm->replyto->setValue($emailtemplate['replyto']);
						$emailForm->subject->setValue($emailtemplate['subject']);
						$emailForm->body->setValue($emailtemplate['body']);
					}*/

					$emailForm->setValues([
						'cc' => $data['emailcc'],
						'bcc' => $data['emailbcc'],
						'replyto' => $data['emailreplyto'],
						'subject' => $data['emailsubject'],
						'body' => $data['emailbody'],
					]);

					if (!$this->canViewContacts()) {
						foreach (self::RECIPIENT_DATA_FIELDS as $name) $emailForm->setElementData($name, ['attribs' => ['readonly' => 'readonly']]);
						$emailForm->setElementData('replyto', ['description' => 'CAMPAIGNS_RECIPIENT_DATA_FIELDS']);
					}
					$this->view->emailForm = $emailForm;

					//Get email attachments
					$emailattachmentDb = new Contacts_Model_DbTable_Emailattachment();
					$attachments = $emailattachmentDb->getEmailattachments($id, 'campaigns', 'campaign');

					$form->setValues($data);
					$form->addOptions('responsible', $this->getSenderOptions($campaignDb, $campaign, $form->getElement('responsible')['options'] ?? []), 'replace');
					$form->setElementData('responsible', ['description' => $this->getSenderNotice($campaignDb, $campaign)]);

					$userDb = new Users_Model_DbTable_User();
					$users = $userDb->getUsers();

					$this->view->form = $form;
					$this->view->users = $users;
					$this->view->canViewContacts = $this->canViewContacts();
					$this->view->activeTab = $activeTab;
					$this->view->attachments = $attachments;
					$this->view->toolbar = $toolbar;
					$this->view->toolbarPositions = $toolbarPositions;
				}
			}
		}
		$this->view->messages = $this->_flashMessenger->getMessages();
	}

	// Saves only campaign form fields, the campaign email fields and the toolbar state; internal columns stay server-controlled.
	protected function saveCampaign(Campaigns_Form_Campaign $form, array $options, Campaigns_Model_DbTable_Campaign $campaignDb, array $campaign)
	{
		$post = (array)$this->getRequest()->getPost();
		unset($post['id']);
		$posted = array_intersect_key($post, $form->getElements() + self::EMAIL_FIELDS + ['state' => true]);
		if (!$posted) return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_FORM_IS_INVALID']);
		// Without the contacts view permission these addresses stay as they are; a request changing one saves nothing.
		$denied = $this->canViewContacts() ? [] : array_filter(self::RECIPIENT_DATA_FIELDS, static fn($name) => array_key_exists($name, $posted) && (string)$posted[$name] !== (string)$campaign[self::EMAIL_FIELDS[$name]]);
		if ($denied) return $this->_helper->json(['ok' => false, 'errors' => array_fill_keys($denied, [$this->view->translate('CAMPAIGNS_RECIPIENT_DATA_FIELDS')])]);

		if (array_key_exists('state', $posted)) $options['state'] = $this->_helper->Options->getOptions(new Campaigns_Form_Toolbar())['state'] ?? [];
		$errors = [];
		foreach ($posted as $name => $value) {
			if (!is_scalar($value)) $errors[$name][] = 'invalid';
			elseif ($name !== 'responsible' && isset($options[$name]) && !array_key_exists((string)$value, $options[$name])) $errors[$name][] = 'invalid';
		}
		if (!$errors && !$form->isValidPartial($post)) $errors = $form->getErrors();
		if ($errors) return $this->_helper->json(['ok' => false, 'errors' => $this->toErrorMessages($errors, $form)]);

		$values = $form->getFilteredValuesPartial($post);
		foreach (self::EMAIL_FIELDS as $name => $column) {
			if (array_key_exists($name, $posted)) $values[$column] = (string)$posted[$name];
		}
		if (array_key_exists('state', $posted)) $values['state'] = (int)$posted['state'];

		if (array_key_exists('responsible', $values) && !$campaignDb->isAuthorizedSender(['responsible' => $values['responsible']] + $campaign)) {
			return $this->_helper->json(['ok' => false, 'errors' => ['responsible' => [$this->view->translate('CAMPAIGNS_RESPONSIBLE_NOT_AUTHORIZED')]]]);
		}

		$values = $this->normalizeCampaignValues($values);
		$values['contactperson'] = $this->_user['name'];
		$campaignDb->updateById((int)$campaign['id'], $values);

		return $this->sendSaveResponse((int)$campaign['id'], array_intersect_key($campaignDb->getCampaign((int)$campaign['id']), $values));
	}

	protected function normalizeCampaignValues(array $values): array
	{
		if (array_key_exists('interval', $values)) {
			$interval = (int)$values['interval'];
			$values['interval'] = $interval > 0 ? $interval : 60;
		}
		if (array_key_exists('batchsize', $values)) {
			$batchSize = (int)$values['batchsize'];
			$values['batchsize'] = $batchSize > 0 ? min($batchSize, 1000) : 1;
		}
		// Sending window as HH:MM:00, otherwise unrestricted.
		foreach (['startwindow', 'endwindow'] as $key) {
			if (!array_key_exists($key, $values)) continue;
			$value = trim((string)$values[$key]);
			$values[$key] = preg_match('/^\d{2}:\d{2}$/', $value) ? $value . ':00' : null;
		}
		// Accept a date or a date with time; a date alone starts at 00:00 and ends at 23:59:59.
		foreach (['startdate' => ' 00:00:00', 'duedate' => ' 23:59:59'] as $key => $defaultTime) {
			if (!array_key_exists($key, $values)) continue;
			$value = trim((string)$values[$key]);
			$values[$key] = null;
			if ($value === '') continue;
			try {
				$withTime = strpos($value, ':') !== false;
				$date = new Zend_Date($value, $withTime ? 'dd.MM.yyyy HH:mm' : 'dd.MM.yyyy', 'de');
				$values[$key] = $date->toString('yyyy-MM-dd') . ($withTime ? ' ' . $date->toString('HH:mm:00') : $defaultTime);
			} catch (Exception $e) {
			}
		}

		return $values;
	}

	// Offers only users who may send for the campaign; the stored one stays listed so the field shows the saved value.
	protected function getSenderOptions(Campaigns_Model_DbTable_Campaign $campaignDb, array $campaign, array $users): array
	{
		return array_filter($users, fn($name, $id) => (int)$id === (int)$campaign['responsible'] || $campaignDb->isAuthorizedSender(['responsible' => (int)$id] + $campaign), ARRAY_FILTER_USE_BOTH);
	}

	// Explains next to the responsible user why the cron would not send yet.
	protected function getSenderNotice(Campaigns_Model_DbTable_Campaign $campaignDb, array $campaign): string
	{
		if (!$campaignDb->isAuthorizedSender($campaign)) return 'CAMPAIGNS_RESPONSIBLE_NOT_AUTHORIZED';
		if (!$campaignDb->sendsFromOwnMailbox($campaign)) return '';
		if ((int)$campaign['responsible'] !== (int)$this->_user['id']) return 'CAMPAIGNS_RESPONSIBLE_MAILBOX';
		return $campaignDb->isConfirmedBySender($campaign) ? '' : 'CAMPAIGNS_RESPONSIBLE_MAILBOX_CONFIRM';
	}

	protected function getViewAssigns(array $row, $form): array
	{
		return ['canViewContacts' => $this->canViewContacts()];
	}

	protected function canViewContacts(): bool
	{
		return (new DEEC_Permission((array)$this->_user))->hasPermission('contacts', 'contact', 'view');
	}

	// Recipient and delivery error lists expose contact data and need the contacts view permission.
	protected function denyContactData()
	{
		$this->getResponse()->setHttpResponseCode(403);
		return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_ACCESS_DENIED']);
	}

	public function recipientsAction()
	{
		$this->disableView();
		if (!$this->canViewContacts()) return $this->denyContactData();

		$id = (int)$this->_getParam('id', 0);
		$page = max(1, (int)$this->_getParam('page', 1));
		$limit = max(10, min(100, (int)$this->_getParam('limit', 25)));

		$campaignDb = new Campaigns_Model_DbTable_Campaign();
		$campaign = $campaignDb->getCampaign($id);

		$recipientService = new Campaigns_Service_CampaignRecipientService();

		$recipientData = $recipientService->getRecipients(
			$id,
			$page,
			$limit,
			(int)$campaign['contactcatid'],
			(bool)$campaign['contactsubcat']
		);

		$recipientStatus = $recipientService->getCampaignRecipientStatus($campaign);

		$records = (int)$recipientData['records'];
		$count = count($recipientData['contacts']);
		$start = $records > 0 ? (($page - 1) * $limit) + 1 : 0;
		$end = $records > 0 ? min($start + $count - 1, $records) : 0;

		$this->view->contacts = $recipientData['contacts'];
		$this->view->contactPersonsByCompany = $recipientData['contactPersonsByCompany'];
		$this->view->emailmessages = $recipientData['emailmessages'];
		$this->view->recipientStatus = $recipientStatus;

		$this->view->pagination = [
			'count' => $count,
			'start' => $start,
			'end' => $end,
			'records' => $records,
			'page' => $page,
			'limit' => $limit,
			'pages' => max(1, (int)ceil($records / $limit)),
		];

		echo $this->view->Contacts();
	}

	public function errorsAction()
	{
		$this->disableView();
		if (!$this->canViewContacts()) return $this->denyContactData();

		$id = (int)$this->_getParam('id', 0);

		if($id <= 0) return;

		$recipientService = new Campaigns_Service_CampaignRecipientService();
		$userDb = new Users_Model_DbTable_User();

		$this->view->campaignErrors = $recipientService->getErrors($id);
		$this->view->users = $userDb->getUsers();

		echo $this->view->Errors();
	}

	public function copyAction()
	{
		$this->_helper->viewRenderer->setNoRender();
		$this->_helper->getHelper('layout')->disableLayout();

		$id = $this->_getParam('id', 0);
		$campaignDb = new Campaigns_Model_DbTable_Campaign();
		$campaign = $campaignDb->getCampaign($id);

		$data = $campaign;
		unset($data['id']);

		$data['title'] = $campaign['title'].' 2';
		$data['state'] = 100;
		$data['completed'] = 0;
		$data['cancelled'] = 0;
		$data['pinned'] = 0;
		$data['activated'] = 0;
		$data['lastsent'] = null;
		$data['modified'] = null;
		$data['modifiedby'] = 0;
		$data['locked'] = 0;
		$data['lockedtime'] = null;
		// The copy keeps its responsible sender only while that user may still send for this client.
		if (!$campaignDb->isAuthorizedSender(['createdby' => (int)$this->_user['id']] + $campaign)) $data['responsible'] = (int)$this->_user['id'];

		$newID = $campaignDb->create($data);
		echo $newID;

		$positionsDb = new Campaigns_Model_DbTable_Campaignpos();
		$positions = $positionsDb->getPositions($id);
		foreach($positions as $position) {
			$positionData = $position->toArray();
			unset($positionData['id']);
			$positionData['parentid'] = $newID;
			$positionData['modified'] = NULL;
			$positionData['modifiedby'] = 0;
			$positionsDb->addPosition($positionData);
		}

		$this->_flashMessenger->addMessage('MESSAGES_SUCCESFULLY_COPIED');
	}

	protected function getPositions($campaignIDs)
	{
		$positions = array();
		if(!empty($campaignIDs)) {
			$positionsDb = new Campaigns_Model_DbTable_Campaignpos();
			$positionsObject = $positionsDb->getPositions($campaignIDs);

			foreach($positionsObject as $position) {
				if(!isset($previous[$position->parentid])) {
					$previous[$position->parentid] = array();
					$previous[$position->parentid]['ordering'] = 0;
					$previous[$position->parentid]['quantity'] = 1;
					$previous[$position->parentid]['deliverystatus'] = '';
					$previous[$position->parentid]['deliverydate'] = NULL;
					$previous[$position->parentid]['supplierorderstatus'] = '';
				}
				if($previous[$position->parentid]['ordering'] && ($previous[$position->parentid]['deliverystatus'] == $position->deliverystatus) && ($previous[$position->parentid]['deliverydate'] == $position->deliverydate) && ($previous[$position->parentid]['supplierorderstatus'] == $position->supplierorderstatus)) {
					$positions[$position->parentid][$position->ordering] = $positions[$position->parentid][$previous[$position->parentid]['ordering']];
					$positions[$position->parentid][$position->ordering]['quantity'] = ($previous[$position->parentid]['quantity'] + 1);
					unset($positions[$position->parentid][$previous[$position->parentid]['ordering']]);
					$previous[$position->parentid]['ordering'] = $position->ordering ? $position->ordering : 0;
					$previous[$position->parentid]['quantity'] = $positions[$position->parentid][$position->ordering]['quantity'];
					$previous[$position->parentid]['deliverystatus'] = $position->deliverystatus ? $position->deliverystatus : '';
					$previous[$position->parentid]['deliverydate'] = $position->deliverydate ? $position->deliverydate : NULL;
					$previous[$position->parentid]['supplierorderstatus'] = $position->supplierorderstatus ? $position->supplierorderstatus : '';
				} else {
					$positions[$position->parentid][$position->ordering]['deliverystatus'] = $position->deliverystatus;
					if($position->deliverydate)
						//$deliverydate = new Zend_Date($position->deliverydate);
						//if($position->deliverydate) $position->deliverydate = $deliverydate->get('dd.MM.yyyy');
						$positions[$position->parentid][$position->ordering]['deliverydate'] = $position->deliverydate;
					if($position->itemtype == 'deliveryItem')
						$positions[$position->parentid][$position->ordering]['supplierorderstatus'] = $position->supplierorderstatus;
					$previous[$position->parentid] = array();
					$previous[$position->parentid]['ordering'] = $position->ordering ? $position->ordering : 0;
					$previous[$position->parentid]['quantity'] = 1;
					$previous[$position->parentid]['deliverystatus'] = $position->deliverystatus ? $position->deliverystatus : '';
					$previous[$position->parentid]['deliverydate'] = $position->deliverydate ? $position->deliverydate : NULL;
					$previous[$position->parentid]['supplierorderstatus'] = $position->supplierorderstatus ? $position->supplierorderstatus : '';
				}
			}
		}
		return $positions;
	}
	protected function afterDelete(int $id, array $row): void
	{
		(new Campaigns_Model_DbTable_Campaignpos())->setClientId((int)$row['clientid'])->deletePositionsByParentId($id, false);
	}

}
