<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Installation\Runtime;
use Paymenter\Extensions\Servers\Domains\Money\Native\NativePaidHooks;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{CallConsumer, RegistrarFactories};
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Dns\DnsResolverSettings;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{NativePresenter, OwnedDomains};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationWork};
use Paymenter\Extensions\Servers\Domains\Installation\{FreshInstallation, Installation};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeWork;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget, RegistrarBalances};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{
    AcquisitionRetirement, CheckoutEligibility, InvoiceBinding, PayCheck,
};
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
use Paymenter\Extensions\Servers\Domains\Support\SystemClock;
use Illuminate\Support\Facades\{Event,Gate,Schedule,View};
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock,ReadLimiter};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Renewal\Reminders\Reminders;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSales;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\{NativeCancellation, NativeIdentity};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{
    HolderPricing, NativeCatalogue, PriceCatalogue, PricingRules,
};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeDomainGuard;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
final class Runtime
{
    private bool $booted=false;
    public static function register(): void
    {
        NativeIdentity::boot();$app=app();if($app->bound(self::class)){return;}
        $app->singleton(self::class);
        foreach([RegistrarRegistry::class,AccountBindings::class,PricingRules::class,PriceCatalogue::class,NativeCatalogue::class,
            CheckoutEligibility::class,CartAdmission::class,InvoiceBinding::class,HolderPricing::class,NativeDomainGuard::class,NativeServerGuard::class,
            Storefront::class,OwnedDomains::class,Installation::class,AccountReadBudget::class,ObservationWork::class,
            RegistrarBalances::class,Reminders::class,Refunds::class,PayCheck::class,RuntimeWork::class,RuntimePorts::class,NativePresenter::class] as $class){
            if(!$app->bound($class)){$app->singleton($class);}
        }
        if (!$app->bound(\Paymenter\Extensions\Servers\Domains\Contracts\DnsReader::class)) {
            $app->bind(\Paymenter\Extensions\Servers\Domains\Contracts\DnsReader::class,
                fn($a) => $a->make(DnsResolverSettings::class)->reader());
        }
        if(EnomSales::deploymentEnabled()){$app->singletonIf(TransferPrecheck::class);}
        if(!$app->bound(Clock::class)){$app->singleton(Clock::class,SystemClock::class);}
        $app->bindIf(\Paymenter\Extensions\Servers\Domains\Contracts\RenewalAuthority::class,\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\AutoPayAuthorization::class);
        if(!$app->bound(ReadLimiter::class)){$app->singleton(ReadLimiter::class,fn($a)=>new AccountReadBudget($a->make(Clock::class),AccountReadBudget::SEARCH_AND_BACKGROUND_LIMIT));}
        if(!$app->bound(OwnerPorts::class)){$app->singleton(OwnerPorts::class,fn($a)=>new OwnerPorts(fn($binding)=>$a->make(RuntimePorts::class)->management($binding)));}
        // Record discovery shares the accepted account/processing authority; ordinary domain reads remain independent.
        $app->singleton(DomainObservation::class,fn($a)=>new DomainObservation($a->make(AccountBindings::class),$a->make(Clock::class),
            $a->make(ReadLimiter::class),$a->make(OwnerPorts::class),static function(array $l)use($a):bool {
                try {
                    $a->make(AccountBindings::class)->requireProcessingLocked($l['server'],$l['account']);
                    return $a->make(RuntimePorts::class)->recordDiscoveryAccepted($l['account']);
                } catch (\Exception) { return false; }
            },static fn($binding)=>$a->make(RuntimePorts::class)->dedicatedObservationReader($binding)));
        $app->make(RuntimePorts::class)->registerInitialManagedRecordObservations(self::initialManagedRecordObservations(...));
        if (RegistrarFactories::bootstrap($app->make(RegistrarRegistry::class))) {
            $app->singleton(StaffSettingsWrites::class, fn($a)=>new StaffSettingsWrites($a->make(AccountBindings::class), true));
        }
        // Identity reads do not install accepted runtime ports or write senders.
        app(NativeServerGuard::class)->boot();
        $app->scoped(\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestReads::class);
        $app->scoped(\Paymenter\Extensions\Servers\Domains\Staff\Settings\BusinessSetting::class);
        $app->singleton(DomainManagement::class,fn($a)=>new DomainManagement($a->make(AccountBindings::class),$a->make(Clock::class)));
    }
    public static function initialManagedRecordObservations(?string $producer=null): void { self::observations()->tick(producer:$producer); }
    public static function observations(): ObservationWork|\Paymenter\Extensions\Servers\Domains\Catalogue\OfferScheduler
    { return \Paymenter\Extensions\Servers\Domains\Catalogue\OfferScheduler::routed() ?? throw new \DomainException(FreshInstallation::MESSAGE); }
    public static function limiter(?CallConsumer $consumer = null): ?ReadLimiter
    {
        $limiter = app()->bound(self::class) ? app(ReadLimiter::class) : null;
        return $consumer === CallConsumer::Storefront && $limiter instanceof AccountReadBudget ? $limiter->forSearch() : $limiter;
    }
    public static function management(\Paymenter\Extensions\Servers\Domains\Models\Domain $d,?DomainManagement $fallback): ?DomainManagement
    {if(!app()->bound(self::class)){return $fallback;}return app(RuntimePorts::class)->managementEngine(AccountBindings::binding(\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$d->server_id)->firstOrFail()));}
    public function boot(): void
    {
        if($this->booted){return;}$this->booted=true;
        View::addNamespace('domains',dirname(__DIR__, 2).'/resources/views');\Paymenter\Extensions\Servers\Domains\Admin\Support\ComplimentaryAccountSetting::boot();\Paymenter\Extensions\Servers\Domains\Admin\CustomerPage\CustomerAccountHold::boot();
        require dirname(__DIR__, 2).'/routes/web.php';require dirname(__DIR__, 2).'/routes/owned.php';
        app(NativeServerGuard::class)->boot();app(NativeDomainGuard::class)->boot();
        NativeCancellation::boot();AcquisitionRetirement::boot();\Paymenter\Extensions\Servers\Domains\Contracts\Notices::boot();PayCheck::boot();\Paymenter\Extensions\Servers\Domains\Admin\Support\NativeEditorNotice::boot();\Paymenter\Extensions\Servers\Domains\Admin\Support\SellToolbar::boot();\Paymenter\Extensions\Servers\Domains\Admin\Support\TableMenus::boot();\Paymenter\Extensions\Servers\Domains\Admin\Support\PricingEditorNotice::boot();\Paymenter\Extensions\Servers\Domains\Admin\Support\DemoTag::boot();\Paymenter\Extensions\Servers\Domains\Admin\Support\StaffStyles::boot();
        foreach([\Paymenter\Extensions\Servers\Domains\Console\ClearNativeExpiry::class,\Paymenter\Extensions\Servers\Domains\Console\LedgerCheck::class,\Paymenter\Extensions\Servers\Domains\Console\PriceMatch::class] as $command){
            \Illuminate\Console\Application::starting(static fn($console)=>$console->resolve($command));}
        app(CartAdmission::class)->boot();app(InvoiceBinding::class)->boot();\Paymenter\Extensions\Servers\Domains\Admin\Support\DialogFooter::boot();
        Event::listen('permissions',fn()=>Staff::permissions());
        Event::listen('navigation',fn()=>['name'=>'Domains','url'=>route('domains.domains.search'),'icon'=>'ri-global','priority'=>12,'spa'=>false,
            'children'=>[['name'=>'Register a domain','url'=>route('domains.domains.search'),'spa'=>false],['name'=>'Transfer a domain','url'=>route('domains.domains.transfer'),'spa'=>false],['name'=>'Domain prices','url'=>route('domains.domains.pricing'),'spa'=>false]]]);
        Event::listen('navigation.dashboard',fn()=>['name'=>'Domains','url'=>route('domains.domains.index'),'icon'=>'ri-global','priority'=>12,'spa'=>false]);
        foreach(['Domain','Operation'] as $model){Gate::policy('Paymenter\\Extensions\\Servers\\Domains\\Models\\'.$model,'Paymenter\\Extensions\\Servers\\Domains\\Policies\\'.$model.'Policy');}
        NativePaidHooks::boot();
        app()->booted(static function():void {foreach(NativePaidHooks::notices()as$feature=>$notice){if($notice!=='Available'){
            HookDiagnostics::unavailable($feature,$notice,$feature==='Start after payment'?[\App\Events\Invoice\Paid::class]:NativePaidHooks::serviceMissing());}}});
        Schedule::call(static function():void {\Paymenter\Extensions\Servers\Domains\Jobs\RunRuntime::dispatch();})->name('domains-runtime')->everyMinute()->withoutOverlapping(15)->onOneServer();
    }
}
