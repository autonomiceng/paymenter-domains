<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CatalogueFreshness, FeedObserved, OfferState, Pricing, Retail};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\CurrentCost;
use Paymenter\Extensions\Servers\Domains\Models\Tld;

/** Registrar cost observations and the retail quoted from them, inside the offer writer's locks. */
final class PriceWriter
{
    /** The site's rule and card fee, read once for the writes of one transaction. */
    private ?array $shared = null;

    /** Save newer costs from a feed; an equal observation must match the saved one exactly. */
    public function observe(FeedObserved $command, Tld $target, $prices, \DateTimeImmutable $now): bool
    {
        $changed = false; $repeated = [];
        foreach ($command->costs as $cost) {
            if ($cost->observedAt > $now) { throw new \DomainException('Future cost observation.'); }
            $p = $prices->first(static fn ($p) => $p->action === $cost->action && (int) $p->term === $cost->term && $p->currency === 'USD');
            // A saved cost that can't be read has no time or value to compare, so this observation replaces it.
            try { $old = $p?->cost_enabled === null ? null : CurrentCost::read($p); }
            catch (\Throwable) { $old = null; }
            if ($old && $old->observedAt > $cost->observedAt) { continue; }
            if ($old && $old->observedAt == $cost->observedAt) {
                $a = OfferState::encodeCost($old); $b = OfferState::encodeCost($cost);
                unset($a['source_unit'], $b['source_unit'], $a['observed_at'], $b['observed_at'], $a['fresh_until'], $b['fresh_until']);
                if ($a !== $b || $old->freshUntil != $cost->freshUntil) {
                    throw new \DomainException('Conflicting cost observation.');
                }
                continue;
            }
            $changed = true;
            if ($old && CurrentCost::repeats($old, $cost)) { $repeated[$p->id] = $cost; continue; }
            $values = CurrentCost::values($cost);
            if ($p) { DB::table('domains_prices')->where('id', $p->id)->update($values); }
            else {
                DB::table('domains_prices')->insert([...$values, 'server_id' => $target->server_id, 'registrar_key' => $target->registrar_key,
                    'account_fingerprint' => $target->account_fingerprint, 'tld' => $target->tld, 'action' => $cost->action,
                    'term' => $cost->term, 'currency' => 'USD']);
            }
        }
        CurrentCost::retime($repeated);
        return $changed;
    }

    /** Shared settings fail the account. Only an unreadable TLD override is isolated. */
    public function rule(Tld $tld): ?array
    {
        if ($this->shared === null) { $fee = CardFee::read(); $this->shared = [(new PricingRules)->defaultRule(false, $fee), $fee]; }
        [$default, $fee] = $this->shared;
        return Pricing::publicationRule($tld, $default, $fee);
    }

    /** Quote retail for these readable saved costs. Returns the registration and transfer prices for the native projection,
     * their one store, or null for an unreadable own rule, which keeps the offer closed. The annual renewal price is kept
     * as the offer's retained annual retail. */
    public function quote(Tld $tld, $prices, CatalogueFreshness $freshness, \DateTimeImmutable $now): ?array
    {
        $rule = $this->rule($tld);
        if ($rule === null) { return null; }
        $costs = $published = [];
        foreach ($prices->where('currency', 'USD') as $p) {
            $cost = $freshness->cost(CurrentCost::read($p)); $costs[$cost->key()] = $cost;
        }
        foreach ($costs as $key => $cost) {
            [$retail, $annual] = Retail::publication($cost, $rule, $costs, $now, OfferState::money($tld->catalogue_retained_annual_retail, 2));
            if ($key === 'renew:1') { $tld->catalogue_retained_annual_retail = $annual; }
            elseif ($retail !== null && $cost->action !== 'renew') { $published[$key] = $retail; }
        }
        return $published;
    }
}
