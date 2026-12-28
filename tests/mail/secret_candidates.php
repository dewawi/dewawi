<?php

// ZS-11 candidate evaluation (Mail_Service_SecretCandidates, tools/mail-secret-candidates.php): which stored AI traces show
// a transfer (confirmed, sent, possible, none) and which part held credentials by today's rule (hint, the suggestion's
// message, conversation, attachment, company knowledge, notes, earlier versions; own text or only the full text); tenants
// apart, also parent and child; a fault in one part counted without its text; the tool only with a reading account (no
// role, proxy, column or write privilege), a new private report, an authorized operator; no value, excerpt, subject,
// address, file name or title in any output; the database unchanged; 10,000 traces and 4-MiB texts in bounded time.
// Synthetic data only; nothing reaches a network or an AI.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }

$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$root = dirname(__DIR__, 2);
// Tenants of their own, so the traces of earlier suites never count: 71 and its child 72. 3300 administrates tenant 71,
// 3301 edits "Kandidaten", 3302 is no member, 3303 reads only (no administrator); 3310 administrates tenant 72.
[$tenant, $childTenant] = [71, 72];
check(!$db->fetchOne('SELECT COUNT(*) FROM client WHERE id IN (?, ?)', [$tenant, $childTenant]), 'Tenants 71 and 72 are the suite\'s own: none exists before');
foreach ([$tenant => 0, $childTenant => $tenant] as $client => $parent) $db->insert('client', ['id' => $client, 'parentid' => $parent, 'company' => 'Kandidaten ' . $client, 'activated' => 1]);
check($db->fetchPairs('SELECT id, parentid FROM client WHERE id IN (?, ?) AND deleted = 0 ORDER BY id', [$tenant, $childTenant]) == [$tenant => 0, $childTenant => $tenant], 'A main tenant and its child');
foreach ([3300 => [$tenant, 1], 3301 => [$tenant, 0], 3302 => [$tenant, 0], 3303 => [$tenant, 0], 3310 => [$childTenant, 1]] as $id => [$client, $admin]) {
	$db->insert('user', ['id' => $id, 'name' => 'Kandidat ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
}
$mailbox = static function (int $client, string $name, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => $client, 'name' => $name, 'address' => strtolower($name) . '@cand.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now]);
	$id = (int)$db->lastInsertId();
	foreach ($members as $user) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $id, 'userid' => $user, 'canwork' => 1, 'created' => $now]);
	return $id;
};
$box = $mailbox($tenant, 'Kandidaten', [3301]);
$other = $mailbox($tenant, 'Andere', [3301]);
$child = $mailbox($childTenant, 'Tochter', [3310]);
$counter = 0;
$message = static function (int $mailbox, string $subject, string $body, array $headers = [], ?int $client = null, bool $attachment = false) use ($db, &$counter, $tenant): int {
	$counter++;
	$head = "From: Kunde Sued <einkauf@kunde.test>\r\nTo: <kandidaten@cand.test>\r\nSubject: $subject\r\nMessage-ID: <cand-$counter@kunde.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 7200 + $counter)
		. "\r\n" . implode('', array_map(static fn(string $header) => "$header\r\n", $headers));
	$raw = $head . ($attachment ? "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b$counter\"\r\n\r\n--b$counter\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n--b$counter\r\n"
		. "Content-Type: application/pdf; name=\"zugang-LEAK.pdf\"\r\nContent-Disposition: attachment; filename=\"zugang-LEAK.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . base64_encode('%PDF-1.4 ' . $counter) . "\r\n--b$counter--\r\n"
		: "Content-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n");
	return (new Mail_Service_Import($db))->import($client ?? $tenant, $mailbox, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 9100 + $counter, 'arrival' => true, 'seen' => false])['id'];
};
$sha = static fn(int $id) => (string)$db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$id]);
$mid = static fn(int $id) => (string)$db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$id]);
$hint = static function (int $id, array $values) use ($db, $sha, $now): int {
	$row = $db->fetchRow('SELECT clientid, mailboxid FROM mailmessage WHERE id = ?', [$id]);
	$db->insert('mailai', $values + ['clientid' => (int)$row['clientid'], 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => $id, 'rawsha256' => $sha($id), 'origin' => 'manual', 'state' => 'done', 'created' => $now, 'requested' => $now]);
	return (int)$db->lastInsertId();
};
$done = ['model' => Mail_Service_Ai::MODEL, 'version' => Mail_Service_Ai::VERSION, 'checked' => $now, 'started' => $now, 'finished' => $now, 'category' => 'Sonstiges', 'priority' => 'normal', 'reply' => 'nein'];
$suggest = static function (int $id, int $user, array $values) use ($db, $sha, $now): int {
	$row = $db->fetchRow('SELECT clientid, mailboxid FROM mailmessage WHERE id = ?', [$id]);
	$db->insert('mailsuggest', $values + ['clientid' => (int)$row['clientid'], 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => $id, 'userid' => $user, 'rawsha256' => $sha($id), 'tone' => 'standard', 'state' => 'done', 'requested' => $now]);
	return (int)$db->lastInsertId();
};
$key = static fn(string $kind, int $id, int $revision) => "$kind:$id:$revision:" . hash('sha256', "synthetic $kind $id");

