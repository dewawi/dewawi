<?php

/**
 * Read-only evaluation of ZS-11 (tools/mail-secret-candidates.php): the stored traces of one tenant's mail AI that show a
 * transfer to the provider (mailai: hints, mailsuggest: reply suggestions) whose content today's rule
 * (Mail_Service_Ai::secret(), RULE) recognizes as credentials, so the operator can tell those concerned to change them.
 * It reports where and how certain, never what: no value, excerpt, subject, address, file name or title. Nothing is
 * written, no AI is asked. Each part is judged on its own raw text, never on what today's builders pass along (they
 * now leave such parts out): a message by Mail_Service_Ai::input() (scope own) and else by its whole visible text with
 * subject (scope full: quotes and signature that an older text preparation may have passed along); the conversation of
 * a suggestion as today's line of the requesting user rebuilds it (its messages may have changed); sources by the whole
 * stored text (the part passed along depended on the item numbers then decided); notes and earlier versions as stored.
 */
final class Mail_Service_SecretCandidates
{
	// The commit whose rule secret() applies.
	public const RULE = 'a85ab2ba';
	public const PATHS = ['hint:manual', 'hint:bulk', 'hint:select', 'hint:auto', 'suggest:message', 'suggest:conversation', 'suggest:attachment', 'suggest:knowledge', 'suggest:notes', 'suggest:previous'];
	// Failures after the request reached the provider (it answered), and those that may have reached it.
	private const SENT = ['invalid', 'refused', 'request', 'auth', 'ratelimit', 'server'];
	private const KEY = '/^(attachment|knowledge):([1-9][0-9]{0,9}):([0-9]{1,10}):[a-f0-9]{64}$/D';

	private array $mailboxes;
	private array $summary = ['traces' => 0, 'transferred' => 0, 'hits' => 0, 'changed' => 0, 'paths' => [], 'evidence' => [], 'skipped' => []];

	public function __construct(private Zend_Db_Adapter_Abstract $db, private int $clientId)
	{
		$this->mailboxes = $db->fetchPairs('SELECT id, name FROM mailbox WHERE clientid = ?', [$clientId]);
	}

	public function summary(): array { return $this->summary; }

	/**
	 * How certain a trace shows a transfer: confirmed (a result, or an earlier version, came back), sent (the provider
	 * answered with an error), possible for every other started trace: the worker sets started only right before the
	 * call (AiWorker::reserve(), Suggest at its reservation) and a new request resets it, so any later state (a fault,
	 * an interruption, dropped, expired, or withheld when a retry after the call found credentials) may follow a call;
	 * null for a trace never started.
	 */
	public static function evidence(array $row, string $table): ?string
	{
		if ($row['model'] !== null || ($table === 'mailai' ? $row['version'] !== null || $row['checked'] !== null : $row['previous'] !== null)) return 'confirmed';
		if ($row['started'] === null) return null;
		return in_array($row['error'], self::SENT, true) ? 'sent' : 'possible';
	}

	/**
	 * Hints of the tenant (mailai) after $after, at most $limit, optionally of one mailbox and since a time.
	 * @return array{entries: list<array>, next: int, complete: bool}
	 */
	public function hints(int $after, int $limit, ?int $mailboxId = null, ?string $since = null): array
	{
		$rows = $this->traces('mailai', 'id, mailboxid, mailmessageid, rawsha256, origin, state, error, model, version, checked, started, finished, requested', $after, $limit, $mailboxId, $since);
		$entries = [];
		foreach ($rows['rows'] as $row) {
			$path = 'hint:' . $row['origin'];
			$this->summary['traces']++;
			if (!in_array($path, self::PATHS, true)) { $this->skip('origin'); continue; }
			if (!$trace = $this->trace($row, 'mailai', $path)) continue;
			$this->guard(function () use ($trace, $row, &$entries): void {
				$message = $this->message((int)$row['mailmessageid']);
				if ($message === null) { $this->skip('gone'); return; }
				if ($hit = self::scan(Mail_Model_Inbox::readable($message))) $entries[] = $this->entry($trace, $message, $trace['path'], $hit, hash_equals((string)$message['rawsha256'], (string)$row['rawsha256']) ? 'same' : 'changed');
			});
		}
		return ['entries' => $entries, 'next' => $rows['next'], 'complete' => $rows['complete']];
	}

