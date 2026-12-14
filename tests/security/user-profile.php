<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run with: php tests/security/user-profile.php (no database required).
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class): void {
    if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) {
        require_once $path;
    }
});
require_once $root . '/application/modules/users/controllers/UserController.php';
require_once $root . '/application/modules/users/models/DbTable/User.php';
require_once $root . '/application/modules/users/forms/User.php';
require_once $root . '/application/modules/users/forms/Password.php';

class ProfileTestAdapter extends Zend_Test_DbAdapter
{
    public array $updates = [];
    // Simulates a password changed by another request after this one read the user.
    public static bool $changedElsewhere = false;

    public function update($table, array $bind, $where = '')
    {
        if (self::$changedElsewhere && is_array($where)) return 0;
        $this->updates[] = ['table' => $table, 'data' => $bind, 'where' => $where];
        return 1;
    }
}

class ProfileTestFlashMessenger extends Zend_Controller_Action_Helper_Abstract
{
    public function getName() { return 'FlashMessenger'; }
    public function getMessages() { return []; }
    public function getCurrentMessages() { return []; }
    public function clearCurrentMessages() { return $this; }
}

// Disposable key directory for encrypted sending passwords.
$work = sys_get_temp_dir() . '/dewawi-user-profile-' . bin2hex(random_bytes(6));
mkdir($work . '/configs', 0700, true);
define('BASE_PATH', $work);
file_put_contents($work . '/configs/mail-credentials.key', 'DEWAWI-MAIL-KEY-1 ' . base64_encode(random_bytes(32)) . "\n");
register_shutdown_function(static function () use ($work): void {
    @unlink($work . '/configs/mail-credentials.key'); @rmdir($work . '/configs');
    @unlink($work . '/cache/login-rate/state.json'); @rmdir($work . '/cache/login-rate'); @rmdir($work . '/cache'); @rmdir($work);
});

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

Zend_Controller_Action_HelperBroker::addPath($root . '/application/controllers/helpers', 'Application_Controller_Action_Helper_');
Zend_Controller_Action_HelperBroker::addHelper(new ProfileTestFlashMessenger());
Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7, 'admin' => 0]);
Zend_Registry::set('Client', ['id' => 7]);
Zend_Layout::startMvc();

$user = [
    'id' => 42, 'clientid' => 7, 'admin' => 0, 'activated' => 1, 'deleted' => 0,
    'username' => 'profile-test', 'name' => 'Original', 'email' => 'original@example.test',
    'password' => password_hash('Current-password-1', PASSWORD_DEFAULT),
    'emailsender' => '', 'smtphost' => '', 'smtpauth' => '', 'smtpsecure' => '',
    'smtpuser' => '', 'smtppass' => 'Stored SMTP password', 'smtpcredential' => null, 'locked' => 0, 'lockedtime' => null,
];

function profileRequest(array $post, array $user, string $action = 'edit', bool $ajax = true): array
{
    $adapter = new ProfileTestAdapter();
    $metadata = [];
    foreach (array_keys($user) as $column) {
        $metadata[$column] = [
            'COLUMN_NAME' => $column, 'DATA_TYPE' => 'varchar',
            'PRIMARY' => $column === 'id', 'PRIMARY_POSITION' => 1, 'IDENTITY' => $column === 'id',
        ];
    }
    $adapter->setDescribeTable('user', $metadata);
    $adapter->appendStatementToStack(Zend_Test_DbStatement::createSelectStatement([$user]));
    // SMTP saves read the stored row again to report the state of the stored password.
    $adapter->appendStatementToStack(Zend_Test_DbStatement::createSelectStatement([$user]));
    Zend_Db_Table::setDefaultAdapter($adapter);

    $_POST = $post;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_X_REQUESTED_WITH'] = $ajax ? 'XMLHttpRequest' : '';
    $request = new Zend_Controller_Request_Http();
    // A supplied ID from another tenant must never select the profile being updated.
    $request->setModuleName('users')->setControllerName('user')->setActionName($action)
        ->setParams(['module' => 'users', 'controller' => 'user', 'action' => $action])
        ->setParam('id', 99)->setDispatched(true);
    $response = new Zend_Controller_Response_Http();
    Zend_Controller_Front::getInstance()
        ->setControllerDirectory(dirname(__DIR__, 2) . '/application/modules/users/controllers', 'users')
        ->setRequest($request)->setResponse($response);
    $controller = new Users_UserController($request, $response);

    ob_start();
    try {
        $controller->dispatch($action . 'Action');
        $body = ob_get_contents();
    } finally {
        ob_end_clean();
    }

    $updates = [];
    foreach ($adapter->updates as $update) {
        // Password changes apply only to the hash the current password was checked against.
        $where = $update['where'];
        $conditional = is_array($where) && array_keys($where) === ['id = ?', 'password = ?'] && $where['id = ?'] === 42 && $where['password = ?'] === $user['password'];
        check($update['table'] === 'user' && ($where === 'id = 42' || $conditional), 'Update targeted another user');
        $data = $update['data'];
        if (array_keys($data) === ['locked', 'lockedtime']) continue;
        check(($data['modifiedby'] ?? null) === 42, 'Audit user was overwritten');
        unset($data['modified'], $data['modifiedby']);
        $updates[] = $data;
    }

    return [Zend_Json::decode($body, Zend_Json::TYPE_ARRAY), $updates, $response->getHttpResponseCode()];
}

