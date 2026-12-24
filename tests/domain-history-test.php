<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. One domain's history for both readers, from requests the real engine ran and rows as they are stored.
declare(strict_types=1);
require __DIR__.'/Support/nameserver-pages.php';
require_once __DIR__.'/Support/renewal-attempts.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
use Illuminate\Support\Facades\{Cache, DB};
use Paymenter\Extensions\Servers\Domains\Audit\Audit;
use Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainStateInputs;
use Paymenter\Extensions\Servers\Domains\Holding\History\{DomainHistory, HistoryWords};
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Models\{DnsTemplate, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\Reader;
[$d,$driver,$order]=$holding(placeholderComFixtureName('domain-history-placeholder.com'),NameserverEvidence::observed(['ns1.example.com','ns2.example.com'],'enom_getdns',$clock->now()));
app()->forgetInstance(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class);
$tick=static function()use($clock):void{Cache::flush();$clock->instant=$clock->now()->modify('+11 minutes');Carbon\Carbon::setTestNow($clock->now());Carbon\CarbonImmutable::setTestNow($clock->now());};
$entries=static fn(Reader $reader=Reader::Customer)=>DomainHistory::entries($at=$d->fresh(),DomainStateInputs::one($at),$reader);
// The newest entry: what it is about, how it ended, who asked and what it changed.
$newest=static fn(Reader $reader=Reader::Customer)=>[($e=$entries($reader)[0])['kind'],$e['outcome'],$e['who'],$e['facts']];
$change=static function(string $action,array $input,?App\Models\User $by=null)use($management,$driver,$d,$key,$user,$tick):Operation{$tick();return $management->run($management->request($by??$user,$d->id,$action,$input,$key(),$driver)->id,$driver);};
same([['register','done','You',['years'=>1,'free'=>false]],$order->invoice_id],[$newest(),$entries()[0]['invoice']?->id],'The registration, by the customer who ordered it, with its invoice');

// Each change to a setting is one entry with what it changed.
$state->privacy=$state->enabled=true;
$steps=[['lock',['locked'=>false],['on'=>false]],['nameservers',['nameservers'=>['ns7.example.net','ns8.example.net']],['from'=>['ns1.example.com','ns2.example.com'],'to'=>['ns7.example.net','ns8.example.net']]],
    ['privacy_disable',[],['on'=>false]],['contacts',['role'=>'all','contact'=>$renamed=['first_name'=>'Changed','email_address'=>'new@example.com']+$order->payload['contacts']['registrant']],['role'=>'all','fields'=>['first_name','email_address']]],
    ['contacts',['role'=>'tech','contact'=>['city'=>'Salem']+$renamed],['role'=>'tech','fields'=>['city']]],['glue_add',['host'=>'ns1.'.$d->domain,'ip'=>'8.8.8.8'],['change'=>'added','host'=>'ns1.'.$d->domain,'ip'=>'8.8.8.8']],['auth_code_email',[],[]]];
foreach($steps as [$action,$input,$facts]){
    $op=$change($action,$input);same('succeeded',$op->state,'The change completes: '.$action.' '.$op->safe_code);
    same([\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::setting($action),'done','You',$facts],$newest(),'One finished change: '.$action);
}
// Staff asked: the customer reads who in one word, staff read the name.
$staff=staffUser(['*']);$staff->update(['first_name'=>'Alex','last_name'=>'Admin']);
$change('lock',['locked'=>true],$staff);
same([['lock','done','Support',['on'=>true]],'Alex Admin'],[$newest(),$newest(Reader::Staff)[2]],'A change by staff');
expect(!str_contains(json_encode($entries(),JSON_THROW_ON_ERROR),'Alex')&&array_filter(array_column($entries(),'request'))===[],'The customer never gets a staff name or a request number');
// What a row never stored has no words. The registrar's own nameservers go by its name.
$ns=$d->operations()->where('action','nameservers')->sole();$policy=$ns->policy;unset($policy['management']['from']);$policy['management']['input']=['nameservers'=>[],'use_default'=>true];
DB::table('domains_operations')->where('id',$ns->id)->update(['policy'=>Illuminate\Support\Facades\Crypt::encryptString(json_encode($policy))]);
same(['from'=>null,'to'=>[]],collect($entries())->firstWhere('kind','nameservers')['facts'],'An old change has only what it set');
// A refusal says what to do only while it is the last word on that setting.
$state->fault='refused';$refused=$change('nameservers',['nameservers'=>['ns3.example.net','ns4.example.net']]);$state->fault='';
$lines=static fn()=>count(collect($entries())->where('outcome','refused')->firstWhere('kind','nameservers')['lines']);$last=$lines();
same(['rejected','refused','err'],[$refused->state,$newest()[1],$entries()[0]['tone']],'A refused change failed');$change('nameservers',['nameservers'=>['ns5.example.net','ns6.example.net']]);
same([2,1],[$last,$lines()],'A later change that worked takes the advice away');

// Two complete reads of this holding differ: one entry, once, with nobody's name.
$change('lock',['locked'=>false]);
$found=static fn()=>array_map(static fn($e)=>[$e['kind'],$e['who'],$e['facts']],array_values(array_filter($entries(),static fn($e)=>$e['outcome']==='found')));
$read=static function(int $years,string $fault='')use($observation,$observer,$tick,$d):void{$tick();$observation->expiryYears=$years;$observation->fault=$fault;$observer->run($d->id);$observation->fault='';};
$expiry=['expiry',null,['from'=>'2028-10-18','to'=>'2029-10-18']];$ours=['ns5.example.net','ns6.example.net'];$theirs=['ns8.example.org','ns9.example.org'];$observation->nameservers=$ours;
$read(2);same([],$found(),'The first complete read has nothing to differ from, whatever we hold');
foreach(['unknown_lock','no_expiry'] as $partial){$read(3,$partial);same([],$found(),'A partial read finds nothing: '.$partial);}
$read(3);same([$expiry],$found(),'The next complete read differs from the last complete one');
$read(3);same([$expiry],$found(),'The same answer again is not news');
$observation->domainId='999';$read(4);unset($observation->domainId);same([$expiry],$found(),'Another registration of the name is not this holding');
$read(3,'owner');$read(4);same([$expiry],$found(),'Once the domain is not there, the next complete read starts again');
$observation->nameservers=[];$read(5);same([$expiry],$found(),'A read without a nameserver list finds nothing and keeps the last complete one');
$observation->nameservers=$theirs;$read(3);$moved=['nameservers',null,['from'=>$ours,'to'=>$theirs]];$back=['expiry',null,['from'=>'2030-10-18','to'=>'2029-10-18']];
same([$back,$moved,$expiry],$found(),'The reads after that are compared');
$change('nameservers',['nameservers'=>$ours]);$observation->nameservers=$ours;$read(3);same(3,count($found()),'Our own change since the last complete read is no news');
// Our own request may have made the change, so a read beside it is no news.
$state->apply=false;$state->locked=true;$open=$change('lock',['locked'=>false]);same(['uncertain','review'],[$open->state,$newest()[1]],'The registrar has not confirmed our change');
DB::table('domains_domains')->where('id',$d->id)->update(['observation'=>Illuminate\Support\Facades\Crypt::encryptString(json_encode([...$d->fresh()->observation,'facts'=>[...$d->fresh()->observation['facts'],'locked'=>false]]))]);
$tick();$observer->run($d->id);same(3,count($found()),'A change our open request explains is not found at the registrar');

// Renewals as they are stored. Paid and still being checked never reads as failed.
$renew=static function(array $row=[],array $policy=[],bool $sent=true)use($d,$order,$clock,$tick):Operation{
    static $n=0;$tick();$from=(array)DB::table('domains_operations')->where('id',$order->id)->first();unset($from['id']);$key='renew:history:'.(++$n);
    $id=(int)DB::table('domains_operations')->insertGetId([...$from,'action'=>'renew','state'=>'succeeded','operation_key'=>$key,'invoice_item_id'=>null,'created_at'=>$clock->now(),'updated_at'=>$clock->now(),'completed_at'=>$clock->now(),
        'policy'=>Illuminate\Support\Facades\Crypt::encryptString(json_encode($policy)),...$row]);
    if($sent){sealRenewal((new Operation)->newFromBuilder(['id'=>$id,'action'=>'renew','operation_key'=>$key]),at:$clock->now());}return Operation::find($id);
};
foreach([['succeeded',null,'done','ok'],['pending',null,'sent','prog'],['uncertain',null,'review','prog'],['held',null,'review','prog'],['rejected','registrar_refused_funds','refused','err'],['rejected','renewal_unconfirmed','unconfirmed','off']] as [$stored,$code,$outcome,$tone]){
    $renew(['state'=>$stored,'safe_code'=>$code]);same(['renew',$outcome,'You',$tone],[...array_slice($newest(),0,3),$entries()[0]['tone']],'A '.$stored.' renewal');}
// Nothing was sent, so nobody waits for the registrar. Staff read what holds it.
foreach([['queued','queued'],['held','held'],['rejected','unsent']] as [$stored,$outcome]){$renew(['state'=>$stored,'safe_code'=>$stored==='held'?'staff_review_required':null],sent:false);same([$outcome,$outcome],[$newest()[1],$newest(Reader::Staff)[1]],'An unsent renewal: '.$stored);}
$held=collect($entries(Reader::Staff))->firstWhere('outcome','held');same([\Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffDomainStatus::sentence(\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::reason(Operation::find($held['request']))),false],
    [$held['facts']['reason'],isset(collect($entries())->firstWhere('outcome','held')['facts']['reason'])],'Only staff read why');
// A request still in the queue may explain what the read found.
$renew(['state'=>'queued','completed_at'=>null],sent:false);$read(4);same(3,count($found()),'Our queued renewal holds the event back');

$before=count($entries());$renew(['state'=>'rejected','safe_code'=>'renewal_cancelled_unpaid']);same($before,count($entries()),'A renewal closed unpaid did nothing to the domain');
$renew([],['renewal_auto_pay'=>['paid'=>true]]);same([$newest()[2],$newest(Reader::Staff)[2]],['Auto-renew','Auto-renew'],'An automatic renewal');
DB::table('domains_operations')->where('operation_key','like','renew:history:%')->update(['state'=>'succeeded','safe_code'=>null]);

// Staff open every request of this holding from the heading: not another name's, nor an earlier holding's of this name. A plan's steps are not entries, and only staff have them there.
$ours=DB::transaction(static fn()=>DnsTemplate::create(['name'=>'History','enabled'=>true,'nameservers'=>['ns5.example.net','ns6.example.net'],'edited_by'=>$staff->id,'reason'=>'Synthetic history']));SiteDnsDefault::save($staff,$ours->id);
$list=\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::requestsUrl((int)$d->id);parse_str((string)parse_url($list,PHP_URL_QUERY),$query);
$elsewhere=$new(placeholderComFixtureName('other-domain-history-placeholder.com'));DB::table('domains_domains')->where('id',$elsewhere->domain_id)->update(['domain'=>$d->domain,'reservation_name'=>null]);
Livewire\Livewire::actingAs($viewer)->withQueryParams($query)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ListOperations::class)->assertCanSeeTableRecords([$order])->assertCanNotSeeTableRecords([$elsewhere]);

