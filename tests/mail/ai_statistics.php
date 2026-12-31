<?php

// The statistics of the AI hints and reply suggestions (VM-195): old and new hints, the kinds of response, the messages
// without a result by cause (Mail_Model_Inbox::statistics()), the suggestions and why the others have none
// (Mail_Service_Suggest::statistics()), on admin/ai (Admin_Service_Ai::state(): shared mailboxes by name, personal ones
// together, the company) and on the mailbox page (Mail_Model_Inbox::aiStatistics(): members only, only their own
// suggestions). Per message the grouped reason equals the reason of the message page (unprepared()) for every countable
// case, shared and personal; other tenants and mailboxes are never counted; the failed calls without a stored cause close
// the gap of the reasons table. Synthetic data of tenants 191-193, left for tests/mail/ai_statistics_flow.py; no model is called.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }

// --- Tenants, accounts, mailboxes ----------------------------------------------------------------------------------------
// Tenant 191: 19101 edits and sends from "Vertrieb", 19102 edits without sending, 19103 reads, 19105 owns "Privat 19105", 19106
// administrates the company without membership. Tenant 192 (19201) is another company; tenant 193 (19301) has no mail at all.
$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$ago = static fn(int $seconds): string => gmdate('Y-m-d H:i:s', time() - $seconds);
foreach ([191 => 'Statistik GmbH', 192 => 'Fremd GmbH', 193 => 'Leer GmbH'] as $client => $name) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, 0, ?, 1)', [$client, $name]);
foreach ([19101 => [191, 0], 19102 => [191, 0], 19103 => [191, 0], 19105 => [191, 0], 19106 => [191, 1], 19201 => [192, 1], 19301 => [193, 1]] as $id => [$client, $admin]) {
	$db->insert('user', ['id' => $id, 'name' => 'Statistik ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
}
$sender = static function (int $client, string $name, string $address, string $type, ?int $owner = null) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => $client, 'name' => $name, 'address' => $address, 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'created' => $now, 'sendmode' => 'own',
		'sendaddress' => $address, 'sendername' => $name, 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => $address]
		+ ($type === 'personal' ? ['imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => $address] : []));
	$id = (int)$db->lastInsertId();
	$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$id]), 'synthetic-' . bin2hex(random_bytes(6)))], ['id = ?' => $id]);
	return $id;
};
$sales = $sender(191, 'Vertrieb', 'vertrieb@statistik.test', 'shared');
foreach ([19101 => [1, 1], 19102 => [1, 0], 19103 => [0, 0]] as $user => [$canWork, $canSend]) $db->insert('mailboxuser', ['clientid' => 191, 'mailboxid' => $sales, 'userid' => $user, 'canwork' => $canWork, 'cansend' => $canSend, 'created' => $now]);
$db->insert('mailbox', ['clientid' => 191, 'name' => 'Service 2', 'address' => 'service@statistik.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now]);
$service = (int)$db->lastInsertId();
$db->insert('mailboxuser', ['clientid' => 191, 'mailboxid' => $service, 'userid' => 19101, 'canwork' => 1, 'cansend' => 0, 'created' => $now]);
$private = $sender(191, 'Privat 19105', 'privat191105@statistik.test', 'personal', 19105);
$db->insert('mailboxuser', ['clientid' => 191, 'mailboxid' => $private, 'userid' => 19105, 'canwork' => 0, 'created' => $now]);
// Hints of the personal mailbox released by its owner; sending from it needs the permission to write to contacts.
$db->insert('mailboxlog', ['clientid' => 191, 'mailboxid' => $private, 'action' => 'ai_manual', 'actor' => 19105, 'created' => $ago(4 * 86400)]);
$db->insert('permission', ['userid' => 19105, 'clientid' => 191, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view', 'add', 'edit']])]);
$db->insert('mailbox', ['clientid' => 192, 'name' => 'Fremdes Postfach', 'address' => 'info@fremd.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now]);
$foreign = (int)$db->lastInsertId();
// The AI access of tenant 191 (a sealed synthetic key, never sent) with the reply preparation of the company still off;
// "Vertrieb" prepares replies since three hours.
$db->insert('mailaiaccess', ['clientid' => 191, 'enabled' => 1, 'dailylimit' => 50, 'credential' => DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(191), 'statistik-' . bin2hex(random_bytes(12))),
	'created' => $now, 'modified' => $now, 'modifiedby' => 19106]);
$db->update('mailbox', ['autosuggest' => 1], ['id = ?' => $sales]);
$db->insert('mailboxlog', ['clientid' => 191, 'mailboxid' => $sales, 'action' => 'reply_on', 'actor' => 19106, 'created' => $ago(3 * 3600)]);
Mail_Service_Ai::reset();

$counter = 0;
$import = static function (int $client, int $mailbox, string $subject, string $from = 'einkauf@kunde.test', string $headers = '') use ($db, &$counter): int {
	$counter++;
	$raw = "From: Kunde <$from>\r\nTo: <vertrieb@statistik.test>\r\nSubject: $subject\r\nMessage-ID: <statistik-$counter@kunde.test>\r\n{$headers}Date: " . gmdate('D, d M Y H:i:s +0000', time() - 7200)
		. "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nBitte um Rückmeldung zu $subject.\r\n";
	return (new Mail_Service_Import($db))->import($client, $mailbox, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 9100 + $counter, 'arrival' => true, 'seen' => false])['id'];
};
// A stored AI result of the current message version: version 5 with its kinds of response, or an earlier version without.
$result = static function (int $id, array $values = []) use ($db, $ago): void {
	$m = $db->fetchRow('SELECT clientid, mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$id]);
	$at = $values['checked'] ?? $ago(3600);
	$version = $values['version'] ?? 5;
	$reply = $values['reply'] ?? 'ja';
	unset($values['checked']);
	$db->insert('mailai', $values + ['clientid' => (int)$m['clientid'], 'mailboxid' => (int)$m['mailboxid'], 'mailmessageid' => $id, 'rawsha256' => $m['rawsha256'], 'origin' => 'auto', 'state' => 'done',
		'category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => $reply, 'replykind' => $version >= 5 ? ($reply === 'ja' ? 'schriftlich' : '') : null, 'version' => $version,
		'summary' => 'Bittet um ein Angebot.', 'created' => $at, 'requested' => $at, 'finished' => $at, 'checked' => $at]);
};
$work = static function (int $user, int $id, string $action) use ($db): void {
	mailActor($user, 191);
	(new Mail_Model_Inbox())->work($id, $action, (int)$db->fetchOne('SELECT workrevision FROM mailmessage WHERE id = ?', [$id]));
};
$follow = static function (int $id, string $need) use ($db, $now): void {
	$m = $db->fetchRow('SELECT clientid, mailboxid FROM mailmessage WHERE id = ?', [$id]);
	$db->insert('mailfollow', ['clientid' => (int)$m['clientid'], 'mailboxid' => (int)$m['mailboxid'], 'mailmessageid' => $id, 'userid' => 0, 'need' => $need, 'changedby' => 19101, 'changed' => $now]);
};
$suggestion = static function (int $id, int $user, string $state, array $values = []) use ($db, $now): void {
	$m = $db->fetchRow('SELECT clientid, mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$id]);
	$db->insert('mailsuggest', $values + ['clientid' => (int)$m['clientid'], 'mailboxid' => (int)$m['mailboxid'], 'mailmessageid' => $id, 'userid' => $user, 'rawsha256' => $m['rawsha256'], 'tone' => 'standard',
		'state' => $state, 'requested' => $now, 'finished' => $now] + ($state === 'done' ? ['text' => 'Guten Tag, vielen Dank.'] : []));
};
$taken = static function (string $subject, array $values = [], string $from = 'einkauf@kunde.test') use ($import, $result, $work, $sales): int {
	$id = $import(191, $sales, $subject, $from);
	$result($id, $values);
	$work(19101, $id, 'take');
	return $id;
};

// --- Every countable case of "Vertrieb" and of the personal mailbox ------------------------------------------------------
$case = [];
$case['ready'] = $taken('Bereit');
$suggestion($case['ready'], 19101, 'done', ['origin' => 'assign']);
$case['draft'] = $taken('Im Entwurf');
$suggestion($case['draft'], 19101, 'done', ['draftid' => 999999]);
$case['taken'] = $taken('Kollegin');
$suggestion($case['taken'], 19102, 'done');
$case['failed'] = $taken('Fehlgeschlagen');
$suggestion($case['failed'], 19101, 'failed', ['error' => 'timeout']);
$case['unchecked'] = $import(191, $sales, 'Ungeprüft');
$follow($case['unchecked'], 'reply');
$work(19101, $case['unchecked'], 'take');
$case['noreply'] = $taken('Keine Antwort', ['reply' => 'nein']);
$follow($case['noreply'], 'reply');
$case['kind'] = $taken('Rückruf', ['replykind' => 'rueckruf']);
$case['advert'] = $taken('Werbung', ['category' => 'Werbung']);
$case['decided'] = $taken('Intern');
$follow($case['decided'], 'internal');
$case['own'] = $taken('Eigene Adresse', [], 'vertrieb@statistik.test');
$case['mass'] = $taken('Liste');
$db->update('mailmessage', ['bulkkind' => 'list'], ['id = ?' => $case['mass']]);
$case['done'] = $taken('Erledigt');
$work(19101, $case['done'], 'done');
$case['answered'] = $taken('Beantwortet');
$import(191, $sales, 'AW: Beantwortet', 'vertrieb@statistik.test', 'In-Reply-To: <statistik-' . $counter . "@kunde.test>\r\n");
$case['nobody'] = $import(191, $sales, 'Nicht übernommen');
$result($case['nobody']);
$case['rights'] = $import(191, $sales, 'Ohne Senderecht');
$result($case['rights']);
$work(19102, $case['rights'], 'take');
$case['old'] = $taken('Alt', ['checked' => $ago(2 * 86400)]);
$db->update('mailmessage', ['workchanged' => $ago(2 * 86400)], ['id = ?' => $case['old']]);
$case['before'] = $taken('Vorher', ['checked' => $ago(4 * 3600)]);
$db->update('mailmessage', ['workchanged' => $ago(4 * 3600)], ['id = ?' => $case['before']]);
$case['earlier'] = $taken('Frühere Fassung');
$suggestion($case['earlier'], 19101, 'done', ['rawsha256' => str_repeat('f', 64)]);
$case['dropped'] = $taken('Abgebrochen');
$suggestion($case['dropped'], 19101, 'discarded', ['origin' => 'assign', 'error' => 'denied']);
$case['pending'] = $taken('Alles erfüllt');
$case['version4'] = $taken('Ältere Prüfung', ['version' => 4]);
$case['personal'] = $import(191, $private, 'Privat Anfrage');
$result($case['personal']);
$case['personaldone'] = $import(191, $private, 'Privat erledigt');
$result($case['personaldone']);
$db->update('mailmessage', ['mark' => 'done'], ['id = ?' => $case['personaldone']]);

// Why the message page shows no prepared reply (Mail_Service_Suggest::state()); 'none' where the user may not request one.
$why = static function (int $user, int $id): ?string {
	mailActor($user, 191);
	$state = (new Mail_Service_Suggest())->state((new Mail_Model_Inbox())->message($id));
	return $state === null ? 'none' : $state['unprepared'];
};
$grouped = static fn(array $ids) => Mail_Service_Suggest::statisticReasons($db, 191, $ids);
// The company switched off: off, on the message page too; then on since three hours.
check($grouped([$case['pending']]) === [$case['pending'] => 'r.off'] && $why(19101, $case['pending']) === 'off', 'Preparation of the company off: off in both');
$db->update('mailaiaccess', ['autosuggest' => 1], ['clientid = ?' => 191]);
$db->insert('mailaiaccesslog', ['clientid' => 191, 'action' => 'autosuggest_on', 'actor' => 19106, 'created' => $ago(3 * 3600)]);
Mail_Service_Ai::reset();
// The personal mailbox does not prepare yet: mailbox, as on the page of its owner.
check($grouped([$case['personal']]) === [$case['personal'] => 'r.mailbox'] && $why(19105, $case['personal']) === 'mailbox', 'Personal mailbox without preparation: mailbox in both');
$db->update('mailbox', ['autosuggest' => 1], ['id = ?' => $private]);
$db->insert('mailboxlog', ['clientid' => 191, 'mailboxid' => $private, 'action' => 'reply_on', 'actor' => 19105, 'created' => $ago(3 * 3600)]);

// Per message: the grouped reason (for the person the reply is prepared for) and the one of the message page. A
// suggestion of the current version counts as prepared ('taken' on the page of a colleague); 'rights' is a condition of
// candidates() under which the page offers no request at all; 'pending' has all conditions met (being prepared).
$expected = ['ready' => ['p.ready', 19101, null], 'draft' => ['p.draft', 19101, null], 'taken' => ['p.ready', 19101, 'taken'], 'failed' => ['p.failed', 19101, null],
	'unchecked' => ['r.unchecked', 19101, 'unchecked'], 'noreply' => ['r.noreply', 19101, 'noreply'], 'kind' => ['r.kind', 19101, 'kind'], 'advert' => ['r.advert', 19101, 'advert'],
	'decided' => ['r.decided', 19101, 'decided'], 'own' => ['r.own', 19101, 'own'], 'mass' => ['r.mass', 19101, 'mass'], 'done' => ['r.done', 19101, 'done'], 'answered' => ['r.answered', 19101, 'answered'],
	'nobody' => ['r.nobody', 19101, 'nobody'], 'rights' => ['r.rights', 19102, 'none'], 'old' => ['r.old', 19101, 'old'], 'before' => ['r.before', 19101, 'before'], 'earlier' => ['r.earlier', 19101, 'earlier'],
	'dropped' => ['r.dropped', 19101, 'dropped'], 'pending' => ['r.pending', 19101, null], 'version4' => ['r.pending', 19101, null], 'personal' => ['r.pending', 19105, null], 'personaldone' => ['r.done', 19105, 'done']];
$reasons = $grouped(array_values($case));
foreach ($expected as $name => [$sql, $user, $page]) {
	check(($reasons[$case[$name]] ?? 'missing') === $sql, "$name: grouped reason {$sql}, got " . ($reasons[$case[$name]] ?? 'missing'));
	check($why($user, $case[$name]) === $page, "$name: reason of the message page " . var_export($page, true) . ', got ' . var_export($why($user, $case[$name]), true));
}
check(count($reasons) === count($expected), 'Messages that expect no reply are not counted (the answer of our own address)');
// Every reason the statistics count occurs in a case, apart from the switches (checked above) and the furthest states.
check(!array_diff(Mail_Service_Suggest::STATISTIC_REASONS, ['off', 'mailbox'], array_map(static fn(string $code) => substr($code, 2), array_column($expected, 0))), 'Every countable reason compared');

// --- The numbers of a mailbox ------------------------------------------------------------------------------------------
$statistics = Mail_Service_Suggest::statistics($db, 191, [$sales]);
$codes = array_fill_keys(Mail_Service_Suggest::STATISTIC_REASONS, 1);
check($statistics[$sales]['expected'] === 21 && $statistics[$sales]['prepared'] === ['preparing' => 0, 'ready' => 2, 'draft' => 1, 'failed' => 1]
	&& $statistics[$sales]['reasons'] == ['off' => 0, 'mailbox' => 0, 'pending' => 2] + $codes && $statistics[$sales]['suggestionfailures']['service'] === 1 && array_sum($statistics[$sales]['suggestionfailures']) === 1,
	'Vertrieb: 21 replies expected, 4 with a suggestion by their furthest state, 17 by reason, one failed suggestion: ' . json_encode($statistics[$sales]));
check(Mail_Service_Suggest::statistics($db, 191, [$private])[$private]['expected'] === 2 && Mail_Service_Suggest::statistics($db, 191, [$private])[$private]['reasons']['done'] === 1, 'Personal mailbox counted on its own');
// "Service 2": a known mix of results by version (a later one counts as new), kind, origin and failure.
$mix = [[['version' => 4]], [['version' => 4, 'reply' => 'nein']], [['origin' => 'auto']], [['origin' => 'manual', 'replykind' => 'rueckruf,schriftlich']], [['origin' => 'bulk', 'reply' => 'nein']], [['origin' => 'select', 'version' => 6]],
	[['state' => 'queued', 'checked' => null]], [['state' => 'failed', 'error' => 'timeout', 'checked' => null]], [['state' => 'failed', 'error' => 'invalid', 'checked' => null]],
	[['state' => 'failed', 'error' => 'refused', 'checked' => null]], [['state' => 'failed', 'error' => 'internal', 'checked' => null]], [['state' => 'failed', 'error' => null, 'checked' => null]],
	[['state' => 'manual', 'error' => 'credentials', 'checked' => null]]];
foreach ($mix as $index => [$values]) {
	$id = $import(191, $service, 'Mischung ' . $index);
	if (array_key_exists('checked', $values) && $values['checked'] === null) {
		$m = $db->fetchRow('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$id]);
		$db->insert('mailai', ['clientid' => 191, 'mailboxid' => $service, 'mailmessageid' => $id, 'rawsha256' => $m['rawsha256'], 'origin' => 'auto', 'state' => $values['state'], 'error' => $values['error'] ?? null,
			'created' => $now, 'requested' => $now]);
	} else $result($id, $values);
}
$profiler = $db->getProfiler();
$profiler->setEnabled(true);
$profiler->clear();
$hints = Mail_Model_Inbox::statistics($db, 191, [$service, $sales]);
check(count($profiler->getQueryProfiles(Zend_Db_Profiler::SELECT) ?: []) === 1, 'Hints of all mailboxes in one query');
$profiler->clear();
Mail_Service_Suggest::statistics($db, 191, [$service, $sales]);
$admin = count($profiler->getQueryProfiles(Zend_Db_Profiler::SELECT) ?: []);
$profiler->clear();
Mail_Service_Suggest::statistics($db, 191, [$service, $sales], 19101);
$own = count($profiler->getQueryProfiles(Zend_Db_Profiler::SELECT) ?: []);
$profiler->setEnabled(false);
check($admin === 2 && $own === 2, "Suggestions in two grouped queries each ($admin, $own)");
check($hints[$service] === ['old' => 2, 'new' => 4, 'open' => 1, 'origins' => ['auto' => 1, 'manual' => 1, 'select' => 1, 'bulk' => 1],
	'kinds' => ['handlung' => 0, 'intern' => 0, 'rueckruf' => 1, 'schriftlich' => 3, 'none' => 1], 'needing' => 3,
	'failures' => ['service' => 1, 'access' => 0, 'answer' => 1, 'message' => 1, 'other' => 1, 'manual' => 1, 'unknown' => 1]],
	'Service 2: old and new hints, kinds counted per kind and messages once, every message without a result by cause: ' . json_encode($hints[$service]));
check($hints[$sales]['old'] === 1 && $hints[$sales]['new'] === 19 && $hints[$sales]['kinds']['rueckruf'] === 1 && $hints[$sales]['kinds']['none'] === 1 && $hints[$sales]['needing'] === 18, 'Vertrieb: the earlier version is an old hint: ' . json_encode($hints[$sales]));

// --- Other tenants and mailboxes ---------------------------------------------------------------------------------------
$alien = $import(192, $foreign, 'Fremde Anfrage');
$result($alien);
$zero = Mail_Model_Inbox::statistics($db, 191, [$foreign])[$foreign];
check($zero['old'] + $zero['new'] + $zero['open'] + array_sum($zero['failures']) === 0 && Mail_Service_Suggest::statistics($db, 191, [$foreign])[$foreign]['expected'] === 0
	&& Mail_Model_Inbox::statistics($db, 192, [$sales])[$sales]['new'] === 0 && Mail_Service_Suggest::statistics($db, 192, [$sales])[$sales]['expected'] === 0
	&& Mail_Service_Suggest::statisticReasons($db, 191, [$alien]) === [] && Mail_Service_Suggest::statisticReasons($db, 192, [$case['pending']]) === [], 'Another tenant\'s mailbox never counts, whichever ids are asked for');

// --- The mailbox page: members only, only their own suggestions --------------------------------------------------------
// A user without mail access is refused before (MAIL_DENIED): no statistics either.
$page = static function (int $user, int $mailbox, int $client = 191): ?array {
	mailActor($user, $client);
	try { $inbox = new Mail_Model_Inbox(); } catch (RuntimeException $e) { if ($e->getMessage() !== 'MAIL_DENIED') throw $e; return null; }
	return $inbox->aiStatistics($mailbox);
};
$editor = $page(19101, $sales);
check($editor !== null && $editor['prepared'] === ['preparing' => 0, 'ready' => 1, 'draft' => 1, 'failed' => 1] && $editor['suggestionfailures']['service'] === 1
	&& !isset($editor['expected']) && !isset($editor['reasons']) && $editor['new'] === 19, 'Editor: hints of the mailbox and only the own suggestions, no reasons: ' . json_encode($editor['prepared']));
check($page(19102, $sales)['prepared'] === ['preparing' => 0, 'ready' => 1, 'draft' => 0, 'failed' => 0] && array_sum($page(19103, $sales)['prepared']) === 0 && $page(19103, $sales)['new'] === 19,
	'A colleague sees only the own suggestion, a reader none, both the hints of the mailbox');
check($page(19105, $sales) === null && $page(19106, $sales) === null && $page(19201, $sales, 192) === null && $page(19201, $foreign, 191) === null && $page(19101, $private) === null && $page(19105, $private)['new'] === 2,
	'Not for non-members, the administrator without membership, another tenant or another one\'s personal mailbox; the owner sees it');
// The gate of the hints themselves (bulkMailboxes(), as for aiStatus()): with the hints of the mailbox off, or the release
// of the owner of a personal mailbox no longer the latest change, its members get no statistics either.
$db->update('mailbox', ['aimode' => 'off'], ['clientid = ?' => 191, 'id = ?' => $sales]);
check($page(19101, $sales) === null && $page(19103, $sales) === null, 'Hints of the mailbox off: no statistics for its members');
$db->update('mailbox', ['aimode' => 'manual'], ['clientid = ?' => 191, 'id = ?' => $sales]);
$db->insert('mailboxlog', ['clientid' => 191, 'mailboxid' => $private, 'action' => 'ai_manual', 'actor' => 19106, 'created' => $now]);
$later = (int)$db->lastInsertId();
check($page(19105, $private) === null, 'The release of the owner no longer the latest change: no statistics of the personal mailbox');
$db->delete('mailboxlog', ['clientid = ?' => 191, 'id = ?' => $later]);
check($page(19101, $sales)['new'] === 19 && $page(19105, $private)['new'] === 2, 'Counted again once the hints are on and released');

// --- admin/ai: shared mailboxes by name, personal ones together, the company -------------------------------------------
$db->query('INSERT INTO mailaiusage (clientid, day, calls, failures) VALUES (191, ?, 9, 5) ON DUPLICATE KEY UPDATE calls = 9, failures = 5', [gmdate('Y-m-d')]);
$db->query("INSERT INTO mailaifailure (clientid, day, error, detail, count) VALUES (191, ?, 'timeout', '', 2), (191, ?, 'invalid', 'length', 1)", [gmdate('Y-m-d'), gmdate('Y-m-d')]);
mailActor(19101, 191);
check(Admin_Service_Ai::current() === null, 'Only administrators see the statistics of the company');
mailActor(19106, 191, 1);
check(Admin_Service_Ai::current()->state()['statistics'] === null, 'admin/ai counts nothing unless asked for');
$state = Admin_Service_Ai::current()->state(true);
$rows = $state['statistics']['rows'];
$sum = static function (?array $total, array $values) use (&$sum): array { foreach ($values as $key => $value) $total[$key] = is_array($value) ? $sum($total[$key] ?? null, $value) : ($total[$key] ?? 0) + $value; return $total; };
check(array_column($rows, 'name') === ['Service 2', 'Vertrieb', null] && $rows[2]['personal'] === 1 && $rows[1]['figures']['expected'] === 21 && $rows[2]['figures']['new'] === 2,
	'Shared mailboxes by name, the personal ones as one row with their number: ' . json_encode(array_column($rows, 'name')));
check($state['statistics']['total'] === array_reduce(array_column($rows, 'figures'), $sum) && !str_contains(json_encode($state['statistics']), 'Privat') && !str_contains(json_encode($state['statistics']), 'Fremd'),
	'The company is the sum of its rows; no name of a personal mailbox or of another tenant');
check($state['unrecorded'] === ['today' => 2, 'month' => 2] && array_sum($state['reasons']['today']) + $state['unrecorded']['today'] === 5, 'Failed calls without a stored cause close the gap to the counted ones');
mailActor(19301, 193, 1);
check(Admin_Service_Ai::current()->state(true)['statistics'] === ['rows' => [], 'total' => null, 'timeout' => false] && Mail_Model_Inbox::statistics($db, 193, []) === [], 'Nothing counted: no statistics');

// --- Past the time of the request: nothing counted, no partial numbers -------------------------------------------------
// Without time left no query is sent; a query that waits beyond it is stopped by the server; other errors stay errors.
$timedOut = static function (callable $count): bool { try { $count(); } catch (DomainException $exception) { return $exception->getMessage() === 'MAIL_AI_STATISTICS_TIMEOUT'; } return false; };
$profiler->setEnabled(true);
$profiler->clear();
check($timedOut(static fn() => Mail_Model_Inbox::statistics($db, 191, [$sales], microtime(true) + 0.2)) && !$profiler->getQueryProfiles(null, true), 'No time left: no query, timeout');
$profiler->setEnabled(false);
$failed = null;
try { Mail_Model_Inbox::statisticsQuery($db, 'SELECT nothing FROM mailai', [], microtime(true) + 5); } catch (Exception $exception) { $failed = $exception; }
check($failed instanceof Zend_Db_Statement_Exception, 'Another error of a query is no timeout: ' . ($failed ? get_class($failed) : 'none'));
check(Mail_Model_Inbox::statisticsUntil() - microtime(true) <= Mail_Model_Inbox::STATISTIC_SECONDS + 0.1, 'At most ' . Mail_Model_Inbox::STATISTIC_SECONDS . ' seconds');
$limit = ini_get('max_execution_time');
set_time_limit(4);
check(abs(Mail_Model_Inbox::statisticsUntil() - microtime(true) - 1) < 0.1, 'A time limit of 4 seconds leaves 1 second for the statistics');
set_time_limit((int)$limit);
// Another connection holds the suggestions (a long write or a slow server): the hints are counted, the suggestions are not
// within the time left, and the pages get nothing at all of the statistics.
$holder = new (get_class($db))($db->getConfig());
$holder->query('LOCK TABLES mailsuggest WRITE');
$started = microtime(true);
check($timedOut(static fn() => Mail_Service_Suggest::statistics($db, 191, [$sales], null, microtime(true) + 1)) && microtime(true) - $started < 3, 'A query waiting beyond the time left is stopped: ' . round(microtime(true) - $started, 1) . ' s');
mailActor(19101, 191);
check($timedOut(static fn() => (new Mail_Model_Inbox())->aiStatistics($sales, microtime(true) + 1)), 'Mailbox page: timeout, no numbers');
mailActor(19106, 191, 1);
$started = microtime(true);
set_time_limit(6);
check(Admin_Service_Ai::current()->state(true)['statistics'] === ['rows' => [], 'total' => null, 'timeout' => true] && microtime(true) - $started < 4, 'admin/ai: timeout, no rows and no total: ' . round(microtime(true) - $started, 1) . ' s');
set_time_limit((int)$limit);
$holder->query('UNLOCK TABLES');
$holder->closeConnection();
check(Admin_Service_Ai::current()->state(true)['statistics']['timeout'] === false, 'Counted again once the suggestions are free');

// The data stays for tests/mail/ai_statistics_flow.py, without anything for the background checks of later suites: the
// open check is dropped, and the own access of tenant 191 with its log leaves the fixture (tests/mail/ai_api.py expects
// none of any tenant); the flow puts both back from ai-statistics-access.json for its own pages and removes them again.
file_put_contents(getenv('DEWAWI_MAIL_TEST') . '/ai-statistics-access.json', json_encode(['access' => $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 191'),
	'log' => $db->fetchAll('SELECT clientid, action, actor, created FROM mailaiaccesslog WHERE clientid = 191 ORDER BY id')], JSON_THROW_ON_ERROR));
$db->delete('mailaiaccesslog', ['clientid = ?' => 191]);
$db->delete('mailaiaccess', ['clientid = ?' => 191]);
$db->update('mailai', ['state' => 'discarded', 'error' => 'stopped', 'finished' => $now], ['clientid = ?' => 191, "state IN ('queued', 'waiting')"]);
echo "PASS: $checks checks of the AI statistics (old and new hints, kinds, suggestions and reasons per message as on the message page, causes, rights, tenants)\n";
