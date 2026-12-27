<?php

/**
 * The tenant's documents ("Unterlagen"): one private store of originals and their versions (librarydocument,
 * libraryversion; the company knowledge of Mail_Service_Knowledge is the same stock) in folders
 * (libraryfolder). A document can lie in several folders (libraryplace) without being copied, and the same
 * content is stored once per tenant. This class is also the one check of who may see and use a document: the folder
 * view, search, excerpts, downloads, selection, suggestions, takes and sending all ask rights().
 *
 * A function of the tenant of its own, for every module: it needs neither a mailbox nor the AI. Roles exist in the user's
 * home tenant only (role(): no parent or child tenant and no tenant switching): managers (active administrators and
 * users with the permission default/documents edit) read and manage everything, staff (permission default/documents
 * view) read what is decided for staff. The company knowledge from before folders keeps its reach: its documents decided
 * for everyone with access to email ('email', not to be set anew) are read by those users as before, as long as no
 * folder forbids it; such users have no page of their own (page()). Folders, documents and versions decide four things, each yes, no or left open: who reads (managers or staff),
 * customer answers, the external AI and sending the whole file. A decision holds when one level allows it and no level
 * forbids it. Folders pass theirs on to everything inside; a document in several folders gets the strictest of them,
 * so a second place never adds a right its folder does not allow. Customer answers need readable text, the external
 * AI also customer answers, sending a valid version; a withdrawn version is kept for the record only. Every change of
 * a decision or a place counts up the revision of the versions it touches, so suggestions, drafts and forms showing
 * the earlier state are refused, also when the change is undone at once. Moving or placing that would allow more than
 * before is done only once confirmed.
 */
final class Application_Service_Documents
{
	public const DECISIONS = ['readers', 'answers', 'external', 'send'];
	public const READERS = ['managers', 'staff'];
	public const DOCTYPES = ['datasheet', 'manual', 'certificate', 'conformity', 'energylabel', 'spareparts', 'pricelist', 'drawing', 'other'];
	// The facts a download states besides its file (media type download): kind, language, revision and validity.
	public const DOWNLOAD_FACTS = ['doctype', 'language', 'revision', 'validfrom', 'validuntil'];
	public const DETAILS = ['manufacturer', 'model', 'itemnumber', 'doctype'];
	public const NAME = 120;
	public const DETAIL = 100;
	public const DEPTH = 12;
	public const RESULTS = 50;
	// The migration that creates the tables of the documents.
	public const MIGRATION = '1.1.9-1.2.0/035-document-library.sql';
	// Words in names of files and folders that tell the kind of a document.
	private const KINDS = ['datasheet' => '(?:daten|produkt|technisches\s?)blatt|datasheet|data\s?sheet|spec(?:ification)?s?', 'manual' => '(?:montage|bedienungs|betriebs|installations|gebrauchs)?anleitung|handbuch|manual|instructions?',
		'certificate' => 'zertifikat|zulassung|certificate', 'conformity' => 'konformit\w*|declaration(?:\s?of\s?conformity)?',
		'energylabel' => 'energie\s?(?:label|etikett)\w*|energy\s?label\w*', 'spareparts' => 'ersatzteil\w*|spare\s?parts?', 'pricelist' => 'preisliste|preise|price\s?list|prices',
		'drawing' => 'zeichnung|ma(?:ß|ss)blatt|drawing|dimensions'];

	private ?string $role;
	// Whether the user reads the documents released before for everyone with access to email.
	private bool $mail;
	private ?array $state = null;
	private ?array $rights = null;
	// What evaluate() gives for the state, the current versions and the folders this user sees, kept per state.
	private ?array $decided = null;
	private ?array $current = null;
	private ?array $visible = null;
	// The time of the change running (change()); a change called within it is part of it.
	private ?string $now = null;

	public function __construct(private Zend_Db_Adapter_Abstract $db, private int $clientId, private int $userId)
	{
		$this->role = self::role($db, $clientId, $userId);
		$this->mail = $this->role === 'mail' || $this->role === 'staff' && Mail_Service_Knowledge::reader($db, $clientId, $userId);
	}

	/** The documents for the user of the request in the home tenant (DEEC_Permission::home()), or null. */
	// The checked facts of a download from their texts, for the media tab and the product data import alike: a kind of
	// DOCTYPES, a language among $languages (code => name, the tenant's), a revision of at most 64 characters and the
	// validity as real dates YYYY-MM-DD with its end not before its start. An empty or missing text is null. A refusal is
	// a DomainException with its text key.
	public static function downloadFacts(array $values, array $languages): array
	{
		$facts = [];
		foreach (self::DOWNLOAD_FACTS as $field) {
			$value = $values[$field] ?? '';
			if (!is_string($value)) throw new DomainException('MESSAGES_INVALID_REQUEST');
			$facts[$field] = trim($value) === '' ? null : trim($value);
		}
		if ($facts['doctype'] !== null && !in_array($facts['doctype'], self::DOCTYPES, true)
			|| $facts['language'] !== null && !array_key_exists($facts['language'], $languages)
			|| $facts['revision'] !== null && mb_strlen($facts['revision']) > 64) throw new DomainException('MESSAGES_INVALID_REQUEST');
		foreach (['validfrom', 'validuntil'] as $field) {
			$date = $facts[$field] === null ? null : DateTime::createFromFormat('!Y-m-d', $facts[$field]);
			if ($date === false || $date && $date->format('Y-m-d') !== $facts[$field]) throw new DomainException('MESSAGES_MEDIA_DATE_INVALID');
		}
		if ($facts['validfrom'] !== null && $facts['validuntil'] !== null && $facts['validuntil'] < $facts['validfrom']) throw new DomainException('MESSAGES_MEDIA_VALIDITY_ORDER');
		return $facts;
	}

	public static function home(): ?self
	{
		$context = DEEC_Permission::home();
		return $context ? new self(DEEC_Database::adapter(), ...$context) : null;
	}

	/**
	 * Whether $exception reports a missing table of the documents while their migration is still pending: neither run
	 * nor covered by a snapshot from 1.2.0 on in the migration history (no history: nothing has run). The documents are
	 * unavailable until the update then; any other failure, also a missing table after the migration, stays an error.
	 */
	public static function pending(Throwable $exception): bool
	{
		$missing = static fn(Throwable $error) => str_contains($error->getMessage(), '42S02');
		for ($cause = $exception; $cause && !($missing($cause) && preg_match('/\blibrary[a-z]*\b/', $cause->getMessage())); $cause = $cause->getPrevious());
		if (!$cause) return false;
		try {
			$done = DEEC_Database::adapter()->fetchCol("SELECT migration_id FROM dewawi_schema_migration WHERE status = 'completed' AND (migration_id = ? OR migration_id LIKE 'snapshot/%')", [self::MIGRATION]);
		} catch (Zend_Db_Exception $error) {
			return $missing($error);
		}
		foreach ($done as $id) if ($id === self::MIGRATION || version_compare(substr($id, strlen('snapshot/')), '1.2.0', '>=')) return false;
		return true;
	}

	/** The connection of the documents (DEEC_Database): one per request, also for changes of several tables. */
	public function db(): Zend_Db_Adapter_Abstract { return $this->db; }

	/**
	 * The role of a user in a tenant: manager (an active administrator of it or permission default/documents edit), staff
	 * (permission default/documents view), mail (none of them, but access to email: the earlier company knowledge only)
	 * or null. Only the tenant the account belongs to; access through another tenant gives none.
	 */
	public static function role(Zend_Db_Adapter_Abstract $db, int $clientId, int $userId): ?string
	{
		$user = $db->fetchRow('SELECT u.admin, p.`default` AS permissions FROM user u LEFT JOIN permission p ON p.userid = u.id AND p.clientid = u.clientid AND p.deleted = 0'
			. ' WHERE u.id = ? AND u.clientid = ? AND u.activated = 1 AND u.deleted = 0 ORDER BY p.id DESC LIMIT 1', [$userId, $clientId]);
		if (!$user) return null;
		if ((int)$user['admin'] === 1) return 'manager';
		$permissions = json_decode((string)$user['permissions'], true);
		$granted = is_array($permissions) && is_array($permissions['documents'] ?? null) ? $permissions['documents'] : [];
		if (in_array('edit', $granted, true)) return 'manager';
		if (in_array('view', $granted, true)) return 'staff';
		return Mail_Service_Knowledge::reader($db, $clientId, $userId) ? 'mail' : null;
	}

	public function manager(): bool { return $this->role === 'manager'; }

	// Whether the user may read any document (also only the earlier company knowledge, from the message pages).
	public function reader(): bool { return $this->role !== null; }

	// Whether the user works with the documents page: managers and staff.
	public function page(): bool { return $this->role === 'manager' || $this->role === 'staff'; }

	public function clientId(): int { return $this->clientId; }

	public function userId(): int { return $this->userId; }

