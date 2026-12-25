<?php
// Exercised against source and installed ZIP; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use App\Models\Server;
use Illuminate\Support\Facades\{Auth,DB,Log};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationSchema;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimePorts;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, IdentityRefused, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\AccountVerifier;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Accounts\NameSiloSandbox;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarFactories;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
require_once __DIR__.'/staff-tlds.php';
ini_set('zend.exception_ignore_args','0');$GLOBALS['enrollmentCalls']=0;
$empty=new RegistrarRegistry;config(['domains.namesilo_sandbox_enrollment.enabled'=>false]);
same(false,NameSiloSandbox::bootstrap($empty),'Enrollment defaults off');foreach(['true',1] as $truthy){config(['domains.namesilo_sandbox_enrollment.enabled'=>$truthy]);same(false,NameSiloSandbox::enabled(),'Only explicit boolean opt-in');}config(['domains.namesilo_sandbox_enrollment.enabled'=>false]);same([],$empty->keys(),'No default reader');
config(['domains.namesilo_sandbox_enrollment.enabled'=>true]);
// Runtime services retain their injected clock: install and exercise them with one clock.
$balanceClock=new Paymenter\Extensions\Servers\Domains\Tests\FakeClock(new DateTimeImmutable('2026-10-21 12:00:00',new DateTimeZone('UTC')));
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$balanceClock);
// Prepare retained C6 catalogue behavior before exercising the extension lifecycle.
// Installation republishes the retail rule through the runtime, so register it first as every production caller does.
\Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime::register();
(new \Paymenter\Extensions\Servers\Domains\Installation\Installation)->install();
(new Paymenter\Extensions\Servers\Domains\Domains)->installed();(new Paymenter\Extensions\Servers\Domains\Domains)->boot();
same(['namesilo'],app(RegistrarRegistry::class)->keys(),'Production boot composes sandbox only');
$bindings=app(AccountBindings::class);$writes=app(StaffSettingsWrites::class);
tldPanel();$staff=staffUser([...array_keys(Staff::permissions()),'admin.servers.viewAny','admin.servers.view','admin.servers.update']);Auth::setUser($staff);Log::spy();
// Keep one native create below; remaining fixtures skip the already-covered installation preflight.
$nativeServer=static fn(bool $enabled=true)=>Server::create(['name'=>'Sandbox enrollment','type'=>'server','extension'=>'Domains','enabled'=>$enabled]);
$fresh=static fn(bool $enabled=true)=>Server::withoutEvents(static fn()=>$nativeServer($enabled));
$review=static function(Server $s,string $action='enroll_sandbox')use($staff):Review {
    return new Review($staff->id,$s->id,null,$action,Review::ticket($staff->id,$s->id,null,$action,Review::stamp($s->id,null)),'Review sandbox enrollment');
};
$input=['environment'=>'test','label'=>'sandbox@example.test','api_key'=>'candidate-ote-key','confirmed'=>true];
$refuse=static function(#[SensitiveParameter] callable $work,string $message,?string $expected=null):Throwable {
    $caught=null;try{$work();}catch(Throwable $e){$caught=$e;}
    expect($caught!==null,'Refusal required: '.$message);
    $text=(string)$caught;
    $scan=static function(mixed $arg,int $depth=0)use(&$scan):string {
        if($depth>6){return '';}
        if($arg instanceof Closure){return $scan((new ReflectionFunction($arg))->getStaticVariables(),$depth+1);}
        if(is_array($arg)){return implode('',array_map(fn($value)=>$scan($value,$depth+1),$arg));}
        return is_scalar($arg)?(string)$arg:'';
    };
    foreach($caught->getTrace() as $frame){foreach($frame['args']??[] as $arg){$text.=$scan($arg);}}
    foreach(['synthetic-ote-key','candidate-ote-key','wrong-key','sandbox@example.test','rotated-key','racing-key','9876.54'] as $secret){expect(!str_contains($text,$secret),'No secret in exception or argument trace: '.$message);}
    same(null,$caught->getPrevious(),'No retained provider exception');
    if($expected!==null){same($expected,$caught->getMessage(),'Exact safe refusal: '.$message);}
    return $caught;
};
same(true,$writes->connectionAvailable('namesilo'),'NameSilo OTE reader is available');same(false,$writes->connectionAvailable('enom'),'NameSilo-only opt-in does not enable Enom reads');
$unsupported=$nativeServer();same('not_configured',$bindings->configurationStatus((int)$unsupported->id),'Fresh server account binding is not configured');expect(!Account::where('server_id',$unsupported->id)->exists(),'Fresh server has no account or Enrollment row');
$emptySetup=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$unsupported->id])->assertSee('Not connected')->assertActionVisible(setupAction('configure',(int)$unsupported->id))->assertDontSee('OTE only · immutable')->assertDontSee('Unavailable · not a current OTE enrollment.');unset($emptySetup);gc_collect_cycles();
$unsupportedReview=$review($unsupported,'configure');
$refuse(fn()=>$writes->run($unsupportedReview,['registrar'=>'enom','environment'=>'test','uid'=>'synthetic-uid','token'=>'synthetic-token','reason'=>'Check unsupported Enom','review_key'=>'unused']),'Enom is unavailable in a NameSilo-only deployment','Connection checks are unavailable.');
expect(!DB::table('domains_events')->where('subject_type','server')->where('subject_id',$unsupported->id)->exists(),'Unavailable Enom composition refuses before consuming review');
$attempt=static function(#[SensitiveParameter] array $change=[],?Server $s=null)use($writes,$review,$fresh,$input):Server {
    $s??=$fresh();$writes->run($review($s),[...$input,...$change]);return $s;
};
$GLOBALS['enrollmentMode']='ok';$s=$fresh();
// Use Paymenter's unchanged native editor, including its informational settings placeholder.
$extensionDir=base_path('extensions/Servers');if(!is_dir($extensionDir)){mkdir($extensionDir,0700,true);}
if(!file_exists($extensionDir.'/Domains')){symlink(dirname(__DIR__,2).'/Domains',$extensionDir.'/Domains');}
$nativeEdit=Livewire::actingAs($staff)->test(App\Admin\Resources\ServerResource\Pages\EditServer::class,['record'=>$s->id])
    ->fillForm(['name'=>'Native OTE enrollment'])->set('data.settings.domains_setup_note',null)->call('save')->assertHasNoFormErrors();
