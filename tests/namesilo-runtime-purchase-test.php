<?php
// Synthetic installed engine-to-cURL contract. Profile creation keeps its separate offline exchange.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
require __DIR__.'/native-app.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require_once __DIR__.'/Support/staff-panel.php';
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use App\Models\{Credit,Role};
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionResult,OperationAttempts};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundProof, Refunds};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings,CallReservations,HistoryAcceptances};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestOffers,StaffOperationReview,StaffOperations};
expect(method_exists(\Paymenter\Extensions\Servers\Domains\Contracts\RegistrationProtocol::class,'useReservation'),'Genuine acquisition protocol must bind a pre-seal reservation');
(new Installation)->install();
require_once dirname(__DIR__).'/Domains/routes/owned.php';
app('router')->getRoutes()->refreshNameLookups();
$installedFixture=true;$fixtureEnvironment=Environment::Live;
config(['app.url'=>'https://billing.example.com']);
require __DIR__.'/Support/namesilo-registration-fixture.php';
app()->instance(Clock::class,$clock);
// These namespace functions replace every cURL call in AdmittedTransport; no socket is possible.
function curl_init(): object {return new \stdClass;}
function curl_setopt_array($h,array $options): bool {$GLOBALS['purchaseOptions']=array_replace($GLOBALS['purchaseOptions']??[],$options);return true;}
function curl_exec($h): bool {
    parse_str(parse_url($GLOBALS['purchaseOptions'][CURLOPT_URL],PHP_URL_QUERY),$p);
    $command=basename(parse_url($GLOBALS['purchaseOptions'][CURLOPT_URL],PHP_URL_PATH));
    unset($p['key'],$p['version'],$p['type']);
    $GLOBALS['physical'][]=$command;
    $body=($GLOBALS['purchaseReply'])($command,$p);
    return ($GLOBALS['purchaseOptions'][CURLOPT_WRITEFUNCTION])($h,$body)===strlen($body);
}
function curl_getinfo($h,int $option): int {return 200;}
function curl_close($h): void {}
$account=Account::where('server_id',$binding->serverId)->sole();
$settings=['fingerprint'=>$binding->fingerprint,'daily_call_cap'=>1000,'daily_spend_limit_usd'=>'1000.00'];
$accountKey='domains.namesilo_live.accounts.'.$account->stable_identity;
config([$accountKey=>$settings]);
$ledger=new CallReservations(new NameSiloLiveReservationPolicy);
$name = 'checkout-call-placeholder.com';
$GLOBALS['purchaseReply'] = static fn ($command) => json_encode(['request'=>['operation'=>$command],
    'reply'=>['code'=>300, 'detail'=>'synthetic', 'available'=>[['domain'=>$name, 'price'=>'6.00', 'premium'=>0]]]], JSON_THROW_ON_ERROR);
$checkoutTransport = new AdmittedTransport($binding, static fn () => ['api_key'=>'placeholder-api-key']);
$checkoutRegistry = clone $registry;
$checkoutRegistry->registerBoundReader($binding, static fn () => new Driver(new Client($binding, 'placeholder-api-key', $checkoutTransport)));
$checkout = activeFixtureEligibility(new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings($checkoutRegistry), $clock, $offers);
$checkout->observe($name, $offers->selection('com', 'register', 1), ['cart'=>1]);
same(['used'=>1, 'commands'=>['checkRegisterAvailability'=>1], 'consumers'=>['Storefront'=>1]],
    $ledger->dailyCalls($binding), 'A visitor’s cart check is counted with search');
