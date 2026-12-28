<?php

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/fixtures.php';
restore_exception_handler();
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function rejects(callable $run, string $expected, string $message): void {
	try { $run(); } catch (Throwable $e) { check($e->getMessage() === $expected || (string)$e->getCode() === $expected, $message . ': ' . get_class($e) . ' ' . $e->getMessage()); return; }
	throw new RuntimeException($message . ': accepted');
}
$remote = getenv('DEWAWI_MAIL_REMOTE') ?: 'http://127.0.0.1:9';
$messages = mailFixtures($remote);

// --- Parser: structure, encodings, identities and limits (no database) ---
$plain = DEEC_Mail_Parser::parse($messages['plain']);
check($plain['status'] === 'complete' && $plain['messageid'] === 'plain-1@example.invalid' && $plain['subject'] === 'Plain inquiry', 'Plain headers');
check($plain['from'] === [['name' => 'Anna Beispiel', 'address' => 'anna@example.invalid']], 'From address');
check($plain['cc'] === [['name' => 'Doe, Jane', 'address' => 'jane@example.invalid'], ['name' => 'Bob', 'address' => 'bob@example.invalid']], 'Quoted comma and comment names');
check($plain['date']->format('Y-m-d H:i:s') === '2026-12-01 08:29:00' && $plain['received']->format('Y-m-d H:i:s') === '2026-12-01 08:30:05', 'UTC date and topmost Received time');
check(str_contains($plain['text'], '<script>alert(1)</script>') && $plain['html'] === null, 'Plain text kept verbatim for escaped rendering');
$html = DEEC_Mail_Parser::parse($messages['html']);
check($html['subject'] === 'Grüße aus Köln 😀', 'RFC 2047 ISO-8859-1 and UTF-8 base64 subject: ' . $html['subject']);
check($html['from'][0]['name'] === 'Jürgen Müller' && $html['inreplyto'] === 'plain-1@example.invalid' && $html['references'] === 'plain-1@example.invalid older@example.invalid', 'Encoded sender and thread headers');
check($html['text'] === "Schöne Grüße aus Köln\n" && str_contains($html['html'], 'Schöne Grüße 😀'), 'Alternative text (QP latin-1) and HTML (QP UTF-8)');
$attachments = DEEC_Mail_Parser::parse($messages['attachments'], true);
check($attachments['status'] === 'complete' && count($attachments['attachments']) === 5 && str_contains($attachments['html'], 'cid:logo@example.invalid'), 'Nested multipart/mixed + related');
[$logo, $pdf, $evil, $xlsx, $forward] = $attachments['attachments'];
check($logo['disposition'] === 'inline' && $logo['contentid'] === 'logo@example.invalid' && $logo['filename'] === 'attachment-1.bin' && str_starts_with($logo['content'], "\x89PNG"), 'Inline image metadata');
check($pdf['filename'] === 'Rechnung Ä.pdf' && $pdf['content'] === "%PDF-1.4\n% synthetic invoice\n%%EOF\n" && $pdf['size'] === 35 && $pdf['sha256'] === hash('sha256', $pdf['content']), 'RFC 2231 filename, bidi control removed, base64 content: ' . $pdf['filename']);
check($evil['filename'] === '_script_evil.html' && $evil['contenttype'] === 'text/html', 'Path traversal and markup removed from filename: ' . $evil['filename']);
check($xlsx['filename'] === 'Übersicht.xlsx' && $forward['contenttype'] === 'message/rfc822' && $forward['filename'] === 'attachment-5.eml', 'Encoded filename and attached message');
foreach ($attachments['attachments'] as $item) check(DEEC_Emailattachment::validFilename($item['filename']), 'Attachment filename usable by existing validators');
check($logo['exact'] && $pdf['exact'] && $xlsx['exact'] && !$evil['exact'] && !$forward['exact'] && in_array('attachment_unverified', $attachments['issues'], true), 'Only strictly valid base64 attachments are byte-verifiable');
$binary = "\r\n \x00\x01binary\r\nline\n\r\n  ";
$part = fn(string $encoding, string $payload) => "From: a@example.invalid\r\nSubject: Encodings\r\nContent-Type: multipart/mixed; boundary=\"XX\"\r\n\r\n--XX\r\nContent-Type: text/plain\r\n\r\nhi\r\n--XX\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=\"a.bin\"\r\nContent-Transfer-Encoding: $encoding\r\n\r\n$payload\r\n--XX--\r\n";
$exactBinary = DEEC_Mail_Parser::parse($part('base64', chunk_split(base64_encode($binary))), true);
check($exactBinary['attachments'][0]['exact'] && $exactBinary['attachments'][0]['content'] === $binary && $exactBinary['status'] === 'complete', 'Base64 binary attachment is exact');
foreach (['binary' => $binary, 'quoted-printable' => quoted_printable_encode($binary), 'base64' => base64_encode($binary) . '!', 'base64 ' => substr(base64_encode($binary), 0, -1)] as $encoding => $payload) {
	$parsedPart = DEEC_Mail_Parser::parse($part(trim($encoding), $payload), true);
	check(!$parsedPart['attachments'][0]['exact'] && $parsedPart['status'] === 'complete' && in_array('attachment_unverified', $parsedPart['issues'], true), 'Unverifiable ' . $encoding . ' attachment is marked without making the message malformed');
}
$noid = DEEC_Mail_Parser::parse($messages['noid']);
check($noid['messageid'] === null && $noid['date'] === null && in_array('date', $noid['issues'], true) && $noid['subject'] === 'Привет 世界', 'Missing Message-ID, invalid date, Cyrillic/CJK subject');
check($noid['text'] === "Preis: 100 € – äöü\n", 'Windows-1252 body');
$truncated = DEEC_Mail_Parser::parse($messages['truncated']);
check($truncated['status'] === 'partial' && in_array('truncated', $truncated['issues'], true) && $truncated['text'] === "Visible part\n", 'Missing closing boundary keeps complete parts');
// HTML with an embedded logo as PHPMailer and many clients build it: the "type" parameter of multipart/related never
// replaces the main type, whatever its order, case or folding; without it, and with a regular attachment, the same.
$png = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgZGQEAAAKAARnd4kv\r\nAAAAAElFTkSuQmCC";
$related = fn(string $type) => "Content-Type: $type\r\n\r\n--b2=_demo\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
	. base64_encode('<p>Testantwort</p><img src="cid:test-logo" alt="Logo">') . "\r\n--b2=_demo\r\nContent-Type: image/png; name=\"logo.png\"\r\nContent-ID: <test-logo>\r\n"
	. "Content-Disposition: inline; filename=\"logo.png\"\r\nContent-Transfer-Encoding: base64\r\n\r\n$png\r\n--b2=_demo--\r\n";
