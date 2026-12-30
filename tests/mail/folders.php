<?php

// Folder structure and the retrieval of further folders: discovery (hierarchy, standard folders, modified UTF-7, special and
// manipulated names, \Noselect, subscriptions), the default choice of retrieved folders, identities per location, moves,
// renamed and removed folders, faulty folder lists, UIDVALIDITY changes per folder, refused folders, read states outside the
// INBOX, shared mailboxes with released folders, account changes proven by other folders, priorities and large structures.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/imap_helpers.php';
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e instanceof DomainException ? $e->getMessage() : $e->getMessage() . '/' . $e->getCode(); } }
$db = Mail_Model_Database::adapter();
$ports = $fixture['ports'];
$accounts = $fixture['accounts'];
$now = gmdate('Y-m-d H:i:s');
// 61 owns personal mailboxes, 62 and 63 are members of a shared one, 64 belongs to tenant 2, 65 administrates tenant 1.
foreach ([61 => [1, 0], 62 => [1, 0], 63 => [1, 0], 64 => [2, 0], 65 => [1, 1]] as $id => [$client, $admin]) {
	$db->insert('user', ['id' => $id, 'name' => 'Folder user ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
}
$mailbox = static function (int $client, string $account, array $values, array $members) use ($db, $now, $ports, $accounts): int {
	$db->insert('mailbox', $values + ['clientid' => $client, 'name' => ucfirst($account), 'address' => $account . '-' . bin2hex(random_bytes(3)) . '@mail.test', 'created' => $now, 'type' => 'shared',
		'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls', 'imapuser' => $accounts[$account]['user'], 'credentialsource' => 'imap', 'syncenabled' => 1]);
	$id = (int)$db->lastInsertId();
	$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, $client, $id, $accounts[$account]['password']), ['id = ?' => $id]);
	$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$id]);
	$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row, 'imap', Mail_Service_Account::own($row))], ['id = ?' => $id]);
	foreach ($members as $user) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $id, 'userid' => $user, 'created' => $now]);
	return $id;
};
$protocol = static fn() => imapControl(['op' => 'state']);
// Every command must be on the allowlist: reading, opening listed folders (SELECT only to write \Seen) and \Seen on given UIDs.
$unsafe = [];
$log = [];
$run = static function (int $id, int $client = 1, array $limits = []) use ($db, $protocol, &$unsafe, &$log): array {
	imapControl(['op' => 'reset']);
	$result = (new Mail_Service_Sync($db, $limits))->run($client, $id, microtime(true) + 60);
	$state = $protocol();
	$log = array_values(array_map(static fn($entry) => $entry['command'], array_filter($state['log'], static fn($entry) => $entry['listener'] === 'main')));
	foreach ($log as $command) {
		if (!preg_match('/^(CAPABILITY|AUTHENTICATE \[redacted\]|LOGIN \[redacted\]|(EXAMINE|SELECT) "(?:[^"\\\\]|\\\\["\\\\])+"( \(CONDSTORE\))?|(LIST|LSUB) "" "\*"|UID SEARCH (ALL|UNSEEN|DELETED|UID [0-9]+:\*)'
			. '|UID FETCH [0-9,]+ \((UID|RFC822\.SIZE|FLAGS|INTERNALDATE|BODY\.PEEK\[\])( (UID|RFC822\.SIZE|FLAGS|INTERNALDATE|BODY\.PEEK\[\]))*\)|UID STORE [0-9]+(,[0-9]+)* [+-]FLAGS\.SILENT \(\\\\Seen\)|LOGOUT|NOOP)$/D', $command)) $unsafe[] = $command;
	}
	array_push($unsafe, ...array_column($state['violations'], 'command'));
	return $result;
};
$stores = static fn() => array_values(array_map(static fn($store) => [$store['folder'], $store['mode'], $store['uids']], array_filter($protocol()['stores'], static fn($store) => $store['listener'] === 'main')));
$request = static fn(int $box) => $db->update('mailbox', ['syncrequested' => gmdate('Y-m-d H:i:s'), 'nextattempt' => null], ['id = ?' => $box]);
$folderRow = static fn(int $box, string $name) => $db->fetchRow('SELECT * FROM mailfolder WHERE mailboxid = ? AND name = ?', [$box, $name]) ?: null;
$stored = static fn(int $box, ?string $name) => $db->fetchAll('SELECT id, folder, uidvalidity, uid, subject, rawsha256, rawpath, serverremoved FROM mailmessage WHERE mailboxid = ? AND folder <=> ? ORDER BY uid, id', [$box, $name]);
$bySubject = static fn(int $box, string $subject) => $db->fetchRow('SELECT id, folder, uidvalidity, uid, serverremoved FROM mailmessage WHERE mailboxid = ? AND subject = ? ORDER BY id DESC', [$box, $subject]) ?: null;
$count = static fn(int $box) => (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$box]);
$add = static fn(string $account, string $folder, string $subject, array $extra = []) => imapControl(['op' => 'add', 'mailbox' => $account, 'folder' => $folder, 'data' => imapMessage($subject)] + $extra)['uid'];
$list = static fn(string $account, array $items, string $delimiter = '/') => imapControl(['op' => 'folders', 'mailbox' => $account, 'delimiter' => $delimiter, 'folders' => $items]);
$inbox = static function (int $user, int $client = 1): Mail_Model_Inbox { mailActor($user, $client); return new Mail_Model_Inbox(); };
$service = static function (int $user, int $client = 1): Mail_Service_Mailbox { mailActor($user, $client, $user === 65 ? 1 : 0); return new Mail_Service_Mailbox(); };
$entry = static fn(int $id, int $user) => $db->fetchRow('SELECT seen, serverstate FROM mailmessageuser WHERE mailmessageid = ? AND userid = ?', [$id, $user]) ?: null;
$label = static fn(array $folder) => Mail_Service_Folders::label($folder, static fn($key) => $key);

// --- Folder list parsing: roles, names, hierarchy and limits (no server needed) ---
$item = static fn(string $name, array $attributes = [], ?string $delimiter = '/') => ['name' => $name, 'delimiter' => $delimiter, 'attributes' => array_map('strtolower', $attributes)];
$parsed = Mail_Service_Folders::parse([$item('inbox'), $item('Gesendet'), $item('Entw&APw-rfe'), $item('Papierkorb'), $item('Spam'), $item('Archiv'), $item('Projekte/Sent'), $item('Sent Items'),
	$item('Gelöschte Elemente'), $item(str_repeat('x', 256)), $item("Bad\x01"), $item('Ok', [], "\x80")], null);
