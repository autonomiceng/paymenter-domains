<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Renders the client domain page from synthetic DTOs, dark and light; no public I/O.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/storefront.php';
require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController;
use Paymenter\Extensions\Servers\Domains\Presentation\{DnsPage, DomainSummary, DsState, OwnedDomain};
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsRecord;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaryStrings;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
storefrontViews();config(['settings.company_name'=>'Example Hosting']);$out=$argv[1]??'';expect(is_dir($out),'Output directory required');
\Carbon\CarbonImmutable::setTestNow('2026-10-23 12:00:00');\Carbon\Carbon::setTestNow('2026-10-23 12:00:00');
app('view')->share('keys',array_fill_keys(['setup','recovery','code','renew','auto-renew',...OwnerActionController::ACTIONS],str_repeat('a',64)));
app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
$m=[];
foreach(['nameservers'=>'Nameservers','dns'=>'DNS records','glue'=>'Glue records','ds'=>'DNSSEC','lock'=>'Transfer lock','privacy'=>'WHOIS privacy','contacts'=>'Contacts','auth_code_email'=>'Auth code']as$cap=>$label){
    $m[$cap]=['label'=>$label,'url'=>'/domains/1/manage/'.$cap,'actions'=>[$cap=>'/domains/1/manage/'.$cap]];
}
$m['nameservers']+=['registrar'=>'Example Registrar','own'=>['dns1.registrar.example','dns2.registrar.example'],'inUse'=>'site','glueByHost'=>true,'max'=>12,'defaults'=>true,'defaultServers'=>['ns1.hosting.example','ns2.hosting.example'],'current'=>['ns1.hosting.example','ns2.hosting.example']];
$m['dns']+=['records'=>[['name'=>'@','type'=>'A','address'=>'192.0.2.1'],['name'=>'www','type'=>'CNAME','address'=>'@'],['name'=>'@','type'=>'MX','address'=>'mail.example.com']],'digest'=>str_repeat('b',64),'recordCheckHeld'=>false];
$m['glue']+=['records'=>[],'recordCheckHeld'=>false];$m['glue']['actions']=['glue_add'=>'/domains/1/manage/glue_add'];
$m['ds']+=['records'=>[],'recordCheckHeld'=>false,'types'=>Profiles::of('enom')->dsTypes];$m['ds']['actions']=['ds_add'=>'/domains/1/manage/ds_add'];
$m['lock']['state']=true;
$m['privacy']+=['free'=>true,'price'=>null,'state'=>true];$m['privacy']['actions']=['privacy_enable'=>'/domains/1/manage/privacy_enable','privacy_disable'=>'/domains/1/manage/privacy_disable'];
$m['contacts']+=['staged'=>false,'limits'=>ContactDetails::limits('enom'),'saved'=>[],'approved'=>null];
$m['auth_code_email']['route']='Enom emails the auth code to jane@example.com, the domain owner’s address.';$m['auth_code_email']['recipient']='jane@example.com';
$entry=static fn(string $kind,string $title,string $at,array $lines=[],?array $invoice=null)=>['kind'=>$kind,'tone'=>'ok','title'=>$title,'lines'=>$lines,'who'=>'You','found'=>false,'at'=>new DateTimeImmutable($at),'request'=>null,'invoice'=>$invoice];
$history=[$entry('renew','Domain renewed','2027-01-04',['1 year, until Mar 1, 2028'],['INV-1042','/invoices/1042']),$entry('nameservers','Nameservers changed','2026-10-20',['To ns1.example.net, ns2.example.net']),$entry('register','Domain registered','2026-03-01')];
$domain=static fn(string $name,array $more=[])=>new OwnedDomain(...[...['name'=>$name,'status'=>'Active','tone'=>'ok','expiry'=>'2027-03-01','renewal'=>'On','renewalPrice'=>'$14.99',
    'actions'=>['show'=>'/domains/1','autoPay'=>'/account/payment-methods'],'registrar'=>'Example Registrar','setup'=>[],'transfer'=>[],'management'=>$m,'testEnvironment'=>false,'history'=>$history,'owner'=>['name'=>'Jane Doe','email'=>'jane@example.com'],
    'renewNow'=>['url'=>'/domains/1/renew','terms'=>[1,2,3],'order_by'=>'2027-02-28'],'autoRenew'=>['url'=>'/domains/1/auto-renew','enabled'=>true]],...$more]);
