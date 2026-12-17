<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;
/** What one holding's scheduled registrar reads stand at (ReadStates). */
final class ReadState
{
    /** $job: the current work row. $workStopped: that work stopped. $stopped: staff recovery applies, for stopped work or a record hold no
     * scheduled read will clear. $nextCheck: when stopped work reads again daily by itself; null when the stop needs staff. $code and
     * $reason: what failed, in the words every reader gets (ReadProjection::cause), set with $nextCheck. $readable: false when saved data
     * can't be read, so only $job is proved. */
    public function __construct(public readonly ?object $job=null, public readonly bool $workStopped=false, public readonly bool $stopped=false,
        public readonly ?int $nextCheck=null, public readonly ?string $code=null, public readonly ?string $reason=null, public readonly bool $readable=true) {}
    /** A stop that reads again by itself heals without staff. */
    public function needsStaff(): bool { return $this->stopped&&$this->nextCheck===null; }
}
