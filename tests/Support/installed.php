<?php
// Native discovery in a disposable application only. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\{AccountVerifier,Clock};
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Capabilities,Disposition,DriverResult,Environment,Evidence,Money,ResultReason,SendState};
use Paymenter\Extensions\Servers\Domains\Domains;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Tests\{FakeClock,FakeRegistrar};
function installedPanel(): void
{
    PHPUnit\TextUI\Configuration\Registry::init((new PHPUnit\TextUI\CliArguments\Builder)->fromParameters([]),PHPUnit\TextUI\XmlConfiguration\DefaultConfiguration::create());
    $dir=base_path('extensions/Servers');if(!is_dir($dir)){mkdir($dir,0700,true);}
    if(!file_exists($dir.'/Domains')){symlink(dirname(__DIR__,2).'/Domains',$dir.'/Domains');}
    $panel=(new App\Providers\Filament\AdminPanelProvider(app()))->panel(Filament\Panel::make());
    app(Filament\PanelRegistry::class)->register($panel);
    require base_path('vendor/filament/filament/routes/web.php');
    app('router')->getRoutes()->refreshNameLookups();app('router')->getRoutes()->refreshActionLookups();
    Filament\Facades\Filament::setCurrentPanel($panel);
    Qirolab\Theme\Theme::set('default','default');
}

function serverSettingsReject(callable $call): void
{
    $refused=false;try{$call();}catch(DomainException|Illuminate\Validation\ValidationException $e){$refused=true;}
    expect($refused,'Unsafe native account mutation must refuse at line '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0]['line']);
}
/** Synthetic account and native panel setup shared by the two settings page tests. */
function nativeSettingsFixture(): array
{
    $registry=new RegistrarRegistry;$io=(object)['verifications'=>0,'readers'=>0];
    $verifier=new class($io) implements AccountVerifier {
        public function __construct(private object $io) {}
        public function verify(Environment $env,#[SensitiveParameter] array $c): string
        {
            same(0,DB::transactionLevel(),'Identity verification outside native save transaction');$this->io->verifications++;
            return str_starts_with($c['token']??$c['api_key'],'PRIVATE-WRONG')?'other-account':(isset($c['uid'])?'synthetic-enom':'synthetic-namesilo');
        }
    };
    foreach(['enom'=>['uid','token'],'namesilo'=>['api_key']] as $key=>$fields){
        $registry->register($key,$fields,$verifier,static function(AccountBinding $b,array $c)use($io):FakeRegistrar {
            same(0,DB::transactionLevel(),'Reader factory outside locks');$io->readers++;
            return new FakeRegistrar($b,new Capabilities($b,[]),new DriverResult($b,Disposition::Accepted,SendState::Sent,ResultReason::Acknowledged,new Evidence(balance:new Money('42.17','USD'))));
        });
    }
    app()->instance(RegistrarRegistry::class,$registry);$bindings=new AccountBindings($registry);app()->instance(AccountBindings::class,$bindings);
    $clock=new FakeClock(new DateTimeImmutable('2026-10-19T12:00:00Z'));app()->instance(Clock::class,$clock);
    $entry=new Domains;$entry->boot();installedPanel();
    require_once app_path('Classes/helpers.php');
    $hot=storage_path('framework/domains-assets-hot');file_put_contents($hot,'http://assets.example.test');app(\Illuminate\Foundation\Vite::class)->useHotFile($hot);
    $permissions=[...array_keys(Staff::permissions()),'admin.servers.viewAny','admin.servers.view','admin.servers.create','admin.servers.update','admin.servers.delete'];
    $staff=staffUser($permissions);Auth::login($staff);
    $noNative=staffUser([Staff::VIEW]);$nativeOnly=staffUser(['admin.servers.viewAny','admin.servers.view','admin.servers.update']);
    return [$bindings,$clock,$io,$staff,$noNative,$nativeOnly];
}
