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
    private ?DewawiMigrationInspector $inspector = null;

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

    // Terminal instruction while a completed update waits for the explicit designation of an operator.
    public const OPERATOR_REQUIRED = 'no operator of the installation is designated yet. Maintenance stays active until the server operator designates at least one active administrator as operator: in the installation directory with php tools/designate-operator.php, or with the database statement in docs/operators.md; the next request then ends maintenance by itself.';

    // Stable, user-facing error categories; anything unknown stays a generic verification failure.
    public const CODES = ['busy', 'authentication', 'rights', 'confirmation', 'evidence', 'expired', 'alternative', 'time', 'legacy', 'plan_changed', 'ambiguous', 'integrity', 'manual_review', 'verification',
        'smtp_blocked', 'smtp_acceptance', 'maintenance_required', 'maintenance_mismatch', 'selection_changed', 'selection_invalid', 'key_unavailable', 'schema_missing', 'operator_required'];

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
    public static function cliMessage(Throwable $error): string
    {
        $code = self::code($error);
        $messages = [
            'busy' => 'running requests or workers (for example the mail retrieval) did not finish within the start wait, or another update step is running. The pause was lifted again; the approval stays valid until its start deadline. Wait a minute and run the same command again.',
            'authentication' => 'the approving administrator is no longer an active administrator. Approve the update again with an authorized account.',
            'rights' => 'the database account lacks privileges required for this update' . ($error instanceof DewawiPrivilegeException ? ' (missing: ' . implode(', ', $error->missing) . ')' : '') . '. Have the operator grant them on this database only.',
            'confirmation' => 'the request is unknown, already completed or cancelled, or belongs to another browser session. Reload the update page in the browser.',
            'evidence' => 'the request has not been approved in the browser. Approve it there first.',
            'expired' => 'the start window of this approval has expired. Prepare and approve the update again in the browser.',
            'legacy' => 'an existing file-based or worker update configuration must be reviewed first.',
            'plan_changed' => 'the database or the migration catalog changed since approval. Prepare a new update plan in the browser.',
            'ambiguous' => 'objects of a not yet recorded migration already exist. A technical review is required; nothing is registered or repaired automatically.',
            'integrity' => 'the migration catalog, history or schema does not match the verified references. A technical review is required.',
            'manual_review' => 'a migration failed, was interrupted or could not be verified. Maintenance stays active. Do not run the command again; inspect the update page and the migration history.',
            'operator_required' => self::OPERATOR_REQUIRED,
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
        // All columns: user.systemoperator exists only after migration 1.2.0/038, which may be the one this guard protects.
        $u = $this->db->fetchRow('SELECT * FROM user WHERE id = ?', [$id]);
        if (!$u || !DEEC_SystemOperator::approver($u, $this->db)) throw new RuntimeException('authentication');
    }

    public function authorize(array $post, array $keys): void
    {
        if (!DEEC_SystemOperator::updatesAllowed()) throw new RuntimeException('authentication');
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
            || DewawiMigrationInspector::identity($this->db, $c['installation']) !== $c['database']) throw new RuntimeException('plan_changed');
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
        try { $history = $this->inspector()->historyDigest(); } catch (Throwable $e) { $history = null; }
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
        return ['initialized' => true, 'maintenance' => $active !== null, 'maintenance_id' => $active['id'] ?? null, 'operator_required' => ($active['awaiting'] ?? null) === 'operator',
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
        return $this->inspector()->executionProgress($job['plan'], $targets ?? self::targets($job), $accepted['at'], $finished);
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
                $owner = $this->db->fetchOne('SELECT IS_USED_LOCK(?)', [$this->inspector()->lockName()]);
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

    // One inspector per request: parsing the catalog is the costly part, history and schema are read on every call.
    private function inspector(): DewawiMigrationInspector { return $this->inspector ??= new DewawiMigrationInspector($this->db, $this->catalog); }

    private function migrator(): DewawiSqlMigrator
    {
        require_once dirname(__DIR__) . '/migrations/Migrator.php';
        return new DewawiSqlMigrator($this->db, $this->catalog);
    }

    // Planning and approval hold only the M1 named lock; the execution class is loaded inside the drained gate.
    private function planned(callable $action)
    {
        $inspector = $this->inspector();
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

    // Privileges the update needs: its state rows (reading, adding, removing; CREATE while the state table is missing) and the plan.
    private function rights(?array $plan): void
    {
        $inspector = $this->inspector();
        $required = array_merge(['SELECT', 'INSERT', 'DELETE'], $this->store->exists() ? [] : ['CREATE'], $plan ? $inspector->requiredPrivileges($plan) : []);
        if ($missing = $inspector->missingPrivileges($required)) throw new DewawiPrivilegeException($missing);
    }

    /**
     * Whether a plan may run in the browser: only short sequences of CREATE TABLE statements for new, empty InnoDB tables
     * (also with verified foreign keys) and ALTER TABLE statements that add columns, which InnoDB performs as a metadata
     * change (alter_algorithm=INSTANT, enforced by the engine at execution). The whole plan is checked statement by statement
     * with a simulated column list per table, so positions (FIRST, AFTER) and repeated names are verified before approval. A
     * refusal names the reason and the first migration that needs the terminal ('migration').
     */
    public function suitability(array $plan): array
    {
        $no = static fn(string $reason, ?string $migration = null): array => ['http' => false, 'reason' => $reason] + ($migration ? ['migration' => $migration] : []);
        $limit = (int)ini_get('max_execution_time');
        // The start needs 25 s left (perform()); below 30 s less than 5 s remain for the checks before it, which a busy server can exceed.
        if ($limit > 0 && $limit < 30) return $no('time');
        $version = $this->db->fetchOne('SELECT VERSION()');
        if (!preg_match('/^(10\.(?:5|11))\.([0-9]+).*MariaDB/i', $version, $v)
            || (int)$v[2] < ($v[1] === '10.5' ? 29 : 14)) return $no('server');
        $settings = $this->db->fetchRow('SELECT @@session.max_statement_time AS statement_time, @@session.lock_wait_timeout AS metadata_wait, @@session.innodb_lock_wait_timeout AS row_wait, @@session.alter_algorithm AS algorithm, @@default_storage_engine AS engine, @@wsrep_on AS cluster, @@innodb_instant_alter_column_allowed AS instant');
        if (!$settings || (int)$settings['cluster'] !== 0 || strtoupper($settings['engine']) !== 'INNODB') return $no('prerequisites');
        if (($plan['operation'] ?? '') === 'baseline') return ['http' => true, 'reason' => null];
        $columns = $created = []; $count = $size = 0;
        foreach ($plan['pending'] as $id) {
            $sql = file_get_contents($this->catalog . '/' . $id);
            $size += strlen($sql);
            foreach (DewawiMigrationInspector::statements($sql) as $statement) {
                $count++;
                if ($reason = $this->statementRoute($statement, $columns, $created, (string)$settings['instant'])) return $no($reason, $id);
            }
        }
        // Checked after the statements, so a plan that needs the terminal anyway names the actual reason.
        if ($count > 10 || $size > 131072) return $no('extent');
        return ['http' => true, 'reason' => null];
    }

    /**
     * Null when one statement may run in the browser, else the reason. $columns holds the simulated column names of each
     * table this plan touched (null: a created table that is not altered in the browser), $created the definitions of the
     * tables it creates. Unknown syntax, dependencies, expressions, indexes on existing tables and data movement stay on the
     * terminal.
     */
    private function statementRoute(string $statement, array &$columns, array &$created, string $instant): ?string
    {
        $plain = trim(preg_replace('/' . DewawiMigrationInspector::COMMENT . '/s', '', $statement));
        if (preg_match('/^(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $plain)) return 'data';
        if (preg_match('/^CREATE\s+TABLE\s+`?(\w+)`?\s*\((.+)\)\s*(?:ENGINE\s*=\s*InnoDB\s*)?(?:DEFAULT\s+CHARSET\s*=\s*\w+\s*)?(?:COLLATE\s*=\s*\w+\s*)?$/isD', $plain, $m)) {
            $definition = self::createdTable($m[2]);
            if ($definition === null) return 'ddl';
            // Foreign key clauses were taken apart already; anything else of this kind or with expressions stays on the terminal.
            if (preg_match('/\b(?:SELECT|LIKE|REFERENCES|FOREIGN|PARTITION|CHECK|GENERATED|AS|TABLESPACE|DIRECTORY|UNION|CONNECTION|SLEEP|BENCHMARK)\b/i', $definition['body'])) return 'ddl';
            if (preg_match("/\\bDEFAULT\\s+(?!(?:NULL|-?[0-9]+(?:\\.[0-9]+)?)(?=[\\s,)])|'[a-z0-9 _.-]*')/i", $definition['body'])) return 'ddl';
            $table = strtolower($m[1]);
            if (array_key_exists($table, $columns) || $this->db->fetchOne('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$m[1]])) return 'prerequisites';
            foreach ($definition['references'] as $reference) {
                if ($reason = $this->referenceRoute($table, $definition, $reference, $created)) return $reason;
            }
            $columns[$table] = $definition['order'];
            $created[$table] = $definition;
            return null;
        }
        // One or more ADD COLUMN clauses with an ordinary type, optional character set and collation (text types only), a
        // constant default and an optional position; the same pattern validates the whole statement and each clause.
        $type = "(?:(?:tinyint|smallint|mediumint|int|bigint|decimal)(?:\\([0-9]+(?:,[0-9]+)?\\))?(?:\\s+UNSIGNED)?|date|datetime|timestamp"
            . "|(?<text>(?:char|varchar)\\([0-9]+\\)|text|mediumtext)(?:\\s+CHARACTER\\s+SET\\s+(?<charset>\\w+))?(?:\\s+COLLATE\\s+(?<collation>\\w+))?)";
        $tail = "(?:\\s+(?:NOT\\s+)?NULL)?(?:\\s+DEFAULT\\s+(?:NULL|-?[0-9]+(?:\\.[0-9]+)?|'[a-z0-9 _.-]*'))?(?:\\s+(?<position>FIRST|AFTER\\s+`?(?<after>\\w+)`?))?";
        $clause = "ADD\\s+(?:COLUMN\\s+)?`?(?<name>\\w+)`?\\s+$type$tail";
        if (!preg_match("/(?J)^ALTER\\s+TABLE\\s+`?(?<table>\\w+)`?\\s+(?<clauses>$clause(?:\\s*,\\s*$clause)*)$/iD", $plain, $alter)) return 'ddl';
        $table = strtolower($alter['table']);
        if (!array_key_exists($table, $columns)) {
            $info = $this->db->fetchRow('SELECT ENGINE, TABLE_TYPE, ROW_FORMAT, DATA_LENGTH, INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$alter['table']]);
            if (!$info || $info['TABLE_TYPE'] !== 'BASE TABLE' || $info['ENGINE'] !== 'InnoDB' || !in_array($info['ROW_FORMAT'], ['Dynamic', 'Compact', 'Redundant'], true)
                || $info['DATA_LENGTH'] === null || $info['INDEX_LENGTH'] === null) return 'prerequisites';
            // InnoDB adds no column instantly beside a FULLTEXT index or its hidden FTS_DOC_ID column (it stays after the
            // index was dropped and is visible only with the PROCESS privilege; without it the engine still refuses), nor
            // beside a virtual generated column: never when it is indexed (itematr since 1.3.0-1.3.1/006), and not at a
            // position otherwise, so any virtual column keeps the step on the terminal.
            if ($this->db->fetchOne("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_TYPE IN ('FULLTEXT','SPATIAL')", [$alter['table']])
                || $this->db->fetchOne("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND EXTRA LIKE 'VIRTUAL%'", [$alter['table']])
                || $this->db->fetchOne('SELECT COUNT(*) FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND PARTITION_NAME IS NOT NULL', [$alter['table']])
                || $this->hiddenDocumentId($alter['table'])) return 'ddl';
            $columns[$table] = array_map('strtolower', $this->db->fetchCol('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$alter['table']]));
        }
        if ($columns[$table] === null) return 'ddl';
        preg_match_all("/$clause/i", $alter['clauses'], $clauses, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($clauses as $c) {
            // A position needs the column map of innodb_instant_alter_column_allowed=add_drop_reorder; 'never' adds nothing.
            if ($instant === 'never' || ($c['position'] !== null && $instant !== 'add_drop_reorder')) return 'prerequisites';
            if (($c['charset'] !== null || $c['collation'] !== null) && !$this->collation($c['charset'], $c['collation'])) return 'ddl';
            $name = strtolower($c['name']);
            if (in_array($name, $columns[$table], true)) return 'prerequisites';
            if ($c['position'] === null) { $columns[$table][] = $name; continue; }
            $at = $c['after'] === null ? 0 : array_search(strtolower($c['after']), $columns[$table], true);
            if ($at === false) return 'prerequisites';
            array_splice($columns[$table], $c['after'] === null ? 0 : $at + 1, 0, [$name]);
        }
        return null;
    }

    /**
     * Definition of a new table from its CREATE TABLE body, or null for a foreign key that is not of the verifiable form
     * (named, plain column lists, ON DELETE/UPDATE with RESTRICT, NO ACTION, CASCADE or SET NULL). 'body' is the body without
     * its foreign key clauses, 'columns' the integer type, sign and nullability per column (null: another type), 'keys' the
     * plain column lists of its indexes, 'order' the column names for later instant additions (null: not verifiable).
     */
    private static function createdTable(string $body): ?array
    {
        $definition = ['body' => [], 'columns' => [], 'keys' => [], 'primary' => [], 'references' => [], 'order' => []];
        $list = static function(string $names): ?array {
            $columns = [];
            foreach (explode(',', $names) as $name) {
                if (!preg_match('/^\s*`?(\w+)`?\s*$/D', $name, $n)) return null;
                $columns[] = strtolower($n[1]);
            }
            return $columns;
        };
        foreach (preg_split('/,(?![^(]*\))/', $body) as $item) {
            if (preg_match('/\b(?:FOREIGN|REFERENCES)\b/i', $item)) {
                $action = '\s+ON\s+(DELETE|UPDATE)\s+(RESTRICT|NO\s+ACTION|CASCADE|SET\s+NULL)';
                if (!preg_match("/^\s*CONSTRAINT\s+`?(\w+)`?\s+FOREIGN\s+KEY\s*\(([^()]+)\)\s*REFERENCES\s+`?(\w+)`?\s*\(([^()]+)\)((?:$action)*)\s*$/iD", $item, $f)) return null;
                preg_match_all("/$action/i", $f[5], $actions, PREG_SET_ORDER);
                $rules = [];
                foreach ($actions as $a) {
                    if (isset($rules[strtoupper($a[1])])) return null;
                    $rules[strtoupper($a[1])] = strtoupper(preg_replace('/\s+/', ' ', $a[2]));
                }
                $from = $list($f[2]); $to = $list($f[4]);
                if (!$from || !$to || count($from) !== count($to) || count(array_unique($from)) !== count($from)) return null;
                $definition['references'][] = ['name' => strtolower($f[1]), 'columns' => $from, 'table' => strtolower($f[3]), 'referenced' => $to, 'rules' => $rules];
                continue;
            }
            $definition['body'][] = $item;
            if (preg_match('/^\s*(PRIMARY\s+KEY|UNIQUE(?:\s+(?:KEY|INDEX))?|KEY|INDEX)\b\s*(?:`?\w+`?\s*)?\((.+)\)\s*$/isD', $item, $k)) {
                // Prefix or descending parts make an index unusable for a foreign key here.
                if ($key = $list($k[2])) $definition['keys'][] = $key;
                if (stripos($k[1], 'PRIMARY') === 0 && $key) foreach ($key as $name) $definition['primary'][$name] = true;
                continue;
            }
            if (preg_match('/^\s*(?:CONSTRAINT|FULLTEXT|SPATIAL)\b/i', $item) || !preg_match('/^\s*`?(\w+)`?\s+(\w+)(.*)$/s', $item, $c)) { $definition['order'] = null; continue; }
            $name = strtolower($c[1]);
            $integer = in_array(strtolower($c[2]), ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true);
            $definition['columns'][$name] = $integer ? ['type' => strtolower($c[2]), 'unsigned' => (bool)preg_match('/\bUNSIGNED\b/i', $c[3]), 'null' => !preg_match('/\bNOT\s+NULL\b|\bPRIMARY\s+KEY\b/i', $c[3])] : null;
            if (preg_match('/\bPRIMARY\s+KEY\b|\bUNIQUE\b/i', $c[3])) $definition['keys'][] = [$name];
            if (preg_match('/\bPRIMARY\s+KEY\b/i', $c[3])) $definition['primary'][$name] = true;
            if ($definition['order'] !== null) $definition['order'][] = $name;
        }
        $definition['body'] = implode(',', $definition['body']);
        return $definition;
    }

    /**
     * Whether a foreign key of a new table can be created in the browser: the engine then only records the constraint (the
     * new table is empty, the referenced table is neither read nor locked). The referenced table is this table, one created
     * earlier in the plan or an existing nonpartitioned InnoDB base table; corresponding columns are integers of the same
     * type and sign, the referenced columns lead one of its plain indexes, SET NULL needs nullable columns and the name is
     * unused in the database and the plan. Anything else stays on the terminal (the engine would refuse it without a change).
     */
    private function referenceRoute(string $table, array $definition, array $reference, array $created): ?string
    {
        $names = array_merge(...array_values(array_map(static fn(array $d): array => array_column($d['references'], 'name'), $created + [$table => $definition])));
        if (count(array_keys($names, $reference['name'], true)) > 1
            || $this->db->fetchOne('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?', [$reference['name']])) return 'prerequisites';
        $parent = $reference['table'] === $table ? $definition : ($created[$reference['table']] ?? $this->existingTable($reference['table']));
        if (!$parent) return 'prerequisites';
        foreach ($reference['columns'] as $i => $name) {
            $child = $definition['columns'][$name] ?? null; $target = $parent['columns'][$reference['referenced'][$i]] ?? null;
            if (!$child || !$target || $child['type'] !== $target['type'] || $child['unsigned'] !== $target['unsigned']) return 'prerequisites';
            if (in_array('SET NULL', $reference['rules'], true) && (!$child['null'] || isset($definition['primary'][$name]))) return 'ddl';
        }
        foreach ($parent['keys'] as $key) {
            if (array_slice($key, 0, count($reference['referenced'])) === $reference['referenced']) return null;
        }
        return 'prerequisites';
    }

    // Columns and plain indexes of an existing nonpartitioned InnoDB base table that a new foreign key may reference.
    private function existingTable(string $table): ?array
    {
        $info = $this->db->fetchRow('SELECT ENGINE, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
        if (!$info || $info['ENGINE'] !== 'InnoDB' || $info['TABLE_TYPE'] !== 'BASE TABLE'
            || $this->db->fetchOne('SELECT COUNT(*) FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND PARTITION_NAME IS NOT NULL', [$table])) return null;
        $definition = ['columns' => [], 'keys' => []];
        foreach ($this->db->fetchAll('SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]) as $c) {
            $integer = in_array($c['DATA_TYPE'], ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true) && !preg_match('/GENERATED/i', $c['EXTRA']);
            $definition['columns'][strtolower($c['COLUMN_NAME'])] = $integer ? ['type' => $c['DATA_TYPE'], 'unsigned' => str_contains($c['COLUMN_TYPE'], 'unsigned'), 'null' => true] : null;
        }
        $keys = [];
        foreach ($this->db->fetchAll("SELECT INDEX_NAME, COLUMN_NAME, SUB_PART, INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX", [$table]) as $s) {
            // Prefix and non-BTREE parts make the whole index unusable for a foreign key.
            if (array_key_exists($s['INDEX_NAME'], $keys) && $keys[$s['INDEX_NAME']] === null) continue;
            $keys[$s['INDEX_NAME']] = $s['SUB_PART'] === null && $s['INDEX_TYPE'] === 'BTREE' ? array_merge($keys[$s['INDEX_NAME']] ?? [], [strtolower($s['COLUMN_NAME'])]) : null;
        }
        $definition['keys'] = array_values(array_filter($keys));
        return $definition;
    }

    // Whether a character set and collation of a new text column exist and belong together.
    private function collation(?string $charset, ?string $collation): bool
    {
        if ($collation === null) return (bool)$this->db->fetchOne('SELECT COUNT(*) FROM information_schema.CHARACTER_SETS WHERE CHARACTER_SET_NAME = ?', [$charset]);
        return (bool)$this->db->fetchOne('SELECT COUNT(*) FROM information_schema.COLLATIONS WHERE COLLATION_NAME = ?' . ($charset === null ? '' : ' AND CHARACTER_SET_NAME = ?'), $charset === null ? [$collation] : [$collation, $charset]);
    }

    // The hidden FTS_DOC_ID column of InnoDB, when the account may read the InnoDB dictionary (PROCESS); else false.
    private function hiddenDocumentId(string $table): bool
    {
        try {
            return (bool)$this->db->fetchOne("SELECT COUNT(*) FROM information_schema.INNODB_SYS_COLUMNS c JOIN information_schema.INNODB_SYS_TABLES t ON t.TABLE_ID = c.TABLE_ID WHERE t.NAME = CONCAT(DATABASE(), '/', ?) AND c.NAME = 'FTS_DOC_ID'", [$table]);
        } catch (Throwable $e) { return false; }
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
        $inspector = $this->inspector();
        foreach ($targets ?? $plan['pending'] as $id) $inspector->verifyUnapplied($id);
    }

    public function check(): array
    {
        $this->legacy();
        return $this->inspector()->inspect();
    }

    // Drafts a request for the complete pending plan without maintenance; the M1 lock serializes it with executions.
    public function prepare(): void
    {
        $this->legacy();
        $this->rights(null);
        $installation = bin2hex(random_bytes(16));
        $this->store->initialize(['format' => 1, 'installation' => $installation, 'database' => $this->inspector()->databaseIdentity($installation)]);
        $c = $this->control();
        $prepared = $this->planned(function(DewawiMigrationInspector $m) use ($c): bool {
            $partial = $this->settled(true);
            $plan = $this->plan($m, $c);
            if (!$plan['pending']) return false;
            if (($plan['operation'] ?? '') !== 'baseline') $plan['m2g_scope'] = 'all';
            $this->preflight($plan);
            $this->rights($plan);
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
        if (!$cli) {
            // The browser request keeps short lock waits; terminal runs use the bounded M1 wait.
            $this->db->query('SET SESSION lock_wait_timeout = LEAST(@@session.lock_wait_timeout, 3), innodb_lock_wait_timeout = LEAST(@@session.innodb_lock_wait_timeout, 3)');
            $remaining = (int)ini_get('max_execution_time');
            if ($remaining > 0 && $remaining - (microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) < 25) throw new RuntimeException('time');
            // The engine then refuses any ALTER that would copy or rebuild a table; verified before the acceptance.
            $this->db->query("SET SESSION alter_algorithm = 'INSTANT'");
            if ($this->db->fetchOne('SELECT @@session.alter_algorithm') !== 'INSTANT') throw new RuntimeException('alternative');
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
            $current = $this->inspector()->executionPlan($c['installation']);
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
        if (!DEEC_UpdateDatabase::operatorReady($this->db)) {
            if ($row = $this->store->read('maintenance')) $this->store->awaitOperator($row);
            return false;
        }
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
            $this->rights(array_replace($job['plan'], ['pending' => $targets]));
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
        $scoped = array_replace($job['plan'], ['pending' => $targets]);
        $approval = $this->planned(function(DewawiMigrationInspector $m) use ($job, $id, $evidence, $c, $cli, $targets, $scoped): array {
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
            $this->rights($scoped);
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
        if ($until <= time()) throw new RuntimeException($approval['until'] <= time() ? 'expired' : 'time');
        $current = $this->store->read('maintenance');
        if ($current && !$this->store->active()) { $this->store->finish($current); $current = null; }
        // Another start is still draining; an accepted or older maintenance is joined instead (e.g. a clean partial stop).
        if ($current && array_key_exists('job', $current) && !$this->store->read('accepted:' . $current['job'])) throw new RuntimeException('busy');
        $own = $current ? null : ['id' => bin2hex(random_bytes(16)), 'since' => time(), 'job' => $id, 'until' => $until];
        if ($own && !$this->store->claim($own)) throw new RuntimeException('busy');
        $maintenance = $own ?? $current;
        try {
            return (bool)$this->drained($until, function() use ($job, $id, $c, $cli, $targets, $scoped, $maintenance, $own): bool {
                if ($this->control() !== $c) throw new RuntimeException('plan_changed');
                $this->settled(true);
                if ($this->store->read('maintenance') !== $maintenance || ($own && time() > $own['until'])) throw new RuntimeException('busy');
                $m = $this->migrator();
                return $m->locked(function() use ($m, $job, $id, $c, $cli, $targets, $scoped, $maintenance): bool {
                    $this->unused($id);
                    $this->rights($scoped);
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
            $report = $this->inspector()->inspect();
            if (array_diff($report['issues'], ['history_missing', 'baseline_missing'])) throw new RuntimeException('manual_review');
            $this->secureCredentials();
            if (!DEEC_UpdateDatabase::operatorReady($this->db)) throw new RuntimeException('operator_required');
            $this->releaseSmtp($accept, self::context()[0]);
            $cancel();
            $this->store->finish();
        });
    }
}
