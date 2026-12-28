<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. The client Domains list: one list, four columns, a value we have not got with its State, cause and fix.
declare(strict_types=1);
require __DIR__.'/Support/owned.php';
require_once __DIR__.'/Support/reserved-fixtures.php';
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\{Crypt, DB};
use Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels;
use Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController;
use Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainListRow, DomainSummary, Plain, StaffTime, State};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\DomainSummaryStrings;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;

$op=$newTransfer(placeholderComFixtureName('domains-list-placeholder.com'),0,false,false); $d=$op->domain; storefrontViews();
DB::table('services')->where('id',$d->service_id)->update(['status'=>'active']); // A domain renews with an active service.
$controller=new OwnedDomainController($owners);
$request=Request::create('/domains');$request->setUserResolver(fn()=>$user);$request->setLaravelSession(app('request')->session());
$norm=static fn(?DOMNode $n)=>$n?preg_replace('/\s+/',' ',trim($n->textContent)):null;
$check=static function(DOMXPath $dom,DOMNode $row,string $case,string|State $expiry,Plain $renewal,bool $second,?State $invoice=null)use($norm):void{
    $end=$dom->query('td[@data-domains-key="expiry"]',$row)->item(0);
    $auto=$dom->query('td[@data-label="Auto-renew"]',$row)->item(0);
    $state=static fn($cell)=>$norm($dom->query('.//*[@data-domains-tone]',$cell)->item(0));
    $day=$dom->query('.//time/@datetime',$end)->item(0)?->value;
    same($expiry instanceof State?$expiry->label():$expiry,$day??$state($end)??$norm($end),'Expiry day or pending state: '.$case);
    $word=$norm($dom->query('*[@data-domains-kind="plain"]/*[1]',$auto)->item(0));
    // A missing invoice leads the cell in place of the setting.
    same([$invoice===State::NoRenewalInvoice?null:$renewal->label(),$second,$invoice?->label()],[$word,$norm($auto)!==($word??$state($auto)),$state($auto)],'Auto-renew, second line and invoice: '.$case);
    if ($expiry===State::CouldntRead || $invoice===State::NoRenewalInvoice) same(route('tickets.create'),$dom->query('.//a/@href',$invoice?$auto:$end)->item(0)?->value,'Support link: '.$case);
};
$day=static fn(int $days)=>$clock->now()->setTimezone(new DateTimeZone('UTC'))->modify("$days days")->format('Y-m-d');
$off=Crypt::encryptString(json_encode(['owner_auto_renew'=>false]));
// Redemption is read from the registrar and kept with the expiry it was read for.
$redemption=static fn(string $expiry)=>Crypt::encryptString(json_encode(['redemption'=>['identity'=>ObservationRecords::identity($d->fresh()),'expiry'=>$expiry]]));
// Domain and acquisition changes, expiry when undated, renewal state, second line.
$cases=[
    'transfer'=>[[],['state'=>'queued'],DomainListRow::AFTER['transfer'],Plain::On,true],
    'transfer-held'=>[[],['state'=>'held','safe_code'=>'transfer_setup_review_required'],DomainListRow::AFTER['transfer'],Plain::On,true],
    'register-pending'=>[['status'=>'registration_pending'],['action'=>'register','state'=>'queued'],DomainListRow::AFTER['registration'],Plain::On,true],
    'register-held'=>[['status'=>'registration_pending'],['action'=>'register','state'=>'held','safe_code'=>null],DomainListRow::AFTER['registration'],Plain::On,true],
    'active'=>[['status'=>'active','provider_expires_at'=>$day(200)],['state'=>'succeeded'],null,Plain::On,true],
    'expiring'=>[['status'=>'active','provider_expires_at'=>$day(10)],['state'=>'succeeded'],null,Plain::On,true],
    'renewal-off'=>[['status'=>'active','provider_expires_at'=>$day(200),'renewal_policy'=>$off],['state'=>'succeeded'],null,Plain::Off,true],
    'expired-off'=>[['status'=>'active','provider_expires_at'=>$day(-1),'renewal_policy'=>$off],['state'=>'succeeded'],null,Plain::Off,false],
    'redemption-off'=>[['status'=>'active','provider_expires_at'=>$day(-40),'observation'=>$redemption($day(-40)),'renewal_policy'=>$off],['state'=>'succeeded'],null,Plain::Off,false],
    'no-expiry'=>[['status'=>'active'],['state'=>'succeeded'],State::CouldntRead,Plain::On,true],
    // Past its date a row keeps Auto-renew On without the yearly price.
    'past-expiry'=>[['status'=>'active','provider_expires_at'=>$day(-1)],['state'=>'succeeded'],null,Plain::On,false],
    'adoption'=>[['status'=>'adoption_pending'],['state'=>'succeeded'],State::NotReadYet,Plain::On,false],
];
$base=['status'=>'transfer_pending','provider_expires_at'=>null,'renewal_policy'=>null,'observation'=>$d->getRawOriginal('observation')];
foreach ($cases as $case=>[$domain,$acquisition,$fallback,$renewal,$second]) {
    DB::table('domains_domains')->where('id',$d->id)->update([...$base,...$domain]);
    DB::table('domains_operations')->where('id',$op->id)->update(['action'=>'transfer','safe_code'=>null,...$acquisition]);
    $list=storefrontDom($controller->index($request)->render()); $row=$list->query('//tbody/tr')->item(0);
    $check($list,$row,$case,$domain['provider_expires_at']??$fallback,$renewal,$second,$case==='expiring'?State::NoRenewalInvoice:null);
    if ($case==='expiring') expect((bool)preg_match('/\b10\b/',$list->evaluate('string(td[@data-label="Expires"]//*[@data-piece="sub"])',$row)),'Ten days left');
    if ($case==='renewal-off') expect(str_contains($norm($list->query('td[@data-label="Auto-renew"]',$row)->item(0)),StaffTime::day($day(200))),'Auto-renew off names the day the domain ends');
    if ($case==='adoption') expect($list->query('td[@data-label="Expires"]//*[@data-piece="sub"]',$row)->length===1,'Import explains the unread expiry');
    $page=preg_replace('/\s+/',' ',implode(' ',array_map(fn($n)=>$n->textContent,iterator_to_array($list->query('//div[@class="domains"]//text()[not(ancestor::script)][not(ancestor::style)]')))));
    foreach (['Expiry unknown','See details','Pending verification','Planned due','Renewal off','Manage','Apply','in your account','Related to your hosting'] as $old) { expect(!str_contains($page,$old),'Old list copy removed: '.$old.' ('.$case.')'); }
    expect(!preg_match('/\b(enom|namesilo)\b/i',$page),'No registrar names in the list: '.$case);
}

