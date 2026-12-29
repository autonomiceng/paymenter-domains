<?php
// Enom 444f31c DNS/SRV/DS/glue scenarios; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require_once __DIR__.'/Support/reserved-fixtures.php';
require __DIR__.'/Support/management.php';
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\{ManagementInput as I,ManagementRead};
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Api\{ReadCommand,ResponseParser};
// Sanitized Enom TEST reply shapes; preserve the observed wire fields and their order.
foreach (['created'=>'192.0.2.1','updated'=>'198.51.100.1','absent'=>null] as $capture=>$ip) {
    $wire=file_get_contents(__DIR__.'/fixtures/enom-checkns-'.$capture.'.xml');
    $reply=(new ResponseParser)->parse(ReadCommand::HostStatus,$wire);
    same($ip,ManagementRead::glue($reply,'ns-glue.example.test'),'Sanitized Enom '.$capture.' child-host status');
    if ($ip!==null) {
        commerceReject(fn()=>ManagementRead::glue($reply,'ns-other.example.com'));
        foreach ([str_replace('<name>','<nsname>',str_replace('</name>','</nsname>',$wire)),str_replace('<ipaddress>'.$ip.'</ipaddress>','<ipaddress>not-ip</ipaddress>',$wire)] as $bad) {
            commerceReject(fn()=>ManagementRead::glue((new ResponseParser)->parse(ReadCommand::HostStatus,$bad),'ns-glue.example.test'));
        }
    }
}
[$d,$driver]=$holding(placeholderComFixtureName('manage-records-placeholder.com'));
$ds=['algorithm'=>13,'digest_type'=>2,'key_tag'=>123,'digest'=>str_repeat('A',64)];
$records=[['name'=>'@','type'=>'TXT','address'=>'  exact TXT spaces  ','mx_pref'=>10],['name'=>'mail','type'=>'MX','address'=>'mail.example.com.','mx_pref'=>5]];
$op=$submit($d,$driver,'dns',['records'=>$records,'preimage_digest'=>I::digest([])]);same('succeeded',$management->run($op->id,$driver)->state,'TXT/MX full replacement readback');same('  exact TXT spaces  ',$op->fresh()->managementAttempt()->reads[0]['facts']['records'][0]['address'],'TXT spaces preserved by parser');
$write=array_values(array_filter($state->calls,fn($v)=>$v[0]==='SetHosts'))[0][1];same(false,isset($write['MXPref1']),'Non-MX preference omitted');same(5,$write['MXPref2'],'MX exact preference');
Cache::flush();$rows=[['service'=>'sip','protocol'=>'tcp','target'=>'sip.example.com.','priority'=>0,'weight'=>5,'port'=>5060]];
$op=$submit($d,$driver,'srv',['records'=>$rows,'preimage_digest'=>I::digest([])]);same('succeeded',$management->run($op->id,$driver)->state,'SRV readback ignores provider host ID');
$write=array_values(array_filter($state->calls,fn($v)=>$v[0]==='SetDomainSRVHosts'))[0][1];same('TCP',$write['Protocol1'],'SRV protocol uppercase');expect(!isset($write['HostID1']),'A new SRV record has no ID to send');
// One save changes, adds and deletes, on the ID rules recorded at the TEST registrar. The name below the domain travels in the protocol.
$srvSave=function(array $want)use(&$d,&$driver,$submit,$management,$state):array{
    Cache::flush();$op=$submit($d,$driver,'srv',['records'=>$want,'preimage_digest'=>I::digest($state->srv,'srv')]);same('succeeded',$management->run($op->id,$driver)->state,'The whole SRV list reads back as asked');
    $calls=array_filter($state->calls,fn($v)=>$v[0]==='SetDomainSRVHosts');return end($calls)[1];
};
$srvSave([array_replace($rows[0],['priority'=>30])]);same([[30]],[array_column($state->srv,'priority')],'A changed SRV record replaces the old one');
$office=['service'=>'sip','protocol'=>'tcp','name'=>'office','target'=>'sip.example.com.','priority'=>10,'weight'=>5,'port'=>5060];$xmpp=array_replace($rows[0],['service'=>'xmpp','port'=>5222]);
same('TCP.office',$srvSave([$state->srv[0],$office])['Protocol2'],'_sip._tcp.office is saved on its own name');
$srvSave([$office,$xmpp]);same(['office',null],array_map(fn($r)=>$r['name']??null,$state->srv),'One save adds a record and deletes another');
$srvSave([$xmpp]);same(['xmpp'],array_column($state->srv,'service'),'A record left out is deleted');
same([],array_filter(array_keys($srvSave([])),fn($k)=>!in_array($k,['SLD','TLD'],true)),'Deleting the last SRV record sends no rows');same([],$state->srv,'No SRV record is left');
Cache::flush();$op=$submit($d,$driver,'dns',['records'=>[],'preimage_digest'=>I::digest($records)]);same(['succeeded',[]],[$management->run($op->id,$driver)->state,$state->dns],'The last DNS record can be deleted');
Cache::flush();$op=$submit($d,$driver,'ds_add',['ds'=>$ds]);same('succeeded',$management->run($op->id,$driver)->state,'DS exact tuple added');Cache::flush();$op=$submit($d,$driver,'ds_delete',['ds'=>$ds]);same('succeeded',$management->run($op->id,$driver)->state,'DS verified zero readback delete');
$parse=static fn($b)=> (new ResponseParser)->parse(ReadCommand::Ds,$xml('GetDnsSec',$b));
$tuple='<algorithm>13</algorithm><digest>'.str_repeat('a',64).'</digest><digesttype>2</digesttype><keytag>123</keytag>';
same([I::ds($ds)],ManagementRead::records($parse($tuple),'ds'),'Documented flat DS tuple');
foreach(['<success>true</success><DnsSecDataCount>0</DnsSecDataCount><DnsSecData><result><ResponseCode>200</ResponseCode></result><KeyData>'.$tuple.'</KeyData></DnsSecData>',
    '<success>true</success><DnsSecDataCount>2</DnsSecDataCount><DnsSecData><result><ResponseCode>200</ResponseCode></result><KeyData>'.$tuple.'</KeyData><KeyData>'.$tuple.'</KeyData></DnsSecData>',
    '<success>false</success>'.$tuple,'<success>true</success><DnsSecDataCount>1</DnsSecDataCount><DnsSecData><result><ResponseCode>500</ResponseCode></result><KeyData>'.$tuple.'</KeyData></DnsSecData>'] as $bad){commerceReject(fn()=>ManagementRead::records($parse($bad),'ds'));}
