<?php

// The real check of the mail sorting quality with paid calls, for an isolated test installation only (the guide for the
// user: docs/mail-quality-pruefung.md; the method: docs/mail-quality.md, "Real check"). Run from the installation folder:
//   php tests/mail/quality/real.php --mode=prepare --round=1   synthetic tenant, its administrator and the messages of round 1
//   php tests/mail/quality/real.php --mode=plan --round=1      what a check would do; no call
//   php tests/mail/quality/real.php --mode=check --round=1     checks the messages of the round through the regular path
//   php tests/mail/quality/real.php --mode=evaluate --round=1  writes logs/mail-quality-runde-1.json; reads only
//   php tests/mail/quality/real.php --mode=replay --round=1    the stored answers of round 1 through today's local
//                                                              processing, without a call; logs/mail-quality-runde-1-wiederholung-K.json
//   --final (evaluate, from round 2): the held-back cases one by one, only when KO names the round the last one
// Only --mode=check sends messages to the AI provider, and only the synthetic ones of the round, with the key the user
// stored for the synthetic tenant in its settings; it records each answer the provider returns (status, data, usage) in
// logs/mail-quality-rohantworten.jsonl for the stages and the replay. replay builds no provider. No mode reads or shows a key, creates an AI
// access or changes a limit. Every mode judges as of the reference time fixed by round 1.
// Uses configs/database.ini (APPLICATION_ENV, default production) and honors update maintenance.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 3);
require_once $root . '/library/DEEC/UpdateMaintenance.php';
ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity): bool {
	if (!(error_reporting() & $severity)) return false;
	throw new RuntimeException('Runtime error');
});

