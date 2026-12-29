<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\{CheckedAutoRenew, CheckedRenewal, DomainBilling, OwnerAutoRenew};
use Paymenter\Extensions\Servers\Domains\Renewal\PaymentClearanceFailure;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{
    ChangeAccess, ChangeReference, CheckedDnsChange, DomainManagement, ManagementEvidence, ManagementForms, ManagementStopped, OwnerFormValidation, OwnerPorts,
};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{ReadDeferred, ReadFailed};

/** The host authenticates the actor and consumes approval once. The writer checks the approved effect. */
enum DomainChanges: string
{
    case Dns = 'dns';
    case Nameservers = 'nameservers';
    case AutoRenew = 'auto_renew';
    case RenewNow = 'renew_now';

    public function preview(User $actor, int $ownerId, int $domainId, #[\SensitiveParameter] array $input): array
    {
        try {
            $d = ChangeAccess::domain($actor, $ownerId, $domainId);
            $preview = match ($this) {
                self::RenewNow => app(DomainBilling::class)->previewChecked($d, (int)$actor->id, $input),
                self::AutoRenew => CheckedAutoRenew::preview($d, (int)$actor->id, $input),
                self::Nameservers => CheckedDnsChange::nameservers($actor, $d, app(OwnerPorts::class)->forDomain($d), $input),
                self::Dns => CheckedDnsChange::preview($d, (int)$actor->id, app(OwnerPorts::class)->forDomain($d), $input),
            };
            return ['state'=>'preview', 'kind'=>$this->value, 'actor_id'=>(int)$actor->id, 'owner_id'=>$ownerId] + $preview;
        } catch (ModelNotFoundException|PaymentClearanceFailure|DecryptException|\DomainException $error) { return $this->refusal($error); }
    }

    public function submit(User $actor, int $ownerId, int $domainId, string $reference, #[\SensitiveParameter] string $token): array
    {
        try {
            $d = ChangeAccess::domain($actor, $ownerId, $domainId);
            $ref = new ChangeReference($ownerId, $reference);
            return match ($this) {
                self::RenewNow => $this->confirmed(app(DomainBilling::class)->submitChecked($d, (int)$actor->id, $ref, CheckedRenewal::open($token))),
                self::AutoRenew => $this->confirmed(app(OwnerAutoRenew::class)->submitChecked($actor, $d, $ref, CheckedAutoRenew::open($token))),
                self::Dns, self::Nameservers => $this->management($actor, $d, $ref, CheckedDnsChange::open($token, $this->value)),
            };
        } catch (ModelNotFoundException|PaymentClearanceFailure|DecryptException|\DomainException $error) { return $this->refusal($error); }
    }

    /** Database only. Staff supply the original owner even after a change of ownership. */
    public function status(User $reader, int $ownerId, int $domainId, string $reference): array
    {
        try {
            $d = ChangeAccess::domain($reader, $ownerId, $domainId, lookup: true, invoice: $this === self::RenewNow);
            $ref = new ChangeReference($ownerId, $reference);
            if ($this === self::RenewNow || $this === self::AutoRenew) {
                $receipt = $this === self::RenewNow ? CheckedRenewal::receipt($ref, $domainId) : CheckedAutoRenew::receipt($ref, $domainId);
                return $receipt ? $this->confirmed($receipt) : $this->result('unknown', ChangeReason::NoRequest);
            }
            $op = $d->operations()->where('operation_key', $ref->operationKey)->first();
            if (!$op) { return $this->result('unknown', ChangeReason::NoRequest); }
            CheckedDnsChange::requireScope($op, $d, $ownerId, $this->value);
            return $this->operation($op);
        } catch (ModelNotFoundException|PaymentClearanceFailure|DecryptException|\DomainException $error) { return $this->refusal($error); }
    }

    private function management(User $actor, Domain $d, ChangeReference $ref, CheckedDnsChange $checked): array
    {
        $checked->requireActor($d, (int)$actor->id);
        try {
            $op = app(ManagementForms::class)->submitChecked($actor, $d, $ref->hex, $checked);
        } catch (UniqueConstraintViolationException|ModelNotFoundException|\DomainException $error) {
            // A concurrent submission can finish while the inventory read is in flight.
            $op = Operation::where('operation_key', $ref->operationKey)->first();
            if (!$op) { throw $error; }
            $d = ChangeAccess::domain($actor, (int)$d->user_id, (int)$d->id);
            $checked->requireSame($op, $d, (int)$actor->id);
        }
        return $this->operation($op);
    }

    private function operation(Operation $op): array
    {
        $attempt = $op->managementAttempt();
        $state = match (true) {
            $op->state === 'succeeded' && ManagementEvidence::historical($op) => 'confirmed',
            $op->state === 'rejected' && ManagementEvidence::historical($op) && !ManagementEvidence::staffFailed($op) => 'refused',
            in_array($op->state, ['pending','uncertain'], true) && $attempt?->sendState() === SendState::Sent
                && isset($attempt->ack['record_id']) => 'sent',
            !$attempt?->sealed() && (in_array($op->state, ['queued','waiting'], true) || ManagementEvidence::recoverable($op)) => 'waiting',
            default => 'unknown',
        };
        $reason = $state === 'refused' ? ChangeReason::tryFrom((string)$op->safe_code) ?? ChangeReason::ManagementUnavailable : null;
        return $this->result($state, $reason, (int)$op->id);
    }

    private function refusal(\Throwable $error): array
    {
        $reason = match (true) {
            $error instanceof ModelNotFoundException => ChangeReason::NotOwner,
            $error instanceof ManagementStopped => ChangeReason::tryFrom($error->reason) ?? ChangeReason::ManagementUnavailable,
            $error instanceof PaymentClearanceFailure => $error->openInvoices ? ChangeReason::PaymentOpen : ChangeReason::PaymentUnavailable,
            $this === self::RenewNow || $this === self::AutoRenew => ChangeReason::RenewalUnavailable,
            $error instanceof OwnerFormValidation => $this === self::Nameservers ? ChangeReason::InvalidNameservers : ChangeReason::InvalidRecord,
            $error instanceof ReadFailed, $error instanceof ReadDeferred => ChangeReason::ReadUnavailable,
            $error->getMessage() === DomainManagement::PRIOR_UNRESOLVED => ChangeReason::EarlierRequest,
            $error->getMessage() === ManagementProtocol::DNS_CHANGED => ChangeReason::RecordsChanged,
            $error->getMessage() === ManagementForms::RECORDS_REQUIRED => ChangeReason::RecordsUnavailable,
            default => ChangeReason::ManagementUnavailable,
        };
        return $this->result($reason === ChangeReason::OutcomeUnavailable ? 'unknown' : 'refused', $reason);
    }

    private function confirmed(array $receipt): array
    {
        return $this->result('confirmed', operation: $receipt['operation_id'] ?? null) + $receipt;
    }

    private function result(string $state, ?ChangeReason $reason = null, ?int $operation = null): array
    {
        return ['state'=>$state, 'reason'=>$reason?->value, 'operation_id'=>$operation, 'kind'=>$this->value,
            'next'=>$reason?->next() ?? ($state === 'confirmed' ? null : 'check_status')];
    }
}
