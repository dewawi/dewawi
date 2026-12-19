<?php

/**
 * Packages of documents ("Dateipakete"): named choices of documents of the tenant's store (Application_Service_Documents),
 * e.g. the data sheet and the installation manual of one model for an offer. A package holds documents, not versions or
 * copies: when it is used, the valid version in the language asked for is proposed per document. A package grants
 * nothing: every document keeps its own decisions, readers see only the documents they read (and only that the package
 * is not complete for them, never which or how many are hidden), and taking a document out or dissolving a package
 * leaves the documents as they are. Managers keep packages; everyone with the page uses them.
 */
final class Application_Service_DocumentPackages
{
	public const NAME = 120;
	public const ITEMS = 50;

	private int $clientId;

	public function __construct(private Zend_Db_Adapter_Abstract $db, private Application_Service_Documents $documents)
	{
		$this->clientId = $documents->clientId();
	}

	/**
	 * The packages this user sees (managers: all; staff: those with a document they read), with the number of their
	 * documents this user reads and whether some are hidden from them.
	 * @return array<int, array{id: int, name: string, count: int, partial: bool}>
	 */
	public function all(): array
	{
		if (!$this->documents->page()) return [];
		$items = [];
		foreach ($this->db->fetchAll('SELECT packageid, knowledgeid FROM mailknowledgepackageitem WHERE clientid = ?', [$this->clientId]) as $row) $items[(int)$row['packageid']][] = (int)$row['knowledgeid'];
		$packages = [];
		foreach ($this->db->fetchAll('SELECT id, name FROM mailknowledgepackage WHERE clientid = ? ORDER BY name, id', [$this->clientId]) as $row) {
			$ids = $items[(int)$row['id']] ?? [];
			$count = count(array_filter($ids, fn(int $id) => $this->documents->reads($id)));
			if ($count || $this->documents->manager()) $packages[] = ['id' => (int)$row['id'], 'name' => $row['name'], 'count' => $count, 'partial' => $count < count($ids)];
		}
		return $packages;
	}

	/**
	 * A package for use in a language (de, en; null: no wish): per document this user reads its proposed version and
	 * state: ok (valid and sendable, in the language asked for or without language), language (only in one other
	 * language), blocked (valid but not released for sending), ambiguous (only in several other languages: versions
	 * lists the newest of each to choose from) or missing (no valid version). partial: documents are hidden from this user.
	 * @throws RuntimeException 404 when the user does not see the package
	 */
	public function package(int $id, ?string $language): array
	{
		$row = $this->row($id);
		$ids = array_map('intval', $this->db->fetchCol('SELECT knowledgeid FROM mailknowledgepackageitem WHERE clientid = ? AND packageid = ? ORDER BY position, id', [$this->clientId, $id]));
		$items = [];
		foreach ($ids as $documentId) {
			$entry = $this->documents->entry($documentId);
			if ($entry !== null) $items[] = ['document' => $entry] + self::choose($entry['all'], $language);
		}
		if (!$items && !$this->documents->manager()) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		return ['id' => $id, 'name' => $row['name'], 'language' => $language, 'items' => $items, 'partial' => count($items) < count($ids)];
	}

	/**
	 * The version to propose of a document's versions (newest first, each with its rights): the newest valid one in the
	 * language asked for that may be sent (else the newest valid one), else without language, else of the only other
	 * language.
	 * @return array{state: string, version: ?array, versions: array}
	 */
	public static function choose(array $versions, ?string $language): array
	{
		$groups = [];
		foreach ($versions as $version) {
			if ($version['withdrawn'] !== null || !$version['rights']['read'] || !$version['rights']['valid']) continue;
			$groups[(string)$version['language']][] = $version;
		}
		// A version that may be sent first (a newer one not released for sending does not replace it), then the newest
		// valid: the later start of validity, then the later version.
		foreach ($groups as &$group) usort($group, static fn(array $a, array $b) => [$b['rights']['send'], $b['validfrom'] ?? '', (int)$b['id']] <=> [$a['rights']['send'], $a['validfrom'] ?? '', (int)$a['id']]);
		unset($group);
		if (!$groups) return ['state' => 'missing', 'version' => null, 'versions' => []];
		$other = false;
		if ($language !== null && isset($groups[$language])) $version = $groups[$language][0];
		elseif (isset($groups[''])) $version = $groups[''][0];
		elseif (count($groups) === 1) { $version = current($groups)[0]; $other = $language !== null; }
		else return ['state' => 'ambiguous', 'version' => null, 'versions' => array_map(static fn(array $group) => $group[0], array_values($groups))];
		return ['state' => !$version['rights']['send'] ? 'blocked' : ($other ? 'language' : 'ok'), 'version' => $version, 'versions' => []];
	}

	/** Creates a package with chosen documents (managers). @return int its id */
	public function create(string $name, array $documentIds): int
	{
		return $this->change(function (string $now) use ($name, $documentIds): int {
			$name = $this->freeName($name);
			$this->db->insert('mailknowledgepackage', ['clientid' => $this->clientId, 'name' => $name, 'created' => $now, 'createdby' => $this->documents->userId(), 'modified' => $now, 'modifiedby' => $this->documents->userId()]);
			$id = (int)$this->db->lastInsertId();
			$this->insert($id, $documentIds, $now);
			return $id;
		});
	}

