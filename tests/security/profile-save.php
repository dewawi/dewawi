<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run with: php tests/security/profile-save.php (no database required).
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class): void {
    if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) {
        require_once $path;
    }
});
require_once $root . '/application/modules/users/controllers/UserController.php';
require_once $root . '/application/modules/users/forms/User.php';
require_once $root . '/application/modules/users/forms/Password.php';
require_once $root . '/application/controllers/helpers/Options.php';

// Disposable key directory; the adapter is never connected because the key already exists.
$work = sys_get_temp_dir() . '/dewawi-profile-save-' . bin2hex(random_bytes(6));
mkdir($work . '/configs', 0700, true);
define('BASE_PATH', $work);
file_put_contents($work . '/configs/mail-credentials.key', 'DEWAWI-MAIL-KEY-1 ' . base64_encode(random_bytes(32)) . "\n");
register_shutdown_function(static function () use ($work): void {
    @unlink($work . '/configs/mail-credentials.key'); @rmdir($work . '/configs');
    @unlink($work . '/cache/login-rate/state.json'); @rmdir($work . '/cache/login-rate'); @rmdir($work . '/cache'); @rmdir($work);
});

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

// Capture writes without opening a database connection.
class Users_Model_DbTable_User {
    public static array $writes = [];
    public static string $password;
    // The stored hash as another request may have changed it after this one read the user.
    public static ?string $storedNow = null;
    public function getUser($id) {
        check((int)$id === 42, 'Controller read another user');
        return ['id'=>42, 'username'=>'profile-user', 'email'=>'profile@example.invalid', 'name'=>'Profile User', 'clientid'=>7, 'locked'=>0, 'lockedtime'=>null,
            'password'=>self::$password, 'smtphost'=>'smtp.example.invalid', 'smtpuser'=>'profile', 'smtppass'=>null, 'smtpcredential'=>null];
    }
    public function replacePassword(int $id, string $current, string $hash, ?int $modifiedby = null): bool {
        if ($current !== (self::$storedNow ?? self::$password)) return false;
        self::$writes[] = ['id'=>$id, 'data'=>['password'=>$hash], 'current'=>$current, 'by'=>$modifiedby];
        return true;
    }
    public function getAdapter() { return Zend_Db::factory('Pdo_Mysql', ['host'=>'127.0.0.1', 'username'=>'unused', 'password'=>'', 'dbname'=>'unused']); }
    public function updateUser($id, $data, $modifiedby = null) {
        self::$writes[] = ['id'=>$id, 'data'=>$data];
    }
}
class ProfileTestAccess extends Zend_Controller_Action_Helper_Abstract {
    public static array $locks = [];
    public function getName() { return 'Access'; }
    public function isLocked($locked, $lockedtime, $userid) { return false; }
    public function lock($id, $userid, $locked, $lockedtime) { self::$locks[] = [$id, $userid]; }
}
class ProfileTestMainMenu extends Zend_Controller_Action_Helper_Abstract {
    public function getName() { return 'MainMenu'; }
    public function getMainMenu() { return []; }
}
class ProfileTestFlashMessenger extends Zend_Controller_Action_Helper_Abstract {
    public function getName() { return 'FlashMessenger'; }
    public function getMessages() { return []; }
    public function getCurrentMessages() { return []; }
    public function clearCurrentMessages() { return $this; }
}

Zend_Controller_Action_HelperBroker::addHelper(new ProfileTestAccess());
Zend_Controller_Action_HelperBroker::addHelper(new ProfileTestMainMenu());
Zend_Controller_Action_HelperBroker::addHelper(new ProfileTestFlashMessenger());
Zend_Controller_Action_HelperBroker::addHelper(new Application_Controller_Action_Helper_Options());
Zend_Layout::startMvc();
Zend_Controller_Front::getInstance()->setControllerDirectory([
    'default'=>$root . '/application/controllers',
    'users'=>$root . '/application/modules/users/controllers',
]);
Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
Users_Model_DbTable_User::$password = password_hash('current-test-password', PASSWORD_DEFAULT);

