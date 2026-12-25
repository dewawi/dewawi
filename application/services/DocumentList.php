<?php

/**
 * The sheet "Unterlagen" (documents) of the product data exchange: which documents of the library an item uses and which
 * of them its downloads publish. It names documents that exist in the library by their number only; it never stores
 * contents, creates or changes a document or version, deletes anything or publishes without an explicit yes. Using and
 * taking off go through Application_Service_RecordDocuments with the rights of the item's documents block, publishing
 * through Application_Service_PublicMedia::release() with its checks and the right to send the version. A document the
 * user does not read is unknown, with the same answer as a number that does not exist. Reads and writes join the
 * import's transaction on its connection. Copies for the downloads are staged in a private folder: commit() moves them
 * to the public one after the import's commit, discard() removes them otherwise. One instance serves one import.
 */
final class Application_Service_DocumentList
{
	public const FIELDS = ['sku', 'document', 'version', 'public', 'ordering', 'title', 'doctype', 'language', 'validfrom', 'validuntil'];
	public const REQUIRED = ['sku', 'document'];
	public const ALIASES = ['unterlagen', 'documents', 'dokumente'];
	// Facts of the library, exported only: a differing cell is a notice, never written.
	private const FACTS = ['title', 'doctype', 'language', 'validfrom', 'validuntil'];
	private const ANSWERS = ['ja' => true, 'yes' => true, '1' => true, 'nein' => false, 'no' => false, '0' => false];
	private const CHUNK = 1000;
	// Staged copies older than this are left over from an aborted import and removed.
	private const STALE = 86400;

	private ?Application_Service_Documents $library = null;
	private array $records = [];
	private array $media = [];
	private array $hashes = [];
	private ?array $languages = null;
	// Copies staged by save() until commit(): staged file => [name, media id, title].
	private array $staged = [];

	public function __construct(private Zend_Db_Adapter_Abstract $db, private int $clientId)
	{
	}

