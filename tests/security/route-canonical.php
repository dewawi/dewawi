<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run with: php tests/security/route-canonical.php (real router, dispatcher and plugins, in-memory fixtures, no database).
// DEWAWI_CASEFOLD_DIR names an empty directory on a case-insensitive filesystem; route-canonical-http.py mounts one.
error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
}, E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class): void {
    if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});
foreach (['models/DbTable/Permission.php', 'plugins/Acl.php', 'plugins/Csrf.php', 'plugins/UpdateMaintenance.php', 'controllers/ErrorController.php', 'Bootstrap.php'] as $file) require_once $root . '/application/' . $file;

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
require_once __DIR__ . '/fixtures/client-switch.php';

class RouteTestFlashMessenger extends Zend_Controller_Action_Helper_Abstract
{
    public function getName() { return 'FlashMessenger'; }
    public function addMessage($message) { return $this; }
}

class RouteTestController extends Zend_Controller_Action
{
    public static array $calls = [];
    public function deleteAction() { self::$calls[] = 'delete'; }
    private function hiddenAction() { self::$calls[] = 'hidden'; }
    protected function internalAction() { self::$calls[] = 'internal'; }
}

$adapter = new ClientSwitchFixtureAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Controller_Action_HelperBroker::addHelper(new RouteTestFlashMessenger());
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
Zend_Session::$_unitTestEnabled = true;

$front = Zend_Controller_Front::getInstance();
$front->setControllerDirectory($root . '/application/controllers', 'default')->addModuleDirectory($root . '/application/modules');
$front->setBaseUrl('');
$router = $front->getRouter();
$router->addDefaultRoutes();
$bootstrap = (new ReflectionClass(Bootstrap::class))->newInstanceWithoutConstructor();
foreach (['_initAttachmentRoutes', '_initFileManagerRoutes', '_initEmailDeliveryRoutes'] as $method) {
    $init = new ReflectionMethod(Bootstrap::class, $method);
    $init->setAccessible(true);
    $init->invoke($bootstrap);
}
$isNotFound = new ReflectionMethod(ErrorController::class, 'isNotFound');
$isNotFound->setAccessible(true);
$errorController = (new ReflectionClass(ErrorController::class))->newInstanceWithoutConstructor();

function login(?array $user): void
{
    global $adapter;
    $auth = Zend_Auth::getInstance();
    $auth->clearIdentity();
    if ($user === null) return;
    $auth->getStorage()->write((object)['id' => $user['id'], 'clientid' => 7]);
    Zend_Registry::set('User', $user + ['clientid' => 70, 'activated' => 1, 'deleted' => 0]);
    Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);
    $all = ['add', 'edit', 'view', 'delete'];
    $adapter->permissions = [['id' => 1, 'userid' => $user['id'], 'clientid' => 70, 'deleted' => 0,
        'default' => json_encode(['index' => ['view']]), 'contacts' => json_encode(['contact' => ['view', 'edit']]),
        'sales' => json_encode(['quote' => $all, 'salesorder' => ['view']]), 'mail' => json_encode(['index' => ['view']])]];
}

// Routes the URI like the front controller and runs the registered plugins of Bootstrap::_initPlugins() up to dispatch.
function route(string $uri, string $method = 'GET', bool $csrf = false): array
{
    global $front, $router;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $uri;
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    unset($_SERVER['HTTP_X_DEWAWI_CSRF']);
    if ($csrf && Zend_Auth::getInstance()->hasIdentity()) $_SERVER['HTTP_X_DEWAWI_CSRF'] = DEEC_Session::csrfToken();
    $request = new Zend_Controller_Request_Http();
    $request->setBaseUrl('');
    $response = new Zend_Controller_Response_Http();
    $front->setRequest($request)->setResponse($response);
    $router->route($request);
    $routed = [$request->getModuleName(), $request->getControllerName(), $request->getActionName()];
    $broker = new Zend_Controller_Plugin_Broker();
    foreach ([new Application_Plugin_Csrf(), new Application_Plugin_UpdateMaintenance(), new Application_Plugin_Acl()] as $plugin) $broker->registerPlugin($plugin);
    $broker->setRequest($request)->setResponse($response);
    $broker->routeShutdown($request);
    $broker->preDispatch($request);
    check(!$response->isException(), 'Plugin raised an exception for ' . $uri . ': ' . implode('; ', array_map(static fn($e) => $e->getMessage(), $response->getException())));
    return [$routed, $request, $response];
}

function routeOf(Zend_Controller_Request_Abstract $request): array
{
    return [$request->getModuleName(), $request->getControllerName(), $request->getActionName()];
}