	/**
	 * Reply suggestions of the tenant (mailsuggest) after $after: the message, its conversation as the requesting user
	 * sees it today, the sources passed along, the notes and the versions sent back for a revision.
	 * @return array{entries: list<array>, next: int, complete: bool}
	 */
	public function suggestions(int $after, int $limit, ?int $mailboxId = null, ?string $since = null): array
	{
		$rows = $this->traces('mailsuggest', 'id, mailboxid, mailmessageid, userid, rawsha256, instruction, sources, state, error, text, notes, previous, model, started, finished, requested', $after, $limit, $mailboxId, $since);
		$entries = [];
		foreach ($rows['rows'] as $row) {
			$this->summary['traces']++;
			if (!$trace = $this->trace($row, 'mailsuggest', 'suggest:message')) continue;
			$this->guard(function () use ($trace, $row, &$entries): void {
				$message = $this->message((int)$row['mailmessageid']);
				if ($message === null) { $this->skip('gone'); return; }
				$add = function (string $path, ?array $hit, string $content, array $about = [], ?array $of = null) use ($trace, $message, &$entries): void {
					$this->count($path);
					if ($hit) $entries[] = $this->entry($trace, $of ?? $message, $path, $hit, $content, $about + ($of ? ['suggestion' => (int)$message['id']] : []));
				};
				$add('suggest:message', self::scan(Mail_Model_Inbox::readable($message)), hash_equals((string)$message['rawsha256'], (string)$row['rawsha256']) ? 'same' : 'changed');
				$this->guard(fn() => $this->conversation($row, $message, $add));
				$this->guard(fn() => $this->sources($row, $message, $add));
				$notes = json_decode((string)$row['notes'], true);
				foreach (array_merge(is_array($notes) ? array_filter($notes, 'is_string') : [], $row['instruction'] !== null ? [(string)$row['instruction']] : []) as $note) $add('suggest:notes', self::text($note), 'stored');
				// What a revision sent back: the earlier versions kept, and the current text while it was not replaced.
				$previous = json_decode((string)$row['previous'], true);
				$versions = is_array($previous) ? array_filter([$previous['text'] ?? null, $previous['drafttext'] ?? null], 'is_string') : [];
				if ($row['state'] !== 'done' && $row['text'] !== null) $versions[] = (string)$row['text'];
				foreach (array_unique($versions) as $version) $add('suggest:previous', self::text($version), 'stored');
			});
		}
		return ['entries' => $entries, 'next' => $rows['next'], 'complete' => $rows['complete']];
	}

	// The conversation the requesting user's suggestion was written from, rebuilt today with that user's access.
	private function conversation(array $row, array $message, callable $add): void
	{
		$entries = DEEC_Mail_Access::actAs($this->clientId, (int)$row['userid'], function () use ($row): ?array {
			try {
				$current = (new Mail_Model_Inbox($this->db))->message((int)$row['mailmessageid']);
				return (new Mail_Service_Suggest($this->db))->entries($current);
			} catch (RuntimeException $exception) { return null; }
		});
		if ($entries === null) { $this->skip('access'); return; }
		foreach ($entries as $entry) {
			$of = $entry['id'] !== null ? $this->message((int)$entry['id']) : null;
			$add('suggest:conversation', self::scan($entry['row']), 'rebuilt', $entry['id'] === null ? ['part' => 'sentreply'] : [], $of);
		}
	}

	// The sources a suggestion passed along (send), by their stored key: attachments of its mailbox, company knowledge of the tenant.
	private function sources(array $row, array $message, callable $add): void
	{
		$sources = $row['sources'] !== null ? json_decode((string)$row['sources'], true) : [];
		if (!is_array($sources)) { $this->skip('source'); return; }
		foreach ($sources as $source) {
			if (!is_array($source) || ($source['send'] ?? null) !== true) continue;
			if (!is_string($source['key'] ?? null) || !preg_match(self::KEY, $source['key'], $key)) { $this->skip('source'); continue; }
			[, $kind, $id, $revision] = $key;
			if ($kind === 'attachment') {
				$check = $this->db->fetchRow('SELECT t.id, t.text, t.status, t.pages, t.missing, t.more, t.sha256 = a.sha256 AS same FROM mailattachmenttext t JOIN mailattachment a ON a.id = t.mailattachmentid AND a.clientid = t.clientid'
					. ' JOIN mailmessage m ON m.id = a.mailmessageid AND m.clientid = a.clientid WHERE t.clientid = ? AND t.id = ? AND m.mailboxid = ?', [$this->clientId, (int)$id, (int)$message['mailboxid']]);
				if (!$check) { $this->skip('source_gone'); continue; }
				$add('suggest:attachment', self::text(Mail_Service_AttachmentText::paged($check, Mail_Service_AttachmentText::TERMS)), (int)$check['same'] ? 'same' : 'changed', ['source' => 'attachment:' . (int)$check['id']]);
			} else {
				$passage = $this->db->fetchRow('SELECT p.text, p.fileid, f.revision FROM librarypassage p JOIN libraryversion f ON f.id = p.fileid AND f.clientid = p.clientid WHERE p.clientid = ? AND p.id = ?', [$this->clientId, (int)$id]);
				if (!$passage) { $this->skip('source_gone'); continue; }
				$add('suggest:knowledge', self::text((string)$passage['text']), (int)$passage['revision'] === (int)$revision ? 'same' : 'changed', ['source' => 'knowledge:' . (int)$passage['fileid'] . ':' . (int)$passage['revision']]);
			}
		}
	}

