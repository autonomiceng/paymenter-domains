<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
use App\Models\Credit;
use Illuminate\Support\Facades\{Auth, Cache, Mail};
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, DomainStatus, StaffTime};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal;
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
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerRenewalController;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRefused;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\HoldingActions;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, StaffHoldingReview};
// An active row past expiry whose late renewal reads say the domain is in redemption.
[$old,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-redemption-placeholder.com'),false);
$clock->instant=new DateTimeImmutable('2027-10-18T12:00:01Z');
$cycles->expireUnpaid($d->id);
app()->instance(Clock::class,$clock);
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.renewal'=>true]);
$product->server->settings()->create(['key'=>EnomTestRenewal::KEY,'type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$b->fingerprint,...EnomTestRenewal::protocol($b)])]);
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
same('Contact support to '.DomainPage::RESTORE,OwnerRenewalController::refusal($refused),'Renew now gives the restore step, not the expiry-date refusal');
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
$at=$clock->instant;$clock->instant=new DateTimeImmutable('2027-11-25T12:00:00Z');$refusesPay('deadline','credit');
$policy=$op->fresh()->policy;$damaged=$policy;$damaged['renewal']['late']['deadline']='unreadable';$op->fresh()->forceFill(['policy'=>$damaged])->saveQuietly();
same(null,$payCheck->stop($invoice->fresh()),'A deadline that can\'t be read refuses nothing');$op->fresh()->forceFill(['policy'=>$policy])->saveQuietly();$clock->instant=$at;
// While we check whether the domain left, the customer still sees the invoice, with no way to pay it.
$slots=static fn():array=>DomainPage::slots($owners->present($d->fresh(),false),null,null);
DB::table('invoice_transactions')->insert(['invoice_id'=>$invoice->id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'failed','created_at'=>now(),'updated_at'=>now()]);
same([route('invoices.show',$invoice),DomainPage::DECLINED],[$slots()['invoice']['url']??null,$slots()['invoice']['note']??null],'An open renewal invoice links to its payment and says the last one failed');
$d->fresh()->forceFill(['observation'=>[...$renewable,'renewal_ownership'=>['identity'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::identity($d->fresh()),'owned'=>false,'at'=>$clock->now()->format(DATE_ATOM)]]])->saveQuietly();
$refusesPay('departure_suspected','gateway-1');
$gone=$slots();same(['pending',null,null,false],[$gone['invoice']['state']??null,$gone['invoice']['url']??null,$gone['invoice']['note']??null,isset($gone['due'])],'A suspected departure keeps the invoice and takes the payment away, after a failed one too');
DB::table('invoice_transactions')->where('invoice_id',$invoice->id)->delete();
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
$op->fresh()->forceFill(['policy'=>$damaged])->saveQuietly();
same('review',$redemptionInvoice($d,'2027-10-25')['state'],'A deadline that can\'t be read is under review too, and the page still opens');
$op->fresh()->forceFill(['policy'=>$policy])->saveQuietly();
$settings=DB::table($d->getTable())->where('id',$d->id)->value('renewal_policy');DB::table($d->getTable())->where('id',$d->id)->update(['renewal_policy'=>'unreadable']);
same(null,DomainStates::renewalInvoice($d->fresh(),DomainStateInputs::one($d->fresh()),$clock->now())['status'],'Unreadable renewal settings say nothing about a payment');
DB::table($d->getTable())->where('id',$d->id)->update(['renewal_policy'=>$settings]);
DB::table('invoice_transactions')->where('invoice_id',$invoice->id)->delete();
same('review',DomainStates::cycle($d->fresh(),DomainStateInputs::one($d->fresh()),new DateTimeImmutable('2027-11-25'))['current']['status']??null,'Past its deadline an unpaid invoice is under review too');
same('review',$redemptionInvoice($d,'2027-11-25')['state'],'Which redemption also shows');
$d->fresh()->forceFill(['observation'=>$renewable])->saveQuietly();
$pay('credit');same('paid',$invoice->fresh()->status,'Once it can be renewed, the same invoice takes payment');Cache::flush();[$engine,$writer]=$compose($b);
$writes=$state->writes;$state->expired='RGP';
same('held',$engine->run($op->id,$writer)->state,'A redemption read holds the paid late renewal');
same(['renewal_restore_refused',$writes,'active'],[$op->fresh()->safe_code,$state->writes,$d->fresh()->status],'Nothing is sent and the domain stays active for later reads');
same($restore,$seen(),'The paid renewal read shows the restore step');
same('review',$redemptionInvoice($d,'2027-10-25')['state'],'A held payment stays visible in redemption');
// Staff cancel and refund it: the account credit that paid goes back, and every page gives that amount. Reissue then keeps it.
require_once __DIR__.'/Support/staff-panel.php';
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.operations.refund','admin.domains.operations.credit','admin.domains.operations.replacement','admin.invoices.update','admin.domains.holdings.restored','admin.domains.holdings.stop']);Auth::setUser($staff);
same([],array_filter(HoldingActions::make($d->fresh()),static fn($action)=>$action->isVisible()),'In redemption staff can\'t turn Auto-renew off');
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
    same(1,count(array_filter($owners->present($d->fresh())->progress,static fn($entry)=>($entry['note']??null)===$note)),'So does History');
    same(false,$listed(),'The Domains list no longer says under review');
}
// The refund alone closes the old renewal for a restore, so take the decision for another renewal away again.
$refunded=$op->fresh()->policy;unset($refunded['renewal_replacement']);$op->fresh()->forceFill(['policy'=>$refunded])->saveQuietly();
// Support restores it at the registrar: the next domain read shows a later expiry.
$observation->name=$d->domain;$observation->expiryYears=2;
(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock)))->run($d->id);
same(['expired',null,'expired'],array_slice($seen(),0,3),'A restored domain returns to its normal state');
// The later date alone moves nothing. Staff confirm it on the domain page.
staffPanel();require __DIR__.'/Support/reminder-mail.php';app()->instance(AccountBindings::class,$readBindings);$prior=$d->fresh();
same('2027-10-18',$prior->provider_expires_at->format('Y-m-d'),'A read never moves the confirmed date');
$observation->fault='transport';same(StaffHoldingReview::RESTORE_UNREAD,restoreRefusal($d,$staff,$clock),'No fresh registrar read refuses the restore');$observation->fault='';
$observation->expiryYears=3;same(StaffHoldingReview::RESTORE_UNREAD,restoreRefusal($d,$staff,$clock),'So does a date that is not the one staff saw');$observation->expiryYears=2;
same([$prior->getRawOriginal('provider_expires_at'),$prior->getRawOriginal('renewal_policy')],[$d->fresh()->getRawOriginal('provider_expires_at'),$d->fresh()->getRawOriginal('renewal_policy')],'A refused restore changes nothing');
$page=static fn()=>Livewire\Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id]);
DB::table('domains_operations')->where('id',$op->id)->update(['return_to'=>null]);
same(StaffHoldingReview::RESTORE_OWED,restoreRefusal($d,$staff,$clock),'A refund that is not finished still refuses it');DB::table('domains_operations')->where('id',$op->id)->update(['return_to'=>'account_credit']);
same(['restored'],domainPage($page()->html())['restored']['actions']??null,'The page offers it');
// It sits with the head's buttons, not between the slots, and only for staff who may confirm. The slots keep the expiry and the customer.
$redeemed=new DOMDocument;@$redeemed->loadHTML('<?xml encoding="utf-8" ?>'.$page()->html());$inHead=static fn(string $key):int=>(new DOMXPath($redeemed))->query('//*[@data-piece="head-line"]//*[@data-domains-key="'.$key.'"]')->length;
same([0,1,1],array_map($inHead,['restored','expires','customer']),'Confirm restore is a button beside the slots');
expect(!isset(domainPage(Livewire\Livewire::actingAs(staffUser(['admin.domains.view','admin.domains.manage']))->test(ViewDomain::class,['record'=>$d->id])->html())['restored']),'Staff who may not confirm a restore get no button');Auth::setUser($staff);
$page()->assertActionVisible('restored')->call('mountAction','restored',[],['recordKey'=>(string)$d->id])->call('callMountedAction')->assertHasNoActionErrors();
$restored=$d->fresh();$record=last($restored->renewal_policy['staff_holdings']);
same(['2028-10-18',$prior->confirmed_revision+1,false],[$restored->provider_expires_at->format('Y-m-d'),$restored->confirmed_revision,$restored->observation['drift']],'The confirmed date follows the registrar and sync agrees');
same(['restored',$staff->id,'2027-10-18','2028-10-18',false],[$record['action'],$record['actor_id'],$record['before']['expiry'],$record['after']['expiry'],isset($record['reason'])],'The history keeps who confirmed which date, with no reason to type');
$page()->assertActionHidden('restored')->assertActionVisible('stop');same('active',$seen()[0],'The domain is active again');
// Next year goes on as for any domain: the scheduled invoice, its reminder, and the next renewal's proof.
$clock->instant=new DateTimeImmutable('2028-09-27T12:00:00Z');activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'));$observeRenewalCost($b);
fixtureRules($product->server, ['scheduled_invoices'=>true]);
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
$cycles->retireUnpaid($owed->id);same(null,restoreRefusal($bound,$staff,$clock),'Once the invoice is cancelled staff can confirm it');
// A slow registry never stands before billing. Its reads come last, share one short time and stop at the first that fails.
app()->instance(DomainBilling::class,$billing);$lists=0;$answers=true;$listed=true;$step=0;$asks=[];
$slow=static function(string $url)use(&$lists,&$answers,&$listed,&$step,&$asks,$clock,$bound,$registry):array{
    $list=str_contains($url,'/dns.json');if($list){$lists++;if(!$listed){throw new RuntimeException('Synthetic list outage');}}
    else{$asks[]=[basename($url),Operation::where('domain_id',$bound->id)->whereDate('base_expires_at','2028-10-18')->exists()];$clock->instant=$clock->now()->modify('+'.$step.' seconds');if(!$answers){throw new RuntimeException('Synthetic timeout');}}
    return (new ReflectionProperty(Rdap::class,'transport'))->getValue($registry('active',static fn()=>null))($url,8000);
};
app()->bind(Rdap::class,static fn()=>new Rdap($slow));
$turns=static function(string $day,int $turns)use(&$asks,&$lists,$clock,$d,$b):array{
    $clock->instant=new DateTimeImmutable($day.'T12:00:00Z');activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'));$lists=0;$out=[];
    for($i=0;$i<$turns;$i++){$asks=[];fixtureScan('domain',(int)$d->server_id,(int)$d->id);(new RuntimeWork($clock,app(RuntimePorts::class)))->tick();$out[]=$asks;$clock->instant=$clock->now()->modify('+61 seconds');}
    return $out;
};
[$first,$second]=array_map(static fn($wait)=>[$wait->domain,true],$waits);
$answers=false;$step=8;same([[$first],[$second],[]],$turns('2028-09-27',3),'Every invoice comes before the first registry read. A timeout ends the reads, and a domain not asked is asked in the next sweep');
$answers=true;$step=20;same([[$first],[$second],[]],$turns('2028-09-28',3),'Slow answers share one short time');
$step=0;$listed=false;same([[[],[]],2],[$turns('2028-09-29',2),$lists],'Without the registry list one sweep tries it once and asks nobody');
$listed=true;same([[$first,$second]],$turns('2028-09-29',1),'Nobody lost a turn that day');
echo "Redemption reads show the restore step until a renewable read or a restore\n";$nativeSuccessful=true;
