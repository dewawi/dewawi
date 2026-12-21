<?php

require_once dirname(__DIR__, 2) . '/library/DEEC/UpdateMaintenance.php';
require_once dirname(__DIR__, 2) . '/library/DEEC/UpdateDatabase.php';
require_once dirname(__DIR__) . '/migrations/Inspector.php';

// Variant A deliberately shares the web account and its database privileges.
class DewawiHostingUpdates
{
    public DEEC_UpdateMaintenance $files;
    private Zend_Db_Adapter_Abstract $db;
    private array $control;
    private string $catalog;
    private string $path;
    private ?array $selection;
    public const CODES = ['configuration', 'busy', 'maintenance', 'evidence', 'rights', 'authentication', 'confirmation', 'plan_changed', 'expired', 'manual_review', 'alternative', 'verification', 'state_io', 'storage_unavailable', 'storage_conflict', 'storage_incomplete',
        'smtp_blocked', 'smtp_acceptance', 'maintenance_required', 'maintenance_mismatch', 'selection_changed', 'selection_invalid', 'key_unavailable', 'schema_missing', 'operator_required'];

    public function __construct(string $path, Zend_Db_Adapter_Abstract $db, string $catalog, bool $initializing = false, ?array $selection = null)
    {
        if (!$db->getConnection() instanceof PDO || $db->getConnection()->getAttribute(PDO::ATTR_PERSISTENT)) throw new RuntimeException('configuration');
        $this->db = $db; $this->catalog = $catalog; $this->path = $path; $this->selection = $selection;
        if ($initializing) return;
        $this->files = new DEEC_UpdateMaintenance($path);
        $this->files->bytes('gate.lock');
        $this->control = $this->files->read('control.json');
        $this->validateControl();
    }

    private function validateControl(): void
    {
        if (!DEEC_UpdateMaintenance::validControl($this->control)) throw new RuntimeException('configuration');
        if ($this->selection && $this->selection['record'] && $this->selection['record']['control'] !== $this->control) throw new RuntimeException('storage_conflict');
        if ((new DewawiMigrationInspector($this->db, $this->catalog))->databaseIdentity($this->control['installation']) !== $this->control['database']) throw new RuntimeException('plan_changed');
    }

    public static function session(): Zend_Session_Namespace { return new Zend_Session_Namespace('HostingUpdates'); }

    public function initialize(): void
    {
        if ($this->selection && $this->selection['record']) {
            $this->control = $this->selection['record']['control']; $this->validateControl();
        }
        if ($this->selection && $this->selection['source'] === 'automatic' && !$this->selection['ready']) {
            (new DEEC_UpdateMaintenance($this->selection['record']['base'] ?? $this->selection['base']))->capabilities();
            DEEC_UpdateMaintenance::probeDirectory($this->selection['root'] . '/configs', fileowner($this->selection['record']['base'] ?? $this->selection['base']));
            if (!$this->selection['record']) {
                $installation = bin2hex(random_bytes(16));
                $control = ['format' => 1, 'installation' => $installation,
                    'database' => (new DewawiMigrationInspector($this->db, $this->catalog))->databaseIdentity($installation), 'topology' => 'single-local-host'];
                $this->selection['record'] = DEEC_UpdateMaintenance::claim($this->selection, $control);
                $this->control = $this->selection['record']['control']; $this->validateControl();
            }
        }
        if (!is_dir($this->path)) {
            DewawiUpdateFiles::outside(dirname($this->path));
            if (!@mkdir($this->path, 0700) && !is_dir($this->path)) throw new RuntimeException('configuration');
        }
        $this->files = new DEEC_UpdateMaintenance($this->path);
        if ($this->files->exists('control.json') && !$this->files->exists('gate.lock')) throw new RuntimeException('manual_review');
        if (!$this->files->exists('control.json')) {
            foreach (new FilesystemIterator($this->path) as $file) if ($file->getFilename() !== 'gate.lock') throw new RuntimeException('manual_review');
        }
        if (!$this->files->exists('gate.lock')) {
            try { $this->files->write('gate.lock', []); }
            catch (Throwable $e) { if ($e->getMessage() !== 'record_exists') throw $e; }
        }
        $this->files->exclusive(function(): void {
            if ($this->files->exists('control.json')) $this->control = $this->files->read('control.json');
            else {
                if ($this->selection && $this->selection['record']) $this->control = $this->selection['record']['control'];
                else {
                    $installation = bin2hex(random_bytes(16));
                    $this->control = ['format' => 1, 'installation' => $installation,
                        'database' => (new DewawiMigrationInspector($this->db, $this->catalog))->databaseIdentity($installation), 'topology' => 'single-local-host'];
                }
                $this->validateControl();
                $this->files->write('control.json', $this->control);
            }
            $this->validateControl();
            if ($this->selection && $this->selection['record'] && $this->selection['ready'] !== true) {
                foreach (new FilesystemIterator($this->path) as $file) if (!in_array($file->getFilename(), ['gate.lock', 'control.json'], true)) throw new RuntimeException('manual_review');
                DEEC_UpdateMaintenance::completeSelection($this->selection);
            }
        });
    }

