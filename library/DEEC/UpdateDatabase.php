<?php

// The gate connection keeps its row lock while DDL commits on the application connection.
class DEEC_UpdateDatabase
{
    const OPERATOR_MIGRATION = '1.1.9-1.2.0/038-user-system-operator.sql';
    const TABLE = 'dewawi_system_update';
    private Zend_Db_Adapter_Abstract $db;
    private static ?Zend_Db_Adapter_Abstract $lease = null;
    private static bool $exclusive = false;
    private static bool $maintenance = false;

    public function __construct(Zend_Db_Adapter_Abstract $db) { $this->db = $db; }

    public function exists(): bool
    {
        $table = $this->db->fetchRow('SELECT ENGINE, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [self::TABLE]);
        if (!$table) return false;
        $columns = $this->db->fetchAll('SHOW COLUMNS FROM ' . self::TABLE);
        $keys = $this->db->fetchAll('SHOW INDEX FROM ' . self::TABLE);
        if ($table['ENGINE'] !== 'InnoDB' || $table['TABLE_TYPE'] !== 'BASE TABLE' || count($columns) !== 2
            || $columns[0]['Field'] !== 'id' || $columns[0]['Type'] !== 'varchar(191)' || $columns[0]['Null'] !== 'NO'
            || $columns[1]['Field'] !== 'payload' || $columns[1]['Type'] !== 'mediumtext' || $columns[1]['Null'] !== 'NO'
            || count($keys) !== 1 || $keys[0]['Key_name'] !== 'PRIMARY' || $keys[0]['Column_name'] !== 'id') throw new RuntimeException('configuration');
        return true;
    }

    public function initialize(array $control): void
    {
        $name = 'dewawi-update-setup:' . substr(hash('sha256', $this->db->fetchOne('SELECT DATABASE()')), 0, 32);
        if ((int)$this->db->fetchOne('SELECT GET_LOCK(?, 0)', [$name]) !== 1) throw new RuntimeException('busy');
        try {
            if ($this->exists()) { $this->read('control'); return; }
            $this->db->query('CREATE TABLE ' . self::TABLE . ' (id varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, payload mediumtext NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $this->db->beginTransaction();
            try {
                $this->write('gate', []); $this->write('control', $control);
                $this->db->commit();
            } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
        } finally { $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$name]); }
    }

