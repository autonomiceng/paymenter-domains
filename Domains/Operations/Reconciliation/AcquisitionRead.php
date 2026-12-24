<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Reconciliation;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;

use Paymenter\Extensions\Servers\Domains\Data\{AttemptEvidence, NameserverEvidence};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\ReadToken;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\StatusRead;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;

/** Locked snapshot for a read of the original acquisition. */
final readonly class AcquisitionRead
{
    public function __construct(public AttemptEvidence $attempt, public string $stamp, public string $contract,
        public ?NameserverEvidence $requestedNameservers, public bool $watch, public StatusRead $mode,
        public \DateTimeImmutable $until, public ReadToken $token) {}

    public function overdue(): bool { return $this->mode === StatusRead::Overdue; }

    public static function requestedNameservers(Operation $op): ?NameserverEvidence
    {
        if ($op->action !== 'transfer' || !Profiles::of($op->registrar_key)?->transferCustomNameservers) { return null; }
        try {
            return NameserverEvidence::requested(RegistrationDns::ordered($op), 'transfer_request',
                $op->acquisitionAttemptFacts()->sealedAt);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function stamp(Operation $op, Domain $domain): string
    {
        $facts = static fn ($model) => array_map($model->getAttribute(...), array_keys($model->getAttributes()));
        return hash('sha256', json_encode([$facts($op), $facts($domain)], JSON_THROW_ON_ERROR));
    }
}