	/** Whether a message holds credentials by today's rule: in its own text as passed along (own), else in its whole visible text (full). */
	public static function scan(array $row): ?array
	{
		$text = (string)($row['bodytext'] ?? '');
		if (trim($text) === '' && ($row['bodyhtml'] ?? null) !== null) $text = Mail_Service_Ai::visible((string)$row['bodyhtml']);
		$subject = (string)($row['subject'] ?? '');
		// A text the AI never read went nowhere, then as now.
		if (!mb_check_encoding($text, 'UTF-8') || !mb_check_encoding($subject, 'UTF-8')) return null;
		$input = Mail_Service_Ai::input($row);
		if ($input['status'] === 'manual' && $input['reason'] === 'credentials') {
			Mail_Service_Ai::secret($subject . "\n" . Mail_Service_Ai::own($text), $kind);
			return ['scope' => 'own', 'kind' => $kind ?? 'credential'];
		}
		return Mail_Service_Ai::secret($subject . "\n" . $text, $kind) ? ['scope' => 'full', 'kind' => $kind] : null;
	}

	private static function text(string $text): ?array
	{
		return mb_check_encoding($text, 'UTF-8') && Mail_Service_Ai::secret($text, $kind) ? ['scope' => 'full', 'kind' => $kind] : null;
	}

	/** @return array{rows: list<array>, next: int, complete: bool} */
	private function traces(string $table, string $columns, int $after, int $limit, ?int $mailboxId, ?string $since): array
	{
		$sql = "SELECT $columns FROM $table WHERE clientid = ? AND id > ?";
		$bind = [$this->clientId, $after];
		if ($mailboxId !== null) { $sql .= ' AND mailboxid = ?'; $bind[] = $mailboxId; }
		if ($since !== null) { $sql .= ' AND COALESCE(finished, started, requested) >= ?'; $bind[] = $since; }
		$rows = $this->db->fetchAll("$sql ORDER BY id LIMIT " . ($limit + 1), $bind);
		$complete = count($rows) <= $limit;
		$rows = array_slice($rows, 0, $limit);
		return ['rows' => $rows, 'next' => $rows ? (int)end($rows)['id'] : $after, 'complete' => $complete];
	}

	private function trace(array $row, string $table, string $path): ?array
	{
		$evidence = self::evidence($row, $table);
		if ($evidence === null) return null;
		$this->summary['transferred']++;
		$this->summary['evidence'][$evidence] = ($this->summary['evidence'][$evidence] ?? 0) + 1;
		if ($table === 'mailai') $this->count($path);
		$time = $table === 'mailai' ? $row['checked'] ?? $row['finished'] ?? $row['started'] : $row['finished'] ?? $row['started'];
		return ['trace' => $table . ':' . (int)$row['id'], 'evidence' => $evidence, 'time' => $time, 'path' => $path] + ($table === 'mailsuggest' ? ['user' => (int)$row['userid']] : []);
	}

	private function message(int $id): ?array
	{
		return $this->db->fetchRow('SELECT id, clientid, mailboxid, subject, bodytext, bodyhtml, attachmentcount, rawsha256, rawpath, rawsize, fromaddress, receivedutc FROM mailmessage WHERE clientid = ? AND id = ?', [$this->clientId, $id]) ?: null;
	}

	private function entry(array $trace, array $message, string $path, array $hit, string $content, array $about = []): array
	{
		$this->summary['hits']++;
		if ($content === 'changed') $this->summary['changed']++;
		$this->summary['paths'][$path]['hits'] = ($this->summary['paths'][$path]['hits'] ?? 0) + 1;
		$domain = strrchr((string)$message['fromaddress'], '@');
		return ['message' => (int)$message['id'], 'mailbox' => (int)$message['mailboxid'], 'mailboxname' => (string)($this->mailboxes[$message['mailboxid']] ?? ''),
			'received' => substr((string)$message['receivedutc'], 0, 10), 'senderdomain' => $domain !== false ? mb_strtolower(substr($domain, 1), 'UTF-8') : '', 'kind' => $hit['kind'] ?? 'credential',
			'path' => $path, 'scope' => $hit['scope'], 'evidence' => $trace['evidence'], 'transferred' => $trace['time'] !== null ? substr((string)$trace['time'], 0, 16) : null,
			'content' => $content, 'trace' => $trace['trace']] + ($trace['user'] ?? null ? ['user' => $trace['user']] : []) + $about;
	}

	private function count(string $path): void { $this->summary['paths'][$path]['checked'] = ($this->summary['paths'][$path]['checked'] ?? 0) + 1; }

	private function skip(string $code): void { $this->summary['skipped'][$code] = ($this->summary['skipped'][$code] ?? 0) + 1; }

	// One part that cannot be read is counted and skipped, without its message; a fault of the database ends the run.
	private function guard(callable $run): void
	{
		try { $run(); }
		catch (Zend_Db_Exception | PDOException $exception) { throw $exception; }
		catch (Throwable $exception) { $this->skip('error'); }
	}
}
