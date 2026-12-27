<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/src/Claims/Application/ClaimPolicy.php';
require dirname(__DIR__,2).'/src/CPayers/Application/PayerException.php';
require dirname(__DIR__,2).'/src/CPayers/Application/PayerRules.php';
use App\CPayers\Application\{PayerRules as R,PayerException};
$n=0;
function check(bool $v,string $message):void{global $n;if(!$v)throw new RuntimeException($message);$n++;}
function bad(callable $f):void{try{$f();}catch(PayerException $e){check($e->status===422,'expected validation failure');return;}throw new RuntimeException('Invalid input accepted');}
check(R::date('2028-02-29')==='2028-02-29','leap day');
foreach(['2027-02-29','2026-13-01','2026-12-00','2026-12-27T00:00:00Z','2026-1-01',null] as $v)bad(fn()=>R::date($v));
foreach([0,-1,'100',1.0,1000000001,true,null] as $v)bad(fn()=>R::amount($v));
check(R::amount(1000000000)===1000000000,'bounded integer');
foreach(['USD','eur','EUR ','',null] as $v)bad(fn()=>R::currency($v));
check(R::currency('RON')==='RON','currency');
foreach(['x','hello world','<script>','person@example.invalid',str_repeat('x',121),null] as $v)bad(fn()=>R::ref($v));
check(R::ref('EVIDENCE-123')==='EVIDENCE-123','opaque evidence');
bad(fn()=>R::fields(['confirm'=>true,'hidden'=>true],['confirm']));
bad(fn()=>R::confirm('true'));bad(fn()=>R::confirm(1));
bad(fn()=>R::uuid('not-a-uuid'));bad(fn()=>R::month('2026-13'));bad(fn()=>R::limit(-1));
check(R::month('2026-12')==='2026-12','month');
echo "$n C Payers validation checks passed\n";
