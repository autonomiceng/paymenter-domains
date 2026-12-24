<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Offline capture of the staff domain page in each state its head and rows change for, with synthetic records.
declare(strict_types=1);
require_once __DIR__.'/stored-waits.php';
require __DIR__.'/observation-records-ready.php';
require_once __DIR__.'/staff-panel.php';
require_once __DIR__.'/panel-render.php';
require_once __DIR__.'/render-artifacts.php';
use Illuminate\Support\Facades\{Auth,DB};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
$out=$argv[1]??'';expect(is_dir($out),'Render output exists');
config(['domains.time_zone'=>'America/Los_Angeles']);
staffPanel();$actor=staffUser([Staff::VIEW,'admin.domains.manage','admin.domains.holdings.stop','admin.domains.holdings.restored']);Auth::setUser($actor);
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
$nativeSuccessful=true;echo "Staff domain page states rendered offline.\n";
