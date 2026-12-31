<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// What a host panel or theme calls directly (docs/design/layout.md, "What a host panel or theme uses"). A renamed method,
// property or result key fails here instead of in the host. Keep the two lists together.
require __DIR__.'/Support/staff-operation-fixture.php';
require __DIR__.'/Support/staff-card.php';
require __DIR__.'/Support/storefront.php';

use App\Models\Invoice;
use Illuminate\Support\Facades\{Auth, DB};
use Illuminate\Support\{Once, Str};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\PolicyEndings;
use Paymenter\Extensions\Servers\Domains\Contracts\{DnsChanges, DomainChanges, Reads};
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{NativePresenter, OwnedDomains};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerPorts;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceTotals;
use Paymenter\Extensions\Servers\Domains\Money\Returns\StaffRefund;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, StaffTime, TermChoice};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionRetirement, PayCheck};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\{CartAdmission, CartCheckoutRefresh, CartNotice};

$has = static function (string $from, array|object|null $result, string ...$keys): void {
    $found = array_keys(is_object($result) ? get_object_vars($result) : (array) $result);
    same([], array_values(array_diff($keys, $found)), $from.' keeps every key a host reads');
};
$named = static fn (string $label): string => placeholderComFixtureName('host-'.$label.'-placeholder.com');
require dirname(__DIR__).'/Domains/routes/web.php';
require dirname(__DIR__).'/Domains/routes/owned.php';
storefrontViews();
Auth::setUser($user);

// PolicyEndings and Storefront: search, prices and what a new cart line needs.
$store = activeFixtureStorefront($offers, $native, $bindings, $eligibility, $clock);
same('example.org', $store::typedDomain(' WWW.Example.ORG. '), 'Hosting and search check the same typed domain');
DB::beginTransaction(); $tlds[0]->newQuery()->whereKey($tlds[0]->id)->update(['tld' => 'example']);
same('www.example', $store::typedDomain('www.example'), 'Keep a domain whose name is www'); DB::rollBack();
$open = $named('open');
$ending = PolicyEndings::parse($open)['tld'];
$has('endings()', collect($store->endings())->firstWhere('tld', $ending), 'tld', 'terms', 'transfer', 'testEnvironment');
$found = $store->check($open, false, true);
same('available', $found['status'], 'An open name is available');
$has('check()', $found, 'term', 'terms', 'facts', 'transferEnding');
$has('check() facts', $found['facts'], 'currency', 'totals', 'plans');
$beforeTransfer=config()->getMany(['domains.enom_identity.environment']);
fixtureTestTransfers($tlds[0]->server_id);
$transfer = $store->transferForRegistered($open);
same('transferable', $transfer['status'], 'A registered name can transfer');
$has('transferForRegistered()', $transfer, 'label', 'price');
$offer = $store->offer($ending, 'register', 1);
$has('offer()', $offer, 'product', 'plan', 'price');
$facts = $store->termFacts($offer['product'])['facts'];
$has('termFacts()', $facts, 'currency', 'totals', 'plans');
same(null, $facts->registrationSaving(), 'Two terms at one yearly price save nothing');
$plans = $store->checkoutPlans($offer['product']);
same(array_keys($facts->totals), $plans->pluck('billing_period')->all(), 'checkoutPlans() returns the native plan of each term on sale');
$cents = (string) $facts->totals[1];
$config = $store->registrationConfig($open, $cents);
same([$open, $cents], [$config['domain'], $config['domains_quoted_total']], 'registrationConfig() keeps the native cart keys');

// TermChoice: a cart line's terms in the words search uses.
$cart = commerceCart($user);
$line = commerceAdd($cart, $offer['product'], $named('line'));
same($found['terms'][1], TermChoice::cartTotal($line, $line->plan), 'cartTotal() is the price search showed');
same(null, TermChoice::cartSaving($line, $plans), 'cartSaving() agrees with registrationSaving()');
expect(TermChoice::years(5) !== '', 'years() words a term');
expect(is_string(TermChoice::renewal($facts)), 'renewal() is the price beside a first year at another price');

// NativePresenter: an owner's domains by service and by invoice.
$ports = new OwnerPorts(static fn ($binding) => new Management($binding, static fn () => throw new LogicException('Presenting a domain never calls a registrar')));
$presenter = new NativePresenter(new OwnedDomains($clock, $ports), $native, new HolderPricing($caps));
$read = static fn ($op) => $presenter->service($user, (int) $op->service_id);
// An order bought before the phone was required holds until its owner completes it.
$phone = $user->properties()->where('key', 'phone')->sole();
$phone->update(['value' => '']);
$setup = $new($named('setup'));
ContactRecovery::hold($setup->id);
$phone->update(['value' => '(206) 555-0100']);
$dto = $read($setup);
$has('service()', $dto, 'name', 'status', 'tone', 'statusReason', 'expiry', 'daysLeft', 'renewal', 'renewalPrice', 'renewalOff', 'renewalDue',
    'renewalInvoice', 'renewNow', 'autoPay', 'order', 'actions', 'transfer', 'rejectedAcquisition', 'departureSuspected', 'testEnvironment', 'demo');
