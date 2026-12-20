<?php

if(PHP_SAPI !== 'cli' || !isset($argv[1],$argv[2],$argv[3])) exit(1);
$work=realpath($argv[2]);
if(!$work || !str_starts_with($work,'/tmp/dewawi-technical-test-') || $argv[1]!==$work.'/mysql.sock') exit(1);
$root=dirname(__DIR__,3);
error_reporting(E_ALL & ~E_DEPRECATED);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function(string $class) use($root):void {
	if($file=stream_resolve_include_path(str_replace('_','/',$class).'.php')) {require_once $file;return;}
	$parts=explode('_',$class);if(count($parts)<3)return;
	$module=array_shift($parts);$section=strtolower(array_shift($parts)).'s';
	$file=$root.($module==='Application'?'/application/':'/application/modules/'.strtolower($module).'/').$section.'/'.implode('/',$parts).'.php';if(is_file($file))require_once $file;
});
try {
	$db=Zend_Db::factory('Pdo_Mysql',['host'=>'localhost','unix_socket'=>$argv[1],'username'=>'root','password'=>'','dbname'=>'technical_fresh','charset'=>'utf8']);
	Zend_Db_Table::setDefaultAdapter($db);
	Zend_Registry::set('User',$db->fetchRow('SELECT * FROM user WHERE id=10'));
	Zend_Registry::set('Client',$db->fetchRow('SELECT * FROM client WHERE id=100'));
	Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());Zend_Auth::getInstance()->getStorage()->write((object)['id'=>10]);
	$service=new Items_Service_TechnicalDataset();
	if($argv[3]==='import') $result=$service->importJson(file_get_contents($work.'/race.json'));
	elseif($argv[3]==='approve') { $target=json_decode(file_get_contents($work.'/race-approval.json'),true,32,JSON_THROW_ON_ERROR);$service->approve('technicaldataset',$target['id'],$target['hash'],$target['evidence']);$result=['approved'=>true]; }
	elseif($argv[3]==='envelope') {
		define('BASE_PATH', $work.'/article-files');
		Zend_Registry::set('User',$db->fetchRow('SELECT * FROM user WHERE id=50')); Zend_Registry::set('Client',$db->fetchRow('SELECT * FROM client WHERE id=500')); Zend_Auth::getInstance()->getStorage()->write((object)['id'=>50]);
		$target=json_decode(file_get_contents($work.'/envelope-race.json'),false,32,JSON_THROW_ON_ERROR); $result=(new Items_Service_TechnicalFiles())->createEnvelope($target->base,$target->hash);
	}
	elseif($argv[3]==='selection') {
		define('BASE_PATH',$work.'/article-files');
		Zend_Registry::set('User',$db->fetchRow('SELECT * FROM user WHERE id=50')); Zend_Registry::set('Client',$db->fetchRow('SELECT * FROM client WHERE id=500')); Zend_Auth::getInstance()->getStorage()->write((object)['id'=>50]);
		$target=json_decode(file_get_contents($work.'/selection-race.json'),true,32,JSON_THROW_ON_ERROR);
		(new Admin_Service_SelectionConfiguration())->save($target['site'],$target['input'],$target['hash']); $result=['saved'=>true];
	}
	elseif($argv[3]==='attributes') {
		// The regular attribute importer writes the attribute lists of the listed machines; identical rows keep their IDs.
		define('BASE_PATH',$work.'/article-files');
		Zend_Registry::set('User',$db->fetchRow('SELECT * FROM user WHERE id=50')); Zend_Registry::set('Client',$db->fetchRow('SELECT * FROM client WHERE id=500')); Zend_Auth::getInstance()->getStorage()->write((object)['id'=>50]);
		$file=realpath($argv[4]??''); if(!$file || !str_starts_with($file,$work.'/')) throw new InvalidArgumentException('Invalid race input');
		$stream=fopen('php://temp','w+'); fwrite($stream,json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR)['csv']); rewind($stream);
		$started=microtime(true); $result=(new Items_Model_DbTable_Itematr())->setClientId(500)->importCsv($stream,';')+['waited_ms'=>round((microtime(true)-$started)*1000)];
	}
	elseif($argv[3]==='public' || $argv[3]==='update') {
		// Parallel public calculations and concurrent data changes against the same synthetic database.
		define('BASE_PATH',$work.'/article-files');
		$file=realpath($argv[4]??''); if(!$file || !str_starts_with($file,$work.'/')) throw new InvalidArgumentException('Invalid race input');
		$target=json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
		if($argv[3]==='update') {
			if(!in_array($target['table'],['shop','item','technicaldataset'],true)) throw new InvalidArgumentException('Invalid race table');
			$started=microtime(true); $db->update($target['table'],$target['values'],['id = ?'=>(int)$target['id']]); $result=['updated'=>true,'waited_ms'=>round((microtime(true)-$started)*1000)];
		} else {
			Zend_Registry::getInstance()->offsetUnset('User'); Zend_Registry::getInstance()->offsetUnset('Client'); Zend_Auth::getInstance()->clearIdentity();
			Zend_Registry::set('SiteContext',new DEEC_Site_Context(['id'=>$target['site'],'clientid'=>$target['owner']],[],['catalog','inquiry']));
			$_SERVER['REMOTE_ADDR']=$target['ip']; $started=microtime(true);
			$compared=(new Shops_Service_Bergcold())->compare($target['reference'],$target['point']);
			$result=['ms'=>round((microtime(true)-$started)*1000),'candidates'=>array_map(fn($c)=>[$c['machine']['sku'],$c['cooling_capacity_kW']],$compared['candidates'])];
		}
	}
	else throw new InvalidArgumentException('Invalid race mode');
	echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
} catch(Throwable $e) { fwrite(STDERR,$e->getMessage()."\n");exit(1); }
