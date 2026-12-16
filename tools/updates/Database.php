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

    /**
     * Requests of the execution-start flow carry 'maintenance' => false: preparation and approval leave the installation
     * running and only the started execution pauses it. Older executors compare that value with the maintenance row and
     * refuse such a request before any SQL. A draft is valid for DRAFT seconds; an approval may start within WINDOW
     * seconds; the start drains the gate for at most DRAIN seconds per transport (the mail worker runs up to 270 s).
     */
    public const DRAFT = 1800, WINDOW = 600, DRAIN = ['http' => 8, 'cli' => 300];

    private static function fresh(array $job): bool { return ($job['maintenance'] ?? null) === false; }

    // New requests bind the approving user and session; update authority is installation-wide, so the selected tenant does not matter.
    private static function owns(array $job): bool
    {
        $context = self::context();
        return self::fresh($job) ? $job['context'][0] === $context[0] && $job['context'][2] === $context[2] : $job['context'] === $context;
    }

    // Stable, user-facing error categories; anything unknown stays a generic verification failure.
    public const CODES = ['busy', 'authentication', 'rights', 'confirmation', 'evidence', 'expired', 'alternative', 'legacy', 'plan_changed', 'ambiguous', 'integrity', 'manual_review', 'verification',
        'smtp_blocked', 'smtp_acceptance', 'maintenance_required', 'maintenance_mismatch', 'selection_changed', 'selection_invalid', 'key_unavailable', 'schema_missing'];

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
            'busy' => 'running requests or workers (for example the mail retrieval) did not finish within the start wait, or another update step is running. The pause was lifted again; the approval stays valid until its start deadline. Wait a minute and run the same command again.',
            'authentication' => 'the approving administrator is no longer an active administrator. Approve the update again with an authorized account.',
            'rights' => 'the database account lacks privileges required for this update. Have the operator grant them on this database only.',
            'confirmation' => 'the request is unknown, already completed or cancelled, or belongs to another browser session. Reload the update page in the browser.',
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
        $s = self::session(); $context = self::context(); $binding = [$context[0], $context[2]];
        // A tenant switch keeps the token; another user or session does not (older sessions stored the tenant too).
        if ($s->context !== $binding && $s->context !== $context) { $s->csrf = bin2hex(random_bytes(32)); $s->job = null; }
        $s->context = $binding;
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
        if (array_diff(array_keys($post), $keys) || array_diff($keys, array_keys($post), ['backup', 'restore', 'historical', 'historical_reference', 'smtp_accept', 'select']) || !is_string($post['csrf']) || !hash_equals(self::csrf(), $post['csrf'])) throw new RuntimeException('confirmation');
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

    /**
     * Approves ($action 'approve') or removes ('remove') stored SMTP settings selected on the update page; see
     * DEEC_Mail_SmtpConversion. The approval of passwords the update encrypted for their owner is a follow-up of the
     * update, also in normal operation; the removal of settings only belongs to the update maintenance. Both only under
     * the M1 lock (no migration runs meanwhile) and while the migration history and every update request are settled.
     */
    public function smtpAccounts(string $action, array $keys): array
    {
        $this->legacy();
        return $this->planned(function(DewawiMigrationInspector $m) use ($action, $keys): array {
            if ($this->store->exists()) { $this->control(); $this->settled(); }
            if ($action === 'remove' && !($this->store->exists() && $this->store->active())) throw new RuntimeException('maintenance_required');
            if (array_intersect($m->inspect()['issues'], ['unresolved', 'invalid_history', 'checksum'])) throw new RuntimeException('manual_review');
            $conversion = new DEEC_Mail_SmtpConversion($this->db);
            return $action === 'remove' ? $conversion->remove($keys) : $conversion->approve($keys);
        });
    }

    // Steps without an operator decision inside maintenance: SMTP and eBay conversion, old sessions. Each runs even when
    // another failed; a failed step is never reported as done because the readiness checked afterwards (smtp()) still
    // blocks with it, which keeps maintenance active and refuses the release.
    private function secureCredentials(): void
    {
        try { (new DEEC_Mail_SmtpConversion($this->db))->secure(); }
        catch (Throwable $e) { /* The readiness still names the open SMTP step. */ }
        try { (new DEEC_Ebay_Credentials($this->db))->secure(); }
        catch (Throwable $e) { /* The readiness still names ebay_conversion or ebay_unavailable. */ }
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
            $maintenance = $this->store->active();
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
        try { $history = (new DewawiMigrationInspector($this->db, $this->catalog))->historyDigest(); } catch (Throwable $e) { $history = null; }
        foreach ($this->store->jobs() as $item) {
            $item['state'] = $this->jobState($item, $history);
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
        if ($job && (!self::owns($job) || !in_array($this->jobState($job, $history), ['prepared', 'approved'], true))) $job = null;
        if ($job) {
            $approval = $this->store->read('approval:' . $id);
            $job['approved'] = $approval !== null;
            // Draft validity, or the start window that began with the approval; reading never extends either.
            $job['until'] = self::fresh($job) && $approval ? $approval['until'] : $job['expires'];
            $job['targets'] = self::targets($job);
            $current = $this->suitability(array_replace($job['plan'], ['pending' => $job['targets']]));
            if (!$current['http']) $job = array_replace($job, $current);
            // An approved browser start that has not run yet may be retried in the browser or run in the terminal.
            if ($job['approved'] && $job['http']) $job = array_replace($job, ['http' => false, 'reason' => 'start', 'retry' => self::fresh($job)]);
        }
        $active = $this->store->active();
        return ['initialized' => true, 'maintenance' => $active !== null, 'maintenance_id' => $active['id'] ?? null,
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

    // $history: current history digest; an unstarted execution-start request whose plan it no longer matches is obsolete.
    private function jobState(array $job, ?string $history = null): string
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
        if (self::fresh($job)) {
            if ($history !== null && !hash_equals($history, (string)($job['plan']['history'] ?? ''))) return 'cancelled';
            $approval = $this->store->read('approval:' . $id);
            if (!$approval) return $job['expires'] <= time() ? 'expired' : 'prepared';
            if (!is_int($approval['until'] ?? null) || $approval['until'] <= time()) return 'expired';
            return ($this->store->active()['job'] ?? null) === $id ? 'starting' : 'approved';
        }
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

    // Planning and approval hold only the M1 named lock; the execution class is loaded inside the drained gate.
    private function planned(callable $action)
    {
        $inspector = new DewawiMigrationInspector($this->db, $this->catalog);
        $lock = $inspector->lockName();
        if ((int)$this->db->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) throw new RuntimeException('busy');
        try { return $action($inspector); }
        finally { $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]); }
    }

    private function plan(DewawiMigrationInspector $m, array $c): array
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

    // Drafts a request for the complete pending plan without maintenance; the M1 lock serializes it with executions.
    public function prepare(): void
    {
        $this->legacy();
        $this->rights(true);
        $installation = bin2hex(random_bytes(16));
        $this->store->initialize(['format' => 1, 'installation' => $installation, 'database' => (new DewawiMigrationInspector($this->db, $this->catalog))->databaseIdentity($installation)]);
        $c = $this->control();
        $prepared = $this->planned(function(DewawiMigrationInspector $m) use ($c): bool {
            $partial = $this->settled(true);
            $plan = $this->plan($m, $c);
            if (!$plan['pending']) return false;
            if (($plan['operation'] ?? '') !== 'baseline') $plan['m2g_scope'] = 'all';
            $this->preflight($plan);
            $this->rights(($plan['operation'] ?? '') === 'baseline');
            $id = bin2hex(random_bytes(16));
            $this->store->write('job:' . $id, ['id' => $id, 'context' => self::context(), 'created' => microtime(true), 'scope' => ($plan['operation'] ?? '') === 'baseline' ? 'single' : 'all',
                'expires' => time() + self::DRAFT, 'plan' => $plan, 'maintenance' => false] + $this->suitability($plan));
            foreach ($partial as $previous) {
                $proof = $this->progress($previous);
                $this->store->write('continuation:' . $previous['id'], ['job' => $id, 'at' => time(), 'completed' => $proof['completed'],
                    'history' => $proof['history'], 'plan' => DewawiMigrationInspector::digest($plan)]);
            }
            self::session()->job = $id;
            return true;
        });
        if ($prepared || !(DEEC_Mail_SmtpConversion::check($this->db)['blocking'] ?? [])) return;
        // Without pending migrations maintenance is only needed for the conversion of stored SMTP passwords.
        $this->store->exclusive(function(): void {
            $this->control(); $this->settled(true);
            if ($this->store->active()) return;
            if ($stale = $this->store->read('maintenance')) $this->store->finish($stale);
            $this->store->write('maintenance', ['id' => bin2hex(random_bytes(16)), 'since' => time()]);
        });
    }

    // A request that was accepted or settled can never start again.
    private function unused(string $id): void
    {
        $result = $this->store->read('result:' . $id);
        // A completed or cancelled request is simply no longer usable; anything else needs review.
        if ($this->store->read('accepted:' . $id) || $result) throw new RuntimeException(in_array($result['status'] ?? '', ['completed', 'cancelled'], true) ? 'confirmation' : 'manual_review');
    }

    // Optional notes are stored as given or null; the approval and the confirmed write pause are required.
    private static function evidence(array $evidence): array
    {
        foreach (['backup', 'restore'] as $key) {
            $reference = $evidence[$key] ?? null;
            if ($reference !== null && !is_string($reference)) throw new RuntimeException('evidence');
            if (is_string($reference) && trim($reference) === '') $reference = null;
            if ($reference !== null && !preg_match('/^[\pL\pN][\pL\pN .:_\/\-]{2,159}$/uD', $reference)) throw new RuntimeException('evidence');
            $evidence[$key] = $reference;
        }
        if (($evidence['confirm'] ?? '') !== '1' || ($evidence['writers'] ?? '') !== '1') throw new RuntimeException('evidence');
        return $evidence;
    }

    // The approved plan must still be exactly the plan M1 would execute now.
    private function current(DewawiMigrationInspector $m, array $job, array $c, array $targets): void
    {
        $plan = $this->plan($m, $c);
        if (($job['scope'] ?? 'single') === 'all') $plan['m2g_scope'] = 'all';
        if (DewawiMigrationInspector::digest($plan) !== DewawiMigrationInspector::digest($job['plan'])) throw new RuntimeException('plan_changed');
        $this->preflight($job['plan'], $targets);
        $approval = $this->store->read('approval:' . $job['id']);
        if ($approval && (isset($approval['plan']) || ($job['scope'] ?? 'single') === 'all') && ($approval['plan'] ?? null) !== DewawiMigrationInspector::digest($job['plan'])) throw new RuntimeException('plan_changed');
        if ($approval && ($approval['scope'] ?? 'single') !== ($job['scope'] ?? 'single')) throw new RuntimeException('confirmation');
    }

    /**
     * Executes an approved, rechecked plan inside the drained gate and the M1 lock: guard, $startable check, durable
     * acceptance bound to $maintenance, M1 and full verification. After acceptance any failure is retained for review.
     */
    private function perform(DewawiSqlMigrator $m, array $job, array $c, bool $cli, array $targets, array $maintenance, callable $startable): void
    {
        $id = $job['id'];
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
        $guard = function() use ($job, $c, $deadline, $cli, $statementLimit, $maintenance): void {
            if (microtime(true) >= $deadline || $this->control() !== $c || $this->store->read('maintenance') !== $maintenance) throw new RuntimeException('expired');
            $this->operator($job['context'][0]);
            if ($statementLimit !== null) {
                $seconds = min($cli ? 3600 : 5, max(0.001, $deadline - microtime(true)));
                if ($statementLimit > 0) $seconds = min($seconds, $statementLimit);
                $this->db->query(sprintf('SET SESSION max_statement_time = %.6F', $seconds));
            }
        };
        $guard();
        $startable();
        $this->store->write('accepted:' . $id, ['at' => time(), 'scope' => $job['scope'] ?? 'single', 'plan' => DewawiMigrationInspector::digest($job['plan']), 'operator' => $job['context'][0], 'transport' => $cli ? 'cli' : 'http', 'connection' => (int)$this->db->fetchOne('SELECT CONNECTION_ID()'), 'deadline' => (int)$deadline]
            + (self::fresh($job) ? ['maintenance' => $maintenance['id']] : []));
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
    }

    // After an own execution the credential steps without an operator decision run; normal operation is only released
    // automatically when nothing blocks or awaits acceptance, otherwise maintenance stays for the explicit release (finish).
    private function released(bool $own): bool
    {
        if (!$own) return false;
        $this->secureCredentials();
        $smtp = $this->smtp();
        if ($smtp && ($smtp['blocking'] || $smtp['open'])) return false;
        $this->store->finish();
        return true;
    }

    /** Returns whether normal operation was released; it stays in maintenance while stored SMTP passwords are not ready. */
    public function execute(string $id, array $evidence, bool $cli = false): bool
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('confirmation');
        $this->legacy();
        $job = $this->store->exists() ? $this->store->read('job:' . $id) : null;
        if ($job && self::fresh($job)) return $this->start($job, $evidence, $cli);
        // Requests prepared inside maintenance by earlier versions keep their original flow.
        return (bool)$this->store->exclusive(function() use ($id, $evidence, $cli): bool {
            $c = $this->control(); $this->settled(true);
            $job = $this->store->read('job:' . $id);
            if (!$job || (!$cli && (!self::owns($job) || self::session()->job !== $id))) throw new RuntimeException('confirmation');
            if ($job['expires'] <= time()) throw new RuntimeException('expired');
            $this->unused($id);
            // Keep legacy approvals intact; new approvals carry no historical data review claims.
            if ($cli) $evidence = $this->store->read('approval:' . $id) ?? [];
            else unset($evidence['historical'], $evidence['historical_reference']);
            $targets = self::targets($job);
            $baseline = ($job['plan']['operation'] ?? '') === 'baseline';
            $this->rights($baseline);
            $evidence = self::evidence($evidence);
            $this->operator($job['context'][0]);
            $m = $this->migrator();
            return $m->locked(function() use ($m, $job, $id, $evidence, $c, $cli, $targets): bool {
                if ($this->store->read('maintenance') !== $job['maintenance']) throw new RuntimeException('plan_changed');
                $this->current($m, $job, $c, $targets);
                $approval = $this->store->read('approval:' . $id);
                if ($approval && array_intersect_key($approval, $evidence) !== $evidence) throw new RuntimeException('confirmation');
                if (!$approval) $this->store->write('approval:' . $id, array_replace($evidence, ['operator' => $job['context'][0], 'at' => time(), 'scope' => $job['scope'] ?? 'single', 'plan' => DewawiMigrationInspector::digest($job['plan'])]));
                if (!$cli && (!$job['http'] || !$this->suitability(array_replace($job['plan'], ['pending' => $targets]))['http'])) return false;
                $this->perform($m, $job, $c, $cli, $targets, $job['maintenance'], function() use ($job): void {
                    if ($job['expires'] <= time()) throw new RuntimeException('expired');
                });
                if (!$cli) self::session()->job = null;
                return $this->released(true);
            });
        });
    }

    /**
     * Approves (browser) or starts an execution-start request. Approval needs only the M1 lock, so running requests and
     * workers continue. The start marks maintenance with a bounded drain deadline, waits for participating requests and
     * workers on the exclusive gate, rechecks everything and only then writes the durable acceptance. A start that ends
     * before acceptance removes its own marker; the approval stays usable within its window.
     */
    private function start(array $job, array $evidence, bool $cli): bool
    {
        $id = $job['id'];
        if (!$cli && (!self::owns($job) || self::session()->job !== $id)) throw new RuntimeException('confirmation');
        $c = $this->control();
        $targets = self::targets($job);
        $baseline = ($job['plan']['operation'] ?? '') === 'baseline';
        $approval = $this->planned(function(DewawiMigrationInspector $m) use ($job, $id, $evidence, $c, $cli, $targets, $baseline): array {
            $this->settled(true);
            $this->unused($id);
            $approval = $this->store->read('approval:' . $id);
            unset($evidence['historical'], $evidence['historical_reference']);
            // The browser approves once; a start retry posts no values, any posted values must equal the approval.
            if ($evidence || !$approval) $evidence = self::evidence($evidence);
            if (!$approval) {
                if ($cli) throw new RuntimeException('evidence');
                if ($job['expires'] <= time()) throw new RuntimeException('expired');
            } elseif (!is_int($approval['until'] ?? null) || $approval['until'] <= time()) throw new RuntimeException('expired');
            elseif ($evidence && array_intersect_key($approval, $evidence) !== $evidence) throw new RuntimeException('confirmation');
            $this->rights($baseline);
            $this->operator($job['context'][0]);
            $this->current($m, $job, $c, $targets);
            if (!$approval) {
                $approval = array_replace($evidence, ['operator' => $job['context'][0], 'at' => time(), 'scope' => $job['scope'] ?? 'single', 'plan' => DewawiMigrationInspector::digest($job['plan']), 'until' => time() + self::WINDOW]);
                $this->store->write('approval:' . $id, $approval);
            }
            return $approval;
        });
        if (!$cli && (!$job['http'] || !$this->suitability(array_replace($job['plan'], ['pending' => $targets]))['http'])) return false;
        $until = min(time() + self::DRAIN[$cli ? 'cli' : 'http'], $approval['until']);
        if (!$cli && ($limit = (int)ini_get('max_execution_time')) > 0) $until = min($until, (int)(($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)) + $limit - 25));
        if ($until <= time()) throw new RuntimeException($approval['until'] <= time() ? 'expired' : 'alternative');
        $current = $this->store->read('maintenance');
        if ($current && !$this->store->active()) { $this->store->finish($current); $current = null; }
        // Another start is still draining; an accepted or older maintenance is joined instead (e.g. a clean partial stop).
        if ($current && array_key_exists('job', $current) && !$this->store->read('accepted:' . $current['job'])) throw new RuntimeException('busy');
        $own = $current ? null : ['id' => bin2hex(random_bytes(16)), 'since' => time(), 'job' => $id, 'until' => $until];
        if ($own && !$this->store->claim($own)) throw new RuntimeException('busy');
        $maintenance = $own ?? $current;
        try {
            return (bool)$this->drained($until, function() use ($job, $id, $c, $cli, $targets, $baseline, $maintenance, $own): bool {
                if ($this->control() !== $c) throw new RuntimeException('plan_changed');
                $this->settled(true);
                if ($this->store->read('maintenance') !== $maintenance || ($own && time() > $own['until'])) throw new RuntimeException('busy');
                $m = $this->migrator();
                return $m->locked(function() use ($m, $job, $id, $c, $cli, $targets, $baseline, $maintenance): bool {
                    $this->unused($id);
                    $this->rights($baseline);
                    $this->operator($job['context'][0]);
                    $this->current($m, $job, $c, $targets);
                    if (!$cli && !$this->suitability(array_replace($job['plan'], ['pending' => $targets]))['http']) throw new RuntimeException('alternative');
                    $this->perform($m, $job, $c, $cli, $targets, $maintenance, function() use ($id): void {
                        $approval = $this->store->read('approval:' . $id);
                        if (!is_int($approval['until'] ?? null) || $approval['until'] <= time()) throw new RuntimeException('expired');
                    });
                    if (!$cli) self::session()->job = null;
                    return $this->released($this->owner($maintenance));
                });
            });
        } catch (Throwable $e) {
            try { if ($own && !$this->store->read('accepted:' . $id)) $this->store->finish($own); }
            catch (Throwable $ignored) { /* The marker then stops blocking at its drain deadline. */ }
            throw $e;
        }
    }

    // Holds the exclusive gate for $action, repeating the bounded lock wait until $until while participants drain.
    private function drained(int $until, callable $action)
    {
        for ($entered = false;;) {
            try { return $this->store->exclusive(function() use ($action, &$entered) { $entered = true; return $action(); }); }
            catch (Throwable $e) { if ($entered || self::code($e) !== 'busy' || time() + 3 > $until) throw $e; }
        }
    }

    /**
     * Only a write pause begun by an execution start ends automatically, and only when every accepted execution is
     * verified complete (this one, or the cleanly stopped plan it continued). Older or foreign maintenance stays.
     */
    private function owner(array $maintenance): bool
    {
        if (!isset($maintenance['job'])) return false;
        try { $this->settled(); return true; } catch (Throwable $e) { return false; }
    }

    /**
     * Discards unstarted requests and, during maintenance, ends it (releases normal operation); $accept: digest of the
     * SMTP readiness whose limitations are accepted. Without maintenance nothing needs draining.
     */
    public function finish(?string $accept = null): void
    {
        $this->legacy();
        if (!$this->store->exists()) throw new RuntimeException('confirmation');
        $cancel = function(): void {
            foreach ($this->store->jobs() as $job) {
                if (!$this->store->read('accepted:' . $job['id']) && !$this->store->read('result:' . $job['id'])) $this->store->write('result:' . $job['id'], ['status' => 'cancelled', 'at' => time()]);
            }
            self::session()->job = null;
        };
        if (!$this->store->active()) {
            $this->planned(function() use ($cancel): void { $this->control(); $this->settled(); $cancel(); });
            return;
        }
        $this->store->exclusive(function() use ($accept, $cancel): void {
            $this->control(); $this->settled();
            $report = (new DewawiMigrationInspector($this->db, $this->catalog))->inspect();
            if (array_diff($report['issues'], ['history_missing', 'baseline_missing'])) throw new RuntimeException('manual_review');
            $this->secureCredentials();
            $this->releaseSmtp($accept, self::context()[0]);
            $cancel();
            $this->store->finish();
        });
    }
}
