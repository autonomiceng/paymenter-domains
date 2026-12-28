<?php
// Enom 444f31c/f7175ff transfer reconciliation; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require_once __DIR__.'/Support/domain-page.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require_once __DIR__.'/Support/fixture-checkpoint.php';
require_once __DIR__.'/Support/attempt-phase.php';
require __DIR__.'/Support/transfer-completion-enom-fixture.php';
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionAttempt;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, HistoryAcceptances};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Contracts\Notices;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ReadCommand};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestNotice, StaffOperationReview};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\{TransferPolling, TransferRejections};
require_once __DIR__.'/Support/WireLimit.php';
$nativeMoney = static function (): array {
    $rows = [];
    foreach (['invoices', 'invoice_items', 'invoice_transactions', 'credits', 'jobs', 'failed_jobs'] as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->get()->map(static fn ($row) => (array) $row)->all();
    }
    return $rows;
};
$proofCommands = ['GetDomainInfo', 'GetRenew', 'GetRegLock', 'GetWPPSInfo', 'GetDomainInfo', 'GetDomainExp', 'TP_GetOrder', 'GetOrderList', 'GetOrderDetail'];
// Limiter admission is outside Client's transport catch. Driver must preserve programmer failures.
$op = $prepare(placeholderComFixtureName('dns-programmer-transfer-placeholder.com'));
$attempt = \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::attempt($op, $op->domain, $binding);
foreach ([new Error('DNS admission error'), new TypeError('DNS admission type error'),
    new LogicException('DNS admission logic error'), new RuntimeException('DNS admission runtime error'),
    new DomainException('Unexpected DNS admission refusal'), new DomainException('Other provider refusal'),
    new class('Registrar read failed.') extends DomainException {},
    new class('Registrar request budget exhausted.') extends RuntimeException {},
    new class('Registrar request deadline reached.') extends RuntimeException {}] as $error) {
    $observe->calls = [];
    $limiter = new WireLimit(10);
    $limiter->onAcquire = static function () use ($limiter, $error): void { if ($limiter->calls === 10) { throw $error; } };
    $context = requestContext($binding, CallConsumer::Staff, $clock, limiter: $limiter);
    $money = $nativeMoney(); $writes = $state->calls; $caught = null;
    try { $readBindings->reader($binding->serverId)->reconcile($attempt, $context); } catch (Throwable $failure) { $caught = $failure; }
    expect($caught === $error, 'Transfer propagates exact DNS admission programmer exception: '.$error::class);
    same([$proofCommands, 10, 9, $money, $writes], [$observe->calls, $limiter->calls, $limiter->released, $nativeMoney(), $state->calls],
        'Transfer reaches optional admission only after proof, without a DNS wire or purchase');
}
$op = $prepare(placeholderComFixtureName('dns-refusal-transfer-placeholder.com'));
$attempt = \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::attempt($op, $op->domain, $binding);
foreach (['refused', 'refused-strict', 'transport', 'malformed', 'duplicate', 'shape'] as $fault) {
    $observe->fault = 'dns-'.$fault; $observe->calls = [];
    $limiter = new WireLimit(10);
    $context = requestContext($binding, CallConsumer::Staff, $clock, limiter: $limiter, stopOnReadFailure: $fault === 'refused-strict');
    $money = $nativeMoney(); $writes = $state->calls;
    $facts = $readBindings->reader($binding->serverId)->reconcile($attempt, $context)->result()->evidence();
    $proof = \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::completion($attempt, $facts, $clock->now());
    expect($proof !== null, 'Transfer retains proof after expected DNS failure: '.$fault);
    same(['9001', ['amount' => '7.00', 'currency' => 'USD'], '2028-01-01', '456', null],
        [$proof['order_reference'], $proof['charge'], $proof['expiry'], $proof['provider_domain_id'], $facts->domain->nameservers],
        'Transfer DNS failure preserves money and ownership without invented nameservers: '.$fault);
    same([[...$proofCommands, 'GetDNS'], 10, 10, $money, $writes],
        [$observe->calls, $limiter->calls, $limiter->released, $nativeMoney(), $state->calls], 'Transfer DNS failure releases admission without writes: '.$fault);
}
$observe->fault = '';
foreach (['budget', 'deadline'] as $fault) {
    $observe->calls = []; $instant = $clock->now(); $deadline = $instant->modify('+250 seconds');
    $limiter = new WireLimit(10);
    if ($fault === 'deadline') {
        $limiter->onAcquire = static function () use ($limiter, $clock, $deadline): void { if ($limiter->calls === 10) { $clock->instant = $deadline; } };
    }
    $context = requestContext($binding, CallConsumer::Staff, $clock, $deadline, $fault === 'budget' ? 9 : 25, limiter: $limiter);
    $facts = $readBindings->reader($binding->serverId)->reconcile($attempt, $context)->result()->evidence();
    $clock->instant = $instant;
    expect(\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::completion($attempt, $facts, $clock->now()) !== null, 'Transfer retains proof after expected local '.$fault.' exhaustion');
    same(null, $facts->domain->nameservers, 'Local capacity failure supplies no nameserver evidence');
    same([$proofCommands, $fault === 'budget' ? 9 : 10, $fault === 'budget' ? 9 : 10],
        [$observe->calls, $limiter->calls, $limiter->released], 'Local exhaustion occurs after proof without DNS transport');
}
$dnsTransfer=$prepare(placeholderComFixtureName('dns-confirmation-transfer-placeholder.com'));
$restoreTransfer=nativeRegistrarCheckpoint($clock,$observe);
foreach (['cap', 'deferred', 'observed'] as $fault) {
    $restoreTransfer();$op=$dnsTransfer->fresh();
    $observe->fault = 'dns-'.$fault;
    $attempt = \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::attempt($op, $op->domain, $binding);
    $limiter = new WireLimit($fault === 'deferred' ? 9 : 10);
    $context = requestContext($binding, CallConsumer::Staff, $clock, limiter: $limiter);
    $facts = $readBindings->reader($binding->serverId)->reconcile($attempt, $context)->result()->evidence();
    $proof = \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::completion($attempt, $facts, $clock->now());
    expect($proof !== null, 'Optional transfer DNS '.$fault.' retains completion proof');
    same(['9001', ['amount' => '7.00', 'currency' => 'USD'], '2028-01-01', '456', 'accepted_history'],
        [$proof['order_reference'], $proof['charge'], $proof['expiry'], $proof['provider_domain_id'], $proof['source']], 'Transfer retains original financial and domain proof: '.$fault);
    same(['7001', 'completed', true], [$facts->transferReference, $facts->transfer->value, $facts->historyComplete], 'Transfer retains original evidence: '.$fault);
    $expectedCommands = $fault === 'deferred' ? $proofCommands : [...$proofCommands, 'GetDNS'];
    same([$expectedCommands, 10, $fault === 'deferred' ? 9 : 10], [$observe->calls, $limiter->calls, $limiter->released], 'Exact transfer proof wires and final admission: '.$fault);
    same($fault === 'observed' ? ['ns1.provider.example', 'ns2.provider.example'] : null, $facts->domain->nameservers?->nameservers, 'Only successful GetDNS supplies observed values: '.$fault);
    if ($fault === 'observed') { same(['observed', 'enom_getdns'], [$facts->domain->nameservers->state, $facts->domain->nameservers->source], 'GetDNS provenance retained'); }
    $observe->calls = []; $limiter = new WireLimit($fault === 'deferred' ? 9 : 10);
    $savedBindings = app()->getBindings();
    $runtimeClass = \Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class;
    $limiterClass = \Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class;
    $savedInstances = [];
    foreach ([$runtimeClass, $limiterClass] as $class) { if (app()->bound($class)) { $savedInstances[$class] = app($class); } }
    app()->instance($runtimeClass, new stdClass); app()->instance($limiterClass, $limiter);
    try {
        $money = $nativeMoney(); $writes = $state->calls;
        $result = $reconcile->run($op->id);
        same('succeeded', $result->fresh()->state, 'Transfer persists proven completion after DNS '.$fault);
        same($proof, ($result->acquisitionAttempt()?->attempt() ?? [])['reconciliation'], 'Persisted proof is the original proof: '.$fault);
        same(['9001', ['amount' => '7.00', 'currency' => 'USD'], '2028-01-01', '456'],
            [$result->provider_order_id, $result->cost['actual'], $result->confirmed_expires_at->format('Y-m-d'), $result->domain->fresh()->provider_domain_id], 'Persisted order, USD charge, expiry and domain ID: '.$fault);
        same('7001', $result->acquisitionAttempt()?->reply()['evidence']['evidence']['transferReference'], 'Persisted transfer reference survives optional read failure');
        same($fault === 'observed' ? 'observed' : null, $result->domain->fresh()->observation['nameservers']['state'] ?? null, 'No invented observed DNS: '.$fault);
        same([$money, $writes], [$nativeMoney(), $state->calls], 'Transfer preserves native money and never purchases again: '.$fault);
        $pollCommands = ['TP_GetOrder', ...array_values(array_filter($expectedCommands, fn($command) => $command !== 'TP_GetOrder'))];
        same([$pollCommands, 10], [$observe->calls, $limiter->calls], 'Terminal polling reuses status before the same exact proof reads: '.$fault);
        $retained = [$result->fresh()->getRawOriginal(), $result->domain->fresh()->getRawOriginal()];
        $reconcile->run($op->id); $engine->execute($op->id);
        same([$pollCommands, 10, $money, $writes, $retained], [$observe->calls, $limiter->calls, $nativeMoney(), $state->calls,
            [$result->fresh()->getRawOriginal(), $result->domain->fresh()->getRawOriginal()]], 'Completed transfer repeat adds no I/O or writes: '.$fault);
    } finally {
        foreach ([$runtimeClass, $limiterClass] as $class) {
            app()->offsetUnset($class);
            if (isset($savedBindings[$class])) { app()->bind($class, $savedBindings[$class]['concrete'], $savedBindings[$class]['shared']); }
            if (isset($savedInstances[$class])) { app()->instance($class, $savedInstances[$class]); }
        }
    }
}
$op = $prepare(placeholderComFixtureName('dns-unproven-transfer-placeholder.com'));
$observe->fault = 'charge';
$attempt = \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::attempt($op, $op->domain, $binding);
$context = requestContext($binding, CallConsumer::Staff, $clock);
$facts = $readBindings->reader($binding->serverId)->reconcile($attempt, $context)->result()->evidence();
same(null, \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::completion($attempt, $facts, $clock->now()), 'Missing charge cannot prove completion');
same(null, $facts->domain->nameservers, 'Unproven completion never enriches DNS');
expect(!in_array('GetDNS', $observe->calls, true), 'Missing financial proof never reads DNS');
$op = $prepare(placeholderComFixtureName('dns-preproof-transfer-placeholder.com'));
$attempt = \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence::attempt($op, $op->domain, $binding); $limiter = new WireLimit(8);
$context = requestContext($binding, CallConsumer::Staff, $clock, limiter: $limiter);
try { $readBindings->reader($binding->serverId)->reconcile($attempt, $context); throw new LogicException('Pre-proof refusal was swallowed'); }
catch (\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred) {}
same([array_slice($proofCommands, 0, 8), 9, 8], [$observe->calls, $limiter->calls, $limiter->released], 'Pre-proof transfer refusal still escapes before order/DNS');
$op = $prepare(placeholderComFixtureName('rounded-transfer-placeholder.com'));
$observe->fault = 'rounded-info';
same('succeeded', $reconcile->run($op->id)->state, 'The dedicated expiry proves the exact year when Info rounds a second earlier');
$op = $prepare(placeholderComFixtureName('full-transfer-placeholder.com'));
$observe->fault = 'rounded-expiry';
$r = $reconcile->run($op->id);
expect(isset($op->payload['epp']) && !array_key_exists('epp', $r->fresh()->payload), 'Confirmed completion clears the saved transfer code');
same($op->acquisitionAttempt()->digest(), $r->acquisitionAttempt()->digest(), 'Completion keeps the original request fingerprint');
same($op->acquisitionAttemptFacts()->requestDigest, $r->acquisitionAttemptFacts()->requestDigest, 'Completion keeps the sealed digest');
same('succeeded',$r->state,'Status, exact unique original charge, expiry and ownership complete'); same('9001',$r->provider_order_id,'Independent billing order ID');
same('7.00',$r->cost['actual']['amount'],'Exact charged USD amount'); same('2028-01-01',$r->confirmed_expires_at->format('Y-m-d'),'Full year added to original expiry');
same('active',$r->domain->status,'Active only after proof'); same('2028-01-01',$r->domain->renewal_policy['billing_anchor']['expiry'],'Transfer billing anchor');
same(['ns1.provider.example','ns2.provider.example'],$r->domain->fresh()->observation['nameservers']['nameservers']??null,'Enom GetDNS values are saved on completed transfer');
same('observed',$r->domain->fresh()->observation['nameservers']['state']??null,'Enom transfer nameservers retain observed provenance');
// The customer waits for this news: the finished transfer gives the shop one notice with the new expiry. An open one gives none.
$notice=static fn(int $serviceId,int $ref):?array=>DB::transaction(static fn()=>Notices::noticeFacts(App\Models\Service::findOrFail($serviceId),'transferred',$ref));
same(['key'=>(int)$r->id,'domain'=>$r->domain->domain,'domain_id'=>(int)$r->domain_id,'notice'=>'transferred','expires'=>'Jan 1, 2028'],$notice((int)$r->service_id,(int)$r->id),'A finished transfer gives its notice facts');
$open=$prepare(placeholderComFixtureName('open-transfer-notice-placeholder.com'));same(null,$notice((int)$open->service_id,(int)$open->id),'An open transfer claims nothing');
same(null,App\Models\Service::find($r->service_id)->expires_at,'Native expiry disabled'); expect(RenewalAuthority::completed($r,$r->domain,$binding),'Transfer anchor accepted by renewal consumers');
$completed=$r; $calls=$observe->calls; $reconcile->run($r->id); same($calls,$observe->calls,'Completion refresh sends nothing');
$restoreProof = changeAcquisitionEvidence($r, 'settlement', static function (array $facts): array {
    $facts['reconciliation']['transfer_status'] = 'pending';
    return $facts;
});
try { expect(!RenewalAuthority::completed($r->fresh(), $r->domain, $binding), 'Succeeded label lacks status proof'); }
finally { $restoreProof(); }
$unresolved=$prepare(placeholderComFixtureName('unresolved-transfer-placeholder.com'));
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
$staff=commerceUser();$permissions=['admin.domains.view','admin.domains.manage-policy','admin.domains.settings.enom_answer','admin.domains.operations.credit','admin.domains.manage','admin.invoices.update'];
$role=\App\Models\Role::create(['name'=>'Transfer answers','permissions'=>$permissions]);$staff->update(['role_id'=>$role->id]);
$restoreTransfer=nativeRegistrarCheckpoint($clock,$observe);
foreach (['pending','status','charge','duplicate','short','wrong-day','owner','expiry','nohistory','reversed','race','reject_owned','reject_charge'] as $fault) {
    $restoreTransfer();$op=$unresolved->fresh();$observe->fault=$fault;
    if ($fault==='nohistory') { App\Models\Server::find($op->server_id)->settings()->where('key',HistoryAcceptances::KEY.'_transfer')->delete(); }
    if ($fault==='reversed') { App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>'-0.01','fee'=>'0.00','status'=>'succeeded']); }
    if ($fault==='race') { $observe->during=fn()=>App\Models\InvoiceTransaction::create(['invoice_id'=>$op->invoice_id,'amount'=>'-0.01','fee'=>'0.00','status'=>'succeeded']); }
    $r=$reconcile->run($op->id);
    if (in_array($fault,['reversed','race'],true)) {
        same(['succeeded','active','2028-01-01'],[$r->state,$r->domain->status,$r->domain->provider_expires_at?->format('Y-m-d')],'Exact registrar proof completes despite loss before or during its read');
        same(null,MoneyFacts::returnOf($r),'Completion after loss grants no return');
        continue;
    }
    // A pending read keeps the sent transfer on its read schedule; missing or contradictory proof waits for staff.
    same($fault==='pending'?'pending':'uncertain',$r->state,'Missing/contradictory evidence stays unresolved'); same(null,$r->domain->provider_expires_at,'No inferred expiry'); same(null,$r->cost['actual']??null,'No inferred charge');
    same(null,$r->domain->fresh()->observation['nameservers']??null,'Unproven Enom transfers do not save nameserver facts');
    if (in_array($fault,['pending','status','owner','reject','reject_charge','reject_owned'],true)) { expect(!in_array('GetDNS',$observe->calls,true),'Nameservers are read only after completed transfer ownership'); }
    same(null,$r->acquisitionTerminalProof() ?: null,'Contradictory facts never become terminal');
    expect(isset($r->fresh()->payload['epp']) && $r->fresh()->payload['epp'] === $op->payload['epp'], 'Unresolved transfers retain the exact code');
    if (str_starts_with($fault,'reject')) {
        same($fault==='reject_owned'?'transfer_rejection_contradiction':'transfer_rejection_unreconciled',$r->policy['reconciliation']['reason'],'A charge alone needs finality and fee evidence; ownership still conflicts');
        same(null,$refunds->creditRejected($r->id),'A rejection and charge read alone never returns money');
        \Illuminate\Support\Facades\Auth::setUser($staff);
        $answers=[\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::eligible($r,$clock->now()),\Paymenter\Extensions\Servers\Domains\Admin\Actions\EnomAnswerAction::make($r,'stamp')->isVisible()];
        same($fault==='reject_owned'?[false,false]:[true,true],$answers,'Staff can record the final answer, unless the registrar shows the domain as ours');
    }
}
$op=$prepare(placeholderComFixtureName('sent-rejected-transfer-placeholder.com')); $observe->fault='reject'; $r=$reconcile->run($op->id);
same('uncertain',$r->state,'Rejected status and empty history cannot prove finality or the failed fee'); same('transfer_pending',$r->domain->status,'No invented terminal transfer observation');
same(null,$refunds->creditRejected($r->id),'Unproved finality cannot return money'); expect(\Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations::held($r->domain->domain), 'The original order still holds the name');
same(null,MoneyFacts::returnOf($r->fresh()),'Sent rejection never credited'); same($r->domain->domain,$r->domain->fresh()->reservation_name,'Sent rejection retains reservation');
// Existing native fixture is needed for audited account/attempt locks and the real payment-return lifecycle.
app()->instance(AccountBindings::class,$readBindings);app()->instance(\Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds::class,$refunds);
$settings=new \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites($readBindings);
$staffCredit = static function ($op) use ($staff, $clock): void {
    $op->refresh(); $domain = $op->domain;
    $ticket = StaffOperationReview::ticket($staff->id, $domain->id, $op->id, 'credit', StaffOperationReview::stamp($op, $domain), $clock);
    (new StaffOperations($clock))->run($staff, $domain->id, $op->id, 'credit', $ticket, 'Return the confirmed failed Enom transfer');
};
$review=static fn($row)=>new \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview($staff->id,$row->server_id,null,'enom_answer',
    \Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::ticket($staff->id,$row->server_id,null,'enom_answer',\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::stamp($row->server_id,null)),'Record final synthetic transfer answer');