    public function read(string $id): ?array
    {
        $value = $this->db->fetchOne('SELECT payload FROM ' . self::TABLE . ' WHERE id = ?', [$id]);
        if ($value === false) return null;
        $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) throw new RuntimeException('configuration');
        return $decoded;
    }

    public function write(string $id, array $value): void
    {
        $this->db->insert(self::TABLE, ['id' => $id, 'payload' => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
    }

    /**
     * The maintenance row while it blocks ordinary work. An execution start writes a marker with its job and drain
     * deadline ('until') before draining the gate; a marker that was never accepted stops blocking at that deadline,
     * so an aborted start cannot pause the installation for good. Every other row blocks until it is removed.
     */
    public function active(): ?array
    {
        $row = $this->read('maintenance');
        if (!$row || !array_key_exists('job', $row)) return $row;
        if (!is_string($row['job']) || !preg_match('/^[a-f0-9]{32}$/D', $row['job']) || !is_int($row['until'] ?? null)) return $row;
        return $row['until'] >= time() || $this->read('accepted:' . $row['job']) !== null ? $row : null;
    }

    // Inserts the maintenance row unless one exists (the primary key serializes concurrent starts).
    public function claim(array $row): bool
    {
        try { $this->write('maintenance', $row); return true; }
        catch (Zend_Db_Statement_Exception $e) {
            if ($e->getPrevious() instanceof PDOException && (int)($e->getPrevious()->errorInfo[1] ?? 0) === 1062) return false;
            throw $e;
        }
    }

    public function jobs(): array
    {
        $rows = $this->db->fetchCol('SELECT payload FROM ' . self::TABLE . " WHERE id LIKE 'job:%' ORDER BY id");
        return array_map(static fn($value): array => json_decode($value, true, 512, JSON_THROW_ON_ERROR), $rows);
    }

    private static function connection(Zend_Db_Adapter_Abstract $db): Zend_Db_Adapter_Abstract
    {
        $config = $db->getConfig(); $config['persistent'] = false; $config['driver_options'][PDO::ATTR_PERSISTENT] = false;
        $gate = Zend_Db::factory('Pdo_Mysql', $config);
        $gate->query('SET SESSION innodb_lock_wait_timeout = 3');
        $gate->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $gate->beginTransaction();
        return $gate;
    }

    public function exclusive(callable $action)
    {
        self::release();
        $gate = self::connection($this->db);
        try {
            if ($gate->fetchOne('SELECT payload FROM ' . self::TABLE . " WHERE id = 'gate' FOR UPDATE") !== '[]') throw new RuntimeException('configuration');
            self::$exclusive = true;
            return $action();
        } finally { self::$exclusive = false; $gate->rollBack(); $gate->closeConnection(); }
    }

    public static function enter(array $settings, bool $updateRoute, bool $designation = false): void
    {
        if (strtolower($settings['adapter'] ?? '') !== 'pdo_mysql') throw new RuntimeException('configuration');
        $params = $settings['params']; $params['persistent'] = false; $params['driver_options'][PDO::ATTR_PERSISTENT] = false;
        $db = Zend_Db::factory('Pdo_Mysql', $params); $store = new self($db);
        // Normal operation after migration 038 waits for an explicitly designated operator, whichever path ran it.
        if (!$updateRoute && !$designation && !self::operatorReady($db)) throw new RuntimeException('operator_required');
        if (!$store->exists()) return;
        $control = $store->read('control');
        if (!$control || array_keys($control) !== ['format', 'installation', 'database'] || $control['format'] !== 1
            || !is_string($control['installation']) || !preg_match('/^[a-f0-9]{32}$/D', $control['installation'])
            || !is_string($control['database']) || !preg_match('/^[a-f0-9]{64}$/D', $control['database'])) throw new RuntimeException('configuration');
        if (!$updateRoute) {
            $gate = self::connection($db);
            try {
                if ($gate->fetchOne('SELECT payload FROM ' . self::TABLE . " WHERE id = 'gate' LOCK IN SHARE MODE") !== '[]') throw new RuntimeException('configuration');
                self::$lease = $gate;
                register_shutdown_function([self::class, 'release']);
            } catch (Throwable $e) { $gate->rollBack(); throw $e; }
        }
        $active = $store->active();
        // A completed update that waited only for the designation of an operator (docs/operators.md) ends with it.
        if (($active['awaiting'] ?? null) === 'operator') {
            require_once __DIR__ . '/SystemOperator.php';
            if (DEEC_SystemOperator::count($db) > 0) { $store->finish($active); $active = $store->active(); }
        }
        self::$maintenance = $active !== null;
        // The designation of an operator (DEEC_UpdateMaintenance::enter()) runs during the maintenance that waits for it.
        if (self::$maintenance && !$updateRoute && !($designation && ($active['awaiting'] ?? null) === 'operator')) { self::release(); throw new RuntimeException('maintenance'); }
    }

    // Ends maintenance; with $row only while that exact row is still the maintenance (an own or stale start marker).
    public function finish(?array $row = null): void
    {
        if ($row === null) { $this->db->delete(self::TABLE, ['id = ?' => 'maintenance']); return; }
        $stored = $this->db->fetchOne('SELECT payload FROM ' . self::TABLE . " WHERE id = 'maintenance'");
        if ($stored !== false && json_decode($stored, true, 512, JSON_THROW_ON_ERROR) === $row) $this->db->delete(self::TABLE, ['id = ?' => 'maintenance', 'payload = ?' => $stored]);
    }

    /**
     * Whether $exception reports a missing table or column while the database update of the installed code is pending:
     * a migration of the catalog has neither completed nor been covered by a release snapshot (no history: nothing has
     * run). Such requests are answered as unavailable until the update instead of failing; nothing runs SQL here.
     */
    public static function schemaPending(Throwable $exception): bool
    {
        for ($cause = $exception; $cause && !preg_match('/\b42S(?:02|22)\b/', $cause->getMessage() . ' ' . $cause->getCode()); $cause = $cause->getPrevious());
        $registry = json_decode((string)@file_get_contents(dirname(__DIR__, 2) . '/install/config/migrations/registry.json'), true);
        if (!$cause || !is_array($registry['transitions'] ?? null)) return false;
        try {
            $done = Zend_Db_Table::getDefaultAdapter()->fetchCol("SELECT migration_id FROM dewawi_schema_migration WHERE status = 'completed'");
        } catch (Zend_Db_Exception $error) {
            return str_contains($error->getMessage(), '42S02');
        }
        $snapshot = '0';
        foreach ($done as $id) if (str_starts_with($id, 'snapshot/')) $snapshot = substr($id, strlen('snapshot/'));
        foreach ($registry['transitions'] as $transition) {
            if (!version_compare((string)$transition['to'], $snapshot, '>')) continue;
            foreach ($transition['migrations'] as $migration) if (!in_array($transition['from'] . '-' . $transition['to'] . '/' . $migration['file'], $done, true)) return true;
        }
        return false;
    }

    /**
     * The status for a failed request: 503 instead of $code 500 while schemaPending($exception), with the headers of a
     * temporary unavailability; for the controllers that answer their own failures.
     */
    public static function unavailable(Zend_Controller_Response_Abstract $response, Throwable $exception, int $code): int
    {
        if ($code !== 500 || !self::schemaPending($exception)) return $code;
        $response->setHeader('Retry-After', '60', true)->setHeader('Cache-Control', 'no-store', true);
        return 503;
    }

    /**
     * Whether normal operation may run as far as operators go: until migration 038 is recorded, every active administrator
     * keeps the update page as in 1.1.9 (new installations designate the installer account); after it only once at least
     * one active operator has been designated explicitly (docs/operators.md).
     */
    public static function operatorReady(Zend_Db_Adapter_Abstract $db): bool
    {
        require_once __DIR__ . '/SystemOperator.php';
        try {
            $ran = $db->fetchOne("SELECT COUNT(*) FROM dewawi_schema_migration WHERE migration_id = ? AND status = 'completed'", [self::OPERATOR_MIGRATION]);
        } catch (Zend_Db_Exception $error) {
            if (str_contains($error->getMessage(), '42S02')) return true;
            throw $error;
        }
        return !$ran || DEEC_SystemOperator::count($db) > 0;
    }

    // Keeps the maintenance $row of a completed update until an operator is designated; enter() then ends it.
    public function awaitOperator(array $row): void
    {
        $this->db->update(self::TABLE, ['payload' => json_encode($row + ['awaiting' => 'operator'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)], ['id = ?' => 'maintenance', 'payload = ?' => json_encode($row, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
    }

    public static function exclusiveHeld(): bool { return self::$exclusive; }
    public static function maintenance(): bool { return self::$maintenance; }
    public static function release(): void
    {
        if (self::$lease) { self::$lease->rollBack(); self::$lease->closeConnection(); self::$lease = null; }
    }
}
