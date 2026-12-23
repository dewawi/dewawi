<?php

// Minimal IMAP4rev1 client. Every command passes allowed(): the client lists the folders, examines or selects one folder,
// fetches with BODY.PEEK, can only set or remove \Seen on explicitly listed UIDs and move explicitly listed UIDs into
// another folder of the account with UID MOVE (move()); it reads \Deleted (deleted()), but never changes other flags,
// deletes, expunges or copies messages or creates, renames, deletes or subscribes folders. TLS is mandatory and always
// verified; the socket connects to the address checked by the network policy.
final class DEEC_Mail_Imap
{
	public const CONNECT_TIMEOUT = 10;
	public const READ_TIMEOUT = 30;
	public const MAX_LINE = 4194304;
	public const MAX_LITERAL = DEEC_Mail_Parser::MAX_SIZE;

	/** @var resource */
	private $socket;
	private int $tag = 0;
	private array $capabilities = [];
	private float $deadline;

	// Longest folder name used: the stored server name (mailfolder.name).
	public const MAX_FOLDER = 255;
	// Continuations (literals) written so far; tells whether a message of append() left this side.
	private int $continued = 0;
	// How the open folder was opened ('EXAMINE' or 'SELECT'), null when none is open.
	private ?string $opened = null;

	// Reading commands, FETCH only of metadata and BODY.PEEK sections; the only changes are \Seen on listed UIDs, UID MOVE
	// of listed UIDs into a named folder (see move()) and APPEND of one message (a sent message to a Sent folder, see append()). Folders are listed with fixed arguments and
	// opened by a quoted name of printable ASCII (IMAP modified UTF-7), never by a literal. The pattern is close to PCRE's
	// limit of the compiled size: keep one alternation per command family, since a larger pattern refuses every command.
	public static function allowed(string $command): bool
	{
		$item = '(?:UID|FLAGS|RFC822\.SIZE|INTERNALDATE|BODY\.PEEK\[\])';
		$uids = '[0-9]+(?:,[0-9]+)*';
		$folder = '"(?:[\x20\x21\x23-\x5b\x5d-\x7e]|\\\\[\\\\"]){1,' . self::MAX_FOLDER . '}"';
		return (bool)preg_match('/^(?:CAPABILITY|STARTTLS|NOOP|LOGOUT|LOGIN \{[0-9]+\}|AUTHENTICATE PLAIN(?: [A-Za-z0-9+\/]+={0,2})?|(?:LIST|LSUB) "" "\*"|(?:EXAMINE|SELECT) ' . $folder . '(?: \(CONDSTORE\))?'
			. '|UID SEARCH (?:ALL|UNSEEN|DELETED|UID [0-9]+:\*)|UID SEARCH HEADER Message-ID "' . self::MESSAGE_ID . '"|UID FETCH ' . $uids . ' \(' . $item . '(?: ' . $item . ')*\)|UID STORE ' . $uids . ' [+-]FLAGS\.SILENT \(\\\\Seen\)|UID MOVE ' . $uids . ' ' . $folder
			. '|APPEND ' . $folder . ' \(\\\\Seen\) \{[1-9][0-9]{0,8}\})$/D', $command);
	}

	/** @param array{deadline?: float, cafile?: ?string, connect?: int} $options */
	public static function open(string $host, int $port, string $security, array $options = []): self
	{
		if (!in_array($security, ['tls', 'starttls'], true)) throw new DEEC_Mail_ImapException('tls_unavailable');
		$target = DEEC_Mail_NetworkPolicy::target($host, $port);
		return new self($target, $security, $options);
	}

