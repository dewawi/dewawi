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

const AUTO = "Guten Tag,\n\nvielen Dank für Ihre Nachricht. Wir melden uns bei Ihnen.\n\nMit freundlichen Grüßen";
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
// Version 7 (user decision E-A5): a result still to be found out is never stated as certain, and contradicting values are
// asked for, in every suggestion (not only with known details of the conversation).
check(Mail_Service_Suggest::VERSION === 7 && str_contains($standard = Mail_Service_Suggest::instruction('', 'standard'), 'Ein Ergebnis, das wir erst noch prüfen, ermitteln oder bestätigen müssen')
	&& str_contains($standard, 'nennst du nie als feststehend') && str_contains($standard, 'widersprüchliche Werte, übernimm keinen davon, frage gezielt nach'),
	'Instruction version 7: pending results never stated, contradicting values asked for');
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
$senderless = static fn(int $user, int $id) => $service($user)->blocked($message($user, $id));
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
check($senderless(3202, $ask) === 'send_denied' && $senderless(3205, $own) === 'missing' && $senderless(3201, $ask) === null && $senderless(3203, $ask) === null && $senderless(3201, $archived) === null,
	'Why none can be requested only for want of a sender: the problem of the sender; nothing for whoever may request one, readers or outside the INBOX');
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
$provider->answers = [['status' => 'ok', 'data' => ['category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => 'ja', 'reply_kind' => ['schriftlich'], 'summary' => 'Bittet um einen Preis.', 'next_step' => '', 'deadline' => ''],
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

// --- Replies prepared without a request: both switches, the responsible user, once per message and version ----------------
// Company switch (Admin_Service_Ai::saveAutosuggest()) and mailbox switch (Mail_Service_Mailbox::reply()), both off by
// default; a message checked with "reply needed" that an employee took or was assigned, or in a personal mailbox.
$db->query('DELETE FROM mailaiusage WHERE clientid = 1');
$settings("[ai]\ncalls_per_run = 5\n");
// A neutral answer of the stand-in for these messages; left unused answers never reach a later check.
$auto = ['status' => 'ok', 'data' => ['reply' => AUTO, 'missing' => ''], 'usage' => ['input' => 600, 'output' => 80]];
$prepare = static function (int $budget = 5, ?callable $with = null) use ($db, $providers, $provider, $auto): array {
	$provider->answers = array_fill(0, $budget, $auto);
	$blocked = [];
	try { return Mail_Service_Suggest::run($db, $with ?? $providers, $budget, $blocked, true); } finally { $provider->answers = []; }
};
// $kinds: the kinds of the response (version 5); null for a result of an earlier version, which prepares as before.
$checked = static function (int $id, ?string $at = null, string $reply = 'ja', string $category = 'Angebotsanfrage', ?string $kinds = 'schriftlich') use ($db): void {
	$at ??= gmdate('Y-m-d H:i:s');
	$m = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$id]);
	$db->query('DELETE FROM mailai WHERE mailmessageid = ?', [$id]);
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => (int)$m['mailboxid'], 'mailmessageid' => $id, 'rawsha256' => $m['rawsha256'], 'origin' => 'auto', 'state' => 'done', 'category' => $category,
		'priority' => 'normal', 'reply' => $reply, 'replykind' => $reply === 'ja' ? $kinds : '', 'summary' => 'Bittet um ein Angebot.', 'created' => $at, 'requested' => $at, 'finished' => $at, 'checked' => $at]);
};
$work = static function (int $user, int $id, string $action, ?int $target = null) use ($db): void {
	mailActor($user, 1);
	(new Mail_Model_Inbox())->work($id, $action, (int)$db->fetchOne('SELECT workrevision FROM mailmessage WHERE id = ?', [$id]), $target);
};
$company = static function (bool $on) use ($db): void { mailActor(3206, 1, 1); Admin_Service_Ai::current()->saveAutosuggest((int)Mail_Service_Ai::access($db, 1)['revision'], $on); };
$listed = static fn(int $user, array $ids) => Mail_Service_Suggest::prepared($db, 1, $user, $ids);
$preparing = static fn(int $user, int $id) => $service($user)->state($message($user, $id))['preparing'] ?? null;
// Why no reply is prepared without a request (state()['unprepared']); 'none' when the user may not request one.
$why = static fn(int $user, int $id) => ($state = $service($user)->state($message($user, $id))) === null ? 'none' : $state['unprepared'];
$sentBefore = (int)$db->fetchOne('SELECT COUNT(*) FROM mailsend');
$first = $import($team, 'Anfrage Kühlzelle', "Guten Tag,\nbitte senden Sie ein Angebot für eine Kühlzelle.\nGruß, Frau Süd");
$checked($first);
$work(3201, $first, 'take');
$count = count($provider->sent);
check(Mail_Service_Ai::access($db, 1)['autosuggest'] === false && (int)$db->fetchOne('SELECT autosuggest FROM mailbox WHERE id = ?', [$team]) === 0 && $prepare()['calls'] === 0
	&& $row($first) === null && $listed(3201, [$first]) === [] && $preparing(3201, $first) === false && $why(3201, $first) === 'off' && $why(3202, $first) === 'none' && $why(3203, $first) === 'none',
	'Both switches off by default: nothing prepared, nothing shown as preparing; why only to whoever may request one');
// Who may switch: the mailbox's AI setters (administrators of a shared one, the owner of a personal one), the company's
// administrators; on only with an active access and released hints that are not off.
mailActor(3201, 1);
$refused = [fails(fn() => (new Mail_Service_Mailbox())->reply($team, true)), fails(fn() => (new Mail_Service_Mailbox())->reply($private, true))];
check(!array_diff($refused, ['MAIL_DENIED/403', 'MAIL_NOT_FOUND/404']), 'Editor: neither a shared nor another one\'s personal mailbox: ' . implode(', ', $refused));
mailActor(3204, 2);
check(in_array(fails(fn() => (new Mail_Service_Mailbox())->reply($team, true)), ['MAIL_DENIED/403', 'MAIL_NOT_FOUND/404'], true), 'Other tenant: refused');
mailActor(3201, 1);
check(Admin_Service_Ai::current() === null, 'The company switch only for administrators');
$admin()->ai($team, 'off', false);
check(fails(fn() => $admin()->reply($team, true)) === 'MAIL_AI_UNAVAILABLE/0', 'Hints of the mailbox off: not switched on');
$admin()->ai($team, 'manual', true);
$grant(50, false);
check(fails(fn() => $admin()->reply($team, true)) === 'MAIL_AI_UNAVAILABLE/0' && fails(fn() => $company(true)) === 'ADMIN_AI_AUTOSUGGEST_UNAVAILABLE/0', 'Access off: neither switched on');
$grant();
$admin()->reply($team, true);
check((int)$db->fetchOne('SELECT autosuggest FROM mailbox WHERE id = ?', [$team]) === 1 && $db->fetchOne("SELECT COUNT(*) FROM mailboxlog WHERE mailboxid = ? AND action = 'reply_on'", [$team]) == 1
	&& $prepare()['calls'] === 0 && $row($first) === null, 'Mailbox switched on and logged; the company not yet: nothing prepared');
