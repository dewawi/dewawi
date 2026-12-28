<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/library/DEEC/UpdateMaintenance.php';
DEEC_UpdateMaintenance::protectInstallation(dirname(__DIR__));

require_once dirname(__DIR__) . '/tests/documents/document-recovery.php';
require_once dirname(__DIR__) . '/library/DEEC/DocumentReview.php';

// A stop with a fixed code: the only text of an error this tool prints.
final class MailSecretCandidatesStop extends RuntimeException {}

/**
 * The database account may only read: SELECT, SHOW VIEW and USAGE, no role (granted or current), proxy, column privilege
 * or grant option; the session and its one transaction are read-only besides.
 */
function mailSecretCandidatesReader(Zend_Db_Adapter_Abstract $db): void
{
	$grants = $db->fetchCol('SHOW GRANTS FOR CURRENT_USER()');
	if (!$grants || $db->fetchOne('SELECT CURRENT_ROLE()') !== null) throw new MailSecretCandidatesStop('grants');
	foreach ($grants as $grant) {
		if (!preg_match('/^GRANT ((?:SELECT|SHOW VIEW|USAGE)(?:, (?:SELECT|SHOW VIEW|USAGE))*) ON (?:\*|`[^`]+`)\.(?:\*|`[^`]+`) TO /', $grant) || str_contains($grant, 'WITH GRANT OPTION')) throw new MailSecretCandidatesStop('grants');
	}
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

$options = getopt('', ['config:', 'environment:', 'base:', 'client:', 'operator-user:', 'report:', 'mailbox:', 'since:', 'limit:', 'after-hint:', 'after-suggestion:', 'help']);
if (isset($options['help'])) {
	echo "Usage: php tools/mail-secret-candidates.php --config=/secure/read-only.ini --base=/path/to/dewawi --client=100 --operator-user=42 --report=/private/reports/new.jsonl [--mailbox=7] [--since='YYYY-MM-DD HH:MM:SS'] [--limit=1000] [--after-hint=0] [--after-suggestion=0]\n"
		. "Read-only: lists the mail AI transfers of one tenant whose content today's rule recognizes as credentials, without any value. See docs/mail-inbox.md.\n";
	exit(0);
}
umask(0077);
$started = microtime(true);
try {
	try {
		$clientId = reviewId($options['client'] ?? null);
		$userId = reviewId($options['operator-user'] ?? null);
	} catch (RuntimeException $exception) { throw new MailSecretCandidatesStop('arguments'); }
	$limit = filter_var($options['limit'] ?? 1000, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
	$afterHint = filter_var($options['after-hint'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
	$afterSuggestion = filter_var($options['after-suggestion'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
	$mailboxId = isset($options['mailbox']) ? filter_var($options['mailbox'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
	$since = $options['since'] ?? null;
	if (!$limit || $afterHint === false || $afterSuggestion === false || $mailboxId === false || $since !== null && (!is_string($since) || ($time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $since)) === false || $time->format('Y-m-d H:i:s') !== $since)) throw new MailSecretCandidatesStop('arguments');
	$report = $options['report'] ?? '';
	try {
		reviewSafePath($report);
		if (file_exists($report) || is_link($report)) throw new MailSecretCandidatesStop('report_exists');
		DEEC_DocumentReview::privateFile($options['config'] ?? '');
		$settings = migrationConfig($options['config'], $options['environment'] ?? 'production');
	} catch (MailSecretCandidatesStop $stop) { throw $stop; } catch (RuntimeException $exception) { throw new MailSecretCandidatesStop('paths'); }
	// Read-only from the first statement on.
	$settings['driver_options'] = [PDO::MYSQL_ATTR_INIT_COMMAND => 'SET SESSION TRANSACTION READ ONLY'];
	try {
		$db = recoveryBoot($settings, $options['base'] ?? '', $clientId, $userId);
		DEEC_DocumentReview::privateDirectory(dirname($report));
	} catch (RuntimeException $exception) { throw new MailSecretCandidatesStop('operator_tenant_or_base'); }
	// The operator administers the tenant: the server operator every tenant, an administrator the own tenant and its children, never the parent.
	if (!array_key_exists($clientId, (new Application_Model_DbTable_Client())->getAdministeredClients())) throw new MailSecretCandidatesStop('operator_tenant_or_base');
	if ($mailboxId !== null && !$db->fetchOne('SELECT 1 FROM mailbox WHERE clientid = ? AND id = ?', [$clientId, $mailboxId])) throw new MailSecretCandidatesStop('mailbox');
	mailSecretCandidatesReader($db);
	$db->query('SET TRANSACTION READ ONLY');
	$db->beginTransaction();
	try {
		$candidates = new Mail_Service_SecretCandidates($db, $clientId);
		$hints = $candidates->hints($afterHint, $limit, $mailboxId, $since);
		$suggestions = $candidates->suggestions($afterSuggestion, $limit, $mailboxId, $since);
	} finally { $db->rollBack(); $db->closeConnection(); }
	$summary = ['rule' => Mail_Service_SecretCandidates::RULE, 'tool' => substr(hash('sha256', file_get_contents(__FILE__) . file_get_contents(dirname(__DIR__) . '/application/modules/mail/services/SecretCandidates.php')), 0, 16),
		'clientid' => $clientId, 'operator' => $userId, 'mailbox' => $mailboxId, 'since' => $since, 'seconds' => (int)ceil(microtime(true) - $started)]
		+ $candidates->summary() + ['complete' => $hints['complete'] && $suggestions['complete'], 'next_hint' => $hints['next'], 'next_suggestion' => $suggestions['next']];
	$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
	$lines = array_map(static fn(array $entry) => json_encode($entry, $flags), array_merge($hints['entries'], $suggestions['entries']));
	$lines[] = json_encode(['kind' => 'summary', 'summary' => $summary], $flags);
	try { reviewWrite($report, implode("\n", $lines) . "\n"); } catch (RuntimeException $exception) { throw new MailSecretCandidatesStop('report'); }
	unset($summary['mailbox'], $summary['since']);
	echo json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
	exit($summary['complete'] ? 0 : 3);
} catch (Throwable $error) {
	fwrite(STDERR, 'Mail secret candidates stopped: ' . ($error instanceof MailSecretCandidatesStop ? $error->getMessage() : 'failed') . ". No report was written.\n");
	exit(2);
}
