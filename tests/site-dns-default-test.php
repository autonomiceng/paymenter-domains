<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/dns-template.php';
require __DIR__.'/Support/FakeDnsReader.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\DnsTemplate;
use Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\NewDomainDns;
// Installation has no staff actor yet. Deployment supplies literal public names, never registrar credentials.
config(['domains.site_dns_default.nameservers'=>['ns1.deployment.test','ns2.deployment.test'],'settings.company_name'=>'Example Hosting']);
extract(dnsFixture());
same(['Example Hosting'],DnsTemplate::where('enabled',true)->pluck('name')->all(),'Installation seeds one enabled deployment nameserver template under the company\'s name');
$default=SiteDnsDefault::profile();
same(['ns1.deployment.test','ns2.deployment.test'],$default->nameservers,'Deployment owns the nameservers');
same((int)$default->id,NewDomainDns::capture('register',$tld=new Paymenter\Extensions\Servers\Domains\Models\Tld(['registrar_key'=>'enom']),true)['nameservers_origin']['profile_id'],'Site default works independently of registrar account');
same([],NewDomainDns::capture('transfer',$tld,true),'Site DNS default never supplies transfer nameservers');
$entry->upgraded();same($default->id,SiteDnsDefault::profile()->id,'Upgrade keeps one stable default reference');
same([1,1],[DnsTemplate::where('enabled',true)->count(),\Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites::inventoryRevision()],'Upgrade does not duplicate the deployment template or advance its inventory revision');
$manager=staffUser(['admin.domains.view','admin.domains.manage-policy','admin.domains.settings.new_domain_dns','admin.domains.dns.view','admin.domains.dns.manage']);
\Illuminate\Support\Facades\Auth::setUser($manager);
$viewer=staffUser(['admin.domains.view','admin.domains.dns.view','admin.domains.dns.manage']);
$replacement=DB::transaction(fn()=>DnsTemplate::create(['name'=>'Explicit replacement','enabled'=>true,'nameservers'=>['ns1.other.test','ns2.other.test'],
    'edited_by'=>$manager->id,'reason'=>'Synthetic site change']));
SiteDnsDefault::save($manager,$replacement->id);
SiteDnsDefault::save($manager,$default->id);
fixtureBusinessChoice(SiteDnsDefault::KEY,'0'.$default->id);
same([$default->id,true,true],[SiteDnsDefault::profile()?->id,SiteDnsDefault::usesRefusal((int)$default->id)===SiteDnsDefault::REPLACE,SiteDnsDefault::uses($default->id)],'Saved reference selects, marks and protects the same template');
DB::table('domains_dns_templates')->where('id',$default->id)->update(['enabled'=>false]);
same([null,SiteDnsDefault::RETAINED],[SiteDnsDefault::profile(),SiteDnsDefault::usesRefusal($default->id)],'Unusable saved reference remains protected');
SiteDnsDefault::save($manager,$replacement->id);same((string)$default->id,\Paymenter\Extensions\Servers\Domains\Audit\Audit::details(DB::table('domains_events')->where('kind','site_dns_default_changed')->latest('id')->first())['before_revision'],'Audit retains the prior unusable reference');
DB::table('domains_dns_templates')->where('id',$default->id)->update(['enabled'=>true]);SiteDnsDefault::save($manager,$default->id);
// Mount the actual pages to verify Missing and the one site-level writer with permission checks. The default is set
staffPanel();
$templates=\Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource::class;
$panel=\Filament\Facades\Filament::getCurrentPanel();$panel->resources([$templates]);
\Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($panel->getPath())->group(fn()=>$templates::registerRoutes($panel));
app('router')->getRoutes()->refreshNameLookups();
$page=\Paymenter\Extensions\Servers\Domains\Admin\Pages\DomainSettings::class;
\Livewire\Livewire::actingAs($viewer)->test($page)->assertActionDoesNotExist(siteAction('siteDefault'));
fixtureClearBusinessChoice(SiteDnsDefault::KEY);
config(['domains.site_dns_default.nameservers'=>null]);$entry->upgraded();
$withoutView=staffUser(['admin.domains.view','admin.domains.manage-policy',SiteDnsDefault::MANAGE]);
\Livewire\Livewire::actingAs($withoutView)->test($page)->assertActionDoesNotExist(siteAction('siteDefault'))->assertSee(SiteDnsDefault::ASK);
try{SiteDnsDefault::save($withoutView,$default->id);expect(false,'Changing the default requires DNS view');}
catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){same(403,$error->getStatusCode(),'DNS view required at save');}
same(null,SiteDnsDefault::profile(),'No default changed');
$settings=\Livewire\Livewire::actingAs($manager)->test($page)->assertSee(SiteDnsDefault::MISSING);
same(1,substr_count($settings->html(),e(SiteDnsDefault::MISSING)),'The step is said once');
$settings->callAction(siteAction('siteDefault'),['profile'=>$default->id])->assertHasNoActionErrors();
same($default->id,SiteDnsDefault::profile()->id,'Site settings save a single global reference');
$edit = fn ($template) => \Livewire\Livewire::actingAs($manager)->test(
    \Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages\EditConfiguration::class, ['record'=>$template->id]);