same(['registration', 'paid', 'setup_required'], [$dto->order['kind'], $dto->order['state'], $dto->order['next']], 'A paid order that waits for its owner');
$has('service() actions', $dto->actions, 'show', 'setup');
$dto = $read($new($named('code'), paid: false, action: 'transfer', code: false));
same([true, 'unpaid'], [$dto->transfer['open'], $dto->order['state']], 'An unpaid transfer takes its auth code');
$has('service() actions', $dto->actions, 'code');
$dto = $read($new($named('paid-code'), action: 'transfer', code: false));
// order-payment-test.php checks which step `next` names here.
$has('service() order of a paid transfer', $dto->order, 'next');
$reserved = $setup->domain->domain;
$has('check() of a taken name', $store->check($reserved, false, true), 'status', 'transferEnding');
$has('transferForRegistered() refusal', $store->transferForRegistered($reserved), 'status', 'label', 'message', 'support', 'register');

$closed = $new($named('closed'), paid: false);
DB::transaction(fn () => Invoice::findOrFail($closed->invoice_id)->update(['status' => 'cancelled']));
DB::table('services')->where('id', $closed->service_id)->update(['status' => 'cancelled']);
(new AcquisitionRetirement($clock))->inspect($closed->domain_id);
$has('closedOrder()', $presenter->closedOrder($user, $closed->invoice->fresh()), 'text', 'link', 'name', 'invoice');
$outcome = $presenter->invoiceOutcome($user, (int) $closed->invoice_id);
$has('invoiceOutcome()', $outcome, 'lines', 'money', 'amount');
$has('invoiceOutcome() line', $outcome->lines[0], 'kind', 'domain');

config($beforeTransfer);
// StaffRefund: the form's quote, then its decision.
$staff->role->update(['permissions' => [...$all, 'admin.invoices.view', 'admin.invoice_transactions.update', Staff::COSTS, StaffHoldingReview::permission('stop')]]);
$sold = $new($named('refund'));
$payment = $sold->invoice->transactions()->sole();
DB::table('invoice_transactions')->where('id', $payment->id)->update(['gateway_id' => $card->id, 'transaction_id' => 'synthetic_host_refund']);
Auth::setUser($staff);
$quote = StaffRefund::quote($staff, (int) $sold->invoice_id, (int) $payment->id, 'staff:'.Str::uuid());
$has('quote()', $quote, 'ticket', 'refundable_minor', 'refusal', 'lines', 'currency');
$has('quote() line', $quote['lines'][$sold->invoice_item_id], 'domain', 'refusal', 'effect', 'cost', 'auto_renew_off', 'remaining_minor', 'suggested_minor');
StaffRefund::decide($staff, (int) $sold->invoice_id, (int) $payment->id, $quote['ticket'], [$sold->invoice_item_id => 200], 'Customer asked for a refund');
same([200], array_column(StaffCard::$returns, 'amount_minor'), 'decide() returns the amounts given by invoice line');
Auth::setUser($user);
$told = $presenter->invoiceHistory($user, (int) $sold->invoice_id);
$has('invoiceHistory()', $told[$sold->invoice_item_id][0], 'kind', 'outcome', 'title', 'lines', 'at', 'invoice');
same([], $presenter->invoiceHistory($staff, (int) $sold->invoice_id), 'invoiceHistory() is only for the invoice\'s own customer');

// A renewal with its invoice open.
[$renewal, $domain, , $bill] = $makeRenewal($named('renewal'), false);
$has('plannedRenewals()', Reads::plannedRenewals($user, [$domain->id])[$domain->id],
    'state', 'reason', 'planned_issue', 'planned_due', 'planned_charge', 'charge_state', 'credit_cover');
same([true, null], [is_string(InvoiceTotals::noteRefusal($bill)), InvoiceTotals::noteRefusal($closed->invoice->fresh())], 'noteRefusal() says why an open request takes no note');
$clock->instant = new DateTimeImmutable('2027-09-28T12:00:00Z');
$id = (int) $renewal->service_id;
same(route('invoices.show', $bill), $presenter->services($user, [$id])[$id]->renewNow['invoice'], 'services() links the open renewal invoice');
same([(int) $renewal->invoice_item_id => $id], $presenter->invoiceServices($user, (int) $bill->id), 'invoiceServices() maps each line to its service');
$has('invoice()', $presenter->invoice($user, (int) $bill->id)[$renewal->invoice_item_id], 'testEnvironment');

