<?php

// Scale measurement of the inbox (run.py --scale, after the base fixture of inbox.php): one tenant with one large
// personal mailbox of 100,400 messages, 400 of them new, next to 80 small shared ones of 250 each, an AI result for
// every message of the large mailbox and every fifth of the small ones, and decisions on about 2 % of them (VM-159).
// Two profiles: results that ask for something on most messages, then the same results of which only every tenth asks
// for something. Measures the start view, the list of the large mailbox, the open and the tidy view and a later page
// (also after ANALYZE TABLE), checks that every join of a message to its AI result and to the decisions on it goes by its
// unique key, and that the open view, its counts per rank, first matters and pages equal its definition. The numbers
// describe this fixture only, not the capacity of a production server; the time limits of the start view stay in
// tests/mail/start.php. Synthetic data only. Results: JSON on stdout, then PASS.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }

$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$berlin = new DateTimeZone('Europe/Berlin');
// The disposable database of this run ends with it: nothing is removed afterwards.
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, credential = COALESCE(credential, VALUES(credential))', [DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'scale-' . bin2hex(random_bytes(12)))]);
Mail_Service_Ai::reset();

// 4901 owns the large mailbox and works in two of the small ones; 4902 works in all small ones.
foreach ([4901, 4902] as $id) $db->insert('user', ['id' => $id, 'name' => 'Scale ' . $id, 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('permission', ['userid' => 4901, 'clientid' => 1, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view']])]);
$box = static function (string $name, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => strtolower($name) . '@scale.invalid', 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual',
		'imaphost' => $owner ? 'mail.test' : null, 'imapport' => $owner ? 993 : null, 'imapsecurity' => $owner ? 'tls' : null, 'imapuser' => $owner ? 'x' : null, 'created' => $now]);
	$id = (int)$db->lastInsertId();
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $id, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	if ($owner) $db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $id, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	return $id;
};
$large = $box('Gross', 'personal', 4901, [4901 => 0]);
$small = [];
for ($n = 1; $n <= 80; $n++) $small[] = $box('Klein' . $n, 'shared', null, [4902 => 1] + ($n <= 2 ? [4901 => 1] : []));

$started = microtime(true);
// Read and done with, older than the new ones: 100,000 in the large mailbox and 250 in each small one.
$insert = 'INSERT INTO mailmessage (clientid, mailboxid, sourcekey, source, folder, fromname, fromaddress, subject, receivedutc, parsestatus, rawpath, rawsize, rawsha256, bulkkind, seenatimport, created, bodytext)';
$db->query($insert . " SELECT 1, ?, SHA2(CONCAT('scale-large-', seq), 256), 'imap', 'INBOX', CONCAT('Kunde ', seq MOD 900), CONCAT('kunde', seq MOD 900, '@scale.invalid'), CONCAT('Vorgang ', seq),"
	. " UTC_TIMESTAMP() - INTERVAL (5 + seq MOD 1800) DAY - INTERVAL seq SECOND, 'complete', 'files/mail/x', 1, REPEAT('a', 64), '', 1, UTC_TIMESTAMP(), CONCAT('Guten Tag, zu Vorgang ', seq, ' anbei die Unterlagen.')"
	. ' FROM seq_1_to_100000', [$large]);
$db->query($insert . " SELECT 1, b.id, SHA2(CONCAT('scale-small-', b.id, '-', seq), 256), 'imap', 'INBOX', CONCAT('Partner ', seq MOD 60), CONCAT('partner', seq MOD 60, '@scale.invalid'), CONCAT('Anfrage ', seq),"
	. " UTC_TIMESTAMP() - INTERVAL (5 + seq MOD 900) DAY - INTERVAL seq SECOND, 'complete', 'files/mail/x', 1, REPEAT('a', 64), '', 1, UTC_TIMESTAMP(), CONCAT('Hallo, zur Anfrage ', seq, ' eine Rückfrage.')"
	. " FROM mailbox b JOIN seq_1_to_250 WHERE b.clientid = 1 AND b.address LIKE 'klein%@scale.invalid'");
// 400 new, unread ones of the last four days in the large mailbox.
$db->query($insert . " SELECT 1, ?, SHA2(CONCAT('scale-new-', seq), 256), 'imap', 'INBOX', CONCAT('Kunde ', seq MOD 90), CONCAT('kunde', seq MOD 90, '@scale.invalid'), CONCAT('Neu ', seq),"
	. " UTC_TIMESTAMP() - INTERVAL seq * 13 MINUTE, 'complete', 'files/mail/x', 1, REPEAT('a', 64), '', 0, UTC_TIMESTAMP(), CONCAT('Bitte um Rückmeldung zu ', seq, '.')"
	. ' FROM seq_1_to_400', [$large]);
// An AI result for every message of the large mailbox and every fifth of the small ones, mixed as a real check gives them.
$db->query("INSERT INTO mailai (clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, state, category, priority, reply, summary, model, version, created, requested, finished, checked)"
	. " SELECT 1, m.mailboxid, m.id, m.rawsha256, 'manual', 4901, 'done', ELT(1 + m.id MOD 9, " . implode(', ', array_map([$db, 'quote'], Mail_Service_Ai::CATEGORIES)) . "),"
	. " CASE m.id MOD 40 WHEN 0 THEN 'dringend' WHEN 1 THEN 'unklar' ELSE 'normal' END, CASE m.id MOD 5 WHEN 0 THEN 'ja' WHEN 1 THEN 'unklar' ELSE 'nein' END,"
	. " 'Zusammenfassung', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM mailmessage m WHERE m.clientid = 1 AND (m.mailboxid = ? OR (m.mailboxid IN ("
	. implode(',', $small) . ') AND m.id MOD 5 = 0))', [Mail_Service_Ai::MODEL, Mail_Service_Ai::VERSION, $large]);
// Decisions for the team on about 2 % of the messages, private ones of 4901 on about 0.5 % of the large mailbox.
$decide = "INSERT INTO mailfollow (clientid, mailboxid, mailmessageid, userid, need, waitingon, followup, revision, changedby, changed) SELECT 1, m.mailboxid, m.id, %s,"
	. " ELT(1 + m.id MOD 4, NULL, 'reply', 'internal', 'waiting'), IF(m.id MOD 4 = 3, 'customer', NULL), IF(m.id MOD 4 = 3, CURDATE() + INTERVAL (m.id MOD 20) - 10 DAY, NULL), 1, 4901, UTC_TIMESTAMP()"
	. ' FROM mailmessage m WHERE m.clientid = 1 AND %s';
$db->query(sprintf($decide, '0', 'm.mailboxid IN (' . implode(',', array_merge([$large], $small)) . ') AND m.id MOD 50 = 7'));
$db->query(sprintf($decide, '4901', 'm.mailboxid = ' . $large . ' AND m.id MOD 200 = 11'));
$counts = ['large' => (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$large]), 'small' => (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid IN (' . implode(',', $small) . ')'),
	'mailai' => (int)$db->fetchOne('SELECT COUNT(*) FROM mailai WHERE clientid = 1'), 'mailfollow' => (int)$db->fetchOne('SELECT COUNT(*) FROM mailfollow WHERE clientid = 1'), 'seconds' => round(microtime(true) - $started, 1)];
check($counts['large'] === 100400 && $counts['small'] === 20000 && $counts['mailai'] >= 104400 && $counts['mailfollow'] >= 2400, 'Synthetic stock: ' . json_encode($counts));

$inbox = static function (): Mail_Model_Inbox { mailActor(4901, 1); return new Mail_Model_Inbox(); };
// As the controller builds the start view in one pass (as in tests/mail/start.php).
$start = static function () use ($inbox, $berlin): void {
	$model = $inbox();
	$view = $model->start(null, null, [], $berlin);
	$rows = array_merge($view['first'], $view['tidyFirst'], $view['list']['rows']);
	$model->hints($rows);
	$model->previews(array_column($rows, 'id'));
	$model->conversations(array_column($rows, 'id'));
	$model->rowMoves($rows);
};
// The same view from the separate queries, which read every message of the place again each (before VM-178).
$separate = static function () use ($inbox, $berlin): void {
	$model = $inbox();
	$list = $model->messages(null, 1, Mail_Model_Inbox::rest([], null), $berlin);
	$rows = array_merge($model->first(null, null, [], $berlin), $model->tidyFirst(null, null, [], $berlin), $list['rows']);
	$model->hints($rows);
	$model->previews(array_column($rows, 'id'));
	$model->conversations(array_column($rows, 'id'));
	$model->rowMoves($rows);
	$model->triage(null, null, [], $berlin);
	$model->tidy(null, null, [], $berlin, 0);
	$model->state(null, null, [], $berlin);
};
$views = ['start_view' => $start, 'start_separate' => $separate, 'large_mailbox' => static fn() => $inbox()->messages($large, 1, [], $berlin), 'open_view' => static fn() => $inbox()->messages(null, 1, ['view' => 'open'], $berlin),
	'tidy_view' => static function () use ($inbox, $berlin): void { $model = $inbox(); $tidy = $model->tidy(null, null, ['view' => 'tidy'], $berlin); $model->groupMoves(null, null, $tidy['groups'], ['view' => 'tidy'], $berlin); },
	'page_9' => static fn() => $inbox()->messages(null, 9, Mail_Model_Inbox::rest([], null), $berlin)];
// Per view the median of three runs after a first one; per query of the start view its time in ms.
$measure = static function () use ($db, $views): array {
	$result = [];
	foreach ($views as $name => $run) {
		$run();
		$times = [];
		for ($i = 0; $i < 3; $i++) {
			$profiler = $db->getProfiler();
			$profiler->setEnabled(true);
			$profiler->clear();
			$began = microtime(true);
			$run();
			$times[] = (int)round((microtime(true) - $began) * 1000);
			$queries = array_map(static fn(Zend_Db_Profiler_Query $query) => (int)round($query->getElapsedSecs() * 1000), $profiler->getQueryProfiles() ?: []);
			$profiler->setEnabled(false);
		}
		sort($times);
		$result[$name] = ['ms' => $times[1], 'queries' => count($queries)] + (str_starts_with($name, 'start_') ? ['query_ms' => $queries] : []);
	}
	return $result;
};
// The open view as defined, for this comparison only: every message of the place but its own whose rank is open, without
// the first selection of scoped() (openable()), as in tests/mail/start.php. The view, its first matters, its counts per
// rank and its pages equal it for both users.
$defined = static function (Mail_Model_Inbox $model) use ($berlin): array { return Closure::bind(function () use ($berlin): array {
	$filter = ['view' => 'open', 'rank' => '', 'group' => ''] + self::filter([]);
	$select = $this->scoped(null, null, ['view' => '', 'rest' => false] + $filter, $berlin)
		->joinLeft(['ait' => 'mailai'], 'ait.clientid = m.clientid AND ait.mailmessageid = m.id', [])
		->joinLeft(['mf' => 'mailfollow'], 'mf.clientid = m.clientid AND mf.mailmessageid = m.id AND mf.userid = 0', [])
		->joinLeft(['mp' => 'mailfollow'], $this->db->quoteInto('mp.clientid = m.clientid AND mp.mailmessageid = m.id AND mp.userid = ?', $this->userId), [])
		->where('NOT (m.fromaddress <=> b.address)')->where($this->rank($berlin) . ' > 0');
	$ranks = array_map('intval', $this->db->fetchPairs((clone $select)->columns(['openrank' => new Zend_Db_Expr($this->rank($berlin)), 'total' => new Zend_Db_Expr('COUNT(*)')])->group('openrank')));
	ksort($ranks);
	$rows = fn(Zend_Db_Select $query, int $limit, int $offset): array => array_map(static fn(array $row) => [(int)$row['id'], (int)$row['openrank']], $this->rows($query, $berlin, true, $filter, $limit, $offset));
	$last = min(200, max(1, (int)ceil(array_sum($ranks) / self::PAGE_SIZE)));
	return ['ranks' => $ranks, 'total' => array_sum($ranks), 'first' => $rows((clone $select)->having('openrank <= 3'), self::FIRST, 0),
		'page_1' => $rows(clone $select, self::PAGE_SIZE, 0), 'page_200' => $rows(clone $select, self::PAGE_SIZE, ($last - 1) * self::PAGE_SIZE)];
}, $model, Mail_Model_Inbox::class)(); };
$shown = static function (Mail_Model_Inbox $model) use ($berlin): array {
	$rows = static fn(array $list): array => array_map(static fn(array $row) => [(int)$row['id'], (int)$row['openrank']], $list);
	$page = $model->messages(null, 1, ['view' => 'open'], $berlin);
	return ['ranks' => $model->ranks(null, null, [], $berlin), 'total' => (int)$page['total'], 'first' => $rows($model->first(null, null, [], $berlin)),
		'page_1' => $rows($page['rows']), 'page_200' => $rows($model->messages(null, 200, ['view' => 'open'], $berlin)['rows'])];
};
$joined = static fn(array $plans): bool => $plans && array_unique(array_merge(...array_values($plans))) === ['eq_ref'];
// The start view in one pass equals the separate queries (the state without its hour), of all inboxes and of one.
$parts = static function (Mail_Model_Inbox $model, ?int $mailbox) use ($berlin): array {
	return ['list' => $model->messages($mailbox, 1, Mail_Model_Inbox::rest([], null), $berlin), 'first' => $model->first($mailbox, null, [], $berlin), 'tidyFirst' => $model->tidyFirst($mailbox, null, [], $berlin),
		'triage' => $model->triage($mailbox, null, [], $berlin) + $model->settled($mailbox, null, [], $berlin), 'tidy' => $model->tidy($mailbox, null, [], $berlin, 0), 'state' => substr($model->state($mailbox, null, [], $berlin), 0, -14)];
};
$same = static function (string $profile) use ($defined, $shown, $parts, $berlin, $large, $small): void {
	foreach ([4901, 4902] as $user) {
		mailActor($user, 1);
		$model = new Mail_Model_Inbox();
		$expected = $defined($model);
		check($expected['total'] > 0 && $shown($model) === $expected, "Open view of $user ($profile) as defined: " . json_encode($expected['ranks']));
		foreach ([null, $user === 4901 ? $large : $small[0]] as $mailbox) {
			$expected = $parts($model, $mailbox);
			$view = $model->start($mailbox, null, [], $berlin);
			$actual = array_merge($expected, ['state' => substr($view['state'], 0, -14)] + $view);
			check($expected['list']['total'] > 0 && $actual === $expected, "Start view of $user ($profile, mailbox " . ($mailbox ?? 'all') . ') in one pass: '
				. json_encode(array_keys(array_filter($expected, static fn($part, $key) => $actual[$key] !== $part, ARRAY_FILTER_USE_BOTH))));
		}
	}
};
// First profile: results that ask for something on most messages (a large open view).
$report = ['stock' => $counts, 'asking' => ['views' => $measure(), 'plans' => mailJoinPlans($db, $start)]];
// Fresh statistics change nothing the views depend on (measurement only).
foreach (['mailmessage', 'mailai', 'mailfollow'] as $table) $db->fetchAll("ANALYZE TABLE $table");
$report['asking_analyzed'] = ['views' => $measure(), 'plans' => mailJoinPlans($db, $start)];
$same('results asking for something');
// Second profile: every message checked, but only every tenth result asks for something (urgent, reply, work, unclear).
$db->query("UPDATE mailai SET reply = 'nein', priority = 'normal', category = ELT(1 + id MOD 4, 'Werbung', 'Sonstiges', 'Lieferung', 'Buchhaltung') WHERE clientid = 1 AND id MOD 10 <> 0");
foreach (['mailmessage', 'mailai', 'mailfollow'] as $table) $db->fetchAll("ANALYZE TABLE $table");
$report['quiet'] = ['views' => $measure(), 'plans' => mailJoinPlans($db, $start)];
$same('few results asking for something');
echo json_encode($report) . "\n";
foreach (['asking', 'asking_analyzed', 'quiet'] as $profile) {
	check($joined($report[$profile]['plans']), "AI results and decisions joined by their unique keys ($profile): " . json_encode($report[$profile]['plans']));
	foreach ($views as $name => $run) check($report[$profile]['views'][$name]['queries'] > 0, "Measured ($profile): $name");
}
echo "PASS: $checks scale checks\n";
