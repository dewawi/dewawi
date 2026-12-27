<?php

// Run with: python3 tests/install/import-db.py (isolated MariaDB, no existing databases).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!isset($argv[1], $argv[2])) { echo "SKIP: run python3 tests/install/import-db.py\n"; exit; }
$work = realpath($argv[2]);
if (!$work || !str_starts_with($work, '/tmp/dewawi-install-db-') || $argv[1] !== $work . '/mysql.sock') {
    throw new RuntimeException('Only isolated test sockets are accepted');
}
$root = dirname(__DIR__, 2);
ini_set('mysqli.default_socket', $argv[1]);
putenv('APPLICATION_ENV=production');
ini_set('error_log', $work . '/php-error.log');
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class): void { if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path; });
require_once $root . '/tools/migrations/Migrator.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('localhost', 'root', '');
$db->set_charset('utf8mb4');
mkdir($work . '/install/config', 0700, true);
mkdir($work . '/install/templates', 0700);
foreach (['importSQL.php', 'helper.php', 'templates/importSQL.php', 'database.php', 'templates/database.php', 'done.php', 'templates/done.php', 'config/config.php', 'config/database_template.ini'] as $file) {
    copy($root . '/install/' . $file, $work . '/install/' . $file);
}
symlink($root . '/install/SqlSplitter.php', $work . '/install/SqlSplitter.php');
foreach (['library', 'languages', 'tools'] as $directory) {
    symlink($root . '/' . $directory, $work . '/' . $directory);
}
symlink($root . '/install/config/migrations', $work . '/install/config/migrations');
ini_set('pdo_mysql.default_socket', $argv[1]);

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

function checkCheckoutTokenSchema(mysqli $db, string $context): void {
    $column = $db->query("SHOW COLUMNS FROM shoporder LIKE 'token'")->fetch_assoc();
    check($column && strtolower($column['Type']) === 'char(64)' && $column['Null'] === 'YES' && $column['Default'] === null, $context . ' checkout token column differs from the official structure');
    $columns = array_column($db->query('SHOW COLUMNS FROM shoporder')->fetch_all(MYSQLI_ASSOC), 'Field');
    $tokenPosition = array_search('token', $columns, true);
    $orderPosition = array_search('orderid', $columns, true);
    check($tokenPosition !== false && $orderPosition !== false && $tokenPosition === $orderPosition + 1, $context . ' checkout token column is not located after the order ID');

    $index = $db->query("SELECT NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shoporder' AND INDEX_NAME = 'clientid_shopid_token' ORDER BY SEQ_IN_INDEX")->fetch_all(MYSQLI_ASSOC);
    $expected = [['clientid', null], ['shopid', 64], ['token', null]];
    check(count($index) === count($expected), $context . ' checkout token unique index has the wrong column count');
    foreach ($expected as $position => [$name, $prefix]) {
        $actual = $index[$position];
        check((int)$actual['NON_UNIQUE'] === 0 && (int)$actual['SEQ_IN_INDEX'] === $position + 1 && $actual['COLUMN_NAME'] === $name && ($actual['SUB_PART'] === null ? null : (int)$actual['SUB_PART']) === $prefix, $context . ' checkout token unique index differs from the official structure');
    }
}

// The database step keeps only the hash of the administrator password chosen during installation.
const ADMIN_PASSWORD = 'Isolated installer administrator 1';
$adminHash = password_hash(ADMIN_PASSWORD, PASSWORD_DEFAULT);

function importFixture(string $database, string $structure, string $data, ?array $session = null): array {
    global $db, $work, $adminHash;
    $db->query('CREATE DATABASE `' . $database . '`');
    $db->select_db($database);
    file_put_contents($work . '/install/config/structure.sql', $structure);
    file_put_contents($work . '/install/config/data.sql', $data);
    $_SESSION = $session ?? ['db_host' => 'localhost', 'db_user' => 'root', 'db_pass' => '', 'db_name' => $database, 'installer_admin_hash' => $adminHash];
    ob_start();
    include $work . '/install/importSQL.php';
    return [$errors, $goToNextStep, ob_get_clean()];
}

