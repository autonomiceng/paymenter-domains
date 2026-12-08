<?php
// Installed customer DTO ownership and binding acceptance. MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$pricingNoticeScopes=require __DIR__.'/Support/pricing-editor-notice-scopes.php';
require __DIR__.'/Support/runtime-presenter-fixture.php';
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
// Advisory pages bound decrypt/financial history independently from complete mutation checks.
$history=DB::table('domains_operations')->where('domain_id',$d->id)->first();$history=(array)$history;unset($history['id']);$history['invoice_item_id']=null;$extras=[];
for($j=0;$j<100;$j++){$history['operation_key']=hash('sha256','advisory-history-'.$j);$extras[]=DB::table('domains_operations')->insertGetId($history);}
try{\Paymenter\Extensions\Servers\Domains\Services\HoldingLocks::take($d,null,true);expect(false,'Unbounded advisory history refused');}catch(DomainException $e){expect(str_contains($e->getMessage(),'history'),'Bounded advisory history fails closed');}
DB::table('domains_operations')->whereIn('id',$extras)->delete();
same($pairs[0],$pairs[1],'Installed holding surfaces are identical');
$batch=$presenter->services($user,Domain::pluck('service_id')->all());same(2,count($batch),'Bounded native service batch');
commerceReject(fn()=>$presenter->services($user,array_fill(0,251,1)));
$route=app('router')->getRoutes()->getByName('filament.admin.resources.servers.edit');same(\App\Admin\Resources\ServerResource\Pages\EditServer::class,explode('@',$route->getActionName())[0],'Native generic editor route unchanged');
// Cached native routes and open pages keep their vanilla classes across hydration.
$open=[\Livewire\Livewire::actingAs($staff)->test(\App\Admin\Resources\ServerResource\Pages\EditServer::class,['record'=>$server->id]),
    \Livewire\Livewire::actingAs($staff)->test(\App\Admin\Resources\ServiceResource\Pages\EditService::class,['record'=>$d->service_id])];
