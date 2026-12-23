<?php
// Staff domain page and Domains list: Registration and Billing facts, one notice, History, list columns and filters.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/FakeRegistrar.php';
require_once __DIR__.'/Support/management-attempts.php';
use Paymenter\Extensions\Servers\Domains\Admin\Support\RegistrarRows;
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{ListDomains, ViewDomain};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers\RequestsRelationManager;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{AcquisitionActions, DomainEditActions, HoldingActions};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainNotices};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{DateEvidence, DomainSnapshot, ExpiryPrecision, TransferStatus};
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Management\Changes\DomainManagement;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{
    HoldingReadRetry, ObservationProjection, ObservationRecords,
};
use Paymenter\Extensions\Servers\Domains\Tests\FakeClock;
// Saving global settings reloads Paymenter settings from the table.
App\Models\Setting::updateOrCreate(['key'=>'company_name','settingable_type'=>null,'settingable_id'=>null],['value'=>'Example Hosting','type'=>'string','encrypted'=>false]);config(['settings.company_name'=>'Example Hosting']);

(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
// Keep the saved October reads and history earlier than the page's current time.
$instant = (new DateTimeImmutable(NATIVE_FIXTURE_INSTANT))->modify('+14 days');
$timestamp = $instant->getTimestamp();
app()->instance(Clock::class, new FakeClock($instant));
staffPanel(); [$held,$active,$long]=staffData(); staffRenewalsOn($held,$active,$long); Paymenter\Extensions\Servers\Domains\Audit\EventSchema::install();
Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
$viewer=staffUser([Staff::VIEW]); Auth::setUser($viewer);
$customer=App\Models\User::create(['first_name'=>'Ada','last_name'=>'Lovelace','email'=>'ada@example.test','password'=>'synthetic-password']);
DB::table('domains_domains')->where('id',$active->id)->update(['user_id'=>$customer->id]);$active=$active->fresh();
$value=static fn(Domain $d,string $label)=>array_key_exists($label,$facts=DomainDecisions::for($d->fresh()))?$facts[$label]['value']:'absent';
$sub=static fn(Domain $d,string $label)=>DomainDecisions::for($d->fresh())[$label]['sub']??null;

// A hold says what is really in the way, and never a request that doesn't exist.
Illuminate\Support\Facades\Route::get('/admin/registrar-account/{account}',fn()=>'')->name('filament.admin.pages.registrar-account'); app('router')->getRoutes()->refreshNameLookups();
$processing=Account::where('server_id',$active->server_id)->value('processing_enabled'); Account::where('server_id',$active->server_id)->update(['processing_enabled'=>true]);
$manager=[Staff::VIEW,'admin.domains.manage'];
$testManagement=StaffSettingsReview::permission('test_management');
$liveManagement=StaffSettingsReview::permission('live_management');
foreach ([[],[$testManagement],[Staff::POLICY,$liveManagement]] as $extra) {
    Auth::setUser(staffUser([...$manager,...$extra]));
    $restricted=DomainEditActions::held($active,DomainManagement::SWITCH_OFF);
    expect(is_string($restricted['note'])&&str_contains($restricted['held'],'Ask staff')&&$restricted['first']===null,
        'An editor without this account’s settings rights is sent to other staff, not the switch');
}
Auth::setUser(staffUser([...$manager,Staff::POLICY,$testManagement]));
$switch=DomainEditActions::held($active,DomainManagement::SWITCH_OFF);
Auth::setUser($viewer);
[$heldLine,$accountLink]=RegistrarRows::line($switch['note'],'held');
same($switch['held'],$heldLine,'Separating the account link preserves the entire hold explanation');
expect(str_contains($switch['held'],'DNS, nameservers and contacts')&&$switch['request']===null,'A switch blames no request');
expect($accountLink!==null&&str_contains($accountLink->getUrl(),'switch=dns#switch-dns'),'Open account lands on the switch');
same(['On hold until request #7 is checked.',7],[DomainEditActions::held($active,7)['held'],DomainEditActions::held($active,7)['request']],'Only the blocking request is named');
same('Wait until request #7 is checked, then add them with Edit.',DomainDecisions::whileHeld(['Contacts'=>['value'=>null,'sub'=>DomainDecisions::ADD_CONTACTS]],DomainEditActions::held($active,7)['first'])['Contacts']['sub'],'Contacts names the request in the way');
same(['This registrar doesn\'t support this change.',null],[DomainEditActions::held($active,'Management capability unsupported.')['held'],DomainEditActions::held($active,'Management capability unsupported.')['request']],'A known refusal keeps its words');
$unknown=DomainEditActions::held($active,null)['held'];
expect(!str_contains($unknown,'last request')&&!str_contains($unknown,'History'),'With no cause, the hold claims no request');
Account::where('server_id',$active->server_id)->update(['processing_enabled'=>$processing]);
// Progress sits under a row's own words, retains its optional tone (a7b7c7d4), and a finished change stops talking.
$rows=['Contacts'=>['value'=>'Ada','sub'=>'ada@example.test'],'Nameservers'=>['value'=>null,'sub'=>'Sync to read them']];
$saving=['contacts'=>['pending'=>true,'text'=>'Saving…'],'nameservers'=>['pending'=>true,'text'=>'Saving…']];
same(['ada@example.test','Saving…'],array_column(DomainDecisions::withProgress($rows,$saving),'sub'),'Progress keeps the email line and replaces a Missing cause');
same(['text'=>'Saving…','request'=>null,'waiting'=>true,'tone'=>null],DomainDecisions::withProgress($rows,$saving)['Contacts']['progress'],'Progress takes its own line under the email, and the row waits');
same(false,DomainDecisions::withProgress($rows,['contacts'=>['pending'=>false,'text'=>'Saved.','settled'=>false]])['Contacts']['progress']['waiting'],'A fresh result no longer waits');
same(['ada@example.test','Sync to read them'],array_column(DomainDecisions::withProgress($rows,['contacts'=>['pending'=>false,'text'=>'Saved.','settled'=>true]]),'sub'),'A settled result shows nothing');
same(['1 of 2 differs.','2 of 3 differ.','1 of 1 differs.'],[DomainDecisions::differs(1,2),DomainDecisions::differs(2,3),DomainDecisions::differs(1,0)],'The glue count reads above its detail');
same('Saved.',DomainDecisions::withProgress($rows,['contacts'=>['pending'=>false,'text'=>'Saved.','settled'=>false]])['Contacts']['progress']['text'],'A fresh result still shows');
// Staff read the request's own line and where to look, not the sentence written for the customer.
$stopped=['id'=>60,'pending'=>false,'text'=>'The contacts change failed. Try again. If it keeps happening, contact support.','outcome'=>'Not sent. Nothing changed at the registrar.','settled'=>false];
same(['text'=>'Not sent. Nothing changed at the registrar. Check request #60.','request'=>60,'waiting'=>false,'tone'=>'danger'],DomainDecisions::withProgress($rows,['contacts'=>$stopped],60)['Contacts']['progress'],'A stopped change names the request the head names');
same(['text'=>'Not sent. Nothing changed at the registrar.','request'=>null,'waiting'=>false,'tone'=>'danger'],DomainDecisions::withProgress($rows,['contacts'=>$stopped],61)['Contacts']['progress'],'A row names no request the head does not name');
same(['text'=>'Not sent. Nothing changed at the registrar.','request'=>null,'waiting'=>false,'tone'=>'danger'],DomainDecisions::withProgress($rows,['contacts'=>$stopped])['Contacts']['progress'],'With no request in the head, a row names none');
expect(!isset(DomainDecisions::withProgress($rows,['contacts'=>['pending'=>false,'text'=>'Replaced by your latest choice.','replaced'=>true]])['Contacts']['progress']),'A replaced change says nothing to staff');
// A Missing row never points at a blocked button: it says what comes first, and the blocked button keeps its real label.
$noContacts=['Contacts'=>['value'=>null,'sub'=>DomainDecisions::ADD_CONTACTS]];
same(null,DomainDecisions::whileHeld($noContacts,$switch['first'])['Contacts']['sub'],'Missing contacts do not repeat the account notice or suggest a disabled editor');
same($rows,DomainDecisions::whileHeld($rows,$switch['first']),'Contacts on file keep their email');
same(['Change','Turn off','Turn on','Change','Edit'],[ViewDomain::blockedLabel('Transfer lock',['value'=>null]),ViewDomain::blockedLabel('Transfer lock',['value'=>'On']),ViewDomain::blockedLabel('Transfer lock',['value'=>'Off']),ViewDomain::blockedLabel('Nameservers',['value'=>['ns1.example.test']]),ViewDomain::blockedLabel('Contacts',['value'=>null])],'A blocked button reads like the real one');
// Registration and Billing: one value per row, Missing as null, rows that do not apply are absent.
$f=DomainDecisions::for($active);
same(['Expires','Registrar','In registrar account','Transfer lock','Registrar auto-renew','Last sync'],array_values(array_intersect(array_keys($f),DomainDecisions::SECTIONS['Registration'])),'Registration rows in order');
same(['Contacts','Nameservers'],array_values(array_intersect(array_keys($f),DomainDecisions::SECTIONS['Contacts and DNS'])),'Contacts and DNS rows in order');


same(false,isset($f['Glue records']),'No staff glue row without records');
$beforeGlue=$active->fresh()->observation;$glueHost='ns1.'.$active->domain;
ObservationRecords::save($active->fresh(),['glue'=>['state'=>'partial','records'=>[$glueHost=>'8.8.8.8']]],new DateTimeImmutable('2026-10-20T15:05:00+00:00'));
same([[$glueHost.' 8.8.8.8'],null,'2026-10-20T15:05:00+00:00'],[$value($active,'Glue records'),$sub($active,'Glue records'),DomainDecisions::for($active->fresh())['Glue records']['asOf']??null],'Staff glue includes host, address and read time');
// Only an independent confirmation needs its own timestamp beside the host.
$hostAt=new DateTimeImmutable('2026-10-21T13:20:00+00:00');
\Paymenter\Extensions\Servers\Domains\Management\Records\GlueRecords::prepared($active->fresh(),['glue'=>['host'=>$glueHost,'ip'=>'8.8.8.8']],$hostAt);
$gluePage=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSee('Glue records')->assertSee($glueHost)->assertSee('8.8.8.8')->html();
$dom=new DOMDocument;@$dom->loadHTML($gluePage);
// The head tags a test domain Test only where it differs from the store: an all-Test store says Test once (Test mode ruling, Dec 17).
$headTest=static function(string $html):int{$doc=new DOMDocument;@$doc->loadHTML($html);return (new DOMXPath($doc))->query('//*[@data-piece="head-title"]/following-sibling::*[contains(@class,"domains-demo-tag--test")]')->length;};
same(1,$headTest($gluePage),'A test domain in a store that is not all Test keeps its Test tag');
app()->instance(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class,new class extends \Paymenter\Extensions\Servers\Domains\Storefront\Storefront { public function __construct() {} public function testMode(): bool|string { return true; } });
same(0,$headTest(Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->html()),'An all-Test store tags no domain head Test');
app()->forgetInstance(\Paymenter\Extensions\Servers\Domains\Storefront\Storefront::class);
$times=(new DOMXPath($dom))->query('//*[@data-piece="row"][starts-with(normalize-space(.),"Glue records")]//time');
same([$hostAt->getTimestamp()],array_map(fn($t)=>strtotime($t->getAttribute('datetime')),iterator_to_array($times)),'Glue keeps the later host confirmation in a localizable time');
// One record projection serves DNS, glue rows, timestamps and drift; lock/privacy retain their own reads.
$glueDnsSetting=App\Models\Server::findOrFail($active->server_id)->settings()->updateOrCreate(['key'=>'domains_dns_tools'],['value'=>'1']);
DB::flushQueryLog();DB::enableQueryLog();DomainDecisions::for($active->fresh());$recordQueries=DB::getQueryLog();DB::disableQueryLog();
$historyQueries=array_filter($recordQueries,fn($row)=>str_contains($row['query'],'domains_operations')&&str_contains($row['query'],'limit 101'));
expect(count($historyQueries)<=3,'Staff record facts reuse one bounded history projection');
ObservationRecords::save($active->fresh(),['dns'=>['state'=>'complete','records'=>[]],'srv'=>['state'=>'complete','records'=>[]]],new DateTimeImmutable('2026-10-20T15:05:00+00:00'));
$read=DomainDecisions::for($active->fresh())['DNS records'];same(['0 records',null,'2026-10-20T15:05:00+00:00'],[$read['value'],$read['sub'],$read['asOf']??null],'No SRV says nothing, and the read time stays a time');
$glueDnsSetting->delete();
$active->fresh()->update(['observation'=>$beforeGlue]);
same([null,'Ask the customer to add them on the domain page'],[$f['Contacts']['value'],$f['Contacts']['sub']],'Unknown contacts say what to do next');
same(today()->addDays(120)->format('M j, Y'),$f['Expires']['value'],'Expires date');
same(['Synthetic registrar','Enom, Test, Orders off'],[$f['Registrar']['value'],$f['Registrar']['sub']],'New accounts start with orders paused');
DB::table('domains_accounts')->where('server_id',$active->server_id)->update(['processing_enabled'=>true]);$f=DomainDecisions::for($active);
same(['Synthetic registrar','Enom, Test'],[$f['Registrar']['value'],$f['Registrar']['sub']],'Registrar account name and registrar sub-line');
same(['Yes','On','Off'],[$f['In registrar account']['value'],$f['Transfer lock']['value'],$f['Registrar auto-renew']['value']],'Synced registrar facts');
same([null,'Fills in by itself within a day'],[$f['Last sync']['value'],$f['Last sync']['sub']],'Never synced is Missing with its cause');
// Core sync cannot populate on-demand DNS inventory; staff needs the record-read action in either state.
$dnsSetting=App\Models\Server::findOrFail($active->server_id)->settings()->updateOrCreate(['key'=>'domains_dns_tools'],['value'=>'1']);
$beforeDns=$active->fresh()->observation;$dnsMissing=[[$value($active,'DNS records'),$sub($active,'DNS records')]];
$coreObservation=$beforeDns;unset($coreObservation['followup']);$active->fresh()->update(['observation'=>$coreObservation]);
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id',$active->server_id)->firstOrFail());
ObservationProjection::save($active->fresh(),new DomainSnapshot($binding,$active->domain,owned:true,
    expiry:new DateEvidence($active->provider_expires_at->format('Y-m-d'),ExpiryPrecision::Date,'synthetic_read'),
    providerAutoRenew:false,privacy:false,locked:true,active:true),TransferStatus::Unknown,new DateTimeImmutable('2026-10-20T15:05:00+00:00'));
$dnsMissing[]=[$value($active,'DNS records'),$sub($active,'DNS records')];
same([['Not read',null],['Not read',null]],$dnsMissing,'Unread on-demand DNS is a plain state, not Missing');
$unread=DomainDecisions::for($active->fresh())['DNS records'];same(null,$unread['tone'],'Unread DNS has no tone');
same('success',DomainNotices::head($active->fresh(),DomainDecisions::status($active->fresh()))['tone'],'A healthy domain stays green with its DNS unread');
Auth::setUser(staffUser([Staff::VIEW,'admin.domains.manage']));same(['Not read','Use Sync now to read them.'],[$value($active,'DNS records'),$sub($active,'DNS records')],'Staff who can sync are told how');Auth::setUser($viewer);
same([null,'Registrar did not return it. Check the domain at the registrar.'],[$value($active,'Nameservers'),$sub($active,'Nameservers')],'Unread core facts keep their own recovery guidance');
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSee('DNS records')->assertSee('Not read');
// Persistent record limits name the condition and a next step that changes it.
foreach ([
    'child_host_limit'=>"Missing: more than 50 child hosts to check. Ask your site admin to remove unused entries from this domain's saved discovery data, registrar nameservers and DNS templates so at most 50 child hosts remain, then use Sync now.",
    'history_limit'=>'Missing: saved record history needs a fresh read. Use Sync now to refresh DNS records.',
] as $reason=>$next) {
    ObservationRecords::hold($active->fresh(),$reason,new DateTimeImmutable('2026-10-20T15:05:00+00:00'));
    same([null,$next],[$value($active,'DNS records'),$sub($active,'DNS records')],'Missing DNS gives effective recovery for '.$reason);
    same($next,DomainDecisions::recordHold($active->fresh()),'Domain notice gives effective recovery for '.$reason);
    Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSee($next);
    $active->fresh()->update(['observation'=>$coreObservation]);
}
// A later core save without nameservers retains the last current snapshot.
$snapshotAt=new DateTimeImmutable('2026-10-20T15:06:00+00:00');
$snapshotNs=['ns-latest.example.net','ns-second.example.net'];
ObservationProjection::save($active->fresh(),new DomainSnapshot($binding,$active->domain,owned:true,providerAutoRenew:false,
    nameservers:\Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence::observed($snapshotNs,'enom_getdns',$snapshotAt)),TransferStatus::Unknown,$snapshotAt);
ObservationProjection::save($active->fresh(),new DomainSnapshot($binding,$active->domain,owned:true,providerAutoRenew:false),TransferStatus::Unknown,$snapshotAt->modify('+1 minute'));
same($snapshotNs,$value($active,'Nameservers'),'Later save preserves the latest snapshot nameservers');
$active->fresh()->update(['observation'=>$beforeDns,'last_synced_at'=>null]);$dnsSetting->delete();
// Privacy is presentation-only: both registrars hide it without changing stored facts.
foreach (['enom','namesilo'] as $registrar) {
    DB::table('domains_domains')->where('id',$active->id)->update(['registrar_key'=>$registrar]);
    Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertDontSee('WHOIS privacy');
}
same('Off',DomainDecisions::for($active->fresh())['WHOIS privacy']['value'],'Hidden privacy remains in local facts');
DB::table('domains_domains')->where('id',$active->id)->update(['registrar_key'=>'enom']);
// Registrar facts and ownership holds belong to the current assignment only.
$factObservation=$active->fresh()->observation;
$stable=DomainDecisions::for($active->fresh());
foreach (['name'=>'other.example.com','generation'=>2,'account_fingerprint'=>str_repeat('f',64),'legacy'=>null,'malformed'=>'invalid'] as $field=>$bad) {
    $saved=$factObservation;
    if ($field==='legacy') { unset($saved['facts']['generation'],$saved['facts']['account_fingerprint']); }
    elseif ($field==='malformed') { $saved['facts']=$bad; }
    else { $saved['facts'][$field]=$bad; }
    $active->fresh()->update(['observation'=>$saved]);$rejected=DomainDecisions::for($active->fresh());
    foreach (['In registrar account','Registrar auto-renew'] as $label) {
        same([null,'Fills in by itself within a day'],[$rejected[$label]['value'],$rejected[$label]['sub']],'Reject registrar facts with '.$field.' for '.$label);
    }
    foreach (['Expires',...DomainDecisions::SECTIONS['Renewal'],...DomainDecisions::SECTIONS['Billing']] as $label) { same($stable[$label]??null,$rejected[$label]??null,'Identity rejection preserves '.$label); }
    same(null,$rejected['Transfer lock']['value'],'Lock retains its existing identity check');
}
$active->fresh()->update(['observation'=>$factObservation]);
ObservationRecords::hold($active->fresh(),'ownership_drift',new DateTimeImmutable('2026-10-18T12:00:00Z'));
same('No',$value($active,'In registrar account'),'Current ownership hold overrides matched owned facts');
$heldFacts=$active->fresh()->observation;
foreach (['name'=>'other.example.com','generation'=>2,'fingerprint'=>str_repeat('f',64)] as $field=>$bad) {
    $saved=$heldFacts;$saved['record_hold']['identity'][$field]=$bad;$active->fresh()->update(['observation'=>$saved]);
    same(['Yes','Off'],[$value($active,'In registrar account'),$value($active,'Registrar auto-renew')],'Stale ownership hold cannot override current facts: '.$field);
}
// With record checks off a read saves ownership but no records, so the hold stays. Only a strictly newer owned read of the same identity answers membership.
require_once __DIR__.'/Support/storefront.php';
$membershipRow=static function(Domain $d):string{
    $rows=storefrontDom(Livewire::actingAs(Auth::user())->test(ViewDomain::class,['record'=>$d->id])->assertSuccessful()->html())->query('//*[@data-piece="row"][starts-with(normalize-space(.),"In registrar account")]');
    same(1,$rows->length,'One rendered membership row');return trim(preg_replace('/\s+/',' ',$rows->item(0)->textContent));};
$holdAt=$heldFacts['record_hold']['at'];$after=(new DateTimeImmutable($holdAt))->modify('+1 second')->format(DATE_ATOM);
foreach (['newer'=>[$after,[],'Yes'],'equal'=>[$holdAt,[],'No'],'stale'=>[(new DateTimeImmutable($holdAt))->modify('-1 second')->format(DATE_ATOM),[],'No'],
    'unreadable time'=>['not-a-time',[],'No'],'foreign'=>[$after,['generation'=>2],'No'],'not owned'=>[$after,['owned'=>false],'No']] as $case=>[$at,$change,$expected]) {
    $saved=$heldFacts;$saved['facts']=[...$saved['facts'],'at'=>$at,...$change];$active->fresh()->update(['observation'=>$saved]);
    same($expected,$value($active,'In registrar account'),'Ownership hold against a '.$case.' ownership read');
    same('In registrar account '.$expected,$membershipRow($active),'Rendered membership against a '.$case.' ownership read');
    same($heldFacts['record_hold'],$active->fresh()->observation['record_hold'],'The display keeps the ownership hold: '.$case);
}
$active->fresh()->update(['observation'=>$factObservation]);
// Nameservers: the stored registrar readback the customer page shows, one per line in order.
$queries=static function(Domain $d):int{DB::enableQueryLog();DB::flushQueryLog();DomainDecisions::for($d);$n=count(DB::getQueryLog());DB::disableQueryLog();return $n;};
$before=$queries($active->fresh());
same([null,'Fills in by itself within a day'],[$f['Nameservers']['value'],$f['Nameservers']['sub']],'No stored nameservers is Missing with its cause');
$storeNs=static function(Domain $d,mixed $servers){$p=$d->fresh()->observation;$p['sections']['nameservers']=['name'=>$d->domain,'generation'=>$d->authority_generation,'account_fingerprint'=>$d->account_fingerprint,'operation_key'=>'ns-read','at'=>'2026-10-20T15:05:00+00:00','facts'=>['nameservers'=>$servers]];$d->fresh()->update(['observation'=>$p]);};
$storeNs($active,['ns1.example.net','ns2.example.net','ns3.example.net']);
same(['ns1.example.net','ns2.example.net','ns3.example.net'],$value($active,'Nameservers'),'Stored nameservers in order');
same(false,DomainDecisions::for($active->fresh())['Nameservers']['demo'],'Ordinary nameservers have no Demo tag');
same($before+1,$queries($active->fresh()),'Nameservers add one query: whether they are ours');
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSeeInOrder(['Nameservers','ns1.example.net','ns2.example.net','ns3.example.net','Transfer lock']);
same('On',panelRowValue(Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->html(),'Transfer lock'),'The lock reads On');
foreach([[],['ns1.example.net',7],['a'=>'ns1.example.net'],'ns1.example.net'] as $bad){$storeNs($active,$bad);same(null,$value($active,'Nameservers'),'Unusable stored nameservers are Missing');}
$storeNs($active,['ns1.example.net','ns2.example.net']);
// Every Missing carries its cause.
same([null,'Service #'.$active->service_id.' not found. Check the Services page.'],[$f['Service']['value'],$f['Service']['sub']],'Deleted service is Missing with its cause');
same([null,'Needs the linked service. Check the Services page.'],[$f['Renewal price']['value'],$f['Renewal price']['sub']],'Renewal price without a service names the cause');
same(['Ada Lovelace','ada@example.test'],[$f['Customer']['value'],$f['Customer']['sub']],'Customer name with email');
same('On',$f['Renewal']['value'],'Renewals on');
expect(!isset($f['Auto-renew']),'Auto-renew and renewal invoices are one row');
same(today()->addDays(120-21)->format('M j, Y'),$f['Next invoice']['value'],'Next invoice from the billing calendar');
expect(!isset($f['Open invoice']),'Open invoice hidden when none');
// An account saved before billing refused due days of 1 and 2: the page opens without the dates, and no invoice is made.
$days=App\Models\Server::findOrFail($active->server_id)->settings()->updateOrCreate(['key'=>'domains_due_days'],['value'=>2,'type'=>'integer']);
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertOk();
same([null,'On',false],[$value($active,'Next invoice'),$value($active,'Renewal'),(bool)preg_match('/\d/',(string)$sub($active,'Renewal'))],'Renewal and next invoice leave the dates out');
$days->delete();
same($f['Next invoice'],DomainDecisions::for($active->fresh())['Next invoice'],'The dates return with days billing takes');
same("The registrar's own auto-renew. Keep it off: Example Hosting renews after the customer pays.",DomainDecisions::help()['Registrar auto-renew'],'Registrar auto-renew help');
// Only a confirmed Off explains how we renew after payment.
$autoRenew=$active->fresh()->observation;
foreach (['off'=>[false,'Off',true],'on'=>[true,'On',false],'unknown'=>[null,null,false]] as $case=>[$seen,$shown,$off]) {
    $saved=$autoRenew;if ($seen===null) { unset($saved['facts']['auto_renew']); } else { $saved['facts']['auto_renew']=$seen; }
    $active->fresh()->update(['observation'=>$saved]);$fact=DomainDecisions::for($active->fresh())['Registrar auto-renew'];
    same($shown,$fact['value'],'Registrar auto-renew reflects the last observed setting: '.$case);
    same($off,$fact['sub']===$f['Registrar auto-renew']['sub'],'Renewal explanation only when seen off: '.$case);
    $page=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id]);
    $off?$page->assertSee($fact['sub']):$page->assertDontSee($f['Registrar auto-renew']['sub']);
}
$active->fresh()->update(['observation'=>$autoRenew]);
DB::table('domains_domains')->where('id',$active->id)->update(['provider_expires_at'=>null]);
same([null,'Fills in by itself within a day',null,'Fills in by itself after the expiry date syncs'],[$value($active,'Expires'),$sub($active,'Expires'),$value($active,'Next invoice'),$sub($active,'Next invoice')],'Active without expiry shows Missing with causes: '.json_encode([$value($active,'Expires'),$sub($active,'Expires'),$value($active,'Next invoice'),$sub($active,'Next invoice')]));
Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable($active->domain)->assertSee('Expiry missing');
same('Under review',DomainDecisions::status($active->fresh())['label'],'Active without expiry is under review');
same('Expiry missing. Check the domain.',DomainDecisions::statusLine(DomainDecisions::status($active->fresh())),'Expiry missing step');
DB::table('domains_domains')->where('id',$active->id)->update(['provider_expires_at'=>today()->addDays(120)->format('Y-m-d')]);
// An inactive domain's renewal timing is not Missing: the rows do not apply.
$pending=DomainDecisions::for($held);
expect(!isset($pending['Next invoice'])&&!isset($pending['Expires']),'Pending transfer hides expiry and next invoice');
same(['Under review','Old registrar needs approval. Check request #'.$held->operations()->sole()->id.'.'],[DomainDecisions::status($held)['label'],DomainDecisions::statusLine(DomainDecisions::status($held))],'Held transfer pill and next step');
$heldDom=storefrontDom(Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$held->id])->assertSee('Old registrar needs approval')->html());
same(1,substr_count($heldDom->evaluate('string(/)'),'Under review')-substr_count($heldDom->evaluate('string(//*[@data-piece="rail"])'),'Under review'),'A held domain says Under review once, in its head; the rail keeps its own events');
same([null,'Customer account not found. Check the Users page.'],[$value($held,'Customer'),$sub($held,'Customer')],'Deleted customer is Missing with its cause');

