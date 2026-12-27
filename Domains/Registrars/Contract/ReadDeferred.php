<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\CallReservations;
/** Local admission/stale-result refusal; never a provider failure or write authority. */
class ReadDeferred extends \DomainException implements \Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadRefusal
{
    /** Only a local pacing interval is safe to wait out; capacity/quota refusals have no retry hint. */
    public function __construct(string $message = '', public readonly ?int $retryAfterMicros = null) { parent::__construct($message); }
    /** The caller's share of the day is used up, so the same request can't pass until the day's count starts again. */
    public function today(): bool { return $this->getMessage() === CallReservations::SHARE_USED; }
    public function checkReason(): string { return 'read_limit'; }
    public function cause(): ?string { return null; }
}
