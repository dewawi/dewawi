<?php

class Admin_UpdatesController extends DEEC_Controller_AdminAction
{
    public function init()
    {
        if (!DEEC_SystemOperator::updatesAllowed()) throw new Zend_Controller_Action_Exception('Forbidden', 403);
        $action = $this->getRequest()->getActionName();
        $options = $this->options();
        $mode = DEEC_UpdateMaintenance::mode($options);
        if ($mode !== 'database') {
            require_once dirname(APPLICATION_PATH) . '/library/DEEC/UpdateDatabase.php';
            if ((new DEEC_UpdateDatabase(Zend_Db_Table::getDefaultAdapter()))->exists()) throw new Zend_Controller_Action_Exception('Conflicting update storage', 409);
        }
        $actions = $mode === 'database' ? ['index', 'check', 'prepare', 'run', 'cancel', 'smtp'] : ($mode === 'shared' ? ['index', 'initialize', 'approve', 'maintenance', 'prepare', 'execute', 'finish', 'smtp'] : ['index', 'approve']);
        if (!in_array($action, $actions, true)) throw new Zend_Controller_Action_Exception('Not found', 404);
        $methods = $action !== 'index' ? ['POST'] : ['GET', 'HEAD'];
        if (!in_array($this->getRequest()->getMethod(), $methods, true)) {
            $this->getResponse()->setHeader('Allow', implode(', ', $methods), true);
            throw new Zend_Controller_Action_Exception('Method not allowed', 405);
        }
        parent::init();
        $this->view->toolbar = null;
        $this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
    }

    protected function shouldPrepareAttachmentDirectory(): bool { return false; }

    private function options(): array { return Zend_Controller_Front::getInstance()->getParam('bootstrap')->getOption('systemUpdates') ?? []; }

    private function hosting(bool $initializing = false): ?DewawiHostingUpdates
    {
        $options = $this->options();
        $selection = DEEC_UpdateMaintenance::storage($options, dirname(APPLICATION_PATH), $initializing);
        if (!$selection) return null;
        if (!$initializing && $selection['record'] && !$selection['ready']) throw new RuntimeException('storage_incomplete');
        require_once dirname(APPLICATION_PATH) . '/tools/updates/Hosting.php';
        return new DewawiHostingUpdates($selection['path'], Zend_Db_Table::getDefaultAdapter(), dirname(APPLICATION_PATH) . '/install/config/migrations', $initializing, $selection);
    }

    protected function queue(): ?Admin_Service_SystemUpdates
    {
        $options = $this->options();
        if (DEEC_UpdateMaintenance::mode($options) !== 'worker') return null;
        if (empty($options['queuePath']) || !is_string($options['queuePath'])) return null;
        return new Admin_Service_SystemUpdates(new DewawiUpdateFiles($options['queuePath'], 'web'));
    }

    private function inspector(): DewawiMigrationInspector
    {
        require_once dirname(APPLICATION_PATH) . '/tools/migrations/Inspector.php';
        return new DewawiMigrationInspector(Zend_Db_Table::getDefaultAdapter(), dirname(APPLICATION_PATH) . '/install/config/migrations');
    }

