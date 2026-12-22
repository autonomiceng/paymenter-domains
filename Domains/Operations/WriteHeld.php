<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations;
use Paymenter\Extensions\Servers\Domains\Data\{Disposition, DriverResult, Money, SendState};
final class WriteHeld extends \DomainException
{
    public const MESSAGE = 'Registrar write is held.';
    /** Staff can cancel these unsent orders. Only a taken name proves a paid registration should close automatically. */
    public const FINAL_REFUSALS = ['name_unavailable', 'premium_name', 'order_not_supported'];
    /** Raised by preflight reads and order checks, before the seal, so nothing reached the registrar. */
    public const UNSENT_REFUSALS = [...self::FINAL_REFUSALS, 'registrar_price_missing', 'registrar_price_increased', 'registrar_read_failed', 'registrar_balance_insufficient'];
    public const REASONS = ['namesilo_account_guard', 'transfer_not_registered', 'write_disabled', 'processing', 'write_acceptance_required', 'write_rate_limited', 'contact_profile_proof_required', 'nameservers_required', 'registry_details_unsupported', 'usd_balance_required','enom_test_transfer_usd_balance_required', 'enom_test_setup_required', ...self::UNSENT_REFUSALS];
    /** @param ?array{step:string,cause:string,registrar_code?:string} $read Which registrar check failed, from readFailed only. */
    public function __construct(public readonly string $reason, public readonly ?Money $cost = null, public readonly ?array $read = null)
    {
        if (!in_array($reason, self::REASONS, true)
            || $read !== null && $reason !== 'registrar_read_failed') {
            throw new \InvalidArgumentException('Invalid write hold.');
        }
        parent::__construct(self::MESSAGE);
    }
    /** A failed or incomplete registrar read in fixed words: its step, its cause and only a numeric registrar code. */
    public static function readFailed(string $step, DriverResult $result, ?string $cause = null): self
    {
        $code = $result->registrarCode;
        $cause ??= match (true) {
            $result->disposition === Disposition::Accepted => 'incomplete',
            $result->sendState === SendState::DefinitelyUnsent => 'not_sent',
            $code !== null || $result->sendState === SendState::Sent => 'error_reply',
            default => 'no_reply',
        };
        return self::checkFailed($step, $cause, $code);
    }
    public static function checkFailed(string $step, string $cause, ?string $code = null): self
    {
        if ($code !== null && !preg_match('/^[0-9]{3,9}$/D', $code)) { $code = null; }
        if (!in_array($step, ['availability', 'price', 'balance', 'contact'], true) || !in_array($cause, ['incomplete', 'not_sent', 'error_reply', 'no_reply', 'not_usd'], true)) {
            throw new \InvalidArgumentException('Invalid read failure.');
        }
        return new self('registrar_read_failed', read: ['step' => $step, 'cause' => $cause] + ($code !== null ? ['registrar_code' => $code] : []));
    }
}
