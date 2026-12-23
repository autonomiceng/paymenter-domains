<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, RequestContext};
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
/** Fresh creation/readback only. No account-inventory adoption, shared update or provider-ID input. */
final class RegistrationProfiles
{
    public function __construct(private readonly AccountBinding $binding, private readonly ProfileContactOperations $operations)
    {
        if (!$operations->bindsTo($binding)) { throw new \DomainException('Profile operation binding unavailable.'); }
    }
    public function prepare(Operation $op, RequestContext $ctx): void
    {
        $this->operations->prepare($op, $ctx);
    }
    /** Shared exact-ID, non-default and normalized-field proof; never adopts account inventory. */
    public static function requireReadback(#[\SensitiveParameter] array $read,#[\SensitiveParameter] array $parameters,string $id): void
    {
        $rows = $read['contact'] ?? null;
        if (is_array($rows) && !array_is_list($rows)) { $rows = [$rows]; }
        $row = is_array($rows) && count($rows) === 1 ? $rows[0] : [];
        if ((string) ($row['contact_id'] ?? '') !== $id || !in_array($row['default_profile'] ?? null, [0, '0'], true)) {
            throw new WriteHeld('contact_profile_proof_required');
        }
        $fields = ['fn' => 'first_name', 'ln' => 'last_name', 'cp' => 'company', 'ad' => 'address', 'ad2' => 'address2',
            'cy' => 'city', 'st' => 'state', 'zp' => 'zip', 'ct' => 'country', 'em' => 'email', 'ph' => 'phone'];
        foreach (['usnc','usap'] as $key) { if (isset($parameters[$key])) { $fields[$key] = $key; } }
        foreach ($fields as $wire => $field) {
            if ($field === 'phone'
                ? !\Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\ContactReadback::phoneMatches($row[$field] ?? null, $parameters[$wire], $parameters['ct'])
                : ($row[$field] ?? null) !== $parameters[$wire]) { throw new WriteHeld('contact_profile_proof_required'); }
        }
    }
    public function hasProof(Operation $op): bool
    {
        try { $this->operations->profile($op); return true; } catch (\PDOException $error) { throw $error; } catch (\Exception) { return false; }
    }
    public function wireRoles(string $operationKey, string $digest): array
    {
        $op = Operation::where('operation_key', $operationKey)->sole();
        if (OperationClaims::payloadDigest($op) !== $digest) { throw new \DomainException('Profile payload changed.'); }
        return array_fill_keys(['registrant', 'administrative', 'technical', 'billing'], $this->operations->profile($op));
    }
    public static function parameters(#[\SensitiveParameter] array $c): array
    {
        return array_combine(['fn','ln','cp','ad','ad2','cy','st','zp','ct','em','ph'], array_values($c));
    }
    public function __debugInfo(): array { return []; }
    public function __serialize(): never { throw new \LogicException('Profile ports cannot be persisted.'); }
}
