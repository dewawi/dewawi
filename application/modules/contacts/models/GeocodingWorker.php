<?php

class Contacts_Model_GeocodingWorker extends Contacts_Model_AutomaticGeocoding
{
	private array $config = [];
	public function __construct(private $adapter, private string $configPath) { parent::__construct($adapter); }
	protected function now(): int { return time(); }

	private function options(): array
	{
		$this->config = self::configuration($this->configPath);
		$p = $this->config['provider'] ?? [];
		if (($p['enabled'] ?? false) !== true) return $p;
		if (!preg_match('/^[a-zA-Z0-9_-]{16,200}$/D', $p['api_key'] ?? '')) throw new RuntimeException('invalid_provider_configuration');
		foreach (['daily_credits' => 3000, 'interval_seconds' => 3600] as $key => $max) {
			if (filter_var($p[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]) === false) throw new RuntimeException('explicit_provider_limits_required');
		}
		return $p;
	}

	public function diagnose(int $client): array
	{
		$p = $this->options();
		$counts = $this->adapter->fetchPairs('SELECT COALESCE(a.geostatus, IF(a.latitude BETWEEN -90 AND 90 AND a.longitude BETWEEN -180 AND 180, \'available\', \'legacy\')), COUNT(*) FROM address a JOIN contact c ON c.id = a.parentid WHERE a.clientid = ? AND '.self::ACTIVE.' GROUP BY 1', [$client]);
		return ['enabled' => ($p['enabled'] ?? false) === true, 'tenant_enabled' => ($this->config['tenant:'.$client]['enabled'] ?? false) === true, 'statuses' => $counts, 'external_requests' => 0];
	}

	public function review(int $contact, int $client): array
	{
		$row = $this->selected($contact, $client);
		if (!$row) throw new RuntimeException('address_not_found');
		return ['address_id' => (int)$row['id'], 'fingerprint' => self::fingerprint($row), 'complete' => DEEC_Geoapify::fields($row) !== null, 'released' => $this->released($row, self::configuration($this->configPath)), 'external_requests' => 0];
	}

