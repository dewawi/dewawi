<?php

class Admin_ExportController extends DEEC_Controller_AdminAction
{
	// Tables of the CSV and SQL export; only rows of the own client are exported.
	public const TABLES = ['address', 'bankaccount', 'campaign', 'category', 'comment', 'contact', 'contactperson', 'country', 'creditnote', 'creditnotepos', 'creditnoteposset', 'currency', 'deliveryorder', 'deliveryorderpos', 'deliveryorderposset', 'deliverytime', 'email', 'emailmessage', 'emailtemplate', 'feedback', 'footer', 'increment', 'internet', 'inventory', 'invoice', 'invoicepos', 'invoiceposset', 'item', 'itematr', 'itematrset', 'itemlist', 'itemopt', 'itemoptset', 'manufacturer', 'media', 'menu', 'menuitem', 'page', 'paymentmethod', 'permission', 'phone', 'pricerule', 'pricerulepos', 'process', 'processpos', 'processposset', 'purchaseorder', 'purchaseorderpos', 'purchaseorderposset', 'quote', 'quotepos', 'quoteposset', 'quoterequest', 'quoterequestpos', 'quoterequestposset', 'reminder', 'reminderpos', 'reminderposset', 'salesorder', 'salesorderpos', 'salesorderposset', 'shippingmethod', 'shop', 'shoporder', 'shoporderpos', 'slide', 'slug', 'state', 'tag', 'tagentity', 'task', 'taskpos', 'taskposset', 'taxrate', 'template', 'textblock', 'uom', 'usertracking', 'warehouse'];

	// Columns that grant access and therefore never leave the server with an export: SMTP passwords, the secret that
	// signs the unsubscribe links of an address and the tokens of public feedback and checkout pages.
	public const SECRET_COLUMNS = [
		'shop' => DEEC_Mail_Smtp::SECRETS,
		'email' => ['password'],
		'feedback' => ['token'],
		'shoporder' => ['token'],
	];

