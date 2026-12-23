<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;

use Paymenter\Extensions\Servers\Domains\Data\{Disposition, DriverResult, Evidence, RejectionBasis, ResultReason, SendState};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, AttemptFacts};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{RefusalKind, RegistrarReply};

final class RegistrationRefusals
{
    public const CODE = 'registration_provider_rejected';
    private const REPLY = ['disposition' => 'rejected', 'send_state' => 'sent', 'reason' => 'proven_rejected', 'discrepancies' => []];
    private const DECISION = ['disposition' => 'rejected', 'rejection_basis' => 'provider_proof', 'charge_absent' => true];

    /** Only a refusal of the order itself proves no purchase and returns the payment. Every other kind waits for staff. */
    public static function result(AdmittedOperation $op, RefusalKind $kind, ?RegistrarReply $reply): DriverResult
    {
        $evidence = new Evidence(registrarReply: $reply, registrationRefusal: new RegistrationRefusal($op, $kind));
        return $kind === RefusalKind::Order
            ? new DriverResult($op->binding, Disposition::Rejected, SendState::Sent, ResultReason::ProvenRejected, $evidence, rejectionBasis: RejectionBasis::ProviderProof)
            : new DriverResult($op->binding, Disposition::Unknown, SendState::PossiblySent, ResultReason::Unresolved, $evidence);
    }

    public static function record(Operation $op, Domain $d, DriverResult $result): ?array
    {
        if ($result->rejectionBasis !== RejectionBasis::ProviderProof || $result->binding->fingerprint !== $op->account_fingerprint
            || $d->status !== 'registration_pending' || !($attempt = $op->acquisitionAttempt())
            || !($proof = self::boundReply($op, $d, $attempt))
            || $proof !== $result->evidence()->registrationRefusal?->record) { return null; }
        $d->update(['status' => 'registration_rejected']);
        return ['evidence' => self::DECISION, 'state' => 'rejected', 'safe_code' => self::CODE];
    }

    public static function proved(Operation $op, Domain $d, AttemptFacts $facts): bool
    {
        if ($op->safe_code !== self::CODE || $d->status !== 'registration_rejected'
            || !($attempt = $op->acquisitionAttempt()) || $attempt->facts->token != $facts->token) { return false; }
        $decision = $attempt->decision();
        return ($decision['source'] ?? null) === 'reply' && ($decision['outcome'] ?? null) === 'rejected'
            && ($decision['evidence'] ?? null) === self::DECISION && self::boundReply($op, $d, $attempt) !== null;
    }

    private static function boundReply(Operation $op, Domain $d, AcquisitionAttempt $attempt): ?array
    {
        $facts = $attempt->facts;
        $reply = $attempt->reply();
        $evidence = $reply['evidence']['evidence'] ?? [];
        $proof = $evidence['registrationRefusal']['record'] ?? null;
        $funding = $attempt->claimFunding();
        if ($op->action !== 'register' || $op->registrar_key !== $d->registrar_key
            || $op->domain_id !== $d->id || $op->service_id !== $d->service_id || $op->server_id !== $d->server_id
            || $op->account_fingerprint !== $d->account_fingerprint || $op->authority_generation !== $d->authority_generation
            || $op->authority_generation < 1 || $op->provider_order_id !== null || $op->confirmed_expires_at !== null
            || $d->provider_domain_id !== null || $d->provider_expires_at !== null
            || !$facts->current || !$attempt->sealed() || $facts->sendState !== SendState::Sent || $facts->grantConsumedAt === null
            || $facts->claimedAt === null || $facts->requestDigest !== $attempt->digest() || $facts->requestDigest === null
            || $facts->authorizedAmount === null || $facts->authorizedCurrency !== 'USD' || $attempt->registrationAdmission() === null
            || $funding === null || $funding !== $attempt->sealFunding()
            || ($reply['source'] ?? null) !== 'reply' || ($reply['outcome'] ?? null) !== 'rejected'
            || ($reply['evidence']['execution'] ?? null) !== self::REPLY
            || ($reply['evidence']['charge'] ?? null) !== null || ($reply['evidence']['order_candidates'] ?? []) !== []
            || ($evidence['domain'] ?? null) !== null || ($evidence['charge'] ?? null) !== null
            || ($evidence['candidates'] ?? []) !== [] || ($evidence['registration'] ?? null) !== null
            || array_intersect_key($op->cost ?? [], ['actual' => true, 'execution' => true])) { return null; }
        return $proof === [
            'operation_key' => $op->operation_key, 'claim_key' => $attempt->originClaimKey(), 'generation' => $op->authority_generation,
            'server_id' => $op->server_id, 'account_fingerprint' => $op->account_fingerprint, 'name' => $d->domain,
            'years' => $op->term, 'kind' => RefusalKind::Order->value,
        ] ? $proof : null;
    }
}
