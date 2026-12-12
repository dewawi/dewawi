<?php

if (PHP_SAPI !== 'cli' && !((class_exists('DewawiHostingUpdates', false) && DEEC_UpdateMaintenance::exclusiveHeld())
    || (class_exists('DewawiDatabaseUpdates', false) && DEEC_UpdateDatabase::exclusiveHeld())
    // The browser installer registers a verified release snapshot directly after a fresh import.
    || defined('DEWAWI_INSTALLER_SNAPSHOT'))) { http_response_code(404); exit; }

require_once __DIR__ . '/Inspector.php';

// Execution belongs to CLI or the explicitly authorized hosting maintenance boundary.
class DewawiSqlMigrator extends DewawiMigrationInspector
{
    private $lock;
    private bool $locked = false;

    private static function charset(?string $value): ?string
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
                    $errors[] = $table . '.' . $property . '.' . $name;
                }
            }
        }
        if ($errors) throw new DewawiMigrationException('incomplete_1.1.8_schema: ' . implode(', ', array_slice($errors, 0, 20)));
        return $actual;
    }

    public function locked(callable $action)
    {
        $this->lock = $this->lockName();
        if ((int)$this->db->fetchOne('SELECT GET_LOCK(?, 0)', [$this->lock]) !== 1) throw new DewawiMigrationException('migration_lock_busy');
        $this->locked = true;
        try {
            // Autocommit is required to persist the started marker before implicit DDL commits.
            $this->db->query('SET autocommit = 1');
            $this->db->query('SET SESSION foreign_key_checks = 1, unique_checks = 1');
            $this->db->query('SET SESSION sql_quote_show_create = 1');
            $this->db->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO,NO_ENGINE_SUBSTITUTION'");
            $this->db->query("SET time_zone = '+00:00'");
            return $action();
        } finally {
            $this->locked = false;
            $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$this->lock]);
        }
    }

    public function plan(?string $bundle = null): array
    {
        $history = $this->history();
        $this->validateHistory($history);
        if (!isset($history[self::BASELINE])) $this->verifyBaseline();
        $pending = array_values(array_diff(array_keys($this->catalog), array_keys($history)));
        if ($bundle !== null) {
            $content = file_get_contents($bundle);
            $transition = null;
            foreach ($this->transitions as $name => $ids) if (hash_equals($this->bundle($name), $content)) $transition = $name;
            if ($transition === null) throw new DewawiMigrationException('bundle_does_not_match_catalog');
            $selected = $this->transitions[$transition];
            $pending = array_values(array_intersect($pending, $selected));
            $available = array_fill_keys(array_keys($history), true);
            foreach ($pending as $id) {
                foreach ($this->catalog[$id]['depends'] as $dependency) if (!isset($available[$dependency])) throw new DewawiMigrationException('bundle_predecessor_not_applied');
                $available[$id] = true;
            }
        }
        return ['baseline' => isset($history[self::BASELINE]) ? 'completed' : 'verified_not_registered', 'history' => array_values($history), 'pending' => $pending];
    }

    private function createHistory(): void
    {
        $this->db->query('CREATE TABLE IF NOT EXISTS ' . self::HISTORY . " (
            migration_id varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            checksum char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            definition_checksum char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            status varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            started_at datetime NOT NULL,
            completed_at datetime DEFAULT NULL,
            statement_number int unsigned NOT NULL DEFAULT 0,
            error_code varchar(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
            PRIMARY KEY (migration_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private function start(string $id, string $checksum, string $definition): void
    {
        $this->db->insert(self::HISTORY, ['migration_id' => $id, 'checksum' => $checksum, 'definition_checksum' => $definition, 'status' => 'started', 'started_at' => gmdate('Y-m-d H:i:s')]);
    }

    private function complete(string $id): void
    {
        $changed = $this->db->update(self::HISTORY, ['status' => 'completed', 'completed_at' => gmdate('Y-m-d H:i:s')], ['migration_id = ?' => $id, 'status = ?' => 'started']);
        if ($changed !== 1) throw new DewawiMigrationException('completion_not_recorded: ' . $id);
    }

    public function baselinePlan(string $installation): array
    {
        if (!$this->locked) throw new DewawiMigrationException('migration_lock_required');
        $plan = $this->executionPlan($installation, 'baseline');
        $plan['schema'] = self::digest($this->verifyBaseline());
        return $plan;
    }

    public function registerApprovedBaseline(array $approved, string $installation, callable $precondition): array
    {
        if (!hash_equals(self::digest($approved), self::digest($this->baselinePlan($installation)))) throw new DewawiMigrationException('approved_plan_changed');
        return $this->baseline($precondition);
    }

    public function baseline(?callable $precondition = null): array
    {
        $history = $this->history();
        $this->validateHistory($history);
        if (isset($history[self::BASELINE])) return $this->plan();
        $this->verifyBaseline();
        if ($precondition) $precondition();
        $this->createHistory();
        if ($precondition) $precondition();
        $checksum = hash_file('sha256', $this->reference);
        $this->start(self::BASELINE, $checksum, $checksum);
        if ($precondition) $precondition();
        $this->complete(self::BASELINE);
        return $this->plan();
    }

    private static function canonical($value)
    {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        return array_map([self::class, 'canonical'], $value);
    }

    // Snapshot reference whose installation SQL sources equal the files on disk, if any.
    public function snapshotForSources(): ?string
    {
        $sources = ['structure.sql' => hash_file('sha256', $this->source . '/structure.sql'), 'data.sql' => hash_file('sha256', $this->source . '/data.sql')];
        foreach ($this->snapshots as $id => $snapshot) {
            $reference = json_decode((string)file_get_contents($snapshot['file']), true);
            if (($reference['sources'] ?? null) !== $sources) continue;
            // Matching release sources with an unusable reference must not install without history.
            if ($snapshot['covers'] === null) throw new DewawiMigrationException('invalid_snapshot_reference: ' . $id);
            return $id;
        }
        return null;
    }

    /**
     * Records a fresh installation of a released snapshot: the frozen 1.1.8 baseline,
     * the snapshot itself and every covered migration with statement_number 0
     * (contained in the installed schema, never executed). Only an installation
     * without any history whose complete schema and initial row counts equal the
     * frozen reference qualifies; anything else stops before the first write.
     */
    public function initializeSnapshot(string $id): array
    {
        if (!$this->locked) throw new DewawiMigrationException('migration_lock_required');
        if (!isset($this->snapshots[$id])) throw new DewawiMigrationException('unknown_snapshot');
        if ($this->snapshots[$id]['covers'] === null) throw new DewawiMigrationException('invalid_snapshot_reference: ' . $id);
        if ($this->history() || (int)$this->db->fetchOne('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', ['dewawi_system_update'])) throw new DewawiMigrationException('snapshot_requires_fresh_installation');
        $reference = json_decode(file_get_contents($this->snapshots[$id]['file']), true, 512, JSON_THROW_ON_ERROR);
        $actual = self::canonical(self::schema($this->db));
        $expected = self::canonical($reference['tables']);
        if ($actual !== $expected) {
            $differences = array_keys(array_diff_key($expected, $actual) + array_diff_key($actual, $expected));
            foreach (array_intersect_key($expected, $actual) as $table => $definition) if ($actual[$table] !== $definition) $differences[] = $table;
            sort($differences);
            throw new DewawiMigrationException('snapshot_schema_mismatch: ' . implode(', ', array_slice($differences, 0, 20)));
        }
        // Initial data: exactly the rows of the installation SQL, nothing changed afterwards.
        $rows = [];
        foreach (array_keys($actual) as $table) $rows[$table] = (int)$this->db->fetchOne('SELECT COUNT(*) FROM ' . $this->db->quoteIdentifier($table));
        if ($rows !== array_map('intval', self::canonical($reference['rows']))) throw new DewawiMigrationException('snapshot_data_mismatch');
        $this->verifyBaseline();
        $this->createHistory();
        $now = gmdate('Y-m-d H:i:s');
        $baseline = hash_file('sha256', $this->reference);
        $entries = [self::BASELINE => [$baseline, $baseline], $id => [$this->snapshots[$id]['checksum'], $this->snapshots[$id]['checksum']]];
        foreach (array_keys($this->snapshots[$id]['covers']) as $covered) $entries[$covered] = [$this->catalog[$covered]['checksum'], $this->catalog[$covered]['definition']];
        $this->db->beginTransaction();
        try {
            if ($this->history()) throw new DewawiMigrationException('snapshot_requires_fresh_installation');
            foreach ($entries as $migration => [$checksum, $definition]) $this->db->insert(self::HISTORY, ['migration_id' => $migration, 'checksum' => $checksum, 'definition_checksum' => $definition, 'status' => 'completed', 'started_at' => $now, 'completed_at' => $now]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        // plan() validates the complete written history.
        return $this->plan();
    }

    public function applyApproved(array $approved, string $installation, callable $precondition, bool $single = false, ?callable $beforeMigration = null): array
    {
        if (!$this->locked) throw new DewawiMigrationException('migration_lock_required');
        if (!hash_equals(self::digest($approved), self::digest($this->executionPlan($installation)))) throw new DewawiMigrationException('approved_plan_changed');
        $precondition();
        return $this->apply(null, $precondition, $single ? 1 : null, $beforeMigration);
    }

    public function apply(?string $bundle = null, ?callable $precondition = null, ?int $limit = null, ?callable $beforeMigration = null): array
    {
        $plan = $this->plan($bundle);
        if ($plan['baseline'] !== 'completed') throw new DewawiMigrationException('explicit_baseline_registration_required');
        foreach ($limit === null ? $plan['pending'] : array_slice($plan['pending'], 0, $limit) as $id) {
            $entry = $this->catalog[$id];
            if ($beforeMigration) $beforeMigration($id);
            if ($precondition) $precondition();
            $this->verifyUnapplied($id);
            if ($precondition) $precondition();
            $this->start($id, $entry['checksum'], $entry['definition']);
            foreach ($entry['statements'] as $number => $statement) {
                $this->db->update(self::HISTORY, ['statement_number' => $number + 1], ['migration_id = ?' => $id]);
                $validated = false;
                try {
                    if ($precondition) $precondition();
                    $validated = true;
                    $this->db->query($statement);
                } catch (Throwable $error) {
                    $code = $validated ? 'sql_error' : 'precondition_failed';
                    if ($validated && $error instanceof Zend_Db_Statement_Exception && $error->getPrevious() instanceof PDOException) $code = 'sqlstate_' . preg_replace('/[^A-Z0-9]/', '', (string)$error->getPrevious()->getCode());
                    $this->db->update(self::HISTORY, ['status' => 'failed', 'error_code' => $code], ['migration_id = ?' => $id]);
                    throw new DewawiMigrationException('migration_failed: ' . $id . ' statement ' . ($number + 1) . ' ' . $code);
                }
            }
            if ($precondition) $precondition();
            $this->complete($id);
            $this->validateHistory($this->history());
        }
        return $this->plan($bundle);
    }

    public function bundle(string $transition): string
    {
        if (!isset($this->transitions[$transition])) throw new DewawiMigrationException('unknown_transition');
        $sql = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'DEWAWI: use tools/migrate.php --bundle; never import directly';\n";
        $sql .= "-- DEWAWI consolidated update: " . $transition . "\n-- Catalog-verified input for the CLI; the initial guard is never executed by the CLI.\n";
        foreach ($this->transitions[$transition] as $id) {
            $entry = $this->catalog[$id];
            $sql .= "\n-- migration " . $id . ' sha256=' . $entry['checksum'] . ' definition=' . $entry['definition'] . "\n" . $entry['sql'] . "\n;\n";
        }
        return $sql;
    }
}
