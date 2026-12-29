<?php

// What a stored AI result leads to (order T-A of the architecture review 28.12.): for each counter-case of the review
// whose target is today's behaviour, (3) check something and report the result by email, (6a) the other side promises to
// come back, (6b) we are to come back after a check (channel unclear), the open rank, the decision of people above it,
// the automatic reply preparation and the provider calls it costs, in a shared mailbox taken by its editor and in a
// personal one; a sent reply closes nothing. Transferability: the same relation in other names, trades, products and
// wording leads to the same, the same names with another relation to another result; no sender, domain, subject or
// product decides. What the stand-in model received per prepared reply: the message's own text only, no key, no other
// message. The reply kinds (E-A1) belong to the reply kind unit; a reply to an own message read as advertising is in
// triage.php (E-A4). Stored results and a stand-in for the model only; nothing reaches a network. Results: JSON, then PASS.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }

const PREPARED = "Guten Tag,\n\nvielen Dank für Ihre Nachricht. Das Ergebnis teilen wir Ihnen mit, sobald es vorliegt.\n\nMit freundlichen Grüßen";
// Stand-in for the model: what it received, one neutral answer per call.
final class ActionsProvider implements DEEC_Ai_Provider
{
	public array $sent = [];
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$this->sent[] = ['instruction' => $instruction, 'content' => $content];
		return ['status' => 'ok', 'data' => ['reply' => PREPARED, 'missing' => 'Prüfergebnis eintragen'], 'usage' => ['input' => 500, 'output' => 60]];
	}
	public function model(): string { return Mail_Service_Ai::MODEL; }
}

$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$berlin = new DateTimeZone('Europe/Berlin');

// The tenant's own AI access (a synthetic key, never sent anywhere) and the settings of this run, restored at the end.
$ini = BASE_PATH . '/configs/mail.ini';
$original = file_get_contents($ini);
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
$usage = $db->fetchAll('SELECT * FROM mailaiusage');
register_shutdown_function(static function () use ($ini, $original, $db, $access, $usage): void {
	file_put_contents($ini, $original);
	$db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
	foreach ($access as $row) $db->insert('mailaiaccess', $row);
	$db->query('DELETE FROM mailaiusage');
	foreach ($usage as $row) $db->insert('mailaiusage', $row);
	Mail_Service_Ai::reset();
});
file_put_contents($ini, preg_replace('/^\[ai\].*\z/ms', '', $original) . "[ai]\ncalls_per_run = 20\n");
$key = 'actions-' . bin2hex(random_bytes(12));
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = VALUES(credential)', [DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), $key)]);
$db->query('DELETE FROM mailaiusage WHERE clientid = 1');
Mail_Service_Ai::reset();
$calls = static fn() => (int)$db->fetchOne('SELECT COALESCE(SUM(calls), 0) FROM mailaiusage WHERE clientid = 1');

// 5701 edits and sends from the shared "Aktionen", 5702 only reads it; 5703 owns "Privat 5703" with its own sender; 5704
// belongs to tenant 2; 5705 administrates tenant 1.
foreach ([5701 => [1, 0], 5702 => [1, 0], 5703 => [1, 0], 5704 => [2, 0], 5705 => [1, 1]] as $id => [$client, $admin])
	$db->insert('user', ['id' => $id, 'name' => 'Aktion ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
$sender = static fn(string $address) => ['sendmode' => 'own', 'sendaddress' => $address, 'sendername' => 'Firma', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => $address];
$seal = static function (int $mailbox) use ($db): void {
	$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$mailbox]), 'synthetic-' . bin2hex(random_bytes(6)))], ['id = ?' => $mailbox]);
};
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Aktionen', 'address' => 'aktionen@actions.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now] + $sender('aktionen@actions.test'));
$team = (int)$db->lastInsertId();
$seal($team);
foreach ([5701 => [1, 1], 5702 => [0, 0]] as $user => [$canWork, $canSend]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $team, 'userid' => $user, 'canwork' => $canWork, 'cansend' => $canSend, 'created' => $now]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Privat 5703', 'address' => 'privat5703@actions.test', 'type' => 'personal', 'owneruserid' => 5703, 'aimode' => 'manual', 'created' => $now,
	'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'x'] + $sender('privat5703@actions.test'));
