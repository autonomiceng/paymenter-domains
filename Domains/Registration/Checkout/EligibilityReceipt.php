<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;

use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\SaleSelection;
use Paymenter\Extensions\Servers\Domains\Services\CheckoutCheckExpired;

/** A cart may reuse its own recent observation only after rechecking the published offer. */
final class EligibilityReceipt
{
    // Reserve time for the remaining batch, pacing waits and native lock acquisition.
    private const REFRESH_HEADROOM_SECONDS = 60;
    public const LIFETIME_SECONDS = 300;

    public static function issue(string $name, SaleSelection $selection, array $identity, ?array $transfer, \DateTimeImmutable $started): array
    {
        return ['transfer' => $transfer, 'identity' => $identity, 'selection' => get_object_vars($selection),
            'name' => $name, 'observed' => $started->getTimestamp(), 'expires' => $started->modify('+5 minutes')->getTimestamp()];
    }

    public static function matches(array $receipt, string $name, array $identity): bool
    { return $receipt['identity'] === $identity && $receipt['name'] === $name; }

    public static function selection(mixed $receipt, string $name, array $identity, int $now): SaleSelection
    {
        if (!is_array($receipt)) { throw new CheckoutCheckExpired; }
        if (!self::matches($receipt, $name, $identity) || $receipt['observed'] > $now) { throw new \DomainException('Refresh the domain check.'); }
        if ($receipt['expires'] <= $now || ($receipt['comparison'] ?? false)) { throw new CheckoutCheckExpired; }
        return new SaleSelection(...$receipt['selection']);
    }

    public static function reusable(mixed $receipt, SaleSelection $previous, SaleSelection $selection, Clock $clock): bool
    {
        if ($selection->action === 'register' && (!is_array($receipt)
            || $receipt['expires'] <= $clock->now()->getTimestamp() + self::REFRESH_HEADROOM_SECONDS)) { return false; }
        $old = get_object_vars($previous); $current = get_object_vars($selection);
        unset($old['priceRevision'], $current['priceRevision']);
        return $old === $current && $previous->priceRevision <= $selection->priceRevision;
    }
}
