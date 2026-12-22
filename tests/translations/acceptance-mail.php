<?php

// Real template expansion and PHPMailer transport, connected only to the runner's loopback sink.
if (PHP_SAPI !== 'cli' || !preg_match('/^[0-9]{1,5}$/D', (string)getenv('DEWAWI_T3_SMTP_PORT')) || !str_starts_with((string)getenv('DEWAWI_T3_DB_SOCKET'), '/tmp/dewawi-acceptance-mail-')) { exit(2); }
$database = new PDO('mysql:unix_socket=' . getenv('DEWAWI_T3_DB_SOCKET') . ';dbname=acceptance;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
ob_start(); require dirname(__DIR__) . '/documents/pdf.php'; ob_end_clean();
mkdir(BASE_PATH . '/library/PHPMailer', 0700, true);
foreach (['Exception', 'PHPMailer', 'SMTP'] as $name) copy($root . '/library/PHPMailer/' . $name . '.php', BASE_PATH . '/library/PHPMailer/' . $name . '.php');
class Shops_Model_DbTable_Emailtemplate
{
    public function getEmailtemplate(string $module, string $controller): array
    {
        return ['subject' => 't#tMESSAGES_THANK_YOU_CONTACTING_USt#t', 'body' => '#HELLO_NAME# | t#tSHOPS_CONTACT_FORMt#t'];
    }
}
require_once $root . '/application/controllers/helpers/Email.php';
require_once $root . '/application/modules/shops/services/EmailTemplates.php';
$method = new ReflectionMethod(Application_Controller_Action_Helper_Email::class, 'getEmailBody');
$results = [];
foreach (['de_DE', 'en_US'] as $locale) {
    $ui = new DEEC_Translate($locale === 'de_DE' ? 'en_US' : 'de_DE'); $ui->loadModule('sales');
    Zend_Registry::set('DEEC_Translate', $ui);
    Zend_Registry::set('Shop', ['language' => $locale, 'title' => 'Synthetic Shop', 'url' => 'https://example.invalid', 'emailsender' => 'fixture@example.invalid']);
    [$body, $subject] = $method->invoke(new Application_Controller_Action_Helper_Email(), 'shops', 'contact', [], ['name' => 'Jörg', 'subject' => 'Fixture', 'message' => 'Fixture'], []);
    $tr = new DEEC_Translate($locale); $tr->loadModule('sales');
    $pdf = new DEEC_Pdf_Renderer(); $pdf->fragment(nl2br(htmlspecialchars($tr->t('DOCUMENTS_QUOTE_ID'),ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8')));
    $attachment = BASE_PATH . '/fixture-' . $locale . '.pdf'; DEEC_Pdf::writePdfBytes($pdf->bytes(),$attachment);
    // The stored transactional message the email protection compares subject, body and recipients against.
    $database->prepare("INSERT INTO emailmessage (contactid, documentid, purpose, senderclientid, module, controller, recipient, subject, body, clientid) VALUES (0, 0, 'transaction', 1, 'shops', 'contact', 'sink@example.invalid', ?, ?, 1)")->execute([trim($subject), $body]);
    $smtp = DEEC_Email::sendMessage(['host' => '127.0.0.1', 'port' => (int)getenv('DEWAWI_T3_SMTP_PORT'), 'auth' => false, 'secure' => '', 'timeout' => 5],
        ['fromEmail' => 'fixture@example.invalid', 'to' => ['sink@example.invalid'], 'subject' => $subject, 'body' => $body, 'attachments' => [$attachment], 'emailmessageId' => (int)$database->lastInsertId()], ['connection' => $database, 'clientid' => 1]);
    $results[] = ['locale' => $locale, 'smtp_accepted' => $smtp['sent'], 'subject' => $subject, 'body' => $body,
        'attachment_name' => basename($attachment), 'attachment_sha256' => hash_file('sha256', $attachment), 'ui_context_preserved' => Zend_Registry::get('DEEC_Translate') === $ui];
}
$withoutContext = DEEC_Email::sendMessage(['host' => '127.0.0.1', 'port' => (int)getenv('DEWAWI_T3_SMTP_PORT'), 'auth' => false, 'secure' => '', 'timeout' => 5],
    ['fromEmail' => 'fixture@example.invalid', 'to' => ['sink@example.invalid'], 'subject' => 'Fixture', 'body' => 'Fixture']);
echo json_encode(['scope' => 'synthetic template acquisition, actual helper expansion, native PDF attachment and loopback-only PHPMailer SMTP behind the email protection', 'results' => $results, 'without_context' => $withoutContext], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
