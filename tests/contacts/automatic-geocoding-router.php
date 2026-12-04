<?php

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/erp/geocoding-fixture' && !str_starts_with($path, '/erp/contacts/address/')) { require __DIR__.'/map-router.php'; return; }
require __DIR__.'/map-bootstrap.php';
putenv('DEWAWI_AUTOMATIC_GEOCODING_CONFIG='.$work.'/automatic.ini');
mapActor((int)($_GET['tenant'] ?? 1), empty($_GET['denied']), !empty($_GET['guest']));
$request = new Zend_Controller_Request_Http(); $request->setBaseUrl('/erp');
$response = new Zend_Controller_Response_Http();
$front = Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
$front->setControllerDirectory(['default' => $root.'/application/controllers', 'contacts' => $root.'/application/modules/contacts/controllers']);
$front->getRouter()->route($request);
Zend_Layout::startMvc();
if ($path === '/erp/geocoding-fixture') {
	$fixture = json_decode(file_get_contents($work.'/automatic-fixture.json'), true);
	$form = new Contacts_Form_Contact(); $form->setValue('id', $fixture['contact']);
	$form->setMultiContext($fixture['contact'], 'contacts', 'contact');
	$form->setElementData('address', ['rows' => (new Contacts_Model_DbTable_Address())->getByParentId($fixture['contact'], 'contacts', 'contact')]);
	$html = $form->renderElement('address');
	header('Content-Type: text/html; charset=UTF-8');
	echo '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/erp/css/ui.css"><script>var action="edit",controller="contact",module="contacts",baseUrl="/erp",language="de-DE",cookiePath="/erp",id='.(int)$fixture['contact'].';</script>';
	foreach (['library/jQuery/jquery-1.12.4.min.js', 'library/jQuery/formatCurrency/jquery.formatCurrency-1.4.0.min.js', 'library/jQuery/datepicker/datepicker.min.js', 'library/jQuery/jquery.textchange.min.js', 'library/jQuery/jquery.cookie.js', 'library/jQuery/jquery.autosize.min.js', 'js/global.js', 'js/contact-geocoding.js'] as $script) echo '<script src="/erp/'.$script.'"></script>';
	echo '</head><body><main class="edit"><div id="messages"></div><form id="contact">'.$html.'</form></main></body></html>'; return;
}
$action = $request->getActionName();
if (!in_array($action, ['geocodingstatus', 'edit', 'sort'], true)) { http_response_code(404); return; }
$acl = new Application_Plugin_Acl(); $acl->setRequest($request)->setResponse($response); $acl->routeShutdown($request);
if ($request->getModuleName() !== 'contacts' || $response->isRedirect()) { $response->setBody('{"ok":false}')->sendResponse(); return; }
require_once $root.'/application/modules/contacts/controllers/AddressController.php';
class AutoHttpController extends Contacts_AddressController { public function init() { $this->_user = Zend_Registry::get('User'); } }
try { (new AutoHttpController($request, $response))->{$action.'Action'}(); }
catch (Throwable $error) { error_log((string)$error); $response->setHttpResponseCode(500)->setBody('{"ok":false}'); }
$response->sendResponse();