// A host shows the change and stores the opaque token separately, even when the old row and TTL are null.
app()->instance(OwnerPorts::class, $ports);
$domain = $domain->fresh();
$domain->observation = ObservationProjection::recordNameservers($domain,
    NameserverEvidence::observed(['dns1.name-services.com', 'dns2.name-services.com'], 'enom_getdns', $clock->now()));
ObservationRecords::save($domain, ['dns' => ['state' => 'complete', 'records' => []]], $clock->now(), $ports->forDomain($domain)->observationCapabilities());
$record = ['type'=>'A','name'=>'www','value'=>'192.0.2.1'];
$preview = DnsChanges::preview($user, $domain->id, null, $record);
$has('DNS preview()', $preview, 'state', 'change', 'token');
same('preview', $preview['state'], 'The owner can preview an addition');
expect(is_string($preview['token']) && $preview['token'] !== '', 'The token is a nonempty string');
$change = $preview['change'];
$has('DNS preview() change', $change, 'domain', 'before', 'after', 'in_use', 'ttl_seconds');
same([$domain->domain, null, $record['type'], $record['name'], $record['value'], true, null],
    [$change['domain'], $change['before'], $change['after']['type'], $change['after']['name'], $change['after']['value'],
        $change['in_use'], $change['ttl_seconds']],
    'The host sees an addition to the active list without a reported TTL');

// A host gets the same refusal shape on all three calls when the user does not own the domain.
$reference = bin2hex(random_bytes(32));
$refused = DnsChanges::preview($staff, $domain->id, null, $record);
same(['refused', 'not_owner'], [$refused['state'], $refused['reason']], 'Staff cannot preview a change as the owner');
$has('DNS submit()', DnsChanges::submit($staff, $domain->id, $reference, ''), 'state', 'operation_id', 'reason');
$has('DNS status()', DnsChanges::status($staff, $domain->id, $reference), 'state', 'operation_id', 'reason');

$dns = DomainChanges::Dns;
$has('Checked preview', $dns->preview($user, $user->id, $domain->id, ['after'=>$record]), 'kind', 'actor_id', 'owner_id', 'state', 'change', 'token');
$has('Checked submit', $dns->submit($user, $user->id, $domain->id, $reference, ''), 'kind', 'state', 'reason', 'next', 'operation_id');
$has('Checked lookup', $dns->status($user, $user->id, $domain->id, $reference), 'kind', 'state', 'reason', 'next', 'operation_id');
$has('Checked lookups', DomainChanges::statuses($user, [['kind'=>'dns','domain_id'=>$domain->id,'reference'=>$reference]])[$reference],
    'kind', 'state', 'reason', 'next', 'operation_id');

$auto = DomainChanges::AutoRenew;
$review = $auto->preview($user, $user->id, $domain->id, ['enabled'=>false]);
$has('Auto-renew preview', $review['change'], 'domain', 'before', 'after', 'charge_now', 'invoices', 'calendar', 'future_billing', 'auto_pay_method',
    'bill_on_next_scan', 'next_invoice', 'renew_now_by', 'renew_now_available');
$has('Auto-renew invoice', $review['change']['invoices'][0], 'invoice_id', 'number', 'status', 'due', 'years', 'expiry', 'currency',
    'total_minor', 'due_minor', 'effect', 'payment_state', 'processing', 'stop_auto_pay');

$renew = DomainChanges::RenewNow;
$offer = $renew->preview($user, $user->id, $domain->id, ['years'=>1]);
same('preview', $offer['state'], 'A host can point to the existing invoice');
$has('Renew now preview', $offer['change'], 'domain', 'requested_years', 'years', 'reused', 'invoice_id', 'number',
    'expiry', 'expected_expiry', 'status', 'due', 'order_by', 'currency', 'total_minor', 'due_minor', 'tax_minor',
    'annual_service_minor', 'payment_state', 'processing', 'auto_pay', 'charge_now', 'credit_applied_minor', 'regular_issue', 'early_close_at', 'earlier_invoices');
$receipt = $renew->submit($user, $user->id, $domain->id, $reference, $offer['token']);
$has('Renew now receipt', $receipt, 'state', 'kind', 'operation_id', 'invoice_id', 'event_id', 'reused');
same([$bill->id,true], [$receipt['invoice_id'],$receipt['reused']], 'The receipt identifies the invoice linked on the domain');

