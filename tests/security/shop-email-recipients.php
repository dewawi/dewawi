<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run with: php tests/security/shop-email-recipients.php (in-memory fixtures, no SMTP connection).
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
// Mirror of the installation with its own configs directory, so the test key never lands in the repository.
$work = sys_get_temp_dir() . '/dewawi-shop-email-' . bin2hex(random_bytes(6));
mkdir($work . '/configs', 0700, true);
foreach (array_diff(scandir($root), ['.', '..', 'configs']) as $entry) symlink($root . '/' . $entry, $work . '/' . $entry);
foreach (array_diff(scandir($root . '/configs'), ['.', '..', 'mail-credentials.key', 'mail.ini']) as $entry) symlink($root . '/configs/' . $entry, $work . '/configs/' . $entry);
file_put_contents($work . '/configs/mail-credentials.key', 'DEWAWI-MAIL-KEY-1 ' . base64_encode(random_bytes(32)) . "\n");
register_shutdown_function(static function () use ($work): void {
    foreach (array_diff(scandir($work . '/configs'), ['.', '..']) as $entry) unlink($work . '/configs/' . $entry);
    rmdir($work . '/configs');
    foreach (array_diff(scandir($work), ['.', '..']) as $entry) unlink($work . '/' . $entry);
    rmdir($work);
});
define('BASE_PATH', $work);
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

class Shops_Form_Contact
{
    public static array $values = [];
    public function isValid($data): bool { return true; }
    public function getValues(): array { return self::$values; }
}

class Shops_Form_Checkout extends Shops_Form_Contact {}

class Shops_Model_DbTable_Emailtemplate
{
    public function getEmailtemplate(string $module, string $controller): ?array
    {
        return ['subject' => 'Shop message', 'body' => '#MESSAGES_MESSAGE# #USER_DETAILS#'];
    }
}

class Shops_Model_DbTable_Emailmessage
{
    public static array $inserted = [];
    public static array $rows = [];
    private static int $nextId = 1000;

    public function getAdapter() { return null; }
    public function getClientId(): int { return (int)Zend_Registry::get('Shop')['clientid']; }

    public function addEmailmessage(array $data): int
    {
        $id = ++self::$nextId;
        $data['clientid'] = (int)Zend_Registry::get('Shop')['clientid'];
        self::$inserted[$id] = $data;
        self::$rows[$id] = $data;
        return $id;
    }

    public function updateEmailmessage(int $id, array $data): void
    {
        self::$rows[$id] = array_replace(self::$rows[$id], $data);
    }

    public static function reset(): void
    {
        self::$inserted = [];
        self::$rows = [];
    }
}

class Shops_Model_DbTable_Order
{
    private int $clientId;
    public static array $order = ['id' => 77, 'clientid' => 7, 'shopid' => 41, 'token' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'email' => 'customer@example.invalid'];
    public function setClientId(int $clientId): self { $this->clientId = $clientId; return $this; }
    public function getByCheckoutToken(int $siteId, string $token): ?array {
        return $this->clientId === self::$order['clientid'] && $siteId === self::$order['shopid'] && $token === self::$order['token'] ? self::$order : null;
    }
}

class Shops_Model_DbTable_Orderpos
{
    public function setClientId(int $clientId): self { return $this; }
    public function getForOrder(array $order): array { return []; }
}

class DEEC_Email
{
    public static array $behaviors = [];
    public static array $smtp = [];
    public static array $messages = [];

    public static function prepareMessageData(array $message): array
    {
        return [
            'contactid' => (int)($message['contactid'] ?? 0),
            'documentid' => (int)($message['documentid'] ?? 0),
            'purpose' => $message['purpose'] ?? 'marketing',
            'senderclientid' => $message['senderclientid'] ?? null,
            'campaignid' => !empty($message['campaignid']) ? (int)$message['campaignid'] : null,
            'feedbackid' => !empty($message['feedbackid']) ? (int)$message['feedbackid'] : null,
            'module' => (string)($message['module'] ?? ''),
            'controller' => (string)($message['controller'] ?? ''),
            'sender' => trim((string)($message['sender'] ?? '')),
            'recipient' => trim((string)($message['recipient'] ?? '')),
            'cc' => self::addresses($message['cc'] ?? ''),
            'bcc' => self::addresses($message['bcc'] ?? ''),
            'replyto' => trim((string)($message['replyto'] ?? '')) ?: null,
            'subject' => (string)($message['subject'] ?? ''),
            'body' => (string)($message['body'] ?? ''),
            'attachment' => implode(',', (array)($message['attachments'] ?? [])),
            'response' => 'pending',
        ];
    }