$private = (int)$db->lastInsertId();
$seal($private);
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $private, 'userid' => 5703, 'canwork' => 0, 'created' => $now]);
// Sending from a personal mailbox needs the permission to write to contacts.
$db->insert('permission', ['userid' => 5703, 'clientid' => 1, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view', 'add', 'edit']])]);
$db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $private, 'action' => 'ai_manual', 'actor' => 5703, 'created' => $now]);

// Reply preparation switched on for the company and both mailboxes, before any message arrives.
mailActor(5705, 1, 1);
Admin_Service_Ai::current()->saveAutosuggest((int)Mail_Service_Ai::access($db, 1)['revision'], true);
(new Mail_Service_Mailbox())->reply($team, true);
mailActor(5703, 1);
(new Mail_Service_Mailbox())->reply($private, true);
$provider = new ActionsProvider();
$providers = static fn(int $client, array $access): ?DEEC_Ai_Provider => $client === 1 ? $provider : null;
$prepare = static function () use ($db, $providers): array { $blocked = []; return Mail_Service_Suggest::run($db, $providers, 20, $blocked, true); };

$counter = 0;
$import = static function (int $mailbox, string $from, string $subject, string $body) use ($db, &$counter): int {
	$counter++;
	$raw = "From: $from\r\nTo: <x@actions.test>\r\nSubject: $subject\r\nMessage-ID: <actions-$counter@example.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 1800)
		. "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n";
	return (new Mail_Service_Import($db))->import(1, $mailbox, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 57000 + $counter, 'arrival' => true, 'seen' => false])['id'];
};
$store = static function (int $id, array $result) use ($db): void {
	$m = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$id]);
	$at = gmdate('Y-m-d H:i:s');
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => (int)$m['mailboxid'], 'mailmessageid' => $id, 'rawsha256' => $m['rawsha256'], 'origin' => 'auto', 'state' => 'done', 'summary' => 'Zusammenfassung',
		'created' => $at, 'requested' => $at, 'finished' => $at, 'checked' => $at] + $result);
};
$take = static function (int $id) use ($db): void { mailActor(5701, 1); (new Mail_Model_Inbox())->work($id, 'take', (int)$db->fetchOne('SELECT workrevision FROM mailmessage WHERE id = ?', [$id])); };
$userOf = static fn(int $mailbox) => $mailbox === $team ? 5701 : 5703;
$open = static function (int $user) use ($berlin): array {
	mailActor($user, 1);
	return array_map('intval', array_column((new Mail_Model_Inbox())->messages(null, 1, ['view' => 'open'], $berlin)['rows'], 'openrank', 'id'));
};
$prepared = static fn(int $id) => $db->fetchAll('SELECT userid, state FROM mailsuggest WHERE mailmessageid = ?', [$id]);

