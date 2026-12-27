<?php

/**
 * Where the files of the documents lie and their move into the protected library (DEEC_Storage::library()), for the
 * operator. A read-only inventory per tenant; a copy into the library in bounded steps that can be repeated and
 * continued at any time; and the way back, a copy into the older place below files/mail for returning to an earlier
 * version of DEWAWI. Only contents a version of the same tenant refers to are copied, size and SHA-256 checked before
 * and after; an intact target is kept, nothing is replaced and nothing is deleted. Reading uses the library first and
 * the older place only while a content is not in the library (Application_Service_Documents::file()).
 */
final class Application_Service_DocumentStorage
{
	// Contents per step and the time a step may take.
	public const STEP = 100;
	public const SECONDS = 20;
	public const PROBLEMS = 50;

	public function __construct(private Zend_Db_Adapter_Abstract $db) {}

	/** The tenants whose documents have files, with their names. @return array<int, string> */
	public function tenants(): array
	{
		$rows = $this->db->fetchAll('SELECT f.clientid, MAX(c.company) AS company FROM libraryversion f LEFT JOIN client c ON c.id = f.clientid GROUP BY f.clientid ORDER BY f.clientid');
		return array_combine(array_map('intval', array_column($rows, 'clientid')), array_map('strval', array_column($rows, 'company')));
	}

	/** The older place of a content: below the tenant's mail storage, where documents were kept before the library. */
	public static function old(int $clientId, string $sha256): string
	{
		return Mail_Model_Database::knowledgePath($clientId, $sha256);
	}

	/** Where a new content is written: the library once it is protected, the older place before. */
	public static function place(int $clientId, string $sha256): string
	{
		return DEEC_Storage::protection()['state'] === 'protected' ? DEEC_Storage::library($clientId, $sha256) : self::old($clientId, $sha256);
	}

	/**
	 * Records a content of the tenant once (librarycontent) before a version refers to it; a content known already is
	 * left as it is. Runs in the caller's transaction.
	 */
	public static function content(Zend_Db_Adapter_Abstract $db, int $clientId, string $sha256, int $size, string $contenttype, string $now): void
	{
		$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id', [$clientId, $sha256, $size, $contenttype, $now]);
	}

	/**
	 * A content of the tenant's documents: from the library, from the older place only while the library has nothing under
	 * its name. A damaged file in the library is an error, never answered from the older place.
	 * @throws RuntimeException STORAGE_UNREADABLE (404)
	 */
	public static function read(int $clientId, string $sha256, int $size): string
	{
		$library = DEEC_Storage::library($clientId, $sha256);
		return DEEC_Storage::read(DEEC_Storage::state($library, $size, $sha256, false) === 'missing' ? self::old($clientId, $sha256) : $library, $size, $sha256);
	}

	/**
	 * read() as an open, checked handle (DEEC_Storage::open()), from the same place read() would take: for reading a
	 * large document in parts without holding it in memory. The caller closes it.
	 * @return resource
	 * @throws RuntimeException STORAGE_UNREADABLE (404)
	 */
	public static function open(int $clientId, string $sha256, int $size)
	{
		$library = DEEC_Storage::library($clientId, $sha256);
		return DEEC_Storage::open(DEEC_Storage::state($library, $size, $sha256, false) === 'missing' ? self::old($clientId, $sha256) : $library, $size, $sha256);
	}

	/**
	 * Where the contents of a tenant's versions lie, each content once: files, library (intact in the library), old (only
	 * in the older place), missing (intact nowhere), conflict (in the library, but not intact: used by nobody, replaced
	 * by nothing), and files in either place that no version refers to (left; also unfinished temporary files). Without
	 * $hash only the size is compared (a quick view); with it the SHA-256 too.
	 * @return array{files: int, library: int, old: int, missing: int, conflict: int, left: array{library: int, old: int}, problems: array<int, array{id: int, state: string}>}
	 */
	public function inventory(int $clientId, bool $hash = false): array
	{
		$result = ['files' => 0, 'library' => 0, 'old' => 0, 'missing' => 0, 'conflict' => 0, 'left' => ['library' => 0, 'old' => 0], 'problems' => []];
		$known = [];
		foreach ($this->contents($clientId, '', PHP_INT_MAX) as $content) {
			$known[$content['sha256']] = true;
			$result['files']++;
			$state = $this->where($clientId, $content, $hash);
			$result[$state]++;
			if (in_array($state, ['missing', 'conflict'], true) && count($result['problems']) < self::PROBLEMS) $result['problems'][] = ['id' => $content['id'], 'state' => $state];
		}
		$short = (new DEEC_Directory())->getShortUrl($clientId);
		foreach (['library' => DEEC_Storage::LIBRARY . '/' . $short, 'old' => 'files/mail/' . $short . '/knowledge'] as $place => $relative) {
			foreach (glob(realpath(BASE_PATH) . '/' . $relative . '/[0-9a-f][0-9a-f]/*') ?: [] as $path) {
				if (!isset($known[basename($path)])) $result['left'][$place]++;
			}
		}
		return $result;
	}

