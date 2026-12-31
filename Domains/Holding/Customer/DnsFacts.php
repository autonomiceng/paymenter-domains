<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Holding\Customer;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection,ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ChangeRequest, ManagementEvidence, ManagementProgress, ManagementSequence};
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord,OwnerRecords,RecordInventory};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\{DnsPage,DsState,OwnedDomain,RecordFamilies,RequestStatus};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
/** What the DNS records page needs beside the domain page. Both share one read of the domain's changes. */
final class DnsFacts
{
    /** Only a saved list the owner may manage can request a read on opening. */
    public static function canRead(Domain $d,OwnedDomain $page): bool
    {
        $dns=$page->management['dns']??[];
        return !$page->redemption && ($dns['saved']??false) && isset($dns['actions']['dns'])
            && empty($dns['progress']['pending']) && Profiles::of($d->registrar_key)?->readsSavedDnsOnEdit;
    }
    /** $sent: the save this page was opened after. When it failed, its record comes back in the form. */
    public static function page(OwnedDomains $owners,Domain $d,int $sent=0,bool $opening=false): ?DnsPage
    {
        return AccountPageReads::during(static function() use($owners,$d,$sent,$opening): ?DnsPage {
            $page=$owners->present($d);
            $available=isset($page->management['dns']['records']) || ($page->management['dns']['saved']??false)&&isset($page->management['srv']['records']);
            // The initial view and a refused draft can have no rows. Only confirmed records can be changed.
            return ($available&&!$page->redemption || $opening&&self::canRead($d,$page))?DnsPage::of($page,self::of($d,$page,$sent)):null;
        });
    }
    /** left: what an unfinished or failed save still asks for (OwnerRecords::left). ending: how a failed one ended. sending, moving, saved: as DnsPage takes them. */
    private static function of(Domain $d,OwnedDomain $page,int $sent): array
    {
        $progress=ManagementProgress::for($d);[$sending,$moving]=array_map(fn($setting)=>$progress[$setting]['pending']??false?$progress[$setting]:null,['dns','nameservers']);
        $now=ObservationProjection::nameservers($d)?->nameservers??[];
        if ($moving['sent']??false) {
            $profile=Profiles::of($d->registrar_key);
            $asked=ChangeRequest::nameservers($d->operations()->find($moving['id']))?:($profile?->nameservers??Profiles::FALLBACK_HOSTS);
            $free=$profile?->hostsDns($asked)??false;
            // A sync can read the new ones before the change is confirmed. Then nothing here is a previous one.
            $there=$free?$profile->hostsDns($now):!array_diff($now,$asked)&&!array_diff($asked,$now);
            $moving+=['now'=>$there?[]:$now,'new'=>$asked,'free'=>$free];
        }
        $ended=$sent?collect($progress)->first(fn($row)=>$row['id']===$sent&&!$row['pending']&&!($row['replaced']??true)):null;
        $op=$sending||$ended?$d->operations()->find($sending['id']??$sent):null;$undone=$ended&&$op->state!=='succeeded'?$op->action:null;
        $left=$sending||in_array($undone,['dns','srv'],true)?rescue(fn()=>OwnerRecords::left($op,array_map(DnsRecord::row(...),$page->management[$op->action]['records']??[])),[[],[],false]):null;
        return ['registrar'=>$d->registrar_key,'sending'=>$sending,'moving'=>$moving,'left'=>$left,'ending'=>$left&&!$sending?self::ending($op,$ended['outcome'],$left[1]?'save':'delete',$left[2]):null,
            'saved'=>$page->management['dns']['saved']?self::saved($d,$page,$now,$undone==='nameservers'?(ManagementEvidence::unchanged($ended['outcome'])?'failed':'unconfirmed'):'saved'):null];
    }
    /** How a save ended without being saved, for what was still $asked. Only a recorded refusal is the registrar's. A sequence that ends early without one never sent its rest. */
    private static function ending(Operation $op,?string $outcome,string $asked,bool $partly): string
    {
        if ($partly&&$outcome!==RequestStatus::NOT_CONFIRMED) { return $asked.' left'; }
        return match($outcome) { RequestStatus::REFUSED=>$asked,RequestStatus::UNSENT=>'unsent',RequestStatus::NOT_CONFIRMED=>'unconfirmed',default=>ManagementSequence::plan($op->policy['management'])!==null?'unsent':'unconfirmed' };
    }
    private static function saved(Domain $d,OwnedDomain $page,array $now,string $state): array
    {
        $wait=DsState::nameserversWait($d);
        $readOnSwitch=Profiles::of($d->registrar_key)?->readsSavedDnsOnEdit??false;
        $complete=!$readOnSwitch || isset($page->management['dns']['actions']['dns'],$page->management['dns']['records'],$page->management['srv']['records']);
        $history=[];
        if (!$complete && isset($page->management['dns']['actions']['dns']) && ($d->observation['record_failure']['identity']??null)!==ObservationRecords::identity($d)) {
            $inventory=ObservationRecords::withDnsHistory($d);
            foreach (['dns','srv'] as $kind) {
                $last=$inventory['families'][$kind]['last_good']??null;
                if (isset($page->management[$kind]['records']) || !isset($last['at'],$last['records'])) { continue; }
                $list=RecordInventory::family($kind,['state'=>'complete','records'=>$last['records']],$d->registrar_key,$d->domain);
                if ($list['state']==='complete') { $history[$kind]=$last; }
            }
        }
        return ['history'=>$history,'state'=>match($wait) { true=>'ds',false=>'unread',null=>$state,default=>'wait' },'wait'=>$wait,'readOnSwitch'=>$readOnSwitch,'ready'=>$complete&&$wait===null&&isset($page->management['nameservers']['actions']['nameservers']),
            'now'=>$now,'ours'=>RecordFamilies::dnsHost($d,$now)!=='other','new'=>(Profiles::of($d->registrar_key)?->nameservers??Profiles::FALLBACK_HOSTS)];
    }
}
