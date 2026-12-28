<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Storefront\Checkout;

use App\Classes\{Cart as NativeCart, Price};
use App\Helpers\ExtensionHelper;
use App\Livewire\Cart;
use Illuminate\Support\Facades\{Auth, Log};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerFormValidation;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactValidation;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    CheckoutRefreshTimeout, EligibilityUnconfirmed, RegistryInputs,
};
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;

/** Scoped to the native Cart, before its transaction. No native replacement or global request hook. */
final class CartCheckoutRefresh
{
    public static function boot(CartAdmission $admission): void
    {
        Livewire::listen('mount', static function ($component) use ($admission): void {
            if ($component::class !== Cart::class) { return; }
            try {
                $admission->open();
                CartNotice::clearCheck($component);
            } catch (CartLinesRemoved $e) {
                self::removed($component, $e);
            } catch (\Throwable $e) {
                \Livewire\store($component)->set('domains.mount_failure', $e);
                self::unavailable($component, $e, $admission);
            }
        });
        Livewire::listen('hydrate', static function ($component, $memo): void {
            if ($component::class !== Cart::class) { return; }
            $store = \Livewire\store($component);
            $store->set('domains.quote', $memo['domains_quote'] ?? (empty($memo['domains_offers']) ? null : ''));
            CartNotice::restore($component, $memo['domains_check_notice'] ?? null);
        });
        Livewire::listen('call', static function ($component, $method, $params, $context, $returnEarly) use ($admission) {
            if ($component::class !== Cart::class) { return; }
            if (in_array($method, ['applyCoupon', 'removeCoupon', 'updateQuantity', 'removeProduct'], true)) {
                CartNotice::clear($component);
            }
            if ($method === 'removeProduct') {
                $cart=NativeCart::get();
                \Livewire\store($component)->set('domains.removal',['cart'=>(int)$cart->id,'user'=>(int)$cart->user_id,'ids'=>$cart->items()->pluck('id')->all()]);
                return static function () use ($component): void {
                    \Livewire\store($component)->set('domains.removal',null);$component->dispatch('cartUpdated');
                };
            }
            if ($method !== 'checkout') { return; }
            OrderContact::clear();
            if (!Auth::check()) { return; }
            try {
                try { $admission->refresh(); }
                catch (CartLinesRemoved $e) { self::removed($component, $e); $returnEarly(); return; }
                CartNotice::clearCheck($component);
                $store = \Livewire\store($component);
                $store->set('domains.refreshed', true);
                $quote = self::quote($admission->offers());
                $shown = $store->get('domains.quote');
                if ($quote !== $shown || ($quote !== null && $component->total?->total !== self::cartTotal()?->total)) {
                    $store->set('domains.stale_checkout', $quote === null || ($shown !== null && $shown !== ''));
                    $returnEarly();
                    return;
                }
                $lines = $admission->contactLines();
                if ($params === [] && RegistryInputs::usLines($lines)) {
                    $component->notify('This cart can’t collect the details required for .us domains. Remove any .us domains and contact the store to order them.', 'error');
                    $returnEarly();
                    return;
                }
                if ($params === [] && RegistryInputs::httpsLines($lines)) {
                    $component->notify('This cart can’t show the HTTPS requirements. Contact the store to order these domains.', 'error');
                    $returnEarly();
                    return;
                }
                if ($params !== []) { OrderContact::begin(Auth::user(), $params[0] ?? null); }
                foreach ($lines as $item => ['tld'=>$tld, 'action'=>$action]) {
                    OrderContact::capture(Auth::user(), $tld, $action, $item);
                }
            } catch (ContactValidation $e) {
                // A malformed form fails before any domain is read and names no field. The notice below covers it.
                foreach (isset($tld) ? OwnerFormValidation::contact($e)->messages('', [], $tld->registrar_key) : [] as $field => $message) {
                    $component->addError($field, $message);
                }
                // The contact form focuses the field and shows its correction. Themes without it need directions to Account.
                if ($params === [] && !str_starts_with($e->fields[0] ?? '', 'us.')) {
                    $component->notify('Check your '.implode(', ', $e->labels()).' in Account. Save your details, then return to the cart and try checkout again.', 'error');
                } elseif (in_array('contact', $e->fields, true)) {
                    $component->notify('Reload the cart and check your domain contact details.', 'error');
                }
                OrderContact::clear(); $returnEarly();
            } catch (\Throwable $e) { OrderContact::clear(); self::unavailable($component, $e, $admission); $returnEarly(); }
        });
        // The native deletion commits before gateway recalculation. A failure there still changes the header,
        // so log it and finish this response: a failed response would drop the badge update with it.
        Livewire::listen('exception',static function($component,$error,$stopPropagation):void {
            if($component::class!==Cart::class){return;}
            AccountPageReads::end();
            $before=\Livewire\store($component)->get('domains.removal');
            \Livewire\store($component)->set('domains.removal',null);
            if(!is_array($before)){return;}
            try{
                $cart=NativeCart::get();
                if((int)$cart->id!==$before['cart']||(int)$cart->user_id!==$before['user']){return;}
                $now=$cart->items()->pluck('id')->all();
                if(!array_diff($before['ids'],$now)){return;}
                // The native reload starts from an empty line list, so a failed reload looks like a smaller cart.
                // Recover only a gateway lookup failure after the lines reloaded; keep any other error.
                $loaded=array_map('intval',NativeCart::items()->modelKeys());$now=array_map('intval',$now);sort($loaded);sort($now);
                if($loaded!==$now||!self::gatewayLookup($error)){return;}
                // Cart checkout never reads the gateway list; the next mount or checkout recalculates it.
                $component->total=self::cartTotal();
            }catch(\Throwable){return;/* Keep the original native exception; no deletion or checkout retry. */}
            // The removeProduct call closure then dispatches cartUpdated once, as after a clean removal.
            \Illuminate\Support\Facades\Log::warning('Domains cart recalculation failed after removal.', ['exception_class' => $error::class]);
            $stopPropagation();
        });
        // Themes without the notice include keep the toast, with the same words.
        Livewire::listen('render', static function ($component, $view) use ($admission) {
            if ($component::class !== Cart::class) { return null; }
            $store = \Livewire\store($component);
            $before = $store->get('domains.quote');
            $quote = null;
            $remember = [];
            self::settle($component, $admission);
            try {
                $offers = $admission->offers(restore: !$store->get('domains.refreshed'));
                $quote = self::quote($offers);
                [$changes, $remember] = $admission->priceReview($offers);
                self::review($component, $changes);
                if ($quote !== null || $before !== null) {
                    $total = self::cartTotal();
                    if ($total?->total !== $component->total?->total || ($before !== null && $before !== $quote)) {
                        self::show($component, $total);
                    }
                }
            } catch (\Throwable $e) {
                $quote = null;
                if (CartNotice::get($component) === null) { self::unavailable($component, $e, $admission); }
                else { Log::warning('Domains cart recalculation failed.', CartHandoffFailure::context($e, 'checkout_check')); }
            }
            // An unpriced page must not match a priced quote or an ordinary hosting-only cart.
            if (CartNotice::priceMissing($component)) {
                $quote = '';
                $remember = [];
            }
            // Render listeners run after Livewire copies the component properties into the view.
            $view->with('total', $component->total);
            // Each line of the page reads its own terms and ending; they are read together once, for this draw only.
            AccountPageReads::begin();
            try { app(Storefront::class)->shareTerms(NativeCart::items()->map->product->unique('id'), array_column($offers ?? [], 0)); }
            catch (\Throwable) { /* Each line then reads its own. */ }
            return static function ($html) use ($component, $store, $admission, $quote, $remember, $before) {
                AccountPageReads::end();
                $store->set('domains.quote', $quote);
                foreach ($remember as [$item, $price]) {
                    try { $admission->rememberPrice($item, $price); }
                    catch (\Throwable $e) { Log::warning('Domains cart price history could not be saved.', CartHandoffFailure::context($e, 'checkout_check')); }
                }
                $notice = CartNotice::get($component);
                if ($notice && ($notice['type'] !== 'info' || $before !== $quote)
                    && !preg_match('/<[a-z][^>]*\s'.CartNotice::MARKER.'(?=[\s=>])/i', $html)) {
                    // The stock theme uses its normal color for success and red for every other type.
                    $component->notify($notice['toast'], $notice['type'] === 'info' ? 'success' : $notice['type']);
                }
                return $html;
            };
        });
        Livewire::listen('dehydrate', static function ($component, $context): void {
            if ($component::class !== Cart::class) { return; }
            $store = \Livewire\store($component);
            $context->addMemo('domains_quote', $store->get('domains.quote'));
            $context->addMemo('domains_check_notice', $store->get('domains.check_notice'));
            OrderContact::clear();
        });
    }