// An imported domain with an open renewal.
DB::table('domains_domains')->where('id', $domain->id)->update(['provenance' => 'adopted']);
same('pending', $read($renewal)->renewalInvoice['state'], 'An imported domain names its renewal invoice state');
$clock->instant = new DateTimeImmutable('2027-10-18T11:59:00Z');
$has('service() renewal', $read($renewal)->renewNow, 'status');
$payCheck = new PayCheck($bindings, $clock);
$has('held()', $payCheck->held($bill->fresh()), 'text', 'domain', 'name', 'short', 'reason');
same((int) $domain->id, $payCheck->held($bill->fresh())['domain'], 'held() names the domain record');
expect(DomainPage::EXPIRY_PENDING !== '', 'A host says what stands beside an expiry while a paid renewal is under way');
same([$bill->id => $payCheck->held($bill->fresh())], $payCheck->heldAmong(App\Models\Invoice::all()), 'heldAmong() gives the held invoices of a list by their id');

// Reads: a host's failed-job list asks whether the request was done after the failure.
$done = static fn () => Reads::requests([(int) $setup->id])[$setup->id]['completed_at'];
$has('requests()', Reads::requests([(int) $setup->id])[$setup->id], 'domain', 'action', 'label', 'completed_at');
Auth::setUser(staffUser([Staff::VIEW]));
$has('staffServiceStatuses()', Reads::staffServiceStatuses([(int) $setup->service_id], notes: true)[$setup->service_id] ?? null, 'label', 'tone', 'tooltip', 'note');
$has('staffServiceNotice()', Reads::staffServiceNotice((int) $setup->service_id), 'text', 'link');
Auth::setUser($user);
same(null, $done(), 'A request that still waits has not completed');
$store = static fn (array $values) => DB::table('domains_operations')->where('id', $setup->id)->update(['completed_at' => '2026-10-01 12:00:00', ...$values]);
$store(['state' => 'rejected', 'safe_code' => null]);
same(null, $done(), 'A refused request ended, but its work was not done');
$store(['state' => 'succeeded', 'safe_code' => 'registration_correction_required']);
same(null, $done(), 'A registration that still needs a correction is not done');
$store(['state' => 'succeeded', 'safe_code' => null]);
same(Illuminate\Support\Carbon::parse('2026-10-01 12:00:00')->getTimestamp(), $done(), 'A finished request says when');

// StaffTime: a host shows times in the reader's own zone. What is due stays on the site's calendar.
$evening = new DateTimeImmutable('2026-10-12T04:00:00Z');
$read = static fn () => [StaffTime::shown($evening->getTimestamp())->format(DATE_ATOM), StaffTime::pastDue('2026-10-11', $evening), StaffTime::zone()->getName(), StaffTime::local($evening->getTimestamp())->format('Y-m-d')];
$before = config('domains.time_zone');
config(['domains.time_zone' => 'America/Los_Angeles', 'domains.display_zone' => static fn () => 'Asia/Tokyo']);
same(['2026-10-12T13:00:00+09:00', false, 'America/Los_Angeles', '2026-10-11'], $read(), 'A reader elsewhere moves the time, never the day something is due');
foreach (['none' => static fn () => null, 'fails' => static fn () => throw new RuntimeException('No reader'),
    'unknown' => static fn () => 'Nowhere/None', 'NUL byte' => static fn () => "Asia/Tokyo\0"] as $case => $reader) {
    config(['domains.display_zone' => $reader]);
    same('2026-10-11T21:00:00-07:00', $read()[0], 'Without a reader\'s zone a time is the site\'s: '.$case);
}
config(['domains.time_zone' => $before, 'domains.display_zone' => null]);

// CartNotice: a host hides its totals without a price and clears the last message when it changes a line.
$cart = commerceCart($user);
app('request')->cookies->set('cart', $cart->ulid);
Once::flush();
CartCheckoutRefresh::boot(new class($native, $eligibility) extends CartAdmission { public function open(): void { throw new ReadDeferred; } });
$listeners = (new ReflectionProperty(Livewire\EventBus::class, 'listeners'))->getValue(app(Livewire\EventBus::class));
end($listeners['mount'])($component = new App\Livewire\Cart);
same(true, CartNotice::priceMissing($component), 'priceMissing() sees the failed price check');
CartNotice::clear($component);
same(true, CartNotice::priceMissing($component), 'clear() keeps it: an edit confirms no price');
CartNotice::clearCheck($component);
CartNotice::set($component, 'Your cart changed', 'Review the total.', 'Review the total.', 'warning');
CartNotice::clear($component);
same(null, CartNotice::get($component), 'clear() removes any other message');
$nativeSuccessful = true;
echo "Every method and result key a host panel or theme uses is in place.\n";
