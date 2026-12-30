<?php

class Items_AttributeController extends DEEC_Controller_Action
{
	public function deleteAction()
	{
		$this->disableView();
		// This legacy action targets the item table without a verified entity context.
		$this->getResponse()->setHttpResponseCode(403);
		return $this->_helper->json(['ok' => false, 'deletedIds' => [], 'blockedIds' => [], 'blockedReasons' => [], 'message' => 'MESSAGES_ACCESS_DENIED']);
	}

	// Item attributes are maintained by import and in the item; this controller only serves the import page. The other
	// actions it inherits have no model of their own and answer as missing; deletion keeps its refusal above.
	public function preDispatch()
	{
		if (!in_array($this->getRequest()->getActionName(), ['import', 'delete'], true)) throw new Zend_Controller_Action_Exception('Page not found', 404);
	}

	public function importAction()
	{
		if((new Items_Service_ImportReport($this))->download()) return;
		(new Items_Service_ImportPage($this, 'attribute'))->run();
		$this->view->messages = $this->_flashMessenger->getMessages();
	}
}