    public static function sendMessage(array $smtp, array $message): array
    {
        self::$smtp[] = $smtp;
        self::$messages[] = $message;
        $behavior = array_shift(self::$behaviors);
        if ($behavior instanceof Exception) throw $behavior;
        if ($behavior === true) return ['sent' => true, 'error' => ''];
        if (is_array($behavior)) return $behavior;
        return ['sent' => false, 'error' => 'Fixture SMTP rejection'];
    }

    private static function addresses($addresses): ?string
    {
        $values = is_array($addresses) ? $addresses : explode(',', (string)$addresses);
        $values = array_values(array_unique(array_filter(array_map('trim', $values))));
        return $values ? implode(',', $values) : null;
    }
}

class ShopEmailRecipientFlashMessenger extends Zend_Controller_Action_Helper_Abstract
{
    public function getName() { return 'FlashMessenger'; }
    public function addMessage($message) { throw new RuntimeException('Shop mail created a flash message'); }
}

require_once $root . '/application/controllers/helpers/Email.php';

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

Zend_Controller_Action_HelperBroker::addHelper(new ShopEmailRecipientFlashMessenger());
$viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer');
$viewRenderer->view = new class {
    public function translate(string $message): string { return $message; }
};

function sendShopEmail(string $customerEmail, string $internalEmail, array $behaviors, string $controller = 'contact', int $orderId = 0, array $overrides = [], ?array $site = null, ?string $requestController = null, ?array $inquiry = null, array $attachPaths = []): array
{
    $shop = [
        'id' => 41,
        'clientid' => 7,
        'title' => 'Example Shop',
        'url' => 'https://shop.example.invalid',
        'logo' => 'logo.png',
        'emailsender' => $internalEmail,
        'smtphost' => 'smtp.shop.example.invalid',
        'smtpuser' => 'shop-smtp-user',
    ];
    $shop['smtpcredential'] = DEEC_Mail_Smtp::seal(Zend_Db::factory('Pdo_Mysql', ['host' => '127.0.0.1', 'username' => 'unused', 'password' => '', 'dbname' => 'unused']), 'shop', $shop, 'shop-smtp-password');
    Zend_Registry::set('Shop', $shop);
    $post = [
        'email' => $customerEmail,
        'name' => 'Ada Example',
        'subject' => 'Question',
        'message' => 'Please contact me.',
        'cc' => 'copy-one@example.invalid, copy-two@example.invalid',
        'bcc' => 'blind@example.invalid',
        'replyto' => 'reply@example.invalid',
        '__attach_paths' => [__FILE__],
    ];
    if ($controller === 'checkout') {
        $post = array_merge($post, ['module' => 'shops', 'controller' => 'checkout', 'checkout_token' => str_repeat('a', 32), 'orderid' => '1000', 'orderdate' => '2026-11-20', 'differentshippingaddress' => 0]);
        foreach (['billing', 'shipping'] as $prefix) foreach (['name', 'company', 'department', 'street', 'postcode', 'city', 'country', 'phone'] as $field) $post[$prefix . $field] = 'Fixture';
        Zend_Registry::set('SiteContext', new DEEC_Site_Context($site ?? ['id' => 41, 'clientid' => 7]));
    }
    $post = array_replace($post, $overrides);
    Shops_Form_Contact::$values = $post;
    Shops_Model_DbTable_Emailmessage::reset();
    DEEC_Email::$behaviors = $behaviors;
    DEEC_Email::$smtp = [];
    DEEC_Email::$messages = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = [];
    $request = new Zend_Controller_Request_Http();
    $request->setModuleName('shops')->setControllerName($requestController ?? $controller)->setActionName('send')->setPost($post);
    $request->setParams(['documentid' => 9999, 'campaignid' => 9999, 'messageid' => 9999, 'contactid' => 9999]);
    Zend_Controller_Front::getInstance()->setRequest($request);

    return (new Application_Controller_Action_Helper_Email())->sendEmail('shops', $controller, false, null, $orderId, $inquiry, $attachPaths);
}

