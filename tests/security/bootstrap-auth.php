<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run with: php tests/security/bootstrap-auth.php (in-memory fixtures, no database required).
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
define('BASE_PATH', $root);
define('APPLICATION_PATH', $root . '/application');
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require_once 'Zend/Application.php';

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

// Use the real resource loader, bootstrap and table models with isolated database I/O.
$application = new Zend_Application('testing', [
    'bootstrap' => ['path' => APPLICATION_PATH . '/Bootstrap.php', 'class' => 'Bootstrap'],
    'appnamespace' => 'Application',
    'resources' => [
        'frontController' => [
            'controllerDirectory' => APPLICATION_PATH . '/controllers',
            'moduleDirectory' => APPLICATION_PATH . '/modules',
        ],
        'modules' => [],
        'view' => [],
    ],
]);
require_once __DIR__ . '/fixtures/client-switch.php';
require_once 'DEEC/Session.php';

class BootstrapAuthDbResource extends Zend_Application_Resource_ResourceAbstract {
    public $_explicitType = 'db';
    public ClientSwitchFixtureAdapter $adapter;
    public function init() {
        Zend_Db_Table::setDefaultAdapter($this->adapter);
        return $this->adapter;
    }
}

Zend_Session::$_unitTestEnabled = true;
Zend_Session::start();

$account = [
    'id' => 42, 'clientid' => 2, 'admin' => 0, 'activated' => 1, 'deleted' => 0, 'password' => password_hash('Fixture account password', PASSWORD_DEFAULT),
    'username' => 'current-user', 'name' => 'Current name', 'email' => 'current@example.test',
    'emailsender' => 'Current sender', 'emailsignature' => 'Current signature',
    'smtphost' => 'smtp.example.test', 'smtpuser' => 'current-mailer', 'smtppass' => 'fixture-secret',
    'smtpcredential' => 'v2:fixture-ciphertext', 'smtpbinding' => str_repeat('a', 64),
];
$clients = [
    ['id' => 1, 'parentid' => 0, 'company' => 'Parent', 'deleted' => 0],
    ['id' => 2, 'parentid' => 1, 'company' => 'Home', 'deleted' => 0],
    ['id' => 3, 'parentid' => 1, 'company' => 'Sibling', 'deleted' => 0],
    ['id' => 4, 'parentid' => 2, 'company' => 'Child', 'deleted' => 0],
    ['id' => 5, 'parentid' => 2, 'company' => 'Deleted child', 'deleted' => 1],
    ['id' => 6, 'parentid' => 0, 'company' => 'Other company', 'deleted' => 0],
];

function bootstrapAccount(?array $account, array $clients, $selected, array $identityChanges = [], string $resource = 'Client', bool $legacyIdentity = false, array $session = []): array {
    global $application;
    Zend_Controller_Front::getInstance()->resetInstance();
    Zend_Registry::_unsetInstance();
    $auth = Zend_Auth::getInstance();
    $auth->setStorage(new Zend_Auth_Storage_Session());
    $identity = (object)array_replace([
        'id' => 42, 'clientid' => $selected, 'admin' => 1, 'activated' => 1, 'deleted' => 0,
        'username' => 'old-user', 'name' => 'Old name', 'email' => 'old@example.test',
        'emailsender' => '', 'emailsignature' => '', 'smtphost' => '', 'smtpuser' => '', 'smtppass' => '',
        'language' => 'de_DE',
    ], $identityChanges);
    if ($legacyIdentity) $identity = new Zend_Db_Table_Row(['data' => (array)$identity]);
    $auth->getStorage()->write($identity);
    // Without login metadata, as in sessions from before the server-side limits, unless a case sets it.
    unset($_SESSION[DEEC_Session::AUTH_KEY], $_SESSION[DEEC_Session::PASSWORD_CHANGE_KEY], $_SESSION['FlashMessenger']);
    $_SESSION = array_replace($_SESSION, [DEEC_Session::REMEMBER_KEY => false], $session);

    $adapter = new ClientSwitchFixtureAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
    $adapter->users = $account ? [$account] : [];
    $adapter->clients = $clients;
    $database = new BootstrapAuthDbResource();
    $database->adapter = $adapter;
    $bootstrap = new Bootstrap($application);
    $bootstrap->registerPluginResource($database);
    $bootstrap->bootstrap($resource);
    return [$bootstrap, $adapter, $auth];
}

