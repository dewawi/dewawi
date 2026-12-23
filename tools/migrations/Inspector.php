<?php

require_once dirname(__DIR__, 2) . '/install/SqlSplitter.php';

class DewawiMigrationException extends RuntimeException {}

// A required database privilege is not granted; the message is the stable code 'rights', the names are only for operators.
class DewawiPrivilegeException extends RuntimeException
{
    public $missing;

    public function __construct(array $missing) { parent::__construct('rights'); $this->missing = $missing; }
}

// Shared catalog/history inspection. This class cannot execute migrations or register a baseline.
class DewawiMigrationInspector
{
    const HISTORY = 'dewawi_schema_migration';
    // A comment as MariaDB reads it: `--` starts one before white space, a control character or the end.
    const COMMENT = '\/\*.*?\*\/|--(?=[\x00-\x20\x7f]|$)[^\r\n]*|#[^\r\n]*';
    const BASELINE = 'baseline/1.1.8';
    const SNAPSHOT_PREFIX = 'snapshot/';
    // Table and database privileges the update paths check.
    const PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER', 'INDEX'];
    // Columns of sent messages widened by 1.1.9-1.2.0/015 and their new types (narrow baseline compatibility).
    const EMAILMESSAGE_TEXT = ['sender' => 'varchar(255)', 'recipient' => 'text', 'cc' => 'text', 'bcc' => 'text', 'replyto' => 'varchar(255)', 'subject' => 'text', 'body' => 'longtext'];
    protected $db;
    protected $reference;
    // Directory of the installation SQL sources (structure.sql, data.sql).
    protected $source;
    protected $catalog = [];
    protected $transitions = [];
    // Frozen fresh-installation references: id => checksum, file and covered catalog prefix.
    protected $snapshots = [];
    private $historyExists = false;