$company(true);
check(Mail_Service_Ai::access($db, 1)['autosuggest'] === true && $db->fetchOne("SELECT COUNT(*) FROM mailaiaccesslog WHERE clientid = 1 AND action = 'autosuggest_on'") == 1, 'Company switched on and logged');
// Checked and taken before the switches were on: not prepared; taken anew since: prepared.
$db->update('mailmessage', ['workchanged' => gmdate('Y-m-d H:i:s', time() - 60)], ['id = ?' => $first]);
$db->update('mailai', ['checked' => gmdate('Y-m-d H:i:s', time() - 120)], ['mailmessageid = ?' => $first]);
check($prepare()['calls'] === 0 && $row($first) === null && $listed(3201, [$first]) === [] && $why(3201, $first) === 'before', 'Checked and taken before the switches: nothing prepared');
$work(3201, $first, 'release');
$work(3201, $first, 'take');
check($listed(3201, [$first]) === [$first => 'preparing'] && $preparing(3201, $first) === true && $why(3201, $first) === null && $listed(3202, [$first]) === [] && $calls() === 0,
	'Taken since: shown to its user as being prepared before the worker starts, no reason; no call');
$result = $prepare();
$done = $row($first);
check($result['calls'] === 1 && $result['done'] === 1 && $done['state'] === 'done' && $done['origin'] === 'assign' && $done['tone'] === 'standard' && $done['instruction'] === null && $done['text'] === AUTO
	&& $done['draftid'] === null && $calls() === 1, 'Prepared once for its user, the default tone, no instruction, one call of the daily limit');
$state = $service(3201)->state($message(3201, $first));
check($state['text'] && !$state['preparing'] && !$state['basis'] && $state['draft'] === null && $listed(3201, [$first]) === [$first => 'ready'] && $row($first, 3202) === null
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailsend') === $sentBefore && !$db->fetchOne('SELECT COUNT(*) FROM maildraft WHERE sourceid = ?', [$first])
	&& $db->fetchOne('SELECT workstate FROM mailmessage WHERE id = ?', [$first]) === 'progress', 'Ready on opening, valid, in no draft; nothing sent, the message not done');
check($prepare()['calls'] === 0 && count($provider->sent) === $count + 1, 'Never prepared twice');
// Into a draft only by the user; a new request or a revision is the user's own (origin NULL).
$taken = $service(3201)->take($message(3201, $first), (int)$done['generation'], 'new');
check($listed(3201, [$first]) === [] && (int)$row($first)['draftid'] === $taken['id'], 'Taken by the user: no longer listed as ready');
$service(3201)->revise($message(3201, $first), (int)$row($first)['generation'], 'Kürzer', $service(3201)->state($message(3201, $first))['shown']);
check($row($first)['origin'] === null && $row($first)['state'] === 'queued', 'A revision is asked for by the user');
$work(3201, $first, 'done');
$db->query('DELETE FROM mailsuggest WHERE mailmessageid = ?', [$first]);
$db->query('DELETE FROM maildraft WHERE sourceid = ?', [$first]);

// Nobody took the request, no reply needed, advertising, already answered elsewhere: nothing; a personal mailbox: its owner.
$open = $import($team, 'Offene Anfrage', 'Bitte um ein Angebot für Ventile.');
$checked($open);
$no = $import($team, 'Zur Kenntnis', 'Nur zur Information.');
$checked($no, null, 'nein');
$work(3201, $no, 'take');
$ad = $import($team, 'Angebot der Woche', 'Jetzt kaufen.');
$checked($ad, null, 'ja', 'Werbung');
$work(3201, $ad, 'take');
$mine = $import($private, 'Rückfrage', 'Können Sie mir bitte ein Angebot schicken?');
$checked($mine);
// Since version 5 only a written reply is drafted: a call back, another action or internal work alone, or no kind, prepares none.
$call = $import($team, 'Bitte um Rückruf', 'Rufen Sie mich bitte zurück.');
$checked($call, null, 'ja', 'Service', 'handlung,rueckruf');
$work(3201, $call, 'take');
$inner = $import($team, 'Interne Klärung', 'Bitte intern klären.');
$checked($inner, null, 'ja', 'Service', 'intern');
$work(3201, $inner, 'take');
$none = $import($team, 'Ohne Art', 'Bitte um Rückmeldung.');
$checked($none, null, 'ja', 'Service', '');
$work(3201, $none, 'take');
check($prepare()['calls'] === 0 && $row($open) === null && $row($no) === null && $row($ad) === null && $row($mine, 3205) === null && $row($call) === null && $row($inner) === null && $row($none) === null,
	'Nobody responsible, no reply needed, advertising, only a call back, an action or internal work, no kind; a personal mailbox not switched on');
check($why(3201, $open) === 'nobody' && $why(3201, $no) === null && $why(3201, $ad) === 'advert' && $why(3201, $call) === 'kind' && $why(3201, $inner) === 'kind' && $why(3201, $none) === 'kind'
	&& $why(3205, $mine) === 'mailbox', 'Why: nobody took it, advertising, no written reply, the personal mailbox off; none where no reply is expected');
// A result of an earlier version (no kinds) prepares as before the kinds.
$older = $import($team, 'Ältere Prüfung', 'Bitte um ein Angebot für Ventile.');
$checked($older, null, 'ja', 'Angebotsanfrage', null);
$work(3201, $older, 'take');
$result = $prepare();
check($result['calls'] === 1 && $row($older)['state'] === 'done' && $row($older)['origin'] === 'review' && $row($call) === null && $row($inner) === null && $row($none) === null,
	'A result before version 5: prepared as before');
$work(3201, $older, 'done');
// The instruction version itself decides nothing (VM-193): a result of version 5 prepares as one of the current version.
$versions = [];
foreach ([5, Mail_Service_Ai::VERSION] as $version) {
	$versions[$version] = $import($team, "Prüfung Version $version", 'Bitte um ein Angebot für Pumpen.');
	$checked($versions[$version]);
	$db->update('mailai', ['version' => $version], ['mailmessageid = ?' => $versions[$version]]);
	$work(3201, $versions[$version], 'take');
}
check($prepare()['calls'] === 2 && array_map(static fn(int $id) => [$row($id)['state'] ?? null, $why(3201, $id)], $versions) === [5 => ['done', null], Mail_Service_Ai::VERSION => ['done', null]],
	'A result of version 5 prepares as one of the current version');
foreach ($versions as $id) $work(3201, $id, 'done');
mailActor(3201, 1);
check(in_array(fails(fn() => (new Mail_Service_Mailbox())->reply($private, true)), ['MAIL_DENIED/403', 'MAIL_NOT_FOUND/404'], true), 'Not by another user');
mailActor(3205, 1);
(new Mail_Service_Mailbox())->reply($private, true);
$checked($mine, null, 'ja', 'Angebotsanfrage', 'rueckruf,schriftlich');
$result = $prepare();
check($result['calls'] === 1 && $row($mine, 3205)['state'] === 'done' && $row($mine, 3205)['origin'] === 'review' && $row($open) === null && $row($call) === null && $row($none) === null,
	'Switched on by its owner: prepared for the owner after the check (a written reply beside a call back)');

// Taken or assigned anew between queueing and the call: dropped with its reason, never written for the earlier user.
$noKey = static fn(int $client, array $access): ?DEEC_Ai_Provider => null;
$again = $import($team, 'Anfrage Verflüssiger', 'Bitte ein Angebot für zwei Verflüssiger.');
$checked($again);
$work(3201, $again, 'take');
$result = $prepare(5, $noKey);
check($result['calls'] === 0 && $row($again)['state'] === 'queued' && $row($again)['origin'] === 'review' && $preparing(3201, $again) === true && $listed(3201, [$again]) === [$again => 'preparing'],
	'Queued for its user while the key cannot be opened');
