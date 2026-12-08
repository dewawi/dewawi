<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Reuse the real models, permissions and mail helper with the existing in-memory transport.
ob_start();
require __DIR__ . '/quote-email.php';
require_once $root . '/application/modules/contacts/controllers/AttachmentController.php';
require_once $root . '/application/plugins/Csrf.php';
$attachmentChecksStart = $checks;
Zend_Session::$_unitTestEnabled = true;
$testPath = sys_get_temp_dir() . '/dewawi-attachment-test-' . bin2hex(random_bytes(8));
mkdir($testPath, 0700);
define('BASE_PATH', $testPath);

function removeAttachmentTestFiles(string $path): void
{
    if (is_link($path) || !is_dir($path)) { unlink($path); return; }
    foreach (new FilesystemIterator($path) as $entry) removeAttachmentTestFiles($entry->getPathname());
    rmdir($path);
}
register_shutdown_function(static function () use ($testPath): void { removeAttachmentTestFiles($testPath); });

class AttachmentTestAdapter extends QuoteEmailTestAdapter
{
    private ?array $snapshot = null;
    public ?Closure $beforeDelete = null;
    public function beginTransaction() { $this->snapshot = [$this->rows, $this->writes]; return $this; }
    public function commit() { $this->snapshot = null; return $this; }
    public function rollBack() { [$this->rows, $this->writes] = $this->snapshot; $this->snapshot = null; return $this; }
    public function update($table, array $bind, $where = '')
    {
        if ($table === 'emailattachment' && ($bind['deleted'] ?? 0) === 1 && $this->beforeDelete) ($this->beforeDelete)();
        $this->writes[] = [$table, $bind];
        foreach ($this->rows[$table] ?? [] as $index => $row) {
            foreach ((array)$where as $condition) {
                if (!emailWhereMatches($condition, $row)) continue 2;
            }
            $this->rows[$table][$index] = array_replace($row, $bind);
        }
        return 1;
    }
}
class AttachmentTestLayout extends Zend_Controller_Action_Helper_Abstract
{
    public function getName() { return 'Layout'; }
    public function setLayout($layout) {}
    public function disableLayout() {}
}
class AttachmentTestRequest extends Zend_Controller_Request_Http
{
    public string $body = '';
    public array $headers = [];
    public function getRawBody() { return $this->body; }
    public function getHeader($header) { return $this->headers[strtolower($header)] ?? false; }
}
class AttachmentTestUpload
{
    public array $files = [];
    public int $receives = 0;
    public int $failReceiveAt = 0;
    public string $destination;
    public function addValidator(...$args) {}
    public function setDestination($destination) { $this->destination = $destination; }
    public function getFileInfo() { return $this->files; }
    public function isUploaded($file) { return true; }
    public function isValid($file) { return true; }
    public function receive($file)
    {
        $this->receives++;
        if ($this->receives === $this->failReceiveAt) return false;
        return copy($this->files[$file]['tmp_name'], $this->destination . '/' . $this->files[$file]['name']);
    }
}
class AttachmentTestController extends Contacts_AttachmentController
{
    public static ?AttachmentTestUpload $upload = null;
    public function init()
    {
        parent::init();
        $this->view = new Zend_View();
    }
    protected function getUploadAdapter() { return self::$upload; }
    protected function sendAttachmentFile($stream): void
    {
        if ($this->getRequest()->getMethod() !== 'HEAD') $this->getResponse()->setBody(stream_get_contents($stream));
        fclose($stream);
    }
}
class AttachmentPartialForm
{
    public function getElement($name) { return false; }
    public function renderElement($name) { return ''; }
}
class AttachmentPartialView extends Zend_View
{
    public function translate($value) { return $value; }
    public function baseUrl($url = null) { return (string)$url; }
    public function HumanFileSize($size) { return $size . ' B'; }
    public function Messages() { return ''; }
}

$adapter = new AttachmentTestAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Controller_Action_HelperBroker::addHelper(new AttachmentTestLayout());
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Controller_Front::getInstance()->setControllerDirectory(['contacts' => $root . '/application/modules/contacts/controllers']);

function attachmentFile(array $overrides = []): array
{
    $row = array_replace(['id' => 600, 'documentid' => 10, 'module' => 'sales', 'controller' => 'quote', 'clientid' => 7, 'filename' => 'quote.pdf', 'deleted' => 0], $overrides);
    $row['location'] = DEEC_Emailattachment::getDirectory($row['module'], $row['controller'], $row['documentid'], $row['clientid']);
    if (!is_dir($row['location'])) mkdir($row['location'], 0775, true);
    $path = $row['location'] . '/' . $row['filename'];
    if (!is_file($path)) file_put_contents($path, "%PDF-1.4\nAttachment security fixture\n%%EOF\n");
    return $row + ['filetype' => 'application/pdf', 'filesize' => filesize($path), 'ordering' => 0];
}

