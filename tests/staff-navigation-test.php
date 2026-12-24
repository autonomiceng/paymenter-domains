<?php
// Staff navigation, the Domains and Settings areas with their tabs, the DNS resolver row. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/doh-environment.php';
require __DIR__.'/Support/dns-template.php';
use Illuminate\Support\Facades\{Auth,DB,Route};
use Livewire\Livewire;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\{DnsResolver,DomainSettings,RegistrarAccount,RegistrarBalances,RegistrarSetup,WhatYouSell};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource,OperationResource,RoutingProfileResource,TldResource};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Dns\{DnsResolverSettings, DohEndpoint};
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites as Writes;
require dirname(__DIR__).'/Domains/routes/web.php';require dirname(__DIR__).'/Domains/routes/owned.php';extract(dnsFixture());staffPanel();$panel=Filament::getCurrentPanel();
$resources=[TldResource::class,RoutingProfileResource::class,\App\Admin\Resources\FailedJobResource::class];$pages=[DnsResolver::class,RegistrarSetup::class,WhatYouSell::class];$panel->resources($resources)->pages($pages);
Route::name('filament.admin.')->prefix($panel->getPath())->group(function()use($resources,$pages,$panel){foreach([...$resources,...$pages] as$r){$r::registerRoutes($panel);}});app('router')->getRoutes()->refreshNameLookups();

// Three pages in one Domains group, in the planned order: Domains, TLDs & pricing, Settings. Registrar requests is a tab of
// Domains; Registrars and nameserver templates are tabs of Settings. Every other page leaves the menu but keeps its route.
$all=[DomainResource::class,OperationResource::class,TldResource::class,RegistrarSetup::class,RoutingProfileResource::class,
    RegistrarAccount::class,RegistrarBalances::class,DomainSettings::class,DnsResolver::class];
same([DomainResource::class,TldResource::class,DomainSettings::class],array_values(array_filter($all,fn($c)=>$c::shouldRegisterNavigation())),'Registrars, requests and nameserver templates have no menu item of their own');
$menu=array_values(array_filter($all,fn($c)=>$c::shouldRegisterNavigation()));usort($menu,fn($a,$b)=>[$a::getNavigationSort()??PHP_INT_MAX]<=>[$b::getNavigationSort()??PHP_INT_MAX]);
same([DomainResource::class,TldResource::class,DomainSettings::class],$menu,'Three staff pages in order');
foreach($menu as $c){same('Domains',$c::getNavigationGroup(),'One Domains group: '.$c);}
// Resource breadcrumbs read like the menu, not Filament's title-cased plural label.
foreach(array_filter($all,fn($c)=>is_subclass_of($c,\Filament\Resources\Resource::class)) as $c){same($c::getNavigationLabel(),$c::getBreadcrumb(),'Sentence-case breadcrumb: '.$c);}
same(count($menu),count(array_unique(array_map(fn($c)=>$c::getNavigationIcon(),$menu))),'Each staff page has its own icon');
// Current staff page addresses.
same(['domains','registrar-requests','tlds','registrars','nameserver-templates','domain-settings','dns-resolver'],
    [DomainResource::getSlug(),OperationResource::getSlug(),TldResource::getSlug(),RegistrarSetup::getSlug(),RoutingProfileResource::getSlug(),DomainSettings::getSlug(),DnsResolver::getSlug()],'Slugs name their pages');
Auth::setUser(staffUser([Staff::VIEW,Staff::COSTS]));
same(2,count(\Paymenter\Extensions\Servers\Domains\Admin\Support\StaffTabs::tldCatalogue('All TLDs',[])),'Pricing has two views');


$viewer=staffUser([Staff::VIEW,Writes::VIEW]);$manager=staffUser([Staff::VIEW,Writes::VIEW,Writes::MANAGE]);Auth::setUser($manager);
Livewire::actingAs(staffUser([]))->test(DomainSettings::class)->assertForbidden();
Livewire::actingAs(staffUser([]))->test(DnsResolver::class)->assertForbidden();
Livewire::actingAs(staffUser([Staff::VIEW]))->test(DnsResolver::class)->assertRedirect(DomainSettings::getUrl());

