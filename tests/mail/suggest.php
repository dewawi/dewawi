<?php

// "Antwort vorschlagen" (Mail_Service_Suggest): the checks of a model answer (lengths at their limits, invented addresses,
// links, bank and phone numbers and amounts, placeholders), versioned tenant guidelines, who may request a suggestion
// (editor with a usable sender of the mailbox, owner; never readers, other tenants, other folders, mailboxes without
// shown hints or a tenant without access), one request at a time, a colleague's on the same basis named (an own one only
// asked for explicitly), only the requesting user sees and takes it, the
// worker within the daily limit and before the checks of the run, a right or message changed during the call, an
// error of the access, expiry and the operator's stop, and taking it into a new or an existing reply draft without
// losing anything and without sending. Synthetic data only; the model is a stand-in, nothing reaches a network.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . '/' . $e->getCode(); } }

const REPLY = "Sehr geehrte Frau Süd,\n\nvielen Dank für Ihre Anfrage zu 3 Verdampfern. Die Lieferzeit nennen wir Ihnen bis [Datum].\n\nMit freundlichen Grüßen";
// Stand-in for the model: scripted answers, everything it received, an optional action during the call.
final class SuggestProvider implements DEEC_Ai_Provider
{
	public array $sent = [];
	public array $answers = [];
	public ?Closure $during = null;
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$this->sent[] = ['instruction' => $instruction, 'content' => $content, 'schema' => $schema, 'max' => $maxTokens];
		if ($this->during) ($this->during)(count($this->sent));
		return array_shift($this->answers) ?? ['status' => 'ok', 'data' => ['reply' => REPLY, 'missing' => 'Lieferzeit eintragen'], 'usage' => ['input' => 700, 'output' => 120]];
	}
	public function model(): string { return Mail_Service_Ai::MODEL; }
}

// --- What a model answer may contain ------------------------------------------------------------------------------------
$source = "Angebot Verdampfer\nBitte senden Sie ein Angebot über 3 Verdampfer an einkauf@kunde.test, Tel. +49 30 1234567, Budget 1.240,00 EUR. Siehe https://kunde.test/plan";
$valid = static fn(array $data, string $guideline = '') => Mail_Service_Suggest::validate($data, $source, $guideline, $reason) ?? $reason;
check($valid(['reply' => REPLY, 'missing' => '']) === ['reply' => REPLY, 'missing' => ''], 'A reply with placeholders and nothing invented');
check($valid(['reply' => str_repeat('a', Mail_Service_Suggest::TEXT), 'missing' => ''])['reply'] === str_repeat('a', 3000) && $valid(['reply' => str_repeat('ä', 3001), 'missing' => '']) === 'reply_long',
	'3000 characters (not bytes) are kept, 3001 refused, never shortened');
check($valid(['reply' => " \n ", 'missing' => '']) === 'reply_empty' && $valid(['reply' => 'x']) === 'fields' && $valid(['reply' => 'x', 'missing' => '', 'more' => '']) === 'fields'
	&& $valid(['reply' => 1, 'missing' => '']) === 'type' && $valid(['reply' => "a\u{202E}b", 'missing' => '']) === 'type', 'Empty, missing, extra and wrong fields refused');
check($valid(['reply' => 'x', 'missing' => str_repeat('m', 300)])['missing'] === str_repeat('m', 300) && $valid(['reply' => 'x', 'missing' => str_repeat('m', 301)]) === ['reply' => 'x', 'missing' => ''],
	'What is missing: 300 kept, 301 left out (the reply stays)');
check($valid(['reply' => "a\r\n\r\n\r\n\r\nb  \nc", 'missing' => "  zwei\n Punkte "]) === ['reply' => "a\n\nb\nc", 'missing' => 'zwei Punkte'], 'Line ends and spaces normalised');
foreach (['Schreiben Sie an verkauf@firma.test' => 'an invented address', 'Details: https://firma.test/preis' => 'an invented link', 'Rufen Sie +49 89 7654321 an' => 'an invented phone number',
	'Überweisung an DE89 3704 0044 0532 0130 00' => 'an invented IBAN', 'Der Preis beträgt 980,00 EUR' => 'an invented amount', 'Preis: € 15' => 'an invented amount before the number'] as $text => $what) {
	check($valid(['reply' => "Guten Tag,\n$text.", 'missing' => '']) === 'invented', "Refused: $what");
}
check(is_array($valid(['reply' => 'Wir schreiben an einkauf@kunde.test, rufen unter +49 (30) 123-4567 an, Budget 1.240,00 EUR, siehe https://kunde.test/plan.', 'missing' => ''])),
	'Address, phone number (other notation), amount and link of the message itself are allowed');
check(is_array($valid(['reply' => 'Unsere Bankverbindung: DE89 3704 0044 0532 0130 00, Service 0800 123456.', 'missing' => ''], 'Bank: DE89370400440532013000')),
	'Bank data of the guidelines are allowed');
// Amounts by whole value and currency, whatever the notation; a number inside another is none of them.
foreach (['500 €', '500,00 €', '€ 500', '500 EUR', "500\u{00A0}€", "500\u{202F}EUR", 'EUR 500,-', '500 Euro'] as $notation) {
	check(array_keys(Mail_Service_Suggest::amounts("Preis $notation.")) === ['EUR:50000'], "Amount read: $notation");
	check($valid(['reply' => "Der Preis beträgt $notation.", 'missing' => '']) === 'invented', "An invented amount in any notation is refused: $notation");
	check(is_array(Mail_Service_Suggest::validate(['reply' => "Wartungspauschale $notation.", 'missing' => ''], 'Anfrage', 'Wartungspauschale 500,00 EUR netto', $reason)), "The amount of the guidelines in another notation: $notation");
}
check(Mail_Service_Suggest::validate(['reply' => 'Das kostet 99 EUR.', 'missing' => ''], 'Unser Budget: 199 EUR', '', $reason) === null && $reason === 'invented'
	&& Mail_Service_Suggest::amounts('199 EUR, 1.240,00 EUR, 1,240.00 EUR, 12,5 €') === ['EUR:19900' => '199 EUR', 'EUR:124000' => '1.240,00 EUR', 'EUR:1250' => '12,5 €'],
	'99 EUR is not found in 199 EUR; thousands and decimals in both notations');
check(Mail_Service_Suggest::amounts('3 Verdampfer, Baujahr 2019, Pos. 500') === [] && Mail_Service_Suggest::amounts('500 CHF und $ 20') === ['CHF:50000' => '500 CHF', 'USD:2000' => '$ 20'],
	'Numbers without a currency are no amounts; other currencies stay apart');
