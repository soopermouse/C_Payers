<?php
declare(strict_types=1);
namespace App\CPayers\Application;
use Doctrine\DBAL\Connection;
use App\Claims\Application\{ClaimPolicy,ClaimsLedger};
use App\Funding\Application\GovernmentFunding;

final class PayerService {
 private const FIELDS=[
  'agreement.propose'=>['provider_id','contract_ref','confirm'],
  'agreement.accept'=>['provider_id','agreement_id','confirm'],
  'funding.review'=>['funding_id','decision','evidence_ref','confirm'],
  'plan.create'=>['service_code','currency','max_minor','start_date','end_date','terms_ref','authority_ref','confirm'],
  'plan.activate'=>['plan_id','confirm'],'plan.suspend'=>['plan_id','evidence_ref','confirm'],
  'coverage.request'=>['patient_id','plan_id','terms_ref','member_ref','confirm'],
  'coverage.review'=>['coverage_id','decision','evidence_ref','confirm'],
  'coverage.suspend'=>['coverage_id','evidence_ref','confirm'],
  'coverage.withdraw'=>['patient_id','coverage_id','confirm'],
  'claim.decide'=>['share_id','decision','coverage_id','reason','evidence_ref','confirm'],
  'claim.reopen'=>['share_id','evidence_ref','confirm'],
  'claim.respond'=>['provider_id','share_id','decision_id','evidence_ref','confirm'],
  'remittance.propose'=>['share_id','amount_minor','currency','external_ref','evidence_ref','settled_on','confirm'],
  'remittance.review'=>['remittance_id','decision','evidence_ref','confirm']
 ];
 public function __construct(private readonly Connection $db,private readonly PayerAuthority $a,private readonly ClaimsLedger $ledger,private readonly GovernmentFunding $funding){}
 private function result(string $id,string $status):array{return ['id'=>$id,'status'=>$status];}
 private function plan(string $org,string $id):array{return $this->a->row($this->db->fetchAssociative('SELECT * FROM cm_cpayers_plans WHERE organization_id=? AND id=? FOR UPDATE',[$org,PayerRules::uuid($id)]));}
 private function coverage(string $org,string $id):array{return $this->a->row($this->db->fetchAssociative('SELECT * FROM cm_cpayers_coverage WHERE organization_id=? AND id=? FOR UPDATE',[$org,PayerRules::uuid($id)]));}
 private function now():string{return (string)$this->db->fetchOne("SELECT CAST(clock_timestamp() AT TIME ZONE 'UTC' AS date)");}
 public function mutate(string $org,string $actor,string $token,string $operation,array $body,string $key):array{
  PayerRules::require(isset(self::FIELDS[$operation]),422,'invalid_operation');
  PayerRules::fields($body,self::FIELDS[$operation]);PayerRules::confirm($body['confirm']);PayerRules::ref($key);
  return $this->db->transactional(function()use($org,$actor,$token,$operation,$body,$key){
   $this->a->start($actor,$token);$payer=$operation==='coverage.withdraw'?$this->a->withdrawalPayer($org):$this->a->payer($org);
   // All writes, including first creation, hold the payer organization row lock
   // before checking idempotency. Provider response does not acquire provider write lock.
   if(in_array($operation,['coverage.request','coverage.withdraw'],true)){
    $this->a->owner(PayerRules::uuid($body['patient_id']),$actor);
   }elseif(in_array($operation,['claim.respond','agreement.accept'],true)){
    $provider=$this->a->verified(PayerRules::uuid($body['provider_id']));
    PayerRules::require(in_array($provider['type'],PayerRules::PROVIDERS,true),403,'provider_required');
    $this->a->membership($provider['id'],$actor,$operation==='agreement.accept'?PayerRules::ADMIN:PayerRules::FINANCE);
    if($operation==='claim.respond'){
    $s=$this->a->share($payer,PayerRules::uuid($body['share_id']));
    PayerRules::require($s['provider_organization_id']===$provider['id'],404,'not_authorized_or_not_found');
    }
   }else{
    $this->a->membership($org,$actor,str_starts_with($operation,'plan.')||in_array($operation,['agreement.propose','funding.review'],true)||$operation==='remittance.review'||$operation==='coverage.suspend'?PayerRules::ADMIN:PayerRules::FINANCE);
   }
   $digest=ClaimPolicy::digest(['operation'=>$operation,'body'=>$body]);
   $old=$this->db->fetchAssociative('SELECT digest,response FROM cm_cpayers_receipts WHERE organization_id=? AND actor_id=? AND client_key=?',[$org,$actor,$key]);
   if($old){
    PayerRules::require(hash_equals($old['digest'],$digest),409,'idempotency_conflict');
    return json_decode($old['response'],true,16,JSON_THROW_ON_ERROR)+['replayed'=>true];
   }
   $r=match($operation){
    'agreement.propose','agreement.accept'=>$this->agreement($payer,$actor,$operation,$body),
    'funding.review'=>$this->reviewFunding($payer,$actor,$body),
    'plan.create'=>$this->createPlan($org,$actor,$body),
    'plan.activate','plan.suspend'=>$this->changePlan($org,$actor,$operation,$body),
    'coverage.request'=>$this->requestCoverage($payer,$actor,$body),
    'coverage.review','coverage.withdraw','coverage.suspend'=>$this->changeCoverage($org,$actor,$operation,$body),
    'claim.decide','claim.reopen'=>$this->decide($payer,$actor,$operation,$body),
    'claim.respond'=>$this->respond($payer,$actor,$body),
    'remittance.propose'=>$this->propose($payer,$actor,$body),
    'remittance.review'=>$this->review($payer,$actor,$body)
   };
   $this->db->insert('cm_cpayers_receipts',['organization_id'=>$org,'actor_id'=>$actor,'client_key'=>$key,'digest'=>$digest,'response'=>json_encode($r,JSON_THROW_ON_ERROR)]);
   $this->a->audit($org,$actor,$operation,['id'=>$r['id'],'status'=>$r['status']],$body['patient_id']??null);
   return $r+['replayed'=>false];
  });
 }
 private function agreement(array $payer,string $actor,string $op,array $b):array{
  $provider=$this->a->verified(PayerRules::uuid($b['provider_id']));
  PayerRules::require(in_array($provider['type'],PayerRules::PROVIDERS,true)&&$provider['country_code']===$payer['country_code'],422,'provider_country_mismatch');
  if($op==='agreement.propose'){
   $ref=PayerRules::ref($b['contract_ref']);
   PayerRules::require($this->db->fetchOne("SELECT 1 FROM cm_claim_payer_agreements WHERE payer_organization_id=? AND provider_organization_id=? AND contract_reference=? AND status IN ('proposed','active')",[$payer['id'],$provider['id'],$ref])===false,409,'agreement_already_exists');
   $a=$this->ledger->agreement($provider['id'],$payer['id'],$payer['country_code'],$ref,$actor);
   return $this->result($a['id'],'proposed');
  }
  $id=PayerRules::uuid($b['agreement_id']);
  $a=$this->a->row($this->db->fetchAssociative("SELECT * FROM cm_claim_payer_agreements WHERE id=? AND payer_organization_id=? AND provider_organization_id=? AND country_code=? FOR UPDATE",[$id,$payer['id'],$provider['id'],$payer['country_code']]));
  PayerRules::require($a['created_by_user_id']!==$actor,403,'independent_agreement_acceptance_required');
  $this->a->subscribed($provider['id']);
  PayerRules::require($this->ledger->acceptAgreement($id,$payer['id'],$actor),409,'agreement_not_available');
  return $this->result($id,'active');
 }
 private function reviewFunding(array $payer,string $actor,array $b):array{
  PayerRules::require($payer['type']==='government',403,'government_funding_only');
  $id=PayerRules::uuid($b['funding_id']);$ref=PayerRules::ref($b['evidence_ref']);
  $decision=PayerRules::choice($b['decision'],['approve','reject']);
  $f=$this->a->row($this->db->fetchAssociative("SELECT f.*,p.user_id,p.country_code FROM cm_patient_funding f JOIN patients p ON p.id=f.patient_id WHERE f.id=? AND f.organization_id=? AND f.status='pending' FOR UPDATE OF f FOR SHARE OF p",[$id,$payer['id']]));
  PayerRules::require($f['user_id']!==$actor,403,'independent_funding_review_required');
  if($decision==='approve'){
   PayerRules::require($f['user_id']!==null&&$f['audit_terms_accepted_by_user_id']===$f['user_id']&&$f['audit_terms_accepted_at']!==null&&$f['country_code']===$payer['country_code']&&$this->db->fetchOne("SELECT id FROM cm_programme_audit_frameworks WHERE organization_id=? AND terms_version=? AND country_code=? AND enabled=TRUE AND valid_from<=clock_timestamp() AND (valid_until IS NULL OR valid_until>clock_timestamp()) ORDER BY id LIMIT 1 FOR SHARE",[$payer['id'],$f['terms_version'],$payer['country_code']])!==false,409,'programme_terms_no_longer_current');
  }
  $ok=$decision==='approve'?$this->funding->approve($id,$payer['id']):$this->funding->reject($id,$payer['id']);
  PayerRules::require($ok,409,'funding_not_pending');
  $this->a->audit($payer['id'],$actor,'funding.review-evidence',['id'=>$id,'evidence_ref'=>$ref,'decision'=>$decision]);
  return $this->result($id,$decision==='approve'?'active':'rejected');
 }
 private function createPlan(string $org,string $actor,array $b):array{
  $start=PayerRules::date($b['start_date']);$end=PayerRules::date($b['end_date']);
  PayerRules::require($start<=$end&&$end>=$this->now(),422,'invalid_coverage_window');
  $id=$this->a->id();
  $this->db->insert('cm_cpayers_plans',['id'=>$id,'organization_id'=>$org,'service_code'=>PayerRules::service($b['service_code']),'currency'=>PayerRules::currency($b['currency']),'max_minor'=>PayerRules::amount($b['max_minor']),'start_date'=>$start,'end_date'=>$end,'terms_ref'=>PayerRules::ref($b['terms_ref']),'authority_ref'=>PayerRules::ref($b['authority_ref']),'created_by'=>$actor,'status'=>'draft']);
  return $this->result($id,'draft');
 }
 private function changePlan(string $org,string $actor,string $op,array $b):array{
  $p=$this->plan($org,PayerRules::uuid($b['plan_id']));
  if($op==='plan.activate'){
   PayerRules::require($p['status']==='draft'&&$p['end_date']>=$this->now(),409,'plan_not_activatable');
   PayerRules::require($p['created_by']!==$actor,403,'independent_plan_reviewer_required');
   $this->db->update('cm_cpayers_plans',['status'=>'active','approved_by'=>$actor],['id'=>$p['id']]);
   return $this->result($p['id'],'active');
  }
  $ref=PayerRules::ref($b['evidence_ref']);
  PayerRules::require(in_array($p['status'],['draft','active'],true),409,'plan_not_suspendable');
  $this->db->update('cm_cpayers_plans',['status'=>'suspended'],['id'=>$p['id']]);
  $this->a->audit($org,$actor,'plan.suspension-evidence',['id'=>$p['id'],'evidence_ref'=>$ref]);
  return $this->result($p['id'],'suspended');
 }
 private function requestCoverage(array $payer,string $actor,array $b):array{
  $patient=$this->a->owner(PayerRules::uuid($b['patient_id']),$actor);$p=$this->plan($payer['id'],PayerRules::uuid($b['plan_id']));
  PayerRules::require($p['status']==='active'&&$p['end_date']>=$this->now()&&$p['terms_ref']===PayerRules::ref($b['terms_ref'])&&$patient['country_code']===$payer['country_code'],409,'plan_or_terms_unavailable');
  PayerRules::require($this->db->fetchOne("SELECT 1 FROM cm_cpayers_coverage WHERE organization_id=? AND patient_id=? AND plan_id=? AND status IN ('requested','active')",[$payer['id'],$patient['id'],$p['id']])===false,409,'coverage_already_requested');
  $id=$this->a->id();
  $this->db->insert('cm_cpayers_coverage',['id'=>$id,'organization_id'=>$payer['id'],'patient_id'=>$patient['id'],'plan_id'=>$p['id'],'requested_by'=>$actor,'member_ref'=>PayerRules::ref($b['member_ref']),'status'=>'requested']);
  return $this->result($id,'requested');
 }
 private function changeCoverage(string $org,string $actor,string $op,array $b):array{
  $c=$this->coverage($org,PayerRules::uuid($b['coverage_id']));
  if($op==='coverage.withdraw'){
   PayerRules::require($c['patient_id']===PayerRules::uuid($b['patient_id']),404,'not_authorized_or_not_found');
   $this->a->owner($c['patient_id'],$actor);
   PayerRules::require(in_array($c['status'],['requested','active','suspended'],true),409,'coverage_not_withdrawable');$status='withdrawn';
   $this->db->update('cm_cpayers_coverage',['status'=>$status],['id'=>$c['id']]);
  }else{
   PayerRules::require($c['requested_by']!==$actor&&$this->db->fetchOne("SELECT 1 FROM patients WHERE id=? AND user_id=? FOR SHARE",[$c['patient_id'],$actor])===false,403,'independent_coverage_reviewer_required');
   $ref=PayerRules::ref($b['evidence_ref']);
   if($op==='coverage.review'){
    PayerRules::require($c['status']==='requested',409,'coverage_not_reviewable');
    $status=PayerRules::choice($b['decision'],['active','declined']);
    if($status==='active'){
     $p=$this->plan($org,$c['plan_id']);
     PayerRules::require($this->db->fetchOne("SELECT 1 FROM cm_cpayers_coverage WHERE organization_id=? AND plan_id=? AND member_ref=? AND status='active' AND id<>?",[$org,$p['id'],$c['member_ref'],$c['id']])===false,409,'payer_member_reference_already_active');
     PayerRules::require($p['status']==='active'&&$p['end_date']>=$this->now()&&$this->db->fetchOne("SELECT 1 FROM patients p JOIN users u ON u.id=p.user_id WHERE p.id=? AND p.user_id=? AND u.status='active' FOR SHARE OF p,u",[$c['patient_id'],$c['requested_by']])!==false,409,'coverage_authority_no_longer_current');
    }
   }else{
    PayerRules::require($c['status']==='active',409,'coverage_not_suspendable');$status='suspended';
   }
   $this->db->executeStatement('UPDATE cm_cpayers_coverage SET status=?,reviewed_by=?,evidence_ref=?,reviewed_at=clock_timestamp() WHERE id=?',[$status,$actor,$ref,$c['id']]);
   $this->a->audit($org,$actor,'coverage.review-evidence',['id'=>$c['id'],'decision'=>$status,'evidence_ref'=>$ref]);
  }
  return $this->result($c['id'],$status);
 }
 private function decide(array $payer,string $actor,string $op,array $b):array{
  $org=$payer['id'];$s=$this->a->share($payer,PayerRules::uuid($b['share_id']));
  $this->a->independent($s,$actor);$previous=$this->a->latest($org,$s['id']);$ref=PayerRules::ref($b['evidence_ref']);
  PayerRules::require(in_array($s['status'],['exported','partially_reconciled'],true)&&(int)$s['paid_cents']<(int)$s['amount_cents'],409,'share_not_reviewable');
  $coverage=null;
  if($op==='claim.reopen'){
   PayerRules::require($previous!==null&&in_array($previous['decision'],['approved','declined','needs_information'],true)&&$previous['actor_id']!==$actor&&(int)$s['paid_cents']===0,409,'independent_reopen_before_payment_required');
   PayerRules::require($this->db->fetchOne("SELECT 1 FROM cm_cpayers_remittances r LEFT JOIN cm_cpayers_remittance_reviews v ON v.organization_id=r.organization_id AND v.remittance_id=r.id WHERE r.organization_id=? AND r.share_id=? AND v.id IS NULL",[$org,$s['id']])===false,409,'unreviewed_remittance_exists');
   $decision='reopened';$reason='independent_reconsideration';
  }else{
   PayerRules::require($previous===null||$previous['decision']==='reopened'||($previous['decision']==='needs_information'&&$this->db->fetchOne('SELECT 1 FROM cm_cpayers_responses WHERE organization_id=? AND decision_id=?',[$org,$previous['id']])!==false),409,'review_state_conflict');
   $decision=PayerRules::choice($b['decision'],['approved','declined','needs_information']);
   $allowed=match($decision){'approved'=>['coverage_verified'],'declined'=>['not_covered','contract_mismatch','evidence_not_accepted','other_reviewed'],'needs_information'=>['coverage_evidence_required','provider_evidence_required','allocation_query']};
   $reason=PayerRules::choice($b['reason'],$allowed);
   if($decision==='approved'){
    $coverage=PayerRules::uuid($b['coverage_id']);$eligible=$this->a->eligibility($payer,$s,$this->a->source($payer,$s));
    PayerRules::require(in_array($coverage,array_column($eligible,'coverage_id'),true),409,'eligible_coverage_required');
   }else{
    PayerRules::require($b['coverage_id']===null&&(int)$s['paid_cents']===0,409,'non_payment_decision_requires_unpaid_share');
   }
  }
  $id=$this->a->id();$this->db->insert('cm_cpayers_decisions',['id'=>$id,'organization_id'=>$org,'share_id'=>$s['id'],'coverage_id'=>$coverage,'sequence'=>($previous===null?1:(int)$previous['sequence']+1),'decision'=>$decision,'reason'=>$reason,'evidence_ref'=>$ref,'actor_id'=>$actor,'amount_minor'=>(int)$s['amount_cents'],'currency'=>$s['currency']]);
  return $this->result($id,$decision);
 }
 private function respond(array $payer,string $actor,array $b):array{
  $s=$this->a->share($payer,PayerRules::uuid($b['share_id']));$d=$this->a->latest($payer['id'],$s['id']);
  PayerRules::require($s['provider_organization_id']===PayerRules::uuid($b['provider_id'])&&$d!==null&&$d['id']===PayerRules::uuid($b['decision_id'])&&in_array($d['decision'],['declined','needs_information'],true),409,'response_state_conflict');
  $id=$this->a->id();$this->db->insert('cm_cpayers_responses',['id'=>$id,'organization_id'=>$payer['id'],'decision_id'=>$d['id'],'provider_id'=>$s['provider_organization_id'],'actor_id'=>$actor,'evidence_ref'=>PayerRules::ref($b['evidence_ref'])]);
  return $this->result($id,'received');
 }
 private function payable(array $payer,array $s,string $actor):array{
  $this->a->independent($s,$actor);$d=$this->a->latest($payer['id'],$s['id']);
  PayerRules::require($d!==null&&$d['decision']==='approved'&&(int)$d['amount_minor']===(int)$s['amount_cents']&&$d['currency']===$s['currency']&&in_array($s['status'],['exported','partially_reconciled'],true),409,'approved_unsettled_share_required');
  // Do not infer settlement authority from plan approval alone; source must remain current.
  $this->a->source($payer,$s);
  return $d;
 }
 private function propose(array $payer,string $actor,array $b):array{
  $s=$this->a->share($payer,PayerRules::uuid($b['share_id']));$d=$this->payable($payer,$s,$actor);
  $amount=PayerRules::amount($b['amount_minor']);$currency=PayerRules::currency($b['currency']);$ref=PayerRules::ref($b['external_ref']);
  $settled=PayerRules::date($b['settled_on']);
  PayerRules::require($currency===$s['currency']&&$settled<=$this->now(),422,'invalid_remittance_currency_or_date');
  $pending=(int)$this->db->fetchOne("SELECT COALESCE(SUM(r.amount_minor),0) FROM cm_cpayers_remittances r LEFT JOIN cm_cpayers_remittance_reviews v ON v.organization_id=r.organization_id AND v.remittance_id=r.id WHERE r.organization_id=? AND r.share_id=? AND v.id IS NULL",[$payer['id'],$s['id']]);
  PayerRules::require($amount+$pending<=(int)$s['amount_cents']-(int)$s['paid_cents'],409,'remittance_exceeds_outstanding');
  PayerRules::require($this->db->fetchOne('SELECT 1 FROM cm_claim_receipts WHERE payer_organization_id=? AND external_reference=?',[$payer['id'],$ref])===false,409,'external_reference_already_recorded');
  $id=$this->a->id();
  $this->db->insert('cm_cpayers_remittances',['id'=>$id,'organization_id'=>$payer['id'],'share_id'=>$s['id'],'decision_id'=>$d['id'],'proposed_by'=>$actor,'amount_minor'=>$amount,'currency'=>$currency,'external_ref'=>$ref,'evidence_ref'=>PayerRules::ref($b['evidence_ref']),'settled_on'=>$settled]);
  return $this->result($id,'pending_review');
 }
 private function review(array $payer,string $actor,array $b):array{
  $org=$payer['id'];$r=$this->a->row($this->db->fetchAssociative('SELECT * FROM cm_cpayers_remittances WHERE organization_id=? AND id=? FOR UPDATE',[$org,PayerRules::uuid($b['remittance_id'])]));
  PayerRules::require($r['proposed_by']!==$actor,403,'independent_remittance_reviewer_required');
  PayerRules::require($this->db->fetchOne('SELECT 1 FROM cm_cpayers_remittance_reviews WHERE organization_id=? AND remittance_id=?',[$org,$r['id']])===false,409,'remittance_already_reviewed');
  $decision=PayerRules::choice($b['decision'],['accepted','declined']);$ref=PayerRules::ref($b['evidence_ref']);
  if($decision==='accepted'){
   $s=$this->a->share($payer,$r['share_id']);$latest=$this->payable($payer,$s,$actor);
   PayerRules::require($latest['id']===$r['decision_id']&&(int)$r['amount_minor']<=(int)$s['amount_cents']-(int)$s['paid_cents'],409,'remittance_no_longer_payable');
  }
  $this->db->insert('cm_cpayers_remittance_reviews',['id'=>$this->a->id(),'organization_id'=>$org,'remittance_id'=>$r['id'],'reviewer_id'=>$actor,'decision'=>$decision,'evidence_ref'=>$ref]);
  if($decision==='accepted'){
   // The Core ledger owns receipt insertion, share balance and whole-claim reconciliation.
   $result=$this->ledger->receipt($s['claim_id'],$s['id'],$org,$actor,(int)$r['amount_minor'],$r['external_ref']);
   return $this->result($r['id'],'recorded')+['reconciliation'=>$result];
  }
  return $this->result($r['id'],'declined');
 }
 public function organizations(string $actor,string $token):array{
  return $this->db->transactional(function()use($actor,$token){
   $this->a->start($actor,$token);
   $payers=$this->db->fetchAllAssociative("SELECT o.id,o.name,o.type,m.role FROM organizations o JOIN cm_cpayers_installations i ON i.organization_id=o.id JOIN cm_organization_verifications v ON v.organization_id=o.id JOIN organization_memberships m ON m.organization_id=o.id WHERE i.enabled AND v.status='verified' AND o.status='active' AND m.user_id=? AND m.status='active' AND m.role IN ('owner','administrator','billing','auditor') ORDER BY o.name,o.id LIMIT 100",[$actor]);
   $providers=$this->db->fetchAllAssociative("SELECT o.id,o.name FROM organizations o JOIN organization_memberships m ON m.organization_id=o.id JOIN cm_organization_verifications v ON v.organization_id=o.id WHERE o.status='active' AND v.status='verified' AND o.type NOT IN ('government','insurer') AND m.user_id=? AND m.status='active' AND m.role IN ('owner','administrator','billing') ORDER BY o.name,o.id LIMIT 100",[$actor]);
   return ['payers'=>$payers,'providers'=>$providers,'patients'=>$this->db->fetchAllAssociative('SELECT id,country_code FROM patients WHERE user_id=? ORDER BY id LIMIT 100',[$actor])];
  });
 }
 public function directory(string $actor,string $token,int $offset):array{
  PayerRules::limit($offset);
  return $this->db->transactional(function()use($actor,$token,$offset){
   $this->a->start($actor,$token);
   return ['items'=>$this->db->fetchAllAssociative("SELECT p.id,p.organization_id,o.name,o.country_code,p.service_code,p.currency,p.max_minor,p.start_date,p.end_date,p.terms_ref FROM cm_cpayers_plans p JOIN cm_cpayers_installations i ON i.organization_id=p.organization_id JOIN organizations o ON o.id=i.organization_id JOIN cm_organization_verifications v ON v.organization_id=o.id WHERE p.status='active' AND i.enabled AND o.status='active' AND v.status='verified' AND p.end_date>=CAST(clock_timestamp() AT TIME ZONE 'UTC' AS date) ORDER BY o.name,p.id LIMIT 100 OFFSET ".$offset)];
  });
 }
 public function patientView(string $patient,string $actor,string $token,int $offset):array{
  PayerRules::limit($offset);
  return $this->db->transactional(function()use($patient,$actor,$token,$offset){
   $this->a->start($actor,$token);$this->a->owner($patient,$actor);
   $this->a->audit(null,$actor,'patient-view',[],$patient);
   return ['coverage'=>$this->db->fetchAllAssociative("SELECT e.id,e.organization_id,o.name,e.plan_id,e.status,e.member_ref,p.service_code,p.currency,p.max_minor,p.start_date,p.end_date,p.status AS plan_status FROM cm_cpayers_coverage e JOIN cm_cpayers_plans p ON p.organization_id=e.organization_id AND p.id=e.plan_id JOIN organizations o ON o.id=e.organization_id WHERE e.patient_id=? ORDER BY e.created_at DESC,e.id LIMIT 100 OFFSET ".$offset,[$patient]),
   'claims'=>$this->db->fetchAllAssociative("SELECT c.id AS claim_id,c.provider_organization_id,c.service_code,c.currency,c.total_cents,c.status AS ledger_status,s.payer_type,s.amount_cents,s.paid_cents,d.decision FROM cm_care_claims c JOIN cm_claim_shares s ON s.claim_id=c.id LEFT JOIN LATERAL (SELECT decision FROM cm_cpayers_decisions WHERE organization_id=s.payer_organization_id AND share_id=s.id ORDER BY sequence DESC LIMIT 1) d ON TRUE WHERE c.patient_id=? ORDER BY c.created_at DESC,s.id LIMIT 100 OFFSET ".$offset,[$patient]),'cachemed_account_charge_minor'=>0];
  });
 }
 public function providerView(string $provider,string $actor,string $token,int $offset,bool $agreements=false):array{
  PayerRules::limit($offset);
  return $this->db->transactional(function()use($provider,$actor,$token,$offset,$agreements){
   $this->a->start($actor,$token);$o=$this->a->verified($provider);
   PayerRules::require(in_array($o['type'],PayerRules::PROVIDERS,true),403,'provider_required');$this->a->membership($provider,$actor,PayerRules::FINANCE);
   if($agreements){
    $items=$this->db->fetchAllAssociative("SELECT a.id,a.payer_organization_id,a.country_code,a.contract_reference,a.status,a.created_at FROM cm_claim_payer_agreements a JOIN cm_cpayers_installations i ON i.organization_id=a.payer_organization_id WHERE a.provider_organization_id=? ORDER BY a.created_at DESC,a.id LIMIT 100 OFFSET ".$offset,[$provider]);
    $this->a->audit($provider,$actor,'provider-agreements',['count'=>count($items)]);return ['items'=>$items];
   }
   $items=$this->db->fetchAllAssociative("SELECT c.id AS claim_id,s.id AS share_id,s.payer_organization_id,c.service_code,c.currency,s.amount_cents,s.paid_cents,c.status AS ledger_status,d.id AS decision_id,d.decision,d.reason,(r.id IS NOT NULL) AS response_received FROM cm_care_claims c JOIN cm_claim_shares s ON s.claim_id=c.id JOIN cm_cpayers_installations i ON i.organization_id=s.payer_organization_id LEFT JOIN LATERAL (SELECT id,decision,reason FROM cm_cpayers_decisions WHERE organization_id=i.organization_id AND share_id=s.id ORDER BY sequence DESC LIMIT 1) d ON TRUE LEFT JOIN cm_cpayers_responses r ON r.organization_id=i.organization_id AND r.decision_id=d.id WHERE c.provider_organization_id=? AND s.payer_type IN ('statutory','insurer') AND c.status IN ('exported','partially_reconciled','reconciled','rejected') ORDER BY c.created_at DESC,s.id LIMIT 100 OFFSET ".$offset,[$provider]);
   $this->a->audit($provider,$actor,'provider-view',['count'=>count($items)]);return ['items'=>$items];
  });
 }
 public function view(string $org,string $actor,string $token,string $view,int $offset,string $month):array{
  PayerRules::limit($offset);PayerRules::month($month);
  return $this->db->transactional(function()use($org,$actor,$token,$view,$offset,$month){
   $this->a->start($actor,$token);$payer=$this->a->payer($org);$this->a->membership($org,$actor,PayerRules::STAFF);
   $type=$payer['type']==='government'?'statutory':'insurer';$page=' LIMIT 100 OFFSET '.$offset;
   $items=match($view){
    'agreements'=>$this->db->fetchAllAssociative('SELECT id,provider_organization_id,country_code,contract_reference,status,created_at FROM cm_claim_payer_agreements WHERE payer_organization_id=? ORDER BY created_at DESC,id'.$page,[$org]),
    'funding-pending'=>$payer['type']==='government'?$this->db->fetchAllAssociative("SELECT id,requested_at,terms_version,status FROM cm_patient_funding WHERE organization_id=? AND status='pending' ORDER BY requested_at,id".$page,[$org]):throw new PayerException(403,'government_funding_only'),
    'plans'=>$this->db->fetchAllAssociative('SELECT id,service_code,currency,max_minor,start_date,end_date,terms_ref,authority_ref,status,created_at FROM cm_cpayers_plans WHERE organization_id=? ORDER BY created_at DESC,id'.$page,[$org]),
    'coverage'=>$this->db->fetchAllAssociative('SELECT e.id,e.plan_id,e.status,e.member_ref,p.service_code,p.currency,p.max_minor,p.start_date,p.end_date,e.created_at,e.reviewed_at,e.evidence_ref FROM cm_cpayers_coverage e JOIN cm_cpayers_plans p ON p.organization_id=e.organization_id AND p.id=e.plan_id WHERE e.organization_id=? ORDER BY e.created_at DESC,e.id'.$page,[$org]),
    'claims'=>$this->db->fetchAllAssociative("SELECT c.id AS claim_id,s.id AS share_id,c.provider_organization_id,c.service_code,c.currency,c.status AS ledger_status,c.created_at,s.amount_cents,s.paid_cents,d.id AS decision_id,COALESCE(d.decision,'unreviewed') AS decision,d.reason,r.evidence_ref AS provider_response_reference FROM cm_claim_shares s JOIN cm_care_claims c ON c.id=s.claim_id LEFT JOIN LATERAL (SELECT id,decision,reason FROM cm_cpayers_decisions WHERE organization_id=s.payer_organization_id AND share_id=s.id ORDER BY sequence DESC LIMIT 1) d ON TRUE LEFT JOIN cm_cpayers_responses r ON r.organization_id=s.payer_organization_id AND r.decision_id=d.id WHERE s.payer_organization_id=? AND s.payer_type=? AND c.status IN ('exported','partially_reconciled','reconciled','rejected') ORDER BY c.created_at DESC,s.id".$page,[$org,$type]),
    'remittances'=>$this->db->fetchAllAssociative("SELECT r.id,r.share_id,r.amount_minor,r.currency,r.external_ref,r.evidence_ref,r.settled_on,COALESCE(v.decision,'pending_review') AS review_status,q.id AS core_receipt_id FROM cm_cpayers_remittances r LEFT JOIN cm_cpayers_remittance_reviews v ON v.organization_id=r.organization_id AND v.remittance_id=r.id LEFT JOIN cm_claim_receipts q ON q.payer_organization_id=r.organization_id AND q.external_reference=r.external_ref WHERE r.organization_id=? ORDER BY r.created_at DESC,r.id".$page,[$org]),
    'report'=>$this->report($org,$type,$month),
    'reconciliation-report'=>$this->reconciliationReport($org,$type,$month),
    'funding'=>$this->funding($org,$payer['type'],$month),
    'audit'=>$this->db->fetchAllAssociative("SELECT id,action,occurred_at,metadata FROM audit_events WHERE organization_id=? AND action LIKE 'c-payers.%' ORDER BY occurred_at DESC,id".$page,[$org]),
    default=>throw new PayerException(422,'invalid_view')
   };
   $this->a->audit($org,$actor,'view.'.$view,['count'=>count($items)]);
   return ['items'=>$items,'offset'=>$offset,'month'=>$month];
  });
 }
 public function eligibility(string $org,string $share,string $actor,string $token):array{
  return $this->db->transactional(function()use($org,$share,$actor,$token){
   $this->a->start($actor,$token);$payer=$this->a->payer($org);$this->a->membership($org,$actor,PayerRules::STAFF);
   $s=$this->a->share($payer,$share);$items=$this->a->eligibility($payer,$s,$this->a->source($payer,$s));
   $this->a->audit($org,$actor,'eligibility.checked',['share_id'=>$share,'matching_count'=>count($items)]);
   return ['items'=>$items,'notice'=>'Matching recorded coverage is not an automatic reimbursement decision.'];
  });
 }
 private function report(string $org,string $type,string $month):array{
  [$start,$end]=GovernmentFunding::monthBounds($month);
  return $this->db->fetchAllAssociative("SELECT c.currency,COUNT(*) AS shares,SUM(s.amount_cents) AS allocated_minor,SUM(s.paid_cents) AS received_to_date_minor,SUM(s.amount_cents-s.paid_cents) AS outstanding_to_date_minor,COUNT(*) FILTER(WHERE d.decision='approved') AS approved,COUNT(*) FILTER(WHERE d.decision='declined') AS declined,COUNT(*) FILTER(WHERE d.decision IS NULL OR d.decision IN ('needs_information','reopened')) AS awaiting_review FROM cm_claim_shares s JOIN cm_care_claims c ON c.id=s.claim_id LEFT JOIN LATERAL (SELECT decision FROM cm_cpayers_decisions WHERE organization_id=s.payer_organization_id AND share_id=s.id ORDER BY sequence DESC LIMIT 1) d ON TRUE WHERE s.payer_organization_id=? AND s.payer_type=? AND c.status IN ('exported','partially_reconciled','reconciled') AND c.created_at>=? AND c.created_at<? GROUP BY c.currency ORDER BY c.currency",[$org,$type,$start,$end]);
 }
 private function reconciliationReport(string $org,string $type,string $month):array{
  [$start,$end]=GovernmentFunding::monthBounds($month);
  return $this->db->fetchAllAssociative("WITH posted AS (
   SELECT c.currency,COUNT(*) AS receipt_count,SUM(q.amount_cents) AS posted_minor
   FROM cm_claim_receipts q JOIN cm_claim_shares s ON s.id=q.claim_share_id JOIN cm_care_claims c ON c.id=s.claim_id
   WHERE q.payer_organization_id=? AND s.payer_organization_id=? AND s.payer_type=? AND q.recorded_at>=? AND q.recorded_at<? GROUP BY c.currency
  ),settled AS (
   SELECT r.currency,COUNT(*) AS reviewed_count,SUM(q.amount_cents) AS externally_settled_minor
   FROM cm_cpayers_remittances r JOIN cm_cpayers_remittance_reviews v ON v.organization_id=r.organization_id AND v.remittance_id=r.id AND v.decision='accepted'
   JOIN cm_claim_receipts q ON q.payer_organization_id=r.organization_id AND q.external_reference=r.external_ref AND q.claim_share_id=r.share_id
   WHERE r.organization_id=? AND r.settled_on>=CAST(? AS date) AND r.settled_on<CAST(? AS date) GROUP BY r.currency
  ) SELECT COALESCE(p.currency,s.currency) AS currency,COALESCE(p.receipt_count,0) AS receipt_count,COALESCE(p.posted_minor,0) AS ledger_posted_minor,COALESCE(s.reviewed_count,0) AS reviewed_count,COALESCE(s.externally_settled_minor,0) AS externally_settled_minor FROM posted p FULL JOIN settled s ON p.currency=s.currency ORDER BY currency",[$org,$org,$type,$start,$end,$org,$start,$end]);
 }
 private function funding(string $org,string $type,string $month):array{
  PayerRules::require($type==='government',403,'government_funding_only');
  return [['month'=>$month,'enrolled_records'=>$this->funding->enrolledCount($org,$month),'pending_requests'=>count($this->funding->pendingForOrg($org)),'pending_count_capped_at'=>100,'platform_invoices'=>$this->db->fetchAllAssociative('SELECT currency,amount_cents,quantity,status FROM cm_invoice_drafts WHERE organization_id=? AND month=? ORDER BY id LIMIT 100',[$org,$month])]];
 }
}