function saveProfile(array $post, string $action = 'edit'): array {
    Users_Model_DbTable_User::$writes = [];
    ProfileTestAccess::$locks = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    $_POST = [];
    $request = new Zend_Controller_Request_Http();
    // Request identifiers must never select a different user or tenant.
    $request->setModuleName('users')->setControllerName('user')->setActionName($action)
        ->setParams(['module'=>'users', 'controller'=>'user', 'action'=>$action])
        ->setParam('id', 99)->setParam('clientid', 999)->setPost($post);
    $response = new Zend_Controller_Response_Http();
    Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
    $controller = new Users_UserController($request, $response);
    ob_start();
    try {
        $controller->{$action . 'Action'}();
        $body = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    return [$response->getHttpResponseCode(), json_decode($body, true, 512, JSON_THROW_ON_ERROR)];
}

$checks = 0;
foreach ([0, 1] as $admin) {
    Zend_Registry::set('User', ['id'=>42, 'admin'=>$admin, 'clientid'=>7]);
    $forbidden = [
        'admin'=>'1', 'clientid'=>'999', 'id'=>'99', 'username'=>'another-user',
        'activated'=>'1', 'deleted'=>'0', 'createdby'=>'99', 'modifiedby'=>'99',
        'password'=>'new-password', 'stayLoggedIn'=>'1', 'submit'=>'Save', 'unknown'=>'value',
        // Personal sending always uses port 465 with SSL/TLS; these settings are no longer part of the profile.
        'smtpauth'=>'1', 'smtpsecure'=>'tls',
    ];
    foreach ($forbidden as $field => $value) {
        foreach ([['name'=>'Updated', $field=>$value], [$field=>$value], [$field=>$value, 'name'=>'Updated']] as $post) {
            [$status, $body] = saveProfile($post);
            check($status === 403 && $body['saved'] === false, 'Forbidden field accepted: ' . $field);
            check(Users_Model_DbTable_User::$writes === [], 'Forbidden request changed user data: ' . $field);
            check(ProfileTestAccess::$locks === [], 'Forbidden request locked a user: ' . $field);
            $checks++;
        }
    }
    foreach ([
        'name'=>'Updated', 'email'=>'profile@example.invalid', 'emailsender'=>'Sender',
        'smtphost'=>'smtp.example.invalid', 'smtpuser'=>'profile', 'smtppass'=>'smtp-test-password',
    ] as $field => $value) {
        [$status, $body] = saveProfile([$field=>$value]);
        check($status === 200 && $body['saved'] === true, 'Allowed field rejected: ' . $field);
        if ($field === 'smtppass') {
            // The sending password is stored only encrypted, for the server and account it was entered for.
            $data = Users_Model_DbTable_User::$writes[0]['data'] ?? [];
            check(count(Users_Model_DbTable_User::$writes) === 1 && array_keys($data) === ['smtpcredential', 'smtppass', 'smtpbinding'] && $data['smtppass'] === null && $data['smtpbinding'] === null
                && str_starts_with($data['smtpcredential'], 'v2:') && !str_contains($data['smtpcredential'], $value)
                && DEEC_Mail_Smtp::password('user', $data + (new Users_Model_DbTable_User())->getUser(42)) === $value, 'Unexpected profile password write');
        } else {
            check(Users_Model_DbTable_User::$writes === [['id'=>42, 'data'=>[$field=>$value]]], 'Unexpected profile write: ' . $field);
        }
        check(ProfileTestAccess::$locks === [[42, 42]], 'Profile lock targets another user');
        $checks++;
    }
    foreach ([[], ['email'=>'invalid-email']] as $post) {
        [$status, $body] = saveProfile($post);
        check($body['saved'] === false && Users_Model_DbTable_User::$writes === [], 'Invalid profile saved');
        $checks++;
    }
    foreach (['password', 'smtppass'] as $field) {
        [$status, $body] = saveProfile([$field=>'xxxxxxxxxx']);
        check($status === 200 && $body['saved'] === true, 'Password placeholder rejected');
        check(Users_Model_DbTable_User::$writes === [], 'Password placeholder was stored');
        $checks++;
    }
    // An empty field keeps the stored password; only the explicit removal clears it.
    foreach ([['smtppass'=>''], ['smtppassremove'=>'0'], ['smtppassremove'=>'']] as $post) {
        [$status, $body] = saveProfile($post);
        check($status === 200 && $body['saved'] === true && Users_Model_DbTable_User::$writes === [], 'Empty password field or unchecked removal changed the stored password');
        $checks++;
    }
    [$status, $body] = saveProfile(['smtppassremove'=>'1']);
    check($body['saved'] === true && Users_Model_DbTable_User::$writes === [['id'=>42, 'data'=>['smtpcredential'=>null, 'smtppass'=>null, 'smtpbinding'=>null]]], 'Explicit removal did not clear the stored password');
    // Long and multibyte passwords up to the storage limit; longer ones are refused without a write.
    $long = str_repeat('ü', 362) . 'x';
    [$status, $body] = saveProfile(['smtppass'=>$long]);
    check($body['saved'] === true && DEEC_Mail_Smtp::password('user', Users_Model_DbTable_User::$writes[0]['data'] + (new Users_Model_DbTable_User())->getUser(42)) === $long, 'Longest multibyte password not stored');
    [$status, $body] = saveProfile(['smtppass'=>$long . 'y']);
    check($body === ['saved'=>false, 'message'=>'MESSAGES_SMTP_PASSWORD_TOO_LONG'] && Users_Model_DbTable_User::$writes === [], 'Overlong password stored or not explained');
    $checks += 3;
    [$status, $body] = saveProfile(['name'=>'Updated', 'email'=>'profile@example.invalid']);
    check($status === 200 && $body['saved'] === true, 'Multiple allowed fields rejected');
    check(Users_Model_DbTable_User::$writes === [['id'=>42, 'data'=>['name'=>'Updated', 'email'=>'profile@example.invalid']]], 'Multiple fields saved incorrectly');
    $checks++;
}

// Password changes still require the current password and store a hash.
Zend_Registry::set('User', ['id'=>42, 'admin'=>0, 'clientid'=>7]);
[$status, $body] = saveProfile([
    'passwordactual'=>'current-test-password', 'passwordnew'=>'new-test-password',
    'passwordconfirm'=>'new-test-password', 'admin'=>'1', 'clientid'=>'999',
], 'password');
$writes = Users_Model_DbTable_User::$writes;
check($status === 200 && $body['saved'] === true, 'Password change failed');
check(count($writes) === 1 && $writes[0]['id'] === 42 && $writes[0]['by'] === 42, 'Password change targets another user');
check(array_keys($writes[0]['data']) === ['password'], 'Password change persisted extra fields');
check(password_verify('new-test-password', $writes[0]['data']['password']), 'Password was not hashed');
// The new hash replaces only the hash the current password was checked against.
check($writes[0]['current'] === Users_Model_DbTable_User::$password, 'Password change was not conditional on the checked hash');
$checks++;
[$status, $body] = saveProfile([
    'passwordactual'=>'wrong-password', 'passwordnew'=>'new-test-password',
    'passwordconfirm'=>'new-test-password',
], 'password');
check($body === ['saved'=>false, 'message'=>'MESSAGES_PASSWORD_ACTUAL_INVALID'] && Users_Model_DbTable_User::$writes === [], 'Wrong current password allowed an update');
$checks++;
foreach (['kurz'=>'MESSAGES_PASSWORD_TOO_SHORT', 'Profile-User'=>'MESSAGES_PASSWORD_TOO_SHORT', 'passwortpasswort'=>'MESSAGES_PASSWORD_COMMON', 'PROFILE@EXAMPLE.INVALID'=>'MESSAGES_PASSWORD_PERSONAL'] as $new => $message) {
    [$status, $body] = saveProfile(['passwordactual'=>'current-test-password', 'passwordnew'=>$new, 'passwordconfirm'=>$new], 'password');
    check($body === ['saved'=>false, 'message'=>$message] && Users_Model_DbTable_User::$writes === [], 'Weak new password accepted: ' . $message);
    $checks++;
}
// A password changed by another request after this one checked the current password is not overwritten.
Users_Model_DbTable_User::$storedNow = password_hash('changed-elsewhere', PASSWORD_DEFAULT);
[$status, $body] = saveProfile(['passwordactual'=>'current-test-password', 'passwordnew'=>'new-test-password', 'passwordconfirm'=>'new-test-password'], 'password');
check($body === ['saved'=>false, 'message'=>'MESSAGES_SAVE_FAILED'] && Users_Model_DbTable_User::$writes === [], 'Concurrent password change was overwritten');
Users_Model_DbTable_User::$storedNow = null;
$checks++;
echo 'PASS: ' . $checks . " profile and password security cases\n";
