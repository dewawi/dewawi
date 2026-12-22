<?php

class IndexController extends Zend_Controller_Action
{
	protected $_date = null;

	protected $_user = null;

	/**
	 * FlashMessenger
	 *
	 * @var Zend_Controller_Action_Helper_FlashMessenger
	 */
	protected $_flashMessenger = null;

	public function init()
	{
		$params = $this->_getAllParams();

		$this->_date = date('Y-m-d H:i:s');

		$this->view->id = isset($params['id']) ? $params['id'] : 0;
		$this->view->action = $params['action'];
		$this->view->controller = $params['controller'];
		$this->view->module = $params['module'];
		if(Zend_Registry::isRegistered('User')) {
			$this->view->user = $this->_user = Zend_Registry::get('User');
			$this->view->mainmenu = $this->_helper->MainMenu->getMainMenu();
		}
		$this->_flashMessenger = $this->_helper->getHelper('FlashMessenger');
	}

	public function indexAction()
	{
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);

		$toolbar = new Application_Form_Toolbar();
		$options = $this->_helper->Options->getOptions($toolbar);
		$params = $this->_helper->Params->getParams($toolbar, $options);

		//Get categories
		$categoriesDb = new Application_Model_DbTable_Category();
		$categories = $categoriesDb->getCategories('contact');
		$options['categories'] = $categories;

		$permission = new DEEC_Permission((array)$this->_user);
		$this->view->canViewTurnover = $permission->hasPermission('statistics', 'turnover', 'view');

		if($this->view->canViewTurnover) {
			$params['daterange'] = 'custom';
			$params['from'] = date('Y-m-01', strtotime('-11 months'));
			$params['to'] = date('Y-m-d');

			$charts = new Statistics_Model_Turnover();
			$charts->createCharts(750, 400, $this->view->translate('STATISTICS_UNCATEGORIZED'), $this->view->translate('STATISTICS_NO_DATA'), $params, $options);
			$this->view->chartImages = $charts->getChartImages();
		}

		$contactsDb = new Contacts_Model_DbTable_Contact();
		$client = Zend_Registry::get('Client');
		$contactsDb->setClientId((int)($client['modules']['contacts'] ?? $client['id']));
		$canViewContacts = $permission->hasActionPermission('contacts', 'contact', 'view');
		$contacts = $canViewContacts ? $contactsDb->getLatestContacts() : [];
		$this->view->contacts = $contacts;

		// Latest drafts with the row actions the user may run: open for editing or reading, copy, PDF.
		$documents = [];
		$titles = ['quote' => 'QUOTES', 'salesorder' => 'SALES_ORDERS', 'invoice' => 'INVOICES', 'quoterequest' => 'QUOTE_REQUESTS', 'purchaseorder' => 'PURCHASE_ORDERS'];
		foreach (['sales' => ['quote', 'salesorder', 'invoice'], 'purchases' => ['quoterequest', 'purchaseorder']] as $module => $controllers) {
			foreach ($controllers as $controller) {
				if (!$permission->hasActionPermission($module, $controller, 'view')) continue;
				$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($controller);
				$rows = (new $class())->getLatestDrafts();
				$open = $permission->hasActionPermission($module, $controller, 'edit') ? 'edit' : 'view';
				$actions = $permission->hasActionPermission($module, $controller, 'copy') ? [$open, 'copy', 'pdf'] : [$open, 'pdf'];
				if ($rows) $documents[] = ['module' => $module, 'controller' => $controller, 'title' => $titles[$controller], 'rows' => $rows, 'open' => $open, 'actions' => $actions];
			}
		}

		// Documents name their contact by number. Link it as the document context does: the contact owner's record,
		// only with the contacts view right and when exactly one contact carries the number.
		$numbers = [];
		foreach ($documents as $document) foreach ($document['rows'] as $row) if ((int)$row['contactid'] > 0) $numbers[(int)$row['contactid']] = true;
		$contactIds = [];
		if ($numbers && $canViewContacts) {
			$db = Zend_Db_Table::getDefaultAdapter();
			$select = $db->select()->from('contact', ['contactid', 'id' => 'MIN(id)'])->where('clientid = ?', $permission->owner('contacts'))
				->where('contactid IN (?)', array_keys($numbers))->where('deleted = 0')->group('contactid')->having('COUNT(*) = 1');
			foreach ($db->fetchAll($select) as $contact) $contactIds[(int)$contact['contactid']] = (int)$contact['id'];
		}
		foreach ($documents as &$document) {
			foreach ($document['rows'] as &$row) $row['cid'] = $contactIds[(int)$row['contactid']] ?? 0;
			unset($row);
		}
		unset($document);
		$this->view->documents = $documents;
		// Contacts, items and their movements open for editing only with the edit right, else for reading.
		$this->view->contactAction = $permission->hasActionPermission('contacts', 'contact', 'edit') ? 'edit' : 'view';
		$this->view->itemAction = $permission->hasActionPermission('items', 'item', 'edit') ? 'edit' : 'view';

		$itemsDb = new Items_Model_DbTable_Item();
		$itemsDb->setClientId((int)($client['modules']['items'] ?? $client['id']));
		$items = $permission->hasActionPermission('items', 'item', 'view') ? $itemsDb->getLatestItems() : [];
		$this->view->items = $items;

		$ledgerDb = new Items_Model_DbTable_Ledger();
		$itemDb = new Items_Model_DbTable_Item();

		$ledgerDb->setClientId((int)($client['modules']['items'] ?? $client['id']));
		$itemDb->setClientId($ledgerDb->getClientId());
		$ledgers = $permission->hasActionPermission('items', 'item', 'view') ? $ledgerDb->getLatest(5, 'ledgerdate') : [];

		foreach($ledgers as &$ledger) {
			$item = $itemDb->getById((int)$ledger['itemid']);

			$ledger['sku'] = $item['sku'] ?? '';
		}

		unset($ledger);

		$this->view->ledgers = $ledgers;

		$tasksDb = new Tasks_Model_DbTable_Task();
		$tasks = !$permission->hasModule('tasks') || $permission->hasActionPermission('tasks', 'task', 'view') ? $tasksDb->getLatestTasks() : [];
		foreach($tasks as $task) {
			if($task->startdate) {
				$startdate = new Zend_Date($task->startdate, Zend_Date::DATES, 'de');
				$task->startdate = $startdate->get('dd.MM.yyyy');
			}
			if($task->duedate) {
				$duedate = new Zend_Date($task->duedate, Zend_Date::DATES, 'de');
				$task->duedate = $duedate->get('dd.MM.yyyy');
			}
		}
		$this->view->tasks = $tasks;

		//Get states
		$stateDb = new Application_Model_DbTable_State();
		$states = $stateDb->getStates();
		$this->view->states = $states;

		//Get users
		$userDb = new Users_Model_DbTable_User();
		$users = $userDb->getUsers();
		$this->view->users = $users;

		$this->view->options = $options;
		$this->view->toolbar = new Application_Form_Toolbar();
		$this->view->messages = $this->_flashMessenger->getMessages();
	}
}







