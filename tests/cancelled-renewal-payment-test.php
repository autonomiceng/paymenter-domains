<?php
// Native payment on a cancelled renewal is recorded, then returned as account credit; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
$reuseRenewalHolding = true;
require __DIR__.'/Support/renewal-execution.php';
use App\Models\{Credit,Gateway,InvoiceTransaction};
use App\Helpers\ExtensionHelper;
use Illuminate\Support\Facades\{DB,Event};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Operation};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\RenewalFunding;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\OwnerAutoRenew;
use Paymenter\Extensions\Servers\Domains\Contracts\DomainChanges;
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
$cash=static fn()=>PricingRule::minor((string)(Credit::where('user_id',$user->id)->where('currency_code','USD')->value('amount')??'0.00'));
$paid=[];Event::listen(\App\Events\Invoice\Paid::class,static function($event)use(&$paid):void {$paid[]=(int)$event->invoice->id;});
$send=static function($op,$binding)use($compose,$state):int {$before=$state->writes;[$engine,$writer]=$compose($binding);$engine->run($op->id,$writer);return $state->writes-$before;};
// Inside core's payment transaction Domains reads no customer row, so it cannot lock one.
$userReads=0;DB::listen(static function($q)use(&$userReads):void {
    if(!str_contains($q->sql,'from "users"')){return;}
    $calls=array_map(static fn($f)=>($f['class']??'').'::'.$f['function'],debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
    // Core's addPayment transaction, before its after-commit callbacks run.
    if(in_array('App\\Helpers\\ExtensionHelper::addPayment',$calls,true)&&!in_array('Illuminate\\Database\\DatabaseTransactionsManager::commit',$calls,true)&&DB::transactionLevel()>0){$userReads++;}
});

// A full receipt on a cancelled renewal: recorded, the invoice stays cancelled, credited once after commit.
[$op,$d,$b,$bill]=$makeRenewal(placeholderComFixtureName('cancelled-renewal-payment-placeholder.com'),false);
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');DB::transaction(fn()=>$bill->update(['status'=>'cancelled']));
$before=$cash();$reads=$userReads;
ExtensionHelper::addPayment($bill,null,$op->amount,'0.00','cancelled-full');
same($reads,$userReads,'The payment transaction takes no customer lock for a cancelled renewal');
same('succeeded',$bill->transactions()->where('amount','>',0)->sole()->status->value,'The payment is recorded');
same('cancelled',$bill->fresh()->status,'The cancelled renewal invoice stays cancelled');
same([],$paid,'Paid never fires for a cancelled renewal invoice');
same('rejected',$op->fresh()->state,'The renewal closes unsent after commit');
same($before+PricingRule::minor($op->amount),$cash(),'The payment returns once as account credit');
ExtensionHelper::addPayment($bill->fresh(),null,$op->amount,'0.00','cancelled-full');
(new Refunds($clock))->creditRenewalReceipts((int)$bill->id);
same(2,$bill->transactions()->count(),'A gateway replay keeps one receipt');
same($before+PricingRule::minor($op->amount),$cash(),'A replay and a second pass credit nothing more');
same(0,$send($op,$b),'A cancelled renewal sends nothing');
same('2027-10-18',$d->fresh()->provider_expires_at->format('Y-m-d'),'A cancelled renewal keeps its expiry');

// Processing then settled parts: the invoice stays cancelled and the refund sweep returns each settled part once;
// none revives the renewal.
[$partial,$pd,$pb,$pi]=$makeRenewal(placeholderComFixtureName('cancelled-partial-payment-placeholder.com'),false);
DB::transaction(fn()=>$pi->update(['status'=>'cancelled']));$before=$cash();
ExtensionHelper::addProcessingPayment($pi,null,'1.00','0.00','cancelled-partial');
same('rejected',$partial->fresh()->state,'A processing receipt closes the cancelled renewal');
same($before,$cash(),'Processing money is not credited yet');
ExtensionHelper::addPayment($pi,null,'1.00','0.00','cancelled-partial');
ExtensionHelper::addPayment($pi,null,PricingRule::decimal(PricingRule::minor($partial->amount)-100),'0.00','cancelled-rest');
ExtensionHelper::addPayment($pi,null,'1.00','0.00','cancelled-partial');
same(4,$pi->transactions()->count(),'A gateway replay keeps the two actual receipts');
refundTurn();refundTurn();
same(['cancelled','rejected',$before+PricingRule::minor($partial->amount)],[$pi->fresh()->status,$partial->fresh()->state,$cash()],'Settled parts on the closed renewal return once');
same(0,$send($partial,$pb),'Partial settlement never sends a cancelled renewal');

// A still-pending invoice remains payable through the same native path.
[$normal,$nd,$nb,$ni]=$makeRenewal(placeholderComFixtureName('pending-normal-payment-placeholder.com'),false);
$paid=[];$reads=$userReads;ExtensionHelper::addPayment($ni,null,$normal->amount,'0.00','normal-renewal');
same($reads,$userReads,'An ordinary renewal receipt takes no customer lock in the payment transaction');
same(['paid',[(int)$ni->id]],[$ni->fresh()->status,$paid],'An ordinary renewal invoice still becomes Paid');
same(1,$send($normal,$nb),'A pending invoice payment still sends one renewal');

// A processing callback that settles after cancellation keeps the real gateway result and returns only settled money.
require __DIR__.'/Support/reminder-mail.php';
foreach(['succeeded','failed'] as $settles){
    [$processing,$xd,$xb,$xi]=$makeRenewal(placeholderComFixtureName('cancelled-processing-'.$settles.'-placeholder.com'),false);
    ExtensionHelper::addProcessingPayment($xi,null,$processing->amount,'0.00','processing-before-cancel-'.$settles);
    DB::transaction(fn()=>$xi->refresh()->update(['status'=>'cancelled']));$beforeCredit=$cash();
    if($settles==='succeeded'){ExtensionHelper::addPayment($xi,null,$processing->amount,'0.00','processing-before-cancel-'.$settles);}
    else{$xi->transactions()->where('amount','>',0)->sole()->update(['status'=>'failed']);}
    // A failed callback moved no money: the renewal stays unpaid on its cancelled invoice for the normal unpaid retirement.
    if($settles==='succeeded'){same(['state'=>'rejected','safe_code'=>'renewal_funds_expired'],$processing->fresh()->only(['state','safe_code']),'The callback keeps its real result and the renewal stays closed');}
    else{StoredWait::unpaid($processing,'cancelled')->check('The callback keeps its real result and the renewal stays closed');}
    same([$settles,'cancelled'],[$xi->transactions()->where('amount','>',0)->sole()->status->value,$xi->fresh()->status],'The callback keeps its real result and the renewal stays closed');
    same(0,$send($processing,$xb),'A processing callback cannot send the cancelled renewal');
    (new Refunds($clock))->creditRejected($processing->id);
    same($beforeCredit+($settles==='succeeded'?PricingRule::minor($processing->amount):0),$cash(),'Only settled money returns, once');
    if($settles==='succeeded'){
        $notices=new \Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders($clock,$renewBindings);
        expect($notices->remind($xd->id),'A settled cancelled receipt sends the return notice');
        same(false,$notices->remind($xd->id),'The return notice sends once');
        same('domains_domain_order_refunded',\Illuminate\Support\Facades\Mail::queued(\Paymenter\Extensions\Servers\Domains\Mail\DomainNotice::class)->last()->emailTemplate->key,'A closed renewal uses the return notice');
    }
}

// A missed or failed after-commit handler: the payment is recorded, the invoice stays cancelled, nothing is sent, and
// the scheduled sweep returns the money exactly once.
foreach(['failed','missed'] as $case){
    [$late,$ld,$lb,$li]=$makeRenewal(placeholderComFixtureName('cancelled-handler-'.$case.'-placeholder.com'),false);
    DB::transaction(fn()=>$li->update(['status'=>'cancelled']));$before=$cash();
    if($case==='failed'){$abort=true;DB::listen(static function($q)use(&$abort):void {if($abort&&str_contains($q->sql,'from "users"')&&in_array('creditRenewalReceipts',array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),'function'),true)){$abort=false;throw new \Illuminate\Database\DeadlockException('Deadlock found when trying to get lock; try restarting transaction');}});}
    else{app()->bind(Refunds::class,static fn()=>throw new RuntimeException('Synthetic lost worker'));}
    ExtensionHelper::addPayment($li,null,$late->amount,'0.00','handler-'.$case);
    app()->offsetUnset(Refunds::class);$abort=false;
    StoredWait::lateReceipt($late)->check('The receipt is recorded and the invoice stays cancelled: '.$case);same(['succeeded','cancelled',$before],[$li->transactions()->sole()->status->value,$li->fresh()->status,$cash()],'The receipt is recorded and the invoice stays cancelled: '.$case);
    same(0,$send($late,$lb),'A missed handler sends nothing: '.$case);
    $refunds=new Refunds($clock);$account=Account::where('server_id',$late->server_id)->sole();
    $refunds->creditRetired($account);$refunds->creditRetired($account);
    same(['rejected',$before+PricingRule::minor($late->amount)],[$late->fresh()->state,$cash()],'The sweep credits the payment exactly once: '.$case);
    same(0,$send($late,$lb),'The swept renewal sends nothing: '.$case);
}

