<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, ManagementRequest};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Services\{ManagementEvidence, ManagementReadRecovery, ProfileContactOperations};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementSequence;
/** Durable creation and association are separate management operations, each with one grant. */
final class ManagementProfiles
{
    public static function select(AccountBinding $binding, string $name, #[\SensitiveParameter] array $input, string $key, int $domainId): string
    {
        $d = Domain::whereKey($domainId)->where('account_fingerprint', $binding->fingerprint)->where('domain', $name)->sole();
        $ops = Operation::where('domain_id', $d->id)->orderByDesc('id')->get();
        $existing = $ops->firstWhere('operation_key', $key);
        if ($existing && is_string($frozen = $existing->policy['management']['input']['profile_operation'] ?? null)) { return $frozen; }
        foreach ($ops as $op) {
            if ($op->action !== 'contact_profile' || ($op->policy['management']['input'] ?? null) !== $input) { continue; }
            if (self::open($op, $ops, $d, $key)) { return $op->operation_key; }
        }
        return ManagementSequence::key($key);
    }
    /** The newest approved, unused stage's role and contact. The owner's second step must send exactly these. */
    public static function approved(Domain $d): ?array
    {
        $ops = Operation::where('domain_id', $d->id)->orderByDesc('id')->get();
        return $ops->first(fn ($op) => $op->action === 'contact_profile' && self::open($op, $ops, $d))?->policy['management']['input'];
    }
    private static function open(Operation $op, $ops, Domain $d, ?string $key = null): bool
    {
        return !$ops->contains(fn ($peer) => $peer->operation_key !== $key && ($peer->policy['management']['input']['profile_operation'] ?? null) === $op->operation_key)
            && ManagementEvidence::resolved($op, $d) && $op->state === 'succeeded';
    }
    public static function resolve(ManagementRequest $r, \DateTimeImmutable $now): string
    {
        $p = $r->payload(); $key = $p['profile_operation'] ?? null;
        if (!is_string($key)) { throw new \DomainException('Profile staging proof required.'); }
        $op = Operation::where('operation_key', $key)->sole(); $d = $op->domain;
        $input = $p; unset($input['profile_operation']);
        $read = ManagementReadRecovery::latest($op);
        $at = $read['at'] ?? null;
        if ($op->action !== 'contact_profile' || $op->state !== 'succeeded' || !ManagementEvidence::resolved($op, $d)
            || $d->id !== $r->domainId || $d->domain !== $r->name || $op->account_fingerprint !== $r->binding->fingerprint
            || ($op->policy['management']['input'] ?? null) !== $input || !is_string($at)
            || new \DateTimeImmutable($at) > $now) {
            throw new \DomainException('Fresh owner-bound profile proof required.');
        }
        // A stage is reserved by its first association request, including unsent/retired requests.
        $users = Operation::where('domain_id', $d->id)->where('action', 'contacts')->orderBy('id')->get()
            ->filter(fn ($peer) => ($peer->policy['management']['input']['profile_operation'] ?? null) === $key);
        if ($users->count() !== 1 || $users->first()->operation_key !== $r->key) { throw new \DomainException('Profile staging already consumed.'); }
        $id = $op->attempt['management_ack']['profile_id'] ?? null;
        if (!is_string($id) || $op->profile_fingerprint !== ProfileContactOperations::fingerprint($r->binding, $id)) {
            throw new \DomainException('Profile evidence changed.');
        }
        return $id;
    }
}
