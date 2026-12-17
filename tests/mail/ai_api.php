<?php

// Fixture helper of tests/mail/ai_api.py: synthetic shared mailboxes and messages of tenants 1 and 2, work items and
// their stored state, and the own AI access of a tenant through the administrator service (Admin_Service_Ai). A key is
// read from standard input, never from an argument.
require __DIR__ . '/bootstrap.php';

$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$client = (int)($argv[3] ?? 1);
// 1601/1602 edit the mailbox "API" of tenant 1/2, 1603/1604 administrate tenant 1/2.
$editor = $client === 2 ? 1602 : 1601;
$box = (int)$db->fetchOne("SELECT id FROM mailbox WHERE clientid = ? AND name = 'API'", [$client]);
$ai = static function () use ($client): Admin_Service_Ai { mailActor($client === 2 ? 1604 : 1603, $client, 1); return Admin_Service_Ai::current(); };
$revision = static fn() => (int)$db->fetchOne('SELECT revision FROM mailaiaccess WHERE clientid = ?', [$client]);
$refusal = static function (callable $run): string { try { return (string)$run(); } catch (DomainException|RuntimeException $exception) { return $exception->getMessage(); } };
switch ($argv[1] ?? '') {
	case 'setup':
		foreach ([1601 => [1, 0], 1602 => [2, 0], 1603 => [1, 1], 1604 => [2, 1]] as $id => [$tenant, $admin]) {
			$db->insert('user', ['id' => $id, 'name' => 'API user ' . $id, 'password' => 'fixture', 'clientid' => $tenant, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
		}
		foreach ([1 => 1601, 2 => 1602] as $tenant => $user) {
			$db->insert('mailbox', ['clientid' => $tenant, 'name' => 'API', 'address' => "api$tenant@ai.test", 'type' => 'shared', 'aimode' => 'manual', 'created' => $now]);
			$db->insert('mailboxuser', ['clientid' => $tenant, 'mailboxid' => (int)$db->lastInsertId(), 'userid' => $user, 'canwork' => 1, 'created' => $now]);
		}
		break;
	case 'job':
		// One new message of a customer and its requested check.
		$subject = $argv[2];
		$raw = "From: Kundin <kundin-$subject@example.test>\r\nTo: API <api@ai.test>, Kollege <kollege@example.test>\r\nSubject: Anfrage $subject\r\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@example.test>\r\n"
			. "Content-Type: text/plain; charset=utf-8\r\n\r\nBitte senden Sie Preis und Lieferzeit für 2 Pumpen bis Freitag.\r\nTel. 030 1234567\r\n";
		$id = (new Mail_Service_Import($db))->import($client, $box, $raw, ['folder' => 'INBOX'])['id'];
		mailActor($editor, $client);
		echo json_encode(['id' => $id, 'from' => "kundin-$subject@example.test", 'request' => $refusal(fn() => (new Mail_Model_Inbox())->analyse($id, false))]);
		break;
	case 'own':
		// argv: own <limit> <client>; the key on standard input (empty keeps the stored one); enabled.
		$key = trim((string)stream_get_contents(STDIN));
		echo json_encode(['result' => $refusal(fn() => $ai()->save($revision(), $key, true, $argv[2]) ?? 'saved')]);
		break;
	case 'remove':
		echo json_encode(['result' => $refusal(fn() => $ai()->remove($revision(), true) ?? 'removed')]);
		break;
	case 'test':
		// The connection test of the administrator; $argv[2] 'again' keeps the time of the previous test.
		if (($argv[2] ?? '') !== 'again') $db->update('mailaiaccess', ['tested' => null], ['clientid = ?' => $client]);
		echo json_encode(['result' => $refusal(fn() => $ai()->test($revision()))]);
		break;
	case 'page':
		// What the setup page shows (Admin_Service_Ai::state()).
		echo json_encode($ai()->state());
		break;
	case 'earlier':
		// Fixture only: a new message with a waiting check from an earlier version, without an own access.
		$id = (new Mail_Service_Import($db))->import($client, $box, "From: Kundin <kundin@example.test>\r\nTo: API <api@ai.test>\r\nSubject: Früher {$argv[2]}\r\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@example.test>\r\n"
			. "Content-Type: text/plain; charset=utf-8\r\n\r\nBitte um Rückruf.\r\n", ['folder' => 'INBOX'])['id'];
		$db->insert('mailai', ['clientid' => $client, 'mailboxid' => $box, 'mailmessageid' => $id, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$id]), 'origin' => 'manual',
			'requestedby' => $editor, 'state' => 'waiting', 'created' => $now, 'requested' => $now]);
		echo json_encode(['id' => $id]);
		break;
	case 'foreign':
		// Fixture only: the ciphertext of tenant 2 copied into the entry of this tenant; it opens for tenant 2 only.
		$db->query('UPDATE mailaiaccess a JOIN mailaiaccess b ON b.clientid = 2 SET a.credential = b.credential WHERE a.clientid = ?', [$client]);
		break;
	case 'manual':
		// Fixture only: the administrator releases the mailbox again after the first own entry (mail/mailbox, tested in ai.php).
		$db->update('mailbox', ['aimode' => 'manual'], ['id = ?' => $box]);
		break;
	case 'forget':
		// Fixture only: the tenant without own entry again.
		$db->delete('mailaiaccesslog', ['clientid = ?' => $client]);
		$db->delete('mailaiaccess', ['clientid = ?' => $client]);
		$db->update('mailbox', ['aimode' => 'manual'], ['id = ?' => $box]);
		break;
	case 'state':
		echo json_encode($db->fetchRow('SELECT state, error, detail, attempts, generation, nextattempt, category, summary, model, inputtokens FROM mailai WHERE mailmessageid = ?', [(int)$argv[2]]));
		break;
	case 'clear':
		$db->query('DELETE FROM mailai');
		$db->query('DELETE FROM mailaiusage');
		$db->query('DELETE FROM mailaifailure');
		break;
	case 'dump':
		// Everything stored for AI hints and the mailbox log, to prove that no key and no request was kept.
		echo json_encode([$db->fetchAll('SELECT * FROM mailai'), $db->fetchAll('SELECT * FROM mailaiusage'), $db->fetchAll('SELECT * FROM mailboxlog'), $db->fetchAll('SELECT * FROM mailbox'),
			$db->fetchAll('SELECT * FROM mailaiaccess'), $db->fetchAll('SELECT * FROM mailaiaccesslog')]);
		break;
	default:
		exit(2);
}
