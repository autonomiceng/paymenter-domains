<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\DsRegistryPolicy;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords, ObservationWork};
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence;
/** Presentation only: an Off policy never certifies an empty DS inventory. */
final class DsState
{
    public const CUSTOMER='DS changes are not offered for this TLD yet. Contact support if you need DNSSEC.';
    public const STAFF='DS record changes are not supported for this TLD yet, so DNSSEC changes stay off.';
    /** The switch while nobody has read the domain's DS records: to the customer, and to staff, who can read them. */
    public const UNREAD='We couldn’t check DNSSEC. Try again, or open a ticket.', UNREAD_STAFF='We couldn’t check DNSSEC. Sync the domain and try again.',
        UNSIGNED='These nameservers don’t support DNSSEC. To use DNSSEC, choose nameservers that do.';
    /** A DS record blocks a switch, and our pages can't remove it (off): to the customer, and to staff. */
    public const REMOVE='Open a ticket to have the DS record removed before switching nameservers.',
        REMOVE_STAFF='Remove the DS record in the registrar account, then select Sync now before switching nameservers.';
    public static function off(Domain $d): bool
    { return $d->registrar_key==='namesilo'&&(new DsRegistryPolicy)->snapshot($d->domain)===null; }
    /** Why staff can't change DS records on this TLD, naming it; null when they can. */
    public static function refusal(Domain $d): ?string
    { return self::off($d)?($d->tld?str_replace('this TLD','.'.$d->tld,self::STAFF):self::STAFF):null; }
    /** What a switch of nameservers waits for: a DS record (true), DS records nobody read yet (false), or the day after the last one went.
     * Others can remember the record that long, and would refuse every answer from other nameservers. Null when nothing does. */
    public static function nameserversWait(Domain $d): \DateTimeImmutable|bool|null
    {
        $records=ObservationProjection::sections($d)['ds']['facts']['records']??null;
        if ($unread=$records===null) {
            // A DS record we have read stays known until a later whole list shows it is gone. It only blocks a switch and opens no edit.
            $saved=ObservationRecords::current($d);$ds=$saved['families']['ds']??[];
            $lists=[$ds['last_good']??[],empty($ds['records'])?[]:$ds+['at'=>$saved['at']]];
            foreach (ObservationProjection::confirmedReads($d)[0] as $item) { if (in_array($item['op']->action,['ds_add','ds_delete'],true)) { $lists[]=$item['read']['facts']+['at'=>$item['read']['at']]; } }
            usort($lists,static fn($a,$b)=>($a['at']??'')<=>($b['at']??''));$records=end($lists)['records']??null;
        }
        if ($records) { return true; }
        $removed=$d->operations()->where('action','ds_delete')->where('state','succeeded')->where('authority_generation',$d->authority_generation)
            ->where('account_fingerprint',$d->account_fingerprint)->latest('completed_at')->first()?->completed_at?->toImmutable()->modify('+1 day');
        return $removed>app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()?$removed:($unread?false:null);
    }
    /** What the customer reads for that wait. $off: this domain's DS changes are off. */
    public static function waitText(\DateTimeImmutable|bool $wait,bool $off=false): string
    {
        return match($wait) {
            true=>$off?self::REMOVE:'Remove the DS record in DNSSEC before switching nameservers.',false=>self::UNREAD,
            default=>'You can switch on '.StaffTime::local($wait->getTimestamp())->format('M j, Y \a\t g:i A T').'.',
        };
    }
    public static function owner(OwnedDomain $page,Domain $d,bool $eligible=false): OwnedDomain
    {
        if(!$eligible||$d->status!=='active'){return $page;}
        $management=$page->management;
        $progress=self::progress($d)['ds']??null;
        if(isset($management['ds'])&&$progress&&!($progress['settled']??false)){$management['ds']['progress']=$progress;}
        if(self::off($d)){$management['ds']=[...($management['ds']??[]),'label'=>'DNSSEC','off'=>true,'actions'=>[],'url'=>null,'reason'=>self::CUSTOMER,'progress'=>$progress,'records'=>ObservationProjection::sections($d)['ds']['facts']['records']??null];}
        $history=array_values(array_filter($page->progress,fn($row)=>($row['label']??null)!=='DNSSEC'));
        foreach($d->operations()->whereIn('action',['ds_add','ds_delete'])->where('authority_generation',$d->authority_generation)->where('account_fingerprint',$d->account_fingerprint)->orderByDesc('id')->limit(25)->get() as $op){
            $event=self::event($op,$d);$history[]=['label'=>'DNSSEC','state'=>$event['state'],'note'=>$event['text'],'date'=>$op->updated_at?->toIso8601String(),'retry'=>false,'by'=>(int)$op->authorized_by!==(int)$d->user_id?'Staff':null];
        }
        usort($history,fn($a,$b)=>strcmp($b['date']??'',$a['date']??''));
        return new OwnedDomain(...[...get_object_vars($page),'management'=>$management,'progress'=>$history]);
    }
    public static function progress(Domain $d): array
    {
        $rows=\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::for($d);
        if(isset($rows['ds']['id'])&&($op=$d->operations()->whereKey($rows['ds']['id'])->first())){
            $event=self::event($op,$d);$rows['ds']=[...$rows['ds'],'state'=>$event['state'],'text'=>$event['text'],'tone'=>$event['tone']];
        }
        return $rows;
    }
    public static function staff(Domain $d, bool $initialRead=false): array
    {
        if($d->status==='cancelled' && RecordFamilies::read($d,app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now())['cancelled_without_records']){
            // The Registrar records head says the registration was cancelled and there is nothing to check.
            return ['value'=>'Not applicable','tone'=>'gray','url'=>null,'demo'=>false,'help'=>null,'sub'=>null];
        }
        try{$records=ObservationProjection::sections($d)['ds']['facts']['records']??null;}catch(\Illuminate\Contracts\Encryption\DecryptException){$records=null;}
        $fact=['value'=>$records===null?'Unknown':($records===[]?'Off':'On'),'tone'=>'gray','url'=>null,'demo'=>false,'help'=>null,
            'sub'=>trim((($refusal=self::refusal($d))?$refusal.' ':'').($records===null?(in_array($d->status,['registration_pending','transfer_pending'],true)?'Records can be checked after registration or transfer finishes.':(\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::syncNow($d)?'Use Sync now to read them.':'')):($records===[]?'The registrar confirmed there are no DS records.':implode('; ',array_map(fn($ds)=>'Key tag '.$ds['key_tag'].', algorithm '.$ds['algorithm'].', digest type '.$ds['digest_type'].': '.$ds['digest'],$records)))))?:null];
        $progress=\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::for($d)['ds']??null;
        if($progress&&($op=$d->operations()->whereKey($progress['id'])->first())&&!($progress['settled']??false)){
            $event=self::event($op,$d,true);$fact['value']=$event['state'];$fact['tone']=$event['tone'];
            $fact['progress']=['text'=>$event['text'],'request'=>$op->id,'waiting'=>$progress['pending']??false,'tone'=>$event['tone']];
        }
        if($initialRead&&$records===null&&!isset($fact['progress'])){$fact['value']=Missing::NOT_READ;$fact['sub']=$refusal;}
        // A stopped read won't confirm DS records, so the row is a plain red Missing; the page notice names Resume sync.
        if($records===null&&!isset($fact['progress'])&&!self::off($d)&&ObservationWork::stopped($d)){$fact['value']=null;$fact['sub']=null;}
        return $fact;
    }
    public static function event(Operation $op,Domain $d,bool $staff=false): array
    {
        try{return self::readableEvent($op,$d,$staff);}catch(\Illuminate\Contracts\Encryption\DecryptException){return ['state'=>'Under review','tone'=>$staff?'warning':'info','text'=>$staff?'DS evidence cannot be read. Check request #'.$op->id.'.':'We’re checking this change.'];}
    }
    private static function readableEvent(Operation $op,Domain $d,bool $staff): array
    {
        $resolved=ManagementEvidence::resolved($op,$d);
        if($op->state==='succeeded'&&$resolved){
            $empty=$op->action==='ds_delete'&&(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementReadRecovery::latest($op)['facts']['records']??null)===[];
            return ['state'=>'Completed','tone'=>'success','text'=>$staff?($empty?'No DS records remain. A complete independent read confirmed the empty list.':'The exact record change and all other DS records were checked at the registrar.'):
                ($empty?'The registrar confirmed the last DS record was deleted. DNSSEC is Off.':'The registrar confirmed the DS change. Other records are unchanged.')];
        }
        if(in_array($op->state,['uncertain','held'],true)||$op->state==='succeeded'||$op->state==='rejected'&&!$resolved){
            return ['state'=>'Under review','tone'=>$staff?'warning':'info','text'=>$staff?'The result is not confirmed. Check request #'.$op->id.' before sending another change.':'We could not confirm the result yet.'];
        }
        if($op->state==='rejected'&&$resolved){return ['state'=>'Failed','tone'=>'danger','text'=>$staff?'Check request #'.$op->id.'.':'The registrar did not accept this change. Contact support.'];}
        $sealed=$op->managementAttempt()?->sealed()??false;
        if(!$sealed){return ['state'=>'Waiting','tone'=>'info','text'=>$staff?'Waiting for the registrar DS check. Nothing was sent. Check request #'.$op->id.'.':'Waiting for the DS check. Nothing was sent.'];}
        $slow=$op->created_at&&$op->created_at->getTimestamp()<=now()->getTimestamp()-30;
        return ['state'=>'Checking the result…','tone'=>'info','text'=>$staff?($slow?'Taking longer than usual. ':'Dispatch has not been confirmed. ').'Waiting for an independent registrar read. Check request #'.$op->id.'.':($slow?'Taking longer than usual.':'We’re checking this change with the registrar.')];
    }
}
