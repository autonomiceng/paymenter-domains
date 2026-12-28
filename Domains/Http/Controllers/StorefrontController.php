<?php
// Adapted from Enom 444f31c Http/Controllers/DomainController.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;
use App\Classes\Cart;
use Paymenter\Extensions\Servers\Domains\Presentation\TermChoice;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\SuggestedEndings;
use Paymenter\Extensions\Servers\Domains\{Money\MoneyDisplay, Catalogue\TermSupport};
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\PolicyEndings;
use Paymenter\Extensions\Servers\Domains\Storefront\{AfterExpiry, Storefront};
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\{CartAdmission, CartHandoffFailure, CartLineRemoving, CartLines};

/** Public search and order pages. Runtime loads their routes, views and the shared native cart admission hooks. */
final class StorefrontController extends Controller
{
    public function __construct(private readonly Storefront $storefront, private readonly ?CartLines $cartLines = null) {}

    private function lines(): CartLines { return $this->cartLines ?? app(CartLines::class); }

    /** The line to replace, with its catalogue price and what the cart asks for it. */
    private function replacement(mixed $id): ?array
    {
        $line = $this->lines()->find($id);
        if (!$line) { return null; }
        $item = Cart::get()->items->firstWhere('id', $line['id']);
        $facts = $this->storefront->termFacts($item->product)['facts'];
        $total = $facts?->totals[$line['term']] ?? null;
        if ($total === null) { return $line; }
        return $line + ['facts' => $facts, 'price' => MoneyDisplay::charge($total, $facts->currency), 'paid' => TermChoice::cartTotal($item, $item->plan)];
    }

    public function search(Request $request)
    {
        $allEndings = $this->storefront->endings();
        $transfersOffered = collect($allEndings)->contains(static fn ($row) => $row['transfer'] !== null);
        $endings = array_values(array_filter($allEndings, static fn ($row) => $row['terms'] !== []));
        $names = array_column($endings, 'tld');
        $raw = $this->string($request->query('name'), 300); $chosen = $this->string($request->query('tld'), 190);
        $first = SuggestedEndings::first($names);
        $preferred = in_array($chosen, $names, true) ? $chosen : $first;
        // Join a bare business name, never the words around a pasted domain.
        $name = str_contains($raw, '.') ? $raw : (preg_replace('/\p{Zs}+/u', '', $raw) ?? $raw);
        $parsed = $request->query->has('name') ? self::parseName($name, allowLabel: true) : ['sld' => null, 'ending' => null, 'error' => null];
        $replace = $this->replacement($request->query('replace'));
        $term = TermSupport::parse($request->query('term'));
        $notice = null;
        // With nothing to offer, or after a failed read, the page says only that and nothing about this TLD.
        if ($names && $parsed['ending'] !== null) {
            if (in_array($parsed['ending'], $names, true)) { $preferred = $parsed['ending']; }
            elseif (($parsed['error'] = self::subdomain($parsed['ending'], $names)) === null) { $notice = '.'.$parsed['ending'].' isn’t available here. We offer '.self::listEndings($names).'.'; }
        } elseif ($names && $chosen !== '' && !in_array($chosen, $names, true) && preg_match('/^[a-z0-9-]{1,63}(\.[a-z0-9-]{1,63})?$/D', $chosen)) {
            // A link that names an ending we do not sell says so above the other endings.
            $notice = '.'.$chosen.' isn’t available here. We offer '.self::listEndings($names).'.';
            if ($parsed['error'] === null && $parsed['sld'] !== null) { $raw = $parsed['sld'].'.'.$chosen; }
        }
        $sld = $parsed['sld']; $error = $parsed['error']; $results = [];
        if ($sld !== null && $error === null && $preferred !== null) {
            foreach (SuggestedEndings::checks($names, $preferred) as $ending) {
                $results[] = ['domain' => $sld.'.'.$ending, 'sld' => $sld, 'tld' => $ending, 'status' => 'idle',
                    'term' => $ending === $parsed['ending'] ? $term : null,
                    'testEnvironment' => collect($endings)->firstWhere('tld', $ending)['testEnvironment']];
            }
        }
        // The field keeps a typed or linked ending other than the first one, so searching again stays on it.
        $query = $sld === null ? $raw : ($preferred === $first ? $sld : $sld.'.'.$preferred);
        return view('domains::search', ['endings' => $endings, 'transfersOffered' => $transfersOffered, 'name' => $raw, 'query' => $query, 'preferred' => $preferred,
            'sld' => $sld, 'error' => $error, 'notice' => $notice, 'results' => $results,
            'replace' => $replace, 'linked' => $chosen !== '', 'guest' => !$request->user(), 'testEnvironment' => $this->storefront->testMode(), 'checkKey' => FormKeys::issue($request, 'search')]);
    }

