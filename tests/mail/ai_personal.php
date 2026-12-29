<?php

// AI hints in personal mailboxes: off until the owner releases them (Mail_Service_Ai::released()), the owner alone sets
// the mode, requests and starts or stops checks and sees hints, filters and progress; administrators, members of somebody
// else's mailbox, other tenants and a tenant switch get nothing. Real new arrivals of the INBOX only (also over IMAP), no
// work state, the shared counters of the tenant, and every way a release ends (off, removal, account change, deactivation,
// deletion, move) without any check reviving, also with an immediate new release, a late answer or a parallel import or
// request. The model is an in-process stand-in that records what it would have received; nothing reaches a network.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/imap_helpers.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e instanceof DomainException ? $e->getMessage() : $e->getMessage() . '/' . $e->getCode(); } }

const RESULT = ['category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => 'ja', 'reply_kind' => ['schriftlich'], 'summary' => 'Anfrage nach Preis und Lieferzeit.', 'next_step' => 'Angebot erstellen', 'deadline' => ''];
final class FakeProvider implements DEEC_Ai_Provider
{
	public array $sent = [];
	public array $answers = [];
	public ?Closure $during = null;
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$this->sent[] = json_decode(substr($content, strpos($content, "\n") + 1), true)['subject'];
		if ($this->during) ($this->during)(count($this->sent));
		return array_shift($this->answers) ?? ['status' => 'ok', 'data' => RESULT, 'usage' => ['input' => 100, 'output' => 20]];
	}
	public function model(): string { return Mail_Service_Ai::MODEL; }
}

$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$ini = BASE_PATH . '/configs/mail.ini';
$original = file_get_contents($ini);
$settings = static function (string $ai) use ($ini, $original): void { file_put_contents($ini, preg_replace('/^\[ai\].*\z/ms', '', $original) . $ai); Mail_Service_Ai::reset(); };
$settings("[ai]\ncalls_per_run = 20\n");
$grant = static function (int $client, int $daily = 50, bool $enabled = true) use ($db): void {
	$sealed = DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context($client), 'test-personal-' . bin2hex(random_bytes(12)));
	$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)'
		. ' ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), dailylimit = VALUES(dailylimit), credential = COALESCE(credential, VALUES(credential)), modified = UTC_TIMESTAMP()', [$client, $enabled ? 1 : 0, $daily, $sealed]);
	Mail_Service_Ai::reset();
};
foreach (['mailai', 'mailaibulk', 'mailaiusage'] as $table) $db->query("DELETE FROM $table");
$grant(1);
$grant(2);