$checks = 0;
foreach ([1, 2, 4] as $selected) {
    [$bootstrap, $adapter, $auth] = bootstrapAccount($account, $clients, $selected);
    check($auth->hasIdentity(), 'Authorized client lost authentication');
    $user = Zend_Registry::get('User');
    check($user['clientid'] === $selected && Zend_Registry::get('Client')['id'] === $selected, 'Selected client was reset or not loaded');
    foreach (['admin', 'username', 'name', 'email', 'emailsender', 'emailsignature', 'smtphost', 'smtpuser'] as $field) {
        check($user[$field] === $account[$field], 'Stale account field used: ' . $field);
    }
    // The session keeps only the account and client selection; account data, SMTP secrets and the password hash stay out.
    check(array_keys((array)$auth->getIdentity()) === ['id', 'clientid', 'language'] && $auth->getIdentity()->id === 42, 'Session identity holds more than the account and client');
    foreach (['smtppass', 'smtpcredential', 'smtpbinding', 'password'] as $field) {
        check(!array_key_exists($field, $user), 'Secret kept in the registry: ' . $field);
    }
    check(!str_contains(serialize($_SESSION), 'fixture-secret') && !str_contains(serialize($_SESSION), 'fixture-ciphertext') && !str_contains(serialize($_SESSION), $account['password']), 'Secret serialized into the session');
    check($auth->getIdentity()->language === 'de_DE', 'Session language was lost');
    check($adapter->users[0]['clientid'] === 2, 'Switching modified the account assignment');
    check($bootstrap->hasResource('db') && $bootstrap->hasResource('modules'), 'Authentication dependencies were not bootstrapped');
    if ($selected !== 1) {
        $client = Zend_Registry::get('Client');
        check($client['modules']['contacts'] === $client['parentid'] && $client['modules']['items'] === $client['parentid'], 'Shared contacts or items changed owner');
        foreach (['sales', 'purchases', 'processes', 'statistics'] as $module) {
            check($client['modules'][$module] === $selected, 'Business data changed owner: ' . $module);
        }
    }
    $checks++;
}

