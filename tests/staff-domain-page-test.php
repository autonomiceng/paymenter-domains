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
use Paymenter\Extensions\Servers\Domains\Presentation\{Missing, State};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{AcquisitionActions, DomainEditActions, HoldingActions};
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainNotices, StaffDomainSync};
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

Illuminate\Support\Facades\Route::get('/admin/registrar-account/{account}',fn()=>'')->name('filament.admin.pages.registrar-account'); app('router')->getRoutes()->refreshNameLookups();
// The page opens for a viewer with the customer it belongs to, and a held transfer reads Under review in its head.
$page=Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$active->id])->assertSuccessful()->assertSet('data',null);
$page->assertSee('Ada Lovelace');
same('under_review',domainPage(Livewire::actingAs($viewer)->test(ViewDomain::class,['record'=>$held->id])->html())['status']['state'],'A held domain says so in its head');
// The list shows every domain, and its Status filter uses the staff statuses.
$list=Livewire::actingAs($viewer)->test(ListDomains::class)->assertCanSeeTableRecords([$held,$active,$long]);
$filter=static function($page,string $name,mixed $value){$page->filterTable($name,$value);return $page->set('tableDeferredFilters',$page->get('tableFilters'))->call('applyTableFilters');};
$filter(Livewire::actingAs($viewer)->test(ListDomains::class),'status',['under_review'])->assertCanSeeTableRecords([$held])->assertCanNotSeeTableRecords([$active]);
$filter(Livewire::actingAs($viewer)->test(ListDomains::class),'status',['active'])->assertCanSeeTableRecords([$active])->assertCanNotSeeTableRecords([$held]);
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
same(['acquisition_late_money'],array_values(array_diff(array_keys(ObligationAlerts::LABELS),array_keys(DomainDecisions::ALERTS))),'Every alert kind has a row; late payment shows in the status and notice');
// Domains with an open alert or a held request are the ones the Open alerts filter lists.
$filter(Livewire::actingAs($viewer)->test(ListDomains::class),'alerts',true)->assertCanSeeTableRecords([$active,$held]);
DB::table('domains_obligation_alerts')->update(['resolved_at'=>$timestamp]);
// Registrar facts from a former assignment are not shown.
$factObservation=$active->fresh()->observation;$saved=$factObservation;$saved['facts']['generation']=2;$active->fresh()->update(['observation'=>$saved]);
$rejected=DomainDecisions::for($active->fresh());
foreach(['In registrar account','Registrar auto-renew'] as $label){same([null,'Fills in by itself within a day'],[$rejected[$label]['value'],$rejected[$label]['sub']],'Facts from a former assignment are rejected for '.$label);}
same(null,$rejected['Transfer lock']['value'],'A transfer lock from a former assignment is rejected');
$active->fresh()->update(['observation'=>$factObservation]);
// A later core save without nameservers keeps the last confirmed ones.
$core=$active->fresh()->observation;unset($core['followup']);$active->fresh()->update(['observation'=>$core]);
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding(Account::where('server_id',$active->server_id)->firstOrFail());
$snapshotAt=new DateTimeImmutable('2026-10-20T15:06:00+00:00');$snapshotNs=['ns-latest.example.net','ns-second.example.net'];
ObservationProjection::save($active->fresh(),new DomainSnapshot($binding,$active->domain,owned:true,providerAutoRenew:false,
    nameservers:\Paymenter\Extensions\Servers\Domains\Data\NameserverEvidence::observed($snapshotNs,'enom_getdns',$snapshotAt)),TransferStatus::Unknown,$snapshotAt);
ObservationProjection::save($active->fresh(),new DomainSnapshot($binding,$active->domain,owned:true,providerAutoRenew:false),TransferStatus::Unknown,$snapshotAt->modify('+1 minute'));
same($snapshotNs,$value($active,'Nameservers'),'A later save without nameservers keeps the last confirmed ones');

echo "Staff domain page and list passed.\n";$nativeSuccessful=true;
