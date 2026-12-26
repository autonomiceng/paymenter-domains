<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
// Real native obligations are required for retirement, frozen evidence and once-only late credit.
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
use App\Models\{Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\{Edit, Intent, Query, Context};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{AcquisitionRetirement, PayCheck};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{NativeCancellation, NativeIdentity, NativeIntentSchema};
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\ReminderSchema;
require __DIR__.'/Support/offer-commerce.php';
extract(offerCommerceFixture());
$pay = new class($bindings, $clock) extends PayCheck { use OfferCommerceRoute; };
$pay->fixtureOffers = $offers;
$user = commerceUser(); $public = $storefront->offer('com', 'register', 1);
$cart = commerceCart($user); commerceAdd($cart, $public['product'], 'payment-fence-placeholder.com'); $initialCheckout=commerceCheckout($user, $cart);
expect(Operation::count()===1,'Initial payment fixture checkout: '.json_encode($initialCheckout->effects['dispatches']??[]));
$op = Operation::sole(); $invoice = Invoice::findOrFail($op->invoice_id); $before = $reads->calls;
Cache::put('domains.pay-check.'.$op->id, 'clear', 60);
$revision = offerCommerceAsStaff(static fn () => $ports->readOffers(new Query($binding, ['com'], 'register'), Context::Staff)[0]->revision);
$ports->apply(Edit::override($binding, 'com', new Intent(sell: false)), $revision);
$stop = checkedWait(StoredWait::unpaid($op, 'pending'), fn () => $pay->stop($invoice), fn () => $reads->calls, 'Local staleness neither retires nor reads the provider');
same(['unavailable', $before], [$stop['why'] ?? null, $reads->calls], 'Stale local evidence refuses payment instead of trusting the old clear cache');
$op->update(['state'=>'held']);same('unavailable',$pay->stop($invoice)['why']??null,'An unsent held invoice still checks the current local offer before payment');same($before,$reads->calls,'Held payment refusal is local only');
// Restore public selling, then use the same native fixture for unsent/frozen payment behavior.
$ports->apply(Edit::override($binding, 'com', new Intent(sell: true, longest: 3, transfers: true)),
    offerCommerceAsStaff(static fn () => $ports->readOffers(new Query($binding, ['com'], 'register'), Context::Staff)[0]->revision));
NativeIntentSchema::install(); ReminderSchema::install(); NativeIdentity::boot(); NativeCancellation::boot();
app()->instance(AcquisitionRetirement::class, new AcquisitionRetirement($clock));
$live = (object)['available' => true, 'reads' => 0, 'duringRead' => null];
$registry = new Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
$registry->register('enom', ['token'], new class implements Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier {
    public function verify($environment, array $credentials): string { return $credentials['token']; }
}, static function ($b) use ($live) {
    same(0, DB::transactionLevel(), 'Provider construction is outside all locks');
    $driver = new Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar($b,
        new Paymenter\Extensions\Servers\Domains\Data\Capabilities($b, []),
        new Paymenter\Extensions\Servers\Domains\Data\DriverResult($b,
            Paymenter\Extensions\Servers\Domains\Data\Disposition::Accepted, Paymenter\Extensions\Servers\Domains\Data\SendState::Sent,
            Paymenter\Extensions\Servers\Domains\Data\ResultReason::Acknowledged,
            new Paymenter\Extensions\Servers\Domains\Data\Evidence(available: $live->available, premium: false)));
    $driver->beforeRead = static function ($method) use ($live): void {
        same(0, DB::transactionLevel(), 'Every provider read is outside all locks');
        if ($method === 'availability') { $live->reads++; if ($live->duringRead) { ($live->duringRead)(); } }
    };
    return $driver;
});
$pay = new class(new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings($registry), $clock) extends PayCheck { use OfferCommerceRoute; };
$pay->fixtureOffers = $offers;
$new = static function ($name) use ($user, $public): Operation {
    $cart = commerceCart($user); commerceAdd($cart, $public['product'], $name); commerceCheckout($user, $cart);
    return Operation::latest('id')->firstOrFail();
};
$held = $new('held-current-placeholder.com');$held->update(['state'=>'held']);$heldInvoice=Invoice::findOrFail($held->invoice_id);$heldReads=$live->reads;
same(null,$pay->stop($heldInvoice),'Current unsent held invoice does not trigger provider payment reads');same($heldReads,$live->reads,'Held current check is local only');
// New sales off closes the shop, not an order already placed.
DB::table('domains_accounts')->where('server_id',$binding->serverId)->update(['sales_enabled'=>false]);
commerceReject(static fn()=>$offers->offer('com','register',1));
$held->update(['safe_code'=>'processing']);same(null,checkedWait(StoredWait::heldBeforeAttempt($held,'processing','pending'),fn()=>$pay->stop($heldInvoice),fn()=>$live->reads,'New sales off'),'New sales off sells nothing new and an unpaid order stays payable');
DB::table('domains_accounts')->where('server_id',$binding->serverId)->update(['sales_enabled'=>true]);
$op = $new('cache-minute-placeholder.com'); $invoice = Invoice::findOrFail($op->invoice_id);
Cache::put('domains.pay-check.'.$op->id, 'taken', 60); $live->available = true;
same(null, $pay->stop($invoice), 'Old minute cache cannot manufacture a taken answer in the new namespace');
same('pending', $invoice->fresh()->status, 'Provider unknown quote keeps frozen unpaid debt');
$before = $live->reads; $pay->stop($invoice); same($before, $live->reads, 'Current unknown answer is coalesced for the minute');
// Credential rotation invalidates even a current namespaced cache at unchanged retail/revisions.
offerCommerceRotate($binding, 'rotated-synthetic-token');
// Resumed processing withdraws the offer until local work republishes it; republish through the real writer.
$ports->apply(Edit::republish($binding, 'com'), offerCommerceAsStaff(static fn () => $ports->readOffers(new Query($binding, ['com'], 'register'), Context::Staff)[0]->revision));
same('unavailable', $pay->stop($invoice)['why'] ?? null, 'Same-identity rotation invalidates the cached pay answer');
same($before, $live->reads, 'Rotated local evidence stops before a provider read');
// A provider answer obtained before a local change is never classified as taken.
$op = $new('read-race-placeholder.com'); $invoice = Invoice::findOrFail($op->invoice_id); $live->available = false;
$original = DB::table('domains_tlds')->where('id', $tlds[0]->id)->value('catalogue_facts');
$live->duringRead = static fn () => DB::table('domains_tlds')->where('id', $tlds[0]->id)->update(['catalogue_facts' => null]);
same('unavailable', $pay->stop($invoice)['why'] ?? null, 'Local change after provider observation gets a temporary refusal');
StoredWait::unpaid($op,'pending')->check('Stale taken answer cannot retire an invoice');same('pending',$invoice->fresh()->status,'Stale taken answer cannot retire an invoice');
$live->duringRead = null; DB::table('domains_tlds')->where('id', $tlds[0]->id)->update(['catalogue_facts' => $original]);
// The same fence is checked again after native retirement locks, before catalogue/domain locks.
$op = $new('retire-race-placeholder.com'); $invoice = Invoice::findOrFail($op->invoice_id); $onRetire = true;
Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionBeginning::class, static function () use (&$onRetire, $tlds): void {
    if ($onRetire) { $onRetire = false; DB::table('domains_tlds')->where('id', $tlds[0]->id)->update(['catalogue_facts' => null]); }
});
same('unavailable', $pay->stop($invoice)['why'] ?? null, 'Local change before locked retirement is temporary, not taken');
same(false, $onRetire, 'Retirement transaction was reached after the provider observation');
StoredWait::unpaid($op,'pending')->check('Locked guard rolls back retirement');same('pending',$invoice->fresh()->status,'Locked guard rolls back retirement');
// With definite current evidence the existing no-send retirement and late-credit proof own closure.
$op = $new('definite-retire-placeholder.com'); $invoice = Invoice::findOrFail($op->invoice_id);
same('taken', $pay->stop($invoice)['why'] ?? null, 'Definite current provider refusal closes the unpaid acquisition');
same(['cancelled', 'rejected', null], [$invoice->fresh()->status, $op->fresh()->state, $op->domain->fresh()->reservation_name], 'Retirement releases only the proved unpaid name');
InvoiceTransaction::withoutEvents(static fn () => InvoiceTransaction::create(['invoice_id' => $invoice->id, 'amount' => '1.00', 'fee' => '0.00', 'status' => 'succeeded']));
$returns = new \Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds($clock);
$account = Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id', $binding->serverId)->sole();
$credited = $returns->creditRetired($account); $returns->creditRetired($account);
$credit = App\Models\Credit::where('user_id', $user->id)->sole()->amount;
same('1.00', \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\RetailLine::decimal($credit), 'Late payment is credited exactly once');
same(1, count(MoneyFacts::lateReturns($op->fresh())), 'Repeated inspection retains one credit ledger entry');
// Existing money, attempted and uncertain work bypass current offer changes without repricing.
$live->available = true;
foreach (['paid', 'processing', 'pending', 'uncertain'] as $case) {
    $op = $new('frozen-'.$case.'-placeholder.com'); $invoice = Invoice::findOrFail($op->invoice_id);
    if (in_array($case, ['paid', 'processing'], true)) {
        InvoiceTransaction::withoutEvents(static fn () => InvoiceTransaction::create(['invoice_id' => $invoice->id, 'amount' => '0.01', 'fee' => '0.00',
            'status' => $case === 'paid' ? 'succeeded' : 'processing']));
    } else { $op->update(['state' => $case]); }
    $policy = $op->fresh()->policy; $cost = $op->fresh()->cost; $before = $live->reads;
    DB::table('domains_tlds')->where('id', $tlds[0]->id)->update(['catalogue_facts' => null]);
    same(null, $pay->stop($invoice), $case.': frozen work stays outside catalogue repricing');
    same([$policy, $cost, $before], [$op->fresh()->policy, $op->fresh()->cost, $live->reads], $case.': money/evidence unchanged and no provider read');
    DB::table('domains_tlds')->where('id', $tlds[0]->id)->update(['catalogue_facts' => $original]);
}
$nativeSuccessful = true;
echo "Offer pay check: ok\n";
