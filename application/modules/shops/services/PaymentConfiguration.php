<?php

class Shops_Service_PaymentConfiguration
{
	public const KINDS = ['prepayment', 'pickup', 'invoice'];
	private Zend_Db_Adapter_Abstract $db;
	private Shops_Service_ShippingConfiguration $scope;

	public function __construct()
	{
		$this->db = Zend_Db_Table::getDefaultAdapter();
		$this->scope = new Shops_Service_ShippingConfiguration();
	}

	public function missingSchema(): array
	{
		$required = ['shop' => ['paymentconfigured'],
			'shoppaymentmethod' => ['id', 'clientid', 'shopid', 'kind', 'title', 'active', 'audience', 'deliveryallowed', 'pickupallowed', 'instructions', 'payee', 'iban', 'paymentreference', 'due_days', 'paymentmethodid', 'erpclientid', 'ordering', 'created', 'createdby', 'modified', 'modifiedby', 'deleted'],
			'shoppaymentcredit' => ['id', 'clientid', 'shopid', 'contactclientid', 'contactid', 'active', 'due_days', 'created', 'createdby', 'modified', 'modifiedby']];
		$columns = [];
		foreach ($this->db->fetchAll($this->db->select()->from('information_schema.COLUMNS', ['TABLE_NAME', 'COLUMN_NAME'])->where('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME IN (?)', array_keys($required))) as $row) $columns[$row['TABLE_NAME']][] = $row['COLUMN_NAME'];
		$missing = [];
		foreach ($required as $table => $fields) foreach (array_diff($fields, $columns[$table] ?? []) as $field) $missing[] = $table . '.' . $field;
		return $missing;
	}

	private function shop(int $id, bool $lock = false): array
	{
		$this->scope->requireAdmin();
		$shop = $this->db->fetchRow($this->db->select()->from('shop')->where('id = ?', $id)->where('clientid = ?', $this->scope->owner())->where('deleted = 0')->forUpdate($lock));
		if (!$shop) throw new DomainException('Not found', 404);
		return $shop;
	}

	private function records(array $shop, string $table): array
	{
		return $this->db->fetchAll($this->db->select()->from($table)->where('clientid = ?', $shop['clientid'])->where('shopid = ?', $shop['id'])->order('id'));
	}

	public function administration(int $id): array
	{
		$shop = $this->shop($id); $missing = $this->missingSchema();
		$creditAccess = (new DEEC_Permission(Zend_Registry::get('User')))->hasPermission('contacts', 'contact', 'view');
		$credits = $missing || !$creditAccess ? [] : array_values(array_filter($this->records($shop, 'shoppaymentcredit'), fn(array $row): bool => (int)$row['contactclientid'] === $this->scope->owner('contacts')));
		return ['shop' => $shop, 'missing' => $missing, 'methods' => $missing ? [] : $this->records($shop, 'shoppaymentmethod'),
			'credits' => $credits, 'creditAccess' => $creditAccess];
	}

	public function erpOptions(): array
	{
		$this->scope->requireAdmin();
		return $this->db->fetchPairs($this->db->select()->from('paymentmethod', ['id', 'title'])->where('clientid = ?', $this->scope->owner('sales'))->where('deleted = 0')->order(['ordering', 'id']));
	}

	private function erpMethod(array $method, int $owner): ?array
	{
		$row = $this->db->fetchRow($this->db->select()->from('paymentmethod', ['id', 'clientid', 'title'])->where('id = ?', (int)($method['paymentmethodid'] ?? 0))->where('clientid = ?', $owner)->where('deleted = 0'));
		return $row && trim((string)$row['title']) !== '' ? $row : null;
	}

	private static function flag($value): int
	{
		if (!in_array($value, [0, 1, '0', '1'], true)) throw new DomainException('PAYMENT_INVALID');
		return (int)$value;
	}

	private static function integer($value, int $min, int $max): int
	{
		$result = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
		if ($result === false) throw new DomainException('PAYMENT_INVALID');
		return $result;
	}

