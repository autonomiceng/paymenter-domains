<?php
// Adapted from Enom 444f31c Services/CartOrdering.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Checkout;

use App\Admin\Resources\OrderResource\Pages\CreateOrder;
use App\Admin\Resources\UserResource;
use App\Classes\Cart as NativeCart;
use App\Models\{Cart, CartItem, Order, Product, Service, User};
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\{Auth, DB, Event, Log};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Facts;
use Paymenter\Extensions\Servers\Domains\{Catalogue\CallerRouting, Contracts\ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\HookRegistration;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryAccounts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    AcquisitionOffers, CheckoutCheckExpired, CheckoutEligibility, CheckoutRefreshBudget, SaleSelection, SharedRead,
};
use Paymenter\Extensions\Servers\Domains\Installation\{FreshInstallation, Verification};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CanonicalName, ReadDeferred};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{NativeServiceRefusal, NativeUserDeletion};
use Paymenter\Extensions\Servers\Domains\Staff\Access\{Staff, StaffGrants};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PricingRule, RetailLine};
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;

/** One batch in native Order Creating, after all native user/coupon/product locks. */
class CartAdmission
{
    public const LINE_INVALID = 'Domain line requires one name, no options and USD.';
    public const NAME_MISSING = 'Enter a domain name.';
    public const ALREADY_IN_CART = 'Domain already in cart.';
    public const REGISTRAR_CHANGED = 'Registrar changed. Search again.';
    protected function catalogue(): AcquisitionOffers
    { return CallerRouting::resolve(AcquisitionOffers::class) ?? throw new \DomainException(FreshInstallation::MESSAGE); }

    public const PRICE = 'domains_price';
    public const QUOTED_TOTAL = 'domains_quoted_total';
    public const QUOTE_CHANGED = 'The price changed. Review the updated total and try again.';
    /** The name passed its check; only the account's reads are used up for this minute (AccountReadBudget). */
    public const READS_BUSY = 'We couldn’t recheck this name just now. Wait a minute, then try again.';

    private ?Order $order = null;
    private array $lines = [];
    public function __construct(private readonly NativeCatalogue $native, private readonly CheckoutEligibility $eligibility) {}

    public function boot(): void
    {
        if(!HookRegistration::claim(Event::getFacadeRoot(),self::class)){return;}
        CartCheckoutRefresh::boot($this);
        foreach ([\App\Events\CartItem\Creating::class, \App\Events\CartItem\Updating::class] as $event) {
            Event::listen($event, function ($e): void {
                try { $this->prepare($e->cartItem); }
                catch (ReadDeferred $deferred) { throw new \App\Exceptions\DisplayException($deferred->today() ? Storefront::LIMIT_REACHED : self::READS_BUSY); }
                catch (\DomainException|\InvalidArgumentException $error) {
                    if (!(Livewire::current() instanceof \App\Livewire\Products\Checkout)) { throw $error; }
                    throw new \App\Exceptions\DisplayException('Your domain offer changed or expired. Search again for a current offer.');
                }
            });
        }
        Event::listen(\App\Events\Order\Creating::class,function($e):void {
            try { $this->admit($e->order); }
            catch (\DomainException|\InvalidArgumentException $error) {
                $message = $error instanceof CheckoutCheckExpired || $error->getMessage() === NativeUserDeletion::PENDING
                    ? $error->getMessage()
                    : 'Your domain offer changed or expired. Remove this line from your cart and search again for a current offer.';
                throw new \App\Exceptions\DisplayException($message);
            }
        });
        foreach ([\Illuminate\Database\Events\TransactionCommitted::class, \Illuminate\Database\Events\TransactionRolledBack::class] as $event) {
            Event::listen($event, function ($e): void {
                if ($e->connection === DB::connection() && $e->connection->transactionLevel() === 0) { $this->order = null; $this->lines = []; }
            });
        }
    }

    /** Native checkout schema only; contacts/registry inputs are supplied by contact setup. No network on rendering. */
    public function fields(Product $product): array
    {
        $mapping = $this->native->mapping($product);
        return !$mapping ? [] : [['name' => 'domain', 'type' => 'text', 'label' => 'Domain name', 'required' => true,
            'placeholder' => 'example.'.$mapping['tld']->tld,
            'description' => $mapping['action'] === 'transfer' ? 'Enter the auth code after checkout.' : 'Enter the full domain name.']];
    }

