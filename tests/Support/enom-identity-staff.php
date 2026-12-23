<?php
// Native staff identity witness, run in groups by tests/enom-identity-*-test.php; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\Server;
use Illuminate\Support\Facades\{Auth,DB,Log};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\{Actions\SettingsActions, Pages\RegistrarAccount};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\{Runtime, RuntimePorts};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, IdentityRefused};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
require_once __DIR__.'/staff-tlds.php';
config(['domains.enom_identity.environment'=>'test','domains.namesilo_account.environment'=>'']);
// Prepare retained C6 catalogue behavior before exercising the extension lifecycle.
(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
(new Paymenter\Extensions\Servers\Domains\Domains)->installed();
(new Paymenter\Extensions\Servers\Domains\Domains)->boot();
same(['enom'],app(RegistrarRegistry::class)->keys(),'Production boot registers only Enom identity');
expect(app(StaffSettingsWrites::class)->connectionAvailable(),'Production boot wires staff reads');
tldPanel();$staff=staffUser(array_keys(Staff::permissions()));Auth::setUser($staff);
$server=Server::create(['name'=>'Synthetic identity account','type'=>'server','extension'=>'Domains','enabled'=>true]);
$action=static fn(string $name)=>setupAction($name,$server->id);
$configure=static function(#[SensitiveParameter] array $input, bool $success=true, ?string $message=null)use($staff,$action,$server):void {
    $page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->mountAction($action('configure'))->assertActionMounted($action('configure'));
    expect(empty($page->get('mountedActions.0.data.uid'))&&empty($page->get('mountedActions.0.data.token')),'Never prefill saved secrets');
    $page->setActionData(['registrar'=>'enom','environment'=>'test','uid'=>'secret-uid','token'=>'secret-token','reason'=>'Verify synthetic account identity',...$input])
        ->callMountedAction()->assertHasNoActionErrors()->assertNotified($message!==null
            ?Filament\Notifications\Notification::make()->danger()->title("Couldn't save")->body($message)
            :($success?'Saved':"Couldn't save"))->assertSet('mountedActions',[]);
};
Log::spy();
$identityStaffGroup ??= 'all';
if (in_array($identityStaffGroup,['all','balance'],true)) {
config(['domains.enom_test_sends_per_day'=>0]);$calls=count($GLOBALS['identityCalls']);
$configure([],false,'Our test send check stopped this Enom request before sending. '.Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestSendLimit::facts(null));
same($calls,count($GLOBALS['identityCalls']),'Staff sees identity cap refusal without a provider send');expect(Account::where('server_id',$server->id)->doesntExist(),'Cap refusal saves no unverified account for this server');
}
config(['domains.enom_test_sends_per_day'=>1000]);$calls=count($GLOBALS['identityCalls']);$configure([]);same($calls+1,count($GLOBALS['identityCalls']),'Staff verification exactly one read');
$a=Account::where('server_id',$server->id)->sole();same('secret-uid',$a->stable_identity,'Encrypted verified UID');same(false,$a->processing_enabled,'Processing stays off');
expect(!str_contains($a->getRawOriginal('stable_identity'),'secret-uid'),'UID encrypted at rest');
foreach($server->settings()->whereIn('key',['domains_credentials','domains_verified_credentials'])->get() as $s){expect($s->encrypted,'Secrets encrypted before first save');expect(!str_contains($s->getRawOriginal('value'),'secret-token'),'No plaintext token');}
if (in_array($identityStaffGroup,['all','balance'],true)) {
$page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->assertSee('API user')->assertSee('secret-uid')->assertSee('Test')->assertSee('Orders off')->assertDontSee('secret-token');
$calls=count($GLOBALS['identityCalls']);$page->mountAction($action('probe'))->setActionData(['reason'=>'Read synthetic account balance'])->callMountedAction()->assertNotified('Connection works');same($calls+1,count($GLOBALS['identityCalls']),'Separate balance probe exactly one call');
same('9876.54',fixtureBalance((int) $server->id)->amount,'Balance read works before catalogue acceptance');
$GLOBALS['identityMode']='html';$calls=count($GLOBALS['identityCalls']);
$configure([],false,'Enom did not confirm this account. Nothing was saved. Try again later.');
same($calls+1,count($GLOBALS['identityCalls']),'Unavailable identity makes one attempt');
$page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$server->id])->mountAction($action('probe'))->setActionData(['reason'=>'Check unavailable balance response'])->callMountedAction()
    ->assertNotified($told=SettingsActions::refused(new DomainException(StaffSettingsWrites::NOT_VERIFIED),'probe',[],(int)$server->id,null));
