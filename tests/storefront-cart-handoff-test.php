<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native cart, real parser/transport, synthetic wire only.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/commerce.php';
require __DIR__.'/Support/native-commerce.php';
require __DIR__.'/Support/storefront.php';
require __DIR__.'/Support/enom-wire.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Log, RateLimiter};
use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier, Clock};
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Http\FormKeys;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\StorefrontController;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\ReadAdapter;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Driver;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\CheckoutEligibility;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\{CartAdmission, CartHandoffFailure};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
use function Paymenter\Extensions\Servers\Domains\Registrars\Enom\resetWire;
require dirname(__DIR__).'/Domains/routes/web.php';
extract(commerceFixture(true));
$registry = new RegistrarRegistry;
$registry->register('enom', ['token'], new class implements AccountVerifier {
    public function verify(Environment $environment, #[SensitiveParameter] array $credentials): string { return $credentials['token']; }
}, static fn ($binding, $credentials) => new Driver(new ReadAdapter($binding, $credentials['token'], 'synthetic'), ['com']));
$bindings = new AccountBindings($registry); app()->instance(Clock::class, $clock);
$eligibility = activeFixtureEligibility($bindings, $clock, $offers);
$store = activeFixtureStorefront($offers, $native, $bindings, $eligibility, $clock);
$controller = new StorefrontController($store); storefrontViews();
$admission = activeFixtureAdmission($native, $offers, $eligibility);
$admission->boot();
 config(['domains.enom_test_sends_per_day' => 200, 'domains.enom_test_sends_per_minute' => 100000]);
$logger = new class extends Psr\Log\AbstractLogger {
    public array $warnings = [];
    public function log($level, string|Stringable $message, array $context = []): void {
        if ($level === 'warning') { $this->warnings[] = [$message, $context]; }
    }
};
Log::swap($logger); $user = commerceUser(); $cart = commerceCart($user);
app('request')->cookies->set('cart', $cart->ulid);
$session = app('request')->session();
$request = static function (array $input = []) use ($session, $user): Request {
    $request = Request::create('/domains/order', 'POST', $input, server: ['REMOTE_ADDR' => '192.0.2.32']);
    $request->setLaravelSession($session); $request->setUserResolver(static fn () => $user); return $request;
};
$order = static function (string $name, string $term = '1', int $searches = 0) use ($controller, $request, $user): array {
    RateLimiter::clear('cart-add:user:'.$user->id);
    RateLimiter::clear('domains.search.ip:'.hash('sha256', '192.0.2.32'));
    RateLimiter::clear('domains.search.user:'.$user->id);
    if ($searches) { RateLimiter::increment('domains.search.user:'.$user->id, 60, $searches); }
    $key = FormKeys::issue($request(), 'order:'.$name);
    $req = $request(['domain' => $name, 'action' => 'register', 'term' => $term, 'quoted_total' => '780', '_request_key' => $key]);
    return [$controller->order($req), $req];
};
$reply = static fn ($form) => '<interface-response><Command>Check</Command><ErrCount>0</ErrCount><Done>true</Done>'
    .'<Domains><Domain><Name>'.$form['SLD'].'.'.$form['TLD'].'</Name><RRPCode>210</RRPCode>'
    .'<IsPremium>0</IsPremium><IsPlatinum>0</IsPlatinum><IsEAP>0</IsEAP></Domain></Domains></interface-response>';
$name = 'handoff-placeholder.com';
resetWire(['reply' => $reply]); same('available', $store->check($name)['status'], 'First real parsed Check offers registration');
resetWire(['timeout' => true]); [$response, $used] = $order($name);
same(route('domains.domains.search', ['name' => $name]), $response->getTargetUrl(), 'Failed second Check returns to search');
same(0, $cart->items()->count(), 'No native cart item after failed fresh Check');
same(1, count($GLOBALS['enomWire']['forms']), 'Exactly one physical fresh Check, no automatic retry');
$unconfirmed = 'We couldn’t confirm this name right now. Try again.';
$generic = 'We couldn’t add that name to your cart. Check the latest results below and try again.';
same($unconfirmed, $session->get('domains_notice'), 'An unconfirmed name says so in plain words');
same('eligibility_unconfirmed', end($logger->warnings)[1]['exception_message_key'], 'Fixed key identifies the refusal without raw exception text');
same('eligibility_unconfirmed', end($logger->warnings)[1]['cause'] ?? null, 'Cart logs retain a structured safe cause');
same('cart_handoff', end($logger->warnings)[1]['phase'] ?? null, 'Cart logs identify the failed phase');
try { FormKeys::verify($used, 'order:'.$name); expect(false, 'Failed handoff key cannot replay'); }
catch (Symfony\Component\HttpKernel\Exception\HttpException $error) { same(419, $error->getStatusCode(), 'Retry needs fresh search intent'); }
foreach (['missing_flag', 'wrong_name', 'late_success'] as $mode) {
    // Separate transport cases must outlast the shared failed-check backoff.
    Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::now()->addSeconds(11));
    $clock->instant = $now;
    resetWire(['reply' => static function ($form) use ($reply, $mode, $clock, $now): string {
        if ($mode === 'late_success') { $clock->instant = $now->modify('+10 seconds'); }
        $xml = $reply($form);
        return match ($mode) {
            'missing_flag' => str_replace('<IsEAP>0</IsEAP>', '', $xml),
            'wrong_name' => str_replace($form['SLD'].'.'.$form['TLD'], 'other-placeholder.com', $xml),
            default => $xml,
        };
    }]);
    $order($name);
    same(0, $cart->items()->count(), $mode.' leaves no cart item');
    same('eligibility_unconfirmed', end($logger->warnings)[1]['exception_message_key'], $mode.' uses an allowlisted refusal');
    same($unconfirmed, $session->get('domains_notice'), $mode.' says the name could not be confirmed');
    same(1, count($GLOBALS['enomWire']['forms']), $mode.' has one physical Check');
}
$clock->instant = $now; resetWire(['reply' => $reply]);
Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::now()->addSeconds(11));
$order($name, '01'); same('invalid_action_or_term', end($logger->warnings)[1]['exception_message_key'], 'Bare DomainException is distinguished');
same($generic, $session->get('domains_notice'), 'Other refusals keep the general notice');
same([], $GLOBALS['enomWire']['forms'], 'Invalid term never reads provider');
$product = $native->product($tlds[0], 'register'); // Retained invalid stock bypasses today's guard so the real handoff refusal remains covered.
Illuminate\Support\Facades\DB::table('products')->where('id',$product->id)->update(['stock'=>0]);
$order($name); same('offer_unavailable', end($logger->warnings)[1]['exception_message_key'], 'Withdrawn offer is distinct');
same($generic, $session->get('domains_notice'), 'A withdrawn offer keeps the general notice');
Illuminate\Support\Facades\DB::table('products')->where('id',$product->id)->update(['stock'=>null]);
// A used-up account read budget says to wait a minute, not the general notice: the name had passed its check.
// The real account read budget, with this minute's reads used up, as the installed runtime reads it.
$fillReadBudget = static function (int $used = 60) use ($clock): void {
    app()->instance(\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::class, new \Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime);
    app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class, new \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget($clock));
    foreach (Paymenter\Extensions\Servers\Domains\Models\Account::all() as $account) {
        Illuminate\Support\Facades\DB::table('domains_read_budgets')->updateOrInsert(['server_id' => $account->server_id],
            ['account_fingerprint' => $account->account_fingerprint, 'window_at' => (int) $clock->now()->format('U') * 1000000, 'used' => $used, 'leases' => '[]', 'next_api_at' => 0]);
    }
};
$fillReadBudget();
resetWire(['reply' => $reply]); $session->forget('domains_notice'); $order($name);
same('We couldn’t recheck this name just now. Wait a minute, then try again.', $session->get('domains_notice'), 'A busy read budget says to wait a minute, then try again');
same([0, []], [$cart->items()->count(), $GLOBALS['enomWire']['forms']], 'A busy read budget adds nothing and sends no read');
$fillReadBudget(48);
resetWire(['reply' => $reply]); [$response] = $order($name, searches: 60);
same(route('cart'), $response->getTargetUrl(), 'Add can recheck after both customer and registrar search quotas are full');
same(1, $cart->items()->count(), 'Retry adds exactly one native item');
same(1, count($GLOBALS['enomWire']['forms']), 'Retry makes one independent fresh Check');
$order($name); same('domain_already_in_cart', end($logger->warnings)[1]['exception_message_key'], 'Duplicate cart admission is distinct');

