#!/usr/bin/env python3
"""Exercise Apache rewrites and real file authorization using isolated files and in-memory data."""
import grp
import re
import base64
import os
from pathlib import Path
import pwd
import shutil
import signal
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request
import zipfile
import importlib.util
import hashlib
import sys

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
apache = shutil.which("apache2")
if not apache:
    raise SystemExit("Apache is required for this HTTP regression test")

front = r'''<?php
$root = ROOT_PATH;
ob_start(); ob_start();
if (str_contains($_SERVER['REQUEST_URI'] ?? '', 'large-fixture.zip')) ini_set('memory_limit', '24M');
define('BASE_PATH', __DIR__);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function ($class) use ($root): void {
    if ($file = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $file; return; }
    $parts = explode('_', $class);
    if (count($parts) >= 3) {
        $module = array_shift($parts);
        $base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
        $file = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
        if (is_file($file)) require_once $file;
    }
});
class HttpAttachmentAdapter extends Zend_Db_Adapter_Pdo_Mysql {
    public array $rows = [];
    private int $lastId = 1000;
    protected function _connect() {}
    protected function _quote($value) { return Zend_Db_Adapter_Abstract::_quote($value); }
    public function describeTable($tableName, $schemaName = null) {
        $metadata = [];
        foreach (array_keys(($this->rows[$tableName][0] ?? []) + array_fill_keys(['id', 'ordering', 'uploaded', 'uploadedby', 'filesize', 'filetype'], 0)) as $field) {
            $metadata[$field] = ['COLUMN_NAME' => $field, 'DATA_TYPE' => 'varchar', 'PRIMARY' => $field === 'id', 'PRIMARY_POSITION' => 1, 'IDENTITY' => $field === 'id'];
        }
        return $metadata;
    }
    public function insert($table, array $bind) {
        $bind['id'] = ++$this->lastId;
        $this->rows[$table][] = $bind + ['deleted' => 0];
        return 1;
    }
    public function lastInsertId($tableName = null, $primaryKey = null) { return $this->lastId; }
    public function query($sql, $bind = []) {
        // Table selects, and the website resolver's select of websites joined to their tenants (all fixture tenants are active).
        if (!$sql instanceof Zend_Db_Select || $bind) throw new RuntimeException('Unexpected database access');
        $sql->assemble();
        $from = $sql->getPart(Zend_Db_Select::FROM);
        $table = reset($from)['tableName'];
        $aliases = array_map(static fn(array $part): string => $part['tableName'], $from);
        if (array_diff(array_slice($aliases, 1), ['client'])) throw new RuntimeException('Unexpected fixture join');
        if (in_array($table, ['media', 'item'], true)) throw new RuntimeException('Media publication queried metadata');
        $rows = array_values(array_filter($this->rows[$table] ?? [], static function ($row) use ($sql, $table, $aliases): bool {
            foreach ($sql->getPart(Zend_Db_Select::WHERE) as $where) {
                $where = trim(preg_replace('/^AND /', '', $where), '() ');
                if (str_starts_with($where, 'SUBSTRING_INDEX(')) {
                    preg_match("/= '(.*)'/", $where, $match);
                    if (substr(strrchr('|' . ($row['downloads'] ?? ''), '|'), 1) !== $match[1]) return false;
                    continue;
                }
                if (!preg_match('/^(?:(\w+)\.)?(\w+) = (.*)$/', $where, $match)) throw new RuntimeException('Unexpected fixture predicate');
                $source = $match[1] === '' ? $table : ($aliases[$match[1]] ?? '');
                if ($source === 'client' && $match[2] === 'deleted') $value = '0';
                elseif ($source === $table) $value = (string)($row[$match[2]] ?? '');
                else throw new RuntimeException('Unexpected fixture predicate');
                if ($value !== trim($match[3], " '\"")) return false;
            }
            return true;
        }));
        if ($limit = $sql->getPart(Zend_Db_Select::LIMIT_COUNT)) $rows = array_slice($rows, 0, $limit);
        return new class($rows) {
            public function __construct(private array $rows) {}
            public function setFetchMode($mode) { return true; }
            public function fetchAll($mode = null) { return $this->rows; }
        };
    }
}
class HttpAttachmentLayout extends Zend_Controller_Action_Helper_Abstract {
    public function getName() { return 'Layout'; }
    public function setLayout($name) {}
    public function disableLayout() {}
}
$adapter = new HttpAttachmentAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
$adapter->rows = [
    'shop' => [
        ['id' => 1, 'clientid' => 7, 'activated' => 1, 'deleted' => 0, 'catalogenabled' => 1, 'url' => 'http://localhost'],
        ['id' => 120, 'clientid' => 100, 'activated' => 1, 'deleted' => 0, 'url' => 'https://www.renocold.com', 'logo' => 'renocold.png'],
        ['id' => 2, 'clientid' => 8, 'activated' => 1, 'deleted' => 0, 'url' => 'https://foreign.test'],
    ],
];
Zend_Session::setOptions(['save_path' => BASE_PATH . '/session', 'use_cookies' => false, 'cache_limiter' => '']);
if (isset($_SERVER['HTTP_X_ATTACHMENT_TEST_USER']) || isset($_COOKIE['attachment_fixture_user'])) {
    $mode = $_SERVER['HTTP_X_ATTACHMENT_TEST_USER'] ?? $_COOKIE['attachment_fixture_user'];
    Zend_Session::setId(hash('sha256', 'attachmentfixture'.$mode));
    if (isset($_SERVER['HTTP_X_ATTACHMENT_TEST_USER'])) setcookie('attachment_fixture_user', $mode, ['path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
    $clientId = in_array($mode, ['foreign', 'foreign_admin', 'shared_admin'], true) ? 8 : 7;
    $admin = in_array($mode, ['admin', 'admin_no_documents', 'foreign_admin', 'shared_admin'], true);
    Zend_Registry::set('User', ['id' => 42, 'clientid' => $clientId, 'admin' => $admin]);
    Zend_Auth::getInstance()->getStorage()->write((object)Zend_Registry::get('User'));
    Zend_Registry::set('Client', ['id' => $clientId, 'parentid' => $mode === 'shared_admin' ? 7 : 0]);
    $rights = $mode === 'allowed' ? ['quote' => ['view']] : ($mode === 'upload' ? ['quote' => ['view', 'add'], 'invoice' => ['view', 'add']] : []);
    $purchaseRights = [];
    if ($admin && $mode !== 'admin_no_documents') {
        $rights = array_fill_keys(['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'reminder'], ['view']);
        $purchaseRights = array_fill_keys(['quoterequest', 'purchaseorder'], ['view']);
    }
    $adapter->rows += [
        'permission' => [['id' => 1, 'userid' => 42, 'deleted' => 0, 'sales' => json_encode($rights), 'purchases' => json_encode($purchaseRights), 'contacts' => json_encode(['contact' => ['view']])]],
        'quote' => [['id' => 10, 'contactid' => 100, 'filename' => 'quote.pdf', 'clientid' => 7, 'deleted' => 0]],
        'invoice' => [['id' => 20, 'contactid' => 100, 'filename' => 'invoice.pdf', 'clientid' => 7, 'deleted' => 0]],
        'contact' => [['id' => 100, 'clientid' => 7, 'deleted' => 0]],
        'emailattachment' => [['id' => 600, 'documentid' => 10, 'clientid' => 7, 'module' => 'sales', 'controller' => 'quote', 'filename' => 'fixture.pdf', 'location' => BASE_PATH . '/files/attachments/sales/quote/7/0/7/1/0/10', 'deleted' => 0, 'ordering' => 0]],
    ];
}
Zend_Db_Table::setDefaultAdapter($adapter);
if (str_ends_with(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/download-list')) {
    class HttpExportView extends Zend_View {
        public function translate($key) { return $key; }
        public function baseUrl($url = null) { $base = dirname($_SERVER['SCRIPT_NAME']); return ($base === '/' ? '' : $base) . (string)$url; }
    }
    $view = new HttpExportView(['scriptPath' => $root . '/application/views/scripts']);
    $list = new Admin_Model_List_Exports(['view' => $view, 'items' => [['id' => 1, 'name' => 'gobd-documents-large-fixture.zip', 'url' => '7/0/7', 'size' => 'large', 'created_datetime' => 'fixture']]]);
    echo '<!doctype html><meta charset="utf-8"><div id="content">' . $list->render() . '</div>';
    echo '<script src="' . $view->baseUrl() . '/library/jQuery/jquery-4.1.0.min.js"></script>';
    echo '<script>var language="en",module="admin",controller="export",action="index",id=0,baseUrl="' . $view->baseUrl() . '",cookiePath=baseUrl; function autosize(){}; $.fn.datepicker=function(){return this;}; window.fixtureOpened=0; window.open=function(){fixtureOpened++;};</script><script src="' . $view->baseUrl() . '/js/global.js"></script>';
    exit;
}
if (str_starts_with(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/_fixture/composer/')) {
    class HttpComposerForm {
        public function getElement($name) { return false; }
        public function renderElement($name) { return ''; }
        public function __get($name) { return ''; }
    }
    class HttpComposerView extends Zend_View {
        public function translate($key) { return $key; }
        public function baseUrl($url = null) { return (string)$url; }
    }
    $view = new HttpComposerView(['scriptPath' => $root . '/application/views/scripts']);
    $view->assign(['module'=>'sales', 'controller'=>'invoice', 'id'=>20, 'mode'=>'send', 'emailForm'=>new HttpComposerForm(), 'attachments'=>[]]);
    echo '<!doctype html><meta charset="utf-8">'.$view->render(str_ends_with($_SERVER['REQUEST_URI'], '/downloads') ? 'partials/downloads.phtml' : 'partials/email-messages.phtml');
    return;
}
$site = (new DEEC_Site_Resolver())->resolveByHost($_SERVER['HTTP_HOST'] ?? '');
if ($site) Zend_Registry::set('SiteContext', $site);
header_register_callback(static function (): void {
    header('X-Test-Session-Started: ' . (Zend_Session::isStarted() ? 'yes' : 'no'));
});
require $root . '/application/Bootstrap.php';
require $root . '/application/modules/contacts/controllers/AttachmentController.php';
require $root . '/application/plugins/Csrf.php';
require $root . '/application/controllers/ErrorController.php';
class HttpAttachmentErrorController extends ErrorController { public function init() {} }
$front = Zend_Controller_Front::getInstance();
$front->setControllerDirectory(['default' => $root . '/application/controllers', 'contacts' => $root . '/application/modules/contacts/controllers']);
Zend_Controller_Action_HelperBroker::addHelper(new HttpAttachmentLayout());
$bootstrap = (new ReflectionClass(Bootstrap::class))->newInstanceWithoutConstructor();
$method = new ReflectionMethod(Bootstrap::class, '_initAttachmentRoutes');
$method->setAccessible(true);
$method->invoke($bootstrap);
$request = new Zend_Controller_Request_Http();
$response = new Zend_Controller_Response_Http();
$front->setRequest($request)->setResponse($response);
$front->getRouter()->route($request);
if ($request->getModuleName() !== 'contacts' || $request->getControllerName() !== 'attachment' || !in_array($request->getActionName(), ['download', 'file', 'upload'], true)) {
    $response->setHttpResponseCode(404);
} else {
    $plugin = (new Application_Plugin_Csrf())->setRequest($request)->setResponse($response);
    if ($request->getActionName() === 'upload') $plugin->preDispatch($request);
    if ($request->getControllerName() === 'error') {
        $controller = new HttpAttachmentErrorController($request, $response);
        $controller->view = new Zend_View();
        $controller->requestAction();
        $response->sendResponse();
        return;
    }
    $controller = new Contacts_AttachmentController($request, $response);
    if ($request->getActionName() === 'upload') {
        $translator = new DEEC_Translate('de_DE');
        $translator->loadDir('default', $root . '/languages/de_DE/default');
        Zend_Registry::set('DEEC_Translate', $translator);
        $controller->view = new Zend_View();
        $controller->view->setScriptPath($root . '/application/modules/contacts/views/scripts');
        $controller->view->addHelperPath($root . '/application/views/helpers');
    }
    $controller->{$request->getActionName() . 'Action'}();
    if ($request->getActionName() === 'upload') $response->setBody($controller->view->render('attachment/upload.phtml'));
    $plugin->dispatchLoopShutdown();
}
$response->sendResponse();
'''.replace("ROOT_PATH", "'" + str(root).replace("'", "\\'") + "'")