function assertRejected(string $uri, string $method = 'GET', bool $csrf = true): void
{
    global $isNotFound, $errorController;
    [$routed, $request, $response] = route($uri, $method, $csrf);
    $error = $request->getParam('error_handler');
    check(routeOf($request) === ['default', 'error', 'error'], 'Non-canonical route was not stopped: ' . $uri . ' -> ' . implode('/', $routed) . ' -> ' . implode('/', routeOf($request)));
    check($error instanceof ArrayObject && $error->type === Zend_Controller_Plugin_ErrorHandler::EXCEPTION_NO_ROUTE && $error->exception->getCode() === 404, 'Rejected route is not a 404 route error: ' . $uri);
    check($isNotFound->invoke($errorController, $error), 'Error controller does not answer the rejected route with 404: ' . $uri);
    check(!$response->isRedirect() && $response->getHttpResponseCode() === 200, 'Rejected route was redirected or answered before the error controller: ' . $uri);
    check(Zend_Controller_Front::getInstance()->getDispatcher()->isDispatchable($request), 'Rejected route does not reach the error controller: ' . $uri);
}

function assertAccepted(string $uri, array $expected, ?array $routed = null, string $method = 'GET', bool $csrf = true): Zend_Controller_Response_Http
{
    [$actualRouted, $request, $response] = route($uri, $method, $csrf);
    check($actualRouted === ($routed ?? $expected), 'Unexpected routing for ' . $uri . ': ' . implode('/', $actualRouted));
    check(routeOf($request) === $expected, 'Canonical route changed for ' . $uri . ': ' . implode('/', routeOf($request)) . ' instead of ' . implode('/', $expected));
    check($request->getParam('error_handler') === null, 'Canonical route was rejected: ' . $uri);
    return $response;
}

$forbidden = ['default', 'error', 'forbidden'];
$csrfError = ['default', 'error', 'request'];

// S1-08: case, separator and suffix spellings that the dispatcher maps onto restricted controllers and actions.
$variants = [
    '/ebay/Log/index', '/ebay/LOG/index', '/ebay/lOg', '/ebay/log-/index', '/ebay/log./index', '/ebay/log%20/index', '/ebay/lo%C3%A9g/index',
    '/ebay/l_og/index', '/ebay/Log', '/EBAY/log/index', '/Ebay/log/index', '/shops/Log/index', '/shops/LOG/view/id/1', '/shops/log-/index',
    '/admin/User/index', '/Admin/user/index', '/admin/user/Index', '/admin/Updates/index', '/admin/updates/Index', '/admin/user/edit-/id/1',
    '/shops/Order/index', '/shops/order/STATE/id/1', '/mail/Index/index', '/mail/index/Message/id/1', '/mail/Mailbox/remove/id/1',
    '/sales/quote/EDIT/id/1', '/sales/quote/Delete', '/sales/quote/delete-', '/sales/quote/de_lete', '/tasks/task/DELETE', '/tasks/task/de_lete',
    '/default/Trash/add', '/default/trash/Add', '/default/Media/manager', '/contacts/attachment/File', '/contacts/Attachment/file',
    '/default/Feedback/index', '/campaigns/Unsubscribe/index', '/users/user/Login', '/Users/user/login', '/default/Error/forbidden',
    '/default/Email-Delivery/index', '/default/email_delivery/index', '/default/email--delivery/index', '/default/-email-delivery/index',
];
foreach ([null, ['id' => 42, 'admin' => 0], ['id' => 1, 'admin' => 1]] as $user) {
    login($user);
    foreach ($variants as $uri) {
        assertRejected($uri);
        // A rejected POST is not executed, so CSRF does not have to answer it first; with or without a token it stays a 404.
        assertRejected($uri, 'POST', false);
        assertRejected($uri, 'POST', true);
    }
}

