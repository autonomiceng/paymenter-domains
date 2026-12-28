<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CurrentCost, PricingRule};

use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, CostUnit};

/** Persistence codec. Facts have one independent age; normalized costs never carry fact proofs. */
final class OfferState
{
    /** Read fixed decimals as strings before PDO can turn SQLite amounts into floats. */
    public static function query(string $table): \Illuminate\Database\Query\Builder
    {
        $money = [
            'domains_prices' => ['wholesale'],
            'domains_tlds' => ['catalogue_retained_annual_retail'],
        ];
        $query = \Illuminate\Support\Facades\DB::table($table)->select('*');
        $grammar = \Illuminate\Support\Facades\DB::connection()->getQueryGrammar();
        foreach ($money[$table] ?? [] as $column) {
            $name = $grammar->wrap($column);
            $query->selectRaw('CAST('.$name.' AS CHAR) AS '.$name);
        }
        return $query;
    }

    /** The saved costs offers sell from. A restore cost is not one of them: it only sets the price list's restore fee. */
    public static function prices(): \Illuminate\Database\Query\Builder
    { return self::query('domains_prices')->whereIn('action', \Paymenter\Extensions\Servers\Domains\Models\Tld::ACTIONS); }

    public static function json(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR); }
    /** A stored value that is not a JSON object is unreadable, like malformed JSON. */
    public static function decode(mixed $value): array
    {
        if (is_array($value)) { return $value; }
        $decoded = $value === null ? [] : json_decode($value, true, 32, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? $decoded : throw new \JsonException('Stored value is not a JSON object.');
    }
    /** Account defaults as a defaults save sees them. The save replaces them whole, so defaults that can't be decoded
     * read as empty, and a bad revision keeps only the readable defaults beside it, above all the cost limit.
     * The revision then moves past every saved publication of the account, so none reads as current. */
    public static function replaceableDefaults(mixed $value, int $server): array
    {
        try { $defaults = self::decode($value); if (is_int($defaults['_revision'] ?? 0)) { return $defaults; } }
        catch (\JsonException|\TypeError) { $defaults = []; }
        $readable = array_filter([
            'defaultSell' => is_bool($defaults['defaultSell'] ?? null),
            'defaultLongest' => is_int($defaults['defaultLongest'] ?? null) && TermSupport::valid($defaults['defaultLongest']),
            'defaultTransfers' => is_bool($defaults['defaultTransfers'] ?? null),
            'maxAnnualCost' => array_key_exists('maxAnnualCost', $defaults)
                && ($defaults['maxAnnualCost'] === null || PricingRule::wholesale($defaults['maxAnnualCost']) !== null),
        ]);
        $revision = 0;
        foreach (\Illuminate\Support\Facades\DB::table('domains_tlds')->where('server_id', $server)->whereNotNull('catalogue_published_revision')->pluck('catalogue_published_revision') as $marker) {
            try { $saved = self::decode($marker); } catch (\JsonException|\TypeError) { continue; }
            if (is_int($saved['defaults'] ?? null)) { $revision = max($revision, $saved['defaults']); }
        }
        return [...array_intersect_key($defaults, $readable), '_revision' => $revision];
    }
    /** Account defaults keep the selling defaults of their last few revisions, so an offer published under one of them
     * can still be read as published while a later defaults change republishes the account. */
    public const DEFAULTS_KEPT = 20;
    private const DEFAULT_KEYS = ['defaultSell', 'defaultLongest', 'defaultTransfers', 'maxAnnualCost'];
    /** The saved defaults a defaults save writes: the new intent, the next revision, and the old defaults kept by revision.
     * Old defaults that can't be read aren't kept, so offers published under them republish before they sell again. */
    public static function nextDefaults(Intent $intent, mixed $saved, int $revision): array
    {
        $kept = [];
        try {
            $old = self::decode($saved);
            if (is_int($old['_revision'] ?? 0) && ($old['_revision'] ?? 0) === $revision) {
                $kept = is_array($old['_history'] ?? null) ? $old['_history'] : [];
                $kept[$revision] = array_intersect_key(get_object_vars(self::intent((object) ['catalogue_intent' => null], $old)), array_flip(self::DEFAULT_KEYS));
            }
        } catch (\Throwable) { $kept = []; }
        ksort($kept, SORT_NUMERIC);
        return [...get_object_vars($intent), '_revision' => $revision + 1, '_history' => array_slice($kept, -self::DEFAULTS_KEPT, null, true)];
    }
    /** The selling defaults saved at a past revision, or null when they weren't kept or can't be read. */
    private static function keptDefaults(array $defaults, int $revision): ?array
    {
        $old = is_array($defaults['_history'] ?? null) ? ($defaults['_history'][$revision] ?? null) : null;
        if (!is_array($old)) { return null; }
        $old = array_intersect_key($old, array_flip(self::DEFAULT_KEYS));
        return count($old) === count(self::DEFAULT_KEYS) ? $old : null;
    }
    public static function money(mixed $value, int $scale): ?string
    {
        if (!is_string($value) && !is_int($value)) { return null; }
        $value = str_contains((string) $value, '.') ? rtrim(rtrim((string) $value, '0'), '.') : (string) $value;
        try { return PricingRule::decimal(PricingRule::units($value, $scale), $scale); }
        catch (\InvalidArgumentException) { return null; }
    }
    public static function equivalent(array $a, array $b): bool
    { return self::canonical($a) === self::canonical($b); }
    private static function canonical(mixed $v): mixed
    {
        if (!is_array($v)) { return $v; }
        foreach ($v as &$item) { $item = self::canonical($item); } unset($item);
        if (!array_is_list($v)) { ksort($v); }
        return $v;
    }
    public static function cost(array $v): Cost
    {
        return new Cost($v['action'], $v['term'], $v['enabled'], $v['total'], CostUnit::from($v['source_unit'] ?? 'term_total'),
            $v['source'], new \DateTimeImmutable($v['observed_at']), new \DateTimeImmutable($v['fresh_until']), $v['currency'], normalized: true);
    }
    /** A saved cost, or null when there is none or it can't be read. Writers skip a damaged one, so its offer stays
     * closed while the other saved costs publish. A price sync replaces it. */
    public static function savedCost(?object $observation): ?Cost
    {
        if ($observation === null) { return null; }
        try { return CurrentCost::read($observation); } catch (\Throwable) { return null; }
    }
    /** One buffered feed row: its own JSON string, so a feed turn decodes only the rows it applies. Buffers saved
     * before rows were strings hold decoded rows, which read the same. */
    public static function encodeCost(Cost $c): array
    {
        return ['action' => $c->action, 'term' => $c->term, 'enabled' => $c->enabled, 'total' => $c->total,
            'currency' => $c->currency, 'source_unit' => $c->sourceUnit->value, 'source' => $c->source,
            'observed_at' => $c->observedAt->format(DATE_ATOM), 'fresh_until' => $c->freshUntil->format(DATE_ATOM)];
    }
    public static function facts(?string $json): ?Facts
    {
        if ($json === null) { return null; }
        $v = self::decode($json);
        if ($v['source'] === 'namesilo_test_protocol') { return null; }
        return new Facts($v['terms'], $v['registryFields'], $v['renewalSafe'], $v['requiresNameservers'],
            $v['autoRenewOnly'], $v['source'], new \DateTimeImmutable($v['observedAt']), new \DateTimeImmutable($v['freshUntil']));
    }

    /** A saved observation only has an age and terms to reuse when it can be read. */
    public static function savedFacts(?string $json): ?Facts
    {
        try { return self::facts($json); } catch (\Throwable) { return null; }
    }

    public static function encodeFacts(Facts $f): string
    {
        $v = get_object_vars($f);
        return self::json([...$v, 'observedAt' => $f->observedAt->format(DATE_ATOM), 'freshUntil' => $f->freshUntil->format(DATE_ATOM)]);
    }
    /** True only for a complete marker published under the current retail rule. Anything else still needs the
     * retail upgrade, which repairs kept native prices before the marker is replaced. */
    public static function currentPublication(?string $marker): bool
    {
        return self::published($marker)?->retailRule === Retail::VERSION;
    }
    /** The saved publication, or null when there is none or it can't be read. Null reads as publication pending,
     * so a bad marker never counts as current. */
    public static function published(mixed $marker): ?Revision
    {
        try { $saved = self::decode($marker); } catch (\JsonException|\TypeError) { return null; }
        $keys = array_keys($saved); sort($keys);
        if ($keys !== ['defaults', 'offer', 'retailRule', 'selection']) { return null; }
        foreach ($saved as $value) { if (!is_int($value) || $value < 0) { return null; } }
        return new Revision($saved['offer'], $saved['defaults'], $saved['selection'], $saved['retailRule']);
    }
    /** The account sells this TLD to new customers: staff chose to sell it and its sales policy sends registrations or
     * transfers here. Costs, terms and publication are left out. */
    public static function sold(object $tld, array $defaults, ?object $policy): bool
    { return self::soldActions($tld, $defaults, $policy) !== []; }
    /** @return list<string> register, transfer or both */
    public static function soldActions(object $tld, array $defaults, ?object $policy): array
    {
        $intent = self::decode($tld->catalogue_intent); $stops = $intent['stops'] ?? [];
        if (($intent['salesPaused'] ?? false) || !($intent['sell'] ?? $defaults['defaultSell'] ?? true) || in_array('renew', $stops, true)) { return []; }
        if (!$policy || (int) $policy->server_id !== (int) $tld->server_id || $policy->account_fingerprint !== $tld->account_fingerprint
            || $policy->registrar_key !== $tld->registrar_key) { return []; }
        return array_keys(array_filter(['register' => $policy->register_enabled && !in_array('register', $stops, true),
            'transfer' => $policy->transfer_enabled && Intent::transfersOn($intent, $defaults)]));
    }
    /** Selling defaults do not change prices on their own. Republish only when this seller's offer changes. */
    public static function isPublished(object $tld, array $defaults, ?object $policy): bool
    {
        $saved = self::published($tld->catalogue_published_revision);
        if (!$saved) { return false; }
        $current = self::revision($tld, $defaults, $policy);
        if ($saved->matches($current)) { return true; }
        if ($saved->offer !== $current->offer || $saved->selection !== $current->selection
            || $saved->retailRule !== $current->retailRule || $saved->defaults >= $current->defaults) { return false; }
        $old = self::keptDefaults($defaults, $saved->defaults);
        if ($old === null) { return false; }
        try { return self::sale($tld, $old, $policy) === self::sale($tld, $defaults, $policy); }
        catch (\JsonException|\TypeError|\InvalidArgumentException) { return false; }
    }

    /** Compare the actions, term and cost limit that apply after the ending's own choices. */
    private static function sale(object $tld, array $defaults, ?object $policy): array
    {
        $actions = self::soldActions($tld, $defaults, $policy);
        if (!$actions) { return []; }
        $intent = self::intent($tld, $defaults);
        // The cost ceiling also tests registration terms when only transfers are on sale.
        $terms = in_array('register', $actions, true) || $intent->maxAnnualCost !== null;
        return [$actions, $terms ? ($intent->longest ?? $intent->defaultLongest) : null,
            PricingRule::wholesale($intent->maxAnnualCost)];
    }

    /** The TLDs this account sells whose published prices are behind the offer, in id order. One that can't be read
     * counts as behind, so publishing it reports the cause. @return list<\Paymenter\Extensions\Servers\Domains\Models\Tld> */
    public static function soldBehind(AccountBinding $b, array $defaults): array
    {
        $own = static fn ($q) => $q->where('server_id', $b->serverId)->where('account_fingerprint', $b->fingerprint)->where('registrar_key', $b->registrarKey);
        $policies = $own(\Illuminate\Support\Facades\DB::table('domains_sales_policies'))
            ->where(static fn ($q) => $q->where('register_enabled', true)->orWhere('transfer_enabled', true))->get()->keyBy('tld');
        return $own(\Paymenter\Extensions\Servers\Domains\Models\Tld::query())->whereIn('tld', $policies->keys())->orderBy('id')->get()
            ->filter(static function ($t) use ($defaults, $policies): bool {
                try {
                    return self::sold($t, $defaults, $policies[$t->tld]) && !self::isPublished($t, $defaults, $policies[$t->tld]);
                } catch (\JsonException|\TypeError) { return true; }
            })->values()->all();
    }
    public static function revision(object $tld, array $defaults, ?object $policy): Revision
    { return new Revision((int) $tld->catalogue_revision, $defaults['_revision'] ?? 0, (int) ($policy?->revision ?? 0)); }
    public static function intent(object $tld,array $defaults):Intent
    {
        $raw = self::decode($tld->catalogue_intent); $intent = [];
        foreach (get_object_vars(new Intent) as $key => $unused) { if (array_key_exists($key, $raw)) { $intent[$key] = $raw[$key]; } }
        foreach (['defaultSell', 'defaultLongest', 'defaultTransfers', 'maxAnnualCost'] as $key) {
            if (array_key_exists($key, $defaults)) { $intent[$key] = $defaults[$key]; }
        }
        return new Intent(...$intent);
    }
    /** $native is the published retail of each registration and transfer term, read from the native plan prices
     * (NativeCatalogue::retail) or, while publishing, the prices about to be projected there. */
    public static function snapshot(AccountBinding $binding, object $tld, array $defaults, ?object $policy,
        iterable $prices, array $native, bool $ready, bool $publishing = false, ?\Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueFreshness $freshness = null): Snapshot
    {
        $intent=get_object_vars(self::intent($tld,$defaults));
        $costs = $retail = []; $annual = false;
        $freshness ??= \Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueFreshness::current();
        foreach ($prices as $p) {
            if ($p->cost_enabled === null || $p->currency !== 'USD') { continue; }
            $c = $freshness->cost(CurrentCost::read($p)); $costs[] = $c;
            if ($c->key() === 'renew:1') { $annual = true; continue; }
            if (isset($native[$c->key()])) { $retail[$c->key()] = $native[$c->key()]; }
        }
        // The annual renewal sells at the offer's retained annual retail, the same price its holders renew at.
        $retained = OfferState::money($tld->catalogue_retained_annual_retail, 2);
        if ($annual && $retained !== null) { $retail['renew:1'] = $retained; }
        $revision = self::revision($tld, $defaults, $policy);
        $published = $publishing ? null : self::published($tld->catalogue_published_revision);
        $publishedIntent = null;
        if ($published !== null && $published->defaults !== $revision->defaults && ($kept = self::keptDefaults($defaults, $published->defaults)) !== null) {
            try { $publishedIntent = self::intent($tld, $kept); } catch (\Throwable) { $publishedIntent = null; }
        }
        $selected = $policy && (int) $policy->server_id === $binding->serverId
            && $policy->registrar_key === $binding->registrarKey && $policy->account_fingerprint === $binding->fingerprint;
        $actions = [];
        foreach (['register', 'transfer'] as $action) { if ($policy?->{$action.'_enabled'}) { $actions[] = $action; } }
        $facts = self::facts($tld->catalogue_facts);
        return new Snapshot(new FeedObserved($binding, $tld->tld, $costs), $facts, new Intent(...$intent),
            $revision, $publishing ? $revision : $published, $retail, $selected ? $binding : null, $actions,
            $ready, retainedAnnualRetail: $retained, publishedIntent: $publishedIntent);
    }
}
