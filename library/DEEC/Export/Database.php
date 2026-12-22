<?php

/**
 * The CSV or SQL database export of a tenant (admin/export) as a job in bounded steps, so that neither memory nor one
 * request has to hold the whole export. A step reads the rows of a table after the last exported id (one unbuffered query
 * of at most ROWS rows at a time, one row in memory) and appends them deflated to the archive (DEEC_Export_Zip). Each job
 * lives in its own hidden directory .export-<id> of the tenant's export directory together with its state; a step that
 * was cut off continues from the last stored state. The finished archive is checked and linked into the export directory
 * without overwriting anything. Once the archive is complete (status publish) it is never written again: a step that was
 * cut off around the link finds the published file by its inode instead of linking it a second time.
 * See docs/export-database.md.
 */
class DEEC_Export_Database
{
	// A job that has not gone on for this long counts as abandoned and is removed.
	public const STALE = 86400;
	private const ROWS = 1000;
	private const BUFFER = 1048576;
	// Steps that ended without storing their result (killed request, exhausted memory) before the job is given up.
	private const ATTEMPTS = 3;
	// The state goes first: a job cut off while it is removed has no state left and is never continued.
	private const FILES = ['state.json', 'state.json.tmp', 'export.zip', 'lock'];

	private $db;
	private string $directory;
	private int $clientId;
	private Closure $select;
	private array $keysets = [];

	// $select returns the query of a table, limited to the tenant and to the columns that may be exported.
	public function __construct($db, string $directory, int $clientId, callable $select)
	{
		$this->db = $db;
		$this->directory = rtrim($directory, '/') . '/';
		$this->clientId = $clientId;
		$this->select = Closure::fromCallable($select);
	}

	// $selection names the single table of a table export (it becomes part of the file name); null exports all $tables.
	public function start(string $type, array $tables, ?string $selection = null): string
	{
		if (!in_array($type, ['csv', 'sql'], true)) throw new InvalidArgumentException('Invalid export type');
		if (!$this->validSelection($selection, $tables)) throw new InvalidArgumentException('Invalid export table');
		$id = bin2hex(random_bytes(16));
		$path = $this->path($id);
		if (!@mkdir($path, 0700)) throw new RuntimeException('Export staging is unavailable', DEEC_Export_Zip::WRITE_FAILED);
		$this->save($path, ['type' => $type, 'selection' => $selection, 'clientid' => $this->clientId, 'started' => time(), 'updated' => time(), 'status' => 'running', 'error' => null,
			'tables' => array_values($tables), 'table' => 0, 'entry' => false, 'last' => null, 'header' => false, 'rows' => 0, 'attempts' => 0, 'zip' => null]);
		return $id;
	}

	// The jobs of the tenant, oldest first. Failed and abandoned jobs are returned once and removed with their files.
	public function jobs(): array
	{
		$jobs = [];
		foreach (glob($this->directory . '.export-*', GLOB_ONLYDIR) ?: [] as $directory) {
			$id = substr(basename($directory), 8);
			if (!preg_match('/^[a-f0-9]{32}$/D', $id)) continue;
			$path = $this->path($id);
			$lock = $this->lock($path);
			$state = $this->load($path);
			if (!$lock) {
				if ($state) $jobs[] = ['id' => $id] + $state;
				continue;
			}
			try {
				$abandoned = ($state['updated'] ?? filemtime($path)) < time() - self::STALE;
				// A complete archive only waits to be linked and is not given up.
				if ($state && ($state['status'] === 'publish' || $state['status'] === 'running' && !$abandoned)) $jobs[] = ['id' => $id] + $state;
				elseif ($state || $abandoned) {
					if ($state) $jobs[] = ['id' => $id, 'status' => 'failed', 'error' => $state['error'] ?? 'abandoned'] + $state;
					$this->remove($path);
				}
			} finally { $this->unlock($lock); }
		}
		usort($jobs, fn($a, $b) => $a['started'] <=> $b['started']);
		return $jobs;
	}