	private function __construct(array $target, string $security, array $options)
	{
		$this->deadline = (float)($options['deadline'] ?? microtime(true) + 120);
		$ssl = ['peer_name' => $target['host'], 'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false, 'SNI_enabled' => true,
			'disable_compression' => true, 'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT];
		$cafile = $options['cafile'] ?? DEEC_Mail_NetworkPolicy::settings()['cafile'];
		if ($cafile) $ssl['cafile'] = $cafile;
		$address = 'tcp://' . (str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip']) . ':' . $target['port'];
		$timeout = max(1, min((int)($options['connect'] ?? self::CONNECT_TIMEOUT), $this->remaining()));
		$socket = @stream_socket_client($address, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $ssl]));
		if (!$socket) throw new DEEC_Mail_ImapException($errno === 110 || $errno === 0 && microtime(true) >= $this->deadline ? 'timeout' : 'unreachable');
		$this->socket = $socket;
		stream_set_timeout($this->socket, self::READ_TIMEOUT);
		try {
			if ($security === 'tls') $this->encrypt();
			$greeting = $this->line();
			// A pre-authenticated or rejecting greeting is never accepted; credentials are only sent after verified TLS.
			if (!str_starts_with($greeting, '* OK')) throw new DEEC_Mail_ImapException(str_starts_with($greeting, '* BYE') ? 'unreachable' : 'protocol');
			if ($security === 'starttls') {
				if (!in_array('STARTTLS', $this->capability(), true)) throw new DEEC_Mail_ImapException('tls_unavailable');
				$this->command('STARTTLS');
				$this->encrypt();
			}
			// Capabilities announced before TLS are not trusted.
			$this->capabilities = $this->capability();
		} catch (Throwable $exception) {
			$this->close();
			throw $exception instanceof DEEC_Mail_ImapException ? $exception : new DEEC_Mail_ImapException('protocol');
		}
	}

	public function capabilities(): array { return $this->capabilities; }

	public function login(string $user, string $password): void
	{
		$plain = in_array('AUTH=PLAIN', $this->capabilities, true);
		if (!$plain && in_array('LOGINDISABLED', $this->capabilities, true)) throw new DEEC_Mail_ImapException('oauth_only');
		try {
			if ($plain) {
				$response = base64_encode("\0" . $user . "\0" . $password);
				if (in_array('SASL-IR', $this->capabilities, true)) $this->command('AUTHENTICATE PLAIN ' . $response);
				else $this->command('AUTHENTICATE PLAIN', [$response]);
			} else {
				// Literals avoid quoting rules for any character in user names and passwords.
				$this->command('LOGIN {' . strlen($user) . '}', [$user . ' {' . strlen($password) . '}', $password]);
			}
		} catch (DEEC_Mail_ImapException $exception) {
			throw $exception->category() === 'protocol' ? new DEEC_Mail_ImapException('auth') : $exception;
		}
		// Servers may announce new capabilities after login.
		$this->capabilities = $this->capability();
	}

	/**
	 * Opens a folder read-only (by default the INBOX). With CONDSTORE the server also reports HIGHESTMODSEQ, which changes
	 * with every flag change. A folder other than the INBOX that the server refuses to open fails with the category folder.
	 * @return array{exists: int, uidvalidity: int, uidnext: ?int, highestmodseq: ?int, writable: bool}
	 */
	public function examine(string $folder = 'INBOX'): array
	{
		$state = $this->mailbox('EXAMINE', $folder);
		if ($state['writable'] !== false) throw new DEEC_Mail_ImapException('readonly');
		return $state;
	}

	/** Opens a folder for read state changes; writable only when the server grants it ([READ-WRITE]). */
	public function select(string $folder = 'INBOX'): array
	{
		$state = $this->mailbox('SELECT', $folder);
		$state['writable'] = $state['writable'] === true;
		return $state;
	}

	/** Whether a server folder name can be stored and opened: printable ASCII (modified UTF-7), at most MAX_FOLDER bytes. */
	public static function folderName(string $name): bool
	{
		return (bool)preg_match('/^[\x20-\x7e]{1,' . self::MAX_FOLDER . '}$/D', $name);
	}

	/** Display form of a server folder name (IMAP modified UTF-7), or null when it is not valid modified UTF-7. */
	public static function decode(string $name): ?string
	{
		if (!self::folderName($name)) return null;
		$decoded = mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP');
		return is_string($decoded) && mb_check_encoding($decoded, 'UTF-8') && mb_convert_encoding($decoded, 'UTF7-IMAP', 'UTF-8') === $name ? $decoded : null;
	}

