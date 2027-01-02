<?php

/**
 * Processing cases of large manufacturer documents (the source path, docs/documents.md "Large manufacturer documents"):
 * a case (sourcejob) of the owner tenant of the items names library versions (sourcejobfile) that the background worker
 * (Items_Service_SourceWorker, application/cli/source-worker.php) reads in parts of BLOCK pages (sourcejobblock), each
 * written once. No HTTP request reads a document; this class only records and shows.
 *
 * - A file is a version of the case creator's own library (the home tenant of Application_Service_Documents::home(),
 *   never a record document), which the creator reads and which is not withdrawn: checked when it is added and again
 *   each time the worker reads it.
 * - The manufacturer of a case belongs to the case tenant and is not deleted, checked on every save.
 * - Results are shown only to users of the case tenant who read the source version, checked on every call; seeing the
 *   case is not enough. Every part is checked against its SHA-256, and a file counts as complete only when its parts
 *   cover pages 1 to its last page without a gap, each part read, and the reader confirmed the end (complete()).
 * - Errors are codes of ERRORS only, never the text of an exception, a path or content of a document.
 */
final class Items_Service_Source
{
	// Largest document of the source path: only with the process limits of the reader (DEEC_Pdf_Reader::limited()),
	// otherwise the limit of the ordinary reader (DEEC_Pdf_Tables::SIZE).
	public const SIZE = 167772160;
	// Pages read at most; a longer document stays partial (error pages).
	public const PAGES = 400;
	// Pages of one part, and per file the reader time, words and cells in total, over every slice and restart.
	public const BLOCK = 5;
	public const SECONDS = 900;
	public const WORDS = 1000000;
	public const CELLS = 250000;
	// Result of one part and of all parts of a file (the database must allow packets of BLOCK_RESULT, the default of
	// max_allowed_packet in MariaDB is 16 MiB).
	public const BLOCK_RESULT = 4194304;
	public const FILE_RESULT = 16777216;
	public const ERRORS = ['size', 'pages', 'scan', 'unclear', 'protected', 'defect', 'limit', 'failed', 'sha256', 'withdrawn', 'rights', 'unavailable', 'storage'];
	private const TITLE = 255;

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private int $userId;
	// The key and result of the last result() of this process, one only, so that memory stays that of one result.
	private static ?array $last = null;

	// The owner tenant of the items and the user of the request.
	public function __construct()
	{
		$items = new Items_Model_DbTable_Item();
		$this->db = $items->getAdapter();
		$this->clientId = $items->getClientId();
		$this->userId = (int)(((array)Zend_Registry::get('User'))['id'] ?? 0);
	}

	public static function allowed(): bool
	{
		return (new DEEC_Permission((array)Zend_Registry::get('User')))->hasPermission('items', 'item', 'edit');
	}

	/** The largest document the source path reads on this installation. */
	public static function limit(): int
	{
		return DEEC_Pdf_Reader::limited() ? self::SIZE : DEEC_Pdf_Tables::SIZE;
	}

	/** Whether the manufacturer belongs to the tenant and is not deleted (none is allowed). */
	public static function manufacturer(Zend_Db_Adapter_Abstract $db, int $clientId, ?int $id): bool
	{
		return $id === null || (bool)$db->fetchOne('SELECT 1 FROM manufacturer WHERE clientid = ? AND id = ? AND deleted = 0', [$clientId, $id]);
	}