// Early replacement uses the first locked observation of cancellation and the current settlement.
require __DIR__.'/Support/money-receipt.php';
class ClearanceReceiptGateway extends MoneyReceiptGateway {
    public static bool $scopeUnavailable=false;
    public function withReceiptScope(int $owner,callable $callback):mixed {
        if(self::$scopeUnavailable){throw new RuntimeException('Synthetic unavailable owner scope');}
        return parent::withReceiptScope($owner,$callback);
    }
}
class_alias(ClearanceReceiptGateway::class,'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic receipt ledger','type'=>'gateway','enabled'=>true]);
require_once dirname(__DIR__).'/Domains/routes/owned.php';
require_once dirname(__DIR__).'/Domains/routes/web.php';
app('router')->getRoutes()->refreshNameLookups();
$owned = new OwnedDomains($clock, new OwnerPorts, billing: $billing);
$replacementFailures = [];
foreach (['after-cancel', 'before-cancel', 'late-observation', 'full-after-closure', 'processing-before-cancel'] as $case) {
    $earlyTime = new DateTimeImmutable('2027-09-26T12:00:00Z');
    [$early, $holding, $binding, $original] = $makeRenewal(
        placeholderComFixtureName('cancelled-early-'.$case.'-placeholder.com'),
        false, 1, false, static function () use ($clock, $earlyTime): void { $clock->instant = $earlyTime; }
    );
    $clock->instant = $earlyTime;
    $before = $cash();
    $reference = 'early-cancel-'.$case;
    $amount = $case === 'full-after-closure' ? $early->amount : '1.00';
    if ($case === 'before-cancel') {
        $receipt = ExtensionHelper::addPayment($original, 'AeStripe', '1.00', '0.00', $reference);
        same('pending', $original->fresh()->status, 'The partial payment precedes cancellation');
    }
    if ($case === 'processing-before-cancel') {
        $receipt = ExtensionHelper::addProcessingPayment($original, null, $amount, '0.00', $reference);
    }
    DB::transaction(fn()=>$original->refresh()->update(['status' => 'cancelled']));
    if ($case === 'after-cancel') {
        $receipt = ExtensionHelper::addPayment($original, null, '1.00', '0.00', $reference);
    } elseif ($case === 'late-observation') {
        $receipt = InvoiceTransaction::withoutEvents(
            static fn () => ExtensionHelper::addPayment($original, null, '1.00', '0.00', $reference)
        );
        $clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z');
    } elseif ($case === 'full-after-closure') {
        $receipt = ExtensionHelper::addProcessingPayment($original, null, $amount, '0.00', $reference);
    }
    $sweep = new Refunds($clock);
    $account = Account::where('server_id', $early->server_id)->sole();
    if ($case === 'before-cancel') {
        MoneyReceiptGateway::automatic($original, $reference, 100, 'pending');
        $sweep->creditRetired($account);
        commerceReject(fn () => $billing->renewalChoices($holding));
        commerceReject(fn () => $billing->invoice($holding->id, $user));
        same(1, $holding->operations()->where('action', 'renew')->count(), 'A reservation cannot issue a replacement');
        $clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z');
        MoneyReceiptGateway::complete($original, $reference.':excess');
    }
    if (in_array($case, ['full-after-closure', 'processing-before-cancel'], true)) {
        $sweep->creditRetired($account);
        commerceReject(fn () => $billing->invoice($holding->id, $user));
        same($before, $cash(), 'Processing payment neither funds a replacement nor creates credit');
        $clock->instant = new DateTimeImmutable('2027-09-27T12:00:00Z');
        ExtensionHelper::addPayment($original, null, $amount, '0.00', $reference);
    }
    $sweep->creditRetired($account);
    $sweep->creditRetired($account);
    $closed = $early->fresh(); $closedRecord = renewalRecord($closed);
    $terminal = [
        $original->fresh()->status, $closed->state, \Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt::of($closed)->terminal()['evidence']['transactions'],
    ];
    if ($terminal !== ['cancelled', 'rejected', [(int) $receipt->id]]) {
        $replacementFailures[$case] = 'Closure lost its cancellation or payment identity: '.json_encode($terminal);
        continue;
    }
    same($before + ($case === 'before-cancel' ? 0 : PricingRule::minor($amount)), $cash(), 'Settlement returns the receipt once: '.$case);
    if ($case === 'late-observation') {
        commerceReject(fn () => $billing->renewalChoices($holding));
        commerceReject(fn () => $billing->invoice($holding->id, $user));
        commerceReject(fn () => $billing->invoice($holding->id));
        continue;
    }
    $stored = MoneyFacts::stored($closed);
    foreach ([['unknown-record', null], $case === 'before-cancel' ? null : ['late-credit-owner', 99999999]] as $index => $fault) {
        if ($index === 1 && $case === 'before-cancel') { MoneyReceiptGateway::$returns[$reference.':excess']['state'] = 'unknown'; }
        MoneyFacts::restore($closed, $stored);
        if ($fault) { MoneyFacts::forge($closed, ...$fault); }
        commerceReject(fn () => $billing->renewalChoices($holding));
        commerceReject(fn () => $billing->invoice($holding->id, $user));
        if ($index === 1 && $case === 'before-cancel') { MoneyReceiptGateway::$returns[$reference.':excess']['state'] = 'refunded'; }
    }
    MoneyFacts::restore($closed, $stored);
    try {
        expect(in_array(1, $billing->renewalChoices($holding)['terms'], true), 'Settled early closure offers renewal');
        expect(isset($owned->present($holding->fresh())->renewNow['url']), 'The owner can request the fresh invoice');
        $replacement = $billing->invoice($holding->id, $case === 'after-cancel' ? $user : null);
        same($replacement->id, $billing->invoice($holding->id, $user)->id, 'Replay keeps one replacement invoice');
        same(2, $holding->operations()->where('action', 'renew')->count(), 'Exactly one new renewal request');
        same($closedRecord, renewalRecord($early), 'Issuance preserves the closed request');
        ExtensionHelper::addPayment($replacement, null, $replacement->total);
        DB::transaction(function () use ($replacement, $holding): void {
            $locks = HoldingLocks::take($holding);
            RenewalFunding::requireCurrent($locks['operations']->firstWhere('invoice_id', $replacement->id), $locks);
        });
    } catch (DomainException $e) {
        $replacementFailures[$case] = $e->getMessage();
    }
}
same([], $replacementFailures, 'Settled early replacements: '.json_encode($replacementFailures));

