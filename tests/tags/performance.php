<?php
require __DIR__ . '/bootstrap.php';
$user=Zend_Registry::get('User'); $user['admin']=1; Zend_Registry::set('User',$user);
$tags=new Application_Model_DbTable_Tag();
$source=$tags->createConfirmed('Performance source','contacts');
$target=$tags->createConfirmed('Performance target','contacts');
$columns=array_keys($db->describeTable('contact'));
$numbers=implode(' UNION ALL ',array_map(static fn($n)=>'SELECT '.$n.' AS n',range(0,499)));
for($offset=0;$offset<35000;$offset+=500) {
	$expressions=array_map(static fn($name)=>$name==='id' ? (200000+$offset).' + n.n' : 'c.'.$db->quoteIdentifier($name),$columns);
	$db->query('INSERT INTO contact ('.implode(',',array_map([$db,'quoteIdentifier'],$columns)).') SELECT '.implode(',',$expressions).' FROM contact c CROSS JOIN ('.$numbers.') n WHERE c.id=11');
}
$db->query("INSERT INTO tagentity(tagid,entityid,module,controller,clientid) SELECT ?,id,'contacts','contact',1 FROM contact WHERE id>=200000 AND id<212000",[$source]);
$db->query("INSERT INTO tagentity(tagid,entityid,module,controller,clientid) SELECT ?,id,'contacts','contact',1 FROM contact WHERE id>=200000 AND id<204000",[$target]);
$profiler=$db->getProfiler(); $profiler->setEnabled(true); $profiler->clear();
$start=hrtime(true); $rows=$tags->managementList('contacts'); $listMs=(hrtime(true)-$start)/1e6;
$listQuery=$profiler->getLastQueryProfile()->getQuery();
$listQueries=$profiler->getTotalNumQueries(); $profiler->clear();
$start=hrtime(true); $preview=$tags->managementPreview('contacts','merge',[$source],'',$target); $previewMs=(hrtime(true)-$start)/1e6;
$previewQueries=$profiler->getTotalNumQueries(); $profiler->clear();
tagCheck($preview['summary']['affected']===12000 && $preview['summary']['new_target']===8000,'Large preview incorrect');
$start=hrtime(true); $tags->executeManagement('contacts',$preview); $applyMs=(hrtime(true)-$start)/1e6;
$applyQueries=$profiler->getTotalNumQueries();
tagCheck($listQueries===1 && $previewQueries<10 && $applyQueries<30,'N+1 queries in large catalog operation');
tagCheck((int)$db->fetchOne('SELECT COUNT(*) FROM tagentity WHERE tagid=? AND deleted=0',[$target])===12000,'Large merge incorrect');
$plan=$db->fetchAll('EXPLAIN '.$listQuery,[1,'contacts','contact']);
$output=['contacts'=>35000,'source_rows'=>12000,'target_rows_before'=>4000,'list_ms'=>round($listMs,2),'preview_ms'=>round($previewMs,2),'apply_lock_ms'=>round($applyMs,2),'queries'=>[$listQueries,$previewQueries,$applyQueries],
	'explain'=>array_map(static fn($row)=>array_intersect_key($row,array_flip(['table','type','key','rows','Extra'])),$plan)];
file_put_contents('/tmp/dewawi-tag-management-performance.json',json_encode($output,JSON_PRETTY_PRINT));
echo 'PERFORMANCE: '.json_encode($output)."\n";
echo "PASS: 35,000 synthetic contacts, 16,000 assignments, set-based merge and bounded query counts\n";
