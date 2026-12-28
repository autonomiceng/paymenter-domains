<?php
// Synthetic local approval policy only; no registrar transport or Live acceptance.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,CredentialAuthenticator};
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, LiveActivation};
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason;
use Paymenter\Extensions\Servers\Domains\Support\{AccountPageReads,SystemClock};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Operations\FairDueScan;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, RegistrarRegistry};
(new Installation)->install();
app()->instance(Clock::class,new SystemClock);
$registry=new RegistrarRegistry;
$registry->register('namesilo',['api_key'],new NameSilo\AccountVerifier,
    static fn()=>throw new LogicException('Activation must not construct a provider reader'),
    authenticator:new class implements CredentialAuthenticator {
        public function authenticate(Environment $environment,#[SensitiveParameter] array $credentials): void {}
    });
$bindings=new AccountBindings($registry);app()->instance(AccountBindings::class,$bindings);
$staff=staffUser(['admin.domains.view','admin.domains.manage-policy',Review::permission('configure')]);
$server=Server::create(['name'=>'Synthetic activation','type'=>'server','extension'=>'Domains','enabled'=>true]);
config(['app.url'=>'https://billing.example.com','domains.namesilo_account.environment'=>'live']);
$configure=static fn()=>new Review($staff->id,$server->id,null,'configure',
    Review::ticket($staff->id,$server->id,null,'configure',Review::stamp($server->id,null)),'Configure synthetic local credentials');
$binding=$bindings->configure($server->id,'namesilo',Environment::Live,['api_key'=>'placeholder-key-one'],$configure());
$a=Account::where('server_id',$server->id)->sole();
$history=['timezone'=>'UTC','lag'=>60,'retention'=>86400];
$evidence=['fingerprint'=>$binding->fingerprint,'site'=>'https://billing.example.com','confirmed_on'=>'2026-10-20',
    'reference'=>'OFFLINE synthetic NameSilo answer','sha256'=>hash('sha256','OFFLINE synthetic answer'),
    'currency'=>'USD','complete_history'=>true,'history'=>['registration'=>$history,'renewal'=>$history,'transfer'=>$history]];
$row=['fingerprint'=>$binding->fingerprint,
    'daily_call_cap'=>1000,'daily_spend_limit_usd'=>'100.00','evidence'=>$evidence];
config(['domains.namesilo_live'=>['accounts'=>[$a->stable_identity=>$row]]]);
$engine=new LiveActivation(new NameSilo\ActivationEvidence);
expect(!(new Accounts($binding))->featureAccepted('transfer')&&!$a->fresh()->processing_enabled,
    'A connected account takes no transfers and has requests off');
$denied=static function(callable $work,string $message):void {
    try{$work();throw new LogicException($message);}catch(DomainException){}
};
$denied(fn()=>$engine->evidence($binding),'NameSilo activation requires portal-only controls');
$controls=['reject_invalid_contacts'=>true,'restore_disabled'=>true,'auto_replenishment_disabled'=>true];
$setEvidence=static function(array $value)use($a):void {config(['domains.namesilo_live.accounts.'.$a->stable_identity.'.evidence'=>$value]);};
$evidence['portal_controls']=$controls;$setEvidence($evidence);
same($evidence,$engine->evidence($binding),'Dated bound evidence retains the portal controls');
foreach(array_keys($controls) as $control){
    foreach([false,'true',1,null] as $invalid){
        $bad=$evidence;$bad['portal_controls'][$control]=$invalid;$setEvidence($bad);
        $denied(fn()=>$engine->evidence($binding),'Every portal control requires explicit true');
    }
}
foreach(['fingerprint'=>'wrong','site'=>'https://copied.example.com','confirmed_on'=>'2999-01-01','sha256'=>'not-a-digest','currency'=>'EUR','complete_history'=>false] as $key=>$value){
    $setEvidence([...$evidence,$key=>$value]);$denied(fn()=>$engine->evidence($binding),'Unbound, undated or incomplete evidence refuses');
}
$setEvidence($evidence);
$withoutTransfer=$evidence;unset($withoutTransfer['history']['transfer']);
$denied(fn()=>$engine->history($binding,$withoutTransfer,'transfer'),'Missing transfer history refuses NameSilo activation');
foreach(['registration','renewal','transfer'] as $feature){
    $h=$engine->history($binding,$engine->evidence($binding),$feature);
    same('namesilo_'.$feature.'_v1',$h->vocabulary,'NameSilo uses its own history vocabulary');
    $engine->requireHistory($h);
    $changed=new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance($binding,'UTC',61,86400,'namesilo_'.$feature.'_v1');
    $denied(fn()=>$engine->requireHistory($changed),'TEST or changed history cannot overwrite Live evidence');
}
$readiness=static fn(array $features=['registration'=>true])=>$engine->problems($a,$features,static function():void {});
$readyProblems=$readiness();
// The worker is named only when it is what is missing. A setting that stops it is named instead, whether the worker runs or not.
$runs=static fn(int $ago)=>FairDueScan::save('operation',0,['finished_at'=>app(Clock::class)->now()->getTimestamp()-$ago]);
$had=array_map(config(...),array_combine($keys=['cache.default','cache.limiter','session.driver','queue.default','queue.connections.database.retry_after'],$keys));
$good=['cache.default'=>'database','cache.limiter'=>null,'session.driver'=>'database','queue.default'=>'database','queue.connections.database.retry_after'=>900];
config($good);$runs(0);$running=$readiness();$runs(901);$stopped=array_values(array_diff($readiness(),$running));
same(1,count($stopped),'A stopped worker is one problem and a running one is none');
foreach([['queue.connections.database.retry_after'=>90],['cache.default'=>'array'],['session.driver'=>'array'],['queue.default'=>'sync']] as $bad){
    config([...$good,...$bad]);
    foreach([0,901] as $ago){
        $runs($ago);$said=$readiness();
        same([true,false],[in_array(StaffSettingsWrites::workerBlocker(),$said,true),in_array($stopped[0],$said,true)],'The setting is named, not the worker: '.json_encode($bad));
    }
}
config($had);DB::table('domains_runtime_turns')->where(['producer'=>'operation','server_id'=>0])->delete();
// A missing transfer answer stops transfers only.
$setEvidence($withoutTransfer);
same([$readyProblems,true],[$readiness(),count($readiness(['transfer'=>true]))>count($readyProblems)],'Requests can turn on without the transfer answer; transfers cannot');
$setEvidence($evidence);
$approve=static function()use($engine,$binding,$server):void {
    $server->settings()->updateOrCreate(['key'=>LiveActivation::KEY],['encrypted'=>true,'type'=>'string','value'=>json_encode($engine->receiptFor($binding),JSON_THROW_ON_ERROR)]);
};
$approve();
expect($engine->current($binding),'The approval names this account, mode, key and site');
// The approval, the dated transfer answer and the History saved from it are all a transfer needs: no saved choice of its own.
same(0,$server->settings()->where('key','like','domains_namesilo_%')->count(),'Nothing is saved per feature');
expect(!(new Accounts($binding))->featureAccepted('transfer'),'No transfer before its History is saved');
Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances::save($engine->history($binding,$engine->evidence($binding),'transfer'));
expect((new Accounts($binding))->featureAccepted('transfer'),'An approved account with the dated answer and its saved History takes transfers');
$setEvidence($withoutTransfer);expect(!(new Accounts($binding))->featureAccepted('transfer'),'Without the dated transfer answer it takes none');$setEvidence($evidence);
expect(!$a->fresh()->processing_enabled,'Reading readiness or saving an approval turns nothing on');
$setEvidence([...$evidence,'reference'=>'OFFLINE changed answer']);expect($engine->current($binding),'The proof hash is kept for audit and never compared');$setEvidence($evidence);
config(['app.url'=>'https://copied.example.com']);expect(!$engine->current($binding),'A copied site reads off');config(['app.url'=>'https://billing.example.com']);
expect($engine->current($binding),'Restoring the site restores the reading');
$adapter=new NameSilo\ActivationEvidence;
foreach(['catalogue','registration','renewal','management','transfer'] as $feature){
    expect($adapter->enabled($binding,$feature),'Its entry gives a listed account every feature locally');
    $listed=config('domains.namesilo_live.accounts');config(['domains.namesilo_live.accounts'=>[]]);expect(!$adapter->enabled($binding,$feature),'An account the site list does not name has none');config(['domains.namesilo_live.accounts'=>$listed]);
}
$listed=config('domains.namesilo_live.accounts');config(['domains.namesilo_live.accounts'=>[]]);
try{$engine->limits($binding);$said=null;}catch(DomainException $error){$said=$error->getMessage();}
same(array_fill(0,2,'Add this Live account ID and its daily limits to domains.namesilo_live.accounts in the server config.'),[$said,\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::turnOn($a->fresh())],'An unlisted account asks to be listed, in the refusal and the turn-on dialog');
config(['domains.namesilo_live.accounts'=>$listed]);
// The saved On is kept while the approval names another key, so it reads off until staff turn requests on again.
$bindings->setProcessing($server->id,true,syntheticActivation());expect($a->fresh()->processing_enabled,'A saved On with a current approval sends');
$bindings->configure($server->id,'namesilo',Environment::Live,['api_key'=>'placeholder-key-two'],$configure());
same([true,false],[(bool)$a->fresh()->getRawOriginal('processing_enabled'),$a->fresh()->processing_enabled],'A new key keeps the saved choice and reads off');
$approve();expect($a->fresh()->processing_enabled,'Approving again names the new key');
$bindings->setProcessing($server->id,false);$server->settings()->where('key',LiveActivation::KEY)->delete();
$savedOn=static function()use($approve,$bindings,$server):void {$approve();$bindings->setProcessing($server->id,true,syntheticActivation());};
$choice=static fn():array=>[(bool)$a->fresh()->getRawOriginal('processing_enabled'),$a->fresh()->processing_enabled];
// A saved On that the site stops comes back by itself, so staff can still turn it off for good while it reads off.
staffPanel();$full=staffUser(array_keys(Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::permissions()));
$panel=Filament\Facades\Filament::getCurrentPanel();$pages=[Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup::class,Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarHistory::class];$panel->pages($pages);
Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($panel->getPath())->group(function()use($panel,$pages){foreach($pages as $page){$page::registerRoutes($panel);}});
app('router')->getRoutes()->refreshNameLookups();fixtureOrigin();
$savedOn();$listed=config('domains.namesilo_live.accounts');config(['domains.namesilo_live.accounts'=>[]]);
Livewire\Livewire::actingAs($full)->test($pages[0],['account'=>$server->id])->callAction(setupAction('processing',(int)$server->id));config(['domains.namesilo_live.accounts'=>$listed]);
same([false,false],$choice(),'Staff can turn a saved On off for good while it reads off');
// A listed account whose limits can't be read sends nothing, so it reads off too, and comes back with them.
$savedOn();$entry='domains.namesilo_live.accounts.'.$a->stable_identity;
foreach(['daily_spend_limit_usd'=>null,'daily_call_cap'=>'1000'] as $limit=>$bad){
    config([$entry=>[...$row,'evidence'=>$evidence,$limit=>$bad]]);
    same([[true,false],true],[$choice(),$engine->stands($binding)],'Unreadable: '.$limit.' reads off and keeps the saved choice');
}
config([$entry=>[...$row,'evidence'=>$evidence]]);same([true,true],$choice(),'Readable limits bring it back');
// A page asks why each account can't sell. Both registrars' rules together take two reads. The money path reads its own rows, even beside that page.
$savedOn();
config(['domains.enom_identity.environment'=>'live']);
$enom=[];
foreach(['live','test'] as $mode){
    $home=Server::create(['name'=>'Synthetic Enom '.$mode,'type'=>'server','extension'=>'Domains','enabled'=>true]);
    $enom[$mode]=Account::withVerifiedBindingWrite(static fn()=>Account::create(['server_id'=>$home->id,'registrar_key'=>'enom','environment'=>$mode,'stable_identity'=>'placeholder-'.$mode]));
}
$enomLive=AccountBindings::binding($enom['live']);
config(['domains.enom_live.accounts'=>['placeholder-live'=>[...$row,'fingerprint'=>$enomLive->fingerprint]]]);
Server::findOrFail($enomLive->serverId)->settings()->create(['key'=>LiveActivation::KEY,'encrypted'=>true,'type'=>'string',
    'value'=>json_encode(['fingerprint'=>$enomLive->fingerprint,'environment'=>'live','login'=>'','site'=>'https://billing.example.com'],JSON_THROW_ON_ERROR)]);
DB::table('domains_accounts')->where('server_id',$enomLive->serverId)->update(['processing_enabled'=>true]);
$stops=static fn():array=>Account::where('environment','live')->orderBy('server_id')->get()->map(Accounts::salesStop(...))->all();
$onPage=static fn(Closure $ask)=>AccountPageReads::during($ask);
same([null,null],$stops(),'Both Live accounts sell');
$accounts=Account::where('environment','live')->orderBy('server_id')->get();
DB::flushQueryLog();DB::enableQueryLog();
$said=$onPage(static fn():array=>$accounts->map(Accounts::salesStop(...))->all());
$reads=count(DB::getQueryLog());DB::disableQueryLog();DB::flushQueryLog();
same([null,null],$said,'A page gets the same answer');
expect($reads<=2,'A page asks both Live accounts in two reads: '.$reads);
same([[null,null],[RuntimeReason::ProcessingOff,null],[null,null]],$onPage(static function()use($stops,$server):array {
    $drawn=$stops();$server->settings()->where('key',LiveActivation::KEY)->delete();
    return [$drawn,DB::transaction($stops),$stops()];
}),'A transaction beside a drawn page sees an approval withdrawn since');
same([RuntimeReason::ProcessingOff,null],$onPage($stops),'The next page sees it too');
$approve();
$verified=$server->settings()->where('key','domains_verified_credentials')->sole()->id;
foreach([
    'A login also used in TEST'=>['domains_accounts',$enom['test']->id,'stable_identity',$enom['live']->getRawOriginal('stable_identity'),[null,RuntimeReason::ProcessingOff]],
    'An unreadable call limit'=>['domains_accounts',$enom['live']->id,'call_limits','{"day":0}',[null,RuntimeReason::ProcessingOff]],
    'A server turned off'=>['extensions',$server->id,'enabled',false,[RuntimeReason::ProcessingOff,null]],
    'An unverified key'=>['settings',$verified,'value','changed',[RuntimeReason::ProcessingOff,null]],
] as $cause=>[$table,$id,$column,$bad,$expected]){
    $good=DB::table($table)->where('id',$id)->value($column);DB::table($table)->where('id',$id)->update([$column=>$bad]);
    same([$expected,$expected],[$stops(),$onPage($stops)],$cause.' stops the account on a page as it stops a send');
    DB::table($table)->where('id',$id)->update([$column=>$good]);
}
$bindings->setProcessing($server->id,false);$server->settings()->where('key',LiveActivation::KEY)->delete();
echo "NameSilo local approval policy passed without registrar transport.\n";
$nativeSuccessful=true;
