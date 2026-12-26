<?php
// Synthetic local approval policy only; no registrar transport or Live acceptance.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts,Context,Cost,Facts,OfferReadiness,OfferState,Query,CatalogueActivation};
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,CredentialAuthenticator};
use Paymenter\Extensions\Servers\Domains\Data\Environment;
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, LiveActivation};
use Paymenter\Extensions\Servers\Domains\Support\SystemClock;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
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
expect(!Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer::accepted($binding)&&!$a->fresh()->processing_enabled,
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
expect(!Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer::accepted($binding),'No transfer before its History is saved');
Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances::save($engine->history($binding,$engine->evidence($binding),'transfer'));
expect(Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer::accepted($binding),'An approved account with the dated answer and its saved History takes transfers');
$setEvidence($withoutTransfer);expect(!Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestTransfer::accepted($binding),'Without the dated transfer answer it takes none');$setEvidence($evidence);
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
same([LiveActivation::UNLISTED,LiveActivation::UNLISTED],[$said,\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::turnOn($a->fresh())],'An unlisted account asks to be listed, in the refusal and the turn-on dialog');
config(['domains.namesilo_live.accounts'=>$listed]);
// The saved On is kept while the approval names another key, so it reads off until staff turn requests on again.
$bindings->setProcessing($server->id,true,syntheticActivation());expect($a->fresh()->processing_enabled,'A saved On with a current approval sends');
$bindings->configure($server->id,'namesilo',Environment::Live,['api_key'=>'placeholder-key-two'],$configure());
same([true,false],[(bool)$a->fresh()->getRawOriginal('processing_enabled'),$a->fresh()->processing_enabled],'A new key keeps the saved choice and reads off');
$approve();expect($a->fresh()->processing_enabled,'Approving again names the new key');
$bindings->setProcessing($server->id,false);$server->settings()->where('key',LiveActivation::KEY)->delete();
echo "NameSilo local approval policy passed without registrar transport.\n";
staffPanel();
$full=staffUser(array_keys(Paymenter\Extensions\Servers\Domains\Staff\Access\Staff::permissions()));
Illuminate\Support\Facades\Auth::setUser($full);
$panel=Filament\Facades\Filament::getCurrentPanel();
$pages=[Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup::class,Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarHistory::class];$panel->pages($pages);
Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($panel->getPath())->group(function()use($panel,$pages){foreach($pages as $page){$page::registerRoutes($panel);}});
app('router')->getRoutes()->refreshNameLookups();
fixtureOrigin();
$switch=setupAction('processing',(int)$server->id);
Livewire\Livewire::actingAs($full)->test($pages[0],['account'=>$server->id])->assertActionVisible($switch)->callAction($switch)->assertNotified();
expect(!$a->fresh()->processing_enabled,'Missing prices keep Live spending closed');
// A saved On that the site stops comes back by itself, so its dialog turns it off, with no setup check, and it stays off.
$savedOn=static function()use($approve,$bindings,$server):void {$approve();$bindings->setProcessing($server->id,true,syntheticActivation());};
$choice=static fn():array=>[(bool)$a->fresh()->getRawOriginal('processing_enabled'),$a->fresh()->processing_enabled];
$page=static fn()=>Livewire\Livewire::actingAs($full)->test($pages[0],['account'=>$server->id]);
$savedOn();$listed=config('domains.namesilo_live.accounts');config(['domains.namesilo_live.accounts'=>[]]);$page()->callAction($switch);config(['domains.namesilo_live.accounts'=>$listed]);
same([false,false],$choice(),'Staff can turn a saved On off for good while it reads off');
// A listed account whose limits can't be read sends nothing, so it reads off too, and comes back with them.
$savedOn();$entry='domains.namesilo_live.accounts.'.$a->stable_identity;
foreach(['daily_spend_limit_usd'=>null,'daily_call_cap'=>'1000'] as $limit=>$bad){
    config([$entry=>[...$row,'evidence'=>$evidence,$limit=>$bad]]);
    same([[true,false],true],[$choice(),$engine->stands($binding)],'Unreadable: '.$limit.' reads off and keeps the saved choice');
}
config([$entry=>[...$row,'evidence'=>$evidence]]);same([true,true],$choice(),'Readable limits bring it back');
// A dialog does what it said when it opened, however the switch reads by the time it is answered.
$savedOn();$open=$page()->mountAction($switch)->assertActionMounted($switch);
$listed=config('domains.namesilo_live.accounts');config(['domains.namesilo_live.accounts'=>[]]);$open->callMountedAction();config(['domains.namesilo_live.accounts'=>$listed]);
same([false,false],$choice(),'A Turn off dialog turns requests off even when they read off by then');
// One left open while someone else turns requests off writes nothing.
$history=static fn():int=>DB::table(Paymenter\Extensions\Servers\Domains\Audit\Audit::TABLE)->count();
$savedOn();$open=$page()->mountAction($switch)->assertActionMounted($switch);$page()->callAction($switch);$entries=$history();$open->callMountedAction();
same([[false,false],$entries],[$choice(),$history()],'A Turn off dialog answered after someone else turned requests off writes nothing');
// One whose approval names another key needs a new approval, so its dialog turns on and never withdraws the saved choice.
$savedOn();$bindings->configure($server->id,'namesilo',Environment::Live,['api_key'=>'placeholder-key-three'],$configure());
$page()->callAction($switch);
same([true,false],$choice(),'A saved On that needs a new approval is asked to turn on, and missing prices refuse that');
$bindings->setProcessing($server->id,false);$server->settings()->where('key',LiveActivation::KEY)->delete();
// Native installed routing is required: a unit reader cannot exercise CallerRouting's setup gates.
// OFFLINE price/fact rows model setup only; no activation or provider send is performed.
\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::register();
same('active',CatalogueActivation::routeState()['state'],'Real fresh installation has already activated current catalogue');
expect(!$engine->current($binding),'Setup review starts without an approval');
$now=app(Clock::class)->now();
$key=['server_id'=>$server->id,'registrar_key'=>'namesilo','account_fingerprint'=>$binding->fingerprint,'tld'=>'com'];
DB::table('domains_tlds')->insert([...$key,'catalogue_revision'=>1,
    'catalogue_intent'=>OfferState::json(['sell'=>true,'longest'=>1,'transfers'=>true]),
    'catalogue_published_revision'=>OfferState::json(['offer'=>1,'defaults'=>0,'selection'=>1,'retailRule'=>\Paymenter\Extensions\Servers\Domains\Catalogue\Retail::VERSION]),
    'catalogue_retained_annual_retail'=>'13.00',
    'catalogue_facts'=>OfferState::encodeFacts(new Facts(['register'=>[1],'renew'=>[1],'transfer'=>[1]],[],true,false,false,
        'offline_synthetic_setup',$now,$now->modify('+1 day')))]);
DB::table('domains_sales_policies')->insert([...$key,'revision'=>1,'register_enabled'=>true,'transfer_enabled'=>true]);
foreach(['register','renew','transfer'] as $action){
    $cost=new Cost($action,1,true,'8.0000',Paymenter\Extensions\Servers\Domains\Data\CostUnit::TermTotal,
        'offline_synthetic_setup',$now,$now->modify('+1 day'));
    DB::table('domains_prices')->insert([...$key,'action'=>$action,'term'=>1,'currency'=>'USD',
        'unit'=>'term_total','source'=>$cost->source,'observed_at'=>$now->format('Y-m-d H:i:s'),
        ...costColumns(OfferState::json(OfferState::encodeCost($cost)))]);
}
// Registration and transfer prices are published only as native plan prices.
$tld=Paymenter\Extensions\Servers\Domains\Models\Tld::where($key)->sole();
$category=App\Models\Category::firstOrCreate(['slug'=>'domains'],['name'=>'Domains','description'=>'Domains']);
foreach(['register','transfer'] as $action){
    $product=App\Models\Product::create(['name'=>$action.' .com','slug'=>Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue::slug($tld,$action),
        'category_id'=>$category->id,'server_id'=>$server->id,'hidden'=>true,'stock'=>null,'per_user_limit'=>0,'allow_quantity'=>'separated']);
    foreach(['domains_catalogue'=>'1','domains_tld_id'=>(string)$tld->id,'domains_action'=>$action,'domains_registrar'=>'namesilo'] as $setting=>$value){$product->settings()->create(['key'=>$setting,'value'=>$value,'type'=>'string','encrypted'=>false]);}
    $product->plans()->create(['name'=>'1 year','type'=>'recurring','billing_period'=>1,'billing_unit'=>'year'])->prices()->create(['currency_code'=>'USD','price'=>'13.00','setup_fee'=>'0.00']);
}
// Isolate feature readiness from the separately tested Orders precondition; always restore Orders Off.
DB::table('domains_accounts')->where('id',$a->id)->update(['processing_enabled'=>true]);
try{
    $ready=OfferReadiness::routed();$features=['registration'=>false,'renewal'=>true,'transfer'=>true];
    $review=$ready->review($a->fresh(),$features);
    same(null,$review['missing'],'Live NameSilo renewal and transfer setup prices do not require an activation receipt');
    same(['transfer','renew'],array_column($review['costs'],'action'),'Setup reviews both transfer and renewal prices');
    same($review,DB::transaction(fn()=>$ready->review($a->fresh(),$features,true)),
        'Locked activation price readiness uses the same receipt-independent feature gates');
    foreach(['register','renew','transfer'] as $action){
        expect(!CallerPorts::routed()->loadBatch([new Query($binding,['com'],$action)],Context::Staff)[0][0]->decision->available,
            'Receipt-independent setup grants no '.$action.' sales permission');
    }
    same(null,$ready->review($a->fresh(),['registration'=>true])['missing'],'Live registration setup can verify prices before activation');
    expect(!$engine->current($binding),'Reading setup prices never creates an approval');
    // Only TLDs this account has for sale count, and none for sale is fine.
    DB::table('domains_tlds')->where($key)->update(['catalogue_intent'=>OfferState::json(['sell'=>false,'longest'=>1,'transfers'=>true])]);DB::table('domains_prices')->where($key)->delete();
    same(null,$ready->review($a->fresh(),['registration'=>true,'renewal'=>true])['missing'],'An account with nothing for sale has no prices to wait for');
}finally{DB::table('domains_accounts')->where('id',$a->id)->update(['processing_enabled'=>false]);}
$nativeSuccessful=true;
