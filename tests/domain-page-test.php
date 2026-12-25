<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The client domain page: header, one notice, DNS / Security and contacts / History, Renewal card.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/storefront.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';
use Carbon\CarbonImmutable;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnerActionController;
use Paymenter\Extensions\Servers\Domains\Presentation\{
    DomainPage, DomainSummary, OwnedDomain, OwnerHelp, RenewalPayment, RequestStatus,
};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStates, DomainSummaryStrings, OwnedDomains};

config(['settings.company_name'=>'Example Hosting']);
storefrontViews();CarbonImmutable::setTestNow('2026-10-23 12:00:00');\Carbon\Carbon::setTestNow('2026-10-23 12:00:00');
app('view')->share('keys',array_fill_keys(['setup','recovery','code','renew','auto-renew',...OwnerActionController::ACTIONS],str_repeat('a',64)));
app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
$name=placeholderComFixtureName('domain-page-placeholder.com');
$management=static function(array $more=[]):array {
    $m=[];
    foreach(['nameservers'=>'Nameservers','dns'=>'DNS records','glue'=>'Glue records','ds'=>'DNSSEC','lock'=>'Transfer lock','privacy'=>'WHOIS privacy','contacts'=>'Contacts','auth_code_email'=>'Auth code','auto_renew_off'=>'Renewal settings']as$cap=>$label){
        $m[$cap]=['label'=>$label,'url'=>'/domains/1/manage/'.$cap,'actions'=>[$cap=>'/domains/1/manage/'.$cap]];
    }
    $m['nameservers']+=['registrar'=>'Enom','max'=>12,'defaults'=>true,'defaultServers'=>['ns1.hosting.example','ns2.hosting.example'],'current'=>['ns1.host.example','ns2.host.example']];
    $m['dns']+=['records'=>[['name'=>'@','type'=>'A','address'=>'192.0.2.1'],['name'=>'www','type'=>'CNAME','address'=>'@']],'digest'=>str_repeat('b',64),'recordCheckHeld'=>false];
    $m['glue']+=['records'=>[],'recordCheckHeld'=>false];$m['glue']['actions']=['glue_add'=>'/domains/1/manage/glue_add'];
    $m['ds']+=['records'=>[],'recordCheckHeld'=>false];$m['ds']['actions']=['ds_add'=>'/domains/1/manage/ds_add','ds_delete'=>'/domains/1/manage/ds_delete'];
    $m['lock']['state']=true;
    $m['privacy']+=['state'=>false];$m['privacy']['actions']=['privacy_enable'=>'/domains/1/manage/privacy_enable','privacy_disable'=>'/domains/1/manage/privacy_disable'];
    $m['contacts']+=['staged'=>false,'limits'=>\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::limits('enom'),'saved'=>['first_name'=>'Jane','country'=>'US','phone'=>'+1.6505550100'],'role'=>'registrant','approved'=>null];
    $m['auth_code_email']['route']='Synthetic route.';$m['auth_code_email']['recipient']='Synthetic recipient';
    return array_replace_recursive($m,$more);
};
$domain=static fn(array $more=[])=>new OwnedDomain(...[...['name'=>$name,'status'=>'Active','tone'=>'ok','expiry'=>'2027-03-01','renewal'=>'On','renewalPrice'=>'$14.99',
    'actions'=>['show'=>'/domains/1'],'progress'=>[],'setup'=>['required'=>false,'contacts'=>false,'defaults'=>true,'defaultNameservers'=>'our nameservers'],'transfer'=>[],'management'=>$management(),'testEnvironment'=>false,
    'renewNow'=>['url'=>'/domains/1/renew','terms'=>[1,2,3],'order_by'=>'2027-02-28'],'autoRenew'=>['url'=>'/domains/1/auto-renew','enabled'=>true],'owner'=>['name'=>'Jane Doe','email'=>'jane@example.com']],...$more]);
$summary=static fn(OwnedDomain $d,array $more=[])=>new DomainSummary($d->name,null,'managed',...['registrationKey'=>'domain.registration.platform','stateKeys'=>[],'labels'=>DomainSummaryStrings::all(),
    'expiry'=>$d->expiry,'expiryPrecision'=>'date','expirySource'=>null,'renewalPrice'=>$d->renewalPrice,
    'urls'=>['detail'=>'/domains/1','support'=>'/tickets/create'],...$more]);
$render=static fn(OwnedDomain $d,?DomainSummary $s=null)=>view('domains::show',['domain'=>$d,'summary'=>$s])->render();
$norm=static fn(?DOMNode $n)=>$n?trim(preg_replace('/\s+/',' ',$n->textContent)):null;
foreach ([true,false] as $enabled) {
    $privacy=$domain(['management'=>$management(['privacy'=>['state'=>$enabled]])]);
    $form=storefrontDom($render($privacy,$summary($privacy)));
    $action=$enabled?'privacy_disable':'privacy_enable';
    same(1,$form->query('//form[@action="/domains/1/manage/'.$action.'"]//input[@name="_request_key"]')->length,'One toggle uses its own request key');
    same((int)$enabled,$form->query('//form[@action="/domains/1/manage/'.$action.'"][@data-confirm]')->length,'Only disabling needs confirmation');
}
foreach (['unknown','refused'] as $outcome) {
    $privacy=$domain(['management'=>$management(['privacy'=>['progress'=>[$outcome=>true,'pending'=>$outcome==='unknown','id'=>123,'text'=>'synthetic']]])]);
    same((int)($outcome==='refused'),storefrontDom($render($privacy,$summary($privacy)))->query('//form[@action="/domains/1/manage/privacy_enable"]')->length,'Only a confirmed refusal can retry');
}
// The page as data (domainPage), with the summary the page gets.
$read=static fn(OwnedDomain $d,array $more=[])=>domainPage($render($d,$summary($d,$more)));

// Held and unresolved paid transfers retain their progress through the real order projection.
foreach (['held','uncertain'] as $state) {
    $record=new \Paymenter\Extensions\Servers\Domains\Models\Domain(['status'=>'transfer_pending','registrar_key'=>'enom']);
    $op=new \Paymenter\Extensions\Servers\Domains\Models\Operation(['action'=>'transfer','state'=>$state,'payload'=>['epp'=>'SyntheticOnly'],'policy'=>[]]);
    $invoice=new \App\Models\Invoice(['status'=>'paid']);
    $order=\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::order($record,$op,$invoice);
    same($state,$order['progress']??null,'Paid order retains held or unresolved transfer progress');
    $notice=DomainPage::notice($domain(['order'=>$order,'status'=>'Under review','management'=>[]]),'/support');
    same('prog',$notice['tone']??null,'Transfer check belongs to staff');
    same('/support',$notice['action']['url']??null,'Held transfer keeps a support route');
    expect(!str_contains($notice['text']??'',DomainPage::TRANSFER_TIME),'Stopped or unresolved transfer has no completion estimate');
    $cell=\Paymenter\Extensions\Servers\Domains\Presentation\DomainListRow::orderExpires([...$order,'complimentary'=>true]);
    same([false,false],[$cell['missing'],$cell['support']],'Held complimentary transfer waits for its expiry without asking the customer to act');
    expect(!str_contains($cell['value']??'',DomainPage::TRANSFER_TIME),'Held or unresolved complimentary transfer has no completion estimate in the list');
}

// Header: the way back, the name and one state.
$d=$domain();$html=$render($d,$summary($d,['daysLeft'=>129]));$dom=storefrontDom($html);$page=domainPage($html);
same(1,$dom->query('//nav//a[@href="'.route('domains.domains.index').'"]')->length,'Breadcrumb links to the list');
same(1,$dom->query('//h1[starts-with(normalize-space(.),"'.$name.'")]')->length,'Name is the h1');
same('active',$page['status']['state'],'The state under the title');
// Customers never see a registrar's name, in an editor or its confirm step either.
$editor=$norm($dom->query('//dialog[@id="edit-nameservers"]')->item(0));foreach(['Enom','NameSilo','Registrar:']as$registrar){expect(!str_contains($editor,$registrar),'The nameserver editor names no registrar: '.$registrar);}
$outsideEditors=storefrontDom($html);foreach(iterator_to_array($outsideEditors->query('//dialog'))as$dialog){$dialog->parentNode->removeChild($dialog);}
foreach(['Enom','NameSilo','enom','namesilo']as$registrar){expect(!str_contains($outsideEditors->document->textContent,$registrar),'No registrar name outside editors: '.$registrar);}


