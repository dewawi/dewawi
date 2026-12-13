<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run with: php tests/security/smtp-routing.php (configuration checks only, no SMTP connection).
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
require_once $root . '/application/controllers/helpers/Email.php';

// Disposable installation directory with a key; the adapter is never connected because the key already exists.
$work = sys_get_temp_dir() . '/dewawi-smtp-routing-' . bin2hex(random_bytes(6));
mkdir($work . '/configs', 0700, true);
define('BASE_PATH', $work);
file_put_contents($work . DEEC_Mail_Credentials::FILE, 'DEWAWI-MAIL-KEY-1 ' . base64_encode(random_bytes(32)) . "\n");
register_shutdown_function(static function () use ($work): void { @unlink($work . DEEC_Mail_Credentials::FILE); @rmdir($work . '/configs'); @rmdir($work); });
$db = Zend_Db::factory('Pdo_Mysql', ['host' => '127.0.0.1', 'username' => 'unused', 'password' => '', 'dbname' => 'unused']);

// The session copy of the user holds no password; the helper reads the stored account for each send.
class Users_Model_DbTable_User
{
    public static ?array $row = null;
    public function getActiveUserById(int $id): ?array { return self::$row !== null && (int)self::$row['id'] === $id ? self::$row : null; }
}

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

function emailConfig(string $module): array
{
    static $method;
    if (!$method) {
        $method = new ReflectionMethod(Application_Controller_Action_Helper_Email::class, 'getEmailConfig');
        $method->setAccessible(true);
    }
    return $method->invoke(new Application_Controller_Action_Helper_Email(), $module);
}

function expectConfigError(string $module, string $message): void
{
    try {
        emailConfig($module);
    } catch (RuntimeException $e) {
        check($e->getMessage() === $message, 'Unexpected SMTP configuration error: ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('Missing SMTP configuration was accepted');
}

$central = [
    'id' => 3,
    'clientid' => 7,
    'smtphost' => 'email-smtp.central.example.invalid',
    'smtpport' => 587,
    'smtpauth' => 1,
    'smtpsecure' => 'tls',
    'smtpuser' => 'central-user',
];
$central['smtpcredential'] = DEEC_Mail_Smtp::seal($db, 'client', $central, 'central-password');
Zend_Registry::set('Config', $central);
$shopRow = [
    'id' => 41,
    'clientid' => 7,
    'title' => 'Example Shop',
    'emailsender' => 'shop@example.invalid',
    'smtphost' => 'smtp.shop.example.invalid',
    'smtpuser' => 'shop-user',
    'smtppass' => null,
];
$shopRow['smtpcredential'] = DEEC_Mail_Smtp::seal($db, 'shop', $shopRow, 'shop-password');
Zend_Registry::set('Shop', $shopRow);
Users_Model_DbTable_User::$row = [
    'id' => 42,
    'clientid' => 7,
    'email' => 'user@example.invalid',
    'emailsender' => 'Example User',
    'smtphost' => 'smtp.user.example.invalid',
    'smtpuser' => 'smtp-user@example.invalid',
    'smtppass' => null,
];
Users_Model_DbTable_User::$row['smtpcredential'] = DEEC_Mail_Smtp::seal($db, 'user', Users_Model_DbTable_User::$row, 'user-password');
// A password in the registry (as before E1B.2) is never used.
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7, 'smtphost' => 'smtp.user.example.invalid', 'smtpuser' => 'smtp-user@example.invalid', 'smtppass' => 'registry-password']);

[$smtp, $fromEmail, $fromName] = emailConfig('shops');
check($smtp === [
    'host' => 'smtp.shop.example.invalid',
    'auth' => true,
    'username' => 'shop-user',
    'password' => 'shop-password',
    'secure' => 'ssl',
    'port' => 465,
], 'Shop email did not use the shop SMTP configuration');
check($fromEmail === 'shop@example.invalid' && $fromName === 'Example Shop', 'Shop sender changed');

[$smtp, $fromEmail, $fromName] = emailConfig('contacts');
check($smtp === ['host' => 'smtp.user.example.invalid', 'auth' => true, 'username' => 'smtp-user@example.invalid', 'password' => 'user-password', 'secure' => 'ssl', 'port' => 465], 'Normal email did not use the user SMTP configuration');
check($smtp['host'] !== $central['smtphost'], 'Normal email used the central SMTP configuration');
check($fromEmail === 'smtp-user@example.invalid' && $fromName === 'Example User', 'Normal email sender changed unexpectedly');

