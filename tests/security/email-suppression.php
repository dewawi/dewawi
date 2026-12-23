<?php
// Audit only: real application code, isolated MariaDB, synthetic addresses, in-memory mail transport.
if (PHP_SAPI !== 'cli' || !isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-suppression-db-')) exit(2);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
define('BASE_PATH', $argv[2]);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
 if ($path = stream_resolve_include_path(str_replace('_', '/', $class).'.php')) { require_once $path; return; }
 $parts=explode('_',$class);
 if(count($parts)>=3) {
  $module=array_shift($parts);
  $base=$module==='Application'?'/application/':'/application/modules/'.strtolower($module).'/';
  $path=$root.$base.strtolower(array_shift($parts)).'s/'.implode('/',$parts).'.php';
  if(is_file($path)) require_once $path;
 }
});
require_once BASE_PATH.'/library/PHPMailer/PHPMailer.php';
require_once $root.'/application/controllers/helpers/Email.php';
require_once $root.'/application/modules/contacts/controllers/ContactController.php';
require_once $root.'/application/controllers/EmailDeliveryController.php';
// Ancillary UI and attachment lookup are outside this audit; no attachments are supplied.
class Contacts_Form_Contact { public function isValid($data) { return true; } public function getValues() { return []; } }
class Contacts_Model_DbTable_Emailattachment { public function getEmailattachments(...$args) { return []; } }
class AuditEmailHelper extends Application_Controller_Action_Helper_Email {
 public $request;
 public function getRequest() { return $this->request; }
}
class AuditMessageStore extends DEEC_Emailmessage {
 public $afterInsert;
 public function addEmailmessage($data) {
  $id=parent::addEmailmessage($data);
  if($this->afterInsert) { $hook=$this->afterInsert; $this->afterInsert=null; $hook(); }
  return $id;
 }
}
$socket=$argv[1];
$bootstrap=new PDO('mysql:unix_socket='.$socket,'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$bootstrap->exec('CREATE DATABASE suppression_audit');
$bootstrap=null;
$adapter=new Zend_Db_Adapter_Pdo_Mysql(['host'=>'localhost','unix_socket'=>$socket,'username'=>'root','password'=>'','dbname'=>'suppression_audit','charset'=>'utf8']);
$adapter->query("SET SESSION sql_mode = ''");
$schema=file_get_contents($root.'/install/config/structure.sql');
foreach(['email','emailmessage','contact','contactperson','config','client','campaign','permission','email_suppression','email_suppression_event','email_suppression_state','invoice','reminder','user','shop'] as $table) {
 if(!preg_match('/CREATE TABLE IF NOT EXISTS `'.preg_quote($table,'/').'` \(.*?\) ENGINE=InnoDB[^;]*;/s',$schema,$m)) throw new RuntimeException('Missing schema: '.$table);
 $adapter->query($m[0]);
}
$adapter->insert('email_suppression_state',['id'=>1,'version'=>1]);
// Only the column that decides whether the mail key may be created; the inbox is outside this audit.
$adapter->query('CREATE TABLE mailbox (id int NOT NULL PRIMARY KEY, credential varchar(1024) DEFAULT NULL)');
Zend_Session::$_unitTestEnabled = true;
Zend_Session::start();
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('Client',['id'=>7,'parentid'=>0]);
// The sender's password is stored encrypted for a loopback server the operator file allows (no DNS, no connection).
mkdir(BASE_PATH.'/configs',0700);
file_put_contents(BASE_PATH.'/configs/mail.ini',"[network]\nallow[] = 127.0.0.0/8\n");
$user=['id'=>42,'clientid'=>7,'email'=>'sender@example.invalid','emailsender'=>'Fixture','emailsignature'=>'Fixture','smtphost'=>'127.0.0.1','smtpuser'=>'sender@example.invalid','activated'=>1,'deleted'=>0];
$adapter->insert('user',$user+['username'=>'fixture','password'=>'not-a-password','smtpcredential'=>DEEC_Mail_Smtp::seal($adapter,'user',$user,'fixture-only')]);
$user+=$adapter->fetchRow('SELECT * FROM user WHERE id = 42');
Zend_Registry::set('User',array_diff_key($user,array_flip(DEEC_Mail_Smtp::SECRETS)));
$mysqli=mysqli_connect('localhost','root','','suppression_audit',0,$socket);
mysqli_set_charset($mysqli, 'utf8mb4');
// The message store keeps the server's default sql_mode, as cron.php does: an empty string bound to an integer column fails there.
$storeMode=mysqli_query($mysqli,'SELECT @@SESSION.sql_mode')->fetch_row()[0];
if(!str_contains($storeMode,'STRICT_TRANS_TABLES')) { echo 'HARNESS_ERROR | 00 message store runs in strict mode | sql_mode='.$storeMode."\n"; exit(2); }
function inject($object,string $property,$value): void { if (property_exists($object,$property)) (new ReflectionProperty($object,$property))->setValue($object,$value); else $object->$property=$value; }
function freshObject(string $class) { return (new ReflectionClass($class))->newInstanceWithoutConstructor(); }
$selector=freshObject(DEEC_Emailaddress::class);
inject($selector,'connection',$mysqli);
inject($selector,'query',new DEEC_Query());
$store=freshObject(AuditMessageStore::class);
inject($store,'connection',$mysqli);
$mail=freshObject(DEEC_Email::class);
inject($mail,'connection',$mysqli);
inject($mail,'protectionConnection',$adapter->getConnection());
inject($mail,'emailaddress',$selector);
inject($mail,'emailmessage',$store);
inject($mail,'category',new class { public function getCategories(...$args) { return []; } });
inject($mail,'emailattachment',new class { public function getEmailattachments(...$args) { return []; } });
$campaign=['id'=>501,'clientid'=>7,'contactcatid'=>0,'contactsubcat'=>0,'batchsize'=>10,'unsubscribeurl'=>'https://example.invalid/campaigns/unsubscribe','emailcc'=>'','emailbcc'=>'','emailreplyto'=>'','emailsubject'=>'Fixture','emailbody'=>'Fixture'];
$emailDb=(new Contacts_Model_DbTable_Email())->setClientId(7);
function resetFixture(): void {
 global $adapter,$store;
 foreach(['email','emailmessage','contact','contactperson','config','client','campaign','permission','email_suppression','email_suppression_event'] as $table) $adapter->delete($table);
 $adapter->insert('client',['id'=>7,'parentid'=>0,'deleted'=>0]);
 $adapter->insert('campaign',['id'=>501,'clientid'=>7,'deleted'=>0]);
 foreach([100,101] as $id) $adapter->insert('contact',['id'=>$id,'contactid'=>(string)$id,'name1'=>'Fixture','clientid'=>7,'deleted'=>0]);
 $adapter->insert('config',['clientid'=>7,'smtphost'=>'smtp.example.invalid','smtpport'=>587,'smtpauth'=>0,'smtpsecure'=>'','smtpuser'=>'','smtppass'=>'','unsubscribeurl'=>'https://example.invalid/unsubscribe']);
 $store->afterInsert=null;
 \PHPMailer\PHPMailer\PHPMailer::$calls=[];
 \PHPMailer\PHPMailer\PHPMailer::$accept=true;
 \PHPMailer\PHPMailer\PHPMailer::$throwOnSend=false;
 Zend_Registry::set('Client',['id'=>7,'parentid'=>0]);
}
function addAddress(string $value='blocked@example.invalid',int $suppressed=0,int $parent=100,string $controller='contact',int $client=7,int $deleted=0): int {
 global $adapter;
 $adapter->insert('email',['module'=>'contacts','controller'=>$controller,'parentid'=>$parent,'email'=>$value,'password'=>'synthetic-token-material','suppressed'=>$suppressed,'suppressionreason'=>$suppressed?'manual':null,'clientid'=>$client,'deleted'=>$deleted]);
 $id=(int)$adapter->lastInsertId();
 if ($suppressed) (new DEEC_Emailsuppression($adapter))->suppress($client,$value,'manual');
 return $id;
}
function batch(array $overrides=[]): array { global $mail,$user,$campaign; return $mail->send($user,0,0,array_replace($campaign,$overrides)); }
function selectAddresses(int $client=7): array { global $selector; return $selector->getCampaignRecipients($client,0,false,501,[],100); }
function manual(array $params): array {
 $helper=new AuditEmailHelper();
 $_SERVER['REQUEST_METHOD']='POST';
 $_SERVER['HTTP_X_REQUESTED_WITH']='XMLHttpRequest';
 $_POST=[];
 $request=new Zend_Controller_Request_Http();
 $request->setModuleName('contacts')->setControllerName('email')->setActionName('send');
 $request->setParams($params);
 $post=$params['post']??[];
 $request->setPost($post);
 $helper->request=$request;
 return $helper->sendEmail('contacts','contact','contact');
}
function savedMessage(string $response='pending',string $module='campaigns',?int $campaignId=501, string $purpose='marketing'): int {
 $db=new Contacts_Model_DbTable_Emailmessage();
 return (int)$db->addEmailmessage(DEEC_Email::prepareMessageData(['senderclientid'=>7,'purpose'=>$purpose,'contactid'=>100,'documentid'=>0,'campaignid'=>$campaignId,'module'=>$module,'controller'=>$module==='campaigns'?'campaign':'contact','sender'=>'sender@example.invalid','recipient'=>'blocked@example.invalid','subject'=>'Fixture','body'=>'Fixture'])+[]);
}
function actualEnvelope(string $value='blocked@example.invalid'): int {
 $n=0;
 foreach(\PHPMailer\PHPMailer\PHPMailer::$calls as $call) foreach(['to','cc','bcc'] as $key) foreach($call[$key] as $address) if(strtolower(trim($address))===strtolower(trim($value))) $n++;
 return $n;
}
$results=[];
function testCase(string $name,callable $test): void {
 global $results;
 resetFixture();
 try { [$pass,$evidence]=$test(); $status=$pass?'BESTANDEN':'FEHLER'; }
 catch(Throwable $e) { $status='TEST_ERROR'; $evidence=get_class($e).': '.$e->getMessage(); }
 $results[]=[$name,$status,$evidence];
 echo $status.' | '.$name.' | '.$evidence."\n";
}
testCase('01 new campaign, suppressed TO',function() { addAddress(suppressed:1); $r=batch(); return [actualEnvelope()===0 && $r['attempted']===0,'blocked envelope count='.actualEnvelope()]; });
testCase('02 suppressed after planning before selection',function() { global $emailDb; addAddress(); $planned=count(selectAddresses()); $emailDb->suppressByEmail('blocked@example.invalid','manual'); batch(); return [$planned===1 && actualEnvelope()===0,'planned='.$planned.', blocked envelopes='.actualEnvelope()]; });
testCase('03 suppressed after batch selection before handoff',function() { global $store,$emailDb; addAddress(); $store->afterInsert=fn()=>$emailDb->suppressByEmail('blocked@example.invalid','manual'); batch(); return [actualEnvelope()===0,'blocked envelopes='.actualEnvelope()]; });
testCase('04 saved pending campaign message, manual dispatch',function() { addAddress(suppressed:1); $id=savedMessage(); manual(['messageid'=>$id]); return [actualEnvelope()===0,'blocked envelopes='.actualEnvelope()]; });
testCase('05 duplicate via actual CSV persistence method',function() {
 global $emailDb,$adapter;
 $id=addAddress(suppressed:1);
 $controller=freshObject(Contacts_ContactController::class);
 $method=new ReflectionMethod($controller,'importContactValues');
 $method->invoke($controller,$emailDb,101,'email',[' BLOCKED@EXAMPLE.INVALID '],[],[]);
 $same=$adapter->fetchAll('SELECT suppressed FROM email ORDER BY id');
 batch();
 return [count($same)===2 && (int)$same[0]['suppressed']===1 && actualEnvelope()===0,'original flag='.$same[0]['suppressed'].', duplicate flag='.$same[1]['suppressed'].', blocked envelopes='.actualEnvelope()];
});
testCase('06 mixed case and ASCII spaces',function() { addAddress(' BlOcKeD@Example.Invalid ',1); addAddress('blocked@example.invalid',0,101); batch(); return [actualEnvelope()===0,'blocked envelopes='.actualEnvelope()]; });
testCase('07 automatic retry after SMTP error then suppression',function() { global $emailDb; addAddress(); \PHPMailer\PHPMailer\PHPMailer::$accept=false; batch(); $before=count(\PHPMailer\PHPMailer\PHPMailer::$calls); \PHPMailer\PHPMailer\PHPMailer::$accept=true; $emailDb->suppressByEmail('blocked@example.invalid','manual'); batch(); return [$before===1 && count(\PHPMailer\PHPMailer\PHPMailer::$calls)===$before,'transport calls before='.$before.', after='.count(\PHPMailer\PHPMailer\PHPMailer::$calls)]; });
testCase('08 manual retry after SMTP error then suppression',function() { global $emailDb,$adapter; addAddress(); \PHPMailer\PHPMailer\PHPMailer::$accept=false; batch(); $id=(int)$adapter->fetchOne('SELECT MAX(id) FROM emailmessage'); $emailDb->suppressByEmail('blocked@example.invalid','manual'); \PHPMailer\PHPMailer\PHPMailer::$calls=[]; \PHPMailer\PHPMailer\PHPMailer::$accept=true; manual(['messageid'=>$id]); return [actualEnvelope()===0,'blocked retry envelopes='.actualEnvelope()]; });
testCase('09 unsuppressed control',function() { global $adapter; addAddress(); $r=batch(); return [actualEnvelope()===1 && $r['sent']===1,'control envelopes='.actualEnvelope().'; status='.(string)$adapter->fetchOne('SELECT deliveryresponse FROM emailmessage ORDER BY id DESC LIMIT 1')]; });
foreach(['cc','bcc'] as $field) testCase('10 campaign '.$field.' suppression',function() use($field) { addAddress(suppressed:1); addAddress('allowed@example.invalid',0,101); batch(['email'.$field=>' BLOCKED@EXAMPLE.INVALID ']); return [actualEnvelope()===0,'blocked '.$field.' envelopes='.actualEnvelope()]; });
testCase('11 suppressed row deleted, same address reimported',function() { global $emailDb; $id=addAddress(suppressed:1); $emailDb->deleteById($id); addAddress(parent:101); batch(); return [actualEnvelope()===0,'blocked envelopes='.actualEnvelope()]; });
testCase('12 suppressed row address replaced, old address reimported',function() { global $emailDb; $id=addAddress(suppressed:1); $emailDb->updateById($id,['email'=>'different@example.invalid']); addAddress(parent:101); batch(); return [actualEnvelope()===0,'original address envelopes='.actualEnvelope()]; });
testCase('13 new manual campaign message, suppressed recipient',function() { $id=addAddress(suppressed:1); manual(['campaignid'=>501,'post'=>['recipient'=>$id,'module'=>'campaigns','controller'=>'campaign','subject'=>'Fixture','body'=>'Fixture']]); return [actualEnvelope()===0,'blocked envelopes='.actualEnvelope()]; });
testCase('14 manual campaign picks unsuppressed duplicate',function() { addAddress(suppressed:1); $id=addAddress(parent:101); manual(['campaignid'=>501,'post'=>['recipient'=>$id,'module'=>'campaigns','controller'=>'campaign','subject'=>'Fixture','body'=>'Fixture']]); return [actualEnvelope()===0,'blocked envelopes='.actualEnvelope()]; });
testCase('15 selector database failure before batch',function() { global $adapter; addAddress(); $adapter->query('RENAME TABLE email TO email_unavailable'); try { try { batch(); } catch(Throwable $e) {} return [actualEnvelope()===0,'envelopes='.actualEnvelope()]; } finally { $adapter->query('RENAME TABLE email_unavailable TO email'); } });
testCase('16 suppression information unavailable after selection',function() { global $adapter,$store; addAddress(); $store->afterInsert=fn()=>$adapter->query('RENAME TABLE email_suppression TO suppression_unavailable'); try { batch(); return [actualEnvelope()===0,'envelopes without readable suppression table='.actualEnvelope()]; } finally { $adapter->query('RENAME TABLE suppression_unavailable TO email_suppression'); } });
testCase('17 unrelated tenant suppression isolated',function() { addAddress(client:8,suppressed:1); addAddress(); batch(); return [actualEnvelope()===1,'current tenant control envelopes='.actualEnvelope()]; });
testCase('18 contact-person duplicate checked across contact boundaries',function() { global $adapter; addAddress(suppressed:1); $adapter->insert('contactperson',['id'=>201,'parentid'=>101,'module'=>'contacts','controller'=>'contact','clientid'=>7,'deleted'=>0]); addAddress(parent:201,controller:'contactperson'); batch(); return [actualEnvelope()===0,'blocked envelopes='.actualEnvelope()]; });
testCase('19 row assignment preserves suppression',function() { global $emailDb; $id=addAddress(suppressed:1); $emailDb->updateById($id,['parentid'=>201,'module'=>'contacts','controller'=>'contactperson']); $row=$emailDb->getById($id); return [(int)$row['suppressed']===1,'flag after reassignment='.$row['suppressed']]; });
testCase('20 legitimate transaction, suppression is not blanket blocked',function() { addAddress(suppressed:1); $id=savedMessage(module:'shops',campaignId:null,purpose:'transaction'); manual(['messageid'=>$id]); return [actualEnvelope()===1,'transaction envelopes='.actualEnvelope()]; });
testCase('21 suppression propagates to existing variants only in tenant',function() { global $emailDb,$adapter; addAddress(); addAddress(' BLOCKED@EXAMPLE.INVALID ',parent:101); addAddress(client:8); $emailDb->suppressByEmail(' blocked@example.invalid ','manual'); $rows=$adapter->fetchAll('SELECT clientid,suppressed FROM email ORDER BY id'); return [(int)$rows[0]['suppressed']===1 && (int)$rows[1]['suppressed']===1 && (int)$rows[2]['suppressed']===0,'current flags='.$rows[0]['suppressed'].','.$rows[1]['suppressed'].'; unrelated='.$rows[2]['suppressed']]; });
testCase('22 legacy suppression with leading/trailing tabs',function() { addAddress("\tblocked@example.invalid\t",1); addAddress(parent:101); batch(); return [actualEnvelope()===0,'blocked envelopes='.actualEnvelope()]; });
testCase('23 pending manual dispatch with unavailable suppression table',function() { global $adapter; addAddress(suppressed:1); $id=savedMessage(); $adapter->query('RENAME TABLE email_suppression TO suppression_unavailable'); try { manual(['messageid'=>$id]); return [actualEnvelope()===0,'envelopes without readable suppression table='.actualEnvelope()]; } finally { $adapter->query('RENAME TABLE suppression_unavailable TO email_suppression'); } });
foreach(['cc','bcc'] as $field) testCase('24 manual campaign '.$field.' suppression',function() use($field) { addAddress(suppressed:1); $id=addAddress('allowed@example.invalid',parent:101); manual(['campaignid'=>501,'post'=>['recipient'=>$id,'module'=>'campaigns','controller'=>'campaign','subject'=>'Fixture','body'=>'Fixture',$field=>'blocked@example.invalid']]); return [actualEnvelope()===0,'blocked copy envelopes='.actualEnvelope()]; });
testCase('25 moving suppressed contact outside campaign segment keeps block',function() { global $adapter; addAddress(suppressed:1); addAddress(parent:101); $adapter->update('contact',['deleted'=>1],['id = ?'=>100]); batch(); return [actualEnvelope()===0,'blocked envelopes='.actualEnvelope()]; });
testCase('28 manual campaign unsuppressed control',function() { $id=addAddress(); $r=manual(['campaignid'=>501,'post'=>['recipient'=>$id,'module'=>'campaigns','controller'=>'campaign','subject'=>'Fixture','body'=>'Fixture']]); return [!empty($r['ok']) && actualEnvelope()===1,'envelopes='.actualEnvelope()]; });
testCase('29 historical resend unsuppressed control',function() { addAddress(); $id=savedMessage(); $r=manual(['messageid'=>$id]); return [!empty($r['ok']) && actualEnvelope()===1,'envelopes='.actualEnvelope()]; });
testCase('77 campaign batch through the cron path reaches several recipients with NULL columns',function() { global $adapter; addAddress('first@example.invalid'); addAddress('second@example.invalid',parent:101); $r=batch();
 $rows=$adapter->fetchAll("SELECT campaignid,response,feedbackid IS NULL AS feedback,cc IS NULL AS cc,bcc IS NULL AS bcc,replyto IS NULL AS replyto FROM emailmessage ORDER BY id");
 $stored=count($rows)===2 && !array_filter($rows,fn($row)=>(int)$row['campaignid']!==501 || $row['response']!=='sent' || !$row['feedback'] || !$row['cc'] || !$row['bcc'] || !$row['replyto']);
 return [$r['sent']===2 && actualEnvelope('first@example.invalid')===1 && actualEnvelope('second@example.invalid')===1 && $stored,'sent='.$r['sent'].', stored='.json_encode($rows)]; });
testCase('78 message store rejects unknown or missing columns before any SQL',function() { global $adapter,$store; $rejected=0;
 $row=DEEC_Email::prepareMessageData(['senderclientid'=>7,'contactid'=>100,'campaignid'=>501,'module'=>'campaigns','controller'=>'campaign','recipient'=>'first@example.invalid'])+['clientid'=>7];
 foreach([$row+['clientid` = 1, `x'=>1],$row+['messagesentby'=>42],[]] as $data) { try { $store->addEmailmessage($data); } catch(InvalidArgumentException $e) { $rejected++; } }
 $rows=(int)$adapter->fetchOne('SELECT COUNT(*) FROM emailmessage');
 return [$rejected===3 && $rows===0,'rejected='.$rejected.', rows='.$rows]; });
function feedbackEvent(int $id,string $type,string $recipient): void {
 $event=['notificationType'=>$type,'mail'=>['messageId'=>'fixture-provider-id','headers'=>[['name'=>'X-DEWAWI-Emailmessage-ID','value'=>(string)$id]]]];
 if($type==='Complaint') $event['complaint']=['complainedRecipients'=>[['emailAddress'=>$recipient]],'complaintFeedbackType'=>'abuse'];
 else $event['bounce']=['bounceType'=>'Permanent','bouncedRecipients'=>[['emailAddress'=>$recipient,'status'=>'5.1.1']]];
 (new ReflectionMethod(EmailDeliveryController::class,'processEvent'))->invoke(freshObject(EmailDeliveryController::class),$event,['clientid'=>7,'timezone'=>'Europe/Berlin']);
}
foreach(['Bounce','Complaint'] as $type) testCase('26 SES primary '.$type.' records suppression',function() use($type) { global $adapter; $id=addAddress(); addAddress(parent:101); $message=savedMessage(); feedbackEvent($message,$type,'blocked@example.invalid'); $flags=$adapter->fetchCol('SELECT suppressed FROM email'); return [count($flags)===2 && array_sum($flags)===2,'suppressed duplicate flags='.implode(',',$flags)]; });
testCase('27 SES complaint for campaign CC address',function() { global $adapter; $id=addAddress(); addAddress('allowed@example.invalid',parent:101); $message=savedMessage(); $adapter->update('emailmessage',['recipient'=>'allowed@example.invalid','cc'=>'blocked@example.invalid'],['id = ?'=>$message]); feedbackEvent($message,'Complaint','blocked@example.invalid'); $flag=(int)$adapter->fetchOne('SELECT suppressed FROM email WHERE id = ?',[$id]); return [$flag===1,'complaining copy recipient suppression='.$flag]; });

function rawDispatch(int $messageId, ?array $context = null, array $overrides = []): array {
 global $adapter;
 return DEEC_Email::sendMessage([], array_replace(['fromEmail'=>'sender@example.invalid','to'=>['blocked@example.invalid'],'subject'=>'Fixture','body'=>'Fixture','emailmessageId'=>$messageId],$overrides), $context ?? ['connection'=>$adapter,'clientid'=>7]);
}
// Historical compatibility fixture only; actual 005 execution is covered by the M1 catalog suite.
function historicalMigration(?PDO $connection = null): void {
 global $root,$adapter;
 require_once $root.'/install/SqlSplitter.php';
 $text=file_get_contents(BASE_PATH.'/legacy-email-block.sql');
 $text=substr($text,strpos($text,'-- BEGIN durable email suppression'));
 $queries=[]; PMA_splitSqlFile($queries,$text);
 foreach($queries as $query) if(!$query['empty']) { $statement=($connection ?? $adapter->getConnection())->query($query['query']); $statement->closeCursor(); }
}
function startSender(int $id,string $mode='normal'): array {
 global $socket,$root;
 $marker=BASE_PATH.'/sender-'.bin2hex(random_bytes(4));
 $process=proc_open([PHP_BINARY,$root.'/tests/security/fixtures/suppression-worker.php',$socket,(string)$id,$marker,$mode],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
 if(!is_resource($process)) throw new RuntimeException('Could not start concurrent sender');
 return [$process,$pipes,$marker];
}
function finishSender(array $worker): array {
 [$process,$pipes]=$worker;
 $out=stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]);
 fclose($pipes[1]); fclose($pipes[2]);
 if(proc_close($process)!==0) throw new RuntimeException('Concurrent sender failed: '.$err);
 return json_decode($out,true,512,JSON_THROW_ON_ERROR);
}
testCase('30 historical backfill includes deleted suppression and is repeatable',function() { global $adapter;
 addAddress("\tBLOCKED@EXAMPLE.INVALID\t",parent:101,deleted:1);
 $adapter->query("UPDATE email SET suppressed=1, suppressionreason='manual', suppresseddate='2026-01-01 10:00:00'");
 historicalMigration(); historicalMigration();
 $row=(new DEEC_Emailsuppression($adapter))->status(7,'blocked@example.invalid');
 return [!empty($row['active']) && (int)$adapter->fetchOne('SELECT COUNT(*) FROM email_suppression_event')===1,'one durable row/event, deleted source retained'];
});
testCase('31 explicit release survives repeated historical backfill',function() { global $adapter;
 addAddress(suppressed:1); $guard=new DEEC_Emailsuppression($adapter); $guard->release(7,'blocked@example.invalid','Verified synthetic request',42);
 // An obsolete deleted source must not resurrect a proven durable release.
 $adapter->query('UPDATE email SET suppressed=1, deleted=1'); historicalMigration(); historicalMigration();
 $row=$guard->status(7,'blocked@example.invalid');
 return [!$row['active'] && (int)$row['releasedby']===42 && (int)$adapter->fetchOne('SELECT suppressed FROM email LIMIT 1')===0,'durable release and actor preserved'];
});
testCase('32 historical block creates missing purpose and suppression tables',function() { global $adapter;
 addAddress(suppressed:1);
 foreach(['email_suppression_event','email_suppression','email_suppression_state'] as $table) $adapter->query('DROP TABLE '.$table);
 $adapter->query('ALTER TABLE emailmessage DROP COLUMN purpose');
 historicalMigration(); (new DEEC_Emailsuppression($adapter))->ready();
 return [(int)$adapter->fetchOne('SELECT COUNT(*) FROM email_suppression WHERE active=1')===1,'legacy fields imported; new structure ready'];
});
testCase('33 partial migration marker is fail closed',function() { global $adapter;
 addAddress(); $id=savedMessage(); $adapter->delete('email_suppression_state');
 try { $r=rawDispatch($id); return [!empty($r['blocked']) && actualEnvelope()===0,'no transport before completed backfill']; }
 finally { historicalMigration(); }
});
testCase('34 missing suppression table is fail closed',function() { global $adapter;
 addAddress(); $id=savedMessage(); $adapter->query('RENAME TABLE email_suppression TO suppression_unavailable');
 try { $r=rawDispatch($id); return [!empty($r['blocked']) && actualEnvelope()===0,'no transport with missing table']; }
 finally { $adapter->query('RENAME TABLE suppression_unavailable TO email_suppression'); }
});
testCase('35 incomplete suppression table is fail closed',function() { global $adapter;
 addAddress(); $id=savedMessage(); $adapter->query('ALTER TABLE email_suppression CHANGE releasedby unavailable_column INT NULL');
 try { $r=rawDispatch($id); return [!empty($r['blocked']) && actualEnvelope()===0,'no transport with missing required column']; }
 finally { $adapter->query('ALTER TABLE email_suppression CHANGE unavailable_column releasedby INT NULL'); }
});
testCase('36 unauthorized release has no effect',function() { global $emailDb,$adapter;
 addAddress(suppressed:1); $denied=false;
 try { $emailDb->unsuppressByEmail('blocked@example.invalid','Forged request','forged-token'); } catch(Throwable $e) { $denied=true; }
 return [$denied && !empty((new DEEC_Emailsuppression($adapter))->status(7,'blocked@example.invalid')['active']),'release requires permission, session and CSRF'];
});
testCase('37 authorized explicit release is audited and permits marketing',function() { global $emailDb,$adapter;
 addAddress(suppressed:1);
 Zend_Auth::getInstance()->getStorage()->write(['id'=>42]);
 $adapter->insert('permission',['userid'=>42,'clientid'=>7,'contacts'=>'{"contact":["view","edit"]}','deleted'=>0]);
 try { $emailDb->unsuppressByEmail('blocked@example.invalid','Verified synthetic request',Contacts_Model_DbTable_Email::suppressionToken()); batch(); }
 finally { Zend_Auth::getInstance()->clearIdentity(); }
 return [actualEnvelope()===1 && (int)$adapter->fetchOne("SELECT COUNT(*) FROM email_suppression_event WHERE action='release' AND createdby=42")===1,'explicit release event retained'];
});
testCase('38 ordinary autosave flags cannot release suppression',function() { global $emailDb,$adapter;
 $id=addAddress(suppressed:1); $emailDb->updateById($id,['suppressed'=>0,'suppressionreason'=>null]); batch();
 return [actualEnvelope()===0 && (int)$adapter->fetchOne('SELECT suppressed FROM email WHERE id=?',[$id])===1,'ordinary flags ignored; durable state unchanged'];
});
testCase('39 shared parent-child marketing remains blocked without approved policy',function() { global $adapter;
 addAddress(); $adapter->update('client',['parentid'=>70],['id = ?'=>7]); $blocked=false; try { batch(); } catch(RuntimeException $e) {$blocked=true;}
 return [$blocked && actualEnvelope()===0,'shared scope blocked pending a business decision'];
});
testCase('40 sender already in handoff finishes before suppression becomes effective',function() { global $adapter;
 addAddress(); $id=savedMessage(); $worker=startSender($id,'hold');
 for($i=0;$i<300 && !file_exists($worker[2]);$i++) usleep(10000);
 if(!file_exists($worker[2])) { finishSender($worker); throw new RuntimeException('Sender never reached handoff'); }
 (new DEEC_Emailsuppression($adapter))->suppress(7,'blocked@example.invalid','manual');
 $committed=microtime(true); $r=finishSender($worker); $accepted=(float)file_get_contents($worker[2].'.accepted');
 $next=rawDispatch($id);
 return [!empty($r['sent']) && $accepted<=$committed && !empty($next['blocked']) && actualEnvelope()===0,'earlier handoff ordered before committed suppression; later handoff blocked'];
});
testCase('41 suppression commits while another sender waits for address lock',function() { global $adapter;
 addAddress(); $id=savedMessage(); $db=$adapter->getConnection();
 $key=hash('sha256','suppression_audit|email|7|blocked@example.invalid');
 $stmt=$db->prepare('SELECT GET_LOCK(?, 1)');$stmt->execute([$key]);$stmt->fetchColumn();$stmt->closeCursor();
 $db->beginTransaction(); $db->exec("INSERT INTO email_suppression (clientid,email,active,reason,suppressedat,suppressedby) VALUES (7,'blocked@example.invalid',1,'manual',NOW(),42)");
 $worker=startSender($id); usleep(150000); $db->commit();
 $stmt=$db->prepare('SELECT RELEASE_LOCK(?)');$stmt->execute([$key]);$stmt->closeCursor();
 $r=finishSender($worker);
 return [!empty($r['blocked']) && !file_exists($worker[2]),'waiting sender rereads committed suppression'];
});
testCase('42 active transaction cannot use stale suppression snapshot',function() { global $adapter;
 addAddress(); $id=savedMessage(); $db=$adapter->getConnection();$db->beginTransaction();
 try { $r=rawDispatch($id); return [!empty($r['blocked']) && actualEnvelope()===0,'marketing handoff rejected inside transaction']; } finally { $db->rollBack(); }
});
foreach(['cc','bcc'] as $field) foreach(['Bounce','Complaint'] as $type) testCase('43 SES '.$type.' for '.$field.' only affects addressed recipient',function() use($field,$type) { global $adapter;
 $blocked=addAddress(); $allowed=addAddress('allowed@example.invalid',parent:101); $id=savedMessage();
 $adapter->update('emailmessage',['recipient'=>'allowed@example.invalid',$field=>'blocked@example.invalid'],['id = ?'=>$id]);
 feedbackEvent($id,$type,' BLOCKED@EXAMPLE.INVALID ');
 $flags=$adapter->fetchCol('SELECT suppressed FROM email ORDER BY id');
 return [(int)$flags[0]===1 && (int)$flags[1]===0,'affected copy suppressed; primary remains allowed'];
});
testCase('44 SES ignores unrelated recipient',function() { global $adapter;
 addAddress(); addAddress('unrelated@example.invalid',parent:101); $id=savedMessage(); feedbackEvent($id,'Complaint','unrelated@example.invalid');
 return [(int)$adapter->fetchOne('SELECT SUM(suppressed) FROM email')===0,'unaddressed recipient unchanged'];
});
foreach(['missing','contradictory','unrecognized'] as $mode) testCase('45 purpose '.$mode.' cannot bypass marketing protection',function() use($mode) { global $adapter;
 addAddress(suppressed:1); $id=savedMessage();
 $adapter->update('emailmessage',['purpose'=>$mode==='missing'?null:($mode==='contradictory'?'transaction':'forged')],['id = ?'=>$id]);
 $r=rawDispatch($id,overrides:['purpose'=>'transaction']);
 return [!empty($r['blocked']) && actualEnvelope()===0,'stored campaign context controls purpose'];
});
testCase('46 missing transport context is fail closed',function() { addAddress(); $id=savedMessage();$r=rawDispatch($id,[]);return [!empty($r['blocked']) && actualEnvelope()===0,'omitted context cannot default to transactional']; });
testCase('47 changed actual envelope is rejected',function() { addAddress();$id=savedMessage();$r=rawDispatch($id,overrides:['bcc'=>'unrecorded@example.invalid']);return [!empty($r['blocked']) && actualEnvelope()===0,'unrecorded transport recipient rejected']; });
testCase('48 blocked messages have distinct status and are not automatically retried',function() { global $adapter;
 addAddress(suppressed:1);addAddress('allowed@example.invalid',parent:101);batch(['emailcc'=>'blocked@example.invalid']);
 $row=$adapter->fetchRow('SELECT response,deliverystatus,messagesent FROM emailmessage ORDER BY id DESC LIMIT 1');
 batch();return [$row['response']==='blocked' && $row['deliverystatus']==='blocked' && $row['messagesent']===null && actualEnvelope('allowed@example.invalid')===0,'blocked status retained; subsequent batch does not retry primary'];
});
testCase('49 normalization parity and preservation of distinct addresses',function() { global $adapter;
 foreach([' BlOcKeD@Example.Invalid ',"\tblocked@example.invalid\r\n","\u{00a0}blocked@example.invalid\u{00a0}",'blocked+tag@example.invalid','block.ed@example.invalid'] as $value) {
  $php=DEEC_Emailsuppression::normalize($value);$sql=$adapter->fetchOne('SELECT '.DEEC_Emailsuppression::sqlAddress('?'),[$value]);
  if($php!==$sql) return [false,'SQL/PHP normalization differs'];
 }
 return [DEEC_Emailsuppression::normalize('blocked+tag@example.invalid')!=='blocked@example.invalid' && DEEC_Emailsuppression::normalize('block.ed@example.invalid')!=='blocked@example.invalid','case/rand whitespace normalized; plus and local dots preserved'];
});
foreach(['bad address@example.invalid','blocked@example.invalid,other@example.invalid',"blocked@examp\tle.invalid"] as $value) testCase('50 invalid marketing recipient rejected',function() use($value) { global $adapter;
 addAddress();$id=savedMessage();$adapter->update('emailmessage',['recipient'=>$value],['id = ?'=>$id]);$r=rawDispatch($id,overrides:['to'=>[$value]]);
 return [!empty($r['blocked']) && actualEnvelope()===0,'invalid recipient never reaches transport'];
});
testCase('51 pure advertising suppression preserves document recipient selection',function() { global $emailDb;
 addAddress(suppressed:1);$rows=$emailDb->getContactRecipients(100);
 return [count($rows)===1,'manual advertising suppression is not a blanket transaction block'];
});

