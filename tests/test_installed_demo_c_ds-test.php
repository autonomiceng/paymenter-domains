<?php
// Native DS presentation: no provider or registry grants. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';require __DIR__.'/Support/storefront.php';
require_once __DIR__.'/Support/FakeRegistrar.php';require_once __DIR__.'/Support/management-attempts.php';
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\{DsState,OwnedDomain,State,Plain};
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
app()->instance(Clock::class, new FakeClock(new DateTimeImmutable(NATIVE_FIXTURE_INSTANT)));
$failures=[];
$check=static function(bool $ok,string $message)use(&$failures):void{if(!$ok){$failures[]=$message;}};
$same=static function($expected,$actual,string $message)use($check):void{$check($expected===$actual,$message);};
(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
storefrontViews();require dirname(__DIR__).'/Domains/routes/owned.php';app('router')->getRoutes()->refreshNameLookups();
$d=new Domain(['id'=>1,'domain'=>'orbit-placeholder.com','status'=>'active','registrar_key'=>'namesilo','authority_generation'=>1,'account_fingerprint'=>str_repeat('a',64),'observation'=>[]]);
$check(DsState::off($d),'Empty deployment map holds NameSilo DS Off');
$base=new OwnedDomain(name:$d->domain,status:'Active',tone:'ok',expiry:'2027-11-20',renewal:'On',renewalPrice:'$14.00',actions:['show'=>'/domains/1'],progress:[],setup:[],transfer:[],management:[],testEnvironment:false);
$page=DsState::owner($base,$d,true);$html=view('domains::management.owner-management',['domain'=>$page,'caps'=>['ds']])->render();
$dom=storefrontDom($html);
$button=$dom->query('//button[@aria-disabled="true" and not(@disabled)]')->item(0);
$reason=$button?->getAttribute('aria-describedby');
$same(DsState::CUSTOMER,$dom->query('//*[@id="'.$reason.'"]')->item(0)?->textContent,'The focusable DS action describes its refusal');
$check(!str_contains($html,'domains-missing')&&!str_contains($html,'<form')&&!str_contains($html,'Registry'),'Off has no missing mark, editor or staff reason');
// A blocked action does not determine the DS read state.
$unreadDs=new OwnedDomain(...[...get_object_vars($page),'management'=>['ds'=>[...$page->management['ds'],'family'=>['kind'=>'ds','state'=>'unknown','at'=>null,'last_good_at'=>null]]]]);
$same(1,substr_count(view('domains::management.owner-management',['domain'=>$unreadDs,'caps'=>['ds']])->render(),'data-record-family="ds"'),'An unread DS family shows its state once in the DS row');
// A blocked DS change cannot prove that DNSSEC itself is off.
$unreadDs=new OwnedDomain(...[...get_object_vars($page),'management'=>['ds'=>[...$page->management['ds'],'family'=>['kind'=>'ds','state'=>'unsupported','value'=>'Unsupported','customer'=>'','at'=>null,'last_good_at'=>null]]]]);
$dsRow=view('domains::management.owner-management',['domain'=>$unreadDs,'caps'=>['ds']])->render();
$same(1,substr_count($dsRow,'data-record-family="ds"'),'An unread DS family shows its state once');
$check(str_contains($dsRow,State::NotSupported->label())&&!str_contains(strip_tags($dsRow),Plain::Off->label()),'External nameservers do not prove DNSSEC is off');
$check(str_starts_with(DsState::staff($d)['sub'],$d->tld?str_replace('this TLD','.'.$d->tld,DsState::STAFF):DsState::STAFF),'Staff sees why DS changes are off');
foreach(['registration_pending','transfer_pending','expired','closed'] as $status){$d->status=$status;$check(!isset(DsState::owner($base,$d,true)->management['ds']),'No DS Off row on '.$status);
 $sub=DsState::staff($d)['sub']??'';$check(!str_contains($sub,'Use Sync now'),'Inactive domain never offers Sync now: '.$status);
 if(str_ends_with($status,'pending')){$check(str_contains($sub,'after registration or transfer finishes'),'Pending acquisition explains when records can be read');}
}
$d->status='active';$check(!isset(DsState::owner($base,$d,false)->management['ds']),'No DS row without form/capability context');
$d->registrar_key='enom';$check(!DsState::off($d),'NameSilo policy does not disable Enom DS');
$op=new Operation(['id'=>84,'action'=>'ds_add','state'=>'queued','policy'=>[],'created_at'=>now(),'authority_generation'=>1,'account_fingerprint'=>str_repeat('a',64)]);
$same('Waiting',DsState::event($op,$d)['state'],'A queued request waits before its first read');
$check(str_contains(DsState::event($op,$d)['text'],'Nothing was sent')&&str_contains(DsState::event($op,$d,true)['text'],'Waiting'),'Before-send copy distinguishes unknown inventory for each audience');
$op->state='uncertain';$same('info',DsState::event($op,$d)['tone'],'Customer result not confirmed is cyan');
$same('warning',DsState::event($op,$d,true)['tone'],'Staff readback incomplete needs review');
$check(str_contains(DsState::event($op,$d,true)['text'],'Check request #84'),'Staff gets the request number');
$op->state='rejected';$same('Under review',DsState::event($op,$d)['state'],'Unconfirmed rejection never claims nothing changed');
require __DIR__.'/Support/staff-panel.php';
staffPanel();[$held,$active,$long]=staffData();
Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
Illuminate\Support\Facades\Auth::login(staffUser([Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::VIEW]));
$html=Livewire\Livewire::test(Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain::class,['record'=>$active->id])->html();
$check(str_contains($html,'DNSSEC')&&str_contains($html,'DS records'),'Real staff domain sheet includes the DS section');
$pending=Operation::create(['domain_id'=>$active->id,'service_id'=>$active->service_id,'server_id'=>$active->server_id,'registrar_key'=>$active->registrar_key,'authority_generation'=>$active->authority_generation,'account_fingerprint'=>$active->account_fingerprint,'operation_key'=>'ds-pending-ui','action'=>'ds_add','state'=>'queued','policy'=>['management'=>['action'=>'ds_add']]]);
$fixtureAt=new DateTimeImmutable(NATIVE_FIXTURE_INSTANT);fixtureManagementSeal($pending,$fixtureAt);
$fact=DsState::staff($active);$same('Checking the result…',$fact['value'],'Staff DS row shows in-flight state');
$check(str_contains($fact['progress']['text'],'independent registrar read'),'Staff DS row has staff progress words');
$same('We’re checking this change with the registrar.',DsState::progress($active)['ds']['text'],'Customer polling does not infer dispatch from the seal');
$pending=$pending->fresh();$check(!str_contains(DsState::event($pending,$active)['text'],'Sent.')&&str_contains(DsState::event($pending,$active,true)['text'],'independent registrar read'),'A seal is not transport evidence; staff copy names independent evidence');
$pending->created_at=now()->subSeconds(31);$check(str_contains(DsState::event($pending,$active)['text'],'longer'),'After 30 seconds keeps checking');
$held->update(['status'=>'active']);
Operation::create(['domain_id'=>$held->id,'service_id'=>$held->service_id,'server_id'=>$held->server_id,'registrar_key'=>$held->registrar_key,'authority_generation'=>$held->authority_generation,'account_fingerprint'=>$held->account_fingerprint,'operation_key'=>'ds-before-send-ui','action'=>'ds_add','state'=>'queued','policy'=>['management'=>['action'=>'ds_add']]]);
$same('Waiting',DsState::progress($held)['ds']['state'],'Customer polling waits before the first read');
$unknown=DsState::owner(new OwnedDomain(...[...get_object_vars($base),'name'=>$held->domain]),$held,true);
$html=view('domains::management.owner-management',['domain'=>$unknown,'caps'=>['ds']])->render();
$check(str_contains($html,'data-ds-state>Waiting</strong>')&&str_contains($html,'Nothing was sent'),'Real stored pre-send operation renders Unknown in the customer row');
$tuple=['key_tag'=>12345,'algorithm'=>13,'digest_type'=>2,'digest'=>str_repeat('A',64)];
$inventory=clone $held;$inventory->registrar_key='namesilo';$inventory->user_id=10;
$inventory->observation=['records'=>['identity'=>Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::identity($inventory),'at'=>now()->toIso8601String(),'sequence'=>0,'format'=>1,'capability_revision'=>'namesilo-records-1','expected_families'=>['dns'=>'supported','srv'=>'unsupported','ds'=>'supported','glue'=>'supported'],'families'=>['ds'=>['state'=>'complete','records'=>[$tuple]]]]];
$observed=DsState::owner($base,$inventory,true);
$html=view('domains::management.owner-management',['domain'=>$observed,'caps'=>['ds']])->render();
$check(str_contains($html,'12345')&&str_contains($html,str_repeat('A',64))&&!str_contains($html,'<form'),'Policy Off keeps observed DS tuples read-only');
$staffFact=DsState::staff($inventory);$check(str_contains($staffFact['sub'],'12345'),'Staff Off policy retains observed DS tuple');
$by=DsState::owner($base,$active,true)->progress;
$same('Staff',$by[0]['by']??null,'DS history preserves staff attribution');
$row=Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory::row($held->operations()->where('action','ds_add')->sole(),$held,true);
$check(str_contains($row['sub'],'Turn them on in Registrars.'),'Queued DS history preserves account pause guidance');
// Stored unreadable evidence must reach the DS-specific review state on both staff surfaces. A DS change reads no
// funding, so unreadable funding leaves its row as it was and breaks neither surface.
$queued=$held->operations()->where('action','ds_add')->sole();
$readable=Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory::row($queued,$held,true)['status']['label'];
$table=static fn()=>Illuminate\Support\Facades\DB::table('domains_operations')->where('id',$queued->id);
$faults=['policy'=>[static fn()=>$queued->getRawOriginal('policy'),static fn()=>$table()->update(['policy'=>'unreadable-synthetic-evidence']),static fn($raw)=>$table()->update(['policy'=>$raw])],
    'funding'=>[static fn()=>MoneyFacts::stored($queued),static fn()=>MoneyFacts::forge($queued,'unreadable'),static fn($raw)=>MoneyFacts::restore($queued,$raw)]];
foreach($faults as $field=>[$save,$break,$put]){
    $raw=$save();$break();
    try{
        $unreadable=$queued->fresh();
        $row=Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory::row($unreadable,$held,true);
        if($field==='policy'){
            $same('Under review',$row['status']['label'],'Unreadable policy retains the staff DS review state');
            $check(str_contains($row['sub'],'DS evidence cannot be read'),'Unreadable policy has the staff DS explanation');
        }else{$same($readable,$row['status']['label'],'Unreadable funding leaves the DS row as it was');}
        $activity=Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainHistory::trace($held,[$unreadable])->toEmbeddedHtml();
        // The reason can name the request too, so the attribution is read from its own element.
        $dom=new DOMDocument();@$dom->loadHTML($activity);$about=(new DOMXPath($dom))->query('//li//span[contains(@class,"domains-panel-step-r")]');
        $check(substr_count($activity,'<li')===1&&$about->length===1&&str_contains($about->item(0)->textContent,'Request #'.$unreadable->id.' '),'Unreadable '.$field.' still produces an Activity step for its request');
    }catch(Illuminate\Contracts\Encryption\DecryptException){$check(false,'Unreadable '.$field.' broke staff History and Activity');}
    $put($raw);
}
// A confirmed independent readback completes a DS change; an empty one names the final deletion.
foreach(['ds_add','ds_delete'] as $action){
    $done=Operation::create(['domain_id'=>$active->id,'service_id'=>$active->service_id,'server_id'=>$active->server_id,'registrar_key'=>$active->registrar_key,'authority_generation'=>$active->authority_generation,'account_fingerprint'=>$active->account_fingerprint,'operation_key'=>'ds-proof-'.$action,'action'=>$action,'state'=>'queued','policy'=>['management'=>['action'=>$action]]]);
    fixtureManagementSeal($done,$fixtureAt,[['operation_key'=>$done->operation_key,'generation'=>(int)$active->authority_generation,'action'=>$action,'confirmed'=>true,'facts'=>['records'=>[]]]]);
    Illuminate\Support\Facades\DB::table('domains_operations')->where('id',$done->id)->update(['state'=>'succeeded','completed_at'=>now()]);
    $done=$done->fresh();$same('Completed',DsState::event($done,$active)['state'],'Independent confirmed readback completes the DS change: '.$action);
    if($action==='ds_add'){$check(str_contains(DsState::event($done,$active,true)['text'],'all other DS records were checked'),'Staff confirmed copy checks siblings');continue;}
    $check(str_contains(DsState::event($done,$active)['text'],'last DS record'),'Confirmed empty readback names final deletion');
    $check(str_contains(DsState::event($done,$active,true)['text'],'complete independent read confirmed the empty list'),'Staff final deletion names complete independent empty read');
}
expect($failures===[],implode("; ",$failures));
$nativeSuccessful=true;echo "Demo C DS UI passed.\n";
