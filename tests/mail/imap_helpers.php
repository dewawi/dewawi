<?php

// Shared access to the synthetic IMAP server started by run.py (control port on loopback).
$fixture = json_decode(file_get_contents($work . '/imap-fixture.json'), true);
function imapControl(array $request): array {
	global $fixture;
	$socket = stream_socket_client('tcp://127.0.0.1:' . $fixture['control'], $errno, $error, 5);
	fwrite($socket, json_encode($request) . "\n");
	$response = json_decode(fgets($socket), true);
	fclose($socket);
	return $response;
}
function imapMessage(string $subject, string $body = 'Synthetic body'): string {
	return "From: Sender <sender@mail.test>\r\nTo: inbox@mail.test\r\nSubject: $subject\r\nMessage-ID: <" . md5($subject) . "@mail.test>\r\nDate: Tue, 01 Dec 2026 10:00:00 +0000\r\n\r\n$body\r\n";
}