	// Readable names of the exported tables for the table selection (translation keys).
	private const TABLE_LABELS = [
		'address' => 'ADMIN_EXPORT_TABLE_ADDRESS', 'bankaccount' => 'ADMIN_EXPORT_TABLE_BANKACCOUNT', 'campaign' => 'MENU_CAMPAIGNS',
		'category' => 'CATEGORIES', 'comment' => 'COMMENTS', 'contact' => 'ADMIN_EXPORT_TABLE_CONTACT', 'contactperson' => 'ADMIN_EXPORT_TABLE_CONTACTPERSON',
		'country' => 'ADMIN_COUNTRIES', 'creditnote' => 'ADMIN_EXPORT_TABLE_CREDITNOTE', 'creditnotepos' => 'ADMIN_EXPORT_TABLE_CREDITNOTEPOS',
		'creditnoteposset' => 'ADMIN_EXPORT_TABLE_CREDITNOTEPOSSET', 'currency' => 'ADMIN_CURRENCIES', 'deliveryorder' => 'ADMIN_EXPORT_TABLE_DELIVERYORDER',
		'deliveryorderpos' => 'ADMIN_EXPORT_TABLE_DELIVERYORDERPOS', 'deliveryorderposset' => 'ADMIN_EXPORT_TABLE_DELIVERYORDERPOSSET',
		'deliverytime' => 'ADMIN_DELIVERY_TIMES', 'email' => 'ADMIN_EXPORT_TABLE_EMAIL', 'emailmessage' => 'ADMIN_EXPORT_TABLE_EMAILMESSAGE',
		'emailtemplate' => 'ADMIN_EXPORT_TABLE_EMAILTEMPLATE', 'feedback' => 'ADMIN_EXPORT_TABLE_FEEDBACK', 'footer' => 'FOOTERS',
		'increment' => 'ADMIN_EXPORT_TABLE_INCREMENT', 'internet' => 'ADMIN_EXPORT_TABLE_INTERNET', 'inventory' => 'ADMIN_EXPORT_TABLE_INVENTORY',
		'invoice' => 'ADMIN_EXPORT_TABLE_INVOICE', 'invoicepos' => 'ADMIN_EXPORT_TABLE_INVOICEPOS', 'invoiceposset' => 'ADMIN_EXPORT_TABLE_INVOICEPOSSET',
		'item' => 'ADMIN_EXPORT_TABLE_ITEM', 'itematr' => 'ADMIN_EXPORT_TABLE_ITEMATR', 'itematrset' => 'ADMIN_EXPORT_TABLE_ITEMATRSET',
		'itemlist' => 'MENU_ITEM_LISTS', 'itemopt' => 'ADMIN_EXPORT_TABLE_ITEMOPT', 'itemoptset' => 'ADMIN_EXPORT_TABLE_ITEMOPTSET',
		'manufacturer' => 'ADMIN_MANUFACTURERS', 'media' => 'ADMIN_MEDIA', 'menu' => 'ADMIN_MENUS', 'menuitem' => 'ADMIN_EXPORT_TABLE_MENUITEM',
		'page' => 'ADMIN_PAGES', 'paymentmethod' => 'ADMIN_PAYMENT_METHODS', 'permission' => 'ADMIN_EXPORT_TABLE_PERMISSION',
		'phone' => 'ADMIN_EXPORT_TABLE_PHONE', 'pricerule' => 'MENU_PRICE_RULES', 'pricerulepos' => 'ADMIN_EXPORT_TABLE_PRICERULEPOS',
		'process' => 'MENU_PROCESSES', 'processpos' => 'ADMIN_EXPORT_TABLE_PROCESSPOS', 'processposset' => 'ADMIN_EXPORT_TABLE_PROCESSPOSSET',
		'purchaseorder' => 'ADMIN_EXPORT_TABLE_PURCHASEORDER', 'purchaseorderpos' => 'ADMIN_EXPORT_TABLE_PURCHASEORDERPOS',
		'purchaseorderposset' => 'ADMIN_EXPORT_TABLE_PURCHASEORDERPOSSET', 'quote' => 'ADMIN_EXPORT_TABLE_QUOTE', 'quotepos' => 'ADMIN_EXPORT_TABLE_QUOTEPOS',
		'quoteposset' => 'ADMIN_EXPORT_TABLE_QUOTEPOSSET', 'quoterequest' => 'ADMIN_EXPORT_TABLE_QUOTEREQUEST', 'quoterequestpos' => 'ADMIN_EXPORT_TABLE_QUOTEREQUESTPOS',
		'quoterequestposset' => 'ADMIN_EXPORT_TABLE_QUOTEREQUESTPOSSET', 'reminder' => 'ADMIN_EXPORT_TABLE_REMINDER', 'reminderpos' => 'ADMIN_EXPORT_TABLE_REMINDERPOS',
		'reminderposset' => 'ADMIN_EXPORT_TABLE_REMINDERPOSSET', 'salesorder' => 'ADMIN_EXPORT_TABLE_SALESORDER', 'salesorderpos' => 'ADMIN_EXPORT_TABLE_SALESORDERPOS',
		'salesorderposset' => 'ADMIN_EXPORT_TABLE_SALESORDERPOSSET', 'shippingmethod' => 'ADMIN_SHIPPING_METHODS', 'shop' => 'ADMIN_SHOPS',
		'shoporder' => 'ADMIN_EXPORT_TABLE_SHOPORDER', 'shoporderpos' => 'ADMIN_EXPORT_TABLE_SHOPORDERPOS', 'slide' => 'ADMIN_EXPORT_TABLE_SLIDE',
		'slug' => 'ADMIN_EXPORT_TABLE_SLUG', 'state' => 'ADMIN_EXPORT_TABLE_STATE', 'tag' => 'TAGS', 'tagentity' => 'ADMIN_EXPORT_TABLE_TAGENTITY',
		'task' => 'ADMIN_EXPORT_TABLE_TASK', 'taskpos' => 'ADMIN_EXPORT_TABLE_TASKPOS', 'taskposset' => 'ADMIN_EXPORT_TABLE_TASKPOSSET',
		'taxrate' => 'ADMIN_TAX_RATES', 'template' => 'ADMIN_TEMPLATES', 'textblock' => 'ADMIN_EXPORT_TABLE_TEXTBLOCK', 'uom' => 'ADMIN_UOMS',
		'usertracking' => 'ADMIN_EXPORT_TABLE_USERTRACKING', 'warehouse' => 'ADMIN_WAREHOUSES',
	];

	// Messages for CSV/SQL export jobs that ended without a file.
	private const JOB_ERRORS = ['storage' => 'ADMIN_EXPORT_STORAGE_FAILED', 'abandoned' => 'ADMIN_EXPORT_ABANDONED', 'failed' => 'ADMIN_EXPORT_DATABASE_FAILED'];

	public function indexAction()
	{
		if ($this->getRequest()->isPost()) {
			$this->_helper->getHelper('layout')->disableLayout();
		}

		$this->assignExportPage();
	}

	public function searchAction()
	{
		$this->_helper->viewRenderer->setRender('index');
		$this->_helper->getHelper('layout')->disableLayout();

		$this->assignExportPage();
	}