$shop = Zend_Registry::get('Shop');
$shop['smtphost'] = '';
Zend_Registry::set('Shop', $shop);
expectConfigError('shops', 'Shop SMTP host is missing');
$shop['smtphost'] = "smtp.shop.example.invalid\ninvalid";
Zend_Registry::set('Shop', $shop);
expectConfigError('shops', 'Shop SMTP host is invalid');
$shop['smtphost'] = 'smtp.shop.example.invalid';
// The password only works for the server, account and owner it was stored for; plaintext is never used.
foreach ([
    'missing' => [['smtpcredential' => null], DEEC_Mail_Smtp::MISSING],
    'plaintext only' => [['smtpcredential' => null, 'smtppass' => 'shop-password'], DEEC_Mail_Smtp::REAUTHORIZE],
    'changed host' => [['smtphost' => 'smtp.attacker.example.invalid'], DEEC_Mail_Smtp::REAUTHORIZE],
    'changed account' => [['smtpuser' => 'other-user'], DEEC_Mail_Smtp::REAUTHORIZE],
    'other shop' => [['id' => 40], DEEC_Mail_Smtp::REAUTHORIZE],
    'other tenant' => [['clientid' => 8], DEEC_Mail_Smtp::REAUTHORIZE],
    'user ciphertext' => [['smtpcredential' => Users_Model_DbTable_User::$row['smtpcredential']], DEEC_Mail_Smtp::REAUTHORIZE],
    'tenant ciphertext' => [['smtpcredential' => $central['smtpcredential']], DEEC_Mail_Smtp::REAUTHORIZE],
    'changed ciphertext' => [['smtpcredential' => substr($shop['smtpcredential'], 0, -6) . (str_ends_with($shop['smtpcredential'], 'AAAA==') ? 'BBBB==' : 'AAAA==')], DEEC_Mail_Smtp::REAUTHORIZE],
] as $label => [$change, $message]) {
    Zend_Registry::set('Shop', array_replace($shop, $change));
    expectConfigError('shops', $message);
}
// A missing key is reported as unavailable, never as a missing password.
rename($work . DEEC_Mail_Credentials::FILE, $work . '/configs/key.moved');
Zend_Registry::set('Shop', $shop);
expectConfigError('shops', 'MESSAGES_SMTP_PASSWORD_UNAVAILABLE');
rename($work . '/configs/key.moved', $work . DEEC_Mail_Credentials::FILE);
$shop['emailsender'] = 'invalid';
Zend_Registry::set('Shop', $shop);
expectConfigError('shops', 'Shop sender email is missing or invalid');

$user = Users_Model_DbTable_User::$row;
Users_Model_DbTable_User::$row['smtpuser'] = '';
expectConfigError('contacts', 'User SMTP username is missing');
Users_Model_DbTable_User::$row['smtpuser'] = 'invalid';
expectConfigError('contacts', 'MESSAGES_SMTP_PASSWORD_REAUTHORIZE');
Users_Model_DbTable_User::$row = ['smtpsecure' => 'tls', 'smtpauth' => 0] + $user;
check(emailConfig('contacts')[0]['port'] === 465, 'Unused user transport fields changed the endpoint or invalidated the password');
Users_Model_DbTable_User::$row = null;
expectConfigError('contacts', 'User is not available');

$campaignSmtp = DEEC_Email::buildSmtpConfig($central);
check($campaignSmtp === ['host' => $central['smtphost'], 'auth' => true, 'username' => 'central-user', 'password' => 'central-password', 'secure' => 'tls', 'port' => 587], 'Central campaign SMTP configuration changed');
foreach (['smtpport' => 25, 'smtpsecure' => 'ssl', 'id' => 4] as $field => $value) {
    try { DEEC_Email::buildSmtpConfig([$field => $value] + $central); throw new LogicException('accepted'); }
    catch (DomainException $e) { check($e->getMessage() === DEEC_Mail_Smtp::REAUTHORIZE, 'Campaign password followed a changed ' . $field); }
}
check(DEEC_Email::buildSmtpConfig(['smtpauth' => 0] + $central)['password'] === '', 'Relay without login received the password');
check(DEEC_Email::buildSmtpConfig(['smtpsecure' => ''] + $central)['secure'] === 'tls', 'A login without transport must require STARTTLS');
check(DEEC_Email::buildSmtpConfig(['id' => 3, 'clientid' => 7]) === null, 'Empty tenant settings must fall back to the user account');
$emailSource = file_get_contents($root . '/library/DEEC/Email.php');
check(str_contains($emailSource, '$smtp = $this->getSmtpConfig($campaign[\'clientid\']);'), 'Campaign no longer loads SMTP by campaign client');
check(str_contains($emailSource, '$smtpConfig = $smtp ? self::buildSmtpConfig($smtp) : null;'), 'Campaign no longer builds the central SMTP configuration');
$helperSource = file_get_contents($root . '/application/controllers/helpers/Email.php');
check(!str_contains($helperSource, 'Application_Model_DbTable_Config') && !str_contains($helperSource, "Zend_Registry::get('Config')"), 'Direct email helper still reads the central SMTP configuration');

echo "OK ({$checks} checks)\n";
