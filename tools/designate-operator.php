<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/*
 * Designates one explicitly chosen administrator as operator of the installation (docs/operators.md), for the server
 * operator in a terminal of the installation. Without arguments it only lists the operators and the candidates.
 * It reads the database connection of configs/database.ini (section APPLICATION_ENV, default production) and changes
 * nothing but user.systemoperator (and user.modified) of that one account. It passes the maintenance gate like an
 * ordinary request, except that it is what operator_required waits for: it runs during the maintenance that waits only
 * for an operator and never ends a maintenance itself (the next request ends that one); any other maintenance refuses it.
 *
 * Exit codes: 0 designated (or listed), 1 refused by the maintenance gate, 2 refused, 3 error, 4 already operator;
 * apart from 0 nothing changed.
 */
ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED);

const DESIGNATED = 0, REFUSED = 2, FAILED = 3, ALREADY = 4;
$root = dirname(__DIR__);
$out = static function (string $text, int $code) { fwrite($code === DESIGNATED || $code === ALREADY ? STDOUT : STDERR, $text . "\n"); exit($code); };
$usage = "Usage: php tools/designate-operator.php [--user=<account number> [--confirm]]\n"
    . "Without --user: lists the operators of the installation and the candidates (active administrators).\n"
    . "--user: designates exactly this administrator as operator after a confirmation; --confirm answers it in scripts.\n"
    . "Withdrawing the role stays a database statement (docs/operators.md).";

$user = null; $confirm = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--confirm' && !$confirm) { $confirm = true; continue; }
    if ($user === null && preg_match('/^--user=([1-9][0-9]{0,9})$/D', $argument, $m) && (int)$m[1] <= 2147483647) { $user = (int)$m[1]; continue; }
    if ($argument === '--help' && $argc === 2) $out($usage, DESIGNATED);
    $out("Unknown, invalid or repeated argument; nothing changed.\n" . $usage, REFUSED);
}
if ($confirm && $user === null) $out("--confirm needs --user; nothing changed.\n" . $usage, REFUSED);

