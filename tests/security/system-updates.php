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
$account = ['id' => 42, 'admin' => 1, 'systemoperator' => 1, 'activated' => 1, 'deleted' => 0];
// [name, registry user, identity, operator (allowed()), update (updatesAllowed())]
$cases = [
    ['active operator', $account, (object)['id' => 42], true, true],
    ['another operator', array_replace($account, ['id' => 43]), (object)['id' => 43], true, true],
    ['PDO flags', array_replace($account, ['id' => '42', 'admin' => '1', 'systemoperator' => '1', 'activated' => '1', 'deleted' => '0']), (object)['id' => 42], true, true],
    ['administrator before migration 038 created the column', array_replace($account, ['systemoperator' => null]), (object)['id' => 42], false, true],
    ['administrator with the column of 036 only', array_replace(array_diff_key($account, ['systemoperator' => true]), ['operator' => 1]), (object)['id' => 42], false, false],
    ['tenant administrator', array_replace($account, ['systemoperator' => 0]), (object)['id' => 42], false, false],
    ['tenant administrator (PDO)', array_replace($account, ['systemoperator' => '0']), (object)['id' => 42], false, false],
    ['unknown operator mark', array_replace($account, ['systemoperator' => 2]), (object)['id' => 42], false, false],
    ['registry copy without operator key', array_diff_key($account, ['systemoperator' => true]), (object)['id' => 42], false, false],
    ['operator mark without administrator', array_replace($account, ['admin' => 0]), (object)['id' => 42], false, false],
    ['ordinary user', array_replace($account, ['admin' => 0, 'systemoperator' => 0]), (object)['id' => 42], false, false],
    ['ordinary user before migration 038', array_replace($account, ['admin' => 0, 'systemoperator' => null]), (object)['id' => 42], false, false],
    ['disabled admin', array_replace($account, ['activated' => 0]), (object)['id' => 42], false, false],
    ['disabled admin before migration 038', array_replace($account, ['activated' => 0, 'systemoperator' => null]), (object)['id' => 42], false, false],
    ['deleted admin', array_replace($account, ['deleted' => 1]), (object)['id' => 42], false, false],
    ['deleted admin before migration 038', array_replace($account, ['deleted' => 1, 'systemoperator' => null]), (object)['id' => 42], false, false],
    ['unknown admin flag', array_replace($account, ['admin' => 2]), (object)['id' => 42], false, false],
    ['missing admin flag', array_diff_key($account, ['admin' => true]), (object)['id' => 42], false, false],
    ['missing active flag', array_diff_key($account, ['activated' => true]), (object)['id' => 42], false, false],
    ['missing deleted flag', array_diff_key($account, ['deleted' => true]), (object)['id' => 42], false, false],
    ['invalid account ID', array_replace($account, ['id' => 0]), (object)['id' => 42], false, false],
    ['invalid account ID before migration 038', array_replace($account, ['id' => 0, 'systemoperator' => null]), (object)['id' => 42], false, false],
    ['mismatched identity', $account, (object)['id' => 43], false, false],
    ['mismatched identity before migration 038', array_replace($account, ['systemoperator' => null]), (object)['id' => 43], false, false],
    ['malformed identity', $account, ['id' => 42], false, false],
    ['guest', $account, null, false, false],
];
$checks = 0;
$check = static function(bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException($message);
};
$check(Zend_Controller_Front::getInstance()->getParam('bootstrap') === null, 'Test must not supply an INI configuration or bootstrap');
foreach ($cases as [$name, $user, $identity, $operator, $updates]) {
    foreach ([7, 8, 9] as $tenant) {
        Zend_Registry::set('User', $user + ['clientid' => $tenant]);
        Zend_Registry::set('Client', ['id' => $tenant, 'modules' => ['admin' => 7]]);
        $auth->clearIdentity();
        if ($identity !== null) $auth->getStorage()->write($identity);
        $check(DEEC_SystemOperator::allowed() === $operator && DEEC_SystemOperator::updatesAllowed() === $updates, $name . ': permission differs by tenant or requires configuration');
        if ($identity === null) continue;
        foreach ([['updates', 'index', 'GET'], ['updates', 'approve', 'POST'], ['storage', 'index', 'GET'], ['storage', 'copy', 'POST'], ['info', 'index', 'GET'], ['module', 'edit', 'POST'],
            ['client', 'add', 'GET'], ['client', 'copy', 'POST'], ['client', 'delete', 'POST']] as [$controller, $action, $method]) {
            $_SERVER['REQUEST_METHOD'] = $method;
            $request = new Zend_Controller_Request_Http();
            $request->setModuleName('admin')->setControllerName($controller)->setActionName($action);
            $response = new Zend_Controller_Response_Http();
            $acl = new Application_Plugin_Acl(); $acl->setResponse($response); $acl->routeShutdown($request);
            $expected = $controller === 'updates' ? $updates : $operator;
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
            $check(DEEC_SystemOperator::allowed() === ($admin === 1) && DEEC_SystemOperator::updatesAllowed() === ($admin === 1), 'Parent-child context or tenant entitlement changed installation authority');
        }
    }
}
// Rows read from the user table (SELECT *): before migration 038 the column is missing and no account is operator; every
// active administrator may still approve the update, as in 1.1.9. The operator column of 036 (a copy of the administrator
// flag) is never read. Copies of a row (the registry) carry the key, as NULL before the migration.
$row = ['id' => 42, 'admin' => 1, 'activated' => 1, 'deleted' => 0];
$column = DEEC_SystemOperator::COLUMN;
$check($column === 'systemoperator', 'Operator column renamed');
$check(!DEEC_SystemOperator::account($row) && !DEEC_SystemOperator::account($row + ['operator' => 1]) && !DEEC_SystemOperator::account($row + [$column => null]), 'Operator without a designation');
$check(!DEEC_SystemOperator::account($row + [$column => 0]) && DEEC_SystemOperator::account($row + [$column => '1']) && DEEC_SystemOperator::account($row + [$column => 1]), 'Stored operator mark misread');
$check(!DEEC_SystemOperator::account(array_replace($row, ['admin' => 0, $column => 1])) && !DEEC_SystemOperator::account(array_replace($row, ['activated' => 0, $column => 1])), 'Stored row of a non-administrator or a disabled account accepted');
$check(DEEC_SystemOperator::updater($row, true) && DEEC_SystemOperator::updater($row + ['operator' => 1], true) && !DEEC_SystemOperator::updater($row), 'Updates before migration 038, or a copy without the key accepted');
$check(DEEC_SystemOperator::updater($row + [$column => null]) && !DEEC_SystemOperator::updater($row + [$column => null], true), 'Copy before migration 038 misread');
$check(!DEEC_SystemOperator::updater($row + [$column => 0], true) && !DEEC_SystemOperator::updater($row + [$column => 0]) && DEEC_SystemOperator::updater($row + [$column => '1'], true) && DEEC_SystemOperator::updater($row + [$column => 1]), 'Updates after migration 038 not limited to the operator');
foreach ([['admin' => 0], ['admin' => 2], ['activated' => 0], ['deleted' => 1]] as $change) {
	$check(!DEEC_SystemOperator::updater(array_replace($row, $change), true) && !DEEC_SystemOperator::updater(array_replace($row, $change, [$column => null])) && !DEEC_SystemOperator::updater(array_replace($row, $change, [$column => 1]), true), 'Updates without an active administrator: ' . json_encode($change));
}
$check(DEEC_SystemOperator::marked(array_replace($row, ['activated' => 0, $column => 1])) && DEEC_SystemOperator::marked(array_replace($row, ['deleted' => 1, $column => 1])), 'Inactive operator account not protected as operator account');
$check(!DEEC_SystemOperator::marked($row) && !DEEC_SystemOperator::marked($row + ['operator' => 1]) && !DEEC_SystemOperator::marked($row + [$column => 0]) && !DEEC_SystemOperator::marked(array_replace($row, ['admin' => 0, $column => 1])), 'Tenant administrator or ordinary user treated as operator account');
// The account that approved an update keeps running it while no operator is designated (after 038), not afterwards.
class OperatorCountAdapter extends Zend_Db_Adapter_Pdo_Mysql
{
    public array $users = [];
    protected function _connect() {}
    public function fetchAll($sql, $bind = [], $fetchMode = null)
    {
        if ($sql !== 'SELECT * FROM user WHERE admin = 1 AND activated = 1 AND deleted = 0' || $bind) throw new RuntimeException('Unexpected query');
        return array_values(array_filter($this->users, static fn(array $user): bool => (int)$user['admin'] === 1 && (int)$user['activated'] === 1 && (int)$user['deleted'] === 0));
    }
}
$db = new OperatorCountAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
$approving = $row + [$column => 0];
$db->users = [$approving, ['id' => 43, 'admin' => 1, $column => 1, 'activated' => 0, 'deleted' => 0], ['id' => 44, 'admin' => 0, $column => 1, 'activated' => 1, 'deleted' => 0]];
$check(DEEC_SystemOperator::count($db) === 0 && DEEC_SystemOperator::approver($approving, $db) && !DEEC_SystemOperator::updater($approving, true), 'Approving administrator stopped before an operator is designated');
foreach ([['admin' => 0], ['activated' => 0], ['deleted' => 1]] as $change) $check(!DEEC_SystemOperator::approver(array_replace($approving, $change), $db), 'Approval kept without an active administrator: ' . json_encode($change));
$check(DEEC_SystemOperator::approver($row, $db), 'Approving administrator stopped before migration 038');
$db->users[] = ['id' => 45, 'admin' => 1, $column => 1, 'activated' => 1, 'deleted' => 0];
$check(DEEC_SystemOperator::count($db) === 1 && !DEEC_SystemOperator::approver($approving, $db) && DEEC_SystemOperator::approver(end($db->users), $db), 'Approval of a non-operator kept after the designation');
// Administration of one tenant: the operator every tenant, a tenant administrator its own tenant and the children, not the parent.
$tenantAdmin = array_replace($row, ['clientid' => 2, $column => 0]);
foreach ([[['id' => 2, 'parentid' => 1], true], [['id' => 4, 'parentid' => 2], true], [['id' => 1, 'parentid' => 0], false], [['id' => 3, 'parentid' => 1], false],
	[['id' => 4, 'parentid' => 2, 'deleted' => 1], false], [[], false]] as [$client, $expected]) {
	$check(DEEC_SystemOperator::administers($tenantAdmin, $client) === $expected, 'Tenant administrator and tenant ' . json_encode($client));
	$check(DEEC_SystemOperator::administers(array_diff_key($tenantAdmin, [$column => 0]) + ['operator' => 1], $client) === $expected, 'Administrator before migration 038 and tenant ' . json_encode($client));
	$check(DEEC_SystemOperator::administers(array_replace($tenantAdmin, [$column => 1]), $client) === ($client !== [] && empty($client['deleted'])), 'Operator and tenant ' . json_encode($client));
}
foreach ([['admin' => 0], ['activated' => 0], ['deleted' => 1]] as $change) $check(!DEEC_SystemOperator::administers(array_replace($tenantAdmin, $change, [$column => 1]), ['id' => 2, 'parentid' => 1]), 'No administration without an active administrator: ' . json_encode($change));
Zend_Registry::getInstance()->offsetUnset('User');
$auth->getStorage()->write((object)['id' => 42]);
$check(!DEEC_SystemOperator::allowed() && !DEEC_SystemOperator::updatesAllowed(), 'An authenticated identity without a current account was accepted');
echo 'PASS: ' . $checks . " system operator mark/identity/tenant/ACL cases without user configuration\n";