$answer=static fn($row)=>['operation_id'=>$row->id,'attempt_hash'=>\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::reviewIdentity($row),
    'outcome'=>'transfer_rejected','order_reference'=>'7001','case_reference'=>'synthetic-transfer-case','evidence'=>'Enom checked this account and transfer attempt: finally rejected; no later completion; USD charge and settled refund as recorded.',
    'confirmed'=>true,'final_confirmed'=>true,'charge'=>'7.00','registrar_refund'=>'3.00'];
$answerChecks=[];$observe->fault='down';
foreach(['+1 day','+8 days'] as $delay){
    $clock->instant=$now->modify($delay);$r=$reconcile->run($r->id);$poll=$r->policy['reconciliation'];
    $answerChecks[]=[$poll['transfer_status'],$poll['reason'],$poll['final_check']??null,\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::eligible($r,$clock->now())];
}
$changed=clone $r;$changed->policy=[...$changed->policy,'reconciliation'=>[...$changed->policy['reconciliation'],'reason'=>'transfer_authority_changed']];
same([['rejected','transfer_status_unavailable',null,true],['rejected','transfer_deadline_passed','done',true],false],
    [...$answerChecks,\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::eligible($changed,$clock->now())],'A failed read, including the final check, keeps the rejected-transfer answer available; changed authority does not');
