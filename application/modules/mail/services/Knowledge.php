<?php

/**
 * The tenant's company knowledge for answers (Admin > Künstliche Intelligenz > Firmenwissen): documents the tenant's
 * administrators upload on purpose (single files, several or a chosen folder; never a drive scan), each a version of a
 * document (librarydocument, libraryversion) whose text is read locally (Mail_Service_Text) and kept page by page with
 * the item numbers found (librarypassage). Three decisions are kept apart: who may read it (every user of the
 * tenant with access to email, also for internal documents), whether it may back statements to customers (audience
 * customer; new versions stay internal) and whether its excerpts may go to the external AI (external, only for a version
 * released for customers). Who may read and use what is decided by folder, document and version and checked in one
 * place, Application_Service_Documents::rights(), for the user at hand. For answers only the current version of a document
 * counts: released for customers, not withdrawn, valid today and readable; a newer version replaces an older one only
 * once it is released and valid itself. Every change of release, permission, validity or withdrawal counts up the
 * version's revision, so a suggestion written with it (Mail_Service_Suggest) is never continued or taken after such a
 * change, also when it is undone at once. Only the own tenant: no parent or child tenant shares it. Files stay private
 * (Mail_Model_Database::knowledgePath()).
 */
final class Mail_Service_Knowledge
{
	public const AUDIENCES = ['internal', 'customer'];
	public const FILES = 10;
	public const TITLE = 200;
	public const LABEL = 40;
	// Readable statuses (Mail_Service_Text::extract()).
	public const READABLE = ['ok', 'partial'];
	// What a passage passes along at most, and how many passages an answer uses.
	public const EXCERPT = 1500;
	public const SOURCES = 3;
	public const LANGUAGES = ['de', 'en'];

	public function __construct(private Zend_Db_Adapter_Abstract $db, private int $clientId, private int $userId) {}

	// The one check of rights for this user, read anew for each use: rights changed elsewhere hold at once.
	private function access(): Application_Service_Documents
	{
		return new Application_Service_Documents($this->db, $this->clientId, $this->userId);
	}

	// Whether the user may open the documents page (its own permission, not access to email).
	public function page(): bool
	{
		return $this->access()->page();
	}

	/** Whether a user of the tenant may read its knowledge: an active administrator or a user with access to a mailbox. */
	public static function reader(Zend_Db_Adapter_Abstract $db, int $clientId, int $userId): bool
	{
		return (bool)$db->fetchOne("SELECT 1 FROM user u WHERE u.id = ? AND u.clientid = ? AND u.activated = 1 AND u.deleted = 0 AND (u.admin = 1"
			. " OR EXISTS (SELECT 1 FROM mailboxuser mu JOIN mailbox b ON b.clientid = mu.clientid AND b.id = mu.mailboxid AND b.deleted = 0 WHERE mu.clientid = u.clientid AND mu.userid = u.id)"
			. " OR EXISTS (SELECT 1 FROM mailbox b WHERE b.clientid = u.clientid AND b.type = 'personal' AND b.owneruserid = u.id AND b.deleted = 0))", [$userId, $clientId]);
	}

	/**
	 * Item numbers named in a text, upper case: codes of letters and digits joined by hyphens (DEMO-40-B, A-17) as items,
	 * short product names of capitals and digits (K40) as products.
	 * @return array{items: string[], products: string[]}
	 */
	public static function terms(string $text): array
	{
		preg_match_all('/(?<![\p{L}\p{N}-])(?=[A-Za-z0-9-]*\d)(?=[A-Za-z0-9-]*[A-Za-z])[A-Za-z0-9]{1,12}(?:-[A-Za-z0-9]{1,12}){1,4}(?![\p{L}\p{N}-])/u', $text, $items);
		preg_match_all('/(?<![\p{L}\p{N}-])[A-Z]{1,4}\d{1,5}[A-Z]?(?![\p{L}\p{N}-])/u', $text, $products);
		return ['items' => array_values(array_unique(array_map('strtoupper', $items[0]))), 'products' => array_values(array_unique($products[0]))];
	}

