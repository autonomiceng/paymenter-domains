<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Illuminate\Contracts\Encryption\DecryptException;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
/** What stops billing from sending a registered domain its renewal invoice, whatever its expiry day. Staff read each one with its fix;
 * customers only read that no invoice is coming. invoice() proves the same facts again on locked rows. */
enum RenewalHold
{
    /** The registrar said the domain is not in the account. */
    case Ownership;
    /** No registrar account is the one the domain was registered with. */
    case Account;
    /** The account can't send renewals: its server is off, its connection or approval doesn't stand, or it belongs to the other environment. */
    case Connection;
    /** Registrar requests are off for the account. */
    case Requests;
    /** The Paymenter service is not active. */
    case Service;
    /** Orders are paused for this domain. */
    case Spending;

    /** The first hold on this domain, or null. $l: the domain, its service and the account on its server, each null when missing.
     * Price, term and earlier requests are not asked: billing checks them on the invoice day. A database error is thrown. */
    public static function of(array $l): ?self
    {
        $d = $l['domain'];
        return match (true) {
            self::departed($d) => self::Ownership,
            !$d->billing_managed || !in_array($d->status, Domain::REGISTERED, true) => null,
            !$d->registeredWith($l['account']) => self::Account,
            default => Accounts::renewalHold($l['account'], $l['account_facts'] ?? null) ?? match (true) {
                $l['service']?->status !== 'active' => self::Service,
                (bool) (RenewalStop::policy($d)['automatic_spend_paused'] ?? false) => self::Spending,
                default => null,
            },
        };
    }
    /** Billing can't read a damaged observation either. */
    private static function departed(Domain $d): bool
    { try { return RenewalOwnership::blocked($d); } catch (DecryptException) { return true; } }
}