// Renewal settings.
$policy=$active->renewal_policy;
DB::table('domains_domains')->where('id',$active->id)->update(['renewal_policy'=>encrypt(json_encode([...$policy,'owner_auto_renew'=>false]),false)]);
same(['Off','Turned off by customer'],[$value($active,'Renewal'),$sub($active,'Renewal')],'Owner auto-renew off');
expect(!isset(DomainDecisions::for($active->fresh())['Next invoice']),'No next invoice while auto-renew is off');
DB::table('domains_domains')->where('id',$active->id)->update(['renewal_policy'=>encrypt(json_encode([...$policy,'renewals_stopped'=>true]),false)]);
same(['Off','Stopped by staff'],[$value($active,'Renewal'),$sub($active,'Renewal')],'Staff stop');
DB::table('domains_domains')->where('id',$active->id)->update(['renewal_policy'=>encrypt(json_encode($policy),false)]);

// Page: no internal facts, one notice, breadcrumb uses the name.
$page=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSuccessful()->assertSet('data',null);
$page->assertDontSee('WHOIS privacy')->assertSee('Renewal')->assertSee('Registration')->assertSee('Billing')->assertSee('Ada Lovelace')->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->label())->assertSee('Needs the linked service. Check the Services page.')->assertSeeHtml('data-piece="sheet"');
// The Renewal row holds its own value, not just Renewal text somewhere on the page. Stop and Resume in it: staff-holding-test.
$renewalRow=static function(string $html):array{$doc=new DOMDocument();@$doc->loadHTML('<?xml encoding="UTF-8">'.str_replace('</',' </',$html));$x=new DOMXPath($doc);$t=static fn(DOMNode $n)=>trim(preg_replace('/\s+/',' ',$n->textContent));
    $rows=$x->query('//div[@data-domains-row][.//*[contains(@class,"domains-panel-row-k")][starts-with(normalize-space(.),"Auto-renew")]]');
    if($rows->length!==1){return [$rows->length,'',[]];}
    return [1,'Auto-renew '.$t($x->query('.//*[contains(@class,"domains-panel-row-v")]',$rows->item(0))->item(0)),array_values(array_filter(array_map($t,iterator_to_array($x->query('.//button',$rows->item(0)))),fn(string $b)=>in_array($b,HoldingActions::LABELS,true)))];};
