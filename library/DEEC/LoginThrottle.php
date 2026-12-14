<?php

/**
 * Limits failed logins per account and address, independently of sessions. An attempt is counted before its
 * password is checked, under an exclusive lock, so that parallel requests cannot exceed a limit; a successful
 * login takes its attempt back. Waiting times double with further failures, never exceed MAX_DELAY and the
 * counters expire WINDOW seconds after the last failure. An address from which an account logged in
 * successfully keeps only the limit of that account from that address, so failures of others elsewhere or on the
 * same company network cannot lock its users out at their usual workplace. Identities are stored as keyed hashes.
 */
class DEEC_LoginThrottle
{
	// Failures before waiting starts: one account from one address, one account overall, one address overall.
	public const LIMITS = ['pair' => 5, 'account' => 20, 'address' => 50];
	public const BASE_DELAY = 30;
	public const MAX_DELAY = 900;
	public const WINDOW = 3600;
	public const TRUSTED = 2592000;

	private string $directory;
	private int $maxEntries;

	public function __construct(?string $directory = null, int $maxEntries = 10000)
	{
		$this->directory = $directory ?? BASE_PATH . '/cache/login-rate';
		$this->maxEntries = max(100, $maxEntries);
	}

	/**
	 * Counts an attempt for the account (a user id or the entered login) from the address. Returns the seconds to
	 * wait instead when a limit applies; such an attempt is not counted. 'notice' marks the first refusal after a
	 * counted failure, so a restriction is logged once and not for every further request.
	 * @throws RuntimeException when the storage cannot be used; no password may be checked then.
	 */
	public function attempt(string $account, string $address, ?int $now = null): array
	{
		return $this->update($account, $address, $now ?? time(), static function (array &$entries, array $keys, int $now): array {
			$trusted = ($entries[$keys['trusted']]['last'] ?? 0) > $now - self::TRUSTED;
			$wait = 0;
			$notice = false;
			foreach (self::LIMITS as $scope => $limit) {
				if ($scope !== 'pair' && $trusted) continue;
				$delay = self::delay($entries[$keys[$scope]] ?? null, $limit, $now);
				if ($delay > 0 && empty($entries[$keys[$scope]]['refused'])) {
					$entries[$keys[$scope]]['refused'] = true;
					$notice = true;
				}
				$wait = max($wait, $delay);
			}
			if ($wait === 0) {
				foreach (array_keys(self::LIMITS) as $scope) {
					$entries[$keys[$scope]] = ['count' => (int)($entries[$keys[$scope]]['count'] ?? 0) + 1, 'last' => $now];
				}
			}
			return ['wait' => $wait, 'notice' => $notice];
		});
	}

	/** Takes back the attempt of a successful login and trusts the address for the account. */
	public function success(string $account, string $address, ?int $now = null): void
	{
		$this->update($account, $address, $now ?? time(), static function (array &$entries, array $keys, int $now): array {
			unset($entries[$keys['pair']]);
			foreach (['account', 'address'] as $scope) {
				$count = (int)($entries[$keys[$scope]]['count'] ?? 0) - 1;
				if ($count > 0) $entries[$keys[$scope]]['count'] = $count;
				else unset($entries[$keys[$scope]]);
			}
			$entries[$keys['trusted']] = ['last' => $now];
			return [];
		});
	}

	// IPv4 addresses count individually; an IPv6 host usually controls its whole /64 network.
	public static function network(string $address): string
	{
		$binary = filter_var($address, FILTER_VALIDATE_IP) ? inet_pton($address) : false;
		if ($binary === false) return 'unknown';
		if (strlen($binary) === 16 && str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff")) $binary = substr($binary, 12);
		return strlen($binary) === 4 ? inet_ntop($binary) : inet_ntop(substr($binary, 0, 8) . str_repeat("\0", 8)) . '/64';
	}

	private static function delay(?array $entry, int $limit, int $now): int
	{
		$count = (int)($entry['count'] ?? 0);
		if ($count < $limit) return 0;
		$delay = min(self::MAX_DELAY, self::BASE_DELAY * 2 ** min(10, $count - $limit));
		return max(0, (int)($entry['last'] ?? 0) + $delay - $now);
	}

	private function update(string $account, string $address, int $now, callable $change): array
	{
		// The caller logs the reason of a failure; PHP warnings would only repeat it.
		if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
			throw new RuntimeException('Could not create login rate directory');
		}
		$handle = @fopen($this->directory . '/state.json', 'c+');
		if (!$handle) throw new RuntimeException('Could not open login rate storage');

		try {
			if (!flock($handle, LOCK_EX)) throw new RuntimeException('Could not lock login rate storage');
			$contents = stream_get_contents($handle);
			$state = $contents !== false && $contents !== '' ? json_decode($contents, true) : [];
			$key = is_string($state['key'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $state['key']) ? $state['key'] : '';
			$secret = $key !== '' ? hex2bin($key) : false;
			if (!is_string($secret) || strlen($secret) !== 32) $secret = random_bytes(32);
			$entries = [];
			foreach (is_array($state['entries'] ?? null) ? $state['entries'] : [] as $hash => $entry) {
				$last = is_array($entry) && is_int($entry['last'] ?? null) ? $entry['last'] : 0;
				if ($last > $now - (isset($entry['count']) ? self::WINDOW : self::TRUSTED)) $entries[$hash] = $entry;
			}

			$account = mb_substr(mb_strtolower(trim($account), 'UTF-8'), 0, 255, 'UTF-8');
			$network = self::network($address);
			$hash = static fn(string $value): string => hash_hmac('sha256', $value, $secret);
			$keys = [
				'pair' => $hash("pair\n" . $account . "\n" . $network),
				'account' => $hash("account\n" . $account),
				'address' => $hash("address\n" . $network),
				'trusted' => $hash("trusted\n" . $account . "\n" . $network),
			];
			$result = $change($entries, $keys, $now);

			// The entries with the fewest failures give way first, the oldest of them first. Many attempts with new
			// names or addresses therefore displace each other, not the counters that already restrict an account or
			// address; trusted addresses rank just below the first restriction, so logins cannot displace those either.
			if (count($entries) > $this->maxEntries) {
				$weight = static fn(array $entry): int => isset($entry['count']) ? 2 * (int)$entry['count'] : 2 * self::LIMITS['pair'] - 1;
				uasort($entries, static fn($left, $right) => [$weight($left), $left['last']] <=> [$weight($right), $right['last']]);
				$entries = array_slice($entries, count($entries) - $this->maxEntries, null, true);
			}

			$encoded = json_encode(['version' => 1, 'key' => bin2hex($secret), 'entries' => $entries], JSON_UNESCAPED_SLASHES);
			if ($encoded === false || !rewind($handle) || !ftruncate($handle, 0)
				|| fwrite($handle, $encoded) !== strlen($encoded) || !fflush($handle)) {
				throw new RuntimeException('Could not write login rate storage');
			}
			flock($handle, LOCK_UN);

			return $result;
		} finally {
			fclose($handle);
		}
	}
}