    public function prepare(CartItem $item): void
    {
        $product = Product::findOrFail($item->product_id);
        if (!$this->native->mapping($product)) { return; }
        $mapping = $this->validate($item, $product);
        $name = $this->name($item, $mapping);
        foreach ($item->cart->items()->where('id', '!=', $item->id ?? 0)->get() as $other) {
            if (($other->checkout_config['domain'] ?? null) === $name && $this->native->mapping($other->product)) { throw new \DomainException(self::ALREADY_IN_CART); }
        }
        $selected = $this->catalogue()->selection($mapping['tld']->tld, $mapping['action'], $mapping['term']);
        if ($selected->serverId !== (int) $product->server_id || $selected->fingerprint !== $mapping['tld']->account_fingerprint) {
            throw new \DomainException(self::REGISTRAR_CHANGED);
        }
        $retail = $selected->catalogue['retail'];
        $config = $item->checkout_config ?? [];
        // The storefront amount only detects a changed list price before eligibility reads.
        if (array_key_exists(self::QUOTED_TOTAL, $config) && $config[self::QUOTED_TOTAL] !== (string) PricingRule::units($retail, 2)) {
            throw new \App\Exceptions\DisplayException(self::QUOTE_CHANGED);
        }
        $original = $item->getOriginal('checkout_config') ?? [];
        $identity = $this->identity($item);
        if ($selected->action === 'register' && $item->exists && $item->isDirty('plan_id') && !$item->isDirty(['cart_id', 'product_id'])
            && ($original['domain'] ?? null) === $name) {
            // Save the choice even if only the guarded cart refresh can confirm it.
            $token = $this->eligibility->changeTerm($original['domains_check'] ?? '', $name, $selected, $identity, (int) $item->getOriginal('plan_id')) ?? '';
        } else {
            $token = $this->eligibility->observe($name, $selected, $identity);
        }
        $sameOffer = $item->exists && !$item->isDirty(['cart_id', 'product_id', 'plan_id']) && ($original['domain'] ?? null) === $name;
        if (ComplimentaryAccounts::authorization((int) Auth::id())) { $retail = '0.00'; }
        // Drop arbitrary fields, including transfer codes and client-supplied authority claims.
        $item->checkout_config = ['domain' => $name, 'domains_check' => $token,
            self::PRICE => ($sameOffer ? ($original[self::PRICE] ?? null) : null) ?? json_encode([$retail], JSON_THROW_ON_ERROR)];
    }

    /** One fresh mapping batch per cart pass. A product can have lines with different plans.
     * @param ?Collection $items these lines, or the whole cart. $reload reads their products again. */
    private function mappedLines(?Collection $items = null, bool $reload = false): \Generator
    {
        $items ??= NativeCart::items();
        if ($items->isEmpty()) { return; }
        $products = ($reload ? Product::findOrFail($items->pluck('product_id')->all())
            : $items->map(static fn (CartItem $item): Product => $item->product))->keyBy('id');
        $mappings = $this->native->mappings($products);
        foreach ($items as $item) {
            $item->setRelation('cart', NativeCart::get()); // Core reads it for each line's price and coupon.
            $product = $products[$item->product_id];
            $mapping = $mappings[$product->id];
            if (!$mapping) { continue; }
            if ($plan = $item->plan) {
                $this->native->requirePlan($product, $plan, $mapping['action']);
                $mapping['term'] = $plan->billing_period;
            }
            yield [$item, $mapping, $product];
        }
    }

    /** When the cart page opens: is every line still for sale, from local reads only. The registrar is asked about a name
     * when it joins the cart and again at checkout, so opening a cart never waits for one and spends none of its calls. */
    public function open(): void
    { if ($cart = $this->ownCart()) { self::decide($this->saleLines($cart)); } }

