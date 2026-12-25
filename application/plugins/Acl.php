<?php

class Application_Plugin_Acl extends Zend_Controller_Plugin_Abstract
{
	public function routeShutdown(Zend_Controller_Request_Abstract $request): void
	{
		// All access, CSRF and state rules compare route names exactly, so only the one spelling that dispatches is accepted.
		if (!$this->isCanonicalRoute($request)) {
			$this->rejectRoute($request);
			return;
		}

		if($this->isPublicRequest($request)) return;

		$auth = Zend_Auth::getInstance();
		// A session logged in with a known default password can only replace it or log out.
		if ($auth->hasIdentity() && !empty($_SESSION[DEEC_Session::PASSWORD_CHANGE_KEY]) && !$this->isPasswordChangeRequest($request)) {
			$this->requirePasswordChange($request);
			return;
		}
		if ($request->getModuleName() === 'default' && $request->getControllerName() === 'trash' && $request->getActionName() === 'add') {
			// The JSON endpoint checks the actual target module and delete permission.
			if (!$auth->hasIdentity()) $this->denyAccess($request);
			return;
		}
		// The media actions check the rights to their record themselves; the gallery's sorting is no such action.
		if ($request->getModuleName() === 'default' && $request->getControllerName() === 'media' && in_array($request->getActionName(), ['manager', 'upload', 'edit', 'delete'], true)) {
			if (!$auth->hasIdentity()) $this->denyAccess($request);
			return;
		}

		if(!$auth->hasIdentity()) {
			$this->handleGuestRequest($request);
			return;
		}

		$this->handleAuthenticatedRequest($request);
	}

	private function handleAuthenticatedRequest(
		Zend_Controller_Request_Abstract $request
	): void {
		$module = $request->getModuleName();
		$controller = $request->getControllerName();

		if ($module === 'default' && $controller === 'error') {
			$this->logPermit($request);
			return;
		}

		$user = Zend_Registry::get('User');
		// Functions of the whole installation: the operator only, not the administrator of a tenant (updates: DEEC_SystemOperator::updater()).
		if ($module === 'admin' && $controller === 'updates') {
			if (!DEEC_SystemOperator::updatesAllowed()) $this->denyAccess($request);
			return;
		}
		if ($module === 'admin' && (in_array($controller, ['storage', 'info', 'module'], true)
			|| $controller === 'client' && in_array($request->getActionName(), ['add', 'copy', 'delete'], true))) {
			if (!DEEC_SystemOperator::allowed()) $this->denyAccess($request);
			return;
		}
		if ($module === 'shops' && $controller === 'order') {
			$permission = new DEEC_Permission((array)$user);
			$action = $request->getActionName();
			$allowed = in_array($action, ['index', 'search', 'view', 'edit', 'state', 'createsalesorder'], true)
				&& $permission->hasPermission('sales', 'salesorder', 'view');
			if (in_array($action, ['state', 'createsalesorder'], true)) $allowed = $allowed && $permission->hasPermission('sales', 'salesorder', 'edit');
			if ($action === 'createsalesorder') $allowed = $allowed && $permission->hasPermission('sales', 'salesorder', 'add');
			if (!$allowed) $this->denyAccess($request);
			return;
		}

		// Mailbox membership is checked for every read; the open default for unknown modules must not apply here.
		if ($module === 'mail') {
			$actions = ['index' => ['index', 'message', 'attachment', 'read', 'unread', 'readall', 'folder', 'work', 'link', 'contact', 'analyse', 'hint', 'bulk', 'bulkstop', 'review', 'mark', 'follow', 'suggest', 'move', 'moveback', 'moveresult', 'keepgroup', 'keepback', 'state', 'expand', 'reply', 'check', 'attachmentcheck', 'file', 'knowledge'], 'mailbox' => ['index', 'view', 'edit', 'save', 'discover', 'sync', 'pause', 'resume', 'retry', 'confirm', 'remove', 'member', 'folder', 'sender', 'sentcopy', 'ai'],
				'compose' => ['index', 'edit', 'save', 'upload', 'documents', 'attach', 'renew', 'unfile', 'discard', 'adopt', 'send', 'view', 'file', 'again', 'copy', 'contacts', 'hints']];
			if (!in_array($request->getActionName(), $actions[$controller] ?? [], true)) $this->denyAccess($request);
			return;
		}

		// The documents decide reading and managing per user themselves (Application_Service_Documents::role()), those of
		// a record by the rights to that record (Application_Service_RecordDocuments).
		if ($module === 'default' && $controller === 'documents') {
			if (!in_array($request->getActionName(), ['index', 'view', 'file', 'package', 'folder', 'place', 'rules', 'details', 'upload', 'import', 'withdraw', 'assign', 'packages', 'record', 'pick', 'use', 'usefile'], true)) $this->denyAccess($request);
			return;
		}

		if ($module === 'admin' || $module === 'ebay' && $controller === 'log') {
			if (!empty($user['admin'])) {
				return;
			}

			$this->denyAccess($request);
			return;
		}

		if ($controller === 'downloads') {
			return;
		}

		$permission = new DEEC_Permission((array)$user);
		if ($request->getActionName() === 'delete' && !$permission->hasModule($module)) {
			$this->denyAccess($request);
			return;
		}

		/*
		 * Preserve the current behavior:
		 * modules without a permission column are not blocked.
		 */
		if (!$permission->hasModule($module)) {
			return;
		}

		$resolvedController = $permission->resolveController($request);

		if (
			!$permission->hasController(
				$module,
				$resolvedController
			)
		) {
			$this->denyAccess($request);
			return;
		}

		if ($permission->hasRoutePermission($request)) {
			return;
		}

		$this->denyAccess(
			$request,
			$permission->hasPermission(
				$module,
				$resolvedController,
				'view'
			),
			$resolvedController
		);
	}

