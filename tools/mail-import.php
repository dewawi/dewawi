<?php

// Local operator tool for mailbox setup and import of explicitly named .eml files. No network mail access.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
require_once $root . '/library/DEEC/UpdateMaintenance.php';
error_reporting(E_ALL & ~E_DEPRECATED);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	if (preg_match('/^Mail_(Model|Service)_(\w+)$/D', $class, $parts)) {
		$path = $root . '/application/modules/mail/' . strtolower($parts[1]) . 's/' . $parts[2] . '.php';
		if (is_file($path)) require_once $path;
	}
});
const MAIL_IMPORT_HELP = <<<'TEXT'
Local mailbox administration and synthetic/explicit .eml import (see docs/mail-inbox.md).
Connection (all commands): --socket=/private/mysql.sock --database=name --db-user=name; password in DEWAWI_MAIL_DB_PASSWORD.
  mailbox-add --client=ID --actor=USERID --name=TEXT --address=EMAIL
  grant|revoke --client=ID --actor=USERID --mailbox=ID --member=USERID
  list --client=ID
  import --client=ID --actor=USERID --mailbox=ID --file=/path/message.eml [--file=...] (at most 100 files)
Output is JSON with identifiers and status codes only; message content is never printed.

TEXT;
try {
	$command = $argv[1] ?? '';
	if (in_array($command, ['', '--help', 'help'], true)) { echo MAIL_IMPORT_HELP; exit($command === '' ? 1 : 0); }
	if (!in_array($command, ['mailbox-add', 'grant', 'revoke', 'list', 'import'], true)) throw new InvalidArgumentException('Unknown command; see --help');
	$args = ['file' => []];
	foreach (array_slice($argv, 2) as $argument) {
		if (!preg_match('/^--(socket|database|db-user|client|actor|mailbox|member|name|address|file)=(.+)$/sD', $argument, $match)) throw new InvalidArgumentException('Invalid argument; see --help');
		if ($match[1] === 'file') { $args['file'][] = $match[2]; continue; }
		if (isset($args[$match[1]])) throw new InvalidArgumentException('Repeated argument: ' . $match[1]);
		$args[$match[1]] = $match[2];
	}
	$required = ['socket', 'database', 'db-user', 'client'] + ($command === 'list' ? [] : [4 => 'actor']);
	$required = array_merge($required, ['mailbox-add' => ['name', 'address'], 'grant' => ['mailbox', 'member'], 'revoke' => ['mailbox', 'member'], 'list' => [], 'import' => ['mailbox']][$command]);
	foreach ($required as $name) if (!isset($args[$name]) || $args[$name] === '') throw new InvalidArgumentException('Missing --' . $name);
	foreach (['client', 'actor', 'mailbox', 'member'] as $name) if (isset($args[$name]) && (!preg_match('/^[1-9][0-9]{0,9}$/D', $args[$name]) || (int)$args[$name] > 2147483647)) throw new InvalidArgumentException('Invalid --' . $name);
	if (!str_starts_with($args['socket'], '/') || !preg_match('/^[A-Za-z0-9_]+$/D', $args['database'])) throw new InvalidArgumentException('Invalid database selection');
	if ($command === 'import' && (!$args['file'] || count($args['file']) > 100)) throw new InvalidArgumentException('Import requires 1 to 100 --file arguments');

	DEEC_UpdateMaintenance::protectInstallation($root);
	define('BASE_PATH', $root);
	$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $args['socket'], 'username' => $args['db-user'], 'password' => getenv('DEWAWI_MAIL_DB_PASSWORD') ?: '', 'dbname' => $args['database'], 'charset' => 'utf8mb4']);
	$clientId = (int)$args['client'];
	if (!$db->fetchOne('SELECT id FROM client WHERE id = ? AND deleted = 0', [$clientId])) throw new DomainException('Tenant unavailable');
	$actor = (int)($args['actor'] ?? 0);
	if ($command !== 'list' && !$db->fetchOne('SELECT id FROM user WHERE id = ? AND activated = 1 AND deleted = 0', [$actor])) throw new DomainException('Actor unavailable');
	$now = date('Y-m-d H:i:s');
	$result = [];
	switch ($command) {
		case 'mailbox-add':
			$address = strtolower(trim($args['address']));
			$name = trim($args['name']);
			if (!DEEC_Filter::isValidEmail($address) || strlen($address) > 254 || $name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name)) throw new InvalidArgumentException('Invalid mailbox name or address');
			$db->insert('mailbox', ['clientid' => $clientId, 'name' => $name, 'address' => $address, 'created' => $now, 'createdby' => $actor]);
			$result = ['mailbox' => (int)$db->lastInsertId()];
			$db->insert('mailboxlog', ['clientid' => $clientId, 'mailboxid' => $result['mailbox'], 'action' => 'created', 'userid' => null, 'actor' => $actor, 'created' => gmdate('Y-m-d H:i:s')]);
			break;
		case 'grant':
		case 'revoke':
			$mailbox = (int)$args['mailbox'];
			$member = (int)$args['member'];
			if (!$db->fetchOne('SELECT id FROM mailbox WHERE clientid = ? AND id = ? AND deleted = 0', [$clientId, $mailbox])) throw new DomainException('Mailbox unavailable in this tenant');
			if ($command === 'grant') {
				// Membership requires an active account that may select this tenant itself, not a parent/child sharing path.
				if (!$db->fetchOne('SELECT id FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0', [$member, $clientId])) throw new DomainException('Member must be an active user of this tenant');
				$changed = $db->query('INSERT IGNORE INTO mailboxuser (clientid, mailboxid, userid, created, createdby) VALUES (?, ?, ?, ?, ?)', [$clientId, $mailbox, $member, $now, $actor])->rowCount();
			} else {
				$changed = $db->delete('mailboxuser', ['clientid = ?' => $clientId, 'mailboxid = ?' => $mailbox, 'userid = ?' => $member]);
			}
			// Membership changes appear in the mailbox history like those made in the interface.
			if ($changed) $db->insert('mailboxlog', ['clientid' => $clientId, 'mailboxid' => $mailbox, 'action' => $command === 'revoke' ? 'member_removed' : ($member === $actor ? 'member_self_added' : 'member_added'), 'userid' => $member, 'actor' => $actor, 'created' => gmdate('Y-m-d H:i:s')]);
			$result = ['mailbox' => $mailbox, 'member' => $member, 'access' => $command === 'grant'];
			break;
		case 'list':
			foreach ($db->fetchAll('SELECT b.id, b.name, b.address, GROUP_CONCAT(mu.userid ORDER BY mu.userid) AS members FROM mailbox b LEFT JOIN mailboxuser mu ON mu.clientid = b.clientid AND mu.mailboxid = b.id WHERE b.clientid = ? AND b.deleted = 0 GROUP BY b.id ORDER BY b.id', [$clientId]) as $row) {
				$result[] = ['mailbox' => (int)$row['id'], 'name' => $row['name'], 'address' => $row['address'], 'members' => $row['members'] === null ? [] : array_map('intval', explode(',', $row['members']))];
			}
			break;
		case 'import':
			$service = new Mail_Service_Import($db, $actor);
			foreach ($args['file'] as $file) {
				try {
					if (!preg_match('/\.eml$/iD', $file) || is_link($file) || !is_file($file) || !is_readable($file)) throw new InvalidArgumentException('MAIL_FILE_INVALID');
					if (filesize($file) > DEEC_Mail_Parser::MAX_SIZE) throw new InvalidArgumentException('MAIL_TOO_LARGE');
					$raw = file_get_contents($file);
					if (!is_string($raw)) throw new InvalidArgumentException('MAIL_FILE_INVALID');
					$result[] = ['file' => basename($file)] + $service->import($clientId, (int)$args['mailbox'], $raw);
				} catch (InvalidArgumentException | RuntimeException $exception) {
					$result[] = ['file' => basename($file), 'error' => preg_match('/^MAIL_[A-Z_]+$/D', $exception->getMessage()) ? $exception->getMessage() : 'MAIL_IMPORT_FAILED'];
				}
			}
			break;
	}
	echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
	exit($command === 'import' && array_filter($result, static fn($row) => isset($row['error'])) ? 2 : 0);
} catch (Throwable $exception) {
	// Generic diagnostics only: no credentials, SQL values or message content.
	fwrite(STDERR, ($exception instanceof InvalidArgumentException || $exception instanceof DomainException ? $exception->getMessage() : 'Mail tool failed (' . get_class($exception) . ')') . "\n");
	exit(1);
}
