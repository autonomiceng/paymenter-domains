<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord, OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Profiles, RegistrarRegistry};

/** A single owner edit. Keep the full replacement and registrar identifiers inside the shop. */
final readonly class CheckedDnsChange
{
    private function __construct(private array $target, private array $revision, private array $input, private ?array $step) {}

    public function input(): array { return $this->input; }
    public function __debugInfo(): array { return []; }

    /** Unlike a page nonce, a caller's reference names one request across all domains. */
    public static function key(string $reference): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $reference)) { throw new ManagementStopped('invalid_reference'); }
        return 'manage:checked:'.$reference;
    }

    private static function target(Domain $d): array
    { return [ObservationRecords::identity($d), $d->service_id, $d->user_id]; }

    private static function revision(Domain $d, array $records): array
    {
        if (!isset($records['dns_digest']) || RegistrationDns::registrarDns($d) === null || (OwnerRecords::forwarding($d, $records)['blocked'] ?? false)) {
            throw new ManagementStopped('records_unavailable');
        }
        return [$d->confirmed_revision, $records['dns_digest'], $records['srv_digest'] ?? null];
    }

    public static function preview(Domain $d, ManagementProtocol $driver, #[\SensitiveParameter] ?array $before, #[\SensitiveParameter] ?array $after): array
    {
        $records = OwnerRecords::forDomain($d);
        $revision = self::revision($d, $records);
        $profile = Profiles::of($d->registrar_key);
        if ($after !== null) {
            $type = $after['type'] ?? null;
            if (!$profile || !in_array($type, $profile->dnsTypes, true) || ($type === 'SRV' && $profile->separateSrv)
                || array_diff_key($after, ['type'=>true] + DnsRecord::fields($type)) || array_filter($after, is_string(...)) !== $after) {
                throw new ManagementStopped('invalid_record');
            }
        }

        $rows = [];
        $index = null;
        if ($before !== null) { ksort($before); }
        foreach ($records['dns'] as $i => $record) {
            $row = DnsRecord::row($record);
            ksort($row);
            if ($row === $before) {
                if ($index !== null) { throw new ManagementStopped('ambiguous_record'); }
                $index = $i;
                if ($after === null) { continue; }
                $row = $after;
            }
            $rows[] = $row + ['_source'=>(string)$i];
        }
        if ($before === null && $after !== null) {
            $index = count($rows);
            $rows[] = $after;
        }
        if ($index === null) { throw new ManagementStopped('record_changed'); }

        $payload = OwnerRecords::replacement($d, 'dns', ['records'=>$rows, 'preimage_digest'=>$records['dns_digest']]);
        $input = $driver->validate('dns', $payload, $d->domain);
        $step = RegistrarRegistry::dnsDelta($d->registrar_key) ? RegistrarRegistry::dnsStep($d->domain, $input) : null;
        // Show the actual replacement. Parsing a quoted TXT value a second time could strip significant spaces.
        if ($after !== null) {
            $after = DnsRecord::row($step ? RegistrarRegistry::dnsFields($step['input']['delta']['after']) : $input['records'][$index]);
            ksort($after);
            if ($after === $before) { throw new ManagementStopped('invalid_record'); }
        }
        $view = ['domain'=>$d->domain, 'in_use'=>RegistrationDns::registrarDns($d), 'before'=>$before, 'after'=>$after,
            'ttl_seconds'=>$step['input']['delta']['after']['ttl'] ?? null];
        // The caller keeps this with the displayed change. No preview row, and no reinterpreting an edit against a newer list.
        $token = Crypt::encryptString(json_encode(['dns_change'=>$view, 'target'=>self::target($d),
            'revision'=>$revision, 'input'=>$input, 'step'=>$step], JSON_THROW_ON_ERROR));
        return $view + ['token'=>$token];
    }

    public static function open(#[\SensitiveParameter] array $approved): self
    {
        $token = $approved['token'] ?? null;
        unset($approved['token']);
        try { $data = is_string($token) ? json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR) : null; }
        catch (DecryptException|\JsonException) { throw new ManagementStopped('invalid_preview'); }
        if (($data['dns_change'] ?? null) !== $approved) { throw new ManagementStopped('invalid_preview'); }
        return new self($data['target'], $data['revision'], $data['input'], $data['step']);
    }

    public function requireOwner(Domain $d, int $actor): void
    {
        if ((int)$d->user_id !== $actor || self::target($d) !== $this->target) { throw new ManagementStopped('target_changed'); }
    }

    public function requireCurrent(Domain $d, #[\SensitiveParameter] array $clean): void
    {
        if ($clean !== $this->input || self::revision($d, OwnerRecords::forDomain($d)) !== $this->revision) {
            throw new ManagementStopped('records_changed');
        }
    }

    public function requirePlan(?array $plan, ?array $prerequisite): void
    {
        if ($prerequisite !== null || ($plan['steps'] ?? null) !== ($this->step === null ? null : [$this->step])) {
            throw new ManagementStopped('other_steps_required');
        }
    }

    public static function requireScope(Operation $op, Domain $d, int $actor): void
    {
        $management = $op->policy['management'] ?? null;
        if ($op->domain_id !== $d->id || $op->service_id !== $d->service_id || $op->server_id !== $d->server_id
            || $op->registrar_key !== $d->registrar_key || $op->account_fingerprint !== $d->account_fingerprint
            || $op->authority_generation !== $d->authority_generation || (int)$op->authorized_by !== $actor
            || $op->action !== 'dns' || ($management['actor_id'] ?? null) !== $actor || ($management['reason'] ?? null) !== 'owner_request'
            || isset($management['correction']) || ManagementSequence::parentKey($management) !== null
            || ManagementSequence::prerequisite($management) !== null || count($management['sequence']['steps'] ?? []) > 1) {
            throw new ManagementStopped('reference_conflict');
        }
    }

    /** Both locked decisions can find a concurrent submission, even after it finished. */
    public function existing(array $locked, int $actor, string $key): ?Operation
    {
        $op = $locked['operations']->firstWhere('operation_key', $key);
        if ($op) { $this->requireSame($op, $locked['domain'], $actor); }
        else { $this->requireOwner($locked['domain'], $actor); }
        return $op;
    }

    /** A replay compares the original input even after the write has changed the current list. */
    public function requireSame(Operation $op, Domain $d, int $actor): void
    {
        $this->requireOwner($d, $actor);
        self::requireScope($op, $d, $actor);
        $management = $op->policy['management'] ?? null;
        if (ManagementSequence::replayInput($management) !== $this->input || ($management['input'] ?? null) !== ($this->step['input'] ?? $this->input)) {
            throw new ManagementStopped('reference_conflict');
        }
    }
}
