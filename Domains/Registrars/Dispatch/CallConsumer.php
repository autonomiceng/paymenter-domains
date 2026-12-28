<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;

use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CallRefused;

/** Who a registrar call is for. Every counted call names one, and share() says how much of the day it may use. */
enum CallConsumer: string
{
    /** Search, transfer checks and the carts of visitors who are not signed in. */
    case Holding = 'Holding refresh';
    case Discovery = 'Holding discovery';
    case Storefront = 'Storefront';
    /** A signed-in customer's cart, its price quotes and an unpaid invoice. */
    case Cart = 'Cart and checkout';
    case Registration = 'Registration';
    case Renewal = 'Renewal';
    case Transfer = 'Transfer';
    case Catalogue = 'Catalogue';
    case Staff = 'Staff';
    case CustomerManagement = 'Customer management';
    case StaffManagement = 'Staff management';
    case Balance = 'Scheduled balance check';

    /** Whose cart this request fills: a visitor's counts as search, because anyone can fill one. */
    public static function shopper(): self { return Auth::guest() ? self::Storefront : self::Cart; }

    public static function operation(string $action): self
    {
        return match ($action) {
            'register', 'registration', 'registration_contact' => self::Registration,
            'renew', 'renewal' => self::Renewal,
            'transfer', 'transfer_contact' => self::Transfer,
            default => self::StaffManagement,
        };
    }

    /** One rule for every registrar: a consumer stops once all of the account's calls today reach this percentage, so each keeps
     * a part the ones before it can't touch. Staff set search's own (CallLimits), and one above the fixed shares below costs them
     * theirs on a busy day. The last part belongs to the calls without a share: paid orders, renewals and their results, and
     * what customers and staff do on a domain. */
    private function share(\Closure $search): ?int
    {
        return match ($this) {
            self::Storefront => $search(),
            self::Catalogue => 50,
            self::Holding, self::Discovery => 60,
            self::Cart => 80,
            // One call a day for each account, and staff need the balance most on the day the calls run out.
            self::Balance => null,
            self::Registration, self::Renewal, self::Transfer, self::Staff, self::CustomerManagement, self::StaffManagement => null,
        };
    }

    /** The calls of the day at which this consumer stops, or null when only the whole limit stops it. $search gives the account's
     * saved share and is asked for search alone, so no other call waits for that setting.
     * @param \Closure(): int $search */
    public function limit(int $daily, \Closure $search): ?int { return ($share = $this->share($search)) === null ? null : intdiv($daily, 100) * $share + intdiv($daily % 100 * $share, 100); }

    /** Whether to start this work now. Only advice: the reservation of each call decides. An unreadable count lets the work start. */
    public function open(AccountBinding $binding): bool
    {
        try { return (new CallReservations(Offers::reservations($binding), $binding->environment))->left($binding, $this) > 0; }
        catch (CallRefused) { return true; }
    }
}
