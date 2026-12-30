<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run with: php tests/security/notifications.php (rendered views only, no database or SMTP).
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
require_once 'Zend/View.php';
require_once 'Zend/View/Helper/Abstract.php';
require_once $root . '/application/views/helpers/Messages.php';
require_once 'Zend/Registry.php';
require_once 'Zend/Json.php';
require_once $root . '/library/DEEC/Form.php';
require_once $root . '/library/DEEC/Permission.php';
require_once $root . '/application/modules/items/models/DbTable/Item.php';
require_once $root . '/application/modules/items/forms/Toolbar.php';
require_once $root . '/application/modules/items/services/ItemSelection.php';
require_once $root . '/application/modules/items/services/ProductChecks.php';
require_once $root . '/application/modules/items/forms/Item.php';
require_once $root . '/application/modules/items/models/Entity/Item.php';
require_once $root . '/application/views/helpers/Toolbar.php';
require_once $root . '/application/forms/Upload.php';
require_once $root . '/library/DEEC/List.php';
require_once $root . '/library/DEEC/Translate.php';
require_once $root . '/application/modules/campaigns/models/List/Recipients.php';
require_once $root . '/application/modules/campaigns/views/helpers/Errors.php';
require_once $root . '/application/modules/campaigns/views/helpers/Contacts.php';

class NotificationTestView extends Zend_View
{
    public array $catalog = [];
    public function translate(string $key): string { return $this->catalog[$key] ?? $key; }
    public function url(array $params): string {
        return '/fixture/' . $params['module'] . '/' . $params['controller'] . '/' . $params['action'] . '/id/' . (int)($params['id'] ?? 100)
            . (isset($params['target']) ? '/target/' . $params['target'] : '');
    }
    public function getValue(string $name) { return $name === 'id' ? 100 : ''; }
    public function renderElement(string $name): string { return '<input name="' . $this->escape($name) . '">'; }
    public function baseUrl(): string { return '/fixture'; }
    public function Messages() { (new Zend_View_Helper_Messages())->setView($this)->Messages(); }
}

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

// Module helpers have identical ZF1 class names, so render each module in its own process.
$documentModule = $argv[1] ?? null;
if ($documentModule !== null) {
    if (!in_array($documentModule, ['sales', 'purchases'], true)) throw new InvalidArgumentException('Invalid fixture module');
    require_once $root . '/application/modules/' . $documentModule . '/views/helpers/Finish.php';
    require_once $root . '/application/modules/' . $documentModule . '/views/helpers/Actions.php';
    require_once $root . '/application/modules/sales/services/DocumentRevisionService.php';
    // Keep the real revision service; only its database boundary is synthetic.
    class Application_Model_DbTable_Documentrevision
    {
        public function getForDocument(int $id, string $type, int $clientId): ?array {
            check($id === 100 && $clientId === 7 && in_array($type, ['quote', 'salesorder'], true), 'Revision lookup lost fixture tenant or document scope');
            return null;
        }
    }
    Zend_Registry::set('Client', ['id' => 7]);
    foreach (['de_DE', 'en_US'] as $locale) {
        $view = new NotificationTestView();
        // Finish renders its controls with the shared Button helper, as the real view does.
        $view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
        $view->catalog = array_replace(require $root . '/languages/' . $locale . '/default/document.php', require $root . '/languages/' . $locale . '/' . $documentModule . '/common.php');
        $view->form = $view;
        $view->module = $documentModule;
        $view->documentValidation = ['status' => 'success'];
        $controllers = $documentModule === 'sales' ? ['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote'] : ['quoterequest', 'purchaseorder'];
        foreach ($controllers as $controller) {
            $view->controller = $controller;
            $finish = (new Zend_View_Helper_Finish())->setView($view)->finish();
            check(str_contains($finish, 'onclick="previewPdf(this)"'), 'Explicit preview button missing in ' . $documentModule);
            check(str_contains($finish, 'data-document-finalize') && str_contains($finish, '/' . $controller . '/save/id/100'), 'Finalization route changed');
            check(str_contains($finish, 'data-document-download') && str_contains($finish, 'target="_blank"') && str_contains($finish, '/' . $controller . '/download/id/100'), 'Native PDF download changed');
            check(str_contains($finish, 'id="output" class="dw-finish__preview"') && str_contains($finish, 'dw-document-validation'), 'Existing preview or validation container missing');
            ob_start();
            (new Zend_View_Helper_Actions())->setView($view)->Actions();
            $actions = ob_get_clean();
            $links = substr_count($actions, '<a ');
            check($links > 0 && substr_count($actions, 'data-document-generate') === $links, 'A generation link lacks click protection');
            check(substr_count($actions, '/' . $controller . '/generate/id/100/target/') === $links && !str_contains($actions, 'target="_blank"'), 'Generation route or navigation target changed');
        }
    }
    echo 'PASS: ' . $checks . ' ' . $documentModule . " document helper rendering checks\n";
    exit;
}