    private static function removed(Cart $component, CartLinesRemoved $removed): void
    {
        try { self::show($component, self::cartTotal()); }
        catch (\Throwable $error) {
            \Illuminate\Support\Facades\Log::warning('Domains cart recalculation failed after removal.', ['exception_class' => $error::class]);
        }
        $component->dispatch('cartUpdated');
        // The check stopped at the removal, so the other names still wait for their price.
        CartNotice::clear($component);
        CartNotice::set($component, 'Domain removed', $removed->getMessage(), $removed->getMessage(), 'warning', $removed->names);
    }

    private static function gatewayLookup(\Throwable $error): bool
    {
        foreach ($error->getTrace() as $frame) {
            if (($frame['class'] ?? null) === ExtensionHelper::class && ($frame['function'] ?? null) === 'getCheckoutGateways') { return true; }
        }
        return false;
    }

    private static function review(Cart $component, array $changes): void
    {
        $store = \Livewire\store($component);
        $failure = $store->get('domains.mount_failure');
        if ($failure instanceof \App\Exceptions\DisplayException) { return; }
        if ($changes !== [] || $store->get('domains.stale_checkout')) {
            if ($failure) { CartNotice::clearCheck($component); }
            $removal = CartNotice::review($component);
            $text = ($removal ? $removal['text'].' ' : '').'Review the total, then check out again.';
            CartNotice::set($component, 'Your cart changed', $text, 'Your cart changed. '.$text,
                'warning', $removal['names'] ?? [], array_filter($changes, static fn ($amount) => $amount !== null));
        }
    }

