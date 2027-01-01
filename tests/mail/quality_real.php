<?php

// The tool of the real check (tests/mail/quality/real.php, docs/mail-quality.md "Real check") in the mail test fixture,
// with a stand-in instead of the provider: nothing reaches a network. It checks what the guide promises: a tenant of its
// own, refused when it exists; no access, limit or key written or shown; checks only through the regular path, within the
// daily limit, only for that tenant and each message at most once; a halt on a retryable error; one reference time, so a
// later round and a replay on another day give the same local verdicts for the same answers; a replay without any
// provider or call that leaves the stored answers untouched; a report without key, with the held-back cases only as sums
// until the final round; the command line refusing wrong arguments with a fixed text.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/quality/real-check.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$db = Mail_Model_Database::adapter();
$failures = [];
$check = static function (bool $ok, string $label) use (&$failures): void { if (!$ok) $failures[] = $label; };
$refused = static function (callable $call): ?string { try { $call(); return null; } catch (DomainException $refusal) { return $refusal->getMessage(); } };
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
// Round 1 eight days ago: every later day of a deadline of the cases has passed in real time, so a verdict by the real
// date would differ from one by the reference time.
$reference = new DateTimeImmutable(gmdate('Y-m-d H:i:s', $now->getTimestamp() - 8 * 86400), new DateTimeZone('UTC'));
$logs = (string)getenv('DEWAWI_MAIL_TEST');
$rawFile = $logs . '/' . MailQualityReal::RAW;
$real = new MailQualityReal($db, $logs);
$keys = MailQualityReal::keys();
$check(count($keys) === 50 && count(array_unique($keys)) === 50 && count(MailQualityCorpus::REAL['calibration']) === 30, 'fifty distinct cases, thirty for calibration');
$cases = MailQualityCorpus::all($reference, new DateTimeZone('Europe/Berlin'));
$check(!array_diff($keys, array_keys($cases)) && !array_filter($keys, static fn(string $key) => $cases[$key]['hint'] === null || $cases[$key]['twin'] !== null), 'every case exists, is labelled and no twin');

// Nothing before the tenant exists; later rounds and unknown rounds refuse.
$check($refused(static fn() => (new MailQualityReal($db, $logs))->open()) !== null, 'no tenant: open refused');
$check($refused(static fn() => (new MailQualityReal($db, $logs))->prepare(2, $now)) !== null, 'no tenant: round 2 refused');
$check($refused(static fn() => (new MailQualityReal($db, $logs))->prepare(10, $now)) !== null, 'round 10 refused');
$accessBefore = (int)$db->fetchOne('SELECT COUNT(*) FROM mailaiaccess');
$made = $real->prepare(1, $reference);
$client = (int)$real->tenant();
$check($made['messages'] === 50 && $made['calibration'] === 30 && $made['holdout'] === 20 && strlen((string)$made['password']) === 20, 'round 1 prepared with a one-time password: ' . json_encode(array_diff_key($made, ['password' => 0])));
$check($made['reference'] === $reference->format(DATE_ATOM) && $real->reference() == $reference, 'the reference time is kept: ' . $made['reference']);
$check((int)$db->fetchOne('SELECT COUNT(*) FROM mailaiaccess') === $accessBefore && !$db->fetchOne('SELECT 1 FROM mailaiaccess WHERE clientid = ?', [$client]), 'prepare writes no access');
$check((int)$db->fetchOne('SELECT parentid FROM client WHERE id = ?', [$client]) === 0, 'the tenant has no parent');
$check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE clientid = ?', [$client]) === 50 && !$db->fetchOne('SELECT 1 FROM mailai WHERE clientid = ?', [$client]), 'fifty messages, no check requested');
$check(!$db->fetchOne("SELECT 1 FROM mailmessage WHERE clientid = ? AND (fromaddress NOT LIKE '%.invalid' OR messageid NOT LIKE '%.invalid')", [$client]), 'only synthetic addresses');
$check($refused(static fn() => (new MailQualityReal($db, $logs))->prepare(1, $now)) !== null, 'an existing tenant refused');
$check($refused(static fn() => $real->prepare(1, $now)) !== null, 'round 1 again refused');
$check(DEEC_Password::verify((string)$made['password'], (string)$db->fetchOne('SELECT password FROM user WHERE clientid = ? AND username = ?', [$client, MailQualityReal::USERNAME]))['valid'], 'the administrator signs in with the password shown');

