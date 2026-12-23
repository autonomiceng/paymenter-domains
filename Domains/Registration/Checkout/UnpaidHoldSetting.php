<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Checkout;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{BusinessSetting, SettingsInventory};
/** How long an unpaid new domain order keeps its name. A bad saved value falls back to the default. */
final class UnpaidHoldSetting
{
    public const KEY=SettingsInventory::UNPAID_MINUTES;
    public const DEFAULT=SettingsInventory::BUSINESS[self::KEY]['default'];
    public const MIN=5;
    public const MAX=10080;
    public static function minutes(): int
    {
        return filter_var(BusinessSetting::value(self::KEY),FILTER_VALIDATE_INT,['options'=>['min_range'=>self::MIN,'max_range'=>self::MAX]])?:self::DEFAULT;
    }
}