	private static function text($value, int $max): string
	{
		if (!is_string($value) || mb_strlen($value) > $max || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) throw new DomainException('PAYMENT_INVALID');
		return trim($value);
	}

	private function validateMethod(array $row, array $shop, int $erpOwner): void
	{
		if (!in_array($row['kind'], self::KINDS, true) || !in_array($row['audience'], ['guest', 'verified'], true)
			|| ($row['kind'] === 'invoice' && $row['audience'] !== 'verified')
			|| ($row['kind'] === 'pickup' && (!empty($row['deliveryallowed']) || empty($row['pickupallowed'])))
			|| (!$row['deliveryallowed'] && !$row['pickupallowed'])) throw new DomainException('PAYMENT_INVALID');
		if ($row['kind'] === 'invoice') self::integer($row['due_days'], 1, 365);
		elseif ($row['due_days'] !== null) throw new DomainException('PAYMENT_INVALID');
		if ($row['active'] && (trim((string)$row['title']) === '' || !$this->erpMethod($row, $erpOwner))) throw new DomainException('PAYMENT_ERP_REQUIRED');
		if ($row['active'] && $row['kind'] === 'prepayment' && (trim((string)$row['instructions']) === '' || trim((string)$row['payee']) === '' || trim((string)$row['paymentreference']) === '' || !(new Zend_Validate_Iban())->setLocale(false)->isValid($row['iban']))) throw new DomainException('PAYMENT_INSTRUCTIONS_REQUIRED');
		if ($row['active'] && $row['pickupallowed'] && empty($shop['pickupenabled'])) throw new DomainException('PAYMENT_PICKUP_DISABLED');
	}

