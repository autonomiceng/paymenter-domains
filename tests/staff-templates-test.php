<?php
// Nameserver templates, one reset case each: saving templates and the template controls.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-templates.php';
require_once __DIR__.'/Support/fixture-cases.php';
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages\EditConfiguration;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages\ListConfiguration as ListTemplates;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages\ListConfiguration;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages\ViewConfiguration as ViewTemplate;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages\ViewConfiguration;
use Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites as Writes;
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Models\DnsTemplate;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
require __DIR__.'/Support/site-dns-default.php';
// Each case starts from the same prepared fixture; rows, config, clock, container and fakes are restored after it.
$fixture=get_defined_vars();
$cases=[];
$cases['templates']=static function()use($fixture):void{extract($fixture);
// Nameserver templates.
$templates=Livewire::actingAs($manager)->test(ListTemplates::class)->assertCanSeeTableRecords([$profile])->assertActionVisible('save');$clean($templates->html(),'Nameserver templates');staffRowsStandard($templates);
expect(str_starts_with((string)$templates->instance()->getTitle(),RoutingProfileResource::getNavigationLabel()),'The browser title starts with the open tab');
same(\Paymenter\Extensions\Servers\Domains\Presentation\Plain::On->label(), $column($templates, 'enabled')->record($profile)->getState(), 'The template list shows whether the template is enabled');
Livewire::actingAs($manager)->test(ListTemplates::class)->callAction('save',['name'=>'Normalized template','nameservers'=>"NS1.new.test.\nns1.new.test"])->assertHasNoActionErrors();
same(['ns1.new.test'],DnsTemplate::where('name','Normalized template')->sole()->nameservers,'setting.templates: Keep templates of nameservers.');
$template = Livewire::actingAs($manager)->test(ViewTemplate::class, ['record'=>$profile->id])->assertActionHidden('enable');
same(RoutingProfileResource::getUrl('edit', ['record'=>$profile]), $template->instance()->getAction('save')->getUrl(), 'Edit opens this template');
$off=DB::transaction(fn()=>DnsTemplate::create(['name'=>'Spare template','nameservers'=>['ns1.spare.test'],'edited_by'=>$manager->id,'reason'=>'Synthetic spare']));
$reason = 'Synthetic spare';
$audit = DB::table('domains_events')->where('subject_type','dns_profile')->where('subject_id',$off->id)->where('kind','dns_profile_saved')->sole();
expect(!str_contains($audit->details,$reason),'Audit reason is encrypted'); same($reason,Paymenter\Extensions\Servers\Domains\Audit\Audit::details($audit)['reason'],'Audit preserves reason');
foreach ([$off->fresh()] as $record) {
    $raw = $record->getRawOriginal('reason');
    expect(!str_contains($raw, $reason), 'Reason is stored encrypted in '.$record->getTable());
    same($reason, Crypt::decryptString($raw), 'Raw reason uses application encryption');
    same($reason, $record->reason, 'Model reads the original reason');
    expect(!array_key_exists('reason', $record->toArray()), 'Serialization hides the reason');

    $encrypter = $record::currentEncrypter();
    try {
        $record::encryptUsing(new \Illuminate\Encryption\Encrypter(str_repeat('z', 32), 'AES-256-CBC'));
        $record->fresh()->reason;
        expect(false, 'A wrong key must refuse the encrypted reason');
    } catch (\Illuminate\Contracts\Encryption\DecryptException) {
    } finally {
        $record::encryptUsing($encrypter);
    }
}
$spare=Livewire::actingAs($manager)->test(ViewTemplate::class,['record'=>$off->id]);same('Turn on',$spare->instance()->getAction('enable')->getLabel(),'Turn on template');
$spare->callAction('enable')->assertHasNoActionErrors();expect(DnsTemplate::find($off->id)->enabled,'Turn on saves');

// A create dialog opened before its name was taken and then renamed or deleted cannot bring the old name back.
foreach(['rename','delete'] as $change){
    $data=['name'=>'Replay '.$change,'nameservers'=>'ns1.replay.test'];
    $stale=Livewire::actingAs($manager)->test(ListTemplates::class)->mountAction('save')->setActionData($data);
    Livewire::actingAs($manager)->test(ListTemplates::class)->callAction('save',$data)->assertHasNoActionErrors();
    $row=DnsTemplate::where('name',$data['name'])->sole();
    if($change==='rename'){Livewire::actingAs($manager)->test(EditConfiguration::class,['record'=>$row->id])->set('data.name','Renamed replay')->call('save');}
    else{Livewire::actingAs($manager)->test(ViewConfiguration::class,['record'=>$row->id])->callAction('delete');}
    same(0,DnsTemplate::where('name',$data['name'])->count(),'Original name freed by '.$change);$stale->callMountedAction();
    same(0,DnsTemplate::where('name',$data['name'])->count(),'Stale create cannot recreate after '.$change);
}
};
$cases['controls']=static function()use($fixture):void{extract($fixture);
$make=fn(string $name)=>DB::transaction(fn()=>DnsTemplate::create(['name'=>$name,'enabled'=>true,
    'nameservers'=>['ns1.spare.test','ns2.spare.test'],
    'edited_by'=>$manager->id,'reason'=>'Synthetic template setup']));
$write=function(DnsTemplate $row,string $action)use($manager):void {
    (new Writes())->run($manager,(int)$row->id,$action,
        (int)$row->revision,'Synthetic template change');
};
$errors=[];
/** The line a template's name cell carries under its name: the mark that says it supplies new domains, or null. */
/** What the Default column says for a template, or null when it says no. */
function tplMark($column,$record): ?string
{
    $text=trim(html_entity_decode(strip_tags((string)$column->record($record)->formatState($column->getState())),ENT_QUOTES));
    return $text===\Paymenter\Extensions\Servers\Domains\Presentation\Plain::No->label()?null:$text;
}
$check=function(string $name,Closure $run)use(&$errors):void{try{$run();echo "PASS $name\n";}catch(Throwable $e){$errors[]=$name.': '.$e->getMessage();}};
$check('Turn off and delete an unused On template',function()use($make,$write,$manager):void{
    $row=$make('Unused template');
    $page=Livewire::actingAs($manager)->test(ViewConfiguration::class,['record'=>$row->id]);
    $page->assertActionVisible('disable');
    expect($page->instance()->getAction('disable')->isConfirmationRequired(),'Turn off needs confirmation');
    expect($page->instance()->getAction('delete')->isConfirmationRequired(),'Delete needs confirmation');
    $page->callAction('disable')->assertHasNoActionErrors()->assertNoRedirect();
    same(false,$row->fresh()->enabled,'Turn off persists');
    $page->assertActionVisible('enable')->assertActionHidden('disable');
    $page->callAction('enable')->assertHasNoActionErrors()->assertNoRedirect();
    same(true,$row->fresh()->enabled,'Turn on persists in the same page');
    Livewire::actingAs($manager)->test(ViewConfiguration::class,['record'=>$row->id])->callAction('delete')->assertHasNoActionErrors();
    same(null,DnsTemplate::find($row->id),'Unused On template deleted');
    same(1,DB::table('domains_events')->where('subject_id',$row->id)->where('kind','dns_profile_deleted')->count(),'Deletion retains one audit');
});
$check('Dependencies refuse turn off and delete with a reason',function()use($profile,$make,$write,$manager):void{
    $row=$make('New domains template');siteDnsFixture($row->id);
    foreach(['disable','delete']as$action){
        $before=DB::table('domains_events')->count();$error=null;
        try{$write($row,$action);}catch(DomainException $e){$error=$e->getMessage();}
        same(SiteDnsDefault::REPLACE,$error,'Default refuses '.$action.' with the reason');
        same($before,DB::table('domains_events')->count(),'Default refusal rolls back audit');
        same(true,$row->fresh()->enabled,'Default stays on');
    }
});
$check('Read-only staff cannot change templates',function()use($make):void{
    $row=$make('Permission template');$viewer=staffUser([Writes::VIEW]);$error=null;
    try{(new Writes())->run($viewer,(int)$row->id,'delete',(int)$row->revision,'Synthetic permission refusal');}
    catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$error=$e->getStatusCode();}
    same(403,$error,'Deletion requires manage permission');expect($row->fresh()!==null,'Refused deletion preserves the template');
});
$check('Default template saves require both default permissions',function()use($make):void{
    $default=$make('Protected default');$ordinary=$make('Ordinary edit');siteDnsFixture($default->id);
    $rights=['admin.domains.view',Writes::VIEW,Writes::MANAGE];
    $full=staffUser([...$rights,'admin.domains.manage-policy',SiteDnsDefault::MANAGE]);
    $input=fn(DnsTemplate $row)=>['name'=>$row->name,'nameservers'=>"ns1.changed.test\nns2.changed.test"];
    // The rail's Change link opens the Default nameservers row, whose editor needs the same two rights.
    $rail=Livewire::actingAs($full)->test(ViewConfiguration::class,['record'=>$default->id]);
    $setting=\Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings::at(\Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings::NAMESERVERS);$rail->assertSeeHtml($setting);
    // Each default right is required independently, even with all template editing rights.
    foreach([[],['admin.domains.manage-policy'],[SiteDnsDefault::MANAGE]]as$extra){
        $editor=staffUser([...$rights,...$extra]);$before=[$default->fresh()->getRawOriginal(),DB::table('domains_events')->count(),Writes::inventoryRevision()];$status=null;
        try{(new Writes())->run($editor,(int)$default->id,'save',(int)$default->revision,'Nameserver template saved',$input($default));}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$status=$e->getStatusCode();}
        same(403,$status,'Default template save needs both default permissions');
        same($before,[$default->fresh()->getRawOriginal(),DB::table('domains_events')->count(),Writes::inventoryRevision()],'Permission refusal preserves the template, audit and inventory revision');
        Livewire::actingAs($editor)->test(ViewConfiguration::class,['record'=>$default->id])->assertActionHidden('save')->assertDontSeeHtml($setting);
    }
    $editor=staffUser($rights);
    $page=Livewire::actingAs($editor)->test(ViewConfiguration::class,['record'=>$ordinary->id])->assertActionVisible('save');
    Livewire::actingAs($editor)->test(EditConfiguration::class,['record'=>$ordinary->id])->set('data.nameservers',$input($ordinary)['nameservers'])->call('save')->assertHasNoErrors();
    same(['ns1.changed.test','ns2.changed.test'],$ordinary->fresh()->nameservers,'Template-only staff can edit an ordinary template');
    $mounted=Livewire::actingAs($editor)->test(EditConfiguration::class,['record'=>$ordinary->id])->set('data.nameservers',$input($ordinary)['nameservers']);
    $revision=(int)$ordinary->fresh()->revision;
    SiteDnsDefault::save($full,$ordinary->id);$before=[$ordinary->fresh()->getRawOriginal(),DB::table('domains_events')->count(),Writes::inventoryRevision()];
    $mounted->call('save')->assertForbidden();
    $status=null;try{(new Writes())->run($editor,(int)$ordinary->id,'save',$revision,'Nameserver template saved',$input($ordinary));}
    catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$status=$e->getStatusCode();}
    same(403,$status,'A revision read before the template became default is refused at the writer');
    same($before,[$ordinary->fresh()->getRawOriginal(),DB::table('domains_events')->count(),Writes::inventoryRevision()],'A template selected after the editor opened cannot be saved by template-only staff');
    Livewire::actingAs($full)->test(EditConfiguration::class,['record'=>$ordinary->id])
        ->set('data.nameservers',"ns1.authorized.test\nns2.authorized.test")->call('save')->assertHasNoErrors();
    same(['ns1.authorized.test','ns2.authorized.test'],$ordinary->fresh()->nameservers,'Fully authorized staff can edit the default template');
    siteDnsFixture(null);
});
foreach($errors as$error){echo "FAIL $error\n";}
expect($errors===[],'Nameserver template control regressions: '.implode('; ',$errors));
};
nativeFixtureCases($cases,array_intersect_key($fixture,array_flip(['clock','staff','user'])));
$nativeSuccessful=true;
