<?php

class Application_Controller_Action_Helper_Email extends Zend_Controller_Action_Helper_Abstract
{
	public function sendEmail($module, $controller, $redirect = false, $items = null, int $shopOrderId = 0, ?array $inquiry = null, array $attachPaths = [])
	{
		$request = $this->getRequest();
		if (!$request->isPost()) {
			return ['ok' => false, 'errors' => ['Not a POST']];
		}

		$data = $request->getPost();
		unset($data['__shop_order']);
		$checkoutOrigin = $module === 'shops' && ($controller === 'checkout' || $request->getControllerName() === 'checkout');
		$verifiedOrderId = 0;
		if ($shopOrderId !== 0) {
			if ($shopOrderId <= 0 || $module !== 'shops' || $controller !== 'checkout' || !Zend_Registry::isRegistered('SiteContext') || !is_string($data['checkout_token'] ?? null)) throw new RuntimeException('Invalid shop order notification context');
			$context = Zend_Registry::get('SiteContext');
			$shop = Zend_Registry::get('Shop');
			if ((int)$shop['id'] !== (int)$context->getSiteId() || (int)$shop['clientid'] !== (int)$context->getClientId()) throw new RuntimeException('Shop notification sender context mismatch');
			$order = (new Shops_Model_DbTable_Order())->setClientId((int)$context->getClientId())->getByCheckoutToken((int)$context->getSiteId(), $data['checkout_token']);
			if (!$order || (int)$order['id'] !== $shopOrderId || strcasecmp((string)$order['email'], trim((string)($data['email'] ?? ''))) !== 0) throw new RuntimeException('Shop order notification is not available');
			$verifiedOrderId = $shopOrderId;
			if (Shops_Service_OrderSnapshot::decode($order['snapshot'] ?? null)) {
				$data['__shop_order'] = $order;
				$items = [];
				foreach ((new Shops_Model_DbTable_Orderpos())->setClientId((int)$context->getClientId())->getForOrder($order) as $position) {
					$row = Shops_Service_OrderSnapshot::decode($position['snapshot']);
					$items[] = ['title' => $row['title'], 'sku' => $row['sku'], 'price' => $position['price'], 'quantity' => $position['quantity']];
				}
			}
		}
		if ($module === 'shops') {
			// Public shop input never routes recipients or attachments; server-side callers pass attachments explicitly.
			$data = array_diff_key($data, array_flip(['cc', 'bcc', 'replyto', 'files', '__attach_paths']));
		}

		if ($module === 'shops' && ($controller === 'inquiry' || $controller === 'offer')) {
			// The inquiry controller passes the revalidated values of all steps; unfiltered session drafts are never merged.
			// Optional: Subject und Nachricht aus einem freien Feld ergänzen (z. B. wenn letzte Eingabeseite)
			if (!isset($data['subject'])) {
				$data['subject'] = 'Anfrageformular';
			}
			if (!isset($data['message'])) {
				$data['message'] = 'Dies ist eine automatisch generierte Anfrage.';
			}
		}
		if(true) {
			$messageid = $request->getParam('messageid', 0);
			$contactid = $request->getParam('contactid', 0);
			$documentid = $request->getParam('documentid', 0);
			$campaignid = $request->getParam('campaignid', 0);
			if ($module === 'shops') {
				// Shop messages reference only server-verified records: the checkout order or the stored inquiry.
				$messageid = $contactid = $campaignid = 0;
				$documentid = $checkoutOrigin ? $verifiedOrderId : (int)($inquiry['row']['id'] ?? 0);
			}

			if($module == 'shops') {
				if($controller == 'checkout') {
					$form = new Shops_Form_Checkout();
				} else {
					$form = new Shops_Form_Contact();
				}

				$emailmessageDb = new Shops_Model_DbTable_Emailmessage();
			} else {
				$form = new Contacts_Form_Contact();

				$emailmessageDb = new Contacts_Model_DbTable_Emailmessage();

				$recipients = array();

				if($messageid) {
					$emailmessage = $emailmessageDb->getById((int)$messageid);
					// Messages written in the mail module keep their private copies (Bcc) there: only their author resends them (Mail_Service_Send::again()).
					if(!$emailmessage || ($emailmessage['module'] ?? '') === 'mail') throw new RuntimeException('Email message is not available');
					if (($emailmessage['module'] ?? '') === 'calendar') throw new RuntimeException('Calendar invitations must use the calendar send action');
					$contactid = (int)($emailmessage['contactid'] ?? 0);
					$documentid = (int)($emailmessage['documentid'] ?? 0);
					$campaignid = (int)($emailmessage['campaignid'] ?? 0);

					unset($emailmessage['id'], $emailmessage['messagesent'], $emailmessage['messagesentby'], $emailmessage['response']);

					$data = $emailmessage;
				}

				$quoteRecipient = $this->getQuoteRecipient($data, (int)$documentid, (bool)$messageid, (int)$campaignid);

				if($quoteRecipient !== null) {
					$recipients[0] = $quoteRecipient;
				} elseif($messageid) {
					$recipients[0]['email'] = $data['recipient'];
					$recipients[0]['contactid'] = $contactid;
				} else {
					$emailDb = new Contacts_Model_DbTable_Email();
					$emailArray = $emailDb->getById((int)($data['recipient'] ?? 0));
					if(!$emailArray) throw new RuntimeException('Email recipient is not available');
					$recipients[0]['email'] = $emailArray['email'];

					if($emailArray['controller'] == 'contact') {
						$recipients[0]['contactid'] = $emailArray['parentid'];
					} elseif($emailArray['controller'] == 'contactperson') {
						$contactpersonDb = new Contacts_Model_DbTable_Contactperson();
						$contactpersonDb->setClientId((int)$emailArray['clientid']);
						$contactperson = $contactpersonDb->getById($emailArray['parentid']);
						if(!$contactperson) throw new RuntimeException('Contact person is not available');

						$recipients[0]['contactid'] = (int)$contactperson['parentid'];
						foreach(['salutation', 'title', 'firstname', 'lastname', 'position', 'department'] as $field) {
							$recipients[0][$field] = (string)($contactperson[$field] ?? '');
						}
					}
				}
			}

			$data['purpose'] = $this->resolveEmailPurpose($module, $data, (int)$documentid, (int)$campaignid, (bool)$messageid, isset($quoteRecipient));

			if($form->isValid($data) || true) {
				// Get form data
				if($controller == 'inquiry' || $controller === 'offer') {
					$formData = $data;
				} else {
					$formData = $form->getValues();
				}

				if ($module === 'shops') $formData = array_diff_key($formData, array_flip(['cc', 'bcc', 'replyto', 'files', '__attach_paths'])) + ($attachPaths ? ['__attach_paths' => $attachPaths] : []);
				if($form->isValid($data) || true) {
					// Get SMTP settings
					list($smtpConfig, $fromEmail, $fromName) = $this->getEmailConfig($module);

					if($module === 'shops') {
						$customerEmail = DEEC_Filter::email((string)($data['email'] ?? '')) ?? '';
						$recipients = [[
							'email' => $customerEmail,
							'contactid' => 0,
							'roles' => ['customer'],
						]];

						if(strcasecmp($customerEmail, $fromEmail) === 0) {
							$recipients[0]['roles'][] = 'internal';
						} else {
							$recipients[] = [
								'email' => $fromEmail,
								'contactid' => 0,
								'roles' => ['internal'],
							];
						}
					}

					return $this->sendEmails($module, $controller, $recipients, $smtpConfig, $fromEmail, $fromName, $formData, $data, $emailmessageDb, $documentid, $campaignid, $items, $inquiry);
				}
			}
		} else {
			$flashMessengerHelper = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
			$flashMessengerHelper->addMessage('MESSAGES_FORM_INVALID');
		}
	}

