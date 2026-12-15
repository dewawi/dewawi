<?php

class Zend_View_Helper_EmailMessages extends Zend_View_Helper_Abstract
{
	public function EmailMessages(array $options = [])
	{
		$options += [
			'mode' => 'send',
		];

		// Only the merged message history, loaded by its tab: for pages without the send form (drafts, read views).
		if ($options['mode'] === 'history') return '<div id="emailmessages" class="dw-email-history"></div>';

		return $this->view->partial('partials/email-messages.phtml', [
			'emailForm' => $this->view->emailForm,
			'attachments' => $this->view->attachments,
			'documentUrl' => $this->view->documentUrl,
			'module' => $this->view->module,
			'controller' => $this->view->controller,
			'id' => $this->view->id,
			'mode' => $options['mode'],
		]);
	}
}