$on=$renewalRow(Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSuccessful()->html());
same([1,[]],[$on[0],$on[2]],'One Renewal row, with no Stop or Resume for a viewer');
same('Auto-renew On '.$sub($active,'Renewal'),$on[1],'The On row shows the renewal payment details');
DB::table('domains_domains')->where('id',$active->id)->update(['renewal_policy'=>encrypt(json_encode([...$policy,'renewals_stopped'=>true]),false)]);
same([1,'Auto-renew Off Stopped by staff',[]],$renewalRow(Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSuccessful()->html()),'The Renewal row says Off, Stopped by staff');
DB::table('domains_domains')->where('id',$active->id)->update(['renewal_policy'=>encrypt(json_encode($policy),false)]);
foreach(['Saved facts','Assignment generation','Observation drift','Follow-up','Data retention','Server #','Domain #','Account spending holds','Preview adoption','Scheduled reads'] as $old){$page->assertDontSee($old);}
same([DomainResource::getUrl('index')=>'Domains','active.example.com'],$page->instance()->getBreadcrumbs(),'Breadcrumb names the domain');
// One head line: no box on the page. The mark keeps its word's tone; each row says what it needs.
$page->assertDontSeeHtml('fi-callout');
same('success',DomainNotices::head($active->fresh(),DomainDecisions::status($active->fresh()))['tone'],'Active over a Missing row stays green');
same(null,DomainNotices::notice($active->fresh()),'A healthy domain has no notice');
$notice=DomainNotices::notice($held);
same(['Transfer sent: old registrar needs approval. Ask the customer to check approval, the domain lock and the auth code with their old registrar.','Check request #'.$held->operations()->sole()->id],[$notice['title'],$notice['action']['label']],'The approval notice says the transfer was sent and gives the fix');
$heldOperation=$held->operations()->sole();$noticeOriginal=$heldOperation->getRawOriginal();
foreach(['register'=>'Registration','transfer'=>'Transfer'] as $action=>$label){
    DB::table('domains_operations')->where('id',$heldOperation->id)->update(['action'=>$action,'state'=>'held','safe_code'=>'enom_test_call_cap']);
    same($label.' not sent: stopped by our test send check.',DomainNotices::notice($held->fresh())['title'],'Held notice preserves brand and ordinary sentence case');
    Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$held->id])->assertSee($label.' not sent: stopped by our test send check.');
}
DB::table('domains_operations')->where('id',$heldOperation->id)->update(['action'=>$noticeOriginal['action'],'state'=>$noticeOriginal['state'],'safe_code'=>$noticeOriginal['safe_code']]);

