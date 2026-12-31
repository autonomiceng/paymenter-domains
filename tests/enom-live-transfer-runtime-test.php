<?php
// Native paid runtime and physical transfer guards; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\Credit;
use Illuminate\Support\Facades\{Auth, DB};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestFacts, RequestNotice, RequestOffers};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationAttempts;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PricingRule};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCallSchema;
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;

$transferEnvironment = 'live';
require __DIR__.'/Support/enom-transfer-setup.php';

$activate();$write('publish',[],$tld->id);$transferProduct=app(NativeCatalogue::class)->product($tld,'transfer');
expect($transferProduct!==null,'Reviewed active runtime fixture publishes a transfer product');
$cart=commerceCart($user);commerceAdd($cart,$transferProduct,placeholderComFixtureName('live-transfer-runtime-placeholder.com'));commerceCheckout($user,$cart)->assertHasNoErrors();
$op=Domain::where('domain',placeholderComFixtureName('live-transfer-runtime-placeholder.com'))->sole()->operations()->sole();App\Helpers\ExtensionHelper::addPayment($op->invoice_id,null,$op->amount);
$request=Illuminate\Http\Request::create('/code','POST',['transfer_code'=>'Live:Case-Sensitive + %']);$request->setUserResolver(fn()=>$user);app(TransferInputs::class)->submitCode($request,$op->id);
$run=static fn()=>app(RuntimeWork::class)->operation($op->id);
$reflection=new ReflectionClass(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\RuntimeFactory::class);$wire=$reflection->newInstanceWithoutConstructor();$credentialReads=0;
$reflection->getConstructor()->invoke($wire,$binding,static function()use(&$credentialReads):array {$credentialReads++;return ['uid'=>'live-uid','token'=>'SYNTHETIC-LIVE-TOKEN'];});
$exchange=$reflection->getMethod('exchange')->invoke($wire,'transfer');
foreach(['site entry','dated answer','requests off','spend'] as $missing){
    $reset();$accountConfig=config('domains.enom_live.accounts');
    if($missing==='site entry'){config(['domains.enom_live.accounts'=>[]]);}
    if($missing==='dated answer'){config(['domains.enom_live.accounts.live-uid.evidence.history.transfer'=>null]);}
    if($missing==='requests off'){$write('processing',['enabled'=>false,'confirmed'=>true]);}
    if($missing==='spend'){config(['domains.enom_live.accounts.live-uid.daily_spend_limit_usd'=>'0.00']);}
    if(in_array($missing,['site entry','dated answer'],true)){
        try{$exchange(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\Environment::Live->origin(),'TP_CreateOrder',[],25000);throw new RuntimeException('Physical transfer should refuse');}catch(\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSendRefused){}
        same(0,$credentialReads,'Physical transfer refuses before credentials: '.$missing);
    }
    $run();
    expect(!in_array('TP_CreateOrder',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'No Live transfer without '.$missing);
    expect(!isset(($op->fresh()->acquisitionAttempt()?->attempt() ?? [])['dispatch_attempted_at']),'Refusal is before seal: '.$missing);
    config(['domains.enom_live.accounts'=>$accountConfig]);$activate();
    if($op->fresh()->state==='held'){
        DB::transaction(static function()use($op,$clock):void {$l=\Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks::take($op->domain()->firstOrFail());HeldRelease::release($l['operations']->firstWhere('id',$op->id),$l,$clock)->requireApplied();});
    }
}
$reset();$run();same('pending',$op->fresh()->state,'Live transfer pending status');
same(['Check','PE_GetProductPrice','GetBalance','Check','PE_GetProductPrice','GetBalance','TP_CreateOrder'],array_column($GLOBALS['enomWire']['forms'],'Command'),'Two fresh preflights and one Live send');
same(10000000,(int)DB::table(EnomLiveCallSchema::TABLE)->value('spend_micros'),'Transfer reserves its exact cost under the Live guard');
same(null,$op->fresh()->provider_order_id,'Transfer reference is never a billing ID');
// Unknown status remains visible and never retries the purchase; the switch off still permits recovery reads.
$write('processing',['enabled'=>false,'confirmed'=>true]);
$transferState->pending=false;
$reset();$GLOBALS['enomWire']['reply']=static fn(array $p):string=>$p['Command']==='TP_GetOrder'?str_replace('<StatusID>3</StatusID>','<StatusID>999</StatusID>',$setupReply($p)):$setupReply($p);
$run();same('uncertain',$op->fresh()->state,'Unknown Live status holds visibly');same(true,$op->fresh()->policy['reconciliation']['staff_alert']??false,'Unknown status raises a visible review alert');expect(!in_array('TP_CreateOrder',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Unknown status cannot replay');
$clock->at=(new DateTimeImmutable('@'.$op->fresh()->policy['reconciliation']['next_at']))->setTimezone(new DateTimeZone('UTC'));Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
$reset();$run();same('succeeded',$op->fresh()->state,'Live status, original history charge and full-year expiry reconcile after opt-out');
expect(in_array('TP_GetOrder',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Live status was read');expect(in_array('GetOrderDetail',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'Live charge history was read');
$reset();$run();same([],$GLOBALS['enomWire']['forms'],'Duplicate completion sends nothing');
// A real provider may use a reply shape we have never seen. Preserve the sent attempt without guessing an ID.
\Paymenter\Extensions\Servers\Domains\Operations\FairDueScan::save('operation',0,['finished_at'=>$clock->now()->getTimestamp()]);
$activate();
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
echo "Live transfer gates, one guarded send and opt-out recovery passed without sockets.\n";

$setTime = static function (DateTimeImmutable $date) use ($clock): void {
    $clock->at = $date;
    Carbon\Carbon::setTestNow($date);
    Carbon\CarbonImmutable::setTestNow($date);
};
$newTransfer = static function (string $label) use ($user, $transferProduct): Operation {
    $cart = commerceCart($user);
    $domainName = placeholderComFixtureName('live-'.str_replace(' ', '-', $label).'-placeholder.com');
    commerceAdd($cart, $transferProduct, $domainName);
    commerceCheckout($user, $cart)->assertHasNoErrors();
    $order = Domain::where('domain', $domainName)->sole()->operations()->sole();
    if ($order->funding_basis === 'paid_invoice') { App\Helpers\ExtensionHelper::addPayment($order->invoice_id, null, $order->amount); }
    $request = Illuminate\Http\Request::create('/code', 'POST', ['transfer_code' => 'SyntheticOnly']);
    $request->setUserResolver(fn () => $user);
    app(TransferInputs::class)->submitCode($request, $order->id);
    return $order->fresh();
};
$reset();
$ceiling=$newTransfer('over full ceiling');
// Start with the entire daily allowance available.
DB::table(EnomLiveCallSchema::TABLE)->update(['spend_micros'=>0]);
$spendKey='domains.enom_live.accounts.live-uid.daily_spend_limit_usd';$allowed=config($spendKey);
config([$spendKey=>'1.00']);$reset();
app(RuntimeWork::class)->operation($ceiling->id);
$ceiling->refresh();
Auth::setUser($staff);
same(['held','above_spend_limit',null,true,true],[$ceiling->state,$ceiling->safe_code,\Paymenter\Extensions\Servers\Domains\Operations\Authority\AcquisitionResult::continuation($ceiling)->lane,
    RequestOffers::relevant('release',$ceiling),RequestOffers::relevant('refund',$ceiling)],'An order above the entire ceiling needs a staff release or refund, not a timed retry');
same(['held', 1], [domainHistory($ceiling->domain, kind: 'transfer')[0]['outcome'],
    Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries::openAlertCount(Domain::whereKey($ceiling->domain_id))],
    'An order above the ceiling stays under review and counts as staff work');
config([$spendKey=>$allowed]);$setTime($clock->now()->modify('+901 seconds'));$reset();
app(RuntimeWork::class)->operation($ceiling->id);
expect(!in_array('TP_CreateOrder',array_column($GLOBALS['enomWire']['forms'],'Command'),true),'A raised ceiling does not replace staff review');
$ticket = StaffOperationReview::ticket($staff->id, $ceiling->domain_id, $ceiling->id, 'release',
    StaffOperationReview::stamp($ceiling->fresh(), $ceiling->domain), $clock);
(new StaffOperations($clock))->run($staff, $ceiling->domain_id, $ceiling->id, 'release', $ticket, 'Daily spending limit raised');
$reset();
app(RuntimeWork::class)->operation($ceiling->id);
same(1,array_count_values(array_column($GLOBALS['enomWire']['forms'],'Command'))['TP_CreateOrder']??0,'Staff release permits one fresh transfer after raising the ceiling');
foreach ([
    ['daily_call_cap', 1, false],
    ['daily_spend_limit_usd', '10.00', false],
    ['daily_spend_limit_usd', '10.00', true],
] as [$limit, $low, $free]) {
    $key = 'domains.enom_live.accounts.live-uid.'.$limit;
    $allowed = config($key);
    $reset();
    if ($free) { ComplimentaryAccounts::set($user->id, $staff, true, 'Cover this transfer', $clock); }
    $limited = $newTransfer(($free ? 'free-' : '').str_replace('_', '-', $limit));
    same($free ? 'complimentary' : 'paid_invoice', $limited->funding_basis, 'The transfer retains its original funding');
    if ($free) { ComplimentaryAccounts::set($user->id, $staff, false, 'Only cover this transfer', $clock); }
    $reset();
    config([$key => $low]);
    app(RuntimeWork::class)->operation($limited->id);
    same(['held', false], [$limited->fresh()->state, in_array('TP_CreateOrder', array_column($GLOBALS['enomWire']['forms'], 'Command'), true)],
        'The daily limit stops a transfer before sending: '.$limit);
    Auth::setUser($staff);
    $limited->refresh();
    expectDailyOrderWait($limited);
    $notice = RequestNotice::for($limited);
    $next = $clock->now()->modify('+15 minutes');
    same([$free, $free, $next->getTimestamp()], [
        str_contains(RequestFacts::status($limited)['reason'], ComplimentaryAccounts::LABEL),
        str_contains($notice['title'], ComplimentaryAccounts::LABEL), $notice['next_try'],
    ], 'Staff see the funding and the next check on an unsent transfer');
    config([$key => $allowed]);
    $setTime($next->modify('-1 second')); $reset();
    app(RuntimeWork::class)->operation($limited->id);
    same([], $GLOBALS['enomWire']['forms'], 'A stronger limit does not wake a transfer before the next check');
    $setTime($next);
    $reset();
    if ($limit === 'daily_call_cap') {
        $GLOBALS['enomWire']['reply'] = static fn(array $form):string => $form['Command']==='GetBalance' ? 'malformed' : $setupReply($form);
        app(RuntimeWork::class)->operation($limited->id);
        same(['GetBalance'],array_column($GLOBALS['enomWire']['forms'],'Command'),'A deferred balance check sends no transfer');
        $setTime($clock->now()->modify('+1801 seconds'));
        $reset();
    }
    app(RuntimeWork::class)->operation($limited->id);
    app(RuntimeWork::class)->operation($limited->id);
    same(1, array_count_values(array_column($GLOBALS['enomWire']['forms'], 'Command'))['TP_CreateOrder'] ?? 0,
        'The transfer goes through once when the limit rises: '.$limit);
}
$instant = $clock->now();
$reset();
$priced = $newTransfer('expired price');
$cutoffOrders = [];
foreach (['full budget', 'short budget', 'wire refusal', 'acceptance withdrawn'] as $case) {
    $setTime($clock->now()->modify('+61 seconds'));
    $reset();
    Auth::setUser($staff);
    installedOfferEvidence($binding, $clock, true);
    $cutoffOrders[$case] = $newTransfer('cutoff '.$case);
}
$purchases = static fn () => count(array_filter($GLOBALS['enomWire']['forms'], static fn ($form) => $form['Command'] === 'TP_CreateOrder'));
// An expired price Release keeps the funding for the next audited Release.
Auth::setUser($staff);
$setTime($instant->modify('+1831 seconds'));
installedOfferEvidence($binding, $clock, true);
$runOrder = static fn () => (new RunOperation($priced->id))->handle(app(RuntimeWork::class));
$reset();
$GLOBALS['enomWire']['reply'] = static function (array $form) use ($setupReply): string {
    $reply = $setupReply($form);
    return $form['Command'] === 'PE_GetProductPrice' ? str_replace('10.0000', '20.0000', $reply) : $reply;
};
$runOrder();
$priced->refresh();
same(['held', 'registrar_price_increased', 0], [$priced->state, $priced->safe_code, $purchases()], 'An above-ceiling provider quote produces a funded price hold');
$funding = $priced->acquisitionAttempt()->claimFunding();
$releasePrice = static function () use ($staff, $priced, $clock): void {
    Auth::setUser($staff);
    $priced->refresh();
    $ticket = StaffOperationReview::ticket($staff->id, $priced->domain_id, $priced->id, 'release',
        StaffOperationReview::stamp($priced, $priced->domain), $clock);
    (new StaffOperations($clock))->run($staff, $priced->domain_id, $priced->id, 'release', $ticket, 'Review the next quote');
};
$releaseAt = $clock->now()->modify('+31 seconds');
$setTime($releaseAt);
$releasePrice();
$setTime($releaseAt->modify('+301 seconds'));
$reset();
$runOrder();
$priced->refresh();
same(['held', 'registrar_price_increased', 0, true], [$priced->state, $priced->safe_code, $purchases(), $priced->acquisitionAttempt()->claimFunding() === $funding],
    'An expired price Release buys nothing and keeps the funding');
$setTime($clock->now()->modify('+31 seconds'));
$releasePrice();
$reset();
$transferState->name = $priced->domain->domain;
$runOrder();
$priced->refresh();
same(['sent', 1, true], [$priced->acquisitionAttemptFacts()?->sendState->value, $purchases(), $priced->acquisitionAttempt()->claimFunding() === $funding],
    'The next audited Release buys once with the same funding');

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
    $receipt = $server->settings()->where('key', \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveActivation::KEY)->sole();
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
            'An approval withdrawn after credentials prevents TP_CreateOrder and retains unsent proof '.json_encode($actual));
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