    private function handleGuestRequest(
	    Zend_Controller_Request_Abstract $request
    ): void {
	    if ($request->getModuleName() === 'shops' && in_array($request->getControllerName(), ['index', 'item', 'category', 'page', 'tag', 'cart', 'checkout', 'contact', 'inquiry'], true)) {
		    return;
	    }

	    if ($this->isLoginRequest($request)) {
		    return;
	    }

	    if (
		    $request instanceof Zend_Controller_Request_Http
		    && $request->isXmlHttpRequest()
	    ) {
		    $this->forwardToSessionExpired($request);
		    return;
	    }

	    $this->redirectToLogin($request);
    }

    private function forwardToSessionExpired(
	    Zend_Controller_Request_Abstract $request
    ): void {
	    $request
		    ->setModuleName('users')
		    ->setControllerName('user')
		    ->setActionName('session');
    }

	private function isPasswordChangeRequest(Zend_Controller_Request_Abstract $request): bool
	{
		return $request->getModuleName() === 'users' && $request->getControllerName() === 'user'
			&& in_array($request->getActionName(), ['password', 'logout', 'lock', 'unlock', 'keepalive', 'language'], true);
	}

	private function requirePasswordChange(Zend_Controller_Request_Abstract $request): void
	{
		if ($request instanceof Zend_Controller_Request_Http && !$request->isXmlHttpRequest() && in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
			Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->gotoSimple('password', 'user', 'users');
			return;
		}
		$this->getResponse()->setHttpResponseCode(403);
		$request->setModuleName('default')->setControllerName('error')->setActionName('forbidden');
	}

	private function isLoginRequest(
		Zend_Controller_Request_Abstract $request
	): bool {
		return $request->getModuleName() === 'users'
			&& $request->getControllerName() === 'user'
			&& $request->getActionName() === 'login';
	}

	private function isPublicRequest(Zend_Controller_Request_Abstract $request): bool
	{
		if (
			$request instanceof Zend_Controller_Request_Http
			&& $request->getModuleName() === 'shops'
			&& in_array($request->getControllerName(), ['robots', 'sitemap'], true)
			&& $request->getActionName() === 'index'
			&& in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)
			&& Zend_Registry::isRegistered('SiteContext')
			&& Zend_Registry::get('SiteContext') instanceof DEEC_Site_Context
		) {
			return true;
		}

