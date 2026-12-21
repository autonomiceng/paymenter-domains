<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LiveReservationLimit;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\LiveReservations;

/**
 * Scheduled holding refreshes of a NameSilo account stop at half of its daily call cap, through the same headroom scope
 * transfer and offer reads use, so checkout, staff Sync now and renewals keep the rest. Enom keeps its own send guards.
 */
final class BackgroundReads
{
    /** Whether the share has a call left now. An unreadable ledger lets the read run, so it records its own failure. */
    public static function open(AccountBinding $binding): bool
    {
        if ($binding->registrarKey !== 'namesilo') { return true; }
        try { return (new LiveReservations(Offers::reservations($binding), $binding->environment))->headroomOpen($binding); }
        catch (LiveReservationLimit) { return true; }
    }

    /** Runs one background read with every send it makes held to the share. */
    public static function run(AccountBinding $binding, \Closure $read): mixed
    {
        if ($binding->registrarKey !== 'namesilo') { return $read(); }
        $identity = Account::where('server_id', $binding->serverId)->sole()->stable_identity;
        return LiveReservations::withCheckoutHeadroom('namesilo', $identity, $read, environment: $binding->environment);
    }
}
