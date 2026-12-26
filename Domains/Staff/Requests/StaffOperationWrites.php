<?php
// Enom444f31c staff DomainOperations paths; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationTerminalProof;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{
    ManagementAuthority, ManagementEvidence, ManagementSequence,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Money\Returns\{RefundPayment, RefundProof};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt, AcquisitionResult, AcquisitionRetryProof, OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
/** Explicit local writers. Never clears attempt evidence, sends a request or releases paid uncertainty. */
final class StaffOperationWrites
{
    /** Shared action/state eligibility for the offer and writer; locked attempt proof is still required below. */
    public static function holdable(Operation $op): bool
    {
        return in_array($op->state,OperationEvent::CLAIMABLE,true)
            &&in_array($op->action,['register','transfer','renew'],true);
    }
    /** Read-only offer; the writer repeats the same attempt proof under its locks. */
    public static function canHold(Operation $op): bool
    {
        if(!self::holdable($op)){return false;}
        try { self::requireUnattempted($op,['domain'=>$op->domain]);return true; }
        catch(\Exception){return false;}
    }
    public static function hold(Operation $op,array $l): void
    {
        if(!self::holdable($op)) {
            throw new \DomainException('Only an unattempted queued request can be held.'); }
        self::requireUnattempted($op,$l); Operations::apply($op, OperationEvent::Hold, ['safe_code'=>'staff_review_required']);
        if (AcquisitionAttempt::key($op->action) !== null) { AcquisitionResult::schedule($op, null, null); }
    }
    public static function disposition(Operation $op,array $l): void
    {
        if(!in_array($op->state,['succeeded','rejected'],true)) { throw new \DomainException('Terminal request required.'); }
        $refunded=$op->state==='rejected'&&$op->safe_code==='refund_approved'&&$op->returnDecided()&&$op->closeAuthority()!==null;
        if($refunded){RefundProof::requireUnsent($op,$l['domain']);RefundPayment::requireCurrent($op,$l);}
        $completed=$op->state==='succeeded'&&in_array($op->action,['register','transfer','renew'],true)
            &&RenewalAuthority::resolved($op,$l['domain'],AccountBindings::binding($l['account']));
        if(!$completed&&!$refunded&&!OperationTerminalProof::safe($op,$l['domain'])&&!ManagementEvidence::resolved($op,$l['domain'])) {
            throw new \DomainException('A proven terminal outcome is required. Re-check the original attempt.'); }
        // Acknowledges existing engine proof. It changes no outcome, financial marker or reservation.
    }
    /** A free change whose send is unknown, on its own or a step of a longer one. Reads alone never settle it, so only staff can. The offer and the writer use this one test. */
    public static function failable(Operation $op): bool
    {
        try { $p=$op->policy['management']??null; $sealed=$op->managementAttempt()?->sealed()??false; } catch (\Exception) { return false; }
        return is_array($p)&&!($op->managementAttempt()?->facts?->reading(app(Clock::class)->now()) ?? false)
            &&$op->funding_basis==='non_billable_management'&&$op->invoice_id===null&&$op->state==='uncertain'&&$sealed;
    }
    /** Records the final failed result. Sends nothing; the domain's real settings still come from the normal reads. $actor: the staff member, or null when it closes by itself. */
    public static function markFailed(Operation $op,array $l,\DateTimeImmutable $now,?int $actor): void
    {
        if(!self::failable($op)){throw new \DomainException('Only an unconfirmed free change can be marked as failed.');}
        (new ManagementAuthority(app(Clock::class)))->fail($op, ['actor_id'=>$actor, 'at'=>$now->format(DATE_ATOM)]);
        Operations::apply($op, OperationEvent::Close, ['safe_code'=>ManagementEvidence::STAFF_FAILED, 'completed_at'=>$now]);
        ManagementSequence::end($op, $l['operations'], $now);
    }
    /** The request was never attempted and nothing was sent. */
    public static function requireUnattempted(Operation $op,array $l): void
    {
        $unattempted = match (true) {
            $op->action === 'renew' => RenewalCycles::registrarVirgin($op),
            AcquisitionAttempt::key($op->action) !== null => AcquisitionRetryProof::virgin($op),
            default => !$op->managementAttempt()?->recorded(),
        };
        if(!$unattempted||$op->completed_at!==null||!RefundProof::registrarUnattempted($op)) { throw new \DomainException('An original attempt cannot be readmitted.'); }
        RefundProof::requireUnsent($op,$l['domain']);
    }
}
