<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

namespace Paymenter\Extensions\Servers\Domains\Installation;

use Illuminate\Database\Schema\Blueprint;

/** Daily registrar ledger after the call-count migration. */
class CallCountSchema extends Baseline\EnomLiveCallSchema
{
    protected static function definitions(): array
    {
        $baseline = parent::definitions()[self::TABLE];
        return [self::TABLE => static function (Blueprint $table) use ($baseline): void {
            $baseline($table);
            $table->text('call_counts')->nullable();
        }];
    }
}