$fillReadBudget();
$searchLimit = 'domains.search.user:'.$user->id;
RateLimiter::clear($searchLimit);
RateLimiter::increment($searchLimit, 60, 60);
$line = $cart->items()->sole();
$plan = $product->plans()->where('billing_period', 3)->sole();
resetWire(['reply' => $reply]);
App\Classes\Cart::add($product, $plan, [], $line->checkout_config, 1, $line->id);
$changed = $line->fresh();
same($plan->id, $changed->plan_id, 'Years change saves the new plan when the search and account read budgets are full');
$selection = $eligibility->require($changed->checkout_config['domains_check'], $name, [(int) $cart->id, (int) $product->id, (int) $plan->id], true);
same(3, $selection->term, 'Years change leaves checkout a valid receipt for the new term');
same([60, []], [RateLimiter::attempts($searchLimit), $GLOBALS['enomWire']['forms']], 'Years change spends neither search quota nor a registrar call');

$clock->instant = $now->modify('+6 minutes');
$fillReadBudget();
App\Classes\Cart::add($product, $line->plan, [], $changed->checkout_config, 1, $line->id);
same($line->plan_id, $line->fresh()->plan_id, 'An expired observation does not block saving Years');
try { $admission->refresh(); expect(false, 'Checkout must recheck expired availability before proceeding'); }
catch (\Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred) { same([], $GLOBALS['enomWire']['forms'], 'Checkout still respects the registrar budget'); }
$fillReadBudget(59);
$admission->refresh();
same(1, count($GLOBALS['enomWire']['forms']), 'Checkout rechecks with the last read of the minute');
Illuminate\Support\Facades\DB::table('domains_read_budgets')->delete();
$clock->instant = $now;

