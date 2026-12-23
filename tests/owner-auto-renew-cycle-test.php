<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native owner renewal preference scenarios.
declare(strict_types=1);
require __DIR__.'/Support/owner-auto-renew.php';
use App\Helpers\ExtensionHelper;
use App\Enums\InvoiceTransactionStatus;
use App\Models\{Invoice,ServiceCancellation};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions,StaffHoldingReview};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\HoldingActions;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\{OwnedDomainController,OwnerAutoRenewController};
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Models\{Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaries;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Presentation\{Missing,StaffTime};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{RuntimeIneligible, RuntimeReason, RuntimeWork};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, OwnerAutoRenew, RenewalCycles, RenewalStop};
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
same('succeeded',$completion->run($op->id)->state,'Manual renewal completes');
same(false,$d->fresh()->renewal_policy['owner_auto_renew'],'Payment does not turn auto-renew on');
$clock->instant=new DateTimeImmutable('2028-09-27T12:00:00Z');same(null,$billing->invoice($d->id),'Off persists across cycles');
$save($d,true);$next=$billing->invoice($d->id);expect($next->id!==$invoice->id,'On inside next billing window issues next debt');
same($next->id,$billing->invoice($d->id)->id,'Scheduled retry reuses next debt');
// Turning Auto-renew off beside an open renewal invoice. Each case runs alone, so one failure hides no other.
app()->instance(Clock::class,$clock);app()->instance(AccountBindings::class,$bindings);app()->instance(DomainBilling::class,$billing);
$daily=static function($domain)use($clock):void{
    fixtureScan('domain',(int)$domain->server_id,$domain->id-1);fixtureScan('operation',(int)$domain->server_id,(int)Operation::max('id'));
    (new RuntimeWork($clock,app(RuntimePorts::class)))->tick();
};
$renewals=static fn($domain)=>$domain->operations()->where('action','renew')->orderBy('id')->get();
$open=static fn($domain)=>Invoice::whereIn('id',$renewals($domain)->pluck('invoice_id'))->where('status','pending')->pluck('id')->all();
// What the dialog says Off does, and which of the invoice and the two last days it names.
$asks=static function($domain,$invoice)use($owners,$page):array {
    $text=(string)storefrontDom($page($domain))->query('//form[@id="form-auto-renew"]//dialog/p')->item(0)?->textContent;
    return [$owners->present($domain->fresh())->autoRenew['invoice']??null,...array_map(static fn($fact)=>str_contains($text,$fact),[$invoice->number,StaffTime::day('2027-10-18'),StaffTime::day('2028-10-18')])];
};
// The staff button: its confirm, then the same turn-off with the staff member's review.
$staffUser=staffUser([Staff::VIEW,'admin.domains.manage',StaffHoldingReview::permission('stop'),'admin.invoices.view','admin.invoices.update']);
$staffAsks=static function($domain)use($staffUser,$user):array {
    Auth::setUser($staffUser);$stop=collect(HoldingActions::make($domain->fresh()))->first(fn($a)=>$a->getName()==='stop');
    $said=$stop->getModalDescription();$offered=$stop->getModalSubmitAction()!==null;Auth::setUser($user);
    return [$said instanceof \Illuminate\Contracts\Support\Htmlable?$said->toHtml():$said,$offered];
};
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
    'unpaid'=>static function()use($billed,$daily,$open,$asks,$ownerOn,$save,$billing,$renewals,$user,$clock):void {
        [$d,,$invoice,$op]=$billed('unpaid');
        same(['cancel',true,true,false],$asks($d,$invoice),'The dialog names the invoice it cancels');
        $save($d,false);same([false,'cancelled','rejected'],[$ownerOn($d),$invoice->fresh()->status,$op->fresh()->state],'Off cancels the open renewal');
        $daily($d);same([[],1],[$open($d),$renewals($d)->count()],'The daily run issues nothing while Off');
        $save($d,true);same([null,false,true,false],$asks($d,$invoice),'With no open invoice the dialog names none');
        $daily($d);$daily($d);$fresh=$open($d);
        same([1,2,$op->expected_expires_at->format('Y-m-d')],[count($fresh),$renewals($d)->count(),$renewals($d)->last()->expected_expires_at->format('Y-m-d')],'On issues one new invoice for the same term');
        $save($d,false);same([],$open($d),'Off cancels the new invoice too');
        // Ordered after Off, so it is the customer's own choice. Native rows follow the service clock here.
        Carbon\Carbon::setTestNow($clock->now()->modify('+1 minute'));$own=$billing->invoice($d->id,$user);$daily($d);
        same([[$own->id],false],[$open($d),$ownerOn($d)],'Renew now after Off stays payable');
    },
    'paid later'=>static function()use($billed,$daily,$asks,$ownerOn,$save,$state,$runRenewal,$compose,$clock):void {
        [$d,$binding,$invoice,$op]=$billed('paid-later');
        ExtensionHelper::addProcessingPayment($invoice,null,$op->amount,'0.00','owner-off-paid-later');
        same(['keep',true,false,true],$asks($d,$invoice),'The dialog names the invoice and the new date');
        $save($d,false);$daily($d);same([false,'pending'],[$ownerOn($d),$invoice->fresh()->status],'A processing payment keeps its invoice');
        ExtensionHelper::addPayment($invoice,null,$op->amount,'0.00','owner-off-paid-later');$daily($d);
        $state->name=$d->domain;$clock->instant=new DateTimeImmutable('2027-10-18T11:59:00Z');Cache::flush();
        same('pending',$runRenewal($op,$binding)->state,'The paid renewal is sent while Off');
        same(['succeeded','paid',false],[$compose($binding)[2]->run($op->id)->state,$invoice->fresh()->status,$ownerOn($d)],'The domain renews and stays Off');
    },
    'fails later'=>static function()use($billed,$daily,$ownerOn,$save,$open,$renewals):void {
        [$d,,$invoice,$op]=$billed('fails-later');
        $payment=ExtensionHelper::addProcessingPayment($invoice,null,$op->amount,'0.00','owner-off-fails-later');
        $save($d,false);$daily($d);same('pending',$invoice->fresh()->status,'A processing payment keeps its invoice');
        $payment->update(['status'=>InvoiceTransactionStatus::Failed]);$daily($d);
        same([false,'cancelled','rejected',[],1],[$ownerOn($d),$invoice->fresh()->status,$op->fresh()->state,$open($d),$renewals($d)->count()],'The daily run closes it once the payment fails');
    },
    'staff'=>static function()use($billed,$save,$staffAsks,$staffOff,$stopped,$closedBy,$daily):void {
        [$own,,,$ownOp]=$billed('customer-door');$save($own,false);
        [$d,,$invoice,$op]=$billed('staff-door');[$said,$offered]=$staffAsks($d);
        $staffOff($d);same([true,true,true,$closedBy($ownOp)],[str_contains($said,$invoice->number),$offered,$stopped($d),$closedBy($op)],'The staff button names the invoice and closes it as the customer switch does');
        [$d,,$invoice,$op]=$billed('staff-processing');
        $payment=ExtensionHelper::addProcessingPayment($invoice,null,$op->amount,'0.00','staff-off-fails-later');
        $staffOff($d);$daily($d);same([true,'pending'],[$stopped($d),$invoice->fresh()->status],'Staff Off keeps an invoice being paid');
        $payment->update(['status'=>InvoiceTransactionStatus::Failed]);$daily($d);same($closedBy($ownOp),$closedBy($op),'The daily run closes it once the payment fails');
    },
    'partly paid'=>static function()use($billed,$asks,$ownerOn,$controller,$req,$session,$page,$staffAsks,$staffOff,$stopped,$daily,$user):void {
        [$d,,$invoice]=$billed('partly-paid');ExtensionHelper::addPayment($invoice,null,'1.00',isCreditTransaction:true); // Account credit first, the card later.
        same(['partial',true,false,false],$asks($d,$invoice),'The dialog names the partly paid invoice');
        $dialog=static fn(string $path)=>storefrontDom($page($d))->query('//form[@id="form-auto-renew"]//dialog'.$path);
        same([[route('invoices.show',$invoice),Missing::supportUrl()],0],[array_map(static fn($a)=>$a->getAttribute('href'),iterator_to_array($dialog('//a'))),$dialog('//button[@type="submit"]')->length],'It links the invoice and support, and offers no turn-off');
        $session->forget('errors');$controller->save($req($d,['enabled'=>'0','confirmed'=>'1']),$d->id);
        same([true,'pending',RenewalCycles::OFF_REFUSED],[$ownerOn($d),$invoice->fresh()->status,$session->get('errors')?->first('auto-renew')],'Money on the invoice saves nothing and says so');$session->forget('errors');
        [$said,$offered]=$staffAsks($d);$refused=null;try{$staffOff($d);}catch(DomainException $e){$refused=$e->getMessage();}
        same([true,false,RenewalCycles::OFF_REFUSED,false],[str_contains($said,$invoice->number),$offered,$refused,$stopped($d)],'Staff get the same refusal');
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
$facts=DomainDecisions::for($d->fresh());same([['Off','Turned off by customer'],false,'cancelled'],[[$facts['Renewal']['value'],$facts['Renewal']['sub']],isset($facts['Open invoice']),$next->fresh()->status],'Staff sees owner Off and no invoice left to pay');
Livewire\Livewire::test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers\RequestsRelationManager::class,['ownerRecord'=>$d->fresh(),'pageClass'=>Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class])
    ->assertSee('Auto-renew turned off')->assertSee(trim($user->first_name.' '.$user->last_name)?:'Customer');
$staffActor=staffUser([Staff::VIEW]);
DB::table('domains_events')->where('subject_type','domain')->where('subject_id',$d->id)->where('kind','owner_auto_renew')->update(['details'=>'invalid ciphertext']);
Auth::login($staffActor);
same(['Off','Turned off by customer'],[DomainDecisions::for($d->fresh())['Renewal']['value'],DomainDecisions::for($d->fresh())['Renewal']['sub']],'Unreadable audit does not break staff facts');
$native=\Livewire\Livewire::actingAs($staffActor)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$d->id]);
$native->assertSuccessful();
\Livewire\Livewire::actingAs($staffActor)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers\RequestsRelationManager::class,['ownerRecord'=>$d->fresh(),'pageClass'=>Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class])
    ->assertSuccessful()->assertSee('Auto-renew changed')->assertDontSee('invalid ciphertext');
echo "Owner renewal payment, later cycle and staff facts passed.\n";$nativeSuccessful=true;