	private function manage(): void
	{
		if (!$this->manager()) throw new RuntimeException('DOCSTORE_DENIED', 403);
	}

	// Folders, places, documents and versions of the tenant, read once per change.
	private function state(): array
	{
		if ($this->state !== null) return $this->state;
		$keyed = static function (array $rows): array { $keyed = []; foreach ($rows as $row) $keyed[(int)$row['id']] = $row; return $keyed; };
		$places = [];
		foreach ($this->db->fetchAll('SELECT knowledgeid, folderid FROM libraryplace WHERE clientid = ? ORDER BY id', [$this->clientId]) as $row) $places[(int)$row['knowledgeid']][] = (int)$row['folderid'];
		$state = [
			'folders' => $keyed($this->db->fetchAll('SELECT id, parentid, name, readers, answers, external, send FROM libraryfolder WHERE clientid = ? ORDER BY name, id', [$this->clientId])),
			'places' => $places,
			'documents' => $keyed($this->db->fetchAll('SELECT id, title, readers, answers, external, send, manufacturer, model, itemnumber, doctype, unclear, created FROM librarydocument WHERE clientid = ? AND record IS NULL ORDER BY title, id', [$this->clientId])),
			'versions' => $keyed($this->db->fetchAll('SELECT id, knowledgeid, label, language, validfrom, validuntil, filename, contenttype, size, sha256, status, pages, missing, more, audience, external, send, withdrawn, revision, created'
				. ' FROM libraryversion WHERE clientid = ? AND knowledgeid IN (SELECT id FROM librarydocument WHERE clientid = ? AND record IS NULL) ORDER BY id DESC', [$this->clientId, $this->clientId])),
			'byDocument' => [],
		];
		// The versions of each document, newest first.
		foreach ($state['versions'] as $id => $version) $state['byDocument'][(int)$version['knowledgeid']][] = $id;
		return $this->state = $state;
	}

	private function forget(): void
	{
		$this->state = $this->rights = $this->decided = $this->current = $this->visible = null;
	}

	private function decided(): array
	{
		return $this->decided ??= self::evaluate($this->state());
	}

	// The folders from the top down to $id.
	private static function chain(array $folders, int $id): array
	{
		$chain = [];
		while (isset($folders[$id]) && !isset($chain[$id]) && count($chain) < 64) {
			$chain[$id] = $folders[$id];
			$id = (int)$folders[$id]['parentid'];
		}
		return array_reverse($chain, true);
	}

	// A level's decision as 1 (allows), 0 (forbids) or null (open).
	private static function value(string $decision, $value): ?int
	{
		if ($value === null || $value === '') return null;
		// The earlier release for everyone with access to email decides nothing for staff (see evaluate()).
		if ($decision === 'readers') return $value === 'staff' ? 1 : ($value === 'email' ? null : 0);
		if ($decision === 'answers' && !is_numeric($value)) return $value === 'customer' ? 1 : 0;
		return (int)$value === 1 ? 1 : 0;
	}

	private static function allowed(array $values): bool
	{
		return !in_array(0, $values, true) && in_array(1, $values, true);
	}

	/**
	 * What the decisions allow staff, independent of a user: per document whether staff read it, per version the four
	 * decisions (readers, answers, external, send), per folder whether staff read it; mail: per document whether the
	 * users with access to email read it (its own decision is the earlier release for them and no folder forbids it).
	 * @return array{documents: array<int, bool>, versions: array<int, array<string, bool>>, folders: array<int, bool>, mail: array<int, bool>}
	 */
	private static function evaluate(array $state): array
	{
		$result = ['documents' => [], 'versions' => [], 'folders' => [], 'mail' => []];
		$chains = $levels = [];
		foreach ($state['folders'] as $id => $folder) {
			$chains[$id] = self::chain($state['folders'], $id);
			$result['folders'][$id] = self::allowed(array_map(static fn(array $row) => self::value('readers', $row['readers']), $chains[$id]));
		}
		foreach ($state['documents'] as $id => $document) {
			$levels[$id] = [$document];
			foreach ($state['places'][$id] ?? [] as $folder) foreach ($chains[$folder] ?? [] as $row) $levels[$id][] = $row;
			$readers = array_map(static fn(array $row) => self::value('readers', $row['readers']), $levels[$id]);
			$result['documents'][$id] = self::allowed($readers);
			$result['mail'][$id] = $document['readers'] === 'email' && !in_array(0, $readers, true);
		}
		foreach ($state['versions'] as $id => $version) {
			$document = (int)$version['knowledgeid'];
			$row = ['readers' => $result['documents'][$document] ?? false];
			foreach (['answers', 'external', 'send'] as $decision) {
				$values = array_map(static fn(array $level) => self::value($decision, $level[$decision]), $levels[$document] ?? []);
				$values[] = self::value($decision, $decision === 'answers' ? $version['audience'] : $version[$decision]);
				$row[$decision] = self::allowed($values);
			}
			$result['versions'][$id] = $row;
		}
		return $result;
	}

	/**
	 * What this user may do with each version of the tenant: read it, use it for customer answers (released, readable
	 * and not withdrawn), pass excerpts to the external AI (also), send it as a file (released, valid today and not
	 * withdrawn); valid: whether today is within its validity. Nothing without a role.
	 * @return array<int, array{read: bool, answers: bool, external: bool, send: bool, valid: bool}>
	 */
	public function rights(): array
	{
		if ($this->rights !== null) return $this->rights;
		$state = $this->state();
		$decided = $this->decided();
		$today = gmdate('Y-m-d');
		$rights = [];
		foreach ($decided['versions'] as $id => $row) {
			$version = $state['versions'][$id];
			$read = $this->readsDocument((int)$version['knowledgeid']);
			$live = $version['withdrawn'] === null;
			$valid = ($version['validfrom'] === null || $version['validfrom'] <= $today) && ($version['validuntil'] === null || $version['validuntil'] >= $today);
			$answers = $read && $live && $row['answers'] && in_array($version['status'], Mail_Service_Knowledge::READABLE, true);
			$rights[$id] = ['read' => $read, 'answers' => $answers, 'external' => $answers && $row['external'], 'send' => $read && $live && $valid && $row['send'], 'valid' => $valid];
		}
		return $this->rights = $rights;
	}

	/** Per document who reads it besides managers: staff, email (the earlier release) or managers (nobody else). @return array<int, string> */
	public function reach(): array
	{
		$decided = $this->decided();
		$reach = [];
		foreach ($decided['documents'] as $id => $staff) $reach[$id] = $staff ? 'staff' : ($decided['mail'][$id] ? 'email' : 'managers');
		return $reach;
	}

	// Whether this user reads a document, and a folder (staff also the folders on the way to a document they read).
	private function readsDocument(int $id): bool
	{
		if (!isset($this->state()['documents'][$id])) return false;
		$decided = $this->decided();
		return $this->role === 'manager' || $this->role === 'staff' && $decided['documents'][$id] || $this->mail && $decided['mail'][$id];
	}

	/** Whether this user reads a document. */
	public function reads(int $id): bool { return $this->readsDocument($id); }

	/** Ids of the folders this user sees. @return array<int, true> */
	private function visibleFolders(): array
	{
		return $this->visible ??= $this->findVisible();
	}

	private function findVisible(): array
	{
		$state = $this->state();
		if ($this->role === 'manager') return array_fill_keys(array_keys($state['folders']), true);
		if ($this->role !== 'staff') return [];
		$visible = array_filter($this->decided()['folders']);
		foreach ($state['places'] as $document => $folders) {
			if (!$this->readsDocument($document)) continue;
			foreach ($folders as $folder) foreach (array_keys(self::chain($state['folders'], $folder)) as $id) $visible[$id] = true;
		}
		return array_map(static fn() => true, $visible);
	}

	/** The path of a folder as names from the top, as far as this user sees it. @return string[] */
	private function path(int $folder, array $visible): array
	{
		$names = [];
		foreach (self::chain($this->state()['folders'], $folder) as $id => $row) if (isset($visible[$id])) $names[] = $row['name'];
		return $names;
	}

	/** The folder tree this user sees, each folder with its children and the number of documents in it the user reads. */
	public function tree(): array
	{
		if (!$this->page()) return [];
		$state = $this->state();
		$visible = $this->visibleFolders();
		$counts = [];
		foreach ($state['places'] as $document => $folders) if ($this->readsDocument($document)) foreach ($folders as $folder) $counts[$folder] = ($counts[$folder] ?? 0) + 1;
		$children = [];
		foreach ($state['folders'] as $id => $folder) if (isset($visible[$id])) $children[(int)$folder['parentid']][] = $id;
		$build = function (int $parent, int $depth) use (&$build, $children, $state, $counts): array {
			$nodes = [];
			foreach ($children[$parent] ?? [] as $id) $nodes[] = ['id' => $id, 'name' => $state['folders'][$id]['name'], 'count' => $counts[$id] ?? 0, 'children' => $depth < 64 ? $build($id, $depth + 1) : []];
			return $nodes;
		};
		return $build(0, 0);
	}

