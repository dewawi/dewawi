<?php

/**
 * The documents of one record (a contact, an item, a sales document, ...): documents of the library used there and the
 * record's own files. Who may see or change the record decides about its own files (Contacts_Model_DbTable_Emailattachment::
 * getParentContext()); a document of the library is shown only to who reads it (Application_Service_Documents), a use
 * never releases anything. Own files belong to the tenant of the record and are never part of the library; removing the
 * use of one withdraws its versions (they stay in the database with the record they belong to).
 */
final class Application_Service_RecordDocuments
{
	// Records with documents, as module/controller (the records of getParentContext()).
	public const RECORDS = ['contacts/contact', 'contacts/contactperson', 'items/item', 'items/itemlist', 'processes/process', 'tasks/task', 'campaigns/campaign',
		'sales/quote', 'sales/salesorder', 'sales/invoice', 'sales/deliveryorder', 'sales/creditnote', 'sales/reminder', 'purchases/quoterequest', 'purchases/purchaseorder'];
	public const FILES = 20;

	private ?array $may = [];

	private function __construct(private Zend_Db_Adapter_Abstract $db, private string $module, private string $controller, private int $recordId, private array $context,
		private ?Application_Service_Documents $library, private int $userId)
	{
	}

	/** The documents of a record the user may see ($action view) or change (upload, delete); null otherwise. */
	public static function open(string $module, string $controller, $id, string $action = 'view'): ?self
	{
		if (!in_array($module . '/' . $controller, self::RECORDS, true)) return null;
		$context = (new Contacts_Model_DbTable_Emailattachment())->getParentContext($id, $module, $controller, $action);
		$user = Zend_Registry::isRegistered('User') ? Zend_Registry::get('User') : [];
		if (!$context || empty($user['id'])) return null;
		return new self(DEEC_Database::adapter(), $module, $controller, (int)$id, $context, Application_Service_Documents::home(), (int)$user['id']);
	}

	/** The library of the user's tenant, null where the user has none here (no role, or another tenant selected). */
	public function library(): ?Application_Service_Documents
	{
		return $this->library && $this->library->page() ? $this->library : null;
	}

	/** Whether the user may add (upload) or remove (delete) documents of the record. */
	public function may(string $action): bool
	{
		return $this->may[$action] ??= (new Contacts_Model_DbTable_Emailattachment())->getParentContext($this->recordId, $this->module, $this->controller, $action) !== null;
	}

	public function record(): string { return $this->module . '/' . $this->controller; }

	// The tenant of the record (own files) and the tenants whose files the record shows.
	private function owner(): int { return (int)$this->context['clientid']; }

	/**
	 * The documents of the record the user may see, in the order they were added: per use its id, the document, the
	 * version shown (the fixed one, else the newest one not withdrawn the user reads), whether it is an own file, and
	 * whether a newer version exists (fixed ones); hidden: uses the user may not see.
	 * @return array{items: array<int, array>, hidden: int}
	 */
	public function all(): array
	{
		$items = [];
		$hidden = 0;
		foreach ($this->uses() as $use) {
			$item = $this->item($use);
			if ($item === null) $hidden++;
			else $items[] = $item;
		}
		return ['items' => $items, 'hidden' => $hidden];
	}

	private function uses(?int $id = null): array
	{
		return $this->db->fetchAll('SELECT u.id, u.clientid, u.documentid, u.versionid, u.created, d.title, d.record AS own FROM libraryuse u'
			. ' JOIN librarydocument d ON d.clientid = u.clientid AND d.id = u.documentid WHERE u.recordclientid = ? AND u.record = ? AND u.recordid = ?' . ($id ? ' AND u.id = ' . $id : '') . ' ORDER BY u.id',
			[$this->owner(), $this->record(), $this->recordId]);
	}

