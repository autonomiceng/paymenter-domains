<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
/** No provider request entered. Never retain a database exception or request arguments. */
final class EnomSendRefused extends \DomainException implements \Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadRefusal
{
    public const MESSAGE='Our send check stopped this Enom request before sending: send limit, setting, counter or UTC day change.';
    /** @param string $reason over_limit, over_spend, above_spend_limit, bad_setting, unreadable, send_guard, or send_check when no finer reason is known
     * @param ?int $dailyCap the Live daily call cap that refused; TEST limits do not reset at 00:00 UTC, so they name none */
    public function __construct(public readonly string $reason='send_check',public readonly ?int $dailyCap=null) { parent::__construct(self::MESSAGE); }
    public function checkReason(): string { return $this->reason==='send_guard'?'send_guard':'send_limit'; }
    public function cause(): ?string { return $this->dailyCap===null?null:'call_cap_reached:'.$this->dailyCap; }
}
