<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;
use Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks;

use App\Models\Service;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerRouting, Capabilities};
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Tld};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;

final class HolderPricing
{
    public function __construct(private readonly ?Capabilities $offers = null) {}

    public function renewal(Domain $domain, string $currency, \DateTimeImmutable $now, bool $lock = false, ?Tld $locked = null): RenewalPrice
    {
        if ($offers = $this->offers ?? Capabilities::routed()) {
            if ($currency !== 'USD') { throw new \DomainException('USD holder retail required.'); }
            $b = AccountBindings::binding(Account::where('server_id', $domain->server_id)->sole());
            if ($domain->account_fingerprint !== $b->fingerprint || $domain->registrar_key !== $b->registrarKey) { throw new \DomainException('Holder binding changed.'); }
            return $offers->holder($b, $domain->tld, $lock ? ($locked ?? throw new \LogicException('Locked holding TLD required.')) : null);
        }
        throw new \DomainException(FreshInstallation::MESSAGE);
    }

    /** The memo for a page of shown() calls: its endings' offers, one read per account. shown() reads by itself what is missing here. */
    public static function memo(iterable $domains): array
    {
        $memo = [];
        foreach (collect($domains)->where('price_mode', 'standard')->groupBy('server_id') as $server => $own) {
            try {
                $b = AccountBindings::binding(Account::where('server_id', $server)->sole());
                $names = $own->where('account_fingerprint', $b->fingerprint)->where('registrar_key', $b->registrarKey)->pluck('tld')->unique()->values()->all();
                foreach ((app(self::class)->offers ?? Capabilities::routed())->holders($b, $names) as $offer) { $memo['offers'][$server.'|'.$b->fingerprint.'|'.$offer->decision->tld] = $offer; }
            } catch (\Throwable) { /* One bad ending fails its account's read, so each is read by itself. */ }
        }
        return $memo;
    }

    /** The renewal price the domain pages show, tax included: the holder quote that Renew now and the next renewal invoice
     * use, not the price saved when the domain was last billed. That saved price is the fallback when no quote can be read. */
    public static function shown(Domain $domain, Service $service, \DateTimeImmutable $now, array &$memo = []): string
    {
        if ($domain->price_mode === 'standard' && $service->currency_code === 'USD') {
            $ending = $domain->server_id.'|'.$domain->account_fingerprint.'|'.$domain->tld; $key = $ending.'|'.$service->user_id;
            if (!array_key_exists($key, $memo)) {
                $memo[$key] = null;
                try {
                    if (($user = $service->user) !== null) {
                        $retail = (isset($memo['offers'][$ending]) ? $memo['offers'][$ending]->renewal() : app(self::class)->renewal($domain, 'USD', $now))->retail;
                        if (!array_key_exists($service->user_id, $memo['tax'] ?? [])) {
                            $memo['tax'][$service->user_id] = null;
                            $memo['tax'][$service->user_id] = HoldingNativeLocks::tax($user);
                        }
                        if ($memo['tax'][$service->user_id] !== null) {
                            $memo[$key] = NativeDomainGuard::gross($retail, $memo['tax'][$service->user_id]);
                        }
                    }
                } catch (\Throwable) { /* Show each service's saved price instead. */ }
            }
            if ($memo[$key] !== null) { return $memo[$key]; }
        }
        return RetailLine::decimal($service->price);
    }
}
