<?php
declare(strict_types=1);
namespace App\CPayers\Application;
use Doctrine\DBAL\Connection;
final class PayerConfiguration {
 public function __construct(private readonly Connection $db,private readonly PayerAuthority $a){}
 public function apply(string $action,array $body):void{
  PayerRules::fields($body,['organization_id','evidence_ref']);
  $org=PayerRules::uuid($body['organization_id']);$ref=PayerRules::ref($body['evidence_ref']);
  PayerRules::choice($action,['enable','pause']);
  $this->db->transactional(function()use($action,$org,$ref){
   $o=$action==='pause'?$this->a->withdrawalPayer($org):$this->a->verified($org,true);
   PayerRules::require(in_array($o['type'],['government','insurer'],true),403,'payer_organization_required');
   if($action==='enable'){
    $this->db->executeStatement("INSERT INTO cm_cpayers_installations(organization_id,evidence_ref,enabled) VALUES(?,?,TRUE) ON CONFLICT(organization_id) DO UPDATE SET enabled=TRUE,evidence_ref=EXCLUDED.evidence_ref",[$org,$ref]);
   }else{
    PayerRules::require($this->db->executeStatement("UPDATE cm_cpayers_installations SET enabled=FALSE,evidence_ref=? WHERE organization_id=?",[$ref,$org])===1,404,'installation_not_found');
   }
   $this->db->insert('cm_cpayers_installation_events',['id'=>$this->a->id(),'organization_id'=>$org,'action'=>$action,'evidence_ref'=>$ref]);
  });
 }
}
