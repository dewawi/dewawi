<?php

// Explicit legacy takeover tool. No application credentials or writes are selected by default.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
require_once $root.'/library/DEEC/UpdateMaintenance.php';
error_reporting(E_ALL & ~E_DEPRECATED);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if($path = stream_resolve_include_path(str_replace('_','/',$class).'.php')) { require_once $path; return; }
	$parts = explode('_',$class); if(count($parts) < 3) return;
	$module = array_shift($parts); $section = strtolower(array_shift($parts)).'s';
	$path = $root.($module === 'Application' ? '/application/' : '/application/modules/'.strtolower($module).'/').$section.'/'.implode('/',$parts).'.php';
	if(is_file($path)) require_once $path;
});
try {
	$args = [];
	foreach(array_slice($argv,1) as $argument) {
		if($argument === '--help' && $argc === 2) {
			echo "Controlled legacy selection import (dry run unless --write=yes).\nRequired: --socket=/private/mysql.sock --database=name --db-user=name --user=ID --client=ID --site=ID --form=ID\nLegacy source only: existing DEWAWI_BERGCOLD_PUBLICATION_DIR and DEWAWI_BERGCOLD_CATALOG_DIR.\nApply after separate authorization: --write=yes --manifest-sha256=HASH --catalog-sha256=HASH (or none for an empty disabled file).\nPassword: DEWAWI_TECHNICAL_DB_PASSWORD. See docs/product-selection.md.\n"; exit;
		}
		if(!preg_match('/^--(socket|database|db-user|user|client|site|form|write|manifest-sha256|catalog-sha256)=(.+)$/D',$argument,$match) || isset($args[$match[1]])) throw new InvalidArgumentException('Invalid explicit import argument');
		$args[$match[1]] = $match[2];
	}
	DEEC_UpdateMaintenance::protectInstallation($root);
	foreach(['socket','database','db-user','user','client','site','form'] as $name) if(empty($args[$name])) throw new InvalidArgumentException('Missing explicit private context; see --help');
	foreach(['user','client','site','form'] as $name) if(!preg_match('/^[1-9][0-9]{0,9}$/D',$args[$name]) || (float)$args[$name] > 2147483647) throw new InvalidArgumentException('Invalid private identity');
	if(!str_starts_with($args['socket'],'/') || !preg_match('/^[A-Za-z0-9_]+$/D',$args['database'])) throw new InvalidArgumentException('Invalid private database');
	if(isset($args['write']) && $args['write'] !== 'yes') throw new InvalidArgumentException('Use --write=yes only for separately authorized takeover');
	$expected = [];
	if(isset($args['write'])) {
		foreach(['manifest-sha256','catalog-sha256'] as $name) if(!preg_match('/^[a-f0-9]{64}$/D',$args[$name] ?? '') && !($name === 'catalog-sha256' && ($args[$name] ?? '') === 'none')) throw new InvalidArgumentException('Apply requires exact reviewed source hashes');
		$expected = ['manifest_sha256' => $args['manifest-sha256'],'catalog_file_sha256' => $args['catalog-sha256'] === 'none' ? null : $args['catalog-sha256']];
	} elseif(isset($args['manifest-sha256']) || isset($args['catalog-sha256'])) throw new InvalidArgumentException('Review hashes are apply-only');
	define('BASE_PATH',$root);
	$db = Zend_Db::factory('Pdo_Mysql',['host' => 'localhost','unix_socket' => $args['socket'],'username' => $args['db-user'],'password' => getenv('DEWAWI_TECHNICAL_DB_PASSWORD') ?: '','dbname' => $args['database'],'charset' => 'utf8mb4']);
	Zend_Db_Table::setDefaultAdapter($db);
	$user = $db->fetchRow('SELECT * FROM user WHERE id = ? AND activated = 1 AND deleted = 0',[(int)$args['user']]);
	$client = $db->fetchRow('SELECT * FROM client WHERE id = ? AND deleted = 0',[(int)$args['client']]);
	if(!$user || !$client) throw new DomainException('Private actor or owner unavailable');
	Zend_Registry::set('User',$user); Zend_Registry::set('Client',$client);
	Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent()); Zend_Auth::getInstance()->getStorage()->write((object)['id' => (int)$user['id']]);
	$result = (new Admin_Service_SelectionImport())->run((int)$args['site'],(int)$args['form'],isset($args['write']),$expected);
	echo json_encode($result,JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
} catch(Throwable $e) { fwrite(STDERR,$e->getMessage()."\n"); exit(1); }