$work(3201, $again, 'release');
$work(3201, $again, 'take');
$count = count($provider->sent);
check($prepare()['calls'] === 0 && $row($again)['state'] === 'discarded' && $row($again)['error'] === 'basis' && count($provider->sent) === $count, 'Released and taken anew before the call: dropped as changed, no call');
check($prepare()['calls'] === 0 && $row($again)['state'] === 'discarded' && $why(3201, $again) === 'dropped', 'A dropped one is not tried again, and says so');
$db->update('mailboxuser', ['cansend' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 3202]);
$moved = $import($team, 'Anfrage Ventile', 'Bitte ein Angebot für Ventile DN 25.');
$checked($moved, gmdate('Y-m-d H:i:s', time() - 60));
$work(3201, $moved, 'take');
$prepare(5, $noKey);
$work(3201, $moved, 'assign', 3202);
$result = $prepare();
check($row($moved)['state'] === 'discarded' && $row($moved)['error'] === 'denied' && $row($moved)['text'] === null && $row($moved, 3202)['state'] === 'done' && $row($moved, 3202)['origin'] === 'assign' && $result['calls'] === 1,
	'Assigned to a colleague before the call: the earlier user\'s is dropped, the new one gets it');
check($why(3201, $moved) === 'other', 'The earlier user: prepared only for whoever took it, no name');
// Written, then assigned to a colleague: it stays the earlier user's; the colleague is only told of it.
$kept = $import($team, 'Anfrage Kältemittel', 'Bitte ein Angebot für Kältemittel.');
$checked($kept);
$work(3201, $kept, 'take');
$prepare();
$work(3201, $kept, 'assign', 3202);
check($prepare()['calls'] === 0 && $row($kept)['state'] === 'done' && $row($kept, 3202) === null && $service(3201)->state($message(3201, $kept))['text']
	&& $service(3202)->state($message(3202, $kept))['colleagues'] === [['name' => 'Vorschlag 3201', 'done' => true]] && $preparing(3202, $kept) === false && $why(3202, $kept) === 'taken' && $why(3201, $kept) === null,
	'Written before: stays with the earlier user, the colleague only gets the hint and why');
$db->update('mailboxuser', ['cansend' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 3202]);
// A colleague without the send right is not responsible for a reply: nothing prepared.
$noSend = $import($team, 'Anfrage Dichtungen', 'Bitte ein Angebot für Dichtungen.');
$checked($noSend);
$work(3201, $noSend, 'assign', 3202);
check($prepare()['calls'] === 0 && $row($noSend, 3202) === null && $row($noSend) === null && $why(3201, $noSend) === 'other' && $why(3202, $noSend) === 'none' && $senderless(3202, $noSend) === 'send_denied',
	'Assigned to an editor without the send right: nobody gets one; the editor sees only that a sender is missing');
// One the user asked for already: nothing prepared beside it.
$asked = $import($team, 'Anfrage Filter', 'Bitte ein Angebot für Filter.');
$work(3201, $asked, 'take');
$service(3201)->request($message(3201, $asked), 'short', 0, '', $service(3201)->state($message(3201, $asked))['shown'] ?? '');
$checked($asked);
check($prepare()['calls'] === 0 && $row($asked)['origin'] === null && $row($asked)['tone'] === 'short' && $row($asked)['state'] === 'queued', 'Asked for already: nothing prepared beside it, the request unchanged');
$work(3201, $asked, 'done');
$db->query('DELETE FROM mailsuggest WHERE mailmessageid = ?', [$asked]);
// Credentials in the message: not sent, dropped with its reason, never tried again.
$secret = $import($team, 'Zugang', "Bitte um Angebot.\nPasswort: Sommer2026!");
$checked($secret);
$work(3201, $secret, 'take');
$count = count($provider->sent);
check($prepare()['calls'] === 0 && $row($secret)['state'] === 'discarded' && $row($secret)['error'] === 'manual' && count($provider->sent) === $count && $preparing(3201, $secret) === false,
	'Credentials in the message: nothing sent, dropped');

// People decided internal work or waiting (the matter): no reply is prepared, whatever the AI check read; before the
// selection, between queueing and the call and during the call. Their decision for a reply, or back to the hints, prepares
// it; one the user asks for is unaffected.
$decide = static function (int $user, int $id, string $need, string $waitingon = '') use ($db, $message): void {
	$revision = (int)$db->fetchOne('SELECT revision FROM mailfollow WHERE mailmessageid = ? AND userid = 0', [$id]);
	$item = $message($user, $id);
	(new Mail_Service_Follow(new DateTimeZone('Europe/Berlin')))->change($item, 'need', $need, $revision, $waitingon);
};
$count = count($provider->sent);
$inside = $import($private, 'Rückfrage intern', 'Können Sie mir bitte ein Angebot schicken?');
$checked($inside);
$decide(3205, $inside, 'internal');
$waits = $import($team, 'Anfrage Ventilator', 'Bitte ein Angebot für einen Ventilator.');
$checked($waits);
$work(3201, $waits, 'take');
$decide(3201, $waits, 'waiting', 'supplier');
check($prepare()['calls'] === 0 && $row($inside, 3205) === null && $row($waits) === null && $listed(3205, [$inside]) === [] && $listed(3201, [$waits]) === [] && $preparing(3201, $waits) === false
	&& count($provider->sent) === $count && $why(3205, $inside) === 'decided' && $why(3201, $waits) === 'decided', 'Internal work or waiting decided: nothing prepared, nothing shown as preparing, no call');
$decide(3205, $inside, 'reply');
$decide(3201, $waits, 'auto');
$result = $prepare();
check($result['calls'] === 2 && $row($inside, 3205)['state'] === 'done' && $row($waits)['state'] === 'done', 'A reply decided, or the hints again: prepared');
$later = $import($team, 'Anfrage Kompressor', 'Bitte ein Angebot für einen Kompressor.');
$checked($later);
$work(3201, $later, 'take');
$prepare(5, $noKey);
$decide(3201, $later, 'internal');
$count = count($provider->sent);
check($row($later)['origin'] === 'review' && $prepare()['calls'] === 0 && $row($later)['state'] === 'discarded' && $row($later)['error'] === 'denied' && count($provider->sent) === $count
	&& $preparing(3201, $later) === false, 'Decided between queueing and the call: dropped, no call');
$during = $import($team, 'Anfrage Kondensator', 'Bitte ein Angebot für einen Kondensator.');
$checked($during);
$work(3201, $during, 'take');
$provider->during = static function () use ($db, $during): void {
	$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => (int)$db->fetchOne('SELECT mailboxid FROM mailmessage WHERE id = ?', [$during]), 'mailmessageid' => $during, 'userid' => 0,
		'need' => 'waiting', 'waitingon' => 'customer', 'revision' => 1, 'changedby' => 3201, 'changed' => gmdate('Y-m-d H:i:s')]);
};
$result = $prepare();
$provider->during = null;
check($result['calls'] === 1 && $row($during)['state'] === 'discarded' && $row($during)['text'] === null, 'Decided during the call: the text is not kept');
$asked = $import($team, 'Anfrage Drossel', 'Bitte ein Angebot für eine Drossel.');
$checked($asked);
$work(3201, $asked, 'take');
$decide(3201, $asked, 'internal');
check($service(3201)->request($message(3201, $asked), 'standard', 0, '', $service(3201)->state($message(3201, $asked))['shown'] ?? '') === 'suggest_requested'
	&& $prepare()['calls'] === 0 && $row($asked)['origin'] === null && $row($asked)['state'] === 'queued', 'Asked for by the user: requested despite the decision, untouched by the preparation');
foreach ([$inside, $waits, $later, $during, $asked] as $id) $db->query('DELETE FROM mailsuggest WHERE mailmessageid = ?', [$id]);
$db->update('mailmessage', ['mark' => 'done'], ['id = ?' => $inside]);
$work(3201, $waits, 'done');
$work(3201, $later, 'done');
$work(3201, $during, 'done');
$work(3201, $asked, 'done');

