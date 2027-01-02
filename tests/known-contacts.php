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
'CREATE TABLE cases(id INTEGER PRIMARY KEY,tenant_id INTEGER,status TEXT,contact_payload_state INTEGER DEFAULT 0)',
'CREATE TABLE case_assignments(id INTEGER PRIMARY KEY,tenant_id INTEGER,case_id INTEGER,membership_id INTEGER,ended_at TEXT)',
'CREATE TABLE case_contact_details(tenant_id INTEGER,case_id INTEGER,name TEXT,street TEXT,postal_code TEXT,city TEXT,phone TEXT,mobile TEXT,email TEXT,relationship TEXT,note TEXT,intake_payload_hash TEXT,known_contact_id INTEGER)',
'CREATE TABLE case_person_details(tenant_id INTEGER,case_id INTEGER,person_role TEXT,name TEXT,street TEXT,postal_code TEXT,city TEXT,phone TEXT,mobile TEXT,email TEXT,relationship TEXT,note TEXT,known_contact_id INTEGER)',
] as $sql)$db->exec($sql);
$db->exec("INSERT INTO tenants VALUES(1),(2)");
$roles=[1=>'stationspersonal',2=>'labor',3=>'innenpaeppler',4=>'tierarzt',5=>'stationsleitung'];
foreach($roles as $id=>$role){$db->exec("INSERT INTO users VALUES($id,1)");$db->exec("INSERT INTO tenant_memberships VALUES($id,1,$id,1,NULL,NULL)");$db->exec("INSERT INTO membership_roles VALUES($id,'$role')");}
$db->exec("INSERT INTO users VALUES(9,1)");$db->exec("INSERT INTO tenant_memberships VALUES(9,2,9,1,NULL,NULL)");$db->exec("INSERT INTO membership_roles VALUES(9,'admin')");
$actor=hogcare_known_contacts_actor($db,1,1);
hogcare_known_contacts_actor($db,5,1);
foreach([2,3,4] as $id)expectStatus(fn()=>hogcare_known_contacts_actor($db,$id,1),403,'labor 403');
expectStatus(fn()=>hogcare_known_contacts_actor($db,1,2),404,'cross-tenant 404');
// Deaktivierter Nutzer mit aktiver Mitgliedschaft: keine Kontakt-PII.
$db->exec("INSERT INTO users VALUES(6,0)");$db->exec("INSERT INTO tenant_memberships VALUES(6,1,6,1,NULL,NULL)");$db->exec("INSERT INTO membership_roles VALUES(6,'stationspersonal')");
expectStatus(fn()=>hogcare_known_contacts_actor($db,6,1),404,'deaktivierter nutzer 404');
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

