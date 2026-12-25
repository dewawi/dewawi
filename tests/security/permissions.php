<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run with: php tests/security/permissions.php (in-memory fixtures, no database required).
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class): void {
    if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});
require_once $root . '/application/models/DbTable/Permission.php';
require_once $root . '/application/plugins/Acl.php';
require_once $root . '/library/DEEC/Site/Context.php';

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
require_once __DIR__ . '/fixtures/client-switch.php';

class PermissionTestFlashMessenger extends Zend_Controller_Action_Helper_Abstract {
    public function getName() { return 'FlashMessenger'; }
    public function addMessage($message) { return $this; }
}

$adapter = new ClientSwitchFixtureAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('User', ['id' => 42, 'admin' => 0, 'clientid' => 70]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 7]);
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
Zend_Auth::getInstance()->getStorage()->write((object)['id' => 42]);
Zend_Controller_Action_HelperBroker::addHelper(new PermissionTestFlashMessenger());
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
Zend_Controller_Front::getInstance()->setControllerDirectory([
    'default' => $root . '/application/controllers',
    'items' => $root . '/application/modules/items/controllers',
]);
Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();

function permissionRoute(string $module, string $controller, string $action, string $method = 'GET', bool $ajax = false, array $query = []): array {
    $_SERVER['REQUEST_METHOD'] = $method;
    if ($ajax) $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    else unset($_SERVER['HTTP_X_REQUESTED_WITH']);
    $request = new Zend_Controller_Request_Http();
    $request->setModuleName($module)->setControllerName($controller)->setActionName($action);
    $request->setQuery($query);
    $response = new Zend_Controller_Response_Http();
    Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
    $acl = new Application_Plugin_Acl();
    $acl->setResponse($response);
    $acl->routeShutdown($request);
    return [$request, $response];
}

$checks = 0;
$modules = ['default', 'calendar', 'contacts', 'items', 'processes', 'purchases', 'sales', 'statistics'];
foreach ($modules as $module) {
    foreach ([null, '', '{invalid', 'null', 'false', '"view"', '1', '[]', '{}'] as $value) {
        $adapter->permissions = [['id' => 1, 'userid' => 42, 'clientid' => 70, 'deleted' => 0, $module => $value]];
        foreach (['view', 'add', 'edit', 'delete'] as $action) {
            [$request, $response] = permissionRoute($module, $module === 'default' ? 'index' : 'resource', $action);
            check($response->getHttpResponseCode() === 403 && $request->getModuleName() === 'default' && $request->getControllerName() === 'error' && $request->getActionName() === 'forbidden', 'Empty or malformed module permissions allowed dispatch: ' . $module);
            $checks++;
        }
    }
}

foreach ([
    [],
    [['id' => 1, 'userid' => 42, 'clientid' => 70, 'deleted' => 1, 'items' => '{"item":["view","edit","delete"]}']],
    [['id' => 2, 'userid' => 99, 'clientid' => 7, 'deleted' => 0, 'items' => '{"item":["view","edit","delete"]}']],
] as $rows) {
    $adapter->permissions = $rows;
    check((new Application_Model_DbTable_Permission())->getPermissions() === [], 'Missing, deleted or another user\'s permissions were loaded');
    [$request, $response] = permissionRoute('items', 'item', 'delete');
    check($response->getHttpResponseCode() === 403, 'Missing, deleted or foreign permissions allowed deletion');
    $checks++;
}

