<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting;
use Paymenter\Extensions\Servers\Domains\Data\SaleSelection;

final class SellerPolicies
{
    protected function catalogue(): ?AcquisitionOffers
    { return $this->offers ?? CallerRouting::resolve(AcquisitionOffers::class); }

    public function __construct(private readonly PriceCatalogue $prices, private readonly AccountBindings $bindings, private readonly ?AcquisitionOffers $offers = null) {}

    /** Unlocked display lookup only. Every line is rechecked in admit. */
    public function selection(string $tld, string $action, int $term, \DateTimeImmutable $now): SaleSelection
    {
        if ($offers=$this->catalogue()) { return $offers->selection($tld,$action,$term); }
        throw new \DomainException(FreshInstallation::MESSAGE);
    }

    /** Join native checkout AFTER user/coupon/product locks. No nested transaction or per-line commit.
     * Caller binds ALL invoice/service/reservation/operation writes before its outer commit.
     * @param non-empty-list<SaleSelection> $lines @return list<\Paymenter\Extensions\Servers\Domains\Data\PriceSnapshot> input order
     */
    public function admit(array $lines, \DateTimeImmutable $now): array
    {
        if ($offers=$this->catalogue()) { return array_column($offers->admit($lines),'snapshot'); }
        throw new \DomainException(FreshInstallation::MESSAGE);
    }

}