\Illuminate\Support\Facades\Auth::setUser($staff->fresh());same(\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::eligible($changed,$clock->now()),\Paymenter\Extensions\Servers\Domains\Admin\Actions\EnomAnswerAction::make($changed,'stamp')->isVisible(),'Enter Enom\'s answer shows only on a request that can\'t settle itself');
$observe->fault='reject';
$writes=$state->calls;$attempt=$r->acquisitionAttempt()?->attempt();$beforeCredit=\App\Models\Credit::where('user_id',$user->id)->sum('amount');
$clock->instant=$now->modify('+8 days');same(null,$refunds->creditRejected($r->id),'Elapsed time never settles a sent rejection');
$input=$answer($r);$input['charge']='7.001';
try{$settings->run($review($r),$input,$clock->now());expect(false,'Unsettled fee precision must stay with staff');}
catch(\DomainException $e){expect(str_contains($e->getMessage(),'leave this request open'),'Unproved money gives staff a plain next step');}
foreach(['finality','fee','refund','reference','stale','permission','not_processed'] as $fault){
    $input=$answer($r);
    if($fault==='finality'){$input['final_confirmed']=false;}
    if($fault==='fee'){unset($input['charge']);}
    if($fault==='refund'){$input['registrar_refund']='9.00';}
    if($fault==='reference'){$input['order_reference']='9001';}
    if($fault==='stale'){$input['attempt_hash']=str_repeat('0',64);}
    if($fault==='permission'){$role->update(['permissions'=>array_diff($permissions,['admin.invoices.update'])]);}
    if($fault==='not_processed'){$input['outcome']='not_processed';$input['order_reference']='';}
    commerceReject(fn()=>$settings->run($review($r),$input,$clock->now()));$role->update(['permissions'=>$permissions]);
    same(null,MoneyFacts::returnOf($r->fresh()),'Incomplete or conflicting support evidence never pays');
}
$settings->run($review($r),$answer($r),$clock->now());$r->refresh();
same(null, MoneyFacts::returnOf($r), 'The final Enom answer leaves the payment for Staff Credit');
same(null, $refunds->creditRejected($r->id), 'Automatic recovery cannot approve the first return of a rejected transfer');
Illuminate\Support\Facades\Auth::setUser($staff);
same('credit', RequestNotice::for($r)['action'] ?? null, 'The rejected transfer offers the first refund beside its review state');
require_once __DIR__.'/Support/staff-panel.php';
staffPanel();app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
$refundPage=\Livewire\Livewire::actingAs($staff)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$r->id]);
$refundPage->assertSuccessful();
$refundPage->assertActionVisible('credit');
same(null,MoneyFacts::returnOf($r->fresh()),'Offering a refund does not return money');
expect(!array_key_exists('epp', $r->payload), 'A final registrar rejection clears the code before Staff Credit');
$staffCredit($r); $r->refresh();
same(['rejected','transfer_rejected','cancelled'],[$r->state,$r->domain->status,$r->domain->service->status],'Staff Credit closes the native service');
same($attempt,$r->acquisitionAttempt()?->attempt(),'Sent attempt is preserved, never rewritten as unsent');
same(['amount'=>'4.00','currency'=>'USD'],$r->cost['actual'],'One net failed fee is absorbed and retained');
$final = \Paymenter\Extensions\Servers\Domains\Operations\Authority\PurchaseFinalAnswer::latest($r->acquisitionAttemptFacts())?->answer;
same($staff->id,$final['actor_id'],'Finality and fee evidence retain staff attribution');
same(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($r->amount),MoneyFacts::returnOf($r)['minor'],'Full customer payment returned without deducting the registrar fee');
same(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)$beforeCredit)+\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($r->amount),
    \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor((string)\App\Models\Credit::where('user_id',$user->id)->sum('amount')),'Credit bridge returns exact retail once');
