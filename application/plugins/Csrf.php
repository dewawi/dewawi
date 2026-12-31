<?php

class Application_Plugin_Csrf extends Zend_Controller_Plugin_Abstract
{
	public const READ_ACTIONS = ['index', 'edit', 'view', 'search', 'select', 'get', 'export', 'import', 'password', 'validate',
		'bergcold', 'selection', 'inquiryform', 'history', 'map', 'mapdata', 'geocodingstatus', 'suggest', 'download', 'file', 'technical', 'shipping', 'toolbar',
		'recipients', 'errors', 'reminders', 'contacts', 'preview', 'correction', 'correctionpdf', 'correctionexport',
		'xrechnung', 'reconstructed', 'reviewdownload', 'error', 'forbidden', 'session', 'request'];
	public const ADD_FORMS = ['calendar/index', 'contacts/download', 'contacts/inquiry', 'contacts/downloadset', 'items/ledger'];
	// Read-only routes whose action names are not generic read actions.
	public const READ_ROUTES = ['mail/index/message', 'mail/index/attachment', 'mail/index/hint', 'mail/index/prepare', 'mail/index/knowledge', 'mail/index/moveresult', 'mail/index/state', 'mail/index/expand', 'default/documents/package', 'default/documents/record', 'default/documents/pick', 'default/documents/usefile', 'mail/compose/documents', 'contacts/contact/documentfiles', 'items/item/condition', 'items/item/template', 'items/item/units'];
	public const PUBLIC_ROUTES = [
		'index' => ['index'], 'item' => ['index', 'leasing', 'feed'], 'category' => ['index'], 'page' => ['index'],
		'tag' => ['index'], 'search' => ['index'], 'robots' => ['index'], 'sitemap' => ['index'], 'redirect' => ['index'],
		'consent' => ['save'], 'cart' => ['index', 'add', 'update', 'count', 'remove', 'clear'],
		'checkout' => ['index', 'send', 'success'], 'contact' => ['send', 'success', 'error'], 'inquiry' => ['index', 'success'],
		// The preview token posted from the administration replaces the CSRF token (DEEC_Site_Preview).
		'preview' => ['index'],
	];
	private ?string $verifiedToken = null;

	public function preDispatch(Zend_Controller_Request_Abstract $request)
	{
		if (!$request instanceof Zend_Controller_Request_Http) return;
		if ($this->hasIndependentProtection($request) || !Zend_Auth::getInstance()->hasIdentity()) {
			if (Zend_Registry::isRegistered('RequestCsrfToken')) Zend_Registry::getInstance()->offsetUnset('RequestCsrfToken');
			return;
		}
		$token = DEEC_Session::csrfToken();
		Zend_Registry::set('RequestCsrfToken', $token);
		$action = $request->getActionName();
		if ($request->getControllerName() === 'error' && $request->getModuleName() === 'default') return;
		if (in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
			if ($request->getModuleName() === 'admin' && $request->getControllerName() === 'export' && $action === 'export') return $this->reject($request, 405);
			$form = $request->getModuleName().'/'.$request->getControllerName();
			if ($form === 'contacts/attachment' && $action === 'upload') return;
			if (in_array($action, self::READ_ACTIONS, true) || ($action === 'add' && in_array($form, self::ADD_FORMS, true)) || in_array($form . '/' . $action, self::READ_ROUTES, true)) return;
			return $this->reject($request, 405);
		}
		if (!$request->isPost()) return $this->reject($request, 405);
		$submitted = $request->getHeader('X-DEWAWI-CSRF') ?: $request->getPost('_csrf', $this->verifiedToken);
		if (!DEEC_Session::validCsrfToken($submitted)) return $this->reject($request, 403);
		$this->verifiedToken = $token;
		// Security metadata must not enter strict business payloads or persistence.
		unset($_POST['_csrf'], $_GET['_csrf']);
		$request->setParam('_csrf', null);
	}