// 1801 owns two personal mailboxes (one over IMAP), 1802 owns one, 1803 administrates tenant 1, 1804 reads and 1805 edits
// a shared mailbox, 1806 belongs to tenant 2 (a child of tenant 1).
foreach ([1801 => [1, 0], 1802 => [1, 0], 1803 => [1, 1], 1804 => [1, 0], 1805 => [1, 0], 1806 => [2, 0]] as $id => [$client, $admin]) {
	$db->insert('user', ['id' => $id, 'name' => 'Personal AI ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
}
foreach ([1801, 1802] as $user) $db->insert('permission', ['userid' => $user, 'clientid' => 1, 'mail' => json_encode(['mailbox' => ['view', 'add', 'edit']])]);
$box = static function (string $name, string $type, ?int $owner, array $members = [], ?string $host = 'mail.test') use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => strtolower(str_replace(' ', '-', $name)) . '@personal.test', 'type' => $type, 'owneruserid' => $owner, 'imaphost' => $host,
		'imapport' => $host ? 993 : null, 'imapsecurity' => $host ? 'tls' : null, 'imapuser' => $host ? 'x' : null, 'sendmode' => $host ? null : 'own', 'created' => $now]);
	$id = (int)$db->lastInsertId();
	foreach (($owner ? [$owner => 0] : []) + $members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $id, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	return $id;
};
$own = $box('Eigenes Postfach', 'personal', 1801);
$bulkBox = $box('Eigener Bestand', 'personal', 1801);
$other = $box('Postfach Zwei', 'personal', 1802);
$sender = $box('Absender Eins', 'personal', 1801, [], null);
$team = $box('Team Persoenlich', 'shared', null, [1804 => 0, 1805 => 1]);
$counter = 0;
$import = static function (int $mailbox, string $subject, bool $arrival = false, ?string $from = null, ?string $folder = 'INBOX') use ($db, &$counter): int {
	$counter++;
	$from ??= 'Kunde <kunde@example.test>';
	$raw = "From: $from\r\nTo: x@personal.test\r\nSubject: $subject\r\nMessage-ID: <personal-$counter@example.test>\r\nDate: Wed, 16 Dec 2026 09:00:00 +0000\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n"
		. "Bitte senden Sie Preis und Lieferzeit ($counter).\r\n";
	return (new Mail_Service_Import($db))->import(1, $mailbox, $raw, ($folder !== null ? ['folder' => $folder] : []) + ['arrival' => $arrival])['id'];
};
$service = static function (int $user, int $client = 1): Mail_Service_Mailbox { mailActor($user, $client, $user === 1803 ? 1 : 0); return new Mail_Service_Mailbox(); };
$inbox = static function (int $user, int $client = 1): Mail_Model_Inbox { mailActor($user, $client, $user === 1803 ? 1 : 0); return new Mail_Model_Inbox(); };
$job = static fn(int $message) => $db->fetchRow('SELECT * FROM mailai WHERE mailmessageid = ?', [$message]) ?: null;
$jobs = static fn(string $where = '1 = 1') => (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE $where");
$mode = static fn(int $mailbox) => (string)$db->fetchOne('SELECT aimode FROM mailbox WHERE id = ?', [$mailbox]);
$log = static fn(int $mailbox) => $db->fetchAll("SELECT action, actor FROM mailboxlog WHERE mailboxid = ? AND action LIKE 'ai\\_%' ORDER BY id", [$mailbox]);
$last = static fn(int $mailbox) => array_slice($log($mailbox), -1)[0] ?? null;
$sent = [];
$run = static function (?FakeProvider $fake = null) use ($db, &$sent): array {
	$fake ??= new FakeProvider();
	$result = (new Mail_Service_AiWorker($db))->run(fn() => $fake);
	$sent = array_merge($sent, $fake->sent);
	return $result;
};
$utc = new DateTimeZone('UTC');

// --- Off by default; only the owner of a personal mailbox with a mail account decides ---
$setting = $service(1801)->aiSetting($service(1801)->find($own));
check($setting === ['mode' => 'off', 'personal' => true, 'available' => true, 'reason' => null, 'setup' => false, 'reply' => false, 'company' => false] && $mode($own) === 'off', 'New personal mailbox: off, offered to its owner: ' . json_encode($setting));
check($service(1803)->find($own)['role'] === 'admin' && $service(1803)->aiSetting($service(1803)->find($own)) === null && $service(1802)->aiSetting($service(1802)->find($other)) !== null,
	'Administrators see no AI setting of somebody else\'s personal mailbox; each owner sees the own one');
check(fails(fn() => $service(1802)->find($own)) === 'MAIL_NOT_FOUND/404' && $service(1801)->aiSetting($service(1801)->find($sender)) === null
	&& fails(fn() => $service(1801)->ai($sender, 'manual', true)) === 'MAIL_DENIED/403', 'Other users see nothing; a further sender without mail account has no AI setting');
check(fails(fn() => $service(1803)->ai($own, 'manual', true)) === 'MAIL_DENIED/403' && fails(fn() => $service(1802)->ai($own, 'manual', true)) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $service(1806, 2)->ai($own, 'manual', true)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $service(1801, 2)) === 'MAIL_DENIED/403'
	&& fails(fn() => $service(1804)->ai($own, 'manual', true)) === 'MAIL_NOT_FOUND/404' && $mode($own) === 'off' && $log($own) === [],
	'Administrator, another user, another tenant, a tenant switch and a member of a shared mailbox cannot release it');

// --- A mode the owner did not release counts as off: old values, copies, changes by others ---
$stale = $import($own, 'Alte Einstellung', true);
$db->update('mailbox', ['aimode' => 'auto'], ['id = ?' => $own]);
$staleArrival = $import($own, 'Ohne Freigabe eingegangen', true);
$db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $own, 'action' => 'ai_auto', 'actor' => 1803, 'created' => $now]);
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $own, 'mailmessageid' => $stale, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$stale]), 'origin' => 'manual',
	'requestedby' => 1801, 'state' => 'waiting', 'created' => $now, 'requested' => $now]);
check($job($staleArrival) === null && $service(1801)->find($own)['aimode'] === 'off' && $inbox(1801)->hint($inbox(1801)->message($stale)) === null
	&& $inbox(1801)->bulkOffer($own, null, [], $utc) === null && !$inbox(1801)->aiShown($inbox(1801)->mailboxes()), 'A stored mode without the owner\'s release: no arrival item, no hint, no offer, no filters');
$result = $run();
check($result['calls'] === 0 && $job($stale)['state'] === 'discarded' && $sent === [], 'The worker sends nothing for it and drops the item');
check(fails(fn() => $service(1801)->ai($own, 'auto', false)) === 'MAIL_AI_CONFIRM' && $mode($own) === 'auto', 'Taking it over needs the confirmation like switching on');
$db->update('mailbox', ['aimode' => 'off'], ['id = ?' => $own]);

// --- Release by the owner: confirmation, log, independent per mailbox ---
check(fails(fn() => $service(1801)->ai($own, 'manual', false)) === 'MAIL_AI_CONFIRM' && fails(fn() => $service(1801)->ai($own, 'bogus', true)) === 'MAIL_NOT_FOUND/404' && $mode($own) === 'off', 'Confirmation required');
check(fails(fn() => $service(1801)->ai($own, 'manual', true)) === 'none' && $mode($own) === 'manual' && $last($own) === ['action' => 'ai_manual', 'actor' => '1801']
	&& $service(1801)->find($own)['aimode'] === 'manual' && $service(1803)->find($own)['aimode'] === 'off', 'Released on request only, logged as the owner\'s choice; administrators still see off');