class SuppressionTestView extends Zend_View {
 public array $catalog=[];
 public function translate($key) { return $this->catalog[$key]??$key; }
 public function Messages() { return ''; }
 public function url($params=[], $name=null, $reset=false, $encode=true) { return '/fixture'; }
 public function baseUrl($file=null) { return '/fixture'; }
}
testCase('52 duplicate UI shows durable suppression instead of stale row flag',function() { global $emailDb,$root;
 addAddress(suppressed:1);$id=addAddress(parent:101);$row=$emailDb->getById($id);
 $form=new Contacts_Form_Email();$tr=new DEEC_Translate('de_DE');$tr->loadDir('contacts',$root.'/languages/de_DE/contacts');$form->setTranslator($tr);$html=(new ReflectionMethod($form,'renderAdditionalMultiActions'))->invoke($form,$row,[]);
 file_put_contents(BASE_PATH.'/suppression-buttons.html',$html);
 return [(int)$row['suppressed']===0 && str_contains($html,'data-operation="release"') && str_contains($html,'data-csrf=') && $form->getElement('suppressed')===null,'durable status visible; autosave checkbox removed'];
});
testCase('53 blocked history UI has no success label or retry action',function() use($root) {
 $view=new SuppressionTestView();$view->setScriptPath($root.'/application/modules/contacts/views/scripts');
 $view->catalog=require $root.'/languages/en_US/default/messages.php';$view->users=[];$view->controller='email';$view->module='contacts';
 $view->emailmessages=[['id'=>400,'contactid'=>100,'recipient'=>'blocked@example.invalid','subject'=>'Fixture','body'=>'Fixture','attachment'=>'','messagesent'=>null,'messagesentby'=>0,'accesstime'=>'','response'=>'blocked','deliverystatus'=>'blocked','deliveryresponse'=>'MESSAGES_EMAIL_BLOCKED_SUPPRESSED']];
 $html=$view->render('email/index.phtml');
 return [str_contains($html,$view->catalog['MESSAGES_EMAIL_BLOCKED_SUPPRESSED']) && !str_contains($html,'resendMessage(') && !str_contains($html,'Secret internal'),'blocked explanation rendered without retry or transport details'];
});
testCase('54 campaign blocked UI has a separate label and no retry action',function() use($root) {
 require_once $root.'/application/modules/campaigns/views/helpers/Errors.php';
 $view=new SuppressionTestView();$view->catalog=array_merge(require $root.'/languages/en_US/default/messages.php',require $root.'/languages/en_US/campaigns/campaigns.php');
 $tr=new DEEC_Translate('en_US');$tr->loadDir('default',$root.'/languages/en_US/default');$tr->loadDir('campaigns',$root.'/languages/en_US/campaigns');Zend_Registry::set('DEEC_Translate',$tr);
 $row=['id'=>400,'contactid'=>100,'recipient'=>'blocked@example.invalid','response'=>'blocked','deliverystatus'=>'blocked'];
 $list=new Campaigns_Model_List_Recipients(['view'=>$view]);$list->setOptions(['emailmessages'=>[100=>[$row]]]);$html=$list->renderMessages(['id'=>100]);
 $view->campaignErrors=[$row];$errors=(new Zend_View_Helper_Errors())->setView($view)->Errors();
 return [str_contains($html,$view->catalog['MESSAGES_EMAIL_BLOCKED']) && str_contains($errors,$view->catalog['MESSAGES_EMAIL_BLOCKED']) && !str_contains($html.$errors,'resendMessage('),'campaign renderers distinguish blocked from SMTP failure'];
});
testCase('55 browser suppression messages are translated in both locales',function() use($root) {
 require_once $root.'/application/views/helpers/Messages.php';
 foreach(['de_DE','en_US'] as $locale) {
  $view=new SuppressionTestView();$view->catalog=array_merge(require $root.'/languages/'.$locale.'/default/messages.php',require $root.'/languages/'.$locale.'/default/document.php');
  $messages=(new Zend_View_Helper_Messages())->setView($view)->getTranslations();
  foreach(['MESSAGES_EMAIL_BLOCKED','MESSAGES_EMAIL_BLOCKED_SUPPRESSED','MESSAGES_EMAIL_BLOCKED_CONTEXT','MESSAGES_EMAIL_BLOCKED_SUPPRESSION_UNAVAILABLE','MESSAGES_REQUEST_METHOD_NOT_ALLOWED','MESSAGES_EMAIL_BLOCKED_RECIPIENT','MESSAGES_EMAIL_BLOCKED_SHARED','MESSAGES_EMAIL_SUPPRESSION_FAILED','CONTACTS_EMAIL_RELEASE_REASON','CONTACTS_EMAIL_SUPPRESS_CONFIRM'] as $key) if(!isset($messages[$key]) || $messages[$key]===$key || $messages[$key]==='') return [false,'missing browser message'];
 }
 return [true,'all suppression browser messages translated'];
});
testCase('56 forged browser transaction flag cannot bypass generic marketing protection',function() {
 $id=addAddress(suppressed:1);$r=manual(['contactid'=>100,'post'=>['recipient'=>$id,'module'=>'contacts','controller'=>'contact','purpose'=>'transaction','senderclientid'=>8,'subject'=>'Fixture','body'=>'Fixture']]);
 return [!empty($r['blocked']) && actualEnvelope()===0,'posted purpose and sender tenant ignored'];
});
testCase('57 child sender cannot borrow parent log tenant to bypass unresolved scope',function() { global $adapter;
 $adapter->update('client',['parentid'=>70],['id = ?'=>7]);$adapter->insert('client',['id'=>70,'parentid'=>0]);
 $adapter->insert('contact',['id'=>102,'contactid'=>'102','name1'=>'Shared fixture','clientid'=>70]);$id=addAddress(client:70,parent:102);
 Zend_Registry::set('Client',['id'=>70,'parentid'=>70,'modules'=>['contacts'=>70]]);
 $r=manual(['campaignid'=>501,'post'=>['recipient'=>$id,'module'=>'campaigns','controller'=>'campaign','subject'=>'Fixture','body'=>'Fixture']]);
 $row=$adapter->fetchRow('SELECT clientid,senderclientid FROM emailmessage ORDER BY id DESC LIMIT 1');
 return [!empty($r['blocked']) && actualEnvelope()===0 && (int)$row['clientid']===70 && (int)$row['senderclientid']===7,'sender tenant remains distinct from shared contact log tenant'];
});
testCase('58 foreign tenant cannot release another suppression',function() { global $adapter;
 addAddress(suppressed:1);$denied=false;
 try {(new Contacts_Model_DbTable_Email())->setClientId(8)->unsuppressByEmail('blocked@example.invalid','Forged cross-tenant request','forged');} catch(Throwable $e){$denied=true;}
 return [$denied && !empty((new DEEC_Emailsuppression($adapter))->status(7,'blocked@example.invalid')['active']),'cross-tenant release denied'];
});
testCase('59 incomplete unique key is fail closed',function() { global $adapter;
 addAddress();$id=savedMessage();$adapter->query('ALTER TABLE email_suppression DROP PRIMARY KEY');
 try {$r=rawDispatch($id);return [!empty($r['blocked']) && actualEnvelope()===0,'missing uniqueness guarantee rejected'];}
 finally {$adapter->query('ALTER TABLE email_suppression ADD PRIMARY KEY (clientid,email)');}
});
testCase('60 inconsistent released state is fail closed',function() { global $adapter;
 addAddress(suppressed:1);$id=savedMessage();$adapter->query('UPDATE email_suppression SET active=0');$r=rawDispatch($id);
 return [!empty($r['blocked']) && actualEnvelope()===0,'release without actor, date and reason rejected'];
});
testCase('61 suppression event failure rolls back durable state and compatibility flags',function() { global $adapter;
 addAddress();$adapter->query('ALTER TABLE email_suppression_event ADD CONSTRAINT suppression_fixture_failure CHECK (createdby < 0)');$failed=false;
 try {(new DEEC_Emailsuppression($adapter))->suppress(7,'blocked@example.invalid','manual',42);}catch(Throwable $e){$failed=true;}
 finally {$adapter->query('ALTER TABLE email_suppression_event DROP CONSTRAINT suppression_fixture_failure');}
 return [$failed && (int)$adapter->fetchOne('SELECT COUNT(*) FROM email_suppression')===0 && (int)$adapter->fetchOne('SELECT SUM(suppressed) FROM email')===0,'failed audit write cannot leave unaudited suppression state'];
});