    public function indexAction()
    {
        require_once dirname(APPLICATION_PATH) . '/library/DEEC/Version.php';
        set_error_handler(static function(int $severity): bool {
            if (!(error_reporting() & $severity)) return false;
            throw new ErrorException('update_inspection_failed');
        });
        $inspector = null;
        try {
            $inspector = $this->inspector();
            $report = $inspector->inspect();
        } catch (Throwable $error) {
            $report = ['baseline' => 'unknown', 'last' => null, 'pending' => null, 'issues' => ['catalog_invalid'], 'migrations' => []];
        } finally {
            restore_error_handler();
        }
        $version = dewawiVersion();
        if ($version === null) $report['issues'][] = 'version_invalid';
        $names = [];
        foreach ($report['migrations'] as $migration) $names[$migration['id']] = $this->migrationName($migration['id']);
        $this->view->migrationNames = $names;
        // Migration 038 leaves maintenance on until the server operator designates an operator; said before it runs.
        $this->view->operatorStep = (bool)array_filter($report['migrations'], static fn(array $m): bool => $m['id'] === DEEC_UpdateDatabase::OPERATOR_MIGRATION && in_array($m['status'], ['pending', 'started', 'failed'], true));
        $databaseMode = DEEC_UpdateMaintenance::mode($this->options()) === 'database';
        $this->view->databaseMode = $databaseMode;
        if ($databaseMode) {
            require_once dirname(APPLICATION_PATH) . '/tools/updates/Database.php';
            $this->view->assign(['applicationVersion' => $version, 'updateReport' => $report, 'databaseCsrf' => DewawiDatabaseUpdates::csrf(), 'databaseState' => null, 'databaseRoute' => null, 'databaseRoutes' => []]
                + $this->catalogOverview($report, $version, $inspector));
            try {
                $service = $this->database();
                $this->view->databaseState = $state = $service->status();
                $this->assignSmtp($state['smtp'], $state['maintenance_id']);
                // Approval (and in maintenance removal) of stored SMTP settings while no update request is unsettled.
                $this->view->smtpActions = empty($state['blocked']) && empty($state['remainder']);
                $session = DewawiDatabaseUpdates::session();
                $this->view->smtpResult = $session->smtpResult; $session->smtpResult = null;
                $routes = $pending = [];
                foreach ($report['migrations'] as $migration) {
                    if ($migration['status'] !== 'pending') continue;
                    $plan = ['pending' => [$migration['id']]];
                    if ($migration['id'] === DewawiMigrationInspector::BASELINE) $plan['operation'] = 'baseline';
                    $routes[$migration['id']] = $service->suitability($plan);
                    $pending[] = $migration['id'];
                }
                $this->view->databaseRoutes = $routes;
                // The plan preparation would bind: the baseline registers alone, feature updates run as one complete plan.
                if ($pending) $this->view->databaseRoute = $service->suitability($pending[0] === DewawiMigrationInspector::BASELINE ? ['pending' => [$pending[0]], 'operation' => 'baseline'] : ['pending' => $pending]);
                if ($state['job']) $this->view->terminal = $service->terminalCommand($state['job'], Zend_Controller_Front::getInstance()->getParam('bootstrap')->getEnvironment());
            }
            catch (Throwable $e) { $this->view->updateApprovalError = $this->databaseError($e); }
            $this->assignMessages(); return;
        }
        $state = $confirmation = $hostingState = $hostingCsrf = null;
        $hostingSetup = ['status' => 'unavailable', 'source' => null, 'code' => null];
        $hostingMode = DEEC_UpdateMaintenance::mode($this->options()) === 'shared';
        set_error_handler(static function(int $severity): bool {
            if (!(error_reporting() & $severity)) return false;
            throw new ErrorException('update_queue_unavailable');
        });
        try {
            $queue = $this->queue();
            if ($queue && isset($inspector)) { $state = $queue->state($inspector); $confirmation = $queue->confirmation($state); }
            if ($hostingMode) {
                require_once dirname(APPLICATION_PATH) . '/tools/updates/Hosting.php';
                $selection = DEEC_UpdateMaintenance::storage($this->options(), dirname(APPLICATION_PATH), true);
                if ($selection) {
                    $hostingCsrf = DewawiHostingUpdates::csrf();
                    $hostingSetup = ['status' => 'available', 'source' => $selection['source'], 'code' => null];
                    if (($selection['record'] && !$selection['ready']) || (is_dir($selection['path']) && iterator_count(new FilesystemIterator($selection['path'])) > 0)) $hostingSetup['status'] = 'incomplete';
                    if ((!$selection['record'] || $selection['ready']) && is_file($selection['path'] . '/control.json')) {
                        $hostingState = $this->hosting()->status(); $hostingSetup['status'] = 'initialized';
                        $this->assignSmtp($hostingState['smtp'], $hostingState['maintenance']['id'] ?? null);
                        $this->view->smtpActions = true;
                        $session = DewawiHostingUpdates::session();
                        $this->view->smtpResult = $session->smtpResult; $session->smtpResult = null;
                    }
                }
            }
        } catch (Throwable $error) {
            $state = null;
            $pinned = @lstat(dirname(APPLICATION_PATH) . '/configs/update-storage.json') !== false || @lstat(dirname(APPLICATION_PATH) . '/configs/update-storage.ready.json') !== false;
            $hostingSetup = ['status' => $hostingSetup['source'] === null && !$pinned ? 'unavailable' : 'blocked', 'source' => $hostingSetup['source'],
                'code' => class_exists('DewawiHostingUpdates', false) && in_array($error->getMessage(), DewawiHostingUpdates::CODES, true) ? $error->getMessage() : 'configuration'];
            $hostingCsrf = null;
        }
        finally { restore_error_handler(); }
        // The worker mode has no maintenance for data steps: the readiness is shown, the conversion needs another mode.
        if (!$hostingMode) $this->assignSmtp(($smtp = DEEC_Mail_SmtpConversion::check(Zend_Db_Table::getDefaultAdapter())) ? $smtp + ['open' => $smtp['attention']] : null, null);
        $this->view->assign(['applicationVersion' => $version, 'updateReport' => $report, 'workerState' => $state, 'updateConfirmation' => $confirmation,
            'hostingMode' => $hostingMode, 'hostingState' => $hostingState, 'hostingCsrf' => $hostingCsrf,
            'hostingSetup' => $hostingSetup,
            'submittedUpdate' => Admin_Service_SystemUpdates::session()->submitted]);
        $this->assignMessages();
    }

