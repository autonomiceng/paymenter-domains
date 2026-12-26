<?php
// Enom 444f31c management-actions/request-gates; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureRegistrars=['enom'];
require __DIR__.'/Support/management.php';
use App\Models\Role;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, ManagementEvidence, ManagementRequest};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeDispatch, RuntimeSchema, RuntimeWork};
// Sealed uncertainty is read only; an expired unsealed claim can prepare again within our bounded retry budget.
[$d,$driver]=$holding(placeholderComFixtureName('manage-unsent-auto-placeholder.com'));$op=$submit($d,$driver,'lock',['locked'=>false]);$state->fault='GetDomainInfo';
same('held',$management->run($op->id,$driver)->state,'Preflight loss proves no management send');
for($round=0;$round<5;$round++){$clock->instant=$clock->now()->modify('+16 minutes');Cache::flush();$management->run($op->id,$driver);}
$clock->instant=$clock->now()->modify('+16 minutes');$calls=count($state->calls);$management->run($op->id,$driver);
same(['rejected','management_preparation_failed'],[$op->fresh()->state,$op->fresh()->safe_code],'Five definitely-unsent preparation failures close the nonbillable change');
same(5,count($op->fresh()->managementAttempt()->deferrals),'Our unsent management recovery budget is bounded');same($calls,count($state->calls),'Exhaustion leaves visible request without more reads or writes');
same(true,ManagementEvidence::idle($op->fresh()),'Exhausted unsent operation retains its renewal-safe proof');
// Our own limit adds no deferral, so the wait counts from the later failed try, not from the older deferral.
[$d,$driver]=$holding(placeholderComFixtureName('manage-unsent-wait-placeholder.com'));$op=$submit($d,$driver,'lock',['locked'=>false]);
$after=static function(int $minutes)use($clock,$management,$op,$driver):string{$clock->instant=$clock->now()->modify("+$minutes minutes");Cache::flush();return $management->run($op->id,$driver)->state;};
$state->fault='GetDomainInfo';same('held',$after(0),'The first preparation fails');
$state->during=static function():void{throw new ReadDeferred('Account read budget unavailable.');};same('queued',$after(16),'The retry waits for our own limit');
same('held',$after(16),'The next preparation fails');$calls=count($state->calls);
same(['held',$calls],[$after(1),count($state->calls)],'A failed preparation is not tried again after a minute');
$after(15);same(true,count($state->calls)>$calls,'It is tried again after 15 minutes');
// A worker that died before sending leaves its claim. Once the claim ends, the scheduler takes the change up and sends it once.
require_once __DIR__.'/Support/management-attempts.php';
RuntimeSchema::install();$state->fault='';$state->during=null;
[$d,$driver]=$holding(placeholderComFixtureName('manage-unsent-claim-placeholder.com'));$b=$driver->capabilities()->binding;
$offline=static fn()=>throw new RuntimeException('No unrelated provider calls');$ports=new Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
$ports->register($b->fingerprint,static fn()=>Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimeComposition::make($b,$bindings,$clock,new WriteFeatures(management:true),
    new Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance($b),new Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance($b),
    new Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck(new Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap($offline)),
    new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Registration($b,$offline),new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Transfer($b,$offline),$offline,$driver,true));
app()->instance(RuntimeDispatch::class,new RuntimeDispatch($clock));$work=new RuntimeWork($clock,$ports);
Cache::flush();$left=$submit($d,$driver,'lock',['locked'=>false]);fixtureManagementClaim($left,$clock->now(),$clock->now()->modify('+360 seconds'));
$state->calls=[];Illuminate\Support\Facades\Queue::fake();$work->operation($left->id);same('queued',$left->fresh()->state,'A live claim is left to its worker');
$clock->instant=$clock->now()->modify('+361 seconds');$work->tickOperations();
expect(Illuminate\Support\Facades\Queue::pushed(RunOperation::class)->contains('operationId',$left->id),'The scheduler takes up the ended claim');
(new RunOperation($left->id))->handle($work);same(['held',[]],[$left->fresh()->state,$state->calls],'The ended claim is released with nothing sent');
$clock->instant=$clock->now()->modify('+15 minutes');Cache::flush();(new RunOperation($left->id))->handle($work);
same(['succeeded',1],[$left->fresh()->state,count(array_filter($state->calls,fn($v)=>$v[0]==='SetRegLock'))],'The next scheduled try makes the change, once');
// A change queued before staff turn Orders off waits: nothing is read or sent while they are off.
Cache::flush();$paused=$submit($d,$driver,'lock',['locked'=>true]);$state->calls=[];$bindings->setProcessing($d->server_id,false);
(new RunOperation($paused->id))->handle($work);same(['queued',[]],[$paused->fresh()->state,$state->calls],'A change queued before Orders are turned off is not sent while they are off');
$nativeSuccessful=true;echo "Bounded unsent preparation exhaustion passed.\n";