// A valid permission still belongs to the authenticated user in a shared parent context.
$adapter->permissions = [['id' => 1, 'userid' => 42, 'clientid' => 70, 'deleted' => 0, 'items' => '{"item":["view"]}']];
$permission = new DEEC_Permission(Zend_Registry::get('User'));
foreach (['view', 'get', 'search', 'suggest', 'download', 'reviewdownload', 'export', 'xrechnung'] as $action) {
    check($permission->hasActionPermission('items', 'item', $action), 'Read permission lost: ' . $action);
    $checks++;
}
foreach (['add', 'copy', 'edit', 'save', 'tags', 'delete'] as $action) {
    check(!$permission->hasActionPermission('items', 'item', $action), 'Read permission allowed a write: ' . $action);
    $checks++;
}
[$request, $response] = permissionRoute('items', 'tag', 'view');
check($response->getHttpResponseCode() === 200 && $request->getModuleName() === 'items', 'Valid permission or shared-parent controller resolution changed');
[$request, $response] = permissionRoute('items', 'item', 'delete');
check($response->isRedirect(), 'Denied write with read permission can still dispatch');
$checks += 2;

foreach (['add', 'edit', 'delete'] as $action) {
    $adapter->permissions[0]['items'] = json_encode(['item' => [$action]]);
    [$request, $response] = permissionRoute('items', 'tag', $action);
    check($response->getHttpResponseCode() === 200 && $request->getModuleName() === 'items', 'Valid write permission was lost: ' . $action);
    $checks++;
}

$adapter->permissions[0]['contacts'] = json_encode(['contact' => ['view']]);
$permission = new DEEC_Permission(Zend_Registry::get('User'));
$inquiryRoute = new Zend_Controller_Request_Simple('index', 'inquiry', 'contacts');
check($permission->resolveController($inquiryRoute) === 'contact', 'Inquiry management does not use contact permissions');
[$request, $response] = permissionRoute('contacts', 'inquiry', 'index');
check($response->getHttpResponseCode() === 200 && $request->getControllerName() === 'inquiry', 'Contact view permission did not allow inquiry management');
[$request, $response] = permissionRoute('contacts', 'inquiry', 'edit', 'POST', true);
check($response->getHttpResponseCode() === 403 && $request->getControllerName() === 'error', 'Contact view permission allowed inquiry status changes');
[$request, $response] = permissionRoute('contacts', 'contact', 'tags');
check($response->isRedirect(), 'Contact view permission allowed bulk tag changes');
$adapter->permissions[0]['contacts'] = json_encode(['contact' => ['edit']]);
[$request, $response] = permissionRoute('contacts', 'inquiry', 'edit', 'POST', true);
check($response->getHttpResponseCode() === 200 && $request->getControllerName() === 'inquiry', 'Contact edit permission did not allow inquiry status changes');
[$request, $response] = permissionRoute('contacts', 'contact', 'tags');
check($response->getHttpResponseCode() === 200 && $request->getModuleName() === 'contacts', 'Contact edit permission did not allow bulk tag changes');
$checks += 2;

// The manual advertising suppression of a contact address changes the contact: contact edit permission, no admin bypass.
$adapter->permissions[0]['contacts'] = json_encode(['contact' => ['view']]);
foreach ([0, 1] as $admin) {
    Zend_Registry::set('User', ['id' => 42, 'admin' => $admin, 'clientid' => 70]);
    [$request, $response] = permissionRoute('contacts', 'email', 'suppression', 'POST', true);
    check($response->getHttpResponseCode() === 403 && $request->getControllerName() === 'error', 'Contact view permission allowed the email suppression, admin=' . $admin);
    $checks++;
}
Zend_Registry::set('User', ['id' => 42, 'admin' => 0, 'clientid' => 70]);
$adapter->permissions[0]['contacts'] = json_encode(['contact' => ['view', 'edit']]);
[$request, $response] = permissionRoute('contacts', 'email', 'suppression', 'POST', true);
check($response->getHttpResponseCode() === 200 && $request->getControllerName() === 'email' && $request->getActionName() === 'suppression', 'Contact edit permission did not allow the email suppression');
check((new DEEC_Permission(Zend_Registry::get('User')))->getPermissionForAction('suppression') === 'edit', 'Email suppression is not an edit action');
[$request, $response] = permissionRoute('contacts', 'email', 'suppressionx', 'POST', true);
check($response->getHttpResponseCode() === 403 && $request->getControllerName() === 'error', 'An unknown action next to the suppression was allowed');
$checks += 3;

