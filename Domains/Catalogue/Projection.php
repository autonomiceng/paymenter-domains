<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;

use App\Models\{Category, Plan, Price, Product};
use Illuminate\Database\Eloquent\Builder;
use Paymenter\Extensions\Servers\Domains\Models\Tld;
use Paymenter\Extensions\Servers\Domains\Services\PricingRule;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\NativeActivationInformation;

/** One-way native projection. Caller owns native locks before server/account/policy/offer locks. */
final class Projection
{
    public const PLAN_INVALID='Invalid or duplicate domain plan.';
    public const DUPLICATE_PRICE='Duplicate domain price.';
    public const PRICE_INVALID='Invalid checkout price.';
    /** Exact price objects a publication is saving; NativeDomainGuard refuses every other catalogue price write. */
    private static ?\WeakMap $writes = null;
    public function __construct(private readonly NativeCatalogue $native) {}

    public static function publishing(Price $price): bool
    { return self::$writes !== null && isset(self::$writes[$price]); }

    private static function productsFor(array $seeds): Builder
    {
        $slugs = [];
        foreach ($seeds as $seed) { foreach (['register', 'transfer'] as $a) { $slugs[] = NativeCatalogue::slug($seed, $a); } }
        return Product::where(static function ($q) use ($seeds, $slugs): void {
            $q->whereIn('slug', $slugs)->orWhereHas('settings', static fn ($s) => $s->where('key', SettingsInventory::TLD_ID)->whereIn('value', array_map(static fn ($t) => (string) $t->id, $seeds)));
        });
    }

    /** displayBatch omits invalid or duplicate identities from its sellable plans. A write cannot replace them. */
    public static function publicationEvidence(Tld $tld, ?array $actions, array $prices): array
    {
        if ($actions === null || count($actions) !== self::productsFor([$tld])->count()) {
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
        return [$category, $products];
    }

    /** The registration and transfer prices this offer currently sells at: its native plan prices. */
    public function published(Tld $tld): array
    { return NativeCatalogue::retail([$tld])[$tld->id]; }

    /** Native plan prices are the one store of registration and transfer retail. The selected seller's offer, and
     * any offer that already has products, keeps a priced plan for every published term, sold or not: readiness
     * before processing, terms staff left off and the annual anchor of a longer minimum read it. A plan grants no
     * sale; admission still uses the normal evaluator. */
    public function write(Tld $tld, Snapshot $snapshot, array $locked): void
    {
        [$category, $products] = $locked; $byAction = [];
        // The batch locks all suffixes together. Publish only identities claimed by this offer's slug or marker.
        foreach (self::productsFor([$tld])->pluck('id') as $id) {
            $product = $products->get($id) ?? throw new \DomainException('Domain product group changed; retry.');
            $map = $this->native->mapping($product) ?? throw new \DomainException(NativeCatalogue::SLUG_COLLISION);
            if ($map['tld']->id !== $tld->id) { throw new \DomainException(NativeCatalogue::IDENTITY_CHANGED); }
            if (isset($byAction[$map['action']])) { throw new \DomainException(NativeCatalogue::DUPLICATE_PRODUCT); }
            $byAction[$map['action']] = $product;
        }
        foreach (['register', 'transfer'] as $action) {
            $published = [];
            foreach (TermSupport::publicYears($action) as $term) {
                if (isset($snapshot->retail[$action.':'.$term])) { $published[$term] = $snapshot->retail[$action.':'.$term]; }
            }
            $product = $byAction[$action] ?? null;
            if (!$product && (!$published || $snapshot->seller === null)) { continue; }
            if (!$product) {
                $product = Product::create(['name' => ($action === 'register' ? 'Register .' : 'Transfer .').$tld->tld,
                    'slug' => NativeCatalogue::slug($tld, $action), 'category_id' => $category->id, 'server_id' => $tld->server_id,
                    'hidden' => true, 'stock' => null, 'per_user_limit' => 0, 'allow_quantity' => 'separated']);
                $products->put($product->id, $product);
                foreach ([SettingsInventory::CATALOGUE => '1', SettingsInventory::TLD_ID => (string) $tld->id,
                    SettingsInventory::ACTION => $action, SettingsInventory::REGISTRAR => $tld->registrar_key] as $key => $value) {
                    $product->settings()->create(['key' => $key, 'value' => $value, 'type' => 'string', 'encrypted' => false]);
                }
            }
            NativeActivationInformation::initialize($product);
            if ($product->isDirty()) { $product->save(); }
            foreach (array_unique([1, ...array_keys($published), ...$product->plans()->pluck('billing_period')->all()]) as $term) {
                $plans = $product->plans()->where('billing_period', $term)->get();
                if ($plans->count() > 1) { throw new \DomainException('Duplicate domain plan.'); }
                $plan = $plans->first(); $retained = $plan !== null;
                $plan ??= $product->plans()->create(['name' => $term.' '.($term === 1 ? 'year' : 'years'),
                    'type' => 'recurring', 'billing_period' => $term, 'billing_unit' => 'year']);
                $this->native->mapping($product, $plan);
                $retail = $published[$term] ?? null;
                if ($retail === null) {
                    // A priced term that publishes no price, such as one the registrar stopped offering, keeps its plan unpriced.
                    if ($retained && isset($snapshot->costs[$action.':'.$term])) { $plan->prices()->where('currency_code', 'USD')->delete(); }
                    continue;
                }
                $plan->sort = $term;
                if ($plan->isDirty()) { $plan->save(); }
                $rows = $plan->prices()->select('*')->selectRaw('CAST(price AS CHAR) AS price, CAST(setup_fee AS CHAR) AS setup_fee')->where('currency_code', 'USD')->get();
                if ($rows->count() > 1) { throw new \DomainException(self::DUPLICATE_PRICE); }
                $price = $rows->first() ?? $plan->prices()->make(['currency_code' => 'USD']);
                // Native decimal casts may have different scale. Compare exact cents before assigning.
                if (self::priceDiffers($price, $retail)) {
                    self::$writes ??= new \WeakMap; self::$writes[$price] = true;
                    try { $price->fill(['price' => $retail, 'setup_fee' => '0.00'])->save(); }
                    finally { unset(self::$writes[$price]); }
                }
            }
            $product->stock = null;
            if ($product->isDirty()) { $product->save(); }
        }
    }
}