$summary=static fn(OwnedDomain $d,array $more=[])=>new DomainSummary($d->name,null,'managed','domain.registration.platform',[],DomainSummaryStrings::all(),...[
    'expiry'=>$d->expiry,'expiryPrecision'=>'date','expirySource'=>null,'renewalPrice'=>$d->renewalPrice,
    'urls'=>['detail'=>'/domains/1','support'=>'/tickets/create'],...$more]);
$paused=$m;$paused['dns']['records']=null;$paused['ds']['records']=null;
$cases=[
    'active'=>[$domain('example.com'),['daysLeft'=>129]],
    'auto-renew-off'=>[$domain('renewal-off.example',['renewal'=>'Off','renewalOff'=>'owner','autoRenew'=>['url'=>'/domains/1/auto-renew','enabled'=>false],'expiry'=>'2027-01-20']),['daysLeft'=>89,'renewalOff'=>true]],
    'demo-sync-paused'=>[$domain('demo-paused.example',['demo'=>true,'syncPaused'=>true,'management'=>$paused]),['daysLeft'=>129,'demo'=>true]],
    'test-mode'=>[$domain('test-expiring.example',['testEnvironment'=>true,'expiry'=>'2026-11-02']),['daysLeft'=>10,'testEnvironment'=>true,'renewalInvoiceMissing'=>true]],
    'missing-expiry'=>[$domain('missing-expiry.example',['expiry'=>null,'renewNow'=>[],'owner'=>null]),[]],
    'pending'=>[$domain('pending-transfer.example',['status'=>'Pending transfer','tone'=>'prog','renewal'=>'','expiry'=>null,'management'=>[],'renewNow'=>[],'autoRenew'=>[],'history'=>[],
        'actions'=>['show'=>'/domains/1','code'=>'/domains/1/transfer-code'],'transfer'=>['open'=>true,'received'=>false,'phase'=>'editing']]),['expiryWaits'=>'transfer']],
];
$cases['invoice-due']=[$domain('invoice-due.example',['expiry'=>'2028-10-25','renewalDue'=>'2028-10-18','renewNow'=>['invoice'=>'/invoices/1043'],'invoiceLink'=>['name'=>'INV-1043','url'=>'/invoices/1043','paid'=>false,'status'=>'pending','action'=>'pay']]),['daysLeft'=>733]];
$cases['saved-auth-code']=[new OwnedDomain(...[...get_object_vars($cases['pending'][0]),'name'=>'saved-code.example','transfer'=>['open'=>true,'received'=>true,'phase'=>'editing']]),$cases['pending'][1]];
// Each state of the page as drawn: where DNS lives, glue, a failed read, redemption and the renewal invoice.
$family=static fn(string $kind,array $more=[])=>['kind'=>$kind,'label'=>$kind,'state'=>'complete','value'=>'Complete','count'=>0,'counted'=>'0 records','at'=>'2026-10-22T12:00:00Z','last_good_at'=>null,'confirmed'=>null,...$more];
$places=static fn(?string $host,bool $hosted=false)=>\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::places($host,$hosted,'Example Registrar');
$panel=['url'=>'https://panel.example/dns/example.com','label'=>'Control panel','external'=>true,'target'=>'_blank'];
// $row: who answers (host), hosted for active hosting, suspended, and panel for the hosting's own button.
$dns=static fn(array $row)=>[...array_diff_key($m,['dns'=>1,'ds'=>1,'privacy'=>1]),'dns'=>['label'=>'DNS records','url'=>null,'actions'=>[],'family_only'=>true,'idle'=>['url'=>'/domains/1/dns','edit'=>true,'count'=>1],'panel'=>$row['panel']??null,
    'family'=>$family('dns',['state'=>'unsupported','places'=>$places($row['host'],$row['hosted']??false),...array_diff_key($row,['panel'=>1,'hosted'=>1])])],'ds'=>$m['ds']];
