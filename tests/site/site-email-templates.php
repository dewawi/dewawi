<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Run with: php tests/site/site-email-templates.php (real e-mail helper, in-memory templates and transport, no database or SMTP).
// Website e-mails without an own template send the shipped default in the website language; an own template is sent as
// written, an invalid one is reported and not replaced; entered values are never read as placeholders or text markers.
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
// Mirror of the installation with its own configs directory, so the test key never lands in the repository.
$work = sys_get_temp_dir() . '/dewawi-site-email-' . bin2hex(random_bytes(6));
mkdir($work . '/configs', 0700, true);
foreach (array_diff(scandir($root), ['.', '..', 'configs']) as $entry) symlink($root . '/' . $entry, $work . '/' . $entry);
foreach (array_diff(scandir($root . '/configs'), ['.', '..', 'mail-credentials.key', 'mail.ini']) as $entry) symlink($root . '/configs/' . $entry, $work . '/configs/' . $entry);
file_put_contents($work . '/configs/mail-credentials.key', 'DEWAWI-MAIL-KEY-1 ' . base64_encode(random_bytes(32)) . "\n");
$log = $work . '-error.log';
ini_set('error_log', $log);
register_shutdown_function(static function () use ($work, $log): void {
	foreach (array_diff(scandir($work . '/configs'), ['.', '..']) as $entry) unlink($work . '/configs/' . $entry);
	rmdir($work . '/configs');
	foreach (array_diff(scandir($work), ['.', '..']) as $entry) unlink($work . '/' . $entry);
	rmdir($work);
	if (is_file($log)) unlink($log);
});
define('BASE_PATH', $work);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	$parts = explode('_', $class);
	if (count($parts) < 3) return;
	$module = array_shift($parts);
	$base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
	$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
	if (is_file($path)) require_once $path;
});

class Shops_Form_Contact
{
	public static array $values = [];
	public function isValid($data): bool { return true; }
	public function getValues(): array { return self::$values; }
}

class Shops_Form_Checkout extends Shops_Form_Contact {}

// The own templates of the tenant as the public model returns them (oldest not deleted row of the website owner).
class Shops_Model_DbTable_Emailtemplate
{
	public static array $rows = [];
	public function getEmailtemplate(string $module, string $controller): ?array { return $module === 'shops' ? (self::$rows[$controller] ?? null) : null; }
}

class Shops_Model_DbTable_Emailmessage
{
	private static int $next = 1000;
	public function getAdapter() { return null; }
	public function getClientId(): int { return 7; }
	public function addEmailmessage(array $data): int { return ++self::$next; }
	public function updateEmailmessage(int $id, array $data): void {}
}

class DEEC_Email
{
	public static array $messages = [];
	public static function prepareMessageData(array $message): array { return $message + ['response' => 'pending']; }
	public static function sendMessage(array $smtp, array $message): array { self::$messages[] = $message; return ['sent' => true, 'error' => '']; }
}

class SiteEmailFlashMessenger extends Zend_Controller_Action_Helper_Abstract
{
	public function getName() { return 'FlashMessenger'; }
	public function addMessage($message) { throw new RuntimeException('Website mail created a flash message'); }
}

require_once $root . '/application/controllers/helpers/Email.php';

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if (!$condition) throw new RuntimeException($message);
}

Zend_Controller_Action_HelperBroker::addHelper(new SiteEmailFlashMessenger());
Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer')->view = new class {
	public function translate(string $message): string { return $message; }
};

function send(string $controller, string $language, array $overrides = []): array
{
	$shop = ['id' => 41, 'clientid' => 7, 'title' => 'Example <Shop>', 'url' => 'https://shop.example.invalid', 'emailsender' => 'shop@example.invalid',
		'smtphost' => 'smtp.shop.example.invalid', 'smtpuser' => 'shop-smtp-user', 'language' => $language, 'logo' => ''];
	$shop['smtpcredential'] = DEEC_Mail_Smtp::seal(Zend_Db::factory('Pdo_Mysql', ['host' => '127.0.0.1', 'username' => 'unused', 'password' => '', 'dbname' => 'unused']), 'shop', $shop, 'shop-smtp-password');
	Zend_Registry::set('Shop', $shop);
	$post = array_replace(['email' => 'customer@example.invalid', 'name' => 'Ada Example', 'subject' => 'Question', 'message' => 'Please call me.'], $overrides);
	Shops_Form_Contact::$values = $post;
	DEEC_Email::$messages = [];
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$request = new Zend_Controller_Request_Http();
	$request->setModuleName('shops')->setControllerName($controller)->setActionName('send')->setPost($post);
	Zend_Controller_Front::getInstance()->setRequest($request);
	(new Application_Controller_Action_Helper_Email())->sendEmail('shops', $controller);
	return DEEC_Email::$messages;
}