// Thousands grouped by dots, commas, apostrophes or spaces (also no-break, narrow and thin ones), the currency on either
// side, decimals and millions: read whole, never the 500 at the end of 1 500.
foreach (['500 € netto' => 'EUR:50000', '1.500,00 EUR' => 'EUR:150000', '1 500,00 EUR' => 'EUR:150000', '1 500 €' => 'EUR:150000', 'EUR 1 500' => 'EUR:150000',
	"1\u{00A0}500 €" => 'EUR:150000', "1\u{202F}500,00 EUR" => 'EUR:150000', "EUR\u{00A0}1\u{2009}500" => 'EUR:150000', "€ 1\u{202F}500,50" => 'EUR:150050', "1'500.00 CHF" => 'CHF:150000',
	'2.345.678,90 €' => 'EUR:234567890', '1 250 000 EUR' => 'EUR:125000000', 'USD 1,250,000.50' => 'USD:125000050', '€ 1.500.000' => 'EUR:150000000'] as $written => $key) {
	check(array_keys(Mail_Service_Suggest::amounts("Angebot: $written.")) === [$key], "Amount read whole: $written " . json_encode(Mail_Service_Suggest::amounts("Angebot: $written."), JSON_UNESCAPED_UNICODE));
}
check(Mail_Service_Suggest::amounts('Baujahr 2019 500 EUR') === [], 'An unclear notation gives no amount at all, never a part of it');
// 500 EUR in the source never backs 1 500 EUR, nor the other way round; the customer's budget in another notation is
// still the customer's budget.
check(Mail_Service_Suggest::validate(['reply' => 'Der Preis beträgt 1 500 EUR.', 'missing' => ''], 'Unser Budget: 500 EUR', '', $reason) === null && $reason === 'invented'
	&& Mail_Service_Suggest::validate(['reply' => 'Der Preis beträgt 500 EUR.', 'missing' => ''], "Unser Budget: 1\u{202F}500 EUR", '', $reason) === null && $reason === 'invented'
	&& Mail_Service_Suggest::validate(['reply' => 'Der Preis beträgt EUR 1 500.', 'missing' => ''], 'Unser Budget: 1 €', '', $reason) === null && $reason === 'invented'
	&& is_array(Mail_Service_Suggest::validate(['reply' => 'Ihr Budget von 1.500,00 € haben wir notiert.', 'missing' => ''], "Budget: 1\u{202F}500 EUR", '', $reason)),
	'500 EUR never backs 1 500 EUR, nor the other way round; the same budget in another notation does');
check(is_array($valid(['reply' => 'Ihr Budget von 1.240 € haben wir notiert.', 'missing' => ''])), 'The budget of the mail may be named (it is shown separately as no released price)');
// An amount only the other side named (mail, conversation, their attachment or catalogue) is theirs: never our price; a
// delivery time only as we named it; no references into our documents. Our own authorised prices and times still pass.
$customer = "Anfrage DEMO-40-B, Budget 495 EUR, Katalogpreis des Mitbewerbers 1.240,00 EUR, Lieferung bitte in 3 Wochen.";
$check = static function (string $reply, string $guideline = '', string $ours = '', array $sources = []) use ($customer): string {
	return is_array(Mail_Service_Suggest::validate(['reply' => $reply, 'missing' => ''], $customer, $guideline, $reason, $ours, $sources)) ? 'ok' : (string)$reason;
};
$cases = [
	['Unser Preis beträgt 495 EUR.', 'price'], ['Der Preis für drei Geräte beträgt 495,00 €.', 'price'], ['Wir bieten Ihnen die Zelle für 1.240,00 EUR an.', 'price'], ['Das Gerät kostet 495 EUR.', 'price'],
	['Our price is 495 EUR.', 'price'], ['Ihr Budget von 495 EUR haben wir notiert.', 'ok'], ['Ihr Mitbewerber nennt 1.240,00 EUR.', 'ok'], ['Your budget of 495 EUR is noted.', 'ok'],
	['Die Lieferzeit beträgt 3 Wochen.', 'delivery'], ['Wir liefern in 2 Wochen.', 'delivery'], ['Ihren Wunsch nach Lieferung in 3 Wochen haben wir notiert.', 'ok'],
	['Die Lieferzeit nennen wir Ihnen bis [Lieferzeit].', 'ok'], ['Delivery time is 3 weeks.', 'delivery'],
	['Laut Datenblatt Kühlzelle, Seite 2 passt B-26.', 'citation'], ['Im Datenblatt finden Sie den Montagesatz B-26.', 'ok'],
];
foreach ($cases as [$reply, $expected]) {
	check($check($reply, '', '', [['kind' => 'knowledge', 'title' => 'Datenblatt Kühlzelle', 'label' => '2', 'page' => 2]]) === $expected, "Checked as $expected: $reply");
}
check($check('Unser Preis beträgt 495 EUR.', 'Verkaufspreis DEMO-40-B: 495 EUR') === 'ok' && $check('Wie angeboten kostet das Gerät 495 EUR.', '', 'Wir bieten DEMO-40-B für 495 EUR an.') === 'ok'
	&& $check('Wir liefern in 10 Werktagen.', 'Lieferzeit Standardgeräte: 10 Werktage') === 'ok' && $check('Die Lieferzeit beträgt 3 Wochen.', '', 'Lieferzeit 3 Wochen') === 'ok',
	'Prices and delivery times of the guidelines, of our answers or of the note still pass');
check(Mail_Service_Suggest::durations('in 2-3 Wochen, 10 Werktage, KW 12, 3 weeks') === ['2-3:week', '10:workday', '3:week', '12:kw'], 'Durations read: ' . json_encode(Mail_Service_Suggest::durations('in 2-3 Wochen, 10 Werktage, KW 12, 3 weeks')));
check(Mail_Service_Suggest::html("Hallo <b>Welt</b> & \"x\"\nZeile\n\nAbsatz") === '<p>Hallo &lt;b&gt;Welt&lt;/b&gt; &amp; &quot;x&quot;<br>Zeile</p><p>Absatz</p><p></p>', 'Text into the editor escaped, as paragraphs');
$instruction = Mail_Service_Suggest::instruction('Wir duzen nie. Lieferung ab Lager in 5 Tagen.', 'short');
check(str_contains($instruction, 'Wir duzen nie. Lieferung ab Lager in 5 Tagen.') && str_contains($instruction, 'höchstens drei Sätze') && str_contains($instruction, 'Erfinde nichts')
	&& !str_contains(Mail_Service_Suggest::instruction('', 'standard'), 'Leitlinien des Unternehmens'), 'Guidelines and tone in the instruction; none without guidelines');
check(Mail_Service_Suggest::schema()['required'] === ['reply', 'missing'] && Mail_Service_Suggest::schema()['additionalProperties'] === false, 'Schema of the answer');

// --- Accounts, mailboxes, messages --------------------------------------------------------------------------------------
// 3201 edits and sends from "Anfragen"; 3202 edits without sending; 3203 reads; 3204 belongs to tenant 2; 3205 owns
// "Privat 3205" without a sender; 3206 administrates tenant 1.
$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
foreach ([3201 => [1, 0], 3202 => [1, 0], 3203 => [1, 0], 3204 => [2, 0], 3205 => [1, 0], 3206 => [1, 1]] as $id => [$client, $admin]) {
	$db->insert('user', ['id' => $id, 'name' => 'Vorschlag ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
}
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Anfragen', 'address' => 'anfragen@suggest.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now, 'sendmode' => 'own',
	'sendaddress' => 'anfragen@suggest.test', 'sendername' => 'Anfragen Firma', 'sendsignature' => '<p>Ihr Team</p>', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => 'anfragen@suggest.test']);
