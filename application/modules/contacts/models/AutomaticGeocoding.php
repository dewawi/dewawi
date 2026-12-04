<?php

class Contacts_Model_AutomaticGeocoding
{
	public const POSTAL = ['street', 'postcode', 'city', 'country'];
	private const ELIGIBLE = "a.module = 'contacts' AND a.controller = 'contact' AND a.type = 'billing' AND a.deleted = 0 AND c.deleted = 0 AND a.clientid = c.clientid";
	public const ACTIVE = self::ELIGIBLE." AND a.id = (SELECT b.id FROM address b WHERE b.parentid = c.id AND b.clientid = c.clientid AND b.module = 'contacts' AND b.controller = 'contact' AND b.type = 'billing' AND b.deleted = 0 ORDER BY b.ordering, b.id LIMIT 1)";

	public function __construct(private $db) {}

	public static function contactAddress(array $row): bool
	{
		return ($row['module'] ?? '') === 'contacts' && ($row['controller'] ?? '') === 'contact';
	}

	public static function fingerprint(array $row): string
	{
		$values = [];
		foreach (array_merge(['id', 'clientid', 'parentid', 'created'], self::POSTAL) as $field) $values[$field] = !isset($row[$field]) ? null : (string)$row[$field];
		return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
	}

	public static function newState(array $row): array
	{
		return ['geoversion' => bin2hex(random_bytes(16)), 'geostatus' => DEEC_Geoapify::fields($row) ? 'blocked' : 'incomplete', 'geoattempts' => 0, 'geonext' => 0, 'geoaccuracy' => null];
	}

	public function lockContact(array $row): void
	{
		$this->db->fetchOne('SELECT id FROM contact WHERE id = ? AND clientid = ? FOR UPDATE', [(int)$row['parentid'], (int)$row['clientid']]);
	}

	public function selected(int $contact, int $client, bool $forUpdate = false): ?array
	{
		return $this->db->fetchRow('SELECT a.*, c.created AS geocontactcreated FROM address a JOIN contact c ON c.id = a.parentid WHERE c.id = ? AND c.clientid = ? AND '.self::ELIGIBLE.' ORDER BY a.ordering, a.id LIMIT 1'.($forUpdate ? ' FOR UPDATE' : ''), [$contact, $client]) ?: null;
	}

	public function status(int $contact, int $client): array
	{
		$row = $this->selected($contact, $client);
		if ($row && array_diff(['geoversion', 'geostatus', 'geoattempts', 'geonext', 'geoaccuracy'], array_keys($row))) {
			return ['status' => 'schema_required', 'message' => Zend_Registry::get('DEEC_Translate')->t('CONTACTS_GEO_SCHEMA_REQUIRED')];
		}
		$status = $row['geostatus'] ?? ($row ? 'unavailable' : 'incomplete');
		if ($row && DEEC_Geoapify::validPoint($row)) $status = ($row['geoaccuracy'] ?? '') === 'building' ? 'building' : 'available';
		elseif ($row && !DEEC_Geoapify::fields($row)) $status = 'incomplete';
		elseif ($row && !$this->released($row, $this->statusConfiguration())) $status = 'blocked';
		elseif ($row && in_array($status, ['blocked', 'processing', 'retry'], true)) $status = 'pending';
		$key = match ($status) {
			'building' => 'CONTACTS_GEO_BUILDING', 'available' => 'CONTACTS_GEO_AVAILABLE',
			'pending' => 'CONTACTS_GEO_PENDING', 'no_match' => 'CONTACTS_GEO_NO_MATCH',
			'incomplete' => 'CONTACTS_GEO_INCOMPLETE', 'blocked' => 'CONTACTS_GEO_BLOCKED',
			default => 'CONTACTS_GEO_UNAVAILABLE',
		};
		return ['status' => $status, 'message' => Zend_Registry::get('DEEC_Translate')->t($key)];
	}

	private function statusConfiguration(): array
	{
		try { return self::configuration(); }
		catch (Throwable $error) { return []; }
	}

	public static function configuration(?string $path = null): array
	{
		$path = $path ?? (getenv('DEWAWI_AUTOMATIC_GEOCODING_CONFIG') ?: '');
		if ($path === '') return [];
		clearstatcache(true, $path);
		$root = realpath(dirname(__DIR__, 4));
		if ($path[0] !== '/' || realpath($path) !== $path || !is_file($path) || (fileperms($path) & 0077) || (fileperms(dirname($path)) & 0077) || str_starts_with($path, $root.'/')) throw new RuntimeException('private_configuration_required');
		$config = parse_ini_file($path, true, INI_SCANNER_TYPED);
		if (!is_array($config)) throw new RuntimeException('invalid_configuration');
		return $config;
	}

	private static function reference($value): bool
	{
		return is_string($value) && strlen(trim($value)) >= 3 && strlen($value) <= 250 && !preg_match('/[\x00-\x1f\x7f]/', $value);
	}

	public function released(array $row, array $config): bool
	{
		$p = $config['provider'] ?? []; $tenant = $config['tenant:'.(int)$row['clientid']] ?? [];
		$approval = $config['address:'.self::fingerprint($row)] ?? [];
		return ($p['enabled'] ?? false) === true && ($tenant['enabled'] ?? false) === true
			&& self::reference($tenant['approval_reference'] ?? null) && self::reference($p['terms_approval'] ?? null) && self::reference($p['processing_approval'] ?? null)
			&& (int)($p['approval_valid_until'] ?? 0) > time()
			&& ($approval['public'] ?? false) === true && ($approval['non_personal'] ?? false) === true
			&& ($approval['non_confidential'] ?? false) === true && self::reference($approval['review_reference'] ?? null);
	}
}