function setupAttachments(bool $shared = false): void
{
    global $adapter;
    setupQuoteEmail($shared);
    $adapter->rows['permission'][0]['contacts'] = '{"contact":["view","add","edit","delete"]}';
    $adapter->rows['permission'][0]['sales'] = '{"quote":["view","add","edit","delete"],"invoice":["view","add","delete"]}';
    $adapter->rows['invoice'] = $adapter->rows['quote'];
    $adapter->rows['emailmessage'][0]['attachment'] = 'quote.pdf';
    $adapter->rows['emailattachment'] = [
        attachmentFile(),
        attachmentFile(['id' => 601, 'documentid' => 11, 'clientid' => 8, 'filename' => 'foreign.pdf']),
        attachmentFile(['id' => 602, 'deleted' => 1, 'filename' => 'deleted.pdf']),
        attachmentFile(['id' => 603, 'documentid' => 13, 'filename' => 'deleted-parent.pdf']),
        attachmentFile(['id' => 604, 'module' => 'contacts', 'controller' => 'contact', 'documentid' => 100, 'clientid' => $shared ? 70 : 7, 'filename' => 'contact.pdf']),
        attachmentFile(['id' => 605, 'controller' => 'invoice', 'filename' => 'invoice.pdf']),
    ];
    $adapter->writes = [];
    AttachmentTestController::$upload = new AttachmentTestUpload();
}

function attachmentAction(string $action, array $params = [], string $method = 'GET', ?array $body = null, ?string $uri = null, array $headers = [], bool $validCsrf = true): array
{
    $_SERVER['REQUEST_METHOD'] = $method;
    $_POST = [];
    $_GET = [];
    $request = new AttachmentTestRequest();
    $request->setModuleName('contacts')->setControllerName('attachment')->setActionName($action)->setParams($params);
    $request->headers = array_change_key_case($headers, CASE_LOWER);
    if ($body !== null) $request->body = json_encode($body);
    if ($uri !== null) $request->setRequestUri($uri);
    $response = new Zend_Controller_Response_Http();
    Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
    if (Zend_Registry::isRegistered('User')) Zend_Auth::getInstance()->getStorage()->write((object)Zend_Registry::get('User'));
    else Zend_Auth::getInstance()->clearIdentity();
    if ($method === 'POST' && $validCsrf && Zend_Auth::getInstance()->hasIdentity()) $request->headers['x-dewawi-csrf'] = DEEC_Session::csrfToken();
    $plugin = (new Application_Plugin_Csrf())->setRequest($request)->setResponse($response);
    $plugin->preDispatch($request);
    if ($request->getControllerName() === 'error') return [$response->getHttpResponseCode(), $response->getBody(), null];
    $controller = new AttachmentTestController($request, $response);
    $controller->{$action . 'Action'}();
    return [$response->getHttpResponseCode(), $response->getBody(), $controller];
}

function uploadFixture(string $filename): array
{
    $path = tempnam(BASE_PATH, 'incoming-');
    file_put_contents($path, "%PDF-1.4\nUploaded attachment security fixture\n%%EOF\n");
    return ['name' => $filename, 'tmp_name' => $path, 'size' => filesize($path)];
}

$partialView = new AttachmentPartialView(['scriptPath' => $root . '/application/views/scripts']);
$partialView->assign([
    'emailForm' => new AttachmentPartialForm(),
    'attachments' => [['id' => 600, 'filename' => 'quote.pdf', 'filesize' => 100]],
    'module' => 'sales', 'controller' => 'quote', 'id' => 10, 'mode' => 'send',
]);
$composerHtml = $partialView->render('partials/email-messages.phtml');
check((bool)preg_match('/<input\b(?=[^>]*\bname="file\[\]")(?=[^>]*\bvalue="600")(?=[^>]*\bchecked\b)[^>]*>/', $composerHtml), 'Existing attachment is not selected by the shared email partial');
$partialView->mode = 'campaign';
check(!preg_match('/<input\b(?=[^>]*\bname="file\[\]")(?=[^>]*\bchecked\b)[^>]*>/', $partialView->render('partials/email-messages.phtml')), 'Campaign attachment selection changed');
$partialView->mode = 'send';
$partialView->attachments = [];
check(!str_contains($partialView->render('partials/email-messages.phtml'), 'name="file[]"'), 'Attachment-free email partial rendered a selection');

$uploadView = new AttachmentPartialView(['scriptPath' => $root . '/application/modules/contacts/views/scripts']);
$uploadView->assign([
    'form' => new AttachmentPartialForm(), 'uploadResult' => 'confirmed',
    'uploads' => [700 => ['filename' => 'uploaded.pdf', 'filesize' => 100, 'deletable' => true]],
]);
$uploadHtml = $uploadView->render('attachment/upload.phtml');
check((bool)preg_match('/<input\b(?=[^>]*\bname="file\[\]")(?=[^>]*\bvalue="700")(?=[^>]*\bchecked\b)[^>]*>/', $uploadHtml), 'New upload is not selected by the upload partial');
check(str_contains($uploadHtml, 'onclick="deleteAttachment('), 'Authorized upload lost its delete button');
$uploadView->uploads = [700 => ['filename' => 'uploaded.pdf', 'filesize' => 100, 'deletable' => false]];
check(!str_contains($uploadView->render('attachment/upload.phtml'), 'onclick="deleteAttachment('), 'Upload without parent delete rights exposed deletion');

