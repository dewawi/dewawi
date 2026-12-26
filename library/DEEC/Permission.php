<?php

class DEEC_Permission
{
	private const DOCUMENTS = [
		'sales' => ['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'reminder'],
		'purchases' => ['quoterequest', 'purchaseorder'],
	];

	/**
	 * Selected tenant and authenticated user, only while the selected tenant is the active account's own tenant (read now
	 * from the database): functions of the home tenant (documents, mail) are never used through tenant switching. The
	 * selected tenant, not the owner of a module's data: on the contact and item pages of a child tenant, whose 'id' is
	 * its parent (Application_Model_DbTable_Client::modules()), the user keeps the own mail and documents.
	 * @return array{0: int, 1: int}|null
	 */
	public static function home(): ?array
	{
		$user = Zend_Registry::isRegistered('User') ? Zend_Registry::get('User') : [];
		$client = Zend_Registry::isRegistered('Client') ? Zend_Registry::get('Client') : [];
		if (!Zend_Auth::getInstance()->hasIdentity() || empty($user['id']) || empty($user['clientid']) || (int)$user['clientid'] !== (int)($client['selected'] ?? $client['id'] ?? 0)) return null;
		$db = Zend_Db_Table::getDefaultAdapter();
		if (!$db || (int)$db->fetchOne('SELECT clientid FROM user WHERE id = ? AND activated = 1 AND deleted = 0', [(int)$user['id']]) !== (int)$user['clientid']) return null;
		return [(int)$user['clientid'], (int)$user['id']];
	}

	/**
	 * Whether the signed-in user may view or edit the purchase data of items: cost price, margin and purchase price lists,
	 * not the prices of purchase documents. Granted by the 'purchaseprice' entry of the item permissions; as long as a
	 * user has no such entry, the item rights apply as before. An empty entry grants nothing, and editing needs viewing.
	 */
	public static function purchasePrices(string $permission): bool
	{
		if (!in_array($permission, ['view', 'edit'], true) || !Zend_Registry::isRegistered('User')) return false;
		$self = new self((array)Zend_Registry::get('User'));
		$controller = $self->hasController('items', 'purchaseprice') ? 'purchaseprice' : 'item';
		return $self->hasPermission('items', $controller, 'view') && ($permission === 'view' || $self->hasPermission('items', $controller, 'edit'));
	}

	public static function isDocument(string $module, string $controller): bool
	{
		return in_array($controller, self::DOCUMENTS[$module] ?? [], true);
	}

	public static function isPositionContext(string $module, string $parent, string $type): bool
	{
		if (self::isDocument($module, $parent)) return $type === 'pos';
		return ($module === 'items' && $parent === 'item' && in_array($type, ['atr', 'opt'], true))
			|| (in_array([$module, $parent], [['processes', 'process'], ['tasks', 'task'], ['campaigns', 'campaign']], true) && $type === 'pos');
	}

	// Technical write protection; this classification is not evidence of customer dispatch.
	public static function isDocumentReadonly(string $module, string $controller, array $row): bool
	{
		return self::isDocument($module, $controller) && (
			!empty($row[$controller . 'id']) || !empty($row['completed']) || !empty($row['cancelled'])
			|| in_array((int)($row['state'] ?? 0), [105, 106], true)
		);
	}

	private const MODULES = [
		'default', 'calendar', 'contacts', 'items', 'mail',
		'processes', 'purchases', 'sales', 'statistics',
	];

	private const ACTIONS = [
		'add' => [
			'revise',
			'add',
			'copy',
			'createcontact',
			'generate',
			'send',
			'upload',
		],
		'edit' => [
			'shipping',
			'participants',
			'contacts',
			'edit',
			'originalreview',
			'import',
			'lock',
			'unlock',
			'keepalive',
			'pin',
			'apply',
			'sort',
			'save',
			'cancel',
			'state',
			'tags',
			'bulkedit',
			'relation',
			'attribute',
			'condition',
			'template',
			'units',
			'review',
			'texts',
			'assigncontactperson',
			'assigncontact',
			'createquote',
			'suppression',
		],
		'view' => [
			'technical',
			'correction',
			'correctionpdf',
			'correctionexport',
			'map',
			'mapdata',
			'geocodingstatus',
			'endtime',
			'respond',
			'reminders',
			'view',
			'get',
			'index',
			'search',
			'select',
			'history',
			'documentfiles',
			'suggest',
			'export',
			'productexport',
			'preview',
			'download',
			'reviewdownload',
			'reconstructed',
			'xrechnung',
		],
		'delete' => [
			'delete',
		],
	];

	private array $user;

	private ?array $permissions = null;

	public function __construct(array $user)
	{
		$this->user = $user;
	}

	public function getObjectContext($id, string $module, string $controller, string $action = 'view'): ?array
	{
		$id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if (!$id || empty($this->user['id']) || empty($this->user['clientid']) || !Zend_Registry::isRegistered('Client')) return null;
		if (!in_array($module, ['contacts', 'items', 'sales', 'purchases', 'processes', 'tasks', 'campaigns', 'admin'], true) || !preg_match('/^[a-z][a-z0-9]*$/D', $controller)) return null;
		if ($module === 'admin' && empty($this->user['admin'])) return null;
		// Contacts_Model_DbTable_Emailattachment::getContactDocumentPage() lists the documents of a contact with the same owner
		// and view check: a restriction of single objects added here must be added there too.
		$owner = $this->owner($module);
		$contactOwner = $this->owner('contacts');
		if ($owner <= 0 || $contactOwner <= 0) return null;
		$parentController = preg_replace('/(?:pos|atr|opt)(?:set)?$/', '', $controller);
		$route = new Zend_Controller_Request_Simple($action, $parentController, $module);
		$permissionController = $this->resolveController($route);
		if ($this->hasModule($module) && !$this->hasActionPermission($module, $permissionController, $action)) return null;
		$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($controller);
		if (!class_exists($class)) return null;
		$db = new $class();
		if (!$db instanceof DEEC_Model_DbTable_Entity) return null;
		$parent = $db->setClientId($owner)->getById($id);
		if (!$parent) return null;
		if ($parentController !== $controller && !$this->getObjectContext($parent['parentid'] ?? 0, $module, $parentController, $action)) return null;
		if ($module === 'contacts' && $controller === 'contactperson' && !$this->getObjectContext($parent['parentid'] ?? 0, 'contacts', 'contact', $action)) return null;
		return ['parent' => $parent, 'clientid' => $owner, 'storageClients' => array_values(array_unique([$owner, $contactOwner]))];
	}

	// The tenant whose records of $module the user works on: the one the module is shared from, else the user's own.
	public function owner(string $module): int
	{
		return (int)(Zend_Registry::get('Client')['modules'][$module] ?? $this->user['clientid']);
	}

	public function hasDeletePermission(Zend_Controller_Request_Abstract $request): bool
	{
		if (empty($this->user['id'])) return false;
		$module = $request->getModuleName();
		if ($module === 'admin' || $module === 'ebay' && $request->getControllerName() === 'log') return !empty($this->user['admin']);
		return $this->hasModule($module) && $this->hasRoutePermission($request);
	}

	public function hasRoutePermission(
		Zend_Controller_Request_Abstract $request
	): bool {
		$module = $request->getModuleName();
		$controller = $this->resolveController($request);
		$action = $this->resolveAction($request->getActionName());

		return $this->hasActionPermission(
			$module,
			$controller,
			$action
		);
	}

	public function hasActionPermission(
		string $module,
		string $controller,
		string $action
	): bool {
		$permission = $this->getPermissionForAction($action);

		if ($permission === null) {
			return false;
		}

		return $this->hasPermission(
			$module,
			$controller,
			$permission
		);
	}

	public function hasPermission(
		string $module,
		string $controller,
		string $permission
	): bool {
		$controllerPermissions = $this->getControllerPermissions(
			$module,
			$controller
		);

		return in_array(
			$permission,
			$controllerPermissions,
			true
		);
	}

	public function hasElementPermission(
		string $module,
		string $controller,
		string $action
	): bool {
		$requiredPermission = $this->getPermissionForAction($action);

		if ($requiredPermission === null) {
			return true;
		}

		return $this->hasPermission(
			$module,
			$controller,
			$requiredPermission
		);
	}

	public function hasModule(string $module): bool
	{
		return in_array($module, self::MODULES, true)
			|| array_key_exists($module, $this->getPermissions());
	}

	public function hasController(
		string $module,
		string $controller
	): bool {
		$permissions = $this->getPermissions();

		return isset($permissions[$module])
			&& array_key_exists(
				$controller,
				$permissions[$module]
			);
	}

	public function getControllerPermissions(
		string $module,
		string $controller
	): array {
		$permissions = $this->getPermissions();

		if (!isset($permissions[$module][$controller])) {
			return [];
		}

		if (!is_array($permissions[$module][$controller])) {
			return [];
		}

		return array_values(
			array_unique($permissions[$module][$controller])
		);
	}

	public function getPermissionForAction(
		string $action
	): ?string {
		$action = $this->resolveAction($action);

		foreach (self::ACTIONS as $permission => $actions) {
			if (in_array($action, $actions, true)) {
				return $permission;
			}
		}

		return null;
	}

	public function resolveController(
		Zend_Controller_Request_Abstract $request
	): string {
		$module = $request->getModuleName();
		$controller = $request->getControllerName();

		if (substr($controller, -3) === 'pos') {
			$controller = substr($controller, 0, -3);
		}

		if (
			$controller === 'position'
			|| $controller === 'positionset'
		) {
			$parent = (string)$request->getParam('parent', '');

			if ($parent !== '') {
				$controller = $parent;
			}
		}

		if ($module === 'contacts') {
			return 'contact';
		}

		if ($module === 'items') {
			return 'item';
		}

		if ($module === 'admin' && $controller === 'pageblock') {
			return 'page';
		}

		return $controller;
	}

	public function resolveAction(string $action): string
	{
		if (strpos($action, 'generate') !== false) {
			return 'generate';
		}

		return $action;
	}

	private function getPermissions(): array
	{
		if ($this->permissions !== null) {
			return $this->permissions;
		}

		$permissionsDb = new Application_Model_DbTable_Permission();
		$row = $permissionsDb->getPermissions();

		$this->permissions = [];

		foreach ($row as $module => $value) {
			if (!is_string($value) || $value === '') {
				continue;
			}

			$decoded = json_decode($value, true);

			if (is_array($decoded)) {
				$this->permissions[$module] = $decoded;
			}
		}

		return $this->permissions;
	}
}