// Server-side session limits: sessions from before them start counting, every request is recorded, and idle or
// absolute limits, also for "stay logged in", and a password changed elsewhere end the session with a message.
$fingerprint = hash('sha256', $account['password']);
$ended = static function (string $message): bool {
    return !Zend_Auth::getInstance()->hasIdentity() && !Zend_Registry::isRegistered('User') && !isset($_SESSION[DEEC_Session::REMEMBER_KEY], $_SESSION[DEEC_Session::AUTH_KEY])
        && ($_SESSION['FlashMessenger']['default'] ?? null) === [['type' => 'warning', 'message' => $message]];
};
$now = time();
[, , $auth] = bootstrapAccount($account, $clients, 2);
$state = $_SESSION[DEEC_Session::AUTH_KEY] ?? [];
check($auth->hasIdentity() && $state['password'] === $fingerprint && abs($state['login'] - $now) <= 5 && $state['seen'] === $state['login'] && empty($_SESSION[DEEC_Session::PASSWORD_CHANGE_KEY]), 'Session from before the limits was not adopted');
foreach ([
    'just within the idle limit' => [false, ['login' => $now - 3600, 'seen' => $now - DEEC_Session::IDLE_SECONDS + 60], null],
    'idle' => [false, ['login' => $now - 3600 - DEEC_Session::IDLE_SECONDS, 'seen' => $now - DEEC_Session::IDLE_SECONDS - 60], 'USERS_SESSION_EXPIRED'],
    'absolute' => [false, ['login' => $now - DEEC_Session::ABSOLUTE_SECONDS - 60, 'seen' => $now - 60], 'USERS_SESSION_EXPIRED'],
    'remembered after a weekend' => [true, ['login' => $now - 4 * 86400, 'seen' => $now - 3 * 86400], null],
    'remembered idle' => [true, ['login' => $now - 20 * 86400, 'seen' => $now - DEEC_Session::REMEMBER_IDLE_SECONDS - 60], 'USERS_SESSION_EXPIRED'],
    'remembered absolute' => [true, ['login' => $now - DEEC_Session::REMEMBER_SECONDS - 60, 'seen' => $now - 60], 'USERS_SESSION_EXPIRED'],
    'password changed elsewhere' => [false, ['login' => $now - 60, 'seen' => $now - 60, 'password' => hash('sha256', password_hash('Previous password', PASSWORD_DEFAULT))], 'USERS_SESSION_PASSWORD_CHANGED'],
] as $case => [$remember, $state, $message]) {
    [, , $auth] = bootstrapAccount($account, $clients, 2, [], 'Client', false, [DEEC_Session::REMEMBER_KEY => $remember, DEEC_Session::AUTH_KEY => $state + ['password' => $fingerprint]]);
    if ($message === null) {
        $recorded = $_SESSION[DEEC_Session::AUTH_KEY];
        check($auth->hasIdentity() && $recorded['login'] === $state['login'] && abs($recorded['seen'] - time()) <= 5, 'Valid session was ended or its request not recorded: ' . $case);
    } else {
        check($ended($message), 'Session was not ended on the server: ' . $case);
    }
    $checks++;
}
// A session from before the limits whose account still uses the default password must replace it like after a login.
foreach ([md5('admin'), password_hash('admin', PASSWORD_DEFAULT)] as $hash) {
    [, , $auth] = bootstrapAccount(array_replace($account, ['password' => $hash]), $clients, 2);
    check($auth->hasIdentity() && $_SESSION[DEEC_Session::PASSWORD_CHANGE_KEY] === true, 'Adopted session with the default password was not limited to the password change');
    $checks++;
}
// A password change by the session itself keeps it, under a new fingerprint, and keeps its CSRF scope.
bootstrapAccount($account, $clients, 2);
$token = DEEC_Session::csrfToken();
$changed = password_hash('Changed fixture password', PASSWORD_DEFAULT);
DEEC_Session::passwordChanged($changed);
check($_SESSION[DEEC_Session::AUTH_KEY]['password'] === hash('sha256', $changed) && DEEC_Session::validCsrfToken($token), 'Own password change ended the session or its CSRF token');
[, , $auth] = bootstrapAccount(array_replace($account, ['password' => $changed]), $clients, 2, [], 'Client', false, [DEEC_Session::AUTH_KEY => $_SESSION[DEEC_Session::AUTH_KEY]]);
check($auth->hasIdentity(), 'Session ended after changing its own password');
$checks += 2;

// The existing client plugin must still resolve shared data for the real table models.
foreach (['items' => 1, 'contacts' => 1, 'sales' => 2, 'purchases' => 2, 'processes' => 2, 'statistics' => 2] as $module => $owner) {
    [$bootstrap] = bootstrapAccount($account, $clients, 2);
    $bootstrap->bootstrap('view');
    Zend_Controller_Front::getInstance()->setParam('bootstrap', $bootstrap);
    $request = new Zend_Controller_Request_Http();
    $request->setModuleName($module)->setParams(['module' => $module]);
    $_POST['module'] = $module === 'sales' ? 'contacts' : 'sales';
    (new Application_Plugin_Client())->routeShutdown($request);
    unset($_POST['module']);
    check(Zend_Registry::get('Client')['id'] === $owner, 'Client plugin changed the data owner: ' . $module);
    check(Zend_Registry::get('User')['clientid'] === 2, 'Client plugin changed the selected account client');
    if ($module === 'items') check((new Items_Model_DbTable_Item())->getClientId() === 1, 'Item model lost parent context');
    if ($module === 'contacts') check((new Contacts_Model_DbTable_Contact())->getClientId() === 1, 'Contact model lost parent context');
    $checks++;
}

