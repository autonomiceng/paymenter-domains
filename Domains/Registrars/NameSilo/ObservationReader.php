<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Illuminate\Support\Facades\{Cache,Crypt};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, RequestContext};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementPayload, ManagementRequest};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, ReadFailure};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
/** Reads DNS and DS on any nameservers: NameSilo keeps both while others answer. */
final class ObservationReader extends Management
{
    public function __construct(AccountBinding $binding, #[\SensitiveParameter] \Closure $exchange, private readonly bool $records = false)
    { parent::__construct($binding, $exchange); }
    public function observationCapabilities(): array
    { return RegistrarRegistry::observationCapabilities($this->binding->registrarKey,$this->records); }
    protected function writeCommand(string $action): string
    { throw new \DomainException('Observation reader is read-only.'); }
    protected function readCommands(): array
    { return $this->records ? parent::readCommands() : array_values(array_diff(parent::readCommands(),['dnsListRecords','dnsSecListRecords'])); }
    public function discover(ManagementRequest $r,RequestContext $c,array $knownGlue=[]): array
    {
        $this->binding->requireMatch($r->binding);$this->binding->requireMatch($c->binding);
        if (count($knownGlue)>50) { throw new \DomainException('Child-host history limit reached.'); }
        $facts=$this->owned($r,$c,$c->observationReply($r->name,'getDomainInfo'));
        $out=array_fill_keys(['dns','srv','ds'],['state'=>'unknown','records'=>[]]);
        $out['verification']=$facts['verification'];
        $out['glue']=['state'=>'partial','records'=>array_filter($knownGlue,fn($ip)=>$ip!=='')];
        $out['settings']=array_fill_keys(['nameservers','contacts','flags'],['state'=>'unknown','facts'=>[]]);
        try { $ns=ManagementPayload::nameservers(array_map(fn($row)=>$row['nameserver']??null,$facts['nameservers']??[]));
            $out['settings']['nameservers']=['state'=>'complete','facts'=>['nameservers'=>$ns]];
        } catch (\Throwable) {}
        if (!$this->records) { $out['not_applicable']=['dns','ds']; }
        $flags=array_intersect_key($facts,array_flip(['locked','privacy','auto_renew']));
        $out['settings']['flags']=['state'=>in_array(null,$flags,true)?'partial':'complete','facts'=>$flags+['forwarding'=>$facts['forwarding']]];
        $ids = array_map(static function (string $wire) use ($facts): ?string {
            $id = $facts['contact_ids'][$wire] ?? null;
            return is_int($id) || is_string($id) ? (string) $id : null;
        }, ['registrant'=>'registrant','admin'=>'administrative','tech'=>'technical','auxbilling'=>'billing']);
        $stamp = hash('sha256', json_encode($ids, JSON_THROW_ON_ERROR));
        $retain = $c->retainDiscovery;
        if (($retain['contacts'] ?? null) !== $stamp) { unset($retain['contacts']); }
        $out['retained_discovery'] = array_keys($retain);
        $reads=!$this->records?[]:['dns'=>function()use(&$out,$r,$c):void {
            $body=$this->read($r,$c,'dnsListRecords',['domain'=>$r->name]);self::reply($body,'dnsListRecords');
            $out['dns']=Dns::inventory($body,$r->name);
            // Separate lines, so a saved failure detail tells an unreadable or refused reply from rows we could not read.
            if ($out['dns']['state']==='unknown') { throw new \DomainException('DNS reply unreadable.'); }
            if ($out['dns']['state']!=='complete') { throw new \DomainException('DNS incomplete.'); }
        },'ds'=>function()use(&$out,$r,$c):void {
            $body=$this->read($r,$c,'dnsSecListRecords',['domain'=>$r->name]);self::reply($body,'dnsSecListRecords');
            $out['ds']=Ds::inventory($body);
            if ($out['ds']['state']!=='complete') { throw new \DomainException('DS incomplete.'); }
        }];
        $reads+=['glue'=>function()use(&$out,$r,$c):void {
            $reply=self::reply(Glue::preserveAddresses($this->read($r,$c,'listRegisteredNameServers',['domain'=>$r->name])),'listRegisteredNameServers');
            $out['glue']=['state'=>'complete','records'=>Glue::records($reply,$r->name)];
        },'contacts'=>function()use(&$out,$r,$c,$ids,$stamp):void {
            $contacts=[];$cache=[];
            foreach ($ids as $role=>$id) {
                if (!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)) { continue; }
                if (!isset($cache[$id])) {
                    $cache[$id] = $this->profile($r, $c, $id, $role==='registrant' && $out['verification']['required']);
                }
                $contacts[$role]=$cache[$id];
                $out['settings']['contacts']=['state'=>'partial','facts'=>['contacts'=>$contacts]];
            }
            if (count($contacts)!==4) { throw new \DomainException('Contacts incomplete.'); }
            foreach ($contacts as $contact) {
                foreach (array_diff(array_keys(ContactDetails::limits('namesilo')),['organization_name','address2']) as $field) {
                    if (trim($contact[$field])==='') { throw new \DomainException('Contacts incomplete.'); }
                }
            }
            $out['settings']['contacts']=['state'=>'complete', 'facts'=>['contacts'=>$contacts], 'profile_stamp'=>$stamp];
        }];
        foreach (array_diff_key($reads,$retain) as $family=>$read) { try { $read(); } catch (\Throwable $e) { if (!ReadFailure::family($out,$family,$e)) { break; } } }
        // A profile can change in place. Reuse a live registrant read, never a retained or shared address.
        if ($out['verification']['required'] && empty($out['read_ended'])) {
            $owner=$out['settings']['contacts']['facts']['contacts']['registrant']??null;
            if (isset($retain['contacts']) && $ids['registrant'] && $c->budget->remaining()) {
                try { $owner=$this->profile($r,$c,$ids['registrant'],true); }
                catch (LoginRefused|\PDOException $e) { throw $e; }
                catch (\DomainException|\RuntimeException) { $owner=null; }
            }
            $out['verification']['email']=$owner['email_address']??null;
        }
        return $out;
    }
    private function profile(ManagementRequest $r, RequestContext $c, string $id, bool $live=false): array
    {
        $key = null;
        if (!$live && $c->observationCredential !== null && $r->domainId !== null) {
            $utc = $c->now()->setTimezone(new \DateTimeZone('UTC'));
            $key = 'domains.namesilo.contact.'.hash('sha256', implode(':', [$this->binding->serverId, $this->binding->fingerprint,
                $c->observationCredential, $utc->format('Y-m-d'), $id]));
            $stored = rescue(static function () use ($key): ?array {
                $encrypted = Cache::get($key);
                return is_string($encrypted) ? Crypt::decrypt($encrypted) : null;
            }, report: false);
            if ($stored !== null && $stored['holding'] !== $r->domainId) { return $stored['contact']; }
        }
        $reply = self::reply($this->read($r, $c, 'contactList', ['contact_id'=>$id]), 'contactList');
        $contact = $this->contact($reply, $id);
        if ($key !== null && !in_array('', array_map('trim', array_diff_key($contact, array_flip(['organization_name', 'address2']))), true)) {
            $ttl = $utc->modify('tomorrow')->getTimestamp() - $utc->getTimestamp();
            rescue(static fn () => Cache::put($key, Crypt::encrypt(['holding'=>$r->domainId, 'contact'=>$contact]), $ttl), report: false);
        }
        return $contact;
    }

    private function contact(array $reply,string $id): array
    {
        $rows=$reply['contact']??null;
        if (is_array($rows)&&!array_is_list($rows)) { $rows=[$rows]; }
        if (!is_array($rows)||count($rows)!==1||!is_array($rows[0])||(string)($rows[0]['contact_id']??'')!==$id) { throw new \DomainException('Contact identity unavailable.'); }
        $map=['first_name','last_name','company','address','address2','city','state','zip','country','email','phone'];
        $contact=array_combine(array_keys(ContactDetails::limits('namesilo')),array_map(fn($k)=>$rows[0][$k]??null,$map));
        // Observation is descriptive: current write-validation policy must not erase a readable contact.
        foreach (ContactDetails::limits('namesilo') as $field=>$limit) {
            if (!is_string($contact[$field])||strlen($contact[$field])>$limit||preg_match('/[\\x00-\\x1f\\x7f]/',$contact[$field])) {
                throw new \DomainException('Contact fields unavailable.');
            }
        }
        return $contact;
    }
}