$roles = array_map(static fn($folder) => $folder['role'], $parsed['folders']);
check($parsed['complete'] && $parsed['unsupported'] === 4 && isset($parsed['folders']['INBOX']) && !isset($parsed['folders']['inbox']), 'INBOX normalized, 8-bit, control, overlong and odd delimiters left out, never shortened');
check($roles['Entw&APw-rfe'] === 'drafts' && $roles['Papierkorb'] === 'trash' && $roles['Spam'] === 'junk' && $roles['Archiv'] === 'archive', 'German names recognized without SPECIAL-USE: ' . json_encode($roles));
check($roles['Gesendet'] === null && $roles['Sent Items'] === null && $roles['Projekte/Sent'] === null, 'Two sent candidates are ambiguous and stay regular folders; nested names never count');
$special = Mail_Service_Folders::parse([$item('INBOX'), $item('Gesendet'), $item('Ausgang', ['\\Sent']), $item('Alles', ['\\All', '\\Noselect']), $item('Wichtig', ['\\Flagged'])], null)['folders'];
check($special['Ausgang']['role'] === 'sent' && $special['Ausgang']['specialuse'] === 1 && $special['Gesendet']['role'] === null && $special['Alles']['role'] === 'all' && $special['Alles']['selectable'] === 0,
	'SPECIAL-USE wins over names, independent of language; \\Noselect recorded');
check($label($special['Ausgang']) === 'MAIL_FOLDER_SENT' && $label(['name' => 'Archiv', 'role' => 'archive', 'specialuse' => 0, 'pathdelimiter' => '/']) === 'Archiv', 'Declared roles translated, name-recognized folders keep their own name');
check($label(['name' => 'Projekte/K&APY-ln', 'role' => null, 'pathdelimiter' => '/']) === 'Köln' && Mail_Service_Folders::path(['name' => '&ZeVnLIqe-/K&APY-ln', 'pathdelimiter' => '/']) === '日本語 / Köln'
	&& $label(['name' => 'Bad&-Name&AAA', 'role' => null, 'pathdelimiter' => null]) === 'Bad&-Name&AAA', 'Modified UTF-7 decoded for display, invalid sequences shown as listed');
$subscribed = Mail_Service_Folders::parse([$item('INBOX'), $item('A'), $item('B')], [$item('A')])['folders'];
$unused = Mail_Service_Folders::parse([$item('INBOX'), $item('A'), $item('B')], [$item('INBOX')])['folders'];
check($subscribed['A']['subscribed'] === 1 && $subscribed['B']['subscribed'] === 0 && $subscribed['INBOX']['subscribed'] === 1 && $unused['B']['subscribed'] === 1, 'Subscriptions apply only where the server uses them');
$many = [$item('Zeta')];
for ($i = 0; $i < Mail_Service_Folders::MAX_FOLDERS + 50; $i++) $many[] = $item('Ordner/' . $i);
$many[] = $item('INBOX');
$cut = Mail_Service_Folders::parse($many, null);
check(!$cut['complete'] && count($cut['folders']) === Mail_Service_Folders::MAX_FOLDERS && isset($cut['folders']['INBOX']), 'Overlong folder list cut, INBOX kept, counted as incomplete');
// The folders with a role lie deep in the alphabet behind a thousand others (VM-03): kept with their roles, declared ones
// before a name candidate as in a short list; the others by name up to the limit; INBOX first.
$deep = [$item('INBOX')];
for ($i = 1; $i <= 1200; $i++) $deep[] = $item(sprintf('Archiv/Kunde %04d', $i));
$deep = array_merge($deep, [$item('Ausgang', ['\\Sent']), $item('Gesendet'), $item('Papierkorb'), $item('Spam', ['\\Junk']), $item('Zuletzt/Entw&APw-rfe'), $item('Entw&APw-rfe'), $item('123')]);
$kept = Mail_Service_Folders::parse($deep, null);
$keptRoles = array_filter(array_column($kept['folders'], 'role', 'name'));
check(!$kept['complete'] && count($kept['folders']) === Mail_Service_Folders::MAX_FOLDERS && array_key_first($kept['folders']) === 'INBOX'
	&& $keptRoles === ['INBOX' => 'inbox', 'Ausgang' => 'sent', 'Entw&APw-rfe' => 'drafts', 'Papierkorb' => 'trash', 'Spam' => 'junk'] && !isset($kept['folders']['Gesendet'])
	&& isset($kept['folders']['123']) && isset($kept['folders']['Archiv/Kunde 0994']) && !isset($kept['folders']['Archiv/Kunde 0995']),
	'A long list keeps INBOX and every role folder (declared before a name candidate), then the others by name: ' . json_encode([count($kept['folders']), $keptRoles]));
// Up to the limit nothing changes: every folder, the same roles, complete.
$short = array_slice($deep, 0, Mail_Service_Folders::MAX_FOLDERS - 7);
array_push($short, ...array_slice($deep, -7));
$whole = Mail_Service_Folders::parse($short, null);
check($whole['complete'] && count($whole['folders']) === Mail_Service_Folders::MAX_FOLDERS && array_map('strval', array_keys($whole['folders'])) === array_map(static fn($folder) => $folder['name'] === 'inbox' ? 'INBOX' : $folder['name'], $short)
	&& array_filter(array_column($whole['folders'], 'role', 'name')) == $keptRoles, 'A list of 1,000 folders: all kept in their order with the same roles');
check(!Mail_Service_Folders::parse([$item('Archive')], null)['complete'], 'A list without the INBOX is incomplete');
$tree = Mail_Service_Folders::tree([['name' => 'Zoo', 'role' => null, 'pathdelimiter' => '/'], ['name' => 'Sent', 'role' => 'sent', 'specialuse' => 1, 'pathdelimiter' => '/'], ['name' => 'A/B/C', 'role' => null, 'pathdelimiter' => '/'],
	['name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/'], ['name' => 'INBOX/Rechnungen', 'role' => null, 'pathdelimiter' => '/'], ['name' => 'Ärger', 'role' => null, 'pathdelimiter' => '/']], new Collator('de_DE'));
check(array_column($tree, 'label') === ['INBOX', 'Sent', 'A', 'Ärger', 'Zoo'] && $tree[0]['children'][0]['folder']['name'] === 'INBOX/Rechnungen' && $tree[2]['folder'] === null
	&& $tree[2]['children'][0]['children'][0]['folder']['name'] === 'A/B/C', 'Tree: INBOX and standard folders first, nested subfolders, unlisted parents as plain entries: ' . json_encode(array_column($tree, 'label')));

