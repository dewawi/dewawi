<?php
require __DIR__ . '/bootstrap.php';

function integrityActor(int $tenant = 100, bool $admin = true): void {
	tagActor($tenant); $user=Zend_Registry::get('User'); $user['admin']=$admin?1:0; Zend_Registry::set('User',$user);
}
function integrityReference(string $module, int $tagId, int $parentId, array $extra = []): int {
	global $db;
	$db->insert('tagentity',$extra+['clientid'=>100,'module'=>$module,'controller'=>Application_Model_DbTable_Tag::internalController($module),'tagid'=>$tagId,'entityid'=>$parentId]);
	return (int)$db->lastInsertId();
}
function integritySnapshot(): string {
	global $db;
	return hash('sha256',serialize([$db->fetchAll('SELECT * FROM tag ORDER BY id'),$db->fetchAll('SELECT * FROM tagentity ORDER BY id')]));
}
foreach ([100,101,200] as $id) {
	$db->insert('client',['id'=>$id]);
	$db->insert('permission',['userid'=>$id,'clientid'=>$id,'contacts'=>json_encode(['contact'=>['view','add','edit','delete']]),'items'=>json_encode(['item'=>['view','add','edit','delete']])]);
}
integrityActor();
$tags=new Application_Model_DbTable_Tag();
$allKinds=['empty','duplicates','deleted_parents'];
foreach (['contacts','items'] as $module) {
	$parent=Application_Model_DbTable_Tag::internalController($module); tagRequest($module,$parent);
	foreach (range(350001,350006) as $id) tagInsert($parent,['id'=>$id,'clientid'=>$id===350006?200:100,'deleted'=>$id===350005?1:0]+($module==='contacts'?['catid'=>0,'name1'=>'Integrity synthetic']:['title'=>'Integrity synthetic','sku'=>'IT-'.$id]));
	$parentBefore=$db->fetchAll('SELECT * FROM '.$parent.' WHERE id>=350001 ORDER BY id');
	$a=$tags->createConfirmed('Café',$module);
	$db->insert('tag',['title'=>"Cafe\u{0301}",'module'=>$module,'controller'=>$parent,'clientid'=>100]); $b=(int)$db->lastInsertId();
	foreach (['Cafe','Straße','STRASSE','İ',"i\u{0307}","\u{200B}",'Unused integrity'] as $title) $db->insert('tag',['title'=>$title,'module'=>$module,'controller'=>$parent,'clientid'=>100]);
	$discard1=integrityReference($module,$a,350001,['ordering'=>5]);
	$keeper=integrityReference($module,$a,350001,['ordering'=>1]);
	$discard2=integrityReference($module,$a,350001,['ordering'=>1]);
	$history=integrityReference($module,$a,350001,['ordering'=>-10,'deleted'=>1]);
	$oldHistory=$db->fetchRow('SELECT * FROM tagentity WHERE id=?',[$history]);
	$empty1=integrityReference($module,0,350002); $empty2=integrityReference($module,0,350002);
	$overlap=integrityReference($module,0,350005); $dead=integrityReference($module,$a,350005);
	integrityReference($module,$a,350003); integrityReference($module,$b,350001);
	$before=integritySnapshot(); $state=$tags->integrityState($module); $counts=$state['report']['counts'];
	tagCheck(integritySnapshot()===$before && !$db->getConnection()->inTransaction(),'Integrity diagnosis wrote data or retained transaction');
	foreach (['active_assignments'=>9,'valid_pairs'=>3,'empty'=>3,'duplicates'=>2,'deleted_parents'=>2,'used'=>2,'unused'=>7,'definitions'=>9,'invalid_names'=>1,'name_conflict_groups'=>3,'name_conflict_excess'=>3,'security_conflicts'=>0,'unresolved_references'=>0] as $key=>$expected) tagCheck($counts[$key]===$expected,'Wrong integrity count '.$module.'/'.$key.': '.json_encode($counts));
	tagCheck($state['keepers'][0]['id']===$keeper,'Duplicate keeper ignored ordering or ID tie-break');
	foreach (['empty'=>[$empty1,$empty2,$overlap],'duplicates'=>[$discard1,$discard2],'deleted_parents'=>[$overlap,$dead]] as $kind=>$expected) {
		sort($expected,SORT_NUMERIC); $preview=$tags->managementPreview($module,'cleanup',[],'',0,false,[$kind]);
		tagCheck($preview['candidate_ids']===$expected,'Single-kind preview selected wrong IDs: '.$kind);
	}
	$preview=$tags->managementPreview($module,'cleanup',[],'',0,false,$allKinds);
	tagCheck($preview['summary']['cleanup_rows']===6 && $preview['summary']['overlap_rows']===1 && $preview['summary']['retained_rows']===1,'Combined preview double-counted overlap');
	tagCheck(integritySnapshot()===$before,'Cleanup preview wrote data');
	$db->update('tagentity',['ordering'=>10],['id = ?'=>$keeper]);
	tagReject(fn()=>$tags->executeManagement($module,$preview),'MESSAGES_TAG_PREVIEW_STALE');
	$db->update('tagentity',['ordering'=>1],['id = ?'=>$keeper]);
	// A failure in a later update batch must roll back the earlier batch as well.
	$firstExtra=(int)$db->fetchOne('SELECT MAX(id) FROM tagentity');
	$values=implode(',',array_fill(0,501,"(0,350002,'$module','$parent',100)"));
	$db->query('INSERT INTO tagentity(tagid,entityid,module,controller,clientid) VALUES '.$values);
	$lastExtra=(int)$db->fetchOne('SELECT MAX(id) FROM tagentity');
	$failurePreview=$tags->managementPreview($module,'cleanup',[],'',0,false,$allKinds); $beforeFailure=integritySnapshot();
	$db->query("CREATE TRIGGER reject_integrity_cleanup BEFORE UPDATE ON tagentity FOR EACH ROW BEGIN IF OLD.id=$lastExtra THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected cleanup batch failure'; END IF; END");
	try { $tags->executeManagement($module,$failurePreview); throw new RuntimeException('Cleanup failure was not injected'); }
	catch (Zend_Db_Statement_Exception $expected) { tagCheck(integritySnapshot()===$beforeFailure,'Cleanup did not roll back its first batch'); }
	$db->query('DROP TRIGGER reject_integrity_cleanup'); $db->delete('tagentity',['id > ?'=>$firstExtra]);
	$definitionsBefore=$db->fetchAll('SELECT * FROM tag ORDER BY id');
	$result=$tags->executeManagement($module,$preview);
	tagCheck($result['summary']['cleanup_rows']===6,'Wrong committed cleanup total');
	$after=$tags->integrityState($module)['report']['counts'];
	tagCheck($after['active_assignments']===3 && $after['valid_pairs']===3 && $after['used']===2 && $after['empty']===0 && $after['duplicates']===0 && $after['deleted_parents']===0,'Cleanup lost valid use or left technical errors');
	tagCheck((int)$db->fetchOne('SELECT deleted FROM tagentity WHERE id=?',[$keeper])===0,'Cleanup deleted keeper');
	tagCheck($db->fetchRow('SELECT * FROM tagentity WHERE id=?',[$history])===$oldHistory,'Historical row changed');
	tagCheck($db->fetchAll('SELECT * FROM tag ORDER BY id')===$definitionsBefore,'Cleanup changed names/definitions or removed unused tags');
	tagCheck($db->fetchAll('SELECT * FROM '.$parent.' WHERE id>=350001 ORDER BY id')===$parentBefore,'Cleanup changed parent data');
	// A replacement assignment ID at equal counts invalidates the stored fingerprint.
	$replacement=integrityReference($module,0,350002); $stale=$tags->managementPreview($module,'cleanup',[],'',0,false,['empty']);
	$db->update('tagentity',['deleted'=>1],['id = ?'=>$replacement]); $replacement=integrityReference($module,0,350002);
	tagReject(fn()=>$tags->executeManagement($module,$stale),'MESSAGES_TAG_PREVIEW_STALE');
	$tags->executeManagement($module,$tags->managementPreview($module,'cleanup',[],'',0,false,['empty']));
	$foreign=$db->insert('tag',['title'=>'FOREIGN_PRIVATE_NAME','module'=>$module,'controller'=>$parent,'clientid'=>200]); $foreign=(int)$db->lastInsertId();
	$db->insert('tag',['title'=>'Shop definition stays','module'=>$module,'controller'=>$parent,'clientid'=>100,'shopid'=>42]); $shop=(int)$db->lastInsertId();
	$shopRow=integrityReference($module,$shop,350001,['module'=>'shops','controller'=>'shop']);
	$shopBefore=$db->fetchRow('SELECT * FROM tagentity WHERE id=?',[$shopRow]);
	$deleted=$tags->createConfirmed('Deleted integrity definition',$module); $db->update('tag',['deleted'=>1],['id = ?'=>$deleted]);
	$badCases=[
		[['tagid'=>$foreign],'foreign_definitions'], [['tagid'=>$shop],'foreign_definitions'], [['entityid'=>350006],'foreign_parents'], [['clientid'=>200],'inbound_conflicts'],
		[['module'=>strtoupper($module)],'inbound_conflicts'], [['controller'=>'wrong'],'inbound_conflicts'],
		[['tagid'=>999999],'missing_definitions'], [['tagid'=>$deleted],'deleted_definitions'], [['entityid'=>999999],'missing_parents'],
		[['tagid'=>0,'entityid'=>350006],'foreign_parents'], [['tagid'=>0,'entityid'=>999999],'missing_parents'],
		[['clientid'=>200,'tagid'=>$deleted],'inbound_conflicts'],
	];
	foreach ($badCases as [$extra,$counter]) {
		$bad=integrityReference($module,$a,350001,$extra); $cleanable=integrityReference($module,0,350002); $beforeBlocked=integritySnapshot();
		$report=$tags->integrityState($module)['report']; tagCheck($report['counts'][$counter]===1,'Conflict not diagnosed in '.$counter);
		tagCheck(!str_contains(json_encode($report),'FOREIGN_PRIVATE_NAME'),'Diagnosis disclosed foreign data');
		tagReject(fn()=>$tags->managementPreview($module,'cleanup',[],'',0,false,$allKinds),'MESSAGES_TAG_CLEANUP_BLOCKED');
		tagCheck(integritySnapshot()===$beforeBlocked,'Blocked preview changed data');
		$db->delete('tagentity',['id IN (?)'=>[$bad,$cleanable]]);
	}
	$cleanable=integrityReference($module,0,350002);
	$tags->executeManagement($module,$tags->managementPreview($module,'cleanup',[],'',0,false,$allKinds));
	tagCheck($db->fetchRow('SELECT * FROM tagentity WHERE id=?',[$shopRow])===$shopBefore && (int)$db->fetchOne('SELECT deleted FROM tag WHERE id=?',[$shop])===0,'Cleanup changed shop context');
	$db->update($parent,['deleted'=>2],['id = ?'=>350004]); $unknown=integrityReference($module,$a,350004);
	tagCheck($tags->integrityState($module)['report']['counts']['unknown_states']===1,'Unknown parent state treated as deleted');
	tagReject(fn()=>$tags->managementPreview($module,'cleanup',[],'',0,false,$allKinds),'MESSAGES_TAG_CLEANUP_BLOCKED');
	$db->delete('tagentity',['id = ?'=>$unknown]); $db->update($parent,['deleted'=>0],['id = ?'=>350004]);
	foreach ([[],['where'],['empty','duplicates','deleted_parents','empty'],[['empty']]] as $badKinds) tagReject(fn()=>$tags->managementPreview($module,'cleanup',[],'',0,false,$badKinds),'MESSAGES_TAG_CLEANUP_TYPES');
	tagReject(fn()=>$tags->managementPreview($module,'cleanup',[$keeper],'',0,false,['empty']),'MESSAGES_INVALID_REQUEST');
	integrityActor(100,false); tagReject(fn()=>$tags->integrityState($module),'MESSAGES_ACCESS_DENIED');
	integrityActor(101); tagReject(fn()=>$tags->integrityState($module),'MESSAGES_ACCESS_DENIED');
	integrityActor(200); tagReject(fn()=>$tags->integrityState($module),'MESSAGES_ACCESS_DENIED'); integrityActor();
}
echo 'PASS: '.$checks." integrity diagnosis, cleanup, overlap, history, security, stale preview and batch rollback assertions\n";
