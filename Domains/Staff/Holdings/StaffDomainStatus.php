<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainStatus, RequestStatus, State};
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, OperationQueries, PaidUncertainty, RequestFacts, TransferChecks};
/** The staff view of a domain's status: the customer's status words, with the one staff step under them.
 * Status words come from DomainStatus, except held registrations and staff-held transfers: both read Under review, amber for staff and cyan for customers. The step is staff-only.
 * Where the domain only says a request is in the way, the head word stays the customer's and the step names that request (RequestFacts::status reason).
 * Request history and every open alert stay on the domain and request pages.
 * This is the only copy of the rule: the list, the heading and the status filter all read it through DomainDecisions::status(). */
final class StaffDomainStatus
{
    /** Request states that move on their own. */
    public const MOVING = ['queued', 'pending'];
    /** Same words as the request page (RequestStatus). */
    public const UNPAID = 'Customer has not paid the invoice. Not sent yet.';
    private const NO_CODE = 'Customer has not added the auth code. Not sent yet.';
    private const NO_SETUP = 'Customer has not finished setup. Not sent yet.';
    private const REGISTERING = 'Registration in progress.';
    private const TRANSFERRING = 'Transfer in progress.';
    private const RENEWING = 'Renewal in progress.';
    /** Steps that wait on the customer or on work already running. Every other step is a job for staff. */
    private const WAITING = [TransferChecks::AUTO_TRANSFER,self::UNPAID, RequestStatus::PROCESSING, self::NO_CODE, self::NO_SETUP, self::REGISTERING, self::TRANSFERRING];
    private const CHECK = 'Check the domain.';
    /** The status already says that the expiry is missing. */
    public const NO_EXPIRY = 'Check the domain at the registrar.';
    /** Customers are sent to support (DomainPage::LATE, RESTORE). Staff are support, so they get this step instead. */
    public const LATE = 'Check with the registrar whether this domain can still be renewed.';
    /** Redemption has no renewal: the registrar restores it, for a fee, while the window lasts. */
    private const RESTORE = 'Check with the registrar whether this domain can still be restored.';
    /** The steps that are the domain's own state past expiry, text alone: the staff page says them once, under its slots. */
    public const OWN = [self::LATE, self::RESTORE];
    /** Departure ends registrar and renewal work. Retained money, loss and delivery alerts still name a staff step. */
    private const DEPARTED_STEPS = ['operation_review', 'held_obligation', 'departure_review', 'observation_review',
        'unknown_expiry', 'unknown_price', 'renewal_funds', 'renewal_unpaid', 'missing_execution', 'missing_obligation', 'imported_renewal_unproven'];
    /** $shared is the status the customer sees and $state the state it came from (DomainDecisions::status). $alerts, $renewal, $waiting and $ordersOff come from StaffDomainInputs.
     * An open alert names the step unless the row already has a specific one (a held request, an import) or has ended.
     * With no alert, an open renewal says what happens next on a domain that is otherwise Active.
     * @param array{key:string,label:string,tone:string,reason:?string} $shared
     * @param list<array{code:string,request:?int,failed?:bool,money?:bool}> $alerts
     * @return array{key:string,label:string,tone:string,reason:?string,step:?string,step_invoice?:int,request:?int,act:bool,alert:?string,next:?int} $request is set when the step names one, $act when staff have a job here, $alert when the step is that open alert, $next when the waiting request has a check scheduled */
    public static function for(array $shared, string $state, Domain $d, ?Operation $op, array $alerts, ?Operation $renewal=null, ?Operation $waiting=null, bool $ordersOff=false, ?array $accounts=null, ?array $release=null): array
    {
        $departed = $d->status === 'departed';
        if ($departed) {
            // An unreviewed charge is money staff still owe a decision on, so it outlives the registrar work.
            $alerts = array_values(array_filter($alerts, static fn (array $alert) => ($alert['money'] ?? false) || !in_array($alert['code'], self::DEPARTED_STEPS, true)));
        }
        $paying = $release === null && $state === 'awaiting_payment' && $op && Labels::paymentProcessing($op);
        if ($paying) { $shared = [...$shared, 'key' => 'payment_processing', 'label' => State::PaymentProcessing->label(), 'reason' => null]; }
        $daily = $op && in_array($state, Domain::PENDING, true) && BalanceRetries::waitingForDailyLimit($op);
        if ($daily) {
            // The order resumes on its own only while requests are on. The count already has the account.
            if ($release === null) {
                $step = RequestFacts::reason($op, accounts: $accounts);
            } else {
                $key = OperationQueries::accountKey($op->server_id, $op->registrar_key, $op->account_fingerprint);
                $step = RequestFacts::heldByOrders(null, $op, $release['accounts'][$key] ?? null, $accounts) ? RequestFacts::NOT_SENT : null;
            }
            $act = $step === RequestFacts::NOT_SENT;
            $specific = false;
            $request = null;
        } else {
            [$step, $specific, $request] = self::resolve($state, $d, $op, $accounts, $release);
            if ($paying && $step === self::UNPAID) { $step = RequestStatus::PROCESSING; }
            $act = $step !== null && !in_array($step, self::WAITING, true);
        }
        $named = null;
        if (!$specific) {
            if ($alerts) { $top = self::topAlert($alerts, $departed); [$step, $request] = self::alert($top, $d); $act = true; $named = $top['code']; }
            elseif ($renewal && in_array($state, ['active', 'expires_today', ...DomainStatus::CONTACT], true)) {
                [$step, $request, $act, $invoice] = self::renewal($renewal, $accounts, $release) + [3=>null];
                if ($invoice !== null) { $shared['step_invoice'] = $invoice; }
                if (isset($shared['owner']) && !$act) { $step = null; }
            }
        }
        // A paid order can wait without a scheduled read. Another open alert still leads.
        $next = null;
        if ($op && $request === (int) $op->id && in_array($d->status, Domain::PENDING, true)
            && rescue(fn () => RegistrarCheck::ahead($op, app(Clock::class)->now()->getTimestamp()), false, false)) {
            $others = array_filter($alerts, static fn (array $a) => !($a['code'] === 'operation_review' && ($a['request'] ?? null) === (int) $op->id));
            if ($others) { $top = self::topAlert(array_values($others), $departed); [$step, $request] = self::alert($top, $d); $act = true; $named = $top['code']; }
            else { [$step, $act, $named, $next] = [PaidUncertainty::title($op), false, null, rescue(fn () => RegistrarCheck::nextAt($op), null, false)]; }
        }
        // A held or unconfirmed transfer, and a state this version doesn't know, only say a request is in the way.
        // Staff read the customer's head word, then that request in their step. Amber only when staff must act.
        $unknown = !isset(DomainStatus::STATES[$state]);
        $behind = in_array($state, ['held', 'uncertain'], true) ? $op : ($unknown ? $waiting : null);
        // The alert repeats the status word. The status and this step say it once.
        if ($state === 'active_no_expiry' && $named === 'unknown_expiry') { $step = self::NO_EXPIRY; }
        if ($behind) {
            if ($step === self::CHECK) {
                $line = RequestFacts::status($behind, accounts: $accounts);
                [$step, $request, $act] = $line['reason'] === null ? [Labels::action($behind->action).' in progress.', null, false] : [self::sentence($line['reason']).self::ordersOrCheck($behind,$line['reason'],$accounts), $behind->id, true];
            }
            $shared = [...$shared, 'tone' => $act ? $shared['tone'] : 'info', 'reason' => null];
        } elseif ($unknown && $step === self::CHECK) {
            [$step, $request] = [$op ? 'Status missing.'.self::check($op->id) : 'Status missing. Check the domain at the registrar.', $op?->id];
        }
        if ($step === TransferChecks::AUTO_TRANSFER) {
            $shared = [...$shared, 'key' => 'pending_transfer', 'label' => 'Pending transfer', 'tone' => 'info', 'reason' => null];
        }
        // A queued registration that Orders off stop is held for staff, Under review, as its request reads. A closed order or customer setup keeps its own word.
        if (!$daily && $op && in_array($d->status,Domain::PENDING,true) && RequestFacts::heldAcquisition($op, $state==='registration_held'||$state==='registration_pending'&&$ordersOff)) {
            [$label,$tone]=RequestFacts::STATUSES['on_hold'];
            $shared=[...$shared,'key'=>'on_hold','label'=>$label,'tone'=>$tone];
        }
        return [...$shared, 'step' => $step, 'request' => $request, 'act' => $act, 'alert' => $named, 'next' => $next];
    }
    /** Late money is checked first by the caller, so it takes the step. */
    public static function late(array $shared): array
    { return [...$shared, 'step' => DomainDecisions::alertCause('acquisition_late_money'), 'request' => null, 'act' => true, 'alert' => 'acquisition_late_money']; }
    /** @return array{0:?string,1:bool,2:?int} step, whether the step is already specific, and the request it names */
    private static function resolve(string $state, Domain $d, ?Operation $op, ?array $accounts, ?array $release=null): array
    {
        if ($state === 'adoption_pending') { return ['Check open invoices.', true, null]; }
        if ($op && in_array($d->status, Domain::PENDING, true)) {
            if(TransferChecks::automaticTransfer($op)){return [TransferChecks::AUTO_TRANSFER,true,null];}
            // The paid order projection already confirms the saved code; only worker pickup is left.
            $pickup=$state==='transfer_pending'&&Operations::waitsForCode($op);
            $readyOp=$pickup?clone $op:$op;
            if($pickup){$readyOp->state='queued';}
            try { $ready=RequestFacts::readyMessage($readyOp,$accounts,$release); } catch (\Throwable $error) { return [DomainDecisions::unreadable($error,(int)$op->id).self::check($op->id),true,$op->id]; }
            if ($ready!==null) {
                return [$ready.self::ordersOrCheck($readyOp,$ready,$accounts),true,$op->id];
            }
            if (RequestStatus::needsStaff($op->state, $op->safe_code)) { return [self::stopped($op,$accounts,$release), true, $op->id]; }
            // A sent transfer whose reads stopped is a staff check, by the rule its review alert uses. That rule reads saved
            // data, so a row that can't be read names the check instead of breaking the list.
            try { $review=ObligationAlerts::sentTransferReview($op, $d, app(Clock::class)->now()->getTimestamp()); }
            catch (\Throwable $error) { return [DomainDecisions::unreadable($error,(int)$op->id).self::check($op->id),true,$op->id]; }
            if ($review) {
                return [self::sentence(TransferChecks::delayedTransfer($op) ? 'Transfer not finished.' : RequestStatus::UNCONFIRMED).self::check($op->id), true, $op->id];
            }
            if ($state === 'awaiting_payment') { return [self::UNPAID, false, null]; }
            if ($state === 'awaiting_code') { return [self::NO_CODE, false, null]; }
            if ($state === 'setup_required') { return [self::NO_SETUP, false, null]; }
            // Paid and still awaiting payment or a saved code: the sweep picks it up on its own.
            if ($state !== 'needs_review' && !$pickup && !in_array($op->state, self::MOVING, true) && !Operations::waitsForPayment($op)) {
                return [match ($op->state) {
                    'rejected' => RequestStatus::closed($op->state, $op->safe_code) ? 'Request cancelled.' : 'Request failed.',
                    'succeeded' => 'Request done, but the domain is still pending.', default => 'Request status unclear.',
                }.self::check($op->id), false, $op->id];
            }
        }
        return [...match ($state) {
            'registration_pending' => [self::REGISTERING, false],
            'transfer_pending' => [self::TRANSFERRING, false],
            'active', 'expires_today', 'verify_email', 'suspended', 'contacts_incomplete' => [null, false],
            'needs_review' => ['Check the domain and its requests.', false],
            'expired' => [self::LATE, true],
            'redemption' => [self::RESTORE, true],
            'departed', 'departed_deleted' => [null, false],
            'registration_rejected', 'transfer_rejected', 'cancelled' => [null, true],
            'active_no_expiry' => [self::NO_EXPIRY, false],
            default => [self::CHECK, false],
        }, null];
    }
    /** @return array{0:string,1:?int} */
    private static function alert(array $alert, Domain $d): array
    {
        $step = self::sentence(DomainDecisions::alertCause($alert['code'], $d));
        if (!$alert['request']) { return [$step, null]; }
        // Some causes already end by sending staff to the request. Name it there, once.
        $open = self::check($alert['request']);
        if ($alert['failed']??false) { return ['Request failed.'.$open, $alert['request']]; }
        return [str_contains($step, ' Check the request.') ? str_replace(' Check the request.', $open, $step) : $step.$open, $alert['request']];
    }
    /** @return array{0:?string,1:?int,2:bool,3?:?int} Step, request, whether staff have a job here, and the invoice whose date the step gives. */
    private static function renewal(Operation $op, ?array $accounts, ?array $release=null): array
    {
        if ($op->state === 'waiting') {
            // Waiting for payment needs no staff action. The alert count needs no invoice wording.
            if ($release !== null) { return [null, null, false]; }
            if ($paid = RequestFacts::paidWaiting($op, $accounts)) { return [$paid, null, false]; }
            $label = Labels::requestStatus($op);
            return [$label['reason'], null, false, $label['open_invoice']['id'] ?? null];
        }
        return match (true) {
            $op->state === 'uncertain' && RegistrarCheck::ahead($op, app(Clock::class)->now()->getTimestamp()) => [self::RENEWING, null, false],
            in_array($op->state, ['held', 'uncertain'], true) => [self::stopped($op, $accounts, $release), $op->id, true],
            $op->state === 'queued' && ($ready = RequestFacts::readyMessage($op, $accounts, $release)) !== null => [$ready.self::ordersOrCheck($op, $ready, $accounts), $op->id, true],
            default => [self::RENEWING, null, false],
        };
    }
    private static function stopped(Operation $op, ?array $accounts=null, ?array $release=null): string
    {
        $cause = RequestFacts::reason($op, accounts: $accounts, release: $release);
        // A cost approval already names its one step, the Approve registrar cost button on the domain page.
        if ($cause !== null && str_starts_with($cause, 'Needs approval:') && \Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryCosts::need($op) !== null) { return $cause; }
        return self::sentence($cause ?? ($op->state === 'held' ? 'Not sent' : RequestStatus::UNCONFIRMED)).self::check($op->id);
    }
    private static function check(int $id): string { return ' Check request #'.$id.'.'; }
    /** One step: a request that waits only on Orders names the switch, since its page says no more; any other names the request. */
    private static function ordersOrCheck(Operation $op, string $reason, ?array $accounts=null): string
    { return $op->state==='queued'&&OperationQueries::ordersOff($op,$accounts)?RequestFacts::ordersStep($reason):self::check($op->id); }
    /** A request to check leads, as in the domain page's head (DESIGN: the staff job reads Check request #N). Then the first danger alert, else the oldest. */
    /** The alert the step names. Live, a request review leads. After a departure the registrar request is over, so money
     * still moving (a refund repair, a funds review, a hold) leads, and a retained charge review follows. */
    private static function topAlert(array $alerts, bool $departed = false): array
    {
        if ($departed) { $alerts = array_values(array_filter($alerts, fn(array $a) => !($a['money'] ?? false))) ?: $alerts; }
        $requests = array_values(array_filter($alerts, fn(array $a) => ($a['request'] ?? null) !== null && in_array($a['code'], ['operation_review', 'held_obligation'], true)));
        $pool = $requests !== [] ? $requests : array_values($alerts);
        foreach ($pool as $alert) { if ((DomainDecisions::ALERTS[$alert['code']][1] ?? null) === 'danger') { return $alert; } }
        return $pool[0];
    }
    public static function sentence(string $text): string
    { return preg_match('/[.!?]\z/', $text) ? $text : $text.'.'; }
}