foreach ([false, true] as $shared) {
    setupAttachments($shared);
    $before = $adapter->rows;
    foreach (['quote', 'invoice'] as $document) {
        check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => $document, 'id' => 10])[0] === 200, 'Authorized attachment GET rejected by CSRF routing');
        foreach ([[], ['X-DEWAWI-CSRF' => 'invalid']] as $headers) {
            check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => $document, 'id' => 10], 'POST', null, null, $headers, false)[0] === 403, 'Upload without valid CSRF reached controller');
        }
        check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => $document, 'id' => 11])[0] === 404, 'Cross-tenant upload form accepted');
    }
    check($adapter->rows === $before && $adapter->writes === [] && AttachmentTestController::$upload->receives === 0, 'GET or rejected POST mutated attachment storage');
    $db = new Contacts_Model_DbTable_Emailattachment();
    $client = Zend_Registry::get('Client');
    check($db->getEmailattachment(600)['documentid'] === 10, 'Allowed attachment missing');
    check(array_column($db->getEmailattachments(10, 'sales', 'quote'), 'id') === [600], 'Document attachment list mixed tenants');
    check($db->getEmailattachment(601) === null && $db->getEmailattachment(602) === null && $db->getEmailattachment(603) === null, 'Foreign, deleted or orphaned attachment visible');
    check(attachmentAction('download', ['id' => 600])[1] === file_get_contents(DEEC_Emailattachment::getPath($adapter->rows['emailattachment'][0])), 'Allowed download failed');
    check(attachmentAction('download', ['id' => 604])[0] === 200, 'Shared contact attachment unavailable');
    check(attachmentAction('download', ['id' => 605])[0] === 200, 'Invoice attachment unavailable');
    check(attachmentAction('download', ['messageid' => 400, 'filename' => 'quote.pdf'])[0] === 200, 'Existing email attachment download failed');
    check(attachmentAction('download', ['messageid' => 401, 'filename' => 'quote.pdf'])[0] === 404, 'Foreign email attachment download allowed');
    check(attachmentAction('download', ['messageid' => 400, 'filename' => 'unlisted.pdf'])[0] === 404, 'Unlisted message filename allowed');
    foreach ([601, 602, 603, 999, -1, [], '600 OR 1=1', '600x'] as $id) {
        [$status, $body] = attachmentAction('download', ['id' => $id]);
        check($status === 404 && $body === '', 'Invalid attachment download exposed content');
    }
    $row = $adapter->rows['emailattachment'][0];
    $relative = 'sales/quote/' . (new DEEC_Directory())->getUrl('10', '7') . '/quote.pdf';
    check(attachmentAction('download', ['attachmentPath' => $relative], 'GET', null, '/files/attachments/' . $relative)[0] === 200, 'Legacy attachment link failed');
    check(attachmentAction('download', ['attachmentPath' => $relative], 'GET', null, '/files/attachments/sales/quote/8/0/8/1/1/11/foreign.pdf')[0] === 404, 'Legacy path exposed a foreign document');
    check(attachmentAction('download', ['attachmentPath' => $relative], 'GET', null, '/files/attachments/sales/quote/7/0/7/1/0/10/../quote.pdf')[0] === 404, 'Traversal path accepted');
    $adapter->rows['permission'][0]['sales'] = '{"quote":["add","delete"]}';
    check(attachmentAction('download', ['id' => 600])[0] === 404, 'Download without read permission accepted');
    check(attachmentAction('delete', [], 'POST', ['id' => [600]])[0] === 404 && is_file(DEEC_Emailattachment::getPath($row)), 'Delete without read permission accepted');
    $adapter->rows['permission'][0]['sales'] = '{"quote":["view"]}';
    check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 10])[0] === 404, 'Upload GET without add permission accepted');
    check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 10], 'POST')[0] === 404, 'Upload without add permission accepted');
    check(AttachmentTestController::$upload->receives === 0 && $adapter->writes === [], 'Denied upload performed storage');
    check(attachmentAction('delete', [], 'POST', ['id' => [600]])[0] === 404 && $adapter->writes === [], 'Delete without delete permission accepted');
    check(Zend_Registry::get('Client') === $client, 'Attachment access changed the global client');

    setupAttachments($shared);
    $uploadName = 'uploaded-' . ($shared ? 'shared' : 'own') . '.pdf';
    AttachmentTestController::$upload->files = ['file' => uploadFixture($uploadName)];
    $target = DEEC_Emailattachment::getDirectory('sales', 'quote', 10, 7) . '/' . $uploadName;
    check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 10], 'POST')[0] === 200 && is_file($target), 'Allowed upload failed');
    $uploaded = end($adapter->rows['emailattachment']);
    check($uploaded['clientid'] === 7 && $uploaded['documentid'] === 10, 'Document upload used the shared contact tenant or visible quote number');
    check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 10], 'POST')[0] === 409, 'Upload overwrote an existing file');
    [$status, $body] = attachmentAction('delete', [], 'POST', ['id' => [$uploaded['id'], $uploaded['id']]]);
    check($status === 200 && !is_file($target), 'Allowed deletion failed');
    check(json_decode($body, true) === ['ok' => true, 'deletedIds' => [(int)$uploaded['id']]], 'Deletion did not explicitly confirm unique deleted IDs');
    check(attachmentAction('delete', [], 'POST', ['id' => [$uploaded['id']]])[0] === 404, 'Repeated deletion accepted');

    setupAttachments($shared);
    $contactUpload = 'contact-upload-' . ($shared ? 'shared' : 'own') . '.pdf';
    AttachmentTestController::$upload->files = ['file' => uploadFixture($contactUpload)];
    check(attachmentAction('upload', ['cmodule' => 'contacts', 'ccontroller' => 'contact', 'id' => 100], 'POST')[0] === 200, 'Contact upload failed');
    check(end($adapter->rows['emailattachment'])['clientid'] === ($shared ? 70 : 7), 'Contact upload lost sharing');
    $adapter->writes = [];
    foreach ([['id' => 11], ['id' => 1001], ['id' => '10x'], ['id' => []], ['cmodule' => '../sales'], ['cmodule' => []], ['ccontroller' => 'other'], ['ccontroller' => []]] as $override) {
        check(attachmentAction('upload', array_replace(['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 10], $override), 'POST')[0] === 404, 'Invalid or foreign upload context accepted');
    }
    check($adapter->writes === [], 'Denied contexts caused database writes');
    foreach ([601, 602, 603, '600x', [], -1] as $id) {
        check(attachmentAction('delete', [], 'POST', ['id' => [$id]])[0] === (is_int($id) && $id > 0 ? 404 : 400), 'Foreign or malformed deletion accepted');
    }
    check(attachmentAction('delete', [], 'POST', ['id' => [600, 601]])[0] === 404 && $adapter->writes === [], 'Mixed deletion batch partially deleted an allowed file');

    setupAttachments($shared);
    if ($shared) {
        $legacy = attachmentFile(['id' => 606, 'clientid' => 70, 'filename' => 'legacy-shared.pdf']);
        $adapter->rows['emailattachment'][] = $legacy;
        $foreignShared = attachmentFile(['id' => 611, 'clientid' => 70, 'documentid' => 11, 'filename' => 'foreign-shared.pdf']);
        $adapter->rows['emailattachment'][] = $foreignShared;
        $adapter->rows['emailmessage'][1]['attachment'] = 'foreign-shared.pdf';
        check(attachmentAction('download', ['id' => 606])[0] === 200, 'Legacy shared document attachment unavailable');
        check(count((new Contacts_Model_DbTable_Emailattachment())->getEmailattachments(10, 'sales', 'quote')) === 2, 'Legacy shared attachment missing from list');
        check(attachmentAction('download', ['id' => 611])[0] === 404, 'Shared storage exposed a sibling sales document');
        check(attachmentAction('download', ['messageid' => 401, 'filename' => 'foreign-shared.pdf'])[0] === 404, 'Shared email exposed a sibling document attachment');
        check(attachmentAction('delete', [], 'POST', ['id' => [611]])[0] === 404 && $adapter->writes === [], 'Shared storage allowed deleting a sibling attachment');
        check(is_file(DEEC_Emailattachment::getPath($foreignShared)), 'Denied deletion removed the shared foreign fixture');
    }
    foreach (['../escape.pdf', 'nested/name.pdf', 'back\\slash.pdf', '.htaccess', "bad\r\n.pdf", 'comma,name.pdf', 'script.php', 'wrong.png'] as $filename) {
        AttachmentTestController::$upload->files = ['file' => uploadFixture($filename)];
        check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 10], 'POST')[0] === 400, 'Invalid filename, extension or MIME accepted');
    }
    $empty = uploadFixture('empty.pdf');
    file_put_contents($empty['tmp_name'], '');
    AttachmentTestController::$upload->files = ['file' => $empty];
    check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 10], 'POST')[0] === 400, 'Empty upload accepted');
    $large = uploadFixture('large.pdf');
    $stream = fopen($large['tmp_name'], 'ab');
    ftruncate($stream, 10240001);
    fclose($stream);
    AttachmentTestController::$upload->files = ['file' => $large];
    check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 10], 'POST')[0] === 400, 'Oversized upload accepted');
    check($adapter->writes === [], 'Invalid uploads persisted metadata');

    $row = $adapter->rows['emailattachment'][0];
    foreach ([['location' => BASE_PATH], ['filename' => '../escape.pdf'], ['location' => $row['location'] . '/../10']] as $override) {
        $adapter->rows['emailattachment'][0] = array_replace($row, $override);
        check(attachmentAction('download', ['id' => 600])[0] === 404, 'Manipulated metadata path downloaded');
        check(attachmentAction('delete', [], 'POST', ['id' => [600]])[0] === 404 && $adapter->writes === [], 'Manipulated metadata path deleted');
    }
    $adapter->rows['emailattachment'][0] = $row;
    $path = DEEC_Emailattachment::getPath($row);
    unlink($path);
    check(attachmentAction('download', ['id' => 600])[0] === 404, 'Missing file downloaded');
    $outside = BASE_PATH . '/outside.pdf';
    file_put_contents($outside, 'Do not delete this fixture');
    symlink($outside, $path);
    check(attachmentAction('download', ['id' => 600])[0] === 404, 'Symlink downloaded');
    check(attachmentAction('delete', [], 'POST', ['id' => [600]])[0] === 404 && is_file($outside), 'Symlink target deleted');
    unlink($path);
    file_put_contents($path, "%PDF-1.4\nRestored fixture\n%%EOF\n");

    // Existing attachment selection must be authorized before any message is written or sent.
    $adapter->writes = [];
    DEEC_Email::$sent = [];
    check(sendQuoteEmail(['files' => [600]]), 'Allowed PDF attachment send failed');
	$sentCopy = DEEC_Email::$sent[0]['attachments'][0];
	check($sentCopy['name'] === 'quote.pdf' && $sentCopy['path'] !== $path && file_get_contents($sentCopy['path']) === file_get_contents($path), 'Mail helper did not use a byte-identical protected send copy');
	$copyRow = end($adapter->rows['emailmessageattachment']);
	check($copyRow['sha256'] === hash_file('sha256', $path) && $copyRow['emailattachmentid'] === 600, 'Send copy metadata lost source or SHA-256');
	check(attachmentAction('download', ['messageattachmentid' => $copyRow['id']])[0] === 200, 'Protected send copy is unavailable in history');
    check((end($adapter->rows['emailmessage'])['attachments'] ?? []) === ['quote.pdf'], 'Mail log lost the selected filename');
	$firstCopyPath = $sentCopy['path'];
	check(sendQuoteEmail(['files' => [600]]), 'Repeated attachment send failed');
	$secondCopyPath = DEEC_Email::$sent[0]['attachments'][0]['path'];
	check($secondCopyPath !== $firstCopyPath && is_file($firstCopyPath) && is_file($secondCopyPath), 'Repeated send overwrote a prior message copy');
	DEEC_Email::$result = ['sent' => false, 'error' => 'Fixture attachment SMTP rejection'];
	check(!sendQuoteEmail(['files' => [600]]), 'Rejected attachment send was reported as accepted');
	$failedMessage = end($adapter->rows['emailmessage']);
	$failedCopy = end($adapter->rows['emailmessageattachment']);
	check($failedMessage['messagesent'] === null && $failedMessage['deliverystatus'] === 'failed' && $failedMessage['response'] === 'Fixture attachment SMTP rejection'
		&& is_file(BASE_PATH . '/' . $failedCopy['path']), 'Failed send lost status or immutable attempted-send evidence');
	DEEC_Email::$result = ['sent' => true, 'error' => ''];
    foreach ([601, 602, 603, 604, 605, 999, '600x', []] as $id) {
        try {
            sendQuoteEmail(['files' => [$id]]);
            throw new RuntimeException('Unauthorized attachment accepted');
        } catch (RuntimeException $e) {
            check($e->getMessage() === 'Email attachment is not available', 'Unexpected attachment send failure');
            check($adapter->writes === [] && DEEC_Email::$sent === [], 'Denied attachment reached the mail transport or log');
        }
    }
    $adapter->rows['emailattachment'][0]['location'] = BASE_PATH;
    try {
        sendQuoteEmail(['files' => [600]]);
        throw new RuntimeException('Manipulated attachment sent');
    } catch (InvalidArgumentException $e) {
        check($adapter->writes === [] && DEEC_Email::$sent === [], 'Manipulated file reached the mail transport');
    }
}

