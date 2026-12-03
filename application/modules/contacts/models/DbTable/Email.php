<?php

class Contacts_Model_DbTable_Email extends DEEC_Model_DbTable_Entity
{
	protected $_name = 'email';

	protected function prepareCreateData(array $data): array
	{
		return parent::prepareCreateData($this->normalizeEmailData($data));
	}

	protected function prepareUpdateData(array $data): array
	{
		return parent::prepareUpdateData($this->normalizeEmailData($data));
	}

	protected function normalizeEmailData(array $data): array
	{
		unset($data['suppressed'], $data['suppressionreason'], $data['suppresseddate']);
		if(!array_key_exists('email', $data)) return $data;

		$data['email'] = DEEC_Filter::email((string)$data['email']);

		if($data['email'] !== null && !DEEC_Filter::isValidEmail($data['email'])) {
			throw new InvalidArgumentException('Invalid email address');
		}

		return DEEC_Emailsuppression::compatibilityData($this->getAdapter(), $this->getClientId(), $data);
	}

	public function getEmail($id)
	{
		$id = (int)$id;
		$row = $this->fetchRow('id = ' . $id);
		if(!$row) return false;
		return $row->toArray();
	}

	public function getContactRecipients(int $contactId): array
	{
		$emails = $this->getByParentId($contactId, 'contacts', 'contact');

		foreach($emails as &$email) {
			$email['contactid'] = $contactId;
			$email['contactpersonid'] = null;
			$email['salutation'] = null;
			$email['title'] = null;
			$email['firstname'] = null;
			$email['lastname'] = null;
			$email['position'] = null;
			$email['department'] = null;
		}
		unset($email);

		$contactpersonDb = new Contacts_Model_DbTable_Contactperson();
		$contactpersonDb->setClientId($this->getClientId());

		foreach($contactpersonDb->getByParentId($contactId, 'contacts', 'contact') as $person) {
			foreach($this->getByParentId((int)$person['id'], 'contacts', 'contactperson') as $email) {
				$email['contactid'] = $contactId;
				$email['contactpersonid'] = (int)$person['id'];
				$email['salutation'] = $person['salutation'];
				$email['title'] = $person['title'];
				$email['firstname'] = $person['firstname'];
				$email['lastname'] = $person['lastname'];
				$email['position'] = $person['position'];
				$email['department'] = $person['department'];
				$emails[] = $email;
			}
		}

		return array_values(array_filter($emails, static function (array $email): bool {
			return (empty($email['suppressed']) || in_array($email['suppressionreason'] ?? '', ['manual', 'unsubscribe'], true))
				&& DEEC_Filter::isValidEmail((string)$email['email']);
		}));
	}

	public function suppressionStatus(string $email): ?array
	{
		$protection = new DEEC_Emailsuppression($this->getAdapter());
		$protection->ready();
		return $protection->status($this->getClientId(), $email);
	}

	public static function suppressionToken(): string
	{
		$session = new Zend_Session_Namespace('EmailSuppression');
		if (empty($session->csrf)) $session->csrf = bin2hex(random_bytes(32));
		return $session->csrf;
	}

	public function suppressByEmail(string $email, string $reason): int
	{
		(new DEEC_Emailsuppression($this->getAdapter()))->suppress($this->getClientId(), $email, $reason, $this->getUserId());
		return 1;
	}

	public function unsuppressByEmail(string $email, string $reason = '', string $token = ''): int
	{
		$user = Zend_Registry::get('User');
		$client = Zend_Registry::get('Client');
		$owner = (int)($client['modules']['contacts'] ?? $user['clientid'] ?? 0);
		if (!Zend_Auth::getInstance()->hasIdentity() || empty($user['id']) || $owner !== $this->getClientId()
			|| !(new DEEC_Permission($user))->hasActionPermission('contacts', 'contact', 'edit')
			|| $token === '' || !hash_equals(self::suppressionToken(), $token)) throw new RuntimeException('Email suppression release is not authorized');
		(new DEEC_Emailsuppression($this->getAdapter()))->release($this->getClientId(), $email, $reason, (int)$user['id']);
		return 1;
	}
}