[$d,$driver]=$holding(placeholderComFixtureName('manage-preimage-placeholder.com'));$op=$submit($d,$driver,'dns',['records'=>$records,'preimage_digest'=>I::digest([])]);$state->dns=$records;same('held',$management->run($op->id,$driver)->state,'Stale full-list preimage refuses write');same(['GetDomainInfo','GetHosts'],array_column($state->calls,0),'Preimage failure never writes');
foreach([['dns',['records'=>[['name'=>'@','type'=>'CNAME','address'=>'missing-dot']],'preimage_digest'=>I::digest([])]],['srv',['records'=>[array_replace($rows[0],['port'=>65536])],'preimage_digest'=>I::digest([])]],['ds_add',['ds'=>array_replace($ds,['digest'=>str_repeat('a',63)])]],['ds_add',['ds'=>array_replace($ds,['algorithm'=>255])]]] as [$a,$p]){commerceReject(fn()=>I::validate($a,$p,$d->domain));}
[$d,$driver]=$holding(placeholderComFixtureName('manage-glue-placeholder.com'));$host='ns1.'.$d->domain;
foreach(['10.0.0.1','100.64.0.1','127.0.0.1','192.0.2.1','198.18.0.1','224.0.0.1','::1','::ffff:8.8.8.8','64:ff9b::808:808','64:ff9b:1::','64:ff9b:1:ffff:ffff:ffff:ffff:ffff','0064:FF9B:0001:ABCD:0000:0000:0A00:0001','2001:db8::1','3fff::','3fff:fff:ffff:ffff:ffff:ffff:ffff:ffff','2001::1','fc00::1','fe80::1','ff02::1','not-ip'] as $ip){commerceReject(fn()=>I::validate('glue_add',['host'=>$host,'ip'=>$ip],$d->domain));}
foreach(['64:ff9b:0:ffff::1','64:ff9b:2::1','3fff:1000::'] as $ip){same($ip,I::validate('glue_add',['host'=>$host,'ip'=>$ip],$d->domain)['ip'],'Adjacent prefix is not overblocked');}
commerceReject(fn()=>I::validate('glue_add',['host'=>'ns1.other-placeholder.com','ip'=>'8.8.8.8'],$d->domain));
$op=$submit($d,$driver,'glue_add',['host'=>strtoupper($host).'.','ip'=>'2606:4700:4700::1111']);same('succeeded',$management->run($op->id,$driver)->state,'Public IPv6 glue add and fresh status');
Cache::flush();$op=$submit($d,$driver,'glue_update',['host'=>$host,'ip'=>'8.8.8.8']);$state->during=static fn()=>Cache::put('domains-write-slot:'.$op->account_fingerprint,true,25);same('queued',$management->run($op->id,$driver)->state,'Glue slot race remains unsent');Cache::flush();same('succeeded',$management->run($op->id,$driver)->state,'Glue update retries fresh preparation');$write=array_values(array_filter($state->calls,fn($v)=>$v[0]==='UpdateNameServer'))[0][1];same('2606:4700:4700::1111',$write['OldIP'],'Fresh provider old IP sent');
Cache::flush();$op=$submit($d,$driver,'glue_delete',['host'=>$host]);same('succeeded',$management->run($op->id,$driver)->state,'dns.glue: Only exact 545 absence confirms deletion');
// The registrar's own address decides when the host exists or is gone, seen before the send or only in the refusal. Nothing is overwritten or tried again.
foreach([['Added already','glue_add','8.8.8.8','8.8.8.8',null,'succeeded','readback_confirmed',1],['Another address','glue_add','8.8.8.8','9.9.9.9',null,'rejected','glue_host_exists',0],
    ['Another address, found on sending','glue_add','8.8.8.8',null,'9.9.9.9','rejected','glue_host_exists',1],
    ['Deleted already','glue_delete',null,null,null,'succeeded','readback_confirmed',1],['Edited but gone','glue_update','8.8.8.8',null,null,'rejected','glue_host_gone',0]] as [$case,$action,$ip,$has,$appears,$end,$code,$sent]){
    Cache::flush();$state->glue=$has===null?[]:[$host=>$has];$op=$submit($d,$driver,$action,['host'=>$host]+($ip===null?[]:['ip'=>$ip]));$state->calls=[];
    $state->during=$appears===null?null:$hook=static function($command)use($state,$host,$appears,&$hook){if($command==='RegisterNameServer'){$state->glue[$host]=$appears;}else{$state->during=$hook;}};
    $done=$management->run($op->id,$driver);same([$end,$code,true],[$done->state,$done->safe_code,$done->completed_at!==null],$case);
    same($sent,count(array_filter($state->calls,fn($v)=>str_ends_with($v[0],'NameServer'))),$case.': writes');
    $now=$appears??$has;same([$now,$now],[$state->glue[$host]??null,$d->fresh()->observation['record_reads'][$host]['facts']['ip']],$case.': the domain has the registrar\'s address');
    $calls=$state->calls;$management->run($op->id,$driver);same($calls,$state->calls,$case.': ended');
    if($end==='rejected'){same($code==='glue_host_exists',str_contains(\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::for($d->fresh())['glue']['text'],$ip),$case.': only a host that exists tells the customer to edit it to the address they asked for');}
}
[$d,$driver]=$holding(placeholderComFixtureName('manage-glue-unknown-placeholder.com'));$state->fault='CheckNSStatus';$op=$submit($d,$driver,'glue_add',['host'=>'ns1.'.$d->domain,'ip'=>'8.8.8.8']);same('held',$management->run($op->id,$driver)->state,'Unknown host status never means absent');
foreach([['A','192.0.2.53'],['AAAA','2001:db8::53'],['CNAME','alias.example.com.'],['URL','https://example.com/path'],['FRAME','http://example.com/'],['MXE','198.51.100.53']] as [$type,$address]){same($address,DnsRecord::host(['name'=>'www','type'=>$type,'address'=>$address])['address'],'Source DNS type validated');}
same(I::digest($records),I::digest(array_reverse($records)),'DNS digest ignores provider row order');same(I::digest($rows,'srv'),I::digest([array_replace($rows[0],['host_id'=>99])],'srv'),'SRV digest ignores provider IDs');
$absent='<interface-response><Command>CheckNSStatus</Command><ErrCount>1</ErrCount><Done>true</Done><RRPCode>545</RRPCode><errors><Err1>Error 545 - Name server does not exist</Err1></errors><NsCheckSuccess>1</NsCheckSuccess><CheckNsStatus><IpAddress>8.8.8.8</IpAddress></CheckNsStatus></interface-response>';
commerceReject(fn()=>ManagementRead::glue((new ResponseParser)->parse(ReadCommand::HostStatus,$absent),'ns1.example.com'));
// Any other text there is an answer we don't know, so the list stays unread instead of empty.
foreach(['unavailable','False','0'] as $flag){commerceReject(fn()=>ManagementRead::records((new ResponseParser)->parse(ReadCommand::Hosts,$xml('GetHosts','<DomainServices><HostRecords>'.$flag.'</HostRecords></DomainServices>')),'dns'));}
foreach(['dns'=>'GetHosts','srv'=>'GetDomainSRVHosts'] as $kind=>$command){foreach(['','<unrelated/>'] as $missing){commerceReject(fn()=>ManagementRead::records((new ResponseParser)->parse(ReadCommand::from($command),$xml($command,$missing)),$kind));}}
same([],ManagementRead::records((new ResponseParser)->parse(ReadCommand::Hosts,$xml('GetHosts','<DomainServices><HostRecords>true</HostRecords></DomainServices>')),'dns'),'Explicit empty DNS supported');same([],ManagementRead::records((new ResponseParser)->parse(ReadCommand::Hosts,$xml('GetHosts','<DomainServices><EmailForwarding/><HostRecords/></DomainServices><HostRecordCount/><MxRecordCount/>')),'dns'),'A blank HostRecords with no host is the recorded empty list too');same([],ManagementRead::records((new ResponseParser)->parse(ReadCommand::Srv,$xml('GetDomainSRVHosts','<srv-records/>')),'srv'),'Explicit empty SRV supported');
// Provider spellings share one semantic DNS comparison and editor digest; text values remain exact.
$compressed=[['name'=>'WWW','type'=>'AAAA','address'=>'2001:db8:abcd::1','mx_pref'=>10]];
$expanded=[['name'=>'www','type'=>'AAAA','address'=>'2001:0DB8:ABCD:0000:0000:0000:0000:0001','mx_pref'=>10]];
same(I::canonical('dns',$compressed),I::canonical('dns',$expanded),'Equivalent IPv6 canonical tuples');
same(I::digest($compressed),I::digest($expanded),'Equivalent IPv6 editor digest');
expect(I::digest($compressed)!==I::digest([array_replace($compressed[0],['address'=>'2001:db8:abcd::2'])]),'Changed IPv6 is distinct');
foreach(['A','MXE'] as $type){same('192.0.2.53',I::canonical('dns',[['name'=>'@','type'=>$type,'address'=>'192.0.2.53']])[0]['address'],'IPv4 canonical family');}
$parseHosts=static function(array $rows)use($xml){$body='<DomainServices><HostRecords>true</HostRecords></DomainServices>';foreach($rows as $row){$body.='<host><name>'.$row['name'].'</name><type>'.$row['type'].'</type><address>'.htmlspecialchars($row['address'],ENT_XML1).'</address><mxpref>'.($row['mx_pref']??10).'</mxpref></host>';}return ManagementRead::records((new ResponseParser)->parse(ReadCommand::Hosts,$xml('GetHosts',$body)),'dns');};
foreach(['CNAME','MX'] as $type){
    $dotted=[['name'=>'mail','type'=>$type,'address'=>'Mail.Example.COM.','mx_pref'=>$type==='MX'?5:10]];
    $undotted=[array_replace($dotted[0],['address'=>'Mail.Example.COM'])];
    same($dotted,$parseHosts($undotted),'Provider '.$type.' root dot supplied before strict validation');
    commerceReject(fn()=>I::validate('dns',['records'=>$undotted,'preimage_digest'=>I::digest([])],'example.com'));
    foreach([' Mail.Example.COM','Mail.Example.COM ',"\tMail.Example.COM.\n"] as $target){same($dotted,$parseHosts([array_replace($dotted[0],['address'=>$target])]),'Provider '.$type.' surrounding whitespace trimmed');commerceReject(fn()=>DnsRecord::host(array_replace($dotted[0],['address'=>$target])));}
    foreach(['bad..example.com','mail.example.com..','-bad.example.com','bad-.example.com','bad_label.example.com','single',"mail.\texample.com", "mail.\nexample.com","mail.\x01example.com"] as $target){commerceReject(fn()=>$parseHosts([array_replace($dotted[0],['address'=>$target])]));commerceReject(fn()=>DnsRecord::host(array_replace($dotted[0],['address'=>$target])));}
    [$d,$driver]=$holding(placeholderComFixtureName('manage-provider-'.strtolower($type).'-placeholder.com'));
    $state->dns=$undotted;
    $op=$submit($d,$driver,'dns',['records'=>$dotted,'preimage_digest'=>I::digest($dotted)]);
    $state->afterWrite=static function($command)use($state,$undotted){if($command==='SetHosts'){$state->dns=$undotted;}};
    same('succeeded',$management->run($op->id,$driver)->state,'Undotted '.$type.' preimage, write and observation confirm');
    // Missing first observation retains uncertainty, then read-only reconciliation handles undotted values.
    Cache::flush();$op=$submit($d,$driver,'dns',['records'=>$dotted,'preimage_digest'=>I::digest($dotted)]);
    $state->afterWrite=static function($command)use($state,$undotted){if($command==='SetHosts'){$state->dns=$undotted;$state->fault='GetHosts';}};
    same('uncertain',$management->run($op->id,$driver)->state,'Unavailable initial DNS observation stays uncertain');
    $state->fault='';same('succeeded',$management->reconcile($op->id,$driver)->state,'Undotted '.$type.' reconciliation confirms');
    same(2,count(array_filter($state->calls,fn($v)=>$v[0]==='SetHosts')),'Reconciliation never replays DNS write');
}
[$d,$driver]=$holding(placeholderComFixtureName('manage-provider-ip-placeholder.com'));$state->dns=$expanded;
$op=$submit($d,$driver,'dns',['records'=>$compressed,'preimage_digest'=>I::digest($compressed)]);
$state->afterWrite=static function($command)use($state,$expanded){if($command==='SetHosts'){$state->dns=$expanded;}};
same('succeeded',$management->run($op->id,$driver)->state,'Equivalent provider IPv6 survives preimage/write/observe');
$mx=[['name'=>'@','type'=>'MX','address'=>'a.example.com.','mx_pref'=>5],['name'=>'@','type'=>'MX','address'=>'b.example.com.','mx_pref'=>10]];
same(I::digest($mx),I::digest(array_reverse($mx)),'MX row order ignored');
expect(I::digest($mx)!==I::digest([array_replace($mx[0],['mx_pref'=>10]),$mx[1]]),'MX preference significant');
foreach(['2001:0DB8:ABCD:0000:0000:0000:0000:0001','  2001:db8::1  ','mail.example.com',' mail.example.com. '] as $text){
    $row=['name'=>'txt','type'=>'TXT','address'=>$text,'mx_pref'=>10];same([$row],$parseHosts([$row]),'Provider TXT bytes exact');
    same($text,I::canonical('dns',[$row])[0]['address'],'Canonical TXT bytes exact');
    expect(I::digest([$row])!==I::digest([array_replace($row,['address'=>$text.' '])]),'TXT whitespace changes digest');
}
foreach(['URL'=>'https://EXAMPLE.com/a%20b','FRAME'=>'http://example.com/Case?ip=2001:db8::1'] as $type=>$text){$row=['name'=>'web','type'=>$type,'address'=>$text,'mx_pref'=>10];same([$row],$parseHosts([$row]),'Provider redirect bytes exact');same($text,I::canonical('dns',[$row])[0]['address'],'Canonical redirect bytes exact');foreach([' '.$text,$text.' '] as $bad){same([$row],$parseHosts([array_replace($row,['address'=>$bad])]),'Provider redirect surrounding whitespace trimmed');commerceReject(fn()=>DnsRecord::host(array_replace($row,['address'=>$bad])));}}