check($mode($bulkBox) === 'off' && $mode($other) === 'off' && $service(1801)->find($bulkBox)['aimode'] === 'off', 'The other mailbox of the same owner and other users\' mailboxes stay off');
check(fails(fn() => $service(1801)->ai($own, 'manual', false)) === 'none' && count($log($own)) === 2, 'A repeated choice changes and logs nothing');

// --- Hints and requests: the owner only, the INBOX only, nothing else changes ---
$request = $import($own, 'Anfrage Ventile');
$hint = $inbox(1801)->hint($inbox(1801)->message($request));
check($hint['canrequest'] && !$hint['reader'] && $hint['job'] === null && $jobs() === 1, 'The owner is offered "Mit KI prüfen"; showing it requests nothing');
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $own, 'userid' => 1802, 'canwork' => 1, 'created' => $now]);
check((int)$inbox(1802)->message($request)['id'] === $request && $inbox(1802)->hint($inbox(1802)->message($request)) === null && fails(fn() => $inbox(1802)->analyse($request, false)) === 'MAIL_NOT_FOUND/404'
	&& $inbox(1802)->bulkOffer($own, null, [], $utc) === null && fails(fn() => $inbox(1802)->bulkStop($own)) === 'MAIL_DENIED/403', 'A foreign membership of a personal mailbox gives no AI hint, request or check');
check(fails(fn() => $inbox(1803)->analyse($request, false)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(1806, 2)->analyse($request, false)) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(1801, 2)) === 'MAIL_DENIED/403', 'Administrator, other tenant and tenant switch cannot request');
// The AI line of the mailbox (Mail_Model_Inbox::aiStatus()): numbers for the owner only, never for another member or the administrator.
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $own, 'mailmessageid' => $request, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$request]), 'origin' => 'manual',
	'requestedby' => 1801, 'state' => 'waiting', 'created' => $now, 'requested' => $now]);
$line = $inbox(1801)->aiStatus($own);
check($line['open'] === 1 && $line['origins'] === ['manual' => 1] && $inbox(1802)->aiStatus($own) === null && $inbox(1803)->aiStatus($own) === null
	&& $inbox(1806, 2)->aiStatus($own) === null, 'The AI line of a personal mailbox: its owner only: ' . json_encode($line));
$db->delete('mailai', ['mailmessageid = ?' => $request]);
$archived = $import($own, 'Im Archiv', false, null, 'Archiv');
$file = $import($own, 'Importierte Datei', false, null, null);
check(fails(fn() => $inbox(1801)->analyse($archived, false)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(1801)->analyse($file, false)) === 'MAIL_NOT_FOUND/404'
	&& $inbox(1801)->hint($inbox(1801)->message($archived)) === null, 'Only the INBOX on the mail server: no other folder, no imported file');
check($inbox(1801)->analyse($request, false) === 'requested' && $inbox(1801)->analyse($request, false) === 'pending' && $job($request)['origin'] === 'manual' && (int)$job($request)['requestedby'] === 1801,
	'Requested by the owner once');
$result = $run();
check($result['calls'] === 1 && $job($request)['state'] === 'done' && $sent === ['Anfrage Ventile'], 'The worker sends exactly this message: ' . json_encode($sent));
check($db->fetchRow('SELECT workstate, folder, seenatimport FROM mailmessage WHERE id = ?', [$request]) == ['workstate' => null, 'folder' => 'INBOX', 'seenatimport' => '0']
	&& !$db->fetchOne('SELECT 1 FROM mailmessageuser WHERE mailmessageid = ?', [$request]), 'No work state, folder or read state changed');
$hints = $inbox(1801)->hints($inbox(1801)->messages($own, 1, [], $utc)['rows']);
check(isset($hints[$request]) && $inbox(1801)->messages($own, 1, Mail_Model_Inbox::filter(['aireply' => '1']), $utc)['total'] === 1 && $inbox(1801)->aiShown($inbox(1801)->mailboxes())
	&& $inbox(1802)->hints($inbox(1802)->messages($own, 1, [], $utc)['rows']) === [] && $inbox(1802)->messages($own, 1, Mail_Model_Inbox::filter(['aireply' => '1']), $utc)['total'] === 0,
	'Result, list tag and AI filter for the owner only');
$db->delete('mailboxuser', ['mailboxid = ?' => $own, 'userid = ?' => 1802]);

// --- Automatic: real new arrivals only, never a work state; on request keeps requested checks ---
check(fails(fn() => $service(1801)->ai($own, 'auto', false)) === 'none' && $mode($own) === 'auto', 'From on request to automatic without a new confirmation');
$arrival = $import($own, 'Neue Anfrage Pumpe', true);
$ownCopy = $import($own, 'Eigene Kopie', true, 'Ich <EIGENES-POSTFACH@personal.test>');
$stock = $import($own, 'Bestand ohne Eingang');
$elsewhere = $import($other, 'Neu bei Postfach Zwei', true);
check($job($arrival)['origin'] === 'auto' && $job($arrival)['state'] === 'waiting' && $db->fetchOne('SELECT workstate FROM mailmessage WHERE id = ?', [$arrival]) === null
	&& $job($ownCopy) === null && $job($stock) === null && $job($elsewhere) === null, 'Only the real new arrival from someone else gets an item; no work state; another owner\'s mailbox stays off');
