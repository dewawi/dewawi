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
	// Records without rights of their own, which nobody deletes: who takes a document off them is decided per document.
	private const REMOVED_PER_DOCUMENT = ['tasks/task', 'campaigns/campaign'];

	private ?array $may = [];

	private function __construct(private Zend_Db_Adapter_Abstract $db, private string $module, private string $controller, private int $recordId, private array $context,
		private ?Application_Service_Documents $library, private int $userId)
	{
	}

	/**
	 * The documents of a record the user may see ($action view) or change (upload, delete); null otherwise. $library: the
	 * user's library already at hand (Application_Service_Documents::home()), for many records at once.
	 */
	public static function open(string $module, string $controller, $id, string $action = 'view', ?Application_Service_Documents $library = null): ?self
	{
		if (!in_array($module . '/' . $controller, self::RECORDS, true)) return null;
		$context = (new Contacts_Model_DbTable_Emailattachment())->getParentContext($id, $module, $controller, $action);
		$user = Zend_Registry::isRegistered('User') ? Zend_Registry::get('User') : [];
		if (!$context || empty($user['id'])) return null;
		return new self(DEEC_Database::adapter(), $module, $controller, (int)$id, $context, $library ?? Application_Service_Documents::home(), (int)$user['id']);
	}

	/**
	 * The same documents of the record, read and written on $db: a caller's connection whose transaction the uses join
	 * (the product import: its lock of the tenant comes first). The library and its rights stay on their own connection.
	 */
	public function through(Zend_Db_Adapter_Abstract $db): self
	{
		$copy = clone $this;
		$copy->db = $db;
		return $copy;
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

	/**
	 * Whether the user may take a document off the record (remove(): nothing is deleted). Elsewhere the record's delete
	 * right decides. Tasks and campaigns have no rights of their own and nobody deletes them: whoever added the document
	 * while they may still add, and the administrators of the record's own tenant (not of a tenant it is shared with),
	 * take a document added by mistake off it, also off a completed one.
	 */
	private function removable(array $use): bool
	{
		if (!in_array($this->record(), self::REMOVED_PER_DOCUMENT, true)) return $this->may('delete');
		$user = Zend_Registry::isRegistered('User') ? (array)Zend_Registry::get('User') : [];
		return ((int)$use['createdby'] === $this->userId && $this->may('upload')) || (!empty($user['admin']) && (int)($user['clientid'] ?? 0) === $this->owner());
	}

	// The tenant of the record (own files) and the tenants whose files the record shows.
	private function owner(): int { return (int)$this->context['clientid']; }

	/**
	 * The documents of the record the user may see, in the order they were added: per use its id, the document, the
	 * version shown (the fixed one, else the newest one not withdrawn the user reads), whether it is an own file, and
	 * whether a newer version exists (fixed ones), and the email it was taken from (mail); hidden: uses the user may not see.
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
		return ['items' => $this->mails($items), 'hidden' => $hidden];
	}

	/**
	 * The email each shown version was taken from, as mail: null without one; its ID and receipt time (UTC) only for a
	 * message this user may read now, else nothing of it (removed, unreadable or not readable here: the same, an empty
	 * array). One question to the mail module for all of them.
	 */
	private function mails(array $items): array
	{
		$ids = array_filter(array_column($items, 'message'));
		$readable = $ids && DEEC_Mail_Access::context() ? (new Mail_Service_Links())->sources($ids) : [];
		foreach ($items as &$item) {
			$id = $item['message'];
			$item['mail'] = $id === null ? null : (isset($readable[$id]) ? ['id' => $id, 'received' => $readable[$id]] : []);
			unset($item['message']);
		}
		return $items;
	}

	/**
	 * The newest documents of the record as all() shows them (the latest added or linked first), at most $limit, and whether
	 * the user sees more. It checks uses only until it knows: a summary on every page of a record with many documents
	 * stays cheap, and it tells nothing about documents the user may not see.
	 * @return array{items: array<int, array>, more: bool}
	 */
	public function latest(int $limit): array
	{
		$items = [];
		foreach (array_reverse($this->uses()) as $use) {
			if (($item = $this->item($use)) === null) continue;
			if (count($items) >= $limit) return ['items' => $this->mails($items), 'more' => true];
			$items[] = $item;
		}
		return ['items' => $this->mails($items), 'more' => false];
	}

	private function uses(?int $id = null): array
	{
		return $this->db->fetchAll('SELECT u.id, u.clientid, u.documentid, u.versionid, u.created, u.createdby, d.title, d.doctype, d.record AS own FROM libraryuse u'
			. ' JOIN librarydocument d ON d.clientid = u.clientid AND d.id = u.documentid WHERE u.recordclientid = ? AND u.record = ? AND u.recordid = ?' . ($id ? ' AND u.id = ' . $id : '') . ' ORDER BY u.id',
			[$this->owner(), $this->record(), $this->recordId]);
	}

	// The versions of a use's document, newest first, each with this user's rights; null when the user may not see them.
	private function versions(array $use): ?array
	{
		$document = (int)$use['documentid'];
		if ($use['own'] !== null) {
			if (!in_array((int)$use['clientid'], $this->context['storageClients'], true)) return null;
			$versions = $this->db->fetchAll('SELECT id, filename, contenttype, size, sha256, label, language, validfrom, validuntil, pages, withdrawn, created, mailmessageid FROM libraryversion WHERE clientid = ? AND knowledgeid = ? ORDER BY id DESC', [(int)$use['clientid'], $document]);
			return array_map(static fn(array $row) => $row + ['rights' => ['read' => true, 'send' => $row['withdrawn'] === null]], $versions);
		}
		$library = $this->library();
		if (!$library || (int)$use['clientid'] !== $library->clientId() || !($entry = $library->entry($document))) return null;
		return $entry['all'];
	}

	// A use as shown to this user, null when hidden.
	private function item(array $use): ?array
	{
		$document = (int)$use['documentid'];
		$fixed = $use['versionid'] === null ? null : (int)$use['versionid'];
		$versions = $this->versions($use);
		if ($versions === null) return null;
		$live = array_values(array_filter($versions, static fn(array $row) => $row['rights']['read'] && $row['withdrawn'] === null));
		$shown = null;
		foreach ($fixed ? $versions : $live as $row) if (!$fixed || (int)$row['id'] === $fixed) { $shown = $row; break; }
		if ($shown === null || !$shown['rights']['read']) return null;
		return ['id' => (int)$use['id'], 'document' => $document, 'title' => $use['title'], 'own' => $use['own'] !== null, 'fixed' => $fixed !== null, 'version' => (int)$shown['id'],
			'filename' => $shown['filename'], 'contenttype' => $shown['contenttype'], 'size' => (int)$shown['size'], 'withdrawn' => $shown['withdrawn'] !== null, 'send' => (bool)($shown['rights']['send'] ?? false),
			'newer' => $fixed !== null && $live && (int)$live[0]['id'] !== $fixed ? (int)$live[0]['id'] : null, 'versions' => count($versions), 'added' => $use['created'],
			'removable' => $this->removable($use), 'message' => empty($shown['mailmessageid']) ? null : (int)$shown['mailmessageid']];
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
	 * A version of a document the record uses, as the source of a value (PD-04 b): the version must belong to a document
	 * the user sees at the record (a library document or an own file), and $page must lie within the version's pages
	 * (any page from 1 while they are not counted). Its state: withdrawn; stale (its validity ended, or a newer version of
	 * the same language is valid today); else current. public: the record is an item whose downloads hold this content.
	 * Null alike for an unknown or unreadable version, one of a document the record does not use and a page out of range.
	 * Internal only: callers write it to no public output, customer document or AI export.
	 * @return array{document: int, title: string, doctype: ?string, own: bool, version: int, label: ?string, language: ?string,
	 *   validfrom: ?string, validuntil: ?string, pages: int, sha256: string, state: string, public: bool}|null
	 */
	public function source(int $versionId, ?int $page = null): ?array
	{
		if ($page !== null && ($page < 1 || $page > 65535)) return null;
		foreach ($this->uses() as $use) {
			if ($this->item($use) === null) continue;
			$versions = $this->versions($use);
			$version = current(array_filter($versions, static fn(array $row) => (int)$row['id'] === $versionId && $row['rights']['read']));
			if (!$version) continue;
			if ($page !== null && (int)$version['pages'] > 0 && $page > (int)$version['pages']) return null;
			return $this->sourceOf($use, $version, $versions);
		}
		return null;
	}

	/** Whether a value may name this version (and page) as its new source: as source(), and not withdrawn. Tells nothing more. */
	public function sourceAllowed(int $versionId, ?int $page = null): bool
	{
		$source = $this->source($versionId, $page);
		return $source !== null && $source['state'] !== 'withdrawn';
	}

	/**
	 * The versions with this content (SHA-256 of the file, as a technical data set names its source) of the documents the
	 * user sees at the record, as source() describes them, newest first; empty when the record uses none.
	 * @return array<int, array>
	 */
	public function sources(string $sha256): array
	{
		if (!preg_match('/^[a-f0-9]{64}$/D', $sha256)) return [];
		$sources = [];
		foreach ($this->uses() as $use) {
			if ($this->item($use) === null) continue;
			$versions = $this->versions($use);
			foreach ($versions as $version) if ($version['rights']['read'] && hash_equals((string)$version['sha256'], $sha256)) $sources[] = $this->sourceOf($use, $version, $versions);
		}
		usort($sources, static fn(array $a, array $b) => $b['version'] <=> $a['version']);
		return $sources;
	}

	// The facts of a version as a source; $versions: all versions of its document with the user's rights.
	private function sourceOf(array $use, array $version, array $versions): array
	{
		$today = gmdate('Y-m-d');
		$valid = static fn(array $row) => $row['withdrawn'] === null && ($row['validfrom'] === null || $row['validfrom'] <= $today) && ($row['validuntil'] === null || $row['validuntil'] >= $today);
		$newer = array_filter($versions, static fn(array $row) => $row['rights']['read'] && (string)$row['language'] === (string)$version['language'] && $valid($row)
			&& [(string)$row['validfrom'], (int)$row['id']] > [(string)$version['validfrom'], (int)$version['id']]);
		$state = $version['withdrawn'] !== null ? 'withdrawn' : (($version['validuntil'] !== null && $version['validuntil'] < $today) || $newer ? 'stale' : 'current');
		return ['document' => (int)$use['documentid'], 'title' => (string)$use['title'], 'doctype' => $use['doctype'], 'own' => $use['own'] !== null, 'version' => (int)$version['id'],
			'label' => $version['label'], 'language' => $version['language'], 'validfrom' => $version['validfrom'], 'validuntil' => $version['validuntil'], 'pages' => (int)$version['pages'],
			'sha256' => (string)$version['sha256'], 'state' => $state, 'public' => $this->published((string)$version['sha256'], (int)$version['size'])];
	}

	// Whether the record is an item whose public downloads hold a file with this content.
	private function published(string $sha256, int $size): bool
	{
		if ($this->record() !== 'items/item') return false;
		$folder = realpath(BASE_PATH) . '/media/' . (new DEEC_Directory())->getShortUrl($this->owner()) . '/downloads';
		foreach ($this->db->fetchCol('SELECT url FROM media WHERE clientid = ? AND module = ? AND controller = ? AND parentid = ? AND type = ? AND deleted = 0', [$this->owner(), 'items', 'item', $this->recordId, 'download']) as $url) {
			$path = $folder . '/' . $url;
			if ($url !== '' && basename($url) === $url && is_file($path) && !is_link($path) && filesize($path) === $size && hash_equals($sha256, (string)hash_file('sha256', $path))) return true;
		}
		return false;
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
	 * Uses one document of the library the user reads at the record as attach() does, showing $version (one of its
	 * versions the user reads that is not withdrawn) or with null always the newest; an existing use of it gets that
	 * choice. A document the user does not read and an unknown version are not found, alike.
	 * @return string added, changed or present
	 * @throws RuntimeException DOCSTORE_DENIED (403), DOCSTORE_NOT_FOUND (404)
	 */
	public function fix(int $document, ?int $version): string
	{
		$library = $this->library();
		if (!$library || !$this->may('upload')) throw new RuntimeException('DOCSTORE_DENIED', 403);
		$live = array_map(static fn(array $row) => (int)$row['id'], array_filter($library->entry($document)['all'] ?? [], static fn(array $row) => $row['rights']['read'] && $row['withdrawn'] === null));
		if (!$live || $version !== null && !in_array($version, $live, true)) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		$use = $this->db->fetchRow('SELECT id, versionid FROM libraryuse WHERE clientid = ? AND documentid = ? AND recordclientid = ? AND record = ? AND recordid = ? FOR UPDATE',
			[$library->clientId(), $document, $this->owner(), $this->record(), $this->recordId]);
		if ($use) {
			if (($use['versionid'] === null ? null : (int)$use['versionid']) === $version) return 'present';
			$this->db->update('libraryuse', ['versionid' => $version], ['id = ?' => (int)$use['id'], 'clientid = ?' => $library->clientId()]);
			return 'changed';
		}
		$this->db->insert('libraryuse', ['clientid' => $library->clientId(), 'documentid' => $document, 'versionid' => $version, 'recordclientid' => $this->owner(), 'record' => $this->record(),
			'recordid' => $this->recordId, 'created' => gmdate('Y-m-d H:i:s'), 'createdby' => $this->userId]);
		return 'added';
	}

	/**
	 * The name an own file gets from its path in a chosen folder (as Application_Service_Documents::relative() takes it,
	 * or a plain file name): the file name, and as title the folders and the name without extension ("Pläne / Ansicht A").
	 * A file is the same own file of the record when both are the same. Null for paths that are not acceptable.
	 * @return array{title: string, filename: string, system: bool}|null
	 */
	public static function named(string $path): ?array
	{
		$relative = Application_Service_Documents::relative(trim($path), 0);
		if ($relative === null) return null;
		$filename = trim($relative['name']);
		$title = implode(' / ', array_merge($relative['folders'], [pathinfo($filename, PATHINFO_FILENAME) ?: $filename]));
		return ['title' => mb_substr($title, 0, 200, 'UTF-8'), 'filename' => $filename, 'system' => Application_Service_Documents::system($filename)];
	}

	// Why named() refuses a path: its file name (missing or longer than 255 characters) or the folders around it.
	private static function refused(string $path): string
	{
		$name = trim((string)strrchr('/' . str_replace('\\', '/', trim($path)), '/'), '/ ');
		return $name === '' || mb_strlen($name, 'UTF-8') > 255 ? 'name' : 'path';
	}

	// The own file of the record with this title and file name (its newest version not withdrawn): document, use, content.
	private function own(string $title, string $filename): ?array
	{
		$client = $this->owner();
		$same = $this->db->fetchRow('SELECT d.id AS document, u.id AS use_id FROM librarydocument d JOIN libraryuse u ON u.clientid = d.clientid AND u.documentid = d.id AND u.recordclientid = d.clientid AND u.record = d.record AND u.recordid = d.recordid'
			. ' JOIN libraryversion v ON v.clientid = d.clientid AND v.knowledgeid = d.id WHERE d.clientid = ? AND d.record = ? AND d.recordid = ? AND d.title = ? AND v.filename = ? AND v.withdrawn IS NULL ORDER BY v.id DESC LIMIT 1',
			[$client, $this->record(), $this->recordId, $title, $filename]);
		if (!$same) return null;
		$newest = $this->db->fetchRow('SELECT id, sha256 FROM libraryversion WHERE clientid = ? AND knowledgeid = ? ORDER BY id DESC LIMIT 1', [$client, (int)$same['document']]);
		return ['document' => (int)$same['document'], 'use' => (int)$same['use_id'], 'version' => (int)$newest['id'], 'sha' => $newest['sha256']];
	}

	/**
	 * What uploading chosen files (path as named() takes it, size, SHA-256 or '' when the browser could not tell) would
	 * do, before anything is sent, as Application_Service_Documents::preview(): new, version (an own file of this name),
	 * unchanged (this content is that file's newest version: not sent), unclear twice (the same content twice in the
	 * choice: taken once; same: the entry it follows) or skipped (name, path, system, type, empty, size: not sent).
	 * @param array<int, array{path: string, size: int, sha: string}> $entries
	 * @return array<int, array{state: string, reason: string, take: bool, where: string, same: ?int}>
	 */
	public function preview(array $entries): array
	{
		if (!$this->may('upload')) throw new RuntimeException('DOCSTORE_DENIED', 403);
		$seen = $first = $result = [];
		foreach ($entries as $index => $entry) {
			$skip = static fn(string $reason): array => ['state' => 'skipped', 'reason' => $reason, 'take' => false, 'where' => '', 'same' => null];
			$path = is_string($entry['path'] ?? null) ? $entry['path'] : '';
			$named = self::named($path);
			$size = is_int($entry['size'] ?? null) ? $entry['size'] : -1;
			$sha = is_string($entry['sha'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $entry['sha']) ? $entry['sha'] : '';
			if ($named === null) $result[$index] = $skip(self::refused($path));
			elseif ($named['system']) $result[$index] = $skip('system');
			elseif (Mail_Service_Text::named($named['filename']) === null) $result[$index] = $skip('type');
			elseif ($size <= 0) $result[$index] = $skip('empty');
			elseif ($size > Mail_Service_Text::SIZE) $result[$index] = $skip('size');
			elseif ($sha !== '' && isset($seen[$sha])) $result[$index] = ['state' => 'unclear', 'reason' => 'twice', 'take' => false, 'where' => $seen[$sha], 'same' => $first[$sha]];
			else {
				if ($sha !== '') { $seen[$sha] = $path; $first[$sha] = $index; }
				$own = $this->own($named['title'], $named['filename']);
				$result[$index] = $own && $sha !== '' && $own['sha'] === $sha ? ['state' => 'unchanged', 'reason' => '', 'take' => false, 'where' => '', 'same' => null]
					: ['state' => $own ? 'version' : 'new', 'reason' => '', 'take' => true, 'where' => '', 'same' => null];
			}
		}
		return $result;
	}

	/**
	 * Keeps a file as an own file of the record ($path: its name, or its path in a chosen folder, see named()): as the
	 * next version of the own file with the same title and name, else as a new one; the same content as that file's
	 * newest version changes nothing. Content is stored once per tenant. The library and its rights stay untouched.
	 * $message: the email the file was taken from, kept with a new version only when it is one of the record's tenant this
	 * user may read now; only its ID, nothing else of it. The file stays when the message is removed later.
	 * @return array{result: string, use: int, version: int, status: string}|array{result: string, reason: string}
	 * @throws RuntimeException DOCSTORE_DENIED (403), DOCSTORE_STORAGE, DOCSTORE_DATABASE
	 */
	public function upload(string $path, string $contenttype, string $bytes, ?int $message = null): array
	{
		if (!$this->may('upload')) throw new RuntimeException('DOCSTORE_DENIED', 403);
		$named = self::named($path);
		if ($named === null) return ['result' => 'skipped', 'reason' => self::refused($path)];
		if ($named['system']) return ['result' => 'skipped', 'reason' => 'system'];
		$filename = $named['filename'];
		$format = Mail_Service_Text::format($filename, $contenttype, $bytes);
		if (isset($format['reason'])) return ['result' => 'skipped', 'reason' => $format['reason']];
		$client = $this->owner();
		if ($message !== null && ((DEEC_Mail_Access::context()[0] ?? null) !== $client || !(new Mail_Service_Links())->sources([$message]))) $message = null;
		$sha = hash('sha256', $bytes);
		$text = Mail_Service_Text::extract($format['kind'], $bytes);
		try { DEEC_Storage::write(Application_Service_DocumentStorage::place($client, $sha), $bytes, $sha); }
		catch (RuntimeException $exception) { throw new RuntimeException('DOCSTORE_STORAGE', 0, $exception); }
		$this->db->beginTransaction();
		try {
			$now = gmdate('Y-m-d H:i:s');
			// Uploads to the same record wait for each other: one title and name is one file of the record.
			$this->db->fetchCol('SELECT id FROM librarydocument WHERE clientid = ? AND record = ? AND recordid = ? FOR UPDATE', [$client, $this->record(), $this->recordId]);
			$same = $this->own($named['title'], $filename);
			if ($same && $same['sha'] === $sha) {
				$this->db->commit();
				return ['result' => 'unchanged', 'use' => $same['use'], 'version' => $same['version'], 'status' => $text['status']];
			}
			if ($same) {
				$document = $same['document'];
				$use = $same['use'];
			} else {
				$this->db->insert('librarydocument', ['clientid' => $client, 'title' => $named['title'], 'record' => $this->record(), 'recordid' => $this->recordId, 'created' => $now, 'createdby' => $this->userId]);
				$document = (int)$this->db->lastInsertId();
				$this->db->insert('libraryuse', ['clientid' => $client, 'documentid' => $document, 'recordclientid' => $client, 'record' => $this->record(), 'recordid' => $this->recordId, 'created' => $now, 'createdby' => $this->userId]);
				$use = (int)$this->db->lastInsertId();
			}
			Application_Service_DocumentStorage::content($this->db, $client, $sha, strlen($bytes), $contenttype, $now);
			$this->db->insert('libraryversion', ['clientid' => $client, 'knowledgeid' => $document, 'filename' => $filename, 'contenttype' => Mail_Service_Text::FORMATS[$format['kind']][0], 'size' => strlen($bytes), 'sha256' => $sha,
				'status' => $text['status'], 'pages' => count($text['pages']), 'missing' => $text['missing'] ? implode(',', $text['missing']) : null, 'more' => (int)$text['more'],
				'created' => $now, 'createdby' => $this->userId, 'modified' => $now, 'modifiedby' => $this->userId, 'mailmessageid' => $message]);
			$version = (int)$this->db->lastInsertId();
			Mail_Service_Knowledge::storePassages($this->db, $client, $version, $text);
			$this->db->insert('librarylog', ['clientid' => $client, 'fileid' => $version, 'knowledgeid' => $document, 'action' => 'uploaded', 'actor' => $this->userId, 'created' => $now]);
			$this->db->commit();
			return ['result' => $same ? 'version' : 'added', 'use' => $use, 'version' => $version, 'status' => $text['status']];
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
		if (!in_array($this->record(), self::REMOVED_PER_DOCUMENT, true) && !$this->may('delete')) throw new RuntimeException('DOCSTORE_DENIED', 403);
		$use = $this->uses($useId)[0] ?? null;
		if (!$use || $this->item($use) === null) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		if (!$this->removable($use)) throw new RuntimeException('DOCSTORE_DENIED', 403);
		$client = (int)$use['clientid'];
		$now = gmdate('Y-m-d H:i:s');
		// Within a caller's transaction (through()) the removal is part of it.
		$own = !$this->db->getConnection()->inTransaction();
		if ($own) $this->db->beginTransaction();
		try {
			if ($use['own'] !== null) {
				$this->db->query('UPDATE libraryversion SET withdrawn = ?, revision = revision + 1, modified = ?, modifiedby = ? WHERE clientid = ? AND knowledgeid = ? AND withdrawn IS NULL',
					[$now, $now, $this->userId, $client, (int)$use['documentid']]);
				$this->db->insert('librarylog', ['clientid' => $client, 'knowledgeid' => (int)$use['documentid'], 'action' => 'withdrawn', 'actor' => $this->userId, 'created' => $now]);
			} else {
				// The library document stays as it is; its log says that it was taken off a record and by whom.
				$this->db->insert('librarylog', ['clientid' => $client, 'knowledgeid' => (int)$use['documentid'], 'action' => 'unlinked', 'actor' => $this->userId, 'created' => $now]);
			}
			$this->db->delete('libraryuse', ['id = ?' => $useId, 'clientid = ?' => $client]);
			if ($own) $this->db->commit();
			return $use['own'] !== null ? 'withdrawn' : 'removed';
		} catch (Throwable $exception) {
			if ($own && $this->db->getConnection()->inTransaction()) $this->db->rollBack();
			throw $exception;
		}
	}
}