    /** Before native checkout only: every line's price and availability, asked again where the last answer no longer stands.
     * A line refused at any step keeps its reason, the others go on, and decide() ends the check for the whole cart. */
    public function refresh(): void
    {
        if (!$cart = $this->ownCart()) { return; }
        $batch = new CheckoutRefreshBudget; $lines = $this->saleLines($cart); $checks = [];
        $sold = array_filter($lines, static fn ($line) => $line['refused'] === null);
        $quoted = $this->eligibility->quoted(array_map(fn ($line) => [self::token($line['item']), $line['name'], $this->identity($line['item'])], $sold));
        $complimentary = $sold && ComplimentaryAccounts::authorization((int) Auth::id());
        foreach ($sold as $id => $line) {
            try { $checks[$id] = $this->check($line, $quoted[$id] ?? null, $complimentary, $batch); }
            catch (\Throwable $error) { $lines[$id]['refused'] = $error; }
        }
        $outcomes = $this->eligibility->refreshAll($checks, $batch);
        // What was confirmed is kept beside a refusal, so the next click asks only about the rest.
        foreach (array_keys($checks) as $id) {
            try { is_string($outcomes[$id]) ? $this->saveCheck($lines[$id]['item'], $outcomes[$id]) : throw $outcomes[$id]; }
            catch (\Throwable $error) { $lines[$id]['refused'] = $error; }
        }
        self::decide($lines);
    }

    /** The one decision for the cart: it goes on only when no line was refused. */
    private static function decide(array $lines): void
    {
        $refused = array_filter($lines, static fn ($line) => $line['refused'] !== null);
        if ($refused) { throw new CartLinesUnconfirmed(array_column($refused, 'refused', 'name')); }
    }

    /** What CheckoutEligibility::refreshAll() needs to confirm this line. */
    private function check(array $line, ?SaleSelection $quoted, bool $complimentary, CheckoutRefreshBudget $batch): array
    {
        ['item' => $item, 'mapping' => $mapping, 'name' => $name, 'selection' => $selection] = $line; $tld = $mapping['tld'];
        $charge = static function (SaleSelection $selection) use ($item, $complimentary): void {
            if ($complimentary) { self::overrideRetail($item, '0.00'); }
            elseif (isset($selection->catalogue['order_quote'])) { self::overrideRetail($item, $selection->catalogue['retail']); }
        };
        if ($quoted && $quoted->serverId === (int) $tld->server_id && $quoted->fingerprint === $tld->account_fingerprint) {
            try { $this->catalogue()->validate($quoted, name: $name); $selection = $quoted; }
            catch (\DomainException) { /* An expired or changed quote gives way to the price on sale now. */ }
        }
        if ($selection) { $charge($selection); }
        return ['token' => self::token($item), 'name' => $name, 'identity' => $this->identity($item), 'server' => (int) $tld->server_id, 'selection' => $selection,
            'price' => function (?ReadLimiter $limiter) use ($name, $mapping, $tld, $batch, $charge): SaleSelection {
                $selection = $this->catalogue()->checkoutSelection($name, $tld->tld, $mapping['action'], $mapping['term'], null, $batch,
                    (int) $tld->server_id, $tld->account_fingerprint, $limiter);
                $charge($selection); return $selection;
            }];
    }

    private function ownCart(): ?Cart
    {
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Refresh requires an unlocked cart.'); }
        $cart = NativeCart::get();
        return $cart->exists && ($cart->user_id === null || (int) $cart->user_id === (int) Auth::id()) ? $cart : null;
    }

    /** Every domain line with what it buys now, in the same number of reads for any cart whose lines can all be read. A line
     * that can't be sold carries the reason. Lines staff took off sale are removed and reported with CartLinesRemoved before
     * anything is asked, so a later failure can't swallow the notice.
     * @return array<int, array{item: CartItem, name: string, refused: ?\Throwable, mapping?: array, selection?: ?SaleSelection}> by cart line */
    private function saleLines(Cart $cart): array
    {
        $items = NativeCart::items()->keyBy('id')->all(); $removed = [];
        $lines = !$items ? [] : SharedRead::perLine($items, $this->readLines(...));
        foreach ($lines as $id => $line) {
            if ($line instanceof \Throwable) {
                $name = $items[$id]->checkout_config['domain'] ?? null;
                $lines[$id] = ['item' => $items[$id], 'name' => is_string($name) ? $name : '', 'refused' => $line];
            } elseif ($line['closed']) { $removed[$id] = [$line['name'], $line['item']->product_id, $line['item']->plan_id]; }
        }
        $closed = $removed;
        if ($removed) {
            $removed = DB::transaction(function () use ($cart, $removed): array {
                $query = CartItem::where('cart_id', $cart->id)->where(function ($q) use ($removed): void {
                    foreach ($removed as $id => [$name, $product, $plan]) {
                        $q->orWhere(fn ($q) => $q->whereKey($id)->where('product_id', $product)->where('plan_id', $plan));
                    }
                });
                // Lock the matched identities so the single delete and its notice cover exactly those rows.
                $ids = (clone $query)->lockForUpdate()->pluck('id')->all();
                if ($ids) { $query->whereIn('id', $ids)->delete(); }
                return array_map(static fn ($row) => $row[0], array_intersect_key($removed, array_flip($ids)));
            });
        }
        if ($removed) {
            // The native page and checkout read this same memoized cart. Checkout stops; the next click refreshes the rest.
            $cart->setRelation('items', $cart->items->reject(static fn ($item) => isset($removed[$item->id]))->values());
            throw new CartLinesRemoved(array_values($removed));
        }
        // Another tab replaced an off-sale line before the delete. It is no longer the line read here.
        return array_diff_key($lines, $closed);
    }

