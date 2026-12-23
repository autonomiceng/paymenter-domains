<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationProjection;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementEvidence,ManagementProgress,ManagementSequence};
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord,OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
/** One list of a domain's DNS records, whatever lists its registrar keeps them in. */
final readonly class DnsPage
{
    /** @param list<array{key:string,row:array,action:?string,index:int,sending?:bool}> $list what the page shows, with a save that is not finished. action: the list a record is saved in, null for one we only show
     * @param list<array> $confirmed the same items as last read from the registrar. Only these are opened, changed and sent
     * @param ?array $sending a save that is not finished, as the domain page tells it (ManagementProgress)
     * @param ?array $moving a nameserver change that is not finished, so nobody knows yet whether these records are in use. Once it may have been sent, it carries now, new and free: the
     *   nameservers before it (none once the last read shows the new ones), the ones it asks for and whether those are the registrar's own
     * @param bool $partial the registrar keeps SRV records apart and that list is unread, so nobody knows whether $list is all of them
     * @param ?array{state:string,wait:\DateTimeImmutable|bool|null,ready:bool,now:array,new:array} $saved the switch to these records, null while they are in use */
    public function __construct(public OwnedDomain $domain, public array $list, private array $confirmed, public string $digest, private array $types, private bool $oneList,
        public bool $editable, public ?array $sending, public bool $full, public ?array $failed, public ?array $saved=null, public ?array $moving=null, public bool $partial=false) {}
    /** $sent: the save this page was opened after. When it failed, its record comes back in the form. */
    public static function of(Domain $d,OwnedDomain $page,int $sent=0): ?self
    {
        $dns=$page->management['dns']??[];$srv=$page->management['srv']??[];if (!isset($dns['records'])||$page->redemption) { return null; }
        $list=[];
        foreach (['dns'=>$dns['records'],'srv'=>$srv['records']??[],''=>$dns['fixed']] as $action=>$rows) { foreach ($rows as $i=>$r) { $list[]=self::item(DnsRecord::row($r),$action?:null,$i); } }
        $confirmed=$list;$oneList=RegistrarRegistry::dnsDelta($d->registrar_key);$partial=RecordFamilies::srvUnread($d->registrar_key,$srv['records']??null);$full=count($list)>=OwnerRecords::LIMIT;
        $progress=ManagementProgress::for($d);[$sending,$moving]=array_map(fn($setting)=>$progress[$setting]['pending']??false?$progress[$setting]:null,['dns','nameservers']);
        if ($moving['sent']??false) {
            $asked=($d->operations()->find($moving['id'])->policy['management']['input']['nameservers']??[])?:RegistrarRegistry::nameservers($d->registrar_key);
            $now=ObservationProjection::nameservers($d)?->nameservers??[];$free=RegistrarRegistry::registrarDns($d->registrar_key,$asked);
            // A sync can read the new ones before the change is confirmed. Then nothing here is a previous one.
            $there=$free?RegistrarRegistry::registrarDns($d->registrar_key,$now):!array_diff($now,$asked)&&!array_diff($asked,$now);
            $moving+=['now'=>$there?[]:$now,'new'=>$asked,'free'=>$free];
        }
        $ended=$sent?collect($progress)->first(fn($row)=>$row['id']===$sent&&!$row['pending']&&!($row['replaced']??true)):null;
        $op=$sending||$ended?$d->operations()->find($sending['id']??$sent):null;$undone=$ended&&$op->state!=='succeeded'?$op->action:null;$failed=null;
        if ($sending||in_array($undone,['dns','srv'],true)) {
            [$gone,$made,$partly]=rescue(fn()=>OwnerRecords::left($op,array_column(array_filter($list,fn($item)=>$item['action']===$op->action),'row')),[[],[],false]);
            $old=array_filter($list,fn($item)=>in_array($item['row'],$gone,true));
            if (!$sending) { if ($old||$made) { $failed=['key'=>reset($old)['key']??null,'row'=>$made[0]??reset($old)['row'],'failed'=>self::ending($op,$ended['outcome'],$made?'save':'delete',$partly)]; } }
            else {
                // The new record stands in for the old one until the registrar answers.
                foreach ($made as $row) { if (!in_array($row,array_column($list,'row'),true)) { $list[]=self::item($row,null,-1); } }
                if ($made) { $list=array_diff_key($list,$old); }
                foreach ($list as &$item) { $item['sending']=in_array($item['row'],$made?:$gone,true); } unset($item);
            }
        }
        usort($list,fn($a,$b)=>strnatcmp(DnsRecord::owner($a['row']),DnsRecord::owner($b['row']))?:strcmp($a['row']['type'],$b['row']['type']));
        $types=array_filter($dns['types'],fn($type)=>$type!=='SRV'||!$partial);
        return new self($page,array_values($list),$confirmed,hash('sha256',$dns['digest'].($srv['digest']??'')),$types,$oneList,!$sending&&isset($dns['actions']['dns']),$sending,$full,$failed,
            $dns['saved']?self::saved($d,$page,$undone==='nameservers'?(ManagementEvidence::unchanged($ended['outcome'])?'failed':'unconfirmed'):'saved'):null,$moving,$partial);
    }
    /** How a save ended without being saved, for what was still $asked. Only a recorded refusal is the registrar's. A sequence that ends early without one never sent its rest. */
    private static function ending(Operation $op,?string $outcome,string $asked,bool $partly): string
    {
        if ($partly&&$outcome!==RequestStatus::NOT_CONFIRMED) { return $asked.' left'; }
        return match($outcome) { RequestStatus::REFUSED=>$asked,RequestStatus::UNSENT=>'unsent',RequestStatus::NOT_CONFIRMED=>'unconfirmed',default=>ManagementSequence::plan($op->policy['management'])!==null?'unsent':'unconfirmed' };
    }
    private static function saved(Domain $d,OwnedDomain $page,string $state): array
    {
        $wait=DsState::nameserversWait($d);
        return ['state'=>match($wait) { true=>'ds',false=>'unread',null=>$state,default=>'wait' },'wait'=>$wait,'off'=>DsState::off($d),'ready'=>$wait===null&&isset($page->management['nameservers']['actions']['nameservers']),
            'now'=>ObservationProjection::nameservers($d)?->nameservers??[],'new'=>RegistrarRegistry::nameservers($d->registrar_key)];
    }
    private static function item(array $row,?string $action,int $index): array
    { return ['key'=>substr(hash('sha256',serialize($row)),0,16),'row'=>$row,'action'=>$action,'index'=>$index]; }
    /** A saved record someone can edit, by its key. */
    public function entry(mixed $key): ?array
    { return collect($this->confirmed)->first(fn($item)=>$item['key']===$key&&$item['action']!==null); }
    /** The types to choose from. Records kept in a list of their own can't become another type in one save. */
    public function types(?string $key): array
    {
        $old=$this->entry($key);$types=array_filter($this->types,fn($type)=>!$old||$this->oneList||($type==='SRV')===($old['action']==='srv'));
        return array_map(fn($type)=>DnsRecord::TYPES[$type][0],array_combine($types,$types));
    }
    /** @return array{0:string,1:array} the list to save and its rows, with one record changed, added or, without a new row, deleted. */
    public function change(?array $old,?array $row): array
    {
        $action=$old['action']??($row['type']==='SRV'&&!$this->oneList?'srv':'dns');$records=[];
        foreach ($this->confirmed as $item) {
            if ($item['action']!==$action) { continue; }
            $next=$item===$old?$row:$item['row'];if ($next) { $records[]=$next+['_source'=>(string)$item['index']]; }
        }
        if (!$old) { $records[]=$row; }
        return [$action,['records'=>$records,'preimage_digest'=>$this->domain->management[$action]['digest']]];
    }
    /** The value as the list shows it, with its second line. */
    public static function value(array $row): array
    {
        return match($row['type']) {
            'SRV'=>[$row['value'].', port '.$row['port'],'Priority '.$row['priority'].', weight '.$row['weight']],
            'MX'=>[$row['value'],'Priority '.$row['priority']],default=>[$row['value'],null],
        };
    }
    public function question(array $row): string
    {
        $what='Delete the '.$row['type'].' record for '.ltrim(DnsRecord::owner($row).'.'.$this->domain->name,'.');
        return match($row['type']) {
            'TXT'=>$what.' with the text '.\Illuminate\Support\Str::limit($row['value'],40,'…').'?',
            'MX'=>$what.' pointing to '.$row['value'].' with priority '.$row['priority'].'?',default=>$what.' pointing to '.self::value($row)[0].'?',
        };
    }
}