	/** A new open case; returns its id. */
	public function create(string $title, ?int $manufacturerId): int
	{
		$this->require();
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > self::TITLE) throw new DomainException('ITEMS_SOURCE_TITLE');
		if (!self::manufacturer($this->db, $this->clientId, $manufacturerId)) throw new DomainException('ITEMS_SOURCE_MANUFACTURER');
		$now = $this->db->fetchOne('SELECT NOW()');
		$this->db->insert('sourcejob', ['clientid' => $this->clientId, 'title' => $title, 'manufacturerid' => $manufacturerId,
			'created' => $now, 'createdby' => $this->userId, 'modified' => $now, 'modifiedby' => $this->userId]);
		return (int)$this->db->lastInsertId();
	}

	/** The open case of a manufacturer of the tenant that was changed last (id, title), or null. */
	public function current(int $manufacturerId): ?array
	{
		$this->require();
		if (!self::manufacturer($this->db, $this->clientId, $manufacturerId)) throw new DomainException('ITEMS_SOURCE_MANUFACTURER');
		$job = $this->db->fetchRow('SELECT id, title FROM sourcejob WHERE clientid = ? AND manufacturerid = ? AND closed IS NULL ORDER BY modified DESC, id DESC LIMIT 1', [$this->clientId, $manufacturerId]);
		return $job ? ['id' => (int)$job['id'], 'title' => $job['title']] : null;
	}

	/**
	 * The files of an open case of the tenant for the page, newest first: state, error, pages, how far they are read and
	 * how many of the pages read gave no text (scan); a page whose columns the reader could not make out (unclear) does
	 * not count as read and is named. The file name only for a user who reads the source version (otherwise the file shows
	 * without name and result).
	 * @return list<array{id: int, name: ?string, state: string, error: ?string, pages: ?int, read: int, scan: int, unclear: list<int>, complete: bool, visible: bool}>
	 */
	public function files(int $jobId): array
	{
		$this->require();
		if (!$this->db->fetchOne('SELECT 1 FROM sourcejob WHERE clientid = ? AND id = ? AND closed IS NULL', [$this->clientId, $jobId])) throw new DomainException('ITEMS_SOURCE_NOT_FOUND');
		$documents = Application_Service_Documents::home();
		$rights = $documents ? $documents->rights() : [];
		$files = [];
		foreach ($this->db->fetchAll('SELECT f.id, f.sourceclientid, f.versionid, f.state, f.error, f.pages, v.filename FROM sourcejobfile f LEFT JOIN libraryversion v ON v.clientid = f.sourceclientid AND v.id = f.versionid'
			. ' WHERE f.clientid = ? AND f.jobid = ? ORDER BY f.id DESC', [$this->clientId, $jobId]) as $file) {
			$visible = $documents && $documents->clientId() === (int)$file['sourceclientid'] && ($rights[(int)$file['versionid']]['read'] ?? false);
			$blocks = $visible ? self::blocks($this->db, $this->clientId, $jobId, (int)$file['id'], false) : [];
			$read = $scan = 0;
			$unclear = [];
			foreach ($blocks as $block) if ($block['state'] === 'ok') {
				$read += (int)$block['lastpage'] - (int)$block['firstpage'] + 1;
				$states = array_values((array)json_decode((string)$block['states'], true));
				$scan += count(array_keys($states, 'ocr', true));
				foreach (array_keys($states, 'unclear', true) as $index) $unclear[] = (int)$block['firstpage'] + $index;
			}
			$files[] = ['id' => (int)$file['id'], 'name' => $visible ? $file['filename'] : null, 'state' => $file['state'], 'error' => $file['error'], 'pages' => $file['pages'] === null ? null : (int)$file['pages'],
				'read' => $read - count($unclear), 'scan' => $scan, 'unclear' => $unclear, 'complete' => $visible && $file['state'] === 'done', 'visible' => $visible];
		}
		return $files;
	}

	/**
	 * Adds a PDF version of the own library to an open case, for the worker to read; the same content again in the same
	 * case gives the file it already has. Returns the id of the file.
	 */
	public function capture(int $jobId, int $versionId): int
	{
		$this->require();
		$documents = Application_Service_Documents::home();
		if (!$documents) throw new DomainException('MESSAGES_ACCESS_DENIED');
		$this->db->beginTransaction();
		return $this->inside(function () use ($documents, $jobId, $versionId): int {
			$job = $this->db->fetchRow('SELECT id, manufacturerid FROM sourcejob WHERE clientid = ? AND id = ? AND closed IS NULL FOR UPDATE', [$this->clientId, $jobId]);
			if (!$job) throw new DomainException('ITEMS_SOURCE_NOT_FOUND');
			if (!self::manufacturer($this->db, $this->clientId, $job['manufacturerid'] === null ? null : (int)$job['manufacturerid'])) throw new DomainException('ITEMS_SOURCE_MANUFACTURER');
			$version = self::version($documents, $versionId);
			if (!is_array($version)) throw new DomainException($version === 'withdrawn' ? 'ITEMS_SOURCE_WITHDRAWN' : 'ITEMS_SOURCE_NOT_FOUND');
			if ($version['contenttype'] !== 'application/pdf') throw new DomainException('ITEMS_SOURCE_TYPE');
			if ((int)$version['size'] > self::limit()) throw new DomainException('ITEMS_SOURCE_SIZE');
			$known = $this->db->fetchOne('SELECT id FROM sourcejobfile WHERE clientid = ? AND jobid = ? AND sha256 = ?', [$this->clientId, $jobId, $version['sha256']]);
			if ($known) return (int)$known;
			$now = $this->db->fetchOne('SELECT NOW()');
			$this->db->insert('sourcejobfile', ['clientid' => $this->clientId, 'jobid' => $jobId, 'sourceclientid' => $documents->clientId(), 'versionid' => $versionId,
				'sha256' => $version['sha256'], 'kind' => 'pdf', 'state' => 'pending', 'created' => $now, 'createdby' => $this->userId, 'modified' => $now]);
			$id = (int)$this->db->lastInsertId();
			$this->db->update('sourcejob', ['modified' => $now, 'modifiedby' => $this->userId], ['clientid = ?' => $this->clientId, 'id = ?' => $jobId]);
			return $id;
		});
	}

	/**
	 * A version as $documents' user may use it for the source path: the row (contenttype, size, sha256) when they read it
	 * and it is not withdrawn, else the code withdrawn or rights. Record documents are never among them.
	 */
	public static function version(Application_Service_Documents $documents, int $versionId): array|string
	{
		$rights = $documents->rights()[$versionId] ?? null;
		if (!$rights || !$rights['read']) return 'rights';
		$version = $documents->db()->fetchRow('SELECT contenttype, size, sha256, withdrawn FROM libraryversion WHERE clientid = ? AND id = ?', [$documents->clientId(), $versionId]);
		if (!$version) return 'rights';
		return $version['withdrawn'] === null ? $version : 'withdrawn';
	}

	/**
	 * What the worker has read of a file, for a user of the case tenant who reads its source version: its pages (as far as
	 * known; the count of the file is progress only), the ranges read and missing, whether it is complete and the tables
	 * of the parts read, joined across pages. A part whose result does not match its SHA-256 counts as missing.
	 * @return array{state: string, error: ?string, pages: ?int, read: array, missing: array, complete: bool, tables: array}
	 */
	public function result(int $fileId): array
	{
		$this->require();
		$file = $this->db->fetchRow('SELECT id, jobid, sourceclientid, versionid, state, error, pages FROM sourcejobfile WHERE clientid = ? AND id = ?', [$this->clientId, $fileId]);
		$documents = Application_Service_Documents::home();
		if (!$file || !$documents || $documents->clientId() !== (int)$file['sourceclientid'] || !($documents->rights()[(int)$file['versionid']]['read'] ?? false)) throw new DomainException('ITEMS_SOURCE_NOT_FOUND');
		// A page view reads the same file for several rules (KO on A1): the last result is used again while the file and the
		// checksums of its parts, stored and as its result now reads, are the same.
		$key = hash('sha256', json_encode([$this->clientId, $file, $this->db->fetchAll('SELECT firstpage, lastpage, state, result_sha256, SHA2(result_json, 256) AS actual FROM sourcejobblock'
			. ' WHERE clientid = ? AND jobid = ? AND fileid = ? ORDER BY firstpage', [$this->clientId, (int)$file['jobid'], $fileId])], JSON_THROW_ON_ERROR));
		if (self::$last !== null && hash_equals(self::$last[0], $key)) return self::$last[1];
		$blocks = self::blocks($this->db, $this->clientId, (int)$file['jobid'], $fileId, true);
		$tables = $dates = [];
		foreach ($blocks as $block) if ($block['result'] !== null) {
			array_push($tables, ...$block['result']['tables']);
			// The dates the pages name as the document's validity (DEEC_Pdf_Tables, B1); results read before have none.
			foreach ($block['result']['pages'] as $page) foreach ((array)($page['dates'] ?? []) as $date) if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) $dates[$date] = true;
		}
		$read = $missing = [];
		$next = 1;
		foreach ($blocks as $block) {
			if ($block['result'] === null) continue;
			if ((int)$block['firstpage'] > $next) $missing[] = [$next, (int)$block['firstpage'] - 1];
			$read[] = [(int)$block['firstpage'], (int)$block['lastpage']];
			$next = (int)$block['lastpage'] + 1;
		}
		$last = $file['pages'] === null ? null : (int)$file['pages'];
		if ($last !== null && $next <= $last) $missing[] = [$next, $last];
		$result = ['state' => $file['state'], 'error' => $file['error'], 'pages' => $last, 'read' => $read, 'missing' => $missing,
			'complete' => self::complete($file['state'], $blocks), 'tables' => DEEC_Pdf_Tables::merge($tables), 'dates' => array_keys($dates)];
		self::$last = [$key, $result];
		return $result;
	}

	/**
	 * The parts of a file in page order, each with its result decoded when it is ok and matches its SHA-256 (else null).
	 * Without $results only the counters of the results and the states of their pages are read (for the limits of the
	 * worker and the list of files).
	 * @return array<int, array{firstpage: int, lastpage: int, state: string, result: ?array}>
	 */
	public static function blocks(Zend_Db_Adapter_Abstract $db, int $clientId, int $jobId, int $fileId, bool $results): array
	{
		$rows = $db->fetchAll('SELECT firstpage, lastpage, state, ' . ($results ? 'result_json, result_sha256' : "LENGTH(result_json) AS length, JSON_VALUE(result_json, '$.words') AS words,"
			. " JSON_VALUE(result_json, '$.cells') AS cells, JSON_VALUE(result_json, '$.seconds') AS seconds, JSON_EXTRACT(result_json, '$.pages[*].state') AS states") . ' FROM sourcejobblock WHERE clientid = ? AND jobid = ? AND fileid = ? ORDER BY firstpage', [$clientId, $jobId, $fileId]);
		if (!$results) return $rows;
		foreach ($rows as &$row) {
			$valid = $row['state'] === 'ok' && is_string($row['result_json']) && is_string($row['result_sha256']) && hash_equals($row['result_sha256'], hash('sha256', $row['result_json']));
			$decoded = $valid ? json_decode($row['result_json'], true) : null;
			$row['result'] = is_array($decoded) && is_array($decoded['pages'] ?? null) && is_array($decoded['tables'] ?? null) ? $decoded : null;
			unset($row['result_json'], $row['result_sha256']);
		}
		return $rows;
	}

	/**
	 * Whether a file is read completely: the worker finished it as done, its parts start at page 1 and follow each other
	 * without gap, every part but the last has BLOCK pages, and each is ok with a result matching its SHA-256.
	 */
	public static function complete(string $state, array $blocks): bool
	{
		if ($state !== 'done' || !$blocks) return false;
		$next = 1;
		foreach (array_values($blocks) as $index => $block) {
			$pages = (int)$block['lastpage'] - (int)$block['firstpage'] + 1;
			if ((int)$block['firstpage'] !== $next || $pages < 1 || $pages > self::BLOCK || $pages < self::BLOCK && $index < count($blocks) - 1 || ($block['result'] ?? null) === null) return false;
			$next = (int)$block['lastpage'] + 1;
		}
		return true;
	}

	private function inside(callable $change)
	{
		try {
			$result = $change();
			$this->db->commit();
			return $result;
		} catch (Throwable $error) {
			$this->db->rollBack();
			throw $error;
		}
	}

	private function require(): void
	{
		if (!self::allowed()) throw new DomainException('MESSAGES_ACCESS_DENIED');
	}
}
