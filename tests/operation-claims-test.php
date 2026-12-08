<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureReadyRegistration = true;
require __DIR__.'/Support/operation-claims.php';
require_once __DIR__.'/Support/fixture-cases.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
use App\Models\{AdjustmentNote, Credit, Invoice};
use Illuminate\Support\Facades\{Auth, Cache, Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Data\{Disposition, DriverResult, Evidence, Money, RegistrationRefusal, RejectionBasis, ResultReason, SendState};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAdmission, AcquisitionResult, AcquisitionRetryProof, OperationAttempts, OperationSchema, StepKey};
use Paymenter\Extensions\Servers\Domains\Services\{FundsWaits, HoldingLocks, PricingRule, RefundProof, Refunds, RuntimeCandidates, StaffOperationReview, StaffOperations, WriteAcceptance, WriteHeld};
// Claim, seal, funds cutoff and send outcome cases share the one prepared claim fixture and clock. Each makes
// its own paid native checkout; the reset restores rows, payments, attempts, listeners, cache and fakes after it.
$cases['claims'] = static function () use ($new, $engine, $writer, $assertNoSend, $clock): void {
    $assertNoSend($new('unpaid.example.com', false)); $assertNoSend($new('setup.example.com', true, false));
    $op = $new('ordinary.example.com'); $result = $engine->execute($op->id);
    same('uncertain', $result->state, 'Unknown response holds obligation'); same('ordinary.example.com', $result->domain->reservation_name, 'Unknown holds name');
    same('99.00', $writer->last->authorizedCost->amount, 'Known cost above paid retail is allowed: no dispatch margin floor');
    same('possibly_sent', $result->acquisitionAttempt()?->reply()['evidence']['execution']['send_state'], 'Normalized execution retained');
    $assertNoSend($result, 'uncertain'); commerceReject(fn () => $engine->consume($writer->last, $writer->context, new WriteAcceptance($writer->last->binding,catalogue: $GLOBALS['caps']??null)));
    $forged = clone $writer->last; commerceReject(fn () => $engine->consume($forged, $writer->context, new WriteAcceptance($forged->binding,catalogue: $GLOBALS['caps']??null)));
    foreach (['execution', 'dispatch_attempted_at', 'claim_key', 'seal'] as $key) {
        $attempt = $result->acquisitionAttempt()?->attempt(); unset($attempt[$key]); commerceReject(fn () => $result->fresh()->update(['attempt' => $attempt]));
    }
};
$cases['money-readmission'] = static function () use ($new,$engine,$claims,$writer,$preflight,$clock,$user): void {
    $actual=[];
    $staff=commerceUser(); $staff->update(['role_id'=>App\Models\Role::create(['name'=>'Release invoice hold','permissions'=>['admin.domains.view','admin.domains.manage','admin.domains.operations.release','admin.domains.operations.credit','admin.invoices.update']])->id]); Auth::setUser($staff);
    $offered=fn($op)=>Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease::offered($op->fresh(),$clock->now());
    $wake=static function($op)use($claims,$engine,$clock):void {
        if(AcquisitionRetryProof::ordersOffHold($op->fresh())){$claims->readmitOrdersOff($op->id);}
        if(RuntimeCandidates::handler($op->fresh(),$clock->now(),true,true)==='acquisition'){$engine->execute($op->id);}
    };
    foreach(['virgin','seal','added-payment'] as $phase){
        $op=$new('money-'.$phase.'.example.com');$bill=Invoice::findOrFail($op->invoice_id);$before=$writer->calls;$note=null;
        $debit=static function()use($bill,&$note):void {$note=$bill->adjustmentNotes()->create(['type'=>'debit','amount'=>'1.00','status'=>'active','description'=>'Additional charge']);};
        if($phase==='seal'){$preflight->during=$debit;}
        elseif($phase==='added-payment'){
            [$worker]=$claims->claim($op->id);$claims->finish($worker,holdReason:'write_disabled');
            $debit();App\Helpers\ExtensionHelper::addPayment($bill->fresh(),null,1);
        }else{$debit();}
        if($phase!=='added-payment'){$engine->execute($op->id);}
        $preflight->during=null;Auth::setUser($staff);$held=$op->fresh();$saved=$held->acquisitionAttempt()?->claimFunding();
        $record=[$held->safe_code,$writer->calls-$before];if($phase!=='added-payment'){$record[]=$offered($held);}
        if($phase!=='added-payment'){$note->update(['status'=>'voided']);}
        if($phase!=='added-payment'){$record[]=$offered($held);}$wake($held);$wake($held);
        $result=$op->fresh();$record[]=$writer->calls-$before;
        $record[]=$saved===null||$saved===$result->acquisitionAttempt()?->sealFunding();
        $actual[$phase]=$record;
    }
    $op=$new('expired-staff-money.example.com');[$worker]=$claims->claim($op->id);$claims->finish($worker,holdReason:'staff_review_required');
    $claims->locked($op->id,static function($held)use($clock){AcquisitionResult::admit($held,AcquisitionAdmission::StaffRelease,AcquisitionResult::revision($held),
        $held->acquisitionAttemptFacts()->token,$clock,static fn()=>$held->update(['state'=>'queued','safe_code'=>null]))->requireApplied();});
    $bill=Invoice::findOrFail($op->invoice_id);$note=$bill->adjustmentNotes()->create(['type'=>'debit','amount'=>'1.00','status'=>'active','description'=>'Additional charge']);
    $held=$engine->execute($op->id);Auth::setUser($staff);$original=$clock->now();$clock->instant=AcquisitionResult::window($held)->end->modify('+1 second');$note->update(['status'=>'voided']);
    $actual['expired-staff']=[$held->safe_code,RuntimeCandidates::handler($held->fresh(),$clock->now(),true,true),$offered($held)];
    if($actual['expired-staff'][2]){DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease::release($held->fresh(),HoldingLocks::take($held->domain),$clock)->requireApplied());}
    $actual['expired-staff'][]=$held->fresh()->state;
    $clock->instant=$original;
    $op=$new('discounted-purchase.example.com',false);$bill=Invoice::findOrFail($op->invoice_id);
    $bill->adjustmentNotes()->create(['type'=>'credit','amount'=>'-2.00','status'=>'active','description'=>'Order discount']);
    App\Helpers\ExtensionHelper::addPayment($bill->fresh(),null,$bill->fresh()->total);
    $writer->during=static fn()=>new DriverResult($writer->last->binding,Disposition::Rejected,SendState::Sent,ResultReason::ProvenRejected,
        new Evidence(registrationRefusal:RegistrationRefusal::enom($writer->last,['err_count'=>1,'rrp_code'=>'541','text'=>'Validation error. Failed to create order.','order_id'=>null,'done'=>true])),rejectionBasis:RejectionBasis::ProviderProof);
    $credit=fn()=>PricingRule::minor((string)$user->credits()->sum('amount'));$before=[$writer->calls,$credit()];
    $result=$engine->execute($op->id);$writer->during=null;
    if($result->state==='rejected'){
        $refunds=new Refunds($clock);Auth::setUser($staff);$ticket=StaffOperationReview::ticket($staff->id,$result->domain_id,$result->id,'credit',StaffOperationReview::stamp($result,$result->domain),$clock);
        $review=new StaffOperationReview($staff->id,$result->domain_id,$result->id,'credit',$ticket,'Return confirmed refusal',$clock);$refunds->creditRejected($op->id,$review);$refunds->creditRejected($op->id);
    }
    $actual['discount']=[$writer->calls-$before[0],$result->state,$credit()-$before[1]];
    same(['virgin'=>['invoice_unpaid',0,false,false,1,true],'seal'=>['invoice_unpaid',0,false,false,1,true],
        'added-payment'=>['write_disabled',0,1,true],'expired-staff'=>['invoice_unpaid',null,true,'queued'],'discount'=>[1,'rejected',PricingRule::minor($op->amount)-200]],$actual,
        'Paid note corrections resume existing authority, retained money remains evidence, discounted rejection returns adjusted debt: '.json_encode($actual));
};
$cases['attempt-authority'] = static function () use ($new, $engine, $writer): void {
    foreach (['register', 'transfer'] as $action) {
        $op = $new('ledger-'.$action.'.example.com', action: $action);
        $stale = $op->fresh();
        same([], $stale->acquisitionAttempt()?->attempt() ?? [], 'The earlier instance has no attempt yet');
        $before = $writer->calls;
        $result = $engine->execute($op->id)->fresh();
        $payload = $result->payload;
        commerceReject(fn () => $stale->update(['payload' => [...$payload, 'nameservers' => ['ns1.example.net', 'ns2.example.net']]]));
        same($payload, $result->fresh()->payload, 'A stale instance cannot change the sealed payload');
        same($before + 1, $writer->calls, 'Exactly one acquisition crossed the writer boundary');
        $attempt = OperationAttempts::sealed((int) $result->id, new StepKey($action, 1));
        expect($attempt !== null && $attempt->grantConsumedAt !== null, 'Acquisition seal and grant are durable across reload');
        same('unknown', OperationAttempts::evidence((int) $result->id, $attempt->token->attemptId, 'reply')['outcome'] ?? null,
            'The active attempt owns the reply');
        same([null, null, null], [$result->getRawOriginal('attempt'), $result->getRawOriginal('request_fingerprint'),
            $result->getRawOriginal('lease_expires_at')], 'The operation has no mirrored claim or reply');
        $engine->execute($result->id);
        same($before + 1, $writer->calls, 'A restarted worker cannot send again');
    }
};
$cases['possibly-sent-capacity-retry'] = static function () use ($new, $claims, $clock): void {
    $op = $new('capacity-prior-send.example.com');
    [$claimed] = $claims->claim($op->id);
    $attempt = [...$claimed->acquisitionAttempt()?->attempt(), 'send_state' => 'possibly_sent',
        'capacity_deferrals' => [$clock->now()->format(DATE_ATOM)]];
    restoreAcquisitionFixture([...$claimed->getRawOriginal(), 'state' => 'queued', 'safe_code' => 'write_rate_limited',
        'attempt' => Crypt::encryptString(json_encode($attempt, JSON_THROW_ON_ERROR)),
        'funding' => Crypt::encryptString(json_encode($claimed->funding, JSON_THROW_ON_ERROR)),
        'started_at' => OperationAttempts::at($claimed->started_at), 'request_fingerprint' => $claimed->request_fingerprint]);

    $retry = $claims->claim($op->id);
    $current = $op->fresh();
    same([false, 'uncertain', 'prior_attempt', 'possibly_sent'],
        [$retry !== null, $current->state, $current->safe_code, $current->attempt['send_state']],
        'A legacy capacity deferral preserves possible send evidence and gives no worker another claim');
};
$cases['capacity-deferral-limit'] = static function () use ($new, $claims, $clock): void {
    $op = $new('deferral-limit.example.com');
    [$worker] = $claims->claim($op->id);
    $op = $claims->finish($worker, holdReason: 'staff_review_required');
    for ($i = 0; $i < 7; $i++) {
        if ($op->state === 'held') {
            $claims->locked($op->id, static function (Operation $held) use ($clock): void {
                AcquisitionResult::admit($held, AcquisitionAdmission::StaffRelease, AcquisitionResult::revision($held),
                    $held->acquisitionAttemptFacts()->token, $clock,
                    static fn () => $held->update(['state' => 'queued', 'safe_code' => null]))->requireApplied();
            });
        }
        [$worker] = $claims->claim($op->id);
        $op = $claims->defer($worker);
    }
    same(['held', null, 6, true], [$op->state, $op->lease_expires_at, count(($op->acquisitionAttempt()?->attempt() ?? [])['capacity_deferrals']),
        OperationAttempts::releasedUnsent($op->acquisitionAttemptFacts())], 'Capacity refusal retires the worker without exceeding six deferrals');
};
$cases['stale-claim-evidence'] = static function () use ($new, $engine, $preflight, $writer): void {
    $op = $new('stale-claim.example.com');
    $op->update(['state' => 'queued']);
    $staleAttempt = $op->fresh();
    $staleFunding = Operation::withAcquisitionStep()->findOrFail($op->id);
    same('queued', $staleAttempt->state, 'The stale model predates the claim');
    same([], $staleAttempt->acquisitionAttempt()?->attempt() ?? [], 'The stale snapshot has no recorded attempt');
    same([], $staleFunding->acquisitionAttempt()?->attempt() ?? [], 'The stale funding writer has no attempt');
    $originalReader = clone $staleAttempt;

    $refused = [];
    $readsCurrentClaim = false;
    $preflight->during = static function (Operation $claimed) use ($staleAttempt, $staleFunding, $originalReader, &$refused, &$readsCurrentClaim): void {
        $claimKey = ($claimed->acquisitionAttempt()?->attempt() ?? [])['claim_key'];
        $readsCurrentClaim = $originalReader->fresh()->acquisitionAttempt()?->claimKey() === $claimKey;
        foreach ([
            [$staleAttempt, 'attempt', ['claim_key' => str_repeat('a', 32)]],
            [$staleFunding, 'funding', ['claim' => []]],
        ] as [$stale, $field, $value]) {
            try {
                $stale->update([$field => $value]);
                $refused[$field] = false;
            } catch (\DomainException) {
                $refused[$field] = true;
            }
        }
    };
    $before = $writer->calls;
    $result = $engine->execute($op->id);
    $preflight->during = null;

    $seal = OperationAttempts::sealed((int) $result->id, new StepKey('register', 1));
    $expected = ['original_reads_claim' => true, 'attempt_refused' => true, 'funding_refused' => true,
        'sends' => 1, 'sealed_and_consumed' => true];
    $actual = ['original_reads_claim' => $readsCurrentClaim, 'attempt_refused' => $refused['attempt'] ?? false,
        'funding_refused' => $refused['funding'] ?? false, 'sends' => $writer->calls - $before,
        'sealed_and_consumed' => $seal?->grantConsumedAt !== null];
    same($expected, $actual, 'Stale claim regression: '.json_encode($actual, JSON_THROW_ON_ERROR));
};
$cases['inherited-refund-snapshot'] = static function () use ($new, $engine): void {
    $op = $new('refund-snapshot.example.com');
    $holding = $op->domain;
    $sent = $engine->execute($op->id);
    same('uncertain', $sent->state, 'The worker sent without a confirmed reply');
    // SQLite has no current locking reads. Hide the new ledger rows only from consistent reads.
    $connection = DB::connection();
    $original = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new class($connection) extends Illuminate\Database\Query\Grammars\SQLiteGrammar {
        public function compileSelect(Illuminate\Database\Query\Builder $query)
        {
            if (!$query->lock && in_array($query->from, [OperationSchema::STEPS.' as s', OperationSchema::EVIDENCE], true)) {
                $query = (clone $query)->whereRaw('0 = 1');
            }
            return parent::compileSelect($query);
        }
    });
    try {
        DB::transaction(static function () use ($holding, $op): void {
            $locks = HoldingLocks::take($holding);
            $locked = $locks['operations']->firstWhere('id', $op->id);
            commerceReject(fn () => RefundProof::requireUnsent($locked, $locks['domain']));
            same('possibly_sent', $locked->acquisitionAttempt()?->reply()['evidence']['execution']['send_state'], 'The holding retains the current attempt under core locks');
        });
    } finally { $connection->setQueryGrammar($original); }
};
$cases['funds-cutoff'] = static function () use ($new, $engine, $preflight, $clock, $user, $assertNoSend): void {
    $op = $new('funds-seal-cutoff.example.com');
    $preflight->during = static fn () => throw new WriteHeld('registrar_balance_insufficient', new Money('99.00', 'USD'));
    $result = $assertNoSend($op); $preflight->during = null;
    same('registrar_balance_insufficient', $result->safe_code, 'A confirmed shortfall records a sweepable unsent hold');
    same(null, $result->lease_expires_at, 'No running lease remains after the shortfall');
    $clock->instant = $clock->now()->modify('+3 days +1 second');
    $engine->execute($op->id);same('held',$op->fresh()->state,'Later worker cannot turn this no-send into stale_claim');
    $credit=fn()=>PricingRule::minor((string)(Credit::where('user_id',$user->id)->where('currency_code','USD')->value('amount')??'0.00'));$before=$credit();
    app()->instance(Refunds::class,new Refunds($clock));
    $account=Account::where('server_id',$op->server_id)->sole();
    // Two deadlocks roll the whole closure back with no staff review; the next scan finds it again.
    $fails=2;Operation::updating(static function(Operation $row)use(&$fails):void {
        if($fails<1||$row->state!=='rejected'||!$row->isDirty('state')){return;}
        $fails--;same(1,DB::transactionLevel(),'The funds closure runs in one outer transaction');
        $cause=new PDOException('Synthetic deadlock');$cause->errorInfo=['40001',1213,'Synthetic'];
        throw new Illuminate\Database\QueryException('sqlite','synthetic funds closure',[],$cause);
    });
    FundsWaits::sweep($account,$clock->now());
    same([0,'held',0],[$fails,$op->fresh()->state,DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->where('code','funds_wait_review')->count()],'Contention twice changes nothing and asks no staff review');
    FundsWaits::sweep($account,$clock->now());
    same('rejected',$op->fresh()->state,'The next funds scan closes the deferred claim');
    FundsWaits::sweep($account,$clock->now());
    same($before+PricingRule::minor($op->amount),$credit(),'Elapsed claim returns its payment once without staff repair');
};
$cases['send-outcomes'] = static function () use ($new, $engine, $preflight, $writer, $assertNoSend): void {
    $op = $new('preseal.example.com'); $preflight->fail = true; $result = $assertNoSend($op); $preflight->fail = false;
    same('absent', ($result->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Failure before seal retains absent marker'); expect(!array_key_exists('execution', $result->acquisitionAttempt()?->attempt()), 'Preseal execution stays absent');
    $op = $new('postseal.example.com'); $writer->fail = true; $result = $engine->execute($op->id); $writer->fail = false;
    same('uncertain', $result->state, 'Lost response is uncertain'); expect(array_key_exists('execution', $result->acquisitionAttempt()?->attempt()) && ($result->acquisitionAttempt()?->attempt() ?? [])['execution'] === null, 'Postseal recorded-null differs from absent');
    $assertNoSend($result, 'uncertain');
    $op = $new('ack.example.com'); $writer->disposition = Disposition::Accepted; same('uncertain', $engine->execute($op->id)->state, 'Ack is not business completion'); $writer->disposition = Disposition::Unknown;
};
nativeFixtureCases($cases, compact('clock', 'preflight', 'writer', 'engine', 'claims', 'bindings', 'user'));
$nativeSuccessful=true;echo "Native operation claim scenario passed.\n";