	protected function assignExportPage(): void
	{
		$this->view->exportJobs = $this->databaseJobs($this->databaseExport($this->getExportPath()));
		$this->view->exportTables = $this->getTableLabels($this->getAllTableNames('csv'));
		$this->assignExportList($this->getExportedFilesForCurrentClient());
		$this->assignMessages();
	}

	protected function getExportedFilesForCurrentClient(): array
	{
		require_once(BASE_PATH . '/library/DEEC/Directory.php');

		$directory = new DEEC_Directory();
		$fileUrl = $directory->getShortUrl($this->_user['clientid']);

		return $this->getExportedFiles($fileUrl, $this->getExportPath());
	}

	protected function getExportPath(): string
	{
		require_once(BASE_PATH . '/library/DEEC/Directory.php');

		return BASE_PATH . '/files/export/' . (new DEEC_Directory())->getShortUrl($this->_user['clientid']) . '/';
	}

	protected function assignExportList(array $exportedFiles): void
	{
		$toolbarInlineClass = $this->getToolbarInlineClass();
		$toolbarInline = new $toolbarInlineClass();

		$list = new Admin_Model_List_Exports();

		$list->configure([
			'items' => $exportedFiles,
			'listFooter' => true,
			'view' => $this->view,
			'module' => 'admin',
			'controller' => 'export',
			'toolbarInline' => $toolbarInline,
			'context' => [
				'user' => $this->_user,
				'action' => $this->getRequest()->getActionName(),
			],
		]);

		$this->view->exports = $list;
	}

	public function exportAction()
	{
		$this->_helper->viewRenderer->setNoRender();
		$this->_helper->getHelper('layout')->disableLayout();

		$type = (string)$this->_getParam('type', 'csv');
		$target = (string)$this->_getParam('target', '');
		$from = $this->_getParam('from', null);
		$to = $this->_getParam('to', null);
		$includeDocuments = false;
		$reviewExport = false;
		if ($type === 'gobd') {
			$value = $this->_getParam('include_documents', '0');
			$review = $this->_getParam('review_export', '0');
			try {
				if (!is_string($from) || !is_string($to) || !in_array($value, ['0', '1', 0, 1], true) || !in_array($review, ['0', '1', 0, 1], true)) throw new InvalidArgumentException('Invalid GoBD options');
				DEEC_Export_Gobd::validatePeriod($from, $to, true);
				$includeDocuments = (string)$value === '1';
				$reviewExport = (string)$review === '1';
			} catch (InvalidArgumentException $exception) {
				$this->_flashMessenger->addMessage('ADMIN_EXPORT_INVALID_PERIOD');
				return $this->_helper->redirector->gotoSimple('index');
			}
			if ($includeDocuments || $reviewExport) {
				try { DEEC_Export_Gobd::assertDocumentAccess((int)$this->_user['clientid'], (int)$this->_user['id']); }
				catch (RuntimeException $exception) {
					$this->getResponse()->setHttpResponseCode(403);
					$this->getResponse()->setBody($this->view->translate('ADMIN_EXPORT_DOCUMENTS_DENIED'));
					return;
				}
			}
		}

		require_once(BASE_PATH.'/library/DEEC/Directory.php');

		$Directory = new DEEC_Directory();
		$fileUrl = $Directory->getShortUrl($this->_user['clientid']);
		$filePath = BASE_PATH.'/files/export/'.$fileUrl.'/';

		if (!is_dir($filePath)) {
			mkdir($filePath, 0755, true);
		}

		if ($type === 'list') {
			$this->exportList($filePath, $target);
		} elseif ($type === 'gobd') {
			require_once(BASE_PATH . '/library/DEEC/Export/Gobd.php');

			$db = Zend_Db_Table::getDefaultAdapter();
			$userId = isset($this->_user['id']) ? (int)$this->_user['id'] : null;

			$export = new DEEC_Export_Gobd(
				$db,
				(int)$this->_user['clientid'],
				$userId
			);

			try { $export->export($filePath, $from, $to, $includeDocuments, $reviewExport); }
			catch (Throwable $exception) {
				error_log('GoBD export failed: ' . $exception->getMessage());
				$this->_flashMessenger->addMessage('ADMIN_EXPORT_FAILED');
				return $this->_helper->redirector->gotoSimple('index');
			}
		} elseif ($type === 'csv' || $type === 'sql') {
			// One table of the export instead of all of them; only a table that the export would contain is accepted.
			$table = $this->_getParam('table', '');
			if ($table !== '' && (!is_string($table) || !in_array($table, $this->getAllTableNames($type), true))) {
				$this->_flashMessenger->addMessage('ADMIN_EXPORT_INVALID_TABLE');
				return $this->_helper->redirector->gotoSimple('index');
			}
			$result = $this->exportDatabase($filePath, $type, $table === '' ? null : $table);
			if ($result['status'] !== 'done') {
				$this->addDatabaseMessage($result);
				return $this->_helper->redirector->gotoSimple('index');
			}
		} else {
			$this->_flashMessenger->addMessage('ADMIN_EXPORT_INVALID_TYPE');
			return $this->_helper->redirector->gotoSimple('index');
		}

		$this->_flashMessenger->addMessage(['type' => 'success', 'message' => 'ADMIN_EXPORT_CREATED']);
		return $this->_helper->redirector->gotoSimple('index');
	}

