<?php

// Capture of a new contact or contact person from incoming communication (shop inquiries, email messages): regular contact
// numbering, roles, address, phone and email entries, whose suppression state the email table applies. Runs inside the
// caller's transaction on the application connection, so the creation commits or rolls back with the caller's change.
class Contacts_Service_ContactCapture
{
	private int $clientId;

	public function __construct(int $clientId)
	{
		if ($clientId <= 0) throw new RuntimeException('Contact client context is missing.');
		$this->clientId = $clientId;
	}

	/** Locks the contact counter of the tenant until the transaction ends; creations in this tenant then run one at a time. */
	public function lock(): int
	{
		return (int)(new Application_Model_DbTable_Increment())->setClientId($this->clientId)->getIncrement('contactid', true);
	}

	/** Creates a contact with the next free contact number; returns its internal ID. */
	public function contact(array $data, array $roles = ['prospect']): int
	{
		$contactDb = (new Contacts_Model_DbTable_Contact())->setClientId($this->clientId);
		$incrementDb = (new Application_Model_DbTable_Increment())->setClientId($this->clientId);
		$contactNumber = $this->lock();
		while ($contactDb->fetchRow($contactDb->select()->where('contactid = ?', $contactNumber)->where('clientid = ?', $this->clientId)->where('deleted = ?', 0))) $contactNumber++;
		$contactId = $contactDb->create(['contactid' => $contactNumber, 'catid' => 0, 'name1' => trim((string)$data['name1']), 'name2' => trim((string)($data['name2'] ?? ''))]);
		$incrementDb->setIncrement($contactNumber, 'contactid');
		(new Contacts_Model_DbTable_Contactrole())->setClientId($this->clientId)->syncForContact($contactId, $roles);

		if ($this->hasAny($data, ['street', 'postcode', 'city'])) {
			(new Contacts_Model_DbTable_Address())->setClientId($this->clientId)->createForParent($contactId, 'contacts', 'contact', [
				'type' => 'billing',
				'street' => trim((string)($data['street'] ?? '')),
				'postcode' => trim((string)($data['postcode'] ?? '')),
				'city' => trim((string)($data['city'] ?? '')),
				'country' => trim((string)($data['country'] ?? '')),
			]);
		}
		if (trim((string)($data['phone'] ?? '')) !== '') {
			(new Contacts_Model_DbTable_Phone())->setClientId($this->clientId)->createForParent($contactId, 'contacts', 'contact', ['type' => 'phone', 'phone' => trim((string)$data['phone'])]);
		}
		// A named person receives the email address; otherwise the contact itself.
		if ($this->hasAny($data, ['firstname', 'lastname'])) $this->person($contactId, $data);
		else $this->email($contactId, 'contact', (string)($data['email'] ?? ''));
		return $contactId;
	}

	/** Adds a contact person, with the email address, to an existing contact; returns its internal ID. */
	public function person(int $contactId, array $data): int
	{
		$personId = (new Contacts_Model_DbTable_Contactperson())->setClientId($this->clientId)->createForParent($contactId, 'contacts', 'contact', [
			'firstname' => trim((string)($data['firstname'] ?? '')),
			'lastname' => trim((string)($data['lastname'] ?? '')) ?: trim((string)($data['name1'] ?? '')),
		]);
		$this->email($personId, 'contactperson', (string)($data['email'] ?? ''));
		return $personId;
	}

	private function email(int $parentId, string $controller, string $email): void
	{
		if (trim($email) === '') return;
		(new Contacts_Model_DbTable_Email())->setClientId($this->clientId)->createForParent($parentId, 'contacts', $controller, [
			'email' => trim($email),
			'password' => password_hash(bin2hex(random_bytes(10)), PASSWORD_DEFAULT),
		]);
	}

	private function hasAny(array $data, array $keys): bool
	{
		foreach ($keys as $key) if (trim((string)($data[$key] ?? '')) !== '') return true;
		return false;
	}
}