$cases = [
    ['name', ['name' => 'Updated'], ['name' => 'Updated'], true],
    ['email', ['email' => 'updated@example.test'], ['email' => 'updated@example.test'], true],
    ['invalid email', ['email' => 'invalid'], [], false],
    ['empty request', [], [], false],
    ['password placeholder', ['password' => 'xxxxxxxxxx'], [], true],
    ['SMTP placeholder', ['smtppass' => 'xxxxxxxxxx'], [], true],
    ['SMTP placeholder with name', ['smtppass' => 'xxxxxxxxxx', 'name' => 'Updated'], ['name' => 'Updated'], true],
];
$smtp = [
    'emailsender' => 'Sender', 'smtphost' => 'smtp.example.test', 'smtpuser' => 'mailer', 'smtppass' => 'New SMTP password',
];
foreach ($smtp as $field => $value) {
    $cases[] = [$field, [$field => $value], [$field => $value], true];
}
$forbidden = [
    'admin' => 1, 'clientid' => 99, 'id' => 99, 'activated' => 0, 'deleted' => 1,
    'username' => 'other-user', 'password' => 'Injected password',
    'created' => '2000-01-01', 'createdby' => 99, 'modified' => '2000-01-01', 'modifiedby' => 99,
    'emailsignature' => 'Injected signature', 'stayLoggedIn' => 1, 'submit' => 'Save', 'unknown' => 'value',
    // Personal sending always uses port 465 with SSL/TLS; these settings are no longer part of the profile.
    'smtpauth' => 'login', 'smtpsecure' => 'tls',
];
foreach ($forbidden as $field => $value) {
    $cases[] = [$field . ' alone', [$field => $value], [], false];
    $cases[] = [$field . ' first', [$field => $value, 'name' => 'Updated'], [], false];
    $cases[] = [$field . ' last', ['name' => 'Updated', $field => $value], [], false];
}
$profile = ['name' => 'Updated', 'email' => 'updated@example.test'] + $smtp;
$cases[] = ['full profile', $profile, $profile, true];
$cases[] = ['full profile with foreign ID', ['id' => 99] + $profile, [], false];

// A sending password is stored only encrypted for the server and account saved with it, replacing any plaintext;
// without a server and account it is refused instead of being stored.
foreach ($cases as &$case) {
    if (!isset($case[2]['smtppass'])) continue;
    if (!isset($case[1]['smtphost'])) { $case[2] = []; $case[3] = false; continue; }
    $case[2] = array_diff_key($case[2], ['smtppass' => 1]) + ['smtpcredential' => '*', 'smtppass' => null, 'smtpbinding' => null];
}
unset($case);

$checks = 0;
foreach ($cases as [$label, $post, $expected, $saved]) {
    [$result, $updates] = profileRequest($post, $user);
    check(($result['saved'] ?? null) === $saved, $label . ': unexpected response');
    if ($saved && array_intersect_key($expected, ['smtphost' => 1, 'smtpuser' => 1, 'smtpcredential' => 1])) {
        // The saved form receives an emptied password field and the state of the stored password, never the password.
        check(($result['fields']['smtppass']['value'] ?? null) === '' && is_string($result['fields']['smtppass']['description'] ?? null)
            && !str_contains(json_encode($result), 'SMTP password'), $label . ': password state missing or password returned');
    }
    if (($expected['smtpcredential'] ?? null) === '*') {
        check(count($updates) === 1 && DEEC_Mail_Smtp::password('user', $updates[0] + $user) === $post['smtppass'] && !str_contains(json_encode($updates), $post['smtppass']), $label . ': password not stored encrypted');
        $expected['smtpcredential'] = $updates[0]['smtpcredential'];
    }
    check($updates === ($expected ? [$expected] : []), $label . ': unexpected profile fields were written');
    $checks++;
}

// Allowed field names must not admit array values, even alongside valid fields.
foreach (array_keys($profile) as $field) {
    foreach ([[], ['unexpected'], ['nested' => ['unexpected']]] as $value) {
        foreach ([true, false] as $ajax) {
            [$result, $updates, $status] = profileRequest([$field => $value] + ['name' => 'Updated'], $user, 'edit', $ajax);
            check($status === 400 && $result['saved'] === false && !$updates, 'Array profile value accepted: ' . $field);
            $checks++;
        }
    }
}