// --- Discovery and the first retrieval of a personal mailbox ---
$folderList = [
	['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent', '\\HasNoChildren']], ['name' => 'Drafts', 'attributes' => ['\\Drafts']], ['name' => 'Trash', 'attributes' => ['\\Trash']],
	['name' => 'Junk', 'attributes' => ['\\Junk']], ['name' => 'Archive', 'attributes' => ['\\Archive']], ['name' => 'Projekte', 'attributes' => ['\\Noselect', '\\HasChildren']],
	['name' => 'Projekte/Kunde "A"'], ['name' => 'Projekte/K&APY-ln'], ['name' => 'Back\\slash'], ['name' => 'Literal Name', 'literal' => true], ['name' => 'Unsubscribed', 'subscribed' => false],
	['name' => 'Grüße'], ['name' => str_repeat('L', 300)], ['name' => 'INBOX/Rechnungen'], ['name' => '&ZeVnLIqe-'], ['name' => '<i>Kursiv</i>'], ['name' => 'INBOX" (CONDSTORE) x'],
];
$list('folders', $folderList);
$sentRaw = "From: Owner <folders@mail.test>\r\nTo: Kunde <kunde@mail.test>, Zweite <zweite@mail.test>\r\nSubject: Sent only\r\nMessage-ID: <sent-only@mail.test>\r\nDate: Tue, 01 Dec 2026 11:00:00 +0000\r\n\r\nOffer\r\n";
$add('folders', 'INBOX', 'Inbox one');
$add('folders', 'INBOX', 'Shared copy', ['internaldate' => '02-Dec-2026 09:00:00 +0000']);
$add('folders', 'Sent', 'Shared copy', ['internaldate' => '02-Dec-2026 09:00:00 +0000']);
imapControl(['op' => 'add', 'mailbox' => 'folders', 'folder' => 'Sent', 'data' => $sentRaw]);
foreach (['Drafts' => 'Draft one', 'Trash' => 'Trash one', 'Junk' => 'Junk one', 'Archive' => 'Archive one', 'Projekte/Kunde "A"' => 'Kunde one', 'Projekte/K&APY-ln' => 'Koeln one',
	'Back\\slash' => 'Backslash one', 'Literal Name' => 'Literal one', 'Unsubscribed' => 'Unsubscribed one', 'INBOX/Rechnungen' => 'Rechnung one', '&ZeVnLIqe-' => 'Japan one', 'INBOX" (CONDSTORE) x' => 'Quote one'] as $folder => $subject) $add('folders', $folder, $subject);
$personal = $mailbox(1, 'folders', ['type' => 'personal', 'owneruserid' => 61], [61]);
$first = $run($personal);
$names = $db->fetchCol('SELECT name FROM mailfolder WHERE mailboxid = ? ORDER BY name', [$personal]);
check($first['status'] === 'ok' && count($names) === 16 && !preg_grep('/Grüße|LLLL/', $names) && in_array('Projekte/Kunde "A"', $names, true) && in_array('Back\\slash', $names, true), 'Folders recorded exactly as listed: ' . json_encode($names));
check($folderRow($personal, 'Sent')['role'] === 'sent' && $folderRow($personal, 'Projekte')['selectable'] === '0' && $folderRow($personal, 'Unsubscribed')['subscribed'] === '0' && $folderRow($personal, 'Literal Name') !== null
	&& $folderRow($personal, 'Projekte/K&APY-ln')['pathdelimiter'] === '/', 'Roles, \\Noselect, subscription, literal names and the hierarchy separator stored');
$retrieved = $db->fetchCol('SELECT DISTINCT folder FROM mailmessage WHERE mailboxid = ? ORDER BY folder', [$personal]);
sort($retrieved, SORT_STRING);
check($retrieved === ['&ZeVnLIqe-', 'Archive', 'Back\\slash', 'INBOX', 'INBOX" (CONDSTORE) x', 'INBOX/Rechnungen', 'Literal Name', 'Projekte/K&APY-ln', 'Projekte/Kunde "A"', 'Sent'] && $first['imported'] === 12,
	'Personal: INBOX, sent, archive and subscribed folders retrieved; drafts, trash, junk and unsubscribed folders not: ' . json_encode($retrieved) . ' ' . json_encode($first));
check(in_array('EXAMINE "Projekte/Kunde \\"A\\""', $log, true) && in_array('EXAMINE "Back\\\\slash"', $log, true) && in_array('EXAMINE "INBOX\\" (CONDSTORE) x"', $log, true)
	&& !preg_grep('/^(SELECT|EXAMINE "(Drafts|Trash|Junk|Unsubscribed|Projekte)")/', $log) && $unsafe === [], 'Names quoted and escaped, read-only, nothing opened that is not retrieved: ' . json_encode($unsafe));
$copies = array_merge($stored($personal, 'INBOX'), $stored($personal, 'Sent'));
$shared = array_values(array_filter($copies, static fn($row) => $row['subject'] === 'Shared copy'));
$uidOne = array_map(static fn($row) => [$row['folder'], $row['subject']], array_filter($copies, static fn($row) => $row['uid'] === '1'));
check(array_values($uidOne) === [['INBOX', 'Inbox one'], ['Sent', 'Shared copy']], 'The same UID in two folders: two different messages');
check(count($shared) === 2 && $shared[0]['id'] !== $shared[1]['id'] && $shared[0]['rawpath'] === $shared[1]['rawpath'] && $shared[0]['rawsha256'] === $shared[1]['rawsha256'],
	'Identical message in two folders: two locations, never merged, one stored original');
check((int)$db->fetchOne('SELECT COUNT(DISTINCT sourcekey) FROM mailmessagesource WHERE mailboxid = ?', [$personal]) === $count($personal), 'Every location has its own source key');
$mailboxRow = $db->fetchRow('SELECT foldersync, folderpending, syncstatus, nextattempt FROM mailbox WHERE id = ?', [$personal]);
check($mailboxRow['foldersync'] !== null && (int)$mailboxRow['folderpending'] === 0 && $mailboxRow['syncstatus'] === 'ok' && $folderRow($personal, 'Sent')['nextattempt'] > gmdate('Y-m-d H:i:s', time() + 200),
	'Folder list time recorded, no backlog, sent folder refreshed again within its interval');
