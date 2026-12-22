<?php
// Synthetic support closure on native paid transfers; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/transfer-completion-namesilo-fixture.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Admin\Support\SupportDetails;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\EnomAnswerAction;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Money\Returns\RefundProof;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{
    ReconciliationEvidence, RegistrarAnswers, RegistrarCheck,
};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{OrderEvidence, TransferStatus};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, OperationWriter, PurchaseFinalAnswer, ReadToken, StepKey, Transition};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\PurchaseReadFact;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\{TransferPolling,TransferRejections};
app()->instance(Clock::class,$clock);app()->instance(AccountBindings::class,$bindings);
$staff=commerceUser();$permissions=['admin.domains.view','admin.domains.manage-policy','admin.domains.settings.enom_answer','admin.domains.operations.credit','admin.domains.manage','admin.invoices.update'];
$role=App\Models\Role::create(['name'=>'Registrar answers','permissions'=>$permissions]);$staff->update(['role_id'=>$role->id]);
$settings=new StaffSettingsWrites($bindings);
$staffCredit = static function ($op) use ($staff, $clock): void {
    $op->refresh(); $domain = $op->domain;
    $ticket = StaffOperationReview::ticket($staff->id, $domain->id, $op->id, 'credit', StaffOperationReview::stamp($op, $domain), $clock);
    (new StaffOperations($clock))->run($staff, $domain->id, $op->id, 'credit', $ticket, 'Return the confirmed failed transfer');
};
$review=static fn($op)=>new Review($staff->id,$op->server_id,null,'enom_answer',Review::ticket($staff->id,$op->server_id,null,'enom_answer',Review::stamp($op->server_id,null)),'Record exact synthetic registrar answer');
$answer=static fn($op)=>['operation_id'=>$op->id,'attempt_hash'=>RegistrarAnswers::reviewIdentity($op),'outcome'=>'transfer_rejected',
    'order_reference'=>'9001','transfer_status'=>'Transfer Rejected','charge'=>'99.00','registrar_refund'=>'93.05','final_confirmed'=>true,
    'case_reference'=>'synthetic-transfer-case','evidence'=>'Registrar checked this account, domain, original attempt time and exact order. The transfer cannot complete; the charge and refund are settled.','confirmed'=>true];