// The send right lost or the switch turned off during the call: the text is not kept.
$during = $import($team, 'Anfrage Lüfter', 'Bitte ein Angebot für Lüfter.');
$checked($during);
$work(3201, $during, 'take');
$provider->during = static function () use ($db, $team): void { $db->update('mailboxuser', ['cansend' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 3201]); };
$result = $prepare();
$provider->during = null;
$db->update('mailboxuser', ['cansend' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 3201]);
check($result['calls'] === 1 && $row($during)['state'] === 'discarded' && $row($during)['text'] === null, 'Send right withdrawn during the call: discarded');
$off = $import($team, 'Anfrage Pumpe', 'Bitte ein Angebot für eine Pumpe.');
$checked($off);
$work(3201, $off, 'take');
$provider->during = static function () use ($db): void { $db->update('mailaiaccess', ['autosuggest' => 0], ['clientid = ?' => 1]); };
$result = $prepare();
$provider->during = null;
$db->update('mailaiaccess', ['autosuggest' => 1], ['clientid = ?' => 1]);
Mail_Service_Ai::reset();
check($result['calls'] === 1 && $row($off)['state'] === 'discarded' && $row($off)['text'] === null, 'Company switch off during the call: discarded');
// Switched off between queueing and the call: ended with its reason; written ones stay.
$wait = $import($team, 'Anfrage Regler', 'Bitte ein Angebot für einen Regler.');
$checked($wait);
$work(3201, $wait, 'take');
$prepare(5, $noKey);
$company(false);
check($row($wait)['state'] === 'discarded' && $row($wait)['error'] === 'off' && $row($kept)['state'] === 'done' && $listed(3201, [$wait]) === [], 'Company switched off: waiting ones ended, written ones stay');
$company(true);
$wait2 = $import($team, 'Anfrage Sensor', 'Bitte ein Angebot für einen Sensor.');
$checked($wait2);
$work(3201, $wait2, 'take');
$prepare(5, $noKey);
$admin()->reply($team, false);
check($row($wait2)['state'] === 'discarded' && $row($wait2)['error'] === 'off' && $preparing(3201, $wait2) === false, 'Mailbox switched off: ended');
$admin()->reply($team, true);
check(!$service(3201)->state($message(3201, $kept))['basis'], 'Switching does not make other suggestions stale');
// The hints of the mailbox switched off end its preparation too.
$admin()->ai($team, 'off', false);
check((int)$db->fetchOne('SELECT autosuggest FROM mailbox WHERE id = ?', [$team]) === 0 && (int)$db->fetchOne("SELECT COUNT(*) FROM mailboxlog WHERE mailboxid = ? AND action = 'reply_off'", [$team]) === 2, 'Hints off: preparation off, logged');
$admin()->ai($team, 'manual', true);
$admin()->reply($team, true);

// The daily limit reached: nothing queued, shown as waiting with its reason; the worker run: checks of new messages first.
$limit = $import($team, 'Anfrage Ventilator', 'Bitte ein Angebot für einen Ventilator.');
$checked($limit);
$work(3201, $limit, 'take');
$db->query("UPDATE mailaiusage SET calls = 50 WHERE clientid = 1");
$state = $service(3201)->state($message(3201, $limit));
check($prepare()['calls'] === 0 && $row($limit) === null && $state['preparing'] && $state['delay'] === 'limit', 'Daily limit reached: not queued, shown as waiting for the limit');
$db->query("UPDATE mailaiusage SET calls = 0 WHERE clientid = 1");
$db->query('DELETE FROM mailai WHERE mailmessageid = ?', [$limit]);
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $team, 'mailmessageid' => $limit, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$limit]), 'origin' => 'manual',
	'requestedby' => 3201, 'state' => 'waiting', 'created' => gmdate('Y-m-d H:i:s'), 'requested' => gmdate('Y-m-d H:i:s')]);
$provider->answers = [['status' => 'ok', 'data' => ['category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => 'ja', 'reply_kind' => ['schriftlich'], 'summary' => 'Bittet um ein Angebot.', 'next_step' => '', 'deadline' => ''],
	'usage' => ['input' => 300, 'output' => 40]], $auto];
$count = count($provider->sent);
$result = (new Mail_Service_AiWorker($db))->run($providers);
$provider->answers = [];
check($result['done'] === 1 && $result['prepared']['done'] === 1 && $result['calls'] === 2 && $row($limit)['origin'] === 'review' && $row($limit)['state'] === 'done'
	&& $provider->sent[$count]['schema'] !== Mail_Service_Suggest::schema() && $provider->sent[$count + 1]['schema'] === Mail_Service_Suggest::schema(), 'In the worker run: right after the check of the new message');
// Why no reply is prepared, in a shared ($a, taken by 3201) and a personal mailbox ($p of 3205): the first condition of the
// preparation that is not met, in its order; none once all are met (it is being prepared) or where no reply is expected.
$a = $import($team, 'Anfrage Ventilblock', 'Bitte ein Angebot für einen Ventilblock.');
$p = $import($private, 'Anfrage Ventilblock', 'Bitte ein Angebot für einen Ventilblock.');
$work(3201, $a, 'take');
$checked($a);
$checked($p);
$both = static fn(?string $reason) => $why(3201, $a) === $reason && $why(3205, $p) === $reason;
$back = static function (int $seconds) use ($db, $a, $p): void {
	$db->update('mailai', ['checked' => gmdate('Y-m-d H:i:s', time() - $seconds)], "mailmessageid IN ($a, $p)");
	$db->update('mailmessage', ['workchanged' => gmdate('Y-m-d H:i:s', time() - $seconds)], "id = $a");
};
$recheck = static function (string $reply = 'ja') use ($checked, $a, $p): void { $checked($a, null, $reply); $checked($p, null, $reply); };
check($both(null) && $preparing(3201, $a) === true && $preparing(3205, $p) === true && $row($a) === null && $row($p, 3205) === null && $why(3202, $a) === 'none' && $why(3203, $a) === 'none'
	&& $senderless(3203, $a) === null && in_array(fails(fn() => $message(3201, $p)), ['MAIL_DENIED/403', 'MAIL_NOT_FOUND/404'], true),
	'All met, nothing written yet: shown as being prepared, no reason; readers, editors without sending and other users of a personal mailbox see none');
$admin()->reply($team, false);
mailActor(3205, 1);
(new Mail_Service_Mailbox())->reply($private, false);
check($both('mailbox'), 'Why: switched off for the mailbox');
$back(60);
$admin()->reply($team, true);
mailActor(3205, 1);
(new Mail_Service_Mailbox())->reply($private, true);
check($both('before'), 'Why: checked and taken before the mailbox was switched on again');
$back(86400 + 60);
check($both('old'), 'Why: checked and taken more than a day ago');
// Too old or before the switch: the reason names the button that still writes one on request, in every language.
foreach (['de_DE', 'en_US'] as $language) { $texts = require BASE_PATH . "/languages/$language/mail/common.php"; foreach (['OLD', 'BEFORE'] as $reason)
	check(str_contains($texts['MAIL_SUGGEST_UNPREPARED_' . $reason], $texts['MAIL_SUGGEST_REQUEST']), "$language $reason names the button " . $texts['MAIL_SUGGEST_REQUEST']); }
$recheck();
check($both(null), 'Checked anew: all met again');
$decide(3201, $a, 'reply');
$decide(3205, $p, 'reply');
$db->update('mailai', ['checked' => null], "mailmessageid IN ($a, $p)");
check($both('unchecked'), 'Why: a reply decided, the AI check not done');
$recheck('nein');
check($both('noreply'), 'Why: a reply decided, the AI check finds none needed');
$decide(3201, $a, 'auto');
$decide(3205, $p, 'auto');
check($both(null) && $preparing(3201, $a) === false, 'No reply expected at all: no reason');
$recheck();
$original = $db->fetchPairs("SELECT id, fromaddress FROM mailmessage WHERE id IN ($a, $p)");
$db->update('mailmessage', ['fromaddress' => 'anfragen@suggest.test'], "id = $a");
$db->update('mailmessage', ['fromaddress' => 'privat3205@suggest.test'], "id = $p");
check($both('own'), 'Why: from the address of the mailbox');
foreach ($original as $id => $address) $db->update('mailmessage', ['fromaddress' => $address], 'id = ' . (int)$id);
$db->update('mailmessage', ['bulkkind' => 'list'], "id IN ($a, $p)");
check($both('mass'), 'Why: sent through a list');
$db->update('mailmessage', ['bulkkind' => null], "id IN ($a, $p)");
$db->update('mailmessage', ['workstate' => 'done'], "id = $a");
$db->update('mailmessage', ['mark' => 'done'], "id = $p");
check($both('done'), 'Why: done');
$db->update('mailmessage', ['workstate' => 'progress'], "id = $a");
$db->update('mailmessage', ['mark' => null], "id = $p");
// Our own answer arrived in the mailbox: answered.
$answers = [];
foreach ([[$team, $a, 'anfragen@suggest.test'], [$private, $p, 'privat3205@suggest.test']] as [$box, $id, $address]) {
	$answers[$id] = $import($box, 'AW: Anfrage Ventilblock', 'Danke, das Angebot folgt.');
	$db->update('mailmessage', ['fromaddress' => $address, 'inreplyto' => $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$id])], 'id = ' . $answers[$id]);
}
check($both('answered'), 'Why: answered');
foreach ($answers as $answer) $db->update('mailmessage', ['inreplyto' => null], 'id = ' . $answer);
check($both(null), 'Not answered any more: all met again');
// A suggestion the user asked for an earlier version of the message.
$service(3201)->request($message(3201, $a), 'standard', 0, '', $service(3201)->state($message(3201, $a))['shown'] ?? '');
$service(3205)->request($message(3205, $p), 'standard', 0, '', $service(3205)->state($message(3205, $p))['shown'] ?? '');
// The stored suggestion of another version of the message, as after a changed copy of it was retrieved.
foreach ([$a, $p] as $id) $db->update('mailsuggest', ['rawsha256' => hash('sha256', "earlier-$id")], 'mailmessageid = ' . $id);
check($both('earlier') && $prepare()['calls'] === 0, 'Why: the user had one of an earlier version; none prepared');
$db->query("DELETE FROM mailsuggest WHERE mailmessageid IN ($a, $p)");
$work(3201, $a, 'done');
$db->update('mailmessage', ['mark' => 'done'], "id = $p");

