<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
/** The first year and renewals are priced apart, and often differ. The price list explains why. */
final class FirstYearPrice
{
    public const WHY = 'Registrars price registration and renewal separately.';
    /** Under the price list, when any ending's first year differs from its renewal. */
    public const LIST = self::WHY.' Renewal is the yearly price after the term you buy today ends.';
    public static function differs(?string $first, ?string $renew): bool
    {
        return $first !== null && $first !== '' && $renew !== null && $renew !== '' && $first !== $renew;
    }
}