$sheet=static fn(array $management,array $more=[])=>$domain('example.com',['management'=>$management,'history'=>[],'expiry'=>'2027-12-21','autoPay'=>true,'autoPayMethod'=>'Visa **** 4242',...$more]);
$ours=$dns(['host'=>'ours']);$at=['daysLeft'=>424];
$registrar=$m;$registrar['dns']['family']=$family('dns',['host'=>'registrar','count'=>5,'places'=>$places('registrar')]);
$beside=$registrar;$beside['dns']['family']['places']=$places('registrar',true);$beside['dns']['family']['switch']=true;$beside['dns']['panel']=$panel;$beside['nameservers']=[...$beside['nameservers'],'inUse'=>'registrar','current'=>$beside['nameservers']['own']];$unread=$m;$unread['dns']['family']=$family('dns',['host'=>null,'places'=>[]]);$registrar['srv']=['label'=>'SRV records','url'=>null,'actions'=>[],'records'=>[['service'=>'sip','protocol'=>'tcp','priority'=>1,'weight'=>1,'port'=>5060,'target'=>'sip.example.com']]];
$glue=$ours;$glue['glue']['records']=[['host'=>'ns1.example.com','ip'=>'203.0.113.10']];$glue['glue']['actions']=array_map(static fn($a)=>'/domains/1/manage/'.$a,['glue_add'=>'glue_add','glue_update'=>'glue_update','glue_delete'=>'glue_delete']);
$two=$glue;$two['glue']['records'][]=['host'=>'ns2.example.com','ip'=>'203.0.113.11'];
$quiet=array_map(static fn($section)=>[...$section,'actions'=>[]],$ours);
$unpaid=['renewNow'=>['invoice'=>'/invoices/198'],'invoiceLink'=>['name'=>'INV-198','url'=>'/invoices/198','paid'=>false,'status'=>'pending','action'=>'pay']];
$redeemed=['status'=>'Redemption','tone'=>'err','expiry'=>'2026-09-14','daysLeft'=>-39,'redemption'=>true,'restoreFee'=>'$189.98','renewNow'=>[],'autoRenew'=>[],'management'=>$quiet];
$cases+=[
    'sheet-hosting'=>[$sheet($dns(['host'=>'hosting','hosting'=>1,'hosted'=>true,'panel'=>$panel])),$at],
    'sheet-suspended'=>[$sheet($dns(['host'=>'ours','hosting'=>1,'suspended'=>true,'panel'=>['url'=>'/services/1','label'=>'View hosting']])),$at],
    'sheet-no-hosting'=>[$sheet($ours),$at],
    'sheet-registrar'=>[$sheet($registrar),$at],'sheet-registrar-hosting'=>[$sheet($beside),$at],'sheet-unread'=>[$sheet($unread),$at],
    'sheet-elsewhere'=>[$sheet($dns(['host'=>'other'])),$at],'sheet-elsewhere-hosting'=>[$sheet($dns(['host'=>'other','hosting'=>1,'hosted'=>true,'panel'=>$panel])),$at],
    'sheet-nameservers-form'=>[$sheet($ours),$at,'nameservers'],
    'sheet-glue-add'=>[$sheet($ours),$at,'glue-add'],
    'sheet-glue'=>[$sheet($glue),$at],
    'sheet-glue-edit'=>[$sheet($glue),$at,'glue'],
    'sheet-glue-two'=>[$sheet($two),$at,'glue'],
    'sheet-failed-read'=>[$sheet($ours,['recordNotice'=>\Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::READ_BLOCKS]),$at],
    'sheet-redemption'=>[$sheet([],$redeemed),['daysLeft'=>-39]],
    'sheet-redemption-processing'=>[$sheet([],[...$redeemed,...$unpaid,'invoiceLink'=>['status'=>'processing','action'=>null]+$unpaid['invoiceLink']]),['daysLeft'=>-39]],
    'sheet-past-due'=>[$sheet($ours,['expiry'=>'2026-11-05','autoPay'=>false,'renewalDue'=>'2026-10-20','renewalPastDue'=>true,...$unpaid]),['daysLeft'=>13]],
    'sheet-paid'=>[$sheet($ours,['renewNow'=>['status'=>'paid'],'invoiceLink'=>['paid'=>true,'status'=>'paid','action'=>'open']+$unpaid['invoiceLink']]),['daysLeft'=>13]],
    'sheet-returned'=>[$sheet($ours,['renewNow'=>['status'=>'returned','note'=>'We added $10.99 to account credit.'],'invoiceLink'=>['paid'=>true,'status'=>'returned','action'=>'open']+$unpaid['invoiceLink']]),['daysLeft'=>13]],
];
// Paymenter default theme colours (themes/default/views/layouts/colors.blade.php), so both modes read as they do in the client area.
$colors=':root{--color-primary:229 100% 64%;--color-neutral:220 25% 85%;--color-base:0 0% 0%;--color-muted:0 0% 40%;--color-success:142 71% 45%;--color-error:0 75% 60%;--color-warning:25 95% 53%;--color-info:210 100% 60%;--color-background:100 100% 100%;--color-background-secondary:0 0% 97%}'
    .'.dark{--color-neutral:0 0% 17%;--color-base:100 100% 100%;--color-muted:220 0% 53%;--color-background:240 18% 9%;--color-background-secondary:240 13% 11%}';
