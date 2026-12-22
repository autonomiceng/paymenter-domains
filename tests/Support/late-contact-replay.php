<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Replayed payment and stale RunOperation job.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Contracts\{AdmittedRegistrarDriver,Clock,OperationPreflight};
use Paymenter\Extensions\Servers\Domains\Data\{DriverResult, RequestContext};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Operations\{AdmittedOperation, DispatchReadiness};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeDispatch, RuntimeWork};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations;
use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RenewalWriter;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAdmission, RenewalCompletion, RenewalExecution};

// Supply accepted ports so a missing hold cannot pass merely because no executor was installed.
require_once __DIR__.'/offline-acquisition.php';
$exchangeCalls=0;
$unusedExchange=static function()use(&$exchangeCalls):never {$exchangeCalls++;throw new LogicException('Unexpected provider command.');};
$claims=new OperationClaims($bindings,$clock);
$account=Account::where('server_id',$early->server_id)->sole();$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($account);
$features=new WriteFeatures(true,true,true,true);$acceptance=new RenewalAcceptance($binding,true,true,25);
$authority=new RenewalAuthority($bindings,$clock,offers: $GLOBALS['caps']??null);
$renewal=new RenewalExecution($bindings,$authority,new RenewalAdmission($authority,$bindings,$acceptance,$clock),$acceptance,$features,$clock);
$ports=new RuntimePorts;
$ports->register($binding->fingerprint,fn()=>[
    'acquisition'=>offlineAcquisition($binding,$bindings,$clock,$features,$unusedExchange),'reconciliation'=>new OperationReconciliation($claims,$bindings,$clock),
    'renewal'=>$renewal,'renewal_writer'=>new RenewalWriter($binding,$features,$acceptance,fn()=>$renewal,$unusedExchange),
    'renewal_completion'=>new RenewalCompletion($bindings,$clock),'management'=>new DomainManagement($bindings,$clock,$features,true),
    'management_protocol'=>new Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management($binding,$unusedExchange),
]);
app()->instance(Clock::class,$clock);app()->instance(RuntimeDispatch::class,new RuntimeDispatch($clock));
expect($account->processing_enabled&&$ports->accepted($account),'Replay worker has an accepted processing composition');
expect(app(RuntimeDispatch::class)->current($early->fresh()),'Replay worker has current operation authority');
$providerReads=$reads->calls;$beforeReplay=$early->fresh()->getRawOriginal();
$nativeBeforeReplay=nativeFinancialSnapshot($early);
$inputs->paymentAccepted($early->id);
(new RunOperation($early->id))->handle(new RuntimeWork($clock,$ports));
$replayed=$early->fresh();
same('held',$replayed->state,'Payment and worker replay preserve late contact hold');
same('transfer_setup_review_required',$replayed->safe_code,'Payment and worker replay preserve staff review gate');
same($beforeReplay,$replayed->getRawOriginal(),'Payment and worker replay leave corrected operation unchanged');
same($nativeBeforeReplay,nativeFinancialSnapshot($early),
    'Payment and worker replay preserve native/financial state (reminder alerts and deliveries excluded)');
Queue::assertNotPushed(RunOperation::class);
same(0,$exchangeCalls,'Payment and worker replay send no provider command');
same($providerReads,$reads->calls,'Payment and worker replay make zero provider reads');