$alternative = fn(string $type) => "From: Test <kunde@example.invalid>\r\nTo: team@example.invalid\r\nSubject: Testanfrage\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"b1=_demo\"\r\n\r\n"
	. "--b1=_demo\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nTextalternative\r\n--b1=_demo\r\n" . $related($type) . "--b1=_demo--\r\n";
foreach (['multipart/related;\r\n boundary="b2=_demo";\r\n type="text/html"', 'multipart/related; type="text/html"; boundary="b2=_demo"', 'Multipart/Related; TYPE="Text/HTML"; BOUNDARY="b2=_demo"',
	'multipart/related; boundary="b2=_demo"'] as $type) {
	$parsed = DEEC_Mail_Parser::parse($alternative($type), true);
	check($parsed['text'] === "Textalternative\n" && $parsed['html'] === '<p>Testantwort</p><img src="cid:test-logo" alt="Logo">' && count($parsed['attachments']) === 1
		&& $parsed['attachments'][0]['contentid'] === 'test-logo' && $parsed['attachments'][0]['disposition'] === 'inline' && str_starts_with($parsed['attachments'][0]['content'], "\x89PNG") && !$parsed['issues'],
		'multipart/related read as such, HTML and logo apart: ' . json_encode([$type, $parsed['html'], $parsed['issues']]));
}
$mixed = DEEC_Mail_Parser::parse("From: a@example.invalid\r\nSubject: Mit Anhang\r\nContent-Type: multipart/mixed; boundary=\"m1\"\r\n\r\n--m1\r\n" . $related('multipart/related; boundary="b2=_demo"; type="text/html"')
	. "--m1\r\nContent-Type: application/pdf; name=\"a.pdf\"\r\nContent-Disposition: ATTACHMENT; filename=\"a.pdf\"; disposition=inline\r\nContent-Transfer-Encoding: base64\r\n\r\n" . base64_encode("%PDF-1.4\n%%EOF\n") . "\r\n--m1--\r\n", true);
check(str_starts_with((string)$mixed['html'], '<p>Testantwort</p>') && array_column($mixed['attachments'], 'contenttype') === ['image/png', 'application/pdf'] && $mixed['attachments'][1]['disposition'] === 'attachment'
	&& $mixed['attachments'][1]['filename'] === 'a.pdf', 'Embedded logo and a regular attachment; a "disposition" parameter never replaces the disposition: ' . json_encode(array_column($mixed['attachments'], 'disposition')));
