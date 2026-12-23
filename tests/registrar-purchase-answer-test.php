<?php
// Synthetic exact-order support recovery; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-registration-fixture.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require_once __DIR__.'/Support/fixture-cases.php';
require_once __DIR__.'/Support/native-financial-snapshot.php';
require __DIR__.'/Support/WireLimit.php';
use App\Models\Credit;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\{Auth, Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Admin\Support\SupportDetails;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\EnomAnswerAction;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundProof, Refunds};
use Paymenter\Extensions\Servers\Domains\Operations\ExecutionRecord;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, HistoryAcceptances};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{Client,Driver};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\{DeadlineTransport,TransportResponse};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, OperationWriter, PurchaseFinalAnswer, ReadToken, StepKey, Transition};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestFacts, StaffOperationReview};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{
    OperationReconciliation, ReconciliationEvidence, RegistrarAnswers, RegistrarCheck,
};
app()->instance(Clock::class,$clock);app()->instance(AccountBindings::class,$bindings);
$staff=commerceUser();$role=App\Models\Role::create(['name'=>'Purchase answers','permissions'=>['admin.domains.view','admin.domains.manage-policy','admin.domains.settings.enom_answer','admin.domains.operations.credit','admin.domains.manage','admin.invoices.update']]);$staff->update(['role_id'=>$role->id]);
$settings=new StaffSettingsWrites($bindings);
$staffCredit = static function ($op) use ($staff, $clock): void {
    $op->refresh(); $domain = $op->domain;
    $ticket = StaffOperationReview::ticket($staff->id, $domain->id, $op->id, 'credit', StaffOperationReview::stamp($op, $domain), $clock);
    (new StaffOperations($clock))->run($staff, $domain->id, $op->id, 'credit', $ticket, 'Return the confirmed failed purchase');
};
$review=static fn($op)=>new Review($staff->id,$op->server_id,null,'enom_answer',Review::ticket($staff->id,$op->server_id,null,'enom_answer',Review::stamp($op->server_id,null)),'Record exact synthetic purchase answer');
$input=static fn($op,$outcome)=>['operation_id'=>$op->id,'attempt_hash'=>RegistrarAnswers::reviewIdentity($op),'outcome'=>$outcome,
    'order_reference'=>$outcome==='accepted'?'9001':'','processed_at'=>'2026-10-18T05:00:01-07:00',
    'case_reference'=>'synthetic-purchase-case','evidence'=>'Registrar confirmed the account, domain, sealed attempt, exact order number and processing time with UTC offset.','confirmed'=>true];
