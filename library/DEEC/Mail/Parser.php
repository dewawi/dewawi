<?php

// Bounded RFC 5322/MIME reader for untrusted inbound messages; structure splitting reuses Zend_Mime_Decode.
final class DEEC_Mail_Parser
{
	public const MAX_SIZE = 20971520;
	public const MAX_HEADER_SIZE = 262144;
	public const MAX_PARTS = 250;
	public const MAX_DEPTH = 12;
	public const MAX_ATTACHMENTS = 100;
	public const MAX_BODY = 4194304;
	public const MAX_ADDRESSES = 100;
	// Stored address lists must fit a TEXT column as JSON.
	public const MAX_ADDRESS_BYTES = 65535;
	// Delivery reports (RFC 3464, RFC 6533): the actions of a recipient and what the report says of all of them.
	public const DELIVERY_ACTIONS = ['failed', 'delayed', 'delivered', 'relayed', 'expanded'];
	public const DELIVERY_OUTCOMES = ['failed', 'partial', 'delayed', 'other'];

	private array $issues = [];
	private int $parts = 0;
	private bool $keepContent;
	private ?string $text = null;
	private ?string $html = null;
	private array $attachments = [];
	// A delivery report: the message is multipart/report of a delivery status; its status and header parts as read.
	private bool $report = false;
	private array $statuses = [];
	private array $reported = [];

	private function __construct(bool $keepContent) { $this->keepContent = $keepContent; }

	// Throws InvalidArgumentException with MAIL_* codes for input that is not stored at all.
	public static function parse(string $raw, bool $keepContent = false): array
	{
		if (trim($raw) === '') throw new InvalidArgumentException('MAIL_EMPTY');
		if (strlen($raw) > self::MAX_SIZE) throw new InvalidArgumentException('MAIL_TOO_LARGE');
		if (!preg_match('/\r?\n\r?\n/', $raw, $match, PREG_OFFSET_CAPTURE)) { $head = $raw; $body = ''; }
		else { $head = substr($raw, 0, $match[0][1]); $body = substr($raw, $match[0][1] + strlen($match[0][0])); }
		if (strlen($head) > self::MAX_HEADER_SIZE) throw new InvalidArgumentException('MAIL_TOO_LARGE');
		$headers = self::rawHeaders($head);
		if (!$headers || !array_intersect(array_keys($headers), ['from', 'date', 'message-id', 'subject', 'content-type'])) throw new InvalidArgumentException('MAIL_INVALID');

		$parser = new self($keepContent);
		$decoded = [];
		foreach ($headers as $name => $values) $decoded[$name] = count($values) === 1 ? self::decodeHeader($values[0]) : array_map([self::class, 'decodeHeader'], $values);
		$parser->walk($decoded, $body, 0);

		$date = $parser->date($headers['date'][0] ?? null);
		$references = self::ids(implode(' ', $headers['references'] ?? []), 50);
		$addresses = [];
		foreach (['from' => 'from', 'replyto' => 'reply-to', 'to' => 'to', 'cc' => 'cc'] as $key => $header) $addresses[$key] = $parser->addresses($headers[$header] ?? []);
		return [
			// Unverifiable attachment bytes block their download but do not make the message malformed.
			'status' => array_diff($parser->issues, ['attachment_unverified']) ? 'partial' : 'complete',
			'issues' => array_values(array_unique($parser->issues)),
			'messageid' => self::ids($headers['message-id'][0] ?? '', 1)[0] ?? null,
			'inreplyto' => self::ids($headers['in-reply-to'][0] ?? '', 1)[0] ?? null,
			'references' => $references ? implode(' ', $references) : null,
			...$addresses,
			'subject' => isset($headers['subject']) ? mb_substr(self::decodeHeader($headers['subject'][0]), 0, 998) : '',
			'date' => $date,
			// The topmost trace header records delivery to the receiving server.
			'received' => isset($headers['received'][0]) && str_contains($headers['received'][0], ';') ? $parser->date(substr(strrchr($headers['received'][0], ';'), 1), false) : null,
			'text' => $parser->text,
			'html' => $parser->html,
			'attachments' => $parser->attachments,
			'bulk' => self::bulkKind($headers),
			'delivery' => $parser->delivery(),
		];
	}

	/**
	 * Header features of mass mail in the head of a stored original (the part before the first empty line, read up to
	 * MAX_HEADER_SIZE), for messages stored before they were recorded. @return array{kind: string, key: ?string}
	 */
	public static function bulk(string $head): array
	{
		if (preg_match('/\r?\n\r?\n/', $head, $match, PREG_OFFSET_CAPTURE)) $head = substr($head, 0, $match[0][1]);
		return self::bulkKind(self::rawHeaders(substr($head, 0, self::MAX_HEADER_SIZE)));
	}

