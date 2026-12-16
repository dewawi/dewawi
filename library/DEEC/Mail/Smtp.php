<?php

// Stored SMTP passwords of users (personal), tenants (config), shops and shared mailboxes with their own sending account. They are stored only encrypted
// (DEEC_Mail_Credentials, purpose 'smtp') and bound to tenant, owner and the endpoint the sending code really uses:
// server, port, transport and account. A password therefore works only for the endpoint it was entered or approved
// for; after a change of any of these it must be entered again instead of following the new settings.
final class DEEC_Mail_Smtp
{
	// source => [table, tenant column, owner column, fixed [port, transport] of the sending code or null when configured]
	public const SOURCES = [
		'user' => ['user', 'clientid', 'id', [465, 'ssl']],
		'client' => ['config', 'clientid', 'id', null],
		'shop' => ['shop', 'clientid', 'id', [465, 'ssl']],
		'mailbox' => ['mailbox', 'clientid', 'id', null],
	];
	public const MISSING = 'MESSAGES_SMTP_PASSWORD_MISSING';
	public const REAUTHORIZE = 'MESSAGES_SMTP_PASSWORD_REAUTHORIZE';
	// Stored password fields; never part of sessions, registries, responses or exports.
	public const SECRETS = ['smtppass', 'smtpcredential', 'smtpbinding'];

	/**
	 * Endpoint the sending code connects to, or null when no server is configured. Users and shops always send over
	 * port 465 with TLS, so their unused port and transport form values do not count. A login never uses a connection
	 * without TLS: an empty transport with login means STARTTLS is required.
	 * @return array{host: string, port: int, secure: string, user: string, auth: bool}|null
	 */
	public static function endpoint(string $source, array $row): ?array
	{
		$fixed = self::source($source)[3];
		$host = trim((string)($row['smtphost'] ?? ''));
		$user = trim((string)($row['smtpuser'] ?? ''));
		if ($fixed) return $host === '' ? null : ['host' => $host, 'port' => $fixed[0], 'secure' => $fixed[1], 'user' => $user, 'auth' => true];
		$port = (int)($row['smtpport'] ?? 0);
		$secure = strtolower(trim((string)($row['smtpsecure'] ?? '')));
		if ($host === '' && $port === 0 && $secure === '' && $user === '' && !self::stored($row)) return null;
		$auth = (bool)($row['smtpauth'] ?? false);
		if ($auth && !in_array($secure, ['ssl', 'tls'], true)) $secure = 'tls';
		return ['host' => $host, 'port' => $port, 'secure' => $secure, 'user' => $user, 'auth' => $auth];
	}

	/** Encrypts $password for the current endpoint of $row, or only for its owner ($authorized false: conversion awaiting approval). */
	public static function seal(Zend_Db_Adapter_Abstract $db, string $source, array $row, string $password, bool $authorized = true): string
	{
		$endpoint = self::endpoint($source, $row);
		if ($authorized && !self::complete($endpoint)) throw new DomainException('MESSAGES_SMTP_ACCOUNT_INCOMPLETE');
		return DEEC_Mail_Credentials::seal($db, 'smtp', self::context($source, $row, $authorized ? $endpoint : null), $password);
	}

	/**
	 * Password for the current endpoint of $row. @throws DomainException MISSING (none stored) or REAUTHORIZE (stored for
	 * another endpoint or owner, not yet converted or approved, or changed); RuntimeException when the key is unusable.
	 */
	public static function password(string $source, array $row): string
	{
		self::schema($row);
		$sealed = (string)($row['smtpcredential'] ?? '');
		if ($sealed === '') throw new DomainException(self::stored($row) ? self::REAUTHORIZE : self::MISSING);
		$endpoint = self::endpoint($source, $row);
		if (!self::complete($endpoint)) throw new DomainException(self::REAUTHORIZE);
		try { return DEEC_Mail_Credentials::open('smtp', self::context($source, $row, $endpoint), $sealed); }
		catch (RuntimeException $exception) {
			if ($exception->getMessage() === 'MAIL_CREDENTIAL_INVALID') throw new DomainException(self::REAUTHORIZE);
			throw $exception;
		}
	}

	/** Password of a credential sealed only for its owner (awaiting approval); for the conversion tool. */
	public static function pending(string $source, array $row): string
	{
		return DEEC_Mail_Credentials::open('smtp', self::context($source, $row, null), (string)($row['smtpcredential'] ?? ''));
	}

	/**
	 * State for the settings forms: as state(), or 'update' for a row read before migration 1.1.9-1.2.0/004 (no credential
	 * column yet): no password can be stored until the database update ran.
	 */
	public static function formState(string $source, array $row): string
	{
		return array_key_exists('smtpcredential', $row) ? self::state($source, $row) : 'update';
	}

	/** none, ready, reauthorize or unavailable (key missing or unusable); never returns the password. */
	public static function state(string $source, array $row): string
	{
		try { self::password($source, $row); return 'ready'; }
		catch (DomainException $exception) { return $exception->getMessage() === self::MISSING ? 'none' : 'reauthorize'; }
		catch (RuntimeException $exception) { return 'unavailable'; }
	}