$result = sendShopEmail('customer@example.invalid', 'shop@example.invalid', [true, true]);
check($result === ['ok' => true, 'sent' => 2, 'failed' => 0, 'customerAccepted' => true, 'internalAccepted' => true], 'Two successful shop sends returned the wrong result');
check(count(Shops_Model_DbTable_Emailmessage::$inserted) === 2 && count(DEEC_Email::$messages) === 2, 'Different recipients did not create two attempts');
$inserted = array_values(Shops_Model_DbTable_Emailmessage::$inserted);
$rows = array_values(Shops_Model_DbTable_Emailmessage::$rows);
check(array_column($inserted, 'recipient') === ['customer@example.invalid', 'shop@example.invalid'], 'Email history does not contain each actual recipient');
check(array_column($inserted, 'response') === ['pending', 'pending'], 'Email attempts were not initially stored as pending');
check(array_column($rows, 'response') === ['sent', 'sent'], 'Successful recipient attempts were not marked sent');
check(array_column($inserted, 'clientid') === [7, 7], 'Shop email history lost tenant ownership');
check(DEEC_Email::$messages[0]['to'] === ['customer@example.invalid'] && DEEC_Email::$messages[1]['to'] === ['shop@example.invalid'], 'Recipients still share an SMTP envelope');
// Public shop input must not add recipients, reply targets, attachments or record references.
foreach (DEEC_Email::$messages as $message) check(empty($message['cc']) && empty($message['bcc']) && empty($message['replyTo']) && !$message['attachments'], 'Public shop input routed recipients or attachments');
check(array_column($inserted, 'documentid') === [0, 0] && array_column($inserted, 'contactid') === [0, 0] && array_column($inserted, 'campaignid') === [null, null], 'Public shop input set message references');
// Offer notifications attach only the server-generated document and reference the stored inquiry.
$result = sendShopEmail('customer@example.invalid', 'shop@example.invalid', [true, true], 'offer', 0, [], null, null, ['config' => [], 'data' => ['email' => 'customer@example.invalid'], 'row' => ['id' => 77, 'clientid' => 7, 'shopid' => 41, 'formid' => 0, 'created' => '2026-12-12 10:00:00']], [__FILE__]);
$expectedAttachments = [['path' => __FILE__, 'name' => basename(__FILE__)]];
check($result['customerAccepted'] === true && DEEC_Email::$messages[0]['attachments'] === $expectedAttachments && DEEC_Email::$messages[1]['attachments'] === $expectedAttachments && empty(DEEC_Email::$messages[0]['cc']), 'Server offer attachment was not sent to both recipients');
check(array_column(Shops_Model_DbTable_Emailmessage::$inserted, 'documentid') === [77, 77], 'Inquiry notifications are not linked to the stored inquiry');
check(DEEC_Email::$messages[0]['fromEmail'] === 'shop@example.invalid' && DEEC_Email::$messages[1]['fromEmail'] === 'shop@example.invalid', 'Shop sender changed between attempts');
check(DEEC_Email::$messages[0]['subject'] === DEEC_Email::$messages[1]['subject'] && DEEC_Email::$messages[0]['body'] === DEEC_Email::$messages[1]['body'], 'Existing template content changed between recipients');
check(DEEC_Email::$smtp[0]['host'] === 'smtp.shop.example.invalid' && DEEC_Email::$smtp[1]['host'] === 'smtp.shop.example.invalid' && DEEC_Email::$smtp[0]['password'] === 'shop-smtp-password', 'An attempt did not use shop SMTP');
check(DEEC_Email::$messages[0]['emailmessageId'] !== DEEC_Email::$messages[1]['emailmessageId'], 'Attempts did not receive separate message IDs');

$result = sendShopEmail('SHOP@example.invalid', 'shop@example.invalid', [true]);
check($result['customerAccepted'] === true && $result['internalAccepted'] === true && $result['sent'] === 1, 'Identical recipients did not share their accepted result');
check(count(Shops_Model_DbTable_Emailmessage::$inserted) === 1 && count(DEEC_Email::$messages) === 1, 'Identical recipients created duplicate attempts');

$result = sendShopEmail('customer@example.invalid', 'shop@example.invalid', [true, false]);
check($result['customerAccepted'] === true && $result['internalAccepted'] === false, 'Internal rejection changed the customer result');
check($result['ok'] === false && $result['sent'] === 1 && $result['failed'] === 1, 'Mixed recipient result counters are wrong');
check(array_column(Shops_Model_DbTable_Emailmessage::$rows, 'response') === ['sent', 'Fixture SMTP rejection'], 'Internal rejection was not stored separately');

