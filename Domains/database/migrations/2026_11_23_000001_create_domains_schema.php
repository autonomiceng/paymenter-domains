<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Paymenter\Extensions\Servers\Domains\Installation\{Installer, Registry, Verification};

return new class extends Migration {
    public function up(): void
    {
        if (!Installer::recovering()) {
            throw new \DomainException('Domains schema creation requires the owning installation intent.');
        }
        foreach (Registry::BASELINE_SCHEMAS as $schema) {
            $schema::install();
        }
        // A malformed table fails here, so Laravel leaves this migration pending and a retry after repair recreates it.
        Verification::check(history: [Registry::BASELINE]);
    }

    public function down(): void
    {
        throw new \DomainException('The Domains schema cannot be rolled back because it retains ownership, operations and billing history.');
    }
};