config(['domains.enom_test_sends_per_day' => 0]); resetWire(['reply' => $reply]);
$order('budget-placeholder.com');
same('test_call_limit', end($logger->warnings)[1]['exception_message_key'], 'Native TEST send limit refusal has its own typed key');
same([], $GLOBALS['enomWire']['forms'], 'Native send limit refusal makes zero physical sends');
config(['domains.enom_test_sends_per_day' => 200]);
$secret = 'private-placeholder.com credential-placeholder provider-reference-placeholder';
foreach ([new DomainException($secret), new DomainException('Domain already in cart. '.$secret),
    new RuntimeException('Domain already in cart.'), new class('Domain already in cart.') extends DomainException {},
    new DomainException($secret, previous: new DomainException('Domain already in cart.'))] as $error) {
    same('unclassified', CartHandoffFailure::key($error), 'Unknown text/class/previous cause cannot enter diagnostics');
}
resetWire(['reply'=>static fn()=>'<interface-response><Command>Check</Command><ErrCount>1</ErrCount><Done>true</Done><RRPCode>545</RRPCode></interface-response>']);
same('error',$store->check('registrar-code-placeholder.com')['status'],'Rejected registrar read remains an error');
same('545',end($logger->warnings)[1]['registrar_code']??null,'Real Enom parser code reaches the search log');
// Search keeps typed safe causes; raw messages and nested errors stay private across search and handoff.
$faultStore=new class extends Storefront {
    public Throwable $fault;
    public function __construct() {}
    public function checkAll(array $names,bool $transferOnly=false): array { return array_map(fn()=>$this->fault,$names); }
};
$failureController=new StorefrontController($faultStore);
foreach([new \Paymenter\Extensions\Servers\Domains\Operations\WriteHeld('registrar_read_failed'),new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred($secret),new \Paymenter\Extensions\Servers\Domains\Registration\Checkout\EligibilityUnconfirmed('115')] as $failure){
 $faultStore->fault=$failure;$req=$request(['domain'=>'diagnostic-placeholder.com']);$req->request->set('_request_key',FormKeys::issue($req,'search'));$failureController->check($req);
 $context=end($logger->warnings)[1];same('search',$context['phase'],'Search failure carries its phase');
 $expected=$failure instanceof \Paymenter\Extensions\Servers\Domains\Operations\WriteHeld?'registrar_read_failed':($failure instanceof \Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred?'read_deferred':'eligibility_unconfirmed');
 same($expected,$context['cause'],'Search logs keep structured safe cause');expect(!str_contains(json_encode($context),$secret),'Search logs contain no arbitrary message');
 $checkout=CartHandoffFailure::context($failure,'checkout_check');
 same(['checkout_check',$expected],[$checkout['phase'],$checkout['cause']],'Checkout diagnostics keep the same structured cause');
}
Illuminate\Support\Facades\Event::listen(App\Events\CartItem\Creating::class, static function () use ($secret): never {
    throw new DomainException($secret, previous: new RuntimeException($secret));
});
resetWire(['reply' => $reply]); $order('private-placeholder.com');
same(['Domains cart handoff failed.', ['exception_class' => DomainException::class, 'exception_message_key' => 'unclassified', 'phase'=>'cart_handoff', 'cause'=>'unclassified', 'disposition'=>'refused']], end($logger->warnings), 'Actual catch path withholds raw message and nested cause');
same(1, $cart->items()->count(), 'Unknown failure cannot create a second cart item');
Illuminate\Support\Carbon::setTestNow();
echo "Storefront handoff transport, strict evidence, timing and retry checks passed.\n";
$nativeSuccessful = true;
