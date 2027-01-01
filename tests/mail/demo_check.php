<?php

// The mail trial data (tests/mail/demo.php): refused outside a named test installation, with a short password or an
// existing demo-mail account; a standalone demo tenant with one administrator who operates nothing else; every open rank,
// call back, the kinds of response, deadlines (AI, words only, confirmed, across the year end), tidying up, a reply to an
// own message and a delivery report; the AI access of the demo tenant opens no provider for "Jetzt prüfen", the cron or
// the key test; remove deletes the whole demo tenant and its files, while other tenants, their data and an account of
// the same name elsewhere stay. Synthetic data only; nothing reaches a network.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/demo.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function refused(callable $run): string { try { $run(); return 'none'; } catch (DomainException $e) { return $e->getMessage(); } }

$db = Mail_Model_Database::adapter();
$password = 'kuehlraum-demo-' . bin2hex(random_bytes(4));
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
// Everything outside the demo tenant, to compare after remove.
$tables = $db->fetchCol("SELECT c.table_name FROM information_schema.columns c JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name"
	. " WHERE c.table_schema = DATABASE() AND c.column_name = 'clientid' AND t.table_type = 'BASE TABLE'");
$others = static function () use ($db, $tables): array {
	$counts = [];
	foreach ($tables as $table) $counts[$table] = (int)$db->fetchOne('SELECT COUNT(*) FROM ' . $db->quoteIdentifier($table) . ' WHERE clientid NOT IN (SELECT id FROM client WHERE company = ? AND email = ?)', [MailDemo::COMPANY, MailDemo::EMAIL]);
	return $counts + ['client' => (int)$db->fetchOne('SELECT COUNT(*) FROM client WHERE NOT (company <=> ? AND email <=> ?)', [MailDemo::COMPANY, MailDemo::EMAIL])];
};

// --- Guards ------------------------------------------------------------------------------------------------------------
check(str_contains(refused(fn() => MailDemo::guard(null, 'trial', 'trial')), 'APPLICATION_ENV') && str_contains(refused(fn() => MailDemo::guard('production', 'trial', 'trial')), 'APPLICATION_ENV')
	&& str_contains(refused(fn() => MailDemo::guard('testing', 'trial', 'other')), '--test-installation') && str_contains(refused(fn() => MailDemo::guard('testing', 'trial', null)), '--test-installation')
	&& str_contains(refused(fn() => MailDemo::guard('testing', null, 'trial')), '--test-installation') && refused(fn() => MailDemo::guard('testing', 'trial', 'trial')) === 'none',
	'Only a test installation named by its database');
$root = dirname(__DIR__, 2);
foreach ([['', 'APPLICATION_ENV'], ['APPLICATION_ENV=production ', 'APPLICATION_ENV']] as [$env, $text]) {
	exec($env . 'php ' . escapeshellarg($root . '/tests/mail/demo.php') . ' status --test-installation=mail_test 2>&1 </dev/null', $out, $code);
	check($code === 1 && str_contains(implode("\n", $out), $text), 'The command line refuses without a test installation: ' . ($env ?: 'unset'));
	$out = [];
}
exec('APPLICATION_ENV=testing php ' . escapeshellarg($root . '/tests/mail/demo.php') . ' create --password=x 2>&1 </dev/null', $out, $code);
check($code === 2 && !str_contains(implode("\n", $out), 'x '), 'No password from the command line');

$before = $others();
$demo = new MailDemo($db, BASE_PATH);
check(str_contains(refused(fn() => $demo->create('kurz', $now)), 'MESSAGES_PASSWORD_TOO_SHORT') && str_contains(refused(fn() => $demo->create('', $now)), 'MESSAGES_PASSWORD_TOO_SHORT')
	&& str_contains(refused(fn() => $demo->create('demo-mail@demo.invalid', $now)), 'password') && $demo->tenant() === null && $others() === $before, 'A refused password creates nothing');