$result = $run();
check($result['calls'] === 1 && $job($arrival)['state'] === 'done' && end($sent) === 'Neue Anfrage Pumpe', 'The automatic item is checked without a work state');
$late = $import($own, 'Noch eine Anfrage', true);
$asked = $import($own, 'Ausdrücklich angefragt');
$inbox(1801)->analyse($asked, false);
check(fails(fn() => $service(1801)->ai($own, 'manual', false)) === 'none' && $job($late)['state'] === 'discarded' && $job($asked)['state'] === 'waiting', 'On request only: automatic items dropped, requested checks kept');

// --- Real arrivals over IMAP: initial retrieval, new message, own copy, another folder, UIDVALIDITY and account change ---
$ports = $fixture['ports'];
$accounts = $fixture['accounts'];
imapControl(['op' => 'folders', 'mailbox' => 'aipersonal', 'delimiter' => '/', 'folders' => [['name' => 'INBOX'], ['name' => 'Archiv']]]);
$recent = static fn(int $ago = 0) => gmdate('d-M-Y H:i:s +0000', time() - $ago);
imapControl(['op' => 'add', 'mailbox' => 'aipersonal', 'folder' => 'INBOX', 'data' => imapMessage('Persönlich Bestand', 'Alte Anfrage'), 'internaldate' => $recent(60)]);
$imapBox = (int)$service(1801)->save(null, 'personal', ['name' => 'IMAP Persönlich', 'address' => 'aipersonal@mail.test', 'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls',
	'imapuser' => $accounts['aipersonal']['user'], 'password' => $accounts['aipersonal']['password']], '127.0.0.1')['id'];
check($mode($imapBox) === 'off', 'Set up: off');
$service(1801)->ai($imapBox, 'auto', true);
$sync = static function () use ($db, $imapBox): array { imapControl(['op' => 'reset']); return (new Mail_Service_Sync($db))->run(1, $imapBox, microtime(true) + 60); };
$sync();
check($jobs("mailboxid = $imapBox") === 0, 'Initial retrieval: no item for messages already there');
imapControl(['op' => 'add', 'mailbox' => 'aipersonal', 'folder' => 'INBOX', 'data' => imapMessage('Persönlich Neu', 'Bitte um Angebot für 3 Ventile.'), 'internaldate' => $recent()]);
imapControl(['op' => 'add', 'mailbox' => 'aipersonal', 'folder' => 'INBOX', 'internaldate' => $recent(), 'data' => "From: Ich <AIPERSONAL@mail.test>\r\nTo: kunde@mail.test\r\nSubject: Persönlich Eigene\r\nMessage-ID: <aipersonal-own@mail.test>\r\n\r\nText\r\n"]);
imapControl(['op' => 'add', 'mailbox' => 'aipersonal', 'folder' => 'Archiv', 'data' => imapMessage('Persönlich Archiv neu'), 'internaldate' => $recent()]);
imapControl(['op' => 'add', 'mailbox' => 'aipersonal', 'folder' => 'INBOX', 'data' => imapMessage('Persönlich verschoben', 'Altes'), 'internaldate' => $recent(7 * 86400)]);
$service(1801)->folder($imapBox, (int)$db->fetchOne("SELECT id FROM mailfolder WHERE mailboxid = ? AND name = 'Archiv'", [$imapBox]), true);
$sync();
$imapArrival = (int)$db->fetchOne("SELECT id FROM mailmessage WHERE mailboxid = ? AND subject = 'Persönlich Neu'", [$imapBox]);
check($imapArrival && $job($imapArrival)['origin'] === 'auto' && $jobs("mailboxid = $imapBox") === 1 && $db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND workstate IS NOT NULL', [$imapBox]) === '0'
	&& $db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND subject IN ('Persönlich Eigene', 'Persönlich verschoben')", [$imapBox]) === '2',
	'Only the real new arrival of the INBOX: not the own copy, an old message moved in or a newly retrieved folder; no work state');
imapControl(['op' => 'uidvalidity', 'mailbox' => 'aipersonal', 'value' => 7070]);
$sync();
check($jobs("mailboxid = $imapBox") === 1, 'UIDVALIDITY change: no new items');
$db->query('UPDATE mailmessage SET uidvalidity = NULL, uid = NULL WHERE mailboxid = ?', [$imapBox]);
$service(1801)->save($imapBox, 'personal', ['name' => 'IMAP Persönlich', 'address' => 'aipersonal@mail.test', 'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls',
	'imapuser' => $accounts['aipersonalother']['user'], 'password' => $accounts['aipersonalother']['password']], '127.0.0.1');
