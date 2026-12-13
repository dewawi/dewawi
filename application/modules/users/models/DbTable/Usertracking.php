<?php

class Users_Model_DbTable_Usertracking extends Zend_Db_Table_Abstract
{

	protected $_name = 'usertracking';

	protected $_date = null;

	protected $_user = null;

	protected $_client = null;

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		if(Zend_Registry::isRegistered('User')) $this->_user = Zend_Registry::get('User');
		if(Zend_Registry::isRegistered('Client')) $this->_client = Zend_Registry::get('Client');
	}

	public function addUsertracking($user, $target)
	{
		// The column holds valid UTF-8 of up to three bytes per character; anything else from the client is dropped.
		$useragent = mb_substr((string)preg_replace('/[^\x{1}-\x{FFFF}]/u', '', mb_scrub((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'UTF-8')), 0, 255, 'UTF-8');
		// Only the network is kept: /24 for IPv4, /48 for IPv6.
		$binary = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ? inet_pton($_SERVER['REMOTE_ADDR']) : false;
		if ($binary !== false && str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff")) $binary = substr($binary, 12);
		if ($binary === false) $remoteip = '';
		elseif (strlen($binary) === 4) $remoteip = inet_ntop(substr($binary, 0, 3) . "\0");
		else $remoteip = inet_ntop(substr($binary, 0, 6) . str_repeat("\0", 10));

		$data = array();
		$data['userid'] = $user->id;
		$data['username'] = $user->username;
		$data['name'] = $user->name;
		$data['email'] = $user->email;
		$data['admin'] = $user->admin;
		$data['target'] = $target;
		$data['useragent'] = $useragent;
		$data['remoteip'] = $remoteip;
		$data['clientid'] = $user->clientid;
		$data['accesstime'] = $this->_date;
		$this->insert($data);
		return $this->getAdapter()->lastInsertId();
	}
}