// AE can hold a payment with no native row yet. Turning off Auto-renew, expiry, early close and a receipt close wait until AE cancels
// it, and each write and replacement rechecks under AE's owner scope. Other invoices are never cancelled.
MoneyReceiptGateway::$cancelledInvoices=[];MoneyReceiptGateway::$openChecks=[];$closing=[];
\Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
foreach(['off'=>'2027-09-27T12:00:00Z','expire'=>'2027-10-18T11:59:00Z','early'=>'2027-09-26T12:00:00Z'] as $path=>$time){
    [$open,$od,,$oi]=$makeRenewal(placeholderComFixtureName('clearance-'.$path.'-placeholder.com'),false,1,false,
        $path==='early'?static function()use($clock,$time):void{$clock->instant=new DateTimeImmutable($time);}:null);
    $clock->instant=new DateTimeImmutable($time);$closing[]=(int)$oi->id;
    if($path==='early'){DB::transaction(fn()=>$oi->refresh()->update(['status'=>'cancelled']));}
    $run=match($path){
        'expire'=>static fn()=>$cycles->expireUnpaid($od->id),'early'=>static fn()=>$cycles->closeEarlyUnpaid($od->id),
        'off'=>static function()use($clock,$user,$od):void{try{(new OwnerAutoRenew($clock))->set($user,$od->id,false);}catch(DomainException){}}};
    $seen=static fn()=>serialize([$open->fresh()->getRawOriginal(),$oi->fresh()->status,$od->fresh()->renewal_policy]);
    if ($path === 'off') {
        app()->instance(\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling::class, $billing);
        $renew = DomainChanges::RenewNow;
        $reuse = static fn() => $renew->preview($user, $user->id, $od->id, ['years'=>1]);
        $bill = $reuse();
        same($oi->id, $bill['change']['invoice_id'], 'The unpaid invoice is available before the payment starts');
        $checked = DomainChanges::AutoRenew;
        $preview = static fn() => $checked->preview($user, $user->id, $od->id, ['enabled'=>false]);
        $before = $seen();
        $review = $preview();
        MoneyReceiptGateway::$openPayments[$oi->id] = 'cancellable';
        $ref = bin2hex(random_bytes(32));
        $join = $renew->submit($user, $user->id, $od->id, $ref, $bill['token']);
        same('refused', $join['state'], 'An unposted payment blocks an earlier approval');
        same(['payment_open','domain_page','payment_open','no_request'], [$join['reason'],$join['next'],$reuse()['reason'],
            $renew->status($user, $user->id, $od->id, $ref)['reason']], 'An unposted payment prevents reuse and leaves no receipt');
        $result = $checked->submit($user, $user->id, $od->id, $ref, $review['token']);
        same(['payment_open','domain_page','payment_open'], [$result['reason'],$result['next'],$preview()['reason']],
            'An open payment blocks both the offer and a previously approved cancellation');
        same([[], 'cancellable', $before], [MoneyReceiptGateway::$cancelledInvoices, MoneyReceiptGateway::$openPayments[$oi->id], $seen()],
            'Checked Off never asks the gateway to cancel a payment');
        same('no_request', $checked->status($user, $user->id, $od->id, $ref)['reason'], 'No switch event for the refused approval');
    }
    MoneyReceiptGateway::$openPayments[$oi->id]='kept';$before=$seen();$run();
    same($before,$seen(),'An open AE payment with no native row blocks the close: '.$path);
    MoneyReceiptGateway::$openPayments[$oi->id]='cancellable';$run();
    same(['cancelled','rejected',$path!=='off'],[$oi->fresh()->status,$open->fresh()->state,$od->fresh()->renewal_policy['owner_auto_renew']??true],'Once AE cancels it the close proceeds: '.$path);
    if ($path === 'off') {
        $replacement = static fn() => $renew->preview($user, $user->id, $od->id, ['years'=>1]);
        $plan = $replacement();
        same('preview', $plan['state'], 'The retired invoice can be replaced before a payment appears');
        $sent = MoneyReceiptGateway::$cancelledInvoices;
        $before = $seen();
        MoneyReceiptGateway::$openPayments[$oi->id] = 'cancellable';
        $reply = $renew->submit($user, $user->id, $od->id, $ref, $plan['token']);
        same(['payment_open','payment_open','no_request'], [$reply['reason'],$replacement()['reason'],
            $renew->status($user, $user->id, $od->id, $ref)['reason']], 'Renew now refuses a replacement that needs a cancellation');
        same([$sent,'cancellable',$before,1], [MoneyReceiptGateway::$cancelledInvoices, MoneyReceiptGateway::$openPayments[$oi->id],
            $seen(),$od->operations()->where('action','renew')->count()], 'No cancellation, repair or replacement on refusal');
        unset(MoneyReceiptGateway::$openPayments[$oi->id]);

        $manual = $renew->submit($user, $user->id, $od->id, bin2hex(random_bytes(32)), $plan['token']);
        same('confirmed', $manual['state'], 'The owner can order a manual renewal while Auto-renew is off');
        $enable = static fn () => $checked->preview($user, $user->id, $od->id, ['enabled'=>true]);
        same('preview', $enable()['state'], 'An older gateway can clear an invoice with no open payment');
        MoneyReceiptGateway::$openPayments[$manual['invoice_id']] = 'kept';
        $review = $enable();
        same(['refused','payment_unavailable','domain_page',false,$sent], [$review['state'],$review['reason'] ?? null,
            $review['next'] ?? null,isset($review['token']),MoneyReceiptGateway::$cancelledInvoices],
            'An older gateway with an open payment cannot offer an approval that treats it as unpaid');
        unset(MoneyReceiptGateway::$openPayments[$manual['invoice_id']]);
    }
}
// A returned receipt closes early debt only after AE cancels its other payment, and a replacement only then.
$earlyTime=new DateTimeImmutable('2027-09-26T12:00:00Z');
[$early,$holding,,$original]=$makeRenewal(placeholderComFixtureName('clearance-race-placeholder.com'),false,1,false,static function()use($clock,$earlyTime):void{$clock->instant=$earlyTime;});
$clock->instant=$earlyTime;$closing[]=(int)$original->id;$sweep=new Refunds($clock);$account=Account::where('server_id',$early->server_id)->sole();
MoneyReceiptGateway::$openPayments[$original->id]='kept';DB::transaction(fn()=>$original->refresh()->update(['status'=>'cancelled']));$before=$cash();
ExtensionHelper::addPayment($original,null,'1.00','0.00','clearance-race');$sweep->creditRetired($account);
StoredWait::unpaid($early,'cancelled')->check('An open AE payment keeps the receipt close waiting');same([$before,'cancelled'],[$cash(),$original->fresh()->status],'An open AE payment keeps the receipt close waiting');
MoneyReceiptGateway::$openPayments[$original->id]='cancellable';$sweep->creditRetired($account);
same(['rejected',$before+100],[$early->fresh()->state,$cash()],'Once AE cancels it the receipt closes and returns once');
// Until its replacement is issued nothing covers this term, so with requests off every place says Paused.
require_once __DIR__.'/Support/staff-panel.php';staffPanel();
$viewer=staffUser([\Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW]);
$renews=static function()use($holding,$user,$viewer,$clock):array{
    $list=(new \Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries)->one($user,(int)$holding->id,$clock->now()->getTimestamp());
    $page=(new OwnedDomains($clock,new OwnerPorts))->present($holding->fresh());\Illuminate\Support\Facades\Auth::setUser($viewer);
    $staff=\Livewire\Livewire::actingAs($viewer)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains::class)->searchTable($holding->domain)->instance();
    return [$list->renewalPaused?'Paused':'On',$page->renewalPaused?'Paused':'On',\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($holding->fresh())['Renewal']['value'],
        $staff->getTable()->getColumn('auto_renew')->record($staff->getTableRecords()->firstWhere('id',$holding->id))->getState()];
};
foreach([[false,'Paused'],[true,'On']] as [$requests,$word]){Account::whereKey($account->id)->update(['processing_enabled'=>$requests]);
    same(array_fill(0,4,$word),$renews(),'A returned renewal without its replacement, requests '.($requests?'on':'off').': every place agrees');}
