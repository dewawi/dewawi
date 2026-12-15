<?php

// Called only by the isolated MariaDB/loopback SMTP runner.
if (PHP_SAPI !== 'cli' || !str_starts_with($argv[1] ?? '', '/tmp/dewawi-mail-transport-')) exit(2);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
$work = $argv[1];
// The disposable directory holds the operator file configs/mail.ini and links the library.
define('BASE_PATH', $work);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
$db = new PDO('mysql:unix_socket='.$work.'/mysql.sock', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE DATABASE mail_transport');
$db->exec('USE mail_transport');
$db->exec('SET NAMES utf8mb4');
$db->exec("SET SESSION sql_mode = ''");
$schema = file_get_contents($root.'/install/config/structure.sql');
foreach (['client', 'email', 'emailmessage', 'email_suppression', 'email_suppression_event', 'email_suppression_state'] as $table) {
    if (!preg_match('/CREATE TABLE IF NOT EXISTS `'.$table.'` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing fixture schema: '.$table);
    $db->exec($match[0]);
}
$db->exec('INSERT INTO email_suppression_state (id, version) VALUES (1, 1)');
$db->exec('INSERT INTO client (id, parentid, deleted) VALUES (7, 0, 0), (8, 7, 0)');
$protection = new DEEC_Emailsuppression($db);
$history = (new ReflectionClass(DEEC_Emailmessage::class))->newInstanceWithoutConstructor();
$connection = new mysqli('localhost', 'root', '', 'mail_transport', 0, $work.'/mysql.sock');
$connection->set_charset('utf8mb4');
(new ReflectionProperty(DEEC_Emailmessage::class, 'connection'))->setValue($history, $connection);
class MailTransportHistoryView extends Zend_View
{
    public function translate($key) { return $key; }
    public function Messages() { return ''; }
    public function url($params = [], $name = null, $reset = false, $encode = true) { return '/fixture'; }
}
$results = [];
foreach (json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR) as $case) {
    $db->exec('DELETE FROM email_suppression');
    $db->exec('DELETE FROM email_suppression_event');
    if (!empty($case['block'])) $protection->suppress(7, $case['block'], 'manual', 42);
    $message = [
        'fromEmail' => 'sender@example.invalid', 'fromName' => 'Jörg – DEWAWI',
        'to' => ['receiver@bücher.invalid'], 'cc' => ['cc@example.invalid'], 'bcc' => ['bcc@example.invalid'],
        'replyTo' => 'reply@example.invalid', 'subject' => 'Angebot – Grüße',
        'body' => '<p>Grüße &amp; hello</p><img src="cid:fixture-image">', 'altBody' => 'Grüße & hello',
        'attachments' => [['path' => $work.'/fixture.pdf', 'name' => 'Angebot ä.pdf']],
        'embeddedImages' => [['path' => $work.'/fixture.png', 'cid' => 'fixture-image']],
        'headers' => ['X-Fixture-Case' => $case['name']], 'xMailer' => '',
    ];
    if (!empty($case['marketing'])) $message['to'] = ['receiver@example.invalid'];
    foreach ($case['envelope'] ?? [] as $field => $addresses) $message[$field] = $addresses;
    foreach ($case['content'] ?? [] as $field => $value) $message[$field] = $value;
    $prepared = DEEC_Email::prepareMessageData(['subject' => $message['subject'], 'body' => $message['body']]);
    $message['subject'] = $prepared['subject'];
    $message['body'] = $prepared['body'];
    $storedRecipients = ['recipient' => implode(',', $message['to']), 'cc' => implode(',', $message['cc']), 'bcc' => implode(',', $message['bcc'])];
    $stmt = $db->prepare('INSERT INTO emailmessage (clientid, senderclientid, purpose, module, controller, campaignid, recipient, cc, bcc, subject, body, deleted) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)');
    $stmt->execute([7, $case['sender'] ?? 7, empty($case['marketing']) ? 'transaction' : 'marketing',
        empty($case['marketing']) ? 'contacts' : 'campaigns', 'contact', empty($case['marketing']) ? null : 501,
        implode(',', $message['to']), implode(',', $message['cc']), implode(',', $message['bcc']), $message['subject'], $message['body']]);
    $message['emailmessageId'] = (int)$db->lastInsertId();
    foreach ($case['transport_content'] ?? [] as $field => $value) $message[$field] = $value;
    if (!empty($case['stale'])) $db->exec('UPDATE emailmessage SET deleted = 1 WHERE id = '.$message['emailmessageId']);
    if (!empty($case['mismatch'])) $message['bcc'][] = 'unexpected@example.invalid';
    foreach ($case['transport_envelope'] ?? [] as $field => $addresses) $message[$field] = $addresses;
    $storedContent = $db->query('SELECT subject, body FROM emailmessage WHERE id = '.$message['emailmessageId'])->fetch(PDO::FETCH_ASSOC);
    $suppressionBefore = $db->query('SELECT * FROM email_suppression ORDER BY clientid, email')->fetchAll(PDO::FETCH_ASSOC);
    $smtp = ['host' => $case['host'] ?? '127.0.0.1', 'port' => $case['port'], 'auth' => $case['auth'] ?? false,
        'username' => 'fixture', 'password' => $case['password'] ?? 'fixture-secret', 'secure' => $case['secure'] ?? '', 'timeout' => 3, 'debug' => $case['debug'] ?? 0];
    if (!empty($case['retry'])) {
        $blocked = DEEC_Email::sendMessage($smtp, array_replace($message, ['body' => 'changed-private-body']), ['connection' => $db, 'clientid' => 7]);
        if (!empty($blocked['sent']) || empty($blocked['blocked'])) throw new RuntimeException('Invalid first attempt was handed off');
    }
    $result = DEEC_Email::sendMessage($smtp, $message, ['connection' => $db, 'clientid' => $case['client'] ?? 7]);
    if ($result['sent'] !== $case['sent']) throw new RuntimeException($case['name'].': incorrect send status: '.json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE));
    if (isset($case['blocked']) && ($result['blocked'] ?? false) !== $case['blocked']) throw new RuntimeException($case['name'].': incorrect protection status');
    if (isset($case['error']) && $result['error'] !== $case['error']) throw new RuntimeException($case['name'].': incorrect protection reason');
    $stored = $db->query('SELECT recipient, cc, bcc FROM emailmessage WHERE id = '.$message['emailmessageId'])->fetch(PDO::FETCH_ASSOC);
    if ($db->query('SELECT subject, body FROM emailmessage WHERE id = '.$message['emailmessageId'])->fetch(PDO::FETCH_ASSOC) !== $storedContent) throw new RuntimeException($case['name'].': stored content changed');
    if ($stored !== $storedRecipients) throw new RuntimeException($case['name'].': stored recipients changed');
    if ($db->query('SELECT * FROM email_suppression ORDER BY clientid, email')->fetchAll(PDO::FETCH_ASSOC) !== $suppressionBefore) throw new RuntimeException($case['name'].': suppression identities changed');
    if (!mb_check_encoding($result['error'], 'UTF-8')) throw new RuntimeException($case['name'].': invalid UTF-8 escaped the transport boundary');
    if (($case['diagnostic'] ?? '') === 'unicode' && !str_contains($result['error'], 'Grüße – unverändert')) throw new RuntimeException('Valid UTF-8 diagnostic changed');
    if (($case['diagnostic'] ?? '') === 'invalid' && !str_contains($result['error'], "\u{FFFD}")) throw new RuntimeException('Invalid bytes were not represented explicitly');
    if (str_contains($result['error'], 'fixture-secret') || str_contains($result['error'], base64_encode('fixture-secret'))) throw new RuntimeException('SMTP credentials escaped the transport boundary');
    if (isset($case['diagnostic'])) {
        if (!$history->updateEmailmessage($message['emailmessageId'], ['response' => $result['error'], 'deliverystatus' => 'failed'])) throw new RuntimeException('Diagnostic history write failed');
        $stored = $history->getEmailmessage($message['emailmessageId'])[0];
        if ($stored['response'] !== $result['error'] || $stored['deliverystatus'] !== 'failed') throw new RuntimeException('Stored diagnostic or status changed');
        json_encode($stored, JSON_THROW_ON_ERROR);
        $view = new MailTransportHistoryView(['scriptPath' => $root.'/application/modules/contacts/views/scripts']);
        $view->addHelperPath($root.'/application/views/helpers', 'Zend_View_Helper');
        // Rows of the contact history carry the joined tracking times (Contacts_Model_Get).
        $view->emailmessages = [array_replace($stored, ['contactid' => 1, 'attachment' => '', 'body' => 'Fixture', 'accesstime' => null])];
        $view->users = []; $view->module = 'contacts'; $view->controller = 'email';
        $html = $view->render('email/index.phtml');
        if (!str_contains($html, 'MESSAGES_EMAIL_SENT_ERROR') || str_contains($html, 'diagnostic-private') || str_contains($html, 'fixture-secret') || str_contains($html, 'MESSAGES_EMAIL_SENT_SUCCESS')) throw new RuntimeException('History UI leaked diagnostics or displayed a false success');
    }
    $results[] = ['name' => $case['name'], 'result' => $result, 'message_id' => $message['emailmessageId']];
}
echo json_encode(['version' => PHPMailer\PHPMailer\PHPMailer::VERSION, 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