// Key, level and data type of item attributes change the item: item edit permission, no admin bypass.
$adapter->permissions[0]['items'] = json_encode(['item' => ['view']]);
foreach ([0, 1] as $admin) {
    Zend_Registry::set('User', ['id' => 42, 'admin' => $admin, 'clientid' => 70]);
    [$request, $response] = permissionRoute('items', 'item', 'attribute', 'POST', true);
    check($response->getHttpResponseCode() === 403 && $request->getControllerName() === 'error', 'Item view permission allowed saving attribute settings, admin=' . $admin);
    $checks++;
}
Zend_Registry::set('User', ['id' => 42, 'admin' => 0, 'clientid' => 70]);
$adapter->permissions[0]['items'] = json_encode(['item' => ['view', 'edit']]);
[$request, $response] = permissionRoute('items', 'item', 'attribute', 'POST', true);
check($response->getHttpResponseCode() === 200 && $request->getControllerName() === 'item' && $request->getActionName() === 'attribute', 'Item edit permission did not allow saving attribute settings');
check((new DEEC_Permission(Zend_Registry::get('User')))->getPermissionForAction('attribute') === 'edit', 'Saving attribute settings is not an edit action');
$checks += 2;

// Denied writes must produce a forbidden response, including view-only AJAX users.
$adapter->permissions[0]['items'] = json_encode(['item' => ['view']]);
foreach (['edit', 'copy', 'delete', 'state', 'import'] as $action) {
    [$request, $response] = permissionRoute('items', 'item', $action, 'POST', true);
    check($response->getHttpResponseCode() === 403 && !$response->isRedirect() && $request->getControllerName() === 'error', 'Denied AJAX write redirected instead of failing: ' . $action);
    $checks++;
}

foreach (['GET', 'POST'] as $method) {
    [$request, $response] = permissionRoute('items', 'item', 'import', $method, true, ['format' => 'excel']);
    check($response->getHttpResponseCode() === 403 && $request->getControllerName() === 'error', 'Excel import bypassed write permission');
    $checks++;
}
$adapter->permissions[0]['items'] = json_encode(['item' => ['view', 'edit']]);
[$request, $response] = permissionRoute('items', 'item', 'import', 'POST', true, ['format' => 'excel']);
check($response->getHttpResponseCode() === 200 && $request->getControllerName() === 'item', 'Authorized Excel import was denied');
$checks++;

// Preserve the existing explicit public and non-managed module behavior.
$adapter->permissions = [];
foreach ([
    ['users', 'user', 'login'], ['users', 'user', 'edit'], ['users', 'user', 'client'],
    ['users', 'user', 'language'], ['shops', 'cart', 'index'], ['tasks', 'task', 'index'],
    ['default', 'feedback', 'index'], ['campaigns', 'feedback', 'index'],
    ['campaigns', 'unsubscribe', 'index'], ['default', 'error', 'forbidden'],
] as [$module, $controller, $action]) {
    [$request, $response] = permissionRoute($module, $controller, $action);
    check($response->getHttpResponseCode() === 200 && [$request->getModuleName(), $request->getControllerName(), $request->getActionName()] === [$module, $controller, $action], 'Existing public or non-managed route changed');
    $checks++;
}

// File managers must enter the authenticated response flow, including for AJAX guests.
Zend_Auth::getInstance()->clearIdentity();
[$request, $response] = permissionRoute('default', 'media', 'manager');
check($response->getHttpResponseCode() === 403 && $request->getControllerName() === 'error', 'Guest manager request was not denied');
Zend_Auth::getInstance()->getStorage()->write((object)['id' => 42]);
[$request, $response] = permissionRoute('default', 'media', 'manager');
check($response->getHttpResponseCode() === 200 && $request->getActionName() === 'manager', 'Authenticated manager gateway did not reach its context checks');
$checks += 2;

