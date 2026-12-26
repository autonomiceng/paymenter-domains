<?php
// Adapted from Enom 444f31c Services/Catalogue.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;

use Paymenter\Extensions\Servers\Domains\Catalogue\TermSupport;
use App\Models\{Category, Plan, Product, Server, Setting};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Tld};
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;

/** Permanent account/TLD/action products. Publication never changes an existing dispatch route. */
class NativeCatalogue
{
    public const SLUG_COLLISION = 'Reserved domain slug collision.';
    public const DUPLICATE_PRODUCT = 'Duplicate domain product.';
    public const IDENTITY_CHANGED = 'Domain product identity changed.';
    public const PRODUCT_MAPPING_INVALID = 'Invalid domain product mapping.';
    public const PLAN_MAPPING_INVALID = 'Invalid domain plan mapping.';
    private const KEYS = SettingsInventory::MARKERS;
    protected function catalogue(): ?\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCommands
    {return \Paymenter\Extensions\Servers\Domains\Catalogue\CallerRouting::resolve(\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCommands::class);}
    public static function slug(Tld $tld, string $action): string
    {
        if (!in_array($action, ['register', 'transfer'], true)) { throw new \InvalidArgumentException('Unknown acquisition action.'); }
        return 'domains-'.$tld->registrar_key.'-s'.$tld->server_id.'-'.$tld->tld.'-'.($action === 'register' ? 'registration' : 'transfer');
    }

    public function product(Tld $tld, string $action): ?Product
    {
        $rows = $this->products($tld)->get()->filter(function (Product $p) use ($action): bool {
            return ($this->mapping($p) ?? throw new \DomainException(self::SLUG_COLLISION))['action'] === $action;
        });
        if ($rows->count() > 1) { throw new \DomainException(self::DUPLICATE_PRODUCT); }
        $product = $rows->first();
        if ($product) {
            $mapping = $this->mapping($product);
            if (!$mapping || $mapping['tld']->id !== $tld->id || $mapping['action'] !== $action) { throw new \DomainException(self::IDENTITY_CHANGED); }
        }
        return $product;
    }

    private function products(Tld $tld)
    {
        return Product::where(function ($q) use ($tld): void {
            $q->whereIn('slug', [self::slug($tld, 'register'), self::slug($tld, 'transfer')])
                ->orWhereHas('settings', static fn ($s) => $s->where('key', SettingsInventory::TLD_ID)->where('value', (string) $tld->id));
        });
    }

    /** Invalid or partially removed markers fail closed, including on a Domains server. */
    public function mapping(Product $product, ?Plan $plan = null): ?array
    {
        $settings = $product->settings()->whereIn('key', self::KEYS)->get();
        return $this->mappingSettings($product, $settings, $plan);
    }

    /** The strict mapping of each product, from one fresh read of all their markers, owners and links. @return array<int,?array> */
    public function mappings(Collection $products): array
    {
        $settings = Setting::where('settingable_type', (new Product)->getMorphClass())->whereIn('settingable_id', $products->modelKeys())
            ->whereIn('key', self::KEYS)->get()->groupBy('settingable_id');
        if ($settings->isEmpty()) {
            // A cart without markers still has to reject an unmarked product on a Domains server.
            $servers = $products->pluck('server_id')->filter()->unique()->all();
            $display = ['servers' => $servers ? Server::whereKey($servers)->get()->keyBy('id') : collect()];
        } else {
            $tlds = Tld::whereIn('id', $settings->flatten()->where('key', SettingsInventory::TLD_ID)->pluck('value'))->get()->keyBy('id');
            $display = $this->owners($tlds, $products);
        }
        return $products->mapWithKeys(fn (Product $p) => [$p->id => $this->mappingSettings($p, $settings[$p->id] ?? collect(), display: $display)])->all();
    }

