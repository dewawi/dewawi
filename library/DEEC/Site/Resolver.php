<?php

class DEEC_Site_Resolver
{
	// Optional operator file naming the addresses of the administration ([administration] url[]); never written by the application.
	public const ADMINISTRATION_FILE = '/configs/site.ini';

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

		return $this->context($shopData, $authority, $canonical, $this->isIndexable($shopData, $options));
	}

	/**
	 * An inactive website for its preview path only (<base path>/_preview/..., DEEC_Site_Preview), so a website can be
	 * previewed before it goes live. Only when no active website claims the request, exactly one inactive website has the
	 * longest matching base path, and its address is none of the administration's in configs/site.ini (an unclear file
	 * resolves nothing). Never indexable; DEEC_Site_Preview::accept() still requires a token for exactly this site.
	 */
	public function resolvePreview($host, array $options): ?DEEC_Site_Context
	{
		$authority = DEEC_Site_Context::parseAuthority((string)$host);
		$requestPath = (string)($options['requestPath'] ?? '');
		if ($authority === null || !str_contains($requestPath, '/' . DEEC_Site_Preview::PATH . '/')) return null;
		$candidates = ['active' => [], 'inactive' => []];
		// Active websites claim their address even while their tenant is deleted; only inactive websites of tenants that are not deleted are previewed.
		foreach (['active' => $this->getReservedSites(), 'inactive' => $this->getSites()] as $state => $sites) foreach ($sites as $shop) {
			$shopData = is_array($shop) ? $shop : $shop->toArray();
			if ($state === 'inactive' && !empty($shopData['activated'])) continue;
			$canonical = DEEC_Site_Context::parseCanonicalUrl((string)($shopData['url'] ?? ''));
			if ($canonical !== null && $this->authorityMatches($authority, $canonical)) $candidates[$state][] = [$shopData, $canonical];
		}
		$addresses = self::administrationAddresses();
		$matches = $this->matchRequestPath($candidates['inactive'], $requestPath);
		// Only where the operator file names the administration: an inactive address was never checked against it.
		if (!$addresses || $this->matchRequestPath($candidates['active'], $requestPath) || count($matches) !== 1) return null;
		[$shopData, $canonical] = $matches[0];
		if ($this->coversAdministrationAddresses($canonical['url'], $addresses)) return null;
		$preview = rawurldecode($canonical['path']) . '/' . DEEC_Site_Preview::PATH . '/';
		if (!str_starts_with(rawurldecode($requestPath), $preview)) return null;
		return $this->context($shopData, $authority, $canonical, false);
	}

	// True when another active site could take requests of this address: the same base path at the same host and port,
	// or for a site of another tenant a base path containing the other, since the longest base path wins.
	public function hasConflict(string $url, int $siteId, int $clientId): bool
	{
		$canonical = DEEC_Site_Context::parseCanonicalUrl($url);
		if ($canonical === null) return false;
		$path = rawurldecode($canonical['path']);

		foreach ($this->getReservedSites() as $shop) {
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

	// True when a site at this address would take requests the administration answers at this host and base path:
	// its base path contains the administration's, or starts with a module or other path of the administration.
	public function coversAdministration(string $url, string $host, string $basePath): bool
	{
		$canonical = DEEC_Site_Context::parseCanonicalUrl($url);
		$authority = DEEC_Site_Context::parseAuthority($host);
		if ($canonical === null || $authority === null || !$this->authorityMatches($authority, $canonical)) return false;
		$path = rawurldecode($canonical['path']);
		$basePath = rtrim(rawurldecode($basePath), '/');
		if ($path === $basePath || str_starts_with($basePath, $path . '/')) return true;
		if (!str_starts_with($path, $basePath . '/')) return false;
		return in_array(strtolower(explode('/', substr($path, strlen($basePath) + 1))[0]), self::administrationPaths(), true);
	}

	/**
	 * Addresses of the administration named by the operator in configs/site.ini, as parsed canonical addresses. Request
	 * headers never add one. [] when the file does not exist; null when it cannot be read or holds an invalid address.
	 */
	public static function administrationAddresses(?string $path = null): ?array
	{
		$path ??= BASE_PATH . self::ADMINISTRATION_FILE;
		clearstatcache(true, $path);
		if (!file_exists($path) && !is_link($path)) return [];
		$ini = is_file($path) && !is_link($path) ? @parse_ini_file($path, true, INI_SCANNER_RAW) : false;
		if (!is_array($ini) || !is_array($ini['administration'] ?? []) || !is_array($ini['administration']['url'] ?? [])) return null;
		$addresses = [];
		foreach ($ini['administration']['url'] ?? [] as $url) {
			$canonical = DEEC_Site_Context::parseCanonicalUrl(trim((string)$url));
			if ($canonical === null) return null;
			$addresses[] = $canonical;
		}
		return $addresses;
	}

	// True when a site at this address would take requests of one of the given administration addresses.
	public function coversAdministrationAddresses(string $url, array $addresses): bool
	{
		foreach ($addresses as $address) {
			if ($this->coversAdministration($url, substr($address['origin'], strlen($address['scheme']) + 3), $address['path'])) return true;
		}
		return false;
	}

	// First path segments the administration routes itself: its modules, default controllers and stored files.
	public static function administrationPaths(): array
	{
		$front = Zend_Controller_Front::getInstance();
		$paths = array_keys((array)$front->getControllerDirectory());
		foreach (glob(dirname(__DIR__, 3) . '/application/controllers/*Controller.php') ?: [] as $file) {
			$paths[] = strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', basename($file, 'Controller.php')));
		}
		return array_values(array_unique(array_merge($paths, ['files', 'media', 'cache', 'library', 'login', 'logout'])));
	}

	// A canonical address without port also answers requests on the standard ports 80 and 443.
	private function portsOverlap(?int $first, ?int $second): bool
	{
		return $first === $second || $first === null && in_array($second, [80, 443], true) || $second === null && in_array($first, [80, 443], true);
	}

	// Active websites that answer requests: a website of a deleted tenant is not served.
	protected function getActiveSites()
	{
		return $this->selectSites()->where('s.activated = ?', 1)->query()->fetchAll();
	}

	// Active and inactive websites that are not deleted, of tenants that are not deleted.
	protected function getSites()
	{
		return $this->selectSites()->query()->fetchAll();
	}

	// Active websites keep their address while their tenant is deleted, so restoring the tenant cannot meet a second website there.
	protected function getReservedSites()
	{
		return (new Zend_Db_Table('shop'))->fetchAll(array('activated = ?' => 1, 'deleted = ?' => 0));
	}

	private function selectSites(): Zend_Db_Select
	{
		return Zend_Db_Table::getDefaultAdapter()->select()->from(['s' => 'shop'])->join(['c' => 'client'], 'c.id = s.clientid', [])
			->where('s.deleted = ?', 0)->where('c.deleted = ?', 0);
	}

	protected function authorityMatches(array $request, array $canonical): bool
	{
		if ($request['host'] !== $canonical['host']) return false;
		if ($canonical['port'] !== null) return $request['port'] === $canonical['port'];

		return $request['port'] === null || in_array($request['port'], [80, 443], true);
	}

	private function context(array $shopData, array $authority, array $canonical, bool $indexable): DEEC_Site_Context
	{
		return new DEEC_Site_Context($shopData, array(
			'host' => $authority['host'],
			'port' => $authority['port'],
			'canonicalHost' => $canonical['host'],
			'canonicalPort' => $canonical['port'],
			'indexable' => $indexable,
		), $this->detectFeatures($shopData));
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
