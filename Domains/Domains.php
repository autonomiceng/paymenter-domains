<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Installation\Installer;
use Paymenter\Extensions\Servers\Domains\Services\{CartAdmission,Runtime};
#[ExtensionMeta(name: 'Domains', description: 'Sell and manage domains through supported registrars.', version: '0.1.0', author: 'Autonomic Engineering')]
class Domains extends Server
{
    public function boot(bool $testConsoleOnly = false): void
    {
        if ($testConsoleOnly) { \Paymenter\Extensions\Servers\Domains\Console\TestConsole::register(); return; }
        Runtime::register(); app(Runtime::class)->boot();
    }
    public function installed(bool $checkOnly = false): void
    {
        Installer::requireCompatible();
        if ($checkOnly) { return; }
        Runtime::register(); Installer::installFresh(); \Paymenter\Extensions\Servers\Domains\Services\SiteDnsDefault::ensure();
    }
    public function upgraded($oldVersion = null): void { $this->installed(); }
    public function uninstalled(): void {} // Retain all ownership, billing and operation evidence.
    public function getConfig($values = []): array
    {
        Runtime::register();app(Services\NativeServerGuard::class)->boot();
        return [['name'=>SettingsInventory::SETUP_NOTE,'type'=>'placeholder','label'=>'Connect accounts and choose TLDs in Domains → Registrars. Staff who can edit servers can see saved credentials.']];
    }
    public function getProductConfig($values = []): array { return []; }
    public function getCheckoutConfig($product, $values = [], $settings = []): array
    { Runtime::register(); return app(CartAdmission::class)->fields($product); }
    public function enabled($record): void { $this->installed(); }
    public function disabled($record): void { Runtime::register(); app(Services\NativeServerGuard::class)->pause((int)$record->id); }
    public function updated($record): void {} // The model guard owns relevant lifecycle pauses.
    public function createServer(Service $service, $settings = [], $properties = []): array
    {
        try{app(Services\RuntimeWork::class)->service((int)$service->id);}
        catch(\Throwable $e){logger()->warning('Domains native wake deferred to scheduler.',['service_id'=>(int)$service->id,'exception_class'=>$e::class]);}
        return ['status'=>'Processing. View progress on the Domains page.'];
    }
    public function unsuspendServer(Service $service, $settings = [], $properties = []): array { return $this->createServer($service,$settings,$properties); }
    public function suspendServer(Service $service, $settings = [], $properties = []): array { return []; }
    public function terminateServer(Service $service, $settings = [], $properties = []): array { return []; }
    public function getActions(Service $service, $settings = [], $properties = []): array
    {
        $dto=Auth::user()?app(Services\NativePresenter::class)->service(Auth::user(),(int)$service->id):null;
        return $dto ? [['type'=>'button','label'=>'Manage domain','url'=>$dto->actions['show']],['type'=>'text','label'=>'Domain status','text'=>$dto->status]] : [];
    }
}