rejects(fn() => DEEC_Mail_Parser::parse(''), 'MAIL_EMPTY', 'Empty source');
rejects(fn() => DEEC_Mail_Parser::parse("just some text\nwithout headers\n"), 'MAIL_INVALID', 'Non-message source');
rejects(fn() => DEEC_Mail_Parser::parse("X-Only: header\r\n\r\nbody"), 'MAIL_INVALID', 'No message header');
rejects(fn() => DEEC_Mail_Parser::parse("Subject: big\r\n\r\n" . str_repeat('a', DEEC_Mail_Parser::MAX_SIZE)), 'MAIL_TOO_LARGE', 'Oversized message');
rejects(fn() => DEEC_Mail_Parser::parse('Subject: ' . str_repeat('h', DEEC_Mail_Parser::MAX_HEADER_SIZE) . "\r\n\r\nbody"), 'MAIL_TOO_LARGE', 'Oversized header');
$many = "Subject: many\r\nContent-Type: multipart/mixed; boundary=b\r\n\r\n" . str_repeat("--b\r\nContent-Type: application/octet-stream\r\n\r\nx\r\n", 400) . "--b--\r\n";
$parsedMany = DEEC_Mail_Parser::parse($many);
check(count($parsedMany['attachments']) === DEEC_Mail_Parser::MAX_ATTACHMENTS && $parsedMany['status'] === 'partial', 'Part/attachment limits');
$deep = "Subject: deep\r\nContent-Type: multipart/mixed; boundary=b0\r\n\r\n";
for ($i = 1; $i <= 20; $i++) $deep .= "--b" . ($i - 1) . "\r\nContent-Type: multipart/mixed; boundary=b$i\r\n\r\n";
check(in_array('structure_limit', DEEC_Mail_Parser::parse($deep)['issues'], true), 'Nesting depth limit');
$big = DEEC_Mail_Parser::parse("Subject: long\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n" . str_repeat('ä', DEEC_Mail_Parser::MAX_BODY));
check(strlen($big['text']) <= DEEC_Mail_Parser::MAX_BODY && mb_check_encoding($big['text'], 'UTF-8') && in_array('body_truncated', $big['issues'], true), 'Body size limit keeps valid UTF-8');
check(DEEC_Mail_Parser::safeFilename("\u{0000}..\\..\\CON\u{202E}gpj.exe", 3) === 'CONgpj.exe' && DEEC_Mail_Parser::safeFilename('...', 2) === 'attachment-2.bin', 'Unsafe filenames');
check(mb_strlen(DEEC_Mail_Parser::safeFilename(str_repeat('ü', 300) . '.pdf', 1)) === 150 && str_ends_with(DEEC_Mail_Parser::safeFilename(str_repeat('ü', 300) . '.pdf', 1), '.pdf'), 'Long filename keeps extension');
$folded = DEEC_Mail_Parser::parse("From mbox-separator\r\nSubject: =?utf-8?q?folded?=\r\n =?utf-8?q?_subject?=\r\nTo: Group: a@example.invalid, b@example.invalid;\r\n\r\nx");
check($folded['subject'] === 'folded subject' && count($folded['to']) === 2, 'Folded encoded words and address groups');
$crowded = DEEC_Mail_Parser::parse("Subject: crowded\r\nTo: " . implode(', ', array_map(fn($i) => "r$i@example.invalid", range(1, 150))) . "\r\n\r\nx");
check(count($crowded['to']) === DEEC_Mail_Parser::MAX_ADDRESSES && $crowded['status'] === 'partial' && in_array('addresses', $crowded['issues'], true), 'Address count limit marks message partial');
$wide = "Subject: wide\r\nCc: " . implode(",\r\n ", array_map(fn($i) => '"' . str_repeat('😀', 255) . "\" <w$i@example.invalid>", range(1, 100))) . "\r\n\r\nx";
$parsedWide = DEEC_Mail_Parser::parse($wide);
check(count($parsedWide['cc']) < 100 && strlen(json_encode($parsedWide['cc'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) <= DEEC_Mail_Parser::MAX_ADDRESS_BYTES && $parsedWide['status'] === 'partial', 'Address list fits its storage column');

// Delivery reports (RFC 3464): the outcome only from the Action fields of the status part of a message that is itself a
// report of the delivery status, the reported message only from its header part; nothing is guessed from the part type,
// the subject or a report forwarded inside another message.
$dsn = static function (array $blocks, string $head = "Message-ID: <ours-1@example.invalid>\r\nSubject: AW: Anfrage\r\n", string $type = 'multipart/report; report-type=delivery-status', string $human = "Content-Type: text/plain\r\n\r\nReport.\r\n"): string {
	$status = "Reporting-MTA: dns; relay.invalid\r\n\r\n" . implode("\r\n", array_map(static fn(array $b) => "Final-Recipient: rfc822; {$b[0]}\r\nAction: {$b[1]}\r\n" . ($b[2] !== '' ? "Status: {$b[2]}\r\n" : ''), $blocks));
	$body = "--r\r\n$human--r\r\nContent-Type: message/delivery-status\r\n\r\n$status\r\n--r\r\nContent-Type: text/rfc822-headers\r\n\r\n$head\r\n--r--\r\n";
	return "From: Mail Delivery System <mailer-daemon@relay.invalid>\r\nTo: <team@example.invalid>\r\nSubject: Unzustellbar: AW: Anfrage\r\nMessage-ID: <r@relay.invalid>\r\nMIME-Version: 1.0\r\nContent-Type: $type; boundary=\"r\"\r\n\r\n$body";
};
$one = [['a@kunde.invalid', 'failed', '5.1.1']];
$alternativeHuman = "Content-Type: multipart/alternative; boundary=\"h\"\r\n\r\n--h\r\nContent-Type: text/plain\r\n\r\nx\r\n--h\r\nContent-Type: text/html\r\n\r\n<p>x</p>\r\n--h--\r\n";
$forwarded = "From: Kollege <kollege@example.invalid>\r\nSubject: WG: Unzustellbar\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"f\"\r\n\r\n--f\r\nContent-Type: text/plain\r\n\r\nSiehe unten.\r\n--f\r\n"
	. substr($dsn($one), strpos($dsn($one), 'MIME-Version')) . "\r\n--f--\r\n";
$deliveryCases = [
	'failed' => [$dsn($one), ['failed', 'ours-1@example.invalid', [['recipient' => 'a@kunde.invalid', 'action' => 'failed', 'status' => '5.1.1']]]],
	'partial' => [$dsn([['a@kunde.invalid', 'failed', '5.1.1'], ['b@kunde.invalid', 'delivered', '2.0.0']]), ['partial', 'ours-1@example.invalid', 2]],
	'delayed' => [$dsn([['a@kunde.invalid', 'delayed', '4.4.7'], ['b@kunde.invalid', 'delivered', '2.0.0']]), ['delayed', 'ours-1@example.invalid', 2]],
	'other' => [$dsn([['a@kunde.invalid', 'relayed', ''], ['b@kunde.invalid', 'expanded', '2.0.0']]), ['other', 'ours-1@example.invalid', 2]],
	'case and comment' => [$dsn([['a@kunde.invalid', 'FAILED (bad mailbox)', '5.1.1 (user unknown)']]), ['failed', 'ours-1@example.invalid', 1]],
	'alternative text part' => [$dsn($one, "Message-ID: <ours-1@example.invalid>\r\n", 'multipart/report; report-type=delivery-status', $alternativeHuman), ['failed', 'ours-1@example.invalid', 1]],
	'no Message-ID in the header part' => [$dsn($one, "Subject: AW: Anfrage\r\n"), ['failed', null, 1]],
	// A Message-ID with other than ASCII or longer than 500 characters names no message (never a shortened one).
	'non-ASCII Message-ID' => [$dsn($one, "Message-ID: <angebot-büro@example.invalid>\r\n"), ['failed', null, 1]],
	'Message-ID of 500 characters' => [$dsn($one, 'Message-ID: <' . str_repeat('a', 489) . "@ex.invalid>\r\n"), ['failed', str_repeat('a', 489) . '@ex.invalid', 1]],
	'Message-ID of 501 characters' => [$dsn($one, 'Message-ID: <' . str_repeat('a', 490) . "@ex.invalid>\r\n"), ['failed', null, 1]],
	'Message-ID of 513 characters' => [$dsn($one, 'Message-ID: <' . str_repeat('a', 502) . "@ex.invalid>\r\n"), ['failed', null, 1]],
	'150 recipients, the first 100 read' => [$dsn(array_fill(0, 150, ['a@kunde.invalid', 'failed', '5.1.1'])), ['failed', 'ours-1@example.invalid', 100]],
	'unknown action' => [$dsn([['a@kunde.invalid', 'bounced', '5.0.0']]), [null, null, 0]],
	'no recipient block' => [$dsn([]), [null, null, 0]],
	'read receipt' => [$dsn($one, "Message-ID: <ours-1@example.invalid>\r\n", 'multipart/report; report-type=disposition-notification'), [null, null, 0]],
	'mixed, not a report' => [$dsn($one, "Message-ID: <ours-1@example.invalid>\r\n", 'multipart/mixed'), [null, null, 0]],
	'forwarded report' => [$forwarded, [null, null, 0]],
];
$deliveryGot = [];
foreach ($deliveryCases as $name => [$raw, [$report, $for, $recipients]]) {
	$got = DEEC_Mail_Parser::parse($raw)['delivery'];
	$deliveryGot[$name] = $got;
	check($got['report'] === $report && $got['for'] === $for && (is_int($recipients) ? count($got['recipients']) === $recipients : $got['recipients'] === $recipients), "Delivery report, $name: " . json_encode($got));
}
check(DEEC_Mail_Parser::parse($messages['plain'])['delivery'] === ['report' => null, 'for' => null, 'recipients' => []], 'An ordinary message is no delivery report');

// --- HTML sanitization ---
$safe = DEEC_Mail_Html::sanitize($html['html']);
foreach (['<script', 'onload', 'onerror', 'javascript', '/remote-', '/xss', 'track.gif', '<iframe', '<form', '<input', '<svg', '<object', 'url(', 'refresh', 'svg+xml', '<style'] as $needle) check(stripos($safe['html'], $needle) === false, 'Sanitized HTML contains ' . $needle);
check(str_contains($safe['html'], '<h1>Schöne Grüße 😀</h1>') && str_contains($safe['html'], 'style="color: #123456"') && str_contains($safe['html'], 'href="https://example.invalid/info" target="_blank" rel="noopener noreferrer nofollow"'), 'Safe formatting and links remain: ' . $safe['html']);
check(str_contains($safe['html'], '[Tracking]') && $safe['blocked'] >= 4, 'Blocked external content is reported');
$cid = DEEC_Mail_Html::sanitize($attachments['html']);
check(!str_contains($cid['html'], 'cid:') && str_contains($cid['html'], '[Logo]'), 'cid: images are not loaded');
foreach (['<a href=" JAVASCRIPT:alert(1)">x</a>', '<a href="data:text/html,<script>">x</a>', '<a href="vbscript:x">x</a>', '<img src="//remote.invalid/x">', '<div style="width:expression(alert(1))">x</div>', '<p style="background:u\\72l(x)">x</p>', '<![CDATA[<script>x</script>]]>', '<math><a xlink:href="javascript:x">m</a></math>', '<base href="https://remote.invalid/">', '<meta http-equiv="refresh" content="0">', '<table background="http://remote.invalid/bg"><tr><td>c</td></tr></table>'] as $vector) {
	$out = DEEC_Mail_Html::sanitize($vector)['html'];
	check(!preg_match('~javascript|vbscript|data:text|remote\.invalid|expression|\\\\|<script|<base|<meta|xlink~i', $out), 'Vector survived: ' . $vector . ' => ' . $out);
}
$document = DEEC_Mail_Html::document('<p>x</p>', 'de-DE');
check(str_contains($document, "default-src 'none'; img-src data:; style-src 'unsafe-inline'") && str_contains($document, '<base target="_blank">'), 'Frame document CSP');

// --- Schema: fresh installation contains the migration objects exactly ---
foreach (['mailbox', 'mailboxuser', 'mailmessage', 'mailattachment'] as $table) check((bool)$db->fetchOne('SHOW TABLES LIKE ?', [$table]), 'Fresh schema table ' . $table);
$outgoing = static fn() => [$db->fetchAll('CHECKSUM TABLE emailmessage, emailmessageattachment, emailattachment, email_suppression'), $db->fetchOne('SELECT COUNT(*) FROM emailmessage')];
foreach ([1 => 0, 2 => 1, 3 => 0] as $client => $parent) $db->insert('client', ['id' => $client, 'parentid' => $parent, 'company' => 'Tenant ' . $client, 'activated' => 1]);
foreach ([1 => [1, 0], 2 => [1, 0], 3 => [2, 0], 4 => [1, 1], 5 => [3, 0], 6 => [1, 0]] as $id => [$client, $admin]) $db->insert('user', ['id' => $id, 'name' => 'Member ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => $id === 6 ? 1 : 0]);
$db->insert('emailmessage', ['contactid' => 1, 'documentid' => 0, 'module' => 'contacts', 'controller' => 'contact', 'sender' => 'sales@example.invalid', 'recipient' => 'customer@example.invalid', 'subject' => 'Existing outgoing', 'body' => '<p>kept</p>', 'clientid' => 1, 'response' => 'sent', 'deliverystatus' => 'accepted', 'messagesent' => '2026-11-01 10:00:00', 'messagesentby' => 1]);
$before = $outgoing();

// --- Local CLI from a disposable mirror (writes only below the fixture directory) ---
$cli = function (array $arguments, int $expected = 0) use ($work): array {
	$command = array_merge(['php', $work . '/tools/mail-import.php'], $arguments, ['--socket=' . $work . '/mysql.sock', '--database=mail_test', '--db-user=root']);
	$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work, ['DEWAWI_MAIL_DB_PASSWORD' => '', 'PATH' => getenv('PATH')]);
	$out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
	$code = proc_close($process);
	check($code === $expected, 'CLI exit ' . $code . ' for ' . $arguments[0] . ': ' . $err . $out);
	return [$code === 0 || $code === 2 ? json_decode($out, true) : null, $err];
};
$mailbox = fn(int $client, string $name, string $address) => $cli(['mailbox-add', '--client=' . $client, '--actor=1', '--name=' . $name, '--address=' . $address])[0]['mailbox'];
$sales = $mailbox(1, 'Vertrieb', 'Sales@Example.invalid');
$support = $mailbox(1, 'Support', 'support@example.invalid');
$hr = $mailbox(1, 'Personal', 'hr@example.invalid');
$child = $mailbox(2, 'Tochter', 'child@example.invalid');
$other = $mailbox(3, 'Fremd', 'sales@example.invalid');
check($db->fetchOne('SELECT address FROM mailbox WHERE id = ?', [$sales]) === 'sales@example.invalid', 'Mailbox address normalized');
check(str_contains($cli(['mailbox-add', '--client=1', '--actor=1', '--name=Dup', '--address=sales@example.invalid'], 1)[1], 'Mail tool failed'), 'Duplicate mailbox address rejected');
$cli(['mailbox-add', '--client=1', '--actor=1', '--name=Bad', '--address=not-an-address'], 1);
$cli(['mailbox-add', '--client=1', '--actor=6', '--name=Ghost', '--address=ghost@example.invalid'], 1);
$cli(['bogus'], 1);
$cli(['import', '--client=1', '--actor=1', '--mailbox=' . $sales], 1);
foreach ([[$sales, 1], [$support, 1], [$hr, 4], [$child, 3], [$other, 5]] as [$box, $member]) $cli(['grant', '--client=' . (int)$db->fetchOne('SELECT clientid FROM mailbox WHERE id = ?', [$box]), '--actor=1', '--mailbox=' . $box, '--member=' . $member]);
$cli(['grant', '--client=1', '--actor=1', '--mailbox=' . $sales, '--member=3'], 1); // child tenant user
$cli(['grant', '--client=1', '--actor=1', '--mailbox=' . $sales, '--member=6'], 1); // deleted user
$cli(['grant', '--client=1', '--actor=1', '--mailbox=' . $child, '--member=1'], 1); // foreign mailbox id
$cli(['grant', '--client=1', '--actor=1', '--mailbox=' . $sales, '--member=2']);
$cli(['revoke', '--client=1', '--actor=1', '--mailbox=' . $sales, '--member=2']);
check($cli(['list', '--client=1'])[0][0] === ['mailbox' => $sales, 'name' => 'Vertrieb', 'address' => 'sales@example.invalid', 'members' => [1]], 'Mailbox listing');
mkdir($work . '/eml');
foreach ($messages as $name => $raw) file_put_contents($work . '/eml/' . $name . '.eml', $raw);
file_put_contents($work . '/eml/garbage.eml', "no headers here\n");
file_put_contents($work . '/eml/huge.eml', "Subject: huge\r\n\r\n" . str_repeat('x', DEEC_Mail_Parser::MAX_SIZE + 1));
symlink($work . '/eml/plain.eml', $work . '/eml/link.eml');
$files = array_map(fn($name) => '--file=' . $work . '/eml/' . $name . '.eml', ['plain', 'html', 'attachments', 'noid', 'duplicate-id-a', 'duplicate-id-b', 'truncated', 'garbage', 'huge', 'link', 'plain']);
[$result] = $cli(array_merge(['import', '--client=1', '--actor=1', '--mailbox=' . $sales], $files, ['--file=' . $work . '/eml/plain.txt']), 2);
$byFile = [];
foreach ($result as $row) $byFile[$row['file']][] = $row;
check($byFile['plain.eml'][0]['created'] === true && $byFile['plain.eml'][1] === ['file' => 'plain.eml', 'id' => $byFile['plain.eml'][0]['id'], 'created' => false, 'status' => 'complete'], 'Repeated import returns the stored message');
check($byFile['garbage.eml'][0]['error'] === 'MAIL_INVALID' && $byFile['huge.eml'][0]['error'] === 'MAIL_TOO_LARGE' && $byFile['link.eml'][0]['error'] === 'MAIL_FILE_INVALID' && $byFile['plain.txt'][0]['error'] === 'MAIL_FILE_INVALID', 'Rejected import files');
check($byFile['truncated.eml'][0]['status'] === 'partial' && $byFile['noid.eml'][0]['status'] === 'partial', 'Malformed messages stored as partial');
check($byFile['duplicate-id-a.eml'][0]['id'] !== $byFile['duplicate-id-b.eml'][0]['id'] && (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE messageid = 'same@example.invalid'") === 2, 'Message-ID is not a unique key');
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage') === 7, 'No unintended duplicates');
check(!str_contains(json_encode($result), 'Plain inquiry') && !str_contains(json_encode($result), 'Hello team'), 'CLI output omits message content');
$ids = array_map(fn($rows) => $rows[0]['id'] ?? null, $byFile);

// --- Stored rows ---
$row = $db->fetchRow('SELECT * FROM mailmessage WHERE id = ?', [$ids['plain.eml']]);
check($row['fromname'] === 'Anna Beispiel' && $row['receivedutc'] === '2026-12-01 08:30:05' && $row['sentutc'] === '2026-12-01 08:29:00' && $row['source'] === 'import' && $row['folder'] === null && $row['uid'] === null, 'Stored plain message');
check(json_decode($row['cc'], true)[0]['name'] === 'Doe, Jane' && json_decode($row['recipients'], true) === [['name' => 'Vertrieb', 'address' => 'sales@example.invalid']], 'Stored recipient lists');
$rawPath = $work . '/' . $row['rawpath'];
check($row['rawpath'] === Mail_Model_Database::rawPath(1, $sales, hash('sha256', $messages['plain'])) && str_starts_with($row['rawpath'], 'files/mail/1/0/1/') && file_get_contents($rawPath) === $messages['plain'] && (fileperms($rawPath) & 0777) === 0640, 'Original stored byte-identical in private storage');
check(!glob(dirname($rawPath) . '/*.tmp'), 'No temporary files remain');
check((int)$db->fetchOne('SELECT attachmentcount FROM mailmessage WHERE id = ?', [$ids['attachments.eml']]) === 5 && $db->fetchCol('SELECT filename FROM mailattachment WHERE mailmessageid = ? ORDER BY ordering', [$ids['attachments.eml']]) === ['attachment-1.bin', 'Rechnung Ä.pdf', '_script_evil.html', 'Übersicht.xlsx', 'attachment-5.eml'], 'Attachment metadata rows');
check($db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$ids['noid.eml']]) === null, 'Missing Message-ID stored as NULL');

// --- Import service: identities, scopes and concurrency ---
$service = new Mail_Service_Import(Mail_Model_Database::adapter(), 1);
check($service->import(1, $support, $messages['plain'])['created'] === true, 'Same source in another mailbox is a separate message');
rejects(fn() => $service->import(1, $child, $messages['plain']), 'MAIL_MAILBOX_UNAVAILABLE', 'Foreign tenant mailbox');
rejects(fn() => $service->import(1, 999, $messages['plain']), 'MAIL_MAILBOX_UNAVAILABLE', 'Unknown mailbox');
$imap = ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => 42];
check(Mail_Service_Import::sourceKey('a', $imap) !== Mail_Service_Import::sourceKey('a', ['uidvalidity' => 8] + $imap) && Mail_Service_Import::sourceKey('a', $imap) !== Mail_Service_Import::sourceKey('a'), 'IMAP identity includes UIDVALIDITY');
$first = $service->import(1, $sales, $messages['plain'], $imap);
check($first['created'] && $first['id'] !== $ids['plain.eml'] && $service->import(1, $sales, $messages['plain'], $imap) === ['id' => $first['id'], 'created' => false, 'status' => 'complete'], 'IMAP UID identity is idempotent');
check($db->fetchRow('SELECT folder, uidvalidity, uid FROM mailmessage WHERE id = ?', [$first['id']]) === ['folder' => 'INBOX', 'uidvalidity' => '7', 'uid' => '42'], 'IMAP location stored');
foreach ([['type' => 'imap'], ['type' => 'imap', 'folder' => "IN\nBOX", 'uidvalidity' => 1, 'uid' => 1], ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 0, 'uid' => 1], ['type' => 'pop3']] as $source) rejects(fn() => $service->import(1, $sales, $messages['plain'], $source), 'MAIL_SOURCE_INVALID', 'Invalid source identity');
check($db->fetchOne('SELECT mailmessageid FROM mailmessagesource WHERE sourcekey = ?', [Mail_Service_Import::sourceKey('', $imap)]) === (string)$first['id'], 'IMAP location recorded as message source');
$db->query('DELETE FROM mailmessagesource WHERE mailmessageid = ?', [$first['id']]);
$db->query('DELETE FROM mailmessage WHERE id = ?', [$first['id']]);
$stored = $service->import(1, $sales, $wide);
check($stored['status'] === 'partial' && count(json_decode($db->fetchOne('SELECT cc FROM mailmessage WHERE id = ?', [$stored['id']]), true)) === count($parsedWide['cc']), 'Maximal address list is stored intact');
unlink(BASE_PATH . '/' . $db->fetchOne('SELECT rawpath FROM mailmessage WHERE id = ?', [$stored['id']]));
$db->query('DELETE FROM mailmessage WHERE id = ?', [$stored['id']]);
$parallel = "Subject: parallel\r\nMessage-ID: <parallel@example.invalid>\r\n\r\n" . str_repeat("line\r\n", 2000);
$workers = [];
for ($i = 0; $i < 6; $i++) $workers[] = proc_open(['php', __DIR__ . '/worker.php', (string)$support], [1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 0 => ['pipe', 'r']], $pipes[$i], null, ['DEWAWI_MAIL_TEST' => $work]);
foreach ($workers as $i => $worker) { fwrite($pipes[$i][0], $parallel); fclose($pipes[$i][0]); }
$results = [];
foreach ($workers as $i => $worker) { $results[] = json_decode(stream_get_contents($pipes[$i][1]), true); $error = stream_get_contents($pipes[$i][2]); check(proc_close($worker) === 0, 'Parallel worker failed: ' . $error); }
check(count(array_unique(array_column($results, 'id'))) === 1 && count(array_filter(array_column($results, 'created'))) === 1, 'Concurrent imports create exactly one message');
check((int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE messageid = 'parallel@example.invalid'") === 1, 'Concurrent duplicate row');
check($outgoing() === $before, 'Existing outgoing email history, attachments and suppressions unchanged');

// --- Files without the images the text embeds (Mail_Service_Import::fileCount(), migration 1.2.2-1.3.0/001) ---
$logo = ['contenttype' => 'image/png', 'contentid' => 'logo@x'];
check(Mail_Service_Import::fileCount(1, [$logo], '<img src="cid:logo@x">') === 0 && Mail_Service_Import::fileCount(1, [$logo], "<img src='CID:logo@x' alt=x>") === 0
	&& Mail_Service_Import::fileCount(1, [$logo], '<img src="cid:logo@x2">') === 1 && Mail_Service_Import::fileCount(1, [$logo], null) === 1 && Mail_Service_Import::fileCount(1, [$logo], 'cid:logo') === 1
	&& Mail_Service_Import::fileCount(1, [['contenttype' => 'application/pdf', 'contentid' => 'logo@x']], '<a href="cid:logo@x">') === 1 && Mail_Service_Import::fileCount(1, [['contentid' => null] + $logo], '<img src="cid:">') === 1
	&& Mail_Service_Import::fileCount(3, [$logo], '<img src="cid:logo@x">') === 2, 'Only an image the HTML names by its Content-ID is no file; a part not found or not stored stays one');
$pdf = "--m1\r\nContent-Type: application/pdf; name=\"a.pdf\"\r\nContent-Disposition: attachment; filename=\"a.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . base64_encode("%PDF-1.4\n%%EOF\n") . "\r\n--m1--\r\n";
$embedded = [];
foreach (['logo' => "Subject: Nur Logo\r\nMessage-ID: <logo-only@example.invalid>\r\n" . $related('multipart/related; boundary="b2=_demo"; type="text/html"'),
	'both' => "Subject: Logo und PDF\r\nMessage-ID: <logo-pdf@example.invalid>\r\nContent-Type: multipart/mixed; boundary=\"m1\"\r\n\r\n--m1\r\n" . $related('multipart/related; boundary="b2=_demo"; type="text/html"') . $pdf,
	'unnamed' => "Subject: Bild ohne Verweis\r\nMessage-ID: <logo-unnamed@example.invalid>\r\n" . str_replace(base64_encode('<p>Testantwort</p><img src="cid:test-logo" alt="Logo">'), base64_encode('<p>Testantwort</p>'), $related('multipart/related; boundary="b2=_demo"; type="text/html"'))] as $name => $raw) {
	$raw = "From: Newsletter <news@example.invalid>\r\n" . $raw;
	$embedded[$name] = $service->import(1, $support, $raw)['id'];
}
$files = static fn() => $db->fetchPairs('SELECT id, CONCAT(attachmentcount, "/", COALESCE(filecount, "-")) FROM mailmessage WHERE id IN (' . implode(',', $embedded) . ') ORDER BY id');
check($files() === [$embedded['logo'] => '1/0', $embedded['both'] => '2/1', $embedded['unnamed'] => '1/1'], 'Import counts the files without the embedded logo: ' . json_encode($files()));
mailActor(1, 1);
$inbox = new Mail_Model_Inbox();
$withFiles = array_map('intval', array_column($inbox->messages($support, 1, Mail_Model_Inbox::filter(['attachments' => '1']))['rows'], 'id'));
$shown = $inbox->message($embedded['logo']);
check(!in_array($embedded['logo'], $withFiles, true) && in_array($embedded['both'], $withFiles, true) && in_array($embedded['unnamed'], $withFiles, true)
	&& $shown['files'] === 0 && count($shown['attachments']) === 1 && $shown['attachments'][0]['embedded'] && $inbox->message($embedded['both'])['files'] === 1, 'Filter, list and message page count only real files');
// Messages stored before the count: the worker fills it in after its cursor, from stored parts and text only, a range at a time.
$heartbeat = $db->fetchAll('SELECT * FROM mailworker');
(new Mail_Model_Worker($db))->beat();
$db->query('UPDATE mailmessage SET filecount = NULL');
$db->update('mailmessage', ['filecount' => 9], ['id = ?' => $embedded['unnamed']]);
$db->update('mailworker', ['filecursor' => null], ['id = ?' => 1]);
$sync = new Mail_Service_Sync($db);
$last = (int)$db->fetchOne('SELECT MAX(id) FROM mailmessage');
$steps = 0;
while ((int)$db->fetchOne('SELECT COALESCE(filecursor, 0) FROM mailworker WHERE id = 1') < $last && $steps < 100) { $sync->fileBackfill(2); $steps++; }
check($files() === [$embedded['logo'] => '1/0', $embedded['both'] => '2/1', $embedded['unnamed'] => '1/9'] && !$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE filecount IS NULL')
	&& $steps === (int)ceil($db->fetchOne('SELECT COUNT(*) FROM mailmessage') / 2), 'The worker counts every message once, two IDs per start, and keeps a count already set: ' . json_encode([$files(), $steps]));
check($sync->fileBackfill() === 0 && (int)$db->fetchOne('SELECT filecursor FROM mailworker WHERE id = 1') === $last && $files()[$embedded['both']] === '2/1', 'Once all are counted a start reads only new IDs and changes nothing');
foreach ($embedded as $id) {
	$path = $db->fetchOne('SELECT rawpath FROM mailmessage WHERE id = ?', [$id]);
	$db->query('DELETE FROM mailattachment WHERE mailmessageid = ?', [$id]);
	$db->query('DELETE FROM mailmessage WHERE id = ?', [$id]);
	if (!$db->fetchOne('SELECT 1 FROM mailmessage WHERE rawpath = ?', [$path])) unlink(BASE_PATH . '/' . $path);
}
// The worker's heartbeat as before: later checks read whether it ran.
$db->query('DELETE FROM mailworker');
foreach ($heartbeat as $row) $db->insert('mailworker', $row);

// --- Read authorization ---
mailActor(1, 1);
$inbox = new Mail_Model_Inbox();
check(array_column($inbox->mailboxes(), 'id') === [(string)$support, (string)$sales] && DEEC_Mail_Access::hasMailbox(), 'Member sees exactly assigned mailboxes');
$list = $inbox->messages($sales, 1);
check($list['total'] === 7 && (int)$list['rows'][0]['id'] === $ids['noid.eml'] && $list['rows'][1]['subject'] === 'Truncated multipart' && $list['rows'][1]['receivedutc'] === '2026-12-05 10:00:00', 'Newest received first; undated messages use the import time');
$detail = $inbox->message($ids['html.eml']);
check($detail['subject'] === 'Grüße aus Köln 😀' && str_contains($detail['bodyhtml'], '😀') && $detail['fromname'] === 'Jürgen Müller', 'utf8mb4 content survives the utf8 application connection');
$pdfId = (int)$db->fetchOne('SELECT id FROM mailattachment WHERE mailmessageid = ? AND ordering = 2', [$ids['attachments.eml']]);
$download = $inbox->attachment($pdfId);
check($download === ['filename' => 'Rechnung Ä.pdf', 'contenttype' => 'application/pdf', 'content' => "%PDF-1.4\n% synthetic invoice\n%%EOF\n", 'message' => (int)$ids['attachments.eml']], 'Verified attachment extraction');
$evilId = (int)$db->fetchOne('SELECT id FROM mailattachment WHERE mailmessageid = ? AND ordering = 3', [$ids['attachments.eml']]);
rejects(fn() => $inbox->attachment($evilId), '409', 'Unverifiable attachment is not delivered');
check($inbox->unverifiedAttachments($inbox->message($ids['attachments.eml'])) === [3, 5] && $inbox->unverifiedAttachments($inbox->message($ids['plain.eml'])) === [], 'Unverifiable attachments identified for the detail view');
$attachmentRaw = $work . '/' . $db->fetchOne('SELECT rawpath FROM mailmessage WHERE id = ?', [$ids['attachments.eml']]);
$saved = file_get_contents($attachmentRaw);
file_put_contents($attachmentRaw, str_replace('Invoice with', 'Invoice witH', $saved));
rejects(fn() => $inbox->attachment($pdfId), 'MAIL_ORIGINAL_UNAVAILABLE', 'Tampered original');
file_put_contents($attachmentRaw, $saved);
$db->query('UPDATE mailmessage SET rawpath = ? WHERE id = ?', ['files/mail/../../../etc/passwd', $ids['attachments.eml']]);
rejects(fn() => $inbox->attachment($pdfId), 'MAIL_ORIGINAL_UNAVAILABLE', 'Manipulated storage path');
$db->query('UPDATE mailmessage SET rawpath = ? WHERE id = ?', [Mail_Model_Database::rawPath(1, $sales, hash('sha256', $saved)), $ids['attachments.eml']]);
$childMessage = $service->import(2, $child, $messages['tenant-two'])['id'];
$hrMessage = $service->import(1, $hr, "From: hr@example.invalid\r\nSubject: Salary\r\n\r\nconfidential\r\n")['id'];
$foreignMessage = $service->import(3, $other, $messages['plain'])['id'];
$hrAttachment = $service->import(1, $hr, $messages['attachments'])['id'];
$hrAttachmentId = (int)$db->fetchOne('SELECT id FROM mailattachment WHERE mailmessageid = ? AND ordering = 2', [$hrAttachment]);
foreach ([$childMessage, $hrMessage, $foreignMessage, 999999] as $id) rejects(fn() => $inbox->message($id), '404', 'Member reads unassigned/foreign message ' . $id);
rejects(fn() => $inbox->attachment($hrAttachmentId), '404', 'Member downloads unassigned attachment');
rejects(fn() => $inbox->messages($hr, 1), '404', 'Member lists unassigned mailbox');
rejects(fn() => $inbox->messages($child, 1), '404', 'Member lists child tenant mailbox');
check($inbox->messages(null, 1)['total'] === 9, 'All-mailboxes view limited to memberships');
$scenarios = [
	'non-member in same tenant' => [2, 1, 0], 'tenant administrator without membership' => [4, 1, 1],
	'child tenant member' => [3, 2, 0], 'other tenant member' => [5, 3, 0],
];
// Mail is used in the account's own tenant only: a member switched to the child tenant reads nothing there, and an
// account moved to another home tenant keeps memberships of its former tenant without access when it switches back.
mailActor(1, 2);
rejects(fn() => new Mail_Model_Inbox(), '403', 'Member after switching to child tenant');
check(!DEEC_Mail_Access::hasMailbox(), 'No mail menu after switching to the child tenant');
$db->update('user', ['clientid' => 2], ['id = ?' => 1]);
mailActor(1, 1);
rejects(fn() => new Mail_Model_Inbox(), '403', 'Account moved to another tenant reads its former tenant\'s mailboxes');
rejects(fn() => new Mail_Service_Links(), '403', 'Account moved to another tenant links messages of its former tenant');
check(!DEEC_Mail_Access::hasMailbox() && $db->fetchOne('SELECT COUNT(*) FROM mailboxuser WHERE userid = 1 AND clientid = 1') > 0, 'Kept memberships of a moved account give no mail menu');
$db->update('user', ['clientid' => 1], ['id = ?' => 1]);
mailActor(1, 1);
check((new Mail_Model_Inbox())->message($ids['plain.eml'])['mailboxid'] == $sales, 'Back in its home tenant, the member reads again');
foreach ($scenarios as $label => [$user, $client, $admin]) {
	mailActor($user, $client, $admin);
	$reader = new Mail_Model_Inbox();
	foreach ([$ids['plain.eml'], $ids['html.eml']] as $id) rejects(fn() => $reader->message($id), '404', $label . ' reads tenant 1 sales message');
	rejects(fn() => $reader->messages($sales, 1), '404', $label . ' lists sales mailbox');
	rejects(fn() => $reader->attachment($pdfId), '404', $label . ' downloads sales attachment');
}
mailActor(4, 1, 1);
check(array_column((new Mail_Model_Inbox())->mailboxes(), 'id') === [(string)$hr] && (new Mail_Model_Inbox())->message($hrMessage)['subject'] === 'Salary', 'Administrator receives only explicitly assigned mailboxes');
mailActor(2, 1);
check(!DEEC_Mail_Access::hasMailbox() && (new Mail_Model_Inbox())->messages(null, 1)['total'] === 0, 'Non-member sees no messages');
mailActor(3, 2);
check((new Mail_Model_Inbox())->message($childMessage)['subject'] === 'Child tenant secret' && (new Mail_Model_Inbox())->messages(null, 1)['total'] === 1, 'Child tenant member reads only own tenant mailbox');
Zend_Registry::set('Client', ['id' => 1]);
rejects(fn() => new Mail_Model_Inbox(), '403', 'Inconsistent tenant context');
Zend_Auth::getInstance()->clearIdentity();
check(!DEEC_Mail_Access::hasMailbox(), 'Guest has no menu access');
rejects(fn() => new Mail_Model_Inbox(), '403', 'Guest model access');
mailActor(1, 1);
$db->query('UPDATE mailbox SET deleted = 1 WHERE id = ?', [$support]);
check(array_column((new Mail_Model_Inbox())->mailboxes(), 'id') === [(string)$sales], 'Deleted mailbox hidden');
$db->query('UPDATE mailbox SET deleted = 0 WHERE id = ?', [$support]);
$db->query('CREATE DATABASE mail_missing');
// An installation before migration 007: its accounts, without the mail tables.
$db->query('CREATE TABLE mail_missing.user AS SELECT * FROM mail_test.user WHERE id = 1');
Zend_Db_Table::setDefaultAdapter(Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $work . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'mail_missing', 'charset' => 'utf8']));
check(!DEEC_Mail_Access::hasMailbox(), 'Menu stays hidden before migration 007');
Zend_Db_Table::setDefaultAdapter($db);

// --- Generic routes and ACL defaults grant no access ---
$route = function (string $controller, string $action) {
	$request = new Zend_Controller_Request_Http();
	$request->setModuleName('mail')->setControllerName($controller)->setActionName($action);
	(new Application_Plugin_Acl())->setRequest($request)->setResponse($response = new Zend_Controller_Response_Http())->routeShutdown($request);
	return [$request->getModuleName() . '/' . $request->getControllerName(), $response->getHttpResponseCode()];
};
Zend_Registry::set('Client', ['id' => 1, 'parentid' => 0, 'modules' => []]);
check($route('index', 'message') === ['mail/index', 200] && $route('index', 'attachment') === ['mail/index', 200], 'Mail routes reach controller authorization');
foreach ([['index', 'delete'], ['index', 'edit'], ['index', 'view'], ['index', 'import'], ['message', 'index'], ['index', 'raw']] as [$controller, $action]) check($route($controller, $action) === ['default/error', 403], 'Unknown mail route denied: ' . $controller . '/' . $action);
check(!(new DEEC_Permission(Zend_Registry::get('User')))->hasDeletePermission((new Zend_Controller_Request_Simple('delete', 'index', 'mail'))), 'Generic delete endpoint denied');
check((new DEEC_Permission(Zend_Registry::get('User')))->getObjectContext($ids['plain.eml'], 'mail', 'index') === null, 'Generic object context denied');
check(preg_match('~^RewriteRule \^files/mail\(\?:/\|\$\) - \[F,NC\]$~m', file_get_contents($root . '/.htaccess')) === 1, 'Web server denies private mail storage');
$contactsAttachment = new Contacts_Model_DbTable_Emailattachment();
check(!$contactsAttachment->canReadStoredFile($db->fetchOne('SELECT rawpath FROM mailmessage WHERE id = ?', [$ids['plain.eml']])) && !$contactsAttachment->canReadStoredFile('cache/thumbs/' . $db->fetchOne('SELECT rawpath FROM mailmessage WHERE id = ?', [$ids['plain.eml']])), 'Stored-file route cannot serve originals');
check($outgoing() === $before, 'Outgoing history unchanged after all reads');

file_put_contents($work . '/fixture.json', json_encode(['sales' => $sales, 'support' => $support, 'hr' => $hr, 'child' => $child, 'ids' => $ids, 'hrMessage' => $hrMessage, 'childMessage' => $childMessage, 'hrAttachment' => $hrAttachmentId, 'pdf' => $pdfId, 'evil' => (int)$db->fetchOne('SELECT id FROM mailattachment WHERE mailmessageid = ? AND ordering = 3', [$ids['attachments.eml']])]));
echo "PASS: $checks mail parser, sanitizer, import, storage, authorization and tenant checks\n";