commerceReject(fn()=>$settings->run($review($r),$answer($r),$clock->now()));
same(null,$refunds->creditRejected($r->id),'Repeated recovery never funds a second return');
commerceReject(fn()=>\Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof::requireUnsent($r,$r->domain));
commerceReject(fn()=>$inputs->submitCode(tap(\Illuminate\Http\Request::create('/transfer','POST',['transfer_code'=>'Changed']),fn($q)=>$q->setUserResolver(fn()=>$user)),$r->id));
$engine->execute($r->id);same($writes,$state->calls,'Settlement never replays awaiting_code or another purchase');
expect(\Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations::held($r->domain->domain), 'The original order still holds the name');
commerceReject(fn()=>operationWrite($r->fresh(),['policy'=>[...$r->policy,'enom_answer'=>[...$final,'actor_id'=>0]]]));
// The same finality proof uses the existing original-receipt port, including recovery after a lost refund reply.
require __DIR__.'/Support/money-receipt.php'; class_alias(MoneyReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
$gateway=\App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Transfer receipt fixture','type'=>'gateway','enabled'=>true]);
$original=$prepare(placeholderComFixtureName('rejected-original-refund-placeholder.com'));$observe->fault='reject_charge';$original=$reconcile->run($original->id);
\App\Models\InvoiceTransaction::where('invoice_id',$original->invoice_id)->update(['gateway_id'=>$gateway->id,'transaction_id'=>'synthetic-transfer-receipt']);
$chargedAnswer = static fn ($op) => [...$answer($op),
    'evidence' => 'Enom confirmed transfer 7001 cannot complete. Billing order 9001 has a settled USD 7.00 charge and USD 3.00 refund.'];
$settings->run($review($original), $chargedAnswer($original), $clock->now());
$lost=false;try{$staffCredit($original);}
catch(RuntimeException $e){same('Synthetic reply lost after acceptance',$e->getMessage(),'The lost gateway reply is exercised');$lost=true;}
expect($lost,'Lost refund reply must surface');
refundTurn();$original->refresh();
same('original_payment',MoneyFacts::returnOf($original)['to'],'Capable gateway returns the original receipt');
same(0,\Paymenter\Extensions\Servers\Domains\Money\Returns\ReturnOutcome::of($original)->pending(),'Lost refund reply recovers to a settled return');
same(1,MoneyReceiptGateway::$sends,'Recovery returns one customer payment for one finally failed transfer');
// An exact Enom status can arrive after the expired reader was fenced by a case-backed answer.
$late = $prepare(placeholderComFixtureName('late-enom-transfer-placeholder.com'));
$observe->fault = 'reject_charge';
$late = $reconcile->run($late->id);
App\Models\InvoiceTransaction::where('invoice_id', $late->invoice_id)->update([
    'gateway_id' => $gateway->id, 'transaction_id' => 'synthetic-late-transfer-receipt',
]);
same('rejected', $late->policy['reconciliation']['transfer_status'], 'The first check records the rejection');
$clock->instant = new DateTimeImmutable('@'.(TransferPolling::cutoff($late) - 2));
$observe->fault = 'owner';
$observe->calls = [];
$answered = null;
$sends = MoneyReceiptGateway::$sends;
$observe->during = $answerOnStatus = static function () use (
    &$answerOnStatus, &$answered, $late, $observe, $clock, $settings, $review, $chargedAnswer
): void {
    if (end($observe->calls) !== ReadCommand::Transfer->value) { $observe->during = $answerOnStatus; return; }
    $until = $late->fresh()->acquisitionAttemptFacts()->readUntil;
    same($clock->now()->getTimestamp() + 2, $until?->getTimestamp(), 'The final status exchange starts just before the lease expires');
    $clock->instant = $until;
    $settings->run($review($late), $chargedAnswer($late), $clock->now());
    $closed = $late->fresh();
    $sealed = $closed->acquisitionAttemptFacts();
    $finalAnswer = PurchaseFinalAnswer::latest($sealed);
    expect(TransferRejections::proved($closed, $closed->domain), 'The answer authorizes Staff Credit before the reply');
    same(['7001', '9001'], [$finalAnswer->answer['order_reference'], $finalAnswer->answer['billing_reference']],
        'The answer binds the separate transfer and billing references');
    same([$finalAnswer->reviewedRevision + 1, $finalAnswer->revision, null],
        [$finalAnswer->revision, $sealed->purchaseEvidence->revision, $sealed->readToken], 'The answer fences the expired reader');
    $answered = [$closed, $sealed->purchaseEvidence];
};
$finished = $reconcile->run($late->id);
expect($answered !== null, 'The staff answer was recorded before the late status returned');
[$closed, $before] = $answered;
$refused = false;
try { $staffCredit($finished); }
catch (DomainException) { $refused = true; }
$handoffs = MoneyReceiptGateway::$sends - $sends;
same(0, $handoffs, 'Unexpected original-payment handoffs after late Enom completion: '.$handoffs);
same([true, null], [$refused, MoneyFacts::returnOf($finished->fresh())], 'Late Enom completion refuses Staff Credit');
$after = $finished->acquisitionAttemptFacts()->purchaseEvidence;
same([true, $before->revision + 1, $before->order, 'none'],
    [$after->transferSeenCompleted, $after->revision, $after->order, $after->ownership],
    'Only the scoped transfer completion advances purchase evidence');
same([$closed->state, $closed->policy, MoneyFacts::evidence($closed)], [$finished->state, $finished->policy, MoneyFacts::evidence($finished)],
    'The expired read leaves the recorded answer and settlement state intact');
// Enom's completed status names this exact transfer, so no later case records it as rejected: not on the closed request,
// nor on an open one whose read ran out of time after that status.
$open = $prepare(placeholderComFixtureName('interrupted-enom-completion-placeholder.com'));
$observe->fault = 'reject_charge';
$open = checkedAttempt(['uncertain', 'rejected'], fn () => $reconcile->run($open->id),
    fn ($r) => [$r->state, $r->policy['reconciliation']['transfer_status']], 'Enom first reports a rejection');
$clock->instant = new DateTimeImmutable('@'.$open->policy['reconciliation']['next_at']);
$observe->fault = 'short'; $observe->unowned = true; $observe->calls = [];
$observe->during = $expireOnStatus = static function () use (&$expireOnStatus, $open, $observe, $clock): void {
    if (end($observe->calls) !== ReadCommand::Transfer->value) { $observe->during = $expireOnStatus; return; }
    $clock->instant = $open->fresh()->acquisitionAttemptFacts()->readUntil;
};
$open = checkedAttempt(['uncertain', 'rejected', true, 'none'], fn () => $reconcile->run($open->id),
    fn ($r) => [$r->state, $r->policy['reconciliation']['transfer_status'], $r->acquisitionAttemptFacts()->purchaseEvidence->transferSeenCompleted,
        $r->acquisitionAttemptFacts()->purchaseEvidence->ownership], 'An interrupted read keeps the completion and leaves the request open');
$stored = static fn ($row) => [$row->state, $row->safe_code, PurchaseFinalAnswer::latest($row->acquisitionAttemptFacts())?->id];
$before = ['closed' => $stored($finished->fresh()), 'open' => $stored($open->fresh())];
$refusals = checkedAttempt(['closed' => [true, $before['closed'], false, null], 'open' => [true, $before['open'], false, null]],
    static function () use ($finished, $open, $settings, $review, $chargedAnswer, $clock): array {
        $refusals = [];
        foreach (['closed' => $finished->fresh(), 'open' => $open->fresh()] as $kind => $row) {
            $input = [...$chargedAnswer($row), 'evidence' => 'Enom reviewed transfer 7001 and billing order 9001 again and says the transfer is finally rejected.'];
            try { $settings->run($review($row), $input, $clock->now()); }
            catch (DomainException $e) { $refusals[$kind] = $e->getMessage(); }
        }
        return $refusals;
    },
    static function (array $refusals) use ($finished, $open, $stored): array {
        $seen = [];
        foreach (['closed' => $finished->fresh(), 'open' => $open->fresh()] as $kind => $row) {
            $seen[$kind] = [isset($refusals[$kind]), $stored($row), TransferRejections::proved($row, $row->domain), MoneyFacts::returnOf($row)];
        }
        return $seen;
    }, 'A completed Enom transfer takes no rejection and proves no refund');
foreach (['closed' => $finished, 'open' => $open] as $kind => $row) {
    $notice = RequestNotice::for($row->fresh(), []);
    if ($kind === 'closed') { same($refusals[$kind], $notice['title'], 'The request page gives the same reason'); }
    same($kind === 'open' ? 'recheck' : null, $notice['action'] ?? null, 'Only the open transfer offers the status check');
    same($kind === 'open', isset($notice['fallback']), 'The open transfer names who can run the check');
}
$observe->fault = ''; $observe->unowned = false;
checkedAttempt(['succeeded', '2028-01-01'], static function () use ($reconcile, $open) {
    $reconcile->resume($open->id, 'provider_facts_updated');
    return $reconcile->run($open->id);
}, fn ($r) => [$r->state, $r->confirmed_expires_at?->format('Y-m-d')], 'Checking the status completes the open transfer');
// A rejection without complete charge history stays open: no candidates were looked for, so none were ruled out.
$op=$prepare(placeholderComFixtureName('unreconciled-rejected-transfer-placeholder.com')); $observe->fault='reject';
App\Models\Server::find($op->server_id)->settings()->where('key',HistoryAcceptances::KEY.'_transfer')->delete(); $r=$reconcile->run($op->id);
same('uncertain',$r->state,'Unreconciled rejection is not terminal'); same(null,$r->acquisitionTerminalProof() ?: null,'No terminal evidence without charge history');
same('transfer_rejection_unreconciled',$r->policy['reconciliation']['reason'],'Staff see why it stays open'); expect($r->domain->status!=='transfer_rejected','Domain not marked rejected yet');
// Some registries publish no expiry date. The transfer then completes on the registrar's own date, but only with our exact
// charge and a full year after the order. The old date stays unknown and the domain's history says so.
$clock->instant=$now; $op=$newTransfer(placeholderComFixtureName('missing-transfer-baseline-placeholder.com')); $makeTransfer(); $state->rdapUnknown=true;
HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,86400,'enom_transfer_v1'));
// The send starts after the claim, so a history time taken from the wrong one shows.
$atClaim=AttemptPhase::arm((int)$op->id,AcquisitionAttempt::key('transfer'),'claim',static function()use($clock):void{$clock->instant=$clock->now()->modify('+1 second');});
$r=$engine->execute($op->id);$atClaim->fired('Time passes between the claim and the send');
expect($r->acquisitionAttemptFacts()->sealedAt>$r->acquisitionAttemptFacts()->claimedAt,'The send is later than the claim');
$observe->name=$op->domain->domain; $observe->fault=''; $clock->instant=$now->modify('+6 minutes');
// Each full read has its own account minute and must reach the order, or a refusal below would prove nothing.
$fullRead=static function()use($reconcile,$op,$observe,$clock){
    $clock->instant=$clock->now()->modify('+2 minutes');$observe->calls=[];$row=$reconcile->run($op->id);
    expect(in_array('GetOrderDetail',$observe->calls,true),'The status check reads the order');return $row;
};
$observe->charge='9.95';
same(['uncertain',null],[$fullRead()->state,$op->domain->fresh()->provider_expires_at],'Another charge than ours is not enough without the old expiry');
$observe->charge=$r->acquisitionAttempt()->authorizedCost()['amount'];
$observe->fault='short'; $reconcile->resume($op->id,'provider_facts_updated');
same(['uncertain',null],[$fullRead()->state,$op->domain->fresh()->provider_expires_at],'Less than a year after the order adds no year');
$observe->fault=''; $reconcile->resume($op->id,'provider_facts_updated'); $r=$fullRead(); unset($observe->charge); $state->rdapUnknown=false;
same(['succeeded','2028-01-01',null],[$r->state,$r->domain->fresh()->provider_expires_at?->format('Y-m-d'),$r->acquisitionAttempt()->reconciliation()['base_expiry']??null],'A waiting transfer settles on its next full read');
expect(RenewalAuthority::completed($r,$r->domain->fresh(),$binding),'The domain can renew from the registrar\'s date');
// The registrar's old expiry was never read, so History can't say this transfer added a year; the other one can.
$years=static fn($row)=>domainHistory($row->domain,kind:'transfer')[0]['facts']['years'];
same([null,1],[$years($r),$years($completed)],'Only a proven year is named');
$before=domainHistory($r->domain);$restore=changeAcquisitionEvidence($r,'claim',static fn()=>[]);
same(array_column($before,'kind'),array_column(domainHistory($r->domain),'kind'),'Unreadable evidence keeps the history');$restore();
// Renewal authority accepts the exact completed transfer anchor.
$renewalFacts=(new RenewalAuthority($bindings,$clock,offers: $GLOBALS['caps']??null))->capture(new \Paymenter\Extensions\Servers\Domains\Renewal\RenewalRequest($completed->domain_id,$completed->authority_generation,$completed->domain->confirmed_revision,'2028-01-01','456'));
same($completed->domain->domain,$renewalFacts[1],'Transfer anchor admitted by execution consumer');
// The renewal billing consumer creates one native annual renewal debt from the transfer anchor.

