<?php
// Staff settings pages refuse staff without domain rights. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/doh-environment.php';
require __DIR__.'/Support/dns-template.php';
use Illuminate\Support\Facades\{Auth,DB,Route};
use Livewire\Livewire;
use Filament\Facades\Filament;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{DnsResolver,DomainSettings,RegistrarAccount,RegistrarBalances,RegistrarSetup,WhatYouSell};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource,OperationResource,RoutingProfileResource,TldResource};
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

$nativeSuccessful=true; echo "Staff settings pages refuse staff without rights.\n";
