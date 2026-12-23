<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/renewal-execution.php';
use App\Models\Credit;
use Illuminate\Support\Facades\{Cache, Mail};
use Paymenter\Extensions\Servers\Domains\Mail\DomainNotice;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, DomainStatus, StaffTime};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomLateRenewal, EnomTestRenewal};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, DomainStates, DomainSummaries};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\DomainObservation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, StaffOperationReview, StaffOperations};
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerRenewalController;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRefused;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\{Reminders, ReminderSchedules};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, StaffHoldingReview};
// An active row past expiry whose late renewal reads say the domain is in redemption.
[$old,$d,$b]=$makeRenewal(placeholderComFixtureName('renew-redemption-placeholder.com'),false);
$clock->instant=new DateTimeImmutable('2027-10-18T12:00:01Z');
$cycles->expireUnpaid($d->id);
app()->instance(Clock::class,$clock);
config(['domains.enom_identity.environment'=>'test','domains.enom_catalogue.enabled'=>true,'domains.enom_writes.renewal'=>true]);
$product->server->settings()->create(['key'=>EnomTestRenewal::KEY,'type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$b->fingerprint,...EnomTestRenewal::protocol($b)])]);
$product->server->settings()->create(['key'=>EnomLateRenewal::KEY,'type'=>'string','encrypted'=>true,'value'=>json_encode(['fingerprint'=>$b->fingerprint,'contract'=>EnomLateRenewal::CONTRACT])]);
// What the customer's Domains list and domain page (one shared projection) and the staff page show, read days after expiry.
$seen=static function()use($d,$clock):array{
    $at=$clock->instant;$clock->instant=new DateTimeImmutable('2027-10-25T12:00:00Z');$f=$d->fresh();
    $s=DomainStates::project($f,DomainStateInputs::load([$f->id=>$f],[$f->service_id=>$f->service]),$clock->now())->status;$staff=DomainDecisions::status($f);
    $clock->instant=$at;return [$s[0],DomainStatus::for(...$s)['reason'],$staff['key'],$staff['act']];
};
require __DIR__.'/Support/owner-pages.php';
// Staff get the restore step that the redemption key selects, as a job for them.
$restore=['redemption',DomainStatus::RESTORE,'redemption',true];
$billing=new DomainBilling($renewBindings,$guard,$clock,catalogue: $GLOBALS['caps']??null);
// The customer opens Renew now while Enom reports redemption.
$state->expired='RGP';Cache::flush();
try{$billing->invoice($d->id,$user,1);$refused=null;}catch(RenewalRefused $refused){}
same(RenewalCode::Restore,$refused?->reason,'Renew now issues no invoice and refuses with the restore code');
same(DomainStatus::RESTORE.'.',OwnerRenewalController::refusal($refused),'Renew now gives the restore step, not the expiry-date refusal');
same($restore,$seen(),'The quote read shows the restore step to the customer and staff');
same('2 (Cancelled)',$redemptionInvoice($d,'2027-10-25'),'Redemption keeps the cancelled invoice, has no new one and leaves support to its ticket');
// A renewable quote clears it and still issues the late renewal invoice.
$state->expired='Expired';Cache::flush();$invoice=$billing->invoice($d->id,$user,1);
same(['expired',DomainStatus::LATE,'expired'],array_slice($seen(),0,3),'A renewable read returns the domain to late renewal');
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
same(null,$payCheck->stop($invoice->fresh()),'A late renewal before its deadline can be paid');
$part=DB::table('invoice_transactions')->insertGetId(['invoice_id'=>$invoice->id,'amount'=>'1.00','fee'=>'0.00','status'=>'succeeded','created_at'=>now(),'updated_at'=>now()]);
same(null,$payCheck->stop($invoice->fresh()),'So can the rest of a partly paid one');DB::table('invoice_transactions')->where('id',$part)->delete();
$at=$clock->instant;$clock->instant=new DateTimeImmutable('2027-11-25T12:00:00Z');$refusesPay('deadline','credit');
$policy=$op->fresh()->policy;$damaged=$policy;$damaged['renewal']['late']['deadline']='unreadable';$op->fresh()->forceFill(['policy'=>$damaged])->saveQuietly();
same(null,$payCheck->stop($invoice->fresh()),'A deadline that can\'t be read refuses nothing');$op->fresh()->forceFill(['policy'=>$policy])->saveQuietly();$clock->instant=$at;
// While we check whether the domain left, the customer still sees the invoice, with no way to pay it.
$slots=static fn():array=>DomainPage::slots($owners->present($d->fresh(),false),null,null);
DB::table('invoice_transactions')->insert(['invoice_id'=>$invoice->id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'failed','created_at'=>now(),'updated_at'=>now()]);
same([route('invoices.show',$invoice),DomainPage::DECLINED],[$slots()['Invoice']['url']??null,$slots()['Invoice']['note']??null],'An open renewal invoice links to its payment and says the last one failed');
$d->fresh()->forceFill(['observation'=>[...$renewable,'renewal_ownership'=>['identity'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::identity($d->fresh()),'owned'=>false,'at'=>$clock->now()->format(DATE_ATOM)]]])->saveQuietly();
$refusesPay('departure_suspected','gateway-1');
$gone=$slots();same([true,null,null,false],[str_contains($gone['Invoice']['value']??'','(Unpaid)'),$gone['Invoice']['url']??null,$gone['Invoice']['note']??null,isset($gone['Due'])],'A suspected departure keeps the invoice and takes the payment away, after a failed one too');
DB::table('invoice_transactions')->where('invoice_id',$invoice->id)->delete();
$d->fresh()->forceFill(['observation'=>$renewable])->saveQuietly();$inRedemption($d->fresh());
try{$billing->invoice($d->id,$user,1);$refused=null;}catch(RenewalRefused $refused){}
// A second line on the invoice changes nothing: the held domain stops the whole payment.
$line=DB::table('invoice_items')->insertGetId(['invoice_id'=>$invoice->id,'price'=>'7.00','quantity'=>1,'description'=>'Hosting','created_at'=>now(),'updated_at'=>now()]);
$clock->instant=new DateTimeImmutable('2027-10-25T12:00:00Z');$refusesPay('redemption','01HZZZZZZZZZZZZZZZZZZZZZZZ');$clock->instant=$at;DB::table('invoice_items')->where('id',$line)->delete();
same(RenewalCode::Restore,$refused?->reason,'An old Renew now form is refused before it reaches the unpaid invoice');
expect(str_ends_with((string)$redemptionInvoice($d,'2027-10-25'),'(Unpaid)'),'An unpaid one shows its number and state, with no way to pay it');
DB::table('invoice_transactions')->insert(['invoice_id'=>$invoice->id,'amount'=>$op->amount,'fee'=>'0.00','status'=>'processing','created_at'=>now(),'updated_at'=>now()]);
expect(str_ends_with((string)$redemptionInvoice($d,'2027-10-25'),'('.__('invoices.payment_processing').')'),'A payment on its way shows in the invoice slot, with no way to pay again');
expect(str_contains((string)$redemptionInvoice($d,'2027-11-25'),DomainPage::INVOICE['review']),'Past the invoice deadline it is under review');
$op->fresh()->forceFill(['policy'=>$damaged])->saveQuietly();
expect(str_contains((string)$redemptionInvoice($d,'2027-10-25'),DomainPage::INVOICE['review']),'A deadline that can\'t be read is under review too, and the page still opens');
$op->fresh()->forceFill(['policy'=>$policy])->saveQuietly();
$settings=DB::table($d->getTable())->where('id',$d->id)->value('renewal_policy');DB::table($d->getTable())->where('id',$d->id)->update(['renewal_policy'=>'unreadable']);
same(null,DomainStates::renewalInvoice($d->fresh(),DomainStateInputs::one($d->fresh()),$clock->now())['status'],'Unreadable renewal settings say nothing about a payment');
DB::table($d->getTable())->where('id',$d->id)->update(['renewal_policy'=>$settings]);
DB::table('invoice_transactions')->where('invoice_id',$invoice->id)->delete();
same('review',DomainStates::cycle($d->fresh(),DomainStateInputs::one($d->fresh()),new DateTimeImmutable('2027-11-25'))['current']['status']??null,'Past its deadline an unpaid invoice is under review too');
expect(str_contains((string)$redemptionInvoice($d,'2027-11-25'),DomainPage::INVOICE['review']),'Which redemption also shows');
$d->fresh()->forceFill(['observation'=>$renewable])->saveQuietly();
$pay('credit');same('paid',$invoice->fresh()->status,'Once it can be renewed, the same invoice takes payment');Cache::flush();[$engine,$writer]=$compose($b);
$writes=$state->writes;$state->expired='RGP';
same('held',$engine->run($op->id,$writer)->state,'A redemption read holds the paid late renewal');
same(['renewal_restore_refused',$writes,'active'],[$op->fresh()->safe_code,$state->writes,$d->fresh()->status],'Nothing is sent and the domain stays active for later reads');
same($restore,$seen(),'The paid renewal read shows the restore step');
expect(str_contains((string)$redemptionInvoice($d,'2027-10-25'),DomainPage::INVOICE['review']),'A held payment stays visible in redemption');
// Staff cancel and refund it: the account credit that paid goes back, and every page gives that amount. Reissue then keeps it.
require_once __DIR__.'/Support/staff-panel.php';
$staff=staffUser(['admin.domains.view','admin.domains.manage','admin.domains.operations.refund','admin.domains.operations.credit','admin.domains.operations.replacement','admin.invoices.update','admin.domains.holdings.restored']);
$act=static fn(string $action)=>(new StaffOperations($clock))->run($staff,(int)$d->id,(int)$op->id,$action,
    StaffOperationReview::ticket((int)$staff->id,(int)$d->id,(int)$op->id,$action,StaffOperationReview::stamp($op->fresh(),$d->fresh()),$clock),'Registrar reports redemption.');
$listed=static fn():bool=>(new DomainSummaries)->one($user,(int)$d->id,(new DateTimeImmutable('2027-10-25T12:00:00Z'))->getTimestamp())->renewalInvoiceReview;
same(true,$listed(),'The Domains list shows the held renewal as under review');
$amount=MoneyDisplay::charge((string)$op->amount);
foreach(['refund','replacement'] as $action){
    $act($action);same('account_credit',$op->fresh()->return_to,'The payment went back to account credit');
    $row=(string)$redemptionInvoice($d,'2027-10-25');
    expect(str_contains($row,DomainPage::INVOICE['returned'])&&str_contains($row,$amount),'After '.$action.' the page shows the renewal cancelled and the amount returned: '.$row);
    $note=Labels::requestStatus($op->fresh())['reason'];
    expect(str_contains($row,$note)&&str_contains($note,$amount),'Staff read the same words');
    same(1,count(array_filter($owners->present($d->fresh())->progress,static fn($entry)=>($entry['note']??null)===$note)),'So does History');
    same(false,$listed(),'The Domains list no longer says under review');
}
// Support restores it at the registrar: the next domain read shows a later expiry.
$observation->name=$d->domain;$observation->expiryYears=2;
(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock)))->run($d->id);
same(['expired',DomainStatus::LATE,'expired'],array_slice($seen(),0,3),'A restored domain returns to its normal state');
// The later date alone moves nothing. Staff confirm it on the domain page.
staffPanel();require __DIR__.'/Support/reminder-mail.php';app()->instance(AccountBindings::class,$readBindings);$prior=$d->fresh();
same('2027-10-18',$prior->provider_expires_at->format('Y-m-d'),'A read never moves the confirmed date');
$observation->fault='transport';same(StaffHoldingReview::RESTORE_UNREAD,restoreRefusal($d,$staff,$clock),'No fresh registrar read refuses the restore');$observation->fault='';
$observation->expiryYears=3;same(StaffHoldingReview::RESTORE_UNREAD,restoreRefusal($d,$staff,$clock),'So does a date that is not the one staff saw');$observation->expiryYears=2;
same([$prior->getRawOriginal('provider_expires_at'),$prior->getRawOriginal('renewal_policy')],[$d->fresh()->getRawOriginal('provider_expires_at'),$d->fresh()->getRawOriginal('renewal_policy')],'A refused restore changes nothing');
$page=static fn()=>Livewire\Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$d->id]);
$page()->assertActionVisible('restored')->callAction('restored',['reason'=>'Restored at the registrar for the customer']);
$restored=$d->fresh();$record=last($restored->renewal_policy['staff_holdings']);
same(['2028-10-18',$prior->confirmed_revision+1,false],[$restored->provider_expires_at->format('Y-m-d'),$restored->confirmed_revision,$restored->observation['drift']],'The confirmed date follows the registrar and sync agrees');
same(['restored',$staff->id,'2027-10-18','2028-10-18'],[$record['action'],$record['actor_id'],$record['before']['expiry'],$record['after']['expiry']],'The history keeps who confirmed which date');
$page()->assertActionHidden('restored');same('active',$seen()[0],'The domain is active again');
// Next year goes on as for any domain: the scheduled invoice, its reminder, and the next renewal's proof.
$clock->instant=new DateTimeImmutable('2028-09-27T12:00:00Z');activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'));$observeRenewalCost($b);
$product->server->settings()->updateOrCreate(['key'=>'domains_billing_enabled'],['value'=>true,'type'=>'boolean']);
$next=Operation::where('invoice_id',$billing->invoice($d->id)?->id)->first();
same(['renew','2028-10-18'],[$next?->action,$next?->base_expires_at->format('Y-m-d')],'Next year\'s renewal invoice is issued from the restored date');
ReminderSchedules::enroll((int)$d->server_id);fixtureReminderPolicy($d->server_id,['enabled'=>true,'before_days'=>'[30,7]']);
$clock->instant=new DateTimeImmutable('2028-10-11T12:00:00Z');(new Reminders($clock,$bindings))->remind((int)$d->id);
$mail=Mail::queued(DomainNotice::class)->last()?->data;same([$d->domain,StaffTime::day('2028-10-18'),7,true],[$mail['domain']??null,$mail['expires']??null,$mail['days']??null,$mail['invoice']??null],'Next year\'s reminder gives the restored date and its invoice');
// An open renewal invoice refuses the restore until it is closed.
[$owed,$bound]=$makeRenewal(placeholderComFixtureName('renew-restore-owed-placeholder.com'),false);
$clock->instant=new DateTimeImmutable('2027-10-25T12:00:00Z');$observation->expiryYears=2;
(new DomainObservation($readBindings,$clock,new AccountReadBudget($clock)))->run($bound->id);
same([StaffHoldingReview::RESTORE_OWED,'2027-10-18'],[restoreRefusal($bound,$staff,$clock),$bound->fresh()->provider_expires_at->format('Y-m-d')],'An open renewal invoice refuses the restore');
$cycles->retireUnpaid($owed->id);same(null,restoreRefusal($bound,$staff,$clock),'Once the invoice is cancelled staff can confirm it');
echo "Redemption reads show the restore step until a renewable read or a restore\n";$nativeSuccessful=true;
