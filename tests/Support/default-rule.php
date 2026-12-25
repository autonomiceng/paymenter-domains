<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Paymenter\Extensions\Servers\Domains\Catalogue\CatalogueActivation;
use Paymenter\Extensions\Servers\Domains\Storefront\StorefrontCatalogueCache;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{PricingRule, PricingRules};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\BusinessSetting;

/** Fixture save of Default pricing. The staff writer owns the real one, with review, audit and account by account publish. */
function saveDefaultRule(array $rule, ?\Closure $republish = null): array
{
    Illuminate\Support\Facades\DB::transaction(static function () use ($rule): void {
        CatalogueActivation::active(CatalogueActivation::generation());
        BusinessSetting::saveLocked(PricingRules::KEY, PricingRule::validate($rule));
        StorefrontCatalogueCache::invalidateAfterCommit();
    });
    $summary = ['published' => 0, 'failed' => []];
    foreach ($republish ? Paymenter\Extensions\Servers\Domains\Models\Tld::orderBy('id')->get()->reject(\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing::hasOwn(...)) : [] as $tld) {
        try { $republish($tld); $summary['published']++; } catch (\Throwable) { $summary['failed'][] = '.'.$tld->tld; }
    }
    return $summary;
}
