<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Installation\Baseline;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Installation\TableSchema;

final class UserDeletionSchema extends TableSchema
{
    public const TABLE='domains_user_deletions';

    protected static function definitions(): array
    {
        return [
            'domains_user_deletions' => static function (Blueprint $t): void {
                if (DB::connection()->getDriverName() === 'sqlite') {
                    $t->bigIncrements('user_id');
                } else {
                    $t->unsignedBigInteger('user_id')->primary();
                }
                $t->dateTime('created_at');
            },
        ];
    }
}
