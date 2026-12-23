<?php

class DEEC_Emailmessage {

	protected $basePath;

	protected $connection;

	protected $query;

	public function __construct($basePath, $host, $username, $password, $dbname) {
		$this->basePath = $basePath;
		$this->connection = mysqli_connect($host, $username, $password, $dbname);
		if (!mysqli_set_charset($this->connection, 'utf8mb4')) throw new RuntimeException('Email database encoding is unavailable');
		require_once(BASE_PATH.'/library/DEEC/Query.php');
		$this->query = new DEEC_Query();
	}

	// Columns a new message may set: those of DEEC_Email::prepareMessageData() plus the tenant and the delivery state.
	private const INSERT_COLUMNS = ['contactid', 'documentid', 'purpose', 'senderclientid', 'campaignid', 'feedbackid', 'module', 'controller', 'sender', 'recipient',
		'cc', 'bcc', 'replyto', 'subject', 'body', 'attachment', 'response', 'clientid', 'deliverystatus'];

	public function addEmailmessage($data) {
		if(!$data || array_diff(array_keys($data), self::INSERT_COLUMNS)) throw new InvalidArgumentException('Email message columns are missing or unknown');

		// Bound values keep null as NULL; an empty string instead fails in integer columns under strict mode (STRICT_TRANS_TABLES).
		$query = 'INSERT INTO `emailmessage` (`'.implode('`, `', array_keys($data)).'`) VALUES ('.implode(', ', array_fill(0, count($data), '?')).')';

		return mysqli_execute_query($this->connection, $query, array_values($data)) ? mysqli_insert_id($this->connection) : false;
	}

	public function updateEmailmessage($id, $data) {
		$id = (int)$id;
		$allowed = ['response', 'messagesent', 'messagesentby', 'providermessageid', 'deliverystatus', 'deliverydate', 'deliveryresponse'];
		$values = [];

		foreach($allowed as $field) {
			if(!array_key_exists($field, $data)) continue;

			if($data[$field] === null) {
				$values[] = '`'.$field.'` = NULL';
			} else {
				$values[] = '`'.$field.'` = "'.$this->connection->real_escape_string((string)$data[$field]).'"';
			}
		}

		if(!$values) return false;

		$query = 'UPDATE emailmessage SET '.implode(', ', $values).' WHERE id = '.$id;

		return mysqli_query($this->connection, $query) ? true : false;
	}

	public function getEmailmessage($id) {
		$where = 'id = '.$id.' AND deleted = 0';
		$query = '
				SELECT
					* FROM emailmessage
				WHERE
					'.$where.'
				ORDER
					BY id;';
		//echo $query;
		$result = mysqli_query($this->connection, $query);
		if($result && (mysqli_num_rows($result) > 0)) {
			return mysqli_fetch_all($result, MYSQLI_ASSOC);
		} else {
			return false;
		}
	}

	public function getEmailmessages($contactid, $campaignid, $module, $controller, $clientid) {
		$where = 'campaignid = "'.$campaignid.'" AND module = "'.$module.'" AND controller = "'.$controller.'"';
		if($where) {
			$where .= ' AND clientid = '.$clientid;
			$where .= ' AND deleted = 0';
		} else {
			$where = 'clientid = '.$clientid;
			$where .= ' AND deleted = 0';
		}
		$query = '
				SELECT
					* FROM emailmessage
				WHERE
					'.$where.'
				ORDER
					BY id;';
		//echo $query;
		$result = mysqli_query($this->connection, $query);
		if($result && (mysqli_num_rows($result) > 0)) {
			return mysqli_fetch_all($result, MYSQLI_ASSOC);
		} else {
			return false;
		}
	}

	public function getCampaignStatus($campaignid, $clientid) {
		$campaignid = (int)$campaignid;
		$clientid = (int)$clientid;

		$query = '
			SELECT
				SUM(response = "sent") AS sent,
				SUM(response = "pending") AS pending,
				SUM(response != "sent" AND response != "pending") AS failed
			FROM emailmessage
			WHERE campaignid = '.$campaignid.'
				AND module = "campaigns"
				AND controller = "campaign"
				AND clientid = '.$clientid.'
				AND deleted = 0
		';

		$result = mysqli_query($this->connection, $query);

		if (!$result) {
			return [
				'sent' => 0,
				'pending' => 0,
				'failed' => 0,
				'total' => 0,
			];
		}

		$status = mysqli_fetch_assoc($result);
		$sent = (int)$status['sent'];
		$pending = (int)$status['pending'];
		$failed = (int)$status['failed'];

		return [
			'sent' => $sent,
			'pending' => $pending,
			'failed' => $failed,
			'total' => $sent + $pending + $failed,
		];
	}
}
