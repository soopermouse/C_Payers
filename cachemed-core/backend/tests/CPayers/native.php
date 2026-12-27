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
use Symfony\Component\Uid\Uuid;
$raw=getenv('CACHEMED_CPAYERS_TEST_DATABASE_URL');$url=is_string($raw)?parse_url($raw):false;
if(getenv('CACHEMED_CPAYERS_TEST_ALLOW')!=='YES'||!$url||!in_array($url['scheme']??'',['postgresql','postgres'],true)||!preg_match('/^[A-Za-z0-9_]+_test$/D',ltrim($url['path']??'','/')))throw new RuntimeException('Explicit disposable PostgreSQL *_test required');
$params=['driver'=>'pdo_pgsql','host'=>$url['host']??'127.0.0.1','port'=>$url['port']??5432,'user'=>rawurldecode($url['user']??''),'password'=>rawurldecode($url['pass']??''),'dbname'=>ltrim($url['path'],'/')];
$db=DriverManager::getConnection($params);
if($db->fetchOne('SELECT current_database()')!==$params['dbname']||$db->fetchOne('SHOW default_transaction_isolation')!=='read committed')throw new RuntimeException('Unexpected database or isolation');
$_SERVER['CACHEMED_CPAYERS_ENABLED']='1';$_ENV['CACHEMED_CLAIMS_ENABLED']='1';
$a=new PayerAuthority($db,new ClaimsFeatureFlag(),new SubscriptionEntitlement($db));$cfg=new PayerConfiguration($db,$a);$ledger=new ClaimsLedger($db);$funding=new GovernmentFunding($db,new ProgrammeAuditFramework($db));$svc=new PayerService($db,$a,$ledger,$funding);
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
function org(Connection $db,string $type):string{
 $o=id();$db->insert('organizations',['id'=>$o,'name'=>'Synthetic '.$type,'type'=>$type,'country_code'=>'NL','status'=>'active','created_at'=>ts(),'updated_at'=>ts()]);
 $db->insert('cm_organization_verifications',['organization_id'=>$o,'status'=>'verified','reviewer_reference'=>'SYNTH-VERIFY','reviewed_at'=>ts()]);
 $db->insert('cm_subscriptions',['id'=>id(),'organization_id'=>$o,'plan_code'=>'synthetic','status'=>'active','currency'=>'EUR','created_at'=>ts()]);
 $db->insert('cm_invoice_drafts',['id'=>id(),'organization_id'=>$o,'month'=>gmdate('Y-m'),'currency'=>'EUR','amount_cents'=>100,'quantity'=>1,'status'=>'paid','created_at'=>ts()]);
 return $o;
}
function member(Connection $db,string $org,array $u,string $role):void{$db->insert('organization_memberships',['id'=>id(),'organization_id'=>$org,'user_id'=>$u[0],'role'=>$role,'status'=>'active','created_at'=>ts(),'updated_at'=>ts()]);}
function patient(Connection $db,array $u):string{
 $p=id();$db->insert('patients',['id'=>$p,'user_id'=>$u[0],'given_name'=>'Synthetic','family_name'=>'Patient','birth_date'=>'1990-01-01','country_code'=>'NL','preferred_language'=>'en','version'=>1,'created_at'=>ts(),'updated_at'=>ts()]);return $p;
}
function claim(Connection $db,ClaimsLedger $ledger,string $provider,string $p,array $clinician,array $parts):array{
 $e=id();$db->insert('clinical_encounters',['id'=>$e,'logical_id'=>$e,'patient_id'=>$p,'version'=>1,'status'=>'active','recorded_at'=>ts(),'created_at'=>ts(),'author_user_id'=>$clinician[0],'origin'=>'human','confirmed_at'=>ts(),'confirmed_by_user_id'=>$clinician[0],'kind'=>'consultation','summary'=>'synthetic encounter','provider_organization_id'=>$provider]);
 $c=$ledger->create($provider,$p,$e,$clinician[0],'NL','CONSULT',10000,$parts,['test'=>'SYNTHETIC'],id(),'EUR');
 if(!$ledger->status($c['id'],'draft','attested',$clinician[0])||!$ledger->status($c['id'],'attested','exported',$clinician[0]))throw new RuntimeException('Core ledger setup failed');
 return $ledger->details($c['id']);
}
function mut(PayerService $s,string $o,array $u,string $op,array $b,?string $key=null):array{return $s->mutate($o,$u[0],$u[1],$op,$b+['confirm'=>true],$key??id());}
function planBody():array{return ['service_code'=>'CONSULT','currency'=>'EUR','max_minor'=>10000,'start_date'=>day(-2),'end_date'=>day(30),'terms_ref'=>'SYNTH-TERMS-001','authority_ref'=>'SYNTH-AUTHORITY-001'];}
function plan(PayerService $s,string $o,array $admin,array $review):string{
 $p=mut($s,$o,$admin,'plan.create',planBody())['id'];
 mut($s,$o,$review,'plan.activate',['plan_id'=>$p]);return $p;
}
function cov(PayerService $s,string $o,array $patient,array $review,string $patientId,string $plan):string{
 $c=mut($s,$o,$patient,'coverage.request',['patient_id'=>$patientId,'plan_id'=>$plan,'terms_ref'=>'SYNTH-TERMS-001','member_ref'=>'SYNTH-PAYER-MEMBER'])['id'];
 mut($s,$o,$review,'coverage.review',['coverage_id'=>$c,'decision'=>'active','evidence_ref'=>'SYNTH-MEMBER-001']);return $c;
}
function share(array $c,string $payer):string{foreach($c['allocations'] as $s)if($s['payer_organization_id']===$payer)return $s['id'];throw new RuntimeException('No test share');}
function remit(string $share,int $amount,string $ref):array{return ['share_id'=>$share,'amount_minor'=>$amount,'currency'=>'EUR','external_ref'=>$ref,'evidence_ref'=>'SYNTH-BANK-001','settled_on'=>day()];}
if(($argv[1]??'')==='worker'){
 $name=$argv[2]??'';if(!preg_match('/^cpayers-race-[0-9a-f]{24}$/D',$name))throw new RuntimeException('Invalid worker');
 $db->fetchOne("SELECT set_config('application_name',?,false)",[$name]);echo "READY\n";flush();
 $p=json_decode(stream_get_contents(STDIN),true,12,JSON_THROW_ON_ERROR);
 try{echo json_encode(['status_code'=>200]+mut($svc,$p['org'],$p['user'],'plan.create',$p['body'],$p['key']));}
 catch(PayerException $e){echo json_encode(['status_code'=>$e->status]);}
 catch(Throwable $e){echo json_encode(['status_code'=>500]);}exit;
}
$gov=org($db,'government');$ins=org($db,'insurer');$other=org($db,'insurer');$provider=org($db,'clinic');$legacy=org($db,'insurer');
foreach([$gov,$ins,$other] as $o)$cfg->apply('enable',['organization_id'=>$o,'evidence_ref'=>'SYNTH-ENABLE']);
$admin=user($db,'admin');$review=user($db,'review');$billing=user($db,'billing');$auditor=user($db,'auditor');$foreign=user($db,'foreign');$patient=user($db,'patient');$stranger=user($db,'stranger');$clinician=user($db,'clinician');$providerAdmin=user($db,'provider-admin');
foreach([$gov,$ins] as $o){member($db,$o,$admin,'owner');member($db,$o,$review,'administrator');member($db,$o,$billing,'billing');member($db,$o,$auditor,'auditor');}
member($db,$other,$foreign,'owner');member($db,$provider,$providerAdmin,'owner');member($db,$provider,$clinician,'clinician');
$p=patient($db,$patient);$p2=patient($db,$stranger);
reject(fn()=>mut($svc,$gov,$auditor,'plan.create',planBody()),403,'auditor cannot mutate');
reject(fn()=>mut($svc,$other,$admin,'plan.create',planBody()),403,'cross-tenant admin denied');
reject(fn()=>$svc->organizations($admin[0],$foreign[1]),401,'token bound to same actor');
$key=id();$r=mut($svc,$gov,$admin,'plan.create',planBody(),$key);$gp=$r['id'];
check(mut($svc,$gov,$admin,'plan.create',planBody(),$key)['replayed']===true,'idempotent plan creation');
reject(fn()=>mut($svc,$gov,$admin,'plan.create',[...planBody(),'max_minor'=>5000],$key),409,'changed payload conflicts');
reject(fn()=>mut($svc,$gov,$admin,'plan.activate',['plan_id'=>$gp]),403,'creator cannot activate own plan');
mut($svc,$gov,$review,'plan.activate',['plan_id'=>$gp]);
$ip=plan($svc,$ins,$admin,$review);
reject(fn()=>mut($svc,$gov,$stranger,'coverage.request',['patient_id'=>$p,'plan_id'=>$gp,'terms_ref'=>'SYNTH-TERMS-001','member_ref'=>'SYNTH-PAYER-MEMBER']),404,'foreign patient owner denied');
$gc=cov($svc,$gov,$patient,$review,$p,$gp);$ic=cov($svc,$ins,$patient,$review,$p,$ip);
check(count($svc->patientView($p,$patient[0],$patient[1],0)['coverage'])===2,'patient sees own two coverages');
reject(fn()=>$svc->patientView($p,$stranger[0],$stranger[1],0),404,'patient view isolation');
foreach([$gov,$ins] as $o){
 $agreement=mut($svc,$o,$admin,'agreement.propose',['provider_id'=>$provider,'contract_ref'=>'SYNTH-CONTRACT-'.id()])['id'];
 mut($svc,$o,$providerAdmin,'agreement.accept',['provider_id'=>$provider,'agreement_id'=>$agreement]);
}
$parts=[['payerType'=>'statutory','payerOrganizationId'=>$gov,'amountCents'=>7000],['payerType'=>'insurer','payerOrganizationId'=>$ins,'amountCents'=>2000],['payerType'=>'patient','amountCents'=>1000]];
$claim=claim($db,$ledger,$provider,$p,$clinician,$parts);$g=share($claim,$gov);$i=share($claim,$ins);
$patShare=array_values(array_filter($claim['allocations'],fn($x)=>$x['payer_type']==='patient'))[0]['id'];
$claimId=$claim['claim']['id'];
$items=$svc->view($gov,$billing[0],$billing[1],'claims',0,gmdate('Y-m'))['items'];
check(count($items)===1&&$items[0]['share_id']===$g&&!array_key_exists('patient_id',$items[0])&&!array_key_exists('encounter_id',$items[0]),'payer queue scoped and clinically minimized');
reject(fn()=>$svc->eligibility($gov,$i,$billing[0],$billing[1]),404,'other payer share denied');
$eligible=$svc->eligibility($gov,$g,$billing[0],$billing[1])['items'];
check(count($eligible)===1&&$eligible[0]['coverage_id']===$gc,'actual coverage match');
reject(fn()=>mut($svc,$gov,$billing,'claim.decide',['share_id'=>$g,'decision'=>'approved','coverage_id'=>$ic,'reason'=>'coverage_verified','evidence_ref'=>'SYNTH-REVIEW']),409,'wrong tenant coverage refused');
$decision=mut($svc,$gov,$billing,'claim.decide',['share_id'=>$g,'decision'=>'needs_information','coverage_id'=>null,'reason'=>'provider_evidence_required','evidence_ref'=>'SYNTH-QUERY'])['id'];
mut($svc,$gov,$providerAdmin,'claim.respond',['provider_id'=>$provider,'share_id'=>$g,'decision_id'=>$decision,'evidence_ref'=>'SYNTH-PROVIDER-REPLY']);
$approve=fn($share,$coverage)=>['share_id'=>$share,'decision'=>'approved','coverage_id'=>$coverage,'reason'=>'coverage_verified','evidence_ref'=>'SYNTH-REVIEW'];
mut($svc,$gov,$billing,'claim.decide',$approve($g,$gc));
mut($svc,$ins,$billing,'claim.decide',$approve($i,$ic));
blocked(fn()=>$ledger->receipt($claimId,$g,$gov,$review[0],100,'UNREVIEWED-LEGACY'),'legacy receipt cannot bypass enrolled payer review');
check((int)$db->fetchOne('SELECT paid_cents FROM cm_claim_shares WHERE id=?',[$g])===0,'bypass rollback preserves ledger');
$r=mut($svc,$gov,$billing,'remittance.propose',remit($g,3000,'SYNTH-BANK-001'))['id'];
reject(fn()=>mut($svc,$gov,$billing,'remittance.propose',remit($g,5000,'SYNTH-BANK-002')),409,'pending reservations prevent overpayment');
reject(fn()=>mut($svc,$gov,$billing,'remittance.review',['remittance_id'=>$r,'decision'=>'accepted','evidence_ref'=>'SYNTH-ACCEPT']),403,'billing cannot review');
member($db,$gov,$providerAdmin,'administrator');
reject(fn()=>mut($svc,$gov,$providerAdmin,'remittance.review',['remittance_id'=>$r,'decision'=>'accepted','evidence_ref'=>'SYNTH-ACCEPT']),403,'provider staff cannot approve payer remittance');
$reviewResult=mut($svc,$gov,$review,'remittance.review',['remittance_id'=>$r,'decision'=>'accepted','evidence_ref'=>'SYNTH-ACCEPT'],$key=id());
check($reviewResult['reconciliation']['paidCents']===3000,'review posts original ledger receipt');
check(mut($svc,$gov,$review,'remittance.review',['remittance_id'=>$r,'decision'=>'accepted','evidence_ref'=>'SYNTH-ACCEPT'],$key)['replayed']===true,'lost acknowledgment replays one posted receipt');
check((int)$db->fetchOne('SELECT COUNT(*) FROM cm_claim_receipts WHERE claim_share_id=?',[$g])===1,'one core receipt');
blocked(fn()=>$db->executeStatement("UPDATE cm_cpayers_remittance_reviews SET decision='declined' WHERE remittance_id=?",[$r]),'review evidence immutable');
$self=mut($svc,$gov,$admin,'remittance.propose',remit($g,1000,'SYNTH-BANK-SELF'))['id'];
reject(fn()=>mut($svc,$gov,$admin,'remittance.review',['remittance_id'=>$self,'decision'=>'accepted','evidence_ref'=>'SYNTH-ACCEPT']),403,'administrator cannot review own proposal');
mut($svc,$gov,$review,'remittance.review',['remittance_id'=>$self,'decision'=>'declined','evidence_ref'=>'SYNTH-DECLINE']);
$r2=mut($svc,$gov,$billing,'remittance.propose',remit($g,4000,'SYNTH-BANK-003'))['id'];
mut($svc,$gov,$review,'remittance.review',['remittance_id'=>$r2,'decision'=>'accepted','evidence_ref'=>'SYNTH-ACCEPT']);
$r3=mut($svc,$ins,$billing,'remittance.propose',remit($i,2000,'SYNTH-BANK-004'))['id'];
mut($svc,$ins,$review,'remittance.review',['remittance_id'=>$r3,'decision'=>'accepted','evidence_ref'=>'SYNTH-ACCEPT']);
check($ledger->get($claimId)['status']==='partially_reconciled','payer shares settled but patient share remains');
$ledger->externalReceipt($claimId,$patShare,$provider,$providerAdmin[0],1000,'SYNTH-PATIENT-RECEIPT');
check($ledger->get($claimId)['status']==='reconciled','all three shares settle in original Core ledger');
check($svc->patientView($p,$patient[0],$patient[1],0)['cachemed_account_charge_minor']===0,'patient account remains free');
check(count($svc->view($gov,$auditor[0],$auditor[1],'report',0,gmdate('Y-m'))['items'])===1,'currency-separated current report');
$recon=$svc->view($gov,$auditor[0],$auditor[1],'reconciliation-report',0,gmdate('Y-m'))['items'];check((int)$recon[0]['ledger_posted_minor']===7000&&(int)$recon[0]['externally_settled_minor']===7000,'settlement report agrees with Core ledger');
reject(fn()=>$svc->view($ins,$auditor[0],$auditor[1],'funding',0,gmdate('Y-m')),403,'insurer cannot enter government funding');
$cfg->apply('pause',['organization_id'=>$ins,'evidence_ref'=>'SYNTH-PAUSE']);
mut($svc,$ins,$patient,'coverage.withdraw',['patient_id'=>$p,'coverage_id'=>$ic]);
check($db->fetchOne('SELECT status FROM cm_cpayers_coverage WHERE id=?',[$ic])==='withdrawn','patient withdrawal remains possible while payer paused');
reject(fn()=>$svc->view($ins,$billing[0],$billing[1],'claims',0,gmdate('Y-m')),404,'paused payer workspace fails closed');
// Government funding operates independently of claims and does not create coverage.
$db->insert('cm_programme_audit_frameworks',['id'=>id(),'organization_id'=>$gov,'terms_version'=>'SYNTH-PLATFORM-TERMS','country_code'=>'NL','purpose'=>'accountability','scope'=>'audit-summary','legal_basis_reference'=>'SYNTH-BASIS','legal_review_reference'=>'SYNTH-LEGAL','reviewed_by'=>'SYNTH-REVIEWER','enabled'=>'true','valid_from'=>gmdate('Y-m-d H:i:s',time()-3600),'valid_until'=>gmdate('Y-m-d H:i:s',time()+3600),'created_at'=>ts()]);
$f=$funding->request($p2,$gov,'SYNTH-PLATFORM-TERMS',$stranger[0],'NL');
mut($svc,$gov,$review,'funding.review',['funding_id'=>$f['id'],'decision'=>'approve','evidence_ref'=>'SYNTH-FUNDING-REVIEW']);
check($funding->current($p2)['status']==='active','existing reviewed government record funding approved');
check($svc->patientView($p2,$stranger[0],$stranger[1],0)['coverage']===[],'platform funding does not create clinical reimbursement coverage');
// Non-enrolled legacy payer is explicitly unaffected by the new trigger.
$q=$ledger->agreement($provider,$legacy,'NL','SYNTH-LEGACY-CONTRACT',$admin[0]);$ledger->acceptAgreement($q['id'],$legacy,$providerAdmin[0]);
$old=claim($db,$ledger,$provider,$p2,$clinician,[['payerType'=>'insurer','payerOrganizationId'=>$legacy,'amountCents'=>10000]]);
$legacyShare=share($old,$legacy);
check($ledger->receipt($old['claim']['id'],$legacyShare,$legacy,$review[0],10000,'SYNTH-LEGACY-RECEIPT')['fullyPaid']===true,'non-enrolled payer Core behavior preserved');