// Generated document attachments retain their module and selected owner under contact sharing.
foreach (['sales' => 'quote', 'purchases' => 'purchaseorder', 'processes' => 'process'] as $module => $controller) {
    setupAttachments(true);
    $adapter->rows['permission'][0][$module] = json_encode([$controller => ['view', 'add', 'delete']]);
    $document = $adapter->rows['quote'][0];
    $document['id'] = 30;
    $document['filename'] = $module . '-original.pdf';
    $adapter->rows[$controller][] = $document;
    $sourceDir = BASE_PATH . '/files/contacts/' . (new DEEC_Directory())->getUrl('500', '7');
    if (!is_dir($sourceDir)) mkdir($sourceDir, 0775, true);
    $source = $sourceDir . '/' . $document['filename'];
    $original = "%PDF-1.4\nStored original document fixture\n%%EOF\n";
    file_put_contents($source, $original);
    $class = ucfirst($module) . '_Service_AttachmentService';
    $service = new $class();
    $result = $service->sync($document, $adapter->rows['contact'][0], $controller);
    if (DEEC_Permission::isDocument($module, $controller)) {
		check(count($result['attachments']) === 1 && $result['attachments'][0]['available'] === false, 'Missing canonical original was not reported: ' . $module);
		$archive = (new DEEC_DocumentArchive(BASE_PATH))->path(7, $module, $controller, 30, 'pdf');
        check(!is_file($archive), 'Historical synchronization created a canonical file: ' . $module);
        if (!is_dir(dirname($archive))) mkdir(dirname($archive), 0775, true);
        file_put_contents($archive, $original);
        (new Contacts_Model_DbTable_Emailattachment())->registerDocumentOriginal($document, $module, $controller);
        $result = $service->sync($document, $adapter->rows['contact'][0], $controller);
		check(count($result['attachments']) === 1 && str_starts_with((string)$result['attachments'][0]['id'], 'archive:'), 'Canonical original was not offered: ' . $module);
		$stored = (new Application_Model_DbTable_Documentarchive())->getForDocument(30, $module, $controller);
		check($stored && file_get_contents((new Application_Model_DbTable_Documentarchive())->getPath($stored)) === $original, 'Stored original bytes changed');
		check(count($service->sync($document, [], $controller)['attachments']) === 1, 'Repeated synchronization duplicated metadata');
		file_put_contents($archive, "%PDF-1.4\nChanged archived document\n%%EOF\n");
		$invalid = $service->sync($document, [], $controller);
		check(count($invalid['attachments']) === 1 && $invalid['attachments'][0]['available'] === false, 'Divergent original was not reported');
		file_put_contents($archive, $original);
		continue;
    }
    check(count($result['attachments']) === 1, 'Stored PDF was not registered: ' . $module);
    $attachment = $result['attachments'][0];
    check($attachment['clientid'] === 7 && $attachment['documentid'] === 30 && $attachment['module'] === $module, 'Stored PDF used an incorrect context');
    check(file_get_contents(DEEC_Emailattachment::getPath($attachment)) === $original, 'Stored PDF bytes changed');
    check(count($service->sync($document, [], $controller)['attachments']) === 1, 'Repeated synchronization duplicated metadata');
    check(attachmentAction('download', ['id' => $attachment['id']])[0] === 200, 'Stored PDF unavailable for download');
    $attachmentPath = DEEC_Emailattachment::getPath($attachment);
    file_put_contents($attachmentPath, "%PDF-1.4\nChanged archived document\n%%EOF\n");
    try {
        $service->sync($document, [], $controller);
        throw new LogicException('Divergent original attachment was accepted');
    } catch (RuntimeException $expected) {
        check(in_array($expected->getMessage(), ['Original PDF locations differ', 'Attachment differs from original PDF'], true), 'Unexpected divergent attachment error');
    }
    file_put_contents($attachmentPath, $original);
    $deleteStatus = attachmentAction('delete', [], 'POST', ['id' => [$attachment['id']]])[0];
	check($deleteStatus === 200 && !is_file($attachmentPath), 'Ordinary process attachment could not be deleted');
    check(file_get_contents($source) === $original, 'Attachment operation modified the original document');
}