// The request page head sweeps like the domain head, so it needs the same mark. A Note's step looks like the link its cell is.
$heldRequest=$held->operations()->sole()->id;
Livewire::actingAs($viewer)->test(Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$heldRequest])->assertSeeHtml('data-domains-record="request-'.$heldRequest.'"');
$note=DomainDecisions::note(DomainDecisions::status($held),null)['text'];
same('<span class="domains-link">Check request #'.$heldRequest.'</span>. '.e(rtrim(substr($note,0,-strlen('Check request #'.$heldRequest.'.')))),(string)DomainNotices::noteStep($note,DomainDecisions::status($held)),'A Note leads with its step, which looks like a link');
same('Sync failed. Use Resume sync on the domain.',DomainNotices::noteStep('Sync failed. Use Resume sync on the domain.',DomainDecisions::status($held)),'A Note with no request step stays plain');

// An old sweep failure hiding the old registrar's step is checked on a real transfer: staff-transfer-status-test.php.

// A terminal read refusal stops immediately; transient failures keep their automatic retry.
$work=DB::table('domains_observation_work')->insertGetId(['server_id'=>$active->server_id,'account_fingerprint'=>$active->account_fingerprint,
    'domain_id'=>$active->id,'generation'=>$active->authority_generation,'due_at'=>0,'safe_code'=>'read_unavailable','tries'=>1]);
$staff=staffUser([Staff::VIEW,'admin.domains.operations.resume_observation']);
Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$active->id])
    ->assertSee('The registrar read stopped.')->assertSee('Stopped after 1 attempt.')->assertSee('Resume sync')->assertDontSee('repeated failures');
DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>'read_unavailable','tries'=>5]);
same(['Read stopped','danger',null],[$value($active,'Last sync'),DomainDecisions::for($active->fresh())['Last sync']['tone'],$sub($active,'Last sync')],'Sync failed row');
same('The registrar read stopped.',DomainNotices::notice($active->fresh())['title'],'Sync stopped notice');
DB::table('domains_domains')->where('id',$active->id)->update(['provider_expires_at'=>null]);
same(null,$sub($active,'Expires'),'Missing expiry leaves stopped-read recovery to the page notice');
DB::table('domains_domains')->where('id',$active->id)->update(['provider_expires_at'=>today()->addDays(120)->format('Y-m-d')]);
Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable($active->domain)->assertSee('Sync stopped')->assertSeeHtml('data-domains-record="domain-'.$active->id.'"');
$synced=Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable($active->domain)->instance();
// The Note cell's amber mark: staff must act on it (StatusMark::note).
$noteMark=static function(string $html):array{$dom=new DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$html);$x=new DOMXPath($dom);
    return array_map(fn($n)=>[trim(preg_replace('/\s+/',' ',$n->textContent)),$n->getAttribute('data-domains-tone')],iterator_to_array($x->query('//table//*[contains(concat(" ",@class," ")," domains-note ")]')));};
