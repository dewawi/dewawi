<?php

// Fixture helper of tests/mail/ai_api.py: synthetic shared mailbox and messages, work items and their stored state.
require __DIR__ . '/bootstrap.php';

$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$box = (int)$db->fetchOne("SELECT id FROM mailbox WHERE clientid = 1 AND name = 'API'");
switch ($argv[1] ?? '') {
	case 'setup':
		$db->insert('user', ['id' => 1601, 'name' => 'API user', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
		$db->insert('mailbox', ['clientid' => 1, 'name' => 'API', 'address' => 'api@ai.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now]);
		$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => (int)$db->lastInsertId(), 'userid' => 1601, 'canwork' => 1, 'created' => $now]);
		break;
	case 'job':
		// One new message of a customer and its requested check.
		$subject = $argv[2];
		$raw = "From: Kundin <kundin-$subject@example.test>\r\nTo: API <api@ai.test>, Kollege <kollege@example.test>\r\nSubject: Anfrage $subject\r\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@example.test>\r\n"
			. "Content-Type: text/plain; charset=utf-8\r\n\r\nBitte senden Sie Preis und Lieferzeit für 2 Pumpen bis Freitag.\r\nTel. 030 1234567\r\n";
		$id = (new Mail_Service_Import($db))->import(1, $box, $raw, ['folder' => 'INBOX'])['id'];
		mailActor(1601, 1);
		(new Mail_Model_Inbox())->analyse($id, false);
		echo json_encode(['id' => $id, 'from' => "kundin-$subject@example.test"]);
		break;
	case 'state':
		echo json_encode($db->fetchRow('SELECT state, error, attempts, generation, nextattempt, category, summary, model, inputtokens FROM mailai WHERE mailmessageid = ?', [(int)$argv[2]]));
		break;
	case 'clear':
		$db->query('DELETE FROM mailai');
		$db->query('DELETE FROM mailaiusage');
		break;
	case 'dump':
		// Everything stored for AI hints and the mailbox log, to prove that no key and no request was kept.
		echo json_encode([$db->fetchAll('SELECT * FROM mailai'), $db->fetchAll('SELECT * FROM mailaiusage'), $db->fetchAll('SELECT * FROM mailboxlog'), $db->fetchAll('SELECT * FROM mailbox')]);
		break;
	default:
		exit(2);
}
