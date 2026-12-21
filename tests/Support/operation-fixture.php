<?php
// Synthetic adaptations of Enom 444f31c request-gates/cart-funding/provider-disposition scenarios.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$freshOperation = ($reuseOperationCatalogue ?? false) && !($installedFixture ?? false) && !class_exists(Illuminate\Foundation\Application::class, false);
if (!($installedFixture ?? false)) { require_once dirname(__DIR__).'/native-app.php'; }
require __DIR__.'/commerce.php';
require __DIR__.'/native-commerce.php';
require_once __DIR__.'/native-financial-snapshot.php';
require_once __DIR__.'/stored-waits.php';
use App\Models\{Invoice, InvoiceTransaction};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{AdmittedRegistrarDriver, OperationPreflight};
use Paymenter\Extensions\Servers\Domains\Data\{
    Capabilities, Capability, Disposition, DriverResult, Evidence, Money, RequestContext, ResultReason, SendState,
    Support,
};
use Paymenter\Extensions\Servers\Domains\Operations\{AdmittedOperation, DispatchReadiness};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{CheckoutEligibility, InvoiceBinding};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;

extract(commerceFixture(true, $fixtureActivation ?? null, environment: $fixtureEnvironment ?? \Paymenter\Extensions\Servers\Domains\Data\Environment::Test, ending: $fixtureEnding ?? 'com', active:$activeCommerceFixture??true, registrars:$fixtureRegistrars??['enom','namesilo'],nameSiloLocal:$fixtureNameSiloLocal??true, freshOperation:$freshOperation, fundedRegistration:$useFundedRegistration??false)); $clock ??= new FakeClock($now);
$transfers = new \Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs($clock, new \Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds($clock));
$transferCheck = new \Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck(new \Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap(static fn () => throw new RuntimeException('Synthetic offline RDAP')));
if (!$restoredOperation) {
    App\Models\Server::find($tlds[0]->server_id)->settings()->create(['key' => 'domains_transfer_endings', 'value' => $fixtureEnding ?? 'com']);
}
require_once __DIR__.'/offer-commerce.php';
$eligibility=activeFixtureEligibility($bindings,$clock,$offers,$transferCheck);
$admission=activeFixtureAdmission($native,$offers,$eligibility);
$admission->boot();
$invoiceBinding = new InvoiceBinding($admission, $native, $clock); $invoiceBinding->boot();
app()->instance(InvoiceBinding::class,$invoiceBinding);
if ($restoredOperation) {
    $user = App\Models\User::where('email', 'finance-owner@example.com')->sole();
} else {
    $user = commerceUser(); $user->update(['email' => 'finance-owner@example.com']);
    foreach (['address' => '1 Synthetic Street', 'city' => 'Seattle', 'state' => 'WA', 'zip' => '98101',
        'country' => 'US', 'phone' => '(206) 555-0100'] as $key => $value) {
        $user->properties()->create(['key' => $key, 'name' => $key, 'value' => $value]);
    }
}
$product = $native->product($tlds[0], 'register');
// Downstream registration matrices can skip cart rendering and request round trips.
$preferPreparedCheckout = $fixtureReadyRegistration ?? false;
$canPrepareRegistration = !($installedFixture ?? false)
    && $tlds[0]->registrar_key === 'enom'
    && ($fixtureEnvironment ?? \Paymenter\Extensions\Servers\Domains\Data\Environment::Test) === \Paymenter\Extensions\Servers\Domains\Data\Environment::Test;