// Rows: what each says and the one thing it opens.
$shown=static fn(array $page,string $key)=>[$page[$key]['state']??null,$page[$key]['opens']??null];
foreach(['ns1.host.example','ns2.host.example']as$host){expect(str_contains($page['nameservers']['text'],$host),'Nameservers row: '.$host);}
same(['nameservers','dns',[\Paymenter\Extensions\Servers\Domains\Presentation\Plain::None->value,'glue_add']],[$page['nameservers']['opens'],$page['dns']['opens'],$shown($page,'glue')],'DNS rows and what they open; glue keeps its row with no record on file, to add the first');
same([2],$page['dns']['counts'],'The DNS row counts the records');
same(0,$dom->query('//*[@data-domains-key="nameservers"]//dialog//a')->length,'No link leaves Edit nameservers');
// A refused add stands with the record it met, among others, and is still said when that record is not listed.
$met=static fn(string $host)=>storefrontDom($render($g=$domain(['management'=>$management(['glue'=>['records'=>[['host'=>'ns1.'.$name,'ip'=>'192.0.2.10'],['host'=>'ns2.'.$name,'ip'=>'192.0.2.11']],'progress'=>['id'=>7,'pending'=>false,'text'=>'Met '.$host,'host'=>$host]]])]),$summary($g)))->query('//*[@data-domains-key="glue"]//*[@role="status"]');
same([1,'192.0.2.11'],[($at=$met('ns2.'.$name))->length,$norm($at->item(0)?->previousElementSibling)],'A refused add is said once, under the address it met');
same([1,true],[($at=$met('ns3.'.$name))->length,str_contains((string)$at->item(0)?->textContent,'ns3.'.$name)],'It is still said when that record is not listed');
// A suspected departure closes the nameserver editor, and glue waits with it: no way to add one, and saved ones only show.
$left=$render($g=$domain(['departureSuspected'=>true,'management'=>$management(['glue'=>['records'=>[['host'=>'ns1.'.$name,'ip'=>'192.0.2.10']]]])]),$summary($g));$glue=domainPage($left)['glue'];
expect(str_contains($glue['text'],'ns1.'.$name)&&str_contains($glue['text'],'192.0.2.10'),'The saved glue host and its address show while a departure is checked');
same([[],null,true,false],[$glue['links'],$glue['opens'],$glue['blocked'],str_contains($left,'/manage/glue_')],'Nothing there can change it');
// While changes are paused the last read is all the page has: it names what it knows, counts what it can only count, and leaves no row blank.
// An old contact request keeps its section on the page and changes none of that.
foreach(['no request'=>[],'an old contact request'=>['contacts'=>['label'=>'Contacts','actions'=>[],'url'=>'/domains/1/manage/contacts','progress'=>null]]]as$case=>$kept){
$held=static fn(array $hosts,?array $registrant):array=>$read(\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::owner($domain(['registrar'=>'Enom','management'=>$kept,'changesUnavailable'=>true,'owner'=>['name'=>'Earlier Owner','email'=>'earlier@example.com']]),['registrar_key'=>'enom','notice'=>null,'last_complete_at'=>null,'current_read'=>true,'settings'=>[],'families'=>['glue'=>[]],
    'rows'=>[['kind'=>'nameservers','label'=>'Nameservers','state'=>'complete','count'=>2,'counted'=>'2 nameservers','hosts'=>$hosts],['kind'=>'contacts','label'=>'Contacts','state'=>'complete','count'=>4,'counted'=>'4 contacts','owner'=>$registrant],['kind'=>'glue','label'=>'Glue records','state'=>'complete','count'=>1,'counted'=>'1 record','hosts'=>['ns1.'.$name]]]]));
$rows=$held(['ns1.host.example','ns2.host.example'],['name'=>'Jane Doe','email'=>'jane@example.com']);
same([true,true,false,true],[str_contains($rows['nameservers']['text'],'ns1.host.example ns2.host.example'),str_contains($rows['contacts']['text'],'Jane Doe'),str_contains($rows['contacts']['text'],'Earlier'),str_contains($rows['glue']['text'],'ns1.'.$name)],'Paused changes, '.$case.': the names last read show, not the owner we saved before');
same([[2],[4]],[($rows=$held([],null))['nameservers']['counts'],$rows['contacts']['counts']],'Paused changes, '.$case.': a count shows when it is all we know');
}
same(\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->value,$read($domain(['departureSuspected'=>true,'management'=>$management(['nameservers'=>['current'=>null]])]))['nameservers']['state'],'A departure check with no nameservers read says so');
// An unread family can still have saved values. Hiding empty rows must retain those values, without granting edits.
$unreadRow=static function(string $cap,array $values=[])use($domain):?array{
    $family=['kind'=>$cap,'state'=>'unknown','value'=>'Unknown','at'=>null,'last_good_at'=>null,'customer'=>''];
    $d=$domain(['management'=>[$cap=>['label'=>$cap,'actions'=>[],'url'=>null,'family'=>$family,...$values]]]);
    return domainPage(view('domains::show',['domain'=>$d,'recordFamilies'=>['rows'=>[$family],'stale'=>false]])->render())[$cap]??null;
};
foreach([
    ['nameservers',['current'=>['ns1.saved.example','ns2.saved.example']],['ns1.saved.example','ns2.saved.example']],
    ['ds',['records'=>[['key_tag'=>54321]]],['54321']],
    ['dns',['inventory'=>[['name'=>'@','type'=>'A','address'=>'192.0.2.42','ttl'=>300]]],['192.0.2.42']],
    ['dns',['family_only'=>true,'inventory'=>[['name'=>'@','type'=>'CAA','address'=>'0 issue ca.saved.example','ttl'=>3600]]],['0 issue ca.saved.example']],
]as[$cap,$values,$saved]){
    $retained=$unreadRow($cap,$values);
    foreach($saved as$value){expect(str_contains($retained['text']??'',$value),'Unread '.$cap.' displays saved value '.$value);}
    same([null,[]],[$retained['opens'],$retained['forms']],'Saved '.$cap.' values grant no edits');
}
same(null,$unreadRow('nameservers'),'An unread setting without values or actions remains hidden');
mkdir($offer=storage_path('framework/testing/hosting-offer/components'),0775,true);
file_put_contents($offer.'/domain-actions.blade.php','@props(["domain"])<a href="/plans/{{ $domain }}">Plans</a>');
$paths=app('view')->getFinder()->getPaths();app('view')->addLocation(dirname($offer));app('view')->getFinder()->flush();
$family=['kind'=>'dns','state'=>'unknown','value'=>'Unknown','at'=>null,'last_good_at'=>null,'customer'=>''];
$first=$domain(['management'=>['dns'=>['label'=>'DNS records','actions'=>[],'url'=>null,'family'=>$family],'hosting'=>['actions'=>['hosting'=>true]]]]);
expect(isset(domainPage(view('domains::show',['domain'=>$first,'recordFamilies'=>['rows'=>[$family],'stale'=>false]])->render())['hosting']),'The hosting offer shows while the first registrar read runs');
app('view')->getFinder()->setPaths($paths);app('view')->getFinder()->flush();
same(false,isset($page['ds']),'No DNSSEC row where nobody signs');
same(['on','lock'],$shown($page,'lock'),'Transfer lock row');
expect(str_contains($page['contacts']['text'],'Jane Doe')&&str_contains($page['contacts']['text'],'jane@example.com'),'Owner row: registrant name and email');
same('contacts',$page['contacts']['opens'],'Contacts open their editor');
// Filled button text: stock Paymenter dark sets the inverted text colour to grey (1.46:1 on primary), so buttons use their own tokens.
expect(!str_contains($html,'var(--color-inverted'),'Button text never uses the theme inverted text colour');
foreach(['.domains .domains-btn--primary { background: var(--e-accent); color: var(--e-on-accent);','.domains .domains-btn--danger { background: var(--e-danger); color: var(--e-on-danger); }',
    '.domains-dialog .domains-btn--primary { background: var(--e-accent); color: var(--e-on-accent); }','.domains-dialog .domains-btn--danger { background: var(--e-danger); color: var(--e-on-danger); }']as$rule){
    expect(str_contains($html,$rule),'Filled button uses its text token: '.$rule);
}
expect(str_contains($html,'--e-on-accent: var(--on-primary, #000);')&&str_contains($html,'--e-on-danger: var(--on-danger, #000);'),'A theme on-colour wins; black is the fallback that passes AA on stock fills');
// The fallback text is exactly black or white for any fill, including configured fills near the crossover where a ramp gave grey.
$srgb=function(float $h,float $s,float $l):array{$s/=100;$l/=100;$k=fn($n)=>fmod($n+$h/30,12);$a=$s*min($l,1-$l);
    return array_map(fn($n)=>$l-$a*max(-1,min($k($n)-3,9-$k($n),1)),[0,8,4]);};
