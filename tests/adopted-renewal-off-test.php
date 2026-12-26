<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Renewal turned off for an imported domain: a later native renewal stop is accepted without disabling management, and
// saved-method collection is skipped. Each case starts from the same committed import.
require __DIR__.'/Support/adoption-confirm.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Models\BillingAgreement;
use App\Models\Gateway;
use App\Models\Invoice;
use App\Models\ServiceCancellation;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\DomainBilling;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
extract(adoptionCommitFixture());
$cases = [];
$cases['renewal-stop'] = static function () use ($reader, $target, $context, $commit, $staff, $service, $clock, $bindings, $guard): void {
$r = $reader->preview($target, $context); $a = $r;
$d = $commit->confirm($a->ticket(), $staff);
same(0, ServiceCancellation::count(), 'Renewal-on adoption has no cancellation');
$money = scenarioMoney();
$c = ServiceCancellation::create(['service_id' => $service->id, 'type' => 'end_of_period', 'reason' => 'Customer stops next renewal']);
same('end_of_period', $c->fresh()->type, 'Adopted customer can stop renewal before first renewal');
staffPanel(); \Illuminate\Support\Facades\Auth::login($staff);
$d->update(['observation' => ['adoption_review' => ['inside_issue_window' => true]]]);
$facts = \Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::for($d->fresh());
same(['Off', 'Cancels at period end'], [$facts['Renewal']['value'], $facts['Renewal']['sub']], 'Later stop is the customer cancellation, not the import intent');
expect(!isset($facts['Next invoice']), 'Later stop reads as one state');
$l = DB::transaction(fn () => HoldingLocks::take($d));
expect(RenewalStop::stopped($l), 'Later native cancellation stops future renewal');
expect(!RenewalStop::blocksExisting($l), 'End-of-period stop does not disable domain management');
$clock->time = new DateTimeImmutable('2027-09-29T00:00:00Z');
same(null, (new DomainBilling($bindings, $guard, $clock,catalogue: $GLOBALS['caps']??null))->invoice($d->id), 'Next scheduled billing honors later cancellation');
same($money, scenarioMoney(), 'Later cancellation makes no charge and preserves history');
echo "Renewal-on adoption accepts later native renewal stop without disabling management\n";
};
$cases['autopay-off'] = static function () use ($owner, $service, $reader, $target, $context, $commit, $staff, $clock, $bindings, $guard): void {
class AdoptedAutoPayGateway
{
    public static int $calls = 0;
    public function __construct(array $settings) {}
    public function charge(Invoice $i, $amount, BillingAgreement $a): bool { self::$calls++; throw new LogicException('No charge permitted'); }
}
class_alias(AdoptedAutoPayGateway::class, 'Paymenter\\Extensions\\Gateways\\AdoptedAutoPayDouble\\AdoptedAutoPayDouble');
$g = Gateway::create(['name'=>'Synthetic', 'extension'=>'AdoptedAutoPayDouble', 'type'=>'gateway', 'enabled'=>true]);
$agreement = BillingAgreement::create(['user_id'=>$owner->id,'gateway_id'=>$g->id,'name'=>'Synthetic','external_reference'=>'synthetic']);
$service->update(['billing_agreement_id'=>$agreement->id]);
// Retained end-of-period intent predates adoption, matching the native-intent fixture.
Illuminate\Support\Facades\DB::table('service_cancellations')->insert(['service_id'=>$service->id,'type'=>'end_of_period',
    'reason'=>'Synthetic renewal off','created_at'=>now(),'updated_at'=>now()]);
$r = $reader->preview($target, $context); $a = $r;
expect($a->evidence['do_not_renew'], 'Preview retains adopted renewal Off');
$d = $commit->confirm($a->ticket(), $staff);
$clock->time = new DateTimeImmutable('2027-09-29T00:00:00Z');
$before = scenarioMoney();
// With Registrar requests on, scheduled invoices go out: only the imported stop keeps this one back.
Illuminate\Support\Facades\DB::table('domains_accounts')->where('server_id', $d->server_id)->update(['processing_enabled'=>true]);
same(null, (new DomainBilling($bindings,$guard,$clock,catalogue: $GLOBALS['caps']??null))->invoice($d->id), 'Scheduled adopted renewal Off creates no debt');
same($before, scenarioMoney(), 'Adopted renewal Off preserves native money');
same(0, AdoptedAutoPayGateway::$calls, 'Saved method never charged for adopted renewal Off');
echo "Committed adopted renewal Off skips saved-method collection.\n";
};
nativeFixtureCases($cases, compact('clock', 'bindings', 'staff', 'service'));
echo "An imported domain with renewal off is never charged and keeps its management.\n"; $nativeSuccessful = true;
