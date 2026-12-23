<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Installation\Baseline;

use Illuminate\Database\Schema\Blueprint;
use Paymenter\Extensions\Servers\Domains\Installation\TableSchema;

final class EventSchema extends TableSchema
{
    protected static function definitions(): array
    {
        return ['domains_events' => static function (Blueprint $t): void {
            $t->id();
            $t->dateTime('occurred_at')->nullable();
            $t->string('subject_type',40);
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('kind',64);
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->longText('details')->nullable();
            $t->string('notice_key',64)->nullable()->unique();
            $t->index(['subject_type','subject_id','kind','id']);
            $t->index(['subject_type','subject_id','id']);
            $t->index(['owner_id','id']);
            $t->index(['occurred_at','kind']);
        }];
    }
}