	private function resolveEmailPurpose(string $origin, array $data, int $documentId, int $campaignId, bool $resend, bool $quoteVerified): string
	{
		if ($origin === 'shops') return 'transaction';
		$module = $data['module'] ?? 'contacts';
		$controller = $data['controller'] ?? 'contact';
		if (!is_string($module) || !is_string($controller)) throw new InvalidArgumentException('Invalid email context');
		$user = Zend_Registry::get('User');
		if (empty($user['id']) || empty($user['clientid'])) throw new RuntimeException('Email sender context is missing');
		$permission = new DEEC_Permission($user);
		if ($campaignId > 0 || $module === 'campaigns') {
			$campaign = (new Campaigns_Model_DbTable_Campaign())->setClientId((int)$user['clientid'])->getById($campaignId);
			if (!$campaign || !$permission->getObjectContext($campaignId, 'campaigns', 'campaign', 'send')) throw new RuntimeException('Campaign email context is unavailable');
			return 'marketing';
		}
		if (DEEC_Permission::isDocument($module, $controller)) {
			if (!$quoteVerified && !$permission->getObjectContext($documentId, $module, $controller, 'send')) throw new RuntimeException('Document email context is unavailable');
			return 'transaction';
		}
		if ($resend && ($data['purpose'] ?? null) === 'transaction' && $module === 'shops') return 'transaction';
		// Free-form messages and historical ambiguous contexts always receive marketing protection.
		return 'marketing';
	}

