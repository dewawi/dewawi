<?php

// Decides which mail servers DEWAWI may contact and which may receive a stored sending password.
// Installation settings come from the private file configs/mail.ini; the user interface cannot widen them.
// Applies to IMAP and to every SMTP connection that transmits a password; SMTP relays without login are not restricted.
final class DEEC_Mail_NetworkPolicy
{
	public const PORTS = [993, 143];
	public const SMTP_PORTS = [465, 587, 25];
	public const FILE = '/configs/mail.ini';

	/** @var callable|null host => list of IP addresses (tests only) */
	public static $resolver = null;
	/** @var callable|null SRV name => list of ['target' => host, 'port' => int] (tests only) */
	public static $srvResolver = null;
	private static ?array $settings = null;

	private const BLOCKED = [
		'0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
		'192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
		'::/128', '::1/128', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/32', '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'ff00::/8',
	];

	public static function settings(): array
	{
		if (self::$settings !== null) return self::$settings;
		$path = BASE_PATH . self::FILE;
		$ini = is_file($path) && !is_link($path) ? @parse_ini_file($path, true, INI_SCANNER_RAW) : [];
		$ini = is_array($ini) ? $ini : [];
		$allow = array_values(array_filter((array)($ini['network']['allow'] ?? []), static fn($cidr) => self::validCidr((string)$cidr)));
		$extra = static fn(string $name) => array_map('intval', array_filter((array)($ini['network'][$name] ?? []), static fn($port) => ctype_digit((string)$port) && (int)$port > 0 && (int)$port < 65536));
		$ports = array_values(array_unique(array_merge(self::PORTS, $extra('ports'))));
		$smtpPorts = array_values(array_unique(array_merge(self::SMTP_PORTS, $extra('smtpports'))));
		$cafile = (string)($ini['tls']['cafile'] ?? '');
		$map = [];
		foreach ((array)($ini['trust']['map'] ?? []) as $entry) {
			if (!preg_match('/^\s*([^=\s]+)\s*=\s*([^:\s]+):([0-9]{1,5}):(tls|starttls)\s*$/D', (string)$entry, $parts)) continue;
			$smtp = self::host($parts[1]);
			$imap = self::host($parts[2]);
			if ($smtp && $imap) $map[$smtp][] = [$imap, (int)$parts[3], $parts[4]];
		}
		return self::$settings = ['allow' => $allow, 'ports' => $ports, 'smtpports' => $smtpPorts, 'cafile' => $cafile !== '' && is_file($cafile) ? $cafile : null, 'map' => $map];
	}

	public static function reset(): void { self::$settings = null; }