	// Mass mail as its headers declare it: spam (X-Spam-Flag or X-Spam-Status yes), a mailing list (List-Id, keyed by it;
	// Precedence bulk, list or junk), an automatic message (Auto-Submitted other than no, auto-reply headers) or only an
	// unsubscribe link; '' for none. Any sender can set these headers: they group messages, they never prove importance.
	private static function bulkKind(array $headers): array
	{
		$value = static fn(string $name): string => strtolower(trim($headers[$name][0] ?? ''));
		if ($value('x-spam-flag') === 'yes' || preg_match('/^yes\b/', $value('x-spam-status'))) return ['kind' => 'spam', 'key' => null];
		$list = $value('list-id');
		if (preg_match('/<([^<>]+)>/', $list, $match)) $list = trim($match[1]);
		if ($list !== '') return ['kind' => 'list', 'key' => hash('sha256', 'list:' . substr($list, 0, 255))];
		if (!in_array($value('auto-submitted'), ['', 'no'], true) || isset($headers['x-autoreply']) || isset($headers['x-autorespond'])) return ['kind' => 'auto', 'key' => null];
		if (in_array($value('precedence'), ['bulk', 'list', 'junk'], true)) return ['kind' => 'list', 'key' => null];
		return ['kind' => isset($headers['list-unsubscribe']) ? 'unsub' : '', 'key' => null];
	}

