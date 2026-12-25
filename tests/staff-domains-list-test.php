<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Staff Domains list: Auto-renew on every state, demo sync paused, fixed queries per page.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/accounts.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
staffPanel();[$held,$active,$longHeld]=staffData();Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
$viewer=staffUser([Staff::VIEW]);Auth::setUser($viewer);
$list=function(?callable $queries=null)use($viewer){
    DB::flushQueryLog();DB::enableQueryLog();$page=Livewire::actingAs($viewer)->test(ListDomains::class)->assertSuccessful();
    $log=DB::getQueryLog();DB::disableQueryLog();DB::flushQueryLog();
    $instance=$page->instance();return [$instance->getTable()->getColumns(),$instance->getTableRecords()->keyBy('id'),count($log),$log,$instance];
};

// Customer has its own column, and search finds a full name.
$owner=App\Models\User::create(['first_name'=>'Ada','last_name'=>'Lovelace','email'=>'ada@example.test','password'=>'synthetic-password']);DB::table('domains_domains')->where('id',$active->id)->update(['user_id'=>$owner->id]);same(true,isset($list()[0]['customer']),'Customer column');
Livewire::actingAs($viewer)->test(ListDomains::class)->assertSee('Search domain or customer')->searchTable($owner->first_name.' '.$owner->last_name)->assertCanSeeTableRecords([$active]);
Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable('nobody-by-this-name')->assertCountTableRecords(0);
// Each row's Status word is its record page's head word (P-STA-11).
staffWordsAgree($viewer,$held,$active,$longHeld);
// Needs attention lists a stopped sync that needs staff, never one that reads again daily by itself.
$processing=Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$active->server_id)->toBase()->value('processing_enabled');
Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$active->server_id)->update(['processing_enabled'=>true]);
$work=DB::table('domains_observation_work')->insertGetId(['server_id'=>$active->server_id,'account_fingerprint'=>$active->account_fingerprint,'domain_id'=>$active->id,
    'generation'=>$active->authority_generation,'due_at'=>Carbon\CarbonImmutable::now()->getTimestamp()+86400,'safe_code'=>'read_failed','tries'=>Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::LIMIT]);
$attention=static function()use($viewer):Illuminate\Support\Collection{$page=Livewire::actingAs($viewer)->test(ListDomains::class)->filterTable('alerts',true);
    return $page->set('tableDeferredFilters',$page->get('tableFilters'))->call('applyTableFilters')->instance()->getTableRecords()->pluck('id');};
expect(Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::status($active->fresh())['read_retry_at']!==null,'The exhausted read retries daily');
expect(!$attention()->contains($active->id),'A daily retry is not in Needs attention');
DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>'read_unavailable']);
expect($attention()->contains($active->id),'A stop that needs staff is in Needs attention');
DB::table('domains_observation_work')->where('id',$work)->delete();Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$active->server_id)->update(['processing_enabled'=>$processing]);
// A long customer name can't widen the table: one line, cut at the end past about 24 characters, with the full name kept
// in the cell's text (screen readers, copy, search) and in its title (hover).
$long=str_repeat('Longname ',5).'Owner';DB::table('users')->where('id',$owner->id)->update(['first_name'=>$long,'last_name'=>'']);
$dom=Dom\HTMLDocument::createFromString('<!doctype html><meta charset="utf-8">'.Livewire::actingAs($viewer)->test(ListDomains::class)->html(),LIBXML_NOERROR);
$cell=$dom->querySelector('table tbody [title="'.$long.'"]');
expect($cell!==null&&trim($cell->textContent)===$long,'A long customer name keeps its full text (screen readers, copy) and its title (hover)');
// The long held transfer's row keeps its full domain name for hover and screen readers.
$name=$dom->querySelector('table tbody [title="'.$longHeld->domain.'"]');
expect($name!==null&&$name->querySelector('span:not([aria-hidden])')?->textContent===$longHeld->domain,'The table keeps a long held domain name in full');
// Each row opens its own record through links that keep a destination, a readable name and their tab stop.
$links=iterator_to_array($dom->querySelectorAll('table tbody a[href]'));$hrefs=array_map(fn($a)=>$a->getAttribute('href'),$links);
foreach([$active,$longHeld] as $domain){expect(in_array(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource::getUrl('view',['record'=>$domain]),$hrefs,true),'The row links to its domain record: '.$domain->domain);}
expect(array_all($links,fn($a)=>!in_array(trim($a->getAttribute('href')),['','#'],true)&&trim($a->textContent)!==''&&$a->getAttribute('tabindex')!=='-1'),'Record links keep their destination, accessible name and tab stop');
// Duplicate staff account names remain distinguishable in filters and rows.
App\Models\Server::whereIn('id',[$held->server_id,$active->server_id])->update(['name'=>'Shared account']);
$accountsPage=Livewire::actingAs($viewer)->test(ListDomains::class);
$options=$accountsPage->instance()->getTable()->getFilter('server_id')->getOptions();
foreach([$held,$active] as $domain){
    same('Shared account #'.$domain->server_id,$options[$domain->server_id],'Filter keeps account ID');
    $accountsPage->filterTable('server_id',$domain->server_id)->assertCanSeeTableRecords([$domain]);
    $other=$domain->id===$held->id?$active:$held;$accountsPage->assertCanNotSeeTableRecords([$other]);
    $record=$accountsPage->instance()->getTableRecords()->firstWhere('id',$domain->id);
    same('Shared account #'.$domain->server_id,$accountsPage->instance()->getTable()->getColumn('server_id')->record($record)->getState(),'Registrar row keeps account ID');
}
unset($accountsPage);

