<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Every client page names a domain's state with the same status label.
declare(strict_types=1);
require_once __DIR__.'/Support/stored-waits.php';
require __DIR__.'/Support/owned.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\NativePresenter;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\OwnerSetup;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, RequestStatus};

$op=$newTransfer(placeholderComFixtureName('status-pages-placeholder.com'),0,false,false); $d=$op->domain; storefrontViews();

$controller=new OwnedDomainController($owners); $session=app('request')->session();
$request=static function(array $query=[])use($session,$user){$r=Request::create('/domains','GET',$query);$r->setUserResolver(fn()=>$user);$r->setLaravelSession($session);return $r;};
$text=static fn(DOMXPath $dom,string $class,$context=null)=>array_map(fn($n)=>trim($n->textContent),iterator_to_array($dom->query('.//*[contains(concat(" ",normalize-space(@class)," ")," '.$class.' ")]',$context??$dom->document->documentElement)));
$day=static fn(int $days)=>$clock->now()->setTimezone(new DateTimeZone('UTC'))->modify(($days<0?'':'+').$days.' days')->format('Y-m-d 00:00:00');
$off=Crypt::encryptString(json_encode(['owner_auto_renew'=>false]));
// case => [domain columns, acquisition columns, label, reason]
$cases=[
    'payment'=>[[],StoredWait::seed('payment'),'Unpaid',null],
    'code'=>[[],StoredWait::seed('code'),'Action required','Auth code needed'],
    'transfer'=>[[],['state'=>'queued'],'Pending transfer',null],
    'transfer-held'=>[[],['state'=>'held','safe_code'=>'transfer_setup_review_required'],'Under review','Transfer on hold'],
    'transfer-uncertain'=>[[],['state'=>'uncertain'],'Under review','Transfer not confirmed'],
    'register-held'=>[['status'=>'registration_pending'],['action'=>'register','state'=>'held','safe_code'=>null],'Under review',null],
    'register-uncertain'=>[['status'=>'registration_pending'],['action'=>'register','state'=>'uncertain'],'Pending registration',null],
    'setup'=>[['status'=>'registration_pending'],['action'=>'register','state'=>'held','safe_code'=>'contact_details_required'],'Action required','Finish setup'],
    'active'=>[['status'=>'active','provider_expires_at'=>$day(200)],['state'=>'succeeded'],'Active',null],
    'auto-renew-on-soon'=>[['status'=>'active','provider_expires_at'=>$day(10)],['state'=>'succeeded'],'Active',null],
    'renewal-off-later'=>[['status'=>'active','provider_expires_at'=>$day(200),'renewal_policy'=>$off],['state'=>'succeeded'],'Active',null],
    'renewal-off-soon'=>[['status'=>'active','provider_expires_at'=>$day(10),'renewal_policy'=>$off],['state'=>'succeeded'],'Active',null],
    'no-expiry'=>[['status'=>'active','provider_expires_at'=>null],['state'=>'succeeded'],'Under review','Expiry missing'],
    'past-expiry'=>[['status'=>'active','provider_expires_at'=>$day(-1)],['state'=>'succeeded'],'Expired',Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus::LATE],
    'expired'=>[['status'=>'expired','provider_expires_at'=>$day(-5)],['state'=>'succeeded'],'Expired',Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus::LATE],
    'grace'=>[['status'=>'grace','provider_expires_at'=>$day(-5)],['state'=>'succeeded'],'Expired',Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus::LATE],
    'redemption'=>[['status'=>'redemption','provider_expires_at'=>$day(-40)],['state'=>'succeeded'],'Redemption','Contact support to check whether the domain can be restored'],
    'review'=>[['status'=>'needs_review'],['state'=>'succeeded'],'Under review',null],
    'registration-rejected'=>[['status'=>'registration_rejected'],['action'=>'register','state'=>'rejected'],'Failed','Registration did not finish'],
    'transfer-rejected'=>[['status'=>'transfer_rejected'],['state'=>'rejected'],'Failed','Transfer did not finish'],
    'cancelled'=>[['status'=>'cancelled'],['state'=>'rejected','safe_code'=>'acquisition_cancelled_unpaid'],'Cancelled',null],
    'adoption'=>[['status'=>'adoption_pending'],['state'=>'succeeded'],'Under review','Import not confirmed'],
];
$base=['status'=>'transfer_pending','provider_expires_at'=>null,'renewal_policy'=>null];
$keys=[];$filtersRead=[];
foreach ($cases as $case=>[$domain,$acquisition,$label,$reason]) {
    DB::table('domains_domains')->where('id',$d->id)->update([...$base,...$domain]);
    DB::table('domains_operations')->where('id',$op->id)->update(['action'=>'transfer','safe_code'=>null,...$acquisition]);
    // All lists every domain that held a registration, ended ones included (mock 03: All 12 = Active 7, Under review 1, Inactive 4).
    $all=$controller->index($request());$data=$all->getData();
    same(1,$data['domains']->total(),'Default list: '.$case);
    $list=storefrontDom($all->render());
    if ($case==='cancelled') {
        // An older ?status=cancelled link opens the Inactive tab, which lists the row.
        $old=$controller->index($request(['status'=>'cancelled']));
        same(['inactive',1],[$old->getData()['filter'],$old->getData()['domains']->total()],'An old cancelled link selects the Inactive tab');
    }
    $row=$list->query('//tbody/tr')->item(0);
    $show=domainPage($controller->show($request(),$d->id)->render());
    $native=app()->make(NativePresenter::class,['owned'=>$owners])->service($user,(int)$d->service_id);
    $seen=['list'=>$text($list,'domains-panel-st',$list->query('td[@data-label="Status"]',$row)->item(0)),'detail'=>[$show['status']['value']],'services page'=>[$native?->status]];
    foreach ($seen as $page=>$labels) { same([$label],$labels,'One status label on the '.$page.': '.$case); }
    // The detail page says its reason in the notice instead, so only the list carries it under the state.
    $reasons=['list'=>array_map(fn($n)=>trim($n->textContent),iterator_to_array($list->query('td[@data-label="Status"]//*[contains(@class,"domains-panel-sub")]',$row)))];
    foreach ($reasons as $page=>$lines) { same($reason===null?[]:[$reason],$lines,'Same reason line on the '.$page.': '.$case); }
    // Status filters count and retain their members, including ended domains under inactive.
    same([1,1],array_values($data['filterCounts']),'Numeric tab counts match the rows: '.$case);
    parse_str((string)parse_url($list->query('//a[contains(@class,"domains-tab")]/@href')->item(0)?->value??'',PHP_URL_QUERY),$first);
    same('',(string)($first['status']??''),'The first tab is unfiltered: '.$case);
    parse_str((string)parse_url($list->query('//a[contains(@class,"domains-tab")]/@href')->item(1)?->value??'',PHP_URL_QUERY),$query);
    $key=(string)($query['status']??''); same($keys[$label]??$key,$key,'Every '.$label.' case opens the same tab: '.$case); $keys[$label]=$key;
    same(1,$data['filterCounts'][$key]??null,'The status link selects a counted filter: '.$case);
    if($case==='cancelled'){same('inactive',$key,'Ended domains use the inactive filter key');}
    // Cases that resolve to the same row state get the same filtered lists, so only the first one requests them.
    $state=$data['domains']->items()[0]->statusState;
    if(isset($filtersRead[$state])){same($filtersRead[$state],$key,'Same state, same tab: '.$case);continue;} $filtersRead[$state]=$key;
    $filtered=$controller->index($request(['status'=>$key]))->getData();
    same($key,$filtered['filter'],'The status link selects its filter: '.$case);
    same([$d->domain],array_map(static fn($row)=>$row->name,$filtered['domains']->items()),'Status filter keeps the domain: '.$case);
    same(0,$controller->index($request(['status'=>$label==='Active'?'expired':'active']))->getData()['domains']->total(),'Other tabs drop the row: '.$case);
}
same(count($keys),count(array_unique($keys)),'Each tab has its own filter key');
// One expiry-day rule for customers and staff: before the date Active, on it Expires today, after it Expired.
foreach ([1=>'active',0=>'expires_today',-1=>'expired'] as $offset=>$want) {
    DB::table('domains_domains')->where('id',$d->id)->update([...$base,'status'=>'active','provider_expires_at'=>$day($offset)]);
    DB::table('domains_operations')->where('id',$op->id)->update(['action'=>'transfer','safe_code'=>null,'state'=>'succeeded']);
    same(1,$controller->index($request(['status'=>$want]))->getData()['domains']->total(),'Customer list files the domain under '.$want.' at '.$offset.' days');
    same($want,Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions::status($d->fresh())['key'],'Staff read '.$want.' at '.$offset.' days');
}
// A real expired domain gets its next step, and never a link to the ticket page that answers 404 when tickets are off.
DB::table('domains_domains')->where('id',$d->id)->update([...$base,'status'=>'expired','provider_expires_at'=>$day(-5)]);
DB::table('domains_operations')->where('id',$op->id)->update(['action'=>'transfer','safe_code'=>null,'state'=>'succeeded']);
$expired=static function()use($controller,$request,$d){$html=$controller->show($request(),$d->id)->render();$page=domainPage($html);return [$page['status']['state'],($page['renewal_support']??$page['notice']??[])['links']??[],array_map(fn($a)=>$a->value,iterator_to_array(storefrontDom($html)->query('//div[@class="domains"]//a/@href[contains(.,"tickets")]')))];};
same(['expired',[route('tickets.create')],[route('tickets.create')]],$expired(),'Tickets on: the head button opens the ticket form');
config(['settings.tickets_disabled'=>true]);
same(['expired',[],[]],$expired(),'Tickets off: the same state, with no link to a 404');
config(['settings.tickets_disabled'=>false]);
// Redemption has no renewal route, so its next step is restoration through support, not a renewal check.
DB::table('domains_domains')->where('id',$d->id)->update([...$base,'status'=>'redemption','provider_expires_at'=>$day(-40)]);
same(['redemption',[route('tickets.create')],[route('tickets.create')]],$expired(),'Redemption is its own state and asks support for the restoration');
// Saving a paid transfer code updates every customer status before a worker picks up the request.
foreach ([0,1] as $registrar) {
    $saved=$newTransfer(placeholderComFixtureName('saved-status-'.$registrar.'-placeholder.com'),$registrar,true,false);
    if($registrar){
        $beforeSetup=$owners->present($saved->domain->fresh());$notice=DomainPage::notice($beforeSetup);
        same([RequestStatus::waitWord($saved->state,$saved->safe_code),true,true],[$beforeSetup->statusReasonKey,isset($beforeSetup->actions['setup']),DomainPage::statusReason($beforeSetup,$notice,DomainPage::sheet($beforeSetup))!==null],'A paid transfer still needs its code while nameserver setup is open');
    }
    // Complete setup so the missing code is the only remaining customer step.
    (new OwnerSetup($clock,$ports))->save($user,$saved->domain_id,['nameservers'=>$registrar?['ns1.provider.example','ns2.provider.example']:[],'privacy'=>false]);
    StoredWait::missingCode($saved)->check('Paid transfer starts waiting for the code');
    same('Auth code needed',$owners->present($saved->domain->fresh())->statusReason,'Missing code still asks for action');
    $post=Request::create('/domains/'.$saved->domain_id.'/code','POST',['transfer_code'=>'SyntheticSavedCode']);$post->setUserResolver(fn()=>$user);
    $inputs->submitCode($post,$saved->id);
    same(['queued',null],[$saved->fresh()->state,$saved->fresh()->safe_code],'Saving a paid code queues the request and clears its missing-code reason');
    $dto=$owners->present($saved->domain->fresh());
    same(['paid',null,true],[$dto->order['state'],$dto->order['next'],$dto->transfer['received']],'Saved code leaves no customer step');
    same(['Pending transfer',null],[$dto->status,$dto->statusReason],'Saved code immediately clears the stale code request');
    $detail=domainPage($controller->show($request(),$saved->domain_id)->render())['status'];
    same(['Pending transfer',true],[$detail['value'],str_ends_with($detail['text'],$detail['value'])],'The detail status agrees with the paid no-action notice and no longer asks for a saved code');
    $list=storefrontDom($controller->index($request())->render());
    $row=$list->query('//tbody/tr[.//a[@href="'.route('domains.domains.show',$saved->domain_id).'"]]')->item(0);
    expect($row!==null,'Saved transfer exists in the customer list');
    same(['Pending transfer'],$text($list,'domains-panel-st',$list->query('td[@data-label="Status"]',$row)->item(0)),'List immediately clears the code request');
    $native=app()->make(NativePresenter::class,['owned'=>$owners])->service($user,(int)$saved->service_id);
    same(['Pending transfer',null],[$native?->status,$native?->statusReason],'Native service uses the same saved-code status');
    // A real staff hold or uncertain send still has priority over the saved code.
    foreach (['held'=>'Transfer on hold','uncertain'=>'Transfer not confirmed'] as $state=>$reason) {
        DB::table('domains_operations')->where('id',$saved->id)->update(['state'=>$state,'safe_code'=>null]);
        $dto=$owners->present($saved->domain->fresh());
        same(['Under review',$reason],[$dto->status,$dto->statusReason],'Saved code preserves '.$state.' status');
    }
}
$nativeSuccessful=true;
