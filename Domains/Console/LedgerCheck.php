<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Console;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;

/**
 * Finds registrar request rows that the writer never makes but the tables accept, as a damaged restore or a manual edit
 * can leave them. It only reads, and a finding says nothing about whether the request was sent.
 */
final class LedgerCheck extends \Illuminate\Console\Command
{
    /** Requests named for each finding without --all. The count is always complete. */
    private const NAMED = 20;
    private const BATCH = 500;
    protected $signature = 'domains:ledger-check {--all : Name every request found, not only the first 20 of each finding}';
    protected $description = 'Count registrar request records that contradict each other, without changing them';

    public function handle(): int
    {
        $total = 0;
        foreach (self::findings() as $what => [$rows, $operation, $label]) {
            $total += $count = (clone $rows)->count();
            $this->line("$what: $count");
            if ($count) { $this->name($rows, $operation, $label); }
            if ($count && $rows->whereNull($operation)->exists()) { $this->line('  Some of these have lost the step that names their request.'); }
        }
        // Only a run that read everything gets here. Any error exits nonzero too, without this line.
        $this->line("Ledger check finished. Records found: $total. Nothing was changed.");
        if ($total) { $this->line('Keep processing paused. Recover any missing rows from the backup that matches this restore and run this check again. Then check every request it still names before sending anything for it.'); }
        return $total ? self::FAILURE : self::SUCCESS;
    }

    /** Prints as it reads, so a badly damaged restore cannot run out of memory first. */
    private function name(Builder $rows, string $operation, string $label): void
    {
        $all = $this->option('all'); $after = 0;
        do {
            $ids = (clone $rows)->where($operation, '>', $after)->distinct()->orderBy($operation)->limit($all ? self::BATCH : self::NAMED + 1)->pluck($operation);
            if ($ids->isNotEmpty()) { $this->line("  $label: ".($all ? $ids : $ids->take(self::NAMED))->implode(', ')); }
            $after = $ids->last();
        } while ($all && $ids->count() === self::BATCH);
        if (!$all && $ids->count() > self::NAMED) { $this->line('  There are more requests. Name them with --all.'); }
    }

    /** @return array<string,array{Builder,string,string}> the rows of each finding, the column that names their request and the words before those numbers */
    private static function findings(): array
    {
        // Staff pages cannot open a request that is gone or has no domain.
        $open = 'Requests'; $lost = 'Request numbers to look up in the backup';
        return [
            'Evidence whose attempt cannot be linked to its request' => [DB::table(OperationSchema::EVIDENCE.' as e')->whereNotNull('e.attempt_id')
                ->whereNotExists(static fn (Builder $q) => $q->from(OperationSchema::ATTEMPTS.' as a')->join(OperationSchema::STEPS.' as s', 's.id', '=', 'a.step_id')
                    ->whereColumn('a.id', 'e.attempt_id')->whereColumn('s.operation_id', 'e.operation_id')), 'e.operation_id', $open],
            // The readers refuse a pointer to any other attempt (OperationAttempts::latest).
            'Steps whose current attempt is gone or not their latest' => [DB::table(OperationSchema::STEPS.' as s')->whereNotNull('s.current_attempt_id')
                ->whereNotExists(static fn (Builder $q) => $q->from(OperationSchema::ATTEMPTS.' as a')->whereColumn('a.id', 's.current_attempt_id')->whereColumn('a.step_id', 's.id')
                    ->whereNotExists(static fn (Builder $later) => $later->from(OperationSchema::ATTEMPTS.' as h')->whereColumn('h.step_id', 's.id')
                        ->whereColumn('h.ordinal', '>', 'a.ordinal'))), 's.operation_id', $open],
            // OperationWriter::seal writes these six with the seal time.
            'Attempts that lost their step, or are sealed without all their terms' => [DB::table(OperationSchema::ATTEMPTS.' as a')->leftJoin(OperationSchema::STEPS.' as s', 's.id', '=', 'a.step_id')
                ->where(static fn (Builder $q) => $q->whereNull('s.id')->orWhere(static fn (Builder $sealed) => $sealed->whereNotNull('a.sealed_at')
                    ->whereAny(['a.operation_revision', 'a.request_digest', 'a.dispatch_until', 'a.authorized_amount', 'a.authorized_currency', 'a.mode'], null))), 's.operation_id', $open],
            // A restore without foreign key checks can lose a parent and keep its rows. The row still holds the lost request's number.
            'Steps whose request is gone' => [self::orphans(OperationSchema::STEPS, 'operation_id', 'domains_operations'), 'c.operation_id', $lost],
            'Evidence whose request is gone' => [self::orphans(OperationSchema::EVIDENCE, 'operation_id', 'domains_operations'), 'c.operation_id', $lost],
            // No foreign key guards this one, and the shop never deletes a domain.
            'Requests whose domain is gone' => [self::orphans('domains_operations', 'domain_id', 'domains_domains'), 'c.id', $lost],
        ];
    }

    private static function orphans(string $child, string $column, string $parent): Builder
    { return DB::table($child.' as c')->whereNotExists(static fn (Builder $q) => $q->from($parent.' as p')->whereColumn('p.id', 'c.'.$column)); }
}