    /** The domain lines among these. Throws when one of them can't be sold as it is. @param array<int, CartItem> $items */
    private function readLines(array $items): array
    {
        $lines = [];
        foreach ($this->mappedLines(new Collection($items), reload: true) as [$item, $mapping, $product]) {
            $lines[$item->id] = compact('item', 'mapping', 'product') + ['name' => $this->name($item, $mapping), 'refused' => null];
        }
        if (!$lines) { return []; }
        foreach ($this->catalogue()->lines(array_map(static fn ($line) => $line['mapping'], $lines)) as $id => $sale) {
            $lines[$id] += $sale;
            if (!$sale['closed']) { self::requireLine($lines[$id]['item'], $lines[$id]['product'], $lines[$id]['mapping']); }
        }
        return $lines;
    }

    private static function token(CartItem $item): string { return (string) ($item->checkout_config['domains_check'] ?? ''); }

    /** Quiet CAS avoids update hooks and stale-tab overwrites. */
    private function saveCheck(CartItem $item, string $token): void
    {
        $config = $item->checkout_config; $saved = $config['domains_check'] ?? null;
        if ($token === $saved) { return; }
        $line = self::selectedLine($item);
        $item->checkout_config = [...$config, 'domains_check' => $token];
        $updated = (clone $line)->where('checkout_config->domains_check', $saved)->update(['checkout_config->domains_check' => $token]);
        if (!$updated && ($line->first()?->checkout_config['domains_check'] ?? null) !== $token) {
            throw new \DomainException('Cart changed. Try checkout again.');
        }
    }

    /** @return array<int, array{string, string, string}> Domain name, action and retail by cart line. */
    public function offers(bool $restore = false): array
    {
        $offers = $lines = [];
        foreach ($this->mappedLines() as [$item, $mapping]) { $lines[$item->id] = [$item, $mapping, $this->name($item, $mapping)]; }
        // Carts without domain lines never need the catalogue route.
        $complimentary = $restore && $lines && ComplimentaryAccounts::authorization((int) Auth::id());
        $quoted = !$restore || $complimentary ? []
            : $this->eligibility->quoted(array_map(fn ($line) => [self::token($line[0]), $line[2], $this->identity($line[0])], $lines));
        foreach ($lines as $id => [$item, $mapping, $name]) {
            if ($complimentary) {
                self::overrideRetail($item, '0.00');
            } elseif (isset($quoted[$id])) {
                try {
                    $this->catalogue()->validate($quoted[$id], name: $name);
                    self::overrideRetail($item, $quoted[$id]->catalogue['retail']);
                } catch (\DomainException) { /* Checkout rechecks expired or changed local evidence. */ }
            }
            $offers[$id] = [$name, $mapping['action'], RetailLine::decimal($item->plan->prices->where('currency_code', 'USD')->sole()->price)];
        }
        return $offers;
    }

