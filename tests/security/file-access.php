<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

ob_start();
require __DIR__ . '/attachments.php';
ob_end_clean();
require_once $root . '/application/controllers/MediaController.php';
require_once $root . '/application/modules/contacts/controllers/DownloadController.php';
require_once $root . '/application/controllers/helpers/Directory.php';
require_once $root . '/application/modules/shops/views/helpers/SiteImage.php';
Zend_Session::setOptions(['save_path' => BASE_PATH, 'use_cookies' => false, 'cache_limiter' => '']);
Zend_Session::start();
ini_set('error_log', BASE_PATH . '/file-access-test.log');
Zend_Controller_Front::getInstance()->addControllerDirectory($root . '/application/controllers', 'default');
$checks = 0;

class StoredFileAdapter extends AttachmentTestAdapter
{
    public bool $denyReads = false;
    public array $tables = [];

    public function query($sql, $bind = [])
    {
        if ($this->denyReads) throw new RuntimeException('Media publication must not query the database');
        if (!$sql instanceof Zend_Db_Table_Select || $bind) throw new RuntimeException('Unexpected database access');
        $sql->assemble();
        $from = $sql->getPart(Zend_Db_Select::FROM);
        $table = reset($from)['tableName'];
        $this->tables[] = $table;
        $rows = array_values(array_filter($this->rows[$table] ?? [], static function ($row) use ($sql): bool {
            foreach ($sql->getPart(Zend_Db_Select::WHERE) as $where) {
                if (preg_match("/SUBSTRING_INDEX\(downloads, '\\|', -1\) = '(.*)'/", $where, $match)) {
                    if (substr(strrchr('|' . ($row['downloads'] ?? ''), '|'), 1) !== $match[1]) return false;
                } elseif (!emailWhereMatches($where, $row)) return false;
            }
            return true;
        }));
        if ($limit = $sql->getPart(Zend_Db_Select::LIMIT_COUNT)) $rows = array_slice($rows, 0, $limit);
        return new class($rows) {
            public function __construct(private array $rows) {}
            public function fetchAll($mode) { return $this->rows; }
        };
    }
}
class StoredFileMediaController extends MediaController
{
    public function init() { $this->_user = Zend_Registry::get('User'); }
    public function allowed(string $folder, string $path, string $action = 'view'): bool { return $this->isManagerPath(BASE_PATH . '/files/', $folder, $path, $action); }
    public function folder(string $module, string $controller, int $id, string $type): ?string { return $this->getMediaContext($module, $controller, $id, $type)['folder'] ?? null; }
}
class StoredDownloadController extends Contacts_DownloadController
{
    public function init() { $this->_flashMessenger = new QuoteEmailTestFlashMessenger(); }
    protected function getUploadAdapter() { return AttachmentTestController::$upload; }
    public function receiveFixture(string $directory): ?array { return $this->receiveFile($directory); }
}
class ContactFilesPartialView extends AttachmentPartialView
{
    public function url($options = [], $name = null, $reset = false, $encode = true) { return '/' . implode('/', array_filter([
        $options['module'] ?? '', $options['controller'] ?? '', $options['action'] ?? '', isset($options['id']) ? 'id/' . $options['id'] : '',
    ])); }
}
$adapter = new StoredFileAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
Zend_Db_Table::setDefaultAdapter($adapter);

function storedFixture(string $relative, string $contents = 'Private stored file fixture'): string
{
    $path = BASE_PATH . '/' . $relative;
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0775, true);
    file_put_contents($path, $contents);
    return $path;
}
function storedImageFixture(string $relative, int $width, int $height): string
{
    $path = BASE_PATH . '/' . $relative;
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0775, true);
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, imagecolorallocate($image, 20, 80, 140));
    imagepng($image, $path);
    imagedestroy($image);
    return $path;
}
function storedHeader($controller, string $name): ?string
{
    foreach ($controller->getResponse()->getHeaders() as $header) if (strcasecmp($header['name'], $name) === 0) return $header['value'];
    return null;
}
function storedResponse(string $relative, string $method = 'GET', string $base = '', array $headers = []): array
{
    return attachmentAction('file', [], $method, null, $base . '/' . $relative, $headers);
}
function setupStoredFiles(bool $shared = false): void
{
    global $adapter;
    setupAttachments($shared);
    $adapter->rows['quote'][0] += ['filename' => 'quote.pdf'];
    $adapter->rows['quote'][0]['contactid'] = 100;
    $adapter->rows['invoice'][0]['filename'] = 'invoice.pdf';
    $adapter->rows['invoice'][0]['contactid'] = 100;
    $adapter->rows['permission'][0]['items'] = '{"item":["view","edit"]}';
    $adapter->rows['item'] = [['id' => 501, 'clientid' => 7, 'shopid' => 1, 'deleted' => 0, 'downloads' => 'de|legacy.pdf'], ['id' => 502, 'clientid' => 8, 'shopid' => 2, 'deleted' => 0, 'downloads' => 'de|foreign.pdf']];
    $adapter->rows['itemlist'] = [['id' => 503, 'clientid' => 7, 'deleted' => 0, 'image' => 'internal.png']];
    $adapter->rows['download'] = [['id' => 700, 'contactid' => 100, 'clientid' => $shared ? 70 : 7, 'filename' => 'customer.pdf', 'deleted' => 0]];
    $adapter->rows['category'] = [['id' => 800, 'shopid' => 1, 'clientid' => 7, 'deleted' => 0, 'activated' => 1], ['id' => 801, 'shopid' => 1, 'clientid' => 7, 'deleted' => 0, 'activated' => 0]];
    $adapter->rows['slide'] = [['id' => 900, 'shopid' => 1, 'clientid' => 7, 'deleted' => 0, 'activated' => 1]];
    $adapter->rows['media'] = [
        ['id' => 1, 'parentid' => 501, 'module' => 'items', 'controller' => 'item', 'clientid' => 7, 'deleted' => 0, 'type' => 'image', 'url' => 'product.png'],
        ['id' => 2, 'parentid' => 800, 'module' => 'shops', 'controller' => 'category', 'clientid' => 7, 'deleted' => 0, 'type' => 'image', 'url' => 'category.png'],
        ['id' => 3, 'parentid' => 900, 'module' => 'shops', 'controller' => 'slide', 'clientid' => 7, 'deleted' => 0, 'type' => 'image', 'url' => 'slide.png'],
        ['id' => 4, 'parentid' => 800, 'module' => 'shops', 'controller' => 'category', 'clientid' => 7, 'deleted' => 0, 'type' => 'download', 'url' => 'data.pdf'],
        ['id' => 5, 'parentid' => 801, 'module' => 'shops', 'controller' => 'category', 'clientid' => 7, 'deleted' => 0, 'type' => 'image', 'url' => 'unpublished.png'],
        ['id' => 6, 'parentid' => 502, 'module' => 'items', 'controller' => 'item', 'clientid' => 8, 'deleted' => 0, 'type' => 'image', 'url' => 'foreign.png'],
    ];
    Zend_Registry::getInstance()->offsetUnset('SiteContext');
}