	/**
	 * The plan of the sheet: ['documents' => [key => entry], 'remove' => [uses], 'retained' => [uses], 'items' => [id => SKU]].
	 * $identities maps SKUs to items (new items of the file with negative ids) as for Items_Service_RelationImport::prepare();
	 * without reliable identities rows of unknown items are skipped and counted in $skipped; refusals are row errors.
	 * Nothing is written, and the plan holds no time or random value.
	 */
	public function prepare(array $rows, array $identities, array $ambiguous, array $spaced, bool $reliable, Items_Service_ImportValidation $validation, string $mode, int &$skipped): array
	{
		$plan = ['documents' => [], 'remove' => [], 'retained' => [], 'items' => []];
		$rows = array_values(array_filter($rows, static fn(array $row) => empty($row['_invalid'])));
		if (!$rows) return $plan;
		$library = $this->library();
		if (!$library) {
			$validation->checked($rows[0]);
			$validation->add($rows[0], 'document', 'documents_denied');
			return $plan;
		}
		$stored = [];
		foreach ($rows as $row) {
			$sku = $row['sku'];
			if (!$reliable && trim($sku) !== '' && !isset($identities[$sku]) && !isset($ambiguous[$sku]) && !isset($spaced[$sku])) { $skipped++; continue; }
			$validation->checked($row);
			if (!$validation->required($row, 'sku') | !$validation->required($row, 'document')) continue;
			$reason = isset($ambiguous[$sku]) ? 'ambiguous_sku' : (isset($spaced[$sku]) ? 'sku_space' : (isset($identities[$sku]) ? null : 'reference_missing'));
			if ($reason !== null) { $validation->add($row, 'sku', $reason); continue; }
			$item = (int)$identities[$sku]['id'];
			if ($item > 0 && !isset($stored[$item])) {
				$records = $this->records($item, 'upload');
				if (!$records) { $validation->add($row, 'sku', 'document_denied'); continue; }
				$stored[$item] = array_column($records->all()['items'], null, 'document');
			}
			$id = trim($row['document']);
			$document = ctype_digit($id) && strlen($id) < 10 ? (int)$id : 0;
			$key = $item . ':' . $document;
			$use = $stored[$item][$document] ?? null;
			$own = (bool)($use['own'] ?? false);
			$entry = $document && !$own ? $library->entry($document) : null;
			$live = array_values(array_filter($entry['all'] ?? [], static fn(array $version) => $version['rights']['read'] && $version['withdrawn'] === null));
			// The own file of this item stays as it is; any other own file is not part of the library.
			if (!$live && !$own) { $validation->add($row, 'document', 'document_missing'); continue; }
			if (isset($plan['documents'][$key])) { $validation->add($row, 'document', 'document_duplicate', ['line' => (string)$plan['documents'][$key]['line']]); continue; }
			$plan['items'][$item] = $sku;
			if ($own) {
				$plan['documents'][$key] = ['line' => (int)$row['_line'], 'sku' => $sku, 'item' => $item, 'document' => $document, 'version' => null, 'action' => 'unchanged', 'own' => true, 'publication' => null];
				continue;
			}
			$version = $use && $use['fixed'] ? $use['version'] : null;
			if (array_key_exists('version', $row)) {
				$label = mb_strtolower(trim($row['version']), 'UTF-8');
				$matches = array_values(array_filter($live, static fn(array $candidate) => mb_strtolower(trim((string)$candidate['label']), 'UTF-8') === $label));
				if ($label !== '' && count($matches) !== 1) { $validation->add($row, 'version', 'document_version'); continue; }
				$version = $label === '' ? null : (int)$matches[0]['id'];
			}
			$shown = $version === null ? $live[0] : current(array_filter($live, static fn(array $candidate) => (int)$candidate['id'] === $version));
			if (!$shown) { $validation->add($row, 'version', 'document_version'); continue; }
			$facts = ['title' => (string)$entry['title'], 'doctype' => (string)$entry['doctype'], 'language' => (string)$shown['language'], 'validfrom' => (string)$shown['validfrom'], 'validuntil' => (string)$shown['validuntil']];
			foreach (self::FACTS as $field) {
				if (array_key_exists($field, $row) && trim($row[$field]) !== '' && trim($row[$field]) !== $facts[$field]) $validation->notice($row, $field, 'document_fact', ['value' => $facts[$field]]);
			}
			$public = null;
			if (array_key_exists('public', $row) && trim($row['public']) !== '') {
				$public = self::ANSWERS[mb_strtolower(trim($row['public']), 'UTF-8')] ?? null;
				if ($public === null) { $validation->add($row, 'public', 'document_public'); continue; }
			}
			$ordering = null;
			if (array_key_exists('ordering', $row) && trim($row['ordering']) !== '') {
				if (!ctype_digit(trim($row['ordering'])) || strlen(trim($row['ordering'])) > 5) { $validation->add($row, 'ordering', 'document_ordering'); continue; }
				if ($public !== true) $validation->notice($row, 'ordering', 'document_ordering_unused');
				$ordering = (int)trim($row['ordering']);
			}
			$copy = $item > 0 ? $this->copy($item, (string)$shown['sha256'], (int)$shown['size']) : null;
			$publication = null;
			if ($public === true) {
				$publication = $this->publication($row, $entry, $shown, $validation);
				if ($publication === null) continue;
				$publication += ['state' => $copy ? 'existing' : 'new', 'ordering' => $ordering];
			} elseif ($public === false && $copy) $validation->notice($row, 'public', 'document_published');
			$action = !$use ? 'create' : (($use['fixed'] ? $use['version'] : null) === $version ? 'unchanged' : 'update');
			$plan['documents'][$key] = ['line' => (int)$row['_line'], 'sku' => $sku, 'item' => $item, 'document' => $document, 'version' => $version, 'action' => $action, 'own' => false, 'publication' => $publication];
		}
		// Uses of the listed items the file does not name: documents of the library the user sees; replace takes them off.
		foreach (array_intersect_key($stored, $plan['items']) as $item => $uses) {
			foreach ($uses as $document => $use) {
				if ($use['own'] || isset($plan['documents'][$item . ':' . $document])) continue;
				$plan[$mode === 'replace' && $use['removable'] ? 'remove' : 'retained'][] = ['item' => $item, 'use' => (int)$use['id'], 'document' => (int)$document];
			}
		}
		ksort($plan['items']);
		return $plan;
	}

