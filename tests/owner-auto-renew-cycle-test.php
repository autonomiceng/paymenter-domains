<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native owner renewal preference scenarios.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';
use App\Helpers\ExtensionHelper;
use App\Enums\InvoiceTransactionStatus;
use App\Models\Invoice;
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions,StaffHoldingReview};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalCycles};
[$d,$binding]=$holder('owner-switch-placeholder.com');$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');
$save($d,false);
// A real native payment and synthetic registrar completion retain Off across the next cycle.
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');
// The independent catalogue facts must still be fresh when the paid renewal executes.
activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$fixturePorts);$observeRenewalCost($binding);
$invoice=$billing->invoice($d->id,$user);$op=Operation::where('invoice_id',$invoice->id)->sole();
same($invoice->id,$billing->invoice($d->id,$user)->id,'Duplicate request reuses manual debt');
ExtensionHelper::addPayment($invoice,null,$op->amount);same('paid',$invoice->fresh()->status,'Owner payment funds invoice');
$state->name=$d->domain;$state->price='8.00';$state->charge='8.00';
$clock->instant=new DateTimeImmutable('2027-10-18T11:59:00Z');Cache::flush();
same('pending',$runRenewal($op,$binding)->state,'Paid manual renewal executes with owner Off');
[$engine,$writer,$completion]=$compose($binding);
$originalExpiry = $state->expiry;
$state->expiry = $state->after;
same('succeeded',$completion->run($op->id)->state,'Manual renewal completes');
same(false,$d->fresh()->renewal_policy['owner_auto_renew'],'Payment does not turn auto-renew on');
$clock->instant=new DateTimeImmutable('2028-09-27T12:00:00Z');same(null,$billing->invoice($d->id),'Off persists across cycles');
$save($d,true);$next=$billing->invoice($d->id);expect($next->id!==$invoice->id,'On inside next billing window issues next debt');
same($next->id,$billing->invoice($d->id)->id,'Scheduled retry reuses next debt');
$state->expiry = $originalExpiry;
// Turning Auto-renew off beside an open renewal invoice. Each case runs alone, so one failure hides no other.
app()->instance(Clock::class,$clock);app()->instance(AccountBindings::class,$bindings);app()->instance(DomainBilling::class,$billing);
$daily=static function($domain)use($clock):void{
    fixtureScan('domain',(int)$domain->server_id,$domain->id-1);fixtureScan('operation',(int)$domain->server_id,(int)Operation::max('id'));
    (new RuntimeWork($clock,app(RuntimePorts::class)))->tick();
};
$renewals=static fn($domain)=>$domain->operations()->where('action','renew')->orderBy('id')->get();
$open=static fn($domain)=>Invoice::whereIn('id',$renewals($domain)->pluck('invoice_id'))->where('status','pending')->pluck('id')->all();
// The staff button: the same turn-off with the staff member's review.
$staffUser=staffUser([Staff::VIEW,'admin.domains.manage',StaffHoldingReview::permission('stop'),'admin.invoices.view','admin.invoices.update']);
$staffOff=static fn($domain)=>(new StaffHoldingReview($clock))->run($staffUser,$domain->id,'stop',StaffHoldingReview::ticket($staffUser->id,$domain->id,'stop',
    StaffHoldingReview::stamp(HoldingLocks::take($domain->fresh(),advisory:true)),$clock),'Customer asked by phone');
