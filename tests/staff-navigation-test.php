<?php
// Staff navigation, the one Domains area with its tabs, the DNS resolver settings tab. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/doh-environment.php';
require __DIR__.'/Support/dns-template.php';
use Illuminate\Support\Facades\{Auth,DB,Route};
use Livewire\Livewire;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{ActivationStatus,DnsResolver,DomainSettings,RegistrarAccount,RegistrarBalances,RegistrarSetup,WhatYouSell};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource,OperationResource,RoutingProfileResource,TldResource};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Dns\{DnsResolverSettings, DohEndpoint};
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites as Writes;
require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';extract(dnsFixture());staffPanel();$panel=Filament::getCurrentPanel();
$resources=[TldResource::class,RoutingProfileResource::class,\App\Admin\Resources\FailedJobResource::class];$pages=[DnsResolver::class,RegistrarSetup::class,WhatYouSell::class];$panel->resources($resources)->pages($pages);
Route::name('filament.admin.')->prefix($panel->getPath())->group(function()use($resources,$pages,$panel){foreach([...$resources,...$pages] as$r){$r::registerRoutes($panel);}});app('router')->getRoutes()->refreshNameLookups();

// Three pages in one Domains group, in the planned order; DNS templates and Settings are tabs of Domains (Ilya, decision 1).
// Every other page leaves the menu but keeps its route.
$all=[DomainResource::class,OperationResource::class,TldResource::class,RegistrarSetup::class,RoutingProfileResource::class,
    RegistrarAccount::class,RegistrarBalances::class,ActivationStatus::class,DomainSettings::class,DnsResolver::class];
same([DomainResource::class,TldResource::class,RegistrarSetup::class],array_values(array_filter($all,fn($c)=>$c::shouldRegisterNavigation())),'Settings and DNS templates have no menu item of their own');
$menu=array_values(array_filter($all,fn($c)=>$c::shouldRegisterNavigation()));usort($menu,fn($a,$b)=>[$a::getNavigationSort()??PHP_INT_MAX]<=>[$b::getNavigationSort()??PHP_INT_MAX]);
same([DomainResource::class,RegistrarSetup::class,TldResource::class],$menu,'Three staff pages in order');
foreach($menu as $c){same('Domains',$c::getNavigationGroup(),'One Domains group: '.$c);}
// Resource breadcrumbs read like the menu, not Filament's title-cased plural label.
foreach(array_filter($all,fn($c)=>is_subclass_of($c,\Filament\Resources\Resource::class)) as $c){same($c::getNavigationLabel(),$c::getBreadcrumb(),'Sentence-case breadcrumb: '.$c);}
same(count($menu),count(array_unique(array_map(fn($c)=>$c::getNavigationIcon(),$menu))),'Each staff page has its own icon');
// Current staff page addresses.
same(['domains','registrar-requests','tlds','registrars','dns-templates','domain-settings','dns-resolver'],
    [DomainResource::getSlug(),OperationResource::getSlug(),TldResource::getSlug(),RegistrarSetup::getSlug(),RoutingProfileResource::getSlug(),DomainSettings::getSlug(),DnsResolver::getSlug()],'Slugs name their pages');
Auth::setUser(staffUser([Staff::VIEW,Staff::COSTS]));
same(2,count(\Paymenter\Extensions\Servers\Domains\Admin\Support\StaffTabs::tldCatalogue('All TLDs',[])),'Pricing has two views');


$viewer=staffUser([Staff::VIEW,Writes::VIEW]);$manager=staffUser([Staff::VIEW,Writes::VIEW,Writes::MANAGE]);Auth::setUser($manager);
Livewire::actingAs(staffUser([]))->test(DomainSettings::class)->assertForbidden();
Livewire::actingAs(staffUser([]))->test(DnsResolver::class)->assertForbidden();
Livewire::actingAs(staffUser([Staff::VIEW]))->test(DnsResolver::class)->assertRedirect(DomainSettings::getUrl());