	// A use as shown to this user, null when hidden.
	private function item(array $use): ?array
	{
		$document = (int)$use['documentid'];
		$fixed = $use['versionid'] === null ? null : (int)$use['versionid'];
		if ($use['own'] !== null) {
			if (!in_array((int)$use['clientid'], $this->context['storageClients'], true)) return null;
			$versions = $this->db->fetchAll('SELECT id, filename, contenttype, size, sha256, label, language, validfrom, validuntil, withdrawn, created FROM libraryversion WHERE clientid = ? AND knowledgeid = ? ORDER BY id DESC', [(int)$use['clientid'], $document]);
			$versions = array_map(static fn(array $row) => $row + ['rights' => ['read' => true, 'send' => $row['withdrawn'] === null]], $versions);
		} else {
			$library = $this->library();
			if (!$library || (int)$use['clientid'] !== $library->clientId() || !($entry = $library->entry($document))) return null;
			$versions = $entry['all'];
		}
		$live = array_values(array_filter($versions, static fn(array $row) => $row['rights']['read'] && $row['withdrawn'] === null));
		$shown = null;
		foreach ($fixed ? $versions : $live as $row) if (!$fixed || (int)$row['id'] === $fixed) { $shown = $row; break; }
		if ($shown === null || !$shown['rights']['read']) return null;
		return ['id' => (int)$use['id'], 'document' => $document, 'title' => $use['title'], 'own' => $use['own'] !== null, 'fixed' => $fixed !== null, 'version' => (int)$shown['id'],
			'filename' => $shown['filename'], 'contenttype' => $shown['contenttype'], 'size' => (int)$shown['size'], 'withdrawn' => $shown['withdrawn'] !== null, 'send' => (bool)($shown['rights']['send'] ?? false),
			'newer' => $fixed !== null && $live && (int)$live[0]['id'] !== $fixed ? (int)$live[0]['id'] : null, 'versions' => count($versions), 'added' => $use['created']];
	}

	/**
	 * Documents of the library the user reads that fit the record: by the item number of an item, by the item and
	 * manufacturer numbers of the positions of a sales or purchase document.
	 * @return array{documents: array<int, array>, ambiguous: bool}
	 */
	public function related(): array
	{
		$library = $this->library();
		if (!$library) return ['documents' => [], 'ambiguous' => false];
		$parent = $this->context['parent'];
		if ($this->record() === 'items/item') return $library->related(array_filter([(string)($parent['sku'] ?? '')]), array_filter([(string)($parent['manufacturersku'] ?? '')]));
		if (!DEEC_Permission::isDocument($this->module, $this->controller)) return ['documents' => [], 'ambiguous' => false];
		$rows = $this->db->fetchAll('SELECT sku, manufacturersku FROM `' . $this->controller . 'pos` WHERE parentid = ? AND clientid = ? AND deleted = 0', [$this->recordId, $this->owner()]);
		return $library->related(array_values(array_filter(array_column($rows, 'sku'))), array_values(array_filter(array_column($rows, 'manufacturersku'))));
	}

	/**
	 * The file a use shows (or one of its versions) for download.
	 * @return array{filename: string, contenttype: string, content: string}
	 * @throws RuntimeException DOCSTORE_NOT_FOUND (404) when the user may not see it
	 */
	public function file(int $useId, ?int $versionId = null): array
	{
		$use = $this->uses($useId)[0] ?? null;
		$item = $use ? $this->item($use) : null;
		if ($item === null) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		$versionId ??= $item['version'];
		if ($item['own']) {
			$row = $this->db->fetchRow('SELECT filename, contenttype, size, sha256 FROM libraryversion WHERE clientid = ? AND knowledgeid = ? AND id = ?', [(int)$use['clientid'], $item['document'], $versionId]);
			if (!$row) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
			return ['filename' => $row['filename'], 'contenttype' => $row['contenttype'], 'content' => Application_Service_DocumentStorage::read((int)$use['clientid'], $row['sha256'], (int)$row['size'])];
		}
		$entry = $this->library()->entry($item['document']);
		if (!in_array($versionId, array_map(static fn(array $row) => (int)$row['id'], $entry['all']), true)) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		return $this->library()->file($versionId);
	}