	public function run(int $client, int $limit): array
	{
		if ($limit < 1 || $limit > 100) throw new InvalidArgumentException('invalid_limit');
		$db = $this->adapter;
		$name = 'dewawi.geo.'.substr(hash('sha256', (string)$db->fetchOne('SELECT DATABASE()')), 0, 32);
		if ((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', [$name]) !== 1) return ['status' => 'busy', 'external_requests' => 0];
		$counts = []; $requests = 0;
		try {
			$this->options();
			$ids = $db->fetchCol('SELECT a.id FROM address a JOIN contact c ON c.id = a.parentid WHERE a.clientid = ? AND a.geoversion IS NOT NULL AND a.geostatus IN (\'blocked\', \'pending\', \'retry\', \'processing\') AND a.geonext <= ? AND '.self::ACTIVE.' ORDER BY a.geonext, a.id LIMIT '.(int)$limit, [$client, $this->now()]);
			foreach ($ids as $id) {
				$result = $this->process((int)$id, $client);
				$counts[$result['status']] = ($counts[$result['status']] ?? 0) + 1;
				$requests += $result['requests'];
			}
			return ['status' => 'complete', 'counts' => $counts, 'external_requests' => $requests];
		} finally { $db->fetchOne('SELECT RELEASE_LOCK(?)', [$name]); }
	}

	private function process(int $id, int $client): array
	{
		$db = $this->adapter; $p = $this->options(); $now = $this->now();
		$db->beginTransaction();
		try {
			$row = $db->fetchRow('SELECT * FROM address WHERE id = ? AND clientid = ?', [$id, $client]);
			if (!$row) { $db->commit(); return ['status' => 'changed', 'requests' => 0]; }
			$this->lockContact($row);
			$current = $this->selected((int)$row['parentid'], $client, true);
			if (!$current || (int)$current['id'] !== $id || $current['geoversion'] !== $row['geoversion']) { $db->commit(); return ['status' => 'changed', 'requests' => 0]; }
			$row = $current;
			$status = null; $fields = DEEC_Geoapify::fields($row);
			if (DEEC_Geoapify::validPoint($row)) $status = 'available';
			elseif (!$fields || !$db->fetchOne('SELECT code FROM country WHERE clientid = ? AND code = ? AND deleted = 0', [$client, strtoupper($fields['country'])])) $status = 'incomplete';
			elseif (!$this->released($row, $this->config)) $status = 'blocked';
			elseif ((int)$row['geoattempts'] >= 5) $status = 'unavailable';
			if ($status !== null) {
				$db->update('address', ['geostatus' => $status, 'geonext' => $now + 3600], ['id = ?' => $id, 'clientid = ?' => $client]);
				$db->commit(); return ['status' => $status, 'requests' => 0];
			}
			$keyHash = hash('sha256', $p['api_key']);
			$db->query('INSERT IGNORE INTO contact_geocoding_quota (id, keyhash) VALUES (1, ?)', [$keyHash]);
			$quota = $db->fetchRow('SELECT * FROM contact_geocoding_quota WHERE id = 1 FOR UPDATE');
			if (!hash_equals($quota['keyhash'], $keyHash)) throw new RuntimeException('quota_key_changed');
			$day = gmdate('Y-m-d', $now); $used = $quota['day'] === $day ? (int)$quota['credits'] : 0;
			if ((int)$quota['next_at'] > $now || $used >= (int)$p['daily_credits']) {
				$next = max((int)$quota['next_at'], $used >= (int)$p['daily_credits'] ? strtotime($day.' +1 day UTC') : 0);
				$db->update('address', ['geostatus' => 'retry', 'geonext' => $next], ['id = ?' => $id]);
				$db->commit(); return ['status' => 'limited', 'requests' => 0];
			}
			// Reserve a credit and an attempt before HTTP; a crash must never refund either.
			$db->update('contact_geocoding_quota', ['day' => $day, 'credits' => $used + 1, 'next_at' => $now + (int)$p['interval_seconds']], 'id = 1');
			$attempt = (int)$row['geoattempts'] + 1;
			$db->update('address', ['geostatus' => 'processing', 'geoattempts' => $attempt, 'geonext' => $now + 120], ['id = ?' => $id]);
			$db->commit();
		} catch (Throwable $error) { $db->rollBack(); throw $error; }

		try { [$http, $body, $retry] = $this->request($fields, $p['api_key']); }
		catch (Throwable $error) { $http = 0; $body = []; $retry = 0; }
		$check = $http === 200 ? DEEC_Geoapify::validate($body, $fields, 'city') : [];
		if (isset($check['point'])) $status = 'available';
		elseif ($http === 200 && ($check['rejected'] ?? '') !== 'api_error') $status = 'no_match';
		elseif ($attempt >= 5 || ($http >= 400 && $http < 500 && $http !== 429)) $status = 'unavailable';
		else $status = 'retry';
		$next = max($now + min(86400, 60 * (2 ** $attempt)), min($now + 7 * 86400, max(0, (int)$retry)));
		$db->beginTransaction();
		try {
			$this->lockContact($row);
			$current = $this->selected((int)$row['parentid'], $client, true);
			$this->options();
			if (in_array($http, [429, 503, 401, 403], true)) $db->update('contact_geocoding_quota', ['next_at' => new Zend_Db_Expr('GREATEST(next_at, '.(int)max($next, $now + 3600 * (int)in_array($http, [401, 403], true)).')')], 'id = 1');
			if (!$current || (int)$current['id'] !== $id || $current['geoversion'] !== $row['geoversion'] || $current['geocontactcreated'] !== $row['geocontactcreated'] || self::fingerprint($current) !== self::fingerprint($row) || DEEC_Geoapify::validPoint($current)) {
				$db->commit(); return ['status' => 'changed', 'requests' => 1];
			}
			if (!$this->released($current, $this->config)) $status = 'blocked';
			$data = ['geostatus' => $status, 'geonext' => $next];
			if ($status === 'available') $data += $check['point'] + ['geoaccuracy' => $check['accuracy'], 'geoupdated' => gmdate('Y-m-d H:i:s', $this->now())];
			$db->update('address', $data, ['id = ?' => $id, 'clientid = ?' => $client, 'geoversion = ?' => $row['geoversion']]);
			$db->commit();
		} catch (Throwable $error) { $db->rollBack(); throw $error; }
		return ['status' => $status, 'requests' => 1];
	}

	protected function request(array $fields, string $key): array
	{
		$query = ['text' => implode(', ', $fields), 'filter' => 'countrycode:'.$fields['country'], 'format' => 'geojson', 'limit' => 3];
		$curl = curl_init('https://api-eu.geoapify.com/v1/geocode/search?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
		$body = ''; $retry = 0;
		try {
			curl_setopt_array($curl, [CURLOPT_HTTPHEADER => ['x-api-key: '.$key, 'Accept: application/json'], CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_WRITEFUNCTION => static function($handle, string $bytes) use (&$body): int { if (strlen($body) + strlen($bytes) > 131072) return 0; $body .= $bytes; return strlen($bytes); },
				CURLOPT_HEADERFUNCTION => function($handle, string $header) use (&$retry): int { if (preg_match('/^Retry-After:\s*(.+)/i', $header, $m)) $retry = ctype_digit(trim($m[1])) ? $this->now() + min(604800, (int)trim($m[1])) : (int)strtotime(trim($m[1])); return strlen($header); }]);
			if (curl_exec($curl) === false) return [0, [], 0];
			return [(int)curl_getinfo($curl, CURLINFO_HTTP_CODE), (array)json_decode($body, true, 64, JSON_THROW_ON_ERROR), $retry];
		} finally { curl_close($curl); }
	}
}
