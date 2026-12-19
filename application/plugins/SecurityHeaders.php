<?php

class Application_Plugin_SecurityHeaders extends Zend_Controller_Plugin_Abstract
{
	public function dispatchLoopShutdown(): void
	{
		$response = $this->getResponse();
		$request = $this->getRequest();
		$publicSite = $request
			&& $request->getModuleName() === 'shops'
			&& Zend_Registry::isRegistered('SiteContext')
			&& Zend_Registry::get('SiteContext') instanceof DEEC_Site_Context;

		$response->setHeader('X-Content-Type-Options', 'nosniff', true);
		// A stricter policy a response set itself (e.g. the website preview, DEEC_Site_Preview::headers()) stays.
		if (!$this->hasHeader($response, 'Referrer-Policy')) $response->setHeader('Referrer-Policy', 'strict-origin-when-cross-origin', true);
		$response->setHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()', true);
		if (!$this->hasHeader($response, 'Cache-Control')) $response->setHeader('Cache-Control', 'private, no-store', true);

		if (!$publicSite) {
			$response->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
			$response->setHeader('X-Frame-Options', 'SAMEORIGIN', true);
			// A policy a page set itself (e.g. the sandbox of a file shown in the browser) stays and gets the frame rule.
			$policy = $this->header($response, 'Content-Security-Policy');
			$response->setHeader('Content-Security-Policy', $policy === null ? "frame-ancestors 'self'" : (str_contains($policy, 'frame-ancestors') ? $policy : $policy . "; frame-ancestors 'self'"), true);
			return;
		}

		// A website that may not be indexed is never followed either; a response that already says so keeps its own rule.
		$robots = (string)$this->header($response, 'X-Robots-Tag');
		if (!Zend_Registry::get('SiteContext')->isIndexable() && !(str_contains($robots, 'noindex') && str_contains($robots, 'nofollow'))) {
			$response->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
		}
	}

	private function hasHeader(Zend_Controller_Response_Http $response, string $name): bool
	{
		return $this->header($response, $name) !== null;
	}

	private function header(Zend_Controller_Response_Http $response, string $name): ?string
	{
		foreach ($response->getHeaders() as $header) {
			if (strcasecmp($header['name'], $name) === 0) return (string)$header['value'];
		}

		return null;
	}
}