    public function searchAlias(Request $request)
    {
        return redirect()->route('domains.domains.search', array_filter($request->query(), 'is_string'), 301);
    }

    public function pricing(Request $request)
    {
        $rows = $this->storefront->endings();
        return view('domains::pricing', ['rows' => $rows, 'guest' => !$request->user(), 'testEnvironment' => $this->storefront->testMode(),
            'afterExpiry' => AfterExpiry::read(array_column($rows, 'tld'))]);
    }

    /** One request per search: `names` lists its rows as {domain, term, tile}, in page order. A lone `domain` checks one name. */
    public function check(Request $request)
    {
        FormKeys::verify($request, 'search');
        $list = $request->input('names');
        $rows = $list ?? [['domain' => $request->input('domain'), 'term' => $request->input('term'), 'tile' => $request->boolean('tile')]];
        if (!is_array($rows) || !array_is_list($rows) || !$rows || count($rows) > SuggestedEndings::MOST || array_filter($rows, 'is_array') !== $rows) {
            return response()->json(['status' => 'invalid', 'message' => 'Enter a valid domain name.'], 422);
        }
        $transfer = $request->input('mode') === 'transfer';
        // A name asked a few minutes ago answers from there: no registrar request, so nothing to count.
        $asked = array_map(static fn ($row) => self::canonical($row['domain'] ?? null), $rows);
        // The transfer page does too when a search's link opened it. Every other transfer check asks live.
        $kept = $transfer && !$request->boolean('kept') ? null : $this->storefront->answers($asked);
        $sends = $transfer ? array_map(static fn ($name, $index) => $name !== null && $kept?->holdsTransfer($name) ? null : $index, $asked, array_keys($rows)) : $this->storefront->requests($asked, $kept, array_map(static fn ($row) => empty($row['tile']), $rows));
        if (!is_int($admitted = $this->limit($request, $sends, of: $transfer ? 'transfer' : 'search'))) { return $admitted; }
        $ends = array_map(self::endsAt(...), array_keys($windows = $this->windows($request, $transfer ? 'transfer' : 'search')));
        $replace = $this->replacement($request->input('replace'));
        // A replace page whose line left the cart (removed in another tab) stays in replace mode: order() refuses it
        // with a notice instead of quietly adding a second name.
        if (!$replace && is_string($stale = $request->input('replace')) && preg_match('/^[1-9][0-9]{0,18}$/D', $stale)) {
            $replace = ['id' => (int) $stale, 'name' => null, 'action' => null, 'term' => null];
        }
        $answers = []; $reads = []; $mode = $this->storefront->testMode();
        foreach ($rows as $index => $row) {
            // Names past the search limit are refused in page order, each as a lone search would be.
            if ($index >= $admitted) { $answers[$index] = [$this->refusal($request), 429]; continue; }
            if (($name = $asked[$index]) === null) { $answers[$index] = [['status' => 'invalid', 'message' => 'Enter a valid domain name.'], 422]; continue; }
            // Only the owner gets the domain link. Other customers get the usual reserved-name answer.
            if (($own = $this->owned($request, $name)) !== null) { $answers[$index] = [$this->inAccount($name, $own, $transfer, $mode), 200]; continue; }
            // A name already in the cart needs no registrar read: it is the customer's own line.
            if (($line = $this->lines()->named($name)) !== null) { $answers[$index] = [$this->inCart($name, $line, $transfer, $replace, !empty($row['tile']), $mode), 200]; continue; }
            $reads[$index] = [$name, !empty($row['tile'])];
        }
        // The order keys are issued together in this one request, so the session saves all of them.
        $results = $this->storefront->checkAll($reads, $transfer, $kept);
        $this->giveBack($windows, $ends, $sends, $results);
        $offer = $transfer ? null : self::offer($results, $rows, $replace !== null);
        foreach ($results as $index => $result) {
            $answers[$index] = $this->answer($request, $result, $rows[$index], $replace, $mode, $offer === null ? null : $offer === $index);
        }
        ksort($answers);
        return $list === null ? response()->json(...$answers[0]) : response()->json(['rows' => array_column($answers, 0)]);
    }