$second = $run($personal);
check($second['imported'] === 0 && !preg_grep('/^(LIST|LSUB)/', $log) && !preg_grep('/^EXAMINE "(Sent|Archive)"/', $log) && preg_grep('/^EXAMINE "INBOX"/', $log),
	'Next minute: only the INBOX, no folder list and no further folder before it is due: ' . json_encode($log));

// --- What the owner sees: folders, lists per folder, search, recipients, unread counts ---
$owner = $inbox(61);
$boxes = array_column($owner->mailboxes(), null, 'id');
$visible = array_column($owner->folders([$boxes[$personal]])[$personal], null, 'name');
check(isset($visible['Drafts'], $visible['Unsubscribed'], $visible['Projekte']) && $visible['Drafts']['state'] === 'off' && $visible['Sent']['state'] === 'ok' && $visible['Sent']['unread'] === 2
	&& $boxes[$personal]['unread'] === 2, 'Personal: every listed folder visible with its state; unread per folder; the mailbox counter is the INBOX');
// A mailbox whose retrieval is switched off (paused, or without a server) promises no retrieval for any folder (VM-a).
$paused = array_column($owner->folders([['syncenabled' => 0] + $boxes[$personal]])[$personal], 'state', 'name');
$unsynced = ['serverremoved' => null, 'name' => 'INBOX', 'syncenabled' => null, 'selectable' => 1, 'syncrequested' => null, 'failures' => 0, 'lastsync' => null, 'pendingcount' => 0];
check(array_unique(array_values($paused)) === ['paused'] && Mail_Service_Folders::state(['syncenabled' => 0, 'type' => 'shared'], $unsynced) === 'paused'
	&& Mail_Service_Folders::state(['syncenabled' => 1, 'type' => 'shared'], $unsynced) === 'waiting' && Mail_Service_Folders::state(['syncenabled' => 0, 'type' => 'shared'], ['serverremoved' => gmdate('Y-m-d H:i:s')] + $unsynced) === 'removed',
	'Retrieval switched off: no folder says that retrieval follows: ' . json_encode($paused));
$sent = $owner->folder((int)$visible['Sent']['id']);
$sentList = $owner->messages(null, 1, [], null, $sent);
$inboxList = $owner->messages($personal, 1);
$allInboxes = $owner->messages(null, 1);
check(array_column($sentList['rows'], 'subject') === ['Shared copy', 'Sent only'] && array_column($inboxList['rows'], 'subject') === ['Shared copy', 'Inbox one'] && count($allInboxes['rows']) === 2,
	'Sent messages stay out of the INBOX lists');
check(array_column($sentList['rows'][1]['recipients'], 'address') === ['kunde@mail.test', 'zweite@mail.test'], 'Sent list carries the recipients');
check($owner->messages(null, 1, ['q' => 'shared'], null, $sent)['total'] === 1 && $owner->messages(null, 1, ['q' => 'archive'], null, $owner->folder((int)$visible['INBOX']['id']))['total'] === 0
	&& $owner->messages(null, 1, ['q' => 'archive'], null, $owner->folder((int)$visible['Archive']['id']))['total'] === 1, 'Search limited to the folder');
check($owner->markAll(null, [], new DateTimeZone('Europe/Berlin'), $sent) === 2 && $owner->messages($personal, 1, ['unread' => true])['total'] === 2, '"Mark all as read" limited to the folder');
check(fails(fn() => $owner->folder((int)$visible['Projekte']['id'])) === 'MAIL_NOT_FOUND/404' && fails(fn() => $owner->folder(999999)) === 'MAIL_NOT_FOUND/404', 'Folders without messages of their own (\\Noselect) and unknown folders cannot be opened');

// --- Read state outside the INBOX: written to the folder it was made in ---
$writes = $run($personal);
$flags = $protocol()['flags'];
check($writes['written'] === 2 && $stores() === [['Sent', '+FLAGS.SILENT', [1, 2]]] && preg_grep('/^SELECT "Sent"/', $log), 'Sent read states written to the sent folder only: ' . json_encode($stores()));
check($flags['folders:Sent']['1'] === ['\\Seen'] && $flags['folders']['1'] === [] && $flags['folders']['2'] === [], 'Same UIDs in the INBOX untouched');
check(!preg_grep('/^SELECT "INBOX"/', $log), 'INBOX not opened for writing without changes');
// Another client reads the archive message: adopted for the owner when the folder is compared.
imapControl(['op' => 'flag', 'mailbox' => 'folders', 'folder' => 'Archive', 'uids' => [1]]);
$request($personal);
$adopted = $run($personal);
check($adopted['adopted'] >= 1 && $entry((int)$bySubject($personal, 'Archive one')['id'], 61)['seen'] === '1', 'Read state of further folders adopted from the server');

// --- Retrieval on request: drafts (personal, owner only) ---
$drafts = (int)$folderRow($personal, 'Drafts')['id'];
check(fails(fn() => $service(62)->folder($personal, $drafts, true)) === 'MAIL_DENIED/403', 'Another user cannot request a folder');
check(fails(fn() => $service(65)->folder($personal, $drafts, true)) === 'MAIL_DENIED/403' && fails(fn() => $service(64, 2)->folder($personal, $drafts, true)) === 'MAIL_NOT_FOUND/404', 'Administrators and other tenants cannot either');
check(fails(fn() => $service(61)->folder($personal, (int)$folderRow($personal, 'INBOX')['id'], false)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $service(61)->folder($personal, (int)$folderRow($personal, 'Projekte')['id'], true)) === 'MAIL_NOT_FOUND/404',
	'The INBOX and folders without messages cannot be switched');
check($folderRow($personal, 'Drafts')['syncenabled'] === null, 'Nothing changed by refused requests');
$service(61)->folder($personal, $drafts, true);
$due = array_column((new Mail_Service_Sync($db))->due(1000), null, 'id');
check($folderRow($personal, 'Drafts')['syncrequested'] !== null && isset($due[$personal]) && array_key_first($due) === $personal, 'Requested folder makes its mailbox due first');
$fetched = $run($personal);
check($fetched['imported'] === 1 && $bySubject($personal, 'Draft one')['folder'] === 'Drafts' && $folderRow($personal, 'Drafts')['syncrequested'] === null && $folderRow($personal, 'Drafts')['syncstatus'] === 'ok'
	&& !preg_grep('/^SELECT/', $log), 'Drafts retrieved read-only on request');