    public function __construct(?Zend_Db_Adapter_Abstract $db, string $root)
    {
        $this->db = $db;
        $this->reference = __DIR__ . '/baseline-1.1.8.json';
        $this->source = dirname($root);
        $registry = json_decode(@file_get_contents($root . '/registry.json'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($registry) || count($registry) !== 1 || !isset($registry['transitions']) || !is_array($registry['transitions']) || !array_is_list($registry['transitions'])) throw new DewawiMigrationException('invalid_registry');
        $version = '1.1.8';
        $previous = self::BASELINE;
        foreach ($registry['transitions'] as $transition) {
            if (!is_array($transition) || count($transition) !== 3 || !isset($transition['from'], $transition['to'], $transition['migrations']) || $transition['from'] !== $version || !preg_match('/^(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)$/D', $transition['to']) || !version_compare($transition['to'], $version, '>') || !is_array($transition['migrations']) || !$transition['migrations'] || !array_is_list($transition['migrations'])) throw new DewawiMigrationException('invalid_transition_chain');
            $name = $transition['from'] . '-' . $transition['to'];
            $number = 0;
            foreach ($transition['migrations'] as $entry) {
                $number++;
                if (!is_array($entry) || count($entry) !== 2 || !isset($entry['file'], $entry['depends']) || !is_array($entry['depends']) || !array_is_list($entry['depends']) || !preg_match('/^([0-9]{3})-[a-z0-9]+(?:-[a-z0-9]+)*\.sql$/D', $entry['file'], $match) || (int)$match[1] !== $number) throw new DewawiMigrationException('invalid_migration_sequence');
                $id = $name . '/' . $entry['file'];
                if (strlen($id) > 191) throw new DewawiMigrationException('migration_id_too_long');
                $dependencies = array_values(array_unique(array_merge([$previous], $entry['depends'])));
                foreach ($dependencies as $dependency) {
                    if ($dependency !== self::BASELINE && !isset($this->catalog[$dependency])) throw new DewawiMigrationException('missing_or_forward_dependency: ' . $id);
                }
                $path = $root . '/' . $id;
                if (!is_file($path) || is_link($path)) throw new DewawiMigrationException('missing_migration: ' . $id);
                $sql = @file_get_contents($path);
                $statements = self::statements($sql);
                if (!$statements) throw new DewawiMigrationException('empty_migration: ' . $id);
                $checksum = hash('sha256', $sql);
                $definition = hash('sha256', json_encode([$id, $checksum, $dependencies], JSON_THROW_ON_ERROR));
                $this->catalog[$id] = ['id' => $id, 'checksum' => $checksum, 'definition' => $definition, 'depends' => $dependencies, 'sql' => $sql, 'statements' => $statements, 'transition' => $name];
                $this->transitions[$name][] = $id;
                $previous = $id;
            }
            $version = $transition['to'];
        }
        $files = glob($root . '/*/*.sql');
        foreach ($files as $path) {
            if (!isset($this->catalog[substr($path, strlen($root) + 1)])) throw new DewawiMigrationException('unregistered_migration');
        }
        foreach (glob(__DIR__ . '/snapshots/*.json') ?: [] as $file) {
            $raw = (string)@file_get_contents($file);
            $id = self::SNAPSHOT_PREFIX . basename($file, '.json');
            $snapshot = json_decode($raw, true);
            // A snapshot covers an exact, unchanged prefix of the catalog; otherwise it is unusable (covers null).
            $covers = is_array($snapshot) && ($snapshot['id'] ?? null) === $id && isset($snapshot['migrations'], $snapshot['tables'], $snapshot['rows'], $snapshot['sources']) && is_array($snapshot['migrations']) && array_is_list($snapshot['migrations']) ? [] : null;
            foreach ($covers === null ? [] : $snapshot['migrations'] as $position => $covered) {
                $entry = array_values($this->catalog)[$position] ?? null;
                if (!$entry || !is_array($covered) || ($covered['id'] ?? null) !== $entry['id'] || ($covered['checksum'] ?? null) !== $entry['checksum'] || ($covered['definition'] ?? null) !== $entry['definition']) { $covers = null; break; }
                $covers[$entry['id']] = true;
            }
            $this->snapshots[$id] = ['checksum' => hash('sha256', $raw), 'file' => $file, 'covers' => $covers];
        }
    }

    public static function statements(string $sql): array
    {
        // Reuse the installer splitter; executable comments and client directives are excluded.
        if (preg_match('/\/\*(?:[!+]|M!)|\bDELIMITER\b/i', $sql)) throw new DewawiMigrationException('unsupported_sql_directive');
        // Control characters other than tab and line breaks, and a carriage return without line feed (it ends no comment on the
        // server), are read differently by the server and by these checks.
        if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|\r(?!\n)/', $sql)) throw new DewawiMigrationException('unsupported_migration_statement');
        $queries = [];
        PMA_splitSqlFile($queries, $sql);
        $result = [];
        foreach ($queries as $query) {
            $statement = trim(preg_replace('/' . self::COMMENT . '/s', '', $query['query']));
            if ($statement === '') continue;
            // No session/transaction/lock manipulation or stored programs in versioned files.
            // Comments are retained for execution; the prefix check uses the stripped copy only.
            if (!preg_match('/^(?:CREATE\s+(?:TABLE|(?:UNIQUE\s+)?INDEX)|ALTER\s+TABLE|DROP\s+(?:TABLE|INDEX)|INSERT\s+INTO|UPDATE|DELETE\s+FROM|RENAME\s+TABLE)\b/i', $statement) || stripos($sql, self::HISTORY) !== false || stripos($sql, 'dewawi_system_update') !== false) throw new DewawiMigrationException('unsupported_migration_statement');
            // In DDL, IF [NOT] EXISTS would silently skip an existing or missing object (CREATE TABLE is checked before the start),
            // ADD (...) hides its columns from that check, and a foreign key added without its constraint name could not be checked.
            if (preg_match('/^(?:CREATE|ALTER|DROP)\b/i', $statement) && preg_match('/\bIF\s+(?:NOT\s+)?EXISTS\b/i', preg_replace('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\b/i', '', $statement))
                || preg_match('/^ALTER\s+TABLE\b/i', $statement) && preg_match('/\bADD\s+(?:COLUMN\s+)?\(|\bADD\s+(?:CONSTRAINT\s+)?FOREIGN\s+KEY\b/i', $statement)) throw new DewawiMigrationException('unsupported_migration_statement');
            // Only the forms verifyUnapplied() reads are accepted: an unqualified table name, CREATE TABLE with its column list,
            // CREATE INDEX name ON table (...), no keyword written directly against a quoted name, in DDL only names of word
            // characters (that check reads a name up to its first other character) and no comment between its words (the server
            // reads it as a space, the stripped copy that check reads joins the words around it).
            if (preg_match('/^(?:CREATE|ALTER|DROP|RENAME)\b/i', $statement) && (preg_match('/\/\*|--|#/', preg_replace('/^(?:\s+|' . self::COMMENT . ')+/s', '', $query['query']))
                    || preg_match('/[`$\x80-\xff]/', preg_replace(['/\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"/s', '/(?<!`)`\w+`(?!`)/'], '', $statement)))
                || preg_match('/^CREATE\s+TABLE\b/i', $statement) && !preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?\w+`?\s*\(/i', $statement)
                || preg_match('/^ALTER\s+TABLE\b/i', $statement) && (!preg_match('/^ALTER\s+TABLE\s+`?\w+`?\s/i', $statement) || preg_match('/(?<![`\w])(?:ADD|COLUMN|KEY|INDEX|CONSTRAINT|UNIQUE|FULLTEXT|SPATIAL|PRIMARY|FOREIGN)`/i', $statement))
                || preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\b/i', $statement) && !preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+`?\w+`?\s+ON\s+`?\w+`?\s*\(/i', $statement)) throw new DewawiMigrationException('unsupported_migration_statement');
            $result[] = $query['query'];
        }
        return $result;
    }

    // Original bytes of a registered, already validated catalog file; never resolves a free path.
    public function source(string $id): array
    {
        if (!isset($this->catalog[$id])) throw new DewawiMigrationException('unknown_migration');
        return ['sql' => $this->catalog[$id]['sql'], 'checksum' => $this->catalog[$id]['checksum']];
    }

    public function verifyUnapplied(string $id): void
    {
        if (!isset($this->catalog[$id])) throw new DewawiMigrationException('unknown_migration');
        // Check all additive objects before the first DDL; existence never proves execution.
        foreach ($this->catalog[$id]['statements'] as $statement) {
            $plain = trim(preg_replace('/' . self::COMMENT . '/s', '', $statement));
            if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\(/i', $plain, $table)
                && $this->db->fetchOne('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table[1]])) throw new DewawiMigrationException('ambiguous');
            if (preg_match('/^ALTER\s+TABLE\s+`?(\w+)`?\s+/i', $plain, $table)) {
                // ADD with or without COLUMN; index, key and constraint clauses are not columns.
                preg_match_all('/\bADD\s+(?:COLUMN\s+)?(?!(?:KEY|INDEX|UNIQUE|PRIMARY|FULLTEXT|SPATIAL|CONSTRAINT|FOREIGN|CHECK|PERIOD|SYSTEM|PARTITION|IF)\b)`?(\w+)`?/i', $plain, $columns);
                foreach ($columns[1] as $column) if ($this->db->fetchOne('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table[1], $column])) throw new DewawiMigrationException('ambiguous');
                preg_match_all('/\bADD\s+(?:(?:UNIQUE|FULLTEXT|SPATIAL)\s+(?:KEY\s+|INDEX\s+)?+|KEY\s+|INDEX\s+)(?!(?:KEY|INDEX|USING)\b)`?(\w+)`?/i', $plain, $indexes);
                foreach ($indexes[1] as $index) $this->unappliedIndex($table[1], $index);
                // Foreign key names are unique in the whole database, other constraint names per table.
                preg_match_all('/\bADD\s+CONSTRAINT\s+`?(\w+)`?/i', $plain, $constraints);
                foreach ($constraints[1] as $constraint) if ($this->db->fetchOne("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ? AND (TABLE_NAME = ? OR CONSTRAINT_TYPE = 'FOREIGN KEY')", [$constraint, $table[1]])) throw new DewawiMigrationException('ambiguous');
            }
            if (preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+`?(\w+)`?\s+ON\s+`?(\w+)`?/i', $plain, $index)) $this->unappliedIndex($index[2], $index[1]);
        }
    }

    private function unappliedIndex(string $table, string $index): void
    {
        if ($this->db->fetchOne('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$table, $index])) throw new DewawiMigrationException('ambiguous');
    }

    /**
     * Database privileges a plan needs, as MariaDB 10.5/10.11 check them: SELECT/INSERT/UPDATE for the history (CREATE for its
     * creation by a baseline registration) plus each pending statement. ALTER TABLE needs ALTER alone, also for keys and foreign
     * keys; renaming a table also needs CREATE, DROP and INSERT; UPDATE and DELETE with a condition read with SELECT.
     */
    public function requiredPrivileges(array $plan): array
    {
        $rights = ['SELECT', 'INSERT', 'UPDATE'];
        if (($plan['operation'] ?? 'migrate') === 'baseline') $rights[] = 'CREATE';
        else foreach ($plan['pending'] as $id) {
            if (!isset($this->catalog[$id])) throw new DewawiMigrationException('unknown_migration');
            foreach ($this->catalog[$id]['statements'] as $statement) {
                $plain = trim(preg_replace('/' . self::COMMENT . '/s', '', $statement));
                if (preg_match('/^RENAME\s+TABLE\b|^ALTER\s+TABLE\b.*\bRENAME\s+(?!(?:COLUMN|INDEX|KEY)\b)/is', $plain)) array_push($rights, 'ALTER', 'CREATE', 'DROP');
                elseif (preg_match('/^ALTER\s+TABLE\b/i', $plain)) $rights[] = 'ALTER';
                elseif (preg_match('/^CREATE\s+TABLE\b/i', $plain)) $rights[] = 'CREATE';
                elseif (preg_match('/^(?:CREATE\s+(?:UNIQUE\s+)?|DROP\s+)INDEX\b/i', $plain)) $rights[] = 'INDEX';
                elseif (preg_match('/^DROP\s+TABLE\b/i', $plain)) $rights[] = 'DROP';
                elseif (preg_match('/^DELETE\b/i', $plain)) $rights[] = 'DELETE';
                elseif (!preg_match('/^(?:INSERT|UPDATE)\b/i', $plain)) throw new DewawiMigrationException('unsupported_migration_statement');
            }
        }
        return array_values(array_intersect(self::PRIVILEGES, $rights));
    }

    /**
     * Privileges of this account from SHOW GRANTS, as MariaDB applies them. The grants of the account, of its active roles
     * and of PUBLIC add up, and so do their global grants. Of one grantee's grants on database names MariaDB uses only one,
     * the exact name before patterns with unescaped _ or %, so of several matching patterns only what all of them grant
     * counts. 'ALL' marks ALL PRIVILEGES. Table and column grants and roles that are not active are not counted.
     */
    public function grants(): array
    {
        $database = $this->db->fetchOne('SELECT DATABASE()'); $global = []; $exact = $patterns = [];
        foreach ($this->db->fetchCol('SHOW GRANTS') as $grant) {
            if (!preg_match('/^GRANT (.+?) ON (.+?) TO (`(?:[^`]|``)*`(?:@`(?:[^`]|``)*`)?|PUBLIC)/', $grant, $m)) continue;
            $rights = $m[1] === 'ALL PRIVILEGES' ? array_merge(['ALL'], self::PRIVILEGES) : explode(', ', $m[1]);
            if ($m[2] === '*.*') { $global = array_merge($global, $rights); continue; }
            if (!preg_match('/^`((?:[^`]|``)+)`\.\*$/D', $m[2], $name)) continue;
            $regex = ''; $wildcard = false;
            foreach (preg_split('/(\\\\.|[_%])/s', str_replace('``', '`', $name[1]), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
                if ($part === '_' || $part === '%') { $regex .= $part === '_' ? '.' : '.*'; $wildcard = true; }
                else $regex .= preg_quote($part[0] === '\\' && strlen($part) === 2 ? $part[1] : $part, '/');
            }
            if (!preg_match('/^' . $regex . '$/sD', $database)) continue;
            if ($wildcard) $patterns[$m[3]][] = $rights; else $exact[$m[3]] = $rights;
        }
        $scoped = [];
        foreach (array_keys($exact + $patterns) as $grantee) $scoped = array_merge($scoped, $exact[$grantee] ?? array_intersect(...$patterns[$grantee]));
        return ['global' => array_values(array_unique($global)), 'database' => array_values(array_unique(array_merge($global, $scoped)))];
    }

    // Required privileges this account lacks on the current database; the application never grants any.
    public function missingPrivileges(array $required): array
    {
        return array_values(array_diff(array_unique($required), $this->grants()['database']));
    }

    protected function history(): array
    {
        $table = $this->db->fetchRow('SELECT ENGINE, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [self::HISTORY]);
        $this->historyExists = (bool)$table;
        if (!$table) return [];
        if ($table['ENGINE'] !== 'InnoDB' || $table['TABLE_TYPE'] !== 'BASE TABLE') throw new DewawiMigrationException('invalid_history_table');
        $columns = $this->db->fetchAll('SHOW COLUMNS FROM ' . self::HISTORY);
        $expected = ['migration_id' => 'varchar(191)', 'checksum' => 'char(64)', 'definition_checksum' => 'char(64)', 'status' => 'varchar(16)', 'started_at' => 'datetime', 'completed_at' => 'datetime', 'statement_number' => 'int unsigned', 'error_code' => 'varchar(32)'];
        if (count($columns) !== count($expected)) throw new DewawiMigrationException('invalid_history_columns');
        foreach ($columns as $column) {
            $type = preg_replace('/\bint\([0-9]+\)/', 'int', $column['Type']);
            $nullable = in_array($column['Field'], ['completed_at', 'error_code'], true) ? 'YES' : 'NO';
            if (($expected[$column['Field']] ?? null) !== $type || $column['Null'] !== $nullable || $column['Extra'] !== '') throw new DewawiMigrationException('invalid_history_columns');
        }
        $primary = $this->db->fetchAll("SHOW INDEX FROM " . self::HISTORY . " WHERE Key_name = 'PRIMARY'");
        if (count($primary) !== 1 || $primary[0]['Column_name'] !== 'migration_id' || $primary[0]['Sub_part'] !== null) throw new DewawiMigrationException('invalid_history_primary_key');
        $rows = $this->db->fetchAll('SELECT * FROM ' . self::HISTORY . ' ORDER BY started_at, migration_id');
        $history = [];
        foreach ($rows as $row) {
            $id = $row['migration_id'];
            if (isset($history[$id])) throw new DewawiMigrationException('duplicate_history');
            $history[$id] = $row;
        }
        return $history;
    }

    private function validateRow(string $id, array $row, array $entry, ?int $statements = null): void
    {
        if ($row['status'] !== 'completed' || !$row['completed_at'] || $row['error_code'] !== null) {
            $status = in_array($row['status'], ['started', 'failed', 'completed'], true) ? $row['status'] : 'unknown';
            throw new DewawiMigrationException('unresolved_migration: ' . $id . ' status=' . $status . ' statement=' . (int)$row['statement_number'] . ' (inspect ' . self::HISTORY . ')');
        }
        if (!hash_equals($entry['checksum'], $row['checksum']) || !hash_equals($entry['definition'], $row['definition_checksum'])) throw new DewawiMigrationException('migration_checksum_mismatch: ' . $id);
        // Baseline/snapshot registrations and snapshot-covered migrations executed no statement.
        $statementCount = $statements ?? ($id === self::BASELINE ? 0 : count($entry['statements']));
        if ((int)$row['statement_number'] !== $statementCount || self::timestamp($row['started_at']) === null || self::timestamp($row['completed_at']) === null || $row['completed_at'] < $row['started_at']) throw new DewawiMigrationException('ambiguous_completed_history: ' . $id);
    }

    // Returns the recorded snapshot ID after validating it and the rows it covers.
    protected function snapshotOf(array $history): ?string
    {
        $ids = array_values(array_filter(array_keys($history), static fn($id) => str_starts_with((string)$id, self::SNAPSHOT_PREFIX)));
        if (!$ids) return null;
        if (count($ids) !== 1 || !isset($this->snapshots[$ids[0]])) throw new DewawiMigrationException('missing_historical_migration');
        $id = $ids[0];
        if ($this->snapshots[$id]['covers'] === null) throw new DewawiMigrationException('invalid_snapshot_reference: ' . $id);
        $row = $history[$id];
        $reference = $this->snapshots[$id];
        $this->validateRow($id, $row, ['checksum' => $reference['checksum'], 'definition' => $reference['checksum']], 0);
        // Snapshot rows are written together; every covered ID carries the same timestamps.
        foreach (array_merge([self::BASELINE], array_keys($reference['covers'])) as $covered) {
            if (!isset($history[$covered]) || $history[$covered]['started_at'] !== $row['started_at'] || $history[$covered]['completed_at'] !== $row['completed_at']) throw new DewawiMigrationException('incomplete_snapshot_history: ' . $id);
        }
        return $id;
    }

    protected function validateHistory(array $history): void
    {
        $seenPending = false;
        $all = [self::BASELINE => ['checksum' => @hash_file('sha256', $this->reference), 'definition' => @hash_file('sha256', $this->reference), 'depends' => []]] + $this->catalog;
        $snapshot = $this->snapshotOf($history);
        if ($snapshot !== null) unset($history[$snapshot]);
        foreach ($history as $id => $row) {
            if (!isset($all[$id])) throw new DewawiMigrationException('missing_historical_migration');
            $this->validateRow($id, $row, $all[$id], $snapshot !== null && isset($this->snapshots[$snapshot]['covers'][$id]) ? 0 : null);
        }
        foreach ($all as $id => $entry) {
            if (!isset($history[$id])) { $seenPending = true; continue; }
            if ($seenPending) throw new DewawiMigrationException('history_order_gap');
            foreach ($entry['depends'] as $dependency) if (!isset($history[$dependency])) throw new DewawiMigrationException('missing_applied_dependency');
        }
    }

    public function databaseIdentity(string $installation): string { return self::identity($this->db, $installation); }

    // The same identity without reading the catalog, for checks repeated before every statement of an update.
    public static function identity(Zend_Db_Adapter_Abstract $db, string $installation): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $installation)) throw new DewawiMigrationException('invalid_installation');
        $identity = $db->fetchRow('SELECT DATABASE() AS database_name, @@hostname AS server_host, @@port AS server_port, @@server_id AS server_id');
        return self::digest([$installation, $identity]);
    }

    // Digest of the current migration history, as bound into an execution plan.
    public function historyDigest(): string { return self::digest(array_values($this->history())); }

    public static function digest(array $value): string { return hash('sha256', json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)); }

    public function lockName(): string
    {
        return 'dewawi-migrate:' . substr(hash('sha256', strtolower($this->db->fetchOne('SELECT DATABASE()'))), 0, 40);
    }

    public function executionProgress(array $plan, array $targets, int $accepted, ?int $finished = null): array
    {
        if (!hash_equals($plan['database'], $this->databaseIdentity($plan['installation'])) || $accepted <= 0
            || !array_is_list($targets) || count(array_unique($targets)) !== count($targets) || $targets !== array_slice($plan['pending'], 0, count($targets))) throw new DewawiMigrationException('approved_plan_changed');
        $history = $this->history();
        $known = array_merge([self::BASELINE], array_column($plan['catalog'], 'id'));
        $first = array_search($plan['pending'][0], $known, true);
        if ($first === false) throw new DewawiMigrationException('approved_plan_changed');
        // Starting history contains only predecessors of the originally approved pending range.
        $before = array_intersect_key($history, array_fill_keys(array_slice($known, 0, $first), true) + array_fill_keys(array_filter(array_keys($history), static fn($id) => str_starts_with((string)$id, self::SNAPSHOT_PREFIX)), true));
        $this->validateHistory($before);
        if (!hash_equals($plan['history'], self::digest(array_values($before)))) throw new DewawiMigrationException('approved_history_changed');
        $completed = []; $current = null; $gap = false;
        $entries = array_column($plan['catalog'], null, 'id');
        $entries[self::BASELINE] = ['checksum' => $plan['baseline'], 'definition' => $plan['baseline']];
        foreach ($targets as $id) {
            $row = $history[$id] ?? null;
            if (!$row) { $gap = true; continue; }
            if ($gap) throw new DewawiMigrationException('history_order_gap');
            if ($row['status'] !== 'completed') { $current = $id; $gap = true; continue; }
            if (!hash_equals($entries[$id]['checksum'], $row['checksum']) || !hash_equals($entries[$id]['definition'], $row['definition_checksum'])) throw new DewawiMigrationException('approved_plan_changed');
            $this->validateRow($id, $row, $id === self::BASELINE ? $entries[$id] : $this->catalog[$id]);
            if (strtotime($row['started_at'] . ' UTC') < $accepted || ($finished !== null && strtotime($row['completed_at'] . ' UTC') > $finished)) throw new DewawiMigrationException('execution_time_mismatch');
            $completed[] = $id;
        }
        $valid = true;
        try { $this->validateHistory($history); }
        catch (DewawiMigrationException $e) { $valid = false; }
        $prefix = array_intersect_key($history, $before + array_fill_keys($completed, true));
        $this->validateHistory($prefix);
        $next = $current ?? ($targets[count($completed)] ?? null);
        return ['completed' => count($completed), 'total' => count($targets), 'current' => $next, 'current_status' => $next === null ? null : ($history[$next]['status'] ?? 'pending'),
            'valid' => $valid, 'complete' => count($completed) === count($targets), 'history' => self::digest(array_values($prefix))];
    }

    public function executionCompleted(array $plan, int $accepted, int $finished, ?array $targets = null): bool
    {
        if (!hash_equals($plan['database'], $this->databaseIdentity($plan['installation']))) return false;
        $progress = $this->executionProgress($plan, $targets ?? [$plan['pending'][0]], $accepted, $finished);
        return $progress['valid'] && $progress['complete'];
    }

    // Read-only schema verification and baseline planning; registration stays in the migrator.
    protected static function charset(?string $value): ?string
    {
        return $value === null ? null : str_replace('utf8mb3', 'utf8', strtolower($value));
    }

    public static function schema(Zend_Db_Adapter_Abstract $db): array
    {
        $schema = [];
        $database = $db->fetchOne('SELECT DATABASE()');
        $quoted = '`(?:``|[^`])+`';
        $identifier = static function(string $value): string { return str_replace('``', '`', substr($value, 1, -1)); };
        $tables = $db->fetchAll('SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME');
        foreach ($tables as $table) {
            $name = $table['TABLE_NAME'];
            if ($name === self::HISTORY) continue;
            $definition = ['type' => $table['TABLE_TYPE'], 'engine' => $table['ENGINE'], 'collation' => self::charset($table['TABLE_COLLATION']), 'columns' => [], 'indexes' => [], 'foreign_keys' => []];
            $columns = $db->fetchAll('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY COLUMN_NAME', [$name]);
            foreach ($columns as $column) {
                $type = preg_replace('/\b(tinyint|smallint|mediumint|int|bigint)\([0-9]+\)/', '$1', strtolower($column['COLUMN_TYPE']));
                $default = $column['COLUMN_DEFAULT'];
                if ($default === 'NULL') $default = null;
                elseif ($default !== null && strlen($default) >= 2 && $default[0] === "'" && substr($default, -1) === "'") $default = str_replace(["''", "\\'"], "'", substr($default, 1, -1));
                $extra = strtolower(str_replace('DEFAULT_GENERATED', '', $column['EXTRA']));
                $definition['columns'][$column['COLUMN_NAME']] = [$type, $column['IS_NULLABLE'], $default, trim($extra), self::charset($column['CHARACTER_SET_NAME']), self::charset($column['COLLATION_NAME']), $column['GENERATION_EXPRESSION'] ?: ''];
            }
            $indexes = $db->fetchAll('SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SUB_PART, COLLATION, INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$name]);
            foreach ($indexes as $index) $definition['indexes'][$index['INDEX_NAME']][] = [(int)$index['NON_UNIQUE'], $index['COLUMN_NAME'], $index['SUB_PART'] === null ? null : (int)$index['SUB_PART'], $index['COLLATION'], $index['INDEX_TYPE']];
            // REFERENTIAL_CONSTRAINTS hides rows from SELECT-only accounts on MariaDB.
            // SHOW CREATE TABLE exposes the authoritative FK definitions with read privileges.
            $create = array_values($db->fetchRow('SHOW CREATE TABLE ' . $db->quoteIdentifier($name)))[1];
            preg_match_all('/CONSTRAINT (' . $quoted . ') FOREIGN KEY \(([^)]+)\) REFERENCES (?:(' . $quoted . ')\.)?(' . $quoted . ') \(([^)]+)\)([^,\n]*)/i', $create, $keys, PREG_SET_ORDER);
            foreach ($keys as $key) {
                preg_match_all('/' . $quoted . '/', $key[2], $local);
                preg_match_all('/' . $quoted . '/', $key[5], $remote);
                if (count($local[0]) !== count($remote[0])) throw new DewawiMigrationException('unsupported_foreign_key');
                $target = $key[3] === '' ? $database : $identifier($key[3]);
                preg_match('/ON UPDATE (RESTRICT|CASCADE|SET NULL|NO ACTION|SET DEFAULT)/i', $key[6], $update);
                preg_match('/ON DELETE (RESTRICT|CASCADE|SET NULL|NO ACTION|SET DEFAULT)/i', $key[6], $delete);
                foreach ($local[0] as $position => $column) $definition['foreign_keys'][$identifier($key[1])][] = [$identifier($column), $target === $database ? '@self' : $target, $identifier($key[4]), $identifier($remote[0][$position]), strtoupper($update[1] ?? 'RESTRICT'), strtoupper($delete[1] ?? 'RESTRICT')];
            }
            ksort($definition['foreign_keys']);
            $schema[$name] = $definition;
        }
        return $schema;
    }

    public function verifyBaseline(): array
    {
        $reference = json_decode(file_get_contents($this->reference), true, 512, JSON_THROW_ON_ERROR);
        $actual = self::schema($this->db);
        $errors = [];
        $aliases = ['internet' => ['parentid' => 'contactid'], 'phone' => ['parentid' => 'contactid'], 'warehouse' => ['activated' => 'active']];
        foreach ($reference['tables'] as $table => $expected) {
            if (!isset($actual[$table])) { $errors[] = $table; continue; }
            foreach (['type', 'engine', 'collation'] as $property) {
                if ($actual[$table][$property] !== $expected[$property]) $errors[] = $table . '.' . $property;
            }
            foreach (['columns', 'indexes', 'foreign_keys'] as $property) {
                foreach ($expected[$property] as $name => $value) {
                    if (isset($actual[$table][$property][$name]) && $actual[$table][$property][$name] === $value) continue;
                    // Known legacy names are equivalent only with the full frozen index definition.
                    $alias = $property === 'indexes' ? ($aliases[$table][$name] ?? null) : null;
                    if ($alias !== null && !isset($actual[$table][$property][$name]) && ($actual[$table]['indexes'][$alias] ?? null) === $value) continue;
                    // Preserve existing large signatures; every other column attribute must match.
                    if ($table === 'user' && $property === 'columns' && $name === 'emailsignature' && $value[0] === 'text') {
                        $wider = $value;
                        $wider[0] = 'longtext';
                        if (($actual[$table]['columns'][$name] ?? null) === $wider) continue;
                    }
                    // Stored texts of sent messages as widened by 1.1.9-1.2.0/015: exactly that type in utf8mb4_general_ci, every other attribute as frozen.
                    if ($table === 'emailmessage' && $property === 'columns' && isset(self::EMAILMESSAGE_TEXT[$name]) && isset($actual[$table][$property][$name])) {
                        $wider = $value;
                        [$wider[0], $wider[4], $wider[5]] = [self::EMAILMESSAGE_TEXT[$name], 'utf8mb4', 'utf8mb4_general_ci'];
                        if ($actual[$table][$property][$name] === $wider) continue;
                    }
                    $errors[] = $table . '.' . $property . '.' . $name;
                }
            }
        }
        if ($errors) throw new DewawiMigrationException('incomplete_1.1.8_schema: ' . implode(', ', array_slice($errors, 0, 20)));
        return $actual;
    }

    public function baselinePlan(string $installation): array
    {
        $plan = $this->executionPlan($installation, 'baseline');
        $plan['schema'] = self::digest($this->verifyBaseline());
        return $plan;
    }

    public function executionPlan(string $installation, string $operation = 'migrate'): array
    {
        $history = $this->history();
        $this->validateHistory($history);
        if (!in_array($operation, ['migrate', 'baseline'], true)) throw new DewawiMigrationException('invalid_operation');
        if ($operation === 'migrate' && !isset($history[self::BASELINE])) throw new DewawiMigrationException('explicit_baseline_registration_required');
        if ($operation === 'baseline' && isset($history[self::BASELINE])) throw new DewawiMigrationException('baseline_already_registered');
        require_once dirname(__DIR__, 2) . '/library/DEEC/Version.php';
        $version = dewawiVersion();
        if ($version === null) throw new DewawiMigrationException('invalid_application_version');
        $catalog = [];
        foreach ($this->catalog as $entry) $catalog[] = array_intersect_key($entry, array_flip(['id', 'checksum', 'definition', 'depends', 'transition']));
        $plan = ['format' => 1, 'installation' => $installation, 'database' => $this->databaseIdentity($installation), 'version' => $version,
            'baseline' => $history[self::BASELINE]['checksum'] ?? hash_file('sha256', $this->reference), 'history' => self::digest(array_values($history)), 'catalog' => $catalog,
            'pending' => array_values(array_diff(array_keys($this->catalog), array_keys($history)))];
        if ($operation === 'baseline') {
            $plan['operation'] = 'baseline';
            $plan['history_table'] = $this->historyExists;
            $plan['pending'] = [self::BASELINE];
        }
        return $plan;
    }

    public function inspect(): array
    {
        $report = ['baseline' => 'unknown', 'last' => null, 'pending' => null, 'snapshot' => null, 'issues' => [], 'migrations' => []];
        try {
            $history = $this->history();
        } catch (Throwable $error) {
            $history = null;
            $report['issues'][] = 'history_unavailable';
        }
        $valid = false;
        if ($history !== null) {
            if (!$this->historyExists) $report['issues'][] = 'history_missing';
            try {
                $this->validateHistory($history);
                $valid = true;
            } catch (DewawiMigrationException $error) {
                $reason = explode(':', $error->getMessage(), 2)[0];
                $report['issues'][] = $reason === 'unresolved_migration' ? 'unresolved' : ($reason === 'migration_checksum_mismatch' ? 'checksum' : 'invalid_history');
            }
            if (!isset($history[self::BASELINE])) {
                $report['baseline'] = 'not_registered';
                $report['issues'][] = 'baseline_missing';
            } elseif ($valid) $report['baseline'] = 'completed';
            if ($valid) $report['pending'] = count(array_diff(array_keys($this->catalog), array_keys($history)));
            try { $report['snapshot'] = $this->snapshotOf($history); } catch (DewawiMigrationException $error) { $report['snapshot'] = null; }
        }
        $covered = $report['snapshot'] !== null ? $this->snapshots[$report['snapshot']]['covers'] : [];
        $baselineHash = @hash_file('sha256', $this->reference);
        if (!is_string($baselineHash)) throw new DewawiMigrationException('missing_baseline_reference');
        $all = [self::BASELINE => ['checksum' => $baselineHash, 'definition' => $baselineHash, 'depends' => [], 'transition' => null]] + $this->catalog;
        foreach ($all as $id => $entry) {
            $row = $history[$id] ?? null;
            $checksum = $row ? (hash_equals($entry['checksum'], $row['checksum']) && hash_equals($entry['definition'], $row['definition_checksum']) ? 'matched' : 'mismatch') : 'not_registered';
            $status = $history === null ? 'unknown' : ($row ? 'unverified' : 'pending');
            if ($row) {
                try {
                    $this->validateRow($id, $row, $entry, isset($covered[$id]) ? 0 : null);
                    if ($valid) $status = 'completed';
                } catch (DewawiMigrationException $error) {
                    $status = in_array($row['status'], ['started', 'failed'], true) ? $row['status'] : ($checksum === 'mismatch' ? 'mismatch' : 'invalid');
                }
            }
            $completed = $row ? self::timestamp($row['completed_at']) : null;
            $item = ['id' => $id, 'transition' => $entry['transition'], 'status' => $status, 'origin' => isset($covered[$id]) || ($id === self::BASELINE && $covered) ? 'snapshot' : ($row ? 'executed' : null), 'completed' => $completed, 'started' => $row ? self::timestamp($row['started_at']) : null, 'checksum' => $history === null ? 'unknown' : $checksum];
            $report['migrations'][] = $item;
            if ($valid && $status === 'completed' && $id !== self::BASELINE) $report['last'] = $item;
        }
        return $report;
    }

    private static function timestamp(?string $value): ?string
    {
        if ($value === null) return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d H:i:s') === $value && substr($value, 0, 4) !== '0000' ? $value : null;
    }

}
