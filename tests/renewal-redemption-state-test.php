<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
use App\Models\Credit;
use Illuminate\Support\Facades\{Auth, Cache, Mail};
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, Reads};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, DomainStatus, StaffTime};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, DomainStates, DomainSummaries};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalRedemption};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, StaffOperationReview, StaffOperations};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRefused;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{DomainEditActions, HoldingActions};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, StaffDomainStatus, StaffHoldingReview};
// An active row past expiry whose late renewal reads say the domain is in redemption.
[$old,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-redemption-placeholder.com'),false);
$clock->instant=new DateTimeImmutable('2027-10-18T12:00:01Z');
$cycles->expireUnpaid($d->id);
app()->instance(Clock::class,$clock);
enomTestSite();
fixtureRules($product->server, ['late_renewal'=>true]);
// What the customer's Domains list and domain page (one shared projection) and the staff page show, read days after expiry.
$seen=static function()use($d,$clock):array{
    $at=$clock->instant;$clock->instant=new DateTimeImmutable('2027-10-25T12:00:00Z');$f=$d->fresh();
    $s=DomainStates::project($f,DomainStateInputs::load([$f->id=>$f],[$f->service_id=>$f->service]),$clock->now())->status;$staff=DomainDecisions::status($f);
    $clock->instant=$at;return [$s[0],DomainStatus::for(...$s)['reason'],$staff['key'],$staff['act']];
};
require __DIR__.'/Support/owner-pages.php';
// Staff get the restore step that the redemption key selects, as a job for them.
$restore=['redemption',null,'redemption',true];
$billing=new DomainBilling($renewBindings,$guard,$clock,catalogue: $GLOBALS['caps']??null);
// The customer opens Renew now while Enom reports redemption.
$state->expired='RGP';Cache::flush();
try{$billing->invoice($d->id,$user,1);$refused=null;}catch(RenewalRefused $refused){}
same(RenewalCode::Restore,$refused?->reason,'Renew now issues no invoice and refuses with the restore code');
same($restore,$seen(),'The quote read shows the restore step to the customer and staff');
$kept=$redemptionInvoice($d,'2027-10-25');same(['cancelled',true],[$kept['state'],str_contains($kept['text'],(string)App\Models\Invoice::findOrFail(Operation::where('domain_id',$d->id)->where('action','renew')->sole()->invoice_id)->number)],'Redemption keeps the cancelled invoice, has no new one and leaves support to its ticket');
// A renewable quote clears it and still issues the late renewal invoice.
$registry=static fn(string $status,\Closure $first)=>new Rdap(static function(string $url)use($status,$first):array{
    if(str_contains($url,'/dns.json')){return ['status'=>200,'body'=>json_encode(['services'=>[[['com'],['https://rdap.example.com/']]]])];}
    $first($name=basename($url));return ['status'=>200,'body'=>json_encode(['objectClassName'=>'domain','ldhName'=>$name,'status'=>[$status],'events'=>[
        ['eventAction'=>'registration','eventDate'=>'2026-10-18T00:00:00Z'],['eventAction'=>'expiration','eventDate'=>'2028-10-18T00:00:00Z']]])];
});
$state->expired='Expired';Cache::flush();$invoice=null;
RenewalRedemption::registry($d->fresh(),$registry('redemption period',function()use(&$invoice,$billing,$d,$user):void{$invoice=$billing->invoice($d->id,$user,1);}),$clock->now());
same(['expired',null,'expired'],array_slice($seen(),0,3),'A renewable read returns the domain to late renewal');
$op=Operation::where('invoice_id',$invoice->id)->sole();
$renewable=$d->fresh()->observation;
// Pay with credit, a gateway or a saved card, and the panel's "pay open invoices" (stop), all ask one check. It moves no money and closes nothing.
$payCheck=new PayCheck($bindings,$clock);app()->instance(PayCheck::class,$payCheck);PayCheck::boot();
Credit::updateOrCreate(['user_id'=>$user->id,'currency_code'=>'USD'],['amount'=>'500.00']);
$pay=static fn(string $method)=>Livewire\Livewire::actingAs($user)->test(App\Livewire\Invoices\Show::class,['invoice'=>$invoice->fresh()])->set('selectedMethod',$method)->call('processPayment');
$refusesPay=static function(string $why,string $method)use($payCheck,$pay,$invoice,$d,$user):void{
    $before=$invoice->transactions()->count();$page=$pay($method);
    same([$before,'pending',500.0],[$invoice->transactions()->count(),$invoice->fresh()->status,(float)Credit::where('user_id',$user->id)->value('amount')],$why.': no money moves and the invoice stays open');
    $stop=$payCheck->stop($invoice->fresh());same([$why,$d->domain,true],[$stop['why']??null,$stop['name']??null,str_contains($stop['text']??'',$d->domain)],$why.': the refusal names the domain');
    $page->assertDispatched('notify',fn($event,$sent)=>str_contains(json_encode($sent,JSON_UNESCAPED_UNICODE),$stop['text']))->assertNoRedirect();
    same($stop,$payCheck->held($invoice->fresh()),$why.': the page can show the same answer');
};
$asked=0;Cache::flush();RenewalRedemption::registry($d->fresh(),$registry('redemption period',function()use(&$asked):void{$asked++;}),$clock->now());
same([0,null],[$asked,$payCheck->stop($invoice->fresh())],'A late renewal before its deadline can be paid. The registry is not asked then, and an answer on its way when the invoice was made is not used');
$part=DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$invoice->id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded','created_at'=>now(),'updated_at'=>now()]);
same(null,$payCheck->stop($invoice->fresh()),'So can the rest of a partly paid one');DB::table('invoice_transactions')->where('id',$part)->delete();
// With sync stopped too, the service page sends staff to the sync, never to the registrar about a renewal the customer can still pay for.
$reader=Auth::user();require_once __DIR__.'/Support/staff-panel.php';Auth::setUser(staffUser(['admin.domains.view','admin.domains.manage']));
$now=$clock->instant;$clock->instant=new DateTimeImmutable('2027-10-20T12:00:00Z');$work=DB::table('domains_observation_work')->where('domain_id',$d->id);$before=(array)$work->sole();
$work->update(['due_at'=>0,'safe_code'=>'records_incomplete','tries'=>5]);
$told=Reads::staffServiceNotice((int)$d->service_id)['text'];
same([true,false],[str_contains($told,'Sync stopped'),str_contains($told,StaffDomainStatus::LATE)],'A payable renewal beside a stopped sync asks for the sync: '.$told);
$work->update($before);$clock->instant=$now;if($reader){Auth::setUser($reader);}
$at=$clock->instant;$clock->instant=new DateTimeImmutable('2027-11-25T12:00:00Z');$refusesPay('deadline','credit');
$clock->instant=$at;
// While we check whether the domain left, the customer still sees the invoice, with no way to pay it.
$slots=static fn():array=>DomainPage::slots($owners->present($d->fresh(),false),null,null);
DB::table('invoice_transactions')->insert(['invoice_id'=>$invoice->id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'failed','created_at'=>now(),'updated_at'=>now()]);
$page=$owners->present($d->fresh());$notice=DomainPage::payNotice($page,DomainPage::sheet($page));
same([route('invoices.show',$invoice),null,'warn',true,'pay'],[$slots()['invoice']['url']??null,$slots()['invoice']['note']??null,$notice['tone'],str_contains($notice['text'],$page->invoiceLink['pay_by']),$notice['action']['key']],'After a failed payment one notice holds Pay and says by when, and no slot repeats it');
$d->fresh()->forceFill(['observation'=>[...$renewable,'renewal_ownership'=>['identity'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::identity($d->fresh()),'owned'=>false,'at'=>$clock->now()->format(DATE_ATOM)]]])->saveQuietly();
$refusesPay('departure_suspected','gateway-1');
$gone=$slots();same(['pending',null,null,false],[$gone['invoice']['state']??null,$gone['invoice']['url']??null,$gone['invoice']['note']??null,isset($gone['due'])],'A suspected departure keeps the invoice and takes the payment away, after a failed one too');
DB::table('invoice_transactions')->where('invoice_id',$invoice->id)->delete();
// A saved registrar read that doesn't open proves nothing, so it takes no money either. The invoice page still opens.
$read=static fn(?string $raw=null)=>DB::table('domains_domains')->where('id',$d->id)->update(['observation'=>$raw??'not-encrypted']);$raw=$d->fresh()->getRawOriginal('observation');$read();
$stop=$payCheck->stop($invoice->fresh());
same(['needs_review','Under review','This renewal is under review. Open a ticket for help.'],[$stop['why']??null,$stop['short']??null,$stop['text']??null],'An unreadable registrar read holds the payment');
$pay('credit')->assertDispatched('notify',fn($event,$sent)=>str_contains(json_encode($sent),$stop['text']))->assertNoRedirect();
same(['pending',500.0,$stop,null],[$invoice->fresh()->status,(float)Credit::where('user_id',$user->id)->value('amount'),$payCheck->held($invoice->fresh()),Reads::renewalPayment((int)$invoice->id,(int)$user->id)],'No money moves, and the invoice page gets the reason and no payment date');
same(['pending',null],[$slots()['invoice']['state']??null,$slots()['invoice']['url']??null],'The domain page offers no payment either');
DB::table('invoice_transactions')->insert(['invoice_id'=>$invoice->id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'processing','created_at'=>now(),'updated_at'=>now()]);
same(['processing',route('invoices.show',$invoice)],[$slots()['invoice']['state']??null,$slots()['invoice']['url']??null],'A payment on its way keeps its link');
DB::table('invoice_transactions')->where('invoice_id',$invoice->id)->delete();$read($raw);
$d->fresh()->forceFill(['observation'=>$renewable])->saveQuietly();$inRedemption($d->fresh());
try{$billing->invoice($d->id,$user,1);$refused=null;}catch(RenewalRefused $refused){}
// A second line on the invoice changes nothing: the held domain stops the whole payment.
$line=DB::table('invoice_items')->insertGetId(['invoice_id'=>$invoice->id,'price'=>'7.00','quantity'=>1,'description'=>'Hosting','created_at'=>now(),'updated_at'=>now()]);
$clock->instant=new DateTimeImmutable('2027-10-25T12:00:00Z');$refusesPay('redemption','01HZZZZZZZZZZZZZZZZZZZZZZZ');$clock->instant=$at;DB::table('invoice_items')->where('id',$line)->delete();
same(RenewalCode::Restore,$refused?->reason,'An old Renew now form is refused before it reaches the unpaid invoice');
same('pending',$redemptionInvoice($d,'2027-10-25')['state'],'An unpaid one shows its number and state, with no way to pay it');
DB::table('invoice_transactions')->insert(['invoice_id'=>$invoice->id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'processing','created_at'=>now(),'updated_at'=>now()]);
same('processing',$redemptionInvoice($d,'2027-10-25')['state'],'A payment on its way shows in the invoice slot, with no way to pay again');
same('review',$redemptionInvoice($d,'2027-11-25')['state'],'Past the invoice deadline it is under review');
DB::table('invoice_transactions')->where('invoice_id',$invoice->id)->delete();
same('review',DomainStates::cycle($d->fresh(),DomainStateInputs::one($d->fresh()),new DateTimeImmutable('2027-11-25'))['current']['status']??null,'Past its deadline an unpaid invoice is under review too');
same('review',$redemptionInvoice($d,'2027-11-25')['state'],'Which redemption also shows');
$d->fresh()->forceFill(['observation'=>$renewable])->saveQuietly();
$pay('credit');same('paid',$invoice->fresh()->status,'Once it can be renewed, the same invoice takes payment');
$raw=$d->fresh()->getRawOriginal('observation');$read();same(route('invoices.show',$invoice),$slots()['invoice']['url']??null,'A paid invoice keeps its link when the registrar read no longer opens');$read($raw);
Cache::flush();[$engine,$writer]=$compose($b);
$writes=$state->writes;$state->expired='RGP';
same('held',$engine->run($op->id,$writer)->state,'A redemption read holds the paid late renewal');
same(['renewal_restore_refused',$writes,'active'],[$op->fresh()->safe_code,$state->writes,$d->fresh()->status],'Nothing is sent and the domain stays active for later reads');
same($restore,$seen(),'The paid renewal read shows the restore step');
same('review',$redemptionInvoice($d,'2027-10-25')['state'],'A held payment stays visible in redemption');
// Staff cancel and refund it: the account credit that paid goes back, and every page gives that amount. Reissue then keeps it.
require_once __DIR__.'/Support/staff-panel.php';
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.operations.refund','admin.domains.operations.credit','admin.domains.operations.replacement','admin.invoices.update','admin.domains.holdings.restored','admin.domains.holdings.stop']);Auth::setUser($staff);staffPanel();
same([],array_filter(HoldingActions::make($d->fresh()),static fn($action)=>$action->isVisible()),'In redemption staff can\'t turn Auto-renew off');
// Without an expiry date the held request is still what staff open first, on the service page. The lists read no request, so they give the missing date.
$dated=$d->fresh()->getRawOriginal('provider_expires_at');
DB::table('domains_domains')->where('id',$d->id)->update(['provider_expires_at'=>null]);
$holding=DomainEditActions::for($d->fresh())['request'];$told=Reads::staffServiceNotice((int)$d->service_id);$note=Reads::staffServiceStatuses([(int)$d->service_id],notes:true)[$d->service_id]['note'];
expect($holding!==null&&str_ends_with($told['link']['url']??'','/'.$holding),'The service page links the request that holds changes: '.json_encode($told));
same(DomainStatus::STATES['active_no_expiry'][1],$note,'The lists say the date is missing');
DB::table('domains_domains')->where('id',$d->id)->update(['provider_expires_at'=>$dated]);
$act=static fn(string $action)=>(new StaffOperations($clock))->run($staff,(int)$d->id,(int)$op->id,$action,
    StaffOperationReview::ticket((int)$staff->id,(int)$d->id,(int)$op->id,$action,StaffOperationReview::stamp($op->fresh(),$d->fresh()),$clock),'Registrar reports redemption.');
$listed=static fn():bool=>(new DomainSummaries)->one($user,(int)$d->id,(new DateTimeImmutable('2027-10-25T12:00:00Z'))->getTimestamp())->renewalInvoiceReview;
same(true,$listed(),'The Domains list shows the held renewal as under review');
$amount=MoneyDisplay::charge((string)$op->amount);
foreach(['refund','replacement'] as $action){
    $act($action);same('account_credit',$op->fresh()->return_to,'The payment went back to account credit');
    $row=$redemptionInvoice($d,'2027-10-25')['text'];
    expect(str_contains($row,DomainPage::INVOICE['returned'])&&str_contains($row,$amount),'After '.$action.' the page shows the renewal cancelled and the amount returned: '.$row);
    $note=Labels::requestStatus($op->fresh())['reason'];
    expect(str_contains($row,$note)&&str_contains($note,$amount),'Staff read the same words');
    same(1,count(domainHistory($d,kind:'refund')),'History has the refund');
    same(false,$listed(),'The Domains list no longer says under review');
}
// The refund alone closes the old renewal for a restore, so take the decision for another renewal away again.
$refunded=$op->fresh()->policy;unset($refunded['renewal_replacement']);$op->fresh()->forceFill(['policy'=>$refunded])->saveQuietly();
// Support restores it at the registrar: the next domain read shows a later expiry.
$observation->name=$d->domain;$observation->expiryYears=2;
(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock)))->run($d->id);
same(['expired',null,'expired'],array_slice($seen(),0,3),'A restored domain returns to its normal state');
// The later date alone moves nothing. Staff confirm it on the domain page.
require __DIR__.'/Support/reminder-mail.php';app()->instance(AccountBindings::class,$readBindings);$prior=$d->fresh();
same('2027-10-18',$prior->provider_expires_at->format('Y-m-d'),'A read never moves the confirmed date');
$observation->fault='transport';same(StaffHoldingReview::RESTORE_UNREAD,restoreRefusal($d,$staff,$clock),'No fresh registrar read refuses the restore');$observation->fault='';
$observation->expiryYears=3;same(StaffHoldingReview::RESTORE_UNREAD,restoreRefusal($d,$staff,$clock),'So does a date that is not the one staff saw');$observation->expiryYears=2;
same([$prior->getRawOriginal('provider_expires_at'),$prior->getRawOriginal('renewal_policy')],[$d->fresh()->getRawOriginal('provider_expires_at'),$d->fresh()->getRawOriginal('renewal_policy')],'A refused restore changes nothing');
$page=static fn()=>Livewire\Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id]);
DB::table('domains_operations')->where('id',$op->id)->update(['return_to'=>null]);
same(StaffHoldingReview::RESTORE_OWED,restoreRefusal($d,$staff,$clock),'A refund that is not finished still refuses it');DB::table('domains_operations')->where('id',$op->id)->update(['return_to'=>'account_credit']);
same(['restored'],domainPage($page()->html())['restored']['actions']??null,'The page offers it');
expect(!isset(domainPage(Livewire\Livewire::actingAs(staffUser(['admin.domains.view','admin.domains.manage']))->test(ViewDomain::class,['record'=>$d->id])->html())['restored']),'Staff who may not confirm a restore get no button');Auth::setUser($staff);
$page()->assertActionVisible('restored')->call('mountAction','restored',[],['recordKey'=>(string)$d->id])->call('callMountedAction')->assertHasNoActionErrors();
$restored=$d->fresh();$record=last($restored->renewal_policy['staff_holdings']);
same(['2028-10-18',$prior->confirmed_revision+1,false],[$restored->provider_expires_at->format('Y-m-d'),$restored->confirmed_revision,$restored->observation['drift']],'The confirmed date follows the registrar and sync agrees');
same(['restored',$staff->id,'2027-10-18','2028-10-18',false],[$record['action'],$record['actor_id'],$record['before']['expiry'],$record['after']['expiry'],isset($record['reason'])],'The history keeps who confirmed which date, with no reason to type');
$page()->assertActionHidden('restored')->assertActionVisible('stop');same('active',$seen()[0],'staff.restored: The domain is active again');
// Next year goes on as for any domain: the scheduled invoice, its reminder, and the next renewal's proof.
$clock->instant=new DateTimeImmutable('2028-09-27T12:00:00Z');activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'));$observeRenewalCost($b);
$next=Operation::where('invoice_id',$billing->invoice($d->id)?->id)->first();
same(['renew','2028-10-18'],[$next?->action,$next?->base_expires_at->format('Y-m-d')],'Next year\'s renewal invoice is issued from the restored date');
fixtureReminders(['enabled'=>true,'before_days'=>'[30,7]']);
$clock->instant=new DateTimeImmutable('2028-10-11T12:00:00Z');(new Reminders($clock,$bindings))->remind((int)$d->id);
$mail=Mail::queued(DomainNotice::class)->last()?->data;same([$d->domain,StaffTime::day('2028-10-18'),7,true],[$mail['domain']??null,$mail['expires']??null,$mail['days']??null,$mail['invoice']??null],'Next year\'s reminder gives the restored date and its invoice');
// An open renewal invoice refuses the restore until it is closed.
$waits=array_map(static fn(string $name)=>$makeRenewal(placeholderComFixtureName($name),false)[1],['renew-registry-first-placeholder.com','renew-registry-second-placeholder.com']);
[$owed,$bound]=$makeRenewal(placeholderComFixtureName('renew-restore-owed-placeholder.com'),false);
$clock->instant=new DateTimeImmutable('2027-10-25T12:00:00Z');$observation->expiryYears=2;
(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock)))->run($bound->id);
same([StaffHoldingReview::RESTORE_OWED,'2027-10-18'],[restoreRefusal($bound,$staff,$clock),$bound->fresh()->provider_expires_at->format('Y-m-d')],'An open renewal invoice refuses the restore');
MoneyFacts::retireUnpaid($owed, $clock);same(null,restoreRefusal($bound,$staff,$clock),'Once the invoice is cancelled staff can confirm it');
// A slow registry never stands before billing: its reads come after every renewal invoice and stop at the first timeout.
app()->instance(DomainBilling::class,$billing);$asks=[];
$slow=static function(string $url)use(&$asks,$clock,$bound,$registry):array{
    if(!str_contains($url,'/dns.json')){$asks[]=[basename($url),Operation::where('domain_id',$bound->id)->whereDate('base_expires_at','2028-10-18')->exists()];$clock->instant=$clock->now()->modify('+8 seconds');throw new RuntimeException('Synthetic timeout');}
    return (new ReflectionProperty(Rdap::class,'transport'))->getValue($registry('active',static fn()=>null))($url,8000);
};
app()->bind(Rdap::class,static fn()=>new Rdap($slow));
$clock->instant=new DateTimeImmutable('2028-09-27T12:00:00Z');activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'));$turns=[];
for($i=0;$i<3;$i++){$asks=[];fixtureScan('domain',(int)$d->server_id,(int)$d->id);(new RuntimeWork($clock,app(RuntimePorts::class)))->tick();$turns[]=$asks;$clock->instant=$clock->now()->modify('+61 seconds');}
[$first,$second]=array_map(static fn($wait)=>[$wait->domain,true],$waits);
same([[$first],[$second],[]],$turns,'Every invoice comes before the first registry read. A timeout ends the reads, and a domain not asked is asked in the next sweep');
echo "Redemption reads show the restore step until a renewable read or a restore\n";$nativeSuccessful=true;
