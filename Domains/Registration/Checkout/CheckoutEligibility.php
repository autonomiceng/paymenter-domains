<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting;
use Paymenter\Extensions\Servers\Domains\{Contracts\Clock, Registrars\Dispatch\CallConsumer};
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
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

    /**
     * refresh() for the registrations of one cart. The names whose check no longer stands are asked together, so ten
     * wait about as long as one. Every confirmed name returns its token, also beside a refused one, so a retry asks
     * only what is still open; $refused is the first refusal in cart order.
     *
     * @param array<int, array{token: string, name: string, selection: SaleSelection, identity: array}> $lines by cart line
     * @return array<int, string>
     */
    public function refreshAll(array $lines, CheckoutRefreshBudget $batch, ?\Throwable &$refused = null): array
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException(self::CART_LOCKED); }
        $receipts = $this->receipts(array_column($lines, 'token'));
        foreach ($lines as ['token' => $token, 'name' => $name, 'identity' => $identity]) {
            if (is_array($receipts[$token]) && !EligibilityReceipt::matches($receipts[$token], $name, $identity)) {
                throw new \DomainException('Domain check does not match this cart.');
            }
        }
        $tokens = $this->standing(array_map(static fn ($line) => $line['token'], $lines), $lines);
        if (!$open = array_diff_key($lines, $tokens)) { return $tokens; }
        // Two tabs of one cart ask once: the second finds what the first learned.
        $lock = 'domains.checkout.refresh.cart.'.reset($open)['identity'][0].'.lock';
        try {
            return $tokens + Cache::lock($lock, 30)->block(min(12, $batch->remainingMilliseconds() / 1000), function () use ($open, $batch, &$refused): array {
                return $this->observeAll($open, $batch, $refused);
            });
        } catch (LockTimeoutException) { throw new CheckoutRefreshTimeout; }
    }

    private function observeAll(array $lines, CheckoutRefreshBudget $batch, ?\Throwable &$refused): array
    {
        $batch->remainingMilliseconds();
        $keys = array_map(static fn ($line) => self::refreshKey($line['name'], $line['selection'], $line['identity']), $lines);
        $saved = Cache::many(array_values($keys)); $saved = array_map(static fn ($key) => $saved[$key], $keys);
        $tokens = $this->standing(array_filter($saved, is_string(...)), $lines);
        if (!$open = array_diff_key($lines, $tokens)) { return $tokens; }
        foreach (array_intersect_key($saved, $open) as $kept) {
            if ($refused = self::keptRefusal($kept)) { return $tokens; }
        }
        $byName = array_column($open, 'selection', 'name'); $accounts = $answers = [];
        foreach ($byName as $name => $selection) { $accounts[$selection->serverId][$name] = $selection; }
        $this->catalogue()->validateAll($byName);
        $started = $this->clock->now();
        foreach ($accounts as $serverId => $names) {
            try {
                $driver = $this->bindings->reader($serverId);
                foreach ($names as $selection) { if ($driver->binding()->fingerprint !== $selection->fingerprint) { throw new \DomainException(self::ACCOUNT_CHANGED); } }
                $answers += RegistrationAvailability::checkAll($names, $driver, CallConsumer::shopper(), $this->clock, $batch);
            } catch (\Throwable $error) { $answers += array_fill_keys(array_keys($names), $error); }
        }
        $this->catalogue()->validateAll($byName);
        foreach ($open as $line => ['name' => $name, 'selection' => $selection, 'identity' => $identity]) {
            $answer = $answers[$name] ?? null;
            if (is_array($answer)) { $tokens[$line] = $this->keep($keys[$line], $name, $selection, $identity, $started, $answer); continue; }
            if ($answer instanceof EligibilityUnconfirmed) { self::keepRefusal($keys[$line], $answer); }
            $refused ??= $answer;
        }
        return $tokens;
    }

    /** One cache read for any number of checks. @return array<string, mixed> */
    private function receipts(array $tokens): array
    {
        $saved = Cache::many(array_map(static fn (string $token) => 'domains.checkout.'.$token, $tokens)); $receipts = [];
        foreach ($tokens as $token) { $receipts[$token] = $saved['domains.checkout.'.$token]; }
        return $receipts;
    }

    /** The tokens that still cover their line. */
    private function standing(array $tokens, array $lines): array
    {
        $receipts = $this->receipts(array_values($tokens));
        return array_filter($tokens, fn (string $token, int $line) => EligibilityReceipt::covers($receipts[$token], $lines[$line]['name'],
            $lines[$line]['selection'], $lines[$line]['identity'], $this->clock), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The lines that carry an order quote of their own. Only a validated cart/name receipt can carry one into refresh.
     *
     * @param array<int, array{string, string, array}> $lines token, name and identity by cart line
     * @return array<int, SaleSelection>
     */
    public function quoted(array $lines): array
    {
        $receipts = $this->receipts(array_column($lines, 0)); $quoted = []; $now = $this->clock->now()->getTimestamp();
        foreach ($lines as $line => [$token, $name, $identity]) {
            try { $selection = EligibilityReceipt::selection($receipts[$token], $name, $identity, $now); }
            catch (\DomainException) { continue; /* Checkout rechecks expired or changed local evidence. */ }
            if (isset($selection->catalogue['order_quote'])) { $quoted[$line] = $selection; }
        }
        return $quoted;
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
        $fresh = fn () => $this->observeFresh($name, $selection, $identity, $batch, $consumer);
        if ($selection->action !== 'register') { return $fresh(); }
        $key = self::refreshKey($name, $selection, $identity);
        $read = function () use ($key, $name, $selection, $identity, $batch, $fresh): string {
            $batch?->remainingMilliseconds();
            $token = Cache::get($key);
            if (is_string($token) && $this->reusable($token, $name, $selection, $identity)) { return $token; }
            if ($refused = self::keptRefusal($token)) { throw $refused; }
            try { $token = $fresh(); }
            catch (\DomainException $e) {
                if ($e instanceof EligibilityUnconfirmed) { self::keepRefusal($key, $e); }
                throw $e;
            }
            Cache::put($key, $token, EligibilityReceipt::LIFETIME_SECONDS);
            return $token;
        };
        try { return Cache::lock($key.'.lock', 30)->block($batch ? min(12, $batch->remainingMilliseconds() / 1000) : 12, $read); }
        catch (LockTimeoutException $e) {
            if ($batch) { throw new CheckoutRefreshTimeout; }
            throw $e;
        }
    }

    private static function refreshKey(string $name, SaleSelection $selection, array $identity): string
    { return 'domains.checkout.refresh.'.hash('sha256', json_encode([$name, $identity, get_object_vars($selection)], JSON_THROW_ON_ERROR)); }

    /** Coalesce failed reads briefly too; every other guard keeps its typed refusal. */
    private static function keepRefusal(string $key, EligibilityUnconfirmed $refused): void
    { Cache::put($key, ['refusal' => 'eligibility_unconfirmed', 'registrar_code' => $refused->registrarCode], 10); }

    private static function keptRefusal(mixed $kept): ?EligibilityUnconfirmed
    { return is_array($kept) && ($kept['refusal'] ?? null) === 'eligibility_unconfirmed' ? new EligibilityUnconfirmed($kept['registrar_code'] ?? null) : null; }

    private function keep(string $key, string $name, SaleSelection $selection, array $identity, \DateTimeImmutable $started, array $terms): string
    {
        $token = $this->issue(EligibilityReceipt::issue($name, $selection, $identity, null, $started), $terms);
        Cache::put($key, $token, EligibilityReceipt::LIFETIME_SECONDS);
        return $token;
    }

    private function issue(array $receipt, array $terms): string
    {
        $token = bin2hex(random_bytes(32));
        Cache::put('domains.checkout.'.$token, [...$receipt, 'registration_terms' => $terms], EligibilityReceipt::LIFETIME_SECONDS);
        return $token;
    }

    private function observeFresh(string $name, SaleSelection $selection, array $identity, ?CheckoutRefreshBudget $batch, CallConsumer $consumer): string
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException(self::CART_LOCKED); }
        if (!in_array($selection->action, ['register', 'transfer'], true)) { throw new \DomainException(self::ACTION_UNAVAILABLE); }
        $this->catalogue()->validate($selection, name: $name);
        $driver = $this->bindings->reader($selection->serverId);
        if ($driver->binding()->fingerprint !== $selection->fingerprint) { throw new \DomainException(self::ACCOUNT_CHANGED); }
        $started = $this->clock->now(); $caller = $consumer === CallConsumer::Cart ? CallConsumer::shopper() : $consumer;
        $transfer = null;
        $terms = [];
        if ($selection->action === 'transfer') {
            $deadline = $started->modify('+'.min(25000, $batch?->remainingMilliseconds() ?? 25000).' milliseconds');
            $transfer = ($this->transfers ?? throw new \DomainException(self::TRANSFERS_UNCONFIGURED))->check($name, $selection, $driver,
                new RequestContext($driver->binding(), $caller, RequestOrigin::Interactive, $deadline, new RequestBudget(3), $this->clock, Runtime::limiter($consumer)));
            $batch?->remainingMilliseconds();
        } else {
            $terms = RegistrationAvailability::check($name, $selection, $driver, $caller, $this->clock, $started, $batch);
        }
        $this->catalogue()->validate($selection, name: $name);
        return $this->issue(EligibilityReceipt::issue($name, $selection, $identity, $transfer, $started), $terms);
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