// What people type is fixed without a word, and what cannot be saved is wrong on its own field.
foreach([[['type'=>'MX','name'=>' @ ','value'=>'Mail.Example.COM.','priority'=>'5'],['type'=>'MX','name'=>'','value'=>'mail.example.com','priority'=>'5']],
    [['type'=>'CNAME','name'=>'WWW.example.org','value'=>'shop'],['type'=>'CNAME','name'=>'www','value'=>'shop.example.org']],
    [['type'=>'TXT','name'=>'example.org.','value'=>' "v=spf1 -all" '],['type'=>'TXT','name'=>'','value'=>'v=spf1 -all']],
    // A whole line pasted into one field: its number wins, a web address is a name, and a long key loses its line breaks.
    [['type'=>'MX','name'=>'','value'=>'1  https://SMTP.Example.net/','priority'=>'10'],['type'=>'MX','name'=>'','value'=>'smtp.example.net','priority'=>'1']],
    [['type'=>'CNAME','name'=>'shop','value'=>'HTTP://shops.example.net/'],['type'=>'CNAME','name'=>'shop','value'=>'shops.example.net']],
    [['type'=>'CAA','name'=>'@','flags'=>'128','tag'=>'iodef','value'=>'0 IssueWild "ca.example.net"'],['type'=>'CAA','name'=>'','flags'=>'0','tag'=>'issuewild','value'=>'ca.example.net']],
    [['type'=>'TXT','name'=>'key._domainkey','value'=>"\"k=rsa; p=AB\r\nCD\nEF\""],['type'=>'TXT','name'=>'key._domainkey','value'=>'k=rsa; p=ABCDEF']],
    // Numbers and an IPv6 address come out as they are sent, so the same record typed another way is the same record. A pasted nonbreaking space goes like any other.
    [['type'=>'MX','name'=>"\u{A0}@\u{A0}",'value'=>'mail.example.com','priority'=>'010'],['type'=>'MX','name'=>'','value'=>'mail.example.com','priority'=>'10']],
    [['type'=>'AAAA','name'=>'www','value'=>'2001:0DB8:0000:0000:0000:0000:0000:0010'],['type'=>'AAAA','name'=>'www','value'=>'2001:db8::10']],
    [['type'=>'SRV','service'=>'_sip._tcp.office','protocol'=>'udp','name'=>'','value'=>'sip','port'=>'05060','priority'=>'10','weight'=>'000'],
        ['type'=>'SRV','service'=>'sip','protocol'=>'tcp','name'=>'office','value'=>'sip.example.org','port'=>'5060','priority'=>'10','weight'=>'0']],
    [['type'=>'SRV','service'=>'_sip._tcp.office','protocol'=>'udp','name'=>'','value'=>'sip','port'=>'5060','priority'=>'10','weight'=>'5'],
        ['type'=>'SRV','service'=>'sip','protocol'=>'tcp','name'=>'office','value'=>'sip.example.org','port'=>'5060','priority'=>'10','weight'=>'5']]] as [$typed,$want]){
    same($want,DnsRecord::typed($typed,'example.org'),'Typed '.$typed['type'].' record is fixed');same([],DnsRecord::errors($want,'example.org',[]),'A fixed '.$typed['type'].' record has no mistakes');
    same($want,DnsRecord::row(DnsRecord::record($want)),'A saved '.$typed['type'].' record reads back as it was entered');
}
$www=['type'=>'CNAME','name'=>'www','value'=>'shop.example.org'];$a=['type'=>'A','name'=>'www','value'=>'192.0.2.1'];$mx=['type'=>'MX','name'=>'','value'=>'mail.example.com','priority'=>'5'];
// The same record twice is wrong on its value alone, also where the name would be taken. A stored number is the typed one.
foreach([[$www,[$a,$www],['value']],[$mx,[array_replace($mx,['priority'=>5])],['value']],[$mx,[array_replace($mx,['priority'=>'6'])],[]],
    [['value'=>'mail.example.com']+$a,[],['value']],[$www+[],[$a],['name']],[$a,[$www],['name']],[$a,[['name'=>'shop']+$www],[]],[['value'=>'192.0.2.1']+$www,[],['value']],[['name'=>'a b']+$a,[],['name']],[DnsRecord::typed(['name'=>'www.example.net.']+$a,'example.org'),[],['name']],
    [['type'=>'MX','name'=>'','value'=>'mail.example.com','priority'=>'70000'],[],['priority']],[['type'=>'SRV','service'=>'','protocol'=>'x','name'=>'','value'=>'','port'=>'','priority'=>'','weight'=>'-1'],[],['service','protocol','value','port','priority','weight']]] as [$row,$others,$want]){
    same($want,array_keys(DnsRecord::errors($row,'example.org',$others)),'Mistakes in '.json_encode($row));
}
$nativeSuccessful=true;echo "management records passed\n";