// Render with the same route and authenticated item permissions as the real toolbar.
class Application_Model_DbTable_Permission
{
    public function getPermissions(): array { return ['items' => json_encode(['item' => ['view', 'add', 'edit', 'delete']])]; }
}
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
Zend_Controller_Front::getInstance()->setRequest(new Zend_Controller_Request_Simple('index', 'item', 'items'));

foreach (['de_DE', 'en_US'] as $locale) {
    $view = new NotificationTestView();
    $view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
    $view->catalog = array_replace(require $root . '/languages/' . $locale . '/default/messages.php', require $root . '/languages/' . $locale . '/default/document.php');
    $translations = (new Zend_View_Helper_Messages())->setView($view)->getTranslations();
    foreach ($view->catalog as $key => $text) {
        if (str_starts_with($key, 'MESSAGES_UPLOAD_')) check($text !== '' && $text !== $key, $locale . ': untranslated upload message ' . $key);
    }
    // 125 since the stock refusal of a deletion MESSAGES_LEDGER_DELETE_STOCK (VM-24).
    check(count($translations) === 125 && !in_array('', $translations, true), $locale . ': incomplete browser translations');
    foreach (['MESSAGES_CSRF_FAILED', 'MESSAGES_DELETE_CONFIRM', 'MESSAGES_VARIANT_CREATE_FAILED', 'MESSAGES_RECORD_UNAVAILABLE',
        'MESSAGES_EMAIL_BLOCKED_SUPPRESSED', 'MESSAGES_EMAIL_BLOCKED_CONTEXT', 'MESSAGES_EMAIL_BLOCKED_RECIPIENT',
        'MESSAGES_EMAIL_BLOCKED_SHARED', 'MESSAGES_EMAIL_BLOCKED', 'MESSAGES_EMAIL_SUPPRESSION_FAILED',
        'CONTACTS_EMAIL_RELEASE_REASON', 'CONTACTS_EMAIL_SUPPRESS_CONFIRM', 'MESSAGES_SLUG_CONFLICT',
        'MESSAGES_SLUG_RESERVED', 'MESSAGES_SLUG_PARENT_INVALID', 'MESSAGES_SLUG_HAS_CHILDREN',
        'MESSAGES_SLUG_SHOP_INVALID', 'MESSAGES_REDIRECT_CONFLICT', 'MESSAGES_REDIRECT_TARGET_INVALID', 'MESSAGES_SLIDE_TARGET_INVALID',
        'MESSAGES_SMTP_PASSWORD_MISSING', 'MESSAGES_SMTP_PASSWORD_REAUTHORIZE', 'MESSAGES_SMTP_PASSWORD_TOO_LONG',
        'MESSAGES_SMTP_PASSWORD_UNAVAILABLE', 'MESSAGES_SMTP_UPDATE_PENDING', 'MESSAGES_SMTP_ACCOUNT_INCOMPLETE', 'MESSAGES_SMTP_SERVER_NOT_ALLOWED',
        'MESSAGES_PASSWORD_TOO_SHORT', 'MESSAGES_PASSWORD_TOO_LONG', 'MESSAGES_PASSWORD_INVALID', 'MESSAGES_PASSWORD_COMMON',
        'MESSAGES_PASSWORD_PERSONAL', 'MESSAGES_PASSWORD_ACTUAL_INVALID', 'MESSAGES_PASSWORD_LIMITED', 'MESSAGES_PASSWORD_OPERATOR_REQUIRED'] as $key) {
        check(($translations[$key] ?? null) === $view->catalog[$key], $locale . ': missing cleanup browser message ' . $key);
    }
    foreach ($translations as $key => $text) check($key !== $text, $locale . ': untranslated browser key ' . $key);
    $view->messages = [
        'MESSAGES_EMAIL_SENT_SUCCESS', 'MESSAGES_EMAIL_SENT_SUCCESS',
        'MESSAGES_EMAIL_SENT_ERROR', ['type' => 'warning', 'message' => 'Warning fixture'],
        ['type' => 'info', 'message' => 'Information fixture'],
        ['type' => '"><script>alert(1)</script>', 'message' => '<img src=x onerror="alert(1)">'],
    ];
    ob_start();
    $view->Messages();
    $html = ob_get_clean();
    check(substr_count($html, 'id="messages"') === 1, $locale . ': duplicate message IDs');
    check(substr_count($html, $view->catalog['MESSAGES_EMAIL_SENT_SUCCESS']) === 1, $locale . ': duplicate flash text');
    foreach (['success', 'danger', 'warning', 'info'] as $type) check(str_contains($html, 'dw-alert--' . $type), $locale . ': missing severity ' . $type);
    check(!str_contains($html, '<img') && !str_contains($html, '<script>') && str_contains($html, '&lt;img'), $locale . ': unsafe flash content');
    check(substr_count($html, 'role="alert"') === 1 && substr_count($html, 'role="status"') === 3, $locale . ': incorrect announcement roles');
    check(substr_count($html, 'aria-live="assertive"') === 1 && substr_count($html, 'aria-live="polite"') === 3, $locale . ': incorrect live regions');
    check(substr_count($html, 'class="dw-alert__close"') === 4 && str_contains($html, $view->catalog['MESSAGES_DISMISS']), $locale . ': missing translated dismissal');
    $view->messages = [];
    ob_start();
    $view->Messages();
    check(ob_get_clean() === '', $locale . ': empty flash rendered a container');

    $view->messages = ['MESSAGES_CREATED'];
    ob_start();
    $view->Messages();
    $createdHtml = ob_get_clean();
    check(str_contains($createdHtml, 'dw-alert--success') && str_contains($createdHtml, $view->catalog['MESSAGES_CREATED']), $locale . ': creation flash has no translated success state');
    $view->messages = [];

    $toolbar = new Items_Form_Toolbar();
    $toolbar->addMultiOptions(['tagid' => [21 => '<img src=x>VIP'], 'country' => ['DE' => 'Germany']]);
    $toolbar->setValues(['tagid' => 21, 'country' => 'DE', 'order' => 'title', 'sort' => 'ASC']);
    $view->toolbar = $toolbar;
    $view->action = 'index'; $view->module = 'items'; $view->controller = 'item';
    $view->options = ['tagid' => [21 => '<img src=x>VIP'], 'country' => ['DE' => 'Germany']];
    $html = (new Zend_View_Helper_Toolbar())->setView($view)->toolbar();
    foreach (['add', 'edit', 'copy', 'delete', 'filter', 'reset', 'clear'] as $button) check(str_contains($html, 'data-action="' . $button . '"'), 'Real item toolbar lost action ' . $button);
    check(substr_count($html, 'data-default="modified"') === 3 && substr_count($html, 'data-default="DESC"') === 2, 'Radio filters lost their declared defaults');
    check(str_contains($html, 'data-filter="tagid"') && str_contains($html, '&lt;img src=x&gt;VIP') && !str_contains($html, '<img'), 'Real item filter chip lost its target or escaped label');
    $toolbar->addElement(['name' => 'states', 'type' => 'multicheckbox', 'toolbar' => 'filters', 'default' => [100, 105], 'options' => [100 => 'Draft', 105 => 'Complete', 106 => 'Cancelled']]);
    $states = $toolbar->renderElement('states');
    check(substr_count($states, 'data-default="[100,105]"') === 3 && str_contains($states, 'type="hidden" name="states[]" value=""'), 'Checkbox defaults or empty-selection sentinel changed');

    $variant = (new Items_Form_Item())->setVariantMode();
    check(($variant->getElement('title')['attribs']['readonly'] ?? null) === 'readonly' && ($variant->getElement('catid')['attribs']['disabled'] ?? null) === 'disabled', 'Variant inherited fields lost readonly/disabled behavior');
    check(empty($variant->getElement('sku')['attribs']['readonly']) && empty($variant->getElement('price')['attribs']['readonly']) && empty($variant->getElement('quantity')['attribs']['disabled']), 'Variant-specific SKU/price/quantity fields became unavailable');

    // Exercise the real campaign renderers without transport internals or changed resend rules.
    $campaignCatalog = require $root . '/languages/' . $locale . '/campaigns/campaigns.php';
    preg_match_all("/'(CAMPAIGNS_[A-Z_]+)'/", file_get_contents($root . '/application/modules/campaigns/forms/Campaign.php'), $campaignKeys);
    foreach (array_unique($campaignKeys[1]) as $key) check(isset($campaignCatalog[$key]) && $campaignCatalog[$key] !== '', $locale . ': campaign form key missing: ' . $key);

    $view->catalog = array_replace($view->catalog, $campaignCatalog);
    $translator = new DEEC_Translate($locale);
    $translator->load('campaigns', $root . '/languages/' . $locale . '/campaigns/campaigns.php');
    $translator->loadDir('default', $root . '/languages/' . $locale . '/default');
    Zend_Registry::set('DEEC_Translate', $translator);
    $campaignList = new Campaigns_Model_List_Recipients(['view' => $view]);
    $messageStates = [
        ['pending', '', 'PENDING', true], ['sent', '', 'SENT', true],
        ['sent', 'delivered', 'DELIVERED', true], ['SMTP secret /var/mail', '', 'FAILED', true],
        ['sent', 'bounce', 'BOUNCE', false], ['sent', 'complaint', 'COMPLAINT', false],
    ];
    foreach ($messageStates as [$response, $delivery, $label, $canResend]) {
        $message = ['id' => 800, 'contactid' => 100, 'recipient' => '<img src=x>@example.invalid', 'response' => $response, 'deliverystatus' => $delivery, 'deliveryresponse' => 'Provider secret /var/internal', 'contactname' => '<script>Contact</script>'];
        $campaignList->setOptions(['emailmessages' => [100 => [$message]]]);
        $recipientHtml = $campaignList->renderMessages(['id' => 100]);
        $view->campaignErrors = [$message];
        $errorHtml = (new Zend_View_Helper_Errors())->setView($view)->Errors();
        check(str_contains($recipientHtml, $campaignCatalog['CAMPAIGNS_RECIPIENT_' . $label]), $locale . ': campaign status untranslated: ' . $label);
        check(str_contains($recipientHtml, 'resendMessage(800, this)') === $canResend && str_contains($errorHtml, 'resendMessage(800, this)') === $canResend, 'Campaign bounce/complaint resend visibility changed');
        foreach ([$recipientHtml, $errorHtml] as $html) check(!str_contains($html, '<img') && !str_contains($html, '<script>') && !str_contains($html, 'secret') && !str_contains($html, '/var/'), 'Campaign renderer leaked transport details or interpreted markup');
        check(str_contains($errorHtml, 'data-campaign-errors') && str_contains($errorHtml, 'dw-table-wrap'), 'Campaign errors lost its response marker or responsive table');
    }
    $view->campaignErrors = [];
    $html = (new Zend_View_Helper_Errors())->setView($view)->Errors();
    check(str_contains($html, $campaignCatalog['CAMPAIGNS_NO_ERRORS']) && str_contains($html, 'data-campaign-errors'), 'Empty campaign errors has no confirmed HTML contract');
    $view->contacts = [];
    $view->recipientStatus = [];
    $view->pagination = ['records' => 150, 'pages' => 3, 'page' => 3, 'limit' => 50];
    $view->setScriptPath($root . '/application/views/scripts');
    $view->addHelperPath($root . '/application/views/helpers');
    $html = (new Zend_View_Helper_Contacts())->setView($view)->Contacts();
    check(str_contains($html, 'data-pagination-change="getCampaignRecipients"') && str_contains($html, 'dw-pagination') && str_contains($html, 'value="3"') && str_contains($html, 'value="50"'), 'Campaign recipient contract or pagination changed');

    // Render the real email history view: transport details stay out of the user interface.
    $view->setScriptPath($root . '/application/modules/contacts/views/scripts');
    $view->addHelperPath($root . '/application/views/helpers');
    $view->form = new Application_Form_Upload();
    $view->title = '';
    $view->uploads = [901 => ['filename' => '<img src=x>.pdf', 'filesize' => 128]];
    foreach (['confirmed', 'partial', 'error'] as $state) {
        $view->uploadResult = $state;
        $view->messages = [['type' => $state === 'confirmed' ? 'success' : 'danger', 'message' => $state === 'confirmed' ? 'MESSAGES_RECORDS_SUCCESFULLY_UPLOADED' : 'MESSAGES_UPLOAD_FAILED']];
        if ($state === 'error') $view->uploads = [];
        $uploadHtml = $view->render('attachment/upload.phtml');
        check(str_contains($uploadHtml, 'data-upload-result="' . $state . '"') && str_contains($uploadHtml, 'enctype="multipart/form-data"') && str_contains($uploadHtml, 'data-autosave="false"'), 'Native upload or explicit result marker missing');
        check(str_contains($uploadHtml, 'role="' . ($state === 'confirmed' ? 'status' : 'alert') . '"') && !str_contains($uploadHtml, '<img'), 'Unsafe or inaccessible upload response');
        check(str_contains($uploadHtml, 'type="file"') && str_contains($uploadHtml, 'type="submit"'), 'Upload form is not reusable after a server response');
        check($state === 'error' ? !str_contains($uploadHtml, 'id="uploads"') : str_contains($uploadHtml, '/contacts/attachment/download/id/901') && str_contains($uploadHtml, '&lt;img src=x&gt;.pdf'), 'Confirmed upload rows or native links changed');
    }
    $view->messages = [];
    $view->controller = 'email';
    $view->module = 'contacts';
    $view->users = [];
    $view->emailmessages = [[
        'id' => 400, 'contactid' => 100, 'recipient' => 'fixture@example.invalid', 'subject' => 'Fixture',
        'body' => 'Fixture body', 'attachment' => '', 'messagesent' => '', 'messagesentby' => 42,
        'accesstime' => '', 'response' => 'SMTP fixture transport detail',
    ]];
    $html = $view->render('email/index.phtml');
    check(!str_contains($html, 'SMTP fixture transport detail') && str_contains($html, $view->catalog['MESSAGES_EMAIL_SENT_ERROR']), $locale . ': transport detail exposed or failure text missing');
    check(str_contains($html, 'resendMessage(400, this)') && str_contains($html, $view->catalog['MESSAGES_EMAIL_RESEND']), $locale . ': resend button lacks context or translation');
}

echo 'PASS: ' . $checks . " notification rendering, flash, translation and email history checks\n";

foreach (['sales', 'purchases'] as $documentModule) {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($documentModule), $status);
    if ($status !== 0) throw new RuntimeException('Document helper fixture failed: ' . $documentModule);
}
