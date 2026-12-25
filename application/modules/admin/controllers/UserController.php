<?php

class Admin_UserController extends DEEC_Controller_AdminAction
{
	// Active operators of the installation during an operator's deletion (beforeDeleteTransaction()).
	private ?int $operators = null;

	protected function buildIndexView(): void
	{
		$this->buildListView([
			'viewKey' => 'users',
			'list' => 'Admin_Model_List_Users',
			'entity' => Admin_Model_Entity_User::listConfig(),
		]);
	}

	protected function prepareEditRow(array $row): array
	{
		$row['password'] = '';

		return $row;
	}

	protected function getEditForm(): array
	{
		$form = parent::getEditForm();
		// The home tenants an administrator may assign are those Admin_Model_DbTable_User accepts.
		$form['form']->addOptions('clientid', (new Application_Model_DbTable_Client())->getAdministeredClients(), 'replace');
		return $form;
	}

	protected function buildEditViewModel(int $id, array $row): array
	{
		$permissionDb = new Admin_Model_DbTable_Permission();
		$permission = $permissionDb->getByUserId($id);

		return [
			'permission' => $permission
				? $this->decodePermissions($permission)
				: null,
			'permissionModules' => $this->getPermissionModules(),
		];
	}

	protected function getCreateData(): array
	{
		return [
			'username' => 'new-user-' . date('YmdHis'),
			'password' => password_hash(
				bin2hex(random_bytes(16)),
				PASSWORD_DEFAULT
			),
			'email' => '',
			'activated' => 0,
		];
	}

	protected function afterCreate(int $id, array $data): void
	{
		$permissions = [
			'userid' => $id,
		];

		foreach ($this->getDefaultPermissions() as $module => $controllers) {
			$permissions[$module] = json_encode($controllers);
		}

		$permissionDb = new Admin_Model_DbTable_Permission();
		$permissionDb->create($permissions);
	}

	/**
	 * An account of the installation's operator is opened and changed by an operator only: otherwise the administrator of a
	 * tenant could set its password, activate it or move it and act as operator, or hold its edit lock.
	 */
	protected function beforeEdit(array $row)
	{
		if (!DEEC_SystemOperator::marked($row) || DEEC_SystemOperator::allowed()) return null;
		if ($this->getRequest()->isXmlHttpRequest()) return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_USER_OPERATOR_PROTECTED']);
		$this->_flashMessenger->addMessage('MESSAGES_USER_OPERATOR_PROTECTED');
		return $this->_helper->redirector->gotoSimple('index', 'user');
	}

	protected function beforeEditSave(array $values, array $row): array {
		// The installation keeps an active operator: the last one cannot be deactivated (locking read against a parallel change).
		if (array_key_exists('activated', $values) && !(int)$values['activated'] && DEEC_SystemOperator::account($row)
			&& DEEC_SystemOperator::count($this->getDb()->getAdapter(), true) <= 1) throw new DomainException('MESSAGES_USER_LAST_OPERATOR');

		// The login finds an account by its user name (case ignored): a changed name no other account may have. An
		// unchanged one stays saveable, also where earlier data has it twice. The locking read (in the transaction of the
		// save) makes a concurrent change of another account to the same name wait and then see it.
		$username = trim((string)($values['username'] ?? ''));
		if ($username !== '' && $username !== trim((string)$row['username'])
			&& $this->getDb()->getAdapter()->fetchOne('SELECT 1 FROM user WHERE username = ? AND id <> ? AND deleted = 0 FOR UPDATE', [$username, (int)$row['id']]))
			throw new DomainException('MESSAGES_USER_USERNAME_TAKEN');

		if (array_key_exists('password', $values)) {
			// Passwords are taken exactly as entered, without the trimming of text fields; an empty field keeps the current password.
			$raw = $this->getRequest()->getPost('password');
			$password = is_string($raw) ? $raw : (string)$values['password'];

			if ($password === '') {
				unset($values['password']);
			} else {
				$error = DEEC_Password::policyError($password, [
					$values['username'] ?? $row['username'] ?? '',
					$values['email'] ?? $row['email'] ?? '',
					$values['name'] ?? $row['name'] ?? '',
				]);
				if ($error) throw new DomainException($error);
				$values['password'] = DEEC_Password::hash($password);
			}
		}

		return $values;
	}