    private function mappingSettings(Product $product, Collection $settings, ?Plan $plan = null, ?array $display = null): ?array
    {
        $server = $display === null ? $product->server()->first() : $display['servers']->get($product->server_id);
        if ($settings->isEmpty() && $server?->extension !== 'Domains') { return null; }
        $byKey = $settings->groupBy('key');
        $value = static fn (string $key) => $byKey->get($key)?->count() === 1 ? $byKey[$key][0]->value : null;
        $id = $value(SettingsInventory::TLD_ID); $action = $value(SettingsInventory::ACTION);
        $tld = is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id) ? ($display === null ? Tld::find((int) $id) : $display['tlds']->get((int) $id)) : null;
        $account = $tld ? ($display === null ? Account::where('server_id', $tld->server_id)->first() : $display['accounts']->get($tld->server_id)) : null;
        if ($settings->count() !== 4 || $settings->contains(static fn ($s): bool => $s->type !== 'string' || $s->encrypted)
            || $value(SettingsInventory::CATALOGUE) !== '1' || !$tld || !$account || $server?->extension !== 'Domains'
            || (int) $product->server_id !== (int) $tld->server_id || $account->account_fingerprint !== $tld->account_fingerprint
            || $account->registrar_key !== $tld->registrar_key || $value(SettingsInventory::REGISTRAR) !== $tld->registrar_key
            || !in_array($action, ['register', 'transfer'], true) || $product->slug !== self::slug($tld, $action)
            || !$product->hidden || $product->allow_quantity !== 'separated'
            || ($display === null ? $this->unsafeLinks($product) : isset($display['unsafe'][$product->id]))) { throw new \DomainException(self::PRODUCT_MAPPING_INVALID); }
        if ($plan) { $this->requirePlan($product, $plan, $action); }
        return ['tld' => $tld, 'action' => $action, 'term' => $plan?->billing_period];
    }

    public function requirePlan(Product $product, Plan $plan, string $action): void
    {
        if ($plan->priceable_type !== $product->getMorphClass() || (int) $plan->priceable_id !== (int) $product->id
            || $plan->type !== 'recurring' || $plan->billing_unit !== 'year' || !TermSupport::valid($plan->billing_period ?? 0)
            || ($action === 'transfer' && $plan->billing_period !== 1)) { throw new \DomainException(self::PLAN_MAPPING_INVALID); }
    }

    /** Display snapshot only: strict mapping() above never trusts preloaded model relations. */
    public function display(Tld $tld): array
    {
        return $this->displayBatch([$tld])[$tld->id] ?? throw new \DomainException(self::PRODUCT_MAPPING_INVALID);
    }

    /** Batch only the selected public catalogue, including collisions by slug OR marker. Null isolates a corrupt ending. */
    public function displayBatch(array $tlds): array
    { return $this->claimedBatch($tlds)[0]; }

    /** displayBatch, and how many products claim each ending by slug or marker, counted from the same read.
     * @return array{0:array<int,?array>,1:array<int,int>} */
    public function claimedBatch(array $tlds): array
    {
        if (!$tlds) { return [[], []]; }
        $tlds = collect($tlds)->keyBy('id'); $slugs = [];
        foreach ($tlds as $tld) {
            foreach (['register', 'transfer'] as $action) { $slugs[self::slug($tld, $action)] = $tld->id; }
        }
        $products = Product::where(static function ($q) use ($slugs, $tlds): void {
            $q->whereIn('slug', array_keys($slugs))->orWhereHas('settings', static fn ($s) => $s->where('key', SettingsInventory::TLD_ID)->whereIn('value', $tlds->keys()->map(strval(...))));
        })->with(['settings' => static fn ($q) => $q->whereIn('key', self::KEYS),
            'plans.prices' => static fn ($q) => $q->where('currency_code', 'USD')])->get();
        $display = $this->owners($tlds, $products);
        $groups = [];
        foreach ($products as $product) {
            // A wrong/duplicate marker must poison its reserved slug as well as any marked ending.
            $targets = isset($slugs[$product->slug]) ? [$slugs[$product->slug]] : [];
            foreach ($product->settings->where('key', SettingsInventory::TLD_ID) as $setting) {
                // Paymenter's retrieved event casts value by type; grouping must retain the database marker match.
                $rawId = $setting->getRawOriginal('value');
                if (is_string($rawId) && preg_match('/^[1-9][0-9]*$/D', $rawId) && $tlds->has((int) $rawId)) { $targets[] = (int) $rawId; }
            }
            foreach (array_unique($targets) as $id) { $groups[$id][] = $product; }
        }
        $rows = [];
        foreach ($tlds as $tld) {
            try {
                $actions = [];
                foreach ($groups[$tld->id] ?? [] as $product) {
                    $mapping = $this->mappingSettings($product, $product->settings, display: $display) ?? throw new \DomainException(self::SLUG_COLLISION);
                    if ($mapping['tld']->id !== $tld->id) { throw new \DomainException(self::IDENTITY_CHANGED); }
                    $actions[$mapping['action']][] = $product;
                }
                $read = [];
                foreach ($actions as $action => $matches) {
                    if (count($matches) !== 1) { continue; }
                    $product = $matches[0]; $plans = [];
                    foreach ($product->plans->groupBy('billing_period') as $term => $matches) {
                        if ($matches->count() !== 1) { continue; }
                        $plan = $matches->first();
                        try { $this->requirePlan($product, $plan, $action); $plans[$term] = $plan; }
                        catch (\DomainException) { /* One invalid term does not remove healthy plans. */ }
                    }
                    $read[$action] = compact('product', 'plans');
                }
                $rows[$tld->id] = $read;
            } catch (\Throwable) { $rows[$tld->id] = null; }
        }
        return [$rows, array_map(count(...), $groups)];
    }

    /** What a batch of mappings is checked against: endings, their servers and accounts, and products with unsafe links. */
    private function owners(Collection $tlds, Collection $products): array
    {
        $ids = $products->modelKeys(); $unsafe = []; $servers = $tlds->pluck('server_id')->merge($products->pluck('server_id'))->unique();
        foreach (DB::table('product_upgrades')->whereIn('product_id', $ids)->orWhereIn('upgrade_id', $ids)->get() as $link) {
            $unsafe[$link->product_id] = $unsafe[$link->upgrade_id] = true;
        }
        foreach (DB::table('config_option_products')->whereIn('product_id', $ids)->pluck('product_id') as $id) { $unsafe[$id] = true; }
        return ['tlds' => $tlds, 'servers' => Server::whereIn('id', $servers)->get()->keyBy('id'),
            'accounts' => Account::whereIn('server_id', $servers)->get()->keyBy('server_id'), 'unsafe' => $unsafe];
    }

    /** The one published retail store for registrations and transfers: each yearly plan's single USD price on the
     * ending's reserved products, keyed by TLD id, then action and term. A missing, duplicate or unreadable plan or
     * price publishes nothing, so that term stays closed. Plain rows keep large batches light; admission still maps
     * the product strictly and compares this amount.
     * @param iterable<Tld> $tlds @return array<int, array<string, string>> */
    public static function retail(iterable $tlds): array
    {
        $slugs = $retail = [];
        foreach ($tlds as $tld) {
            $retail[$tld->id] = [];
            foreach (['register', 'transfer'] as $action) { $slugs[self::slug($tld, $action)] = [$tld->id, $action]; }
        }
        if ($slugs === []) { return []; }
        $grammar = DB::getQueryGrammar();
        // Group USD prices before joining. Native prices has no plan index on MariaDB, so the
        // direct join can rescan it for each plan. The count still rejects duplicate prices.
        $usd = DB::table('prices')->where('currency_code', 'USD')->groupBy('plan_id')->select('plan_id')
            ->selectRaw('COUNT(*) AS price_count, MIN('.$grammar->wrap('price').') AS price');
        $rows = DB::table('products')->join('plans', 'plans.priceable_id', '=', 'products.id')
            ->leftJoinSub($usd, 'usd_prices', 'usd_prices.plan_id', '=', 'plans.id')
            ->where('plans.priceable_type', (new Product)->getMorphClass())->where('plans.type', 'recurring')->where('plans.billing_unit', 'year')
            ->whereIn('products.slug', array_keys($slugs))
            ->select('products.slug', 'plans.billing_period', 'usd_prices.price_count')
            ->selectRaw('CAST('.$grammar->wrap('usd_prices.price').' AS CHAR) AS price')->get();
        foreach ($rows->groupBy(static fn ($r) => $r->slug.':'.$r->billing_period) as $matches) {
            $row = $matches[0];
            [$id, $action] = $slugs[$row->slug];
            $term = (int) $row->billing_period;
            if ($matches->count() !== 1 || (int) $row->price_count !== 1 || !TermSupport::valid($term) || $action === 'transfer' && $term !== 1) { continue; }
            try { $retail[$id][$action.':'.$term] = RetailLine::decimal($row->price); }
            catch (\DomainException) { continue; }
        }
        return $retail;
    }

    private function unsafeLinks(Product $product): bool
    {
        return DB::table('product_upgrades')->where('product_id', $product->id)->orWhere('upgrade_id', $product->id)->exists()
            || DB::table('config_option_products')->where('product_id', $product->id)->exists();
    }

    /** The annual holding plan belongs to the SAME permanent acquisition product. No publication under checkout locks. */
    public function annualPlan(Product $product): Plan
    {
        $this->mapping($product);
        return $product->plans()->where(['type' => 'recurring', 'billing_unit' => 'year', 'billing_period' => 1])->sole();
    }

    /** Reviewed publication through the active catalogue command. */
    public function publish(int $tldId, \DateTimeImmutable $now, ?StaffSettingsReview $review = null, ?\Closure $change = null): void
    {
        if ($change !== null) { throw new \DomainException('Typed catalogue command required.'); }
        ($this->catalogue() ?? throw new \DomainException(FreshInstallation::MESSAGE))->publish($tldId,$review);
    }

}
