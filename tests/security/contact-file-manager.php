<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Reuse the article request runner and the real storage/permission fixtures.
ob_start();
require __DIR__ . '/item-file-manager.php';
ob_end_clean();
require_once $root . '/application/modules/contacts/controllers/ContactController.php';
$checks = 0;
storedFixture('library/FileManager/dialog.php', '<?php $session = ["language" => "de"]; echo "<html><head></head><body>Contact manager fixture</body></html>";');

function setupContactManager(bool $shared = false, string $rights = 'view,edit', int $id = 94001): string
{
    global $adapter;
    setupStoredFiles($shared);
    $owner = $shared ? 70 : 7;
    Zend_Registry::set('Client', ['id' => 7, 'parentid' => $shared ? 70 : 0, 'modules' => ['contacts' => $owner, 'items' => 7, 'sales' => $owner]]);
    $adapter->rows['permission'][0]['contacts'] = json_encode(['contact' => explode(',', $rights)]);
    $adapter->rows['contact'] = [['id' => $id, 'contactid' => 84001, 'clientid' => $owner, 'deleted' => 0]];
    $adapter->rows['quote'][0]['contactid'] = 84001;
    $adapter->rows['quote'][0]['clientid'] = $owner;
    Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
    Zend_Auth::getInstance()->getStorage()->write((object)['id' => 42]);
    $view = new Zend_View();
    $view->assign(['id' => $id, 'module' => 'contacts', 'controller' => 'contact', 'action' => str_contains($rights, 'edit') ? 'edit' : 'view']);
    $helper = new Zend_View_Helper_FileManager();
    $helper->setView($view);
    $helper->FileManager();
    return 'contacts/' . (new DEEC_Directory())->getUrl($id, $owner);
}

class ContactManagerDirectory extends Application_Controller_Action_Helper_Directory
{
    public array $types = [];
    public function getName() { return 'Directory'; }
    public function isWritable($id, $type, $flashMessenger) { $this->types[] = $type; return true; }
}
class ContactManagerMainMenu extends Zend_Controller_Action_Helper_Abstract
{
    public function getName() { return 'MainMenu'; }
    public function getMainMenu() { return []; }
}
class ContactManagerContactController extends Contacts_ContactController
{
    public function init() { $this->view = new Zend_View(); parent::init(); }
}

$directory = new ContactManagerDirectory();
Zend_Controller_Action_HelperBroker::addHelper($directory);
Zend_Controller_Action_HelperBroker::addHelper(new ContactManagerMainMenu());
foreach (['view', 'view,edit'] as $rights) {
    setupContactManager(false, $rights, 93900);
    $directory->types = [];
    $request = (new Zend_Controller_Request_Http())->setModuleName('contacts')->setControllerName('contact')->setActionName('view')->setParam('id', 93900);
    new ContactManagerContactController($request, new Zend_Controller_Response_Http());
    check(!in_array('contact', $directory->types, true), 'Contact initialization prepared the main root before record authorization');
    check(in_array('attachment', $directory->types, true), 'Contact attachment preparation changed');
}

foreach ([false, true] as $shared) {
    // Both creation and import persist records without initializing the main files tree.
    foreach ([94001, 94002] as $id) {
        $folder = setupContactManager($shared, 'view,edit', $id);
        $attachment = DEEC_Emailattachment::getDirectory('contacts', 'contact', $id, $shared ? 70 : 7);
        mkdir($attachment, 0775, true);
        check(!is_dir(BASE_PATH . '/files/' . $folder), 'Attachment preparation initialized the main contact tree');
        [$status, $body] = itemManagerRequest();
        check($status === 200 && str_contains($body, 'Contact manager fixture') && is_dir(BASE_PATH . '/files/' . $folder), 'Authorized missing contact root failed: ' . $status . ' ' . $body);
        check(itemManagerRequest()[0] === 200, 'Existing contact root failed');
        $media = new StoredFileMediaController(new Zend_Controller_Request_Http(), new Zend_Controller_Response_Http());
        check($media->allowed($folder, $folder . '/manual.pdf', 'edit'), 'Ordinary contact upload path denied');
        check(!$media->allowed($folder, $folder . '/quote.pdf', 'edit'), 'Missing issued PDF could be replaced');
        check(!$media->allowed($folder, $folder . '/copy/quote.pdf', 'edit'), 'Nested missing issued PDF could be replaced');
        $session = new Zend_Session_Namespace('FileManager');
        check(itemManagerRequest('execute', 'POST', ['csrf_token' => $session->csrf_token, 'path' => $folder . '/', 'name' => 'quote.pdf', 'new_content' => 'Blocked replacement'], ['action' => 'create_file'])[0] === 403
            && !is_file(BASE_PATH . '/files/' . $folder . '/quote.pdf'), 'Manager create-file could replace a missing issued original');
        check((new Zend_Session_Namespace('FileManager'))->context['ownerid'] === ($shared ? 70 : 7), 'Contact helper lost the effective owner');
    }
    $folder = setupContactManager($shared, 'view', 94003);
    [$status, , $writable] = itemManagerRequest();
    check($status === 403 && !$writable && !is_dir(BASE_PATH . '/files/' . $folder), 'Read-only open created a contact root or retained writes');
    mkdir(BASE_PATH . '/files/' . $folder, 0775, true);
    [$status, , $writable] = itemManagerRequest();
    check($status === 200 && !$writable, 'Existing contact directory lost read-only access');
    $session = new Zend_Session_Namespace('FileManager');
    check(itemManagerRequest('execute', 'POST', ['csrf_token' => $session->csrf_token, 'path' => $folder . '/', 'name' => 'denied.txt'], ['action' => 'create_file'])[0] === 403, 'Read-only write reached vendor code');
}

