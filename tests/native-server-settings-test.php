<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Synthetic identities and readers only.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/installed.php';
require __DIR__.'/Support/staff-panel.php';
require __DIR__.'/Support/FakeRegistrar.php';
use App\Admin\Resources\ServerResource\Pages\{CreateServer,EditServer};
use App\Models\{Extension,Server};
use Illuminate\Support\Facades\{DB,Schema};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Data\{Environment,Money};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings,BalanceReads,Installation};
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
// Legacy processing exclusion and installation refusal are scoped model events, with no remaps.
$legacy=Server::create(['type'=>'server','extension'=>'Enom','name'=>'Paused legacy','enabled'=>false]);
$toggle=$legacy->settings()->create(['key'=>'operations_enabled','value'=>false,'type'=>'boolean']);
serverSettingsReject(fn()=>$toggle->update(['value'=>true]));
DB::table('settings')->where('id',$toggle->id)->update(['value'=>'1']);
Livewire::actingAs($staff)->test(CreateServer::class)->fillForm(['name'=>'Legacy must refuse','extension'=>'Domains'])->call('create')->assertHasFormErrors(['extension']);
expect(!Server::where('name','Legacy must refuse')->exists(),'Installation refusal precedes native persistence');
DB::table('settings')->where('id',$toggle->id)->update(['value'=>'0']);
same(0,$io->readers,'All native forms, local health and cached balance facts make zero provider reads');
echo "Native server create, edit and lifecycle qualification passed.\n";$nativeSuccessful=true;