    /** A row's name as we keep it, or null when it can't be one. */
    private static function canonical(mixed $input): ?string
    {
        try { return is_string($input) && strlen($input) <= 253 ? CanonicalName::normalize($input) : null; }
        catch (\InvalidArgumentException) { return null; }
    }

    /** The row to offer in place of a typed name that can't be registered. A replaced line can take a transfer, which keeps its own card. */
    private static function offer(array $results, array $rows, bool $replace): ?int
    {
        $typed = null; $available = [];
        foreach ($results as $index => $result) {
            if (!is_array($result)) { continue; }
            if (empty($rows[$index]['tile'])) { $typed = $result['status']; }
            elseif ($result['status'] === 'available') { $available[$index] = $result['tld']; }
        }
        return in_array($typed, ['taken', 'premium', 'held', ...($replace ? [] : ['transferable'])], true) ? SuggestedEndings::instead($available) : null;
    }

    private function inCart(string $name, int $line, bool $transfer, ?array $replace, bool $tile, bool|string $mode): array
    {
        $result = self::row($name, 'in_cart', $transfer);
        // The card shows what the line costs in the cart, tax and coupon included. The replace page compares list prices.
        $current = ($replace['name'] ?? null) === $name;
        $own = $current ? $replace : $this->replacement((string) $line);
        if (isset($own['price'])) {
            $result += ['facts' => $own['facts'], 'term' => $own['term'], 'action' => $own['action'], 'paid' => $current || $own['paid'] === $own['price'] ? null : $own['paid']];
        }
        return ['status' => 'in_cart', 'html' => view('domains::partials.result', ['result' => $result, 'replace' => $replace, 'tile' => $tile, 'testEnvironment' => $mode])->render()];
    }

    /** A result row the customer's own cart or account answers, without a registrar read. */
    private static function row(string $name, string $status, bool $transfer): array
    {
        try { $ending = PolicyEndings::parse($name)['tld']; } catch (\Throwable) { $ending = substr((string) strstr($name, '.'), 1); }
        return ['domain' => $name, 'sld' => substr($name, 0, -strlen($ending) - 1), 'tld' => $ending, 'status' => $status, 'transferPage' => $transfer];
    }

    /** The id of this customer's own domain holding the name, as the domain page reads ownership (OwnedDomains::owned). */
    private function owned(Request $request, string $name): ?int
    {
        $user = $request->user();
        if (!$user) { return null; }
        $id = Domain::where('reservation_name', $name)->where('user_id', $user->id)->nativeOwner($user->id)->value('id');
        return $id === null || !DomainReservations::held($name) ? null : (int) $id;
    }

    private function inAccount(string $name, int $id, bool $transfer, bool|string $mode): array
    {
        $result = [...self::row($name, 'in_account', $transfer), 'url' => route('domains.domains.show', $id)];
        return ['status' => 'in_account', 'html' => view('domains::partials.result', ['result' => $result, 'testEnvironment' => $mode])->render()];
    }