	/** The number of documents without a folder this user reads (the stock from before folders). */
	public function unplaced(): int
	{
		$state = $this->state();
		return count(array_filter(array_keys($state['documents']), fn(int $id) => !isset($state['places'][$id]) && $this->readsDocument($id)));
	}

	/**
	 * A folder for the page (null: the top, 0: the documents without a folder): its path, the folders in it and its
	 * documents this user reads; for managers also its decisions, where each comes from and what they reach.
	 * @throws RuntimeException 404 for a folder the user does not see
	 */
	public function folder(?int $id): array
	{
		if (!$this->page()) throw new RuntimeException('DOCSTORE_DENIED', 403);
		$state = $this->state();
		$visible = $this->visibleFolders();
		if ($id && !isset($visible[$id])) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		$folders = [];
		if ($id !== 0) foreach ($state['folders'] as $folderId => $folder) if ((int)$folder['parentid'] === (int)$id && isset($visible[$folderId])) $folders[] = ['id' => $folderId, 'name' => $folder['name']];
		$documents = [];
		foreach ($state['documents'] as $documentId => $document) {
			$places = $state['places'][$documentId] ?? [];
			if (($id === 0 ? $places : !in_array((int)$id, $places, true)) || !$this->readsDocument($documentId)) continue;
			$documents[] = $this->summary($documentId);
		}
		$result = ['folder' => $id ? ['id' => $id, 'name' => $state['folders'][$id]['name'], 'parentid' => (int)$state['folders'][$id]['parentid'] ?: null] : null,
			'path' => $id ? array_map(static fn(array $row) => ['id' => (int)$row['id'], 'name' => $row['name']], array_values(array_intersect_key(self::chain($state['folders'], $id), $visible))) : [],
			'folders' => $folders, 'documents' => $documents, 'rules' => null, 'scope' => null];
		if ($id && $this->manager()) {
			$result['rules'] = $this->rules($id);
			$result['scope'] = $this->scope($id);
		}
		return $result;
	}

	/**
	 * Per decision what a folder decides itself (own: null, 0 or 1), what it gets from above (inherited, with the
	 * folder it comes from) and what holds for new files put into it (effective).
	 */
	private function rules(int $id): array
	{
		$chain = self::chain($this->state()['folders'], $id);
		$rules = [];
		foreach (self::DECISIONS as $decision) {
			$inherited = null;
			$from = null;
			$values = [];
			foreach ($chain as $folderId => $row) {
				$value = self::value($decision, $row[$decision]);
				$values[] = $value;
				if ($folderId !== $id && $value !== null && $inherited !== 0) { $inherited = $value; $from = $row['name']; }
			}
			$rules[$decision] = ['own' => self::value($decision, $chain[$id][$decision]), 'inherited' => $inherited, 'from' => $from, 'effective' => self::allowed($values)];
		}
		// Answers and the external AI also need what comes before them.
		$rules['external']['effective'] = $rules['external']['effective'] && $rules['answers']['effective'];
		return $rules;
	}

	/**
	 * What a folder's decisions reach: the documents and folders in it (also deeper) and per decision how many current
	 * versions stay excluded although the folder allows it (stricter decisions below or of their own).
	 */
	private function scope(int $id): array
	{
		$state = $this->state();
		$folders = $this->subtree($id);
		$documents = $this->documentsIn($folders);
		$decided = $this->decided();
		$own = $this->rules($id);
		$exceptions = array_fill_keys(self::DECISIONS, 0);
		foreach ($documents as $document) {
			if ($own['readers']['effective'] && !$decided['documents'][$document]) $exceptions['readers']++;
			foreach (['answers', 'external', 'send'] as $decision) {
				if (!$own[$decision]['effective']) continue;
				foreach ($state['byDocument'][$document] ?? [] as $versionId) {
					if ($state['versions'][$versionId]['withdrawn'] === null && !$decided['versions'][$versionId][$decision]) { $exceptions[$decision]++; break; }
				}
			}
		}
		return ['documents' => count($documents), 'folders' => count($folders) - 1, 'exceptions' => $exceptions];
	}

	/** A folder and every folder inside it. @return int[] */
	private function subtree(int $id): array
	{
		$state = $this->state();
		$ids = [$id];
		for ($index = 0; $index < count($ids) && $index < 10000; $index++) {
			foreach ($state['folders'] as $folderId => $folder) if ((int)$folder['parentid'] === $ids[$index] && !in_array($folderId, $ids, true)) $ids[] = $folderId;
		}
		return $ids;
	}

	/** The documents placed in any of the folders. @return int[] */
	private function documentsIn(array $folders): array
	{
		$ids = [];
		foreach ($this->state()['places'] as $document => $places) if (array_intersect($places, $folders)) $ids[] = $document;
		return $ids;
	}

	/**
	 * A document as lists show it: its details, the version to show (the one answers use, else the newest not withdrawn,
	 * else the newest) with what this user may do with it, the number of versions and where it lies.
	 */
	private function summary(int $id): array
	{
		$state = $this->state();
		$rights = $this->rights();
		$current = array_flip($this->current());
		$versions = array_intersect_key($state['versions'], array_flip($state['byDocument'][$id] ?? []));
		$shown = null;
		foreach ($versions as $versionId => $version) if (isset($current[$versionId])) { $shown = $versionId; break; }
		if ($shown === null) foreach ($versions as $versionId => $version) if ($version['withdrawn'] === null) { $shown = $versionId; break; }
		$shown ??= array_key_first($versions);
		$visible = $this->visibleFolders();
		$document = $state['documents'][$id];
		return ['id' => $id, 'title' => $document['title'], 'manufacturer' => $document['manufacturer'], 'model' => $document['model'], 'itemnumber' => $document['itemnumber'], 'doctype' => $document['doctype'],
			'unclear' => $document['unclear'] === '' ? [] : explode(',', $document['unclear']), 'readers' => $document['readers'], 'staff' => $this->decided()['documents'][$id] ?? false,
			'version' => $shown === null ? null : $state['versions'][$shown] + ['rights' => $rights[$shown], 'current' => isset($current[$shown])], 'versions' => count($versions),
			'places' => array_values(array_filter(array_map(fn(int $folder) => isset($visible[$folder]) ? ['id' => $folder, 'path' => $this->path($folder, $visible)] : null, $state['places'][$id] ?? []))),
			// Read by everyone with access to email through the earlier release.
			'legacy' => $this->decided()['mail'][$id] ?? false];
	}

	/**
	 * A document with all its versions (also withdrawn ones, for the record), each with what this user may do with it,
	 * its places and, for managers, its own decisions and last changes.
	 * @throws RuntimeException 404 when the user does not read it
	 */
	public function document(int $id): array
	{
		if (!$this->readsDocument($id)) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		$state = $this->state();
		$rights = $this->rights();
		$current = array_flip($this->current());
		$versions = [];
		foreach ($state['byDocument'][$id] ?? [] as $versionId) $versions[] = $state['versions'][$versionId] + ['rights' => $rights[$versionId], 'current' => isset($current[$versionId])];
		$log = $this->manager() ? $this->db->fetchAll('SELECT l.action, l.created, l.fileid, u.name FROM librarylog l LEFT JOIN user u ON u.id = l.actor AND u.clientid = l.clientid'
			. ' WHERE l.clientid = ? AND (l.knowledgeid = ? OR l.fileid IN (SELECT id FROM libraryversion WHERE clientid = ? AND knowledgeid = ?)) ORDER BY l.id DESC LIMIT 20', [$this->clientId, $id, $this->clientId, $id]) : [];
		return $this->summary($id) + ['all' => $versions, 'log' => $log, 'own' => array_map(fn(string $decision) => self::value($decision, $state['documents'][$id][$decision]), array_combine(self::DECISIONS, self::DECISIONS))];
	}

	/** A document this user reads as listed, with all its versions newest first, each with its rights; null otherwise. */
	public function entry(int $id): ?array
	{
		if (!$this->readsDocument($id)) return null;
		$state = $this->state();
		$rights = $this->rights();
		return $this->summary($id) + ['all' => array_map(static fn(int $version) => $state['versions'][$version] + ['rights' => $rights[$version]], $state['byDocument'][$id] ?? [])];
	}

	/**
	 * The text of a version page by page as read locally, for a user who reads it.
	 * @return array<int, array{page: int, text: string}>
	 * @throws RuntimeException 404
	 */
	public function pages(int $fileId): array
	{
		if (empty($this->rights()[$fileId]['read'])) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		return array_map(static fn(array $row) => ['page' => (int)$row['page'], 'text' => $row['text']],
			$this->db->fetchAll('SELECT page, text FROM librarypassage WHERE clientid = ? AND fileid = ? ORDER BY page', [$this->clientId, $fileId]));
	}

