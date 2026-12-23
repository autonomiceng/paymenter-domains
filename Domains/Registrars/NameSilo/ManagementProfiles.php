<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{ProfileContactOperations, RegistrationProfiles};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{
    ManagementEvidence, ManagementReadRecovery, ManagementRequest, ManagementSequence,
};
/** Durable creation and association are separate management operations, each with one grant. */
final class ManagementProfiles
{
    public static function profileKey(?array $input): ?string
    { return is_string($key = $input['profile_operation'] ?? null) ? $key : null; }
    public static function withProfileKey(array $input, string $key): array
    { $input['profile_operation'] = $key; return $input; }
    public static function withoutProfileKey(array $input): array
    { unset($input['profile_operation']); return $input; }

    public static function select(AccountBinding $binding, string $name, #[\SensitiveParameter] array $input, string $key, int $domainId): string
    {
        $d = Domain::whereKey($domainId)->where('account_fingerprint', $binding->fingerprint)->where('domain', $name)->sole();
        $ops = Operation::where('domain_id', $d->id)->orderByDesc('id')->get();
        $existing = $ops->firstWhere('operation_key', $key);
        if ($existing && ($frozen = self::profileKey($existing->policy['management']['input'] ?? null)) !== null) { return $frozen; }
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
        return !$ops->contains(fn ($peer) => $peer->operation_key !== $key && self::profileKey($peer->policy['management']['input'] ?? null) === $op->operation_key)
            && ManagementEvidence::resolved($op, $d) && $op->state === 'succeeded';
    }
    /** The contact a lost contactAdd reply left in the account, null when none was made. */
    public static function created(ManagementRequest $r, #[\SensitiveParameter] array $list): ?string
    {
        return ProfileContactOperations::created($r->binding, Operation::where('operation_key', $r->key)->sole(), $list,
            RegistrationProfiles::parameters($r->payload()['contact']));
    }
    public static function resolve(ManagementRequest $r, \DateTimeImmutable $now): string
    {
        $p = $r->payload(); $key = self::profileKey($p);
        if (!is_string($key)) { throw new \DomainException('Profile staging proof required.'); }
        $op = Operation::where('operation_key', $key)->sole(); $d = $op->domain;
        $input = self::withoutProfileKey($p);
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
            ->filter(fn ($peer) => self::profileKey($peer->policy['management']['input'] ?? null) === $key);
        if ($users->count() !== 1 || $users->first()->operation_key !== $r->key) { throw new \DomainException('Profile staging already consumed.'); }
        $id = $op->managementAttempt()?->ack['profile_id'] ?? null;
        if (!is_string($id) || ProfileContactOperations::ownsFingerprint($op, ProfileContactOperations::fingerprint($r->binding, $id)) !== true) {
            throw new \DomainException('Profile evidence changed.');
        }
        return $id;
    }
}