testCase('62 full fresh schema and migrated suppression structures agree',function() use($root,$socket) { global $adapter;
 $base=$adapter->getConnection();$base->exec('CREATE DATABASE suppression_full_fresh');
 $fresh=new PDO('mysql:unix_socket='.$socket.';dbname=suppression_full_fresh','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 require_once $root.'/install/SqlSplitter.php';$queries=[];PMA_splitSqlFile($queries,file_get_contents($root.'/install/config/structure.sql'));
 foreach($queries as $query) if(!$query['empty']) {$stmt=$fresh->query($query['query']);$stmt->closeCursor();}
 (new DEEC_Emailsuppression($fresh))->ready();
 foreach(['email_suppression','email_suppression_event','email_suppression_state'] as $table) {
  $a=$fresh->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_ASSOC)['Create Table'];$b=$adapter->fetchRow('SHOW CREATE TABLE '.$table)['Create Table'];
  if(preg_replace('/ AUTO_INCREMENT=\d+/','',$a)!==preg_replace('/ AUTO_INCREMENT=\d+/','',$b)) return [false,'fresh/migrated definitions differ: '.$table];
 }
 return [true,'full fresh schema loads; suppression definitions match upgrade'];
});
testCase('63 actual published 1.1.7 email schema upgrades safely',function() use($socket) { global $adapter;
 $adapter->query('CREATE DATABASE suppression_legacy_117');$legacy=new PDO('mysql:unix_socket='.$socket.';dbname=suppression_legacy_117','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $schema=file_get_contents(BASE_PATH.'/structure-1.1.7.sql');
 foreach(['email','emailmessage'] as $table) {preg_match('/CREATE TABLE IF NOT EXISTS `'.$table.'` .*?;/s',$schema,$m);$legacy->exec($m[0]);}
 $stmt=$legacy->prepare("INSERT INTO email (parentid,email,password,clientid,suppressed,suppressionreason,deleted) VALUES (1,?,'fixture',7,1,'manual',1)");$stmt->execute(["\tBLOCKED@EXAMPLE.INVALID\t"]);
 historicalMigration($legacy);historicalMigration($legacy);(new DEEC_Emailsuppression($legacy))->ready();
 $row=(new DEEC_Emailsuppression($legacy))->status(7,'blocked@example.invalid');
 return [!empty($row['active']) && (int)$legacy->query('SELECT COUNT(*) FROM email_suppression')->fetchColumn()===1,'published legacy columns migrated, normalized and repeatable'];
});
testCase('64 failed backfill cannot retain readiness marker',function() {global $adapter;
 addAddress();$id=savedMessage();$adapter->query('ALTER TABLE email_suppression CHANGE reason unavailable_reason VARCHAR(32) NOT NULL');$failed=false;
 try {historicalMigration();}catch(Throwable $e){$failed=true;}
 $r=rawDispatch($id);$missing=(int)$adapter->fetchOne('SELECT COUNT(*) FROM email_suppression_state')===0;
 $adapter->query('ALTER TABLE email_suppression CHANGE unavailable_reason reason VARCHAR(32) NOT NULL');historicalMigration();
 return [$failed && $missing && !empty($r['blocked']) && actualEnvelope()===0,'failed migration leaves marketing blocked until repaired'];
});
testCase('65 reassigned address stays suppressed for marketing while transactions remain eligible',function() {global $adapter,$emailDb;
 $id=addAddress(suppressed:1);$adapter->insert('contactperson',['id'=>201,'parentid'=>101,'module'=>'contacts','controller'=>'contact','clientid'=>7]);$emailDb->updateById($id,['parentid'=>201,'controller'=>'contactperson']);
 batch();$rows=$emailDb->getContactRecipients(101);
 return [actualEnvelope()===0 && count($rows)===1,'persistent marketing suppression and transactional selection remain distinct'];
});

testCase('66 unnormalized international legacy suppression blocks migration readiness',function() {global $adapter;
 $adapter->insert('email',['parentid'=>100,'module'=>'contacts','controller'=>'contact','email'=>'blocked@bücher.example','password'=>'fixture','clientid'=>7,'suppressed'=>1,'deleted'=>1]);
 historicalMigration();$missing=(int)$adapter->fetchOne('SELECT COUNT(*) FROM email_suppression_state')===0;$id=savedMessage();$r=rawDispatch($id);
 $adapter->delete('email_suppression');$adapter->delete('email');historicalMigration();
 return [$missing && !empty($r['blocked']) && actualEnvelope()===0,'unknown legacy representation cannot permit an ASCII/IDN alias bypass'];
});

testCase('67 signed unsubscribe still works after contact email soft deletion',function() use($root) {global $adapter;
 require_once $root.'/application/modules/campaigns/controllers/UnsubscribeController.php';
 $id=addAddress(deleted:1);$request=new Zend_Controller_Request_Http();$_SERVER['REQUEST_METHOD']='POST';
 $request->setParams(['id'=>$id,'token'=>hash('sha256',$id.'|7|synthetic-token-material')]);
 $controller=freshObject(Campaigns_UnsubscribeController::class);inject($controller,'_request',$request);$controller->view=new stdClass();$controller->indexAction();
 return [!empty($controller->view->unsubscribed) && !empty((new DEEC_Emailsuppression($adapter))->status(7,'blocked@example.invalid')['active']),'valid signed link persists suppression despite deleted contact row'];
});
testCase('68 malformed campaign CC is rejected instead of silently repaired',function() {
 $id=addAddress();$r=manual(['campaignid'=>501,'post'=>['recipient'=>$id,'module'=>'campaigns','controller'=>'campaign','cc'=>'blo cked@example.invalid','subject'=>'Fixture','body'=>'Fixture']]);
 return [!empty($r['blocked']) && count(\PHPMailer\PHPMailer\PHPMailer::$calls)===0,'invalid internal whitespace is not removed to create a different recipient'];
});

testCase('69 SMTP exception stays a transport failure instead of a suppression block',function() {global $adapter;
 addAddress();\PHPMailer\PHPMailer\PHPMailer::$throwOnSend=true;batch();
 $row=$adapter->fetchRow('SELECT response,deliverystatus FROM emailmessage ORDER BY id DESC LIMIT 1');
 return [$row['deliverystatus']==='failed' && $row['response']!=='blocked' && actualEnvelope()===1,'transport exception remains retryable failure'];
});
testCase('70 contact and shop writers mirror durable suppression without releasing it',function() {global $adapter,$emailDb;
 addAddress(suppressed:1);$id=$emailDb->createForParent(101,'contacts','contact',['email'=>"\tBLOCKED@EXAMPLE.INVALID\t",'password'=>'fixture','suppressed'=>0]);
 Zend_Registry::set('SiteContext',new DEEC_Site_Context(['id'=>41,'clientid'=>7]));
 $shopId=(new Shops_Model_DbTable_Email())->addEmail(['parentid'=>101,'module'=>'contacts','controller'=>'contact','email'=>'blocked@example.invalid','password'=>'fixture','suppressed'=>0]);
 $flags=$adapter->fetchCol('SELECT suppressed FROM email WHERE id IN (?,?)',[$id,$shopId]);
 return [count($flags)===2 && array_sum($flags)===2,'both writers preserve effective durable state'];
});

testCase('71 incompatible suppression address width fails closed',function() {global $adapter;
 addAddress();$id=savedMessage();$adapter->query('ALTER TABLE email_suppression MODIFY email VARCHAR(8) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
 try {$r=rawDispatch($id);$failed=false;try {(new DEEC_Emailsuppression($adapter))->suppress(7,'blocked@example.invalid','manual');}catch(Throwable $e){$failed=true;}return [!empty($r['blocked']) && $failed && actualEnvelope()===0,'narrow schema cannot silently truncate and lose a suppression'];}
 finally {$adapter->query('ALTER TABLE email_suppression MODIFY email VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');}
});
testCase('72 suppression lookup uses composite primary index',function() {global $adapter;
 addAddress(suppressed:1);$plan=$adapter->fetchRow("EXPLAIN SELECT * FROM email_suppression WHERE clientid=7 AND email='blocked@example.invalid'");
 return [$plan['key']==='PRIMARY' && (int)$plan['rows']<=1,'indexed lookup visits at most one suppression row'];
});

testCase('73 continued SQL execution after a backfill error cannot mark migration complete',function() {global $adapter;
 addAddress();$id=savedMessage();$adapter->query("UPDATE email SET suppressed=1, suppressionreason='manual'");
 $adapter->query('ALTER TABLE email_suppression_event ADD CONSTRAINT suppression_fixture_failure CHECK (createdby < 0)');$failed=false;
 try {historicalMigration();}catch(Throwable $e){$failed=true;}
 try {
  $text=file_get_contents(BASE_PATH.'/legacy-email-block.sql');$text=substr($text,strpos($text,'UPDATE `email` e'));
  $queries=[];PMA_splitSqlFile($queries,$text);foreach($queries as $query) if(!$query['empty']) {$stmt=$adapter->getConnection()->query($query['query']);$stmt->closeCursor();}
  $missing=(int)$adapter->fetchOne('SELECT COUNT(*) FROM email_suppression_state')===0;$r=rawDispatch($id);
 } finally {$adapter->query('ALTER TABLE email_suppression_event DROP CONSTRAINT suppression_fixture_failure');historicalMigration();}
 return [$failed && $missing && !empty($r['blocked']) && actualEnvelope()===0,'missing audit evidence prevents false readiness even if a SQL client continues'];
});
testCase('74 release fields alone cannot replace an explicit release audit event',function() {global $adapter;
 addAddress(suppressed:1);$id=savedMessage();$adapter->query("UPDATE email_suppression SET active=0,releasedat=NOW(),releasedby=42,releasereason='Unproven release'");$r=rawDispatch($id);
 return [!empty($r['blocked']) && actualEnvelope()===0,'unproven historical release remains blocked'];
});

testCase('75 missing sender context cannot default to a transactional bypass',function() {global $adapter;
 addAddress(suppressed:1);$id=savedMessage(module:'shops',campaignId:null,purpose:'transaction');$adapter->update('emailmessage',['senderclientid'=>null],['id = ?'=>$id]);$r=rawDispatch($id);
 return [!empty($r['blocked']) && actualEnvelope()===0,'missing sender metadata rejected despite transaction flag'];
});

testCase('76 fresh schema marker cannot bypass an incomplete legacy backfill',function() use($root) {global $adapter;
 addAddress();$adapter->query('UPDATE email SET suppressed=1');$adapter->delete('email_suppression_state');
 $schema=file_get_contents($root.'/install/config/structure.sql');preg_match('/INSERT INTO `email_suppression_state`.*?;/s',$schema,$seed);$adapter->query($seed[0]);
 $missing=(int)$adapter->fetchOne('SELECT COUNT(*) FROM email_suppression_state')===0;historicalMigration();
 return [$missing,'fresh-install seed cannot declare a legacy database ready'];
});

foreach (['invoice', 'reminder'] as $document) {
 foreach ([false, true] as $shared) {
 testCase('document '.$document.($shared ? ' shared parent contacts' : ' own contacts'), function() use($document, $shared) { global $adapter, $user;
  $storage = $shared ? 70 : 7;
  $adapter->delete($document);
  $adapter->insert($document, ['id'=>59663, 'contactid'=>100, 'clientid'=>7, 'deleted'=>0]);
  $adapter->insert('permission', ['userid'=>42, 'clientid'=>7, 'sales'=>json_encode([$document=>['view','add']]), 'deleted'=>0]);
  if ($shared) {
   $adapter->insert('client', ['id'=>70, 'parentid'=>0, 'deleted'=>0]);
   $adapter->update('client', ['parentid'=>70], ['id = ?'=>7]);
   $adapter->update('contact', ['clientid'=>70], ['id = ?'=>100]);
  }
  Zend_Registry::set('Client', ['id'=>$storage, 'parentid'=>$shared ? 70 : 0, 'modules'=>['contacts'=>$storage,'sales'=>7]]);
  $recipient=addAddress(client:$storage, suppressed:1);
  $body="<p>Invoice fixture</p>\r\n<p>[SIGNATURE]</p>";
  $r=manual(['documentid'=>59663, 'post'=>['recipient'=>$recipient, 'module'=>'sales', 'controller'=>$document, 'cc'=>'cc@example.invalid', 'bcc'=>'bcc@example.invalid', 'subject'=>' Fixture ', 'body'=>$body]]);
  $stored=$adapter->fetchRow('SELECT * FROM emailmessage ORDER BY id DESC LIMIT 1');
  $call=\PHPMailer\PHPMailer\PHPMailer::$calls[0] ?? [];
  return [!empty($r['ok']) && count(\PHPMailer\PHPMailer\PHPMailer::$calls)===1 && $stored['purpose']==='transaction' && (int)$stored['senderclientid']===7 && (int)$stored['clientid']===$storage && $stored['module']==='sales' && $stored['controller']===$document && (int)$stored['documentid']===59663 && $stored['subject']==='Fixture' && $stored['body']===str_replace('[SIGNATURE]', $user['emailsignature'], $body) && $call===['to'=>[$stored['recipient']], 'cc'=>[$stored['cc']], 'bcc'=>[$stored['bcc']]] && $stored['deliverystatus']==='accepted', 'verified document, sender/storage tenants, persisted content and TO/CC/BCC; manual advertising block retained'];
 });
 }
 foreach (['permission', 'foreign', 'deleted', 'missing'] as $invalid) testCase('document '.$document.' rejects '.$invalid, function() use($document, $invalid) { global $adapter;
  $adapter->delete($document);
  if ($invalid!=='missing') $adapter->insert($document, ['id'=>59663, 'contactid'=>100, 'clientid'=>$invalid==='foreign'?8:7, 'deleted'=>$invalid==='deleted'?1:0]);
  $adapter->insert('permission', ['userid'=>42, 'clientid'=>7, 'sales'=>json_encode([$document=>$invalid==='permission'?['view']:['view','add']]), 'deleted'=>0]);
  $recipient=addAddress(); $denied=false;
  try { manual(['documentid'=>59663, 'post'=>['recipient'=>$recipient, 'module'=>'sales', 'controller'=>$document, 'subject'=>'Fixture', 'body'=>'Fixture']]); } catch (RuntimeException $e) { $denied=true; }
  return [$denied && actualEnvelope()===0 && (int)$adapter->fetchOne('SELECT COUNT(*) FROM emailmessage')===0, 'invalid document cannot create or hand off a message'];
 });
}
testCase('technical suppression failure is distinct from advertising suppression', function() { global $adapter;
 addAddress(); $id=savedMessage(); $adapter->query('RENAME TABLE email_suppression TO suppression_unavailable');
 try { $r=rawDispatch($id); return [($r['error']??'')==='MESSAGES_EMAIL_BLOCKED_SUPPRESSION_UNAVAILABLE' && actualEnvelope()===0, 'technical lookup failure receives a distinct safe message']; }
 finally { $adapter->query('RENAME TABLE suppression_unavailable TO email_suppression'); }
});
file_put_contents(BASE_PATH.'/results.json',json_encode($results,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
$counts=array_count_values(array_column($results,1));
echo 'TOTAL '.count($results).' | '.json_encode($counts)."\n";
// Exit 1 exposes known suppression defects; exit 2 indicates a broken test harness.
exit(isset($counts['TEST_ERROR']) ? 2 : (isset($counts['FEHLER']) ? 1 : 0));