// Demo and test-mode rows render from the same DTOs; the list never queries in Blade.
$dto=static fn(string $name,array $more)=>new DomainSummary($name,null,'managed','domain.registration.unknown',[],DomainSummaryStrings::all(),...[
    'expiry'=>null,'expiryPrecision'=>null,'expirySource'=>null,'renewalPrice'=>null,'urls'=>['detail'=>'/domains/'.$name,'support'=>route('tickets.create')],...$more]);
$rows=[
    [$dto('real.example',['expiry'=>'2027-03-01','daysLeft'=>129,'renewalPrice'=>'$14.99','statusState'=>'active']),null,null],
    [$dto('demo-held.example',['demo'=>true,'expiryWaits'=>'transfer','renewalPrice'=>'$15.99','statusState'=>'held','statusReason'=>'Transfer on hold']),null,'Demo'],
    [$dto('test-expiring.example',['testEnvironment'=>true,'expiry'=>'2026-11-02','daysLeft'=>1,'renewalInvoiceMissing'=>true,'statusState'=>'active']),State::NoRenewalInvoice,'Test'],
    [$dto('renewal-review.example',['expiry'=>'2029-11-05','daysLeft'=>1095,'renewalPrice'=>'$10.99','statusState'=>'active','renewalInvoiceReview'=>true]),State::UnderReview,null],
];
$page=new LengthAwarePaginator(array_column($rows,0),count($rows),25);
$html=view('domains::index',['domains'=>$page,'filterCounts'=>[''=>count($rows),'inactive'=>1]])->render(); $dom=storefrontDom($html);
same(0,$dom->query('//*[@data-piece="pager"]')->length,'One page needs no pagination');
$many=storefrontDom(view('domains::index',['domains'=>new LengthAwarePaginator(array_column($rows,0),29,25,2)])->render());
same(1,$many->query('//*[@data-piece="pager"]//select[@name="per_page"]')->length,'Keep the page size on a short final page');
same(1,$many->query('//*[@data-piece="pager"]//nav')->length,'A short final page still links back');
$all=storefrontDom(view('domains::index',['domains'=>new LengthAwarePaginator(array_column($rows,0),30,50),'perPage'=>50])->render());
same([1,0],[$all->query('//*[@data-piece="pager"]//select[@name="per_page"]')->length,$all->query('//*[@data-piece="pager"]//nav')->length],'30 domains at 50 a page keep the way back to 25, with no page links');
same(4,$dom->query('//thead/tr/th')->length,'Four columns, no Actions column');
same(0,$dom->query('//*[contains(@class,"domains-lede")]')->length,'No lede: the All tab shows the count');
same(0,$dom->query('//form[contains(@class,"domains-filter")]//button')->length,'No Apply button: search runs on Enter');
same(['none','none'],array_map(fn($th)=>$th->value,iterator_to_array($dom->query('//thead/tr/th/@aria-sort'))),'The default order is no one column, and no head claims it');
same(0,$dom->query('//section[contains(@class,"domains-related")]')->length,'No separate hosting section');
foreach ($rows as $i=>[$summary,$invoice,$tag]) {
    $name=$summary->name; $row=$dom->query('//tbody/tr')->item($i);
    same(['/domains/'.$name],array_map(fn($a)=>$a->value,iterator_to_array($dom->query('.//a[contains(@class,"domains-row-link")]/@href',$row))),'One row link to the domain: '.$name);
    expect(str_contains((string)$row->getAttribute('class'),'domains-linkrow'),'The whole row is the link: '.$name);
    same($name,$norm($dom->query('.//a[contains(@class,"domains-row-link")]',$row)->item(0)),'Row link text is the name: '.$name);
    same($tag===null?[]:[$tag],array_map(fn($n)=>trim($n->firstChild->textContent),iterator_to_array($dom->query('td[1]/span[contains(@class,"domains-demo-tag")]',$row))),'Demo or Test tag after the name: '.$name);
    $check($dom,$row,$name,$summary->expiry??DomainListRow::AFTER['transfer'],Plain::On,true,$invoice);
    if (!$invoice) expect(str_contains($norm($dom->query('td[@data-label="Auto-renew"]',$row)->item(0)),MoneyDisplay::perYear($summary->renewalPrice)),'Annual price: '.$name);
    if ($summary->daysLeft===1) expect((bool)preg_match('/\b1\b/',$dom->evaluate('string(td[@data-label="Expires"]//*[@data-piece="sub"])',$row)),'One day left');
}
same(['Transfer on hold'],array_map($norm,iterator_to_array($dom->query('//tbody//td[@data-label="Status"]//*[contains(@class,"domains-panel-sub")]'))),'list.rows: Reason lines sit under their states');
same(0,$dom->query('//tbody//*[contains(@class,"domains-badge") and contains(normalize-space(),"navailable")]')->length,'No unavailable pills');
expect(!str_contains($norm($dom->query('//div[@class="domains"]')->item(0)),"\u{2014}"),'No em dashes in the list');
expect(!str_contains($html,'Related services') && !str_contains($html,'View domain details'),'Old hosting card copy removed');