function logged(): string
{
	global $log;
	$text = is_file($log) ? (string)file_get_contents($log) : '';
	if (is_file($log)) file_put_contents($log, '');
	return $text;
}

$service = Shops_Service_EmailTemplates::class;
$marker = '/t#t|SHOPS_|#[A-Z][A-Z0-9_]*#/';

// A new installation has no templates: every notification is sent with the default in the website language.
foreach (['de_DE' => ['Ihre Nachricht an uns', 'vielen Dank für Ihre Nachricht', 'Mit freundlichen Grüßen'], 'en_US' => ['Your message to us', 'thank you for your message', 'Kind regards']] as $language => [$subject, $intro, $regards]) {
	Shops_Model_DbTable_Emailtemplate::$rows = [];
	$messages = send('contact', $language);
	check(count($messages) === 2 && $messages[0]['subject'] === $subject && $messages[0]['body'] === $messages[1]['body'], $language . ': default contact mail not sent to customer and shop: ' . json_encode(array_column($messages, 'subject')));
	$body = $messages[0]['body'];
	check(str_contains($body, $intro) && str_contains($body, $regards) && str_contains($body, 'Please call me.') && str_contains($body, 'Ada Example'), $language . ': default contact text or entered values missing');
	check(str_contains($body, 'Example &lt;Shop&gt;') && str_contains($body, 'https://shop.example.invalid') && !preg_match($marker, $body), $language . ': default contact text left markers or raw values: ' . $body);
	$messages = send('inquiry', $language);
	check(count($messages) === 2 && !preg_match($marker, $messages[0]['subject'] . $messages[0]['body']) && str_contains($messages[0]['body'], $regards), $language . ': default inquiry mail incomplete');
}
check(logged() === '', 'Default texts wrote log entries');

// Every text key of the defaults exists in both languages, and the defaults pass their own checks.
foreach (['de_DE', 'en_US'] as $locale) {
	$translator = new DEEC_Translate($locale);
	$translator->loadModule('shops');
	foreach ($service::NOTIFICATIONS as $notification) {
		$default = $service::defaults($notification);
		preg_match_all('/t#t(.*?)t#t/', $default['subject'] . $default['body'], $keys);
		foreach (array_unique($keys[1]) as $key) check($translator->has($key), $locale . ': default text key missing: ' . $key);
		$problems = $service::problems($default, $notification);
		check(!$problems['errors'] && !$problems['notices'], $notification . ': default text has problems: ' . json_encode($problems));
	}
}