	public function save(int $shopId, string $kind, int $id, array $input): int
	{
		$this->scope->requireAdmin();
		$this->db->beginTransaction();
		try {
			$shop = $this->shop($shopId, true);
			if ($this->missingSchema()) throw new DomainException('PAYMENT_SCHEMA_MISSING');
			$allowed = ['settings' => ['paymentconfigured'], 'methods' => ['kind', 'title', 'active', 'audience', 'deliveryallowed', 'pickupallowed', 'instructions', 'payee', 'iban', 'paymentreference', 'due_days', 'paymentmethodid', 'ordering'], 'credits' => ['contactid', 'active', 'due_days']];
			if (!isset($allowed[$kind]) || array_diff(array_keys($input), $allowed[$kind])) throw new DomainException('PAYMENT_INVALID');
			$user = Zend_Registry::get('User'); $stamp = ['modified' => date('Y-m-d H:i:s'), 'modifiedby' => (int)$user['id']];
			if ($kind === 'settings') {
				$this->db->update('shop', ['paymentconfigured' => self::flag($input['paymentconfigured'] ?? 0)] + $stamp, ['id = ?' => $shopId, 'clientid = ?' => $shop['clientid']]);
			} else {
				$table = $kind === 'methods' ? 'shoppaymentmethod' : 'shoppaymentcredit';
				$old = $id ? $this->db->fetchRow($this->db->select()->from($table)->where('id = ?', $id)->where('clientid = ?', $shop['clientid'])->where('shopid = ?', $shopId)) : null;
				if ($id && !$old) throw new DomainException('Not found', 404);
				if ($kind === 'methods') {
					$row = ['kind' => self::text($input['kind'] ?? '', 32), 'title' => self::text($input['title'] ?? '', 255), 'active' => self::flag($input['active'] ?? 0),
						'payee' => self::text($input['payee'] ?? '', 255), 'iban' => strtoupper(str_replace(' ', '', self::text($input['iban'] ?? '', 42))), 'paymentreference' => self::text($input['paymentreference'] ?? '', 255),
						'audience' => self::text($input['audience'] ?? 'guest', 16), 'instructions' => self::text($input['instructions'] ?? '', 8000),
						'deliveryallowed' => self::flag($input['deliveryallowed'] ?? 0), 'pickupallowed' => self::flag($input['pickupallowed'] ?? 0),
						'ordering' => self::integer($input['ordering'] ?? 0, 0, 1000000), 'paymentmethodid' => self::integer(($input['paymentmethodid'] ?? '') ?: 0, 0, 2147483647),
						'erpclientid' => $this->scope->owner('sales'), 'due_days' => ($input['due_days'] ?? '') === '' ? null : self::integer($input['due_days'], 1, 365)];
					$this->validateMethod($row, $shop, $this->scope->owner('sales'));
				} else {
					if (!(new DEEC_Permission($user))->hasPermission('contacts', 'contact', 'view')) throw new DomainException('Forbidden', 403);
					$contactId = self::integer($input['contactid'] ?? 0, 1, 2147483647); $contactOwner = $this->scope->owner('contacts');
					$contact = (new Contacts_Model_DbTable_Contact())->setClientId($contactOwner)->getByIdForUpdate($contactId);
					if (!$contact && (!$old || !empty($input['active']))) throw new DomainException('PAYMENT_CONTACT_INVALID');
					$duplicate = $this->db->fetchOne($this->db->select()->from('shoppaymentcredit', ['id'])->where('clientid = ?', $shop['clientid'])->where('shopid = ?', $shopId)->where('contactclientid = ?', $contactOwner)->where('contactid = ?', $contactId)->where('id <> ?', $id));
					if ($duplicate) throw new DomainException('PAYMENT_CREDIT_EXISTS');
					$row = ['contactid' => $contactId, 'contactclientid' => $contactOwner, 'active' => self::flag($input['active'] ?? 0), 'due_days' => ($input['due_days'] ?? '') === '' ? null : self::integer($input['due_days'], 1, 365)];
					if ($old && ((int)$old['contactid'] !== $contactId || (int)$old['contactclientid'] !== $contactOwner)) throw new DomainException('PAYMENT_CONTACT_INVALID');
				}
				if ($id) $this->db->update($table, $row + $stamp, ['id = ?' => $id, 'clientid = ?' => $shop['clientid'], 'shopid = ?' => $shopId]);
				else { $this->db->insert($table, $row + ['clientid' => $shop['clientid'], 'shopid' => $shopId, 'created' => $stamp['modified'], 'createdby' => (int)$user['id']]); $id = (int)$this->db->lastInsertId(); }
				$this->db->update('shop', $stamp, ['id = ?' => $shopId, 'clientid = ?' => $shop['clientid']]);
			}
			$this->db->commit(); return $id;
		} catch (Throwable $e) { $this->db->rollBack(); throw $e; }
	}

	/** No public customer authentication exists. ERP login and email matches are not buyer identities. */
	public function checkout(): array
	{
		$context = Zend_Registry::isRegistered('SiteContext') ? Zend_Registry::get('SiteContext') : null;
		if (!$context instanceof DEEC_Site_Context || !$context->hasFeature('checkout') || !$context->hasFeature('cart')) throw new DomainException('Forbidden', 403);
		$shop = $this->db->fetchRow($this->db->select()->from('shop')->where('id = ?', $context->getSiteId())->where('clientid = ?', $context->getClientId())->where('deleted = 0')->where('checkoutenabled = 1'));
		if (!$shop) throw new DomainException('Not found', 404);
		$base = ['version' => 1, 'clientid' => (int)$shop['clientid'], 'shopid' => (int)$shop['id'], 'identity' => null, 'payment_status' => 'unconfirmed'];
		if (empty($shop['paymentconfigured'])) return $base + ['status' => 'legacy', 'methods' => [], 'configuration_hash' => hash('sha256', 'legacy')];
		$missing = $this->missingSchema(); $methods = [];
		if (!$missing) foreach ($this->records($shop, 'shoppaymentmethod') as $row) {
			if (!$row['active'] || $row['deleted'] || $row['audience'] !== 'guest' || $row['kind'] === 'invoice') continue;
			try { $this->validateMethod($row, $shop, (int)$row['erpclientid']); } catch (DomainException $e) { continue; }
			$erp = $this->erpMethod($row, (int)$row['erpclientid']);
			$methods[] = ['id' => (int)$row['id'], 'kind' => $row['kind'], 'title' => $row['title'], 'instructions' => $row['instructions'], 'payee' => $row['payee'], 'iban' => $row['iban'], 'paymentreference' => $row['paymentreference'], 'due_days' => $row['due_days'],
				'deliveryallowed' => (bool)$row['deliveryallowed'], 'pickupallowed' => (bool)$row['pickupallowed'], 'ordering' => (int)$row['ordering'],
				'erp' => ['id' => (int)$erp['id'], 'clientid' => (int)$erp['clientid'], 'title' => $erp['title']], 'approved_at' => $row['modified'] ?: $row['created']];
		}
		usort($methods, static fn(array $a, array $b): int => ($a['ordering'] <=> $b['ordering']) ?: ($a['id'] <=> $b['id']));
		return $base + ['status' => $missing ? 'unavailable' : 'configured', 'methods' => $methods, 'configuration_hash' => hash('sha256', json_encode([$missing, $methods], JSON_THROW_ON_ERROR))];
	}