// Values, subjects, names and titles that must never reach any output.
$secrets = ['482913', 'Wint3rS0nne', 'Ha9pTe5t', '551177', 'Sommer2026xy', '73915', 'Pdf9Secret', 'anlage.user', 'Kn0wledge77', '662211', 'Intern44Pw', 'Tochter2026pw', '908172'];
$private = ['LEAK', 'Kunde Sued', 'einkauf@', 'kandidaten@cand.test', 'zugang-LEAK.pdf', 'Wartungshandbuch'];

// --- Hints (mailai) ------------------------------------------------------------------------------------------------------
$h = [];
$h['confirmed'] = $message($box, 'Anmeldung LEAK-1', "Guten Tag,\nIhr Bestätigungscode lautet 482913.\nGruß");
$hint($h['confirmed'], $done);
$h['server'] = $message($box, 'Portal LEAK-2', "Hallo,\nIhr Passwort ist Wint3rS0nne!\nViele Grüße");
$hint($h['server'], ['origin' => 'bulk', 'state' => 'failed', 'error' => 'server', 'started' => $now, 'finished' => $now]);
$h['network'] = $message($box, 'Zugang LEAK-3', "Ihr Kennwort lautet Ha9pTe5t.");
$hint($h['network'], ['origin' => 'select', 'state' => 'waiting', 'error' => 'network', 'started' => $now]);
$h['dropped'] = $message($box, 'Abgebrochen LEAK-4', "Ihr Code lautet 482913.");
$hint($h['dropped'], ['state' => 'discarded', 'error' => 'rights', 'started' => $now, 'finished' => $now]);
$h['never'] = $message($box, 'Nie gestartet LEAK-5', "Ihr Code lautet 482913.");
$hint($h['never'], ['state' => 'discarded', 'error' => 'rights', 'finished' => $now]);
// (a) A message checked again after an earlier result: now withheld for credentials, the earlier result shows the transfer.
$h['recheck'] = $message($box, 'Erneut LEAK-6', "Ihr Code lautet 482913.");
$hint($h['recheck'], ['state' => 'manual', 'error' => 'credentials'] + $done);
$h['manual'] = $message($box, 'Nur manuell LEAK-7', "Ihr Code lautet 482913.");
$hint($h['manual'], ['state' => 'manual', 'error' => 'credentials', 'started' => $now, 'finished' => $now]);
// A started hint that ended withheld or aborted may follow a call of the same request (a retry after a fault): possible.
$h['aborted'] = $message($box, 'Abbruch LEAK-8', "Ihr Code lautet 482913.");
$hint($h['aborted'], ['state' => 'failed', 'error' => 'aborted', 'started' => $now, 'finished' => $now]);
// Only in the quoted history, which today's own text leaves out: reported as full.
$h['quoted'] = $message($box, 'AW: Danke LEAK-9', "Danke, erledigt.\n\nAm 01.12.2026 schrieb Portal:\n> Ihr Code lautet 551177");
$hint($h['quoted'], ['origin' => 'auto'] + $done);
$h['clean'] = $message($box, 'Angebot LEAK-10', 'Bitte um ein Angebot für 3 Pumpen, Bestellung 482913.');
$hint($h['clean'], $done);
$h['changed'] = $message($box, 'Geändert LEAK-11', "Ihr Code lautet 482913.");
$hint($h['changed'], ['rawsha256' => str_repeat('a', 64)] + $done);
$h['otherbox'] = $message($other, 'Anderes Postfach LEAK-12', "Ihr Kennwort: Intern44Pw");
$hint($h['otherbox'], $done);
// (h) The child tenant, which shares contacts and items with its parent, and a hint there.
$h['child'] = $message($child, 'Tochter LEAK-13', "Ihr Passwort lautet Tochter2026pw", [], $childTenant);
$hint($h['child'], $done);

