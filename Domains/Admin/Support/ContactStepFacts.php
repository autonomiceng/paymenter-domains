<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionContinuation, AcquisitionLane, AcquisitionResult};
use Paymenter\Extensions\Servers\Domains\Services\{ContactProfileHold, ContactStepRetries};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestReads;
/** What the request page says about a paid order held at its NameSilo contact step: the readback or retry check that
 * runs next, why the order waits, and what is left for staff once the step stops retrying. */
final class ContactStepFacts
{
    public const WAIT='Registration waits for NameSilo to confirm the contact.';
    /** The readback or retry check the dispatcher runs next. None while Orders are off, since the dispatcher skips it then. */
    public static function scheduled(Operation $op): ?AcquisitionContinuation
    {
        return (ContactProfileHold::awaitingReadback($op) || ContactProfileHold::unansweredRetry($op)) && RequestReads::account($op)['account']?->processing_enabled
            ? AcquisitionResult::continuation($op) : null;
    }
    /** Why the order waits while a check is scheduled; null when none is. */
    public static function cause(Operation $op): ?string
    { return self::scheduled($op)===null?null:self::waitCause($op); }
    /** The Review notice while a check is scheduled: its cause and time, the last check, and Cancel and refund by the invoice. */
    public static function notice(Operation $op): ?array
    {
        if (($check=self::scheduled($op))===null) { return null; }
        return ['title'=>self::waitCause($op),
            'fallback'=>ContactStepRetries::exhausted($op)?'Ask domain staff to retry failed contact checks or cancel and refund.':null,
            'action'=>ContactProfileHold::awaitingReadback($op)?'release':null,'payment_action'=>'refund',
            'next_check'=>$check->lane===AcquisitionLane::ContactWait?$check->dueAt:null,'last_check'=>$op->acquisitionAttemptFacts()?->releasedAt?->getTimestamp()];
    }
    /** An unanswered step's retry stays due while Orders are off but cannot run, so the notice gives no time. Null otherwise. */
    public static function ordersPaused(Operation $op): ?array
    {
        return ContactProfileHold::unansweredRetry($op) && AcquisitionResult::continuation($op)?->lane===AcquisitionLane::ContactWait
            ? ['title'=>ContactProfileHold::RETRY_WAITS_FOR_ORDERS,'payment_action'=>'refund'] : null;
    }
    /** What stopped the step's automatic retry, and whether only Cancel and refund is left; empty while it can still retry. */
    public static function recovery(Operation $op): array
    {
        if ($op->state!=='held' || $op->safe_code!==ContactProfileHold::CODE || ($blocked=ContactStepRetries::blocked($op))===null) { return []; }
        $refund=[ContactProfileHold::RETRY_BLOCKED,ContactProfileHold::RETRY_ENDED,ContactProfileHold::RETRIED_UNANSWERED];
        return ['contact_recovery'=>match($blocked){
            ContactProfileHold::RETRY_BLOCKED=>'The order details no longer match the saved contact.',
            ContactProfileHold::RETRY_ENDED=>'The contact request ended without a usable contact.',
            ContactProfileHold::RETRIED_UNANSWERED=>$blocked,
            default=>'Ask the site administrator to enable NameSilo contact creation.',
        },'contact_refund'=>in_array($blocked,$refund,true)];
    }
    private static function waitCause(Operation $op): string
    {
        if (!ContactProfileHold::awaitingReadback($op)) { return ContactProfileHold::unansweredCause($op); }
        return ContactStepRetries::exhausted($op)?'Automatic checks stopped without confirming the contact.':self::WAIT;
    }
}
