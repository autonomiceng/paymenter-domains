<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Native staff domain page and action boundaries.
declare(strict_types=1);
require __DIR__.'/Support/staff-domain-edits.php';
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\{Auth,DB};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages\ViewDomain;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\RelationManagers\RequestsRelationManager;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\DomainEditActions;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{DomainObservation, ObservationSchema};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountReadBudget;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementForms;
$view()->assertSee('Email auth code');
require __DIR__.'/Support/staff-site-nameservers.php';
// Nameservers: the owner's validation and messages, then one credited request.
$before=Operation::count();$edit('Nameservers','nameservers',['nameservers'=>'ns1.example.com.'])->assertNotified("Couldn't save this change");
same($before,Operation::count(),'Rejected nameservers queue nothing');
$edit('Nameservers','nameservers',['nameservers'=>"NS5.example.com.\nns6.example.com"])->assertNotified(ManagementForms::REQUESTED);
$op=$last('nameservers');same('succeeded',$op->state,'Staff response termination starts and confirms the saved edit');same((int)$actor->id,(int)$op->authorized_by,'Credited to the staff member');
same(['ns5.example.com','ns6.example.com'],$op->payload['nameservers'],'Same normalization as the owner form');
// Real queued free changes must not offer purchase controls or an inapplicable status read.
// Native Filament visibility is the boundary; a pure predicate test would miss permission/action wiring.
// The saved edit already completed after the response; build separate unsent work for these checks.
$op=$management->request($actor,$d->id,'nameservers',$op->payload,bin2hex(random_bytes(32)),$driver);
$permissions=$actor->role->permissions;
$actor->role->update(['permissions'=>[...$permissions,'admin.invoices.update',...array_map(
    \Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::permission(...),
    array_keys(\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::ACTIONS))]]);
commerceReject(fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationWrites::hold($op,[]));
foreach(['queued','held','rejected'] as $stateName){
    $op->update(['state'=>$stateName]);
    $request=Livewire::actingAs($actor)->test(\Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages\ViewOperation::class,['record'=>$op->id]);
    foreach(['hold','release','refund','credit','replacement','recheck','resume_reads'] as $action){$request->assertActionHidden($action);}
    if($stateName==='queued'){$request->assertDontSee('More');}
}
$op->update(['state'=>'queued']);$actor->role->update(['permissions'=>$permissions]);
// A sent request with no answer yet blocks the next edit, as it does for the owner, and the page says so.
$op->update(['state'=>'uncertain']);$busy=DomainEditActions::for($d->fresh());same([],$busy['rows'],'An unresolved request blocks the next edit');$view()->assertSee(ManagementForms::REQUESTED)->assertSee('wire:poll.2s',false);$op->update(['state'=>'queued']);
$finish($op);
// A renewal with an unconfirmed result holds changes on the domain. The capture shows the page says so once.
$renewal=$op->replicate();$renewal->fill(['operation_key'=>'held-renewal-one-notice','action'=>'renew','state'=>'uncertain','funding_basis'=>'paid_invoice'])->save();
same($renewal->id,DomainEditActions::for($d->fresh())['request'],'The unconfirmed renewal holds changes on the domain');
DB::table('domains_operations')->where('id',$renewal->id)->delete();

// History names the staff member, and the customer sees Staff.
Livewire::actingAs($actor)->test(RequestsRelationManager::class,['ownerRecord'=>$d->fresh(),'pageClass'=>ViewDomain::class])->assertSee('Sam Support');
$row=collect($owners->present($d->fresh())->progress)->firstWhere('label','Nameservers');same('Staff',$row['by']??null,'Customer history says Staff');

// Lock: the owner's warning and the same request.
$lock = $open('Transfer lock','lock')->assertMountedActionModalSee(ManagementForms::lockRisk($d->domain));
submitStaffAction($lock, ['locked'=>'0'])->assertNotified(ManagementForms::REQUESTED);
$op=$last('lock');same(false,$op->payload['locked'],'Staff lock change reaches the request');$finish($op);

// Contacts: one contact for every role, with the owner's warning and messages.
$contacts=$open('Contacts','contacts')->assertMountedActionModalSee(ManagementForms::CONTACTS_RISK);
$saved=$owners->present($d->fresh())->management['contacts']['saved'];
// The editor shows the saved phone as people write it, as the customer form does.
$readablePhone=\Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails::readablePhone($saved['phone'],$saved['country']);
expect(preg_match('/^\+[0-9]{1,3}\.[0-9]+$/D',$saved['phone'])===1&&preg_match('/^\+[0-9]{1,3} /',$readablePhone)===1,'The saved phone is in registry form and reads with a space: '.$readablePhone);
$contacts->assertActionDataSet(['phone'=>$readablePhone]);
$count=$d->operations()->where('action','contacts')->count();
submitStaffAction($contacts, [...$saved,'email_address'=>'not-an-email'])->assertNotified("Couldn't save this change");
same($count,$d->operations()->where('action','contacts')->count(),'Rejected contact queues nothing');
// A modal opened before a completed contact change must not restore the old owner email.
$staleContacts=$open('Contacts','contacts');
$newContact=[...$saved,'first_name'=>'Changed','email_address'=>'new-owner@example.com'];
$freshContacts=$open('Contacts','contacts')->setActionData($newContact);$contactReplay=clone $freshContacts;
$freshContacts->callMountedAction()->assertNotified(ManagementForms::REQUESTED);
$op=$last('contacts');same(['all',$newContact],[$op->payload['role'],$op->payload['contact']],'Only editable contact fields reach the request');$finish($op);
$before=Operation::count();$contactReplay->callMountedAction()->assertNotified(ManagementForms::REQUESTED);
same($before,Operation::count(),'A finished contact save stays idempotent after saved contacts change');
$staleContacts->callMountedAction();same($before,Operation::count(),'An old contact modal cannot queue the former owner email');
$staleContacts->assertNotified(Filament\Notifications\Notification::make()->danger()->title("Couldn't save this change")->body('This changed after you opened it. Reload the page and try again.'));

