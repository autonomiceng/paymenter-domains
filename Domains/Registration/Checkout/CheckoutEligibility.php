<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;

use Illuminate\Support\Facades\{Auth,Cache,DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting;
use Paymenter\Extensions\Servers\Domains\{Contracts\Clock, Registrars\Contract\ReadDeferred, Registrars\Dispatch\CallConsumer, Registrars\Dispatch\ReadShare};
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, CallReservations};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;

/** Short-lived server-side read evidence. A receipt never replaces locked seller admission. */
class CheckoutEligibility
{
    public const ACTION_UNAVAILABLE = 'Acquisition unavailable.';
    public const ACCOUNT_CHANGED = 'Eligibility account changed.';
    public const TRANSFERS_UNCONFIGURED = 'Transfer eligibility is not configured.';
    public const CART_LOCKED = 'Eligibility reads require an unlocked cart.';
    protected function catalogue(): AcquisitionOffers
    { return CallerRouting::resolve(AcquisitionOffers::class) ?? throw new \DomainException(FreshInstallation::MESSAGE); }

    public function __construct(private readonly AccountBindings $bindings, private readonly Clock $clock, private readonly ?TransferPrecheck $transfers = null) {}

    /** Registration refreshes share one bounded read per cart/name/account/offer. */
    public function refresh(string $token, string $name, SaleSelection $selection, array $identity, ?CheckoutRefreshBudget $batch = null): string
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException(self::CART_LOCKED); }
        $batch?->remainingMilliseconds();
        $receipt = Cache::get('domains.checkout.'.$token);
        if (is_array($receipt) && !EligibilityReceipt::matches($receipt, $name, $identity)) {
            throw new \DomainException('Domain check does not match this cart.');
        }
        if ($this->reusable($token, $name, $selection, $identity)) { return $token; }
        return $this->observe($name, $selection, $identity, batch: $batch);
    }

    /** Only a validated cart/name receipt can carry a prior order quote into refresh. */
    public function previous(string $token, string $name, array $identity): ?SaleSelection
    {
        if (!is_array(Cache::get('domains.checkout.'.$token))) { return null; }
        try { return $this->require($token, $name, $identity); }
        catch (CheckoutCheckExpired) { return null; }
    }

    /** Use the saved line's observation for another year it proved, with the original expiry. */
    public function changeTerm(string $token, string $name, SaleSelection $selection, array $identity, int $oldPlan): ?string
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException(self::CART_LOCKED); }
        $receipt = Cache::get('domains.checkout.'.$token);
        if (!in_array($selection->term, $receipt['registration_terms'] ?? [], true)) { return null; }
        $now = $this->clock->now()->getTimestamp();
        try { $previous = EligibilityReceipt::selection($receipt, $name, [$identity[0], $identity[1], $oldPlan], $now); }
        catch (\DomainException) { return null; }
        $source = static fn (SaleSelection $s) => [$s->action, $s->tld, $s->serverId, $s->registrar, $s->fingerprint,
            $s->catalogue['generation'] ?? null, $s->catalogue['credential'] ?? null];
        if ($source($previous) !== $source($selection)) { return null; }
        $this->catalogue()->validate($selection, name: $name);
        $token = bin2hex(random_bytes(32));
        Cache::put('domains.checkout.'.$token, [...$receipt, 'identity' => $identity, 'selection' => get_object_vars($selection)],
            $receipt['expires'] - $now);
        return $token;
    }

    private function reusable(string $token, string $name, SaleSelection $selection, array $identity): bool
    {
        try {
            $previous = $this->require($token, $name, $identity, true);
            $receipt = Cache::get('domains.checkout.'.$token);
            return EligibilityReceipt::reusable($receipt, $previous, $selection, $this->clock);
        } catch (\DomainException) { return false; }
    }

    public function observe(string $name, SaleSelection $selection, array $identity, ?CheckoutRefreshBudget $batch = null, CallConsumer $consumer = CallConsumer::Cart): string
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException(self::CART_LOCKED); }
        $fresh = fn () => CallReservations::forConsumer($consumer, fn () => $this->observeFresh($name, $selection, $identity, $batch, $consumer));
        if ($selection->action !== 'register') { return $fresh(); }
        $key = 'domains.checkout.refresh.'.hash('sha256', json_encode([$name, $identity, get_object_vars($selection)], JSON_THROW_ON_ERROR));
        $read = function () use ($key, $name, $selection, $identity, $batch, $fresh): string {
            $batch?->remainingMilliseconds();
            $token = Cache::get($key);
            if (is_string($token) && $this->reusable($token, $name, $selection, $identity)) { return $token; }
            if (is_array($token)&&($token['refusal']??null)==='eligibility_unconfirmed') { throw new EligibilityUnconfirmed($token['registrar_code']??null); }
            try { $token = $fresh(); }
            catch (\DomainException $e) {
                // Coalesce failed reads briefly too; retain every other guard's typed refusal.
                if ($e instanceof EligibilityUnconfirmed) { Cache::put($key, ['refusal'=>'eligibility_unconfirmed','registrar_code'=>$e->registrarCode], 10); }
                throw $e;
            }
            Cache::put($key, $token, EligibilityReceipt::LIFETIME_SECONDS);
            return $token;
        };
        try { return Cache::lock($key.'.lock', 30)->block($batch ? min(12, $batch->remainingMilliseconds() / 1000) : 12, $read); }
        catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            if ($batch) { throw new CheckoutRefreshTimeout; }
            throw $e;
        }
    }

    private function observeFresh(string $name, SaleSelection $selection, array $identity, ?CheckoutRefreshBudget $batch, CallConsumer $consumer): string
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException(self::CART_LOCKED); }
        if (!in_array($selection->action, ['register', 'transfer'], true)) { throw new \DomainException(self::ACTION_UNAVAILABLE); }
        $this->catalogue()->validate($selection, name: $name);
        $driver = $this->bindings->reader($selection->serverId);
        if ($driver->binding()->fingerprint !== $selection->fingerprint) { throw new \DomainException(self::ACCOUNT_CHANGED); }
        // A visitor's cart is an anonymous read like search; a signed-in customer's may become an order.
        $share = $consumer === CallConsumer::Storefront || Auth::guest() ? ReadShare::Visitors : ReadShare::Carts;
        if (!$share->open($driver->binding())) { throw new ReadDeferred(CallReservations::SHARE_USED); }
        $started = $this->clock->now();
        $transfer = null;
        $terms = [];
        if ($selection->action === 'transfer') {
            $deadline = $started->modify('+'.min(25000, $batch?->remainingMilliseconds() ?? 25000).' milliseconds');
            $transfer = ($this->transfers ?? throw new \DomainException(self::TRANSFERS_UNCONFIGURED))->check($name, $selection, $driver,
                new RequestContext($driver->binding(), RequestOrigin::Interactive, $deadline, new RequestBudget(3), $this->clock, Runtime::limiter($consumer)));
            $batch?->remainingMilliseconds();
        } else {
            $terms = RegistrationAvailability::check($name, $selection, $driver, $this->clock, $started, $batch);
        }
        $this->catalogue()->validate($selection, name: $name);
        $token = bin2hex(random_bytes(32));
        $receipt = EligibilityReceipt::issue($name, $selection, $identity, $transfer, $started);
        Cache::put('domains.checkout.'.$token, [...$receipt, 'registration_terms' => $terms],
            EligibilityReceipt::LIFETIME_SECONDS);
        return $token;
    }

    public function require(string $token, string $name, array $identity, bool $locked = false): SaleSelection
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) { throw new \DomainException('Refresh the domain check.'); }
        $receipt = Cache::get('domains.checkout.'.$token);
        $s = EligibilityReceipt::selection($receipt, $name, $identity, $this->clock->now()->getTimestamp());
        if ($locked) {
            // Under the caller's native locks this refuses a changed published price or price revision, so a
            // changed amount requires a new customer check.
            $this->catalogue()->validate($s, DB::transactionLevel() > 0, $name);
        }
        if ($s->action === 'transfer' && (($receipt['transfer']['rules'] ?? null) !== TransferPrecheck::rules($s, $locked))) { throw new \DomainException('Transfer rules changed.'); }
        return $s;
    }
}