// Foreign active locks block all profile writes; own and expired locks allow them.
foreach ([true, false] as $ajax) {
    $lockedUser = array_replace($user, ['locked' => 99, 'lockedtime' => date('Y-m-d H:i:s')]);
    [$result, $updates] = profileRequest(['name' => 'Updated'], $lockedUser, 'edit', $ajax);
    check($result['saved'] === false && $result['message'] === 'locked' && !$updates, 'Active foreign lock allowed a profile write');
    $checks++;
    foreach ([[42, date('Y-m-d H:i:s')], [99, date('Y-m-d H:i:s', time() - 600)]] as [$owner, $time]) {
        $unlockedUser = array_replace($user, ['locked' => $owner, 'lockedtime' => $time]);
        [$result, $updates] = profileRequest(['name' => 'Updated'], $unlockedUser, 'edit', $ajax);
        check($result['saved'] === true && $updates === [['name' => 'Updated']], 'Own or expired lock blocked profile write');
        $checks++;
    }
}

// Password changes must continue to use the existing current-password check and hashing.
$passwordPost = [
    'passwordactual' => 'Current-password-1', 'passwordnew' => 'New password for profile 2',
    'passwordconfirm' => 'New password for profile 2', 'admin' => 1, 'clientid' => 99, 'id' => 99,
];
[$result, $updates] = profileRequest($passwordPost, $user, 'password');
check(($result['saved'] ?? false) && count($updates) === 1, 'Password change failed');
check(array_keys($updates[0]) === ['password'], 'Password change wrote other fields');
check(password_verify('New password for profile 2', $updates[0]['password']), 'New password was not hashed');
$checks++;
foreach (['passwordactual' => 'Wrong password', 'passwordconfirm' => 'Different password'] as $field => $value) {
    [$result, $updates] = profileRequest(array_replace($passwordPost, [$field => $value]), $user, 'password');
    check(empty($result['saved']) && !$updates, 'Invalid password change succeeded');
    $checks++;
}
[$result] = profileRequest(array_replace($passwordPost, ['passwordactual' => 'Wrong password']), $user, 'password');
check($result === ['saved' => false, 'message' => 'MESSAGES_PASSWORD_ACTUAL_INVALID'], 'Wrong current password not reported');
$checks++;
// New passwords need a minimum length and are neither common nor the account's own name or address.
foreach (['short1' => 'MESSAGES_PASSWORD_TOO_SHORT', 'New-password-2' => 'MESSAGES_PASSWORD_TOO_SHORT', 'passwortpasswort' => 'MESSAGES_PASSWORD_COMMON', 'ORIGINAL@EXAMPLE.TEST' => 'MESSAGES_PASSWORD_PERSONAL', 'original@example.test' => 'MESSAGES_PASSWORD_PERSONAL'] as $new => $message) {
    [$result, $updates] = profileRequest(array_replace($passwordPost, ['passwordnew' => $new, 'passwordconfirm' => $new]), $user, 'password');
    check($result === ['saved' => false, 'message' => $message] && !$updates, 'Weak new password accepted: ' . $new);
    $checks++;
}
ProfileTestAdapter::$changedElsewhere = true;
[$result, $updates] = profileRequest($passwordPost, $user, 'password');
ProfileTestAdapter::$changedElsewhere = false;
check($result === ['saved' => false, 'message' => 'MESSAGES_SAVE_FAILED'] && !$updates, 'Concurrent password change was overwritten');
$checks++;

foreach (['passwordactual', 'passwordnew', 'passwordconfirm'] as $field) {
    [$result, $updates, $status] = profileRequest(array_replace($passwordPost, [$field => ['unexpected']]), $user, 'password');
    check($status === 400 && $result['saved'] === false && !$updates, 'Array password value accepted: ' . $field);
    $checks++;
}
foreach ([true, false] as $ajax) {
    [$result, $updates] = profileRequest($passwordPost, $lockedUser, 'password', $ajax);
    check($result['saved'] === false && $result['message'] === 'locked' && !$updates, 'Active foreign lock allowed a password change');
    $checks++;
    foreach ([[42, date('Y-m-d H:i:s')], [99, date('Y-m-d H:i:s', time() - 600)]] as [$owner, $time]) {
        $unlockedUser = array_replace($user, ['locked' => $owner, 'lockedtime' => $time]);
        [$result, $updates] = profileRequest($passwordPost, $unlockedUser, 'password', $ajax);
        check($result['saved'] === true && count($updates) === 1, 'Own or expired lock blocked password change');
        check(array_keys($updates[0]) === ['password'] && password_verify('New password for profile 2', $updates[0]['password']), 'Password lock handling changed stored fields');
        $checks++;
    }
}

echo 'PASS: ' . $checks . " user profile and password cases\n";
