<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Data\Adoption;

/** Safe staff projection; no provider ID, binding, request key/digest or private reply. */
final readonly class Review implements \JsonSerializable
{
    public const READY = 'ready';
    public const PERMISSION_DENIED = 'permission_denied';
    public const MAPPING_UNCONFIRMED = 'mapping_unconfirmed';
    public const NATIVE_EXPIRY_PRESENT = 'native_expiry_present';
    public const ACCOUNT_UNCONFIRMED = 'account_unconfirmed';
    public const COMPETING_HOLDING = 'competing_holding';
    public const UNRESOLVED_DEBT = 'unresolved_debt';
    public const IDENTITY_UNCONFIRMED = 'identity_unconfirmed';
    public const PREVIEW_FAILED = 'preview_failed';
    public const READ_FAILED = 'read_failed';
    public const AUTO_RENEW_ON = 'auto_renew_on';
    public const AUTO_RENEW_UNKNOWN = 'auto_renew_unknown';
    public const EXPIRY_UNCONFIRMED = 'expiry_unconfirmed';
    public const EXPIRY_DISAGREES = 'expiry_disagrees';
    public const EXPIRED = 'expired';
    public const STATE_UNCONFIRMED = 'state_unconfirmed';
    public const CHANGED = 'changed';
    public const PRICE_UNCONFIRMED = 'price_unconfirmed';
    public const LABELS = [
        self::READY => 'Checks passed. Import is off on this site.',
        self::PERMISSION_DENIED => "You don't have permission to preview imports.",
        self::MAPPING_UNCONFIRMED => "Couldn't confirm the customer, order or annual domain service.",
        self::NATIVE_EXPIRY_PRESENT => 'The service still has an expiry date. Ask the site administrator to set it up for Domains billing first.',
        self::ACCOUNT_UNCONFIRMED => "Couldn't confirm the account, its mode or this site.",
        self::COMPETING_HOLDING => 'Another service or domain uses this name, including cancelled services.',
        self::UNRESOLVED_DEBT => 'An open registrar request or an unpaid or unconfirmed invoice blocks import.',
        self::IDENTITY_UNCONFIRMED => "Couldn't confirm the exact name, account owner or registrar domain ID.",
        self::PREVIEW_FAILED => "Couldn't finish the check. Try again later. If it repeats, contact the site administrator.",
        self::READ_FAILED => "Couldn't read from the registrar. Try again later.",
        self::AUTO_RENEW_ON => 'Registrar auto-renew is on. Turn it off at the registrar, then check again.',
        self::AUTO_RENEW_UNKNOWN => "Couldn't confirm that registrar auto-renew is off.",
        self::EXPIRY_UNCONFIRMED => "Couldn't confirm the exact expiry at the registrar.",
        self::EXPIRY_DISAGREES => 'The registrar expiry differs from another read or the old record. Fix the dates first.',
        self::EXPIRED => 'This domain has expired. Import needs a future expiry.',
        self::STATE_UNCONFIRMED => "Couldn't confirm the domain is active with no hold or redemption.",
        self::CHANGED => 'The service, permissions, account or price changed during the check. Check again.',
        self::PRICE_UNCONFIRMED => "Couldn't confirm the annual price, charge, tax or invoice timing.",
    ];
    public static function priceNotice(?string $code): string
    { return match ($code) {
        null => 'Current published price.',
        'below_cost' => 'Annual price is below registrar cost. Check the margin. No price floor is applied.',
        'unknown_price', 'unknown_margin' => 'Registrar cost missing. Check the published annual price.',
        default => "Saved annual price needs a check. Couldn't confirm the current cost.",
    }; }
    /** Which renewal sentence applies: test, off, unproven, unconfirmed or on. */
    public static function renewalCase(array $details): string
    {
        return match (true) {
            ($details['test_only'] ?? false) => 'test',
            ($details['do_not_renew'] ?? false) => 'off',
            ($details['renewal_eligibility']['reason'] ?? null) === 'imported_renewal_unproven' => 'unproven',
            ($details['renewal_eligibility']['eligible'] ?? false) !== true => 'unconfirmed',
            default => 'on',
        };
    }
    public static function renewalNotice(array $details): string
    {
        return match (self::renewalCase($details)) {
            'test' => 'Test only. No invoice or charge is created.',
            'off' => 'Do not renew. The domain ends at its expiry date.',
            'unproven' => \Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility::STAFF,
            'unconfirmed' => 'Renewal not confirmed yet. Run Check to see if this domain can renew here.',
            default => 'Renewal stays on. Normal invoices apply. If the domain is already due, an invoice may go out right away.',
        };
    }
    public function __construct(public string $code, public array $details = [], public array $evidence = [])
    { if (!isset(self::LABELS[$code])) { throw new \InvalidArgumentException('Unknown adoption review.'); } }
    public function ticket(): ?string { return $this->evidence ? encrypt($this->evidence) : null; }
    public function jsonSerialize(): array
    { return ['code' => $this->code, 'message' => ($this->code === 'ready' && ($this->details['test_only'] ?? false) ? 'Test only. No real domain is imported.' : self::LABELS[$this->code]), 'details' => $this->details, 'observed_at' => isset($this->evidence['read_started_at']) ? strtotime($this->evidence['read_started_at']) : null, 'can_confirm' => false, 'live_anchor_eligible' => false]; }
}