try {
	[$mode, $round, $final] = [null, null, false];
	foreach (array_slice($argv, 1) as $argument) {
		if (preg_match('/^--mode=(prepare|plan|check|evaluate|replay)$/D', $argument, $match)) $mode = $match[1];
		elseif (preg_match('/^--round=([1-9])$/D', $argument, $match)) $round = (int)$match[1];
		elseif ($argument === '--final') $final = true;
		else throw new InvalidArgumentException('arguments');
	}
	if ($mode === null || $round === null || $final && $mode !== 'evaluate') throw new InvalidArgumentException('arguments');
	DEEC_UpdateMaintenance::protectInstallation($root);
	define('BASE_PATH', $root);
	define('APPLICATION_PATH', $root . '/application');
	set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
	spl_autoload_register(static function (string $class) use ($root): void {
		$path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php');
		if (!$path && preg_match('/^([A-Z][a-z]+)_(Model|Service)_(\w+)$/D', $class, $parts)) $path = $root . '/application/' . ($parts[1] === 'Application' ? '' : 'modules/' . strtolower($parts[1]) . '/')
			. strtolower($parts[2]) . 's/' . str_replace('_', '/', $parts[3]) . '.php';
		if ($path && is_file($path)) require_once $path;
	});
	require_once __DIR__ . '/real-check.php';
	$environment = getenv('APPLICATION_ENV') ?: 'production';
	$config = (new Zend_Config_Ini($root . '/configs/database.ini'))->get($environment);
	if (!$config) throw new RuntimeException('Database configuration missing');
	$params = array_intersect_key($config->resources->db->params->toArray(), array_flip(['host', 'port', 'unix_socket', 'username', 'password', 'dbname']));
	$db = Zend_Db::factory('Pdo_Mysql', $params + ['charset' => 'utf8mb4']);
	Zend_Db_Table::setDefaultAdapter($db);
	Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());

	// A replay builds no provider: any way to one fails here instead of reaching the provider.
	if ($mode === 'replay') Zend_Registry::set(Mail_Service_Ai::PROVIDERS, static function (): never { throw new LogicException('A replay builds no provider.'); });
	if (!is_dir($root . '/logs')) throw new RuntimeException('logs missing');
	$real = new MailQualityReal($db, $root . '/logs');
	$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
	$lines = [];
	if ($mode === 'prepare') {
		$made = $real->prepare($round, $now);
		$lines[] = "Runde $round angelegt: {$made['messages']} Nachrichten ({$made['calibration']} Kalibrierung, {$made['holdout']} Rückhalt) im Mandanten „" . MailQualityReal::COMPANY . '“.';
		$lines[] = 'Bezugszeit aller Runden: ' . $made['reference'];
		if ($made['password'] !== null) {
			$lines[] = 'Anmeldename: ' . MailQualityReal::USERNAME;
			$lines[] = 'Einmaliges Passwort (wird nicht noch einmal angezeigt): ' . $made['password'];
			$lines[] = 'Als Nächstes: mit diesem Konto anmelden und unter Einstellungen › Unternehmen und Benutzer › Künstliche Intelligenz den Schlüssel eintragen.';
		}
	} else {
		$real->open();
		if ($mode === 'plan' || $mode === 'check') {
			$plan = $real->plan($round);
			$lines[] = "Runde $round: {$plan['messages']} Nachrichten ({$plan['calibration']} Kalibrierung, {$plan['holdout']} Rückhalt), davon ungeprüft: {$plan['unchecked']}";
			$lines[] = 'Zugang aktiv: ' . ($plan['active'] ? 'ja' : 'nein');
			$lines[] = "Tageslimit: {$plan['daily']}, heute verbraucht: {$plan['used']}, frei heute: {$plan['free']}";
			$lines[] = "Geplante KI-Aufrufe: {$plan['planned']}";
			$lines[] = "KI-Aufrufe bisher (alle Runden): {$plan['total']}";
		}
		if ($mode === 'check') {
			echo implode("\n", $lines) . "\n";
			$lines = [];
			$state = $real->check($round, Mail_Service_Ai::providers($db));
			$lines[] = "Runde $round: geprüft " . ($state['done'] + $state['failed'] + $state['unclear'] + $state['manual']) . " von {$state['messages']} (fertig {$state['done']}, fehlgeschlagen {$state['failed']}, unklar {$state['unclear']}, offen {$state['open']})"
				. ($state['manual'] ? ", nicht an die KI gegeben: {$state['manual']}" : '');
			$lines[] = "KI-Aufrufe dieser Runde: {$state['calls']}, Eingabe-Tokens: {$state['input']}, Ausgabe-Tokens: {$state['output']}";
			if ($state['halted'] !== null) $lines[] = 'Angehalten: ' . match ($state['halted']) { 'limit' => 'Tageslimit erreicht', 'key' => 'kein aktiver Zugang', 'paused', 'busy' => 'Dienst pausiert oder ausgelastet',
				'stopped' => 'vom Betreiber angehalten', 'waiting' => 'vorübergehender Fehler beim Anbieter', default => 'geändert' } . '. Ungeprüfte Nachrichten später mit demselben Befehl prüfen.';
		} else {
			$report = $mode === 'evaluate' ? $real->evaluate($round, $final) : $real->replay($round);
			$file = "logs/mail-quality-runde-$round" . ($mode === 'replay' ? "-wiederholung-{$report['replay']}" : '') . '.json';
			if (is_link($root . '/' . $file)) throw new DomainException('Die Ergebnisdatei ist ein Verweis; abgebrochen.');
			// Created for the owner only from the start; the messages the import writes keep the usual mask.
			$mask = umask(0077);
			$written = file_put_contents($root . '/' . $file, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", LOCK_EX);
			umask($mask);
			if ($written === false) throw new RuntimeException('not written');
			chmod($root . '/' . $file, 0600);
			$lines[] = "Ergebnis: $file";
			$lines[] = "Runde $round" . ($mode === 'replay' ? " (Wiederholung {$report['replay']} ohne KI)" : '') . ': ' . count(MailQualityReal::keys())
				. " Nachrichten, KI-Aufrufe {$report['calls']}, Eingabe-Tokens {$report['input']}, Ausgabe-Tokens {$report['output']}";
			$lines[] = "Bezugszeit: {$report['reference']}, Stand: {$report['code']['version']} / {$report['code']['sources']}" . ($report['final'] ? ', mit Einzelergebnissen des Rückhalts' : '');
		}
	}
	echo implode("\n", $lines) . "\n";
} catch (Throwable $error) {
	// A fixed category and what to do, never the message of an error, a path, content or a key.
	[$kind, $hint] = match (true) {
		$error instanceof InvalidArgumentException => ['arguments', 'Aufruf: php tests/mail/quality/real.php --mode=prepare|plan|check|evaluate|replay --round=1 (siehe docs/mail-quality-pruefung.md).'],
		$error instanceof DomainException => ['refused', 'Abgelehnt, nichts geändert: ' . $error->getMessage()],
		$error instanceof Zend_Db_Exception, $error instanceof PDOException => ['database', 'Datenbankverbindung in configs/database.ini und den Stand der Datenbank prüfen.'],
		default => ['runtime', 'Bitte die vollständige Ausgabe an KO senden.'],
	};
	fwrite(STDERR, "Echte KI-Prüfung: Fehler ($kind). $hint\n");
	exit(1);
}
