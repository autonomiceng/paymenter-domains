<?php
// Enom444f31c bounded refresh/follow-up; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Services;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffSyncReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
/** No installed schedule or writer. One turn/account, bounded discovery and one read job/turn. */
final class ObservationWork
{
    public static function stopped(Domain $d): bool { return HoldingObservationWork::stopped($d); }
    public static function stoppedIds(\Illuminate\Support\Collection $domains): array { return HoldingObservationWork::stoppedIds($domains); }
    public static function currentId(Domain $d): ?int { return HoldingObservationWork::currentId($d); }
    public static function discardUnsent(Domain $d, \DateTimeImmutable $now, ?\Illuminate\Support\Collection $operations=null): bool
    { return HoldingObservationWork::discardUnsent($d,$now,$operations); }
    private function scheduler(): \Paymenter\Extensions\Servers\Domains\Catalogue\OfferScheduler
    { return \Paymenter\Extensions\Servers\Domains\Catalogue\OfferScheduler::routed() ?? throw new \DomainException(FreshInstallation::MESSAGE); }
    public function tick(int $accounts=8, ?string $producer=null): array { return $this->scheduler()->tick($accounts,$producer); }
    public static function resumeBlocked(Domain $d): ?string
    { return $d->status==='registration_pending'?'Registrar records can sync after registration is confirmed.':null; }
    public function resume(int $id, string $reason, StaffOperationReview|StaffSyncReview|null $review=null): void
    { $this->scheduler()->resume($id,$reason,$review); }
}