	/**
	 * Continues the job for about $seconds and returns its state: status running, done (with the published file), failed
	 * (with error storage or failed), busy (another request is working on it) or missing. A complete archive (status
	 * publish) is published in the same call.
	 */
	public function run(string $id, float $seconds): array
	{
		$deadline = microtime(true) + $seconds;
		if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !is_dir($path = $this->path($id))) return ['status' => 'missing'];
		$lock = $this->lock($path, $deadline);
		if (!$lock) return ['status' => 'busy'];
		try {
			$state = $this->load($path);
			if (!$state) return ['status' => 'missing'];
			if ($state['status'] === 'failed') return $state;
			if ($state['attempts'] >= self::ATTEMPTS) return $this->fail($path, $state, 'failed');
			$state['attempts']++;
			try {
				$this->save($path, $state);
				if ($state['status'] === 'running') $state = $this->step($path, $state, $deadline);
				if ($state['status'] === 'publish') $state = ['status' => 'done', 'file' => $this->publish($path, $state)] + $state;
			}
			catch (Throwable $exception) {
				$own = in_array(get_class($exception), [RuntimeException::class, LogicException::class], true);
				error_log('Database export failed: job=' . $id . ' type=' . $state['type'] . ' table=' . ($state['tables'][$state['table']] ?? '-') . ' class=' . get_class($exception)
					. ' code=' . $exception->getCode() . ($own ? ' message=' . $exception->getMessage() : ''));
				return $this->fail($path, $state, $exception->getCode() === DEEC_Export_Zip::WRITE_FAILED ? 'storage' : 'failed');
			}
			if ($state['status'] === 'done') $this->remove($path);
			return $state;
		} finally { $this->unlock($lock); }
	}

	private function step(string $path, array $state, float $deadline): array
	{
		$zip = new DEEC_Export_Zip($path . 'export.zip', $state['zip']);
		$tables = $state['tables'];
		while ($state['table'] < count($tables)) {
			$table = $tables[$state['table']];
			if (!$state['entry']) {
				$zip->begin('export_' . $table . '.' . $state['type']);
				$state = ['entry' => true, 'last' => null, 'header' => false] + $state;
			}
			if (!$this->rows($zip, $table, $state, $deadline)) break;
			$zip->end();
			$state = ['table' => $state['table'] + 1, 'entry' => false] + $state;
			if (microtime(true) >= $deadline) break;
		}
		// A complete archive is stored as such before it is published and never written again.
		$complete = $state['table'] === count($tables);
		$state = ['attempts' => 0, 'updated' => time(), 'status' => $complete ? 'publish' : 'running', 'zip' => $complete ? $zip->finish() : $zip->pause()] + $state;
		$this->save($path, $state);
		return $state;
	}

	// Appends the table's rows after the last exported one until the deadline; true once the table is complete.
	private function rows(DEEC_Export_Zip $zip, string $table, array &$state, float $deadline): bool
	{
		$keyset = $this->keyset($table);
		$buffer = fopen('php://memory', 'w+b');
		$connection = $this->db->getConnection();
		$buffered = $connection->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
		$stopped = false;
		try {
			do {
				$select = ($this->select)($table);
				if ($keyset) {
					if ($state['last'] !== null) $select->where('id > ?', $state['last']);
					$select->reset(Zend_Db_Select::ORDER)->order('id ASC')->limit(self::ROWS);
				}
				$count = 0;
				$connection->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
				$statement = $this->db->query($select);
				try {
					while ($row = $statement->fetch(Zend_Db::FETCH_ASSOC)) {
						$this->append($buffer, $row, $state);
						if (ftell($buffer) >= self::BUFFER) $this->drain($zip, $buffer);
						$state['rows']++;
						$count++;
						if ($keyset) {
							$state['last'] = (int)$row['id'];
							if ($stopped = microtime(true) >= $deadline) break;
						}
					}
				} finally {
					$statement->closeCursor();
					$connection->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
				}
			} while (!$stopped && $keyset && $count === self::ROWS && microtime(true) < $deadline);
			$this->drain($zip, $buffer);
			return !$stopped && (!$keyset || $count < self::ROWS);
		} finally {
			$connection->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
			fclose($buffer);
		}
	}

	// The rows of tables with the primary key id are read in id order after the last exported id, all others at once.
	private function keyset(string $table): bool
	{
		if (!isset($this->keysets[$table])) {
			$columns = $this->db->describeTable($table);
			$this->keysets[$table] = array_keys(array_filter($columns, fn($column) => !empty($column['PRIMARY']))) === ['id'];
		}
		return $this->keysets[$table];
	}

	private function append($buffer, array $row, array &$state): void
	{
		// RFC 4180 (a quote is doubled, a backslash is an ordinary character) and a byte order mark for spreadsheets.
		if ($state['type'] === 'csv') {
			if (!$state['header']) {
				fwrite($buffer, "\xEF\xBB\xBF");
				fputcsv($buffer, array_keys($row), ';', '"', '');
				$state['header'] = true;
			}
			fputcsv($buffer, array_map([self::class, 'value'], array_values($row)), ';', '"', '');
			return;
		}
		$columns = $values = [];
		foreach ($row as $column => $value) {
			$columns[] = $this->db->quoteIdentifier($column);
			$values[] = $value === null ? 'NULL' : $this->db->quote((string)$value);
		}
		fwrite($buffer, 'INSERT INTO ' . $this->db->quoteIdentifier($state['tables'][$state['table']]) . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ");\n");
	}

	// A CSV value; a text that a spreadsheet would run as a formula keeps it from doing so (DEEC_List::neutralizeFormula()).
	public static function value($value): string
	{
		if ($value === null) return '';
		if ($value instanceof DateTime) return $value->format('Y-m-d H:i:s');
		if (is_bool($value)) return $value ? '1' : '0';
		return DEEC_List::neutralizeFormula(trim((string)$value));
	}

	private function drain(DEEC_Export_Zip $zip, $buffer): void
	{
		rewind($buffer);
		$zip->write(stream_get_contents($buffer));
		ftruncate($buffer, 0);
		rewind($buffer);
	}

	/**
	 * Checks the archive against the state and links it into the export directory under a name that is still free. An
	 * archive with a second link was published by a step that was cut off afterwards: its published name is returned.
	 */
	private function publish(string $path, array $state): string
	{
		$archive = @stat($path . 'export.zip');
		if (!$archive) throw new RuntimeException('Export archive is missing');
		if ($archive['nlink'] > 1) {
			foreach (glob($this->directory . 'export-*.zip') ?: [] as $file) {
				$published = @stat($file);
				if ($published && $published['ino'] === $archive['ino'] && $published['dev'] === $archive['dev'] && !is_link($file)) return basename($file);
			}
			throw new RuntimeException('Export archive is linked outside the export directory');
		}
		$zip = new ZipArchive();
		if ($zip->open($path . 'export.zip', ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) throw new RuntimeException('Export archive is invalid');
		try {
			$entries = $state['zip']['entries'];
			if ($zip->numFiles !== count($state['tables']) || count($entries) !== count($state['tables'])) throw new RuntimeException('Export archive is incomplete');
			foreach ($state['tables'] as $index => $table) {
				$stat = $zip->statIndex($index);
				if (!$stat || $stat['name'] !== 'export_' . $table . '.' . $state['type'] || $stat['size'] !== $entries[$index]['size'] || $stat['crc'] !== $entries[$index]['crc']) throw new RuntimeException('Export archive entry differs');
			}
		} finally { $zip->close(); }
		$base = 'export-' . date('Ymd-His');
		for ($number = 1; $number <= 100; $number++) {
			$name = $base . ($number > 1 ? '-' . $number : '') . ($state['selection'] !== null ? '-' . $state['selection'] : '') . '-' . $state['type'] . '.zip';
			if (@link($path . 'export.zip', $this->directory . $name)) return $name;
			if (!file_exists($this->directory . $name)) break;
		}
		throw new RuntimeException('Export could not be published', DEEC_Export_Zip::WRITE_FAILED);
	}

	// Keeps the failed job without its archive until the export page has shown the error.
	private function fail(string $path, array $state, string $error): array
	{
		$state = ['status' => 'failed', 'error' => $error, 'zip' => null, 'updated' => time()] + $state;
		if (is_file($path . 'export.zip')) @unlink($path . 'export.zip');
		try { $this->save($path, $state); }
		catch (RuntimeException $exception) { $this->remove($path); }
		return $state;
	}

	private function path(string $id): string
	{
		return $this->directory . '.export-' . $id . '/';
	}

	private function load(string $path): ?array
	{
		$content = @file_get_contents($path . 'state.json');
		$state = $content === false ? null : json_decode($content, true);
		if (!is_array($state) || ($state['clientid'] ?? null) !== $this->clientId || !in_array($state['type'] ?? null, ['csv', 'sql'], true)
			|| !in_array($state['status'] ?? null, ['running', 'publish', 'failed'], true) || !is_array($state['tables'] ?? null) || !is_int($state['table'] ?? null)
			|| !$this->validSelection($state['selection'] ?? null, $state['tables'])) return null;
		return $state + ['selection' => null];
	}

	// A table export names its only table with a plain identifier, so the name is safe in the file name.
	private function validSelection($selection, array $tables): bool
	{
		return $selection === null || is_string($selection) && preg_match('/^[a-z0-9_]+$/D', $selection) && $tables === [$selection];
	}

	private function save(string $path, array $state): void
	{
		$content = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		if (@file_put_contents($path . 'state.json.tmp', $content) !== strlen($content) || !@rename($path . 'state.json.tmp', $path . 'state.json')) {
			throw new RuntimeException('Export state could not be written', DEEC_Export_Zip::WRITE_FAILED);
		}
	}

	// The lock of a job, waiting until $until for it; null while another request holds it.
	private function lock(string $path, ?float $until = null)
	{
		$handle = @fopen($path . 'lock', 'c');
		if (!$handle) return null;
		while (!flock($handle, LOCK_EX | LOCK_NB)) {
			if ($until === null || microtime(true) >= $until) {
				fclose($handle);
				return null;
			}
			usleep(200000);
		}
		return $handle;
	}

	private function unlock($handle): void
	{
		flock($handle, LOCK_UN);
		fclose($handle);
	}

	// Removes the job's own files and directory; anything else in it is left in place.
	private function remove(string $path): void
	{
		foreach (self::FILES as $file) if (is_file($path . $file) && !is_link($path . $file)) @unlink($path . $file);
		@rmdir($path);
	}
}
