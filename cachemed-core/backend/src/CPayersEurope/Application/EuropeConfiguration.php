<?php
declare(strict_types=1);
namespace App\CPayersEurope\Application;
use Doctrine\DBAL\Connection;
use App\CPayers\Application\PayerRules as R;
final class EuropeConfiguration {
 public function __construct(private readonly Connection $db,private readonly EuropeAuthority $a){}
 public function apply(string $action,array $b):array{
  return $this->db->transactional(function()use($action,$b){
   R::choice($action,['register','pause','bind-subject','revoke-subject']);
   if(in_array($action,['bind-subject','revoke-subject'],true)){
    if($action==='bind-subject'){
     R::fields($b,['route_id','patient_id','subject_vault_ref','expires_on','evidence_ref']);$r=$this->a->route(R::uuid($b['route_id']));$patient=R::uuid($b['patient_id']);
     $this->a->base->row($this->db->fetchAssociative('SELECT p.id FROM patients p JOIN users u ON u.id=p.user_id AND u.status=\'active\' WHERE p.id=? FOR SHARE OF p,u',[$patient]));
     $subject=R::ref($b['subject_vault_ref']);$expiry=R::date($b['expires_on']);$ref=R::ref($b['evidence_ref']);R::require($expiry>=gmdate('Y-m-d'),422,'binding_already_expired');
     $id=$this->a->base->id();$this->db->insert('cm_cpeu_subject_bindings',['id'=>$id,'provider_id'=>$r['provider_id'],'route_id'=>$r['id'],'patient_id'=>$patient,'subject_vault_ref'=>$subject,'expires_on'=>$expiry,'evidence_ref'=>$ref]);
    }else{
     R::fields($b,['binding_id','evidence_ref']);$binding=$this->a->base->row($this->db->fetchAssociative('SELECT * FROM cm_cpeu_subject_bindings WHERE id=?',[R::uuid($b['binding_id'])]));
     $r=$this->a->base->row($this->db->fetchAssociative('SELECT * FROM cm_cpeu_routes WHERE id=?',[$binding['route_id']]));$this->a->base->row($this->db->fetchAssociative('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$r['provider_id']]));
     $id=$binding['id'];$ref=R::ref($b['evidence_ref']);$this->db->executeStatement('UPDATE cm_cpeu_subject_bindings SET revoked_at=clock_timestamp() WHERE id=? AND revoked_at IS NULL',[$id]);
    }
    $this->db->insert('cm_cpeu_route_events',['id'=>$this->a->base->id(),'provider_id'=>$r['provider_id'],'route_id'=>$r['id'],'action'=>$action,'evidence_ref'=>$ref]);return ['id'=>$id,'status'=>$action==='bind-subject'?'bound':'revoked'];
   }
   if($action==='pause'){
    R::fields($b,['route_id','evidence_ref']);$r=$this->a->base->row($this->db->fetchAssociative('SELECT * FROM cm_cpeu_routes WHERE id=?',[R::uuid($b['route_id'])]));$this->a->base->row($this->db->fetchAssociative('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$r['provider_id']]));$this->db->update('cm_cpeu_routes',['enabled'=>'false'],['id'=>$r['id']]);$id=$r['id'];$org=$r['provider_id'];$ref=R::ref($b['evidence_ref']);
   }else{
    R::fields($b,['provider_id','payer_id','payer_class','connector','channel','payer_country','currency','core_payer_type','core_payer_ref','payer_ref','payer_display_name','provider_ref','jurisdiction_ref','contract_ref','legal_ref','spec_release','gateway_ref','receipt_public_key','gateway_actor','mode','evidence_ref']);
    $o=$this->a->provider(R::uuid($b['provider_id']));$org=$o['id'];$country=$o['country_code'];
    $class=R::choice($b['payer_class'],EuropeCatalogue::CLASSES);$connector=R::choice($b['connector'],array_keys(EuropeCatalogue::PROFILES));$channel=R::choice($b['channel'],array_keys(EuropeCatalogue::PROFILES[$connector]['channels']));EuropeCatalogue::profile($connector,$channel,$class);
    $payerCountry=R::choice($b['payer_country'],R::EEA);$currency=R::currency($b['currency']);
    R::require(in_array($connector,['EEA','PRIVATE'],true)||$connector===$country,422,'wrong_country_connector');
    R::require($connector==='EEA'?$payerCountry!==$country:$payerCountry===$country,422,'cross_border_route_required');
    $expected=EuropeCatalogue::PROFILES[$connector]['currency'];R::require($expected===null||$expected===$currency,422,'national_currency_required');
    $payer=$b['payer_id']===null?null:R::uuid($b['payer_id']);$coreRef=$b['core_payer_ref'];$coreType=R::choice($b['core_payer_type'],['statutory','insurer','external_statutory','external_insurer','patient']);$isPrivate=in_array($class,['self_pay','private_sponsor'],true);
    if($payer!==null){
     R::require(!$isPrivate&&$connector!=='EEA'&&$payer!==$org&&$coreRef===null,422,'invalid_registered_payer_route');
     $p=$this->a->base->verified($payer);R::require($p['country_code']===$payerCountry&&$p['type']===($class==='public_authority'?'government':'insurer')&&$coreType===($p['type']==='government'?'statutory':'insurer'),422,'payer_class_mismatch');
     $this->a->base->row($this->db->fetchAssociative('SELECT organization_id FROM cm_cpayers_installations WHERE organization_id=? AND enabled=TRUE FOR SHARE',[$payer]));
    }elseif($isPrivate){R::require($coreRef===null&&$coreType==='patient',422,'private_patient_share_only');}
    else R::require(in_array($coreType,match($class){'public_authority'=>['external_statutory'],'statutory_insurance'=>['external_statutory','external_insurer'],'private_insurance'=>['external_insurer'],default=>[]},true)&&is_string($coreRef)&&preg_match('/^[A-Za-z0-9._-]{4,80}$/D',$coreRef)===1,422,'external_core_payer_reference_required');
    $pub=$b['receipt_public_key'];R::require(function_exists('sodium_crypto_sign_verify_detached')&&is_string($pub)&&strlen($pub)===44&&strlen(base64_decode($pub,true)?:'')===32&&base64_encode(base64_decode($pub,true))===$pub,422,'valid_ed25519_gateway_public_key_required');
    $gateway=R::uuid($b['gateway_actor']);$this->a->base->membership($org,$gateway,['support']);$mode=R::choice($b['mode'],['file','gateway']);
    if(in_array($connector,['EEA','PRIVATE','ES','SE','IT'],true)&&$mode==='gateway')R::ref($b['gateway_ref']); // operator-authorized institutional adapter, never a public endpoint
    $name=$b['payer_display_name'];R::require(is_string($name)&&strlen($name)>=2&&strlen($name)<=120&&preg_match('/[\x00-\x1f\x7f]/',$name)!==1,422,'payer_display_name_required');
    $id=$this->a->base->id();$ref=R::ref($b['evidence_ref']);
    $data=['id'=>$id,'provider_id'=>$org,'payer_id'=>$payer,'payer_class'=>$class,'connector'=>$connector,'channel'=>$channel,'service_country'=>$country,'payer_country'=>$payerCountry,'currency'=>$currency,'payer_display_name'=>$name,'core_payer_ref'=>$coreRef,'core_payer_type'=>$coreType,'receipt_public_key'=>$pub,'gateway_actor'=>$gateway,'mode'=>$mode];
    foreach(['payer_ref','provider_ref','jurisdiction_ref','contract_ref','legal_ref','spec_release','gateway_ref'] as $k)$data[$k]=R::ref($b[$k]);
    $this->db->insert('cm_cpeu_routes',$data);
   }
   $this->db->insert('cm_cpeu_route_events',['id'=>$this->a->base->id(),'provider_id'=>$org,'route_id'=>$id,'action'=>$action,'evidence_ref'=>$ref]);return ['id'=>$id,'status'=>$action==='register'?'registered':'paused'];
  });
 }
}
