<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Installation;

use Illuminate\Database\Migrations\Migration;

/**
 * One ordered schema step after the baseline. A released step never changes: a later change is a new step.
 * Only the installer runs it, under its lock, once the tables match the recorded history; Laravel records the
 * step only after its postcondition holds.
 */
abstract class SchemaChange extends Migration
{
    /** @return list<class-string<TableSchema>> Classes defining every table this step creates or changes, as it leaves them. */
    abstract public function schemas(): array;

    abstract protected function apply(): void;

    final public function up(): void
    {
        if (!Installer::upgrading()) {
            throw new \DomainException('Domains schema steps run only from the Domains installer. Upload the Domains package again.');
        }
        $this->apply();
        $this->verify();
    }

    /** The postcondition. A step that also converts rows extends this with a check of those rows. */
    protected function verify(): void
    {
        SchemaVerifier::batch(function (): void { foreach ($this->schemas() as $schema) { $schema::verify(); } });
    }

    final public function down(): void
    {
        throw new \DomainException('Domains schema steps cannot be rolled back because they retain ownership, operations and billing history.');
    }
}
