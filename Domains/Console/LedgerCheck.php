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
    protected $signature = 'domains:ledger-check {--all : Name every request found, not only the first 20 of each finding}';
    protected $description = 'Count registrar request records that contradict each other, without changing them';

    public function handle(): int
    {
        $total = 0;
        foreach (self::findings() as $what => [$rows, $operation]) {
            $total += $count = (clone $rows)->count();
            $named = $count ? (clone $rows)->whereNotNull($operation)->distinct()->orderBy($operation)
                ->when(!$this->option('all'), static fn (Builder $q) => $q->limit(self::NAMED + 1))->pluck($operation) : collect();
            $shown = $this->option('all') ? $named : $named->take(self::NAMED);
            $this->line("$what: $count".($shown->isEmpty() ? '' : '. Requests: '.$shown->implode(', ')).($named->count() > $shown->count() ? ' and more, see --all' : ''));
            if ($count && $rows->whereNull($operation)->exists()) { $this->line('  Some of these have lost the step that names their request.'); }
        }
        // Only a run that read everything gets here. Any error exits nonzero too, without this line.
        $this->line("Ledger check finished. Records found: $total. Nothing was changed.");
        if ($total) { $this->line('Keep processing paused and check every one of these requests before sending anything for it.'); }
        return $total ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<string,array{Builder,string}> the rows of each finding and the column that names their request */
    private static function findings(): array
    {
        return [
            'Evidence that names an attempt of another request' => [DB::table(OperationSchema::EVIDENCE.' as e')->whereNotNull('e.attempt_id')
                ->whereNotExists(static fn (Builder $q) => $q->from(OperationSchema::ATTEMPTS.' as a')->join(OperationSchema::STEPS.' as s', 's.id', '=', 'a.step_id')
                    ->whereColumn('a.id', 'e.attempt_id')->whereColumn('s.operation_id', 'e.operation_id')), 'e.operation_id'],
            // The readers refuse a pointer to any other attempt (OperationAttempts::latest).
            'Steps whose current attempt is not their latest' => [DB::table(OperationSchema::STEPS.' as s')->whereNotNull('s.current_attempt_id')
                ->whereNotExists(static fn (Builder $q) => $q->from(OperationSchema::ATTEMPTS.' as a')->whereColumn('a.id', 's.current_attempt_id')->whereColumn('a.step_id', 's.id')
                    ->whereNotExists(static fn (Builder $later) => $later->from(OperationSchema::ATTEMPTS.' as h')->whereColumn('h.step_id', 's.id')
                        ->whereColumn('h.ordinal', '>', 'a.ordinal'))), 's.operation_id'],
            // OperationWriter::seal writes these six with the seal time. An attempt that lost its step counts too.
            'Sealed attempts without all their terms' => [DB::table(OperationSchema::ATTEMPTS.' as a')->leftJoin(OperationSchema::STEPS.' as s', 's.id', '=', 'a.step_id')
                ->whereNotNull('a.sealed_at')->whereAny(['a.operation_revision', 'a.request_digest', 'a.dispatch_until', 'a.authorized_amount',
                    'a.authorized_currency', 'a.mode'], null), 's.operation_id'],
        ];
    }
}