$db->insert('user', ['username' => 'demo-mail', 'password' => 'fixture', 'name' => 'Echtes Konto', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$foreign = (int)$db->lastInsertId();
check(str_contains(refused(fn() => (new MailDemo($db, BASE_PATH))->create($password, $now)), 'demo-mail exists') && $demo->tenant() === null
	&& $db->fetchRow('SELECT name, clientid, password FROM user WHERE id = ?', [$foreign]) === ['name' => 'Echtes Konto', 'clientid' => '1', 'password' => 'fixture'], 'An account demo-mail elsewhere is never taken over');
$db->delete('user', ['id = ?' => $foreign]);

// --- Create ------------------------------------------------------------------------------------------------------------
$demo = new MailDemo($db, BASE_PATH);
$made = $demo->create($password, $now);
$client = (int)$made['tenant'];
$user = (int)$made['account'];
check($made['messages'] === 37 && $made['checked'] === 29 && $demo->tenant() === $client && str_contains(refused(fn() => (new MailDemo($db, BASE_PATH))->create($password, $now)), 'exists'),
	'Created once: ' . json_encode($made));
$account = $db->fetchRow('SELECT username, password, clientid, admin, systemoperator, activated FROM user WHERE id = ?', [$user]);
check($account['username'] === 'demo-mail' && (int)$account['clientid'] === $client && (int)$account['admin'] === 1 && (int)$account['systemoperator'] === 0 && (int)$account['activated'] === 1
	&& DEEC_Password::verify($password, $account['password'])['valid'] && !str_contains($account['password'], $password)
	&& (int)$db->fetchOne('SELECT parentid FROM client WHERE id = ?', [$client]) === 0 && (int)$db->fetchOne('SELECT COUNT(*) FROM client WHERE parentid = ?', [$client]) === 0
	&& $db->fetchCol('SELECT DISTINCT clientid FROM permission WHERE userid = ?', [$user]) === [(string)$client] && (int)$db->fetchOne('SELECT COUNT(*) FROM user WHERE clientid = ?', [$client]) === 1,
	'One administrator of the standalone demo tenant only, no operator, password stored as a hash');
mailActor($user, $client);
Zend_Registry::set('User', $db->fetchRow('SELECT * FROM user WHERE id = ?', [$user]));
check(array_keys((new Application_Model_DbTable_Client())->getSwitchableClients()) === [$client], 'demo-mail switches to no other tenant');
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailbox WHERE clientid = ? AND syncenabled = 0 AND imaphost IS NULL AND smtphost IS NULL', [$client]) === 2
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE clientid = ? AND (fromaddress NOT LIKE ? OR subject NOT LIKE ?)', [$client, '%.invalid', '[Demo] %']) === 0
	&& (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE clientid = ? AND state = 'done' AND summary NOT LIKE '[Demo] %'", [$client]) === 0, 'Recognisable as artificial; no server, nothing to send with');
// Neither a retrieval, a move nor a send can reach a server: no host anywhere in the demo tenant.
$refused = 0;
foreach ($db->fetchAll('SELECT * FROM mailbox WHERE clientid = ?', [$client]) as $row) {
	try { Mail_Service_Compose::senderSmtp($db, $row); } catch (DomainException $exception) { $refused += $exception->getMessage() === 'sender_missing' ? 1 : 0; }
	$refused += Mail_Service_Move::now($db, $client, (int)$row['id']) === false ? 1 : 0;
}
check($refused === 4 && $db->fetchOne('SELECT smtphost FROM user WHERE id = ?', [$user]) === null
	&& (int)$db->fetchOne("SELECT COUNT(*) FROM config WHERE clientid = ? AND COALESCE(smtphost, '') <> ''", [$client]) === 0, 'No connection and no sending from the demo tenant: ' . $refused);

// --- What the data shows ------------------------------------------------------------------------------------------------
$zone = Mail_Service_Deadline::zone($db, $client);
$inbox = new Mail_Model_Inbox();
$ranks = [];
foreach (Mail_Model_Inbox::OPEN_RANKS as $rank) $ranks[$rank] = (int)$inbox->messages(null, 1, Mail_Model_Inbox::filter(['view' => 'open', 'rank' => $rank]), $zone)['total'];
check(!in_array(0, $ranks, true), 'Every open rank has messages: ' . json_encode($ranks));
$id = static fn(string $key) => (int)$db->fetchOne('SELECT id FROM mailmessage WHERE clientid = ? AND messageid = ?', [$client, $key . '@demo.invalid']);
// What is to be done today: the obligation of today among the first matters before urgency without a day; sign-in notices
// with a time are no task; a moved pickup counts its new day, the pickup it moved has none; a pickup past without news is
// still due but after the urgent ones (its state to check); a request through a list is never offered to tidy away.
$day = static fn(int $days) => $now->setTimezone($zone)->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
$open = array_column($inbox->messages(null, 1, ['view' => 'open'], $zone)['rows'], null, 'id');
$state = static fn(string $key) => [(int)($open[$id($key)]['openrank'] ?? 0), (int)($open[$id($key)]['aiexpired'] ?? 0), $open[$id($key)]['duedate'] ?? null];
$hint = static fn(string $key) => $db->fetchRow('SELECT state, replykind, deadline, duedate, priority FROM mailai WHERE clientid = ? AND mailmessageid = ?', [$client, $id($key)]);
$aiDay = static fn(string $key) => $db->fetchOne('SELECT duedate FROM mailai WHERE clientid = ? AND mailmessageid = ?', [$client, $id($key)]);
check($aiDay('signin-link') === $day(-1) && $aiDay('pickup') === $day(-2) && $aiDay('pickup-moved') === $day(3) && $aiDay('pickup-stale') === $day(-1),
	'The stored AI days of the cases of today (their words occur in the text): ' . json_encode(array_map($aiDay, ['signin-link', 'pickup', 'pickup-moved', 'pickup-stale'])));
// The weekday the plans are asked for names a day whatever day of the week the message came in (the weekday of the message
// itself would name none).
$received = new DateTimeImmutable('2027-01-04 09:00:00', $zone);
$named = array_map(static fn(int $days) => Mail_Service_Deadline::resolve('bis ' . MailDemo::weekday($received->modify('+' . $days . ' days'), $zone),
	$received->modify('+' . $days . ' days')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $zone), range(0, 6));
check(!in_array(null, $named, true), 'A day for "bis <weekday>" on each day of the week: ' . json_encode($named));
$first = array_map('intval', array_column($inbox->first(null, null, [], $zone), 'id'));
$urgentAt = array_filter(array_map(static fn(string $key) => array_search($id($key), $first, true), ['urgent', 'urgent-2', 'urgent-3', 'urgent-4', 'urgent-5']), 'is_int');
check(in_array($id('today'), $first, true) && ($urgentAt === [] || array_search($id('today'), $first, true) < min($urgentAt)) && !array_intersect([$id('signin-link'), $id('signin-code'), $id('pickup-stale')], $first)
	&& $state('signin-link') === [7, 2, null] && $state('signin-code')[0] === 7 && $state('signin-code')[2] === null && $hint('signin-code') === false && $state('pickup-moved') === [4, 0, $day(3)] && $state('pickup')[2] === null && $state('pickup')[0] !== 1
	&& $state('pickup-stale') === [1, 0, $day(-1)], 'Today first, sign-in notices no task, the moved pickup on its new day: ' . json_encode(['first' => $first, 'states' => array_map($state, ['signin-link', 'signin-code', 'pickup', 'pickup-moved', 'pickup-stale'])]));
$tidyRows = array_column($inbox->messages(null, 1, ['view' => 'tidy'], $zone)['rows'], null, 'id');
check(!isset($tidyRows[$id('request-list')]) && isset($tidyRows[$id('news-1')]) && $tidyRows[$id('news-1')]['tidydoubt'] === null, 'A request through a list is held from tidying up, the newsletter stays: ' . json_encode(array_keys($tidyRows)));
$december = (int)$now->format('Y') - ((new DateTimeImmutable($now->format('Y') . '-12-29 09:00:00', new DateTimeZone('UTC'))) > $now ? 1 : 0);
check($hint('yearend')['duedate'] === ($december + 1) . '-01-05' && $hint('vague')['duedate'] === null && $hint('vague')['deadline'] === 'zeitnah' && $hint('weekday')['duedate'] !== null
	&& $hint('several')['replykind'] === 'rueckruf,schriftlich' && $hint('action')['replykind'] === 'handlung' && $hint('internal')['replykind'] === 'intern' && $hint('urgent')['priority'] === 'dringend',
	'Kinds of response and deadlines as the stand-in answered: ' . json_encode([$hint('yearend'), $hint('vague'), $hint('several')]));
check((int)$db->fetchOne('SELECT deadlineset FROM mailfollow WHERE clientid = ? AND mailmessageid = ? AND userid = 0', [$client, $id('confirmed')]) === 1, 'A deadline people confirmed');
check($db->fetchRow('SELECT deliveryreport, deliveryfor FROM mailmessage WHERE id = ?', [$id('report')]) === ['deliveryreport' => 'failed', 'deliveryfor' => 'own@demo.invalid'], 'A delivery report naming an own message');
$tidy = $inbox->tidy(null, null, Mail_Model_Inbox::filter(['view' => 'tidy']), $zone);
check(json_encode($tidy) !== false && str_contains(json_encode($tidy, JSON_UNESCAPED_UNICODE), 'newsletter.demo.invalid'), 'Tidying up groups the newsletters by sender');
// The list's call button (Mail_Service_Links::phones()): the stored number of the known contact, none for the unknown sender.
$calls = (new Mail_Service_Links())->phones([$inbox->message($id('callback')), $inbox->message($id('callback-unknown'))]);
check(array_keys($calls) === [$id('callback')] && $calls[$id('callback')]['dial'] === '+49301234', 'The call back of the known contact names its number: ' . json_encode($calls));

// --- No provider for the marker access ----------------------------------------------------------------------------------
$access = Mail_Service_Ai::access($db, $client);
check($access['active'] && Mail_Service_Ai::provider($db, $client, (string)$access['keyid']) === null && (Mail_Service_Ai::providers($db))($client, $access) === null, 'The marker opens no provider');
check($inbox->analyse($id('unchecked'), false) === 'requested' && (new Mail_Service_AiWorker($db))->now($client, $user, $id('unchecked'), Mail_Service_Ai::providers($db)) === 'key'
	&& $db->fetchOne('SELECT state FROM mailai WHERE clientid = ? AND mailmessageid = ?', [$client, $id('unchecked')]) === 'waiting', '"Jetzt prüfen" ends with the key, nothing sent');
$cron = (new Mail_Service_AiWorker($db))->run(static fn(int $tenant, array $access) => $tenant === $client ? Mail_Service_Ai::provider($db, $tenant, (string)$access['keyid']) : null);
check(($cron['blocked'][$client] ?? null) === 'key', 'The cron is blocked by the key: ' . json_encode($cron['blocked']));
mailActor($user, $client, 1);
check(refused(fn() => Admin_Service_Ai::current()->test((int)$access['revision'])) === 'ADMIN_AI_KEY_UNAVAILABLE', 'The key test opens no provider');

// --- Remove ------------------------------------------------------------------------------------------------------------
$files = BASE_PATH . '/files/mail/' . (new DEEC_Directory())->getShortUrl($client);
check(is_dir($files), 'The demo has stored its originals');
$db->insert('user', ['username' => 'demo-mail', 'password' => 'fixture', 'name' => 'Gleicher Name', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$same = (int)$db->lastInsertId();
$db->insert('client', ['company' => MailDemo::COMPANY, 'email' => 'echt@firma.test', 'parentid' => 0, 'activated' => 1, 'deleted' => 0]);
$lookalike = (int)$db->lastInsertId();
$kept = $others();
// A row added by hand to the demo tenant that is not from the tool stops remove.
$db->insert('user', ['username' => 'jemand', 'password' => 'fixture', 'name' => 'Von Hand', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$hand = (int)$db->lastInsertId();
check(str_contains(refused(fn() => (new MailDemo($db, BASE_PATH))->remove()), 'not from this tool') && is_dir($files), 'Data added by hand stops remove; nothing deleted');
$db->delete('user', ['id = ?' => $hand]);
$gone = (new MailDemo($db, BASE_PATH))->remove();
$left = 0;
foreach ($tables as $table) $left += (int)$db->fetchOne('SELECT COUNT(*) FROM ' . $db->quoteIdentifier($table) . ' WHERE clientid = ?', [$client]);
check($gone['tenant'] === $client && $gone['rows'] > 0 && $gone['files'] > 0 && $left === 0 && !$db->fetchOne('SELECT 1 FROM client WHERE id = ?', [$client]) && !is_dir($files),
	'Remove deletes the whole demo tenant and its files: ' . json_encode($gone));
check($others() === $kept && $db->fetchOne('SELECT name FROM user WHERE id = ?', [$same]) === 'Gleicher Name' && $db->fetchOne('SELECT company FROM client WHERE id = ?', [$lookalike]) === MailDemo::COMPANY,
	'Other tenants, their data, an account of the same name and a tenant of the same name stay');
check((new MailDemo($db, BASE_PATH))->remove() === ['tenant' => null, 'rows' => 0], 'A second remove finds nothing');
$db->delete('user', ['id = ?' => $same]);
$db->delete('client', ['id = ?' => $lookalike]);

echo "PASS: $checks mail trial data checks (demo tenant, ranks " . json_encode($ranks) . ")\n";