		if (
			$request instanceof Zend_Controller_Request_Http
			&& $request->getModuleName() === 'shops'
			&& $request->getControllerName() === 'redirect'
			&& $request->getActionName() === 'index'
			&& in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)
			&& Zend_Registry::isRegistered('SiteContext')
			&& Zend_Registry::get('SiteContext') instanceof DEEC_Site_Context
		) {
			return true;
		}

		if (
			$request instanceof Zend_Controller_Request_Http
			&& $request->getModuleName() === 'shops'
			&& $request->getControllerName() === 'search'
			&& $request->getActionName() === 'index'
			&& in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)
			&& Zend_Registry::isRegistered('SiteContext')
			&& Zend_Registry::get('SiteContext') instanceof DEEC_Site_Context
		) {
			return true;
		}

		// The preview checks its token itself on every request (DEEC_Site_Preview); without one, or with another method, it
		// shows nothing (403/405) instead of leading to the administration's login.
		if (
			$request instanceof Zend_Controller_Request_Http
			&& $request->getModuleName() === 'shops'
			&& $request->getControllerName() === 'preview'
			&& $request->getActionName() === 'index'
			&& Zend_Registry::isRegistered('SiteContext')
			&& Zend_Registry::get('SiteContext') instanceof DEEC_Site_Context
		) {
			return true;
		}

		if (
			$request instanceof Zend_Controller_Request_Http
			&& $request->getModuleName() === 'shops'
			&& $request->getControllerName() === 'consent'
			&& $request->getActionName() === 'save'
			&& strtoupper($request->getMethod()) === 'POST'
			&& Zend_Registry::isRegistered('SiteContext')
			&& Zend_Registry::get('SiteContext') instanceof DEEC_Site_Context
		) {
			return true;
		}

		// The file action authorizes private objects itself and also serves public shop assets.
		if ($request->getModuleName() === 'contacts' && $request->getControllerName() === 'attachment' && $request->getActionName() === 'file') return true;
		if(
			$request->getModuleName() === 'default'
			&& $request->getControllerName() === 'feedback'
			&& $request->getActionName() === 'index'
		) {
			return true;
		}

		if(
			$request->getModuleName() === 'campaigns'
			&& $request->getControllerName() === 'unsubscribe'
			&& $request->getActionName() === 'index'
		) {
			return true;
		}

		// Amazon SNS posts bounces and complaints without a session (also over the legacy route campaigns/feedback); the
		// controller accepts only messages signed for the topic a tenant configured (DEEC_Sns).
		return $request instanceof Zend_Controller_Request_Http
			&& $request->getModuleName() === 'default'
			&& $request->getControllerName() === 'email-delivery'
			&& $request->getActionName() === 'index'
			&& $request->isPost();
	}

	/**
	 * The dispatcher maps "Log", "log-" or "DELETE" to the same controller or action as "log" and "delete";
	 * a case-insensitive filesystem would also load LogController.php for "lo-g".
	 */
	private function isCanonicalRoute(Zend_Controller_Request_Abstract $request): bool
	{
		foreach ([$request->getModuleName(), $request->getControllerName(), $request->getActionName()] as $name) {
			if (!is_string($name) || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $name)) return false;
		}

		$dispatcher = Zend_Controller_Front::getInstance()->getDispatcher();
		$directory = $dispatcher->getControllerDirectory($request->getModuleName());
		if (!is_string($directory)) return true;
		$file = $dispatcher->formatControllerName($request->getControllerName()) . '.php';

		// Action methods are already matched case-sensitively by Zend_Controller_Action::dispatch().
		return !is_file($directory . '/' . $file) || in_array($file, scandir($directory), true);
	}

	private function rejectRoute(Zend_Controller_Request_Abstract $request): void
	{
		$error = new ArrayObject([], ArrayObject::ARRAY_AS_PROPS);
		$error->type = Zend_Controller_Plugin_ErrorHandler::EXCEPTION_NO_ROUTE;
		$error->exception = new Zend_Controller_Router_Exception('Non-canonical route name', 404);
		$error->request = clone $request;
		$request
			->setParam('error_handler', $error)
			->setModuleName('default')
			->setControllerName('error')
			->setActionName('error');
	}

	private function redirectToLogin(
		Zend_Controller_Request_Abstract $request
	): void {
		$redirector = Zend_Controller_Action_HelperBroker::getStaticHelper(
			'redirector'
		);

		$params = [
			$request->getModuleName(),
			$request->getControllerName(),
			$request->getActionName(),
		];

		$id = $request->getParam('id');

		if ($id !== null && $id !== '') {
			$params[] = $id;
		}

		$redirector->gotoSimple(
			'login',
			'user',
			'users',
			[
				'url' => implode('|', $params),
			]
		);
	}

	private function denyAccess(
		Zend_Controller_Request_Abstract $request,
		bool $canViewController = false,
		?string $resolvedController = null
	): void {
		$this->logDenied($request);

		$flashMessenger =
			Zend_Controller_Action_HelperBroker::getStaticHelper(
				'FlashMessenger'
			);

		$redirector =
			Zend_Controller_Action_HelperBroker::getStaticHelper(
				'redirector'
			);

		if ($canViewController && $resolvedController !== null && !$request->isPost() && !$request->isXmlHttpRequest()) {
			if (
				$request->getActionName() === 'edit'
				&& (int)$request->getParam('id', 0) > 0
			) {
				// Reading the record is allowed: the reader sees it with a neutral hint, not a refusal.
				$flashMessenger->addMessage(['type' => 'info', 'message' => 'MESSAGES_READ_ONLY']);

				$redirector->gotoSimple(
					'view',
					$request->getControllerName(),
					$request->getModuleName(),
					[
						'id' => (int)$request->getParam('id'),
					]
				);

				return;
			}

			$flashMessenger->addMessage('MESSAGES_ACCESS_DENIED');

			$redirector->gotoSimple(
				'index',
				$request->getControllerName(),
				$request->getModuleName()
			);

			return;
		}

		$flashMessenger->addMessage('MESSAGES_ACCESS_DENIED');

		// Route to a response-only action so the denied controller cannot run.
		$this->getResponse()->setHttpResponseCode(403);
		$request
			->setModuleName('default')
			->setControllerName('error')
			->setActionName('forbidden');
	}

	private function logPermit(
		Zend_Controller_Request_Abstract $request
	): void {
		error_log(
			'PERMIT/'
			. $request->getModuleName()
			. '/'
			. $request->getControllerName()
			. '/'
			. $request->getActionName()
		);
	}

	private function logDenied(
		Zend_Controller_Request_Abstract $request
	): void {
		error_log(
			'NO_PERMIT/'
			. $request->getModuleName()
			. '/'
			. $request->getControllerName()
			. '/'
			. $request->getActionName()
		);

		error_log(
			'NO_PERMIT'
			. $request->getRequestUri()
		);
	}
}
