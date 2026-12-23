<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LiveReservationLimit;

/** Scheduled holding refreshes and transfer checks stop at half of an account's daily calls, so checkout, staff Sync now
 * and renewals keep the rest. */
final class BackgroundReads
{
    private const PERCENT = 50;

    /** Whether the share has a call left now. An unreadable count lets the read run, so the send guard decides. */
    public static function open(AccountBinding $binding): bool
    {
        try { return Offers::headroomOpen($binding, self::PERCENT); }
        catch (LiveReservationLimit) { return true; }
    }

    /** Runs one background read with every send it makes held to the share. */
    public static function run(AccountBinding $binding, \Closure $read): mixed
    { return Offers::withHeadroom($binding, self::PERCENT, $read); }
}