check($mode($imapBox) === 'off' && $job($imapArrival)['state'] === 'discarded' && array_column($log($imapBox), 'action') === ['ai_auto', 'ai_account'], 'Another mail account: off, waiting item dropped, logged');

// --- Check of existing messages by the owner; "Restliche Prüfung beenden" is no revocation ---
$service(1801)->ai($bulkBox, 'manual', true);
$existing = [];
for ($i = 1; $i <= 12; $i++) $existing[] = $import($bulkBox, "Bestand $i");
$import($bulkBox, 'Bestand im Archiv', false, null, 'Archiv');
$import($bulkBox, 'Bestand als Datei', false, null, null);
$offer = $inbox(1801)->bulkOffer($bulkBox, null, [], $utc);
check($offer['canwork'] && $offer['count'] === 12 && $offer['take'] === 12 && $offer['share'] === 40, 'Offered to the owner: the 12 messages of the INBOX on the mail server: ' . json_encode($offer));
check(fails(fn() => $inbox(1802)->bulkStart($bulkBox, null, [], $utc, $offer['upto'], $offer['digest'])) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(1803)->bulkStart($bulkBox, null, [], $utc, $offer['upto'], $offer['digest'])) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(1801)->bulkStart(null, null, [], $utc, $offer['upto'], $offer['digest'])) === 'MAIL_AI_BULK_CHANGED' && $inbox(1801)->bulkOffer(null, null, [], $utc)['digest'] !== $offer['digest'],
	'Nobody else starts it; the selection of one mailbox starts nothing over all inboxes');
check($inbox(1801)->bulkStart($bulkBox, null, [], $utc, $offer['upto'], $offer['digest']) === 12 && $jobs("mailboxid = $bulkBox AND origin = 'bulk' AND state = 'queued' AND requestedby = 1801") === 12, 'Started: 12 queued');
$single = $import($bulkBox, 'Einzeln angefragt');
$inbox(1801)->analyse($single, false);
$service(1801)->ai($bulkBox, 'auto', false);
$fresh = $import($bulkBox, 'Neu während der Prüfung', true);
// The requested items and the new arrival wait for a later attempt, so the first call of this run is one of the check.
$db->query("UPDATE mailai SET nextattempt = ? WHERE mailmessageid IN ($single, $fresh, $asked)", [gmdate('Y-m-d H:i:s', time() + 3600)]);
$fake = new FakeProvider();
$fake->during = function (int $call) use ($inbox, $bulkBox): void { if ($call === 1) $inbox(1801)->bulkStop($bulkBox); };
$result = $run($fake);
$progress = $inbox(1801)->bulkOffer($bulkBox, null, [], $utc)['progress'];
check($result['calls'] === 1 && $result['done'] === 1 && $progress['state'] === 'stopped' && $progress['processed'] === 1 && $progress['skipped'] === 11 && $job($single)['state'] === 'waiting'
	&& $job($fresh)['state'] === 'waiting' && $mode($bulkBox) === 'auto', 'Stopped during a call: its result is kept, the rest dropped; requested and new items and the mode stay: ' . json_encode([$result, $progress]));

// --- Ends of a release: off with an immediate new release and a late answer ---
$pending = $import($own, 'Spät beantwortet');
$inbox(1801)->analyse($pending, false);
$fake = new FakeProvider();
$fake->during = function () use ($service, $own): void { $service(1801)->ai($own, 'off', false); $service(1801)->ai($own, 'manual', true); };
$result = $run($fake);
check($fake->sent === ['Spät beantwortet'] && $job($pending)['state'] === 'discarded' && $job($pending)['summary'] === null && $job($asked)['state'] === 'discarded' && $mode($own) === 'manual',
	'Off during the call and released again at once: the late answer is dropped and nothing revives: ' . json_encode($result));
check($inbox(1801)->analyse($pending, false) === 'requested' && (int)$job($pending)['generation'] === 2, 'Only a new request checks it again, as a new generation');
$db->update('mailai', ['state' => 'discarded'], ['mailmessageid = ?' => $pending]);

// A release ended while the owner is deactivated during the call: dropped as well.
$inbox(1801)->analyse($pending, false);
$fake = new FakeProvider();
$fake->during = function () use ($db): void { $db->update('user', ['activated' => 0], ['id = ?' => 1801]); };
$run($fake);
$db->update('user', ['activated' => 1], ['id = ?' => 1801]);
check($job($pending)['state'] === 'discarded' && $job($pending)['summary'] === null, 'The owner deactivated during the call: the result is not taken over');

