<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Registrar and payment transports are synthetic.
declare(strict_types=1);
require __DIR__.'/Support/departure-fixture.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalOwnership;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation;

require __DIR__.'/Support/money-receipt.php';
class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
$gateway->update(['extension'=>'AeStripe']);
$auto=new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\AutoPayAuthorization($clock);
$failures=[];
$check=static function(mixed $expected,mixed $actual,string $why)use(&$failures):void{if($expected!==$actual){$failures[]=$why;}};
$refused=static function(callable $call):bool{try{$call();return false;}catch(DomainException){return true;}};
$reviews=static fn()=>DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->whereIn('code',['holding_absent','departure_review'])->whereNull('resolved_at');

// The common transfer-away answer is a definite exception, after a successful ownership read.
same('refreshed',$read(),'Records-enabled positive observation succeeds');
same(true,$d->fresh()->observation['renewal_ownership']['owned'],'The holding starts with a saved positive proof');
$money=$nativeMoney(); $calls=count(MoneyReceiptGateway::$renewalDispatches);
same('domain_not_in_account',$read('absent'),'The existing Enom not-found fixture is classified definitely absent');
$check(false,$d->fresh()->observation['renewal_ownership']['owned']??null,'Not-found replaces the earlier positive ownership proof');
foreach([null,$user] as $actor){$check(true,$refused(fn()=>$billing->invoice($d->id,$actor)),'Not-found refuses '.($actor?'manual':'scheduled').' new debt');}
$check($money,$nativeMoney(),'Not-found creates no debt or payment');
$check($calls,count(MoneyReceiptGateway::$renewalDispatches),'Not-found schedules no Auto Pay');
$check(1,$reviews()->count(),'Not-found raises one immediate departure review');
// Freeze collection authority before a later not-found response; check again at payment time.
$read(); $invoice=$billing->invoice($d->id); $context=$auto->renewalAutoPayContext($invoice->id);
expect(is_array($context),'Positive ownership permits a current collection context');
same(true,DB::transaction(fn()=>$auto->renewalAutoPayStillAllowed($invoice->id,$context)),'Positive ownership permits payment-time confirmation');
$read('absent');
$check(null,$auto->renewalAutoPayContext($invoice->id),'Not-found withdraws collection authority');
$check(false,DB::transaction(fn()=>$auto->renewalAutoPayStillAllowed($invoice->id,$context)),'Not-found refuses a frozen context at payment time');
$read('timeout'); $check(true,RenewalOwnership::blocked($d->fresh()),'Timed-out Sync now cannot clear newly saved absence');
$read(); $check($context,$auto->renewalAutoPayContext($invoice->id),'Same-identity positive ownership re-arms collection');

// Turning record reading off does not hide a definite account-absence answer.
$gateOff=new DomainObservation($readBindings,$clock,new AccountReadBudget($clock),$ports,static fn()=>false);
try{$result=$read('absent',$gateOff);}catch(DomainException|RuntimeException){$result='escaped';}
$check('domain_not_in_account',$result,'Record-gate-off absence reaches the locked evidence writer');
$check(true,RenewalOwnership::blocked($d->fresh()),'Record-gate-off absence fences billing');
$check(1,$reviews()->count(),'Record-gate-off absence raises the same departure review');
same([],$failures,'Not-found and failed-sync regressions: '.implode('; ',$failures));
echo "Definite not-found collection fences passed.\n";
$nativeSuccessful=true;
