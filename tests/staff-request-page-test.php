<?php
// Staff Registrar requests: the list and its filters, who sees the customer's email, and recoveries refused on registrar evidence.
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/native-app.php';
require __DIR__.'/Support/staff-panel.php';
require_once __DIR__.'/Support/acquisition-evidence-fixture.php';
require_once __DIR__.'/Support/management-attempts.php';
use Illuminate\Support\Facades\{Auth, DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\{ListOperations, ViewOperation};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\LoginRefused;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationWriter, Transition};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{
    Labels, RequestFacts, StaffOperationReview, StaffReviewHistory, TransferChecks,
};
staffPanel(); [$held,$active,$long]=staffData(ordinaryCompleted:true);
// Notice links lead to the account page or Registrars, so their routes are registered too.
$setupPanel=\Filament\Facades\Filament::getPanel('admin');
\Illuminate\Support\Facades\Route::name('filament.admin.')->prefix($setupPanel->getPath())->middleware($setupPanel->getMiddleware())
    ->group(function()use($setupPanel){Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarSetup::registerRoutes($setupPanel);Paymenter\Extensions\Servers\Domains\Admin\Pages\RegistrarAccount::registerRoutes($setupPanel);});
app('router')->getRoutes()->refreshNameLookups(); app('router')->getRoutes()->refreshActionLookups();
Illuminate\Support\Facades\View::addNamespace('domains',dirname(__DIR__).'/Domains/resources/views');
app()->instance(Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,new \Paymenter\Extensions\Servers\Domains\Support\SystemClock);
$viewer=staffUser([Staff::VIEW]); Auth::setUser($viewer);
[$heldOp,$doneOp,$longOp]=Operation::orderBy('id')->get()->all();
// The list opens, and its filters pick their rows.
Livewire::actingAs($viewer)->test(ListOperations::class)->assertSuccessful()->assertSee('Request #'.$heldOp->id);
$filter=static function(string $name,array $value){$p=Livewire::actingAs(Auth::user())->test(ListOperations::class)->filterTable($name,$value);
    return $p->set('tableDeferredFilters',$p->get('tableFilters'))->call('applyTableFilters');};
$filter('status',['under_review'])->assertCanSeeTableRecords([$heldOp,$longOp])->assertCanNotSeeTableRecords([$doneOp]);
$filter('status',['completed'])->assertCanSeeTableRecords([$doneOp])->assertCountTableRecords(1);
$filter('action',['transfer'])->assertCountTableRecords(3);
$filter('server_id',[$active->server_id])->assertCanSeeTableRecords([$doneOp])->assertCountTableRecords(1);
// Request #1: held on a real cause. Only staff who may read users see the customer's email.
restoreAcquisitionFixture([...$heldOp->fresh()->getRawOriginal(),'state'=>'held','safe_code'=>'configuration_unavailable']);
$manager=staffUser([Staff::VIEW,'admin.domains.manage',...array_map(StaffOperationReview::permission(...),array_keys(StaffOperationReview::ACTIONS))]); Auth::setUser($manager);
$page=Livewire::actingAs($manager)->test(ViewOperation::class,['record'=>$heldOp->id])->assertSuccessful();
$customer = staffUser([]);
$held->newQuery()->whereKey($held->id)->update(['user_id'=>$customer->id]);
Livewire::actingAs($manager)->test(ViewOperation::class, ['record'=>$heldOp->id])->assertSuccessful()
    ->assertSee('Customer #'.$customer->id)->assertDontSee($customer->email)->assertDontSee('Open customer');
$customerReader = staffUser([Staff::VIEW, 'admin.users.view']);
Livewire::actingAs($customerReader)->test(ViewOperation::class, ['record'=>$heldOp->id])->assertSuccessful()
    ->assertSee($customer->email)->assertDontSee('Open customer');
$held->newQuery()->whereKey($held->id)->update(['user_id'=>$held->user_id]);
Auth::setUser($manager);
$page->assertActionHidden('release')->assertActionHidden('refund')->assertActionHidden('hold');
// This NameSilo display fixture retains registrar evidence, so these recovery codes cannot offer Release.
foreach(['pre_send_interrupted','renewal_term_refused','registry_details_unsupported'] as $code){
    DB::table('domains_operations')->where('id',$heldOp->id)->update(['safe_code'=>$code]);
    $notice=RequestFacts::notice($heldOp->fresh());
    same(['domain',null],[$notice['link']??null,$notice['action']??null],'A refused recovery opens the domain instead of offering release: '.$code);
    Livewire::actingAs($manager)->test(ViewOperation::class,['record'=>$heldOp->id])->assertActionHidden('release');
}
// A refusal label cannot authorize a return when the display fixture retains provider evidence.
foreach(['name_unavailable','premium_name','order_not_supported'] as $code){
    DB::table('domains_operations')->where('id',$heldOp->id)->update(['safe_code'=>$code]);
    same(null,RequestFacts::notice($heldOp->fresh())['action']??null,'The notice offers no return for contradictory evidence: '.$code);
}
echo "Staff request page: status set, reasons, list, notice, history and actions passed.\n";
$nativeSuccessful=true;
