<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use App\Models\{Server,Setting};
use Illuminate\Support\Facades\{DB,Route};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings;
use Paymenter\Extensions\Servers\Domains\Models\{Account,DnsTemplate};
use Paymenter\Extensions\Servers\Domains\Installation\Installation;
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
// Native lifecycle, encrypted account bindings and rendered Missing rows need the real installed fixture.
$entry=new \Paymenter\Extensions\Servers\Domains\Domains([]);$entry->installed();
$staff=staffUser(['admin.domains.view','admin.domains.dns.view','admin.domains.dns.manage']);
staffPanel();$panel=\Filament\Facades\Filament::getCurrentPanel();$panel->resources([RoutingProfileResource::class]);
Route::name('filament.admin.')->prefix($panel->getPath())->group(fn()=>RoutingProfileResource::registerRoutes($panel));
app('router')->getRoutes()->refreshNameLookups();
$connect=static function(string $registrar):void {
    $server=Server::create(['name'=>'Synthetic '.$registrar,'extension'=>'Domains','type'=>'server','enabled'=>true]);
    Account::withVerifiedBindingWrite(fn()=>Account::create(['server_id'=>$server->id,'registrar_key'=>$registrar,
        'environment'=>'test','stable_identity'=>'synthetic-'.$registrar,'processing_enabled'=>false]));
};
$names=static fn(int $n)=>array_map(fn($i)=>sprintf('ns%02d.seed.test',$i),range(1,$n));
// A name is used once, so the next seed needs the last one gone.
$unset=static function():void { fixtureClearBusinessChoice(SiteDnsDefault::KEY);DnsTemplate::query()->delete(); };
$reject=static function(int $n,string $rule)use($names,$staff):void {
    config(['domains.site_dns_default.nameservers'=>$names($n)]);
    $before=[DnsTemplate::count(),DB::table('domains_events')->count()];
    app(Installation::class)->install();
    same(null,SiteDnsDefault::profile(),'Normal installation refuses an incompatible deployment default: '.$rule);
    same(null,fixtureBusinessRaw(SiteDnsDefault::KEY),'Rejected deployment leaves the default unset');
    same($before,[DnsTemplate::count(),DB::table('domains_events')->count()],'Rejected deployment creates no template or audit');
    $html=Livewire::actingAs($staff)->test(DomainSettings::class)->assertSee($rule)->html();
    same(State::NotSet->label(),panelRowValue($html,'Default nameservers'),'Rejected seed reads Not set');
    unset($html);gc_collect_cycles();gc_mem_caches();
};
$connect('namesilo');
// This staff user cannot change the default nameservers, so the page keeps the cause and names who can fix it.
$reject(1,'NameSilo takes 2 to 13 nameservers. Ask staff who can change the default nameservers.');
$reject(14,'Deployment DNS default lists more than 13 nameservers. Ask staff who can change the default nameservers.');
config(['domains.site_dns_default.nameservers'=>$names(13)]);app(Installation::class)->install();
$seeded=SiteDnsDefault::profile();same($names(13),$seeded?->nameservers,'NameSilo accepts its upper limit at installation');
$count=DnsTemplate::count();$audit=DB::table('domains_events')->count();
config(['domains.site_dns_default.nameservers'=>$names(1)]);app(Installation::class)->install();
same($seeded->id,SiteDnsDefault::profile()?->id,'Configuration never replaces a saved choice');
same([$count,$audit],[DnsTemplate::count(),DB::table('domains_events')->count()],'Repeated installation remains idempotent');
$unset();$connect('enom');
foreach([1,13]as$n){$reject($n,'Enom takes 2 to 12 nameservers. Ask staff who can change the default nameservers.');}
foreach([2,12]as$n){
    config(['domains.site_dns_default.nameservers'=>$names($n)]);app(Installation::class)->install();
    same($names($n),SiteDnsDefault::profile()?->nameservers,'Both connected registrars accept installation boundary '.$n);
    $unset();
}
$nativeSuccessful=true;echo "DNS deployment seed registrar limits passed.\n";
