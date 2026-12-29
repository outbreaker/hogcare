<?php
declare(strict_types=1);
require_once __DIR__ . '/known-contacts-lib.php';
hogcare_require_method_any(['GET','POST']);
$db=hogcare_db(); $session=hogcare_require_auth($db);
try{
 if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
  $tenantId=filter_input(INPUT_GET,'tenantId',FILTER_VALIDATE_INT);
  if(!$tenantId||$tenantId<1) hogcare_respond(['error'=>'Verein fehlt.'],422);
  $caseId=null;
  if(isset($_GET['caseId'])){
   $caseId=filter_input(INPUT_GET,'caseId',FILTER_VALIDATE_INT);
   if(!$caseId||$caseId<1) hogcare_respond(['error'=>'Fall fehlt.'],422);
  }
  // Scope serverseitig: finder.view = Tenant-Suche (auch in der
  // Fallakte), sonst nur fallgebunden (Paeppler). q gilt in beiden.
  hogcare_respond(hogcare_known_contacts_search_scoped($db,(int)$session['user']['id'],$tenantId,$caseId,is_string($_GET['q']??null)?$_GET['q']:''));
 }
 hogcare_require_json_request(); hogcare_require_csrf($session);
 $data=hogcare_request_data(); $tenantId=is_int($data['tenantId']??null)?$data['tenantId']:0;
 if($tenantId<1) hogcare_respond(['error'=>'Verein fehlt.'],422);
 $actor=hogcare_known_contacts_actor($db,(int)$session['user']['id'],$tenantId);
 hogcare_respond(hogcare_known_contacts_create($db,$actor,$data),201);
}catch(HogcareKnownContactsException $e){
 hogcare_respond(['error'=>$e->getMessage(),...$e->extra],$e->status);
}catch(PDOException $e){ error_log('known-contacts: '.$e->getMessage());
 hogcare_respond(['error'=>'Bekannte Kontakte konnten nicht verarbeitet werden.'],500); }
