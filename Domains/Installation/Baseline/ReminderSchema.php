<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Installation\Baseline;

use Illuminate\Database\Schema\Blueprint;
use Paymenter\Extensions\Servers\Domains\Installation\TableSchema;

final class ReminderSchema extends TableSchema
{
    protected static function definitions(): array
    {
        return [
            'domains_obligation_alerts' => static function (Blueprint $t): void {
                $t->id();
                $t->string('alert_key', 64)->unique();
                $t->unsignedBigInteger('domain_id')->index();
                $t->unsignedBigInteger('generation');
                $t->string('code', 40);
                $t->unsignedBigInteger('operation_id')->nullable()->index();
                $t->unsignedBigInteger('first_seen');
                $t->unsignedBigInteger('last_seen');
                $t->unsignedBigInteger('resolved_at')->nullable();
                $t->index(['resolved_at', 'code']);
            },
        ];
    }
}
