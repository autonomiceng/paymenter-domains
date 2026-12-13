<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;

use Paymenter\Extensions\Servers\Domains\Catalogue\{Cost, Facts, FactsObserved, FeedObserved, PricedFeed};
use Paymenter\Extensions\Servers\Domains\Data\{CatalogueFreshness, CostUnit, RequestContext};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CanonicalName, PriceSource};
use Paymenter\Extensions\Servers\Domains\Services\PricingRule;

/** The same account price list and registry rules apply in TEST and Live. See docs/design/offer-feeds.md. */
final class OfferFeed implements PricedFeed
{
    private const REGISTRY_FIELDS = [
        'us' => ['usnc', 'usap'], 'ca' => ['calf', 'caln', 'caag', 'cawd'], 'eu' => ['eucs'],
    ];
    private const MINIMUM_YEARS = ['ai' => 2];

    public function __construct(private readonly Driver $reader, private readonly ?CatalogueFreshness $freshness = null) {}
    public function factsReads(): int { return 1; }
    public function priceReads(): int { return 1; }
    public function prices(RequestContext $context): iterable
    {
        $this->reader->binding()->requireMatch($context->binding);
        $at = $context->now(); $until = $at->modify('+'.($this->freshness ?? CatalogueFreshness::forAccount($context->binding->serverId))->maxAge().' seconds'); $commands = [];
        foreach ($this->reader->prices($context) as $tld => $row) {
            CanonicalName::parse('example.'.$tld, [$tld]);
            $costs = []; $amounts = $this->amounts($row);
            // Quarantine retracts every annual cost; unknown amounts never become zero.
            foreach ($amounts ?? ['register' => null, 'renew' => null, 'transfer' => null] as $action => $amount) {
                $costs[] = new Cost($action, 1, $amount !== null, $amount, CostUnit::Annual, PriceSource::NameSiloAnnual->value, $at, $until);
            }
            $commands[] = new FeedObserved($context->binding, $tld, $costs);
        }
        return $commands;
    }
    public function facts(string $tld, RequestContext $context): FactsObserved
    {
        $this->reader->binding()->requireMatch($context->binding);
        CanonicalName::parse('example.'.$tld, [$tld]);
        if ($this->amounts($this->reader->prices($context)[$tld] ?? null) === null) { throw new \DomainException('NameSilo ending unavailable.'); }
        $at = $context->now();
        $until = $at->modify('+'.($this->freshness ?? CatalogueFreshness::forAccount($context->binding->serverId))->maxAge().' seconds');
        return new FactsObserved($context->binding, $tld, self::metadata($tld, $at, $until));
    }

    public static function metadata(string $tld, \DateTimeImmutable $at, \DateTimeImmutable $until, bool $enabled = true): Facts
    {
        $annual = $enabled && (self::MINIMUM_YEARS[$tld] ?? 1) === 1 ? [1] : [];
        return new Facts(['register' => $annual, 'renew' => $annual, 'transfer' => $annual],
            self::REGISTRY_FIELDS[$tld] ?? [], true, true, false, 'namesilo_get_prices', $at, $until);
    }

    /** All three prices are required; one unusable field quarantines the whole ending. */
    private function amounts(?array $row): ?array
    {
        $amounts = [];
        foreach (['register' => 'registration', 'renew' => 'renew', 'transfer' => 'transfer'] as $action => $field) {
            $amount = PricingRule::wholesale($row[$field] ?? null);
            if ($amount === null || PricingRule::units($amount) < 1) { return null; }
            $amounts[$action] = $amount;
        }
        return $amounts;
    }
}
