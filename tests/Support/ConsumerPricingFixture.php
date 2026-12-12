<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Tests;
require_once __DIR__.'/ConsumerFixtures.php';

use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts, Context, Edit, Intent, OfferState, Pricing, Query};
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Models\{Price, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Services\PriceCatalogue;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;

/** Browser pricing tests share an isolated SQLite file across requests and console processes. No provider driver. */
final class ConsumerPricingFixture
{
    public static function register(\Illuminate\Contracts\Container\Container $app): void
    {
        $registry = new RegistrarRegistry;
        $verifier = new class implements AccountVerifier {
            public function verify(Environment $env, #[\SensitiveParameter] array $credentials): string
            { throw new \LogicException('No provider verification in the pricing fixture.'); }
        };
        foreach (['enom', 'namesilo'] as $key) {
            $registry->register($key, ['token'], $verifier, static fn () => throw new \LogicException('No provider transport in the pricing fixture.'));
        }
        $app->instance(RegistrarRegistry::class, $registry);
    }

    /** CLI-only form setup and publication facts in the runner-created test application. */
    public static function facts(int $tldId, ?array $form = null): array
    {
        if (!app()->runningInConsole() || !app()->environment('testing') || DB::connection()->getDriverName() !== 'sqlite'
            || !is_file(base_path('.domains-fixture.json'))) {
            throw new \DomainException('A disposable pricing fixture application is required.');
        }
        $tld = Tld::findOrFail($tldId);
        $binding = ConsumerFixtures::binding((int) $tld->server_id);
        $ports = CallerPorts::routed() ?? throw new \DomainException('Catalogue fixture required.');
        if ($form !== null) {
            $intent = new Intent(...array_intersect_key(OfferState::decode($tld->catalogue_intent), get_object_vars(new Intent)));
            $rule = ($form['use_default_rule'] ?? false) ? null : ['mode' => $form['pricing_mode'], 'markup' => $form['markup'],
                'round_up' => $form['round_up'], 'fixed' => ['register' => $form['fixed_register'], 'renew' => $form['fixed_renew'], 'transfer' => $form['fixed_transfer']]];
            $ports->apply(Edit::override($binding, $tld->tld, $intent, $rule), $ports->readOffers(new Query($binding, [$tld->tld], 'register'), Context::Staff)[0]->revision);
            $tld->refresh();
        }
        $own = Pricing::own($tld);
        $form = ['use_default_rule' => $own === null, 'pricing_mode' => $own['mode'] ?? null, 'markup' => $own['markup'] ?? null,
            'round_up' => $own['round_up'] ?? null, 'fixed_register' => $own['fixed']['register'] ?? null, 'fixed_renew' => $own['fixed']['renew'] ?? null,
            'fixed_transfer' => $own['fixed']['transfer'] ?? null];
        $prices = Price::where('server_id', $tld->server_id)->where('tld', $tld->tld)->where('account_fingerprint', $binding->fingerprint)
            ->where('currency', 'USD')->orderBy('action')->orderBy('term')->get()->map(static function (Price $price) use ($ports, $binding, $tld): array {
                $retail = $ports->loadBatch([new Query($binding, [$tld->tld], $price->action, (int) $price->term)], Context::Staff)[0][0]->staffRetail();
                return ['action' => $price->action, 'term' => (int) $price->term, 'retail' => $retail === null ? null : PriceCatalogue::retail($retail), 'revision' => (int) $price->revision];
            })->all();
        $native = app(NativeCatalogue::class);
        $product = $native->product($tld, 'register');
        $total = $native->annualPlan($product)->prices()->where('currency_code', 'USD')->sole()->price;
        return ['rule' => $form, 'prices' => $prices, 'native' => PriceCatalogue::retail((string) $total)];
    }
}
