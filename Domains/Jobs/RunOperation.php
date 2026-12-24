<?php
// Timing limits adapted from Enom 444f31c Jobs/ExecuteOperation.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Jobs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\{ShouldQueue,ShouldBeUnique};
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue,SerializesModels};
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementSequence;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
final class RunOperation implements ShouldQueue,ShouldBeUnique
{
    use Dispatchable,InteractsWithQueue,Queueable,SerializesModels;

    public const REQUEST_SECONDS = 25;
    public const REQUEST_LIMIT = 10;
    public const EXECUTION_SECONDS = self::REQUEST_LIMIT * self::REQUEST_SECONDS + 50;
    // Reserve evidence persistence and its domain/operation lock waits before the worker alarm.
    public const FINISH_SECONDS = 30;
    public const CLEANUP_SECONDS = 60;
    public const LEASE_SECONDS = self::EXECUTION_SECONDS + self::CLEANUP_SECONDS;

    public int $uniqueFor=900;
    public function uniqueId(): string
    {
        $revision = $this->revision ?? null;
        return 'domains-operation-'.$this->operationId.($revision === null ? '' : '-'.$revision);
    }
    /** A worker killed mid-job leaves its reservation; the second attempt starts from the current records. An error still fails at once. */
    public int $tries=2;
    public int $maxExceptions=1;
    public int $timeout=self::EXECUTION_SECONDS;
    public bool $failOnTimeout=true;
    public function __construct(public readonly int $operationId, public readonly ?int $revision = null) {}
    /** A wake requests work against current authority, regardless of its queue deduplication revision. */
    public function handle(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork $work): void
    {
        $work->operation($this->operationId);$op=Operation::find($this->operationId);$m=$op?->policy['management']??null;
        if($op?->state!=='queued'||$m===null||$this->attempts()>=$this->tries){return;}
        // A change that met the taken write slot comes back when the slot frees, and a request with a step still to send comes back for it at once.
        // A release costs a try, so the job comes back once; after that the scheduler takes it up.
        $frees=Cache::get('domains-write-slot:'.$op->account_fingerprint);
        if(is_numeric($frees)){$this->release(max(1,(int)$frees-now()->getTimestamp()));}
        elseif(ManagementSequence::plan($m)!==null||ManagementSequence::prerequisite($m)!==null){$this->release();}
    }
}
