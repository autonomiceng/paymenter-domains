<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,ManagementProtocol};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DnsFacts,OwnedDomains};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation,HoldingObservationWork};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\CallConsumer;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Http\{FormKeys,RawPost};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement,ManagementForms,OwnerFormValidation,OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsRecord,OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Presentation\{DnsPage,DomainPage};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Support\{AccountPageReads,UnexpectedError};
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
/** The DNS records page: one record at a time, saved as the whole list the engine takes. */
final readonly class OwnedDnsController
{
    public function __construct(private OwnedDomains $owners, private DomainManagement $management, private OwnerPorts $ports) {}
    public function show(Request $request,int $domain)
    {
        $d=$this->owners->owned($request->user(),$domain);
        $switch=$request->boolean('switch');
        $check=$switch || $request->boolean('check');
        $readFailed=false;
        if ($check && DnsFacts::canRead($d,$this->owners->present($d))) {
            $readFailed=!$this->read($d,$switch);
            if ($switch && $readFailed) { return redirect()->route('domains.domains.show',$domain)->withErrors(['owner_action'=>OwnerRecords::SAVED_UNAVAILABLE]); }
            $d=$this->owners->owned($request->user(),$domain);
        }
        return AccountPageReads::during(fn()=>$this->open($request,$d,$check,$readFailed));
    }
    private function read(Domain $d,bool $switch=false): bool
    {
        try {
            // Opening Edit during a slow read joins it. The observer rechecks freshness after acquiring the lock.
            Cache::lock('domains-saved-dns:'.$d->id,30)->block(15,
                fn()=>app(DomainObservation::class)->savedDns($d,CallConsumer::CustomerManagement,fresh:$switch));
            return true;
        } catch (\Throwable $error) {
            UnexpectedError::log($error,'saved DNS',$d->id,false);
            return false;
        }
    }
    private function open(Request $request,Domain $d,bool $checked,bool $readFailed)
    {
        $page=DnsFacts::page($this->owners,$d,$request->integer('sent'),opening:true);
        if (!$page) { return redirect()->route('domains.domains.show',$d->id); }
        $checking=!$checked && DnsFacts::canRead($d,$page->domain) && !app(DomainObservation::class)->recentLists($d);
        if ($checked && $page->hostsUnread() && !isset($page->domain->management['srv']['records'])) { $readFailed=true; }
        $entry=$page->entry($request->query('edit'));
        $types=$page->types(null);
        $form=match(true) {
            !$page->editable||!$types=>null,
            $page->failed!==null&&isset($types[$page->failed['row']['type']])=>$page->failed,
            $entry!==null&&(!$page->unsupported()||$entry['action']==='srv')=>['key'=>$entry['key'],'row'=>$entry['row'],'delete'=>$request->boolean('delete')],
            $request->boolean('add')&&!$page->full=>['key'=>null,'row'=>DnsRecord::blank(array_key_first($types))],
            default=>null,
        };
        $missing=!$checking && !$readFailed && !$form && ($request->has('edit') || $request->boolean('add'));
        $ask=!$form && $request->boolean('switch') && ($page->saved['ready']??false);
        return $this->page($request,$d,$page,$form,switch:$ask?'ask':null,
            said:$missing?'The list changed. Reload the page and choose a record again.':null,checking:$checking,readFailed:$readFailed);
    }
    public function save(#[\SensitiveParameter] Request $request,int $domain)
    {
        $d=$this->owners->owned($request->user(),$domain);$context='owner:'.$domain.':dns';$nonce=FormKeys::verify($request,$context);
        if (DepartureChecks::dnsStopped($d)!==null) { return redirect()->route('domains.domains.show',$domain)->withErrors(['owner_action'=>DepartureChecks::DNS_SAVE_STOPPED]); }
        // Read the action from the same body as the draft. Checking a draft cannot queue a change.
        try { $in=RawPost::body($request); }
        catch (\DomainException) { abort(422); }
        $check=($in['do']??null)==='check';$failed=false;
        if ($check && DnsFacts::canRead($d,$this->owners->present($d))) {
            $failed=!$this->read($d);
            $d=$this->owners->owned($request->user(),$domain);
        }
        $page=DnsFacts::page($this->owners,$d,opening:true);$row=$old=null;$type='A';$delete=false;$draft=[];
        if (!$page) { return redirect()->route('domains.domains.show',$domain)->withErrors(['owner_action'=>UnexpectedError::CUSTOMER]); }
        try {
            // Text records keep their spaces, so the body is read as it was sent.
            $row=is_array($in['record']??null)?array_filter($in['record'],is_string(...)):[];
            $key=$in['key']??'';
            abort_unless(is_string($key),422);
            $old=$page->entry($key);
            $delete=($in['do']??null)==='delete';$type=$row['type']??'';$type=isset(DnsRecord::TYPES[$type])?$type:'A';
            $set=is_string($in['set']??null)?$in['set']:'';
            $draft=['key'=>$key===''?null:$key,'set'=>$set,'row'=>DnsRecord::blank($type,$row)];
            $original=array_map(fn($v)=>is_string($v)?$v:'',['digest'=>$in['digest']??'','live'=>$in['live']??'']);
            $same=$page->digest===$original['digest'];
            $unread=$failed || ($page->partial && !$old && !isset($page->types(null)[$type]));
            if ($check || ($row && !$delete && $unread)) {
                $ready=!$unread && $same && ($key==='' || $old);
                if ($unread) { $draft+=$original; }
                if (!$ready && ($unread || $old || $key==='')) { $draft['said']=$unread?'Your edit isn’t saved yet.':OwnerRecords::CHANGED; }
                return $this->page($request,$d,$page,$draft,$ready?200:422,readFailed:$unread);
            }
            // Never infer an addition from a missing edit target. A different key requires the
            // explicit replacement button and the exact list on which that choice was offered.
            if ($row && !$delete && $key!=='' && !$old) {
                $matches=$page->matches($set);
                if (!$same || count($matches)!==1 || $matches[0]['key']!==($in['replace']??null)
                    || !isset($page->types($matches[0]['key'])[$type])) {
                    return $this->page($request,$d,$page,$draft,422);
                }
                $old=$matches[0];$draft['key']=$old['key'];
            } elseif (isset($in['replace'])) { throw new \DomainException(ManagementForms::RECORDS_REQUIRED); }
            if (($in['do']??null)==='switch') { return $this->use($request,$d,$page,$in,$nonce); }
            $srv=$old ? $old['action']==='srv' : ($row['type']??null)==='SRV'&&isset($page->types(null)['SRV']);
            if ($page->unsupported() && !$srv) {
                if (!$page->editable || ($in['do']??null)!=='remove_unsupported' || $page->digest!==($in['digest']??null)) {
                    throw new \DomainException(ManagementForms::RECORDS_REQUIRED);
                }
                FormKeys::consume($request,$context);
                $op=(new ManagementForms($this->management,$this->ports))->submit($request->user(),$d,'dns',
                    ['records'=>[],'remove_unsupported'=>'1','confirmed'=>'1','preimage_digest'=>$page->domain->management['dns']['digest']],$nonce);
                return redirect()->route('domains.domains.dns',[$domain,'sent'=>$op->id]);
            }
            // A new type shows its own fields first, still for the list the form was opened on. The script asks for them too. During a nameserver change the form says why it has no Save.
            if (!$delete&&$type!==($in['shown']??null)) { return $this->page($request,$d,$page,$draft+$original+($page->moving?['said'=>OwnerRecords::MOVING]:[])); }
            if (!$page->editable) { throw new \DomainException($page->sending||$page->moving?DomainManagement::PRIOR_UNRESOLVED:(string)$page->domain->changesRefused); }
            if ($same && ($delete?!$old:$old&&!array_diff_assoc($old['row'],$row))) { return redirect()->route('domains.domains.dns',$domain); }
            FormKeys::consume($request,$context);
            if (!$same || ($key!=='' && !$old)) { throw new \DomainException(ManagementForms::RECORDS_REQUIRED); }
            [$action,$records]=$page->change($old,$delete?null:['type'=>$type]+$row);
            $op=(new ManagementForms($this->management,$this->ports))->submit($request->user(),$d,$action,$records+['confirmed'=>'1'],$nonce);
            return redirect()->route('domains.domains.dns',[$domain,'sent'=>$op->id]);
        } catch (OwnerFormValidation $error) {
            // The reasons are about the record as it was read, so the form shows that reading: a pasted whole value in its parts. A text stays as typed, for its quotes keep the spaces inside.
            $wrong=[];foreach ($error->messages($d->domain,[],$d->registrar_key) as $field=>$text) { $wrong[substr(strrchr($field,'.'),1)]=$text; }
            return $this->page($request,$d,$page,['key'=>$old['key']??null,'row'=>DnsRecord::blank($type,($type==='TXT'?array_intersect_key($row,['value'=>true]):[])+DnsRecord::typed(['type'=>$type]+$row,$d->domain)),'errors'=>$wrong],422);
        } catch (HttpExceptionInterface $error) { throw $error; } catch (\Throwable $error) {
            // A delete whose record left the list has no form to come back to.
            $back=$row?DnsRecord::blank($type,$row):$old['row']??null;$said=self::said($error,$delete,($in['live']??null)===($page->saved?'1':'0')?!$page->saved:null,$page->moving!==null);
            UnexpectedError::log($error,'customer dns',$domain,$said===UnexpectedError::CUSTOMER);
            // The stored list is behind the registrar's, so every retry would be refused the same way: its next routine read comes now.
            if ($error->getMessage()===ManagementProtocol::DNS_CHANGED) { HoldingObservationWork::expedite($d,app(Clock::class)->now()); }
            return $this->page($request,$d,$page,$back?['key'=>$draft['key']??null,'set'=>$draft['set']??'','row'=>$back,'said'=>$said]:null,422,said:$back?null:$said);
        }
    }
    /** Why a save was refused here, before anything went to the registrar. $live says that the records came into use or went out of it since the form was opened, $moving that a nameserver change is not finished. */
    private static function said(\Throwable $error,bool $delete,?bool $live,bool $moving): string
    {
        return match(true) {
            $error instanceof ReadDeferred=>ManagementForms::REGISTRAR_BUSY,
            $error->getMessage()===ManagementForms::RECORDS_REQUIRED=>$delete?OwnerRecords::KEPT:match($live) { true=>OwnerRecords::NOW_LIVE,false=>OwnerRecords::NOT_LIVE,null=>OwnerRecords::CHANGED },
            $error->getMessage()===ManagementProtocol::DNS_CHANGED=>OwnerRecords::CHANGED,
            $error->getMessage()===OwnerRecords::FULL=>OwnerRecords::FULL,
            $error->getMessage()===DomainManagement::PRIOR_UNRESOLVED=>$moving&&!$delete?OwnerRecords::MOVING:OwnerRecords::WAITS,
            default=>DomainPage::HELD[$error->getMessage()]??UnexpectedError::CUSTOMER,
        };
    }
    /** The switch to the registrar's nameservers, for the records the question was asked about. */
    private function use(Request $request,Domain $d,DnsPage $page,array $in,string $nonce)
    {
        FormKeys::consume($request,'owner:'.$d->id.':dns');
        try {
            if (!($page->saved['ready']??false)) { throw new \DomainException(ManagementForms::RECORDS_REQUIRED); }
            if ($page->saved['readOnSwitch']) {
                try { app(DomainObservation::class)->savedDns($d,CallConsumer::CustomerManagement,fresh:true); }
                catch (\Throwable $error) {
                    UnexpectedError::log($error,'saved DNS',$d->id,false);
                    return redirect()->route('domains.domains.show',$d->id)->withErrors(['owner_action'=>OwnerRecords::SAVED_UNAVAILABLE]);
                }
                $page=DnsFacts::page($this->owners,$d);
                if (!$page) { return redirect()->route('domains.domains.show',$d->id)->withErrors(['owner_action'=>OwnerRecords::SAVED_UNAVAILABLE]); }
                if (!($page->saved['ready']??false)) { return $this->page($request,$d,$page,null,422); }
            }
            if ($page->digest!==($in['digest']??null)) {
                return $this->page($request,$d,$page,null,422,'changed');
            }
            $op=(new ManagementForms($this->management,$this->ports))->submit($request->user(),$d,'nameservers',['set'=>'registrar','confirmed'=>'1'],$nonce);
            return redirect()->route('domains.domains.dns',[$d->id,'sent'=>$op->id]);
        } catch (HttpExceptionInterface $error) { throw $error; } catch (\Throwable $error) {
            UnexpectedError::log($error,'customer dns switch',$d->id,true);return $this->page($request,$d,$page,null,422,'failed');
        }
    }
    private function page(Request $request,Domain $d,DnsPage $page,?array $form,int $status=200,?string $switch=null,?string $said=null,bool $checking=false,bool $readFailed=false)
    {
        $keys=['dns'=>FormKeys::issue($request,'owner:'.$d->id.':dns')];$storeMode=$page->domain->testEnvironment?app(Storefront::class)->testMode():false;
        // Until the requested editor opens, both the check and a manual retry need the original action.
        $intent=$form?[]:array_intersect_key($request->query->all(),array_flip(['edit','add','delete','sent']));
        return response(view('domains::dns',compact('intent','page','form','keys','storeMode','switch','said','checking','readFailed')),$status)->header('Cache-Control','no-store, private');
    }
}
