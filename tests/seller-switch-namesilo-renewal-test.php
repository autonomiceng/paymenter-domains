<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/namesilo-no-id-registered.php';
require __DIR__.'/Support/lifecycle-scenarios.php';
use App\Helpers\ExtensionHelper;
use App\Models\{BillingAgreement, Gateway, Invoice, Role};
use Illuminate\Support\Facades\{Cache, DB, Queue};
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, HistoryAcceptances, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation, Price, SalesPolicy};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, DomainStates};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{HoldingLocks, NativeDomainGuard};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\PayCheck;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\RenewalReminders;
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{AutoPayAuthorization, DomainBilling, RenewalCycles};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RenewalWriter;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAdmission, RenewalCompletion, RenewalExecution};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory as Inventory;
require __DIR__.'/Support/money-receipt.php';
class NameSiloRenewalGateway extends MoneyReceiptGateway
{
    public function chargeDomainsRenewal(Invoice $invoice): bool
    {
        if (!app(AutoPayAuthorization::class)->renewalAutoPayContext($invoice->id)) { return false; }
        ExtensionHelper::addPayment($invoice, null, $invoice->remaining); return true;
    }
}
class_alias(NameSiloRenewalGateway::class, 'Paymenter\\Extensions\\Gateways\\AeStripe\\AeStripe');
Queue::fake();
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class, $clock);
$card = Gateway::create(['name' => 'Synthetic', 'extension' => 'AeStripe', 'type' => 'gateway', 'enabled' => true]);
$result->domain->service->update(['billing_agreement_id' => BillingAgreement::create(['user_id' => $user->id, 'gateway_id' => $card->id, 'name' => 'Synthetic', 'external_reference' => 'synthetic'])->id]);
$renewBindings = new AccountBindings($registry); $authority = new RenewalAuthority($renewBindings, $clock,offers: $GLOBALS['caps']??null);
$guard = new NativeDomainGuard(new HolderPricing(), $clock); $guard->boot();
$billing = new DomainBilling($bindings, $guard, $clock,catalogue: $GLOBALS['caps']??null); $cycles = new RenewalCycles($bindings, $clock); $holding = $result->domain->fresh();
$accepted = new RenewalAcceptance($binding, true, true, 25); $features = new WriteFeatures(renewal: true);
$engine = new RenewalExecution($renewBindings, $authority, new RenewalAdmission($authority, $renewBindings, $accepted, $clock), $accepted, $features, $clock);
$writes = 0; $loseResponse = false; $duringSend = null; $sendSwitches = 0;
$writer = new RenewalWriter($binding, $features, $accepted, fn () => $engine, static function ($origin, $command, $params, $timeout) use (&$writes, &$loseResponse, &$duringSend) {
    same(0, DB::transactionLevel(), 'Renewal send outside locks'); expect($timeout > 0 && $timeout <= 25000, 'Bounded send');
    same('https://ote.namesilo.com/apibatch', $origin, 'Original NameSilo route'); same('renewDomain', $command, 'Only holder renewal');
    same(['domain' => 'native-history-placeholder.com', 'years' => 1, 'auto_renew' => 0], $params, 'Fixed annual term with explicit auto-renew off'); $writes++;
    if ($duringSend) { $hook = $duringSend; $duringSend = null; $hook(); }
    if ($loseResponse) { throw new RuntimeException('Synthetic response loss'); }
    return json_encode(['request' => ['operation' => $command], 'reply' => ['code' => 300, 'detail' => 'synthetic', 'domain' => 'native-history-placeholder.com', 'order_amount' => '8.95']]);
});
$completion = new RenewalCompletion($renewBindings, $clock);
foreach (['domains_billing_enabled', 'domains_manual_renewals_enabled'] as $key) { $holding->service->product->server->settings()->updateOrCreate(['key' => $key], ['value' => true, 'type' => 'boolean']); }
$observeRenewal = static function () use ($clock,$ports,$binding): void {
    activeCommerceFacts($clock->now(),$clock->now()->modify('+30 days'),$ports);
    $q=new Paymenter\Extensions\Servers\Domains\Catalogue\Query($binding,['com'],'renew');
    $cost=new Paymenter\Extensions\Servers\Domains\Catalogue\Cost('renew',1,true,'8.9500',Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,'synthetic',$clock->now(),$clock->now()->modify('+30 days'));
    $ports->apply(new Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($binding,'com',[$cost]),$ports->readOffers($q,Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
};
$staff = commerceUser(); $role = Role::create(['name' => 'Cycle funding', 'permissions' => ['admin.domains.manage', 'admin.domains.fund']]); $staff->update(['role_id' => $role->id]);
foreach (['paid', 'cap-exact-unknown', 'cap-over'] as $cycle => $case) {
    $year = 2027 + $cycle; $clock->instant = new DateTimeImmutable($year.'-09-27T12:00:00Z');
    $observeRenewal();
    scenarioRetained($holding, static fn () => scenarioSwitch($fixturePorts, $tlds[0]->server_id));
    if ($case === 'paid') {
        config(['domains.namesilo_test.renewal' => false]);
        try { $billing->invoice($holding->id, $user); throw new LogicException('Renewals off must refuse a new invoice'); }
        catch (Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible $e) { same(Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::BillingOff, $e->reason, 'An account that cannot send renewals gets no new invoice'); }
        config(['domains.namesilo_test.renewal' => true]);
        // NameSilo stops at 17:00 on 16 October in Los Angeles, so nobody can order one that day: not the owner, the schedule or staff.
        $day = static fn (string $at) => new DateTimeImmutable($at, new DateTimeZone('America/Los_Angeles'));
        foreach ([Inventory::ISSUE_DAYS => BillingCalendar::MIN_DUE + 1, Inventory::DUE_DAYS => BillingCalendar::MIN_DUE] as $key => $days) { $holding->service->product->server->settings()->updateOrCreate(['key' => $key], ['value' => $days, 'type' => 'integer']); }
        $clock->instant = $day('2027-10-16T09:00:00');
        foreach (['owner page' => fn () => $billing->renewalChoices($holding->fresh()), 'owner' => fn () => $billing->invoice($holding->id, $user), 'schedule' => fn () => $billing->invoice($holding->id)] as $who => $order) {
            try { $order(); $reason = null; } catch (Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeIneligible $e) { $reason = $e->reason; }
            same(Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason::OutsideCalendar, $reason, 'Too late for the '.$who);
        }
        same([], $cycles->complimentaryOptions($holding->id, $staff)['terms'], 'Staff get no renewal to fund');
        commerceReject(fn () => $cycles->complimentary($holding->id, $staff, 1, new Money('8.95', 'USD'), 'staff_reviewed'));
        same(0, Operation::where('domain_id', $holding->id)->where('action', 'renew')->count(), 'No order that cannot be sent');
        $clock->instant = $day('2027-10-15T09:00:00');
        same('2027-10-15', $billing->renewalChoices($holding->fresh())['order_by'], 'The page names the last day');
        // The tightest calendar allowed still leaves Auto Pay its day.
        $clock->instant = $day('2027-10-18T12:00:00')->modify('-'.(BillingCalendar::MIN_DUE + 1).' days');
        same('paid', $billing->invoice($holding->id)?->fresh()->status, 'Auto Pay collects the scheduled invoice');
    }
    $bill = $billing->invoice($holding->id, $user); $op = Operation::where('invoice_id', $bill->id)->sole();
    same($tlds[0]->server_id, SalesPolicy::where('tld', 'com')->sole()->server_id, 'Enom sells while NameSilo renews');
    same($tlds[1]->server_id, $op->server_id, 'Debt binds original NameSilo account');
    if ($case !== 'paid') {
        // NameSilo takes no renewal in the last day before expiry, so from then on nothing takes or asks for this payment.
        $ordered = $clock->instant; $payable = [];
        foreach (['23:59:59' => -2, '00:00:00' => -1] as $time => $day) {
            $now = $clock->instant = new DateTimeImmutable($year.'-10-18T'.$time.'Z '.$day.' days'); $d = $holding->fresh();
            $payable[] = [(new PayCheck($bindings, $clock))->held($bill->fresh())['why'] ?? null, DomainStates::renewalInvoice($d, DomainStateInputs::one($d), $now)['action'],
                DB::transaction(static function () use ($d, $now, $bindings) { $alerts = []; return RenewalReminders::plan(HoldingLocks::take($d), (object) ['before_days' => '[3]', 'after_days' => '[]'], $now, $alerts, $bindings)['data']['invoice'] ?? null; })];
        }
        same([[null, 'pay', true], ['deadline', null, null]], $payable, 'The invoice is payable until NameSilo\'s last moment'); $clock->instant = $ordered;
        $cycles->retireUnpaid($op->id);
        $op = $cycles->complimentary($holding->id, $staff, 1, new Money($case === 'cap-over' ? '8.94' : '8.95', 'USD'), 'staff_reviewed');
        same(null, $op->invoice_id, 'Complimentary cycle creates no replacement debt');
    }
    $clock->instant = new DateTimeImmutable($year.'-10-16T12:00:00Z'); Cache::flush();
    $observeRenewal();
    $loseResponse = $case === 'cap-exact-unknown'; $before = $writes; $money = scenarioMoney();
    $switchesBefore = $sendSwitches;
    $duringSend = static function () use (&$sendSwitches, $fixturePorts, $tlds): void {
        same($tlds[0]->server_id, SalesPolicy::where('tld', 'com')->sole()->server_id, 'Enom still sells at NameSilo send entry');
        scenarioSwitch($fixturePorts, $tlds[1]->server_id); $sendSwitches++;
    };
    $sent = $engine->run($op->id, $writer); $loseResponse = false;
    same($switchesBefore + ($case === 'cap-over' ? 0 : 1), $sendSwitches, 'Seller callback runs exactly at an admitted write: '.$sent->state.' '.$sent->safe_code);
    $duringSend = null;
    same($case === 'cap-over' ? 'held' : ($case === 'paid' ? 'pending' : 'uncertain'), $sent->state, 'Non-default NameSilo '.$case.' result: '.$sent->state.' '.$sent->safe_code);
    same($before + ($case === 'cap-over' ? 0 : 1), $writes, 'One capped NameSilo send');
    same($money, scenarioMoney(), 'No supplemental debt or duplicate payment');
    $calls = $wire->calls;
    foreach ([0, null, 1, 0] as $seller) {
        scenarioRetained($holding, static function () use ($fixturePorts, $tlds, $seller, $engine, $writer, $op): void {
            scenarioSwitch($fixturePorts, $seller === null ? null : $tlds[$seller]->server_id); $engine->run($op->id, $writer);
        });
    }
    same($calls, $wire->calls, 'Pending/unknown/held cycles never reread or replay on seller change');
    same($before + ($case === 'cap-over' ? 0 : 1), $writes, 'Unknown response cannot purchase another year');
    same($money, scenarioMoney(), 'Held, pending and unknown replay preserves every financial row');
    if ($case === 'cap-over') { continue; }
    $wire->historyId = (string) (902 + $cycle); $wire->expiry = ($year + 1).'-10-18'; $wire->historyAction = 'renewal'; $wire->historyDate = $year.'-10-16 05:00:01';
    HistoryAcceptances::save(new HistoryAcceptance($binding, 'America/Los_Angeles', 0, 86400, 'namesilo_renewal_v1'));
    $clock->instant = $clock->now()->modify('+601 seconds');
    same('succeeded', $completion->run($op->id)->state, 'Original history resolves paid or complimentary unknown without replay');
    same(($year + 1).'-10-18', $holding->fresh()->provider_expires_at->format('Y-m-d'), 'One verified annual advance');
    same(null, $holding->service->fresh()->expires_at, 'Native expiry stays null'); same($money, scenarioMoney(), 'History completion preserves native finance');
}
same(['namesilo'], Domain::query()->distinct()->pluck('registrar_key')->all(), 'Only NameSilo holdings throughout');
echo "NameSilo non-default paid/complimentary renewals, cap refusal and unknown recovery passed\n"; $nativeSuccessful = true;