    // SMTP readiness for updates/smtp.phtml with the operator command base for the conversion inside maintenance $id.
    // The update page is no permanent account administration: outside maintenance it shows only follow-ups of the update,
    // a blocking step (credentials still to convert) or passwords the conversion left awaiting approval.
    private function assignSmtp(?array $readiness, ?string $id): void
    {
        if ($readiness && $id === null && !$readiness['blocking'] && empty($readiness['counts']['approval'])) $readiness = null;
        $php = $this->options()['phpCliPath'] ?? 'php';
        $environment = Zend_Controller_Front::getInstance()->getParam('bootstrap')->getEnvironment();
        $this->view->assign(['smtpReadiness' => $readiness, 'smtpMaintenance' => $id,
            'smtpCommand' => 'cd ' . escapeshellarg(realpath(dirname(APPLICATION_PATH))) . ' && APPLICATION_ENV=' . escapeshellarg($environment) . ' ' . escapeshellarg((string)$php) . ' application/cli/smtp-credentials.php']);
    }

    public function approveAction()
    {
        if (DEEC_UpdateMaintenance::mode($this->options()) === 'shared') return $this->hostingAction('approve');
        set_error_handler(static function(int $severity): bool {
            if (!(error_reporting() & $severity)) return false;
            throw new ErrorException('update_queue_unavailable');
        });
        try {
            $queue = $this->queue();
            if (!$queue) throw new RuntimeException('worker_unavailable');
            $queue->approve((array)$this->getRequest()->getPost(), $this->inspector());
            return $this->_helper->redirector->gotoSimple('index', 'updates', 'admin');
        } catch (Throwable $error) {
            $forbidden = $error instanceof Zend_Controller_Action_Exception && $error->getCode() === 403;
            $this->getResponse()->setHttpResponseCode($forbidden ? 403 : 409);
            $this->view->updateApprovalError = $forbidden ? 'UPDATES_CONFIRM_INVALID' : 'UPDATES_APPROVAL_FAILED';
            $this->_helper->viewRenderer->setRender('index');
            $this->indexAction();
        } finally { restore_error_handler(); }
    }

    public function maintenanceAction() { return $this->hostingAction('maintenance'); }
    public function initializeAction() { return $this->hostingAction('initialize'); }
    public function prepareAction() { return DEEC_UpdateMaintenance::mode($this->options()) === 'database' ? $this->databaseAction('prepare') : $this->hostingAction('prepare'); }
    public function executeAction() { return $this->hostingAction('execute'); }
    public function finishAction() { return $this->hostingAction('finish'); }

    private function database(): DewawiDatabaseUpdates
    {
        require_once dirname(APPLICATION_PATH) . '/tools/updates/Database.php';
        return new DewawiDatabaseUpdates(Zend_Db_Table::getDefaultAdapter(), dirname(APPLICATION_PATH), $this->options());
    }