staffWordsAgree($viewer,$active);
same(State::Active->label(),$synced->getTable()->getColumn('status')->record($synced->getTableRecords()->firstWhere('id',$active->id))->getState(),'A stopped sync keeps the record state');
same('warn',$noteMark(Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable($active->domain)->html())[0][1]??null,'The amber Note asks staff to look');
Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$active->id])->assertSee('The registrar read stopped.')->assertSee('Resume sync')->assertDontSee('Read stopped')->assertSee('Stopped after 5 attempts.')->assertDontSee('Cause: read_unavailable.');
Auth::setUser($staff);$stoppedHead=DomainNotices::head($active->fresh(),DomainDecisions::status($active->fresh()));
same('warning',$stoppedHead['tone'],'Active over a stopped sync turns amber');
expect(str_contains((string)$stoppedHead['step'],'The registrar read stopped. Use Resume sync below.')&&!str_contains((string)$stoppedHead['step'],'data-domains-tone'),'The state is the one mark');
Auth::setUser($viewer);expect(str_contains((string)DomainNotices::head($active->fresh(),DomainDecisions::status($active->fresh()))['step'],'Ask staff who can resume sync.'),'Without the right the step names who can');
// A failed read past its quick retries reads again daily by itself. Staff who can resume but not sync read the customer's reason and, apart
// from it, the next check, on a notice at the top of Registrar records and in the list Note, with no restart step and no second Last sync row.
$retryAt=$timestamp+86400;
DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>'read_failed','tries'=>HoldingReadRetry::LIMIT,'due_at'=>$retryAt]);
same($retryAt,HoldingReadRetry::status($active->fresh())['read_retry_at'],'The exhausted read has a daily retry');
// The reader's saved evidence: the failed family and its safe error, and the streak's start and real count beside the capped tries.
// A retryable family hold is this read_failed work's own attempt, so its saved error shows whatever the hold's code.
$beforeRetry=$active->fresh()->observation;$failingSince=$timestamp-3*86400;
ObservationRecords::hold($active->fresh(),'records_unavailable',new DateTimeImmutable('@'.($timestamp-3600)),'read_exception','dns','LogicException at ObservationReader.php:42');
$p=$active->fresh()->observation;$p['read_retry']=['work_id'=>$work,'credential'=>null,'at'=>gmdate(DATE_ATOM,$timestamp-3600),'auto_resumed'=>false,'since'=>gmdate(DATE_ATOM,$failingSince),'failures'=>7];$active->fresh()->update(['observation'=>$p]);
// What the customer page reads (RecordFamilies::owner).
$shared=static fn()=>Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::read($active->fresh(),app(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now());
$times=static fn(DOMXPath $x,?DOMNode $in)=>array_map(fn($t)=>strtotime($t->getAttribute('datetime')),iterator_to_array($x->query('.//time',$in)));
same('dns',$shared()['failed_family'],'The read names the failed family');
$retryHtml=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$active->id])->assertSuccessful()->assertActionVisible('resume_observation')->assertActionHidden('sync_now')->html();
$retryDom=new DOMDocument;@$retryDom->loadHTML('<?xml encoding="UTF-8">'.$retryHtml);$retryX=new DOMXPath($retryDom);
same(0,$retryX->query('//*[@data-domains-row="notice"][contains(@id,"notice-read")]')->length,'A daily retry holds no page notice');
$readNotice=$retryX->query('//*[@data-domains-row="notice"][contains(@id,"notice-registrar-records")]');
same(1,$readNotice->length,'One notice at the top of Registrar records');
expect(str_contains(preg_replace('/\s+/',' ',$readNotice->item(0)->textContent),$shared()['read_cause']),'The records notice gives the reason the customer reads');
expect(!str_contains($retryDom->saveHTML($readNotice->item(0)),'resume_observation'),'A daily retry has no restart step');
$noticeFacts=static fn(string $kind)=>array_map(fn($n)=>trim($n->textContent),iterator_to_array($retryX->query('.//*[@data-domains-fact="'.$kind.'"]',$readNotice->item(0))));
$noticeTimes=$times($retryX,$readNotice->item(0));
same([$retryAt],array_values(array_intersect($noticeTimes,[$retryAt])),'The notice gives the next check once, as a time');
same([true,['7'],['LogicException','ObservationReader.php:42']],[in_array($failingSince,$noticeTimes,true),$noticeFacts('count'),$noticeFacts('code')],'The notice gives the streak start, its real count and the saved error');
$retryList=static fn()=>Livewire::actingAs($staff)->test(ListDomains::class)->searchTable($active->domain);
$noteReason=static fn()=>($list=$retryList()->instance())->getTable()->getColumn('note')->record($list->getTableRecords()->firstWhere('id',$active->id))->getState();
same($shared()['read_cause'],$noteReason(),'The list Note gives the reason the customer reads');
$listHtml=$retryList()->html();$listDom=new DOMDocument;@$listDom->loadHTML('<?xml encoding="UTF-8">'.$listHtml);$listX=new DOMXPath($listDom);
same([$retryAt],$times($listX,$listX->query('//table//*[contains(concat(" ",@class," ")," domains-note ")]')->item(0)),'The Note cell gives the next check once, as a time');
same('',$noteMark($listHtml)[0][1]??null,'A daily retry needs nothing from staff, so its Note is not amber');
staffWordsAgree($staff,$active);
// DomainRows keys each fact row by its label's hash.
same(0,$retryX->query('//*[@data-domains-row="fact"][contains(@id,"fact_'.md5('Last sync').'")]')->length,'The read notice leaves no second Last sync row');
// A lookup that timed out is its own failure, with the same reason for both readers.
$primary=static function(string $code)use($active,$work,$timestamp,$shared,$noteReason):string{$p=$active->fresh()->observation;unset($p['record_hold']);
    $p['record_failure']=['identity'=>ObservationRecords::identity($active->fresh()),'at'=>gmdate(DATE_ATOM,$timestamp-60),'code'=>$code];$active->fresh()->update(['observation'=>$p]);
    DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>$code]);
    $read=$shared();same([$code,$read['read_cause']],[$read['failure_code'],$noteReason()],'Both readers get one reason for '.$code);return $read['read_cause'];};
expect($primary('read_failed')!==$primary('read_deadline'),'A timeout has its own reason');
// A failed read's saved fixed cause replaces the shared reason on the staff notice, as its one sentence; the reason both readers get stays the same.
$customerReason=$primary('read_failed');$p=$active->fresh()->observation;$p['record_failure']['detail']='reply_code:110';$active->fresh()->update(['observation'=>$p]);
$causeDom=new DOMDocument;@$causeDom->loadHTML('<?xml encoding="UTF-8">'.Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$active->id])->html());
$causeNotice=preg_replace('/\s+/',' ',(new DOMXPath($causeDom))->query('//*[@data-domains-row="notice"][contains(@id,"notice-registrar-records")]')->item(0)?->textContent??'');
same([true,false,$customerReason],[str_contains($causeNotice,(string)HoldingReadRetry::reason('reply_code:110',$active->registrar_key)),str_contains($causeNotice,$customerReason),$shared()['read_cause']],'Staff read the cause in place of the shared reason');
// A known failure's closed code adds nothing to its reason, so staff read the reason alone.
$codeDom=new DOMDocument;@$codeDom->loadHTML('<?xml encoding="UTF-8">'.Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$active->id])->html());$codeX=new DOMXPath($codeDom);
same(0,$codeX->query('//*[@data-domains-row="notice"]//*[@data-domains-fact="code"]')->length,'A read notice shows no closed code');
// The cause replaces only the read's reason: payment text in the same notice and its links stay.
$causeLine=(string)HoldingReadRetry::reason('reply_code:110',$active->registrar_key);
$recordsNotice=static function()use($staff,$active):array{$dom=new DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$active->id])->html());
    $n=(new DOMXPath($dom))->query('//*[@data-domains-row="notice"][contains(@id,"notice-registrar-records")]')->item(0);
    return [trim(preg_replace('/\s+/',' ',$n?->textContent??'')),$n?array_map(fn($a)=>$a->getAttribute('href'),iterator_to_array((new DOMXPath($dom))->query('.//a[@href]',$n))):[]];};
$withCause=$active->fresh()->observation;$withoutCause=$withCause;unset($withoutCause['record_failure']['detail']);
DB::table('domains_obligation_alerts')->insert(['alert_key'=>hash('sha256','cause-late-money'),'domain_id'=>$active->id,'generation'=>$active->authority_generation,'operation_id'=>null,
    'code'=>'acquisition_late_money','first_seen'=>$timestamp,'last_seen'=>$timestamp]);
$active->fresh()->update(['observation'=>$withoutCause]);[$plain,$plainLinks]=$recordsNotice();
$active->fresh()->update(['observation'=>$withCause]);[$explained,$explainedLinks]=$recordsNotice();
expect(str_contains($plain,$customerReason)&&strlen($plain)>strlen($customerReason)+20,'The read notice carries payment text beside the reason');
same([str_replace($customerReason,$causeLine,$plain),$plainLinks],[$explained,$explainedLinks],'The cause replaces only the reason');
DB::table('domains_obligation_alerts')->where('alert_key',hash('sha256','cause-late-money'))->delete();
// An older failure's saved cause never labels a later read that failed for another reason.
$readReason=static fn()=>Paymenter\Extensions\Servers\Domains\Holding\Observation\ReadProjection::failure($active->fresh(),HoldingReadRetry::status($active->fresh()))['read_reason'];
$matched=$readReason();DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>'configuration_unverified']);
$laterPage=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$active->id])->html();
same([$causeLine,null,false,false],[$matched,$readReason(),str_contains(html_entity_decode($laterPage,ENT_QUOTES|ENT_HTML5),$causeLine),str_contains($laterPage,'reply_code')],
    'A later failure with another code shows no older cause, as a sentence or as detail');