$lin=fn(float $c):float=>$c<=.04045?$c/12.92:(($c+.055)/1.055)**2.4;
$ratio=function(array $x,array $y)use($lin):float{$L=fn($c)=>.2126*$lin($c[0])+.7152*$lin($c[1])+.0722*$lin($c[2]);[$p,$q]=[max($L($x),$L($y)),min($L($x),$L($y))];return ($p+.05)/($q+.05);};
$fills=['stock primary hsl(229 100% 64%)'=>['e-on-accent',[229,100,64]],'stock error hsl(0 75% 60%)'=>['e-on-danger',[0,75,60]],
    'configured primary hsl(212 82% 48%)'=>['e-on-accent',[212,82,48]],'configured primary #1a6cfb'=>['e-on-accent',[218.1333,96.5665,54.3137]],
    'configured error hsl(353 70% 53%)'=>['e-on-danger',[353,70,53]]];
foreach($fills as$label=>[$token,$hslFill]){
    expect(preg_match('/--'.$token.': var\(--on-\w+, color\(from var\(--e-\w+\) srgb-linear\n(.+?) \/ 1\)\);/s',$html,$m)===1,'Fallback formula found: '.$token);
    $bg=$srgb(...$hslFill);[$r,$g,$b]=array_map($lin,$bg);
    $fg=array_map(function(string $e)use($r,$g,$b){
        $e=preg_replace(['/^round\(up, (.+), 1\)$/','/^clamp\(0, (.+), 1\)$/'],['ceil($1)','max(0,min($1,1))'],trim($e));
        $e=str_replace(['r','g','b'],[sprintf('%.17F',$r),sprintf('%.17F',$g),sprintf('%.17F',$b)],$e);
        expect(preg_match('/^(?:[0-9.e+\-*\/(), ]|ceil|max|min)+$/',$e)===1,'Fallback channel is plain arithmetic');
        return abs((float)eval('return '.$e.';'));
    },explode("\n",$m[1]));
    expect(count($fg)===3&&$fg[0]===$fg[1]&&$fg[1]===$fg[2]&&in_array($fg[0],[0.0,1.0],true),'Fallback text is pure black or white on '.$label.': '.json_encode($fg));
    expect($ratio($fg,$bg)>=4.5,'Fallback text reaches AA on '.$label.': '.round($ratio($fg,$bg),2));
}
expect(str_contains($page['auth_code_email']['text'],'Synthetic recipient'),'The auth code row says who gets it');
same(['auth_code_email',false],[$page['auth_code_email']['opens'],isset($page['auto_renew_off'])],'Auth code row; the registrar auto-renew row is staff only');
foreach(['lock'=>'transfer-lock','auth_code_email'=>'transfer-code']as$id=>$anchor){
    same(in_array($anchor,\Paymenter\Extensions\Servers\Domains\Presentation\OwnerHelp::WHOLE,true)?0:1,$dom->query('//*[@data-domains-key="'.$id.'"]//a[@href="'.route('domains.help').'#'.$anchor.'"]')->length,'Help popover links to help unless its line is the whole answer: '.$id);
}
// The DNS records row lists each place that keeps records, the one in use first, with its own button: the registrar's editor, the hosting's control panel or the suspended service, and support for our own nameservers without hosting.
$families=\Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::class;$to=\Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl();
$elsewhere=static fn(string $host,bool $hosted=false,array $more=[],array $family=[])=>$more+['label'=>'DNS records','url'=>null,'actions'=>[],'family_only'=>true,'idle'=>['url'=>'/domains/1/dns','edit'=>true,'count'=>1],
    'family'=>$family+['kind'=>'dns','state'=>'unsupported','host'=>$host,'places'=>$families::places($host,$hosted,'Enom'),'read_failed'=>false]];