// Two areas: every tab page draws its area's tab row, each tab opens its own unchanged URL, and the page a URL opens
// marks its own tab, so a reload or a bookmark lands on the same tab. Shared rules opens first under Settings.
$tabs=fn($page)=>array_map(fn(NavigationItem $i)=>[$i->getUrl(),$i->isActive()],$page->instance()->getSubNavigation());
$areas=['domains'=>[DomainResource::getUrl('index'),OperationResource::getUrl('index')],'settings'=>[DomainSettings::getUrl(),RegistrarSetup::getUrl(),RoutingProfileResource::getUrl('index')]];
same(['/admin/domains','/admin/registrar-requests','/admin/domain-settings','/admin/registrars','/admin/nameserver-templates'],array_map(fn($u)=>parse_url($u,PHP_URL_PATH),array_merge(...array_values($areas))),'Tab URLs name their tabs');
same($areas['settings'][0],DomainSettings::getNavigationUrl(),'The Settings menu item opens the shared rules');
$open=[[\Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ListDomains::class,'domains',0],[OperationResource\Pages\ListOperations::class,'domains',1],
    [DomainSettings::class,'settings',0],[RegistrarSetup::class,'settings',1],[RoutingProfileResource\Pages\ListConfiguration::class,'settings',2]];
foreach($open as [$page,$area,$n]){
    $test=Livewire::actingAs($manager)->test($page)->assertSuccessful();
    same(array_map(fn($u,$i)=>[$u,$i===$n],$areas[$area],array_keys($areas[$area])),$tabs($test),'One tab row, its own tab marked: '.$page);
    // Tab pages carry no breadcrumb.
    same([],$test->instance()->getBreadcrumbs(),'No breadcrumb: '.$page);
}
// The tab row keeps one place across an area on a panel that sets none of its own.
foreach(array_keys($areas) as $area){
    same(1,count(array_unique(array_map(fn(array $row)=>$row[0]::getSubNavigationPosition()->value,array_filter($open,fn(array $row)=>$row[1]===$area)))),'One tab position in the area: '.$area);
}
same(\Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell::getSubNavigationPosition(),TldResource\Pages\ListTlds::getSubNavigationPosition(),'One tab position in TLDs & pricing');
same([],\Paymenter\Extensions\Servers\Domains\Admin\Support\StaffTabs::domains('outside'),'A destination outside the tabs has no tab row');
$marked=fn(string $menu,string $route)=>collect((array)$menu::getNavigationItemActiveRoutePattern())->contains(fn($p)=>\Illuminate\Support\Str::is($p,$route));
expect($marked(DomainResource::class,OperationResource::getRouteBaseName().'.index') && !$marked(DomainResource::class,DomainSettings::getRouteName()) && !$marked(DomainResource::class,TldResource::getRouteBaseName().'.index'),'Domains menu follows its tabs');
foreach([RegistrarSetup::getRouteName(),RegistrarAccount::getRouteName(),RoutingProfileResource::getRouteBaseName().'.view'] as $route){expect($marked(DomainSettings::class,$route)&&!$marked(DomainResource::class,$route),'Settings menu follows its tabs: '.$route);}
// Permissions stay per tab: staff who can't read DNS settings see Shared rules and Registrars, and no resolver there.
$plain=staffUser([Staff::VIEW]);
same([[$areas['settings'][0],true],[$areas['settings'][1],false]],$tabs(Livewire::actingAs($plain)->test(DomainSettings::class)),'No DNS rights, no nameserver templates tab');
same(null,panelRowText(Livewire::actingAs($plain)->test(DomainSettings::class)->html(),'DNS resolver'),'No DNS rights, no resolver row');
$settings=app(DnsResolverSettings::class);$edit=siteAction('resolver');
$tab=Livewire::actingAs($manager)->test(DomainSettings::class)->assertSuccessful();
// No saved resolver: checks use the server's resolver, so the row reads Server default with no warning, and the fix sits
// beside it once; nothing to test yet, no bootstrap IP.
$once=fn($test,string $copy)=>same(1,substr_count($test->html(),'aria-label="'.$copy.'"'),'One control: '.$copy);
$serverDefault=function($test):void{$row=settingsRowValue($test->html(),'DNS resolver');same([\Paymenter\Extensions\Servers\Domains\Presentation\Plain::ServerDefault->label(),null],[$row['word']??null,$row['tone']??null],'No saved resolver reads as the server default, with no tone');};
$serverDefault($tab);$tab->assertActionDoesNotExist(siteAction('check'));
expect(!str_contains((string)panelRowText($tab->html(),'DNS resolver'),\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label()),'No saved resolver has no missing state in its row');
$once($tab,'Edit DNS resolver');
$serverDefault(Livewire::actingAs($viewer)->test(DomainSettings::class)->assertSuccessful()->assertActionDoesNotExist(siteAction('check'))->assertDontSee('Edit DNS resolver'));
Livewire::actingAs($manager)->test(DomainSettings::class)->mountAction($edit)->setActionData(['resolver'=>'custom','host'=>'http://resolver.example.org','ip'=>'127.0.0.1'])->callMountedAction()->assertHasActionErrors(['host','ip']);
$form=Livewire::actingAs($manager)->test(DomainSettings::class)->mountAction($edit);
$form->setActionData(['resolver'=>'custom','host'=>DohEndpoint::HOST,'ip'=>DohEndpoint::IP])->callMountedAction()->assertHasNoActionErrors();
// Saved: the row holds Edit and Test; no Missing.
$saved=Livewire::actingAs($manager)->test(DomainSettings::class)->assertSee('cloudflare-dns.com')->assertSee(DohEndpoint::IP)->assertDontSee('Server default')
    ->assertActionVisible($edit)->assertActionVisible(siteAction('check'));
