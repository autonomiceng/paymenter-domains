<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, CostUnit, Disposition, DriverResult, Evidence, Money, Query, QuoteEvidence, ResultReason};
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
/** Shared exact preflight checks; a quote or balance never grants spending authority. */
final class WriteMoney
{
    public static function cost(?QuoteEvidence $quote, Query $query, \DateTimeImmutable $started, \DateTimeImmutable $now): ?Money
    {
        if (!$quote || !$query->matches($quote->query) || !$quote->cost || $quote->cost->currency !== 'USD'
            || ($quote->unit === CostUnit::Annual && $query->years !== 1)
            || $quote->observedAt < $started || $quote->observedAt > $now || !$quote->validUntil || $quote->validUntil <= $now) { return null; }
        return $quote->cost;
    }
    public static function sufficient(?Money $balance, Money $cost): bool
    {
        return $balance?->currency === 'USD' && self::compare($balance->amount, $cost->amount) >= 0;
    }
    /** Every read, named by its step, answered for this account, or the hold says which read failed and how. */
    public static function requireRead(AccountBinding $binding, DriverResult ...$results): void
    {
        foreach ($results as $step => $result) {
            $binding->requireMatch($result->binding);
            if ($result->disposition !== Disposition::Accepted) {
                throw $result->reason === ResultReason::Unsupported ? new WriteHeld('order_not_supported') : WriteHeld::readFailed($step, $result);
            }
        }
    }
    /** A taken name is taken, whether or not a price class came with it. Only a transfer needs the class with a no. */
    public static function requireAvailable(DriverResult $availability, bool $transfer = false): void
    {
        $facts = $availability->evidence();
        if (!$transfer && $facts->available === false) { throw new WriteHeld('name_unavailable'); }
        if ($facts->available === null || $facts->premium === null) { throw WriteHeld::readFailed('availability', $availability); }
        if (!$facts->available) { throw new WriteHeld('name_unavailable'); }
        if ($facts->premium) { throw new WriteHeld('premium_name'); }
    }
    public static function requireFunds(?QuoteEvidence $quote, DriverResult $read, Query $query, \DateTimeImmutable $started, \DateTimeImmutable $now): void
    {
        $cost = self::cost($quote, $query, $started, $now); $balance = $read->evidence()->balance;
        if (!$cost) { throw new WriteHeld('registrar_price_missing'); }
        if (!$balance) { throw WriteHeld::readFailed('balance', $read); }
        if ($balance->currency !== 'USD') { throw WriteHeld::readFailed('balance', $read, 'not_usd'); }
        if (!self::sufficient($balance, $cost)) { throw new WriteHeld('registrar_balance_insufficient',$cost); }
    }
    /** Money refuses anything but an exact amount, which bccomp would read as zero. */
    public static function compare(string $a, string $b): int
    { return bccomp((new Money($a, 'USD'))->amount, (new Money($b, 'USD'))->amount, 6); }
}