$team = (int)$db->lastInsertId();
$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$team]), 'synthetic-' . bin2hex(random_bytes(6)))], ['id = ?' => $team]);
foreach ([3201 => [1, 1], 3202 => [1, 0], 3203 => [0, 0]] as $user => [$canWork, $canSend]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $team, 'userid' => $user, 'canwork' => $canWork, 'cansend' => $canSend, 'created' => $now]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Privat 3205', 'address' => 'privat3205@suggest.test', 'type' => 'personal', 'owneruserid' => 3205, 'aimode' => 'manual', 'created' => $now,
	'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'x']);
$private = (int)$db->lastInsertId();
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $private, 'userid' => 3205, 'canwork' => 0, 'created' => $now]);
// Sending from a personal mailbox needs the permission to write to contacts.
$db->insert('permission', ['userid' => 3205, 'clientid' => 1, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view', 'add', 'edit']])]);
$db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $private, 'action' => 'ai_manual', 'actor' => 3205, 'created' => $now]);
$counter = 0;
$import = static function (int $mailbox, string $subject, string $body, string $folder = 'INBOX') use ($db, &$counter): int {
	$counter++;
	$raw = "From: Kunde Süd <einkauf@kunde.test>\r\nTo: <anfragen@suggest.test>\r\nSubject: $subject\r\nMessage-ID: <suggest-$counter@kunde.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 3600)
		. "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n";
	return (new Mail_Service_Import($db))->import(1, $mailbox, $raw, ['type' => 'imap', 'folder' => $folder, 'uidvalidity' => 1, 'uid' => 8000 + $counter, 'arrival' => true, 'seen' => false])['id'];
};
$body = "Guten Tag,\nbitte senden Sie ein Angebot über 3 Verdampfer an einkauf@kunde.test. Wie lang ist die Lieferzeit?\nGruß, Frau Süd";
$ask = $import($team, 'Angebot Verdampfer', $body);
$second = $import($team, 'Ersatzteil', 'Bitte um Preis für ein Ersatzteil.');
// The archive folder is retrieved, so its messages are visible.
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $team, 'name' => 'Archiv', 'role' => 'archive', 'pathdelimiter' => '/', 'uidvalidity' => 1, 'uidnext' => 1, 'servercount' => 0, 'pendingcount' => 0,
	'syncenabled' => 1, 'syncstatus' => 'ok', 'created' => $now]);
$archived = $import($team, 'Im Archiv', 'Alt.', 'Archiv');
$own = $import($private, 'Privat', 'Bitte um Rückruf.');
$actor = static function (int $user, int $client = 1): void { mailActor($user, $client); };
$message = static function (int $user, int $id) use ($actor): array { $actor($user); return (new Mail_Model_Inbox())->message($id); };
$service = static function (int $user, int $client = 1) use ($actor): Mail_Service_Suggest { $actor($user, $client); return new Mail_Service_Suggest(); };
$can = static fn(int $user, int $id) => $service($user)->can($message($user, $id));
$row = static fn(int $id, int $user = 3201) => $db->fetchRow('SELECT * FROM mailsuggest WHERE mailmessageid = ? AND userid = ?', [$id, $user]) ?: null;
$calls = static fn() => (int)$db->fetchOne('SELECT COALESCE(SUM(calls), 0) FROM mailaiusage WHERE clientid = 1');

// The tenant's own AI access (a synthetic key, never sent anywhere) and the settings of this run, restored at the end.
$ini = BASE_PATH . '/configs/mail.ini';
$original = file_get_contents($ini);
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
$usageBefore = $db->fetchAll('SELECT * FROM mailaiusage');
register_shutdown_function(static function () use ($ini, $original, $db, $access, $usageBefore): void {
	file_put_contents($ini, $original);
	$db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
	foreach ($access as $row) $db->insert('mailaiaccess', $row);
	$db->query('DELETE FROM mailaiusage');
	foreach ($usageBefore as $row) $db->insert('mailaiusage', $row);
	$db->query('DELETE FROM mailaifailure WHERE clientid = 1');
	Mail_Service_Ai::reset();
});
$settings = static function (string $ai) use ($ini, $original): void { file_put_contents($ini, preg_replace('/^\[ai\].*\z/ms', '', $original) . $ai); Mail_Service_Ai::reset(); };
$settings("[ai]\ncalls_per_run = 5\n");
$grant = static function (int $daily = 50, bool $enabled = true) use ($db): void {
	$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)'
		. ' ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), dailylimit = VALUES(dailylimit), credential = COALESCE(credential, VALUES(credential))',
		[$enabled ? 1 : 0, $daily, DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'test-suggest-' . bin2hex(random_bytes(12)))]);
	Mail_Service_Ai::reset();
};
$grant();
$db->query('DELETE FROM mailaiusage WHERE clientid = 1');
$provider = new SuggestProvider();
$opened = 0;
$providers = static function (int $client, array $access) use ($provider, &$opened): ?DEEC_Ai_Provider { $opened++; return $client === 1 ? $provider : null; };
$run = static fn(int $budget = 5) => Mail_Service_Suggest::run($db, $providers, $budget);

// --- Guidelines: versions, conflicts, limits ------------------------------------------------------------------------------
$save = static fn(int $version, string $text) => Mail_Service_Suggest::saveGuideline($db, 1, 3206, $version, $text);
check($save(0, "  Wir siezen.\r\nLieferzeit ab Lager: 5 Arbeitstage.  ") === 'saved' && Mail_Service_Suggest::guideline($db, 1)['text'] === "Wir siezen.\nLieferzeit ab Lager: 5 Arbeitstage."
	&& (int)Mail_Service_Suggest::guideline($db, 1)['version'] === 1 && Mail_Service_Suggest::guideline($db, 1)['name'] === 'Vorschlag 3206', 'First version stored with who wrote it');
check($save(1, "Wir siezen.\nLieferzeit ab Lager: 5 Arbeitstage.") === 'unchanged' && fails(fn() => $save(0, 'Älter')) === 'ADMIN_AI_GUIDELINE_CONFLICT/0'
	&& fails(fn() => $save(1, str_repeat('x', 4001))) === 'ADMIN_AI_GUIDELINE_LONG/0' && $save(1, str_repeat('ä', 4000)) === 'saved'
	&& fails(fn() => $save(2, "a\u{0007}b")) === 'ADMIN_AI_GUIDELINE_INVALID/0' && fails(fn() => $save(2, "a\u{200B}b")) === 'ADMIN_AI_GUIDELINE_INVALID/0',
	'Same text stores nothing; an old form, 4001 characters and control or invisible characters are refused; 4000 are kept');
check($save(2, "Wir siezen.\nLieferzeit ab Lager: 5 Arbeitstage.") === 'saved' && Mail_Service_Suggest::guideline($db, 2) === null
	&& array_column(Mail_Service_Suggest::versions($db, 1), 'version') === ['3', '2', '1'] && !array_key_exists('text', Mail_Service_Suggest::versions($db, 1)[0]), 'Versions newest first, without their text; other tenants have none');