$once($saved,'Edit DNS resolver');
expect(!str_contains((string)panelRowText($saved->html(),'DNS resolver'),\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label()),'Saved resolver has no missing state in its row');
// An empty Suggested TLDs list is allowed: the page opens, the row reads None and Edit still works.
\Paymenter\Extensions\Servers\Domains\Storefront\Search\SuggestedEndings::save([]);
$none=Livewire::actingAs(staffUser(array_keys(Staff::permissions())))->test(DomainSettings::class)->assertSuccessful();
same(\Paymenter\Extensions\Servers\Domains\Presentation\Plain::None->label(),settingsRowValue($none->html(),'Suggested TLDs')['word']??null,'An empty Suggested TLDs list reads None');
$none->mountAction(siteAction('suggested_endings'))->setActionData(['endings'=>['.com']])->callMountedAction()->assertHasNoActionErrors();
same(['com'],\Paymenter\Extensions\Servers\Domains\Storefront\Search\SuggestedEndings::saved(),'Edit saves a list again after an empty one');
\App\Models\Setting::where('key',\Paymenter\Extensions\Servers\Domains\Storefront\Search\SuggestedEndings::KEY)->delete();
// Unreadable saved settings: Missing with its cause and the fix next to it.
\App\Models\Setting::where('key',DnsResolverSettings::KEY)->update(['value'=>'{']);
Livewire::actingAs($manager)->test(DomainSettings::class)->assertSee(\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label())->assertSee($settings->configuration()[1])->assertDontSee('Server default')->assertActionDoesNotExist(siteAction('check'))->assertSee('Edit DNS resolver');
// The server cannot use a custom resolver: the error notice and the server default, not Missing.
putenv('SSLKEYLOGFILE=/synthetic-disabled');$forced=Livewire::actingAs($manager)->test(DomainSettings::class)->assertSee($settings->configuration()[1])->assertSee('Server default')->assertActionDoesNotExist(siteAction('check'))->assertDontSee('Edit DNS resolver');expect(!str_contains((string)panelRowText($forced->html(),'DNS resolver'),\Paymenter\Extensions\Servers\Domains\Presentation\State::NotSet->label()),'Forced server resolver has no missing state in its row');putenv('SSLKEYLOGFILE');
$GLOBALS['domainsTestCurlMissing']=true;
same([null,'Install the PHP cURL extension to use a custom resolver.',true],$settings->configuration(),'Missing PHP cURL forces the server resolver');
Livewire::actingAs($manager)->test(DomainSettings::class)->assertSee($settings->configuration()[1])->assertSee('Server default')->assertActionDoesNotExist(siteAction('check'))->assertDontSee('Edit DNS resolver');
$GLOBALS['domainsTestCurlMissing']=false;

$nativeSuccessful=true; echo "Staff navigation and DNS resolver passed.\n";
