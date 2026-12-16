<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Installation\Baseline;

use Illuminate\Database\Schema\Blueprint;
use Paymenter\Extensions\Servers\Domains\Installation\TableSchema;

final class PublicQuotaSchema extends TableSchema
{
    public const TABLE = 'domains_public_read_pool';

    protected static function definitions(): array
    {
        return [
            self::TABLE => static function (Blueprint $t): void {
                $t->string('scope', 64)->primary();
                $t->unsignedBigInteger('window_at');
                $t->unsignedInteger('used')->default(0);
                $t->json('active')->nullable();
                $t->string('claim', 64)->nullable();
                $t->unsignedBigInteger('lease_until')->nullable();
                $t->unsignedInteger('failures')->default(0);
                $t->unsignedBigInteger('backoff_until')->default(0);
            },
        ];
    }
}
