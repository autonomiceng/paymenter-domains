<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
/** HoldingObservationWork::retry() for a page of domains, read for the whole page the first time a row asks (StaffDomainInputs).
 * A domain outside the page reads its own. Lasts one page draw. */
final class ReadRetries
{
    /** @var ?array<int,array{due:int,code:string}> */
    private ?array $retries=null;
    /** @param Collection<int,Domain> $domains */
    public function __construct(private readonly Collection $domains) {}
    /** @return array{due:int,code:string}|null */
    public function retry(Domain $d): ?array
    {
        if (!$this->domains->contains('id',$d->id)) { return HoldingObservationWork::retry($d); }
        return ($this->retries??=HoldingObservationWork::retries($this->domains))[$d->id]??null;
    }
    public function at(Domain $d): ?int { return $this->retry($d)['due']??null; }
}