    private static function quote(array $offers): ?string
    {
        if ($offers === []) { return null; }
        $cart = NativeCart::get();
        $lines = [];
        foreach ($cart->items as $item) {
            $lines[$item->id] = [(int) $item->product_id, (int) $item->plan_id, $item->config_options, (int) $item->quantity,
                $offers[$item->id] ?? null, $item->price->available ? (int) round($item->price->total * $item->quantity * 100) : null];
        }
        ksort($lines);
        return hash('sha256', json_encode([$cart->ulid, $cart->currency_code, (int) $cart->coupon_id, $lines], JSON_THROW_ON_ERROR));
    }

    private static function cartTotal(): ?Price
    {
        return NativeCart::items()->isEmpty() ? null
            : new Price(['price' => NativeCart::items()->sum(fn ($item) => $item->price->total * $item->quantity), 'currency' => NativeCart::get()->currency]);
    }

    /** Native updateTotal() is private; mirror it so the page shows what the next click buys. */
    private static function show(Cart $component, ?Price $total): void
    {
        $component->total = $total;
        $component->gateways = $total ? ExtensionHelper::getCheckoutGateways($total->total, $total->currency->code, 'cart', NativeCart::items()) : [];
        if (!in_array($component->gateway, array_column($component->gateways, 'id'))) { $component->gateway = $component->gateways[0]['id'] ?? null; }
    }

    private static function unavailable(Cart $component, \Throwable $e, CartAdmission $admission): void
    {
        $refused = $e instanceof CartLinesUnconfirmed ? $e->refused : null;
        foreach ($refused ?? [$e] as $error) { Log::warning('Domains checkout check unavailable.', CartHandoffFailure::context($error,'checkout_check')); }
        if ($e instanceof \App\Exceptions\DisplayException) { $component->notify($e->getMessage(), 'error'); return; }
        // The cart's own notice, so the reason stays above the lines; Checkout runs this check again before any payment.
        // It names every domain that isn't confirmed, or all of them when the check failed before it reached any.
        $reasons = $refused ? array_map(self::reason(...), $refused) : array_fill_keys(self::saleNames($admission) ?: [''], self::reason($e));
        self::refuse($component, $reasons);
    }