$draft=$edit($default)->set('data.name','Preview name');
$document = new DOMDocument;
@$document->loadHTML($draft->html());
$xpath = new DOMXPath($document);
$buttons = $xpath->query('//button[@type="submit"]');
same(1, $buttons->length, 'The editor has one submit button');
$button = $buttons->item(0);
$form = $button?->hasAttribute('form') ? $document->getElementById($button->getAttribute('form'))
    : ($button ? $xpath->query('ancestor::form[1]', $button)->item(0) : null);
same('save', $form?->getAttribute('wire:submit'), 'The visible submit button submits the editor form');
$draft->set('data.nameservers', "ns1.preview.test\nns2.preview.test");
same('Yes', panelRowValue($draft->html(),'New registrations'), 'Editing the default nameservers affects new registrations');
$edit($default)->set('data.nameservers', "ns1.edited.test\nns2.edited.test")->call('save')->assertHasNoErrors();
same(['ns1.edited.test','ns2.edited.test'],SiteDnsDefault::profile()->nameservers,'Editing the selected default changes its nameservers');
$stale = $edit($default)->set('data.nameservers', "ns1.stale.test\nns2.stale.test");
SiteDnsDefault::save($manager,$replacement->id);
$before=[DnsTemplate::orderBy('id')->get()->toJson(),DB::table('domains_events')->count(),\Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites::inventoryRevision()];
$stale->call('save')->assertNoRedirect();
same($before,[DnsTemplate::orderBy('id')->get()->toJson(),DB::table('domains_events')->count(),\Paymenter\Extensions\Servers\Domains\Management\Records\DnsTemplateWrites::inventoryRevision()],'Changed default refuses a stale edit without updating either template');
SiteDnsDefault::save($manager,$default->id);
same(['ns1.edited.test','ns2.edited.test'],SiteDnsDefault::profile()->nameservers,'Choosing the edited template again uses its edited nameservers');
$default=$default->fresh();
// Connected registrar rules also apply while processing is paused. No provider verification or send is faked here:
// privileged immutable bindings supply only the native relationship used by these local policy writes.
$connect=static function(string $key):void {
    $s=\App\Models\Server::create(['name'=>'Synthetic '.$key,'extension'=>'Domains','type'=>'server','enabled'=>true]);
    \Paymenter\Extensions\Servers\Domains\Models\Account::withVerifiedBindingWrite(fn()=>\Paymenter\Extensions\Servers\Domains\Models\Account::create([
        'server_id'=>$s->id,'registrar_key'=>$key,'environment'=>'test','stable_identity'=>'synthetic-'.$key,'processing_enabled'=>false]));
};
$servers=static fn(int $count)=>array_map(static fn($n)=>'ns'.$n.'.registrar.test',range(1,$count));
$make=static fn(int $count)=>DB::transaction(fn()=>DnsTemplate::create(['name'=>'Count '.$count,'enabled'=>true,'nameservers'=>$servers($count),
    'edited_by'=>$manager->id,'reason'=>'Synthetic registrar limit']));
$refuse=static function(Closure $write,string $rule):void {
    $before=[SiteDnsDefault::profile()->id,DnsTemplate::orderBy('id')->get()->toJson(),DB::table('domains_events')->count()];
    $error=null;try{$write();}catch(DomainException $e){$error=$e->getMessage();}
    expect($error!==null && str_contains($error,$rule),'Save refuses with the registrar rule: '.$rule);
    same($before,[SiteDnsDefault::profile()->id,DnsTemplate::orderBy('id')->get()->toJson(),DB::table('domains_events')->count()],'Refused save preserves selection, templates and audit');
};
$connect('namesilo');$one=$make(1);$thirteen=$make(13);
// The chooser offers only templates every connected registrar accepts, each with its nameservers; reserved test names are marked.
$options=\Paymenter\Extensions\Servers\Domains\Admin\Support\DefaultNameservers::options();
expect(!isset($options[$one->id]),'The chooser leaves out a template a connected registrar refuses');
same($thirteen->fresh()->nameservers,$options[$thirteen->id]['hosts']??null,'The chooser retains every selected host');
expect(\Paymenter\Extensions\Servers\Domains\Admin\Support\DefaultNameservers::testNames($options[$thirteen->id]['hosts']),'Reserved names are recognized');
expect(!\Paymenter\Extensions\Servers\Domains\Admin\Support\DefaultNameservers::testNames(['nameserver-placeholder.com','nameserver-placeholder-2.com']),'Real names are not marked');
// A template left out of the list is refused in the dialog, before anything is saved.
$pageBefore=[SiteDnsDefault::profile()->id,DnsTemplate::orderBy('id')->get()->toJson(),DB::table('domains_events')->count()];
\Livewire\Livewire::actingAs($manager)->test($page)->callAction(siteAction('siteDefault'),['profile'=>$one->id])
    ->assertSuccessful()->assertHasActionErrors(['profile']);