// Identical spellings keep their previous decisions.
login(['id' => 42, 'admin' => 0]);
foreach (['/ebay/log/index', '/shops/log/index', '/admin/user/index', '/admin/updates/index', '/shops/order/state/id/1'] as $uri) {
    $response = assertAccepted($uri, $forbidden, explode('/', trim(str_replace('/id/1', '', $uri), '/')), 'POST');
    check($response->getHttpResponseCode() === 403, 'Restricted canonical route lost its 403: ' . $uri);
}
assertAccepted('/sales/quote/delete', ['sales', 'quote', 'delete'], null, 'POST');
assertAccepted('/sales/quote/delete', $csrfError, ['sales', 'quote', 'delete'], 'POST', false);
assertAccepted('/contacts/contact/edit/id/1', ['contacts', 'contact', 'edit'], null, 'POST');
assertAccepted('/contacts/contact/edit/id/1', $csrfError, ['contacts', 'contact', 'edit'], 'POST', false);
assertAccepted('/contacts/contact/delete', $forbidden, ['contacts', 'contact', 'delete'], 'POST');
assertAccepted('/tasks/task/delete', $forbidden, ['tasks', 'task', 'delete'], 'POST');
assertAccepted('/mail/index/index', ['mail', 'index', 'index']);
assertAccepted('/mail/mailbox/index', ['mail', 'mailbox', 'index']);
assertAccepted('/default/trash/add', ['default', 'trash', 'add'], null, 'POST');
assertAccepted('/contacts', ['contacts', 'index', 'index']);
assertAccepted('/', ['default', 'index', 'index']);
assertAccepted('/library/FileManager/dialog.php', ['default', 'media', 'manager']);
// The operator of the installation (migration 1.2.0/038) also reaches the updates.
login(['id' => 1, 'admin' => 1, 'systemoperator' => 1]);
foreach (['/ebay/log/index', '/shops/log/index', '/admin/user/index', '/admin/updates/index', '/admin/updates/prepare'] as $uri) assertAccepted($uri, explode('/', trim($uri, '/')), null, 'POST');
assertAccepted('/admin/updates/prepare', $csrfError, ['admin', 'updates', 'prepare'], 'POST', false);
assertAccepted('/users/user/logout', ['users', 'user', 'logout'], null, 'POST');

// Guests keep login, public files and feedback routes; the multi-word static routes keep their route identity.
login(null);
assertAccepted('/users/user/login', ['users', 'user', 'login'], null, 'POST', false);
foreach (['/email-delivery', '/campaigns/feedback', '/default/email-delivery'] as $uri) {
    [$routed, $request] = route($uri, 'POST');
    check($routed === ['default', 'email-delivery', 'index'] && $request->getParam('error_handler') === null, 'Email delivery route was rejected: ' . $uri);
}
assertAccepted('/files/contacts/7/0/7/1/0/100/logo.png', ['contacts', 'attachment', 'file']);
assertAccepted('/media/7/0/7/1/0/100/header/image.png', ['contacts', 'attachment', 'file']);
assertAccepted('/default/feedback/index', ['default', 'feedback', 'index'], null, 'POST', false);
assertAccepted('/campaigns/unsubscribe/index', ['campaigns', 'unsubscribe', 'index']);
foreach ([
    '/files/attachments/7/document.pdf' => [['contacts', 'attachment', 'download'], ['users', 'user', 'session']],
    '/contacts/contact/index' => [['contacts', 'contact', 'index'], ['users', 'user', 'session']],
    '/library/FileManager/dialog.php' => [['default', 'media', 'manager'], $forbidden],
] as $uri => [$routed, $expected]) assertAccepted($uri, $expected, $routed);

// Website routes keep their slugs and public controllers.
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 5, 'clientid' => 7, 'url' => 'https://shop.example.invalid', 'catalogenabled' => 1, 'checkoutenabled' => 1, 'contactenabled' => 1, 'inquiryenabled' => 1], [], ['cms', 'catalog', 'cart', 'checkout', 'contact', 'inquiry']));
$siteRoutes = new ReflectionMethod(DEEC_Site_Router::class, 'registerBaseRoutes');
$siteRoutes->setAccessible(true);
$_SERVER['REQUEST_URI'] = '/';
$siteRoutes->invoke(new DEEC_Site_Router(), $router, Zend_Registry::get('SiteContext'));
foreach ([
    '/robots.txt' => ['shops', 'robots', 'index'], '/sitemap.xml' => ['shops', 'sitemap', 'index'], '/search' => ['shops', 'search', 'index'],
    '/cart' => ['shops', 'cart', 'index'], '/checkout' => ['shops', 'checkout', 'index'], '/product/12/leasing' => ['shops', 'item', 'leasing'],
] as $uri => $expected) assertAccepted($uri, $expected);
assertAccepted('/cookie-consent', ['shops', 'consent', 'save'], null, 'POST', false);
assertRejected('/shops/Cart/index');
Zend_Registry::getInstance()->offsetUnset('SiteContext');