// --- Reply suggestions (mailsuggest) -------------------------------------------------------------------------------------
$s = [];
$s['earlier'] = $message($box, 'Zugang LEAK-20', "Guten Tag,\nIhr neues Passwort lautet Sommer2026xy\nGruß");
$s['ask'] = $message($box, 'AW: Zugang LEAK-21', 'Können Sie mir die Lieferzeit für 3 Pumpen nennen?', ['In-Reply-To: <' . $mid($s['earlier']) . '>', 'References: <' . $mid($s['earlier']) . '>']);
$s['pdf'] = $message($box, 'Unterlagen LEAK-22', 'Anbei die Zugangsdaten.', ['In-Reply-To: <' . $mid($s['earlier']) . '>'], null, true);
$attachment = $db->fetchRow('SELECT id, sha256 FROM mailattachment WHERE mailmessageid = ?', [$s['pdf']]);
$db->insert('mailattachmenttext', ['clientid' => $tenant, 'mailattachmentid' => (int)$attachment['id'], 'sha256' => $attachment['sha256'], 'status' => 'ok', 'pages' => 1,
	'text' => "Zugangsdaten\nBenutzername: anlage.user\nKennwort: Pdf9Secret", 'checked' => $now, 'checkedby' => 3301]);
$check = (int)$db->lastInsertId();
$db->insert('librarydocument', ['clientid' => $tenant, 'title' => 'Wartungshandbuch LEAK-T', 'created' => $now, 'createdby' => 3300]);
$document = (int)$db->lastInsertId();
$db->insert('librarycontent', ['clientid' => $tenant, 'sha256' => str_repeat('b', 64), 'size' => 10, 'contenttype' => 'application/pdf', 'created' => $now]);
$db->insert('libraryversion', ['clientid' => $tenant, 'knowledgeid' => $document, 'filename' => 'handbuch-LEAK.pdf', 'contenttype' => 'application/pdf', 'size' => 10, 'sha256' => str_repeat('b', 64), 'status' => 'ok',
	'revision' => 1, 'created' => $now, 'createdby' => 3300, 'modified' => $now, 'modifiedby' => 3300]);
$version = (int)$db->lastInsertId();
$db->insert('librarypassage', ['clientid' => $tenant, 'fileid' => $version, 'page' => 1, 'text' => "Wartungszugang für Pumpe P-100\nPasswort: Kn0wledge77"]);
$passage = (int)$db->lastInsertId();
$db->insert('librarypassage', ['clientid' => $tenant, 'fileid' => $version, 'page' => 2, 'text' => "Servicezugang\nKennwort: Kn0wledge77"]);
$unsent = (int)$db->lastInsertId();
$sources = [['key' => $key('attachment', $check, 0), 'kind' => 'attachment', 'id' => $check, 'send' => true], ['key' => $key('knowledge', $passage, 1), 'kind' => 'knowledge', 'id' => $passage, 'send' => true],
	['key' => $key('knowledge', $unsent, 1), 'kind' => 'knowledge', 'id' => $unsent, 'send' => false], ['key' => 'attachment:../../x:0:' . str_repeat('c', 64), 'kind' => 'attachment', 'send' => true]];