// The DNS records page and the row that leads to it, in every state.
$rows=['a'=>['type'=>'A','name'=>'','value'=>'203.0.113.20'],'www'=>['type'=>'CNAME','name'=>'www','value'=>'example.com'],'mx'=>['type'=>'MX','name'=>'','value'=>'mail.example.com','priority'=>'10'],
    'txt'=>['type'=>'TXT','name'=>'','value'=>'v=spf1 include:_spf.example.com ~all'],'srv'=>['type'=>'SRV','service'=>'sip','protocol'=>'tcp','name'=>'','value'=>'sip.example.com','port'=>'5060','priority'=>'10','weight'=>'5'],'park'=>['type'=>'A','name'=>'*','value'=>'203.0.113.80']];
$five=['a','www','mx','txt','srv'];$three=['a','www','mx'];$theirs=['ns1.example.net','ns2.example.net'];$ours=['ns1.hosting.example','ns2.hosting.example'];
$saved=static fn(string $state='saved',array $now=['ns1.hosting.example','ns2.hosting.example'])=>['state'=>$state,'wait'=>['ds'=>true,'unread'=>false,'wait'=>new DateTimeImmutable('2026-12-24T01:36:00Z')][$state]??null,'ready'=>in_array($state,['saved','failed','unconfirmed'],true),'now'=>$now,'ours'=>$now!==$theirs,'new'=>Profiles::of('enom')->nameservers];
$dns=static function(array $keys,?array $form=null,?array $saved=null,?string $switch=null,?string $sending=null,?array $moving=null,?string $plain='Sending to the registrar…',bool $sent=false,bool $partial=false)use($rows,$domain):array {
    $list=array_map(fn($key,$i)=>['key'=>$key,'row'=>$rows[$key],'action'=>'dns','index'=>$i,'sending'=>$key===$sending],$keys,array_keys($keys));$change=['id'=>7,'plain'=>$plain,'sent'=>$sent];
    $of=$domain('example.com',['management'=>['dns'=>['label'=>'DNS records','url'=>'/domains/1/dns','actions'=>[]]]]);
    return ['page'=>new DnsPage($of,$list,$list,str_repeat('b',64),array_keys(DnsRecord::TYPES),true,!$sending&&$moving===null,$sending?$change:null,count($keys)>=50,null,$saved,$moving===null?null:$change+$moving,$partial),'form'=>$form,'keys'=>['dns'=>str_repeat('a',64)],'storeMode'=>false,'switch'=>$switch];
};
$new=static fn(string $type,array $in=[],array $errors=[])=>['key'=>null,'row'=>DnsRecord::blank($type,['type'=>$type]+$in),'errors'=>$errors];
$edit=static fn(string $key,array $more=[])=>['key'=>$key,'row'=>$rows[$key]]+$more;
$wrong=static fn(string $type,array $in,array $keys=[])=>$new($type,$in,DnsRecord::errors(DnsRecord::typed(['type'=>$type]+DnsRecord::blank($type,['type'=>$type]+$in),'example.com'),'example.com',array_map(fn($key)=>$rows[$key],$keys)));
$dnsCases=['live-list'=>$dns($five),'live-add'=>$dns($five,$new('A')),'live-edit'=>$dns($five,$edit('mx')),'live-delete'=>$dns($five,$edit('mx',['delete'=>true])),
    'type-cname'=>$dns([],$new('CNAME',['name'=>'www','value'=>'example.com'])),'type-mx'=>$dns([],$new('MX',['value'=>'mail.example.com'])),'type-txt'=>$dns([],$new('TXT',['value'=>$rows['txt']['value']])),'type-srv'=>$dns([],$new('SRV',$rows['srv'])),
    'saved-one'=>$dns(['park'],null,$saved()),'saved-elsewhere'=>$dns(['park'],null,$saved('saved',$theirs)),'saved-delete'=>$dns($three,$edit('mx',['delete'=>true]),$saved()),'saved-add'=>$dns(['a','www'],$new('MX',['value'=>'mail.example.com']),$saved()),'saved-none'=>$dns([],null,$saved()),
    'switch-ask'=>$dns($three,null,$saved(),'ask'),'switch-one'=>$dns(['park'],null,$saved(),'ask'),'switch-none'=>$dns([],null,$saved(),'ask'),'switch-sending'=>$dns($three,null,$saved(),moving:[]),'switch-checking'=>$dns($three,null,$saved(),moving:['now'=>$ours,'new'=>Profiles::of('enom')->nameservers,'free'=>true],plain:'Checking',sent:true),'switch-there'=>$dns($three,moving:['now'=>[],'new'=>Profiles::of('enom')->nameservers,'free'=>true],plain:'Checking',sent:true),'switch-away'=>$dns($three,moving:['now'=>Profiles::of('enom')->nameservers,'new'=>$theirs,'free'=>false],plain:'Checking',sent:true),'switch-done'=>$dns($three),'switch-failed'=>$dns($three,null,$saved('failed')),'switch-unconfirmed'=>$dns($three,null,$saved('unconfirmed')),
    'ds-first'=>$dns($three,null,$saved('ds',$theirs)),'ds-wait'=>$dns($three,null,$saved('wait',$theirs)),'ds-unread'=>$dns($three,null,$saved('unread',$theirs)),
    'wrong-address'=>$dns($five,$wrong('A',['name'=>'shop','value'=>'shops.example.com'])),'wrong-server'=>$dns($five,$wrong('MX',['value'=>'203.0.113.25'])),'wrong-beside-cname'=>$dns($five,$wrong('TXT',['name'=>'www','value'=>'site-check=4f2a'],$five)),'wrong-cname'=>$dns($five,$wrong('CNAME',['value'=>'shops.example.com'],$five)),
    'sending'=>$dns($five,sending:'mx'),'sending-checking'=>$dns($five,sending:'mx',plain:'Checking',sent:true),'sending-slow'=>$dns($five,sending:'mx',plain:'Taking longer than usual.',sent:true),'sending-unknown'=>$dns($five,sending:'mx',plain:null,sent:true),
    'failed'=>$dns($five,$edit('mx',['failed'=>'save'])),'failed-delete'=>$dns($five,$edit('mx',['failed'=>'delete'])),'failed-unsent'=>$dns($five,$edit('mx',['failed'=>'unsent'])),'failed-delete-left'=>$dns(['a','www','mx','txt'],$edit('a',['failed'=>'delete left'])),'failed-save-left'=>$dns(['a','mx'],['failed'=>'save left']+$new('CNAME',['name'=>'www','value'=>'example.com'])),'failed-unconfirmed'=>$dns($five,$edit('mx',['failed'=>'unconfirmed'])),
    'srv-unread'=>$dns(['a','www','mx'],partial:true),'srv-unread-none'=>$dns([],partial:true),'srv-unread-saved'=>$dns([],null,$saved(),partial:true),'srv-unread-ask'=>$dns(['a','www','mx'],null,$saved(),'ask',partial:true),
    'refused-delete'=>['said'=>\Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords::KEPT]+$dns($five),'full'=>$dns(array_fill(0,50,'a')),
    'refused-changed'=>$dns($five,$edit('a',['said'=>\Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords::CHANGED])),'refused-now-live'=>$dns($five,$edit('a',['said'=>\Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords::NOW_LIVE])),'refused-not-live'=>$dns($five,$edit('a',['said'=>\Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords::NOT_LIVE]),$saved('saved',$theirs)),'refused-waiting'=>$dns($five,$edit('a',['said'=>\Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords::WAITS]),sending:'mx')];
