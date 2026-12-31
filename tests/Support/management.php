<?php
// Synthetic Enom 444f31c management fixtures; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/management-attempts.php';
require __DIR__.'/reconciliation-fixture.php';
require_once __DIR__.'/reserved-fixtures.php';
use Illuminate\Support\Facades\{Cache,DB,Queue};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteFeatures;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Management;
Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());
$guard=new NativeDomainGuard(new HolderPricing(),$clock);$guard->boot();Queue::fake();
$management=new DomainManagement($bindings,$clock,new WriteFeatures(management:true),true);
$state=(object)['name'=>'','calls'=>[],'ns'=>['ns1.example.com','ns2.example.com'],'locked'=>true,'renew'=>false,'privacy'=>false,'enabled'=>false,'expiry'=>'2027-10-18',
    'cost'=>'8.00','balance'=>'100.00','dns'=>[],'srv'=>[],'ds'=>[],'glue'=>[],'contacts'=>[],'fault'=>'','afterWrite'=>null,'during'=>null,'apply'=>true,'srvId'=>500,'hostRecords'=>'true'];
$xml=static fn(string $cmd,string $body='')=>'<interface-response><Command>'.$cmd.'</Command><ErrCount>0</ErrCount><Done>true</Done>'.$body.'</interface-response>';
$wrongDomain = reservedFixtureName('example.net');
$exchange=static function(string $origin,string $command,array $p,int $timeout)use($state,$xml,$clock,$wrongDomain):string{
    same(0,DB::transactionLevel(),'Management network outside transaction');same('https://resellertest.enom.com/interface.asp',$origin,'Fixed test origin');expect($timeout>0&&$timeout<=25000,'Bounded timeout');
    $state->calls[]=[$command,$p];if($state->during){$hook=$state->during;$state->during=null;$hook($command);}
    $read=\Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\ReadCommand::tryFrom($command)!==null;
    foreach($state->srv as &$row){$row['host_id']??=++$state->srvId;}unset($row);
    if($state->fault===$command){return 'malformed';}
    if(!$read&&$state->fault==='refused'){return '<interface-response><Command>'.$command.'</Command><ErrCount>1</ErrCount><Done>true</Done><RRPCode>524181</RRPCode><errors><Err1>Insufficient balance</Err1></errors></interface-response>';}
    // Recorded 2026-12-22: an existing host is refused whatever its address, and so is deleting one that is gone.
    if($command==='RegisterNameServer'&&isset($state->glue[$p['NSName']])){return '<interface-response><RegisterNameserver><NS>'.$p['NSName'].'</NS><IP>'.$p['IP'].'</IP></RegisterNameserver><RRPCode>200</RRPCode><RRPText>Command completed successfully</RRPText><Command>RegisterNameServer</Command><ErrCount>1</ErrCount><errors><Err1>This nameserver is already registered.</Err1></errors><responses><response><ResponseNumber>302158</ResponseNumber><ResponseString>Validation error; duplicate; nameserver name</ResponseString></response></responses><Done>true</Done></interface-response>';}
    if($command==='DeleteNameServer'&&!isset($state->glue[$p['NS']])){return '<interface-response><RegisterNameserver><NsSuccess>0</NsSuccess></RegisterNameserver><Command>DeleteNameServer</Command><ErrCount>1</ErrCount><errors><Err1>Nameserver registration failed due to error 545: Object does not exist; host with provided details not found</Err1></errors><responses><response><ResponseNumber>210285</ResponseNumber><ResponseString>Registry error; failed to update; nameserver(s)</ResponseString></response></responses><Done>true</Done></interface-response>';}
    if(!$read && $state->apply){
        if($command==='ModifyNS'){$state->ns=($p['UseDNS']??null)==='default'?['dns1.name-services.com','dns2.name-services.com']:array_values(array_filter($p,fn($k)=>preg_match('/^NS[0-9]+$/D',$k),ARRAY_FILTER_USE_KEY));}
        if($command==='SetRegLock'){$state->locked=$p['UnlockRegistrar']===0;}
        if($command==='SetRenew'){$state->renew=false;}
        if($command==='Contacts'){
            $map=['FirstName'=>'first_name','LastName'=>'last_name','OrganizationName'=>'organization_name','JobTitle'=>'job_title','Address1'=>'address1','Address2'=>'address2','City'=>'city','StateProvince'=>'state_province','PostalCode'=>'postal_code','Country'=>'country','EmailAddress'=>'email_address','Phone'=>'phone','PhoneExt'=>'phone_ext','Fax'=>'fax'];
            foreach(['Registrant','Admin','Tech','Auxbilling'] as $role){foreach($map as $wire=>$key){if(isset($p[($role==='Auxbilling'?'AuxBilling':$role).$wire])){$state->contacts[strtolower($role)][$wire]=$p[($role==='Auxbilling'?'AuxBilling':$role).$wire];}}}
        }
        if(in_array($command,['PurchaseServices','RenewServices'],true)){$state->privacy=true;$state->enabled=true;$state->expiry=\Carbon\CarbonImmutable::parse($command==='PurchaseServices'?$clock->now()->format('Y-m-d'):$state->expiry)->addYearNoOverflow()->format('Y-m-d');}
        if($command==='EnableServices'){$state->enabled=true;}if($command==='DisableServices'){$state->enabled=false;}
        if($command==='SetHosts'){$state->dns=[];for($i=1;isset($p['HostName'.$i]);$i++){$state->dns[]=['name'=>$p['HostName'.$i],'type'=>$p['RecordType'.$i],'address'=>$p['Address'.$i],'mx_pref'=>$p['MXPref'.$i]??10];}}
        if($command==='SetDomainSRVHosts'){
            // Recorded 2026-12-22: a row without a HostID is new unless identical. When any row is new, a record whose ID was left out stays, without an error.
            $old=array_column($state->srv,null,'host_id');$next=[];$added=false;
            for($i=1;isset($p['Service'.$i]);$i++){
                [$protocol,$name]=explode('.',$p['Protocol'.$i],2)+[1=>''];
                $row=['service'=>$p['Service'.$i],'protocol'=>strtolower($protocol),...($name===''?[]:['name'=>$name]),'target'=>$p['Target'.$i],'priority'=>$p['Priority'.$i],'weight'=>$p['Weight'.$i],'port'=>$p['Port'.$i]];
                $same=array_key_first(array_filter($old,static fn($r)=>array_diff_key($r,['host_id'=>1])==$row));$id=$p['HostID'.$i]??$same;
                if($id===null){$id=++$state->srvId;$added=true;}$next[$id]=$row+['host_id'=>$id];
            }
            $state->srv=array_values($added?$next+$old:$next);
        }
        if($command==='AddDnsSec'){$state->ds[]=['algorithm'=>$p['Alg'],'digest'=>$p['Digest'],'digest_type'=>$p['DigestType'],'key_tag'=>$p['KeyTag']];}if($command==='DeleteDnsSec'){$state->ds=[];}
        if($command==='RegisterNameServer'){$state->glue[$p['NSName']]=$p['IP'];}if($command==='UpdateNameServer'){$state->glue[$p['NS']]=$p['NewIP'];}if($command==='DeleteNameServer'){unset($state->glue[$p['NS']]);}
    }
    $body=match($command){
        'GetDomainInfo'=>'<GetDomainInfo><DomainName DomainNameID="456">'.$state->name.'</DomainName><Status><Belongs-To>'.($state->fault==='owner'?'another-account':'account-enom').'</Belongs-To></Status></GetDomainInfo>',
        'GetOrderDetail'=>'<Order><OrderID>'.($state->fault==='order_id'?'7002':$p['OrderID']).'</OrderID><Result>true</Result><OrderDetail><Description>'.($state->fault==='order_domain'?$wrongDomain:$state->name).'</Description><Status>'.($state->fault==='order_pending'?'pending':'successful').'</Status><OrderStatus>closed</OrderStatus><Quantity>'.($state->fault==='order_term'?'2':'1').'</Quantity></OrderDetail></Order>',
        'GetRegLock'=>'<Reg-Lock>'.(int)$state->locked.'</Reg-Lock>', 'GetRenew'=>'<RenewName>'.(int)$state->renew.'</RenewName>',
        'GetWPPSInfo'=>'<GetWPPSInfo><WPPSAllowed>1</WPPSAllowed><WPPSExists>'.(int)$state->privacy.'</WPPSExists><WPPSEnabled>'.(int)$state->enabled.'</WPPSEnabled><WPPSAutoRenew>0</WPPSAutoRenew><WPPSExpDate>'.$state->expiry.'</WPPSExpDate><WPPSPrice>'.$state->cost.'</WPPSPrice></GetWPPSInfo>',
        'GetBalance'=>'<AvailableBalance>'.$state->balance.'</AvailableBalance>',default=>''};
    if($command==='GetDNS'){foreach($state->ns as $i=>$ns){$body.='<dns>'.$ns.'</dns>';}}
    if($command==='GetContacts'){$body='<GetContacts>';foreach($state->contacts as $role=>$fields){$body.='<'.$role.'>';foreach($fields as $k=>$v){$body.='<'.$k.'>'.htmlspecialchars($v,ENT_XML1).'</'.$k.'>';}$body.='</'.$role.'>';}$body.='</GetContacts>';}
    if($command==='GetHosts'){$body='<DomainServices><HostRecords>'.$state->hostRecords.'</HostRecords></DomainServices>';foreach($state->dns as $row){$body.='<host><name>'.$row['name'].'</name><type>'.$row['type'].'</type><address>'.htmlspecialchars($row['address'],ENT_XML1).'</address><mxpref>'.$row['mx_pref'].'</mxpref></host>';}}
    if($command==='GetDomainSRVHosts'){$body='<srv-records>';foreach($state->srv as $row){$body.='<srv><hostid>'.$row['host_id'].'</hostid><hostname>_'.$row['service'].'</hostname><protocol>_'.strtoupper($row['protocol']).(isset($row['name'])?'.'.$row['name']:'').'</protocol><priority>'.$row['priority'].'</priority><weight>'.$row['weight'].'</weight><port>'.$row['port'].'</port><address>'.$row['target'].'</address></srv>';}$body.='</srv-records>';}
    if($command==='GetDnsSec'){$body='<success>true</success><DnsSecDataCount>'.count($state->ds).'</DnsSecDataCount><DnsSecData><result><ResponseCode>200</ResponseCode></result>';foreach($state->ds as $row){$body.='<KeyData><algorithm>'.$row['algorithm'].'</algorithm><digest>'.$row['digest'].'</digest><digesttype>'.$row['digest_type'].'</digesttype><keytag>'.$row['key_tag'].'</keytag></KeyData>';}$body.='</DnsSecData>';}
    if($command==='CheckNSStatus') {
        $host=$p['CheckNSName'];
        if(!isset($state->glue[$host])) { return file_get_contents(__DIR__.'/../fixtures/enom-checkns-absent.xml'); }
        // Keep the sanitized reply's structure; vary only the requested host and its fixture address.
        return str_replace(['ns-glue.example.test','<ipaddress>192.0.2.1</ipaddress>'],[$host,'<ipaddress>'.$state->glue[$host].'</ipaddress>'],file_get_contents(__DIR__.'/../fixtures/enom-checkns-created.xml'));
    }
    if(!$read&&$state->afterWrite){$hook=$state->afterWrite;$state->afterWrite=null;$hook($command);}
    if(!$read){$body.='<InfoSynched>true</InfoSynched><RegisterNameserver><NsSuccess>1</NsSuccess></RegisterNameserver><OrderID>7001</OrderID>';
        if($state->fault==='empty_ack'){$body='';}}
    return $xml($command,$body);
};
$holding=static function(string $name, ?\Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence $nameservers = null)use($prepare,$reconcile,$state,$exchange,$wrongDomain){
    if (class_exists(FixtureSetup::class, false)) { $fixtureTimer = new FixtureSetup; }
    expect($name !== $wrongDomain, 'Wrong-domain response remains distinct from the holding');
    [$original,$binding]=$prepare($name, 'accepted', $nameservers);same('succeeded',$reconcile->run($original->id)->state,'Real uniquely completed registration anchor');$d=$original->domain()->firstOrFail();
    $state->name=$name;$state->locked=true;$state->dns=[];$state->srv=[];$state->ds=[];$state->glue=[];$state->contacts=['registrant'=>['EmailAddress'=>$original->payload['contacts']['registrant']['email_address']??'']];$state->calls=[];$state->fault='';$state->afterWrite=null;$state->during=null;$state->apply=true;Cache::flush();
    return [$d,new Management($binding,$exchange),$original];
};
$seq=0;$key=static function()use(&$seq){return hash('sha256','management-'.++$seq);};
$submit=static function($d,$driver,string $action,array $payload=[])use($management,$user,$key){return $management->request($user,$d->id,$action,$payload,$key(),$driver);};
