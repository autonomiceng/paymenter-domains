<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/Support/staff-templates.php';require __DIR__.'/Support/site-dns-default.php';
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource\Pages\{ListConfiguration,ViewConfiguration};
use Paymenter\Extensions\Servers\Domains\Models\{DnsTemplate};
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsTemplateWrites as Writes, SiteDnsDefault};
$errors=[];$check=function(string $name,Closure $run)use(&$errors):void{try{$run();echo "PASS $name\n";}catch(Throwable $e){$errors[]=$name.': '.$e->getMessage();}};
$make=fn()=>DB::transaction(fn()=>DnsTemplate::create(['name'=>'Damaged template','enabled'=>false,'nameservers'=>['ns1.example.net','ns2.example.net'],'edited_by'=>$manager->id,'reason'=>'Synthetic retained template']));
$check('Unused unreadable template can be deleted from the real page',function()use($make,$manager):void{
 $row=$make();DB::table('domains_dns_templates')->where('id',$row->id)->update(['nameservers'=>'["bad host"]']);
 $page=Livewire::actingAs($manager)->test(ViewConfiguration::class,['record'=>$row->id]);$page->assertActionVisible('delete')->assertActionDisabled('save');
 $blocked=$page->instance()->getAction('enable');expect(str_contains($blocked->getTooltip()??'','read'),'Unreadable Turn on explains saved data failure');
 $page->callAction('delete')->assertNotified('DNS template deleted');same(null,DnsTemplate::find($row->id),'Unreadable unused template removed');
 same(1,DB::table('domains_events')->where('subject_type','dns_profile')->where('subject_id',$row->id)->where('kind','dns_profile_deleted')->count(),'Deletion retains the audit');
});
$check('Unreadable saved site default cannot be deleted',function()use($make,$manager):void{
 $row=$make();siteDnsFixture($row->id);DB::table('domains_dns_templates')->where('id',$row->id)->update(['enabled'=>true,'nameservers'=>'["bad host"]']);
 $page=Livewire::actingAs($manager)->test(ViewConfiguration::class,['record'=>$row->id]);same(\Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::RETAINED,$page->instance()->getAction('delete')->getTooltip(),'Unreadable saved reference remains guarded');
 $page->callAction('delete')->assertNotNotified('DNS template deleted');expect(DnsTemplate::find($row->id)!==null,'Unreadable saved default is retained');siteDnsFixture(null);
});
$check('New registrations reflect the current site choice',function()use($manager,$profile):void{
 siteDnsFixture(null);
 $page=Livewire::actingAs($manager)->test(ListConfiguration::class);
 siteDnsFixture($profile->id);
 $mark=SiteDnsDefault::marks()[$profile->id];
 $page->assertDontSee($mark);
 Livewire::actingAs($manager)->test(ListConfiguration::class)->assertSee($profile->name)->assertSee($mark);
});
$check('Stale mounted Turn on and Turn off give the shared unreadable guidance',function()use($make,$manager):void{
 $guidance='Saved DNS records cannot be read. Ask your site admin to restore this template.';
 foreach(['enable'=>[false,'DNS template turned on'],'disable'=>[true,'DNS template turned off']]as$action=>[$on,$done]){
  $row=$make();DB::table('domains_dns_templates')->where('id',$row->id)->update(['enabled'=>$on]);
  $page=Livewire::actingAs($manager)->test(ViewConfiguration::class,['record'=>$row->id])->mountAction($action);
  // The saved records become unreadable after the confirmation opened.
  DB::table('domains_dns_templates')->where('id',$row->id)->update(['nameservers'=>'["bad host"]']);$revision=(int)DnsTemplate::find($row->id)->revision;
  $page->callMountedAction()->assertNotified($guidance)->assertNotNotified($done);
  same($on,(bool)DnsTemplate::find($row->id)->enabled,'Unreadable '.$action.' leaves the template unchanged');
  same($revision,(int)DnsTemplate::find($row->id)->revision,'Unreadable '.$action.' keeps the revision');
 }
});
$check('A database error is not told as a changed template',function()use($make,$manager):void{
 $logs=[];Illuminate\Support\Facades\Log::listen(static function($entry)use(&$logs):void{if($entry->message==='Domains DNS template enable failed.'){$logs[]=$entry->context;}});
 $row=$make();$saveFails=true;DB::connection()->beforeExecuting(static function(string $sql)use(&$saveFails):void{if($saveFails&&str_starts_with($sql,'update "domains_dns_templates"')){throw new Illuminate\Database\QueryException('fixture',$sql,[],new RuntimeException('Synthetic failure'));}});
 $page=Livewire::actingAs($manager)->test(ViewConfiguration::class,['record'=>$row->id])->callAction('enable');$saveFails=false;
 app(Filament\Notifications\NotificationMailbox::class)->flush();$shown=new Filament\Notifications\Livewire\Notifications;$shown->mount();$shown->pullNotifications();
 same(['danger'],$shown->notifications->map(static fn($notice)=>$notice->getStatus())->values()->all(),'A failed save is an error, not a warning about the template');
 same([Illuminate\Database\QueryException::class],array_column($logs,'exception_class'),'Its cause is logged');expect(!str_contains(json_encode($logs),'Synthetic failure'),'Without the message');
 same(false,(bool)DnsTemplate::find($row->id)->enabled,'A failed save changes nothing');
});
foreach($errors as$e){echo "FAIL $e\n";}expect($errors===[],implode('; ',$errors));$nativeSuccessful=true;echo "Native template recovery and lifecycle wording passed.\n";
