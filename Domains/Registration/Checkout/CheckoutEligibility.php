<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, ReadLimiter, RegistrarDriver};
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, CurlGroup, Dispatch\CallConsumer};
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

    /**
     * Confirms the domain lines of one cart for checkout. The accounts go side by side within one deadline, so a slow or refusing
     * one never keeps another's names from being checked. Every line gets its own outcome, and what was confirmed is
     * kept, so a retry asks only about the rest.
     *
     * @param array<int, array{token: string, name: string, identity: array, server: int, selection: ?SaleSelection, price: \Closure(?ReadLimiter): SaleSelection}> $lines
     *     by cart line; `price` asks the registrar for the price of a line without a selection
     * @return array<int, string|\Throwable> the token of a confirmed line, or why it is not confirmed
     */
    public function refreshAll(array $lines, CheckoutRefreshBudget $batch): array
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException(self::CART_LOCKED); }
        $outcomes = []; $receipts = $this->receipts(array_column($lines, 'token'));
        foreach ($lines as $id => ['token' => $token, 'name' => $name, 'identity' => $identity]) {
            if (is_array($receipts[$token]) && !EligibilityReceipt::matches($receipts[$token], $name, $identity)) {
                $outcomes[$id] = new \DomainException('Domain check does not match this cart.');
            }
        }
        $outcomes += $this->standing(array_filter(array_diff_key($lines, $outcomes), static fn ($line) => $line['selection'] !== null));
        if (!$open = array_diff_key($lines, $outcomes)) { return $outcomes; }
        // Two tabs of one cart ask once: the second finds what the first learned.
        $lock = 'domains.checkout.refresh.cart.'.reset($open)['identity'][0].'.lock';
        try { return $outcomes + Cache::lock($lock, 30)->block(min(12, $batch->remainingMilliseconds() / 1000), fn (): array => $this->askAccounts($open, $batch)); }
        catch (LockTimeoutException|CheckoutRefreshTimeout) { return $outcomes + array_fill_keys(array_keys($open), new CheckoutRefreshTimeout); }
    }

    private function askAccounts(array $lines, CheckoutRefreshBudget $batch): array
    {
        $accounts = $outcomes = [];
        foreach ($lines as $id => $line) { $accounts[$line['server']][$id] = $line; }
        if (count($accounts) === 1) { return $this->askAccount($lines, $batch); }
        $reads = array_map(fn (array $own) => fn (): array => $this->askAccount($own, $batch), $accounts);
        foreach (CurlGroup::run($reads, count($reads)) as $answers) { $outcomes += $answers; }
        return $outcomes;
    }

    /** The lines whose saved price stands go first, so a price that never comes takes no time from them. */
    private function askAccount(array $lines, CheckoutRefreshBudget $batch): array
    {
        $outcomes = []; $driver = null; $server = reset($lines)['server'];
        // Built only when a name must be asked, so an account that is off refuses none that are already confirmed.
        $reader = function () use (&$driver, $server): RegistrarDriver { return $driver ??= $this->bindings->reader($server); };
        try {
            $ready = array_filter($lines, static fn ($line) => $line['selection'] !== null);
            $this->ask($ready, $reader, $batch, $outcomes);
            if (!$unpriced = array_diff_key($lines, $ready)) { return $outcomes; }
            $prices = RegistrationAvailability::each(array_map(static fn ($line) => $line['price'], $unpriced), $reader(), $this->clock, $batch); $ready = [];
            foreach ($prices as $id => $price) {
                if ($price instanceof SaleSelection) { $ready[$id] = ['selection' => $price] + $unpriced[$id]; } else { $outcomes[$id] = $price; }
            }
            $this->ask($ready, $reader, $batch, $outcomes);
            return $outcomes;
        } catch (\Throwable $error) { return $outcomes + array_fill_keys(array_keys($lines), $error); }
    }

    /** Adds each line's outcome as it is known, so an account that stops later takes none back.
     * @param \Closure(): RegistrarDriver $reader */
    private function ask(array $lines, \Closure $reader, CheckoutRefreshBudget $batch, array &$outcomes): void
    {
        $outcomes += $this->standing($lines);
        $register = array_filter(array_diff_key($lines, $outcomes), static fn ($line) => $line['selection']->action === 'register');
        $transfer = array_diff_key($lines, $outcomes, $register);
        $keys = array_map(static fn ($line) => self::refreshKey($line['name'], $line['selection'], $line['identity']), $register);
        $saved = $keys ? Cache::many(array_values($keys)) : []; $saved = array_map(static fn ($key) => $saved[$key], $keys);
        $found = [];
        foreach (array_filter($saved, is_string(...)) as $id => $token) { $found[$id] = ['token' => $token] + $register[$id]; }
        $outcomes += $this->standing($found);
        $outcomes += array_filter(array_map(self::keptRefusal(...), $saved));
        $register = array_diff_key($register, $outcomes);
        if (!$register && !$transfer) { return; }
        $driver = $reader();
        foreach ($register as $id => $line) {
            if ($driver->binding()->fingerprint !== $line['selection']->fingerprint) { $outcomes[$id] = new \DomainException(self::ACCOUNT_CHANGED); }
        }
        $outcomes += $this->changed(array_diff_key($register, $outcomes));
        $started = $this->clock->now(); $register = array_diff_key($register, $outcomes);
        $answers = RegistrationAvailability::checkAll($register, $driver, CallConsumer::shopper(), $this->clock, $batch);
        foreach ($answers as $id => $answer) {
            if ($answer instanceof EligibilityUnconfirmed) { self::keepRefusal($keys[$id], $answer); }
            if ($answer instanceof \Throwable) { $outcomes[$id] = $answer; }
        }
        $outcomes += $this->changed($register = array_diff_key($register, $outcomes));
        foreach (array_diff_key($register, $outcomes) as $id => ['name' => $name, 'selection' => $selection, 'identity' => $identity]) {
            $outcomes[$id] = $this->issue(EligibilityReceipt::issue($name, $selection, $identity, null, $started), $answers[$id]);
            Cache::put($keys[$id], $outcomes[$id], EligibilityReceipt::LIFETIME_SECONDS);
        }
        $outcomes += RegistrationAvailability::each(array_map(fn ($line) => fn (?ReadLimiter $limiter): string =>
            $this->observeFresh($line['name'], $line['selection'], $line['identity'], $batch, CallConsumer::Cart, $limiter, $driver), $transfer), $driver, $this->clock, $batch);
    }

    /** The lines whose offer moved, each with its reason. One set of reads while every offer stands. @return array<int, \Throwable> */
    private function changed(array $lines): array
    {
        return !$lines ? [] : SharedRead::perLine($lines, function (array $lines): array {
            $this->catalogue()->validateAll(array_column($lines, 'selection', 'name')); return [];
        });
    }

    /** One cache read for any number of checks. @return array<string, mixed> */
    private function receipts(array $tokens): array
    {
        $saved = Cache::many(array_map(static fn (string $token) => 'domains.checkout.'.$token, $tokens)); $receipts = [];
        foreach ($tokens as $token) { $receipts[$token] = $saved['domains.checkout.'.$token]; }
        return $receipts;
    }

    /** The lines whose saved check still covers what they buy now. @return array<int, string> their tokens */
    private function standing(array $lines): array
    {
        $receipts = $this->receipts(array_column($lines, 'token'));
        // A transfer check also depends on the transfer rules, which reusable() reads.
        $standing = array_filter($lines, fn ($line) => $line['selection']->action === 'transfer'
            ? $this->reusable($line['token'], $line['name'], $line['selection'], $line['identity'])
            : EligibilityReceipt::covers($receipts[$line['token']], $line['name'], $line['selection'], $line['identity'], $this->clock));
        return array_map(static fn ($line) => $line['token'], $standing);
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
        } catch (\DomainException|RecordsNotFoundException) { return false; }
    }

    /** Registration reads share one read per cart/name/account/offer. */
    public function observe(string $name, SaleSelection $selection, array $identity, CallConsumer $consumer = CallConsumer::Cart, ?\Closure $reserveRead = null): string
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException(self::CART_LOCKED); }
        $fresh = fn () => $this->observeFresh($name, $selection, $identity, null, $consumer, reserveRead: $reserveRead);
        if ($selection->action !== 'register') { return $fresh(); }
        $key = self::refreshKey($name, $selection, $identity);
        return Cache::lock($key.'.lock', 30)->block(12, function () use ($key, $name, $selection, $identity, $fresh): string {
            $token = Cache::get($key);
            if (is_string($token) && $this->reusable($token, $name, $selection, $identity)) { return $token; }
            if ($refused = self::keptRefusal($token)) { throw $refused; }
            try { $token = $fresh(); }
            catch (EligibilityUnconfirmed $e) { self::keepRefusal($key, $e); throw $e; }
            Cache::put($key, $token, EligibilityReceipt::LIFETIME_SECONDS);
            return $token;
        });
    }

    private static function refreshKey(string $name, SaleSelection $selection, array $identity): string
    { return 'domains.checkout.refresh.'.hash('sha256', json_encode([$name, $identity, get_object_vars($selection)], JSON_THROW_ON_ERROR)); }

    /** Coalesce failed reads briefly too; every other guard keeps its typed refusal. */
    private static function keepRefusal(string $key, EligibilityUnconfirmed $refused): void
    { Cache::put($key, ['refusal' => 'eligibility_unconfirmed', 'registrar_code' => $refused->registrarCode, 'taken' => $refused->taken], 10); }

    private static function keptRefusal(mixed $kept): ?EligibilityUnconfirmed
    { return is_array($kept) && ($kept['refusal'] ?? null) === 'eligibility_unconfirmed' ? new EligibilityUnconfirmed($kept['registrar_code'] ?? null, $kept['taken'] ?? false) : null; }

    private function issue(array $receipt, array $terms): string
    {
        $token = bin2hex(random_bytes(32));
        Cache::put('domains.checkout.'.$token, [...$receipt, 'registration_terms' => $terms], EligibilityReceipt::LIFETIME_SECONDS);
        return $token;
    }

    private function observeFresh(string $name, SaleSelection $selection, array $identity, ?CheckoutRefreshBudget $batch, CallConsumer $consumer, ?ReadLimiter $limiter = null, ?RegistrarDriver $driver = null, ?\Closure $reserveRead = null): string
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException(self::CART_LOCKED); }
        if (!in_array($selection->action, ['register', 'transfer'], true)) { throw new \DomainException(self::ACTION_UNAVAILABLE); }
        $this->catalogue()->validate($selection, name: $name);
        $driver ??= $this->bindings->reader($selection->serverId);
        if ($driver->binding()->fingerprint !== $selection->fingerprint) { throw new \DomainException(self::ACCOUNT_CHANGED); }
        $started = $this->clock->now(); $caller = $consumer === CallConsumer::Cart ? CallConsumer::shopper() : $consumer;
        $transfer = null;
        $terms = [];
        if ($selection->action === 'transfer') {
            $deadline = $started->modify('+'.min(25000, $batch?->remainingMilliseconds() ?? 25000).' milliseconds');
            $transfer = ($this->transfers ?? throw new \DomainException(self::TRANSFERS_UNCONFIGURED))->check($name, $selection, $driver,
                new RequestContext($driver->binding(), $caller, RequestOrigin::Interactive, $deadline, new RequestBudget(3), $this->clock, $limiter ?? Runtime::limiter($consumer), reserveRead: $reserveRead));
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