foreach ([false, true] as $shared) {
    setupStoredFiles($shared);
    $owner = $shared ? 70 : 7;
    $contact = 'files/contacts/' . (new DEEC_Directory())->getUrl(100, $owner) . '/';
    $paths = [$contact . 'notes.txt', 'files/contacts/7/0/7/1/0/100/quote.pdf', 'files/contacts/7/0/7/1/0/100/invoice.pdf', 'cache/document/sales/quote/7/10/quote.pdf', 'cache/item/7/501/preview.pdf', 'cache/itemlist/7/503/preview.pdf', 'files/items/7/0/7/5/0/501/specification.pdf', 'files/downloads/' . (new DEEC_Directory())->getShortUrl($owner) . '/customer.pdf'];
    foreach ($paths as $relative) {
        storedFixture($relative);
        [$status, $body, $controller] = storedResponse($relative);
        check($status === 200 && $body === 'Private stored file fixture', 'Authorized file failed: ' . $relative);
        check(storedHeader($controller, 'Cache-Control') === 'private, no-store' && storedHeader($controller, 'X-Content-Type-Options') === 'nosniff', 'Private file headers missing');
        check(storedHeader($controller, 'ETag') === null && storedHeader($controller, 'Last-Modified') === null, 'Private file exposes public cache validators');
        check(storedHeader($controller, 'Content-Type') === 'application/octet-stream' && str_starts_with(storedHeader($controller, 'Content-Disposition'), 'attachment;'), 'Unknown MIME rendered inline');
        check(storedResponse($relative, 'HEAD')[1] === '', 'HEAD exposed a body');
        check(storedResponse($relative, 'POST')[0] === 405, 'Unsafe file method accepted');
    }
    foreach (['files/contacts/8/0/8/1/0/102/foreign.pdf', 'files/contacts/contacts.pdf', 'files/contacts/100/notes.txt', 'files/uploads/unmapped.pdf', 'files/import/data.csv', 'cache/item/501.pdf', 'cache/document/sales/quote/quote.pdf', 'cache/document/sales/quote/8/10/quote.pdf', 'files/images/unmapped.png'] as $relative) {
        storedFixture($relative);
        check(storedResponse($relative)[0] === 404, 'Foreign or unmapped file accepted: ' . $relative);
    }
	$directArchive = 'files/documents/7/0/7/sales/quote/0/10.pdf';
	storedFixture($directArchive, "%PDF-1.4\nPrivate original\n%%EOF\n");
	check(storedResponse($directArchive)[0] === 404, 'Authenticated generic file route exposed the document archive');
    $db = new Contacts_Model_DbTable_Emailattachment();
    $adapter->rows['permission'][0]['sales'] = '{"quote":["view"]}';
    check(storedResponse('files/contacts/7/0/7/1/0/100/invoice.pdf')[0] === 404, 'Contact view permission exposed an invoice');
    storedFixture('files/contacts/7/0/7/1/0/100/copy/invoice.pdf');
    check(storedResponse('files/contacts/7/0/7/1/0/100/copy/invoice.pdf')[0] === 404, 'Copied document bypassed its original permission');
    $media = new StoredFileMediaController(new Zend_Controller_Request_Http(), new Zend_Controller_Response_Http());
    check(!$media->allowed('contacts/7/0/7/1/0/100', 'contacts/7/0/7/1/0/100/invoice.pdf'), 'Manager bypassed invoice permissions');
    check($media->allowed('contacts/7/0/7/1/0/100', 'contacts/7/0/7/1/0/100/quote.pdf'), 'Manager denied authorized document read');
    check(!$media->allowed('contacts/7/0/7/1/0/100', 'contacts/7/0/7/1/0/100/quote.pdf', 'edit'), 'Manager bypassed document write permission');
    $adapter->rows['permission'][0]['sales'] = '{"quote":["view","edit"]}';
    check(!$media->allowed('contacts/7/0/7/1/0/100', 'contacts/7/0/7/1/0/100/quote.pdf', 'edit'), 'Manager edit permission allowed replacing an issued original');
    unlink(BASE_PATH . '/files/contacts/7/0/7/1/0/100/quote.pdf');
    check(!$media->allowed('contacts/7/0/7/1/0/100', 'contacts/7/0/7/1/0/100/quote.pdf', 'edit'), 'Manager upload could pre-empt a missing issued original');
    storedFixture('files/contacts/7/0/7/1/0/100/quote.pdf');
    $adapter->rows['permission'][0]['sales'] = '{"quote":["view"]}';
    check(storedResponse('files/contacts/7/0/7/1/0/100/quote.pdf')[0] === 200, 'Quote permission lost');
    $adapter->rows['invoice'][0]['deleted'] = 1;
    check(storedResponse('files/contacts/7/0/7/1/0/100/invoice.pdf')[0] === 404, 'Deleted invoice released as an ordinary contact file');
    $adapter->rows['invoice'][0]['filename'] = 'quote.pdf';
    check(storedResponse('files/contacts/7/0/7/1/0/100/quote.pdf')[0] === 404, 'Ambiguous document filename released');
    $adapter->rows['permission'][0]['contacts'] = '{}';
    check(storedResponse($contact . 'notes.txt')[0] === 404, 'Missing contact permission accepted');
    Zend_Registry::getInstance()->offsetUnset('User');
    Zend_Registry::getInstance()->offsetUnset('Client');
    foreach ($paths as $relative) check(storedResponse($relative)[0] === 404, 'Anonymous file exposed: ' . $relative);
}

