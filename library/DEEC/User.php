<?php

class DEEC_User {

	// Campaigns send only as an active user of the campaign's own, parent or child client; administrators only for campaigns they created.
	// Parameters: campaign clientid, responsible user id, campaign createdby.
	public const CAMPAIGN_SENDER_SQL = 'SELECT u.* FROM user AS u
		INNER JOIN client AS h ON h.id = u.clientid AND h.deleted = 0
		INNER JOIN client AS c ON c.id = ? AND c.deleted = 0
		WHERE u.id = ? AND u.activated = 1 AND u.deleted = 0
			AND (c.id = h.id OR c.parentid = h.id OR c.id = h.parentid OR (u.admin = 1 AND u.id = ?))';

	protected $basePath;

	protected $connection;

	public function __construct($basePath, $host, $username, $password, $dbname) {
		$this->basePath = $basePath;
		$this->connection = mysqli_connect($host, $username, $password, $dbname);
	}

	public static function campaignSenderParams(array $campaign): array {
		return [(int)($campaign['clientid'] ?? 0), (int)($campaign['responsible'] ?? 0), (int)($campaign['createdby'] ?? 0)];
	}

	// Without tenant SMTP the responsible user's own mailbox sends: only what they saved last, with no attachment added by someone else since.
	public static function campaignConfirmedBySender(array $campaign, array $attachments): bool {
		$sender = (int)($campaign['responsible'] ?? 0);
		$saved = (string)(($campaign['modified'] ?? '') ?: ($campaign['created'] ?? ''));
		if ($sender <= 0 || (int)(($campaign['modifiedby'] ?? 0) ?: ($campaign['createdby'] ?? 0)) !== $sender) return false;
		foreach ($attachments as $file) {
			if ((int)($file['uploadedby'] ?? 0) !== $sender && (string)($file['uploaded'] ?? '') >= $saved) return false;
		}
		return true;
	}

	public function getCampaignSender(array $campaign) {
		$result = mysqli_execute_query($this->connection, self::CAMPAIGN_SENDER_SQL, self::campaignSenderParams($campaign));
		return $result ? (mysqli_fetch_assoc($result) ?: false) : false;
	}

	public function getUsers() {
		$where = 'deleted = 0';
		$query = '
				SELECT
					* FROM user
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
}