	/**
	 * One step of copying a tenant's contents into the library: up to $limit contents after $after (in the order of their
	 * SHA-256), each checked. copied, kept (already intact there), missing (intact nowhere), conflict (the library holds
	 * something else under its name: left as it is), next (where the next step goes on), done (no content after it).
	 * Only once the library is protected (DEEC_Storage::protection()).
	 * @return array{checked: int, copied: int, kept: int, missing: int, conflict: int, next: string, done: bool}
	 * @throws DomainException STORAGE_UNPROTECTED; RuntimeException STORAGE_UNAVAILABLE (the storage cannot be written)
	 */
	public function copy(int $clientId, string $after = '', int $limit = self::STEP): array
	{
		if (DEEC_Storage::protection()['state'] !== 'protected') throw new DomainException('STORAGE_UNPROTECTED');
		return $this->step($clientId, $after, $limit, static fn(int $client, string $sha): array => [self::old($client, $sha), DEEC_Storage::library($client, $sha)]);
	}

	/**
	 * The way back before returning to an earlier version of DEWAWI, which reads the older place only: one step of copying
	 * contents that are only in the library (new uploads since the move) into the older place, as copy() does.
	 * @return array{checked: int, copied: int, kept: int, missing: int, conflict: int, next: string, done: bool}
	 */
	public function back(int $clientId, string $after = '', int $limit = self::STEP): array
	{
		return $this->step($clientId, $after, $limit, static fn(int $client, string $sha): array => [DEEC_Storage::library($client, $sha), self::old($client, $sha)]);
	}

	// Copies from the first place of $places to the second where the second has no intact file yet.
	private function step(int $clientId, string $after, int $limit, callable $places): array
	{
		$result = ['checked' => 0, 'copied' => 0, 'kept' => 0, 'missing' => 0, 'conflict' => 0, 'next' => $after, 'done' => true];
		$until = microtime(true) + self::SECONDS;
		$contents = $this->contents($clientId, $after, max(1, $limit) + 1);
		foreach (array_slice($contents, 0, max(1, $limit)) as $content) {
			if (microtime(true) > $until) break;
			[$from, $to] = $places($clientId, $content['sha256']);
			$target = DEEC_Storage::state($to, $content['size'], $content['sha256']);
			if ($target === 'ok') $result['kept']++;
			elseif ($target !== 'missing') $result['conflict']++;
			elseif (DEEC_Storage::state($from, $content['size'], $content['sha256']) !== 'ok') $result['missing']++;
			else {
				try {
					DEEC_Storage::write($to, DEEC_Storage::read($from, $content['size'], $content['sha256']), $content['sha256']);
					$result[DEEC_Storage::state($to, $content['size'], $content['sha256']) === 'ok' ? 'copied' : 'conflict']++;
				} catch (RuntimeException $exception) {
					if ($exception->getMessage() !== 'STORAGE_CONFLICT') throw $exception;
					$result['conflict']++;
				}
			}
			$result['checked']++;
			$result['next'] = $content['sha256'];
		}
		$result['done'] = $result['checked'] === count($contents);
		return $result;
	}

	// Where a content is intact: library, old, missing, or conflict when the library holds something else under its name.
	private function where(int $clientId, array $content, bool $hash): string
	{
		$library = DEEC_Storage::state(DEEC_Storage::library($clientId, $content['sha256']), $content['size'], $content['sha256'], $hash);
		if ($library === 'ok') return 'library';
		if ($library !== 'missing') return 'conflict';
		return DEEC_Storage::state(self::old($clientId, $content['sha256']), $content['size'], $content['sha256'], $hash) === 'ok' ? 'old' : 'missing';
	}

	/** The contents the tenant's versions refer to, each once, in the order of their SHA-256. @return array<int, array{sha256: string, size: int, id: int}> */
	private function contents(int $clientId, string $after, int $limit): array
	{
		$rows = $this->db->fetchAll('SELECT sha256, MAX(size) AS size, MIN(id) AS id FROM libraryversion WHERE clientid = ? AND sha256 > ? GROUP BY sha256 ORDER BY sha256 LIMIT ' . (int)min($limit, 1000000),
			[$clientId, $after]);
		return array_map(static fn(array $row): array => ['sha256' => (string)$row['sha256'], 'size' => (int)$row['size'], 'id' => (int)$row['id']], $rows);
	}
}
