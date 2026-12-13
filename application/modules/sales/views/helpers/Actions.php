<?php
/**
* Class inserts neccery code for Toolbar	
*/
class Zend_View_Helper_Actions extends Zend_View_Helper_Abstract{

	public function Actions() {
		$targets = [
			'quote' => ['salesorder' => 'ACTIONS_GENERATE_SALES_ORDER', 'invoice' => 'ACTIONS_GENERATE_INVOICE', 'deliveryorder' => 'ACTIONS_GENERATE_DELIVERY_ORDER', 'quoterequest' => 'ACTIONS_GENERATE_QUOTE_REQUEST', 'purchaseorder' => 'ACTIONS_GENERATE_PURCHASE_ORDER'],
			'salesorder' => ['quote' => 'ACTIONS_GENERATE_QUOTE', 'invoice' => 'ACTIONS_GENERATE_INVOICE', 'deliveryorder' => 'ACTIONS_GENERATE_DELIVERY_ORDER', 'quoterequest' => 'ACTIONS_GENERATE_QUOTE_REQUEST', 'purchaseorder' => 'ACTIONS_GENERATE_PURCHASE_ORDER', 'process' => 'ACTIONS_GENERATE_PROCESS'],
			'invoice' => ['quote' => 'ACTIONS_GENERATE_QUOTE', 'salesorder' => 'ACTIONS_GENERATE_SALES_ORDER', 'deliveryorder' => 'ACTIONS_GENERATE_DELIVERY_ORDER', 'creditnote' => 'ACTIONS_GENERATE_CREDIT_NOTE', 'quoterequest' => 'ACTIONS_GENERATE_QUOTE_REQUEST', 'purchaseorder' => 'ACTIONS_GENERATE_PURCHASE_ORDER', 'process' => 'ACTIONS_GENERATE_PROCESS'],
			'deliveryorder' => ['salesorder' => 'ACTIONS_GENERATE_SALES_ORDER', 'invoice' => 'ACTIONS_GENERATE_INVOICE', 'quoterequest' => 'ACTIONS_GENERATE_QUOTE_REQUEST', 'purchaseorder' => 'ACTIONS_GENERATE_PURCHASE_ORDER'],
			'creditnote' => ['salesorder' => 'ACTIONS_GENERATE_SALES_ORDER', 'invoice' => 'ACTIONS_GENERATE_INVOICE', 'quoterequest' => 'ACTIONS_GENERATE_QUOTE_REQUEST', 'purchaseorder' => 'ACTIONS_GENERATE_PURCHASE_ORDER'],
		];
		$view = $this->view;
		if ($view->controller == 'quote') echo '<h4>' . $view->escape($view->translate('ACTIONS_GENERATE_DOCUMENTS')) . '</h4>';
		foreach ($targets[$view->controller] ?? [] as $target => $label) {
			echo '<p>' . $view->getHelper('Button')->renderButton(['tag' => 'a', 'text' => $view->translate($label), 'icon' => false],
				['class' => 'dw-btn', 'data-document-generate' => '', 'href' => $view->url(['module' => $view->module, 'controller' => $view->controller, 'action' => 'generate', 'target' => $target])]) . '</p>';
		}
	}
}
