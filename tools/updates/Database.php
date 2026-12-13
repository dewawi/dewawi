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

    // Stable, user-facing error categories; anything unknown stays a generic verification failure.
    public const CODES = ['busy', 'authentication', 'rights', 'confirmation', 'evidence', 'expired', 'alternative', 'legacy', 'plan_changed', 'ambiguous', 'integrity', 'manual_review', 'verification',
        'smtp_blocked', 'smtp_acceptance', 'maintenance_required', 'maintenance_mismatch'];

    public static function code(Throwable $error): string
    {
        $message = explode(':', $error->getMessage(), 2)[0];
        if (in_array($message, self::CODES, true)) return $message;
        if ($message === 'migration_lock_busy') return 'busy';
        if (in_array($message, ['unresolved_migration', 'migration_failed', 'completion_not_recorded'], true)) return 'manual_review';
        if (in_array($message, ['approved_plan_changed', 'approved_history_changed', 'execution_time_mismatch'], true)) return 'plan_changed';
        if ($error instanceof DewawiMigrationException) return 'integrity';
        // Row or metadata lock wait timeouts: other requests or workers still hold the shared gate.
        for ($cause = $error; $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException && (int)($cause->errorInfo[1] ?? 0) === 1205) return 'busy';
        }
        return 'verification';
    }

    // Plain CLI summary per category; codes before durable acceptance never started SQL.
    public static function cliMessage(string $code): string
    {
        $messages = [
            'busy' => 'another update step or a running request/worker (for example the mail worker) still holds the installation gate. Wait a minute and run the same command again.',
            'authentication' => 'the approving administrator is no longer an active administrator. Approve the update again with an authorized account.',
            'rights' => 'the database account lacks privileges required for this update. Have the operator grant them on this database only.',
            'confirmation' => 'the request is unknown, already completed or cancelled, or no longer valid. Reload the update page in the browser.',
            'evidence' => 'the request has not been approved in the browser. Approve it there first.',
            'expired' => 'the start window of this approval has expired. Prepare and approve the update again in the browser.',
            'legacy' => 'an existing file-based or worker update configuration must be reviewed first.',
            'plan_changed' => 'the database or the migration catalog changed since approval. Prepare a new update plan in the browser.',
            'ambiguous' => 'objects of a not yet recorded migration already exist. A technical review is required; nothing is registered or repaired automatically.',
            'integrity' => 'the migration catalog, history or schema does not match the verified references. A technical review is required.',
            'manual_review' => 'a migration failed, was interrupted or could not be verified. Maintenance stays active. Do not run the command again; inspect the update page and the migration history.',
        ];
        $pre = !in_array($code, ['manual_review', 'verification'], true) ? ' This run executed no migration.' : '';
        return 'Database update stopped [' . $code . ']: ' . ($messages[$code] ?? 'verification failed. Inspect the update page and the migration history; success is never assumed.') . $pre . "\n";
    }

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
        if (array_diff(array_keys($post), $keys) || array_diff($keys, array_keys($post), ['backup', 'restore', 'historical', 'historical_reference', 'smtp_accept']) || !is_string($post['csrf']) || !hash_equals(self::csrf(), $post['csrf'])) throw new RuntimeException('confirmation');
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

    /**
     * Readiness of the stored SMTP passwords (null before migration 004) with 'open': attention keys that no earlier
     * explicit release accepted. Normal operation is only released without them; see DEEC_Mail_SmtpConversion.
     */
    public function smtp(): ?array
    {
        $readiness = DEEC_Mail_SmtpConversion::check($this->db);
        if ($readiness) $readiness['open'] = array_values(array_diff($readiness['attention'], $this->accepted()));
        return $readiness;
    }

    // Attention keys accepted by the latest explicit release.
    private function accepted(): array
    {
        if (!$this->store->exists()) return [];
        $latest = null;
        foreach ($this->db->fetchCol('SELECT payload FROM ' . DEEC_UpdateDatabase::TABLE . " WHERE id LIKE 'smtp-release:%'") as $payload) {
            $record = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
            if (!$latest || $record['at'] >= $latest['at']) $latest = $record;
        }
        return $latest['attention'] ?? [];
    }

    // Records an explicit release of the current SMTP readiness (or refuses it) before maintenance ends.
    private function releaseSmtp(?string $accept, int $operator): void
    {
        $release = DEEC_Mail_SmtpConversion::release(DEEC_Mail_SmtpConversion::check($this->db), $this->accepted(), $accept);
        if ($release) $this->store->write('smtp-release:' . bin2hex(random_bytes(16)), $release + ['operator' => $operator, 'maintenance' => $this->store->read('maintenance')['id'] ?? null]);
    }

    /**
     * Runs a data step of the update (the SMTP password conversion) inside the active maintenance $id while holding the
     * installation gate exclusively: no request, worker or other update step runs meanwhile. Refused without that
     * maintenance, for another installation or database, and while a migration is unsettled.
     */
    public function maintained(string $id, callable $action)
    {
        $this->legacy();
        if (!$this->store->exists()) throw new RuntimeException('maintenance_required');
        return $this->store->exclusive(function() use ($id, $action) {
            $this->control(); $this->settled();
            $maintenance = $this->store->read('maintenance');
            if (!$maintenance) throw new RuntimeException('maintenance_required');
            if (!hash_equals((string)$maintenance['id'], $id)) throw new RuntimeException('maintenance_mismatch');
            return $action();
        });
    }

    public function status(): array
    {
        $this->legacy();
        if (!$this->store->exists()) return ['initialized' => false, 'maintenance' => false, 'maintenance_id' => null, 'job' => null, 'last' => null, 'blocked' => false, 'remainder' => false, 'smtp' => $this->smtp()];
        $this->control();
        $last = null; $blocked = false; $remainder = false;
        foreach ($this->store->jobs() as $item) {
            $item['state'] = $this->jobState($item);
            $item['targets'] = self::targets($item);
            $item['progress'] = null;
            if ($this->store->read('accepted:' . $item['id'])) {
                try { $item['progress'] = $this->progress($item); } catch (Throwable $e) { /* Unverifiable history must not imply progress. */ }
            }
            if ($item['state'] === 'partial' || ($item['state'] === 'continued' && (!$item['progress'] || !$item['progress']['valid'] || !$item['progress']['complete']))) $remainder = true;
            if (in_array($item['state'], ['running', 'failed', 'interrupted', 'manual_review'], true)) $blocked = true;
            if (!$last || ($item['created'] ?? $item['expires'] - 600) > ($last['created'] ?? $last['expires'] - 600)) $last = $item;
        }
        $id = self::session()->job;
        $job = is_string($id) ? $this->store->read('job:' . $id) : null;
        if ($job && ($job['context'] !== self::context() || $job['expires'] <= time() || $this->store->read('accepted:' . $id)
            || $this->store->read('result:' . $id) || $job['maintenance'] !== $this->store->read('maintenance'))) $job = null;
        if ($job) {
            $job['approved'] = $this->store->read('approval:' . $id) !== null;
            $job['targets'] = self::targets($job);
            $current = $this->suitability(array_replace($job['plan'], ['pending' => $job['targets']]));
            if (!$current['http']) $job = array_replace($job, $current);
            if ($job['approved'] && $job['http']) $job = array_replace($job, ['http' => false, 'reason' => 'start']);
        }
        return ['initialized' => true, 'maintenance' => $this->store->read('maintenance') !== null, 'maintenance_id' => $this->store->read('maintenance')['id'] ?? null,
            'job' => $job, 'last' => $last, 'blocked' => $blocked, 'remainder' => $remainder, 'smtp' => $this->smtp()];
    }

    public static function targets(array $job): array
    {
        $scope = $job['scope'] ?? 'single';
        if (!in_array($scope, ['single', 'all'], true) || ($scope === 'all' ? ($job['plan']['m2g_scope'] ?? null) !== 'all' : isset($job['plan']['m2g_scope'])) || (($job['plan']['operation'] ?? '') === 'baseline' && $scope !== 'single')) throw new RuntimeException('plan_changed');
        return $scope === 'all' ? $job['plan']['pending'] : array_slice($job['plan']['pending'], 0, 1);
    }

    private function progress(array $job, ?int $finished = null, ?array $targets = null): array
    {
        $accepted = $this->store->read('accepted:' . $job['id']);
        $approval = $this->store->read('approval:' . $job['id']);
        if (!is_int($accepted['at'] ?? null) || $accepted['at'] <= 0 || ($accepted['operator'] ?? null) !== $job['context'][0]
            || ($approval['operator'] ?? null) !== $job['context'][0] || !in_array($accepted['transport'] ?? null, ['http', 'cli'], true)
            || ($approval['scope'] ?? 'single') !== ($job['scope'] ?? 'single') || ($accepted['scope'] ?? 'single') !== ($job['scope'] ?? 'single')) throw new RuntimeException('manual_review');
        foreach ([$approval, $accepted] as $record) {
            if ((isset($record['plan']) || ($job['scope'] ?? 'single') === 'all') && ($record['plan'] ?? null) !== DewawiMigrationInspector::digest($job['plan'])) throw new RuntimeException('plan_changed');
        }
        return (new DewawiMigrationInspector($this->db, $this->catalog))->executionProgress($job['plan'], $targets ?? self::targets($job), $accepted['at'], $finished);
    }

    private function jobState(array $job): string
    {
        $id = $job['id'];
        $accepted = $this->store->read('accepted:' . $id);
        $result = $this->store->read('result:' . $id);
        if ($accepted) {
            try {
                if ($continued = $this->store->read('continuation:' . $id)) {
                    $next = $this->store->read('job:' . $continued['job']);
                    $proof = $this->progress($job, $continued['at'], array_slice(self::targets($job), 0, $continued['completed']));
                    if (($job['scope'] ?? '') !== 'all' || !is_int($continued['completed']) || $continued['completed'] < 0 || $continued['completed'] >= count(self::targets($job)) || !$next || !$proof['complete'] || !hash_equals($continued['history'], $proof['history'])
                        || !hash_equals($continued['plan'], DewawiMigrationInspector::digest($next['plan'])) || !hash_equals($continued['history'], $next['plan']['history'])) return 'manual_review';
                    return 'continued';
                }
                $owner = $this->db->fetchOne('SELECT IS_USED_LOCK(?)', [(new DewawiMigrationInspector($this->db, $this->catalog))->lockName()]);
                if (!$result && isset($accepted['connection']) && (string)$owner === (string)$accepted['connection']) return isset($accepted['deadline']) && $accepted['deadline'] <= time() ? 'manual_review' : 'running';
                $progress = $this->progress($job, $result['at'] ?? null);
                if (($result['status'] ?? '') === 'completed') return is_int($result['at'] ?? null) && $result['at'] >= $accepted['at'] && $progress['valid'] && $progress['complete'] ? 'completed' : 'manual_review';
                if (($job['scope'] ?? '') === 'all' && (!$result || ($result['status'] ?? '') === 'failed') && $progress['valid'] && !$progress['complete']) return 'partial';
                return ($result['status'] ?? '') === 'failed' ? 'failed' : 'interrupted';
            } catch (Throwable $e) { return 'manual_review'; }
        }
        if ($result) return ($result['status'] ?? '') === 'cancelled' ? 'cancelled' : 'manual_review';
        if ($job['expires'] <= time()) return 'expired';
        if ($this->store->read('maintenance') !== $job['maintenance']) return 'cancelled';
        return $this->store->read('approval:' . $id) ? 'approved' : 'prepared';
    }

    private function settled(bool $allowRemainder = false): array
    {
        $partial = [];
        foreach ($this->store->jobs() as $job) {
            if (!$this->store->read('accepted:' . $job['id'])) continue;
            $state = $this->jobState($job);
            if ($state === 'partial' && $allowRemainder) { $partial[] = $job; continue; }
            if ($state === 'continued' && !$allowRemainder) {
                $proof = $this->progress($job);
                if (!$proof['valid'] || !$proof['complete']) throw new RuntimeException('manual_review');
            }
            if (!in_array($state, ['completed', 'continued'], true)) throw new RuntimeException('manual_review');
        }
        return $partial;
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
        $sql = '';
        foreach ($plan['pending'] as $id) $sql .= file_get_contents($this->catalog . '/' . $id) . "\n;\n";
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

    private function preflight(array $plan, ?array $targets = null): void
    {
        if (($plan['operation'] ?? '') === 'baseline' || !$plan['pending']) return;
        $inspector = new DewawiMigrationInspector($this->db, $this->catalog);
        foreach ($targets ?? $plan['pending'] as $id) $inspector->verifyUnapplied($id);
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
            $c = $this->control(); $partial = $this->settled(true);
            $m = $this->migrator();
            $m->locked(function() use ($m, $c, $partial): void {
                $plan = $this->plan($m, $c);
                if (!$plan['pending']) {
                    // Without pending migrations maintenance is only needed for the conversion of stored SMTP passwords.
                    if (!$this->store->read('maintenance') && (DEEC_Mail_SmtpConversion::check($this->db)['blocking'] ?? [])) $this->store->write('maintenance', ['id' => bin2hex(random_bytes(16)), 'since' => time()]);
                    return;
                }
                if (($plan['operation'] ?? '') !== 'baseline') $plan['m2g_scope'] = 'all';
                $this->preflight($plan);
                $this->rights(($plan['operation'] ?? '') === 'baseline');
                if (!$this->store->read('maintenance')) $this->store->write('maintenance', ['id' => bin2hex(random_bytes(16)), 'since' => time()]);
                $id = bin2hex(random_bytes(16));
                $this->store->write('job:' . $id, ['id' => $id, 'context' => self::context(), 'created' => microtime(true), 'scope' => ($plan['operation'] ?? '') === 'baseline' ? 'single' : 'all', 'expires' => time() + 600, 'plan' => $plan,
                    'maintenance' => $this->store->read('maintenance')] + $this->suitability($plan));
                foreach ($partial as $previous) {
                    $proof = $this->progress($previous);
                    $this->store->write('continuation:' . $previous['id'], ['job' => $id, 'at' => time(), 'completed' => $proof['completed'],
                        'history' => $proof['history'], 'plan' => DewawiMigrationInspector::digest($plan)]);
                }
                self::session()->job = $id;
            });
        });
    }

    /** Returns whether normal operation was released; it stays in maintenance while stored SMTP passwords are not ready. */
    public function execute(string $id, array $evidence, bool $cli = false): bool
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('confirmation');
        $this->legacy();
        return (bool)$this->store->exclusive(function() use ($id, $evidence, $cli): bool {
            $c = $this->control(); $this->settled(true);
            $job = $this->store->read('job:' . $id);
            if (!$job || (!$cli && ($job['context'] !== self::context() || self::session()->job !== $id))) throw new RuntimeException('confirmation');
            if ($job['expires'] <= time()) throw new RuntimeException('expired');
            $settledResult = $this->store->read('result:' . $id);
            // A completed or cancelled request is simply no longer usable; anything else needs review.
            if ($this->store->read('accepted:' . $id) || $settledResult) throw new RuntimeException(in_array($settledResult['status'] ?? '', ['completed', 'cancelled'], true) ? 'confirmation' : 'manual_review');
            // Keep legacy approvals intact; new approvals carry no historical data review claims.
            if ($cli) $evidence = $this->store->read('approval:' . $id) ?? [];
            else unset($evidence['historical'], $evidence['historical_reference']);
            $targets = self::targets($job);
            $baseline = ($job['plan']['operation'] ?? '') === 'baseline';
            $this->rights($baseline);
            foreach (['backup', 'restore'] as $key) {
                $reference = $evidence[$key] ?? null;
                if ($reference !== null && !is_string($reference)) throw new RuntimeException('evidence');
                if (is_string($reference) && trim($reference) === '') $reference = null;
                if ($reference !== null && !preg_match('/^[\pL\pN][\pL\pN .:_\/\-]{2,159}$/uD', $reference)) throw new RuntimeException('evidence');
                $evidence[$key] = $reference;
            }
            if (($evidence['confirm'] ?? '') !== '1' || ($evidence['writers'] ?? '') !== '1') throw new RuntimeException('evidence');
            $this->operator($job['context'][0]);
            $m = $this->migrator();
            return $m->locked(function() use ($m, $job, $id, $evidence, $c, $cli, $targets): bool {
                $currentPlan = $this->plan($m, $c);
                if (($job['scope'] ?? 'single') === 'all') $currentPlan['m2g_scope'] = 'all';
                if (DewawiMigrationInspector::digest($currentPlan) !== DewawiMigrationInspector::digest($job['plan']) || $this->store->read('maintenance') !== $job['maintenance']) throw new RuntimeException('plan_changed');
                $this->preflight($job['plan'], $targets);
                $approval = $this->store->read('approval:' . $id);
                if ($approval && (isset($approval['plan']) || ($job['scope'] ?? 'single') === 'all') && ($approval['plan'] ?? null) !== DewawiMigrationInspector::digest($job['plan'])) throw new RuntimeException('plan_changed');
                if ($approval && ($approval['scope'] ?? 'single') !== ($job['scope'] ?? 'single')) throw new RuntimeException('confirmation');
                if ($approval && array_intersect_key($approval, $evidence) !== $evidence) throw new RuntimeException('confirmation');
                if (!$approval) $this->store->write('approval:' . $id, array_replace($evidence, ['operator' => $job['context'][0], 'at' => time(), 'scope' => $job['scope'] ?? 'single', 'plan' => DewawiMigrationInspector::digest($job['plan'])]));
                if (!$cli && (!$job['http'] || !$this->suitability(array_replace($job['plan'], ['pending' => $targets]))['http'])) return false;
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
                if ($job['expires'] <= time()) throw new RuntimeException('expired');
                $this->store->write('accepted:' . $id, ['at' => time(), 'scope' => $job['scope'] ?? 'single', 'plan' => DewawiMigrationInspector::digest($job['plan']), 'operator' => $job['context'][0], 'transport' => $cli ? 'cli' : 'http', 'connection' => (int)$this->db->fetchOne('SELECT CONNECTION_ID()'), 'deadline' => (int)$deadline]);
                $verify = function(?string $next = null) use ($job, $targets, $c): void {
                    $proof = $this->progress($job);
                    if (!$proof['valid'] || ($next !== null && ($targets[$proof['completed']] ?? null) !== $next)) throw new RuntimeException('plan_changed');
                    $current = (new DewawiMigrationInspector($this->db, $this->catalog))->executionPlan($c['installation']);
                    $expected = array_replace(array_diff_key($job['plan'], ['m2g_scope' => true]), ['history' => $proof['history'], 'pending' => array_slice($job['plan']['pending'], $proof['completed'])]);
                    if (DewawiMigrationInspector::digest($current) !== DewawiMigrationInspector::digest($expected)) throw new RuntimeException('plan_changed');
                };
                try {
                    if (($job['plan']['operation'] ?? '') === 'baseline') $m->registerApprovedBaseline($job['plan'], $c['installation'], $guard);
                    else {
                        $m->applyApproved(array_diff_key($job['plan'], ['m2g_scope' => true]), $c['installation'], $guard, ($job['scope'] ?? 'single') === 'single', $verify);
                        $verify();
                    }
                    $proof = $this->progress($job, time());
                    if (!$proof['valid'] || !$proof['complete']) throw new RuntimeException('manual_review');
                    $this->store->write('result:' . $id, ['status' => 'completed', 'at' => time()]);
                } catch (Throwable $e) {
                    if (!$this->store->read('result:' . $id)) $this->store->write('result:' . $id, ['status' => 'failed', 'at' => time()]);
                    throw new RuntimeException('manual_review');
                }
                if (!$cli) self::session()->job = null;
                // Normal operation is only released automatically when stored SMTP passwords are ready for sending too;
                // otherwise maintenance stays for the conversion and the explicit release (finish).
                $smtp = $this->smtp();
                if ($smtp && ($smtp['blocking'] || $smtp['open'])) return false;
                $this->store->finish();
                return true;
            });
        });
    }

    /** Ends maintenance (releases normal operation); $accept: digest of the SMTP readiness whose limitations are accepted. */
    public function finish(?string $accept = null): void
    {
        $this->legacy();
        $this->store->exclusive(function() use ($accept): void {
            $this->control(); $this->settled();
            $report = (new DewawiMigrationInspector($this->db, $this->catalog))->inspect();
            if (array_diff($report['issues'], ['history_missing', 'baseline_missing'])) throw new RuntimeException('manual_review');
            $this->releaseSmtp($accept, self::context()[0]);
            foreach ($this->store->jobs() as $job) {
                if (!$this->store->read('accepted:' . $job['id']) && !$this->store->read('result:' . $job['id'])) $this->store->write('result:' . $job['id'], ['status' => 'cancelled', 'at' => time()]);
            }
            $this->store->finish(); self::session()->job = null;
        });
    }
}