// A still-payable renewal can start another payment between cancellation and the locked replay.
[$race,$raceDomain,,$raceInvoice]=$makeRenewal(placeholderComFixtureName('clearance-pending-race-placeholder.com'),false);
$closing[]=(int)$raceInvoice->id;MoneyReceiptGateway::$openPayments[$raceInvoice->id]='cancellable';
MoneyReceiptGateway::$afterCancel=static function(int $id):void{MoneyReceiptGateway::$openPayments[$id]='kept';};$checks=count(MoneyReceiptGateway::$openChecks);
commerceReject(fn()=>MoneyFacts::retireUnpaid($race, $clock));
StoredWait::unpaid($race,'pending')->check('A new open payment prevents retirement on replay');same('pending',$raceInvoice->fresh()->status,'A new open payment prevents retirement on replay');
expect(in_array([(int)$raceInvoice->id,1,(int)$user->id],array_slice(MoneyReceiptGateway::$openChecks,$checks),true),'The retirement rechecks the invoice under the owner scope');
unset(MoneyReceiptGateway::$openPayments[$raceInvoice->id]);MoneyFacts::retireUnpaid($race, $clock);
$clock->instant=$earlyTime;$billing->invoice($holding->id,$user);
same(2,$holding->operations()->where('action','renew')->count(),'The cleared debt gets one replacement');
// A long operation history must not impose the advisory page limit on the actual writer.
[$long,$longDomain,,$longInvoice]=$makeRenewal(placeholderComFixtureName('clearance-history-placeholder.com'),false);
$row=$long->getRawOriginal();unset($row['id']);
for($i=0;$i<101;$i++){
    DB::table('domains_operations')->insert([...$row,'operation_key'=>'fixture-history:'.$long->id.':'.$i,
        'invoice_id'=>null,'invoice_item_id'=>null,'action'=>'contacts','state'=>'succeeded']);
}
MoneyFacts::retireUnpaid($long, $clock);
same(['cancelled','rejected'],[$longInvoice->fresh()->status,$long->fresh()->state],'Retirement reads the full history and needs no cancellation when nothing is open');
[$payable,,,$payableInvoice]=$makeRenewal(placeholderComFixtureName('clearance-payable-placeholder.com'),false);
ExtensionHelper::addPayment($payableInvoice,null,$payable->amount,'0.00','clearance-payable');
same($closing,array_values(array_unique(MoneyReceiptGateway::$cancelledInvoices)),'AE cancels payments only on debt being closed or replaced');
same([],array_filter(MoneyReceiptGateway::$openChecks,static fn($c)=>$c[1]!==1||$c[2]!==(int)$user->id),'Every recheck runs inside the owner scope at the HoldingLocks level');

