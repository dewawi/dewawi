<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Reuse the real storage models, permissions, controller and isolated filesystem fixtures.
ob_start();
require __DIR__ . '/file-access.php';
ob_end_clean();
ini_set('error_log', '/dev/stderr');
require_once $root . '/application/views/helpers/FileManager.php';
$checks = 0;

// The HTTP suite exercises the real vendor scripts; this fixture marks successful dispatch.
storedFixture('library/FileManager/dialog.php', '<?php $session = ["language" => "de"]; echo "<html><head></head><body>Article manager fixture</body></html>";');

function setupItemManager(bool $shared = false, string $rights = 'view,edit', int $id = 52733): string
{
    global $adapter;
    setupStoredFiles();
    $owner = $shared ? 70 : 7;
    Zend_Registry::set('Client', ['id' => 7, 'parentid' => $shared ? 70 : 0, 'modules' => ['items' => $owner, 'contacts' => 7]]);
    $adapter->rows['permission'][0]['items'] = json_encode(['item' => explode(',', $rights)]);
    $adapter->rows['item'] = [['id' => $id, 'clientid' => $owner, 'deleted' => 0]];
    Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
    Zend_Auth::getInstance()->getStorage()->write((object)['id' => 42]);
    $view = new Zend_View();
    $view->assign(['id' => $id, 'module' => 'items', 'controller' => 'item', 'action' => in_array('edit', explode(',', $rights), true) ? 'edit' : 'view']);
    $helper = new Zend_View_Helper_FileManager();
    $helper->setView($view);
    $helper->FileManager();
    return 'items/' . (new DEEC_Directory())->getUrl($id, $owner);
}

function itemManagerRequest(string $script = 'dialog', string $method = 'GET', array $post = [], array $get = []): array
{
    // Isolate legacy constants/output and keep the parent's in-memory database fixture.
    $resultPath = tempnam(BASE_PATH, 'manager-result-');
    $pid = pcntl_fork();
    if ($pid === -1) throw new RuntimeException('Unable to fork manager request');
    if ($pid === 0) {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = $post;
        $_GET = $get;
        $_FILES = [];
        $request = (new Zend_Controller_Request_Http())->setModuleName('default')->setControllerName('media')->setActionName('manager')->setParams(['managerName' => 'FileManager', 'managerScript' => $script]);
        $response = new Zend_Controller_Response_Http();
        $controller = new StoredFileMediaController($request, $response);
        $controller->view = new Zend_View();
        try {
            $controller->managerAction();
            file_put_contents($resultPath, json_encode([$response->getHttpResponseCode(), $response->getBody(), (new Zend_Session_Namespace('FileManager'))->writable]));
        } catch (Throwable $exception) {
            file_put_contents($resultPath, json_encode([500, (string)$exception, false]));
        }
        // Do not execute the inherited fixture cleanup in the child.
        posix_kill(getmypid(), SIGKILL);
    }
    pcntl_waitpid($pid, $status);
    $result = file_get_contents($resultPath);
    unlink($resultPath);
    return json_decode($result, true, 512, JSON_THROW_ON_ERROR);
}

foreach ([false, true] as $shared) {
    $id = $shared ? 52735 : 52733;
    $folder = setupItemManager($shared, 'view,edit', $id);
    $session = new Zend_Session_Namespace('FileManager');
    check($session->context['ownerid'] === ($shared ? 70 : 7), 'FileManager helper lost the effective item owner');
    $media = new StoredFileMediaController(new Zend_Controller_Request_Http(), new Zend_Controller_Response_Http());
    check(!is_dir(BASE_PATH . '/files/' . $folder) && !$media->allowed('', $folder), 'Missing root no longer reproduces the stored-file rejection');
    [$status, $body] = itemManagerRequest();
    check($status === 200 && str_contains($body, 'Article manager fixture') && is_dir(BASE_PATH . '/files/' . $folder), 'Authorized first open did not create and dispatch the item manager: ' . $status . ' ' . $body);
    check(itemManagerRequest()[0] === 200, 'Existing item directory failed');
    check($media->allowed($folder, $folder . '/new.pdf', 'edit'), 'Authorized new item upload path failed');
    check(!$media->allowed($folder, $folder . '/technical/new.pdf', 'edit'), 'Technical write protection was bypassed');
    check(!$shared || !is_dir(BASE_PATH . '/files/items/' . (new DEEC_Directory())->getUrl($id, 7)), 'Sharing created a child-owned directory');

    $folder = setupItemManager($shared, 'view', 52734);
    [$status, , $writable] = itemManagerRequest();
    check($status === 403 && !$writable && !file_exists(BASE_PATH . '/files/' . $folder), 'View-only open created a directory or retained write permission');
    mkdir(BASE_PATH . '/files/' . $folder, 0775, true);
    [$status, $body, $writable] = itemManagerRequest();
    check($status === 200 && str_contains($body, 'Article manager fixture') && !$writable, 'Existing directory lost read-only access');
    $session = new Zend_Session_Namespace('FileManager');
    check(itemManagerRequest('execute', 'POST', ['path' => $folder . '/', 'name' => 'denied.txt', 'csrf_token' => $session->csrf_token], ['action' => 'create_file'])[0] === 403, 'View-only write reached the manager');
    check(!file_exists(BASE_PATH . '/files/' . $folder . '/denied.txt'), 'View-only write created a file');
}

