<?php
// Synthetic sent renewal support recovery; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-no-id-registered.php';
require_once __DIR__.'/Support/renewal-attempts.php';
use Illuminate\Support\Facades\{Cache,Queue};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Context,Cost,FeedObserved,Query};
use Paymenter\Extensions\Servers\Domains\Data\CostUnit;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Operation,Price};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{DomainBilling, RenewalAcceptance};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RenewalWriter;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAdmission, RenewalCompletion, RenewalExecution};
$renewBindings=new AccountBindings($registry);$authority=new RenewalAuthority($renewBindings,$clock,offers: $GLOBALS['caps']??null);
$guard=new NativeDomainGuard(new HolderPricing(),$clock);$guard->boot();Queue::fake();
$billing=new DomainBilling($bindings,$guard,$clock,catalogue: $GLOBALS['caps']??null);$holding=$result->domain->fresh();
$accepted=new RenewalAcceptance($binding,true,true,25);$features=new WriteFeatures(renewal:true);
$engine=new RenewalExecution($renewBindings,$authority,new RenewalAdmission($authority,$renewBindings,$accepted,$clock),$accepted,$features,$clock);
$writes=0;
$writer=new RenewalWriter($binding,$features,$accepted,fn()=>$engine,static function($origin,$command,$params,$ms)use(&$writes){
    same('renewDomain',$command,'Only the original renewal dispatch');$writes++;
    return json_encode(['request'=>['operation'=>'renewDomain'],'reply'=>['code'=>300,'detail'=>'synthetic','domain'=>'native-history-placeholder.com','order_amount'=>'8.95']]);
});
$server=$holding->service->product->server;
foreach(['domains_billing_enabled','domains_manual_renewals_enabled'] as $key){$server->settings()->updateOrCreate(['key'=>$key],['value'=>true,'type'=>'boolean']);}
$clock->instant=new DateTimeImmutable('2027-09-27T12:00:00Z');activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$ports);
// Observe the actual synthetic annual cost through the current writer; revisions are not fixed fixture constants.
$quote=new Query($binding,['com'],'renew');
$ports->apply(new FeedObserved($binding,'com',[new Cost('renew',1,true,'8.9500',CostUnit::TermTotal,'synthetic',$clock->now(),$clock->now()->modify('+30 days'))]),$ports->readOffers($quote,Context::Staff)[0]->revision);
same('8.9500',$ports->loadBatch([$quote],Context::Holder)[0][0]->costPrice($clock->now())->wholesale,'Support recovery starts from the current normalized annual cost');
$bill=$billing->invoice($holding->id,$user);
$renewal=Operation::where('invoice_id',$bill->id)->sole();App\Helpers\ExtensionHelper::addPayment($bill,null,$renewal->amount);Cache::flush();
$clock->instant=new DateTimeImmutable('2027-10-16T12:00:00Z');
same('pending',$engine->run($renewal->id,$writer)->state,'No-ID acknowledged renewal is not completed');$renewal->refresh();$attempt=renewalRecord($renewal);
$wire->historyId='902';$wire->expiry='2028-10-18';$wire->historyAction='renewal';$wire->historyDate='2027-10-16 05:00:01';
$clock->instant=$clock->now()->modify('+25 hours');
// Without accepted renewal history (a Live deployment with no saved setting) only the registrar's answer can place the order.
$environment=config('domains.namesilo_account.environment');config(['domains.namesilo_account.environment'=>'live']);
expect(RegistrarAnswers::eligible($renewal,$clock->now()),'A sealed no-ID NameSilo renewal can receive support evidence');
$staff=commerceUser();$role=App\Models\Role::create(['name'=>'Renewal answers','permissions'=>['admin.domains.view','admin.domains.manage-policy','admin.domains.settings.enom_answer']]);$staff->update(['role_id'=>$role->id]);
app()->instance(Clock::class,$clock);app()->instance(AccountBindings::class,$renewBindings);
$review=new Review($staff->id,$server->id,null,'enom_answer',Review::ticket($staff->id,$server->id,null,'enom_answer',Review::stamp($server->id,null)),'Record exact synthetic renewal answer');
(new StaffSettingsWrites($renewBindings))->run($review,['operation_id'=>$renewal->id,'attempt_hash'=>RegistrarAnswers::identity($renewal),'outcome'=>'accepted',
    'order_reference'=>'902','processed_at'=>'2027-10-16T05:00:01-07:00','case_reference'=>'synthetic-renewal-case',
    'evidence'=>'Registrar confirmed the exact account, renewal, order and processing time with UTC offset.','confirmed'=>true],$clock->now());
same($attempt,renewalRecord($renewal),'Recording support evidence preserves the original renewal attempt');
same('2027-10-18',$holding->fresh()->provider_expires_at->format('Y-m-d'),'A support answer alone does not extend expiry');
$wire->commands=[];$completion=new RenewalCompletion($renewBindings,$clock);
$wire->expiry='2027-10-18';$wire->orderCredit=['credited_amount'=>'8.95','credited_date'=>'2027-10-16 05:01:00'];
$creditedOrder=$completion->run($renewal->id);
expect(in_array('orderDetails',$wire->commands,true),'Renewal recovery receives the exact credited NameSilo order');
same(['pending',null],[$creditedOrder->state,renewalObservation($creditedOrder)],
    'A credited renewal order with unchanged expiry cannot establish positive renewal proof');
$wire->commands=[];$wire->expiry='2028-10-18';$wire->orderCredit=[];Cache::flush();
same('succeeded',$completion->run($renewal->id)->state,'Exact readback completes the supported renewal without history acceptance');
expect(!in_array('listOrders',$wire->commands,true),'Exact order support uses no history enumeration');
same('2028-10-18',$holding->fresh()->provider_expires_at->format('Y-m-d'),'Only read-confirmed expiry advances');
expect(RenewalAuthority::completed($renewal->fresh(),$holding->fresh(),$binding),'Completed support renewal reconstructs its authority');
config(['domains.namesilo_account.environment'=>$environment]);
$engine->run($renewal->id,$writer);same(1,$writes,'Support recovery never dispatches the renewal twice');
echo "Registrar renewal answer requires exact readback and never repeats a sent renewal.\n";$nativeSuccessful=true;
