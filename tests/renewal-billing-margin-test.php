<?php
// Enom 444f31c/b561b9f domain-billing and billing-integration scenarios; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/Support/reconciliation-fixture.php';
use App\Models\{Invoice, Service};
use Illuminate\Support\Facades\{Artisan, DB, Queue};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation, Price};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;

$guard = new NativeDomainGuard(new HolderPricing(), $clock); $guard->boot(); $guard->boot();
$billing = new DomainBilling($bindings, $guard, $clock,catalogue: $GLOBALS['caps']??null); Queue::fake();
$server = $product->server; $setting = static fn ($key, $value) => fixtureRules($server, [$key => $value]);
$tld=$tlds[0]->fresh();
$holderBinding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$server->id)->sole());
$renewQuery=new \Paymenter\Extensions\Servers\Domains\Catalogue\Query($holderBinding,['com'],'renew');
// A separate real completed domain exercises scheduled issue and bill+alert below wholesale.
$bindings->setProcessing($server->id, true, syntheticActivation());
$tld->update(tldColumns(['enabled' => true, 'register_enabled' => true, 'renew_enabled' => true],$tld)); activeFixtureRepublish($fixturePorts,$fixtureClock,$tld); activeFixtureRepublish($fixturePorts,$fixtureClock,$tld->id, $now);
activeFixtureSeller($fixturePorts,'com',(int)\Paymenter\Extensions\Servers\Domains\Models\SalesPolicy::where('tld','com')->value('revision'), $server->id, true, true);
Carbon\Carbon::setTestNow(); Carbon\CarbonImmutable::setTestNow();
[$next] = $prepare(placeholderComFixtureName('billing-below-placeholder.com')); same('succeeded', $reconcile->run($next->id)->state, 'Second real anchor completed');
$clock->instant = new DateTimeImmutable('2027-09-26T12:00:00Z');
commerceReject(fn () => $billing->invoice($next->domain_id));
$freshCost=new \Paymenter\Extensions\Servers\Domains\Catalogue\Cost('renew',1,true,'8.0000',\Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,'synthetic',$clock->now(),$clock->now()->modify('+2 days'));
$ports->apply(new \Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($holderBinding,'com',[$freshCost]),$ports->readOffers($renewQuery,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
$ports->apply(\Paymenter\Extensions\Servers\Domains\Catalogue\Edit::retainRenewal($holderBinding,'com','1.00'),$ports->readOffers($renewQuery,\Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
$clock->instant = new DateTimeImmutable('2027-09-27T00:00:00Z');
// Scheduled invoices follow Registrar requests on the site's own TEST account: off sends none, on asks for nothing else.
$refused = static function (\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason $reason, string $why, ?App\Models\User $owner = null) use ($billing, $next): void {
    try { $billing->invoice($next->domain_id, $owner); throw new LogicException('New invoice must refuse'); }
    catch (\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible $e) { same($reason, $e->reason, $why); }
};
$billingOff = static fn (?App\Models\User $owner = null) => $refused(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::BillingOff, 'Site account that cannot send gets no new invoice', $owner);
config(['domains.enom_identity.environment' => 'test']);
$bindings->setProcessing($server->id, false);
$refused(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::ProcessingOff, 'Registrar requests off: no scheduled invoice');
same(0, Operation::where('domain_id', $next->domain_id)->where('action', 'renew')->count(), 'Requests off leaves no renewal behind');
$bindings->setProcessing($server->id, true, syntheticActivation());
// A TEST holding on a Live site never sends, so neither billing path may start a new invoice.
config(['domains.enom_identity.environment' => 'live']); $setting('early_renewal', true); $billingOff(); $billingOff($user); $setting('early_renewal', false);
config(['domains.enom_identity.environment' => 'test']);
$bill = $billing->invoice($next->domain_id); // Requests on is all a scheduled invoice asks: no approval or billing choice is saved here.
$bindings->setProcessing($server->id, false); config(['domains.enom_identity.environment' => 'live']);
same($bill->id, $billing->invoice($next->domain_id)->id, 'An issued invoice stays payable while requests are off and the account cannot send');
config(['domains.enom_identity.environment' => null]); $bindings->setProcessing($server->id, true, syntheticActivation());
$low = Operation::where('invoice_id', $bill->id)->sole();
same('Domain renewal: billing-below-placeholder.com (1 year, Oct 18, 2027 to Oct 18, 2028)', $bill->items->sole()->description, 'Annual renewal dates');
same('1.00', $low->amount, 'Below-cost renewal invoices without floor, subsidy or hold: '.$low->amount);
StoredWait::unpaid($low,'pending')->check('Below-cost obligation remains billable');same('pending',$bill->fresh()->status,'Below-cost obligation remains billable');
same('below_cost', $next->domain->fresh()->observation['renewal_price_alert']['code'], 'Fresh below-cost margin alerts staff');
same($bill->id, $billing->invoice($next->domain_id)->id, 'Repeated scheduled run is idempotent');
foreach ([App\Jobs\Server\CreateJob::class, App\Jobs\Server\UnsuspendJob::class,
    Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::class] as $job) { Queue::assertNotPushed($job); }
echo "Below-cost native renewal billing passed\n"; $nativeSuccessful=true;
