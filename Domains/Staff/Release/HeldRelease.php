<?php
// Enom444f31c staff DomainOperations paths; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Release;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Data\ResultReason;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{ContactSetup, NewAccountLimits};
use Paymenter\Extensions\Servers\Domains\Management\Contacts\ContactDetails;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\{FundsWaits, RenewalFunding};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryInvoices;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{
    ContactProfileHold, ContactRecovery, ContactStepRetries,
};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Operation};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestReads;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview, StaffReviewRefused};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationWrites;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundPayment, RefundProof};
use Paymenter\Extensions\Servers\Domains\Renewal\{RenewalCode, RenewalEligibility, RenewalPhase};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAdmission, AcquisitionAdmissionOutcome, AcquisitionAttempt, AcquisitionLane, AcquisitionResult, AcquisitionRetryProof, OperationAttempts, OperationWriter, PurchaseSendState, StepKey, OperationEvent, Operations, Transition};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt, RenewalRetries, RenewalStanding};
/** Releases a held request back to the queue. The offer and the locked writer run the same check over complete native facts. */
final class HeldRelease
{
    /** Releases the current hold and records its acquisition bounds before the next worker can claim. */
    public static function release(Operation $op, array $l, Clock $clock): AcquisitionAdmissionOutcome
    {
        $now = $clock->now();
        self::require($op,$l,$now);
        $policy=$op->policy??[];
        $reason = $op->safe_code;
        if ($reason===NewAccountLimits::CODE) {
            $decision = NewAccountLimits::decision($policy) ?? [];
            $decision['confirmed'] = true;
            $policy = NewAccountLimits::withDecision($policy, $decision);
        }
        $queue = static fn (): array => ['safe_code'=>null,'policy'=>$policy];
        if (AcquisitionAttempt::key($op->action)) {
            $admission = match (true) {
                in_array($reason, AcquisitionRetryProof::TEST_CAPACITY_CODES, true) => AcquisitionAdmission::TestCapacity,
                $reason === 'registrar_price_increased' => AcquisitionAdmission::Price,
                ContactStepRetries::candidate($op) => AcquisitionAdmission::ContactRetry,
                default => AcquisitionAdmission::StaffRelease,
            };
            return AcquisitionResult::admit($op, $admission, $op->acquisitionAttemptFacts()?->token, $clock, $queue);
        }
        if($op->action==='renew'){
            unset($policy['renewal_execution']);$writer=OperationWriter::at($now);
            if(!in_array($reason,ResultReason::REFUSED_HOLDS,true)){$writer->releaseCurrent((int)$op->id,StepKey::renew());}
            elseif($writer->releaseUnsent(RenewalAttempt::of($op)->attempt()->token)!==Transition::Applied){throw new OperationRefused(OperationFailure::ProviderEvidence);}
        }
        Operations::apply($op, OperationEvent::Release, ['safe_code'=>null,'policy'=>$policy]);
        return AcquisitionAdmissionOutcome::Applied;
    }
    /** Read-only facts only; no locks, mutation, registrar exchange or spending grant. A request page reads them once. */
    public static function readFacts(Operation $op): array
    {
        return RequestReads::releaseFacts($op,static fn():array=>HoldingLocks::take($op->domain, staffId:Auth::id(), advisory:true, completeInvoices:true));
    }
    /** The offer: the signed-in staff member may release this request now. The writer repeats every check under its locks. */
    public static function offered(Operation $op,\DateTimeImmutable $now): bool
    {
        if($op->state!=='held'||!in_array($op->action,ReleaseDecision::ACTIONS,true)||BalanceRetries::owns($op)){return false;}
        return RequestReads::offered($op,static fn():bool=>self::offer($op,$now));
    }
    private static function offer(Operation $op,\DateTimeImmutable $now): bool
    {
        try {
            $l=self::readFacts($op);$op=$l['operations']->firstWhere('id',$op->id)??throw new \DomainException('Missing request.');$op->setRelation('domain',$l['domain']);
            StaffOperationReview::requirePermission($l['staff'],'release',$op);StaffOperationReview::requireHistory($op,'release');
            if (!AcquisitionResult::admissionOpen($op, $now)) { return false; }
            if($op->safe_code==='contact_details_required'){
                ContactRecovery::requireReplacement($op,$l,ContactDetails::collect($l['user']),$now);
            }else{self::require($op,$l,$now);}
            return true;
        }catch(\Exception){return false;}
    }
    /** Why the next worker could not send a refused order again, as a hold code, or null. A paid renewal released too late to send would be refunded instead. */
    public static function stopped(Operation $op,?Account $account,?\DateTimeImmutable $now=null): ?string
    {
        if($op->state!=='held'||!in_array($op->safe_code,ResultReason::REFUSED_HOLDS,true)){return null;}
        $renew=$op->action==='renew';$send=($now??app(Clock::class)->now())->modify('+25 seconds');
        return match(true){
            $renew&&$op->funding_basis==='paid_invoice'&&(RenewalRetries::sendUntil($op,$op->domain)<=$send||FundsWaits::elapsed($op,$send))=>FundsWaits::RENEWAL_CLOSED,
            !$account?->processing_enabled=>'processing',
            !Offers::salesFeature($binding=AccountBindings::binding($account),$op->action,!$renew)=>'write_disabled',
            default=>$renew?RenewalStanding::paused($op,$op->domain,$binding):null,
        };
    }
    /** Refuses unless the decision allows release and its unsent proof, the service, the money and the saved inputs still hold. */
    /** $automatic: the contact step's own retry (ContactStepRetries), which an unanswered contactAdd allows once and staff never. */
    public static function require(Operation $op,array $l,\DateTimeImmutable $now,bool $automatic=false): void
    {
        if ($op->safe_code===NewAccountLimits::CODE && NewAccountLimits::read()===null) {
            throw new StaffReviewRefused(NewAccountLimits::UNREADABLE);
        }
        $facts=self::facts($op,$l,$now,$automatic);$proof=ReleaseDecision::decide($facts);
        if($proof instanceof ReleaseRefusal){throw new \DomainException($proof->message($facts));}
        if(self::stopped($op,$l['account'],$now)!==null){throw new StaffReviewRefused("This order can't be sent now. Reload the page to see why.");}
        if ($proof === ReleaseProof::Unsent) {
            $prior = RefundProof::requireUnsent($op, $l['domain'], at: $now);
            if (AcquisitionAttempt::key($op->action)
                && (!ContactProfileHold::allowsPurchaseDisposition($op, \Illuminate\Support\Facades\DB::transactionLevel() > 0)
                    || (!($prior?->current && $prior->sealed()) && !RefundProof::registrarUnattempted($op, allowClaim: true)))) {
                throw new OperationRefused(OperationFailure::ProviderEvidence);
            }
        } elseif ($proof === ReleaseProof::Unattempted) {
            StaffOperationWrites::requireUnattempted($op,$l);
        }
        // A renewal's service and stops are part of its collection eligibility; staff get the cause and the next step first.
        if($op->action==='renew'){
            if(RenewalEligibility::decide($l,RenewalPhase::Collection,$op)===RenewalCode::Authority){
                throw new \DomainException("This renewal can't be released because its domain or service was cancelled or stopped. Use Cancel and refund instead.");
            }
            RenewalFunding::requireCurrent($op,$l);
        }
        else { if($l['cancel']->contains('service_id',$op->service_id)||!in_array($l['service']->status,['pending','active'],true)) { throw new \DomainException('Service lifecycle changed.'); }
            if($op->funding_basis==='complimentary'){ComplimentaryInvoices::require($op,$l);}else{RefundPayment::requireCurrent($op,$l,spending:true);}if($op->safe_code!==NewAccountLimits::CODE){ContactSetup::validate($op);}
            if($op->action==='transfer'&&(!TransferInputs::validCode($op->payload['epp']??null)||!($deadline=TransferInputs::deadline($op,$now))||$now>=$deadline)) {
                throw new \DomainException('Verified transfer payment and saved code required.'); } }
    }
    /** Reads the decision's facts in the order the checks need them; a fact the decision cannot reach is left at its default. */
    public static function facts(Operation $op,array $l,?\DateTimeImmutable $now=null,bool $automatic=false): ReleaseFacts
    {
        $code=$op->safe_code;$base=[(string)$op->state,(string)$op->action,$code];
        if($op->state!=='held'||!in_array($op->action,ReleaseDecision::ACTIONS,true)||$code==='contact_details_required'){return new ReleaseFacts(...$base);}
        if(BalanceRetries::owns($op)){return new ReleaseFacts(...$base,balancePending:true);}
        if ($code === 'processing') {
            $saved = AcquisitionResult::continuation($op);
            if ($saved?->lane === AcquisitionLane::Purchase && $saved->window?->origin === AcquisitionAdmission::StaffRelease->value) {
                return new ReleaseFacts(...$base,pausedRelease:true);
            }
        }
        $op->setRelation('domain',$l['domain']);$account=$l['account'];
        $acquisition=in_array($op->action,['register','transfer'],true);
        $deployed=static fn():bool=>$account!==null&&Offers::salesFeature(AccountBindings::binding($account),$op->action,true);
        $context=[...$base,'deployment'=>$acquisition&&$deployed(),
            'renewalCap'=>$op->action==='renew'&&$code===ReleaseDecision::RENEWAL_CAP&&$deployed()];
        $review=in_array($code,BalanceRetries::REVIEW_CODES,true)?AcquisitionRetryProof::balanceAdmissionReason($op,$l):null;
        if($review!==null){return new ReleaseFacts(...$context,balanceReview:$review);}
        $contactHold=in_array($code,ContactProfileHold::HOLDS,true);
        $context=[...$context,'balanceRetry'=>AcquisitionRetryProof::balanceRefusalRetryable($op),'contactRetry'=>ContactStepRetries::candidate($op)];
        // The retained contact step cannot be reopened or send different details; cancellation still uses its unsent proof.
        if($contactHold&&($blocked=$automatic?ContactStepRetries::blocked($op):ContactProfileHold::releaseBlocked($op))!==null){
            return new ReleaseFacts(...$context,contactBlocked:$blocked);
        }
        $refused = $op->action === 'renew' ? in_array($code, ResultReason::REFUSED_HOLDS, true) && RenewalAttempt::of($op)->locallyRefused() : (in_array($code, ['acquisition_definitely_unsent', ...ResultReason::REFUSED_HOLDS], true)
            && in_array(OperationAttempts::purchaseSend($op)->state, [PurchaseSendState::LocalRefusal, PurchaseSendState::Released], true)
            || AcquisitionRetryProof::moneyRelease($op,$now??app(Clock::class)->now()));
        return new ReleaseFacts(...$context,unsentHoldRetry:AcquisitionRetryProof::unsentHoldRetryable($op),
            accountGuardRetry:AcquisitionRetryProof::accountGuardRetryable($op), purchaseRefused: $refused);
    }
}
