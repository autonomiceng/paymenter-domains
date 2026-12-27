<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Feed;
use Paymenter\Extensions\Servers\Domains\Catalogue\{PricedFeed, Writer};

use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};

/** Production composition, built by CallerRouting. No I/O at construction. */
final class OfferPorts
{
    public function __construct(private readonly AccountBindings $bindings, private readonly Clock $clock,
        private readonly ?int $generation = null, private readonly ?\Closure $current = null) {}
    public function revision(AccountBinding $binding, bool $fenced = true): string
    { if ($fenced && $this->current) { ($this->current)($binding->serverId); } return $this->bindings->offerCredentialRevision($binding); }
    public function worker(Writer $writer): OfferWork
    {
        // The price list and facts share the account minute with holding refreshes and searches, even for manual Sync.
        return new OfferWork($writer, $this->clock, new AccountReadBudget($this->clock, 25, 25), $this->feed(...),
            $this->allowance(...), $this->revision(...), $this->generation, $this->current);
    }
    public function feed(AccountBinding $binding): PricedFeed
    {
        OperationClaims::outside();
        $revision = $this->revision($binding);
        $credentials = $this->bindings->offerCredentials($binding, $revision);
        $current = function () use ($binding, $revision): void {
            if (!hash_equals($revision, $this->revision($binding))) { throw new \DomainException('Offer credentials changed.'); }
        };
        return new CredentialFeed(Offers::feed($this->bindings, $binding, $revision, $credentials, $current, $this->clock),
            $current);
    }

    /** What price reads have left today, enforced by each call's own reservation. The minute lease reserves the whole group once. These are our runaway guards, not registrar limits. */
    public function allowance(AccountBinding $binding, RequestOrigin $origin): int
    {
        OperationClaims::outside();
        try {
            return Offers::allowance($binding, $this->revision(...));
        } catch (\Exception) { return 0; }
    }
}