	/**
	 * The original file of a version for a user who reads it, checked against its size and SHA-256.
	 * @return array{filename: string, contenttype: string, content: string}
	 * @throws RuntimeException 404
	 */
	public function file(int $fileId): array
	{
		if (empty($this->rights()[$fileId]['read'])) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		$row = $this->state()['versions'][$fileId];
		return ['filename' => $row['filename'], 'contenttype' => $row['contenttype'],
			'content' => Application_Service_DocumentStorage::read($this->clientId, $row['sha256'], (int)$row['size'])];
	}

	/**
	 * Whether this user may send a version as an email attachment now and, if not, why. States in this order: gone (no
	 * such version for this user: never says whether it exists), withdrawn, invalid (not valid today), blocked (not
	 * released for sending), type (the mail rules refuse its name, type or size: DEEC_Emailattachment), superseded (a
	 * newer valid version of the same document and language may be sent: replacement), changed (its decisions or places
	 * changed since $revision, the revision the author saw), defect (with $content: the stored bytes are missing or
	 * differ, or their type does not match the mail rules) and ok. With $content and state ok the bytes are returned.
	 * @return array{state: string, version: ?array, replacement: ?int, content: ?string}
	 */
	public function sendable(int $fileId, ?int $revision = null, bool $content = false): array
	{
		$state = $this->state();
		$rights = $this->rights()[$fileId] ?? null;
		$version = $rights && $rights['read'] ? $state['versions'][$fileId] : null;
		$result = static fn(string $name, ?int $replacement = null, ?string $bytes = null) => ['state' => $name, 'version' => $version, 'replacement' => $replacement, 'content' => $bytes];
		if ($version === null) return $result('gone');
		if ($version['withdrawn'] !== null) return $result('withdrawn');
		if (!$rights['valid']) return $result('invalid');
		if (!$rights['send']) return $result('blocked');
		if (!DEEC_Emailattachment::validName((string)$version['filename'], (int)$version['size'])) return $result('type');
		// The newest valid version of the same language that may be sent (the later start of validity, then the later version).
		$newest = $fileId;
		foreach ($state['byDocument'][(int)$version['knowledgeid']] ?? [] as $other) {
			$row = $state['versions'][$other];
			if ($other === $fileId || (string)$row['language'] !== (string)$version['language'] || !$this->rights()[$other]['send'] || !DEEC_Emailattachment::validName((string)$row['filename'], (int)$row['size'])) continue;
			if ([$row['validfrom'] ?? '', $other] > [$state['versions'][$newest]['validfrom'] ?? '', $newest]) $newest = $other;
		}
		if ($newest !== $fileId) return $result('superseded', $newest);
		if ($revision !== null && $revision !== (int)$version['revision']) return $result('changed');
		if (!$content) return $result('ok');
		try { $bytes = $this->file($fileId)['content']; } catch (Exception $exception) { return $result('defect'); }
		return DEEC_Emailattachment::validContent((string)$version['filename'], $bytes) ? $result('ok', null, $bytes) : $result('defect');
	}

	/** Ids of the versions answers use today for this user: per document the newest released, valid, readable one. @return int[] */
	public function current(): array
	{
		if ($this->current !== null) return $this->current;
		$rights = $this->rights();
		$candidates = [];
		foreach ($this->state()['versions'] as $id => $version) {
			if ($rights[$id]['answers'] && $rights[$id]['valid']) $candidates[] = [(int)$version['knowledgeid'], $version['validfrom'] ?? '1000-01-01', $id];
		}
		usort($candidates, static fn(array $a, array $b) => [$b[1], $b[2]] <=> [$a[1], $a[2]]);
		$ids = [];
		foreach ($candidates as [$document, , $id]) $ids[$document] ??= $id;
		return $this->current = array_values($ids);
	}

	/** The kinds of documents (datasheet, manual, …) a name or a text names. @return string[] */
	public static function kinds(string $text): array
	{
		$found = [];
		foreach (self::KINDS as $kind => $pattern) if (preg_match('/(?<!\p{L})(?:' . $pattern . ')(?!\p{L})/iu', str_replace(['_', '-'], ' ', $text))) $found[] = $kind;
		return $found;
	}

	/**
	 * The documents this user reads that belong to item numbers or products named somewhere (an email, an order), by
	 * their details: the same item number; without an item number, the manufacturer and model of a document with such an
	 * item number, or a model named as an item or product. With products only, the documents of each of their item
	 * numbers; ambiguous when they belong to more than one (which variant is meant is open). Each as entry().
	 * @param string[] $items @param string[] $products
	 * @return array{documents: array[], ambiguous: bool}
	 */
	public function related(array $items, array $products): array
	{
		$upper = static fn($value): string => mb_strtoupper(trim((string)$value), 'UTF-8');
		$items = array_map($upper, $items);
		$products = array_map($upper, $products);
		$documents = array_filter($this->state()['documents'], fn(array $document, int $id) => $this->readsDocument($id), ARRAY_FILTER_USE_BOTH);
		$models = [];
		foreach ($documents as $document) if (in_array($upper($document['itemnumber']), $items, true) && $upper($document['model']) !== '') $models[$upper($document['manufacturer']) . "\n" . $upper($document['model'])] = true;
		$found = $variants = [];
		foreach ($documents as $id => $document) {
			[$item, $model] = [$upper($document['itemnumber']), $upper($document['model'])];
			if ($item !== '' ? in_array($item, $items, true) : $model !== '' && (isset($models[$upper($document['manufacturer']) . "\n" . $model]) || in_array($model, $items, true) || in_array($model, $products, true))) $found[] = $id;
			elseif (!$items && $item !== '' && in_array($model, $products, true)) { $found[] = $id; $variants[$item] = true; }
		}
		return ['documents' => array_map(fn(int $id) => $this->entry($id), $found), 'ambiguous' => count($variants) > 1];
	}

	/**
	 * Search for staff (no AI call): documents this user reads whose title, details, file names, version or read text
	 * contain every word, with where they lie, their validity and version and where the text matched; documents found
	 * by their details first. Withdrawn versions are not searched.
	 */
	public function search(string $query): array
	{
		$query = trim(mb_substr(preg_replace('/\s+/u', ' ', $query) ?? '', 0, 100, 'UTF-8'));
		$words = array_slice(array_values(array_filter(explode(' ', $query), static fn(string $word) => mb_strlen($word, 'UTF-8') >= 2)), 0, 5);
		if (!$words || !$this->reader()) return [];
		$state = $this->state();
		$rights = $this->rights();
		$readable = array_keys(array_filter($rights, static fn(array $right) => $right['read']));
		$readable = array_values(array_filter($readable, static fn(int $id) => $state['versions'][$id]['withdrawn'] === null));
		if (!$readable) return [];
		$open = array_flip($readable);
		$found = [];
		$lower = static fn(string $text) => mb_strtolower($text, 'UTF-8');
		foreach ($state['documents'] as $id => $document) {
			$haystack = $document['title'] . ' ' . $document['manufacturer'] . ' ' . $document['model'] . ' ' . $document['itemnumber'];
			foreach ($state['byDocument'][$id] ?? [] as $versionId) if (isset($open[$versionId])) $haystack .= ' ' . $state['versions'][$versionId]['filename'] . ' ' . $state['versions'][$versionId]['label'];
			$haystack = $lower($haystack);
			if (!array_filter($words, static fn(string $word) => !str_contains($haystack, $lower($word))) && $this->readsDocument($id)) $found[$id] = ['details' => true, 'snippet' => '', 'page' => null];
		}
		$rows = $this->db->fetchAll('SELECT p.fileid, p.page, p.text, f.knowledgeid FROM librarypassage p JOIN libraryversion f ON f.id = p.fileid AND f.clientid = p.clientid'
			. ' WHERE p.clientid = ? AND p.fileid IN (' . implode(',', $readable) . ') AND ' . implode(' AND ', array_fill(0, count($words), '(p.terms LIKE ? OR p.text LIKE ?)')) . ' ORDER BY f.id DESC, p.page LIMIT 200',
			array_merge([$this->clientId], ...array_map(static fn(string $word) => ['% ' . addcslashes(mb_strtoupper($word, 'UTF-8'), '%_\\') . ' %', '%' . addcslashes($word, '%_\\') . '%'], $words)));
		foreach ($rows as $row) {
			$document = (int)$row['knowledgeid'];
			if (isset($found[$document]) && $found[$document]['snippet'] !== '') continue;
			$position = mb_stripos($row['text'], $words[0], 0, 'UTF-8');
			$found[$document] = ['details' => $found[$document]['details'] ?? false, 'snippet' => Mail_Service_Knowledge::snippet($row['text'], $position === false ? 0 : $position), 'page' => (int)$row['page']];
		}
		$hits = [];
		foreach ($found as $id => $match) $hits[] = $this->summary($id) + $match;
		usort($hits, static fn(array $a, array $b) => [$b['details'], $a['title'], $a['id']] <=> [$a['details'], $b['title'], $b['id']]);
		return array_slice($hits, 0, self::RESULTS);
	}