    /**
     * One row's JSON body and status: its result, or the failure check() would have reported for it.
     * $offer: true for the name offered in place of the typed one, false for every other row beside such an offer.
     */
    private function answer(Request $request, array|\Throwable $result, array $row, ?array $replace, bool|string $mode, ?bool $offer): array
    {
        if ($result instanceof \InvalidArgumentException) { return [['status' => 'invalid', 'message' => 'Enter a valid domain name.'], 422]; }
        if ($result instanceof \Throwable) {
            \Illuminate\Support\Facades\Log::warning('Domains search failed.',CartHandoffFailure::context($result,'search'));
            return [['status' => 'error', 'message' => 'Couldn’t check this name.'], 503];
        }
        if (in_array($result['status'], ['available', 'transferable'], true)) {
            $result['key'] = FormKeys::issue($request, 'order:'.$result['domain']);
        }
        // Keep the line's term when offered, or show the shortest available term.
        $term = TermSupport::parse($row['term'] ?? null) ?? ($replace['term'] ?? null);
        if ($term !== null && $result['status'] === 'available') {
            $result['term'] = $result['facts']->pick($term);
            $result['price'] = $result['terms'][$result['term']];
        }
        $tile = !empty($row['tile']);
        // The ending asked for is not sold, or the name is taken: the card holds another name, and its button names it.
        return [['status' => $result['status'], ...($offer ? ['offer' => true] : []), ...(($result['today'] ?? false) ? ['message' => $result['message'], 'ended' => true] : []), 'html' => view('domains::partials.result', ['result' => $result, 'replace' => $replace,
            'testEnvironment' => $mode, 'instead' => $offer || $request->boolean('instead'), 'asked' => $offer === false && !$tile, 'tile' => $tile && !$offer])->render()], 200];
    }

    /** Add to cart without leaving the search: the page's script asks for JSON and says where a refusal is explained. */
    public function order(Request $request)
    {
        $answer = $this->place($request);
        return $request->expectsJson() ? response()->json(['added' => $answer->getTargetUrl() === route('cart'), 'to' => $answer->getTargetUrl()]) : $answer;
    }

    /** Native cart handoff through a neutral POST. No product/account ID in customer URLs or form values. */
    private function place(Request $request): \Illuminate\Http\RedirectResponse
    {
        $input = $request->input('domain');
        abort_unless(is_string($input) && strlen($input) <= 253, 422);
        FormKeys::verify($request, 'order:'.$input);
        if (!is_int($this->limit($request, order: true))) {
            return $this->refused($request, $input, $this->refusal($request, order: true)['message']);
        }
        FormKeys::consume($request, 'order:'.$input);
        $replace = null;
        if ($request->has('replace') && !($replace = $this->lines()->find($request->input('replace')))) {
            return redirect()->route('domains.domains.search', ['name' => $input])->with('domains_notice', 'That cart line changed. Check your cart and try again.');
        }
        try {
            $name = CanonicalName::normalize($input); $action = $request->input('action'); $term = TermSupport::parse($request->input('term'));
            if (!in_array($action, ['register', 'transfer'], true) || $term === null) { throw new \DomainException; }
            $this->add($name, $action, $term, $replace['id'] ?? null, $request->input('quoted_total', ''));
        } catch (\Throwable $e) {
            // The page this returns to asks the registrar again instead of offering the name from a kept answer.
            $this->storefront->forgetAnswer(strtolower($input));
            if ($e instanceof \App\Exceptions\DisplayException) { return $this->refused($request, $input, $e->getMessage()); }
            $key = CartHandoffFailure::key($e);
            \Illuminate\Support\Facades\Log::warning('Domains cart handoff failed.',CartHandoffFailure::context($e,'cart_handoff'));
            $notice = $key === 'eligibility_unconfirmed' ? 'We couldn’t confirm this name right now. Try again.' : 'We couldn’t add that name to your cart. Check the latest results below and try again.';
            return $this->refused($request, $input, $notice);
        }
        return redirect()->route('cart');
    }

    /** Takes a name out of the cart from the search, as the cart's own Remove does. A name that already left it needs nothing. */
    public function remove(Request $request)
    {
        $name = $request->input('domain');
        abort_unless(is_string($name) && strlen($name) <= 253, 422);
        if (($line = $this->lines()->named($name)) !== null) {
            event(new CartLineRemoving($line));
            Cart::remove($line);
        }
        return $request->expectsJson() ? response()->json(['removed' => true]) : redirect()->route('domains.domains.search', ['name' => $name]);
    }

