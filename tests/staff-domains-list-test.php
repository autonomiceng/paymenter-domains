<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Staff Domains list: search by customer, and a fixed query count per page.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/accounts.php';
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains;
use Paymenter\Extensions\Servers\Domains\Contracts\Reads;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts as Alerts;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainNote};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffDomainSync;
staffPanel();[$held,$active,$longHeld]=staffData();Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
$viewer=staffUser([Staff::VIEW,'admin.users.view']);Auth::setUser($viewer);
$list=function(?callable $queries=null)use($viewer){
    DB::flushQueryLog();DB::enableQueryLog();$page=Livewire::actingAs($viewer)->test(ListDomains::class)->assertSuccessful();
    $log=DB::getQueryLog();DB::disableQueryLog();DB::flushQueryLog();
    $instance=$page->instance();return [$instance->getTable()->getColumns(),$instance->getTableRecords()->keyBy('id'),count($log),$log,$instance];
};

// Viewing domains alone allows neither reading nor searching customer details.
$owner=App\Models\User::create(['first_name'=>'Ada','last_name'=>'Lovelace','email'=>'ada@example.test','password'=>'synthetic-password']);DB::table('domains_domains')->where('id',$active->id)->update(['user_id'=>$owner->id]);same(true,isset($list()[0]['customer']),'Customer column');
$limited=staffUser([Staff::VIEW]);
$name=$owner->first_name.' '.$owner->last_name;
$number='Customer #'.$owner->id;
$page=Livewire::actingAs($limited)->test(ListDomains::class)->assertSuccessful();
expect(!str_contains($page->html(),$owner->last_name)&&!str_contains($page->html(),$owner->email),'Domain access alone must not expose customer details');
$page->assertSee($number)->searchTable($name)->assertCountTableRecords(0)->searchTable($owner->email)->assertCountTableRecords(0)
    ->searchTable($active->domain)->assertCanSeeTableRecords([$active]);
$customer=DomainDecisions::for($active->fresh())['Customer'];
same([$number,null,null],[$customer['value'],$customer['sub'],$customer['url']],'Domain details show only the customer number');
$block=['line'=>Paymenter\Extensions\Servers\Domains\Holding\Retention\HoldingDeparture::OWNER_HOLD,'operation'=>null,'invoice'=>null,'hold_domain'=>null];
$line=Paymenter\Extensions\Servers\Domains\Admin\Actions\DepartureConfirm::line($block,$active->fresh())[1];
expect(str_contains($line,$number)&&!str_contains($line,$owner->last_name),'The departure hold identifies the customer by number');
DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Audit\Audit::append($active->id,'owner_auto_renew',['actor_id'=>$owner->id,'data'=>['enabled'=>false]],type:'domain',owner:$owner->id));
same($number,domainHistory($active,kind:'auto_renew')[0]['who'],'History protects the customer who changed renewal');
Livewire::actingAs($viewer)->test(ListDomains::class)->assertSee($name)->searchTable($name)->assertCanSeeTableRecords([$active])
    ->searchTable($owner->email)->assertCanSeeTableRecords([$active])->searchTable('nobody-by-this-name')->assertCountTableRecords(0);