[, , $auth] = bootstrapAccount($account, $clients, 4, [], 'Client', true);
check($auth->hasIdentity() && $auth->getIdentity()->clientid === 4 && $auth->getIdentity()->language === 'de_DE', 'Legacy row identity lost its selected client or language');
$checks++;

foreach ([3, 5, 6, 999, 0, -1, '2extra', ['2']] as $selected) {
    [, , $auth] = bootstrapAccount($account, $clients, $selected);
    check(!$auth->hasIdentity(), 'Unauthorized or malformed session client retained authentication');
    foreach (['User', 'Client', 'Config'] as $key) check(!Zend_Registry::isRegistered($key), 'Rejected identity published ' . $key);
    check(!isset($_SESSION[DEEC_Session::REMEMBER_KEY]), 'Rejected identity retained remember flag');
    $checks++;
}

foreach ([null, array_replace($account, ['activated' => 0]), array_replace($account, ['deleted' => 1])] as $invalidAccount) {
    [, , $auth] = bootstrapAccount($invalidAccount, $clients, 2);
    check(!$auth->hasIdentity() && !Zend_Registry::isRegistered('User') && !Zend_Registry::isRegistered('Client'), 'Missing or disabled user retained access');
    $checks++;
}

$deletedHome = $clients;
$deletedHome[1]['deleted'] = 1;
[, , $auth] = bootstrapAccount($account, $deletedHome, 1);
check(!$auth->hasIdentity(), 'Deleted home client retained access to parent');
$checks++;

$movedAccount = array_replace($account, ['clientid' => 6]);
[, , $auth] = bootstrapAccount($movedAccount, $clients, 2);
check(!$auth->hasIdentity(), 'Account reassignment retained old company access');
$checks++;

[, , $auth] = bootstrapAccount($account, $clients, 6, ['admin' => 1]);
check(!$auth->hasIdentity(), 'Revoked administrator retained access to another company');
[, , $auth] = bootstrapAccount(array_replace($account, ['admin' => 1, 'systemoperator' => 1]), $clients, 6, ['admin' => 0]);
check($auth->hasIdentity() && Zend_Registry::get('User')['admin'] === 1 && Zend_Registry::get('Client')['id'] === 6, 'Current operator lost global access');
$checks += 2;

// Current roles must reach the real ACL, including revocation while staying in an allowed client.
class BootstrapAuthFlashMessenger extends Zend_Controller_Action_Helper_Abstract {
    public function getName() { return 'FlashMessenger'; }
    public function addMessage($message) { return $this; }
}
Zend_Controller_Action_HelperBroker::addHelper(new BootstrapAuthFlashMessenger());
bootstrapAccount($account, $clients, 2, ['admin' => 1]);
$request = new Zend_Controller_Request_Http();
$request->setModuleName('admin')->setControllerName('user')->setActionName('edit');
$response = new Zend_Controller_Response_Http();
$acl = new Application_Plugin_Acl();
$acl->setResponse($response);
$acl->routeShutdown($request);
check($response->getHttpResponseCode() === 403, 'Revoked administrator passed the admin ACL');
$checks++;

