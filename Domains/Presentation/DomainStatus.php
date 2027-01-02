<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
/** The one status set for a domain on client and staff pages, /services, the Dashboard and invoice lines.
 * Tones are Filament colours (success, info, warning, danger, gray). The reason line sits under the pill;
 * callers pass the real cause when the state alone cannot name it (held, uncertain, needs_review, suspended). */
final class DomainStatus
{
    /** key => [label, tone] */
    public const SET = [
        'active' => ['Active', 'success'], 'pending_registration' => ['Pending registration', 'info'], 'pending_transfer' => ['Pending transfer', 'info'],
        'awaiting_payment' => ['Unpaid', 'info'], 'payment_processing' => ['Payment processing', 'info'], 'action_required' => ['Action required', 'warning'], 'suspended' => ['Suspended', 'warning'], 'under_review' => ['Under review', 'warning'], 'expires_today' => ['Expires today', 'warning'], 'expired' => ['Expired', 'danger'],
        'redemption' => ['Redemption', 'danger'], 'failed' => ['Failed', 'danger'], 'cancelled' => ['Cancelled', 'gray'],
        'transferred_away' => ['Transferred away', 'gray'], 'deleted' => ['Deleted', 'gray'],
    ];
    /** What Redemption means for the domain, as the help beside the word for both readers. */
    public const REDEMPTION_HELP = 'The renewal period has ended. This domain will be deleted unless it’s restored.';
    /** A stopped registration keeps the Pending registration word for everyone, so the tab and its rows agree (approved mock).
     * Staff read their step in the reason line; customers have none. Staff must act, so it is amber. state => tone */
    public const STOPPED = ['registration_held' => 'warning', 'registration_unconfirmed' => 'warning'];
    /** Internal state => [status key, default reason line]. Domain status column values, request states seen on a domain,
     * derived states: active_no_expiry (active without a confirmed expiry), expires_today and setup_required (held until the customer finishes setup). */
    public const STATES = [
        'active' => ['active', null], 'registration_pending' => ['pending_registration', null], 'transfer_pending' => ['pending_transfer', null],
        'registration_held' => ['pending_registration', null], 'registration_unconfirmed' => ['pending_registration', null],
        'awaiting_payment' => ['awaiting_payment', 'Invoice not paid'], 'awaiting_code' => ['action_required', 'Auth code needed'],
        'setup_required' => ['action_required', 'Finish setup'],
        'verify_email' => ['action_required', 'Verify contact email'], 'suspended' => ['suspended', null],
        'contacts_incomplete' => ['action_required', 'Contact details missing'],
        'departure_suspected' => ['under_review', 'Not in our registrar account'],
        'needs_review' => ['under_review', null], 'adoption_pending' => ['under_review', 'Import not confirmed'],
        'held' => ['under_review', null], 'uncertain' => ['under_review', null], 'active_no_expiry' => ['under_review', 'Expiry missing'],
        'expires_today' => ['expires_today', null], 'expired' => ['expired', null],
        'redemption' => ['redemption', null],
        'registration_rejected' => ['failed', 'Registration did not finish'], 'transfer_rejected' => ['failed', 'Transfer did not finish'],
        'cancelled' => ['cancelled', null],
        // A confirmed departure: the saved departure record gives the reason (DomainStates::managed).
        'departed' => ['transferred_away', null], 'departed_deleted' => ['deleted', null],
    ];
    /** States whose reason is the owner's contact step from the registrar's saved check or contacts. Each domain page says that step in full under its head,
     * and the staff list leads its Note with it (DomainDecisions::note). */
    public const CONTACT = ['verify_email', 'suspended', 'contacts_incomplete'];
    /** A registrar suspension's saved cause (the read's verification.suspension) => the step its reason line names. Another cause has none. */
    public const SUSPENDED = ['email' => self::STATES['verify_email'][1], 'contacts' => 'Update contact details'];
    /** Ended domains: the customer list keeps them under Ended, outside the default list. */
    public const INACTIVE = ['cancelled', 'transferred_away', 'deleted'];
    /** The next step is the customer's own, so these lead the customer's list. */
    public const CUSTOMER = ['awaiting_payment', 'action_required', 'suspended', 'expires_today', 'expired', 'redemption'];
    public static function expiry(?int $days): array
    {
        $warning = BillingCalendar::expiryWarning($days);
        return ['tone' => $days !== null && $days < 0 ? 'err' : ($warning ? 'warn' : null),
            'note' => $warning && $days > 0 ? 'In '.$days.($days === 1 ? ' day' : ' days') : null];
    }
    /** @return array{label:string,tone:string,reason:?string} */
    public static function for(?string $state, ?string $reason = null): array
    {
        [$label, $tone] = self::SET[self::key($state)];
        return ['label' => $label, 'tone' => self::STOPPED[$state] ?? $tone, 'reason' => $reason ?? self::STATES[$state][1] ?? null];
    }
    /** The SET key a state belongs to; unknown states count as under_review. */
    public static function key(?string $state): string { return (self::STATES[$state] ?? ['under_review'])[0]; }
}
