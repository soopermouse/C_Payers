<?php
declare(strict_types=1);
// Real DBAL / PostgreSQL integration; refuses any DB not explicitly designated disposable.
require dirname(__DIR__,2).'/vendor/autoload.php';
use Doctrine\DBAL\{Connection,DriverManager};
use App\Claims\Application\{ClaimsFeatureFlag,ClaimsLedger};
use App\Billing\Application\SubscriptionEntitlement;
use App\Governance\Application\ProgrammeAuditFramework;
use App\Funding\Application\GovernmentFunding;
use App\CPayers\Application\{PayerAuthority,PayerConfiguration,PayerService,PayerException};
use App\CPayersEurope\Application\{EuropeAuthority,EuropeCatalogue,EuropeConfiguration,EuropeService};
use Symfony\Component\Uid\Uuid;
$raw=getenv('CACHEMED_CPAYERS_EUROPE_TEST_DATABASE_URL');$url=is_string($raw)?parse_url($raw):false;
if(getenv('CACHEMED_CPAYERS_EUROPE_TEST_ALLOW')!=='YES'||!$url||!in_array($url['scheme']??'',['postgresql','postgres'],true)||!preg_match('/^[A-Za-z0-9_]+_test$/D',ltrim($url['path']??'','/')))throw new RuntimeException('Explicit disposable PostgreSQL *_test required');
$params=['driver'=>'pdo_pgsql','host'=>$url['host']??'127.0.0.1','port'=>$url['port']??5432,'user'=>rawurldecode($url['user']??''),'password'=>rawurldecode($url['pass']??''),'dbname'=>ltrim($url['path'],'/')];
$db=DriverManager::getConnection($params);
if($db->fetchOne('SELECT current_database()')!==$params['dbname']||$db->fetchOne('SHOW default_transaction_isolation')!=='read committed')throw new RuntimeException('Unexpected database or isolation');
$_SERVER['CACHEMED_CPAYERS_ENABLED']='1';$_ENV['CACHEMED_CLAIMS_ENABLED']='1';
$_SERVER['CACHEMED_CPAYERS_EUROPE_ENABLED']='1';
$base=new PayerAuthority($db,new ClaimsFeatureFlag(),new SubscriptionEntitlement($db));$a=new EuropeAuthority($db,$base);$cfg=new EuropeConfiguration($db,$a);$ledger=new ClaimsLedger($db);$svc=new EuropeService($db,$a,$ledger);
$n=0;
function id():string{return (string)Uuid::v7();}
function ts():string{return gmdate('Y-m-d H:i:s');}
function day(int $d=0):string{return gmdate('Y-m-d',time()+86400*$d);}
function check(bool $ok,string $label):void{global $n;if(!$ok)throw new RuntimeException('FAIL '.$label);$n++;echo "PASS $label\n";}
function reject(callable $call,int $status,string $label):void{try{$call();}catch(PayerException $e){check($status===$e->status,$label.' ('.$e->getMessage().')');return;}throw new RuntimeException('Expected rejection: '.$label);}
function blocked(callable $call,string $label):void{try{$call();}catch(\Doctrine\DBAL\Exception $e){check(true,$label);return;}throw new RuntimeException('Expected database denial: '.$label);}
function user(Connection $db,string $tag):array{
 $u=id();$t=bin2hex(random_bytes(32));$db->insert('users',['id'=>$u,'email'=>$tag.'-'.$u.'@example.invalid','password_hash'=>password_hash('synthetic-only-password',PASSWORD_BCRYPT),'roles'=>'["ROLE_USER"]','status'=>'active','locale'=>'en','mfa_enabled'=>'false','created_at'=>ts(),'updated_at'=>ts()]);
 $db->insert('api_tokens',['id'=>id(),'user_id'=>$u,'token_hash'=>hash('sha256',$t),'expires_at'=>gmdate('Y-m-d H:i:s',time()+7200),'created_at'=>ts()]);return [$u,$t];
}
function org(Connection $db,string $type,string $country='NL'):string{
 $o=id();$db->insert('organizations',['id'=>$o,'name'=>'Synthetic '.$type,'type'=>$type,'country_code'=>$country,'status'=>'active','created_at'=>ts(),'updated_at'=>ts()]);
 $db->insert('cm_organization_verifications',['organization_id'=>$o,'status'=>'verified','reviewer_reference'=>'SYNTH-VERIFY','reviewed_at'=>ts()]);
 $db->insert('cm_subscriptions',['id'=>id(),'organization_id'=>$o,'plan_code'=>'synthetic','status'=>'active','currency'=>'EUR','created_at'=>ts()]);
 $db->insert('cm_invoice_drafts',['id'=>id(),'organization_id'=>$o,'month'=>gmdate('Y-m'),'currency'=>'EUR','amount_cents'=>100,'quantity'=>1,'status'=>'paid','created_at'=>ts()]);
 return $o;
}
function member(Connection $db,string $org,array $u,string $role):void{$db->insert('organization_memberships',['id'=>id(),'organization_id'=>$org,'user_id'=>$u[0],'role'=>$role,'status'=>'active','created_at'=>ts(),'updated_at'=>ts()]);}
function patient(Connection $db,array $u):string{
 $p=id();$db->insert('patients',['id'=>$p,'user_id'=>$u[0],'given_name'=>'Synthetic','family_name'=>'Patient','birth_date'=>'1990-01-01','country_code'=>'NL','preferred_language'=>'en','version'=>1,'created_at'=>ts(),'updated_at'=>ts()]);return $p;
}
function care(Connection $db,string $p,array $owner,string $provider,array $clinician,string $country,string $currency,ClaimsLedger $ledger,array $parts,int $amount=1000,string $kind='consultation'):array{
 $case=id();$e=id();$db->insert('care_cases',['id'=>$case,'patient_id'=>$p,'title'=>'Synthetic episode','status'=>'open','created_by_user_id'=>$owner[0],'created_at'=>ts()]);
 $db->insert('clinical_encounters',['id'=>$e,'logical_id'=>$e,'patient_id'=>$p,'version'=>1,'status'=>'active','recorded_at'=>ts(),'created_at'=>ts(),'author_user_id'=>$clinician[0],'origin'=>'human','confirmed_at'=>ts(),'confirmed_by_user_id'=>$clinician[0],'kind'=>$kind,'summary'=>'synthetic encounter','provider_organization_id'=>$provider]);
 $db->insert('case_clinical_links',['id'=>id(),'case_id'=>$case,'clinical_record_id'=>$e,'resource_type'=>'encounter','added_at'=>ts()]);
 $c=$ledger->create($provider,$p,$e,$clinician[0],$country,'CONSULT',$amount,$parts,['test'=>'SYNTHETIC'],id(),$currency);
 if(!$ledger->status($c['id'],'draft','attested',$clinician[0])||!$ledger->status($c['id'],'attested','exported',$clinician[0]))throw new RuntimeException('Fixture ledger failed');
 return $ledger->details($c['id']);
}
function mut(EuropeService $s,string $r,array $u,string $op,array $b,?string $key=null):array{return $s->mutate($r,$u[0],$u[1],$op,$b+['confirm'=>true],$key??id());}
function routeBody(string $provider,array $gateway,string $pub,string $connector='RO',string $channel='pias_ambulatory',string $payerClass='statutory_insurance',string $coreType='external_statutory',?string $coreRef='CNAS-SYNTH',string $payerCountry='RO',string $currency='RON',?string $payerId=null):array{
 return ['provider_id'=>$provider,'payer_id'=>$payerId,'payer_class'=>$payerClass,'connector'=>$connector,'channel'=>$channel,'payer_country'=>$payerCountry,'currency'=>$currency,'core_payer_type'=>$coreType,'core_payer_ref'=>$coreRef,'payer_ref'=>'SYNTH-PAYER-'.$channel,'payer_display_name'=>'Synthetic test payer','provider_ref'=>'SYNTH-PROVIDER','jurisdiction_ref'=>'SYNTH-JURISDICTION','contract_ref'=>'SYNTH-CONTRACT-'.$channel,'legal_ref'=>'SYNTH-LEGAL','spec_release'=>'SYNTH-SPEC','gateway_ref'=>'SYNTH-GATEWAY','receipt_public_key'=>$pub,'gateway_actor'=>$gateway[0],'mode'=>'file','evidence_ref'=>'SYNTH-OPERATOR'];
}
function claimBody(string $share,string $system='CNAS_NOMENCLATURE',?string $cross=null):array{return ['model'=>'fee_for_service','code_system'=>$system,'national_code'=>'SYNTH-CODE','share_id'=>$share,'eligibility_ref'=>'SYNTH-COVERAGE','subject_vault_ref'=>'SYNTH-OPAQUE-MEMBER','mapping_ref'=>'SYNTH-MAPPING','cross_border_authority_ref'=>$cross,'replaces'=>null];}
function signed(array $b,string $secret):array{ksort($b,SORT_STRING);return ['body'=>$b,'ed25519'=>base64_encode(sodium_crypto_sign_detached(json_encode($b,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$secret))];}
if(!function_exists('sodium_crypto_sign_keypair'))throw new RuntimeException('PHP sodium required');
$pair=sodium_crypto_sign_keypair();$secret=sodium_crypto_sign_secretkey($pair);$pub=base64_encode(sodium_crypto_sign_publickey($pair));
$provider=org($db,'clinic','RO');$otherProvider=org($db,'hospital','RO');$admin=user($db,'admin');$review=user($db,'review');$billing=user($db,'billing');$gateway=user($db,'gateway');$owner=user($db,'patient');$stranger=user($db,'stranger');$clinician=user($db,'clinician');
foreach([[$admin,'owner'],[$review,'administrator'],[$billing,'billing'],[$gateway,'support'],[$clinician,'clinician']] as [$u,$role])member($db,$provider,$u,$role);
$p=patient($db,$owner);$route=$cfg->apply('register',routeBody($provider,$gateway,$pub))['id'];
reject(fn()=>$cfg->apply('register',routeBody($provider,$gateway,$pub,'NL','vecozo_ambulatory')),422,'domestic connector country enforced');
$claim=care($db,$p,$owner,$provider,$clinician,'RO','RON',$ledger,[['payerType'=>'external_statutory','externalPayerReference'=>'CNAS-SYNTH','amountCents'=>1000]]);
$share=$claim['allocations'][0]['id'];$body=claimBody($share);$key=id();
reject(fn()=>mut($svc,$route,$billing,'claim.prepare',$body),404,'subject alias requires operator binding');
$cfg->apply('bind-subject',['route_id'=>$route,'patient_id'=>$p,'subject_vault_ref'=>'SYNTH-OPAQUE-MEMBER','expires_on'=>day(20),'evidence_ref'=>'SYNTH-IDENTITY-VERIFIED']);
reject(fn()=>mut($svc,$route,$stranger,'claim.prepare',$body),403,'foreign actor denied');
reject(fn()=>mut($svc,$route,$billing,'claim.prepare',[...$body,'code_system'=>'DE_EBM']),422,'country codeset enforced');
$t=mut($svc,$route,$billing,'claim.prepare',$body,$key);$task=$t['id'];check($t['amount_minor']===1000,'original Core share staged');
check(mut($svc,$route,$billing,'claim.prepare',$body,$key)['replayed']===true,'idempotent draft');
reject(fn()=>mut($svc,$route,$billing,'claim.prepare',[...$body,'mapping_ref'=>'SYNTH-CHANGED'],$key),409,'changed replay rejected');
reject(fn()=>mut($svc,$route,$billing,'claim.prepare',$body),409,'duplicate national submission');
reject(fn()=>$svc->delivery($route,$task,$gateway[0],$gateway[1]),403,'draft cannot dispatch');
reject(fn()=>mut($svc,$route,$billing,'task.approve',['task_id'=>$task,'review_ref'=>'SYNTH-REVIEW']),403,'billing proposer cannot approve');
mut($svc,$route,$review,'task.approve',['task_id'=>$task,'review_ref'=>'SYNTH-REVIEW']);
reject(fn()=>$svc->delivery($route,$task,$billing[0],$billing[1]),403,'finance cannot dispatch');
$j=$svc->delivery($route,$task,$gateway[0],$gateway[1]);check($j['job_id']===$task&&!isset($j['payload']['patient_id'])&&$j['payload']['amount_minor']===1000,'minimal approved signed job');
check($svc->delivery($route,$task,$gateway[0],$gateway[1])===$j,'exact retry payload');
$e=['event_id'=>id(),'job_id'=>$task,'payload_digest'=>$j['payload_digest'],'status'=>'accepted','national_receipt_ref'=>'SYNTH-RECEIPT','gateway_ref'=>'SYNTH-GATEWAY','response_digest'=>str_repeat('a',64)];
$wrong=sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
reject(fn()=>$svc->deliveryResult($route,$task,$gateway[0],$gateway[1],signed($e,$wrong)),403,'wrong acknowledgement signature rejected');
$r=$svc->deliveryResult($route,$task,$gateway[0],$gateway[1],signed($e,$secret));check($r['status']==='transmission_accepted','independent national acknowledgement');
check($svc->deliveryResult($route,$task,$gateway[0],$gateway[1],signed($e,$secret))['replayed']===true,'national acknowledgement idempotent');
check((int)$db->fetchOne('SELECT paid_cents FROM cm_claim_shares WHERE id=?',[$share])===0,'national receipt not payment');
$rr=mut($svc,$route,$billing,'receipt.propose',['task_id'=>$task,'amount_minor'=>600,'settled_on'=>day(),'external_ref'=>'SYNTH-BANK-1','evidence_ref'=>'SYNTH-BANK-EVIDENCE'])['id'];
$settle=mut($svc,$route,$review,'receipt.review',['receipt_id'=>$rr,'decision'=>'accepted','review_ref'=>'SYNTH-REVIEW']);
check($settle['core_receipt_id']!==null&&(int)$db->fetchOne('SELECT paid_cents FROM cm_claim_shares WHERE id=?',[$share])===600,'reviewed money receipt reuses original external receipt ledger');
reject(fn()=>mut($svc,$route,$billing,'receipt.propose',['task_id'=>$task,'amount_minor'=>401,'settled_on'=>day(),'external_ref'=>'SYNTH-BANK-2','evidence_ref'=>'SYNTH-BANK-EVIDENCE']),409,'cannot overpay share');
$fund=$cfg->apply('register',routeBody($provider,$gateway,$pub,'RO','cnas_funding'))['id'];
$month=(new DateTimeImmutable('first day of previous month',new DateTimeZone('UTC')))->format('Y-m');
$contract=mut($svc,$fund,$admin,'contract.create',['model'=>'capitation','code_system'=>'CNAS_CONTRACT','national_code'=>'SYNTH-CAP','starts_on'=>$month.'-01','ends_on'=>(new DateTimeImmutable($month.'-01'))->format('Y-m-t'),'unit_minor'=>100,'monthly_limit'=>5000,'total_limit'=>5000,'terms_ref'=>'SYNTH-TERMS'])['id'];
reject(fn()=>mut($svc,$fund,$admin,'contract.activate',['contract_id'=>$contract,'review_ref'=>'SYNTH-REVIEW']),403,'independent contract review');
mut($svc,$fund,$review,'contract.activate',['contract_id'=>$contract,'review_ref'=>'SYNTH-REVIEW']);
$draw=['contract_id'=>$contract,'period'=>$month,'quantity'=>60,'evidence_ref'=>'SYNTH-REGISTER','replaces'=>null];
reject(fn()=>mut($svc,$fund,$billing,'funding.prepare',$draw),409,'funding ceiling enforced');
$draw['quantity']=40;$f=mut($svc,$fund,$billing,'funding.prepare',$draw);check($f['amount_minor']===4000,'real capitation amount from reviewed contract');
reject(fn()=>mut($svc,$fund,$billing,'funding.prepare',$draw),409,'period duplicate rejected');
mut($svc,$fund,$review,'task.approve',['task_id'=>$f['id'],'review_ref'=>'SYNTH-REVIEW']);$fj=$svc->delivery($fund,$f['id'],$gateway[0],$gateway[1]);check($fj['payload']['subject_vault_ref']===null,'funding does not transmit beneficiary identity');
$fundEvent=[...$e,'event_id'=>id(),'job_id'=>$fj['job_id'],'payload_digest'=>$fj['payload_digest']];$svc->deliveryResult($fund,$f['id'],$gateway[0],$gateway[1],signed($fundEvent,$secret));
$fr=mut($svc,$fund,$billing,'receipt.propose',['task_id'=>$f['id'],'amount_minor'=>4000,'settled_on'=>day(),'external_ref'=>'SYNTH-FUND-BANK','evidence_ref'=>'SYNTH-BANK-EVIDENCE'])['id'];$fs=mut($svc,$fund,$review,'receipt.review',['receipt_id'=>$fr,'decision'=>'accepted','review_ref'=>'SYNTH-REVIEW']);check($fs['core_receipt_id']===null,'institutional funding separate from patient ledger');
$priv=$cfg->apply('register',routeBody($provider,$gateway,$pub,'PRIVATE','private_invoice','private_sponsor','patient',null))['id'];
$pc=care($db,$p,$owner,$provider,$clinician,'RO','RON',$ledger,[['payerType'=>'patient','amountCents'=>1000]]);$ps=$pc['allocations'][0]['id'];
$cfg->apply('bind-subject',['route_id'=>$priv,'patient_id'=>$p,'subject_vault_ref'=>'SYNTH-OPAQUE-MEMBER','expires_on'=>day(20),'evidence_ref'=>'SYNTH-IDENTITY-VERIFIED']);
reject(fn()=>mut($svc,$priv,$billing,'claim.prepare',claimBody($ps,'REVIEWED_PRIVATE_TARIFF')),404,'private sponsor requires actual patient authorization');
$grant=$svc->authorize($priv,$owner[0],$owner[1],['share_id'=>$ps,'maximum_minor'=>1000,'expires_on'=>day(20),'authority_ref'=>'SYNTH-SPONSOR-AUTH','confirm'=>true]);
$privtask=mut($svc,$priv,$billing,'claim.prepare',claimBody($ps,'REVIEWED_PRIVATE_TARIFF'))['id'];
mut($svc,$priv,$review,'task.approve',['task_id'=>$privtask,'review_ref'=>'SYNTH-REVIEW']);
$svc->revoke($grant['id'],$owner[0],$owner[1]);reject(fn()=>$svc->delivery($priv,$privtask,$gateway[0],$gateway[1]),404,'revocation before dispatch denies');
$cfg->apply('pause',['route_id'=>$route,'evidence_ref'=>'SYNTH-PAUSE']);reject(fn()=>$svc->pending($route,$gateway[0],$gateway[1],0),409,'route pause denies dispatch');
echo "PASS $n native checks\n";
