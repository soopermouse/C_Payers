<?php
declare(strict_types=1);
namespace App\CPayers\Application;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;
use App\Claims\Application\ClaimsFeatureFlag;
use App\Billing\Application\SubscriptionEntitlement;
final class PayerAuthority {
 public function __construct(private readonly Connection $db,private readonly ClaimsFeatureFlag $claims,private readonly SubscriptionEntitlement $subscriptions){}
 public function id():string{return (string)Uuid::v7();}
 public function row(array|false $r):array{PayerRules::require($r!==false,404,'not_authorized_or_not_found');return $r;}
 public function start(string $actor,string $token):void{
  PayerRules::require(PayerRules::enabled()&&$this->claims->enabled(),503,'c_payers_disabled');
  PayerRules::uuid($actor);
  $this->db->executeStatement("SET LOCAL lock_timeout='3s'");
  $this->db->executeStatement("SET LOCAL statement_timeout='15s'");
  PayerRules::require($this->db->fetchOne('SHOW transaction_isolation')==='read committed',503,'read_committed_required');
  PayerRules::require(strlen($token)>=32&&strlen($token)<=256&&$this->db->fetchOne("SELECT t.id FROM api_tokens t JOIN users u ON u.id=t.user_id WHERE u.id=? AND u.status='active' AND t.token_hash=? AND t.revoked_at IS NULL AND t.expires_at>(clock_timestamp() AT TIME ZONE 'UTC') FOR SHARE OF t,u",[$actor,hash('sha256',$token)])!==false,401,'authentication_required');
 }
 public function verified(string $id,bool $exclusive=false):array{
  PayerRules::uuid($id);
  $o=$this->row($this->db->fetchAssociative("SELECT id,name,type,country_code FROM organizations WHERE id=? AND status='active'".($exclusive?' FOR UPDATE':' FOR SHARE'),[$id]));
  PayerRules::require(in_array($o['country_code'],PayerRules::EEA,true)&&$this->db->fetchOne("SELECT organization_id FROM cm_organization_verifications WHERE organization_id=? AND status='verified' FOR SHARE",[$id])!==false,403,'verified_eea_organization_required');
  return $o;
 }
 public function payer(string $org):array{
  $o=$this->verified($org,true);
  PayerRules::require(in_array($o['type'],['government','insurer'],true),403,'payer_organization_required');
  $this->row($this->db->fetchAssociative("SELECT organization_id FROM cm_cpayers_installations WHERE organization_id=? AND enabled=TRUE FOR SHARE",[$org]));
  $this->subscribed($org);
  return $o;
 }
 public function subscribed(string $org):void{
  PayerRules::require($this->db->fetchOne("SELECT id FROM cm_subscriptions WHERE organization_id=? AND status='active' FOR SHARE",[$org])!==false&&$this->subscriptions->active($org),403,'active_subscription_required');
 }
 public function withdrawalPayer(string $org):array{
  PayerRules::uuid($org);
  $o=$this->row($this->db->fetchAssociative("SELECT id,name,type,country_code FROM organizations WHERE id=? FOR UPDATE",[$org]));
  $this->row($this->db->fetchAssociative("SELECT organization_id FROM cm_cpayers_installations WHERE organization_id=? FOR SHARE",[$org]));
  return $o;
 }
 public function membership(string $org,string $actor,array $roles):void{
  $r=$this->db->fetchOne("SELECT m.role FROM organization_memberships m JOIN users u ON u.id=m.user_id WHERE m.organization_id=? AND m.user_id=? AND m.status='active' AND u.status='active' FOR SHARE OF m,u",[$org,$actor]);
  PayerRules::require(is_string($r)&&in_array($r,$roles,true),403,'role_not_authorized');
 }
 public function owner(string $patient,string $actor):array{
  PayerRules::uuid($patient);
  return $this->row($this->db->fetchAssociative("SELECT id,user_id,country_code FROM patients WHERE id=? AND user_id=? FOR SHARE",[$patient,$actor]));
 }
 public function share(array $payer,string $share):array{
  PayerRules::uuid($share);
  $r=$this->row($this->db->fetchAssociative("SELECT s.id,s.claim_id,s.payer_type,s.amount_cents,s.paid_cents,c.provider_organization_id,c.patient_id,c.encounter_id,c.country_code,c.service_code,c.currency,c.status,c.created_by_user_id,c.attested_by_user_id FROM cm_claim_shares s JOIN cm_care_claims c ON c.id=s.claim_id WHERE s.id=? AND s.payer_organization_id=? AND s.payer_type=? AND c.status IN ('exported','partially_reconciled','reconciled') FOR UPDATE OF c,s",[$share,$payer['id'],$payer['type']==='government'?'statutory':'insurer']));
  return $r;
 }
 public function independent(array $share,string $actor):void{
  PayerRules::require($actor!==$share['created_by_user_id']&&$actor!==$share['attested_by_user_id']&&$this->db->fetchOne("SELECT 1 FROM organization_memberships WHERE organization_id=? AND user_id=? AND status='active' FOR SHARE",[$share['provider_organization_id'],$actor])===false&&$this->db->fetchOne("SELECT 1 FROM patients WHERE id=? AND user_id=? FOR SHARE",[$share['patient_id'],$actor])===false,403,'independent_payer_reviewer_required');
 }
 public function source(array $payer,array $share):array{
  $provider=$this->verified($share['provider_organization_id']);
  PayerRules::require(in_array($provider['type'],PayerRules::PROVIDERS,true)&&$share['country_code']===$payer['country_code']&&$provider['country_code']===$share['country_code'],409,'country_or_provider_mismatch');
  PayerRules::require($this->db->fetchOne("SELECT id FROM cm_claim_payer_agreements WHERE provider_organization_id=? AND payer_organization_id=? AND country_code=? AND status='active' ORDER BY id LIMIT 1 FOR SHARE",[$provider['id'],$payer['id'],$share['country_code']])!==false,409,'active_agreement_required');
  $e=$this->row($this->db->fetchAssociative("SELECT e.id,e.recorded_at FROM clinical_encounters e WHERE e.id=? AND e.patient_id=? AND e.provider_organization_id=? AND e.confirmed_at IS NOT NULL AND e.status='active' AND NOT EXISTS (SELECT 1 FROM clinical_encounters n WHERE n.logical_id=e.logical_id AND n.version>e.version) FOR SHARE OF e",[$share['encounter_id'],$share['patient_id'],$provider['id']]));
  PayerRules::require($share['attested_by_user_id']!==null,409,'attestation_required');
  return $e;
 }
 public function eligibility(array $payer,array $share,array $encounter):array{
  return $this->db->fetchAllAssociative("SELECT e.id AS coverage_id,p.id AS plan_id,p.max_minor FROM cm_cpayers_coverage e JOIN cm_cpayers_plans p ON p.organization_id=e.organization_id AND p.id=e.plan_id JOIN patients x ON x.id=e.patient_id JOIN users u ON u.id=x.user_id
   WHERE e.organization_id=? AND e.patient_id=? AND e.status='active' AND e.requested_by=x.user_id AND u.status='active' AND p.status='active'
   AND p.service_code=? AND p.currency=? AND p.max_minor>=? AND CAST(? AS date) BETWEEN p.start_date AND p.end_date
   ORDER BY e.id FOR SHARE OF e,p,x,u",[$payer['id'],$share['patient_id'],$share['service_code'],$share['currency'],(int)$share['amount_cents'],$encounter['recorded_at']]);
 }
 public function latest(string $org,string $share):?array{
  return $this->db->fetchAssociative('SELECT * FROM cm_cpayers_decisions WHERE organization_id=? AND share_id=? ORDER BY sequence DESC LIMIT 1',[$org,$share])?:null;
 }
 public function audit(?string $org,string $actor,string $action,array $meta=[],?string $patient=null):void{
  $this->db->insert('audit_events',['id'=>$this->id(),'actor_user_id'=>$actor,'organization_id'=>$org,'patient_id'=>$patient,'action'=>'c-payers.'.$action,'resource'=>'payer.finance','purpose'=>'reimbursement-administration','outcome'=>'allowed','reason'=>null,'grant_id'=>null,'metadata'=>json_encode($meta,JSON_THROW_ON_ERROR),'occurred_at'=>$this->db->fetchOne("SELECT CAST(clock_timestamp() AT TIME ZONE 'UTC' AS timestamp(0))")]);
 }
}