// A saved error shows as detail under the failure it was saved with.
$p=$active->fresh()->observation;$p['record_failure']=['code'=>'read_exception','detail'=>'LogicException at ObservationReader.php:42']+$p['record_failure'];$active->fresh()->update(['observation'=>$p]);
DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>'read_exception']);
$errorDom=new DOMDocument;@$errorDom->loadHTML('<?xml encoding="UTF-8">'.Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$active->id])->html());
same(['LogicException','ObservationReader.php:42'],array_map(fn($n)=>trim($n->textContent),iterator_to_array((new DOMXPath($errorDom))->query('//*[@data-domains-row="notice"]//*[@data-domains-fact="code"]'))),'The saved error shows with its own failure');
$active->fresh()->update(['observation'=>$beforeRetry]);
DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>'read_unavailable','tries'=>5,'due_at'=>0]);
// One rule for the request a page names: the one that needs staff, in the head and on the rows alike, and none when nothing does.
Auth::setUser($staff);
$request=static fn(string $key,string $state,string $code,array $more=[])=>$active->operations()->create(['server_id'=>$active->server_id,'registrar_key'=>$active->registrar_key,'account_fingerprint'=>$active->account_fingerprint,
    'service_id'=>$active->service_id,'authority_generation'=>$active->authority_generation,'operation_key'=>$key,'action'=>'contacts','state'=>$state,'safe_code'=>$code,...MoneyFacts::blank(),'cost'=>[],...$more]);
// A queued renewal that has not been sent needs funding, but does not block changes during a stopped read.
$renewal=$request('renewal-funds-ui','queued','registrar_balance_insufficient_or_unknown',['action'=>'renew','term'=>1]);
ObligationAlerts::record($active->fresh(),'renewal_funds',$timestamp,(int)$renewal->id);
$fundsPage=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->html();
$fundsNotice=panelNoticesText($fundsPage);
$fundsCause=DomainDecisions::alertCause('renewal_funds');
$fundsUrl=DomainNotices::requestUrl(['request'=>$renewal->id]);
same([false,true,1,1],[str_contains($fundsNotice,'Changes are on hold'),str_contains($fundsNotice,$fundsCause),
    substr_count(html_entity_decode(strip_tags($fundsPage),ENT_QUOTES),$fundsCause),count(array_keys(panelNoticeLinks($fundsPage),$fundsUrl,true))],
    'A stopped read keeps one renewal funds reason and its request link without claiming a change hold');
DB::table('domains_obligation_alerts')->where('operation_id',$renewal->id)->delete();
DB::table('domains_operations')->where('id',$renewal->id)->delete();
Auth::setUser($staff);
$headOf=static fn(?int $held=null)=>(string)DomainNotices::head($active->fresh(),DomainDecisions::status($active->fresh()),$held)['step'];
$done=$request('done-ui','succeeded','readback_confirmed');
expect(!str_contains($headOf(),'Check request'),'A finished request is no step for staff');
$stuck=$request('stuck-ui','held','management_unconfirmed'); $closed=$request('closed-ui','rejected','management_retired');
ObligationAlerts::record($active->fresh(),'operation_review',$timestamp,(int)$stuck->id);
expect(str_contains($headOf(),'Check request #'.$stuck->id.'<')&&!str_contains($headOf(),'#'.$closed->id),'The head names the request that needs staff, not the newest');
expect(!str_contains((string)$sub($active,'Registrar'),'Check'),'The head names it, so the row does not');
$second=$request('second-ui','held','management_unconfirmed');ObligationAlerts::record($active->fresh(),'operation_review',$timestamp,(int)$second->id);
expect(str_contains($headOf(),'Check request #'.$stuck->id.'<')&&!str_contains((string)$sub($active,'Registrar'),'Check'),'With two held requests the head names one and the row names neither');
same(1,substr_count($headOf(777),'Check request #777'),'The request holding changes comes first');
ObligationAlerts::record($active->fresh(),'below_cost',$timestamp);
// A request to check leads over a cost alert, as in the list Note (journeys-r2 item 10), so the row still leaves it to the head.
expect(str_contains($headOf(),'Check request #'.$stuck->id.'<')&&!str_contains((string)$sub($active,'Registrar'),'Check'),'A request to check leads the head over a cost alert: '.$sub($active,'Registrar'));
Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$active->id])->assertSee('Check request #'.$stuck->id);
// A change the system tries again by itself is no job, on the page or in the next sweep.
$stuck->update(['policy'=>['management'=>['action'=>'contacts']]]);
$tries=array_map(static fn($i)=>new DateTimeImmutable('2026-10-30T00:00:0'.$i.'+00:00'),range(0,4));fixtureManagementDeferrals($stuck,[$tries[0]]);
expect(str_contains($headOf(),'Check request #'.$second->id.'<'),'The next held request is named once the first clears');
DB::table('domains_obligation_alerts')->where('operation_id',$second->id)->delete();
expect(!str_contains($headOf(),'Check request')&&!str_contains((string)$sub($active,'Registrar'),'Check'),'A retry that runs by itself names no request');
$sweep=static fn(array $ops)=>ObligationAlerts::retained(['domain'=>$active->fresh(),'operations'=>collect($ops)],100);
same($sweep([]),$sweep([$stuck->fresh()]),'The sweep raises no alert for it');
fixtureManagementDeferrals($stuck,array_slice($tries,1));
expect(str_contains($headOf(),'Check request #'.$stuck->id.'<'),'When the tries run out the same alert is back');
DB::table('domains_obligation_alerts')->where('domain_id',$active->id)->delete();
fixtureDeleteOperationLedger([$stuck->id]);DB::table('domains_operations')->whereIn('id',[$done->id,$stuck->id,$closed->id,$second->id])->delete();
Auth::setUser($viewer);
// Nothing syncs on a domain that has ended, so a stopped sync is no step and has no button.
ObligationAlerts::record($active->fresh(),'observation_review',$timestamp);
// Saved DNS failure evidence, read at its own time, is history once the domain ends.
$beforeEnded=$active->fresh()->observation;$endedReadAt='2026-10-19T08:17:00+00:00';
ObservationRecords::save($active->fresh(),['glue'=>['state'=>'partial','records'=>[$glueHost=>'8.8.8.8']]],new DateTimeImmutable($endedReadAt));
ObservationRecords::hold($active->fresh(),'call_cap',new DateTimeImmutable('2026-10-19T08:20:00+00:00'),null,'dns');
Auth::setUser($staff); DB::table('domains_domains')->where('id',$active->id)->update(['status'=>'cancelled']);
$ended=DomainNotices::head($active->fresh(),DomainDecisions::status($active->fresh()));
same('gray',$ended['tone'],'An ended domain keeps its own tone');
expect(!str_contains((string)$ended['step'],'Sync'),'An ended domain has no sync step');
expect($value($active,'Last sync')!=='Read stopped','An ended domain does not ask for a resume');
$endedHtml=Livewire::actingAs($staff)->test(ViewDomain::class,['record'=>$active->id])->assertDontSee('Resume sync')->assertDontSee('Stopped until resumed')->assertDontSee('Next read:')->assertDontSee('No read queued.')->assertDontSee('Sync this domain.')->assertSee('Registrar records')->html();
// Retained failure evidence is history even after the domain ends; it never schedules another read.
require_once __DIR__.'/Support/storefront.php';$endedDom=storefrontDom($endedHtml);
$failedLine=$endedDom->query('//p[contains(@class,"domains-hint") and starts-with(normalize-space(.),"Last read failed for")]');
same(['Last read failed for DNS records. Account call limit reached.'],array_map(fn($n)=>trim(preg_replace('/\s+/',' ',$n->textContent)),iterator_to_array($failedLine)),'The ended page keeps the saved failed family and cause');
$readLine=$endedDom->query('//p[contains(@class,"domains-hint") and starts-with(normalize-space(.),"Last read:")]//time');
same([[$endedReadAt,true]],array_map(fn($n)=>[$n->getAttribute('datetime'),trim($n->textContent)!==''],iterator_to_array($readLine)),'The ended page keeps the saved read time, not a later one');
same(null,DomainDecisions::sync($active->fresh()),'The list reads the same');
$active->fresh()->update(['observation'=>$beforeEnded]);
DB::table('domains_domains')->where('id',$active->id)->update(['status'=>'active']);
DB::table('domains_obligation_alerts')->where('domain_id',$active->id)->delete();
Auth::setUser($viewer);
DB::table('domains_observation_work')->where('id',$work)->delete();
foreach(['cancelled','registration_rejected','transfer_rejected'] as $endedStatus){
    $endedDomain=$active->fresh();$endedDomain->status=$endedStatus;
    $ds=\Paymenter\Extensions\Servers\Domains\Presentation\DsState::staff($endedDomain);
    expect(!str_contains((string)$ds['sub'],'Sync this domain.'),'An ended domain without queued reads has no DS sync instruction: '.$endedStatus);
}
foreach(['history_limit'=>'Missing: saved record history needs a fresh read. Use Sync now to refresh DNS records.','ownership_drift'=>'Sync stopped: domain is not in the registrar account.',
    'glue_unavailable'=>null,'records_unavailable'=>null,'unmapped_reason_code'=>null] as $reason=>$title){
    ObservationRecords::hold($active->fresh(),$reason,new DateTimeImmutable('2026-10-18T12:00:00Z'));
    $shown=DomainNotices::notice($active->fresh());
    if ($title!==null) { same($title,$shown['title'],'Directed recovery for '.$reason); }
    else { expect($shown['resume']&&!str_contains($shown['title'],$reason),'Safe recovery for '.$reason); }
    same($reason==='ownership_drift'?'No':'Yes',$value($active,'In registrar account'),'In registrar account follows the hold');
}
$p=$active->fresh()->observation;unset($p['record_hold']);$active->fresh()->update(['observation'=>$p]);
DB::table('domains_domains')->where('id',$active->id)->update(['last_synced_at'=>'2026-10-20 15:05:00']);
same('Oct 20, 2026, 3:05 PM UTC',$value($active,'Last sync'),'Last sync time');
require_once __DIR__.'/Support/accounts.php';
$demo=Domain::create([...fixtureAccount((int)App\Models\Server::max('id')+1,'enom','demo-enom'),'domain'=>'demo-held.test','sld'=>'demo-held','tld'=>'test','user_id'=>$customer->id,'service_id'=>499,
    'status'=>'active','provider_expires_at'=>today()->addDays(200)->format('Y-m-d'),'snapshot'=>['offline_demo'=>true],'observation'=>['facts'=>[]],'renewal_policy'=>[]]);
