<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class): void {
    if ($file = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $file;
});
require $root . '/application/plugins/Acl.php';

class UpdateAccessFlashMessenger extends Zend_Controller_Action_Helper_Abstract
{
    public function getName() { return 'FlashMessenger'; }
    public function addMessage($message) { return $this; }
}
Zend_Controller_Action_HelperBroker::addHelper(new UpdateAccessFlashMessenger());
$auth = Zend_Auth::getInstance();
$auth->setStorage(new Zend_Auth_Storage_NonPersistent());
$account = ['id' => 42, 'admin' => 1, 'operator' => 1, 'activated' => 1, 'deleted' => 0];
$cases = [
    ['active operator', $account, (object)['id' => 42], true],
    ['another operator', array_replace($account, ['id' => 43]), (object)['id' => 43], true],
    ['PDO flags', array_replace($account, ['id' => '42', 'admin' => '1', 'operator' => '1', 'activated' => '1', 'deleted' => '0']), (object)['id' => 42], true],
    ['administrator before migration 036 filled the mark', array_replace($account, ['operator' => null]), (object)['id' => 42], true],
    ['tenant administrator', array_replace($account, ['operator' => 0]), (object)['id' => 42], false],
    ['tenant administrator (PDO)', array_replace($account, ['operator' => '0']), (object)['id' => 42], false],
    ['unknown operator mark', array_replace($account, ['operator' => 2]), (object)['id' => 42], false],
    ['registry copy without operator key', array_diff_key($account, ['operator' => true]), (object)['id' => 42], false],
    ['operator mark without administrator', array_replace($account, ['admin' => 0]), (object)['id' => 42], false],
    ['ordinary user', array_replace($account, ['admin' => 0, 'operator' => 0]), (object)['id' => 42], false],
    ['disabled admin', array_replace($account, ['activated' => 0]), (object)['id' => 42], false],
    ['deleted admin', array_replace($account, ['deleted' => 1]), (object)['id' => 42], false],
    ['unknown admin flag', array_replace($account, ['admin' => 2]), (object)['id' => 42], false],
    ['missing admin flag', array_diff_key($account, ['admin' => true]), (object)['id' => 42], false],
    ['missing active flag', array_diff_key($account, ['activated' => true]), (object)['id' => 42], false],
    ['missing deleted flag', array_diff_key($account, ['deleted' => true]), (object)['id' => 42], false],
    ['invalid account ID', array_replace($account, ['id' => 0]), (object)['id' => 42], false],
    ['mismatched identity', $account, (object)['id' => 43], false],
    ['malformed identity', $account, ['id' => 42], false],
    ['guest', $account, null, false],
];
$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException($message);
};
$check(Zend_Controller_Front::getInstance()->getParam('bootstrap') === null, 'Test must not supply an INI configuration or bootstrap');
foreach ($cases as [$name, $user, $identity, $expected]) {
    foreach ([7, 8, 9] as $tenant) {
        Zend_Registry::set('User', $user + ['clientid' => $tenant]);
        Zend_Registry::set('Client', ['id' => $tenant, 'modules' => ['admin' => 7]]);
        $auth->clearIdentity();
        if ($identity !== null) $auth->getStorage()->write($identity);
        $check(DEEC_SystemOperator::allowed() === $expected, $name . ': permission differs by tenant or requires configuration');
        if ($identity === null) continue;
        foreach ([['updates', 'index', 'GET'], ['updates', 'approve', 'POST'], ['storage', 'index', 'GET'], ['storage', 'copy', 'POST'], ['info', 'index', 'GET'], ['module', 'edit', 'POST'],
            ['client', 'add', 'GET'], ['client', 'copy', 'POST'], ['client', 'delete', 'POST']] as [$controller, $action, $method]) {
            $_SERVER['REQUEST_METHOD'] = $method;
            $request = new Zend_Controller_Request_Http();
            $request->setModuleName('admin')->setControllerName($controller)->setActionName($action);
            $response = new Zend_Controller_Response_Http();
            $acl = new Application_Plugin_Acl(); $acl->setResponse($response); $acl->routeShutdown($request);
            $check($request->getModuleName() === ($expected ? 'admin' : 'default') && $response->getHttpResponseCode() === ($expected ? 200 : 403), $name . ': ACL differs from operator gate for ' . $controller . '/' . $action);
        }
    }
}
foreach ([0, 7] as $parent) {
    foreach ([0, 7] as $modules) {
        foreach ([0, 1] as $admin) {
            Zend_Registry::set('User', array_replace($account, ['admin' => $admin, 'clientid' => 8]));
            Zend_Registry::set('Client', ['id' => 8, 'parentid' => $parent, 'modules' => ['admin' => $modules]]);
            $auth->getStorage()->write((object)['id' => 42]);
            $check(DEEC_SystemOperator::allowed() === ($admin === 1), 'Parent-child context or tenant entitlement changed installation authority');
        }
    }
}
// Rows read from the user table: a missing column (before migration 036) keeps administrators operators; copies must carry the key.
$row = ['id' => 42, 'admin' => 1, 'activated' => 1, 'deleted' => 0];
$check(DEEC_SystemOperator::account($row, true) && !DEEC_SystemOperator::account($row), 'Missing operator column not read as before the migration, or a copy without the key accepted');
$check(!DEEC_SystemOperator::account($row + ['operator' => 0], true) && DEEC_SystemOperator::account($row + ['operator' => '1'], true) && DEEC_SystemOperator::account($row + ['operator' => null], true), 'Stored operator mark misread');
$check(!DEEC_SystemOperator::account(array_replace($row, ['admin' => 0]), true) && !DEEC_SystemOperator::account(array_replace($row, ['activated' => 0]), true), 'Stored row of a non-administrator or a disabled account accepted');
$check(DEEC_SystemOperator::marked(array_replace($row, ['activated' => 0, 'operator' => 1]), true) && DEEC_SystemOperator::marked(array_replace($row, ['deleted' => 1]), true), 'Inactive operator account not protected as operator account');
$check(!DEEC_SystemOperator::marked(array_replace($row, ['operator' => 0]), true) && !DEEC_SystemOperator::marked(array_replace($row, ['admin' => 0, 'operator' => 1]), true), 'Tenant administrator or ordinary user treated as operator account');
// Administration of one tenant: the operator every tenant, a tenant administrator its own tenant and the children, not the parent.
$tenantAdmin = array_replace($row, ['clientid' => 2, 'operator' => 0]);
foreach ([[['id' => 2, 'parentid' => 1], true], [['id' => 4, 'parentid' => 2], true], [['id' => 1, 'parentid' => 0], false], [['id' => 3, 'parentid' => 1], false],
	[['id' => 4, 'parentid' => 2, 'deleted' => 1], false], [[], false]] as [$client, $expected]) {
	$check(DEEC_SystemOperator::administers($tenantAdmin, $client) === $expected, 'Tenant administrator and tenant ' . json_encode($client));
	$check(DEEC_SystemOperator::administers(array_replace($tenantAdmin, ['operator' => 1]), $client) === ($client !== [] && empty($client['deleted'])), 'Operator and tenant ' . json_encode($client));
}
$check(DEEC_SystemOperator::administers(array_diff_key($tenantAdmin, ['operator' => 0]), ['id' => 6, 'parentid' => 0]), 'Before migration 036 an administrator is the operator of every tenant');
foreach ([['admin' => 0], ['activated' => 0], ['deleted' => 1]] as $change) $check(!DEEC_SystemOperator::administers(array_replace($tenantAdmin, $change, ['operator' => 1]), ['id' => 2, 'parentid' => 1]), 'No administration without an active administrator: ' . json_encode($change));
Zend_Registry::getInstance()->offsetUnset('User');
$auth->getStorage()->write((object)['id' => 42]);
$check(!DEEC_SystemOperator::allowed(), 'An authenticated identity without a current account was accepted');
echo 'PASS: ' . $checks . " system operator mark/identity/tenant/ACL cases without user configuration\n";
