<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains;
use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Server;
use App\Models\Service;
use Illuminate\Support\Facades\{Auth, Cache};
use Paymenter\Extensions\Servers\Domains\Installation\Installer;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\CartAdmission;
#[ExtensionMeta(name: 'Domains', description: 'Sell and manage domains through supported registrars.', version: '0.1.0', author: 'Autonomic Engineering')]
class Domains extends Server
{
    public function boot(): void
    {
        Runtime::register(); app(Runtime::class)->boot();
    }
    public function installed(bool $checkOnly = false): void
    {
        Installer::requireCompatible();
        if ($checkOnly) { return; }
        Runtime::register(); Installer::installFresh(); \Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::ensure();
        // Paymenter loads a server extension only through a server record, so the first one comes with the installation.
        Cache::lock('domains-first-server', 60)->block(5, static fn () => \App\Models\Server::firstOrCreate(['extension' => 'Domains'], ['name' => 'Domains', 'type' => 'server', 'enabled' => true]));
    }
    public function upgraded($oldVersion = null): void { $this->installed(); }
    public function uninstalled(): void {} // Retain all ownership, billing and operation evidence.
    public function getConfig($values = []): array
    {
        Runtime::register();app(Installation\Runtime\NativeServerGuard::class)->boot();
        return [['name'=>'registrar_accounts','type'=>'placeholder','label'=>'Connect them in Domains → Settings → Registrars.']]; // Paymenter makes the heading from the name.
    }
    public function getProductConfig($values = []): array { return []; }
    public function getCheckoutConfig($product, $values = [], $settings = []): array
    { Runtime::register(); return app(CartAdmission::class)->fields($product); }
    public function enabled($record): void { $this->installed(); }
    public function disabled($record): void { Runtime::register(); app(Installation\Runtime\NativeServerGuard::class)->pause((int)$record->id); }
    public function updated($record): void {} // The model guard owns relevant lifecycle pauses.
    public function createServer(Service $service, $settings = [], $properties = []): array
    {
        try{app(Operations\Work\RuntimeWork::class)->service((int)$service->id);}
        catch(\Throwable $e){logger()->warning('Domains native wake deferred to scheduler.',['service_id'=>(int)$service->id,'exception_class'=>$e::class]);}
        return ['status'=>'Processing. View progress on the Domains page.'];
    }
    public function unsuspendServer(Service $service, $settings = [], $properties = []): array { return $this->createServer($service,$settings,$properties); }
    public function suspendServer(Service $service, $settings = [], $properties = []): array { return []; }
    public function terminateServer(Service $service, $settings = [], $properties = []): array { return []; }
    public function getActions(Service $service, $settings = [], $properties = []): array
    {
        $dto=Auth::user()?app(Holding\Customer\NativePresenter::class)->service(Auth::user(),(int)$service->id):null;
        return $dto ? [['type'=>'button','label'=>'Manage domain','url'=>$dto->actions['show']],['type'=>'text','label'=>'Domain status','text'=>$dto->status]] : [];
    }
}