fixtureRules($completed->server_id, ['early_renewal'=>true]);
$billing=new \Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling($bindings,$guard,$clock,catalogue: $GLOBALS['caps']??null);
$invoice=$billing->invoice($completed->domain_id,$user); $renew=Paymenter\Extensions\Servers\Domains\Models\Operation::where('invoice_id',$invoice->id)->sole();
same('2028-01-01',$renew->base_expires_at->format('Y-m-d'),'Transfer full-term anchor starts next billing cycle');
same('2029-01-01',$renew->expected_expires_at->format('Y-m-d'),'One complete renewal year'); StoredWait::unpaid($renew,'pending')->check('Billing grants no write authority');same('pending',$invoice->fresh()->status,'Billing grants no write authority');
same($invoice->id,$billing->invoice($completed->domain_id,$user)->id,'Transfer renewal billing is idempotent');
same(null,$invoice->items->sole()->reference_id,'Renewal debt has no native service dispatch');
// A pending wait stays quiet only while its reads work and will continue.
Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema::install();
$raised=static function($op)use($clock):bool {
    $d=$op->domain->fresh();$now=$clock->now()->getTimestamp();
    return \Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::retained(['domain'=>$d,'operations'=>$d->operations()->get()],$now)!==[];
};
// A pending recovery must not manufacture the separate changed-charge anomaly.
$op=$prepare(placeholderComFixtureName('quiet-wait-placeholder.com'));$observe->charge=$op->acquisitionAttempt()?->authorizedCost()['amount'];$observe->fault='pending';$reconcile->run($op->id);
expect(!$raised($op),'A healthy pending read stays quiet');
$clock->instant=new DateTimeImmutable('@'.$op->fresh()->policy['reconciliation']['next_at']);
$observe->fault='down';$r=$reconcile->run($op->id);same('pending',$r->policy['reconciliation']['transfer_status'],'A failed read keeps the older status');
expect($raised($op),'A failed read alerts even with an older pending status');
$clock->instant=new DateTimeImmutable('@'.$r->policy['reconciliation']['next_at']);
$observe->fault='pending';$reconcile->run($op->id);expect(!$raised($op),'A read that works ends the failure');
$clock->instant=$clock->now()->modify('+25 hours');expect($raised($op),'A day with no read alerts');
$reconcile->run($op->id);expect(!$raised($op),'A fresh read clears the stale wait');
for($i=0;$i<2;$i++){$clock->instant=new DateTimeImmutable('@'.$op->fresh()->policy['reconciliation']['next_at']);$reconcile->run($op->id);}
same('transfer_pending',$op->fresh()->policy['reconciliation']['reason'],'Healthy pending reads continue past the old limit');
expect(!$raised($op),'Continuing healthy polling stays quiet');
$clock->instant=new DateTimeImmutable('@'.$op->fresh()->policy['reconciliation']['next_at']);$observe->fault='status';$reconcile->run($op->id);
$calls=$observe->calls;$clock->instant=new DateTimeImmutable('@'.$op->fresh()->policy['reconciliation']['next_at']);$reconcile->run($op->id);
same($calls,$observe->calls,'Unexpected results stop after the poll limit');expect($raised($op),'Stopped anomalous polling alerts');
$first=$prepare(placeholderComFixtureName('first-read-down-placeholder.com'));$observe->fault='down';$reconcile->run($first->id);expect($raised($first),'An accepted transfer whose first read fails alerts');
// A status read without proof sends the pending transfer to staff; its later pending final check still keeps the
// second-week follow-up.
$op=$prepare(placeholderComFixtureName('follow-up-after-failed-read-placeholder.com'));
same('pending',$op->fresh()->state,'Fixture: the registrar took the transfer as pending');
$approveLiveHistory(16);
HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,16*86400,'enom_transfer_v1'));
$observe->charge=$op->acquisitionAttempt()->authorizedCost()['amount'];
$observe->billDate=$op->acquisitionAttempt()->sentAt()->setTimezone(new DateTimeZone('America/Denver'))->modify('+1 second')->format('m/d/Y g:i:s A');
$observe->fault='status';
$op=checkedAttempt(['uncertain'],fn()=>$reconcile->run($op->id),fn($r)=>[$r->state],'Fixture: a status read without proof sends the transfer to staff');
$observe->fault='pending';$observe->unowned=true;$observe->orders=0;
$clock->instant=new DateTimeImmutable('@'.TransferPolling::deadline($op));
$followUp=static fn($r)=>TransferPolling::schedule($r,$clock->now()->getTimestamp());
checkedAttempt(['done',null,true],fn()=>$reconcile->run($op->id),fn($r)=>[$r->policy['reconciliation']['final_check']??null,$followUp($r)['stop_reason'],$followUp($r)['next_read_at']!==null],
    'A pending final check after a failed read keeps the second-week follow-up read');