    /** A price change can be known even when the previous payable was never displayed. */
    public function priceReview(array $offers): array
    {
        $cart = NativeCart::get();
        $context = [$cart->currency_code, (int) $cart->coupon_id];
        $changes = $remember = [];
        foreach ($offers as $id => [, , $retail]) {
            $item = $cart->items->firstWhere('id', $id);
            // The saved retail stands until the selection changes. The rest describes an actual cart render.
            $record = json_decode($item->checkout_config[self::PRICE] ?? '[]', true, 8, JSON_THROW_ON_ERROR);
            $amount = RetailLine::decimal($item->price->total * $item->quantity);
            $shown = ($record[1] ?? null) === $context ? $record[2] : null;
            if (isset($record[0]) && $record[0] !== $retail) {
                $changes[$id] = $shown !== $amount ? $shown : null;
            } elseif ($shown === null && $item->price->available) {
                $remember[] = [$item, [$retail, $context, $amount]];
            }
        }
        return [$changes, $remember];
    }

    public function rememberPrice(CartItem $item, array $price): void
    {
        [$currency, $coupon] = $price[1];
        self::selectedLine($item)->where('checkout_config->'.self::PRICE, $item->checkout_config[self::PRICE] ?? null)
            ->whereHas('cart', fn ($cart) => $cart->where('currency_code', $currency)->where('coupon_id', $coupon ?: null))
            ->update(['checkout_config->'.self::PRICE => json_encode($price, JSON_THROW_ON_ERROR)]);
    }

    private static function selectedLine(CartItem $item): \Illuminate\Database\Eloquent\Builder
    {
        return CartItem::whereKey($item->id)->where('cart_id', $item->cart_id)->where('product_id', $item->product_id)
            ->where('plan_id', $item->plan_id)->where('checkout_config->domain', $item->checkout_config['domain']);
    }

    private static function overrideRetail(CartItem $item, string $retail): void
    {
        // Eager-loaded same-plan lines share models. A transient quote applies to one name.
        $plan = clone $item->plan;
        $plan->setRelation('prices', $plan->prices->map(static fn ($price) => clone $price));
        $plan->prices->where('currency_code', 'USD')->sole()->price = $retail;
        $item->setRelation('plan', $plan);
        $item->offsetUnset('price');
    }

    /** The name on each domain line, '' where it has none. A line that can't be read counts too: only a domain product refuses.
     * @return list<string> */
    public function names(): array
    {
        $items = NativeCart::items()->keyBy('id')->all();
        $sold = !$items ? [] : SharedRead::perLine($items, function (array $some): array {
            $lines = [];
            foreach ($this->mappedLines(new Collection($some)) as [$item]) { $lines[$item->id] = true; }
            return $lines;
        });
        return array_values(array_map(static fn (CartItem $item): string => is_string($name = $item->checkout_config['domain'] ?? null) ? $name : '',
            array_intersect_key($items, $sold)));
    }

    /** Local contact schemas for every domain line, including transfers. No availability reads. */
    public function contactLines(): array
    { return $this->contacts(NativeCart::items()); }

    /** contactLines() for drawing the cart, without the lines that can't be read. The customer has to see the page to remove
     * those, and the cart notice names them. Checkout itself needs every line. */
    public function drawnContactLines(): array
    {
        $items = NativeCart::items()->keyBy('id')->all();
        return !$items ? [] : array_filter(SharedRead::perLine($items, fn (array $some) => $this->contacts(new Collection($some))), is_array(...));
    }

    private function contacts(Collection $items): array
    {
        $lines = [];
        foreach ($this->mappedLines($items) as [$item, $mapping]) {
            $tld = $this->catalogue()->contactTld($mapping['tld']);
            $named = $tld->tld === 'us' || in_array($tld->tld, CanonicalName::HTTPS_REQUIRED, true);
            $lines[$item->id] = ['tld'=>$tld, 'action'=>$mapping['action'], 'name'=>$named ? $this->name($item, $mapping) : null];
        }
        return $lines;
    }

    /** The customer reads the reason in their cart, staff on the new order page. */
    private static function refuse(string $customer, string $staff): never
    {
        NativeServiceRefusal::notifyOrder($staff);
        throw new \App\Exceptions\DisplayException($customer);
    }

    /** The staff step for a held customer, linked for staff who can open that page. */
    private static function reviewHold(User $customer): string
    {
        $step = 'Review the hold on the customer page.';
        $allowed = StaffGrants::step($step, Staff::VIEW, 'admin.users.viewAny', 'admin.users.update');
        $url = $allowed === $step ? Facts::url(fn () => UserResource::getUrl('edit', ['record' => $customer])) : null;

        return $url === null ? $allowed : str_replace('customer page', '<a class="fi-link domains-link" href="'.e($url).'">customer page</a>', $step);
    }