// Production regression: contact.id and the customer number stored in documents use different directories.
setupStoredFiles();
Zend_Registry::set('User', ['id' => 42, 'clientid' => 100]);
Zend_Registry::set('Client', ['id' => 100, 'parentid' => 0, 'modules' => ['contacts' => 100, 'sales' => 100, 'purchases' => 100]]);
$adapter->rows['permission'] = [[
    'id' => 1, 'userid' => 42, 'clientid' => 100, 'deleted' => 0,
    'contacts' => '{"contact":["view","edit"]}',
    'sales' => '{"quote":["view"],"salesorder":["view"],"invoice":["view"],"deliveryorder":["view"],"creditnote":["view"],"reminder":["view"]}',
    'purchases' => '{"quoterequest":["view"],"purchaseorder":["view"]}',
]];
$adapter->rows['contact'] = [['id' => 90770, 'contactid' => 67202, 'clientid' => 100, 'deleted' => 0]];
$documentTypes = [
    'quote' => 'sales', 'salesorder' => 'sales', 'deliveryorder' => 'sales', 'creditnote' => 'sales',
    'reminder' => 'sales', 'quoterequest' => 'purchases', 'purchaseorder' => 'purchases',
];
$adapter->rows['invoice'] = [];
$adapter->rows['emailattachment'] = [];
$adapter->rows['documentarchive'] = [];
$productionDocuments = [];
foreach ([990153, 990279, 990468] as $index => $number) {
    $id = 900 + $index;
    $filename = 'invoice-' . $number . '.pdf';
    $row = ['id' => $id, 'invoiceid' => $number, 'invoicedate' => '2026-0' . (4 + $index) . '-15', 'clientid' => 100, 'contactid' => 67202,
        'filename' => $filename, 'state' => 105, 'completed' => 1, 'cancelled' => 0, 'deleted' => 0];
    $adapter->rows['invoice'][] = $row;
    $productionDocuments[$number] = $row;
}
$nextId = 910;
foreach ($documentTypes as $controller => $module) {
    $row = ['id' => $nextId, $controller . 'id' => 200000 + $nextId, $controller . 'date' => '2026-08-01', 'clientid' => 100,
        'contactid' => 67202, 'filename' => $controller . '-' . $nextId . '.pdf', 'state' => 105, 'completed' => 1, 'cancelled' => 0, 'deleted' => 0];
    $adapter->rows[$controller] = [$row];
    $nextId++;
}
$adapter->rows['invoice'][] = ['id' => 920, 'invoiceid' => 112500, 'invoicedate' => '2026-09-01', 'clientid' => 100, 'contactid' => 67202,
    'filename' => 'invoice-112500.pdf', 'state' => 105, 'completed' => 1, 'cancelled' => 0, 'deleted' => 0];
$pdf = "%PDF-1.4\nContact document location fixture\n%%EOF\n";
$legacyFolder = 'files/contacts/' . (new DEEC_Directory())->getUrl(90770, 100) . '/';
$currentFolder = 'files/contacts/' . (new DEEC_Directory())->getUrl(67202, 100) . '/';
storedFixture($legacyFolder . 'invoice-990153.pdf', $pdf);
storedFixture($currentFolder . 'invoice-990279.pdf', $pdf);
storedFixture($currentFolder . 'invoice-990468.pdf', $pdf);
storedFixture($legacyFolder . 'manual-note.txt', 'Manual contact file');
foreach (array_merge($productionDocuments, array_merge(...array_map(static fn(string $controller): array => $adapter->rows[$controller], array_keys($documentTypes)))) as $row) {
    $controller = isset($row['invoiceid']) ? 'invoice' : array_values(array_filter(array_keys($documentTypes), static fn(string $candidate): bool => isset($row[$candidate . 'id'])))[0];
    $module = $controller === 'quoterequest' || $controller === 'purchaseorder' ? 'purchases' : 'sales';
    if (!isset($productionDocuments[$row[$controller . 'id'] ?? 0])) storedFixture($currentFolder . $row['filename'], $pdf);
    $attachment = attachmentFile([
        'id' => 1000 + (int)$row['id'], 'documentid' => (int)$row['id'], 'module' => $module, 'controller' => $controller,
        'clientid' => 100, 'filename' => $row['filename'],
    ]);
    file_put_contents(DEEC_Emailattachment::getPath($attachment), $pdf);
    $attachment['filesize'] = strlen($pdf);
    $adapter->rows['emailattachment'][] = $attachment;
	$archive = new DEEC_DocumentArchive(BASE_PATH);
	$relative = $archive->relativePath(100, $module, $controller, (int)$row['id'], 'pdf');
	storedFixture($relative, $pdf);
	$adapter->rows['documentarchive'][] = [
		'id' => 2000 + (int)$row['id'], 'documentid' => (int)$row['id'], 'filename' => $row['filename'], 'format' => 'pdf', 'path' => $relative,
		'filesize' => strlen($pdf), 'sha256' => hash('sha256', $pdf), 'module' => $module, 'controller' => $controller,
		'version' => 1, 'correctionarchiveid' => null, 'clientid' => 100, 'archived' => '2026-11-03 12:00:00', 'archivedby' => 42,
	];
}

$writesBeforeDocumentFiles = $adapter->writes;
$documentFiles = (new Contacts_Model_DbTable_Emailattachment())->getContactDocumentFiles(90770);
$byNumber = array_column($documentFiles, null, 'number');
// A page of them (the files tab loads them so) holds the same documents in the same order, with the same total.
$documentPage = (new Contacts_Model_DbTable_Emailattachment())->getContactDocumentPage(90770, 2, 2);
check($documentPage['files'] === array_slice($documentFiles, 2, 2) && $documentPage['total'] === count($documentFiles) && $documentPage['page'] === 2,
    'A page of the issued documents differs from the whole list');
$hiddenDocumentFiles = (new Contacts_Model_DbTable_Emailattachment())->getContactDocumentFilenames(90770);
check(in_array('invoice-990153.pdf', $hiddenDocumentFiles, true) && in_array('purchaseorder-916.pdf', $hiddenDocumentFiles, true),
    'Issued documents were not separated from manual FileManager files');
