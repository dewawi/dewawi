<?php
// Isolated HTTP front for the contact email suppression: real router, ACL and CSRF plugins, dispatcher, controller and
// database. Started only by tests/security/email-suppression-http.py with synthetic data in a temporary directory.
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '0');
$work = PHP_SAPI === 'cli' ? ($argv[1] ?? '') : (string)getenv('DEWAWI_SUPPRESSION_HTTP');
if (!str_starts_with($work, '/tmp/dewawi-suppression-http-') || !is_dir($work)) { if (PHP_SAPI !== 'cli') http_response_code(500); exit(2); }
$root = dirname(__DIR__, 3);
define('BASE_PATH', $work);
define('APPLICATION_PATH', $root . '/application');
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	$parts = explode('_', $class);
	if (count($parts) >= 3) {
		$module = array_shift($parts);
		$base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
		$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
		if (is_file($path)) require_once $path;
	}
});
$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $work . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'suppression_http', 'charset' => 'utf8']);
Zend_Db_Table::setDefaultAdapter($adapter);

// Command line helpers of the runner: seed, read the stored state, send through the in-memory test transport.
if (PHP_SAPI === 'cli') {
	$command = $argv[2] ?? '';
	if ($command === 'seed') {
		$adapter->query("SET SESSION sql_mode = ''");
		$schema = file_get_contents($root . '/install/config/structure.sql');
		foreach (['client', 'user', 'permission', 'config', 'contact', 'contactperson', 'email', 'emailmessage', 'campaign', 'email_suppression', 'email_suppression_event', 'email_suppression_state'] as $table) {
			if (!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema: ' . $table);
			$adapter->query($match[0]);
		}
		$adapter->insert('email_suppression_state', ['id' => 1, 'version' => 1]);
		// 7 owns the contacts, 8 is its child (shared contacts), 9 is another tenant.
		foreach ([7 => 0, 8 => 7, 9 => 0] as $id => $parent) $adapter->insert('client', ['id' => $id, 'parentid' => $parent, 'company' => 'Tenant ' . $id, 'deleted' => 0]);
		$contacts = static fn(array $rights) => json_encode(['contact' => $rights]);
		foreach ([
			41 => [7, 0, ['view', 'edit']], 42 => [7, 0, ['view']], 43 => [9, 0, ['view', 'edit']], 44 => [8, 0, ['view', 'edit']], 46 => [7, 1, ['view']],
		] as $id => [$client, $admin, $rights]) {
			$adapter->insert('user', ['id' => $id, 'username' => 'user' . $id, 'password' => 'not-a-password', 'name' => 'Fixture user ' . $id, 'email' => 'user' . $id . '@example.invalid', 'admin' => $admin, 'clientid' => $client, 'activated' => 1, 'deleted' => 0]);
			$adapter->insert('permission', ['userid' => $id, 'clientid' => $client, 'contacts' => $contacts($rights), 'deleted' => 0]);
		}
		$adapter->insert('config', ['clientid' => 7, 'smtphost' => 'smtp.example.invalid', 'smtpport' => 587, 'smtpauth' => 0, 'smtpsecure' => '', 'smtpuser' => '', 'smtppass' => '', 'unsubscribeurl' => 'https://example.invalid/unsubscribe']);
		$adapter->insert('campaign', ['id' => 501, 'clientid' => 7, 'deleted' => 0]);
		foreach ([100 => 7, 200 => 9] as $id => $client) $adapter->insert('contact', ['id' => $id, 'contactid' => $id, 'catid' => 0, 'name1' => 'Synthetic contact ' . $id, 'clientid' => $client, 'deleted' => 0]);
		$adapter->insert('contactperson', ['id' => 300, 'parentid' => 100, 'module' => 'contacts', 'controller' => 'contact', 'firstname' => 'Synthetic', 'lastname' => 'Person', 'clientid' => 7, 'deleted' => 0]);
		$emails = [];
		foreach ([
			'contact' => ['contacts', 'contact', 100, 'Kunde@example.invalid', 7], 'person' => ['contacts', 'contactperson', 300, ' kunde@example.invalid', 7],
			'other' => ['contacts', 'contact', 100, 'other@example.invalid', 7], 'foreign' => ['contacts', 'contact', 200, 'kunde@example.invalid', 9],
			'orphan' => ['contacts', 'contact', 999, 'orphan@example.invalid', 7], 'user' => ['admin', 'user', 41, 'staff@example.invalid', 7],
		] as $key => [$module, $controller, $parent, $email, $client]) {
			$adapter->insert('email', ['module' => $module, 'controller' => $controller, 'parentid' => $parent, 'email' => $email, 'password' => 'synthetic', 'clientid' => $client, 'deleted' => 0]);
			$emails[$key] = (int)$adapter->lastInsertId();
		}
		echo json_encode($emails);
	} elseif ($command === 'state') {
		echo json_encode([
			'email' => $adapter->fetchAll('SELECT id, email, suppressed, suppressionreason, suppresseddate IS NOT NULL AS dated, clientid FROM email ORDER BY id'),
			'suppression' => $adapter->fetchAll('SELECT clientid, email, active, reason, suppressedby, releasedby, releasereason FROM email_suppression ORDER BY clientid, email'),
			'events' => $adapter->fetchAll('SELECT clientid, email, action, reason, createdby FROM email_suppression_event ORDER BY id'),
		]);
	} elseif ($command === 'send') {
		// Advertising to the address through the in-memory test transport; nothing leaves the process.
		// BASE_PATH/library/PHPMailer holds tests/security/fixtures/suppression-mailer.php (copied by the runner).
		Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);
		Zend_Registry::set('User', ['id' => 41, 'clientid' => 7]);
		$id = (int)(new Contacts_Model_DbTable_Emailmessage())->addEmailmessage(DEEC_Email::prepareMessageData(['senderclientid' => 7, 'purpose' => 'marketing', 'contactid' => 100, 'documentid' => 0,
			'campaignid' => 501, 'module' => 'campaigns', 'controller' => 'campaign', 'sender' => 'sender@example.invalid', 'recipient' => 'kunde@example.invalid', 'subject' => 'Synthetic', 'body' => 'Synthetic']));
		$result = DEEC_Email::sendMessage(['host' => 'smtp.example.invalid', 'auth' => false], ['fromEmail' => 'sender@example.invalid', 'to' => ['kunde@example.invalid'], 'subject' => 'Synthetic', 'body' => 'Synthetic', 'emailmessageId' => $id], ['connection' => $adapter, 'clientid' => 7]);
		echo json_encode(['sent' => !empty($result['sent']), 'blocked' => !empty($result['blocked']), 'envelopes' => count(\PHPMailer\PHPMailer\PHPMailer::$calls)]);
	}
	exit;
}

