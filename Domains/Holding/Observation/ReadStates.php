<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Staff\Access\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
/** The read state of a page of domains, in a fixed number of queries the first time a row asks. The status, Note, Needs attention filter and
 * alert cleanup all read this one snapshot, and a domain on its own is a page of one. Lasts one page draw. */
final class ReadStates
{
    private readonly Collection $domains;
    /** @var ?array<int,ReadState> */
    private ?array $states=null;
    /** @param iterable<Domain> $domains */
    public function __construct(iterable $domains) { $this->domains=collect($domains)->keyBy('id'); }
    public static function read(Domain $d): ReadState { return AccountPageReads::get(__METHOD__,(int)$d->id,static fn()=>(new self([$d]))->of($d)); }
    public function of(Domain $d): ReadState
    { return $this->domains->has($d->id)?($this->states??=$this->load())[$d->id]:self::read($d); }
    /** @return array<int,ReadState> */
    private function load(): array
    {
        // Each saved read is opened once and only these answers are kept: an opened page of them would fill the memory. Null can't be read.
        $facts=$this->domains->map(static function(Domain $d): ?array {
            try { $saved=$d->observation?:[]; } catch (DecryptException) { return null; }
            return ['phase'=>HoldingObservationWork::phase($d,$saved),'held'=>ObservationRecords::held($d,$saved),'absent'=>HoldingReadRetry::absent($d,$saved)];
        });
        // A holding has one work row per generation and phase, so the current row is the one that matches its binding.
        $jobs=DB::table('domains_observation_work')->whereIn('domain_id',$this->domains->keys())->orderBy('id')->get()
            ->filter(fn(object $r)=>HoldingObservationWork::isCurrent($r,$this->domains[(int)$r->domain_id],$facts[(int)$r->domain_id]['phase']??null))->keyBy('domain_id');
        // Requests, accounts and servers are read only for stopped work that asks about them.
        $stopped=$jobs->filter(HoldingReadRetry::stopped(...));
        $pending=$this->domains->only($stopped->keys()->all())->whereIn('status',['registration_pending','transfer_pending'])->keys();
        $operations=$pending->isEmpty()?collect():Operation::whereIn('domain_id',$pending)->whereIn('action',['register','transfer'])->get()->groupBy('domain_id');
        $servers=$this->domains->only($stopped->whereIn('safe_code',HoldingReadRetry::TRANSIENT)->keys()->all())->pluck('server_id')->unique()->values();
        $accounts=$servers->isEmpty()?collect():Account::whereIn('server_id',$servers)->get()->keyBy('server_id');
        $on=$servers->isEmpty()?collect():\App\Models\Server::whereIn('id',$servers)->where('enabled',true)->where('extension','Domains')->pluck('id')->flip();
        return $this->domains->map(function(Domain $d)use($jobs,$stopped,$operations,$accounts,$on,$facts): ReadState {
            if ($facts[$d->id]===null) { return new ReadState(readable:false); }
            ['held'=>$held,'absent'=>$absent]=$facts[$d->id];
            $job=$jobs->get($d->id); $ops=$operations->get($d->id,collect());
            try {
                $workStopped=$stopped->has($d->id)&&ObservationEligibility::allows($d,$ops);
                if (!$workStopped) { return new ReadState($job,stopped:$held&&self::unscheduled($d,$job,$absent),absent:$absent); }
                $next=in_array($job->safe_code,HoldingReadRetry::TRANSIENT,true)&&in_array($d->status,HoldingObservationWork::READ_STATUSES,true)
                    &&!$d->adoptionPending()&&!TransferPolling::ownsObservation($d,$ops)
                    ?HoldingObservationWork::nextReadFrom($d,$accounts->get($d->server_id),fn():bool=>$on->has($d->server_id),fn():object=>$job):null;
                if ($next===null) { return new ReadState($job,true,true,absent:$absent); }
                $code=HoldingReadRetry::readCode($d,$job->safe_code); $read=ReadProjection::cause($d,$code,HoldingReadRetry::cause($code),true);
                // The next good lookup clears a primary hold (ObservationRecords::confirmed), so only a family hold no read clears needs staff.
                $staffHold=$held&&!HoldingReadRetry::retryableHold($d)&&!ObservationRecords::primaryHold($d->observation['record_hold']);
                return new ReadState($job,true,true,$next['due'],$read['code'],$read['reason'],staffHold:$staffHold,absent:$absent);
            // Stopped work still counts as stopped: the list and Needs attention keep it.
            } catch (DecryptException) { return new ReadState($job,$stopped->has($d->id),$stopped->has($d->id),readable:false); }
        })->all();
    }
    /** The scheduler won't read this held domain again: a status it skips, no current work, stopped work, or not in the account.
     * A held registration or transfer still in progress counts too: its records wait for the acquisition, and the page says so (ObservationWork::resumeBlocked). */
    private static function unscheduled(Domain $d, ?object $job, bool $absent): bool
    {
        return !in_array($d->status,array_diff(HoldingObservationWork::READ_STATUSES,['registration_pending','transfer_pending']),true)||$d->adoptionPending()
            ||$job===null||HoldingReadRetry::stopped($job)
            // HoldingReadRetry::status keeps next_read for active holdings even when record reads are disabled.
            ||$job->safe_code==='records_disabled'&&$d->status!=='active'||$absent;
    }
}