// Exakter Fingerprint: Retry ohne E-Mail/Telefon ist Duplikat-Kandidat.
$onlyName=hogcare_known_contacts_create($db,$actor,['contact'=>['name'=>'Nur Name Demo','note'=>'Demo-Notiz']])['contact'];
$extra=expectStatus(fn()=>hogcare_known_contacts_create($db,$actor,['contact'=>['name'=>' nur name demo ','note'=>'Demo-Notiz']]),409,'fingerprint duplikat 409');
assertTrue(count($extra['duplicates'])===1,'fingerprint kandidat');
// Duplikat-Pruefung nicht auf erste 500 begrenzt.
for($i=0;$i<501;$i++)$db->exec("INSERT INTO known_contacts(tenant_id,name,email) VALUES(1,'Fueller $i','fueller$i@example.org')");
$extra=expectStatus(fn()=>hogcare_known_contacts_create($db,$actor,['contact'=>['name'=>'Fueller 500','email'=>'FUELLER500@example.org']]),409,'duplikat hinter 500');
assertTrue(count($extra['duplicates'])>=1,'duplikat hinter 500 kandidat');
// Kandidaten-Eingrenzung in SQL darf keine Regel verlieren:
// formatierte Telefonnummer und Nur-Notiz-Fingerprint bleiben Treffer.
hogcare_known_contacts_create($db,$actor,['contact'=>['name'=>'Telefon Demo','phone'=>'030 / 123 456']]);
$extra=expectStatus(fn()=>hogcare_known_contacts_create($db,$actor,['contact'=>['name'=>'Andere Person','mobile'=>'030123456']]),409,'telefon-format duplikat 409');
assertTrue(count($extra['duplicates'])>=1,'telefon-format kandidat');
hogcare_known_contacts_create($db,$actor,['contact'=>['note'=>'Nur Notiz Demo']]);
$extra=expectStatus(fn()=>hogcare_known_contacts_create($db,$actor,['contact'=>['note'=>' nur notiz demo ']]),409,'nur-notiz fingerprint 409');
assertTrue(count($extra['duplicates'])>=1,'nur-notiz kandidat');
// Fallgebundener Leseweg: zugewiesener Paeppler nur verknuepfte Kontakte.
$db->exec("INSERT INTO cases VALUES(1,1,'aktiv',0),(2,1,'aktiv',0)");
$db->exec("INSERT INTO case_assignments VALUES(1,1,1,3,NULL)");
$db->prepare('INSERT INTO case_contact_details(tenant_id,case_id,name,city,email,known_contact_id) VALUES(1,1,?,?,?,?)')
  ->execute([$a['name'],$a['city'],$a['email'],$a['knownContactId']]);
$linked=hogcare_known_contacts_for_case($db,3,1,1)['contacts'];
assertTrue(count($linked)===1&&$linked[0]['knownContactId']===$a['knownContactId'],'paeppler nur fallgebunden');
// q gilt auch fallgebunden (Name/Telefon/E-Mail/Ort wie Tenant-Suche):
// zweiter verknuepfter Kontakt, Suche muss ihn bzw. a herausfiltern.
$db->prepare('UPDATE known_contacts SET phone=? WHERE id=?')->execute(['0123 456789',$a['knownContactId']]);
$c=hogcare_known_contacts_create($db,$actor,['contact'=>['name'=>'Demo Zweite','city'=>'Zweiter Ort','email'=>'zweite@example.org']])['contact'];
$db->prepare('INSERT INTO case_person_details(tenant_id,case_id,person_role,name,city,email,known_contact_id) VALUES(1,1,?,?,?,?,?)')
  ->execute(['contact',$c['name'],$c['city'],$c['email'],$c['knownContactId']]);