// Prepared in the responsible user's context: of the company knowledge only what that user may use for answers, of the
// conversation only that mailbox. A document only managers read and an internal one name the item as well; the customer
// wrote about it earlier to the personal mailbox of 3205 too.
$library = new Mail_Service_Knowledge($db, 1, 3206);
$document = static function (string $name, string $text, string $audience, ?string $readers) use ($db, $library): int {
	$id = (int)$library->add($name, 'text/plain', $text, 'text')['id'];
	$version = $db->fetchRow('SELECT v.*, k.title FROM libraryversion v JOIN librarydocument k ON k.id = v.knowledgeid WHERE v.id = ?', [$id]);
	$db->update('librarydocument', ['readers' => $readers], ['id = ?' => (int)$version['knowledgeid']]);
	$library->update($id, (int)$version['revision'], ['title' => $version['title'], 'label' => '1', 'language' => 'de', 'audience' => $audience, 'external' => 1, 'validfrom' => '', 'validuntil' => '']);
	return $id;
};
$released = $document('Katalog K77.txt', "Katalog K77\nArtikel DEMO-77-A\nZur Variante A gehört der Montagesatz OFFEN-77 und die Halterung für die Wand.", 'customer', 'email');
$managers = $document('Preisblatt K77.txt', "Preisblatt K77\nArtikel DEMO-77-A\nFür die Variante A gilt der Sonderpreis GESCHLOSSEN-77 und die Lieferung ist frei.", 'customer', null);
$internal = $document('Notiz K77.txt', "Notiz K77\nArtikel DEMO-77-A\nDie Variante A ist intern als INTERN-77 vermerkt und wird nicht beworben.", 'internal', 'email');
$rights = static function (int $user) use ($db, $released, $managers, $internal): array {
	$rights = array_map(static fn(array $right) => $right['external'], array_intersect_key((new Application_Service_Documents($db, 1, $user))->rights(), array_flip([$released, $managers, $internal])));
	ksort($rights);
	return $rights;
};
check($rights(3201) === [$released => true, $managers => false, $internal => false] && $rights(3206)[$managers] === true, 'The responsible user may pass on the released catalogue only; an administrator also the sheet');
$threaded = static function (int $mailbox, string $id, ?string $parent, string $body, int $ago) use ($db, &$counter): int {
	$counter++;
	$raw = "From: Kunde Süd <einkauf@kunde.test>\r\nTo: <anfragen@suggest.test>\r\nSubject: Anfrage K77\r\nMessage-ID: <$id>\r\n" . ($parent ? "In-Reply-To: <$parent>\r\nReferences: <$parent>\r\n" : '')
		. 'Date: ' . gmdate('D, d M Y H:i:s +0000', time() - $ago) . "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n";
	return (new Mail_Service_Import($db))->import(1, $mailbox, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 8000 + $counter, 'arrival' => true, 'seen' => false])['id'];
};
$threaded($private, 'k77-0@kunde.test', null, "Guten Tag,\nunter uns: PRIVAT-77 wäre auch denkbar.\nGruß, Frau Süd", 7200);
$k77 = $threaded($team, 'k77-1@kunde.test', 'k77-0@kunde.test', "Guten Tag,\nbitte ein Angebot über 2 × DEMO-77-A. Welcher Montagesatz gehört dazu?\nGruß, Frau Süd", 3600);
$threaded($private, 'k77-2@kunde.test', 'k77-1@kunde.test', "Guten Tag,\nnoch privat: PRIVAT-77 gilt weiter.\nGruß, Frau Süd", 1800);
$checked($k77);
$work(3201, $k77, 'take');
$count = count($provider->sent);
$result = $prepare();
$input = implode("\n", array_map(static fn(array $sent) => $sent['content'], array_slice($provider->sent, $count)));
check($result['done'] === 1 && in_array($row($k77)['origin'], ['assign', 'review'], true) && str_contains($input, 'DEMO-77-A') && str_contains($input, 'OFFEN-77'), 'Prepared automatically with the released catalogue passage');
check(!str_contains($input, 'GESCHLOSSEN-77') && !str_contains($input, 'INTERN-77') && !str_contains($input, 'PRIVAT-77'),
	'Never a document the responsible user does not read, one not released for answers, or a mail of another mailbox in the conversation');
$work(3201, $k77, 'done');
$db->query('DELETE FROM mailsuggest WHERE mailmessageid = ?', [$k77]);

