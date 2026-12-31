<?php
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Contacts;

use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementProgress, ManagementStopped, OwnerFormStale, OwnerFormValidation};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;

/** The registrar chooses the mailbox. Only a matching address already known to the customer can appear on their page. */
final readonly class AuthCodeRecipient
{
    public const DIFFERENT = 'auth_email_changed', UNREAD = 'auth_email_unread', UNCHECKED = 'auth_email_unchecked';
    public const RETRY = 'No code was sent. Try again.';
    public const CHECK = 'No code was sent. We couldn’t check the contact email. Try again later.';
    public const CHANGED = 'No code was sent. Check the current contact email.';

    private function __construct(public string $whose, public ?string $address, private ?string $actual,
        private ?string $differentSaved = null, private bool $showsSavedAddress = false) {}

    public function canConfirm(): bool { return $this->address === null && $this->actual !== ''; }

    public function savedDiffers(): bool { return $this->differentSaved !== null; }

    public function staffAddress(): ?string { return $this->address ?? $this->actual; }

    public static function contact(Domain $domain): string
    { return Profiles::of($domain->registrar_key)?->authCodeTo === 'admin' ? 'admin contact' : 'domain owner'; }

    public static function changed(Domain $domain): string
    { return 'No code was sent. The '.self::contact($domain).'’s email has changed.'; }

    public static function wrong(Domain $domain): string
    { return 'No code was sent. That isn’t the '.self::contact($domain).'’s email.'; }

    public static function for(Domain $domain, ?array $saved = null, ?User $owner = null): self
    {
        $role = Profiles::of($domain->registrar_key)?->authCodeTo ?? 'registrant';
        $whose = self::contact($domain).'’s';
        try {
            $saved ??= SavedContacts::contacts($domain);
            $email = trim($saved[$role]['email_address'] ?? '');
            [$actual] = self::observed($domain, $role);
            if (ManagementProgress::for($domain)['auth_code_email']['emailChanged'] ?? false) {
                // The last live check disproved the address we had. Ask again until a newer read or edit.
                return new self($whose, null, null, $email ?: null);
            }
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            $email = $actual = null;
        }
        if ($actual === '') {
            return new self($whose, null, '');
        }
        // Until the first sync, a registration supplies the expected address. The worker always checks it before sending.
        if (filled($email) && ($actual === null || strcasecmp($email, $actual) === 0)) {
            return new self($whose, $email, $actual, showsSavedAddress: true);
        }
        $different = $actual !== null && filled($email) ? $email : null;
        $owner ??= $domain->service?->user;
        if ($actual !== null && $owner && (int)$owner->id === (int)$domain->user_id && $owner->email_verified_at && strcasecmp(trim($owner->email), $actual) === 0) {
            return new self($whose, trim($owner->email), $actual, $different);
        }
        return new self($whose, null, $actual, $different);
    }

    /** A confirmed change of this role supersedes an older sync, even before the next scheduled read. */
    private static function observed(Domain $domain, string $role): array
    {
        $inventory = ObservationRecords::current($domain);
        $read = $inventory['settings']['contacts'] ?? [];
        $at = $read['at'] ?? $inventory['at'] ?? null;
        $email = $read['facts']['contacts'][$role]['email_address'] ?? null;
        foreach (ObservationProjection::confirmedReads($domain, $inventory)[0] as $item) {
            if ($item['op']->action === 'contacts' && ($item['read']['sequence'] ?? 0) > ($inventory['sequence'] ?? 0)
                && isset($item['read']['facts']['contacts'][$role])) {
                $at = $item['read']['at'];
                $email = $item['read']['facts']['contacts'][$role]['email_address'] ?? null;
            }
        }
        return [is_string($email) ? trim($email) : null, $at];
    }

    public static function checkedSince(Domain $domain, \DateTimeInterface $when): bool
    {
        [$email, $at] = self::observed($domain, Profiles::of($domain->registrar_key)?->authCodeTo ?? 'registrant');
        return $email !== null && $at !== null && new \DateTimeImmutable($at) > $when;
    }

    public static function digest(string $address): string
    { return hash('sha256', strtolower(trim($address))); }

    /** Staff confirm the displayed address. A customer may instead enter an address for the live check. */
    public function approve(Domain $domain, #[\SensitiveParameter] array $input, bool $staff): array
    {
        $shown = $staff ? $this->staffAddress() : $this->address;
        $approved = $input['recipient_digest'] ?? null;
        if (filled($shown)) {
            $digest = self::digest($shown);
            if (($input || $this->address === null) && $approved !== $digest) {
                $this->refuseApproval($domain, $staff, $approved);
            }
            return ['recipient_digest' => $digest];
        }
        $typed = $input['contact_email'] ?? null;
        // The customer's own saved email is the only address we can rule out before the live check.
        if ($staff || !$this->canConfirm() || !is_string($typed) || blank($typed) || strlen($typed) > 254
            || $this->savedDiffers() && strcasecmp(trim($typed), $this->differentSaved) === 0) {
            $this->refuseApproval($domain, $staff, $approved);
        }
        return ['recipient_digest' => self::digest($typed), 'entered' => true];
    }

    private function refuseApproval(Domain $domain, bool $staff, #[\SensitiveParameter] mixed $approved): never
    {
        if ($staff) { throw new OwnerFormStale; }

        $changed = $this->showsSavedAddress && is_string($approved) && preg_match('/^[a-f0-9]{64}$/D', $approved)
            && $approved !== self::digest($this->address);
        throw new OwnerFormValidation(['owner_action'], refusals: [
            'owner_action' => $changed ? self::changed($domain).' Try again.' : self::RETRY,
        ]);
    }

    public static function requireMatch(#[\SensitiveParameter] mixed $email, ?string $approved): void
    {
        if (!is_string($email)) { throw new ManagementStopped(self::UNREAD); }
        if (blank($email) || self::digest($email) !== $approved) { throw new ManagementStopped(self::DIFFERENT); }
    }
}
