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
	// Tables of the CSV and SQL export; only rows of the own client are exported.
	public const TABLES = ['address', 'bankaccount', 'brand', 'campaign', 'category', 'comment', 'contact', 'contactperson', 'country', 'creditnote', 'creditnotepos', 'creditnoteposset', 'currency', 'deliveryorder', 'deliveryorderpos', 'deliveryorderposset', 'deliverytime', 'email', 'emailmessage', 'emailtemplate', 'feedback', 'footer', 'increment', 'internet', 'inventory', 'invoice', 'invoicepos', 'invoiceposset', 'item', 'itemalias', 'itematr', 'itematrcondition', 'itematrconditiontext', 'itematrset', 'itematrtemplate', 'itematrtemplateline', 'itematrtitletext', 'itemlifecyclelog', 'itemlist', 'itemopt', 'itemoptset', 'itemprice', 'itemrelation', 'itemtext', 'itemsupplier', 'manufacturer', 'media', 'menu', 'menuitem', 'page', 'paymentmethod', 'permission', 'phone', 'pricelist', 'pricerule', 'pricerulepos', 'process', 'processpos', 'processposset', 'purchaseorder', 'purchaseorderpos', 'purchaseorderposset', 'quote', 'quotepos', 'quoteposset', 'quoterequest', 'quoterequestpos', 'quoterequestposset', 'reminder', 'reminderpos', 'reminderposset', 'salesorder', 'salesorderpos', 'salesorderposset', 'shippingmethod', 'shop', 'shoporder', 'shoporderpos', 'slide', 'slug', 'state', 'supplierterms', 'tag', 'tagentity', 'task', 'taskpos', 'taskposset', 'taxrate', 'template', 'textblock', 'uom', 'usertracking', 'warehouse'];

	// Columns that grant access and therefore never leave the server with an export: SMTP passwords, the secret that
	// signs the unsubscribe links of an address and the tokens of public feedback and checkout pages.
	public const SECRET_COLUMNS = [
		'shop' => DEEC_Mail_Smtp::SECRETS,
		'email' => ['password'],
		'feedback' => ['token'],
		'shoporder' => ['token'],
	];

	// A job that has not gone on for this long counts as abandoned and is removed.
	public const STALE = 86400;
	// A failed job keeps its state (without archive) this long for the export page to report it.
	private const KEEP = 2592000;
	// The background processing counts as set up while its last run started within this time (every minute by cron).
	private const BACKGROUND = 180;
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
	private array $generated = [];

	// $select returns the query of a table, limited to the tenant and to the columns that may be exported (default select()).
	public function __construct($db, string $directory, int $clientId, ?callable $select = null)
	{
		$this->db = $db;
		$this->directory = rtrim($directory, '/') . '/';
		$this->clientId = $clientId;
		$this->select = $select ? Closure::fromCallable($select) : fn(string $table) => self::select($db, $clientId, $table);
	}

	// The exported tables that exist in the database with a tenant column.
	public static function tables($db): array
	{
		return array_values(array_filter($db->listTables(), fn($table) => in_array($table, self::TABLES, true) && array_key_exists('clientid', $db->describeTable($table))));
	}

	// The tenant's rows of an exported table without its secret columns.
	public static function select($db, int $clientId, string $table): Zend_Db_Select
	{
		if (!in_array($table, self::TABLES, true)) throw new InvalidArgumentException('Table is not exported');
		$columns = $db->describeTable($table);
		$select = $db->select()->from($table, array_values(array_diff(array_keys($columns), self::SECRET_COLUMNS[$table] ?? [])))->where('clientid = ?', $clientId);
		// Messages written in the mail module are private to their author (and Bcc never leaves DEWAWI): not exported.
		if ($table === 'emailmessage') $select->where("COALESCE(module, '') <> 'mail'");
		if (array_key_exists('id', $columns)) $select->order('id ASC');
		return $select;
	}

	// Marks a run of the background processing (application/cli/database-export.php) in the export directory $exports.
	public static function beat(string $exports): bool
	{
		return @touch(rtrim($exports, '/') . '/.background');
	}

	// Whether the background processing continues exports without an open export page.
	public static function background(string $exports): bool
	{
		$file = rtrim($exports, '/') . '/.background';
		clearstatcache(true, $file);
		$time = is_file($file) && !is_link($file) ? filemtime($file) : false;
		return $time !== false && $time >= time() - self::BACKGROUND;
	}

	/**
	 * $selection names the single table of a table export (it becomes part of the file name); null exports all $tables.
	 * $user is the administrator who starts the export: the background processing continues it only while they
	 * administer the tenant.
	 */
	public function start(string $type, array $tables, ?string $selection = null, ?int $user = null): string
	{
		if (!in_array($type, ['csv', 'sql'], true)) throw new InvalidArgumentException('Invalid export type');
		if (!$tables || array_filter($tables, fn($table) => !in_array($table, self::TABLES, true)) || !$this->validSelection($selection, $tables)) throw new InvalidArgumentException('Invalid export table');
		$id = bin2hex(random_bytes(16));
		$path = $this->path($id);
		if (!@mkdir($path, 0700)) throw new RuntimeException('Export staging is unavailable', DEEC_Export_Zip::WRITE_FAILED);
		$this->save($path, ['type' => $type, 'selection' => $selection, 'user' => $user, 'clientid' => $this->clientId, 'started' => time(), 'updated' => time(), 'status' => 'running',
			'error' => null, 'tables' => array_values($tables), 'table' => 0, 'entry' => false, 'last' => null, 'header' => false, 'rows' => 0, 'attempts' => 0, 'zip' => null]);
		return $id;
	}

	// The jobs that go on (running, or complete and waiting to be published), least recently continued first.
	public function pending(): array
	{
		$jobs = [];
		foreach ($this->directories() as $id => $path) if (($state = $this->load($path)) && $state['status'] !== 'failed') $jobs[] = ['id' => $id] + $state;
		usort($jobs, fn($a, $b) => $a['updated'] <=> $b['updated']);
		return $jobs;
	}

	/**
	 * Clears up without the export page: a running job without a step for STALE loses its archive at once and keeps its
	 * state, so that the export page still reports it; a failed job that was not reported within KEEP and a job directory
	 * without state (cut off while it was removed) are removed. Jobs another request works on are left alone. Returns
	 * the number of jobs ended or removed.
	 */
	public function clean(): int
	{
		$count = 0;
		foreach ($this->directories() as $path) {
			// Read before the lock, which may create the lock file and so renew the directory.
			$modified = (int)@filemtime($path);
			$lock = $this->lock($path);
			if (!$lock) continue;
			try {
				$state = $this->load($path);
				$age = time() - ($state['updated'] ?? $modified);
				if (!$state && $age > self::STALE || $state && $state['status'] === 'failed' && $age > self::KEEP) $this->remove($path);
				elseif ($state && $state['status'] === 'running' && $age > self::STALE) $this->fail($path, $state, 'abandoned');
				else continue;
				$count++;
			} finally { $this->unlock($lock); }
		}
		return $count;
	}

	// Ends a running job with $error, unless another request works on it; its archive is removed at once.
	public function stop(string $id, string $error): void
	{
		if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !($path = $this->directories()[$id] ?? null) || !($lock = $this->lock($path))) return;
		try {
			$state = $this->load($path);
			if ($state && $state['status'] === 'running') $this->fail($path, $state, $error);
		} finally { $this->unlock($lock); }
	}

	// The jobs of the tenant, oldest first. Failed and abandoned jobs are returned once and removed with their files.
	public function jobs(): array
	{
		$jobs = [];
		foreach ($this->directories() as $id => $path) {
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
		if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !($path = $this->directories()[$id] ?? null)) return ['status' => 'missing'];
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
		// Read before the unbuffered query, which allows no other query while it runs.
		$generated = $state['type'] === 'sql' ? $this->generated($table) : [];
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
						$this->append($buffer, array_diff_key($row, $generated), $state);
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

	// Generated (virtual or stored) columns of a table: the database computes them and refuses a given value, so the SQL
	// statements leave them out. The CSV keeps them as data.
	private function generated(string $table): array
	{
		if (!isset($this->generated[$table])) {
			$this->generated[$table] = array_flip($this->db->fetchCol("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND EXTRA LIKE '%GENERATED%'", [$table]));
		}
		return $this->generated[$table];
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

	// The job directories of the tenant by id: directories in the export directory itself, never a link to elsewhere.
	private function directories(): array
	{
		$base = realpath($this->directory);
		$jobs = [];
		foreach ($base === false ? [] : (glob($base . '/.export-*', GLOB_ONLYDIR) ?: []) as $directory) {
			if (preg_match('/^\.export-([a-f0-9]{32})$/D', basename($directory), $match) && !is_link($directory) && realpath($directory) === $directory) $jobs[$match[1]] = $this->path($match[1]);
		}
		return $jobs;
	}

	private function load(string $path): ?array
	{
		$content = @file_get_contents($path . 'state.json');
		$state = $content === false ? null : json_decode($content, true);
		if (!is_array($state)) return null;
		// The state is read from the file system: only exported tables, counters in range and the archive's own fields.
		$state += ['selection' => null, 'user' => null];
		$tables = $state['tables'] ?? null;
		$count = fn($value) => is_int($value) && $value >= 0;
		if (($state['clientid'] ?? null) !== $this->clientId || !in_array($state['type'] ?? null, ['csv', 'sql'], true) || !in_array($state['status'] ?? null, ['running', 'publish', 'failed'], true)
			|| !is_array($tables) || !$tables || !array_is_list($tables) || array_filter($tables, fn($table) => !in_array($table, self::TABLES, true)) || count(array_unique($tables)) !== count($tables)
			|| !$count($state['table'] ?? null) || $state['table'] > count($tables) || !is_bool($state['entry'] ?? null) || !is_bool($state['header'] ?? null)
			|| !(($state['last'] ?? null) === null || $count($state['last'])) || !$count($state['rows'] ?? null) || !$count($state['attempts'] ?? null)
			|| !$count($state['started'] ?? null) || !$count($state['updated'] ?? null) || !($state['user'] === null || is_int($state['user']) && $state['user'] > 0)
			|| !(($state['error'] ?? null) === null || is_string($state['error'])) || !(($state['zip'] ?? null) === null || $this->validZip($state['zip']))
			|| !$this->validSelection($state['selection'], $tables)) return null;
		return $state;
	}

	// The stored state of the archive writer (DEEC_Export_Zip): offsets, sizes and times as numbers, names as text.
	private function validZip($zip): bool
	{
		$entry = fn($entry, bool $open) => is_array($entry) && is_string($entry['name'] ?? null) && is_int($entry['offset'] ?? null) && $entry['offset'] >= 0 && is_int($entry['time'] ?? null)
			&& is_int($entry['size'] ?? null) && $entry['size'] >= 0 && is_int($entry['compressed'] ?? null) && $entry['compressed'] >= 0
			&& ($open ? ($entry['crc'] ?? null) === null || is_string($entry['crc']) : is_int($entry['crc'] ?? null));
		return is_array($zip) && is_int($zip['offset'] ?? null) && $zip['offset'] >= 0 && is_array($zip['entries'] ?? null) && array_is_list($zip['entries']) && array_key_exists('entry', $zip)
			&& !array_filter($zip['entries'], fn($item) => !$entry($item, false)) && ($zip['entry'] === null || $entry($zip['entry'], true));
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