// Each page reads a fixed number of queries however many entries it has. "edits": staff who may do everything.
$as=static fn(App\Models\User $reader)=>static fn(Domain $d)=>Livewire\Livewire::actingAs($reader->fresh())->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$d->id])->html();
$polls=static fn(App\Models\User $reader)=>static function(Domain $d)use($reader):string{
    $page=Livewire\Livewire::actingAs($reader->fresh())->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$d->id]);DB::flushQueryLog();return $page->call('pollManagement')->html();};
$pages=['staff'=>$as($viewer),'edits'=>$as($staff),'staff poll'=>$polls($viewer),'edits poll'=>$polls($staff),
    'history'=>static fn(Domain $d)=>[DomainHistory::entries($d,$in=DomainStateInputs::one($d),Reader::Staff),DomainHistory::entries($d,$in,Reader::Customer)],
    'customer'=>static function(Domain $d)use($user):string{
        app()->instance('request',$r=Illuminate\Http\Request::create(url('/domains/'.$d->id)));app()->forgetScopedInstances();Illuminate\Support\Facades\Auth::login($u=$user->fresh());$r->setUserResolver(static fn()=>$u);$r->setLaravelSession(app('session')->driver('array'));app('view')->share('errors',new Illuminate\Support\ViewErrorBag);
        $finder=app('view')->getFinder();$finder->flush();$finder->setPaths([$harness=getenv('PAYMENTER_TEST_FIXTURE').'/resources/views/domains-harness',...array_diff($finder->getPaths(),[$harness])]);
        return app(\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController::class)->show($r,(int)$d->id)->render();}];