$row=static fn(int $prepared,array $servers=['ns1.hosting.example','ns2.hosting.example'])=>[$domain('example.com',['management'=>[...$m,'nameservers'=>['current'=>$servers]+$m['nameservers'],'dns'=>[...$m['dns'],'url'=>'/domains/1/dns','idle'=>['url'=>'/domains/1/dns','edit'=>true,'count'=>$prepared],'family'=>$family('dns',['state'=>'unsupported','host'=>$host=$servers===$theirs?'other':'ours','places'=>$places($host)])]]]),['daysLeft'=>129]];
$waiting=$row(3);$waiting[0]=new OwnedDomain(...['management'=>array_replace_recursive($waiting[0]->management,['dns'=>['family'=>['moving'=>true]]])]+get_object_vars($waiting[0]));$waiting[0]=new OwnedDomain(...['management'=>['nameservers'=>['progress'=>['pending'=>true,'id'=>7,'text'=>'Sending to the registrar…']]+$waiting[0]->management['nameservers']]+$waiting[0]->management]+get_object_vars($waiting[0]));
$cases+=['row-sending'=>$waiting,'row-saved'=>$row(1),'row-none'=>$row(0),
    'row-elsewhere'=>$row(1,$theirs),'row-elsewhere-none'=>$row(0,$theirs)];