    private static function context(): array
    {
        return [(int)Zend_Registry::get('User')['id'], (int)Zend_Registry::get('Client')['id'], hash('sha256', Zend_Session::getId())];
    }

    public static function csrf(): string
    {
        $s = self::session(); $context = self::context();
        if ($s->context !== $context) { $s->context = $context; $s->csrf = bin2hex(random_bytes(32)); $s->approval = null; }
        return $s->csrf;
    }

    private function operator(int $id, ?string $password = null): void
    {
        // All columns: user.systemoperator exists only after migration 1.2.0/038, which may be the one this guard protects.
        $u = $this->db->fetchRow('SELECT * FROM user WHERE id = ?', [$id]);
        if (!$u || !DEEC_SystemOperator::approver($u, $this->db)) throw new RuntimeException('authentication');
        if ($password === null) return;
        // Confirming the password is limited like a login, also for a session used by someone else.
        $throttle = new DEEC_LoginThrottle();
        $address = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if ($throttle->attempt('user:' . $id, $address)['wait'] > 0) throw new RuntimeException('authentication');
        // The login verifier, without rehashing during maintenance.
        if ($password === '' || strlen($password) > 4096 || !DEEC_Password::verify($password, $u['password'])['valid']) throw new RuntimeException('authentication');
        $throttle->success('user:' . $id, $address);
    }

    public function authorize(array $post, array $keys, bool $password = false): void
    {
        if (!DEEC_SystemOperator::updatesAllowed()) throw new RuntimeException('authentication');
        if (!DewawiUpdateFiles::keys($post, $keys) || !is_string($post['csrf'] ?? null) || !hash_equals(self::csrf(), $post['csrf'])) throw new RuntimeException('confirmation');
        if ($password && !is_string($post['password'] ?? null)) throw new RuntimeException('authentication');
        $this->operator(self::context()[0], $password ? $post['password'] : null);
    }

    private function jobs(): array
    {
        $paths = glob($this->files->root . '/*.request.json');
        if (count($paths) > 10000) throw new RuntimeException('configuration');
        $jobs = [];
        foreach ($paths as $path) {
            $r = $this->files->read(basename($path)); $id = $r['id'];
            if (!DewawiUpdateFiles::hex($id)) throw new RuntimeException('configuration');
            $r['status'] = $this->files->exists($id . '.accepted.json') ? 'manual_review' : ($r['expires'] > time() ? 'approved' : 'expired');
            if ($this->files->exists($id . '.result.json')) {
                $result = $this->files->read($id . '.result.json');
                $r['status'] = $result['status']; $r['code'] = $result['code'] ?? null;
            }
            $jobs[] = $r;
        }
        usort($jobs, static fn($a, $b): int => ($a['created_at'] ?? $a['expires']) <=> ($b['created_at'] ?? $b['expires']));
        return $jobs;
    }

    private function settled(): void
    {
        foreach ($this->jobs() as $r) if (!in_array($r['status'], ['completed', 'expired', 'rejected'], true)) throw new RuntimeException('manual_review');
    }