	/**
	 * Settings for DEEC_Email::sendMessage(), or null when no server is configured. The password is only included for
	 * the endpoint it is bound to. @throws DomainException MISSING/REAUTHORIZE, InvalidArgumentException when incomplete
	 */
	public static function config(string $source, array $row): ?array
	{
		$endpoint = self::endpoint($source, $row);
		if (!$endpoint) return null;
		if ($endpoint['port'] <= 0) throw new InvalidArgumentException('SMTP configuration is incomplete');
		$smtp = ['host' => $endpoint['host'], 'auth' => $endpoint['auth'], 'username' => $endpoint['user'], 'password' => '', 'secure' => $endpoint['secure'], 'port' => $endpoint['port']];
		if ($endpoint['auth']) {
			if ($endpoint['user'] === '') throw new InvalidArgumentException('SMTP authentication configuration is incomplete');
			$smtp['password'] = self::password($source, $row);
		}
		return $smtp;
	}

	/**
	 * Shows the state of the stored password in the password field of a form; the field itself always stays empty.
	 * Removal is only offered when a password is stored. Prefixes: USERS_ (profile) or ADMIN_ (tenant settings).
	 */
	public static function prepareForm(DEEC_Form $form, string $state, string $prefix = 'USERS_'): void
	{
		$form->setValue('smtppass', '');
		$form->setValue('smtppassremove', 0);
		$form->setElementData('smtppass', ['description' => $prefix . 'SMTP_PASSWORD_' . strtoupper($state)]);
		if (in_array($state, ['none', 'update'], true)) $form->setElementData('smtppassremove', ['type' => 'hidden']);
	}

	/**
	 * Autosave updates after SMTP settings were saved: the password field empties and its description shows the state
	 * of the stored password for the saved server and account (for example re-entry after a server change).
	 */
	public static function saveFields(string $state, string $prefix, callable $translate): array
	{
		return ['smtppass' => ['value' => '', 'description' => $translate($prefix . 'SMTP_PASSWORD_' . strtoupper($state))], 'smtppassremove' => ['value' => 0]];
	}

	/**
	 * Turns posted password fields into stored values: a new password is encrypted for the endpoint of the saved
	 * settings, 'smtppassremove' removes the stored one, an empty field keeps it. Plaintext is never stored. $row is the
	 * stored row, or the row of a settings model without secrets but with its formState() as 'smtpstate'; before
	 * migration 004 a new password or its removal is refused with MESSAGES_SMTP_UPDATE_PENDING, other settings still save.
	 */
	public static function values(Zend_Db_Adapter_Abstract $db, string $source, array $row, array $values): array
	{
		$password = $values['smtppass'] ?? null;
		$remove = !empty($values['smtppassremove']);
		unset($values['smtppass'], $values['smtppassremove']);
		if (($remove || (is_string($password) && $password !== '')) && !array_key_exists('smtpcredential', $row) && ($row['smtpstate'] ?? 'update') === 'update')
			throw new DomainException('MESSAGES_SMTP_UPDATE_PENDING');
		// Shops never had the unencrypted binding of migration 003.
		$clear = ['smtppass' => null] + ($source === 'shop' ? [] : ['smtpbinding' => null]);
		if ($remove) return $values + ['smtpcredential' => null] + $clear;
		if (!is_string($password) || $password === '') return $values;
		if (strlen($password) > DEEC_Mail_Credentials::MAX_PASSWORD) throw new DomainException('MESSAGES_SMTP_PASSWORD_TOO_LONG');
		try { $sealed = self::seal($db, $source, array_merge($row, $values), $password); }
		catch (RuntimeException $exception) { throw new DomainException('MESSAGES_SMTP_PASSWORD_UNAVAILABLE'); }
		return $values + ['smtpcredential' => $sealed] + $clear;
	}

	// A credential that needs conversion or exists encrypted.
	public static function stored(array $row): bool
	{
		return (string)($row['smtpcredential'] ?? '') !== '' || (string)($row['smtppass'] ?? '') !== '';
	}

	/**
	 * Rows read before migration 1.1.9-1.2.0/004 (new code on the previous schema until the update runs) have no
	 * credential column: their plaintext password is never used and nothing is stored until the update completed.
	 */
	private static function schema(array $row): void
	{
		if (!array_key_exists('smtpcredential', $row) && (string)($row['smtppass'] ?? '') !== '') throw new RuntimeException('SMTP_UPDATE_PENDING');
	}

	private static function complete(?array $endpoint): bool
	{
		return $endpoint !== null && $endpoint['auth'] && $endpoint['host'] !== '' && $endpoint['port'] > 0 && $endpoint['user'] !== '';
	}

	// Tenant, owner and (when authorized) the exact endpoint; the account name is compared exactly, the host canonically.
	private static function context(string $source, array $row, ?array $endpoint): array
	{
		[, $tenant, $owner] = self::source($source);
		if ((int)($row[$tenant] ?? 0) < 1 || (int)($row[$owner] ?? 0) < 1) throw new InvalidArgumentException('Invalid SMTP credential owner');
		$host = $endpoint ? (DEEC_Mail_NetworkPolicy::host($endpoint['host']) ?? strtolower($endpoint['host'])) : null;
		return [$source, (int)$row[$tenant], (int)$row[$owner], $endpoint ? [$host, $endpoint['port'], $endpoint['secure'], $endpoint['user'], 'password'] : null];
	}

	private static function source(string $source): array
	{
		if (!isset(self::SOURCES[$source])) throw new InvalidArgumentException('Invalid SMTP credential source');
		return self::SOURCES[$source];
	}
}
