<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Authority;

use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferFollowup;

final readonly class AcquisitionWindow
{
    public string $expiryReason;

    public function __construct(
        public string $origin,
        public ?string $reason,
        public int $authorityId,
        public \DateTimeImmutable $start,
        public \DateTimeImmutable $end,
        public ?\DateTimeImmutable $inputCutoff,
    ) {
        $this->expiryReason = match (true) {
            in_array($reason, ['namesilo_account_guard', 'registrar_price_increased'], true) => $reason,
            $origin === AcquisitionAdmission::StaffRelease->value && $reason !== null && $reason !== 'processing' => $reason,
            default => 'write_rate_limited',
        };
    }

    public function effectiveEnd(): \DateTimeImmutable
    {
        return $this->inputCutoff === null ? $this->end : min($this->end, $this->inputCutoff);
    }

    public function transferCutoffFits(?\DateTimeImmutable $currentCutoff, \DateTimeImmutable $requestUntil): bool
    {
        return $currentCutoff !== null && min($currentCutoff, $this->inputCutoff ?? $currentCutoff) >= $requestUntil;
    }

    public function fits(\DateTimeImmutable $now): bool
    {
        return $this->start <= $now
            && $now->modify('+'.RunOperation::REQUEST_SECONDS.' seconds') <= $this->effectiveEnd();
    }

    public function blockedReason(\DateTimeImmutable $now): string
    {
        return $this->inputCutoff !== null && $now->modify('+'.RunOperation::REQUEST_SECONDS.' seconds') > $this->inputCutoff
            ? 'transfer_setup_review_required' : $this->expiryReason;
    }

    public function seal(bool $transfer): array
    {
        return [
            'authority_id' => $this->authorityId,
            'start' => OperationAttempts::at($this->start),
            'end' => OperationAttempts::at($this->effectiveEnd()),
            ...($transfer ? [
                'poll_until' => OperationAttempts::at($this->start->modify('+7 days')),
                'followup_until' => OperationAttempts::at($this->start->modify('+'.(14 * TransferFollowup::DAY).' seconds')),
            ] : []),
        ];
    }

    public static function time(string $value): \DateTimeImmutable
    {
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        if (!$time || OperationAttempts::at($time) !== $value) { throw new \DomainException('Invalid acquisition window time.'); }
        return $time;
    }
}