config(['domains.enom_identity.environment'=>'test']);
same(['Paused','Demo registrar is off while Enom Test mode is on'],[$value($demo,'Last sync'),$sub($demo,'Last sync')],'Demo registrar paused under Enom Test mode');
same('Enom, Test, Orders off',$sub($demo,'Registrar'),'Registrar sub-line says orders paused');
same([null,'Fills in by itself when sync resumes'],[$value($demo,'Registrar auto-renew'),$sub($demo,'Registrar auto-renew')],'Unread registrar facts name the paused sync');
same([null,'Fills in by itself when sync resumes',false],[$value($demo,'Nameservers'),$sub($demo,'Nameservers'),DomainDecisions::for($demo->fresh())['Nameservers']['demo']],'Demo without stored nameservers names the paused sync, with no Demo tag on Missing');
$storeNs($demo,['ns1.demo.test','ns2.demo.test']);
same([['ns1.demo.test','ns2.demo.test'],true],[$value($demo,'Nameservers'),DomainDecisions::for($demo->fresh())['Nameservers']['demo']],'Demo nameservers keep the Demo tag');
config(['domains.enom_identity.environment'=>'live','domains.enom_writes.registration'=>false,'domains.enom_writes.renewal'=>false]);
same(null,$value($demo,'Last sync'),'Demo registrar runs when Enom Test mode is off');
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$demo->id])->assertSee('Demo');
Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable('demo-held.test')->assertCanSeeTableRecords([$demo])->assertSeeHtml('domains-demo-tag');
Livewire::actingAs($viewer)->test(ListDomains::class)->searchTable($active->domain)->assertCanSeeTableRecords([$active])->assertDontSeeHtml('domains-demo-tag');

// Saved data that cannot be decrypted gives one danger notice.
DB::table('domains_domains')->where('id',$long->id)->update(['observation'=>'not-encrypted']);
same(["Can't read saved data. Ask your site admin to check the encryption key.",'danger'],[DomainNotices::notice($long->fresh())['title'],DomainNotices::notice($long->fresh())['tone']],'Encryption failure notice');

// The Registrar row leaves out only what the head says about orders.
foreach([['Not sent: orders paused for this domain',true],['Turn Orders on to send it',false]] as [$said,$kept]){
    same($kept,str_contains(DomainDecisions::besideHead(['Registrar'=>['sub'=>'Enom, Test, Orders off']],$said)['Registrar']['sub'],'Orders off'),'Registrar row beside: '.$said);
}

// History: requests, staff renewal changes and owner auto-renew changes, newest first.
$history=Livewire::actingAs($viewer)->test(RequestsRelationManager::class,['ownerRecord'=>$active->fresh(),'pageClass'=>ViewDomain::class]);
$history->assertSee('Search changes')->assertSee('Request #'.$active->operations()->sole()->id)->assertSee('Transfer')->assertSee('Completed')->assertSee('System')->assertDontSee('827.43');
DB::table('domains_domains')->where('id',$active->id)->update(['renewal_policy'=>encrypt(json_encode([...$policy,'staff_holdings'=>[['at'=>'2026-10-21T09:30:00Z','actor_id'=>$viewer->id,'action'=>'stop','reason'=>'Customer asked by phone']]]),false)]);
DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Audit\Audit::append($active->id,'owner_auto_renew',['actor_id'=>$customer->id,
    'before_revision'=>'on','after_revision'=>'off','data'=>['enabled'=>false],'at'=>new DateTimeImmutable('2026-10-22T08:00:00Z')],null,'domain',(int)$customer->id));
$history=Livewire::actingAs($viewer)->test(RequestsRelationManager::class,['ownerRecord'=>$active->fresh(),'pageClass'=>ViewDomain::class]);
$history->assertSeeInOrder(['Oct 22, 2026, 8:00 AM UTC','Auto-renew turned off','Ada Lovelace','Oct 21, 2026, 9:30 AM UTC','Auto-renew turned off','Customer asked by phone','Synthetic Staff']);
DB::table('domains_operations')->where('domain_id',$demo->id)->delete();
Livewire::actingAs($viewer)->test(RequestsRelationManager::class,['ownerRecord'=>$demo,'pageClass'=>ViewDomain::class])->assertSee('No history yet');

// Action copy.
same('Closes the unpaid order and releases the domain name.',AcquisitionActions::DESCRIPTION,'Cancel order description');
same("Stops new renewal invoices. Invoices already sent stay payable, and renewal requests already created may still run.",HoldingActions::description('stop'),'Stop renewal description');
same('Restarts renewal invoices and removes any pending service cancellation.',HoldingActions::description('resume'),'Resume renewal description');
same(['stop'=>'Turn off','resume'=>'Turn on'],HoldingActions::LABELS,'Renewal action labels match the customer row');

// List: Status, Expires, Auto-renew and Registrar columns; Status filter uses the staff statuses.
$list=Livewire::actingAs($viewer)->test(ListDomains::class)->assertCanSeeTableRecords([$held,$active,$long]);
$list->assertTableColumnExists('auto_renew')->assertSee('Under review')->assertSee('Old registrar needs approval')->assertSee('Active')->assertSee('Ada Lovelace')->assertSee('Synthetic registrar');
foreach(['Unconfirmed','See Registrar requests','Payment review','Customer #','Sync failed'] as $old){$list->assertDontSee($old);}
$filter=static function($page,string $name,mixed $value){$page->filterTable($name,$value);return $page->set('tableDeferredFilters',$page->get('tableFilters'))->call('applyTableFilters');};
$filter(Livewire::actingAs($viewer)->test(ListDomains::class),'status',['under_review'])->assertCanSeeTableRecords([$held,$long])->assertCanNotSeeTableRecords([$active]);
$filter(Livewire::actingAs($viewer)->test(ListDomains::class),'status',['active'])->assertCanSeeTableRecords([$active])->assertCanNotSeeTableRecords([$held,$long]);
same(array_keys(Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus::SET),array_keys(DomainResource::statusOptions()),'The status filter uses the shared states');
// Import shows only when it can finish: switched on, and the role holds every permission the import needs.
$full=[Staff::VIEW,Staff::ADOPT_PREVIEW,Staff::ADOPT,'admin.domains.manage','admin.services.update'];$importer=staffUser($full);
config(['domains.adoption.enabled'=>false]);
Livewire::actingAs($importer)->test(ListDomains::class)->assertActionHidden('adopt');
config(['domains.adoption.enabled'=>true]);
foreach(array_slice($full,1) as $missing){Livewire::actingAs(staffUser(array_values(array_diff($full,[$missing]))))->test(ListDomains::class)->assertActionHidden('adopt');}
Livewire::actingAs($importer)->test(ListDomains::class)->assertActionVisible('adopt')->assertActionHasLabel('adopt','Import domain');
config(['domains.adoption.enabled'=>false]);

// Real database dispatch/reservation is needed: Bus::fake cannot prove unique-lock admission for two staff.
$syncQueue=config('queue');$syncCache=config('cache.default');$secondSyncStaff=staffUser($full);$reservedSync=null;$syncJob=null;
config(['queue.default'=>'database','queue.connections.database.driver'=>'database','queue.connections.database.retry_after'=>900,'queue.connections.database.queue'=>'domains-sync-r3']);
$syncConnection=app('queue')->connection('database');
try {
    $localCacheSync=Livewire::actingAs($importer)->test(ViewDomain::class,['record'=>$active->id])->callAction('sync_now');
    same(0,$syncConnection->size(),'Local cache refuses Sync now before dispatch');
    $localCacheSync->assertNotified('Sync now needs a shared cache to prevent duplicate reads. Ask your site admin to configure Redis, database or Memcached cache, then try again.');
    \Illuminate\Support\Facades\Schema::create('cache',static function($t):void {$t->string('key')->primary();$t->mediumText('value');$t->integer('expiration');});
    \Illuminate\Support\Facades\Schema::create('cache_locks',static function($t):void {$t->string('key')->primary();$t->string('owner');$t->integer('expiration');});
    config(['cache.default'=>'database']);app()->forgetInstance('cache.store');
    Livewire::actingAs($importer)->test(ViewDomain::class,['record'=>$active->id])->callAction('sync_now')->assertHasNoActionErrors()->assertNotified('Sync queued');
    $reservedSync=$syncConnection->pop();expect($reservedSync!==null,'Staff A has a real reserved sync job');
    $syncJob=unserialize($reservedSync->payload()['data']['command']);
    same([$importer->id,$active->id,$active->authority_generation,$active->account_fingerprint],[$syncJob->actor,$syncJob->domain,$syncJob->generation,$syncJob->fingerprint],'Queued sync binds actor and current holding');
    Livewire::actingAs($secondSyncStaff)->test(ViewDomain::class,['record'=>$active->id])->assertActionDisabled('sync_now')->assertSee('Sync in progress')->callAction('sync_now')->assertHasNoActionErrors();
    $syncNotices=new \Filament\Notifications\Livewire\Notifications;$syncNotices->mount();
    $syncTitles=$syncNotices->notifications->map(fn($notice)=>$notice->getTitle())->values()->all();
    expect(!in_array('Sync queued',$syncTitles,true),'Second staff is not promised a silently dropped sync');
    same([],$syncTitles,'The disabled button and progress line do not promise another queued sync');
    same(1,$syncConnection->size(),'Two staff clicks retain one holding read, including its reservation');
    config(['queue.default'=>'sync','queue.connections.sync.driver'=>'sync']);
    Livewire::actingAs($importer)->test(ViewDomain::class,['record'=>$active->id])->assertActionDisabled('sync_now');
    try{\Paymenter\Extensions\Servers\Domains\Jobs\SyncDomainRecords::enqueue((int)$importer->id,$active->fresh());throw new LogicException('Inline queue must be refused');}
    catch(DomainException $error){same(\Paymenter\Extensions\Servers\Domains\Jobs\SyncDomainRecords::WORKER,$error->getMessage(),'The writer refuses inline queue configuration');}
    same(1,$syncConnection->size(),'Sync queue refusal never falls back to inline reads');
} finally {
    if ($reservedSync) { $reservedSync->delete(); }
    if ($syncJob) { app(\Illuminate\Bus\UniqueLock::class)->release($syncJob); }
    config(['queue'=>$syncQueue,'cache.default'=>$syncCache]);app()->forgetInstance('cache.store');
}