// One Domains area (Ilya, decision 1): every tab page draws the same tab row, each tab opens its own unchanged URL, and the
// page a URL opens marks its own tab, so a reload or a bookmark lands on the same tab.
$tabs=fn($page)=>array_map(fn(NavigationItem $i)=>[$i->getUrl(),$i->isActive()],$page->instance()->getSubNavigation());
$area=[DomainResource::getUrl('index'),RoutingProfileResource::getUrl('index'),DomainSettings::getUrl()];
same(['/admin/domains','/admin/dns-templates','/admin/domain-settings'],array_map(fn($u)=>parse_url($u,PHP_URL_PATH),$area),'Tab URLs name their tabs');
$open=['index'=>\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains::class,'templates'=>RoutingProfileResource\Pages\ListConfiguration::class,'settings'=>DomainSettings::class];
foreach(array_values($open) as $n=>$page){
    $test=Livewire::actingAs($manager)->test($page)->assertSuccessful();
    same(array_map(fn($u,$i)=>[$u,$i===$n],$area,array_keys($area)),$tabs($test),'One tab row, its own tab marked: '.$page);
    same(1,count(array_filter($test->instance()->getSubNavigation(),fn($item)=>$item->isActive())),'Exactly one destination selected');
    // Tab pages carry no breadcrumb, like Domains and Registrars.
    same([],$test->instance()->getBreadcrumbs(),'No breadcrumb: '.$page);
}
same([],\Paymenter\Extensions\Servers\Domains\Admin\Support\StaffTabs::domains('outside'),'A destination outside the tabs has no tab row');
$marked=fn(string $route)=>collect((array)DomainResource::getNavigationItemActiveRoutePattern())->contains(fn($p)=>\Illuminate\Support\Str::is($p,$route));
expect($marked(RoutingProfileResource::getRouteBaseName().'.index') && $marked(DomainSettings::getRouteName()) && !$marked(TldResource::getRouteBaseName().'.index'),'Domains menu follows its tabs');
// Permissions stay per tab: staff who can't read DNS settings see Domains and Settings, and no resolver there.
$plain=staffUser([Staff::VIEW]);
same([[$area[0],true],[$area[2],false]],$tabs(Livewire::actingAs($plain)->test($open['index'])),'No DNS rights, no DNS templates tab');
same(null,panelRowText(Livewire::actingAs($plain)->test(DomainSettings::class)->html(),'Resolver'),'No DNS rights, no resolver row');
$settings=app(DnsResolverSettings::class);$edit=siteAction('resolver');
$tab=Livewire::actingAs($manager)->test(DomainSettings::class)->assertSuccessful();
// No saved resolver: checks use the server's resolver, so the row reads Server default with no warning, and the fix sits
// beside it once; nothing to test yet, no bootstrap IP.
$once=fn($test,string $copy)=>same(1,substr_count($test->html(),'aria-label="'.$copy.'"'),'One control: '.$copy);
$serverDefault=function($test):void{$row=settingsRowValue($test->html(),'Resolver');same([\Paymenter\Extensions\Servers\Domains\Presentation\Plain::ServerDefault->label(),null],[$row['word']??null,$row['tone']??null],'No saved resolver reads as the server default, with no tone');};
$serverDefault($tab);$tab->assertActionDoesNotExist(siteAction('check'));
expect(!str_contains((string)panelRowText($tab->html(),'Resolver'),\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label()),'No saved resolver has no missing state in its row');
$once($tab,'Edit Resolver');
$serverDefault(Livewire::actingAs($viewer)->test(DomainSettings::class)->assertSuccessful()->assertActionDoesNotExist(siteAction('check'))->assertDontSee('Edit Resolver'));
Livewire::actingAs($manager)->test(DomainSettings::class)->mountAction($edit)->setActionData(['resolver'=>'custom','host'=>'http://resolver.example.org','ip'=>'127.0.0.1'])->callMountedAction()->assertHasActionErrors(['host','ip']);
$form=Livewire::actingAs($manager)->test(DomainSettings::class)->mountAction($edit);
$form->setActionData(['resolver'=>'custom','host'=>DohEndpoint::HOST,'ip'=>DohEndpoint::IP])->callMountedAction()->assertHasNoActionErrors();
// Saved: the row holds Edit and Test; no Missing.
$saved=Livewire::actingAs($manager)->test(DomainSettings::class)->assertSee('cloudflare-dns.com')->assertSee(DohEndpoint::IP)->assertDontSee('Server default')
    ->assertActionVisible($edit)->assertActionVisible(siteAction('check'));
$once($saved,'Edit Resolver');
expect(!str_contains((string)panelRowText($saved->html(),'Resolver'),\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label()),'Saved resolver has no missing state in its row');
// Unreadable saved settings: Missing with its cause and the fix next to it.
\App\Models\Setting::where('key',DnsResolverSettings::KEY)->update(['value'=>'{']);
Livewire::actingAs($manager)->test(DomainSettings::class)->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label())->assertSee($settings->configuration()[1])->assertDontSee('Server default')->assertActionDoesNotExist(siteAction('check'))->assertSee('Edit Resolver');
// The server cannot use a custom resolver: the error notice and the server default, not Missing.
putenv('SSLKEYLOGFILE=/synthetic-disabled');$forced=Livewire::actingAs($manager)->test(DomainSettings::class)->assertSee($settings->configuration()[1])->assertSee('Server default')->assertActionDoesNotExist(siteAction('check'))->assertDontSee('Edit Resolver');expect(!str_contains((string)panelRowText($forced->html(),'Resolver'),\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label()),'Forced server resolver has no missing state in its row');putenv('SSLKEYLOGFILE');
$GLOBALS['domainsTestCurlMissing']=true;
same([null,'Install the PHP cURL extension to use a custom resolver.',true],$settings->configuration(),'Missing PHP cURL forces the server resolver');
Livewire::actingAs($manager)->test(DomainSettings::class)->assertSee($settings->configuration()[1])->assertSee('Server default')->assertActionDoesNotExist(siteAction('check'))->assertDontSee('Edit Resolver');
$GLOBALS['domainsTestCurlMissing']=false;

$nativeSuccessful=true; echo "Staff navigation and DNS resolver passed.\n";
