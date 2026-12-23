<?php
// Native paid runtime and physical transfer guards; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\Credit;
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\ReconciliationEvidence;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationAttempts, StepKey};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PricingRule};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCalls;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\BackgroundReads;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferReadBudget;
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;

$transferEnvironment = 'live';
require __DIR__.'/Support/enom-transfer-setup.php';
require_once __DIR__.'/Support/attempt-phase.php';

$activate();$write('publish',[],$tld->id);$transferProduct=app(NativeCatalogue::class)->product($tld,'transfer');
expect($transferProduct!==null,'Reviewed active runtime fixture publishes a transfer product');
$cart=commerceCart($user);commerceAdd($cart,$transferProduct,placeholderComFixtureName('live-transfer-runtime-placeholder.com'));commerceCheckout($user,$cart)->assertHasNoErrors();
$op=Domain::where('domain',placeholderComFixtureName('live-transfer-runtime-placeholder.com'))->sole()->operations()->sole();App\Helpers\ExtensionHelper::addPayment($op->invoice_id,null,$op->amount);
$request=Illuminate\Http\Request::create('/code','POST',['transfer_code'=>'Live:Case-Sensitive + %']);$request->setUserResolver(fn()=>$user);app(TransferInputs::class)->submitCode($request,$op->id);
$run=static fn()=>app(RuntimeWork::class)->operation($op->id);
$reflection=new ReflectionClass(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\RuntimeFactory::class);$wire=$reflection->newInstanceWithoutConstructor();$credentialReads=0;
$reflection->getConstructor()->invoke($wire,$binding,static function()use(&$credentialReads):array {$credentialReads++;return ['uid'=>'live-uid','token'=>'SYNTHETIC-LIVE-TOKEN'];});
$exchange=$reflection->getMethod('exchange')->invoke($wire,'transfer');
foreach(['config','acceptance','calls','spend'] as $missing){
    $reset();$accountConfig=config('domains.enom_live.accounts');
    if($missing==='config'){config(['domains.enom_live.transfer'=>false]);}
    if($missing==='acceptance'){$write('live_transfer',['accept'=>false]);}
    if($missing==='calls'){config(['domains.enom_live.accounts.live-uid.daily_call_cap'=>1]);}
    if($missing==='spend'){config(['domains.enom_live.accounts.live-uid.daily_spend_limit_usd'=>'0.00']);}
    if(in_array($missing,['config','acceptance'],true)){
        try{$exchange(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Environment::Live->origin(),'TP_CreateOrder',[],25000);throw new RuntimeException('Physical transfer should refuse');}catch(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCallLimit){}
        same(0,$credentialReads,'Physical transfer refuses before credentials: '.$missing);
    }
    $run();
    expect(!in_array('TP_CreateOrder',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'No Live transfer without '.$missing);
    expect(!isset(($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at']),'Refusal is before seal: '.$missing);
    config(['domains.enom_live.transfer'=>true,'domains.enom_live.accounts'=>$accountConfig]);$write('live_transfer',['accept'=>true]);
    if($op->fresh()->state==='held'){
        DB::transaction(static function()use($op,$clock):void {$l=\Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take($op->domain()->firstOrFail());HeldRelease::release($l['operations']->firstWhere('id',$op->id),$l,$clock)->requireApplied();});
    }
}
$reset();$run();same('pending',$op->fresh()->state,'Live transfer pending status');
same(['Check','PE_GetProductPrice','GetBalance','Check','PE_GetProductPrice','GetBalance','TP_CreateOrder'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Two fresh preflights and one Live send');
same(10000000,(int)DB::table(EnomLiveCallSchema::TABLE)->value('spend_micros'),'Transfer reserves its exact cost under the Live guard');
same(null,$op->fresh()->provider_order_id,'Transfer reference is never a billing ID');
// Unknown status remains visible and never retries the purchase; opting out still permits recovery reads.
HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,86400,'enom_transfer_v1'));
config(['domains.enom_live.transfer'=>false]);$writeOff=$server->settings()->where('key','domains_enom_live_transfer')->first();$writeOff->value='null';$writeOff->save();
$transferState->pending=false;
$reset();$GLOBALS['enomWire']['reply']=static fn(array $p):string=>$p['Command']==='TP_GetOrder'?str_replace('<StatusID>3</StatusID>','<StatusID>999</StatusID>',$setupReply($p)):$setupReply($p);
$run();same('uncertain',$op->fresh()->state,'Unknown Live status holds visibly');same(true,$op->fresh()->policy['reconciliation']['staff_alert']??false,'Unknown status raises a visible review alert');expect(!in_array('TP_CreateOrder',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Unknown status cannot replay');
$clock->at=(new DateTimeImmutable('@'.$op->fresh()->policy['reconciliation']['next_at']))->setTimezone(new DateTimeZone('UTC'));Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
$reset();$run();same('succeeded',$op->fresh()->state,'Live status, original history charge and full-year expiry reconcile after opt-out');
expect(in_array('TP_GetOrder',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Live status was read');expect(in_array('GetOrderDetail',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Live charge history was read');
$reset();$run();same([],$GLOBALS['enomWire']['forms'],'Duplicate completion sends nothing');
// A real provider may use a reply shape we have never seen. Preserve the sent attempt without guessing an ID.
\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',0,['finished_at'=>$clock->now()->getTimestamp()]);
config(['domains.enom_live.transfer'=>true]);$write('live_transfer',['accept'=>true]);
$cart=commerceCart($user);$lostName=placeholderComFixtureName('live-transfer-lost-placeholder.com');commerceAdd($cart,$transferProduct,$lostName);commerceCheckout($user,$cart)->assertHasNoErrors();
$lost=Domain::where('domain',$lostName)->sole()->operations()->sole();App\Helpers\ExtensionHelper::addPayment($lost->invoice_id,null,$lost->amount);
$request=Illuminate\Http\Request::create('/code','POST',['transfer_code'=>'Another:Case + %']);$request->setUserResolver(fn()=>$user);app(TransferInputs::class)->submitCode($request,$lost->id);
$reset();$GLOBALS['enomWire']['reply']=static function(array $p)use($setupReply):string {$reply=$setupReply($p);return $p['Command']==='TP_CreateOrder'?'<interface-response><Command>TP_CreateOrder</Command><ErrCount>0</ErrCount><Done>true</Done><UnknownOrder>7002</UnknownOrder></interface-response>':$reply;};
app(RuntimeWork::class)->operation($lost->id);same('uncertain',$lost->fresh()->state,'Unknown Live acknowledgement is uncertain');
$reply = $lost->fresh()->acquisitionAttempt()?->reply();
expect($reply !== null, 'Unknown acknowledgement retains its reply');
same(null, $reply['evidence']['evidence']['transferReference'] ?? null, 'Unknown acknowledgement cannot invent a reference');
same(1,count(array_filter($GLOBALS['enomWire']['forms'],static fn(array $p)=>$p['Command']==='TP_CreateOrder')),'Unknown acknowledgement still represents one physical send');
$reset();app(RuntimeWork::class)->operation($lost->id);same('uncertain',$lost->fresh()->state,'Unknown acknowledgement never completes by guess');expect(!in_array('TP_CreateOrder',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Unknown acknowledgement cannot charge twice');
// The installed reader looks the order up by name. Enom's own dates place it at our send.
$sentAt=$lost->fresh()->acquisitionAttemptFacts()->sealedAt;$clock->at=new DateTimeImmutable('@'.$lost->fresh()->policy['reconciliation']['next_at']);
Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
$enomTime=static fn(DateTimeImmutable $at):string=>$at->setTimezone(new DateTimeZone('America/Los_Angeles'))->format('n/j/Y g:i:s A');
$lists=static fn(array $p):?string=>match($p['Command']){
    'TP_GetOrdersByDomain'=>'<TransferOrder><transferorderid>7001</transferorderid><loginid>live-uid</loginid><orderdate>'.$enomTime($sentAt->modify('+1 second')).'</orderdate><statusid>4</statusid></TransferOrder><ordercount>1</ordercount><RequestDateTime>'.$enomTime($clock->now()).'</RequestDateTime>',
    'TP_GetOrder'=>'<TransferOrder><TransferOrderID>7001</TransferOrderID><OrderTypeID>1</OrderTypeID><OrderDate>'.$enomTime($sentAt->modify('+1 second')).'</OrderDate><StatusID>4</StatusID><TransferOrderDetail><SLD>'.explode('.',$lostName,2)[0].'</SLD><TLD>com</TLD><StatusID>13</StatusID></TransferOrderDetail></TransferOrder>',
    default=>null};
$reset();$GLOBALS['enomWire']['reply']=static fn(array $p):string=>($body=$lists($p))===null?$setupReply($p):'<interface-response><Command>'.$p['Command'].'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$body.'</interface-response>';
app(RuntimeWork::class)->operation($lost->id);
same(['7001','transfer_pending'],[$lost->fresh()->acquisitionAttempt()->reply()['evidence']['evidence']['transferReference']??null,$lost->fresh()->policy['reconciliation']['reason']],'The installed worker finds the lost order');
expect(!in_array('TP_CreateOrder',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Finding an order sends nothing');
// Another worker can reserve after admission; only the atomic physical guard can preserve checkout headroom.
EnomLiveCalls::reserve($binding);
$ledger=DB::table(EnomLiveCallSchema::TABLE)->where(['account'=>hash('sha256','live-uid'),'day'=>\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCalls::day()]);
$ledger->update(['used'=>499]);$budget=new TransferReadBudget($clock);$origin=RequestOrigin::Background;$token=$budget->acquire($binding,$origin);
try {
    EnomLiveCalls::reserve($binding);$refused=false;
    try{BackgroundReads::run($binding,static fn()=>EnomLiveCalls::reserve($binding));}catch(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCallLimit){$refused=true;}
    expect($refused,'Live transfer physical reservation preserves checkout headroom after admission');
    same(500,(int)$ledger->value('used'),'Refused background reservation spends no checkout headroom');
}finally{$budget->release($binding,$origin,$token);}
EnomLiveCalls::reserve($binding);same(501,(int)$ledger->value('used'),'Checkout retains its allowance after the background scope throws');
// Retired fixed 172800-second legacy-column age algorithm: offer-evaluator-test.php proves independent
// cost/facts freshness at freshUntil and future observations; offer-installed-readiness-test.php proves real local activation routing.
echo "Live transfer gates, one guarded send and opt-out recovery passed without sockets.\n";

$instant = $clock->now();
$setTime = static function (DateTimeImmutable $date) use ($clock): void {
    $clock->at = $date;
    Carbon\Carbon::setTestNow($date);
    Carbon\CarbonImmutable::setTestNow($date);
};
$newPaidTransfer = static function (string $label) use ($user, $transferProduct): Operation {
    $cart = commerceCart($user);
    $domainName = placeholderComFixtureName('live-'.str_replace(' ', '-', $label).'-placeholder.com');
    commerceAdd($cart, $transferProduct, $domainName);
    commerceCheckout($user, $cart)->assertHasNoErrors();
    $order = Domain::where('domain', $domainName)->sole()->operations()->sole();
    App\Helpers\ExtensionHelper::addPayment($order->invoice_id, null, $order->amount);
    $request = Illuminate\Http\Request::create('/code', 'POST', ['transfer_code' => 'SyntheticOnly']);
    $request->setUserResolver(fn () => $user);
    app(TransferInputs::class)->submitCode($request, $order->id);
    return $order->fresh();
};
$priceTransfers = [];
foreach (['before claim', 'before seal', 'after capacity deferral'] as $phase) {
    $priceTransfers[$phase] = $newPaidTransfer('expired '.$phase);
}
$cutoffOrders = [];
foreach (['full budget', 'short budget', 'wire refusal', 'acceptance withdrawn'] as $case) {
    $setTime($clock->now()->modify('+61 seconds'));
    $reset();
    Auth::setUser($staff);
    installedOfferEvidence($binding, $clock, true);
    $cutoffOrders[$case] = $newPaidTransfer('cutoff '.$case);
}
$priceResults = [];
Auth::setUser($staff);
$setTime($instant->modify('+1800 seconds'));
foreach ($priceTransfers as $phase => $order) {
    $setTime($clock->now()->modify('+31 seconds'));
    installedOfferEvidence($binding, $clock, true);
    $name = $order->domain->domain;
    $runOrder = static fn () => (new RunOperation($order->id))->handle(app(RuntimeWork::class));
    $purchases = static fn () => count(array_filter($GLOBALS['enomWire']['forms'], static fn ($form) => $form['Command'] === 'TP_CreateOrder'));
    $reset();
    $GLOBALS['enomWire']['reply'] = static function (array $form) use ($setupReply): string {
        $reply = $setupReply($form);
        return $form['Command'] === 'PE_GetProductPrice' ? str_replace('10.0000', '20.0000', $reply) : $reply;
    };
    $runOrder();
    $order->refresh();
    same(['held', 'registrar_price_increased', 0], [$order->state, $order->safe_code, $purchases()],
        'An above-ceiling provider quote produces a funded price hold '.json_encode([$order->state, $order->safe_code, array_column($GLOBALS['enomWire']['forms'], 'Command')], JSON_THROW_ON_ERROR));
    $funding = $order->acquisitionAttempt()->claimFunding();
    $releasePrice = static function () use ($staff, $order, $clock): void {
        Auth::setUser($staff);
        $order->refresh();
        $ticket = StaffOperationReview::ticket($staff->id, $order->domain_id, $order->id, 'release',
            StaffOperationReview::stamp($order, $order->domain), $clock);
        (new StaffOperations($clock))->run($staff, $order->domain_id, $order->id, 'release', $ticket, 'Review the next quote');
    };
    $releaseAt = $clock->now()->modify('+31 seconds');
    $setTime($releaseAt);
    try { $releasePrice(); } catch (\Throwable $error) { throw new \RuntimeException('Fixture price Release '.basename($error->getFile()).':'.$error->getLine().' '.$error->getMessage(), previous: $error); }
    if ($phase === 'after capacity deferral') {
        $reset();
        $readSlot = null;
        $limiter = Runtime::limiter();
        // The interactive read takes the slot once the released transfer's next claim commits.
        $atClaim = AttemptPhase::arm($order->id, new StepKey('transfer', 1), 'claim',
            static function () use ($limiter, $binding, &$readSlot): void { $readSlot = $limiter->acquire($binding, RequestOrigin::Interactive); });
        try {
            $runOrder();
            $claimed = $atClaim->fired('The read defers this transfer\'s own new claim');
            same(['queued', 'write_rate_limited', 0, [get_object_vars($claimed), true]], [$order->fresh()->state, $order->fresh()->safe_code, $purchases(),
                [get_object_vars($order->fresh()->acquisitionAttemptFacts()->token), $order->fresh()->acquisitionAttemptFacts()->released]],
                'An interactive read defers that claim before a purchase');
        } finally {
            if ($readSlot !== null) { $limiter->release($binding, RequestOrigin::Interactive, $readSlot); }
        }
    }
    $setTime($releaseAt->modify($phase !== 'before seal' ? '+301 seconds' : '+270 seconds'));
    $reset();
    if ($phase === 'before seal') {
        $reads = 0;
        $GLOBALS['enomWire']['during'] = static function (array $form) use (&$reads, $setTime, $releaseAt): void {
            if ($form['Command'] === 'GetBalance' && ++$reads === 2) { $setTime($releaseAt->modify('+277 seconds')); }
        };
    }
    $runOrder();
    $order->refresh();
    $blocked = [$order->state, $order->safe_code, $purchases(), $order->acquisitionAttempt()->claimFunding() === $funding];
    $priceResults[$phase] = [$blocked, null];
    if ($blocked !== ['held', 'registrar_price_increased', 0, true]) { continue; }

    $setTime($clock->now()->modify('+31 seconds'));
    try { $releasePrice(); } catch (\Throwable $error) { throw new \RuntimeException('Fixture price Release '.basename($error->getFile()).':'.$error->getLine().' '.$error->getMessage(), previous: $error); }
    $successfulReleaseAt = $clock->now();
    $reset();
    $transferState->name = $name;
    $runOrder();
    $order->refresh();
    $priceResults[$phase][1] = [$order->acquisitionAttemptFacts()?->sendState->value, $purchases(), $order->acquisitionAttempt()->claimFunding() === $funding];
    if ($phase === 'after capacity deferral' && $purchases() === 1) {
        $setTime($clock->now()->modify('+361 seconds'));
        // A seal is reconciled against its own bounds, even if a retained staff audit entry becomes unreadable or is absent.
        $policy = $order->getRawOriginal('policy');
        $withoutAudit = clone $order;
        $withoutAudit->policy = array_diff_key($order->policy, ['staff_actions' => true]);
        DB::table('domains_operations')->where('id', $order->id)->update(['policy' => $withoutAudit->getAttributes()['policy']]);
        try {
            $proof = ReconciliationEvidence::attempt($order->fresh(), $order->domain, $binding);
            same($successfulReleaseAt->getTimestamp() + 300, $proof->windowEnd->getTimestamp(),
                'The sealed transfer keeps the Release bounds after worker lease expiry');
        } finally {
            DB::table('domains_operations')->where('id', $order->id)->update(['policy' => $policy]);
        }
    }
}
same(array_fill_keys(['before claim', 'before seal', 'after capacity deferral'], [['held', 'registrar_price_increased', 0, true], ['sent', 1, true]]),
    $priceResults, 'An expired price Release preserves funding for the next audited Release '.json_encode($priceResults, JSON_THROW_ON_ERROR));

$cutoffResults = [];
foreach ($cutoffOrders as $case => $order) {
    $cutoff = TransferInputs::deadline($order, $clock->now());
    $setTime($cutoff->modify($case === 'short budget' ? '-24 seconds' : '-25 seconds'));
    Auth::setUser($staff);
    installedOfferEvidence($binding, $clock, true);
    \Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',0,['finished_at' => $clock->now()->getTimestamp()]);
    $transferState->name = $order->domain->domain;
    $reset();
    if ($case === 'wire refusal') {
        config(['domains.provider_send_guard' => static function ($registrar, $environment, $command) use ($setTime, $cutoff): void {
            if ($command === 'TP_CreateOrder') {
                $setTime($cutoff);
                throw new \RuntimeException('Synthetic refusal before cURL');
            }
        }]);
    }
    $withdrew = false;
    $receipt = $server->settings()->where('key', 'domains_enom_live_transfer')->sole();
    $reviewed = $receipt->value;
    if ($case === 'acceptance withdrawn') {
        config(['domains.provider_send_guard' => static function ($registrar, $environment, $command) use ($receipt, &$withdrew): void {
            if ($command === 'TP_CreateOrder') {
                $receipt->value = 'null';
                $receipt->save();
                $withdrew = true;
            }
        }]);
    }
    try {
        (new RunOperation($order->id))->handle(app(RuntimeWork::class));
    } finally {
        config(['domains.provider_send_guard' => null]);
        if ($withdrew) { $receipt->value = $reviewed; $receipt->save(); }
    }
    $order->refresh();
    $facts = $order->acquisitionAttemptFacts();
    $proof = $facts ? OperationAttempts::testCapacityRefusal($facts) : null;
    if ($case === 'acceptance withdrawn') {
        $actual = [$withdrew, $purchases(), $order->state, $facts?->sendState->value];
        same([true, 0, 'held', 'definitely_unsent'], $actual,
            'Live transfer withdrawal after credentials prevents TP_CreateOrder and retains unsent proof '.json_encode($actual));
        continue;
    }
    $cutoffResults[$case] = [$order->state, $case === 'full budget' ? null : $order->safe_code,
        $purchases(), $facts?->sealed(), $proof !== null];
}
same([
    'full budget' => ['pending', null, 1, true, false],
    'short budget' => ['held', 'transfer_setup_review_required', 0, false, false],
    'wire refusal' => ['held', 'transfer_setup_review_required', 0, true, true],
], $cutoffResults, 'Transfer cutoff keeps a full request budget and retains a physical refusal: '.json_encode($cutoffResults, JSON_THROW_ON_ERROR));

$refused = $cutoffOrders['wire refusal']->fresh();
Auth::setUser($staff);
expect(!RequestOffers::relevant('release', $refused), 'The expired transfer still cannot be released for purchase');
expect(RequestOffers::relevant('refund', $refused), 'Staff can cancel and credit the transfer proved unsent at cutoff');
$credit = static fn (): int => PricingRule::minor((string) (Credit::where('user_id', $user->id)
    ->where('currency_code', 'USD')->value('amount') ?? '0.00'));
$expectedCredit = $credit() + PricingRule::minor($refused->amount);
$ticket = StaffOperationReview::ticket($staff->id, $refused->domain_id, $refused->id, 'refund',
    StaffOperationReview::stamp($refused, $refused->domain), $clock);
(new StaffOperations($clock))->run($staff, $refused->domain_id, $refused->id, 'refund', $ticket, 'Cancel the unsent transfer');
$closed = $refused->fresh();
same(['rejected', 'refund_approved', 'cancelled', $expectedCredit],
    [$closed->state, $closed->safe_code, $closed->domain->service->status, $credit()],
    'Reviewed cancellation closes the transfer and credits its exact payment');
same(null, app(Refunds::class)->creditRejected($closed->id), 'Repeating credit recovery has nothing to return');
same([$expectedCredit, 0], [$credit(), $purchases()], 'Credit recovery leaves the balance intact and sends no purchase');
$nativeSuccessful = true;