	public static function safeFilename(string $name, int $ordering, string $type = ''): string
	{
		$name = str_replace('\\', '/', $name);
		$name = (string)preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '', basename($name)) ?: '';
		$name = trim((string)preg_replace(['~[/:*?"<>|,;]~', '/\s+/u'], ['_', ' '], $name), " .\t");
		if (mb_strlen($name) > 150) {
			$extension = pathinfo($name, PATHINFO_EXTENSION);
			$extension = preg_match('/^[A-Za-z0-9]{1,10}$/D', $extension) ? '.' . $extension : '';
			$name = rtrim(mb_substr($name, 0, 150 - strlen($extension)), ' .') . $extension;
		}
		if ($name === '') $name = 'attachment-' . $ordering . ($type === 'message/rfc822' ? '.eml' : '.bin');
		return $name;
	}

	private static function rawHeaders(string $head): array
	{
		$headers = [];
		$lines = preg_split('/\r?\n(?![ \t])/', $head);
		foreach ($lines as $index => $line) {
			if (!preg_match('/^([!-9;-~]+)[ \t]*:(.*)$/sD', $line, $match)) {
				if ($index === 0 && str_starts_with($line, 'From ')) continue;
				if ($index === 0) return [];
				continue;
			}
			$headers[strtolower($match[1])][] = trim((string)preg_replace('/\r?\n[ \t]+/', ' ', $match[2]));
		}
		return $headers;
	}

	private static function decodeHeader(string $value): string
	{
		$decoded = str_contains($value, '=?') ? @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : $value;
		return self::cleanText(is_string($decoded) ? $decoded : $value, true);
	}

	private static function cleanText(string $value, bool $singleLine = false): string
	{
		if (!mb_check_encoding($value, 'UTF-8')) $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
		if (!$singleLine) $value = str_replace("\r\n", "\n", $value);
		$value = (string)preg_replace($singleLine ? '/[\x00-\x1f\x7f]+/' : '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $singleLine ? ' ' : '', $value);
		return $singleLine ? trim($value) : $value;
	}

	private static function ids(string $value, int $limit): array
	{
		preg_match_all('/<([!-;=?-~]{1,500})>/', $value, $matches);
		return array_slice(array_values(array_unique($matches[1])), 0, $limit);
	}

	private function date(?string $value, bool $required = true): ?DateTimeImmutable
	{
		if ($value === null) return null;
		$value = trim((string)preg_replace('/\([^()]*\)/', '', $value));
		try {
			$date = new DateTimeImmutable($value);
			if ((int)$date->format('Y') >= 1970 && (int)$date->format('Y') <= 2100) return $date->setTimezone(new DateTimeZone('UTC'));
		} catch (Exception $exception) {}
		if ($required) $this->issues[] = 'date';
		return null;
	}

	private function addresses(array $values): array
	{
		$result = [];
		foreach ($values as $value) {
			$segments = [];
			$current = '';
			$quoted = false; $angle = 0; $comment = 0;
			$length = strlen($value);
			for ($i = 0; $i < $length; $i++) {
				$char = $value[$i];
				if ($quoted && $char === '\\' && $i + 1 < $length) { $current .= $char . $value[++$i]; continue; }
				// Encoded words are atomic even when a sender left a separator unencoded.
				if (!$quoted && $char === '=' && preg_match('/\G=\?[^?\s]+\?[bBqQ]\?[^?\s]*\?=/', $value, $word, 0, $i)) { $current .= $word[0]; $i += strlen($word[0]) - 1; continue; }
				if ($char === '"' && !$comment) $quoted = !$quoted;
				elseif (!$quoted && $char === '(') $comment++;
				elseif (!$quoted && $char === ')' && $comment) $comment--;
				elseif (!$quoted && !$comment && $char === '<') $angle++;
				elseif (!$quoted && !$comment && $char === '>' && $angle) $angle--;
				elseif (!$quoted && !$comment && !$angle && ($char === ',' || $char === ';')) { $segments[] = $current; $current = ''; continue; }
				$current .= $char;
			}
			$segments[] = $current;
			foreach ($segments as $segment) {
				$segment = trim($segment);
				// Drop RFC 5322 group labels such as "undisclosed-recipients:".
				if (preg_match('/^(?:"[^"]*"|[^"<@:])*:\s*(.*)$/sD', $segment, $group)) $segment = trim($group[1]);
				if ($segment === '') continue;
				if (count($result) >= self::MAX_ADDRESSES) { $this->issues[] = 'addresses'; return $result; }
				$name = '';
				if (preg_match('/^(.*)<([^<>]*)>\s*(?:\([^()]*\))?$/sD', $segment, $match)) { $name = trim($match[1]); $address = trim($match[2]); }
				else {
					if (preg_match('/\(([^()]*)\)/', $segment, $comment)) $name = $comment[1];
					$address = trim((string)preg_replace('/\([^()]*\)/', '', $segment));
				}
				if (strlen($name) > 1 && $name[0] === '"' && str_ends_with($name, '"')) $name = stripcslashes(substr($name, 1, -1));
				$name = mb_substr(self::decodeHeader($name), 0, 255);
				$address = self::decodeHeader($address);
				if (strlen($address) > 254 || !preg_match('/^[^\s@<>"(),;:]+@[^\s@<>"(),;:]+$/uD', $address)) {
					if ($name === '') $name = mb_substr($address, 0, 255);
					$address = '';
					$this->issues[] = 'address';
				}
				if ($name === '' && $address === '') continue;
				$result[] = ['name' => $name, 'address' => $address];
				if (strlen(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) > self::MAX_ADDRESS_BYTES) { array_pop($result); $this->issues[] = 'addresses'; return $result; }
			}
		}
		return $result;
	}

	private function walk(array $headers, string $body, int $depth): void
	{
		if (++$this->parts > self::MAX_PARTS || $depth > self::MAX_DEPTH) { $this->issues[] = 'structure_limit'; return; }
		$type = 'text/plain';
		$params = [];
		$header = self::header($headers, 'content-type');
		if ($header !== '') {
			try {
				// The main value is read on its own: Zend_Mime_Decode keeps it under the key "type", which a parameter of the
				// same name (multipart/related; type="text/html") overwrites in the array of all parts.
				$type = self::value($header);
				$params = array_change_key_case((array)Zend_Mime_Decode::splitContentType($header), CASE_LOWER);
			} catch (Zend_Exception $exception) { $this->issues[] = 'content_type'; }
			if (!preg_match('~^[a-z0-9!#$&^_.+-]{1,64}/[a-z0-9!#$&^_.+-]{1,64}$~D', $type)) { $type = 'application/octet-stream'; $this->issues[] = 'content_type'; }
		}
		if (str_starts_with($type, 'multipart/')) {
			$boundary = (string)($params['boundary'] ?? '');
			$children = null;
			if ($boundary !== '' && strlen($boundary) <= 200) {
				try { $children = Zend_Mime_Decode::splitMessageStruct($body, $boundary); }
				catch (Zend_Exception $exception) {
					// A missing closing boundary indicates truncation; keep the complete parts.
					$this->issues[] = 'truncated';
					try { $children = Zend_Mime_Decode::splitMessageStruct($body . "\n--" . $boundary . "--\n", $boundary); } catch (Zend_Exception $retry) { $children = null; }
				}
			}
			if (!$children) { $this->issues[] = 'multipart'; $this->leaf([], $body, 'application/octet-stream', []); return; }
			// Only the message itself can be a report, never one forwarded or nested in it.
			if ($depth === 0) $this->report = $type === 'multipart/report' && in_array(strtolower(trim((string)($params['report-type'] ?? ''), " \"")), ['delivery-status', 'global-delivery-status'], true);
			foreach ($children as $child) $this->walk(is_array($child['header']) ? $child['header'] : [], (string)$child['body'], $depth + 1);
			return;
		}
		$this->leaf($headers, $body, $type, $params, $this->report && $depth === 1);
	}

	// A part of a delivery report: its status fields (one block for the message, then one per recipient, RFC 3464 §2.1),
	// or the header of the reported message (the whole message or its header only), read for its Message-ID.
	private function reportPart(string $type, string $content): void
	{
		if (in_array($type, ['message/delivery-status', 'message/global-delivery-status'], true)) {
			// One block for the message, then at most one more recipient than delivery() reads: a huge status part costs nothing.
			$blocks = preg_split('/\r?\n[ \t]*\r?\n/', trim($content), self::MAX_ADDRESSES + 2);
			$recipients = [];
			foreach (array_slice($blocks, 1) as $block) {
				$fields = self::rawHeaders($block);
				if (!$fields) return;
				$recipients[] = ['recipient' => self::cleanText(preg_replace('/^[^;]*;\s*/', '', $fields['final-recipient'][0] ?? $fields['original-recipient'][0] ?? '') ?? '', true),
					'action' => strtolower(trim(explode('(', $fields['action'][0] ?? '', 2)[0])), 'status' => preg_match('/^\d\.\d{1,3}\.\d{1,3}/', $fields['status'][0] ?? '', $match) ? $match[0] : null];
			}
			$this->statuses[] = $recipients;
		}
		elseif (in_array($type, ['text/rfc822-headers', 'message/rfc822', 'message/global', 'message/global-headers'], true)) {
			$head = preg_match('/\r?\n\r?\n/', $content, $match, PREG_OFFSET_CAPTURE) ? substr($content, 0, $match[0][1]) : $content;
			$this->reported[] = self::ids(self::rawHeaders(substr($head, 0, self::MAX_HEADER_SIZE))['message-id'][0] ?? '', 1)[0] ?? null;
		}
	}

	/**
	 * What a delivery report says (DELIVERY_OUTCOMES): failed when every recipient failed, partial when some did, delayed
	 * when none failed and one or more is delayed, other when all were delivered, relayed or expanded; and the Message-ID
	 * of the reported message. Nothing is guessed: no report, more than one status part, a recipient without a known action
	 * (DELIVERY_ACTIONS) or none at all give no outcome; a header part missing, without or with differing Message-IDs gives
	 * none of the reported message. @return array{report: ?string, for: ?string, recipients: list<array{recipient: string, action: string, status: ?string}>}
	 */
	private function delivery(): array
	{
		$recipients = count($this->statuses) === 1 ? array_slice($this->statuses[0], 0, self::MAX_ADDRESSES) : [];
		$actions = array_column($recipients, 'action');
		$known = $actions && !array_diff($actions, self::DELIVERY_ACTIONS);
		$failed = count(array_keys($actions, 'failed', true));
		$report = !$known ? null : ($failed === count($actions) ? 'failed' : ($failed ? 'partial' : (in_array('delayed', $actions, true) ? 'delayed' : 'other')));
		$for = $known && count(array_unique($this->reported)) === 1 ? $this->reported[0] : null;
		return ['report' => $report, 'for' => $for, 'recipients' => $known ? $recipients : []];
	}

	// The main value of a structured header (its parameters follow after the first semicolon).
	private static function value(string $header): string
	{
		return strtolower(trim(explode(';', $header, 2)[0], " \t\r\n\""));
	}

	private static function header(array $headers, string $name): string
	{
		$value = $headers[$name] ?? '';
		return trim((string)(is_array($value) ? reset($value) : $value));
	}

	private function leaf(array $headers, string $body, string $type, array $params, bool $report = false): void
	{
		$encoding = strtolower(self::header($headers, 'content-transfer-encoding'));
		$exact = false;
		if ($encoding === 'base64') {
			$content = (string)base64_decode((string)preg_replace('/[^A-Za-z0-9+\/=]/', '', $body));
			// Only strictly valid base64 proves the original bytes; MIME splitting normalizes line endings of other encodings.
			$clean = (string)preg_replace('/[\r\n\t ]+/', '', $body);
			$exact = strlen($clean) % 4 === 0 && preg_match('~^[A-Za-z0-9+/]*={0,2}$~D', $clean) && base64_decode($clean, true) === $content;
		}
		elseif ($encoding === 'quoted-printable') $content = quoted_printable_decode($body);
		else {
			if (!in_array($encoding, ['', '7bit', '8bit', 'binary'], true)) $this->issues[] = 'transfer_encoding';
			$content = $body;
		}
		if ($report) $this->reportPart($type, $content);
		$disposition = [];
		$dispositionHeader = self::header($headers, 'content-disposition');
		if ($dispositionHeader !== '') {
			try { $disposition = ['disposition' => self::value($dispositionHeader)] + array_change_key_case((array)Zend_Mime_Decode::splitHeaderField($dispositionHeader, null, 'disposition'), CASE_LOWER); }
			catch (Zend_Exception $exception) { $this->issues[] = 'disposition'; }
		}
		$filename = self::parameter($disposition, 'filename') ?? self::parameter($params, 'name');
		$attachment = strtolower((string)($disposition['disposition'] ?? '')) === 'attachment' || $filename !== null;
		if (!$attachment && in_array($type, ['text/plain', 'text/html'], true)) {
			$slot = $type === 'text/plain' ? 'text' : 'html';
			if ($this->$slot === null) {
				$text = $this->charset($content, strtolower((string)($params['charset'] ?? '')));
				if (strlen($text) > self::MAX_BODY) { $text = mb_strcut($text, 0, self::MAX_BODY, 'UTF-8'); $this->issues[] = 'body_truncated'; }
				$this->$slot = $text;
				return;
			}
		}
		if (count($this->attachments) >= self::MAX_ATTACHMENTS) { $this->issues[] = 'attachment_limit'; return; }
		$ordering = count($this->attachments) + 1;
		$contentId = trim(self::header($headers, 'content-id'), " <>");
		$item = [
			'ordering' => $ordering,
			'filename' => self::safeFilename($filename ?? '', $ordering, $type),
			'contenttype' => $type,
			'disposition' => strtolower((string)($disposition['disposition'] ?? '')) === 'inline' ? 'inline' : 'attachment',
			'contentid' => preg_match('/^[!-;=?-~]{1,255}$/D', $contentId) ? $contentId : null,
			'size' => strlen($content),
			'sha256' => hash('sha256', $content),
			'exact' => $exact,
		];
		if (!$exact) $this->issues[] = 'attachment_unverified';
		if ($this->keepContent) $item['content'] = $content;
		$this->attachments[] = $item;
	}

	// RFC 2231 extended and continued parameters, then RFC 2047 values already decoded by Zend.
	private static function parameter(array $params, string $name): ?string
	{
		$parts = [];
		foreach ($params as $key => $value) {
			if (!preg_match('/^' . $name . '\*(?:(\d{1,3})\*?)?$/D', (string)$key, $match)) continue;
			$parts[isset($match[1]) ? (int)$match[1] : 0] = [(string)$value, str_ends_with((string)$key, '*')];
		}
		if ($parts) {
			ksort($parts);
			$charset = 'UTF-8';
			$value = '';
			foreach ($parts as $index => [$part, $isExtended]) {
				if ($isExtended) {
					if ($index === 0 && preg_match("/^([A-Za-z0-9_.:-]*)'[^']*'(.*)$/sD", $part, $match)) { $charset = $match[1] ?: 'UTF-8'; $part = $match[2]; }
					$part = rawurldecode($part);
				}
				$value .= $part;
			}
			return self::convert($value, strtolower($charset)) ?? self::cleanText($value, true);
		}
		return isset($params[$name]) ? self::cleanText((string)$params[$name], true) : null;
	}

	private function charset(string $content, string $charset): string
	{
		$converted = self::convert($content, $charset);
		if ($converted === null) { $this->issues[] = 'charset'; $converted = $content; }
		return self::cleanText($converted);
	}

	private static function convert(string $content, string $charset): ?string
	{
		$charset = trim($charset, " \"'");
		if (in_array($charset, ['', 'utf-8', 'utf8', 'us-ascii', 'ascii'], true)) return mb_check_encoding($content, 'UTF-8') ? $content : null;
		if (!preg_match('/^[a-z0-9_.:-]{1,40}$/D', $charset)) return null;
		if ($charset === 'iso-8859-1' || $charset === 'latin1') $charset = 'windows-1252';
		try {
			if (in_array(strtolower($charset), array_map('strtolower', mb_list_encodings()), true)) return mb_convert_encoding($content, 'UTF-8', $charset);
		} catch (ValueError $exception) {}
		$converted = @iconv($charset, 'UTF-8//IGNORE', $content);
		return is_string($converted) ? $converted : null;
	}
}
