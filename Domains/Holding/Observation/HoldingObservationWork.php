<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Illuminate\Support\Facades\{DB,Schema};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestCallLimit;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRegistration;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestRenewal, EnomTestTransfer};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, DepartureChecks, DomainObservation, EnomTestManagement, FreshTransaction, ObservationProjection, ObservationWork, OperationClaims, ReadDeferred, ReadFailure, TestCatalogue};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
/** Shared bounded holding portion. Only its owner selects and advances account turns. */
final class HoldingObservationWork
{
    public const QUEUE_BINDING_CHANGED='Observation queue binding changed.';
    /** Holding statuses the scheduler reads. */
    public const READ_STATUSES=['active','grace','expired','registration_pending','transfer_pending'];
    /** Called under the holding locks when registration or transfer becomes active. Never replaces existing work. */
    public static function queueInitial(Domain $d, \DateTimeImmutable $now): void
    {
        if (!in_array($d->status,['active','grace','expired'],true)||!Schema::hasTable('domains_observation_work')) { return; }
        DB::table('domains_observation_work')->insertOrIgnore(['server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint,
            'domain_id'=>$d->id,'generation'=>$d->authority_generation,'phase'=>self::phase($d),'due_at'=>$now->getTimestamp(),
            'safe_code'=>self::firstRecordRead($d)?self::INITIAL_READ:null]);
    }
    /** Under holding locks, read again after the renewal settled this identity's expiry drift, with the normal retries for a failed read. */
    public static function renewed(Domain $d, \DateTimeImmutable $now): void
    {
        if(!Schema::hasTable('domains_observation_work')||ObservationRecords::held($d)){return;}
        $job=self::current($d)->lockForUpdate()->first();
        if(!$job||$job->safe_code!=='budget_exhausted'||self::reading($job,$now->getTimestamp())||$job->resumes>=20){return;}
        self::current($d)->where('id',$job->id)->update(['tries'=>0,'resumes'=>$job->resumes+1,
            'claim'=>null,'lease_until'=>0,'safe_code'=>null,'due_at'=>$now->getTimestamp()]);
    }
    /**
     * What the current read waits for, and when it is due. 'first': the first scheduled read has not finished (never tried, resumed
     * or given a result, or leased on its first try). 'retry': a failed or recovered read tries again. 'next': the next routine read,
     * daily or a follow-up. A closed record gate reads no records, so it has no read for a held family to wait for.
     * @return array{wait:'first'|'retry'|'next',due:int}|null
     */
    public static function nextRead(Domain $d): ?array
    {
        if (!Schema::hasTable('domains_observation_work')) { return null; }
        return self::nextReadFrom($d,Account::where('server_id',$d->server_id)->first(),
            fn():bool=>\App\Models\Server::whereKey($d->server_id)->where('enabled',true)->where('extension','Domains')->exists(),
            fn():?object=>self::current($d,true)->orderByDesc('id')->first());
    }
    /** nextRead() from the domain's account, whether its server is on, and its current work, read when needed. */
    private static function nextReadFrom(Domain $d, ?Account $account, \Closure $serverOn, \Closure $current): ?array
    {
        if(!$account||!$account->processing_enabled||$account->account_fingerprint!==$d->account_fingerprint||!$serverOn()){return null;}
        try {
            $binding=AccountBindings::binding($account);
            if((TestCatalogue::testDeployment($binding)||EnomLive::deployment($binding))
                &&!EnomTestManagement::accepted($binding)){return null;}
        } catch (\Exception) { return null; }
        $job=$current();
        if ($job===null||$job->safe_code==='records_disabled') { return null; }
        $first=in_array($job->safe_code,[null,self::INITIAL_READ],true)&&(int)$job->resumes===0
            &&((int)$job->tries===0||((int)$job->tries===1&&self::reading($job,app(Clock::class)->now()->getTimestamp())));
        $retry=in_array($job->safe_code,[null,self::INITIAL_READ],true)||in_array($job->safe_code,HoldingReadRetry::TRANSIENT,true);
        return ['wait'=>$first?'first':($retry?'retry':'next'),'due'=>(int)$job->due_at];
    }
    /** When stopped work reads again by itself, as claim() selects it: a failed read or timeout past the quick retries (HoldingReadRetry::delay),
     * whatever lookup or record hold it left. Null when the stop needs staff. The list, page notice and records line all read this. */
    public static function retryAt(Domain $d): ?int
    { return self::retry($d)['due']??null; }
    /** retryAt() and the safe code of the stopped work that retries. @return array{due:int,code:string}|null */
    public static function retry(Domain $d): ?array
    {
        if (!Schema::hasTable('domains_observation_work')||!in_array($d->status,self::READ_STATUSES,true)||$d->adoptionPending()
            ||TransferPolling::ownsObservation($d)||!ObservationEligibility::allows($d)) { return null; }
        $job=self::current($d,true)->orderByDesc('id')->first();
        if (!$job||!in_array($job->safe_code,HoldingReadRetry::TRANSIENT,true)||(int)$job->tries<HoldingReadRetry::LIMIT) { return null; }
        return ($next=self::nextRead($d))!==null&&$next['wait']==='retry'?['due'=>$next['due'],'code'=>$job->safe_code]:null;
    }
    /** The failed-read streak this job's automatic retries carry: its first failure (since) and real count (failures), apart from
     * the capped tries. A first failure, a staff resume, a success or another stop starts it again. */
    private static function streak(array $prior, int $work): array
    { return ($prior['work_id']??null)===$work&&is_string($prior['since']??null)?['since'=>$prior['since'],'failures'=>(int)($prior['failures']??0)]:[]; }
    /** retry() for a page of domains in a fixed number of reads: their stopped transient work, then the accounts, servers and
     * acquisition requests of those that may retry. @return array<int,array{due:int,code:string}> for each domain that retries daily */
    public static function retries(\Illuminate\Support\Collection $domains): array
    {
        if (!Schema::hasTable('domains_observation_work')) { return []; }
        $domains=$domains->filter(fn(Domain $d)=>in_array($d->status,self::READ_STATUSES,true)&&!$d->adoptionPending())->keyBy('id');
        if ($domains->isEmpty()) { return []; }
        // A holding has one work row per generation and phase, so the current row is the one that matches its binding.
        $jobs=DB::table('domains_observation_work')->whereIn('domain_id',$domains->keys())->whereIn('safe_code',HoldingReadRetry::TRANSIENT)
            ->where('tries','>=',HoldingReadRetry::LIMIT)->get()->filter(fn($r)=>self::isCurrent($r,$domains[(int)$r->domain_id]))->keyBy('domain_id');
        if ($jobs->isEmpty()) { return []; }
        $retrying=$domains->only($jobs->keys()->all());
        $pending=$retrying->whereIn('status',['registration_pending','transfer_pending']);
        $operations=$pending->isEmpty()?collect():Operation::whereIn('domain_id',$pending->keys())->whereIn('action',['register','transfer'])->get()->groupBy('domain_id');
        $servers=$retrying->pluck('server_id')->unique()->values();
        $accounts=Account::whereIn('server_id',$servers)->get()->keyBy('server_id');
        $on=\App\Models\Server::whereIn('id',$servers)->where('enabled',true)->where('extension','Domains')->pluck('id')->flip();
        $at=[];
        foreach ($retrying as $id=>$d) {
            $ops=$operations->get($id,collect());
            if (TransferPolling::ownsObservation($d,$ops)||!ObservationEligibility::allows($d,$ops)) { continue; }
            $next=self::nextReadFrom($d,$accounts->get($d->server_id),fn():bool=>$on->has($d->server_id),fn():object=>$jobs[$id]);
            if ($next!==null&&$next['wait']==='retry') { $at[$id]=['due'=>$next['due'],'code'=>$jobs[$id]->safe_code]; }
        }
        return $at;
    }
    /** The work row is this holding's current work (current()). */
    private static function isCurrent(object $r, Domain $d): bool
    {
        return (int)$r->domain_id===(int)$d->id&&(int)$r->server_id===(int)$d->server_id&&$r->account_fingerprint===$d->account_fingerprint
            &&(int)$r->generation===(int)$d->authority_generation&&$r->phase===self::readPhase($d);
    }
    /** Only the current binding, generation and follow-up phase can stop this holding. */
    public static function stopped(Domain $d): bool
    {
        if (!Schema::hasTable('domains_observation_work')) { return false; }
        return HoldingReadRetry::stoppedQuery(self::current($d,true))->exists() && ObservationEligibility::allows($d);
    }
    /** Batched stopped() for a page of domains: the ids, as keys, of those whose current work stopped. */
    public static function stoppedIds(\Illuminate\Support\Collection $domains): array
    {
        if ($domains->isEmpty()||!Schema::hasTable('domains_observation_work')) { return []; }
        $rows=HoldingReadRetry::stoppedQuery(DB::table('domains_observation_work')->whereIn('domain_id',$domains->pluck('id')))
            ->get(['domain_id','server_id','account_fingerprint','generation','phase']);
        $stopped=$domains->filter(fn(Domain $d)=>$rows->contains(fn($r)=>self::isCurrent($r,$d)))->values();
        $pending=$stopped->whereIn('status',['registration_pending','transfer_pending']);
        $operations=$pending->isEmpty()?collect():Operation::whereIn('domain_id',$pending->pluck('id'))->whereIn('action',['register','transfer'])->get()->groupBy('domain_id');
        return $stopped->filter(fn(Domain $d)=>ObservationEligibility::allows($d,$operations->get($d->id,collect())))->pluck('id')->flip()->all();
    }
    /** Advisory selection only; resume revalidates the locked holding and job. */
    public static function currentId(Domain $d): ?int
    {
        $id=self::current($d,true)->orderByDesc('id')->value('id');
        return $id===null?null:(int)$id;
    }
    private static function readPhase(Domain $d): ?string
    {try{return self::phase($d);}catch(\Illuminate\Contracts\Encryption\DecryptException){return null;}}
    public static function current(Domain $d,bool $advisory=false): \Illuminate\Database\Query\Builder
    {
        return DB::table('domains_observation_work')->where('domain_id',$d->id)->where('server_id',$d->server_id)
            ->where('account_fingerprint',$d->account_fingerprint)->where('generation',$d->authority_generation)
            ->where('phase',$advisory?self::readPhase($d):self::phase($d));
    }
    /** Under the account lock, retire obsolete idle work before unsent proof can be lost. Returns true if unsent. */
    public static function discardUnsent(Domain $d, \DateTimeImmutable $now, ?\Illuminate\Support\Collection $operations=null): bool
    {
        if (ObservationEligibility::allows($d,$operations)) { return false; }
        if (Schema::hasTable('domains_observation_work')) { self::idle(self::current($d),$now->getTimestamp())->delete(); }
        return true;
    }
    /** A live claim means a scheduled or manual registrar read for this holding is running now. */
    public static function leased(Domain $d, \DateTimeImmutable $now): bool
    { return Schema::hasTable('domains_observation_work')&&self::current($d,true)->whereNotNull('claim')->where('lease_until','>',$now->getTimestamp())->exists(); }
    /**
     * A read is running only while a claim holds a live lease. An unclaimed live lease is the retry delay after a local
     * deferral: only claim() waits for it. Status, Sync now and staff actions treat that job as idle.
     */
    public static function reading(object $job, int $now): bool
    { return $job->claim!==null&&(int)$job->lease_until>$now; }
    /** Work no read is running on, including work waiting out a deferral's retry delay. */
    public static function idle(\Illuminate\Database\Query\Builder $q, int $now): \Illuminate\Database\Query\Builder
    { return $q->where(fn($q)=>$q->whereNull('claim')->orWhere('lease_until','<=',$now)); }
    /**
     * Manual Sync now takes the same lease the scheduler claims, so the two never read one holding at once.
     * Returns the work id and claim, or null while another read holds the lease. Tries and due time stay with the scheduler.
     */
    public static function claimManual(Domain $d, \DateTimeImmutable $now, int $seconds): ?array
    {
        if (!Schema::hasTable('domains_observation_work')) { return [0,'']; }
        return DB::transaction(function()use($d,$now,$seconds): ?array {
            self::lockAccount((int)$d->server_id);
            self::queueInitial($d,$now);
            $job=self::current($d)->lockForUpdate()->first();
            if (!$job) { return [0,'']; }
            if (self::reading($job,$now->getTimestamp())) { return null; }
            $claim=bin2hex(random_bytes(16));
            DB::table('domains_observation_work')->where('id',$job->id)->update(['claim'=>$claim,'lease_until'=>$now->getTimestamp()+$seconds]);
            return [(int)$job->id,$claim];
        });
    }
    /** True while this manual claim still owns a live lease on unchanged work. */
    public static function ownsManual(int $id, string $claim, \DateTimeImmutable $now): bool
    {
        if ($claim==='') { return true; }
        $q=DB::table('domains_observation_work')->where('id',$id)->where('claim',$claim)->where('lease_until','>',$now->getTimestamp());
        if (DB::transactionLevel()===0) { return $q->exists(); }
        $server=DB::table('domains_observation_work')->where('id',$id)->value('server_id');
        if ($server===null) { return false; }
        self::lockAccount((int)$server);
        return $q->lockForUpdate()->exists();
    }
    /** Server, then account, then work rows: the order scheduler discovery and its lease check use. */
    private static function lockAccount(int $server): void
    { \App\Models\Server::whereKey($server)->lockForUpdate()->first(); Account::where('server_id',$server)->lockForUpdate()->first(); }
    /** Releases only this manual lease; a scheduler claim taken after expiry keeps its own. */
    public static function releaseManual(int $id, string $claim): void
    { if ($claim!=='') { DB::table('domains_observation_work')->where('id',$id)->where('claim',$claim)->update(['claim'=>null,'lease_until'=>0]); } }
    public function __construct(private readonly DomainObservation $observer, private readonly Clock $clock) {}
    /** Shared reviewed recovery; the selected scheduler supplies its captured generation guard. */
    public function resume(int $id, string $reason, StaffOperationReview|\Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffSyncReview|null $review, \Closure $current): void
    {
        OperationClaims::outside(); if (!preg_match('/^[a-z][a-z0-9_]{4,63}$/D',$reason)) { throw new \InvalidArgumentException('Safe reason required.'); }
        $seed=Domain::findOrFail(DB::table('domains_observation_work')->where('id',$id)->value('domain_id'));
        FreshTransaction::run(function () use ($id,$reason,$seed,$review,$current): void {
            $l=HoldingLocks::take($seed,$review?->actorId); $current((int)$seed->server_id); $review?->check($l); $d=$l['domain']; $q=DB::table('domains_observation_work')->where('id',$id); $job=(clone $q)->lockForUpdate()->firstOrFail();
            if ($job->domain_id!=$d->id||$job->server_id!=$d->server_id||$job->phase!==self::phase($d)||(int)$job->generation!==$d->authority_generation||$job->account_fingerprint!==$d->account_fingerprint||self::reading($job,$this->clock->now()->getTimestamp())||$job->resumes>=20) { throw new \DomainException('Read resume unavailable.'); }
            if ($blocked=ObservationWork::resumeBlocked($d)) { throw new StaffReviewRefused($blocked); }
            $p=$d->observation??[]; unset($p['record_hold'],$p['read_retry']['since'],$p['read_retry']['failures']); $p['resumptions']=[...($p['resumptions']??[]),['work_id'=>$id,'reason'=>$reason,'at'=>$this->clock->now()->format(DATE_ATOM)]];
            $d->update(['observation'=>$p]); $q->update(['resumes'=>$job->resumes+1,'tries'=>0,'claim'=>null,'safe_code'=>null,'due_at'=>$this->clock->now()->getTimestamp()]); $review?->record($l);
        });
    }
    public function turn(object $queue, \Closure $guard, ?\Closure $catalogue = null): string
    {
        $guard((int)$queue->server_id);
        $account=Account::where('server_id',$queue->server_id)->firstOrFail();
        if($account->account_fingerprint!==$queue->account_fingerprint){throw new \DomainException(self::QUEUE_BINDING_CHANGED);}
        $b=AccountBindings::binding($account);
        if(!EnomTestManagement::accepted($b)&&(EnomTestRegistration::enabled($b)||EnomTestRenewal::enabled($b)||EnomTestTransfer::enabled($b))){return 'read_deferred';}
        $this->discover($queue,$guard); if($catalogue){$catalogue();}
        if(!FairDueScan::room(250)){return 'read_deferred';}
        $job=$this->claim($queue,$guard); if(!$job){return 'idle';}
        $current=function()use($guard,$job):void {
            $guard((int)$job->server_id);
            $q=DB::table('domains_observation_work')->where('id',$job->id)->where('claim',$job->claim)
                ->where('generation',$job->generation)->where('account_fingerprint',$job->account_fingerprint)->where('phase',$job->phase)
                ->where('lease_until','>',$this->clock->now()->getTimestamp());
            if(!(DB::transactionLevel()>0?$q->lockForUpdate():$q)->exists()){throw new ReadDeferred('Stale observation work.');}
        };
        if($job->safe_code==='departure_registry'&&empty(Domain::findOrFail($job->domain_id)->observation['departure_check']['rechecked'])&&$this->clock->now()->getTimestamp()>=(Domain::findOrFail($job->domain_id)->observation['departure_check']['at']??PHP_INT_MAX)+86400){$job->safe_code='departure_recheck';}
        if($job->safe_code==='departure_registry'){
            $done=FairDueScan::room(45)&&app(DepartureChecks::class)->registry(Domain::findOrFail($job->domain_id));
            return $this->finish($job,$done?'departure_recheck':'read_deferred',$current);
        }
        $credential=null;
        try{return $this->observer->run((int)$job->domain_id,(int)$job->generation,$job->account_fingerprint,readRecords:true,current:$current,
            completion:function(string $code,?\Closure $credentials)use($job,$current,&$credential):string{return $this->finish($job,$code,$current,$credentials,$credential);},
            attempted:static function(?string $revision)use(&$credential):void{$credential=$revision;});}
        catch(ReadDeferred|EnomTestCallLimit){$code='read_deferred';}
        catch(\Throwable $error){$code=ReadFailure::code($error);}
        return $this->finish($job,$code,$current,credential:$credential);
    }
    private function discover(object $queue, \Closure $guard): void
    {
        $rows=DB::table('domains_domains')->where('server_id',$queue->server_id)->select('id');
        foreach(FairDueScan::rows('holding',(int)$queue->server_id,$rows,25) as $d){
            DB::transaction(function()use($queue,$guard,$d):void {
                $guard((int)$queue->server_id);
                $a=Account::where('server_id',$queue->server_id)->lockForUpdate()->firstOrFail();
                if($a->account_fingerprint!==$queue->account_fingerprint){throw new \DomainException(self::QUEUE_BINDING_CHANGED);}
                $d=Domain::find($d->id);
                if (!$d || $d->adoptionPending() || !in_array($d->status,self::READ_STATUSES,true)||$d->account_fingerprint!==$a->account_fingerprint) { return; }
                // Financial transfer reconciliation already reads status, history and ownership. Avoid a second automatic poller.
                if(TransferPolling::ownsObservation($d)){
                    self::idle(self::current($d),$this->clock->now()->getTimestamp())->delete();return;
                }
                if (self::discardUnsent($d,$this->clock->now())) { return; }
                DB::table('domains_observation_work')->insertOrIgnore(['server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint,
                    'domain_id'=>$d->id,'generation'=>$d->authority_generation,'phase'=>self::phase($d),'due_at'=>$this->clock->now()->getTimestamp()]);
                $this->recover($d);
                // Older partial-family jobs stopped at their first failure. Keep their attempts and resume the bounded policy.
                if(HoldingReadRetry::retryableHold($d)){
                    self::idle(self::current($d)->whereIn('safe_code',['records_incomplete','read_exception','read_no_evidence'])->where('tries','<',HoldingReadRetry::LIMIT),$this->clock->now()->getTimestamp())
                        ->update(['safe_code'=>'read_failed']);
                }
                // Legacy healthy ownership-only jobs must not postpone a missing or stale family read. Only a future
                // due time moves forward: an overdue one keeps its age, which claim() uses to stop starvation.
                if($this->observer->readsRecords()&&$d->status==='active'&&ObservationProjection::recordStatus($d,$this->clock->now())['stale']){
                    self::idle(self::current($d)->where('safe_code','refreshed'),$this->clock->now()->getTimestamp())
                        ->where('due_at','>',$this->clock->now()->getTimestamp())->update(['due_at'=>$this->clock->now()->getTimestamp()]);
                }
            });
        }
    }
    /** Repaired configuration wakes stopped reads once per attempted credential revision. */
    private function recover(Domain $d): void
    {
        $job=self::current($d)->lockForUpdate()->first();$now=$this->clock->now()->getTimestamp();
        if(!$job||self::reading($job,$now)||!in_array($job->safe_code,HoldingReadRetry::RECOVERABLE,true)
            ||($job->safe_code!=='configuration_unverified'&&$job->tries<HoldingReadRetry::LIMIT)||$job->resumes>=20){return;}
        try{$a=Account::where('server_id',$d->server_id)->sole();$credential=app(AccountBindings::class)->holdingCredentialRevision(AccountBindings::binding($a));}
        catch(\Throwable){return;}
        $p=$d->observation??[];$prior=$p['read_retry']??[];
        if(($prior['work_id']??null)===(int)$job->id&&($prior['credential']??null)===$credential){return;}
        $p['read_retry']=['work_id'=>(int)$job->id,'credential'=>$credential,'auto_resumed'=>true,'at'=>$this->clock->now()->format(DATE_ATOM),...self::streak($prior,(int)$job->id)];
        $p['resumptions']=[...($p['resumptions']??[]),['work_id'=>(int)$job->id,'reason'=>'configuration_restored','at'=>$this->clock->now()->format(DATE_ATOM)]];
        $d->update(['observation'=>$p]);
        self::current($d)->where('id',$job->id)->update(['tries'=>0,'resumes'=>$job->resumes+1,'claim'=>null,'safe_code'=>null,'due_at'=>$now]);
    }
    private function claim(object $queue, \Closure $guard): ?object
    {
        return DB::transaction(function () use ($queue,$guard): ?object {
            $guard((int)$queue->server_id);
            $now=$this->clock->now()->getTimestamp(); $q=DB::table('domains_observation_work')->where('server_id',$queue->server_id)
                ->where('account_fingerprint',$queue->account_fingerprint)->where('due_at','<=',$now)->where('tries','<',28)->where('lease_until','<=',$now)
                ->where(function($q){$q->whereNull('safe_code')->orWhereNotIn('safe_code',HoldingReadRetry::STOPPED)
                    ->orWhereIn('safe_code',HoldingReadRetry::TRANSIENT);});
            // Acquisition completion marks its initial read before discovery. Select those jobs before the bounded
            // window so an older backlog cannot hide them. Due transient retries follow, before routine refreshes.
            // Work overdue by more than ROUTINE_WAIT ranks with initial reads by due time, so a steady stream of new
            // domains or retries can't starve a routine refresh.
            $starved=$now-self::ROUTINE_WAIT;
            $due=$q->orderByRaw("CASE WHEN safe_code = ? OR due_at < ? THEN 0 WHEN safe_code IN (?, ?) THEN 1 ELSE 2 END",[self::INITIAL_READ,$starved,...HoldingReadRetry::TRANSIENT])->orderBy('due_at')->orderBy('id')->limit(self::FIRST_READ_WINDOW)->lockForUpdate()->get(); if ($due->isEmpty()) { return null; }
            $domains=Domain::whereIn('id',$due->pluck('domain_id'))->get()->keyBy('id');
            $oldest=$due->first();
            $job=(int)$oldest->due_at<$starved?$oldest:($due->first(fn($row)=>self::firstRecordRead($domains->get($row->domain_id))) ?? $oldest);
            $d=$domains->get($job->domain_id);
            if($d&&TransferPolling::ownsObservation($d)){DB::table('domains_observation_work')->where('id',$job->id)->delete();return null;}
            if ($d && (!in_array($d->status,self::READ_STATUSES,true)||!ObservationEligibility::allows($d)||$d->account_fingerprint!==$job->account_fingerprint||$d->adoptionPending() || (int)$job->generation!==$d->authority_generation || $job->phase!==self::phase($d))) {
                DB::table('domains_observation_work')->where('id',$job->id)->update(['safe_code'=>'superseded']); return null;
            }

            $job->claim=bin2hex(random_bytes(16));
            DB::table('domains_observation_work')->where('id',$job->id)->update(['claim'=>$job->claim,'lease_until'=>$now+300,'tries'=>$job->tries+1]);
            return $job;
        });
    }
    /** Pending initial read, preserved on local deferral until the registrar returns a result. */
    private const INITIAL_READ='initial_read';
    /** Due rows the scheduler looks through for a first record read. */
    private const FIRST_READ_WINDOW=25;
    /** Seconds a due read may wait behind initial reads and retries before it takes its turn by due time. */
    private const ROUTINE_WAIT=3600;
    /**
     * An active domain with no completed record read yet. Saved history that fails validation (unreadable, a time
     * after now, a sequence ahead of management) is not a first read: it waits its turn like a routine read.
     */
    private static function firstRecordRead(?Domain $d): bool
    {
        if (!$d||$d->status!=='active') { return false; }
        try {
            $saved=$d->observation['records']??null;
            if (!is_array($saved)||($saved['identity']??null)!==ObservationRecords::identity($d)) { return true; }
            $current=ObservationRecords::current($d);
            return $current!==null&&($current['last_complete_at']??null)===null;
        }
        catch (\Illuminate\Contracts\Encryption\DecryptException) { return false; }
    }
    private function finish(object $job, string $code, \Closure $guard, ?\Closure $credentials=null, ?string $credential=null): string
    {
        return DB::transaction(function()use($job,$code,$guard,$credentials,$credential):string {
            try { $guard(); if($credentials){$credentials();} }
            catch (\DomainException) {
                // Draining a stopped generation may release only its own lease, never reschedule it.
                DB::table('domains_observation_work')->where('id',$job->id)->where('claim',$job->claim)
                    ->update(['claim'=>null,'lease_until'=>0]); return 'read_deferred';
            }
            $this->finishCurrent($job,$code,$credential); return $code==='read_deferred'?$code:(DB::table('domains_observation_work')->where('id',$job->id)->value('safe_code')??$code);
        });
    }
    private function finishCurrent(object $job, string $code, ?string $credential): void
    {
        $now=$this->clock->now()->getTimestamp();
        // A registry deferral yields to overdue registrar reads. Other local deferrals keep their age.
        // Retry after a minute through an unclaimed lease, which claim() already skips.
        if ($code==='read_deferred') {
            DB::table('domains_observation_work')->where('id',$job->id)->where('claim',$job->claim)->update([
                'claim'=>null,'lease_until'=>$now+60,'tries'=>$job->tries,'safe_code'=>$job->safe_code,
                'due_at'=>$job->safe_code==='departure_registry'?$now+60:$job->due_at]); return;
        }
        $d=Domain::findOrFail($job->domain_id); $tries=$job->tries+1;
        $code=HoldingReadRetry::result($d,$code);
        $code=HoldingReadRetry::scheduled($d,$code,$tries);
        if(in_array($code,HoldingReadRetry::RECOVERABLE,true)){
            $p=$d->observation??[];$prior=$p['read_retry']??[];$verifiedCredential=null;
            try{$a=Account::where('server_id',$d->server_id)->sole();$verifiedCredential=app(AccountBindings::class)->holdingCredentialRevision(AccountBindings::binding($a));}catch(\Throwable){}
            // A broken or replaced configuration must remain eligible for recovery after repair.
            $credential=$credential!==null&&$credential===$verifiedCredential?$credential:null;
            $streak=self::streak($prior,(int)$job->id);
            $p['read_retry']=['work_id'=>(int)$job->id,'credential'=>$credential,'at'=>$this->clock->now()->format(DATE_ATOM),
                'auto_resumed'=>($prior['work_id']??null)===$job->id?($prior['auto_resumed']??false):false,
                'since'=>$streak['since']??$this->clock->now()->format(DATE_ATOM),'failures'=>($streak['failures']??0)+1];
            $d->update(['observation'=>$p]);
        } elseif(isset($d->observation['read_retry']['since'])) {
            // A success or a stop that is not a failed read ends the streak.
            $p=$d->observation;unset($p['read_retry']['since'],$p['read_retry']['failures']);$d->update(['observation'=>$p]);
        }
        if(DepartureChecks::suspected($d)){
            $p=$d->observation;if($job->safe_code==='departure_recheck'){$p['departure_check']['rechecked']=true;$d->update(['observation'=>$p]);}
            DB::table('domains_observation_work')->where('id',$job->id)->where('claim',$job->claim)->update([
                ...DepartureChecks::schedule($d,$now),'claim'=>null,'lease_until'=>0,'tries'=>0]);return;
        }
        $pending=$code==='healthy_pending'; $start=$d->operations()->where('action','transfer')->where('authority_generation',$d->authority_generation)->orderBy('id')->get()->first(fn($o)=>$o->acquisitionAttempt()?->sealed()&&in_array($o->state,['pending','uncertain','held'],true))?->acquisitionStart();
        $startAt=$start?->getTimestamp();
        $within=$pending&&$startAt!==null&&$now<$startAt+7*86400;
        // A closed record gate still completed the ordinary core read. Keep its own code so stale-family discovery cannot wake it early.
        $coreRead=in_array($code,['refreshed','records_disabled'],true);
        $exhausted=$pending?(!$within||$tries>=28):(!$coreRead&&$tries>=5);
        $follow=($d->observation['followup']['state']??null)==='pending';
        DB::table('domains_observation_work')->where('id',$job->id)->where('claim',$job->claim)->update([
            // Transient work past the limit keeps its daily retries (HoldingReadRetry::delay), so its count stays at the limit.
            'claim'=>null,'lease_until'=>0,'tries'=>$coreRead?0:(in_array($code,HoldingReadRetry::TRANSIENT,true)?min($tries,HoldingReadRetry::LIMIT):$tries),
            'due_at'=>$now+($pending?21600:($coreRead?($code==='refreshed'&&$follow?300:86400):HoldingReadRetry::delay($tries))),
            'safe_code'=>in_array($code,HoldingReadRetry::STOPPED,true)?$code:($exhausted?'budget_exhausted':$code)]);
    }
    public static function phase(Domain $d): string
    { $follow=$d->observation['followup']??[]; return isset($follow['operation_key'])&&($follow['generation']??null)===$d->authority_generation?hash('sha256',$follow['operation_key']):'holding'; }
}
