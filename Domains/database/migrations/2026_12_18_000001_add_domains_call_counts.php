<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Paymenter\Extensions\Servers\Domains\Installation\{CallCountSchema, SchemaChange};

return new class extends SchemaChange {
    public function schemas(): array { return [CallCountSchema::class]; }

    protected function apply(): void
    {
        if (!Schema::hasColumn(CallCountSchema::TABLE, 'call_counts')) {
            Schema::table(CallCountSchema::TABLE, static function (Blueprint $table): void {
                $table->text('call_counts')->nullable();
            });
        }
    }
};