$log=[];$count=static function(Closure $page,?Domain $of=null)use($d,&$log):int{$fresh=($of??$d)->fresh();DB::flushQueryLog();DB::enableQueryLog();try{$page($fresh);return count($log=DB::getQueryLog());}finally{DB::disableQueryLog();}};
$plan=static function()use($renew):void{
    static $n=0;$key='plan:'.(++$n);$steps=['sequence'=>['steps'=>[['key'=>$key.':step:0'],['key'=>$key]]],'sequence_index'=>1,'input'=>[]];
    $renew(['action'=>'dns','state'=>'rejected','safe_code'=>'management_provider_refused','operation_key'=>$key.':step:0'],['management'=>['sequence_index'=>0,'sequence_parent'=>$key,'input'=>[]]],false);
    $renew(['action'=>'dns','state'=>'rejected','safe_code'=>'management_definitely_unsent','operation_key'=>$key],['management'=>$steps],false);
};
$transfer=static function()use($renew,$clock):void{
    $op=$renew(['action'=>'transfer','state'=>'uncertain','operation_key'=>'transfer:'.$clock->now()->getTimestamp()],[],false);DB::transaction(static fn()=>fixturePurchaseAttempt($op,$clock->now()));DB::table('domains_operations')->where('id',$op->id)->update(['state'=>'succeeded']);
};
$scheduled=static fn()=>$renew(['state'=>'uncertain'],['status_check'=>['outcome'=>'scheduled','next_at'=>$clock->now()->getTimestamp()+86400*30]]);
$plan();$transfer();$scheduled();$renew(['state'=>'queued','completed_at'=>null],sent:false);
same([['renew','queued'],['renew','sent'],['transfer','done'],['dns','refused']],array_map(static fn($e)=>[$e['kind'],$e['outcome']],array_slice($entries(),0,4)),'Each request as its own evidence tells it, and a plan by the step that decides it');
foreach($pages as $page){$count($page);}$short=count($entries());$few=array_map($count,$pages);
// The same domain with every kind of request made twice more.
foreach([1,2] as $copy){
    $plan();$transfer();$scheduled();$renew(['state'=>'queued','completed_at'=>null],sent:false);
    foreach(DB::table('domains_operations')->where('domain_id',$d->id)->whereIn('action',['nameservers','lock','privacy_disable','contacts','glue_add','auth_code_email'])->where('state','succeeded')->where('operation_key','not like','copy:%')->get() as $row){
        DB::table('domains_operations')->insert([...array_diff_key((array)$row,['id'=>1]),'operation_key'=>'copy:'.$copy.':'.$row->id]);}
    foreach(DB::table('domains_events')->where('subject_type','domain')->where('subject_id',$d->id)->where('kind',\Paymenter\Extensions\Servers\Domains\Holding\History\RegistrarChanges::KIND)->limit(2)->get() as $row){DB::table('domains_events')->insert(array_diff_key((array)$row,['id'=>1]));}
}
// A page over its limit names the reads it repeats. A poll also builds the header's actions, which Filament needs before it knows what was asked.
$repeats=static function(string $page,Domain $of)use($pages,$count,&$log):string{
    $count($pages[$page],$of);$shapes=array_count_values(preg_replace('/\((\?(, )?)+\)/','(?)',array_column($log,'query')));arsort($shapes);
    return implode("\n",array_map(static fn($n,$query)=>$n.' x '.$query,$shapes=array_filter($shapes,static fn($n)=>$n>1),array_keys($shapes)));};