foreach (['foreign', 'deleted', 'unknown', 'invalid', 'no-view', 'no-edit', 'none', 'guest', 'switched', 'wrong-owner', 'unrelated'] as $index => $case) {
    $folder = setupContactManager(false, 'view,edit', 94100 + $index);
    $session = new Zend_Session_Namespace('FileManager');
    if ($case === 'foreign') $adapter->rows['contact'][0]['clientid'] = 8;
    if ($case === 'deleted') $adapter->rows['contact'][0]['deleted'] = 1;
    if ($case === 'unknown') $adapter->rows['contact'] = [];
    if ($case === 'invalid') $session->context = array_replace($session->context, ['id' => '94100x']);
    if ($case === 'no-view') $adapter->rows['permission'][0]['contacts'] = '{"contact":["edit"]}';
    if ($case === 'no-edit') $adapter->rows['permission'][0]['contacts'] = '{"contact":["view"]}';
    if ($case === 'none') $adapter->rows['permission'][0]['contacts'] = '{}';
    if ($case === 'guest') Zend_Auth::getInstance()->clearIdentity();
    if ($case === 'switched') $session->context = array_replace($session->context, ['clientid' => 8]);
    if ($case === 'wrong-owner') $session->context = array_replace($session->context, ['ownerid' => 8]);
    if ($case === 'unrelated') $session->context = array_replace($session->context, ['controller' => 'contactperson']);
    check(itemManagerRequest()[0] === 403 && !is_dir(BASE_PATH . '/files/' . $folder), 'Invalid contact context created a root: ' . $case);
    if ($case === 'foreign' || $case === 'deleted' || $case === 'unknown' || $case === 'unrelated') {
        mkdir(BASE_PATH . '/files/' . $folder, 0775, true);
        check(itemManagerRequest()[0] === 403, 'Existing root bypassed contact authorization: ' . $case);
    }
}

$folder = setupContactManager(false, 'view,edit', 94200);
$session = new Zend_Session_Namespace('FileManager');
foreach ([$folder . '/extra', $folder . '/../94201', $folder . '/%2e%2e/94201', $folder . '/%252e%252e/94201', $folder . "\0", $folder . '\\extra', 'contacts/0/0/7/9/4/94200', 'contacts/8/0/8/9/4/94200', 'uploads/7/0/7'] as $path) {
    $session->subfolder = $path;
    check(itemManagerRequest()[0] === 403 && !is_dir(BASE_PATH . '/files/' . $folder), 'Noncanonical contact root accepted');
}
$session->subfolder = $folder;
$ancestor = dirname(BASE_PATH . '/files/' . $folder);
if (!is_dir($ancestor)) mkdir($ancestor, 0775, true);
symlink(BASE_PATH . '/safe/item-symlink-target', BASE_PATH . '/files/' . $folder);
check(itemManagerRequest()[0] === 403, 'Contact root symlink accepted');
unlink(BASE_PATH . '/files/' . $folder);
symlink(BASE_PATH . '/safe/missing-contact-target', BASE_PATH . '/files/' . $folder);
check(itemManagerRequest()[0] === 403 && !file_exists(BASE_PATH . '/safe/missing-contact-target'), 'Dangling contact root symlink accepted');
unlink(BASE_PATH . '/files/' . $folder);
chmod($ancestor, 0555);
try {
    check(!is_writable($ancestor), 'Unwritable-parent fixture must run without root privileges');
    check(itemManagerRequest()[0] === 500 && !is_dir(BASE_PATH . '/files/' . $folder), 'Unwritable parent did not fail safely');
} finally { chmod($ancestor, 0775); }

$folder = setupContactManager(false, 'view,edit', 95200);
$ancestor = dirname(BASE_PATH . '/files/' . $folder);
if (!is_dir(dirname($ancestor))) mkdir(dirname($ancestor), 0775, true);
symlink(BASE_PATH . '/safe/item-symlink-target', $ancestor);
check(itemManagerRequest()[0] === 403 && !is_dir(BASE_PATH . '/safe/item-symlink-target/95200'), 'Contact ancestor symlink accepted');
unlink($ancestor);

$folder = setupContactManager(false, 'view,edit', 94201);
$session = new Zend_Session_Namespace('FileManager');
check(itemManagerRequest('upload', 'GET')[0] === 405, 'Contact upload accepted GET');
check(itemManagerRequest('upload', 'POST')[0] === 403, 'Contact upload accepted missing CSRF');
check(itemManagerRequest('upload', 'POST', ['csrf_token' => $session->csrf_token])[0] === 403 && !is_dir(BASE_PATH . '/files/' . $folder), 'Upload prepared a missing contact root');

rename(BASE_PATH . '/files', BASE_PATH . '/saved-files');
try {
    check(itemManagerRequest()[0] === 403 && !file_exists(BASE_PATH . '/files'), 'Manager recreated a missing storage base');
} finally { rename(BASE_PATH . '/saved-files', BASE_PATH . '/files'); }

echo "PASS: $checks contact FileManager directory, owner, permissions and original-PDF checks\n";