	/**
	 * Uses documents of the library the user reads at the record, each once; with $fixed the version the user sees as
	 * newest stays, else the record always shows the newest one. Documents the user does not read are skipped.
	 * @return array{added: int, present: int, skipped: int}
	 */
	public function attach(array $documents, bool $fixed = false): array
	{
		$library = $this->library();
		if (!$library || !$this->may('upload')) throw new RuntimeException('DOCSTORE_DENIED', 403);
		$result = ['added' => 0, 'present' => 0, 'skipped' => 0];
		$now = gmdate('Y-m-d H:i:s');
		foreach (array_unique(array_map('intval', $documents)) as $document) {
			$entry = $library->entry($document);
			$live = $entry ? array_values(array_filter($entry['all'], static fn(array $row) => $row['rights']['read'] && $row['withdrawn'] === null)) : [];
			if (!$live) { $result['skipped']++; continue; }
			$added = $this->db->query('INSERT IGNORE INTO libraryuse (clientid, documentid, versionid, recordclientid, record, recordid, created, createdby) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
				[$library->clientId(), $document, $fixed ? (int)$live[0]['id'] : null, $this->owner(), $this->record(), $this->recordId, $now, $this->userId])->rowCount();
			$result[$added ? 'added' : 'present']++;
		}
		return $result;
	}

	/**
	 * Keeps a file as an own file of the record: as the next version of the own file of the record with the same name,
	 * else as a new one. The library and its rights stay untouched.
	 * @return array{result: string, use: int, version: int}|array{result: string, reason: string}
	 * @throws RuntimeException DOCSTORE_DENIED (403), DOCSTORE_STORAGE, DOCSTORE_DATABASE
	 */
	public function upload(string $filename, string $contenttype, string $bytes): array
	{
		if (!$this->may('upload')) throw new RuntimeException('DOCSTORE_DENIED', 403);
		$filename = trim(str_replace(["\0", '/', '\\'], '', $filename));
		if ($filename === '' || mb_strlen($filename, 'UTF-8') > 255) return ['result' => 'skipped', 'reason' => 'name'];
		$format = Mail_Service_Text::format($filename, $contenttype, $bytes);
		if (isset($format['reason'])) return ['result' => 'skipped', 'reason' => $format['reason']];
		$client = $this->owner();
		$sha = hash('sha256', $bytes);
		$text = Mail_Service_Text::extract($format['kind'], $bytes);
		try { DEEC_Storage::write(Application_Service_DocumentStorage::place($client, $sha), $bytes, $sha); }
		catch (RuntimeException $exception) { throw new RuntimeException('DOCSTORE_STORAGE', 0, $exception); }
		$this->db->beginTransaction();
		try {
			$now = gmdate('Y-m-d H:i:s');
			// Uploads to the same record wait for each other: one name is one file of the record.
			$this->db->fetchCol('SELECT id FROM librarydocument WHERE clientid = ? AND record = ? AND recordid = ? FOR UPDATE', [$client, $this->record(), $this->recordId]);
			$same = $this->db->fetchRow('SELECT d.id AS document, u.id AS use_id FROM librarydocument d JOIN libraryuse u ON u.clientid = d.clientid AND u.documentid = d.id AND u.recordclientid = d.clientid AND u.record = d.record AND u.recordid = d.recordid'
				. ' JOIN libraryversion v ON v.clientid = d.clientid AND v.knowledgeid = d.id WHERE d.clientid = ? AND d.record = ? AND d.recordid = ? AND v.filename = ? AND v.withdrawn IS NULL ORDER BY v.id DESC LIMIT 1',
				[$client, $this->record(), $this->recordId, $filename]);
			if ($same && $this->db->fetchOne('SELECT sha256 FROM libraryversion WHERE clientid = ? AND knowledgeid = ? ORDER BY id DESC LIMIT 1', [$client, (int)$same['document']]) === $sha) {
				$this->db->commit();
				return ['result' => 'unchanged', 'use' => (int)$same['use_id'], 'version' => (int)$this->db->fetchOne('SELECT MAX(id) FROM libraryversion WHERE clientid = ? AND knowledgeid = ?', [$client, (int)$same['document']])];
			}
			if ($same) {
				$document = (int)$same['document'];
				$use = (int)$same['use_id'];
			} else {
				$this->db->insert('librarydocument', ['clientid' => $client, 'title' => mb_substr(pathinfo($filename, PATHINFO_FILENAME) ?: $filename, 0, 200, 'UTF-8'), 'record' => $this->record(), 'recordid' => $this->recordId, 'created' => $now, 'createdby' => $this->userId]);
				$document = (int)$this->db->lastInsertId();
				$this->db->insert('libraryuse', ['clientid' => $client, 'documentid' => $document, 'recordclientid' => $client, 'record' => $this->record(), 'recordid' => $this->recordId, 'created' => $now, 'createdby' => $this->userId]);
				$use = (int)$this->db->lastInsertId();
			}
			Application_Service_DocumentStorage::content($this->db, $client, $sha, strlen($bytes), $contenttype, $now);
			$this->db->insert('libraryversion', ['clientid' => $client, 'knowledgeid' => $document, 'filename' => $filename, 'contenttype' => Mail_Service_Text::FORMATS[$format['kind']][0], 'size' => strlen($bytes), 'sha256' => $sha,
				'status' => $text['status'], 'pages' => count($text['pages']), 'missing' => $text['missing'] ? implode(',', $text['missing']) : null, 'more' => (int)$text['more'],
				'created' => $now, 'createdby' => $this->userId, 'modified' => $now, 'modifiedby' => $this->userId]);
			$version = (int)$this->db->lastInsertId();
			Mail_Service_Knowledge::storePassages($this->db, $client, $version, $text);
			$this->db->insert('librarylog', ['clientid' => $client, 'fileid' => $version, 'knowledgeid' => $document, 'action' => 'uploaded', 'actor' => $this->userId, 'created' => $now]);
			$this->db->commit();
			return ['result' => $same ? 'version' : 'added', 'use' => $use, 'version' => $version];
		} catch (Zend_Db_Exception | PDOException $exception) {
			if ($this->db->getConnection()->inTransaction()) $this->db->rollBack();
			throw new RuntimeException('DOCSTORE_DATABASE', 0, $exception);
		}
	}