// One-time codes and passwords (SEC-MAIL-OTP-1): in the message, in an earlier mail or an own reply of its conversation,
// in the previous suggestion or in the user's note; prepared, asked for or waiting, in the shared and the personal
// mailbox. Nothing of the value goes to the provider, a message that holds one costs no call, and the value is stored
// nowhere. Synthetic values only; a failure names the case only.
$values = ['482913', '48291377', 'Xk9!pq2Lm', '4821'];
$leaked = static function (int $from) use ($provider, $values): bool {
	foreach (array_slice($provider->sent, $from) as $sent) foreach ($values as $value) if (str_contains($sent['instruction'] . $sent['content'], $value)) return true;
	return false;
};
$remains = static function (array $ids) use ($db, $values): bool {
	$text = json_encode([$db->fetchAll('SELECT error, detail, text, instruction, notes, previous, missing FROM mailsuggest WHERE mailmessageid IN (' . implode(',', $ids) . ')'),
		$db->fetchAll('SELECT * FROM mailaifailure WHERE clientid = 1')], JSON_UNESCAPED_UNICODE);
	foreach ($values as $value) if (str_contains($text, $value)) return true;
	return false;
};
$coded = [];
// Prepared without a request: the message holds a code after its word, before it or a PIN without a colon.
foreach (['Ihr Bestätigungscode lautet 482913', 'Use 482913 to sign in', 'PIN 4821'] as $case => $code) {
	$id = $coded[] = $import($team, 'Anfrage Zugang', "Bitte um Angebot.\n$code");
	$checked($id);
	$work(3201, $id, 'take');
	[$count, $before] = [count($provider->sent), $calls()];
	check($prepare()['calls'] === 0 && $row($id)['state'] === 'discarded' && $row($id)['error'] === 'manual' && count($provider->sent) === $count && $calls() === $before, "Code $case prepared: nothing sent, dropped");
}
// Asked for, also waiting while the key cannot be opened, and in the personal mailbox by its owner.
$asks = [[3201, $import($team, 'Konto', "Guten Tag,\nIhr neues Passwort lautet Xk9!pq2Lm\nBitte um Rückruf.")], [3201, $import($team, 'Login', "Your verification code is 482913\nPlease send an offer.")],
	[3205, $import($private, 'Zugang', "Guten Tag,\nEinmalpasswort: 48291377\nBitte um ein Angebot.")]];
foreach ($asks as [$user, $id]) {
	$coded[] = $id;
	check($service($user)->request($message($user, $id), 'standard', 0, '', $service($user)->state($message($user, $id))['shown'] ?? '') === 'suggest_requested', "Code in mail $id: requested");
}
[$count, $before] = [count($provider->sent), $calls()];
$waiting = Mail_Service_Suggest::run($db, $noKey, 5);
check($waiting['calls'] === 0 && $row($asks[0][1])['state'] === 'queued', 'Waiting while the key cannot be opened');
$run();
foreach ($asks as $case => [$user, $id]) check($row($id, $user)['state'] === 'failed' && $row($id, $user)['error'] === 'manual' && $row($id, $user)['detail'] === 'credentials', "Code request $case: ended for a manual check");
check(count($provider->sent) === $count && $calls() === $before, 'Requests with a code: no call, no quota');
// In the conversation: an earlier mail of the customer and our own reply hold a code; the new mail is sent without them.
$threaded($team, 'otp-1@kunde.test', null, "Guten Tag,\nmein Freischaltcode lautet 482913.\nGruß, Frau Süd", 7200);
$threaded($team, 'otp-2@kunde.test', 'otp-1@kunde.test', "Guten Tag,\nIhr Portal-Kennwort Xk9!pq2Lm gilt ab sofort.\nGruß", 5400);
$db->update('mailmessage', ['fromaddress' => 'anfragen@suggest.test'], ['messageid = ?' => 'otp-2@kunde.test']);
$later = $threaded($team, 'otp-3@kunde.test', 'otp-2@kunde.test', "Guten Tag,\nbitte ein Angebot über 2 Ventile DN 25.\nGruß, Frau Süd", 3600);
$conversation = $service(3201)->conversation($message(3201, $later));
check($conversation['skipped'] === 2 && $conversation['items'] === [] && $conversation['known'] === [], 'The earlier mail and our reply with a code are left out of the conversation');
[$count, $before] = [count($provider->sent), $calls()];
$provider->answers = [$auto];
$service(3201)->request($message(3201, $later), 'standard', 0, '', $service(3201)->state($message(3201, $later))['shown'] ?? '');
$run();
check($row($later)['state'] === 'done' && count($provider->sent) === $count + 1 && $calls() === $before + 1 && str_contains($provider->sent[$count]['content'], 'Ventile DN 25') && !$leaked($count),
	'The new mail is written, nothing of the code in its conversation sent');
// The user's note and a revision note with a code are refused; a previous suggestion holding one is never sent back.
$shown = $service(3201)->state($message(3201, $later))['shown'];
check(fails(fn() => $service(3201)->revise($message(3201, $later), (int)$row($later)['generation'], 'Code 482913 nennen', $shown)) === 'MAIL_SUGGEST_INSTRUCTION/0'
	&& fails(fn() => $service(3201)->revise($message(3201, $later), (int)$row($later)['generation'], 'Use 482913 to sign in erwähnen', $shown)) === 'MAIL_SUGGEST_INSTRUCTION/0'
	&& fails(fn() => $service(3201)->request($message(3201, $later), 'standard', (int)$row($later)['generation'], 'PIN 4821 angeben', $shown)) === 'MAIL_SUGGEST_INSTRUCTION/0'
	&& $row($later)['state'] === 'done' && (int)$row($later)['generation'] === 1, 'A note with a code: refused, nothing requested');
$db->update('mailsuggest', ['text' => "Guten Tag,\n\nIhr Zugangscode lautet 482913.\n\nGruß"], ['mailmessageid = ?' => $later, 'userid = ?' => 3201]);
check($service(3201)->revise($message(3201, $later), (int)$row($later)['generation'], 'Kürzer', $shown) === 'suggest_requested', 'A revision of a suggestion holding a code: requested');
[$count, $before] = [count($provider->sent), $calls()];
$run();
check($row($later)['state'] === 'failed' && $row($later)['error'] === 'invalid' && $row($later)['detail'] === 'secret' && count($provider->sent) === $count && $calls() === $before, 'Never sent back: ended, no call');
// The text put there by this test leaves before the check that no value is stored.
$db->update('mailsuggest', ['text' => null, 'previous' => null], ['mailmessageid = ?' => $later, 'userid = ?' => 3201]);
// Prepared in the personal mailbox: its owner gets none for a message with a code.
$mineCoded = $coded[] = $import($private, 'Rückfrage Zugang', "Können Sie mir ein Angebot schicken?\n482913 is your code");
$checked($mineCoded);
[$count, $before] = [count($provider->sent), $calls()];
check($prepare()['calls'] === 0 && $row($mineCoded, 3205)['state'] === 'discarded' && $row($mineCoded, 3205)['error'] === 'manual' && count($provider->sent) === $count && $calls() === $before, 'Personal mailbox: prepared none');
check(!$remains(array_merge($coded, [$later])), 'No value stored with a request, a suggestion or a failure');
foreach ($coded as $id) $db->query('DELETE FROM mailsuggest WHERE mailmessageid = ?', [$id]);
$db->query('DELETE FROM mailsuggest WHERE mailmessageid = ?', [$later]);