check($adapter->writes === $writesBeforeDocumentFiles, 'Contact document file discovery wrote database data');
check($byNumber['990153']['source'] === 'archive' && $byNumber['990153']['status'] === 'available' && $byNumber['990153']['attachmentId'] === 0, 'Canonical archive did not take precedence over the legacy original');
check($byNumber['990279']['source'] === 'archive' && $byNumber['990468']['source'] === 'archive', 'Canonical archives did not take precedence over customer-number originals');
check($byNumber['112500']['status'] === 'copy_available' && $byNumber['112500']['relative'] === '' && $byNumber['112500']['attachmentId'] === 0, 'Missing original did not expose its protected copy route');

class RecoveryDownloadTestController extends DEEC_Controller_DocumentAction
{
	public function init() { $this->_user = Zend_Registry::get('User'); }
	public function archived(array $row): array { return $this->generatePdf($row, ['output' => 'download'], false); }
}
$missingNameIndex = array_search(990153, array_column($adapter->rows['invoice'], 'invoiceid'));
$savedFilename = $adapter->rows['invoice'][$missingNameIndex]['filename'];
$adapter->rows['invoice'][$missingNameIndex]['filename'] = '';
$missingNameRow = $adapter->rows['invoice'][$missingNameIndex];
$archived = (new Application_Model_DbTable_Documentarchive())->getForDocument((int)$missingNameRow['id'], 'sales', 'invoice');
check($archived['filename'] === $savedFilename, 'Registered original was hidden by a missing document filename');
$request = new Zend_Controller_Request_Http();
$request->setModuleName('sales')->setControllerName('invoice');
Zend_Controller_Front::getInstance()->addControllerDirectory($root . '/application/modules/sales/controllers', 'sales');
$download = (new RecoveryDownloadTestController($request, new Zend_Controller_Response_Http()))->archived($missingNameRow);
check($download['filename'] === $savedFilename && $download['output'] === 'download' && hash_file('sha256', $download['path']) === $archived['sha256'], 'Normal download did not serve the immutable registered bytes');
$missingNameFiles = array_column((new Contacts_Model_DbTable_Emailattachment())->getContactDocumentFiles(90770), null, 'number');
check($missingNameFiles['990153']['filename'] === $savedFilename && $missingNameFiles['990153']['status'] === 'available', 'Contact files lost the registered filename');
$composer = (new Contacts_Model_DbTable_Emailattachment())->syncDocument($missingNameRow, 'sales', 'invoice');
check($composer['attachments'][0]['filename'] === $savedFilename && str_starts_with($composer['attachments'][0]['id'], 'archive:'), 'Mail composer lost the registered original');
check(count(array_filter($composer['attachments'], static fn(array $attachment): bool => $attachment['filename'] === $savedFilename)) === 1, 'Mail composer offered duplicate active originals');
$adapter->rows['invoice'][$missingNameIndex]['filename'] = $savedFilename;
check($adapter->writes === $writesBeforeDocumentFiles, 'Recovery download or composer changed document data');

foreach ($documentTypes as $controller => $module) {
    check(count(array_filter($documentFiles, static fn(array $file): bool => $file['controller'] === $controller && $file['status'] === 'available')) === 1,
        'Document file mapping missing for ' . $module . '/' . $controller);
}
require_once $root . '/application/modules/contacts/views/helpers/Files.php';
$filesView = new ContactFilesPartialView(['scriptPath' => $root . '/application/modules/contacts/views/scripts']);
$filesView->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
// The tab loads the issued documents with their statuses (contact/documentfiles renders this partial, a page at a time).
$listHtml = $filesView->partial('contact/document-files.phtml', ['documentFiles' => $documentFiles]);
check(str_contains($listHtml, 'invoice-990153.pdf') && str_contains($listHtml, 'CONTACTS_DOCUMENT_FILE_COPY_AVAILABLE'), 'Contact files tab lost document statuses');
$filesHelper = new Zend_View_Helper_Files();
$filesHelper->setView($filesView);
$filesHtml = $filesHelper->Files();
check(!str_contains($filesHtml, '/library/FileManager/dialog.php'), 'Contact files tab offered the manual FileManager without its folder');
// The frame of the older files shows only for the folder FileManager() set for this contact, and only where that folder
// holds a file the manager lists: the issued originals in it are listed by the tab itself.
$filesView->dirwritable = true;
$filesHtml = $filesHelper->Files();
check(!str_contains($filesHtml, '/library/FileManager/dialog.php'), 'Contact files tab offered the manual FileManager of another folder');
[$filesView->module, $filesView->controller, $filesView->id] = ['contacts', 'contact', 90770];
$filesView->FileManager();
check(str_contains($filesView->getHelper('FileManager')->older(), '/library/FileManager/dialog.php'), 'Contact files tab lost the manual FileManager of its older files');
// Only the record FileManager() set the folder for: another contact or another page of the same id gets no frame.
foreach ([['contacts', 'contact', 90771], ['contacts', 'contactperson', 90770]] as [$module, $controller, $id]) {
    [$filesView->module, $filesView->controller, $filesView->id] = [$module, $controller, $id];
    check($filesView->getHelper('FileManager')->older() === '', "Contact files tab offered the manual FileManager of contact 90770 on $module/$controller $id");
}
[$filesView->module, $filesView->controller, $filesView->id] = ['contacts', 'contact', 90770];
rename(BASE_PATH . '/' . $legacyFolder . 'manual-note.txt', BASE_PATH . '/manual-note.txt');
try { $older = $filesView->getHelper('FileManager')->older(); }
finally { rename(BASE_PATH . '/manual-note.txt', BASE_PATH . '/' . $legacyFolder . 'manual-note.txt'); }
check($older === '', 'Contact files tab offered the manual FileManager for its issued originals only');
check(storedResponse($legacyFolder . 'invoice-990153.pdf')[0] === 200, 'Authorized legacy original is unavailable');
check(storedResponse($currentFolder . 'invoice-990279.pdf')[0] === 200, 'Authorized current original is unavailable');
$media = new StoredFileMediaController(new Zend_Controller_Request_Http(), new Zend_Controller_Response_Http());
check(!$media->allowed(substr($legacyFolder, strlen('files/')), substr($legacyFolder . 'invoice-990153.pdf', strlen('files/')), 'edit'), 'Legacy original remained writable');
$adapter->rows['permission'][0]['sales'] = '{"quote":["view"],"salesorder":["view"],"deliveryorder":["view"],"creditnote":["view"],"reminder":["view"]}';
check(storedResponse($legacyFolder . 'invoice-990153.pdf')[0] === 404, 'Contact permission exposed a legacy invoice without invoice permission');
check(storedResponse($currentFolder . 'invoice-990279.pdf')[0] === 404, 'Contact permission exposed a current invoice without invoice permission');
check(storedResponse($legacyFolder . 'manual-note.txt')[0] === 200, 'Manual contact file was hidden with document permission');
check(in_array('invoice-990153.pdf', (new Contacts_Model_DbTable_Emailattachment())->getContactDocumentFilenames(90770), true),
    'FileManager exposed an issued filename when its document permission was missing');
