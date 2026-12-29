<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/api/known-contacts-lib.php';
function assertTrue(bool $c,string $m):void{if(!$c){fwrite(STDERR,"FAIL: $m\n");exit(1);}}
function expectStatus(callable $fn,int $s,string $m):array{try{$fn();}catch(HogcareKnownContactsException $e){assertTrue($e->status===$s,"$m {$e->status}");return $e->extra;}assertTrue(false,"$m keine Exception");return[];}
if(!in_array('sqlite',PDO::getAvailableDrivers(),true)){echo "known contacts ok (skipped)\n";exit(0);}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
foreach([
'CREATE TABLE tenants(id INTEGER PRIMARY KEY)','CREATE TABLE users(id INTEGER PRIMARY KEY,is_active INTEGER)',
'CREATE TABLE tenant_memberships(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,is_active INTEGER,offboarded_at TEXT,offboard_label TEXT)',
'CREATE TABLE membership_roles(membership_id INTEGER,role_key TEXT)',
'CREATE TABLE audit_events(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER,actor_user_id INTEGER,action TEXT,event_type TEXT,entity_type TEXT,entity_id TEXT,metadata TEXT)',
'CREATE TABLE known_contacts(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER,name TEXT,street TEXT,postal_code TEXT,city TEXT,phone TEXT,mobile TEXT,email TEXT,relationship TEXT,note TEXT)',
] as $sql)$db->exec($sql);
$db->exec("INSERT INTO tenants VALUES(1),(2)");
$roles=[1=>'stationspersonal',2=>'labor',3=>'innenpaeppler',4=>'tierarzt',5=>'stationsleitung'];
foreach($roles as $id=>$role){$db->exec("INSERT INTO users VALUES($id,1)");$db->exec("INSERT INTO tenant_memberships VALUES($id,1,$id,1,NULL,NULL)");$db->exec("INSERT INTO membership_roles VALUES($id,'$role')");}
$db->exec("INSERT INTO users VALUES(9,1)");$db->exec("INSERT INTO tenant_memberships VALUES(9,2,9,1,NULL,NULL)");$db->exec("INSERT INTO membership_roles VALUES(9,'admin')");
$actor=hogcare_known_contacts_actor($db,1,1);
hogcare_known_contacts_actor($db,5,1);
foreach([2,3,4] as $id)expectStatus(fn()=>hogcare_known_contacts_actor($db,$id,1),403,'labor 403');
expectStatus(fn()=>hogcare_known_contacts_actor($db,1,2),404,'cross-tenant 404');
$a=hogcare_known_contacts_create($db,$actor,['contact'=>['name'=>'Demo Kontakt','city'=>'Demo-Ort','email'=>'demo@example.org']])['contact'];
$b=hogcare_known_contacts_create($db,$actor,['contact'=>['name'=>'Demo Kontakt','city'=>'Anderer Ort','email'=>'demo2@example.org']])['contact'];
assertTrue($a['knownContactId']!==$b['knownContactId'],'gleichnamige getrennt');
$found=hogcare_known_contacts_search($db,$actor,'Demo Kontakt')['contacts'];
assertTrue(count($found)===2,'suche gleichnamige');
assertTrue(count(hogcare_known_contacts_search($db,$actor,'demo@example')['contacts'])===1,'suche email');
$extra=expectStatus(fn()=>hogcare_known_contacts_create($db,$actor,['contact'=>['name'=>'demo kontakt','email'=>'DEMO@example.org']]),409,'duplikat 409');
assertTrue(count($extra['duplicates'])===1,'duplikat kandidat');
hogcare_known_contacts_create($db,$actor,['contact'=>['name'=>'Demo Kontakt','email'=>'demo@example.org'],'confirmDuplicate'=>true]);
assertTrue((int)$db->query('SELECT COUNT(*) FROM known_contacts')->fetchColumn()===3,'confirm duplicate');
$audit=$db->query('SELECT metadata FROM audit_events')->fetchAll(PDO::FETCH_COLUMN);
assertTrue(!str_contains(implode(' ',$audit),'demo@example'),'audit ohne PII');
echo "known contacts tests ok\n";

// Preview erneut
