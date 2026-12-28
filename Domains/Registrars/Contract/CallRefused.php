<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

/** A definite pre-send refusal, without database, credential or provider exception details. */
final class CallRefused extends \DomainException implements ReadRefusal
{
    /** $dailyCap: the account's daily call cap, when that cap is what refused. $spend: its daily spend limit refused. */
    public function __construct(public readonly ?int $dailyCap = null, public readonly bool $spend = false, public readonly bool $aboveCeiling = false) { parent::__construct('Our live account safety check stopped this request before sending.'); }
    /** The fixed cause a read refused at the cap saves (ReadFailed::CAUSE); null for any other safety refusal. */
    public function cause(): ?string { return $this->dailyCap === null ? null : 'call_cap_reached:'.$this->dailyCap; }
    public function checkReason(): string { return $this->dailyCap === null ? 'read_limit' : 'send_limit'; }
}
