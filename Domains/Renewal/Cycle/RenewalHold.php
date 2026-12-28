<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Renewal\Cycle;
use Illuminate\Contracts\Encryption\DecryptException;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalEligibility;
/** Why billing issues no renewal invoice for a registered domain, whatever its expiry day and whether or not its Auto-renew is on.
 * Billing's notices and every page that shows Auto-renew ask of(). invoice() proves the same facts again on locked rows. */
enum RenewalHold
{
    /** No registrar account is the one the domain was registered with. */
    case Account;
    /** The account's saved record can't be read. */
    case Unreadable;
    /** The account belongs to the other environment, so it never sends here. */
    case Site;
    /** The Paymenter service is not active. */
    case Service;
    /** The domain has no price it may renew at: its customer's domains are no longer complimentary. */
    case Funding;
    /** Staff paused what this domain may spend. */
    case Spending;
    /** The registrar said the domain is not in the account. */
    case Ownership;
    /** Registrar requests are off for the account. */
    case Requests;
    /** Requests are on, but the account's approval for renewals is missing. */
    case Approval;

    /** Staff restart these for the whole account, and the domain then renews by itself again. The others need something done first. */
    public function resumes(): bool { return $this === self::Requests || $this === self::Approval; }

    /** The first hold on this domain, or null. One that does not resume by itself comes first, so nobody is told to just wait.
     * $l: the domain, its service and the account on its server (each null when missing), plus complimentary as in RenewalEligibility::funded().
     * The price, the term and earlier requests are not asked: they depend on the invoice day, and billing checks them then.
     * A database error is not an answer and is thrown. */
    public static function of(array $l): ?self
    {
        $d = $l['domain'];
        if (!$d->billing_managed || !in_array($d->status, Domain::REGISTERED, true)) { return null; }
        $account = $d->registeredWith($l['account']) ? Accounts::renewalHold($l['account']) : self::Account;
        return match (true) {
            $account !== null && !$account->resumes() => $account,
            $l['service']?->status !== 'active' => self::Service,
            !RenewalEligibility::funded($l) => self::Funding,
            // Settings that can't be read already make Auto-renew Off.
            RenewalStop::policy($d) !== null && RenewalEligibility::spendingPaused($d) => self::Spending,
            self::departed($d) => self::Ownership,
            default => $account,
        };
    }
    /** Billing can't read a damaged observation either, so it holds the domain. */
    private static function departed(Domain $d): bool
    { try { return RenewalOwnership::blocked($d); } catch (DecryptException) { return true; } }
}