// Document attachment synchronization also recognizes the pre-refactoring contact.id location.
setupAttachments(true);
$adapter->rows['permission'][0]['sales'] = '{"quote":["view","add","delete"]}';
$legacyDocument = array_replace($adapter->rows['quote'][0], ['id' => 31, 'filename' => 'legacy-original.pdf']);
$adapter->rows['quote'][] = $legacyDocument;
$legacyDirectory = BASE_PATH . '/files/contacts/' . (new DEEC_Directory())->getUrl('100', '7');
if (!is_dir($legacyDirectory)) mkdir($legacyDirectory, 0775, true);
$legacySource = $legacyDirectory . '/legacy-original.pdf';
$legacyBytes = "%PDF-1.4\nLegacy contact record original\n%%EOF\n";
file_put_contents($legacySource, $legacyBytes);
$legacyResult = (new Sales_Service_AttachmentService())->sync($legacyDocument, $adapter->rows['contact'][0], 'quote');
check($legacyResult['contactUrl'] === '7/0/7/1/0/100' && count($legacyResult['attachments']) === 1 && $legacyResult['attachments'][0]['available'] === false, 'Legacy contact record path was not classified as a recovery candidate');
$legacyArchive = (new DEEC_DocumentArchive(BASE_PATH))->path(7, 'sales', 'quote', 31, 'pdf');
check(!is_file($legacyArchive) && file_get_contents($legacySource) === $legacyBytes, 'Legacy synchronization copied or changed original bytes');

