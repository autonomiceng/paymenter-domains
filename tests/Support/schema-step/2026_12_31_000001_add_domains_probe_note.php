<?php
// Test-only schema step after the baseline: one optional column on operations. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Paymenter\Extensions\Servers\Domains\Installation\{ProbeOperationSchema, SchemaChange};

return new class extends SchemaChange {
    public function schemas(): array
    { return [ProbeOperationSchema::class]; }

    protected function apply(): void
    {
        Schema::table('domains_operations', static function (Blueprint $t): void { $t->string('probe_note', 64)->nullable(); });
        // Models a process that stops after its DDL and before Laravel records the step.
        if (getenv('DOMAINS_PROBE_STOP') === '1') { throw new \RuntimeException('Probe step stopped after its DDL.'); }
    }
};
