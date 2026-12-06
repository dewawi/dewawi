<?php

require_once dirname(__DIR__, 2) . '/library/DEEC/UpdateDatabase.php';
require_once dirname(__DIR__) . '/migrations/Inspector.php';

// Approval and transport around M1; SQL parsing, execution and history stay in M1.
class DewawiDatabaseUpdates
{
    private Zend_Db_Adapter_Abstract $db;
    private DEEC_UpdateDatabase $store;
    private string $catalog;
    private array $options;
    private string $root;

    public function __construct(Zend_Db_Adapter_Abstract $db, string $root, array $options = [])
    {
        if (!$db->getConnection() instanceof PDO || $db->getConnection()->getAttribute(PDO::ATTR_PERSISTENT)) throw new RuntimeException('configuration');
        $this->db = $db; $this->root = $root; $this->catalog = $root . '/install/config/migrations'; $this->options = $options;
        $this->store = new DEEC_UpdateDatabase($db);
    }

    private static function context(): array
    {
        return [(int)Zend_Registry::get('User')['id'], (int)Zend_Registry::get('Client')['id'], hash('sha256', Zend_Session::getId())];
    }

    public static function session(): Zend_Session_Namespace { return new Zend_Session_Namespace('DatabaseUpdates'); }

    public static function csrf(): string
    {
        $s = self::session();
        if ($s->context !== self::context()) { $s->context = self::context(); $s->csrf = bin2hex(random_bytes(32)); $s->job = null; }
        return $s->csrf;
    }

    private function operator(int $id): void
    {
        $u = $this->db->fetchRow('SELECT id, admin, activated, deleted FROM user WHERE id = ?', [$id]);
        if (!$u || (int)$u['admin'] !== 1 || (int)$u['activated'] !== 1 || (int)$u['deleted'] !== 0) throw new RuntimeException('authentication');
    }

    public function authorize(array $post, array $keys): void
    {
        if (!DEEC_SystemOperator::allowed()) throw new RuntimeException('authentication');
        if (array_diff(array_keys($post), $keys) || array_diff($keys, array_keys($post), ['backup', 'restore']) || !is_string($post['csrf']) || !hash_equals(self::csrf(), $post['csrf'])) throw new RuntimeException('confirmation');
        $this->operator(self::context()[0]);
    }

    private function legacy(): void
    {
        // Never supersede a configured or pinned file/worker installation, even if broken.
        if (!empty($this->options['queuePath']) || array_key_exists('statePath', $this->options)
            || @lstat($this->root . '/configs/update-storage.json') !== false || @lstat($this->root . '/configs/update-storage.ready.json') !== false) throw new RuntimeException('legacy');
        $base = getenv('DEWAWI_GOBD_REPORT_DIR');
        if ($base && @lstat($base . '/dewawi-updates-' . substr(hash('sha256', $this->root), 0, 32)) !== false) throw new RuntimeException('legacy');
    }

    private function control(): array
    {
        $c = $this->store->read('control');
        if (!is_array($c) || array_keys($c) !== ['format', 'installation', 'database'] || $c['format'] !== 1 || !is_string($c['installation']) || !preg_match('/^[a-f0-9]{32}$/D', $c['installation'])
            || (new DewawiMigrationInspector($this->db, $this->catalog))->databaseIdentity($c['installation']) !== $c['database']) throw new RuntimeException('plan_changed');
        return $c;
    }

    public function status(): array
    {
        $this->legacy();
        if (!$this->store->exists()) return ['initialized' => false, 'maintenance' => false, 'job' => null, 'last' => null, 'blocked' => false];
        $this->control();
        $last = null; $blocked = false;
        foreach ($this->store->jobs() as $item) {
            $item['state'] = $this->jobState($item);
            if (in_array($item['state'], ['running', 'failed', 'interrupted', 'manual_review'], true)) $blocked = true;
            if (!$last || ($item['created'] ?? $item['expires'] - 600) > ($last['created'] ?? $last['expires'] - 600)) $last = $item;
        }
        $id = self::session()->job;
        $job = is_string($id) ? $this->store->read('job:' . $id) : null;
        if ($job && ($job['context'] !== self::context() || $job['expires'] <= time() || $this->store->read('accepted:' . $id)
            || $this->store->read('result:' . $id) || $job['maintenance'] !== $this->store->read('maintenance'))) $job = null;
        if ($job) {
            $job['approved'] = $this->store->read('approval:' . $id) !== null;
            $current = $this->suitability($job['plan']);
            if (!$current['http']) $job = array_replace($job, $current);
            if ($job['approved'] && $job['http']) $job = array_replace($job, ['http' => false, 'reason' => 'start']);
        }
        return ['initialized' => true, 'maintenance' => $this->store->read('maintenance') !== null, 'job' => $job, 'last' => $last, 'blocked' => $blocked];
    }

