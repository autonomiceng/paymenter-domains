<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CallRefused;

/** The daily shares of a registrar account's calls, one rule for every registrar. A kind of read stops once all of today's
 * calls reach its percentage, so each kind keeps a part the ones before it can't touch. Paid orders, renewals, checking
 * their results and what customers and staff ask for on a domain have no share: the last part of the day is theirs alone. */
enum ReadShare: int
{
    /** Search, transfer checks and the carts of visitors who are not signed in. */
    case Visitors = 40;
    case Prices = 50;
    /** Scheduled holding refreshes, transfer checks and domain imports. */
    case Background = 60;
    /** The checks of a signed-in customer's cart. Nothing is paid yet, so they can't use up the day either. */
    case Carts = 80;

    public function of(int $daily): int { return intdiv($daily * $this->value, 100); }

    /** Whether the share has a call left now. An unreadable count lets the read run, so the send guard decides. */
    public function open(AccountBinding $binding): bool
    {
        try { return (new CallReservations(Offers::reservations($binding), $binding->environment))->left($binding, $this) > 0; }
        catch (CallRefused) { return true; }
    }

    /** Runs one read with every send it makes held to the share. */
    public function run(AccountBinding $binding, \Closure $read): mixed
    {
        $identity = Account::where('server_id', $binding->serverId)->sole()->stable_identity;
        return CallReservations::withShare($this, $binding->registrarKey, $identity, $read, $binding->environment);
    }
}