	/** The language of a text by its common words: de, en or null when unclear. */
	public static function language(string $text): ?string
	{
		$count = static fn(string $words): int => (int)preg_match_all('/\b(?:' . $words . ')\b/iu', $text);
		// Words of one language only: no single letters (variant "A") and nothing both share ("in").
		$de = $count('der|die|das|den|dem|und|ist|nicht|mit|für|eine?|zu|wir|sie|bitte|gehört|im|zur|von|welche[rs]?');
		$en = $count('the|and|is|not|with|for|to|we|you|please|belongs|of|are|this|that|which');
		return $de >= 2 * max(1, $en) ? 'de' : ($en >= 2 * max(1, $de) ? 'en' : null);
	}

	/**
	 * Title, version and language a file suggests: the name without its version mark, a version named in the name or on
	 * the first page ("v2", "Version 2", "Fassung 3"), the language of its text.
	 * @return array{title: string, label: string, language: ?string}
	 */
	public static function prefill(string $filename, string $text): array
	{
		$name = pathinfo($filename, PATHINFO_FILENAME);
		$label = preg_match('/(?:^|[\s_.-])(?:v|version|fassung)[\s_.-]?(\d{1,3}(?:\.\d{1,3})?)$/iu', $name, $match) ? $match[1] : '';
		$title = trim(preg_replace('/[\s_-]+/u', ' ', $label !== '' ? substr($name, 0, -strlen($match[0])) : $name) ?? '');
		if ($label === '' && preg_match('/\b(?:version|fassung)\s+(\d{1,3}(?:\.\d{1,3})?)\b/iu', mb_substr($text, 0, 2000, 'UTF-8'), $match)) $label = $match[1];
		return ['title' => mb_substr($title !== '' ? $title : $filename, 0, self::TITLE, 'UTF-8'), 'label' => $label, 'language' => self::language($text)];
	}

	/**
	 * Stores uploaded files (as PHP lists them; at most FILES per upload, other formats and the rest named) as new
	 * internal versions: of the document with the same title, otherwise of a new one. A file the tenant already has is
	 * named, not stored twice. Every file is read locally right away.
	 * @param array<int, array{name: string, type: string, tmp_name: string, size: int, error: int}> $files
	 * @return array{added: array<int, array{id: int, title: string, status: string}>, duplicate: string[], unsupported: string[], skipped: string[]}
	 */
	public function upload(array $files): array
	{
		$result = ['added' => [], 'duplicate' => [], 'unsupported' => [], 'skipped' => []];
		foreach ($files as $file) {
			$name = mb_substr(basename(str_replace('\\', '/', (string)$file['name'])), 0, 255, 'UTF-8');
			if ((int)$file['error'] === UPLOAD_ERR_NO_FILE || $name === '') continue;
			if ((int)$file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) { $result['skipped'][] = $name; continue; }
			$bytes = (int)$file['size'] > Mail_Service_Text::SIZE ? false : file_get_contents((string)$file['tmp_name'], false, null, 0, Mail_Service_Text::SIZE + 1);
			$kind = $bytes === false ? null : Mail_Service_Text::kind($name, (string)$file['type'], $bytes);
			if ($kind === null) { $result['unsupported'][] = $name; continue; }
			if (count($result['added']) >= self::FILES) { $result['skipped'][] = $name; continue; }
			$added = $this->add($name, $kind === 'pdf' ? 'application/pdf' : 'text/plain', $bytes, $kind);
			if ($added === null) $result['duplicate'][] = $name;
			else $result['added'][] = $added;
		}
		return $result;
	}