$panel=['panel'=>['url'=>'/panel','label'=>'Synthetic panel','external'=>true]];$unused=['registrar',false,['/domains/1/dns']];
foreach([
    'our nameservers without hosting'=>[$elsewhere('ours'),'support',[['ours',true,[$to]],$unused]],
    'our nameservers after a failed read'=>[$elsewhere('ours',family:['read_failed'=>true]),'support',[['ours',true,[$to]],$unused]],
    'our nameservers with hosting'=>[$elsewhere('hosting',true,$panel),'hosting',[['ours',true,['/panel']],$unused]],
    'our nameservers with hosting that gives no link'=>[$elsewhere('hosting',true),'support',[['ours',true,[$to]],$unused]],
    'our nameservers with suspended hosting'=>[$elsewhere('ours',false,['panel'=>['url'=>'/services/7','label'=>'Synthetic service']],['suspended'=>true]),'hosting',[['ours',true,['/services/7']],$unused]],
    'another provider'=>[$elsewhere('other'),null,[['other',true,[]],$unused]],
    'another provider beside active hosting'=>[$elsewhere('other',true,$panel),null,[['other',true,[]],['ours',false,['/panel']],$unused]],
    'the registrar'=>[['family'=>['kind'=>'dns','state'=>'complete','host'=>'registrar','places'=>$families::places('registrar',false,'Enom')]],'dns',[['registrar',true,['/domains/1/manage/dns']]]],
    'the registrar beside active hosting'=>[$panel+['family'=>['kind'=>'dns','state'=>'complete','host'=>'registrar','switch'=>true,'places'=>$families::places('registrar',true,'Enom')]],'dns',[['registrar',true,['/domains/1/manage/dns']],['ours',false,['/domains/1?edit=nameservers&set=site#edit-nameservers','/panel']]]],
    'a page without a registrar read'=>[[],'dns',[['registrar',true,['/domains/1/manage/dns']]]],
]as$case=>[$dns,$opens,$listed]){
    $have=$management();$have['dns']=isset($dns['label'])?$dns:$dns+$have['dns'];$have['ds']['actions']=[];$dnsRow=$read($domain(['registrar'=>'Enom','management'=>$have]))['dns'];
    same([$opens,$listed],[$dnsRow['opens'],$dnsRow['places']],'Places on the DNS records row: '.$case);
}
$dnsRow=$read($domain(['registrar'=>'Enom']))['dns'];same([2],$dnsRow['counts'],'The registrar\'s place counts its records');
// Nameservers nobody could read: no place is offered as the live one, and the row leads to support.
$have=$management();$have['dns']['family']=['kind'=>'dns','state'=>'complete','host'=>null,'places'=>[]];$dnsRow=$read($domain(['registrar'=>'Enom','management'=>$have]))['dns'];
same([null,[],[$to]],[$dnsRow['opens'],$dnsRow['places'],$dnsRow['links']],'Unread nameservers offer no place');
// That link is named for where it goes, as the page notice names it: the ticket form, or the host's own contact when tickets are off.
$missing=\Paymenter\Extensions\Servers\Domains\Presentation\Missing::class;$labels=[];
foreach([false,true] as $ticketsOff){
    config(['settings.tickets_disabled'=>$ticketsOff,'domains.support_url'=>'mailto:help@example.test']);$to=$missing::supportUrl();
    $have=$management();$have['dns']=$elsewhere('ours');$d=$domain(['management'=>$have,'changesUnavailable'=>true]);
    $links=storefrontDom($render($d,$summary($d,['urls'=>['detail'=>'/domains/1','support'=>$to]])));
    $said=static fn(string $where)=>$norm($links->query($where.'//a[@href="'.$to.'"]')->item(0));
    same([$labels[]=$missing::ticket($to)['label'],end($labels)],[$said('//*[@data-domains-key="dns"]'),$said('//*[@data-piece="notice"]')],'The DNS row and the notice name the support link the same way, tickets '.($ticketsOff?'off':'on'));
}
config(['settings.tickets_disabled'=>false,'domains.support_url'=>null]);expect($labels[0]!==$labels[1],'A mail link is not called a ticket');
$have=$management();$have['dns']=$elsewhere('other');$have['ds']['actions']=[];
// A nameserver change on its way: nobody knows yet who answers, whoever answered before.
foreach([$management(),$have,array_replace_recursive($have,['dns'=>['family_only'=>false]])] as $was){
    $dnsRow=$read($domain(['registrar'=>'Enom','management'=>array_replace_recursive([...$was,'dns'=>[...$was['dns'],'family'=>['places'=>[],'moving'=>true]+($was['dns']['family']??['kind'=>'dns','state'=>'complete'])]],['nameservers'=>['progress'=>['id'=>9,'pending'=>true,'text'=>'Sending']]])]))['dns'];
    same([null,\Paymenter\Extensions\Servers\Domains\Presentation\State::Checking->value,[],[]],[$dnsRow['opens'],$dnsRow['state'],$dnsRow['links'],$dnsRow['places']],'The DNS records row waits for a nameserver change');
}
// Hosting added later: our line offers the switch only while nameservers can change, and the editor opens with our set chosen.
$have=$management(['nameservers'=>['inUse'=>'registrar','own'=>['dns1.registrar.example','dns2.registrar.example']]]);$have['dns']['family']=['kind'=>'dns','state'=>'complete','host'=>'registrar','switch'=>true,'places'=>$families::places('registrar',true,'Enom')];
$fixed=$have;$fixed['nameservers']['actions']=[];same([['registrar',true,['/domains/1/manage/dns']],['ours',false,[]]],$read($domain(['registrar'=>'Enom','management'=>$fixed]))['dns']['places'],'No switch while nameservers cannot change');
foreach(['site'=>'site','unknown'=>'registrar'] as $asked=>$chosen){
    request()->query->replace(['edit'=>'nameservers','set'=>$asked]);$opened=storefrontDom($render($d=$domain(['registrar'=>'Enom','management'=>$have]),$summary($d)));request()->query->replace([]);
    same([$chosen],array_map(static fn($set)=>$set->value,iterator_to_array($opened->query('//dialog[@id="edit-nameservers"][@open]//input[@name="set"][@checked]/@value'))),'The editor opens on the set asked for: '.$asked);
}
// The nameserver editor offers the site's set, this registrar's own and Custom, with the one in use chosen and no link that leaves it. A set that would replace the records in use says what the switch costs: the registrar's counts the records it keeps.
$own=['dns1.registrar.example','dns2.registrar.example'];
foreach([0,1,5] as $kept){foreach([true,false] as $idle){
    $have=$management(['nameservers'=>['own'=>$own,'inUse'=>$idle?'site':'registrar'],'dns'=>['saved'=>$idle,'fixed'=>[]]]);$have['dns']['records']=array_fill(0,$kept,['name'=>'@','type'=>'A','address'=>'192.0.2.1']);
    $host=$idle?'ours':'registrar';$row=['kind'=>'dns','label'=>'DNS records','state'=>$idle?'unsupported':'complete','host'=>$host,'places'=>$families::places($host,false,'Enom')];
    $owned=$families::owner($domain(['registrar'=>'Enom','management'=>$have]),['rows'=>[$row],'registrar_key'=>'namesilo','notice'=>null,'last_complete_at'=>null,'current_read'=>false]);
    if($idle){$held=$have;$held['dns']['actions']=[];$held=$families::owner($domain(['registrar'=>'Enom','management'=>$held]),['rows'=>[$row],'registrar_key'=>'namesilo','notice'=>null,'last_complete_at'=>null,'current_read'=>false]);
        same([true,false],[$owned->management['dns']['idle']['edit'],$held->management['dns']['idle']['edit']],'A saved list opens for editing only while its page can save');}
    $html=$render($owned,$summary($owned));$nsEditor=storefrontDom($html);$choice=$nsEditor->query('//dialog[@id="edit-nameservers"]//form')->item(0);
    $cost=static fn(string $set):?string=>$nsEditor->query('.//*[@data-set-cost="'.$set.'"]',$choice)->item(0)?->textContent;
    same([$idle?$kept:null,$idle,0,$idle?'site':'registrar'],[$cost('registrar')===null?null:(int)preg_replace('/\D+/','',$cost('registrar')),$cost('site')===null,$nsEditor->query('.//fieldset//a',$choice)->length,$nsEditor->query('.//input[@name="set"][@checked]/@value',$choice)->item(0)->value],'The registrar choice counts '.$kept.' records, '.($idle?'saved':'in use'));
    same($idle?[['ours',true,[$missing::supportUrl()]],['registrar',false,[$have['dns']['url']]]]:[['registrar',true,[$have['dns']['url']]]],domainPage($html)['dns']['places'],'The registrar\'s place leads to its '.$kept.' records, '.($idle?'saved':'in use'));
    same([['site','registrar','custom'],['site'=>$have['nameservers']['defaultServers'],'registrar'=>$own]],[array_map(static fn($set)=>$set->value,iterator_to_array($nsEditor->query('.//input[@name="set"]/@value',$choice))),json_decode($choice->getAttribute('data-sets'),true)],'The sets are the site\'s and this registrar\'s own');
}}
// A refusal for want of a glue record links the glue editor, the one link inside the nameserver editor.
app('view')->share('errors',(new Illuminate\Support\ViewErrorBag)->put('default',new Illuminate\Support\MessageBag(['nameservers'=>\Paymenter\Extensions\Servers\Domains\Management\Changes\OwnerNameservers::message(['kind'=>'glue','hosts'=>['ns1.'.$name]],'',$name)])));
session(['domains_failed_form'=>$management()['nameservers']['url']]);$refused=storefrontDom($render($plain=$domain(),$summary($plain)));
same(['/domains/1?edit=glue-add#edit-glue-add'],array_map(static fn($a)=>$a->value,iterator_to_array($refused->query('//dialog[@id="edit-nameservers"]//fieldset//a/@href'))),'The glue refusal links its fix');
// The reason stands under the choice that was refused, and only a typed list is marked wrong.
$owned=$domain(['management'=>$management(['nameservers'=>['own'=>$own,'inUse'=>'site']])]);if(!request()->hasSession()){request()->setLaravelSession(app('session.store'));}
foreach(['registrar'=>$own,'custom'=>['ns1.typed.example','ns2.typed.example']] as $set=>$servers){
    session(['_old_input'=>['nameservers'=>implode("\n",$servers)]]);$refused=storefrontDom($render($owned,$summary($owned)));
    same([[$set],[$set],$set==='custom'?1:0],[array_map(static fn($node)=>$node->value,iterator_to_array($refused->query('//*[@id="domains-ns-error"]/preceding::input[@name="set"][1]/@value'))),array_map(static fn($node)=>$node->value,iterator_to_array($refused->query('//input[@name="set"][@checked]/@value'))),
        $refused->query('//textarea[@id="domains-ns"][@aria-invalid]')->length],'The refusal stands with its choice: '.$set);
}
session(['_old_input'=>[]]);
app('view')->share('errors',new Illuminate\Support\ViewErrorBag);session(['domains_failed_form'=>null]);
$nsEditor=storefrontDom($render($plain=$domain(),$summary($plain)));same(['site','custom'],array_map(static fn($set)=>$set->value,iterator_to_array($nsEditor->query('//dialog[@id="edit-nameservers"]//input[@name="set"]/@value'))),'A registrar without nameservers of its own is no choice');
// Editors open in a dialog; without script the link opens it on the server.
same(['/domains/1?edit=nameservers#edit-nameservers'],$page['nameservers']['links'],'Change opens the editor');
same(1,$dom->query('//dialog[@id="edit-nameservers"][not(@open)]//textarea[@name="nameservers"]')->length,'Editor dialog closed by default');
expect(str_contains($html,\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms::NAMESERVERS_RISK),'Changing nameservers warns of the service risk');
expect(str_contains($html,\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms::lockRisk($name)),'Turning the lock off warns of the risk');
foreach(['lock','auth_code_email']as$cap){same([['/domains/1/manage/'.$cap],1],[$page[$cap]['forms'],$dom->query('//form[@action="/domains/1/manage/'.$cap.'"][@data-confirm]//dialog[not(@open)]//button[@name="confirmed"]')->length],'Confirms in a dialog: '.$cap);}
same(0,$dom->query('//dialog[@id="edit-contacts"]//select[@name="role"]')->length,'One contact form, no role to pick');
same(['Jane','US','+1 650-555-0100'],[$dom->query('//dialog[@id="edit-contacts"]//input[@name="contact[first_name]"]')->item(0)->getAttribute('value'),$dom->query('//dialog[@id="edit-contacts"]//select[@name="contact[country]"]/option[@selected]')->item(0)->getAttribute('value'),$dom->query('//dialog[@id="edit-contacts"]//input[@name="contact[phone]"]')->item(0)->getAttribute('value')],'Dialog opens on the owner details, with the saved phone readable in + form');
$isolated=['staged'=>true,'actions'=>['contacts'=>'/domains/1/manage/contacts']];
$d=$domain(['management'=>$management(['contacts'=>$isolated])]);$dom=storefrontDom($html=$render($d,$summary($d)));$contacts=domainPage($html)['contacts'];
same(['/domains/1/manage/contacts'],$contacts['forms'],'Isolated-profile registrar uses one ordinary save form');
same('text',$dom->query('//dialog[@id="edit-contacts"]//input[@name="contact[first_name]"]')->item(0)->getAttribute('type'),'Contact details remain editable');
same(0,$dom->query('//*[@data-domains-key="contacts"]//a[contains(@href,"new=1")]')->length,'No manual profile start-over action');
same(0,$dom->query('//input[@type="checkbox"]')->length,'No checkboxes on the page');
// Slots, and the Auto-renew row with its switch.
same([['2027-03-01'],false,false],[$page['expires']['dates'],isset($page['invoice']),isset($page['due'])],'The slots of a domain without a renewal invoice');
expect(str_contains($page['renewal_price']['text'],'$14.99'),'The renewal price');
same(['/domains/1?edit=renew#edit-renew'],$page['renew']['links'],'Renew now opens its dialog');
same('0',$dom->query('//form[@id="form-auto-renew"]//input[@name="enabled"]')->item(0)?->getAttribute('value'),'Enabled renewal action requests turning it off');

