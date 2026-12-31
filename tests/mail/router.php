<?php

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/ai_standin.php';
// Immediate AI processing (a reply suggestion, a check of one message) with the stand-in while a check scripts it,
// otherwise left to the worker the checks run themselves: no request ever reaches a provider.
Zend_Registry::set(Mail_Service_Ai::PROVIDERS, is_file($work . '/ai-standin.json') ? MailAiStandIn::factory($work) : null);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// A browser check releases a held stand-in answer (ai_standin.php "hold") once it saw the state while it is written.
if ($path === '/ai-release') { touch($work . '/ai-release'); http_response_code(204); exit; }
// Any request for these paths proves that untrusted content reached the network or executed.
if (preg_match('#^/(track|xss|remote)#', $path)) { file_put_contents($work . '/leaks.log', $path . "\n", FILE_APPEND); http_response_code(204); exit; }
if (preg_match('#^/(?:css|js|library/jQuery|library/TinyMCE|images)/#', $path)) {
	$file = realpath($root . $path);
	if (!$file || !str_starts_with($file, $root . '/') || !preg_match('/\.(css|js|png|gif)$/', $file, $ext)) { http_response_code(404); exit; }
	header('Content-Type: ' . (['css' => 'text/css', 'js' => 'application/javascript', 'png' => 'image/png', 'gif' => 'image/gif'][$ext[1]]));
	readfile($file); exit;
}
// A web server that delivers files/ as they are (no .htaccess), while the documents' storage flow asks for it.
if (str_starts_with($path, '/files/') && is_file($work . '/expose-files')) {
	$file = realpath($work . $path);
	if ($file && str_starts_with($file, $work . '/files/') && is_file($file)) { header('Content-Type: text/plain'); readfile($file); exit; }
}
// A browser check that drives the clock of a list page gets its fixture (fixtureclock=1) before the mail script.
if ($path === '/fixture-clock.js' && is_file($work . '/fixture-clock.js')) { header('Content-Type: application/javascript'); readfile($work . '/fixture-clock.js'); exit; }
if ($path === '/leak-count') { header('Content-Type: text/plain'); echo is_file($work . '/leaks.log') ? count(file($work . '/leaks.log')) : 0; exit; }
if (preg_match('#^/(browser|shot|setup-error-(?:de|en))\.html$#D', $path, $page)) { header('Content-Type: text/html'); readfile($work . '/' . $page[1] . '.html'); exit; }
$actor = (int)($_GET['actor'] ?? $_COOKIE['actor'] ?? 1);
$tenant = (int)($_GET['tenant'] ?? $_COOKIE['tenant'] ?? 1);
mailActor($actor, $tenant, in_array($actor, [4, 5904, 19106], true) ? 1 : 0);
foreach (['actor', 'tenant', 'locale', 'fixtureclock', 'timelimit'] as $name) if (isset($_GET[$name])) setcookie($name, (string)$_GET[$name], 0, '/');
// A hosting time limit of a few seconds (timelimit, kept for the pages a browser check opens from there).
if ($limit = (int)($_GET['timelimit'] ?? $_COOKIE['timelimit'] ?? 0)) set_time_limit($limit);
if (!empty($_GET['guest'])) Zend_Auth::getInstance()->clearIdentity();
// A host page in the real layout with the history container of an ERP object page (contact, document, task ...), as the
// object's message tab provides it; the history itself comes from the real contacts/email/index route below.
if (preg_match('#^/host/([a-z]+)/([a-z]+)/([0-9]+)(?:/contact/([0-9]+))?$#D', $path, $host)) $path = '/mail/host';
// A host page in the real layout with the documents block of a record (RecordDocuments), as the record's files tab shows it.
if (preg_match('#^/recordhost/([a-z]+)/([a-z]+)/([0-9]+)$#D', $path, $recordHost)) $path = '/mail/host';
// Mail routes, the communication history of contacts and ERP objects (contacts/email/index), the AI setup (admin/ai,
// admin/knowledge), the file storage (admin/storage) and the tenant's documents (/documents, a controller of the default module).
if (preg_match('#^/documents(/.*)?$#D', $path, $documents)) $path = '/default/documents' . ($documents[1] ?? '');
if (!preg_match('#^/(mail|contacts|admin|default)(?:/([a-z]+))?(?:/([a-z]+))?((?:/[a-z]+/[^/]+)*)/?$#', $path, $parts)) { http_response_code(404); exit; }
$module = $parts[1];
$controller = ($parts[2] ?? '') ?: 'index';
$action = ($parts[3] ?? '') ?: 'index';
if ($module === 'contacts' && "$controller/$action" !== 'email/index' || $module === 'admin' && !in_array($controller, ['ai', 'knowledge', 'storage'], true) || $module === 'default' && $controller !== 'documents') { http_response_code(404); exit; }
$params = ['module' => $module, 'controller' => $controller, 'action' => $action];
preg_match_all('#/([a-z]+)/([^/]+)#', $parts[4] ?? '', $pairs, PREG_SET_ORDER);
foreach ($pairs as $pair) $params[$pair[1]] = rawurldecode($pair[2]);
$request = new Zend_Controller_Request_Http();
$request->setModuleName($module)->setControllerName($controller)->setActionName($action)->setParams($params);
$response = new Zend_Controller_Response_Http();
$front = Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
$front->setControllerDirectory(['default' => $root . '/application/controllers', 'mail' => $root . '/application/modules/mail/controllers', 'contacts' => $root . '/application/modules/contacts/controllers',
	'admin' => $root . '/application/modules/admin/controllers'])->setParam('noErrorHandler', true);