// Historical attachment copies bearing the issued document filename remain immutable recovery candidates.
setupAttachments();
$adapter->rows['quote'][0]['filename'] = 'quote.pdf';
$issuedAttachment = $adapter->rows['emailattachment'][0];
$issuedAttachmentPath = DEEC_Emailattachment::getPath($issuedAttachment);
check(attachmentAction('delete', [], 'POST', ['id' => [$issuedAttachment['id']]])[0] === 404 && is_file($issuedAttachmentPath), 'Historical issued-document attachment could be deleted');

// A user upload may not pre-empt the immutable attachment name of an issued document.
setupAttachments();
$adapter->rows['quote'][0]['filename'] = 'protected-original.pdf';
AttachmentTestController::$upload->files = ['file' => uploadFixture('protected-original.pdf')];
$protectedPath = DEEC_Emailattachment::getDirectory('sales', 'quote', 10, 7) . '/protected-original.pdf';
check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 10], 'POST')[0] === 400, 'Upload replaced or pre-empted an original attachment');
check(!is_file($protectedPath) && count($adapter->rows['emailattachment']) === 6, 'Rejected original-name upload left file or metadata');

setupAttachments();
$special = attachmentFile(['id' => 609, 'filename' => 'offer + #ä.pdf']);
$adapter->rows['emailattachment'][] = $special;
$relative = 'sales/quote/' . (new DEEC_Directory())->getUrl('10', '7') . '/' . rawurlencode($special['filename']);
check(attachmentAction('download', ['attachmentPath' => $relative], 'GET', null, '/files/attachments/' . $relative)[0] === 200, 'Encoded legacy filename unavailable');
[$status, $body, $download] = attachmentAction('download', ['id' => 609], 'HEAD');
check($status === 200 && $body === '', 'HEAD download returned bytes');
$headers = array_column($download->getResponse()->getHeaders(), 'value', 'name');
check(($headers['X-Content-Type-Options'] ?? '') === 'nosniff' && ($headers['Cache-Control'] ?? '') === 'private, no-store', 'Download security headers missing');
check(str_contains($headers['Content-Disposition'], "filename*=UTF-8''" . rawurlencode($special['filename'])), 'Download filename was not safely encoded');
check(attachmentAction('download', ['id' => 609], 'POST')[0] === 405, 'Download accepted a write request');