// An unreadable AE scope is not clearance, but returning an existing invoice is not a replacement.
[$unreadable,$ud,,$ui]=$makeRenewal(placeholderComFixtureName('clearance-unreadable-placeholder.com'),false);
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');$cancelledBefore=MoneyReceiptGateway::$cancelledInvoices;
ClearanceReceiptGateway::$scopeUnavailable=true;
try{
    same($ui->id,$billing->invoice($ud->id,$user)->id,'Existing debt needs no clearance');
    refusedWait(StoredWait::unpaid($unreadable,'pending'),fn()=>MoneyFacts::retireUnpaid($unreadable, $clock),fn()=>MoneyReceiptGateway::$cancelledInvoices,'Unreadable owner scope cannot retire debt or cancel payments');same(['pending',$cancelledBefore],[$ui->fresh()->status,MoneyReceiptGateway::$cancelledInvoices],'Unreadable owner scope cannot retire debt or cancel payments');
}finally{ClearanceReceiptGateway::$scopeUnavailable=false;}

// Rejected receipt rerouting must not close the target invoice as a side effect.
[$target,$td,$tb,$ti]=$makeRenewal(placeholderComFixtureName('cancelled-payment-rerouting-placeholder.com'),false);
DB::transaction(fn()=>$ti->update(['status'=>'cancelled']));$routed=$ni->transactions()->sole();$routed->invoice_id=$ti->id;
commerceReject(fn()=>$routed->save());
StoredWait::unpaid($target,'cancelled')->check('Immutable routing refuses the move');same('cancelled',$ti->fresh()->status,'Immutable routing refuses the move');
same(0,$ti->transactions()->count(),'Receipt rerouting adds no payment to the target invoice');
echo "A cancelled renewal payment is recorded and returned once as account credit.\n";$nativeSuccessful=true;