	/** Adds chosen documents to a package (managers); documents already in it stay once. @return int the number added */
	public function add(int $id, array $documentIds): int
	{
		return $this->change(function (string $now) use ($id, $documentIds): int {
			$this->row($id, true);
			return $this->insert($id, $documentIds, $now);
		});
	}

	/** Takes a document out of a package (managers); the document stays as it is. */
	public function remove(int $id, int $documentId): void
	{
		$this->change(function (string $now) use ($id, $documentId): void {
			$this->row($id, true);
			$this->db->delete('mailknowledgepackageitem', ['clientid = ?' => $this->clientId, 'packageid = ?' => $id, 'knowledgeid = ?' => $documentId]);
			$this->touch($id, $now);
		});
	}

	public function rename(int $id, string $name): void
	{
		$this->change(function (string $now) use ($id, $name): void {
			$this->row($id, true);
			$this->db->update('mailknowledgepackage', ['name' => $this->freeName($name, $id), 'modified' => $now, 'modifiedby' => $this->documents->userId()], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
		});
	}

	/** Dissolves a package (managers): the choice goes, every document in it stays as it is. */
	public function dissolve(int $id): void
	{
		$this->change(function () use ($id): void {
			$this->row($id, true);
			$this->db->delete('mailknowledgepackageitem', ['clientid = ?' => $this->clientId, 'packageid = ?' => $id]);
			$this->db->delete('mailknowledgepackage', ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
		});
	}

	private function row(int $id, bool $lock = false): array
	{
		$row = $this->db->fetchRow('SELECT id, name FROM mailknowledgepackage WHERE clientid = ? AND id = ?' . ($lock ? ' FOR UPDATE' : ''), [$this->clientId, $id]);
		if (!$row || !$this->documents->page()) throw new RuntimeException('DOCSTORE_NOT_FOUND', 404);
		return $row;
	}

	// The documents of the tenant among $documentIds not yet in the package, appended up to ITEMS.
	private function insert(int $id, array $documentIds, string $now): int
	{
		$documentIds = array_values(array_unique(array_filter(array_map('intval', $documentIds), fn(int $documentId) => $documentId > 0 && $this->documents->reads($documentId))));
		if (!$documentIds) throw new DomainException('DOCSTORE_NONE_CHOSEN');
		$present = array_map('intval', $this->db->fetchCol('SELECT knowledgeid FROM mailknowledgepackageitem WHERE clientid = ? AND packageid = ?', [$this->clientId, $id]));
		$new = array_values(array_diff($documentIds, $present));
		if (count($present) + count($new) > self::ITEMS) throw new DomainException('DOCSTORE_PACKAGE_FULL');
		$position = (int)$this->db->fetchOne('SELECT COALESCE(MAX(position), 0) FROM mailknowledgepackageitem WHERE clientid = ? AND packageid = ?', [$this->clientId, $id]);
		foreach ($new as $documentId) $this->db->insert('mailknowledgepackageitem', ['clientid' => $this->clientId, 'packageid' => $id, 'knowledgeid' => $documentId, 'position' => ++$position, 'created' => $now, 'createdby' => $this->documents->userId()]);
		$this->touch($id, $now);
		return count($new);
	}

	private function touch(int $id, string $now): void
	{
		$this->db->update('mailknowledgepackage', ['modified' => $now, 'modifiedby' => $this->documents->userId()], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
	}

	// A name for a package: one line, not empty, no other package of the tenant has it (also differing in case only).
	private function freeName(string $name, ?int $except = null): string
	{
		$name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
		if ($name === '' || !mb_check_encoding($name, 'UTF-8') || preg_match('/\p{Cc}|\p{Cf}/u', $name) || mb_strlen($name, 'UTF-8') > self::NAME) throw new DomainException('DOCSTORE_PACKAGE_INVALID_NAME');
		foreach ($this->db->fetchAll('SELECT id, name FROM mailknowledgepackage WHERE clientid = ?', [$this->clientId]) as $row) {
			if ((int)$row['id'] !== $except && mb_strtolower($row['name'], 'UTF-8') === mb_strtolower($name, 'UTF-8')) throw new DomainException('DOCSTORE_PACKAGE_TAKEN');
		}
		return $name;
	}

	// A change of a manager in one transaction; changes of the tenant's packages wait for each other.
	private function change(callable $change)
	{
		if (!$this->documents->manager()) throw new RuntimeException('DOCSTORE_DENIED', 403);
		$this->db->beginTransaction();
		try {
			$this->db->fetchCol('SELECT id FROM mailknowledgepackage WHERE clientid = ? FOR UPDATE', [$this->clientId]);
			$result = $change(gmdate('Y-m-d H:i:s'));
			$this->db->commit();
			return $result;
		} catch (Throwable $exception) {
			if ($this->db->getConnection()->inTransaction()) $this->db->rollBack();
			throw $exception;
		}
	}
}
