<?php
// One timing injection at a named phase of an operation step's next attempt.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AttemptToken, OperationAttempts, StepKey};

/**
 * Armed once for one operation, step and phase. After each commit that saved the operation row, it reads the step's
 * current attempt fresh. The first time that attempt is new to this probe and in the armed phase, it runs $then once
 * with the attempt's full token: 'claim' is a live unsealed claim; 'seal' is a sealed attempt whose grant is unspent
 * and that has no reply. fired() returns that token and fails when the phase was never reached or $then failed.
 * A retry gets a new probe.
 */
final class AttemptPhase
{
    private ?AttemptToken $token = null;
    private ?Throwable $failure = null;
    private readonly ?int $before;
    private readonly bool $sealedBefore;

    private function __construct(private readonly int $operationId, private readonly StepKey $step, private readonly string $phase,
        private readonly Closure $then)
    {
        $current = OperationAttempts::current($operationId, $step);
        $this->before = $current?->token->attemptId;
        $this->sealedBefore = (bool) $current?->sealed();
        Operation::updated(function (Operation $row): void {
            if ($this->token === null && (int) $row->id === $this->operationId) { DB::afterCommit(fn () => $this->check()); }
        });
    }

    public static function arm(int $operationId, StepKey $step, string $phase, Closure $then): self
    {
        if (!in_array($phase, ['claim', 'seal'], true)) { throw new InvalidArgumentException('Unknown attempt phase '.$phase); }
        return new self($operationId, $step, $phase, $then);
    }

    public function fired(string $label): AttemptToken
    {
        if ($this->failure) { throw new RuntimeException($label.': the '.$this->phase.' injection failed: '.$this->failure->getMessage(), 0, $this->failure); }
        expect($this->token !== null, $label.': the '.$this->phase.' injection ran on a new attempt');
        return $this->token;
    }

    private function check(): void
    {
        $facts = $this->token === null ? OperationAttempts::current($this->operationId, $this->step) : null;
        if (!$facts?->current || $facts->released) { return; }
        $new = $facts->token->attemptId !== $this->before;
        $reached = $this->phase === 'claim' ? $new && !$facts->sealed()
            : $facts->sealed() && ($new || !$this->sealedBefore) && $facts->grantConsumedAt === null
                && OperationAttempts::evidence($this->operationId, $facts->token->attemptId, 'reply') === null;
        if (!$reached) { return; }
        $this->token = $facts->token;
        try { ($this->then)($facts->token); } catch (Throwable $error) { $this->failure = $error; }
    }
}
