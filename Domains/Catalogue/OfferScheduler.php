<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;
use Paymenter\Extensions\Servers\Domains\Operations\Work\ReadSweep;
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;

use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDiagnostics;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadFailure;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork;

/** Independent holding and offer rotations. No job or timer registration; composition owns its generation. */
final class OfferScheduler
{
    public function __construct(private readonly OfferWork $offers, private readonly HoldingObservationWork $holdings,
        private readonly Clock $clock, private readonly \Closure $current) {}
    public static function routed(): ?self { return CallerRouting::resolve(self::class); }
    public function sync(AccountBinding $b, RequestOrigin $origin = RequestOrigin::Interactive, ?int $expectedGeneration = null): void { $this->offers->sync($b, $origin, $expectedGeneration); }
    public function requestFacts(AccountBinding $b, string $tld): void { $this->offers->requestSoldFacts($b, $tld); }
    public function status(AccountBinding $b, ?string $tld = null): array { return $this->offers->status($b, $tld); }
    public function resume(int $id, string $reason, StaffOperationReview|\Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffSyncReview|null $review = null): void
    { $this->holdings->resume($id, $reason, $review, $this->current); }
    public function tick(int $accounts = 8, ?string $producer = null): array
    {
        return ReadSweep::run($this->clock, fn () => $this->sweep($accounts, $producer));
    }
    private function sweep(int $accounts, ?string $producer): array
    {
        OperationClaims::outside(); ($this->current)();
        if ($accounts < 1 || $accounts > 32) { throw new \InvalidArgumentException('Invalid account batch.'); }
        $out = [];
        foreach (['holding'=>250,'offer'=>255] as $kind=>$reserve) {
            if ($producer !== null && $kind !== $producer) { continue; }
            if (!ReadSweep::room()) { break; }
            foreach (FairDueScan::accounts($kind,$accounts,reserve:$reserve) as $a) {
                try { $out[$a->server_id][$kind] = $kind==='holding' ? $this->holdings->turn($a,$this->current) : $this->offers->accountTurn((int)$a->server_id); }
                catch (\Throwable $e) {
                    if($kind==='offer'){(new RuntimeDiagnostics($this->clock))->attempt('publication', static fn()=>throw $e,(int)$a->server_id);}
                    $out[$a->server_id][$kind]=ReadFailure::code($e);
                }
                if (!ReadSweep::room()) { break; }
            }
        }
        return $out;
    }
}
