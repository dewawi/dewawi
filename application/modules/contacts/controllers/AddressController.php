<?php

class Contacts_AddressController extends DEEC_Controller_MultiEntityAction
{
	protected function shouldPrepareAttachmentDirectory(): bool
	{
		return $this->getRequest()->getActionName() !== 'geocodingstatus';
	}

	public function geocodingstatusAction()
	{
		$this->disableView();
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
		if (!$this->getRequest()->isGet()) {
			$this->getResponse()->setHttpResponseCode(405)->setHeader('Allow', 'GET', true);
			return $this->_helper->json(['ok' => false]);
		}
		$id = filter_var($this->_getParam('parentid'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$context = Zend_Auth::getInstance()->hasIdentity() && $id
			? (new DEEC_Permission((array)Zend_Registry::get('User')))->getObjectContext($id, 'contacts', 'contact', 'view') : null;
		if (!$context) {
			$this->getResponse()->setHttpResponseCode(404);
			return $this->_helper->json(['ok' => false]);
		}
		$model = new Contacts_Model_AutomaticGeocoding($this->getDb()->getAdapter());
		return $this->_helper->json(['ok' => true] + $model->status($id, (int)$context['clientid']));
	}

	public function sortAction()
	{
		if (!$this->loadRow((int)$this->_getParam('id', 0))) return $this->jsonError('not_found');
		return parent::sortAction();
	}

	protected function getParentFormClass(): string
	{
		return Contacts_Form_Contact::class;
	}

	protected function getCreateDefaults(
		array $post
	): array {
		$client = Zend_Registry::get('Client');

		return [
			'type' => !empty($post['type'])
				? (string)$post['type']
				: 'billing',
			'country' => (string)(
				$client['country'] ?? '0'
			),
		];
	}
}