$front->getRouter()->addDefaultRoutes();
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
$locale = $_GET['locale'] ?? $_COOKIE['locale'] ?? 'de_DE';
if (!in_array($locale, ['de_DE', 'en_US'], true)) $locale = 'de_DE';
$tr = new DEEC_Translate($locale);
$tr->loadModule($module);
Zend_Registry::set('DEEC_Translate', $tr);
Zend_Registry::set('Zend_Locale', new Zend_Locale($locale));
// The real ACL plugin decides before the controller runs.
$acl = new Application_Plugin_Acl();
$acl->setRequest($request)->setResponse($response);
if (!Zend_Auth::getInstance()->hasIdentity()) { http_response_code(302); header('Location: /users/user/login'); exit; }
if (!empty($host) || !empty($recordHost)) {
	$host = $host ?: $recordHost;
	$view = new Zend_View(['scriptPath' => $root . '/application/layouts/scripts']);
	$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
	[$view->module, $view->controller, $view->id, $view->language, $view->user] = [$host[1], $host[2], (int)$host[3], $locale, Zend_Registry::get('User')];
	// The session token the CSRF plugin hands every page of a signed-in user.
	Zend_Registry::set('RequestCsrfToken', DEEC_Session::csrfToken());
	$layout = Zend_Layout::startMvc(['layoutPath' => $root . '/application/layouts/scripts', 'layout' => 'layout']);
	$layout->content = !empty($recordHost) ? '<div id="tabFiles">' . $view->RecordDocuments($host[1], $host[2], (int)$host[3]) . '</div>'
		: '<input type="hidden" name="contactid" value="' . (int)($host[4] ?? 0) . '"><div id="output" style="display:none"></div><div id="emailmessages" class="dw-email-history" data-history-autoload></div>';
	header('Content-Type: text/html; charset=utf-8');
	echo $view->render('layout.phtml');
	exit;
}
$acl->routeShutdown($request);
// A refusal routes to default/error: the controller tells it also for the default module (/documents).
$refused = static fn() => $request->getModuleName() !== $module || $request->getControllerName() !== $controller;
if ($refused()) { http_response_code($response->getHttpResponseCode()); echo 'ACL denied'; exit; }
// The real CSRF plugin: read-only GET routes only, POST with the session token.
$csrf = (new Application_Plugin_Csrf())->setRequest($request)->setResponse($response);
$csrf->preDispatch($request);
if ($refused()) { $response->sendHeaders(); http_response_code($response->getHttpResponseCode()); echo 'CSRF rejected'; exit; }
// The history runs through the real dispatcher, view renderer and contacts helpers.
if ($module === 'contacts') {
	Zend_Layout::startMvc(['layoutPath' => $root . '/application/layouts/scripts', 'layout' => 'layout']);
	$view = new Zend_View(['scriptPath' => $root . '/application/views/scripts']);
	$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
	Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->setView($view);
	try { $front->getDispatcher()->dispatch($request, $response); }
	catch (Throwable $e) { error_log((string)$e); $response->setHttpResponseCode(500)->setBody('Fixture request failed'); }
	$csrf->dispatchLoopShutdown();
	(new Application_Plugin_SecurityHeaders())->setRequest($request)->setResponse($response)->dispatchLoopShutdown();
	$response->sendResponse();
	exit;
}
$view = new Zend_View(['scriptPath' => $root . '/application/views/scripts']);
$view->addScriptPath($root . '/application/modules/' . $module . '/views/scripts');
$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
if ($module === 'admin') $view->addHelperPath($root . '/application/modules/admin/views/helpers', 'Zend_View_Helper');
$view->language = $locale;
$view->user = Zend_Registry::get('User');
$renderer = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
$renderer->setView($view);
Zend_Layout::startMvc(['layoutPath' => $root . '/application/layouts/scripts', 'layout' => 'layout']);
try {
	if ($module === 'mail' && !in_array($controller, ['index', 'mailbox', 'compose'], true)) throw new RuntimeException('Unknown fixture controller');
	if ($module === 'admin') require_once $root . '/application/modules/admin/controllers/' . ucfirst($controller) . 'Controller.php';
	if ($module === 'default') require_once $root . '/application/controllers/DocumentsController.php';
	$class = ($module === 'default' ? '' : ucfirst($module) . '_') . ucfirst($controller) . 'Controller';
	$instance = new $class($request, $response);
	$instance->{$action . 'Action'}();
	if (!$renderer->getNoRender() && !$response->isRedirect()) {
		$script = $renderer->getScriptAction() ?: $action;
		$layout = Zend_Layout::getMvcInstance();
		$layout->content = $view->render($controller . '/' . $script . '.phtml');
		$view->addScriptPath($root . '/application/layouts/scripts');
		// Parts of a page (the documents of a record) come without layout.
		$response->setBody($layout->isEnabled() ? $view->render('layout.phtml') : $layout->content);
	}
} catch (Zend_Controller_Action_Exception $e) {
	// The admin page refuses like the error controller does: status only, no details.
	$refused = $module === 'admin' && in_array($e->getCode(), [403, 404, 405], true);
	if (!$refused) error_log((string)$e);
	$response->setHttpResponseCode($refused ? $e->getCode() : 500)->setBody($module === 'admin' ? 'Request refused' : 'Fixture request failed');
} catch (Throwable $e) { error_log((string)$e); $response->setHttpResponseCode(500)->setBody('Fixture request failed'); }
if (($_GET['fixtureclock'] ?? $_COOKIE['fixtureclock'] ?? '') === '1' && is_file($work . '/fixture-clock.js')) $response->setBody(preg_replace('#<script[^>]+/js/mail\.js#', '<script src="/fixture-clock.js"></script>$0', (string)$response->getBody(), 1));
$csrf->dispatchLoopShutdown();
(new Application_Plugin_SecurityHeaders())->setRequest($request)->setResponse($response)->dispatchLoopShutdown();
$response->sendResponse();