try {
    set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
    require_once $root . '/library/Zend/Loader/Autoloader.php';
    Zend_Loader_Autoloader::getInstance();
    $environment = getenv('APPLICATION_ENV') ?: 'production';
    $all = new Zend_Config_Ini($root . '/configs/database.ini');
    $config = $all->get($environment) ?? ($environment === 'development' ? $all->get('production') : null);
    if (!$config || strtolower((string)$config->resources->db->adapter) !== 'pdo_mysql') throw new RuntimeException('configuration');
    $params = array_intersect_key($config->resources->db->params->toArray(), array_flip(['host', 'port', 'unix_socket', 'username', 'password', 'dbname', 'charset']));
    $params['driver_options'] = [PDO::ATTR_PERSISTENT => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
    $db = Zend_Db::factory('Pdo_Mysql', $params);
    $db->getConnection();
} catch (Throwable $e) {
    $out('The database connection of configs/database.ini is not usable; nothing changed.', FAILED);
}

try {
    // The column exists only after migration 1.2.0/038; before it every active administrator approves the update.
    if (!$db->fetchOne("SHOW COLUMNS FROM user LIKE 'systemoperator'")) {
        $out('This installation has no operators yet: its database update with migration 1.1.9-1.2.0/038 has not run. Finish the update first; until then every active administrator may approve it. Nothing changed.', REFUSED);
    }
    // Candidates: active administrators of an existing tenant; only what identifies them.
    $eligible = 'u.admin = 1 AND u.activated = 1 AND u.deleted = 0 AND c.deleted = 0';
    $columns = 'u.id, u.username, u.name, u.clientid, c.company';
    // Tenant administrators write these texts; control and format characters (carriage return, escape sequences,
    // bidirectional overrides) could make a line show another account, so they are printed as '?'.
    $text = static fn($value): string => $value === null || $value === '' ? '-'
        : (preg_match('//u', (string)$value) ? preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '?', (string)$value) : '?');
    if ($user === null) {
        $rows = $db->fetchAll("SELECT $columns, u.systemoperator FROM user u JOIN client c ON c.id = u.clientid WHERE $eligible ORDER BY u.id");
        $line = static fn(array $r): string => sprintf('  %d  %s  %s  (tenant %d %s)', $r['id'], $text($r['username']), $text($r['name']), $r['clientid'], $text($r['company']));
        $operators = array_filter($rows, static fn(array $r): bool => (int)$r['systemoperator'] === 1);
        echo "Operators of the installation:\n" . ($operators ? implode("\n", array_map($line, $operators)) : '  none') . "\n";
        echo "Active administrators that can be designated:\n" . (($candidates = array_diff_key($rows, $operators)) ? implode("\n", array_map($line, $candidates)) : '  none') . "\n\n" . $usage . "\n";
        exit(DESIGNATED);
    }

    $refused = "Account $user is no active administrator of an existing tenant; nothing changed. Run the command without --user to list the candidates.";
    $account = $db->fetchRow("SELECT $columns, u.systemoperator FROM user u JOIN client c ON c.id = u.clientid WHERE u.id = ? AND $eligible", [$user]);
    if (!$account) $out($refused, REFUSED);
    $who = sprintf('Account %d (%s, %s, tenant %d %s)', $account['id'], $text($account['username']), $text($account['name']), $account['clientid'], $text($account['company']));
    if ((int)$account['systemoperator'] === 1) $out("$who is already an operator of the installation; nothing changed.", ALREADY);
    if (!$confirm) {
        if (!stream_isatty(STDIN)) $out("Without a terminal the designation needs --confirm; nothing changed.", REFUSED);
        echo "$who becomes operator of the installation: it runs updates and installation settings for all tenants.\nType yes to designate account number $user: ";
        if (trim((string)fgets(STDIN)) !== 'yes') $out('Not confirmed; nothing changed.', REFUSED);
    }
    // From here on the command holds the lease of an ordinary request: an update cannot start before it ends.
    require_once $root . '/library/DEEC/UpdateMaintenance.php';
    DEEC_UpdateMaintenance::protectInstallation($root, true);

    // The account's own tenant time zone, as the application writes user.modified.
    $timezone = (string)$db->fetchOne('SELECT timezone FROM config WHERE clientid = ? LIMIT 1', [(int)$account['clientid']]);
    if (in_array($timezone, timezone_identifiers_list(), true)) date_default_timezone_set($timezone);
    $db->beginTransaction();
    try {
        $locked = $db->fetchOne("SELECT u.systemoperator FROM user u JOIN client c ON c.id = u.clientid WHERE u.id = ? AND $eligible FOR UPDATE", [$user]);
        if ($locked === false) { $db->rollBack(); $out($refused, REFUSED); }
        if ((int)$locked === 1) { $db->rollBack(); $out("$who is already an operator of the installation; nothing changed.", ALREADY); }
        $changed = $db->query("UPDATE user u JOIN client c ON c.id = u.clientid SET u.systemoperator = 1, u.modified = ? WHERE u.id = ? AND u.systemoperator = 0 AND $eligible", [date('Y-m-d H:i:s'), $user])->rowCount();
        if ($changed !== 1) throw new RuntimeException('unchanged');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->getConnection()->inTransaction()) $db->rollBack();
        throw $e;
    }
} catch (Throwable $e) {
    $out('The designation could not be completed; nothing changed. Check the database connection and try again.', FAILED);
}

$at = gmdate('Y-m-d H:i:s') . ' UTC';
$system = function_exists('posix_geteuid') && ($pw = posix_getpwuid(posix_geteuid())) ? $pw['name'] : get_current_user();
error_log("DEWAWI: account $user designated as operator of the installation by the terminal command (system user $system) at $at");
$out("$who designated as operator of the installation at $at.\nIf the installation waited for an operator, its next request ends that maintenance; any other maintenance stays.", DESIGNATED);