same(1,$dom->query('//form[@id="form-auto-renew"][@action="/domains/1/auto-renew"]//input[@name="enabled"][@value="0"]')->length,'The auto-renew form requests turning off future invoices');
same(1,$dom->query('//form[@id="form-auto-renew"]//dialog[@id="confirm-auto-renew"]//button[@name="confirmed"][@value="1"]')->length,'Turning off auto-renew requires confirmation');
same([false,false],[isset($page['notice']),isset($page['history'])],'An active domain has no notice, and no History without entries');

// The Auto-renew row names the linked method, with the payment link when there is one.
$on=$domain(['renewal'=>'On','actions'=>['show'=>'/domains/1','autoPay'=>'/services/1#auto-pay']]);
$autoPay=static fn(OwnedDomain $d)=>$read($d)['auto_renew']['links'];
same(['/services/1#auto-pay'],$autoPay($on),'Renewal links to the service payment controls');
$on=$domain(['renewal'=>'On','autoPay'=>true]);
same([],$autoPay($on),'No payment link without its URL');
$linked=$domain(['renewal'=>'On','autoPay'=>true,'autoPayMethod'=>'Visa **** 4242','actions'=>['show'=>'/domains/1','autoPay'=>'/account/payment-methods']]);
expect(str_contains($read($linked)['auto_renew']['text'],'4242'),'The row names the linked card');

// An unlinked domain can still link its payment method, whether Auto Pay is on for the account or not.
foreach([true,false]as$account){same(['/account/payment-methods'],$autoPay($domain(['renewal'=>'On','autoPay'=>false,'autoPayAccount'=>$account,'actions'=>['show'=>'/domains/1','autoPay'=>'/account/payment-methods']])),'An unlinked domain links to the payment methods');}
// Auto Pay has nothing to pay while Auto-renew is off, so the row and its link leave.
$off=$domain(['renewal'=>'Off','renewalOff'=>'owner','autoRenew'=>['url'=>'/domains/1/auto-renew','enabled'=>false],'actions'=>['show'=>'/domains/1','autoPay'=>'/services/1#auto-pay']]);
same([],$autoPay($off),'No Auto Pay link while Auto-renew is off');
// An open renewal invoice is one link, in its slot, and Renew now is away.
$issued=['name'=>'INV-9','url'=>'/invoices/9','status'=>'pending','action'=>'pay'];
$d=$domain(['renewalDue'=>'2027-02-01','renewNow'=>['invoice'=>'/invoices/9'],'invoiceLink'=>$issued]);$dom=storefrontDom($render($d,$summary($d)));
$page=$read($d);
same(['pending','INV-9',['/invoices/9'],['2027-02-01']],[$page['invoice']['state'],$page['invoice']['invoice'],$page['invoice']['links'],$page['due']['dates']],'The invoice slots');
same([['/invoices/9?pay=1'],false,0],[$page['pay']['links'],isset($page['renew']),$dom->query('//dialog[@id="edit-renew"]')->length],'Pay is the one button, with no second request while an invoice is open');
$d=$domain(['renewalDue'=>'2027-02-01','renewNow'=>['invoice'=>'/invoices/9','declined'=>true],'invoiceLink'=>$issued]);
expect(str_contains($read($d)['invoice']['text'],DomainPage::DECLINED),'A failed charge says so with its next step');
foreach(['paid'=>['open',['/invoices/9']],'cancelled'=>['support',[\Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl()]],'review'=>[null,[]]]as$state=>[$opens,$links]){
    $page=$read($domain(['renewNow'=>['status'=>$state],'invoiceLink'=>['status'=>$state,'action'=>$opens]+$issued]));
    same([$state,'INV-9',$links,false],[$page['invoice']['state'],$page['invoice']['invoice'],$page['invoice']['links'],isset($page['renew'])],'Invoice slot: '.$state);
}

// Auto-renew off by the owner, and stopped by staff.
$d=$domain(['renewal'=>'Off','renewalOff'=>'owner','autoRenew'=>['url'=>'/domains/1/auto-renew','enabled'=>false]]);$html=$render($d,$summary($d));$dom=storefrontDom($html);
same('1',$dom->query('//form[@id="form-auto-renew"]//input[@name="enabled"]')->item(0)?->getAttribute('value'),'Disabled renewal action requests turning it on');

