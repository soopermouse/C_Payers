<?php
declare(strict_types=1);
namespace App\CPayersEurope\Presentation\Http;
use App\CPayersEurope\Application\EuropeService;
use App\CPayers\Application\PayerException;
use App\Identity\Domain\User;
use Doctrine\DBAL\Exception\{UniqueConstraintViolationException,RetryableException};
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\{Request,Response,JsonResponse};
use Symfony\Component\Routing\Attribute\Route;
final class EuropeController {
 public function __construct(private readonly EuropeService $service,private readonly Security $security){}
 #[Route('/c-payers/europe',name:'cachemed_cpayers_europe_workspace',methods:['GET'])]
 public function workspace():Response{
  $path=dirname(__DIR__,4).'/dashboard/c-payers-europe.html';if(!is_file($path))return new Response('C Payers Europe unavailable',503);
  return new Response((string)file_get_contents($path),200,['Content-Type'=>'text/html; charset=UTF-8','Cache-Control'=>'no-store, private','X-Content-Type-Options'=>'nosniff','Referrer-Policy'=>'no-referrer','X-Frame-Options'=>'DENY','Content-Security-Policy'=>"default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'"]);
 }
 private function run(Request $request,callable $call):JsonResponse{
  $h=['Cache-Control'=>'no-store, private','Pragma'=>'no-cache','X-Content-Type-Options'=>'nosniff','Referrer-Policy'=>'no-referrer'];
  try{$actor=$this->security->getUser();$auth=(string)$request->headers->get('Authorization','');if(!$actor instanceof User||!str_starts_with($auth,'Bearer '))throw new PayerException(401,'authentication_required');
   return new JsonResponse($call((string)$actor->getId(),substr($auth,7)),200,$h);
  }catch(PayerException $e){return new JsonResponse(['error'=>$e->getMessage()],$e->status,$h);}
  catch(RetryableException){return new JsonResponse(['error'=>'payer_retry_same_key'],409,$h);}
  catch(UniqueConstraintViolationException|\DomainException){return new JsonResponse(['error'=>'payer_conflict_refresh'],409,$h);}
  catch(\InvalidArgumentException){return new JsonResponse(['error'=>'invalid_data'],422,$h);}
  catch(\Throwable){return new JsonResponse(['error'=>'c_payers_europe_unavailable'],503,$h);}
 }
 private function body(Request $r):array{
  $raw=$r->getContent();if(strlen($raw)>16384||strtolower(trim(explode(';',(string)$r->headers->get('Content-Type',''),2)[0]))!=='application/json')throw new PayerException(422,'json_body_required');
  try{$v=json_decode($raw,false,16,JSON_THROW_ON_ERROR);$data=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new PayerException(422,'invalid_json');}
  if(!$v instanceof \stdClass)throw new PayerException(422,'json_object_required');return $data;
 }
 private function offset(Request $r):int{
  $v=$r->query->get('offset','0');if(!is_string($v)||!preg_match('/^[0-9]{1,6}$/D',$v))throw new PayerException(422,'invalid_page');return (int)$v;
 }
 #[Route('/api/v1/c-payers-europe/routes',name:'cachemed_cpayers_europe_routes',methods:['GET'])]
 public function routes(Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->routes($a,$t));}
 #[Route('/api/v1/c-payers-europe/{route}/views/{view}',name:'cachemed_cpayers_europe_views',requirements:['view'=>'claims|contracts|submissions|funding|receipts|funding-report'],methods:['GET'])]
 public function view(string $route,string $view,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->view($route,$a,$t,$view,$this->offset($r)));}
 #[Route('/api/v1/c-payers-europe/{route}/operations/{operation}',name:'cachemed_cpayers_europe_mutate',requirements:['operation'=>'claim\.prepare|contract\.create|contract\.activate|contract\.suspend|funding\.prepare|task\.approve|task\.withdraw|receipt\.propose|receipt\.review'],methods:['POST'])]
 public function mutate(string $route,string $operation,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->mutate($route,$a,$t,$operation,$this->body($r),(string)$r->headers->get('Idempotency-Key','')));}
 #[Route('/api/v1/c-payers-europe/patients/{patient}/authorizations',name:'cachemed_cpayers_europe_patient',methods:['GET'])]
 public function patient(string $patient,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->patientRoutes($patient,$a,$t));}
 #[Route('/api/v1/c-payers-europe/{route}/authorize',name:'cachemed_cpayers_europe_authorize',methods:['POST'])]
 public function authorize(string $route,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->authorize($route,$a,$t,$this->body($r)));}
 #[Route('/api/v1/c-payers-europe/authorizations/{id}/revoke',name:'cachemed_cpayers_europe_revoke',methods:['POST'])]
 public function revoke(string $id,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->revoke($id,$a,$t));}
 #[Route('/api/v1/c-payers-europe/{route}/pending',name:'cachemed_cpayers_europe_pending',methods:['GET'])]
 public function pending(string $route,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->pending($route,$a,$t,$this->offset($r)));}
 #[Route('/api/v1/c-payers-europe/{route}/jobs/{task}/delivery',name:'cachemed_cpayers_europe_delivery',methods:['POST'])]
 public function delivery(string $route,string $task,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->delivery($route,$task,$a,$t));}
 #[Route('/api/v1/c-payers-europe/{route}/jobs/{task}/result',name:'cachemed_cpayers_europe_result',methods:['POST'])]
 public function result(string $route,string $task,Request $r):JsonResponse{return $this->run($r,fn($a,$t)=>$this->service->deliveryResult($route,$task,$a,$t,$this->body($r)));}
}