	/**
	 * All folders of the account, subscribed or not (LIST "" "*"); null when the server refuses the list or sends a response
	 * that cannot be read, so an incomplete list is never mistaken for a complete one.
	 * @return ?list<array{name: string, delimiter: ?string, attributes: list<string>}> attributes in lower case
	 */
	public function folders(): ?array { return $this->listing('LIST'); }

	/** Subscribed folders (LSUB "" "*"), same form and null rules as folders(). */
	public function subscriptions(): ?array { return $this->listing('LSUB'); }

	private function listing(string $verb): ?array
	{
		$folders = [];
		$broken = false;
		$done = $this->command($verb . ' "" "*"', [], static function (string $line, array $literals) use ($verb, &$folders, &$broken): void {
			if (!preg_match('/^\* ' . $verb . ' /i', $line)) return;
			$folder = self::listed($line, $literals, $verb);
			if ($folder === null) $broken = true;
			else $folders[] = $folder;
		}, true);
		return $done === null || $broken ? null : $folders;
	}

	// One LIST or LSUB response: attributes, delimiter (quoted character or NIL) and name (quoted, atom or literal).
	private static function listed(string $line, array $literals, string $verb): ?array
	{
		if (!preg_match('/^\* ' . $verb . ' \(([^()]*)\) (NIL|"(?:[^"\\\\]|\\\\["\\\\])") ("(?:[^"\\\\]|\\\\["\\\\])*"|\0[0-9]+\0|[^\s"()\0]+)(?: .*)?$/iD', $line, $match)) return null;
		$unquote = static fn(string $value) => preg_replace('/\\\\(["\\\\])/', '$1', substr($value, 1, -1));
		$name = $match[3][0] === '"' ? $unquote($match[3]) : ($match[3][0] === "\0" ? (string)($literals[(int)trim($match[3], "\0")] ?? '') : $match[3]);
		return ['name' => $name, 'delimiter' => strtoupper($match[2]) === 'NIL' ? null : $unquote($match[2]),
			'attributes' => array_map('strtolower', preg_split('/\s+/', trim($match[1]), -1, PREG_SPLIT_NO_EMPTY))];
	}

	private function mailbox(string $verb, string $folder): array
	{
		if (!self::folderName($folder)) throw new LogicException('IMAP folder name not allowed');
		$this->opened = null;
		$state = ['exists' => 0, 'uidvalidity' => 0, 'uidnext' => null, 'highestmodseq' => null, 'writable' => null];
		$condstore = in_array('CONDSTORE', $this->capabilities, true);
		$done = $this->command($verb . ' "' . addcslashes($folder, '"\\') . '"' . ($condstore ? ' (CONDSTORE)' : ''), [], static function (string $line) use (&$state): void {
			if (preg_match('/^\* ([0-9]+) EXISTS$/iD', $line, $match)) $state['exists'] = (int)$match[1];
			if (preg_match('/^\* OK \[UIDVALIDITY ([0-9]+)\]/i', $line, $match)) $state['uidvalidity'] = (int)$match[1];
			if (preg_match('/^\* OK \[UIDNEXT ([0-9]+)\]/i', $line, $match)) $state['uidnext'] = (int)$match[1];
			if (preg_match('/^\* OK \[HIGHESTMODSEQ ([0-9]{1,18})\]/i', $line, $match)) $state['highestmodseq'] = (int)$match[1];
		}, $folder !== 'INBOX');
		if ($done === null) throw new DEEC_Mail_ImapException('folder');
		if (preg_match('/^\[READ-(ONLY|WRITE)\]/i', $done, $match)) $state['writable'] = strtoupper($match[1]) === 'WRITE';
		if ($state['uidvalidity'] < 1 || $state['uidvalidity'] > 4294967295) throw new DEEC_Mail_ImapException('protocol');
		if (!$condstore) $state['highestmodseq'] = null;
		$this->opened = $verb;
		return $state;
	}

	/** @return list<int> all UIDs, or with $from the UIDs from $from on (the newest message may be lower), ascending */
	public function search(?int $from = null): array
	{
		return $this->searchCommand($from === null ? 'UID SEARCH ALL' : 'UID SEARCH UID ' . max(1, $from) . ':*');
	}