// Migration 1.2.0/038: an administrator who is not the operator administers its tenant and the children; in the parent,
// selected for its shared data, it has the permissions of any user, and other tenants it cannot select at all.
$tenantAdmin = array_replace($account, ['admin' => 1, 'systemoperator' => 0]);
foreach ([2 => 1, 4 => 1, 1 => 0] as $selected => $admin) {
    [, , $auth] = bootstrapAccount($tenantAdmin, $clients, $selected);
    check($auth->hasIdentity() && Zend_Registry::get('User')['admin'] === $admin && Zend_Registry::get('Client')['id'] === $selected
        && Zend_Registry::get('User')['clientid'] === $selected && Zend_Registry::get('User')['homeclientid'] === 2, 'Tenant administrator in tenant ' . $selected);
    $response = new Zend_Controller_Response_Http();
    $acl = new Application_Plugin_Acl();
    $acl->setResponse($response);
    $acl->routeShutdown((new Zend_Controller_Request_Http())->setModuleName('admin')->setControllerName('user')->setActionName('edit'));
    check(($response->getHttpResponseCode() === 403) === !$admin, 'Administration of tenant ' . $selected . ' does not follow the tenant administrator');
    $checks += 2;
}
foreach ([3, 6] as $selected) {
    [, , $auth] = bootstrapAccount($tenantAdmin, $clients, $selected);
    check(!$auth->hasIdentity(), 'Tenant administrator selected a tenant it does not belong to: ' . $selected);
    $checks++;
}
[, , $auth] = bootstrapAccount(array_replace($tenantAdmin, ['systemoperator' => 1]), $clients, 1);
check($auth->hasIdentity() && Zend_Registry::get('User')['admin'] === 1 && Zend_Registry::get('User')['systemoperator'] === 1, 'Operator lost the administration of another tenant');
$checks++;
// Before migration 038 (no column; the operator column of 036 copied every administrator) no account is operator: the
// request keeps the column as NULL, so the administrator may still run the update, and administers its own tenants only.
foreach ([array_diff_key($tenantAdmin, ['systemoperator' => 0]), array_diff_key($tenantAdmin, ['systemoperator' => 0]) + ['operator' => 1]] as $before) {
    foreach ([2 => 1, 1 => 0] as $selected => $admin) {
        [, , $auth] = bootstrapAccount($before, $clients, $selected);
        $user = Zend_Registry::get('User');
        check($auth->hasIdentity() && $user['admin'] === $admin && array_key_exists('systemoperator', $user) && $user['systemoperator'] === null
            && !array_key_exists('operator', $user) && !DEEC_SystemOperator::allowed() && DEEC_SystemOperator::updatesAllowed() === (bool)$admin, 'Account before migration 038 in tenant ' . $selected);
        $checks++;
    }
    [, , $auth] = bootstrapAccount($before, $clients, 6);
    check(!$auth->hasIdentity(), 'Account before migration 038 selected a tenant it does not belong to');
    $checks++;
}

// Verify that invalid authentication also blocks tenant configuration loading.
[, , $auth] = bootstrapAccount($account, $clients, 6, [], 'Locale');
check(!$auth->hasIdentity() && !Zend_Registry::isRegistered('Config'), 'Locale loaded configuration for an unauthorized client');
$checks++;

$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
$request = new Zend_Controller_Request_Http();
$request->setModuleName('sales')->setControllerName('quote')->setActionName('edit');
$acl = new Application_Plugin_Acl();
$acl->routeShutdown($request);
check([$request->getModuleName(), $request->getControllerName(), $request->getActionName()] === ['users', 'user', 'session'], 'Rejected AJAX session can still dispatch its original action');
unset($_SERVER['HTTP_X_REQUESTED_WITH']);
$checks++;

// Guests must not trigger account or client queries.
$auth->clearIdentity();
Zend_Registry::_unsetInstance();
$guestBootstrap = new Bootstrap($application);
$guestBootstrap->bootstrap('Client');
check(!$guestBootstrap->hasResource('db') && !Zend_Registry::isRegistered('Client'), 'Guest initialized tenant data');
$checks++;

echo 'PASS: ' . $checks . " bootstrap identity, session limit, tenant and sharing cases\n";