$result = sendShopEmail('customer@example.invalid', 'shop@example.invalid', [false, true]);
check($result['customerAccepted'] === false && $result['internalAccepted'] === true, 'Customer rejection changed the internal result');
check(array_column(Shops_Model_DbTable_Emailmessage::$rows, 'response') === ['Fixture SMTP rejection', 'sent'], 'Customer rejection was not stored separately');

$result = sendShopEmail('customer@example.invalid', 'shop@example.invalid', [false, false]);
check($result === ['ok' => false, 'sent' => 0, 'failed' => 2, 'customerAccepted' => false, 'internalAccepted' => false], 'Two rejected recipients returned the wrong result');

$result = sendShopEmail('customer@example.invalid', 'shop@example.invalid', [new RuntimeException('Fixture transport exception'), true]);
check($result['customerAccepted'] === false && $result['internalAccepted'] === true, 'First transport exception prevented or changed the second attempt');
check(count(DEEC_Email::$messages) === 2 && array_column(Shops_Model_DbTable_Emailmessage::$rows, 'response') === ['Fixture transport exception', 'sent'], 'Transport exception was not isolated and stored');

$result = sendShopEmail('invalid-recipient', 'shop@example.invalid', [true]);
check($result['customerAccepted'] === false && $result['internalAccepted'] === true, 'Invalid customer recipient was silently ignored or stopped the internal attempt');
check(count(Shops_Model_DbTable_Emailmessage::$inserted) === 2 && count(DEEC_Email::$messages) === 1, 'Invalid recipient did not receive a tracked failed attempt');
check(array_column(Shops_Model_DbTable_Emailmessage::$rows, 'response') === ['Invalid shop email recipient', 'sent'], 'Invalid recipient error was not stored');

$result = sendShopEmail('customer@example.invalid', 'shop@example.invalid', [true, true], 'contact', 0, ['module' => 'shops', 'controller' => 'order']);
check(array_column(Shops_Model_DbTable_Emailmessage::$rows, 'controller') === ['contact', 'contact'], 'Public contact input forged an order notification');
$result = sendShopEmail('customer@example.invalid', 'shop@example.invalid', [true, true], 'contact', 0, ['module' => 'sales', 'controller' => 'order']);
check(array_column(Shops_Model_DbTable_Emailmessage::$rows, 'module') === ['shops', 'shops'] && array_column(Shops_Model_DbTable_Emailmessage::$rows, 'controller') === ['contact', 'contact'], 'Public shop input forged another document namespace');

$result = sendShopEmail('customer@example.invalid', 'shop@example.invalid', [true, false], 'checkout', 77);
$rows = array_values(Shops_Model_DbTable_Emailmessage::$rows);
check($result['customerAccepted'] === true && $result['internalAccepted'] === false, 'Order recipient outcomes were conflated');
check(array_column($rows, 'documentid') === [77, 77] && array_column($rows, 'controller') === ['order', 'order'] && array_column($rows, 'module') === ['shops', 'shops'], 'Verified order linkage was replaced by public routing input');
check(array_column($rows, 'deliverystatus') === ['accepted', 'failed'], 'Order mail acceptance/failure states were not recorded');
foreach (DEEC_Email::$messages as $message) {
    check(empty($message['cc']) && empty($message['bcc']) && empty($message['replyTo']) && !$message['attachments'], 'Public checkout routed unapproved recipients or attachments');
}
check(array_column($rows, 'campaignid') === [null, null], 'Order notification was linked to an injected campaign');
foreach ([
    [78, [], null],
    [77, ['checkout_token' => str_repeat('b', 32)], null],
    [77, ['email' => 'other@example.invalid'], null],
    [77, [], ['id' => 42, 'clientid' => 7]],
    [77, [], ['id' => 41, 'clientid' => 8]],
] as [$orderId, $overrides, $site]) {
    try {
        sendShopEmail('customer@example.invalid', 'shop@example.invalid', [true, true], 'checkout', $orderId, $overrides, $site);
        throw new LogicException('Invalid order notification context accepted');
    } catch (RuntimeException $e) {
        check(!DEEC_Email::$messages && !Shops_Model_DbTable_Emailmessage::$inserted, 'Rejected order context sent or stored mail');
    }
}
Zend_Registry::getInstance()->offsetUnset('SiteContext');