	/** @return list<int> UIDs of all messages without \Seen, ascending */
	public function unseen(): array { return $this->searchCommand('UID SEARCH UNSEEN'); }

	/**
	 * UIDs of the messages another client marked \Deleted and did not expunge yet, ascending; null when the server refuses
	 * the search. Only in a folder opened with EXAMINE, so the search can never be followed by an implicit expunge of a
	 * writable folder.
	 * @return ?list<int>
	 */
	public function deleted(): ?array
	{
		if ($this->opened !== 'EXAMINE') throw new LogicException('IMAP deleted search only in an examined folder');
		return $this->searchCommand('UID SEARCH DELETED', true);
	}

	// A Message-ID searched for (without angle brackets): printable ASCII without quotes, backslashes and spaces.
	public const MESSAGE_ID = '[\x21\x23-\x5b\x5d-\x7e]{1,500}';

	/**
	 * UIDs of the messages in the opened folder whose Message-ID field contains $id (RFC 9051 6.4.4, a substring
	 * search), ascending; null when the server refused the search. Only candidates: the content decides.
	 * @return ?list<int>
	 */
	public function messageId(string $id): ?array
	{
		if (!preg_match('/^' . self::MESSAGE_ID . '$/D', $id)) throw new LogicException('IMAP Message-ID not searchable');
		return $this->searchCommand('UID SEARCH HEADER Message-ID "' . $id . '"', true);
	}

	private function searchCommand(string $command, bool $refusable = false): ?array
	{
		$uids = null;
		$status = $this->command($command, [], static function (string $line) use (&$uids): void {
			if (!preg_match('/^\* SEARCH(?: |$)/iD', $line)) return;
			// Split without a repeated pattern: a large mailbox answers with one line of tens of thousands of UIDs.
			$uids ??= [];
			foreach (explode(' ', substr($line, 9)) as $uid) {
				if ($uid === '') continue;
				if (!ctype_digit($uid)) throw new DEEC_Mail_ImapException('protocol');
				$uids[] = (int)$uid;
			}
		}, $refusable);
		if ($status === null) return null;
		// No result line is no proof of an empty folder.
		if ($uids === null) throw new DEEC_Mail_ImapException('protocol');
		$uids = array_values(array_unique(array_filter($uids, static fn($uid) => $uid >= 1 && $uid <= 4294967295)));
		sort($uids);
		return $uids;
	}

	/** @param list<int> $uids @return array<int, array{size: int, seen: bool, internaldate: ?DateTimeImmutable}> */
	public function metadata(array $uids): array
	{
		if (!$uids) return [];
		$result = [];
		$this->command('UID FETCH ' . implode(',', array_map('intval', $uids)) . ' (UID RFC822.SIZE FLAGS INTERNALDATE)', [], function (string $line, array $literals) use (&$result): void {
			$item = $this->fetchItems($line, $literals);
			$uid = (int)($item['UID'] ?? 0);
			if ($uid < 1 || !isset($item['RFC822.SIZE'])) return;
			$flags = is_array($item['FLAGS'] ?? null) ? array_map('strtolower', $item['FLAGS']) : [];
			$date = isset($item['INTERNALDATE']) ? DateTimeImmutable::createFromFormat('d-M-Y H:i:s O', trim((string)$item['INTERNALDATE'])) : false;
			$result[$uid] = ['size' => (int)$item['RFC822.SIZE'], 'seen' => in_array('\\seen', $flags, true), 'internaldate' => $date ? $date->setTimezone(new DateTimeZone('UTC')) : null];
		});
		return $result;
	}

	/** @param list<int> $uids @return array<int, bool> \Seen per UID the server reported with its flags; missing UIDs are unknown */
	public function flags(array $uids): array
	{
		if (!$uids) return [];
		$result = [];
		$this->command('UID FETCH ' . implode(',', array_map('intval', $uids)) . ' (UID FLAGS)', [], function (string $line, array $literals) use (&$result): void {
			$item = $this->fetchItems($line, $literals);
			$uid = (int)($item['UID'] ?? 0);
			if ($uid >= 1 && is_array($item['FLAGS'] ?? null)) $result[$uid] = in_array('\\seen', array_map('strtolower', $item['FLAGS']), true);
		});
		return $result;
	}