	/**
	 * An account deactivated or moved to another home tenant ends its checks of existing messages there, in this
	 * transaction. A moved account takes its permissions along, so that its new tenant manages them; its mailbox
	 * memberships belong to the mailboxes of the previous tenant and stay there.
	 */
	protected function afterEditSave(int $id, array $values, array $oldRow): void
	{
		$deactivated = array_key_exists('activated', $values) && !(int)$values['activated'] && (int)$oldRow['activated'];
		$moved = $this->moved($values, $oldRow);
		if ($deactivated || $moved) Mail_Service_Ai::revoke($this->getDb()->getAdapter(), (int)$oldRow['clientid'], $id, null, (int)$this->_user['id']);
		if ($moved) $this->getDb()->getAdapter()->update('permission', ['clientid' => (int)$values['clientid']], ['userid = ?' => $id, 'clientid = ?' => (int)$oldRow['clientid']]);
	}

	// After the commit, an administrator who set their own password stays logged in; the account's other sessions end.
	protected function afterEditCommit(int $id, array $values): void
	{
		if (isset($values['password']) && $id === (int)$this->_user['id']) DEEC_Session::passwordChanged($values['password']);
	}

	// A moved account is no longer listed here: back to the list, which names its new home tenant.
	protected function sendUnavailableAfterSave(int $id, array $values, array $row)
	{
		if (!$this->moved($values, $row)) return parent::sendUnavailableAfterSave($id, $values, $row);
		$clients = (new Application_Model_DbTable_Client())->getAdministeredClients();
		$this->_flashMessenger->addMessage(['type' => 'success', 'message' => sprintf($this->view->translate('MESSAGES_USER_MOVED_%s'), $clients[(int)$values['clientid']] ?? '')]);
		if (!$this->getRequest()->isXmlHttpRequest()) return $this->_helper->redirector->gotoSimple('index', 'user');
		return $this->_helper->json(['ok' => true, 'id' => $id, 'redirect' => $this->_helper->url->simple('index', 'user')]);
	}

	private function moved(array $values, array $row): bool
	{
		return isset($values['clientid']) && (int)$values['clientid'] !== (int)$row['clientid'];
	}

	protected function isPublicUrlError(string $message): bool
	{
		return str_starts_with($message, 'MESSAGES_PASSWORD_') || in_array($message, ['MESSAGES_USER_CLIENT_INVALID', 'MESSAGES_USER_USERNAME_TAKEN', 'MESSAGES_USER_LAST_OPERATOR'], true) || parent::isPublicUrlError($message);
	}

	protected function sendSaveResponse(?int $id = null, array $values = [], array $display = [])
	{
		// The stored hash never goes back to the page.
		return parent::sendSaveResponse($id, array_diff_key($values, ['password' => true]), array_diff_key($display, ['password' => true]));
	}

	protected function afterCopy(int $oldId, int $newId, array $oldRow, array $newRow): void
	{
		$permissionDb = new Admin_Model_DbTable_Permission();
		$permission = $permissionDb->getByUserId($oldId);

		if (!$permission) {
			return;
		}

		$newPermissionId = $permissionDb->copyById(
			(int)$permission['id']
		);

		$permissionDb->updateById(
			$newPermissionId,
			[
				'userid' => $newId,
			]
		);
	}