// The issued documents of the files tab follow the document permission and the tenant of the contact, also in their total.
$withoutInvoices = (new Contacts_Model_DbTable_Emailattachment())->getContactDocumentPage(90770, 1, 100);
check(!in_array('invoice', array_column($withoutInvoices['files'], 'controller'), true)
    && $withoutInvoices['total'] === count(array_filter($documentFiles, static fn(array $file): bool => $file['controller'] !== 'invoice')), 'Issued documents listed or counted invoices without invoice permission');
[$savedSales, $savedPurchases] = [$adapter->rows['permission'][0]['sales'], $adapter->rows['permission'][0]['purchases']];
[$adapter->rows['permission'][0]['sales'], $adapter->rows['permission'][0]['purchases']] = ['{}', '{}'];
check((new Contacts_Model_DbTable_Emailattachment())->getContactDocumentPage(90770) === ['files' => [], 'total' => 0, 'page' => 1, 'pages' => 1], 'Issued documents shown without any document permission');
[$adapter->rows['permission'][0]['sales'], $adapter->rows['permission'][0]['purchases']] = [$savedSales, $savedPurchases];
$adapter->rows['contact'][0]['clientid'] = 101;
check((new Contacts_Model_DbTable_Emailattachment())->getContactDocumentPage(90770) === ['files' => [], 'total' => 0, 'page' => 1, 'pages' => 1], 'Issued documents of a contact of another tenant');
$adapter->rows['contact'][0]['clientid'] = 100;
$foreignLegacy = str_replace('/1/0/100/', '/1/0/101/', $legacyFolder) . 'invoice-990153.pdf';
storedFixture($foreignLegacy, $pdf);
check(storedResponse($foreignLegacy)[0] === 404, 'Legacy original crossed tenants');

// Parent-child contact sharing still authorizes through the document tenant and its document permission.
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
Zend_Registry::set('Client', ['id' => 70, 'parentid' => 70, 'modules' => ['contacts' => 70, 'sales' => 7, 'purchases' => 7]]);
$adapter->rows['permission'] = [['id' => 1, 'userid' => 42, 'clientid' => 7, 'deleted' => 0, 'contacts' => '{}', 'sales' => '{"invoice":["view"]}']];
$adapter->rows['contact'] = [['id' => 90770, 'contactid' => 67202, 'clientid' => 70, 'deleted' => 0]];
$adapter->rows['invoice'] = [array_replace($productionDocuments[990153], ['clientid' => 7])];
foreach (array_keys($documentTypes) as $controller) $adapter->rows[$controller] = [];
$sharedLegacy = 'files/contacts/' . (new DEEC_Directory())->getUrl(90770, 7) . '/invoice-990153.pdf';
storedFixture($sharedLegacy, $pdf);
check(storedResponse($sharedLegacy)[0] === 200, 'Parent-child document permission lost the legacy original');
$adapter->rows['permission'][0]['sales'] = '{}';
check(storedResponse($sharedLegacy)[0] === 404, 'Parent-child contact sharing bypassed the document permission');

setupStoredFiles();
$user = Zend_Registry::get('User');
Zend_Registry::set('User', $user + ['admin' => 1]);
$media = new StoredFileMediaController(new Zend_Controller_Request_Http(), new Zend_Controller_Response_Http());
check($media->folder('shops', 'category', 800, 'image') === 'category' && $media->folder('shops', 'category', 800, 'download') === 'downloads', 'Authorized media context lost');
check($media->folder('shops', 'category', 999, 'image') === null && $media->folder('shops', 'invoice', 800, 'image') === null, 'Unknown media parent accepted');
Zend_Registry::set('User', $user);
$media = new StoredFileMediaController(new Zend_Controller_Request_Http(), new Zend_Controller_Response_Http());
check($media->folder('shops', 'category', 800, 'image') === null && $media->folder('items', 'item', 501, 'image') === 'images', 'Media permission check failed');
check($media->folder('items', 'item', 502, 'image') === null, 'Cross-tenant media parent accepted');

$adapter->rows['permission'][0]['sales'] = '{"quote":["view"]}';
storedFixture('files/contacts/7/0/7/1/0/100/copy/invoice.pdf');
$managerSession = new Zend_Session_Namespace('FileManager');
$managerSession->context = ['userid' => 42, 'clientid' => 7, 'ownerid' => 7, 'module' => 'contacts', 'controller' => 'contact', 'action' => 'edit', 'id' => 100];
$managerSession->subfolder = 'contacts/7/0/7/1/0/100';
$managerSession->writable = true;
$managerSession->csrf_token = str_repeat('a', 64);
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
Zend_Auth::getInstance()->getStorage()->write((object)['id' => 42]);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['path' => 'contacts/7/0/7/1/0/100/copy', 'csrf_token' => str_repeat('a', 64)];
$_GET = ['action' => 'delete_folder'];
$request = (new Zend_Controller_Request_Http())->setModuleName('default')->setControllerName('media')->setActionName('manager')->setParams(['managerName' => 'FileManager', 'managerScript' => 'execute']);
$response = new Zend_Controller_Response_Http();
(new StoredFileMediaController($request, $response))->managerAction();
check($response->getHttpResponseCode() === 403 && is_file(BASE_PATH . '/files/contacts/7/0/7/1/0/100/copy/invoice.pdf'), 'Recursive manager operation bypassed document permission');
$managerSession->context = array_replace($managerSession->context, ['module' => 'users', 'controller' => 'user', 'id' => 42]);
$managerSession->subfolder = 'uploads/7/0/7/users/42';
storedFixture('files/uploads/7/0/7/users/42/own.txt');
storedFixture('files/uploads/7/0/7/users/43/other.txt');
check(storedResponse('files/uploads/7/0/7/users/42/own.txt')[0] === 200, 'Prepared own user upload inaccessible');
check(storedResponse('files/uploads/7/0/7/users/43/other.txt')[0] === 404, 'Sibling user upload exposed');
$managerSession->subfolder = 'uploads/7/0/7';
check(storedResponse('files/uploads/7/0/7/users/43/other.txt')[0] === 404, 'Legacy common upload folder granted a user blanket access');

