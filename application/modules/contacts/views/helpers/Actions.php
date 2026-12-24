<?php
/**
* Class inserts neccery code for Toolbar	
*/
class Zend_View_Helper_Actions extends Zend_View_Helper_Abstract{

	public function Actions() {
		// Documents for the contact of the page: on other pages of the module (shop inquiries, downloads) the ID names no contact.
		if (($this->view->controller ?? '') !== 'contact') return;
		// Documents, tasks and processes for the contact, each offered with the permission to create it that the ACL checks on
		// the request (tasks without an entry keep the ACL default).
		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		$add = fn(string $module, string $controller) => $permission->hasActionPermission($module, $controller, 'add');
		$actions = [
			['sales', 'quote', 'ACTIONS_CREATE_QUOTE'], ['sales', 'salesorder', 'ACTIONS_CREATE_SALES_ORDER'], ['sales', 'invoice', 'ACTIONS_CREATE_INVOICE'],
			['sales', 'deliveryorder', 'ACTIONS_CREATE_DELIVERY_ORDER'], ['sales', 'creditnote', 'ACTIONS_CREATE_CREDIT_NOTE'], ['sales', 'reminder', 'ACTIONS_CREATE_REMINDER'],
			['purchases', 'quoterequest', 'ACTIONS_CREATE_QUOTE_REQUEST'], ['purchases', 'purchaseorder', 'ACTIONS_CREATE_PURCHASE_ORDER'],
			['tasks', 'task', 'ACTIONS_CREATE_TASK'], ['processes', 'process', 'ACTIONS_CREATE_PROCESS'],
		];
		foreach ($actions as [$module, $controller, $label]) {
			if (!($module === 'tasks' ? !$permission->hasModule('tasks') || $add('tasks', 'task') : $add($module, $controller))) continue;
			echo '<p><a data-method="post" href="' . $this->view->escape($this->view->url(['module' => $module, 'controller' => $controller, 'action' => 'add', 'contactid' => $this->view->id])) . '">'
				. $this->view->escape($this->view->translate($label)) . "</a></p>\n";
		}
	}
}