// Public storefront routes do not make the legacy ERP shop controllers public.
Zend_Auth::getInstance()->clearIdentity();
foreach (['account', 'order', 'log'] as $controller) {
    [$request, $response] = permissionRoute('shops', $controller, 'edit', 'POST', true);
    check($request->getModuleName() === 'users' && $request->getActionName() === 'session', 'Guest can dispatch shop administration: ' . $controller);
    $checks++;
}
foreach (['index', 'item', 'category', 'page', 'tag', 'cart', 'checkout', 'contact', 'inquiry'] as $controller) {
    [$request, $response] = permissionRoute('shops', $controller, 'index');
    check($request->getModuleName() === 'shops' && $response->getHttpResponseCode() === 200, 'Public storefront denied: ' . $controller);
    $checks++;
}

// The public website search is limited to its read-only index action on a resolved site.
$siteContext = new DEEC_Site_Context(['id' => 5, 'clientid' => 70], [], ['cms']);
Zend_Registry::set('SiteContext', $siteContext);
$publicRequest = new ReflectionMethod(Application_Plugin_Acl::class, 'isPublicRequest');
$publicRequest->setAccessible(true);
[$request, $response] = permissionRoute('shops', 'consent', 'save', 'POST');
check($request->getModuleName() === 'shops' && $request->getControllerName() === 'consent' && $request->getActionName() === 'save' && !$response->isRedirect(), 'Guest cookie consent POST did not reach its controller');
check($publicRequest->invoke(new Application_Plugin_Acl(), $request), 'Cookie consent POST did not use the exact public ACL path');
$checks += 2;

foreach ([['save', 'GET'], ['preview', 'POST']] as [$action, $method]) {
    [$request, $response] = permissionRoute('shops', 'consent', $action, $method);
    check($response->isRedirect(), 'Guest can dispatch a non-public consent request: ' . $action . '/' . $method);
    check(!$publicRequest->invoke(new Application_Plugin_Acl(), $request), 'Non-public consent request matched the public ACL path: ' . $action . '/' . $method);
    $checks += 2;
}

foreach (['robots', 'sitemap'] as $controller) {
    foreach (['GET', 'HEAD'] as $method) {
        [$request, $response] = permissionRoute('shops', $controller, 'index', $method);
        check($request->getModuleName() === 'shops' && !$response->isRedirect() && $response->getHttpResponseCode() === 200, 'Guest website SEO endpoint denied: ' . $controller . '/' . $method);
        check($publicRequest->invoke(new Application_Plugin_Acl(), $request), 'Website SEO endpoint did not use the public ACL path: ' . $controller . '/' . $method);
        $checks += 2;
    }

    foreach ([['index', 'POST'], ['preview', 'GET']] as [$action, $method]) {
        [$request, $response] = permissionRoute('shops', $controller, $action, $method);
        check($response->isRedirect(), 'Guest can dispatch non-public SEO endpoint: ' . $controller . '/' . $action . '/' . $method);
        check(!$publicRequest->invoke(new Application_Plugin_Acl(), $request), 'Non-public SEO endpoint matched the public ACL path: ' . $controller . '/' . $action . '/' . $method);
        $checks += 2;
    }
}

foreach (['GET', 'HEAD'] as $method) {
    [$request, $response] = permissionRoute('shops', 'search', 'index', $method);
    check($request->getModuleName() === 'shops' && !$response->isRedirect() && $response->getHttpResponseCode() === 200, 'Guest website search denied: ' . $method);
    check($publicRequest->invoke(new Application_Plugin_Acl(), $request), 'Website search did not use the public ACL path: ' . $method);
    $checks += 2;
}