$scope = 'files/contacts/7/0/7/1/0/100/';
storedFixture($scope . 'safe.pdf', "%PDF-1.4\nfixture\n");
symlink(BASE_PATH . '/' . $scope . 'safe.pdf', BASE_PATH . '/' . $scope . 'linked.pdf');
symlink(BASE_PATH . '/' . $scope, BASE_PATH . '/files/contacts/alias');
foreach ([$scope . 'linked.pdf', 'files/contacts/alias/safe.pdf', $scope . '../100/safe.pdf', $scope . '%2e%2e/100/safe.pdf', $scope . '%252e%252e/safe.pdf', $scope . 'safe.pdf%00', $scope . 'safe.pdf/extra', $scope . '\\safe.pdf'] as $relative) {
    check(storedResponse($relative)[0] === 404, 'Traversal or symlink accepted: ' . $relative);
}
[$status, $body, $controller] = storedResponse($scope . 'safe.pdf');
check($status === 200 && storedHeader($controller, 'Content-Type') === 'application/pdf' && str_starts_with(storedHeader($controller, 'Content-Disposition'), 'inline;') && str_starts_with(storedHeader($controller, 'Content-Security-Policy'), 'sandbox;'), 'Protected PDF preview failed');

$upload = storedFixture('incoming-pdf', "%PDF-1.4\nfixture\n");
check(DEEC_Directory::validStoredUpload('document.pdf', $upload), 'Valid manager document refused');
foreach (['.htaccess', '.user.ini', 'evil.php', 'evil.php.png', 'evil.phtml.pdf', 'evil.phar', 'evil.exe', '../evil.pdf', "bad\n.pdf", 'file.pdf.'] as $name) check(!DEEC_Directory::validStoredUpload($name, $upload), 'Unsafe upload name accepted: ' . $name);
check(!DEEC_Directory::validStoredUpload('fake.png', $upload), 'Spoofed image type accepted');
$script = storedFixture('incoming-script', '<?php echo "secret";');
check(!DEEC_Directory::validStoredUpload('innocent.txt', $script), 'Script content accepted');
$large = fopen(BASE_PATH . '/incoming-large', 'w');
ftruncate($large, 10240001);
fclose($large);
check(!DEEC_Directory::validStoredUpload('large.pdf', BASE_PATH . '/incoming-large'), 'Oversized manager upload accepted');

setupStoredFiles();
$download = new StoredDownloadController(new Zend_Controller_Request_Http(), new Zend_Controller_Response_Http());
$fixture = uploadFixture('catalogue.pdf');
AttachmentTestController::$upload->files = ['file_0_' => $fixture];
check($download->receiveFixture(BASE_PATH . '/files/downloads/7/0/7')['name'] === 'catalogue.pdf', 'Valid download catalogue upload failed');
$original = file_get_contents(BASE_PATH . '/files/downloads/7/0/7/catalogue.pdf');
check($download->receiveFixture(BASE_PATH . '/files/downloads/7/0/7') === null && file_get_contents(BASE_PATH . '/files/downloads/7/0/7/catalogue.pdf') === $original, 'Catalogue upload overwrote an existing file');
foreach (['evil.php', '../outside.pdf', 'fake.png'] as $name) {
    AttachmentTestController::$upload->files = ['file_0_' => array_replace($fixture, ['name' => $name])];
    $received = AttachmentTestController::$upload->receives;
    check($download->receiveFixture(BASE_PATH . '/files/downloads/7/0/7') === null && AttachmentTestController::$upload->receives === $received, 'Invalid catalogue upload reached storage');
}
$model = new Contacts_Model_DbTable_Download();
check($model->getDownload(700)['clientid'] === 7, 'Tenant-scoped download metadata unavailable');
$adapter->rows['download'][0]['clientid'] = 8;
check($model->getDownload(700) === false, 'Foreign download metadata readable');
$snapshot = $adapter->rows['download'];
$model->updateDownload(700, ['title' => 'tampered']);
check($adapter->rows['download'] === $snapshot, 'Foreign download metadata written');
check(str_contains(file_get_contents(BASE_PATH . '/file-access-test.log'), 'Invalid download file') && str_contains(file_get_contents(BASE_PATH . '/file-access-test.log'), 'Stack trace:'), 'Download upload failure lost its internal technical log');

storedFixture('files/images/internal.png');
check(storedResponse('files/images/internal.png')[0] === 200, 'Metadata-mapped internal preview unavailable');
// Tag and template images are found for administrators after the item images, in their own tenant only; the lookup
// queries no table the schema lacks (the stock booking table inventory was renamed to ledger in 1.1.3).
preg_match_all('/^CREATE TABLE IF NOT EXISTS `([a-z0-9_]+)`/m', file_get_contents($root . '/install/config/structure.sql'), $schema);
$imageUser = Zend_Registry::get('User');
$adapter->rows['template'] = [['id' => 1, 'clientid' => 7, 'deleted' => 0, 'logo' => 'template-logo.png'], ['id' => 2, 'clientid' => 8, 'deleted' => 0, 'logo' => 'foreign-logo.png']];
storedFixture('files/images/template-logo.png');
storedFixture('files/images/foreign-logo.png');
check(storedResponse('files/images/template-logo.png')[0] === 404, 'Template logo readable without administration');
Zend_Registry::set('User', array_replace($imageUser, ['admin' => 1]));
$adapter->tables = [];
check(storedResponse('files/images/template-logo.png')[0] === 200, 'Template logo unavailable to an administrator with item rights');
check(array_diff($adapter->tables, $schema[1]) === [], 'Stored image lookup queried a table the schema does not have: ' . implode(', ', array_diff($adapter->tables, $schema[1])));
check(storedResponse('files/images/foreign-logo.png')[0] === 404, 'Template logo of another tenant readable');
Zend_Registry::set('User', $imageUser);
$helper = new Application_Controller_Action_Helper_Directory();
check($helper->getUrl(100) === '7/0/7/1/0/100', 'Directory helper changed valid paths');
foreach (['../outside', '10/../../outside', -1, 'bad'] as $id) {
    try { $helper->getUrl($id); throw new LogicException('Invalid directory ID accepted'); }
    catch (InvalidArgumentException $exception) { $checks++; }
    try { (new DEEC_Directory())->getUrl($id, 7); throw new LogicException('Invalid DEEC directory ID accepted'); }
    catch (InvalidArgumentException $exception) { $checks++; }
}

