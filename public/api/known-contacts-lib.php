<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/case-contacts-lib.php';
final class HogcareKnownContactsException extends RuntimeException {
 public function __construct(string $m, public readonly int $status, public readonly array $extra=[]) { parent::__construct($m); }
}
function hogcare_known_contacts_actor(PDO $db,int $userId,int $tenantId): array {
 $stmt=$db->prepare('SELECT id FROM tenant_memberships WHERE tenant_id=? AND user_id=? AND is_active=1 AND offboarded_at IS NULL AND offboard_label IS NULL');
 $stmt->execute([$tenantId,$userId]); $id=$stmt->fetchColumn();
 if($id===false) throw new HogcareKnownContactsException('Verein nicht gefunden.',404);
 $roles=hogcare_membership_roles($db,(int)$id);
 // Nur finder.view (Admin/Stationsleitung/-personal); Labor/Päppler/Tierarzt nie Liste/Suche.
 if(!array_filter($roles,fn($r)=>hogcare_role_can($r,'finder.view')))
   throw new HogcareKnownContactsException('Dafür fehlt die Berechtigung.',403);
 return ['userId'=>$userId,'tenantId'=>$tenantId,'membershipId'=>(int)$id,'roles'=>$roles];
}
function hogcare_known_contact_dto(array $r): array {
 $c=['knownContactId'=>(int)$r['id']];
 foreach(HOGCARE_CASE_CONTACT_FIELDS as $k=>[$col]) $c[$k]=$r[$col]===null?null:(string)$r[$col];
 return $c;
}
function hogcare_known_contacts_search(PDO $db,array $actor,string $q): array {
 $q=trim($q); if(mb_strlen($q)>100) throw new HogcareKnownContactsException('Suche ist zu lang.',422);
 $sql='SELECT * FROM known_contacts WHERE tenant_id=?'; $p=[$actor['tenantId']];
 if($q!==''){ $like='%'.strtr($q,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
  $sql.=" AND (name LIKE ? ESCAPE '!' OR phone LIKE ? ESCAPE '!' OR mobile LIKE ? ESCAPE '!' OR email LIKE ? ESCAPE '!' OR city LIKE ? ESCAPE '!')";
  array_push($p,$like,$like,$like,$like,$like); }
 $sql.=' ORDER BY name IS NULL, name, id LIMIT 50';
 $stmt=$db->prepare($sql); $stmt->execute($p);
 return ['contacts'=>array_map('hogcare_known_contact_dto',$stmt->fetchAll(PDO::FETCH_ASSOC))];
}
function hogcare_known_contacts_duplicates(PDO $db,int $tenantId,array $v): array {
 $stmt=$db->prepare('SELECT * FROM known_contacts WHERE tenant_id=? ORDER BY id LIMIT 500');
 $stmt->execute([$tenantId]);
 $norm=fn($x)=>mb_strtolower(trim((string)$x));
 $digits=fn($x)=>preg_replace('/\D+/','',(string)$x);
 $phones=array_filter([$digits($v['phone']??''),$digits($v['mobile']??'')],fn($x)=>strlen($x)>=6);
 $out=[];
 foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $row){
  $sameName=!empty($v['name'])&&$norm($row['name'])===$norm($v['name']);
  $sameEmail=!empty($v['email'])&&$norm($row['email'])===$norm($v['email']);
  $rowPhones=array_filter([$digits($row['phone']),$digits($row['mobile'])],fn($x)=>strlen($x)>=6);
  $samePhone=(bool)array_intersect($phones,$rowPhones);
  $sameAddr=$sameName&&((!empty($v['street'])&&$norm($row['street'])===$norm($v['street']))
    ||(!empty($v['city'])&&$norm($row['city'])===$norm($v['city'])));
  if($sameEmail||$samePhone||$sameAddr) $out[]=hogcare_known_contact_dto($row);
  if(count($out)>=10)break;
 }
 return $out;
}
function hogcare_known_contacts_create(PDO $db,array $actor,array $data): array {
 [$errors,$v]=hogcare_case_contact_validate($data['contact']??null);
 if($errors) throw new HogcareKnownContactsException('Bitte prüfen Sie die Kontaktangaben.',422,['fields'=>$errors]);
 if(hogcare_case_contact_is_empty($v)) throw new HogcareKnownContactsException('Bitte mindestens eine Angabe eintragen.',422);
 $db->beginTransaction();
 try{
  $fresh=hogcare_write_actor($db,$actor['tenantId'],$actor['membershipId'],$actor['userId']);
  if(!$fresh||!array_filter($fresh['roles'],fn($r)=>hogcare_role_can($r,'finder.view')))
    throw new HogcareKnownContactsException('Dafür fehlt die Berechtigung.',403);
  $dups=hogcare_known_contacts_duplicates($db,$actor['tenantId'],$v);
  if($dups && ($data['confirmDuplicate'] ?? false) !== true)
    throw new HogcareKnownContactsException('Möglicher vorhandener Kontakt gefunden.',409,['duplicates'=>$dups]);
  $cols=array_map(fn($f)=>$f[0],HOGCARE_CASE_CONTACT_FIELDS);
  $db->prepare('INSERT INTO known_contacts (tenant_id,'.implode(',',$cols).') VALUES (?,'.implode(',',array_fill(0,count($cols),'?')).')')
    ->execute([$actor['tenantId'],...array_map(fn($k)=>$v[$k],array_keys(HOGCARE_CASE_CONTACT_FIELDS))]);
  $id=(int)$db->lastInsertId();
  hogcare_audit_log($db,$actor['tenantId'],$actor['userId'],'known_contact.created','known_contact',$id,[]);
  $db->commit();
 }catch(Throwable $e){ if($db->inTransaction())$db->rollBack(); throw $e; }
 $stmt=$db->prepare('SELECT * FROM known_contacts WHERE tenant_id=? AND id=?');$stmt->execute([$actor['tenantId'],$id]);
 return ['contact'=>hogcare_known_contact_dto($stmt->fetch(PDO::FETCH_ASSOC))];
}
