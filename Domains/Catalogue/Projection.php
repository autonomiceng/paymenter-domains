<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;

use App\Models\{Category, Plan, Price, Product, Setting};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PricingRule};
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\NativeActivationInformation;

/** One-way native projection. Caller owns native locks before server/account/policy/offer locks. */
final class Projection
{
    public const PLAN_INVALID='Invalid or duplicate domain plan.';
    public const DUPLICATE_PRICE='Duplicate domain price.';
    public const PRICE_INVALID='Invalid checkout price.';
    /** Exact prices and new products' markers a publication is saving; the native guards check every other write of them. */
    private static ?\WeakMap $writes = null;
    public function __construct(private readonly NativeCatalogue $native) {}

    public static function publishing(Price|Setting $row): bool
    { return self::$writes !== null && isset(self::$writes[$row]); }

    private static function save(Price|Setting $row): void
    {
        self::$writes ??= new \WeakMap; self::$writes[$row] = true;
        try { $row->save(); } finally { unset(self::$writes[$row]); }
    }

    private static function productsFor(array $seeds): Builder
    {
        $slugs = [];
        foreach ($seeds as $seed) { foreach (['register', 'transfer'] as $a) { $slugs[] = NativeCatalogue::slug($seed, $a); } }
        return Product::where(static function ($q) use ($seeds, $slugs): void {
            $q->whereIn('slug', $slugs)->orWhereHas('settings', static fn ($s) => $s->where('key', SettingsInventory::TLD_ID)->whereIn('value', array_map(static fn ($t) => (string) $t->id, $seeds)));
        });
    }

    /** displayBatch omits invalid or duplicate identities from its sellable plans. A write cannot replace them.
     * $claimed counts the products that claim this offer, from the same read (NativeCatalogue::claimedBatch). */
    public static function publicationEvidence(Tld $tld, ?array $actions, int $claimed, array $prices): array
    {
        if ($actions === null || count($actions) !== $claimed) {
            throw new \DomainException(NativeCatalogue::PRODUCT_MAPPING_INVALID);
        }
        $evidence = [];
        foreach ($actions as $name => $action) {
            $product = $action['product'];
            $evidence[$name] = ['product' => $product->id, 'stock' => $product->stock, 'plans' => []];
            if ($action['product']->plans->count() !== count($action['plans'])) {
                throw new \DomainException(self::PLAN_INVALID);
            }
            foreach ($action['plans'] as $years => $plan) {
                $term = $prices[$name.':'.$years] ?? null;
                if (!isset($term['after'])) { continue; }
                if ($plan->prices->count() > 1) { throw new \DomainException(self::DUPLICATE_PRICE); }
                $usd = $plan->prices->first();
                if ($usd !== null) { self::priceDiffers($usd, $term['after']); }
                $evidence[$name]['plans'][$years] = [$plan->id, $usd?->id, $usd?->getRawOriginal('price'), $usd?->getRawOriginal('setup_fee')];
            }
            ksort($evidence[$name]['plans'], SORT_NUMERIC);
        }
        ksort($evidence, SORT_STRING);
        return $evidence;
    }

    /** Match the native writer's exact-cent comparison, including a newly created USD row. */
    public static function priceDiffers(Price $price, string $retail): bool
    {
        try {
            return !$price->exists || PricingRule::minor($price->getRawOriginal('price')) !== PricingRule::units($retail, 2)
                || PricingRule::minor($price->getRawOriginal('setup_fee')) !== 0;
        } catch (\RuntimeException) {
            throw new \DomainException(self::PRICE_INVALID);
        }
    }

    public function lock(array $seeds): array
    {
        $category = Category::where('slug', 'domains')->lockForUpdate()->first();
        $category ??= Category::create(['name' => 'Domains', 'slug' => 'domains', 'description' => 'Domain names.']);
        $ids = self::productsFor($seeds)->pluck('id');
        $products = Product::whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $plans = Plan::where('priceable_type', (new Product)->getMorphClass())->whereIn('priceable_id', $ids)->orderBy('id')->lockForUpdate()->get();
        \App\Models\Price::whereIn('plan_id', $plans->modelKeys())->orderBy('id')->lockForUpdate()->get();
        return [$category, $products, new \ArrayObject(['seeds' => $seeds])];
    }

    /** The registration and transfer prices this offer currently sells at: its native plan prices. */
    public function published(Tld $tld): array
    { return NativeCatalogue::retail([$tld])[$tld->id]; }

    /** The offer's products by action, and the plans and USD prices they hold. The batch reads them once, under all its locks, for the
     * first write of each offer. A second write, or a batch with a product that can't be mapped, reads the offer's own.
     * @return array{0:array<string,Product>,1:Collection,2:Collection} */
    private function own(Tld $tld, Collection $products, \ArrayObject $batch): array
    {
        $seeds = $batch['seeds']; $batch['seeds'] = [];
        if (count($seeds) > 1) {
            try { foreach ($this->read($seeds, $products) as $id => $own) { $batch[$id] = $own; } }
            catch (\DomainException) { /* Each offer's own read refuses the one that is wrong. */ }
        }
        $own = $batch[$tld->id] ?? $this->read([$tld], $products)[$tld->id];
        unset($batch[$tld->id]);
        return $own;
    }