same($name,DomainDecisions::for($active->fresh())['Customer']['value'],'Customer readers see the name on domain details');
same($name,domainHistory($active,kind:'auto_renew')[0]['who'],'Customer readers still see who changed renewal');
$processing=Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$active->server_id)->toBase()->value('processing_enabled');
// A demo account's domain, cloned below with the other rows.
$demo=Domain::create([...fixtureAccount((int)App\Models\Server::max('id')+1,'enom','demo-enom'),'domain'=>'demo-held.test','sld'=>'demo-held','tld'=>'test',
    'user_id'=>$viewer->id,'service_id'=>499,'status'=>'active','provider_expires_at'=>today()->addDays(200)->format('Y-m-d'),'snapshot'=>['offline_demo'=>true],
    'observation'=>['facts'=>[]],'renewal_policy'=>[]]);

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
    same($sync,StaffDomainSync::sync($row),'Direct callers still lazily read the identity and stopped state');
    $decided=(fn(Domain $d):array=>$this->row($d))->call($listPage,$row);
    same([$sync,true,null],[$decided['sync'],$decided['note']['act'],$decided['note']['next']],'Missing accounts never falsely pause demo sync: a stopped read is stopped, staff act, no next check');
}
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
$domain=$active->fresh();
$observation=$domain->observation;
$observation['facts']['verification']=['required'=>true,'due'=>'2027-01-04','suspension'=>null];
$domain->update(['observation'=>$observation]);
[, $records]=$list();
$domain=$records[$active->id];
$status=DomainDecisions::status($domain);
same(['action_required',null,false],[$status['key'],$status['step'],$status['act']],'An unpaid renewal cannot take the contact step or create a staff task');
// The list, the domain page and a host's service pages say the same: one note, one sentence, and nothing for staff who can't view domains.
$told=static function() use ($list,$active): array {
    $reader=auth()->user(); [$columns,$records]=$list(); auth()->setUser($reader); $row=$records[$active->id];
    $cell=trim(html_entity_decode(strip_tags((string)$columns['note']->record($row)->formatState($columns['note']->record($row)->getState())),ENT_QUOTES));
    $page=\Livewire\Livewire::test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$row->id])->assertSuccessful()->html();
    $dom=new DOMDocument();@$dom->loadHTML('<?xml encoding="utf-8" ?>'.$page);$xpath=new DOMXPath($dom);$notice=$xpath->query('//*[@data-piece="page-notice"]')->item(0);
    $section=$xpath->query('//*[@data-domains-row="notice" and not(ancestor::*[@data-piece="page-notice"])]')->item(0);
    return [$cell,Reads::staffServiceStatuses([$row->service_id],notes:true)[$row->service_id]['note'],preg_replace('/\s+/u',' ',trim((string)$notice?->textContent)),Reads::staffServiceNotice($row->service_id),trim((string)$section?->textContent)];
};
[$cell,$note,$page,$notice]=$told();
same([$status['owner'],$status['owner']],[$cell,$note],'A service list gets the words of the Domains list');
expect($page!==''&&str_starts_with($notice['text'],$page),'The service page opens with the domain page’s sentence: '.json_encode([$page,$notice]));
expect(str_contains($notice['text'],'Jan 4, 2027'),'Away from the domain page the sentence says until when');
// A failed reminder stays in the lists and beside Auto-renew. It adds no step to contact verification.
Alerts::record($domain,'template_failed',time());
[$withReminder,$serviceNote,$domainPage,$serviceNotice]=$told();
expect($withReminder!==$cell&&$withReminder===$serviceNote,'Both lists still flag the failed reminder');
expect(str_contains(DomainDecisions::for($domain->fresh())['Renewal']['sub']??'',DomainDecisions::alertCause('template_failed')),'The renewal row keeps the reminder failure');
same([$page,$notice],[$domainPage,$serviceNotice],'Both notices keep the owner step and its deadline alone');
DB::table('domains_obligation_alerts')->where('domain_id',$domain->id)->where('code','template_failed')->delete();
$staff=auth()->user(); auth()->setUser(staffUser([]));
same([[],null],[Reads::staffServiceStatuses([$active->service_id],notes:true),Reads::staffServiceNotice($active->service_id)],'Staff who can’t view domains learn nothing');
auth()->setUser($staff);
$stopped=DomainDecisions::note($status,'failed');
expect($stopped['act'] && str_starts_with($stopped['text'],$status['owner']),'The owner action stays first while a failed sync needs staff');
$flagged=static fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries::alerting(Domain::whereKey($domain->id))->exists();
same(false,$flagged(),'A known verification date requires the owner alone');
$observation['facts']['verification']=['required'=>true,'request'=>'active','deadline_unknown'=>true,'suspension'=>null];
$domain->update(['observation'=>$observation]);
same(true,$flagged(),'A pending suspension without a readable date appears in the staff alert filter');
$observation['facts']['verification']=['required'=>false,'suspension'=>null];
$domain->update(['observation'=>$observation]);
same(false,$flagged(),'Plain Unverified adds no staff task');
same(null,$told()[3],'A domain that needs nobody has no notice on its service');
// Off the domain page the notice is the page's own, with the link that settles it, and both lists say the same.
auth()->setUser(staffUser([Staff::VIEW,'admin.domains.manage','admin.invoices.update']));
$same=static function(string $case,bool $stopped=false) use ($told): array { [$cell,$note,$page,$notice,$section]=$told();
    expect($cell!==''&&$cell===$note,$case.': both lists say the same: '.json_encode([$cell,$note]));
    expect(($notice['text']??'')!=='',$case.': the service has a notice');
    if ($stopped) {
        // A stopped sync lives in its section on the domain page.
        $cause=\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::cause('records_incomplete');
        expect(str_contains($section,$cause)&&str_contains($notice['text'],$cause),$case.': both pages show the stopped read');
        return [$cell,$notice];
    }
    expect($page!=='',$case.': the domain has a notice');
    // The page's own button, such as Check again, has no link to give.
    expect(str_starts_with(trim(($notice['text']??'').' '.($notice['link']['label']??'')),rtrim($page,'.'))||str_starts_with($page,$notice['text']??'-'),$case.': the service page opens with the domain page’s notice: '.json_encode([$page,$notice]));
    return [$cell,$notice]; };
