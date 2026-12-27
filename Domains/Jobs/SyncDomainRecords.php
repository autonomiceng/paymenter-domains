<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Jobs;
use App\Models\{Notification,User};
use Illuminate\Bus\{Queueable,UniqueLock};
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\{ShouldQueue,ShouldBeUnique};
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue,SerializesModels};
use Illuminate\Support\Facades\{Cache,DB,Route};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{ReadDeferred, ReadFailure, ReadRefusal};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{
    DomainObservation, HoldingObservationWork, HoldingReadRetry,
};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationRecords,ReadNotices};
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** Registrar reads can outlive a web request, so manual sync uses the existing queue worker. */
final class SyncDomainRecords implements ShouldQueue,ShouldBeUnique
{
    use Dispatchable,InteractsWithQueue,Queueable,SerializesModels;
    public const TIMEOUT=300;
    public const UNIQUE_FOR=900;
    public const RUNNING='A scheduled registrar read is running for this domain.';
    public const WORKER='Sync now needs a database or Redis queue with retry_after above 300 seconds. Ask your site admin to check the queue worker, then try again.';
    public int $timeout=self::TIMEOUT;
    public int $uniqueFor=self::UNIQUE_FOR;
    public int $tries=1;
    public bool $failOnTimeout=true;
    public function __construct(public int $actor,public int $domain,public int $generation,public string $fingerprint,public bool $departure=false) {}
    public function uniqueId(): string { return 'domains-record-sync:'.$this->domain.':'.$this->generation.':'.$this->fingerprint; }
    private function pendingKey(): string { return $this->uniqueId().':pending'; }
    /** Bounded UI signal; no provider read or lock acquisition while rendering the page. */
    public static function pending(Domain $d): bool
    {
        $job=new self(0,(int)$d->id,$d->authority_generation,$d->account_fingerprint);
        return AccountPageReads::get(__METHOD__,$job->uniqueId(),static fn()=>Cache::has($job->pendingKey())||HoldingObservationWork::leased($d,app(Clock::class)->now()));
    }
    /** Last bounded completion notice, also shown beside the facts it did or did not refresh. */
    public static function result(Domain $d): ?array
    {
        $job=new self(0,(int)$d->id,$d->authority_generation,$d->account_fingerprint);
        $result=Cache::get($job->uniqueId().':result');
        // A later automatic read supersedes the manual partial result.
        if(($result['title']??null)===ReadNotices::RETRY_SCHEDULED){
            try { $held=ObservationRecords::held($d); }
            catch(\Throwable){return $result;}
            if(!$held){Cache::forget($job->uniqueId().':result');return null;}
        }
        return $result;
    }
    public static function latestFailedReadAt(Domain $domain): int
    {
        $at=0;
        foreach ($domain->observation['sync_history']??[] as $entry) {
            if (($entry['event']??null)===ReadNotices::LOOKUP_FAILED && is_string($entry['at']??null)) {
                $at=max($at,(int)strtotime($entry['at']));
            }
        }
        return $at;
    }
    public static function enqueue(int $actor,Domain $d,bool $departure=false): bool
    {
        $connection=config('queue.connections.'.config('queue.default'),[]);
        // A reservation must outlive the read; sync queues would still block the staff page.
        if (!in_array($connection['driver']??null,['database','redis'],true)||(int)($connection['retry_after']??0)<=self::TIMEOUT) { throw new \DomainException(self::WORKER); }
        $cache=config('cache.stores.'.config('cache.default').'.driver');
        if (!in_array($cache,['redis','database','memcached'],true)) { throw new \DomainException('Sync now needs a shared cache to prevent duplicate reads. Ask your site admin to configure Redis, database or Memcached cache, then try again.'); }
        if ($d->status!=='active') { throw new \DomainException('Domain is no longer active. Reload this page.'); }
        // The worker also yields to a live lease; this refusal only explains it before queueing.
        if (HoldingObservationWork::leased($d,app(Clock::class)->now())) { throw new \DomainException(self::RUNNING); }
        $job=new self($actor,(int)$d->id,$d->authority_generation,$d->account_fingerprint,$departure);
        $lock=app(UniqueLock::class);
        if (!$lock->acquire($job)) { return false; }
        // Dispatch directly after admission: PendingDispatch would try to acquire the same lock again.
        try { $job->tryHistory('Sync requested'); Cache::forget($job->uniqueId().':result'); Cache::put($job->pendingKey(),true,self::UNIQUE_FOR); app(Dispatcher::class)->dispatch($job); }
        catch (\Throwable $error) { Cache::forget($job->pendingKey()); $lock->release($job); throw $error; }
        return true;
    }
    public function handle(DomainObservation $observer): void
    {
        // A departure read names the review's own Check again button, which sits beside Sync now on that page.
        $again=$this->departure?'Check again':'Sync now';$retryAction=$this->departure?$again:$again.' again';
        try {
            if (!Staff::allows(User::find($this->actor),'admin.domains.manage')) { $this->notice('Sync stopped','The staff permission to sync this domain was removed.'); return; }
            $d=Domain::find($this->domain);
            if (!$d||$d->status!=='active'||$d->authority_generation!==$this->generation||$d->account_fingerprint!==$this->fingerprint) { $this->notice('Sync stopped','Domain changed. Reload its page before trying Sync now again.'); return; }
            $clock=app(Clock::class); $work=0; $claim=''; $lost=false;
            try {
                // Take the scheduler's lease so a scheduled read and this one never overlap; never take a live one.
                $lease=HoldingObservationWork::claimManual($d,$clock->now(),self::TIMEOUT);
                if ($lease===null) { $this->notice('Sync not started','A scheduled registrar read started first. Its result shows on this page.'); return; }
                [$work,$claim]=$lease;
                $current=function()use($work,$claim,$clock,&$lost):void {
                    if (!HoldingObservationWork::ownsManual($work,$claim,$clock->now())) { $lost=true; throw new ReadDeferred('Manual read lease lost.'); }
                };
                $before=self::recordFacts($d);
                $credential=null;$limit=null;
                try{$result=$observer->run($this->domain,$this->generation,$this->fingerprint,readRecords:true,current:$current,attempted:static function(?string $revision)use(&$credential):void{$credential=$revision;},
                    refused:static function(ReadRefusal $error)use($d,&$limit):void{$limit=HoldingReadRetry::reason($error->cause(),$d->registrar_key);});}
                catch(\Throwable $error){
                    // Our daily limit is no failed read.
                    if($limit!==null){$this->notice(ReadNotices::LOOKUP_FAILED,$limit);return;}
                    // While record checks are closed a failed lookup is thrown instead of returned. It still counts as a failed read.
                    $code=ReadFailure::code($error);if(!$lost&&in_array($code,HoldingReadRetry::TRANSIENT,true)){HoldingReadRetry::completedManually($d,$code,$claim,$credential);}
                    throw $error;
                }
                if($this->departure){$this->departure=false;app(\Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks::class)->registry($d->fresh());}
                if($result!=='read_deferred'){HoldingReadRetry::completedManually($d,$result,$claim,$credential);}
                if ($limit!==null) { $this->notice(ReadNotices::RECORDS_PARTIAL,$limit); return; }
                if ($result==='records_disabled') { $this->notice(ReadNotices::RECORDS_PAUSED,'Record checks are paused or not set up for this registrar account. Check the registrar account page, then use '.$retryAction.'.'); return; }
                $failed=ObservationRecords::held($d->refresh())||in_array($result,ReadFailure::CODES,true)||$result==='read_deferred';
                $retry=HoldingReadRetry::status($d);
                if($failed&&HoldingReadRetry::retryableHold($d)&&!$retry['read_stopped']&&$retry['next_read']!==null){
                    $this->notice(ReadNotices::RETRY_SCHEDULED,'Some settings could not be read; sync will retry automatically.');return;
                }
                if ($result==='domain_not_in_account') { $this->notice(ReadNotices::RECORDS_PARTIAL,'Domain is not in the registrar account. Check the assigned account or complete the transfer there, then use '.$again.'.'); return; }
                if (!$failed&&$result!=='refreshed') { $this->notice(ReadNotices::DRIFT,'The registrar read finished, but its facts differ from the saved domain. Check the domain and its open request.'); return; }
                if ($failed) { $this->notice(ReadNotices::RECORDS_PARTIAL,ObservationRecords::limitNotice($d)??'Open the domain and check the sync notice, then try '.$retryAction.'.'); }
                else {
                    $after=self::recordFacts($d);
                    $changed=array_filter(array_keys($before),fn($key)=>array_key_exists($key,$after)&&$before[$key]!==$after[$key]);
                    $this->notice('Domain synced','The saved records are up to date.',bell:false);
                    if ($changed) { $this->bell('Domain records changed',self::changedWords($changed)); }
                }
            } catch (\Throwable $error) {
                UnexpectedError::log($error,'record sync',$this->domain);
                // After its lease expires, the scheduler may claim the work, so this read must not save its result.
                if ($lost) { $this->notice('Sync stopped','The registrar read ran past its time limit. Press '.$retryAction.'.'); return; }
                $this->notice(ReadNotices::LOOKUP_FAILED,'Check the registrar account, then try '.$retryAction.'.');
            } finally {
                try{if($this->departure&&!$lost&&$work>0&&HoldingObservationWork::ownsManual($work,$claim,$clock->now())){app(\Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks::class)->registry($d->fresh());}}
                finally{HoldingObservationWork::releaseManual($work,$claim);}
            }
        } finally { Cache::forget($this->pendingKey()); }
    }
    public function failed(?\Throwable $error): void
    { Cache::forget($this->pendingKey()); $this->notice(ReadNotices::LOOKUP_FAILED,'The background read stopped. Ask your site admin to check the queue worker, then try '.($this->departure?'Check again':'Sync now again').'.'); }
    private function recordHistory(string $event): void
    {
        // Only this domain row is locked; no provider or financial work runs inside this transaction.
        DB::transaction(function()use($event):void {
            $d=Domain::whereKey($this->domain)->lockForUpdate()->first();
            if (!$d||$d->authority_generation!==$this->generation||$d->account_fingerprint!==$this->fingerprint) { return; }
            $p=$d->observation??[];$history=$p['sync_history']??[];
            $actor=User::find($this->actor);
            $p['sync_history']=array_slice([...$history,['event'=>$event,'actor_id'=>$this->actor,
                'actor_name'=>$actor?(trim($actor->first_name.' '.$actor->last_name)?:'Staff #'.$actor->id):null,
                'at'=>app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->format(DATE_ATOM)]],-20);
            $d->update(['observation'=>$p]);
        });
    }
    /** Activity history is secondary: an unreadable saved observation must not hide the sync result or block queueing. */
    private function tryHistory(string $event): void
    {
        try { $this->recordHistory($event); }
        catch (\Throwable $error) { report($error); }
    }
    /** Compare confirmed values only. Read times, history and newly confirmed families do not need a bell notice. */
    private static function recordFacts(Domain $d): array
    {
        $record=ObservationRecords::current($d); $facts=[];
        foreach (['families'=>'records','settings'=>'facts'] as $group=>$field) {
            foreach ($record[$group]??[] as $kind=>$family) {
                if (($family['state']??null)==='complete') { $facts[$group.'.'.$kind]=self::ordered($family[$field]??[]); }
            }
        }
        return $facts;
    }
    private const RECORDS=['settings.nameservers'=>'nameservers','settings.contacts'=>'contacts','settings.flags'=>'domain settings',
        'families.dns'=>'DNS records','families.srv'=>'SRV records','families.ds'=>'DS records','families.glue'=>'glue records'];
    /** Names the changed records, or sends staff to the domain when one has no name here. */
    public static function changedWords(array $changed): string
    {
        $names=array_intersect_key(self::RECORDS,array_flip($changed));
        return count($names)===count($changed)?ucfirst(collect($names)->join(', ',' and ')).' changed at the registrar.':'Registrar records changed. Open the domain to review them.';
    }
    private static function ordered(array $values): array
    {
        $list=array_is_list($values);
        foreach ($values as &$value) { if (is_array($value)) { $value=self::ordered($value); } } unset($value);
        if ($list) { usort($values,fn($a,$b)=>serialize($a)<=>serialize($b)); } else { ksort($values); }
        return $values;
    }
    private function notice(string $title,string $body,bool $bell=true): void
    {
        Cache::put($this->uniqueId().':result',compact('title','body'),self::UNIQUE_FOR);
        $this->tryHistory($title);
        if ($bell) { $this->bell($title,$body); }
    }
    private function bell(string $title,string $body): void
    {
        if (!Staff::allows(User::find($this->actor))) { return; }
        $route='filament.admin.resources.domains.view';
        // Several syncs can finish in a row, so each bell item names its domain. The page compares the cached title, so the title stays as is.
        $name=Domain::whereKey($this->domain)->value('domain');
        Notification::create(['user_id'=>$this->actor,'title'=>$title,'body'=>is_string($name)&&$name!==''?$name.': '.$body:$body,'url'=>Route::has($route)?route($route,['record'=>$this->domain]):null]);
    }
}