// --- Who may request ---------------------------------------------------------------------------------------------------
check($can(3201, $ask) && !$can(3202, $ask) && !$can(3203, $ask) && !$can(3201, $archived) && !$can(3205, $own), 'Editor with a sender only: not without sending, not readers, not outside the INBOX, not without a sender');
check(fails(fn() => $message(3204, $ask)) === 'MAIL_DENIED/403' && fails(fn() => $message(3206, $ask)) === 'MAIL_NOT_FOUND/404', 'Other tenant and administrator without membership do not see the message');
check(fails(fn() => $service(3203)->request($message(3203, $ask), 'standard', 0, '', $service(3203)->state($message(3203, $ask))['shown'] ?? '')) === 'MAIL_DENIED/403' && fails(fn() => $service(3201)->request($message(3201, $ask), 'laut', 0, '', $service(3201)->state($message(3201, $ask))['shown'] ?? '')) === 'MAIL_NOT_FOUND/404'
	&& !$db->fetchOne('SELECT COUNT(*) FROM mailsuggest'), 'Reader and an invalid tone store nothing');
$db->update('mailbox', ['aimode' => 'off'], ['id = ?' => $team]);
check(!$can(3201, $ask) && $service(3201)->state($message(3201, $ask)) === null, 'Hints of the mailbox off: nothing offered');
$db->update('mailbox', ['aimode' => 'manual'], ['id = ?' => $team]);
$grant(50, false);
check(!$can(3201, $ask), 'Tenant access switched off: nothing offered');
$grant();
// A personal mailbox: the owner with a sender of it may.
$db->update('mailbox', ['sendmode' => 'own', 'sendaddress' => 'privat3205@suggest.test', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => 'privat3205@suggest.test'], ['id = ?' => $private]);
$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$private]), 'synthetic-p')], ['id = ?' => $private]);
check($can(3205, $own), 'Owner of a personal mailbox with its own sender');
$db->query('DELETE FROM mailboxlog WHERE mailboxid = ?', [$private]);
check(!$can(3205, $own), 'Personal mailbox without its owner\'s release: nothing offered');
$db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $private, 'action' => 'ai_manual', 'actor' => 3205, 'created' => $now]);

// --- One request at a time; only its user sees it -------------------------------------------------------------------------
$before = $calls();
check($service(3201)->request($message(3201, $ask), 'short', 0, '', $service(3201)->state($message(3201, $ask))['shown'] ?? '') === 'suggest_requested' && $service(3201)->request($message(3201, $ask), 'formal', 0, '', $service(3201)->state($message(3201, $ask))['shown'] ?? '') === 'suggest_pending'
	&& $row($ask)['tone'] === 'short' && (int)$row($ask)['guideline'] === 3 && $row($ask)['state'] === 'queued' && $calls() === $before && $opened === 0,
	'Requested once with the guideline version in effect; a second click changes nothing; no call on request');
$state = $service(3201)->state($message(3201, $ask));
check($state['row']['state'] === 'queued' && $state['generation'] === 1 && $state['guideline'] === 3 && !$state['basis'] && $service(3202)->state($message(3202, $ask)) === null,
	'Its user sees it queued with its generation; another editor sees nothing of it');
// A second editor with sending (team duplicate protection, Mail_Service_Suggest::colleagues()): told of the colleague's
// request on the same basis by name only, nothing requested unless asked for an own one all the same.
$db->update('mailboxuser', ['cansend' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 3202]);
$colleague = $service(3202)->state($message(3202, $ask));
check($colleague['colleagues'] === [['name' => 'Vorschlag 3201', 'done' => false]] && $colleague['row'] === null && !$colleague['theirs']
	&& $service(3201)->state($message(3201, $ask))['colleagues'] === [], 'The colleague is named, nothing of the request itself; the requesting user is told of nobody while the own one waits');
check($service(3202)->request($message(3202, $ask), 'standard', 0, '', $colleague['shown']) === 'suggest_colleague' && $row($ask, 3202) === null && $calls() === $before, 'Without asking for an own one: nothing requested');
$storedBasis = $row($ask)['basis'];
$db->update('mailsuggest', ['state' => 'done'], ['mailmessageid = ?' => $ask, 'userid = ?' => 3201]);
$written = $service(3202)->state($message(3202, $ask))['colleagues'];
$db->update('mailsuggest', ['basis' => str_repeat('0', 64)], ['mailmessageid = ?' => $ask, 'userid = ?' => 3201]);
$otherBasis = $service(3202)->state($message(3202, $ask))['colleagues'];
$db->update('mailsuggest', ['state' => 'queued', 'basis' => $storedBasis], ['mailmessageid = ?' => $ask, 'userid = ?' => 3201]);
$db->delete('mailboxuser', ['mailboxid = ?' => $team, 'userid = ?' => 3201]);
$former = $service(3202)->state($message(3202, $ask))['colleagues'];
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $team, 'userid' => 3201, 'canwork' => 1, 'cansend' => 1, 'created' => $now]);
check($written === [['name' => 'Vorschlag 3201', 'done' => true]] && $otherBasis === [] && $former === [] && $service(3202)->state($message(3202, $ask))['colleagues'] === [['name' => 'Vorschlag 3201', 'done' => false]],
	'A written suggestion counts, one on another basis or of a former member does not');
$db->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 3201, 'workby' => 3201], ['id = ?' => $ask]);
$taken = [$service(3202)->state($message(3202, $ask))['theirs'], $service(3201)->state($message(3201, $ask))['theirs']];
$db->update('mailmessage', ['workstate' => null, 'workuserid' => null, 'workby' => null], ['id = ?' => $ask]);
check($taken === [true, false] && !$service(3202)->state($message(3202, $ask))['theirs'], 'Taken over by a colleague: the request is secondary for the others only');
check($service(3202)->request($message(3202, $ask), 'standard', 0, '', $colleague['shown'], true) === 'suggest_requested' && $row($ask, 3202)['state'] === 'queued' && $row($ask)['state'] === 'queued'
	&& $service(3201)->state($message(3201, $ask))['colleagues'] === [] && $calls() === $before, 'Asked for an own one all the same: requested, the first one unchanged, no call');
$db->delete('mailsuggest', ['mailmessageid = ?' => $ask, 'userid = ?' => 3202]);
$db->update('mailboxuser', ['cansend' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 3202]);

// --- The worker: a suggestion written within the daily limit -------------------------------------------------------------
$result = $run();
$done = $row($ask);
$sent = $provider->sent[0];
check($result['calls'] === 1 && $result['done'] === 1 && $done['state'] === 'done' && $done['text'] === REPLY && $done['missing'] === 'Lieferzeit eintragen' && $done['model'] === Mail_Service_Ai::MODEL
	&& (int)$done['inputtokens'] === 700 && $calls() === $before + 1, 'Written, stored with its model and tokens, one call of the daily limit');
check(str_contains($sent['instruction'], 'Lieferzeit ab Lager: 5 Arbeitstage.') && str_contains($sent['instruction'], 'höchstens drei Sätze') && str_contains($sent['content'], '3 Verdampfer')
	&& $sent['max'] === Mail_Service_Ai::MAX_TOKENS && $sent['schema'] === Mail_Service_Suggest::schema(), 'Sent with the guideline version in effect, the tone, the message as data and the usual token limit');
