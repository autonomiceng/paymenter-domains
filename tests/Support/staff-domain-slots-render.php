<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Offline capture of the staff domain page in each state its head and rows change for, with synthetic records.
declare(strict_types=1);
require_once __DIR__.'/stored-waits.php';
require __DIR__.'/observation-records-ready.php';
require_once __DIR__.'/staff-panel.php';
require_once __DIR__.'/panel-render.php';
require_once __DIR__.'/render-artifacts.php';
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{ListDomains, ViewDomain};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
$out=$argv[1]??'';expect(is_dir($out),'Render output exists');
config(['domains.time_zone'=>'America/Los_Angeles']);
staffPanel();$actor=staffUser([Staff::VIEW,'admin.domains.manage','admin.domains.holdings.stop','admin.domains.holdings.restored','admin.services.view','admin.services.update']);Auth::setUser($actor);
panelTheme(getenv('PAYMENTER_TEST_FIXTURE'));
// One state that can't render says so and leaves the others their pictures.
$shot=static function(string $name)use($out,$actor,$d):void{
    app()->forgetScopedInstances();
    try { writePanelPage($out.'/'.$name.'.html',Livewire\Livewire::actingAs($actor)->test(ViewDomain::class,['record'=>$d->id])); }
    catch (\Throwable $error) { echo "No picture for $name: ".$error->getMessage()."\n"; }
};
$set=static fn(array $columns):int=>DB::table('domains_domains')->where('id',$d->id)->update($columns);
$observe=static function(\Closure $change)use($d):void{$fresh=$d->fresh();$fresh->update(['observation'=>$change($fresh->observation)]);};
$saved=$d->fresh()->observation;$expiry=DB::table('domains_domains')->where('id',$d->id)->value('provider_expires_at');$now=$clock->now()->getTimestamp();
$shot('healthy');
// The owner has to verify the contact email, then the same while the registrar read fails and retries daily.
$observe(fn(array $p):array=>['facts'=>[...$p['facts'],'verification'=>['required'=>true,'email'=>'owner@example.test','due'=>'2027-01-04','suspension'=>null]]]+$p);
$shot('action-required');
$work=\Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationWork::currentId($d->fresh());expect($work!==null,'The fixture domain has a scheduled read');
$job=(array)DB::table('domains_observation_work')->find($work);
DB::table('domains_observation_work')->where('id',$work)->update(['safe_code'=>'read_failed','tries'=>HoldingReadRetry::LIMIT,'due_at'=>$now+86400]);
$observe(fn(array $p):array=>['read_retry'=>['work_id'=>$work,'credential'=>null,'at'=>gmdate(DATE_ATOM,$now-3600),'auto_resumed'=>false,'since'=>gmdate(DATE_ATOM,$now-3*86400),'failures'=>7]]+$p);
$shot('failed-read');
writePanelPage($out.'/verify-and-retry.html',Livewire\Livewire::actingAs($actor)->test(ListDomains::class)->assertCanSeeTableRecords([$d]));
$observe(fn(array $p):array=>['facts'=>[...$p['facts'],'verification'=>['required'=>true,'deadline_unknown'=>true,'suspension'=>null]]]+$p);
writePanelPage($out.'/verify-unknown.html',Livewire\Livewire::actingAs($actor)->test(ListDomains::class)->assertCanSeeTableRecords([$d]));
DB::table('domains_observation_work')->where('id',$work)->update(array_intersect_key($job,['safe_code'=>1,'tries'=>1,'due_at'=>1]));$d->fresh()->update(['observation'=>$saved]);
// The registrar account sends no requests.
DB::table('domains_accounts')->where('server_id',$d->server_id)->update(['processing_enabled'=>false]);
$shot('account-off');
DB::table('domains_accounts')->where('server_id',$d->server_id)->update(['processing_enabled'=>true]);
// Past its expiry with no renewal invoice, then far enough past it for redemption.
foreach (['expired'=>6,'redemption'=>45] as $name=>$days) { $set(['provider_expires_at'=>$clock->now()->modify('-'.$days.' days')->format('Y-m-d')]);$shot($name); }
$set(['provider_expires_at'=>$expiry]);
// A transfer on its way in, and an order that ended.
foreach (['transfer-in'=>'transfer_pending','cancelled'=>'cancelled'] as $name=>$status) { $set(['status'=>$status]);$shot($name); }
$set(['status'=>'active']);
// Who answers for the domain: our nameservers with records still kept at the registrar, then with hosting, with it suspended, and another provider.
require_once __DIR__.'/native-commerce.php';require_once __DIR__.'/business-choices.php';require_once __DIR__.'/money-facts.php';
$site=static function(array $servers)use($actor):void{
    $template=DB::transaction(fn()=>Paymenter\Extensions\Servers\Domains\Models\DnsTemplate::create(['name'=>'Site '.$servers[0],'enabled'=>true,'nameservers'=>$servers,'edited_by'=>$actor->id,'reason'=>'Synthetic default']));
    fixtureBusinessChoice(Paymenter\Extensions\Servers\Domains\Management\Records\SiteDnsDefault::KEY,(string)$template->id);
};
$moved=['ns1.site.example.net','ns2.site.example.net'];
$observe(fn(array $p):array=>['sections'=>['nameservers'=>['name'=>$d->domain,'generation'=>$d->authority_generation,'account_fingerprint'=>$d->account_fingerprint,'operation_key'=>'render-ns','at'=>$clock->now()->format(DATE_ATOM),'facts'=>['nameservers'=>$moved]]]+($p['sections']??[])]+$p);
$site($moved);$shot('dns-ours-unused');
$plan=commerceHosting();$plan->update(['name'=>'Silver Web Hosting','server_id'=>App\Models\Server::create(['name'=>'Synthetic panel','extension'=>'Synthetic','type'=>'server'])->id]);
$hosting=App\Models\Service::create(['user_id'=>$d->user_id,'product_id'=>$plan->id,'plan_id'=>$plan->plans()->sole()->id,'status'=>'active','quantity'=>1,'price'=>'5.00','currency_code'=>'USD']);
$hosting->properties()->create(['name'=>'Domain','key'=>'domain','value'=>$d->domain]);
$shot('dns-hosting');
$hosting->update(['status'=>'suspended']);$shot('dns-hosting-suspended');
$hosting->update(['status'=>'cancelled']);$site(['ns1.other.example.net','ns2.other.example.net']);$shot('dns-other');
$d->fresh()->update(['observation'=>$saved]);
// A renewal the registrar has not confirmed, for the line under the slots and its link.
$renewal=$d->operations()->create(['server_id'=>$d->server_id,'registrar_key'=>$d->registrar_key,'account_fingerprint'=>$d->account_fingerprint,'service_id'=>$d->service_id,'authority_generation'=>$d->authority_generation,
    'operation_key'=>'render-renewal','action'=>'renew','term'=>1,'state'=>'uncertain','safe_code'=>'reconciliation_required',...MoneyFacts::blank(),'cost'=>[]]);
Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::record($d->fresh(),'operation_review',$now,(int)$renewal->id);
$shot('renewal-under-review');
// Transferred away: the record a confirmed departure saves.
$policy=$d->fresh()->renewal_policy??[];$policy['departure']=['identity'=>Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::identity($d->fresh()),'reason'=>'other_registrar','note'=>'The customer moved it to another registrar.',
    'actor_id'=>(int)$actor->id,'confirmed_at'=>gmdate(DATE_ATOM,$now-3600),'absence'=>['identity'=>Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords::identity($d->fresh()),'at'=>gmdate(DATE_ATOM,$now-3600)],'registry'=>null,'dns_case'=>null,'invoices'=>[],'credit_minor'=>0];
$d->fresh()->forceFill(['status'=>'departed','renewal_policy'=>$policy])->saveQuietly();$shot('transferred-away');
$nativeSuccessful=true;echo "Staff domain page states rendered offline.\n";