$service(61)->folder($personal, $drafts, false);
check($folderRow($personal, 'Drafts')['syncenabled'] === '0' && $bySubject($personal, 'Draft one') !== null && $run($personal)['status'] === 'ok' && !in_array('EXAMINE "Drafts"', $log, true), 'Stopped folder keeps its messages and is no longer opened');
$service(61)->folder($personal, $drafts, true);

// --- External moves: linked when provable, a pending change of the earlier location is never written ---
$moved = $bySubject($personal, 'Inbox one');
$owner = $inbox(61);
$owner->mark((int)$moved['id'], true);
check($entry((int)$moved['id'], 61)['serverstate'] === 'pending', 'Change pending for the INBOX location');
$target = imapControl(['op' => 'move', 'mailbox' => 'folders', 'from' => 'INBOX', 'to' => 'Archive', 'uid' => (int)$moved['uid']])['uid'];
$request($personal);
$moveRun = $run($personal);
$after = $bySubject($personal, 'Inbox one');
check($moveRun['linked'] === 1 && $after['id'] === $moved['id'] && $after['folder'] === 'Archive' && (int)$after['uid'] === $target && $after['serverremoved'] === null, 'Move linked to the same message: ' . json_encode($moveRun));
check(!array_filter($stores(), static fn($store) => $store[0] === 'Archive' || $store[2] !== []) && $entry((int)$moved['id'], 61)['serverstate'] === null, 'Pending change cancelled, nothing written at the new location: ' . json_encode($stores()));
check($entry((int)$moved['id'], 61)['seen'] === '0', 'The server state of the new location applies');
// Two identical copies moved together cannot be told apart: kept separate.
$add('folders', 'INBOX', 'Twin', ['internaldate' => '05-Dec-2026 10:00:00 +0000']);
$add('folders', 'INBOX', 'Twin', ['internaldate' => '05-Dec-2026 10:00:00 +0000']);
$run($personal);
$twins = array_values(array_filter($stored($personal, 'INBOX'), static fn($row) => $row['subject'] === 'Twin'));
foreach ($twins as $twin) imapControl(['op' => 'move', 'mailbox' => 'folders', 'from' => 'INBOX', 'to' => 'Projekte/Kunde "A"', 'uid' => (int)$twin['uid']]);
$request($personal);
$ambiguous = $run($personal);
$moves = $db->fetchAll('SELECT folder, serverremoved IS NULL AS present FROM mailmessage WHERE mailboxid = ? AND subject = ? ORDER BY id', [$personal, 'Twin']);
check(count($twins) === 2 && $ambiguous['linked'] === 0 && $ambiguous['ambiguous'] === 2 && array_map(static fn($row) => [$row['folder'], (int)$row['present']], $moves) === [['INBOX', 0], ['INBOX', 0], ['Projekte/Kunde "A"', 1], ['Projekte/Kunde "A"', 1]],
	'Ambiguous move kept as separate messages: ' . json_encode($moves));

// --- Renamed and removed folders: messages follow or are marked, nothing is deleted ---
$koeln = $bySubject($personal, 'Koeln one');
$total = $count($personal);
imapControl(['op' => 'rename', 'mailbox' => 'folders', 'from' => 'Projekte/K&APY-ln', 'to' => 'Projekte/Koeln']);
$request($personal);
$renamed = $run($personal);
$after = $bySubject($personal, 'Koeln one');
check($folderRow($personal, 'Projekte/K&APY-ln')['serverremoved'] !== null && $folderRow($personal, 'Projekte/Koeln')['serverremoved'] === null && $after['id'] === $koeln['id'] && $after['folder'] === 'Projekte/Koeln'
	&& $after['serverremoved'] === null && $count($personal) === $total && $renamed['linked'] === 1, 'Renamed folder: old one marked removed, messages linked to the new name: ' . json_encode($renamed));
$backslash = $bySubject($personal, 'Backslash one');
imapControl(['op' => 'delfolder', 'mailbox' => 'folders', 'name' => 'Back\\slash']);
$request($personal);
$run($personal);
$gone = $bySubject($personal, 'Backslash one');
$visible = array_column($inbox(61)->folders([$boxes[$personal]])[$personal], null, 'name');
check($folderRow($personal, 'Back\\slash')['serverremoved'] !== null && $gone['id'] === $backslash['id'] && $gone['serverremoved'] !== null && $count($personal) === $total, 'Removed folder: messages marked, never deleted');
check($visible['Back\\slash']['state'] === 'removed' && !isset($visible['Projekte/K&APY-ln']), 'Removed folders with messages stay visible as removed, emptied ones disappear');
$removedFolder = $inbox(61)->folder((int)$visible['Back\\slash']['id']);
check(array_column($inbox(61)->messages(null, 1, [], null, $removedFolder)['rows'], 'subject') === ['Backslash one'], 'Messages of a removed folder can still be read');
check(fails(fn() => $service(61)->folder($personal, (int)$visible['Back\\slash']['id'], true)) === 'MAIL_NOT_FOUND/404', 'A removed folder cannot be requested');

// --- Faulty folder lists never mark anything as removed ---
// The server list as it is now (after the rename and the removal).
$current = array_merge(array_values(array_filter($folderList, static fn($item) => !in_array($item['name'], ['Back\\slash', 'Projekte/K&APY-ln'], true))), [['name' => 'Projekte/Koeln']]);
$snapshot = static fn() => [$db->fetchAll('SELECT name, serverremoved FROM mailfolder WHERE mailboxid = ? ORDER BY id', [$personal]), $db->fetchAll('SELECT id, folder, serverremoved FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$personal])];
$request($personal);
$run($personal);
$before = $snapshot();
foreach (['list_no' => 'ok', 'list_broken' => 'ok', 'list_drop' => 'connection'] as $flag => $status) {
	imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => [$flag => true]]);
	$request($personal);
	$result = $run($personal);
	imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => []]);
	check($snapshot() === $before && ($result['status'] === $status || $flag === 'list_drop' && $result['status'] !== 'ok'), 'Folder list ' . $flag . ' changes nothing: ' . $result['status']);
}
$db->update('mailbox', ['failures' => 0, 'syncblocked' => 0], ['id = ?' => $personal]);
$list('folders', array_values(array_filter($current, static fn($item) => $item['name'] !== 'INBOX')));
$request($personal);
check($run($personal)['status'] === 'ok' && $snapshot() === $before, 'A list without the INBOX changes nothing');
$list('folders', array_map(static fn($item) => $item['name'] === 'Archive' ? $item + ['hidden' => true] : $item, $current));
$request($personal);
check($run($personal)['status'] === 'ok' && $snapshot() === $before && count(array_keys($log, 'EXAMINE "Archive"')) === 2, 'A folder missing from the list but still on the server stays');
$list('folders', $current);