	// A name of a folder or detail: one line, without separators of paths; null when it is not acceptable.
	private static function clean(string $value, int $length): ?string
	{
		$value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
		if (!mb_check_encoding($value, 'UTF-8') || preg_match('/\p{Cc}|\p{Cf}/u', $value) || mb_strlen($value, 'UTF-8') > $length) return null;
		return $value;
	}

	private static function folderName(string $name): string
	{
		$name = self::clean($name, self::NAME);
		if ($name === null || $name === '' || $name === '.' || $name === '..' || preg_match('#[/\\\\]#', $name)) throw new DomainException('DOCSTORE_NAME');
		return $name;
	}

	// Refuses a name a folder next to it already has (also differing in case only).
	private function freeName(?int $parent, string $name, ?int $except = null): void
	{
		foreach ($this->state()['folders'] as $id => $folder) {
			if ($id !== $except && (int)$folder['parentid'] === (int)$parent && mb_strtolower($folder['name'], 'UTF-8') === mb_strtolower($name, 'UTF-8')) throw new DomainException('DOCSTORE_NAME_TAKEN');
		}
	}

	/** @throws RuntimeException DOCSTORE_NOT_FOUND (404) when $id is no folder of the tenant */
	public function folderExists(?int $id): void
	{
		if ($id !== null && !isset($this->state()['folders'][$id])) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
	}

	// Runs a change of a manager in one transaction; changes of folders and places of the tenant wait for each other. A
	// change called within another one is part of its transaction and is kept or undone with it.
	private function change(callable $change)
	{
		$this->manage();
		if ($this->now !== null) {
			try { return $change($this->now); } finally { $this->forget(); }
		}
		$this->db->beginTransaction();
		try {
			$this->db->fetchCol('SELECT id FROM libraryfolder WHERE clientid = ? FOR UPDATE', [$this->clientId]);
			$this->forget();
			$this->now = gmdate('Y-m-d H:i:s');
			$result = $change($this->now);
			$this->db->commit();
			return $result;
		} catch (Throwable $exception) {
			if ($this->db->getConnection()->inTransaction()) $this->db->rollBack();
			throw $exception;
		} finally {
			$this->now = null;
			$this->forget();
		}
	}

	/** Creates a folder in $parent (null: at the top). @return int its id */
	public function createFolder(?int $parent, string $name): int
	{
		return $this->change(function (string $now) use ($parent, $name): int {
			$name = self::folderName($name);
			$this->folderExists($parent);
			if ($parent !== null && count(self::chain($this->state()['folders'], $parent)) >= self::DEPTH) throw new DomainException('DOCSTORE_DEPTH');
			$this->freeName($parent, $name);
			$this->db->insert('libraryfolder', ['clientid' => $this->clientId, 'parentid' => $parent, 'name' => $name, 'created' => $now, 'createdby' => $this->userId, 'modified' => $now, 'modifiedby' => $this->userId]);
			$id = (int)$this->db->lastInsertId();
			$this->log('folder_created', $now, null, null, $id);
			return $id;
		});
	}