foreach (['GET', 'HEAD'] as $method) {
    [$request, $response] = permissionRoute('shops', 'redirect', 'index', $method);
    check($request->getModuleName() === 'shops' && !$response->isRedirect() && $response->getHttpResponseCode() === 200, 'Guest website redirect denied: ' . $method);
    check($publicRequest->invoke(new Application_Plugin_Acl(), $request), 'Website redirect did not use the public ACL path: ' . $method);
    $checks += 2;
}

foreach ([['index', 'POST'], ['preview', 'GET']] as [$action, $method]) {
    [$request, $response] = permissionRoute('shops', 'redirect', $action, $method);
    check($response->isRedirect(), 'Guest can dispatch non-public redirect request: ' . $action . '/' . $method);
    check(!$publicRequest->invoke(new Application_Plugin_Acl(), $request), 'Non-public redirect request matched the public ACL path: ' . $action . '/' . $method);
    $checks += 2;
}

Zend_Auth::getInstance()->getStorage()->write((object)['id' => 42]);
[$request, $response] = permissionRoute('shops', 'search', 'index');
check($request->getModuleName() === 'shops' && !$response->isRedirect() && $response->getHttpResponseCode() === 200, 'Authenticated website search denied');
check($publicRequest->invoke(new Application_Plugin_Acl(), $request), 'Authenticated website search did not use the public ACL path');
$checks += 2;

Zend_Auth::getInstance()->clearIdentity();
foreach ([['index', 'POST'], ['preview', 'GET']] as [$action, $method]) {
    [$request, $response] = permissionRoute('shops', 'search', $action, $method);
    check($response->isRedirect(), 'Guest can dispatch non-public search request: ' . $action . '/' . $method);
    check(!$publicRequest->invoke(new Application_Plugin_Acl(), $request), 'Non-public search request matched the public ACL path: ' . $action . '/' . $method);
    $checks += 2;
}

Zend_Registry::getInstance()->offsetUnset('SiteContext');

// Amazon SNS posts bounces and complaints without a session; the webhook verifies the signature itself. Other methods,
// and the former dead entry campaigns/feedback (a route to the same action), are not public.
[$request, $response] = permissionRoute('default', 'email-delivery', 'index', 'POST');
check([$request->getModuleName(), $request->getControllerName(), $request->getActionName()] === ['default', 'email-delivery', 'index'] && !$response->isRedirect() && $response->getHttpResponseCode() === 200, 'Guest SNS notification did not reach the webhook');
check($publicRequest->invoke(new Application_Plugin_Acl(), $request), 'SNS webhook POST did not use the public ACL path');
$checks += 2;
foreach ([['default', 'email-delivery', 'GET'], ['default', 'email-delivery', 'HEAD'], ['campaigns', 'feedback', 'POST']] as [$module, $controller, $method]) {
    [$request, $response] = permissionRoute($module, $controller, 'index', $method);
    check($response->isRedirect() && !$publicRequest->invoke(new Application_Plugin_Acl(), $request), 'Non-public webhook request matched the public ACL path: ' . $module . '/' . $controller . '/' . $method);
    $checks++;
}
[$request, $response] = permissionRoute('shops', 'search', 'index');
check($response->isRedirect(), 'Guest website search is public without a site context');
check(!$publicRequest->invoke(new Application_Plugin_Acl(), $request), 'Website search matched the public ACL path without a site context');
$checks += 2;

Zend_Registry::set('SiteContext', new stdClass());
[$request, $response] = permissionRoute('shops', 'search', 'index');
check($response->isRedirect() && !$publicRequest->invoke(new Application_Plugin_Acl(), $request), 'Invalid site context exposed website search');
$checks++;

Zend_Registry::set('SiteContext', $siteContext);
foreach (['account', 'order', 'log'] as $controller) {
    [$request, $response] = permissionRoute('shops', $controller, 'index');
    check($response->isRedirect(), 'Site context exposed shop administration: ' . $controller);
    $checks++;
}
Zend_Registry::getInstance()->offsetUnset('SiteContext');
Zend_Auth::getInstance()->getStorage()->write((object)['id' => 42]);

