<?php
/**
* Class inserts neccery code for Toolbar	
*/
class Zend_View_Helper_Actions extends Zend_View_Helper_Abstract{

	public function Actions() {
		// Documents for the contact of the page: on other pages of the module (shop inquiries, downloads) the ID names no contact.
		if (($this->view->controller ?? '') !== 'contact') return;
		?>
		<p><a data-method="post" href="<?php echo $this->view->url(array('module'=>'sales', 'controller'=>'quote', 'action'=>'add', 'contactid'=>$this->view->id));?>"><?php echo $this->view->translate('ACTIONS_CREATE_QUOTE') ?></a></p>
		<p><a data-method="post" href="<?php echo $this->view->url(array('module'=>'sales', 'controller'=>'salesorder', 'action'=>'add', 'contactid'=>$this->view->id));?>"><?php echo $this->view->translate('ACTIONS_CREATE_SALES_ORDER') ?></a></p>
		<p><a data-method="post" href="<?php echo $this->view->url(array('module'=>'sales', 'controller'=>'invoice', 'action'=>'add', 'contactid'=>$this->view->id));?>"><?php echo $this->view->translate('ACTIONS_CREATE_INVOICE') ?></a></p>
		<p><a data-method="post" href="<?php echo $this->view->url(array('module'=>'sales', 'controller'=>'deliveryorder', 'action'=>'add', 'contactid'=>$this->view->id));?>"><?php echo $this->view->translate('ACTIONS_CREATE_DELIVERY_ORDER') ?></a></p>
		<p><a data-method="post" href="<?php echo $this->view->url(array('module'=>'sales', 'controller'=>'creditnote', 'action'=>'add', 'contactid'=>$this->view->id));?>"><?php echo $this->view->translate('ACTIONS_CREATE_CREDIT_NOTE') ?></a></p>
		<p><a data-method="post" href="<?php echo $this->view->url(array('module'=>'sales', 'controller'=>'reminder', 'action'=>'add', 'contactid'=>$this->view->id));?>"><?php echo $this->view->translate('ACTIONS_CREATE_REMINDER') ?></a></p>
		<p><a data-method="post" href="<?php echo $this->view->url(array('module'=>'purchases', 'controller'=>'quoterequest', 'action'=>'add', 'contactid'=>$this->view->id));?>"><?php echo $this->view->translate('ACTIONS_CREATE_QUOTE_REQUEST') ?></a></p>
		<p><a data-method="post" href="<?php echo $this->view->url(array('module'=>'purchases', 'controller'=>'purchaseorder', 'action'=>'add', 'contactid'=>$this->view->id));?>"><?php echo $this->view->translate('ACTIONS_CREATE_PURCHASE_ORDER') ?></a></p>
		<?php // Tasks and processes for the contact, offered with the permission to create them (tasks without an entry keep the ACL default). ?>
		<?php $permission = new DEEC_Permission((array)Zend_Registry::get('User')); ?>
		<?php if (!$permission->hasModule('tasks') || $permission->hasActionPermission('tasks', 'task', 'add')) : ?>
		<p><a data-method="post" href="<?php echo $this->view->url(array('module'=>'tasks', 'controller'=>'task', 'action'=>'add', 'contactid'=>$this->view->id));?>"><?php echo $this->view->translate('ACTIONS_CREATE_TASK') ?></a></p>
		<?php endif; ?>
		<?php if ($permission->hasActionPermission('processes', 'process', 'add')) : ?>
		<p><a data-method="post" href="<?php echo $this->view->url(array('module'=>'processes', 'controller'=>'process', 'action'=>'add', 'contactid'=>$this->view->id));?>"><?php echo $this->view->translate('ACTIONS_CREATE_PROCESS') ?></a></p>
		<?php endif; ?>
		<?php
	}
}