$checkResults = static function ($op, array $expected) use ($staff): void {
    $viewer = Auth::user();
    Auth::setUser($staff);
    $action = EnomAnswerAction::make($op, Review::stamp($op->server_id, null));
    $outcomes = $action->getSchema(Schema::make(new class extends Livewire\Component implements Filament\Schemas\Contracts\HasSchemas {
        use Filament\Schemas\Concerns\InteractsWithSchemas;
    }))->getFlatFields(withHidden: true)['outcome']->getOptions();
    if ($viewer !== null) { Auth::setUser($viewer); }
    $writer = RegistrarAnswers::results($op, PurchaseFinalAnswer::attempt($op), false);
    same([$expected, $expected, $expected], [array_keys($outcomes), array_keys(SupportDetails::questions($op)), array_keys($writer)],
        'The form, copied questions and writer agree on the possible results for the saved attempt');
};
$wireState=(object)['name'=>'','calls'=>[],'fault'=>'','orders'=>[],'during'=>null];
$wire=new class($wireState) implements DeadlineTransport {
    public function __construct(private $s){}
    public function send($e,$c,$r,#[SensitiveParameter] string $key):TransportResponse{throw new LogicException;}
    public function sendWithin($e,$c,$r,#[SensitiveParameter] string $key,int $ms):TransportResponse{
        same(0,Illuminate\Support\Facades\DB::transactionLevel(),'Readback stays outside financial locks');$s=$this->s;$s->calls[]=$r->command;
        if ($s->during !== null) { $hook = $s->during; $s->during = null; $hook(); }
        if ($s->fault === 'timeout' && $r->command === 'listOrders') { throw new RuntimeException('Synthetic transport timeout'); }
        if ($s->fault === 'http-timeout' && $r->command === 'listOrders') { return new TransportResponse(504, ''); }
        if ($s->fault === 'invalid-reply' && $r->command === 'listOrders') { return new TransportResponse(200, '<html>Upstream error</html>'); }
        $order = $r->parameters()['order_number'] ?? null;
        $reply=match($r->command){
            'orderDetails'=>$s->fault === 'detail-280' || ($order === '9002' && $s->fault === 'incomplete') ? ['code'=>280] : [
                'order_number'=>$s->fault==='id'?'9002':$order,'order_date'=>$s->fault==='time'?'2026-10-18 05:00:02':'2026-10-18 05:00:01','total'=>'99.00',
                'order_details'=>[['description'=>match ($s->fault) {
                    'name'=>'other.example.com', 'non-exact-name'=>strtoupper($s->name), default=>$s->name,
                }.' - registration','status'=>$s->fault==='status' || $order === '9002' ? 'Credited' : 'Processed','subtotal'=>'99.00']
                    + ($s->fault === 'missing-term' ? [] : ['years_qty'=>$s->fault === 'term' ? '2' : '1']),
                    ...($s->fault === 'partial-detail' ? [['description'=>'unrelated.example - registration', 'status'=>'Processed', 'subtotal'=>null]] : [])]],
            'listOrders'=>match ($s->fault) {
                'empty-object'=>['order'=>(object) []],
                'evidence-280'=>['code'=>280,'order'=>[['order_number'=>'9004']]],
                'list-280'=>['code'=>280],
                'missing-order'=>['order'=>[['total'=>'99.00']]],
                'partial-list'=>['order'=>[['order_number'=>'9001'], ['order_number'=>'invalid']]],
                default=>['order'=>array_map(static fn($id)=>['order_number'=>$id],$s->orders)],
            },
            'getDomainInfo'=>match(true) {
                in_array($s->fault, ['no-domain', 'missing-order', 'empty-object', 'evidence-280', 'list-280'], true) => ['code'=>200],
                (bool)$s->orders, in_array($s->fault, ['unowned', 'timeout', 'http-timeout', 'invalid-reply'], true) => ['code'=>280],
                default => ['created'=>'2026-10-18','expires'=>$s->fault==='expiry'?'2026-10-18':'2027-10-18','status'=>'Active','auto_renew'=>'No','private'=>'No','locked'=>'Yes'],
            },
            default=>throw new LogicException('Exact support order must not enumerate history'),
        }+['code'=>300,'detail'=>'synthetic'];
        return new TransportResponse(200,json_encode(['request'=>['operation'=>$r->command],'reply'=>$reply]));
    }
};
$readRegistry=new \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
$readRegistry->register('namesilo',['token'],$verifier,fn($b,$c)=>new Driver(new Client($b,$c['token'],$wire),['renew'],$clock),authenticator:new class implements \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator {public function authenticate(Environment $environment,array $credentials):void { /* Synthetic local authentication. */ }});
$reads=new AccountBindings($readRegistry);$reconcile=new OperationReconciliation($claims,$reads,$clock);
foreach(['accepted','not_processed','missing_ledger','expired_read','inherited_read','late_observation'] as $scenario){
    $outcome = $scenario === 'accepted' ? 'accepted' : 'not_processed';
    $clock->instant=new DateTimeImmutable('2026-10-18T12:00:00Z');$makeEngine($binding,$exchange);
    $registration->mode=$outcome==='accepted'?'300':'unknown';
    $op=$runRegistration($nsNew(placeholderComFixtureName('support-'.str_replace('_','-',$scenario).'-placeholder.com')));$attempt=$op->acquisitionAttempt()?->attempt();$calls=$registration->calls;
    $wireState->name=$op->domain->domain;$wireState->calls=[];$wireState->fault=$outcome==='not_processed'?'unowned':'';
    commerceReject(fn()=>$settings->run($review($op),$input($op,$outcome),$clock->now()));
    $clock->instant=$clock->now()->modify('+25 hours');
    // Support is the fallback when the order history cannot confirm the purchase.
    App\Models\Server::find($op->server_id)->settings()->where('key',HistoryAcceptances::KEY.'_register')->delete();
    expect(RegistrarAnswers::eligible($op,$clock->now()),'NameSilo no-ID purchase accepts a final account-bound support answer');
    // TEST NameSilo registrations can read the built-in order history, so staff record an answer only after one status check.
    $early=null;try{$settings->run($review($op),$input($op,$outcome),$clock->now());}catch(DomainException $e){$early=$e->getMessage();}
    same('Use Check status to read this attempt first, then record the registrar’s answer.',$early,'An answer waits for one status check');
    $reconcile->run($op->id);$op->refresh();
    same('listOrders',$wireState->calls[0]??null,'One status check read the order history');expect(!in_array('registerDomain',$wireState->calls,true),'A status check never sends');
    expect(RegistrarCheck::attempted($op),'The status check is saved for this attempt');
    same(null,($op->acquisitionAttempt()?->attempt() ?? [])['reconciliation']??null,'An empty order history settles nothing');
    if ($scenario === 'not_processed') {
        $checkResults($op, ['accepted', 'not_processed']);
        foreach (['register', 'renew'] as $action) {
            foreach (['namesilo', 'enom'] as $registrar) {
                $request = clone $op;
                $request->action = $action;
                if ($action === 'renew') { $request->base_expires_at = $clock->now(); }
                $request->registrar_key = $registrar;
                $question = explode("\n\n", SupportDetails::text($request))[0];
                $results = RegistrarAnswers::results($request, PurchaseFinalAnswer::attempt($request), false);
                foreach (['accepted', 'not_processed'] as $result) {
                    $required = $results[$result];
                    $component = new class extends Livewire\Component implements Filament\Schemas\Contracts\HasSchemas {
                        use Filament\Schemas\Concerns\InteractsWithSchemas;
                        public string $outcome;
                    };
                    $component->outcome = $result;
                    $fields = EnomAnswerAction::make($request, Review::stamp($op->server_id, null))->getSchema(Schema::make($component))->getFlatFields();
                    if ($action === 'register' && $result === 'not_processed') {
                        expect($fields['confirmed']->isRequired() && str_contains($fields['confirmed']->getLabel(), $required['confirmed']),
                            'A negative registration answer requires support to rule out later completion of this request');
                    }
                    $keys = array_keys(array_filter($fields, fn ($field) => $field->isRequired() && !$field instanceof Filament\Forms\Components\Hidden && $field->getName() !== 'outcome'));
                    sort($keys);
                    $expected = ['confirmed', 'evidence'];
                    if ($result === 'accepted') {
                        $expected[] = 'order_reference';
                        if ($registrar === 'namesilo') { $expected[] = 'processed_at'; }
                    }
                    same($expected, $keys, "$registrar $action $result form evidence");
                    $keys = array_keys($required);
                    sort($keys);
                    same($expected, $keys, "$registrar $action $result writer evidence");
                    foreach (array_filter($required) as $field => $fact) {
                        expect(str_contains($question, $fact), "Copied $registrar $action $result question covers $field");
                    }
                }
            }
        }
    }
    if ($scenario === 'missing_ledger') {
        // A saved check stays on a request whose attempt ledger is missing.
        restoreAcquisitionFixture($op->getRawOriginal());
        $op->refresh();
        $policy = $op->policy;
        $policy['status_check'] = [...$policy['status_check'], 'outcome'=>'awaiting_answer', 'registrar'=>'NameSilo',
            'answer_after'=>$clock->now()->getTimestamp(), 'attempt_identity'=>RegistrarAnswers::identity($op)];
        $op->update(['policy' => $policy]);
        // The saved result provides no answer authority without a recorded attempt.
        $clock->instant = $clock->now()->modify('+31 days');
        $wireState->calls = [];
        $viewer = Auth::user();
        Auth::setUser($staff);
        $notice = RequestFacts::notice($op->fresh());
        if ($viewer !== null) { Auth::setUser($viewer); }
        same([null, null, false, []], [$notice['action'] ?? null, $notice['primary'] ?? null,
            RegistrarAnswers::ready($op, $clock->now()), $wireState->calls], 'The first view offers no registrar next step and makes no call');
        $check = RegistrarCheck::status($op->fresh());
        same(['unavailable', RegistrarCheck::ADOPTION_REFUSED, null], [$check['outcome'] ?? null, $check['reason'] ?? null,
            $check['answer_after'] ?? null], 'The projected check shows a local refusal');
        same($policy, $op->fresh()->policy, 'Viewing a saved registrar result does not rewrite it');

        // The lost reply is now outside the TEST history window, where the worker would ask NameSilo for an answer.
        $op = $reconcile->run($op->id);
        Auth::setUser($staff);
        $notice = RequestFacts::notice($op);
        if ($viewer !== null) { Auth::setUser($viewer); }
        same([null, null, false, []], [$notice['action'] ?? null, $notice['primary'] ?? null,
            RegistrarAnswers::ready($op, $clock->now()), $wireState->calls], 'The refusal offers no support step and makes no registrar call');
        $snapshot = static fn () => [$op->fresh()->getRawOriginal(), $op->domain->fresh()->getRawOriginal(),
            Credit::where('user_id', $op->domain->user_id)->sum('amount'),
            OperationAttempts::sealed((int) $op->id, new StepKey('register', 1))];
        $before = $snapshot();
        $refused = false;
        try { $settings->run($review($op), $input($op, $outcome), $clock->now()); }
        catch (DomainException) { $refused = true; }
        expect($refused, 'A negative answer requires a sealed claim that can retain it');
        same($before, $snapshot(), 'An unadoptable sealed claim keeps its request, holding and payment unchanged');
        continue;
    }
    $wireState->calls=[];
    if($outcome==='accepted'){
        $bad=$input($op,'not_processed');commerceReject(fn()=>$settings->run($review($op),$bad,$clock->now()));
        foreach(['','2026-10-18 05:00:01','2026-10-19T05:00:01-07:00'] as $date){$bad=$input($op,$outcome);$bad['processed_at']=$date;commerceReject(fn()=>$settings->run($review($op),$bad,$clock->now()));}
    }
    if (in_array($scenario, ['expired_read', 'inherited_read'], true)) {
        $token = OperationAttempts::sealed((int) $op->id, new StepKey('register', 1))->token;
        $writer = new OperationWriter($clock);
        $underLock = static function (Closure $work) use ($op) {
            return DB::transaction(static function () use ($op, $work) {
                $op->newQuery()->whereKey($op->id)->lockForUpdate()->firstOrFail();
                return $work();
            });
        };
        $openRead = static fn () => $underLock(fn () => $writer->openRead($token, $clock->now()->modify('+30 seconds')));
        $read = $openRead();
        expect($read instanceof ReadToken, 'A worker opens a read before exiting');
        commerceReject(fn () => $settings->run($review($op), $input($op, $outcome), $clock->now()));
        same(null, OperationAttempts::evidence((int) $op->id, $token->attemptId, 'settlement'), 'An active read blocks the staff settlement');
        $clock->instant = $clock->now()->modify('+30 seconds');
        if ($scenario === 'inherited_read') {
            $successor = $openRead();
            expect($successor->inheritedUnresolved, 'The next worker inherits the orphaned read');
            expect($underLock(fn () => $writer->closeRead($successor)), 'The successor finishes without positive proof');
        }
    }
    if ($scenario === 'late_observation') {
        $token = OperationAttempts::sealed((int) $op->id, new StepKey('register', 1))->token;
        // Save the observation after the answer row is written, before the operation's rejection is saved.
        Operation::updating(static function (Operation $saving) use ($op, $token, $clock): void {
            if ($saving->id !== $op->id || !$saving->isDirty('state') || $saving->state !== 'rejected') { return; }
            same('not_processed', OperationAttempts::evidence($token->operationId, $token->attemptId, PurchaseFinalAnswer::KIND)['outcome'] ?? null,
                'The staff answer precedes the observation');
            same(Transition::Applied, OperationWriter::at($clock->now())->recordObservation($token, ['owned' => true, 'expiry' => '2027-10-18'], $clock->now()),
                'The sealed attempt retains the positive registrar observation');
        });
        $before = nativeFinancialSnapshot($op);
        $refused = false;
        $settings->run($review($op), $input($op, $outcome), $clock->now());
        try { $staffCredit($op); }
        catch (DomainException) { $refused = true; }
        $op->refresh();
        same('positive', OperationAttempts::evidence($token->operationId, $token->attemptId, 'observation')['outcome'] ?? null,
            'The positive observation is present when the return runs');
        expect($refused, 'Positive registrar evidence on the sealed registration blocks the payment return');
        same(null, MoneyFacts::returnOf($op), 'A refused return leaves no refund record');
        same($before, nativeFinancialSnapshot($op), 'A refused return preserves the holding and payment');
        continue;
    }
    $before = nativeFinancialSnapshot($op);
    $settings->run($review($op),$input($op,$outcome),$clock->now());$op->refresh();
    same($attempt,$op->acquisitionAttempt()?->attempt(),'Answer never changes the original sent attempt');
    $sealed = OperationAttempts::sealed((int) $op->id, new StepKey('register', 1));
    $kind = $outcome === 'accepted' ? 'answer' : PurchaseFinalAnswer::KIND;
    same($outcome, OperationAttempts::evidence((int) $op->id, $sealed->token->attemptId, $kind)['outcome'] ?? null,
        'Audited answer addresses the original registration attempt');
    if (in_array($scenario, ['expired_read', 'inherited_read'], true)) {
        same([null, true], [$sealed->readToken, $sealed->readUnresolved],
            'The staff settlement fences the orphaned reader and retains its uncertainty');
    }
    if($outcome==='accepted'){
        $a=ReconciliationEvidence::attempt($op,$op->domain,$binding);same(ExecutionRecord::StaffAnswer,$a->execution,'Exact order carries staff provenance');
        foreach(['detail-280','id','name','term','status','time','expiry'] as $fault){
            $wireState->fault=$fault;$r=$reconcile->run($op->id);expect(in_array($r->state,['pending','uncertain'],true),'A support answer never overrides mismatching readback: '.$fault);
            if ($fault === 'detail-280') {
                $detail = OperationAttempts::sealed((int) $op->id, new StepKey('register', 1));
                same([false, null], [$detail->readUnresolved, $detail->readToken], 'An opaque reply on an exact order can be retried without a persistent gap');
            }
            $p=$r->policy;$p['reconciliation']['polls']=0;$r->update(['policy'=>$p]);
        }
        $wireState->fault='';$r=$reconcile->run($op->id);same('succeeded',$r->state,'Exact supported order and owned full term resolve absent history');
        same(['9001','staff_answer','99.00'],[$r->provider_order_id,$r->acquisitionAttempt()?->reconciliation()['source'],$r->cost['actual']['amount']],'Read charge and supported order retained');
        expect(RenewalAuthority::completed($r,$r->domain,$binding),'Completion independently reconstructs exact support time and order');
        expect(!in_array('listOrders',$wireState->calls,true),'No unsupported historical search');
    }else{
        same([$before, null, null], [nativeFinancialSnapshot($op), MoneyFacts::returnOf($op), MoneyFacts::authorization($op)],
            'Saving a negative registration answer commits no return or authorization');
        if ($scenario === 'not_processed') {
            $permissions = $role->permissions; $viewer = Auth::user();
            $row = DB::table('domains_operation_attempts')->where('id',$sealed->token->attemptId); $saved = $row->value('purchase_evidence');
            try {
                $row->update(['purchase_evidence'=>$sealed->purchaseEvidence->encrypted(1)]);
                $op->refresh(); expect(RegistrarAnswers::correction($op),'New evidence revision requires a corrected answer');
                $role->update(['permissions'=>array_values(array_diff($permissions,['admin.invoices.update']))]); Auth::setUser($staff);
                $refusal = null; try { $settings->run($review($op),$input($op,'not_processed'),$clock->now()); } catch (DomainException $e) { $refusal = $e->getMessage(); }
                same('Refund permission required.', $refusal, 'Corrected answer still requires refund permission');
                expect(!EnomAnswerAction::make($op,Review::stamp($op->server_id,null))->isVisible(),'Correction with no permitted outcome is hidden');
            } finally { $row->update(['purchase_evidence'=>$saved]); $role->update(['permissions'=>$permissions]); $op->refresh(); Auth::setUser($viewer); }
            $account = Account::where('server_id', $op->server_id)->sole();
            $invoice = DB::table('invoices')->where('id', $op->invoice_id);
            $invoice->update(['status' => 'pending']);
            commerceReject(fn () => $staffCredit($op));
            $invoice->update(['status' => 'paid']);
            $alert = DB::table('domains_obligation_alerts')->where('operation_id', $op->id)->where('code', 'refund_repair');
            $open = static fn () => (clone $alert)->whereNull('resolved_at')->exists();
            expect($open(), 'Failed Staff Credit records a repair alert');
            $automatic = app(Refunds::class);
            $selected = fixtureCandidates('refund')[$account->server_id] ?? [];
            $watchRetry = true; $locked = false;
            DB::listen(static function ($query) use (&$watchRetry, &$locked, $op): void {
                if ($watchRetry && str_contains($query->sql, 'from "domains_domains"') && in_array($op->domain_id, $query->bindings, true)) {
                    $locked = true;
                }
            });
            $automatic->retryPending($op->id - 1, 1);
            $watchRetry = false;
            $openAfterRetry = $open();
            $automatic->creditRetired($account);
            same([false, false, true, true, null], [in_array($op->id, $selected, true), $locked, $openAfterRetry, $open(), MoneyFacts::returnOf($op->fresh())],
                'Both sweeps skip the answered purchase and closed-order sweep leaves its repair alert open');
        }
        $staffCredit($op);
        if (isset($open) && $scenario === 'not_processed') { expect(!$open(), 'Successful Staff Credit resolves the repair alert'); }
        same(PricingRule::minor($op->amount), MoneyFacts::returnOf($op->fresh())['minor'] ?? null, 'Staff Credit returns the original payment');
        same(null,app(Refunds::class)->creditRejected($op->id),'Recovery cannot return the payment twice');
    }
    $engine->execute($op->id);same($calls,$registration->calls,'Support never repeats registerDomain');
}
// A failed evidence write interrupts this read even if its successor finishes inside the history window.
$clock->instant = new DateTimeImmutable('2026-10-18T12:00:00Z'); $makeEngine($binding, $exchange);
$registration->mode = 'unknown';
$op = $runRegistration($nsNew(placeholderComFixtureName('interrupted-evidence-placeholder.com')));
$calls = $registration->calls;
$before = nativeFinancialSnapshot($op);
HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 0, 172800, 'namesilo_registration_v1'));
$clock->instant = $clock->now()->modify('+48 hours -300 seconds');
$wireState->name = $op->domain->domain; $wireState->calls = []; $wireState->orders = ['9001']; $wireState->fault = '';
$failedWrite = false;
DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use (&$failedWrite): void {
    if (!$failedWrite && ((str_starts_with($sql, 'insert into "domains_operation_evidence"') && in_array('acquisition_charge', $bindings, true))
        || str_starts_with($sql, 'update "domains_operation_attempts" set "purchase_evidence"'))) {
        $failedWrite = true;
        throw new RuntimeException('Synthetic purchase evidence storage failure');
    }
});
try { $reconcile->run($op->id); }
catch (RuntimeException $error) { same('Synthetic purchase evidence storage failure', $error->getMessage(), 'The intended write failed'); }
$interruptedCalls = $wireState->calls;
$step = new StepKey('register', 1);
$interrupted = OperationAttempts::sealed((int) $op->id, $step);
$clock->instant = $clock->now()->modify('+251 seconds');
$wireState->calls = []; $wireState->orders = []; $wireState->fault = 'unowned';
$reconcile->run($op->id);
$successor = OperationAttempts::sealed((int) $op->id, $step);
expect($failedWrite, 'The matching order reached the failing evidence write');
same(['listOrders', 'orderDetails'], $interruptedCalls, 'Failed evidence storage stops before ownership readback');
same('listOrders', $wireState->calls[0] ?? null, 'An empty successor reads inside the history window');
same([true, null], [$successor->readUnresolved, $successor->readToken], 'An empty successor preserves the interrupted read gap');
if (property_exists($successor, 'purchaseEvidence')) {
    expect(($interrupted->purchaseEvidence?->revision ?? 0) > 0, 'The interrupted read advances the evidence revision');
    same($interrupted->purchaseEvidence->revision, $successor->purchaseEvidence?->revision, 'An empty successor leaves the evidence revision unchanged');
}
same([$before, $calls], [nativeFinancialSnapshot($op), $registration->calls], 'Read interruption leaves the holding, payment and send count unchanged');