setupAttachments();
$row = $adapter->rows['emailattachment'][0];
$path = DEEC_Emailattachment::getPath($row);
$adapter->rows['emailattachment'][] = array_replace($row, ['id' => 607, 'location' => $row['location'] . '/']);
check(attachmentAction('delete', [], 'POST', ['id' => [600]])[0] === 200 && is_file($path), 'Deletion removed a file referenced by another active attachment');
check(attachmentAction('download', ['id' => 607])[0] === 200, 'Shared physical file became unavailable');
check(attachmentAction('delete', [], 'POST', ['id' => [607]])[0] === 200 && !is_file($path), 'Last reference did not release the file');

setupAttachments();
$adapter->rows['quote'][] = array_replace($adapter->rows['quote'][0], ['id' => 14]);
$targetDir = BASE_PATH . '/files/attachments/sales/quote/' . (new DEEC_Directory())->getUrl('14', '7');
if (!is_dir(dirname($targetDir))) mkdir(dirname($targetDir), 0775, true);
$outsideDir = BASE_PATH . '/outside-directory';
mkdir($outsideDir);
file_put_contents($outsideDir . '/target.pdf', 'Preserve this fixture');
symlink($outsideDir, $targetDir);
$adapter->rows['emailattachment'][] = array_replace($adapter->rows['emailattachment'][0], ['id' => 608, 'documentid' => 14, 'filename' => 'target.pdf', 'location' => $targetDir]);
AttachmentTestController::$upload->files = ['file' => uploadFixture('new.pdf')];
check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 14], 'POST')[0] === 400, 'Symlink directory accepted an upload');
check(attachmentAction('download', ['id' => 608])[0] === 404, 'Symlink directory downloaded a file');
check(attachmentAction('delete', [], 'POST', ['id' => [608]])[0] === 404, 'Symlink directory deleted a file');
check(file_get_contents($outsideDir . '/target.pdf') === 'Preserve this fixture' && !is_file($outsideDir . '/new.pdf') && $adapter->writes === [], 'Symlink directory caused writes');
unlink($targetDir);

setupAttachments();
AttachmentTestController::$upload->files = ['a' => uploadFixture('duplicate.pdf'), 'b' => uploadFixture('duplicate.pdf')];
check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 10], 'POST')[0] === 409 && $adapter->writes === [], 'Duplicate upload filenames were partially stored');
$row = $adapter->rows['emailattachment'][0];
unlink(DEEC_Emailattachment::getPath($row));
try {
    sendQuoteEmail(['files' => [600]]);
    throw new RuntimeException('Missing attachment sent');
} catch (RuntimeException $e) {
    check($e->getMessage() === 'Attachment file is not available' && $adapter->writes === [] && DEEC_Email::$sent === [], 'Missing attachment reached the mail transport');
}