$state = $service(3201)->state($message(3201, $ask));
check($state['row']['text'] === REPLY && $state['targets'] === [] && $state['draft'] === null && $service(3202)->state($message(3202, $ask)) === null, 'Only its user sees the text; no draft yet');
// The hint in the list (available()): only for its user, only for this version of the message, only with a text.
$hash = (string)$row($ask)['rawsha256'];
check($service(3201)->available($message(3201, $ask)) && !$service(3202)->available($message(3202, $ask)) && !$service(3203)->available($message(3203, $ask)) && !$service(3201)->available($message(3201, $second)),
	'Hint of a suggestion: for its user only, not for other members, not for another message');
$db->update('mailsuggest', ['rawsha256' => str_repeat('0', 64)], ['mailmessageid = ?' => $ask]);
$stale = $service(3201)->available($message(3201, $ask));
$db->update('mailsuggest', ['rawsha256' => $hash, 'text' => null], ['mailmessageid = ?' => $ask]);
$empty = $service(3201)->available($message(3201, $ask));
$db->update('mailsuggest', ['text' => REPLY, 'state' => 'discarded'], ['mailmessageid = ?' => $ask]);
$discarded = $service(3201)->available($message(3201, $ask));
$db->update('mailsuggest', ['state' => 'done'], ['mailmessageid = ?' => $ask]);
check(!$stale && !$empty && !$discarded && $service(3201)->available($message(3201, $ask)) && $calls() === $before + 1, 'No hint for another version, without a text or once discarded; no call');
// An amount of the mail (the sender's budget) is shown apart as no released price.
$db->update('mailsuggest', ['text' => "Ihr Budget von 1.240,00\u{00A0}EUR haben wir notiert."], ['mailmessageid = ?' => $ask]);
$flagged = $service(3201)->state($message(3201, $ask))['amounts'];
$db->update('mailsuggest', ['text' => REPLY], ['mailmessageid = ?' => $ask]);
check($flagged === ["1.240,00 EUR"] && $service(3201)->state($message(3201, $ask))['amounts'] === [], 'Amounts not named by the guidelines shown apart');
// The user's note names 240,00 EUR: 1 240,00 EUR in the text is still shown apart, never covered by its end.
$db->update('mailsuggest', ['text' => "Für Sie 1 240,00 EUR, die Pauschale 240,00 EUR.", 'instruction' => 'Pauschale 240,00 EUR nennen'], ['mailmessageid = ?' => $ask]);
$flagged = $service(3201)->state($message(3201, $ask))['amounts'];
$db->update('mailsuggest', ['text' => REPLY, 'instruction' => null], ['mailmessageid = ?' => $ask]);
check($flagged === ['1 240,00 EUR'], 'A grouped amount is warned about whole, though the note names its end: ' . json_encode($flagged, JSON_UNESCAPED_UNICODE));
// Two windows of the same page: the second request names the shown suggestion and starts nothing new.
$tabCalls = count($provider->sent);
check($service(3201)->request($message(3201, $ask), 'standard', 0, '', $service(3201)->state($message(3201, $ask))['shown'] ?? '') === 'suggest_changed' && (int)$row($ask)['generation'] === 1 && $row($ask)['state'] === 'done',
	'An old form (no suggestion shown yet) renews nothing');

// --- Into a new reply draft; a second click, an old form and a second window -----------------------------------------------
$drafts = static fn(int $id) => (int)$db->fetchOne('SELECT COUNT(*) FROM maildraft WHERE sourceid = ?', [$id]);
check(fails(fn() => $service(3202)->take($message(3202, $ask), 1, 'new')) === 'MAIL_DENIED/403' && fails(fn() => $service(3201)->take($message(3201, $second), 1, 'new')) === 'MAIL_SUGGEST_CHANGED/0'
	&& fails(fn() => $service(3201)->take($message(3201, $ask), 2, 'new')) === 'MAIL_SUGGEST_CHANGED/0' && $drafts($ask) === 0,
	'Nothing to take for an editor without sending, another message or a generation not shown');
$draft = $service(3201)->take($message(3201, $ask), 1, 'new');
$stored = $db->fetchRow('SELECT * FROM maildraft WHERE id = ?', [$draft['id']]);
check(!$draft['taken'] && $stored['kind'] === 'reply' && (int)$stored['sourceid'] === $ask && (int)$stored['mailboxid'] === $team && (int)$stored['userid'] === 3201 && $stored['state'] === 'open'
	&& $stored['recipients'] === 'einkauf@kunde.test' && $stored['cc'] === '' && $stored['bcc'] === '' && str_starts_with($stored['subject'], 'Re: Angebot Verdampfer') && str_starts_with($stored['body'], Mail_Service_Suggest::html(REPLY))
	&& substr_count($stored['body'], 'Ihr Team') === 1 && substr_count($stored['body'], 'Wie lang ist die Lieferzeit?') === 1 && (int)$row($ask)['draftid'] === $draft['id'],
	'A new reply draft: recipients, subject, the suggestion above signature (once) and quote, from the mailbox');
$again = $service(3201)->take($message(3201, $ask), 1, 'new');
check($again === ['id' => $draft['id'], 'revision' => 1, 'taken' => true, 'replaced' => false] && $drafts($ask) === 1 && (string)$db->fetchOne('SELECT body FROM maildraft WHERE id = ?', [$draft['id']]) === $stored['body'],
	'A second click or a second window opens the same draft: no second draft, the text not put in twice');
$state = $service(3201)->state($message(3201, $ask));
check((int)$state['draft']['id'] === $draft['id'] && $state['draft']['state'] === 'open' && count($state['targets']) === 1, 'The page offers to open that draft');
check(!$db->fetchOne('SELECT COUNT(*) FROM mailsend WHERE draftid = ?', [$draft['id']]), 'Nothing sent');

// --- A new suggestion into the draft the user chose -------------------------------------------------------------------------
// The author wrote something meanwhile; a newer reply-to-all draft exists too: never chosen silently.
$actor(3201);
$compose = new Mail_Service_Compose();
$typed = $compose->save($draft['id'], $draft['revision'], ['identity' => 'mailbox:' . $team, 'recipients' => 'einkauf@kunde.test', 'cc' => 'chef@kunde.test', 'subject' => $stored['subject'], 'body' => '<p>Eigener Satz.</p>' . $stored['body']]);
$all = $compose->save(0, 0, ['kind' => 'replyall', 'sourceid' => $ask, 'identity' => 'mailbox:' . $team, 'recipients' => 'einkauf@kunde.test, lager@kunde.test', 'subject' => 'Re: alle', 'body' => '<p>An alle.</p>']);
$db->update('maildraft', ['modified' => gmdate('Y-m-d H:i:s', time() + 60)], ['id = ?' => $all['id']]);
$provider->answers = [['status' => 'ok', 'data' => ['reply' => 'Zweiter Vorschlag', 'missing' => ''], 'usage' => ['input' => 10, 'output' => 5]]];
check($service(3201)->request($message(3201, $ask), 'standard', 1, '', $service(3201)->state($message(3201, $ask))['shown'] ?? '') === 'suggest_requested' && $run()['done'] === 1 && (int)$row($ask)['generation'] === 2 && $row($ask)['draftid'] === null, 'A new suggestion on request');
$state = $service(3201)->state($message(3201, $ask));
$keys = array_column($state['targets'], 'key', 'kind');
check(count($state['targets']) === 2 && $state['targets'][0]['kind'] === 'replyall' && $state['targets'][0]['recipients'] === 'einkauf@kunde.test, lager@kunde.test' && $state['targets'][1]['cc'] === 'chef@kunde.test'
	&& $keys['reply'] === $draft['id'] . ':' . $typed['revision'], 'Both open drafts offered with their recipients, newest first');