// Exercise the native write hook with a retained placeholder; Filament may omit an empty placeholder.
(new ReflectionMethod(App\Admin\Resources\ServerResource\Pages\EditServer::class,'handleRecordUpdate'))->invoke($nativeEdit->instance(),$s,['settings'=>['domains_setup_note'=>null]]);
expect($s->settings()->where('key','domains_setup_note')->exists(),'Native write hook saves informational placeholder');
unset($nativeEdit);gc_collect_cycles();

$action=static fn(string $name,Server $server)=>setupAction($name,$server->id);
$page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$s->id])->mountAction($action('enroll_sandbox',$s))->assertActionMounted($action('enroll_sandbox',$s));
$page->assertSchemaComponentExists('label',checkComponentUsing:fn($field)=>str_contains((string)$field->toHtml(),'test-west')&&str_contains((string)$field->toHtml(),'Do not enter personal data')&&!str_contains((string)$field->toHtml(),'login email'));
expect(empty($page->get('mountedActions.0.data.api_key')),'No saved secret prefill');$n=$GLOBALS['enrollmentCalls'];
$page->setActionData([...$input,'api_key'=>'synthetic-ote-key','reason'=>'Enroll a sandbox account']);
$GLOBALS['enrollmentExpectedContext']='api';$GLOBALS['enrollmentExpectedTimeout']=10000;
$page->callMountedAction()->assertHasNoActionErrors()->assertNotified('Account connected')->assertSet('mountedActions',[]);
$page->assertActionDoesNotExist($action('enroll_sandbox',$s));unset($page);gc_collect_cycles();
same($n+1,$GLOBALS['enrollmentCalls'],'Staff enrollment exactly one OTE read');$a=Account::where('server_id',$s->id)->sole();$binding=\Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings::binding($a);
expect(NameSiloSandbox::enrolled($a),'Distinct local enrollment identity');
foreach(['sandbox@example.test','synthetic-ote-key','123','456','789','999','9876.54'] as $substitute){expect($a->stable_identity!==$substitute,'No identity substitute');}
same('test',$a->environment,'Fixed sandbox environment');same(false,$a->processing_enabled,'Processing starts off');same(null,$a->live_site,'No live site');
$s->update(['enabled'=>false]);$unavailableSetup=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$s->id])->assertSee('Not connected')->assertSee('Off in Paymenter')->assertDontSee('not a current OTE enrollment');unset($unavailableSetup);gc_collect_cycles();$s->update(['enabled'=>true]);
expect(!app(RuntimePorts::class)->accepted($a),'No installed write ports');
$refuse(fn()=>$bindings->requireProcessing($binding),'Processing gate');$refuse(fn()=>$bindings->reader($s->id),'Domain reads separately composed');
same(0,Paymenter\Extensions\Servers\Domains\Models\Tld::where('server_id',$binding->serverId)->whereNotNull('catalogue_facts')->count(),'No inherited provider facts');
same(0,Paymenter\Extensions\Servers\Domains\Models\Domain::where('server_id',$s->id)->count(),'No inherited holdings');
same(0,Paymenter\Extensions\Servers\Domains\Models\Operation::count(),'No inherited operations');
foreach($s->settings()->whereIn('key',[NameSiloSandbox::KEY,'domains_credentials','domains_verified_credentials'])->get() as $setting){
    expect($setting->encrypted,'Encrypted before first save');foreach(['sandbox@example.test','synthetic-ote-key','9876.54'] as $secret){expect(!str_contains($setting->getRawOriginal('value'),$secret),'Encrypted at rest');}
}
$facts=json_decode($s->settings()->where('key',NameSiloSandbox::KEY)->sole()->value,true);
same(false,$facts['provider_confirmed_account'],'Stored ownership disclaimer');same(true,$facts['authenticated_ote_key'],'Stored authentication fact');same(hash('sha256','synthetic-ote-key'),$facts['key_fingerprint'],'Fixed key fingerprint');
same('matched',$bindings->configurationStatus($s->id),'Enrolled sandbox API connection remains matched');
$page=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$s->id])->assertSeeInOrder(['API connection','OK'])->assertDontSee('Verified')->assertDontSee('OTE only')->assertDontSee('NameSilo did not confirm which account this key belongs to.')->assertDontSee('synthetic-ote-key')->assertDontSee('9876.54');unset($page);gc_collect_cycles();
$configurePage=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$s->id])->mountAction($action('configure',$s))->assertActionMounted($action('configure',$s));
expect($configurePage->instance()->getMountedAction()->getModalDescription()!==\Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions::description('configure'),'NameSilo has its own connection description');
$configurePage->setActionData(['registrar'=>'enom']);same(\Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions::description('configure'),$configurePage->instance()->getMountedAction()->getModalDescription(),'Changing registrar updates description');
unset($configurePage);gc_collect_cycles();
// A separate read works without processing or acceptance. It is not ownership proof.
ObservationSchema::install();\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeSchema::install();
$GLOBALS['enrollmentExpectedTimeout']=10000;
foreach (['code_113'=>'address','code_110'=>'key','html'=>null] as $mode=>$refusal) {
    $GLOBALS['enrollmentMode']=$mode;
    checkConnectionRefusal($staff,$s->id,'NameSilo',$refusal);
    $balanceClock->instant=$balanceClock->now()->modify('+5 seconds');
}
$GLOBALS['enrollmentMode']='ok';
$n=$GLOBALS['enrollmentCalls'];$probePage=Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$s->id])->mountAction($action('probe',$s));
$probePage->assertActionEnabled($action('probe',$s))->setActionData(['reason'=>'Check sandbox balance'])->callMountedAction()
    ->assertHasNoActionErrors()->assertNotified('Connection works')->assertSet('mountedActions',[]);
