<?php
require __DIR__ . '/bootstrap.php';

function managementActor(int $tenant = 1, bool $admin = true): void {
	tagActor($tenant);
	$user = Zend_Registry::get('User'); $user['admin'] = $admin ? 1 : 0; Zend_Registry::set('User', $user);
}
function managementTag(string $module, string $name): int { return (new Application_Model_DbTable_Tag())->createConfirmed($name, $module); }
function managementRef(string $module, int $tag, int $parent, array $extra = []): int {
	global $db;
	$db->insert('tagentity', $extra + ['clientid'=>1, 'module'=>$module, 'controller'=>Application_Model_DbTable_Tag::internalController($module), 'tagid'=>$tag, 'entityid'=>$parent]);
	return (int)$db->lastInsertId();
}
function managementState(): string {
	global $db;
	return hash('sha256', serialize([$db->fetchAll('SELECT * FROM tag ORDER BY id'), $db->fetchAll('SELECT * FROM tagentity ORDER BY id')]));
}
managementActor();
$tags = new Application_Model_DbTable_Tag();
$suppressionTables=$db->fetchCol("SHOW TABLES LIKE 'email_suppression%'");
$suppressionBefore=array_map(fn($table)=>$db->fetchAll('SELECT * FROM '.$db->quoteIdentifier($table)),$suppressionTables);
$shopBefore=$db->fetchAll("SELECT * FROM tag WHERE module='shops' ORDER BY id");
foreach (['contacts','items'] as $module) {
	tagRequest($module);
	$parent = Application_Model_DbTable_Tag::internalController($module);
	foreach (range(10001,10006) as $id) tagInsert($parent, ['id'=>$id,'clientid'=>1] + ($module==='contacts' ? ['catid'=>0,'name1'=>'Management fixture'] : ['title'=>'Management fixture','sku'=>'MG-'.$id]));
	$db->update($parent,['deleted'=>1],['id = ?'=>10004]);
	managementActor(2);
	tagCheck(!Application_Model_DbTable_Tag::canManage($module),'Child admin inherited parent catalog management');
	managementActor(1,false);
	tagCheck(!Application_Model_DbTable_Tag::canManage($module),'Staff can manage catalog');
	tagReject(fn()=>$tags->managementList($module),'MESSAGES_ACCESS_DENIED');
	managementActor();
	tagCheck(Application_Model_DbTable_Tag::canManage($module),'Owner admin cannot manage own catalog');
	$before=managementState();
	$db->insert('tag',['title'=>'Noncanonical context fixture','module'=>strtoupper($module),'controller'=>$parent,'clientid'=>1]);
	$wrongContext=(int)$db->lastInsertId();
	tagCheck(!isset(array_column($tags->managementList($module),null,'id')[$wrongContext]),'List reinterpreted a noncanonical catalog context');
	tagReject(fn()=>$tags->managementPreview($module,'delete',[$wrongContext]),'MESSAGES_TAG_INVALID');
	$canonical=$tags->executeManagement($module,$tags->managementPreview($module,'create',[],'Noncanonical context fixture'))['tagid'];
	tagCheck($canonical!==$wrongContext && $tags->selectInternal($canonical,$module)['module']===$module,'Create reused a definition from a noncanonical context');
	$before=managementState();
	$preview=$tags->managementPreview($module,'create',[],"\u{00A0}Central Café ");
	tagCheck(managementState()===$before && !$db->getConnection()->inTransaction(),'Preview wrote data or held transaction');
	$result=$tags->executeManagement($module,$preview); $central=$result['tagid'];
	tagCheck($result['ok'] && $tags->selectInternal($central,$module)['title']==='Central Café','Central standalone create failed');
	tagCheck(!$db->fetchOne('SELECT COUNT(*) FROM tagentity WHERE tagid=?',[$central]),'Standalone create assigned a parent');
	$reuse=$tags->executeManagement($module,$tags->managementPreview($module,'create',[],'CENTRAL CAFÉ'));
	tagCheck($reuse['tagid']===$central,'Central create did not reuse unique name');
	$a=managementTag($module,'Merge source A'); $b=managementTag($module,'Merge source B'); $target=managementTag($module,'Merge target');
	managementRef($module,$a,10001); managementRef($module,$a,10002); managementRef($module,$a,10002);
	managementRef($module,$b,10002); managementRef($module,$b,10003); managementRef($module,$b,999999); managementRef($module,$b,10004);
	managementRef($module,$target,10001); managementRef($module,$target,10001); managementRef($module,$target,10005);
	$invalidTarget=managementRef($module,$target,999998); $oldInvalidTarget=$db->fetchRow('SELECT * FROM tagentity WHERE id=?',[$invalidTarget]);
	$history=managementRef($module,$target,10003,['deleted'=>1]); $oldHistory=$db->fetchRow('SELECT * FROM tagentity WHERE id=?',[$history]);
	$all=array_column($tags->managementList($module),null,'id');
	tagCheck((int)$all[$a]['uses']===2 && (int)$all[$a]['active_rows']===3,'List counted duplicate assignment as distinct use');
	tagCheck((int)$all[$b]['uses']===2 && (int)$all[$b]['active_rows']===4,'List counted missing/deleted parents');
	$rename=$tags->managementPreview($module,'rename',[$central],'CENTRAL Café');
	$tags->executeManagement($module,$rename);
	tagCheck($tags->selectInternal($central,$module)['title']==='CENTRAL Café','Explicit recasing did not retain ID');
	tagReject(fn()=>$tags->managementPreview($module,'rename',[$central],'merge TARGET'),'MESSAGES_TAG_RENAME_CONFLICT');
	$stale=$tags->managementPreview($module,'clear',[$a]);
	$ref=$db->fetchOne('SELECT id FROM tagentity WHERE tagid=? AND entityid=10001 AND deleted=0',[$a]);
	$db->update('tagentity',['entityid'=>10006],['id = ?'=>$ref]);
	tagReject(fn()=>$tags->executeManagement($module,$stale),'MESSAGES_TAG_PREVIEW_STALE');
	$db->update('tagentity',['entityid'=>10001],['id = ?'=>$ref]);
	$merge=$tags->managementPreview($module,'merge',[$a,$b],'',$target);
	tagCheck($merge['summary']===['affected'=>3,'active_rows'=>7,'invalid_rows'=>2,'duplicates'=>2,'target_active_rows'=>4,'target_invalid_rows'=>1,'existing_target'=>1,'new_target'=>2,'redundant'=>3,'final_uses'=>4,'deleted_definitions'=>2],'Merge preview totals incorrect: '.json_encode($merge['summary']));
	$before=managementState();
	$db->query("CREATE TRIGGER reject_management_delete BEFORE UPDATE ON tag FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected management failure'");
	try { $tags->executeManagement($module,$merge); throw new RuntimeException('Merge failure not injected'); }
	catch (Zend_Db_Statement_Exception $expected) { tagCheck(managementState()===$before,'Merge failed to roll back inserts, reference deletes and definitions'); }
	$db->query('DROP TRIGGER reject_management_delete');
	$tags->executeManagement($module,$merge);
	tagCheck(!$tags->getById($a) && !$tags->getById($b) && $tags->getById($target),'Merge definition result incorrect');
	tagCheck(!$db->fetchOne('SELECT COUNT(*) FROM tagentity WHERE tagid IN (?,?) AND deleted=0',[$a,$b]),'Merge left active source references');
	$all=array_column($tags->managementList($module),null,'id');
	tagCheck((int)$all[$target]['uses']===4 && (int)$all[$target]['active_rows']===6,'Merge failed to deduplicate new target assignments or changed existing duplicates');
	tagCheck($db->fetchRow('SELECT * FROM tagentity WHERE id=?',[$invalidTarget])===$oldInvalidTarget,'Merge silently cleaned invalid target reference');
	tagCheck($db->fetchRow('SELECT * FROM tagentity WHERE id=?',[$history])===$oldHistory,'Merge rewrote/reactivated historical assignment');
	$clear=$tags->managementPreview($module,'clear',[$target]); $tags->executeManagement($module,$clear);
	tagCheck($tags->getById($target) && !$db->fetchOne('SELECT COUNT(*) FROM tagentity WHERE tagid=? AND deleted=0',[$target]),'Clear changed definition or retained active refs');
	$tags->executeManagement($module,$tags->managementPreview($module,'deleteunused',[$central,$target]));
	tagCheck(!$tags->getById($central) && !$tags->getById($target),'Unused batch delete failed');
	tagRequest($module,$parent,'index');
	$formClass=$module==='contacts'?Contacts_Form_Toolbar::class:Items_Form_Toolbar::class;
	$filterForm=new $formClass(); $filterForm->setValue('tagid',$central);
	Zend_Controller_Action_HelperBroker::getStaticHelper('Options')->applyFormOptions($filterForm);
	tagCheck(str_contains($filterForm->renderElement('tagid'),'value="'.$central.'" selected>Tag nicht verfügbar'),'Deleted tag filter displayed as all');
	$config=$module==='contacts'?Contacts_Model_Entity_Contact::listConfig():Items_Model_Entity_Item::listConfig();
	[$filtered,$count]=(new DEEC_List_Query())->fetch(['tagid'=>$central,'_export'=>true,'keyword'=>'','catid'=>'all','country'=>'0','role'=>'all','order'=>'id','sort'=>'ASC'],[],$config);
	tagCheck(count($filtered)===0 && $count===0,'Deleted tag expanded list/export selection');
	$dirty=managementTag($module,'Invalid own references'); managementRef($module,$dirty,999999);
	tagReject(fn()=>$tags->managementPreview($module,'deleteunused',[$dirty]),'MESSAGES_TAG_NOT_UNUSED');
	$tags->executeManagement($module,$tags->managementPreview($module,'delete',[$dirty]));
	tagCheck(!$tags->getById($dirty),'Full delete did not remove invalid own refs and definition');
	$foreign=managementTag($module,'Foreign integrity fixture');
	foreach ([['clientid'=>3],['controller'=>'wrong'],['entityid'=>99],['module'=>strtoupper($module)]] as $bad) {
		$foreignRef=managementRef($module,$foreign,10001,$bad); $before=managementState();
		$usage=array_column($tags->managementList($module),null,'id')[$foreign];
		tagCheck((int)$usage['uses']===0 && (int)$usage['foreign_rows']===1,'Foreign references counted as valid use');
		tagReject(fn()=>$tags->managementPreview($module,'delete',[$foreign]),'MESSAGES_TAG_INTEGRITY');
		tagCheck(managementState()===$before,'Integrity rejection changed data');
		$db->delete('tagentity',['id = ?'=>$foreignRef]);
	}
	$oldAdmin=new Admin_Model_DbTable_Tag(); $oldEntities=new Admin_Model_DbTable_Tagentity();
	$legacy=managementRef($module,$foreign,10001); $before=managementState();
	$oldAdmin->updateTag($foreign,['title'=>'Forbidden']); $oldAdmin->deleteById($foreign); $oldEntities->deleteById($legacy);
	tagCheck(managementState()===$before,'Legacy admin bypassed internal write rules');
	$stale=$tags->managementPreview($module,'rename',[$foreign],'Renamed with stable count');
	$db->update('tag',['title'=>'Changed by concurrent admin'],['id = ?'=>$foreign]);
	tagReject(fn()=>$tags->executeManagement($module,$stale),'MESSAGES_TAG_PREVIEW_STALE');
	$tags->executeManagement($module,$tags->managementPreview($module,'rename',[$foreign],'Final management fixture'));
	$stale=$tags->managementPreview($module,'clear',[$foreign]);
	$copy=$db->fetchRow('SELECT * FROM tagentity WHERE id=?',[$legacy]); unset($copy['id']);
	$db->update('tagentity',['deleted'=>1],['id = ?'=>$legacy]); $db->insert('tagentity',$copy);
	tagReject(fn()=>$tags->executeManagement($module,$stale),'MESSAGES_TAG_PREVIEW_STALE');
	tagCheck($db->fetchRow('SELECT * FROM tagentity WHERE id=?',[$history])===$oldHistory,'Administration changed historical row');
}
tagCheck(array_map(fn($table)=>$db->fetchAll('SELECT * FROM '.$db->quoteIdentifier($table)),$suppressionTables)===$suppressionBefore,'Tag operations changed suppression state');
tagCheck($db->fetchAll("SELECT * FROM tag WHERE module='shops' ORDER BY id")===$shopBefore,'Internal administration changed public shop tags');
tagCheck(!$db->fetchOne("SHOW TABLES LIKE 'inventory'"),'Inventory test boundary changed; review fixture');
echo 'PASS: '.$checks." internal tag management real-schema assertions\n";