    /** The cart can change while names in it wait for a price. Those it still sells stay refused until a check confirms
     * them. A hosting line can keep the name of a domain line that left. */
    private static function settle(Cart $component, CartAdmission $admission): void
    {
        $reasons = CartNotice::waiting($component);
        if (!$reasons || ($names = self::saleNames($admission)) === null) { return; }
        // A reason without a name stands for a line that couldn't be read. It goes when no domain line is left.
        $left = $names ? array_intersect_key($reasons, array_fill_keys([...$names, ''], true)) : [];
        if (!$left) { CartNotice::clearCheck($component); }
        elseif (count($left) < count($reasons)) { self::refuse($component, $left); }
    }

    /** @param non-empty-array<string, string> $reasons by domain name */
    private static function refuse(Cart $component, array $reasons): void
    {
        $names = self::named($reasons); $unpriced = array_intersect($reasons, ['price', 'today']) !== [];
        // A taken name needs a change and several names have several causes, so the title says only what they share.
        $paused = in_array('taken', $reasons, true) || count($names) > 1;
        $text = self::refusal($reasons, $paused);
        if ($paused || $unpriced) {
            $title = $paused ? self::PAUSED_TITLE : CartNotice::MISSING_PRICE;
            CartNotice::set($component, $title, $text, $title.'. '.$text, 'error', $names, unpriced: $unpriced, reasons: $reasons);
        } else { CartNotice::set($component, self::UNCHECKED_TITLE, $text, $text, 'error', $names, reasons: $reasons); }
    }

    private static function reason(\Throwable $e): string
    {
        return match (true) {
            $e instanceof ReadDeferred => $e->today() ? 'today' : 'price',
            $e instanceof CheckoutRefreshTimeout => 'price',
            $e instanceof EligibilityUnconfirmed => $e->taken ? 'taken' : 'registrar',
            default => 'store',
        };
    }

    /** Lists every refused name. A reason gets its own sentence only where it changes what the customer does; the names
     * that may pass shortly share one. @param non-empty-array<string, string> $reasons by domain name, '' for a line without one
     * @param bool $paused the title already says that checkout is paused */
    private static function refusal(array $reasons, bool $paused): string
    {
        $text = [];
        if ($taken = array_intersect($reasons, ['taken'])) {
            $names = self::named($taken);
            $text[] = self::listed($names).(count($names) > 1 ? ' are already registered. Replace them or remove them from your cart.'
                : ' is already registered. Replace it or remove it from your cart.');
        }
        if ($today = array_intersect($reasons, ['today'])) {
            $text[] = rtrim(Storefront::LIMIT_REACHED, '.').' or remove '.self::listed(self::named($today)).' from your cart.';
        }
        if ($rest = array_diff($reasons, ['taken', 'today'])) {
            $names = self::named($rest); $only = count(array_unique($rest)) === 1 ? reset($rest) : null;
            $text[] = $only === 'price'
                ? 'We could not get the price for '.($names ? implode(', ', $names) : 'your domain').'. Try again shortly. You can also remove '
                    .(count($names) > 1 ? 'them' : 'it').' from your cart.'
                : self::unchecked($names, $only === 'registrar', $paused);
        }
        return implode(' ', $text);
    }

    /** @return list<string> */
    private static function named(array $reasons): array
    { return array_values(array_filter(array_map(strval(...), array_keys($reasons)), static fn (string $name) => $name !== '')); }

    private static function listed(array $names): string
    {
        $last = array_pop($names);
        return $last === null ? 'your domain' : ($names === [] ? $last : implode(', ', $names).' and '.$last);
    }

    public const UNCHECKED_TITLE = 'We couldn’t confirm your domain';
    public const PAUSED_TITLE = 'Checkout paused';
    /** Why checkout waits and what the customer can do, naming each domain line. $paused: the title says that it waits. */
    public static function unchecked(array $names, bool $registrar = true, bool $paused = false): string
    {
        $list = self::listed($names);
        return ($registrar ? 'We couldn’t confirm the price and term for '.$list.' with the registrar' : 'Ordering is temporarily unavailable for '.$list)
            .($paused ? '' : ', so checkout is paused').'. Try again in a few minutes, or remove'
            .(count($names) > 1 ? ' them from your cart.' : ' it from your cart.');
    }

    /** @return ?list<string> null when the cart can't be read */
    private static function saleNames(CartAdmission $admission): ?array
    {
        try { return $admission->names(); }
        catch (\Throwable) { return null; }
    }

}