// Hyphenated controllers are accepted only with the exact class file; actions are matched case-sensitively by Zend.
$dispatcher = $front->getDispatcher();
foreach (['/ebay/lo-g/index', '/default/emaildelivery/index', '/default/email-deliver-y/index'] as $uri) {
    [$routed, $request] = route($uri);
    check($request->getParam('error_handler') === null && !$dispatcher->isDispatchable(new Zend_Controller_Request_Simple($routed[2], $routed[1], $routed[0])), 'Unknown controller on a case-sensitive filesystem was not left to the dispatcher 404: ' . $uri);
}
$controller = new RouteTestController((new Zend_Controller_Request_Http())->setDispatched(true), new Zend_Controller_Response_Http());
$controller->dispatch('deleteAction');
check(RouteTestController::$calls === ['delete'], 'Canonical action did not dispatch');
foreach (['deLeteAction', 'DeleteAction', 'DELETEAction'] as $method) {
    try {
        $controller->dispatch($method);
        check(false, 'Action case variant dispatched: ' . $method);
    } catch (Zend_Controller_Action_Exception $exception) {
        check($exception->getCode() === 404 && RouteTestController::$calls === ['delete'], 'Action case variant was not a 404: ' . $method);
    }
}
// Zend lists action methods from its own scope: private ones are never dispatched, protected ones would be.
foreach (['hiddenAction' => false, 'internalAction' => true] as $method => $dispatched) {
    RouteTestController::$calls = [];
    try { $controller->dispatch($method); } catch (Zend_Controller_Action_Exception $exception) { check($exception->getCode() === 404, 'Unexpected dispatch error: ' . $method); }
    check((RouteTestController::$calls !== []) === $dispatched, 'Dispatch of non-public action methods changed: ' . $method);
}
// Every dispatchable action method has exactly one route spelling: public, lowercase letters and digits, no __call fallback.
$actions = 0;
$sources = array_merge(glob($root . '/application/controllers/*.php'), glob($root . '/application/modules/*/controllers/*.php'), glob($root . '/library/DEEC/Controller/*.php'));
foreach ($sources as $source) {
    $tokens = array_values(array_filter(token_get_all(file_get_contents($source)), static fn($token) => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    foreach ($tokens as $i => $token) {
        if (!is_array($token) || $token[0] !== T_FUNCTION || !is_array($tokens[$i + 1]) || $tokens[$i + 1][0] !== T_STRING) continue;
        $name = $tokens[$i + 1][1];
        check(strcasecmp($name, '__call') !== 0, 'Controller defines __call: ' . $source);
        if (!str_ends_with($name, 'Action')) continue;
        $modifiers = [];
        for ($j = $i - 1; is_array($tokens[$j]) && in_array($tokens[$j][0], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL], true); $j--) $modifiers[] = $tokens[$j][0];
        if (in_array(T_PRIVATE, $modifiers, true)) continue;
        check(!in_array(T_PROTECTED, $modifiers, true) && preg_match('/^[a-z][a-z0-9]*Action$/D', $name) === 1, 'Action method with an ambiguous route spelling: ' . basename($source) . '::' . $name);
        $actions++;
    }
}
check(count($sources) > 100 && $actions > 300, "Controller action audit found too few files or actions: $actions");
check(!str_contains(file_get_contents($root . '/application/Bootstrap.php') . file_get_contents($root . '/index.php'), 'useCaseSensitiveActions'), 'Action matching configuration changed');

// A case-insensitive filesystem would load LogController.php for "lo-g" and EmailDeliveryController.php for "emaildelivery".
$casefold = getenv('DEWAWI_CASEFOLD_DIR');
if ($casefold) {
    check(is_dir($casefold) && scandir($casefold) === ['.', '..'], 'Case-insensitive test directory must be empty');
    foreach (['ebay' => 'LogController.php', 'default' => 'EmailDeliveryController.php'] as $module => $file) {
        mkdir($casefold . '/' . $module);
        $source = $module === 'default' ? $root . '/application/controllers/' : $root . '/application/modules/' . $module . '/controllers/';
        copy($source . $file, $casefold . '/' . $module . '/' . $file);
    }
    check(is_file($casefold . '/ebay/LoGController.php'), 'Test directory is not case-insensitive');
    $front->setControllerDirectory(['default' => $casefold . '/default', 'ebay' => $casefold . '/ebay']);
    login(['id' => 42, 'admin' => 0]);
    foreach (['/ebay/lo-g/index', '/default/emaildelivery/index', '/default/e-mail-delivery/index'] as $uri) {
        $request = new Zend_Controller_Request_Http();
        $router->route($request->setRequestUri($uri)->setBaseUrl(''));
        check($dispatcher->isDispatchable($request), 'Case-insensitive filesystem fixture would not have dispatched ' . $uri);
        assertRejected($uri);
    }
    assertAccepted('/ebay/log/index', $forbidden, ['ebay', 'log', 'index']);
    [$routed, $request] = route('/email-delivery', 'POST');
    check($routed === ['default', 'email-delivery', 'index'] && $request->getParam('error_handler') === null, 'Exact multi-word controller rejected on a case-insensitive filesystem');
    echo "Case-insensitive filesystem: checked\n";
} else {
    echo "Case-insensitive filesystem: not checked (set DEWAWI_CASEFOLD_DIR or run route-canonical-http.py)\n";
}

echo 'PASS: ' . $checks . " canonical route, ACL, CSRF and dispatch checks\n";
