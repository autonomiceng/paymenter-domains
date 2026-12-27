<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Observation;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeDiagnostics;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, CallConsumer};
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, OperationEvent};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\FeedTurn;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{ReadDeferred, ReadFailure, ReadRefusal};
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
/** Shared bounded holding portion. Only its owner selects and advances account turns. */
final class HoldingObservationWork
{
    public const QUEUE_BINDING_CHANGED='Observation queue binding changed.';
    /** Holding statuses the scheduler reads. */
    public const READ_STATUSES=[...Domain::REGISTERED,...Domain::PENDING];
    /** Called under the holding locks when registration or transfer becomes active. Never replaces existing work. */
    public static function queueInitial(Domain $d, \DateTimeImmutable $now): void
    {
        if (!in_array($d->status,Domain::REGISTERED,true)) { return; }
        DB::table('domains_observation_work')->insertOrIgnore(['server_id'=>$d->server_id,'account_fingerprint'=>$d->account_fingerprint,
            'domain_id'=>$d->id,'generation'=>$d->authority_generation,'phase'=>self::phase($d),'due_at'=>$now->getTimestamp(),
            'safe_code'=>self::firstRecordRead($d)?self::INITIAL_READ:null]);
    }
    /** Bring forward the next routine read after a change to discovery data. */
    public static function expedite(Domain $d, \DateTimeImmutable $now): void
    {
        self::queueInitial($d, $now);
        self::idle(self::current($d), $now->getTimestamp())->where('tries', 0)
            ->where('due_at', '>', $now->getTimestamp())->update(['due_at'=>$now->getTimestamp()]);
    }