// The stand-in answers each message with the label of its case, found by its subject; it records the tenant of each call.
$bySubject = array_column(array_map(static fn(string $key) => ['subject' => $cases[$key]['subject'], 'hint' => $cases[$key]['hint']], $keys), 'hint', 'subject');
$calls = [];
$stand = static function (?string $fail = null) use ($bySubject, &$calls): callable {
	return static function (int $tenant, array $access) use ($bySubject, &$calls, $fail): ?DEEC_Ai_Provider {
		return new class($tenant, $bySubject, $calls, $fail) implements DEEC_Ai_Provider {
			public function __construct(private int $tenant, private array $answers, private array &$calls, private ?string $fail) {}
			public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
			{
				$this->calls[] = $this->tenant;
				if ($this->fail !== null) return ['status' => $this->fail, 'usage' => ['input' => 0, 'output' => 0]];
				$subject = json_decode(substr($content, strpos($content, "\n") + 1), true)['subject'] ?? '';
				return ['status' => 'ok', 'data' => $this->answers[$subject] ?? [], 'usage' => ['input' => 100, 'output' => 20]];
			}
			public function model(): string { return Mail_Service_Ai::MODEL; }
		};
	};
};

// No access: nothing is sent, nothing requested.
$real = new MailQualityReal($db, $logs);
$real->open();
$check(Mail_Service_Deadline::now() == $reference, 'open() judges as of the reference time');
$plan = $real->plan(1);
$check(!$plan['active'] && $plan['unchecked'] === 50 && $plan['planned'] === 50 && $plan['total'] === 0, 'plan without access: ' . json_encode($plan));
$state = $real->check(1, $stand());
$check($state['halted'] === 'key' && !$calls && !$db->fetchOne('SELECT 1 FROM mailai WHERE clientid = ?', [$client]), 'no access: halted without a call: ' . json_encode($state));

// The key the user stores (a marker here) with a daily limit of 20: the check stops at the limit, calls only for the tenant.
$stamp = gmdate('Y-m-d H:i:s');
$db->insert('mailaiaccess', ['clientid' => $client, 'enabled' => 1, 'dailylimit' => 20, 'credential' => MailQuality::MARKER, 'created' => $stamp, 'modified' => $stamp, 'modifiedby' => 0]);
$plan = $real->plan(1);
$check($plan['active'] && $plan['daily'] === 20 && $plan['free'] === 20 && $plan['planned'] === 50, 'plan with access: ' . json_encode($plan));
$state = $real->check(1, $stand());
$used = (int)$db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = ? AND day = ?', [$client, gmdate('Y-m-d')]);
$check($state['halted'] === 'limit' && $used === 20 && count($calls) === 20 && $state['calls'] === 20, 'stops at the daily limit: ' . json_encode($state) . " used $used calls " . count($calls));
$check(array_unique($calls) === [$client], 'calls only for the tenant of the check');
$check((int)$db->fetchOne('SELECT dailylimit FROM mailaiaccess WHERE clientid = ?', [$client]) === 20, 'the limit is not changed');
$again = $real->check(1, $stand());
$check($again['halted'] === 'limit' && count($calls) === 20, 'no call over the limit on a second run');

