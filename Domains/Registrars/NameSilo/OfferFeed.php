<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;

use Paymenter\Extensions\Servers\Domains\Catalogue\{
    CatalogueFreshness, Cost, Facts, FactsObserved, FeedObserved, PricedFeed, TermSupport,
};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Data\{Action, CostUnit, RequestContext};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CanonicalName, PriceSource};

/** Both environments use the account getPrices list. See docs/design/offer-feeds.md for pricing and exceptions. */
final class OfferFeed implements PricedFeed
{
    private const REGISTRY_FIELDS = [
        'us' => ['usnc', 'usap'], 'ca' => ['calf', 'caln', 'caag', 'cawd'], 'eu' => ['eucs'],
    ];

    public function __construct(private readonly Driver $reader, private readonly ?CatalogueFreshness $freshness = null) {}
    public function factsReads(): int { return 1; }
    public function priceReads(): int { return 1; }
    public function prices(RequestContext $context): iterable
    {
        $this->reader->binding()->requireMatch($context->binding);
        $at = $context->now(); $until = $at->modify('+'.($this->freshness ?? CatalogueFreshness::forAccount($context->binding->serverId))->maxAge().' seconds'); $commands = [];
        foreach ($this->reader->prices($context) as $tld => $row) {
            CanonicalName::parse('example.'.$tld, [$tld]);
            $costs = [];
            foreach ([Action::Register, Action::Renew, Action::Transfer] as $action) {
                foreach (TermSupport::publicYears($action->value) as $years) {
                    $amount = self::amount($row, $action, $years);
                    $costs[] = new Cost($action->value, $years, $amount !== null, $amount,
                        $years === 1 ? CostUnit::Annual : CostUnit::TermTotal,
                        ($years === 1 ? PriceSource::NameSiloAnnual : PriceSource::NameSiloTerm)->value, $at, $until);
                }
            }
            $commands[] = new FeedObserved($context->binding, $tld, $costs);
        }
        return $commands;
    }
    public function facts(string $tld, RequestContext $context): FactsObserved
    {
        $this->reader->binding()->requireMatch($context->binding);
        CanonicalName::parse('example.'.$tld, [$tld]);
        if (!isset($this->reader->prices($context)[$tld])) { throw new \DomainException('NameSilo ending unavailable.'); }
        $at = $context->now();
        $until = $at->modify('+'.($this->freshness ?? CatalogueFreshness::forAccount($context->binding->serverId))->maxAge().' seconds');
        return new FactsObserved($context->binding, $tld, self::metadata($tld, $at, $until));
    }

    public static function metadata(string $tld, \DateTimeImmutable $at, \DateTimeImmutable $until, bool $enabled = true): Facts
    {
        $enabled = $enabled && TermSupport::annualBilling($tld);
        $years = $enabled ? TermSupport::years() : [];
        return new Facts(['register' => $years, 'renew' => $years, 'transfer' => $enabled ? [1] : []],
            self::REGISTRY_FIELDS[$tld] ?? [], true, true, false, 'namesilo_get_prices', $at, $until);
    }

    /** Account prices include first-year promotions. Later years use the renewal rate. */
    public static function amount(?array $row, Action $action, int $years): ?string
    {
        if (!$row) { return null; }
        $first = $row[$action === Action::Register ? 'registration' : $action->value];
        return $years === 1 ? $first : PricingRule::decimal(PricingRule::units($first) + ($years - 1) * PricingRule::units($row['renew']), 4);
    }
}