// The order confirmation default: items in their table, both addresses, the order summary appended as before.
Zend_Registry::set('Shop', ['id' => 41, 'clientid' => 7, 'title' => 'Example Shop', 'url' => 'https://shop.example.invalid', 'emailsender' => 'shop@example.invalid', 'language' => 'de_DE']);
$body = new ReflectionMethod(Application_Controller_Action_Helper_Email::class, 'getEmailBody');
$formData = ['subject' => 'Order', 'message' => 'Note', 'differentshippingaddress' => 0];
foreach (['name', 'company', 'department', 'street', 'city', 'postcode', 'country', 'phone'] as $field) $formData['billing' . $field] = 'Billing ' . $field;
$formData['billingname'] = '<b>Ada</b> #ORDER_ITEMS# t#tSHOPS_EMAIL_REGARDSt#t #USER_DETAILS#';
$order = ['currency' => 'EUR', 'total' => 100, 'taxes' => 19, 'grosstotal' => 119, 'snapshot' => json_encode(['version' => 2, 'freight' => ['goods_net' => '100.00', 'label' => 'Parcel', 'net' => '0.00']])];
$items = [['title' => 'Cold room #USER_DETAILS#', 'sku' => 'CR-1', 'quantity' => 2, 'price' => 50]];
[$html, $subject] = $body->invoke(new Application_Controller_Action_Helper_Email(), 'shops', 'checkout', $formData, ['subject' => 'Order', 'message' => 'Note', 'orderid' => 'B-1001', 'orderdate' => '2026-12-22', '__shop_order' => $order], $items);
check($subject === 'Ihre Bestellung' && str_contains($html, 'Bestellnummer: B-1001') && str_contains($html, 'Rechnungsadresse') && str_contains($html, 'Lieferadresse'), 'Default order confirmation incomplete');
check(substr_count($html, 'Cold room #USER_DETAILS#') === 1 && str_contains($html, '119,00') && !str_contains(str_replace('t#tSHOPS_EMAIL_REGARDSt#t', '', $html), 'SHOPS_'), 'Order items or summary missing in the default order confirmation');
// Entered values stay what was entered: escaped, never expanded as placeholders or translated as text markers.
check(substr_count($html, '&lt;b&gt;Ada&lt;/b&gt; #ORDER_ITEMS# t#tSHOPS_EMAIL_REGARDSt#t #USER_DETAILS#') === 3 && !str_contains($html, '<b>Ada'), 'Entered order values were expanded or not escaped');

// The order items fill a complete table with headings where the template has them as a paragraph (as the editor saves it);
// an older template with its own table body for them receives only the rows.
$items_html = static fn(string $html): string => preg_replace('/\s+/', ' ', $html);
check(preg_match('~<table[^>]*><thead><tr><th[^>]*>Artikel</th><th[^>]*>Menge</th>.*?</thead><tbody>\s*<tr.*?Cold room~s', $html) === 1 && !preg_match('~<p>\s*<table~', $html), 'Default order items are not one complete table: ' . $items_html($html));
$send = fn(): string => $body->invoke(new Application_Controller_Action_Helper_Email(), 'shops', 'checkout', $formData, ['subject' => 'Order', 'message' => 'Note', 'orderid' => 'B-1001', 'orderdate' => '2026-12-22', '__shop_order' => $order], $items)[0];
Shops_Model_DbTable_Emailtemplate::$rows = ['checkout' => ['id' => 7, 'subject' => 'Order', 'body' => '<table><thead><tr><th>Own heading</th></tr></thead><tbody>#ORDER_ITEMS#</tbody></table><div>#USER_DETAILS#</div>']];
$html = $send();
check(preg_match('~<tbody>\s*<tr.*?Cold room~s', $html) === 1 && substr_count($html, '<thead>') === 1 && !str_contains($html, 'Artikel</th>') && !preg_match('~<div>\s*<table~', $html), 'An older template with its own table body did not receive only the rows: ' . $items_html($html));
Shops_Model_DbTable_Emailtemplate::$rows = ['checkout' => ['id' => 8, 'subject' => 'Order', 'body' => '<p>Thanks</p><p style="margin: 0">&nbsp;#ORDER_ITEMS# </p><p>Note #USER_DETAILS#</p>']];
$html = $send();
check(str_contains($html, 'Artikel</th>') && preg_match('~Cold room~', $html) === 1 && !preg_match('~<p[^>]*>(\s|&nbsp;)*<table~', $html) && preg_match('~<p>Note <table~', $html) === 1, 'An edited template did not receive the complete items table, or a paragraph with more text lost its wrapper: ' . $items_html($html));
Shops_Model_DbTable_Emailtemplate::$rows = [];