// Native iframe responses distinguish rejected, confirmed and partially persisted batches.
$uploadParams = ['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 10];
foreach ([
    [[], 'MESSAGES_UPLOAD_SELECT'],
    [['a' => array_replace(uploadFixture('none.pdf'), ['error' => UPLOAD_ERR_NO_FILE])], 'MESSAGES_UPLOAD_SELECT'],
    [['a' => array_replace(uploadFixture('limit.pdf'), ['error' => UPLOAD_ERR_INI_SIZE])], 'MESSAGES_UPLOAD_SIZE'],
    [['a' => array_replace(uploadFixture('limit2.pdf'), ['size' => 10240001])], 'MESSAGES_UPLOAD_SIZE'],
    [['a' => array_replace(uploadFixture('partial.pdf'), ['error' => UPLOAD_ERR_PARTIAL])], 'MESSAGES_UPLOAD_FAILED'],
    [['a' => uploadFixture('wrong.exe')], 'MESSAGES_UPLOAD_TYPE'],
    [['a' => uploadFixture('wrong.png')], 'MESSAGES_UPLOAD_TYPE'],
    [array_combine(range(1, 11), array_map(fn($n) => uploadFixture('count-' . $n . '.pdf'), range(1, 11))), 'MESSAGES_UPLOAD_LIMIT'],
] as [$files, $message]) {
    setupAttachments();
    AttachmentTestController::$upload->files = $files;
    [$status, , $controller] = attachmentAction('upload', $uploadParams, 'POST');
    check($status === 400 && $controller->view->uploadResult === 'error' && $controller->view->messages[0]['message'] === $message, 'Upload error lost its safe iframe response: ' . $message);
    check($controller->view->uploads === [] && $adapter->writes === [] && AttachmentTestController::$upload->receives === 0, 'Rejected batch wrote a file');
}
setupAttachments();
AttachmentTestController::$upload->files = ['a' => uploadFixture('confirmed-first.pdf'), 'b' => uploadFixture('failed-second.pdf')];
AttachmentTestController::$upload->failReceiveAt = 2;
[$status, , $controller] = attachmentAction('upload', $uploadParams, 'POST');
$confirmed = array_values($controller->view->uploads);
check($status === 400 && $controller->view->uploadResult === 'partial' && count($confirmed) === 1, 'Partial upload was reported as a complete failure or success');
check(is_file(DEEC_Emailattachment::getPath($confirmed[0])) && count($adapter->writes) === 1, 'Confirmed first upload was rolled back or duplicated');
check(!is_dir(AttachmentTestController::$upload->destination), 'Failed batch left staging files');
check(array_column($controller->view->messages, 'message') === ['MESSAGES_UPLOAD_FAILED', 'MESSAGES_UPLOAD_PARTIAL'], 'Partial upload lacks persistent error and warning');
AttachmentTestController::$upload = new AttachmentTestUpload();
AttachmentTestController::$upload->files = ['b' => uploadFixture('failed-second.pdf')];
[$status, , $controller] = attachmentAction('upload', $uploadParams, 'POST');
check($status === 200 && $controller->view->uploadResult === 'confirmed' && count($controller->view->uploads) === 1, 'Upload could not be retried with corrected remaining files');
check(!is_dir(AttachmentTestController::$upload->destination), 'Successful upload left staging files');
setupAttachments();
AttachmentTestController::$upload->files = array_combine(range(1, 10), array_map(fn($n) => uploadFixture('ten-' . $n . '.pdf'), range(1, 10)));
[$status, , $controller] = attachmentAction('upload', $uploadParams, 'POST');
check($status === 200 && $controller->view->uploadResult === 'confirmed' && count($controller->view->uploads) === 10, 'Ten valid files were not individually confirmed');
[$status, , $controller] = attachmentAction('upload', $uploadParams, 'POST');
check($status === 409 && $controller->view->uploadResult === 'error' && $controller->view->messages[0]['message'] === 'MESSAGES_UPLOAD_EXISTS', 'Duplicate filenames lack safe conflict feedback');
$adapter->rows['permission'][0]['sales'] = '{"quote":["view"]}';
[$status, , $controller] = attachmentAction('upload', $uploadParams, 'POST');
check($status === 404 && $controller->view->messages[0]['message'] === 'MESSAGES_UPLOAD_DENIED' && $controller->view->uploads === [], 'Denied upload exposed attachments or omitted its safe message');

setupAttachments();
$attachmentDb = new Contacts_Model_DbTable_Emailattachment();
$attachment = $attachmentDb->getEmailattachment(600, 'delete');
$collisionPath = DEEC_Emailattachment::getPath($attachment, false);
$originalBytes = file_get_contents($collisionPath);
$adapter->beforeDelete = static function () use ($collisionPath): void { file_put_contents($collisionPath, 'concurrent upload'); throw new RuntimeException('Injected file collision'); };
[$status, $result] = attachmentAction('delete', [], 'POST', ['id' => [600]]);
$result = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
check($status === 500 && !$result['ok'] && $adapter->rows['emailattachment'][0]['deleted'] === 0, 'File collision did not roll metadata back');
$stagedFiles = glob(dirname($collisionPath) . '/.deleting-*');
check(file_get_contents($collisionPath) === 'concurrent upload' && count($stagedFiles) === 1 && file_get_contents($stagedFiles[0]) === $originalBytes, 'Compensation overwrote a concurrent payload or lost the original');

setupAttachments(true);
Zend_Registry::getInstance()->offsetUnset('User');
check(attachmentAction('download', ['id' => 600])[0] === 404, 'Guest downloaded an attachment');
check(attachmentAction('upload', ['cmodule' => 'sales', 'ccontroller' => 'quote', 'id' => 10], 'POST')[0] === 404, 'Guest uploaded an attachment');
check(attachmentAction('delete', [], 'POST', ['id' => [600]])[0] === 404 && $adapter->writes === [], 'Guest deleted an attachment');

echo 'PASS: ' . ($checks - $attachmentChecksStart) . " attachment upload, download, deletion, path and mail-selection checks\n";
ob_end_flush();