$stopped=static fn($domain)=>(bool)($domain->fresh()->renewal_policy['renewals_stopped']??false);
// Only the shared turn-off leaves this evidence.
$closedBy=static fn($op)=>[Invoice::find($op->invoice_id)->status,$op->fresh()->state,$op->fresh()->policy['unpaid_retirement']['reason']??null];
$ownerOn=static fn($domain)=>$domain->fresh()->renewal_policy['owner_auto_renew']??true;
$billed=static function(string $case)use($holder,$clock,$billing,$fixturePorts,$observeRenewalCost):array {
    Carbon\Carbon::setTestNow(null);[$domain,$binding]=$holder(placeholderComFixtureName('owner-off-'.$case.'-placeholder.com'));
    // Costs seen at one instant can't differ, so each case bills at its own.
    static $minute=0;$clock->instant=new DateTimeImmutable('2027-09-27T12:0'.++$minute.':00Z');
    activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$fixturePorts);$observeRenewalCost($binding);
    $invoice=$billing->invoice($domain->id);DB::table('invoices')->where('id',$invoice->id)->update(['number'=>'INV-'.$case]);$invoice->refresh();
    return [$domain,$binding,$invoice,Operation::where('invoice_id',$invoice->id)->sole()];
};
$failures=[];
foreach([
    'unpaid'=>static function()use($billed,$daily,$open,$ownerOn,$save,$billing,$renewals,$user,$clock,$preference):void {
        [$d,,$invoice,$op]=$billed('unpaid');
        foreach ([$invoice, $op] as $row) {
            $veto = $row;
            $row::updating(static function ($saving) use (&$veto) {
                if ($veto?->is($saving)) { $veto = null; return false; }
            });
            try { $preference->set($user, $d->id, false); $refused = false; }
            catch (DomainException) { $refused = true; }
            same([null,true,true,'pending','waiting'], [$veto,$refused,$ownerOn($d),$invoice->fresh()->status,$op->fresh()->state],
                'Off requires both invoice cancellation and request closure');
        }
        $save($d,false);same([false,'cancelled','rejected'],[$ownerOn($d),$invoice->fresh()->status,$op->fresh()->state],'Off cancels the open renewal');
        $daily($d);same([[],1],[$open($d),$renewals($d)->count()],'The daily run issues nothing while Off');
        $save($d,true);$daily($d);$daily($d);$fresh=$open($d);
        same([1,2,$op->expected_expires_at->format('Y-m-d')],[count($fresh),$renewals($d)->count(),$renewals($d)->last()->expected_expires_at->format('Y-m-d')],'domain.auto-renew: On issues one new invoice for the same term');
        $save($d,false);same([],$open($d),'Off cancels the new invoice too');
        // Ordered after Off, so it is the customer's own choice. Native rows follow the service clock here.
        Carbon\Carbon::setTestNow($clock->now()->modify('+1 minute'));$own=$billing->invoice($d->id,$user);$daily($d);
        same([[$own->id],false],[$open($d),$ownerOn($d)],'Renew now after Off stays payable');
    },
    'paid later'=>static function()use($billed,$daily,$ownerOn,$save,$state,$runRenewal,$compose,$clock):void {
        [$d,$binding,$invoice,$op]=$billed('paid-later');
        ExtensionHelper::addProcessingPayment($invoice,null,$op->amount,'0.00','owner-off-paid-later');
        $save($d,false);$daily($d);same([false,'pending'],[$ownerOn($d),$invoice->fresh()->status],'domain.auto-renew-paying: A processing payment keeps its invoice');
        ExtensionHelper::addPayment($invoice,null,$op->amount,'0.00','owner-off-paid-later');$daily($d);
        $state->name=$d->domain;$clock->instant=new DateTimeImmutable('2027-10-18T11:59:00Z');Cache::flush();
        same('pending',$runRenewal($op,$binding)->state,'The paid renewal is sent while Off');
        $state->expiry = $state->after;
        same(['succeeded','paid',false],[$compose($binding)[2]->run($op->id)->state,$invoice->fresh()->status,$ownerOn($d)],'domain.renewal-off: The domain renews and stays Off');
    },
    'fails later'=>static function()use($billed,$daily,$ownerOn,$save,$open,$renewals):void {
        [$d,,$invoice,$op]=$billed('fails-later');
        $payment=ExtensionHelper::addProcessingPayment($invoice,null,$op->amount,'0.00','owner-off-fails-later');
        $save($d,false);$daily($d);same('pending',$invoice->fresh()->status,'A processing payment keeps its invoice');
        $payment->update(['status'=>InvoiceTransactionStatus::Failed]);$daily($d);
        same([false,'cancelled','rejected',[],1],[$ownerOn($d),$invoice->fresh()->status,$op->fresh()->state,$open($d),$renewals($d)->count()],'The daily run closes it once the payment fails');
    },
    'staff'=>static function()use($billed,$save,$staffOff,$stopped,$closedBy,$daily):void {
        [$own,,,$ownOp]=$billed('customer-door');$save($own,false);
        [$d,,,$op]=$billed('staff-door');
        $staffOff($d);same([true,$closedBy($ownOp)],[$stopped($d),$closedBy($op)],'staff.auto-renew: The staff button closes the invoice as the customer switch does');
        [$d,,$invoice,$op]=$billed('staff-processing');
        $payment=ExtensionHelper::addProcessingPayment($invoice,null,$op->amount,'0.00','staff-off-fails-later');
        $staffOff($d);$daily($d);same([true,'pending'],[$stopped($d),$invoice->fresh()->status],'Staff Off keeps an invoice being paid');
        $payment->update(['status'=>InvoiceTransactionStatus::Failed]);$daily($d);same($closedBy($ownOp),$closedBy($op),'The daily run closes it once the payment fails');
    },
    'partly paid'=>static function()use($billed,$ownerOn,$controller,$req,$session,$staffOff,$stopped,$daily,$user):void {
        [$d,,$invoice]=$billed('partly-paid');ExtensionHelper::addPayment($invoice,null,'1.00',isCreditTransaction:true); // Account credit first, the card later.
        $session->forget('errors');$controller->save($req($d,['enabled'=>'0','confirmed'=>'1']),$d->id);
        same([true,'pending',RenewalCycles::OFF_REFUSED],[$ownerOn($d),$invoice->fresh()->status,$session->get('errors')?->first('auto-renew')],'Money on the invoice saves nothing and says so');$session->forget('errors');
        $refused=null;try{$staffOff($d);}catch(DomainException $e){$refused=$e->getMessage();}
        same([RenewalCycles::OFF_REFUSED,false],[$refused,$stopped($d)],'Staff get the same refusal');
        // What the staff confirm asks for: cancel the invoice, which returns its payment, then turn off.
        $credit=static fn():float=>(float)\App\Models\Credit::where('user_id',$user->id)->where('currency_code','USD')->value('amount');same(0.0,$credit(),'The credit is spent');
        DB::transaction(fn()=>$invoice->fresh()->update(['status'=>'cancelled']));$staffOff($d);$daily($d);same([true,1.0],[$stopped($d),$credit()],'Off works once the invoice is cancelled, and its payment is back');
    },
] as $case=>$run){
    try{$run();}catch(Throwable $e){$failures[$case]=$e->getMessage();}
}
same([],$failures,'Turning Auto-renew off beside an open invoice');
Carbon\Carbon::setTestNow(null);$clock->instant=new DateTimeImmutable('2028-09-27T12:00:00Z');
staffPanel();Auth::login(staffUser([Staff::VIEW]));$save($d,false);
$facts=DomainDecisions::for($d->fresh());same([['Off',true],false,'cancelled'],[[$facts['Renewal']['value'],$facts['Renewal']['ownerOff']],isset($facts['Open invoice']),$next->fresh()->status],'Staff sees owner Off and no invoice left to pay');
echo "Owner renewal payment, later cycle, turning off beside an open invoice and staff facts passed.\n";$nativeSuccessful=true;