	/** The counts of a plan for the preview. */
	public static function summary(array $plan): array
	{
		$entries = $plan['documents'] ?? [];
		$actions = array_count_values(array_column($entries, 'action'));
		$publications = array_count_values(array_column(array_filter(array_column($entries, 'publication')), 'state'));
		return ['documents' => count($entries), 'createdDocuments' => $actions['create'] ?? 0, 'changedDocuments' => $actions['update'] ?? 0, 'unchangedDocuments' => $actions['unchanged'] ?? 0,
			'removedDocuments' => count($plan['remove'] ?? []), 'retainedDocuments' => count($plan['retained'] ?? []), 'publishedDocuments' => $publications['new'] ?? 0, 'existingPublications' => $publications['existing'] ?? 0];
	}

	/**
	 * The documents a plan makes public, for the preview, all of them: per row its line, SKU, document, title (as a new
	 * download shows it), version, and whether a download of the item holds that content already (existing).
	 * @return array<int, array{line: int, sku: string, document: int, title: string, version: string, existing: bool}>
	 */
	public static function publications(array $plan): array
	{
		$rows = [];
		foreach ($plan['documents'] ?? [] as $entry) {
			if ($entry['publication']) $rows[] = ['line' => $entry['line'], 'sku' => $entry['sku'], 'document' => $entry['document'], 'title' => $entry['publication']['title'],
				'version' => $entry['publication']['label'], 'existing' => $entry['publication']['state'] === 'existing'];
		}
		return $rows;
	}

	/**
	 * The rows a plan relies on, locked until the import ends (after the tenant and its items): the user's account and
	 * permission, the library's folders, places, documents and versions shared, so that a withdrawal or another decision
	 * waits, and the uses of its items for update. A change between preview and confirmation changes this state and with
	 * it the import's fingerprint.
	 */
	public function state(array $plan): array
	{
		$library = $this->library();
		if (!$library || !($plan['items'] ?? [])) return [];
		$client = $library->clientId();
		$state = ['user' => $this->db->fetchAll('SELECT id, clientid, admin, activated, deleted FROM user WHERE id = ? LOCK IN SHARE MODE', [$library->userId()]),
			'permission' => $this->db->fetchAll('SELECT id, `default`, deleted FROM permission WHERE userid = ? AND clientid = ? ORDER BY id LOCK IN SHARE MODE', [$library->userId(), $client]),
			'folders' => $this->db->fetchAll('SELECT id, parentid, readers, answers, external, send FROM libraryfolder WHERE clientid = ? ORDER BY id LOCK IN SHARE MODE', [$client]), 'places' => [], 'documents' => [], 'versions' => [], 'uses' => []];
		$documents = array_values(array_unique(array_merge(array_column($plan['documents'], 'document'), array_column($plan['remove'], 'document'))));
		sort($documents);
		foreach (array_chunk($documents, self::CHUNK) as $chunk) {
			$in = implode(',', array_map('intval', $chunk));
			$state['places'][] = $this->db->fetchAll('SELECT knowledgeid, folderid FROM libraryplace WHERE clientid = ? AND knowledgeid IN (' . $in . ') ORDER BY id LOCK IN SHARE MODE', [$client]);
			$state['documents'][] = $this->db->fetchAll('SELECT id, title, readers, answers, external, send, doctype, record, recordid FROM librarydocument WHERE clientid = ? AND id IN (' . $in . ') ORDER BY id LOCK IN SHARE MODE', [$client]);
			$state['versions'][] = $this->db->fetchAll('SELECT id, knowledgeid, label, language, validfrom, validuntil, size, sha256, status, audience, external, send, withdrawn, revision FROM libraryversion'
				. ' WHERE clientid = ? AND knowledgeid IN (' . $in . ') ORDER BY id LOCK IN SHARE MODE', [$client]);
		}
		foreach (array_chunk(array_values(array_filter(array_keys($plan['items']), static fn(int $item) => $item > 0)), self::CHUNK) as $chunk) {
			$state['uses'][] = $this->db->fetchAll('SELECT id, clientid, documentid, versionid, recordid FROM libraryuse WHERE recordclientid = ? AND record = ? AND recordid IN (' . implode(',', $chunk) . ') ORDER BY id FOR UPDATE', [$this->clientId, 'items/item']);
		}
		return $state;
	}