    /** Publish only identities claimed by each offer's slug or marker. */
    private function read(array $offers, Collection $products): array
    {
        $ids = self::productsFor($offers)->pluck('id')->all(); $claimed = $products->only($ids);
        if (count($claimed) !== count($ids)) { throw new \DomainException('Domain product group changed; retry.'); }
        $own = array_fill_keys(array_column($offers, 'id'), []);
        foreach ($this->native->mappings($claimed) as $id => $map) {
            if ($map === null) { throw new \DomainException(NativeCatalogue::SLUG_COLLISION); }
            if (!isset($own[$map['tld']->id])) { throw new \DomainException(NativeCatalogue::IDENTITY_CHANGED); }
            if (isset($own[$map['tld']->id][$map['action']])) { throw new \DomainException(NativeCatalogue::DUPLICATE_PRODUCT); }
            $own[$map['tld']->id][$map['action']] = $products[$id];
        }
        $plans = Plan::where('priceable_type', (new Product)->getMorphClass())->whereIn('priceable_id', $ids)->get();
        $priced = Price::select('*')->selectRaw('CAST(price AS CHAR) AS price, CAST(setup_fee AS CHAR) AS setup_fee')
            ->whereIn('plan_id', $plans->modelKeys())->where('currency_code', 'USD')->get()->groupBy('plan_id');
        $plans = $plans->toBase()->groupBy('priceable_id');
        return array_map(static fn (array $byAction): array => [$byAction,
            collect($byAction)->flatMap(static fn (Product $p) => $plans[$p->id] ?? [])->values(), $priced], $own);
    }

    /** Native plan prices are the one store of registration and transfer retail. The selected seller's offer, and
     * any offer that already has products, keeps a priced plan for every published term, sold or not: readiness
     * before processing, terms staff left off and the annual anchor of a longer minimum read it. A plan grants no
     * sale; admission still uses the normal evaluator. Returns whether a product, plan or price needed a write. */
    public function write(Tld $tld, Snapshot $snapshot, array $locked): bool
    {
        [$category, $products, $batch] = $locked; $wrote = false;
        [$byAction, $plans, $priced] = $this->own($tld, $products, $batch);
        foreach (['register', 'transfer'] as $action) {
            $published = [];
            foreach (TermSupport::publicYears($action) as $term) {
                if (isset($snapshot->retail[$action.':'.$term])) { $published[$term] = $snapshot->retail[$action.':'.$term]; }
            }
            $product = $byAction[$action] ?? null;
            if (!$product && (!$published || $snapshot->seller === null)) { continue; }
            if (!$product) {
                $wrote = true; $product = Product::create(['name' => ($action === 'register' ? 'Register .' : 'Transfer .').$tld->tld,
                    'slug' => NativeCatalogue::slug($tld, $action), 'category_id' => $category->id, 'server_id' => $tld->server_id,
                    'hidden' => true, 'stock' => null, 'per_user_limit' => 0, 'allow_quantity' => 'separated',
                    'email_template' => NativeActivationInformation::TEXT]);
                $products->put($product->id, $product);
                foreach ([SettingsInventory::CATALOGUE => '1', SettingsInventory::TLD_ID => (string) $tld->id,
                    SettingsInventory::ACTION => $action, SettingsInventory::REGISTRAR => $tld->registrar_key] as $key => $value) {
                    self::save($product->settings()->make(['key' => $key, 'value' => $value, 'type' => 'string', 'encrypted' => false]));
                }
            }
            $saved = $plans->where('priceable_id', $product->id);
            foreach (array_unique([1, ...array_keys($published), ...$saved->pluck('billing_period')->all()]) as $term) {
                $matches = $saved->where('billing_period', $term);
                if ($matches->count() > 1) { throw new \DomainException('Duplicate domain plan.'); }
                $plan = $matches->first(); $retained = $plan !== null; $wrote = $wrote || !$retained;
                $retail = $published[$term] ?? null;
                $plan ??= $product->plans()->create(['name' => $term.' '.($term === 1 ? 'year' : 'years'),
                    'type' => 'recurring', 'billing_period' => $term, 'billing_unit' => 'year', ...($retail === null ? [] : ['sort' => $term])]);
                $this->native->requirePlan($product, $plan, $action);
                if ($retail === null) {
                    // A priced term that publishes no price, such as one the registrar stopped offering, keeps its plan unpriced.
                    if ($retained && isset($snapshot->costs[$action.':'.$term])) { $wrote = $plan->prices()->where('currency_code', 'USD')->delete() > 0 || $wrote; }
                    continue;
                }
                $plan->sort = $term;
                if ($plan->isDirty()) { $wrote = true; $plan->save(); }
                $rows = $priced[$plan->id] ?? collect();
                if ($rows->count() > 1) { throw new \DomainException(self::DUPLICATE_PRICE); }
                $price = $rows->first() ?? $plan->prices()->make(['currency_code' => 'USD']);
                // Native decimal casts may have different scale. Compare exact cents before assigning.
                if (self::priceDiffers($price, $retail)) {
                    $wrote = true; self::save($price->fill(['price' => $retail, 'setup_fee' => '0.00']));
                }
            }
            $product->stock = null;
            if ($product->isDirty()) { $wrote = true; $product->save(); }
        }
        return $wrote;
    }
}