$renewal=DB::table('domains_operations')->where('operation_key','list-current-renewal');$expiry=$active->fresh()->provider_expires_at->format('Y-m-d');
$stop=DB::table('domains_observation_work')->insertGetId(['server_id'=>$active->server_id,'account_fingerprint'=>$active->account_fingerprint,'domain_id'=>$active->id,'phase'=>'holding',
    'generation'=>$active->authority_generation,'due_at'=>0,'safe_code'=>'records_incomplete','tries'=>5]);
Alerts::record($active->fresh(),'unknown_price',time());
expect(str_contains($same('Stopped sync and an open alert',true)[1]['text'],DomainDecisions::alertCause('unknown_price')),'A stopped sync hides no other alert');
Alerts::record($active->fresh(),'acquisition_late_money',time(),(int)$renewal->value('id'),'late');
expect(str_contains($same('Stopped sync and late money',true)[1]['link']['url']??'','invoices/'.$invoiceId),'Late money keeps its invoice while sync is stopped');
DB::table('domains_obligation_alerts')->where('domain_id',$active->id)->delete();DB::table('domains_observation_work')->where('id',$stop)->delete();
DB::table('domains_domains')->where('id',$active->id)->update(['provider_expires_at'=>null]);$renewal->update(['state'=>'held','safe_code'=>'registrar_refused_funds']);
Alerts::record($active->fresh(),'unknown_expiry',time());
expect(str_ends_with($same('No expiry date and a held request')[1]['link']['url']??'','/'.$renewal->value('id')),'The request to check is linked, not only the missing date');
DB::table('domains_domains')->where('id',$active->id)->update(['provider_expires_at'=>$expiry]);
$observation['renewal_ownership']=['identity'=>\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::identity($active->fresh()),'owned'=>false];
$active->fresh()->update(['observation'=>$observation]);
expect(str_starts_with(DomainNote::DEPARTURE,$same('Suspected departure')[0]),'Both lists say what the notice opens with');
// The menu counts a domain whose saved data can't be read, so the list it opens shows that domain.
foreach(['unreadable',Illuminate\Support\Facades\Crypt::encryptString('"text"')] as $value){
    DB::table('domains_domains')->where('id',$active->id)->update(['observation'=>$value]);
    Livewire::actingAs($viewer)->test(ListDomains::class)->filterTable('alerts')->assertSuccessful()->assertCanSeeTableRecords([$active]);
    same(true,Reads::staffServiceStatuses([$active->service_id])!==[],'A host list shows it too');
}
// Neither a registrar inventory of the wrong kind nor an unreadable departure record closes the list.
foreach([['status'=>'active','observation'=>Illuminate\Support\Facades\Crypt::encryptString('{"records":7}')],['status'=>'departed','renewal_policy'=>'unreadable']] as $saved){
    DB::table('domains_domains')->where('id',$active->id)->update($saved);
    Livewire::actingAs($viewer)->test(ListDomains::class)->assertSuccessful()->assertCanSeeTableRecords([$active]);
}
echo "Staff Domains list: Auto-renew on every state, one demo-paused definition and a fixed query count passed.\n";$nativeSuccessful=true;