$suggest($s['ask'], 3301, ['model' => Mail_Service_Ai::MODEL, 'started' => $now, 'finished' => $now, 'text' => 'Guten Tag, die Lieferzeit nennen wir Ihnen morgen.', 'instruction' => 'Bitte die PIN 73915 nennen',
	'sources' => json_encode($sources)]);
// (b) Requested again: the earlier version (an earlier transfer) holds a code, the new request has not run.
$s['again'] = $message($box, 'Nachfrage LEAK-23', 'Gibt es Neuigkeiten zu meiner Bestellung?');
$suggest($s['again'], 3301, ['state' => 'queued', 'previous' => json_encode(['text' => 'Ihr Code lautet 662211', 'draft' => null, 'drafttext' => null])]);
// A revision that failed after its call sent the current text back; a requester without access today keeps the message.
$s['revised'] = $message($box, 'Überarbeitung LEAK-24', 'Bitte um Rückruf.');
$suggest($s['revised'], 3301, ['state' => 'failed', 'error' => 'refused', 'started' => $now, 'finished' => $now, 'text' => "Ihr Kennwort lautet Sommer2026xy, bitte ändern."]);
$s['noaccess'] = $message($box, 'Ohne Zugriff LEAK-25', "Ihr Code lautet 908172.");
$suggest($s['noaccess'], 3302, ['state' => 'failed', 'error' => 'internal', 'started' => $now, 'finished' => $now]);
$s['notsent'] = $message($box, 'Nicht gesendet LEAK-26', "Ihr Code lautet 908172.");
$suggest($s['notsent'], 3301, ['state' => 'failed', 'error' => 'invalid', 'detail' => 'secret', 'finished' => $now]);

// --- Evidence of every state (c, d) -------------------------------------------------------------------------------------
$evidence = static fn(array $values, string $table) => Mail_Service_SecretCandidates::evidence($values + ['model' => null, 'version' => null, 'checked' => null, 'previous' => null, 'started' => '2026-12-01 10:00:00', 'state' => 'failed', 'error' => null], $table);
foreach (['invalid', 'refused', 'request', 'auth', 'ratelimit', 'server'] as $error) check($evidence(['error' => $error], 'mailai') === 'sent' && $evidence(['error' => $error], 'mailsuggest') === 'sent', "Sent: $error");
foreach (['timeout', 'network', 'tls', 'internal', 'unclear', 'interrupted', 'aborted', 'expired', 'credentials', null] as $error) check($evidence(['error' => $error], 'mailai') === 'possible' && $evidence(['error' => $error], 'mailsuggest') === 'possible', "Possible: $error");
check($evidence(['state' => 'discarded', 'error' => 'rights'], 'mailai') === 'possible' && $evidence(['state' => 'running'], 'mailai') === 'possible' && $evidence(['state' => 'discarded', 'error' => 'basis'], 'mailsuggest') === 'possible',
	'Dropped or running after the start: possible (d)');
check($evidence(['state' => 'manual', 'error' => 'credentials'], 'mailai') === 'possible' && $evidence(['state' => 'expired', 'error' => 'expired'], 'mailai') === 'possible'
	&& $evidence(['started' => null, 'error' => 'server'], 'mailai') === null && $evidence(['started' => null, 'state' => 'manual', 'error' => 'credentials'], 'mailai') === null
	&& $evidence(['started' => null, 'error' => 'invalid'], 'mailsuggest') === null, 'Withheld or expired after the start: possible; never started: none');
check($evidence(['model' => 'm', 'started' => null], 'mailai') === 'confirmed' && $evidence(['checked' => '2026-12-01 10:00:00', 'started' => null], 'mailai') === 'confirmed'
	&& $evidence(['previous' => '{}', 'started' => null, 'state' => 'queued'], 'mailsuggest') === 'confirmed', 'A result or an earlier version: confirmed');