    /** Recheck the chosen replacement term, which may differ from the unchanged cart line. */
    private function refused(Request $request, string $input, string $notice)
    {
        $replace = $this->lines()->find($request->input('replace'));
        $term = $replace || $notice === CartAdmission::QUOTE_CHANGED ? TermSupport::parse($request->input('term')) : null;
        [$page, $query] = !$replace && $request->input('action') === 'transfer' ? ['transfer', []]
            : ['search', array_filter(['replace' => $replace['id'] ?? null, 'term' => $term])];
        return redirect()->route('domains.domains.'.$page, ['name' => $input, ...$query])
            ->with('domains_notice', $notice)->with('domains_refused', true);
    }

    /** A replaced line keeps its cart line id: native Cart updates it in place and admission re-checks it. */
    private function add(string $name, string $action, int $term, ?int $replace, mixed $quotedTotal): int
    {
        $ending=PolicyEndings::parse($name)['tld'];$offer=$this->storefront->offer($ending,$action,$term);
        // Native add trusts the cookie even after login expires or the visitor changes account.
        // Keep the old owner's cart intact; native createCart will issue this visitor a new cookie.
        $cart=\App\Classes\Cart::getOnce();
        if($cart->exists && $cart->user_id!==null && (int)$cart->user_id!==(int)\Illuminate\Support\Facades\Auth::id()){
            request()->cookies->remove('cart');
        }
        // Admission refuses the line when the price the customer was shown has changed.
        $config = ['domain' => $name, CartAdmission::QUOTED_TOTAL => is_string($quotedTotal) ? $quotedTotal : ''];
        return \App\Classes\Cart::add($offer['product'], $offer['plan'], [], $config, 1, $replace);
    }

    /** Registrar requests one visitor may cause in 24 hours: 57 searches of 14 TLDs at Enom, 800 searches at NameSilo. */
    private const DAY = 800;
    private const TOO_MANY = 'Too many searches. Wait a minute, then retry.';
    /**
     * How many names fit, in page order. $sends has the registrar request each goes out in, and each request counts once, null not at all;
     * transfer checks count apart. Leave room for the native cart's ten adds even after a full minute of searches.
     * The day's limit covers both, so one visitor can't use up the search share of a registrar's day (CallConsumer).
     */
    private function limit(Request $request, array $sends = [0], bool $order = false, string $of = 'search'): int|\Illuminate\Http\JsonResponse
    {
        $left = []; $counted = []; $admitted = 0;
        foreach ($windows = $this->windows($request, $of, $order) as $key => [$max]) { $left[$key] = $max - RateLimiter::attempts($key); }
        foreach ($sends as $send) {
            if ($send !== null && !isset($counted[$send]) && count($counted) >= min($left)) { break; }
            if ($send !== null) { $counted[$send] = true; }
            $admitted++;
        }
        if ($admitted === 0) {
            $used = array_keys(array_filter($left, static fn (int $calls): bool => $calls < 1));
            return response()->json($this->refusal($request, $order), 429)
                ->header('Retry-After', (string) max(array_map(RateLimiter::availableIn(...), $used)));
        }
        if ($counted) { foreach ($windows as $key => [, $seconds]) { RateLimiter::increment($key, $seconds, count($counted)); } }
        return $admitted;
    }
    /** What a visitor over a limit reads: the day's end or the minute's. */
    private function refusal(Request $request, bool $order = false): array
    {
        $day = array_slice($this->windows($request, 'search', $order), 1);
        return RateLimiter::tooManyAttempts(array_key_first($day), $day[array_key_first($day)][0])
            ? ['status' => 'error', 'message' => Storefront::LIMIT_REACHED, 'ended' => true] : ['status' => 'busy', 'message' => self::TOO_MANY];
    }
    /** When a counter's window ends, or 0 when it has about ended. */
    private static function endsAt(string $key): int
    { return ($left = RateLimiter::availableIn($key)) > 1 ? now()->getTimestamp() + $left : 0; }
    /** A request that found the registrar busy sent nothing, so it doesn't count: the page asks again by itself. A window that ended meanwhile is left alone. */
    private function giveBack(array $windows, array $ends, array $sends, array $results): void
    {
        $busy = []; $sent = [];
        foreach ($results as $index => $result) {
            if (($send = $sends[$index]) === null) { continue; }
            if (is_array($result) && $result['status'] === 'busy') { $busy[$send] = true; } else { $sent[$send] = true; }
        }
        if ($back = count(array_diff_key($busy, $sent))) {
            foreach (array_keys($windows) as $index => $key) {
                if ($ends[$index] > 0 && self::endsAt($key) === $ends[$index]) { RateLimiter::decrement($key, $windows[$key][1], $back); }
            }
        }
    }
    /** @return array<string, array{int, int}> the visitor's limits by counter: requests and seconds, the minute's first */
    private function windows(Request $request, string $of, bool $order = false): array
    {
        $user = $request->user();
        $ip = (string) $request->ip();
        // One IPv6 visitor holds a whole /64 of addresses.
        $who = $user ? '.user:'.$user->id : '.ip:'.hash('sha256', str_contains($ip, ':') ? IpUtils::anonymize($ip, 0) : $ip);
        $adds = $order ? 10 : 0;
        return ['domains.'.$of.$who => [($user ? 60 : 48) + $adds, 60], 'domains.day'.$who => [self::DAY + $adds, 86400]];
    }
    /** The TLD a search starts on: .com when it is on sale, otherwise the first A to Z. */
    public static function defaultEnding(array $names): ?string
    {
        return in_array('com', $names, true) ? 'com' : ($names[0] ?? null);
    }

