<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;

/** One invocation's active public display. Checkout independently rechecks every selection. */
final class StorefrontCatalogueRead
{
    private ?array $offers = null;
    private array $transferRequests = [];
    public function __construct(private readonly ?array $wanted, private readonly ?AcquisitionOffers $catalogue) {}

    public function mayRequestTransfer(string $ending): bool
    {
        try { $this->read($ending); } catch (\Throwable) { return false; }
        return ($this->transferRequests[$ending] ?? false) && !isset($this->offers[$ending]['transfer:1']);
    }

    public function offer(string $ending, string $action, int $term): array
    {
        return $this->read($ending)[$ending][$action.':'.$term] ?? throw new \DomainException('Offer unavailable.');
    }

    private function read(string $ending): array
    {
        $catalogue = $this->catalogue ?? \Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::resolve(AcquisitionOffers::class)
            ?? throw new \DomainException(FreshInstallation::MESSAGE);
        return $this->offers ??= $catalogue->display($this->wanted ?? [$ending], $this->transferRequests);
    }
}
