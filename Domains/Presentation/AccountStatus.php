<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
/** The status set for a registrar account. Tones are Filament colours. Mode (Live or Test) is plain text, never a pill. */
final class AccountStatus
{
    public const DEMO_PAUSED = 'Demo registrar off while Enom Test mode is on';
    /** key => [label, tone] */
    public const SET = [
        'active' => ['Active', 'success'], 'orders_paused' => ['Requests off', 'warning'], 'not_selling' => ['Not for sale', 'warning'], 'sales_off' => ['Not selling', 'gray'],
        'search_paused' => ['Domain search paused', 'warning'], 'calls_paused' => ['All calls paused', 'warning'],
        'not_connected' => ['Not connected', 'gray'], 'connection_failed' => ['Connection failed', 'danger'],
    ];
    /** AccountBindings::configurationStatus() => [status key, default reason line] */
    public const STATES = [
        'matched' => ['active', null], 'not_configured' => ['not_connected', null], 'server_disabled' => ['not_connected', 'Off in Paymenter'],
        'credentials_missing' => ['not_connected', null],
        'server_unavailable' => ['connection_failed', 'Registrar account not found'], 'site_invalid' => ['connection_failed', 'Site address must use HTTPS'],
        'site_mismatch' => ['connection_failed', 'Site address changed'],
        'configuration_unavailable' => ['connection_failed', 'Could not load account settings'],
    ];
    /** A connected account with processing off has Orders off; $reason names why (default: turned off by staff).
     * @return array{label:string,tone:string,reason:?string} */
    public static function for(?string $configuration, bool $processing = true, ?string $reason = null): array
    {
        [$key, $default] = self::STATES[$configuration] ?? ['connection_failed', 'Status missing'];
        if ($key === 'active' && !$processing) { [$key, $default] = ['orders_paused', 'Turned off by staff']; }
        [$label, $tone] = self::SET[$key];
        return ['label' => $label, 'tone' => $tone, 'reason' => $reason ?? $default];
    }
    /** One connection problem stops every registrar request. The account page says $reason and $step once, in its notice, and the list on a phone
     * says $short. $act when staff can fix it: without a $step, by editing the API credentials. $next when we check again by ourselves.
     * @return array{label:string,tone:string,reason:string,step:?string,short:string,act:bool,next:?int,paused:true} */
    public static function paused(string $reason, ?string $step, string $short, bool $act = true, ?int $next = null): array
    {
        [$label, $tone] = self::SET['connection_failed'];
        return ['label' => $label, 'tone' => $tone, 'reason' => $reason, 'step' => $step, 'short' => $short, 'act' => $act, 'next' => $next, 'paused' => true];
    }
    /** A connected account that sends requests with New sales off, as staff chose: nothing to fix.
     * @return array{label:string,tone:string,reason:null} */
    public static function salesOff(): array { return ['label' => self::SET['sales_off'][0], 'tone' => self::SET['sales_off'][1], 'reason' => null]; }
    /** A connected account with nothing else wrong whose search ('search_paused') or every call ('calls_paused') waits for the daily limit to reset.
     * @return array{label:string,tone:string,reason:string} */
    public static function waiting(string $key, string $reason): array { return ['label' => self::SET[$key][0], 'tone' => self::SET[$key][1], 'reason' => $reason]; }
    /** A connected account with Orders on that sells no TLD. $reason names the cause and its fix, so staff must act.
     * @return array{label:string,tone:string,reason:string,act:true} */
    public static function notSelling(string $reason): array
    {
        [$label, $tone] = self::SET['not_selling'];
        return ['label' => $label, 'tone' => $tone, 'reason' => $reason, 'act' => true];
    }
}