$total=count($entries());$many=array_map($count,$pages);
echo 'Entries '.$short.' and '.$total.', queries '.json_encode([$few,$many])."\n";expect($total>=$short+16,'Many more entries');
foreach($many as $page=>$queries){if($queries>$few[$page]){throw new RuntimeException('More entries cost more queries: '.$page.". It repeats:\n".$repeats($page,$d));}}
// What a whole page may read, on a domain with every kind of request and on one with only its registration.
[$plain]=$holding(placeholderComFixtureName('plain-history-placeholder.com'),NameserverEvidence::observed(['ns1.example.com','ns2.example.com'],'enom_getdns',$clock->now()));$observation->name=$plain->domain;$observation->fault='';$tick();$observer->run($plain->id);
$whole=array_diff_key($pages,['history'=>1]);foreach($whole as $page){$count($page,$plain);}$least=array_map(static fn($page)=>$count($page,$plain),$whole);echo 'Plain '.json_encode($least)."\n";
foreach(['staff'=>[90,155],'edits'=>[145,180],'staff poll'=>[100,165],'edits poll'=>[195,235],'customer'=>[100,125]] as $page=>$limits){
    foreach([[$plain,$least[$page]],[$d,$many[$page]]] as $i=>[$of,$queries]){if($queries>$limits[$i]){throw new RuntimeException('The '.$page.' page made '.$queries.' queries, over its '.$limits[$i].". It repeats:\n".$repeats($page,$of));}}}
