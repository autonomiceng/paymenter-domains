<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord,OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
/** One list of a domain's DNS records, whatever lists its registrar keeps them in. */
final readonly class DnsPage
{
    /** @param list<array{key:string,row:array,action:?string,index:int,sending?:bool}> $list what the page shows, with a save that is not finished. action: the list a record is saved in, null for one we only show
     * @param list<array> $confirmed the same items as last read from the registrar. Only these are opened, changed and sent
     * @param ?array $sending a save that is not finished, as the domain page tells it (ManagementProgress)
     * @param ?array $moving a nameserver change that is not finished, so nobody knows yet whether these records are in use. Once it may have been sent, it carries now, new and free: the
     *   nameservers before it (none once the last read shows the new ones), the ones it asks for and whether those are the registrar's own
     * @param bool $partial one of the two separate lists could not be read
     * @param ?array{state:string,wait:\DateTimeImmutable|bool|null,ready:bool,now:array,new:array} $saved the switch to these records, null while they are in use */
    public function __construct(public OwnedDomain $domain, public array $list, private array $confirmed, public string $digest, private array $types, private bool $oneList,
        public bool $editable, public ?array $sending, public bool $full, public ?array $failed, public ?array $saved=null, public ?array $moving=null, public bool $partial=false) {}
    /** @param array $facts what the page knows beside the domain page (DnsFacts) */
    public static function of(OwnedDomain $page,array $facts): self
    {
        $dns=$page->management['dns'];$srv=$page->management['srv']??[];$list=[];
        foreach (['dns'=>$dns['records']??[],'srv'=>$srv['records']??[],''=>$dns['fixed']] as $action=>$rows) { foreach ($rows as $i=>$r) { $list[]=self::item(DnsRecord::row($r),$action?:null,$i); } }
        $confirmed=$list;$oneList=Profiles::of($facts['registrar'])?->separateSrv===false;$partial=RecordFamilies::srvUnread($facts['registrar'],$srv['records']??null);$full=count($list)>=OwnerRecords::LIMIT;
        $sending=$facts['sending'];$failed=null;
        if ($facts['left']) {
            [$gone,$made]=$facts['left'];$old=array_filter($list,fn($item)=>in_array($item['row'],$gone,true));
            if (!$sending) { if ($old||$made) { $failed=['key'=>reset($old)['key']??null,'row'=>$made[0]??reset($old)['row'],'failed'=>$facts['ending']]; } }
            else {
                // The new record stands in for the old one until the registrar answers.
                foreach ($made as $row) { if (!in_array($row,array_column($list,'row'),true)) { $list[]=self::item($row,null,-1); } }
                if ($made) { $list=array_diff_key($list,$old); }
                foreach ($list as &$item) { $item['sending']=in_array($item['row'],$made?:$gone,true); } unset($item);
            }
        }
        // Historical rows are absent from both the editor and the replacement list.
        foreach ($facts['saved']['history']??[] as $family) {
            foreach ($family['records'] as $row) { $list[]=self::item(DnsRecord::row($row),null,-1); }
        }
        usort($list,fn($a,$b)=>strnatcmp(DnsRecord::owner($a['row']),DnsRecord::owner($b['row']))?:strcmp($a['row']['type'],$b['row']['type']));
        $hosts=isset($dns['records']);
        $types=$hosts?array_filter($dns['types'],fn($type)=>$type!=='SRV'||!$partial):($partial?[]:['SRV']);
        // Unsupported hosts block replacement of their list, but not a separate, complete SRV list.
        if (array_column($dns['records']??[],'unsupported')) { $types=$oneList?[]:array_intersect($types,['SRV']); }
        $allowed=$hosts?isset($dns['actions']['dns']):isset($srv['records'],$srv['actions']['srv']);
        return new self($page,array_values($list),$confirmed,hash('sha256',($dns['digest']??'').($srv['digest']??'')),$types,$oneList,!$sending&&!$facts['moving']&&empty($dns['blocked'])&&$allowed,$sending,$full,$failed,$facts['saved'],$facts['moving'],$partial||!$hosts);
    }
    private static function item(array $row,?string $action,int $index): array
    { return ['key'=>substr(hash('sha256',serialize($row)),0,16),'row'=>$row,'action'=>$action,'index'=>$index]; }
    /** The whole list is only as recent as its older half. */
    public function asOf(): ?string
    {
        $times=[];
        foreach (['dns','srv'] as $kind) {
            $section=$this->domain->management[$kind]??[];
            $at=isset($section['records'])?($section['asOf']??null):($this->saved['history'][$kind]['at']??null);
            if (is_string($at) && strtotime($at)!==false) { $times[strtotime($at)]=$at; }
        }
        return $times?$times[min(array_keys($times))]:null;
    }
    public function hostsUnread(): bool
    { return !isset($this->domain->management['dns']['records']); }
    public function unsupported(): bool
    { return (bool)array_column($this->domain->management['dns']['records']??[],'unsupported'); }
    /** A saved record someone can edit, by its key. */
    public function entry(mixed $key): ?array
    { return collect($this->confirmed)->first(fn($item)=>$item['key']===$key&&$item['action']!==null); }
    /** The owner and type identify a set for comparison, never a row to write. */
    public static function recordSet(array $row): string
    { return substr(hash('sha256',serialize([DnsRecord::owner($row),$row['type']])),0,16); }
    public function matches(string $set): array
    { return array_values(array_filter($this->confirmed,fn($item)=>$item['action'] && self::recordSet($item['row'])===$set)); }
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
        if ($row['unsupported']??false) { return [$row['value'],'Unsupported record']; }
        return match($row['type']) {
            'CAA'=>[$row['flags'].' '.$row['tag'].' "'.addcslashes($row['value'], '"\\').'"',null],
            'SRV'=>[$row['value'].', port '.$row['port'],'Priority '.$row['priority'].', weight '.$row['weight']],
            'MX'=>[$row['value'],'Priority '.$row['priority']],default=>[$row['value'],null],
        };
    }
    public static function question(array $row,string $domain): string
    {
        $what='Delete the '.$row['type'].' record for '.ltrim(DnsRecord::owner($row).'.'.$domain,'.');
        return match($row['type']) {
            'CAA'=>$what.'?',
            'TXT'=>$what.' with the text '.\Illuminate\Support\Str::limit($row['value'],40,'…').'?',
            'MX'=>$what.' pointing to '.$row['value'].' with priority '.$row['priority'].'?',default=>$what.' pointing to '.self::value($row)[0].'?',
        };
    }
}
