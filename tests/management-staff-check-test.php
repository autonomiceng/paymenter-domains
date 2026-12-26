<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Staff Check status after the fast reads, with local provider responses.
declare(strict_types=1);
require __DIR__.'/Support/management-send-bound.php';
// After the fast reads and a busy account, staff Check status waits for the slot, then settles the sealed request once.
require_once __DIR__.'/Support/staff-panel.php';$staff=staffUser(['admin.domains.view','admin.domains.operations.recheck']);
$staffRun=static function($op)use($staff,$clock):void{
    $review=\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::class;
    $key=$review::ticket($staff->id,$op->domain_id,$op->id,'recheck',$review::stamp($op->fresh(),$op->domain->fresh()),$clock);
    (new \Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations($clock))->run($staff,$op->domain_id,$op->id,'recheck',$key,'Review retained management result');
};
[$d,$driver,$op]=$uncertain('bound-staff-recovery');
for($i=1;$i<20;$i++){$management->reconcile($op->id,$driver);}
$history=$op->fresh()->managementAttempt()->reads;$clock->instant=$clock->now()->modify('+15 minutes');$state->locked=false;
app()->instance(\Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts::class,new \Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts(static fn()=>$driver));
\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema::install();
$budget=new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock);
app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class,new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime);
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class,$budget);
$binding=$driver->capabilities()->binding;$origin=\Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background;$lease=$budget->acquire($binding,$origin);$before=count($state->calls);
try{$staffRun($op);expect(false,'Busy account must not report Status checked');}
catch(\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused $e){expect(str_contains($e->getMessage(),'account are busy')&&str_contains($e->getMessage(),'15 minutes'),'Busy account explains when to try again');}
same($before,count($state->calls),'Recovery respects the normal account read budget');$budget->release($binding,$origin,$lease);
$clock->instant=$clock->now()->modify('+15 minutes');$before=count($state->calls);$staffRun($op);
same($before+2,count($state->calls),'Spaced staff check reads beyond a full completed history');
same($history,$op->fresh()->managementAttempt()->reads,'The first twenty completed reads stay immutable');
same('succeeded',$op->fresh()->state,'Staff read can settle the sealed request after the fast limit');
same(true,\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence::resolved($op->fresh(),$d->fresh()),'Latest recovery read supplies completion proof');
$nativeSuccessful=true;echo "Staff Check status after the fast reads passed.\n";
