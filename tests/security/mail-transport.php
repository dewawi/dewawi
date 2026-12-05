<?php

// Called only by the isolated MariaDB/loopback SMTP runner.
if (PHP_SAPI !== 'cli' || !str_starts_with($argv[1] ?? '', '/tmp/dewawi-mail-transport-')) exit(2);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
define('BASE_PATH', $root);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
$work = $argv[1];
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
    $stmt = $db->prepare('INSERT INTO emailmessage (clientid, senderclientid, purpose, module, controller, campaignid, recipient, cc, bcc, subject, body, deleted) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)');
    $stmt->execute([7, $case['sender'] ?? 7, empty($case['marketing']) ? 'transaction' : 'marketing',
        empty($case['marketing']) ? 'contacts' : 'campaigns', 'contact', empty($case['marketing']) ? null : 501,
        implode(',', $message['to']), implode(',', $message['cc']), implode(',', $message['bcc']), $message['subject'], $message['body']]);
    $message['emailmessageId'] = (int)$db->lastInsertId();
    if (!empty($case['mismatch'])) $message['bcc'][] = 'unexpected@example.invalid';
    $smtp = ['host' => '127.0.0.1', 'port' => $case['port'], 'auth' => $case['auth'] ?? false,
        'username' => 'fixture', 'password' => $case['password'] ?? 'fixture-secret', 'secure' => $case['secure'] ?? '', 'timeout' => 3];
    $result = DEEC_Email::sendMessage($smtp, $message, ['connection' => $db, 'clientid' => $case['client'] ?? 7]);
    if ($result['sent'] !== $case['sent']) throw new RuntimeException($case['name'].': incorrect send status: '.json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE));
    if (isset($case['blocked']) && ($result['blocked'] ?? false) !== $case['blocked']) throw new RuntimeException($case['name'].': incorrect protection status');
    $results[] = ['name' => $case['name'], 'result' => $result, 'message_id' => $message['emailmessageId']];
}
echo json_encode(['version' => PHPMailer\PHPMailer\PHPMailer::VERSION, 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