    private function databaseError(Throwable $error): string
    {
        require_once dirname(APPLICATION_PATH) . '/tools/updates/Database.php';
        return 'UPDATES_DB_ERROR_' . strtoupper(DewawiDatabaseUpdates::code($error));
    }

    // Convention: UPDATES_MIGRATION_<FILE DESCRIPTION>; the readable file description is shown until a translation exists.
    private function migrationName(string $id): string
    {
        if ($id === DewawiMigrationInspector::BASELINE) return $this->view->translate('UPDATES_DB_REGISTER');
        $slug = preg_replace('/^[0-9]+-/', '', basename($id, '.sql'));
        $suffix = strtoupper(str_replace('-', '_', $slug));
        $translator = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate') : null;
        return $translator instanceof DEEC_Translate && $translator->has('UPDATES_MIGRATION_' . $suffix) ? $this->view->translate('UPDATES_MIGRATION_' . $suffix) : ucfirst(str_replace('-', ' ', $slug));
    }

    // Release state per transition, actual migration level and original SQL of open steps, all from the validated catalog.
    private function catalogOverview(array $report, ?string $version, ?DewawiMigrationInspector $inspector): array
    {
        $development = null; $unreleased = $sources = $transitions = [];
        foreach ($report['migrations'] as $migration) {
            if ($migration['transition'] === null) continue;
            $to = explode('-', $migration['transition'], 2)[1];
            if ($version !== null && version_compare($to, $version, '>')) {
                $unreleased[$migration['id']] = $to;
                if ($development === null || version_compare($to, $development, '>')) $development = $to;
            }
            $transitions[$to]['total'] = ($transitions[$to]['total'] ?? 0) + 1;
            $transitions[$to]['done'] = ($transitions[$to]['done'] ?? 0) + ($migration['status'] === 'completed' ? 1 : 0);
            if ($inspector && in_array($migration['status'], ['pending', 'started', 'failed'], true)) $sources[$migration['id']] = $inspector->source($migration['id']);
        }
        // Only a valid history establishes a level: the baseline, then every completely applied transition in order.
        $level = $report['pending'] !== null && $report['baseline'] === 'completed' ? substr(DewawiMigrationInspector::BASELINE, strlen('baseline/')) : null;
        $partial = null;
        if ($level !== null) foreach ($transitions as $to => $counts) {
            if ($counts['done'] === $counts['total']) { $level = (string)$to; continue; }
            if ($counts['done'] > 0) $partial = ['version' => (string)$to] + $counts;
            break;
        }
        return ['developmentVersion' => $development, 'unreleasedMigrations' => $unreleased, 'schemaLevel' => $level, 'schemaPartial' => $partial, 'migrationSources' => $sources];
    }

    public function checkAction() { return $this->databaseAction('check'); }
    public function runAction() { return $this->databaseAction('run'); }
    public function cancelAction() { return $this->databaseAction('cancel'); }
    public function smtpAction() { return DEEC_UpdateMaintenance::mode($this->options()) === 'database' ? $this->databaseAction('smtp') : $this->hostingAction('smtp'); }

