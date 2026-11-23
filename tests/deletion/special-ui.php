<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start(); require dirname(__DIR__) . '/ui/toolbar-buttons.php'; ob_end_clean();
$start = $checks;
class SpecialActionList extends DEEC_List
{
	public function actions(array $row): string { return $this->renderActionsCell($row, ['elements' => [['name' => 'edit'], ['name' => 'copy'], ['name' => 'delete']]]); }
}
$inventory = json_decode(file_get_contents(__DIR__ . '/current-routes.json'), true, 512, JSON_THROW_ON_ERROR);
foreach (['de_DE', 'en_US'] as $locale) foreach ($inventory['routes'] as $route) {
	[$module, $controller] = explode('/', $route['route']);
	if (!in_array($route['family'], ['blocked', 'unregistered'], true) && !in_array($route['route'], ['sales/deliveryorder/delete', 'contacts/inquiry/delete', 'admin/export/delete'], true)) continue;
	toolbarContext($module, $controller, 'index'); buttonTranslations($locale);
	Zend_Registry::set('User', ['id' => 42, 'clientid' => 70, 'admin' => 1]);
	$rightsController = (new DEEC_Permission((array)Zend_Registry::get('User')))->resolveController(Zend_Controller_Front::getInstance()->getRequest());
	$adapter->permissions[0][$module] = json_encode([$rightsController => ['view', 'edit', 'add', 'delete']]);
	$form = new DEEC_Form();
	foreach (['edit', 'copy', 'delete'] as $name) $form->addElement(['name' => $name, 'type' => 'button', 'label' => $name, 'toolbar' => 'actions', 'wrap' => false]);
	check($form->renderElement('delete') === '' && $form->renderElement('edit') !== '' && $form->renderElement('copy') !== '', 'Blocked target UI removed valid editing/copy or retained deletion: ' . $route['route']);
	$view = new ButtonViewFixture(); $view->assign(['module' => $module, 'controller' => $controller, 'action' => 'index', 'toolbar' => $form]);
	$top = (new Zend_View_Helper_Toolbar())->setView($view)->toolbar();
	$bottom = (new Zend_View_Helper_ToolbarBottom())->setView($view)->ToolbarBottom();
	$list = new SpecialActionList(['module' => $module, 'controller' => $controller, 'view' => $view, 'toolbarInline' => $form]);
	$inline = $list->actions(['id' => 17]);
	check(!str_contains($top . $bottom . $inline, 'data-action="delete"') && str_contains($inline, 'data-action="edit"'), 'Blocked target retained a head/footer/inline delete button');
}
foreach (['tasks' => 'task', 'campaigns' => 'campaign'] as $module => $controller) {
	toolbarContext($module, $controller, 'edit'); unset($adapter->permissions[0][$module]);
	$f = new DEEC_Form(); $f->addElement(['name' => 'delete', 'type' => 'button']); $f->addElement(['name' => 'delete-position', 'type' => 'button']);
	check($f->renderElement('delete') === '' && $f->renderElement('delete-position') === '', 'Missing module permission exposed parent or position deletion');
}
toolbarContext('sales', 'quote', 'index'); $adapter->permissions[0]['sales'] = '{"quote":["view","edit","delete","add"]}';
$f = new DEEC_Form(); foreach (['edit', 'copy', 'delete'] as $name) $f->addElement(['name' => $name, 'type' => 'button']);
$l = new SpecialActionList(['module' => 'sales', 'controller' => 'quote', 'view' => new ButtonViewFixture(), 'toolbarInline' => $f]);
check(str_contains($l->actions(['id' => 17, 'state' => 100]), 'data-action="delete"') && !str_contains($l->actions(['id' => 17, 'state' => 100, 'quoteid' => 123]), 'data-action="delete"'), 'Document list exposed deletion for a numbered historical document or lost draft deletion');
echo 'PASS: ' . ($checks - $start) . " DE/EN blocked-route, head/footer/inline, valid edit/copy, missing rights and document UI assertions\n";
