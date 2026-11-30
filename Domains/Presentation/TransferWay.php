<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;

/** Display only. Support requests never authorize a purchase or a registrar check. */
enum TransferWay
{
    case Online;
    case ByRequest;
    case Off;

    public const QUOTE_NOTE = 'Support can confirm whether we can transfer your domain and what it costs.';

    public static function of(array $ending): self
    {
        return match (true) {
            ($ending['transfer'] ?? null) !== null => self::Online,
            $ending['transfersOn'] ?? false => self::ByRequest,
            default => self::Off,
        };
    }

    public static function refusal(?string $ending = null): string
    {
        return $ending === null ? 'We don’t offer transfers for this ending.' : 'We don’t offer transfers for .'.$ending.' domains.';
    }
}