	public function renameFolder(int $id, string $name): void
	{
		$this->change(function (string $now) use ($id, $name): void {
			$name = self::folderName($name);
			$this->folderExists($id);
			$this->freeName((int)$this->state()['folders'][$id]['parentid'] ?: null, $name, $id);
			$this->db->update('libraryfolder', ['name' => $name, 'modified' => $now, 'modifiedby' => $this->userId], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
			$this->log('folder_renamed', $now, null, null, $id);
		});
	}

	/**
	 * Moves a folder with everything in it into $parent (null: to the top). Never into itself. When staff would read
	 * or use more than before, nothing changes until confirmed: then the result names what widens.
	 * @return array{wider: array<string, int>, done: bool}
	 */
	public function moveFolder(int $id, ?int $parent, bool $confirm): array
	{
		return $this->change(function (string $now) use ($id, $parent, $confirm): array {
			$this->folderExists($id);
			$this->folderExists($parent);
			$state = $this->state();
			if ($parent !== null && in_array($parent, $this->subtree($id), true)) throw new DomainException('DOCSTORE_MOVE_LOOP');
			$depth = static fn(array $ids) => 0;
			$height = 0;
			foreach ($this->subtree($id) as $inside) $height = max($height, count(self::chain($state['folders'], $inside)) - count(self::chain($state['folders'], $id)) + 1);
			if (($parent === null ? 0 : count(self::chain($state['folders'], $parent))) + $height > self::DEPTH) throw new DomainException('DOCSTORE_DEPTH');
			$this->freeName($parent, $state['folders'][$id]['name'], $id);
			$after = $state;
			$after['folders'][$id]['parentid'] = $parent;
			$wider = self::wider($state, $after);
			if ($wider && !$confirm) return ['wider' => $wider, 'done' => false];
			$this->db->update('libraryfolder', ['parentid' => $parent, 'modified' => $now, 'modifiedby' => $this->userId], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
			$this->touch($this->documentsIn($this->subtree($id)), $now);
			$this->log('folder_moved', $now, null, null, $id);
			return ['wider' => $wider, 'done' => true];
		});
	}

	/**
	 * Sets a folder's own decisions ($values per decision: '' leaves it open, readers 'managers' or 'staff', the others
	 * '0' or '1'); they reach everything inside it, stricter decisions below stay. The external AI cannot be allowed
	 * where customer answers are forbidden.
	 * @return array{documents: int, exceptions: array<string, int>}
	 */
	public function folderRules(int $id, array $values): array
	{
		return $this->change(function (string $now) use ($id, $values): array {
			$this->folderExists($id);
			$set = self::decisions($values, false);
			$row = $this->state()['folders'][$id];
			$changed = array_filter($set, static fn($value, string $decision) => (string)$row[$decision] !== (string)$value, ARRAY_FILTER_USE_BOTH);
			if ($changed) {
				$this->db->update('libraryfolder', $set + ['modified' => $now, 'modifiedby' => $this->userId], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
				$this->touch($this->documentsIn($this->subtree($id)), $now);
				$this->log('folder_rules', $now, null, null, $id);
				$this->forget();
			}
			$scope = $this->scope($id);
			return ['documents' => $scope['documents'], 'exceptions' => $scope['exceptions']];
		});
	}

	/**
	 * Sets the own decisions of documents together ($values per decision: 'keep' or missing leaves it, '' opens it, else
	 * as folderRules()); a decision of a document is an exception to its folders when it is stricter.
	 * @param int[] $ids
	 * @return int the number of documents changed
	 */
	public function documentRules(array $ids, array $values): int
	{
		return $this->change(function (string $now) use ($ids, $values): int {
			$ids = $this->documentIds($ids);
			// The earlier release for everyone with access to email can only be kept, never set anew.
			if (($values['readers'] ?? null) === 'email') {
				foreach ($ids as $id) if ($this->state()['documents'][$id]['readers'] !== 'email') throw new DomainException('DOCSTORE_INVALID');
				$values['readers'] = 'keep';
			}
			$set = self::decisions(array_filter($values, static fn($value) => $value !== 'keep'), true);
			$changed = 0;
			foreach ($ids as $id) {
				$row = $this->state()['documents'][$id];
				if (!array_filter($set, static fn($value, string $decision) => (string)$row[$decision] !== (string)$value, ARRAY_FILTER_USE_BOTH)) continue;
				$this->db->update('librarydocument', $set, ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
				$this->touch([$id], $now);
				$this->log('rules', $now, null, $id);
				$changed++;
			}
			return $changed;
		});
	}

	// Validated decisions to store; $only: only those given.
	private static function decisions(array $values, bool $only): array
	{
		$set = [];
		foreach (self::DECISIONS as $decision) {
			if ($only && !array_key_exists($decision, $values)) continue;
			$value = is_string($values[$decision] ?? null) ? $values[$decision] : '';
			if ($value !== '' && !in_array($value, $decision === 'readers' ? self::READERS : ['0', '1'], true)) throw new DomainException('DOCSTORE_INVALID');
			$set[$decision] = $value === '' ? null : ($decision === 'readers' ? $value : (int)$value);
		}
		if (($set['external'] ?? null) === 1 && ($set['answers'] ?? null) === 0) throw new DomainException('DOCSTORE_INVALID');
		return $set;
	}

	/** @return int[] the tenant's documents of $ids, each once @throws RuntimeException 404 when one is not */
	private function documentIds(array $ids): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		if (!$ids || count($ids) > 500) throw new DomainException('DOCSTORE_NONE_CHOSEN');
		foreach ($ids as $id) if (!isset($this->state()['documents'][$id])) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		return $ids;
	}

	/**
	 * Puts documents into a folder as well, or moves them there from $from (the folder they are shown in; null: out of
	 * the stock without folder, which needs no removal). Also widening needs a confirmation.
	 * @param int[] $ids
	 * @return array{wider: array<string, int>, done: bool}
	 */
	public function place(array $ids, int $folder, ?int $from, bool $confirm): array
	{
		return $this->change(function (string $now) use ($ids, $folder, $from, $confirm): array {
			$ids = $this->documentIds($ids);
			$this->folderExists($folder);
			$this->folderExists($from);
			$state = $this->state();
			$after = $state;
			foreach ($ids as $id) {
				$places = array_values(array_diff($after['places'][$id] ?? [], $from !== null ? [$from] : []));
				if (!in_array($folder, $places, true)) $places[] = $folder;
				$after['places'][$id] = $places;
			}
			$wider = self::wider($state, $after);
			if ($wider && !$confirm) return ['wider' => $wider, 'done' => false];
			foreach ($ids as $id) {
				if ($from !== null && $from !== $folder) $this->db->delete('libraryplace', ['clientid = ?' => $this->clientId, 'knowledgeid = ?' => $id, 'folderid = ?' => $from]);
				if (!in_array($folder, $state['places'][$id] ?? [], true)) {
					$this->db->insert('libraryplace', ['clientid' => $this->clientId, 'knowledgeid' => $id, 'folderid' => $folder, 'created' => $now, 'createdby' => $this->userId]);
				}
				$this->log($from !== null ? 'moved' : 'placed', $now, null, $id, $folder);
			}
			$this->touch($ids, $now);
			return ['wider' => $wider, 'done' => true];
		});
	}

	/**
	 * Takes a document out of one folder; its other places and the document itself stay. Without any place it is in the
	 * stock without folder again. Widening needs a confirmation.
	 * @return array{wider: array<string, int>, done: bool}
	 */
	public function unplace(int $id, int $folder, bool $confirm): array
	{
		return $this->change(function (string $now) use ($id, $folder, $confirm): array {
			$this->documentIds([$id]);
			$state = $this->state();
			if (!in_array($folder, $state['places'][$id] ?? [], true)) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
			$after = $state;
			$after['places'][$id] = array_values(array_diff($state['places'][$id], [$folder]));
			if (!$after['places'][$id]) unset($after['places'][$id]);
			$wider = self::wider($state, $after);
			if ($wider && !$confirm) return ['wider' => $wider, 'done' => false];
			$this->db->delete('libraryplace', ['clientid = ?' => $this->clientId, 'knowledgeid = ?' => $id, 'folderid = ?' => $folder]);
			$this->touch([$id], $now);
			$this->log('unplaced', $now, null, $id, $folder);
			return ['wider' => $wider, 'done' => true];
		});
	}

	/**
	 * Makes a version a version of another document (e.g. a new upload that is in truth the next version of a data
	 * sheet). A document left without versions is removed with its places. Widening needs a confirmation.
	 * @return array{wider: array<string, int>, done: bool}
	 */
	public function assign(int $fileId, int $target, bool $confirm): array
	{
		return $this->change(function (string $now) use ($fileId, $target, $confirm): array {
			$state = $this->state();
			if (!isset($state['versions'][$fileId])) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
			$this->documentIds([$target]);
			$source = (int)$state['versions'][$fileId]['knowledgeid'];
			if ($source === $target) return ['wider' => [], 'done' => true];
			$after = $state;
			$after['versions'][$fileId]['knowledgeid'] = $target;
			$wider = self::wider($state, $after);
			if ($wider && !$confirm) return ['wider' => $wider, 'done' => false];
			$this->db->update('libraryversion', ['knowledgeid' => $target, 'revision' => new Zend_Db_Expr('revision + 1'), 'modified' => $now, 'modifiedby' => $this->userId], ['clientid = ?' => $this->clientId, 'id = ?' => $fileId]);
			$this->log('assigned', $now, $fileId, $target);
			// Records that used the version or the emptied document use the target from now on (each document once per record).
			$emptied = !$this->db->fetchOne('SELECT 1 FROM libraryversion WHERE clientid = ? AND knowledgeid = ? LIMIT 1', [$this->clientId, $source]);
			$bound = $emptied ? '' : ' AND u.versionid = ' . $fileId;
			$this->db->query('DELETE u FROM libraryuse u JOIN libraryuse t ON t.recordclientid = u.recordclientid AND t.record = u.record AND t.recordid = u.recordid AND t.clientid = u.clientid AND t.documentid = ?'
				. ' WHERE u.clientid = ? AND u.documentid = ?' . $bound, [$target, $this->clientId, $source]);
			$this->db->query('UPDATE libraryuse u SET u.documentid = ? WHERE u.clientid = ? AND u.documentid = ?' . $bound, [$target, $this->clientId, $source]);
			if ($emptied) {
				$this->db->delete('libraryplace', ['clientid = ?' => $this->clientId, 'knowledgeid = ?' => $source]);
				$this->db->delete('librarydocument', ['clientid = ?' => $this->clientId, 'id = ?' => $source]);
			}
			return ['wider' => $wider, 'done' => true];
		});
	}

	/**
	 * Corrects the details of documents together: each detail given (not null) is set, '' empties it; a set detail is
	 * no longer marked unclear. $checked marks every detail of the documents as looked at.
	 * @param int[] $ids
	 * @param array<string, ?string> $values title (one document only), manufacturer, model, itemnumber, doctype
	 */
	public function details(array $ids, array $values, bool $checked = false): int
	{
		return $this->change(function (string $now) use ($ids, $values, $checked): int {
			$ids = $this->documentIds($ids);
			$set = [];
			foreach (array_merge(['title'], self::DETAILS) as $field) {
				if (!isset($values[$field]) || !is_string($values[$field])) continue;
				$value = self::clean($values[$field], $field === 'title' ? Mail_Service_Knowledge::TITLE : self::DETAIL);
				if ($value === null || $field === 'title' && ($value === '' || count($ids) > 1) || $field === 'doctype' && $value !== '' && !in_array($value, self::DOCTYPES, true)) throw new DomainException('DOCSTORE_INVALID');
				$set[$field] = $value;
			}
			if (!$set && !$checked) return 0;
			foreach ($ids as $id) {
				$unclear = $checked ? [] : array_diff(array_filter(explode(',', $this->state()['documents'][$id]['unclear'])), array_keys($set));
				$this->db->update('librarydocument', $set + ['unclear' => implode(',', $unclear)], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
				$this->log('details', $now, null, $id);
			}
			return count($ids);
		});
	}

	/**
	 * Which decisions a changed state allows staff for more documents than before.
	 * @return array<string, int> per decision the number of documents
	 */
	private static function wider(array $before, array $after): array
	{
		$old = self::evaluate($before);
		$new = self::evaluate($after);
		$wider = [];
		foreach ($new['documents'] as $id => $read) if ($read && !($old['documents'][$id] ?? false)) $wider['readers'][$id] = true;
		foreach ($new['versions'] as $id => $row) {
			if (($before['versions'][$id]['withdrawn'] ?? null) !== null) continue;
			// Also a version that comes to another document (assign) counts: staff may read it there.
			foreach (self::DECISIONS as $decision) {
				if ($row[$decision] && !($old['versions'][$id][$decision] ?? false)) $wider[$decision][(int)$after['versions'][$id]['knowledgeid']] = true;
			}
		}
		return array_map('count', $wider);
	}

	// Counts up the revision of every version of the documents: what showed or used them before is refused.
	private function touch(array $documents, string $now): void
	{
		foreach (array_chunk(array_values(array_unique(array_map('intval', $documents))), 500) as $chunk) {
			$this->db->query('UPDATE libraryversion SET revision = revision + 1, modified = ?, modifiedby = ? WHERE clientid = ? AND knowledgeid IN (' . implode(',', $chunk) . ')', [$now, $this->userId, $this->clientId]);
		}
	}

	public function log(string $action, string $now, ?int $fileId = null, ?int $knowledgeId = null, ?int $folderId = null): void
	{
		$this->db->insert('librarylog', ['clientid' => $this->clientId, 'fileid' => $fileId, 'knowledgeid' => $knowledgeId, 'folderid' => $folderId, 'action' => $action, 'actor' => $this->userId, 'created' => $now]);
	}

	/**
	 * Stores a file as a version (private, read locally right away) for managers: in $folder (null: the stock without
	 * folder) as the next version of the document there whose newest version has the same file name (without folder: the
	 * same title), else as a new document with the details its folders, name, text and the master data tell. A new
	 * version keeps the stricter decisions of the version before it. A file the tenant already has is not stored again:
	 * it is put into $folder as well unless that would widen what staff may do (exists), else it stays (unchanged).
	 * @return array{result: string, id: int, knowledge: int, title: string, status: string}
	 * @throws RuntimeException DOCSTORE_STORAGE (the file could not be stored), DOCSTORE_DATABASE (not recorded); the error before as previous
	 */
	public function add(string $filename, string $contenttype, string $bytes, string $kind, ?int $folder): array
	{
		return $this->keep($filename, $contenttype, $bytes, $kind, $folder, []);
	}

	// add() into the folders $names below $folder, created where they are missing in the same transaction as the file:
	// a folder is never left behind empty because its file could not be kept.
	private function keep(string $filename, string $contenttype, string $bytes, string $kind, ?int $folder, array $names): array
	{
		$this->manage();
		$sha = hash('sha256', $bytes);
		$prepared = $kept = null;
		// Text and details are read and the bytes stored before the tenant's changes wait; a version refers to stored bytes only.
		$prepare = function () use (&$prepared, $filename, $bytes, $kind, $folder, $names, $sha): array {
			if ($prepared !== null) return $prepared;
			$text = Mail_Service_Text::extract($kind, $bytes);
			$folders = $this->state()['folders'];
			$path = array_merge($folder !== null && isset($folders[$folder]) ? array_column(self::chain($folders, $folder), 'name') : [], $names);
			$prepared = ['text' => $text, 'prefill' => Mail_Service_Knowledge::prefill($filename, implode("\n", $text['pages'])),
				'details' => $this->prefill($path, $filename, implode("\n", array_slice($text['pages'], 0, 2)))];
			try { DEEC_Storage::write(Application_Service_DocumentStorage::place($this->clientId, $sha), $bytes, $sha); }
			catch (RuntimeException $exception) { throw new RuntimeException('DOCSTORE_STORAGE', 0, $exception); }
			return $prepared;
		};
		try {
			if (!$this->known($sha)) $prepare();
			return $this->change(function (string $now) use ($filename, $contenttype, $bytes, $sha, $folder, $names, $prepare, &$kept): array {
				$this->folderExists($folder);
				$created = false;
				foreach ($names as $name) {
					$found = $this->find($folder, [$name]);
					$folder = $found === false ? $this->createFolder($folder, $name) : $found;
					$created = $created || $found === false;
				}
				$known = $this->known($sha);
				if ($known) {
					$document = (int)$known['knowledgeid'];
					$result = ['id' => (int)$known['id'], 'knowledge' => $document, 'title' => $this->state()['documents'][$document]['title'] ?? '', 'status' => $known['status']];
					if ($folder === null || in_array($folder, $this->state()['places'][$document] ?? [], true)) return ['result' => 'unchanged'] + $result;
					if ($this->place([$document], $folder, null, false)['done']) return ['result' => 'placed'] + $result;
					$kept = ['result' => 'exists'] + $result;
					// A folder created for it only stays with a file in it.
					if ($created) throw new LogicException('Nothing filed');
					return $kept;
				}
				['text' => $text, 'prefill' => $prefill, 'details' => $details] = $prepare();
				$state = $this->state();
				$found = $this->target($folder, $filename, $prefill['title']);
				$document = $found === null ? null : ['id' => $found, 'title' => $state['documents'][$found]['title'], 'newest' => $state['versions'][$state['byDocument'][$found][0]] ?? null];
				if ($document === null) {
					$this->db->insert('librarydocument', ['clientid' => $this->clientId, 'title' => $prefill['title'], 'manufacturer' => $details['manufacturer'], 'model' => $details['model'], 'itemnumber' => $details['itemnumber'],
						'doctype' => $details['doctype'], 'unclear' => implode(',', $details['unclear']), 'created' => $now, 'createdby' => $this->userId]);
					$document = ['id' => (int)$this->db->lastInsertId(), 'title' => $prefill['title'], 'newest' => null];
					if ($folder !== null) $this->db->insert('libraryplace', ['clientid' => $this->clientId, 'knowledgeid' => $document['id'], 'folderid' => $folder, 'created' => $now, 'createdby' => $this->userId]);
				}
				// Only the stricter decisions of the version before carry over: a replacement never allows more by itself.
				$newest = $document['newest'];
				Application_Service_DocumentStorage::content($this->db, $this->clientId, $sha, strlen($bytes), $contenttype, $now);
				$this->db->insert('libraryversion', ['clientid' => $this->clientId, 'knowledgeid' => $document['id'], 'label' => mb_substr($prefill['label'], 0, Mail_Service_Knowledge::LABEL, 'UTF-8'), 'language' => $prefill['language'],
					'filename' => $filename, 'contenttype' => $contenttype, 'size' => strlen($bytes), 'sha256' => $sha, 'status' => $text['status'], 'pages' => count($text['pages']),
					'missing' => $text['missing'] ? implode(',', $text['missing']) : null, 'more' => (int)$text['more'],
					'audience' => $newest && $newest['audience'] === 'internal' ? 'internal' : null, 'external' => $newest && $newest['external'] !== null && (int)$newest['external'] === 0 ? 0 : null,
					'send' => $newest && $newest['send'] !== null && (int)$newest['send'] === 0 ? 0 : null, 'created' => $now, 'createdby' => $this->userId, 'modified' => $now, 'modifiedby' => $this->userId]);
				$id = (int)$this->db->lastInsertId();
				Mail_Service_Knowledge::storePassages($this->db, $this->clientId, $id, $text);
				$this->log('uploaded', $now, $id, $document['id'], $folder);
				return ['result' => $newest ? 'version' : 'added', 'id' => $id, 'knowledge' => $document['id'], 'title' => $document['title'], 'status' => $text['status']];
			});
		} catch (LogicException $exception) {
			if ($kept === null) throw $exception;
			return $kept;
		} catch (Zend_Db_Exception | PDOException $exception) {
			throw new RuntimeException('DOCSTORE_DATABASE', 0, $exception);
		}
	}

	// The version of a document of the library with this content (the oldest; a record's own files do not count).
	private function known(string $sha): ?array
	{
		return $this->db->fetchRow('SELECT v.id, v.knowledgeid, v.status FROM libraryversion v JOIN librarydocument d ON d.id = v.knowledgeid AND d.clientid = v.clientid'
			. ' WHERE v.clientid = ? AND v.sha256 = ? AND d.record IS NULL ORDER BY v.id LIMIT 1', [$this->clientId, $sha]) ?: null;
	}

	// The document a file becomes a new version of: in $folder the one whose newest version has the same file name, without
	// folder the one there with the same title.
	private function target(?int $folder, string $filename, string $title): ?int
	{
		$state = $this->state();
		foreach ($state['documents'] as $id => $row) {
			$places = $state['places'][$id] ?? [];
			if ($folder === null ? $places || $row['title'] !== $title : !in_array($folder, $places, true)) continue;
			$newest = isset($state['byDocument'][$id][0]) ? $state['versions'][$state['byDocument'][$id][0]] : null;
			if ($folder !== null && ($newest === null || mb_strtolower($newest['filename'], 'UTF-8') !== mb_strtolower($filename, 'UTF-8'))) continue;
			return $id;
		}
		return null;
	}

	/**
	 * A path of a chosen folder as the browser gives it (relative to the place the folder was chosen in, with the chosen
	 * folder's own name first) split into folder names and the file name; null when it is not acceptable: absolute, with
	 * parent references, empty or unacceptable names, or deeper than DEPTH below a folder $depth deep.
	 * @return array{folders: string[], name: string}|null
	 */
	public static function relative(string $path, int $depth): ?array
	{
		$path = str_replace('\\', '/', $path);
		if ($path === '' || str_starts_with($path, '/') || preg_match('~^[a-z]:~i', $path) || !mb_check_encoding($path, 'UTF-8') || preg_match('/\p{Cc}/u', $path)) return null;
		$parts = explode('/', $path);
		$name = array_pop($parts);
		if (trim($name) === '' || mb_strlen($name, 'UTF-8') > 255 || $depth + count($parts) > self::DEPTH) return null;
		$folders = [];
		foreach ($parts as $part) {
			$clean = self::clean($part, self::NAME);
			if ($clean === null || $clean === '' || $clean === '.' || $clean === '..') return null;
			$folders[] = $clean;
		}
		return ['folders' => $folders, 'name' => $name];
	}

	// Files a system or an editor leaves in folders, never documents: hidden files, lock files, thumbnails.
	public static function system(string $name): bool
	{
		return str_starts_with($name, '.') || str_starts_with($name, '~$') || in_array(strtolower($name), ['thumbs.db', 'desktop.ini', 'ehthumbs.db'], true);
	}

	// The folder that $names lead to below $folder (null: the top), as far as it exists (names compared regardless of case); false when one is missing.
	private function find(?int $folder, array $names)
	{
		foreach ($names as $name) {
			$next = null;
			foreach ($this->state()['folders'] as $id => $row) {
				if ((int)$row['parentid'] === (int)$folder && mb_strtolower($row['name'], 'UTF-8') === mb_strtolower($name, 'UTF-8')) { $next = $id; break; }
			}
			if ($next === null) return false;
			$folder = $next;
		}
		return $folder;
	}

	/**
	 * What importing chosen files below $base (null: the top) would do, before anything is sent, for managers. Per entry
	 * (path as relative() takes it, size, SHA-256 or '' when the browser could not tell): state new, version (a document
	 * with this name lies there), unchanged (this content lies there already: not sent), unclear (reason elsewhere: the
	 * content lies in another folder (where) and is filed here as well where that allows nothing more; twice: the same
	 * content twice in the choice, stored once; same: the index of the entry it follows) or skipped (reason path, system,
	 * type, empty, size: not sent). Folders are only looked up, never created.
	 * @param array<int, array{path: string, size: int, sha: string}> $entries
	 * @return array<int, array{state: string, reason: string, take: bool, where: string, same: ?int}>
	 */
	public function preview(?int $base, array $entries): array
	{
		$this->manage();
		$this->folderExists($base);
		$state = $this->state();
		$depth = $base === null ? 0 : count(self::chain($state['folders'], $base));
		$valid = static fn($sha): string => is_string($sha) && preg_match('/^[0-9a-f]{64}$/D', $sha) ? $sha : '';
		$known = [];
		foreach ($state['versions'] as $version) $known[$version['sha256']] = (int)$version['knowledgeid'];
		$seen = $first = $result = [];
		foreach ($entries as $index => $entry) {
			$skip = static fn(string $reason): array => ['state' => 'skipped', 'reason' => $reason, 'take' => false, 'where' => '', 'same' => null];
			$path = self::relative(is_string($entry['path'] ?? null) ? $entry['path'] : '', $depth);
			$size = is_int($entry['size'] ?? null) ? $entry['size'] : -1;
			$sha = $valid($entry['sha'] ?? null);
			if ($path === null) $result[$index] = $skip('path');
			elseif (self::system($path['name'])) $result[$index] = $skip('system');
			elseif (Mail_Service_Text::named($path['name']) === null) $result[$index] = $skip('type');
			elseif ($size <= 0) $result[$index] = $skip('empty');
			elseif ($size > Mail_Service_Text::SIZE) $result[$index] = $skip('size');
			elseif ($sha !== '' && isset($seen[$sha])) $result[$index] = ['state' => 'unclear', 'reason' => 'twice', 'take' => false, 'where' => $seen[$sha], 'same' => $first[$sha]];
			else {
				if ($sha !== '') { $seen[$sha] = $entry['path']; $first[$sha] = $index; }
				$folder = $this->find($base, $path['folders']);
				if ($sha !== '' && isset($known[$sha])) {
					$places = $state['places'][$known[$sha]] ?? [];
					$here = $folder !== false && ($folder === null ? !$places : in_array($folder, $places, true));
					$result[$index] = $here ? ['state' => 'unchanged', 'reason' => '', 'take' => false, 'where' => '', 'same' => null]
						: ['state' => 'unclear', 'reason' => 'elsewhere', 'take' => true, 'where' => $places ? implode(' / ', $this->path($places[0], $this->visibleFolders())) : '', 'same' => null];
				} else {
					$version = $folder !== false && $this->target($folder, $path['name'], Mail_Service_Knowledge::prefill($path['name'], '')['title']) !== null;
					$result[$index] = ['state' => $version ? 'version' : 'new', 'reason' => '', 'take' => true, 'where' => '', 'same' => null];
				}
			}
		}
		return $result;
	}

	/**
	 * Stores one file of a chosen folder (path as relative() takes it) below $base, for managers, creating its folders
	 * where they are missing together with the file (an existing folder of the same name is used, regardless of case).
	 * What the content is decides, not the name alone (Mail_Service_Text::format()). Result and errors as add(), or
	 * ['result' => 'skipped', 'reason' => path, system, type, macros, defect, empty, size].
	 */
	public function import(?int $base, string $path, string $contenttype, string $bytes): array
	{
		$this->manage();
		$this->folderExists($base);
		$relative = self::relative($path, $base === null ? 0 : count(self::chain($this->state()['folders'], $base)));
		if ($relative === null) return ['result' => 'skipped', 'reason' => 'path'];
		if (self::system($relative['name'])) return ['result' => 'skipped', 'reason' => 'system'];
		$format = Mail_Service_Text::format($relative['name'], $contenttype, $bytes);
		if (isset($format['reason'])) return ['result' => 'skipped', 'reason' => $format['reason']];
		return $this->keep($relative['name'], Mail_Service_Text::FORMATS[$format['kind']][0], $bytes, $format['kind'], $base, $relative['folders']);
	}

	/**
	 * Details a new document gets where they are clear: its kind from the file name or else the nearest folder that
	 * names one, the manufacturer from a folder named like exactly one manufacturer of the master data (the folder
	 * below it as the model), the item number when exactly one item of the master data is named in the file name or on
	 * the first pages (its manufacturer too, when none is known yet). What is ambiguous stays empty and is marked unclear.
	 * @param string[] $path names of the folders from the top
	 * @return array{manufacturer: string, model: string, itemnumber: string, doctype: string, unclear: string[]}
	 */
	public function prefill(array $path, string $filename, string $text): array
	{
		$details = ['manufacturer' => '', 'model' => '', 'itemnumber' => '', 'doctype' => '', 'unclear' => []];
		$found = self::kinds(pathinfo($filename, PATHINFO_FILENAME));
		foreach (array_reverse($path) as $name) { if ($found) break; $found = self::kinds($name); }
		if (count($found) === 1) $details['doctype'] = $found[0];
		elseif ($found) $details['unclear'][] = 'doctype';
		if (!$this->masterData()) return $details;
		$names = [];
		foreach ($this->db->fetchAll('SELECT id, name FROM manufacturer WHERE clientid = ? AND deleted = 0', [$this->clientId]) as $row) $names[mb_strtolower(trim($row['name']), 'UTF-8')][(int)$row['id']] = trim($row['name']);
		$matches = [];
		$twice = false;
		foreach ($path as $index => $name) {
			$same = $names[mb_strtolower($name, 'UTF-8')] ?? [];
			if (count($same) === 1) $matches[$index] = current($same);
			$twice = $twice || count($same) > 1;
		}
		if ($twice) $details['unclear'][] = 'manufacturer';
		elseif (count(array_unique($matches)) === 1) {
			$index = array_key_first($matches);
			$details['manufacturer'] = $matches[$index];
			$model = $path[$index + 1] ?? '';
			if ($model !== '' && !self::kinds($model)) $details['model'] = mb_substr($model, 0, self::DETAIL, 'UTF-8');
		} elseif ($matches) $details['unclear'][] = 'manufacturer';
		$terms = array_slice(Mail_Service_Knowledge::terms($filename . "\n" . $text)['items'], 0, 20);
		if ($terms) {
			$items = $this->db->fetchAll('SELECT i.id, i.sku, i.manufacturersku, m.name AS manufacturer FROM item i LEFT JOIN manufacturer m ON m.id = i.manufacturerid AND m.clientid = i.clientid AND m.deleted = 0'
				. ' WHERE i.clientid = ? AND i.deleted = 0 AND (UPPER(i.sku) IN (' . implode(',', array_fill(0, count($terms), '?')) . ') OR UPPER(i.manufacturersku) IN (' . implode(',', array_fill(0, count($terms), '?')) . ')) LIMIT 5',
				array_merge([$this->clientId], $terms, $terms));
			if (count($items) === 1) {
				$item = $items[0];
				$details['itemnumber'] = mb_substr(in_array(mb_strtoupper((string)$item['sku'], 'UTF-8'), $terms, true) ? (string)$item['sku'] : (string)$item['manufacturersku'], 0, self::DETAIL, 'UTF-8');
				$maker = trim((string)$item['manufacturer']);
				if ($maker !== '' && $details['manufacturer'] === '' && !in_array('manufacturer', $details['unclear'], true)) $details['manufacturer'] = $maker;
				elseif ($maker !== '' && mb_strtolower($maker, 'UTF-8') !== mb_strtolower($details['manufacturer'], 'UTF-8')) $details['unclear'][] = 'manufacturer';
			} elseif ($items) $details['unclear'][] = 'itemnumber';
		}
		$details['unclear'] = array_values(array_unique($details['unclear']));
		if (in_array('manufacturer', $details['unclear'], true)) $details['manufacturer'] = $details['model'] = '';
		return $details;
	}

	// Master data are used only for a user who may see items.
	private function masterData(): bool
	{
		if (!Zend_Registry::isRegistered('User')) return false;
		$user = (array)Zend_Registry::get('User');
		return (int)($user['id'] ?? 0) === $this->userId && (new DEEC_Permission($user))->hasPermission('items', 'item', 'view');
	}
}
