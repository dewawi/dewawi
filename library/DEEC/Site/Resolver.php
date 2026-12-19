<?php

class DEEC_Site_Resolver
{
	public function resolveByHost($host, array $options = array())
	{
		$authority = DEEC_Site_Context::parseAuthority((string)$host);
		if ($authority === null) return null;

		$matches = array();

		foreach ($this->getActiveSites() as $shop) {
			$shopData = is_array($shop) ? $shop : $shop->toArray();
			$canonical = DEEC_Site_Context::parseCanonicalUrl((string)($shopData['url'] ?? ''));

			if ($canonical !== null && $this->authorityMatches($authority, $canonical)) $matches[] = [$shopData, $canonical];
		}
		if (array_key_exists('requestPath', $options)) $matches = $this->matchRequestPath($matches, (string)$options['requestPath']);

		if (count($matches) !== 1) return null;

		[$shopData, $canonical] = $matches[0];

		return new DEEC_Site_Context($shopData, array(
			'host' => $authority['host'],
			'port' => $authority['port'],
			'canonicalHost' => $canonical['host'],
			'canonicalPort' => $canonical['port'],
			'indexable' => $this->isIndexable($shopData, $options),
		), $this->detectFeatures($shopData));
	}

	// True when another active site could take requests of this address: the same base path at the same host and port,
	// or for a site of another tenant a base path containing the other, since the longest base path wins.
	public function hasConflict(string $url, int $siteId, int $clientId): bool
	{
		$canonical = DEEC_Site_Context::parseCanonicalUrl($url);
		if ($canonical === null) return false;
		$path = rawurldecode($canonical['path']);

		foreach ($this->getActiveSites() as $shop) {
			$shopData = is_array($shop) ? $shop : $shop->toArray();
			if ((int)$shopData['id'] === $siteId) continue;
			$other = DEEC_Site_Context::parseCanonicalUrl((string)($shopData['url'] ?? ''));
			if ($other === null || $other['host'] !== $canonical['host'] || !$this->portsOverlap($other['port'], $canonical['port'])) continue;
			$otherPath = rawurldecode($other['path']);
			if ($otherPath === $path) return true;
			if ((int)$shopData['clientid'] !== $clientId && (str_starts_with($path, $otherPath . '/') || str_starts_with($otherPath, $path . '/'))) return true;
		}

		return false;
	}

	// A canonical address without port also answers requests on the standard ports 80 and 443.
	private function portsOverlap(?int $first, ?int $second): bool
	{
		return $first === $second || $first === null && in_array($second, [80, 443], true) || $second === null && in_array($first, [80, 443], true);
	}

	protected function getActiveSites()
	{
		return (new Zend_Db_Table('shop'))->fetchAll(array('activated = ?' => 1, 'deleted = ?' => 0));
	}

	protected function authorityMatches(array $request, array $canonical): bool
	{
		if ($request['host'] !== $canonical['host']) return false;
		if ($canonical['port'] !== null) return $request['port'] === $canonical['port'];

		return $request['port'] === null || in_array($request['port'], [80, 443], true);
	}

	protected function matchRequestPath(array $matches, string $requestPath): array
	{
		$decodedPath = rawurldecode($requestPath);
		if ($decodedPath === '' || $decodedPath[0] !== '/' || preg_match('~%(?:25)~i', $requestPath) || preg_match('~%(?![0-9a-f]{2})~i', $requestPath)
			|| str_contains($decodedPath, '//') || str_contains($decodedPath, '\\')
			|| preg_match('/[\x00-\x20\x7f]/', $decodedPath)
			|| preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $decodedPath)) return [];

		$decodedPath = $decodedPath === '/' ? '/' : rtrim($decodedPath, '/');
		$matched = [];
		$length = -1;
		foreach ($matches as $match) {
			$basePath = rawurldecode((string)$match[1]['path']);
			if ($basePath !== '' && $decodedPath !== $basePath && !str_starts_with($decodedPath, $basePath . '/')) continue;

			$baseLength = strlen($basePath);
			if ($baseLength > $length) {
				$matched = [$match];
				$length = $baseLength;
			} elseif ($baseLength === $length) {
				$matched[] = $match;
			}
		}

		return $matched;
	}

	protected function detectFeatures(array $site)
	{
		$features = array('cms');

		if (!empty($site['catalogenabled'])) {
			$features[] = 'catalog';
		}

		if (!empty($site['checkoutenabled'])) {
			$features[] = 'cart';
			$features[] = 'checkout';
		}

		if (!empty($site['contactenabled'])) {
			$features[] = 'contact';
		}

		if (!empty($site['inquiryenabled'])) {
			$features[] = 'inquiry';
		}

		return $features;
	}

	protected function isIndexable(array $site, array $options)
	{
		$siteIndexable = array_key_exists('indexable', $site) ? (bool)$site['indexable'] : true;

		return ($options['environment'] ?? 'production') === 'production'
			&& $siteIndexable;
	}

}
