<?php

class Mail_Model_Database
{
	private static ?Zend_Db_Adapter_Abstract $source = null;
	private static ?Zend_Db_Adapter_Abstract $adapter = null;

	// Message content needs utf8mb4 even where the application connection still uses utf8.
	public static function adapter(): Zend_Db_Adapter_Abstract
	{
		$default = Zend_Db_Table::getDefaultAdapter();
		$config = $default->getConfig();
		if (strtolower((string)($config['charset'] ?? '')) === 'utf8mb4') return $default;
		if (self::$source !== $default) {
			$class = get_class($default);
			self::$adapter = new $class(array_replace($config, ['charset' => 'utf8mb4']));
			self::$source = $default;
		}
		return self::$adapter;
	}

	// Private, content-addressed original source below files/mail; never reachable through public routes.
	public static function rawPath(int $clientId, int $mailboxId, string $sha256): string
	{
		if ($mailboxId < 1 || !preg_match('/^[a-f0-9]{64}$/D', $sha256)) throw new InvalidArgumentException('Invalid mail storage context');
		return 'files/mail/' . (new DEEC_Directory())->getShortUrl($clientId) . '/' . $mailboxId . '/' . substr($sha256, 0, 2) . '/' . $sha256 . '.eml';
	}
}
