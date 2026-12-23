<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
/** The status set for a registrar account. Tones are Filament colours. Mode (Live or Test) is plain text, never a pill. */
final class AccountStatus
{
    public const DEMO_PAUSED = 'Demo registrar off while Enom Test mode is on';
    /** A NameSilo test account while test enrollment is off on this site. */
    public const TEST_MODE_OFF = 'Test mode turned off on this site';
    /** key => [label, tone] */
    public const SET = [
        'active' => ['Active', 'success'], 'orders_paused' => ['Orders off', 'warning'], 'not_selling' => ['Not for sale', 'warning'],
        'not_connected' => ['Not connected', 'gray'], 'connection_failed' => ['Connection failed', 'danger'],
    ];
    /** AccountBindings::configurationStatus() => [status key, default reason line] */
    public const STATES = [
        'matched' => ['active', null], 'not_configured' => ['not_connected', null], 'server_disabled' => ['not_connected', 'Off in Paymenter'],
        'server_unavailable' => ['connection_failed', 'Registrar account not found'], 'site_invalid' => ['connection_failed', 'Site address must use HTTPS'],
        'site_unbound' => ['connection_failed', 'Site address not approved for live mode'], 'site_mismatch' => ['connection_failed', 'Site address changed'],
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
     * says $short. $act when staff can fix it: without a $step, by editing the API credentials.
     * @return array{label:string,tone:string,reason:string,step:?string,short:string,act:bool,paused:true} */
    public static function paused(string $reason, ?string $step, string $short, bool $act = true): array
    {
        [$label, $tone] = self::SET['connection_failed'];
        return ['label' => $label, 'tone' => $tone, 'reason' => $reason, 'step' => $step, 'short' => $short, 'act' => $act, 'paused' => true];
    }
    /** A connected account with Orders on that sells no TLD. $reason names the cause and its fix, so staff must act.
     * @return array{label:string,tone:string,reason:string,act:true} */
    public static function notSelling(string $reason): array
    {
        [$label, $tone] = self::SET['not_selling'];
        return ['label' => $label, 'tone' => $tone, 'reason' => $reason, 'act' => true];
    }
}
