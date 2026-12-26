<?php
// Native settings pages: registrar settings and server settings keep credentials out; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/installed.php';
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/FakeRegistrar.php';
require __DIR__.'/Support/commerce-database.php';
require_once __DIR__.'/Support/fixture-cases.php';
use App\Admin\Resources\ServerResource\Pages\CreateServer;
use App\Admin\Resources\ServerResource\Pages\EditServer;
use App\Models\Extension;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarBalances as BalancesPage;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Data\Money;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\BalanceReads;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\RegistrarBalances;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
$cases = [];
// Synthetic identities and readers only.
$cases['registrar'] = static function () use (&$bindings, &$clock, &$io, &$staff, &$nativeOnly, &$first, &$second, &$panel, &$writer, &$processingAction, &$s, &$unconfigured, &$configure, &$registrar, &$secret, &$name, &$page, &$data, &$lateKeys, &$server, &$a, &$binding, &$work, &$setting, &$readerCalls, &$facts, &$pause, &$disabled, &$balanceState, &$digest, &$savedDigest, &$owned, &$private, &$audit, &$history, &$live, &$liveBinding, &$liveAccount, &$savedUrl, &$destination, &$saved, &$key, &$value): void {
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
        $facts=RegistrarBalances::facts($a,$clock->now());same(null,$facts['balance'],'Wrong account never displays original account balance');same("Couldn't load the account's settings. Edit the API credentials.",$facts['cause'],'Changed credentials give safe balance status');
        same('42.17',fixtureBalance((int) $server->id)->amount,'Held display retains original balance history');
        $pause=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertActionEnabled($processingAction($server));
        DB::table('domains_accounts')->where('id',$a->id)->update(['processing_enabled'=>false]);
        $disabled=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertActionDoesNotExist($processingAction($server))->assertSee(\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::blocked($a->fresh()));
        DB::table('domains_accounts')->where('id',$a->id)->update(['processing_enabled'=>true]);
        same(['label'=>'Connection failed','tone'=>'danger','reason'=>'Could not load account settings'],RegistrarFacts::status($server->fresh(),$a->fresh()),'Hold covers credential and digest settings');
        // The account shows Connection failed with its cause; Balance reads Couldn't read with the same cause and Add funds stays available.
        Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertSee('Connection failed')->assertSee('Could not load account settings')->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::CouldntRead->label())
            ->assertSee('Add funds')->assertSeeHtml(RegistrarBalances::fundsUrl($a->registrar_key,'test'))->assertDontSee('PRIVATE-WRONG');
        // Its History opens too, with the cause as a sentence under the state.
        Livewire::actingAs($staff)->test(\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarHistory::class,['account'=>$server->id])->assertSee('Could not load account settings.');
        $balanceState=(array)fixtureBalance((int) $server->id);
        try{Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->call('checkBalance')
            ->assertNotified(\Filament\Notifications\Notification::make()->title(RegistrarAccount::BALANCE_UNCHECKED)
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
    same('matched',$bindings->configurationStatus($live->id),'An account no site has bound yet can be set up');
    same('$77.00',RegistrarBalances::facts($liveAccount,$clock->now())['balance'],'An unbound account shows its cached balance');
    $bindings->setProcessing($live->id,true,syntheticActivation());$bindings->setProcessing($live->id,false);
    same('$77.00',RegistrarBalances::facts($liveAccount,$clock->now())['balance'],'Turning on binds the site and keeps the same-account cached display');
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
    Livewire::actingAs($nativeOnly)->test(RegistrarSetup::class)->assertForbidden();Livewire::actingAs($nativeOnly)->test(BalancesPage::class)->assertForbidden();Livewire::actingAs($nativeOnly)->test(RegistrarAccount::class,['account'=>$first->id])->assertForbidden();
    same(0,$io->readers,'All native forms, local health and cached balance facts make zero provider reads');
    echo "Owned registrar settings, balance, rotation and permissions qualification passed.\n";
};
// Synthetic identities and readers only.
$cases['server'] = static function () use (&$bindings, &$clock, &$io, &$staff, &$noNative, &$nativeOnly, &$first, &$schema, &$second, &$server, &$a, &$binding, &$route, &$cached, &$copy, &$all, &$edit, &$settings, &$secret, &$rawBefore, &$model, &$field, &$value, &$s, &$retained, &$control, &$legacy, &$toggle): void {
    [$bindings,$clock,$io,$staff,$noNative,$nativeOnly]=nativeSettingsFixture();
    expect(!Schema::hasTable('domains_accounts'),'Fresh native form begins with no extension schema');
    // Native policy denials are deliberately not-found responses.
    Livewire::actingAs($noNative)->test(CreateServer::class)->assertNotFound();
    Livewire::actingAs($staff)->test(CreateServer::class)->fillForm(['name'=>'Native first registrar','extension'=>'Domains'])->call('create')->assertHasNoFormErrors();
    $first=Server::where('name','Native first registrar')->sole();
    foreach(Installation::SCHEMAS as $schema){$schema::verify();}
    same(0,Account::count(),'Native creation installs retained schema without inventing account verification');
    same(0,$io->verifications,'Native Create Server does no provider verification');
    Livewire::actingAs($staff)->test(CreateServer::class)->fillForm(['name'=>'Native second registrar','extension'=>'Domains'])->call('create')->assertHasNoFormErrors();
    $second=Server::where('name','Native second registrar')->sole();

    // Native editor coverage needs verified synthetic accounts, not another run through the owned form.
    $bindings->configure($first->id,'enom',Environment::Test,['uid'=>'synthetic-enom','token'=>'PRIVATE-ORIGINAL-ENOM']);
    $bindings->configure($second->id,'namesilo',Environment::Test,['api_key'=>'PRIVATE-ORIGINAL-NAMESILO']);
    foreach([$first,$second] as $server){
        $a=Account::where('server_id',$server->id)->sole();$binding=AccountBindings::binding($a);
        $bindings->setProcessing($server->id,true,static fn()=>null);
        BalanceReads::record($binding,new Money('42.17','USD'),$clock->now(),'manual');
        $route=app('router')->getRoutes()->getByName('filament.admin.resources.servers.edit');
        same(EditServer::class,explode('@',$route->getActionName())[0],'Native route remains native');
        // Cached native route remains native; no Secure* class or mount guard participates.
        $cached=new Illuminate\Routing\RouteCollection;$copy=clone $route;$copy->prepareForSerialization();$cached->add($copy);
        $all=app('router')->getRoutes();app('router')->setCompiledRoutes($cached->compile());
        same(EditServer::class,explode('@',app('router')->getRoutes()->getByName($route->getName())->getActionName())[0],'Cached editor is not remapped');
        app('router')->setRoutes($all);app('url')->setRoutes($all);
        Livewire::actingAs($noNative)->test(EditServer::class,['record'=>$server->id])->assertNotFound();
        $edit=Livewire::actingAs($nativeOnly)->test(EditServer::class,['record'=>$server->id])->assertSuccessful();
        $settings=$edit->get('data.settings');
        $secret=$server->id===$first->id?'PRIVATE-ORIGINAL-ENOM':'PRIVATE-ORIGINAL-NAMESILO';
        expect(str_contains(json_encode($edit->snapshot),$secret),'Accepted boundary: native edit permission exposes decrypted credentials in Livewire state');
        expect(isset($settings['domains_verified_credentials']),'Native all-settings fill exposes the digest too');
        $rawBefore=DB::table('settings')->where('settingable_id',$server->id)->whereIn('key',['domains_credentials','domains_verified_credentials'])->orderBy('id')->get()->toJson();
        $edit->call('save')->assertHasNoFormErrors(); // Native hydration and unchanged save, no mount/hydrate interception.
        same($rawBefore,DB::table('settings')->where('settingable_id',$server->id)->whereIn('key',['domains_credentials','domains_verified_credentials'])->orderBy('id')->get()->toJson(),'Unchanged native save leaves credential ciphertext unchanged');
        $bindings->requireProcessing($binding);
        $edit->fillForm(['name'=>'Renamed native account '.$server->id])->call('save')->assertHasNoFormErrors();
        $bindings->requireProcessing($binding);
        // Internal keys are not declared native inputs; forged client state is not verified rotation.
        $edit->set('data.settings.domains_credentials','{"api_key":"PRIVATE-WRONG-PAYLOAD"}')->call('save')->assertHasNoFormErrors();
        same($rawBefore,DB::table('settings')->where('settingable_id',$server->id)->whereIn('key',['domains_credentials','domains_verified_credentials'])->orderBy('id')->get()->toJson(),'Native payload cannot persist undeclared credential settings');
        foreach([Server::class,Extension::class] as $model){
            foreach(['extension'=>'Enom','type'=>'other','id'=>999999] as $field=>$value){$s=$model::findOrFail($server->id);$s->$field=$value;serverSettingsReject(fn()=>$s->save());}
            $s=$model::findOrFail($server->id);serverSettingsReject(fn()=>$s->delete());
            $s=$model::findOrFail($server->id);$s->id=999999;serverSettingsReject(fn()=>$s->delete());
        }
        $bindings->setProcessing($server->id,true,static fn()=>null);
        $retained=DB::table('settings')->where('settingable_id',$server->id)->orderBy('id')->get()->toJson();
        Livewire::actingAs($staff)->test(EditServer::class,['record'=>$server->id])->callAction('delete')
            ->assertSuccessful()->assertActionHalted('delete')->assertNotified('Server could not be deleted')->assertNotNotified('Deleted');
        expect(Server::whereKey($server->id)->exists(),'Handled native delete retains server');
        same(false,$a->fresh()->processing_enabled,'Native before-delete hook still pauses processing');
        same($retained,DB::table('settings')->where('settingable_id',$server->id)->orderBy('id')->get()->toJson(),'Handled refusal retains encrypted settings');
        same($binding->fingerprint,$a->fresh()->account_fingerprint,'Handled refusal retains the account binding');
        serverSettingsReject(fn()=>$a->fresh()->delete());
    }
    class_alias(App\Classes\Extension\Server::class,'Paymenter\\Extensions\\Servers\\SyntheticHosting\\SyntheticHosting');
    $control=Server::create(['type'=>'server','extension'=>'SyntheticHosting','name'=>'Unrelated hosting control','enabled'=>false]);
    Livewire::actingAs($staff)->test(EditServer::class,['record'=>$control->id])->callAction('delete')->assertSuccessful()->assertNotified('Deleted');
    expect(!Server::whereKey($control->id)->exists(),'Unrelated native server deletion continues');
    // Keep the separate model guard against enabling legacy processing.
    $legacy=Server::create(['type'=>'server','extension'=>'Enom','name'=>'Paused legacy','enabled'=>false]);
    $toggle=$legacy->settings()->create(['key'=>'operations_enabled','value'=>false,'type'=>'boolean']);
    serverSettingsReject(fn()=>$toggle->update(['value'=>true]));
    same(0,$io->readers,'All native forms, local health and cached balance facts make zero provider reads');
    echo "Native server create, edit and lifecycle qualification passed.\n";
};
nativeFixtureCases($cases);
$nativeSuccessful = true;