    private function admit(Order $order): void
    {
        // Every order reads Domains tables below; none is admitted while an upgrade has an unrecorded step.
        if (!Verification::recorded()) {
            Log::warning(Verification::PAUSED_STAFF);
            self::refuse(Verification::PAUSED, Verification::PAUSED_STAFF);
        }
        try { $holds=AccountMoneyHolds::open(User::findOrFail($order->user_id)); }
        catch (\DomainException $unread) { self::refuse(AccountMoneyHolds::CUSTOMER_UNAVAILABLE, $unread->getMessage()); }
        if($holds){
            $hold=AccountMoneyHolds::shown($holds);
            self::refuse(AccountMoneyHolds::refusal($hold), 'This account is on hold '.e(AccountMoneyHolds::reason($hold)).'. '.self::reviewHold($order->user));
        }
        $page = Livewire::current();
        // The new order page saves its order before its services, so refuse a domain while nothing is saved.
        if ($page instanceof CreateOrder
            && array_filter($this->native->mappings(Product::findMany(array_column($page->data['services'] ?? [], 'product_id'))))) {
            NativeServiceRefusal::notifyOrder('Ask the customer to search for the domain on the site and check out there.');
        }
        // Only the cart checkout orders the cart's domains. Staff, the API and imports order without one.
        if (!$page instanceof \App\Livewire\Cart) { return; }
        $cart = NativeCart::get(); $lines = $selections = $names = $hosting = [];
        // Use the SAME cached native items which checkout just locked; never reload a different batch here.
        foreach ($cart->items as $item) {
            $product = Product::findOrFail($item->product_id);
            if (!$this->native->mapping($product)) {
                if ($product->server_id !== null) { $hosting[] = strtolower(trim((string) ($item->checkout_config['domain'] ?? ''))); }
                continue;
            }
            if (DB::transactionLevel() !== 1 || $this->order || (int) Auth::id() !== (int) $order->user_id
                || ($cart->user_id !== null && (int) $cart->user_id !== (int) $order->user_id) || $order->currency_code !== 'USD') {
                throw new \DomainException('Domain checkout requires its native transaction and owner.');
            }
            $mapping = $this->validate($item, $product);
            $name = $this->name($item, $mapping);
            if (isset($names[$name])) { throw new \DomainException('Duplicate domain cart line.'); } $names[$name] = true;
            $selection = $this->requireCheck((string) ($item->checkout_config['domains_check'] ?? ''), $name, $this->identity($item), $mapping['action']);
            if ($selection->serverId !== (int) $product->server_id || $selection->fingerprint !== $mapping['tld']->account_fingerprint
                || $selection->tld !== $mapping['tld']->tld || $selection->action !== $mapping['action'] || $selection->term !== $mapping['term']) {
                throw new \DomainException('Domain check does not match this product.');
            }
            $complimentary=ComplimentaryAccounts::authorization((int)$order->user_id);
            $retail = $complimentary ? ['total'=>'0.00','tax'=>'0.00','discount'=>'0.00','net'=>'0.00'] : RetailLine::native($item->price);
            if($complimentary && RetailLine::decimal($item->price->total)!=='0.00'){throw new \DomainException('Refresh complimentary checkout.');}
            $selections[] = $selection;
            $lines[] = ['item_id' => $item->id, 'product_id' => $product->id, 'plan_id' => $item->plan_id, 'name' => $name,
                'mapping' => $mapping, 'retail' => $retail, 'complimentary'=>$complimentary,
                'admitted_user_id' => (int) $order->user_id, 'check' => $item->checkout_config['domains_check'], 'identity' => $this->identity($item)];
        }
        if (!$lines) { return; }
        // Native checkout already locked this user before coupons and products.
        NativeUserDeletion::requireOwner((int)$order->user_id);
        // Exactly one call for the whole checkout. Any exception aborts the native outer transaction.
        $offers = $this->catalogue();
        $batch = $offers->admit($selections);
        foreach ($lines as $index => &$line) {
            ['selection' => $selection, 'snapshot' => $snapshot, 'renewal' => $renewal] = $batch[$index];
            $item = $cart->items->firstWhere('id', $line['item_id']);
            $price = $item->plan()->firstOrFail()->prices()->where('currency_code', 'USD')->sole();
            $cached = $item->plan->prices->where('currency_code', 'USD')->sole();
            $listed = $offers->listedRetail($selection);
            if (RetailLine::decimal($price->price) !== $listed || RetailLine::decimal($price->setup_fee) !== '0.00'
                || RetailLine::decimal($cached->price) !== ($line['complimentary']?'0.00':$snapshot->retail) || RetailLine::decimal($cached->setup_fee) !== '0.00') {
                throw new \DomainException('Native list price changed; refresh checkout.');
            }
            $this->requireCheck((string) $item->checkout_config['domains_check'], $line['name'], $this->identity($item), $line['mapping']['action'], true);
            $line['selection'] = $selection;
            $line['hosting'] = in_array($line['name'], $hosting, true);
            $line['snapshot'] = $snapshot;
            $line['renewal_snapshot'] = $renewal;
            $line['contact_tld'] = $offers->contactTld($line['mapping']['tld']);
        } unset($line);
        $this->order = $order; $this->lines = $lines;
    }