	private function getQuoteRecipient(array &$data, int $documentId, bool $resend, int $campaignId): ?array
	{
		$module = $data['module'] ?? 'contacts';
		$controller = $data['controller'] ?? 'contact';
		if(!is_string($module) || !is_string($controller)) throw new InvalidArgumentException('Invalid email context');
		$module = strtolower(trim($module));
		$controller = strtolower(trim($controller));
		if(!preg_match('/^[a-z][a-z0-9-]*$/D', $module) || !preg_match('/^[a-z][a-z0-9-]*$/D', $controller)) throw new InvalidArgumentException('Invalid email context');
		if($module !== 'sales' || $controller !== 'quote') return null;

		$data['module'] = $module;
		$data['controller'] = $controller;
		$user = Zend_Registry::get('User');
		if(empty($user['id']) || empty($user['clientid'])) throw new RuntimeException('Quote email client context is missing');
		$permission = new DEEC_Permission($user);
		if(!$permission->hasActionPermission('sales', 'quote', 'view') || !$permission->hasActionPermission('sales', 'quote', 'send')) throw new RuntimeException('Quote email permission denied');
		if($documentId <= 0 || $campaignId !== 0) throw new InvalidArgumentException('Invalid quote email context');

		$quoteDb = new Sales_Model_DbTable_Quote();
		$quoteDb->setClientId((int)$user['clientid']);
		$quote = $quoteDb->getById($documentId);
		if(!$quote || empty($quote['contactid'])) throw new RuntimeException('Quote is not available');

		$contactDb = new Contacts_Model_DbTable_Contact();
		$contact = $contactDb->getContactWithID((int)$quote['contactid']);
		if(!$contact) throw new RuntimeException('Quote contact is not available');

		$recipient = $data['recipient'] ?? null;
		$recipientId = $resend ? null : filter_var($recipient, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if(($resend && !is_string($recipient)) || (!$resend && !$recipientId)) throw new InvalidArgumentException('Invalid quote email recipient');

		$emailDb = new Contacts_Model_DbTable_Email();
		$emailDb->setClientId((int)$contact['clientid']);
		foreach($emailDb->getContactRecipients((int)$contact['id']) as $email) {
			$matches = $resend ? strcasecmp(trim((string)$email['email']), trim($recipient)) === 0 : (int)$email['id'] === $recipientId;
			if(!$matches) continue;
			return [
				'email' => (string)$email['email'],
				'contactid' => (int)$email['contactid'],
				'salutation' => (string)($email['salutation'] ?? ''),
				'title' => (string)($email['title'] ?? ''),
				'firstname' => (string)($email['firstname'] ?? ''),
				'lastname' => (string)($email['lastname'] ?? ''),
				'position' => (string)($email['position'] ?? ''),
				'department' => (string)($email['department'] ?? ''),
			];
		}

		throw new RuntimeException('Email recipient does not belong to the quote contact');
	}

	private function sendEmails($module, $controller, $recipients, array $smtpConfig, $fromEmail, $fromName, $formData, $data, $emailmessageDb, $documentid, $campaignid, $items, ?array $inquiry = null)
	{
		$result = ['ok' => true, 'sent' => 0, 'failed' => 0];
		if($module === 'shops') {
			$result['customerAccepted'] = null;
			$result['internalAccepted'] = null;
		}

		foreach($recipients as $recipientIndex => $recipient) {
			$to = [$recipient['email']];

			if(isset($data['replyto']) && $data['replyto']) $data['replyto'] = str_replace(' ', '', $data['replyto']);
			if(isset($data['cc']) && $data['cc']) $data['cc'] = trim($data['cc']);
			if(isset($data['bcc']) && $data['bcc']) $data['bcc'] = trim($data['bcc']);
			$cc = $module !== 'shops' || $recipientIndex === 0 ? ($data['cc'] ?? '') : '';
			$bcc = $module !== 'shops' || $recipientIndex === 0 ? ($data['bcc'] ?? '') : '';

			$attachmentsSent = array();
			$attachmentSources = array();
			if($module == 'contacts') {
				//Get email attachments
				$emailattachmentDb = new Contacts_Model_DbTable_Emailattachment();
				if($campaignid) $attachmentsObject = $emailattachmentDb->getEmailattachments($campaignid, $data['module'], $data['controller']);
				elseif($data['module'] == 'contacts') $attachmentsObject = $emailattachmentDb->getEmailattachments($recipient['contactid'], $data['module'], $data['controller']);
				else $attachmentsObject = $emailattachmentDb->getEmailattachments($documentid, $data['module'], $data['controller']);
				$attachmentsAvailable = array();
				foreach($attachmentsObject as $attachment) $attachmentsAvailable[$attachment['id']] = $attachment;

				if(isset($data['files'])) {
					if(!is_array($data['files'])) throw new InvalidArgumentException('Invalid email attachments');
					foreach($data['files'] as $file) {
						if (is_string($file) && preg_match('/^correction:([1-9][0-9]*)$/D', $file, $match)) {
							if (($data['module'] ?? '') !== 'sales' || ($data['controller'] ?? '') !== 'invoice' || !is_string($data['correction_csrf_token'] ?? null)) throw new RuntimeException('Invoice correction context is invalid');
							$source = (new Sales_Service_InvoiceCorrectionService())->attachment((int)$documentid, (int)$match[1], $data['correction_csrf_token']);
							$attachmentSources[] = $source; $attachmentsSent[] = $source['filename']; continue;
						}
						if(is_string($file) && preg_match('/^archive:([1-9][0-9]*)$/D', $file, $match)) {
							$archive = (new Application_Model_DbTable_Documentarchive())->getArchive((int)$match[1]);
							if(!$archive || (int)$archive['documentid'] !== (int)$documentid || $archive['module'] !== $data['module'] || $archive['controller'] !== $data['controller']) throw new RuntimeException('Document original is not available');
							$attachmentSources[] = ['path' => BASE_PATH . '/' . $archive['path'], 'filename' => $archive['filename'], 'documentarchiveid' => (int)$archive['id']];
							$attachmentsSent[] = $archive['filename'];
							continue;
						}
						$id = filter_var($file, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
						if(!$id || !isset($attachmentsAvailable[$id])) throw new RuntimeException('Email attachment is not available');
						$attachmentSources[] = ['path' => DEEC_Emailattachment::getPath($attachmentsAvailable[$id]), 'filename' => $attachmentsAvailable[$id]['filename'], 'emailattachmentid' => (int)$id];
						$attachmentsSent[] = $attachmentsAvailable[$id]['filename'];
					}
				}
			}

			$feedback = $this->prepareFeedback($module, $controller, $data, (int)$documentid);

			if($feedback['service']) {
				$data['body'] = $feedback['body'];
			}

			// Get email body and subject
			list($body, $subject) = $this->getEmailBody($module, $controller, $formData, $data, $items, $inquiry);

			// personalize for this recipient
			$body = $this->personalizeBody($body, $recipient);

			//Save email message to the db
			$trackedOrder = $module === 'shops' && $controller === 'checkout' && $documentid > 0;
			$messageModule = $module === 'shops' ? 'shops' : ($data['module'] ?? $module);
			$messageController = $module === 'shops' ? ($trackedOrder ? 'order' : $controller) : ($data['controller'] ?? $controller);
			if (!$trackedOrder && $messageModule === 'shops' && $messageController === 'order') throw new RuntimeException('Invalid shop order notification context');
			$emailmessage = DEEC_Email::prepareMessageData([
				'contactid' => $recipient['contactid'],
				'documentid' => $documentid,
				'campaignid' => $campaignid,
				'purpose' => $data['purpose'],
				'senderclientid' => (int)Zend_Registry::get($module === 'shops' ? 'Shop' : 'User')['clientid'],
				'feedbackid' => !empty($feedback['request']['id']) ? (int)$feedback['request']['id'] : null,
				'module' => $messageModule,
				'controller' => $messageController,
				'sender' => $fromEmail,
				'recipient' => $recipient['email'],
				'cc' => $cc,
				'bcc' => $bcc,
				'replyto' => $data['replyto'] ?? '',
				'subject' => $subject ? $subject : 'Anfrageformular',
				'body' => $body,
				'attachments' => $attachmentsSent,
			]);

			if ($trackedOrder) $emailmessage['deliverystatus'] = 'pending';
			$messageid = $emailmessageDb->addEmailmessage($emailmessage);

			if(!empty($formData['__attach_paths']) && is_array($formData['__attach_paths'])) {
				foreach($formData['__attach_paths'] as $path) {
					$attachmentSources[] = ['path' => $path, 'filename' => basename($path)];
				}
			}

			$embeddedImages = [];
			if($module === 'shops') {
				$shop = Zend_Registry::get('Shop');
				$clientid = $shop['clientid'];
				$dir1 = substr($clientid, 0, 1);
				$dir2 = strlen($clientid) > 1 ? substr($clientid, 1, 1) : '0';
				$embeddedImages[] = [
					'path' => BASE_PATH.'/media/'.$dir1.'/'.$dir2.'/'.$clientid.'/header/'.$shop['logo'],
					'cid' => 'logo_cid',
				];
			}

			try {
				$attachmentPaths = [];
				if($emailmessageDb instanceof Contacts_Model_DbTable_Emailmessage) {
					$copyDb = new Contacts_Model_DbTable_Emailmessageattachment();
					foreach($attachmentSources as $index => $source) {
						$copy = $copyDb->storeCopy((int)$messageid, $source, $index + 1);
						$attachmentPaths[] = ['path' => $copyDb->getPath($copy), 'name' => $copy['filename']];
					}
				} else {
					foreach($attachmentSources as $source) $attachmentPaths[] = ['path' => $source['path'], 'name' => $source['filename']];
				}
				if($module === 'shops' && !DEEC_Filter::isValidEmail($recipient['email'])) {
					throw new RuntimeException('Invalid shop email recipient');
				}

				$sendResult = DEEC_Email::sendMessage($smtpConfig, [
					'fromEmail' => $emailmessage['sender'],
					'fromName' => $fromName,
					'to' => $to,
					'cc' => $emailmessage['cc'],
					'bcc' => $emailmessage['bcc'],
					'replyTo' => $emailmessage['replyto'],
					'subject' => $emailmessage['subject'],
					'body' => $emailmessage['body'],
					'altBody' => self::plainText($emailmessage['body']),
					'attachments' => $attachmentPaths,
					'embeddedImages' => $embeddedImages,
					'emailmessageId' => $messageid,
					'xMailer' => '',
				], ['connection' => $emailmessageDb->getAdapter(), 'clientid' => $emailmessageDb->getClientId()]);
			} catch(Throwable $e) {
				$sendResult = ['sent' => false, 'error' => $e->getMessage()];
			}

			$accepted = !empty($sendResult['sent']);
			if($module === 'shops') {
				foreach($recipient['roles'] as $role) $result[$role.'Accepted'] = $accepted;
			}

			if(!$accepted) {
				$result['ok'] = false;
				if (empty($sendResult['blocked'])) $result['failed']++;
				$error = trim((string)($sendResult['error'] ?? ''));
				if (empty($sendResult['blocked'])) error_log('Email transport did not confirm SMTP acceptance (message #' . (int)$messageid . '): ' . $error);
				$error = $error !== '' ? $error : 'Email transport did not confirm SMTP acceptance';
				if (!empty($sendResult['blocked'])) {
					$result['blocked'] = true;
					$result['blockreason'] = DEEC_Emailsuppression::blockedMessageKey($error);
					$emailmessageDb->updateEmailmessage($messageid, ['response' => 'blocked', 'deliverystatus' => 'blocked', 'deliveryresponse' => $error]);
				} elseif($emailmessageDb instanceof Contacts_Model_DbTable_Emailmessage) $emailmessageDb->markFailed((int)$messageid, $error);
				else $emailmessageDb->updateEmailmessage($messageid, array_merge(['response' => $error], $trackedOrder ? ['deliverystatus' => 'failed'] : []));

				if($feedback['service'] && $feedback['request'] && $feedback['created']) {
					$feedback['service']->deleteRequest($feedback['request']);
				}

				if($module !== 'shops' && !$this->getRequest()->isXmlHttpRequest()) {
					try {
						$flashMessenger = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
						if (!empty($sendResult['blocked'])) $flashMessenger->addMessage($result['blockreason']);
						else $flashMessenger->addMessage('MESSAGES_EMAIL_SENT_ERROR');
					} catch(Exception $e) {
						error_log('Email failure message could not be stored: ' . $e->getMessage());
					}
				}
			} else {
				$result['sent']++;
				if($emailmessageDb instanceof Contacts_Model_DbTable_Emailmessage) $emailmessageDb->markAccepted((int)$messageid);
				else $emailmessageDb->updateEmailmessage($messageid, array_merge(['response' => 'sent'], $trackedOrder ? ['deliverystatus' => 'accepted'] : []));

				if($feedback['service'] && $feedback['request']) {
					try {
						$feedback['service']->attachEmailMessage($feedback['request'], (int)$messageid);
					} catch(Exception $e) {
						error_log('Email feedback could not be linked after SMTP acceptance: ' . $e->getMessage());
					}
				}

				if($module !== 'shops' && !$this->getRequest()->isXmlHttpRequest()) {
					try {
						Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger')->addMessage('MESSAGES_EMAIL_SENT_SUCCESS');
					} catch(Exception $e) {
						error_log('Email success message could not be stored after SMTP acceptance: ' . $e->getMessage());
					}
				}
			}
		}

		if ($result['sent'] === 0) $result['ok'] = false;

		return $result;
	}

	private function prepareFeedback($module, $controller, array $data, int $documentid): array
	{
		$result = [
			'service' => null,
			'request' => null,
			'body' => (string)($data['body'] ?? ''),
		];

		$documentModule = (string)($data['module'] ?? $module);
		$documentController = (string)($data['controller'] ?? $controller);

		if($module === 'shops' || $documentModule !== 'sales' || $documentController !== 'quote' || $documentid <= 0) return $result;

		$service = new DEEC_Feedback();
		$result['service'] = $service;

		try {
			$user = Zend_Registry::get('User');

			$quoteDb = new Sales_Model_DbTable_Quote();
			$quoteDb->setClientId((int)$user['clientid']);

			$quote = $quoteDb->getById($documentid);
			if(!$quote) return $result;

			$result['locale'] = (string)($quote['language'] ?? '');

			$prepared = $service->prepareRequest(
				'sales',
				'quote',
				$documentid,
				(int)$quote['clientid'],
				DEEC_Feedback::TYPE_QUOTE,
				[
					'contactid' => (int)($quote['contactid'] ?? 0),
				],
				!empty($data['feedback'])
			);

			$request = $prepared['request'];

			if(!$request) {
				$result['body'] = $service->removeEmailBlock($result['body']);
				return $result;
			}

			$block = $service->buildEmailBlock(
				$request,
				$this->getPublicBaseUrl(),
				$result['locale']
			);

			$result['body'] = $service->replaceEmailBlock($result['body'], $block);
			$result['request'] = $request;
			$result['created'] = !empty($prepared['created']);
		} catch(Exception $e) {
			error_log('Quote feedback could not be created: ' . $e->getMessage());
		}

		return $result;
	}

	private function getPublicBaseUrl(): string
	{
		$request = $this->getRequest();
		$basePath = rtrim((string)Zend_Controller_Front::getInstance()->getBaseUrl(), '/');

		return rtrim($request->getScheme() . '://' . $request->getHttpHost() . $basePath, '/');
	}

	public function getEmailConfig($module): array
	{
		if($module === 'shops') {
			$shop = Zend_Registry::get('Shop');
			$smtpConfig = $this->getDirectSmtpConfig('shop', $shop, 'Shop');
			$fromEmail = DEEC_Filter::email((string)($shop['emailsender'] ?? ''));
			if(!DEEC_Filter::isValidEmail($fromEmail)) throw new RuntimeException('Shop sender email is missing or invalid');

			return [$smtpConfig, $fromEmail, (string)($shop['title'] ?? '')];
		}

		// The session copy of the user holds no password; the stored one is read for this send only.
		$user = (new Users_Model_DbTable_User())->getActiveUserById((int)(Zend_Registry::get('User')['id'] ?? 0));
		if(!$user) throw new RuntimeException('User is not available');
		$smtpConfig = $this->getDirectSmtpConfig('user', $user, 'User');
		$fromEmail = DEEC_Filter::email((string)($user['smtpuser'] ?? ''));
		if(!DEEC_Filter::isValidEmail($fromEmail)) throw new RuntimeException('User SMTP username must be a valid sender email address');

		return [$smtpConfig, $fromEmail, (string)($user['emailsender'] ?? '')];
	}

	// Users and shops send over port 465 with TLS; the password is only released for the endpoint it is bound to.
	private function getDirectSmtpConfig(string $source, array $row, string $context): array
	{
		$host = trim((string)($row['smtphost'] ?? ''));
		$username = trim((string)($row['smtpuser'] ?? ''));

		if($host === '') throw new RuntimeException($context.' SMTP host is missing');
		if(strlen($host) > 255 || preg_match('/[\x00-\x20\x7f]/', $host)) throw new RuntimeException($context.' SMTP host is invalid');
		if($username === '') throw new RuntimeException($context.' SMTP username is missing');

		try {
			return DEEC_Mail_Smtp::config($source, $row);
		} catch(DomainException $e) {
			throw new RuntimeException($e->getMessage());
		} catch(RuntimeException $e) {
			throw new RuntimeException('MESSAGES_SMTP_PASSWORD_UNAVAILABLE');
		}
	}

	private function getEmailBody($module, $controller, $formData, $data, $items, ?array $inquiry = null)
	{
		if ($module == 'shops') {
			$template = Shops_Service_EmailTemplates::forSending($controller);

			$body = $template['body'];
			$shop = Zend_Registry::get('Shop');

			$viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer');
			$locale = DEEC_Translate::normalizeLocale((string)($shop['language'] ?? ''), '');
			$translator = null;
			if ($locale !== '') { $translator = new DEEC_Translate($locale); $translator->loadModule('shops'); }
			$translate = static function (string $key, array $args = []) use ($translator, $viewRenderer): string {
				return $translator ? $translator->t($key, $args) : $viewRenderer->view->translate($key, $args);
			};

			// Stored inquiries are summarized from their persisted, validated record instead of raw form input.
			$inquirySummary = $inquiry !== null ? (new Shops_Service_InquirySummary($locale ?: 'de_DE', $translate))->build($inquiry['config'], $inquiry['data'], $inquiry['row']) : null;
			if (($inquirySummary['subject'] ?? null) !== null) $data['subject'] = $inquirySummary['subject'];
			$name = trim((string)($inquirySummary['name'] ?? $data['name'] ?? ''));
			$hello = static fn(string $name): string => $name === '' ? htmlspecialchars($translate('MESSAGES_HELLO')) : sprintf($translate('MESSAGES_HELLO_NAME'), htmlspecialchars($name));

			// Replace dynamic placeholders with values
			$dynamicPlaceholders = [
				'#HELLO_NAME#' => $hello($name),
				'#SHOP_TITLE#' => htmlspecialchars($shop['title']),
				'#SHOP_URL#' => htmlspecialchars($shop['url']),
				'#SHOP_EMAIL#' => htmlspecialchars($shop['emailsender']),
				'#MESSAGES_SUBJECT#' => htmlspecialchars($data['subject']),
				'#MESSAGES_MESSAGE#' => nl2br(htmlspecialchars($data['message'])),
				'#MESSAGES_BEST_REGARDS#' => htmlspecialchars($shop['emailsender']) . '<br>' . htmlspecialchars($shop['title']),
				'#MESSAGES_ALL_RIGHTS_RESERVED#' => date('Y') . ' ' . htmlspecialchars($shop['title'])
			];

			if ($controller == 'checkout') {
				if($formData['differentshippingaddress'] == 0) {
					$formData['shippingcompany'] = $formData['billingcompany'];
					$formData['shippingdepartment'] = $formData['billingdepartment'];
					$formData['shippingname'] = $formData['billingname'];
					$formData['shippingstreet'] = $formData['billingstreet'];
					$formData['shippingcity'] = $formData['billingcity'];
					$formData['shippingpostcode'] = $formData['billingpostcode'];
					$formData['shippingcountry'] = $formData['billingcountry'];
					$formData['shippingphone'] = $formData['billingphone'];
				}

				// Tabelle der Bestellartikel erstellen
				$orderItemsHtml = '';
				if($items) {
					foreach($items as $item) {
						$orderItemsHtml .= '
						<tr>
							<td>' . htmlspecialchars($item['title']) . '<br>' . htmlspecialchars($item['sku']) . '</td>
							<td>' . htmlspecialchars($item['quantity']) . '</td>
							<td>' . number_format($item['price'], 2, ',', '.') . ' €</td>
							<td>' . number_format($item['price'] * $item['quantity'], 2, ',', '.') . ' €</td>
						</tr>';
					}
				}

				// Replace dynamic placeholders with values
				$dynamicPlaceholders = [
					'#HELLO_NAME#' => $hello(trim((string)$formData['billingname'])),
					'#SHOP_TITLE#' => htmlspecialchars($shop['title']),
					'#SHOP_URL#' => htmlspecialchars($shop['url']),
					'#SHOP_EMAIL#' => htmlspecialchars($shop['emailsender']),
					'#MESSAGES_SUBJECT#' => htmlspecialchars($formData['subject']),
					'#MESSAGES_MESSAGE#' => nl2br(htmlspecialchars($formData['message'])),
					'#MESSAGES_BEST_REGARDS#' => htmlspecialchars($shop['emailsender']) . '<br>' . htmlspecialchars($shop['title']),
					'#MESSAGES_ALL_RIGHTS_RESERVED#' => date('Y') . ' ' . htmlspecialchars($shop['title']),
					'#ORDER_NUMBER#' => htmlspecialchars($data['orderid']),
					'#ORDER_DATE#' => htmlspecialchars($data['orderdate']),
					'#PAYMENT_METHOD#' => htmlspecialchars((Shops_Service_OrderSnapshot::decode($data['__shop_order']['snapshot'] ?? null)['payment']['selected']['title'] ?? null) ?: $translate('SHOPS_CHECKOUT_NO_PAYMENT')),
					'#BILLING_COMPANY#' => htmlspecialchars($formData['billingcompany']),
					'#BILLING_DEPARTMENT#' => htmlspecialchars($formData['billingdepartment']),
					'#BILLING_NAME#' => htmlspecialchars($formData['billingname']),
					'#BILLING_ADDRESS#' => htmlspecialchars($formData['billingstreet']),
					'#BILLING_CITY#' => htmlspecialchars($formData['billingcity']),
					'#BILLING_POSTCODE#' => htmlspecialchars($formData['billingpostcode']),
					'#BILLING_COUNTRY#' => htmlspecialchars($formData['billingcountry']),
					'#BILLING_PHONE#' => htmlspecialchars($formData['billingphone']),
					'#SHIPPING_COMPANY#' => htmlspecialchars($formData['shippingcompany']),
					'#SHIPPING_DEPARTMENT#' => htmlspecialchars($formData['shippingdepartment']),
					'#SHIPPING_NAME#' => htmlspecialchars($formData['shippingname']),
					'#SHIPPING_ADDRESS#' => htmlspecialchars($formData['shippingstreet']),
					'#SHIPPING_CITY#' => htmlspecialchars($formData['shippingcity']),
					'#SHIPPING_POSTCODE#' => htmlspecialchars($formData['shippingpostcode']),
					'#SHIPPING_COUNTRY#' => htmlspecialchars($formData['shippingcountry']),
					'#SHIPPING_PHONE#' => htmlspecialchars($formData['shippingphone'])
				];
			}

			//print_r($formData);

			// Strip internal/technical fields before rendering
			$internalKeys = [
				'csrf', 'csrf_token', '_csrf', 'g-recaptcha-response',
				'step', 'next', 'back', 'submit', 'controller', 'module', 'action',
				'subject', 'message', 'inquiry_token', 'fax_number', 'privacy', 'purpose',
				'checkout_token', 'cart_revision', 'review_token', 'checkout_stage', 'status_only', 'checkout_edit'
			];
			if ($controller === 'checkout') $internalKeys = array_merge($internalKeys, ['paymentmethod', 'iban', 'payee', 'paymentreference', 'payment_status', 'due_days']);
			$internalPrefixes = ['_', '__']; // e.g. __meta, _internal

			$cleanData = [];
			foreach ($formData as $k => $v) {
				// skip explicit internal keys
				if (in_array($k, $internalKeys, true)) continue;
				// skip keys starting with internal prefixes
				foreach ($internalPrefixes as $pref) {
					if (strpos($k, $pref) === 0) { continue 2; }
				}
				$cleanData[$k] = $v;
			}

			// build details table from $cleanData
			$userDetailsHtml = '<table style="width: 100%; border-collapse: collapse;">';
			foreach ($cleanData as $key => $value) {
				// Escape key and value
				$label = ucfirst(str_replace('_', ' ', htmlspecialchars($key)));
				$content = nl2br(htmlspecialchars($value));

				$userDetailsHtml .= "<tr>
					<td style=\"padding: 5px; font-weight: bold; border-bottom: 1px solid #ddd;\">{$label}</td>
					<td style=\"padding: 5px; border-bottom: 1px solid #ddd;\">{$content}</td>
				</tr>";
			}
			$userDetailsHtml .= '</table>';

			$dynamicPlaceholders['#USER_DETAILS#'] = $inquirySummary !== null ? Shops_Service_InquirySummary::html($inquirySummary) : $userDetailsHtml;
			[$body, $orderItems] = Shops_Service_EmailTemplates::blocks((string)$body, $controller == 'checkout' ? $orderItemsHtml : '', $translate);
			if ($controller == 'checkout') $dynamicPlaceholders['#ORDER_ITEMS#'] = $orderItems;

			// The template text is translated first and its placeholders are filled in one pass, so entered values are never read as markers.
			$body = preg_replace_callback('/t#t(.*?)t#t/', static fn($matches) => $translate($matches[1]), (string)$body);
			$body = strtr($body, $dynamicPlaceholders);

			$subject = preg_replace_callback('/t#t(.*?)t#t/', static fn($matches) => $translate($matches[1]), (string)$template['subject']);
			// A selection summary names product, model and demand; templates may place it with #MESSAGES_SUBJECT#.
			if (($inquirySummary['subject'] ?? null) !== null) $subject = str_contains($subject, '#MESSAGES_SUBJECT#') ? str_replace('#MESSAGES_SUBJECT#', $inquirySummary['subject'], $subject) : $inquirySummary['subject'];
			else $subject = str_replace('#MESSAGES_SUBJECT#', (string)($data['subject'] ?? ''), $subject);
			if ($controller === 'checkout' && isset($data['__shop_order'])) {
				$order = $data['__shop_order'];
				$freight = Shops_Service_OrderSnapshot::decode($order['snapshot'])['freight'] ?? null;
				$currency = new Zend_Currency($order['currency'], $locale ?: 'en_US');
				$summary = '<dl>';
				$rows = [];
				if ($freight) $rows = ['SHOPS_SHIPPING_GOODS' => $freight['goods_net'], 'SHOPS_SHIPPING_METHOD' => $freight['label'], 'SHOPS_SHIPPING_NET' => $freight['net']];
				$rows += ['SHOPS_ORDER_NET' => $order['total'], 'SHOPS_ORDER_TAX' => $order['taxes'], 'SHOPS_ORDER_GROSS' => $order['grosstotal']];
				foreach ($rows as $key => $value) {
					$content = $key === 'SHOPS_SHIPPING_METHOD' ? $value : ($value === null ? $translate('SHOPS_CHECKOUT_TAX_UNKNOWN') : $currency->toCurrency($value));
					$summary .= '<dt>' . htmlspecialchars($translate($key)) . '</dt><dd>' . htmlspecialchars((string)$content) . '</dd>';
				}
				$tax = Shops_Service_OrderSnapshot::decode($order['snapshot'])['tax'] ?? null;
				if (($tax['status'] ?? '') === 'calculated') foreach ($tax['groups'] as $group) {
					$label = $translate('SHOPS_ORDER_TAX') . ' ' . Zend_Locale_Format::toNumber($group['taxrate'], ['locale' => $locale ?: 'en_US']) . ' %';
					$summary .= '<dt>' . htmlspecialchars($label) . '</dt><dd>' . htmlspecialchars($currency->toCurrency($group['taxes'])) . '</dd>';
				}
				$summary .= '</dl>';
				$payment = Shops_Service_OrderSnapshot::decode($order['snapshot'])['payment'] ?? null;
				if ($payment) {
					$summary .= '<p>' . htmlspecialchars($translate('SHOPS_PAYMENT_METHOD')) . ': ' . htmlspecialchars(($payment['status'] ?? '') === 'ready' ? $payment['selected']['title'] : $translate('SHOPS_PAYMENT_LEGACY')) . '</p>';
					if (($payment['status'] ?? '') === 'ready') {
						$summary .= '<p>' . nl2br(htmlspecialchars($payment['selected']['instructions'])) . '</p>';
						if ($payment['selected']['kind'] === 'prepayment') foreach (['payee', 'iban', 'paymentreference'] as $field) $summary .= '<p>' . htmlspecialchars($translate('SHOPS_PAYMENT_' . strtoupper($field))) . ': ' . htmlspecialchars($payment['selected'][$field]) . '</p>';
					}
					$summary .= '<p>' . htmlspecialchars($translate('SHOPS_PAYMENT_UNCONFIRMED')) . '</p>';
				}
				if (!$freight || !empty($freight['legacy'])) $summary .= '<p>' . htmlspecialchars($translate('SHOPS_CHECKOUT_SHIPPING_NOTICE')) . '</p>';
				$body = stripos($body, '</body>') === false ? $body . $summary : str_ireplace('</body>', $summary . '</body>', $body);
			}
			return [$body, $subject];
		} else {
			$body = $data['body'];
			$user = Zend_Registry::get('User');
			//Add email signature
			$body = str_replace('[SIGNATURE]', $user['emailsignature'], $body);
			/*if($campaignid) {
				$data['body'] = str_replace('[BODY]', $data['body'], $template);
			}*/

			$subject = $data['subject'];
			return [$body, $subject];
		}
	}

	// Readable text alternative of an HTML body: blocks and table rows become lines, cells "label: value".
	public static function plainText(string $html): string
	{
		$html = preg_replace(['~<(head|style|script)\b[^>]*>.*?</\1>~is', '~</t[dh]>\s*<t[dh]\b[^>]*>~i', '~<br\s*/?>~i', '~</(p|div|tr|table|li|h[1-6])>|<(h[1-6]|p|table|li)\b[^>]*>~i'], ['', ': ', "\n", "\n"], $html);
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$lines = array_map(static fn(string $line): string => trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $line)), explode("\n", str_replace("\r", '', $text)));
		return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
	}

	private function personalizeBody(string $body, array $recipient): string {
		if (strpos($body, '[SALUTATION]') !== false) {
			$salutation = DEEC_ContactpersonFormatter::formalSalutation($recipient);
			// The body is HTML: the name of the recipient is text.
			$body = str_replace('[SALUTATION]', htmlspecialchars($salutation, ENT_QUOTES, 'UTF-8'), $body);
		}

		return $body;
	}
}
