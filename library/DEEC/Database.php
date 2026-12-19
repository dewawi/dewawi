<?php

/**
 * The connection for content of every module (documents, mail): utf8mb4, also where the configured connection still
 * uses utf8, then as one second connection per request. A change and its locks run on this one connection.
 */
final class DEEC_Database
{
	private static ?Zend_Db_Adapter_Abstract $source = null;
	private static ?Zend_Db_Adapter_Abstract $adapter = null;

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
}
