<?php

// Release tooling: writes the frozen fresh-installation reference for one release snapshot.
// Run only through tools/release/snapshot-reference.py, which provides a disposable MariaDB
// instance with an empty database. Existing references are never overwritten.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$args = [];
foreach (array_slice($argv, 1) as $argument) {
    if (!preg_match('/^--(socket|database|version|output)=(.+)$/sD', $argument, $match)) { fwrite(STDERR, "Invalid argument\n"); exit(2); }
    $args[$match[1]] = $match[2];
}
if (count($args) !== 4 || !preg_match('/^(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)$/D', $args['version'])) { fwrite(STDERR, "Usage: --socket= --database= --version=X.Y.Z --output=\n"); exit(2); }
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class): void { if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path; });
require_once $root . '/tools/migrations/Migrator.php';
ini_set('mysqli.default_socket', $args['socket']);
// Import exactly like install/importSQL.php: installer splitter, one mysqli statement at a time.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$con = new mysqli('localhost', 'root', '', $args['database']);
$con->set_charset('utf8mb4');
if ((int)$con->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetch_row()[0] !== 0) { fwrite(STDERR, "Database is not empty\n"); exit(1); }
foreach (['structure.sql', 'data.sql'] as $file) {
    $queries = [];
    PMA_splitSqlFile($queries, file_get_contents($root . '/install/config/' . $file));
    foreach ($queries as $query) if (trim($query['query'] ?? '') !== '') $con->query(trim($query['query']));
}
$con->close();
$db = new Zend_Db_Adapter_Mysqli(['host' => 'localhost', 'username' => 'root', 'password' => '', 'dbname' => $args['database'], 'charset' => 'utf8mb4']);
$catalog = new class($db, $root . '/install/config/migrations') extends DewawiSqlMigrator {
    public function entries(): array { return array_map(static fn($entry) => array_intersect_key($entry, array_flip(['id', 'checksum', 'definition'])), array_values($this->catalog)); }
};
$schema = DewawiSqlMigrator::schema($db);
$rows = [];
foreach (array_keys($schema) as $table) $rows[$table] = (int)$db->fetchOne('SELECT COUNT(*) FROM ' . $db->quoteIdentifier($table));
$reference = [
    'id' => 'snapshot/' . $args['version'],
    'version' => $args['version'],
    'description' => 'Fresh installation from structure.sql and data.sql; covers the listed migrations without executing them.',
    'server' => $db->fetchOne('SELECT VERSION()'),
    'sources' => ['structure.sql' => hash_file('sha256', $root . '/install/config/structure.sql'), 'data.sql' => hash_file('sha256', $root . '/install/config/data.sql')],
    'migrations' => $catalog->entries(),
    'rows' => $rows,
    'tables' => $schema,
];
$json = json_encode($reference, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
// Same layout as baseline-1.1.8.json: scalar lists on one line.
$json = preg_replace_callback('/\[\n(?:\s*(?:"(?:[^"\\\\\n]|\\\\.)*"|null|-?[0-9]+),?\n)+\s*\]/', static fn($m) => '[' . implode(', ', array_map('trim', explode(",\n", trim(substr($m[0], 1, -1))))) . ']', $json);
$file = fopen($args['output'], 'x');
if (!$file || fwrite($file, $json) !== strlen($json)) { fwrite(STDERR, "Reference not written (existing file or write error)\n"); exit(1); }
fclose($file);
echo json_encode(['id' => $reference['id'], 'sha256' => hash('sha256', $json), 'tables' => count($schema), 'migrations' => count($reference['migrations'])]) . "\n";