// The staff expiry filter includes today and the upper date, excluding yesterday and day 31.
$expiry=$active->getRawOriginal('provider_expires_at');
$expiryPage=Livewire::actingAs($viewer)->test(ListDomains::class);
foreach ([-1=>false,0=>true,30=>true,31=>false] as $day=>$included) {
    DB::table('domains_domains')->where('id',$active->id)->update(['provider_expires_at'=>today()->addDays($day)->format('Y-m-d')]);
    $expiryPage->filterTable('expiring','30');
    same($included,$expiryPage->instance()->getTableRecords()->contains('id',$active->id),'Thirty-day staff filter at day '.$day);
}
DB::table('domains_domains')->where('id',$active->id)->update(['provider_expires_at'=>$expiry]);
unset($expiryPage);

// Auto-renew applies to every domain state (status-model.md 3, rules 1 and 4): pending and under-review rows show On, Off or Missing, never blank.
$cases=['registration pending'=>['registration_pending','register','queued',null],'transfer pending'=>['transfer_pending','transfer','queued',null],
    'awaiting payment'=>['registration_pending','register','waiting',null],'held request'=>['transfer_pending','transfer','held','transfer_setup_review_required'],
    'uncertain request'=>['transfer_pending','transfer','uncertain',null],'old registrar must approve'=>['transfer_pending','transfer','pending','transfer_needs_action']];
foreach ($cases as $case=>[$status,$action,$state,$code]) {
    DB::table('domains_domains')->where('id',$held->id)->update(['status'=>$status,'provider_expires_at'=>null]);
    DB::table('domains_operations')->where('domain_id',$held->id)->update(['action'=>$action,'state'=>$state,'safe_code'=>$code]);
    [$columns,$records]=$list();$cell=$columns['auto_renew']->record($records[$held->id]);
    same(DomainDecisions::for($held->fresh())['Renewal']['value']??'Missing',$cell->getState(),'Auto-renew cell matches the domain page: '.$case);
    expect(in_array($cell->getState(),['On','Off','Missing'],true),'Auto-renew cell is not blank: '.$case);
}
// A pending import never bills renewals: the list says Off on one line, and the domain page says Off, Until import. By status or by provenance alone.
$saved=(array)DB::table('domains_domains')->where('id',$held->id)->first(['status','provenance','provider_expires_at']);
foreach (['status'=>['status'=>'adoption_pending'],'provenance'=>['provenance'=>'adoption_pending']] as $case=>$pending) {
    DB::table('domains_domains')->where('id',$held->id)->update([...$pending,'provider_expires_at'=>today()->addDays(200)->format('Y-m-d')]);
    [$columns,$records]=$list();$cell=$columns['auto_renew']->record($records[$held->id]);$page=DomainDecisions::for($held->fresh())['Renewal'];
    same(['Off','Until import'],[$page['value'],$page['sub']],'Domain page says Off until import: pending '.$case);
    // Customers and staff see one name for the setting.
    same('Auto-renew',$columns['auto_renew']->getLabel(),'List column says Auto-renew, as the domain page row');
    $text=trim(preg_replace('/\s+/',' ',html_entity_decode(strip_tags((string)$cell->formatState($cell->getState())))));
    same([$page['value'],null],[$cell->getState(),trim(substr($text,strlen((string)$cell->getState())))?:null],'List says Off, as the domain page: pending '.$case);
    DB::table('domains_domains')->where('id',$held->id)->update($saved);
}
DB::table('domains_domains')->where('id',$held->id)->update(['status'=>'cancelled']);
[$columns,$records]=$list();same(null,$columns['auto_renew']->record($records[$held->id])->getState(),'Ended domains leave the cell blank');
DB::table('domains_domains')->where('id',$held->id)->update($saved);
DB::table('domains_domains')->where('id',$held->id)->update(['renewal_policy'=>'not-readable']);
[$columns,$records]=$list();$cell=$columns['auto_renew']->record($records[$held->id]);
same(\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->label(),$cell->getState(),'Unreadable renewal settings read Couldn\'t read');same($cell->getState(),trim(html_entity_decode(strip_tags((string)$cell->formatState($cell->getState())))),'Unreadable renewal settings read one line; why is on the domain page');
DB::table('domains_domains')->where('id',$held->id)->update(['renewal_policy'=>Domain::find($active->id)->getRawOriginal('renewal_policy')]);

