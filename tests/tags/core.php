<?php
require __DIR__.'/bootstrap.php';
foreach ([1,2,3] as $id) $db->insert('client', ['id' => $id]);
foreach ([1,2,3,4] as $id) $db->insert('permission', ['userid' => $id, 'clientid' => $id, 'contacts' => json_encode(['contact' => $id === 4 ? ['view'] : ['view','add','edit','delete']]), 'items' => json_encode(['item' => $id === 4 ? ['view'] : ['view','add','edit','delete']])]);
foreach ([11,12,13,14,15,16,17,18,19,20,21] as $id) {
	tagInsert('contact', ['id' => $id, 'catid' => 0, 'clientid' => 1, 'name1' => 'Synthetic contact '.$id]);
	tagInsert('item', ['id' => $id, 'clientid' => 1, 'sku' => 'SYN-'.$id, 'title' => 'Synthetic item '.$id]);
}
tagInsert('contact', ['id' => 99, 'catid' => 0, 'clientid' => 3, 'name1' => 'Foreign synthetic']);
tagInsert('item', ['id' => 99, 'clientid' => 3, 'title' => 'Foreign synthetic']);
$tagDb = new Application_Model_DbTable_Tag();
$entityDb = new Application_Model_DbTable_Tagentity();
$names = ['Café', "Cafe\u{0301}", "\u{00A0}CAFÉ\u{2003}"];
$ids = array_map(fn($title) => $tagDb->createConfirmed($title, 'contacts'), $names);
tagCheck(count(array_unique($ids)) === 1, 'NFC, Unicode trim and case did not reuse ID');
tagCheck($tagDb->selectInternal($ids[0], 'contacts')['title'] === 'Café', 'First spelling changed');
tagCheck($tagDb->createConfirmed('Cafe', 'contacts') !== $ids[0], 'Accents were erased');
foreach ([['Ärztin','ÄRZTIN'], ['Straße','STRAẞE'], ['I','i'], ['İ',"i\u{0307}"]] as [$a,$b]) tagCheck($tagDb->createConfirmed($a,'contacts') === $tagDb->createConfirmed($b,'contacts'), 'Unicode case comparison mismatch');
tagCheck($tagDb->createConfirmed('İ','contacts') !== $tagDb->createConfirmed('I','contacts') && $tagDb->createConfirmed('ı','contacts') !== $tagDb->createConfirmed('I','contacts'), 'Turkish characters flattened');
tagCheck($tagDb->createConfirmed('A B','contacts') !== $tagDb->createConfirmed('A  B','contacts'), 'Internal spaces collapsed');
foreach (['', ' ', "\u{00A0}", "\u{200B}", "\u{0301}", "\u{115F}", "\u{3164}", "\u{2800}", "Bad\nName", "\xC3", "Emoji \u{1F600}", str_repeat('ä',256)] as $name) tagReject(fn() => $tagDb->createConfirmed($name,'contacts'), 'MESSAGES_TAG_NAME_INVALID');
tagCheck($tagDb->createConfirmed(str_repeat('ä',255),'contacts') > 0, '255 characters rejected');
tagReject(fn() => $tagDb->findOrCreate('Accidental','contacts','contact'), 'MESSAGES_TAG_CONFIRM_REQUIRED');
$old = $tagDb->createConfirmed('Deleted','contacts');
$db->update('tag', ['deleted' => 1], ['id = ?' => $old]);
$db->insert('tagentity', ['tagid' => $old,'entityid' => 11,'module' => 'contacts','controller' => 'contact','clientid' => 1]);
$history = $db->fetchAll('SELECT * FROM tagentity');
$new = $tagDb->createConfirmed('Deleted','contacts');
tagCheck($new !== $old && $db->fetchAll('SELECT * FROM tagentity') === $history, 'Deleted definition/history reactivated');
$db->insert('tag', ['title' => 'café','module' => 'contacts','controller' => 'contact','clientid' => 1]);
tagReject(fn() => $tagDb->createConfirmed('CAFÉ','contacts'), 'MESSAGES_TAG_NAME_CONFLICT');
$assignment = $entityDb->assignTag(11,'contacts',$ids[0]);
tagCheck($assignment['tagid'] == $ids[0], 'Explicit duplicate-name ID rejected');
tagCheck($entityDb->assignTag(11,'contacts',$ids[0])['id'] === $assignment['id'], 'Repeated assignment duplicated');
tagReject(fn() => $entityDb->assignTag(11,'contacts'), 'MESSAGES_TAG_INVALID');
tagReject(fn() => $entityDb->assignTag(99,'contacts',$ids[0]), 'MESSAGES_TAG_PARENT_INVALID');
tagReject(fn() => $entityDb->assignTag(11,'items',$ids[0]), 'MESSAGES_TAG_INVALID');
tagReject(fn() => $entityDb->assignTag(11,'shops',$ids[0]), 'MESSAGES_TAG_CONTEXT_INVALID');
foreach ([['shopid' => 7], ['clientid' => 3], ['deleted' => 1], ['controller' => 'inquiry']] as $change) {
	$db->insert('tag', $change + ['title'=>'Invalid','clientid'=>1,'module'=>'contacts','controller'=>'contact']);
	$bad = (int)$db->lastInsertId();
	tagReject(fn() => $entityDb->assignTag(11,'contacts',$bad), 'MESSAGES_TAG_INVALID');
}
$before = $db->fetchAll('SELECT * FROM tag ORDER BY id');
$db->query("CREATE TRIGGER reject_tag_assignment BEFORE INSERT ON tagentity FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Injected assignment failure'");
try { $entityDb->assignTag(12,'contacts',0,'Must rollback'); throw new RuntimeException('Failure injection not reached'); }
catch (Zend_Db_Statement_Exception $expected) { tagCheck($db->fetchAll('SELECT * FROM tag ORDER BY id') === $before, 'Definition not rolled back'); }
$db->query('DROP TRIGGER reject_tag_assignment');
$db->query("CREATE TRIGGER reject_tag_definition BEFORE INSERT ON tag FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Injected definition failure'");
$beforeAssignments = $db->fetchAll('SELECT * FROM tagentity');
try { $entityDb->assignTag(12,'contacts',0,'Definition failure'); throw new RuntimeException('Failure injection not reached'); }
catch (Zend_Db_Statement_Exception $expected) { tagCheck($db->fetchAll('SELECT * FROM tagentity') === $beforeAssignments, 'Definition failure changed assignments'); }
$db->query('DROP TRIGGER reject_tag_definition');
tagActor(2);
tagReject(fn() => $tagDb->createConfirmed('Shared forbidden','contacts'), 'MESSAGES_TAG_CREATE_SHARED_DENIED');
tagCheck($entityDb->assignTag(12,'contacts',$new)['tagid'] == $new, 'Shared existing tag rejected');
tagActor();
$admin = new Admin_Model_DbTable_Tag();
tagCheck($admin->getById($new) === null, 'Legacy admin can access internal write target');
$admin->updateTag($new,['title'=>'Must not change']);
tagCheck($tagDb->selectInternal($new,'contacts')['title']==='Deleted','Legacy admin renamed internal tag');
$admin->deleteById($new);
tagCheck($tagDb->selectInternal($new,'contacts')['id']==$new,'Legacy admin deleted internal tag');
tagReject(fn() => $admin->addTag(['module'=>'contacts','controller'=>'contact','title'=>'Forbidden']), 'MESSAGES_TAG_ADMIN_RESERVED');
$db->insert('tag',['id'=>2000,'title'=>'Public shop tag','module'=>'shops','controller'=>'category','shopid'=>7,'clientid'=>1]);
$admin->updateTag(2000,['title'=>'Public shop renamed']);
tagCheck($admin->getById(2000)['title']==='Public shop renamed','Shop write changed');
foreach (['contacts','items'] as $module) {
	$class = $module==='contacts' ? Contacts_Form_Contact::class : Items_Form_Item::class;
	$form = new $class();
	$loader = Zend_Controller_Action_HelperBroker::getStaticHelper('MultiEntityLoader');
	$loader->populate($form,11,$module,$module==='contacts'?'contact':'item',1);
	tagCheck(str_contains($form->renderElement('tag'),'data-tag-search'), 'Picker not rendered: '.$module);
	$form->setMode('readonly');
	tagCheck(!str_contains($form->renderElement('tag'),'data-tag-search'), 'Readonly picker writes: '.$module);
	tagCheck(!array_key_exists('tag',$form->getFilteredValues()), 'Tag presentation enters parent persistence');
}
$tagDb->createConfirmed('Concurrent','contacts');
$tagDb->createConfirmed('Item concurrent','items');
$literalId = $tagDb->createConfirmed('CONTACTS','contacts');
$toolbar = new Contacts_Form_Toolbar();
Zend_Controller_Action_HelperBroker::getStaticHelper('Options')->applyFormOptions($toolbar);
tagCheck(str_contains($toolbar->renderElement('tagid'),'value="'.$literalId.'">CONTACTS</option>'),'Tag option was translated as an application key');
require_once $root.'/application/views/helpers/Toolbar.php';
class TagToolbarProbe extends Zend_View_Helper_Toolbar {
	public function tagLabel($toolbar,int $id): string { return $this->getFilterDisplayValue($toolbar,'tagid',$id,['tagid'=>[$id=>'CONTACTS']]); }
}
$probe = new TagToolbarProbe();
$probe->setView($view);
tagCheck($probe->tagLabel($toolbar,$literalId)==='CONTACTS','Active tag label was translated as a key');
$db->insert('tagentity',['tagid'=>0,'entityid'=>11,'module'=>'contacts','controller'=>'contact','clientid'=>1]);
$legacyZero=(int)$db->lastInsertId();
$legacyBefore=$db->fetchRow('SELECT * FROM tagentity WHERE id=?',[$legacyZero]);
$form=new Contacts_Form_Contact();
Zend_Controller_Action_HelperBroker::getStaticHelper('MultiEntityLoader')->populate($form,11,'contacts','contact',1);
tagCheck(str_contains($form->renderElement('tag'),'Ungültige Zuordnung #'.$legacyZero),'Legacy zero assignment not recognizable');
tagCheck($db->fetchRow('SELECT * FROM tagentity WHERE id=?',[$legacyZero])===$legacyBefore,'Reading legacy zero assignment changed it');
foreach ([-1, 'invalid', [$ids[0]], $old, 999999] as $filter) {
	[$items,$records] = (new DEEC_List_Query())->fetch(['tagid'=>$filter,'keyword'=>'','catid'=>'all','country'=>'0','role'=>'all','limit'=>25,'page'=>1,'order'=>'id','sort'=>'asc'], [], Contacts_Model_Entity_Contact::listConfig());
	tagCheck(count($items)===0 && $records===0,'Invalid tag filter became an unfiltered selection');
}
$plan = $db->fetchAll("EXPLAIN SELECT id,title FROM tag WHERE clientid=1 AND module='contacts' AND controller='contact' AND shopid=0 AND deleted=0 ORDER BY id");
echo 'CATALOG EXPLAIN: '.json_encode(array_map(static fn($row)=>array_intersect_key($row,array_flip(['table','type','key','rows'])),$plan))."\n";
echo 'PASS: '.$checks." real-schema tag core, Unicode, tenant, rollback and compatibility assertions\n";
