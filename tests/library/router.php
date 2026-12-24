<?php

require __DIR__ . '/bootstrap.php';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// run.py asks whether the server on its port is its own: the name of its disposable folder.
if ($path === '/ping') { header('Content-Type: text/plain'); echo basename($work); exit; }
// The browser steps wait here in real time (see flow.py).
if ($path === '/wait') { usleep(100000); header('Content-Type: text/plain'); exit; }
if (preg_match('#^/(?:css|js|library/jQuery|images)/#', $path)) {
	$file = realpath($root . $path);
	if (!$file || !str_starts_with($file, $root . '/') || !preg_match('/\.(css|js|png|gif)$/', $file, $ext)) { http_response_code(404); exit; }
	header('Content-Type: ' . (['css' => 'text/css', 'js' => 'application/javascript', 'png' => 'image/png', 'gif' => 'image/gif'][$ext[1]]));
	readfile($file); exit;
}
if (preg_match('#^/(drive[a-z0-9-]*)\.html$#D', $path, $page) && is_file($work . '/' . $page[1] . '.html')) { header('Content-Type: text/html'); readfile($work . '/' . $page[1] . '.html'); exit; }
// The older file manager is not part of these checks: its frame only shows where it would be.
if (str_starts_with($path, '/library/FileManager/')) { header('Content-Type: text/html'); echo '<!doctype html><title>Dateimanager</title><p>Ältere Dateien</p>'; exit; }

$actor = (int)($_GET['actor'] ?? $_COOKIE['actor'] ?? 4101);
libraryActor($actor);
foreach (['actor', 'locale'] as $name) if (isset($_GET[$name])) setcookie($name, (string)$_GET[$name], 0, '/');
$locale = $_GET['locale'] ?? $_COOKIE['locale'] ?? 'de_DE';
if (!in_array($locale, ['de_DE', 'en_US'], true)) $locale = 'de_DE';
$tr = new DEEC_Translate($locale);
Zend_Registry::set('DEEC_Translate', $tr);
Zend_Registry::set('Zend_Locale', new Zend_Locale($locale));
Zend_Registry::set('RequestCsrfToken', DEEC_Session::csrfToken());
$view = new Zend_View(['scriptPath' => $root . '/application/views/scripts']);
$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();

// The files tab of a record's mask (record: module/controller, id; writable=0: the older files folder cannot be written),
// as the module's Files helper renders it in the edit view; masks without one (tasks) show the documents block itself.
if ($path === '/record') {
	[$module, $controller] = array_pad(explode('/', (string)($_GET['record'] ?? 'contacts/contact'), 2), 2, '');
	$files = is_file($root . '/application/modules/' . $module . '/views/helpers/Files.php');
	if (!preg_match('/^[a-z]+$/D', $module) || !preg_match('/^[a-z]+$/D', $controller) || (!$files && $module . '/' . $controller !== 'tasks/task')) { http_response_code(404); exit; }
	$tr->loadModule($module);
	$view->addScriptPath($root . '/application/modules/' . $module . '/views/scripts');
	$view->addHelperPath($root . '/application/modules/' . $module . '/views/helpers', 'Zend_View_Helper');
	[$view->language, $view->user, $view->module, $view->controller, $view->action, $view->id] = [$locale, Zend_Registry::get('User'), $module, $controller, 'edit', (int)($_GET['id'] ?? 0)];
	$view->dirwritable = ($_GET['writable'] ?? '1') === '1';
	// As the views do: the folder of the older file manager first (a sales document or process: its contact's).
	$view->contact = isset($_GET['contact']) ? ['id' => (int)$_GET['contact']] : null;
	if ($files) $view->FileManager();
	Zend_Controller_Front::getInstance()->setRequest((new Zend_Controller_Request_Http())->setModuleName($module)->setControllerName($controller)->setActionName('edit'));
	$layout = Zend_Layout::startMvc(['layoutPath' => $root . '/application/layouts/scripts', 'layout' => 'layout']);
	$layout->content = '<div class="edit"><h2>' . $view->escape($module . '/' . $controller . ' ' . $view->id) . '</h2><div id="tabFiles">' . ($files ? $view->Files() : $view->RecordDocuments($module, $controller, $view->id)) . '</div></div>';
	$view->addScriptPath($root . '/application/layouts/scripts');
	header('Content-Type: text/html; charset=utf-8');
	echo $view->render('layout.phtml');
	exit;
}