$prepare=static function(string $mode)use($binding,$makeEngine,$exchange,$registration,$clock,&$protocol,&$engine,$accountKey,$settings,&$profiles,&$acceptance,$freshBindings,$claims,$bindingFor): void {
    $registration->mode=$mode==='success'?'stillon':'300';$registration->calls=[];
    $GLOBALS['physical']=[];config([$accountKey=>$settings,'domains.provider_send_guard'=>null]);
    $transport=new AdmittedTransport($binding,static fn(bool $write)=>['api_key'=>'placeholder-api-key']);
    $wire=$transport->exchange();
    $GLOBALS['purchaseReply']=static function($command,$p)use($mode,$exchange,$registration,$binding,$transport):string {
        if($command==='registerDomain'){
            $op=Operation::where('operation_key',$GLOBALS['purchaseOperation'])->sole();
            same('sealed',($op->acquisitionAttempt()?->attempt() ?? [])['seal'],'Durable engine seal precedes physical handoff');
            expect($op->acquisitionAttempt()?->sealFunding() !== null,'Exact native funding sealed');
            same(false,$transport->reservation->unconsumed((int)$op->id),'Grant consumed immediately before physical send');
            same('https://www.namesilo.com/apibatch/registerDomain',strtok($GLOBALS['purchaseOptions'][CURLOPT_URL],'?'),'Fixed Live batch purchase route');
            foreach(['auto_renew','private','years'] as $key){if(isset($p[$key])){$p[$key]=(int)$p[$key];}}
            if($mode==='timeout'){throw new \RuntimeException('Synthetic lost response');}
        }
        return $exchange('https://ote.namesilo.com/apibatch',$command,$p,25000);
    };
    // Keep other cases focused on the purchase; use the daily ledger for the contact cap case.
    $profileExchange=static fn($origin,$command,$p,$timeout)=>$exchange('https://ote.namesilo.com/apibatch',$command,$p,$timeout);
    $makeEngine($binding,$profileExchange);
    if ($mode === 'daily-contact') {
        $contact = new AdmittedTransport($binding, static fn () => ['api_key'=>'placeholder-api-key']);
        $profiles = new \Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationProfiles($binding,
            new \Paymenter\Extensions\Servers\Domains\Registration\Execution\ProfileContactOperations(
                $binding, $claims, $clock, $contact->reservation, $contact->exchange()));
        $acceptance = new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance(
            $binding, true, true, 25, $profiles, catalogue: $GLOBALS['caps'] ?? null);
    }
    $protocol=new Registration($binding,$profiles,$wire);
    commerceReject(fn()=>$protocol->useReservation(new SendReservation($bindingFor(0),new NameSiloLiveReservationPolicy)));
    $protocol->useReservation($transport->reservation);
    commerceReject(fn()=>$protocol->useReservation($transport->reservation));
    $bridge=new \Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationBridge($binding,$features=new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures(registration:true),$acceptance,static function()use(&$engine){return $engine;},$protocol);
    $fresh=new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistrationPreflight($freshBindings,$features,$acceptance,$profiles);
    $engine=new \Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations($claims,$fresh,$bridge,$clock);
    if($mode==='unsent'){
        config(['domains.provider_send_guard'=>static function()use($registration):void {
            $op=Operation::where('operation_key',$GLOBALS['purchaseOperation'])->sole();
            if((($op->acquisitionAttempt()?->attempt() ?? [])['seal']??null)==='sealed'){throw new \RuntimeException('Synthetic local guard refusal');}
        }]);
    }
};
// A changed credential stops the availability read locally after staff release the order.
$prepare('released');
$op = $nsNew(placeholderComFixtureName('released-read-placeholder.com'));
$op->update(['state'=>'held', 'safe_code'=>'staff_review_required']);
$staff = staffUser(['admin.domains.view', 'admin.domains.manage', StaffOperationReview::permission('release')]);
(new StaffOperations($clock))->run($staff, $op->domain_id, $op->id, 'release',
    StaffOperationReview::ticket($staff->id, $op->domain_id, $op->id, 'release', StaffOperationReview::stamp($op, $op->domain), $clock), 'Resume registration');
$registration->driver = static fn () => new Driver(new Client($binding, 'old-placeholder-key', $checkoutTransport));
$refused = $runRegistration($op->fresh());
$registration->driver = null;
same(['registrar_read_failed', true, []], [$refused->safe_code,
    \Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::pending($refused), $GLOBALS['physical']],
    'A refused read after release retries automatically without sending the purchase');

