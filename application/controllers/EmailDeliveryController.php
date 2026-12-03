<?php

class EmailDeliveryController extends Zend_Controller_Action
{
	public function init()
	{
		$this->_helper->layout->disableLayout();
		$this->_helper->viewRenderer->setNoRender();
	}

	public function indexAction()
	{
		if(!$this->getRequest()->isPost()) {
			$this->getResponse()->setHttpResponseCode(405);
			return;
		}

		$payload = json_decode((string)file_get_contents('php://input'), true);

		if(!is_array($payload) || empty($payload['TopicArn'])) {
			$this->getResponse()->setHttpResponseCode(400);
			return;
		}

		$configDb = new Application_Model_DbTable_Config();
		$config = $configDb->getBySesFeedbackTopicArn((string)$payload['TopicArn']);

		if(!$config) {
			$this->getResponse()->setHttpResponseCode(403);
			return;
		}

		$sns = new DEEC_Sns();

		if(!$sns->verify($payload, (string)$config['sesfeedbacktopicarn'])) {
			$this->getResponse()->setHttpResponseCode(403);
			return;
		}

		if(($payload['Type'] ?? '') === 'SubscriptionConfirmation') {
			if(!$sns->confirm($payload, (string)$config['sesfeedbacktopicarn'])) {
				$this->getResponse()->setHttpResponseCode(500);
			}

			return;
		}

		if(($payload['Type'] ?? '') !== 'Notification') return;

		$event = json_decode((string)($payload['Message'] ?? ''), true);

		if(!is_array($event)) {
			$this->getResponse()->setHttpResponseCode(400);
			return;
		}

		$this->processEvent($event, $config);
	}

	private function processEvent(array $event, array $config): void
	{
		$type = (string)($event['notificationType'] ?? $event['eventType'] ?? '');
		$providerMessageId = trim((string)($event['mail']['messageId'] ?? ''));
		$emailmessageId = $this->getEmailmessageId($event);

		if($providerMessageId === '' || $type === '' || !$emailmessageId) return;

		$emailmessageDb = new Contacts_Model_DbTable_Emailmessage();
		$emailmessageDb->setClientId((int)$config['clientid']);
		$message = $emailmessageDb->getById($emailmessageId);

		if(!$message) return;

		$isCampaign = $message['module'] === 'campaigns' && $message['controller'] === 'campaign';

		$envelope = [];
		foreach (['recipient', 'cc', 'bcc'] as $field) {
			foreach (explode(',', (string)($message[$field] ?? '')) as $address) {
				if (trim($address) === '') continue;
				try { $envelope[] = DEEC_Emailsuppression::normalize($address); }
				catch (InvalidArgumentException $exception) { return; }
			}
		}
		$envelope = array_values(array_unique($envelope));
		$recipients = $this->getRecipients($event, $type);
		if (!$recipients && $type === 'Complaint' && $isCampaign && count($envelope) === 1) $recipients = $envelope;
		$affected = array_values(array_intersect($envelope, $recipients));
		if (!$affected || (!empty($message['providermessageid']) && $message['providermessageid'] !== $providerMessageId)) return;
		$recipient = $affected[0];

		if($type === 'Delivery') {
			$emailmessageDb->updateDelivery((int)$message['id'], (int)$message['clientid'], [
				'providermessageid' => $providerMessageId,
				'deliverystatus' => 'delivered',
				'deliverydate' => $this->formatDate($event['delivery']['timestamp'] ?? null, $config),
				'deliveryresponse' => (string)($event['delivery']['smtpResponse'] ?? ''),
			]);

			return;
		}

		if($type === 'Bounce') {
			$bounce = $event['bounce'] ?? [];
			$response = $this->getBounceResponse($bounce, $recipient);

			$emailmessageDb->updateDelivery((int)$message['id'], (int)$message['clientid'], [
				'providermessageid' => $providerMessageId,
				'deliverystatus' => 'bounce',
				'deliverydate' => $this->formatDate($bounce['timestamp'] ?? null, $config),
				'deliveryresponse' => $response,
			]);

			if(($bounce['bounceType'] ?? '') === 'Permanent') {
				foreach ($affected as $address) $this->suppress($message, 'bounce', $address);
			}

			return;
		}

		if($type === 'Complaint') {
			$complaint = $event['complaint'] ?? [];

			$emailmessageDb->updateDelivery((int)$message['id'], (int)$message['clientid'], [
				'providermessageid' => $providerMessageId,
				'deliverystatus' => 'complaint',
				'deliverydate' => $this->formatDate($complaint['timestamp'] ?? null, $config),
				'deliveryresponse' => (string)($complaint['complaintFeedbackType'] ?? $complaint['complaintSubType'] ?? ''),
			]);

			foreach ($affected as $address) $this->suppress($message, 'complaint', $address);
		}
	}

	private function getEmailmessageId(array $event): int
	{
		foreach(($event['mail']['headers'] ?? []) as $header) {
			if(strcasecmp(trim((string)($header['name'] ?? '')), 'X-DEWAWI-Emailmessage-ID') !== 0) continue;
			return (int)($header['value'] ?? 0);
		}

		return 0;
	}

	private function getRecipients(array $event, string $type): array
	{
		$recipients = [];

		if($type === 'Delivery') {
			$recipients = $event['delivery']['recipients'] ?? [];
		} elseif($type === 'Bounce') {
			foreach(($event['bounce']['bouncedRecipients'] ?? []) as $recipient) {
				if(!empty($recipient['emailAddress'])) $recipients[] = $recipient['emailAddress'];
			}
		} elseif($type === 'Complaint') {
			foreach(($event['complaint']['complainedRecipients'] ?? []) as $recipient) {
				if(!empty($recipient['emailAddress'])) $recipients[] = $recipient['emailAddress'];
			}
		}

		$normalized = [];
		foreach ($recipients as $email) {
			try { $normalized[] = DEEC_Emailsuppression::normalize((string)$email); }
			catch (InvalidArgumentException $exception) { continue; }
		}
		return array_values(array_unique($normalized));
	}

	private function getBounceResponse(array $bounce, string $email): string
	{
		foreach(($bounce['bouncedRecipients'] ?? []) as $recipient) {
			try { $address = DEEC_Emailsuppression::normalize((string)($recipient['emailAddress'] ?? '')); }
			catch (InvalidArgumentException $exception) { continue; }
			if ($address !== $email) continue;

			return trim(implode(' ', array_filter([
				$bounce['bounceType'] ?? '',
				$bounce['bounceSubType'] ?? '',
				$recipient['status'] ?? '',
				$recipient['diagnosticCode'] ?? '',
			])));
		}

		return trim((string)($bounce['bounceType'] ?? ''));
	}

	private function suppress(array $message, string $reason, string $address): void
	{
		$emailDb = new Contacts_Model_DbTable_Email();
		$emailDb->setClientId((int)$message['clientid']);
		$emailDb->suppressByEmail($address, $reason);
	}

	private function formatDate($value, array $config): ?string
	{
		if(!$value) return null;

		try {
			$date = new DateTime((string)$value);
			$date->setTimezone(new DateTimeZone($config['timezone'] ?: 'Europe/Berlin'));
			return $date->format('Y-m-d H:i:s');
		} catch(Exception $e) {
			return null;
		}
	}
}