    public function status(): array
    {
        $s = self::session(); $plan = $approval = null;
        if (is_array($s->approval) && $s->approval['expires'] > time() && $s->approval['context'] === self::context()) {
            $approval = $s->approval; $plan = $this->files->read($approval['id'] . '.plan.json');
        }
        $jobs = $this->jobs(); $pending = null;
        foreach ($jobs as $r) if ($r['status'] === 'approved' && $r['context'] === self::context()) $pending = $r['id'];
        $limit = (int)ini_get('max_execution_time');
        $http = str_contains($this->db->fetchOne('SELECT VERSION()'), 'MariaDB') && ($limit === 0 || $limit >= 25) && (!$plan || $plan['http_seconds'] <= 10);
        // Shown for all open steps; each step is checked again before it is approved and executed.
        try { $open = $plan['m1'] ?? $this->pending(new DewawiMigrationInspector($this->db, $this->catalog)); } catch (Throwable $e) { $open = null; }
        return ['maintenance' => $this->files->maintenance(), 'smtp' => $this->smtp(), 'plan' => $plan, 'approval' => $approval, 'pending' => $pending,
            'http_available' => $http, 'jobs' => array_slice($jobs, -10), 'evidence' => $this->files->exists('evidence.json'), 'rights' => $this->missing($open)];
    }

    public function begin(): void
    {
        $this->files->exclusive(function(): void {
            $this->settled();
            if (!$this->files->maintenance()) $this->files->write('maintenance.json', ['id' => bin2hex(random_bytes(16)), 'since' => time(), 'operator' => self::context()[0]]);
        });
    }

    /** Readiness of the stored SMTP passwords with 'open': attention keys no earlier explicit release accepted. */
    public function smtp(): ?array
    {
        $readiness = DEEC_Mail_SmtpConversion::check($this->db);
        if ($readiness) $readiness['open'] = array_values(array_diff($readiness['attention'], $this->accepted()));
        return $readiness;
    }

    private function accepted(): array { return $this->files->exists('smtp-release.json') ? $this->files->read('smtp-release.json')['attention'] : []; }

    /** Runs a data step (the SMTP password conversion) inside the active maintenance $id with the gate held exclusively. */
    public function maintained(string $id, callable $action)
    {
        return $this->files->exclusive(function() use ($id, $action) {
            $this->settled();
            $maintenance = $this->files->maintenance();
            if (!$maintenance) throw new RuntimeException('maintenance_required');
            if (!hash_equals((string)$maintenance['id'], $id)) throw new RuntimeException('maintenance_mismatch');
            return $action();
        });
    }

    /** Ends maintenance; refused while stored SMTP passwords block sending or $accept does not accept their open limitations. */
    public function finish(?string $accept = null): void
    {
        $this->files->exclusive(function() use ($accept): void {
            $this->settled();
            $report = (new DewawiMigrationInspector($this->db, $this->catalog))->inspect();
            if (array_intersect($report['issues'], ['unresolved', 'invalid_history', 'checksum'])) throw new RuntimeException('manual_review');
            // Steps without an operator decision (SMTP and eBay conversion, old sessions). A failed step is never reported as
            // done: the readiness checked by the release still blocks with it, so maintenance stays active.
            $this->secureCredentials();
            if (!DEEC_UpdateDatabase::operatorReady($this->db)) throw new RuntimeException('operator_required');
            $release = DEEC_Mail_SmtpConversion::release(DEEC_Mail_SmtpConversion::check($this->db), $this->accepted(), $accept);
            if ($release) $this->files->write('smtp-release.json', $release + ['operator' => self::context()[0], 'maintenance' => $this->files->maintenance()['id'] ?? null]);
            $this->files->end();
        });
    }

    private function secureCredentials(): void
    {
        if ($this->files->maintenance()) try { (new DEEC_Mail_SmtpConversion($this->db))->secure(); } catch (Throwable $e) {}
        if ($this->files->maintenance()) try { (new DEEC_Ebay_Credentials($this->db))->secure(); } catch (Throwable $e) {}
    }

