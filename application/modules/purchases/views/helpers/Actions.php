<?php
/**
* Class inserts neccery code for Toolbar	
*/
class Zend_View_Helper_Actions extends Zend_View_Helper_Abstract{

	public function Actions() {
		$targets = [
			'quoterequest' => ['salesorder' => 'ACTIONS_GENERATE_SALES_ORDER', 'invoice' => 'ACTIONS_GENERATE_INVOICE', 'purchaseorder' => 'ACTIONS_GENERATE_PURCHASE_ORDER'],
			'purchaseorder' => ['salesorder' => 'ACTIONS_GENERATE_SALES_ORDER', 'invoice' => 'ACTIONS_GENERATE_INVOICE', 'quoterequest' => 'ACTIONS_GENERATE_QUOTE_REQUEST'],
		];
		$view = $this->view;
		foreach ($targets[$view->controller] ?? [] as $target => $label) {
			echo '<p>' . $view->getHelper('Button')->renderButton(['tag' => 'a', 'text' => $view->translate($label), 'icon' => false],
				['class' => 'dw-btn', 'data-document-generate' => '', 'href' => $view->url(['module' => $view->module, 'controller' => $view->controller, 'action' => 'generate', 'target' => $target])]) . '</p>';
		}
	}
}