	/**
	 * Sets or removes only \Seen on the listed UIDs of the selected folder; other flags stay unchanged. Returns false when the
	 * server refuses (NO or BAD). Success is proven only by reading the flags again (flags()).
	 * @param list<int> $uids
	 */
	public function seen(array $uids, bool $seen): bool
	{
		if (!$uids) return true;
		return $this->command('UID STORE ' . implode(',', array_map('intval', $uids)) . ' ' . ($seen ? '+' : '-') . 'FLAGS.SILENT (\\Seen)', [], null, true) !== null;
	}

	public function body(int $uid): string
	{
		$body = null;
		$this->command('UID FETCH ' . $uid . ' (UID BODY.PEEK[])', [], function (string $line, array $literals) use ($uid, &$body): void {
			$item = $this->fetchItems($line, $literals);
			if ((int)($item['UID'] ?? 0) === $uid && isset($item['BODY[]']) && is_string($item['BODY[]'])) $body = $item['BODY[]'];
		});
		if ($body === null) throw new DEEC_Mail_ImapException('protocol');
		return $body;
	}

	// Largest message stored with append(): the largest message the sending code prepares (DEEC_Mail_Compose::MAX_MIME).
	public const MAX_APPEND = 26214400;

	/**
	 * Stores one message, marked as read, in a folder (never the INBOX). Returns [uidvalidity, uid] when the server
	 * reports them (APPENDUID, RFC 4315), [] when it stored the message without reporting where, null when it refused.
	 * @throws DEEC_Mail_ImapException; its category is 'unclear' when the connection ended after the message was sent,
	 * so the server may or may not have stored it.
	 */
	public function append(string $folder, string $message): ?array
	{
		if (strcasecmp($folder, 'INBOX') === 0 || !self::folderName($folder)) throw new LogicException('IMAP append folder not allowed');
		if ($message === '' || strlen($message) > self::MAX_APPEND) throw new DEEC_Mail_ImapException('too_large');
		$sent = $this->continued;
		try { $status = $this->command('APPEND "' . addcslashes($folder, '"\\') . '" (\\Seen) {' . strlen($message) . '}', [$message], null, true); }
		catch (DEEC_Mail_ImapException $exception) { throw $this->continued > $sent ? new DEEC_Mail_ImapException('unclear') : $exception; }
		if ($status === null) return null;
		return preg_match('/^\[APPENDUID ([1-9][0-9]{0,9}) ([1-9][0-9]{0,9})\]/i', $status, $match) && (int)$match[1] <= 4294967295 && (int)$match[2] <= 4294967295 ? [(int)$match[1], (int)$match[2]] : [];
	}

	/** Whether the server can move messages (MOVE, RFC 6851); without it nothing is moved, never by copying and deleting. */
	public function canMove(): bool { return in_array('MOVE', $this->capabilities, true); }

	// UIDs moved per command at most.
	public const MAX_MOVE = 1000;