$d=$domain(['renewal'=>'Off','renewalOff'=>'staff','autoRenew'=>[],'renewNow'=>[]]);$dom=storefrontDom($render($d,$summary($d)));
same(0,$dom->query('//form[@id="form-auto-renew"]')->length,'A staff stop cannot be undone by the customer');


// Missing expiry; pending transfer; setup; cutoff; import; demo sync paused; test mode.
// Renew now needs a registrar expiry, so a domain without one has no Renew now.
$expires=$read($domain(['expiry'=>null,'renewNow'=>[]]))['expires'];
same(['not_read_yet',[]],[$expires['state'],$expires['links']],'Unread expiry fills in by itself');
// An order that ended without a domain: its slots, and a notice only where the customer has a step.
$support=['/tickets/create'];$gone=['expiry'=>null,'renewal'=>'','renewNow'=>[],'autoRenew'=>[],'management'=>[]];
foreach([
    'cancelled unpaid'=>['Cancelled',['unpaid'=>true],['status'],null],
    'refunded'=>['Cancelled',['money'=>['refunded',1099,0,0]],['status','returned'],null],
    'credited'=>['Cancelled',['money'=>['credited',0,1099,0]],['status','returned'],null],
    'refunded and credited'=>['Cancelled',['money'=>['returned',999,100,0]],['status','returned'],null],
    'refund pending'=>['Under review',['money'=>['pending',0,0,1099]],['status','returned'],null],
    'refund that went only partly'=>['Under review',['money'=>['sent',500,100,499]],['status','returned'],null],
    'refund being checked'=>['Under review',['money'=>['review',0,0,0]],['status'],'cancelled'],
    'cancelled, nothing returned yet'=>['Under review',[],['status'],'cancelled'],
    'failed'=>['Failed',['state'=>'failed'],['status'],'failed'],
]as$state=>[$status,$order,$slots,$says]){
    $order+=['state'=>'cancelled','kind'=>'registration'];
    [$key, $reason]=OwnedDomains::orderStatus([],new \Paymenter\Extensions\Servers\Domains\Models\Domain,$order);
    $page=domainPage($html=$render($d=$domain(['status'=>$status,'tone'=>'warn','statusReason'=>$reason,'statusReasonKey'=>DomainStates::reasonKey($key,$order),'order'=>$order]+$gone),$summary($d)));expect(!str_contains($html,'data-piece="sheet"'),'An ended order has no empty panel: '.$state);
    same([$slots,$says,$says===null?[]:$support],[array_keys(array_diff_key($page,['notice'=>1,'notices'=>1,'history'=>1])),$page['notice']['state']??null,$page['notice']['links']??[]],'An ended order: '.$state);
    if($reason!==null){same($says===null,str_contains($page['status']['text'],$reason),'Only a return without a notice keeps the cancellation reason: '.$state);}
    foreach(array_filter($order['money']??[],static fn($part)=>is_int($part)&&$part>0)as$part){same(1,substr_count($page['returned']['text'],\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::charge($part)),'Each amount once: '.$state);}
}
same(['not_set','contacts'],$shown($read($domain(['owner'=>null])),'contacts'),'Contacts not on file are added');
same(['not_read_yet','lock'],$shown($read($domain(['management'=>$management(['lock'=>['state'=>null]])])),'lock'),'Unknown lock can still be set');
$pending=$domain(['status'=>'Pending transfer','tone'=>'prog','renewal'=>'','expiry'=>null,'management'=>[],'renewNow'=>[],'autoRenew'=>[],'actions'=>['show'=>'/domains/1','code'=>'/domains/1/transfer-code'],
    'transfer'=>['open'=>true,'received'=>false,'phase'=>'editing']]);
$page=$read($pending,['expiryWaits'=>'transfer']);
same(['/domains/1/transfer-code'],$page['notice']['links'],'The pending transfer notice asks for the auth code');
same([null,[],false],[$page['expires']['state'],$page['expires']['links'],isset($page['auto_renew'])],'A pending transfer has no expiry to fix and no renewal');
$saved=new OwnedDomain(...[...get_object_vars($pending),'transfer'=>['open'=>true,'received'=>true,'phase'=>'editing']]);
$html=$render($saved);
same([1,false],[storefrontDom($html)->query('//a[@href="/domains/1/transfer-code"]')->length,isset(domainPage($html)['notice'])],'Saved transfer code still offers the authorized editor, with no notice');
$setup=static fn(array $s,array $t=[])=>$domain(['status'=>'Action required','tone'=>'warn','renewal'=>'','management'=>[],'actions'=>['show'=>'/domains/1','setup'=>'/domains/1/setup'],'setup'=>$s+['defaultNameservers'=>'our nameservers'],'transfer'=>$t]);
foreach([[['defaults'=>true,'contacts'=>false],[]],[['defaults'=>false,'contacts'=>true],[]],[['defaults'=>false,'contacts'=>true],['phase'=>'cutoff','open'=>false,'received'=>false]]]as[$s,$t]){
    same(['/domains/1/setup'],domainPage($render($setup($s,$t)))['notice']['links'],'The setup notice opens setup: '.json_encode([$s,$t]));}
$import=$domain(['status'=>'Under review','tone'=>'prog','renewal'=>'','management'=>[],'renewNow'=>[],'autoRenew'=>[],'setupPending'=>true]);
same([\Paymenter\Extensions\Servers\Domains\Presentation\Missing::supportUrl()],domainPage($render($import))['notice']['links'],'The import notice leads to support');
$page=$read($domain(['management'=>[],'demo'=>true,'syncPaused'=>true]),['demo'=>true]);
same([['/tickets/create'],['not_read_yet',null]],[$page['notice']['links'],$shown($page,'nameservers')],'The sync notice opens a support ticket, and paused nameservers are not read yet');
$paused=$domain(['demo'=>true,'syncPaused'=>true,'management'=>$management(['dns'=>['records'=>null],'ds'=>['records'=>null],'lock'=>['state'=>null],'privacy'=>['state'=>null]])]);$html=$render($paused,$summary($paused,['demo'=>true]));$dom=storefrontDom($html);$page=domainPage($html);
foreach(['nameservers','dns','lock']as$id){same(['not_read_yet',null],$shown($page,$id),'Paused '.$id.' is Not read yet with no action');}
same(1,$dom->query('//h1//span[contains(@class,"domains-demo-tag")][not(contains(@class,"domains-demo-tag--test"))]')->length,'Demo tag');
$test=$domain(['testEnvironment'=>true]);$dom=storefrontDom($html=$render($test));
same(1,$dom->query('//h1//span[contains(@class,"domains-demo-tag--test")]')->length,'Test tag');
same(false,isset(domainPage($html)['notice']),'Test mode adds no banner');
same(false,DomainPage::notice($domain())!==null,'No notice for an active domain');
same('Changes are on hold: DNS, nameservers and contacts are Off. Contact us to turn them on.',DomainPage::notice($domain(['changesUnavailable'=>true,'changesRefused'=>Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement::SWITCH_OFF]),'/tickets/create')['text']??null,'Customers read the same reason and their next step');
// With Orders off, a renewal check notice says the pause, not that changes open once the renewal is confirmed.
$renewalCheck=['body'=>'We’re checking your renewal.'];$offText=DomainPage::notice($domain(['changesUnavailable'=>true,'changesRefused'=>'Registrar processing is disabled.','renewNow'=>['status'=>'review','check'=>$renewalCheck]]),'/tickets/create')['text']??'';
same($renewalCheck['body'].' '.DomainPage::PAUSED,$offText,'Renewal check beside Orders off names the full pause reason');
$combinedCheck=[...$renewalCheck,'brief'=>'Renewal under review.'];
$nameserverNotice=DomainPage::notice($domain(['dnsCorrection'=>true,'management'=>[]]),'/tickets/create');
foreach([false,true] as $ordersOff){
    $combined=DomainPage::notice($domain(['dnsCorrection'=>true,'management'=>[],'changesUnavailable'=>$ordersOff,
        'changesRefused'=>$ordersOff?'Registrar processing is disabled.':null,'renewNow'=>['status'=>'review','check'=>$combinedCheck]]),'/tickets/create');
    same([...$nameserverNotice,'text'=>$nameserverNotice['text'].' '.$combinedCheck['brief'].($ordersOff?' '.DomainPage::PAUSED:'')],$combined,
        'Combined nameserver and renewal notice retains the customer step and names the Orders pause when present');
}

