<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Data\Action;
use Paymenter\Extensions\Servers\Domains\Operations\AdmittedOperation;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\RefusalKind;

/** The kind of refusal, bound to the exact admitted send. Never reconstructed from a later read. */
final readonly class RegistrationRefusal
{
    public array $record;
    public function __construct(AdmittedOperation $op, RefusalKind $kind)
    {
        if ($op->query->action !== Action::Register) { throw new \InvalidArgumentException('Invalid registration refusal.'); }
        $this->record = ['operation_key'=>$op->operationKey,'claim_key'=>$op->claimKey,'generation'=>$op->authorityGeneration,
            'server_id'=>$op->binding->serverId,'account_fingerprint'=>$op->binding->fingerprint,
            'name'=>$op->query->name,'years'=>$op->query->years,'kind'=>$kind->value];
    }
}
