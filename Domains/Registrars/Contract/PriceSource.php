<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Contract;

use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, CostUnit};

/** Registrar provenance for catalogue observations and advisory order prices. */
enum PriceSource: string
{
    case EnomAnnual = 'enom_bulk_bucket_1';
    case EnomTwoYearBracket = 'enom_bulk_bucket_2';
    case EnomFiveYearBracket = 'enom_bulk_bucket_5';
    case EnomTenYearBracket = 'enom_bulk_bucket_10';
    case EnomReviewedRenewal = 'enom_renew_annual_total';
    case EnomProductPrice = 'enom_product_price';
    case NameSiloAnnual = 'namesilo_account_annual';

    public function usesFeedAge(): bool { return $this !== self::EnomProductPrice; }

    public function provesAnnualTerms(): bool
    { return $this === self::EnomAnnual || $this === self::NameSiloAnnual; }

    public function acceptsAdvisory(AccountBinding $binding, CostUnit $unit): bool
    {
        return match ($this) {
            self::EnomProductPrice => $binding->registrarKey === 'enom',
            self::NameSiloAnnual => $binding->registrarKey === 'namesilo' && $unit === CostUnit::Annual,
            default => false,
        };
    }
}
