<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
use App\Models\{Server,Setting};
use Illuminate\Support\Facades\{DB,Route};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{RoutingProfileResource};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,DnsTemplate};
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
// The installed fixture exercises native pages, encrypted account/domain rows and the real Settings page.
// Synthetic verified bindings replace only external authentication; no provider call or credential is used.
config(['domains.site_dns_default.nameservers'=>['ns01.connection.test']]);
$entry=new \Paymenter\Extensions\Servers\Domains\Domains([]);$entry->installed();
$staff=staffUser(array_keys(Staff::permissions()));
staffPanel();$panel=\Filament\Facades\Filament::getCurrentPanel();$panel->resources([RoutingProfileResource::class]);
Route::name('filament.admin.')->prefix($panel->getPath())->group(fn()=>RoutingProfileResource::registerRoutes($panel));
app('router')->getRoutes()->refreshNameLookups();
$names=static fn(int $n)=>array_map(fn($i)=>sprintf('ns%02d.connection.test',$i),range(1,$n));
$make=static fn(int $n)=>DB::transaction(fn()=>DnsTemplate::create(['name'=>'Connection template '.$n,'nameservers'=>$names($n),
    'enabled'=>true,'edited_by'=>$staff->id,'reason'=>'Synthetic connection limit']));
$snapshot=static fn()=>array_map(fn($table)=>DB::table($table)->orderBy('id')->get()->toJson(),[
    'domains_domains','domains_operations','domains_dns_templates','domains_events']);
$connect=static function(string $registrar)use($snapshot):Account {
    $before=$snapshot();$saved=fixtureBusinessRaw(SiteDnsDefault::KEY);
    $server=Server::create(['name'=>'Synthetic '.$registrar,'extension'=>'Domains','type'=>'server','enabled'=>true]);
    $account=Account::withVerifiedBindingWrite(fn()=>Account::create(['server_id'=>$server->id,'registrar_key'=>$registrar,
        'environment'=>'test','stable_identity'=>'synthetic-'.$registrar,'processing_enabled'=>false]));
    same($before,$snapshot(),'Connecting '.$registrar.' never rewrites defaults, domain nameservers or audits');
    same($saved,fixtureBusinessRaw(SiteDnsDefault::KEY),'Connection preserves the exact saved default');
    return $account;
};
$row=static fn(?\App\Models\User $user=null):array=>settingsRowValue(Livewire::actingAs($user??$staff)->test(DomainSettings::class)->html(),'Default nameservers');
$assertMissing=static function(string $rule)use($row):void {
    // Settings shows the problem straight after the connection and keeps the saved template's name.
    $dns=$row();same(State::NeedsReview->label(),$dns['word'],'A newly incompatible default needs review');expect(str_contains($dns['text'],$rule),'The row names the rule: '.$dns['text']);
};
$select=static function(DnsTemplate $profile,string $oldRule)use($staff,$row):void {
    $domains=Domain::orderBy('id')->get()->toJson();
    Livewire::actingAs($staff)->test(DomainSettings::class)->callAction(siteAction('siteDefault'),['profile'=>$profile->id])->assertHasNoActionErrors();
    same($profile->id,SiteDnsDefault::profile()?->id,'Staff selection is the only default change');
    same($domains,Domain::orderBy('id')->get()->toJson(),'Selecting a default never changes existing domain nameservers');
    $dns=$row();same($profile->name,$dns['word'],'The valid choice shows by name');
    expect(str_contains($dns['text'],$profile->nameservers[0])&&!str_contains($dns['text'],$oldRule),'With its nameservers and no old rule: '.$dns['text']);
};
$initial=SiteDnsDefault::profile()->id;
$silo=$connect('namesilo');$siloRule='NameSilo takes 2 to 13 nameservers. Update this nameserver template or choose another one.';
$assertMissing($siloRule);same($initial,SiteDnsDefault::profile()->id,'Incompatible reference remains saved');
$domain=Domain::create(['server_id'=>$silo->server_id,'registrar_key'=>'namesilo','account_fingerprint'=>$silo->account_fingerprint,
    'domain'=>'example.com','sld'=>'example','tld'=>'com','user_id'=>$staff->id,'service_id'=>401,'status'=>'active',
    'observation'=>['facts'=>['nameservers'=>['ns1.customer.test','ns2.customer.test']]]]);
$thirteen=$make(13);$select($thirteen,$siloRule);
$enom=$connect('enom');$enomRule='Enom takes 2 to 12 nameservers. Update this nameserver template or choose another one.';
$assertMissing($enomRule);
same($thirteen->id,SiteDnsDefault::profile()->id,'Later Enom connection never replaces NameSilo-compatible default');
$twelve=$make(12);$select($twelve,$enomRule);
// Edit needs the policy right and the right to change the default; the writer refuses the rest too.
$all=array_keys(Staff::permissions());
foreach(['view only'=>[Staff::VIEW],'no domain policy'=>array_values(array_diff($all,[Staff::POLICY])),'no site DNS default'=>array_values(array_diff($all,[SiteDnsDefault::MANAGE])),'full'=>$all] as $case=>$grants){
    $user=staffUser($grants);$page=Livewire::actingAs($user)->test(DomainSettings::class);$dns=settingsRowValue($page->html(),'Default nameservers');
    expect(str_contains($dns['text'],$twelve->name),'Every staff member sees the default: '.$case);
    $case==='full'?$page->assertActionVisible(siteAction('siteDefault')):$page->assertActionDoesNotExist(siteAction('siteDefault'));
    if($case==='full'){continue;}
    try{SiteDnsDefault::save($user,$thirteen->id);expect(false,'The writer refuses without edit rights: '.$case);}
    catch(Symfony\Component\HttpKernel\Exception\HttpException $error){same(403,$error->getStatusCode(),'The writer refuses without edit rights: '.$case);}
    same($twelve->id,SiteDnsDefault::profile()?->id,'A refused change keeps the default: '.$case);
}
// Staff who cannot change the default see the cause and are sent to staff who can.
$viewer=staffUser(array_values(array_diff($all,[SiteDnsDefault::MANAGE])));
fixtureBusinessChoice(SiteDnsDefault::KEY,(string)$thirteen->id);$dns=$row($viewer);
expect(str_contains($dns['text'],SiteDnsDefault::ASK)&&!str_contains($dns['text'],$enomRule),'Read-only staff get the cause: '.$dns['text']);
config(['domains.site_dns_default.nameservers'=>[]]);fixtureBusinessChoice(SiteDnsDefault::KEY,'');$dns=$row($viewer);
same(State::NotSet->label(),$dns['word'],'No default reads Not set');expect(str_contains($dns['text'],SiteDnsDefault::ASK),'And names who can choose one');
$nativeSuccessful=true;echo "DNS default compatibility after registrar connection passed.\n";
