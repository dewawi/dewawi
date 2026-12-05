<?php

if (PHP_SAPI !== 'cli') exit(2);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
Zend_Session::$_unitTestEnabled = true;
$auth = Zend_Auth::getInstance();
$auth->getStorage()->write((object)['id' => 42, 'clientid' => 7]);
$checks = 0;
function checkCsrf(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
$token = DEEC_Session::csrfToken();
checkCsrf(strlen($token) === 64 && ctype_xdigit($token), 'Token is not a 256-bit random value');
checkCsrf(DEEC_Session::csrfToken() === $token, 'Parallel tabs rotate a valid token');
foreach ([null, '', [], [$token], str_repeat('0', 64), $token.'x'] as $invalid) checkCsrf(!DEEC_Session::validCsrfToken($invalid), 'Invalid token accepted');
for ($i = 0; $i < 20; $i++) checkCsrf(DEEC_Session::validCsrfToken($token), 'Concurrent auto-save token consumed');
$auth->getStorage()->write((object)['id' => 42, 'clientid' => 8]);
checkCsrf(!DEEC_Session::validCsrfToken($token), 'Previous tenant token accepted');
$other = DEEC_Session::csrfToken();
$auth->getStorage()->write((object)['id' => 42, 'clientid' => 7]);
checkCsrf(!DEEC_Session::validCsrfToken($other) && !DEEC_Session::validCsrfToken($token), 'Returning to a tenant reactivated old tabs');
$token = DEEC_Session::csrfToken();
$auth->getStorage()->write((object)['id' => 43, 'clientid' => 7]);
checkCsrf(!DEEC_Session::validCsrfToken($token), 'Previous user token accepted');
Zend_Registry::set('RequestCsrfToken', DEEC_Session::csrfToken());
$form = new DEEC_Form();
$form->addElement(['name' => 'title', 'type' => 'text']);
checkCsrf(substr_count($form->renderForm(), 'name="_csrf"') === 1, 'Native DEEC form has no unique CSRF field');
$html = $form->renderForm(['tabs' => ['overview' => ['title' => 'Overview'], 'details' => ['title' => 'Details']]]);
checkCsrf(substr_count($html, 'name="_csrf"') === 2, 'Tabbed DEEC forms lack individual fields');
$form->setMethod('get');
checkCsrf(!str_contains($form->renderForm(), 'name="_csrf"'), 'CSRF token can enter a GET URL');
checkCsrf(!array_key_exists('_csrf', $form->getParamElements()) && !array_key_exists('_csrf', $form->getFormatSchema()), 'CSRF metadata entered business form data');
$token = DEEC_Session::csrfToken();
DEEC_Session::logout();
checkCsrf(!DEEC_Session::validCsrfToken($token), 'Logout retained a token');
echo 'PASS: '.$checks." CSRF session, identity, tenant, parallel-tab and native-form checks\n";