	/**
	 * Moves the listed UIDs of the folder opened with select() into $folder of the same account (UID MOVE, RFC 6851). The
	 * server moves each message or leaves it, also when it refuses part of the set. Returns null when it refused (NO or
	 * BAD), otherwise the new locations it reported with COPYUID (RFC 4315): uidvalidity of the target and target UID per
	 * source UID; uidvalidity null and no UIDs when it reported none. UIDs no longer in the folder are skipped by the
	 * server. Only the reported locations are certain: everything else is compared with the folders afterwards.
	 * @param list<int> $uids @return ?array{uidvalidity: ?int, uids: array<int, int>}
	 * @throws DEEC_Mail_ImapException unclear when the connection failed once the command was on its way
	 */
	public function move(array $uids, string $folder): ?array
	{
		$uids = array_values(array_unique(array_map('intval', $uids)));
		if (!$uids || count($uids) > self::MAX_MOVE || min($uids) < 1 || max($uids) > 4294967295 || !self::folderName($folder) || !$this->canMove()) throw new LogicException('IMAP move not allowed');
		$reported = [];
		try {
			$status = $this->command('UID MOVE ' . implode(',', $uids) . ' "' . addcslashes($folder, '"\\') . '"', [], static function (string $line) use (&$reported): void {
				if (preg_match('/^\* OK \[COPYUID /i', $line)) $reported[] = substr($line, 5);
			}, true);
		} catch (DEEC_Mail_ImapException $exception) { throw new DEEC_Mail_ImapException('unclear'); }
		if ($status === null) return null;
		$reported[] = $status;
		foreach ($reported as $text) {
			if (!preg_match('/^\[COPYUID ([1-9][0-9]{0,9}) ([0-9:,]+) ([0-9:,]+)\]/i', $text, $match) || (int)$match[1] > 4294967295) continue;
			$from = self::uidSet($match[2], count($uids));
			$to = self::uidSet($match[3], count($uids));
			if ($from === null || $to === null || count($from) !== count($to) || array_diff($from, $uids)) continue;
			return ['uidvalidity' => (int)$match[1], 'uids' => array_combine($from, $to)];
		}
		return ['uidvalidity' => null, 'uids' => []];
	}

	// The UIDs of a uid-set (RFC 9051 9: numbers and ranges, in the order given), null when it is invalid or holds more than $max.
	private static function uidSet(string $set, int $max): ?array
	{
		$uids = [];
		foreach (explode(',', $set) as $part) {
			if (!preg_match('/^([1-9][0-9]{0,9})(?::([1-9][0-9]{0,9}))?$/D', $part, $match)) return null;
			[$low, $high] = [(int)$match[1], (int)($match[2] ?? $match[1])];
			if (max($low, $high) > 4294967295 || abs($high - $low) + 1 > $max - count($uids)) return null;
			$uids = array_merge($uids, $low <= $high ? range($low, $high) : range($low, $high, -1));
		}
		return $uids;
	}

	public function logout(): void
	{
		try { if ($this->socket) $this->command('LOGOUT'); } catch (DEEC_Mail_ImapException $exception) {}
		$this->close();
	}

	public function __destruct() { $this->close(); }

	private function close(): void
	{
		if (is_resource($this->socket)) fclose($this->socket);
		$this->socket = null;
	}

	private function capability(): array
	{
		$capabilities = [];
		$this->command('CAPABILITY', [], static function (string $line) use (&$capabilities): void {
			if (preg_match('/^\* CAPABILITY (.+)$/iD', $line, $match)) $capabilities = array_map('strtoupper', preg_split('/ +/', trim($match[1])));
		});
		return $capabilities;
	}

	private function encrypt(): void
	{
		$failure = '';
		set_error_handler(static function (int $severity, string $message) use (&$failure): bool { $failure .= $message; return true; });
		try { $result = stream_socket_enable_crypto($this->socket, true); }
		finally { restore_error_handler(); }
		if ($result !== true) throw new DEEC_Mail_ImapException(stripos($failure, 'certificate') !== false || stripos($failure, 'peer') !== false ? 'certificate' : (stream_get_meta_data($this->socket)['timed_out'] ? 'timeout' : 'tls_unavailable'));
	}

	/**
	 * Sends one tagged command; $continuations are sent after each "+" request. Untagged responses go to $untagged.
	 * Returns the text after "OK"; NO/BAD become a protocol category the caller may refine, or null with $refusable.
	 */
	private function command(string $command, array $continuations = [], ?callable $untagged = null, bool $refusable = false): ?string
	{
		if (!self::allowed($command)) throw new LogicException('IMAP command not allowed');
		$tag = 'D' . str_pad((string)++$this->tag, 4, '0', STR_PAD_LEFT);
		$this->write($tag . ' ' . $command . "\r\n");
		while (true) {
			$line = $this->line();
			if (str_starts_with($line, '+')) {
				if (!$continuations) throw new DEEC_Mail_ImapException('protocol');
				$this->write(array_shift($continuations) . "\r\n");
				$this->continued++;
				continue;
			}
			if (str_starts_with($line, $tag . ' ')) {
				$status = substr($line, strlen($tag) + 1);
				if (preg_match('/^OK\b ?/i', $status)) return (string)substr($status, 3);
				if ($refusable && preg_match('/^(?:NO|BAD)\b/i', $status)) return null;
				throw new DEEC_Mail_ImapException('protocol');
			}
			if (!str_starts_with($line, '* ')) throw new DEEC_Mail_ImapException('protocol');
			if (preg_match('/^\* BYE\b/i', $line) && $command !== 'LOGOUT') throw new DEEC_Mail_ImapException('unreachable');
			[$line, $literals] = $this->literals($line);
			if ($untagged) $untagged($line, $literals);
		}
	}