// --- Replies prepared for a selection (M4-2): older business mail after an absence, on request of whoever is responsible ---
// The open view of a mailbox: messages checked and taken two weeks ago expect a written reply; nothing was prepared for them
// (old). The selection prepares them on request for the person responsible only, within today's share of the daily limit,
// the earliest due first, never into a draft and never sent; why the others are left out is counted by reason.
if (!Mail_Service_Ai::access($db, 1)['autosuggest']) $company(true);
$admin()->reply($team, true);
mailActor(3205, 1);
(new Mail_Service_Mailbox())->reply($private, true);
$db->query('DELETE FROM mailaiusage WHERE clientid = 1');
$zone = new DateTimeZone('Europe/Berlin');
$away = gmdate('Y-m-d H:i:s', time() - 14 * 86400);
// Only this section's messages: their sender, as a filter of the view.
$view = ['view' => 'open', 'sender' => 'urlaub.test'];
$offer = static function (int $user, ?int $box, array $filter = [], int $client = 1) use ($zone, $view): ?array {
	mailActor($user, $client);
	return (new Mail_Model_Inbox())->prepareOffer($box, null, Mail_Model_Inbox::filter($filter + $view), $zone);
};
$start = static function (int $user, ?int $box, ?array $shown, array $filter = []) use ($zone, $view): string {
	mailActor($user, 1);
	try { return json_encode((new Mail_Model_Inbox())->prepareStart($box, null, Mail_Model_Inbox::filter($filter + $view), $zone, (int)($shown['upto'] ?? 0), (string)($shown['digest'] ?? str_repeat('0', 64)))); }
	catch (Throwable $exception) { return $exception->getMessage(); }
};
$absent = static function (int $box, string $subject, ?int $taker = null, string $reply = 'ja', string $category = 'Angebotsanfrage', ?string $kinds = 'schriftlich') use ($import, $checked, $work, $db, $away): int {
	$id = $import($box, $subject, "Guten Tag,\nbitte senden Sie uns ein Angebot.\nGruß");
	$db->update('mailmessage', ['fromaddress' => 'einkauf@urlaub.test', 'receivedutc' => $away], ['id = ?' => $id]);
	$checked($id, $away, $reply, $category, $kinds);
	if ($taker !== null) $work($taker, $id, 'take');
	$db->update('mailmessage', ['workchanged' => $away], ['id = ?' => $id]);
	return $id;
};
$oldest = $absent($team, 'Angebot Verflüssiger', 3201);
$dated = $absent($team, 'Angebot Kältemittel', 3201);
$untaken = $absent($team, 'Angebot Regler', null);
$theirs = $absent($team, 'Angebot Sensor', 3202);
$call = $absent($team, 'Rückruf Kompressor', 3201, 'ja', 'Angebotsanfrage', 'rueckruf');
$advert = $absent($team, 'Neue Kataloge', 3201, 'ja', 'Werbung');
$inside = $absent($team, 'Interne Klärung', 3201);
$decide(3201, $inside, 'internal');
$info = $absent($team, 'Zur Info', 3201, 'nein');
$personal = $absent($private, 'Angebot Verdampfer privat', null);
// A deadline people set comes first, then the oldest message.
$db->update('mailmessage', ['receivedutc' => gmdate('Y-m-d H:i:s', time() - 13 * 86400)], ['id = ?' => $dated]);
mailActor(3201, 1);
(new Mail_Service_Follow($zone))->change($message(3201, $dated), 'deadline', (new DateTimeImmutable('tomorrow', $zone))->format('Y-m-d'), (int)$db->fetchOne('SELECT revision FROM mailfollow WHERE mailmessageid = ? AND userid = 0', [$dated]));
check($why(3201, $oldest) === 'old' && $prepare()['calls'] === 0 && $row($oldest) === null, 'Two weeks away: nothing prepared automatically (old)');
$shown = $offer(3201, $team);
check($shown['ids'] === [$dated, $oldest] && $shown['take'] === [$dated, $oldest] && $shown['count'] === 2 && $shown['room'] === 40, 'Selection of the responsible user: the deadline first, then the oldest; room is the share of the daily limit: ' . json_encode($shown));
$excluded = $shown['excluded'];
ksort($excluded);
// Advertising stays in the open view but gets no prepared reply (advert); a message that expects no reply is not offered at all.
check($excluded === ['advert' => 1, 'decided' => 1, 'kind' => 1, 'nobody' => 1, 'other' => 1], 'Left out by reason: ' . json_encode($shown['excluded']));
check($offer(3201, $team, ['view' => '']) === null && $offer(3201, null)['ids'] === [$dated, $oldest], 'Only in the open view; all inboxes of the user the same');
check($offer(3203, $team) === null && $offer(3202, $team) === null && $offer(3205, $private)['ids'] === [$personal],
	'Readers and editors without the send right are offered nothing (not found); the owner of a personal mailbox its own');
check($offer(3204, $team, [], 2) === null && $offer(3201, $private) === null,
	'Other tenant and other users of a personal mailbox: refused');
check($start(3203, $team, $shown) === 'MAIL_NOT_FOUND' && $start(3201, $team, ['digest' => str_repeat('a', 64)] + $shown) === 'MAIL_PREPARE_CHANGED' && $row($oldest) === null && $row($dated) === null,
	'A reader starts nothing; another digest: nothing queued');
// The share of today's limit left decides how many: none left, nothing requested; room for one, the first only.
$db->query('INSERT INTO mailaiusage (clientid, day, calls) VALUES (1, ?, 40)', [gmdate('Y-m-d')]);
check($offer(3201, $team)['take'] === [] && $start(3201, $team, $offer(3201, $team)) === 'MAIL_PREPARE_LIMIT' && $row($dated) === null, 'No share left today: nothing requested');
$db->query('UPDATE mailaiusage SET calls = 39 WHERE clientid = 1');
[$sentBefore, $draftsBefore, $count] = [(int)$db->fetchOne('SELECT COUNT(*) FROM mailsend'), (int)$db->fetchOne('SELECT COUNT(*) FROM maildraft'), count($provider->sent)];
$shown = $offer(3201, $team);
check($shown['take'] === [$dated] && $start(3201, $team, $shown) === '{"queued":1,"dropped":0}' && $row($dated)['origin'] === 'select' && $row($dated)['state'] === 'queued' && $row($oldest) === null
	&& $listed(3201, [$dated, $oldest]) === [$dated => 'preparing'] && $preparing(3201, $dated) === true && count($provider->sent) === $count, 'Room for one: the first queued for its user, shown as being prepared; no call yet');
check($start(3201, $team, $shown) === 'MAIL_PREPARE_CHANGED' && (int)$db->fetchOne('SELECT COUNT(*) FROM mailsuggest WHERE mailmessageid IN (?, ?)', [$dated, $oldest]) === 1, 'The same start again (a double click): nothing more');
$result = $prepare();
check($result['calls'] === 1 && $row($dated)['state'] === 'done' && $row($dated)['text'] === AUTO && $row($dated)['draftid'] === null && $listed(3201, [$dated]) === [$dated => 'ready']
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailsend') === $sentBefore && (int)$db->fetchOne('SELECT COUNT(*) FROM maildraft') === $draftsBefore && $calls() === 40,
	'Written by the worker within the limit: ready, in no draft, nothing sent');
// Working through them (M4-3): the filter lists the ready ones of this user, the next one follows the order of the selection.
$listed3 = static function (int $user, array $filter = []) use ($zone, $view): array {
	mailActor($user, 1);
	return array_map('intval', array_column((new Mail_Model_Inbox())->messages(null, 1, Mail_Model_Inbox::filter(['prepared' => '1'] + $filter + $view), $zone)['rows'], 'id'));
};
$next = static function (int $user, int $except) use ($zone): ?int { mailActor($user, 1); return (new Mail_Model_Inbox())->nextPrepared($except, $zone); };
$preparable = static function (int $user, ?int $box): bool { mailActor($user, 1); return (new Mail_Model_Inbox())->preparable($box); };
check($listed3(3201) === [$dated] && $listed3(3201, ['view' => '']) === [$dated] && $listed3(3202) === [] && Mail_Model_Inbox::narrowed(Mail_Model_Inbox::filter(['prepared' => '1']))
	&& !Mail_Model_Inbox::invalidFilter(['prepared' => '1']) && Mail_Model_Inbox::invalidFilter(['prepared' => 'x']), 'Filter prepared: the ready ones of this user only; it narrows the list');
// Earlier sections left ready replies of 3201 in other conversations: the next one is one of all of them, never the one shown.
$all = $listed3(3201, ['sender' => '']);
check(in_array($dated, $all, true) && in_array($next(3201, $oldest), $all, true) && $next(3201, $dated) !== $dated && in_array($next(3201, $dated), array_merge(array_diff($all, [$dated]), [null]), true)
	&& $next(3203, $oldest) === null, 'Next prepared: another ready one of this user, none for a reader');