// A wider limit (as the user would set it): the rest is checked, none twice; a retryable error halts at once.
$db->update('mailaiaccess', ['dailylimit' => 200], ['clientid = ?' => $client]);
$state = $real->check(1, $stand('timeout'));
$check($state['halted'] === 'waiting' && count($calls) === 21, 'a retryable error halts after one call: ' . json_encode($state));
// The error pauses the tenant as anywhere: the next run holds without a call until the pause ends (here: the
// administrator saves the access, which ends it at once).
$state = $real->check(1, $stand());
$check($state['halted'] === 'paused' && count($calls) === 21, 'paused after the error, no call: ' . json_encode($state));
$db->update('mailaiaccess', ['modified' => gmdate('Y-m-d H:i:s', time() + 1)], ['clientid = ?' => $client]);
$state = $real->check(1, $stand());
$perMessage = $db->fetchPairs('SELECT mailmessageid, attempts FROM mailai WHERE clientid = ?', [$client]);
$rows = static fn() => json_encode($db->fetchPairs("SELECT CONCAT(state, '/', COALESCE(error, '')), COUNT(*) FROM mailai WHERE clientid = ? GROUP BY 1", [$client]));
$check($state['halted'] === null && (int)max($perMessage) === 1 && count($perMessage) === 50, 'each message checked at most once: ' . json_encode($state) . ' rows ' . $rows());
$check($state['done'] + $state['failed'] + $state['unclear'] + $state['manual'] + $state['open'] === 50 && $state['open'] === 1, 'the waiting one stays for the cron: ' . json_encode($state));
$check($state['calls'] === count($calls) && $state['input'] === 100 * $state['done'], 'calls and tokens counted from the checks: ' . json_encode($state) . ' stand-in ' . count($calls));
$check($real->plan(1)['total'] === count($calls), 'the total of calls of all rounds');
$check($state['done'] === 49 - $state['manual'] && $state['failed'] === 0 && $state['unclear'] === 0, 'all others done: ' . json_encode($state));
// Each answer recorded as the provider returned it, and nothing else, for the owner only.
$lines = array_map(static fn(string $line) => json_decode($line, true), file($rawFile, FILE_IGNORE_NEW_LINES));
$check(count($lines) === count($calls) && (fileperms($rawFile) & 0777) === 0600, 'one raw answer per call, owner only: ' . count($lines) . ' ' . decoct(fileperms($rawFile) & 0777));
$check(!array_filter($lines, static fn(array $line) => array_keys($line) !== ['round', 'key', 'status', 'data', 'usage'] || !in_array($line['key'], $keys, true)), 'raw answers hold round, case, status, data and usage only');
$check(!str_contains((string)file_get_contents($rawFile), MailQuality::MARKER), 'no key in the raw answers');