expect(str_contains($told->getBody(),'Enom')&&$told->getTitle()!==SettingsActions::refused(new DomainException(StaffSettingsWrites::CHECKS_OFF),'probe',[],(int)$server->id,null)->getTitle(),'An unconfirmed balance names its registrar and is not a failed test');
same($calls+2,count($GLOBALS['identityCalls']),'Unavailable probe makes one attempt');
same('9876.54',fixtureBalance((int) $server->id)->amount,'Failed probe retains last amount');
$GLOBALS['identityMode']='credentials';
}
if (in_array($identityStaffGroup,['all','rotation'],true)) {
$calls=count($GLOBALS['identityCalls']);$configure(['token'=>'rotated-token']);same($a->account_fingerprint,$a->fresh()->account_fingerprint,'Verified token rotation preserves identity');
$configure(['uid'=>'SECRET-UID','token'=>'rotated-token']);same('secret-uid',$a->fresh()->stable_identity,'Authenticated UID case canonicalized');
$configure(['uid'=>'other-uid'],false,'These credentials belong to a different account. The saved account was kept.');same('secret-uid',$a->fresh()->stable_identity,'Different authenticated account refused');
$configure(['uid'=>'wrong-uid'],false,'Enom refused the user ID or API token. Check both for this account type.');
$configure(['token'=>'wrong-token'],false,'Enom refused the user ID or API token. Check both for this account type.');
$calls=count($GLOBALS['identityCalls']);$configure(['environment'=>'live'],false,'Enom reads for this account type are off on this site. Nothing was sent to the registrar.');
same($calls,count($GLOBALS['identityCalls']),'Staff environment refusal makes no call');
$configure(['registrar'=>'namesilo','api_key'=>'synthetic-key'],false,'Connection checks are off on this site. Nothing was sent to the registrar.');
}
same(false,$a->fresh()->processing_enabled,'All attempts leave processing off');expect(!app(RuntimePorts::class)->accepted($a->fresh()),'Identity installs no write ports');
try{app(AccountBindings::class)->requireProcessing(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($a->fresh()));expect(false,'Processing guard required');}catch(DomainException){}
try{app(AccountBindings::class)->reader($server->id);expect(false,'Catalogue acceptance still required');}catch(RuntimeException){}
Log::shouldNotHaveReceived('warning');Log::shouldNotHaveReceived('error');
foreach(Review::historyRows($server->fresh()) as $row){$json=json_encode($row);foreach(['secret-uid','secret-token','9876.54'] as $secret){expect(!str_contains($json,$secret),'Audit omits identity/token/balance');}}
if (in_array($identityStaffGroup,['all','runtime'],true)) {
// Saved acquisition intent cannot promote the staff-only factory into a scheduler reader.
$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($a->fresh());
$catalogue=Paymenter\Extensions\Servers\Domains\Catalogue\CallerPorts::routed();
$query=new Paymenter\Extensions\Servers\Domains\Catalogue\Query($binding,['com'],'register');
$catalogue->apply(new Paymenter\Extensions\Servers\Domains\Catalogue\FeedObserved($binding,'com',[]),
    $catalogue->readOffers($query,Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
$catalogue->apply(Paymenter\Extensions\Servers\Domains\Catalogue\Edit::override($binding,'com',new Paymenter\Extensions\Servers\Domains\Catalogue\Intent(sell:true,longest:1)),
    $catalogue->readOffers($query,Paymenter\Extensions\Servers\Domains\Catalogue\Context::Staff)[0]->revision);
$calls=count($GLOBALS['identityCalls']);app(\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\RegistrarBalances::class)->daily($a->fresh());
same($calls,count($GLOBALS['identityCalls']),'Daily balance stays off wire even with accepted catalogue');
// Keep unrelated public data updating socket-free while exercising the actual scheduler turn.
app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class)->tick();
same($calls,count($GLOBALS['identityCalls']),'Runtime turn cannot promote staff factory to background reads');
// The deployed Enom account offers Import domain through its own import reader; building it sends nothing.
expect(array_key_exists($binding->serverId,Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\AdoptDomain::accountOptions()),'Import domain lists the deployed Enom account');
expect(app(AccountBindings::class)->adoptionReader($binding,app(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)) instanceof Paymenter\Extensions\Servers\Domains\Registrars\Enom\EnomAdoptionReader,'Deployed Enom builds its import reader');
same($calls,count($GLOBALS['identityCalls']),'Building the import reader sends nothing');
// Retained live account plus TEST deployment must refuse staff reads before transport construction.
config(['app.url'=>'https://identity.example.invalid']);
$liveRegistry=new RegistrarRegistry;
Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarFactories::install($liveRegistry,new Paymenter\Extensions\Servers\Domains\Registrars\Enom\AccountVerifier(Paymenter\Extensions\Servers\Domains\Data\Environment::Live));
$liveBindings=new AccountBindings($liveRegistry);$liveServer=Server::create(['name'=>'Synthetic retained live account','type'=>'server','extension'=>'Domains','enabled'=>true]);
$GLOBALS['identityMode']='empty_account';$liveBindings->configure($liveServer->id,'enom',Paymenter\Extensions\Servers\Domains\Data\Environment::Live,['uid'=>'retained-live','token'=>'synthetic-live']);
$liveBindings->confirmLiveSite($liveServer->id,'https://identity.example.invalid');$GLOBALS['identityMode']='credentials';
$calls=count($GLOBALS['identityCalls']);
try{app(AccountBindings::class)->reader($liveServer->id,true);expect(false,'TEST factory must refuse live binding');}catch(IdentityRefused $e){same('identity_environment_refused',$e->reason,'Reader environment refusal');}
same($calls,count($GLOBALS['identityCalls']),'TEST bootstrap cannot read live account');
}
echo "Production factory and native Filament identity/balance remain default-held.\n";
