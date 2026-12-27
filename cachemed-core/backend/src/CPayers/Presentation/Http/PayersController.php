<?php
declare(strict_types=1);
namespace App\CPayers\Presentation\Http;
use App\CPayers\Application\{PayerException,PayerService};
use App\Identity\Domain\User;
use Doctrine\DBAL\Exception\{UniqueConstraintViolationException,RetryableException};
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\{Request,Response,JsonResponse};
use Symfony\Component\Routing\Attribute\Route;
final class PayersController {
 public function __construct(private readonly PayerService $service,private readonly Security $security){}
 #[Route('/c-payers',name:'cachemed_cpayers_workspace',methods:['GET'])]
 public function workspace():Response{
  $path=dirname(__DIR__,4).'/dashboard/c-payers.html';
  if(!is_file($path))return new Response('C Payers unavailable',503);
  return new Response((string)file_get_contents($path),200,[
   'Content-Type'=>'text/html; charset=UTF-8','Cache-Control'=>'no-store, private','X-Content-Type-Options'=>'nosniff','Referrer-Policy'=>'no-referrer','X-Frame-Options'=>'DENY',
   'Content-Security-Policy'=>"default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'"
  ]);
 }
 private function run(Request $request,callable $call):JsonResponse{
  $h=['Cache-Control'=>'no-store, private','Pragma'=>'no-cache','X-Content-Type-Options'=>'nosniff','Referrer-Policy'=>'no-referrer'];
  try{$actor=$this->security->getUser();$auth=(string)$request->headers->get('Authorization','');
   if(!$actor instanceof User||!str_starts_with($auth,'Bearer '))throw new PayerException(401,'authentication_required');
   return new JsonResponse($call((string)$actor->getId(),substr($auth,7)),200,$h);
  }catch(PayerException $e){return new JsonResponse(['error'=>$e->getMessage()],$e->status,$h);}
  catch(UniqueConstraintViolationException|\DomainException){return new JsonResponse(['error'=>'payer_conflict_refresh'],409,$h);}
  catch(RetryableException){return new JsonResponse(['error'=>'payer_retry_same_key'],409,$h);}
  catch(\Throwable){return new JsonResponse(['error'=>'c_payers_unavailable'],503,$h);}
 }
 private function body(Request $r):array{
  $raw=$r->getContent();
  if(strlen($raw)>8192||strtolower(trim(explode(';',(string)$r->headers->get('Content-Type',''),2)[0]))!=='application/json')throw new PayerException(422,'json_body_required');
  try{$v=json_decode($raw,false,16,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new PayerException(422,'invalid_json');}
  if(!$v instanceof \stdClass)throw new PayerException(422,'json_object_required');
  return (array)$v;
 }
 private function offset(Request $r):int{
  $v=$r->query->get('offset','0');if(!is_string($v)||!preg_match('/^[0-9]{1,6}$/D',$v))throw new PayerException(422,'invalid_page');return (int)$v;
 }
 #[Route('/api/v1/c-payers/organizations',name:'cachemed_cpayers_orgs',methods:['GET'])]
 public function organizations(Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->organizations($a,$t));}
 #[Route('/api/v1/c-payers/directory',name:'cachemed_cpayers_directory',methods:['GET'])]
 public function directory(Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->directory($a,$t,$this->offset($r)));}
 #[Route('/api/v1/c-payers/patients/{patient}',name:'cachemed_cpayers_patient',methods:['GET'])]
 public function patient(string $patient,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->patientView($patient,$a,$t,$this->offset($r)));}
 #[Route('/api/v1/c-payers/providers/{provider}',name:'cachemed_cpayers_provider',methods:['GET'])]
 public function provider(string $provider,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->providerView($provider,$a,$t,$this->offset($r)));}
 #[Route('/api/v1/c-payers/providers/{provider}/agreements',name:'cachemed_cpayers_provider_agreements',methods:['GET'])]
 public function providerAgreements(string $provider,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->providerView($provider,$a,$t,$this->offset($r),true));}
 #[Route('/api/v1/c-payers/{org}/views/{view}',name:'cachemed_cpayers_views',requirements:['view'=>'plans|coverage|claims|remittances|agreements|report|reconciliation-report|funding|funding-pending|audit'],methods:['GET'])]
 public function view(string $org,string $view,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->view($org,$a,$t,$view,$this->offset($r),(string)$r->query->get('month',gmdate('Y-m'))));}
 #[Route('/api/v1/c-payers/{org}/claims/{share}/eligibility',name:'cachemed_cpayers_eligibility',methods:['GET'])]
 public function eligibility(string $org,string $share,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->eligibility($org,$share,$a,$t));}
 #[Route('/api/v1/c-payers/{org}/operations/{operation}',name:'cachemed_cpayers_mutate',requirements:['operation'=>'agreement\.propose|agreement\.accept|funding\.review|plan\.create|plan\.activate|plan\.suspend|coverage\.request|coverage\.review|coverage\.suspend|coverage\.withdraw|claim\.decide|claim\.reopen|claim\.respond|remittance\.propose|remittance\.review'],methods:['POST'])]
 public function mutate(string $org,string $operation,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->mutate($org,$a,$t,$operation,$this->body($r),(string)$r->headers->get('Idempotency-Key','')));}
}
