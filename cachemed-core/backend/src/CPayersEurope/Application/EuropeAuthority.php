<?php
declare(strict_types=1);
namespace App\CPayersEurope\Application;
use Doctrine\DBAL\Connection;
use App\CPayers\Application\{PayerAuthority as A,PayerRules as R};
final class EuropeAuthority {
 public function __construct(private readonly Connection $db,public readonly A $base){}
 public function start(string $actor,string $token):void{
  R::require(($_SERVER['CACHEMED_CPAYERS_EUROPE_ENABLED']??$_ENV['CACHEMED_CPAYERS_EUROPE_ENABLED']??getenv('CACHEMED_CPAYERS_EUROPE_ENABLED'))==='1',503,'c_payers_europe_disabled');
  $this->base->start($actor,$token);
 }
 public function provider(string $id):array{
  $o=$this->base->verified($id,true);R::require(in_array($o['type'],R::PROVIDERS,true),403,'verified_provider_required');$this->base->subscribed($id);return $o;
 }
 public function route(string $id,bool $enabled=true):array{
  $r=$this->base->row($this->db->fetchAssociative('SELECT * FROM cm_cpeu_routes WHERE id=?',[R::uuid($id)]));
  $this->provider($r['provider_id']);
  $r=$this->base->row($this->db->fetchAssociative('SELECT * FROM cm_cpeu_routes WHERE id=? FOR SHARE',[$id]));
  if($enabled)R::require($this->truth($r['enabled']),409,'country_route_paused');
  if($r['payer_id']!==null&&$enabled){
   $p=$this->base->verified($r['payer_id']);R::require(in_array($p['type'],['government','insurer'],true)&&$p['country_code']===$r['payer_country'],403,'payer_authority_changed');
   $this->base->row($this->db->fetchAssociative('SELECT organization_id FROM cm_cpayers_installations WHERE organization_id=? AND enabled=TRUE FOR SHARE',[$p['id']]));
   $this->base->subscribed($p['id']);
  }
  return $r;
 }
 public function truth(mixed $v):bool{return in_array($v,[true,1,'1','t','true'],true);}
 public function finance(array $r,string $actor):void{$this->base->membership($r['provider_id'],$actor,R::FINANCE);}
 public function admin(array $r,string $actor):void{$this->base->membership($r['provider_id'],$actor,R::ADMIN);}
 public function gateway(array $r,string $actor):void{
  R::require($r['gateway_actor']===$actor,403,'dedicated_route_gateway_required');
  $this->base->membership($r['provider_id'],$actor,['support']);
 }
 public function share(array $r,string $id,bool $outstanding=true):array{
  $s=$this->base->row($this->db->fetchAssociative("SELECT s.id,s.claim_id,s.payer_type,s.payer_organization_id,s.external_payer_reference,s.amount_cents,s.paid_cents,c.patient_id,c.encounter_id,c.country_code,c.currency,c.service_code,c.evidence_sha256,c.attested_by_user_id,c.created_by_user_id,c.status,e.logical_id,e.kind,e.recorded_at,e.provider_organization_id FROM cm_claim_shares s JOIN cm_care_claims c ON c.id=s.claim_id JOIN clinical_encounters e ON e.id=c.encounter_id WHERE s.id=? AND c.provider_organization_id=? AND c.status IN ('exported','partially_reconciled','reconciled') AND c.attested_by_user_id IS NOT NULL AND e.patient_id=c.patient_id AND e.provider_organization_id=c.provider_organization_id AND e.status='active' AND e.confirmed_at IS NOT NULL AND e.confirmed_by_user_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM clinical_encounters n WHERE n.logical_id=e.logical_id AND n.version>e.version) FOR UPDATE OF c,s FOR SHARE OF e",[R::uuid($id),$r['provider_id']]));
  R::require($s['country_code']===$r['service_country']&&$s['currency']===$r['currency']&&$s['payer_type']===$r['core_payer_type'],409,'country_or_currency_mismatch');
  if($r['payer_id']!==null){
   $p=$this->base->verified($r['payer_id']);
   R::require($s['payer_organization_id']===$r['payer_id']&&$s['payer_type']===($p['type']==='government'?'statutory':'insurer'),403,'payer_share_mismatch');
   R::require($this->db->fetchOne("SELECT id FROM cm_claim_payer_agreements WHERE provider_organization_id=? AND payer_organization_id=? AND country_code=? AND status='active' LIMIT 1 FOR SHARE",[$r['provider_id'],$r['payer_id'],$r['service_country']])!==false,409,'active_payer_agreement_required');
  }elseif(in_array($r['payer_class'],['self_pay','private_sponsor'],true)){
   R::require($s['payer_type']==='patient'&&$s['payer_organization_id']===null,403,'patient_share_required');
  }else{
   $type=$r['core_payer_type'];
   R::require($s['payer_type']===$type&&$s['external_payer_reference']===$r['core_payer_ref'],403,'external_payer_share_mismatch');
  }
  R::require($r['gateway_actor']!==$s['created_by_user_id']&&$r['gateway_actor']!==$s['attested_by_user_id'],403,'gateway_must_be_independent_of_clinical_claim');
  if($outstanding)R::require((int)$s['amount_cents']>(int)$s['paid_cents'],409,'nothing_outstanding');
  return $s;
 }
 public function subject(array $r,array $s,string $alias):void{
  $this->base->row($this->db->fetchAssociative("SELECT id FROM cm_cpeu_subject_bindings WHERE route_id=? AND patient_id=? AND subject_vault_ref=? AND revoked_at IS NULL AND expires_on>=CAST(clock_timestamp() AT TIME ZONE 'UTC' AS date) FOR SHARE",[$r['id'],$s['patient_id'],$alias]));
 }
 public function consent(array $r,array $s,int $amount):void{
  // Sponsor and patient-reimbursement packets need patient-owner authority, not a provider-entered reference.
  if($r['payer_class']==='private_sponsor'||in_array($r['channel'],['directive','mycarenet_eattest'],true)){
   $this->base->row($this->db->fetchAssociative("SELECT g.id FROM cm_cpeu_sponsor_grants g JOIN patients p ON p.id=g.patient_id AND p.user_id=g.owner_id JOIN users u ON u.id=g.owner_id AND u.status='active' WHERE g.route_id=? AND g.share_id=? AND g.patient_id=? AND g.revoked_at IS NULL AND g.expires_on>=CAST(clock_timestamp() AT TIME ZONE 'UTC' AS date) AND g.maximum_minor>=? FOR SHARE OF g,p,u",[$r['id'],$s['id'],$s['patient_id'],$amount]));
  }
 }
 public function audit(?string $org,string $actor,string $action,array $meta=[]):void{$this->base->audit($org,$actor,'europe.'.$action,$meta);}
}