$router=app('router');$allRoutes=$router->getRoutes();$cached=new \Illuminate\Routing\RouteCollection;
foreach($allRoutes as $route){$r=clone $route;$r->prepareForSerialization();$cached->add($r);}
$file=$fixture.'/bootstrap/cache/domains-editor-routes.php';file_put_contents($file,'<?php return '.var_export($cached->compile(),true).';');$router->setCompiledRoutes(require $file);
foreach(['servers'=>$server->id,'services'=>$d->service_id] as $kind=>$id){
    $resource=$kind==='servers'?\App\Admin\Resources\ServerResource::class:\App\Admin\Resources\ServiceResource::class;
    $routeName=$resource::getRouteBaseName(\Filament\Facades\Filament::getCurrentPanel()).'.edit';$matched=$router->getRoutes()->match(\Illuminate\Http\Request::create(route($routeName,['record'=>$id],false)));
    $class=explode('@',$matched->getActionName())[0];same($kind==='servers'?\App\Admin\Resources\ServerResource\Pages\EditServer::class:\App\Admin\Resources\ServiceResource\Pages\EditService::class,$class,'Cached route resolves vanilla editor');
    \Livewire\Livewire::actingAs($staff)->test($class,['record'=>$id])->assertSuccessful()->call('$refresh')->assertSuccessful();
}
foreach($open as $page){$page->call('$refresh')->assertSuccessful();} // Pages mounted before the cache change still hydrate.
$router->setRoutes($allRoutes);app('url')->setRoutes($allRoutes);
expect($router->getRoutes()->getByName('filament.admin.resources.domains.view')!==null,'Native discovered domain route survives cache fixture');
// Published reads answer from the owner's records and never for another account.
use App\Models\Service;
use Paymenter\Extensions\Servers\Domains\Contracts\{NoticeChanged,Notices,Reads};
$service=Service::findOrFail($d->service_id);$op=$op->fresh();
expect(Reads::ownsHolding($user,$d->id)&&!Reads::ownsHolding($foreign,$d->id),'Holding ownership needs the native owner');
expect(Reads::ownsInvoice((int)$op->invoice_id)&&!Reads::ownsInvoice(0),'Issued request binds its invoice');
expect(Reads::hasHoldingForServices([0,$d->service_id])&&!Reads::hasHoldingForServices([0]),'Holding found by native service');
same(['pending','reserved',null],[Reads::reservationStatus($d->domain,$user),Reads::reservationStatus($d->domain,$foreign),Reads::reservationStatus('free-'.$d->domain,$user)],'Unfinished order reserves its name');
same([null,null],[Reads::effectiveExpiry($service),Service::whereKey($service->id)->selectRaw(Reads::effectiveExpirySql().' as e')->value('e')],'No expiry before the registrar confirms one');
DB::table('domains_domains')->where('id',$d->id)->update(['status'=>'active','provider_expires_at'=>'2027-03-04']);
same(['2027-03-04','2027-03-04'],[Reads::effectiveExpiry($service),substr((string)Service::whereKey($service->id)->selectRaw(Reads::effectiveExpirySql().' as e')->value('e'),0,10)],'Registrar expiry replaces the service date');
same([[strtolower($d->domain)],[],null],[Reads::activeNames($user),Reads::activeNames($foreign),Reads::reservationStatus($d->domain,$user)],'Active names are the owner\'s only');
DB::table('domains_domains')->where('id',$d->id)->update(['status'=>$d->status,'provider_expires_at'=>null]);
$account=DB::table('domains_accounts')->where('server_id',$d->server_id)->first();same(false,Reads::hasLiveAccount(),'Test accounts are not live');
DB::table('domains_accounts')->where('id',$account->id)->update(['environment'=>'live','processing_enabled'=>false]);same(true,Reads::hasLiveAccount(),'A disabled live account still counts');
DB::table('domains_accounts')->where('id',$account->id)->update(['environment'=>$account->environment,'processing_enabled'=>$account->processing_enabled]);
$reader=auth()->user();auth()->setUser($user);same(null,Reads::staffServiceStatus($service),'Customers get no staff status');
auth()->setUser($staff);$status=\Paymenter\Extensions\Servers\Domains\Admin\Support\DomainFacts::status($d->fresh());
same(['label'=>$status['label'],'tone'=>$status['tone'],'tooltip'=>\Paymenter\Extensions\Servers\Domains\Admin\Support\DomainFacts::statusLine($status)],Reads::staffServiceStatus($service),'Staff status matches the Domains page');
$reader?auth()->setUser($reader):auth()->forgetUser();
same(false,Reads::complimentary($user),'No complimentary grant');
// Notice facts: after-commit change, then a locked read inside the sender's transaction.
$seen=[];\Illuminate\Support\Facades\Event::listen(NoticeChanged::class,function(NoticeChanged $e)use(&$seen){$seen[]=[$e->serviceId,$e->kind,$e->ref];});
DB::transaction(function()use($op,&$seen){$op->update(['safe_code'=>'contact_details_required']);same([],$seen,'No notice event before commit');});
same([[(int)$d->service_id,'domain',(int)$d->id]],$seen,'Registration change publishes its holding after commit');
try{Notices::noticeFacts($service,'domain',$d->id);expect(false,'Notice facts outside the sender transaction refused');}catch(LogicException){}
DB::transaction(function()use($d,$op,$service,$user){
    same(['key'=>(int)$op->id,'domain'=>$d->domain,'domain_id'=>(int)$d->id,'notice'=>'details_required'],Notices::noticeFacts($service,'domain',$d->id),'Contact hold notice facts');
    $other=Service::where('user_id',$user->id)->whereKeyNot($service->id)->firstOrFail();
    same([null,null,null],[Notices::noticeFacts($other,'domain',$d->id),Notices::noticeFacts($service,'renewed',$op->id),Notices::noticeFacts($service,'hosting',$d->id)],'Another service, kind or request gets no facts');
});
$seen=[];DB::transaction(fn()=>\Paymenter\Extensions\Servers\Domains\Services\ContactSetup::recoveryWrite(fn()=>$op->update(['safe_code'=>'staff_review_required'])));same(1,count($seen),'Each committed change publishes once');
DB::transaction(fn()=>same(null,Notices::noticeFacts($service,'domain',$d->id),'A staff hold sends no notice'));
$pricingNoticeScopes();
echo "Installed paired native checkout, held status, service/batch/invoice DTO and foreign-owner refusal passed.\n";$nativeSuccessful=true;
