<?php

require __DIR__ . '/bootstrap.php';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/(?:css|js|library/jQuery|images)/#', $path)) {
	$file = realpath($root . $path);
	if (!$file || !str_starts_with($file, $root . '/') || !preg_match('/\.(css|js|png|gif)$/', $file, $ext)) { http_response_code(404); exit; }
	header('Content-Type: ' . (['css' => 'text/css', 'js' => 'application/javascript', 'png' => 'image/png', 'gif' => 'image/gif'][$ext[1]]));
	readfile($file); exit;
}
if (preg_match('#^/(drive[a-z0-9-]*)\.html$#D', $path, $page) && is_file($work . '/' . $page[1] . '.html')) { header('Content-Type: text/html'); readfile($work . '/' . $page[1] . '.html'); exit; }
// The browser steps wait here in real time (see flow.py).
if ($path === '/wait') { usleep(100000); header('Content-Type: text/plain'); exit; }
if ($path === '/autosave-log') { header('Content-Type: application/json'); echo is_file($work . '/autosave.log') ? json_encode(array_map('json_decode', file($work . '/autosave.log'))) : '[]'; exit; }

// The public delivery of a site of a tenant (/site/<tenant>/media/...): the stored-file route as the site router hands it over.
if (preg_match('#^/site/([0-9]+)(/(?:media|cache)/.*)$#D', $path, $site)) {
	mediaSite((int)$site[1]);
	$request = new Zend_Controller_Request_Http();
	$request->setBaseUrl('/site/' . $site[1])->setModuleName('contacts')->setControllerName('attachment')->setActionName('file');
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response)->setControllerDirectory(['contacts' => $root . '/application/modules/contacts/controllers']);
	Zend_Layout::startMvc(['layoutPath' => $root . '/application/layouts/scripts', 'layout' => 'plain']);
	Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->setView(new Zend_View(['scriptPath' => $root . '/application/views/scripts']));
	require_once $root . '/application/modules/contacts/controllers/AttachmentController.php';
	(new Contacts_AttachmentController($request, $response))->fileAction();
	$response->sendResponse();
	exit;
}

$actor = (int)($_GET['actor'] ?? $_COOKIE['actor'] ?? 3101);
$tenant = (int)($_GET['tenant'] ?? $_COOKIE['tenant'] ?? 31);
$admin = (int)$db->fetchOne('SELECT admin FROM user WHERE id = ?', [$actor]);
mediaActor($actor, $tenant, $admin);
foreach (['actor', 'tenant', 'locale'] as $name) if (isset($_GET[$name])) setcookie($name, (string)$_GET[$name], 0, '/');
$locale = $_GET['locale'] ?? $_COOKIE['locale'] ?? 'de_DE';
if (!in_array($locale, ['de_DE', 'en_US'], true)) $locale = 'de_DE';

// A form of the administration with fields of public media, as a page block or shop form shows them (admin/pageblock edit).
if ($path === '/fieldhost') $path = '/admin/pageblock/host';
if ($path === '/documents' || str_starts_with($path, '/documents/')) $path = '/default' . $path;
if (!preg_match('#^/(admin|default)/([a-z]+)(?:/([a-z]+))?((?:/[a-z]+/[^/]+)*)/?$#', $path, $parts)) { http_response_code(404); exit; }
[$module, $controller, $action] = [$parts[1], $parts[2], ($parts[3] ?? '') ?: 'index'];
if (!in_array("$module/$controller", ['admin/media', 'admin/pageblock', 'default/documents'], true)) { http_response_code(404); exit; }
$params = ['module' => $module, 'controller' => $controller, 'action' => $action];
preg_match_all('#/([a-z]+)/([^/]+)#', $parts[4] ?? '', $pairs, PREG_SET_ORDER);
foreach ($pairs as $pair) $params[$pair[1]] = rawurldecode($pair[2]);
$request = new Zend_Controller_Request_Http();
$request->setModuleName($module)->setControllerName($controller)->setActionName($action)->setParams($params);
$response = new Zend_Controller_Response_Http();
$front = Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
$front->setControllerDirectory(['default' => $root . '/application/controllers', 'admin' => $root . '/application/modules/admin/controllers'])->setParam('noErrorHandler', true);
$front->getRouter()->addDefaultRoutes();
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
$tr = new DEEC_Translate($locale);
$tr->loadModule($module);
Zend_Registry::set('DEEC_Translate', $tr);
Zend_Registry::set('Zend_Locale', new Zend_Locale($locale));
Zend_Registry::set('RequestCsrfToken', DEEC_Session::csrfToken());
$view = new Zend_View(['scriptPath' => $root . '/application/views/scripts']);
$view->addScriptPath($root . '/application/modules/' . $module . '/views/scripts');
$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
if ($module === 'admin') $view->addHelperPath($root . '/application/modules/admin/views/helpers', 'Zend_View_Helper');
[$view->language, $view->user, $view->module, $view->controller, $view->action] = [$locale, Zend_Registry::get('User'), $module, $controller, $action];

