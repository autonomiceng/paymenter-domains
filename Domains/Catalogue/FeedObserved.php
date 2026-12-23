<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;

use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CanonicalName, PriceSource};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;

/** Partial observations: empty is a no-op; the writer retains omissions and rejects older observations.
 * An unread ending keeps its saved prices in a complete read, which withdraws whatever else it omits.
 * Only a price list that also supplies the registry facts can refresh their timestamps. */
final readonly class FeedObserved implements Command
{
    public array $costs;
    public function __construct(private AccountBinding $account, private string $ending, array $costs, public bool $unread = false)
    {
        CanonicalName::parse('example.'.$ending, [$ending]);
        $indexed = [];
        foreach ($costs as $cost) {
            if (!$cost instanceof Cost || isset($indexed[$cost->key()])) {
                throw new \InvalidArgumentException('Invalid or duplicate feed observation.');
            }
            $indexed[$cost->key()] = $cost;
        }
        $this->costs = $indexed;
    }
    public function priceFacts(): ?Facts
    {
        return \Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers::priceFacts(
            $this->account, $this->ending, $this->costs['register:1'] ?? null);
    }
    /** Enabled price brackets prove renewal and transfer terms. Enom registration keeps its registry limits. */
    public function facts(Facts $metadata): Facts
    {
        if ($metadata->source === 'namesilo_get_prices') { return $metadata; }
        $terms = $metadata->terms;
        foreach (['renew', 'transfer'] as $action) {
            $enabled = array_fill_keys($terms[$action] ?? [], true);
            foreach (TermSupport::publicYears($action) as $year) {
                $cost = $this->costs[$action.':'.$year] ?? null;
                if (!$cost || !PriceSource::tryFrom($cost->source)?->usesFeedAge()) { continue; }
                $enabled[$year] = TermSupport::annualBilling($this->ending) && $cost->enabled && PricingRule::units($cost->total) > 0;
            }
            if ($enabled) { ksort($enabled); $terms[$action] = array_keys(array_filter($enabled)); }
        }
        return new Facts($terms, $metadata->registryFields, $metadata->renewalSafe, $metadata->requiresNameservers,
            $metadata->autoRenewOnly, $metadata->source, $metadata->observedAt, $metadata->freshUntil);
    }
    public function binding(): AccountBinding { return $this->account; }
    public function tld(): string { return $this->ending; }
    public function __debugInfo(): array { return ['tld' => $this->ending]; }
    public function __serialize(): never { throw new \LogicException('Feed observations are server-only.'); }
}
