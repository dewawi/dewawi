<?php

class Contacts_Model_Get
{
	public function contact($id)
	{
		$contactDb = new Contacts_Model_DbTable_Contact();
		$contact = $contactDb->fetchRow(
			$contactDb->select()
				->from(array('c' => 'contact'))
				->join(array('a' => 'address'), 'c.id = a.parentid AND a.deleted = 0', array('street', 'postcode', 'city', 'country'))
				->joinLeft(array('p' => 'phone'), 'c.id = p.parentid AND p.deleted = 0', array('phones' => new Zend_Db_Expr('GROUP_CONCAT(DISTINCT p.phone)')))
				->joinLeft(array('e' => 'email'), 'c.id = e.parentid AND e.deleted = 0', array('emails' => new Zend_Db_Expr('GROUP_CONCAT(DISTINCT e.email)')))
				->joinLeft(array('i' => 'internet'), 'c.id = i.parentid AND i.deleted = 0', array('internets' => new Zend_Db_Expr('GROUP_CONCAT(DISTINCT i.internet)')))
				->group('c.id')
				->where('c.id = ?', $id)
				->setIntegrityCheck(false)
		);
		return $contact;
	}

	public function emailmessages($params, $options)
	{
		$select = $this->emailSelect($params);
		if (!$select) return [];
		$emailmessagesDb = new Contacts_Model_DbTable_Emailmessage();
		$select->joinLeft(['t' => 'emailtracking'], 'm.id = t.emailmessageid', ['accesstime' => new Zend_Db_Expr('GROUP_CONCAT(DISTINCT t.accesstime)')])
			->group('m.id')->order('m.id DESC')->limit($params['limit']);
		return $emailmessagesDb->fetchAll($select)->toArray();
	}