function race(Connection $db,string $org,array $who,string $key,array $bodies):array
{
 if($db->fetchOne('SHOW default_transaction_isolation')!=='read committed')throw new RuntimeException('READ COMMITTED test isolation required');
 $workers=[];$results=[];
 try{
  // Establish both independent connections before holding the lock. Startup
  // costs must not consume CareAuthority's 3-second production lock_timeout.
  foreach($bodies as $body){
   $name='cpayers-race-'.bin2hex(random_bytes(12));
   $proc=proc_open([PHP_BINARY,__FILE__,'worker',$name],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
   if(!is_resource($proc))throw new RuntimeException('Cannot start independent race worker');
   $workers[]=['process'=>$proc,'pipes'=>$pipes,'name'=>$name,'body'=>$body];
  }
  foreach($workers as $w)if(fgets($w['pipes'][1])!=="READY\n")throw new RuntimeException('Race worker not ready');
  $db->beginTransaction();
  try{
   $db->fetchOne('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$org]);
   foreach($workers as &$w){
    fwrite($w['pipes'][0],json_encode(['org'=>$org,'user'=>$who,'body'=>$w['body'],'key'=>$key],JSON_THROW_ON_ERROR));
    fclose($w['pipes'][0]);
   }
   unset($w);
   $deadline=microtime(true)+2.0;$waiting=0;
   do{
    $db->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
    $waiting=(int)$db->fetchOne("SELECT COUNT(*) FROM pg_stat_activity WHERE application_name IN (?,?)
      AND wait_event_type='Lock' AND cardinality(pg_blocking_pids(pid))>0
      AND query LIKE 'SELECT id,name,type,country_code FROM organizations%FOR UPDATE%'",
      [$workers[0]['name'],$workers[1]['name']]);
    if($waiting===2)break;
    usleep(10000);
   }while(microtime(true)<$deadline);
   if($waiting!==2)throw new RuntimeException('Race test inconclusive: did not observe both workers blocked on organization lock');
  }finally{
   // Release the barrier even if the overlap assertion fails.
   $db->rollBack();
  }
  foreach($workers as &$w){
   $out=stream_get_contents($w['pipes'][1]);$err=stream_get_contents($w['pipes'][2]);
   fclose($w['pipes'][1]);fclose($w['pipes'][2]);$exit=proc_close($w['process']);
   $result=json_decode($out,true);
   if($exit!==0||!is_array($result))throw new RuntimeException('Race worker failed');
   $results[]=$result;
  }
  unset($w);
  return $results;
 }finally{
  foreach($workers as $w){
   foreach($w['pipes'] as $pipe)if(is_resource($pipe))fclose($pipe);
   if(is_resource($w['process'])){proc_terminate($w['process']);proc_close($w['process']);}
  }
 }
}
$same=race($db,$gov,$admin,id(),[planBody(),planBody()]);
check(count($same)===2&&$same[0]['status_code']===200&&$same[1]['status_code']===200&&$same[0]['id']===$same[1]['id']&&($same[0]['replayed']!==$same[1]['replayed']),'genuine concurrent identical create is one replay');
$diff=race($db,$gov,$admin,id(),[planBody(),[...planBody(),'max_minor'=>4000]]);
$codes=array_column($diff,'status_code');sort($codes);check($codes===[200,409],'genuine concurrent changed request key conflicts');
echo "$n C Payers native checks passed\n";