// One demo-paused definition: the list, the page and the customer view agree, and the list row says why sync stops.
$demo=Domain::create([...fixtureAccount((int)App\Models\Server::max('id')+1,'enom','demo-enom'),'domain'=>'demo-held.test','sld'=>'demo-held','tld'=>'test',
    'user_id'=>$viewer->id,'service_id'=>499,'status'=>'active','provider_expires_at'=>today()->addDays(200)->format('Y-m-d'),'snapshot'=>['offline_demo'=>true],
    'observation'=>['facts'=>[]],'renewal_policy'=>[]]);
foreach (['test'=>true,'live'=>false] as $environment=>$paused) {
    config(['domains.enom_identity.environment'=>$environment,'domains.enom_writes.registration'=>false,'domains.enom_writes.renewal'=>false]);
    [$columns,$records]=$list();
    same($paused?'Sync paused.':null,$columns['note']->record($records[$demo->id])->getState(),'Demo list row says sync is paused: '.$environment);
    same($paused?'Paused':null,DomainDecisions::for($demo->fresh())['Last sync']['value']??null,'Staff page agrees: '.$environment);
    same($paused,DemoData::syncPaused($demo->fresh()),'Customer view agrees: '.$environment);
    same($paused?'paused':null,DomainDecisions::sync($demo->fresh()),'Standalone sync lazily loads the valid demo account: '.$environment);
}
config(['domains.enom_identity.environment'=>'test']);
same(false,DemoData::syncPaused($active->fresh()),'A real account is never demo paused');

// The list query count does not grow with rows on the page, stopped syncs that retry daily included. Enom Test mode reads only accepted accounts, so it is off here.
Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$active->server_id)->update(['processing_enabled'=>true]);config(['domains.enom_identity.environment'=>'live']);
$retry=static fn(int $id)=>DB::table('domains_observation_work')->insert(['server_id'=>$active->server_id,'account_fingerprint'=>$active->account_fingerprint,'domain_id'=>$id,
    'generation'=>$active->authority_generation,'due_at'=>Carbon\CarbonImmutable::now()->getTimestamp()+86400,'safe_code'=>'read_failed','tries'=>Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::LIMIT]);
