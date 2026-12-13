<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\{Casts\Attribute, Model};

class Price extends Model
{
    use InvalidatesStorefront, HasAccountBinding;

    protected $table = 'domains_prices';
    protected $guarded = [];
    protected $hidden = ['cost_enabled', 'cost_source_unit', 'account_fingerprint', 'wholesale', 'source'];
    protected $casts = ['wholesale' => 'decimal:8', 'revision' => 'integer', 'term' => 'integer'];

    protected function observedAt(): Attribute { return self::priceTime(); }
    protected function freshUntil(): Attribute { return self::priceTime(); }
    private static function priceTime()
    {
        $utc = static fn ($value) => $value === null ? null : CarbonImmutable::parse($value, 'UTC')->utc();
        return Attribute::make(get: $utc, set: static fn ($value) => $utc($value)?->toDateTimeString())->withoutObjectCaching();
    }

    protected static function booted(): void
    {
        static::updating(static function (self $price): void {
            if ($price->isDirty(['tld', 'action', 'term', 'currency'])
                || ($price->isDirty() && $price->revision <= (int) $price->getOriginal('revision'))) {
                throw new \DomainException('Price identity is retained and revisions must advance.');
            }
        });
        static::deleting(static function (): never { throw new \DomainException('Current price identities are retained.'); });
    }
}
