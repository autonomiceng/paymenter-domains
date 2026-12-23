<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;

use Paymenter\Extensions\Servers\Domains\Catalogue\{
    CatalogueFreshness, Cost, Facts, FactsObserved, FeedObserved, PricedFeed,
};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Data\{CostUnit, RequestContext};

/** Five account reads. Bucket membership is evidence, never interpolation from an annual price. */
final class OfferFeed implements PricedFeed
{
    private array $observations = [];
    public function __construct(private readonly Driver $reader,
        private readonly ?CatalogueFreshness $freshness = null,
        private readonly array $terms = Pricing::BRACKET_TERMS)
    {
        foreach ($terms as $bucket => $years) {
            if (!isset(Pricing::BRACKET_TERMS[$bucket]) || !is_array($years)) { throw new \InvalidArgumentException('Invalid bucket evidence.'); }
            foreach ($years as $term) {
                if (!is_int($term) || !in_array($term, Pricing::BRACKET_TERMS[$bucket], true)) {
                    throw new \InvalidArgumentException('Invalid bucket evidence.');
                }
            }
            if (count($years) !== count(array_unique($years))) { throw new \InvalidArgumentException('Duplicate bucket term.'); }
        }
    }
    public function factsReads(): int { return 2; }
    public function priceReads(): int { return count(Pricing::BRACKET_TERMS) + 1; }
    private function read(ReadResult $read, RequestContext $context): array
    {
        $this->reader->binding()->requireMatch($context->binding);
        $context->binding->requireMatch($read->binding);
        if ($read->status !== 'success') { throw new \DomainException('Offer feed read failed.'); }
        return $read->facts();
    }
    /** Enom only renews these TLDs on transfer near expiry (article 201000065373). */
    private static function transferAddsYear(string $tld): bool
    {
        foreach (['pro', 'uk', 'es'] as $family) {
            if ($tld === $family || str_ends_with($tld, '.'.$family)) { return false; }
        }
        return !in_array($tld, ['ac', 'sh', 'ch', 'li', 'nl', 'sg', 'co.nz', 'net.nz', 'org.nz',
            'com.au', 'net.au', 'org.au', 'com.pe'], true);
    }
    public function prices(RequestContext $context): iterable
    {
        $this->reader->binding()->requireMatch($context->binding);
        if ($context->budget->remaining() < $this->priceReads()) { throw new \DomainException('Offer feed capacity unavailable.'); }
        $at = $context->now(); $until = $at->modify('+'.($this->freshness ?? CatalogueFreshness::forAccount($context->binding->serverId))->maxAge().' seconds'); $rows = $unread = [];
        // Buffer the whole run: a failed later bucket/list must expose no earlier commands.
        foreach (array_keys(Pricing::BRACKET_TERMS) as $bucket) {
            $read = $this->read($this->reader->bulkPricing(false, $bucket, $context), $context);
            foreach ($read['rows'] as $tld => $row) {
                try { Catalogue::tld((string) $tld); } catch (\InvalidArgumentException) { continue; }
                $rows[$tld] ??= [];
                $terms = $this->terms[$bucket] ?? [];
                $actions = ['register' => ['resellerpricereg', 'registerenabled', $terms],
                    'renew' => ['resellerpricerenew', 'renewenabled', $terms]];
                if ($bucket === 1) { $actions += ['transfer' => ['resellerpricetran', 'transferenabled', [1]], 'restore' => ['resellerpricergp', 'rgpenabled', [1]]]; }
                foreach ($actions as $action => [$field, $flag, $terms]) {
                    $enabled = $row[$flag] ?? null;
                    if ($action === 'transfer' && !self::transferAddsYear($tld)) { $enabled = false; }
                    $amount = PricingRule::wholesale($row[$field] ?? null);
                    // Neither an unreadable flag nor an enabled price without a usable amount says that the term is off.
                    if ($enabled === null || $enabled && ($amount === null || PricingRule::units($amount) < 1)) { $unread[$tld] = true; continue; }
                    foreach ($terms as $term) {
                        try {
                            $rows[$tld][] = new Cost($action, $term, $enabled, $enabled ? $amount : null,
                                CostUnit::Annual, 'enom_bulk_bucket_'.$bucket, $at, $until);
                        } catch (\InvalidArgumentException) { $unread[$tld] = true; } // The amount is too large for this term.
                    }
                }
            }
        }
        $list = $this->read($this->reader->catalogue($context), $context);
        foreach ($list['tlds'] as $tld) { $rows[$tld] ??= []; }
        $commands = [];
        foreach ($rows as $tld => $costs) { $commands[] = new FeedObserved($context->binding, $tld, isset($unread[$tld]) ? [] : $costs, isset($unread[$tld])); }
        $this->observations = [];
        foreach ($commands as $command) { $this->observations[$command->tld()] = $command; }
        return $commands;
    }
    public function facts(string $tld, RequestContext $context): FactsObserved
    {
        $this->reader->binding()->requireMatch($context->binding); Catalogue::tld($tld);
        if ($context->budget->remaining() < 2) { throw new \DomainException('Offer facts capacity unavailable.'); }
        $at = $context->now();
        $details = $this->read($this->reader->tldCapabilities($tld, $context), $context);
        $schema = $this->read($this->reader->registrySchema($tld, $context), $context);
        $auto = $details['auto_renew_only'];
        $facts = new Facts(
            ['register' => $details['capabilities']->get('register')->terms, 'renew' => [], 'transfer' => []],
            $schema['supported'] === true && $details['registry_attributes'] !== null ? $schema['fields'] : null,
            $auto === null ? null : !$auto, $details['requires_nameservers'], $auto,
            'enom_tld_facts', $at, $at->modify('+2592000 seconds'));
        if (isset($this->observations[$tld])) { $facts = $this->observations[$tld]->facts($facts); }
        return new FactsObserved($context->binding, $tld, $facts);
    }
}