	public static function select(array $config, $id, string $shipping): array
	{
		$methods = $config['methods']; unset($config['methods']);
		$config['shippingmethod'] = $shipping; $config['selected'] = null;
		if (!is_scalar($id) || !in_array($shipping, ['delivery', 'pickup'], true)) { $config['status'] = 'unavailable'; return $config; }
		$id = (string)$id;
		if ($config['status'] === 'legacy') { if ($id !== '') $config['status'] = 'unavailable'; return $config; }
		$available = array_values(array_filter($methods, static fn(array $row): bool => $row[$shipping . 'allowed']));
		if ($id === '' && count($available) === 1) $id = (string)$available[0]['id'];
		foreach ($available as $method) if ((string)$method['id'] === $id) { $config['selected'] = $method; $config['status'] = 'ready'; return $config; }
		$config['status'] = $id === '' && $available ? 'selection_required' : 'unavailable';
		return $config;
	}

	public static function snapshotValid(array $payment, array $order, array $snapshot): bool
	{
		if (($payment['version'] ?? null) !== 1 || ($payment['clientid'] ?? null) !== (int)$order['clientid'] || ($payment['shopid'] ?? null) !== (int)$order['shopid']
			|| !array_key_exists('identity', $payment) || $payment['identity'] !== null || ($payment['payment_status'] ?? '') !== 'unconfirmed'
			|| ($payment['shippingmethod'] ?? '') !== ($snapshot['freight']['destination']['method'] ?? '') || !is_string($payment['configuration_hash'] ?? null)) return false;
		if (($payment['status'] ?? '') === 'legacy') return array_key_exists('selected', $payment) && $payment['selected'] === null;
		$row = $payment['selected'] ?? [];
		if (!is_array($row) || !is_array($row['erp'] ?? null)) return false;
		return ($payment['status'] ?? '') === 'ready' && in_array($row['kind'] ?? '', ['prepayment', 'pickup'], true)
			&& ($row[$payment['shippingmethod'] . 'allowed'] ?? false) === true && ($row['kind'] !== 'pickup' || $payment['shippingmethod'] === 'pickup')
			&& is_int($row['id'] ?? null) && $row['id'] > 0 && is_string($row['title'] ?? null) && trim($row['title']) !== ''
			&& is_string($row['instructions'] ?? null) && ($row['kind'] !== 'prepayment' || (trim($row['instructions']) !== '' && is_string($row['payee'] ?? null) && trim($row['payee']) !== '' && is_string($row['paymentreference'] ?? null) && trim($row['paymentreference']) !== '' && (new Zend_Validate_Iban())->setLocale(false)->isValid($row['iban'] ?? '')))
			&& array_key_exists('due_days', $row) && $row['due_days'] === null && is_int($row['erp']['id'] ?? null) && $row['erp']['id'] > 0
			&& is_int($row['erp']['clientid'] ?? null) && $row['erp']['clientid'] > 0 && is_string($row['erp']['title'] ?? null) && trim($row['erp']['title']) !== '';
	}

