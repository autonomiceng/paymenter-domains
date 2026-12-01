<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;

use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};

final class CheckoutEvidence
{
    public const DIGEST = 'checkout_digest';

    public static function digest(Domain $domain, array $checkout): string
    {
        return hash('sha256', json_encode([
            (int) $domain->id, (int) $domain->server_id, $domain->registrar_key, $domain->account_fingerprint,
            $domain->authority_generation, $checkout,
        ], JSON_THROW_ON_ERROR));
    }

    public static function require(Operation $operation, Domain $domain): array
    {
        $checkout = $domain->snapshot['checkout'] ?? null;
        $policy = $operation->policy ?? [];
        self::guardFormat($policy);
        if (!is_array($checkout) || $checkout === [] || (int) $operation->domain_id !== (int) $domain->id) {
            throw new \DomainException('Frozen checkout evidence is missing.');
        }
        // A digest explicitly identifies the new format. A missing legacy copy never selects it.
        $matches = array_key_exists(self::DIGEST, $policy)
            ? hash_equals(self::digest($domain, $checkout), $policy[self::DIGEST])
            : ($policy['checkout'] ?? null) === $checkout;
        if (!$matches) { throw new \DomainException('Frozen checkout evidence changed.'); }
        return $checkout;
    }

    public static function guardFormat(array $policy): void
    {
        if (array_key_exists(self::DIGEST, $policy)
            && (array_key_exists('checkout', $policy) || !is_string($policy[self::DIGEST])
                || !preg_match('/^[a-f0-9]{64}$/D', $policy[self::DIGEST]))) {
            throw new \DomainException('Invalid checkout digest evidence.');
        }
    }

    public static function guardUpdate(array $before, array $after): void
    {
        $keys = ['checkout' => true, self::DIGEST => true];
        if (array_intersect_key($before, $keys) !== array_intersect_key($after, $keys)) {
            throw new \DomainException('Checkout evidence is frozen.');
        }
    }
}
