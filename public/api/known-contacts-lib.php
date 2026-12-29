<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';
require_once __DIR__ . '/case-assignments-lib.php';
final class HogcareKnownContactsException extends RuntimeException {
 public function __construct(string $m, public readonly int $status, public readonly array $extra=[]) { parent::__construct($m); }
}
function hogcare_known_contacts_actor(PDO $db,int $userId,int $tenantId): array {
 $stmt=$db->prepare('SELECT m.id FROM tenant_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=? AND m.user_id=? AND m.is_active=1 AND m.offboarded_at IS NULL AND m.offboard_label IS NULL AND u.is_active=1');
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
/** Gemeinsamer Suchfilter (Name/Telefon/E-Mail/Ort) fuer Tenant- und
 * fallgebundene Suche, damit beide Pfade q identisch anwenden. */
function hogcare_known_contacts_query_filter(string $q,array &$params): string {
 $q=trim($q); if(mb_strlen($q)>100) throw new HogcareKnownContactsException('Suche ist zu lang.',422);
 if($q==='') return '';
 $like='%'.strtr($q,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
 array_push($params,$like,$like,$like,$like,$like);
 return " AND (name LIKE ? ESCAPE '!' OR phone LIKE ? ESCAPE '!' OR mobile LIKE ? ESCAPE '!' OR email LIKE ? ESCAPE '!' OR city LIKE ? ESCAPE '!')";
}
function hogcare_known_contacts_search(PDO $db,array $actor,string $q): array {
 $sql='SELECT * FROM known_contacts WHERE tenant_id=?'; $p=[$actor['tenantId']];
 $sql.=hogcare_known_contacts_query_filter($q,$p);
 $sql.=' ORDER BY name IS NULL, name, id LIMIT 50';
 $stmt=$db->prepare($sql); $stmt->execute($p);
 return ['contacts'=>array_map('hogcare_known_contact_dto',$stmt->fetchAll(PDO::FETCH_ASSOC))];
}
function hogcare_known_contacts_duplicates(PDO $db,int $tenantId,array $v): array {
 $norm=fn($x)=>mb_strtolower(trim((string)$x));
 $digits=fn($x)=>preg_replace('/\D+/','',(string)$x);
 $phones=array_filter([$digits($v['phone']??''),$digits($v['mobile']??'')],fn($x)=>strlen($x)>=6);
 // Kandidaten schon in SQL eingrenzen statt alle Kontakte samt PII
 // zu laden: Jede Duplikatregel unten setzt eine dieser Gleichheiten
 // voraus (E-Mail, Telefon-Ziffern, Name fuer Adresse/Fingerprint;
 // ohne Name/E-Mail/Telefon das erste gefuellte Feld fuer den
 // exakten Fingerprint). Die genaue Pruefung bleibt in PHP.
 $digitSql=function(string $col) use ($db): string {
  if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')
   return "REGEXP_REPLACE(COALESCE($col,''),'[^0-9]','')";
  $expr="COALESCE($col,'')";
  foreach([' ','-','/','(',')','.','+'] as $sep)
   $expr="REPLACE($expr,'$sep','')";
  return $expr;
 };
 $conds=[]; $params=[$tenantId];
 if(!empty($v['email'])){ $conds[]='LOWER(TRIM(email))=?'; $params[]=$norm($v['email']); }
 foreach(array_unique(array_filter([$digits($v['phone']??''),$digits($v['mobile']??'')])) as $d){
  $conds[]='('.$digitSql('phone').'=? OR '.$digitSql('mobile').'=?)';
  array_push($params,$d,$d);
 }
 if(!empty($v['name'])){ $conds[]='LOWER(TRIM(name))=?'; $params[]=$norm($v['name']); }
 if($conds===[]){
  foreach(HOGCARE_CASE_CONTACT_FIELDS as $key=>[$col]){
   if(in_array($col,['name','phone','mobile','email'],true)) continue;
   if(!empty($v[$key])){
    $conds[]="LOWER(TRIM($col))=?"; $params[]=$norm($v[$key]); break;
   }
  }
 }
 if($conds===[]) return [];
 $stmt=$db->prepare('SELECT * FROM known_contacts WHERE tenant_id=? AND ('.implode(' OR ',$conds).') ORDER BY id');
 $stmt->execute($params);
 // Exakter Fingerprint (normalisiert): Retry/Doppelanlage desselben
 // Datensatzes ist auch ohne E-Mail/Telefon ein Duplikat-Kandidat.
 $fingerprint=function(array $x) use ($norm,$digits): string {
  $canonical=[];
  foreach(HOGCARE_CASE_CONTACT_FIELDS as $key=>[$col]){
   $value=$x[$key]??$x[$col]??null;
   $canonical[$key]=$value===null||trim((string)$value)==='' ? null
    : (in_array($key,['phone','mobile'],true) ? $digits($value) : $norm($value));
  }
  return hash('sha256',(string)json_encode($canonical,JSON_UNESCAPED_UNICODE));
 };
 $ownFingerprint=$fingerprint($v);
 $out=[];
 while(($row=$stmt->fetch(PDO::FETCH_ASSOC))!==false){
  $sameName=!empty($v['name'])&&$norm($row['name'])===$norm($v['name']);
  $sameEmail=!empty($v['email'])&&$norm($row['email'])===$norm($v['email']);
  $rowPhones=array_filter([$digits($row['phone']),$digits($row['mobile'])],fn($x)=>strlen($x)>=6);
  $samePhone=(bool)array_intersect($phones,$rowPhones);
  $sameAddr=$sameName&&((!empty($v['street'])&&$norm($row['street'])===$norm($v['street']))
    ||(!empty($v['city'])&&$norm($row['city'])===$norm($v['city'])));
  if($sameEmail||$samePhone||$sameAddr||$fingerprint($row)===$ownFingerprint) $out[]=hogcare_known_contact_dto($row);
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
  // hogcare_write_actor sperrt die Vereinszeile (FOR UPDATE) und
  // serialisiert damit Duplikat-Pruefung + Anlage je Verein: Eine
  // parallele Anlage wartet und sieht danach den committeten
  // Bestand, statt beide Male die Pruefung zu passieren.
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

/**
 * Fallgebundener Leseweg: nur die an diesem Fall verknuepften
 * bekannten Kontakte. Zugewiesene Paeppler (canFinder ueber die
 * Zuweisung) lesen so ihre Fall-Kontakte, bekommen aber nie die
 * Vereinsliste/Suche (dafuer bleibt finder.view noetig). Nicht
 * sichtbarer Fall, Labor/Tierarzt ohne Finder-Recht und fremder
 * Verein ergeben einheitlich 404.
 */
function hogcare_known_contacts_for_case(PDO $db,int $userId,int $tenantId,int $caseId,string $q=''): array {
 $membership=hogcare_cases_membership($db,$userId,$tenantId);
 if($membership===null) throw new HogcareKnownContactsException('Fall nicht gefunden.',404);
 $access=hogcare_case_access($db,$tenantId,$membership['id'],$membership['roles'],$caseId);
 if($access===null||!$access['canFinder'])
   throw new HogcareKnownContactsException('Fall nicht gefunden.',404);
 $ids=[];
 if(hogcare_known_contact_column_exists($db,'case_contact_details')){
  $stmt=$db->prepare('SELECT known_contact_id FROM case_contact_details WHERE tenant_id=? AND case_id=? AND known_contact_id IS NOT NULL');
  $stmt->execute([$tenantId,$caseId]); $ids=array_merge($ids,$stmt->fetchAll(PDO::FETCH_COLUMN));
 }
 if(hogcare_case_person_table_exists($db)&&hogcare_known_contact_column_exists($db,'case_person_details')){
  $stmt=$db->prepare('SELECT known_contact_id FROM case_person_details WHERE tenant_id=? AND case_id=? AND known_contact_id IS NOT NULL');
  $stmt->execute([$tenantId,$caseId]); $ids=array_merge($ids,$stmt->fetchAll(PDO::FETCH_COLUMN));
 }
 $ids=array_values(array_unique(array_map('intval',$ids)));
 // q auch ohne verknuepfte Kontakte validieren (wie Tenant-Suche).
 $filterParams=[]; $filter=hogcare_known_contacts_query_filter($q,$filterParams);
 if($ids===[]) return ['contacts'=>[]];
 $marks=implode(',',array_fill(0,count($ids),'?'));
 $params=[$tenantId,...$ids,...$filterParams];
 $sql="SELECT * FROM known_contacts WHERE tenant_id=? AND id IN ($marks)".$filter;
 $sql.=' ORDER BY name IS NULL, name, id';
 $stmt=$db->prepare($sql);
 $stmt->execute($params);
 return ['contacts'=>array_map('hogcare_known_contact_dto',$stmt->fetchAll(PDO::FETCH_ASSOC))];
}

/**
 * Scope-Entscheidung der Suche, serverseitig: Ohne Fall gilt die
 * Tenant-Suche (nur finder.view). Mit Fall bekommen Berechtigte mit
 * finder.view (Stationsrollen/Admin) ebenfalls die vereinsweite
 * Tenant-Suche, damit sie in der Fallakte auch nicht verknuepfte
 * Kontakte auswaehlen koennen; der Fall muss dafuer im eigenen
 * Verein sichtbar sein (fremd/nicht vorhanden = 404). Nur wer kein
 * finder.view hat (zugewiesene Paeppler), wird auf die an diesem
 * Fall verknuepften Kontakte begrenzt. Labor/Tierarzt ohne
 * Finder-Recht am Fall erhalten dort einheitlich 404, nie PII.
 */
function hogcare_known_contacts_search_scoped(PDO $db,int $userId,int $tenantId,?int $caseId,string $q): array {
 if($caseId===null){
  $actor=hogcare_known_contacts_actor($db,$userId,$tenantId);
  return hogcare_known_contacts_search($db,$actor,$q);
 }
 $membership=hogcare_cases_membership($db,$userId,$tenantId);
 if($membership===null) throw new HogcareKnownContactsException('Fall nicht gefunden.',404);
 if(hogcare_cases_roles_can($membership['roles'],'finder.view')){
  $access=hogcare_case_access($db,$tenantId,$membership['id'],$membership['roles'],$caseId);
  if($access===null||!$access['canFinder'])
   throw new HogcareKnownContactsException('Fall nicht gefunden.',404);
  $actor=['userId'=>$userId,'tenantId'=>$tenantId,'membershipId'=>$membership['id'],'roles'=>$membership['roles']];
  return hogcare_known_contacts_search($db,$actor,$q);
 }
 return hogcare_known_contacts_for_case($db,$userId,$tenantId,$caseId,$q);
}