// The tenant's media directory is public without metadata, a user or a client session.
setupStoredFiles();
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 1, 'clientid' => 7, 'logo' => 'logo.png']));
Zend_Registry::getInstance()->offsetUnset('User');
Zend_Registry::getInstance()->offsetUnset('Client');
$adapter->denyReads = true;
$public = ['images/product.png', 'category/category.png', 'category/unpublished.png', 'slide/slide.png', 'download/data.pdf', 'downloads/legacy.pdf', 'header/logo.png', 'header/kaeltemaschine.jpg', 'header/another.png', 'custom/nested/banner.png', 'root.txt', 'images/unmapped.png', 'downloads/unmapped.pdf'];
foreach ($public as $relative) {
    $contents = str_ends_with($relative, '.pdf') ? "%PDF-1.4\nPublic fixture\n" : base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXioAAAAASUVORK5CYII=');
    storedFixture('media/7/0/7/' . $relative, $contents);
    foreach (['media/' . $relative, 'media/7/0/7/' . $relative] as $url) {
        [$status, $body, $controller] = storedResponse($url);
        check($status === 200 && $body === $contents && storedHeader($controller, 'Cache-Control') === 'public, max-age=3600', 'Published media unavailable: ' . $url);
        $etag = storedHeader($controller, 'ETag');
        check($etag !== null && storedHeader($controller, 'Last-Modified') !== null && storedHeader($controller, 'Expires') !== null, 'Published media lacks cache validators: ' . $url);
        [$conditionalStatus, $conditionalBody] = storedResponse($url, 'GET', '', ['If-None-Match' => $etag]);
        check($conditionalStatus === 304 && $conditionalBody === '', 'Published media conditional request failed: ' . $url);
        check(storedHeader($controller, 'X-Content-Type-Options') === 'nosniff' && str_starts_with(storedHeader($controller, 'Content-Security-Policy'), 'sandbox;'), 'Public file protection headers missing');
        check(storedResponse($url, 'HEAD')[1] === '' && storedResponse($url, 'POST')[0] === 405, 'Public file method handling failed');
    }
}
check(storedResponse('media/downloads/data.pdf')[0] === 200, 'Legacy plural category URL did not resolve to its stored download folder');
check(storedResponse('files/images/internal.png')[0] === 404, 'Internal preview became public');
foreach (['media/8/0/8/images/foreign.png', 'media/0/7/7/header/logo.png', 'media/07/0/7/header/logo.png', 'media/images/global.png', 'files/images/logo.png', 'cache/internal.txt', 'cache/thumbs/files/private.png'] as $relative) {
    storedFixture($relative);
    check(storedResponse($relative)[0] === 404, 'Foreign or private file exposed: ' . $relative);
}
foreach (['media/header/missing.png', 'media/', 'media/header/', 'media/header/../root.txt', 'media/header/%2e%2e/root.txt', 'media/header/%252e%252e/root.txt', 'media/header//logo.png', 'media/header/logo.png%00', 'media/header/..\\root.txt'] as $relative) check(storedResponse($relative)[0] === 404, 'Invalid media path accepted: ' . $relative);
foreach (['hidden/.secret', '.internal/file.txt', 'header/evil.php', 'header/evil.PHP.png', 'header/script.sh', 'header/script.py', 'header/config.inc', 'header/database.ini.bak', 'header/export.sql.gz', 'header/error.log.1'] as $relative) {
    storedFixture('media/7/0/7/' . $relative);
    check(storedResponse('media/' . $relative)[0] === 404, 'Unsafe media name accepted: ' . $relative);
}
foreach (['php.txt' => '<?php echo "secret";', 'shell.txt' => "#!/bin/sh\necho secret\n", 'active.html' => '<!DOCTYPE html><html><script>alert(1)</script></html>'] as $name => $contents) {
    storedFixture('media/7/0/7/header/' . $name, $contents);
    check(storedResponse('media/header/' . $name)[0] === 404, 'Unsafe media content exposed: ' . $name);
}
storedFixture('media/7/0/7/custom/empty.txt', '');
check(storedResponse('media/custom/empty.txt')[0] === 200, 'Empty regular media file unavailable');
storedFixture('media/7/0/7/custom/large.txt', str_repeat('a', 10240001));
check(storedResponse('media/custom/large.txt')[0] === 200, 'Upload size limit incorrectly applied to stored media');
storedFixture('media/7/0/7/custom/active.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
[$status, $body, $controller] = storedResponse('media/custom/active.svg');
check($status === 200 && storedHeader($controller, 'Content-Type') === 'image/svg+xml' && str_starts_with(storedHeader($controller, 'Content-Security-Policy'), 'sandbox;'), 'SVG media lost its sandbox');
symlink(BASE_PATH . '/media/7/0/7/header/logo.png', BASE_PATH . '/media/7/0/7/header/linked.png');
symlink(BASE_PATH . '/media/8/0/8/images', BASE_PATH . '/media/7/0/7/foreign');
symlink(BASE_PATH . '/files', BASE_PATH . '/media/7/0/7/business');
foreach (['header/linked.png', 'foreign/foreign.png', 'business/images/internal.png'] as $relative) check(storedResponse('media/' . $relative)[0] === 404, 'Media symlink accepted: ' . $relative);
storedFixture('cache/thumbs/media/7/0/7/images/product.png');
check(storedResponse('cache/thumbs/media/7/0/7/images/product.png')[0] === 200, 'Public thumbnail unavailable');
check(storedResponse('cache/thumbs/media/images/product.png')[0] === 200, 'Flat public thumbnail unavailable');
storedFixture('cache/thumbs/media/7/0/7/custom/orphan.png');
check(storedResponse('cache/thumbs/media/custom/orphan.png')[0] === 404, 'Thumbnail without a source became public');
storedFixture('cache/thumbs/media/7/0/7/header/php.txt');
check(storedResponse('cache/thumbs/media/header/php.txt')[0] === 404, 'Thumbnail of unsafe source became public');
storedFixture('cache/thumbs/media/7/0/7/header/logo.png', '<?php echo "secret";');
check(storedResponse('cache/thumbs/media/header/logo.png')[0] === 404, 'Executable thumbnail became public');
symlink(BASE_PATH . '/media/7/0/7/header', BASE_PATH . '/cache/thumbs/media/7/0/7/linked');
storedFixture('media/7/0/7/linked/logo.png');
check(storedResponse('cache/thumbs/media/linked/logo.png')[0] === 404, 'Thumbnail directory symlink accepted');

storedImageFixture('media/7/0/7/images/responsive.png', 1200, 600);
storedImageFixture('media/7/0/7/images/300/responsive.png', 300, 150);
storedImageFixture('media/7/0/7/images/500/responsive.png', 500, 250);
storedImageFixture('media/7/0/7/images/800/responsive.png', 800, 800);
$originalHash = hash_file('sha256', BASE_PATH . '/media/7/0/7/images/responsive.png');
$imageView = new Zend_View();
$siteImage = new Zend_View_Helper_SiteImage();
$siteImage->setView($imageView);
$responsive = $siteImage->SiteImage('/media/images/responsive.png', 'Pump & "Safe"', ['class' => 'img-fluid', 'sizes' => '50vw']);
check(str_contains($responsive, 'src="/media/images/responsive.png"') && str_contains($responsive, 'width="1200"') && str_contains($responsive, 'height="600"'), 'Public image path or dimensions are missing or incorrect');
check(str_contains($responsive, '/media/images/300/responsive.png 300w') && str_contains($responsive, '/media/images/500/responsive.png 500w') && str_contains($responsive, '/media/images/responsive.png 1200w'), 'Existing responsive variants are missing');
check(!str_contains($responsive, '/800/responsive.png') && !str_contains($responsive, '/1000/responsive.png'), 'Missing or wrong-aspect variants were advertised');
check(str_contains($responsive, 'sizes="50vw"') && str_contains($responsive, 'loading="lazy"') && str_contains($responsive, 'decoding="async"'), 'Responsive sizes, lazy loading or asynchronous decoding are missing');
check(str_contains($responsive, 'alt="Pump &amp; &quot;Safe&quot;"') && str_contains($responsive, 'class="img-fluid"'), 'Image attributes are not safely escaped');
$critical = $siteImage->SiteImage('/media/images/responsive.png', '', ['loading' => false, 'fetchpriority' => 'high', 'sizes' => '100vw']);
check(str_contains($critical, 'alt=""') && str_contains($critical, 'fetchpriority="high"') && !str_contains($critical, 'loading=') && !str_contains($critical, 'decoding='), 'Critical or decorative image semantics are incorrect');
$imageView->setScriptPath($root . '/application/modules/shops/views/scripts');
$imageView->addHelperPath($root . '/application/modules/shops/views/helpers', 'Zend_View_Helper');
$primaryHero = $imageView->partial('page/blocks/hero.phtml', ['data' => ['image' => '/media/images/responsive.png'], 'priorityImage' => true]);
$laterHero = $imageView->partial('page/blocks/hero.phtml', ['data' => ['image' => '/media/images/responsive.png'], 'priorityImage' => false]);
check(str_contains($primaryHero, 'fetchpriority="high"') && !str_contains($primaryHero, 'loading=')
    && str_contains($laterHero, 'loading="lazy"') && !str_contains($laterHero, 'fetchpriority='), 'CMS hero priority is not limited to the initial media block');
check(hash_file('sha256', BASE_PATH . '/media/7/0/7/images/responsive.png') === $originalHash, 'Responsive rendering changed the original image');
check($siteImage->SiteImage('/media/images/missing.png', 'Missing') === '' && $siteImage->SiteImage('https://foreign.invalid/image.png', 'Foreign') === '' && $siteImage->SiteImage('/media/images/../header/logo.png', 'Traversal') === '', 'Invalid image source was rendered');

Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 2, 'clientid' => 8]));
check(storedResponse('media/7/0/7/images/product.png')[0] === 404, 'Wrong shop served a published image from another tenant');
check(storedResponse('cache/thumbs/media/7/0/7/images/product.png')[0] === 404, 'Wrong shop served a thumbnail from another tenant');
check($siteImage->SiteImage('/media/7/0/7/images/responsive.png', 'Foreign') === '', 'Responsive image helper crossed tenants');
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 120, 'clientid' => 100, 'logo' => 'renocold.png']));
foreach (['header/kaeltemaschine.jpg', 'category/kaltwassererzeuger.jpg', 'header/renocold.png', 'header/extra.png', 'other/nested/banner.png'] as $relative) {
    storedFixture('media/1/0/100/' . $relative);
    check(storedResponse('media/' . $relative)[0] === 200 && storedResponse('media/1/0/100/' . $relative)[0] === 200, 'Shop 120 media mapping failed: ' . $relative);
}
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 1, 'clientid' => 0]));
check(storedResponse('media/header/logo.png')[0] === 404, 'Invalid tenant media mapping accepted');
Zend_Registry::getInstance()->offsetUnset('SiteContext');
check(storedResponse('media/7/0/7/header/logo.png')[0] === 404, 'Media published without a site context');
$adapter->denyReads = false;

// The shop quote grant is bound to this session, site, tenant, object and exact file.
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 1, 'clientid' => 7]));
$session = new Zend_Session_Namespace('MultiStepForm');
$relative = $directArchive;
$session->downloadFile = ['siteid' => 1, 'clientid' => 7, 'quoteid' => 10, 'relative' => $relative];
check(storedResponse($relative)[0] === 200, 'Guest own inquiry quote unavailable');
check(storedResponse(str_replace('10.pdf', '11.pdf', $relative))[0] === 404, 'Inquiry grant exposed another document');
$session->downloadFile = array_replace($session->downloadFile, ['siteid' => 2]);
check(storedResponse($relative)[0] === 404, 'Inquiry grant crossed shops');
unset($session->downloadFile);
check(storedResponse($relative)[0] === 404, 'Guest quote remained accessible after grant removal');
check($adapter->writes === [], 'File reads wrote database data');

echo "PASS: $checks stored file, tenant, publication, manager, upload and header checks\n";
