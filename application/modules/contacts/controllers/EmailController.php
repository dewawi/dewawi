<?php

class Contacts_EmailController
	extends DEEC_Controller_MultiEntityAction
{
	protected function getParentFormClass(): string
	{
		return Contacts_Form_Contact::class;
	}

	protected function getCreateDefaults(
		array $post
	): array {
		return [
			'password' => password_hash(
				bin2hex(random_bytes(5)),
				PASSWORD_DEFAULT
			),
		];
	}

	public function suppressionAction()
	{
		$this->disableView();
		$post = (array)$this->getRequest()->getPost();
		if (!$this->getRequest()->isPost()) { $this->getResponse()->setHttpResponseCode(405); return $this->_helper->json(['ok' => false]); }
		try {
			if (!is_string($post['csrf'] ?? null) || !hash_equals(Contacts_Model_DbTable_Email::suppressionToken(), $post['csrf'])) throw new RuntimeException('Invalid email suppression request');
			$user = Zend_Registry::get('User');
			$db = (new Contacts_Model_DbTable_Email())->setClientId($this->getContactClientId());
			$id = filter_var($post['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if (!$id || !is_string($post['reason'] ?? '')) throw new InvalidArgumentException('Invalid email suppression input');
			$row = $db->getById($id);
			if (!$row || !Zend_Auth::getInstance()->hasIdentity() || !(new DEEC_Permission($user))->getObjectContext($row['parentid'], $row['module'], $row['controller'], 'edit')) throw new RuntimeException('Email suppression permission denied');
			if (($post['operation'] ?? '') === 'suppress') $db->suppressByEmail((string)$row['email'], 'manual');
			elseif (($post['operation'] ?? '') === 'release') $db->unsuppressByEmail((string)$row['email'], (string)($post['reason'] ?? ''), $post['csrf']);
			else throw new InvalidArgumentException('Invalid email suppression operation');
			return $this->_helper->json(['ok' => true]);
		} catch (Throwable $exception) {
			$this->getResponse()->setHttpResponseCode(400);
			return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_EMAIL_SUPPRESSION_FAILED']);
		}
	}

	public function assigncontactpersonAction()
	{
		$this->disableView();

		if (!$this->getRequest()->isPost()) {
			$this->getResponse()->setHttpResponseCode(405);
			return $this->assignmentError('MESSAGES_EMAIL_CONTACTPERSON_ASSIGNMENT_INVALID');
		}

		$post = (array)$this->getRequest()->getPost();
		$contactId = filter_var($post['contactid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$emailId = filter_var($post['emailid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$assignmentType = (string)($post['assignment_type'] ?? '');

		if ($contactId === false || $emailId === false || !in_array($assignmentType, ['new', 'existing'], true)) {
			return $this->assignmentError('MESSAGES_EMAIL_CONTACTPERSON_ASSIGNMENT_INVALID');
		}

		try {
			$contactpersonData = $assignmentType === 'new'
				? $this->getAssignmentContactpersonData($post)
				: [];
		} catch (InvalidArgumentException $e) {
			return $this->assignmentError('MESSAGES_EMAIL_CONTACTPERSON_ASSIGNMENT_INVALID');
		}

		$clientId = $this->getContactClientId();
		$contactDb = (new Contacts_Model_DbTable_Contact())->setClientId($clientId);
		$emailDb = (new Contacts_Model_DbTable_Email())->setClientId($clientId);
		$contactpersonDb = (new Contacts_Model_DbTable_Contactperson())->setClientId($clientId);
		$adapter = $emailDb->getAdapter();

		try {
			$adapter->beginTransaction();
			$contact = $contactDb->getByIdForUpdate((int)$contactId);
			$email = $emailDb->getByIdForUpdate((int)$emailId);

			if (
				!$contact
				|| !$email
				|| (int)$email['parentid'] !== (int)$contactId
				|| (string)$email['module'] !== 'contacts'
				|| (string)$email['controller'] !== 'contact'
				|| (int)$email['clientid'] !== $clientId
			) {
				throw new DomainException('Invalid email assignment.');
			}

			if ($assignmentType === 'new') {
				$contactpersonId = $contactpersonDb->createForParent(
					(int)$contactId,
					'contacts',
					'contact',
					$contactpersonData
				);
			} else {
				$contactpersonId = filter_var($post['contactpersonid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
				$contactperson = $contactpersonId === false
					? null
					: $contactpersonDb->getByIdForUpdate((int)$contactpersonId);

				if (
					!$contactperson
					|| (int)$contactperson['parentid'] !== (int)$contactId
					|| (string)$contactperson['module'] !== 'contacts'
					|| (string)$contactperson['controller'] !== 'contact'
				) {
					throw new DomainException('Invalid contact person assignment.');
				}
			}

			$emailDb->updateById((int)$emailId, [
				'parentid' => (int)$contactpersonId,
				'module' => 'contacts',
				'controller' => 'contactperson',
			]);

			$updatedEmail = $emailDb->getById((int)$emailId);

			if (
				!$updatedEmail
				|| (int)$updatedEmail['id'] !== (int)$emailId
				|| (int)$updatedEmail['parentid'] !== (int)$contactpersonId
				|| (string)$updatedEmail['controller'] !== 'contactperson'
			) {
				throw new RuntimeException('Email assignment could not be verified.');
			}

			$adapter->commit();
		} catch (DomainException $e) {
			$adapter->rollBack();
			return $this->assignmentError('MESSAGES_EMAIL_CONTACTPERSON_ASSIGNMENT_INVALID');
		} catch (Exception $e) {
			$adapter->rollBack();
			return $this->assignmentError('MESSAGES_EMAIL_CONTACTPERSON_ASSIGNMENT_FAILED');
		}

		return $this->_helper->json([
			'ok' => true,
			'emailid' => (int)$emailId,
			'contactpersonid' => (int)$contactpersonId,
		]);
	}

	private function getAssignmentContactpersonData(array $post): array
	{
		$fields = ['salutation', 'title', 'firstname', 'lastname', 'position', 'department'];
		$data = array_intersect_key($post, array_flip($fields));
		$data['salutation'] = (string)($data['salutation'] ?? '0');

		if (!in_array($data['salutation'], ['0', 'Herr', 'Frau'], true)) {
			throw new InvalidArgumentException('Invalid salutation.');
		}

		$form = new Contacts_Form_Contactperson();

		if (trim((string)($data['lastname'] ?? '')) === '' || !$form->isValidPartial($data)) {
			throw new InvalidArgumentException('Invalid contact person.');
		}

		return $form->getFilteredValuesPartial($data);
	}

	private function getContactClientId(): int
	{
		$client = Zend_Registry::get('Client');
		$clientId = !empty($client['parentid'])
			? (int)($client['modules']['contacts'] ?? 0)
			: (int)$client['id'];

		if ($clientId <= 0) {
			throw new RuntimeException('Contact client context is missing.');
		}

		return $clientId;
	}

	private function assignmentError(string $message)
	{
		return $this->_helper->json([
			'ok' => false,
			'message' => $this->view->translate($message),
		]);
	}

	public function indexAction()
	{
		if ($this->getRequest()->isPost()) {
			$this->disableLayout();
		}

		$toolbar = new Contacts_Form_Toolbar();

		$options = $this->_helper->Options->getOptions(
			$toolbar
		);

		$params = $this->_helper->Params->getParams(
			$toolbar,
			$options
		);

		$request = $this->getRequest();

		$params['contactid'] = $this->_getParam(
			'contactid',
			0
		);

		$params['module'] = $request->getPost('module', $request->getQuery('module', ''));
		$params['controller'] = $request->getPost('controller', $request->getQuery('controller', ''));
		$params['documentid'] = $request->getPost('documentid', $request->getQuery('documentid', 0));

		$get = new Contacts_Model_Get();

		// The history of a contact or object merges sent and assigned mailbox messages, with search, date range and pages.
		if ((int)$params['documentid'] > 0 || (int)$params['contactid'] > 0) {
			$query = static fn(string $name) => is_string($request->getParam($name)) ? $request->getParam($name) : null;
			$this->view->history = $get->communication(['page' => $query('page'), 'from' => $query('from'), 'to' => $query('to'), 'keyword' => $query('historyq') ?? ''] + $params);
			$this->view->historyFilter = ['historyq' => (string)$query('historyq'), 'from' => (string)$query('from'), 'to' => (string)$query('to')];
			$this->view->historyOrigin = $get->historyOrigin($params);
			// Messages of the user's mailboxes that can be assigned to this object from here (POST /mail/index/link).
			$this->view->assignQuery = (string)$query('assignq');
			$this->view->candidates = $this->view->historyOrigin && $this->view->assignQuery !== '' ? (new Mail_Service_Links())->candidates(
				['type' => strstr($this->view->historyOrigin, ':', true), 'id' => (int)substr(strrchr($this->view->historyOrigin, ':'), 1)], $this->view->assignQuery) : null;
			$this->view->zone = new DateTimeZone(date_default_timezone_get());
			$emailMessages = $this->view->history['rows'];
		} else {
			$emailMessages = $get->emailmessages($params, $options);
		}

		foreach ($emailMessages as $id => $emailMessage) {
			if (($emailMessage['source'] ?? 'sent') !== 'sent') continue;
			if (!empty($emailMessage['documentid'])) {
				$emailMessages[$id]['url']
					= $this->_helper->Directory->getUrl(
						$emailMessage['documentid']
					);
			} elseif (!empty($emailMessage['contactid'])) {
				$emailMessages[$id]['url']
					= $this->_helper->Directory->getUrl(
						$emailMessage['contactid']
					);
			}
		}

		$userDb = new Users_Model_DbTable_User();

		$this->view->users = $userDb->getUsers();
		$this->view->emailmessages = $emailMessages;
		$this->view->options = $options;
		$this->view->toolbar = $toolbar;
		$this->view->messages
			= $this->_flashMessenger->getMessages();
	}

	public function searchAction()
	{
		$type = (string)$this->_getParam(
			'type',
			'index'
		);

		$this->_helper->viewRenderer->setRender($type);
		$this->disableLayout();

		$toolbar = new Contacts_Form_Toolbar();

		$options = $this->_helper->Options->getOptions(
			$toolbar
		);

		$params = $this->_helper->Params->getParams(
			$toolbar,
			$options
		);

		$request = $this->getRequest();

		$params['contactid'] = $this->_getParam(
			'contactid',
			0
		);

		$params['module'] = $request->getPost('module', $request->getQuery('module', ''));
		$params['controller'] = $request->getPost('controller', $request->getQuery('controller', ''));
		$params['documentid'] = $request->getPost('documentid', $request->getQuery('documentid', 0));

		$get = new Contacts_Model_Get();

		$emailMessages = $get->emailmessages(
			$params,
			$options
		);

		foreach ($emailMessages as $id => $emailMessage) {
			$documentId = (int)(
				$emailMessage['documentid'] ?? 0
			);

			if ($documentId > 0) {
				$emailMessages[$id]['url']
					= $this->_helper->Directory->getUrl(
						$documentId
					);
			}
		}

		$userDb = new Users_Model_DbTable_User();

		$this->view->users = $userDb->getUsers();
		$this->view->emailmessages = $emailMessages;
		$this->view->options = $options;
		$this->view->toolbar = $toolbar;
		$this->view->messages
			= $this->_flashMessenger->getMessages();
	}

	public function sendAction()
	{
		$this->disableView();

		try {
			$result = $this->_helper->Email->sendEmail(
				'contacts',
				'contact',
				'contact'
			);

			if(empty($result['ok'])) {
				return $this->_helper->json([
					'ok' => false,
					'message' => !empty($result['blocked']) ? $result['blockreason'] : 'send_failed',
					'blocked' => !empty($result['blocked']),
				]);
			}
		} catch (Exception $e) {
			error_log('Email send action failed: ' . $e->getMessage());
			// A missing or no longer authorized SMTP password is shown with what the user has to do.
			$smtp = str_starts_with($e->getMessage(), 'MESSAGES_SMTP_');
			return $this->_helper->json([
				'ok' => false,
				'message' => $smtp ? $e->getMessage() : 'send_failed',
			] + ($smtp ? ['blocked' => true] : []));
		}

		return $this->_helper->json([
			'ok' => true,
		]);
	}
}