$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/(?:css|js|images|library/jQuery)/#', $path)) {
	$file = realpath($root . $path);
	if (!$file || !str_starts_with($file, $root . '/') || !preg_match('/\.(css|js|png|svg)$/D', $file, $type)) { http_response_code(404); exit; }
	header('Content-Type: ' . ['css' => 'text/css', 'js' => 'application/javascript', 'png' => 'image/png', 'svg' => 'image/svg+xml'][$type[1]]);
	readfile($file);
	exit;
}
if (preg_match('#^/fixture/(browser-[0-9]+)\.html$#D', $path, $page)) { header('Content-Type: text/html; charset=utf-8'); readfile($work . '/' . $page[1] . '.html'); exit; }
Zend_Session::setOptions(['save_path' => $work . '/session', 'name' => 'DEWAWISESSION', 'cookie_httponly' => true, 'use_only_cookies' => true]);
Zend_Session::start();
Zend_Controller_Action_HelperBroker::addPath($root . '/application/controllers/helpers', 'Application_Controller_Action_Helper_');
$auth = Zend_Auth::getInstance();
// Fixture login: stands in for the login form, which is outside this test; everything after it is the real session.
if (preg_match('#^/fixture/login/([0-9]+)$#D', $path, $login)) {
	Zend_Session::regenerateId();
	$account = (new Users_Model_DbTable_User())->getActiveUserById((int)$login[1]);
	if ($account) $auth->getStorage()->write((object)['id' => (int)$account['id'], 'clientid' => (int)$account['clientid']]);
	else $auth->clearIdentity();
	header('Content-Type: application/json');
	echo json_encode(['ok' => (bool)$account]);
	exit;
}

// User and tenant context as in Bootstrap::_initAuth()/_initClient() and Application_Plugin_Client.
if ($auth->hasIdentity()) {
	$identity = $auth->getIdentity();
	$account = (new Users_Model_DbTable_User())->getActiveUserById((int)$identity->id);
	if (!$account) { $auth->clearIdentity(); }
	else {
		Zend_Registry::set('User', array_intersect_key($account, array_flip(['id', 'username', 'name', 'email', 'emailsender', 'emailsignature', 'smtphost', 'smtpuser', 'admin', 'clientid', 'activated', 'deleted'])));
		$client = (new Application_Model_DbTable_Client())->getClient();
		if ($client['parentid']) $client['modules'] = ['contacts' => $client['parentid'], 'items' => $client['parentid'], 'sales' => $client['id'], 'purchases' => $client['id'], 'processes' => $client['id'], 'statistics' => $client['id']];
		Zend_Registry::set('Client', $client);
	}
}
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
$translate = new DEEC_Translate('de_DE');
$translate->loadDir('contacts', $root . '/languages/de_DE/contacts');
$translate->load('default', $root . '/languages/de_DE/default/messages.php');
Zend_Registry::set('DEEC_Translate', $translate);