$retry($active->id);
expect(Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::status($active->fresh())['read_retry_at']!==null,'The measured page has a daily retry');
[, $records,$before]=$list();$rows=count($records);
$clone=function(string $table,int $id,array $changes):int{$row=(array)DB::table($table)->where('id',$id)->first();unset($row['id']);return (int)DB::table($table)->insertGetId([...$row,...$changes]);};
foreach ([$held,$active,$demo] as $source) { for ($i=0;$i<4;$i++) {
    $name='extra'.$i.'-'.$source->domain;$id=$clone('domains_domains',$source->id,['domain'=>$name,'reservation_name'=>$source->reservation_name===null?null:$name,'sld'=>'extra'.$i.'-'.$source->sld,'service_id'=>$source->service_id+100*($i+1)]);
    foreach (DB::table('domains_operations')->where('domain_id',$source->id)->pluck('id') as $op) {
        $clone('domains_operations',(int)$op,['domain_id'=>$id,'service_id'=>$source->service_id+100*($i+1),'operation_key'=>'extra-'.$i.'-'.$op]);
    }
    if ($source===$active) { $retry($id); }
} }
[, $records,$after]=$list();
same($rows+12,count($records),'Twelve more rows on the same page');
same($before,$after,'No queries per additional row, four more daily retries included');
DB::table('domains_observation_work')->where('server_id',$active->server_id)->where('safe_code','read_failed')->delete();
Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$active->server_id)->update(['processing_enabled'=>$processing]);config(['domains.enom_identity.environment'=>'test']);
// A loaded missing or mismatched account stays missing without another query per row, stopped reads included.
$accountReads=static fn($log)=>count(array_filter($log,fn($q)=>str_contains($q['query'],'from "domains_accounts"')));
$missing=[];
for($i=0;$i<3;$i++){foreach(['absent','mismatched'] as $fault){
    $name=$fault.$i.'.example.test';$changes=['domain'=>$name,'reservation_name'=>$name,'sld'=>$fault.$i,'tld'=>'example.test','service_id'=>6000+count($missing)];
    $changes[$fault==='absent'?'server_id':'account_fingerprint']=$fault==='absent'?999999:str_repeat('e',64);
    $id=$clone('domains_domains',$demo->id,$changes);$missing[]=$id;
    if($i<2){$row=Domain::findOrFail($id);DB::table('domains_observation_work')->insert(['domain_id'=>$id,'server_id'=>$row->server_id,
        'account_fingerprint'=>$row->account_fingerprint,'generation'=>$row->authority_generation,'phase'=>'holding','due_at'=>0,'safe_code'=>'read_failed','tries'=>Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::LIMIT]);}
}if($i===0){[, , ,$queries]=$list();$beforeMissing=$accountReads($queries);}}
[$columns,$records,,$queries,$listPage]=$list();same($rows+18,count($records),'Missing-account controls are on the same rendered page');
same($beforeMissing,$accountReads($queries),'Missing or mismatched accounts do not add row queries');
foreach($missing as $i=>$id){$row=$records[$id];$sync=$i<4?'failed':null;
    same($sync,DomainDecisions::sync($row),'Direct callers still lazily read the identity and stopped state');
    $decided=(fn(Domain $d):array=>$this->row($d))->call($listPage,$row);
    same([$sync,true,null],[$decided['sync'],$decided['note']['act'],$decided['note']['next']],'Missing accounts never falsely pause demo sync: a stopped read is stopped, staff act, no next check');
    expect(str_starts_with((string)$columns['note']->record($row)->getState(),DomainDecisions::NO_ACCOUNT),'The Note leads with the missing account');
}
// A long name cuts in the middle and keeps its TLD; hover and screen readers get the full name, and copy reads it once.
$full='shop-test-fc9d1234567b02d.com';$doc=new DOMDocument();$doc->loadHTML('<?xml encoding="utf-8"?>'.Paymenter\Extensions\Servers\Domains\Presentation\DomainName::cell($full)->toHtml());$x=new DOMXPath($doc);
$shown=array_map(fn($n)=>$n->textContent,iterator_to_array($x->query('//*[@title]/*[@aria-hidden="true"]')));$read=$x->query('//*[@title]/*[not(@aria-hidden)]');
same([$full,$full,1,$full],[$x->query('//*[@title]')->item(0)?->getAttribute('title'),implode('',$shown),$read->length,$read->item(0)?->textContent],'Hover, the visible parts and screen readers (once) all read the full name');
expect(count($shown)===2&&$shown[0]!==''&&str_ends_with($shown[1],'.com'),'A cut name is cut in its head and keeps its TLD');
// A current renewal waiting for payment shares its invoice read across the list's Status and Note cells.
$invoiceId=DB::table('invoices')->insertGetId(['user_id'=>$owner->id,'currency_code'=>'USD','status'=>'paid']);
$clone('domains_operations',$active->fresh()->latestAcquisition->id,['action'=>'renew','state'=>'waiting','safe_code'=>null,
    'invoice_id'=>$invoiceId,'operation_key'=>'list-current-renewal','base_expires_at'=>$active->fresh()->provider_expires_at->format('Y-m-d')]);
[, $records]=$list();
$accounts=\Paymenter\Extensions\Servers\Domains\Staff\Requests\OperationQueries::ordersOffAccounts();
$inputs=\Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffDomainInputs::for($records->values(),$accounts);
$renewal=$inputs[$active->id]['renewal'];expect($renewal!==null,'The measured list row has a current renewal');
DB::flushQueryLog();DB::enableQueryLog();
$paid=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::paidWaiting($renewal,$accounts);
$invoiceReads=array_filter(DB::getQueryLog(),static fn(array $q):bool=>str_contains($q['query'],'from "invoices"'));
DB::disableQueryLog();
same(0,count($invoiceReads),'Renewal invoice status is batched, never read per cell');
expect($paid!==null,'A listed paid renewal is distinguished from unpaid');
DB::table('invoices')->where('id',$invoiceId)->update(['status'=>'pending']);
[, $records]=$list();
$inputs=\Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffDomainInputs::for($records->values(),$accounts);
same(null,\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::paidWaiting($inputs[$active->id]['renewal'],$accounts),'A later request reads changed payment state');
echo "Staff Domains list: Auto-renew on every state, one demo-paused definition and a fixed query count passed.\n";$nativeSuccessful=true;