[$errors, $next, $html] = importFixture('install_success', file_get_contents($root . '/install/config/structure.sql'), file_get_contents($root . '/install/config/data.sql'));
check(!$errors && $next && str_contains($html, 'Data import succeeded!'), 'Full installation failed: ' . implode('; ', $errors));
// The administrator account has the chosen password, never the default from data.sql.
$adminStored = $db->query("SELECT password FROM user WHERE id = 1 AND username = 'admin'")->fetch_row()[0];
check(password_verify(ADMIN_PASSWORD, $adminStored) && !password_verify('admin', $adminStored) && $adminStored !== md5('admin'), 'Installation kept the default administrator password');
check(($_SESSION['installer_imported'] ?? null) === true && !isset($_SESSION['installer_admin_hash']), 'Installer session kept the administrator password hash after the import');
check(str_contains(file_get_contents($root . '/install/config/data.sql'), "'" . md5('admin') . "'"), 'data.sql changed; it must stay the release initial data');
check((int)$db->query('SELECT COUNT(*) FROM client')->fetch_row()[0] === 1, 'Installation data was not imported');
check($db->query('SELECT GROUP_CONCAT(title ORDER BY id) FROM uom WHERE `default` = 1 AND deleted = 0')->fetch_row()[0] === 'Stück', 'Fresh installation did not select Stück as the only default UOM');
check($db->query("SHOW COLUMNS FROM address LIKE 'street'")->fetch_assoc()['Type'] === 'text', 'Street type changed');
check($db->query("SHOW INDEX FROM address WHERE Column_name = 'street'")->num_rows === 0, 'Street index still exists');
check((int)$db->query("SELECT COUNT(*) FROM information_schema.STATISTICS s JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = s.TABLE_SCHEMA AND c.TABLE_NAME = s.TABLE_NAME AND c.COLUMN_NAME = s.COLUMN_NAME WHERE s.TABLE_SCHEMA = DATABASE() AND c.DATA_TYPE IN ('tinytext', 'text', 'mediumtext', 'longtext', 'tinyblob', 'blob', 'mediumblob', 'longblob') AND s.SUB_PART IS NULL AND s.INDEX_TYPE <> 'FULLTEXT'")->fetch_row()[0] === 0, 'Unprefixed TEXT/BLOB index remains');
check($db->query("SHOW COLUMNS FROM slugredirect LIKE 'path'")->fetch_assoc()['Type'] === 'varchar(2048)', 'Fresh installation has no full redirect path storage');
check($db->query("SHOW COLUMNS FROM slugredirect LIKE 'status'")->fetch_assoc()['Default'] === 'redirect', 'Fresh installation has no redirect response status default');
check((int)$db->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'slugredirect' AND index_name = 'clientid_shopid_pathhash' AND non_unique = 0")->fetch_row()[0] === 3, 'Fresh installation redirect uniqueness is not tenant- and shop-scoped');
checkCheckoutTokenSchema($db, 'Fresh installation');
$orderSnapshotColumns = ['snapshot', 'customername', 'email', 'currency', 'taxes', 'grosstotal', 'status', 'salesorderid', 'salesclientid'];
$orderSnapshotSchema = [];
foreach ($orderSnapshotColumns as $column) {
    $orderSnapshotSchema[$column] = $db->query("SHOW COLUMNS FROM shoporder LIKE '$column'")->fetch_assoc();
    check($orderSnapshotSchema[$column]['Null'] === 'YES' && $orderSnapshotSchema[$column]['Default'] === null, 'Historical order values are not nullable: ' . $column);
}
check($db->query("SHOW TABLES LIKE 'shoporderhistory'")->num_rows === 1, 'Order status history missing');

$albisShopColumns = ['albisenabled', 'albisenvironment', 'albisthreshold', 'albisproductgroup', 'albiscontracttype', 'albispaymentmode', 'albisfeenet'];
$albisSchema = [];
foreach ($albisShopColumns as $column) {
    $albisSchema[$column] = $db->query("SHOW COLUMNS FROM shop LIKE '$column'")->fetch_assoc();
    check($albisSchema[$column] !== null, 'Fresh installation is missing ALBIS field ' . $column);
}
check($albisSchema['albisenabled']['Default'] === '0' && $albisSchema['albisenvironment']['Default'] === 'test', 'ALBIS is not disabled by default');
check($albisSchema['albisthreshold']['Default'] === '5000.00' && $albisSchema['albisproductgroup']['Default'] === '23' && $albisSchema['albiscontracttype']['Default'] === '1' && $albisSchema['albispaymentmode']['Default'] === '2', 'ALBIS defaults changed');
check($albisSchema['albisfeenet']['Default'] === null, 'An unconfirmed processing fee is assumed to be zero');
$albisItemSchema = $db->query("SHOW COLUMNS FROM item LIKE 'albiseligible'")->fetch_assoc();
check($albisItemSchema['Default'] === '0', 'Existing products become finance eligible automatically');

check(json_decode($db->query('SELECT calendar FROM permission WHERE userid = 1')->fetch_row()[0], true) === ['index' => ['add', 'edit', 'view', 'delete']], 'Fresh installation calendar permissions are missing');

// The newest release snapshot covers the published catalog. The sources of that release record it as contained, never as
// executed; sources with transitions of the next version are a development schema and receive no history at all.
$released = array_reduce(array_map(static fn($file) => basename($file, '.json'), glob($root . '/tools/migrations/snapshots/*.json')), static fn($max, $v) => $max === null || version_compare($v, $max) > 0 ? $v : $max);
$currentIds = array_map(static fn($entry) => $entry['id'], json_decode(file_get_contents($root . '/tools/migrations/snapshots/' . $released . '.json'), true)['migrations']);
$catalog = json_decode(file_get_contents($root . '/install/config/migrations/registry.json'), true)['transitions'];
$allIds = array_merge(...array_map(static fn($t) => array_map(static fn($e) => $t['from'] . '-' . $t['to'] . '/' . $e['file'], $t['migrations']), $catalog));
check(array_slice($allIds, 0, count($currentIds)) === $currentIds, 'Release ' . $released . ' reference is no prefix of the catalog');
$development = array_slice($allIds, count($currentIds));
$historyOf = static fn(string $database) => $db->query("SHOW TABLES FROM `$database` LIKE 'dewawi_schema_migration'")->num_rows ? $db->query("SELECT migration_id, status, statement_number, started_at, completed_at, error_code FROM `$database`.dewawi_schema_migration ORDER BY migration_id")->fetch_all(MYSQLI_ASSOC) : [];
$checkSnapshotRows = static function (array $rows) { foreach ($rows as $row) check($row['status'] === 'completed' && (int)$row['statement_number'] === 0 && $row['error_code'] === null && $row['started_at'] === $rows[0]['started_at'] && $row['completed_at'] === $row['started_at'], 'Snapshot history row is not a single contained registration: ' . $row['migration_id']); };
if ($development) {
    check($historyOf('install_success') === [], 'Development sources received an invented history: ' . json_encode($historyOf('install_success')));
    $publishedSource = static fn(string $file): string => (string)shell_exec('git -C ' . escapeshellarg($root) . ' show ' . escapeshellarg($released . ':install/config/' . $file));
    [$errors, $next, $html] = importFixture('install_published', $publishedSource('structure.sql'), $publishedSource('data.sql'));
    check(!$errors && $next, 'Installation of the ' . $released . ' release sources failed: ' . implode('; ', $errors));
    $db->select_db('install_success');
}
$currentRows = $historyOf($development ? 'install_published' : 'install_success');
check(array_column($currentRows, 'migration_id') === array_merge($currentIds, ['baseline/1.1.8', 'snapshot/' . $released]), 'Release sources did not register the ' . $released . ' snapshot history: ' . json_encode(array_column($currentRows, 'migration_id')));
$checkSnapshotRows($currentRows);
check($db->query("SHOW COLUMNS FROM permission LIKE 'mail'")->num_rows === 1 && $db->query('SELECT mail FROM permission WHERE userid = 1')->fetch_row()[0] === null, 'Fresh development installation grants mail setup permission');

// Release snapshot: the installer records covered migrations of the published 1.1.9 sources as contained, never as executed.
$release = static fn(string $file): string => (string)shell_exec('git -C ' . escapeshellarg($root) . ' show 1.1.9:install/config/' . $file);
[$errors, $next, $html] = importFixture('install_release', $release('structure.sql'), $release('data.sql'));
check(!$errors && $next, 'Release installation failed: ' . implode('; ', $errors));
check(password_verify(ADMIN_PASSWORD, $db->query('SELECT password FROM user WHERE id = 1')->fetch_row()[0]), 'Release installation kept the default administrator password');
$snapshotId = 'snapshot/1.1.9';
$historyRows = $db->query('SELECT migration_id, status, statement_number, started_at, completed_at, error_code FROM dewawi_schema_migration ORDER BY migration_id')->fetch_all(MYSQLI_ASSOC);
$catalogIds = array_map(static fn($entry) => $entry['id'], json_decode(file_get_contents($root . '/tools/migrations/snapshots/1.1.9.json'), true)['migrations']);
check(array_column($historyRows, 'migration_id') === array_merge($catalogIds, ['baseline/1.1.8', $snapshotId]), 'Fresh installation did not register the release snapshot history: ' . json_encode(array_column($historyRows, 'migration_id')));
foreach ($historyRows as $row) check($row['status'] === 'completed' && (int)$row['statement_number'] === 0 && $row['error_code'] === null && $row['started_at'] === $historyRows[0]['started_at'] && $row['completed_at'] === $row['started_at'], 'Snapshot history row is not a single contained registration: ' . $row['migration_id']);
$snapshotDb = static function (string $database) use ($argv): Zend_Db_Adapter_Mysqli {
    return new Zend_Db_Adapter_Mysqli(['host' => 'localhost', 'username' => 'root', 'password' => '', 'dbname' => $database, 'charset' => 'utf8mb4']);
};
$inspector = static fn(string $database) => new DewawiSqlMigrator($snapshotDb($database), $root . '/install/config/migrations');
$later = array_slice($allIds, count($catalogIds));
$report = $inspector('install_release')->inspect();
check($report['baseline'] === 'completed' && $report['pending'] === count($later) && $report['snapshot'] === $snapshotId && $report['issues'] === [] && count(array_filter($report['migrations'], static fn($m) => $m['status'] === 'completed' && $m['origin'] === 'snapshot')) === count($catalogIds) + 1, 'Update inspection does not show a complete snapshot installation: ' . json_encode($report));
$current = $inspector($development ? 'install_published' : 'install_success')->inspect();
check($current['baseline'] === 'completed' && $current['pending'] === count($development) && $current['snapshot'] === 'snapshot/' . $released && $current['issues'] === [], 'Update inspection does not show a complete ' . $released . ' installation: ' . json_encode($current));
if ($development) {
    $published = $inspector('install_published');
    check($published->locked(static fn() => $published->plan())['pending'] === $development, 'A ' . $released . ' installation does not plan exactly the development migrations');
    $unreleased = $inspector('install_success')->inspect();
    check($unreleased['snapshot'] === null && !array_filter($unreleased['migrations'], static fn($m) => $m['status'] === 'completed'), 'Development sources are reported with an inferred history: ' . json_encode($unreleased));
}
$migrator = $inspector('install_release');
check($migrator->locked(static fn() => $migrator->plan())['pending'] === $later, 'Snapshot installation does not plan exactly the later migrations');
try { $migrator->locked(static fn() => $migrator->initializeSnapshot($snapshotId)); check(false, 'Snapshot registered twice'); } catch (DewawiMigrationException $e) { check($e->getMessage() === 'snapshot_requires_fresh_installation', 'Repeated snapshot registration: ' . $e->getMessage()); }

// The installer never imports into a database that already contains tables.
$db->query('CREATE DATABASE install_not_empty');
$db->query('CREATE TABLE install_not_empty.existing (id INT)');
[$errors, $next, $html] = (static function () use ($root) {
    global $db, $work;
    $db->select_db('install_not_empty');
    file_put_contents($work . '/install/config/structure.sql', file_get_contents($root . '/install/config/structure.sql'));
    file_put_contents($work . '/install/config/data.sql', file_get_contents($root . '/install/config/data.sql'));
    $_SESSION = ['db_host' => 'localhost', 'db_user' => 'root', 'db_pass' => '', 'db_name' => 'install_not_empty', 'installer_admin_hash' => $GLOBALS['adminHash']];
    ob_start();
    include $work . '/install/importSQL.php';
    return [$errors, $goToNextStep, ob_get_clean()];
})();
check(!$next && count($errors) === 1 && str_contains($errors[0], 'already contains tables') && $db->query("SHOW TABLES FROM install_not_empty")->num_rows === 1, 'Installer imported into a non-empty database');

// Servers whose default collations would create a different schema are rejected before any import.
check(installerPlatformSupported($db), 'The isolated test server is not accepted as a supported platform');
$platform = static fn(array $row) => installerPlatformSupported(new class($row) extends mysqli {
    public function __construct(private array $row) {}
    #[\ReturnTypeWillChange]
    public function query(string $query, int $mode = MYSQLI_STORE_RESULT) { return new class($this->row) { public function __construct(private array $row) {} public function fetch_row(): array { return $this->row; } }; }
});
check($platform(['10.5.27-MariaDB', 'utf8_general_ci', 'utf8mb4_general_ci']) && $platform(['11.4.5-MariaDB-log', 'utf8mb3_general_ci', 'utf8mb4_general_ci']), 'Supported MariaDB defaults rejected');
foreach ([['11.8.2-MariaDB', 'utf8mb3_uca1400_ai_ci', 'utf8mb4_uca1400_ai_ci'], ['11.4.5-MariaDB', 'utf8mb3_general_ci', 'utf8mb4_unicode_ci'], ['8.0.40', 'utf8mb3_general_ci', 'utf8mb4_0900_ai_ci'], ['5.7.44', 'utf8_general_ci', 'utf8mb4_general_ci']] as $row) {
    check(!$platform($row), 'Unsupported platform accepted: ' . implode(' ', $row));
}

// Verification stops before any history write on schema, data or history deviations.
$freshCopy = static function (string $name) use ($release): void {
    global $db, $work;
    [$errors] = importFixture($name, $release('structure.sql'), $release('data.sql'));
    check(!$errors, 'Fresh copy failed: ' . implode('; ', $errors));
    $db->query('DROP TABLE dewawi_schema_migration');
};
$expectSnapshotFailure = static function (string $database, string $expected) use ($inspector, $snapshotId): void {
    global $db;
    $migrator = $inspector($database);
    try { $migrator->locked(static fn() => $migrator->initializeSnapshot($snapshotId)); check(false, 'Snapshot accepted for ' . $database); }
    catch (DewawiMigrationException $e) { check(str_starts_with($e->getMessage(), $expected), $database . ' stopped with ' . $e->getMessage()); }
    check((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . $database . "' AND TABLE_NAME = 'dewawi_schema_migration'")->fetch_row()[0] === 0, $database . ' wrote history after a failed verification');
};
$freshCopy('snapshot_schema');
$db->query('ALTER TABLE shop ADD COLUMN unexpected INT NULL');
$expectSnapshotFailure('snapshot_schema', 'snapshot_schema_mismatch: shop');
$freshCopy('snapshot_missing_table');
$db->query('DROP TABLE mailattachment');
$expectSnapshotFailure('snapshot_missing_table', 'snapshot_schema_mismatch: mailattachment');
$freshCopy('snapshot_data');
$db->query('DELETE FROM uom ORDER BY id DESC LIMIT 1');
$expectSnapshotFailure('snapshot_data', 'snapshot_data_mismatch');
$freshCopy('snapshot_system_update');
$db->query('CREATE TABLE dewawi_system_update (id INT) ENGINE=InnoDB');
$expectSnapshotFailure('snapshot_system_update', 'snapshot_requires_fresh_installation');

// Recorded snapshot history is validated as a whole.
$tamper = static function (string $sql, string $label) use ($inspector): void {
    global $db;
    $db->select_db('install_release');
    $db->query('CREATE TABLE history_backup AS SELECT * FROM dewawi_schema_migration');
    $db->query($sql);
    $report = $inspector('install_release')->inspect();
    check(array_intersect(['invalid_history', 'checksum'], $report['issues']) && $report['pending'] === null, $label . ' accepted: ' . json_encode($report['issues']));
    $db->query('DELETE FROM dewawi_schema_migration');
    $db->query('INSERT INTO dewawi_schema_migration SELECT * FROM history_backup');
    $db->query('DROP TABLE history_backup');
};
$tamper("DELETE FROM dewawi_schema_migration WHERE migration_id = '1.1.8-1.1.9/004-contact-geocoding.sql'", 'Missing covered migration');
$tamper("UPDATE dewawi_schema_migration SET statement_number = 1 WHERE migration_id = '1.1.8-1.1.9/002-shop-shipping-tax.sql'", 'Covered migration recorded as executed');
$tamper("UPDATE dewawi_schema_migration SET checksum = REPEAT('0', 64) WHERE migration_id = 'snapshot/1.1.9'", 'Changed snapshot reference');
$tamper("UPDATE dewawi_schema_migration SET completed_at = completed_at + INTERVAL 1 SECOND WHERE migration_id = '1.1.8-1.1.9/007-mail-inbox.sql'", 'Separately completed covered migration');
$tamper("UPDATE dewawi_schema_migration SET migration_id = 'snapshot/9.9.9' WHERE migration_id = 'snapshot/1.1.9'", 'Unknown snapshot');
check($inspector('install_release')->inspect()['issues'] === [], 'Restored snapshot history is valid');

// A reference that no longer covers the catalog fails closed for matching release sources and recorded history.
$changed = $work . '/changed-catalog';
mkdir($changed . '/migrations/1.1.8-1.1.9', 0777, true);
foreach (['structure.sql', 'data.sql'] as $file) file_put_contents($changed . '/' . $file, $release($file));
$registry = json_decode(file_get_contents($root . '/install/config/migrations/registry.json'), true);
$registry['transitions'] = [$registry['transitions'][0]];
$last = array_pop($registry['transitions'][0]['migrations']);
foreach ($registry['transitions'][0]['migrations'] as $entry) copy($root . '/install/config/migrations/1.1.8-1.1.9/' . $entry['file'], $changed . '/migrations/1.1.8-1.1.9/' . $entry['file']);
file_put_contents($changed . '/migrations/registry.json', json_encode($registry));
$changedMigrator = new DewawiSqlMigrator($snapshotDb('install_release'), $changed . '/migrations');
try { $changedMigrator->snapshotForSources(); check(false, 'Unusable snapshot reference accepted for release sources'); }
catch (DewawiMigrationException $e) { check($e->getMessage() === 'invalid_snapshot_reference: ' . $snapshotId, 'Unusable reference: ' . $e->getMessage()); }
check(in_array('invalid_history', $changedMigrator->inspect()['issues'], true), 'Recorded snapshot accepted against a changed catalog');
check($inspector('install_release')->inspect()['issues'] === [], 'Unchanged catalog no longer validates the snapshot installation');

// A release without SQL changes keeps the sources of the release before it, so several references match: the highest version
// is the release installed, whatever the file order and also where the names sort differently (1.1.10 before 1.1.9), and any
// unusable matching reference still stops the installation.
$twice = $work . '/twice-catalog';
mkdir($twice);
foreach (['structure.sql', 'data.sql'] as $file) file_put_contents($twice . '/' . $file, $release($file));
shell_exec('cp -r ' . escapeshellarg($root . '/install/config/migrations') . ' ' . escapeshellarg($twice . '/migrations'));
$twin = json_decode(file_get_contents($root . '/tools/migrations/snapshots/1.1.9.json'), true);
foreach (['1.1.10', '1.1.1', 'candidate'] as $version) file_put_contents($twice . '/' . $version . '.json', json_encode(['id' => 'snapshot/' . $version, 'version' => $version] + $twin));
$matching = static function (array $added) use ($snapshotDb, $twice): string {
    $migrator = new class($snapshotDb('install_release'), $twice . '/migrations', $added, $twice) extends DewawiSqlMigrator {
        public function __construct(Zend_Db_Adapter_Abstract $db, string $root, array $added, string $files)
        {
            parent::__construct($db, $root);
            foreach ($added as [$version, $usable, $first]) {
                $file = $files . '/' . $version . '.json';
                $entry = ['snapshot/' . $version => ['checksum' => hash_file('sha256', $file), 'file' => $file, 'covers' => $usable ? $this->snapshots['snapshot/1.1.9']['covers'] : null]];
                $this->snapshots = $first ? $entry + $this->snapshots : $this->snapshots + $entry;
            }
        }
    };
    try { return (string)$migrator->snapshotForSources(); } catch (DewawiMigrationException $e) { return $e->getMessage(); }
};
check($matching([]) === 'snapshot/1.1.9', 'One matching reference: ' . $matching([]));
check($matching([['1.1.10', true, true]]) === 'snapshot/1.1.10' && $matching([['1.1.10', true, false]]) === 'snapshot/1.1.10', 'The highest matching reference is not chosen in every order: ' . $matching([['1.1.10', true, true]]) . ', ' . $matching([['1.1.10', true, false]]));
check($matching([['1.1.10', true, false], ['1.1.1', true, true]]) === 'snapshot/1.1.10', 'A lower matching reference was chosen');
check($matching([['1.1.10', false, false]]) === 'invalid_snapshot_reference: snapshot/1.1.10', 'Unusable higher matching reference accepted: ' . $matching([['1.1.10', false, false]]));
check($matching([['1.1.10', true, false], ['1.1.1', false, false]]) === 'invalid_snapshot_reference: snapshot/1.1.1', 'Unusable lower matching reference skipped: ' . $matching([['1.1.10', true, false], ['1.1.1', false, false]]));
check($matching([['candidate', true, false]]) === 'invalid_snapshot_reference: snapshot/candidate', 'Matching reference without a release version accepted: ' . $matching([['candidate', true, false]]));

$structure = 'CREATE TABLE import_before (id INT);';
$data = 'INSERT INTO import_before VALUES (1);';
foreach (['structure', 'data'] as $file) {
    $invalid = ' INVALID SQL; CREATE TABLE import_after (id INT);';
    [$errors, $next, $html] = importFixture('install_failure_' . $file, $structure . ($file === 'structure' ? $invalid : ''), $data . ($file === 'data' ? $invalid : ''));
    check(count($errors) === 1 && str_contains($errors[0], 'Import failed.'), 'SQL failure did not produce a safe public message');
    check(!str_contains($html, 'SQL Error') && !str_contains($html, '1064') && !str_contains($html, 'INVALID SQL') && !str_contains($html, 'Stack trace') && !str_contains($html, $work), 'Installer exposed technical details');
    $log = file_get_contents($work . '/php-error.log');
    check(str_contains($log, $file . '.sql - Statement 2 - SQL Error 1064') && str_contains($log, 'mysqli_sql_exception') && str_contains($log, 'Stack trace:'), 'SQL error context or trace missing from internal log');
    check(!$next && !str_contains($html, 'Data import succeeded!') && !str_contains($html, 'value="done"') && str_contains($html, 'Retry'), 'Failed import reported success or allowed the next step');
    check($db->query("SHOW TABLES LIKE 'import_after'")->num_rows === 0, 'Import continued after failure');
    check((int)$db->query('SELECT COUNT(*) FROM import_before')->fetch_row()[0] === ($file === 'data' ? 1 : 0), 'Data import ran after a structure failure');
}

// Execute the historical address upgrade on a schema without the later indexes.
$db->query('CREATE DATABASE install_upgrade');
$db->select_db('install_upgrade');
$db->query('CREATE TABLE address (id INT PRIMARY KEY, type VARCHAR(255), department VARCHAR(255), street TEXT, postcode VARCHAR(12), city VARCHAR(255), country VARCHAR(255)) ENGINE=InnoDB');
$db->query("INSERT INTO address VALUES (1, 'billing', NULL, 'First line\nSecond line', '12345', 'City', 'DE')");
$queries = [];
PMA_splitSqlFile($queries, file_get_contents($root . '/install/config/update-1.1.0-1.1.1.sql'));
$upgrades = 0;
foreach ($queries as $query) {
    if (!str_starts_with(trim($query['query']), 'ALTER TABLE `address`')) continue;
    $db->query($query['query']);
    $upgrades++;
}
check($upgrades === 5, 'Historical address upgrade statements were not executed');
check($db->query("SHOW INDEX FROM address WHERE Column_name = 'street'")->num_rows === 0, 'Historical upgrade recreated street index');
check($db->query('SELECT street FROM address WHERE id = 1')->fetch_row()[0] === "First line\nSecond line", 'Historical upgrade changed address data');

// Existing MariaDB installations may have an automatically prefixed street index.
$db->query('ALTER TABLE address ADD INDEX street (street(255))');
check($db->query('SELECT street FROM address WHERE id = 1')->fetch_row()[0] === "First line\nSecond line", 'Existing installation with a street index lost data');

// The current 1.1.8 upgrade adds isolated, tenant- and shop-scoped historical public paths.
$db->query('CREATE DATABASE redirect_upgrade');
$db->select_db('redirect_upgrade');
$db->query('CREATE TABLE slug (id INT PRIMARY KEY, slug VARCHAR(255) NOT NULL) ENGINE=InnoDB');
$db->query("INSERT INTO slug VALUES (1, 'existing-path')");
$redirectQueries = [];
PMA_splitSqlFile($redirectQueries, file_get_contents($root . '/install/config/update-1.1.7-1.1.8.sql'));
$redirectCreateQueries = array_values(array_filter($redirectQueries, static function(array $query): bool {
    return str_starts_with(trim($query['query']), 'CREATE TABLE IF NOT EXISTS `slugredirect`');
}));
check(count($redirectCreateQueries) === 1, 'Current upgrade does not contain exactly one redirect table migration');
foreach ($redirectCreateQueries as $query) $db->query($query['query']);
check($db->query("SHOW TABLES LIKE 'slugredirect'")->num_rows === 1, 'Redirect upgrade did not create its table');
check($db->query("SHOW COLUMNS FROM slugredirect LIKE 'pathhash'")->fetch_assoc()['Type'] === 'char(64)', 'Redirect upgrade path hash has the wrong type');
check($db->query("SHOW COLUMNS FROM slugredirect LIKE 'status'")->fetch_assoc()['Default'] === 'redirect', 'Redirect upgrade status has the wrong default');
check((int)$db->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'slugredirect' AND index_name = 'clientid_shopid_pathhash' AND non_unique = 0")->fetch_row()[0] === 3, 'Redirect upgrade unique index has the wrong scope');
check($db->query('SELECT slug FROM slug WHERE id = 1')->fetch_row()[0] === 'existing-path', 'Redirect upgrade changed an existing slug');
foreach ($redirectCreateQueries as $query) $db->query($query['query']);
check($db->query("SHOW TABLES LIKE 'slugredirect'")->num_rows === 1, 'Repeated redirect upgrade changed the schema unexpectedly');

// A partially applied 1.1.8 upgrade receives the additive status column without changing existing redirects.
$db->query('CREATE DATABASE redirect_partial_upgrade');
$db->select_db('redirect_partial_upgrade');
$db->query("CREATE TABLE slugredirect (id INT AUTO_INCREMENT PRIMARY KEY, shopid INT NOT NULL, path VARCHAR(2048) NOT NULL, pathhash CHAR(64) NOT NULL, module VARCHAR(255) NOT NULL DEFAULT 'shops', controller VARCHAR(255) NOT NULL, entityid INT NOT NULL, clientid INT NOT NULL, created DATETIME NULL, createdby INT NOT NULL DEFAULT 0, modified DATETIME NULL, modifiedby INT NOT NULL DEFAULT 0, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB");
$db->query("INSERT INTO slugredirect (shopid, path, pathhash, controller, entityid, clientid) VALUES (7, 'old-page', SHA2('old-page', 256), 'page', 11, 3)");
$statusQueries = array_values(array_filter($redirectQueries, static function(array $query): bool {
    return str_contains($query['query'], 'dewawi_slugredirect_status');
}));
check(count($statusQueries) === 5, 'Current upgrade does not contain the partial redirect migration remediation');
foreach ($statusQueries as $query) $db->query($query['query']);
check($db->query("SHOW COLUMNS FROM slugredirect LIKE 'status'")->fetch_assoc()['Default'] === 'redirect', 'Partial redirect upgrade did not add the response status');
check($db->query('SELECT status FROM slugredirect WHERE id = 1')->fetch_row()[0] === 'redirect', 'Partial redirect upgrade changed an existing redirect away from HTTP 301');
foreach ($statusQueries as $query) $db->query($query['query']);
check((int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'slugredirect' AND COLUMN_NAME = 'status'")->fetch_row()[0] === 1, 'Repeated partial redirect upgrade duplicated the status column');

// Version 1.1.8 maps explicit contact roles and normalizes inquiry tokens before adding indexes.
$db->query('CREATE DATABASE contact_role_upgrade');
$db->select_db('contact_role_upgrade');
$db->query('CREATE TABLE client LIKE install_success.client');
$db->query('CREATE TABLE email LIKE install_success.email');
$db->query("INSERT INTO email (parentid,email,password,clientid,suppressed,suppressionreason,deleted) VALUES (1,'LEGACY@example.invalid','fixture',7,1,'manual',1)");
$db->query('CREATE TABLE item LIKE install_success.item');
$db->query('ALTER TABLE item DROP COLUMN albiseligible');
$db->query('CREATE TABLE invoice LIKE install_success.invoice');
preg_match('/CREATE TABLE IF NOT EXISTS `calendarevent` .*?;/s', file_get_contents($root . '/install/config/update-1.1.2-1.1.3.sql'), $legacyCalendar);
$db->query($legacyCalendar[0]);
preg_match('/CREATE TABLE IF NOT EXISTS `emailmessage` .*?;/s', file_get_contents($root . '/install/config/structure.sql'), $legacyCalendarMail);
$db->query(preg_replace('/^  `calendar(?:eventid|participantid|generation|sequence|method)`.*\n|^  UNIQUE KEY `calendar_delivery`.*\n/m', '', $legacyCalendarMail[0]));
$db->query("INSERT INTO calendarevent (id, title, start, end, clientid, createdby) VALUES (1, 'Legacy event', '2026-11-16 09:00:00', '2026-11-16 10:00:00', 7, 42)");
$db->query('CREATE TABLE contactperson (id INT PRIMARY KEY, name1 VARCHAR(255) NULL, name2 VARCHAR(255) NULL) ENGINE=InnoDB');
$db->query('CREATE TABLE contact (id INT PRIMARY KEY, type VARCHAR(255), clientid INT NOT NULL, created DATETIME NULL, createdby INT NOT NULL DEFAULT 0, modified DATETIME NULL, modifiedby INT NOT NULL DEFAULT 0, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$db->query('CREATE TABLE shopinquiryform (id INT PRIMARY KEY, shopid INT NOT NULL, clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$db->query('CREATE TABLE shopinquirydata (id INT PRIMARY KEY, formid INT NOT NULL, shopid INT NOT NULL, token VARCHAR(255) NOT NULL, clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$db->query('CREATE TABLE shoporder (id INT PRIMARY KEY, shopid VARCHAR(255) NOT NULL, orderid VARCHAR(255) NOT NULL, clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$db->query('CREATE TABLE shop (id INT PRIMARY KEY, activated TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$db->query('CREATE TABLE shoporderpos LIKE install_success.shoporderpos');
$db->query('ALTER TABLE shoporderpos DROP INDEX clientid_shoporderid, DROP COLUMN shoporderid, DROP COLUMN snapshot');

$db->query('INSERT INTO shop (id, activated) VALUES (1, 1)');
$db->query('CREATE TABLE uom LIKE install_success.uom');
$db->query('CREATE TABLE itemstock (id INT AUTO_INCREMENT PRIMARY KEY, itemid INT NOT NULL, warehouseid INT NOT NULL, quantity DECIMAL(12,4), reserved DECIMAL(12,4), incoming DECIMAL(12,4), clientid INT NOT NULL, UNIQUE KEY (itemid, warehouseid, clientid)) ENGINE=InnoDB');
$db->query('INSERT INTO itemstock (itemid, warehouseid, quantity, reserved, incoming, clientid) VALUES (10, 3, 8, 99, 88, 7)');
$db->query("INSERT INTO uom (id, clientid, ordering, `default`, deleted) VALUES (20, 7, 0, 1, 1), (21, 7, 2, 0, 0), (23, 7, 1, 0, 0), (25, 7, 1, 0, 0), (30, 8, 0, 0, 0), (31, 8, 9, 1, 0), (40, 9, 2, 1, 0), (41, 9, 1, 1, 0), (42, 9, 1, 1, 0), (43, 9, 0, 1, 1), (50, 10, 0, 1, 1), (60, 12, -1, 0, 0), (61, 12, 0, 2, 0)");
$db->query("INSERT INTO contact (id, type, clientid, deleted) VALUES (1, ' customer ', 7, 0), (2, 'supplier', 7, 0), (3, 'customer,supplier', 7, 0), (4, '', 7, 0), (5, 'partner', 7, 1), (6, 'Prospect', 7, 0)");
$db->query("INSERT INTO shopinquirydata (id, formid, shopid, token, clientid, deleted) VALUES (1, 11, 41, 'duplicate-token', 7, 0), (2, 11, 41, 'duplicate-token', 7, 0), (3, 11, 42, 'duplicate-token', 7, 0), (4, 11, 41, 'duplicate-token', 8, 0)");
$db->query("INSERT INTO shoporder (id, shopid, orderid, clientid) VALUES (1, '41', '1000', 7), (2, '41', '1001', 7), (3, '42', '1000', 7), (4, '41', '1000', 8)");
$roleQueries = [];
PMA_splitSqlFile($roleQueries, file_get_contents($root . '/install/config/update-1.1.7-1.1.8.sql'));
foreach ($roleQueries as $query) $db->query($query['query']);
foreach ($albisShopColumns as $column) {
    check($db->query("SHOW COLUMNS FROM shop LIKE '$column'")->fetch_assoc() === $albisSchema[$column], 'ALBIS upgrade differs from installation for ' . $column);
}
check($db->query("SHOW COLUMNS FROM item LIKE 'albiseligible'")->fetch_assoc() === $albisItemSchema, 'ALBIS product eligibility upgrade differs from installation');
check((int)$db->query('SELECT albisenabled FROM shop WHERE id = 1')->fetch_row()[0] === 0, 'ALBIS upgrade enabled an existing shop');

check($db->query('SHOW FULL COLUMNS FROM calendarevent')->fetch_all(MYSQLI_ASSOC) === $db->query('SHOW FULL COLUMNS FROM install_success.calendarevent')->fetch_all(MYSQLI_ASSOC), 'Calendar upgrade and fresh schema differ');
$calendar = $db->query('SELECT * FROM calendarevent WHERE id = 1')->fetch_assoc();
check($calendar['title'] === 'Legacy event' && $calendar['start'] === '2026-11-16 09:00:00' && $calendar['end'] === '2026-11-16 10:00:00' && $calendar['startutc'] === null && $calendar['endutc'] === null && $calendar['visibility'] === 'private' && (int)$calendar['ownerid'] === 42, 'Calendar upgrade changed historical values or exposed legacy events');
check($db->query('SELECT GROUP_CONCAT(id ORDER BY clientid) FROM uom WHERE `default` = 1')->fetch_row()[0] === '23,31,41,60', 'UOM upgrade did not preserve and normalize tenant defaults by ordering and ID');
check((int)$db->query('SELECT COUNT(*) FROM uom WHERE deleted != 0 AND `default` != 0')->fetch_row()[0] === 0, 'UOM upgrade retained a deleted default');
$uoms = $db->query('SELECT * FROM uom ORDER BY id')->fetch_all(MYSQLI_ASSOC);
foreach ($roleQueries as $query) {
    if (str_contains($query['query'], 'UPDATE `uom` AS u')) $db->query($query['query']);
}
check($db->query('SELECT * FROM uom ORDER BY id')->fetch_all(MYSQLI_ASSOC) === $uoms, 'Repeated UOM upgrade changed normalized data');
check((int)$db->query('SELECT COUNT(*) FROM contactrole')->fetch_row()[0] === 4, 'Contact role upgrade mapped ambiguous or empty legacy values');
check($db->query('SELECT GROUP_CONCAT(role ORDER BY role) FROM contactrole')->fetch_row()[0] === 'customer,partner,prospect,supplier', 'Contact role upgrade lost an explicit role code');
check($db->query('SELECT type FROM contact WHERE id = 1')->fetch_row()[0] === ' customer ', 'Contact role upgrade changed contact.type');
check((int)$db->query('SELECT COUNT(*) FROM shopinquirydata')->fetch_row()[0] === 4, 'Inquiry migration deleted an existing duplicate record');
check((int)$db->query('SELECT COUNT(DISTINCT token) FROM shopinquirydata WHERE clientid = 7 AND shopid = 41')->fetch_row()[0] === 2, 'Inquiry migration did not normalize duplicate tokens within one tenant and shop');
check($db->query('SELECT GROUP_CONCAT(token ORDER BY id) FROM shopinquirydata WHERE id IN (3, 4)')->fetch_row()[0] === 'duplicate-token,duplicate-token', 'Inquiry migration changed equal tokens from different shops or tenants');
check((int)$db->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'shopinquirydata' AND index_name = 'clientid_shopid_token' AND non_unique = 0")->fetch_row()[0] === 3, 'Inquiry token unique index is missing or has the wrong columns');
check((int)$db->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'shopinquirydata' AND index_name = 'clientid_shopid_formid_deleted'")->fetch_row()[0] === 4, 'Inquiry data lookup index is missing or has the wrong columns');
check($db->query("SHOW COLUMNS FROM shopinquirydata LIKE 'status'")->fetch_assoc()['Default'] === 'new', 'Inquiry status column is missing or has the wrong default');
check($db->query("SHOW COLUMNS FROM shopinquirydata LIKE 'contactid'")->fetch_assoc()['Null'] === 'YES', 'Inquiry contact relation column is missing or not nullable');
check($db->query("SHOW COLUMNS FROM shopinquirydata LIKE 'quoteid'")->fetch_assoc()['Null'] === 'YES', 'Inquiry quote relation column is missing or not nullable');
check((int)$db->query('SELECT indexable FROM shop WHERE id = 1')->fetch_row()[0] === 1, 'Shop indexing migration disabled an existing website');
check($db->query("SHOW COLUMNS FROM shop LIKE 'indexable'")->fetch_assoc()['Default'] === '0', 'New shops do not default to noindex after migration');
check((int)$db->query("SELECT COUNT(*) FROM shopinquirydata WHERE status = 'new'")->fetch_row()[0] === 4, 'Existing inquiries did not receive the initial processing status');
check((int)$db->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'shopinquirydata' AND index_name = 'clientid_status_shopid_formid_deleted'")->fetch_row()[0] === 5, 'Inquiry management index is missing or has the wrong columns');
check((int)$db->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'shopinquirydata' AND index_name = 'clientid_contactid_deleted'")->fetch_row()[0] === 3, 'Inquiry contact relation index is missing or has the wrong columns');
check((int)$db->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'shopinquirydata' AND index_name = 'clientid_quoteid_deleted'")->fetch_row()[0] === 3, 'Inquiry quote relation index is missing or has the wrong columns');
check((int)$db->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'shopinquiryform' AND index_name = 'clientid_shopid_deleted_id'")->fetch_row()[0] === 4, 'Inquiry form lookup index is missing or has the wrong columns');
check($db->query("SHOW TABLES LIKE 'email_suppression'")->num_rows === 0, 'Historical upgrade contains post-release suppression SQL');
check((int)$db->query("SELECT COUNT(*) FROM email WHERE clientid=7 AND email='LEGACY@example.invalid' AND suppressed=1 AND deleted=1")->fetch_row()[0] === 1, 'Historical upgrade changed legacy suppression evidence');
check((int)$db->query('SELECT COUNT(*) FROM shoporder WHERE token IS NOT NULL AND CHAR_LENGTH(token) = 64')->fetch_row()[0] === 4, 'Checkout migration did not backfill legacy order tokens');
check($db->query("SELECT GROUP_CONCAT(CONCAT(id, ':', orderid) ORDER BY id) FROM shoporder")->fetch_row()[0] === '1:1000,2:1001,3:1000,4:1000', 'Checkout migration changed or removed an existing order');
checkCheckoutTokenSchema($db, 'Upgrade');
foreach ($orderSnapshotColumns as $column) {
    check($db->query("SHOW COLUMNS FROM shoporder LIKE '$column'")->fetch_assoc() === $orderSnapshotSchema[$column], 'Order upgrade differs from installation for ' . $column);
}
check((int)$db->query('SELECT COUNT(*) FROM shoporder WHERE snapshot IS NULL AND status IS NULL AND currency IS NULL AND salesorderid IS NULL')->fetch_row()[0] === 4, 'Order upgrade invented historical data');
check($db->query("SHOW COLUMNS FROM shoporderpos LIKE 'shoporderid'")->fetch_assoc()['Null'] === 'YES', 'Legacy line relation is not nullable');

foreach ($roleQueries as $query) {
    if (str_starts_with(trim($query['query']), 'INSERT IGNORE INTO `contactrole`')) $db->query($query['query']);
}
check((int)$db->query('SELECT COUNT(*) FROM contactrole')->fetch_row()[0] === 4, 'Repeated contact role upgrade created duplicates');
check($db->query("SHOW TABLES LIKE 'stockplanning'")->num_rows === 1, 'Stock planning upgrade did not create its table');
check($db->query("SHOW COLUMNS FROM stockplanning LIKE 'fulfilled'")->fetch_assoc()['Type'] === 'decimal(12,4)', 'Stock planning fulfilled precision is incorrect');
check($db->query('SELECT CONCAT(reserved, ":", incoming) FROM itemstock WHERE id = 1')->fetch_row()[0] === '0.0000:0.0000', 'Legacy planning totals were not normalized');
$db->query("INSERT INTO stockplanning (type, itemid, warehouseid, quantity, fulfilled, planningdate, status, clientid) VALUES ('reservation', 10, 3, 5, 2, '2026-11-01', 'planned', 7), ('incoming', 10, 3, 9, 4, '2026-11-02', 'planned', 7), ('incoming', 10, 3, 20, 0, '2026-11-03', 'cancelled', 7)");
foreach ($roleQueries as $query) {
    if (str_starts_with(trim($query['query']), 'UPDATE `itemstock`')) $db->query($query['query']);
}
check($db->query('SELECT CONCAT(reserved, ":", incoming) FROM itemstock WHERE id = 1')->fetch_row()[0] === '3.0000:5.0000', 'Repeated stock planning upgrade did not derive open totals');

// Compare the current upgrade from the published baseline with the current fresh schema, including indexes and constraints.
$db->query('CREATE DATABASE release_reference');
$db->select_db('release_reference');
$releaseQueries = []; PMA_splitSqlFile($releaseQueries, file_get_contents($root . '/install/config/structure.sql'));
foreach ($releaseQueries as $query) $db->query($query['query']);
$db->query('CREATE DATABASE published_upgrade');
$db->select_db('published_upgrade');
$publishedQueries = [];
PMA_splitSqlFile($publishedQueries, file_get_contents($work . '/structure-1.1.7.sql'));
foreach ($publishedQueries as $query) $db->query($query['query']);
$legacyAddress = $db->query('SHOW CREATE TABLE address')->fetch_assoc()['Create Table'];
preg_match('/^  KEY `street` .*$/m', $legacyAddress, $legacyStreet);
check(count($legacyStreet) === 1, 'Published baseline street index was not inspected');
$legacyStreet = rtrim(trim($legacyStreet[0]), ',');
$db->query("INSERT INTO email (parentid,email,password,clientid,suppressed,suppressionreason,deleted) VALUES (1,'LEGACY@example.invalid','fixture',7,1,'manual',1)");
$historicalQueries = []; PMA_splitSqlFile($historicalQueries, file_get_contents($work . '/update-1.1.7-1.1.8.sql'));
foreach ($historicalQueries as $query) $db->query($query['query']);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class): void {
    if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});
require_once $root . '/tools/migrations/Migrator.php';
$adapter = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $argv[1], 'username' => 'root', 'password' => '', 'dbname' => 'published_upgrade', 'charset' => 'utf8mb4']);
$migrator = new DewawiSqlMigrator($adapter, $root . '/install/config/migrations');
$migrator->locked(function() use ($migrator): void { $migrator->baseline(); $migrator->apply(); });
check((int)$db->query("SELECT COUNT(*) FROM email_suppression WHERE clientid=7 AND email='legacy@example.invalid' AND active=1")->fetch_row()[0] === 1, 'M1 did not import deleted legacy suppression');
check((int)$db->query('SELECT version FROM email_suppression_state WHERE id=1')->fetch_row()[0] === 1, 'M1 suppression backfill did not complete');
check((int)$db->query("SELECT COUNT(*) FROM email_suppression_event WHERE clientid=7 AND email='legacy@example.invalid' AND action='migrate'")->fetch_row()[0] === 1, 'M1 suppression audit entry missing');
$freshTables = $db->query('SHOW TABLES FROM release_reference')->fetch_all(MYSQLI_NUM);
$upgradeTables = array_values(array_filter($db->query('SHOW TABLES')->fetch_all(MYSQLI_NUM), static fn(array $row): bool => $row[0] !== DewawiMigrationInspector::HISTORY));
check($upgradeTables === $freshTables, 'Published upgrade and fresh installation have different tables; missing: ' . implode(', ', array_diff(array_column($freshTables, 0), array_column($upgradeTables, 0))));
foreach ($freshTables as [$table]) {
    $definitions = [];
    foreach (['release_reference', 'published_upgrade'] as $database) {
        $definition = $db->query("SHOW CREATE TABLE `$database`.`$table`")->fetch_assoc()['Create Table'];
        // Column order and current auto-increment counters do not affect schema compatibility.
        $lines = array_map(static fn(string $line): string => rtrim(trim($line), ','), explode("\n", preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition)));
        if ($database === 'published_upgrade' && $table === 'address') {
            check(in_array($legacyStreet, $lines, true), 'Upgrade changed the inherited street index');
            // The unused legacy index is intentionally retained only on existing installations.
            $lines = array_values(array_diff($lines, [$legacyStreet]));
        }
        sort($lines);
        $definitions[$database] = $lines;
    }
    check($definitions['release_reference'] === $definitions['published_upgrade'], 'Published upgrade differs from fresh installation: ' . $table);
}
echo 'PASS: published 1.1.7 full upgrade matches fresh installation across ' . count($freshTables) . " tables; inherited street index preserved\n";
// No installation without a chosen administrator password: nothing is imported and the installation cannot be completed.
foreach ([null, '', 'admin', md5('admin')] as $number => $hash) {
    $session = ['db_host' => 'localhost', 'db_user' => 'root', 'db_pass' => '', 'db_name' => 'install_no_admin_' . $number] + ($hash === null ? [] : ['installer_admin_hash' => $hash]);
    [$errors, $next, $html] = importFixture('install_no_admin_' . $number, file_get_contents($root . '/install/config/structure.sql'), file_get_contents($root . '/install/config/data.sql'), $session);
    check(!$next && count($errors) === 1 && str_contains($errors[0], 'No administrator password has been set') && !str_contains($html, 'value="done"'), 'Import without an administrator password was not refused');
    check($db->query('SHOW TABLES')->num_rows === 0 && empty($_SESSION['installer_imported']), 'Import without an administrator password created tables');
}

// The database step asks for the administrator password together with the connection and keeps only its hash.
$db->query('CREATE DATABASE install_flow');
$db->query("CREATE USER 'installer'@'localhost' IDENTIFIED BY 'isolated-installer-db'");
$db->query("GRANT ALL ON install_flow.* TO 'installer'@'localhost'");
$databaseStep = static function (array $post) use ($work): array {
    $_POST = $post;
    ob_start();
    include $work . '/install/database.php';
    return [$error, $adminError, $goToNextStep, ob_get_clean()];
};
$connection = ['nextStep' => 'database', 'database' => 'install_flow', 'username' => 'installer', 'password' => 'isolated-installer-db', 'host' => 'localhost'];
foreach ([[[], 'Please choose an administrator password.'], [['admin_password' => 'Ein sicheres Passwort 1', 'admin_password_confirm' => 'Ein anderes Passwort 1'], 'do not match'],
          [['admin_password' => 'admin', 'admin_password_confirm' => 'admin'], 'at least 15 characters'], [['admin_password' => 'Vierzehn Zeich', 'admin_password_confirm' => 'Vierzehn Zeich'], 'at least 15 characters'],
          [['admin_password' => 'administrator123', 'admin_password_confirm' => 'administrator123'], 'too common'],
          [['admin_password' => str_repeat('ü', 513), 'admin_password_confirm' => str_repeat('ü', 513)], 'too long'], [['admin_password' => ['x'], 'admin_password_confirm' => ['x']], 'Please choose']] as [$admin, $message]) {
    $_SESSION = ['installer_csrf' => str_repeat('a', 64)];
    [$error, $adminError, $next, $html] = $databaseStep($connection + $admin);
    check(!$error && is_string($adminError) && str_contains($adminError, $message) && !$next && !isset($_SESSION['installer_admin_hash']), 'Weak or missing administrator password accepted: ' . $message);
    check(str_contains($html, 'name="admin_password"') && str_contains($html, 'autocomplete="new-password"') && !str_contains($html, 'value="importSQL"'), 'Database step did not ask again for the administrator password');
}
$chosen = '  Unser Admin-Passwort für 2026  ';
$_SESSION = ['installer_csrf' => str_repeat('a', 64)];
[$error, $adminError, $next, $html] = $databaseStep(['password' => 'wrong-database-password', 'admin_password' => $chosen, 'admin_password_confirm' => $chosen] + $connection);
check($error && !$next && !isset($_SESSION['installer_admin_hash']), 'Administrator password kept without a working database connection');
[$error, $adminError, $next, $html] = $databaseStep(['admin_password' => $chosen, 'admin_password_confirm' => $chosen] + $connection);
$hash = $_SESSION['installer_admin_hash'] ?? '';
check(!$error && !$adminError && $next && password_verify($chosen, $hash) && !password_verify(trim($chosen), $hash), 'Valid administrator password not kept exactly as a hash');
check(!str_contains($html, $chosen) && !str_contains($html, htmlspecialchars($chosen)) && !str_contains($html, 'name="admin_password"') && str_contains($html, 'The administrator password is set') && str_contains($html, 'value="importSQL"'), 'Database step showed the password or did not continue');
check(!str_contains(serialize($_SESSION), 'Unser Admin'), 'Installer session holds the administrator password');

// The configuration that activates the installation is only written after the complete import.
putenv('SCRIPT_FILENAME=' . $work . '/install/index.php');
mkdir($work . '/configs');
$config = [];
$doneStep = static function () use ($work): string {
    global $config;
    $cwd = getcwd();
    chdir($work . '/install');
    include $work . '/install/config/config.php';
    ob_start();
    try { include $work . '/install/done.php'; } finally { chdir($cwd); }
    return ob_get_clean();
};
$html = $doneStep();
check(str_contains($html, 'The installation is not complete yet') && !file_exists($work . '/configs/database.ini'), 'Installation completed without import and administrator password');
$flowSession = $_SESSION;
[$errors, $next, $html] = importFixture('install_flow_import', file_get_contents($root . '/install/config/structure.sql'), file_get_contents($root . '/install/config/data.sql'), ['db_name' => 'install_flow'] + $flowSession);
check(!$errors && $next, 'Installation with the database step session failed: ' . implode('; ', $errors));
$db->select_db('install_flow');
check(password_verify($chosen, $db->query('SELECT password FROM user WHERE id = 1')->fetch_row()[0]), 'Installation did not store the password chosen in the database step');
$html = $doneStep();
check(str_contains((string)@file_get_contents($work . '/configs/database.ini'), 'install_flow') && str_contains($html, 'administrator password you chose') && !preg_match('/Password: <b>admin/i', $html), 'Completed installation did not write its configuration or still names a default password');
check(!array_intersect_key($_SESSION, array_flip(['db_host', 'db_user', 'db_pass', 'db_name', 'installer_imported'])), 'Installer session kept the database access after completion');
unlink($work . '/configs/database.ini');
$databaseStep(['admin_password' => $chosen, 'admin_password_confirm' => $chosen] + $connection);
$html = $doneStep();
check(!isset($_SESSION['installer_imported']) && str_contains($html, 'The installation is not complete yet') && !file_exists($work . '/configs/database.ini'), 'A new database step kept the earlier import');
echo "PASS: installation requires an individual administrator password; no default password, incomplete import or unprotected completion\n";
echo "PASS: full installation, schema indexes, upgrade migrations and failure handling on " . $db->server_info . "\n";
$db->close();
