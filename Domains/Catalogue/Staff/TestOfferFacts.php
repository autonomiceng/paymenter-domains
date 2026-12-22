<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Staff;

use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue, PriceCatalogue};

/** Saved publication facts for one TEST seller. A price here does not imply a saleable offer. */
final class TestOfferFacts
{
    public static function read(Account $account, string $ending): ?array
    {
        $binding = AccountBindings::binding($account);
        $tld = Tld::where('server_id', $binding->serverId)->where('tld', $ending)->first();
        if (!$tld || $tld->tld !== $ending || $tld->registrar_key !== $binding->registrarKey
            || $tld->account_fingerprint !== $binding->fingerprint) { return null; }
        $native = app(NativeCatalogue::class);
        $product = $native->product($tld, 'register');
        $prices = $product ? $native->annualPlan($product)->prices()->where('currency_code', 'USD')->limit(2)->get() : collect();
        $price = $prices->isEmpty() ? null : $prices->sole();
        return ['server_id' => $binding->serverId, 'ending' => $ending, 'tld_id' => (int) $tld->id,
            'revision' => (int) $tld->catalogue_revision, 'has_product' => $product !== null,
            'use_default' => Pricing::own($tld) === null, 'register_fixed' => Pricing::rule($tld)['fixed']['register'] ?? null,
            'native_retail' => $price === null ? null : PriceCatalogue::retail((string) $price->price)];
    }
}
