<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

final readonly class AcquisitionContinuation
{
    public function __construct(
        public ?AcquisitionLane $lane,
        public ?int $dueAt,
        /** When the funds wait ends, set by the first confirmed shortfall. */
        public ?int $deadlineAt,
        public ?AcquisitionWindow $window,
    ) {}

    /** A timed retry is due at its time; any other continuation is due now. */
    public function due(\DateTimeImmutable $now): bool
    {
        return $this->dueAt === null || $this->dueAt <= $now->getTimestamp();
    }
}