// Empty account: one line inside the list's surface whose next step is the search; no header buttons.
$search=route('domains.domains.search'); $transfer=route('domains.domains.transfer');
$empty=storefrontDom(view('domains::index',['domains'=>new LengthAwarePaginator([],0,25)])->render());
same([$search],array_map(fn($a)=>$a->value,iterator_to_array($empty->query('//*[@data-piece="list-empty"]//a/@href'))),'Empty list links to the search only when no transfer is offered');
same(0,$empty->query('//*[@data-piece="head"]//a')->length,'Empty list has no header buttons');
same(0,$empty->query('//thead')->length,'Empty list has no column headers');
$emptyTransfer=storefrontDom(view('domains::index',['domains'=>new LengthAwarePaginator([],0,25),'transfersOffered'=>true])->render());
same(0,$emptyTransfer->query('//*[@data-piece="head"]//a')->length,'Empty list with transfers has no header buttons');
same([$search,$transfer],array_map(fn($a)=>$a->value,iterator_to_array($emptyTransfer->query('//*[@data-piece="list-empty"]//a/@href'))),'Empty list names both paths when transfers are offered');
same(1,$dom->query('//*[@data-piece="head"]//a[@href="'.$search.'"]')->length,'A list with domains keeps the header button');
$filtered=view('domains::index',['domains'=>new LengthAwarePaginator([],0,25),'filterCounts'=>[''=>3],'search'=>'zz'])->render();
$filtered=storefrontDom($filtered);
same([4,1],[$filtered->query('//thead//th')->length,$filtered->query('//tbody//*[@data-piece="list-empty"]//a')->length],'A search without a match keeps the column heads over one line with one link');