// Open alerts: every recorded kind shows on the row it concerns with its cause. A row is Missing only when its own value is absent.
$moneyAlerts=['refund_repair'=>'Service','funds_wait_review'=>'Registrar','renewal_funds'=>'Registrar'];
foreach($moneyAlerts as $code=>$row){
    ObligationAlerts::record($active->fresh(),$code,$timestamp);
    expect(str_contains((string)$sub($active,$row),DomainDecisions::alertCause($code)),$code.' appears under '.$row);
}
$moneyPage=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id]);
foreach($moneyAlerts as $code=>$row){$moneyPage->assertSee(DomainDecisions::alertCause($code));}
DB::table('domains_obligation_alerts')->where('domain_id',$active->id)->whereIn('code',array_keys($moneyAlerts))->update(['resolved_at'=>$timestamp]);
same(['acquisition_late_money'],array_values(array_diff(array_keys(ObligationAlerts::LABELS),array_keys(DomainDecisions::ALERTS))),'Every alert kind has a row; late payment shows in the status and notice');
ObligationAlerts::record($active->fresh(),'native_identity_missing',$timestamp);
same([null,'Service #'.$active->service_id." not found. Check the Services page. Customer, order or service missing. The name stays reserved. Don't restore records by hand.",'danger'],[$value($active,'Service'),$sub($active,'Service'),DomainDecisions::for($active->fresh())['Service']['tone']],'Missing records alert on the Service row');
ObligationAlerts::record($active->fresh(),'missing_obligation',$timestamp);
same([today()->addDays(120-21)->format('M j, Y'),'Renewal invoice missing. Check billing before expiry.','danger'],[$value($active,'Next invoice'),$sub($active,'Next invoice'),DomainDecisions::for($active->fresh())['Next invoice']['tone']],'A Next invoice date stays, with the missing invoice below in danger');
ObligationAlerts::record($active->fresh(),'renewal_unpaid',$timestamp);
same(['On','warning'],[$value($active,'Renewal'),DomainDecisions::for($active->fresh())['Renewal']['tone']],'Review alerts keep the value');
expect(str_ends_with((string)$sub($active,'Renewal'),DomainDecisions::alertCause('renewal_unpaid')),'Review alerts add the cause to the line');
ObligationAlerts::record($active->fresh(),'observation_review',$timestamp);
same(['Oct 20, 2026, 3:05 PM UTC',null],[$value($active,'Last sync'),$sub($active,'Last sync')],'A sync that is not stopped has nothing to resume');
$work=DB::table('domains_observation_work')->insertGetId(['server_id'=>$active->server_id,'account_fingerprint'=>$active->account_fingerprint,
    'domain_id'=>$active->id,'generation'=>$active->authority_generation,'due_at'=>0,'safe_code'=>'read_unavailable','tries'=>1]);
same(null,$sub($active,'Last sync'),'The stopped row leaves the cause to the page notice');
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSee('The registrar read stopped.')->assertSee('Ask staff who can resume sync.')->assertDontSee('Read stopped');
DB::table('domains_observation_work')->where('id',$work)->delete();
Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSeeInOrder(['Service',\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->label(),'Customer, order or service missing'])->assertSee('Unpaid renewal invoice cancelled');
// held requests and unreadable data need staff even without saved alert rows.
$filter(Livewire::actingAs($viewer)->test(ListDomains::class),'alerts',true)->assertCanSeeTableRecords([$active,$held,$long])->assertCanNotSeeTableRecords([$demo]);
DB::table('domains_obligation_alerts')->update(['resolved_at'=>$timestamp]);
same(['Service #'.$active->service_id.' not found. Check the Services page.','On'],[$sub($active,'Service'),$value($active,'Renewal')],'Resolved alerts leave the rows');
expect(!str_contains((string)$sub($active,'Renewal'),DomainDecisions::alertCause('renewal_unpaid')),'A resolved alert leaves the Renewal line');

// Before any read, staff see a neutral Not read. A late read shows Missing that fills in by itself (gray) under "Registrar
// records are out of date"; a failed read shows a calm Missing under "Registrar read failed". The notice gives the cause once.
$unreadDomain=Domain::create(['server_id'=>$active->server_id,'registrar_key'=>$active->registrar_key,'account_fingerprint'=>$active->account_fingerprint,
    'user_id'=>$customer->id,'service_id'=>99992,'domain'=>'unread-ui.example.com','sld'=>'unread-ui','tld'=>'example.com','status'=>'active']);
$nameservers=static function()use($viewer,$unreadDomain):array{
    $html=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$unreadDomain->id])->html();
    $row=preg_match('/>\s*Nameservers\s*</',$html,$at,PREG_OFFSET_CAPTURE)?substr($html,$at[0][1],2500):'';
    preg_match('/Not read yet|Couldn&#039;t read|Couldn\'t read/',$row,$m);
    return [isset($m[0])?html_entity_decode($m[0],ENT_QUOTES):null,str_contains($row,'data-domains-tone="err"'),str_contains(strip_tags($html),State::Failed->label()),str_contains(strip_tags($html),State::OutOfDate->label()),$row];
};
[$state,$red,$failedTitle,$lateTitle,$row]=$nameservers();
expect([$state,$red,$failedTitle,$lateTitle]===['Not read yet',false,false,false],'Before any read, Nameservers is a neutral Not read with no read notice: '.json_encode([$state,$red,$failedTitle,$lateTitle]).' '.preg_replace('/\s+/',' ',$row));
$unreadWork=DB::table('domains_observation_work')->insertGetId(['server_id'=>$unreadDomain->server_id,'account_fingerprint'=>$unreadDomain->account_fingerprint,
    'domain_id'=>$unreadDomain->id,'generation'=>$unreadDomain->authority_generation,'due_at'=>$timestamp - 3600,'safe_code'=>null,'tries'=>0]);
[$state,$red,$failedTitle,$lateTitle,$row]=$nameservers();
expect([$state,$red,$failedTitle,$lateTitle]===['Not read yet',false,false,true],'A late read leaves Nameservers Not read yet under Registrar records are out of date: '.json_encode([$state,$red,$failedTitle,$lateTitle]).' '.preg_replace('/\s+/',' ',$row));
// A failed read still in its quick retries waits on the registrar: Checking, with its next check, not red Failed. Red returns once the tries run out.
DB::table('domains_observation_work')->where('id',$unreadWork)->update(['safe_code'=>'read_failed','tries'=>1,'due_at'=>$timestamp + 3600]);
[$state,$red,$failedTitle,$lateTitle,$row]=$nameservers();
expect([$state,$red,$failedTitle,$lateTitle]===["Couldn't read",true,false,false],'A retrying read leaves Nameservers Couldn\'t read under a notice that is not Failed: '.json_encode([$state,$red,$failedTitle,$lateTitle]).' '.preg_replace('/\s+/',' ',$row));
$quickDom=new DOMDocument;@$quickDom->loadHTML('<?xml encoding="UTF-8">'.Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$unreadDomain->id])->html());$quickX=new DOMXPath($quickDom);
$quickNotice=$quickX->query('//*[@data-domains-row="notice"][contains(@id,"notice-registrar-records")]')->item(0);
same([State::Checking,true],[Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies::read($unreadDomain->fresh(),app(Clock::class)->now())['notice'],$quickNotice!==null&&in_array($timestamp+3600,$times($quickX,$quickNotice),true)],
    'A retrying read is Checking, with its next check on the Registrar records notice');
DB::table('domains_observation_work')->where('id',$unreadWork)->update(['tries'=>HoldingReadRetry::LIMIT]);
same(true,$nameservers()[2],'A read past its quick retries is Failed');

echo "Staff domain page and list passed.\n";$nativeSuccessful=true;