// --- Deactivation, deletion and a move to another tenant end the release; other owners keep theirs ---
$service(1802)->ai($other, 'manual', true);
foreach (['deactivated' => ['activated' => 0], 'deleted' => ['deleted' => 1], 'moved' => ['clientid' => 2]] as $case => $change) {
	$service(1801)->ai($own, 'auto', true);
	$waiting = $import($own, "Wartet $case");
	$inbox(1801)->analyse($waiting, false);
	$offer = $inbox(1801)->bulkOffer($own, null, [], $utc);
	$inbox(1801)->bulkStart($own, null, [], $utc, $offer['upto'], $offer['digest']);
	$db->beginTransaction();
	$db->update('user', $change, ['id = ?' => 1801]);
	Mail_Service_Ai::revoke($db, 1, 1801, null, 1803);
	$db->commit();
	$db->update('user', ['activated' => 1, 'deleted' => 0, 'clientid' => 1], ['id = ?' => 1801]);
	check($mode($own) === 'off' && $job($waiting)['state'] === 'discarded' && $jobs("mailboxid = $own AND state IN ('queued', 'waiting', 'running')") === 0
		&& !$db->fetchOne("SELECT 1 FROM mailaibulk WHERE mailboxid = ? AND state = 'active'", [$own]) && $last($own) === ['action' => 'ai_ended', 'actor' => '1803']
		&& $mode($other) === 'manual', "Account $case: release ended, all checks dropped, logged; another owner keeps the release");
	check($service(1801)->find($own)['aimode'] === 'off' && fails(fn() => $service(1801)->ai($own, 'manual', false)) === 'MAIL_AI_CONFIRM', "Account $case and back: a new release is needed");
}

// --- Removal ends the release; a restored mailbox needs a new one ---
$service(1801)->ai($own, 'manual', true);
$waiting = $import($own, 'Vor dem Entfernen');
$inbox(1801)->analyse($waiting, false);
$service(1801)->remove($own);
check($mode($own) === 'off' && $job($waiting)['state'] === 'discarded' && $last($own) === ['action' => 'ai_removed', 'actor' => '1801'], 'Removed: off, checks dropped, logged');
$db->update('mailbox', ['deleted' => 0, 'aimode' => 'manual'], ['id = ?' => $own]);
check($service(1801)->find($own)['aimode'] === 'off' && $inbox(1801)->hint($inbox(1801)->message($waiting)) === null, 'Restored, even with an old mode value: off until released again');
$db->update('mailbox', ['aimode' => 'off'], ['id = ?' => $own]);
$service(1801)->ai($own, 'manual', true);

// --- Parallel: a revocation and an arrival or a request at the same time never leave a check behind ---
$parallel = static function (string $code, callable $hold) use ($db): array {
	$connection = Zend_Db::factory('Pdo_Mysql', $db->getConfig());
	$connection->beginTransaction();
	$hold($connection);
	$process = proc_open([PHP_BINARY], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	fwrite($pipes[0], '<?php require ' . var_export(__DIR__ . '/bootstrap.php', true) . '; $db = Mail_Model_Database::adapter(); try { ' . $code . ' } catch (Throwable $e) { echo $e->getMessage() . "/" . $e->getCode(); }');
	fclose($pipes[0]);
	usleep(700000);
	$waited = proc_get_status($process)['running'];
	$connection->commit();
	$connection->closeConnection();
	$answer = trim(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
	proc_close($process);
	return [$waited, $answer];
};
// The owner switches off (as Mail_Service_Mailbox::ai() does, holding the mailbox) while the worker stores an arrival.
$service(1801)->ai($own, 'auto', false);
$off = static function (Zend_Db_Adapter_Abstract $connection) use ($own): void {
	$connection->update('mailbox', ['aimode' => 'off'], ['id = ?' => $own]);
	$connection->query("UPDATE mailai SET state = 'discarded' WHERE mailboxid = ? AND state IN ('queued', 'waiting', 'running')", [$own]);
	$connection->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $own, 'action' => 'ai_off', 'actor' => 1801, 'created' => gmdate('Y-m-d H:i:s')]);
};
$raw = "From: Kunde <kunde@example.test>\\r\\nSubject: Parallel eingegangen\\r\\nMessage-ID: <parallel-arrival@example.test>\\r\\n\\r\\nBitte um Angebot.\\r\\n";
[$waited, $answer] = $parallel("echo (new Mail_Service_Import(\$db))->import(1, $own, \"$raw\", ['folder' => 'INBOX', 'arrival' => true])['id'];", $off);
$service(1801)->ai($own, 'auto', true);
check($waited && ctype_digit($answer) && $job((int)$answer) === null && $mode($own) === 'auto', 'An arrival during the switch-off waits and gets no item, also after an immediate new release: ' . $answer);
$request = $import($own, 'Parallel angefragt');
[$waited, $answer] = $parallel("mailActor(1801, 1); echo (new Mail_Model_Inbox())->analyse($request, false);", $off);
$service(1801)->ai($own, 'manual', true);
check($waited && $answer === 'MAIL_NOT_FOUND/404' && $job($request) === null, 'A request from an old page during the switch-off waits and is refused: ' . $answer);

// --- A pause of the company access keeps the modes; switching off stays possible; the operator stop is explained ---
$grant(1, 50, false);
$setting = $service(1801)->aiSetting($service(1801)->find($own));
check($setting['available'] === false && $setting['reason'] === 'off' && $setting['mode'] === 'manual' && fails(fn() => $service(1801)->ai($own, 'auto', true)) === 'MAIL_AI_UNAVAILABLE'
	&& $mode($own) === 'manual', 'Access paused: the reason is shown, the mode kept, switching on refused');
