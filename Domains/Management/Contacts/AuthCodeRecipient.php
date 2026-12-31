<?php
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Contacts;

use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementProgress, ManagementStopped, OwnerFormStale};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;

/** The registrar chooses the mailbox. Only a matching address already known to the customer can appear on their page. */
final readonly class AuthCodeRecipient
{
    public const DIFFERENT = 'auth_email_changed', UNREAD = 'auth_email_unread';
    public const CHECK = 'No code was sent. We couldn’t check the contact email. Try again later.';
    public const CHANGED = 'No code was sent. The email didn’t match. Check or update the contact email.';

    private function __construct(public string $whose, public ?string $address, private ?string $actual) {}

    public function canConfirm(): bool { return $this->address === null && $this->actual !== ''; }

    public function instruction(): string
    {
        return match ($this->actual) {
            '' => 'Add the '.$this->whose.' email first.',
            default => 'Confirm the '.$this->whose.' email.',
        };
    }

    public function staffRoute(): string
    {
        return filled($this->actual) ? $this->actual.' · Confirm with the customer first.' : $this->instruction();
    }

    public static function for(Domain $domain, ?array $saved = null, ?User $owner = null): self
    {
        $role = Profiles::of($domain->registrar_key)?->authCodeTo ?? 'registrant';
        $whose = $role === 'admin' ? 'admin contact’s' : 'domain owner’s';
        try {
            $saved ??= SavedContacts::contacts($domain);
            $email = trim($saved[$role]['email_address'] ?? '');
            [$actual] = self::observed($domain, $role);
            if (ManagementProgress::for($domain)['auth_code_email']['emailChanged'] ?? false) {
                // The last live check disproved the address we had. Ask again until a newer read or edit.
                return new self($whose, null, null);
            }
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            $email = $actual = null;
        }
        if ($actual === '') {
            return new self($whose, null, '');
        }
        // Until the first sync, a registration supplies the expected address. The worker always checks it before sending.
        if (filled($email) && ($actual === null || strcasecmp($email, $actual) === 0)) {
            return new self($whose, $email, $actual);
        }
        $owner ??= $domain->service?->user;
        if ($actual !== null && $owner && (int)$owner->id === (int)$domain->user_id && $owner->email_verified_at && strcasecmp(trim($owner->email), $actual) === 0) {
            return new self($whose, trim($owner->email), $actual);
        }
        return new self($whose, null, $actual);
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
        [, $at] = self::observed($domain, Profiles::of($domain->registrar_key)?->authCodeTo ?? 'registrant');
        return $at !== null && new \DateTimeImmutable($at) > $when;
    }

    public static function digest(string $address): string
    { return hash('sha256', strtolower(trim($address))); }

    /** Compare typed addresses only with the live contact. Even a wrong guess uses the normal request limit. */
    public function approve(#[\SensitiveParameter] array $input): string
    {
        if ($this->address !== null) {
            $digest = self::digest($this->address);
            if ($input && ($input['recipient_digest'] ?? null) !== $digest) { throw new OwnerFormStale; }
            return $digest;
        }
        $typed = $input['contact_email'] ?? null;
        if (!$this->canConfirm() || !is_string($typed) || blank($typed) || strlen($typed) > 254) {
            throw new OwnerFormStale;
        }
        return self::digest($typed);
    }

    public static function requireMatch(#[\SensitiveParameter] mixed $email, ?string $approved): void
    {
        if (!is_string($email)) { throw new ManagementStopped(self::UNREAD); }
        if (blank($email) || self::digest($email) !== $approved) { throw new ManagementStopped(self::DIFFERENT); }
    }
}