	protected function canDeleteRow(array $row): bool
	{
		if ((int)$row['id'] === (int)$this->_user['id']) {
			$this->_flashMessenger->addMessage('MESSAGES_OWN_USER_CAN_NOT_BE_DELETED');
			return false;
		}
		if (DEEC_SystemOperator::marked($row) && !DEEC_SystemOperator::allowed()) {
			$this->_flashMessenger->addMessage('MESSAGES_USER_OPERATOR_PROTECTED');
			return false;
		}

		return true;
	}

	/**
	 * The installation keeps an active operator, also when operators delete each other at the same time: an operator's
	 * deletion counts the active operators with a locking read before it locks the rows, as the deactivation does
	 * (beforeEditSave), so a parallel deletion or deactivation waits and then counts anew. Only operators delete them.
	 */
	protected function beforeDeleteTransaction(): void
	{
		$this->operators = DEEC_SystemOperator::allowed() ? DEEC_SystemOperator::count($this->getDb()->getAdapter(), true) : null;
	}

	protected function getDeleteBlockReason(array $row): ?string
	{
		$reason = parent::getDeleteBlockReason($row);
		if ($reason === null && DEEC_SystemOperator::account($row) && $this->operators !== null && $this->operators <= 1) return 'MESSAGES_USER_LAST_OPERATOR';
		return $reason;
	}

	protected function beforeDelete(int $id, array $row): void
	{
		if (DEEC_SystemOperator::account($row) && $this->operators !== null) $this->operators--;
	}

	protected function afterDelete(int $id, array $row): void
	{
		// A deleted account ends its AI checks, in the deletion's transaction.
		Mail_Service_Ai::revoke($this->getDb()->getAdapter(), (int)$row['clientid'], $id, null, (int)$this->_user['id']);
		$permissionDb = new Admin_Model_DbTable_Permission();
		$permission = $permissionDb->getByUserId($id);

		if (!$permission) {
			return;
		}

		$permissionDb->deleteById(
			(int)$permission['id']
		);
	}

	private function getDefaultPermissions(): array
	{
		return [
			'default' => [
				'index' => ['view'],
				'comment' => ['add', 'edit', 'view', 'delete'],
			],
			'calendar' => [
				'index' => ['add', 'edit', 'view', 'delete'],
			],
			'contacts' => [
				'contact' => ['add', 'edit', 'view', 'delete'],
				'email' => ['add', 'edit', 'view', 'delete'],
			],
			'items' => [
				'item' => ['add', 'edit', 'view', 'delete'],
				'ledger' => ['add', 'edit', 'view', 'delete'],
				'pricerule' => ['add', 'edit', 'view', 'delete'],
				// Purchase prices are granted explicitly.
				'purchaseprice' => [],
			],
			'processes' => [
				'process' => ['add', 'edit', 'view', 'delete'],
			],
			'purchases' => [
				'quoterequest' => ['add', 'edit', 'view', 'delete'],
				'purchaseorder' => ['add', 'edit', 'view', 'delete'],
			],
			'sales' => [
				'quote' => ['add', 'edit', 'view', 'delete'],
				'salesorder' => ['add', 'edit', 'view', 'delete'],
				'deliveryorder' => ['add', 'edit', 'view', 'delete'],
				'invoice' => ['add', 'edit', 'view', 'delete'],
				'creditnote' => ['add', 'edit', 'view', 'delete'],
				'reminder' => ['add', 'edit', 'view', 'delete'],
			],
			'statistics' => [
				'turnover' => ['view'],
				'customer' => ['view'],
				'quote' => ['view'],
			],
		];
	}

	private function decodePermissions(array $permission): array
	{
		foreach ($this->getPermissionModules() as $module) {
			$decoded = json_decode(
				(string)($permission[$module] ?? ''),
				true
			);

			$permission[$module] = is_array($decoded)
				? $decoded
				: [];
		}

		return $permission;
	}

	private function getPermissionModules(): array
	{
		return [
			'default',
			'calendar',
			'contacts',
			'items',
			'mail',
			'processes',
			'purchases',
			'sales',
			'statistics',
		];
	}
}
