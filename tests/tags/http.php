<?php
require __DIR__.'/bootstrap.php';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('~^/(?:js|css|library/jQuery)/~', $path)) {
	$file=realpath($root.$path);
	if (!$file || !str_starts_with($file,$root.'/') || !preg_match('/\.(js|css)$/',$file,$match)) { http_response_code(404); exit; }
	header('Content-Type: '.($match[1]==='js'?'application/javascript':'text/css')); readfile($file); exit;
}
$tenant = (int)($_SERVER['HTTP_X_TAG_TEST_TENANT'] ?? $_GET['tenant'] ?? 1);
if (!in_array($tenant,[1,2,3,100,101,200],true)) $tenant=1;
tagActor($tenant,!empty($_GET['denied']));
if (!empty($_GET['admin']) || ($_SERVER['HTTP_X_TAG_TEST_ADMIN'] ?? '') === '1') { $user=Zend_Registry::get('User'); $user['admin']=1; Zend_Registry::set('User',$user); }
if (!empty($_GET['guest'])) Zend_Auth::getInstance()->clearIdentity();
if ($path==='/counts') {
	header('Content-Type: application/json'); echo json_encode(['tags'=>(int)$db->fetchOne('SELECT COUNT(*) FROM tag'), 'assignments'=>(int)$db->fetchOne('SELECT COUNT(*) FROM tagentity'),'zero'=>(int)$db->fetchOne('SELECT COUNT(*) FROM tagentity WHERE tagid=0')]); exit;
}
if (preg_match('~^/form/(contacts|items)$~D',$path,$match)) {
	$module=$match[1]; $controller=$module==='contacts'?'contact':'item';
	$request=tagRequest($module,$controller,'edit');
	$plugin=new Application_Plugin_Csrf(); $plugin->setResponse(Zend_Controller_Front::getInstance()->getResponse()); $plugin->preDispatch($request);
	$formClass=$module==='contacts'?Contacts_Form_Contact::class:Items_Form_Item::class;
	$form=new $formClass();
	$form->setValues(['id'=>11,'name1'=>'Synthetic contact','sku'=>'SYN-11','title'=>'Synthetic item']);
	Zend_Controller_Action_HelperBroker::getStaticHelper('MultiEntityLoader')->populate($form,11,$module,$controller,1);
	if (!empty($_GET['readonly'])) $form->setMode('readonly');
	$view->toolbar=$module==='contacts'?new Contacts_Form_Toolbar():new Items_Form_Toolbar();
	$sidebar=$view->Tags($module,$controller);
	$html=$form->renderForm(['id'=>$controller,'tabs'=>['overview'=>['title'=>'TABS_OVERVIEW'],'contactperson'=>['title'=>'TABS_CONTACT_PERSONS'],'payment'=>['title'=>'TABS_PAYMENT']]]);
	tagPage($html,$module,$controller,'edit',$sidebar);
	exit;
}

function tagPage(string $html,string $module,string $controller,string $action='edit',string $sidebar='',string $toolbar=''): void {
	header('Content-Type: text/html; charset=utf-8');
	echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="dewawi-csrf-token" content="'.DEEC_Session::csrfToken().'"><link rel="stylesheet" href="/css/ui.css">';
	echo '<script>var id=11,action=' . json_encode($action) . ',controller='.json_encode($controller).',module='.json_encode($module).',baseUrl="",language="de-DE",cookiePath="/",deleteConfirm="Confirm",dwMessages=' . json_encode($GLOBALS['view']->getHelper('Messages')->getTranslations()) . ',dwDeleteTargets='.json_encode(DEEC_Controller_Action::getDeleteTargets()).';</script>';
	foreach (['library/jQuery/jquery-4.1.0.min.js','library/jQuery/formatCurrency/jquery.formatCurrency-1.4.0.min.js','library/jQuery/datepicker/datepicker.js','library/jQuery/jquery.autosize.min.js','js/global.js','js/tags.js','js/contacts.js'] as $file) echo '<script src="/'.$file.'"></script>';
	if ($module==='admin') echo $GLOBALS['view']->headScript();
	echo '</head><body>'.(new DEEC_Form())->renderButtonSymbols().'<div id="messages"></div><aside>'.$sidebar.'</aside>'.$toolbar.'<main id="content" class="'.$action.'">'.$html.'</main></body></html>'; exit;
}
$request=new Zend_Controller_Request_Http();
$response=new Zend_Controller_Response_Http();
$front=Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
$front->getRouter()->route($request);
$acl=(new Application_Plugin_Acl())->setRequest($request)->setResponse($response);
$acl->routeShutdown($request);
$csrf=(new Application_Plugin_Csrf())->setRequest($request)->setResponse($response);
if ($request->getControllerName()!=='error') $csrf->preDispatch($request);
if ($request->getControllerName()==='error' || $response->isRedirect() || !Zend_Auth::getInstance()->hasIdentity()) {
	$response->setBody('{"ok":false}')->sendResponse(); exit;
}
$module=$request->getModuleName(); $controller=$request->getControllerName(); $action=$request->getActionName();
$internal=$module==='admin' && $controller==='internaltag';
$legacy=$module==='admin' && $controller==='tag';
$trash=$module==='default' && $controller==='trash' && $action==='add';
if (!$internal && !$legacy && !$trash && (!in_array($module,['contacts','items'],true) || !in_array($controller,['tag','contact'],true) || !in_array($action,['get','add','edit','delete','tags','index','search'],true))) { http_response_code(404); exit; }
try {
	if ($trash) {
		require_once $root.'/application/controllers/TrashController.php';
		(new TrashController($request,$response))->addAction();
		if ($request->getModuleName()==='default') { $response->sendResponse(); exit; }
		$module=$request->getModuleName(); $controller=$request->getControllerName(); $action=$request->getActionName();
	}
	$class=ucfirst($module).'_'.ucfirst($controller).'Controller';
	(new $class($request,$response))->{$action.'Action'}();
	if ($internal && $action==='index') {
		$view->addScriptPath($root.'/application/modules/admin/views/scripts');
		$view->addScriptPath($root.'/application/views/scripts');
		tagPage($view->render('internaltag/index.phtml'),'admin','internaltag','index');
	}
	if ($controller==='contact' && in_array($action,['index','search'],true)) {
		$view->addScriptPath($root.'/application/modules/contacts/views/scripts');
		$view->addScriptPath($root.'/application/views/scripts');
		$html=$view->render('contact/index.phtml');
		if ($action==='index') { tagPage($html,$module,$controller,'index',$view->Tags($module,$controller),$view->Toolbar()); exit; }
		$response->setBody($html);
		(new Application_Plugin_ListResponse())->setRequest($request)->setResponse($response)->postDispatch($request);
	}
} catch (Throwable $error) { error_log((string)$error); $response->setHttpResponseCode($error instanceof Zend_Controller_Action_Exception ? $error->getCode() : 500)->setBody('{"ok":false}'); }
$response->sendResponse();
