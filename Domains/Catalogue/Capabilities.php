<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CurrentCost, PricingRule, RenewalPrice};
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\Tld;

/** Authorized provider facts and holder evidence. Public intent never grants execution support.
 * Locked consumers pass their retained rows; this view acquires no locks after operation locks. */
final class Capabilities
{
    public static function routed(): ?self { return CallerRouting::resolve(self::class); }
    public function __construct(private readonly CallerPorts $ports, private readonly Clock $clock, private readonly \Closure $authorize, private readonly bool $batch = false) {}
    private ?CatalogueFreshness $freshness = null;
    /** One pass over many holdings reads the site's price age once. */
    private function freshness(): CatalogueFreshness
    { return $this->batch ? $this->freshness ??= CatalogueFreshness::current() : CatalogueFreshness::current(); }

    public function facts(AccountBinding $b, string $name, ?Tld $locked = null): Facts
    {
        ($this->authorize)(new Query($b, [$name], 'renew'), Context::Holder);
        if ($locked && DB::transactionLevel() === 0) { throw new \LogicException('Holding facts require a transaction.'); }
        $t = $locked ?? Tld::where('server_id', $b->serverId)->where('tld', $name)->sole();
        $this->identity($b, $name, $t);
        return $this->currentFacts($t);
    }
    private function currentFacts(Tld $t): Facts
    {
        $f = OfferState::facts($t->catalogue_facts);
        if (!$f || !$f->fresh($this->clock->now())) {
            throw new \DomainException('Current provider facts unavailable.');
        }
        return $f;
    }
    public function requireRenewal(AccountBinding $b, string $name, ?Tld $locked = null): Facts
    {
        $f = $this->facts($b, $name, $locked);
        if (!TermSupport::annualBilling($name) || !$f->safeRenewal() || !$f->supports('renew', 1)) { throw new \DomainException('Renewal capability unavailable.'); }
        return $f;
    }
    /** $nameservers are the ones frozen with the order: a paid registration sends those, never today's site default. */
    public function requireOrder(AccountBinding $b, string $name, string $action, int $years, ?Tld $locked = null, array $nameservers = []): array
    {
        $f = $this->requireRenewal($b, $name, $locked);
        if (!$f->supports($action, $years) || !$f->saleInputs($b->registrarKey, $name, $action)) { throw new \DomainException('Order capability unavailable.'); }
        // The owner can add nameservers to a held order, so this hold names the missing input instead of refusing the order.
        if ($f->requiresNameservers && $action === 'register' && $nameservers === []) { throw new WriteHeld('nameservers_required'); }
        return $f->terms[$action];
    }
    /** Bounded local scan, including unsold holdings. No acceptance-ending fallback or provider factory. */
    public function endings(AccountBinding $b, ?string $action = null): array
    {
        $out = [];
        foreach ($this->supported($b) as $tld => $f) { if ($action === null || ($f->terms[$action] ?? []) !== []) { $out[] = $tld; } }
        sort($out, SORT_STRING); return $out;
    }
    /** The actions at least one ending supports: one scan answers all three, and stops once it has. */
    public function actions(AccountBinding $b): array
    {
        $terms = [];
        foreach ($this->supported($b) as $f) { $terms += array_filter($f->terms); if (count($terms) === 3) { break; } }
        return array_values(array_intersect(['register', 'renew', 'transfer'], array_keys($terms)));
    }
    /** Every ending with current provider facts, each row read once. @return \Generator<string, Facts> */
    private function supported(AccountBinding $b): \Generator
    {
        ($this->authorize)(new Query($b, ['com'], 'renew'), Context::Holder); // The catalogue's own check, the same for any ending.
        foreach (Tld::where('server_id', $b->serverId)->where('account_fingerprint', $b->fingerprint)->lazyById(100) as $t) {
            try { $this->identity($b, $t->tld, $t); $f = $this->currentFacts($t); }
            catch (\DomainException|\InvalidArgumentException) { continue; /* Unknown support stays unavailable. */ }
            yield $t->tld => $f;
        }
    }
    /** Enom's read parser needs retained identities even when spending support is unknown.
     * This list grants no action, term or send authority and never copies accepted capabilities. */
    public function identities(AccountBinding $b): array
    {
        $out=[];
        Tld::where('server_id',$b->serverId)->where('account_fingerprint',$b->fingerprint)
            ->orderBy('id')->chunkById(100,function($rows)use($b,&$out):void {
                ($this->authorize)(new Query($b,$rows->pluck('tld')->all(),'renew'),Context::Holder);
                foreach($rows as $t){$this->identity($b,$t->tld,$t);$out[]=$t->tld;}
            });
        sort($out,SORT_STRING);return $out;
    }
    public function holder(AccountBinding $b, string $name, ?Tld $locked = null): RenewalPrice
    {
        if ($locked) {
            if (DB::transactionLevel() !== 1) { throw new \LogicException('Locked holding TLD requires its outer transaction.'); }
            $this->identity($b, $name, $locked);
            return $this->holding($b, $locked, [])['retail'] ?? throw new \DomainException('No retained annual retail.');
        }
        ($this->authorize)(new Query($b, [$name], 'renew'), Context::Holder); return $this->ports->loadBatch([new Query($b, [$name], 'renew')], Context::Holder)[0][0]->renewal(); }
    /** The offer rows holder() prices from, for a page of endings in one read. @return list<Publication\ReadOffer> */
    public function holders(AccountBinding $b, array $names): array
    { $q = new Query($b, $names, 'renew'); ($this->authorize)($q, Context::Holder); return $this->ports->loadBatch([$q], Context::Holder)[0]; }
    public function cost(AccountBinding $b, string $name): ?Cost
    {
        ($this->authorize)(new Query($b, [$name], 'renew'), Context::Holder);
        $row = $this->ports->loadBatch([new Query($b, [$name], 'renew')], Context::Holder)[0][0];
        return $this->current($row->observation());
    }
    /** Forecast only, for these endings; normalized annual observations remain estimates, never dispatch grants. */
    public function costs(AccountBinding $b, array $endings): array
    {
        $out=[];
        Tld::where('server_id',$b->serverId)->where('account_fingerprint',$b->fingerprint)->whereIn('tld',$endings)
            ->orderBy('id')->chunkById(StaffCatalogue::ACCOUNT_BATCH,function($rows)use($b,&$out):void {
                $q=new Query($b,$rows->pluck('tld')->all(),'renew'); ($this->authorize)($q,Context::Holder);
                foreach($this->ports->loadBatch([$q],Context::Holder)[0] as $row){$out[$row->decision->tld]=$this->current($row->observation());}
            });
        return $out;
    }
    /** The same view for many holdings in one pass. The active catalogue is checked once, here. */
    public function batch(): self { ($this->authorize)(); return new self($this->ports, $this->clock, static fn () => null, true); }
    /** Already locked holding/adoption snapshot. No policy/account/TLD query is allowed here. */
    public function holding(AccountBinding $b, Tld $t, iterable $prices): array
    {
        ($this->authorize)(new Query($b, [$t->tld], 'renew'), Context::Holder);
        $this->identity($b, $t->tld, $t); $row = null; $cost = null;
        foreach ($prices as $p) {
            if ((int)$p->server_id !== $b->serverId || $p->account_fingerprint !== $b->fingerprint
                || $p->registrar_key !== $b->registrarKey || $p->tld !== $t->tld) { throw new \DomainException('Holding cost binding changed.'); }
            if ($p->action !== 'renew' || (int)$p->term !== 1 || $p->currency !== 'USD') { continue; }
            if ($row !== null) { throw new \DomainException('Duplicate holding cost.'); }
            $row = $p;
            if ($p->cost_enabled !== null) { $cost = $this->current($this->freshness()->cost(CurrentCost::read($p))); }
        }
        $value = OfferState::money($t->catalogue_retained_annual_retail, 2);
        $warning = $value !== null && $cost !== null && PricingRule::minor($value) * 100 < PricingRule::units($cost->total)
            ? 'below_cost' : 'retained_renewal';
        $retail = $value !== null && PricingRule::minor($value) > 0
            ? new RenewalPrice($row?->id, $row?->revision, $value, 'USD', true, $warning) : null;
        return compact('retail', 'cost');
    }
    public function renewalTerms(AccountBinding $b, Tld $t, iterable $prices, \DateTimeImmutable $expiry): array
    {
        ($this->authorize)(new Query($b, [$t->tld], 'renew'), Context::Holder);
        $this->identity($b, $t->tld, $t); $costs = []; $freshness = $this->freshness();
        foreach ($prices as $p) {
            if ((int)$p->server_id !== $b->serverId || $p->account_fingerprint !== $b->fingerprint
                || $p->registrar_key !== $b->registrarKey || $p->tld !== $t->tld) { throw new \DomainException('Holding cost binding changed.'); }
            if ($p->action !== 'renew' || $p->currency !== 'USD' || $p->cost_enabled === null) { continue; }
            $c = $freshness->cost(CurrentCost::read($p));
            if ($c->action === 'renew' && $c->term === (int)$p->term) { $costs[$c->key()] = $c; }
        }
        try { $f = OfferState::facts($t->catalogue_facts); } catch (\Throwable) { $f = null; }
        if (!TermSupport::annualBilling($t->tld)) { return []; }
        return TermSupport::renewal($f, $costs, $expiry, $this->clock->now());
    }
    /** Staff Edit terms/account setup: supported renewal years and why each longer year or family is held. */
    public function termReadiness(AccountBinding $b, string $name): array
    {
        ($this->authorize)(new Query($b, [$name], 'renew'), Context::Staff);
        $t = Tld::where('server_id', $b->serverId)->where('tld', $name)->sole(); $this->identity($b, $name, $t);
        if (!TermSupport::annualBilling($name)) { return ['renew' => []]; }
        $prices = OfferState::query('domains_prices')->where('server_id', $b->serverId)->where('tld', $name)->where('action', 'renew')->orderBy('id')->get();
        return $this->readTermReadiness($b, $t, $prices, CatalogueFreshness::current());
    }
    /** The account overview previews at most ten endings. A missing row keeps that ending's own fallback. */
    public function staffTermFacts(AccountBinding $b, array $names): array
    {
        if ($names === []) { return []; }
        ($this->authorize)(new Query($b, $names, 'renew'), Context::Staff);
        $tlds = Tld::where('server_id', $b->serverId)->whereIn('tld', $names)->get()->keyBy('tld');
        $prices = OfferState::query('domains_prices')->where('server_id', $b->serverId)->whereIn('tld', $names)
            ->where('action', 'renew')->orderBy('id')->get()->groupBy('tld');
        $freshness = CatalogueFreshness::readable();
        $out = [];
        foreach ($names as $name) {
            try {
                $t = $tlds->get($name);
                if (!$t) { continue; }
                $this->identity($b, $name, $t);
                $ready = TermSupport::annualBilling($name)
                    ? $this->readTermReadiness($b, $t, $prices->get($name, []), $freshness ?? throw new \DomainException('Price freshness is unavailable.'))
                    : ['renew' => []];
                $out[$name] = ['ready' => $ready, 'facts' => $this->currentFacts($t)];
            } catch (\Throwable) {
                // One ending's unreadable evidence leaves its preview missing.
            }
        }
        return $out;
    }

    private function readTermReadiness(AccountBinding $b, Tld $t, iterable $prices, CatalogueFreshness $freshness): array
    {
        try { $f = OfferState::facts($t->catalogue_facts); } catch (\Throwable) { $f = null; }
        $costs = [];
        foreach ($prices as $p) {
            if ($p->account_fingerprint !== $b->fingerprint || $p->currency !== 'USD' || $p->cost_enabled === null) { continue; }
            try { $c = $freshness->cost(CurrentCost::read($p)); } catch (\Throwable) { continue; }
            if ($c->term === (int)$p->term) { $costs[$c->key()] = $c; }
        }
        return TermSupport::readiness($f, $costs, $this->clock->now());
    }
    private function current(?Cost $cost): ?Cost
    { return $cost && $cost->action === 'renew' && $cost->term === 1 && $cost->enabled && $cost->fresh($this->clock->now()) ? $cost : null; }
    private function identity(AccountBinding $b, string $name, Tld $t): void
    {
        if ((int)$t->server_id !== $b->serverId || $t->tld !== $name
            || $t->account_fingerprint !== $b->fingerprint || $t->registrar_key !== $b->registrarKey) { throw new \DomainException('Holding offer binding changed.'); }
    }
}