	/**
	 * Writes a plan inside the import's transaction, after state() locked its rows; $resolved maps the placeholder ids of
	 * new items to the created ones. Every condition is checked again (rights, the version, the right to send it, its bytes).
	 * New copies for the downloads are staged only, for commit() or discard().
	 */
	public function save(array $plan, array $resolved): void
	{
		// Nothing read before the locks counts.
		$this->library = $this->languages = null;
		$this->records = $this->media = [];
		foreach ($plan['remove'] as $use) {
			$records = $this->records($use['item'], 'delete');
			if (!$records) throw new RuntimeException('DOCSTORE_DENIED', 403);
			$records->remove($use['use']);
		}
		foreach ($plan['documents'] as $entry) {
			if ($entry['own']) continue;
			$item = $entry['item'] < 0 ? (int)$resolved[$entry['item']] : $entry['item'];
			$records = $this->records($item, 'upload');
			if (!$records) throw new RuntimeException('DOCSTORE_DENIED', 403);
			if ($entry['action'] !== 'unchanged') $records->fix($entry['document'], $entry['version']);
			if ($entry['publication']) $this->publish($item, $entry);
		}
	}

	/**
	 * Moves the staged copies into the public downloads after the import's commit, each under a free name, never over
	 * another file, and only then shows its download (hidden until here: an import ending in between shows nothing). A
	 * copy that cannot be placed takes its download row off again. Returns the titles of those.
	 * @return string[]
	 */
	public function commit(): array
	{
		$failed = [];
		foreach ($this->staged as $staged => [$name, $media, $title]) {
			$placed = $this->place($staged, $name);
			if ($placed === null) {
				$this->db->delete('media', ['id = ?' => $media, 'clientid = ?' => $this->clientId, 'deleted = ?' => 1]);
				$failed[] = $title;
			} else $this->db->update('media', ['url' => $placed, 'deleted' => 0], ['id = ?' => $media, 'clientid = ?' => $this->clientId]);
			@unlink($staged);
			unset($this->staged[$staged]);
		}
		return $failed;
	}

	/** Removes the copies this instance staged, after a failed import: nothing of them became public. */
	public function discard(): void
	{
		foreach (array_keys($this->staged) as $staged) @unlink($staged);
		$this->staged = [];
	}

	/**
	 * The rows of the sheet for items of the tenant, in FIELDS order: per item the documents of the library its documents
	 * block shows the user (no own files, nothing hidden), the version when one is fixed, whether the item's downloads hold
	 * that content (1/0) and that download's position, and the facts of the version shown.
	 * @return array<int, string[]>
	 */
	public function export(array $itemIds): array
	{
		$library = $this->library();
		$rows = [];
		if (!$library) return $rows;
		foreach (array_chunk(array_values(array_unique(array_map('intval', $itemIds))), self::CHUNK) as $chunk) {
			$skus = $this->db->fetchPairs('SELECT id, sku FROM item WHERE clientid = ? AND deleted = 0 AND id IN (' . implode(',', $chunk) . ') ORDER BY sku, id', [$this->clientId]);
			foreach ($skus as $item => $sku) {
				$records = $this->records((int)$item, 'view');
				foreach ($records ? $records->all()['items'] : [] as $use) {
					$entry = $use['own'] ? null : $library->entry($use['document']);
					$version = $entry ? current(array_filter($entry['all'], static fn(array $row) => (int)$row['id'] === $use['version'])) : null;
					if (!$version) continue;
					$copy = $this->copy((int)$item, (string)$version['sha256'], (int)$version['size']);
					$rows[] = [(string)$sku, (string)$use['document'], $use['fixed'] ? (string)$version['label'] : '', $copy ? '1' : '0', $copy ? (string)$copy['ordering'] : '',
						(string)$entry['title'], (string)$entry['doctype'], (string)$version['language'], (string)$version['validfrom'], (string)$version['validuntil']];
				}
			}
		}
		return $rows;
	}

	// The user's library where the user has its page (managers and staff), as the documents block offers it.
	private function library(): ?Application_Service_Documents
	{
		if ($this->library === null) {
			$library = Application_Service_Documents::home();
			$this->library = $library && $library->page() ? $library : null;
		}
		return $this->library;
	}

