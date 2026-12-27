<?php
declare(strict_types=1);
namespace App\CPayersEurope\Application;
use Doctrine\DBAL\Connection;
use App\CPayers\Application\{PayerRules as R,PayerException};
use App\Claims\Application\{ClaimPolicy,ClaimsLedger};
final class EuropeService {
 public function __construct(private readonly Connection $db,private readonly EuropeAuthority $a,private readonly ClaimsLedger $ledger){}
 private function one(string $table,array $r,string $id):array{
  // Closed table set; id and tenant always parameters.
  R::require(in_array($table,['tasks','contracts','receipts'],true),422,'invalid_resource');
  return $this->a->base->row($this->db->fetchAssociative('SELECT * FROM cm_cpeu_'.$table.' WHERE provider_id=? AND id=? FOR UPDATE',[$r['provider_id'],R::uuid($id)]));
 }
 private function task(array $r,string $id):array{
  $t=$this->one('tasks',$r,$id);R::require($t['route_id']===$r['id'],404,'route_scope_mismatch');return $t;
 }
 private function contract(array $r,string $id):array{
  $t=$this->one('contracts',$r,$id);R::require($t['route_id']===$r['id'],404,'route_scope_mismatch');return $t;
 }
 private function result(string $id,string $status):array{return ['id'=>$id,'status'=>$status];}
 private function event(array $r,string $task,string $actor,string $action,?string $ref=null,?string $key=null,?string $digest=null,?array $receipt=null,?string $sig=null):void{
  $this->db->insert('cm_cpeu_events',['id'=>$this->a->base->id(),'provider_id'=>$r['provider_id'],'task_id'=>$task,'actor_id'=>$actor,'action'=>$action,'evidence_ref'=>$ref,'event_key'=>$key,'digest'=>$digest,'receipt_body'=>$receipt===null?null:json_encode($receipt,JSON_THROW_ON_ERROR),'receipt_signature'=>$sig]);
 }
 private function transition(array $t,string $status,array $extra=[]):void{
  $this->db->update('cm_cpeu_tasks',['status'=>$status,'updated_at'=>$this->db->fetchOne('SELECT clock_timestamp()')]+$extra,['id'=>$t['id']]);
 }
 private function payload(array $r,string $model,string $system,string $code,int $amount,int $quantity,string $date,string $eligibility,?string $subject,string $evidence,string $target):array{
  $p=EuropeCatalogue::validate($r,$model,$system);
  return ['schema'=>'cachemed.c-payers.country-handoff.v1','route_id'=>$r['id'],'connector'=>$r['connector'],'channel'=>$r['channel'],'payer_class'=>$r['payer_class'],'service_country'=>$r['service_country'],'payer_country'=>$r['payer_country'],'currency'=>$r['currency'],
   'provider_ref'=>$r['provider_ref'],'payer_ref'=>$r['payer_ref'],'jurisdiction_ref'=>$r['jurisdiction_ref'],'contract_ref'=>$r['contract_ref'],'legal_ref'=>$r['legal_ref'],'spec_release'=>$r['spec_release'],'gateway_ref'=>$r['gateway_ref'],'model'=>$model,'code_system'=>$system,'national_code'=>$code,'amount_minor'=>$amount,'quantity'=>$quantity,'service_date'=>$date,'reporting_period'=>EuropeCatalogue::period($date,$p['interval']),'eligibility_ref'=>$eligibility,'subject_vault_ref'=>$subject,'evidence_digest'=>$evidence,'settlement_target'=>$target];
 }
 private function appendTask(array $r,string $actor,string $kind,array $payload,?string $share,?string $case,?string $contract,?string $period,?string $replaces):array{
  $params=$kind==='claim'?[$share]:[$contract,$period];
  $where=$kind==='claim'?'share_id=?':'contract_id=? AND period=?';
  $prior=$this->db->fetchAssociative('SELECT id,revision,status,route_id FROM cm_cpeu_tasks WHERE '.$where.' ORDER BY revision DESC LIMIT 1 FOR UPDATE',$params);
  if($prior){R::require($replaces!==null&&$prior['id']===$replaces&&$prior['route_id']===$r['id']&&in_array($prior['status'],['rejected','withdrawn'],true),409,'source_already_submitted_or_pending');}
  else R::require($replaces===null,422,'unexpected_replacement_reference');
  $id=$this->a->base->id();$digest=ClaimPolicy::digest($payload);
  $this->db->insert('cm_cpeu_tasks',['id'=>$id,'provider_id'=>$r['provider_id'],'route_id'=>$r['id'],'kind'=>$kind,'model'=>$payload['model'],'share_id'=>$share,'case_id'=>$case,'contract_id'=>$contract,'period'=>$period,'amount_minor'=>$payload['amount_minor'],'currency'=>$r['currency'],'payload'=>json_encode($payload,JSON_THROW_ON_ERROR),'digest'=>$digest,'previous_id'=>$replaces,'revision'=>$prior?(int)$prior['revision']+1:1,'creator_id'=>$actor]);
  $this->event($r,$id,$actor,'prepared',$payload['eligibility_ref']);return $this->result($id,'draft')+['amount_minor'=>$payload['amount_minor'],'currency'=>$r['currency']];
 }
 private function patientTarget(array $r):bool{return in_array($r['channel'],['directive','mycarenet_eattest'],true);}
 private function caseFor(array $s):string{
  $links=$this->db->fetchFirstColumn("SELECT c.id FROM care_cases c JOIN case_clinical_links l ON l.case_id=c.id AND l.resource_type='encounter' WHERE l.clinical_record_id=? AND c.patient_id=? ORDER BY c.id FOR SHARE OF c,l",[$s['encounter_id'],$s['patient_id']]);
  R::require(count($links)===1,409,'unambiguous_care_episode_required');return $links[0];
 }
 private function bundleGate(array $r,array $s,string $case,string $model,?string $task):void{
  // Same provider and payer liability cannot be submitted as both a bundle and component lines.
  // Existing published Core claims for the same payer are checked before a bundle is released.
  if($model==='episode_bundle'){
   R::require(in_array($s['kind'],['c-hospital.episode-bundle','c-payers.episode-bundle'],true),409,'confirmed_episode_bundle_anchor_required');
   $closed=$this->db->fetchOne("SELECT status FROM care_cases WHERE id=?",[$case])==='closed';
   $discharged=$this->db->fetchOne("SELECT id FROM cm_hospital_stays WHERE organization_id=? AND case_id=? AND status='discharged' AND ended_at IS NOT NULL LIMIT 1 FOR SHARE",[$r['provider_id'],$case])!==false;
   R::require($closed||$discharged,409,'episode_not_finalized');
   R::require($this->db->fetchOne("SELECT x.id FROM cm_claim_shares x JOIN cm_care_claims c ON c.id=x.claim_id JOIN case_clinical_links k ON k.clinical_record_id=c.encounter_id AND k.resource_type='encounter' WHERE k.case_id=? AND c.provider_organization_id=? AND x.id<>? AND x.payer_type=? AND x.payer_organization_id IS NOT DISTINCT FROM CAST(? AS uuid) AND x.external_payer_reference IS NOT DISTINCT FROM CAST(? AS varchar) AND c.status<>'rejected' AND x.amount_cents>0 LIMIT 1",[$case,$r['provider_id'],$s['id'],$s['payer_type'],$s['payer_organization_id'],$s['external_payer_reference']])===false,409,'bundle_conflicts_with_existing_claims');
  }else R::require(!in_array($s['kind'],['c-hospital.episode-bundle','c-payers.episode-bundle'],true),409,'bundle_anchor_requires_bundle_model');
  $q="SELECT t.id FROM cm_cpeu_tasks t JOIN cm_claim_shares x ON x.id=t.share_id WHERE t.provider_id=? AND t.case_id=? AND t.status NOT IN('rejected','withdrawn') AND x.id<>? AND x.payer_type=? AND x.payer_organization_id IS NOT DISTINCT FROM CAST(? AS uuid) AND x.external_payer_reference IS NOT DISTINCT FROM CAST(? AS varchar)";
  $q.=$model==='episode_bundle'?"":" AND t.model='episode_bundle'";
  R::require($this->db->fetchOne($q.' LIMIT 1',[$r['provider_id'],$case,$s['id'],$s['payer_type'],$s['payer_organization_id'],$s['external_payer_reference']])===false,409,'episode_already_has_conflicting_submission');
 }
 private function prepareClaim(array $r,string $actor,array $b):array{
  $model=R::choice($b['model'],EuropeCatalogue::CLAIM);$system=EuropeCatalogue::code($b['code_system']);$code=EuropeCatalogue::code($b['national_code']);EuropeCatalogue::validate($r,$model,$system);
  $patientTarget=$this->patientTarget($r);$s=$this->a->share($r,R::uuid($b['share_id']),!$patientTarget);
  $case=$this->caseFor($s);$this->bundleGate($r,$s,$case,$model,null);
  if($patientTarget){R::require((int)$s['paid_cents']===(int)$s['amount_cents']&&(int)$s['paid_cents']>0,409,'paid_patient_share_required');$amount=(int)$s['paid_cents'];}
  else $amount=(int)$s['amount_cents']-(int)$s['paid_cents'];
  $day=R::date(substr($s['recorded_at'],0,10));R::require($day<=gmdate('Y-m-d'),409,'future_service');
  // A distinct authority-issued evidence reference, verified by human reviewer and certified gateway.
  $eligibility=R::ref($b['eligibility_ref']);$subject=R::ref($b['subject_vault_ref']);$this->a->subject($r,$s,$subject);
  $this->a->consent($r,$s,$amount);
  $p=$this->payload($r,$model,$system,$code,$amount,1,$day,$eligibility,$subject,$s['evidence_sha256'],$patientTarget?'patient':'provider');
  // Coverage and country tariff references are not inferred from a patient identity or nationality.
  $p['mapping_ref']=R::ref($b['mapping_ref']);$p['cross_border_authority_ref']=null;
  if($r['connector']==='EEA')$p['cross_border_authority_ref']=R::ref($b['cross_border_authority_ref']);
  else R::require($b['cross_border_authority_ref']===null,422,'unexpected_cross_border_authority');
  return $this->appendTask($r,$actor,'claim',$p,$s['id'],$case,null,null,$b['replaces']===null?null:R::uuid($b['replaces']));
 }
 private function createContract(array $r,string $actor,array $b):array{
  $model=R::choice($b['model'],EuropeCatalogue::FUNDING);$system=EuropeCatalogue::code($b['code_system']);$code=EuropeCatalogue::code($b['national_code']);EuropeCatalogue::validate($r,$model,$system);
  $start=R::date($b['starts_on']);$end=R::date($b['ends_on']);R::require(substr($start,8)==='01'&&$end===(new \DateTimeImmutable($end))->format('Y-m-t')&&$end>=$start,422,'whole_month_contract_required');
  $unit=R::amount($b['unit_minor']);$monthly=R::amount($b['monthly_limit']);$total=R::amount($b['total_limit']);R::require($unit<=$monthly&&$monthly<=$total,422,'invalid_funding_limits');
  R::require($this->db->fetchOne("SELECT c.id FROM cm_cpeu_contracts c JOIN cm_cpeu_routes x ON x.id=c.route_id WHERE c.provider_id=? AND x.payer_ref=? AND x.contract_ref=? AND c.model=? AND c.national_code=? AND c.status IN('draft','active') AND c.starts_on<=? AND c.ends_on>=? LIMIT 1",[$r['provider_id'],$r['payer_ref'],$r['contract_ref'],$model,$code,$end,$start])===false,409,'overlapping_funding_contract');
  $id=$this->a->base->id();$this->db->insert('cm_cpeu_contracts',['id'=>$id,'provider_id'=>$r['provider_id'],'route_id'=>$r['id'],'model'=>$model,'code_system'=>$system,'national_code'=>$code,'starts_on'=>$start,'ends_on'=>$end,'unit_minor'=>$unit,'monthly_limit'=>$monthly,'total_limit'=>$total,'terms_ref'=>R::ref($b['terms_ref']),'created_by'=>$actor]);return $this->result($id,'draft');
 }
 private function changeContract(array $r,string $actor,array $b,string $operation):array{
  $c=$this->contract($r,$b['contract_id']);$ref=R::ref($b['review_ref']);
  if($operation==='contract.activate'){
   R::require($c['status']==='draft'&&$c['created_by']!==$actor,403,'independent_contract_approval_required');
   if($r['payer_id']!==null)R::require($this->db->fetchOne("SELECT 1 FROM organization_memberships WHERE organization_id=? AND user_id=? AND status='active' FOR SHARE",[$r['provider_id'],$actor])===false,403,'payer_reviewer_must_be_independent');
   $this->db->update('cm_cpeu_contracts',['status'=>'active','reviewed_by'=>$actor,'review_ref'=>$ref],['id'=>$c['id']]);return $this->result($c['id'],'active');
  }
  R::require(in_array($c['status'],['draft','active'],true),409,'contract_not_suspendable');$this->db->update('cm_cpeu_contracts',['status'=>'suspended'],['id'=>$c['id']]);return $this->result($c['id'],'suspended');
 }
 private function fundingAmount(array $c,string $period,int $q):int{
  R::require($c['status']==='active',409,'active_funding_contract_required');
  $start=$period.'-01';$end=(new \DateTimeImmutable($start))->format('Y-m-t');
  R::require($start>=$c['starts_on']&&$end<=$c['ends_on']&&$end<gmdate('Y-m-d'),409,'completed_contract_month_required');
  if($c['model']==='global_budget')R::require($q===1,422,'monthly_budget_has_one_unit');
  return EuropeCatalogue::amount((int)$c['unit_minor'],$q);
 }
 private function budgetGate(array $c,int $amount,?string $except=null):void{
  $sum=(int)$this->db->fetchOne("SELECT COALESCE(SUM(amount_minor),0) FROM cm_cpeu_tasks WHERE contract_id=? AND status NOT IN('withdrawn','rejected') AND id IS DISTINCT FROM CAST(? AS uuid)",[$c['id'],$except]);
  R::require($amount<=(int)$c['monthly_limit']&&$sum+$amount<=(int)$c['total_limit'],409,'funding_contract_limit_exceeded');
 }
 private function prepareFunding(array $r,string $actor,array $b):array{
  $c=$this->contract($r,$b['contract_id']);$period=R::month($b['period']);$q=EuropeCatalogue::quantity($b['quantity']);$amount=$this->fundingAmount($c,$period,$q);$this->budgetGate($c,$amount);
  R::require($this->db->fetchOne("SELECT t.id FROM cm_cpeu_tasks t JOIN cm_cpeu_contracts cc ON cc.id=t.contract_id JOIN cm_cpeu_routes x ON x.id=t.route_id WHERE t.provider_id=? AND x.payer_ref=? AND x.contract_ref=? AND cc.model=? AND cc.national_code=? AND t.period=? AND t.contract_id<>? AND t.status NOT IN('rejected','withdrawn') LIMIT 1",[$r['provider_id'],$r['payer_ref'],$r['contract_ref'],$c['model'],$c['national_code'],$period,$c['id']])===false,409,'funding_period_already_reserved_under_prior_route');
  $e=R::ref($b['evidence_ref']);$d=ClaimPolicy::digest(['contract'=>$c['id'],'period'=>$period,'quantity'=>$q,'evidence'=>$e,'review'=>$c['review_ref']]);
  $p=$this->payload($r,$c['model'],$c['code_system'],$c['national_code'],$amount,$q,$period.'-01',$c['review_ref'],null,$d,'provider');$p['mapping_ref']=$e;$p['cross_border_authority_ref']=null;
  return $this->appendTask($r,$actor,'funding',$p,null,null,$c['id'],$period,$b['replaces']===null?null:R::uuid($b['replaces']));
 }
 private function current(array $r,array $t):array{
  $p=json_decode($t['payload'],true,16,JSON_THROW_ON_ERROR);R::require(hash_equals($t['digest'],ClaimPolicy::digest($p)),409,'submission_payload_mismatch');EuropeCatalogue::validate($r,$t['model'],$p['code_system']);
  if($t['kind']==='claim'){
   $patientTarget=$this->patientTarget($r);$s=$this->a->share($r,$t['share_id'],!$patientTarget);$case=$this->caseFor($s);$this->bundleGate($r,$s,$case,$t['model'],$t['id']);
   $amount=$patientTarget?(int)$s['paid_cents']:(int)$s['amount_cents']-(int)$s['paid_cents'];
   R::require($case===$t['case_id']&&$amount===(int)$t['amount_minor']&&$s['evidence_sha256']===$p['evidence_digest']&&(!$patientTarget||(int)$s['paid_cents']===(int)$s['amount_cents']),409,'clinical_or_financial_source_changed');$this->a->subject($r,$s,R::ref($p['subject_vault_ref']));$this->a->consent($r,$s,$amount);
  }else{$c=$this->contract($r,$t['contract_id']);$amount=$this->fundingAmount($c,$t['period'],(int)$p['quantity']);R::require($amount===(int)$t['amount_minor'],409,'funding_amount_changed');$this->budgetGate($c,$amount,$t['id']);}
  return $p;
 }
 private function decideTask(array $r,string $actor,array $b,string $op):array{
  $t=$this->task($r,$b['task_id']);$ref=R::ref($b['review_ref']);
  if($op==='task.approve'){
   R::require($t['status']==='draft'&&$t['creator_id']!==$actor&&$r['gateway_actor']!==$actor,403,'independent_submission_reviewer_required');$this->current($r,$t);$this->transition($t,'approved',['reviewer_id'=>$actor,'review_ref'=>$ref]);$status='approved';
  }else{R::require(in_array($t['status'],['draft','approved'],true),409,'cannot_withdraw_dispatched_submission');$this->transition($t,'withdrawn');$status='withdrawn';}
  $this->event($r,$t['id'],$actor,$status,$ref);return $this->result($t['id'],$status);
 }
 private function proposeReceipt(array $r,string $actor,array $b):array{
  $t=$this->task($r,$b['task_id']);R::require($t['status']==='transmission_accepted'&&($t['kind']==='funding'||(!$this->patientTarget($r)&&$r['payer_id']===null)),409,'use_existing_payer_remittance_or_patient_reimbursement_workflow');
  $amount=R::amount($b['amount_minor']);$date=R::date($b['settled_on']);R::require($date<=gmdate('Y-m-d'),422,'future_settlement');
  if($t['kind']==='claim'){$s=$this->a->share($r,$t['share_id']);R::require($amount<=(int)$s['amount_cents']-(int)$s['paid_cents'],409,'receipt_exceeds_core_balance');}
  $sum=(int)$this->db->fetchOne("SELECT COALESCE(SUM(amount_minor),0) FROM cm_cpeu_receipts WHERE task_id=? AND decision<>'rejected'",[$t['id']]);R::require($sum+$amount<=(int)$t['amount_minor'],409,'receipt_exceeds_submission');
  $id=$this->a->base->id();$ref=R::ref($b['external_ref']);
  $this->db->insert('cm_cpeu_receipts',['id'=>$id,'provider_id'=>$r['provider_id'],'task_id'=>$t['id'],'proposed_by'=>$actor,'external_ref'=>$ref,'evidence_ref'=>R::ref($b['evidence_ref']),'settled_date'=>$date,'amount_minor'=>$amount,'currency'=>$r['currency']]);
  $this->event($r,$t['id'],$actor,'receipt_proposed',$ref);return $this->result($id,'pending');
 }
 private function reviewReceipt(array $r,string $actor,array $b):array{
  $rr=$this->one('receipts',$r,$b['receipt_id']);$t=$this->task($r,$rr['task_id']);
  R::require($rr['decision']==='pending'&&$rr['proposed_by']!==$actor&&$r['gateway_actor']!==$actor,403,'independent_settlement_reviewer_required');
  $decision=R::choice($b['decision'],['accepted','rejected']);$ref=R::ref($b['review_ref']);$core=null;
  if($decision==='accepted'){
   R::require($t['status']==='transmission_accepted'&&!$this->patientTarget($r),409,'accepted_transmission_required');
   $sum=(int)$this->db->fetchOne("SELECT COALESCE(SUM(amount_minor),0) FROM cm_cpeu_receipts WHERE task_id=? AND decision='accepted'",[$t['id']]);R::require($sum+(int)$rr['amount_minor']<=(int)$t['amount_minor'],409,'receipt_exceeds_submission');
   if($t['kind']==='claim'){
    R::require($r['payer_id']===null,409,'use_c_payers_remittance');
    $s=$this->a->share($r,$t['share_id']);$this->ledger->externalReceipt($s['claim_id'],$s['id'],$r['provider_id'],$actor,(int)$rr['amount_minor'],$rr['external_ref']);
    $core=$this->a->base->row($this->db->fetchAssociative('SELECT id FROM cm_claim_external_receipts WHERE provider_organization_id=? AND external_reference=? AND claim_share_id=?',[$r['provider_id'],$rr['external_ref'],$s['id']]))['id'];
   }
  }
  $this->db->update('cm_cpeu_receipts',['decision'=>$decision,'reviewer_id'=>$actor,'review_ref'=>$ref,'core_receipt_id'=>$core],['id'=>$rr['id']]);$this->event($r,$t['id'],$actor,'receipt_'.$decision,$ref);return $this->result($rr['id'],$decision)+['core_receipt_id'=>$core];
 }
 public function mutate(string $route,string $actor,string $token,string $operation,array $b,string $key):array{
  $fields=match($operation){
   'claim.prepare'=>['model','code_system','national_code','share_id','eligibility_ref','subject_vault_ref','mapping_ref','cross_border_authority_ref','replaces'],
   'contract.create'=>['model','code_system','national_code','starts_on','ends_on','unit_minor','monthly_limit','total_limit','terms_ref'],
   'contract.activate','contract.suspend'=>['contract_id','review_ref'],
   'funding.prepare'=>['contract_id','period','quantity','evidence_ref','replaces'],
   'task.approve','task.withdraw'=>['task_id','review_ref'],
   'receipt.propose'=>['task_id','amount_minor','settled_on','external_ref','evidence_ref'],
   'receipt.review'=>['receipt_id','decision','review_ref'],
   default=>throw new PayerException(422,'invalid_operation')
  };
  R::fields($b,[...$fields,'confirm']);R::confirm($b['confirm']);R::ref($key);
  return $this->db->transactional(function()use($route,$actor,$token,$operation,$b,$key){
   $this->a->start($actor,$token);$r=$this->a->route($route,!in_array($operation,['task.withdraw','receipt.review','receipt.propose','contract.suspend'],true));
   if($operation==='contract.activate'&&$r['payer_id']!==null)$this->a->base->membership($r['payer_id'],$actor,R::ADMIN);
   elseif(in_array($operation,['contract.create','contract.activate','contract.suspend','task.approve','task.withdraw','receipt.review'],true))$this->a->admin($r,$actor);
   else $this->a->finance($r,$actor);
   $digest=ClaimPolicy::digest(['route'=>$route,'operation'=>$operation,'body'=>$b]);$prior=$this->db->fetchAssociative('SELECT digest,response FROM cm_cpeu_requests WHERE organization_id=? AND actor_id=? AND client_key=?',[$r['provider_id'],$actor,$key]);
   if($prior){R::require(hash_equals($prior['digest'],$digest),409,'idempotency_conflict');return json_decode($prior['response'],true,12,JSON_THROW_ON_ERROR)+['replayed'=>true];}
   $out=match($operation){'claim.prepare'=>$this->prepareClaim($r,$actor,$b),'contract.create'=>$this->createContract($r,$actor,$b),'contract.activate','contract.suspend'=>$this->changeContract($r,$actor,$b,$operation),'funding.prepare'=>$this->prepareFunding($r,$actor,$b),'task.approve','task.withdraw'=>$this->decideTask($r,$actor,$b,$operation),'receipt.propose'=>$this->proposeReceipt($r,$actor,$b),'receipt.review'=>$this->reviewReceipt($r,$actor,$b)};
   $this->db->insert('cm_cpeu_requests',['organization_id'=>$r['provider_id'],'actor_id'=>$actor,'client_key'=>$key,'digest'=>$digest,'response'=>json_encode($out,JSON_THROW_ON_ERROR)]);$this->a->audit($r['provider_id'],$actor,$operation,['id'=>$out['id']]);return $out+['replayed'=>false];
  });
 }
 public function routes(string $actor,string $token):array{
  return $this->db->transactional(function()use($actor,$token){
   $this->a->start($actor,$token);
   $items=$this->db->fetchAllAssociative("SELECT DISTINCT r.id,r.provider_id,o.name AS provider_name,r.payer_id,r.payer_display_name,r.payer_class,r.connector,r.channel,r.service_country,r.payer_country,r.currency,r.mode,r.enabled,EXISTS(SELECT 1 FROM organization_memberships z WHERE z.user_id=? AND z.organization_id=r.provider_id AND z.status='active' AND z.role IN('owner','administrator','billing','auditor')) AS provider_access FROM cm_cpeu_routes r JOIN organizations o ON o.id=r.provider_id JOIN organization_memberships m ON m.organization_id=r.provider_id OR m.organization_id=r.payer_id WHERE m.user_id=? AND m.status='active' AND (m.role IN('owner','administrator','billing','auditor') OR (m.role='support' AND r.gateway_actor=m.user_id AND m.organization_id=r.provider_id)) ORDER BY o.name,r.connector,r.channel,r.id LIMIT 200",[$actor,$actor]);
   return ['items'=>$items,'catalogue'=>EuropeCatalogue::PROFILES,'patients'=>$this->db->fetchFirstColumn('SELECT id FROM patients WHERE user_id=? ORDER BY id LIMIT 100',[$actor])];
  });
 }
 public function view(string $route,string $actor,string $token,string $view,int $offset):array{
  R::limit($offset);return $this->db->transactional(function()use($route,$actor,$token,$view,$offset){
   $this->a->start($actor,$token);$r=$this->a->route($route,false);
   $role=$this->db->fetchOne("SELECT role FROM organization_memberships WHERE organization_id=? AND user_id=? AND status='active' FOR SHARE",[$r['provider_id'],$actor]);
   $provider=in_array($role,R::STAFF,true);
   if(!$provider){R::require($r['payer_id']!==null&&in_array($view,['contracts','funding','funding-report'],true),403,'provider_finance_required');$this->a->base->membership($r['payer_id'],$actor,R::STAFF);}
   $page=' LIMIT 100 OFFSET '.$offset;
   if($view==='claims'){
    // Payer allocation, service code and financial status only; no patient or clinical narrative.
    $sql="SELECT s.id AS share_id,c.id AS claim_id,c.service_code,c.currency,s.amount_cents,s.paid_cents,c.status,e.kind,e.recorded_at FROM cm_claim_shares s JOIN cm_care_claims c ON c.id=s.claim_id JOIN clinical_encounters e ON e.id=c.encounter_id WHERE c.provider_organization_id=? AND c.country_code=? AND c.currency=? AND c.status IN('exported','partially_reconciled','reconciled') AND s.payer_type=? AND s.payer_organization_id IS NOT DISTINCT FROM CAST(? AS uuid) AND s.external_payer_reference IS NOT DISTINCT FROM CAST(? AS varchar)";
    $items=$this->db->fetchAllAssociative($sql.' ORDER BY c.created_at DESC,s.id'.$page,[$r['provider_id'],$r['service_country'],$r['currency'],$r['core_payer_type'],$r['payer_id'],$r['core_payer_ref']]);
   }elseif($view==='contracts')$items=$this->db->fetchAllAssociative('SELECT id,model,code_system,national_code,starts_on,ends_on,unit_minor,monthly_limit,total_limit,status,terms_ref,review_ref FROM cm_cpeu_contracts WHERE route_id=? ORDER BY created_at DESC,id'.$page,[$route]);
   elseif(in_array($view,['submissions','funding'],true)){
    $sql='SELECT id,kind,model,share_id,contract_id,period,amount_minor,currency,status,revision,created_at FROM cm_cpeu_tasks WHERE route_id=?'.($view==='funding'?" AND kind='funding'":"");
    $items=$this->db->fetchAllAssociative($sql.' ORDER BY created_at DESC,id'.$page,[$route]);
   }elseif($view==='receipts')$items=$this->db->fetchAllAssociative('SELECT a.id,a.task_id,a.external_ref,a.amount_minor,a.currency,a.settled_date,a.decision,a.core_receipt_id FROM cm_cpeu_receipts a JOIN cm_cpeu_tasks t ON t.id=a.task_id WHERE t.route_id=? ORDER BY a.occurred_at DESC,a.id'.$page,[$route]);
   elseif($view==='funding-report')$items=$this->db->fetchAllAssociative("SELECT c.id,c.model,c.total_limit,COALESCE((SELECT SUM(t.amount_minor) FROM cm_cpeu_tasks t WHERE t.contract_id=c.id AND t.status NOT IN('rejected','withdrawn')),0) AS reserved_minor,COALESCE((SELECT SUM(a.amount_minor) FROM cm_cpeu_receipts a JOIN cm_cpeu_tasks t ON t.id=a.task_id WHERE t.contract_id=c.id AND a.decision='accepted'),0) AS received_minor FROM cm_cpeu_contracts c WHERE c.route_id=? ORDER BY c.created_at DESC,c.id".$page,[$route]);
   else throw new PayerException(422,'invalid_view');
   $this->a->audit($r['provider_id'],$actor,'view.'.$view,['count'=>count($items)]);return ['items'=>$items,'offset'=>$offset];
  });
 }
 public function patientRoutes(string $patient,string $actor,string $token):array{
  return $this->db->transactional(function()use($patient,$actor,$token){
   $this->a->start($actor,$token);$this->a->base->owner($patient,$actor);
   return ['items'=>$this->db->fetchAllAssociative("SELECT r.id AS route_id,r.connector,r.channel,r.payer_class,r.payer_display_name,o.name AS provider_name,s.id AS share_id,s.amount_cents,s.paid_cents,c.currency,g.id AS authorization_id,g.expires_on,g.revoked_at FROM cm_claim_shares s JOIN cm_care_claims c ON c.id=s.claim_id JOIN cm_cpeu_routes r ON r.provider_id=c.provider_organization_id AND r.currency=c.currency AND r.service_country=c.country_code JOIN organizations o ON o.id=r.provider_id LEFT JOIN cm_cpeu_sponsor_grants g ON g.route_id=r.id AND g.share_id=s.id WHERE c.patient_id=? AND c.status IN('exported','partially_reconciled','reconciled') AND s.payer_type='patient' AND (r.payer_class='private_sponsor' OR r.channel IN('directive','mycarenet_eattest')) AND (r.enabled OR g.id IS NOT NULL) ORDER BY c.created_at DESC,s.id LIMIT 200",[$patient])];
  });
 }
 public function authorize(string $route,string $actor,string $token,array $b):array{
  R::fields($b,['share_id','maximum_minor','expires_on','authority_ref','confirm']);R::confirm($b['confirm']);
  return $this->db->transactional(function()use($route,$actor,$token,$b){
   $this->a->start($actor,$token);$r=$this->a->route($route);
   R::require($r['payer_class']==='private_sponsor'||$this->patientTarget($r),422,'authorization_not_applicable');
   $s=$this->a->share($r,R::uuid($b['share_id']),false);$this->a->base->owner($s['patient_id'],$actor);
   $amount=R::amount($b['maximum_minor']);$date=R::date($b['expires_on']);$ref=R::ref($b['authority_ref']);R::require($date>=gmdate('Y-m-d')&&$date<=gmdate('Y-m-d',time()+366*86400)&&$amount<=(int)$s['amount_cents'],422,'invalid_authorization_limit');
   $old=$this->db->fetchAssociative('SELECT * FROM cm_cpeu_sponsor_grants WHERE route_id=? AND share_id=? FOR UPDATE',[$route,$s['id']]);
   if($old){R::require($old['revoked_at']===null&&(int)$old['maximum_minor']===$amount&&$old['expires_on']===$date&&$old['authority_ref']===$ref,409,'authorization_conflict_new_route_required');return $this->result($old['id'],'active')+['replayed'=>true];}
   $id=$this->a->base->id();$this->db->insert('cm_cpeu_sponsor_grants',['id'=>$id,'provider_id'=>$r['provider_id'],'route_id'=>$route,'share_id'=>$s['id'],'patient_id'=>$s['patient_id'],'owner_id'=>$actor,'maximum_minor'=>$amount,'expires_on'=>$date,'authority_ref'=>$ref]);
   $this->a->audit($r['provider_id'],$actor,'patient.authorized',['id'=>$id]);return $this->result($id,'active')+['replayed'=>false];
  });
 }
 public function revoke(string $id,string $actor,string $token):array{
  return $this->db->transactional(function()use($id,$actor,$token){
   // Withdrawal does not require the route to be enabled, the provider to be active or subscribed,
   // or the optional country module to be enabled. Authenticate the patient token directly.
   R::uuid($actor);R::require(strlen($token)>=32&&strlen($token)<=256&&$this->db->fetchOne("SELECT t.id FROM api_tokens t JOIN users u ON u.id=t.user_id WHERE u.id=? AND u.status='active' AND t.token_hash=? AND t.revoked_at IS NULL AND t.expires_at>(clock_timestamp() AT TIME ZONE 'UTC') FOR SHARE OF t,u",[$actor,hash('sha256',$token)])!==false,401,'authentication_required');
   $g=$this->a->base->row($this->db->fetchAssociative('SELECT g.* FROM cm_cpeu_sponsor_grants g JOIN patients p ON p.id=g.patient_id AND p.user_id=g.owner_id WHERE g.id=? AND g.owner_id=? FOR UPDATE OF g', [R::uuid($id),$actor]));
   if($g['revoked_at']===null)$this->db->executeStatement('UPDATE cm_cpeu_sponsor_grants SET revoked_at=clock_timestamp() WHERE id=?',[$id]);
   $this->a->audit($g['provider_id'],$actor,'patient.revoked',['id'=>$id]);return $this->result($id,'withdrawn');
  });
 }
 public function pending(string $route,string $actor,string $token,int $offset):array{
  R::limit($offset);return $this->db->transactional(function()use($route,$actor,$token,$offset){
   $this->a->start($actor,$token);$r=$this->a->route($route);$this->a->gateway($r,$actor);
   return ['items'=>$this->db->fetchAllAssociative("SELECT id,status,digest FROM cm_cpeu_tasks WHERE route_id=? AND status IN('approved','dispatched') ORDER BY created_at,id LIMIT 100 OFFSET ".$offset,[$route]),'mode'=>$r['mode']];
  });
 }
 public function delivery(string $route,string $task,string $actor,string $token):array{
  return $this->db->transactional(function()use($route,$task,$actor,$token){
   $this->a->start($actor,$token);$r=$this->a->route($route);$this->a->gateway($r,$actor);$t=$this->task($r,$task);
   R::require(in_array($t['status'],['approved','dispatched'],true)&&$t['reviewer_id']!==$actor&&$t['creator_id']!==$actor,403,'approved_submission_required');
   $p=$this->current($r,$t);if($t['status']==='approved'){$this->transition($t,'dispatched');$this->event($r,$task,$actor,'dispatched');}
   $this->a->audit($r['provider_id'],$actor,'delivery',['id'=>$task]);
   return ['job_id'=>$t['id'],'payload_digest'=>$t['digest'],'revision'=>(int)$t['revision'],'mode'=>$r['mode'],'payload'=>$p];
  });
 }
 public function deliveryResult(string $route,string $task,string $actor,string $token,array $envelope):array{
  R::fields($envelope,['body','ed25519']);R::require(is_array($envelope['body'])&&is_string($envelope['ed25519']),422,'signed_receipt_required');$b=$envelope['body'];$sig=$envelope['ed25519'];
  R::fields($b,['event_id','job_id','payload_digest','status','national_receipt_ref','gateway_ref','response_digest']);$key=R::ref($b['event_id']);R::require($b['job_id']===$task,422,'job_mismatch');
  $status=R::choice($b['status'],['pending','accepted','rejected']);$ref=R::ref($b['national_receipt_ref']);
  R::require(is_string($b['response_digest'])&&preg_match('/^[a-f0-9]{64}$/D',$b['response_digest'])===1,422,'response_digest_required');
  return $this->db->transactional(function()use($route,$task,$actor,$token,$b,$key,$status,$ref,$sig){
   $this->a->start($actor,$token);$r=$this->a->route($route,false);$this->a->gateway($r,$actor);$t=$this->task($r,$task);
   R::require($b['gateway_ref']===$r['gateway_ref']&&$b['payload_digest']===$t['digest'],409,'delivery_receipt_binding_mismatch');
   $pub=base64_decode($r['receipt_public_key'],true);$rawSig=base64_decode($sig,true);$canonical=$b;ksort($canonical,SORT_STRING);
   R::require(function_exists('sodium_crypto_sign_verify_detached')&&is_string($pub)&&strlen($pub)===32&&is_string($rawSig)&&strlen($rawSig)===64&&base64_encode($rawSig)===$sig&&sodium_crypto_sign_verify_detached($rawSig,json_encode($canonical,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$pub),403,'national_receipt_signature_rejected');
   $digest=ClaimPolicy::digest($b);$old=$this->db->fetchAssociative('SELECT digest FROM cm_cpeu_events WHERE task_id=? AND event_key=?',[$task,$key]);
   if($old){R::require(hash_equals($old['digest'],$digest),409,'gateway_event_conflict');return $this->result($task,$t['status'])+['replayed'=>true];}
   R::require($t['status']==='dispatched',409,'submission_not_awaiting_receipt');
   $next=match($status){'accepted'=>'transmission_accepted','rejected'=>'rejected',default=>'dispatched'};
   if($next!=='dispatched')$this->transition($t,$next);
   $this->event($r,$task,$actor,'gateway_'.$status,$ref,$key,$digest,$b,$sig);$this->a->audit($r['provider_id'],$actor,'gateway.'.$status,['id'=>$task]);return $this->result($task,$next)+['replayed'=>false];
  });
 }
}