$grant(1);
check($service(1801)->find($own)['aimode'] === 'manual' && $service(1801)->aiSetting($service(1801)->find($own))['available'], 'Access back: the release is still in effect');
$settings("[ai]\nenabled = 0\n");
check($service(1801)->aiSetting($service(1801)->find($own))['reason'] === 'stopped' && fails(fn() => $service(1801)->ai($own, 'off', false)) === 'none' && $mode($own) === 'off', 'Operator stop explained; switching off possible');
$settings("[ai]\ncalls_per_run = 20\n");
$db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
Mail_Service_Ai::reset();
check($service(1801)->aiSetting($service(1801)->find($own))['reason'] === 'missing' && $service(1803)->aiSetting($service(1803)->find($team))['setup'], 'No access set up: owners learn why, administrators get the setup');
$grant(1);
$service(1801)->ai($own, 'manual', true);

// --- Errors: unreachable service and rejected key pause the access; the owner sees why and retries a failed check ---
foreach (['mailai', 'mailaibulk', 'mailaiusage'] as $table) $db->query("DELETE FROM $table");
$grant(1, 50, false);
$grant(1);
$db->query('UPDATE mailaiaccess SET modified = ? WHERE clientid = 1', [gmdate('Y-m-d H:i:s', time() - 60)]);
foreach (['server' => 'Dienst nicht erreichbar', 'auth' => 'Schlüssel abgelehnt'] as $status => $subject) {
	$failing = $import($own, $subject);
	$inbox(1801)->analyse($failing, false);
	$fake = new FakeProvider();
	$fake->answers = [['status' => $status]];
	$result = $run($fake);
	$hint = $inbox(1801)->hint($inbox(1801)->message($failing));
	check($result['blocked'] === [1 => $status] && $job($failing)['state'] === 'waiting' && $job($failing)['error'] === $status && $hint['delay'] === 'paused' && $hint['canrequest']
		&& Mail_Service_AiWorker::pauses($db)[1]['reason'] === $status, "Error $status: the check waits, the access pauses, the owner's hint explains it: " . json_encode([$result, $hint]));
	check($service(1801)->find($own)['aimode'] === 'manual' && fails(fn() => $service(1801)->ai($own, 'off', false)) === 'none' && $job($failing)['state'] === 'discarded'
		&& fails(fn() => $service(1801)->ai($own, 'manual', true)) === 'none' && $job($failing)['state'] === 'discarded', 'During the pause the mode stays and can be switched off; nothing revives');
	$db->query('DELETE FROM mailai');
}
$failing = $import($own, 'Endgültig fehlgeschlagen');
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $own, 'mailmessageid' => $failing, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$failing]), 'origin' => 'manual',
	'requestedby' => 1801, 'state' => 'failed', 'error' => 'invalid', 'created' => $now, 'requested' => $now]);
check($inbox(1801)->analyse($failing, false) === 'failed' && $inbox(1801)->analyse($failing, true) === 'requested' && $job($failing)['state'] === 'waiting' && (int)$job($failing)['generation'] === 2,
	'"Erneut versuchen": only on an explicit retry, as a new generation');

// A revocation rolled back with its transaction changes nothing.
$db->beginTransaction();
Mail_Service_Ai::revoke($db, 1, 1801, null, 1803);
$db->rollBack();
check($mode($own) === 'manual' && $job($failing)['state'] === 'waiting' && $last($own) === ['action' => 'ai_manual', 'actor' => '1801'], 'Rolled back: release and check unchanged');

// --- Shared and personal mailboxes use the same daily counters of the tenant ---
foreach (['mailai', 'mailaibulk', 'mailaiusage'] as $table) $db->query("DELETE FROM $table");
$grant(1, 3);
$service(1803)->ai($team, 'manual', true);
$requests = [];
foreach (['Persönlich A', 'Persönlich B'] as $subject) $inbox(1801)->analyse($requests[] = $import($own, $subject), false);
foreach (['Team A', 'Team B'] as $subject) $inbox(1805)->analyse($requests[] = $import($team, $subject), false);
$result = $run();
$status = (new Mail_Service_AiWorker($db))->status()['tenants']['1'];
$waitingId = (int)$db->fetchOne("SELECT mailmessageid FROM mailai WHERE state = 'waiting'");
$waitingHint = $db->fetchOne('SELECT mailboxid FROM mailmessage WHERE id = ?', [$waitingId]) == $own ? $inbox(1801)->hint($inbox(1801)->message($waitingId)) : $inbox(1805)->hint($inbox(1805)->message($waitingId));
check($result['calls'] === 3 && $status['today']['calls'] === 3 && $status['calls_per_day'] === 3 && $jobs("state = 'done'") === 3 && $waitingHint['delay'] === 'limit'
	&& $inbox(1801)->bulkOffer($own, null, [], $utc)['room'] === 0, 'Daily limit 3 for both kinds together: 3 calls, the fourth waits; no room for a check of existing messages: ' . json_encode([$result, $status]));