// --- The evaluation of the tenant ------------------------------------------------------------------------------------------
$evaluate = static function (int $client, ?int $mailboxId = null, int $limit = 1000) use ($db): array {
	$candidates = new Mail_Service_SecretCandidates($db, $client);
	$entries = [];
	foreach (['hints', 'suggestions'] as $kind) for ($after = 0; ; ) {
		$page = $candidates->$kind($after, $limit, $mailboxId);
		$entries = array_merge($entries, $page['entries']);
		if ($page['complete']) break;
		$after = $page['next'];
	}
	return ['entries' => $entries, 'summary' => $candidates->summary()];
};
$found = static function (array $entries): array {
	$keyed = [];
	foreach ($entries as $entry) $keyed[$entry['path'] . ':' . $entry['message']][] = $entry;
	return $keyed;
};
$one = $evaluate($tenant);
$by = $found($one['entries']);
$is = static fn(string $path, int $id, array $expect) => count($by["$path:$id"] ?? []) === 1 && array_intersect_key($by["$path:$id"][0], $expect) == $expect;
check($is('hint:manual', $h['confirmed'], ['scope' => 'own', 'evidence' => 'confirmed', 'content' => 'same', 'kind' => 'code', 'mailbox' => $box, 'mailboxname' => 'Kandidaten', 'senderdomain' => 'kunde.test'])
	&& $is('hint:bulk', $h['server'], ['evidence' => 'sent', 'kind' => 'password']) && $is('hint:select', $h['network'], ['evidence' => 'possible']) && $is('hint:manual', $h['dropped'], ['evidence' => 'possible'])
	&& $is('hint:manual', $h['recheck'], ['evidence' => 'confirmed', 'scope' => 'own']) && $is('hint:auto', $h['quoted'], ['scope' => 'full', 'evidence' => 'confirmed'])
	&& $is('hint:manual', $h['changed'], ['content' => 'changed']) && $is('hint:manual', $h['otherbox'], ['mailbox' => $other])
	&& $is('hint:manual', $h['manual'], ['evidence' => 'possible', 'scope' => 'own']) && $is('hint:manual', $h['aborted'], ['evidence' => 'possible']),
	'Hints: confirmed, sent, possible (also withheld or aborted after the start), re-checked (a), only in the quoted text (full), changed since: ' . json_encode(array_keys($by)));
check(!array_intersect_key($by, array_flip(array_map(static fn(int $id) => "hint:manual:$id", [$h['never'], $h['clean']]))) && !isset($by['hint:manual:' . $h['child']]),
	'No entry: never started, a business number, the child tenant (h)');
check($is('suggest:conversation', $s['earlier'], ['scope' => 'own', 'evidence' => 'confirmed', 'content' => 'rebuilt', 'suggestion' => $s['ask'], 'user' => 3301])
	&& $is('suggest:attachment', $s['ask'], ['source' => 'attachment:' . $check, 'content' => 'same']) && $is('suggest:knowledge', $s['ask'], ['source' => "knowledge:$version:1", 'content' => 'same'])
	&& $is('suggest:notes', $s['ask'], ['evidence' => 'confirmed']) && !isset($by['suggest:message:' . $s['ask']]) && count(array_filter($one['entries'], static fn(array $e) => $e['path'] === 'suggest:knowledge')) === 1,
	'Suggestion: the earlier message of its conversation, the attachment and the knowledge passed along, the note; not the passage kept back: ' . json_encode(array_keys($by)));
check($is('suggest:previous', $s['again'], ['evidence' => 'confirmed']) && $is('suggest:previous', $s['revised'], ['evidence' => 'sent']) && $is('suggest:message', $s['noaccess'], ['evidence' => 'possible'])
	&& !isset($by['suggest:message:' . $s['notsent']]) && !isset($by['suggest:message:' . $s['again']]),
	'Requested again (b): the earlier version; a revision sent back; without access today the message alone; withheld before the call: none');