	// Lowercase ASCII host name or IP literal; null when invalid.
	public static function host(string $host): ?string
	{
		$host = rtrim(strtolower(trim($host)), '.');
		if ($host === '' || strlen($host) > 253) return null;
		if (filter_var($host, FILTER_VALIDATE_IP)) return $host;
		if (preg_match('/[^\x20-\x7e]/', $host)) {
			$ascii = function_exists('idn_to_ascii') ? idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : false;
			if (!is_string($ascii)) return null;
			$host = strtolower($ascii);
		}
		foreach (explode('.', $host) as $label) if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label)) return null;
		return str_contains($host, '.') || $host === 'localhost' ? $host : null;
	}

	/** @return array{host: string, ip: string, port: int} the checked address to connect to (prevents DNS rebinding) */
	public static function target(string $host, int $port, string $protocol = 'imap'): array
	{
		$host = self::host($host);
		if (!$host || !in_array($port, self::settings()[$protocol === 'smtp' ? 'smtpports' : 'ports'], true)) throw new DEEC_Mail_ImapException('policy');
		$addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
		if (!$addresses) throw new DEEC_Mail_ImapException('unreachable');
		// One forbidden address rejects the whole name: no address may be chosen that the policy did not allow.
		foreach ($addresses as $ip) if (!self::allowed($ip)) throw new DEEC_Mail_ImapException('policy');
		return ['host' => $host, 'ip' => $addresses[0], 'port' => $port];
	}

	public static function allowed(string $ip): bool
	{
		if (!filter_var($ip, FILTER_VALIDATE_IP)) return false;
		foreach (self::settings()['allow'] as $cidr) if (self::inCidr($ip, $cidr)) return true;
		// IPv4-mapped IPv6 addresses are judged as their IPv4 address.
		if (preg_match('/^::ffff:([0-9.]+)$/iD', $ip, $mapped)) return self::allowed($mapped[1]);
		foreach (self::BLOCKED as $cidr) if (self::inCidr($ip, $cidr)) return false;
		return true;
	}

	/** @return list<string> */
	public static function resolve(string $host): array
	{
		if (self::$resolver) return array_values(array_filter((array)(self::$resolver)($host), static fn($ip) => (bool)filter_var($ip, FILTER_VALIDATE_IP)));
		$addresses = gethostbynamel($host) ?: [];
		foreach ((array)@dns_get_record($host, DNS_AAAA) as $record) if (!empty($record['ipv6'])) $addresses[] = $record['ipv6'];
		return array_values(array_unique($addresses));
	}

	/** RFC 6186 service records for a mail domain, best first. @return list<array{host: string, port: int, security: string}> */
	public static function services(string $domain): array
	{
		$domain = self::host($domain);
		if (!$domain) return [];
		$found = [];
		foreach (['_imaps._tcp.' => 'tls', '_imap._tcp.' => 'starttls'] as $prefix => $security) {
			$records = self::$srvResolver ? (array)(self::$srvResolver)($prefix . $domain) : (array)@dns_get_record($prefix . $domain, DNS_SRV);
			foreach ($records as $record) {
				$host = self::host((string)($record['target'] ?? ''));
				$port = (int)($record['port'] ?? 0);
				if ($host && $port > 0) $found[] = ['host' => $host, 'port' => $port, 'security' => $security, 'priority' => (int)($record['pri'] ?? 0)];
			}
		}
		usort($found, static fn($a, $b) => $a['priority'] <=> $b['priority']);
		return array_map(static fn($entry) => array_diff_key($entry, ['priority' => 0]), $found);
	}

	// A stored sending password may only go to the very same host or to an operator-defined mapping. Host names alone
	// prove nothing: callers only pass a password that is bound to $smtpHost (Mail_Service_Account::smtp()).
	public static function trusted(string $smtpHost, string $imapHost, int $port, string $security): bool
	{
		$smtp = self::host($smtpHost);
		$imap = self::host($imapHost);
		if (!$smtp || !$imap || !in_array($security, ['tls', 'starttls'], true)) return false;
		if ($smtp === $imap) return true;
		foreach (self::settings()['map'][$smtp] ?? [] as [$host, $mappedPort, $mappedSecurity]) if ($host === $imap && $mappedPort === $port && $mappedSecurity === $security) return true;
		return false;
	}

	private static function validCidr(string $cidr): bool
	{
		[$ip, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
		$max = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 32 : 0);
		return $max > 0 && ctype_digit((string)$bits) && (int)$bits <= $max;
	}

	private static function inCidr(string $ip, string $cidr): bool
	{
		[$network, $bits] = explode('/', $cidr, 2);
		$address = inet_pton($ip);
		$subnet = inet_pton($network);
		if ($address === false || $subnet === false || strlen($address) !== strlen($subnet)) return false;
		$bits = (int)$bits;
		$bytes = intdiv($bits, 8);
		if (substr($address, 0, $bytes) !== substr($subnet, 0, $bytes)) return false;
		if ($bits % 8 === 0) return true;
		$mask = (0xff << (8 - $bits % 8)) & 0xff;
		return (ord($address[$bytes]) & $mask) === (ord($subnet[$bytes]) & $mask);
	}
}