// Each state: its slots, rows, button, and what Auto-renew opens.
$set=static function(array $keys):array{sort($keys);return $keys;};
$auto=static fn(bool $on)=>['autoRenew'=>['url'=>'/domains/1/auto-renew','enabled'=>$on],...($on?[]:['renewal'=>'Off','renewalOff'=>'owner'])];
$pays=['actions'=>['show'=>'/domains/1','autoPay'=>'/account/payment-methods'],'registrar'=>'Enom'];
$open=$pays+['renewalDue'=>'2027-02-01','renewNow'=>['invoice'=>'/invoices/9'],'invoiceLink'=>['left'=>'$14.99']+$issued,'autoPay'=>false,'autoPayCovers'=>null];
$sending=$pays+['renewNow'=>['status'=>'processing'],'invoiceLink'=>['status'=>'processing','action'=>'open']+$issued];
$expired=$pays+['status'=>'Expired','tone'=>'err','statusReasonKey'=>'expired','daysLeft'=>-3,'expiry'=>'2026-10-20'];
// The selected notice and head button can only replace the exact step they cover.
$awaitingCode=RequestStatus::waitWord(OperationEvent::Wait->target(),Operations::CODE_WAIT);
$awaitingPayment=RequestStatus::waitWord(OperationEvent::Wait->target(),null);
$needsSetup=['actions'=>['show'=>'/domains/1','setup'=>'/domains/1/setup'],'setup'=>['required'=>true]];
$needsCode=['actions'=>['show'=>'/domains/1','code'=>'/domains/1/code'],'transfer'=>['open'=>true,'received'=>false],'order'=>['state'=>'paid','kind'=>'transfer','next'=>$awaitingCode]];
$cancelled=['state'=>'cancelled','kind'=>'registration'];
foreach([
    'setup hold'=>['setup_required',$needsSetup+['order'=>['state'=>'paid','kind'=>'registration','next'=>'setup_required']],['setup_required'],null],
    'setup plus missing auth code'=>[$awaitingCode,['actions'=>$needsSetup['actions']+$needsCode['actions']]+$needsSetup+$needsCode,['setup_required'],$awaitingCode],
    'auth code alone'=>[$awaitingCode,$needsCode,[$awaitingCode],null],
    'contact setup after cutoff'=>['setup_required',['setup'=>['contacts'=>true],'transfer'=>['phase'=>'cutoff']]+$needsSetup,['setup_required'],null],
    'optional setup'=>[$awaitingCode,['setup'=>['defaults'=>true,'defaultNameservers'=>'our nameservers']]+$needsSetup+$needsCode,['setup_optional'],$awaitingCode],
    'rejected transfer with refund notice'=>['needs_review',['order'=>['kind'=>'transfer','money'=>['review',0,0,0]]+$cancelled,'rejectedAcquisition'=>'transfer'],['order_cancelled'],'transfer_stays'],
    'cancelled order with notice'=>['needs_review',['order'=>$cancelled],['order_cancelled'],null],
    'cancelled order without notice'=>['needs_review',['order'=>['money'=>['pending',0,0,1099]]+$cancelled],[],'order_cancelled'],
    'failed transfer'=>['transfer_rejected',['order'=>['kind'=>'transfer','state'=>'failed']],['transfer_rejected'],'transfer_stays'],
    'failed registration'=>['registration_rejected',['order'=>['kind'=>'registration','state'=>'failed']],['registration_rejected'],null],
    'import confirmation'=>['adoption_pending',['setupPending'=>true],['adoption_pending'],null],
    'held transfer'=>['held',['order'=>['kind'=>'transfer','state'=>'paid','progress'=>'held']],['held','uncertain'],null],
    'unconfirmed transfer'=>['uncertain',['order'=>['kind'=>'transfer','state'=>'paid','check'=>['title'=>'Wait','body'=>'Checking']]],['held','uncertain'],null],
    'warning about a transfer'=>['uncertain',['transfer'=>['notice'=>['tone'=>'warning','title'=>'Wait','body'=>'Checking']]],[],'uncertain'],
    'staff confirmation'=>['held',['order'=>['kind'=>'transfer','state'=>'paid','confirmation'=>true]],[],'held'],
    'normal paid order'=>['uncertain',['order'=>['kind'=>'transfer','state'=>'paid','progress'=>'uncertain','retrying'=>true]],[],'uncertain'],
    'unpaid order'=>[$awaitingPayment,['order'=>['state'=>'unpaid']],[],null],
    'processing order'=>[$awaitingPayment,['order'=>['state'=>'unpaid','processing'=>true]],[],null],
    'suspected departure'=>['departure_suspected',['departureSuspected'=>true],[],'departure_suspected'],
    'paused sync'=>['active_no_expiry',['syncPaused'=>true],[],'active_no_expiry'],
    'unrelated nameserver correction'=>['active_no_expiry',['dnsCorrection'=>true],[],'active_no_expiry'],
    'first read'=>['active_no_expiry',['management'=>['dns'=>['family'=>['initial_read_pending'=>true]]]],[],'active_no_expiry'],
    'changes off'=>['active_no_expiry',['changesUnavailable'=>true,'changesRefused'=>\Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement::SWITCH_OFF],[],'active_no_expiry'],
    'unrelated changes hold'=>['active_no_expiry',['changesUnavailable'=>true],[],'active_no_expiry'],
    'unrelated read notice'=>['active_no_expiry',['recordNotice'=>DomainPage::READ_BLOCKS],[],'active_no_expiry'],
]as$case=>[$state,$facts,$covers,$remaining]){
    $key=DomainStates::reasonKey($state,$facts['order']??[],$facts['rejectedAcquisition']??null);
    $d=$domain(['statusReasonKey'=>$key,'statusReason'=>$key]+$facts+$gone);
    $notice=DomainPage::notice($d);$sheet=DomainPage::sheet($d);
    if($case==='setup hold'){expect(str_contains($read($d)['expires']['text'],DomainPage::INVOICE['paid']),'The paid order confirms payment while setup is open');}
    same([$covers,$remaining],[$notice['covers']??[],DomainPage::statusReason($d,$notice,$sheet)===null?null:$key],'Reason under the status: '.$case);
}
$usual=['nameservers','dns','registrar','auto_renew','contacts','lock','auth_code_email'];$late=array_values(array_diff($usual,['auto_renew']));
$buttons=['renew','pay','keep_support'];
foreach([
    'active'=>[$pays,['status','expires','renewal_price'],$usual,'renew','auto_renew'],
    'paused'=>[$pays+['invoicesScheduled'=>false],['status','expires','renewal_price'],$usual,'renew','auto_renew'],
    'paused, off'=>[$pays+['invoicesScheduled'=>false]+$auto(false),['status','expires','renewal_price'],$usual,'renew',null],
    'invoice open'=>[$open,['status','expires','invoice','due','auto_pay'],$usual,'pay','auto_renew'],
    'payment processing'=>[$sending,['status','expires','invoice'],$usual,null,'auto_renew'],
    'auto-renew off'=>[$pays+$auto(false),['status','expires','renewal_price'],$usual,'renew','auto_renew'],
    'last 30 days'=>[$pays+['daysLeft'=>16,'renewBy'=>'2027-02-28'],['status','expires','renew_by','renewal_price'],$usual,'renew','auto_renew'],
    'last 30 days, invoice open'=>[$open+['daysLeft'=>16,'renewBy'=>'2027-02-28'],['status','expires','renew_by','invoice','due','auto_pay'],$usual,'pay','auto_renew'],
    'expired, late renewal'=>[$expired+['renewNow'=>['url'=>'/domains/1/renew','terms'=>[1],'late'=>true]],['status','expires','renewal_price'],$late,'renew',null],
    'ending'=>[$pays+['renewal'=>'Off','renewalOff'=>'cancellation','autoRenew'=>[]],['status','expires'],$usual,'keep_support',null],
    'ending, invoice still payable'=>[$open+['renewal'=>'Off','renewalOff'=>'cancellation','autoRenew'=>[],'renewBy'=>'2027-02-07'],['status','expires','invoice','due','auto_pay'],$usual,'keep_support',null],
]as$state=>[$facts,$slots,$rows,$button,$opens]){
    $html=$render($d=$domain($facts),$summary($d));$page=domainPage($html);$keys=array_keys($page);
    same([$set($slots),$set($rows),$button===null?[]:[$button]],[$set(array_intersect($keys,array_keys(\Paymenter\Extensions\Servers\Domains\Presentation\DomainSheet::SLOTS))),$set(array_intersect($keys,$usual)),array_values(array_intersect($keys,$buttons))],'Slots, rows and the one button: '.$state);
    same([$opens,false,$button==='renew'],[$page['auto_renew']['opens']??null,isset($page['notice']),str_contains($html,'id="edit-renew"')],'What opens, and no notice: '.$state);
}
same([['/invoices/9'],['/tickets/create'],[]],[$page['invoice']['links'],$page['keep_support']['links'],$page['auto_renew']['links']],'An ending domain keeps its invoice link and one request for help');
// Past expiry with nothing to renew or pay, the one notice asks for a ticket. A closed invoice doesn't ask again, and a payment on its way needs no ticket.
$invoiced=static fn(string $state,string $action)=>$read($domain($expired+['renewNow'=>['status'=>$state],'invoiceLink'=>['status'=>$state,'action'=>$action]+$issued]));
$none=$read($domain($expired+['renewNow'=>[]]));$closed=$invoiced('closed','support');
same([$support,array_values(array_intersect(array_keys($none),$buttons)),$support,[],false],[$none['notice']['links'],[],$closed['notice']['links'],$closed['invoice']['links'],isset($invoiced('paid','open')['notice'])],'An expired domain with no way to renew asks for a ticket once');
same(['paused','ending',true],[$read($domain($pays+['invoicesScheduled'=>false]))['auto_renew']['state'],$page['status']['state'],$read($domain($pays+['invoicesScheduled'=>false]+$auto(false)))['auto_renew']['blocked']],'Paused and Ending say so, and Turn on waits while renewal invoices are paused');
same([['/account/payment-methods'],['2027-02-28']],[$read($domain($open))['auto_pay']['links'],$read($domain($pays+['daysLeft'=>16,'renewBy'=>'2027-02-28']))['renew_by']['dates']],'Auto Pay opens the payment methods, and the last day online is a date');
// Renewal invoices are paused and Turn on waits. Its help points to a manual renewal only where one is offered.
$help=static function(array $facts)use($render,$domain,$pays,$auto):string{$dom=new DOMDocument;@$dom->loadHTML('<?xml encoding="utf-8" ?>'.$render($domain($facts+$pays+['invoicesScheduled'=>false]+$auto(false))));return trim($dom->getElementById('auto-renew-paused')?->textContent??'');};
[$offered,$none,$paid]=[$help([]),$help(['renewNow'=>[]]),$help(['renewNow'=>['status'=>'paid']])];
expect($none!==''&&$none!==$offered&&$paid===$none&&str_starts_with($offered,$none),'Paused invoices point to a manual renewal only when one is offered');
// The auth code row says where the code goes, whatever else it says.
foreach(['redemption'=>['redemption'=>true,'management'=>$management(['auth_code_email'=>['actions'=>[]]])],'a request under way'=>['management'=>$management(['auth_code_email'=>['progress'=>['id'=>7,'pending'=>true,'text'=>'Synthetic progress.']]])],
    'a request accepted'=>['management'=>$management(['auth_code_email'=>['progress'=>['id'=>7,'pending'=>false,'accepted'=>true,'text'=>'Synthetic progress.']]])]]as$state=>$facts){
    expect(str_contains($read($domain($facts))['auth_code_email']['text'],'Synthetic recipient'),'The auth code row says who gets it: '.$state);
}

