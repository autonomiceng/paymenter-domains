<?php
// Native Filament actions and financial boundaries; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
require __DIR__.'/renewal-execution.php';
require __DIR__.'/staff-panel.php';
use App\Models\{Credit,InvoiceTransaction};
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationSchema;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\NativeIntentSchema;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationSchema, ObservationWork};
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
staffPanel(); ObservationSchema::install(); NativeIntentSchema::install();
app()->instance(Clock::class,$clock); app()->instance(Refunds::class,new Refunds($clock));
app()->instance(Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalCompletion::class,new Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalCompletion($renewBindings,$clock));
app()->instance(Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation::class,$reconcile);
app()->instance(ObservationWork::class,new ObservationWork());
$all=[Staff::VIEW,'admin.domains.manage','admin.domains.fund','admin.invoices.update'];
foreach(array_keys(StaffOperationReview::ACTIONS) as $action){$all[]=StaffOperationReview::permission($action);}
$staff=staffUser($all); Auth::setUser($staff); $service=new StaffOperations($clock);
$ticket=fn($op,$action)=>StaffOperationReview::ticket($staff->id,$op->domain_id,$op->id,$action,StaffOperationReview::stamp($op->fresh(),$op->domain->fresh()),$clock);
$run=fn($op,$action,$key=null)=>$service->run($staff,$op->domain_id,$op->id,$action,$key??$ticket($op,$action),'Reviewed current evidence');
// These isolated tests first complete a real purchase to set up the holding's read facts.
$removeFixtureRequest = static function (int $id): void {
    DB::transaction(static function () use ($id): void {
        $steps = DB::table(OperationSchema::STEPS)->where('operation_id', $id);
        DB::table(OperationSchema::EVIDENCE)->where('operation_id', $id)->delete();
        DB::table(OperationSchema::ATTEMPTS)->whereIn('step_id', (clone $steps)->select('id'))->delete();
        $steps->delete();
        DB::table('domains_operations')->where('id', $id)->delete();
    });
};
$held=static function($name)use($new,$tlds){
    // The real paid order predates its later processing pause; current checkout refuses paused accounts.
    $account=\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$tlds[0]->server_id)->sole();$processing=$account->processing_enabled;
    DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>true]);
    try{$op=$new($name);}finally{DB::table('domains_accounts')->where('id',$account->id)->update(['processing_enabled'=>$processing]);}
    $op->update(['state'=>'held','safe_code'=>'staff_review_required']);return $op->fresh();
};
$credit=fn()=>Credit::where('user_id',$user->id)->sum('amount');