// An own template is sent as written; text markers in it are still translated.
Shops_Model_DbTable_Emailtemplate::$rows = ['contact' => ['id' => 5, 'subject' => " Re: #MESSAGES_SUBJECT#\n", 'body' => '<p>Own text t#tSHOPS_EMAIL_REGARDSt#t</p>#MESSAGES_MESSAGE#']];
$messages = send('contact', 'de_DE', ['message' => 'Hi #USER_DETAILS# t#tSHOPS_EMAIL_CONTACT_SUBJECTt#t <i>x</i>']);
check(count($messages) === 2 && $messages[0]['subject'] === 'Re: Question', 'Own subject not used or not trimmed: ' . ($messages[0]['subject'] ?? ''));
check(str_contains($messages[0]['body'], 'Own text Mit freundlichen Grüßen') && str_contains($messages[0]['body'], 'Hi #USER_DETAILS# t#tSHOPS_EMAIL_CONTACT_SUBJECTt#t &lt;i&gt;x&lt;/i&gt;'), 'Own text or entered message changed: ' . $messages[0]['body']);
check(logged() === '', 'A valid own template wrote log entries');

// Notices are sent and logged: unknown placeholders, active content of old templates.
Shops_Model_DbTable_Emailtemplate::$rows = ['contact' => ['id' => 6, 'subject' => 'Hello', 'body' => '<p onclick="x()">Text #ORDER_NUMBER# #NOPE#</p>']];
check(count(send('contact', 'de_DE')) === 2, 'A template with notices was not sent');
$text = logged();
check(str_contains($text, 'Shop email template "contact" #6 is sent with notices: active, placeholders (#ORDER_NUMBER#, #NOPE#)'), 'Notices were not logged: ' . $text);

// An invalid own template is not replaced by the default: nothing is sent and the reason is reported to the caller.
foreach ([['subject' => '  ', 'body' => '<p>Text</p>'], ['subject' => 'Hello', 'body' => '<p> </p><style>p{}</style>']] as $index => $row) {
	Shops_Model_DbTable_Emailtemplate::$rows = ['inquiry' => ['id' => 8 + $index] + $row];
	$error = '';
	try { send('inquiry', 'de_DE'); } catch (RuntimeException $e) { $error = $e->getMessage(); }
	check($error === 'Shop email template "inquiry" #' . (8 + $index) . ' is invalid and was not sent: ' . ($index ? 'body' : 'subject') && DEEC_Email::$messages === [], 'Invalid template was sent or replaced: ' . $error);
}

// Other shop mails keep their stored template only.
Shops_Model_DbTable_Emailtemplate::$rows = ['offer' => ['id' => 9, 'subject' => '', 'body' => 'Offer']];
check($service::forSending('offer') === Shops_Model_DbTable_Emailtemplate::$rows['offer'] && $service::forSending('unknown') === [], 'Offer template handling changed');

// The checks of a stored template.
$problems = static fn(string $subject, string $body, string $notification = 'contact'): array => $service::problems(['subject' => $subject, 'body' => $body], $notification);
check($problems('', '<p>x</p>')['errors'] === ['subject'] && $problems('S', '<p>&nbsp;</p>')['errors'] === ['body'] && $problems("S\r\nBcc: x", '<p>x</p>')['notices'] === ['subject_characters'], 'Subject or body checks wrong');
check($problems('S', '<p>#ORDER_ITEMS#</p>')['placeholders'] === ['ORDER_ITEMS'] && $problems('S', '<table>#ORDER_ITEMS#</table>', 'checkout')['placeholders'] === [], 'Placeholders are not checked per notification');
check($problems('#SHOP_TITLE#', '<p>x</p>')['placeholders'] === ['SHOP_TITLE'], 'Subject placeholders other than #MESSAGES_SUBJECT# are accepted');
$old = $problems('S', '<html><head><style>p{}</style></head><body><center><p>x</p></center><script>x</script></body></html>');
check($old['errors'] === [] && $old['notices'] === ['active', 'removed'] && $old['removed'] === ['head', 'style', 'center', 'script'] && $service::reported($old) === ['active'], 'Old template elements are not reported: ' . json_encode($old));

// The notifications a website sends in its mode.
check($service::forSite(['checkoutenabled' => 1]) === ['checkout'] && $service::forSite(['checkoutenabled' => 1, 'inquiryenabled' => 1]) === ['checkout', 'contact', 'inquiry']
	&& $service::forSite(['contactenabled' => 1]) === ['contact'] && $service::forSite([]) === [], 'Notifications of a website mode are wrong');

echo "PASS: {$checks} website e-mail template, default text, sending and placeholder checks\n";