// --- The counter-cases in three surfaces each: trade, names, product and wording differ, the relation is the same -------
// (3): a reply is asked for, by email, with the result of a check; (6a): the other side will come back, nothing is asked
// of us; (6b): we are asked to come back after a check, but whether by email is not clear.
$cases = [
	'3' => ['result' => ['category' => 'Service', 'priority' => 'normal', 'reply' => 'ja'], 'surfaces' => [
		['Kälte Nord <service@kaelte-nord.test>', 'Verdampfer 2 vereist', "Guten Tag,\nbitte prüfen Sie, warum der Verdampfer 2 vereist, und teilen Sie uns das Ergebnis per E-Mail mit.\nGruß, A. Nord"],
		['Kanzlei Weber <kanzlei@weber-steuer.test>', 'Belege März', "Hallo,\nkönnten Sie die Belege für März prüfen und mir kurz schreiben, ob etwas fehlt?\nViele Grüße, B. Weber"],
		['Backstube Ost <einkauf@backstube-ost.test>', 'Mehl Charge 4471', "Moin,\nbitte schauen Sie nach, ob die Mehlcharge 4471 betroffen ist, und melden Sie das Ergebnis per Mail.\nC. Ost"],
	]],
	'6a' => ['result' => ['category' => 'Sonstiges', 'priority' => 'normal', 'reply' => 'nein'], 'surfaces' => [
		['Kälte Süd <technik@kaelte-sued.test>', 'Ihre Rückfrage', "Guten Tag,\nwir melden uns nach der Prüfung bei Ihnen.\nGruß, D. Süd"],
		['Kanzlei Berg <post@berg-steuer.test>', 'Unterlagen erhalten', "Hallo,\nvielen Dank, wir sehen uns die Unterlagen an und kommen dann auf Sie zu.\nE. Berg"],
		['Mühle West <labor@muehle-west.test>', 'Probe angekommen', "Moin,\ndie Probe ist da. Sobald das Labor fertig ist, hören Sie von uns.\nF. West"],
	]],
	'6b' => ['result' => ['category' => 'Unklar', 'priority' => 'normal', 'reply' => 'unklar', 'deadline' => 'nach der Prüfung'], 'surfaces' => [
		['Kälte Ost <info@kaelte-ost.test>', 'Angebot Kühlzelle', "Guten Tag,\nmelden Sie sich bitte nach der Prüfung.\nGruß, G. Ost"],
		['Kanzlei Stein <buero@stein-steuer.test>', 'Ihre Erklärung', "Hallo,\nbitte geben Sie uns Bescheid, wenn Sie alles durchgesehen haben.\nH. Stein"],
		['Hofladen Nord <hof@laden-nord.test>', 'Lieferplan', "Moin,\nsagen Sie uns nach Ihrer Durchsicht, wie es weitergeht.\nI. Nord"],
	]],
];
$ids = [];
foreach ($cases as $case => $spec) foreach ([$team, $private] as $mailbox) foreach ($spec['surfaces'] as $index => [$from, $subject, $body]) {
	$id = $import($mailbox, $from, $subject, $body);
	$store($id, $spec['result']);
	if ($mailbox === $team) $take($id);
	$ids[$case][$mailbox][$index] = $id;
}
$before = $calls();
$result = $prepare();
$teamOpen = $open(5701);
$privateOpen = $open(5703);
$rankOf = static fn(int $mailbox, int $id) => ($mailbox === $team ? $teamOpen : $privateOpen)[$id] ?? 0;
$seen = [];
foreach ($ids as $case => $boxes) foreach ($boxes as $mailbox => $list) foreach ($list as $index => $id)
	$seen[$case][$mailbox === $team ? 'team' : 'personal'][$index] = ['rank' => $rankOf($mailbox, $id), 'prepared' => array_map(static fn(array $row) => (int)$row['userid'] . ':' . $row['state'], $prepared($id))];

// (3): a reply needed, prepared once for the one responsible: the editor who took it, the owner of the personal mailbox.
foreach ($seen['3'] as $box => $list) check(array_column($list, 'rank') === [3, 3, 3] && array_column($list, 'prepared') === array_fill(0, 3, [($box === 'team' ? '5701' : '5703') . ':done']),
	"(3) $box: a reply needed in every surface, prepared once for the one responsible: " . json_encode($list));
// (6a): nothing asked of us: in a personal mailbox not open; in the shared one the request its editor took stays work;
// no reply is prepared.
check(array_column($seen['6a']['personal'], 'rank') === [0, 0, 0] && array_column($seen['6a']['team'], 'rank') === [4, 4, 4] && !array_filter(array_column($seen['6a']['personal'] + $seen['6a']['team'], 'prepared')),
	'(6a) a promise of the other side: not open in the personal mailbox, the taken request work in the shared one, nothing prepared: ' . json_encode($seen['6a']));
// (6b): a reply unclear and a deadline without a day: to check, nothing prepared.
check(array_column($seen['6b']['personal'], 'rank') === [7, 7, 7] && array_column($seen['6b']['team'], 'rank') === [7, 7, 7] && !array_filter(array_column($seen['6b']['personal'] + $seen['6b']['team'], 'prepared')),
	'(6b) asked to come back, the channel unclear: to check, nothing prepared: ' . json_encode($seen['6b']));
