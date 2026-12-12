<?php

class Contacts_Model_DbTable_Inquiry extends DEEC_Model_DbTable_Entity
{
	public const STATUSES = [
		'new' => 'CONTACT_INQUIRIES_STATUS_NEW',
		'in_progress' => 'CONTACT_INQUIRIES_STATUS_IN_PROGRESS',
		'completed' => 'CONTACT_INQUIRIES_STATUS_COMPLETED',
	];

	protected $_name = 'shopinquirydata';
	protected ?string $orderingField = null;

	public function init()
	{
		parent::init();
		$this->setClientId($this->getShopClientId());
	}

	public function canDelete(array $row): bool
	{
		return $this->getDeleteBlockReason($row) === null;
	}

	public function getDeleteBlockReason(array $row): ?string
	{
		if (!in_array($row['status'] ?? null, ['new', 'in_progress'], true)) return 'MESSAGES_INQUIRY_DELETE_STATUS';
		if ((int)($row['quoteid'] ?? 0) > 0) return 'MESSAGES_INQUIRY_DELETE_QUOTE';
		if ((int)($row['id'] ?? 0) <= 0 || (int)($row['clientid'] ?? 0) !== $this->getClientId() || !array_key_exists('quoteid', $row)) return 'MESSAGES_INQUIRY_DELETE_UNVERIFIED';

		try {
			$reviews = new Contacts_Model_DbTable_Inquirytechnicalreview();
			if ($reviews->fetchRow($reviews->select()
				->where('clientid = ?', $this->getClientId())
				->where('inquiryid = ?', (int)$row['id'])
				->limit(1))) return 'MESSAGES_INQUIRY_DELETE_DOCUMENTATION';
		} catch (Zend_Db_Exception $exception) {
			return 'MESSAGES_INQUIRY_DELETE_UNVERIFIED';
		}

		// Shop notifications lack a reliable inquiry ID in the communication history.
		// An empty reference query cannot prove that no follow-up communication exists.
		return 'MESSAGES_INQUIRY_DELETE_UNVERIFIED';
	}

	// Shop notifications of this inquiry, one row per recipient attempt (linked since inquiry messages carry the inquiry ID).
	public function getNotifications(array $row): array
	{
		$db = $this->getAdapter();
		return $db->fetchAll($db->select()
			->from('emailmessage', ['id', 'controller', 'sender', 'recipient', 'messagesent', 'response', 'deliverystatus', 'deliverydate', 'deliveryresponse'])
			// Shop messages never carry a campaign; the condition uses the existing campaign/client/module index.
			->where('campaignid IS NULL')
			->where('clientid = ?', $this->getClientId())
			->where('deleted = 0')
			->where('module = ?', 'shops')
			->where('controller IN (?)', ['inquiry', 'offer'])
			->where('documentid = ?', (int)$row['id'])
			->order('id ASC'));
	}

	public function getDetail(int $id): ?array
	{
		$row = $this->getById($id);

		if (!$row) return null;

		$db = $this->getAdapter();
		$clientId = $this->getClientId();
		$shop = $db->fetchRow(
			$db->select()
				->from('shop', ['title', 'url'])
				->where('id = ?', (int)$row['shopid'])
				->where('clientid = ?', $clientId)
				->limit(1)
		);
		$form = null;

		if ((int)$row['formid'] > 0) {
			$form = $db->fetchRow(
				$db->select()
					->from('shopinquiryform', ['title', 'fields'])
					->where('id = ?', (int)$row['formid'])
					->where('shopid = ?', (int)$row['shopid'])
					->where('clientid = ?', $clientId)
					->limit(1)
			);
		}

		return array_merge($row, [
			'website_title' => (string)($shop['title'] ?? ''),
			'website_url' => (string)($shop['url'] ?? ''),
			'form_title' => (string)($form['title'] ?? ''),
			// Internal sizings use the fixed internal field definition instead of a shop form.
			'form_fields' => Contacts_Service_InquirySizing::isInternal($row) ? Contacts_Service_InquirySizing::configJson() : (string)($form['fields'] ?? ''),
		]);
	}

	protected function prepareUpdateData(array $data): array
	{
		if (isset($data['status']) && !isset(self::STATUSES[$data['status']])) {
			throw new InvalidArgumentException('Invalid inquiry status');
		}

		return parent::prepareUpdateData($data);
	}

	private function getShopClientId(): int
	{
		$client = Zend_Registry::get('Client');
		$clientId = !empty($client['parentid'])
			? (int)($client['modules']['shops'] ?? 0)
			: (int)($client['id'] ?? 0);

		if ($clientId <= 0) throw new RuntimeException('Shop client context is missing.');

		return $clientId;
	}
}
