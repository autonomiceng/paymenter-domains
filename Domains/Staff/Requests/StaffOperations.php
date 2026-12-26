<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{CapturedChargeReview, OperationReconciliation};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationWork;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactValidation;
use Paymenter\Extensions\Servers\Domains\Money\Returns\Refunds;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountReadBudget};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, RegistrarDown};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactRecovery;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{DomainManagement, OwnerPorts};
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalCompletion;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
final readonly class StaffOperations
{
    public function __construct(private Clock $clock) {}
    public function run(User $actor,int $domain,int $operation,string $action,string $ticket,string $reason): void
    {
        // No check is sent while the registrar refuses the login or does not answer, so this one spends neither its ticket nor a counted read.
        if(in_array($action,['recheck','resume_reads'],true)){
            $server=(int)\Paymenter\Extensions\Servers\Domains\Models\Operation::findOrFail($operation)->server_id;
            if(AccountReadBudget::loginRefused($server)!==null){throw new LoginRefused;}
            if(AccountReadBudget::down($server)!==null){throw new RegistrarDown;}
        }
        $r=new StaffOperationReview((int)$actor->id,$domain,$operation,$action,$ticket,$reason,$this->clock);
        switch($action){
            case 'approve_charge': $r->local(fn($op,$l)=>CapturedChargeReview::approve($op,$l,app(AccountBindings::class),$this->clock));break;
            case 'hold': $r->local(fn($op,$l)=>StaffOperationWrites::hold($op,$l));break;
            case 'release':
                $op=\Paymenter\Extensions\Servers\Domains\Models\Operation::findOrFail($operation);
                if($op->safe_code==='contact_details_required'){
                    try{ContactRecovery::replace($actor,$operation,$reason,$r,$this->clock);}
                    catch(ContactValidation $error){
                        throw new StaffReviewRefused($error->missingMessage());
                    }
                }else{$r->local(fn($op,$l)=>HeldRelease::release($op,$l,$this->clock)->requireApplied());}break;
            case 'disposition': $r->local(fn($op,$l)=>StaffOperationWrites::disposition($op,$l));break;
            case 'mark_failed': $r->local(fn($op,$l)=>StaffOperationWrites::markFailed($op,$l,$this->clock->now(),(int)$l['staff']->id));break;
            case 'replacement': $r->local(fn($op,$l)=>RenewalReplacements::authorize($op,$l,$r,$this->clock));break;
            case 'refund': app(Refunds::class)->refundHeld($actor,$operation,'staff_review',$r);break;
            case 'credit': app(Refunds::class)->creditRejected($operation,$r);break;
            case 'resume_reads':
                $op=\Paymenter\Extensions\Servers\Domains\Models\Operation::findOrFail($operation);
                if($op->action==='renew'){app(RenewalCompletion::class)->resume($operation,$r);}
                else{app(OperationReconciliation::class)->resume($operation,'staff_review',$r);}break;
            case 'resume_observation':
                $id=ObservationWork::currentId(Domain::findOrFail($domain));
                if(!$id){throw new \DomainException('No scheduled read work matches the current domain account, generation and phase.');}
                app(ObservationWork::class)->resume((int)$id,'staff_review',$r);break;
            case 'recheck':
                $op=\Paymenter\Extensions\Servers\Domains\Models\Operation::findOrFail($operation);
                if(!in_array($op->action,['register','transfer','renew'],true)){
                    app(DomainManagement::class)->reconcileReviewed($operation,fn()=>app(OwnerPorts::class)->forDomain($op->domain),$r);
                }else{$r->read(function()use($operation,$op){
                    if($op->action==='renew'){app(RenewalCompletion::class)->run($operation, staff: true);}
                    else{app(OperationReconciliation::class)->run($operation);}
                });}break;
            default: throw new \DomainException('Unknown staff action.');
        }
    }
}