    private function jobState(array $job): string
    {
        $id = $job['id'];
        $accepted = $this->store->read('accepted:' . $id);
        $result = $this->store->read('result:' . $id);
        if ($accepted) {
            if (($result['status'] ?? '') === 'failed') return 'failed';
            $inspector = new DewawiMigrationInspector($this->db, $this->catalog);
            if (($result['status'] ?? '') === 'completed') {
                $approval = $this->store->read('approval:' . $id);
                if (!is_int($accepted['at'] ?? null) || $accepted['at'] <= 0 || !is_int($result['at'] ?? null) || $result['at'] < $accepted['at']
                    || ($accepted['operator'] ?? null) !== $job['context'][0] || ($approval['operator'] ?? null) !== $job['context'][0]
                    || !in_array($accepted['transport'] ?? null, ['http', 'cli'], true)) return 'manual_review';
                try { return $inspector->executionCompleted($job['plan'], $accepted['at'], $result['at']) ? 'completed' : 'manual_review'; }
                catch (DewawiMigrationException $e) { return 'manual_review'; }
            }
            $owner = $this->db->fetchOne('SELECT IS_USED_LOCK(?)', [$inspector->lockName()]);
            if (isset($accepted['connection']) && (string)$owner === (string)$accepted['connection']) return isset($accepted['deadline']) && $accepted['deadline'] <= time() ? 'manual_review' : 'running';
            return 'interrupted';
        }
        if ($result) return ($result['status'] ?? '') === 'cancelled' ? 'cancelled' : 'manual_review';
        if ($job['expires'] <= time()) return 'expired';
        if ($this->store->read('maintenance') !== $job['maintenance']) return 'cancelled';
        return $this->store->read('approval:' . $id) ? 'approved' : 'prepared';
    }

    private function settled(): void
    {
        foreach ($this->store->jobs() as $job) {
            if ($this->store->read('accepted:' . $job['id']) && $this->jobState($job) !== 'completed') throw new RuntimeException('manual_review');
        }
    }

    private function migrator(): DewawiSqlMigrator
    {
        require_once dirname(__DIR__) . '/migrations/Migrator.php';
        return new DewawiSqlMigrator($this->db, $this->catalog);
    }

    private function plan(DewawiSqlMigrator $m, array $c): array
    {
        try { return $m->executionPlan($c['installation']); }
        catch (DewawiMigrationException $e) {
            if ($e->getMessage() !== 'explicit_baseline_registration_required') throw $e;
            return $m->baselinePlan($c['installation']);
        }
    }

    private function rights(bool $baseline): void
    {
        $database = $this->db->quoteIdentifier($this->db->fetchOne('SELECT DATABASE()')) . '.*'; $rights = [];
        foreach ($this->db->fetchAll('SHOW GRANTS') as $row) {
            if (!preg_match('/^GRANT (.+) ON (.+) TO /', (string)array_values($row)[0], $m) || !in_array($m[2], [$database, '*.*'], true)) continue;
            if ($m[1] === 'ALL PRIVILEGES') return;
            $rights = array_merge($rights, explode(', ', $m[1]));
        }
        if (array_diff($baseline ? ['SELECT', 'CREATE', 'INSERT', 'UPDATE', 'DELETE'] : ['SELECT', 'CREATE', 'ALTER', 'INDEX', 'DROP', 'INSERT', 'UPDATE', 'DELETE', 'REFERENCES'], $rights)) throw new RuntimeException('rights');
    }