	// Reads the literals announced at the end of a response line; returns the line with placeholders.
	private function literals(string $line): array
	{
		$literals = [];
		while (preg_match('/\{([0-9]{1,10})\}$/D', $line, $match)) {
			$size = (int)$match[1];
			if ($size > self::MAX_LITERAL) throw new DEEC_Mail_ImapException('too_large');
			$literals[] = $this->read($size);
			$line = substr($line, 0, -strlen($match[0])) . "\0" . (count($literals) - 1) . "\0" . $this->line();
		}
		return [$line, $literals];
	}

	// Parses the parenthesized FETCH attribute list into name => value.
	private function fetchItems(string $line, array $literals): array
	{
		if (!preg_match('/^\* [0-9]+ FETCH \((.*)\)$/isD', $line, $match)) return [];
		$tokens = [];
		preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|\0[0-9]+\0|\((?:[^()"]|"(?:[^"\\\\]|\\\\.)*")*\)|[^\s()"]+/s', $match[1], $found);
		foreach ($found[0] as $token) {
			if ($token[0] === '"') $tokens[] = stripcslashes(substr($token, 1, -1));
			elseif ($token[0] === "\0") $tokens[] = $literals[(int)trim($token, "\0")] ?? '';
			elseif ($token[0] === '(') $tokens[] = preg_split('/\s+/', trim($token, '() '), -1, PREG_SPLIT_NO_EMPTY);
			else $tokens[] = $token;
		}
		$items = [];
		for ($i = 0; $i + 1 < count($tokens); $i += 2) if (is_string($tokens[$i])) $items[strtoupper($tokens[$i])] = $tokens[$i + 1];
		return $items;
	}

	private function write(string $data): void
	{
		$this->guard();
		for ($written = 0; $written < strlen($data); $written += $count) {
			$count = @fwrite($this->socket, substr($data, $written));
			if (!$count) throw new DEEC_Mail_ImapException($this->timedOut() ? 'timeout' : 'unreachable');
		}
	}

	private function line(): string
	{
		$this->guard();
		$line = @fgets($this->socket, self::MAX_LINE + 2);
		if ($line === false) throw new DEEC_Mail_ImapException($this->timedOut() ? 'timeout' : 'unreachable');
		if (!str_ends_with($line, "\n")) throw new DEEC_Mail_ImapException(strlen($line) >= self::MAX_LINE ? 'protocol' : ($this->timedOut() ? 'timeout' : 'unreachable'));
		return rtrim($line, "\r\n");
	}

	private function read(int $size): string
	{
		$data = '';
		while (strlen($data) < $size) {
			$this->guard();
			$chunk = @fread($this->socket, min(65536, $size - strlen($data)));
			if ($chunk === false || $chunk === '') throw new DEEC_Mail_ImapException($this->timedOut() ? 'timeout' : 'unreachable');
			$data .= $chunk;
		}
		return $data;
	}

	private function guard(): void
	{
		if (!is_resource($this->socket)) throw new DEEC_Mail_ImapException('unreachable');
		$remaining = $this->remaining();
		if ($remaining < 1) throw new DEEC_Mail_ImapException('timeout');
		stream_set_timeout($this->socket, min(self::READ_TIMEOUT, $remaining));
	}

	private function remaining(): int { return (int)floor($this->deadline - microtime(true)); }

	private function timedOut(): bool { return is_resource($this->socket) && !empty(stream_get_meta_data($this->socket)['timed_out']); }
}