// Contact and contact person page: the real suppression control of every stored address, the real global.js.
if (preg_match('#^/fixture/page/(contact|contactperson)/([0-9]+)$#D', $path, $page)) {
	if (!$auth->hasIdentity()) { http_response_code(401); exit; }
	$owner = (int)(Zend_Registry::get('Client')['modules']['contacts'] ?? Zend_Registry::get('Client')['id']);
	$db = (new Contacts_Model_DbTable_Email())->setClientId($owner);
	$form = new Contacts_Form_Email();
	$form->setTranslator($translate);
	$render = new ReflectionMethod($form, 'renderAdditionalMultiActions');
	$rows = '';
	foreach ($db->getByParentId((int)$page[2], 'contacts', $page[1]) as $row) {
		$status = $db->suppressionStatus((string)$row['email']);
		$rows .= '<div class="dw-multiform__item" data-address="' . htmlspecialchars(strtolower(trim($row['email']))) . '" data-state="' . (!empty($status['active']) ? 'suppressed' : 'open') . '"><span>' . htmlspecialchars(trim($row['email']))
			. '</span><div class="dw-multiform__actions">' . $render->invoke($form, $row, []) . '</div></div>';
	}
	$messages = [];
	foreach (['CONTACTS_EMAIL_RELEASE_REASON', 'CONTACTS_EMAIL_SUPPRESS_CONFIRM', 'MESSAGES_EMAIL_SUPPRESSION_FAILED'] as $key) $messages[$key] = $translate->t($key);
	// Globals and libraries that application/layouts/scripts/layout.phtml provides before global.js.
	$globals = ['action' => 'edit', 'controller' => $page[1], 'module' => 'contacts', 'baseUrl' => '', 'language' => 'de-DE', 'dwDeleteTargets' => [], 'dwMessages' => $messages, 'deleteConfirm' => ''];
	$scripts = ['library/jQuery/jquery-4.1.0.min.js', 'library/jQuery/formatCurrency/jquery.formatCurrency-1.4.0.min.js', 'library/jQuery/formatCurrency/i18n/jquery.formatCurrency.de-DE.js',
		'library/jQuery/datepicker/datepicker.js', 'library/jQuery/datepicker/i18n/datepicker.de-DE.js', 'library/jQuery/jquery.autosize.min.js', 'js/simpletreemenu.js', 'js/global.js'];
	header('Content-Type: text/html; charset=utf-8');
	echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="dewawi-csrf-token" content="' . DEEC_Session::csrfToken() . '">'
		. '<link rel="stylesheet" href="/css/ui.css"><script>';
	foreach ($globals as $name => $value) echo 'var ' . $name . ' = ' . json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';';
	echo 'var cookiePath = "/contacts/' . $page[1] . '";</script>';
	foreach ($scripts as $script) echo '<script src="/' . $script . '"></script>';
	echo '</head><body>' . (new DEEC_Form())->renderButtonSymbols() . '<div id="messages"></div><main class="dw-multiform">' . $rows . '</main></body></html>';
	exit;
}

$request = new Zend_Controller_Request_Http();
$response = new Zend_Controller_Response_Http();
$front = Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
$front->setControllerDirectory(['default' => $root . '/application/controllers', 'contacts' => $root . '/application/modules/contacts/controllers'])->setParam('noErrorHandler', true);
$front->getRouter()->addDefaultRoutes()->route($request);
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
$view = new Zend_View(['scriptPath' => $root . '/application/views/scripts']);
$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->setView($view);
Zend_Layout::startMvc(['layoutPath' => $root . '/application/layouts/scripts']);
$route = static fn() => $request->getModuleName() . '/' . $request->getControllerName() . '/' . $request->getActionName();
$target = $route();
// The real plugins in the order of the application; a rejected request never reaches the controller.
$acl = (new Application_Plugin_Acl())->setRequest($request)->setResponse($response);
$acl->routeShutdown($request);
if ($route() === $target) {
	$csrf = (new Application_Plugin_Csrf())->setRequest($request)->setResponse($response);
	$csrf->preDispatch($request);
}
if ($route() !== $target || $response->isRedirect()) {
	$response->setHeader('X-Fixture-Rejected', $route(), true)->setBody('{"ok":false}');
	if ($route() === 'users/user/session') $response->setHttpResponseCode(401);
} else {
	try { $front->getDispatcher()->dispatch($request, $response); }
	catch (Throwable $exception) { error_log((string)$exception); $response->setHttpResponseCode(500)->setBody('{"ok":false}'); }
}
$response->sendResponse();