check($result['calls'] === 6 && $calls() === $before + 6 && count($provider->sent) === 6, 'Six provider calls for the six replies of (3), none for (6a) and (6b): ' . $result['calls']);
check($prepare()['calls'] === 0 && count($provider->sent) === 6, 'Never prepared twice');

// What the stand-in received: per call the text of exactly one (3) message, never the key, never another message's text.
$bodies = array_merge(...array_map(static fn(array $spec) => array_column($spec['surfaces'], 2), array_values($cases)));
$lineOf = static fn(string $body) => explode("\n", $body)[1];
foreach ($provider->sent as $number => $sent) {
	$all = $sent['instruction'] . $sent['content'];
	$found = array_values(array_filter($bodies, static fn(string $body) => str_contains($all, $lineOf($body))));
	check(count($found) === 1 && in_array($found[0], array_column($cases['3']['surfaces'], 2), true) && !str_contains($all, $key) && !str_contains($all, 'synthetic-'),
		"Call $number: the text of one (3) message only, no key: " . json_encode(array_map($lineOf, $found), JSON_UNESCAPED_UNICODE));
}
// Who sees what was prepared: the responsible user only, never the reader or another tenant.
check(Mail_Service_Suggest::prepared($db, 1, 5701, $ids['3'][$team]) === array_fill_keys($ids['3'][$team], 'ready') && Mail_Service_Suggest::prepared($db, 1, 5702, $ids['3'][$team]) === []
	&& Mail_Service_Suggest::prepared($db, 2, 5704, $ids['3'][$team]) === [] && Mail_Service_Suggest::prepared($db, 1, 5703, $ids['3'][$private]) === array_fill_keys($ids['3'][$private], 'ready'),
	'Prepared replies are listed for the responsible user only');

// --- Transferability: the same names with another relation lead to another result ------------------------------------------
// One sender and subject, the three relations: the stored result decides, never sender, domain or subject.
$crossed = [];
foreach ([$team, $private] as $mailbox) foreach ($cases as $case => $spec) {
	$id = $import($mailbox, 'Kälte Nord <service@kaelte-nord.test>', 'Verdampfer 2 vereist', $spec['surfaces'][0][2]);
	$store($id, $spec['result']);
	if ($mailbox === $team) $take($id);
	$crossed[$mailbox][$case] = $id;
}
$result = $prepare();
$teamOpen = $open(5701);
$privateOpen = $open(5703);
$crossedRanks = array_map(static fn(array $list) => array_map(static fn(int $id) => ($teamOpen + $privateOpen)[$id] ?? 0, $list), $crossed);
check($crossedRanks[$team] === ['3' => 3, '6a' => 4, '6b' => 7] && $crossedRanks[$private] === ['3' => 3, '6a' => 0, '6b' => 7] && $result['calls'] === 2
	&& !$prepared($crossed[$team]['6a']) && !$prepared($crossed[$private]['6b']), 'Same sender and subject, another relation: the result of each relation, two replies prepared: ' . json_encode($crossedRanks));

// --- What people decide comes before the stored result, and costs no call ----------------------------------------------
$change = static function (int $user, int $id, string $value) use ($db, $berlin): void {
	mailActor($user, 1);
	(new Mail_Service_Follow($berlin))->change((new Mail_Model_Inbox())->message($id), 'need', $value, (int)$db->fetchOne('SELECT revision FROM mailfollow WHERE mailmessageid = ? AND userid = 0', [$id]),
		$value === 'waiting' ? 'customer' : '');
};
$count = count($provider->sent);
$change(5703, $ids['6a'][$private][0], 'waiting');
$change(5703, $ids['6b'][$private][0], 'internal');
$change(5703, $ids['6b'][$private][1], 'reply');
$privateOpen = $open(5703);
check(($privateOpen[$ids['6a'][$private][0]] ?? 0) === 5 && ($privateOpen[$ids['6b'][$private][0]] ?? 0) === 4 && ($privateOpen[$ids['6b'][$private][1]] ?? 0) === 3,
	'People decide: waiting (5) for a promise, internal work (4) or a reply (3) for an unclear request; the stored result stays a hint');