$new = static function (string $name, bool $paid = true, bool $setup = true, string $action = 'register', int $term = 1, bool $preparedCheckout = false, bool $code = true) use ($user, $product, $native, $tlds, $clock, $transfers, $admission, $preferPreparedCheckout, $canPrepareRegistration, &$fixtureSendCount): Operation {
    if (class_exists(FixtureSetup::class, false)) { $fixtureTimer = new FixtureSetup; }
    // Checkout belongs to this explicit module composition; later physical-send probes keep their Runtime.
    $runtime=app()->bound(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class)?app(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class):null;
    app()->offsetUnset(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class);
    try {
    Carbon\Carbon::setTestNow($clock->now()); Carbon\CarbonImmutable::setTestNow($clock->now());
    $cart = commerceCart($user); commerceAdd($cart, $action === 'register' ? $product : $native->product($tlds[0], $action), $name, $term);
    // Retained invalid-contact scenarios predate the new checkout gate.
    try { \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::validate('enom', \Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::collect($user)); $legacyContacts=false; }
    catch (\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactValidation) { $legacyContacts=true; }
    if (($preparedCheckout || $preferPreparedCheckout) && $canPrepareRegistration && $action === 'register' && $term === 1 && $paid && $setup && !$legacyContacts) {
        require_once __DIR__.'/ready-registration.php';
        readyRegistrationCheckout($cart, $admission);
    } else {
        $checkout = $legacyContacts ? commerceLegacyCheckout($user, $cart) : commerceCheckout($user, $cart);
        $checkout->assertHasNoErrors();
    }
    $op = Domain::where('domain', $name)->sole()->operations()->sole();
    // Each phase checks the outcome it leaves: checkout unpaid, the paid shortcut unclaimed, a code saved before or after
    // payment, with no registrar send or preflight. A complimentary account (set by the test) funds checkout at once, so
    // only a transfer waits, for its code, and saving the code releases it to the worker.
    $sends = static fn () => $fixtureSendCount === null ? [] : $fixtureSendCount();
    $complimentary = \Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts::authorization($user->id) !== null;
    if (!$complimentary) { StoredWait::unpaid($op, 'pending')->check('Checkout leaves '.$name.' unpaid'); }
    elseif ($action === 'transfer') { StoredWait::missingCode($op)->check('Complimentary checkout leaves '.$name.' waiting for its code'); }
    if (!$setup) { \Paymenter\Extensions\Servers\Domains\Registration\Checkout\ContactSetup::recoveryWrite(static fn () => $op->update(['payload' => array_replace($op->payload, ['setup_required' => true])])); }
    if ($paid) {
        $pay = static fn () => [DB::table('invoices')->where('id', $op->invoice_id)->update(['status' => 'paid']),
            InvoiceTransaction::create(['invoice_id' => $op->invoice_id, 'amount' => $op->amount, 'fee' => '0.00', 'status' => 'succeeded'])];
        if ($complimentary) { $pay(); }
        else { checkedWait(StoredWait::paidUnclaimed($op), $pay, $sends, 'Paid '.$name.' waits unclaimed'); }
    }
    // A transfer checkout without $code leaves the customer's code unentered.
    if ($action === 'transfer' && $code) {
        $request = Illuminate\Http\Request::create('/internal-transfer-input', 'POST', ['transfer_code' => 'SyntheticOnly']);
        $request->setUserResolver(static fn () => $user); $submit = static fn () => $transfers->submitCode($request, $op->id);
        if ($complimentary) { checkedWait(StoredWait::codeQueued($op), $submit, $sends, 'Saving the code releases complimentary '.$name); }
        elseif ($paid) { checkedWait(StoredWait::codeAfterPayment($op), $submit, $sends, 'Saving the code for paid '.$name.' waits for its worker'); }
        else { checkedWait(StoredWait::codeBeforePayment($op), $submit, $sends, 'Saving the code for unpaid '.$name.' starts no clock'); }
    }
    return $op->fresh();
    } finally { if($runtime!==null){app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class,$runtime);} }
};
$paidRegistration = static fn (string $name) => $new($name, preparedCheckout: true);
// Raw rows retain invoice/item/payment/credit/job bytes, including native timestamps.
$nativeMoney = static function (): array {
    $rows = [];
    foreach (['invoices', 'invoice_items', 'invoice_transactions', 'credits', 'jobs', 'failed_jobs'] as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->get()->map(static fn ($row) => (array) $row)->all();
    }
    return $rows;
};
$preflight = new class($clock) implements OperationPreflight {
    public int $calls = 0; public $during = null; public bool $fail = false; public bool $supported = true;
    public int $ageSeconds = 0; public ?bool $premium = false; public int $freshSeconds = 120; public string $cost = '99.00';
    public function __construct(private $clock) {}
    public function inspect(Operation $op, Domain $domain, RequestContext $context): DispatchReadiness {
        same(0, DB::transactionLevel(), 'Preflight network never under database locks'); $this->calls++;
        $context->claimRead($context->binding);
        if ($this->during) { ($this->during)($op, $domain, $context); }
        if ($this->fail) { throw new RuntimeException('Synthetic preflight exception'); }
        return new DispatchReadiness($context->binding, OperationClaims::query($op, $domain),
            new Capabilities($context->binding, [$op->action => new Capability($this->supported ? Support::Supported : Support::Unsupported, $this->supported ? [1, 3] : [])]),
            new Money($this->cost, 'USD'), true, $this->premium, $this->clock->now()->modify('-'.$this->ageSeconds.' seconds'), $this->clock->now()->modify('+'.$this->freshSeconds.' seconds'), OperationClaims::payloadDigest($op));
    }
};
$writer = new class($clock,$caps??null) implements AdmittedRegistrarDriver, \Paymenter\Extensions\Servers\Domains\Contracts\WriteGate {
    public ?DateTimeImmutable $blockedUntil = null; public bool $disabled = false; public int $reservations = 0;
    public function __construct(private $clock,private $caps) {}
    public function requireEnabled(\Paymenter\Extensions\Servers\Domains\Data\Action $action): void {
        if ($this->disabled) { throw new \Paymenter\Extensions\Servers\Domains\Operations\WriteHeld('write_disabled'); }
    }
    public function reserve(): void {
        $this->reservations++;
        if ($this->blockedUntil && $this->clock->now() < $this->blockedUntil) { throw new \Paymenter\Extensions\Servers\Domains\Operations\WriteHeld('write_rate_limited'); }
    }
    public function requireAtSeal(Operation $op, Domain $domain, DispatchReadiness $ready): void {}
    public ?DomainOperations $engine = null; public int $calls = 0; public bool $fail = false; public $during = null;
    public ?AdmittedOperation $last = null; public ?RequestContext $context = null;
    public bool $consume = true; public bool $wrongBinding = false; public Disposition $disposition = Disposition::Unknown;
    public function register(AdmittedOperation $op, RequestContext $context): DriverResult {
        same(0, DB::transactionLevel(), 'Write never under database locks');
        if ($this->consume) { $this->engine->consume($op, $context, new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance($op->binding, true, true, 25, static fn () => true,catalogue:$this->caps)); commerceReject(fn () => $this->engine->consume($op, $context, new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteAcceptance($op->binding, true, true, 25, static fn () => true,catalogue:$this->caps))); }
        $context->claimRead($context->binding); $this->calls++; $this->last = $op; $this->context = $context;
        $saved = Operation::where('operation_key', $op->operationKey)->sole();
        same('sealed', ($saved->acquisitionAttempt()?->attempt() ?? [])['seal'], 'Seal durably committed before writer');
        expect($saved->acquisitionAttempt()?->sealFunding() !== null, 'Native funding checked again at seal');
        if ($this->during && ($answer=($this->during)($saved)) instanceof DriverResult) { return $answer; }
        if ($this->fail) { throw new RuntimeException('Synthetic response lost after send'); }
        $binding = $this->wrongBinding ? new Paymenter\Extensions\Servers\Domains\Data\AccountBinding($op->binding->registrarKey, $op->binding->serverId + 999, $op->binding->environment, 'synthetic-other') : $op->binding;
        return new DriverResult($binding, $this->disposition, $this->disposition === Disposition::Unknown ? SendState::PossiblySent : SendState::Sent,
            $this->disposition === Disposition::Unknown ? ResultReason::Unresolved : ResultReason::Acknowledged, new Evidence);
    }
    public function transferIn(AdmittedOperation $op, RequestContext $context): DriverResult { return $this->register($op, $context); }
    public function renew(AdmittedOperation $op, RequestContext $context): DriverResult { throw new LogicException('Renewal gate23 closed.'); }
};
$claims = new OperationClaims($bindings, $clock,$caps??null); $engine = new DomainOperations($claims, $preflight, $writer, $clock); $writer->engine = $engine;
// The fixture's own registrar writer and preflight, kept even if a test later rebinds $writer or $preflight.
$fixtureSendCount = static fn () => [$writer->calls, $preflight->calls];
$assertNoSend = static function (Operation $op, string $state = 'held') use ($engine, $writer): Operation {
    $before = $writer->calls; $result = $engine->execute($op->id); same($before, $writer->calls, 'Refused authority sends nothing');
    same($state, $result->state, 'Refusal preserves safe lifecycle'); return $result;
};
