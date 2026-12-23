<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Identity;
use Paymenter\Extensions\Servers\Domains\{Operations\Reconciliation\OperationTerminalProof, Catalogue\TermSupport};
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionMapping;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;

/** Renewal-only union. Original adoption remains the root after completed renewals. */
final readonly class HoldingAnchor
{
    private function __construct(public string $kind, public ?Operation $operation) {}
    /** A previous generation is accepted only as unchanged, proved-unsent adoption history. */
    public static function resolved(Operation $op, array $l): bool
    {
        $d = $l['domain'];
        return RenewalAuthority::resolved($op, $d, AccountBindings::binding($l['account'])) || self::adopted($op, $l);
    }
    /** Unchanged, proved-unsent history of the generation an adoption replaced. */
    public static function adopted(Operation $op, array $l): bool
    {
        $d = $l['domain']; $source = $l['identity_source'];
        if ($source['kind'] !== 'adoption' || $op->authority_generation !== $source['holding']['generation'] - 1) { return false; }
        $history = $l['operations']->filter(fn ($row) => $row->authority_generation === $source['holding']['generation'] - 1)->values();
        $stamp = $source['prior_operations_stamp'] ?? null;
        if (!is_string($stamp) || !hash_equals($stamp, AdoptionMapping::stamp($history->map(fn ($row) => $row->getRawOriginal())->all()))) { return false; }
        $previous = clone $d; $previous->authority_generation--;
        return $history->every(fn ($row) => OperationTerminalProof::safe($row, $previous));
    }
    /** The date and the number of steps after the restores staff confirmed from this confirmed date on (StaffHoldingReview). @return array{?string,int} */
    private static function restored(Domain $d, ?string $expiry): array
    {
        $steps = 0;
        foreach ($d->renewal_policy['staff_holdings'] ?? [] as $row) {
            if (($row['action'] ?? null) === 'restored' && $expiry !== null && ($row['before']['expiry'] ?? null) === $expiry) { $expiry = $row['after']['expiry']; $steps++; }
        }
        return [$expiry, $steps];
    }
    /** The completed operation still proves the holding when only confirmed restores moved its date since. */
    public static function completed(Operation $op, Domain $d, AccountBinding $binding): bool
    {
        $was = clone $d; $from = $op->confirmed_expires_at?->format('Y-m-d');
        if (self::restored($d, $from)[0] === $d->provider_expires_at?->format('Y-m-d')) { $was->provider_expires_at = $from; }
        return RenewalAuthority::completed($op, $was, $binding);
    }
    public static function resolve(array $l): self
    {
        $d = $l['domain']; $a = $d->renewal_policy['billing_anchor'] ?? [];
        $binding = AccountBindings::binding($l['account']);
        $prior = $l['operations']->firstWhere('operation_key', $a['operation_key'] ?? null);
        $source = $l['identity_source'];
        if (($a['expiry'] ?? null) !== $d->provider_expires_at?->format('Y-m-d')) { throw new \DomainException('Confirmed renewal anchor requires review.'); }
        if ($source['kind'] === 'adoption') {
            $h = $source['holding']; $last = null;
            [$expiry, $steps] = self::restored($d, $h['expiry']); $revision = $h['confirmed_revision'] + $steps;
            foreach ($l['operations'] as $op) {
                if ($op->action !== 'renew' || $op->state !== 'succeeded') { continue; }
                $historical = clone $d; $historical->provider_expires_at = $op->confirmed_expires_at;
                if ($op->base_expires_at?->format('Y-m-d') !== $expiry
                    || TermSupport::extend($op->base_expires_at, (int) $op->term)?->format('Y-m-d') !== $op->confirmed_expires_at?->format('Y-m-d') || ($op->policy['renewal']['confirmed_revision'] ?? null) !== $revision
                    || $op->expected_expires_at?->format('Y-m-d') !== $op->confirmed_expires_at?->format('Y-m-d')
                    || !RenewalAuthority::completed($op, $historical, $binding)) { throw new \DomainException('Adoption renewal revision chain requires review.'); }
                RenewalAuthority::requireCostAnchor($op);
                [$expiry, $steps] = self::restored($d, $op->confirmed_expires_at->format('Y-m-d')); $revision += 1 + $steps; $last = $op;
            }
            if ($d->confirmed_revision !== $revision || $d->provider_expires_at?->format('Y-m-d') !== $expiry
                || ($a['confirmed_revision'] ?? null) !== $revision) { throw new \DomainException('Adoption current revision requires review.'); }
            if (!$last) {
                if ($a !== ['kind' => 'adoption', 'expiry' => $expiry, 'confirmed_revision' => $revision]) {
                    throw new \DomainException('Original adoption anchor requires review.');
                }
                return new self('adoption', null);
            }
            if (($a['kind'] ?? null) !== 'completed_operation' || $prior?->id !== $last->id) { throw new \DomainException('Latest adopted renewal anchor requires review.'); }
        }
        if (!$prior || !self::completed($prior, $d, $binding)) { throw new \DomainException('Completed renewal anchor requires review.'); }
        return new self('completed_operation', $prior);
    }
}
