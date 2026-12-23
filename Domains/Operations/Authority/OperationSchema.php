<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Paymenter\Extensions\Servers\Domains\Installation\{Baseline, TableSchema};

/** Operations, their steps, keyed attempts and append-only evidence. */
final class OperationSchema extends TableSchema
{
    public const STEPS = 'domains_operation_steps';
    public const ATTEMPTS = 'domains_operation_attempts';
    public const EVIDENCE = 'domains_operation_evidence';

    protected static function definitions(): array
    { return Baseline\OperationSchema::definitions(); }
}
