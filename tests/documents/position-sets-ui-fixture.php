<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$destination = $argv[2]; $locale = $argv[1]; $argv = [$argv[0]];
ob_start(); require __DIR__ . '/position-sets.php'; ob_end_clean();
$translator = new DEEC_Translate($locale); $translator->loadModule('sales');
Zend_Registry::set('DEEC_Translate', $translator);
Zend_Registry::set('Zend_Locale', new Zend_Locale($locale));
Zend_Registry::set('Zend_Currency', new Zend_Currency('EUR', $locale));
foreach (['A', 'B', 'C', 'readonly'] as $case) {
	setFixture('sales', 'quote', $case !== 'A');
	if ($case === 'B') {
		$adapter->rows['quotepos'][0]['possetid'] = $adapter->rows['quotepos'][1]['possetid'] = 2;
		$adapter->rows['quotepos'][] = array_replace($position, ['id' => 13, 'possetid' => 3]);
	}
	if ($case !== 'A') { $adapter->rows['quoteposset'][2]['title'] = ''; $adapter->rows['quoteposset'][1]['title'] = str_repeat('L', 255); }
	if ($case === 'readonly') $adapter->rows['quote'][0]['completed'] = 1;
	$request = new Zend_Controller_Request_Http();
	$request->setModuleName('sales')->setControllerName('position')->setActionName('index')->setParams(['parent' => 'quote', 'parentid' => 1, 'type' => 'pos']);
	Zend_Controller_Front::getInstance()->setRequest($request);
	$controller = new ReadSalesPositionController($request, new Zend_Controller_Response_Http());
	$controller->indexAction(); $view = $controller->view;
	$view->assign(['module' => 'sales', 'controller' => 'quote']);
	$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
	$view->addHelperPath($root . '/application/modules/sales/views/helpers', 'Zend_View_Helper');
	// The application's shared partials, as the layout of a request finds them, then the module's own scripts.
	$view->addScriptPath($root . '/application/views/scripts');
	$view->addScriptPath($root . '/application/modules/sales/views/scripts');
	$content = $view->render('position/index.phtml');
	$html = '<!doctype html><html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="file://' . $root . '/css/ui.css"><body class="edit"><div id="messages"></div><div id="content"><div class="dw-positions" data-parent="quote" data-type="pos">' . $content . '</div></div>';
	$html .= '<script src="file://' . $root . '/library/jQuery/jquery-4.1.0.min.js"></script><script>var language="' . substr($locale, 0, 2) . '", module="sales",controller="quote",action="edit",id=1,baseUrl="/fixture",cookiePath="/fixture", fixtureErrors=[], fixtureCalls=[], failRequest=false; window.addEventListener("error",function(e){fixtureErrors.push(e.message);}); $.fn.datepicker=function(){return this;};function autosize(){}; $.ajax=function(o){fixtureCalls.push({url:o.url,data:o.data});if(o.url.indexOf("/index/")<0){if(o.success)o.success(failRequest?{ok:false}:$.extend({ok:true,reloadPositions:o.url.indexOf("/positionset/edit/")<0},o.data));if(o.complete)o.complete();}return $.Deferred().resolve().promise();};</script><script src="file://' . $root . '/js/global.js"></script></body></html>';
	file_put_contents($destination . '/' . $locale . '-' . $case . '.html', $html);
}
echo "PASS: actual A/B/C/readonly position views rendered in $locale\n";
