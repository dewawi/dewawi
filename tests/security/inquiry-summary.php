<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Run with: php tests/security/inquiry-summary.php (synthetic data, rendering only, no SMTP or database).
error_reporting(E_ALL);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	$parts = explode('_', $class);
	if (count($parts) >= 3) {
		$module = array_shift($parts);
		$base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
		$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
		if (is_file($path)) require_once $path;
	}
});
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
	if (str_starts_with($file, dirname(__DIR__, 2) . '/library/Zend/')) return true;
	throw new ErrorException($message, 0, $level, $file, $line);
});

class Shops_Model_DbTable_Emailtemplate
{
	public static string $subject = 'Anfrageformular';
	public function getEmailtemplate(string $module, string $controller): ?array
	{
		return ['subject' => self::$subject, 'body' => '#HELLO_NAME#|#MESSAGES_SUBJECT#|#USER_DETAILS#|#MESSAGES_MESSAGE#'];
	}
}
require_once $root . '/application/controllers/helpers/Email.php';

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	if (!$condition) throw new RuntimeException($message);
	$checks++;
}

// Synthetic replica of a public cooling inquiry: list options are stored as numeric indexes.
$config = [
	'requirements' => [
		['name' => 'einsatzbereich', 'type' => 'select', 'label' => 'Anwendungsbereich', 'options' => ['Prozesskühlung', 'Klimatisierung']],
		['name' => 'load', 'type' => 'number', 'label' => 'Kältebedarf', 'unit' => 'kW', 'required' => true],
		['name' => 'water', 'type' => 'number', 'label' => 'Mediumaustritt', 'unit' => '°C', 'required' => true],
		['name' => 'ambient', 'type' => 'number', 'label' => 'Außenluft', 'unit' => '°C', 'required' => true],
		['name' => 'medium', 'type' => 'select', 'label' => 'Wärmeträger', 'options' => ['Wasser', 'Wasser-Glykol']],
		['name' => 'pumpe', 'type' => 'select', 'label' => 'Integrierte Pumpe', 'options' => ['Ja', 'Nein']],
		['name' => 'geraeuschreduktion', 'type' => 'select', 'label' => 'Geräuschreduzierung', 'options' => ['Nein', 'Ja']],
	],
	'contact' => [
		['name' => 'bergcold_choice', 'type' => 'hidden'],
		['name' => 'firma', 'type' => 'text', 'label' => 'Firma'],
		['name' => 'vorname', 'type' => 'text', 'label' => 'Vorname'],
		['name' => 'nachname', 'type' => 'text', 'label' => 'Nachname'],
		['name' => 'email', 'type' => 'email', 'label' => 'E-Mail'],
		['name' => 'privacy', 'type' => 'checkbox', 'label' => 'Datenschutz'],
	],
	'_settings' => ['selection' => ['method' => Items_Service_SelectionMethods::COOLING, 'step' => 'requirements', 'item_field' => 'bergcold_choice', 'water_field' => 'water', 'ambient_field' => 'ambient', 'capacity_field' => 'load']],
];
$choice = str_repeat('c', 64);
$token = str_repeat('a', 32);
$row = ['id' => 4711, 'clientid' => 100, 'shopid' => 120, 'formid' => 865, 'token' => $token, 'created' => '2026-12-12 10:15:00'];
$evidence = [
	'version' => 1, 'calculation_version' => 'bergcold_selection_v1', 'inputs' => ['water_outlet_degC' => '1e1', 'ambient_degC' => '3.5e1', 'required_cooling_kW' => '2e1'],
	'point' => ['Te_degC' => '5.0', 'Tc_degC' => '50.0'], 'machine' => ['id' => 9001, 'sku' => 'SYN-ARN-2400', 'manufacturersku' => 'SYN-ARN-2400', 'title' => 'Synthetic chiller 2400'],
	'stage_key' => 'full', 'compressor_count' => 1, 'circuit_count' => 1,
	'compressors' => ['compressor1' => ['operating_region' => ['status' => 'inside'], 'package' => ['status' => 'approved'], 'curve' => ['refrigerant' => 'R454B', 'refrigerant_assignment' => ['from' => 'R410A']]]],
	'cooling_capacity_kW' => 22.85512, 'power_input_kW' => 6.91634, 'compressor_cop' => 3.30512, 'deviation_kW' => 2.85512, 'deviation_percent' => 14.2756, 'eligible' => false,
];
$record = ['version' => 1, 'formid' => 865, 'shopid' => 120, 'clientid' => 100, 'form_sha256' => str_repeat('f', 64), 'token_sha256' => hash('sha256', $token),
	'publication' => ['publication_key' => 'synthetic:publication', 'revision' => 3], 'original_inputs' => $evidence['inputs'], 'evidence' => $evidence, 'saved_at' => '2026-12-12 10:15:00'];