$result = sendShopEmail('customer@example.invalid', 'shop@example.invalid', [true, true], 'contact', 0,
    ['documentid' => 999, 'campaignid' => 999, 'contactid' => 999, 'messageid' => 999], null, 'checkout');
foreach (DEEC_Email::$messages as $message) {
    check(empty($message['cc']) && empty($message['bcc']) && empty($message['replyTo']) && !$message['attachments'], 'Freight inquiry leaked public checkout routing into contact notifications');
}
foreach (Shops_Model_DbTable_Emailmessage::$rows as $row) {
    check($row['documentid'] === 0 && $row['contactid'] === 0 && $row['campaignid'] === null && $row['controller'] === 'contact', 'Freight inquiry forged document or contact linkage');
}

Shops_Model_DbTable_Order::$order += ['currency' => 'EUR', 'total' => 112, 'taxes' => 21.28, 'grosstotal' => 133.28,
    'snapshot' => json_encode(['version' => 2, 'freight' => ['goods_net' => '100.00', 'label' => 'Delivery', 'net' => '12.00']])];
$result = sendShopEmail('customer@example.invalid', 'shop@example.invalid', [true, true], 'checkout', 77,
    ['__shop_order' => ['total' => 0, 'grosstotal' => 0], 'shipping_net' => 0]);
check($result['sent'] === 2 && count(DEEC_Email::$messages) === 2, 'Snapshot totals interrupted customer/internal mail');
foreach (DEEC_Email::$messages as $message) {
    check(str_contains($message['body'], '133.28') && str_contains($message['body'], '12.00'), 'Notification totals came from browser data instead of persisted order');
}
Zend_Registry::getInstance()->offsetUnset('SiteContext');

$paymentSnapshot = json_decode(Shops_Model_DbTable_Order::$order['snapshot'], true); $paymentSnapshot['version'] = 4;
$paymentSnapshot['payment'] = ['status' => 'ready', 'payment_status' => 'unconfirmed', 'selected' => ['kind' => 'prepayment', 'title' => 'Stored bank transfer', 'instructions' => 'Stored transfer instructions', 'payee' => 'Fixture beneficiary', 'iban' => 'DE89370400440532013000', 'paymentreference' => 'Order number']];
Shops_Model_DbTable_Order::$order['snapshot'] = json_encode($paymentSnapshot);
$result = sendShopEmail('customer@example.invalid', 'shop@example.invalid', [true, true], 'checkout', 77, ['paymentmethod' => 999, 'iban' => 'FORGED', 'payment_status' => 'paid']);
check($result['sent'] === 2, 'Stored payment interrupted customer/internal notifications');
foreach (DEEC_Email::$messages as $message) {
    check(str_contains($message['body'], 'Stored bank transfer') && str_contains($message['body'], 'DE89370400440532013000') && str_contains($message['body'], 'Stored transfer instructions') && !str_contains($message['body'], 'FORGED'), 'Customer/internal notification used browser payment information');
    check(str_contains($message['body'], 'SHOPS_PAYMENT_UNCONFIRMED') && !str_contains($message['body'], 'payment_status'), 'Notification automatically confirmed payment');
}
Zend_Registry::getInstance()->offsetUnset('SiteContext');

$contactSource = file_get_contents($root . '/application/modules/shops/controllers/ContactController.php');
$inquirySource = file_get_contents($root . '/application/modules/shops/controllers/InquiryController.php');
$checkoutSource = file_get_contents($root . '/application/modules/shops/controllers/CheckoutController.php');
check(str_contains($contactSource, "notificationSent = !empty(\$emailResult['customerAccepted'])"), 'Contact success does not follow customer acceptance');
check(substr_count($inquirySource, "return !empty(\$result['customerAccepted'])") === 2, 'Inquiry or offer success does not follow customer acceptance');
check(str_contains($checkoutSource, "notificationSent = !empty(\$emailResult['customerAccepted'])"), 'Checkout success does not follow customer acceptance');
check(str_contains($contactSource . $inquirySource . $checkoutSource, 'internal notification was not accepted by SMTP'), 'Internal notification failures are not logged');

echo "OK ({$checks} checks)\n";