// Configured names, application fallback and environment suffixes share one rule.
config(['settings.company_name'=>'Example Hosting','app.name'=>'Example App (testing)']);
same('Example Hosting',CompanyLabels::company(),'Configured company');
same('Example Hosting',CompanyLabels::company(' Example Hosting (local) '),'Environment suffix removed');
same('Example Technologies',CompanyLabels::company('Example Technologies (staging)'),'Staging suffix removed');
same('Example App',CompanyLabels::company('  '),'Empty company uses the trimmed app name');
// The owner searches the list; another customer neither lists nor opens this domain.
$as=static function(App\Models\User $who,array $query=[])use($request):Request{$r=$request->duplicate($query);$r->setUserResolver(fn()=>$who);return $r;};
same([1,0],[$controller->index($as($user,['q'=>$d->domain]))->getData()['domains']->total(),$controller->index($as($user,['q'=>'no-such-name']))->getData()['domains']->total()],'list.search: Search the domains in the account.');
$stranger=commerceUser();$opened=true;
try{$controller->show($as($stranger),$d->id);}catch(Symfony\Component\HttpKernel\Exception\HttpException|Illuminate\Database\Eloquent\ModelNotFoundException){$opened=false;}
same([true,0,false],[storefrontDom($controller->index($request)->render())->query('//tbody/tr')->length>0,storefrontDom($controller->index($as($stranger))->render())->query('//tbody/tr')->length,$opened],'list.private: Nobody sees a domain in another account.');
// Another customer's holding, service or order never enters the owner's populated list or its counts; a wholly owned copy does.
$listed=static function()use($controller,$as,$user):array{$data=$controller->index($as($user))->getData();return [$data['domains']->total(),$data['filterCounts']['']];};$before=$listed();
$copy=static function(string $table,int $id,array $changes):int{$row=(array)DB::table($table)->where('id',$id)->first();unset($row['id']);return (int)DB::table($table)->insertGetId([...$row,...$changes]);};
foreach(['owned','ledger','service','order'] as $boundary){
    $order=$copy('orders',(int)$d->service->order_id,['user_id'=>$boundary==='order'?$stranger->id:$user->id]);
    $service=$copy('services',(int)$d->service_id,['user_id'=>$boundary==='service'?$stranger->id:$user->id,'order_id'=>$order]);
    $copy('domains_domains',(int)$d->id,['user_id'=>$boundary==='ledger'?$stranger->id:$user->id,'service_id'=>$service,
        'domain'=>$boundary.'-copy.example.com','reservation_name'=>$boundary.'-copy.example.com','sld'=>$boundary.'-copy','tld'=>'example.com']);
}
same([$before[0]+1,$before[1]+1],$listed(),'The owner lists and counts only domains whose holding, service and order are theirs');
config(['settings.company_name'=>null]);
same('Example App',CompanyLabels::company(),'Unset company uses app name');
config(['app.name'=>' (testing) ']);
same('',CompanyLabels::company(),'Both names empty');
same('our nameservers',CompanyLabels::nameservers(),'Unnamed nameservers');
config(['settings.company_name'=>'Example Hosting']);
same('Example (Hosting)',CompanyLabels::company('Example (Hosting)'),'Other brackets are kept');
$nativeSuccessful=true;