$rejected=static function($label,$charged=false)use($prepare,$observe,$reconcile){
    $op=$prepare($label);$observe->status='Transfer Rejected';$observe->fault=$charged?'rejectcharge':'reject';
    return $reconcile->run($op->id);
};
$credited = $prepare('support-credited-fee');
$observe->status = 'Transfer Rejected';
$observe->fault = 'owner';
$creditedWire = new class($wire) implements \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\DeadlineTransport {
    public int $details = 0;
    public string $credit = '2.00';
    public function __construct(private readonly object $wire) {}
    public function send($e, $c, $r, #[SensitiveParameter] string $key): \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\TransportResponse
    { throw new LogicException; }
    public function sendWithin($e, $c, $r, #[SensitiveParameter] string $key, int $ms): \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\TransportResponse
    {
        $response = $this->wire->sendWithin($e, $c, $r, $key, $ms);
        if ($r->command !== 'orderDetails') { return $response; }
        $data = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $data['reply']['order_details'][0]['status'] = 'Credited';
        $data['reply']['order_details'][0]['credited_amount'] = $this->credit;
        if (++$this->details === 1) { unset($data['reply']['order_details'][0]['subtotal']); }
        return new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\TransportResponse(200, json_encode($data, JSON_THROW_ON_ERROR));
    }
};
$creditedRegistry = new \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
$creditedRegistry->register('namesilo', ['token'], $verifier, fn ($b, $c) => new
    \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Driver(new
        \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Client($b, $c['token'], $creditedWire), ['renew'], $clock), authenticator: $verifier);
$creditedRead = new \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation($claims, new AccountBindings($creditedRegistry), $clock);
$revisions = [];
for ($read = 0; $read < 3; $read++) {
    $creditedRead->run($credited->id);
    $summary = OperationAttempts::sealed($credited->id, new StepKey('transfer', 1))->purchaseEvidence;
    same(['9001', $read === 0 ? null : '7.00', '2.00', false],
        [$summary->order['reference'], $summary->order['charged_usd'], $summary->order['credited_usd'], $summary->conflict],
        'A credited line retains amounts independently');
    $revisions[] = $summary->revision;
    $clock->instant = $clock->now()->modify('+6 hours');
}
same(3, $creditedWire->details, 'Read the partial detail and both complete replies');
same([$revisions[0] + 1, $revisions[0] + 1], array_slice($revisions, 1), 'Only filling the missing amount advances the evidence revision');
$op=$rejected('support');$attempt=$op->acquisitionAttempt()?->attempt();$writes=$state->calls;
expect(RegistrarAnswers::eligible($op,$clock->now()),'A rejected NameSilo transfer without an invented transfer ID can receive an audited answer');
Illuminate\Support\Facades\Auth::setUser($staff);
$action=\Paymenter\Extensions\Servers\Domains\Admin\Actions\EnomAnswerAction::make($op,Review::stamp($op->server_id,null));
expect($action->isVisible(),'Request answer action is available for NameSilo');
expect(str_contains($action->getLabel(),'NameSilo'),'Request action names the request registrar');
$checkHandoff = static function ($request, array $expected): void {
    $form = EnomAnswerAction::make($request, Review::stamp($request->server_id, null))
        ->getSchema(\Filament\Schemas\Schema::make(new class extends Livewire\Component implements Filament\Schemas\Contracts\HasSchemas {
            use Filament\Schemas\Concerns\InteractsWithSchemas;
            public string $outcome = 'transfer_rejected';
        }));
    $inputs = array_filter($form->getFlatFields(), fn ($field) => $field->isRequired() && !$field instanceof Filament\Forms\Components\Hidden);
    unset($inputs['outcome']);
    $keys = array_keys($inputs);
    sort($keys);
    same($expected, $keys, $request->registrar_key.' rejection requires the exact reference, settlement and one confirmation');
    $required = RegistrarAnswers::results($request, PurchaseFinalAnswer::attempt($request), RegistrarAnswers::correction($request))['transfer_rejected'];
    $confirmation = $inputs['all_orders_reviewed'] ?? $inputs['confirmed'];
    $final = $required[TransferRejections::FINAL] ?? null;
    expect($final && str_contains($confirmation->getLabel(), $final), 'The single attestation includes the final rejection required by the writer');
    $keys = array_diff(array_keys($required), [TransferRejections::FINAL, 'match']);
    sort($keys);
    same($expected, $keys, 'Transfer evidence agrees with the form');
    $question = explode("\n\n", SupportDetails::text($request))[0];
    foreach (array_filter($required) as $field => $fact) {
        expect(str_contains($question, $fact), 'Copied transfer question covers '.$field);
    }
};
$transferKeys = ['charge', 'confirmed', 'evidence', 'order_reference', 'registrar_refund'];
$checkHandoff($op, [...$transferKeys, 'transfer_status']);
$enom = clone $op;
$enom->registrar_key = 'enom';
$checkHandoff($enom, $transferKeys);
foreach(['evidence','confirmation','finality','status','pending','unknown','reference','stale','permission','amount','refund','not_processed'] as $fault){
    $input=$answer($op);
    if($fault==='evidence'){$input['evidence']='';}
    if($fault==='confirmation'){$input['confirmed']=false;}
    if($fault==='finality'){$input['final_confirmed']=false;}
    if($fault==='status'){unset($input['transfer_status']);}
    if($fault==='pending'){$input['transfer_status']='Pending at Registry';}
    if($fault==='unknown'){$input['transfer_status']='Transfer Timed Out';}
    if($fault==='reference'){$input['order_reference']='';}
    if($fault==='stale'){$input['attempt_hash']=str_repeat('0',64);}
    if($fault==='permission'){$role->update(['permissions'=>array_values(array_diff($permissions,['admin.invoices.update']))]);}
    if($fault==='amount'){$input['charge']='99.001';}
    if($fault==='refund'){$input['registrar_refund']='99.01';}
    if($fault==='not_processed'){$input['outcome']='not_processed';$input['order_reference']='';}
    commerceReject(fn()=>$settings->run($review($op),$input,$clock->now()));
    $role->update(['permissions'=>$permissions]);
    same(null,MoneyFacts::returnOf($op->fresh()),'Invalid support evidence never returns money: '.$fault);
}
$foreign=$rejected('foreign');$bad=$answer($foreign);$bad['attempt_hash']=RegistrarAnswers::reviewIdentity($op);
commerceReject(fn()=>$settings->run($review($foreign),$bad,$clock->now()));
$before=App\Models\Credit::where('user_id',$user->id)->sum('amount');
// Through the staff dialog: its one confirmation also states the result and amounts are final, as the writer requires.
Illuminate\Support\Facades\Auth::setUser($staff->fresh());$stamp=Review::stamp($op->server_id,null);
$form=[...array_diff_key($answer($op),['final_confirmed'=>true]),'review_key'=>Review::ticket($staff->id,$op->server_id,null,'enom_answer',$stamp)];
\Paymenter\Extensions\Servers\Domains\Admin\Actions\EnomAnswerAction::make($op->fresh(),$stamp)->data($form)->call();$op->refresh();
same(['rejected','transfer_rejected'],[$op->state,$op->domain->status],'Audited finality records the transfer rejection');
same([$before, null, null], [App\Models\Credit::where('user_id',$user->id)->sum('amount'), MoneyFacts::returnOf($op), MoneyFacts::authorization($op)],
    'Saving a transfer rejection commits no return or authorization');
$role->update(['permissions'=>array_values(array_diff($permissions,['admin.invoices.update']))]);
commerceReject(fn()=>$staffCredit($op));
$role->update(['permissions'=>$permissions]);
$staffCredit($op); $op->refresh();
same('cancelled',$op->domain->service->status,'Staff Credit closes the native service');
same($attempt,$op->acquisitionAttempt()?->attempt(),'Sent attempt remains byte-for-byte intact');
$sealed = OperationAttempts::sealed((int) $op->id, new StepKey('transfer', 1));
$settlement = PurchaseFinalAnswer::latest($sealed)?->answer;
same('transfer_rejected', $settlement['outcome'] ?? null, 'Audited finality settles the exact original attempt');
same(['amount'=>'5.95','currency'=>'USD'],$op->cost['actual'],'Only the net failed fee is absorbed');
same(['99.00','93.05','Transfer Rejected','9001'],array_map(fn($k)=>$settlement[$k],['charge','registrar_refund','transfer_status','order_reference']),'Exact final amounts, status and order retained');
same($staff->id,$settlement['actor_id'],'Accountable staff identity retained');
same(PricingRule::minor($op->amount),MoneyFacts::returnOf($op)['minor'],'Customer receives the full original payment');
same(PricingRule::units((string)$before,2)+PricingRule::units($op->amount,2),PricingRule::units((string)App\Models\Credit::where('user_id',$user->id)->sum('amount'),2),'Customer credit is exact and occurs once');
expect(TransferRejections::proved($op,$op->domain),'Saved finality reconstructs independently');
commerceReject(fn()=>$settings->run($review($op),$answer($op),$clock->now()));
same(null,$refunds->creditRejected($op->id),'Recovery never returns a second payment');
commerceReject(fn()=>RefundProof::requireUnsent($op,$op->domain));
commerceReject(fn()=>operationWrite($op->fresh(),['policy'=>[...($op->policy ?? []), 'enom_answer'=>[...$settlement, 'actor_id'=>0]]]));
$writes=$state->calls;$engine->execute($op->id);same($writes,$state->calls,'Closure never repeats transferDomain');
// The answer can close a charged transfer before or after an expired check finishes.
RuntimeSchema::install();
foreach ([true, false] as $checkFirst) {
    $charged = $rejected($checkFirst ? 'support-check-first' : 'support-answer-first', true);
    $known = PurchaseFinalAnswer::attempt($charged)->purchaseEvidence->order['reference'];
    expect(str_contains(SupportDetails::questions($charged)['transfer_rejected'], $known),
        'The rejection question must identify the order required by transfer accounting');
    $check = new RegistrarCheck($clock);
    $check->deferred = 'read_limit';
    $writer = new OperationWriter($clock);
    $until = $clock->now()->modify('+1 minute');
    $read = DB::transaction(static function () use ($charged, $check, $writer, $until) {
        $locked = $charged->newQuery()->whereKey($charged->id)->lockForUpdate()->firstOrFail();
        $check->capture($locked);
        $sealed = OperationAttempts::sealed((int) $locked->id, new StepKey('transfer', 1), true);
        return $writer->openRead($sealed->token, $until);
    });
    expect($read instanceof ReadToken, 'The pending transfer owns the check before the answer');
    $clock->instant = $until;
    if ($checkFirst) {
        $beforeCheck = $charged->fresh()->policy['status_check'];
        $checked = $check->finish($charged, $read);
        same($beforeCheck, $checked->policy['status_check'], 'An expired check cannot publish a new status');
    }
    $settings->run($review($charged), [...$answer($charged), 'charge'=>'7.00', 'registrar_refund'=>'1.05'], $clock->now());
    $closed = $charged->fresh();
    expect(TransferRejections::proved($closed, $closed->domain), 'The final answer settles the charged transfer and its refund');
    if (!$checkFirst) {
        $before = $closed->policy['status_check'];
        $finished = $check->finish($closed, $read);
        same($before, $finished->policy['status_check'],
            'A check finishing after the rejected transfer writes no status or schedule');
    }
}
// An ownership reply can arrive after expiry while staff close the transfer.
$late = $rejected('support-late-ownership', true);
$step = new StepKey('transfer', 1);
$sealed = OperationAttempts::sealed((int) $late->id, $step);
$credit = static fn () => App\Models\Credit::where('user_id', $user->id)->sum('amount');
$snapshot = static fn ($op) => [$op->state, $op->policy, MoneyFacts::evidence($op), $credit()];
$clock->instant = new DateTimeImmutable('@'.TransferPolling::schedule($late, $clock->now()->getTimestamp())['next_read_at']);
$observe->fault = 'rejectowned';
$observe->calls = [];
$armed = true;
$closedSnapshot = null;
$observe->during = $closeOnOwnership = static function () use (
    &$closeOnOwnership, &$armed, &$closedSnapshot, $late, $step, $observe, $clock, $settings, $review, $answer, $snapshot, $staffCredit
): void {
    if (end($observe->calls) !== 'getDomainInfo') { $observe->during = $closeOnOwnership; return; }
    $armed = false;
    $observe->missingExpiry = true;
    $until = OperationAttempts::sealed((int) $late->id, $step)->readUntil;
    expect($until !== null && $until > $clock->now(), 'The ownership exchange starts before the read expires');
    $clock->instant = $until;
    $settings->run($review($late), [...$answer($late), 'charge'=>'7.00', 'registrar_refund'=>'1.05'], $clock->now());
    $staffCredit($late);
    $closed = $late->fresh();
    expect(TransferRejections::proved($closed, $closed->domain) && MoneyFacts::returnOf($closed) !== null,
        'Staff settle the rejection and return the payment before the check takes its finishing lock');
    $closedSnapshot = $snapshot($closed);
};
$finished = $reconcile->run($late->id);
expect(!$armed, 'Staff answered before the late ownership reply returned');
same('owned', OperationAttempts::attempt($sealed->token)->purchaseEvidence->ownership,
    'Late ownership without expiry is retained on the original attempt after staff answered');
unset($observe->missingExpiry);
same($closedSnapshot, $snapshot($finished), 'The late check leaves the rejection, schedule and refund unchanged');
same(null, OperationAttempts::sealed((int) $late->id, $step)->readToken, 'The late check releases its read');

// A second settled total for the same registrar order changes the accounting before Staff Credit.
$changed = $rejected('support-late-refund', true);
$clock->instant = new DateTimeImmutable('@'.TransferPolling::schedule($changed, $clock->now()->getTimestamp())['next_read_at']);
$observe->fault = 'owner';
$changed = $creditedRead->run($changed->id);
same('2.00', OperationAttempts::sealed($changed->id, $step)->purchaseEvidence->order['credited_usd'], 'The first read recorded a partial credit on order 9001');
$clock->instant = new DateTimeImmutable('@'.TransferPolling::schedule($changed, $clock->now()->getTimestamp())['next_read_at']);
$creditedWire->credit = '4.00';
$creditTicket = $originalAnswer = null;
$observe->during = $finishAfterAnswer = static function () use (
    &$finishAfterAnswer, &$creditTicket, &$originalAnswer, $changed, $observe, $clock, $settings, $review, $answer, $staff, $step
): void {
    if (end($observe->calls) !== 'orderDetails') { $observe->during = $finishAfterAnswer; return; }
    $clock->instant = OperationAttempts::sealed($changed->id, $step)->readUntil;
    $originalAnswer = [...$answer($changed), 'charge' => '7.00', 'registrar_refund' => '2.00'];
    $settings->run($review($changed), $originalAnswer, $clock->now());
    $op = $changed->fresh();
    $creditTicket = StaffOperationReview::ticket($staff->id, $op->domain_id, $op->id, 'credit', StaffOperationReview::stamp($op, $op->domain), $clock);
};
$beforeCredit = $credit();
$changed = $creditedRead->run($changed->id);
commerceReject(fn () => (new StaffOperations($clock))->run($staff, $changed->domain_id, $changed->id, 'credit', $creditTicket, 'Return the confirmed failed transfer'));
commerceReject(fn () => $staffCredit($changed));
same([$beforeCredit, null], [$credit(), MoneyFacts::returnOf($changed->fresh())], 'New registrar accounting prevents both old and fresh credit reviews of the stale answer');
$corrected = [...$answer($changed), 'charge' => '7.00', 'registrar_refund' => '4.00',
    'evidence' => 'Registrar confirmed order 9001 against the exact attempt. USD 4.00 was finally settled against the USD 7.00 charge, including the earlier USD 2.00 credit. The transfer cannot complete.'];
$changedAttempt = OperationAttempts::sealed($changed->id, $step);
$oldAnswer = PurchaseFinalAnswer::latest($changedAttempt);
same([$oldAnswer->reviewedRevision + 1, $oldAnswer->revision + 1], [$oldAnswer->revision, $changedAttempt->purchaseEvidence->revision],
    'Fencing binds the answer to the resulting revision and the late refund advances it again');
commerceReject(fn () => $settings->run($review($changed), $originalAnswer, $clock->now()));
$writer = new OperationWriter($clock);
$reviewedAttempt = ReconciliationEvidence::attempt($changed, $changed->domain, $binding);
$read = DB::transaction(fn () => $writer->openRead($changedAttempt->token, $clock->now()->modify('+1 minute')));
expect($read instanceof ReadToken, 'A matching candidate can arrive on this sealed attempt');
$order = new OrderEvidence($binding, $reviewedAttempt->query, providerReference: '9001',
    processedAt: $reviewedAttempt->historyAcceptance->date('2026-10-18 05:00:01'));
same(Transition::Applied, $writer->mergePurchaseEvidence($read, $reviewedAttempt,
    PurchaseReadFact::order($order, '5.00', '8.00', false), $clock->now()),
    'Record an incompatible pair on the same order');
same(Transition::Applied, $writer->mergePurchaseEvidence($read, $reviewedAttempt,
    PurchaseReadFact::ambiguity(new OrderEvidence($binding, $reviewedAttempt->query, providerReference: '9002')), $clock->now()),
    'Keep the ambiguity even though only one order fits in the summary');
DB::transaction(fn () => $writer->closeRead($read));
$changedAttempt = OperationAttempts::attempt($changedAttempt->token);
expect($changedAttempt->purchaseEvidence->conflict, 'The second plausible order creates a conflict');
$corrected['attempt_hash'] = RegistrarAnswers::reviewIdentity($changed->fresh());
commerceReject(fn () => $settings->run($review($changed), $corrected, $clock->now()));
$corrected['all_orders_reviewed'] = true;
commerceReject(fn () => $settings->run($review($changed), [...$corrected, 'registrar_refund' => '5.00',
    'evidence' => 'Support confirmed order 9001 and a USD 5.00 refund against a USD 8.00 charge. The transfer cannot complete.'], $clock->now()));
commerceReject(fn () => $settings->run($review($changed), [...$corrected, 'registrar_refund' => '3.00'], $clock->now()));
foreach (['   ', "\u{00a0}\u{00a0}"] as $blankExplanation) {
    commerceReject(fn () => $settings->run($review($changed), [...$corrected, 'evidence' => $blankExplanation], $clock->now()));
}
$corrected['evidence'] .= ' Support reconciled order 9002 to a different request and confirmed no other order matches this attempt.';
Illuminate\Support\Facades\Auth::setUser($staff->fresh());
$changed = $changed->fresh();
$checkHandoff($changed, ['all_orders_reviewed', 'case_reference', 'charge', 'evidence', 'order_reference', 'registrar_refund', 'transfer_status']);
expect(str_contains(explode("\n\n", SupportDetails::text($changed))[0], $changedAttempt->purchaseEvidence->order['reference']),
    'Support must cite the billing order when resolving conflicting refunds');
$correctionStamp = Review::stamp($changed->server_id, null);
$correctionAction = \Paymenter\Extensions\Servers\Domains\Admin\Actions\EnomAnswerAction::make($changed, $correctionStamp);
expect($correctionAction->isVisible(), 'The existing support action is offered for stale final accounting');
$correctionAction->data([...array_diff_key($corrected, ['confirmed' => true]),
    'review_key' => Review::ticket($staff->id, $changed->server_id, null, 'enom_answer', $correctionStamp)])->call();
$newAnswer = PurchaseFinalAnswer::latest(OperationAttempts::sealed($changed->id, $step));
same([$oldAnswer->id, $changedAttempt->purchaseEvidence->revision], [$newAnswer->replaces, $newAnswer->revision],
    'The replacement links the old audit and binds current evidence');
same(true, $newAnswer->answer['all_orders_reviewed'], 'The audit retains the complete purchase scope');
$equalRevision = [...$corrected, 'attempt_hash' => RegistrarAnswers::reviewIdentity($changed->fresh())];
commerceReject(fn () => $settings->run($review($changed->fresh()), $equalRevision, $clock->now()));
same($newAnswer->id, PurchaseFinalAnswer::latest(OperationAttempts::sealed($changed->id, $step))->id,
    'At most one final answer is retained per evidence revision');
$read = DB::transaction(fn () => $writer->openRead($changedAttempt->token, $clock->now()->modify('+1 minute')));
expect($read instanceof ReadToken, 'The sealed attempt can receive historical observations');
foreach (['2.00', '4.00'] as $reported) {
    same(Transition::Applied, $writer->mergePurchaseEvidence($read, $reviewedAttempt,
        PurchaseReadFact::order($order, $reported, '7.00', false), $clock->now()), 'Replay a previously recorded total');
}
DB::transaction(fn () => $writer->closeRead($read));
$summary = OperationAttempts::attempt($changedAttempt->token)->purchaseEvidence;
same([['2.00', '4.00'], $newAnswer->revision], [$summary->creditTotals(), $summary->revision],
    'Known totals remain in evidence without invalidating the reconciled case');
$staffCredit($changed);
$changed->refresh();
same(['3.00', PricingRule::minor($changed->amount)], [$changed->cost['actual']['amount'], MoneyFacts::returnOf($changed)['minor']],
    'A fresh audited correction retains the absorbed fee and allows the one full customer return');
same(null, $refunds->creditRejected($changed->id), 'Recovery never returns the corrected payment twice');
same(PricingRule::minor($beforeCredit) + PricingRule::minor($changed->amount), PricingRule::minor($credit()),
    'The corrected case increases the native balance by the original payment once');

require __DIR__.'/Support/money-receipt.php';
class InterruptedTransferReceiptGateway extends MoneyReceiptGateway
{
    public static bool $interrupt = false;
    public static int $attempts = 0;

    public function allocateReceiptReturn(App\Models\Invoice $invoice, string $receipt, string $key, int $minor): array
    {
        ++self::$attempts;
        if (self::$interrupt) {
            self::$interrupt = false;
            throw new RuntimeException('Synthetic interruption before acceptance');
        }
        return parent::allocateReceiptReturn($invoice, $receipt, $key, $minor);
    }
}
class_alias(InterruptedTransferReceiptGateway::class, 'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
$gateway = App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Interrupted receipt fixture','type'=>'gateway','enabled'=>true]);
$writer = new OperationWriter($clock);
foreach ([false, true] as $gatewayAccepted) {
    $label = $gatewayAccepted ? 'accepted' : 'unaccepted';
    $interrupted = $rejected('support-'.$label.'-receipt');
    App\Models\InvoiceTransaction::where('invoice_id', $interrupted->invoice_id)->update([
        'gateway_id'=>$gateway->id, 'transaction_id'=>'synthetic-'.$label.'-transfer-receipt',
        ...($gatewayAccepted ? ['amount' => PricingRule::decimal(PricingRule::minor($interrupted->amount) - 100)] : []),
    ]);
    if ($gatewayAccepted) {
        App\Models\InvoiceTransaction::create(['invoice_id' => $interrupted->invoice_id, 'gateway_id' => $gateway->id,
            'transaction_id' => 'synthetic-second-transfer-receipt', 'amount' => '1.00', 'fee' => '0.00', 'status' => 'succeeded']);
    }
    $originalAttempt = ReconciliationEvidence::attempt($interrupted, $interrupted->domain, $binding);
    $sealed = OperationAttempts::sealed((int) $interrupted->id, $step);
    $until = $clock->now()->modify('+1 minute');
    $read = DB::transaction(fn () => $writer->openRead($sealed->token, $until));
    expect($read instanceof ReadToken, 'A registrar exchange starts before staff review');
    $clock->instant = $until;
    $settings->run($review($interrupted), $answer($interrupted), $clock->now());
    // An accepted close loses its reply after commit; an unaccepted close is interrupted inside its transaction.
    MoneyReceiptGateway::$lost = $gatewayAccepted;
    MoneyReceiptGateway::$outcome = $gatewayAccepted ? 'pending' : 'refunded';
    InterruptedTransferReceiptGateway::$interrupt = !$gatewayAccepted;
    try {
        $staffCredit($interrupted);
        throw new LogicException('Expected the gateway interruption after the '.$label.' return');
    } catch (RuntimeException $error) {
        same($gatewayAccepted ? 'Synthetic reply lost after acceptance' : 'Synthetic interruption before acceptance',
            $error->getMessage(), 'The fixture interrupted the intended gateway phase');
    }
    $index = $gatewayAccepted ? 1 : 0;
    $allocation = MoneyFacts::returnOf($interrupted->fresh())['allocations'][$index] ?? null;
    $state = static fn () => MoneyFacts::returnOf($interrupted->fresh()) !== null ? \Paymenter\Extensions\Servers\Domains\Money\Returns\ReturnOutcome::of($interrupted->fresh())->active()[$index][1]['state'] : null;
    same($gatewayAccepted ? 'pending' : null, $state(), 'An accepted close keeps its owner return; an interrupted close keeps nothing');
    $revision = OperationAttempts::attempt($sealed->token)->purchaseEvidence->revision;
    same(Transition::Applied, $writer->mergePurchaseEvidence($read, $originalAttempt,
        PurchaseReadFact::transfer(TransferStatus::Pending, $originalAttempt->transferReference), $clock->now()), 'Retain the late scoped registrar reply');
    same($revision + 1, OperationAttempts::attempt($sealed->token)->purchaseEvidence->revision, 'The late reply changes the reviewed evidence');
    $attempts = InterruptedTransferReceiptGateway::$attempts;
    if ($gatewayAccepted) {
        MoneyReceiptGateway::complete(App\Models\Invoice::findOrFail($interrupted->invoice_id), $allocation['key']);
    }
    $refunds->retryPending($interrupted->id - 1, 1);
    same($attempts, InterruptedTransferReceiptGateway::$attempts, 'Stale purchase authority cannot make a fresh gateway call');
    same($allocation, MoneyFacts::returnOf($interrupted->fresh())['allocations'][$index] ?? null, 'Recovery retains the original receipt allocation');
    same($gatewayAccepted ? 'refunded' : null, $state(), 'Recovery reads the finished sibling from the owner; an interrupted close stays unplanned');
    $repair = DB::table('domains_obligation_alerts')->where('operation_id', $interrupted->id)->where('code', 'refund_repair')->whereNull('resolved_at');
    same(!$gatewayAccepted, $repair->exists(), 'An unplanned return needs staff review; AE owns the accepted pending one');
    if (!$gatewayAccepted) {
        $correction = $answer($interrupted->fresh());
        $correction['case_reference'] = 'synthetic-final-transfer-review';
        $correction['evidence'] = 'Registrar reconciled the late pending status for this attempt and all related orders. The transfer is finally rejected. The charge and refund are settled.';
        $settings->run($review($interrupted), $correction, $clock->now());
        $refunds->retryPending($interrupted->id - 1, 1);
        same($attempts, InterruptedTransferReceiptGateway::$attempts, 'A corrected answer alone cannot approve the outstanding payment return');
        $staffCredit($interrupted);
        $allocation = MoneyFacts::returnOf($interrupted->fresh())['allocations'][0];
        same(['synthetic-unaccepted-transfer-receipt', PricingRule::minor($interrupted->amount)], [$allocation['receipt'], $allocation['amount_minor']], 'Staff reauthorizes the same receipt and amount');
        same('refunded', $state(), 'The reviewed correction returns the original payment');
        same($attempts + 1, InterruptedTransferReceiptGateway::$attempts, 'The corrected close calls the gateway once');
        expect(!$repair->exists(), 'The exact return resolves the repair');
    }
}
// A NameSilo completion without a transfer ID can arrive after staff fence the read.
$late = $rejected('support-late-completion', true);
App\Models\InvoiceTransaction::where('invoice_id', $late->invoice_id)->update([
    'gateway_id' => $gateway->id, 'transaction_id' => 'synthetic-late-namesilo-receipt',
]);
same('rejected', $late->policy['reconciliation']['transfer_status'], 'The earlier check records the rejection');
$clock->instant = new DateTimeImmutable('@'.(TransferPolling::cutoff($late) - 2));
$observe->status = 'Transfer Completed';
$observe->fault = 'owner';
$observe->calls = [];
$answered = null;
$observe->during = static function () use (&$answered, $late, $step, $clock, $settings, $review, $answer): void {
    $until = OperationAttempts::sealed($late->id, $step)->readUntil;
    same($clock->now()->getTimestamp() + 2, $until?->getTimestamp(), 'The status exchange starts just before the read expires');
    $clock->instant = $until;
    $settings->run($review($late), [...$answer($late), 'charge' => '7.00', 'registrar_refund' => '1.05'], $clock->now());
    $closed = $late->fresh();
    $facts = OperationAttempts::sealed($closed->id, $step);
    $final = PurchaseFinalAnswer::latest($facts);
    expect(TransferRejections::proved($closed, $closed->domain), 'The final case authorizes Staff Credit before the status returns');
    same([$final->reviewedRevision + 1, $final->revision, null],
        [$final->revision, $facts->purchaseEvidence->revision, $facts->readToken], 'The answer fences the expired read');
    $answered = [$closed, $facts->purchaseEvidence, $final];
};
$cashBefore = [$credit(), MoneyReceiptGateway::$sends, InterruptedTransferReceiptGateway::$attempts];
MoneyReceiptGateway::$lost = false;
$finished = $reconcile->run($late->id);
expect($answered !== null, 'Staff answered before the late completion returned');
same(['checkTransferStatus'], $observe->calls, 'The expired read cannot make subsequent history or ownership exchanges');
[$closed, $before, $final] = $answered;
same([$closed->state, $closed->policy, MoneyFacts::evidence($closed)], [$finished->state, $finished->policy, MoneyFacts::evidence($finished)],
    'The fenced reader leaves the recorded rejection and funding intact');
$refused = false;
try { $staffCredit($finished); }
catch (DomainException) { $refused = true; }
$handoffs = InterruptedTransferReceiptGateway::$attempts - $cashBefore[2];
same(0, $handoffs, 'Unexpected gateway handoffs after late NameSilo completion: '.$handoffs);
same([$cashBefore, true, null], [[$credit(), MoneyReceiptGateway::$sends, InterruptedTransferReceiptGateway::$attempts], $refused,
    MoneyFacts::returnOf($finished->fresh())], 'Staff Credit refuses the stale answer without moving funds');
$after = OperationAttempts::sealed($finished->id, $step)->purchaseEvidence;
same([true, $before->revision + 1, $before->order, 'none'],
    [$after->transferSeenCompleted, $after->revision, $after->order, $after->ownership],
    'Only the scoped completion advances the evidence revision');
$corrected = [...$answer($finished->fresh()), 'charge' => '7.00', 'registrar_refund' => '1.05'];
commerceReject(fn () => $settings->run($review($finished), [...$corrected, 'case_reference' => ''], $clock->now()));
$corrected['evidence'] = 'Registrar reviewed the completed status in this case and confirmed it came from an older transfer. This attempt was rejected and the recorded refund has settled.';
$settings->run($review($finished), $corrected, $clock->now());
$replacement = PurchaseFinalAnswer::latest(OperationAttempts::sealed($finished->id, $step));
same([$final->id, $after->revision], [$replacement->replaces, $replacement->revision], 'A case explaining the status can replace the stale answer');
expect(TransferRejections::proved($finished->fresh(), $finished->domain), 'The replacement restores reviewed rejection authority');
same($cashBefore, [$credit(), MoneyReceiptGateway::$sends, InterruptedTransferReceiptGateway::$attempts], 'Recording the replacement does not move funds');

$role->update(['permissions'=>[...$permissions,'admin.domains.fund']]);
\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::set($user->id,$staff,true,'Complimentary closure',$clock);
$comp = $rejected('complimentary-deferred',true);
same('complimentary',$comp->funding_basis,'Zero receipt transfer fixture');
$busy = 2;
App\Models\Service::updating(static function($service) use ($comp,&$busy): void {
    if($service->id===$comp->service_id && $service->status==='cancelled' && $busy>0){$busy--;throw new \Illuminate\Database\DeadlockException('Synthetic contention');}
});
$before = $credit();
$settings->run($review($comp), [...$answer($comp),'charge'=>'7.00','registrar_refund'=>'1.05'], $clock->now());
same(['rejected',0],[$comp->fresh()->state,$busy],'The answer commits before deferred closure');
expect($comp->domain->service->fresh()->status!=='cancelled','Contention rolls back the native closure');
$refunds->retryPending($comp->id-1,1);
same(['cancelled',$before],[$comp->domain->service->fresh()->status,$credit()],'Next refund scan closes the complimentary transfer without moving customer money');

echo "Registrar transfer support closure preserves sent attempts and returns one customer payment.\n";$nativeSuccessful=true;