// --- UIDVALIDITY change of one folder ---
$sentBefore = array_column($stored($personal, 'Sent'), 'id', 'subject');
$inboxBefore = $stored($personal, 'INBOX');
imapControl(['op' => 'uidvalidity', 'mailbox' => 'folders', 'folder' => 'Sent', 'value' => 55]);
$request($personal);
$validity = $run($personal);
$sentAfter = $stored($personal, 'Sent');
check($validity['linked'] === 2 && array_column($sentAfter, 'id', 'subject') === $sentBefore && array_unique(array_column($sentAfter, 'uidvalidity')) === ['55'] && $stored($personal, 'INBOX') === $inboxBefore,
	'New UIDVALIDITY of one folder relinks its messages, other folders unaffected: ' . json_encode($validity));

// --- A folder the server refuses to open: backoff for it, the others continue ---
$list('folders', array_map(static fn($item) => $item['name'] === 'Literal Name' ? $item + ['refuse' => true] : $item, $current));
$add('folders', 'Archive', 'Archive two');
$request($personal);
$refused = $run($personal);
$literal = $folderRow($personal, 'Literal Name');
check($refused['status'] === 'ok' && $refused['failed'] === 1 && $bySubject($personal, 'Archive two') !== null && $literal['failures'] === '1' && $literal['syncstatus'] === 'folder' && $literal['serverremoved'] === null
	&& $literal['nextattempt'] > gmdate('Y-m-d H:i:s', time() + 250), 'Refused folder retried later, other folders retrieved: ' . json_encode($refused));
check($db->fetchOne('SELECT foldersync FROM mailbox WHERE id = ?', [$personal]) === null, 'The folder list is read again in the next run');
$run($personal);
check(!in_array('EXAMINE "Literal Name"', $log, true) && in_array('LIST "" "*"', $log, true) && $folderRow($personal, 'Literal Name')['serverremoved'] === null, 'Backoff respected, still listed so not removed');
$list('folders', $current);
$db->update('mailfolder', ['nextattempt' => null], ['mailboxid = ?' => $personal, 'name = ?' => 'Literal Name']);
$run($personal);
check($folderRow($personal, 'Literal Name')['failures'] === '0' && $folderRow($personal, 'Literal Name')['syncstatus'] === 'ok', 'Folder recovers');