	public function readiness(int $shopId): array
	{
		$shop = $this->shop($shopId);
		if (empty($shop['paymentconfigured'])) return ['legacy' => true, 'missing' => [], 'invalid' => [], 'delivery' => false, 'pickup' => false, 'identity' => false];
		$missing = $this->missingSchema(); $result = ['legacy' => false, 'missing' => $missing, 'invalid' => [], 'delivery' => false, 'pickup' => false, 'identity' => false];
		if ($missing) return $result;
		foreach ($this->records($shop, 'shoppaymentmethod') as $row) {
			if (!$row['active'] || $row['deleted']) continue;
			try { $this->validateMethod($row, $shop, (int)$row['erpclientid']); }
			catch (DomainException $e) { $result['invalid'][] = '#' . $row['id'] . ': ' . $e->getMessage(); continue; }
			if ($row['kind'] === 'invoice' || $row['audience'] === 'verified') { $result['identity'] = true; continue; }
			foreach (['delivery', 'pickup'] as $method) if ($row[$method . 'allowed']) $result[$method] = true;
		}
		return $result;
	}

	public function manualInvoice(array $order, array $contact, int $salesOwner, int $contactOwner): array
	{
		$user = Zend_Registry::get('User'); $permission = new DEEC_Permission($user);
		if ((int)$order['clientid'] !== $this->scope->owner() || $salesOwner !== $this->scope->owner('sales') || $contactOwner !== $this->scope->owner('contacts') || !Zend_Auth::getInstance()->hasIdentity() || !$permission->hasPermission('sales', 'salesorder', 'view') || !$permission->hasPermission('sales', 'salesorder', 'edit') || !$permission->hasPermission('sales', 'salesorder', 'add') || !$permission->hasPermission('contacts', 'contact', 'view')) throw new DomainException('Forbidden', 403);
		if ($this->missingSchema()) throw new DomainException('PAYMENT_SCHEMA_MISSING');
		$shop = $this->db->fetchRow($this->db->select()->from('shop')->where('id = ?', $order['shopid'])->where('clientid = ?', $order['clientid'])->where('deleted = 0')->forUpdate());
		if (!$shop || empty($shop['paymentconfigured'])) throw new DomainException('PAYMENT_CREDIT_DENIED');
		$credit = $this->db->fetchRow($this->db->select()->from('shoppaymentcredit')->where('clientid = ?', $order['clientid'])->where('shopid = ?', $order['shopid'])
			->where('contactclientid = ?', $contactOwner)->where('contactid = ?', $contact['id'])->where('active = 1')->forUpdate());
		if (!$credit || (int)$contact['clientid'] !== $contactOwner || !empty($contact['deleted'])) throw new DomainException('PAYMENT_CREDIT_DENIED');
		if ($credit['due_days'] !== null) self::integer($credit['due_days'], 1, 365);
		$method = Shops_Service_OrderSnapshot::decode($order['snapshot'])['freight']['destination']['method'] ?? 'delivery';
		$methods = array_values(array_filter($this->records($shop, 'shoppaymentmethod'), static fn(array $row): bool => $row['kind'] === 'invoice' && $row['active'] && !$row['deleted'] && !empty($row[$method . 'allowed'])));
		if (count($methods) !== 1) throw new DomainException('PAYMENT_CREDIT_DENIED');
		$row = $methods[0];
		$this->validateMethod($row, $shop, $salesOwner); $erp = $this->erpMethod($row, $salesOwner);
		return ['title' => $row['title'], 'erp' => $erp, 'instructions' => $row['instructions'], 'due_days' => (int)($credit['due_days'] ?? $row['due_days']), 'creditid' => (int)$credit['id'], 'approved_at' => $credit['modified'] ?: $credit['created']];
	}
}
