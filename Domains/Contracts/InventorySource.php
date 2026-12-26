<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Contracts;
use Paymenter\Extensions\Servers\Domains\Data\RequestContext;

/** Discovery only. A list entry never authorizes import. */
interface InventorySource extends AdoptionSource
{
    /** @return array{string,list<array{domain:string,expires:string}>} */
    public function inventoryPage(int $page, RequestContext $context): array;
}
