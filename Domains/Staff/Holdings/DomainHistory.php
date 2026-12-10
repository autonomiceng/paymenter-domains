<?php
// Adapted from Enom 444f31c RequestsRelationManager; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{DepartedHistory,Labels,RequestFacts,RequestRows,Sheet,Staff,StaffDomainStatus,StaffReviewHistory};
use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\Missing;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Services\{HoldingDeparture,InvoiceMoney,StaffOperationReview};
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
/** One domain's history: registrar requests, staff holds, releases and renewal changes, customer auto-renew changes and departure reads, newest first. Read by the History tab and the Activity rail. */
final class DomainHistory
{
    private const HOLDINGS = ['stop' => 'Auto-renew turned off', 'resume' => 'Auto-renew turned on', 'reprice' => 'Renewal price updated', 'resume_observation' => 'Sync resumed'];
    /** @param-out array<int,RenewalAttempt> $renewals the renewals' attempt facts the rows were sorted by, for row(), steps() and trace()
     * @return list<Operation|array> */
    public static function entries(Domain $domain, ?array &$renewals = null): array
    {
        [$rows, $renewals] = self::operationEntries($domain);
        $holdings=[]; $audits=[];
        try { $holdings=$domain->renewal_policy['staff_holdings']??[]; } catch (\Throwable) {}
        $holdings=is_array($holdings)&&array_is_list($holdings)?array_filter($holdings,'is_array'):[];
        try { $audits=Audit::rows('domain',(int)$domain->id,'owner_auto_renew',100); }
        catch (\Throwable) { $audits=collect(); }
        try { $sync=$domain->observation['sync_history']??[]; } catch (\Throwable) { $sync=[]; }
        $sync=is_array($sync)?array_filter(array_slice($sync,-20),'is_array'):[];
        $ids=array_unique(array_filter([...array_map(fn(array $h)=>is_int($h['actor_id']??null)?$h['actor_id']:null,[...$holdings,...$sync]),...$audits->pluck('actor_id')->all()]));
        $names=$ids?User::query()->whereIn('id',$ids)->get(['id','first_name','last_name'])->mapWithKeys(fn(User $u)=>[$u->id=>trim($u->first_name.' '.$u->last_name)])->all():[];
        foreach (array_values($holdings) as $i=>$h) {
            // A confirmed departure reads as its saved outcomes, one row each.
            if (($h['action']??null)===HoldingDeparture::ACTION&&$domain->status==='departed') { array_push($rows,...DepartedHistory::rows($domain,$h,self::at($h['at']??null),$names[$h['actor_id']??0]??'Staff')); continue; }
            $rows[]=['__key'=>'holding-'.$i,'time'=>self::at($h['at']??null),'event'=>self::HOLDINGS[$h['action']??'']??'Renewal changed',
                'sub'=>is_string($h['reason']??null)&&$h['reason']!==(StaffOperationReview::ACTIONS[$h['action']??'']??null)?$h['reason']:null,'status'=>null,'by'=>$names[$h['actor_id']??0]??'Staff'];
        }
        foreach ($audits as $a) {
            $enabled=null; try { $enabled=Audit::details($a)['data']['enabled']??null; } catch (\Throwable) {}
            $rows[]=['__key'=>'audit-'.$a->id,'time'=>\Carbon\CarbonImmutable::parse($a->occurred_at,'UTC'),'event'=>$enabled===null?'Auto-renew changed':'Auto-renew turned '.($enabled?'on':'off'),
                'sub'=>null,'status'=>null,'by'=>$names[$a->actor_id]??'Customer'];
        }
        $events=['Sync requested','Sync retry scheduled','Domain synced',"Couldn't read all records",'Records not read',"Couldn't sync domain",'Sync stopped','Sync needs a check'];
        foreach (array_reverse($sync,true) as $i=>$entry) {
            if (!in_array($entry['event']??null,$events,true)) { continue; }
            $rows[]=['__key'=>'sync-'.$i,'__order'=>$i+1,'time'=>self::at($entry['at']??null),'event'=>$entry['event'],'sub'=>null,'status'=>null,
                'by'=>is_string($entry['actor_name']??null)&&$entry['actor_name']!==''?$entry['actor_name']:($names[$entry['actor_id']??0]??'Staff')];
        }
        // Registrar reads that found the domain missing from our account: the one that opened the review, then its rechecks.
        try { $reads=$domain->observation['departure_reads']??[]; } catch (\Throwable) { $reads=[]; }
        foreach (is_array($reads)?array_slice($reads,-\Paymenter\Extensions\Servers\Domains\Services\DepartureChecks::READS):[] as $i=>$read) {
            if (!is_array($read)||!is_int($read['at']??null)) { continue; }
            $rows[]=['__key'=>'departure-'.$i,'__order'=>$i+1,'time'=>(new \DateTimeImmutable())->setTimestamp($read['at']),'event'=>($read['recheck']??false)?'Recheck':'Registrar read',
                'sub'=>'Not in our registrar account.','status'=>$domain->status==='departed'?null:['label'=>'Under review','tone'=>'warning'],'by'=>'System'];
        }
        // Each row's time is read once, from the renewals' attempt facts already loaded, not on every comparison.
        $at=array_map(fn(Operation|array $r)=>($r instanceof Operation?self::when($r,$renewals[$r->id]??null):$r['time'])?->getTimestamp()??PHP_INT_MIN,$rows);
        $order=static fn(Operation|array $r)=>$r instanceof Operation?[$r->id,0]:[$r['__request']??0,$r['__order']??0];
        $keys=array_keys($rows);
        usort($keys,fn($a,$b)=>($at[$b]<=>$at[$a])?:($order($rows[$b])<=>$order($rows[$a])));
        return array_map(fn($k)=>$rows[$k],$keys);
    }
    /** @return array{0:list<Operation|array>,1:array<int,RenewalAttempt>} the rows and the renewals' attempt facts */
    private static function operationEntries(Domain $domain): array
    {
        $rows=DomainQueries::operations($domain)->with('invoice:id,status')->orderByDesc('id')->get()->all();
        Operation::loadAcquisitionAttempts($rows);
        Operation::loadManagementAttempts($rows);
        $departed=DepartedHistory::closed($domain);
        // One read of the renewals' attempt facts serves every Sent row.
        $renewals=RenewalAttempt::loaded(array_filter($rows,fn($op)=>$op->action==='renew'));
        foreach ($rows as $op) {
            if(is_array($op)){continue;}
            $renewal=$renewals[$op->id]??null;
            if(($sent=StaffReviewHistory::sendEvent($op,$renewal))!==null&&($at=StaffReviewHistory::sentAt($op,$renewal))!==null){
                $rows[]=['__key'=>'sent-'.$op->id,'__request'=>$op->id,'__order'=>101,'time'=>$at,'event'=>$sent,
                    'sub'=>'Request #'.$op->id.' '.Labels::action($op->action),'status'=>null,'by'=>'System'];
            }
            if($op->completed_at!==null&&in_array($op->state,['succeeded','rejected'],true)&&!in_array((int)$op->id,$departed,true)){
                $event=$op->state==='succeeded'&&in_array($op->action,['ds_add','ds_delete'],true)
                    ?\Paymenter\Extensions\Servers\Domains\Presentation\DsState::event($op,$domain,true)['state']:Labels::requestStatus($op)['label'];
                $rows[]=['__key'=>'ended-'.$op->id,'__request'=>$op->id,'__order'=>102,'time'=>$op->completed_at,'event'=>$event,
                    'sub'=>'Request #'.$op->id.' '.Labels::action($op->action),'status'=>null,'by'=>'System'];
            }
            try { $history=$op->policy['staff_actions']??[]; } catch (\Throwable) { continue; }
            if (!is_array($history)||!array_is_list($history)||count($history)>100) { continue; }
            // An order's first system hold is saved apart from staff_actions (StaffOperationReview::noteReturn).
            $first=$op->policy['first_hold']??null;
            if (is_array($first)&&($at=self::at($first['at']??null))!==null) {
                $rows[]=['__key'=>'first-hold-'.$op->id,'__request'=>$op->id,'__order'=>0,'time'=>$at,'event'=>'Put on hold','sub'=>'Request #'.$op->id.' '.Labels::action($op->action),'status'=>null,'by'=>'System'];
            }
            foreach ($history as $i=>$action) {
                // engine_hold: the system put the request back on hold, the same row the request History shows (StaffReviewHistory).
                if (!is_array($action)||!in_array($action['action']??null,['hold','release','resume_observation','engine_hold','refund'],true)||($action['phase']??null)!=='completed') { continue; }
                $rows[]=['__key'=>$action['action'].'-'.$op->id.'-'.$i,'__request'=>$op->id,'__order'=>$i+1,'time'=>self::at($action['at']??null),'event'=>match($action['action']){'hold'=>'Put on hold','release'=>'Hold released','resume_observation'=>'Sync resumed','engine_hold'=>'Back on hold','refund'=>'Cancelled'},
                    'sub'=>'Request #'.$op->id.' '.Labels::action($op->action),'status'=>null,'by'=>$action['action']==='engine_hold'?'System':(is_string($action['actor_name']??null)&&$action['actor_name']!==''?$action['actor_name']:'Staff')];
            }
            try {
                if($op->returnDecided()){
                    $original=ReceiptReturns::firstOnly($op,InvoiceMoney::project((int)$op->invoice_id));
                    if(ReceiptReturns::settled($op,$original)){
                        $summary=ReceiptReturns::summary($op,$original);$limit=RequestFacts::refundLimit($op,false);
                        // The return is timed when its money moved, automatic returns included.
                        $moved=\Paymenter\Extensions\Servers\Domains\Money\Returns\ReturnOutcome::of($op,$original)->movedAt();
                        $rows[]=['__key'=>'refund-'.$op->id,'__request'=>$op->id,'__order'=>103,'time'=>$moved===null?null:(new \DateTimeImmutable())->setTimestamp($moved),
                            'event'=>$summary[0]??'Credit added','sub'=>'Request #'.$op->id.' '.Labels::action($op->action).($limit===null?'':'. '.$limit),'status'=>null,'by'=>'System'];
                    }
                }
            } catch (\Throwable) { /* Unreadable payment evidence cannot hide the retained request history. */ }
        }
        return [$rows, $renewals];
    }
    public static function ordersOff(Domain $domain): bool
    { return !Account::where('server_id',$domain->server_id)->value('processing_enabled'); }
    /** A request row's time: when it was sent while it waits on the registrar (the request page's Sent row), else when it was created. */
    public static function when(Operation $op, ?RenewalAttempt $renewal = null): ?\DateTimeInterface
    { return StaffReviewHistory::startedAt($op,$renewal)!==null&&(in_array($op->state,['pending','uncertain'],true)||Operations::worker($op,$renewal?->attempt())!==null)?StaffReviewHistory::sentAt($op,$renewal):$op->created_at; }
    /** $renewal is the request's attempt facts from entries(); without it a renewal reads its own.
     * @return array{time:?\DateTimeInterface,event:string,sub:?string,status:?array,by:string} */
    public static function row(Operation|array $entry, Domain $domain, bool $ordersOff, ?RenewalAttempt $renewal = null): array
    {
        if (is_array($entry)) { return $entry; }
        $dsAction=in_array($entry->action,['ds_add','ds_delete'],true);
        $idle=false;
        if($dsAction&&$entry->state==='queued'&&$ordersOff){
            try { $idle=\Paymenter\Extensions\Servers\Domains\Services\ManagementEvidence::idle($entry); }
            catch (\Illuminate\Contracts\Encryption\DecryptException) { /* Unreadable evidence needs the DS review state. */ }
        }
        if($dsAction&&!$idle){
            $ds=\Paymenter\Extensions\Servers\Domains\Presentation\DsState::event($entry,$domain,true);
            return ['time'=>self::when($entry,$renewal),'event'=>'Request #'.$entry->id.' DNSSEC','sub'=>$ds['text'],'status'=>['label'=>$ds['state'],'tone'=>$ds['tone']],'by'=>self::requester($entry,$domain)];
        }
        $status=RequestFacts::status($entry,$ordersOff,$domain);
        $reason=$status['reason'];
        if ($entry->state==='queued'&&$ordersOff&&$reason!==null&&Operations::worker($entry)===null) { $reason=StaffDomainStatus::sentence($reason).RequestFacts::ordersStep($reason); }
        // Keep an evidence warning when the separate terminal event does not express it.
        if($entry->completed_at!==null&&in_array($entry->state,['succeeded','rejected'],true)
            &&$status['label']===Labels::requestStatus($entry)['label']){$status=null;}
        return ['time'=>self::when($entry,$renewal),'event'=>'Request #'.$entry->id.' '.Labels::action($entry->action),
            'sub'=>$reason,
            'status'=>$status,'by'=>self::requester($entry,$domain)];
    }
    /** The newest entries as Sheet::trace steps: the reason, then when and who.
     * $said is the page's status line, which names request $request: that request's reason is not said again.
     * $renewals are the renewals' attempt facts from entries(). */
    public static function steps(Domain $domain, array $entries, ?int $request = null, ?string $said = null, array $renewals = []): array
    {
        $off=self::ordersOff($domain);
        return array_map(function(Operation|array $entry) use($domain,$off,$request,$said,$renewals): array {
            $row=self::row($entry,$domain,$off,self::renewal($entry,$renewals));
            $sub=$row['sub']?StaffDomainStatus::sentence($row['sub']):null;
            if (self::repeatsHead($entry,$sub,$request,$said)) { $sub=null; }
            return Sheet::event($row['event'],$sub,$row['time']?->getTimestamp(),$row['by'],$row['status']['tone']??'gray',$row['status']['label']??null);
        },$entries);
    }
    /** The same steps as a panel trace, for the domain's Detail page rail. A step's word comes from its request status; a
     * staff note or sync event has no state of its own. */
    public static function trace(Domain $domain, array $entries, ?int $request = null, ?string $said = null, array $renewals = []): \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Trace
    {
        $off=self::ordersOff($domain); $trace=\Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Trace::make(\Paymenter\Extensions\Servers\Domains\Presentation\Reader::Staff);
        foreach ($entries as $entry) {
            $row=self::row($entry,$domain,$off,self::renewal($entry,$renewals));
            $sub=$row['sub']?StaffDomainStatus::sentence($row['sub']):null;
            if (self::repeatsHead($entry,$sub,$request,$said)) { $sub=null; }
            $label=$row['status']['label']??null;
            $state=$label===null?null:(\Paymenter\Extensions\Servers\Domains\Presentation\State::tryFrom(strtolower((string)preg_replace('/[^A-Za-z]+/','_',$label)))
                ??($entry instanceof Operation&&$label==='In progress'?RequestRows::state(['label'=>$label],$entry):\Paymenter\Extensions\Servers\Domains\Presentation\State::UnderReview));
            $reason=RequestRows::sentence($sub);
            $trace->step((string)$row['event'],$state,$row['time'],$row['by'],$reason!==null&&!\Paymenter\Extensions\Servers\Domains\Presentation\Fact::isWord($reason)?$reason:null);
        }
        return $trace;
    }
    /** Whether a row's reason sentence only repeats the head: $said is the page's status line, which names request $request.
     * Other requests, and every status, keep their words. */
    public static function repeatsHead(Operation|array $entry, ?string $sentence, ?int $request, ?string $said): bool
    { return $sentence!==null&&$said!==null&&$entry instanceof Operation&&(int)$entry->id===$request&&str_contains($said,$sentence); }
    /** An entry's attempt facts from the $renewals entries() gave: null for other rows and for a renewal left out as unreadable. */
    public static function renewal(Operation|array $entry, array $renewals): ?RenewalAttempt
    { return $entry instanceof Operation?$renewals[$entry->id]??null:null; }
    /** A management request names who asked for it. Everything else runs on its own. */
    private static function requester(Operation $op, Domain $domain): string
    {
        try { $managed=isset($op->policy['management']); } catch (\Throwable) { return 'System'; }
        if (!$managed) { return 'System'; }
        if ((int)$op->authorized_by===(int)$domain->user_id) { return 'Customer'; }
        $id=(int)$op->authorized_by;
        return once(fn()=>trim((string)User::query()->whereKey($id)->get(['first_name','last_name'])->first()?->name)?:'Staff');
    }
    private static function at(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)||str_contains($value,"\0")) { return null; }
        try { return new \DateTimeImmutable($value); } catch (\Throwable) { return null; }
    }
}