with tempfile.TemporaryDirectory(prefix="dewawi-attachment-http-") as temp:
    temp = Path(temp)
    site = temp / "site"
    site.mkdir()
    fixture = site / "files/attachments/sales/quote/7/0/7/1/0/10/fixture.pdf"
    fixture.parent.mkdir(parents=True)
    contents = b"%PDF-1.4\nHTTP attachment security fixture\n%%EOF\n"
    fixture.write_bytes(contents)
    public = site / "media/7/0/7/images/product.png"
    public.parent.mkdir(parents=True)
    public.write_bytes(b"Public media fixture")
    document_original = site / "files/documents/7/0/7/sales/quote/0/10.pdf"
    document_original.parent.mkdir(parents=True)
    document_original.write_bytes(contents)
    (site / "session").mkdir()
    (site / 'js').symlink_to(root / 'js', target_is_directory=True)
    (site / 'library').mkdir()
    (site / 'library/jQuery').symlink_to(root / 'library/jQuery', target_is_directory=True)
    export_dir = site / 'files/export/7/0/7'
    export_dir.mkdir(parents=True)
    with zipfile.ZipFile(export_dir / 'gobd-documents-fixture.zip', 'w') as package:
        package.writestr('metadata.json', '{"clientId":7,"documents":{"enabled":true}}')
        package.writestr('documents/7/sales/invoice/1.pdf', contents)
    private_export_bytes = (export_dir / 'gobd-documents-fixture.zip').read_bytes()
    (export_dir / 'renamed-fixture.zip').write_bytes(private_export_bytes)
    with zipfile.ZipFile(export_dir / 'document-review-fixture.zip', 'w') as package:
        package.writestr('metadata.json', '{"clientId":7,"export_kind":"internal_document_review","documents":{"enabled":true}}')
        package.writestr('review/7/sales/invoice/110395--5fc58b2c1dbc.pdf', contents)
    private_review_bytes = (export_dir / 'document-review-fixture.zip').read_bytes()
    with zipfile.ZipFile(export_dir / 'gobd-documents-large-fixture.zip', 'w', compression=zipfile.ZIP_STORED) as package:
        package.writestr('metadata.json', '{"clientId":7,"documents":{"enabled":true}}')
        with package.open('large.bin', 'w') as entry:
            for _ in range(64):
                entry.write(b'large protected export fixture\n' * 32768)
    (export_dir / 'renamed-review.zip').write_bytes(private_review_bytes)
    (export_dir / 'document-review-invalid.zip').write_bytes(b'Unfinished private review package')
    (export_dir / 'gobd-export-legacy.zip').write_bytes(b'Private export package')
    for package in export_dir.iterdir():
        package.chmod(0o600)
    (export_dir / '.gobd-staging').mkdir(mode=0o700)
    (export_dir / '.gobd-staging/document_manifest.csv').write_bytes(b'Private staging data')
    (export_dir / '.gobd-reports').mkdir(mode=0o700)
    (export_dir / '.gobd-reports/fixture.audit.zip').write_bytes(b'Private technical verification')
    stored_files = ["files/contacts/7/0/7/1/0/100/notes.txt", "files/contacts/7/0/7/1/0/100/quote.pdf", "files/contacts/7/0/7/1/0/100/invoice.pdf", "cache/document/sales/quote/7/10/quote.pdf", "files/uploads/unmapped.pdf", "cache/item/501.pdf", "cache/internal.pdf", "cache/thumbs/files/unmapped.png"]
    for relative in stored_files:
        target = site / relative
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes(contents)
    (site / "files/contacts/7/0/7/1/0/100/linked.pdf").symlink_to(fixture)
    image = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jXioAAAAASUVORK5CYII=')
    media_files = ['header/kaeltemaschine.jpg', 'category/kaltwassererzeuger.jpg', 'header/renocold.png', 'header/another.png', 'custom/nested/banner.png', 'root.png']
    for shard in ['1/0/100', '8/0/8']:
        for relative in media_files:
            for area in ['media', 'cache/thumbs/media']:
                target = site / area / shard / relative
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(image)
    unsafe_media = {
        'header/evil.php': b'<?php echo "executed";', 'header/evil.PHP.png': b'fixture',
        'header/script.sh': b'#!/bin/sh\necho secret\n', 'header/config.inc': b'fixture',
        'header/disguised.png': b'<?php echo "secret";', 'header/active.html': b'<!DOCTYPE html><html><script>alert(1)</script></html>',
        '.secret': b'fixture', '.internal/file.txt': b'fixture', 'header/database.ini.bak': b'fixture',
    }
    for relative, data in unsafe_media.items():
        target = site / 'media/1/0/100' / relative
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes(data)
    for area in ['media', 'cache/thumbs/media']:
        (site / area / '1/0/100/linked.png').symlink_to(site / area / '1/0/100/header/renocold.png')
        (site / area / '1/0/100/foreign').symlink_to(site / area / '8/0/8/header', target_is_directory=True)
    (site / 'media/1/0/100/business').symlink_to(site / 'files', target_is_directory=True)
    (site / 'cache/thumbs/media/1/0/100/orphan.png').write_bytes(image)
    (site / 'cache/thumbs/media/1/0/100/header/another.png').write_bytes(b'<?php echo "secret";')
    (site / "index.php").write_text(front)
    current = (root / ".htaccess").read_text()
    (site / ".htaccess").write_text(current.replace("RewriteRule ^files/attachments(?:/|$) index.php [NC,L]\n", "").replace("RewriteRule ^(?:files|media|cache)(?:/|$) index.php [NC,L]\n", ""))
    with socket.socket() as port_socket:
        port_socket.bind(("127.0.0.1", 0))
        port = port_socket.getsockname()[1]
    modules = Path("/usr/lib/apache2/modules")
    config = temp / "apache.conf"
    config.write_text(f'''
ServerRoot "{temp}"
DefaultRuntimeDir "{temp}"
PidFile "{temp}/apache.pid"
Listen 127.0.0.1:{port}
ServerName localhost
User {pwd.getpwuid(os.getuid()).pw_name}
Group {grp.getgrgid(os.getgid()).gr_name}
ErrorLog "{temp}/error.log"
LogLevel warn
LoadModule mpm_prefork_module "{modules}/mod_mpm_prefork.so"
LoadModule authz_core_module "{modules}/mod_authz_core.so"
LoadModule rewrite_module "{modules}/mod_rewrite.so"
LoadModule php_module "{modules}/libphp8.3.so"
php_admin_value upload_max_filesize 16M
php_admin_value post_max_size 32M
DocumentRoot "{site}"
<Directory "{site}">
    AllowOverride All
    Options FollowSymLinks
    Require all granted
</Directory>
<FilesMatch "\\.php$">
    SetHandler application/x-httpd-php
</FilesMatch>
''')
    server = subprocess.Popen([apache, "-f", str(config), "-DFOREGROUND"], stdout=subprocess.PIPE, stderr=subprocess.PIPE, start_new_session=True)
    try:
        for _ in range(100):
            if server.poll() is not None:
                raise RuntimeError(server.communicate()[1].decode())
            try:
                with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                    break
            except OSError:
                time.sleep(0.05)
        else:
            raise RuntimeError("Isolated Apache did not start")

        last_headers = {}

        def fetch(path, user=None, method="GET", host="localhost", extra_headers=None):
            try:
                headers = {"Host": host}
                if user:
                    headers['X-Attachment-Test-User'] = user
                if extra_headers:
                    headers.update(extra_headers)
                request = urllib.request.Request(f"http://127.0.0.1:{port}{path}", headers=headers, method=method)
                with urllib.request.urlopen(request, timeout=5) as response:
                    last_headers.clear()
                    last_headers.update(response.headers)
                    return response.status, response.read()
            except urllib.error.HTTPError as error:
                last_headers.clear()
                last_headers.update(error.headers)
                return error.code, error.read()

        def upload(files, user="upload", csrf="valid"):
            boundary = "dewawi-native-upload-fixture"
            body = b""
            for filename, contents in files:
                body += (f'--{boundary}\r\nContent-Disposition: form-data; name="file[]"; filename="{filename}"\r\nContent-Type: application/octet-stream\r\n\r\n').encode() + contents + b"\r\n"
            body += f"--{boundary}--\r\n".encode()
            headers = {'X-Attachment-Test-User': user, 'Content-Type': 'multipart/form-data; boundary=' + boundary}
            if csrf == 'valid':
                status, form = fetch('/contacts/attachment/upload/cmodule/sales/ccontroller/quote/id/10', user)
                token = re.search(rb'name="_csrf" value="([a-f0-9]{64})"', form)
                assert token, (status, form[:1500])
                headers['X-DEWAWI-CSRF'] = token[1].decode()
            elif csrf is not None:
                headers['X-DEWAWI-CSRF'] = csrf
            headers['X-Requested-With'] = 'XMLHttpRequest'
            request = urllib.request.Request(f"http://127.0.0.1:{port}/contacts/attachment/upload/cmodule/sales/ccontroller/quote/id/10", data=body, headers=headers)
            try:
                with urllib.request.urlopen(request, timeout=10) as response:
                    return response.status, response.read()
            except urllib.error.HTTPError as error:
                return error.code, error.read()

        path = "/files/attachments/sales/quote/7/0/7/1/0/10/fixture.pdf"
        assert fetch(path) == (200, contents), "Baseline did not reproduce the anonymous static-file bypass"
        (site / ".htaccess").write_text(current)
        for requested in [path, path + "?id=600", path.replace("files/attachments", "files//attachments"), path.replace("attachments/", "attachments//"), path.replace("files/attachments", "files%2fattachments"), "/files/attachments/sales/quote/7/0/7/1/0/10/%66ixture.pdf", "/files/attachments/sales/quote/7/0/7/1/0/10/fixture.pdf/extra"]:
            status, body = fetch(requested)
            assert status == 404 and contents not in body, f"Anonymous attachment exposed: {requested} (HTTP {status})"
        for user in [None, "allowed", "foreign", "denied"]:
            status, body = fetch("/files/documents/7/0/7/sales/quote/0/10.pdf", user)
            assert status == 403 and contents not in body, "Direct document archive URL bypassed the authenticated document action"
        allowed = fetch(path, "allowed")
        assert allowed == (200, contents), f"Authorized legacy URL did not stream the original file (HTTP {allowed[0]}, response {allowed[1][:500]!r})"
        assert fetch("/contacts/attachment/download/id/600", "allowed") == (200, contents), "Authorized attachment ID did not stream the original file"
        assert fetch(path, "allowed", "HEAD") == (200, b""), "HEAD request returned file content"
        assert fetch(path, "denied")[0] == 404, "Missing document permission allowed a download"
        assert fetch("/contacts/attachment/download/id/601", "allowed")[0] == 404, "Missing attachment ID allowed a download"
        before_files = sorted(str(path.relative_to(site)) for path in site.rglob('*') if path.is_file() and 'session' not in path.parts)
        status, form = fetch('/contacts/attachment/upload/cmodule/sales/ccontroller/quote/id/10', 'upload')
        assert status == 200 and b'name="_csrf"' in form and b'data-attachment-upload' in form, (status, form[:1500])
        after_files = sorted(str(path.relative_to(site)) for path in site.rglob('*') if path.is_file() and 'session' not in path.parts)
        assert before_files == after_files, 'GET attachment form mutated file storage'
        for csrf in [None, 'invalid']:
            status, body = upload([('csrf-denied.pdf', contents)], csrf=csrf)
            assert status == 403 and b'MESSAGES_CSRF_FAILED' in body, (status, body[:500])
            assert not (fixture.parent / 'csrf-denied.pdf').exists(), 'CSRF rejection persisted an attachment'
        for files, expected, message in [
            ([], 400, 'Bitte wählen Sie eine Datei aus.'),
            ([('unsupported.exe', contents)], 400, 'Dieser Dateityp'),
            ([('wrong-content.png', contents)], 400, 'Dieser Dateityp'),
            ([('oversized.pdf', contents + b' ' * 10240001)], 400, 'zulässige Größe'),
            ([(f'count-{n}.pdf', contents) for n in range(11)], 400, 'höchstens zehn'),
            ([('duplicate.pdf', contents), ('duplicate.pdf', contents)], 409, 'diesem Namen'),
        ]:
            status, body = upload(files)
            assert status == expected and message.encode() in body and b'data-upload-result="error"' in body, (status, expected, body[:1500])
            assert b'type="submit"' in body and b'type="file"' in body and b'dw-alert--success' not in body, 'Rejected native upload lost reusable form or falsely confirmed success'
            assert str(temp).encode() not in body and b'Stack trace' not in body, 'Upload leaked a server path'
        for user in ['allowed', 'foreign', 'denied']:
            status, body = upload([('denied.pdf', contents)], user)
            assert status == 404 and b'keine Berechtigung' in body and b'id="uploads"' not in body, 'Unauthorized multipart upload exposed data or omitted safe feedback'
        status, body = upload([('native-one.pdf', contents), ('native-two.pdf', contents)])
        assert status == 200 and b'data-upload-result="confirmed"' in body and b'id="attachment1001"' in body and b'id="attachment1002"' in body, (status, body[:1500])
        assert b'enctype="multipart/form-data"' in body and b'/contacts/attachment/download/id/1001' in body, 'Native upload contract or protected download link lost'
        destination = fixture.parent
        assert (destination / 'native-one.pdf').read_bytes() == contents and (destination / 'native-two.pdf').read_bytes() == contents, 'Real HTTP upload changed file bytes'
        assert not (destination / 'denied.pdf').exists() and not (destination / 'count-0.pdf').exists(), 'Rejected upload persisted files'
        status, body = upload([('native-one.pdf', contents)])
        assert status == 409 and b'dw-alert--success' not in body, 'Repeated native upload overwrote confirmed files'
        for relative in stored_files:
            status, body = fetch('/' + relative)
            assert status == 404 and contents not in body, f"Anonymous stored file exposed: {relative}"
        for relative in stored_files[:2] + [stored_files[3]]:
            assert fetch('/' + relative, 'allowed') == (200, contents), f"Authorized file failed: {relative}"
            assert last_headers['Cache-Control'] == 'private, no-store' and last_headers['X-Content-Type-Options'] == 'nosniff'
            assert fetch('/' + relative, 'allowed', 'HEAD') == (200, b'')
            assert fetch('/' + relative, 'foreign')[0] == 404, 'Foreign tenant downloaded a file'
            assert fetch('/' + relative, 'allowed', 'POST')[0] == 405, 'File accepted a write request'
        assert fetch('/' + stored_files[1], 'denied')[0] == 404, 'Missing quote permission accepted'
        assert fetch('/' + stored_files[2], 'allowed')[0] == 404, 'Contact rights bypassed invoice permission'
        document_export = '/files/export/7/0/7/gobd-documents-fixture.zip'
        status, large_bytes = fetch('/files/export/7/0/7/gobd-documents-large-fixture.zip', 'admin')
        assert status == 200 and large_bytes == (export_dir / 'gobd-documents-large-fixture.zip').read_bytes(), 'First buffered large download failed or changed bytes under 24 MB limit'
        assert int(last_headers['Content-Length']) == len(large_bytes) and 'Content-Encoding' not in last_headers
        assert fetch('/files/export/7/0/7/gobd-documents-large-fixture.zip', 'admin', 'HEAD') == (200, b''), 'Large HEAD response failed'
        sys.dont_write_bytecode = True
        spec = importlib.util.spec_from_file_location('dewawi_download_browser', root / 'tests/site/accessibility-http.py')
        browser_module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(browser_module)
        browser = browser_module.WebDriver()
        try:
            browser.command('POST', '/goog/cdp/execute', {'cmd': 'Network.enable', 'params': {}})
            browser.command('POST', '/goog/cdp/execute', {'cmd': 'Network.setExtraHTTPHeaders', 'params': {'headers': {'X-Attachment-Test-User': 'upload'}}})
            for width in [320, 1024]:
                browser.command('POST', '/window/rect', {'width': width, 'height': 800})
                for composer in ['messages', 'downloads']:
                    browser.navigate(f'http://127.0.0.1:{port}/_fixture/composer/{composer}')
                    for _ in range(100):
                        loaded = browser.execute('var f=document.querySelector("iframe");return !!(f && f.contentDocument && f.contentDocument.querySelector("form[data-attachment-upload] input[name=_csrf]"));')
                        if loaded: break
                        time.sleep(.05)
                    assert loaded, f'{composer} attachment iframe failed at {width}px'
                    assert browser.execute('return document.querySelector("iframe").contentDocument.querySelector("input[type=file]") !== null'), 'Iframe did not load the actual upload form'
            downloads = temp / 'browser-downloads'
            downloads.mkdir()
            browser.command('POST', '/goog/cdp/execute', {'cmd': 'Browser.setDownloadBehavior', 'params': {'behavior': 'allow', 'downloadPath': str(downloads)}})
            browser.command('POST', '/goog/cdp/execute', {'cmd': 'Network.enable', 'params': {}})
            browser.command('POST', '/goog/cdp/execute', {'cmd': 'Network.setExtraHTTPHeaders', 'params': {'headers': {'X-Attachment-Test-User': 'admin'}}})
            browser.navigate(f'http://127.0.0.1:{port}/download-list')
            browser.execute("document.querySelector('a[data-native-download]').click()")
            received = downloads / 'gobd-documents-large-fixture.zip'
            for _ in range(200):
                if received.exists() and received.stat().st_size == len(large_bytes): break
                time.sleep(0.05)
            assert received.exists() and hashlib.sha256(received.read_bytes()).digest() == hashlib.sha256(large_bytes).digest(), 'First real browser click did not download the complete large ZIP: ' + str(list(downloads.iterdir())) + str(browser.execute('return {url: location.href, body: document.body.textContent.slice(0,500)}'))
            assert len(browser.command('GET', '/window/handles')) == 1 and browser.execute('return fixtureOpened') == 0, 'Export download opened an unnecessary tab'
        finally:
            browser.close()
        for user in [None, 'allowed', 'admin_no_documents', 'foreign_admin', 'shared_admin']:
            status, body = fetch(document_export, user)
            assert status == 404 and b'Private export package' not in body, 'GoBD images bypassed tenant or document read permissions'
        assert fetch(document_export, 'admin') == (200, private_export_bytes), 'Authorized private GoBD download failed'
        assert last_headers['Cache-Control'] == 'private, no-store' and last_headers['X-Content-Type-Options'] == 'nosniff'
        assert fetch(document_export, 'admin', 'HEAD') == (200, b''), 'GoBD HEAD returned private bytes'
        assert fetch('/files/export/7/0/7/renamed-fixture.zip', 'admin_no_documents')[0] == 404, 'Renamed image ZIP bypassed document permissions'
        for user in [None, 'allowed', 'admin_no_documents', 'foreign_admin', 'shared_admin']:
            assert fetch('/files/export/7/0/7/document-review-fixture.zip', user)[0] == 404, 'Internal review ZIP bypassed tenant or document permissions'
        assert fetch('/files/export/7/0/7/document-review-fixture.zip', 'admin') == (200, private_review_bytes), 'Authorized review ZIP download failed'
        assert last_headers['Cache-Control'] == 'private, no-store' and last_headers['X-Content-Type-Options'] == 'nosniff'
        assert fetch('/files/export/7/0/7/document-review-fixture.zip', 'admin', 'HEAD') == (200, b''), 'Review ZIP HEAD returned private bytes'
        assert fetch('/files/export/7/0/7/renamed-review.zip', 'admin_no_documents')[0] == 404, 'Renamed review ZIP bypassed permissions'
        assert fetch('/files/export/7/0/7/document-review-invalid.zip', 'admin')[0] == 404, 'Unfinished review ZIP was downloadable'
        assert fetch('/files/export/7/0/7/gobd-export-legacy.zip', 'admin_no_documents') == (200, b'Private export package'), 'Legacy CSV export download permissions changed'
        assert fetch('/files/export/7/0/7/.gobd-staging/document_manifest.csv', 'admin')[0] in (403, 404), 'Private staging became downloadable'
        assert fetch('/files/export/7/0/7/.gobd-reports/fixture.audit.zip', 'admin')[0] in (403, 404), 'Private verification became downloadable'
        for requested in ['files/contacts/7/0/7/1/0/100/linked.pdf', 'files/contacts/7/0/7/1/0/100/%2e%2e/100/quote.pdf', 'files/contacts/7/0/7/1/0/100/%252e%252e/quote.pdf', 'files/contacts/7/0/7/1/0/100/quote.pdf%00']:
            assert fetch('/' + requested, 'denied')[0] in (400, 403, 404), f'Traversal or symlink accepted: {requested}'
        for requested in ['/media/images/product.png', '/media/7/0/7/images/product.png']:
            actual = fetch(requested)
            assert actual == (200, b"Public media fixture"), f'Public product media affected: {requested}, {actual!r}'
            assert last_headers['Cache-Control'] == 'public, max-age=3600'
            assert 'Etag' in last_headers and 'Last-Modified' in last_headers and 'Expires' in last_headers, last_headers
            etag = last_headers['Etag']
            assert fetch(requested, extra_headers={'If-None-Match': etag}) == (304, b''), 'Public media ETag did not produce 304'
        shutil.copytree(site, temp / 'subdirectory', symlinks=True)
        (temp / 'subdirectory').rename(site / 'dewawi')
        for relative in stored_files[:2] + [stored_files[3]]:
            assert fetch('/dewawi/' + relative)[0] == 404, 'Subdirectory guest file access allowed'
            assert fetch('/dewawi/' + relative, 'allowed') == (200, contents), 'Subdirectory authorized download failed'
            assert fetch('/dewawi/' + relative, 'foreign')[0] == 404, 'Subdirectory tenant bypass'
        assert fetch('/dewawi/media/images/product.png') == (200, b'Public media fixture'), 'Subdirectory publication failed'
        assert fetch('/dewawi' + document_export, 'admin') == (200, private_export_bytes), 'Subdirectory GoBD download failed'
        assert b'href="/dewawi/files/export/7/0/7/gobd-documents-large-fixture.zip"' in fetch('/dewawi/download-list', 'admin')[1], 'Export list lost its installation base URL'
        assert fetch('/dewawi' + document_export, 'admin_no_documents')[0] == 404, 'Subdirectory GoBD permission bypass'
        for prefix in ['', '/dewawi']:
            for relative in media_files:
                for path in ['/media/' + relative, '/media/1/0/100/' + relative]:
                    assert fetch(prefix + path, host='www.renocold.com') == (200, image), f'Tenant media failed: {prefix}{path}'
                    assert last_headers['Cache-Control'] == 'public, max-age=3600' and last_headers['X-Content-Type-Options'] == 'nosniff'
                    assert last_headers['Content-Security-Policy'].startswith('sandbox;')
                    assert last_headers['X-Test-Session-Started'] == 'no' and 'Set-Cookie' not in last_headers, 'Public media required a session'
                    assert fetch(prefix + path, method='HEAD', host='www.renocold.com') == (200, b'')
                    assert fetch(prefix + path, method='POST', host='www.renocold.com')[0] == 405
                if relative != 'header/another.png':
                    for path in ['/cache/thumbs/media/' + relative, '/cache/thumbs/media/1/0/100/' + relative]:
                        assert fetch(prefix + path, host='www.renocold.com') == (200, image), f'Public thumbnail failed: {path}'
            for area in ['media', 'cache/thumbs/media']:
                for path in ['8/0/8/header/renocold.png', '0/0/100/header/renocold.png', '01/0/100/header/renocold.png', 'linked.png', 'foreign/renocold.png', 'business/contacts/7/0/7/1/0/100/quote.pdf', 'header/%2e%2e/root.png', 'header/%252e%252e/root.png', 'header//renocold.png', 'header/renocold.png%00', 'missing.png', '', 'header/'] + list(unsafe_media):
                    assert fetch(prefix + '/' + area + '/' + path, host='www.renocold.com')[0] in (400, 403, 404), f'Unsafe media request accepted: {area}/{path}'
            for path in ['/cache/thumbs/media/1/0/100/orphan.png', '/cache/thumbs/media/1/0/100/header/another.png', '/media/1/0/100/header/renocold.png']:
                assert fetch(prefix + path, host='foreign.test')[0] == 404, 'Foreign shop served tenant media'
            assert fetch(prefix + '/cache/thumbs/media/orphan.png', host='www.renocold.com')[0] == 404, 'Orphan thumbnail exposed'
            assert fetch(prefix + '/cache/thumbs/media/header/another.png', host='www.renocold.com')[0] == 404, 'Executable thumbnail exposed'
            assert fetch(prefix + '/media/8/0/8/header/renocold.png', host='foreign.test') == (200, image), 'Foreign shop lost its own media'
            assert fetch(prefix + '/media/1/0/100/header/renocold.png', host='unknown.test')[0] == 404, 'Unknown domain published media'
            for relative in stored_files:
                assert fetch(prefix + '/' + relative, host='www.renocold.com')[0] == 404, 'Public shop exposed private files or cache'
        print("PASS: both invoice composer iframes at 320/1024px, GET and POST CSRF routing; native multipart uploads and reusable error responses; Apache static bypass reproduced; attachments and stored files protected; tenant, object, method, traversal, symlink and cache checks pass; published media accessible")
    finally:
        if sys.exc_info()[0] is not None and (temp / 'error.log').exists():
            print((temp / 'error.log').read_text()[-6000:])
        server.terminate()
        try:
            server.communicate(timeout=5)
        except subprocess.TimeoutExpired:
            server.kill()
            server.communicate()
