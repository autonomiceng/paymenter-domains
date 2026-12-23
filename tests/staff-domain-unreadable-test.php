<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native staff domain page and action boundaries.
declare(strict_types=1);
require __DIR__.'/Support/staff-domain-edits.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\{Auth,Cache,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\{ListDomains, ViewDomain};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers\RequestsRelationManager;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DomainEditActions;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationSchema};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarAnswers;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
use Paymenter\Extensions\Servers\Domains\Jobs\SyncDomainRecords;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms;
// Corrupt encrypted storage must not take down staff pages or either customer projection.
// These real native models/Livewire pages exercise casts and action construction, not a mocked read.
$pages=[\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup::class,\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarBalances::class,\Paymenter\Extensions\Servers\Domains\Admin\Pages\ActivationStatus::class];
$panel=\Filament\Facades\Filament::getCurrentPanel();$panel->pages($pages);
\Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($panel->getPath())->group(function()use($panel,$pages){foreach($pages as $page){$page::registerRoutes($panel);}});app('router')->getRoutes()->refreshNameLookups();
ObservationSchema::install();
$hot=storage_path('framework/domains-assets-hot');file_put_contents($hot,'http://assets.example.test');app(\Illuminate\Foundation\Vite::class)->useHotFile($hot);
$unreadable=[];$check=static function(string $label,\Closure $run)use(&$unreadable):void{try{$run();}catch(\Throwable $e){$unreadable[$label]=$e::class.': '.$e->getMessage();fwrite(STDERR,$label.': '.$unreadable[$label]."\n");}};
$stored=$d->fresh()->getRawOriginal('renewal_policy');DB::table('domains_domains')->where('id',$d->id)->update(['renewal_policy'=>'batch6-explicit-unreadable-fixture']);
$check('staff domain',function()use($view,$d):void{$view()->assertSuccessful()->assertSee(DomainDecisions::CHECK_KEY);same([],\Paymenter\Extensions\Servers\Domains\Admin\Actions\HoldingActions::make($d->fresh()),'Unreadable policy offers no stop or resume');});
$check('registrar account',fn()=>Livewire::actingAs($actor)->test(\Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::class,['account'=>$d->server_id])->assertSuccessful()->assertSee(DomainDecisions::UNREADABLE));
$customer=$d->service->user;$presenter=new \Paymenter\Extensions\Servers\Domains\Holding\Customer\NativePresenter($owners,$native,new \Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\HolderPricing());
// /dashboard calls this exact native service DTO adapter before rendering its renewal strip.
$check('customer dashboard',function()use($presenter,$customer,$d):void{$dto=$presenter->services($customer,[$d->service_id])[$d->service_id];expect($dto->renewal!=='On'&&$dto->renewNow===[]&&$dto->autoRenew===[]&&!$dto->autoPay,'Unreadable policy cannot offer renewal');});
$check('customer /domains',function()use($customer,$d):void{Auth::setUser($customer);config(['settings.default_currency'=>'USD']);$request=\Illuminate\Http\Request::create('/domains');$request->setUserResolver(fn()=>$customer);expect(str_contains(app(\Paymenter\Extensions\Servers\Domains\Http\Controllers\OwnedDomainController::class)->index($request)->render(),$d->domain),'Customer list retains unreadable domain');});
DB::table('domains_domains')->where('id',$d->id)->update(['renewal_policy'=>$stored]);Auth::setUser($actor);
$observation=$d->fresh()->getRawOriginal('observation');DB::table('domains_domains')->where('id',$d->id)->update(['observation'=>'batch6-explicit-unreadable-fixture']);
$check('staff unreadable observation',fn()=>$view()->assertSuccessful()->assertSee(DomainDecisions::CHECK_KEY));
// A confirmed departure keeps its saved record and Billing beside the unreadable read, whichever DNS case it saved.
$kept=$d->fresh()->only(['status','renewal_policy']);$seed=static fn(array $values)=>$d->fresh()->forceFill($values)->saveQuietly();
foreach(['other','registrar'] as $case){
    $seed(['status'=>'departed','renewal_policy'=>[...$kept['renewal_policy'],'departure'=>['reason'=>array_key_first(\Paymenter\Extensions\Servers\Domains\Holding\Retention\HoldingDeparture::REASONS),'note'=>'Synthetic departure note','actor_id'=>(int)$actor->id,'confirmed_at'=>$clock->now()->format(DATE_ATOM),'dns_case'=>$case,'invoices'=>[]]]]);
    $check('confirmed departure, '.$case,fn()=>$view()->assertSuccessful()->assertSee('Synthetic departure note')->assertSee('Service #'.$d->service_id));
}
$seed($kept);
// A cached manual result outlives encrypted facts becoming unreadable. Both result paths must still render.
$job=new SyncDomainRecords((int)$actor->id,(int)$d->id,$d->authority_generation,$d->account_fingerprint);
$key=$job->uniqueId().':result';$before=$d->fresh()->getRawOriginal();
foreach(['Sync retry scheduled',"Couldn't read all records"] as $title){
    $result=['title'=>$title,'body'=>'Saved partial sync result.'];Cache::put($key,$result,SyncDomainRecords::UNIQUE_FOR);
    $check('cached '.$title,function()use($view,$d,$key,$result,$before):void{
        same($result,SyncDomainRecords::result($d->fresh()),'Unreadable observation cannot prove that a retry result was superseded');
        $view()->assertSuccessful()->assertSee(DomainDecisions::CHECK_KEY);
        same([],DomainEditActions::for($d->fresh())['rows'],'Unreadable observation grants no record edits');
        same($result,Cache::get($key),'Rendering retains the cached result');
        same($before,$d->fresh()->getRawOriginal(),'Rendering preserves unreadable domain storage');
    });
}
Cache::forget($key);DB::table('domains_domains')->where('id',$d->id)->update(['observation'=>$observation]);
$acquisition=$d->operations()->whereIn('action',['register','transfer'])->orderByDesc('id')->firstOrFail();$payload=$acquisition->getRawOriginal('payload');DB::table('domains_operations')->where('id',$acquisition->id)->update(['payload'=>'batch6-explicit-unreadable-fixture']);
$check('staff unreadable contacts',function()use($view,$d):void{$view()->assertSuccessful()->assertSee(DomainDecisions::CHECK_KEY);expect(!isset(DomainEditActions::for($d->fresh())['rows']['Contacts']),'No contact edit without a current digest');});DB::table('domains_operations')->where('id',$acquisition->id)->update(['payload'=>$payload]);
// A lost purchase is the oldest unresolved request on its account. Both staff pages still show its holding or history.
[$lost]=$prepare(placeholderComFixtureName('unreadable-acquisition-placeholder.com'),'null');
$holding=$lost->domain;
$reply=DB::table(OperationSchema::EVIDENCE)->where(['operation_id'=>$lost->id,'kind'=>'reply'])->sole();
DB::table(OperationSchema::EVIDENCE)->where('id',$reply->id)->update(['evidence'=>'unreadable-acquisition-reply']);
$check('staff domain list with unreadable acquisition',fn()=>Livewire::actingAs($actor)->test(ListDomains::class)
    ->assertSuccessful()->searchTable($holding->domain)->assertCanSeeTableRecords([$holding]));
$check('staff holding history with unreadable acquisition',function()use($actor,$holding,$lost):void{
    $history=Livewire::actingAs($actor)->test(RequestsRelationManager::class,['ownerRecord'=>$holding,'pageClass'=>ViewDomain::class])->assertSuccessful();
    $links=collect($history->instance()->getTableRecords()->items())->pluck('url');
    expect($links->contains(OperationResource::getUrl('view',['record'=>$lost])),'History links to the original request');
});
expect(!RegistrarAnswers::readable($lost->fresh()),'Unreadable acquisition evidence cannot support a staff answer');
same([],$unreadable,'Unreadable saved data renders without granting an edit or renewal');

echo "Unreadable staff and customer domain pages passed.\n";$nativeSuccessful=true;