    public function suitability(array $plan): array
    {
        $no = static fn(string $reason): array => ['http' => false, 'reason' => $reason];
        $limit = (int)ini_get('max_execution_time');
        if ($limit > 0 && $limit < 25) return $no('time');
        $version = $this->db->fetchOne('SELECT VERSION()');
        if (!preg_match('/^(10\.(?:5|11))\.([0-9]+).*MariaDB/i', $version, $v)
            || (int)$v[2] < ($v[1] === '10.5' ? 29 : 14)) return $no('server');
        $settings = $this->db->fetchRow('SELECT @@session.max_statement_time AS statement_time, @@session.lock_wait_timeout AS metadata_wait, @@session.innodb_lock_wait_timeout AS row_wait, @@session.alter_algorithm AS algorithm, @@default_storage_engine AS engine, @@wsrep_on AS cluster');
        if (!$settings || (int)$settings['cluster'] !== 0 || strtoupper($settings['engine']) !== 'INNODB') return $no('prerequisites');
        if (($plan['operation'] ?? '') === 'baseline') return ['http' => true, 'reason' => null];
        $sql = file_get_contents($this->catalog . '/' . $plan['pending'][0]);
        $statements = DewawiMigrationInspector::statements($sql);
        if (count($statements) > 10 || strlen($sql) > 131072) return $no('extent');
        foreach ($statements as $statement) {
            $plain = trim(preg_replace('/\/\*.*?\*\/|--[^\S\r\n][^\r\n]*|#[^\r\n]*/s', '', $statement));
            // Unknown syntax, dependencies, expressions and data movement stay on the CLI.
            if (preg_match('/^(?:INSERT|UPDATE|DELETE)\b/i', $plain)) return $no('data');
            if (preg_match('/^CREATE\s+TABLE\s+`?(\w+)`?\s*\((.+)\)\s*(?:ENGINE\s*=\s*InnoDB\s*)?(?:DEFAULT\s+CHARSET\s*=\s*\w+\s*)?(?:COLLATE\s*=\s*\w+\s*)?$/isD', $plain, $m)) {
                if (preg_match('/\b(?:SELECT|LIKE|REFERENCES|FOREIGN|PARTITION|CHECK|GENERATED|AS|TABLESPACE|DIRECTORY|UNION|CONNECTION|SLEEP|BENCHMARK)\b/i', $m[2])) return $no('ddl');
                if (preg_match("/\\bDEFAULT\\s+(?!(?:NULL|-?[0-9]+(?:\\.[0-9]+)?)(?=[\\s,)])|'[a-z0-9 _.-]*')/i", $m[2])) return $no('ddl');
                if ($this->db->fetchOne('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$m[1]])) return $no('prerequisites');
                continue;
            }
            if (!preg_match("/^ALTER\\s+TABLE\\s+`?(\\w+)`?\\s+ADD\\s+COLUMN\\s+`?\\w+`?\\s+(?:tinyint|smallint|mediumint|int|bigint|char|varchar|decimal|date|datetime|timestamp|text)(?:\\([0-9]+(?:,[0-9]+)?\\))?(?:\\s+UNSIGNED)?(?:\\s+(?:NOT\\s+)?NULL)?(?:\\s+DEFAULT\\s+(?:NULL|-?[0-9]+(?:\\.[0-9]+)?|'[a-z0-9 _.-]*'))?$/iD", $plain, $m)) return $no('ddl');
            $table = $this->db->fetchRow('SELECT ENGINE, TABLE_TYPE, ROW_FORMAT, DATA_LENGTH, INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$m[1]]);
            if (!$table || $table['TABLE_TYPE'] !== 'BASE TABLE' || $table['ENGINE'] !== 'InnoDB' || !in_array($table['ROW_FORMAT'], ['Dynamic', 'Compact', 'Redundant'], true)
                || $table['DATA_LENGTH'] === null || $table['INDEX_LENGTH'] === null) return $no('prerequisites');
            if ((int)$table['DATA_LENGTH'] + (int)$table['INDEX_LENGTH'] > 8 * 1024 * 1024) return $no('size');
            if ($this->db->fetchOne("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_TYPE IN ('FULLTEXT','SPATIAL')", [$m[1]])
                || $this->db->fetchOne('SELECT COUNT(*) FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND PARTITION_NAME IS NOT NULL', [$m[1]])) return $no('ddl');
        }
        return ['http' => true, 'reason' => null];
    }

    public function terminalCommand(array $job, string $environment): array
    {
        if ($job['http'] || !$this->store->read('approval:' . $job['id'])) return [];
        $php = $this->options['phpCliPath'] ?? null;
        if (!is_string($php) || !str_starts_with($php, '/') || !is_file($php) || !is_executable($php)) return ['error' => 'php'];
        $root = realpath($this->root); $config = realpath($this->root . '/configs/database.ini');
        if (!$root || !$config || !is_readable($config) || !is_file($root . '/tools/update-hosting.php')) return ['error' => 'config'];
        try {
            $settings = (new Zend_Config_Ini($config, $environment))->toArray();
            if (strtolower($settings['resources']['db']['adapter'] ?? '') !== 'pdo_mysql' || DEEC_UpdateMaintenance::mode($settings['systemUpdates'] ?? []) !== 'database') return ['error' => 'config'];
            $actual = $this->db->getConfig(); $configured = $settings['resources']['db']['params'];
            foreach (['host', 'port', 'unix_socket', 'username', 'password', 'dbname', 'charset'] as $key) {
                if ((string)($actual[$key] ?? '') !== (string)($configured[$key] ?? '')) return ['error' => 'config'];
            }
        } catch (Throwable $e) { return ['error' => 'config']; }
        $args = [realpath($php), $root . '/tools/update-hosting.php', '--config=' . $config, '--environment=' . $environment, '--command=execute', '--request=' . $job['id']];
        return ['command' => implode(' ', array_map('escapeshellarg', $args))];
    }

    private function preflight(array $plan): void
    {
        if (($plan['operation'] ?? '') === 'baseline' || !$plan['pending']) return;
        (new DewawiMigrationInspector($this->db, $this->catalog))->verifyUnapplied($plan['pending'][0]);
    }

    public function check(): array
    {
        $this->legacy();
        return (new DewawiMigrationInspector($this->db, $this->catalog))->inspect();
    }

    public function prepare(): void
    {
        $this->legacy();
        $this->rights(true);
        $installation = bin2hex(random_bytes(16));
        $this->store->initialize(['format' => 1, 'installation' => $installation, 'database' => (new DewawiMigrationInspector($this->db, $this->catalog))->databaseIdentity($installation)]);
        $this->store->exclusive(function(): void {
            $c = $this->control(); $this->settled();
            $m = $this->migrator();
            $m->locked(function() use ($m, $c): void {
                $plan = $this->plan($m, $c);
                if (!$plan['pending']) return;
                $this->preflight($plan);
                $this->rights(($plan['operation'] ?? '') === 'baseline');
                if (!$this->store->read('maintenance')) $this->store->write('maintenance', ['id' => bin2hex(random_bytes(16)), 'since' => time()]);
                $id = bin2hex(random_bytes(16));
                $this->store->write('job:' . $id, ['id' => $id, 'context' => self::context(), 'created' => microtime(true), 'expires' => time() + 600, 'plan' => $plan,
                    'maintenance' => $this->store->read('maintenance')] + $this->suitability($plan));
                self::session()->job = $id;
            });
        });
    }

    public function execute(string $id, array $evidence, bool $cli = false): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('confirmation');
        $this->legacy();
        $this->store->exclusive(function() use ($id, $evidence, $cli): void {
            $c = $this->control(); $this->settled();
            $job = $this->store->read('job:' . $id);
            if (!$job || $job['expires'] <= time() || (!$cli && ($job['context'] !== self::context() || self::session()->job !== $id))) throw new RuntimeException('confirmation');
            if ($this->store->read('accepted:' . $id) || $this->store->read('result:' . $id)) throw new RuntimeException('manual_review');
            if ($cli) $evidence = $this->store->read('approval:' . $id) ?? [];
            $baseline = ($job['plan']['operation'] ?? '') === 'baseline';
            $this->rights($baseline);
            foreach (['backup', 'restore'] as $key) {
                $reference = $evidence[$key] ?? null;
                if ($reference !== null && !is_string($reference)) throw new RuntimeException('evidence');
                if (is_string($reference) && trim($reference) === '') $reference = null;
                if ($reference !== null && !preg_match('/^[\pL\pN][\pL\pN .:_\/\-]{2,159}$/uD', $reference)) throw new RuntimeException('evidence');
                $evidence[$key] = $reference;
            }
            if (($evidence['confirm'] ?? '') !== '1' || ($evidence['writers'] ?? '') !== '1' || ($baseline && ($evidence['historical'] ?? '') !== '1')) throw new RuntimeException('evidence');
            if ($baseline && (!is_string($evidence['historical_reference'] ?? null) || !preg_match('/^[\pL\pN][\pL\pN .:_\/\-]{2,159}$/uD', $evidence['historical_reference']))) throw new RuntimeException('evidence');
            $this->operator($job['context'][0]);
            $m = $this->migrator();
            $m->locked(function() use ($m, $job, $id, $evidence, $c, $cli): void {
                if (DewawiMigrationInspector::digest($this->plan($m, $c)) !== DewawiMigrationInspector::digest($job['plan']) || $this->store->read('maintenance') !== $job['maintenance']) throw new RuntimeException('plan_changed');
                $this->preflight($job['plan']);
                $approval = $this->store->read('approval:' . $id);
                if ($approval && array_intersect_key($approval, $evidence) !== $evidence) throw new RuntimeException('confirmation');
                if (!$approval) $this->store->write('approval:' . $id, $evidence + ['operator' => $job['context'][0], 'at' => time()]);
                if (!$cli && (!$job['http'] || !$this->suitability($job['plan'])['http'])) return;
                $statementLimit = str_contains($this->db->fetchOne('SELECT VERSION()'), 'MariaDB') ? (float)$this->db->fetchOne('SELECT @@session.max_statement_time') : null;
                $waits = $this->db->fetchRow('SELECT @@session.lock_wait_timeout AS metadata_wait, @@session.innodb_lock_wait_timeout AS row_wait');
                $this->db->query('SET SESSION lock_wait_timeout = ' . min(3, (int)$waits['metadata_wait']) . ', innodb_lock_wait_timeout = ' . min(3, (int)$waits['row_wait']));
                if (!$cli) {
                    $remaining = (int)ini_get('max_execution_time');
                    if ($remaining > 0 && $remaining - (microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) < 25) throw new RuntimeException('alternative');
                    $this->db->query("SET SESSION alter_algorithm = 'INSTANT'");
                    ignore_user_abort(true);
                }
                $deadline = microtime(true) + ($cli ? 3600 : 20);
                $guard = function() use ($job, $c, $deadline, $cli, $statementLimit): void {
                    if (microtime(true) >= $deadline || $this->control() !== $c || $this->store->read('maintenance') !== $job['maintenance']) throw new RuntimeException('expired');
                    $this->operator($job['context'][0]);
                    if ($statementLimit !== null) {
                        $seconds = min($cli ? 3600 : 5, max(0.001, $deadline - microtime(true)));
                        if ($statementLimit > 0) $seconds = min($seconds, $statementLimit);
                        $this->db->query(sprintf('SET SESSION max_statement_time = %.6F', $seconds));
                    }
                };
                $guard();
                if ($job['expires'] <= time()) throw new RuntimeException('confirmation');
                $this->store->write('accepted:' . $id, ['at' => time(), 'operator' => $job['context'][0], 'transport' => $cli ? 'cli' : 'http', 'connection' => (int)$this->db->fetchOne('SELECT CONNECTION_ID()'), 'deadline' => (int)$deadline]);
                try {
                    if (($job['plan']['operation'] ?? '') === 'baseline') $m->registerApprovedBaseline($job['plan'], $c['installation'], $guard);
                    else $m->applyApproved($job['plan'], $c['installation'], $guard, true);
                    $this->store->write('result:' . $id, ['status' => 'completed', 'at' => time()]);
                    $this->store->finish(); if (!$cli) self::session()->job = null;
                } catch (Throwable $e) {
                    if (!$this->store->read('result:' . $id)) $this->store->write('result:' . $id, ['status' => 'failed', 'at' => time()]);
                    throw new RuntimeException('manual_review');
                }
            });
        });
    }

    public function finish(): void
    {
        $this->legacy();
        $this->store->exclusive(function(): void {
            $this->control(); $this->settled();
            $report = (new DewawiMigrationInspector($this->db, $this->catalog))->inspect();
            if (array_diff($report['issues'], ['history_missing', 'baseline_missing'])) throw new RuntimeException('manual_review');
            foreach ($this->store->jobs() as $job) {
                if (!$this->store->read('accepted:' . $job['id']) && !$this->store->read('result:' . $job['id'])) $this->store->write('result:' . $job['id'], ['status' => 'cancelled', 'at' => time()]);
            }
            $this->store->finish(); self::session()->job = null;
        });
    }
}
