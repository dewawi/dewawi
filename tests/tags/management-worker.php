<?php
require __DIR__ . '/bootstrap.php';
if (getenv('DEWAWI_TAG_WORKER_TENANT')) tagActor((int)getenv('DEWAWI_TAG_WORKER_TENANT'));
$user=Zend_Registry::get('User'); $user['admin']=1; Zend_Registry::set('User',$user);
$spec=json_decode($argv[1],true,512,JSON_THROW_ON_ERROR);
$hold=$argv[2]??'';
$tags=new Application_Model_DbTable_Tag();
try {
	$operation=function() use($tags,$spec,$hold,$work) {
		$preview=$spec['preview']??$tags->managementPreview('contacts',$spec['operation'],$spec['ids']??[],$spec['title']??'',$spec['targetid']??0,false,$spec['kinds']??[]);
		if ($spec['preview_only']??false) return $preview;
		$result=$tags->executeManagement('contacts',$preview);
		if ($hold!=='') {
			file_put_contents($work.'/ready-'.$hold,json_encode($result));
			for($i=0;$i<500;$i++) { if(is_file($work.'/release-'.$hold)) return $result; usleep(10000); }
			throw new RuntimeException('Management lock test timeout');
		}
		return $result;
	};
	$result=$hold!=='' ? $tags->transaction('contacts',$operation) : $operation();
	echo json_encode(['ok'=>true,'result'=>$result])."\n";
} catch(DomainException $error) { echo json_encode(['ok'=>false,'message'=>$error->getMessage()])."\n"; }
