<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Run with: python3 tests/security/campaign-security-db.py (isolated MariaDB, simulated mail transport, temporary files only).
if (!isset($argv[1])) {
	echo "SKIP: run python3 tests/security/campaign-security-db.py\n";
	exit;
}
$work = realpath($argv[1]);
if ($work === false || !str_starts_with(basename($work), 'dewawi-campaign-security-') || @filetype($work . '/mysql.sock') !== 'socket') {
	throw new RuntimeException('Only isolated test sockets are accepted');
}
$socket = $work . '/mysql.sock';

error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
	throw new ErrorException($message, 0, $severity, $file, $line);
}, E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	$parts = explode('_', $class);
	if (count($parts) < 3) return;
	$module = array_shift($parts);
	$base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
	$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
	if (is_file($path)) require_once $path;
});

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	if (!$condition) throw new RuntimeException($message);
	$checks++;
}

define('BASE_PATH', $work . '/web');
mkdir(BASE_PATH . '/files', 0700, true);
symlink($root . '/library', BASE_PATH . '/library');
ini_set('mysqli.default_socket', $socket);
ini_set('pdo_mysql.default_socket', $socket);
$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'] = 'erp.example.invalid';
$_GET = $_POST = [];

// Synthetic tenants: 7 own, 8 child of 7, 9 foreign, 10 deleted, 11 second own tenant without tenant SMTP.
$pdo = new PDO('mysql:unix_socket=' . $socket . ';dbname=dewawi_campaign_test;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function insert(string $table, array $row): void
{
	global $pdo;
	$pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
}
foreach ([[7, 0, 0], [8, 7, 0], [9, 0, 0], [10, 0, 1], [11, 0, 0]] as [$id, $parent, $deleted]) insert('client', ['id' => $id, 'parentid' => $parent, 'company' => 'Client ' . $id, 'activated' => 1, 'deleted' => $deleted]);
$users = [
	42 => ['Alice', 7, 0, 1, 0], 43 => ['Bob', 7, 0, 1, 0], 44 => ['Carl inactive', 7, 0, 0, 0], 45 => ['Dora deleted', 7, 0, 1, 1], 46 => ['Eve without contacts', 7, 0, 1, 0],
	47 => ['Finn', 11, 0, 1, 0], 48 => ['Gina', 11, 0, 1, 0], 50 => ['Victor foreign', 9, 0, 1, 0], 51 => ['Root foreign admin', 9, 1, 1, 0], 60 => ['Chris child', 8, 0, 1, 0], 61 => ['Dana deleted client', 10, 0, 1, 0],
];
foreach ($users as $id => [$name, $clientId, $admin, $activated, $deleted]) {
	insert('user', ['id' => $id, 'username' => 'user' . $id, 'password' => 'not-a-password', 'name' => $name, 'email' => "user$id@client$clientId.example.invalid", 'admin' => $admin,
		'emailsender' => $name, 'emailsignature' => "Signature of user $id", 'smtphost' => "127.0.1.$id", 'smtpuser' => "smtp$id@client$clientId.example.invalid",
		'clientid' => $clientId, 'activated' => $activated, 'deleted' => $deleted]);
	$contacts = $id === 46 ? null : json_encode(['contact' => ['view', 'add', 'edit', 'delete'], 'email' => ['view', 'add', 'edit']]);
	insert('permission', ['userid' => $id, 'contacts' => $contacts, 'clientid' => $clientId]);
}
insert('config', ['clientid' => 7, 'smtphost' => '127.0.0.7', 'smtpport' => 587, 'smtpauth' => 1, 'smtpsecure' => 'tls', 'smtpuser' => 'tenant7-user', 'unsubscribeurl' => 'https://client7.example.invalid/unsubscribe']);
foreach ([[301, 7, 'Own customers'], [302, 9, 'Foreign customers'], [303, 8, 'Child customers'], [304, 11, 'Second tenant customers']] as [$id, $clientId, $title]) insert('category', ['id' => $id, 'parentid' => 0, 'shopid' => 0, 'title' => $title, 'type' => 'contact', 'clientid' => $clientId, 'activated' => 1]);
$contactId = 100;
foreach ([7 => 'Own Recipient GmbH', 8 => 'Child Recipient KG', 9 => 'Foreign Secret AG', 11 => 'Second Tenant Recipient'] as $clientId => $name) {
	insert('contact', ['id' => $contactId, 'contactid' => (string)$contactId, 'catid' => $clientId === 9 ? 302 : ($clientId === 7 ? 301 : 0), 'name1' => $name, 'clientid' => $clientId, 'deleted' => 0]);
	insert('email', ['module' => 'contacts', 'controller' => 'contact', 'parentid' => $contactId, 'email' => "recipient@client$clientId.example.invalid", 'password' => 'token-' . $contactId, 'clientid' => $clientId, 'deleted' => 0]);
	$contactId++;
}
$campaign = ['title' => 'Own campaign', 'state' => 100, 'interval' => 60, 'batchsize' => 10, 'timezone' => 'Europe/Berlin', 'contactcatid' => 0, 'emailsubject' => 'Hello', 'emailbody' => '<p>Hello</p>[SIGNATURE]',
	'unsubscribeurl' => 'https://client.example.invalid/unsubscribe', 'activated' => 0, 'deleted' => 0];
insert('campaign', ['id' => 501, 'clientid' => 7, 'createdby' => 42, 'responsible' => 42] + $campaign);
insert('campaign', ['id' => 502, 'clientid' => 9, 'createdby' => 50, 'responsible' => 50, 'title' => 'Foreign campaign', 'emailsubject' => 'Foreign subject'] + $campaign);
insert('campaign', ['id' => 503, 'clientid' => 7, 'createdby' => 42, 'responsible' => 42, 'title' => 'Completed campaign', 'completed' => 1, 'state' => 105] + $campaign);
foreach ([[501, 7, 100, 'bounced@client7.example.invalid'], [502, 9, 102, 'bounced@client9.example.invalid']] as [$campaignId, $clientId, $contact, $recipient]) {
	insert('emailmessage', ['clientid' => $clientId, 'senderclientid' => $clientId, 'purpose' => 'marketing', 'module' => 'campaigns', 'controller' => 'campaign', 'campaignid' => $campaignId, 'contactid' => $contact,
		'recipient' => $recipient, 'subject' => 'Hello', 'body' => 'Hello', 'response' => 'SMTP rejected', 'deliverystatus' => 'bounce', 'deleted' => 0]);
}
$row = static function (int $id) use ($pdo): array {
	$statement = $pdo->prepare('SELECT * FROM campaign WHERE id = ?');
	$statement->execute([$id]);
	return $statement->fetch(PDO::FETCH_ASSOC) ?: [];
};
// Business data without the editing lock, which every POST refreshes.
$data = static fn(int $id): array => array_diff_key($row($id), ['locked' => true, 'lockedtime' => true]);
$campaignCount = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM campaign')->fetchColumn();

// Web context: real controller and models on the isolated database, without layout or bootstrap.
$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_campaign_test', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($adapter);
// Sending passwords are stored encrypted, each bound to its owner and server (loopback literals, no DNS).
mkdir(BASE_PATH . '/configs', 0700);
foreach (array_keys($users) as $id) $adapter->update('user', ['smtpcredential' => DEEC_Mail_Smtp::seal($adapter, 'user', $adapter->fetchRow('SELECT * FROM user WHERE id = ?', [$id]), "secret-$id")], ['id = ?' => $id]);
$adapter->update('config', ['smtpcredential' => DEEC_Mail_Smtp::seal($adapter, 'client', $adapter->fetchRow('SELECT * FROM config WHERE clientid = 7'), 'tenant7-secret')], ['clientid = ?' => 7]);
Zend_Session::$_unitTestEnabled = true;
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
$translate = new DEEC_Translate('en_US');
foreach (['default', 'campaigns', 'contacts'] as $domain) $translate->loadDir($domain, $root . '/languages/en_US/' . $domain);
Zend_Registry::set('DEEC_Translate', $translate);
$view = new Zend_View();
$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
$view->addHelperPath($root . '/application/modules/campaigns/views/helpers', 'Zend_View_Helper');
$view->setScriptPath($root . '/application/views/scripts');
$view->addScriptPath($root . '/application/modules/campaigns/views/scripts');
$view->baseUrl = '';

require_once $root . '/application/modules/campaigns/controllers/CampaignController.php';
final class CampaignTestFlash extends Zend_Controller_Action_Helper_Abstract
{
	public static array $messages = [];
	public function getName() { return 'FlashMessenger'; }
	public function addMessage($message) { self::$messages[] = $message; return $this; }
	public function getMessages() { return []; }
}
final class CampaignTestController extends Campaigns_CampaignController
{
	public function init() { global $view; $this->view = $view; $this->_date = date('Y-m-d H:i:s'); $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
	public function viewAssigns(array $row): array { return $this->getViewAssigns($row, null); }
}
$front = Zend_Controller_Front::getInstance();
$front->setParam('noViewRenderer', true)->getRouter()->addDefaultRoutes();
Zend_Controller_Action_HelperBroker::addPath($root . '/application/controllers/helpers', 'Application_Controller_Action_Helper');
Zend_Controller_Action_HelperBroker::addHelper(new CampaignTestFlash());
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Layout::startMvc();

function login(int $userId, int $clientId = 7): void
{
	global $pdo;
	$statement = $pdo->prepare('SELECT * FROM user WHERE id = ?');
	$statement->execute([$userId]);
	Zend_Registry::set('User', $statement->fetch(PDO::FETCH_ASSOC));
	Zend_Registry::set('Client', ['id' => $clientId, 'parentid' => $clientId === 8 ? 7 : 0]);
}
// Dispatches one campaign action and returns [HTTP status, body, decoded JSON or null, exception class or null].
function campaign(string $action, array $params = [], ?array $post = null): array
{
	global $front;
	$_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
	$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
	$_POST = $post ?? [];
	$request = new Zend_Controller_Request_Http('https://erp.example.invalid/campaigns/campaign/' . $action);
	$request->setModuleName('campaigns')->setControllerName('campaign')->setActionName($action)->setParams($params + ['module' => 'campaigns', 'controller' => 'campaign', 'action' => $action]);
	if ($post !== null) $request->setPost($post);
	$response = new Zend_Controller_Response_Http();
	$front->setRequest($request)->setResponse($response);
	$controller = new CampaignTestController($request, $response);
	$exception = null;
	ob_start();
	try { $controller->{$action . 'Action'}(); }
	catch (Exception $e) { $exception = get_class($e) . ': ' . $e->getMessage(); }
	$output = ob_get_clean();
	$body = $response->getBody() . $output;
	return [$response->getHttpResponseCode(), $body, json_decode($body, true), $exception, $response];
}
function save(int $id, array $post): array { return campaign('edit', ['id' => $id], $post); }

// Regular auto-save of form fields, email fields and the toolbar state keeps working.
login(42);
[$status, , $json] = save(501, ['title' => 'Spring campaign']);
$saved = $row(501);
check($status === 200 && ($json['ok'] ?? null) === true && ($json['values']['title'] ?? null) === 'Spring campaign', 'Title auto-save failed or lost the standard save response');
check($saved['title'] === 'Spring campaign' && $saved['contactperson'] === 'Alice' && (int)$saved['modifiedby'] === 42, 'Title auto-save did not persist with editor metadata');
$email = ['subject' => 'Spring offer', 'body' => '<p>Dear customer</p>[SIGNATURE]', 'cc' => 'cc@client7.example.invalid', 'bcc' => '', 'replyto' => 'reply@client7.example.invalid'];
foreach ($email as $field => $value) check((save(501, [$field => $value])[2]['ok'] ?? null) === true, 'Email field auto-save failed: ' . $field);
$saved = $row(501);
check([$saved['emailsubject'], $saved['emailbody'], $saved['emailcc'], $saved['emailbcc'], $saved['emailreplyto']] === array_values($email), 'Email fields were not stored in the campaign email columns');
$fields = ['interval' => ['15', 15], 'batchsize' => ['50', 50], 'startwindow' => ['08:30', '08:30:00'], 'endwindow' => ['late', null], 'startdate' => ['13.12.2026', '2026-12-13 00:00:00'],
	'duedate' => ['31.12.2026 18:30', '2026-12-31 18:30:00'], 'activated' => ['1', 1], 'contactsubcat' => ['1', 1], 'contactcatid' => ['301', 301], 'priority' => ['3', 3], 'timezone' => ['Europe/Berlin', 'Europe/Berlin'],
	'remindertype' => ['email', 'email'], 'reminder' => ['1', 1], 'unsubscribeurl' => ['https://client7.example.invalid/out', 'https://client7.example.invalid/out'], 'description' => ['Plan', 'Plan'], 'notes' => ['Note', 'Note'], 'info' => ['Info', 'Info'],
	'contactcatid ' => ['0', 0]];
foreach ($fields as $field => [$value, $expected]) {
	$field = trim($field);
	[, , $json] = save(501, [$field => $value]);
	$stored = $row(501)[$field];
	check(($json['ok'] ?? null) === true && ($expected === null ? $stored === null : (string)$stored === (string)$expected), "Auto-save of $field changed: " . var_export($stored, true));
}
foreach (['101', '104', '100'] as $state) check((save(501, ['state' => $state])[2]['ok'] ?? null) === true && (int)$row(501)['state'] === (int)$state, 'Toolbar state change failed: ' . $state);

// Internal, unknown and server-controlled columns are never written, alone or next to a valid field.
$internal = ['deleted' => '1', 'completed' => '1', 'cancelled' => '1', 'clientid' => '9', 'createdby' => '50', 'created' => '2000-01-01 00:00:00', 'lastsent' => '2000-01-01 00:00:00', 'contactperson' => 'Forged',
	'modifiedby' => '50', 'locked' => '50', 'lockedtime' => '2000-01-01 00:00:00', 'pinned' => '1', 'expectedrevenue' => '1', 'currency' => 'XXX', 'emailattachment' => 'x', 'header' => '<script>', 'id' => '502', 'clientid ' => '9'];
$before = $data(501);
[$status, , $json] = save(501, $internal);
check(($json['ok'] ?? null) === false && $data(501) === $before, 'Request with only internal fields changed the campaign or reported success');
[, , $json] = save(501, ['title' => 'Mixed'] + $internal);
$after = $row(501);
check(($json['ok'] ?? null) === true && $after['title'] === 'Mixed' && array_keys($json['values']) === ['title', 'contactperson'], 'Valid field next to internal fields was not saved alone');
foreach (['deleted', 'completed', 'cancelled', 'clientid', 'createdby', 'created', 'lastsent', 'pinned', 'expectedrevenue', 'currency', 'emailattachment', 'header'] as $column) {
	check($after[$column] === $before[$column], 'Internal column was written: ' . $column);
}
check($after['contactperson'] === 'Alice' && (int)$after['modifiedby'] === 42 && (int)$after['locked'] === 42, 'Server-controlled editor or lock fields were taken from the request');
check(($row(502)['title'] ?? '') === 'Foreign campaign', 'Posted id redirected the save to another campaign');

// Invalid values are rejected with field errors and leave the campaign unchanged.
$invalid = ['contactcatid' => ['302', 'abc', '-1'], 'priority' => ['9', 'high'], 'timezone' => ['UTC'], 'remindertype' => ['sms'], 'state' => ['105', '106', '999', 'x'], 'batchsize' => ['5000', '0'],
	'interval' => ['0', 'x'], 'responsible' => ['', 'abc', '42 OR 1=1', '1e1'], 'body' => [['x']], 'title' => [['x']], 'subject' => [['x']], 'activated' => [['1']]];
$before = $data(501);
foreach ($invalid as $field => $values) {
	foreach ($values as $value) {
		[$status, , $json] = save(501, [$field => $value]);
		check(($json['ok'] ?? null) === false && !empty($json['errors'][$field]) && $data(501) === $before, "Invalid $field was accepted: " . json_encode($value));
	}
}

// The responsible user must be an active user allowed to send for the campaign's client.
$message = $translate->t('CAMPAIGNS_RESPONSIBLE_NOT_AUTHORIZED');
foreach ([50 => 'foreign tenant user', 51 => 'foreign administrator', 44 => 'deactivated user', 45 => 'deleted user', 61 => 'user of a deleted client', 999 => 'unknown user'] as $userId => $case) {
	[, , $json] = save(501, ['responsible' => (string)$userId]);
	check(($json['ok'] ?? null) === false && ($json['errors']['responsible'] ?? null) === [$message] && $message !== 'CAMPAIGNS_RESPONSIBLE_NOT_AUTHORIZED' && $data(501) === $before, 'Responsible was accepted: ' . $case);
}
foreach ([43 => 'colleague', 60 => 'user of the child client', 42 => 'current user'] as $userId => $case) {
	[, , $json] = save(501, ['responsible' => (string)$userId]);
	check(($json['ok'] ?? null) === true && (int)$row(501)['responsible'] === $userId, 'Responsible was rejected: ' . $case);
}
// A foreign administrator may send only campaigns they created, also after switching into the client.
login(51, 7);
insert('campaign', ['id' => 504, 'clientid' => 7, 'createdby' => 51, 'responsible' => 51, 'title' => 'Operator campaign'] + $campaign);
check((save(504, ['responsible' => '51'])[2]['ok'] ?? null) === true && (save(501, ['responsible' => '51'])[2]['ok'] ?? null) === false, 'Administrator sender rule changed');
login(42);

// Campaigns of other tenants stay unreachable for edit, copy and the contact-data lists.
$foreign = $data(502);
$count = $campaignCount();
foreach ([['edit', ['title' => 'Taken over']], ['edit', ['responsible' => '42']], ['copy', null], ['recipients', null], ['errors', null]] as [$action, $post]) {
	[$status, $body, , $exception] = campaign($action, ['id' => 502], $post);
	check(($exception !== null || !str_contains($body, 'client9')) && !str_contains($body, 'Foreign'), 'Foreign campaign data was reachable through ' . $action);
}
check($data(502) === $foreign && $campaignCount() === $count, 'Foreign campaign was changed or copied');
check(campaign('edit', ['id' => 503], ['title' => 'Reopened'])[4]->isRedirect() && $row(503)['title'] === 'Completed campaign', 'Completed campaign became editable');

// Recipient and delivery error lists require the contacts view permission.
[$status, $body] = campaign('recipients', ['id' => 501], []);
check($status === 200 && str_contains($body, 'data-pagination-change="getCampaignRecipients"') && str_contains($body, 'Own Recipient GmbH') && !str_contains($body, 'Foreign'), 'Authorized recipient list changed');
[$status, $body] = campaign('errors', ['id' => 501]);
check($status === 200 && str_contains($body, 'data-campaign-errors') && str_contains($body, 'bounced@client7.example.invalid') && !str_contains($body, 'client9'), 'Authorized delivery error list changed');
check((new CampaignTestController(new Zend_Controller_Request_Http(), new Zend_Controller_Response_Http()))->viewAssigns($row(501)) === ['canViewContacts' => true], 'Authorized user lost the contact tabs');
login(46);
foreach (['recipients' => [], 'errors' => null] as $action => $post) {
	[$status, $body, $json] = campaign($action, ['id' => 501], $post);
	check($status === 403 && $json === ['ok' => false, 'message' => 'MESSAGES_ACCESS_DENIED'] && !str_contains($body, 'client7') && !str_contains($body, 'Recipient'), 'Contact data was listed without contacts permission: ' . $action);
}
check((new CampaignTestController(new Zend_Controller_Request_Http(), new Zend_Controller_Response_Http()))->viewAssigns($row(501)) === ['canViewContacts' => false], 'Contact tabs are offered without contacts permission');
foreach (['edit', 'view'] as $template) {
	foreach ([true, false] as $allowed) {
		$view->clearVars();
		$view->form = new Campaigns_Form_Campaign();
		$view->canViewContacts = $allowed;
		$view->emailForm = new Contacts_Form_Emailmessage();
		$view->attachments = [];
		$html = $view->render('campaign/' . $template . '.phtml');
		check(str_contains($html, 'id="campaign-recipients"') === $allowed && str_contains($html, 'id="campaign-errors"') === $allowed && str_contains($html, '#taboverview'), "Contact tabs visibility changed in $template view");
	}
}
// Campaign editing itself stays available without contacts permission (after the editing lock of the first user is released).
$pdo->exec('UPDATE campaign SET locked = 0, lockedtime = NULL');
check((save(501, ['title' => 'Edited without contacts'])[2]['ok'] ?? null) === true, 'Campaign editing requires contacts permission');
// Copy and reply addresses receive every recipient's message or answer: without the contacts view permission they stay as
// they are, also next to other fields (nothing is saved), while the unchanged value and the other fields remain editable.
$message = $translate->t('CAMPAIGNS_RECIPIENT_DATA_FIELDS');
check($message !== 'CAMPAIGNS_RECIPIENT_DATA_FIELDS', 'Copy address notice is not translated');
$fields = ['cc' => 'emailcc', 'bcc' => 'emailbcc', 'replyto' => 'emailreplyto'];
foreach ($fields as $field => $column) {
	$before = $data(501);
	// Adding an address (empty bcc of the fixture), replacing or clearing one (cc, replyto), alone or next to a title.
	foreach ([[$field => 'eve@outside.example.invalid'], [$field => (string)$before[$column] === '' ? 'eve2@outside.example.invalid' : ''], ['title' => 'Copy to myself', $field => 'eve@outside.example.invalid']] as $post) {
		[$status, , $json] = save(501, $post);
		check($status === 200 && $json === ['ok' => false, 'errors' => [$field => [$message]]] && $data(501) === $before, 'Copy address changed without contacts permission: ' . json_encode($post));
	}
	check((save(501, [$field => (string)$before[$column], 'subject' => 'Same ' . $field])[2]['ok'] ?? null) === true && $row(501)['emailsubject'] === 'Same ' . $field
		&& $row(501)[$column] === $before[$column], 'Unchanged copy address blocked other fields: ' . $field);
}
check((save(501, ['body' => '<p>Edited body</p>'])[2]['ok'] ?? null) === true && $row(501)['emailbody'] === '<p>Edited body</p>', 'Campaign body requires contacts permission');
$stored = $row(501);
login(42);
$pdo->exec('UPDATE campaign SET locked = 0, lockedtime = NULL');
foreach ($fields as $field => $column) {
	check((save(501, [$field => 'archive@client7.example.invalid'])[2]['ok'] ?? null) === true && $row(501)[$column] === 'archive@client7.example.invalid'
		&& (save(501, [$field => $stored[$column]])[2]['ok'] ?? null) === true && $row(501)[$column] === $stored[$column], 'Contacts permission no longer allows the copy address: ' . $field);
}

// Browser fixtures for campaign-security-ui.py: the real edit page (GET) and real save responses of the controller.
Zend_Registry::set('Zend_Currency', new Zend_Currency(['locale' => 'de_DE', 'precision' => 2]));
mkdir($work . '/ui', 0700);
$page = static function (int $userId, int $id = 501, int $clientId = 7) use ($view, $pdo, $work): string {
	login($userId, $clientId);
	$pdo->exec('UPDATE campaign SET locked = 0, lockedtime = NULL');
	$view->clearVars();
	// Option lists are cached per request; each page is a new request.
	if (Zend_Controller_Action_HelperBroker::hasHelper('Options')) Zend_Controller_Action_HelperBroker::removeHelper('Options');
	[$status, , , $exception] = campaign('edit', ['id' => $id]);
	check($status === 200 && $exception === null && $view->form instanceof Campaigns_Form_Campaign, 'Campaign edit page failed: ' . $exception);
	return '<div class="dw-toolbar">' . $view->toolbar->renderElement('state') . '</div>' . $view->render('campaign/edit.phtml');
};
file_put_contents($work . '/ui/edit-restricted.html', $page(46));
file_put_contents($work . '/ui/edit-allowed.html', $page(42));
// Without the contacts view permission the copy and reply addresses are shown read-only with the reason.
$input = static fn(string $html, string $name): string => preg_match('/<input[^>]*name="' . $name . '"[^>]*>/', $html, $match) ? $match[0] : '';
foreach (['restricted' => true, 'allowed' => false] as $file => $restricted) {
	$html = file_get_contents($work . '/ui/edit-' . $file . '.html');
	foreach (['cc', 'bcc', 'replyto', 'subject'] as $name) {
		check($input($html, $name) !== '' && str_contains($input($html, $name), 'readonly') === ($restricted && $name !== 'subject'), "Read-only state of $name changed on the $file page");
	}
	check(substr_count($html, htmlspecialchars($message)) === ($restricted ? 1 : 0) && (!$restricted || preg_match('/name="replyto"[^>]*>\\s*<div class="dw-field__description">' . preg_quote(htmlspecialchars($message), '/') . '/', $html)), "Copy address reason shown wrongly on the $file page");
}
// The responsible selection offers only users who may send for the campaign, by the same rule as saving and the cron.
$options = static fn(string $html): array => preg_match('/<select[^>]*name="responsible".*?<\/select>/s', $html, $select) && preg_match_all('/<option value="(\d+)"/', $select[0], $values) ? array_map('intval', $values[1]) : [];
$description = static fn(string $html): string => preg_match('/name="responsible".*?<\/select>\s*(?:<div class="dw-field__description">(.*?)<\/div>)?/s', $html, $match) ? ($match[1] ?? '') : 'missing';
$notice = static fn(string $key): string => htmlspecialchars($translate->t($key));
$html = file_get_contents($work . '/ui/edit-allowed.html');
check($options($html) === [42, 43, 46] && $description($html) === '', 'Responsible options offer users who cannot send or show a notice: ' . json_encode($options($html)));
// A stored responsible user who lost the right stays visible, with the reason next to the field.
$pdo->exec('UPDATE campaign SET responsible = 44 WHERE id = 501');
$html = $page(42);
check($options($html) === [42, 43, 44, 46] && str_contains($html, '<option value="44" selected') && $description($html) === $notice('CAMPAIGNS_RESPONSIBLE_NOT_AUTHORIZED'), 'Unauthorized stored responsible user is not explained');
$pdo->exec('UPDATE campaign SET responsible = 42 WHERE id = 501');
// Without tenant SMTP the cron sends from the responsible user's own mailbox: colleagues see that, the owner sees when it waits for them.
insert('campaign', ['id' => 505, 'clientid' => 11, 'createdby' => 47, 'responsible' => 47, 'title' => 'Mailbox campaign'] + $campaign);
$html = $page(48, 505, 11);
check($options($html) === [47, 48] && $description($html) === $notice('CAMPAIGNS_RESPONSIBLE_MAILBOX') && $notice('CAMPAIGNS_RESPONSIBLE_MAILBOX') !== 'CAMPAIGNS_RESPONSIBLE_MAILBOX', 'Colleague is not told about the personal mailbox');
file_put_contents($work . '/ui/edit-mailbox.html', $html);
check($description($page(47, 505, 11)) === '', 'Owner of an untouched personal mailbox campaign sees a notice');
$pdo->exec('UPDATE campaign SET locked = 0, lockedtime = NULL');
login(48, 11);
check((save(505, ['subject' => 'Changed by Gina'])[2]['ok'] ?? null) === true && (int)$row(505)['modifiedby'] === 48, 'Colleague could not edit the campaign');
check($description($page(47, 505, 11)) === $notice('CAMPAIGNS_RESPONSIBLE_MAILBOX_CONFIRM'), 'Owner is not told that the campaign waits for their own save');
check((save(505, ['title' => 'Checked by Finn'])[2]['ok'] ?? null) === true && $description($page(47, 505, 11)) === '', 'Own save of the owner does not release the campaign');
// A later attachment of someone else needs the owner's save again; the owner's own attachments do not.
$pdo->exec("UPDATE campaign SET modified = '2026-12-01 10:00:00' WHERE id = 505");
insert('emailattachment', ['documentid' => 505, 'module' => 'campaigns', 'controller' => 'campaign', 'clientid' => 11, 'filename' => 'own.pdf', 'filesize' => 1, 'uploaded' => '2026-12-01 11:00:00', 'uploadedby' => 47]);
check($description($page(47, 505, 11)) === '', 'Own attachment requires another save');
insert('emailattachment', ['documentid' => 505, 'module' => 'campaigns', 'controller' => 'campaign', 'clientid' => 11, 'filename' => 'added.pdf', 'filesize' => 1, 'uploaded' => '2026-12-01 10:00:00', 'uploadedby' => 48]);
check($description($page(47, 505, 11)) === $notice('CAMPAIGNS_RESPONSIBLE_MAILBOX_CONFIRM'), 'Attachment of a colleague was released without the owner');
$pdo->exec("UPDATE campaign SET modified = '2026-12-01 10:00:01' WHERE id = 505");
check($description($page(47, 505, 11)) === '', 'Attachment older than the owner\'s save still blocks');
foreach ([
	[['responsible' => 47, 'createdby' => 47, 'created' => '2026-12-01 09:00:00'], [], true, 'created by the owner'],
	[['responsible' => 47, 'createdby' => 48, 'created' => '2026-12-01 09:00:00'], [], false, 'created by a colleague'],
	[['responsible' => 47, 'createdby' => 48, 'modifiedby' => 47, 'modified' => '2026-12-01 10:00:00'], [], true, 'saved by the owner'],
	[['responsible' => 47, 'createdby' => 47, 'modifiedby' => 48, 'modified' => '2026-12-01 10:00:00'], [], false, 'saved by a colleague'],
	[['responsible' => 0, 'createdby' => 0], [], false, 'without responsible user'],
	[['responsible' => 47, 'createdby' => 47, 'created' => '2026-12-01 10:00:00'], [['uploadedby' => 0, 'uploaded' => '2026-12-01 10:00:00']], false, 'attachment of the same second by someone else'],
] as [$state, $files, $expected, $case]) check(DEEC_User::campaignConfirmedBySender($state, $files) === $expected, 'Personal mailbox release changed: ' . $case);
$pdo->exec('UPDATE campaign SET locked = 0, lockedtime = NULL');
login(42);
$responses = [];
foreach ([['title', 'Browser title'], ['responsible', '44'], ['responsible', '43'], ['batchsize', '5000'], ['state', '101']] as [$field, $value]) {
	$responses[$field . '=' . $value] = save(501, [$field => $value])[1];
}
file_put_contents($work . '/ui/responses.json', json_encode($responses));
login(42);

// Copy keeps an authorized responsible user and replaces a legacy unauthorized one with the copying user.
$pdo->exec('UPDATE campaign SET responsible = 43 WHERE id = 501');
$count = $campaignCount();
// Known pre-existing defect outside this test: the schema has no campaignpos table, so copying positions fails after the copy was created.
$copyFailure = campaign('copy', ['id' => 501])[3];
check($copyFailure === null || str_contains($copyFailure, "campaignpos' doesn't exist"), 'Campaign copy failed: ' . $copyFailure);
$copy = $row((int)$pdo->query('SELECT MAX(id) FROM campaign')->fetchColumn());
check($campaignCount() === $count + 1 && (int)$copy['responsible'] === 43 && (int)$copy['clientid'] === 7 && (int)$copy['createdby'] === 42 && (int)$copy['activated'] === 0, 'Copy changed the authorized responsible user');
$pdo->exec('UPDATE campaign SET responsible = 50 WHERE id = 501');
campaign('copy', ['id' => 501]);
$copy = $row((int)$pdo->query('SELECT MAX(id) FROM campaign')->fetchColumn());
check((int)$copy['responsible'] === 42, 'Copy kept an unauthorized responsible user');
$pdo->exec('UPDATE campaign SET responsible = 42 WHERE id = 501');

// New campaigns start with the creating user as responsible sender.
[, , , , $response] = campaign('add');
$added = $row((int)$pdo->query('SELECT MAX(id) FROM campaign')->fetchColumn());
check($response->isRedirect() && (int)$added['responsible'] === 42 && (int)$added['clientid'] === 7 && (int)$added['state'] === 100, 'Campaign creation changed');
$pdo->exec('UPDATE campaign SET activated = 0');

// Cron: the real cron script on a temporary installation with a simulated SMTP transport.
$cron = $work . '/cron';
foreach (['configs', 'logs', 'library/PHPMailer'] as $dir) mkdir($cron . '/' . $dir, 0700, true);
foreach (['index.php', 'cron.php'] as $file) copy($root . '/' . $file, $cron . '/' . $file);
symlink($root . '/application', $cron . '/application');
foreach (['application.ini', 'version.php'] as $file) symlink($root . '/configs/' . $file, $cron . '/configs/' . $file);
foreach (scandir($root . '/library') as $entry) if (!in_array($entry, ['.', '..', 'PHPMailer'], true)) symlink($root . '/library/' . $entry, $cron . '/library/' . $entry);
file_put_contents($cron . '/configs/database.ini', "[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\nresources.db.params.username = root\nresources.db.params.password = \"\"\nresources.db.params.dbname = dewawi_campaign_test\nresources.db.params.charset = utf8mb4\n");
// The cron installation uses the same key and allows the loopback test servers for password logins.
copy(BASE_PATH . '/configs/mail-credentials.key', $cron . '/configs/mail-credentials.key');
file_put_contents($cron . '/configs/mail.ini', "[network]\nallow[] = 127.0.0.0/8\n");
foreach (['SMTP.php', 'Exception.php'] as $file) file_put_contents($cron . '/library/PHPMailer/' . $file, "<?php // Simulated transport only.\n");
file_put_contents($cron . '/library/PHPMailer/PHPMailer.php', <<<'PHP'
<?php
namespace PHPMailer\PHPMailer;

// Simulated SMTP transport: records the connection and sender data and never opens a connection.
#[\AllowDynamicProperties]
class PHPMailer
{
	public string $ErrorInfo = '';
	private array $from = [];
	private array $envelope = ['to' => [], 'cc' => [], 'bcc' => []];
	public function isSMTP() {}
	public function isHTML($html = true) {}
	public function setFrom($address, $name = '') { $this->from = [$address, $name]; return true; }
	public function __call($name, $args)
	{
		$key = ['addAddress' => 'to', 'addCC' => 'cc', 'addBCC' => 'bcc'][$name] ?? null;
		if ($key) $this->envelope[$key][] = $args[0];
		return true;
	}
	public function getToAddresses() { return array_map(fn($v) => [$v, ''], $this->envelope['to']); }
	public function getCcAddresses() { return array_map(fn($v) => [$v, ''], $this->envelope['cc']); }
	public function getBccAddresses() { return array_map(fn($v) => [$v, ''], $this->envelope['bcc']); }
	public function preSend() { return true; }
	public function postSend()
	{
		file_put_contents(dirname(__DIR__, 2) . '/transport.jsonl', json_encode(['host' => $this->Host, 'peer' => $this->SMTPOptions['ssl']['peer_name'] ?? null, 'verify' => $this->SMTPOptions['ssl']['verify_peer'] ?? null, 'secure' => $this->SMTPSecure, 'username' => $this->Username, 'password' => $this->Password, 'from' => $this->from[0],
			'name' => $this->from[1], 'to' => $this->envelope['to'], 'body' => $this->Body]) . "\n", FILE_APPEND);
		return true;
	}
}
PHP);
$cronCampaigns = [
	601 => [7, 42, 42, 'tenant SMTP, own user'],
	602 => [11, 47, 47, 'personal SMTP, own user'],
	603 => [11, 47, 50, 'foreign user with personal SMTP'],
	604 => [7, 42, 50, 'foreign user via tenant SMTP'],
	605 => [7, 42, 44, 'deactivated user'],
	606 => [8, 42, 42, 'parent user for child client'],
	610 => [7, 42, 60, 'child client user for parent client'],
	607 => [7, 51, 51, 'administrator who created the campaign'],
	608 => [7, 42, 51, 'administrator who did not create the campaign'],
	609 => [7, 42, 61, 'user of a deleted client'],
	611 => [11, 48, 47, 'personal mailbox of a user who never saved the campaign'],
	612 => [11, 48, 47, 'personal mailbox after the owner saved the campaign'],
	613 => [11, 47, 47, 'personal mailbox with a later attachment of a colleague'],
	614 => [11, 47, 47, 'personal mailbox after a colleague changed the campaign'],
	615 => [7, 43, 42, 'tenant SMTP after a colleague prepared the campaign'],
];
foreach ($cronCampaigns as $id => [$clientId, $createdBy, $responsible]) {
	insert('campaign', ['id' => $id, 'clientid' => $clientId, 'createdby' => $createdBy, 'responsible' => $responsible, 'title' => 'Cron ' . $id, 'activated' => 1, 'emailbody' => "Campaign $id [SIGNATURE]"] + $campaign);
}
$pdo->exec("UPDATE campaign SET modifiedby = 47, modified = '2026-12-01 10:00:00' WHERE id IN (612, 613)");
$pdo->exec("UPDATE campaign SET modifiedby = 48, modified = '2026-12-01 10:00:00' WHERE id = 614");
$pdo->exec("UPDATE campaign SET modifiedby = 43, modified = '2026-12-01 10:00:00' WHERE id = 615");
insert('emailattachment', ['documentid' => 613, 'module' => 'campaigns', 'controller' => 'campaign', 'clientid' => 11, 'filename' => 'added.pdf', 'filesize' => 1, 'uploaded' => '2026-12-01 10:00:05', 'uploadedby' => 48]);
$run = proc_open(['php', '-d', 'mysqli.default_socket=' . $socket, '-d', 'pdo_mysql.default_socket=' . $socket, 'cron.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cron, ['PATH' => getenv('PATH')]);
$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
check(proc_close($run) === 0 && $stdout === '' && $stderr === '', "Cron run failed: $stdout $stderr");
$deliveries = [];
foreach (array_filter(explode("\n", (is_file($cron . '/transport.jsonl') ? file_get_contents($cron . '/transport.jsonl') : ''))) as $line) {
	$delivery = json_decode($line, true);
	preg_match('/Campaign (\d+)/', $delivery['body'], $match);
	$deliveries[(int)$match[1]][] = $delivery;
}
$log = file_get_contents($cron . '/logs/cron.log');
$sent = static fn(int $id): bool => !empty($deliveries[$id]);
check($sent(601) && $deliveries[601][0]['host'] === '127.0.0.7' && $deliveries[601][0]['peer'] === '127.0.0.7' && $deliveries[601][0]['verify'] === true && $deliveries[601][0]['secure'] === 'tls'
	&& $deliveries[601][0]['username'] === 'tenant7-user' && $deliveries[601][0]['password'] === 'tenant7-secret' && $deliveries[601][0]['from'] === 'user42@client7.example.invalid'
	&& $deliveries[601][0]['to'] === ['recipient@client7.example.invalid'] && str_contains($deliveries[601][0]['body'], 'Signature of user 42'), 'Authorized campaign was not sent with the tenant SMTP account');
check($sent(602) && $deliveries[602][0]['host'] === '127.0.1.47' && $deliveries[602][0]['secure'] === 'ssl' && $deliveries[602][0]['username'] === 'smtp47@client11.example.invalid' && $deliveries[602][0]['password'] === 'secret-47'
	&& $deliveries[602][0]['from'] === 'smtp47@client11.example.invalid', 'Authorized personal SMTP sending was changed');
check($sent(610) && $deliveries[610][0]['host'] === '127.0.0.7' && $deliveries[610][0]['from'] === 'user60@client8.example.invalid', 'Child client user can no longer send for the parent client');
// The parent user passes the sender check; the existing suppression policy still blocks marketing from child clients.
check(!$sent(606) && !str_contains($log, 'Campaign 606 skipped') && str_contains($log, 'Campaign 606 send error: Shared marketing scope requires an explicit policy'), 'Sender check or shared marketing policy changed for child clients');
check($sent(607) && $deliveries[607][0]['from'] === 'user51@client9.example.invalid', 'Administrator can no longer send own campaigns');
// Personal mailboxes send only what their owner saved last; tenant SMTP keeps sending campaigns prepared by colleagues.
check($sent(612) && $deliveries[612][0]['host'] === '127.0.1.47' && $deliveries[612][0]['password'] === 'secret-47' && $deliveries[612][0]['from'] === 'smtp47@client11.example.invalid', 'Campaign saved by the mailbox owner was not sent');
check($sent(615) && $deliveries[615][0]['host'] === '127.0.0.7' && $deliveries[615][0]['password'] === 'tenant7-secret' && $deliveries[615][0]['from'] === 'user42@client7.example.invalid', 'Tenant SMTP delegation changed');
foreach ([611, 613, 614] as $id) {
	check(!$sent($id) && $row($id)['lastsent'] === null && str_contains($log, "Campaign $id send error: Campaign awaits the responsible user's own save to send from their mailbox"), 'Cron used a personal mailbox without its owner: ' . $cronCampaigns[$id][3]);
}
foreach ([603, 604, 605, 608, 609] as $id) {
	check(!$sent($id) && $row($id)['lastsent'] === null && str_contains($log, "Campaign $id skipped: responsible user is not authorized to send for this client."), 'Cron sent with an unauthorized responsible user: ' . $cronCampaigns[$id][3]);
}
$transport = (is_file($cron . '/transport.jsonl') ? file_get_contents($cron . '/transport.jsonl') : '');
foreach (['secret-50', 'user50', 'smtp50', 'Signature of user 50', 'secret-44', 'secret-61', 'user61'] as $secret) check(!str_contains($transport, $secret), 'Unauthorized sender data reached the transport: ' . $secret);
ksort($deliveries);
check(array_map('count', $deliveries) === [601 => 1, 602 => 1, 607 => 1, 610 => 1, 612 => 1, 615 => 1], 'Cron sent unexpected messages');
check((int)$pdo->query('SELECT COUNT(*) FROM emailmessage WHERE campaignid IN (603, 604, 605, 608, 609, 611, 613, 614)')->fetchColumn() === 0, 'Skipped campaigns stored messages');

echo "PASS $checks campaign security checks\n";
