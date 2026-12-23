<?php
// Adapted from Enom 444f31c TransferOrders/CartOrdering; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Transfer\Input;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use App\Models\Server;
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
    public const ENDINGS_KEY = SettingsInventory::TRANSFER_ENDINGS;
    public const ENDING_REFUSED = 'Transfer ending is not accepted.';

    public static function rules(SaleSelection $s, bool $locked = false): array
    {
        $tld = Tld::where(['server_id' => $s->serverId, 'tld' => $s->tld])->when($locked, static fn ($q) => $q->lockForUpdate())->firstOrFail();
        $settings = Server::findOrFail($s->serverId)->settings()->whereIn('key',
            [self::ENDINGS_KEY, ...SettingsInventory::TRANSFER_LOCKS])->when($locked, static fn ($q) => $q->lockForUpdate())->get()->keyBy('key');
        $saved = $settings->get(self::ENDINGS_KEY)?->value;
        // Worker selections carry no cart receipt; both paths use the same current provider facts.
        $facts = \Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::facts($tld->catalogue_facts);
        if ($tld->registrar_key !== $s->registrar
            || $tld->account_fingerprint !== $s->fingerprint || !$facts
            || !$facts->fresh(app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now())) {
            throw new \DomainException('Current transfer facts unavailable.');
        }
        if ($s->action !== 'transfer' || $s->term !== 1
            || !Offers::transferEnding($s->registrar, $s->tld, $saved, $s->serverId)
            || !RegistryInputs::supported($s->registrar, $s->tld, $facts->registryFields)) { throw new \DomainException(self::ENDING_REFUSED); }
        $days = [];
        foreach (SettingsInventory::TRANSFER_LOCKS as $key) {
            $v = $settings->get($key)?->value ?? SettingsInventory::SERVER[$key]['default'];
            if (filter_var($v, FILTER_VALIDATE_INT) === false || (int) $v < 0 || (int) $v > 365) { throw new \DomainException(self::LOCK_POLICY_INVALID); }
            $days[] = (int) $v;
        }
        return $days;
    }
    public function check(string $name, SaleSelection $s, RegistrarDriver $driver, RequestContext $context): array
    {
        CanonicalName::parse($name, [$s->tld]); $days = self::rules($s);
        $context->binding->requireMatch($driver->binding());
        $r = $driver->availability(new Query($name, Action::Transfer, 1), $context);
        $driver->binding()->requireMatch($r->binding);
        $rdap = $this->rdap->precheck($name, $days[0], $days[1], $context->now(), $context);
        if ($context->now() >= $context->deadline) { throw new \DomainException(self::CHECK_EXPIRED); }
        if (!$rdap['allowed'] && $rdap['code'] === 'transfer_not_registered') { throw new WriteHeld('transfer_not_registered'); }
        if (!$rdap['allowed']) { throw new TransferRestriction($rdap['code'], isset($rdap['retry_at']) ? new \DateTimeImmutable($rdap['retry_at']) : null, $days, $rdap['registrar_locked'] ?? false); }
        // A public restriction can explain a refusal, but never replaces positive registrar eligibility.
        WriteMoney::requireRead($driver->binding(), availability: $r); WriteMoney::requireAvailable($r, transfer: true);
        return ['rules' => $days, 'rdap_unchecked' => $rdap['warning'] !== null, 'base_expiry' => $rdap['expires_at']];
    }
}