// The documents controller, and the issued documents of a contact (/contacts/contact/documentfiles/id/N), with the real
// ACL and CSRF plugins.
if (preg_match('#^/documents/([a-z]+)/?$#D', $path, $parts)) [$module, $controller, $action, $params] = ['default', 'documents', $parts[1], []];
elseif (preg_match('#^/contacts/contact/documentfiles/id/([0-9]+)$#D', $path, $parts)) [$module, $controller, $action, $params] = ['contacts', 'contact', 'documentfiles', ['id' => $parts[1]]];
else { http_response_code(404); exit; }
$tr->loadModule($module);
$request = new Zend_Controller_Request_Http();
$request->setModuleName($module)->setControllerName($controller)->setActionName($action)->setParams(['module' => $module, 'controller' => $controller, 'action' => $action] + $params);
$response = new Zend_Controller_Response_Http();
$front = Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
$front->setControllerDirectory(['default' => $root . '/application/controllers', 'contacts' => $root . '/application/modules/contacts/controllers'])->setParam('noErrorHandler', true);
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
[$view->language, $view->user, $view->module, $view->controller, $view->action] = [$locale, Zend_Registry::get('User'), $module, $controller, $action];
$acl = new Application_Plugin_Acl();
$acl->setRequest($request)->setResponse($response);
$acl->routeShutdown($request);
$refused = static fn() => $request->getModuleName() !== $module || $request->getControllerName() !== $controller;
if ($refused()) { http_response_code($response->getHttpResponseCode() >= 400 ? $response->getHttpResponseCode() : 403); echo 'ACL denied'; exit; }
$csrf = (new Application_Plugin_Csrf())->setRequest($request)->setResponse($response);
$csrf->preDispatch($request);
if ($refused()) { $response->sendHeaders(); http_response_code($response->getHttpResponseCode()); echo 'CSRF rejected'; exit; }
$renderer = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
$renderer->setView($view);
Zend_Layout::startMvc(['layoutPath' => $root . '/application/layouts/scripts', 'layout' => 'layout']);
try {
	if ($module === 'contacts') {
		$view->addScriptPath($root . '/application/modules/contacts/views/scripts');
		require_once $root . '/application/modules/contacts/controllers/ContactController.php';
		$instance = new Contacts_ContactController($request, $response);
	} else {
		require_once $root . '/application/controllers/DocumentsController.php';
		$instance = new DocumentsController($request, $response);
	}
	$request->setDispatched(true);
	$instance->dispatch($action . 'Action');
	if (!$renderer->getNoRender() && !$response->isRedirect() && $response->getBody() === '') {
		$layout = Zend_Layout::getMvcInstance();
		$layout->content = $view->render($controller . '/' . ($renderer->getScriptAction() ?: $action) . '.phtml');
		$view->addScriptPath($root . '/application/layouts/scripts');
		$response->setBody($layout->isEnabled() ? $view->render('layout.phtml') : $layout->content);
	}
} catch (Zend_Controller_Action_Exception $e) {
	$response->setHttpResponseCode(in_array($e->getCode(), [403, 404, 405], true) ? $e->getCode() : 500)->setBody('Request refused');
} catch (Throwable $e) { error_log((string)$e); $response->setHttpResponseCode(500)->setBody('Fixture request failed'); }
$csrf->dispatchLoopShutdown();
(new Application_Plugin_SecurityHeaders())->setRequest($request)->setResponse($response)->dispatchLoopShutdown();
$response->sendResponse();
