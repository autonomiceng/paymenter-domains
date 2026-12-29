<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;

use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Paymenter\Extensions\Servers\Domains\Data\SendState;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{
    CheckedDnsChange, DomainManagement, ManagementEvidence, ManagementForms, ManagementStopped, OwnerFormValidation, OwnerPorts,
};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{ReadDeferred, ReadFailed};

/** One DNS edit approved by the owner in another extension. See docs/design/management.md. */
final class DnsChanges
{
    /** Null before adds a record. Null after deletes it. Show change and save token privately. */
    public static function preview(User $owner, int $domainId, #[\SensitiveParameter] ?array $before, #[\SensitiveParameter] ?array $after): array
    {
        try {
            $d = app(OwnedDomains::class)->owned($owner, $domainId);
            return ['state'=>'preview'] + CheckedDnsChange::preview($d, app(OwnerPorts::class)->forDomain($d), $before, $after);
        } catch (ModelNotFoundException|\DomainException $error) { return self::refusal($error); }
    }

    /** Submit outside a transaction, with the caller's durable 64-digit lowercase hex reference. */
    public static function submit(User $owner, int $domainId, string $reference, #[\SensitiveParameter] string $token): array
    {
        try {
            $d = app(OwnedDomains::class)->owned($owner, $domainId);
            $key = CheckedDnsChange::key((int)$owner->id, $reference);
            $checked = CheckedDnsChange::open($token);
            $checked->requireOwner($d, (int)$owner->id);
            try {
                $op = app(ManagementForms::class)->submitChecked($owner, $d, $reference, $checked);
            } catch (UniqueConstraintViolationException|ModelNotFoundException|\DomainException $error) {
                // A concurrent write can change the registrar list before planning returns. Different holdings
                // also lock independently, so only the unique key can settle a race between them.
                $op = Operation::where('operation_key', $key)->first();
                if (!$op) { throw $error; }
                $d = app(OwnedDomains::class)->owned($owner, $domainId);
                $checked->requireSame($op, $d, (int)$owner->id);
            }
        } catch (ModelNotFoundException|\DomainException $error) { return self::refusal($error); }
        return self::result($op, $d);
    }

    /** Database only, including after a lost submission response. */
    public static function status(User $owner, int $domainId, string $reference): array
    {
        try {
            $d = app(OwnedDomains::class)->owned($owner, $domainId);
            $op = $d->operations()->where('operation_key', CheckedDnsChange::key((int)$owner->id, $reference))->first();
            if (!$op) { return ['state'=>'unknown', 'reason'=>'no_request', 'operation_id'=>null]; }
            CheckedDnsChange::requireScope($op, $d, (int)$owner->id);
        } catch (ModelNotFoundException|\DomainException $error) { return self::refusal($error); }
        return self::result($op, $d);
    }

    private static function refusal(\Throwable $error): array
    {
        $reason = match (true) {
            $error instanceof ModelNotFoundException => 'not_owner',
            $error instanceof ManagementStopped => $error->reason,
            $error instanceof OwnerFormValidation => 'invalid_record',
            $error instanceof ReadFailed, $error instanceof ReadDeferred => 'read_unavailable',
            $error->getMessage() === DomainManagement::PRIOR_UNRESOLVED => 'earlier_request',
            $error->getMessage() === ManagementProtocol::DNS_CHANGED => 'records_changed',
            $error->getMessage() === ManagementForms::RECORDS_REQUIRED => 'records_unavailable',
            default => 'management_unavailable',
        };
        return ['state'=>'refused', 'reason'=>$reason, 'operation_id'=>null];
    }

    private static function result(Operation $op, Domain $d): array
    {
        $attempt = $op->managementAttempt();
        $state = match (true) {
            $op->state === 'succeeded' && ManagementEvidence::resolved($op, $d) => 'confirmed',
            $op->state === 'rejected' && ManagementEvidence::resolved($op, $d) && !ManagementEvidence::staffFailed($op) => 'refused',
            in_array($op->state, ['pending','uncertain'], true) && $attempt?->sendState() === SendState::Sent
                && isset($attempt->ack['record_id']) => 'sent',
            !$attempt?->sealed() && (in_array($op->state, ['queued','waiting'], true) || ManagementEvidence::recoverable($op)) => 'waiting',
            default => 'unknown',
        };
        return ['state'=>$state, 'reason'=>$state === 'refused' ? $op->safe_code : null, 'operation_id'=>(int)$op->id];
    }
}