	/**
	 * The uploaded files of a multiple file field (also a chosen folder) as PHP lists them, one entry each.
	 * @return array<int, array{name: string, type: string, tmp_name: string, size: int, error: int}>
	 */
	public static function uploads($field): array
	{
		if (!is_array($field) || !is_array($field['name'] ?? null)) return [];
		$files = [];
		foreach (array_keys($field['name']) as $index) {
			if (!is_string($field['name'][$index] ?? null) || !is_string($field['tmp_name'][$index] ?? null)) continue;
			$files[] = ['name' => $field['name'][$index], 'type' => (string)($field['type'][$index] ?? ''), 'tmp_name' => $field['tmp_name'][$index], 'size' => (int)($field['size'][$index] ?? 0), 'error' => (int)($field['error'][$index] ?? UPLOAD_ERR_NO_FILE)];
		}
		return $files;
	}

	/**
	 * A file of the stock without folder (Application_Service_Documents::add()): a new version of the document there with the
	 * same title, else a new document only managers read until it is placed in a folder or opened for staff.
	 * @return ?array{id: int, title: string, status: string} null when the tenant already has this file
	 */
	public function add(string $filename, string $contenttype, string $bytes, string $kind): ?array
	{
		$added = $this->access()->add($filename, $contenttype, $bytes, $kind, null);
		return $added['result'] === 'unchanged' ? null : ['id' => $added['id'], 'title' => $added['title'], 'status' => $added['status']];
	}

