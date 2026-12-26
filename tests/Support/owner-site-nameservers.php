<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native form, confirmation and synthetic registrar transport.
declare(strict_types=1);
use App\Models\Setting;
use Illuminate\Support\Facades\{Cache,DB};
use Paymenter\Extensions\Servers\Domains\Models\DnsTemplate;
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
$siteServers=['ns1.site.example.org','ns2.site.example.org'];
config(['domains.site_dns_default.nameservers'=>['ns1.deploy.example.net','ns2.deploy.example.net']]);
$siteProfile=DB::transaction(fn()=>DnsTemplate::create(['name'=>'Saved site DNS','nameservers'=>$siteServers,'enabled'=>true,'edited_by'=>$user->id,'reason'=>'Synthetic saved site default']));
fixtureBusinessChoice(SiteDnsDefault::KEY,(string)$siteProfile->id);
$nsSection=$owners->present($d->fresh())->management['nameservers'];
same($siteServers,$nsSection['defaultServers'],'Existing-domain management uses the saved site default for either registrar');
same(true,$nsSection['defaults'],'Either registrar offers a usable site default');
$registrar=$free?'NameSilo':'Enom';
// An existing domain whose first registrar read finished: its rows are not Checking, so the editor opens.
$readAt=$clock->now()->format(DATE_ATOM);
\Paymenter\Extensions\Servers\Domains\Models\Domain::withoutEvents(static fn()=>$d->fresh()->update(['observation'=>[...($d->fresh()->observation??[]),'records'=>['identity'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::identity($d->fresh()),'at'=>$readAt,'last_complete_at'=>$readAt,'sequence'=>0,'families'=>[]]]]));
$editor=storefrontDom((new \Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->show($r,$d->id)->render());
// The editor offers the site's set, this domain's own registrar and Custom. The other registrar is no choice, and none of its hosts is in the form.
$profile=\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles::of($d->registrar_key);$form=$editor->query('//dialog[@id="edit-nameservers"]//form')->item(0);
same([['site','registrar','custom'],['site'=>$siteServers,'registrar'=>$profile->nameservers],[]],[array_map(static fn($set)=>$set->value,iterator_to_array($editor->query('.//input[@name="set"]/@value',$form))),$sets=json_decode($form->getAttribute('data-sets'),true),
    array_values(array_intersect(\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles::of($free?'enom':'namesilo')->nameservers,array_merge(...array_values($sets))))],'Only the site and this registrar are ready sets');
same(0,$editor->query('//input[@name="use_default"]|//button[@name="use_default"]')->length,'Customer UI has no registrar-reset field');
$before=$d->operations()->count();
$filled=$controller->manage($post('nameservers',['set'=>'site','confirmed'=>'0']),$d->id,'nameservers');
same(422,$filled->getStatusCode(),'No-script fill retains the existing confirmation');
same($before,$d->operations()->count(),'Fill alone queues no change');
$confirm=storefrontDom($filled->getContent());
$shown=$confirm->query('//textarea[@name="nameservers"]')->item(0)->textContent;
same(implode("\n",$siteServers),$shown,'Confirmation retains the explicit nameservers filled without script');
same($siteServers,array_map(fn($n)=>$n->textContent,iterator_to_array($confirm->query('//dialog[@id="confirm-nameservers"]//div[dt="New"]//span'))),'Confirmation names the exact replacement hosts');
$now=array_map(fn($n)=>$n->textContent,iterator_to_array($confirm->query('//dialog[@id="confirm-nameservers"]//div[dt="Current"]//span')));
expect($now!==[]&&$now!==$siteServers,'dns.nameservers-compare: Compare the old and the new nameservers before the change is sent.');
expect(!str_contains($confirm->query('//dialog[@id="confirm-nameservers"]')->item(0)->textContent,$registrar),'Confirmation names no registrar');
$wireState=$free?$ms:$state;
$nsSave=static function(array $hosts,array $extra=[])use($post,$controller,$d,$management,$driver,$free,$wireState):void {
    $controller->manage($post('nameservers',['nameservers'=>implode("\n",$hosts),...$extra]),$d->id,'nameservers');
    $saved=$d->operations()->where('action','nameservers')->latest('id')->firstOrFail();
    same(['nameservers'=>$hosts],$saved->payload,'The UI freezes ordinary explicit nameservers, never a registrar reset');
    Cache::forget('domains-write-slot:'.$d->account_fingerprint);
    same('succeeded',$management->run($saved->id,$driver)->state,'Explicit nameservers pass the native engine and synthetic readback');
    $calls=$wireState->calls;$command=$free?'changeNameServers':'ModifyNS';
    $writes=array_values(array_filter($calls,fn($call)=>$call[0]===$command));$args=end($writes)[1];
    same($hosts,array_values(array_filter($args,fn($key)=>preg_match($free?'/^ns[0-9]+$/D':'/^NS[0-9]+$/D',$key),ARRAY_FILTER_USE_KEY)),'Registrar receives exactly the confirmed nameservers');
    expect(!isset($args['UseDNS']),'The UI never sends UseDNS=default');
};
// Each choice sends its own set (the registrar's own: owner-record-confirmation-test.php, namesilo-dns-editor-test.php). The site's goes out as the ordinary nameservers the confirmation showed.
$nsSave(explode("\n",$shown),['set'=>'site']);
// The set in use again sends nothing.
$count=$d->operations()->count();$controller->manage($post('nameservers',['set'=>'site','nameservers'=>$shown]),$d->id,'nameservers');same($count,$d->operations()->count(),'An unchanged choice queues no change');
$manualServers=['ns1.custom.example.net','ns2.custom.example.net'];$nsSave($manualServers,['use_default'=>'1']);
// A refused list was never saved, so the form that shows it names no set in use, which would keep its Save off.
$named=static fn()=>storefrontDom((new \Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->show($r,$d->id)->render())->query('//dialog[@id="edit-nameservers"]//form')->item(0)->getAttribute('data-in-use');
$controller->manage($r=$post('nameservers',['set'=>'custom','nameservers'=>"ns1.custom.example.net\ninvalid"]),$d->id,'nameservers');$refusedSet=$named();
$session->forget(['errors','_old_input','domains_failed_form']);same(['','custom'],[$refusedSet,$named()],'A refused list can be sent again');
// Missing or disabled saved defaults cannot fall back to deployment or registrar DNS.
foreach(['missing','disabled','invalid'] as $unavailable){
    if($unavailable==='missing'){fixtureClearBusinessChoice(SiteDnsDefault::KEY);}
    else{fixtureBusinessChoice(SiteDnsDefault::KEY,(string)$siteProfile->id);
        $siteProfile->enabled=$unavailable!=='disabled';$siteProfile->nameservers=$unavailable==='invalid'?['only.example.org']:$siteServers;$siteProfile->saveQuietly();}
    $section=$owners->present($d->fresh())->management['nameservers'];same([],$section['defaultServers'],'Unusable default exposes no substitute: '.$unavailable);
    same(false,$section['defaults'],'Unusable default offers no fill action: '.$unavailable);
    $page=(new \Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController($owners))->show($r,$d->id)->render();
    // A saved set the registrar refuses has its own recovery; retrying cannot fix it.
    $hint=$unavailable==='invalid'?'The site default nameservers can’t be used with '.$registrar.'. Enter your own nameservers, or contact support.':'Site default nameservers are not available. Enter your own nameservers.';
    same(1,substr_count(html_entity_decode($page,ENT_QUOTES),$hint),'Unusable default explains custom editing once: '.$unavailable);
    expect(!str_contains($page,'try again later'),'Unusable default is not called a lookup failure: '.$unavailable);
    $count=$d->operations()->count();$controller->manage($post('nameservers',['set'=>'site']),$d->id,'nameservers');same($count,$d->operations()->count(),'Missing default queues no reset');
    $nsSave(['ns1.'.$unavailable.'.example.net','ns2.'.$unavailable.'.example.net']);
}
// Thirteen hosts suit NameSilo; Enom takes at most twelve, so the same saved set has the invalid-default recovery there.
$thirteen=array_map(fn($n)=>'ns'.$n.'.site.example.org',range(1,13));
$siteProfile->enabled=true;$siteProfile->nameservers=$thirteen;$siteProfile->saveQuietly();
$section=$owners->present($d->fresh())->management['nameservers'];
same($free?$thirteen:[],$section['defaultServers'],'A 13-host saved default follows the registrar limit');
same($free?null:'The site default nameservers can’t be used with Enom. Enter your own nameservers, or contact support.',$section['defaultError'],'Only Enom refuses the 13-host saved default');
expect(isset($section['actions']['nameservers']),'Custom nameserver editing stays available with a 13-host saved default');
$siteProfile->enabled=true;$siteProfile->nameservers=$siteServers;$siteProfile->saveQuietly();
fixtureBusinessChoice(SiteDnsDefault::KEY,(string)$siteProfile->id);
$session->forget(['errors','_old_input','domains_failed_form']);