mailActor(1803, 1, 1);
$state = Admin_Service_Ai::current()->state();
// Neither id nor name of a personal mailbox is listed (other suites' shared mailboxes may share the database).
$personalBoxes = $db->fetchPairs("SELECT id, name FROM mailbox WHERE clientid = 1 AND type = 'personal' AND owneruserid BETWEEN 1801 AND 1806");
$listed = json_encode([$state['mailboxes'], $state['released'], $state['log']], JSON_UNESCAPED_UNICODE);
$listedIds = array_map('intval', array_column(array_merge($state['mailboxes'], $state['released']), 'id'));
check(count($personalBoxes) >= 4 && $state['personal'] === 2 && $state['today']['calls'] === 3 && $state['remaining'] === 0
	&& !array_intersect($listedIds, array_map('intval', $db->fetchCol("SELECT id FROM mailbox WHERE clientid = 1 AND type = 'personal'")))
	&& !array_filter($personalBoxes, fn($name) => str_contains($listed, '"' . $name . '"')),
	'Company page: usage together, the released personal mailboxes (both of 1801) only as a number: ' . json_encode($state));
$db->insert('mailaiaccesslog', ['clientid' => 1, 'action' => 'limit', 'actor' => 1805, 'created' => gmdate('Y-m-d H:i:s')]);
$db->update('user', ['clientid' => 2, 'name' => 'Umbenannt in Mandant 2'], ['id = ?' => 1805]);
mailActor(1803, 1, 1);
$entry = Admin_Service_Ai::current()->state()['log'][0];
$db->update('user', ['clientid' => 1, 'name' => 'Personal AI 1805'], ['id = ?' => 1805]);
check($entry['action'] === 'limit' && $entry['actorname'] === null, 'Company page log: no profile data of an account moved to another tenant: ' . json_encode($entry));
check(!in_array('ai_manual', array_column($service(1803)->history($own), 'action'), true) && in_array('ai_manual', array_column($service(1801)->history($own), 'action'), true),
	'The AI choices appear in the owner\'s history, not in the administration\'s view of it');

// --- Readers of a shared mailbox learn why they cannot check; the hint of a failed check offers them nothing ---
$failed = $import($team, 'Team fehlgeschlagen');
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $team, 'mailmessageid' => $failed, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$failed]), 'origin' => 'manual',
	'requestedby' => 1805, 'state' => 'failed', 'error' => 'server', 'created' => $now, 'requested' => $now]);
$readerHint = $inbox(1804)->hint($inbox(1804)->message($failed));
check($readerHint['reader'] && !$readerHint['canrequest'] && fails(fn() => $inbox(1804)->analyse($failed, true)) === 'MAIL_DENIED/403' && $inbox(1805)->hint($inbox(1805)->message($failed))['canrequest'],
	'Readers: explained, no request; editors may retry');

// --- What the stand-in received over the whole run: only messages the rules allowed ---
check($sent === ['Anfrage Ventile', 'Neue Anfrage Pumpe', 'Bestand 12', 'Spät beantwortet', 'Spät beantwortet', 'Dienst nicht erreichbar', 'Schlüssel abgelehnt', 'Persönlich A', 'Persönlich B', 'Team A'], 'Sent messages: ' . json_encode($sent));

// --- Configuration: an operator file of earlier versions and the cleaned sample have the same effect; a missing file uses
// the defaults, an unreadable one and enabled = 0 stop ---
$effect = static function () use ($db): array { Mail_Service_Ai::reset(); return [Mail_Service_Ai::settings(), Mail_Service_Ai::access($db, 1)['active'], (new Mail_Service_AiWorker($db))->status()['tenants']['1']]; };
$sample = file_get_contents(dirname(__DIR__, 2) . '/configs/mail.sample.ini');
$settings("[ai]\nenabled = 1\nclients[] = 1\ncalls_per_run = 5\ncalls_per_day = 50\n");
$old = $effect();
$settings(substr($sample, strpos($sample, '[ai]')));
$cleaned = $effect();
unlink($ini);
$missing = $effect();
check($old === $cleaned && $cleaned === $missing && $old[0] === ['stop' => null, 'run' => 5] && $old[1], 'Old operator entries, the cleaned sample and a missing file: the same effective values: ' . json_encode([$old, $cleaned]));
mkdir($ini);
check($effect()[0]['stop'] === 'config' && !$effect()[1], 'An unreadable configuration stops every transfer');
rmdir($ini);
$settings("[ai]\nenabled = 0\n");
check($effect()[0]['stop'] === 'operator' && !$effect()[1] && $service(1801)->aiSetting($service(1801)->find($own))['reason'] === 'stopped', 'The installation stop');

foreach (['mailai', 'mailaibulk', 'mailaiusage', 'mailaiaccesslog', 'mailaiaccess'] as $table) $db->query("DELETE FROM $table");
$db->update('mailbox', ['aimode' => 'off'], ['clientid = 1 AND id IN (?)' => [$own, $bulkBox, $other, $team, $imapBox]]);
file_put_contents($ini, $original);
Mail_Service_Ai::reset();
echo "PASS: $checks personal AI hint checks\n";