    public static function parseName(string $raw, bool $allowLabel = false): array
    {
        $value = trim($raw);
        $value = preg_replace('#\A[a-z][a-z0-9+.-]*://#i', '', $value);
        $value = preg_replace('#[/?\#].*\z#s', '', $value);
        $value = Storefront::typedDomain($value, $allowLabel);
        if ($value === '') {
            return ['sld' => null, 'ending' => null, 'error' => CartAdmission::NAME_MISSING];
        }
        if (preg_match('/[^\x21-\x7e]/', $value)) {
            return ['sld' => null, 'ending' => null, 'error' => preg_match('/\s/', $value)
                ? 'Domain names can’t contain spaces.' : 'Use only letters a–z, numbers and hyphens. International characters aren’t supported.'];
        }
        [$sld, $ending] = array_pad(explode('.', $value, 2), 2, null);
        if (strlen($sld) > 63) {
            return ['sld' => null, 'ending' => null, 'error' => 'The name can be at most 63 characters.'];
        }
        if (!preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $sld) || substr($sld, 2, 2) === '--') {
            return ['sld' => null, 'ending' => null, 'error' => 'Use only letters a–z, numbers and hyphens, without a hyphen at the start or end.'];
        }
        if ($ending !== null && !preg_match('/\A[a-z0-9]+(?:\.[a-z0-9]+)*\z/', $ending)) {
            return ['sld' => $sld, 'ending' => null, 'error' => self::endingMissing($sld)];
        }

        return ['sld' => $sld, 'ending' => $ending, 'error' => null];
    }

    public static function endingMissing(string $sld): string { return 'Enter a domain like '.$sld.'.com.'; }

    /** A name typed with a subdomain of an ending we offer, such as blog.example.com: what to enter instead. */
    public static function subdomain(string $ending, array $names): ?string
    { return self::endsWithAny($ending, $names) ? 'Enter the name without a subdomain, for example '.$ending.'.' : null; }

    private static function endsWithAny(string $ending, array $names): bool
    {
        foreach ($names as $name) {
            if (str_ends_with($ending, '.'.$name)) {
                return true;
            }
        }

        return false;
    }

    public static function listEndings(array $names): string
    {
        return $names ? \Paymenter\Extensions\Servers\Domains\Presentation\TldNames::summary($names) : 'no TLDs yet';
    }

    private function string(mixed $value, int $max): string { return is_string($value) ? trim(substr($value, 0, $max)) : ''; }
}