$inquiryFailures = [];
$nativeInquiries = ['incomplete', 'timeout', 'missing-order', 'list-limit'];
$recordedInquiries = ['http-timeout', 'invalid-reply', 'empty-object', 'missing-term',
    'evidence-280', 'non-exact-name', 'list-280', 'term'];
$restoreInquiry = null;
foreach ([...$nativeInquiries, ...$recordedInquiries] as $fault) {
    $recorded = in_array($fault, $recordedInquiries, true);
    if ($recorded && $restoreInquiry !== null) {
        $restoreInquiry();
        $op = Operation::findOrFail($recordedInquiryId);
    } else {
        $clock->instant = new DateTimeImmutable('2026-10-18T12:00:00Z');
        $makeEngine($binding, $exchange);
        $registration->mode = 'unknown';
        $fixture = $recorded ? 'recorded' : $fault;
        $op = $runRegistration($nsNew(placeholderComFixtureName('support-inquiry-'.$fixture.'-placeholder.com')));
        if ($recorded) {
            // Fork from a committed paid attempt with its original funding, seal and unknown reply.
            $recordedInquiryId = $op->id;
            $restoreInquiry = nativeRegistrarCheckpoint($clock, $registration, $wireState);
        }
    }
    $before = nativeFinancialSnapshot($op);
    $sends = $registration->calls;
    $gap = $fault !== 'term';
    $prior = OperationAttempts::sealed((int) $op->id, $step)->purchaseEvidence->revision;
    $clock->instant = $clock->now()->modify('+25 hours');
    $wireState->name = $op->domain->domain; $wireState->orders = []; $wireState->fault = 'no-domain';
    $wireState->calls = [];
    $op = $reconcile->run($op->id);
    $clean = OperationAttempts::sealed((int) $op->id, $step);
    same(['listOrders', 'getDomainInfo'], $wireState->calls, 'The initial check reads an explicit empty history and a domain refusal');
    same([false, null, $prior], [$clean->readUnresolved, $clean->readToken, $clean->purchaseEvidence->revision],
        'An attributable refusal and empty history leave the sealed attempt current');
    $funding = MoneyFacts::evidence($op);
    if ($gap) {
        $earlierReview = $review($op);
        $earlierAnswer = $input($op, 'not_processed');
    }
    $wireState->orders = match ($fault) {
        'incomplete'=>['9002'], 'missing-term', 'list-limit', 'non-exact-name', 'term'=>['9001'], default=>[],
    };
    $wireState->fault = $fault;
    $wireState->calls = [];
    if ($fault === 'list-limit') {
        app()->instance(Runtime::class, new stdClass);
        app()->instance(ReadLimiter::class, $limiter = new WireLimit(1));
    }
    try { $reconcile->run($op->id); }
    finally {
        if ($fault === 'list-limit') {
            app()->offsetUnset(Runtime::class);
            app()->offsetUnset(ReadLimiter::class);
            same([['listOrders'], 2, 1], [$wireState->calls, $limiter->calls, $limiter->released],
                'The read allowance admits the list and defers its listed order detail');
        }
    }
    $expectedCalls = match ($fault) {
        'list-limit' => ['listOrders'],
        'incomplete', 'missing-term', 'non-exact-name', 'term' => ['listOrders', 'orderDetails', 'getDomainInfo'],
        default => ['listOrders', 'getDomainInfo'],
    };
    same($expectedCalls, $wireState->calls, 'The fault is exercised through its expected reads: '.$fault);
    $first = OperationAttempts::sealed((int) $op->id, $step);
    $missed = match ($fault) { 'list-limit', 'term'=>null, 'incomplete', 'missing-term', 'non-exact-name'=>'order_detail', default=>'order_list' };
    $check = $op->fresh()->policy['status_check'];
    same($missed, $check['unread']['read'] ?? null, 'The check names the order read it could not finish: '.$fault);
    if ($missed !== null) {
        $title = static fn (array $check): string => RegistrarCheck::words($check)['title'];
        expect($title($check) !== $title(array_diff_key($check, ['unread'=>1])), 'Staff read which reply was missed: '.$fault);
        same($title([...$check, 'outcome'=>'checked']), $title([...$check, 'outcome'=>'unavailable']), 'Also when nothing else was read: '.$fault);
    }
    $clock->instant = $clock->now()->modify('+251 seconds');
    $wireState->orders = []; $wireState->fault = 'no-domain'; $wireState->calls = [];
    $op = $reconcile->run($op->id);
    same(['listOrders', 'getDomainInfo'], $wireState->calls, 'The successor reads an explicit empty history and the same refusal');
    same(false, isset($op->policy['status_check']['unread']), 'A full read names nothing: '.$fault);
    $after = OperationAttempts::sealed((int) $op->id, $step);
    same([null, null, null, null], [
        $clean->purchaseEvidence->order, $first->purchaseEvidence->order, $after->purchaseEvidence->order,
        OperationAttempts::evidence((int) $op->id, $after->token->attemptId, 'acquisition_charge'),
    ], 'The fault and successor do not retain charge evidence: '.$fault);
    $revision = $prior + (int) $gap;
    if ([$first->readUnresolved, $first->readToken, $first->purchaseEvidence->revision,
        $after->readUnresolved, $after->readToken, $after->purchaseEvidence->revision, $after->purchaseEvidence->conflict]
        !== [$gap, null, $revision, $gap, null, $revision, false]) {
        $inquiryFailures[] = "History exchange $fault did not preserve the expected gap and revision";
    }
    same([$before, $funding, $sends], [nativeFinancialSnapshot($op), MoneyFacts::evidence($op), $registration->calls],
        'Status checks preserve the holding, payment, funding and purchase send count');
    if ($gap) {
        $refusals = [fn () => $settings->run($earlierReview, $earlierAnswer, $clock->now())];
        if ($fault === 'missing-order') {
            $current = [...$input($op, 'not_processed'), 'evidence'=>'Registrar checked the incomplete order history and confirmed no purchase.'];
            $refusals[] = fn () => $settings->run($review($op), [...$current, 'case_reference'=>''], $clock->now());
            $refusals[] = fn () => $staffCredit($op);
        }
        foreach ($refusals as $refuse) {
            commerceReject($refuse);
            expect(!PurchaseFinalAnswer::hasHistory($after), 'The refusal leaves the attempt without a staff answer');
            same(null, RefundProof::purchaseReturn($op->fresh(), $op->domain), 'The refusal leaves no return authority');
            same([$before, $funding], [nativeFinancialSnapshot($op), MoneyFacts::evidence($op->fresh())], 'The refusal leaves money and funding unchanged');
        }
    }
    if ($fault === 'missing-order') {
        $settings->run($review($op), $current, $clock->now());
        $staffCredit($op);
        same(PricingRule::minor($op->amount), MoneyFacts::returnOf($op->fresh())['minor'] ?? null, 'An explained current answer allows the full return once');
        $settled = nativeFinancialSnapshot($op);
        commerceReject(fn () => $staffCredit($op));
        same($settled, nativeFinancialSnapshot($op), 'Repeating Staff Credit leaves the completed return intact');
    }
    if ($fault === 'incomplete') {
        try {
            $settings->run($review($op), $input($op, 'not_processed'), $clock->now());
            $staffCredit($op);
        } catch (DomainException) {
            $inquiryFailures[] = 'Unrelated history blocked the audited registrar answer or payment return';
        }
        if ((MoneyFacts::returnOf($op->fresh())['minor'] ?? null) !== PricingRule::minor($op->amount)) {
            $inquiryFailures[] = 'The audited answer did not allow a full payment return';
        }
    }
}
expect($inquiryFailures === [], implode(PHP_EOL, $inquiryFailures));