    /**
     * After a completed step that leaves no operator designated (migration 038) nobody can release normal operation in
     * the browser: the credential steps run now and, unless their readiness needs a decision, maintenance is marked to
     * end with the designation of an operator (DEEC_UpdateMaintenance::enter()).
     */
    private function awaitOperator(): void
    {
        if (DEEC_UpdateDatabase::operatorReady($this->db) || !($maintenance = $this->files->maintenance())) return;
        $this->secureCredentials();
        try { if (DEEC_Mail_SmtpConversion::release(DEEC_Mail_SmtpConversion::check($this->db), $this->accepted(), null)) return; }
        catch (RuntimeException $e) { return; }
        $this->files->write('maintenance.json', $maintenance + ['awaiting' => 'operator']);
    }

    /**
     * Approves ($action 'approve') or removes ('remove') stored SMTP settings selected on the update page, as in the
     * database mode: the approval is a follow-up of the update, also in normal operation; the removal only belongs to the
     * update maintenance. Under the gate and the M1 lock while every update request is settled. Returns the counts.
     */
    public function smtpAccounts(string $action, array $keys): array
    {
        return $this->files->exclusive(function() use ($action, $keys): array {
            $this->settled();
            if ($action === 'remove' && !$this->files->maintenance()) throw new RuntimeException('maintenance_required');
            $inspector = new DewawiMigrationInspector($this->db, $this->catalog);
            $lock = $inspector->lockName();
            if ((int)$this->db->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) throw new RuntimeException('busy');
            try {
                if (array_intersect($inspector->inspect()['issues'], ['unresolved', 'invalid_history', 'checksum'])) throw new RuntimeException('manual_review');
                $conversion = new DEEC_Mail_SmtpConversion($this->db);
                return $action === 'remove' ? $conversion->remove($keys) : $conversion->approve($keys);
            } finally { $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]); }
        });
    }

    private function migrator(): DewawiSqlMigrator
    {
        require_once dirname(__DIR__) . '/migrations/Migrator.php';
        return new DewawiSqlMigrator($this->db, $this->catalog);
    }

    // Privileges these update steps need and this account lacks; without a known plan those of the migration history.
    private function missing(?array $plan): array
    {
        $inspector = new DewawiMigrationInspector($this->db, $this->catalog);
        return $inspector->missingPrivileges($plan ? $inspector->requiredPrivileges($plan) : ['SELECT', 'INSERT', 'UPDATE']);
    }

    private function pending(DewawiMigrationInspector $m): array
    {
        try { return $m->executionPlan($this->control['installation']); }
        catch (DewawiMigrationException $e) {
            if ($e->getMessage() !== 'explicit_baseline_registration_required') throw $e;
            return $m->baselinePlan($this->control['installation']);
        }
    }

    private static function reference($value): bool { return is_string($value) && preg_match('/^[A-Za-z0-9][A-Za-z0-9 .:_-]{0,159}$/D', $value); }

    private function artifact(array $value): void
    {
        if (!is_string($value['file'] ?? null) || !DewawiUpdateFiles::hex($value['sha256'] ?? null, 64)) throw new RuntimeException('evidence');
        $p = $value['file']; DewawiUpdateFiles::outside($p === '' ? '' : dirname($p));
        clearstatcache(true, $p); $s = lstat($p);
        if (realpath($p) !== $p || !$s || ($s['mode'] & 0170000) !== 0100000 || ($s['mode'] & 0077) !== 0 || $s['nlink'] !== 1 || !hash_equals($value['sha256'], hash_file('sha256', $p))) throw new RuntimeException('evidence');
    }

    private function evidence(array $m1): array
    {
        $e = $this->files->read('evidence.json'); $maintenance = $this->files->maintenance(); $now = time();
        $selected = $m1['pending'][0]; $baseline = ($m1['operation'] ?? '') === 'baseline';
        $checksum = $baseline ? $m1['baseline'] : array_values(array_filter($m1['catalog'], static fn($entry): bool => $entry['id'] === $selected))[0]['checksum'];
        if (!DewawiUpdateFiles::keys($e, ['format', 'maintenance', 'installation', 'database', 'expires_at', 'external_writers_stopped', 'writers', 'backup', 'restore', 'historical', 'execution'])
            || $e['format'] !== 1 || !$maintenance || $e['maintenance'] !== $maintenance['id'] || $e['installation'] !== $this->control['installation'] || $e['database'] !== $this->control['database']
            || !is_int($e['expires_at']) || $e['expires_at'] <= $now || $e['external_writers_stopped'] !== true
            || !is_array($e['writers']) || !is_int($e['writers']['checked_at'] ?? null) || $e['writers']['checked_at'] < $maintenance['since'] || $e['writers']['checked_at'] > $now || !self::reference($e['writers']['confirmed_by'] ?? null)
            || !is_array($e['backup']) || !is_int($e['backup']['taken_at'] ?? null) || $e['backup']['taken_at'] < max($maintenance['since'], $now - 3600) || $e['backup']['taken_at'] > $now
            || !is_array($e['restore']) || !is_int($e['restore']['tested_at'] ?? null) || $e['restore']['tested_at'] < $e['backup']['taken_at'] || $e['restore']['tested_at'] > $now || !self::reference($e['restore']['confirmed_by'] ?? null)
            || !is_array($e['execution']) || ($e['execution']['migration'] ?? '') !== $selected || ($e['execution']['checksum'] ?? '') !== $checksum
            || !is_int($e['execution']['http_seconds'] ?? null) || $e['execution']['http_seconds'] < 1) throw new RuntimeException('evidence');
        $this->artifact($e['writers']); $this->artifact($e['backup']); $this->artifact($e['restore']);
        if ($baseline) {
            if (!is_array($e['historical']) || !is_int($e['historical']['checked_at'] ?? null) || $e['historical']['checked_at'] < $maintenance['since'] || $e['historical']['checked_at'] > $now
                || !self::reference($e['historical']['confirmed_by'] ?? null)) throw new RuntimeException('evidence');
            $this->artifact($e['historical']);
        }
        return $e;
    }

    private function plan(DewawiSqlMigrator $m): array
    {
        if (!$this->files->maintenance()) throw new RuntimeException('maintenance');
        $p = $this->pending($m);
        if ($p['database'] !== $this->control['database']) throw new RuntimeException('plan_changed');
        if (!$p['pending']) throw new RuntimeException('verification');
        if ($missing = $this->missing(array_replace($p, ['pending' => [$p['pending'][0]]]))) throw new DewawiPrivilegeException($missing);
        $e = $this->evidence($p);
        return ['format' => 1, 'mode' => 'shared', 'm1' => $p, 'selected' => $p['pending'][0], 'maintenance' => $this->files->maintenance()['id'],
            'evidence_sha256' => hash('sha256', $this->files->bytes('evidence.json')), 'http_seconds' => $e['execution']['http_seconds']];
    }

    public function prepare(): void
    {
        $this->files->exclusive(function(): void {
            $this->settled(); $m = $this->migrator();
            $m->locked(function() use ($m): void {
                $p = $this->plan($m); $id = bin2hex(random_bytes(16));
                $this->files->write($id . '.plan.json', $p);
                self::session()->approval = ['id' => $id, 'digest' => DewawiMigrationInspector::digest($p), 'nonce' => bin2hex(random_bytes(16)), 'context' => self::context(), 'expires' => time() + 600];
            });
        });
    }

    public function approve(array $post): void
    {
        $a = self::session()->approval;
        if (!is_array($a) || $a['context'] !== self::context() || $a['expires'] <= time() || !is_string($post['nonce']) || !hash_equals($a['nonce'], $post['nonce']) || $post['plan'] !== $a['digest'] || $post['confirm'] !== '1') throw new RuntimeException('confirmation');
        $this->files->exclusive(function() use ($a): void {
            $this->settled(); $m = $this->migrator();
            $m->locked(function() use ($m, $a): void {
                $p = $this->files->read($a['id'] . '.plan.json');
                if (!hash_equals($a['digest'], DewawiMigrationInspector::digest($this->plan($m))) || DewawiMigrationInspector::digest($p) !== $a['digest']) throw new RuntimeException('plan_changed');
                $this->files->write($a['id'] . '.request.json', ['id' => $a['id'], 'operator' => self::context()[0], 'context' => self::context(), 'created_at' => time(), 'expires' => $a['expires'], 'digest' => $a['digest'], 'selected' => $p['selected']]);
                self::session()->approval = null;
            });
        });
    }

    public function execute(string $id, bool $cli = false): string
    {
        if (!DewawiUpdateFiles::hex($id)) throw new RuntimeException('confirmation');
        return $this->files->exclusive(function() use ($id, $cli): string {
            $r = $this->files->read($id . '.request.json');
            if (!$cli && $r['context'] !== self::context()) throw new RuntimeException('confirmation');
            if ($this->files->exists($id . '.accepted.json') || $this->files->exists($id . '.result.json')) throw new RuntimeException('manual_review');
            if ($r['expires'] <= time()) throw new RuntimeException('expired');
            foreach ($this->jobs() as $job) if ($job['id'] !== $id && !in_array($job['status'], ['completed', 'expired', 'rejected'], true)) throw new RuntimeException('manual_review');
            $m = $this->migrator();
            try { return $m->locked(function() use ($m, $r, $id, $cli): string {
                $p = $this->files->read($id . '.plan.json');
                if (!hash_equals($r['digest'], DewawiMigrationInspector::digest($p)) || !hash_equals($r['digest'], DewawiMigrationInspector::digest($this->plan($m)))) throw new RuntimeException('plan_changed');
                $this->operator($r['operator']);
                $deadline = microtime(true) + ($cli ? 3600 : 20);
                if (!$cli) {
                    $remaining = (int)ini_get('max_execution_time');
                    if ($p['http_seconds'] > 10 || ($remaining > 0 && $remaining - (microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) < 25)
                        || !str_contains($this->db->fetchOne('SELECT VERSION()'), 'MariaDB')) throw new RuntimeException('alternative');
                    ignore_user_abort(true);
                    $this->db->query('SET SESSION lock_wait_timeout = 3, innodb_lock_wait_timeout = 3, max_statement_time = 5');
                }
                $guard = function() use ($r, $p, $deadline): void {
                    if (microtime(true) >= $deadline || $r['expires'] <= time()) throw new RuntimeException('expired');
                    $e = $this->files->read('evidence.json');
                    if ($e['expires_at'] <= time() || $e['external_writers_stopped'] !== true || $this->files->maintenance()['id'] !== $p['maintenance']
                        || !hash_equals($p['evidence_sha256'], hash('sha256', $this->files->bytes('evidence.json')))
                        || (new DewawiMigrationInspector($this->db, $this->catalog))->databaseIdentity($this->control['installation']) !== $this->control['database']) throw new RuntimeException('evidence');
                    $this->operator($r['operator']);
                };
                $guard();
                $evidence = $this->files->bytes('evidence.json');
                if (!hash_equals($p['evidence_sha256'], hash('sha256', $evidence))) throw new RuntimeException('evidence');
                $this->files->write($id . '.evidence.json', ['source_sha256' => $p['evidence_sha256'], 'source' => $evidence]);
                $this->files->write($id . '.accepted.json', $r + ['at' => time(), 'transport' => $cli ? 'cli' : 'http']);
                $status = 'completed'; $code = null;
                try {
                    if (($p['m1']['operation'] ?? '') === 'baseline') $m->registerApprovedBaseline($p['m1'], $this->control['installation'], $guard);
                    else $m->applyApproved($p['m1'], $this->control['installation'], $guard, true);
                } catch (Throwable $e) { $status = 'manual_review'; $code = in_array($e->getMessage(), self::CODES, true) ? $e->getMessage() : 'manual_review'; }
                $this->files->write($id . '.result.json', ['id' => $id, 'selected' => $p['selected'], 'operator' => $r['operator'], 'status' => $status, 'code' => $code, 'at' => time()]);
                if ($status === 'completed') $this->awaitOperator();
                return $status;
            }); } catch (Throwable $e) {
                if (!$this->files->exists($id . '.accepted.json') && !$this->files->exists($id . '.result.json') && !in_array($e->getMessage(), ['alternative', 'migration_lock_busy'], true)) {
                    $this->files->write($id . '.result.json', ['id' => $id, 'selected' => $r['selected'], 'operator' => $r['operator'], 'status' => 'rejected',
                        'code' => in_array($e->getMessage(), self::CODES, true) ? $e->getMessage() : 'verification', 'at' => time()]);
                }
                throw $e;
            }
        });
    }
}
