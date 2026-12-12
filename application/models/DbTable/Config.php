<?php

class Application_Model_DbTable_Config extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'config';

	public function init()
	{
		parent::init();
	}

	public function getConfig()
	{
		return $this->getByClientId((int)$this->_client['id']);
	}

	// Public site requests have no user configuration; they use the time zone configured by the site owner.
	public static function applyTimezone(Zend_Db_Adapter_Abstract $db, int $clientId): bool
	{
		$timezone = (string)$db->fetchOne('SELECT timezone FROM config WHERE clientid = ? LIMIT 1', [$clientId]);
		return $clientId > 0 && in_array($timezone, timezone_identifiers_list(), true) && date_default_timezone_set($timezone);
	}

	public function getByClientId(int $clientId): ?array
	{
		$row = $this->fetchRow($this->getAdapter()->quoteInto('clientid = ?', $clientId));
		return $row ? $row->toArray() : null;
	}

	public function getBySesFeedbackTopicArn(string $topicArn): ?array
	{
		$topicArn = trim($topicArn);
		if($topicArn === '') return null;

		$row = $this->fetchRow(
			$this->getAdapter()->quoteInto('sesfeedbacktopicarn = ?', $topicArn)
		);

		return $row ? $row->toArray() : null;
	}
}
