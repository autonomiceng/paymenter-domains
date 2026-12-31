<?php
// Adapted from Enom 444f31c management/paid privacy; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;
use Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\AuthCodeRecipient;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{ManagementDeferred, ManagementRequest, ManagementResult, ManagementStopped};
use Paymenter\Extensions\Servers\Domains\Management\Records\{GlueRecords, OwnerRecords};
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\BalanceReads;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomPurchaseSend, EnomWriteSend};
use Paymenter\Extensions\Servers\Domains\Data\{
    AccountBinding, Capabilities, Capability, Environment, RequestContext, Support,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, CanonicalName, ReadFailure, ReadRefusal};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, Profiles, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{Environment as WireEnvironment, ManagementCommand as M, ProtocolResult, ReadCommand as R, ResponseParser};
final class Management extends ManagementProtocol
{
    public function __construct(AccountBinding $binding, #[\SensitiveParameter] \Closure $exchange, private readonly bool $testManagement = false)
    { parent::__construct($binding, $exchange); }
    protected function changeAccepted(AccountBinding $current): bool
    { return !$this->testManagement || (new Accounts($current))->featureAccepted('management'); }
    protected function checkChange(AccountBinding $current, string $action, bool $correction): void
    {
        if (!$this->testManagement) { return; }
        $message = ($current->environment === Environment::Live ? 'Live' : 'TEST').' management acceptance required.';
        if (!$this->changeAccepted($current)) { throw new ManagementDeferred($message); }
        // The engine validates the original acquisition's funding, ownership and frozen correction link.
        if (!in_array($action, ['nameservers','lock','privacy_enable','privacy_disable','contacts','forwarding',
            'auth_code_email','dns','srv','ds_add','ds_delete','glue_add','glue_update','glue_delete'], true)
            && !($correction && $action === 'auto_renew_off')) {
            throw new \DomainException($message);
        }
    }
    protected function withinProviderReservation(Operation $op, \Closure $work): mixed
    {
        $enter = fn() => $work(EnomPurchaseSend::refusalGeneration());
        if (!$this->testManagement || !(new Accounts($this->binding))->featureEnabled('management')) { return $enter(); }
        if (!$this->matchesOperation($op)) { throw new WriteHeld('write_acceptance_required'); }
        return EnomWriteSend::run($this->binding, 'management', (int)$op->id, $enter);
    }
    protected function preparationRefusal(\Throwable $error, int $generation): ?string
    {
        if (!$this->testManagement) { return null; }
        if ($error instanceof CallRefused && $error->limit !== null) { return 'test_capacity'; }
        return EnomPurchaseSend::refusedSince($generation) ? 'test_capacity' : null;
    }
    public function observationCapabilities(): array
    { return RegistrarRegistry::observationCapabilities($this->binding->registrarKey); }
    public function capabilities(): Capabilities
    { return new Capabilities($this->binding, array_fill_keys(['nameservers','contacts','lock','privacy','dns','ds','glue','auto_renew_off','auth_code_email'],new Capability(Support::Supported))+['forwarding'=>new Capability(Profile::facts()->forwarding?Support::Supported:Support::Unsupported), 'auth_code_display'=>new Capability(Support::Unsupported)],Profile::PRIVACY); }
    public function validate(string $action, #[\SensitiveParameter] array $payload, string $name): array { return ManagementInput::validate($action,$payload,$name); }
    protected function origin(RequestContext $context, string $command): string { return WireEnvironment::from($this->binding->environment->value)->origin(); }
    protected function readCommands(): array { return array_map(fn($c)=>$c->value,[R::Info,R::Nameservers,R::Contacts,R::Lock,R::Privacy,R::Renewal,R::Hosts,R::Srv,R::Ds,R::HostStatus,R::Balance,R::Order]); }
    protected function validateRead(string $command, #[\SensitiveParameter] array $parameters): void { R::from($command)->validate($parameters); }
    protected function writeCommand(string $action): string
    {
        return (match($action){'nameservers'=>M::Nameservers,'contacts'=>M::Contacts,'lock'=>M::Lock,'auth_code_email'=>M::Email,'auto_renew_off'=>M::AutoRenew,
            'privacy_enable'=>M::Enable,'privacy_disable'=>M::Disable,'privacy_purchase'=>M::Purchase,'privacy_renew'=>M::Renew,'forwarding','dns'=>M::Dns,'srv'=>M::Srv,
            'ds_add'=>M::DsAdd,'ds_delete'=>M::DsDelete,'glue_add'=>M::GlueAdd,'glue_update'=>M::GlueUpdate,'glue_delete'=>M::GlueDelete,default=>throw new \DomainException('Unsupported action.')})->value;
    }
    private function parts(ManagementRequest $r): array
    { $p=CanonicalName::parse($r->name,[substr($r->name,strpos($r->name,'.')+1)]); return ['SLD'=>$p['sld'],'TLD'=>$p['tld']]; }
    private function get(ManagementRequest $r, RequestContext $c, R $cmd, ?array $p=null): ProtocolResult
    {
        $remaining=$c->budget->remaining();
        try { $reply=(new ResponseParser)->parse($cmd,$this->read($r,$c,$cmd->value,$p??$this->parts($r))); }
        catch (\Throwable $e) {
            if($cmd===R::Balance){BalanceReads::recordRead($this->binding,$c,$remaining,'preflight',error:$e);}
            throw $e;
        }
        if($cmd===R::Balance){
            BalanceReads::recordRead($this->binding,$c,$remaining,'preflight',Balance::read($reply));
        }
        // Every read reply passes here, so a failed one carries its cause whichever family read it.
        $c->requireReadSuccess($reply->failure());
        return $reply;
    }
    private function owned(ManagementRequest $r, RequestContext $c, ?ProtocolResult $v=null): void
    {
        $v??=$this->get($r,$c,R::Info); $d=$v->value('getdomaininfo.domainname'); $s=$v->value('getdomaininfo.status');
        $name=is_array($d)?($d['#text']??null):$d; $attr=is_array($d)?($d['@attributes']??[]):[]; $parts=$this->parts($r);
        $alias=$v->value('getdomaininfo.domainnameid'); $id=$attr['domainnameid']??$alias;
        if(!is_array($attr)||(isset($attr['sld'])&&strtolower($attr['sld'])!==$parts['SLD'])||(isset($attr['tld'])&&strtolower($attr['tld'])!==$parts['TLD'])
            ||(isset($attr['domainnameid'],$alias)&&$attr['domainnameid']!==$alias)||!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)){throw new \DomainException('Domain identity unknown.');}
        $owner=is_array($s)?($s['belongs-to']??null):null; if(is_array($owner)){$owner=$owner['#text']??null;}
        if($v->status!=='success'||!is_string($name)||strtolower($name)!==$r->name||!is_string($owner)||$id!==$r->providerId
            || !$this->binding->matches(new AccountBinding('enom',$this->binding->serverId,$this->binding->environment,$owner))) { throw new \DomainException('Owned domain identity required.'); }
    }
    /** Frozen Enom 444f31c snapshot/currentHostIp paths, through the existing bounded read seam. */
    public function discover(ManagementRequest $r, RequestContext $c, array $knownGlue = [], int $reservedReads = 0, int $maxGlueReads = 13): array
    {
        $out=parent::discover($r,$c);
        $this->owned($r,$c,$c->observationReply($r->name,R::Info->value));
        $out['glue']['records']=array_filter($knownGlue,fn($ip)=>$ip!=='');
        $lists=['dns'=>R::Hosts,'srv'=>R::Srv];
        $saved=$r->action==='saved_dns';
        if (!$saved && \Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns::delegation('enom',$r->payload()['nameservers']??[])===false) {
            $out['not_applicable']=array_keys($lists);
            $lists=[];
        }
        foreach ($lists+($saved?[]:['ds'=>R::Ds]) as $kind=>$command) {
            try {
                $v=$this->get($r,$c,$command);
                $out[$kind]=['state'=>'complete','records'=>ManagementRead::records($v,$kind,saved:$saved)];
            } catch (\Throwable $error) {
                // The two saved lists are independent. A refusal stops further calls but leaves a completed list usable.
                if ($saved && $error instanceof ReadRefusal && $out['dns']['state']==='complete') { return $out; }
                if ($error instanceof CaaRecords) { $out[$kind]['caa']=true; }
                if (!ReadFailure::family($out,$kind,$error)) { return $out; }
            }
        }
        if ($saved) { return $out; }
        $limit=max(0,min(13,$maxGlueReads,$c->budget->remaining()-$reservedReads));
        foreach (array_slice($knownGlue,0,$limit,true) as $host=>$prior) {
            try {
                $ip=ManagementRead::glue($this->get($r,$c,R::HostStatus,['CheckNSName'=>$host]),$host);
                if ($ip!==null) { \Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload::publicIp($ip); $out['glue']['records'][$host]=$ip; } else { unset($out['glue']['records'][$host]); }
                $out['glue']['checked'][]=$host;
            } catch (\Throwable $error) { $out['glue']['read_failed']=true; ReadFailure::family($out,'glue',$error); break; } // Retain partial history, never infer absence.
        }
        $candidates=array_keys($knownGlue);
        $out['glue']['candidates']=[...array_slice($candidates,$limit),...array_slice($candidates,0,$limit)];
        $hosts=$out['glue']['records'];
        if (count($hosts)>$limit) { $out['glue']['records']=array_slice($hosts,$limit,null,true)+array_slice($hosts,0,$limit,true); }
        return $out;
    }
    protected function preparationKeys(string $action, #[\SensitiveParameter] array $frozen, #[\SensitiveParameter] array $prepared): array
    {
        if ($action === 'glue_update') { return ['old_ip']; }
        if ($action === 'forwarding') { return ['records','preimage_digest']; }
        if ($action === 'srv') { return ['host_ids']; }
        if (!in_array($action, ['privacy_purchase', 'privacy_renew'], true)) { return []; }
        // Purchase target follows dispatch day; renewal target follows its frozen base.
        foreach ($action === 'privacy_purchase' ? ['base'] : ['base', 'expected'] as $field) {
            if (isset($frozen['privacy_terms'])
                && ($prepared['privacy_terms'][$field] ?? null) !== ($frozen['privacy_terms'][$field] ?? null)) { throw new \DomainException('Privacy obligation changed.'); }
        }
        return ['privacy_terms'];
    }
    public function prepare(ManagementRequest $r, RequestContext $c): array { return $this->preflight($r,$c,false); }
    public function billingTerms(ManagementRequest $r, RequestContext $c): array { return $this->preflight($r,$c,true); }
    private function preflight(ManagementRequest $r, RequestContext $c, bool $billing): array
    {
        $this->owned($r,$c); $p=$r->payload(); $a=$r->action;
        if ($a === 'auth_code_email') {
            $contacts = Contacts::read($this->get($r, $c, R::Contacts));
            $email = ($contacts['collected']['registrant'] ?? false) ? $contacts['contacts']['registrant']['email_address'] ?? null : null;
            AuthCodeRecipient::requireMatch($email, $p['recipient_digest'] ?? null);
        }
        // The domain can move after the last sync, so the list read here decides whether its DNS host can sign.
        if ($a==='ds_add' && Profile::facts()->unsigned(ManagementRead::nameservers($this->get($r,$c,R::Nameservers)))) { throw new ManagementStopped('ds_unsigned'); }
        if ($a==='forwarding') {
            $rows=ManagementInput::canonical('dns',ManagementRead::records($this->get($r,$c,R::Hosts),'dns'));
            if (!Profile::facts()->hostsDns(ManagementRead::nameservers($this->get($r,$c,R::Nameservers))) || OwnerRecords::pair($rows)!==$p['before']
                || !$p['before'] && (!Profile::facts()->spare($rows) || ManagementRead::records($this->get($r,$c,R::Srv),'srv'))) { throw new \DomainException(self::DNS_CHANGED); }
            $p['preimage_digest']=ManagementInput::digest($rows);
            $p['records']=array_values(array_diff_key($rows,OwnerRecords::redirects($rows)));
            if ($p['target']) { foreach (['@','www'] as $name) { $p['records'][]=['name'=>$name,'type'=>'URL','address'=>$p['target']]; } }
        }
        if ($r->approvedNameservers !== null) { $r->requireDelegation(ManagementRead::nameservers($this->get($r,$c,R::Nameservers))); }
        if ($switch = $r->approvedSwitch) {
            if (ManagementRead::records($this->get($r,$c,R::Ds), 'ds')) { throw new ManagementStopped('nameservers_ds'); }
            foreach ($switch['glue'] as $host=>$ip) {
                $current = ManagementRead::glue($this->get($r,$c,R::HostStatus,['CheckNSName'=>$host]), $host);
                if (!self::glueAsAsked($a, ['ip'=>$ip], $current)) {
                    throw new ManagementStopped('nameservers_glue');
                }
            }
            if ($zone = $switch['zone']) {
                foreach (['dns'=>R::Hosts, 'srv'=>R::Srv] as $family=>$command) {
                    $reply = $this->get($r,$c,$command);
                    try { $rows = ManagementRead::records($reply, $family, saved:true); }
                    catch (\DomainException) { throw new ManagementStopped('records_unavailable'); }
                    if (ManagementInput::digest($rows, $family) !== $zone[$family]) { throw new ManagementStopped('records_changed'); }
                }
            }
        }
        if(in_array($a,['dns','srv'],true)) {
            $rows=ManagementRead::records($this->get($r,$c,$a==='dns'?R::Hosts:R::Srv),$a,saved:true); $this->preparedRecords=[$a=>['records'=>$rows]];
            if (ManagementInput::digest($rows,$a) !== $p['preimage_digest']) {
                if ($r->approvedNameservers !== null) { throw new ManagementStopped('records_changed'); }
                throw new \DomainException('DNS preimage changed.');
            }
            if($a==='srv'){$p['host_ids']=SrvRecords::ids($rows,$p['records']);}
        }
        if(str_starts_with($a,'glue_')) {
            $old=ManagementRead::glue($this->get($r,$c,R::HostStatus,['CheckNSName'=>$p['host']]),$p['host']);
            $this->preparedRecords=['glue'=>['host'=>$p['host'],'ip'=>$old]];
            if(!self::glueAsAsked($a,$p,$old)&&($conflict=GlueRecords::conflict($a,$old))!==null){throw new ManagementStopped($conflict);}
            if($a==='glue_update'){$p['old_ip']=$old;}
        }
        if(str_starts_with($a,'privacy_')) {
            $v=$this->get($r,$c,R::Privacy); if($v->status!=='success'){throw new \DomainException('Privacy unknown.');} $s=ManagementRead::privacy($v);
            if($s['allowed']!==true||$s['exists']===null||($a==='privacy_purchase'?$s['exists']!==false:$s['exists']!==true)){throw new \DomainException('Privacy precondition unavailable.');}
            if(in_array($a,['privacy_purchase','privacy_renew'],true)) {
                if((!$billing&&$s['cost']===null)||($a==='privacy_renew'&&(!$s['expiry']||isset($p['privacy_terms'])&&$p['privacy_terms']['base']!==$s['expiry']))){throw new \DomainException('Privacy cost or expiry unknown.');}
                if(!$billing){$balance=Balance::read($this->get($r,$c,R::Balance,[]));
                    if($balance===null||\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney::compare($balance->amount,$s['cost'])<0){throw new \DomainException('Privacy balance unknown or insufficient.');}}
                $base=$a==='privacy_renew'?$s['expiry']:$c->now()->format('Y-m-d');
                $p['privacy_terms']=['base'=>$a==='privacy_renew'?$base:null,'expected'=>\Carbon\CarbonImmutable::parse($base)->addYearNoOverflow()->format('Y-m-d'),'cost'=>$s['cost']];
            }
        }
        return $p;
    }
    protected function apply(ManagementRequest $r, RequestContext $c): ManagementResult
    {
        $p=$r->payload(); $a=$r->action; $args=$this->parts($r); $extra=[];
        $cmd=M::from($this->writeCommand($a));
        if($a==='nameservers'){if(($p['use_default']??false)===true){$extra=['UseDNS'=>'default'];}else{foreach($p['nameservers'] as $i=>$v){$extra['NS'.($i+1)]=$v;}}}
        elseif($a==='lock'){$extra=['UnlockRegistrar'=>$p['locked']?0:1];}
        elseif($a==='auth_code_email'){$extra=['EmailEPP'=>'True','RunSynchAutoInfo'=>'True'];}
        elseif($a==='auto_renew_off'){$extra=['RenewFlag'=>0,'WPPSRenew'=>0];}
        elseif(str_starts_with($a,'privacy_')){$extra=['Service'=>'WPPS']; if(in_array($a,['privacy_purchase','privacy_renew'],true)){$extra+=['NumYears'=>1,'UseCreditCard'=>'no'];if($a==='privacy_purchase'){$extra+=['RenewName'=>0,'EmailNotify'=>0];}}}
        elseif($a==='contacts'){
            $map=['first_name'=>'FirstName','last_name'=>'LastName','organization_name'=>'OrganizationName','job_title'=>'JobTitle','address1'=>'Address1','address2'=>'Address2','city'=>'City','state_province'=>'StateProvince','postal_code'=>'PostalCode','country'=>'Country','email_address'=>'EmailAddress','phone'=>'Phone','phone_ext'=>'PhoneExt','fax'=>'Fax'];
            foreach($p['role']==='all'?['registrant','admin','tech','auxbilling']:[$p['role']] as $role){foreach($p['contact'] as $k=>$v){$extra[($role==='auxbilling'?'AuxBilling':ucfirst($role)).$map[$k]]=$v;} $extra[($role==='auxbilling'?'AuxBilling':ucfirst($role)).'Fax']??='';}
            if($p['role']!=='all'){$extra['ContactType']=strtoupper($p['role']);}
        } elseif($a==='srv'){$extra=SrvRecords::wire($p['records'],$p['host_ids']);}
        elseif($a==='dns'||$a==='forwarding'){
            foreach($p['records'] as $i=>$row){$n=$i+1; $extra+=['HostName'.$n=>$row['name'],'RecordType'.$n=>$row['type'],'Address'.$n=>$row['address']]+($row['type']==='MX'?['MXPref'.$n=>$row['mx_pref']]:[]);}
        } elseif(str_starts_with($a,'ds_')){$extra=['Alg'=>$p['ds']['algorithm'],'Digest'=>$p['ds']['digest'],'DigestType'=>$p['ds']['digest_type'],'KeyTag'=>$p['ds']['key_tag']];}
        elseif(str_starts_with($a,'glue_')){$args=[];$extra=match($a){'glue_add'=>['Add'=>'true','NSName'=>$p['host'],'IP'=>$p['ip']],'glue_update'=>['NS'=>$p['host'],'OldIP'=>$p['old_ip'],'NewIP'=>$p['ip']],default=>['NS'=>$p['host']]};}
        $ack=(new ResponseParser)->parse($cmd,$this->write($r,$c,$cmd->value,$args+$extra)); $id=$ack->value('orderid');
        if($a==='auth_code_email') { if($ack->status==='success'&&(Driver::flag($ack->value('infosynched'))===true||is_string($ack->value('eppemailmessage'))&&$ack->value('eppemailmessage')!=='')){$this->acknowledge($r,$c,['email_accepted'=>true]);} $this->owned($r,$c); return new ManagementResult(false,$ack->status==='success'&&(Driver::flag($ack->value('infosynched'))===true||is_string($ack->value('eppemailmessage'))&&$ack->value('eppemailmessage')!==''),[], $ack->status==='rejected'); }
        $facts=[]; if(in_array($a,['privacy_purchase','privacy_renew'],true)&&$ack->status==='success'&&R::validOrderId($id)){$facts['order_id']=$id;$this->acknowledge($r,$c,$facts);}
        $observed=isset($facts['order_id'])?new ManagementRequest($r->binding,$r->key,$r->name,$r->action,$p,$r->providerId,$facts['order_id']):$r;
        $refused=$ack->status==='rejected';
        if ($refused && in_array($a,['forwarding','privacy_enable','privacy_disable'],true)) { $this->acknowledge($r,$c,['refused'=>true]); }
        if ($a==='forwarding') { return $this->observe($r,$c); }
        try{$read=$this->observe($observed,$c);$ok=$read->confirmed;$refused=$refused||$read->refused;$facts+=$read->facts();}catch(\Throwable){$ok=false;}
        if(in_array($a,['privacy_purchase','privacy_renew'],true)){$ok=$ok&&isset($facts['order_id']);}
        // Enom answers every glue write in RegisterNameserver. A refused one is still done when the host is already as asked.
        if(str_starts_with($a,'glue_')){$ok=$ok&&($ack->status==='rejected'||$ack->status==='success'&&($ack->value('nssuccess')??$ack->value('registernameserver.nssuccess'))==='1');}
        return new ManagementResult($ok,false,$facts,$refused,$refused&&!$ok&&isset($facts['host'])?GlueRecords::conflict($a,$facts['ip']):null);
    }
    private static function glueAsAsked(string $action, array $p, ?string $ip): bool
    { return $action==='glue_delete'?$ip===null:($ip!==null&&inet_pton($ip)===inet_pton($p['ip'])); }
    public function observe(ManagementRequest $r, RequestContext $c): ManagementResult
    {
        $this->owned($r,$c);$p=$r->payload();$a=$r->action==='forwarding'?'dns':$r->action;$facts=[];$ok=false;$refused=false;
        $cmd=match($a){'nameservers'=>R::Nameservers,'contacts'=>R::Contacts,'lock'=>R::Lock,'auto_renew_off'=>R::Renewal,'dns'=>R::Hosts,'srv'=>R::Srv,'ds_add','ds_delete'=>R::Ds,default=>str_starts_with($a,'privacy_')?R::Privacy:(str_starts_with($a,'glue_')?R::HostStatus:null)};
        if(!$cmd){return new ManagementResult($a==='auth_code_email');} $v=$this->get($r,$c,$cmd,$cmd===R::HostStatus?['CheckNSName'=>$p['host']]:null);
        if($cmd!==R::HostStatus&&$v->status!=='success'){return new ManagementResult(false);}
        if ($a==='nameservers') {
            $profile=Profiles::of($this->binding->registrarKey);
            $actual=ManagementRead::nameservers($v); $desired=$p['nameservers']; sort($actual); sort($desired);
            $ok=($p['use_default']??false)===true ? $profile->hostsDns($actual)
                : ($actual===$desired || $r->approvedSwitch === null && $profile->hostsDns($actual) && $profile->hostsDns($desired));
            $facts=['nameservers'=>$actual];
        }
        elseif($a==='lock'){$state=Driver::flag($v->value('reg-lock'));$ok=$state===$p['locked'];$facts=['locked'=>$state];}
        elseif($a==='auto_renew_off'){$auto=Driver::autoRenew($v);$ok=$auto===false;$facts=['auto_renew'=>$auto];}
        elseif($a==='contacts'){
            $state=Contacts::read($v);$ok=$state!==null;
            foreach($p['role']==='all'?['registrant','admin','tech','auxbilling']:[$p['role']] as $role){if($p['role']==='all'&&$role!=='registrant'&&($state['collected'][$role]??null)===false){continue;}foreach($p['contact'] as $k=>$wanted){$read=trim($state['contacts'][$role][$k]??'');if($k==='email_address'?strcasecmp($read,$wanted)!==0:$read!==$wanted){$ok=false;}}}
            // Enom takes a role it does not keep, so nothing further can confirm the write: the request ends unconfirmed.
            $refused=$p['role']!=='all'&&($state['collected'][$p['role']]??null)===false;
            $facts=$state??[];
        }elseif(str_starts_with($a,'privacy_')){
            $facts=ManagementRead::privacy($v);$ok=$facts['allowed']===true&&$facts['exists']===true;
            if(in_array($a,['privacy_enable','privacy_disable'],true)){$ok=$ok&&$facts['enabled']===($a==='privacy_enable');}
            else{$expected=$p['privacy_terms']['expected']??null;$days=$expected&&$facts['expiry']?abs((int)(new \DateTimeImmutable($expected))->diff(new \DateTimeImmutable($facts['expiry']))->format('%r%a')):999;
                $ok=$ok&&($a==='privacy_purchase'?$days<=1:$days===0);
                $ok=$ok&&$r->orderId!==null&&ManagementRead::privacyOrder($this->get($r,$c,R::Order,['OrderID'=>$r->orderId]),$r->orderId,$r->name);}
        }elseif(str_starts_with($a,'glue_')){$ip=ManagementRead::glue($v,$p['host']);$ok=self::glueAsAsked($a,$p,$ip);$facts=['host'=>$p['host'],'ip'=>$ip];}
        else{$kind=str_starts_with($a,'ds_')?'ds':$a;$rows=ManagementRead::records($v,$kind);$facts=['records'=>$rows];$actual=ManagementInput::canonical($kind,$rows);
            if ($r->action==='forwarding') { $facts['unchanged']=ManagementInput::digest($rows)===$p['preimage_digest']; }
            if($kind==='ds'){$contains=in_array(ManagementInput::canonical('ds',[$p['ds']])[0],$actual,true);$ok=$contains===($a==='ds_add');}
            else{$ok=$actual===ManagementInput::canonical($kind,$p['records']);}}
        return new ManagementResult($ok,false,$facts,$refused);
    }
}
