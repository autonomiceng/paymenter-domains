<?php
// Adapted from Enom 444f31c TransferOrders/CartOrdering; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Transfer\Input;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{BusinessSetting, SettingsInventory};
use Paymenter\Extensions\Servers\Domains\Data\{Action, Query, RequestContext};
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{RegistryInputs, SaleSelection};
use Paymenter\Extensions\Servers\Domains\Storefront\Search\Rdap;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Contracts\RegistrarDriver;
use Paymenter\Extensions\Servers\Domains\Models\Tld;
/** External one-year code transfers only. No dispatch or new registry-schema acceptance. */
final readonly class TransferPrecheck
{
    public const LOCK_POLICY_INVALID = 'Invalid transfer lock policy.';
    public const CHECK_EXPIRED = 'Transfer check expired.';
    public function __construct(private Rdap $rdap) {}
    public const ENDING_REFUSED = 'Transfer ending is not accepted.';

    public static function rules(SaleSelection $s, bool $locked = false): array
    {
        $tld = Tld::where(['server_id' => $s->serverId, 'tld' => $s->tld])->when($locked, static fn ($q) => $q->lockForUpdate())->firstOrFail();
        // Worker selections carry no cart receipt; both paths use the same current provider facts.
        $facts = \Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::facts($tld->catalogue_facts);
        if ($tld->registrar_key !== $s->registrar
            || $tld->account_fingerprint !== $s->fingerprint || !$facts
            || !$facts->fresh(app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now())) {
            throw new \DomainException('Current transfer facts unavailable.');
        }
        if ($s->action !== 'transfer' || $s->term !== 1
            || !Offers::transferEnding($s->registrar, $s->tld, $s->serverId)
            || !RegistryInputs::supported($s->registrar, $s->tld, $facts->registryFields)) { throw new \DomainException(self::ENDING_REFUSED); }
        $locks = BusinessSetting::value(SettingsInventory::TRANSFER_LOCKS);
        $days = [$locks['creation'] ?? null, $locks['previous'] ?? null];
        foreach ($days as $day) { if (!is_int($day) || $day < 0 || $day > 365) { throw new \DomainException(self::LOCK_POLICY_INVALID); } }
        return $days;
    }
    /** The nameservers the registry lists now, or null when it gives no whole list. A domain it does not have is refused, as check() does. */
    public function nameservers(string $name, \DateTimeImmutable $now): ?array
    {
        $rdap = $this->rdap->precheck($name, today: $now);
        return $rdap['code'] === 'transfer_not_registered' ? throw new WriteHeld($rdap['code']) : $rdap['nameservers'] ?? null;
    }
    public function check(string $name, SaleSelection $s, RegistrarDriver $driver, RequestContext $context): array
    {
        CanonicalName::parse($name, [$s->tld]); $days = self::rules($s);
        $context->binding->requireMatch($driver->binding());
        // The public registry goes first: a name it refuses costs no registrar call.
        $rdap = $this->rdap->precheck($name, $days[0], $days[1], $context->now(), $context);
        self::requireTime($context);
        if (!$rdap['allowed'] && $rdap['code'] === 'transfer_not_registered') { throw new WriteHeld('transfer_not_registered'); }
        if (!$rdap['allowed']) { throw new TransferRestriction($rdap['code'], isset($rdap['retry_at']) ? new \DateTimeImmutable($rdap['retry_at']) : null, $days, $rdap['registrar_locked'] ?? false); }
        // Its yes, or no answer, never replaces the registrar's own yes.
        $r = $driver->availability(new Query($name, Action::Transfer, 1), $context);
        $driver->binding()->requireMatch($r->binding);
        self::requireTime($context);
        WriteMoney::requireRead($driver->binding(), availability: $r); WriteMoney::requireAvailable($r, transfer: true);
        return ['rules' => $days, 'rdap_unchecked' => $rdap['warning'] !== null, 'base_expiry' => $rdap['expires_at'], 'nameservers' => $rdap['nameservers'] ?? null];
    }
    private static function requireTime(RequestContext $context): void
    { if ($context->now() >= $context->deadline) { throw new \DomainException(self::CHECK_EXPIRED); } }
}