// Prepared replies of a mailbox with its hints off, or of a personal mailbox no longer released by its owner, stay stored
// (stop()) but are neither listed nor offered as the next one; shown again once the hints are.
$db->update('mailbox', ['aimode' => 'off'], ['id = ?' => $team]);
check($listed3(3201) === [] && !in_array($dated, $listed3(3201, ['sender' => '']), true) && $next(3201, $oldest) !== $dated && $row($dated)['state'] === 'done',
	'Hints off: its prepared replies neither listed nor next, still stored');
$db->update('mailbox', ['aimode' => 'manual'], ['id = ?' => $team]);
$ready = $row($dated);
unset($ready['id']);
$db->insert('mailsuggest', array_replace($ready, ['mailboxid' => $private, 'mailmessageid' => $personal, 'userid' => 3205]));
$releasedList = $listed3(3205);
$releasedNext = $next(3205, $oldest);
$db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $private, 'action' => 'ai_auto', 'actor' => 3205, 'created' => gmdate('Y-m-d H:i:s')]);
check($releasedList === [$personal] && $releasedNext === $personal && $listed3(3205) === [] && $next(3205, $oldest) === null,
	'A personal mailbox no longer released: its prepared replies neither listed nor next');
$db->query("DELETE FROM mailboxlog WHERE mailboxid = ? AND action = 'ai_auto'", [$private]);
$db->delete('mailsuggest', ['mailmessageid = ?' => $personal, 'userid = ?' => 3205]);
check($listed3(3201) === [$dated] && $next(3201, $oldest) !== null, 'Hints on again: listed again');
// The rest on another request; what waits for a later day lapses unwritten.
$db->query('UPDATE mailaiusage SET calls = 0 WHERE clientid = 1');
$shown = $offer(3201, $team);
check($shown['ids'] === [$oldest] && ($shown['excluded']['requested'] ?? 0) === 1 && $start(3201, $team, $shown) === '{"queued":1,"dropped":0}', 'The rest later; the one written counts as requested');
// The last second of the previous UTC day (the day of the daily limit), from the UTC date: strtotime('yesterday 23:00 UTC')
// takes "yesterday" of the default time zone, today in UTC after midnight in Berlin (VM-224). It is less than a day ago at
// any time of day; 23:00 is more than a day ago after 23:00 UTC, where the one-day expiry discards it first (VM-229).
$db->update('mailsuggest', ['requested' => gmdate('Y-m-d 23:59:59', time() - 86400)], ['mailmessageid = ?' => $oldest]);
$count = count($provider->sent);
check($prepare()['calls'] === 0 && $row($oldest)['state'] === 'discarded' && $row($oldest)['error'] === 'day' && count($provider->sent) === $count && $why(3201, $oldest) === 'old'
	&& $offer(3201, $team)['ids'] === [] && ($offer(3201, $team)['excluded']['requested'] ?? 0) === 2,
	'Left from an earlier day: dropped unwritten, no call; not offered again, the message page offers a request by hand (old)');
// Hints of a mailbox off or no longer released by its owner: no preparation is offered there, and in all inboxes its AI
// results are neither offered nor counted; only what people decided (a reply is needed) is, with its reason (mailbox).
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $team, 'userid' => 3205, 'canwork' => 1, 'cansend' => 1, 'created' => gmdate('Y-m-d H:i:s')]);
$db->update('mailbox', ['aimode' => 'off'], ['id = ?' => $team]);
check($offer(3201, $team) === null && $offer(3205, $team) === null && $offer(3205, null)['ids'] === [$personal] && $offer(3205, null)['excluded'] === [], 'Hints off: not offered there, no AI result of it counted');
$decide(3201, $untaken, 'reply');
check($offer(3205, null)['excluded'] === ['mailbox' => 1], 'Hints off: what people decided is counted (mailbox)');
$db->update('mailbox', ['aimode' => 'manual'], ['id = ?' => $team]);
$withRelease = $offer(3205, null);
$db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $private, 'action' => 'ai_auto', 'actor' => 3205, 'created' => gmdate('Y-m-d H:i:s')]);
$withoutRelease = $offer(3205, null);
check($offer(3205, $private) === null && in_array($personal, $withRelease['ids'], true) && $withoutRelease['ids'] === array_values(array_diff($withRelease['ids'], [$personal])) && $withoutRelease['excluded'] === $withRelease['excluded'],
	'A personal mailbox whose release is not the latest: not offered there, its AI results neither offered nor counted');
$db->query("DELETE FROM mailboxlog WHERE mailboxid = ? AND action = 'ai_auto'", [$private]);
$db->delete('mailboxuser', ['mailboxid = ?' => $team, 'userid = ?' => 3205]);
check($offer(3205, $private)['ids'] === [$personal], 'Released again: offered');
// Queued and then taken from the user, or the preparation switched off: dropped, no call.
$db->query("DELETE FROM mailsuggest WHERE mailmessageid = $oldest");
$shown = $offer(3201, $team);
check($start(3201, $team, $shown) === '{"queued":1,"dropped":0}', 'Asked again');
$work(3201, $oldest, 'release');
check($prepare()['calls'] === 0 && $row($oldest)['state'] === 'discarded', 'Released before the call: dropped');
$shown = $offer(3205, $private);
check($start(3205, $private, $shown) === '{"queued":1,"dropped":0}' && $row($personal, 3205)['origin'] === 'select', 'Personal mailbox: queued for its owner');
$company(false);
check($row($personal, 3205)['state'] === 'discarded' && $prepare()['calls'] === 0 && $offer(3205, $private) === null && !$preparable(3205, $private) && !$preparable(3205, null), 'Company switch off: waiting ones end, no preparation offered');
foreach ([$oldest, $dated, $untaken, $theirs, $call, $advert, $inside, $info, $personal] as $id) {
	foreach (['mailattachment', 'mailmessagesource', 'mailmessageuser', 'mailmessagelinklog', 'mailmessagelink'] as $table) $db->query("DELETE FROM $table WHERE mailmessageid = ?", [$id]);
	$db->query('DELETE FROM mailmessage WHERE id = ?', [$id]);
}
$db->query('DELETE FROM mailaiusage WHERE clientid = 1');

$company(false);
$admin()->reply($team, false);
mailActor(3205, 1);
(new Mail_Service_Mailbox())->reply($private, false);

// The suggestion goes with its message.
check($db->fetchOne("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'mailsuggest_message'") === 'CASCADE', 'Removed with its message');
// Later suites expect no mailbox of these with hints switched on.
$db->update('mailbox', ['aimode' => 'off'], ['id IN (?)' => [$team, $private]]);
$db->query('DELETE FROM mailguideline WHERE clientid = 1');
// Later suites (knowledge.php) start from a library without these: the three K77 documents leave with their log.
$k77docs = implode(',', array_map('intval', $db->fetchCol('SELECT DISTINCT knowledgeid FROM libraryversion WHERE id IN (' . implode(',', [$released, $managers, $internal]) . ')')));
$db->query("DELETE FROM librarylog WHERE knowledgeid IN ($k77docs) OR fileid IN (SELECT id FROM libraryversion WHERE knowledgeid IN ($k77docs))");
foreach (["libraryuse WHERE documentid IN ($k77docs)", "libraryplace WHERE knowledgeid IN ($k77docs)", "libraryversion WHERE knowledgeid IN ($k77docs)", "librarydocument WHERE id IN ($k77docs)"] as $rows) $db->query("DELETE FROM $rows");
echo "PASS: $checks reply suggestion checks\n";
