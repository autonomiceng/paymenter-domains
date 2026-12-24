<?php
// Synthetic Enom 444f31c registration/follow-up scenarios; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/operation-fixture.php';
require_once __DIR__.'/offline-acquisition.php';
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Capabilities, CostUnit, Disposition, DriverResult, Environment, Evidence, Money, QuoteEvidence, ResultReason, SendState};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteAcceptance, WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\DomainOperations;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\RegistrationPreflight;
use Paymenter\Extensions\Servers\Domains\Tests\FakeRegistrar;
$registration = (object) ['query' => null, 'calls' => [], 'reads' => [], 'purchases' => [], 'mode' => '', 'profile' => [], 'id' => 100, 'quote' => null, 'driver' => null];
$registry = new RegistrarRegistry;
$verifier = new class implements AccountVerifier {
    public function verify(Environment $e, #[SensitiveParameter] array $credentials): string { return $credentials['token']; }
};
foreach (['enom', 'namesilo'] as $key) {
    $factory = static function (AccountBinding $b, array $c) use ($registration, $clock): \Paymenter\Extensions\Servers\Domains\Contracts\RegistrarDriver {
        same(0, DB::transactionLevel(), 'Read factory outside locks');
        if ($registration->driver) { return ($registration->driver)($b, $c['token']); }
        $registration->reads[] = $registration->query->name;
        // Match the commerce fixture's USD 6 annual cost; write-path cases must stay inside the frozen order.
        $quote = new QuoteEvidence($registration->query, new Money($registration->quote ?? (6 * $registration->query->years).'.00', 'USD'), CostUnit::TermTotal, 'synthetic', $clock->now(), $clock->now()->modify('+120 seconds'));
        return new FakeRegistrar($b, new Capabilities($b, []), new DriverResult($b, Disposition::Accepted, SendState::Sent,
            ResultReason::Acknowledged, new Evidence(quote: $quote, balance: new Money('100.00', 'USD'), available: true, premium: false)));
    };
    $registry->register($key, ['token'], $verifier, $factory, registrationPreflightFactory:$key==='enom'?$factory:null,authenticator:$key==='namesilo'&&($fixtureNameSiloLocal??true)?new class implements \Paymenter\Extensions\Servers\Domains\Contracts\CredentialAuthenticator {
        public function authenticate(Environment $environment,array $credentials):void { /* Synthetic local authentication. */ }
    }:null);
}
$freshBindings = new AccountBindings($registry);
$makeEngine = static function ($binding, $exchange, ?WriteFeatures $features = null) use (&$engine, &$bridge, &$protocol, &$fresh, &$acceptance, &$profiles, $claims, $freshBindings, $clock) {
    $features ??= new WriteFeatures(registration: true);
    $profiles = $binding->registrarKey === 'namesilo' ? offlineRegistrationProfiles($binding, $claims, $clock, $exchange) : null;
    $acceptance = new WriteAcceptance($binding, true, true, 25, $profiles,catalogue: $GLOBALS['caps']??null);
    $fresh = new RegistrationPreflight($freshBindings, $features, $acceptance, $profiles);
    $class = 'Paymenter\\Extensions\\Servers\\Domains\\Registrars\\'.($binding->registrarKey === 'enom' ? 'Enom' : 'NameSilo').'\\';
    $protocol = $binding->registrarKey === 'enom' ? new ($class.'Registration')($binding, $exchange) : new ($class.'Registration')($binding, $profiles, $exchange);
    $bridge = new \Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationBridge($binding, $features, $acceptance, static function () use (&$engine) { return $engine; }, $protocol);
    $engine = new DomainOperations($claims, $fresh, $bridge, $clock);
    Cache::forget('domains-write-slot:'.$binding->fingerprint);
};
$runRegistration = static function (Operation $op, array $nameservers = ['ns1.provider.example', 'ns2.provider.example']) use (&$engine, $registration) {
    $op->update(['payload' => ['nameservers' => $nameservers] + $op->payload + ['privacy' => false]]);
    $registration->query = OperationClaims::query($op, $op->domain); return $engine->execute($op->id);
};
$assertRetained = static function ($result, array $corrections): void {
    same('pending', $result->state, 'Accepted purchase awaits unique charge');
    same(true, ($result->acquisitionAttempt()?->attempt() ?? [])['registration']['accepted'], 'Durable acceptance');
    same('awaiting_unique_charge', ($result->acquisitionAttempt()?->attempt() ?? [])['registration']['financial_completion'], 'Charge correlation outstanding');
    same($corrections, array_keys(($result->acquisitionAttempt()?->attempt() ?? [])['corrections']), 'Durable separately authorized correction work');
    foreach (($result->acquisitionAttempt()?->attempt() ?? [])['corrections'] as $work) { same(['state' => 'authorization_required', 'readback_required' => true], $work, 'No implicit correction send'); }
    same($result->domain->domain, $result->domain->reservation_name, 'Reservation retained');
    same('registration_pending', $result->domain->status, 'No expiry or active financial anchor yet');
    same(null, $result->cost['actual'] ?? null, 'Purchase amount never silently accepted as actual cost');
    same('paid', App\Models\Invoice::find($result->invoice_id)->status, 'Native paid invoice retained');
};
$bindingFor = static fn ($i) => \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id', $tlds[$i]->server_id)->sole());