same($pageBefore,[SiteDnsDefault::profile()->id,DnsTemplate::orderBy('id')->get()->toJson(),DB::table('domains_events')->count()],'Page refusal preserves selection, templates and audit');
$refuse(fn()=>SiteDnsDefault::save($manager,$one->id),'NameSilo takes 2 to 13');
SiteDnsDefault::save($manager,$thirteen->id);same(13,count(SiteDnsDefault::profile()->nameservers),'NameSilo accepts thirteen');
$refuse(fn()=>DB::transaction(fn()=>$thirteen->fresh()->update(['nameservers'=>$servers(1),'revision'=>$thirteen->revision+1])),'NameSilo takes 2 to 13');
SiteDnsDefault::save($manager,$default->id);$connect('enom');
$refuse(fn()=>SiteDnsDefault::save($manager,$one->id),'Enom takes 2 to 12');
$refuse(fn()=>SiteDnsDefault::save($manager,$thirteen->id),'Enom takes 2 to 12');
foreach([1,13]as$count){$refuse(fn()=>DB::transaction(fn()=>$default->fresh()->update(['nameservers'=>$servers($count),'revision'=>$default->revision+1,'edited_by'=>$manager->id,'reason'=>'Synthetic staff limit edit'])),'Enom takes 2 to 12');}
$twelve=$make(12);SiteDnsDefault::save($manager,$twelve->id);same(12,count(SiteDnsDefault::profile()->nameservers),'Both connected registrars accept twelve');
DB::transaction(fn()=>$twelve->fresh()->update(['nameservers'=>$servers(2),'revision'=>$twelve->revision+1]));
same(2,count(SiteDnsDefault::profile()->nameservers),'Both connected registrars accept editing to two');
// Each connected registrar's own set, which new domains without hosting get, is a row to read: marked, saved nowhere and without a page.
$list=\Livewire\Livewire::actingAs($manager)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages\ListConfiguration::class)->instance();$table=$list->getTable();
$rows=$list->getTableRecords();$said=static fn($row)=>trim(strip_tags((string)$table->getColumn('default')->record($row)->formatState($table->getColumn('default')->getState())));
$own=$rows->reject(static fn($row)=>$row->exists)->values();$with=$said($rows->firstWhere('id',$twelve->id));$no=$said($rows->firstWhere('id',$replacement->id));
same(array_map(static fn($key)=>\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Profiles::of($key)->nameservers,['enom','namesilo']),$own->pluck('nameservers')->all(),'One row for each connected registrar');
foreach($own as $row){expect(!in_array($said($row),[$with,$no],true)&&$table->getRecordUrl($row)===null,'A registrar row says when its set is used and opens nothing');}
// Hostname refusals are not server-count failures; no saved default means create/select recovery.
try{SiteDnsDefault::validateRegistrars(['invalid host','ns2.example.test']);expect(false,'Invalid hostname refused');}
catch(DomainException $e){expect(str_contains(strtolower($e->getMessage()),'hostname')&&!str_contains($e->getMessage(),'takes 2 to'),'Hostname refusal explains the relevant rule');}
fixtureClearBusinessChoice(SiteDnsDefault::KEY);DB::table('domains_dns_templates')->update(['enabled'=>false]);
config(['domains.site_dns_default.nameservers'=>null]);
\Livewire\Livewire::actingAs($viewer)->test($page)->assertSee('Ask staff who can change the default nameservers.')->assertDontSee(SiteDnsDefault::MISSING);
$empty=\Livewire\Livewire::actingAs($manager)->test($page)->mountAction(siteAction('siteDefault'))->call('$refresh');
$picker=$empty->instance()->getSchema($empty->instance()->getMountedActionSchemaName())->getComponentByStatePath('profile');
same([],$picker->getOptions(),'Disabled templates cannot be chosen for new domains');
$empty->callMountedAction()->assertHasActionErrors(['profile'=>'required']);
config(['domains.site_dns_default.nameservers'=>['invalid host','ns2.example.test']]);
expect(str_contains((string)SiteDnsDefault::refusal(),'Create and turn on a compatible nameserver template'),'An unusable deployment seed does not tell staff to edit a nonexistent saved template');
// Too many valid deployment hosts is a count problem, not a hostname problem; registrar limits still apply below it.
$hosts=static fn(int $count)=>array_map(static fn($n)=>'ns'.$n.'.deployment.test',range(1,$count));
config(['domains.site_dns_default.nameservers'=>$hosts(14)]);$limit=(string)SiteDnsDefault::refusal();
expect(str_contains($limit,'more than 13 nameservers')&&!str_contains(strtolower($limit),'hostname'),'Fourteen valid deployment hosts report the 13-host limit: '.$limit);
expect(str_contains($limit,'Create and turn on a compatible nameserver template, then choose it for the default nameservers.'),'The limit keeps template-selection recovery');
config(['domains.site_dns_default.nameservers'=>[...$hosts(13),'bad host']]);
expect(str_contains((string)SiteDnsDefault::refusal(),'hostnames are invalid'),'A malformed host among many is still a hostname problem');
config(['domains.site_dns_default.nameservers'=>$hosts(13)]);
expect(str_starts_with((string)SiteDnsDefault::refusal(),'Enom takes 2 to 12 nameservers.'),'Thirteen valid hosts keep the connected Enom limit');
config(['domains.site_dns_default.nameservers'=>$hosts(12)]);same(null,SiteDnsDefault::refusal(),'Twelve valid hosts suit both connected registrars');
// Read-only staff keep the cause and are sent to staff who can change the default.
config(['domains.site_dns_default.nameservers'=>$hosts(14)]);
\Livewire\Livewire::actingAs($viewer)->test($page)->assertSee('Deployment DNS default lists more than 13 nameservers.')->assertSee('Ask staff who can change the default nameservers.')->assertDontSee('Create and turn on a compatible nameserver template');
\Livewire\Livewire::actingAs($manager)->test($page)->assertSee('Create and turn on a compatible nameserver template')->assertDontSee('Ask staff who can change the default nameservers.');
DB::table('domains_dns_templates')->where('id',$thirteen->id)->update(['enabled'=>true]);
fixtureBusinessChoice(SiteDnsDefault::KEY,(string)$thirteen->id);
same('Enom takes 2 to 12 nameservers. Update this nameserver template or choose another one.',SiteDnsDefault::refusal(),'Editors are told to update or replace a saved default');
\Livewire\Livewire::actingAs($viewer)->test($page)->assertSee('Enom takes 2 to 12 nameservers. Ask staff who can change the default nameservers.')->assertDontSee('Update this nameserver template or choose another one.');
\Livewire\Livewire::actingAs($manager)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages\ListConfiguration::class)->assertSee(SiteDnsDefault::refusal());
// An installation never adds a second template of one name, and never one without a name.
fixtureClearBusinessChoice(SiteDnsDefault::KEY);config(['domains.site_dns_default.nameservers'=>$hosts(2),'settings.company_name'=>'Example Hosting']);$before=DnsTemplate::count();
SiteDnsDefault::ensure();
same([$before,null],[DnsTemplate::count(),SiteDnsDefault::profile()],'A template already named after the company is kept, and staff choose the default');
// Staff choose the DNS resolver and test it against a synthetic answer.
$answer='{"Status":0,"Question":[{"name":"example.com","type":1}],"Answer":[{"name":"example.com","type":1,"TTL":60,"data":"192.0.2.1"}]}';
$resolver=new \Paymenter\Extensions\Servers\Domains\Dns\DnsResolverSettings(new \Paymenter\Extensions\Servers\Domains\Dns\DohTransport(static fn($request,$options)=>(new \GuzzleHttp\Handler\MockHandler([new \GuzzleHttp\Psr7\Response(200,[],$answer)]))($request,$options)),new \Paymenter\Extensions\Servers\Domains\Dns\NativeDnsReader(static fn()=>[]));
app()->instance(\Paymenter\Extensions\Servers\Domains\Dns\DnsResolverSettings::class,$resolver);
\Livewire\Livewire::actingAs($manager)->test($page)->mountAction(siteAction('resolver'))->setActionData(['resolver'=>'custom','host'=>'dns.example.net/proxy/dns-query','ip'=>\Paymenter\Extensions\Servers\Domains\Dns\DohEndpoint::IP])->callMountedAction()->assertHasNoActionErrors();
same('https://dns.example.net/proxy/dns-query',$resolver->configuration()[0]?->url,'Choose the DNS resolver.');
fixtureNotifications();\Livewire\Livewire::actingAs($manager)->test($page)->callAction(siteAction('check'));
same(['success'],array_column(fixtureNotifications(),'status'),'Test the DNS resolver.');
config(['settings.company_name'=>'','app.name'=>'']);SiteDnsDefault::ensure();
same([$before+1,true],[DnsTemplate::count(),trim((string)SiteDnsDefault::profile()?->name)!==''],'A site without a name still gets a named template');
$nativeSuccessful=true;echo "Site DNS installation default passed.\n";