	// The documents block of an item the user may see (view) or change (upload, delete), on the import's connection.
	private function records(int $item, string $action): ?Application_Service_RecordDocuments
	{
		$key = $item . ':' . $action;
		if (!array_key_exists($key, $this->records)) {
			$records = $this->library() ? Application_Service_RecordDocuments::open('items', 'item', $item, $action, $this->library()) : null;
			$this->records[$key] = $records && $records->library() ? $records->through($this->db) : null;
		}
		return $this->records[$key];
	}

	/**
	 * What a new copy of the version would be, checked as save() checks it again: a manager of the documents of the tenant
	 * the item belongs to, a version that may be sent (released, valid today, not withdrawn), a file allowed as a public
	 * download with the library's bytes. Null after a row error.
	 */
	private function publication(array $row, array $entry, array $version, Items_Service_ImportValidation $validation): ?array
	{
		$refuse = static function (string $cause) use ($row, $validation): ?array { $validation->add($row, 'public', 'document_publish_' . $cause); return null; };
		$library = $this->library();
		if (!$library->manager() || $library->clientId() !== $this->clientId) return $refuse('role');
		if (empty($version['rights']['send'])) return $refuse('send');
		try {
			$name = (new Application_Service_PublicMedia($this->clientId, $library->userId()))->release((int)$entry['id'], (int)$version['id'], 'file', static fn(string $name): string => $name);
		} catch (DomainException $exception) {
			return $refuse($exception->getMessage() === 'MEDIA_TYPE' ? 'type' : 'unavailable');
		}
		$language = $this->language((string)$version['language']);
		if ((string)$version['language'] !== '' && $language === null) $validation->notice($row, 'language', 'document_language', ['language' => (string)$version['language']]);
		$title = (string)$entry['title'];
		$label = trim((string)$version['label']);
		return ['version' => (int)$version['id'], 'label' => $label, 'sha' => (string)$version['sha256'], 'size' => (int)$version['size'], 'name' => $name,
			// The downloads keep three-byte UTF-8 titles: another title is taken from the file name.
			'title' => mb_strlen($title, 'UTF-8') <= 255 && !preg_match('/[\x{10000}-\x{10FFFF}]/u', $title) ? $title : pathinfo($name, PATHINFO_FILENAME),
			'doctype' => in_array($entry['doctype'], Application_Service_Documents::DOCTYPES, true) ? $entry['doctype'] : null, 'language' => $language,
			'revision' => $label === '' || preg_match('/[\x{10000}-\x{10FFFF}]/u', $label) ? null : mb_substr($label, 0, 64, 'UTF-8'), 'validfrom' => $version['validfrom'], 'validuntil' => $version['validuntil']];
	}

	// Publishes one planned version: a download with its content only takes its position, else a copy is staged with its
	// download, hidden until commit() placed the file.
	private function publish(int $item, array $entry): void
	{
		$plan = $entry['publication'];
		$copy = $this->copy($item, $plan['sha'], $plan['size']);
		if ($copy) {
			if ($plan['ordering'] !== null && $plan['ordering'] !== $copy['ordering']) $this->db->update('media', ['ordering' => $plan['ordering']], ['id = ?' => $copy['id'], 'clientid = ?' => $this->clientId]);
			return;
		}
		$library = $this->library();
		if (!$library || !$library->manager() || $library->clientId() !== $this->clientId) throw new DomainException('MEDIA_DOCUMENTS');
		(new Application_Service_PublicMedia($this->clientId, $library->userId()))->release($entry['document'], $plan['version'], 'file', function (string $name, string $tmp, array $version) use ($item, $entry, $plan, $library): void {
			if (empty($version['rights']['send']) || $name !== $plan['name'] || filesize($tmp) !== $plan['size'] || hash_file('sha256', $tmp) !== $plan['sha']) throw new DomainException('MEDIA_UNAVAILABLE');
			$staged = $this->staging() . '/' . bin2hex(random_bytes(16));
			if (!@copy($tmp, $staged)) throw new DomainException('MEDIA_STORAGE');
			$this->staged[$staged] = [$name, 0, $plan['title']];
			$fields = ['title' => $plan['title'], 'url' => $name, 'doctype' => $plan['doctype'], 'language' => $plan['language'], 'revision' => $plan['revision'], 'validfrom' => $plan['validfrom'], 'validuntil' => $plan['validuntil']];
			// Without a position the copy follows the item's downloads.
			$ordering = $plan['ordering'] ?? (int)$this->db->fetchOne('SELECT COALESCE(MAX(ordering), 0) + 1 FROM media WHERE clientid = ? AND module = ? AND controller = ? AND parentid = ? AND type = ? AND deleted = 0',
				[$this->clientId, 'items', 'item', $item, 'download']);
			$id = (new Application_Model_DbTable_Media(['db' => $this->db]))->setClientId($this->clientId)->create($fields + ['parentid' => $item, 'module' => 'items', 'controller' => 'item', 'type' => 'download', 'ordering' => $ordering, 'deleted' => 1]);
			$this->staged[$staged][1] = $id;
			$this->db->insert('librarylog', ['clientid' => $library->clientId(), 'fileid' => $plan['version'], 'knowledgeid' => $entry['document'], 'action' => 'published', 'actor' => $library->userId(), 'created' => gmdate('Y-m-d H:i:s')]);
		});
	}

