<?php

/**
 * Preview of an unpublished page on its website's own address, where the administration's session does not exist.
 * The administration issues a token for one page of one website; the website accepts it from a POST and a cookie limited
 * to that page's preview path, checking it again on every request. The token is sealed with the installation key
 * (DEEC_Mail_Credentials, purpose 'preview'), bound to website and page, unreadable and short-lived; nothing is stored.
 * It must never appear in an address, a link, a log or an error message. Every check that fails shows nothing.
 * Contract and integration: docs/cms-drafts.md, "Preview".
 */
final class DEEC_Site_Preview
{
	public const COOKIE = 'dewawi_preview';
	public const PATH = 'site-preview';
	public const LIFETIME = 3600;
	private const VERSION = 1;
	// A page with a draft (Admin_Service_PageDraft) is previewed from exactly that draft.
	private const DRAFT_VERSION = 2;
	private const KEYS = [1 => ['v', 'client', 'site', 'page', 'user', 'expires'], 2 => ['v', 'client', 'site', 'page', 'draft', 'revision', 'user', 'expires']];

	/**
	 * Token for a page the account may edit now: an active administrator of the page's tenant (DEEC_SystemOperator::
	 * administers()), the page and its website not deleted and the website with an address. 'action' is the preview
	 * address to POST the token to. With a draft of the page, the token is bound to it (version 2): a discarded, published or
	 * replaced draft ends the preview, while later saves of the same draft are shown.
	 * @return array{action: string, token: string, expires: int}
	 * @throws DomainException MESSAGES_PREVIEW_UNAVAILABLE
	 */
	public static function issue(Zend_Db_Adapter_Abstract $db, int $userId, int $pageId, ?int $now = null): array
	{
		$now ??= time();
		$page = self::page($db, $pageId);
		$site = $page ? self::site($db, (int)$page['shopid'], (int)$page['clientid']) : null;
		$address = $site ? DEEC_Site_Context::parseCanonicalUrl((string)$site['url']) : null;
		if (!$address || !self::issuer($db, $userId, (int)$page['clientid'])) throw new DomainException('MESSAGES_PREVIEW_UNAVAILABLE');
		$draft = self::draft($db, $pageId, (int)$page['clientid']);
		$claims = ['v' => $draft ? self::DRAFT_VERSION : self::VERSION, 'client' => (int)$page['clientid'], 'site' => (int)$site['id'], 'page' => $pageId]
			+ ($draft ? ['draft' => (int)$draft['id'], 'revision' => self::revision($draft)] : []) + ['user' => $userId, 'expires' => $now + self::LIFETIME];
		try {
			$token = DEEC_Mail_Credentials::seal($db, 'preview', self::context($claims['site'], $pageId), json_encode($claims, JSON_THROW_ON_ERROR));
		} catch (RuntimeException $exception) {
			throw new DomainException('MESSAGES_PREVIEW_UNAVAILABLE');
		}
		return ['action' => $address['url'] . '/' . self::PATH . '/' . $pageId, 'token' => $token, 'expires' => $claims['expires']];
	}

	/**
	 * The claims {client, site, page, user, expires} of a token for this page of the website the request resolved to, plus
	 * {draft, revision} for a draft preview, or null. Checked again on every request: seal, expiry, website and page, that the
	 * issuer may still edit the page, and that the draft still exists unchanged in its identity.
	 */
	public static function accept(Zend_Db_Adapter_Abstract $db, ?string $token, DEEC_Site_Context $site, int $pageId, ?int $now = null): ?array
	{
		if ($token === null || $token === '' || strlen($token) > 1024 || $pageId < 1) return null;
		try {
			$claims = json_decode(DEEC_Mail_Credentials::open('preview', self::context((int)$site->getSiteId(), $pageId), $token), true, 4, JSON_THROW_ON_ERROR);
		} catch (Throwable $exception) {
			return null;
		}
		$now ??= time();
		if (!is_array($claims) || !is_int($claims['v'] ?? null) || array_keys($claims) !== (self::KEYS[$claims['v']] ?? null)
			|| array_filter($claims, 'is_int') !== array_diff_key($claims, ['revision' => true]) || array_key_exists('revision', $claims) && !is_string($claims['revision'])
			|| $claims['expires'] <= $now || $claims['expires'] > $now + self::LIFETIME) return null;
		if ($claims['site'] !== (int)$site->getSiteId() || $claims['client'] !== (int)$site->getClientId() || $claims['page'] !== $pageId) return null;
		$page = self::page($db, $pageId);
		if (!$page || (int)$page['shopid'] !== $claims['site'] || (int)$page['clientid'] !== $claims['client']
			|| !self::site($db, $claims['site'], $claims['client']) || !self::issuer($db, $claims['user'], $claims['client'])) return null;
		if ($claims['v'] === self::DRAFT_VERSION) {
			$draft = self::draft($db, $pageId, $claims['client']);
			if (!$draft || (int)$draft['id'] !== $claims['draft'] || !hash_equals(self::revision($draft), $claims['revision'])) return null;
		}
		return $claims;
	}

	// Response headers of every preview response, also of a refused one: never cached, indexed or passed on as referrer.
	public static function headers(Zend_Controller_Response_Abstract $response): void
	{
		$response->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
			->setHeader('X-Robots-Tag', 'noindex, nofollow, noarchive', true)
			->setHeader('Referrer-Policy', 'no-referrer', true);
	}

	// Cookie options for the token: only this page's preview path of the website, not readable by scripts, until it expires.
	public static function cookie(DEEC_Site_Context $site, int $pageId, int $expires, bool $secure): array
	{
		return ['expires' => $expires, 'path' => rtrim($site->getBasePath(), '/') . '/' . self::PATH . '/' . $pageId, 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax'];
	}

	private static function context(int $siteId, int $pageId): array
	{
		return ['site' => $siteId, 'page' => $pageId];
	}

	private static function page(Zend_Db_Adapter_Abstract $db, int $pageId): ?array
	{
		return $db->fetchRow('SELECT id, shopid, clientid FROM page WHERE id = ? AND deleted = 0', [$pageId]) ?: null;
	}

	private static function site(Zend_Db_Adapter_Abstract $db, int $siteId, int $clientId): ?array
	{
		return $db->fetchRow('SELECT id, url FROM shop WHERE id = ? AND clientid = ? AND deleted = 0', [$siteId, $clientId]) ?: null;
	}

	private static function draft(Zend_Db_Adapter_Abstract $db, int $pageId, int $clientId): ?array
	{
		return $db->fetchRow('SELECT id, pageid, basehash, created FROM pagedraft WHERE pageid = ? AND clientid = ?', [$pageId, $clientId]) ?: null;
	}

	// Identity of a draft, not of its content: ids can come back after a restart of older database servers, so a draft
	// created again after discarding or publishing must not inherit the preview of the one before.
	private static function revision(array $draft): string
	{
		return hash('sha256', $draft['id'] . '|' . $draft['pageid'] . '|' . $draft['basehash'] . '|' . $draft['created']);
	}

	// Editing pages is administration (admin module): the issuer must still administer the page's tenant.
	private static function issuer(Zend_Db_Adapter_Abstract $db, int $userId, int $clientId): bool
	{
		$account = $db->fetchRow('SELECT * FROM user WHERE id = ?', [$userId]);
		$client = $db->fetchRow('SELECT id, parentid, deleted FROM client WHERE id = ?', [$clientId]);
		return $account && $client && DEEC_SystemOperator::administers($account, $client);
	}
}