foreach(['success','unsent','timeout','cap','daily','daily-spend','off','daily-contact','daily-availability'] as $mode){
    $prepare($mode);
    $name = placeholderComFixtureName('writer-'.$mode.'-placeholder.com');
    if ($mode === 'daily-availability') {
        $actor = staffUser(['admin.domains.fund']);
        ComplimentaryAccounts::set($user->id, $actor, true, 'Cover this registration', $clock);
        $cart = commerceCart($user);
        commerceAdd($cart, $nsProduct, $name);
        readyCheckout($cart, $admission);
        $op = Operation::whereHas('domain', fn ($query) => $query->where('domain', $name))->sole();
        same('complimentary', $op->funding_basis, 'The account funds this registration');
        ComplimentaryAccounts::set($user->id, $actor, false, 'Only cover this registration', $clock);
        $registration->driver = static fn () => new Driver(new Client($binding, 'placeholder-api-key', $checkoutTransport));
    } else {
        $op = $nsNew($name);
    }
    $GLOBALS['purchaseOperation']=$op->operation_key;
    $foreign=clone $op;$foreign->server_id+=1000;$entered=false;
    try{$protocol->withinReservation($foreign,static function()use(&$entered):void {$entered=true;});}catch(\Paymenter\Extensions\Servers\Domains\Operations\WriteHeld){}
    same(false,$entered,'Cross-account operation cannot enter the reservation scope');
    $before=$ledger->usage($binding);$money=$nativeMoney();
    if($mode==='cap'){config([$accountKey.'.daily_spend_limit_usd'=>'1.00']);}
    $dailyCall = in_array($mode, ['daily', 'daily-contact', 'daily-availability'], true);
    if ($dailyCall) { config([$accountKey.'.daily_call_cap' => max(1, $before['used'])]); }
    if($mode==='daily-spend'){config([$accountKey.'.daily_spend_limit_usd'=>bcdiv((string)$before['spend_micros'], '1000000', 2)]);}
    if($mode==='off'){config([$accountKey=>null]);} // The site list no longer names the account.
    if($mode==='unsent'){
        $op->update(['payload'=>['nameservers'=>['ns1.provider.example','ns2.provider.example']]+$op->payload+['privacy'=>false]]);
        $claim=$claims->claim((int)$op->id);expect($claim!==null,'Funded acquisition can claim before capacity deferral');
        $deferred=$claims->defer($claim[0]);
        same('queued',$deferred->state,'Capacity deferral permits retry');
        $deferrals=[$clock->now()->format(DATE_ATOM)];same($deferrals,($deferred->acquisitionAttempt()?->attempt() ?? [])['capacity_deferrals'],'Real deferral records timestamp history');
    }
    $result=$runRegistration($op);
    $registration->driver = null;
    if($mode==='off'){config([$accountKey=>$settings]);}
    $dailyHold = $dailyCall || $mode === 'daily-spend';
    if ($dailyHold) {
        $reason = $mode === 'daily-spend' ? 'daily_spend_limit' : 'daily_call_limit';
        same($reason, $result->safe_code, 'The daily ledger identifies the cap that blocked the unsent order');
        expect(\Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::pending($result), 'The existing timetable handles this order');
        $next = $clock->now()->modify('+15 minutes');
        $wait = AcquisitionResult::continuation($result);
        same($next->getTimestamp(), $wait->dueAt, 'Check a local cap again after fifteen minutes');
        same(0, $result->policy['balance_retry']['tries'], 'An unsent cap refusal uses no retry');
        expectDailyOrderWait($result);
        if ($mode === 'daily-contact') {
            same([], $GLOBALS['physical'], 'A capped contact reservation never enters the wire');
        }
    }
    $after=$ledger->usage($binding);$writes=count(array_filter($GLOBALS['physical'],static fn($c)=>$c==='registerDomain'));
    same($money,$nativeMoney(),'Execution preserves native invoices, payments, credits and jobs');
    if($mode==='success'){
        same('pending',$result->state,'Accepted purchase retained: '.$result->state.':'.($result->safe_code??'none').':'.implode(',',$GLOBALS['physical']).':'.implode(',',$registration->calls));same(1,$writes,'One physical purchase');
        same(['auto_renew'],array_keys(($result->acquisitionAttempt()?->attempt() ?? [])['corrections']),'Auto-renew needs separately authorized work');
        expect(!in_array('removeAutoRenewal',$GLOBALS['physical'],true),'Purchase grant never performs cleanup mutation');
    }elseif($mode==='unsent'){
        same(['held','acquisition_definitely_unsent'],[$result->state,$result->safe_code],'Local sealed refusal retains definitely-unsent result');
        same('sealed',($result->acquisitionAttempt()?->attempt() ?? [])['seal'],'Seal never reset for retry');same(0,$writes,'Local refusal has zero physical purchase');
        same($deferrals,($result->acquisitionAttempt()?->attempt() ?? [])['capacity_deferrals'],'Sealed local refusal retains capacity deferral');
        $result->refresh();
        RefundProof::requireUnsent($result, $result->domain);
        $restore = changeAcquisitionEvidence($result, 'claim', static function (array $evidence): array {
            $evidence['identity'] = str_repeat('0', 32);
            return $evidence;
        });
        try { commerceReject(fn () => RefundProof::requireUnsent($result->fresh(), $result->domain)); }
        finally { $restore(); }
        $staff=commerceUser();$role=Role::create(['name'=>'Acquisition refunds','permissions'=>['admin.domains.manage','admin.invoices.update']]);$staff->update(['role_id'=>$role->id]);
        $credit=static fn()=>PricingRule::minor((string)(Credit::where('user_id',$user->id)->where('currency_code','USD')->value('amount')??'0.00'));
        $beforeCredit=$credit();$token=$result->acquisitionAttemptFacts()->token;$refunds=new Refunds($clock);
        $reply=OperationAttempts::evidence($token->operationId,$token->attemptId,'reply');
        same(['amount'=>$result->amount,'currency'=>'USD'],$refunds->refundHeld($staff,(int)$result->id,'customer_cancelled'),'Deferred sealed definitely-unsent acquisition refunds');
        same($beforeCredit+PricingRule::minor($result->amount),$credit(),'Deferred acquisition credits the paid amount once');
        $archived=$result->fresh()->acquisitionAttemptFacts();
        expect($archived->token==$token && $archived->sealed() && $archived->released,'Closure retires the exact locally refused seal');
        same($reply,OperationAttempts::evidence($token->operationId,$token->attemptId,'reply'),'Closure preserves the original local refusal');
        same($deferrals,($result->fresh()->acquisitionAttempt()?->attempt() ?? [])['capacity_deferrals'],'Closure preserves the capacity deferral audit');
        same(null,$refunds->refundHeld($staff,(int)$result->id,'customer_cancelled'),'Repeated refund does not credit again');
        same($beforeCredit+PricingRule::minor($result->amount),$credit(),'Repeated refund preserves exact credit');
    }elseif($mode==='timeout'){
        same('uncertain',$result->state,'Lost response stays unknown');same(1,$writes,'No replay after lost response');
        commerceReject(fn()=>RefundProof::requireUnsent($result,$result->domain));
    }else{
        same('held',$result->state,'Unadmitted/capped purchase held');same(0,$writes,'No mutation when admission refuses');
        expect((($result->acquisitionAttempt()?->attempt() ?? [])['seal']??'absent')==='absent','Refusal precedes seal');
    }
    same($before['spend_micros']+$writes*6000000,$after['spend_micros'],'Each physical purchase retains its exact funded reservation');
    // Not $physical: at the top level that is the counter itself.
    $sentBefore=$GLOBALS['physical'];$spent=$after['spend_micros'];
    $engine->execute($result->id);
    same($sentBefore,$GLOBALS['physical'],'Retained operation cannot repeat a physical send');same($spent,$ledger->usage($binding)['spend_micros'],'Retry cannot reserve the purchase twice');
    config(['domains.provider_send_guard'=>null]);
    if ($mode === 'cap') {
        $staff = staffUser(['admin.domains.view', 'admin.domains.manage', 'admin.invoices.update', StaffOperationReview::permission('release')]);
        \Illuminate\Support\Facades\Auth::setUser($staff);
        same(['above_spend_limit', null, true, true], [$result->safe_code, AcquisitionResult::continuation($result)->lane,
            RequestOffers::relevant('release', $result), RequestOffers::relevant('refund', $result)],
            'A single order above the full daily allowance needs staff to release or refund it');
        $clock->instant = $clock->now()->modify('+15 minutes');
        config([$accountKey=>$settings]);
        $ticket = StaffOperationReview::ticket($staff->id, $result->domain_id, $result->id, 'release',
            StaffOperationReview::stamp($result, $result->domain), $clock);
        (new StaffOperations($clock))->run($staff, $result->domain_id, $result->id, 'release', $ticket, 'Daily spending limit raised');
        $engine->execute($result->id);
        $engine->execute($result->id);
        same([1, 1], [array_count_values($registration->calls)['contactAdd'] ?? 0, array_count_values($GLOBALS['physical'])['registerDomain'] ?? 0],
            'Release reuses the saved contact and sends the purchase once');
    }
    if ($dailyHold) {
        $clock->instant = $next->modify('-1 second');
        same(false, $claims->readmitBalance($result->id), 'The local check waits until it is due');
        $clock->instant = $next;
        if ($mode === 'daily-contact') {
            if ($claims->readmitBalance($result->id)) { $engine->execute($result->id); }
            $result->refresh();
            $next = $next->modify('+15 minutes');
            $wait = AcquisitionResult::continuation($result);
            same(['held', $reason, 0, $next->getTimestamp(), []],
                [$result->state, $result->safe_code, $result->policy['balance_retry']['tries'], $wait->dueAt, $GLOBALS['physical']],
                'Another full contact cap defers for fifteen minutes without a send or retry');
        }
        config([$accountKey=>$settings]);
        $clock->instant = $next;
        same(true, $claims->readmitBalance($result->id), 'Raising the limit before midnight lets the order resume when due');
        $resumed = $engine->execute($result->id);
        $engine->execute($result->id);
        same('pending', $resumed->state, 'The order proceeds after capacity is raised');
        same(0, $resumed->policy['balance_retry']['tries'], 'Waking a daily hold uses no retry');
        same($mode === 'daily-contact' ? ['contactAdd', 'registerDomain'] : ['registerDomain'],
            array_values(array_intersect($GLOBALS['physical'], ['contactAdd','registerDomain'])),
            'Only the admitted order and any needed contact were sent');
        if ($mode === 'daily-availability') {
            same(1, array_count_values($registration->calls)['contactAdd'] ?? 0, 'The retry reuses the contact created before the capped read');
        }
    }
    if($mode==='timeout'){
        // Staff check it from the page once the order history can list it: no worker is involved, and the read still says who it is for.
        config([$accountKey.'.evidence'=>['fingerprint'=>$binding->fingerprint,'site'=>'https://billing.example.com','confirmed_on'=>'2026-10-10','reference'=>'Synthetic reply 1',
            'sha256'=>str_repeat('a',64),'currency'=>'USD','complete_history'=>true,'portal_controls'=>array_fill_keys(['reject_invalid_contacts','restore_disabled','auto_replenishment_disabled'],true),
            'history'=>['registration'=>['timezone'=>'America/Los_Angeles','lag'=>600,'retention'=>86400]]]]);
        HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',600,86400,'namesilo_registration_v1'));
        $clock->instant=$clock->now()->modify('+119 minutes');
        app()->instance(OperationReconciliation::class,new OperationReconciliation($claims,new AccountBindings($checkoutRegistry),$clock));
        $GLOBALS['purchaseReply']=static fn($command,$p)=>$exchange('https://ote.namesilo.com/apibatch',$command,$p,25000);
        $staff=staffUser(['admin.domains.view','admin.domains.operations.recheck']);$op->refresh();
        $calls=static fn():int=>$ledger->dailyCalls($binding)['consumers']['Registration']??0;$counted=$calls();
        (new StaffOperations($clock))->run($staff,$op->domain_id,$op->id,'recheck',
            StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,'recheck',StaffOperationReview::stamp($op,$op->domain),$clock),'Check the purchase');
        $reads=count($GLOBALS['physical'])-count($sentBefore);
        expect($reads>0,'Check status reaches the registrar');same($reads,$calls()-$counted,'Its reads count as the registration’s');
    }
}
// A part payment never authorizes collecting the rest once selling is off, at any registrar.
$cart=commerceCart($user);commerceAdd($cart,$nsProduct,$partName=placeholderComFixtureName('ns-part-paid-placeholder.com'));commerceCheckout($user,$cart);
$part=\Paymenter\Extensions\Servers\Domains\Models\Domain::where('domain',$partName)->sole()->operations()->sole();
\App\Models\InvoiceTransaction::create(['invoice_id'=>$part->invoice_id,'amount'=>'0.01','fee'=>'0.00','status'=>'succeeded']);
$pay=new class($freshBindings,$clock) extends \Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck {use \OfferCommerceRoute;};$pay->fixtureOffers=$offers;
config([$accountKey=>null]);
same('unavailable',$pay->stop(\App\Models\Invoice::findOrFail($part->invoice_id))['why']??null,'An account off the site list stops the rest of a part payment');
echo "Dormant NameSilo acquisition reserves before seal; local unsent and lost responses retain distinct durable outcomes.\n";
$nativeSuccessful=true;