	// A download of the item with this content (its file in the downloads folder), as ['id', 'ordering'], or null.
	private function copy(int $item, string $sha, int $size): ?array
	{
		$folder = $this->folder();
		$this->media[$item] ??= $this->db->fetchAll('SELECT id, url, ordering FROM media WHERE clientid = ? AND module = ? AND controller = ? AND parentid = ? AND type = ? AND deleted = 0 ORDER BY ordering, id',
			[$this->clientId, 'items', 'item', $item, 'download']);
		foreach ($this->media[$item] as $media) {
			$name = basename((string)$media['url']);
			$path = $folder . '/' . $name;
			if ($name === '' || $name !== (string)$media['url'] || !is_file($path) || is_link($path) || filesize($path) !== $size) continue;
			if (($this->hashes[$path] ??= hash_file('sha256', $path)) === $sha) return ['id' => (int)$media['id'], 'ordering' => (int)$media['ordering']];
		}
		return null;
	}

	// The one language of the tenant with the language code of a version (de: de_DE), or null.
	private function language(string $code): ?string
	{
		if ($code === '') return null;
		$this->languages ??= array_map('strval', array_keys((new Application_Model_DbTable_Language())->setClientId($this->clientId)->getLanguages()));
		$matches = array_values(array_filter($this->languages, static fn(string $language) => strtolower(substr($language, 0, 2)) === strtolower($code)));
		return count($matches) === 1 ? $matches[0] : null;
	}

	// The tenant's public downloads of items.
	private function folder(): string
	{
		return realpath(BASE_PATH) . '/media/' . (new DEEC_Directory())->getShortUrl($this->clientId) . '/downloads';
	}

	// The private folder for copies until the import's commit, outside the public media; old leftovers are removed.
	private function staging(): string
	{
		$directory = realpath(BASE_PATH) . '/files/import/downloads';
		if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) throw new DomainException('MEDIA_STORAGE');
		foreach (new DirectoryIterator($directory) as $file) {
			if ($file->isFile() && preg_match('/^[0-9a-f]{32}$/D', $file->getFilename()) && $file->getMTime() < time() - self::STALE) @unlink($file->getPathname());
		}
		return $directory;
	}

	/**
	 * Places a staged copy in the downloads under $name or the next free name (name-1.pdf, …). link() takes a name
	 * atomically and never replaces a file; across file systems the copy is first written next to its place under a
	 * hidden name. Returns the name, or null.
	 */
	private function place(string $staged, string $name): ?string
	{
		$directory = $this->folder();
		try {
			DEEC_Emailattachment::checkPath($directory);
		} catch (InvalidArgumentException $exception) {
			return null;
		}
		if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) return null;
		if (realpath($directory) !== $directory) return null;
		$source = $directory . '/.publish-' . basename($staged);
		if (!@link($staged, $source) && !@copy($staged, $source)) return null;
		@chmod($source, 0664);
		$extension = pathinfo($name, PATHINFO_EXTENSION);
		$stem = $extension === '' ? $name : substr($name, 0, -strlen($extension) - 1);
		try {
			for ($counter = 0; $counter < 1000; $counter++) {
				$candidate = $stem . ($counter ? '-' . $counter : '') . ($extension === '' ? '' : '.' . $extension);
				if (@link($source, $directory . '/' . $candidate)) return $candidate;
			}
			return null;
		} finally {
			@unlink($source);
		}
	}
}