// A competing save after the modal's first check is compared again under the domain lock.
foreach (['queued','completed'] as $race) {
    $modal=$open('Contacts','contacts');
    $current=$owners->present($d->fresh())->management['contacts']['saved'];
    $first=null;$before=null;$armed=true;
    $firstInput=['role'=>'all','contact'=>[...$current,'first_name'=>'Concurrent '.$race]];
    $racePorts=new OwnerPorts(function($binding)use(&$armed,&$first,&$before,$firstInput,$race,$management,$actor,$d,$driver,$finish){
        if($armed){
            $armed=false;
            $first=$management->request($actor,$d->id,'contacts',$firstInput,hash('sha256','staff-first-'.$race),$driver);
            if($race==='completed'){$finish($first);}
            $first=$first->fresh();$before=[$d->operations()->count(),$first->state,$first->payload,$first->policy];
        }
        return $driver;
    });
    app()->instance(ManagementForms::class,new ManagementForms($management,$racePorts));
    try {
        submitStaffAction($modal, [...$current,'city'=>'Stale City']);
        expect($first!==null,'The concurrent staff save runs after the modal check');
        same($race==='queued'?'queued':'succeeded',$first->fresh()->state,'The first staff save reaches '.$race);
        same($before,[$d->operations()->count(),$first->fresh()->state,$first->fresh()->payload,$first->fresh()->policy],'The locked staff comparison preserves the '.$race.' first save');
        $modal->assertNotified(Filament\Notifications\Notification::make()->danger()->title("Couldn't save this change")->body('This changed after you opened it. Reload the page and try again.'));
    } finally {app()->forgetInstance(ManagementForms::class);}
    if($race==='queued'){$finish($first);}
}

// The live dispute must stop both owner and staff before any transfer-out request is queued.
require_once __DIR__.'/Support/money-receipt.php';
class ManagementDisputeGateway extends MoneyReceiptGateway {
    public static array $holds=[];
    public function accountDisputes(App\Models\User $user):array {return self::$holds;}
}
class_alias(ManagementDisputeGateway::class,'Paymenter\Extensions\Gateways\AeStripe\AeStripe');
App\Models\Gateway::create(['extension'=>'AeStripe','name'=>'Synthetic Stripe','type'=>'gateway','enabled'=>true]);
$originalInvoice=$d->operations()->where('action','register')->firstOrFail()->invoice_id;
$hold=['invoice_id'=>(int)$originalInvoice,'dispute'=>'stripe:dispute:synthetic_management','amount_minor'=>100,'state'=>'open','bill_invoice_id'=>null];
$finish($management->request($user,$d->id,'auth_code_email',[],hash('sha256','email-before-dispute'),$driver));
ManagementDisputeGateway::$holds=[$hold];
$before=Operation::count();
foreach([$user,$actor] as $who){
    foreach(['lock'=>['locked'=>false],'auth_code_email'=>[]] as $action=>$payload){
        try{$management->request($who,$d->id,$action,$payload,hash('sha256','dispute-'.$who->id.$action),$driver);expect(false,'Dispute must refuse '.$action);}
        catch(DomainException $error){expect(str_contains(strtolower($error->getMessage()),$who->id===$user->id?'open a ticket':'release hold'),'Refusal gives the actor a next step');}
    }
}
same($before,Operation::count(),'Held transfer-out requests queue nothing');
$op=$management->request($user,$d->id,'lock',['locked'=>true],hash('sha256','dispute-lock-on'),$driver);
$finish($op);
$managementPage=$owners->present($d->fresh());
foreach(['lock','auth_code_email'] as $setting){
    same([],$managementPage->management[$setting]['actions'],'Held transfer-out control is unavailable: '.$setting);
    expect(str_contains((string)($managementPage->management[$setting]['transferHeld']['customer']??''),'/invoices/'.$hold['invoice_id']),'Held control gives a next step, also just after an email: '.$setting);
}
expect(isset($managementPage->management['nameservers']['actions']['nameservers']),'Other management remains available');
$view()->assertSee('Release hold in Billing');
$actor->role->update(['permissions'=>[...$actor->role->permissions,StaffOperationReview::permission('release')]]);
\Paymenter\Extensions\Servers\Domains\Money\Returns\AccountMoneyHolds::release($actor,(int)$user->id,hash('sha256',$hold['dispute']));
$allowed=$management->available($user,$d->fresh(),$driver,['lock','auth_code_email','nameservers']);
same(['lock','nameservers'],$allowed,'Staff release restores transfer-out actions without waiting for a scan; the email just sent keeps its own wait');

echo "Staff nameserver, lock and contact edits passed.\n";$nativeSuccessful=true;
