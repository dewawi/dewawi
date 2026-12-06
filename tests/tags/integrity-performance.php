<?php
require __DIR__ . '/bootstrap.php';
tagActor(100); $user=Zend_Registry::get('User'); $user['admin']=1; Zend_Registry::set('User',$user);
$tags=new Application_Model_DbTable_Tag();
$tag=$tags->createConfirmed('Integrity performance','contacts');
$columns=array_keys($db->describeTable('contact'));
$numbers=implode(' UNION ALL ',array_map(static fn($n)=>'SELECT '.$n.' AS n',range(0,499)));
for ($offset=0;$offset<35000;$offset+=500) {
	$expressions=array_map(static fn($name)=>$name==='id' ? (400000+$offset).' + n.n' : 'c.'.$db->quoteIdentifier($name),$columns);
	$db->query('INSERT INTO contact ('.implode(',',array_map([$db,'quoteIdentifier'],$columns)).') SELECT '.implode(',',$expressions).' FROM contact c CROSS JOIN ('.$numbers.') n WHERE c.id=350001');
}
$db->query("INSERT INTO tagentity(tagid,entityid,module,controller,clientid) SELECT ?,id,'contacts','contact',100 FROM contact WHERE id>=400000 AND id<417000",[$tag]);
// Synthetic error counts resemble the reported patterns without assuming their union.
foreach ([[0,350002,74],[0,350005,10],[$tag,350005,62],[$tag,400000,5]] as [$id,$parent,$count]) {
	$db->query('INSERT INTO tagentity(tagid,entityid,module,controller,clientid) VALUES '.implode(',',array_fill(0,$count,"($id,$parent,'contacts','contact',100)")));
}
$profiler=$db->getProfiler(); $profiler->setEnabled(true);
function integrityMeasure(callable $operation): array {
	global $profiler;
	$profiler->clear(); $before=memory_get_usage(true); $start=hrtime(true);
	$result=$operation();
	$metrics=['ms'=>round((hrtime(true)-$start)/1e6,2),'queries'=>$profiler->getTotalNumQueries(),
		'memory_delta_mib'=>round((memory_get_usage(true)-$before)/1048576,2),'process_peak_mib'=>round(memory_get_peak_usage(true)/1048576,2)];
	return [$result,$metrics,$profiler->getQueryProfiles()];
}
[$list,$listMetrics,$listQueries]=integrityMeasure(fn()=>$tags->managementList('contacts'));
[$state,$diagnosisMetrics,$diagnosisQueries]=integrityMeasure(fn()=>$tags->integrityState('contacts'));
$counts=$state['report']['counts'];
tagCheck($counts['active_assignments']>=17000,'Performance fixture below 17,000 active assignments');
tagCheck((int)$db->fetchOne('SELECT COUNT(*) FROM contact WHERE clientid=100 AND id>=400000 AND id<435000')===35000,'Performance fixture below 35,000 own contacts');
preg_match_all('/```sql\n(.*?)```/s',file_get_contents($root.'/docs/tag-system-phase4a.md'),$sqlBlocks);
tagCheck(count($sqlBlocks[1])===4,'Missing documented read-only SQL diagnostics');
foreach (['contacts','items'] as $module) {
	$expected=$module==='contacts' ? $counts : $tags->integrityState($module)['report']['counts'];
	foreach ($sqlBlocks[1] as $query) {
		if ($module==='items') $query=str_replace(["'contacts'","'contact'",'JOIN contact p'],["'items'","'item'",'JOIN item p'],$query);
		foreach ($db->fetchRow($query) as $key=>$value) tagCheck((int)$value===$expected[$key],'Documented SQL diverges for '.$module.'/'.$key);
	}
}
[$preview,$previewMetrics]=integrityMeasure(fn()=>$tags->managementPreview('contacts','cleanup',[],'',0,false,['empty','duplicates','deleted_parents']));
tagCheck($preview['summary']['cleanup_rows']===151 && $preview['summary']['overlap_rows']===10,'Large cleanup union incorrect');
[$result,$applyMetrics,$applyQueries]=integrityMeasure(fn()=>$tags->executeManagement('contacts',$preview));
$lockedAt=null; $lockMs=null;
foreach ($applyQueries as $query) {
	if ($lockedAt===null && str_contains($query->getQuery(),'FROM client')) $lockedAt=$query->getStartedMicrotime();
	if (strtolower($query->getQuery())==='commit' && $lockedAt!==null) $lockMs=round(($query->getStartedMicrotime()+$query->getElapsedSecs()-$lockedAt)*1000,2);
}
$after=$tags->integrityState('contacts')['report']['counts'];
tagCheck($after['valid_pairs']===$counts['valid_pairs'] && $after['used']===$counts['used'] && $after['definitions']===$counts['definitions'],'Large cleanup changed valid uses/definitions');
tagCheck($after['empty']===0 && $after['duplicates']===0 && $after['deleted_parents']===0,'Large cleanup left technical errors');
tagCheck($listMetrics['queries']===1 && $diagnosisMetrics['queries']<=5 && $previewMetrics['queries']<=5 && $applyMetrics['queries']<20,'Integrity N+1 or unbounded update queries');
$plans=[];
foreach (array_merge($listQueries,$diagnosisQueries) as $query) {
	if (!preg_match('/^SELECT/i',$query->getQuery())) continue;
	$plan=$db->fetchAll('EXPLAIN '.$query->getQuery(),array_values($query->getQueryParams()));
	$plans[]=['sql'=>$query->getQuery(),'parameters'=>array_values($query->getQueryParams()),'plan'=>array_map(static fn($row)=>array_intersect_key($row,array_flip(['table','type','key','rows','Extra'])),$plan)];
}
$output=['version'=>$db->fetchOne('SELECT VERSION()'),'own_seeded_contacts'=>35000,'counts_before'=>$counts,'summary'=>$preview['summary'],
	'list'=>$listMetrics,'diagnosis'=>$diagnosisMetrics,'preview'=>$previewMetrics,'apply'=>$applyMetrics,'owner_lock_ms'=>$lockMs,'explain'=>$plans];
file_put_contents('/tmp/dewawi-tag-integrity-performance.json',json_encode($output,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
echo 'INTEGRITY PERFORMANCE: '.json_encode($output,JSON_UNESCAPED_UNICODE)."\n";
echo 'PASS: '.$checks." large-catalog integrity, cleanup, query-bound and preserved-use assertions\n";