$result = $prepare();
// Prepared automatically only where the AI read that a reply is needed; a person's decision for a reply to an unclear
// request is answered by hand ("Antwort vorschlagen" stays offered), so no decision costs a call.
check($result['calls'] === 0 && count($provider->sent) === $count && !$prepared($ids['6a'][$private][0]) && !$prepared($ids['6b'][$private][0]) && !$prepared($ids['6b'][$private][1]),
	'No decision prepares a reply on its own: waiting, internal work and a reply decided for an unclear request cost no call');

// --- A sent reply closes nothing ---------------------------------------------------------------------------------------
// After a reply to (3) went out, the message stays open (waiting for the result's recipient to read it is no completion),
// the shared request stays with its editor, and nothing is marked done.
$sent = static function (int $mailbox, int $source, int $user) use ($db, $now): void {
	$db->insert('maildraft', ['clientid' => 1, 'userid' => $user, 'mailboxid' => $mailbox, 'kind' => 'reply', 'sourceid' => $source, 'state' => 'sent', 'created' => $now, 'modified' => $now]);
	$db->insert('mailsend', ['clientid' => 1, 'userid' => $user, 'draftid' => (int)$db->lastInsertId(), 'revision' => 1, 'fingerprint' => str_repeat('e', 64), 'mailboxid' => $mailbox, 'kind' => 'reply',
		'sourceid' => $source, 'state' => 'accepted', 'messageid' => 'sent-' . $source . '@actions.test', 'created' => $now, 'finished' => $now]);
};
foreach ([$team, $private] as $mailbox) $sent($mailbox, $ids['3'][$mailbox][0], $userOf($mailbox));
$teamOpen = $open(5701);
$privateOpen = $open(5703);
$after = ['team' => $teamOpen[$ids['3'][$team][0]] ?? 0, 'personal' => $privateOpen[$ids['3'][$private][0]] ?? 0];
$states = $db->fetchPairs('SELECT id, CONCAT(COALESCE(workstate, \'-\'), \'/\', COALESCE(mark, \'-\')) FROM mailmessage WHERE ' . $db->quoteInto('id IN (?)', [$ids['3'][$team][0], $ids['3'][$private][0]]));
check($after['team'] > 0 && $after['personal'] > 0 && $after['team'] !== 3 && $after['personal'] !== 3
	&& $states == [$ids['3'][$team][0] => 'progress/-', $ids['3'][$private][0] => '-/-'], 'After a sent reply: still open, no longer a reply needed, nothing done: ' . json_encode([$after, $states]));
check($prepare()['calls'] === 0, 'Nothing prepared after the reply');

// Another tenant sees none of these messages.
mailActor(5704, 2);
$all = array_merge(...array_map(static fn(array $boxes) => array_merge(...array_values($boxes)), array_values($ids)));
check(!array_intersect(array_map('intval', array_column((new Mail_Model_Inbox())->messages(null, 1, ['view' => 'open'], $berlin)['rows'], 'id')), $all), 'Another tenant sees none of these messages');

echo json_encode(['cases' => $seen, 'crossed' => $crossedRanks, 'after reply' => $after, 'calls' => $calls()], JSON_UNESCAPED_UNICODE), "\n";

// Later suites expect these mailboxes without hints or preparation.
mailActor(5705, 1, 1);
Admin_Service_Ai::current()->saveAutosuggest((int)Mail_Service_Ai::access($db, 1)['revision'], false);
(new Mail_Service_Mailbox())->reply($team, false);
mailActor(5703, 1);
(new Mail_Service_Mailbox())->reply($private, false);
$db->update('mailbox', ['aimode' => 'off'], ['id IN (?)' => [$team, $private]]);
// ... and without these sent replies, drafts or prepared texts (later suites count drafts of the tenant).
$db->query('DELETE FROM mailsend WHERE clientid = 1 AND ' . $db->quoteInto('mailboxid IN (?)', [$team, $private]));
$db->query('DELETE FROM maildraft WHERE clientid = 1 AND ' . $db->quoteInto('mailboxid IN (?)', [$team, $private]));
$db->query('DELETE FROM mailsuggest WHERE ' . $db->quoteInto('mailmessageid IN (?)', $all));
echo "PASS: $checks counter-case and transferability checks\n";
