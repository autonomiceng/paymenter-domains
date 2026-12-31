<?php
// Staff settings pages refuse staff without domain rights. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/doh-environment.php';
require __DIR__.'/Support/dns-template.php';
use Illuminate\Support\Facades\{Auth,Route};
use Livewire\Livewire;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Http\Request;
use Paymenter\Extensions\Servers\Domains\Admin\Support\StaffStyles;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{DnsResolver,DomainSettings,RegistrarSetup,WhatYouSell};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{RoutingProfileResource,TldResource};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites as Writes;
require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';extract(dnsFixture());staffPanel();$panel=Filament::getCurrentPanel();
$resources=[TldResource::class,RoutingProfileResource::class,\App\Admin\Resources\FailedJobResource::class];$pages=[DnsResolver::class,RegistrarSetup::class,WhatYouSell::class];$panel->resources($resources)->pages($pages);
Route::name('filament.admin.')->prefix($panel->getPath())->group(function()use($resources,$pages,$panel){foreach([...$resources,...$pages] as$r){$r::registerRoutes($panel);}});app('router')->getRoutes()->refreshNameLookups();

// Settings and the DNS resolver page open only for staff with domain rights.
$viewer=staffUser([Staff::VIEW,Writes::VIEW]);$manager=staffUser([Staff::VIEW,Writes::VIEW,Writes::MANAGE]);Auth::setUser($manager);
Livewire::actingAs(staffUser([]))->test(DomainSettings::class)->assertForbidden();
Livewire::actingAs(staffUser([]))->test(DnsResolver::class)->assertForbidden();
Livewire::actingAs(staffUser([Staff::VIEW]))->test(DnsResolver::class)->assertRedirect(DomainSettings::getUrl());

StaffStyles::boot();
$style = (string) FilamentView::renderHook(PanelsRenderHook::STYLES_AFTER);
$dom = new DOMDocument();
@$dom->loadHTML($style);
$links = (new DOMXPath($dom))->query('//link[@rel="stylesheet"]');
same(1, $links->length, 'The staff sheet is linked once');
same(0, $dom->getElementsByTagName('style')->length, 'The staff sheet uses a cacheable resource');
$asset = app('router')->dispatch(Request::create($links->item(0)->getAttribute('href')));
same(200, $asset->getStatusCode(), 'The staff stylesheet URL works without a session');
expect(str_starts_with($asset->headers->get('Content-Type'), 'text/css'), 'The stylesheet is served as CSS');
foreach (['public', 'immutable', 'max-age=31536000'] as $directive) {
    expect(str_contains($asset->headers->get('Cache-Control'), $directive), 'The versioned sheet is cached: '.$directive);
}
expect($asset->getContent() !== '' && str_contains($links->item(0)->getAttribute('href'), hash('sha256', $asset->getContent())),
    'The stylesheet URL changes when its served bytes change');

$nativeSuccessful=true; echo "Staff settings pages refuse staff without rights.\n";
