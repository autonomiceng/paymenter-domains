<?php
// NameSilo transfer completion: proof, final check, recovery, refusals and requests off; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require __DIR__.'/Support/transfer-completion-namesilo-fixture.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationAttempts;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationWriter;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\StepKey;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDispatch;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAdmission;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalRequest;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
// Pin each case to the prepared read and Carbon clocks explicitly, whatever a reset restores.
$pinned = [$clock->now(), Carbon\Carbon::getTestNow(), Carbon\CarbonImmutable::getTestNow()];
$pin = static function () use ($clock, $pinned): void { [$clock->instant, $native, $immutable] = $pinned; Carbon\Carbon::setTestNow($native); Carbon\CarbonImmutable::setTestNow($immutable); };
$cases = [];
// Synthetic NameSilo transfer evidence
$cases['completion'] = static function () use (&$op, &$prepare, &$r, &$reconcile, &$completed, &$binding, &$calls, &$observe, &$facts, &$clock, &$authority, &$readBindings, &$request, &$admit, &$restore, &$billing, &$bindings, &$guard, &$invoice, &$user, &$renew): void {
    $op=$prepare('full'); $r=$reconcile->run($op->id); $completed=$r;
    same('succeeded',$r->state,'Exact status, Active, flags, unique charge and full added year complete');
    same(true, $r->acquisitionAttemptFacts()->purchaseEvidence->transferSeenCompleted,
        'NameSilo completion is retained without inventing a transfer reference');
    same('7.00',$r->cost['actual']['amount'],'Original transfer charge committed'); same('9001',$r->provider_order_id,'History ID retained without invented original ID');
    same('2028-01-01',$r->domain->provider_expires_at->format('Y-m-d'),'Full year from immutable baseline'); same(1,$r->domain->confirmed_revision,'Revision committed');
    same('active',App\Models\Service::find($r->service_id)->status,'Native service activated'); same(null,App\Models\Service::find($r->service_id)->expires_at,'Native expiry remains null');
    same(['ns1.provider.example','ns2.provider.example'],$r->domain->fresh()->observation['nameservers']['nameservers']??null,'NameSilo domain-info values are saved on completed transfer');
    same('observed',$r->domain->fresh()->observation['nameservers']['state']??null,'NameSilo transfer nameservers retain observed provenance');
    expect(RenewalAuthority::completed($r,$r->domain,$binding),'Transfer anchor accepted');
    $calls=$observe->calls; $reconcile->run($r->id); same($calls,$observe->calls,'Repeated completed reconciliation performs no I/O');
    $op=$prepare('no-status-expiry'); $observe->expiration=[]; same('succeeded',$reconcile->run($op->id)->state,'Optional expiration absent uses proven domain expiry');
    // A registry that publishes no expiry date: the registrar's own date counts with our exact charge and a full year.
    $op=$prepare('no-old-expiry'); changeAcquisitionEvidence($op,'admission',static fn(array $facts):array=>array_replace_recursive($facts,['transfer_admission'=>['base_expiry'=>null]]));
    $observe->fault='short'; $observe->expiration=[]; same('uncertain',$reconcile->run($op->id)->state,'Less than a year after the order adds no year');
    expect(in_array('orderDetails',$observe->calls,true),'The status check read the order');
    $observe->fault=''; $clock->instant=$clock->now()->modify('+2 minutes'); $reconcile->resume($op->id,'provider_facts_updated'); $r=$reconcile->run($op->id);
    same(['succeeded','2028-01-01',null],[$r->state,$r->domain->fresh()->provider_expires_at?->format('Y-m-d'),$r->acquisitionAttempt()->reconciliation()['base_expiry']??null],'NameSilo completes without the old expiry');
    expect(RenewalAuthority::completed($r,$r->domain->fresh(),$binding),'The domain can renew from the registrar\'s date');
    $op = $prepare('mismatched-status-expiry');
    $observe->expiration = ['expiration' => '2027-01-01'];
    $r = $reconcile->run($op->id);
    same(['uncertain', null, null], [$r->state, $r->confirmed_expires_at, $r->cost['actual'] ?? null],
        'A stale status expiry prevents fulfillment despite the matching ownership and charge');
    $op=$prepare('missing-nameservers'); $observe->fault='missing_nameservers'; $r=$reconcile->run($op->id);
    same('succeeded',$r->state,'Missing nameserver readback does not block transfer completion');
    same(['ns1.provider.example','ns2.provider.example'],$r->domain->fresh()->observation['nameservers']['nameservers']??null,'Submitted nameservers remain visible without readback');
    same('requested',$r->domain->fresh()->observation['nameservers']['state']??null,'NameSilo transfer fallback stays unconfirmed');
    // Renewal admission accepts the no-ID anchor and still requires immutable ordinary acquisition proof.
    $observe->name=$completed->domain->domain; $observe->fault=''; $authority=new RenewalAuthority($readBindings,$clock,offers: $GLOBALS['caps']??null);
    $request=new RenewalRequest($completed->domain_id,$completed->authority_generation,$completed->domain->confirmed_revision,'2028-01-01',null);
    $admit=new RenewalAdmission($authority,$readBindings,new RenewalAcceptance($binding,true,true,25),$clock);
    Cache::flush(); same(RenewalCode::Admitted,$admit->check($request)->code,'NameSilo transfer anchor admits ordinary renewal');
    $restore = changeAcquisitionEvidence($completed, 'admission', static function (array $facts): array {
        unset($facts['transfer_admission']['premium']);
        return $facts;
    });
    try {
        Cache::flush(); same(RenewalCode::Cost,$admit->check($request)->code,'No ordinary proof means Cost, never inferred from Active');
    } finally { $restore(); }
    fixtureRules($completed->server_id, ['early_renewal'=>true]);
    $billing=new DomainBilling($bindings,$guard,$clock,catalogue: $GLOBALS['caps']??null); $invoice=$billing->invoice($completed->domain_id,$user);
    $renew=Paymenter\Extensions\Servers\Domains\Models\Operation::where('invoice_id',$invoice->id)->sole();
    same('2028-01-01',$renew->base_expires_at->format('Y-m-d'),'Renewal bills from NameSilo transfer anchor'); same('2029-01-01',$renew->expected_expires_at->format('Y-m-d'),'Fixed full renewal term');
    same($invoice->id,$billing->invoice($completed->domain_id,$user)->id,'Renewal invoice idempotent'); same(null,$invoice->items->sole()->reference_id,'No native renewal dispatch');
    echo "NameSilo transfer completion, financial gates and billing anchors passed.\n";
};
// Native final-check settlement, no registrar calls.
$cases['final-check'] = static function () use (&$op, &$prepare, &$start, &$sent, &$state, &$binding, &$observe, &$reconcile, &$clock, &$attempt, &$settlement, &$step, &$operationId, &$legacy, &$budget, &$i, &$token, &$r, &$job, &$calls, &$next, &$refunds, &$p, &$cutoff, &$before, &$until): void {
    RuntimeSchema::install();
    $op=$prepare('finished-before-deadline');$start=$op->acquisitionStart();$sent=$state->calls;
    HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,8*86400,'namesilo_transfer_v1'));
    $observe->status='Pending at Registry';$reconcile->run($op->id);
    $clock->instant=new DateTimeImmutable('@'.(TransferPolling::deadline($op)-3600));$observe->status='Transfer Completed';
    $clock->instant=$clock->now()->modify('+1 hour');
    same('succeeded',$reconcile->run($op->id)->state,'A transfer finished before expiry completes on its automatic final check');
    $attempt = OperationAttempts::sealed((int) $op->id, new StepKey('transfer', 1));
    $settlement = OperationAttempts::evidence((int) $op->id, $attempt->token->attemptId, 'settlement');
    same('succeeded', $settlement['outcome'] ?? null, 'The original attempt retains the transfer settlement');
    same(null, $attempt->readToken, 'The final check closed its read claim');
    same($sent,$state->calls,'Final check never sends another transfer');same($start->getTimestamp(),$op->fresh()->acquisitionStart()->getTimestamp(),'Original deadline unchanged');
    // A transfer whose attempt ledger is missing has no purchase seal or schedule.
    $op = $prepare('retained-transfer');
    $step = OperationAttempts::step((int) $op->id, new StepKey('transfer', 1));
    $operationId = (int) $op->id;
    DB::transaction(function () use ($step, $operationId): void {
        DB::table(OperationSchema::EVIDENCE)->where('operation_id', $operationId)->delete();
        DB::table(OperationSchema::ATTEMPTS)->where('step_id', $step->id)->delete();
        DB::table(OperationSchema::STEPS)->where('id', $step->id)->delete();
    });
    $legacy = $reconcile->run($operationId);
    same(['uncertain', null, []], [$legacy->state, TransferPolling::deadline($legacy), $observe->calls],
        'Missing seal bounds preserve the request for review with no scheduled provider read');
    same(null, OperationAttempts::sealed($operationId, new StepKey('transfer', 1)), 'A status check imports no replacement seal');
    $op=$prepare('final-capacity');$start=$op->acquisitionStart();
    HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,8*86400,'namesilo_transfer_v1'));
    $clock->instant=new DateTimeImmutable('@'.TransferPolling::deadline($op));$budget=new AccountReadBudget($clock);
    for($i=0;$i<AccountReadBudget::SEARCH_AND_BACKGROUND_LIMIT;$i++){$token=$budget->acquire($binding,RequestOrigin::Background);$budget->release($binding,RequestOrigin::Background,$token);}
    $r=$reconcile->run($op->id);same([],$observe->calls,'Final check yields before its first wire');
    same(true,$r->policy['reconciliation']['staff_alert'],'Unresolved expiry alerts staff while capacity recovery stays automatic');
    $clock->instant=$clock->now()->modify('+61 seconds');Queue::fake();(new RuntimeDispatch($clock))->enqueue($op->id);
    expect(Queue::pushed(RunOperation::class)->contains(fn($job)=>$job->operationId===$op->id),'Final check retries automatically as capacity returns');
    same('succeeded',$reconcile->run($op->id)->state,'Deferred final check completes without staff input');
    same($start->getTimestamp(),$op->fresh()->acquisitionStart()->getTimestamp(),'Deferred final check does not extend the watch');
    $calls=count($observe->calls);$reconcile->run($op->id);same($calls,count($observe->calls),'Final success cannot be checked twice');
    // A partly read final check must retry, but cannot turn into a minute read loop.
    $op=$prepare('partial-final-capacity');HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,8*86400,'namesilo_transfer_v1'));
    $clock->instant=new DateTimeImmutable('@'.TransferPolling::deadline($op));
    for($i=0;$i<AccountReadBudget::SEARCH_AND_BACKGROUND_LIMIT-3;$i++){$token=$budget->acquire($binding,RequestOrigin::Background);$budget->release($binding,RequestOrigin::Background,$token);}
    $r=$reconcile->run($op->id);same(3,count($observe->calls),'Partial final check stops at our background minute limit');
    $next=$r->policy['reconciliation']['next_at'];expect($next>=$clock->now()->getTimestamp()+7200,'Partial final check keeps wire-attempt backoff');
    $clock->instant=$clock->now()->modify('+61 seconds');same(false,TransferPolling::due($r,$clock->now()->getTimestamp()),'Returned minute capacity does not spin partial final reads');
    $clock->instant=new DateTimeImmutable('@'.$next);same('succeeded',$reconcile->run($r->id)->state,'Partial final check retries itself to completion');
    $op=$prepare('unresolved-final');HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,8*86400,'namesilo_transfer_v1'));
    $observe->status='Pending at Registry';$observe->fault='reject';$clock->instant=new DateTimeImmutable('@'.TransferPolling::deadline($op));
    $r=$reconcile->run($op->id);expect(count($observe->calls)>0,'Unresolved expiry is established by one final read');
    same('transfer_deadline_passed',$r->policy['reconciliation']['reason'],'Unresolved final facts give the deadline exception');
    same(null,$refunds->creditRejected($r->id),'Time and a pending final read never grant a refund');
    $calls=count($observe->calls);$clock->instant=$clock->now()->modify('+1 day');$r=$reconcile->run($r->id);
    same(['checkTransferStatus'],array_slice($observe->calls,$calls),'Daily overdue check reads the pending status once');
    $observe->status='Unrecognized status';$clock->instant=$clock->now()->modify('+1 day');$observe->calls=[];
    $r=$reconcile->run($r->id);
    same(['checkTransferStatus'],$observe->calls,'Unknown overdue status does not scan order history');
    same(null,TransferPolling::schedule($r,$clock->now()->getTimestamp())['next_read_at'],'Unknown status requires review');
    // A final capacity wait must not hide a previously observed conflicting charge.
    $p=$r->policy;unset($p['reconciliation']['final_check']);$p['reconciliation']['reason']='transfer_charge_unexpected';
    $p['reconciliation']['staff_alert']=true;$r->update(['policy'=>$p]);
    for($i=0;$i<AccountReadBudget::SEARCH_AND_BACKGROUND_LIMIT;$i++){$token=$budget->acquire($binding,RequestOrigin::Background);$budget->release($binding,RequestOrigin::Background,$token);}
    $r=$reconcile->run($r->id);same('transfer_charge_unexpected',$r->policy['reconciliation']['reason'],'Final capacity refusal preserves an existing anomaly');
    same(true,$r->policy['reconciliation']['staff_alert'],'Capacity refusal cannot clear an anomaly alert');

    $op = $prepare('late-final-check');
    HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,16*86400,'namesilo_transfer_v1'));
    $cutoff = TransferPolling::cutoff($op);
    $clock->instant = new DateTimeImmutable('@'.($cutoff - 2));
    $observe->during = static function () use ($clock, $cutoff) {
        $clock->instant = new DateTimeImmutable('@'.$cutoff);
    };
    $before = nativeFinancialSnapshot($op);
    $r = $reconcile->run($op->id);
    same(['checkTransferStatus'], $observe->calls, 'A final check started before cutoff cannot continue reading at cutoff');
    same($before, nativeFinancialSnapshot($r), 'A late status alone cannot change payments or credits');
    same(null, $r->completed_at, 'Expired evidence cannot settle the transfer');
    $op = $prepare('unreadable-read-lease');
    $attempt = OperationAttempts::sealed((int) $op->id, new StepKey('transfer', 1));
    $until = $clock->now()->modify('+60 seconds');
    DB::transaction(static fn () => OperationWriter::at($clock->now())->openRead($attempt->token, $until));
    same($until->getTimestamp(), TransferPolling::readUntil($op->fresh()), 'A readable sealed attempt reports its read lease');
    DB::table(OperationSchema::EVIDENCE)->where(['attempt_id' => $attempt->token->attemptId, 'kind' => 'claim'])
        ->update(['evidence' => 'unreadable']);
    same(null, TransferPolling::readUntil($op->fresh()), 'An unreadable claim cannot report an active read lease');
    echo "Automatic final completion, deferred final admission and unresolved expiry passed.\n";
};
// Staff authorized a bounded read after the final check; a full account defers it without spending it.
$cases['capacity-recovery'] = static function () use (&$prepare, &$binding, &$observe, &$clock, &$reconcile): void {
    $op=$prepare('manual-admission');$deadline=TransferPolling::deadline($op);HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,9*86400,'namesilo_transfer_v1'));
    $observe->status='Pending at Registry';$clock->instant=new DateTimeImmutable('@'.TransferPolling::deadline($op));$r=$reconcile->run($op->id);
    same('done',$r->policy['reconciliation']['final_check'],'Original final check is already spent');
    $reconcile->resume($r->id,'provider_facts_updated');$budget=new AccountReadBudget($clock);
    for($i=0;$i<AccountReadBudget::SEARCH_AND_BACKGROUND_LIMIT;$i++){$token=$budget->acquire($binding,RequestOrigin::Background);$budget->release($binding,RequestOrigin::Background,$token);}
    $observe->calls=[];$observe->status='Transfer Completed';$r=$reconcile->run($op->id);
    same([],$observe->calls,'Our capacity refusal performs no read');
    same(true,$r->policy['reconciliation']['manual_check'],'Capacity refusal retains the authorized recovery check');
    same(0,count($r->policy['reconciliation_resumptions']??[]),'No-read refusal spends no resumption from the twenty');
    $clock->instant=$clock->now()->modify('+61 seconds');expect(TransferPolling::due($r,$clock->now()->getTimestamp()),'Authorized recovery becomes due without another staff action');
    app()->instance(Runtime::class,new Runtime);app()->instance(ReadLimiter::class,new AccountReadBudget($clock,2));$r=$reconcile->run($op->id);
    same(true,$r->policy['reconciliation']['manual_check'],'Partial admission also retains the authorized bounded recovery');
    same(1,count($r->policy['reconciliation_resumptions']??[]),'A recovery that really read is counted once');
    $clock->instant=new DateTimeImmutable('@'.$r->policy['reconciliation']['next_at']);app()->instance(ReadLimiter::class,new AccountReadBudget($clock,48));
    $r=$reconcile->run($op->id);same('succeeded',$r->state,'Authorized recovery completes automatically when capacity returns');
    same(false,$r->policy['reconciliation']['manual_check'],'Completed recovery consumes its authorization');
    same(1,count($r->policy['reconciliation_resumptions']),'Partial retries do not consume another resumption');
    same($deadline,TransferPolling::deadline($r),'Manual recovery and its capacity retries never move the sealed window');
};
// Staff can read a transfer once its automatic window has closed.
$cases['recovery'] = static function () use (&$clock, &$reconcile, &$op, &$prepare, &$staff, &$r, &$observe, &$ticket, &$resumed): void {
    // Workers missed the entire automatic window, including the final check.
    require_once __DIR__.'/Support/staff-panel.php';
    app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class, $clock);
    app()->instance(OperationReconciliation::class, $reconcile);
    $op = $prepare('missed-final-check');
    $staff = staffUser(['admin.domains.view', 'admin.domains.operations.resume_reads']);
    Illuminate\Support\Facades\Auth::setUser($staff);
    $clock->instant = new DateTimeImmutable('@'.TransferPolling::cutoff($op));
    $r = $reconcile->run($op->id);
    same([], $observe->calls, 'Restart at cutoff cannot backfill a missed final check');
    same([false, true], [RequestOffers::relevant('recheck', $r), RequestOffers::relevant('resume_reads', $r)],
        'Staff can request an audited read after the automatic window expires');
    $ticket = StaffOperationReview::ticket($staff->id, $r->domain_id, $r->id, 'resume_reads', StaffOperationReview::stamp($r, $r->domain), $clock);
    (new StaffOperations($clock))->run($staff, $r->domain_id, $r->id, 'resume_reads', $ticket, 'Review overdue transfer');
    $resumed = $r->fresh();
    same([true, null, TransferPolling::schedule($resumed, $clock->now()->getTimestamp())['next_read_at']],
        [TransferPolling::applies($resumed), $resumed->policy['status_check']['next_at'] ?? null, \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::nextAt($resumed)],
        'A staff resume of a watched transfer keeps one next read time, its read schedule');
    $observe->status = 'Pending at Registry';
    $observe->fault = 'reject';
    $r = $reconcile->run($r->id);
    expect(in_array('checkTransferStatus', $observe->calls, true), 'The authorized read reaches the registrar');
    same('resume_reads', $r->policy['staff_actions'][0]['action'], 'The staff action was recorded');
    same(1, count($r->policy['reconciliation_resumptions']), 'The staff read consumes one resumption');
    same(null, TransferPolling::schedule($r, $clock->now()->getTimestamp())['next_read_at'], 'Manual recovery leaves the automatic window closed');
    echo "Staff can resume reads after the automatic window.\n";
};
// Missing or contradictory proof and the revoked account, each on its own sealed transfer of the one preparation.
$cases['refusals'] = static function () use ($pin, $unresolved): void {
    $pin();
    $unresolved([
        'owner', 'nocharge', 'duplicate',
        'late', 'credited', 'unknowncharge', 'paged', 'nohistory', 'lag',
        'inactive', 'auto', 'short',
    ]);
};
$cases['privacy'] = static function () use ($pin, $prepare, $reconcile, $observe): void {
    $pin();
    $op=$prepare('privacy');$observe->fault='privacy';
    same('succeeded',$reconcile->run($op->id)->state,'Extra protection never blocks completion');
    $calls=$observe->calls;$reconcile->run($op->id);
    same([$calls,[]],[$observe->calls,$op->fresh()->policy['reconciliation']['observed_corrections']],'No replay or automatic removal');
};
$cases['revoked'] = static function () use ($pin, $prepare, $reconcile, $observe, &$binding): void {
    $pin();
    $op=$prepare('revoked');
    Illuminate\Support\Facades\DB::table('domains_accounts')->where('server_id',$binding->serverId)->update(['processing_enabled'=>false]);
    $r=$reconcile->run($op->id);
    same('succeeded',$r->state,'A sent NameSilo transfer reconciles with Registrar requests off');
    $calls=$observe->calls;$reconcile->run($op->id);same($calls,$observe->calls,'A completed transfer never replays');
};
// The transfer RDAP client keeps the bootstrap it read; the reset returns it to the prepared value.
nativeFixtureCases($cases, compact('clock', 'state', 'observe', 'claims', 'reconcile', 'readBindings', 'registry', 'rdap'));
$nativeSuccessful = true;