	protected function exportList(string $filePath, string $target): void
	{
		$config = $this->getListExportConfig($target);

		if (!$config) {
			throw new RuntimeException('Invalid list export target.');
		}

		$toolbar = new $config['toolbar']();
		$options = $this->_helper->Options->getOptions($toolbar);
		$params = $this->_helper->Params->getParams($toolbar, $options);

		$params['_export'] = true;

		$query = new DEEC_List_Query();

		list($items, $records) = $query->fetch(
			$params,
			$options,
			call_user_func([$config['entity'], 'listConfig'])
		);

		$service = new $config['service']();

		$service->export($filePath, $items, [
			'options' => $options,
			'user' => $this->_user,
		]);
	}

	/**
	 * Starts the CSV or SQL export of all exported tables or of the validated $table, or continues the running one of the
	 * same type and table selection, and works on it for one step. Larger exports go on with processAction() from the
	 * export page (DEEC_Export_Database).
	 */
	protected function exportDatabase(string $filePath, string $type, ?string $table = null): array
	{
		$export = $this->databaseExport($filePath);
		$running = array_values(array_filter($this->databaseJobs($export), fn($job) => $job['type'] === $type && $job['selection'] === $table));

		try { $id = $running ? $running[0]['id'] : ($table === null ? $export->start($type, $this->getAllTableNames($type)) : $export->start($type, [$table], $table)); }
		catch (RuntimeException $exception) {
			error_log('Database export could not start: type=' . $type . ' code=' . $exception->getCode());
			return ['status' => 'failed', 'error' => 'storage'];
		}

		return $export->run($id, $this->getStepSeconds());
	}

	// One more step of a running CSV/SQL export; the export page posts it by itself until the export is finished.
	public function processAction()
	{
		$this->_helper->viewRenderer->setNoRender();
		$this->_helper->getHelper('layout')->disableLayout();

		$result = $this->databaseExport($this->getExportPath())->run((string)$this->getRequest()->getPost('job', ''), $this->getStepSeconds());
		$this->addDatabaseMessage($result);

		return $this->_helper->redirector->gotoSimple('index');
	}

	protected function databaseExport(string $filePath): DEEC_Export_Database
	{
		return new DEEC_Export_Database(Zend_Db_Table::getDefaultAdapter(), $filePath, (int)$this->_user['clientid'], fn(string $table) => $this->selectTable($table));
	}

	// The running CSV/SQL exports of the tenant; failed and abandoned ones are reported once.
	protected function databaseJobs(DEEC_Export_Database $export): array
	{
		$running = [];
		foreach ($export->jobs() as $job) {
			if ($job['status'] === 'running' || $job['status'] === 'publish') $running[] = $job;
			else $this->addDatabaseMessage($job);
		}

		return $running;
	}

	protected function addDatabaseMessage(array $result): void
	{
		if ($result['status'] === 'done') {
			$this->_flashMessenger->addMessage(['type' => 'success', 'message' => 'ADMIN_EXPORT_CREATED']);
		} elseif ($result['status'] === 'failed') {
			$this->_flashMessenger->addMessage(['type' => $result['error'] === 'abandoned' ? 'warning' : 'danger', 'message' => self::JOB_ERRORS[$result['error']] ?? 'ADMIN_EXPORT_DATABASE_FAILED']);
		}
	}

	// A step ends well before the request's time limit; the rest of the export follows in the next steps.
	protected function getStepSeconds(): float
	{
		$limit = (int)ini_get('max_execution_time');

		return $limit > 0 ? min(10, $limit / 3) : 10;
	}

