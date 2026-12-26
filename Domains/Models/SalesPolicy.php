<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Models;

use Illuminate\Database\Eloquent\Model;

class SalesPolicy extends Model
{
    use InvalidatesStorefront;

    protected $table = 'domains_sales_policies';
    protected $guarded = [];
    protected $hidden = ['account_fingerprint'];
    protected $casts = ['revision' => 'integer', 'server_id' => 'integer', 'register_enabled' => 'boolean', 'transfer_enabled' => 'boolean'];

    protected static function booted(): void
    {
        static::saving(static function (): never { throw new \DomainException('Seller policy requires locked service and advancing revision.'); });
        static::deleting(static function (): never { throw new \DomainException('Sales policies are retained.'); });
    }
}
