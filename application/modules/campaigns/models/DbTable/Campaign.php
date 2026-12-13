<?php

class Campaigns_Model_DbTable_Campaign extends DEEC_Model_DbTable_Entity
{
	protected $_name = 'campaign';

	public function getCampaign($id)
	{
		$id = (int)$id;
		$row = $this->getById($id);

		if(!$row) {
			throw new RuntimeException("Could not find campaign $id");
		}

		return $row;
	}

	// Same rule as the cron sender check, so a saved responsible user can actually send.
	public function isAuthorizedSender(array $campaign): bool
	{
		return (bool)$this->getAdapter()->fetchRow(DEEC_User::CAMPAIGN_SENDER_SQL, DEEC_User::campaignSenderParams($campaign));
	}

	// Without tenant SMTP settings the cron sends from the responsible user's own mailbox (DEEC_Email::send).
	public function sendsFromOwnMailbox(array $campaign): bool
	{
		$config = $this->getAdapter()->fetchRow('SELECT * FROM config WHERE clientid = ? ORDER BY id LIMIT 1', [(int)$campaign['clientid']]);
		return !$config || !DEEC_Mail_Smtp::endpoint('client', $config);
	}

	public function isConfirmedBySender(array $campaign): bool
	{
		$attachments = $this->getAdapter()->fetchAll('SELECT uploaded, uploadedby FROM emailattachment WHERE documentid = ? AND module = ? AND controller = ? AND clientid = ? AND deleted = 0',
			[(int)$campaign['id'], 'campaigns', 'campaign', (int)$campaign['clientid']]);
		return DEEC_User::campaignConfirmedBySender($campaign, $attachments);
	}

	public function getLatestCampaigns()
	{
		$where = array();
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);

		return $this->fetchAll($where, 'id DESC', 5);
	}
}
