<?php

// The e-mails a website sends: edit the tenant's own text of a notification, preview it, return to the default text.
// No records are listed, added or deleted here, so it has none of the shared entity actions.
class Admin_ShopemailController extends Zend_Controller_Action
{
	private const PREVIEW_POLICY = "sandbox; default-src 'none'; img-src https:; style-src 'unsafe-inline'; frame-ancestors 'self'";
	private Admin_Service_ShopEmails $emails;
	private Zend_Controller_Action_Helper_FlashMessenger $messages;

	public function init()
	{
		(new Shops_Service_ShippingConfiguration())->requireAdmin();
		$this->emails = new Admin_Service_ShopEmails();
		$this->messages = $this->_helper->getHelper('FlashMessenger');
		$this->view->assign(['module' => 'admin', 'controller' => 'shopemail', 'action' => $this->getRequest()->getActionName(), 'id' => 0, 'toolbar' => null,
			'user' => Zend_Registry::get('User'), 'client' => Zend_Registry::get('Client')]);
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
	}

	public function editAction()
	{
		$request = $this->getRequest();
		[$shopId, $notification] = $this->target();
		$session = new Zend_Session_Namespace('AdminShopEmail');
		$key = $shopId . ':' . $notification;
		$errors = $placeholders = [];
		$input = null;
		try {
			if ($request->isPost()) {
				$operation = $request->getPost('operation');
				if ($operation === 'save') {
					try {
						$saved = $this->emails->save($shopId, $notification, (array)$request->getPost());
						$reset = (array)($session->reset ?? []);
						unset($reset[$key]);
						$session->reset = $reset;
						$this->messages->addMessage(['type' => $saved ? 'success' : 'info', 'message' => $saved ? 'ADMIN_SITE_EMAIL_SAVED' : 'ADMIN_SITE_EMAIL_UNCHANGED']);
						return $this->redirectToEdit($shopId, $notification);
					} catch (Admin_Service_ShopEmailsException $e) {
						$this->getResponse()->setHttpResponseCode(422);
						[$errors, $placeholders] = [$e->errors, $e->placeholders];
						$input = array_map(static fn($value): string => is_string($value) ? $value : '', array_intersect_key((array)$request->getPost(), array_flip(['subject', 'body'])));
					}
				} elseif ($operation === 'reset') {
					$reset = (array)($session->reset ?? []);
					$reset[$key] = $this->emails->reset($shopId, $notification);
					$session->reset = $reset;
					$this->messages->addMessage(['type' => 'success', 'message' => 'ADMIN_SITE_EMAIL_RESET_DONE']);
					return $this->redirectToEdit($shopId, $notification);
				} elseif ($operation === 'restore') {
					$reset = (array)($session->reset ?? []);
					$restored = $this->emails->restore($shopId, $notification, (array)($reset[$key] ?? []));
					unset($reset[$key]);
					$session->reset = $reset;
					$this->messages->addMessage(['type' => $restored ? 'success' : 'warning', 'message' => $restored ? 'ADMIN_SITE_EMAIL_RESTORED' : 'ADMIN_SITE_EMAIL_RESTORE_UNAVAILABLE']);
					return $this->redirectToEdit($shopId, $notification);
				} else {
					throw new Zend_Controller_Action_Exception('Bad request', 400);
				}
			} elseif (!$request->isGet()) {
				throw new Zend_Controller_Action_Exception('Method not allowed', 405);
			}
			$data = $this->emails->load($shopId, $notification);
		} catch (DomainException $e) {
			throw new Zend_Controller_Action_Exception($e->getMessage(), in_array($e->getCode(), [403, 404], true) ? $e->getCode() : 409);
		} catch (InvalidArgumentException $e) {
			throw new Zend_Controller_Action_Exception('Bad request', 400);
		}
		$this->view->assign($data + ['errors' => $errors, 'unknown' => $placeholders, 'input' => $input, 'undo' => !empty($session->reset[$key]) && !$data['own'],
			'previewUrl' => $this->view->url(['module' => 'admin', 'controller' => 'shopemail', 'action' => 'preview', 'shopid' => $shopId, 'notification' => $notification], null, true)]);
		$this->view->messages = array_merge($this->messages->getMessages(), $this->messages->getCurrentMessages());
		$this->messages->clearCurrentMessages();
	}

	// Rendered in a sandboxed frame of the editor: the given or the current text with sample data, never sent.
	public function previewAction()
	{
		$request = $this->getRequest();
		if (!$request->isGet() && !$request->isPost()) throw new Zend_Controller_Action_Exception('Method not allowed', 405);
		[$shopId, $notification] = $this->target();
		try {
			$preview = $this->emails->preview($shopId, $notification, $request->isPost() ? (array)$request->getPost() : null);
		} catch (DomainException $e) {
			throw new Zend_Controller_Action_Exception($e->getMessage(), in_array($e->getCode(), [403, 404], true) ? $e->getCode() : 409);
		} catch (InvalidArgumentException $e) {
			throw new Zend_Controller_Action_Exception('Bad request', 400);
		}
		$this->_helper->layout()->disableLayout();
		$this->_helper->viewRenderer->setNoRender(true);
		$t = fn(string $key): string => htmlspecialchars($this->view->translate($key));
		$this->getResponse()->setHeader('Content-Type', 'text/html; charset=utf-8', true)->setHeader('Content-Security-Policy', self::PREVIEW_POLICY, true)
			->setBody('<!DOCTYPE html><html lang="' . htmlspecialchars(substr($preview['locale'], 0, 2)) . '"><head><meta charset="utf-8"><title>' . $t('ADMIN_SITE_EMAIL_PREVIEW') . '</title></head>'
				. '<body style="margin: 0; padding: 16px; font-family: Arial, sans-serif; font-size: 14px; color: #222;">'
				. '<p style="margin: 0 0 12px; padding-bottom: 8px; border-bottom: 1px solid #ddd;"><strong>' . $t('ADMIN_SITE_EMAIL_SUBJECT') . ':</strong> ' . htmlspecialchars($preview['subject']) . '</p>'
				. $preview['html']
				. ($notification === 'checkout' ? '<p style="color: gray;">' . $t('ADMIN_SITE_EMAIL_PREVIEW_SUMMARY') . '</p>' : '')
				. '</body></html>');
	}

	private function target(): array
	{
		$shopId = filter_var($this->_getParam('shopid', 0), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$notification = $this->_getParam('notification', '');
		if ($shopId === false || !is_string($notification) || !in_array($notification, Shops_Service_EmailTemplates::NOTIFICATIONS, true)) throw new Zend_Controller_Action_Exception('Not found', 404);
		return [$shopId, $notification];
	}

	private function redirectToEdit(int $shopId, string $notification)
	{
		return $this->_helper->redirector->gotoSimple('edit', 'shopemail', 'admin', ['shopid' => $shopId, 'notification' => $notification]);
	}
}
