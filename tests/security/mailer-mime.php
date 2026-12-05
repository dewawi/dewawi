<?php

if (PHP_SAPI !== 'cli') exit(2);
$root = dirname(__DIR__, 2);
$source = getenv('DEWAWI_MAILER_SOURCE') ?: $root.'/library/PHPMailer';
foreach (['Exception', 'PHPMailer', 'SMTP'] as $file) require_once $source.'/'.$file.'.php';
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
$checks = 0;
function checkMime(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
function fixtureMailer(): PHPMailer {
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->CharSet = 'UTF-8';
    $mail->setFrom('sender@example.invalid', 'Jörg');
    $mail->addAddress('sink@example.invalid');
    $mail->Subject = 'Grüße';
    $mail->Body = 'Synthetic message';
    return $mail;
}
foreach ([null, 1, 3, 5] as $priority) {
    $mail = fixtureMailer(); $mail->Priority = $priority;
    checkMime($mail->preSend(), 'Valid priority prevented MIME generation');
    checkMime($priority === null ? !str_contains($mail->getSentMIMEMessage(), 'X-Priority:') : str_contains($mail->getSentMIMEMessage(), 'X-Priority: '.$priority), 'Valid priority changed');
}
foreach ([0, 6, '3', "3\r\nX-Fixture: invalid"] as $priority) {
    $mail = fixtureMailer(); $mail->Priority = $priority; $mail->preSend();
    checkMime(!str_contains($mail->getSentMIMEMessage(), 'X-Priority:') && !str_contains($mail->getSentMIMEMessage(), 'X-Fixture:'), 'Invalid priority reached headers');
}
foreach (["base64\r\nX-Fixture: invalid", 'unknown'] as $encoding) {
    $mail = fixtureMailer(); $mail->Encoding = $encoding;
    try { $mail->preSend(); throw new RuntimeException('Invalid encoding accepted'); }
    catch (Exception $expected) { checkMime(true, 'Invalid encoding rejected'); }
}
$mail = fixtureMailer(); $mail->Encoding = 'BASE64';
checkMime($mail->preSend(), 'Case-insensitive encoding compatibility lost');
$mail = fixtureMailer();
$mail->isHTML(true); $mail->Body = '<p>Grüße</p><img src="cid:fixture">'; $mail->AltBody = 'Grüße';
$mail->Ical = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nMETHOD:REQUEST\r\nBEGIN:VEVENT\r\nUID:fixture@example.invalid\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$mail->addStringEmbeddedImage('synthetic-image', 'fixture', 'image.png', 'base64', 'image/png');
$mail->addStringAttachment('synthetic-pdf', 'Angebot ä.pdf', 'base64', 'application/pdf');
$mail->preSend(); $mime = $mail->getSentMIMEMessage();
foreach (['multipart/alternative', 'text/plain', 'text/html', 'text/calendar; method=REQUEST', 'Content-ID: <fixture>', 'application/pdf'] as $part) checkMime(str_contains($mime, $part), 'MIME part missing: '.$part);
checkMime(!preg_match('/^Bcc:/mi', $mime), 'BCC exposed in MIME');
checkMime(PHPMailer::setLanguage('en') && $mail->getTranslations()['invalid_address'] !== '', 'Static language API unavailable');
// Exercise encoded filename boundaries independently of DEWAWI's stricter name validator.
$mail = fixtureMailer(); $mail->addStringAttachment('fixture', 'report\\"name.pdf'); $mail->preSend();
checkMime(str_contains($mail->getSentMIMEMessage(), 'filename="'.chr(92).'"name.pdf"'), 'Filename basename or quote escaping changed');
$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
if ($pair === false) throw new RuntimeException('Local stream fixture unavailable');
stream_set_timeout($pair[0], 3);
$smtp = new class($pair[0]) extends \PHPMailer\PHPMailer\SMTP {
    public function __construct($stream) { $this->smtp_conn = $stream; }
};
if (fwrite($pair[1], "220 Begin TLS\r\n250 Unexpected plaintext\r\n") === false) throw new RuntimeException('Local stream writes unavailable');
checkMime(!$smtp->startTLS() && !$smtp->connected(), 'STARTTLS retained an unsafe buffered connection');
checkMime($smtp->getError()['detail'] === 'Unexpected data received before TLS negotiation', 'STARTTLS unread-buffer protection was not applied');
fclose($pair[1]);
echo 'PASS: '.$checks.' PHPMailer '.PHPMailer::VERSION." MIME, encoding, priority, calendar, filename and language checks\n";