same($n+1,$GLOBALS['enrollmentCalls'],'Separate balance probe reaches OTE');
same('/api/getAccountBalance',$GLOBALS['enrollmentLastRead']['path']??null,'Separate balance request route');
same('ok',$GLOBALS['enrollmentLastRead']['mode']??null,'Separate balance request fixture mode');
same(true,$GLOBALS['enrollmentLastRead']['key_valid']??null,'Separate balance uses the enrolled key');
same(Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\Outcome::Success,
    (new Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\ResponseParser)->parse($GLOBALS['enrollmentLastRead']['body']??'',Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Api\RegistrarRequest::balance(),'synthetic-ote-key')->outcome,
    'Separate balance reply shape');
unset($probePage);gc_collect_cycles();
$balanceClock->instant=$balanceClock->now()->modify('+5 seconds');
$balanceService=new RegistrarBalances($bindings,$balanceClock,app(Paymenter\Extensions\Servers\Domains\Contracts\ReadLimiter::class));
$GLOBALS['enrollmentExpectedContext']='apibatch';
$GLOBALS['enrollmentExpectedTimeout']=25000;
Log::shouldNotHaveReceived('warning');Log::shouldNotHaveReceived('error');
// The price fill for TLDs for sale has its own daily turn, so mark it done to watch only the balance read.
DB::table('domains_accounts')->where(['server_id'=>$s->id])->update(['offer_feed_tried_at'=>$balanceClock->now()->getTimestamp(),'offer_work'=>json_encode(['feed_due'=>$balanceClock->now()->getTimestamp()+86400])]);
$n=$GLOBALS['enrollmentCalls'];app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class)->tick();same($n+1,$GLOBALS['enrollmentCalls'],'First runtime tick sends one scheduled OTE balance read');
same('/apibatch/getAccountBalance',$GLOBALS['enrollmentLastRead']['path']??null,'Scheduled runtime read uses the OTE batch balance route');
$n=$GLOBALS['enrollmentCalls'];app(\Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork::class)->tick();same($n,$GLOBALS['enrollmentCalls'],'Following runtime tick does not repeat the daily balance read');
$balanceRow=fixtureBalance((int) $s->id);same('daily',$balanceRow->source,'Scheduled read records its source');same(null,$balanceRow->last_error_code,'Scheduled OTE read stays healthy');
$GLOBALS['enrollmentExpectedContext']='api';
$balanceClock->instant=$balanceClock->now()->modify('+2 seconds');$n=$GLOBALS['enrollmentCalls'];same('refreshed',$balanceService->refresh($s->id),'Manual refresh uses the enrolled OTE balance composition');
same($n+1,$GLOBALS['enrollmentCalls'],'Manual refresh makes one OTE read');same('manual',fixtureBalance((int) $s->id)->source,'Manual read records its source');
same(null,RegistrarBalances::facts($a,$balanceClock->now())['cause'],'Successful scheduler and refresh keep balance status healthy');
$GLOBALS['enrollmentExpectedContext']='api';
Livewire::actingAs($staff)->test(RegistrarAccount::class,['account'=>$s->id])->assertSee('Add funds')->assertSeeHtml('https://ote.namesilo.com/cart/add-funds')->assertDontSee('www.namesilo.com');
$n=$GLOBALS['enrollmentCalls'];$refuse(fn()=>$attempt(['api_key'=>'synthetic-ote-key']),'Duplicate key must use original enrollment');same($n,$GLOBALS['enrollmentCalls'],'Duplicate key refuses before read');
// A key check NameSilo does not confirm saves no account and no credentials.
$GLOBALS['enrollmentExpectedTimeout']=10000;$unconfirmed=$fresh();$n=$GLOBALS['enrollmentCalls'];
$refuse(fn()=>$attempt(['api_key'=>'wrong-key'],$unconfirmed),'Wrong key');
same([$n+1,0,0],[$GLOBALS['enrollmentCalls'],Account::where('server_id',$unconfirmed->id)->count(),$unconfirmed->settings()->whereIn('key',[NameSiloSandbox::KEY,'domains_credentials','domains_verified_credentials'])->count()],
    'An unconfirmed key check saves no account and no credentials');
// A server that still holds data refuses enrollment before any key check.
$retained=$fresh();DB::table('domains_tlds')->insert(['server_id'=>$retained->id,'registrar_key'=>'namesilo','account_fingerprint'=>str_repeat('a',64),'tld'=>'example.test']);
$n=$GLOBALS['enrollmentCalls'];$refuse(fn()=>$attempt([],$retained),'Retained data');
same([$n,0],[$GLOBALS['enrollmentCalls'],Account::where('server_id',$retained->id)->count()],'A server that still holds data refuses before the key check');