$record['sha256'] = Items_Service_BergcoldSelection::digest($record);
$data = ['einsatzbereich' => '0', 'load' => 20.0, 'water' => 10.0, 'ambient' => 35.0, 'medium' => '0', 'pumpe' => '0', 'geraeuschreduktion' => '0',
	'bergcold_choice' => $choice, 'firma' => 'Example GmbH', 'vorname' => 'Erika', 'nachname' => 'Muster', 'email' => 'erika@example.invalid', 'privacy' => '1',
	'origin' => 'technical_inquiry', 'source_path' => '/anfrage',
	'_selection' => ['method' => Items_Service_SelectionMethods::COOLING, 'eligible' => false, 'reasons' => ['preliminary_compressor_estimate'], 'inputs' => $evidence['inputs'],
		'selected' => ['itemid' => 9001, 'sku' => 'SYN-ARN-2400', 'title' => 'Synthetic chiller 2400'], 'bergcold_public' => $record]];

$translator = new DEEC_Translate('de_DE');
$translator->loadModule('shops');
$translate = static fn(string $key, array $args = []): string => $translator->t($key, $args);
$summary = (new Shops_Service_InquirySummary('de_DE', $translate))->build($config, $data, $row);
$rendered = static fn(array $summary): string => json_encode([$summary['subject'], $summary['name'], $summary['sections'], $summary['notes']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$text = $rendered($summary);
check($summary['subject'] === 'Kaltwassersatz-Anfrage – SYN-ARN-2400 – 20 kW', 'Subject lacks product, model or demand: ' . $summary['subject']);
check($summary['name'] === 'Erika Muster', 'Customer name not derived from first/last name');
foreach (['Prozesskühlung', 'Wasser', 'Integrierte Pumpe', '"Ja"', '"Nein"', '20 kW', '10 °C', '35 °C', 'SYN-ARN-2400', 'Synthetic chiller 2400', 'Volllast', '22,86 kW', '14,3 % (2,86 kW)', '6,92 kW', '3,31', 'Kältekreisläufe', '#4711', '12.12.2026 10:15'] as $expected) {
	check(str_contains($text, $expected), 'Summary misses ' . $expected);
}
foreach ([$choice, 'transaction', 'Bergcold choice', 'bergcold_choice', 'technical_inquiry', '/anfrage', 'R410A', 'synthetic:publication', 'Datenschutz', '"0"'] as $hidden) {
	check(!str_contains($text, $hidden), 'Customer summary exposes ' . $hidden);
}
$keys = array_column($summary['sections'], 'key');
check($keys === ['inquiry', 'requirements', 'selected', 'contact'], 'Unexpected customer summary sections: ' . implode(',', $keys));

$internal = (new Shops_Service_InquirySummary('de_DE', $translate))->build($config, $data, $row, true);
$technical = json_encode(array_values(array_filter($internal['sections'], static fn($section) => $section['key'] === 'technical')), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
foreach (['bergcold_selection_v1', 'Te 5,0 °C / Tc 50,0 °C', 'synthetic:publication · r3', 'Planungsannahme', 'serverseitig neu berechnet'] as $expected) check(str_contains($technical, $expected), 'Internal summary misses ' . $expected);

// Manipulated or foreign evidence is never presented as a calculated result.
foreach ([['evidence', 'cooling_capacity_kW', 99.0], ['token_sha256', null, str_repeat('0', 64)]] as [$key, $nested, $value]) {
	$tampered = $data;
	if ($nested === null) $tampered['_selection']['bergcold_public'][$key] = $value; else $tampered['_selection']['bergcold_public'][$key][$nested] = $value;
	if ($key === 'token_sha256') { $copy = $tampered['_selection']['bergcold_public']; unset($copy['sha256']); $tampered['_selection']['bergcold_public']['sha256'] = Items_Service_BergcoldSelection::digest($copy); }
	$broken = (new Shops_Service_InquirySummary('de_DE', $translate))->build($config, $tampered, $row);
	$brokenText = $rendered($broken);
	check($broken['machine'] === null && !str_contains($brokenText, '99,00') && !str_contains($brokenText, '22,86') && str_contains($brokenText, 'nicht bestätigt'), 'Tampered evidence displayed as result: ' . $key);
}

// Inquiries without a selected model remain complete and understandable.
$manual = $data; unset($manual['_selection']['bergcold_public']); $manual['_selection']['selected'] = null; $manual['bergcold_choice'] = '';
$manualSummary = (new Shops_Service_InquirySummary('de_DE', $translate))->build($config, $manual, $row);
check($manualSummary['subject'] === 'Kaltwassersatz-Anfrage – 20 kW' && $manualSummary['machine'] === null && str_contains($rendered($manualSummary), 'kein Modell ausgewählt'), 'Manual inquiry summary incomplete');

// Other dynamic forms keep the configured subject and gain readable labels.
$generic = ['main' => [['name' => 'art', 'type' => 'radio', 'label' => 'Art', 'options' => ['a' => 'Neubau', 'b' => 'Umbau']], ['name' => 'menge', 'type' => 'number', 'label' => 'Menge', 'unit' => 'Stk.'], ['name' => 'name', 'type' => 'text', 'label' => 'Name'], ['name' => 'email', 'type' => 'email']]];
$genericSummary = (new Shops_Service_InquirySummary('de_DE', $translate))->build($generic, ['art' => 'b', 'menge' => '2,5', 'name' => 'Max Example', 'email' => 'max@example.invalid', '_selection' => ['method' => 'manual']], $row);
$genericText = $rendered($genericSummary);
check($genericSummary['subject'] === null && $genericSummary['name'] === 'Max Example' && str_contains($genericText, 'Umbau') && str_contains($genericText, '2,5 Stk.') && str_contains($genericText, 'Ihre Angaben'), 'Generic inquiry summary incomplete');

$english = new DEEC_Translate('en_US'); $english->loadModule('shops');
$englishSummary = (new Shops_Service_InquirySummary('en_US', static fn(string $key, array $args = []): string => $english->t($key, $args)))->build($config, $data, $row);
check($englishSummary['subject'] === 'Chiller inquiry – SYN-ARN-2400 – 20 kW' && str_contains($rendered($englishSummary), '22.86 kW'), 'English summary not localized');

// Notification body and subject use the persisted summary instead of raw POST values.
Zend_Registry::set('Shop', ['title' => 'Example Shop', 'url' => 'https://shop.example.invalid', 'emailsender' => 'shop@example.invalid', 'language' => 'de_DE']);
Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer')->view = new class { public function translate(string $message): string { return $message; } };
$bodyMethod = new ReflectionMethod(Application_Controller_Action_Helper_Email::class, 'getEmailBody');
$bodyMethod->setAccessible(true);
$post = array_merge($data, ['purpose' => 'transaction', 'subject' => 'Anfrageformular', 'message' => 'Vielen Dank für Ihre Anfrage.']);
unset($post['_selection']);
[$body, $subject] = $bodyMethod->invoke(new Application_Controller_Action_Helper_Email(), 'shops', 'inquiry', $post, $post, null, ['config' => $config, 'data' => $data, 'row' => $row]);
check($subject === 'Kaltwassersatz-Anfrage – SYN-ARN-2400 – 20 kW', 'Notification subject not derived from inquiry: ' . $subject);
check(str_starts_with($body, 'Hallo Erika Muster,|Kaltwassersatz-Anfrage'), 'Greeting or body subject wrong');
foreach (['Prozesskühlung', 'Synthetic chiller 2400', '22,86 kW', '14,3 %', '6,92 kW', '3,31', 'Technische Anforderungen', 'Ausgewähltes Modell', 'Kontaktdaten', 'erika@example.invalid'] as $expected) check(str_contains($body, $expected), 'Notification misses ' . $expected);
foreach ([$choice, 'transaction', 'Purpose', 'Bergcold choice', 'Einsatzbereich</td><td style="padding: 5px; border-bottom: 1px solid #ddd;">0'] as $hidden) check(!str_contains($body, $hidden), 'Notification exposes ' . $hidden);
Shops_Model_DbTable_Emailtemplate::$subject = 'Shop: #MESSAGES_SUBJECT#';
[, $placed] = $bodyMethod->invoke(new Application_Controller_Action_Helper_Email(), 'shops', 'inquiry', $post, $post, null, ['config' => $config, 'data' => $data, 'row' => $row]);
check($placed === 'Shop: Kaltwassersatz-Anfrage – SYN-ARN-2400 – 20 kW', 'Template subject placeholder ignored');
Shops_Model_DbTable_Emailtemplate::$subject = 'Anfrageformular';
$anonymous = $data; unset($anonymous['vorname'], $anonymous['nachname']);
[$neutral] = $bodyMethod->invoke(new Application_Controller_Action_Helper_Email(), 'shops', 'inquiry', $post, ['subject' => 'Anfrageformular', 'message' => 'x'], null, ['config' => $config, 'data' => $anonymous, 'row' => $row]);
check(str_starts_with($neutral, 'Guten Tag,|') && !str_contains($neutral, 'Hallo ,'), 'Missing name produced an empty greeting');
[$legacy, $legacySubject] = $bodyMethod->invoke(new Application_Controller_Action_Helper_Email(), 'shops', 'contact', ['message' => 'Frage', 'purpose' => 'transaction'], ['subject' => 'Kontakt', 'message' => 'Frage'], null);
check(str_starts_with($legacy, 'Guten Tag,|') && !str_contains($legacy, 'transaction') && $legacySubject === 'Anfrageformular', 'Contact email without summary changed or exposes purpose');

// The internal inquiry view shows the validated model and its calculation basis, not the opaque choice.
Zend_Registry::set('DEEC_Translate', $translator);
$view = (new Contacts_Service_InquiryView())->build($row + ['data' => json_encode($data), 'form_fields' => json_encode($config), 'form_title' => 'Synthetic form']);
$viewText = json_encode([$view['fields'], $view['selection']['sections'], $view['selection']['notes']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
check(array_column($view['selection']['sections'], 'key') === ['selected', 'technical'] && $view['selection']['machine']['itemid'] === 9001, 'Admin view lacks selected model or calculation basis');
foreach (['SYN-ARN-2400', '22,86 kW', 'synthetic:publication · r3', 'Prozesskühlung'] as $expected) check(str_contains($viewText, $expected), 'Admin view misses ' . $expected);
check(!str_contains($viewText, $choice), 'Admin view shows the opaque choice hash');
$tamperedView = $data; $tamperedView['_selection']['bergcold_public']['evidence']['compressor_cop'] = 9.9;
$tamperedRow = (new Contacts_Service_InquiryView())->build($row + ['data' => json_encode($tamperedView), 'form_fields' => json_encode($config)]);
check($tamperedRow['selection']['machine'] === null && !$tamperedRow['selection']['sections'] && str_contains(implode(' ', $tamperedRow['selection']['notes']), 'nicht bestätigt'), 'Admin view trusted tampered evidence');

// The text alternative keeps one line per value and separates sections.
$plain = Application_Controller_Action_Helper_Email::plainText('<p>Guten Tag,</p>'.Shops_Service_InquirySummary::html($summary));
check(str_starts_with($plain, "Guten Tag,\n\nIhre Anfrage\n") && preg_match('/^Kältebedarf: 20 kW$/mu', $plain) && preg_match('/^Artikelnummer: SYN-ARN-2400$/mu', $plain) && !str_contains($plain, '<') && !preg_match('/\n{3}/', $plain), 'Plain text alternative unreadable: ' . $plain);

// Recipient attempts keep SMTP acceptance, provider delivery, blocks and rejections apart.
$mail = fn(int $id, string $recipient, string $response, ?string $delivery = null, ?string $detail = null) => ['id' => $id, 'controller' => 'inquiry', 'sender' => 'Info@Shop.example', 'recipient' => $recipient, 'messagesent' => '2026-12-12 10:00:00', 'response' => $response, 'deliverystatus' => $delivery, 'deliverydate' => null, 'deliveryresponse' => $detail];
$mails = (new Contacts_Service_InquiryView())->build($row + ['data' => json_encode($data), 'form_fields' => json_encode($config), 'notifications' => [
	$mail(1, 'kunde@example.test', 'sent'), $mail(2, 'info@shop.example', 'sent', 'delivered'), $mail(3, 'kunde@example.test', '550 relay denied'),
	$mail(4, 'kunde@example.test', 'blocked', 'blocked', 'MESSAGES_EMAIL_BLOCKED_CONTEXT'), $mail(5, 'kunde@example.test', 'sent', 'bounce', 'mailbox unavailable'), $mail(6, 'kunde@example.test', 'pending'),
]])['notifications'];
check(array_column($mails, 'status') === ['CONTACT_INQUIRIES_MAIL_ACCEPTED', 'CONTACT_INQUIRIES_MAIL_DELIVERED', 'CONTACT_INQUIRIES_MAIL_FAILED', 'CONTACT_INQUIRIES_MAIL_BLOCKED', 'CONTACT_INQUIRIES_MAIL_BOUNCE', 'CONTACT_INQUIRIES_MAIL_PENDING'], 'Mail delivery states are not distinguished');
check(array_column($mails, 'role') === ['CONTACT_INQUIRIES_MAIL_CUSTOMER', 'CONTACT_INQUIRIES_MAIL_INTERNAL', 'CONTACT_INQUIRIES_MAIL_CUSTOMER', 'CONTACT_INQUIRIES_MAIL_CUSTOMER', 'CONTACT_INQUIRIES_MAIL_CUSTOMER', 'CONTACT_INQUIRIES_MAIL_CUSTOMER'], 'Customer and internal recipients are not separated');
check($mails[2]['detail'] === '550 relay denied' && $mails[3]['translate_detail'] && $mails[4]['detail'] === 'mailbox unavailable' && $mails[0]['detail'] === '', 'Mail failure details missing');

echo "OK ({$checks} checks)\n";
