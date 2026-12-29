<?php

// Operator import of large manufacturer documents (docs/documents.md, "Large manufacturer documents"), until the upload
// in the browser takes this over. Copy the PDF files into files/import/source/<tenant id>/ of the installation and run,
// as the user of the web server:
//   APPLICATION_ENV=production php application/cli/source-import.php --client=ID --user=ID [--folder=ID] [--case=ID | --title=TEXT [--manufacturer=ID]] NAME.pdf ...
// Each file is stored in the documents of the tenant as an upload of that user would be (private, the same checksum
// stored once); the user must manage the documents. The original stays in the folder. With --case or --title the
// versions go into a processing case of the items, which the background reader (application/cli/source-worker.php)
// reads; --case=ID --status shows how far. Uses configs/database.ini (APPLICATION_ENV, default production) and honors
// update maintenance. No network, no AI.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require_once $root . '/library/DEEC/UpdateMaintenance.php';
ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity): bool {
	if (!(error_reporting() & $severity)) return false;
	throw new RuntimeException('Import runtime error');
});

try {
	$options = ['client' => null, 'user' => null, 'folder' => null, 'case' => null, 'manufacturer' => null, 'title' => null, 'status' => false];
	$names = [];
	foreach (array_slice($argv, 1) as $argument) {
		if ($argument === '--help') {
			echo "Imports PDF files from files/import/source/<tenant id>/ into the documents of the tenant, as the given user (who manages the documents).\n"
				. "Usage: source-import.php --client=ID --user=ID [--folder=ID] [--case=ID | --title=TEXT [--manufacturer=ID]] NAME.pdf ...\n"
				. "       source-import.php --client=ID --user=ID --case=ID --status\n"
				. "With --case or --title the documents are read in the background by application/cli/source-worker.php (every minute from cron).\n"
				. "Output: JSON with result codes, ids and checksums only; never document content or a path. See docs/documents.md.\n";
			exit(0);
		}
		if ($argument === '--status') { $options['status'] = true; continue; }
		if (preg_match('/^--(client|user|folder|case|manufacturer)=([1-9]\d{0,9})$/D', $argument, $match) && $options[$match[1]] === null && (int)$match[2] <= 2147483647) { $options[$match[1]] = (int)$match[2]; continue; }
		if (preg_match('/^--title=(.+)$/Ds', $argument, $match) && $options['title'] === null) { $options['title'] = $match[1]; continue; }
		if (str_starts_with($argument, '-')) throw new InvalidArgumentException('Invalid arguments');
		$names[] = $argument;
	}
	if ($options['client'] === null || $options['user'] === null || ($options['case'] !== null && $options['title'] !== null) || ($options['manufacturer'] !== null && $options['title'] === null)
		|| ($options['status'] ? $options['case'] === null || $names || $options['folder'] !== null : !$names) || count($names) > 100 || count(array_unique($names)) !== count($names)) {
		throw new InvalidArgumentException('Invalid arguments');
	}
	// The reader parses documents of others later on: never as root.
	if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
		fwrite(STDERR, "Source import refused (user). Run it as the user of the web server, not as root.\n");
		exit(1);
	}
	DEEC_UpdateMaintenance::protectInstallation($root);
	define('BASE_PATH', $root);
	define('APPLICATION_PATH', $root . '/application');
	set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
	spl_autoload_register(static function (string $class) use ($root): void {
		$path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php');
		// Models and services of the application and its modules as the application maps them (Application_Service_Documents,
		// Items_Service_Source, Users_Model_DbTable_User for the access of the user, Mail_Service_Text for the text of a file).
		if (!$path && preg_match('/^([A-Z][a-z]+)_(Model|Service)_(\w+)$/D', $class, $parts)) $path = $root . '/application/' . ($parts[1] === 'Application' ? '' : 'modules/' . strtolower($parts[1]) . '/')
			. strtolower($parts[2]) . 's/' . str_replace('_', '/', $parts[3]) . '.php';
		if ($path && is_file($path)) require_once $path;
	});
	// A file is held in memory once to be stored (and once more while its checksum is written).
	$memory = (string)ini_get('memory_limit');
	if ($memory !== '-1' && (int)$memory < 512 && !str_ends_with(strtoupper($memory), 'G')) ini_set('memory_limit', '512M');
	$environment = getenv('APPLICATION_ENV') ?: 'production';
	$config = (new Zend_Config_Ini($root . '/configs/database.ini'))->get($environment);
	if (!$config) throw new RuntimeException('Database configuration missing');
	$params = array_intersect_key($config->resources->db->params->toArray(), array_flip(['host', 'port', 'unix_socket', 'username', 'password', 'dbname']));
	$db = Zend_Db::factory('Pdo_Mysql', $params + ['charset' => 'utf8mb4']);
	Zend_Db_Table::setDefaultAdapter($db);
	// No session: the access of the user is set for this run only (DEEC_Mail_Access::actAs()).
	Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());

	$output = DEEC_Mail_Access::actAs($options['client'], $options['user'], static function () use ($options, $names, $root): array {
		$documents = Application_Service_Documents::home();
		// The documents of the tenant named, for a user who manages them there; a case also needs the item edit right.
		if (!$documents || $documents->clientId() !== $options['client'] || !$documents->manager() || ($options['case'] !== null || $options['title'] !== null) && !Items_Service_Source::allowed()) {
			return ['status' => 'forbidden'];
		}
		$source = new Items_Service_Source();
		if ($options['status']) return ['status' => 'ok', 'case' => $options['case'], 'files' => source_status($source, $options['case'])];
		$directory = realpath($root) . '/files/import/source/' . $options['client'];
		$case = $options['case'];
		$files = [];
		$failed = false;
		foreach ($names as $name) {
			$entry = ['name' => $name];
			$read = source_read($directory, $name);
			if (is_string($read)) {
				$files[] = $entry + ['result' => $read];
				$failed = true;
				continue;
			}
			try {
				$stored = $documents->add($name, 'application/pdf', $read['bytes'], 'pdf', $options['folder']);
			} catch (RuntimeException $exception) {
				$files[] = $entry + ['result' => match ($exception->getMessage()) { 'DOCSTORE_STORAGE' => 'storage', 'DOCSTORE_DATABASE' => 'database', 'DOCSTORE_NOT_FOUND' => 'folder', 'DOCSTORE_DENIED' => 'forbidden', default => 'failed' }];
				$failed = true;
				continue;
			}
			$entry += ['result' => $stored['result'], 'version' => $stored['id'], 'sha256' => hash('sha256', $read['bytes']), 'text' => $stored['status']];
			unset($read);
			if ($case !== null || $options['title'] !== null) {
				// A new case only once a file is stored for it.
				try {
					$case ??= $source->create($options['title'], $options['manufacturer']);
					$entry['file'] = $source->capture($case, $stored['id']);
				} catch (DomainException $exception) {
					$entry['source'] = match ($exception->getMessage()) { 'ITEMS_SOURCE_NOT_FOUND' => 'notfound', 'ITEMS_SOURCE_WITHDRAWN' => 'withdrawn', 'ITEMS_SOURCE_TYPE' => 'type', 'ITEMS_SOURCE_SIZE' => 'size',
						'ITEMS_SOURCE_MANUFACTURER' => 'manufacturer', 'ITEMS_SOURCE_TITLE' => 'title', 'MESSAGES_ACCESS_DENIED' => 'forbidden', default => 'failed' };
					$failed = true;
				}
			}
			$files[] = $entry;
		}
		return ['status' => $failed ? 'incomplete' : 'ok', 'case' => $case, 'files' => $files];
	}) ?? ['status' => 'forbidden'];
	echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
	exit($output['status'] === 'ok' ? 0 : 2);
} catch (Throwable $error) {
	// A fixed category and what to check, never the message of the error, a path or content.
	[$kind, $hint] = match (true) {
		$error instanceof Zend_Db_Exception, $error instanceof PDOException => ['database', 'Check the database connection in configs/database.ini and the schema migration state.'],
		$error instanceof InvalidArgumentException => ['arguments', 'See --help.'],
		$error instanceof Error => ['application', 'A part of the application could not be loaded or run; check that all files of the installed version are present and readable.'],
		default => ['runtime', 'Check that files/import/source and the stored documents are readable and writable for this user.'],
	};
	fwrite(STDERR, "Source import failed ($kind). $hint No internal details emitted.\n");
	exit(1);
}

