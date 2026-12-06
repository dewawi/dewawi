<?php
require __DIR__.'/bootstrap.php';
if (getenv('DEWAWI_TAG_WORKER_TENANT')) tagActor((int)getenv('DEWAWI_TAG_WORKER_TENANT'));
[$script,$mode,$parentId,$value,$hold] = $argv + [4=>''];
$parentId = (int)$parentId;
$module = str_starts_with($mode,'item-') ? 'items' : 'contacts';
$mode = preg_replace('/^item-/', '', $mode);
$tag = new Application_Model_DbTable_Tag();
$entity = new Application_Model_DbTable_Tagentity();
trait TagWorkerHold {
	protected function beforeDeleteTransaction(): void {
		parent::beforeDeleteTransaction();
		$hold=$GLOBALS['argv'][4]??'';
		if($hold==='') return;
		file_put_contents($GLOBALS['work'].'/ready-'.$hold,'{}');
		for($i=0;$i<500;$i++) { if(is_file($GLOBALS['work'].'/release-'.$hold)) return; usleep(10000); }
		throw new RuntimeException('Delete lock timeout');
	}
}
class TagWorkerContact extends Contacts_ContactController {
	use TagWorkerHold;
	public function init() { $this->_user=Zend_Registry::get('User'); $this->_flashMessenger=$this->_helper->FlashMessenger; }
	public function importExisting(int $id,int $tagId) {
		return $this->executeContactImport(['errors'=>[], 'counts'=>['error'=>0], 'items'=>[['status'=>'update','existingId'=>$id,'contactid'=>'','contactData'=>['name1'=>'Imported synthetic'], 'addressData'=>[], 'phones'=>[],'emails'=>[],'internets'=>[]]]],$tagId,(int)Zend_Registry::get('Client')['modules']['contacts']);
	}
}
class TagWorkerItem extends Items_ItemController {
	use TagWorkerHold;
	public function init() { $this->_user=Zend_Registry::get('User'); $this->_flashMessenger=$this->_helper->FlashMessenger; }
}
try {
	$operation = function() use ($tag,$entity,$mode,$module,$parentId,$value,$hold,$work) {
		if ($mode==='create') $result=$entity->assignTag($parentId,$module,0,$value);
		elseif ($mode==='assign') $result=$entity->assignTag($parentId,$module,(int)$value);
		elseif ($mode==='bulk') {
			$_SERVER['REQUEST_METHOD']='POST';
			$request=tagRequest('contacts','contact','tags');
			$request->setPost(['ids'=>[$parentId],'tagid'=>$value,'operation'=>'add']);
			$controller=new TagWorkerContact($request,Zend_Controller_Front::getInstance()->getResponse());
			$controller->tagsAction();
			$result=json_decode(Zend_Controller_Front::getInstance()->getResponse()->getBody(),true);
			if (!($result['ok']??false)) throw new RuntimeException('Bulk failed: '.json_encode($result));
		} elseif ($mode==='import') {
			$request=tagRequest('contacts','contact','import');
			$result=(new TagWorkerContact($request,new Zend_Controller_Response_Http()))->importExisting($parentId,(int)$value);
		} elseif ($mode==='remove') $result=$entity->assignToParents($module,[$parentId],(int)$value,true);
		elseif ($mode==='delete') {
			$_SERVER['REQUEST_METHOD']='POST';
			$request=tagRequest($module,$module==='contacts'?'contact':'item','delete');
			$request->setParam('_delete_json',true)->setPost(['ids'=>[$parentId]]);
			$class=$module==='contacts'?TagWorkerContact::class:TagWorkerItem::class;
			(new $class($request,Zend_Controller_Front::getInstance()->getResponse()))->deleteAction();
			$result=json_decode(Zend_Controller_Front::getInstance()->getResponse()->getBody(),true);
			if (!($result['ok']??false)) throw new RuntimeException('Delete failed: '.json_encode($result));
		} else throw new RuntimeException('Unknown worker mode');
		if ($hold!=='' && $mode!=='delete') {
			file_put_contents($work.'/ready-'.$hold,json_encode($result));
			for($i=0;$i<500;$i++) { if(is_file($work.'/release-'.$hold)) return $result; usleep(10000); }
			throw new RuntimeException('Test lock timeout');
		}
		return $result;
	};
	$result=in_array($mode,['create','assign','remove'],true)?$tag->transaction($module,$operation):$operation();
	echo json_encode(['ok'=>true,'result'=>$result])."\n";
} catch (DomainException $error) { echo json_encode(['ok'=>false,'message'=>$error->getMessage()])."\n"; }