// The eBay log file contains records of multiple tenants and uses the existing admin role.
foreach (['ebay'] as $module) {
    Zend_Registry::set('User', ['id' => 42, 'clientid' => 70, 'admin' => 0]);
    [$request, $response] = permissionRoute($module, 'log', 'index');
    check($response->getHttpResponseCode() === 403, 'Non-admin can read global integration logs: ' . $module);
    Zend_Registry::set('User', ['id' => 42, 'clientid' => 70, 'admin' => 1]);
    [$request, $response] = permissionRoute($module, 'log', 'index');
    check($response->getHttpResponseCode() === 200, 'Administrator lost integration diagnostics: ' . $module);
    $checks += 2;
}

// Bind each manager to the selected tenant while retaining the shared data owner.
Zend_Session::$_unitTestEnabled = true;
require_once $root . '/application/views/helpers/FileManager.php';
require_once $root . '/application/views/helpers/MediaManager.php';
Zend_Registry::set('User', ['id' => 42, 'clientid' => 70]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);
foreach (['FileManager', 'MediaManager'] as $manager) {
    foreach ([['contacts', 'contact', 10, 'contacts/7/0/7/1/0/10'], ['users', 'user', 42, 'uploads/7/0/7' . ($manager === 'FileManager' ? '/users/42' : '')], ['campaigns', 'campaign', 0, 'uploads/7/0/7'], ['admin', 'media', 0, $manager === 'MediaManager' ? '7/0/7' : 'uploads/7/0/7']] as [$module, $controller, $id, $folder]) {
        $view = new Zend_View();
        $view->assign(['module' => $module, 'controller' => $controller, 'action' => 'edit', 'id' => $id]);
        $session = new Zend_Session_Namespace($manager);
        $session->subfolder = 'foreign';
        $session->clipboard = ['path' => 'foreign/secret.pdf'];
        $class = 'Zend_View_Helper_' . $manager;
        $helper = new $class();
        $helper->setView($view);
        $helper->$manager();
        check(trim($session->subfolder, '/') === $folder, 'Manager folder lost tenant scope: ' . $manager . '/' . $module);
        check($session->context['userid'] === 42 && $session->context['clientid'] === 70 && $session->context['ownerid'] === 7, 'Manager mixed selected tenant and shared owner');
        check(strlen($session->csrf_token) === 64 && !isset($session->clipboard), 'Manager token missing or stale clipboard retained');
        $checks += 3;
    }
}

// Internal shop orders use sales-order rights without exposing storefront actions.
Zend_Auth::getInstance()->getStorage()->write((object)['id' => 42]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 70, 'admin' => 0]);
foreach ([[], ['view'], ['view', 'edit'], ['view', 'edit', 'add'], ['add']] as $rights) {
    $adapter->permissions = [['id' => 1, 'userid' => 42, 'clientid' => 70, 'deleted' => 0, 'sales' => json_encode(['salesorder' => $rights])]];
    foreach (['index', 'view', 'state', 'createsalesorder', 'add', 'copy', 'delete'] as $action) {
        [$request, $response] = permissionRoute('shops', 'order', $action, in_array($action, ['state', 'createsalesorder']) ? 'POST' : 'GET');
        $expected = in_array('view', $rights) && in_array($action, ['index', 'view', 'state', 'createsalesorder']);
        if (in_array($action, ['state', 'createsalesorder'])) $expected = $expected && in_array('edit', $rights);
        if ($action === 'createsalesorder') $expected = $expected && in_array('add', $rights);
        check(($response->getHttpResponseCode() === 200) === $expected, 'Shop order ACL does not enforce sales rights: ' . $action);
        $checks++;
    }
}

echo 'PASS: ' . $checks . " module permission, ACL, manager context and compatibility cases\n";