$observe->fault='';$observe->unowned=false;$observe->orders=1;$observe->calls=[];unset($observe->charge,$observe->billDate);
// Enom bills a transfer when it is sent or when it finishes days later, in its own local time. One order for the name, dated
// from the send until this read and at the cost we authorized, completes it; anything else stays with staff.
$finish=static function(string $case,array $facts=[],string $billed='+5 days +513 seconds')use($prepare,$approveLiveHistory,$reconcile,$observe,$clock,&$binding){
    $approveLiveHistory(1);$op=$prepare(placeholderComFixtureName($case.'-transfer-placeholder.com'));$approveLiveHistory(30);
    HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,30*86400,'enom_transfer_v1'));
    $sent=$op->acquisitionAttempt()->sentAt();$clock->instant=$sent->modify('+5 days +20 minutes');
    foreach(['charge','orderExpiry','orderExtra','twins'] as $key){unset($observe->$key);}
    $observe->orders=1;$observe->billDate=$sent->modify($billed)->setTimezone(new DateTimeZone('America/Denver'))->format('n/j/Y g:i:s A');
    foreach($facts as $key=>$value){$observe->$key=$value;}
    return $reconcile->run($op->id);
};
$outcome=static fn($r)=>[$r->state,$r->provider_order_id,$r->state==='succeeded'?RenewalAuthority::completed($r,$r->domain->fresh(),$binding):$r->policy['reconciliation']['reason']];
$settled=['succeeded','9001',true];$unmatched=['uncertain',null,'transfer_completion_unconfirmed'];$charged=['uncertain',null,'transfer_charge_unexpected'];
$code='Secret-Code-4711';$logged=[];\Illuminate\Support\Facades\Log::listen(static function($entry)use(&$logged):void{$logged[]=json_encode([$entry->message,$entry->context]);});
$unproved=[];
foreach([
    'billed at sending'=>[$settled,[],'+1 second'],
    'billed when finished'=>[$settled,[]],
    'order names no expiry'=>[$settled,['orderExpiry'=>'']],
    'order carries the code'=>[$settled,['orderExtra'=>'<DomainPassword>'.$code.'</DomainPassword>']],
    'order names another expiry'=>[$unmatched,['orderExpiry'=>'2027-01-01']],
    'order names an unreadable expiry'=>[$unmatched,['orderExpiry'=>'13/45/2028 1:00:00 AM']],
    'billed before the send'=>[$unmatched,[],'-13 hours'],
    'two orders'=>[$charged,['orders'=>2,'twins'=>true]],
    'wrong cost'=>[$charged,['charge'=>'9.95']],
] as $case=>$given){
    $unproved[$case]=checkedAttempt($given[0],fn()=>$finish(str_replace(' ','-',$case),...array_slice($given,1)),$outcome,'A finished transfer, '.$case);
}
$order=(new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ResponseParser)->parse(ReadCommand::Order,
    '<interface-response><Command>GetOrderDetail</Command><ErrCount>0</ErrCount><Done>true</Done><Order><OrderID>9001</OrderID><OrderDetail><Description>example.com</Description><DomainPassword>'.$code.'</DomainPassword></OrderDetail></Order></interface-response>');