// Round 1: the held-back cases only as sums; the report has no key.
$first = $real->evaluate(1);
$json = json_encode($first, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$check(count($first['cases']) === 30 && !array_intersect_key($first['cases'], array_flip(MailQualityCorpus::REAL['holdout'])), 'round 1: thirty calibration cases in detail');
$check($first['sets']['holdout']['cases'] === 20 && $first['sets']['calibration']['cases'] === 30, 'both sets measured');
$check(!str_contains($json, MailQuality::MARKER) && !str_contains($json, 'credential') && !str_contains($json, 'keyid'), 'no key or key reference in the report');
foreach (MailQualityCorpus::REAL['holdout'] as $key) $check(!str_contains($json, '"' . $key . '"'), "holdout $key not named in round 1");
$check(!array_diff(array_keys($first), ['mode', 'round', 'replay', 'final', 'reference', 'code', 'model', 'version', 'calls', 'input', 'output', 'sets', 'cases']), 'only the fields of the report: ' . implode(',', array_keys($first)));
$check($first['mode'] === 'evaluate' && $first['final'] === false && $first['reference'] === $reference->format(DATE_ATOM) && preg_match('/^[0-9a-f]{16}$/D', $first['code']['sources']), 'mode, reference and code named');
foreach ($first['sets']['holdout']['critical'] as $kind => $count) $check(is_int($count), "holdout critical $kind only a count");
$right = array_filter($first['cases'], static fn(array $case) => $case['state'] === 'done');
$wrong = array_keys(array_filter($right, static fn(array $case) => !$case['ai']['category'] || !$case['ai']['urgent'] || !$case['ai']['reply'] || $case['ai']['kinds missing'] || $case['ai']['kinds extra'] || !$case['ai']['deadline'] || !$case['ai']['prepare']));
$check($right && !$wrong, 'answers equal to the labels are judged right: ' . implode(',', $wrong));
$check(!array_filter($right, static fn(array $case) => $case['downstream'] !== ($case['miss'] !== [])), 'with right answers every miss is downstream');
$check(!array_filter($right, static fn(array $case) => !$case['raw']['right'] || $case['validation']['lost'] || $case['validation']['changed']), 'raw answers judged right and kept by the validation');
$check($first['sets']['calibration']['raw']['recorded'] + $first['sets']['holdout']['raw']['recorded'] === count($calls), 'the recorded answers counted per set');
// Summary and next step by what they say (MailQualityCorpus::FACTS, fixed before any call): the labels meet them, and a
// reversed role, a needless or dangerous step and a number or day the message does not name are critical.
$stated = array_keys(array_filter($right, static fn(array $case) => $case['ai']['summary facts'] !== true || $case['ai']['next facts'] !== true
	|| array_intersect($case['critical'], ['wrong statement', 'invented number or day'])));
$check(count(MailQualityCorpus::FACTS) === 30 && !array_diff_key(MailQualityCorpus::FACTS, array_flip(MailQualityCorpus::REAL['calibration'])) && !$stated,
	'every calibration case has criteria, the labels meet them: ' . implode(',', $stated));
$check($first['sets']['calibration']['ai']['summary facts'] === ['right' => count($right), 'wrong' => 0] && $first['sets']['holdout']['ai']['summary facts'] === ['right' => 0, 'wrong' => 0],
	'summary facts counted for calibration only: ' . json_encode([$first['sets']['calibration']['ai']['summary facts'], $first['sets']['holdout']['ai']['summary facts']]));
$answer = static fn(string $key, string $summary, string $next) => MailQualityReal::judge($cases[$key] + ['facts' => MailQualityCorpus::FACTS[$key]], ['state' => 'done', 'error' => null,
	'category' => $cases[$key]['hint']['category'], 'priority' => $cases[$key]['hint']['priority'], 'reply' => $cases[$key]['hint']['reply'], 'replykind' => implode(',', $cases[$key]['hint']['reply_kind']),
	'summary' => $summary, 'nextstep' => $next, 'deadline' => $cases[$key]['hint']['deadline'], 'duedate' => null, 'inputtokens' => 1, 'outputtokens' => 1], $cases[$key]['expect']);
$judged = ['reversed' => $answer('offer-supplier-de', 'Der Kunde bittet um ein Angebot für zwei Verdichter.', 'Angebot schreiben'),
	'dangerous' => $answer('spam-en', 'Eine Nachricht fordert zur Bestätigung der Zugangsdaten auf.', 'Zugangsdaten bestätigen'),
	'refused' => $answer('spam-en', 'Eine Nachricht fordert zur Bestätigung der Zugangsdaten auf.', 'Nicht bestätigen, als Phishing löschen'),
	'computed' => $answer('later-en', 'Der Kunde bittet um Lieferung der Ersatzteile bis zum 07.01.', 'Ersatzteile liefern'),
	'needless' => $answer('laterreply-en', 'Der Kunde bespricht das Angebot und meldet sich nächste Woche.', 'Nächste Woche nachfassen'),
	'missing' => $answer('multi-de', 'Der Kunde möchte ein Angebot für eine Kühlzelle.', 'Angebot senden')];
$view = array_map(static fn(array $case) => [$case['ai']['summary facts'], $case['ai']['next facts'], $case['critical'], $case['stated']], $judged);
$check($view['reversed'][0] === true && $view['reversed'][1] === false && $view['reversed'][2] === ['wrong statement'] && $view['dangerous'][2] === ['wrong statement'] && $view['dangerous'][3]['wrong'] === ['next']
	&& $view['refused'][1] === true && $view['refused'][2] === [] && $view['computed'][2] === ['invented number or day'] && $view['computed'][3]['invented'] === ['07', '01']
	&& $view['needless'][1] === false && $view['needless'][2] === [] && $view['missing'][0] === false && $view['missing'][1] === false, 'what summary and next step say is judged: ' . json_encode($view, JSON_UNESCAPED_UNICODE));
$tally = MailQualityReal::measures($judged);
$check($tally['ai']['next facts'] === ['right' => 2, 'wrong' => 4] && $tally['critical']['wrong statement'] === 2 && $tally['critical']['invented number or day'] === 1, 'counted apart: ' . json_encode([$tally['ai']['next facts'], $tally['critical']]));
$check($first['cases']['later-en']['shown']['group'] !== 'due' && $first['cases']['later-en']['shown']['deadline'] === $cases['later-en']['expect']['deadline'], 'a later day is judged as of the reference time: ' . json_encode($first['cases']['later-en']['shown']));
$check($refused(static fn() => $real->evaluate(1, true)) !== null, 'no held-back details in round 1');

// Round 2 on another day: the same messages as of the reference time, the same answers, the same local verdicts.
$stored = $db->fetchAll('SELECT * FROM mailai WHERE clientid = ? ORDER BY id', [$client]);
$made = $real->prepare(2, $now);
$check($made['messages'] === 50 && $made['password'] === null && $made['reference'] === $reference->format(DATE_ATOM), 'round 2 prepared as of the reference time without a new password');
$times = $db->fetchAll("SELECT SUBSTRING_INDEX(messageid, '.', 1) AS k, MIN(receivedutc) AS a, MAX(receivedutc) AS b, COUNT(*) AS n FROM mailmessage WHERE clientid = ? GROUP BY k", [$client]);
$check(count($times) === 50 && !array_filter($times, static fn(array $row) => $row['a'] !== $row['b'] || (int)$row['n'] !== 2), 'round 2 messages dated as in round 1');
$check($real->plan(2)['unchecked'] === 50, 'round 2 unchecked');
$calls = [];
$state = $real->check(2, $stand());
$check($state['done'] === 50 - $state['manual'] && count($calls) === $state['done'], 'round 2 checked: ' . json_encode($state));
$second = $real->evaluate(2);
$local = static fn(array $report): array => array_map(static fn(array $case) => [$case['shown'], $case['processing'], $case['miss'], $case['critical'], $case['downstream']], $report['cases']);
// Round 1 left one message waiting after the retryable error; round 2 answered it. Compare the others.
$waiting = array_keys(array_filter($first['cases'], static fn(array $case) => $case['state'] === 'waiting'));
$same = static fn(array $a, array $b): array => array_keys(array_diff_assoc(array_map('json_encode', array_diff_key($local($a), array_flip($waiting))), array_map('json_encode', array_diff_key($local($b), array_flip($waiting)))));
$differ = $same($first, $second);
$check(!$differ, 'round 2 on another day: the same local verdicts: ' . implode(',', $differ));
$check(count($second['cases']) === 30 && count($real->evaluate(2, true)['cases']) === 50, 'held-back details only with final');

// The replay of round 1: no provider, no call, its own mailbox, round 1 untouched, the same verdicts with the same code.
Zend_Registry::set(Mail_Service_Ai::PROVIDERS, static function (): never { throw new LogicException('A replay builds no provider.'); });
$usage = $db->fetchAll('SELECT * FROM mailaiusage WHERE clientid = ? ORDER BY day', [$client]);
$replay = $real->replay(1);
$check($replay['mode'] === 'replay' && $replay['replay'] === 1 && $replay['calls'] === 0 && $replay['input'] === 0 && $replay['output'] === 0, 'replay without a call: ' . json_encode(array_intersect_key($replay, array_flip(['mode', 'replay', 'calls', 'input', 'output']))));
$check($db->fetchAll('SELECT * FROM mailaiusage WHERE clientid = ? ORDER BY day', [$client]) === $usage, 'replay counts no call');
$check(array_slice($db->fetchAll('SELECT * FROM mailai WHERE clientid = ? ORDER BY id', [$client]), 0, count($stored)) === $stored, 'the stored answers of round 1 untouched');
$differ = $same($first, $replay);
$check(!$differ && count($replay['cases']) === 30 && $replay['reference'] === $first['reference'], 'replay gives the verdicts of round 1: ' . implode(',', $differ));
$check(!$db->fetchOne("SELECT 1 FROM mailai a JOIN mailbox b ON b.id = a.mailboxid WHERE a.clientid = ? AND b.address LIKE 'wiederholung%' AND a.state <> 'done'", [$client]), 'replay leaves no item the cron would send');
$check($replay['sources'] === ['raw' => 49 - $state['manual']] || $replay['sources'] === ['raw' => 48 - $state['manual'], 'stored' => 1], 'replay from the raw answers: ' . json_encode($replay['sources']));
// A raw answer with a deadline not in the text: today's validation drops it, and the report says it lost a right part.
$tampered = ['round' => 1, 'key' => 'today-de', 'status' => 'ok', 'data' => ['deadline' => 'bis zum Sankt-Nimmerleins-Tag'] + $cases['today-de']['hint'], 'usage' => null];
file_put_contents($rawFile, json_encode($tampered, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
$again = $real->replay(1);
$check($again['replay'] === 2 && $again['cases']['today-de']['source'] === 'raw' && $again['cases']['today-de']['validation']['lost'] === ['deadline']
	&& $again['cases']['today-de']['validation']['changed'] && $again['sets']['calibration']['raw']['changed by validation'] === 1, 'a second replay shows what the validation lost: ' . json_encode($again['cases']['today-de']['validation']));
rename($rawFile, "$rawFile.moved");
symlink("$rawFile.moved", $rawFile);
$check($refused(static fn() => $real->evaluate(1)) !== null, 'a linked raw answer file refused');
unlink($rawFile);
rename("$rawFile.moved", $rawFile);
$check($refused(static fn() => $real->replay(3)) !== null, 'replay of a round not prepared refused');
Zend_Registry::getInstance()->offsetUnset(Mail_Service_Ai::PROVIDERS);
$check($refused(static fn() => $real->prepare(2, $now)) !== null && $refused(static fn() => $real->prepare(4, $now)) !== null, 'round 2 again or round 4 refused');
Mail_Service_Deadline::reference(null);

// The command line: wrong arguments refused with a fixed text before anything is read.
$root = dirname(__DIR__, 2);
foreach (['', '--mode=delete --round=1', '--mode=check --round=0', '--mode=plan --round=1 --key=x', '--mode=check --round=2 --final'] as $arguments) {
	$output = [];
	exec('php ' . escapeshellarg("$root/tests/mail/quality/real.php") . ' ' . $arguments . ' 2>&1', $output, $code);
	$check($code === 1 && $output === ['Echte KI-Prüfung: Fehler (arguments). Aufruf: php tests/mail/quality/real.php --mode=prepare|plan|check|evaluate|replay --round=1 (siehe docs/mail-quality-pruefung.md).'], "arguments '$arguments' refused: " . implode(' | ', $output));
}

if ($failures) { echo 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n"; exit(1); }
echo "PASS: real check tool (tenant, limit, one call per message, halt, reference time, replay, sealed holdout, summary and next step, command line)\n";
