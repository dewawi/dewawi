<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run with: php tests/security/shop-email-content.php (rendering checks only, no SMTP connection).
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
    if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) {
        require_once $path;
        return;
    }
    $parts = explode('_', $class);
    if (count($parts) >= 3) {
        $module = array_shift($parts);
        $base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
        $path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
        if (is_file($path)) require_once $path;
    }
});

class Shops_Model_DbTable_Emailtemplate
{
    public function getEmailtemplate(string $module, string $controller): ?array
    {
        return [
            'subject' => 'Test subject',
            'body' => '#USER_DETAILS#|#MESSAGES_MESSAGE#',
        ];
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

class ShopEmailContentTestView
{
    public array $formData = [];
    public ?array $order = ['orderid' => 'TEST-1000', 'snapshot' => null];
    public ?string $downloadUrl = null;
    public ?bool $notificationSent = null;
    public bool $stored = true;
    public bool $duplicate = false;
    public string $title = '';
    public string $locale = 'de_DE';

    public function translate(string $message, array $values = []): string {
        static $translators = [];
        if (!isset($translators[$this->locale])) {
            $translators[$this->locale] = new DEEC_Translate($this->locale);
            $translators[$this->locale]->loadModule('shops');
        }
        return vsprintf($translators[$this->locale]->t($message), $values);
    }
    public function headTitle(string $title): void {}
    public function Messages(): string { return ''; }
    public function escape($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
    public function url(array $options, string $route): string { return $route === 'shop_home' ? '/site/' : ''; }

    public function render(string $script, array $values): string
    {
        foreach ($values as $key => $value) $this->$key = $value;
        ob_start();
        include $script;
        return (string)ob_get_clean();
    }
}

function renderSuccess(string $view, ?bool $notificationSent, array $values = []): string
{
    global $root;
    return (new ShopEmailContentTestView())->render(
        $root . '/application/modules/shops/views/scripts/' . $view . '/success.phtml',
        array_replace(['notificationSent' => $notificationSent], $values)
    );
}

function checkNoTechnicalStatus(string $html, string $context): void
{
    check(stripos($html, 'smtp') === false, $context . ' exposes an SMTP term');
    check(stripos($html, 'zur weiteren Übermittlung') === false, $context . ' claims SMTP acceptance');
    check(stripos($html, 'zugestellt') === false, $context . ' claims final delivery');
}

$contactSuccess = renderSuccess('contact', true);
check(str_contains($contactSuccess, 'Vielen Dank für Ihre Kontaktaufnahme!'), 'Contact success heading changed');
check(str_contains($contactSuccess, 'Ihre Anfrage ist bei uns eingegangen. Wir werden uns schnellstmöglich bei Ihnen melden.'), 'Contact success text is missing');
check(!str_contains($contactSuccess, 'E-Mail-Bestätigung'), 'Successful contact displays an additional email status');
checkNoTechnicalStatus($contactSuccess, 'Contact success');

$contactFailure = renderSuccess('contact', false);
$inquiryFailureText = 'Ihre Anfrage wurde gespeichert. Leider konnten wir derzeit keine E-Mail-Bestätigung versenden. Bitte senden Sie Ihre Anfrage nicht erneut.';
check(substr_count($contactFailure, $inquiryFailureText) === 1, 'Contact failure message is missing or duplicated');
checkNoTechnicalStatus($contactFailure, 'Contact failure');

$contactNotStored = renderSuccess('contact', null, ['stored' => false]);
check(!str_contains($contactNotStored, 'Ihre Anfrage ist bei uns eingegangen.'), 'Non-stored contact is described as received');
check(!str_contains($contactNotStored, 'Ihre Anfrage wurde gespeichert.'), 'Non-stored contact is described as stored');
$contactDuplicate = renderSuccess('contact', null, ['duplicate' => true]);
check(str_contains($contactDuplicate, 'Diese Anfrage war bereits gespeichert und wurde nicht erneut angelegt.'), 'Contact duplicate notice changed');

$inquirySuccess = renderSuccess('inquiry', true);
check(str_contains($inquirySuccess, 'Vielen Dank für Ihre Anfrage!'), 'Inquiry success heading changed');
check(str_contains($inquirySuccess, 'Ihre Anfrage wurde gespeichert. Wir werden sie schnellstmöglich bearbeiten.'), 'Inquiry success text is missing');
check(!str_contains($inquirySuccess, 'E-Mail-Bestätigung'), 'Successful inquiry displays an additional email status');
checkNoTechnicalStatus($inquirySuccess, 'Inquiry success');
$inquiryFailure = renderSuccess('inquiry', false);
check(substr_count($inquiryFailure, $inquiryFailureText) === 1, 'Inquiry failure message is missing or duplicated');
checkNoTechnicalStatus($inquiryFailure, 'Inquiry failure');

// A numbered inquiry without verified model states its storage once, with number and next step.
$numbered = ['confirmation' => ['number' => '4711', 'model' => null, 'total' => null, 'open' => [], 'complete' => false], 'offerStatus' => 'manual_review'];
$text = fn(string $html): string => trim(preg_replace('/\s+/', ' ', strip_tags($html)));
$plain = $text(renderSuccess('inquiry', true, $numbered));
check(substr_count($plain, 'gespeichert') === 1 && str_contains($plain, 'Ihre Anfrage ist unter der Anfragenummer 4711 gespeichert.') && str_contains($plain, 'Wir prüfen Ihre Angaben und senden Ihnen danach ein passendes Angebot.'), 'Numbered inquiry without model repeats its storage or misses number or next step: ' . $plain);
check(!str_contains($plain, 'nicht erneut') && !str_contains($plain, 'E-Mail-Bestätigung') && !str_contains($plain, 'muss noch geprüft'), 'Numbered inquiry without model shows a failure, duplicate or second review text');
$failed = $text(renderSuccess('inquiry', false, $numbered));
$repeated = $text(renderSuccess('inquiry', null, $numbered + ['duplicate' => true]));
check(substr_count($failed, 'gespeichert') === 1 && str_contains($failed, 'Leider konnten wir derzeit keine E-Mail-Bestätigung versenden. Bitte senden Sie Ihre Anfrage nicht erneut.') && !str_contains($failed, 'bereits gesendet'), 'Failed notification not stated once beside the number: ' . $failed);
check(substr_count($repeated, 'gespeichert') === 1 && str_contains($repeated, 'Sie hatten diese Anfrage bereits gesendet; sie wurde nicht erneut angelegt.') && !str_contains($repeated, 'E-Mail-Bestätigung'), 'Repeated inquiry not distinguishable from a failed notification: ' . $repeated);
$english = $text(renderSuccess('inquiry', null, $numbered + ['duplicate' => true, 'locale' => 'en_US']));
check(str_contains($english, '4711') && !str_contains($english, 'SHOPS_') && !str_contains($english, 'gespeichert'), 'English numbered inquiry text missing: ' . $english);
// Without a number the previous wording stays.
check(str_contains($text(renderSuccess('inquiry', true, ['offerStatus' => 'manual_review'])), 'Die technische oder kaufmännische Konfiguration muss noch geprüft werden.'), 'Inquiry without number lost its review text');

$checkoutSuccess = renderSuccess('checkout', true);
check(str_contains($checkoutSuccess, 'Vielen Dank für Ihre Bestellung!'), 'Checkout success heading changed');
check(str_contains($checkoutSuccess, 'Wir haben Ihre Bestellung erhalten und werden sie schnellstmöglich bearbeiten.'), 'Checkout success text is missing');
check(!str_contains($checkoutSuccess, 'E-Mail-Bestätigung'), 'Successful checkout displays an additional email status');
checkNoTechnicalStatus($checkoutSuccess, 'Checkout success');
$checkoutFailure = renderSuccess('checkout', false);
$checkoutFailureText = 'Ihre Bestellung wurde gespeichert. Leider konnten wir derzeit keine E-Mail-Bestätigung versenden. Bitte geben Sie Ihre Bestellung nicht erneut auf.';
check(substr_count($checkoutFailure, $checkoutFailureText) === 1, 'Checkout failure message is missing or duplicated');
checkNoTechnicalStatus($checkoutFailure, 'Checkout failure');

$noReceipt = renderSuccess('checkout', null, ['order' => null]);
check(!str_contains($noReceipt, 'Vielen Dank für Ihre Bestellung!') && !str_contains($noReceipt, 'Wir haben Ihre Bestellung erhalten'), 'Missing receipt claims an order was stored');

foreach (['contact', 'inquiry', 'checkout'] as $type) {
    $english = renderSuccess($type, false, ['locale' => 'en_US']);
    check(str_contains($english, 'Thank you'), $type . ': English success heading missing');
    check(str_contains($english, 'confirmation email'), $type . ': English email failure missing');
    check(!str_contains($english, 'Vielen Dank') && !str_contains($english, 'SHOPS_'), $type . ': unresolved or German success text');
}

Zend_Registry::set('Shop', [
    'title' => 'Example Shop',
    'url' => 'https://shop.example.invalid',
    'emailsender' => 'shop@example.invalid',
]);
$viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer');
$viewRenderer->view = new class {
    public function translate(string $message): string { return $message; }
};
$bodyMethod = new ReflectionMethod(Application_Controller_Action_Helper_Email::class, 'getEmailBody');
$bodyMethod->setAccessible(true);
[$body] = $bodyMethod->invoke(
    new Application_Controller_Action_Helper_Email(),
    'shops',
    'contact',
    [
        'name' => 'Ada Example',
        'firma' => 'Example GmbH',
        'email' => 'ada@example.invalid',
        'telefon' => '+49 30 123456',
        'custom_request' => 'Custom requirement',
        'inquiry_token' => 'technical-inquiry-token',
        'fax_number' => 'honeypot-value',
        'privacy' => 'privacy-value',
        'checkout_token' => 'technical-checkout-token',
        'review_token' => 'technical-review-token',
    ],
    [
        'name' => 'Ada Example',
        'subject' => 'Question',
        'message' => 'Customer message',
    ],
    null
);
foreach (['technical-inquiry-token', 'honeypot-value', 'privacy-value', 'Inquiry token', 'Fax number', 'Privacy', 'technical-checkout-token', 'technical-review-token'] as $excluded) {
    check(!str_contains($body, $excluded), 'Technical field leaked into #USER_DETAILS#: ' . $excluded);
}
foreach (['Ada Example', 'Example GmbH', 'ada@example.invalid', '+49 30 123456', 'Custom requirement', 'Customer message'] as $customerValue) {
    check(str_contains($body, $customerValue), 'Customer email content is missing: ' . $customerValue);
}

// Entered values are escaped and never read as placeholders or text markers of the template.
[$body] = $bodyMethod->invoke(new Application_Controller_Action_Helper_Email(), 'shops', 'contact',
    ['name' => '<b>Ada</b> #ORDER_ITEMS# t#tSHOPS_FORM_EXPIREDt#t', 'firma' => '#MESSAGES_MESSAGE#'],
    ['name' => 'Ada', 'subject' => 'Question', 'message' => 'Hi #USER_DETAILS# t#tSHOPS_RATE_LIMITt#t &lt;i&gt;'], null);
check(str_contains($body, '&lt;b&gt;Ada&lt;/b&gt; #ORDER_ITEMS# t#tSHOPS_FORM_EXPIREDt#t') && str_contains($body, 'Hi #USER_DETAILS# t#tSHOPS_RATE_LIMITt#t &amp;lt;i&amp;gt;'), 'Entered values were expanded or translated: ' . $body);
check(substr_count($body, '<table') === 1 && !str_contains($body, '<b>Ada'), 'An entered placeholder was filled or a value was not escaped');

$helperSource = file_get_contents($root . '/application/controllers/helpers/Email.php');
check(substr_count($helperSource, "if(\$module !== 'shops' && !\$this->getRequest()->isXmlHttpRequest()) {") === 2 && substr_count($helperSource, "addMessage('MESSAGES_EMAIL_SENT_") === 2, 'Shop or AJAX flash messages are not suppressed for both send outcomes');
foreach (['ContactController.php', 'InquiryController.php', 'CheckoutController.php'] as $controller) {
    $source = file_get_contents($root . '/application/modules/shops/controllers/' . $controller);
    check(!str_contains($source, "addMessage('MESSAGES_EMAIL_SENT_ERROR')"), $controller . ' still duplicates the shop email failure message');
    check(!str_contains($source, 'AnalyticsConsent') && !str_contains($source, 'analyticsConsent'), $controller . ' incorrectly depends on analytics consent');
}
$contactController = file_get_contents($root . '/application/modules/shops/controllers/ContactController.php');
check(str_contains($contactController, "if (!empty(\$data['fax_number']))"), 'Contact honeypot handling changed');
check(str_contains($contactController, '$this->contactDataSession->stored = false;'), 'Honeypot request no longer remains unstored');
check(strpos($contactController, '->saveOnce(') < strpos($contactController, "->sendEmail('shops', 'contact'"), 'Contact email is attempted before persistence');
$contactForm = file_get_contents($root . '/application/modules/shops/forms/Contact.php');
check(str_contains($contactForm, "->setAttrib('aria-hidden', 'true')") && str_contains($contactForm, "->setAttrib('tabindex', '-1')"), 'Contact honeypot is not hidden from assistive technology and keyboard focus');
$inquiryController = file_get_contents($root . '/application/modules/shops/controllers/InquiryController.php');
check(strpos($inquiryController, '->saveOnce(') < strpos($inquiryController, 'sendInquiryNotification('), 'Inquiry email is attempted before persistence');
$checkoutController = file_get_contents($root . '/application/modules/shops/controllers/CheckoutController.php');
$checkoutSaveAt = strpos($checkoutController, '->saveCheckoutOnce(');
$checkoutEmailAt = strpos($checkoutController, "->sendEmail('shops', 'checkout'");
check($checkoutSaveAt !== false && $checkoutEmailAt !== false && $checkoutSaveAt < $checkoutEmailAt, 'Checkout email is attempted before the transactional order persistence');
check(str_contains($checkoutController, "if (\$result['inserted'])"), 'Checkout replay can send a duplicate notification');
$orderModel = file_get_contents($root . '/application/modules/shops/models/DbTable/Order.php');
check(str_contains($orderModel, '->commit()') && !str_contains($orderModel, 'sendEmail('), 'Checkout transaction mixes persistence and email delivery');
$messages = require $root . '/languages/de_DE/default/messages.php';
check($messages['MESSAGES_EMAIL_SENT_SUCCESS'] === 'Die E-Mail wurde zum Versand übergeben.', 'Normal email success message claims more than handoff');
$german = require $root . '/languages/de_DE/shops/shops.php';
$english = require $root . '/languages/en_US/default/common.php';
foreach (['SHOPS_FORM_EXPIRED', 'SHOPS_SUBMISSION_TOO_LARGE', 'SHOPS_RATE_LIMIT', 'SHOPS_SUBMISSION_FAILED', 'SHOPS_CHECKOUT_FAILED'] as $key) {
    check(!empty($german[$key]) && !empty($english[$key]) && $german[$key] !== $english[$key], 'Public submission error is not translated: ' . $key);
}

foreach (['de_DE', 'en_US'] as $locale) {
    Zend_Registry::set('Shop', array_merge(Zend_Registry::get('Shop'), ['language' => $locale]));
    $formData = ['subject' => 'Order', 'message' => 'Saved note', 'differentshippingaddress' => 0];
    foreach (['name', 'company', 'department', 'street', 'city', 'postcode', 'country', 'phone'] as $field) $formData['billing' . $field] = 'Saved ' . $field;
    $freight = ['goods_net' => '100.00', 'label' => 'Delivery <img src=x>', 'net' => '12.00'];
    $order = ['currency' => 'EUR', 'total' => 112, 'taxes' => 21.28, 'grosstotal' => 133.28, 'snapshot' => json_encode(['version' => 2, 'freight' => $freight])];
    [$body] = $bodyMethod->invoke(new Application_Controller_Action_Helper_Email(), 'shops', 'checkout', $formData,
        ['subject' => 'Order', 'message' => 'Saved note', 'orderid' => 123, 'orderdate' => '2026-11-21', '__shop_order' => $order], []);
    check(str_contains($body, $locale === 'de_DE' ? '133,28' : '133.28') && str_contains($body, $locale === 'de_DE' ? '12,00' : '12.00'), 'Email shipping or gross total missing');
    check(str_contains($body, $locale === 'de_DE' ? 'Versandkosten netto' : 'Shipping net amount') && !str_contains($body, 'SHOPS_'), 'Email shipping labels are untranslated');
    check(!str_contains($body, '<img') && str_contains($body, '&lt;img'), 'Snapshot shipping method is not escaped in mail');
    $mixedOrder = ['currency' => 'EUR', 'total' => 212, 'taxes' => 27.56, 'grosstotal' => 239.56, 'snapshot' => json_encode(['version' => 3, 'freight' => $freight,
        'tax' => ['status' => 'calculated', 'groups' => [['taxrate' => 7, 'taxes' => '7.42'], ['taxrate' => 19, 'taxes' => '20.14']]]])];
    [$mixedBody] = $bodyMethod->invoke(new Application_Controller_Action_Helper_Email(), 'shops', 'checkout', $formData,
        ['subject' => 'Order', 'message' => 'Saved note', 'orderid' => 124, 'orderdate' => '2026-11-22', '__shop_order' => $mixedOrder], []);
    check(str_contains($mixedBody, '7 %') && str_contains($mixedBody, '19 %') && str_contains($mixedBody, $locale === 'de_DE' ? '7,42' : '7.42') && str_contains($mixedBody, $locale === 'de_DE' ? '20,14' : '20.14'), 'Saved tax groups missing from localized email');
    check(str_contains($mixedBody, $locale === 'de_DE' ? '239,56' : '239.56') && !str_contains($mixedBody, 'SHOPS_'), 'Mixed tax email lost its saved total or translations');
    $paymentOrder = $mixedOrder;
    $paymentSnapshot = json_decode($paymentOrder['snapshot'], true); $paymentSnapshot['version'] = 4;
    $paymentSnapshot['payment'] = ['status' => 'ready', 'payment_status' => 'unconfirmed', 'selected' => ['kind' => 'prepayment', 'title' => 'Stored transfer <img src=x>', 'instructions' => 'Stored instructions <script>bad</script>', 'payee' => 'Fixture beneficiary', 'iban' => 'DE89370400440532013000', 'paymentreference' => 'Order number']];
    $paymentOrder['snapshot'] = json_encode($paymentSnapshot);
    [$paymentBody] = $bodyMethod->invoke(new Application_Controller_Action_Helper_Email(), 'shops', 'checkout', $formData + ['iban' => 'FORGED', 'payment_status' => 'paid'],
        ['subject' => 'Order', 'message' => 'Saved note', 'orderid' => 125, 'orderdate' => '2026-11-22', '__shop_order' => $paymentOrder], []);
    check(str_contains($paymentBody, 'Stored transfer &lt;img') && str_contains($paymentBody, 'Stored instructions &lt;script&gt;') && !str_contains($paymentBody, '<script>'), 'Payment mail did not escape stored title/instructions');
    check(str_contains($paymentBody, 'DE89370400440532013000') && str_contains($paymentBody, 'Fixture beneficiary') && str_contains($paymentBody, 'Order number') && !str_contains($paymentBody, 'FORGED'), 'Payment mail lost trusted bank details or trusted browser bank data');
    check(str_contains($paymentBody, $locale === 'de_DE' ? 'Zahlung nicht bestätigt' : 'Payment unconfirmed') && !str_contains($paymentBody, 'SHOPS_PAYMENT_'), 'Payment mail claims payment or lacks translation');

}
echo "OK ({$checks} checks)\n";