assertTrue(count(hogcare_known_contacts_for_case($db,3,1,1)['contacts'])===2,'paeppler beide verknuepft');
$byCity=hogcare_known_contacts_for_case($db,3,1,1,'Demo-Ort')['contacts'];
assertTrue(count($byCity)===1&&$byCity[0]['knownContactId']===$a['knownContactId'],'fallgebunden q ort');
$byMail=hogcare_known_contacts_for_case($db,3,1,1,'zweite@example')['contacts'];
assertTrue(count($byMail)===1&&$byMail[0]['knownContactId']===$c['knownContactId'],'fallgebunden q email');
$byPhone=hogcare_known_contacts_for_case($db,3,1,1,'456789')['contacts'];
assertTrue(count($byPhone)===1&&$byPhone[0]['knownContactId']===$a['knownContactId'],'fallgebunden q telefon');
assertTrue(count(hogcare_known_contacts_for_case($db,3,1,1,'Demo')['contacts'])===2,'fallgebunden q name');
assertTrue(hogcare_known_contacts_for_case($db,3,1,1,'gibtsnicht')['contacts']===[],'fallgebunden q ohne treffer');
assertTrue(hogcare_known_contacts_for_case($db,3,1,1,'%')['contacts']===[],'fallgebunden q wildcard escaped');
expectStatus(fn()=>hogcare_known_contacts_for_case($db,3,1,1,str_repeat('x',101)),422,'fallgebunden q zu lang');
// Scope mit caseId: finder.view (Station) bekommt Tenant-Suche inkl.
// nicht verknuepfter Kontakte, Paeppler bleibt fallgebunden.
$stationScoped=hogcare_known_contacts_search_scoped($db,1,1,1,'Nur Name Demo')['contacts'];
assertTrue(count($stationScoped)===1&&$stationScoped[0]['knownContactId']===$onlyName['knownContactId'],'station fallakte tenant-suche unverknuepft');
assertTrue(count(hogcare_known_contacts_search_scoped($db,5,1,1,'Demo Kontakt')['contacts'])>=2,'stationsleitung fallakte tenant-suche');
$paepplerScoped=hogcare_known_contacts_search_scoped($db,3,1,1,'Nur Name Demo')['contacts'];
assertTrue($paepplerScoped===[],'paeppler fallakte kein unverknuepfter kontakt');
assertTrue(count(hogcare_known_contacts_search_scoped($db,3,1,1,'Demo-Ort')['contacts'])===1,'paeppler fallakte q');
expectStatus(fn()=>hogcare_known_contacts_search_scoped($db,2,1,1,''),404,'labor fallakte 404');
expectStatus(fn()=>hogcare_known_contacts_search_scoped($db,4,1,1,''),404,'tierarzt fallakte 404');
expectStatus(fn()=>hogcare_known_contacts_search_scoped($db,3,1,2,''),404,'paeppler fremder fall scoped 404');
expectStatus(fn()=>hogcare_known_contacts_search_scoped($db,1,1,999,''),404,'station unbekannter fall 404');
expectStatus(fn()=>hogcare_known_contacts_search_scoped($db,1,2,1,''),404,'station cross-tenant scoped 404');
expectStatus(fn()=>hogcare_known_contacts_search_scoped($db,2,1,null,''),403,'labor ohne fall 403');
assertTrue(count(hogcare_known_contacts_search_scoped($db,1,1,null,'Demo Kontakt')['contacts'])>=2,'station ohne fall tenant-suche');
expectStatus(fn()=>hogcare_known_contacts_for_case($db,3,1,2),404,'paeppler fremder fall 404');
expectStatus(fn()=>hogcare_known_contacts_for_case($db,2,1,1),404,'labor fallgebunden 404');
expectStatus(fn()=>hogcare_known_contacts_for_case($db,4,1,1),404,'tierarzt fallgebunden 404');
expectStatus(fn()=>hogcare_known_contacts_for_case($db,3,2,1),404,'paeppler cross-tenant 404');
// #261: Paeppler aendern die Kontaktperson gar nicht mehr (403),
// weder mit fremder noch mit bestehender Referenz; Station darf.
$snapshotB=['name'=>$b['name'],'street'=>null,'postalCode'=>null,'city'=>$b['city'],'phone'=>null,'mobile'=>null,'email'=>$b['email'],'relationship'=>null,'note'=>null,'knownContactId'=>$b['knownContactId']];
try{ hogcare_case_contact_save($db,1,3,['innenpaeppler'],3,1,$snapshotB);
  assertTrue(false,'paeppler fremde referenz'); }
catch(RuntimeException $e){ assertTrue($e->getMessage()==='contact_forbidden','paeppler fremde referenz 403'); }
$snapshotA=['name'=>$a['name'],'street'=>null,'postalCode'=>null,'city'=>$a['city'],'phone'=>'0123 456789','mobile'=>null,'email'=>$a['email'],'relationship'=>null,'note'=>null,'knownContactId'=>$a['knownContactId']];
try{ hogcare_case_contact_save($db,1,3,['innenpaeppler'],3,1,$snapshotA);
  assertTrue(false,'paeppler bestehende referenz'); }
catch(RuntimeException $e){ assertTrue($e->getMessage()==='contact_forbidden','paeppler bestehende referenz 403'); }
$saved=hogcare_case_contact_save($db,1,1,['stationspersonal'],1,1,$snapshotA);
assertTrue(($saved['knownContactId']??null)===$a['knownContactId'],'station bestehende referenz bleibt');
echo "known contacts tests ok\n";

// Preview erneut