// The nameserver form when DNSSEC keeps the domain from the registrar's own nameservers.
$refusals=['ns-ds'=>true,'ns-wait'=>new DateTimeImmutable('2026-12-24T01:36:00Z'),'ns-unread'=>false,'ns-glue'=>\Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerNameservers::message(['kind'=>'glue','hosts'=>['ns1.example.com','ns2.example.com']],'','example.com')];$cases+=array_map(fn()=>$row(0),$refusals);
foreach([...$cases,...array_map(fn($data)=>[$data['page']->domain,$data],$dnsCases)] as $case=>$shown){
    [$d,$more]=$shown;request()->query->set('edit',$shown[2]??null);
    $refused=isset($refusals[$case]);app('view')->share('errors',(new Illuminate\Support\ViewErrorBag)->put('default',new Illuminate\Support\MessageBag($refused?['nameservers'=>is_string($refusals[$case])?$refusals[$case]:DsState::waitText($refusals[$case])]:[])));
    session(['domains_failed_form'=>$refused?$d->management['nameservers']['url']:null]);
    $html=(isset($dnsCases[$case])?view('domains::dns',$more):view('domains::show',['domain'=>$d,'summary'=>$summary($d,$more)]))->render();
    if ($case === 'invoice-due') {
        $headings = storefrontDom($html)->query('//h1');
        same(1, $headings->length, 'The invoice-due domain has one main heading');
        expect(str_contains($headings->item(0)->textContent, $d->name), 'The heading names its domain');
    }
    // Only the auth code row may name the registrar.
    $dom=storefrontDom($html);
    foreach(iterator_to_array($dom->query('//*[@id="auth_code_email"]|//style|//script'))as$node){$node->parentNode->removeChild($node);}
    foreach(['enom','namesilo']as$registrar){expect(!str_contains(strtolower($dom->document->textContent),$registrar),'No registrar names outside the auth code row: '.$case);}
    expect(!str_contains($html,'—'),'No em dashes: '.$case);
    foreach(['dark','light']as$mode){
        $doc=str_replace(['<html>','<head>','</head>'],['<html lang="en" class="'.$mode.'">','<head><meta charset="utf-8">','<style>'.$colors.'*{box-sizing:border-box}h1,h2,h3,p,dl,dd,ul,ol{margin:0;padding:0}ul,ol{list-style:none}body{margin:0;padding:32px;background:hsl(var(--color-background));font:15px/1.5 system-ui}</style></head>'],$html);
        writeRenderArtifact($out.'/'.(isset($dnsCases[$case])?'dns':'domain').'-page-'.$case.'-'.$mode.'.html',$doc);
    }
}
$nativeSuccessful=true;echo "Client domain page rendered dark and light.\n";