    private function databaseAction(string $action)
    {
        set_error_handler(static function(int $severity): bool {
            if (!(error_reporting() & $severity)) return false;
            throw new ErrorException('update_database_unavailable');
        });
        try {
            $service = $this->database(); $post = (array)$this->getRequest()->getPost();
            // Starting an already approved request again (e.g. after a busy gate) posts only the request; its stored approval applies.
            $retry = $action === 'run' && !array_diff(array_keys($post), ['csrf', 'job']);
            $keys = $action === 'run' ? ($retry ? ['csrf', 'job'] : ['csrf', 'job', 'confirm', 'backup', 'restore', 'writers', 'historical', 'historical_reference'])
                : ($action === 'cancel' ? ['csrf', 'smtp_accept'] : ($action === 'smtp' ? ['csrf', 'operation', 'select', 'confirm'] : ['csrf']));
            $service->authorize($post, $keys);
            if ($action === 'check') $service->check();
            elseif ($action === 'smtp') {
                if (!in_array($post['operation'], ['approve', 'remove'], true) || $post['confirm'] !== '1') throw new RuntimeException('confirmation');
                if (!is_array($post['select'] ?? null)) throw new RuntimeException('selection_invalid');
                DewawiDatabaseUpdates::session()->smtpResult = ['operation' => $post['operation']] + $service->smtpAccounts($post['operation'], array_values($post['select']));
            }
            elseif ($action === 'prepare') $service->prepare();
            elseif ($action === 'cancel') $service->finish(is_string($post['smtp_accept'] ?? null) ? $post['smtp_accept'] : null);
            elseif (!is_string($post['job'])) throw new RuntimeException('confirmation');
            else $service->execute($post['job'], array_intersect_key($post, array_flip(['confirm', 'backup', 'restore', 'writers', 'historical', 'historical_reference'])));
            return $this->_helper->redirector->gotoSimple('index', 'updates', 'admin');
        } catch (Throwable $error) {
            $this->view->updateApprovalError = $key = $this->databaseError($error);
            $this->view->updateMissingRights = $error instanceof DewawiPrivilegeException ? $error->missing : [];
            // Unusable requests keep their 403 contract; every other refusal is a state conflict.
            $this->getResponse()->setHttpResponseCode(in_array($key, ['UPDATES_DB_ERROR_AUTHENTICATION', 'UPDATES_DB_ERROR_CONFIRMATION', 'UPDATES_DB_ERROR_EXPIRED'], true) ? 403 : 409);
            $this->_helper->viewRenderer->setRender('index'); $this->indexAction();
        } finally { restore_error_handler(); }
    }

    private function hostingAction(string $action)
    {
        require_once dirname(APPLICATION_PATH) . '/tools/updates/Hosting.php';
        set_error_handler(static function(int $severity): bool {
            if (!(error_reporting() & $severity)) return false;
            throw new ErrorException('configuration');
        });
        try {
            $h = $this->hosting($action === 'initialize');
            if (!$h) throw new RuntimeException('configuration');
            $post = (array)$this->getRequest()->getPost();
            $keys = ['csrf'];
            if (in_array($action, ['initialize', 'maintenance', 'approve', 'execute', 'finish', 'smtp'], true)) $keys[] = 'password';
            if ($action === 'smtp') {
                $keys = array_merge($keys, ['operation', 'select', 'confirm']);
                $post += ['select' => []];
            }
            if ($action === 'approve') $keys = array_merge($keys, ['nonce', 'plan', 'confirm']);
            if ($action === 'initialize') $keys[] = 'confirm';
            if ($action === 'execute') $keys[] = 'request';
            if ($action === 'finish' && array_key_exists('smtp_accept', $post)) $keys[] = 'smtp_accept';
            $h->authorize($post, $keys, in_array('password', $keys, true));
            if ($action === 'initialize') {
                if ($post['confirm'] !== '1') throw new RuntimeException('confirmation');
                $h->initialize();
            }
            elseif ($action === 'maintenance') $h->begin();
            elseif ($action === 'prepare') $h->prepare();
            elseif ($action === 'approve') $h->approve($post);
            elseif ($action === 'execute') $h->execute(is_string($post['request']) ? $post['request'] : '');
            elseif ($action === 'finish') $h->finish(is_string($post['smtp_accept'] ?? null) ? $post['smtp_accept'] : null);
            elseif ($action === 'smtp') {
                if (!in_array($post['operation'], ['approve', 'remove'], true) || $post['confirm'] !== '1') throw new RuntimeException('confirmation');
                if (!is_array($post['select'])) throw new RuntimeException('selection_invalid');
                DewawiHostingUpdates::session()->smtpResult = ['operation' => $post['operation']] + $h->smtpAccounts($post['operation'], array_values($post['select']));
            }
            return $this->_helper->redirector->gotoSimple('index', 'updates', 'admin');
        } catch (Throwable $error) {
            $code = in_array($error->getMessage(), DewawiHostingUpdates::CODES, true) ? $error->getMessage() : 'verification';
            $this->getResponse()->setHttpResponseCode(in_array($code, ['confirmation', 'authentication'], true) ? 403 : 409);
            $this->view->updateApprovalError = 'UPDATES_HOST_CODE_' . strtoupper($code);
            $this->view->updateMissingRights = $error instanceof DewawiPrivilegeException ? $error->missing : [];
            $this->_helper->viewRenderer->setRender('index');
            $this->indexAction();
        } finally { restore_error_handler(); }
    }
}
