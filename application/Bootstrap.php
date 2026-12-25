<?php

class Bootstrap extends Zend_Application_Bootstrap_Bootstrap
{

	protected $_user = null;

	protected function _initDoctype()
	{
		$this->bootstrap('view');
		$view = $this->getResource('view');
		$view->addScriptPath(APPLICATION_PATH . '/views/scripts');
		$view->doctype('HTML5');
	}

	protected function _initDeecAutoload()
	{
		Zend_Loader_Autoloader::getInstance()
			->registerNamespace('DEEC_');

		set_include_path(
			get_include_path()
			. PATH_SEPARATOR
			. realpath(APPLICATION_PATH . '/../library')
		);
	}

	protected function _initDeecSession()
	{
		$this->bootstrap('DeecAutoload');

		DEEC_Session::configure();
	}

	protected function _initAuth()
	{
		$this->bootstrap('DeecSession');

		$auth = Zend_Auth::getInstance();

		if($auth->hasIdentity()) {
			$this->bootstrap('Database');
			$this->bootstrap('modules');

			$identity = $auth->getIdentity();
			$userDb = new Users_Model_DbTable_User();
			$account = $userDb->getActiveUserById((int)$identity->id);

			if(!$account) {
				$this->clearAuthentication();
				return;
			}
			// Every request checks the server-side limits of the session and whether the password changed since.
			$ended = DEEC_Session::refresh($account['password']);
			if($ended) {
				$this->clearAuthentication($ended);
				return;
			}

			$user = array(
				'id' => $account['id'],
				'username' => $account['username'],
				'name' => $account['name'],
				'email' => $account['email'],
				'emailsender' => $account['emailsender'],
				'emailsignature' => $account['emailsignature'],
				'smtphost' => $account['smtphost'],
				'smtpuser' => $account['smtpuser'],
				'admin' => $account['admin'],
				// NULL before migration 1.2.0/038 created the column: no operator, administrators may update (DEEC_SystemOperator).
				'systemoperator' => $account['systemoperator'] ?? null,
				'clientid' => $account['clientid'],
				// The home tenant of the account; 'clientid' becomes the selected one below.
				'homeclientid' => (int)$account['clientid'],
				'activated' => $account['activated'],
				'deleted' => $account['deleted']
			);

			Zend_Registry::set('User', $user);

			// Keep the selected client separate from the persisted account assignment.
			$clientId = filter_var($identity->clientid, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			$clientDb = new Application_Model_DbTable_Client();
			if($clientId === false || !array_key_exists($clientId, $clientDb->getSwitchableClients())) {
				$this->clearAuthentication();
				return;
			}

			$user['clientid'] = $clientId;
			// 'admin' means administrator of the selected tenant (DEEC_SystemOperator::administers()).
			if(!empty($user['admin']) && !DEEC_SystemOperator::administers($account, $clientDb->fetchRow($clientDb->select()->where('id = ?', $clientId))?->toArray() ?? [])) $user['admin'] = 0;
			Zend_Registry::set('User', $user);

			// The session keeps only the account and the selected client; account data is read for each request.
			$currentIdentity = (object)['id' => (int)$account['id'], 'clientid' => $clientId];
			if(isset($identity->language)) $currentIdentity->language = $identity->language;
			$auth->getStorage()->write($currentIdentity);
		}
	}

	protected function clearAuthentication(?string $message = null): void
	{
		Zend_Auth::getInstance()->clearIdentity();
		DEEC_Session::logout();
		foreach(['User', 'Client', 'Config'] as $key) {
			if(Zend_Registry::isRegistered($key)) Zend_Registry::getInstance()->offsetUnset($key);
		}
		// The login page tells why the session ended.
		if($message) Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger')->addMessage(['type' => 'warning', 'message' => $message]);
	}

	protected function _initDatabase()
	{
		$this->bootstrap('db');
	}

	protected function _initClient()
	{
		$this->bootstrap('Auth');
		$auth = Zend_Auth::getInstance();
		if($auth->hasIdentity()) {

			$clientDb = new Application_Model_DbTable_Client();
			Zend_Registry::set('Client', Application_Model_DbTable_Client::modules($clientDb->getClient()));
		}
	}

	protected function _initLocale()
	{
		$this->bootstrap('Client');
		$auth = Zend_Auth::getInstance();
		if($auth->hasIdentity()) {
			//Config
			$configDb = new Application_Model_DbTable_Config();
			$config = $configDb->getConfig();
			Zend_Registry::set('Config', $config);
		}

		//Locale
		$authNamespace = new Zend_Session_Namespace('Zend_Auth');
		$localeCode = DEEC_Translate::normalizeLocale((string)($authNamespace->storage->language ?? ''), '');
		if ($localeCode === '') $localeCode = DEEC_Translate::normalizeLocale((string)($config['language'] ?? ''));
		$language = new Zend_Locale($localeCode);
		Zend_Registry::set('Zend_Locale', $language);

		$currency = new Zend_Currency(array(
			'locale' => $language,
			'precision' => 2
		));
		Zend_Registry::set('Zend_Currency', $currency);

		//Time zone
		if(isset($config)) {
			date_default_timezone_set($config['timezone']);
		}

		// Translate
		$localeCode = (string)$language;
		$tr = new DEEC_Translate($localeCode);

		$base = BASE_PATH . '/languages/' . $localeCode;

		// Always load shared keys
		if (is_dir($base . '/default')) {
			$tr->loadDir('default', $base . '/default');
		}

		Zend_Registry::set('DEEC_Translate', $tr);
		Zend_Form::setDefaultTranslator(new DEEC_Translate_Zend($tr));
	}

	protected function _initCache()
	{
		//mb_internal_encoding("UTF-8");
		$frontendOptions = array(
			'lifetime' => 86400, // cache lifetime of 24 hours
			'automatic_serialization' => true
		);

		$backendOptions = array(
			'cache_dir' => BASE_PATH . '/cache/' // Directory where to put the cache files
		);

		// getting a Zend_Cache_Core object
		$cache = Zend_Cache::factory('Core',
						'File',
						$frontendOptions,
						$backendOptions);

		Zend_Registry::set('Zend_Cache', $cache);
	}

	protected function _initPlugins() {
		$front = Zend_Controller_Front::getInstance();
		$front->registerPlugin(new Application_Plugin_Csrf());
		$front->registerPlugin(new Application_Plugin_UpdateMaintenance());
		$front->registerPlugin(new Application_Plugin_Acl());
		$front->registerPlugin(new Application_Plugin_State());
		$front->registerPlugin(new Application_Plugin_Analytics());
		$front->registerPlugin(new Application_Plugin_Client());
		$front->registerPlugin(new Application_Plugin_Translate());
		$front->registerPlugin(new Application_Plugin_ListResponse());
		$front->registerPlugin(new Application_Plugin_SecurityHeaders());
	}

	protected function _initControllerHelpers() {
		Zend_Controller_Action_HelperBroker::addPath(
							APPLICATION_PATH.'/controllers/helpers',
							'Application_Controller_Action_Helper_'
							);
	}

	protected function _initSite()
	{
		$host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
		$resolver = new DEEC_Site_Resolver();
		$options = [
			'environment' => defined('APPLICATION_ENV') ? APPLICATION_ENV : 'production',
			'requestPath' => (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH),
		];
		$siteContext = $resolver->resolveByHost($host, $options) ?? $resolver->resolvePreview($host, $options);

		if ($siteContext) {
			Zend_Registry::set('SiteContext', $siteContext);
			$this->bootstrap('db');
			Application_Model_DbTable_Config::applyTimezone(Zend_Db_Table::getDefaultAdapter(), (int)$siteContext->getClientId());

			// Legacy compatibility
			Zend_Registry::set('Shop', $siteContext->getSite());
		}
	}

	protected function _initSiteRoutes()
	{
		if (!Zend_Registry::isRegistered('SiteContext')) {
			return;
		}

		$this->bootstrap('modules');

		$siteContext = Zend_Registry::get('SiteContext');
		$router = new DEEC_Site_Router();
		$router->registerRoutes($siteContext);
	}

	protected function _initAttachmentRoutes()
	{
		$router = Zend_Controller_Front::getInstance()->getRouter();
		$router->addRoute('stored-file', new Zend_Controller_Router_Route_Regex('(files|media|cache)(?:/(.*))?', [
			'module' => 'contacts', 'controller' => 'attachment', 'action' => 'file',
		], [1 => 'fileArea', 2 => 'storedPath']));
		$router->addRoute('attachment-file', new Zend_Controller_Router_Route_Regex('files/attachments/(.+)', [
			'module' => 'contacts', 'controller' => 'attachment', 'action' => 'download',
		], [1 => 'attachmentPath']));
		// The gallery of a record changes its media under the same prefix; these actions are no stored files.
		$router->addRoute('media-action', new Zend_Controller_Router_Route('media/:action/*', [
			'module' => 'default', 'controller' => 'media',
		], ['action' => '(?:upload|edit|delete)']));
	}

	protected function _initFileManagerRoutes()
	{
		$router = Zend_Controller_Front::getInstance()->getRouter();
		$router->addRoute('file-manager', new Zend_Controller_Router_Route_Regex('library/(FileManager|MediaManager)/(dialog|upload|execute|ajax_calls|force_download)\.php', [
			'module' => 'default', 'controller' => 'media', 'action' => 'manager',
		], [1 => 'managerName', 2 => 'managerScript']));
	}

	protected function _initEmailDeliveryRoutes()
	{
		$router = Zend_Controller_Front::getInstance()->getRouter();

		$defaults = [
			'module' => 'default',
			'controller' => 'email-delivery',
			'action' => 'index',
		];

		$router->addRoute('email-delivery', new Zend_Controller_Router_Route_Static('email-delivery', $defaults));
		$router->addRoute('legacy-email-delivery', new Zend_Controller_Router_Route_Static('campaigns/feedback', $defaults));
	}
}
