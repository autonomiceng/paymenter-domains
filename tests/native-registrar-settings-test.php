<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic identities and readers only.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/installed.php';
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/FakeRegistrar.php';
require __DIR__.'/Support/commerce-database.php';
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{DomainSettings,RegistrarAccount,RegistrarSetup,RegistrarBalances as BalancesPage};
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{NativeServerGuard, Runtime};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, BalanceReads, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Data\{Environment,Money};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{
    AccountChecklist, RegistrarFacts, StaffSettingsReview as Review,
};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;

// Reuse the installed schema before any fixture rows or the settings clock are changed.
Runtime::register();
InstalledCommerceFixture::prepare()->consume();
[$bindings,$clock,$io,$staff,,$nativeOnly]=nativeSettingsFixture();
$first=Server::findOrFail(DB::table('extensions')->insertGetId(['name'=>'Native first registrar','type'=>'server','extension'=>'Domains','enabled'=>true]));
$second=Server::findOrFail(DB::table('extensions')->insertGetId(['name'=>'Native second registrar','type'=>'server','extension'=>'Domains','enabled'=>true]));
// Register the owned pages after the fresh server exists, as native discovery does on its next boot.
$panel=Filament\Facades\Filament::getCurrentPanel();$panel->pages([DomainSettings::class,RegistrarSetup::class,RegistrarAccount::class,BalancesPage::class]);
Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($panel->getPath())->group(function()use($panel):void {DomainSettings::registerRoutes($panel);RegistrarSetup::registerRoutes($panel);RegistrarAccount::registerRoutes($panel);BalancesPage::registerRoutes($panel);});
app('router')->getRoutes()->refreshNameLookups();
$writer=new StaffSettingsWrites($bindings,true);app()->instance(StaffSettingsWrites::class,$writer);
$processingAction=static fn(Server $s)=>setupAction('processing',$s->id);
$unconfigured=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$first->id])->assertActionDoesNotExist($processingAction($first))->assertDontSee('Resume orders');
$configure=static function(Server $s,string $registrar,string $secret)use($staff):void {
    $name=setupAction('configure',$s->id);
    $page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$s->id])->mountAction($name)->assertActionMounted($name);
    // Every saved credential here starts PRIVATE-; Edit API credentials opens empty, in its HTML and its form data.
    expect(!str_contains(($page->effects['partials']['action-modals.0']??'').json_encode($page->get('mountedActions.0.data')),'PRIVATE-'),'Edit API credentials never carries the stored credential');
    $data=['registrar'=>$registrar,'environment'=>'test','reason'=>'Verify the original synthetic account',...($registrar==='enom'?['uid'=>'synthetic-enom','token'=>$secret]:['api_key'=>$secret])];
    $page->setActionData($data)->callMountedAction()->assertHasNoActionErrors()->assertNotified('Saved');
};
$lateKeys=static fn()=>array_keys(\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry::lateRenewals());
same([],$lateKeys(),'No late renewal names before an account is connected');
$configure($first,'enom','PRIVATE-ORIGINAL-ENOM');
same(['enom'],$lateKeys(),'Only the first connected registrar is listed');
$configure($second,'namesilo','PRIVATE-ORIGINAL-NAMESILO');
same(['enom','namesilo'],$lateKeys(),'Both connected registrars are listed');
foreach([$first,$second] as $server){
    $a=Account::where('server_id',$server->id)->sole();$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($a);
    same(false,$a->processing_enabled,'Owned verified configuration starts paused');
    $work=json_decode(DB::table('domains_accounts')->where('server_id',$server->id)->value('offer_work')??'{}',true,flags:JSON_THROW_ON_ERROR);
    same($clock->now()->getTimestamp(),$work['feed_due']??null,'Verified account save queues its first background price read');
    Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertActionEnabled($processingAction($server));
    $bindings->setProcessing($server->id,true,static fn()=>null);
    BalanceReads::record($binding,new Money('42.17','USD'),$clock->now(),'manual');
    expect($bindings->configurationAvailable($server->id),'Local configuration validated without constructing reader');
    same('$42.17',RegistrarBalances::facts($a,$clock->now())['balance'],'Valid original account displays own cached amount');
    $secret=$server->id===$first->id?'PRIVATE-ORIGINAL-ENOM':'PRIVATE-ORIGINAL-NAMESILO';
    $setting=$server->settings()->where('key','domains_credentials')->sole();
    $setting->value=json_encode($a->registrar_key==='enom'?['uid'=>'other-account','token'=>'PRIVATE-WRONG-ENOM']:['api_key'=>'PRIVATE-WRONG-NAMESILO']);$setting->save();
    $readerCalls=$io->readers;
    serverSettingsReject(fn()=>$bindings->requireProcessing($binding));serverSettingsReject(fn()=>$bindings->reader($server->id));
    DB::transaction(function()use($bindings,$server,$a):void {serverSettingsReject(fn()=>$bindings->requireProcessingLocked(Server::whereKey($server->id)->lockForUpdate()->sole(),$a->fresh()));});
    same($readerCalls,$io->readers,'Changed credentials refuse before reader or spending transport composition');
    $facts=RegistrarBalances::facts($a,$clock->now());same(null,$facts['balance'],'Wrong account never displays original account balance');same("Couldn't load the account's settings. Use Edit API credentials.",$facts['cause'],'Changed credentials give safe balance status');
    same('42.17',fixtureBalance((int) $server->id)->amount,'Held display retains original balance history');
    $pause=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertActionEnabled($processingAction($server));
    DB::table('domains_accounts')->where('id',$a->id)->update(['processing_enabled'=>false]);
    $disabled=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertActionDoesNotExist($processingAction($server))->assertSee('Fix the API connection first.');
    DB::table('domains_accounts')->where('id',$a->id)->update(['processing_enabled'=>true]);
    same(['label'=>'Connection failed','tone'=>'danger','reason'=>'Could not load account settings'],RegistrarFacts::status($server->fresh(),$a->fresh()),'Hold covers credential and digest settings');
    // The account shows Connection failed with its cause; Balance reads Couldn't read with the same cause and Add funds stays available.
    Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertSee('Connection failed')->assertSee('Could not load account settings')->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->label())
        ->assertSee('Add funds')->assertSeeHtml(RegistrarBalances::fundsUrl($a->registrar_key,'test'))->assertDontSee('PRIVATE-WRONG');
    $balanceState=(array)fixtureBalance((int) $server->id);
    try{Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->call('checkBalance')
        ->assertNotified(\Filament\Notifications\Notification::make()->title("Couldn't check balance")
            ->body('Check the account settings in the System checks.')->danger());}
    finally{fixtureBalance((int)$server->id,$balanceState);}
    Livewire::actingAs($staff)->test(RegistrarSetup::class)->assertSee('Connection failed')->assertSeeHtml(RegistrarBalances::fundsUrl($a->registrar_key,'test'))->assertDontSee('PRIVATE-WRONG');
    // A positively verified different account still cannot repurpose the retained binding.
    serverSettingsReject(fn()=>$bindings->configure($server->id,$a->registrar_key,Environment::Test,$a->registrar_key==='enom'?['uid'=>'other-account','token'=>'PRIVATE-WRONG-ROTATION']:['api_key'=>'PRIVATE-WRONG-ROTATION']));
    same($binding->fingerprint,$a->fresh()->account_fingerprint,'Failed rotation retains B1 fingerprint key');
    $configure($server,$a->registrar_key,'PRIVATE-ROTATED-'.$a->registrar_key);
    same($binding->fingerprint,$a->fresh()->account_fingerprint,'Verified same-account rotation retains B1 fingerprint key');
    same(true,$a->fresh()->processing_enabled,'A new key for the same account leaves Orders as staff left it');
    same('$42.17',RegistrarBalances::facts($a,$clock->now())['balance'],'Same verified account can display its retained amount again');
    $digest=$server->settings()->where('key','domains_verified_credentials')->sole();$savedDigest=$digest->value;$digest->update(['value'=>str_repeat('f',64)]);
    serverSettingsReject(fn()=>$bindings->reader($server->id));same(null,RegistrarBalances::facts($a,$clock->now())['balance'],'Digest-only changes also hide the balance');$digest->update(['value'=>$savedDigest]);
    $bindings->setProcessing($server->id,true,static fn()=>null);$server->refresh()->update(['enabled'=>false]);
    same(false,$a->fresh()->processing_enabled,'Native disable pauses the retained account');
    same(['label'=>'Not connected','tone'=>'gray','reason'=>'Off in Paymenter'],RegistrarFacts::status($server->fresh(),$a->fresh()),'Disabled-server status names its cause');same(null,RegistrarBalances::facts($a,$clock->now())['balance'],'Disabled account hides balance');
    serverSettingsReject(fn()=>$bindings->reader($server->id));$server->refresh()->update(['enabled'=>true]);same(false,$a->fresh()->processing_enabled,'Re-enable does not resume spending');
    $owned=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertSuccessful()->assertSee('System checks')->assertSee('Balance');
    // A link that promises a switch lands on it: the row has its anchor, and only the one asked for is marked.
    expect(str_contains($owned->html(),'id="switch-orders"')&&!str_contains($owned->html(),'domains-row-target'),'The Orders row has its anchor and no mark unasked');
    $marked=static fn(string $switch)=>substr_count(Livewire::actingAs($staff)->withQueryParams(['switch'=>$switch])->test(RegistrarAccount::class,['account'=>$server->id])->html(),'domains-row-target');
    same([1,0],[$marked('orders'),$marked('nothing')],'Only a known switch is marked');
    foreach([$secret,'PRIVATE-ROTATED-'.$a->registrar_key,$savedDigest,$a->account_fingerprint] as $private){expect(!str_contains($owned->html(),$private),'Owned setup excludes saved credentials, HMAC and fingerprints');}
    $audit=Review::historyRows($server->fresh());expect(count($audit)>=2,'Configuration and rotation retain audited review outcomes');
    foreach(['PRIVATE-ORIGINAL','PRIVATE-ROTATED','PRIVATE-WRONG','domains_credentials',$savedDigest] as $private){expect(!str_contains(json_encode($audit),$private),'Retained owned audit excludes credentials and verification digest');}
    $history=json_encode(TldFacts::history($server->id));
    foreach(['PRIVATE-ORIGINAL','PRIVATE-ROTATED','PRIVATE-WRONG',$savedDigest,$a->account_fingerprint] as $private){expect(!str_contains($history,$private),'Owned history projection excludes secrets, digest and account fingerprint');}
}
// Local site holds have different recovery from credential edits and never construct a reader.
$live=Server::create(['type'=>'server','extension'=>'Domains','name'=>'Live site qualification','enabled'=>true]);
$liveBinding=$bindings->configure($live->id,'namesilo',Environment::Live,['api_key'=>'PRIVATE-SITE-LIVE']);
$liveAccount=Account::where('server_id',$live->id)->sole();BalanceReads::record($liveBinding,new Money('77.00','USD'),$clock->now(),'manual');
$savedUrl=config('app.url');config(['app.url'=>'https://native-settings.example.invalid']);
same('site_unbound',$bindings->configurationStatus($live->id),'Unbound live site is distinct from changed credentials');
same(['label'=>'Connection failed','tone'=>'danger','reason'=>'Site address not approved for live mode'],RegistrarFacts::status($live->fresh(),$liveAccount->fresh()),'Unbound-site status names its cause');
same(null,RegistrarBalances::facts($liveAccount,$clock->now())['balance'],'Unbound live site hides cached amount');
$bindings->confirmLiveSite($live->id,'https://native-settings.example.invalid');
same('$77.00',RegistrarBalances::facts($liveAccount,$clock->now())['balance'],'Explicit site binding permits same-account cached display');
config(['app.url'=>'https://moved-native-settings.example.invalid']);
same('site_mismatch',$bindings->configurationStatus($live->id),'Changed application URL holds live configuration');
same(['label'=>'Connection failed','tone'=>'danger','reason'=>'Site address changed'],RegistrarFacts::status($live->fresh(),$liveAccount->fresh()),'Site mismatch names the site, not credentials');
same(null,RegistrarBalances::facts($liveAccount,$clock->now())['balance'],'Wrong live site hides cached amount');
config(['app.url'=>'http://native-settings.example.invalid']);same('site_invalid',$bindings->configurationStatus($live->id),'Invalid live URL has distinct recovery');
config(['app.url'=>'https://native-settings.example.invalid']);
// Copying another server's matching credential/digest pair cannot reuse its HMAC binding.
$destination=$second->fresh();$saved=[];
foreach(['domains_credentials','domains_verified_credentials'] as $key){$s=$destination->settings()->where('key',$key)->sole();$saved[$key]=$s->value;$s->update(['value'=>$live->settings()->where('key',$key)->sole()->value]);}
serverSettingsReject(fn()=>$bindings->reader($destination->id));
same(null,RegistrarBalances::facts(Account::where('server_id',$destination->id)->sole(),$clock->now())['balance'],'Copied pair never displays another bound balance');
foreach($saved as $key=>$value){$destination->settings()->where('key',$key)->sole()->update(['value'=>$value]);}
config(['app.url'=>$savedUrl]);
$systemLabels=fn()=>array_column(array_merge(...array_values(AccountChecklist::system())),'label');expect(!in_array('Native editors',$systemLabels(),true),'Server qualification checks need no remap fact');
same(null,NativeServerGuard::deletionNoticeMissing(),'Native delete notice capabilities are available');
expect(!in_array('Account delete warning',$systemLabels(),true),'Available native delete notice needs no warning row');
Livewire::actingAs($nativeOnly)->test(RegistrarSetup::class)->assertForbidden();Livewire::actingAs($nativeOnly)->test(BalancesPage::class)->assertForbidden();Livewire::actingAs($nativeOnly)->test(RegistrarAccount::class,['account'=>$first->id])->assertForbidden();
same(0,$io->readers,'All native forms, local health and cached balance facts make zero provider reads');
echo "Owned registrar settings, balance, rotation and permissions qualification passed.\n";$nativeSuccessful=true;