$summary = $one['summary'];
check(($summary['skipped']['source'] ?? 0) === 1 && ($summary['skipped']['access'] ?? 0) === 1 && $summary['hits'] === count($one['entries']) && $summary['changed'] === 1
	&& $summary['paths']['suggest:knowledge']['checked'] === 1 && $summary['evidence']['confirmed'] >= 5, 'Summary: a malformed key and a lost access counted, hits and paths: ' . json_encode($summary));
check(array_keys($found($evaluate($tenant, $other)['entries'])) === ['hint:manual:' . $h['otherbox']], 'One mailbox only');
$paged = $evaluate($tenant, null, 2);
check(count($paged['entries']) === count($one['entries']), 'Pages of two give the same entries');
// (h) The child tenant sees only its own hint, the parent's none.
check(array_keys($found($evaluate($childTenant)['entries'])) === ['hint:manual:' . $h['child']], 'The child tenant alone (h)');

// (e) A fault in one part, its message holding a synthetic value: counted, nothing of it in the result.
final class CandidateFaultAdapter extends Zend_Db_Adapter_Pdo_Mysql
{
	public function fetchRow($sql, $bind = [], $fetchMode = null)
	{
		if (str_contains((string)$sql, 'librarypassage')) throw new UnexpectedValueException('Passwort: Kn0wledge77 in Wartungshandbuch LEAK-T');
		return parent::fetchRow($sql, $bind, $fetchMode);
	}
}
$faulty = new CandidateFaultAdapter(['host' => 'localhost', 'unix_socket' => getenv('DEWAWI_MAIL_TEST') . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'mail_test', 'charset' => 'utf8']);
$fault = new Mail_Service_SecretCandidates($faulty, $tenant);
$fault->suggestions(0, 1000);
$faultOut = json_encode([$fault->suggestions(0, 1000), $fault->summary()]);
check(($fault->summary()['skipped']['error'] ?? 0) >= 1 && !str_contains($faultOut, 'Kn0wledge77') && !str_contains($faultOut, 'LEAK'), 'A fault in a part: counted as error, its text nowhere (e)');
$faulty->closeConnection();
$leaks = static function (string $output) use ($secrets, $private): array {
	return array_values(array_filter(array_merge($secrets, $private), static fn(string $value) => str_contains($output, $value)));
};
check($leaks(json_encode($one, JSON_UNESCAPED_UNICODE)) === [], 'No value, subject, name, address, file name or title in the result: ' . json_encode($leaks(json_encode($one, JSON_UNESCAPED_UNICODE))));

// --- The tool: reading account, operator, private report ---------------------------------------------------------------
$work = getenv('DEWAWI_MAIL_TEST');
$socket = $work . '/mysql.sock';
$reports = '/tmp/dewawi-mail-candidates-' . bin2hex(random_bytes(6));
mkdir($reports, 0700);
$accounts = ['cand_reader' => ['GRANT SELECT, SHOW VIEW ON mail_test.* TO cand_reader@localhost'], 'cand_column' => ['GRANT SELECT ON mail_test.* TO cand_column@localhost', 'GRANT INSERT (name) ON mail_test.mailbox TO cand_column@localhost'],
	'cand_writer' => ['GRANT SELECT, UPDATE ON mail_test.* TO cand_writer@localhost'], 'cand_role' => ['GRANT SELECT ON mail_test.* TO cand_role@localhost', 'GRANT cand_reading TO cand_role@localhost', 'SET DEFAULT ROLE cand_reading FOR cand_role@localhost'],
	'cand_grant' => ['GRANT SELECT ON mail_test.* TO cand_grant@localhost WITH GRANT OPTION'], 'cand_proxy' => ['GRANT SELECT ON mail_test.* TO cand_proxy@localhost', 'GRANT PROXY ON cand_reader@localhost TO cand_proxy@localhost']];
