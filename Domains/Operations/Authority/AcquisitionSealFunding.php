<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

/** Funding retained by a seal on this step's original claim. */
final class AcquisitionSealFunding
{
    public static function reference(int $originId, array $funding): array
    {
        return ['origin_attempt_id' => $originId, 'proof_digest' => self::digest($funding)];
    }

    /** The caller has already resolved the original claim on the sealed attempt's operation and step. */
    public static function resolve(AttemptFacts $sealed, ?array $admission, int $originId, array $origin): ?array
    {
        $funding = $origin['funding'] ?? null;
        $data = $admission['evidence'] ?? null;
        if (!is_array($funding) || !is_string($origin['digest'] ?? null) || $origin['digest'] !== $sealed->requestDigest
            || ($admission['source'] ?? null) !== 'local' || ($admission['outcome'] ?? null) !== 'sealed' || !is_array($data)) {
            return null;
        }
        if (!array_key_exists('funding_reference', $data)) {
            return ($data['funding'] ?? null) === $funding ? $funding : null;
        }
        $reference = $data['funding_reference'];
        if (array_key_exists('funding', $data) || !is_array($reference) || count($reference) !== 2
            || ($reference['origin_attempt_id'] ?? null) !== $originId || !is_string($reference['proof_digest'] ?? null)
            || !hash_equals(self::digest($funding), $reference['proof_digest'])) {
            return null;
        }
        return $funding;
    }

    private static function digest(array $funding): string
    {
        return hash('sha256', json_encode($funding, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }
}
