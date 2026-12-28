<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;

/** Display only. Support requests never authorize a purchase or a registrar check. */
final class TransferWay
{
    public const QUOTE_NOTE = 'Support can confirm whether we can transfer your domain and what it costs.';

    public const UNCHECKED = 'Couldn’t check whether this domain can be transferred. Try again shortly.';

    /** What a transfer check found, in the words of every page that shows it. */
    public static function label(array $result): string
    {
        return match ($result['status']) {
            'transferable' => 'Can transfer',
            'transfer_quote' => 'By request',
            'transfer_wait' => 'Wait to transfer',
            'transfer_refused' => ($result['locked'] ?? false) ? 'Locked' : 'Can’t transfer',
            default => 'Couldn’t check',
        };
    }

    public static function refusal(?string $ending = null): string
    {
        return $ending === null ? 'We don’t offer transfers for this ending.' : 'We don’t offer transfers for .'.$ending.' domains.';
    }
}