	protected function getListExportConfig(string $target): ?array
	{
		$map = [
			'contacts' => [
				'label' => 'CONTACTS',
				'toolbar' => 'Contacts_Form_Toolbar',
				'entity' => 'Contacts_Model_Entity_Contact',
				'service' => 'Contacts_Service_ContactExportService',
			],
			'items' => [
				'label' => 'ITEMS',
				'toolbar' => 'Items_Form_Toolbar',
				'entity' => 'Items_Model_Entity_Item',
				'service' => 'Items_Service_ItemExportService',
			],
			'stocks' => [
				'label' => 'ITEMS_STOCK',
				'toolbar' => 'Items_Form_Toolbar',
				'entity' => 'Items_Model_Entity_Stock',
				'service' => 'Items_Service_StockExportService',
			],
		];

		return $map[$target] ?? null;
	}

	public function deleteAction()
	{
		$this->disableView();
		$this->getResponse()->setHttpResponseCode(403);
		return $this->_helper->json(['ok' => false, 'deletedIds' => [], 'message' => 'MESSAGES_CANNOT_BE_DELETED']);
	}

	// The readable names of $tables, sorted by name.
	protected function getTableLabels(array $tables): array
	{
		$labels = [];
		foreach ($tables as $table) $labels[$table] = $this->view->translate(self::TABLE_LABELS[$table]);
		(new Collator(Zend_Registry::get('DEEC_Translate')->getLocale()))->asort($labels);

		return $labels;
	}

	// Fetch all table names from the database
	protected function getAllTableNames($type)
	{
		$db = Zend_Db_Table::getDefaultAdapter();
		$tables = $db->listTables();
		$clientidTables = [];

		// Check each table for the presence of the 'clientid' column
		foreach ($tables as $table) {
			$columns = $db->describeTable($table);
			// Check if the 'clientid' column exists in the table
			if (array_key_exists('clientid', $columns)) {
				if (in_array($table, self::TABLES, true)) {
					$clientidTables[] = $table;
				}
			}
		}

		return $clientidTables;
	}

	// The tenant's rows of an exported table without its secret columns.
	protected function selectTable(string $tableName): Zend_Db_Select
	{
		if (!in_array($tableName, self::TABLES, true)) {
			throw new InvalidArgumentException('Table is not exported');
		}

		$db = Zend_Db_Table::getDefaultAdapter();

		$columns = $db->describeTable($tableName);

		$select = $db->select()
			->from($tableName, array_values(array_diff(array_keys($columns), self::SECRET_COLUMNS[$tableName] ?? [])))
			->where('clientid = ?', $this->_user['clientid']);
		// Messages written in the mail module are private to their author (and Bcc never leaves DEWAWI): not exported.
		if ($tableName === 'emailmessage') $select->where("COALESCE(module, '') <> 'mail'");

		if (array_key_exists('id', $columns)) {
			$select->order('id ASC');
		}

		return $select;
	}

	protected function getExportedFiles($fileUrl, $exportDir)
	{
		// Initialize an empty array to store file information
		$filesInfo = [];

		// Check if the export directory exists
		if (file_exists($exportDir) && is_dir($exportDir)) {
			// Get a list of all files in the export directory
			$files = scandir($exportDir);
			// Remove '.' and '..' entries
			$files = array_diff($files, ['.', '..']);
			
			// Iterate through each file to get its size
			foreach ($files as $file) {
				// Get the full path of the file
				$filePath = $exportDir . $file;
				if ($file[0] === '.' || !is_file($filePath) || is_link($filePath)) continue;
				// Table files of an earlier CSV/SQL export that was cut off before its archive (docs/export-database.md).
				if (preg_match('/^export_([a-z]+)\.(?:csv|sql)$/D', $file, $match) && in_array($match[1], self::TABLES, true)) continue;

				// Get the file size in bytes
				$fileSize = filesize($filePath);

				// Format the file size
				if ($fileSize >= 1024 * 1024) {
					// If the file size is greater than or equal to 1 MB, display it in MB
					$formattedSize = round($fileSize / (1024 * 1024), 2) . ' MB';
				} else {
					// Otherwise, display it in KB
					$formattedSize = round($fileSize / 1024, 2) . ' KB';
				}

				// Get the creation datetime
				$createdDatetime = date('Y-m-d H:i:s', filectime($filePath));

				// Add file name, path, and size to the filesInfo array
				$filesInfo[] = [
					'name' => $file,
					'url' => $fileUrl,
					'path' => $filePath,
					'size' => $formattedSize,
					'created_datetime' => $createdDatetime
				];
			}
		}

		// Sort filesInfo array by creation datetime (descending)
		usort($filesInfo, function($a, $b) {
			return strtotime($b['created_datetime']) - strtotime($a['created_datetime']);
		});

		// Return the array containing file names, paths, and sizes
		return $filesInfo;
	}
}
