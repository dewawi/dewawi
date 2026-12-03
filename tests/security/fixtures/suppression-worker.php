<?php

// Independent database sessions exercise the same address locks as production senders and writers.
if (PHP_SAPI !== 'cli' || !isset($argv[1], $argv[2], $argv[3], $argv[4]) || !str_starts_with($argv[1], '/tmp/dewawi-suppression-db-')) exit(2);
require_once dirname(__DIR__, 3).'/library/DEEC/Emailsuppression.php';
$db = new PDO('mysql:unix_socket='.$argv[1].';dbname=suppression_audit', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$protection = new DEEC_Emailsuppression($db);
$result = $protection->dispatch(7, (int)$argv[2], ['to' => ['blocked@example.invalid'], 'cc' => [], 'bcc' => []], 'Fixture', 'Fixture', static function () use ($argv): array {
	file_put_contents($argv[3], (string)microtime(true));
	if ($argv[4] === 'hold') usleep(600000);
	file_put_contents($argv[3].'.accepted', (string)microtime(true));
	return ['sent' => true, 'error' => ''];
});
echo json_encode($result);