// Start each late-charge case at the same committed paid purchase and empty status check.
$clock->instant = new DateTimeImmutable('2026-10-18T12:00:00Z');
$makeEngine($binding, $exchange);
$registration->mode = 'unknown';
$sendOffset = count($registration->calls);
$op = $runRegistration($nsNew(placeholderComFixtureName('support-charge-placeholder.com')));
same(['contactAdd', 'contactList', 'registerDomain'], array_slice($registration->calls, $sendOffset),
    'The shared paid purchase sends once before the reply is lost');
$clock->instant = $clock->now()->modify('+25 hours');
HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 0, 172800, 'namesilo_registration_v1'));
$wireState->name = $op->domain->domain;
$wireState->orders = [];
$wireState->fault = 'unowned';
$wireState->calls = [];
$reconcile->run($op->id);
$op->refresh();
same(['listOrders', 'getDomainInfo'], $wireState->calls, 'The shared first check reads empty history and a domain refusal');
expect(RegistrarCheck::attempted($op), 'The empty first check is bound to the original attempt');
$policy = $op->policy;
$policy['reconciliation']['polls'] = OperationReconciliation::POLL_LIMIT - 1;
$op->update(['policy' => $policy]);
$chargeOperationId = $op->id;
$chargeSends = $registration->calls;
$chargeCases = [];
foreach (['credited', 'incomplete', 'overlap', 'status-change', 'read-limit', 'partial-list', 'partial-detail'] as $scenario) {
    $chargeCases['charge-'.$scenario] = static function () use (
        $checkResults, $scenario, $chargeOperationId, $wireState, $reconcile, $clock, $settings, $review, $input, $staffCredit, $registration, $chargeSends
    ): void {
        $op = Operation::findOrFail($chargeOperationId);
        $open = RegistrarAnswers::results($op, PurchaseFinalAnswer::attempt($op), false)['accepted']['confirmed'];
        $failures = [];
        $complete = in_array($scenario, ['overlap', 'status-change'], true);
        $partial = in_array($scenario, ['partial-list','partial-detail'], true);
        $wireState->orders = $complete || $partial || $scenario === 'read-limit' ? ['9001'] : ['9001','9002'];
        $wireState->fault = $scenario;
        if ($scenario === 'overlap') {
            $wireState->during = static function () use ($op, $reconcile, &$failures): void {
                $policy = $op->fresh()->policy;
                if ($reconcile->run($op->id)->policy !== $policy) { $failures[] = 'Busy check changed the active reader’s policy'; }
            };
        }
        if ($scenario === 'status-change') {
            $wireState->during = static fn () => $op->fresh()->update(['safe_code'=>'staff_review']);
        }
        if ($scenario === 'read-limit') {
            app()->instance(Runtime::class, new stdClass);
            app()->instance(ReadLimiter::class, $limiter = new WireLimit(2));
        }
        try { $result = $reconcile->run($op->id); }
        finally {
            if ($scenario === 'read-limit') {
                app()->offsetUnset(Runtime::class);
                app()->offsetUnset(ReadLimiter::class);
                same(2, $limiter->released, 'Order history returned before the ownership read reached its limit');
                same(3, $limiter->calls, 'The ownership read was refused at admission');
            }
        }
        if ($partial) {
            $wireState->orders = []; $wireState->fault = 'no-domain';
            $clock->instant = $clock->now()->modify('+251 seconds');
            $result = $reconcile->run($op->id);
        }
        $sealed = OperationAttempts::sealed((int) $op->id, new StepKey('register', 1));
        $evidence = $sealed->purchaseEvidence;
        if ([$evidence?->order['reference'] ?? null, $evidence?->order['charged_usd'] ?? null] !== ['9001', '99.00']
            || ($scenario === 'incomplete' && $evidence->conflict)) {
            $failures[] = 'Matching charge lost: '.$scenario;
        }
        if ($partial && !$sealed->readUnresolved) { $failures[] = 'Malformed sibling did not leave a gap: '.$scenario; }
        if (OperationAttempts::evidence((int) $op->id, $sealed->token->attemptId, 'settlement') !== null) {
            $failures[] = 'Charge alone settled the registration: '.$scenario;
        }
        $checkResults($result, ['accepted']);
        $required = RegistrarAnswers::results($result, $sealed, false)['accepted'];
        $question = SupportDetails::questions($result)['accepted'];
        expect(!str_contains($question, $open), 'A charge rules out the open question about whether the registrar processed the request');
        foreach (['order_reference', 'processed_at'] as $key) {
            expect(str_contains($question, $required[$key]), 'A processed answer requires '.$key);
        }
        $deny = fn () => $settings->run($review($result), $input($result, 'not_processed'), $clock->now());
        if ($partial) {
            $before = nativeFinancialSnapshot($result);
            $funding = MoneyFacts::evidence($result);
            commerceReject($deny);
            commerceReject(fn () => $staffCredit($result));
            expect(!PurchaseFinalAnswer::hasHistory($sealed), 'A matching charge rules out a fresh case-backed negative answer');
            same(null, RefundProof::purchaseReturn($result->fresh(), $result->domain), 'A malformed sibling cannot create return authority');
            same([$before, $funding], [nativeFinancialSnapshot($result), MoneyFacts::evidence($result->fresh())], 'Both refusals preserve money and funding');
        } else { commerceReject($deny); }
        $after = $result->fresh();
        if ($after->state !== $result->state || MoneyFacts::returnOf($after) !== null) { $failures[] = 'Matching charge allowed a refund: '.$scenario; }
        same($chargeSends, $registration->calls, 'A late charge never repeats the purchase');
        expect($failures === [], implode(PHP_EOL, $failures));
    };
}
$chargeRows = nativeCaseRows();
nativeFixtureCases($chargeCases, compact('clock', 'registration', 'wireState'));
same($chargeRows, nativeCaseRows(), 'Late-charge cases restore the paid attempt, holding and all native money rows');
// An approved complimentary registration retains its decision when native closure defers.
$role->update(['permissions'=>[...$role->permissions,'admin.domains.fund']]);
\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::set($user->id,$staff,true,'Complimentary closure',$clock);
$clock->instant=new DateTimeImmutable('2026-10-18T12:00:00Z');$makeEngine($binding,$exchange);$registration->mode='unknown';
$name=placeholderComFixtureName('support-comp-approved-placeholder.com');$cart=commerceCart($user);commerceAdd($cart,$nsProduct,$name);commerceCheckout($user,$cart);
$comp=$runRegistration(\Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain',$name)->sole()->operations()->sole());
same('complimentary',$comp->funding_basis,'Approved registration has zero receipt');
$clock->instant=$clock->now()->modify('+25 hours');$wireState->name=$name;$wireState->fault='unowned';$wireState->orders=[];
App\Models\Server::find($comp->server_id)->settings()->where('key',HistoryAcceptances::KEY.'_register')->delete();
$reconcile->run($comp->id);$comp->refresh();$busy=2;
App\Models\Service::updating(static function($service)use($comp,&$busy):void{if($service->id===$comp->service_id&&$service->status==='cancelled'&&$busy>0){$busy--;throw new \Illuminate\Database\DeadlockException('Synthetic contention');}});
$settings->run($review($comp),$input($comp,'not_processed'),$clock->now());
same(['refund_approved',0],[$comp->fresh()->safe_code,$busy],'Final answer survives deferred native closure');
app(Refunds::class)->retryPending($comp->id-1,1);
same('cancelled',$comp->domain->service->fresh()->status,'Refund scan closes the approved complimentary registration');
echo "NameSilo support answers retain account, attempt, exact order/time and original financial evidence.\n";$nativeSuccessful=true;