foreach (['foreign', 'deleted', 'unknown', 'invalid', 'guest', 'switched', 'wrong-owner', 'no-view', 'no-edit', 'unrelated'] as $index => $case) {
    $folder = setupItemManager(false, 'view,edit', 52740 + $index);
    $session = new Zend_Session_Namespace('FileManager');
    if ($case === 'foreign') $adapter->rows['item'][0]['clientid'] = 8;
    if ($case === 'deleted') $adapter->rows['item'][0]['deleted'] = 1;
    if ($case === 'unknown') $adapter->rows['item'] = [];
    if ($case === 'invalid') $session->context = array_replace($session->context, ['id' => '52740x']);
    if ($case === 'guest') Zend_Auth::getInstance()->clearIdentity();
    if ($case === 'switched') $session->context = array_replace($session->context, ['clientid' => 8]);
    if ($case === 'wrong-owner') $session->context = array_replace($session->context, ['ownerid' => 8]);
    if ($case === 'no-view') $adapter->rows['permission'][0]['items'] = '{"item":["edit"]}';
    if ($case === 'no-edit') $adapter->rows['permission'][0]['items'] = '{"item":["view"]}';
    if ($case === 'unrelated') $session->context = array_replace($session->context, ['controller' => 'itemlist']);
    check(itemManagerRequest()[0] === 403 && !file_exists(BASE_PATH . '/files/' . $folder), 'Invalid item context created a root: ' . $case);
    if ($case === 'foreign' || $case === 'deleted') {
        mkdir(BASE_PATH . '/files/' . $folder, 0775, true);
        check(itemManagerRequest()[0] === 403, 'Existing directory bypassed item authorization: ' . $case);
    }
}

// Other pages of the module (inventory, item lists, ledger with the same id) never open an item's folder, existing or not.
foreach (['inventory', 'itemlist', 'ledger', 'pricerule'] as $number => $controller) {
    foreach (['existing', 'missing', 'unknown'] as $index => $case) {
        $folder = setupItemManager(false, 'view,edit', 52850 + 3 * $number + $index);
        if ($case === 'existing') mkdir(BASE_PATH . '/files/' . $folder, 0775, true);
        if ($case === 'unknown') { $adapter->rows['item'] = []; mkdir(BASE_PATH . '/files/' . $folder, 0775, true); }
        $session = new Zend_Session_Namespace('FileManager');
        $session->context = array_replace($session->context, ['controller' => $controller]);
        check(itemManagerRequest()[0] === 403 && is_dir(BASE_PATH . '/files/' . $folder) === ($case !== 'missing'), 'Item folder opened from ' . $controller . ': ' . $case);
    }
}

$folder = setupItemManager(false, 'view,edit', 52841);
$session = new Zend_Session_Namespace('FileManager');
foreach ([$folder . '/extra', $folder . '/../52842', $folder . '/%2e%2e/52842', $folder . '/%252e%252e/52842', $folder . "\0", $folder . '\\extra', 'items/0/0/7/5/2/52841', 'items/8/0/8/5/2/52841', 'uploads/7/0/7'] as $badFolder) {
    $session->subfolder = $badFolder;
    check(itemManagerRequest()[0] === 403 && !file_exists(BASE_PATH . '/files/' . $folder), 'Noncanonical or malicious item root accepted');
}
$session->subfolder = $folder;
storedFixture('safe/item-symlink-target/marker.txt');
if (!is_dir(dirname(BASE_PATH . '/files/' . $folder))) mkdir(dirname(BASE_PATH . '/files/' . $folder), 0775, true);
symlink(BASE_PATH . '/safe/item-symlink-target', BASE_PATH . '/files/' . $folder);
check(itemManagerRequest()[0] === 403, 'Symlink item root accepted');
unlink(BASE_PATH . '/files/' . $folder);
symlink(BASE_PATH . '/safe/missing-item-target', BASE_PATH . '/files/' . $folder);
check(itemManagerRequest()[0] === 403 && !file_exists(BASE_PATH . '/safe/missing-item-target'), 'Dangling symlink item root accepted');
unlink(BASE_PATH . '/files/' . $folder);

$folder = setupItemManager(true, 'view,edit', 62741);
$ancestor = dirname(BASE_PATH . '/files/' . $folder);
mkdir(dirname($ancestor), 0775, true);
symlink(BASE_PATH . '/safe/item-symlink-target', $ancestor);
check(itemManagerRequest()[0] === 403 && !is_dir(BASE_PATH . '/safe/item-symlink-target/62741'), 'Symlink ancestor created an item directory');
unlink($ancestor);

$folder = setupItemManager(false, 'view,edit', 52845);
$session = new Zend_Session_Namespace('FileManager');
check(itemManagerRequest('upload', 'GET')[0] === 405, 'Upload accepted GET');
check(itemManagerRequest('upload', 'POST')[0] === 403, 'Upload accepted missing CSRF');
check(itemManagerRequest('upload', 'POST', ['csrf_token' => $session->csrf_token])[0] === 403 && !is_dir(BASE_PATH . '/files/' . $folder), 'Upload prepared a missing root');

echo "PASS: $checks article FileManager preparation, ownership, permissions and path checks\n";
