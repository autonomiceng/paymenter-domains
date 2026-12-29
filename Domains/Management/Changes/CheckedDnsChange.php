<?php
// MIT. See LICENSE.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Contracts\ChangeReason;
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord, OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Profiles, RegistrarRegistry};

/** One record edit or nameserver replacement. Keep the full replacement and registrar identifiers inside the shop. */
final readonly class CheckedDnsChange
{
    private const VERSION = 1;

    private function __construct(public array $checks, private ?int $revision, private array $input, private ?array $step,
        public ?array $record) {}

    public function action(): string { return isset($this->checks['switch']) ? 'nameservers' : 'dns'; }
    public function input(): array { return $this->input; }
    public function __debugInfo(): array { return []; }

    private static function checks(Domain $d, array $records, int $actor): array
    {
        if (!isset($records['dns_digest']) || RegistrationDns::registrarDns($d) === null || (OwnerRecords::forwarding($d, $records)['blocked'] ?? false)) {
            throw new ManagementStopped('records_unavailable');
        }
        $nameservers = OwnedDomains::storedNameservers($d);
        sort($nameservers);
        return ['target'=>ChangeAccess::target($d, $actor), 'nameservers'=>$nameservers,
            'dns_digest'=>$records['dns_digest'], 'srv_digest'=>$records['srv_digest'] ?? null];
    }

    public static function preview(Domain $d, int $actor, ManagementProtocol $driver, #[\SensitiveParameter] array $edit): array
    {
        $before = $edit['before'] ?? null;
        $after = $edit['after'] ?? null;
        if (array_diff_key($edit, ['before'=>true,'after'=>true]) || ($before === null && $after === null)
            || ($before !== null && !is_array($before)) || ($after !== null && !is_array($after))) {
            ChangeReason::InvalidRecord->stop();
        }
        $records = OwnerRecords::forDomain($d);
        $checks = self::checks($d, $records, $actor);
        $profile = Profiles::of($d->registrar_key);
        if ($after !== null) {
            $type = $after['type'] ?? null;
            if (!$profile || !is_string($type) || !in_array($type, $profile->dnsTypes, true) || ($type === 'SRV' && $profile->separateSrv)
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
            'ttl_seconds'=>$step['input']['delta']['after']['ttl'] ?? $step['input']['delta']['before']['ttl'] ?? null];
        return self::offer($d, $view, $checks, $input, $step);
    }

    public static function nameservers(User $actor, Domain $d, ManagementProtocol $driver, #[\SensitiveParameter] array $edit): array
    {
        $input = CheckedNameservers::input($d, $driver, $edit);
        app(DomainManagement::class)->checkNameservers($actor, $d, $driver);
        [$view, $checks] = CheckedNameservers::review($d, (int)$actor->id, $input['nameservers']);
        return self::offer($d, $view, $checks, $input, null);
    }

    private static function offer(Domain $d, array $view, array $checks, array $input, ?array $step): array
    {
        // Only the opaque token crosses the storage boundary. No display fields are parsed on submission.
        $record = isset($checks['switch']) ? null : [
            'action'=>$view['before'] === null ? 'add' : ($view['after'] === null ? 'delete' : 'change'),
            'in_use'=>$view['in_use'],
        ];
        $token = Crypt::encryptString(json_encode(['checked_dns_version'=>self::VERSION, 'checks'=>$checks, 'record'=>$record,
            'revision'=>$d->confirmed_revision, 'input'=>$input, 'step'=>$step], JSON_THROW_ON_ERROR));
        return ['change'=>$view, 'token'=>$token];
    }

    public static function open(#[\SensitiveParameter] string $token, string $action = 'dns'): self
    {
        try { $data = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR); }
        catch (DecryptException|\JsonException) { throw new ManagementStopped('invalid_preview'); }
        if (($data['checked_dns_version'] ?? null) !== self::VERSION) { throw new ManagementStopped('invalid_preview'); }
        $checked = new self($data['checks'], $data['revision'], $data['input'], $data['step'], $data['record'] ?? null);
        if ($checked->action() !== $action) { ChangeReason::InvalidPreview->stop(); }
        return $checked;
    }

    public function requireActor(Domain $d, int $actor): void
    {
        if (ChangeAccess::target($d, $actor) !== $this->checks['target']) { throw new ManagementStopped('target_changed'); }
    }

    public function requireCurrent(Domain $d, #[\SensitiveParameter] array $clean, int $actor): void
    {
        if ($clean !== $this->input || $d->confirmed_revision !== $this->revision
            || self::current($d, $this->checks, $actor) !== $this->checks) {
            throw new ManagementStopped('records_changed');
        }
    }

    /** Check the current locked holding again after preparation and at the seal. */
    public static function requireHolding(Domain $d, array $checks, int $actor): void
    {
        if (ChangeAccess::target($d, $actor) !== $checks['target']) { throw new ManagementStopped('target_changed'); }
        $nameservers = OwnedDomains::storedNameservers($d) ?? [];
        sort($nameservers);
        if ($nameservers !== $checks['nameservers']) { throw new ManagementStopped('delegation_changed'); }
        if (self::current($d, $checks, $actor) !== $checks) { throw new ManagementStopped('records_changed'); }
    }

    private static function current(Domain $d, array $checks, int $actor): array
    {
        return isset($checks['switch']) ? CheckedNameservers::review($d, $actor, $checks['switch']['after'])[1]
            : self::checks($d, OwnerRecords::forDomain($d), $actor);
    }

    public function requirePlan(?array $plan, ?array $prerequisite): void
    {
        if ($prerequisite !== null || ($plan['steps'] ?? null) !== ($this->step === null ? null : [$this->step])) {
            throw new ManagementStopped('other_steps_required');
        }
    }

    public static function requireScope(Operation $op, Domain $d, int $owner, string $action = 'dns'): void
    {
        $management = $op->policy['management'] ?? null;
        $actor = (int)$op->authorized_by;
        $target = $management['checked_dns']['target'] ?? [];
        $original = $target[0] ?? [];
        if ($op->domain_id !== $d->id || ($original['domain_id'] ?? null) !== $op->domain_id || ($target[2] ?? null) !== $owner
            || ($target[1] ?? null) !== $op->service_id || ($original['server_id'] ?? null) !== $op->server_id
            || ($original['registrar'] ?? null) !== $op->registrar_key || ($original['fingerprint'] ?? null) !== $op->account_fingerprint
            || ($original['generation'] ?? null) !== $op->authority_generation || $op->funding_basis !== 'non_billable_management'
            || ($owner === (int)$d->user_id && $target !== ChangeAccess::target($d, $actor))
            || ($target[3] ?? $owner) !== $actor || $op->action !== $action
            || isset($management['checked_dns']['switch']) !== ($action === 'nameservers') || ($management['actor_id'] ?? null) !== $actor
            || ($management['reason'] ?? null) !== ($actor === $owner ? 'owner_request' : 'staff_correction')
            || isset($management['correction']) || ManagementSequence::parentKey($management) !== null
            || ManagementSequence::prerequisite($management) !== null || count($management['sequence']['steps'] ?? []) > 1) {
            throw new ManagementStopped('reference_conflict');
        }
    }

    /** Both locked decisions can find a concurrent submission, even after it finished. */
    public function existing(array $locked, int $actor, string $key): ?Operation
    {
        $this->requireActor($locked['domain'], $actor);
        if ($actor !== (int)$locked['user']->id) { ChangeAccess::permission($locked['staff']); }
        if (Audit::used(ChangeReference::eventKey($key), lock: true)) { ChangeReason::ReferenceConflict->stop(); }
        $op = $locked['operations']->firstWhere('operation_key', $key);
        if ($op) { $this->requireSame($op, $locked['domain'], $actor); }
        return $op;
    }

    /** A replay compares the original input even after the write has changed the current list. */
    public function requireSame(Operation $op, Domain $d, int $actor): void
    {
        $this->requireActor($d, $actor);
        self::requireScope($op, $d, (int)$d->user_id, $this->action());
        $management = $op->policy['management'] ?? null;
        if ($management['checked_dns'] !== $this->checks || ManagementSequence::replayInput($management) !== $this->input
            || ($management['input'] ?? null) !== ($this->step['input'] ?? $this->input)) {
            throw new ManagementStopped('reference_conflict');
        }
    }
}
