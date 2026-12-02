<?php
// Paid NameSilo renewal setup and readback shared by native and ZIP tests; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/namesilo-no-id-registered.php';
// The installed catalogue scheduler is shared by billing and staff release in this explicit fixture composition.
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class,new \Paymenter\Extensions\Servers\Domains\Services\AccountReadBudget($clock,48));
require_once __DIR__.'/namesilo-account-guard.php';require_once __DIR__.'/renewal-attempts.php';
nameSiloGuardExpected($binding,'expected@example.com');
use Illuminate\Support\Facades\{Cache, Queue};
use Paymenter\Extensions\Servers\Domains\Data\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, DomainBilling, HolderPricing, NativeDomainGuard, RenewalAcceptance, RenewalAuthority, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RenewalWriter;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAdmission, RenewalCompletion, RenewalExecution};
$renewBindings = new AccountBindings($registry); $authority = new RenewalAuthority($renewBindings, $clock,offers: $GLOBALS['caps']??null);
$guard = new NativeDomainGuard(new HolderPricing($prices), $clock); $guard->boot(); Queue::fake();
$billing = new DomainBilling($bindings, $guard, $clock,catalogue: $GLOBALS['caps']??null); $holding = $result->domain->fresh();
$accepted = new RenewalAcceptance($binding, true, true, 25); $features = new WriteFeatures(renewal:true);
$engine = new RenewalExecution($renewBindings,$authority,new RenewalAdmission($authority,$renewBindings,$accepted,$clock),$accepted,$features,$clock);
$accountGuard=(object)['email'=>'expected@example.com','id'=>'900','default'=>'1','mode'=>'singleton','reads'=>0];
$writes = 0;
$writer = new RenewalWriter($binding,$features,$accepted,fn ()=>$engine,static function ($origin,$command,$params,$ms) use (&$writes,$accountGuard) {
    same(0,Illuminate\Support\Facades\DB::transactionLevel(),'NameSilo wire outside locks'); same('https://ote.namesilo.com/apibatch',$origin,'Fixed background test route');
    if($command==='contactList'&&$params===[]){return nameSiloGuardWire($accountGuard);}
    same('renewDomain',$command,'Named renewal only'); same(['domain'=>'native-history-placeholder.com','years'=>1,'auto_renew'=>0],$params,'Explicit annual renewal and auto-renew off, no card/restore overrides');
    $writes++; return json_encode(['request'=>['operation'=>'renewDomain'],'reply'=>['code'=>300,'detail'=>'synthetic','domain'=>'native-history-placeholder.com','order_amount'=>'8.95']]);
});
$completion = new RenewalCompletion($renewBindings,$clock);
$server = $holding->service->product->server;
$server->settings()->updateOrCreate(['key'=>'domains_manual_renewals_enabled'],['value'=>true,'type'=>'boolean']);
$observeRenewal = static function () use ($clock,$ports,$binding): void {
    activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$ports);
    $q=new Paymenter\Extensions\Servers\Domains\Catalogue\Query($binding,['com'],'renew');
    $cost=new Paymenter\Extensions\Servers\Domains\Catalogue\Cost('renew',1,true,'8.9500',Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,'synthetic',$clock->now(),$clock->now()->modify('+30 days'));
    $ports->apply(new Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($binding,'com',[$cost]),$ports->readOffers($q,Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
};

$paidRenewal = static function (int $year) use ($clock,$observeRenewal,$billing,$holding,$user,$wire): Operation {
    $clock->instant = new DateTimeImmutable($year.'-09-27T12:00:00Z');
    $observeRenewal();
    $bill = $billing->invoice($holding->id,$user);
    $renewal = Operation::where('invoice_id',$bill->id)->sole();
    App\Helpers\ExtensionHelper::addPayment($bill,null,$renewal->amount);
    Cache::flush();
    $wire->commands = [];
    $clock->instant = new DateTimeImmutable($year.'-10-16T12:00:00Z');
    return $renewal;
};
$observeCompletedRenewal = static function (int $year, string $orderId) use ($wire,$clock,$binding): void {
    $wire->historyId = $orderId;
    $wire->expiry = ($year+1).'-10-18';
    $wire->historyAction = 'renewal';
    $wire->historyDate = $clock->now()->setTimezone(new DateTimeZone('America/Los_Angeles'))->modify('+1 second')->format('Y-m-d H:i:s');
    Paymenter\Extensions\Servers\Domains\Services\HistoryAcceptances::save(new HistoryAcceptance($binding,'America/Los_Angeles',0,86400,'namesilo_renewal_v1'));
    same('namesilo_registration_v1',Paymenter\Extensions\Servers\Domains\Services\HistoryAcceptances::load($binding)->vocabulary,'Renewal acceptance preserves registration recovery');
    $clock->instant = $clock->now()->modify('+301 seconds');
};
$completeRenewal = static function (Operation $renewal) use ($completion,$holding): Operation {
    $completed = $completion->run($renewal->id);
    same('succeeded',$completed->state,'Accepted renewal history and owned expiry complete no-ID renewal');
    same(null,$holding->fresh()->provider_domain_id,'No invented provider domain ID');
    same(null,$renewal->fresh()->getRawOriginal('attempt'),'Original nonpremium evidence remains on registration only');
    return $completed;
};