if ("$controller/$action" === 'pageblock/host') {
	$view->id = 801;
	$view->action = 'edit';
	$e = fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
	$value = static fn(string $name, string $fallback) => (string)($_GET[$name] ?? $fallback);
	$fields = [['image', 'Bild', 'image', '', '/media/images/pumpe.png'], ['logo', 'Logo', 'image', 'header', 'logo.png'], ['download', 'Download', 'file', '', ''], ['gallery', 'Galerie', 'image', '', '']];
	$form = '<div class="edit"><form id="pageblock" class="dw-form" method="post"><h2>' . $e($locale === 'de_DE' ? 'Block bearbeiten' : 'Edit block') . '</h2>';
	foreach ($fields as [$name, $label, $kind, $base, $default]) {
		$attributes = 'data-media-picker="' . $kind . '"' . ($base !== '' ? ' data-media-base="' . $base . '"' : '');
		$control = $name === 'gallery' ? '<textarea class="dw-textarea" name="gallery" id="gallery" ' . $attributes . ' data-media-multiple>' . $e($value($name, $default)) . '</textarea>'
			: '<input type="text" class="dw-input" name="' . $name . '" id="' . $name . '" ' . $attributes . ' value="' . $e($value($name, $default)) . '">';
		$form .= '<div class="dw-field"><label class="dw-label" for="' . $name . '">' . $e($label) . '</label>' . $control . '</div>';
	}
	$form .= '<div class="dw-field"><label class="dw-label" for="imagealt">Alt</label><input type="text" class="dw-input" name="imagealt" id="imagealt" value=""></div></form></div>' . $view->MediaPicker();
	$layout = Zend_Layout::startMvc(['layoutPath' => $root . '/application/layouts/scripts', 'layout' => 'layout']);
	$layout->content = $form;
	$view->addScriptPath($root . '/application/layouts/scripts');
	header('Content-Type: text/html; charset=utf-8');
	echo $view->render('layout.phtml');
	exit;
}

$acl = new Application_Plugin_Acl();
$acl->setRequest($request)->setResponse($response);
$acl->routeShutdown($request);
$refused = static fn() => $request->getModuleName() !== $module || $request->getControllerName() !== $controller;
if ($refused()) { http_response_code($response->getHttpResponseCode() >= 400 ? $response->getHttpResponseCode() : 403); echo 'ACL denied'; exit; }
$csrf = (new Application_Plugin_Csrf())->setRequest($request)->setResponse($response);
$csrf->preDispatch($request);
if ($refused()) { $response->sendHeaders(); http_response_code($response->getHttpResponseCode()); echo 'CSRF rejected'; exit; }
// The autosave of the form: the saved fields are recorded as the page block would receive them.
if ("$controller/$action" === 'pageblock/edit') {
	file_put_contents($work . '/autosave.log', json_encode(['id' => (int)($params['id'] ?? 0), 'post' => $_POST]) . "\n", FILE_APPEND);
	header('Content-Type: application/json');
	echo json_encode(['ok' => true, 'id' => (int)($params['id'] ?? 0)]);
	exit;
}
$renderer = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
$renderer->setView($view);
Zend_Layout::startMvc(['layoutPath' => $root . '/application/layouts/scripts', 'layout' => 'layout']);
try {
	require_once $root . '/application/' . ($module === 'admin' ? 'modules/admin/controllers/MediaController.php' : 'controllers/DocumentsController.php');
	$class = $module === 'admin' ? 'Admin_MediaController' : 'DocumentsController';
	$instance = new $class($request, $response);
	$request->setDispatched(true);
	$instance->dispatch($action . 'Action');
	if (!$renderer->getNoRender() && !$response->isRedirect() && $response->getBody() === '') {
		$script = $renderer->getScriptAction() ?: $action;
		$layout = Zend_Layout::getMvcInstance();
		$layout->content = $view->render($controller . '/' . $script . '.phtml');
		$view->addScriptPath($root . '/application/layouts/scripts');
		$response->setBody($layout->isEnabled() ? $view->render('layout.phtml') : $layout->content);
	} elseif ($response->getBody() !== '' && Zend_Layout::getMvcInstance()->isEnabled() && !$response->isRedirect() && $module === 'default') {
		// What the layout plugin does after the dispatch: the page around the content.
		$layout = Zend_Layout::getMvcInstance();
		$layout->content = $response->getBody();
		$view->addScriptPath($root . '/application/layouts/scripts');
		$response->setBody($view->render('layout.phtml'));
	}
} catch (Zend_Controller_Action_Exception $e) {
	$response->setHttpResponseCode(in_array($e->getCode(), [403, 404, 405], true) ? $e->getCode() : 500)->setBody('Request refused');
} catch (Throwable $e) { error_log((string)$e); $response->setHttpResponseCode(500)->setBody('Fixture request failed'); }
$csrf->dispatchLoopShutdown();
(new Application_Plugin_SecurityHeaders())->setRequest($request)->setResponse($response)->dispatchLoopShutdown();
$response->sendResponse();