same(['description'=>'example.com','domainpassword'=>'withheld'],$order->value('order.orderdetail'),'Readers learn that an order carries a code, never the code');
$scanBefore=static fn($acceptance)=>hash('sha256','history_scan_v1:open_validation_v2'.json_encode($acceptance,JSON_THROW_ON_ERROR));
same([false,true],array_map(static function(string $kind)use($binding,$scanBefore){$a=new HistoryAcceptance($binding,'America/Los_Angeles',0,86400,$kind);
    return \Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryScan::revision($a)===$scanBefore($a);},['enom_transfer_v1','enom_registration_v1']),'A transfer search saved under the old dates starts again; others keep their progress');
$carried=$unproved['order carries the code'];
expect(!str_contains(json_encode([$logged,$carried->policy,$carried->acquisitionAttempt()->attempt(),$carried->acquisitionAttemptFacts()->purchaseEvidence]),$code),'The code is neither saved nor logged');
// Staff name the order the checks could not settle on. A wrong number saves nothing, so it can be typed again.
foreach(['two orders'=>'7.00','wrong cost'=>'9.95'] as $case=>$charge){
    $row=$unproved[$case]->fresh();$observe->name=$row->domain->domain;$observe->charge=$charge;$observe->twins=false;$observe->orders=2;
    $observe->billDate=$clock->now()->modify('-1 hour')->setTimezone(new DateTimeZone('America/Denver'))->format('n/j/Y g:i:s A');
    \Illuminate\Support\Facades\Auth::setUser($staff->fresh());
    same(true,\Paymenter\Extensions\Servers\Domains\Admin\Actions\EnomAnswerAction::make($row,'stamp')->isVisible(),'Staff can record the order number: '.$case);
    $named=static fn(string $number)=>['operation_id'=>$row->id,'attempt_hash'=>\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::reviewIdentity($row->fresh()),
        'outcome'=>'accepted','order_reference'=>$number,'evidence'=>'Read in the Enom order list.','confirmed'=>true];
    $record=static function(string $number)use($settings,$review,$row,$named,$clock):?string{
        DB::table('domains_read_budgets')->delete();
        try{$settings->run($review($row->fresh()),$named($number),$clock->now());return null;}catch(DomainException $e){return $e->getMessage();}
    };
    $observe->fault='conflicting-expiry';
    expect($record('9001')!==null,'An empty field cannot hide conflicting expiries on the named transfer order');
    $observe->fault='';
    $observe->orderExpiry='13/45/2028 1:00:00 AM';expect($record('9001')!==null,'A named order with an unreadable expiry is refused: '.$case);unset($observe->orderExpiry);
    $wrong=$record('9002');
    same([true,null,true],[str_contains((string)$wrong,'9002'),$row->fresh()->acquisitionAttempt()->answer(),\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers::eligible($row->fresh(),$clock->now())],'Another domain\'s order is refused and saves nothing: '.$case);
    same(null,$record('9001'),'The right order number is saved: '.$case);
    $observe->orders=0;$done=$reconcile->run($row->id);
    same([$settled,$charge,'staff_answer'],[$outcome($done),$done->cost['actual']['amount'],$done->acquisitionAttempt()->reconciliation()['source']],'The named order settles the transfer without a new search: '.$case);
}
unset($observe->charge,$observe->billDate,$observe->twins);
// A sent transfer is paid work: its checks go on when background reads have stopped for the day.
\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema::install();
$liveAccount=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$binding->serverId)->sole();$uid=$liveAccount->stable_identity;
config(['domains.enom_identity.environment'=>'live',
    'domains.enom_live.accounts'=>[$uid=>['fingerprint'=>$binding->fingerprint,'daily_call_cap'=>100,'daily_spend_limit_usd'=>'1000.00']]]);
$day=\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomPurchaseSend::day();
DB::table(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema::TABLE)->updateOrInsert(['account'=>hash('sha256',$uid),'day'=>$day],['used'=>60,'spend_micros'=>0]);
$pollBudget=new \Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferReadBudget($clock);
expect(!CallConsumer::Holding->open($binding)&&$pollBudget->acquire($binding,\Paymenter\Extensions\Servers\Domains\Data\RequestOrigin::Background)!=='','A transfer check may use the calls kept for paid work');
same($day,\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCalls::reserve($binding, CallConsumer::Transfer),'Other paid/read work retains the shared daily allowance');
echo "Transfer unique-charge completion, native funding races, terminal refusal and renewal anchors passed.\n"; $nativeSuccessful=true;
