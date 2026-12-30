<?php

if (PHP_SAPI !== 'cli') exit(2);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
Zend_Session::$_unitTestEnabled = true;
$auth = Zend_Auth::getInstance();
$auth->getStorage()->write((object)['id' => 42, 'clientid' => 7]);
$checks = 0;
function checkCsrf(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
$token = DEEC_Session::csrfToken();
checkCsrf(strlen($token) === 64 && ctype_xdigit($token), 'Token is not a 256-bit random value');
checkCsrf(DEEC_Session::csrfToken() === $token, 'Parallel tabs rotate a valid token');
foreach ([null, '', [], [$token], str_repeat('0', 64), $token.'x'] as $invalid) checkCsrf(!DEEC_Session::validCsrfToken($invalid), 'Invalid token accepted');
for ($i = 0; $i < 20; $i++) checkCsrf(DEEC_Session::validCsrfToken($token), 'Concurrent auto-save token consumed');
$auth->getStorage()->write((object)['id' => 42, 'clientid' => 8]);
checkCsrf(!DEEC_Session::validCsrfToken($token), 'Previous tenant token accepted');
$other = DEEC_Session::csrfToken();
$auth->getStorage()->write((object)['id' => 42, 'clientid' => 7]);
checkCsrf(!DEEC_Session::validCsrfToken($other) && !DEEC_Session::validCsrfToken($token), 'Returning to a tenant reactivated old tabs');
$token = DEEC_Session::csrfToken();
$auth->getStorage()->write((object)['id' => 43, 'clientid' => 7]);
checkCsrf(!DEEC_Session::validCsrfToken($token), 'Previous user token accepted');
Zend_Registry::set('RequestCsrfToken', DEEC_Session::csrfToken());
$form = new DEEC_Form();
$form->addElement(['name' => 'title', 'type' => 'text']);
checkCsrf(substr_count($form->renderForm(), 'name="_csrf"') === 1, 'Native DEEC form has no unique CSRF field');
$html = $form->renderForm(['tabs' => ['overview' => ['title' => 'Overview'], 'details' => ['title' => 'Details']]]);
checkCsrf(substr_count($html, 'name="_csrf"') === 2, 'Tabbed DEEC forms lack individual fields');
$form->setMethod('get');
checkCsrf(!str_contains($form->renderForm(), 'name="_csrf"'), 'CSRF token can enter a GET URL');
checkCsrf(!array_key_exists('_csrf', $form->getParamElements()) && !array_key_exists('_csrf', $form->getFormatSchema()), 'CSRF metadata entered business form data');
$token = DEEC_Session::csrfToken();
DEEC_Session::logout();
checkCsrf(!DEEC_Session::validCsrfToken($token) && !$auth->hasIdentity() && $_SESSION === [], 'Logout retained a token or session data');
// The next login starts a new session.
$auth->getStorage()->write((object)['id' => 43, 'clientid' => 7]);
require_once $root.'/application/plugins/Csrf.php';
$token = DEEC_Session::csrfToken();
function csrfRequest(string $method, string $action, array $post = [], array $route = []): array {
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_HOST'] = 'example.invalid';
    $_SERVER['HTTPS'] = 'on';
    unset($_SERVER['HTTP_X_DEWAWI_CSRF']);
    $_POST = $post;
    $request = new Zend_Controller_Request_Http('https://example.invalid/erp/contacts/contact/'.$action);
    $request->setBaseUrl('/erp')->setModuleName($route[0] ?? 'contacts')->setControllerName($route[1] ?? 'contact')->setActionName($action)->setPost($post);
    $response = new Zend_Controller_Response_Http();
    $plugin = (new Application_Plugin_Csrf())->setRequest($request)->setResponse($response);
    return [$request, $response, $plugin];
}
foreach (['add', 'copy', 'delete', 'pin', 'lock', 'unlock', 'keepalive', 'send', 'save', 'generate', 'sync', 'state', 'logout', 'futurewrite'] as $action) {
    foreach (['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS'] as $method) {
        [$request, $response, $plugin] = csrfRequest($method, $action);
        $plugin->preDispatch($request);
        checkCsrf($response->getHttpResponseCode() === 405 && $request->getControllerName() === 'error', $method.' '.$action.' can reach a mutator');
    }
    foreach ([[], ['_csrf' => 'invalid'], ['_csrf' => [$token]]] as $post) {
        [$request, $response, $plugin] = csrfRequest('POST', $action, $post);
        $plugin->preDispatch($request);
        checkCsrf($response->getHttpResponseCode() === 403, $action.': invalid POST token accepted');
    }
    [$request, $response, $plugin] = csrfRequest('POST', $action, ['_csrf' => $token, 'csrf_token' => 'special', 'notes' => 'Fixture']);
    $plugin->preDispatch($request);
    checkCsrf($response->getHttpResponseCode() === 200 && $request->getControllerName() === 'contact', $action.': valid native token rejected');
    checkCsrf($request->getPost() === ['csrf_token' => 'special', 'notes' => 'Fixture'] && !array_key_exists('_csrf', $request->getParams()), 'Special token removed or generic metadata persisted');
    $plugin->preDispatch($request);
    checkCsrf($response->getHttpResponseCode() === 200, 'A forward consumed a valid token');
}
foreach (Application_Plugin_Csrf::READ_ACTIONS as $action) {
    [$request, $response, $plugin] = csrfRequest('GET', $action);
    $plugin->preDispatch($request);
    checkCsrf($response->getHttpResponseCode() === 200, 'Read action blocked: '.$action);
}
foreach (Application_Plugin_Csrf::ADD_FORMS as $route) {
    [$request, $response, $plugin] = csrfRequest('GET', 'add', [], explode('/', $route));
    $plugin->preDispatch($request);
    checkCsrf($response->getHttpResponseCode() === 200, 'Creation form blocked: '.$route);
}
// The retired stock taking pages (VM-04) are no creation form any more: GET add is refused like on any other route.
[$request, $response, $plugin] = csrfRequest('GET', 'add', [], ['items', 'inventory']);
$plugin->preDispatch($request);
checkCsrf(!in_array('items/inventory', Application_Plugin_Csrf::ADD_FORMS, true) && $response->getHttpResponseCode() === 405, 'Retired stock taking form still exempt');
// Mail message views and attachment downloads are read-only GET routes; the same action names elsewhere stay protected.
foreach ([['mail', 'index', 'message', 200], ['mail', 'index', 'attachment', 200], ['mail', 'index', 'moveresult', 200], ['mail', 'index', 'move', 405], ['mail', 'mailbox', 'message', 405], ['sales', 'index', 'message', 405], ['contacts', 'contact', 'attachment', 405],
	['mail', 'mailbox', 'sync', 405], ['mail', 'mailbox', 'save', 405], ['mail', 'mailbox', 'remove', 405], ['mail', 'index', 'read', 405], ['mail', 'index', 'readall', 405],
	['items', 'item', 'condition', 200], ['items', 'item', 'template', 200], ['items', 'item', 'units', 200], ['items', 'item', 'attribute', 405]] as [$module, $controller, $action, $status]) {
    [$request, $response, $plugin] = csrfRequest('GET', $action, [], [$module, $controller]);
    $plugin->preDispatch($request);
    checkCsrf($response->getHttpResponseCode() === $status, "Mail read route list mismatch: $module/$controller/$action");
}
foreach (['condition', 'template', 'units'] as $action) {
    [$request, $response, $plugin] = csrfRequest('POST', $action, ['op' => 'remove', 'id' => 1], ['items', 'item']);
    $plugin->preDispatch($request);
    checkCsrf($response->getHttpResponseCode() === 403, "items/item/$action: POST without token accepted");
}
foreach (['GET', 'HEAD'] as $method) foreach ([['contacts', 'attachment', 200], ['contacts', 'contact', 405], ['items', 'attachment', 405]] as [$module, $controller, $status]) {
    [$request, $response, $plugin] = csrfRequest($method, 'upload', [], [$module, $controller]);
    $plugin->preDispatch($request);
    checkCsrf($response->getHttpResponseCode() === $status, 'Attachment form exception escaped its exact route');
}
[$request, $response, $plugin] = csrfRequest('POST', 'edit', ['notes' => 'Fixture']);
$_SERVER['HTTP_X_DEWAWI_CSRF'] = $token;
$plugin->preDispatch($request);
checkCsrf($response->getHttpResponseCode() === 200 && $request->getPost() === ['notes' => 'Fixture'], 'AJAX header rejected or body modified');
unset($_SERVER['HTTP_X_DEWAWI_CSRF']);
[$request, $response, $plugin] = csrfRequest('POST', 'edit');
$request->setParam('_csrf', $token);
$plugin->preDispatch($request);
checkCsrf($response->getHttpResponseCode() === 403, 'A URL/query token was accepted');
[$request, $response, $plugin] = csrfRequest('GET', 'index');
foreach (['', '/erp/save', 'save', '?mode=save', 'https://example.invalid/erp/save', '//example.invalid/erp/save'] as $url) checkCsrf($plugin->isApplicationUrl($url, $request), 'Local action URL rejected: '.$url);
foreach (['https://external.invalid/erp/save', '//external.invalid/erp/save', 'http://example.invalid/erp/save', '/elsewhere', '/erp2/save', '../../../elsewhere', 'javascript:alert(1)', 'https://example.invalid:8443/erp/save'] as $url) checkCsrf(!$plugin->isApplicationUrl($url, $request), 'External action URL accepted: '.$url);
$request->setBaseUrl('/my%20erp');
checkCsrf($plugin->isApplicationUrl('/my%20erp/save', $request) && !$plugin->isApplicationUrl('/my%20erp2/save', $request), 'Encoded installation path boundary changed');
$request->setBaseUrl('/erp');
$plugin->preDispatch($request);
$html = '<form method="post"><input name="csrf_token" value="special"></form><form method="get"></form>'
    .'<form method="post" action="https://external.invalid/collect"></form><form data-action="/erp/save" method="post" action="/outside"></form>'
    .'<form data-method="post" method="get"></form><script>var literal="<form method=post>";</script><textarea><form method=post></textarea>';
$response->setBody($html);
$plugin->dispatchLoopShutdown();
checkCsrf(substr_count($response->getBody(), 'name="_csrf"') === 1, 'HTML injection leaked tokens to GET, external forms or literal markup');
checkCsrf(str_contains($response->getBody(), '<input name="csrf_token" value="special">'), 'Special form token replaced');
$response->setHeader('Content-Type', 'application/json', true)->setBody('{"literal":"<form method=post>"}');
$plugin->dispatchLoopShutdown();
checkCsrf($response->getBody() === '{"literal":"<form method=post>"}', 'JSON response altered');
foreach (['users/user/login', 'default/feedback/index', 'campaigns/unsubscribe/index', 'default/media/manager'] as $route) {
    [$module, $controller, $action] = explode('/', $route);
    [$request, $response, $plugin] = csrfRequest('POST', $action, [], [$module, $controller]);
    checkCsrf($plugin->hasIndependentProtection($request), 'Independent protection was replaced: '.$route);
}
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 1, 'clientid' => 7]));
foreach (Application_Plugin_Csrf::PUBLIC_ROUTES as $controller => $actions) foreach ($actions as $action) {
    [$request, $response, $plugin] = csrfRequest('POST', $action, [], ['shops', $controller]);
    checkCsrf($plugin->hasIndependentProtection($request), 'Public trust boundary changed: '.$controller.'/'.$action);
}
[$request, $response, $plugin] = csrfRequest('POST', 'state', [], ['shops', 'order']);
checkCsrf(!$plugin->hasIndependentProtection($request), 'Shop administration received a module-wide exception');
[$request, $response, $plugin] = csrfRequest('GET', 'export', [], ['admin', 'export']);
$plugin->preDispatch($request);
checkCsrf($response->getHttpResponseCode() === 405, 'Persistent export creation still uses GET');
Zend_Registry::getInstance()->offsetUnset('SiteContext');
require_once $root.'/application/controllers/helpers/Access.php';
class CsrfLockTable extends DEEC_Model_DbTable_Entity {
    public array $row = ['id' => 1, 'locked' => 0, 'lockedtime' => null];
    public int $writes = 0;
    public function __construct() {}
    public function getById(int $id): ?array { return $id === 1 ? $this->row : null; }
    public function lock(int $id): void { $this->row['locked'] = 42; $this->row['lockedtime'] = date('Y-m-d H:i:s'); $this->writes++; }
    public function unlock(int $id): void { $this->row['locked'] = 0; $this->writes++; }
}
class CsrfAccess extends Application_Controller_Action_Helper_Access {
    public $request;
    public $table;
    public function getName() { return 'Access'; }
    public function getRequest() { return $this->request; }
    public function disableView() {}
    protected function resolveDb($db = null) { return $db ?? $this->table; }
}
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
$table = new CsrfLockTable();
$access = new CsrfAccess();
[$access->request] = csrfRequest('GET', 'edit');
$access->lock(1, 42, 0, null, $table);
checkCsrf(Zend_Registry::get('RequestEditLock') === 1, 'Read-only edit did not mark its required POST lock');
checkCsrf($table->writes === 0, 'Opening an edit page changed its lock');
[$access->request] = csrfRequest('POST', 'lock');
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
checkCsrf($access->lock(1, 42, null, null, $table)['ok'] && $table->writes === 1, 'POST lock failed');
checkCsrf($access->keepalive(1, $table)['ok'] && $table->writes === 2, 'POST keepalive failed');
$table->row['locked'] = 99;
checkCsrf(!$access->unlock(1, $table)['ok'] && $table->writes === 2, 'Another user\'s lock was removed');
checkCsrf(!$access->keepalive(1, $table)['ok'] && $table->writes === 2, 'Keepalive stole another user\'s lock');
$table->row['locked'] = 42;
checkCsrf($access->unlock(1, $table)['ok'] && $table->writes === 3, 'Own lock could not be released');
[$access->request] = csrfRequest('GET', 'unlock');
checkCsrf(!$access->unlock(1, $table)['ok'] && $table->writes === 3, 'GET unlock changed state');
require_once $root.'/application/modules/contacts/controllers/DownloadController.php';
require_once $root.'/application/modules/contacts/controllers/DownloadsetController.php';
class CsrfDownloadController extends Contacts_DownloadController { public function init() { $this->_user = Zend_Registry::get('User'); } }
class CsrfDownloadsetController extends Contacts_DownloadsetController { public function init() { $this->_user = Zend_Registry::get('User'); } }
Zend_Controller_Action_HelperBroker::addHelper($access);
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Controller_Front::getInstance()->setControllerDirectory(['contacts' => $root.'/application/modules/contacts/controllers']);
foreach ([CsrfDownloadController::class, CsrfDownloadsetController::class] as $class) {
    $access->table = new CsrfLockTable();
    foreach (['lock', 'keepalive', 'unlock'] as $action) {
        [$request, $response, $plugin] = csrfRequest('POST', $action, ['_csrf' => DEEC_Session::csrfToken()], ['contacts', 'download']);
        $request->setParam('id', 1);
        Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
        $access->request = $request;
        $plugin->preDispatch($request);
        (new $class($request, $response))->{$action.'Action'}();
        checkCsrf(json_decode($response->getBody(), true)['ok'] === true, $class.' '.$action.' did not return its claim result');
    }
    checkCsrf($access->table->writes === 3 && $access->table->row['locked'] === 0, $class.' lock lifecycle failed');
}
echo 'PASS: '.$checks." CSRF session, identity, tenant, parallel-tab and native-form checks\n";