$replyAll = (string)$db->fetchOne('SELECT body FROM maildraft WHERE id = ?', [$all['id']]);
check(fails(fn() => $service(3201)->take($message(3201, $ask), 2, 'new')) === 'MAIL_SUGGEST_CHOOSE/0' && fails(fn() => $service(3201)->take($message(3201, $ask), 2, '')) === 'MAIL_SUGGEST_CHOOSE/0'
	&& $drafts($ask) === 2 && $row($ask)['draftid'] === null, 'A form that offered no draft (or no choice) is refused: the user chooses');
// Too long for the chosen draft: refused, the draft unchanged.
$db->update('maildraft', ['body' => str_repeat('x', Mail_Service_Compose::MAX_BODY - 10)], ['id = ?' => $draft['id']]);
check(fails(fn() => $service(3201)->take($message(3201, $ask), 2, $keys['reply'])) === 'MAIL_COMPOSE_BODY_TOO_LONG/0' && strlen((string)$db->fetchOne('SELECT body FROM maildraft WHERE id = ?', [$draft['id']])) === Mail_Service_Compose::MAX_BODY - 10,
	'A draft without room is not changed');
$db->update('maildraft', ['body' => '<p>Eigener Satz.</p>' . $stored['body']], ['id = ?' => $draft['id']]);
// The draft changed after the page was shown (an editor window saved): the suggestion stays, the page shows the drafts anew.
$typed2 = $compose->save($draft['id'], $typed['revision'], ['identity' => 'mailbox:' . $team, 'recipients' => 'einkauf@kunde.test', 'cc' => 'chef@kunde.test', 'subject' => $stored['subject'], 'body' => '<p>Noch ein Satz.</p><p>Eigener Satz.</p>' . $stored['body']]);
$current = (string)$db->fetchOne('SELECT body FROM maildraft WHERE id = ?', [$draft['id']]);
check(fails(fn() => $service(3201)->take($message(3201, $ask), 2, $keys['reply'])) === 'MAIL_DRAFT_CONFLICT/409' && (string)$db->fetchOne('SELECT body FROM maildraft WHERE id = ?', [$draft['id']]) === $current
	&& $row($ask)['state'] === 'done' && $row($ask)['draftid'] === null, 'A stale revision: nothing changed, the suggestion stays');
// The take and its record together: a failure of the record leaves the draft as it was.
$db->query("CREATE TRIGGER suggest_test_fail BEFORE UPDATE ON mailsuggest FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test'");
$key = $draft['id'] . ':' . $typed2['revision'];
$failed = fails(fn() => $service(3201)->take($message(3201, $ask), 2, $key));
$failedNew = fails(fn() => $service(3201)->take($message(3201, $ask), 2, 'another'));
$db->query('DROP TRIGGER suggest_test_fail');
check(str_contains($failed, 'test') && str_contains($failedNew, 'test') && (string)$db->fetchOne('SELECT body FROM maildraft WHERE id = ?', [$draft['id']]) === $current
	&& (int)$db->fetchOne('SELECT revision FROM maildraft WHERE id = ?', [$draft['id']]) === $typed2['revision'] && $drafts($ask) === 2 && $row($ask)['draftid'] === null,
	'A failure between the draft and its record: neither the chosen nor a new draft is written');
$into = $service(3201)->take($message(3201, $ask), 2, $key);
$body = (string)$db->fetchOne('SELECT body FROM maildraft WHERE id = ?', [$draft['id']]);
$target = $db->fetchRow('SELECT recipients, cc, bcc, subject, mailboxid FROM maildraft WHERE id = ?', [$draft['id']]);
check($into === ['id' => $draft['id'], 'revision' => $typed2['revision'] + 1, 'taken' => false, 'replaced' => false] && $body === '<p>Zweiter Vorschlag</p><p></p>' . $current
	&& $target == ['recipients' => 'einkauf@kunde.test', 'cc' => 'chef@kunde.test', 'bcc' => '', 'subject' => $stored['subject'], 'mailboxid' => $team]
	&& (string)$db->fetchOne('SELECT body FROM maildraft WHERE id = ?', [$all['id']]) === $replyAll && $drafts($ask) === 2 && (int)$row($ask)['draftid'] === $draft['id'],
	'Into the chosen reply draft, above everything it holds; recipients, sender and the reply-to-all draft untouched');
// An editor window still on the earlier revision learns of the change instead of overwriting it.
check(fails(fn() => $compose->save($draft['id'], $typed2['revision'], ['identity' => 'mailbox:' . $team, 'body' => '<p>Alt</p>'])) === 'MAIL_DRAFT_CONFLICT/409'
	&& (string)$db->fetchOne('SELECT body FROM maildraft WHERE id = ?', [$draft['id']]) === $body, 'The open editor gets a conflict; the suggestion stays');
// Sent: the suggestion leads to the sent reply, never into another draft; discarded: it may go into a new one.
$db->update('maildraft', ['state' => 'sent'], ['id = ?' => $draft['id']]);
check($service(3201)->take($message(3201, $ask), 2, 'another') === ['id' => $draft['id'], 'revision' => $typed2['revision'] + 1, 'taken' => true, 'replaced' => false] && $drafts($ask) === 2
	&& $service(3201)->state($message(3201, $ask))['draft']['state'] === 'sent', 'After sending: the sent reply, no new draft');
$db->update('maildraft', ['state' => 'discarded'], ['id IN (?)' => [$draft['id'], $all['id']]]);
$fresh = $service(3201)->take($message(3201, $ask), 2, 'new');
check(!$fresh['taken'] && $fresh['id'] !== $draft['id'] && $drafts($ask) === 3 && (int)$row($ask)['draftid'] === $fresh['id'] && $service(3201)->state($message(3201, $ask))['draft']['id'] == $fresh['id'],
	'After discarding: into a new reply draft');
check(count($provider->sent) === $tabCalls + 1 && !$db->fetchOne('SELECT COUNT(*) FROM mailsend WHERE sourceid = ?', [$ask]), 'Exactly one further provider call; nothing sent');
$db->query('DELETE FROM maildraft WHERE sourceid = ?', [$ask]);

// --- Guidelines changed after the request: shown as such, neither written nor taken, no call without the user ---------------
$db->update('mailsuggest', ['draftid' => null], ['mailmessageid = ?' => $ask]);
$version = (int)Mail_Service_Suggest::guideline($db, 1)['version'];
check($save($version, 'Wir siezen. Neu.') === 'saved' && $service(3201)->state($message(3201, $ask))['basis'] && fails(fn() => $service(3201)->take($message(3201, $ask), 2, 'new')) === 'MAIL_SUGGEST_BASIS/0'
	&& $drafts($ask) === 0, 'Guidelines changed: the suggestion is marked and not taken');
