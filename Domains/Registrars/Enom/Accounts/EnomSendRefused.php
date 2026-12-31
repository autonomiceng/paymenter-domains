<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, DailyLimit};
/** No provider request entered. Never retain a database exception or request arguments. */
final class EnomSendRefused extends CallRefused
{
    public const MESSAGE='Our send check stopped this Enom request before sending: send limit, setting, counter or UTC day change.';
    /** @param string $reason over_limit, over_spend, bad_setting, unreadable, send_guard, or send_check when no finer reason is known
     * @param ?int $dailyCap the Live daily call cap that refused; TEST limits do not reset at 00:00 UTC, so they name none */
    public function __construct(public readonly string $reason='send_check',?int $dailyCap=null, ?DailyLimit $limit=null)
    { parent::__construct($dailyCap, $limit); }
    public function redacted(): self { return new self($this->reason, $this->dailyCap, $this->limit); }
    public function checkReason(): string { return $this->reason==='send_guard'?'send_guard':'send_limit'; }
}