$db->query('CREATE ROLE cand_reading');
$db->query('GRANT SELECT ON mail_test.* TO cand_reading');
foreach ($accounts as $account => $grants) {
	$db->query("CREATE USER $account@localhost IDENTIFIED BY 'fixture-only'");
	foreach ($grants as $grant) $db->query($grant);
	file_put_contents("$reports/$account.ini", "[production]\nresources.db.params.host = 'localhost'\nresources.db.params.username = '$account'\nresources.db.params.password = 'fixture-only'\nresources.db.params.dbname = 'mail_test'\n");
	chmod("$reports/$account.ini", 0600);
}
$tables = static fn() => $db->fetchPairs('CHECKSUM TABLE mailmessage, mailai, mailsuggest, mailattachmenttext, librarypassage, mailbox, mailboxuser, user, mailaiusage');
$before = $tables();
$run = static function (array $arguments) use ($root, $socket, $work): array {
	$process = proc_open([PHP_BINARY, '-d', 'error_reporting=8191', '-d', 'pdo_mysql.default_socket=' . $socket, $root . '/tools/mail-secret-candidates.php', ...array_map(static fn($k, $v) => "--$k=$v", array_keys($arguments), $arguments)],
		[1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
	fclose($pipes[1]); fclose($pipes[2]);
	return ['code' => proc_close($process), 'out' => $out, 'err' => $err];
};
$args = static fn(string $account, string $report, array $more = []) => $more + ['config' => "$reports/$account.ini", 'base' => realpath($work), 'client' => $tenant, 'operator-user' => 3300, 'report' => "$reports/$report"];
$ok = $run($args('cand_reader', 'one.jsonl'));
$lines = is_file("$reports/one.jsonl") ? array_map(static fn(string $line) => json_decode($line, true), file("$reports/one.jsonl", FILE_IGNORE_NEW_LINES)) : [];
$last = array_pop($lines);
$stdout = json_decode($ok['out'], true);
check($ok['code'] === 0 && $ok['err'] === '' && ($last['kind'] ?? '') === 'summary' && $found($lines) == $found($one['entries']) && $stdout['hits'] === count($one['entries']) && $stdout['rule'] === Mail_Service_SecretCandidates::RULE
	&& $stdout['operator'] === 3300 && !isset($stdout['entries']) && (fileperms("$reports/one.jsonl") & 0777) === 0600, 'The tool writes the same entries into a new 0600 report, counts only on stdout: ' . json_encode([$ok, count($lines)]));
check($leaks($ok['out'] . $ok['err'] . file_get_contents("$reports/one.jsonl")) === [], 'No value, subject, name, address, file name or title in the report or on stdout or stderr');
check(array_keys($found(array_slice(array_map(static fn(string $line) => json_decode($line, true), file($run($args('cand_reader', 'child.jsonl', ['client' => $childTenant, 'operator-user' => 3310]))['code'] === 0 ? "$reports/child.jsonl" : '/dev/null', FILE_IGNORE_NEW_LINES)), 0, -1)))
	=== ['hint:manual:' . $h['child']], 'The tool for the child tenant by its administrator: its own hint only (h)');
$refused = [];
foreach (['cand_column', 'cand_writer', 'cand_role', 'cand_grant', 'cand_proxy'] as $account) $refused[$account] = $run($args($account, "$account.jsonl"));
check(array_map(static fn(array $result) => [$result['code'], trim($result['err'])], $refused) === array_fill_keys(array_keys($refused), [2, 'Mail secret candidates stopped: grants. No report was written.'])
	&& !glob("$reports/cand_*.jsonl"), 'Refused (f): a column privilege, a write privilege, a role, the grant option, a proxy: ' . json_encode($refused));
symlink($reports, "$reports-link");
$denied = ['exists' => $run($args('cand_reader', 'one.jsonl')), 'symlink' => $run(['report' => "$reports-link/link.jsonl"] + $args('cand_reader', 'x')), 'reader' => $run(['operator-user' => 3303] + $args('cand_reader', 'r.jsonl')),
	'foreign' => $run(['operator-user' => 3310] + $args('cand_reader', 'f.jsonl')), 'mailbox' => $run(['mailbox' => $child] + $args('cand_reader', 'm.jsonl')), 'since' => $run(['since' => '2026-13-01 00:00:00'] + $args('cand_reader', 's.jsonl')),
	'inside' => $run(['report' => realpath($work) . '/inside.jsonl'] + $args('cand_reader', 'x'))];
unlink("$reports-link");
$codes = array_map(static fn(array $result) => $result['code'] . ' ' . (preg_match('/stopped: ([a-z_]+)\./', $result['err'], $m) ? $m[1] : $result['err']), $denied);
check($codes === ['exists' => '2 report_exists', 'symlink' => '2 paths', 'reader' => '2 operator_tenant_or_base', 'foreign' => '2 operator_tenant_or_base', 'mailbox' => '2 mailbox', 'since' => '2 arguments', 'inside' => '2 operator_tenant_or_base']
	&& !is_file(realpath($work) . '/inside.jsonl') && count(file("$reports/one.jsonl")) === count($lines) + 1, 'Refused (g): an existing report, a symlink in its path, no administrator, the administrator of the child tenant for the parent, a foreign mailbox, a bad time, a report inside the installation: ' . json_encode($codes));
check($tables() == $before, 'The database is unchanged by every run');

// --- Size: 10,000 traces and three texts of 4 MiB in bounded time -------------------------------------------------------
$bulk = $mailbox($tenant, 'Masse', []);
$template = $db->fetchRow('SELECT * FROM mailmessage WHERE id = ?', [$h['clean']]);
$db->query("INSERT INTO mailmessage (clientid, mailboxid, sourcekey, source, receivedutc, parsestatus, rawpath, rawsize, rawsha256, created, folder, uidvalidity, uid, subject, bodytext, fromaddress)
	SELECT ?, ?, SHA2(CONCAT('bulk', seq), 256), 'imap', ?, 'ok', CONCAT('x/', seq), 10, SHA2(CONCAT('raw', seq), 256), ?, 'INBOX', 1, seq, CONCAT('Kurz ', seq), CONCAT('Bitte um Rückruf zu Auftrag ', seq), 'masse@kunde.test' FROM seq_1_to_10000",
	[$tenant, $bulk, $now, $now]);
$huge = str_repeat("Zeile mit Text über Pumpen und Verdampfer ohne Zugangsdaten.\n", 70000);
$db->query("UPDATE mailmessage SET bodytext = CONCAT(?, 'Ihr Code lautet 482913') WHERE mailboxid = ? AND uid IN (1, 2, 3)", [$huge, $bulk]);
$db->query("INSERT INTO mailai (clientid, mailboxid, mailmessageid, rawsha256, origin, state, model, version, checked, created, requested) SELECT ?, mailboxid, id, rawsha256, 'auto', 'done', 'm', 1, ?, ?, ? FROM mailmessage WHERE mailboxid = ?",
	[$tenant, $now, $now, $now, $bulk]);
$memory = memory_get_usage();
$start = microtime(true);
$large = new Mail_Service_SecretCandidates($db, $tenant);
$hits = 0;
for ($after = 0; ; ) { $page = $large->hints($after, 1000, $bulk); $hits += count($page['entries']); if ($page['complete']) break; $after = $page['next']; }
$seconds = microtime(true) - $start;
check($large->summary()['traces'] === 10000 && $hits === 3 && $seconds < 120 && memory_get_usage() - $memory < 32 * 1048576, sprintf('10,000 traces with three of 4 MiB: %d hits in %.1f s, %.1f MiB more', $hits, $seconds, (memory_get_usage() - $memory) / 1048576));

// Clean up the accounts, reports, AI rows and mass messages of this suite (later suites count AI rows); its imported
// messages stay as fixtures.
$boxes = [$box, $other, $child, $bulk];
foreach (['mailsuggest', 'mailai'] as $table) $db->delete($table, ['mailboxid IN (?)' => $boxes]);
$db->delete('mailmessage', ['mailboxid = ?' => $bulk]);
$db->delete('mailbox', ['id = ?' => $bulk]);
foreach (array_keys($accounts) as $account) $db->query("DROP USER $account@localhost");
$db->query('DROP ROLE cand_reading');
array_map('unlink', glob("$reports/*"));
rmdir($reports);
echo "PASS: $checks candidate evaluation checks\n";
