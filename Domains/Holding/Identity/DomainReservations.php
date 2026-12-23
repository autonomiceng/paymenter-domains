<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
// Terminal-history policy adapted from Enom d2c55e2 Services/DomainReservations.php.
namespace Paymenter\Extensions\Servers\Domains\Holding\Identity;

use Paymenter\Extensions\Servers\Domains\Money\Native\MoneyLockContext;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureProof;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundPayment, RefundProof};

final class DomainReservations
{
    /** Caller holds policy/catalogue locks; outer native checkout owns all invoice/service writes. */
    public static function reserve(array $attributes, array $allowedTlds): Domain
    {
        $name = CanonicalName::parse($attributes['domain'] ?? '', $allowedTlds);
        return DB::transaction(static function () use ($attributes, $name): Domain {
            self::releaseLocked($name['domain']);
            // The database's global unique key arbitrates absent-row races across all sellers.
            return Domain::create(array_replace($attributes, $name, ['reservation_name' => $name['domain']]));
        });
    }

    public static function releaseTerminal(string $input): void
    {
        $name = CanonicalName::normalize($input);
        DB::transaction(static fn () => self::releaseLocked($name));
    }

    /** Unfunded closure must release inside its SAME full native-prefix transaction. */
    public static function releaseUnfunded(array $locks): void
    {
        if(DB::transactionLevel()!==1){throw new \LogicException('Unfunded release requires the outer retirement transaction.');}
        UnpaidAcquisitionProof::require($locks,true);
        Domain::whereKey($locks['domain']->id)->update(['reservation_name'=>null]);
    }

    /** A confirmed departure frees the name inside its own money decision, after its record is written. */
    public static function releaseDeparted(array $locks): void
    {
        $d=$locks['domain'];
        if(!MoneyLockContext::ownsFullHolding($locks)||DB::transactionLevel()!==1||($locks['advisory']??true)||$d->status!=='departed'||!DepartureProof::matches($d)
            ||$d->reservation_name!==$d->domain){throw new \DomainException('No retained departure.');}
        Domain::whereKey($d->id)->where('reservation_name',$d->domain)->update(['reservation_name'=>null]);
        $d->setRawAttributes([...$d->getAttributes(),'reservation_name'=>null],true);
        if(!DepartureProof::verified(Domain::whereKey($d->id)->firstOrFail())){throw new \DomainException('No retained departure.');}
    }

    private static function releaseLocked(string $name): void
    {
        $domain = Domain::where('reservation_name', $name)->lockForUpdate()->first();
        if (!$domain) { return; }
        if (!self::finished($domain, true)) { throw new \DomainException('This domain already has an order.'); }
        // Single release writer; ordinary model edits cannot clear a reservation.
        Domain::whereKey($domain->id)->update(['reservation_name' => null]);
    }

    /** Whether an order here still keeps the name. Searches read this, so they offer a name exactly when checkout would release it. */
    public static function held(string $name): bool
    {
        $domain = Domain::where('reservation_name', $name)->first();
        return $domain !== null && !self::finished($domain, false);
    }

    /** The order was never sent, or its transfer code timed out, and its payment went back. */
    private static function finished(Domain $domain, bool $lock): bool
    {
        if (!in_array($domain->status, ['registration_rejected', 'transfer_rejected', 'cancelled'], true)
            || $domain->provider_expires_at !== null || $domain->provider_domain_id !== null) { return false; }
        $operations = $domain->operations()->orderBy('id')->when($lock, static fn ($q) => $q->lockForUpdate())->get();
        return $operations->whereIn('action', ['register', 'transfer'])->isNotEmpty()
            && !$operations->contains(static fn (Operation $op): bool => !self::resolved($op, $domain));
    }

    private static function resolved(Operation $operation, Domain $domain): bool
    {
        // A paid acquisition keeps its exact holding identity until its own share is back in full. The old invoice is only
        // read: checkout must not lock it after these rows, and a finished return never needs this holding again.
        if (in_array($operation->action, ['register','transfer'], true) && $operation->funding_basis === 'paid_invoice'
            && !RefundPayment::returned($operation)) { return false; }
        if ((int) $operation->authority_generation < 1 || $operation->account_fingerprint === null
            || $operation->state !== 'rejected' || $operation->confirmed_expires_at !== null
            || (int) $operation->service_id !== (int) $domain->service_id
            || (int) $operation->server_id !== (int) $domain->server_id
            || $operation->registrar_key !== $domain->registrar_key
            || $operation->account_fingerprint !== $domain->account_fingerprint
            || (int) $operation->authority_generation !== (int) $domain->authority_generation) { return false; }
        if ($operation->action === 'transfer' && RefundProof::transferTimeout($operation, $domain)) { return true; }
        return OperationTerminalProof::safe($operation, $domain);
    }
}
