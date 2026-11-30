<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;

use Paymenter\Extensions\Servers\Domains\Presentation\TransferWay;

/** One invocation's active public display. Checkout independently rechecks every selection. */
final class StorefrontCatalogueRead
{
    private ?array $offers = null;
    private array $transferOpen = [];
    public function __construct(private readonly SellerPolicies $sellers, private readonly NativeCatalogue $native,
        private readonly \Paymenter\Extensions\Servers\Domains\Contracts\Clock $clock, private readonly ?array $wanted = null,
        private readonly ?AcquisitionOffers $catalogue = null) {}

    public function transfersOn(string $ending): bool
    {
        try { $this->offer($ending, 'transfer', 1); return true; }
        catch (\DomainException) { return false; }
    }

    public function transfer(string $ending): array
    {
        try {
            $offer = $this->read($ending)[$ending]['transfer:1'] ?? null;
            if (isset($this->transferOpen[$ending])) { return [$offer ? TransferWay::Online : TransferWay::ByRequest, $offer]; }
        } catch (\Throwable) { /* Unavailable catalogue has no public transfer route. */ }
        return [TransferWay::Off, null];
    }

    public function offer(string $ending, string $action, int $term): array
    {
        return $this->read($ending)[$ending][$action.':'.$term] ?? throw new \DomainException('Offer unavailable.');
    }

    private function read(string $ending): array
    {
        return $this->offers ??= ($this->catalogue ?? \Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::resolve(AcquisitionOffers::class)
            ?? throw new \DomainException(FreshInstallation::MESSAGE))->display($this->wanted ?? [$ending], $this->transferOpen);
    }
}
