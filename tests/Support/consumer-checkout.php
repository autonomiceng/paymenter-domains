<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Tests;

use App\Jobs\Server\CreateJob;
use App\Models\{CartItem, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\InvoiceBinding;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;

trait ConsumerCheckout
{
    /** The consumer boots native HTTP first. Keep the same admission and clock through checkout. */
    public static function startCartCheckout(): array
    {
        self::requireSyntheticRun();
        require_once __DIR__.'/commerce.php';
        require_once __DIR__.'/native-commerce.php';
        $fixture = \commerceFixture(true);
        ['bindings'=>$bindings, 'clock'=>$clock, 'offers'=>$offers, 'native'=>$native, 'tlds'=>$tlds] = $fixture;
        $eligibility = \activeFixtureEligibility($bindings, $clock, $offers);
        $admission = \activeFixtureAdmission($native, $offers, $eligibility);
        $admission->boot();
        app()->instance(Storefront::class, \activeFixtureStorefront($offers, $native, $bindings, $eligibility, $clock));
        app()->instance(CartAdmission::class, $admission);
        app()->instance('domains.fixture.cart', $fixture + compact('eligibility', 'admission'));
        return ['server_id'=>(int)$tlds[0]->server_id, 'product_id'=>(int)$native->product($tlds[0], 'register')->id];
    }

    /** How many reads the fake registrar has answered in this process. */
    public static function registrarReads(): int { return count(FakeRegistrar::$readClaims); }

    /** The counter belongs to the same reader used by cart admission. */
    public static function cartReads(?bool $available = null, int $advanceMinutes = 0): int
    {
        self::requireSyntheticRun();
        ['reads'=>$reads, 'clock'=>$clock] = app('domains.fixture.cart');
        if ($available !== null) { $reads->available = $available; }
        if ($advanceMinutes) { $clock->instant = $clock->now()->modify("+$advanceMinutes minutes"); }
        return $reads->calls;
    }

    public static function cartLineEligible(int $lineId, string $name): bool
    {
        self::requireSyntheticRun();
        $line = CartItem::findOrFail($lineId);
        try {
            app('domains.fixture.cart')['eligibility']->require($line->checkout_config['domains_check'] ?? '', $name,
                [(int)$line->cart_id, (int)$line->product_id, (int)$line->plan_id]);
            return true;
        } catch (\DomainException) { return false; }
    }

    public static function enableCartBilling(): void
    {
        self::requireSyntheticRun();
        ['admission'=>$admission, 'native'=>$native, 'clock'=>$clock] = app('domains.fixture.cart');
        app()->instance(InvoiceBinding::class, new InvoiceBinding($admission, $native, $clock));
        app()->offsetUnset(RuntimePorts::class);
        Runtime::register();
        app(Runtime::class)->boot();
    }

    public static function establishedCartOwner(int $userId): void
    {
        self::requireSyntheticRun();
        \commerceEstablishedOwner(User::findOrFail($userId), app('domains.fixture.cart')['clock']->now());
    }

    /** Preserve order and every unknown job so consumers can compare the exact queue delta. */
    public static function queuedCheckoutRequests(): array
    {
        self::requireSyntheticRun();
        return DB::table('jobs')->orderBy('id')->pluck('payload')->map(static function (string $payload): string {
            $job = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
            if ($job['displayName'] === CreateJob::class) { return 'native-create'; }
            if ($job['displayName'] === RunOperation::class) {
                $command = unserialize($job['data']['command'], ['allowed_classes'=>[RunOperation::class]]);
                if ($command instanceof RunOperation) { return 'request:'.$command->operationId; }
            }
            return 'unknown';
        })->all();
    }
}