// History: changes with dates and renewal invoices.
$d=$domain(['progress'=>[['label'=>'Nameservers','state'=>'Completed','date'=>'2026-10-20'],['label'=>'WHOIS privacy','state'=>'Completed','date'=>'2026-10-21','by'=>'Ada']],'history'=>[['number'=>'INV-7','status'=>'Paid','url'=>'/invoices/7','date'=>'2026-09-30']]]);$history=domainPage($render($d))['history'];
same([['completed',['2026-10-21'],[]],['completed',['2026-10-20'],[]],['paid',['2026-09-30'],['/invoices/7']]],array_map(static fn($step)=>[$step['state'],array_map(static fn($at)=>substr($at,0,10),$step['dates']),$step['links']],$history),'History steps, newest first: how each ended, when, and its invoice');
expect(str_contains($history[0]['text'],'Ada'),'A privacy change keeps its actor');
expect(str_contains($history[2]['text'],'INV-7'),'An invoice step names its invoice');
// Rows carry the site's time zone, so the order is the moment's and not the text's. A row without a date stays last.
$d=$domain(['progress'=>[['label'=>'WHOIS privacy','state'=>'Completed'],['label'=>'Nameservers','state'=>'Completed','date'=>'2026-10-21T01:00:00+00:00'],['label'=>'Registrar lock','state'=>'Completed','date'=>'2026-10-20T23:30:00-08:00']]]);
same(['Registrar lock','Nameservers','WHOIS privacy'],array_column($d->historySteps(),'label'),'History is in the order things happened');

same(['/domains/1?edit=nameservers#edit-nameservers'],$read($domain(['dnsCorrection'=>true]))['notice']['links'],'Refused registration DNS leads to the nameserver editor');
same(['/tickets/create'],$read($domain(['dnsCorrection'=>true,'management'=>[]]))['notice']['links'],'Support handles correction when editing is disabled');
foreach([[true,null,'/domains/1?edit=nameservers#edit-nameservers'],[false,'/support','/support'],[false,null,null]]as[$editor,$support,$url]){
    same($url,DomainPage::notice($domain(['dnsCorrection'=>true,'management'=>$editor?$management():[]]),$support)['action']['url']??null,'Correction action follows actual availability');
}
// A read that keeps another editor closed does not hide the correction the customer can make now. Without the nameserver editor the read line leads.
foreach([true,false] as $editor){
    $both=DomainPage::notice($domain(['dnsCorrection'=>true,'recordNotice'=>DomainPage::READ_BLOCKS,'management'=>$editor?$management():[]]),'/tickets/create');
    same($editor?'/domains/1?edit=nameservers#edit-nameservers':DomainPage::READ_BLOCKS,$editor?$both['action']['url']:$both['text'],'An open nameserver correction comes before the read line');
}
// The last known nameservers keep their row while changes wait, but there is no editor to send the customer to.
$waiting=$management();$waiting['nameservers']['actions']=[];
$page=$read($domain(['dnsCorrection'=>true,'management'=>$waiting]));
same([true,null,['/tickets/create']],[isset($page['nameservers']),$page['nameservers']['opens'],$page['notice']['links']],'The correction leads to support while no nameserver change is open');
$nativeSuccessful=true;echo "Client domain page checked.\n";