    /** Under holding locks, read again after the renewal settled this identity's expiry drift, with the normal retries for a failed read. */
    public static function renewed(Domain $d, \DateTimeImmutable $now): void
    {
        if(ObservationRecords::held($d)){return;}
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
        return self::nextReadFrom($d,Account::page((int)$d->server_id),
            fn():bool=>\App\Models\Server::whereKey($d->server_id)->where('enabled',true)->where('extension','Domains')->exists(),
            fn():?object=>self::current($d,true)->orderByDesc('id')->first());
    }
    /** nextRead() from the domain's account, whether its server is on, and its current work, read when needed. */
    public static function nextReadFrom(Domain $d, ?Account $account, \Closure $serverOn, \Closure $current): ?array
    {
        if(!$account||!$account->processing_enabled||$account->account_fingerprint!==$d->account_fingerprint||!$serverOn()){return null;}
        try {
            if (!(new Accounts(AccountBindings::binding($account)))->recordDiscoveryAccepted()) { return null; }
        } catch (\Exception) { return null; }
        $job=$current();
        if ($job===null||$job->safe_code==='records_disabled') { return null; }
        $first=in_array($job->safe_code,[null,self::INITIAL_READ],true)&&(int)$job->resumes===0
            &&((int)$job->tries===0||((int)$job->tries===1&&self::reading($job,app(Clock::class)->now()->getTimestamp())));
        $retry=in_array($job->safe_code,[null,self::INITIAL_READ],true)||in_array($job->safe_code,HoldingReadRetry::TRANSIENT,true);
        return ['wait'=>$first?'first':($retry?'retry':'next'),'due'=>(int)$job->due_at];
    }
    /** The failed-read streak this job carries: its first failure (since) and real count (failures), apart from
     * the capped tries. record() extends or ends it, and a staff resume ends it. */
    private static function streak(array $prior, int $work): array
    { return ($prior['work_id']??null)===$work&&is_string($prior['since']??null)?['since'=>$prior['since'],'failures'=>(int)($prior['failures']??0)]:[]; }
    /** The work row is this holding's current work (current()). */
    public static function isCurrent(object $r, Domain $d, ?string $phase): bool
    {
        return (int)$r->domain_id===(int)$d->id&&(int)$r->server_id===(int)$d->server_id&&$r->account_fingerprint===$d->account_fingerprint
            &&(int)$r->generation===(int)$d->authority_generation&&$r->phase===$phase;
    }
    /** Only the current binding, generation and follow-up phase can stop this holding. */
    public static function stopped(Domain $d): bool { return ReadStates::read($d)->workStopped; }
    /** Advisory selection only; resume revalidates the locked holding and job. */
    public static function currentId(Domain $d): ?int
    {
        $id=self::current($d,true)->orderByDesc('id')->value('id');
        return $id===null?null:(int)$id;
    }
    private static function readPhase(Domain $d): ?string
    {try{return self::phase($d);}catch(DecryptException){return null;}}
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
        self::idle(self::current($d),$now->getTimestamp())->delete();
        return true;
    }
    /** A live claim means a scheduled or manual registrar read for this holding is running now. */
    public static function leased(Domain $d, \DateTimeImmutable $now): bool
    { return self::current($d,true)->whereNotNull('claim')->where('lease_until','>',$now->getTimestamp())->exists(); }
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
        if((new Accounts($b))->deferObservation()){return 'read_deferred';}
        $this->discover($queue,$guard); if($catalogue){$catalogue();}
        // One account can use this minute's allowance. Finish each lease before claiming the next name.
        $now=$this->clock->now();
        $limit=AccountReadBudget::turnLimit($b,CallConsumer::Holding,$now,FeedTurn::readsDue($account,$now->getTimestamp()));
        $until=$now->getTimestamp()+60;
        $result=null;
        while(FairDueScan::room(250)&&$this->clock->now()->getTimestamp()<$until){
            // Public registry checks still run after the registrar's daily allowance closes.
            $open=CallConsumer::Holding->open($b);
            $job=$this->claim($queue,$guard,registryOnly:!$open);
            if(!$job){return $result??($open?'idle':'read_deferred');}
            $code=$this->observe($job,$guard,$limit);
            $result??=$code;
            // Let the next turn try another name after a failed read, rather than spending another timeout now.
            if(in_array($code,['read_deferred','read_failed','read_deadline'],true)){break;}
        }
        return $result??'read_deferred';
    }
    private function observe(object $job, \Closure $guard, int $limit): string
    {
        $current=function()use($guard,$job):void {
            $guard((int)$job->server_id);
            $q=DB::table('domains_observation_work')->where('id',$job->id)->where('claim',$job->claim)
                ->where('generation',$job->generation)->where('account_fingerprint',$job->account_fingerprint)->where('phase',$job->phase)
                ->where('lease_until','>',$this->clock->now()->getTimestamp());
            if(!(DB::transactionLevel()>0?$q->lockForUpdate():$q)->exists()){throw new ReadDeferred('Stale observation work.');}
        };
        if($job->safe_code==='departure_registry'){
            $d=Domain::findOrFail($job->domain_id);$check=$d->observation['departure_check']??[];
            if(!empty($check['rechecked'])||$this->clock->now()->getTimestamp()<($check['at']??PHP_INT_MAX)+86400){
                $done=FairDueScan::room(45)&&app(DepartureChecks::class)->registry($d);
                return $this->finish($job,$done?'departure_recheck':'read_deferred',$current);
            }
            $job->safe_code='departure_recheck';
        }
        $credential=null;
        try{return $this->observer->run((int)$job->domain_id,(int)$job->generation,$job->account_fingerprint,readRecords:true,current:$current,
            completion:function(string $code,?\Closure $credentials)use($job,$current,&$credential):string{return $this->finish($job,$code,$current,$credentials,$credential);},
            attempted:static function(?string $revision)use(&$credential):void{$credential=$revision;}, scheduled:true,turnLimit:$limit);}
        catch(ReadRefusal){$code='read_deferred';}
        catch(\Throwable $error){$code=ReadFailure::code($error);}
        return $this->finish($job,$code,$current,credential:$credential);
    }
    private function discover(object $queue, \Closure $guard): void
    {
        $rows=DB::table('domains_domains')->where('server_id',$queue->server_id)->select('id');
        // Discovery locks each holding, including fresh ones. Keep it ahead of claims without rescanning the account every minute.
        foreach(FairDueScan::rows('holding',(int)$queue->server_id,$rows,25) as $d){
            try{DB::transaction(function()use($queue,$guard,$d):void {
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
                // A failed lookup stops the job while a retryable record hold is open. Keep its attempts and resume the bounded policy.
                if(HoldingReadRetry::retryableHold($d)){
                    self::idle(self::current($d)->whereIn('safe_code',['records_incomplete','read_exception','read_no_evidence'])->where('tries','<',HoldingReadRetry::LIMIT),$this->clock->now()->getTimestamp())
                        ->update(['safe_code'=>'read_failed']);
                }
                // Records older than the last lookup must not wait for its next daily read. Only a future due time moves forward: an overdue one keeps its age, which claim() uses to stop starvation.
                if($this->observer->readsRecords()&&$d->status==='active'&&ObservationProjection::recordStatus($d,$this->clock->now())['stale']){
                    self::idle(self::current($d)->where('safe_code','refreshed'),$this->clock->now()->getTimestamp())
                        ->where('due_at','>',$this->clock->now()->getTimestamp())->update(['due_at'=>$this->clock->now()->getTimestamp()]);
                }
            });}catch(DecryptException $e){$this->unreadable((int)$d->id,$e);}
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
    public static function due(int $server, string $fingerprint, int $now): \Illuminate\Database\Query\Builder
    {
        return DB::table('domains_observation_work')->where('server_id',$server)
                ->where('account_fingerprint',$fingerprint)->where('due_at','<=',$now)->where('tries','<',28)->where('lease_until','<=',$now)
                ->where(function($q){$q->whereNull('safe_code')->orWhereNotIn('safe_code',HoldingReadRetry::STOPPED)
                    ->orWhereIn('safe_code',HoldingReadRetry::TRANSIENT);});
    }
    private function claim(object $queue, \Closure $guard, bool $registryOnly=false): ?object
    {
        return DB::transaction(function () use ($queue,$guard,$registryOnly): ?object {
            $guard((int)$queue->server_id);
            $now=$this->clock->now()->getTimestamp();
            $q=self::due((int)$queue->server_id,$queue->account_fingerprint,$now)
                ->when($registryOnly,fn($q)=>$q->where('safe_code','departure_registry'));
            // Acquisition completion marks its initial read before discovery. Select those jobs before the bounded
            // window so an older backlog cannot hide them. Due transient retries follow, before routine refreshes.
            // Work overdue by more than ROUTINE_WAIT ranks with initial reads by due time, so a steady stream of new
            // domains or retries can't starve a routine refresh.
            $starved=$now-self::ROUTINE_WAIT;
            // A first timeout ends a sweep. Give other names the start of the next minute, even if the
            // failed name still needs its first record read. It can retry in that minute if there is room.
            $due=$q->selectRaw("*, CASE WHEN safe_code = ? OR due_at < ? THEN 0
                WHEN safe_code IN (?, ?) AND tries = 1 AND due_at > ? THEN 3
                WHEN safe_code IN (?, ?, ?) THEN 1 ELSE 2 END AS read_priority",
                [self::INITIAL_READ,$starved,'read_failed','read_deadline',$now-60,...HoldingReadRetry::TRANSIENT])
                ->orderBy('read_priority')->orderBy('due_at')->orderBy('id')->limit(self::FIRST_READ_WINDOW)->lockForUpdate()->get();
            if ($due->isEmpty()) { return null; }
            $domains=Domain::whereIn('id',$due->pluck('domain_id'))->get()->keyBy('id');
            while($oldest=$due->first()){
                $job=(int)$oldest->due_at<$starved?$oldest:($due->first(fn($row)=>(int)$row->read_priority!==3&&self::firstRecordRead($domains->get($row->domain_id))) ?? $oldest);
                $d=$domains->get($job->domain_id);
                try {
                    if($d&&TransferPolling::ownsObservation($d)){DB::table('domains_observation_work')->where('id',$job->id)->delete();return null;}
                    if ($d && (!in_array($d->status,self::READ_STATUSES,true)||!ObservationEligibility::allows($d)||$d->account_fingerprint!==$job->account_fingerprint||$d->adoptionPending() || (int)$job->generation!==$d->authority_generation || $job->phase!==self::phase($d))) {
                        DB::table('domains_observation_work')->where('id',$job->id)->update(['safe_code'=>'superseded']); return null;
                    }
                } catch (DecryptException $e) {
                    // Saved data nobody can read proves nothing about this domain. Its work waits as it is and the next one gets the turn.
                    DB::table('domains_observation_work')->where('id',$job->id)->update(['claim'=>null,'lease_until'=>$now+3600]);
                    $this->unreadable((int)$job->domain_id,$e); $due=$due->where('id','!=',$job->id); continue;
                }
                $job->claim=bin2hex(random_bytes(16));
                DB::table('domains_observation_work')->where('id',$job->id)->update(['claim'=>$job->claim,'lease_until'=>$now+300,'tries'=>$job->tries+1]);
                return $job;
            }
            return null;
        });
    }
    private function unreadable(int $domain, DecryptException $e): void
    { (new RuntimeDiagnostics($this->clock))->attempt('holding',static fn()=>throw $e,$domain); }
    /** Pending initial read, preserved on local deferral until the registrar returns a result. */
    private const INITIAL_READ='initial_read';
    /** Limit the due rows locked together while selecting a first record read. */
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
        catch (DecryptException) { return false; }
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
        $d=Domain::findOrFail($job->domain_id);
        if($job->safe_code==='departure_recheck'&&DepartureChecks::suspected($d)){$p=$d->observation;$p['departure_check']['rechecked']=true;$d->update(['observation'=>$p]);}
        self::record($d,$job,DB::table('domains_observation_work')->where('id',$job->id)->where('claim',$job->claim),$code,$credential,$this->clock->now());
    }
    /** The one outcome rule for a completed read of the current work, scheduled or Sync now: a failed read extends the streak and the capped
     * tries, anything else ends the streak, and the work gets its next read. $work selects the row while the caller's lease still holds it, and
     * $credential is the configuration revision the read used. Runs in the caller's transaction. */
    public static function record(Domain $d, object $job, \Illuminate\Database\Query\Builder $work, string $code, ?string $credential, \DateTimeImmutable $at): void
    {
        $now=$at->getTimestamp(); $tries=(int)$job->tries+1;
        $code=HoldingReadRetry::scheduled($d,HoldingReadRetry::result($d,$code),$tries);
        $p=$d->observation??[];
        if(in_array($code,HoldingReadRetry::RECOVERABLE,true)){
            $prior=$p['read_retry']??[];$verifiedCredential=null;$streak=self::streak($prior,(int)$job->id);
            try{$a=Account::where('server_id',$d->server_id)->sole();$verifiedCredential=app(AccountBindings::class)->holdingCredentialRevision(AccountBindings::binding($a));}catch(\Throwable){}
            // A broken or replaced configuration must remain eligible for recovery after repair.
            $p['read_retry']=['work_id'=>(int)$job->id,'credential'=>$credential!==null&&$credential===$verifiedCredential?$credential:null,'at'=>$at->format(DATE_ATOM),
                'auto_resumed'=>($prior['work_id']??null)===$job->id?($prior['auto_resumed']??false):false,
                'since'=>$streak['since']??$at->format(DATE_ATOM),'failures'=>($streak['failures']??0)+1];
            $d->update(['observation'=>$p]);
        } elseif(isset($p['read_retry']['since'])) {
            unset($p['read_retry']['since'],$p['read_retry']['failures']);$d->update(['observation'=>$p]);
        }
        if(DepartureChecks::suspected($d)){$work->update([...DepartureChecks::schedule($d,$now),'claim'=>null,'lease_until'=>0,'tries'=>0]);return;}
        $pending=$code==='healthy_pending'; $start=$pending?$d->operations()->where('action','transfer')->where('authority_generation',$d->authority_generation)->orderBy('id')->get()->first(fn($o)=>$o->acquisitionAttempt()?->sealed()&&in_array($o->state,OperationEvent::SENT,true))?->acquisitionStart()?->getTimestamp():null;
        $within=$start!==null&&$now<$start+7*86400;
        // A closed record gate still completed the ordinary core read. Keep its own code so stale-family discovery cannot wake it early.
        $coreRead=in_array($code,['refreshed','records_disabled'],true);
        $exhausted=$pending?(!$within||$tries>=28):(!$coreRead&&$tries>=5);
        $follow=($d->observation['followup']['state']??null)==='pending';
        $work->update([
            // Transient work past the limit keeps its daily retries (HoldingReadRetry::delay), so its count stays at the limit.
            'claim'=>null,'lease_until'=>0,'tries'=>$coreRead?0:(in_array($code,HoldingReadRetry::TRANSIENT,true)?min($tries,HoldingReadRetry::LIMIT):$tries),
            'due_at'=>$now+($pending?21600:($coreRead?($code==='refreshed'&&$follow?300:86400):HoldingReadRetry::delay($tries))),
            'safe_code'=>in_array($code,HoldingReadRetry::STOPPED,true)?$code:($exhausted?'budget_exhausted':$code)]);
    }
    public static function phase(Domain $d, ?array $saved=null): string
    { $follow=($saved??$d->observation?:[])['followup']??[]; return isset($follow['operation_key'])&&($follow['generation']??null)===$d->authority_generation?hash('sha256',$follow['operation_key']):'holding'; }
}