$count = count($provider->sent);
check($service(3201)->request($message(3201, $ask), 'standard', 2, '', $service(3201)->state($message(3201, $ask))['shown'] ?? '') === 'suggest_requested' && $save($version + 1, '') === 'saved' && ($result = $run())['calls'] === 0 && $result['failed'] === 1
	&& $row($ask)['error'] === 'basis' && $service(3201)->state($message(3201, $ask))['basis'] && count($provider->sent) === $count, 'Withdrawn before the run: failed as changed basis, without a call');
$provider->during = static function () use ($save, $version): void { $save($version + 2, 'Wir siezen. Wieder da.'); };
check($service(3201)->request($message(3201, $ask), 'standard', 3, '', $service(3201)->state($message(3201, $ask))['shown'] ?? '') === 'suggest_requested' && ($result = $run())['calls'] === 1 && $result['failed'] === 1 && $row($ask)['error'] === 'basis' && $row($ask)['text'] === null,
	'Changed during the call (a new version after a withdrawal): the text is not kept');
$provider->during = null;
// A first version after a request without any (0 to 1) counts the same way.
$service(3201)->request($message(3201, $ask), 'standard', 4, '', $service(3201)->state($message(3201, $ask))['shown'] ?? '');
$db->update('mailsuggest', ['guideline' => 0], ['mailmessageid = ?' => $ask]);
check($run()['calls'] === 0 && $row($ask)['error'] === 'basis', 'Requested without guidelines, a first version since: asked anew');
$request0 = (int)$row($ask)['generation'];

// --- Rights: the same rule before, during and after the call --------------------------------------------------------------------
$admin = static function () use ($actor): Mail_Service_Mailbox { mailActor(3206, 1, 1); return new Mail_Service_Mailbox(); };
$ask0 = static fn() => (int)$row($ask)['generation'];
// The send right alone, withdrawn and given back in the same second: the request stays ended, no call.
$service(3201)->request($message(3201, $ask), 'standard', $ask0(), '', $service(3201)->state($message(3201, $ask))['shown'] ?? '');
$admin()->sending($team, 3201, false, false);
$ended = $row($ask)['state'];
$admin()->sending($team, 3201, true, false);
$count = count($provider->sent);
check($ended === 'discarded' && $run()['calls'] === 0 && $row($ask)['state'] === 'discarded' && count($provider->sent) === $count, 'Send right withdrawn and given back: ended at once, not revived, no call');
// The edit right the same way.
$service(3201)->request($message(3201, $ask), 'standard', $ask0(), '', $service(3201)->state($message(3201, $ask))['shown'] ?? '');
$admin()->permission($team, 3201, false);
$ended = $row($ask)['state'];
$admin()->permission($team, 3201, true);
check($ended === 'discarded' && $run()['calls'] === 0 && $row($ask)['state'] === 'discarded', 'Edit right withdrawn and given back: ended, not revived');
// The send right withdrawn during the call (directly, without the service): the text is not kept.
$service(3201)->request($message(3201, $ask), 'standard', $ask0(), '', $service(3201)->state($message(3201, $ask))['shown'] ?? '');
$provider->during = static function () use ($db, $team): void { $db->update('mailboxuser', ['cansend' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 3201]); };
$result = $run();
$provider->during = null;
check($result['calls'] === 1 && $result['discarded'] === 1 && $row($ask)['state'] === 'discarded' && $row($ask)['text'] === null, 'Send right withdrawn during the call: discarded');
$db->update('mailboxuser', ['cansend' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 3201]);
// Written, then the send right withdrawn: neither shown nor taken; shown again once given back.
$service(3201)->request($message(3201, $ask), 'standard', $ask0(), '', $service(3201)->state($message(3201, $ask))['shown'] ?? '');
$run();
$db->update('mailboxuser', ['cansend' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 3201]);
check($row($ask)['state'] === 'done' && $service(3201)->state($message(3201, $ask)) === null && fails(fn() => $service(3201)->take($message(3201, $ask), $ask0(), 'new')) === 'MAIL_DENIED/403' && $drafts($ask) === 0,
	'Written, then the send right withdrawn: not shown, not taken');
$db->update('mailboxuser', ['cansend' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 3201]);
// The account deactivated (before the run) and the end of all rights of a user (Mail_Service_Ai::revoke()).
$service(3201)->request($message(3201, $ask), 'standard', $ask0(), '', $service(3201)->state($message(3201, $ask))['shown'] ?? '');
$db->update('user', ['activated' => 0], ['id = ?' => 3201]);
check($run()['discarded'] === 1 && $row($ask)['state'] === 'discarded', 'Account deactivated: discarded without a call');
$db->update('user', ['activated' => 1], ['id = ?' => 3201]);
$service(3201)->request($message(3201, $ask), 'standard', $ask0(), '', $service(3201)->state($message(3201, $ask))['shown'] ?? '');
$db->beginTransaction();
Mail_Service_Ai::revoke($db, 1, 3201, null, 3206);
$db->commit();
check($row($ask)['state'] === 'discarded', 'Deactivation, deletion or move of the account: ended in the same transaction');
// Another tenant selected (tenant switch): no access at all.
check(fails(fn() => $service(3201, 2)) === 'MAIL_DENIED/403', 'Tenant switched: nothing offered');
// The release of the mailbox ended: queued suggestions end with it.
$service(3201)->request($message(3201, $ask), 'standard', $ask0(), '', $service(3201)->state($message(3201, $ask))['shown'] ?? '');
$admin()->ai($team, 'off', false);
check($row($ask)['state'] === 'discarded', 'Hints of the mailbox switched off: ended');
$admin()->ai($team, 'manual', true);

// --- A personal mailbox: its owner takes the suggestion into a reply from it ---------------------------------------------------
$service(3205)->request($message(3205, $own), 'personal', 0, '', $service(3205)->state($message(3205, $own))['shown'] ?? '');
$run();
$personal = $service(3205)->take($message(3205, $own), 1, 'new');
check($row($own, 3205)['state'] === 'done' && (int)$db->fetchOne('SELECT mailboxid FROM maildraft WHERE id = ?', [$personal['id']]) === $private && $drafts($own) === 1, 'Personal mailbox: into a reply from it');
mailActor(3205, 1);
$service(3205)->request($message(3205, $own), 'standard', 1, '', $service(3205)->state($message(3205, $own))['shown'] ?? '');
(new Mail_Service_Mailbox())->ai($private, 'off', false);
check($row($own, 3205)['state'] === 'discarded', 'Release ended by its owner: ended');
mailActor(3205, 1);
(new Mail_Service_Mailbox())->ai($private, 'manual', true);
$db->query('DELETE FROM maildraft WHERE sourceid = ?', [$own]);