/**
 * The bytes of a PDF file of the import folder ([bytes]), or the code why it is not taken: path (no plain name of a regular file directly
 * in the folder, or a link anywhere, also a hard link), type (no .pdf name), size (over the limit of the source path), defect (no PDF, or
 * changed while read). The file is only read, never moved or removed.
 */
function source_read(string $directory, string $name): array|string
{
	if (strlen($name) > 255 || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\/\\\\\x00-\x1f\x7f]/', $name) || $name === '.' || $name === '..' || realpath($directory) !== $directory) return 'path';
	if (!preg_match('/\.pdf$/iD', $name)) return 'type';
	$path = $directory . '/' . $name;
	$link = @lstat($path);
	if ($link === false || ($link['mode'] & 0170000) !== 0100000 || $link['nlink'] !== 1 || realpath($path) !== $path) return 'path';
	$handle = @fopen($path, 'rb');
	if (!$handle) return 'path';
	try {
		$stat = fstat($handle);
		if ($stat === false || $stat['dev'] !== $link['dev'] || $stat['ino'] !== $link['ino']) return 'path';
		if ($stat['size'] > Items_Service_Source::limit()) return 'size';
		$bytes = stream_get_contents($handle, Items_Service_Source::limit() + 1);
		if (!is_string($bytes) || strlen($bytes) !== $stat['size'] || !str_starts_with(ltrim(substr($bytes, 0, 1024)), '%PDF-')) return 'defect';
		return ['bytes' => $bytes];
	} finally {
		fclose($handle);
	}
}

// How far the files of a case are read, for the operator: states, pages, ranges and counts, no content.
function source_status(Items_Service_Source $source, int $case): array
{
	$items = new Items_Model_DbTable_Item();
	$files = [];
	foreach ($items->getAdapter()->fetchCol('SELECT id FROM sourcejobfile WHERE clientid = ? AND jobid = ? ORDER BY id', [$items->getClientId(), $case]) as $id) {
		try {
			$result = $source->result((int)$id);
		} catch (DomainException $exception) {
			$files[] = ['file' => (int)$id, 'result' => 'notfound'];
			continue;
		}
		$files[] = ['file' => (int)$id, 'state' => $result['state'], 'error' => $result['error'], 'pages' => $result['pages'], 'read' => $result['read'], 'missing' => $result['missing'],
			'complete' => $result['complete'], 'tables' => count($result['tables'])];
	}
	return $files;
}