// --- Shared mailbox: only the INBOX until an administrator releases a folder; individual read states, no server changes ---
$list('teamfolders', [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']], ['name' => 'Projekte'], ['name' => 'Intern']]);
$add('teamfolders', 'INBOX', 'Team inbox');
$add('teamfolders', 'Sent', 'Team sent');
$add('teamfolders', 'Projekte', 'Team project');
$add('teamfolders', 'Intern', 'Team internal');
$team = $mailbox(1, 'teamfolders', [], [62, 63]);
check($run($team)['imported'] === 1 && $bySubject($team, 'Team inbox') !== null && !preg_grep('/^EXAMINE "(Sent|Projekte|Intern)"/', $log), 'Shared: only the INBOX without a release');
$projekte = (int)$folderRow($team, 'Projekte')['id'];
$member = $inbox(62);
check(array_column($member->folders(array_values(array_filter($member->mailboxes(), static fn($box) => (int)$box['id'] === $team)))[$team], 'name') === ['INBOX'] && fails(fn() => $inbox(62)->folder($projekte)) === 'MAIL_NOT_FOUND/404',
	'Members see only the INBOX of a shared mailbox');
check(fails(fn() => $service(62)->folder($team, $projekte, true)) === 'MAIL_DENIED/403' && fails(fn() => $service(64, 2)->folder($team, $projekte, true)) === 'MAIL_NOT_FOUND/404', 'Only administrators of the tenant release folders');
$service(65)->folder($team, $projekte, true);
check($db->fetchOne('SELECT action FROM mailboxlog WHERE mailboxid = ? ORDER BY id DESC', [$team]) === 'folder_released', 'Release logged');
$released = $run($team);
$project = $bySubject($team, 'Team project');
check($released['imported'] === 1 && $project['folder'] === 'Projekte' && $bySubject($team, 'Team internal') === null && $bySubject($team, 'Team sent') === null, 'Only the released folder retrieved');
$inbox(62)->mark((int)$project['id'], true);
check($entry((int)$project['id'], 62) === ['seen' => '1', 'serverstate' => null] && $inbox(63)->messages(null, 1, [], null, $inbox(63)->folder($projekte))['rows'][0]['seen'] === '0', 'Individual read state per member');
$request($team);
$run($team);
check($stores() === [] && !preg_grep('/^SELECT/', $log) && $protocol()['flags']['teamfolders:Projekte']['1'] === [], 'No server change from a shared mailbox');
check(fails(fn() => $inbox(64, 2)->folder($projekte)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(64, 2)->message((int)$project['id'])) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(61)->folder($projekte)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(62)->folder((int)$folderRow($personal, 'Sent')['id'])) === 'MAIL_NOT_FOUND/404', 'Foreign tenants, non-members and other mailboxes: 404');
$service(65)->folder($team, $projekte, false);
check(fails(fn() => $inbox(62)->folder($projekte)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(62)->message((int)$project['id'])) === 'MAIL_NOT_FOUND/404' && $bySubject($team, 'Team project') !== null
	&& $inbox(62)->messages(null, 1, ['q' => 'project'])['total'] === 0, 'Withdrawn folder hidden from members, messages kept');
$service(65)->folder($team, $projekte, true);
check($inbox(62)->message((int)$project['id'])['folder'] === 'Projekte' && $entry((int)$project['id'], 62)['seen'] === '1', 'Released again with the read state kept');

// --- Account changes are proven by any retrieved folder: an empty INBOX does not allow another account ---
$unlimit = static fn() => array_map('unlink', glob($work . '/cache/submission-rate/*.json') ?: []);
$list('proof', [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']]]);
$add('proof', 'Sent', 'Proof sent one');
$add('proof', 'Sent', 'Proof sent two');
$list('proofother', [['name' => 'INBOX']]);
$admin = $service(65);
$proofInput = ['name' => 'Proof', 'address' => 'proof@mail.test', 'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls', 'imapuser' => 'proof@mail.test'];
$unlimit();
$proof = $admin->save(null, 'shared', $proofInput + ['password' => $accounts['proof']['password']], '127.0.0.1')['id'];
$run($proof);
$admin->folder($proof, (int)$folderRow($proof, 'Sent')['id'], true);
$run($proof);
$proofBefore = $db->fetchAll('SELECT id, folder, uidvalidity, uid FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$proof]);
check(count($proofBefore) === 2 && $stored($proof, 'INBOX') === [], 'Empty INBOX, messages in the released sent folder');
$unlimit();
$changed = fails(fn() => $admin->save($proof, 'shared', ['imapuser' => 'proofother@mail.test', 'password' => $accounts['proofother']['password']] + $proofInput, '127.0.0.1'));
check($changed === 'MAIL_SETUP_ACCOUNT_CHANGED' && $db->fetchOne('SELECT imapuser FROM mailbox WHERE id = ?', [$proof]) === 'proof@mail.test', 'Another account without the folder refused: ' . $changed);
$list('proofother', [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']]]);
$add('proofother', 'Sent', 'Other sent one');
$add('proofother', 'Sent', 'Other sent two');
$unlimit();
$changed = fails(fn() => $admin->save($proof, 'shared', ['imapuser' => 'proofother@mail.test', 'password' => $accounts['proofother']['password']] + $proofInput, '127.0.0.1'));
check($changed === 'MAIL_SETUP_ACCOUNT_CHANGED' && $db->fetchAll('SELECT id, folder, uidvalidity, uid FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$proof]) === $proofBefore, 'Another account with the same UIDs but other messages refused');
$unlimit();
imapControl(['op' => 'reset']);
$admin->save($proof, 'shared', ['imaphost' => 'imap.provider.test', 'password' => $accounts['proof']['password']] + $proofInput, '127.0.0.1');
$commands = array_column($protocol()['log'], 'command');
check($db->fetchOne('SELECT imaphost FROM mailbox WHERE id = ?', [$proof]) === 'imap.provider.test' && preg_grep('/^EXAMINE "Sent"/', $commands) && !preg_grep('/^(SELECT|STORE)/', $commands), 'Same account under another host name proven by the sent folder');
check(($result = $run($proof))['imported'] === 0 && $db->fetchAll('SELECT id, folder, uidvalidity, uid FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$proof]) === $proofBefore, 'Proven change keeps every location');

// --- Priorities: the INBOX first in every run, requested folders before others, a large import cannot hold it back ---
$list('bigfolders', [['name' => 'INBOX'], ['name' => 'Archive', 'attributes' => ['\\Archive']], ['name' => 'Wanted', 'subscribed' => false], ['name' => 'Other']]);
imapControl(['op' => 'generate', 'mailbox' => 'bigfolders', 'folder' => 'Archive', 'count' => 600, 'prefix' => 'Archive bulk']);
$add('bigfolders', 'INBOX', 'Big inbox one');
$add('bigfolders', 'Wanted', 'Wanted one');
$big = $mailbox(1, 'bigfolders', ['type' => 'personal', 'owneruserid' => 61], [61]);
$slice = $run($big, 1, ['messages' => 50]);
check($slice['status'] === 'ok' && $slice['imported'] === 50 && $bySubject($big, 'Big inbox one') !== null && (int)$folderRow($big, 'Archive')['pendingcount'] === 551, 'First slice: INBOX, then the archive within the budget');
// Another client reads a stored archive message during the import: compared once the folder is complete, not in every slice.
$archived = $db->fetchRow("SELECT id, uid FROM mailmessage WHERE mailboxid = ? AND folder = 'Archive' ORDER BY uid LIMIT 1", [$big]);
imapControl(['op' => 'flag', 'mailbox' => 'bigfolders', 'folder' => 'Archive', 'uids' => [(int)$archived['uid']]]);
$searched = static function () use (&$log): array {
	$open = null; $folders = [];
	foreach ($log as $command) if (preg_match('/^EXAMINE "([^"]*)"/', $command, $match)) $open = $match[1]; elseif (str_starts_with($command, 'UID SEARCH UNSEEN')) $folders[] = $open;
	return $folders;
};
$state = $db->fetchRow('SELECT folderpending, nextattempt, syncstatus FROM mailbox WHERE id = ?', [$big]);
check((int)$state['folderpending'] >= 551 && $state['nextattempt'] <= gmdate('Y-m-d H:i:s', time() + 1) && $state['syncstatus'] === 'ok', 'Backlog of further folders continues in the next run, the INBOX counts as current');
$db->update('mailbox', ['nextattempt' => gmdate('Y-m-d H:i:s', time() - 30)], ['id = ?' => $personal]);
$due = array_values(array_filter((new Mail_Service_Sync($db))->due(1000), static fn($row) => in_array($row['id'], [$personal, $big], true)));
check(array_column($due, 'id') === [$personal, $big] && $due[1]['importing'] && !$due[0]['importing'], 'Mailboxes with a backlog come after regular ones');
$add('bigfolders', 'INBOX', 'Big inbox two');
$service(61)->folder($big, (int)$folderRow($big, 'Wanted')['id'], true);
$due = array_values(array_filter((new Mail_Service_Sync($db))->due(1000), static fn($row) => in_array($row['id'], [$personal, $big], true)));
check(array_column($due, 'id') === [$big, $personal], 'A requested folder brings its mailbox forward');
$slice = $run($big, 1, ['messages' => 50]);
$opened = array_values(preg_grep('/^EXAMINE/', $log));
check($bySubject($big, 'Big inbox two') !== null && $bySubject($big, 'Wanted one') !== null && str_starts_with($opened[0], 'EXAMINE "INBOX"') && str_starts_with($opened[1], 'EXAMINE "Wanted"')
	&& in_array('EXAMINE "Archive"', $opened, true) && (int)$folderRow($big, 'Archive')['pendingcount'] === 503, 'Order within a run: INBOX, requested folder, then the others: ' . json_encode($opened));
check(!in_array('Archive', $searched(), true) && ($entry((int)$archived['id'], 61)['seen'] ?? '0') === '0', 'An importing folder is not compared for read states in every slice: ' . json_encode($searched()));
for ($i = 0; $i < 20 && ((int)$folderRow($big, 'Archive')['pendingcount'] > 0 || (int)$db->fetchOne('SELECT folderpending FROM mailbox WHERE id = ?', [$big]) > 0); $i++) $run($big, 1, ['messages' => 100]);
check((int)$folderRow($big, 'Archive')['pendingcount'] === 0 && (int)$db->fetchOne('SELECT folderpending FROM mailbox WHERE id = ?', [$big]) === 0 && $count($big) === 603, 'Import completed in slices');
check($entry((int)$archived['id'], 61)['seen'] === '1', 'Read state of the folder compared once its import is complete');

// --- Large folder structures: bounded records, an incomplete list removes nothing ---
$structure = [['name' => 'INBOX'], ['name' => 'Archive', 'attributes' => ['\\Archive']], ['name' => 'Wanted', 'subscribed' => false], ['name' => 'Other']];
for ($i = 0; $i < 1200; $i++) $structure[] = ['name' => sprintf('Kunden/%04d/Vorgang', $i), 'subscribed' => false];
$list('bigfolders', $structure);
$request($big);
$started = microtime(true);
$large = $run($big);
$elapsed = microtime(true) - $started;
$recorded = (int)$db->fetchOne('SELECT COUNT(*) FROM mailfolder WHERE mailboxid = ?', [$big]);
check($large['status'] === 'ok' && $recorded === Mail_Service_Folders::MAX_FOLDERS + 2 && $folderRow($big, 'Other')['serverremoved'] === null && $elapsed < 20, sprintf('1204 listed folders: %d recorded in %.2f s', $recorded, $elapsed));
check(count(preg_grep('/^EXAMINE/', $log)) <= 5, 'Folders not retrieved are not opened');
$largeCommands = count($log);
$list('bigfolders', [['name' => 'INBOX'], ['name' => 'Archive', 'attributes' => ['\\Archive']], ['name' => 'Wanted', 'subscribed' => false]]);
$request($big);
$started = microtime(true);
$shrunk = $run($big);
$shrinkTime = microtime(true) - $started;
check($shrunk['status'] === 'ok' && $folderRow($big, 'Other')['serverremoved'] !== null && (int)$db->fetchOne('SELECT COUNT(*) FROM mailfolder WHERE mailboxid = ? AND serverremoved IS NULL', [$big]) === 3,
	'A complete list afterwards marks the missing folders removed');
printf("Folder structure: %d folders listed, %d recorded, run %.2f s with %d IMAP commands; %d missing folders checked and marked in %.2f s with %d commands\n",
	count($structure), $recorded, $elapsed, $largeCommands, $recorded - 3, $shrinkTime, count($log));

// Retrieval state of a list (Folders::retrieval()): the older of retrieval and deletion check, the oldest folder, a fixed
// limit per folder kind, and only folders that are retrieved at all.
$at = static fn(int $ago) => gmdate('Y-m-d H:i:s', 1_800_000_000 - $ago);
$boxes = [1 => ['id' => 1, 'name' => 'Eins', 'imaphost' => 'mail.test', 'syncenabled' => 1, 'syncblocked' => 0], 2 => ['id' => 2, 'name' => 'Zwei', 'imaphost' => 'mail.test', 'syncenabled' => 1, 'syncblocked' => 0],
	3 => ['id' => 3, 'name' => 'Pausiert', 'imaphost' => 'mail.test', 'syncenabled' => 0, 'syncblocked' => 0], 4 => ['id' => 4, 'name' => 'Gesperrt', 'imaphost' => 'mail.test', 'syncenabled' => 1, 'syncblocked' => 1],
	5 => ['id' => 5, 'name' => 'Lokal', 'imaphost' => null, 'syncenabled' => 0, 'syncblocked' => 0]];
$item = static fn(int $box, int $ago, ?int $checked = null, array $values = []) => $values + ['mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'state' => 'ok', 'lastsync' => $at($ago), 'deletedsync' => $checked === null ? null : $at($checked)];
$state = Mail_Service_Folders::retrieval($boxes, [$item(1, 120, 60), $item(2, 300, 600)], 1_800_000_000);
check($state['mailbox']['id'] === 2 && $state['at'] === $at(600) && $state['age'] === 600 && !$state['stale'] && $state['limit'] === 900 && Mail_Service_Folders::STALE === 900,
	'Oldest INBOX by the older of retrieval and deletion check, not yet out of date: ' . json_encode($state));
check(Mail_Service_Folders::retrieval($boxes, [$item(1, 899)], 1_800_000_000)['stale'] === false && Mail_Service_Folders::retrieval($boxes, [$item(1, 900)], 1_800_000_000)['stale'] === true, 'Out of date from 15 minutes on');
check(Mail_Service_Folders::retrieval($boxes, [$item(1, 60, null)], 1_800_000_000)['at'] === $at(60), 'Without a deletion check yet (unknown) the retrieval time counts');
$further = Mail_Service_Folders::retrieval($boxes, [$item(1, 1700, null, ['name' => 'Archiv', 'role' => 'archive'])], 1_800_000_000);
$sent = Mail_Service_Folders::retrieval($boxes, [$item(1, 1700, null, ['name' => 'Sent', 'role' => 'sent'])], 1_800_000_000);
check($further['limit'] === 1800 && !$further['stale'] && $sent['limit'] === 900 && $sent['stale'], 'Further folders: three refresh intervals, at least 15 minutes');
$state = Mail_Service_Folders::retrieval($boxes, [$item(1, 1000), $item(1, 1700, null, ['name' => 'Archiv', 'role' => 'archive'])], 1_800_000_000);
check($state['folder']['name'] === 'INBOX' && $state['stale'], 'The most overdue folder by its own limit, not the oldest time');
check(Mail_Service_Folders::retrieval($boxes, [$item(3, 90000), $item(4, 90000), $item(5, 90000), $item(9, 90000), $item(1, 90000, null, ['state' => 'off']), $item(2, 90000, null, ['state' => 'removed']),
	$item(1, 0, null, ['lastsync' => null])], 1_800_000_000) === null, 'Paused, blocked, local, unlisted, off, removed and never retrieved folders do not count');
check(Mail_Service_Folders::retrieval($boxes, [$item(4, 90000), $item(1, 30)], 1_800_000_000)['mailbox']['id'] === 1, 'A blocked mailbox (own notice) never decides the state');
check(Mail_Service_Folders::retrieval($boxes, [$item(1, 7200, null, ['state' => 'error'])], 1_800_000_000)['stale'] === true && Mail_Service_Folders::retrieval($boxes, [$item(1, -30)], 1_800_000_000)['age'] === 0,
	'A failing folder keeps its last time; a time ahead of the clock counts as now');

check($unsafe === [], 'Only allowlisted IMAP commands: ' . json_encode(array_values(array_unique($unsafe))));
echo "Mail folder tests passed: $checks checks\n";