	/**
	 * Changes a version as the form showed it ($revision): title of its document, version label, language, validity,
	 * release for customer answers and the permission for external AI (only with that release; ends with it). Release
	 * needs readable text. Every change of release, permission or validity counts up the revision.
	 * @throws DomainException KNOWLEDGE_CONFLICT, KNOWLEDGE_INVALID, KNOWLEDGE_UNREADABLE, KNOWLEDGE_WITHDRAWN; RuntimeException 404
	 */
	public function update(int $fileId, int $revision, array $values): void
	{
		$title = trim(preg_replace('/\s+/u', ' ', (string)($values['title'] ?? '')) ?? '');
		$label = trim(preg_replace('/\s+/u', ' ', (string)($values['label'] ?? '')) ?? '');
		$language = (string)($values['language'] ?? '');
		// The release of a version: internal, customer or open (inherit: as its document and folders decide).
		$audience = (string)($values['audience'] ?? 'internal');
		$external = !empty($values['external']) && $audience !== 'internal' ? 1 : ($audience === 'inherit' ? null : 0);
		$dates = [];
		foreach (['validfrom', 'validuntil'] as $field) {
			$value = trim((string)($values[$field] ?? ''));
			$date = $value === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $value);
			if ($date === false || $date && $date->format('Y-m-d') !== $value) throw new DomainException('KNOWLEDGE_INVALID');
			$dates[$field] = $date?->format('Y-m-d');
		}
		if ($title === '' || mb_strlen($title, 'UTF-8') > self::TITLE || mb_strlen($label, 'UTF-8') > self::LABEL || preg_match('/\p{Cc}|\p{Cf}/u', $title . $label) || !mb_check_encoding($title . $label, 'UTF-8')
			|| !in_array($audience, [...self::AUDIENCES, 'inherit'], true) || $language !== '' && !in_array($language, self::LANGUAGES, true)
			|| $dates['validfrom'] && $dates['validuntil'] && $dates['validuntil'] < $dates['validfrom']) throw new DomainException('KNOWLEDGE_INVALID');
		$now = gmdate('Y-m-d H:i:s');
		$this->db->beginTransaction();
		try {
			$row = $this->db->fetchRow('SELECT * FROM libraryversion WHERE clientid = ? AND id = ? AND knowledgeid IN (SELECT id FROM librarydocument WHERE record IS NULL) FOR UPDATE', [$this->clientId, $fileId]);
			if (!$row) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			if ((int)$row['revision'] !== $revision) throw new DomainException('KNOWLEDGE_CONFLICT');
			if ($row['withdrawn'] !== null) throw new DomainException('KNOWLEDGE_WITHDRAWN');
			if ($audience === 'customer' && !in_array($row['status'], self::READABLE, true)) throw new DomainException('KNOWLEDGE_UNREADABLE');
			$actions = [];
			$stored = $audience === 'inherit' ? null : $audience;
			if ($row['audience'] !== $stored) $actions[] = $audience === 'customer' ? 'released' : ($audience === 'inherit' ? 'inherit' : 'internal');
			if ($row['external'] !== ($external === null ? null : (string)$external)) $actions[] = $external ? 'external_on' : 'external_off';
			if ($row['validfrom'] !== $dates['validfrom'] || $row['validuntil'] !== $dates['validuntil']) $actions[] = 'validity';
			$details = $row['label'] !== $label || (string)$row['language'] !== $language;
			$this->db->update('libraryversion', ['label' => $label, 'language' => $language !== '' ? $language : null, 'audience' => $stored, 'external' => $external, 'modified' => $now, 'modifiedby' => $this->userId]
				+ $dates + ($actions ? ['revision' => new Zend_Db_Expr('revision + 1')] : []), ['id = ?' => $fileId]);
			$document = $this->db->fetchRow('SELECT id, title FROM librarydocument WHERE clientid = ? AND id = ?', [$this->clientId, (int)$row['knowledgeid']]);
			if ($document['title'] !== $title) { $this->db->update('librarydocument', ['title' => $title], ['id = ?' => (int)$document['id']]); $details = true; }
			if ($details) $actions[] = 'edited';
			foreach ($actions as $action) $this->log($fileId, $action, $now);
			$this->db->commit();
		} catch (Throwable $exception) {
			if ($this->db->getConnection()->inTransaction()) $this->db->rollBack();
			throw $exception;
		}
	}

	/**
	 * Reads a version again from its stored file, e.g. once the PDF reader is set up: the same version, no new one. Only
	 * a version not read for want of a reader and not withdrawn; its pages and passages are replaced and its revision
	 * counts up (forms showing the old state are refused).
	 * @return string the new status (Mail_Service_Text::extract())
	 * @throws DomainException KNOWLEDGE_CONFLICT, KNOWLEDGE_NO_READER; RuntimeException 404
	 */
	public function reread(int $fileId, int $revision): string
	{
		if (Mail_Service_Text::reader() === null) throw new DomainException('KNOWLEDGE_NO_READER');
		$file = $this->file($fileId);
		$row = $this->db->fetchRow('SELECT contenttype, filename FROM libraryversion WHERE clientid = ? AND id = ?', [$this->clientId, $fileId]);
		$kind = Mail_Service_Text::kind($row['filename'], $row['contenttype'], $file['content']);
		$text = $kind === null ? ['status' => 'unsupported', 'pages' => [], 'missing' => [], 'more' => false] : Mail_Service_Text::extract($kind, $file['content']);
		$now = gmdate('Y-m-d H:i:s');
		$this->db->beginTransaction();
		try {
			$current = $this->db->fetchRow('SELECT revision, status, withdrawn FROM libraryversion WHERE clientid = ? AND id = ? FOR UPDATE', [$this->clientId, $fileId]);
			if ((int)$current['revision'] !== $revision || $current['withdrawn'] !== null || $current['status'] !== 'unavailable') throw new DomainException('KNOWLEDGE_CONFLICT');
			$this->db->update('libraryversion', ['status' => $text['status'], 'pages' => count($text['pages']), 'missing' => $text['missing'] ? implode(',', $text['missing']) : null, 'more' => (int)$text['more'],
				'language' => self::language(implode("\n", $text['pages'])), 'revision' => new Zend_Db_Expr('revision + 1'), 'modified' => $now, 'modifiedby' => $this->userId], ['id = ?' => $fileId]);
			$this->db->delete('librarypassage', ['clientid = ?' => $this->clientId, 'fileid = ?' => $fileId]);
			self::storePassages($this->db, $this->clientId, $fileId, $text);
			$this->log($fileId, 'reread', $now);
			$this->db->commit();
		} catch (Throwable $exception) {
			if ($this->db->getConnection()->inTransaction()) $this->db->rollBack();
			throw $exception;
		}
		return $text['status'];
	}

	/** Stores the pages of a version with their item numbers, pages without text left out. */
	public static function storePassages(Zend_Db_Adapter_Abstract $db, int $clientId, int $fileId, array $text): void
	{
		foreach ($text['pages'] as $page => $content) {
			if (in_array($page, $text['missing'], true)) continue;
			$terms = self::terms($content);
			$db->insert('librarypassage', ['clientid' => $clientId, 'fileid' => $fileId, 'page' => $page, 'section' => mb_substr(strtok($content, "\n") ?: '', 0, 200, 'UTF-8'),
				'text' => mb_substr($content, 0, 20000, 'UTF-8'), 'terms' => mb_substr(' ' . implode(' ', array_merge($terms['items'], $terms['products'])) . ' ', 0, 1000, 'UTF-8')]);
		}
	}

	/**
	 * Withdraws a version for good: at once out of every search and every answer, also of suggestions waiting or written
	 * with it (their basis changed). The file and its log stay for the record.
	 * @throws DomainException KNOWLEDGE_CONFLICT; RuntimeException 404
	 */
	public function withdraw(int $fileId, int $revision): void
	{
		$now = gmdate('Y-m-d H:i:s');
		$this->db->beginTransaction();
		try {
			$row = $this->db->fetchRow('SELECT revision, withdrawn FROM libraryversion WHERE clientid = ? AND id = ? AND knowledgeid IN (SELECT id FROM librarydocument WHERE record IS NULL) FOR UPDATE', [$this->clientId, $fileId]);
			if (!$row) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			if ((int)$row['revision'] !== $revision || $row['withdrawn'] !== null) throw new DomainException('KNOWLEDGE_CONFLICT');
			$this->db->update('libraryversion', ['withdrawn' => $now, 'external' => 0, 'revision' => new Zend_Db_Expr('revision + 1'), 'modified' => $now, 'modifiedby' => $this->userId], ['id = ?' => $fileId]);
			$this->log($fileId, 'withdrawn', $now);
			$this->db->commit();
		} catch (Throwable $exception) {
			if ($this->db->getConnection()->inTransaction()) $this->db->rollBack();
			throw $exception;
		}
	}

	/**
	 * The documents with their versions, newest first, each with whether it is the one answers use now (current) and its
	 * last changes.
	 */
	public function documents(): array
	{
		$access = $this->access();
		$current = array_flip($access->current());
		$rights = $access->rights();
		$reach = $access->reach();
		$files = $this->db->fetchAll('SELECT f.*, k.title, u.name AS modifiedname FROM libraryversion f JOIN librarydocument k ON k.id = f.knowledgeid AND k.clientid = f.clientid'
			. ' LEFT JOIN user u ON u.id = f.modifiedby AND u.clientid = f.clientid WHERE f.clientid = ? AND k.record IS NULL ORDER BY k.title, k.id, f.id DESC', [$this->clientId]);
		$logs = [];
		foreach ($this->db->fetchAll('SELECT l.fileid, l.action, l.created, u.name FROM librarylog l LEFT JOIN user u ON u.id = l.actor AND u.clientid = l.clientid WHERE l.clientid = ? ORDER BY l.id DESC', [$this->clientId]) as $log) {
			if (count($logs[$log['fileid']] ?? []) < 5) $logs[$log['fileid']][] = $log;
		}
		$documents = [];
		foreach ($files as $file) {
			$documents[(int)$file['knowledgeid']] ??= ['id' => (int)$file['knowledgeid'], 'title' => $file['title'], 'reach' => $reach[(int)$file['knowledgeid']] ?? 'managers', 'files' => []];
			$documents[(int)$file['knowledgeid']]['files'][] = $file + ['current' => isset($current[(int)$file['id']]), 'log' => $logs[$file['id']] ?? [], 'rights' => $rights[(int)$file['id']]];
		}
		return array_values($documents);
	}

	/** Ids of the versions answers use today for this user: per document the newest released, valid, readable one. @return int[] */
	public function current(): array
	{
		return $this->access()->current();
	}

	/**
	 * Passages of the current versions (current()) that name the item numbers, or else the product names, of $terms; in
	 * the language of the answer where a document in it names them, at most SOURCES. Each with what the page and the
	 * suggestion show and whether it may go to the external AI (send).
	 * @param array{items: string[], products: string[]} $terms
	 */
	public function passages(array $terms, ?string $language): array
	{
		$current = $this->current();
		$rights = $this->access()->rights();
		$words = $terms['items'] ?: $terms['products'];
		if (!$current || !$words) return [];
		$rows = $this->db->fetchAll('SELECT p.id, p.fileid, p.page, p.section, p.text, p.terms, f.label, f.language, f.external, f.revision, f.knowledgeid, f.status, f.missing, f.more, k.title FROM librarypassage p'
			. ' JOIN libraryversion f ON f.id = p.fileid AND f.clientid = p.clientid JOIN librarydocument k ON k.id = f.knowledgeid AND k.clientid = f.clientid'
			. ' WHERE p.clientid = ? AND p.fileid IN (' . implode(',', $current) . ') AND (' . implode(' OR ', array_fill(0, count($words), 'p.terms LIKE ?')) . ') ORDER BY p.fileid, p.page',
			array_merge([$this->clientId], array_map(static fn(string $word) => '% ' . addcslashes($word, '%_\\') . ' %', $words)));
		// Another language only for terms no passage in the language of the answer names.
		if ($language !== null) {
			$covered = [];
			foreach ($rows as $row) if ($row['language'] === $language) foreach ($words as $word) if (str_contains($row['terms'], ' ' . $word . ' ')) $covered[$word] = true;
			$rows = array_values(array_filter($rows, static fn(array $row) => $row['language'] === $language || $row['language'] === null
				|| array_filter($words, static fn(string $word) => !isset($covered[$word]) && str_contains($row['terms'], ' ' . $word . ' '))));
		}
		// A long page passes along the part around the term it was found by, not its beginning.
		return array_map(static function (array $row) use ($words, $rights): array {
			$excerpt = self::around($row['text'], $words, self::EXCERPT);
			return ['kind' => 'knowledge', 'id' => (int)$row['id'], 'file' => (int)$row['fileid'], 'revision' => (int)$row['revision'], 'send' => $rights[(int)$row['fileid']]['external'],
				'title' => $row['title'], 'label' => $row['label'], 'language' => $row['language'], 'page' => (int)$row['page'], 'section' => $row['section'], 'text' => $excerpt['text'],
				'partial' => $row['status'] === 'partial' || $excerpt['cut'], 'gaps' => Mail_Service_AttachmentText::gaps($row)];
		}, array_slice($rows, 0, self::SOURCES));
	}

	/**
	 * Search for staff (no AI call): passages of versions not withdrawn whose item numbers or text contain the words,
	 * current versions first, at most 20; internal ones marked.
	 */
	public function search(string $query): array
	{
		$query = trim(mb_substr(preg_replace('/\s+/u', ' ', $query) ?? '', 0, 100, 'UTF-8'));
		$words = array_slice(array_filter(explode(' ', $query), static fn(string $word) => mb_strlen($word, 'UTF-8') >= 2), 0, 5);
		$rights = $this->access()->rights();
		$readable = array_keys(array_filter($rights, static fn(array $right) => $right['read']));
		if (!$words || !$readable) return [];
		$current = array_flip($this->current());
		$rows = $this->db->fetchAll('SELECT p.id, p.fileid, p.page, p.section, p.text, f.label, f.language, k.title FROM librarypassage p'
			. ' JOIN libraryversion f ON f.id = p.fileid AND f.clientid = p.clientid JOIN librarydocument k ON k.id = f.knowledgeid AND k.clientid = f.clientid'
			. ' WHERE p.clientid = ? AND f.withdrawn IS NULL AND p.fileid IN (' . implode(',', $readable) . ') AND ' . implode(' AND ', array_fill(0, count($words), '(p.terms LIKE ? OR p.text LIKE ?)')) . ' ORDER BY f.id DESC, p.page LIMIT 50',
			array_merge([$this->clientId], ...array_map(static fn(string $word) => ['% ' . addcslashes(mb_strtoupper($word, 'UTF-8'), '%_\\') . ' %', '%' . addcslashes($word, '%_\\') . '%'], $words)));
		foreach ($rows as &$row) {
			$row['current'] = isset($current[(int)$row['fileid']]);
			$row += ['answers' => $rights[(int)$row['fileid']]['answers'], 'external' => $rights[(int)$row['fileid']]['external']];
			$position = mb_stripos($row['text'], $words[0], 0, 'UTF-8');
			$row['snippet'] = self::snippet($row['text'], $position === false ? 0 : $position);
		}
		unset($row);
		usort($rows, static fn(array $a, array $b) => [$b['current'], $a['title'], $a['page']] <=> [$a['current'], $b['title'], $b['page']]);
		return array_slice($rows, 0, 20);
	}

	/** A passage with its document for staff (no AI call), or null when it is not the tenant's, withdrawn or not for this user. */
	public function passage(int $id): ?array
	{
		$row = $this->db->fetchRow('SELECT p.id, p.fileid, p.page, p.section, p.text, f.label, f.knowledgeid, f.language, f.validfrom, f.validuntil, f.pages, f.status, k.title FROM librarypassage p'
			. ' JOIN libraryversion f ON f.id = p.fileid AND f.clientid = p.clientid JOIN librarydocument k ON k.id = f.knowledgeid AND k.clientid = f.clientid WHERE p.clientid = ? AND p.id = ? AND f.withdrawn IS NULL',
			[$this->clientId, $id]);
		$rights = $row ? $this->access()->rights()[(int)$row['fileid']] ?? null : null;
		return $rights && $rights['read'] ? $row + ['current' => in_array((int)$row['fileid'], $this->current(), true), 'answers' => $rights['answers'], 'external' => $rights['external']] : null;
	}

	/** The original file of a version for a user who reads it. @return array{filename: string, contenttype: string, content: string} */
	public function file(int $fileId): array
	{
		return $this->access()->file($fileId);
	}

	/**
	 * Up to $limit characters of a text around the first of $words it names (a quarter before it, from the beginning of
	 * its line), else from the beginning; a part of a paged text ("[Seite n]") names the page it begins on. cut: whether
	 * the part leaves text out.
	 * @param string[] $words
	 * @return array{text: string, cut: bool}
	 */
	public static function around(string $text, array $words, int $limit): array
	{
		$length = mb_strlen($text, 'UTF-8');
		if ($length <= $limit) return ['text' => $text, 'cut' => false];
		$position = null;
		foreach ($words as $word) if (($found = mb_stripos($text, $word, 0, 'UTF-8')) !== false && ($position === null || $found < $position)) $position = $found;
		$start = $position === null ? 0 : max(0, min($position - intdiv($limit, 4), $length - $limit));
		$line = $start > 0 ? mb_strrpos(mb_substr($text, 0, $start, 'UTF-8'), "\n", 0, 'UTF-8') : false;
		if ($line !== false && $start - $line < 200) $start = $line + 1;
		$part = mb_substr($text, $start, $limit, 'UTF-8');
		if ($start > 0 && !str_starts_with($part, '[Seite ') && preg_match_all('/\[Seite (\d+)\]/u', mb_substr($text, 0, $start, 'UTF-8'), $pages)) $part = '[Seite ' . end($pages[1]) . "]\n" . $part;
		return ['text' => $part, 'cut' => true];
	}

	/** A short excerpt around a position, on word boundaries. */
	public static function snippet(string $text, int $position, int $length = 220): string
	{
		$text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
		$start = max(0, $position - 60);
		$snippet = mb_substr($text, $start, $length, 'UTF-8');
		return ($start > 0 ? '…' : '') . $snippet . ($start + $length < mb_strlen($text, 'UTF-8') ? '…' : '');
	}

	private function log(int $fileId, string $action, string $now): void
	{
		$this->access()->log($action, $now, $fileId);
	}
}