	/**
	 * Removes a document from the record: a document of the library stays in the library as it is; an own file is
	 * withdrawn (kept in the database, no longer shown or sent).
	 * @return string removed or withdrawn
	 * @throws RuntimeException DOCSTORE_DENIED (403), DOCSTORE_NOT_FOUND (404)
	 */
	public function remove(int $useId): string
	{
		if (!$this->may('delete')) throw new RuntimeException('DOCSTORE_DENIED', 403);
		$use = $this->uses($useId)[0] ?? null;
		if (!$use || $this->item($use) === null) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		$client = (int)$use['clientid'];
		$now = gmdate('Y-m-d H:i:s');
		$this->db->beginTransaction();
		try {
			if ($use['own'] !== null) {
				$this->db->query('UPDATE libraryversion SET withdrawn = ?, revision = revision + 1, modified = ?, modifiedby = ? WHERE clientid = ? AND knowledgeid = ? AND withdrawn IS NULL',
					[$now, $now, $this->userId, $client, (int)$use['documentid']]);
				$this->db->insert('librarylog', ['clientid' => $client, 'knowledgeid' => (int)$use['documentid'], 'action' => 'withdrawn', 'actor' => $this->userId, 'created' => $now]);
			}
			$this->db->delete('libraryuse', ['id = ?' => $useId, 'clientid = ?' => $client]);
			$this->db->commit();
			return $use['own'] !== null ? 'withdrawn' : 'removed';
		} catch (Throwable $exception) {
			if ($this->db->getConnection()->inTransaction()) $this->db->rollBack();
			throw $exception;
		}
	}
}
