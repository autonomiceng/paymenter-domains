<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{BusinessSetting, SettingsInventory};

use Paymenter\Extensions\Servers\Domains\Registrars\Contract\PriceSource;

/** The site's one age limit for bulk observations; metadata and order quotes keep independent ages. */
final readonly class CatalogueFreshness
{
    public const KEY = SettingsInventory::PRICE_AGE;
    public const MIN = 24;
    public const MAX = 168;
    public function __construct(public int $hours = SettingsInventory::BUSINESS[self::KEY]['default'])
    { if ($hours < self::MIN || $hours > self::MAX) { throw new \InvalidArgumentException('Enter 24 to 168 hours.'); } }
    public function maxAge(): int { return $this->hours * 3600; }
    public static function current(bool $lock = false): self
    { return self::readable($lock) ?? throw new \DomainException('The saved maximum price age can\'t be read. Edit Registrar prices in Domains > Settings.'); }
    /** Null when the saved limit can't be read, so a review refuses just what needs it. */
    public static function readable(bool $lock = false): ?self
    {
        $hours = BusinessSetting::value(self::KEY, $lock);
        return is_int($hours) && $hours >= self::MIN && $hours <= self::MAX ? new self($hours) : null;
    }
    /** Re-evaluate the saved observation with today's staff policy without redating its source. */
    public function cost(Cost $cost): Cost
    {
        if (!PriceSource::tryFrom($cost->source)?->usesFeedAge()) { return $cost; }
        return new Cost($cost->action, $cost->term, $cost->enabled, $cost->total, $cost->sourceUnit, $cost->source,
            $cost->observedAt, $cost->observedAt->modify('+'.$this->maxAge().' seconds'), $cost->currency, normalized: true);
    }
}
