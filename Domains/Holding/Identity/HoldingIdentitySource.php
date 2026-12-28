<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Identity;
use Paymenter\Extensions\Servers\Domains\{Holding\Adoption\AdoptionSite, Models\Domain, Registrars\Dispatch\Profiles};

/** Derives provenance from retained locked rows, never a caller-provided identity. */
final class HoldingIdentitySource
{
    public const EVIDENCE_UNAVAILABLE = 'Adoption evidence unavailable; staff review required.';
    public const CHECKOUT_CHANGED='Holding checkout identity changed.';
    public const ROUTE_CHANGED='Holding checkout route changed.';
    public static function resolve(Domain $d, array $native, $account, ?\Illuminate\Support\Collection $cancel = null): array
    {
        try { $snapshot = $d->snapshot ?? []; }
        catch (\Throwable $error) { throw new \DomainException(self::EVIDENCE_UNAVAILABLE, previous: $error); }
        if (!isset($snapshot['holding']) && $d->provenance !== 'adopted') {
            $c = $snapshot['checkout'] ?? [];
            foreach (['user_id', 'service_id', 'order_id', 'product_id', 'annual_plan_id'] as $key) {
                if (($c[$key] ?? null) !== $native[$key]) { throw new \DomainException(self::CHECKOUT_CHANGED); }
            }
            if (($c['name'] ?? null) !== $d->domain || ($c['action'] ?? null) !== $native['route_action']) {
                throw new \DomainException(self::ROUTE_CHANGED);
            }
            return ['kind' => 'checkout', 'native_identity' => $native];
        }
        $h = $snapshot['holding'] ?? null;
        if ($d->provenance !== 'adopted' || isset($snapshot['checkout']) || !is_array($h)
            || ($h['version'] ?? null) !== 1 || ($h['name'] ?? null) !== $d->domain
            || ($h['native_identity'] ?? null) !== $native || $native['route_action'] !== 'register'
            || ($h['registrar_key'] ?? null) !== $d->registrar_key || ($h['account_fingerprint'] ?? null) !== $d->account_fingerprint
            || $d->account_fingerprint !== $account->account_fingerprint || ($h['environment'] ?? null) !== $account->environment
            || !AdoptionSite::allows($account->environment)
            || ($h['generation'] ?? null) !== $d->authority_generation || $d->authority_generation < 1
            || !is_int($h['confirmed_revision'] ?? null) || $h['confirmed_revision'] < 1
            || !is_bool($h['do_not_renew'] ?? null) || !array_key_exists('cancellation_id', $h)
            || ($h['do_not_renew'] ? !$cancel?->contains(fn ($c) => $c instanceof \App\Models\ServiceCancellation
                && (int) $c->id === $h['cancellation_id'] && (int) $c->service_id === (int) $d->service_id && $c->type === 'end_of_period') : $h['cancellation_id'] !== null)
            || !preg_match('/^[a-f0-9]{64}$/D', $h['reviewed_digest'] ?? '')
            || !array_key_exists('provider_domain_id', $h) || $d->provider_domain_id !== $h['provider_domain_id']
            || (Profiles::of($d->registrar_key)?->renewalByName === false && !preg_match('/^[1-9][0-9]{0,19}$/D', $d->provider_domain_id ?? ''))) {
            throw new \DomainException('Original adoption identity requires staff review.');
        }
        new \Paymenter\Extensions\Servers\Domains\Data\DateEvidence($h['expiry'] ?? '', \Paymenter\Extensions\Servers\Domains\Data\ExpiryPrecision::Date, 'adoption');
        return ['kind' => 'adoption', 'do_not_renew' => $h['do_not_renew'], 'native_identity' => $native, 'holding' => $h, 'prior_operations_stamp' => $h['prior_operations_stamp'] ?? null];
    }
}
