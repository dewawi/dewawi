<?php

class ErrorController extends Zend_Controller_Action
{
	// Statuses of refused requests (Zend_Controller_Action_Exception codes) and the fixed message shown for them.
	private const MESSAGES = [400 => 'Bad request', 403 => 'Forbidden', 404 => 'Page not found', 405 => 'Method not allowed', 409 => 'Conflict', 500 => 'Application error', 503 => 'Update pending'];

	protected $_date = null;

	protected $_user = null;

	/**
	 * FlashMessenger
	 *
	 * @var Zend_Controller_Action_Helper_FlashMessenger
	 */
	protected $_flashMessenger = null;

	public function init()
	{
		if (in_array($this->getRequest()->getActionName(), ['error', 'forbidden', 'request'], true)) {
			return;
		}

		$params = $this->_getAllParams();

		$this->_date = date('Y-m-d H:i:s');

		$this->view->id = isset($params['id']) ? $params['id'] : 0;
		$this->view->action = $params['action'];
		$this->view->controller = $params['controller'];
		$this->view->module = $params['module'];
		if(Zend_Registry::isRegistered('User')) {
			$this->view->user = $this->_user = Zend_Registry::get('User');
			$this->view->mainmenu = $this->_helper->MainMenu->getMainMenu();
		}
		$this->_flashMessenger = $this->_helper->getHelper('FlashMessenger');
	}

	public function forbiddenAction()
	{
		$this->_helper->layout->disableLayout();
		$request = $this->getRequest();
		$response = $this->getResponse()->setHttpResponseCode(403)->setHeader('Cache-Control', 'no-store', true);
		// Opened pages get the localized error page; scripts and other clients keep the short text answer.
		if ($request->isGet() && !$request->isXmlHttpRequest() && stripos((string)$request->getHeader('Accept'), 'text/html') !== false) {
			$this->view->message = self::MESSAGES[403];
			$this->_helper->viewRenderer->setScriptAction('error');
			$response->setHeader('Content-Type', 'text/html; charset=UTF-8', true);
			return;
		}
		$this->_helper->viewRenderer->setNoRender(true);
		$response->setHeader('Content-Type', 'text/plain; charset=UTF-8', true)->setBody('Forbidden');
	}

	public function requestAction()
	{
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		$request = $this->getRequest();
		$status = (int)$request->getParam('_request_error_status', 403) === 405 ? 405 : 403;
		$message = $status === 405 ? 'MESSAGES_REQUEST_METHOD_NOT_ALLOWED' : 'MESSAGES_CSRF_FAILED';
		$response = $this->getResponse()->setHttpResponseCode($status)->setHeader('Cache-Control', 'no-store', true);
		if ($status === 405) $response->setHeader('Allow', 'POST', true);
		if ($request->isXmlHttpRequest() || stripos((string)$request->getHeader('Accept'), 'application/json') !== false || stripos((string)$request->getHeader('Content-Type'), 'application/json') === 0) {
			$response->setHeader('Content-Type', 'application/json; charset=UTF-8', true)->setBody(json_encode(['ok' => false, 'message' => $message]));
		} else {
			$response->setHeader('Content-Type', 'text/html; charset=UTF-8', true)->setBody('<!DOCTYPE html><html><meta charset="utf-8"><p role="alert">'.htmlspecialchars($this->view->translate($message), ENT_QUOTES, 'UTF-8').'</p></html>');
		}
	}

	public function errorAction()
	{
		$errors = $this->_getParam('error_handler');
		$exception = $errors->exception ?? new RuntimeException('No error information available.');
		$this->_helper->layout->disableLayout();
		$response = $this->getResponse();
		$response->clearBody();
		foreach (['Content-Disposition', 'Content-Length', 'Location'] as $header) $response->clearHeader($header);
		$response->setHeader('Cache-Control', 'no-store', true);

		$status = $this->isNotFound($errors) ? 404 : (int)$exception->getCode();
		if (!$exception instanceof Zend_Controller_Action_Exception && $status !== 404 || !isset(self::MESSAGES[$status])) $status = 500;
		// A table or column of a database update that has not run yet: unavailable until the update, not an application error.
		if (($status = DEEC_UpdateDatabase::unavailable($response, $exception, $status)) === 503) {
			$this->view->updateLink = DEEC_SystemOperator::updatesAllowed() ? $this->view->url(['module' => 'admin', 'controller' => 'updates', 'action' => 'index'], 'default', true) : null;
		}
		$response->setHttpResponseCode($status);
		$this->view->message = self::MESSAGES[$status];

		if ($status >= 500) {
			// Always retain the full exception even if the application logger is unavailable.
			error_log((string)$exception);
			try {
				if ($log = $this->getLog()) $log->crit((string)$exception);
			} catch (Throwable $loggingException) {
				error_log((string)$loggingException);
			}
		} else {
			// Refused or unknown requests are expected: one line with the route and the kind of refusal, without trace or exception text.
			$source = $errors->request ?? $this->getRequest();
			$route = preg_replace('/[^A-Za-z0-9_.-]/', '?', [$source->getModuleName(), $source->getControllerName(), $source->getActionName()]);
			error_log(sprintf('DEWAWI HTTP %d %s %s (%s)', $status, $this->getRequest()->getMethod(), implode('/', $route), get_class($exception)));
		}

		$debug = defined('APPLICATION_ENV') && APPLICATION_ENV === 'development' && $this->getInvokeArg('displayExceptions');
		$this->view->exception = $debug ? $exception : null;
		$request = $this->getRequest();
		if ($request->isXmlHttpRequest() || stripos($request->getHeader('Accept') ?: '', 'application/json') !== false) {
			$error = ['ok' => false, 'message' => $this->view->message];
			if ($debug) $error['exception'] = (string)$exception;
			return $this->_helper->json($error);
		}
		$this->getResponse()->setHeader('Content-Type', 'text/html; charset=UTF-8', true);
	}

	protected function isNotFound($errors): bool
	{
		return $errors && (in_array($errors->type, [
			Zend_Controller_Plugin_ErrorHandler::EXCEPTION_NO_ROUTE,
			Zend_Controller_Plugin_ErrorHandler::EXCEPTION_NO_CONTROLLER,
			Zend_Controller_Plugin_ErrorHandler::EXCEPTION_NO_ACTION,
		], true) || (
			$errors->exception instanceof Zend_Controller_Action_Exception
			&& (int)$errors->exception->getCode() === 404
		));
	}

	public function getLog()
	{
		$bootstrap = $this->getInvokeArg('bootstrap');
		if (!$bootstrap || !$bootstrap->hasPluginResource('Log')) {
			return false;
		}
		$log = $bootstrap->getResource('Log');
		return $log;
	}


}