    /** Server-only view for prelocking the entire admitted batch before native inserts. */
    public function batch(Order $order): array
    {
        if (!$this->order) { return []; }
        if (DB::transactionLevel() !== 1 || $this->order !== $order) { throw new \DomainException('No current native batch.'); }
        return array_values($this->lines);
    }
    public function recheck(array $line): void
    {
        if (DB::transactionLevel() !== 1 || !$this->order?->exists) { throw new \DomainException('No current native checkout.'); }
        try { $this->requireCheck($line['check'], $line['name'], $line['identity'], $line['mapping']['action'], true); }
        catch (CheckoutCheckExpired $e) { throw new \App\Exceptions\DisplayException($e->getMessage()); }
    }

    private function requireCheck(string $token, string $name, array $identity, string $action, bool $locked = false): SaleSelection
    {
        try { return $this->eligibility->require($token, $name, $identity, $locked); }
        catch (CheckoutCheckExpired $e) {
            if ($action === 'transfer') {
                throw new \App\Exceptions\DisplayException('The transfer check expired. Edit or remove the transfer in your cart, then try checkout again.');
            }
            throw $e;
        }
    }

    /** Binding can consume only this transaction's admitted batch; externally constructed DTOs have no authority. */
    public function take(Service $service): array
    {
        if (DB::transactionLevel() !== 1 || !$this->order?->exists || (int) $service->order_id !== (int) $this->order->id
            || (int) $service->user_id !== (int) $this->order->user_id || $service->currency_code !== 'USD' || (int) $service->quantity !== 1) {
            throw new \DomainException('Domain service has no checkout admission.');
        }
        foreach ($this->lines as $index => $line) {
            if ((int) $line['product_id'] === (int) $service->product_id && (int) $line['plan_id'] === (int) $service->plan_id) {
                unset($this->lines[$index]); return [...$line, 'order_id' => (int) $this->order->id];
            }
        }
        throw new \DomainException('Domain line was not admitted.');
    }

    private function validate(CartItem $item, Product $product): array
    {
        $plan = $item->plan()->firstOrFail(); $mapping = $this->native->mapping($product, $plan);
        if ($product->configOptions()->exists()) { throw new \DomainException(self::LINE_INVALID); }
        self::requireLine($item, $product, $mapping);
        return $mapping;
    }
    /** The rules on the line itself. mappings() already refuses a product with options or upgrades. */
    private static function requireLine(CartItem $item, Product $product, ?array $mapping): void
    {
        if (!$mapping || !$mapping['term'] || (string) $item->quantity !== '1' || !empty($item->config_options)
            || $item->cart?->currency_code !== 'USD' || $product->stock !== null) { throw new \DomainException(self::LINE_INVALID); }
    }
    private function name(CartItem $item, array $mapping): string
    {
        $input = $item->checkout_config['domain'] ?? null;
        if (!is_string($input)) { throw new \DomainException(self::NAME_MISSING); }
        return CanonicalName::parse($input, [$mapping['tld']->tld])['domain'];
    }
    private function identity(CartItem $item): array
    {
        return [(int) $item->cart_id, (int) $item->product_id, (int) $item->plan_id];
    }
}