// --- Refusals by the worker: invented, limit, rights, access errors ------------------------------------------------------
$request = static function (int $id, string $tone = 'standard', int $user = 3201) use ($service, $message, $row, $db): void {
	if ($row($id, $user)) $db->update('mailsuggest', ['state' => 'done'], ['id = ?' => (int)$row($id, $user)['id']]);
	check($service($user)->request($message($user, $id), $tone, (int)($row($id, $user)['generation'] ?? 0), '', $service($user)->state($message($user, $id))['shown'] ?? '') === 'suggest_requested', 'Requested');
};
$request($ask);
$generation = (int)$row($ask)['generation'] - $request0;
$provider->answers = [['status' => 'ok', 'data' => ['reply' => 'Bitte überweisen Sie 980,00 EUR an DE89 3704 0044 0532 0130 00.', 'missing' => ''], 'usage' => ['input' => 10, 'output' => 5]]];
$result = $run();
$failure = $db->fetchRow('SELECT error, detail, count FROM mailaifailure WHERE clientid = 1 AND detail = ?', ['invented']);
check($result['failed'] === 1 && $row($ask)['state'] === 'failed' && $row($ask)['error'] === 'invalid' && $row($ask)['detail'] === 'invented' && $row($ask)['text'] === null && $generation > 0
	&& $failure == ['error' => 'invalid', 'detail' => 'invented', 'count' => 1], 'Invented bank data and amount: refused, counted by code without any content');
// The daily limit reached: stays queued, nothing sent.
$request($ask);
$db->query('UPDATE mailaiusage SET calls = 50 WHERE clientid = 1');
$count = count($provider->sent);
$result = $run();
check($result['calls'] === 0 && $result['queued'] === 1 && $row($ask)['state'] === 'queued' && count($provider->sent) === $count, 'Daily limit reached: queued, not sent');
$db->query('UPDATE mailaiusage SET calls = 2 WHERE clientid = 1');
// The edit permission withdrawn during the call: the text is not kept.
$provider->during = static function () use ($db, $team): void { $db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 3201]); };
$result = $run();
$provider->during = null;
check($result['calls'] === 1 && $result['discarded'] === 1 && $row($ask)['state'] === 'discarded' && $row($ask)['text'] === null, 'Right withdrawn during the call: discarded');
$db->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 3201]);
// Withdrawn before: discarded without a call; a changed message as well.
$request($ask);
$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 3201]);
$count = count($provider->sent);
check($run()['discarded'] === 1 && $row($ask)['state'] === 'discarded' && count($provider->sent) === $count, 'Right withdrawn before: discarded without a call');
$db->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 3201]);
$request($ask);
$db->update('mailsuggest', ['rawsha256' => str_repeat('0', 64)], ['id = ?' => (int)$row($ask)['id']]);
check($run()['discarded'] === 1 && $service(3201)->state($message(3201, $ask))['row'] === null, 'A suggestion of another version of the message is neither sent nor shown');
// An error of the access ends the suggestion and stops the tenant for this run; its other suggestions wait.
$request($ask);
$service(3201)->request($message(3201, $second), 'standard', 0, '', $service(3201)->state($message(3201, $second))['shown'] ?? '');
$provider->answers = [['status' => 'auth', 'data' => null, 'usage' => null, 'reason' => null]];
$blocked = [];
$result = Mail_Service_Suggest::run($db, $providers, 5, $blocked);
check($result['calls'] === 1 && $result['failed'] === 1 && $blocked === [1 => 'auth'] && $row($ask)['error'] === 'auth' && $row($second)['state'] === 'queued', 'Access error: this one failed, the tenant waits');
// A key that cannot be opened: nothing sent, the tenant blocked.
$noKey = static fn(int $client, array $access): ?DEEC_Ai_Provider => null;
$blocked = [];
check(Mail_Service_Suggest::run($db, $noKey, 5, $blocked)['calls'] === 0 && $blocked === [1 => 'key'] && $row($second)['state'] === 'queued', 'Key not readable: queued, tenant blocked');
// Messages the AI cannot read end as manual without a call.
$long = $import($team, 'Nur Anhang', '');
$service(3201)->request($message(3201, $long), 'standard', 0, '', $service(3201)->state($message(3201, $long))['shown'] ?? '');
$db->update('mailsuggest', ['requested' => gmdate('Y-m-d H:i:s', time() - 120)], ['mailmessageid = ?' => $long]);

// --- In the worker run: suggestions first, within the calls per run; the operator's stop ---------------------------------------
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $team, 'mailmessageid' => $second, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$second]), 'origin' => 'manual',
	'requestedby' => 3201, 'state' => 'waiting', 'created' => $now, 'requested' => $now]);
$settings("[ai]\ncalls_per_run = 1\n");
$count = count($provider->sent);
$result = (new Mail_Service_AiWorker($db))->run($providers);
check($result['calls'] === 1 && $result['suggested']['calls'] === 1 && $result['suggested']['manual'] === 1 && $row($long)['state'] === 'failed' && $row($long)['error'] === 'manual'
	&& $row($second)['state'] === 'done' && $db->fetchOne('SELECT state FROM mailai WHERE mailmessageid = ?', [$second]) === 'waiting' && count($provider->sent) === $count + 1,
	'A requested suggestion before a check, within the calls per run; unreadable message ended without a call');
$settings("[ai]\ncalls_per_run = 5\n");
$provider->answers = [['status' => 'ok', 'data' => ['category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => 'ja', 'summary' => 'Bittet um einen Preis.', 'next_step' => '', 'deadline' => ''],
	'usage' => ['input' => 300, 'output' => 40]]];
$result = (new Mail_Service_AiWorker($db))->run($providers);
check($result['suggested']['calls'] === 0 && $result['calls'] === 1 && $db->fetchOne('SELECT state FROM mailai WHERE mailmessageid = ?', [$second]) === 'done', 'Then the check');
$request($second);
$settings("[ai]\nenabled = off\n");
$result = (new Mail_Service_AiWorker($db))->run($providers);
check($result['stopped'] === 'disabled' && $result['suggested'] === null && $row($second)['state'] === 'queued', 'Stopped by the operator: no suggestion written');
$settings("[ai]\ncalls_per_run = 5\n");
// Expiry after a day; an interrupted call.
$db->update('mailsuggest', ['requested' => gmdate('Y-m-d H:i:s', time() - 86401)], ['mailmessageid = ?' => $second]);
$request($ask);
$db->update('mailsuggest', ['state' => 'running', 'started' => gmdate('Y-m-d H:i:s', time() - 601)], ['mailmessageid = ?' => $ask]);
$result = $run();
check($result['discarded'] === 1 && $result['failed'] === 1 && $row($second)['state'] === 'discarded' && $row($ask)['error'] === 'interrupted' && $result['calls'] === 0, 'Queued for a day: dropped; a call without an end: failed');
$status = (new Mail_Service_AiWorker($db))->status();
check(isset($status['suggestions']['failed']) && !str_contains(json_encode($status), 'Verdampfer') && !str_contains(json_encode($status), 'einkauf@'), 'Status counts suggestions, without content');

// The suggestion goes with its message.
check($db->fetchOne("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'mailsuggest_message'") === 'CASCADE', 'Removed with its message');
// Later suites expect no mailbox of these with hints switched on.
$db->update('mailbox', ['aimode' => 'off'], ['id IN (?)' => [$team, $private]]);
$db->query('DELETE FROM mailguideline WHERE clientid = 1');
echo "PASS: $checks reply suggestion checks\n";