	// Sent messages of a contact, a document or (without both) of the tenant the user may see; null for invalid input.
	private function emailSelect(array $params): ?Zend_Db_Table_Select
	{
		if(!Zend_Registry::isRegistered('User') || !Zend_Registry::isRegistered('Client')) return null;
		$user = Zend_Registry::get('User');
		$client = Zend_Registry::get('Client');
		if(empty($user['id']) || empty($user['clientid'])) return null;

		$permission = new DEEC_Permission($user);
		if(!$permission->hasActionPermission('contacts', 'contact', 'view')) return null;

		$documentId = filter_var($params['documentid'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
		$contactId = filter_var($params['contactid'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
		$module = $params['module'] ?? '';
		$controller = $params['controller'] ?? '';
		if($documentId === false || $contactId === false || !is_string($module) || !is_string($controller)) return null;
		if(($module === '') !== ($controller === '') || ($documentId > 0 && $module === '')) return null;
		if($module !== '' && (!preg_match('/^[a-z][a-z0-9-]*$/D', $module) || !preg_match('/^[a-z][a-z0-9-]*$/D', $controller))) return null;

		$contactClientId = !empty($client['parentid']) ? (int)($client['modules']['contacts'] ?? 0) : (int)$user['clientid'];
		if($contactClientId <= 0) return null;

		// Contact pages use internal contact IDs; document pages pass contact numbers.
		if($documentId === 0 && $contactId > 0) {
			$contactDb = new Contacts_Model_DbTable_Contact();
			$contactDb->setClientId($contactClientId);
			if(!$contactDb->getById($contactId)) return null;
		}

		$emailmessagesDb = new Contacts_Model_DbTable_Emailmessage();
		$db = $emailmessagesDb->getAdapter();
		$select = $emailmessagesDb->select()
			->setIntegrityCheck(false)
			->from(['m' => 'emailmessage'])
			->where('m.clientid = ?', $contactClientId)
			->where('m.deleted = ?', 0)
			->where($this->getEmailHistoryAccess($db, $permission, (int)$user['clientid']));

		if($documentId > 0) $select->where('m.documentid = ?', $documentId);
		elseif($contactId > 0) $select->where('m.contactid = ?', $contactId);
		if($module !== '') $select->where('m.module = ?', $module)->where('m.controller = ?', $controller);
		if(!empty($params['keyword'])) {
			if(!is_string($params['keyword'])) return null;
			$queryHelper = Zend_Controller_Action_HelperBroker::getStaticHelper('Query');
			$query = $queryHelper->getQueryKeyword('', $params['keyword'], ['m.subject', 'm.body']);
			if($query !== '') $select->where($query);
		}

		return $select;
	}

	public const HISTORY_PAGE_SIZE = 25;

	private array $linkTargets = [];

	/**
	 * Communication history of a contact or an ERP object, newest first: messages sent from DEWAWI (emailmessage, with
	 * their real sending status) together with stored mailbox messages assigned to the object, for a contact also those
	 * assigned to its contact persons and documents (with the object in between). Mailbox messages need the object's view
	 * permission and current access to the message (Mail_Service_Links); search, date range and paging apply to the
	 * merged permitted set. Without a contact or object only sent messages are listed, as before. An optional limit below
	 * the page size returns fewer rows of the first page (the overview of a contact); order and total stay the same.
	 * @return array{rows: array, total: int, page: int, pages: int}
	 */
	public function communication(array $params): array
	{
		$empty = ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
		$keyword = $params['keyword'] ?? '';
		if (!is_string($keyword)) return $empty;
		$keyword = mb_substr(trim(preg_replace('/\s+/u', ' ', $keyword) ?? ''), 0, 200, 'UTF-8');
		$sent = $this->emailSelect(['keyword' => $keyword] + $params);
		if (!$sent) return $empty;
		$zone = new DateTimeZone(date_default_timezone_get());
		$day = static function ($value): ?string {
			$date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
			return $date && $date->format('Y-m-d') === $value ? $value : null;
		};
		[$from, $to] = [$day($params['from'] ?? null), $day($params['to'] ?? null)];
		// Sent messages store local times; the day range is local as well. Failed or blocked attempts have no sending time:
		// they come first, newest first, as in the former list, and fall outside any date range.
		$time = 'm.messagesent';
		if ($from !== null) $sent->where($time . ' >= ?', $from . ' 00:00:00');
		if ($to !== null) $sent->where($time . ' < ?', (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00'));
		$sent->reset(Zend_Db_Select::COLUMNS)->columns(['source' => new Zend_Db_Expr("'sent'"), 'id' => 'm.id', 'sortkey' => new Zend_Db_Expr($time)]);
		$parts = [$sent->assemble()];
		$mail = $this->mailSelect($params, $keyword, $from, $to, $zone);
		if ($mail) $parts[] = $mail->assemble();
		$compose = $this->mailSelect($params, $keyword, $from, $to, $zone, true);
		if ($compose) $parts[] = $compose->assemble();
		$db = $mail ? $mail->getAdapter() : $sent->getAdapter();
		$union = '(' . implode(') UNION ALL (', $parts) . ')';
		$total = (int)$db->fetchOne('SELECT COUNT(*) FROM (' . $union . ') h');
		$pages = max(1, (int)ceil($total / self::HISTORY_PAGE_SIZE));
		$page = min(max(1, (int)filter_var($params['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'default' => 1]])), $pages);
		$limit = (int)filter_var($params['limit'] ?? self::HISTORY_PAGE_SIZE, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::HISTORY_PAGE_SIZE, 'default' => self::HISTORY_PAGE_SIZE]]);
		$keys = $db->fetchAll('SELECT source, id FROM (' . $union . ') h ORDER BY sortkey IS NULL DESC, sortkey DESC, source, id DESC LIMIT ' . $limit . ' OFFSET ' . (($page - 1) * self::HISTORY_PAGE_SIZE));
		$ids = ['sent' => [], 'mail' => [], 'compose' => []];
		foreach ($keys as $key) $ids[$key['source']][] = (int)$key['id'];
		$details = ['sent' => [], 'mail' => [], 'compose' => []];
		if ($ids['sent']) {
			$select = $this->emailSelect($params);
			$select->joinLeft(['t' => 'emailtracking'], 'm.id = t.emailmessageid', ['accesstime' => new Zend_Db_Expr('GROUP_CONCAT(DISTINCT t.accesstime)')])->where('m.id IN (?)', $ids['sent'])->group('m.id');
			foreach ($select->getAdapter()->fetchAll($select) as $row) $details['sent'][(int)$row['id']] = ['source' => 'sent'] + $row;
		}
		if ($ids['mail']) foreach ((new Mail_Service_Links())->messages($ids['mail'], $this->linkTargets($params)) as $row) $details['mail'][(int)$row['id']] = ['source' => 'mail'] + $row;
		if ($ids['compose']) foreach ((new Mail_Service_Links())->sent($ids['compose'], $this->linkTargets($params)) as $row) $details['compose'][(int)$row['id']] = ['source' => 'compose'] + $row;
		$rows = [];
		foreach ($keys as $key) if (isset($details[$key['source']][(int)$key['id']])) $rows[] = $details[$key['source']][(int)$key['id']];
		return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
	}

	/** The history object as "type:id" for the way back from an opened mailbox message; null without one. */
	public function historyOrigin(array $params): ?string
	{
		$object = DEEC_Mail_Access::context() ? $this->linkTargets($params) : null;
		return $object ? $object['type'] . ':' . $object['id'] : null;
	}

	// Mailbox messages (or with $sent the user's own messages sent from the mail module) assigned to the object of the
	// history, or null when there is none or no mail access.
	private function mailSelect(array $params, string $keyword, ?string $from, ?string $to, DateTimeZone $zone, bool $sent = false): ?Zend_Db_Select
	{
		if (!DEEC_Mail_Access::context()) return null;
		$targets = $this->linkTargets($params);
		if (!$targets) return null;
		$links = new Mail_Service_Links();
		return $sent ? $links->sends($targets, $keyword, $from, $to, $zone) : $links->history($targets, $keyword, $from, $to, $zone);
	}

	/**
	 * Link targets of the history object: the document itself (with its view permission and tenant checked as on its own
	 * page), or for a contact the contact, its contact persons and the documents of this contact; null without an object.
	 * @return ?array{type: string, id: int, contact: ?array}
	 */
	private function linkTargets(array $params): ?array
	{
		$documentId = filter_var($params['documentid'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$contactId = filter_var($params['contactid'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$module = is_string($params['module'] ?? null) ? $params['module'] : '';
		$controller = is_string($params['controller'] ?? null) ? $params['controller'] : '';
		$key = serialize([$documentId, $contactId, $module, $controller]);
		$cache = &$this->linkTargets;
		if (array_key_exists($key, $cache)) return $cache[$key];
		$type = null;
		foreach (Mail_Service_Links::TYPES as $name => $definition) if ($documentId && $definition[0] === $module && $definition[1] === $controller && $name !== 'contact') $type = $name;
		if ($documentId && $type) {
			$user = Zend_Registry::get('User');
			$context = $type === 'inquiry' ? (new Mail_Service_Links())->targets([['inquiry', (new Mail_Service_Links())->owner('inquiry'), $documentId]]) : (new DEEC_Permission($user))->getObjectContext($documentId, $module, $controller, 'view');
			return $cache[$key] = $context ? ['type' => $type, 'id' => $documentId] : null;
		}
		if (!$documentId && $contactId && ($module === '' || ($module === 'contacts' && $controller === 'contact'))) return $cache[$key] = ['type' => 'contact', 'id' => $contactId];
		return $cache[$key] = null;
	}

	private function getEmailHistoryAccess($db, DEEC_Permission $permission, int $clientId): string
	{
		// Missing document IDs on document messages must never turn them into contact mail.
		$access = ["(COALESCE(m.documentid, 0) = 0 AND COALESCE(m.campaignid, 0) = 0 AND m.module = 'contacts' AND m.controller = 'contact')"];
		$contexts = [
			'sales' => ['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'reminder'],
			'purchases' => ['quoterequest', 'purchaseorder'],
			'processes' => ['process'],
			'tasks' => ['task'],
			'campaigns' => ['campaign'],
		];

		foreach($contexts as $module => $controllers) {
			foreach($controllers as $controller) {
				// Preserve the ACL behavior for existing modules without a permission column.
				if($permission->hasModule($module) && !$permission->hasActionPermission($module, $controller, 'view')) continue;
				$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($controller);
				$documentDb = new $class();
				$documentDb->setClientId($clientId);
				$field = $module === 'campaigns' ? 'campaignid' : 'documentid';
				$document = $documentDb->select()->from(['history_document' => $documentDb->info('name')], ['id'])
					->where('history_document.id = m.' . $field)
					->where('history_document.clientid = ?', $documentDb->getClientId())
					->where('history_document.deleted = ?', 0);
				$access[] = '(' . $db->quoteInto('m.module = ?', $module)
					. ' AND ' . $db->quoteInto('m.controller = ?', $controller)
					. ($module === 'campaigns' ? ' AND COALESCE(m.documentid, 0) = 0' : '')
					. ' AND m.' . $field . ' > 0 AND EXISTS (' . $document . '))';
			}
		}

		return '(' . implode(' OR ', $access) . ')';
	}

	public function history($contactid) {
		if (!Zend_Registry::isRegistered('User') || !Zend_Registry::isRegistered('Client')) return [];
		$user = Zend_Registry::get('User');
		$permission = new DEEC_Permission($user);
		$contactOwner = (int)(Zend_Registry::get('Client')['modules']['contacts'] ?? $user['clientid']);
		if ((int)$contactid <= 0 || !$permission->hasPermission('contacts', 'contact', 'view')) return [];
		$contacts = new Contacts_Model_DbTable_Contact();
		if (count($contacts->fetchAll($contacts->select()->where('clientid = ?', $contactOwner)->where('contactid = ?', (int)$contactid)->where('deleted = ?', 0))) !== 1) return [];
		$history = [];
		foreach (['sales' => ['quote', 'salesorder', 'invoice', 'deliveryorder', 'reminder', 'creditnote'], 'purchases' => ['quoterequest', 'purchaseorder'], 'processes' => ['process'], 'tasks' => ['task']] as $module => $controllers) {
			foreach ($controllers as $controller) {
				$key = $controller === 'process' ? 'processes' : $controller . 's';
				$history[$key] = [];
				// Tasks without a permission entry keep the ACL default, as on the start page and in the message history.
				if ($module === 'tasks' ? $permission->hasModule($module) && !$permission->hasActionPermission($module, $controller, 'view') : !$permission->hasActionPermission($module, $controller, 'view')) continue;
				$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($controller);
				$history[$key] = (new $class())->setClientId((int)$user['clientid'])->getByContactId((int)$contactid);
				foreach ($history[$key] as $row) {
					if ($controller === 'process') continue;
					foreach ([$controller . 'date', 'modified', 'deliverydate'] as $field) {
						if (!empty($row[$field])) $row[$field] = date('d.m.Y', strtotime($row[$field]));
					}
				}
			}
		}
		$history['states'] = (new Application_Model_DbTable_State())->getStates() + ['105' => 'STATES_COMPLETED', '106' => 'STATES_CANCELLED'];
		return $history;
	}

	public function attachments($module, $controller, $id) {
		$attachments = array();
		$directoryHelper = Zend_Controller_Action_HelperBroker::getStaticHelper('Directory');
		$url = $directoryHelper->getUrl($id);
		$path = BASE_PATH.'/files/attachments/'.$module.'/'.$controller.'/'.$url;
		if(file_exists($path)) {
			if($handle = opendir($path)) {
			while(false !== ($entry = readdir($handle))) {
				if($entry != "." && $entry != "..") {
					array_push($attachments, $entry);
				}
			}
			closedir($handle);
			}
		}
		return $attachments;
	}

	public function tags($module, $controller, $id = null) {
		if($id) {
			$tagEntityDb = new Application_Model_DbTable_Tagentity();
			$tags = $tagEntityDb->getTagEntities($module, $controller, (int)$id);
		} else {
			$tagsDb = new Application_Model_DbTable_Tag();
			$tags = $tagsDb->getTags($module, $controller);
		}

		return $tags;
	}

	protected function normalizeContactListValues($contacts)
	{
		foreach ($contacts as $contact) {
			$contact->phones = $this->splitListValue($contact->phones ?? '');
			$contact->emails = $this->splitListValue($contact->emails ?? '');
			$contact->internets = $this->splitListValue($contact->internets ?? '');
		}

		return $contacts;
	}

	protected function splitListValue($value): array
	{
		if (is_array($value)) {
			return $value;
		}

		$value = trim((string)$value);

		if ($value === '') {
			return [];
		}

		return array_values(array_filter(array_map('trim', explode(',', $value))));
	}
}