	public function hasIndependentProtection(Zend_Controller_Request_Abstract $request): bool
	{
		$route = $request->getModuleName().'/'.$request->getControllerName().'/'.$request->getActionName();
		if (in_array($route, ['users/user/login', 'default/feedback/index', 'campaigns/unsubscribe/index', 'default/media/manager'], true)) return true;
		return $request->getModuleName() === 'shops' && Zend_Registry::isRegistered('SiteContext')
			&& Zend_Registry::get('SiteContext') instanceof DEEC_Site_Context
			&& in_array($request->getActionName(), self::PUBLIC_ROUTES[$request->getControllerName()] ?? [], true);
	}

	private function reject(Zend_Controller_Request_Abstract $request, int $status): void
	{
		$this->getResponse()->setHttpResponseCode($status)->setHeader('Cache-Control', 'no-store', true);
		if ($status === 405) $this->getResponse()->setHeader('Allow', 'POST', true);
		$request->setModuleName('default')->setControllerName('error')->setActionName('request')->setParam('_request_error_status', $status)->setDispatched(false);
	}

	public function dispatchLoopShutdown(): void
	{
		$request = $this->getRequest();
		if (!$request instanceof Zend_Controller_Request_Http || $this->hasIndependentProtection($request) || !Zend_Registry::isRegistered('RequestCsrfToken')) return;
		$response = $this->getResponse();
		foreach ($response->getHeaders() as $header) {
			if (strcasecmp($header['name'], 'Content-Type') === 0 && stripos($header['value'], 'text/html') !== 0) return;
		}
		$html = $response->getBody();
		// Keep literal markup inside scripts/styles/textareas untouched.
		$html = preg_replace_callback('~<(script|style|textarea)\b[^>]*>.*?</\1\s*>|<form\b[^>]*>~is', function ($match) use ($request) {
			$tag = $match[0];
			if (!preg_match('/^<form\b/i', $tag) || preg_match('/\sdata-dewawi-csrf\s*=/i', $tag)) return $tag;
			if (!preg_match('/\smethod\s*=\s*(?:"post"|\x27post\x27|post(?=\s|>))/i', $tag)) return $tag;
			$action = '';
			if (preg_match('/\saction\s*=\s*(?:"([^"]*)"|\x27([^\x27]*)\x27|([^\s>]+))/i', $tag, $attrs)) $action = $attrs[1] ?: ($attrs[2] ?? '') ?: ($attrs[3] ?? '');
			if (!$this->isApplicationUrl(html_entity_decode($action, ENT_QUOTES, 'UTF-8'), $request)) return $tag;
			return $tag.DEEC_Session::csrfField();
		}, $html);
		$response->setBody($html);
	}

	public function isApplicationUrl(string $url, Zend_Controller_Request_Http $request): bool
	{
		if (str_contains($url, '\\') || preg_match('/^[a-z][a-z0-9+.-]*:/i', $url) && !preg_match('~^https?://~i', $url)) return false;
		$parts = parse_url($url);
		if ($parts === false) return false;
		if (isset($parts['host'])) {
			$origin = parse_url($request->getScheme().'://'.$request->getHttpHost());
			if (strcasecmp($parts['host'], $origin['host']) !== 0 || ($parts['scheme'] ?? $request->getScheme()) !== $request->getScheme()
				|| ($parts['port'] ?? ($request->getScheme() === 'https' ? 443 : 80)) !== ($origin['port'] ?? ($request->getScheme() === 'https' ? 443 : 80))) return false;
		}
		$path = rawurldecode($parts['path'] ?? '');
		if ($path === '') return true;
		if ($path[0] !== '/') $path = dirname((string)parse_url($request->getRequestUri(), PHP_URL_PATH)).'/'.$path;
		$segments = [];
		foreach (explode('/', $path) as $segment) {
			if ($segment === '..') array_pop($segments);
			elseif ($segment !== '' && $segment !== '.') $segments[] = $segment;
		}
		$path = '/'.implode('/', $segments);
		$base = rawurldecode(rtrim($request->getBaseUrl(), '/'));
		return $base === '' || $path === $base || str_starts_with($path, $base.'/');
	}
}