$html=$pages['customer']($d->fresh());same([5,$total],[storefrontDom($html)->query('//section[@id="history"]//li[not(ancestor::details)]')->length,storefrontDom($html)->query('//section[@id="history"]//li')->length],'The customer sees the newest 5 and can open the rest');
$html=$pages['staff']($d->fresh());same([$list],array_values(array_unique(array_filter(array_map(static fn($a)=>$a->getAttribute('href'),iterator_to_array(storefrontDom($html)->query('//*[@data-piece="section"][.//li[@data-domains-tone]]//a'))),static fn($href)=>$href===$list))),'The heading opens the list of its requests');
same([8,$total],[storefrontDom($html)->query('//li[@data-domains-tone][not(ancestor::details)]')->length,storefrontDom($html)->query('//li[@data-domains-tone]')->length],'Staff see the newest 8 and can open the rest');
$clock->instant=$d->fresh()->provider_expires_at->toDateTimeImmutable()->modify('+1 day');same(['expired','done',null,[]],$newest(),'The day it expired');
// The word sheet: a title for each way a request can stand, and no line that repeats it.
$words=new HistoryWords('enom','Enom');
foreach([['nameservers','refused','Nameservers rejected by Enom'],['renew','refused','Renewal rejected by Enom'],['transfer','refused','Transfer failed'],['nameservers','unconfirmed','Nameserver change not confirmed'],['register','unconfirmed','Registration not confirmed'],
    ['nameservers','unsent','Nameservers not changed'],['transfer','queued','Transferring domain'],['transfer','held','Transfer under review'],['renew','cancelled','Renewal cancelled']] as [$kind,$outcome,$title]){same($title,$words->title($kind,$outcome,[]),'Title: '.$kind.' '.$outcome);}
$pair=['from'=>['ns1.example.com'],'to'=>['ns7.example.net']];$text=static fn($lines)=>array_map(static fn($line)=>strip_tags((string)$line),$lines);
same([['ns7.example.net'],['1 year'],[],['Not sent yet.']],[$text($words->lines('nameservers','refused',$pair,false)),$text($words->lines('renew','done',['years'=>1,'free'=>false],true)),$words->lines('renew','cancelled',[],true),$words->lines('transfer','queued',[],true)],'Lines');
$nativeSuccessful=true;echo "Domain history passed.\n";
