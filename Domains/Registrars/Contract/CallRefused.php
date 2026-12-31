<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

/** A definite pre-send refusal, without database, credential or provider exception details. */
class CallRefused extends \DomainException implements ReadRefusal
{
    protected const MESSAGE = 'Our live account safety check stopped this request before sending.';
    public readonly ?DailyLimit $limit;

    public function __construct(public readonly ?int $dailyCap = null, ?DailyLimit $limit = null)
    {
        $this->limit = $dailyCap === null ? $limit : DailyLimit::Calls;
        parent::__construct(static::MESSAGE);
    }
    /** An exhausted daily allowance can reopen when its limit rises or it resets. */
    public function dailyLimit(): ?DailyLimit
    { return $this->limit === DailyLimit::AboveCeiling ? null : $this->limit; }
    /** The fixed cause a read refused at the cap saves (ReadFailed::CAUSE); null for any other safety refusal. */
    public function cause(): ?string { return $this->dailyCap === null ? null : 'call_cap_reached:'.$this->dailyCap; }
    public function checkReason(): string { return $this->dailyCap === null ? 'read_limit' : 'send_limit'; }
}
