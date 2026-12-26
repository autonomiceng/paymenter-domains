<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Reconciliation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, WriteMoney};
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\{DB, Log};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AttemptEvidence,Disposition,Evidence,RequestContext};
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ChangeRequest;
use Paymenter\Extensions\Servers\Domains\{Models\Account, Models\Domain, Models\Operation, Presentation\Reader, Presentation\StaffTime};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, OperationWriter, PurchaseReadOutcome, ReadToken, Operations};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{ReadFailed, ReadFailure};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, Profiles};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt, RenewalCompletion};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\{TransferPolling, TransferRejections};
/** One bounded read result, shared by background work, staff feedback and customer notices. */
final class RegistrarCheck
{
    public const ADOPTION_REFUSED = 'attempt_adoption_refused';

    public ?RequestContext $context = null;
    public PurchaseReadOutcome $readOutcome = PurchaseReadOutcome::Completed;
    public bool $adoptionRefused = false;
    public ?string $deferred = null;
    public ?array $answer = null;
    /** Set when reconciliation already counted this read toward the read limit. */
    public bool $counted = false;
    /** Set when an order history scan resolved more orders and has more to read: the next turn comes soon. */
    public bool $continued = false;
    public function __construct(private readonly Clock $clock) {}
    private ?int $historyDue = null;
    private ?string $identity = null;
    private int $order = 0;
    private array $facts = [];
    private ?array $unread = null;
    /** The check ended on an unexpected error. */
    public function failed(\Throwable $error): void { $this->unread = ['read' => null, 'cause' => ReadFailure::detail($error) ?? ReadFailure::code($error)]; }
    private array $prior = [];
    /** Called under the check's first lock, after its eligibility check and before any other early return, so every result names its attempt.
     * The saved order number ranks checks, resumes and answers even when they start in the same second. */
    public function capture(Operation $op): void
    {
        $this->identity=RegistrarAnswers::identity($op);
        $this->prior = ($op->policy['status_check']['attempt_identity'] ?? null) === $this->identity ? $op->policy['status_check'] : [];
        $this->order=self::nextOrder($op);Operations::apply($op, OperationEvent::Note, ['policy'=>[...($op->policy ?? []),'status_check_order'=>$this->order]]);
    }
    private static function nextOrder(Operation $op): int { return max(0,(int)($op->policy['status_check_order']??0))+1; }
    /** Observations do not grant completion, payment return or another send. */
    public function observe(AttemptEvidence $attempt, Evidence $facts, bool $chargeConfirmed): void
    {
        $domain=$facts->domain;
        if ($domain && $domain->binding->matches($attempt->binding) && $domain->name===$attempt->query->name) {
            $this->facts=['owned'=>$domain->owned,'expiry'=>$domain->expiry?->value,'expiry_precision'=>$domain->expiry?->precision->value,'charge_confirmed'=>$chargeConfirmed];
        }
    }
    /** A replacement read owns this attempt's status now. */
    public function discard(): void { $this->identity = null; }

    public static function answerFacts(AttemptEvidence $attempt, \DateTimeImmutable $sent): array
    {
        return ['outcome' => 'awaiting_answer', 'registrar' => Accounts::displayName($attempt->binding->registrarKey) ?? 'NameSilo',
            'answer_after' => $sent->modify('+24 hours')->getTimestamp()];
    }

    public static function readBeforeAnswer(?string $registrar): bool { return Profiles::of($registrar)?->replyNamesOrder === true; }

    public function book(Operation $op): void
    {
        $now = $this->clock->now()->getTimestamp(); $attempted = self::attempted($op);
        self::saveResult($op, ['outcome' => 'deferred', 'reason' => 'scheduled', 'at' => $now, 'next_at' => $this->next($now),
            'attempt_identity' => $this->identity, 'read_attempted' => $attempted, 'facts' => [], ...($attempted && $this->answer !== null ? [...$this->answer, 'reason' => null] : [])]);
    }
    private function next(int $now): int
    {
        $d = (int) ($this->prior['next_at'] ?? 0); $wait = $d - (int) ($this->prior['at'] ?? $d);
        return max($d, $this->historyDue ?? 0, $now + min(21600, max(300, ($now < $d ? 1 : 2) * $wait)));
    }
    public function finish(Operation $result, ?ReadToken $read = null): Operation
    {
        return DB::transaction(function () use ($result, $read): Operation {
            Domain::whereKey($result->domain_id)->lockForUpdate()->firstOrFail();
            $op = Operation::whereKey($result->id)->lockForUpdate()->firstOrFail();
            if ($read) {
                $writer = new OperationWriter($this->clock);
                $live = $writer->ownsRead($read);
                $writer->closeRead($read, !$live || $this->context?->failedExchanges() ? PurchaseReadOutcome::Interrupted : $this->readOutcome);
                if (!$live || $this->clock->now() >= $read->until) { return $op; }
            }
            if ($op->state === 'rejected' && $op->action === 'transfer' && $op->safe_code === TransferRejections::CODE) { return $op; }
            if ($this->identity===null || !hash_equals($this->identity,RegistrarAnswers::identity($op))) { return $op; }
            if ((int)($op->policy['status_check_order']??0)!==$this->order) { return $op; }
            $now = $this->clock->now()->getTimestamp();
            if ($op->state==='succeeded') { $this->answer=null; }
            $outcome = $this->answer !== null ? 'awaiting_answer' : ($this->deferred !== null ? 'deferred' : (($this->context?->completedReads() ?? 0) > 0 ? 'checked' : 'unavailable'));
            // A completed read of a lost reply counts toward the same read limit as any other check, once.
            if ($this->answer!==null && !$this->counted && ($this->context?->completedReads()??0)>0) {
                $policy=$op->policy;
                if ($op->action==='renew') { $policy['renewal_polls']=($policy['renewal_polls']??0)+1; }
                else { $policy['reconciliation']['polls']=($policy['reconciliation']['polls']??0)+1; }
                $op->policy=$policy;
            }
            // A watched transfer's next check is its read schedule (nextAt), so its result saves no time of its own.
            $next = null;
            $stopped = self::exhausted($op) || $op->action === 'renew' && RenewalCompletion::capturedChargeHeld($op);
            if (!TransferPolling::applies($op) && !$stopped && $op->state !== 'succeeded' && !$this->adoptionRefused
                && ($outcome !== 'awaiting_answer' || self::readBeforeAnswer($op->registrar_key))) {
                $next = $this->continued && $outcome === 'checked' ? $now + 60 : $this->next($now);
            }
            $exchanged = ($this->context?->exchanges() ?? 0) > 0; $unread = $this->unread ?? $this->context?->unread();
            // Staff read that the check stopped; only the log says where, never with the message.
            if (isset($unread['cause']) && !preg_match(ReadFailed::CAUSE, $unread['cause'])) { Log::warning('Registrar status check stopped on an error.', ['operation_id' => (int) $op->id, 'cause' => $unread['cause']]); }
            self::saveResult($op, ['outcome' => $outcome, 'at' => $now,
                'next_at' => $next, 'reason' => $this->adoptionRefused ? self::ADOPTION_REFUSED : $this->deferred, 'attempt_identity' => $this->identity,
                'read_attempted' => $exchanged || self::attempted($op), 'facts' => $this->facts,
                ...(!in_array($outcome, ['checked', 'unavailable'], true) || $unread === null ? [] : ['unread' => $unread]),
                ...($this->answer ?? [])], [], $exchanged);
            return $op;
        });
    }
    /** When the next automatic check of this attempt runs: a watched transfer's read schedule, otherwise the saved result's time. */
    public static function nextAt(Operation $op): ?int
    {
        if (TransferPolling::applies($op)) { return TransferPolling::schedule($op, app(Clock::class)->now()->getTimestamp())['next_read_at']; }
        return SavedCheck::nextAt($op);
    }
    private static function exhausted(Operation $op): bool
    { return $op->action === 'renew' ? ($op->policy['renewal_polls'] ?? 0) >= OperationReconciliation::POLL_LIMIT : SavedReconciliation::readsExhausted($op); }
    /** A stopped check can wake only when current history facts permit a useful read. */
    public static function due(Operation $op, \DateTimeImmutable $now): bool
    {
        if ($op->action === 'renew' && RenewalCompletion::capturedChargeHeld($op)) { return false; }
        $check = $op->policy['status_check'] ?? null;
        if ($check === null || ($check['attempt_identity'] ?? null) !== RegistrarAnswers::identity($op)) { return true; }
        if (isset($check['next_at'])) { return $check['next_at'] <= $now->getTimestamp(); }
        try {
            $attempt = ReconciliationEvidence::attempt($op, $op->domain, AccountBindings::binding(Account::where('server_id', $op->server_id)->firstOrFail()));
            return HistoryResumption::policy($op, $attempt, $now) !== null
                || Profiles::of($attempt->binding->registrarKey)?->replyNamesOrder === false && !self::exhausted($op) && !self::unreadable($op, $attempt, $now);
        } catch (\Exception) { return false; }
    }
    /** Called under the existing review locks; a resume resets scheduling, never the sealed attempt. */
    public static function resumed(Operation $op, int $now): void
    {
        // An earlier read of this same attempt still counts, so staff can record the registrar's answer after a resume.
        $kept=self::attempted($op)?['attempt_identity'=>$op->policy['status_check']['attempt_identity'],'read_attempted'=>true]:[];
        // As in finish, a watched transfer's next check is its read schedule, which the resume itself resets.
        self::saveResult($op, ['outcome' => 'scheduled', 'at' => $now, 'next_at' => TransferPolling::applies($op) ? null : $now, 'reason' => null, ...$kept],
            ['status_check_order' => self::nextOrder($op)]);
    }

    private static function saveResult(Operation $op, array $result, array $changes = [], bool $exchanged = false): void
    {
        // Last check is the latest exchange with the registrar; a booking, deferral, refusal before sending or restart keeps it.
        $read=$exchanged?$result['at']:($op->policy['status_check']['read_at']??null);
        Operations::apply($op, OperationEvent::Note, ['policy' => [...($op->policy ?? []), ...$changes, 'status_check' => [...$result,'read_at'=>$read]]]);
    }
    /** A lost reply that no accepted order history covers or will cover after the listing delay. */
    public static function lostReply(Operation $op, AttemptEvidence $attempt, \DateTimeImmutable $now): bool
    { return $op->action!=='transfer'&&$attempt->replyLost()&&self::historyPendingUntil($op,$attempt,$now)===null&&!$attempt->historyAcceptance?->covers($attempt,$now); }
    /** A NameSilo lost reply before the accepted order history can list the order. */
    private static function historyPendingUntil(Operation $op, AttemptEvidence $attempt, \DateTimeImmutable $now): ?int
    {
        $history=$attempt->historyAcceptance;
        if ($op->action==='transfer'||!$attempt->replyLost()||Profiles::of($attempt->binding->registrarKey)?->replyNamesOrder!==false||$history===null) { return null; }
        $due=$attempt->windowEnd->getTimestamp()+$history->lagSeconds;
        return $now->getTimestamp()<$due ? $due : null;
    }
    public function deferHistory(Operation $op, AttemptEvidence $attempt): bool
    {
        $this->historyDue=self::historyPendingUntil($op,$attempt,$this->clock->now());
        if ($this->historyDue===null) { return false; }
        $this->deferred='scheduled';return true;
    }
    /** Enom still reads the domain on a lost reply; a NameSilo lost reply has nothing to read. */
    public static function unreadable(Operation $op, AttemptEvidence $attempt, \DateTimeImmutable $now): bool
    { return !self::readBeforeAnswer($attempt->binding->registrarKey)&&self::lostReply($op,$attempt,$now); }
    public static function attempted(Operation $op): bool
    {
        if (in_array($op->action, ['register', 'transfer'], true) && !self::answerAttempt($op)) { return false; }
        $check=$op->policy['status_check']??[];
        return ($check['read_attempted']??false)===true&&is_string($check['attempt_identity']??null)&&hash_equals(RegistrarAnswers::identity($op),$check['attempt_identity']);
    }
    private static function answerAttempt(Operation $op): bool
    {
        $attempt = $op->acquisitionAttemptFacts();
        return $attempt?->current && $attempt->sealed() && !$attempt->released
            && $attempt->sendState !== \Paymenter\Extensions\Servers\Domains\Data\SendState::DefinitelyUnsent;
    }

    /** Plain words used everywhere this result appears. No provider payload enters the policy or UI. */
    public static function words(?array $check, bool $completed = false, Reader $reader = Reader::Staff): array
    {
        if (($check['reason'] ?? null) === self::ADOPTION_REFUSED) {
            return ['title' => 'Paymenter could not verify the saved attempt', 'body' => null];
        }
        if ($reader === Reader::Staff && !$completed && in_array($check['outcome'] ?? null, ['checked', 'unavailable'], true) && is_array($check['unread'] ?? null)) {
            return ['title' => match ($check['unread']['read'] ?? null) { null => 'The check stopped early', 'order_list' => 'Couldn’t read the whole order list', default => 'Couldn’t read an order’s details' },
                'body' => implode(' ', array_filter([HoldingReadRetry::reason($check['unread']['cause'] ?? null, null), self::STILL, self::checkedNext($check)]))];
        }
        $next = isset($check['next_at']) ? self::at((int) $check['next_at']) : null;
        return match ($check['outcome'] ?? null) {
            'awaiting_answer' => self::answerWords($check),
            'checked' => ['title' => 'Registrar checked', 'body' => $completed ? ($reader === Reader::Staff ? null : 'The request is complete. Open the domain for its details.')
                : self::STILL.' '.self::checkedNext($check)],
            'deferred' => ($check['reason'] ?? null) === 'scheduled'
                ? ['title' => $next ? 'Check scheduled' : 'Checks stopped', 'body' => self::checkedNext($check)]
                : ['title' => 'Check delayed', 'body' => (($check['reason'] ?? null) === 'send_guard' ? 'Our sending settings paused this check.' : 'Our check limit was reached.')
                .($next ? ' '.self::checkedNext($check) : ' Contact support to restart checks.')],
            'not_checked' => ['title'=>'Registrar check pending','body'=>$reader === Reader::Staff ? null : 'Use Check status to check the original attempt.'],
            'scheduled' => ['title' => 'Status checks restarted', 'body' => null],
            default => ['title' => 'Cannot check registrar', 'body' => $next ? self::checkedNext($check) : 'We could not get an answer from the registrar. Support can check the original order.'],
        };
    }
    private const STILL = 'The result is still unconfirmed.';
    private static function checkedNext(array $check): string
    {
        if (!isset($check['next_at'])) { return 'Contact support to review the original order.'; }
        return (int) $check['next_at'] <= app(Clock::class)->now()->getTimestamp() ? 'The next check is due now.' : 'The next check is at '.self::at((int) $check['next_at']).'.';
    }
    private static function answerReady(array $check): bool
    { return (int)($check['answer_after']??0)<=app(Clock::class)->now()->getTimestamp(); }
    /** The registrar's reply to the original order was lost, so its result is unknown. The words never say the registrar was
     * asked or that a check read anything: staff ask whether the order went through and what it charged, then record that. */
    private static function answerWords(array $check, ?Operation $op = null): array
    {
        $who = ($check['registrar'] ?? null) === 'Enom' ? 'Enom' : 'NameSilo';
        $ready = self::answerReady($check);
        if ($op === null) {
            $found = ($check['facts']['owned']??null)===true?'The domain is in this registrar account. ':'';
            $wait = $ready ? '' : ' You can record '.$who.'’s answer after '.self::at((int)$check['answer_after']).'.';
            return ['title'=>'Still unconfirmed','body'=>$found.'Ask '.$who.' whether it processed the original order and what it charged.'.$wait];
        }
        [$kind,$did]=$op->action==='renew'?['renewal','renewed']:['registration','registered'];
        $ask='Ask '.$who.' whether it '.$did.' the domain and what it charged.';
        if (!$ready) { return ['title'=>$ask,'answer_after'=>$check['answer_after']]; }
        return ['title'=>$ask,'primary'=>'enom_answer','last_check'=>$check['read_at']??null,
            'fallback'=>'Ask staff to record '.$who.'’s answer about this '.$kind.'.'];
    }
    /** A NameSilo lost reply that no order history covers: Check status would read nothing, so only the registrar's answer
     * settles it. A captured charge keeps its audited read. Read only. */
    public static function nothingToRead(Operation $op): bool
    {
        if (!in_array($op->action, ['register', 'renew'], true) || self::readBeforeAnswer($op->registrar_key)) { return false; }
        try {
            if (CapturedChargeReview::hasProof($op)) { return false; }
            $attempt = ReconciliationEvidence::attempt($op, $op->domain, AccountBindings::binding(Account::pageOrFail((int) $op->server_id)));
            return self::unreadable($op, $attempt, app(Clock::class)->now());
        } catch (DecryptException|\DomainException|\Illuminate\Database\Eloquent\ModelNotFoundException|\JsonException) { return false; }
    }
    public static function step(Operation $op): ?array
    {
        $check = self::status($op);
        if ($check === null) { return null; }
        $outcome = $check['outcome'] ?? null;
        if ($outcome === 'awaiting_answer') { return self::answerWords($check, $op); }
        if ($outcome === 'deferred' && ($check['reason']??null)!=='scheduled') {
            $cause=($check['reason']??null)==='send_guard'?'our sending settings paused this check':'we reached our check limit';
            if (isset($check['next_at'])) { return ['title'=>ucfirst($cause).'.','next_check'=>$check['next_at']]; }
            return ['title'=>ucfirst($cause).'.','fallback'=>'Ask staff to check status because '.$cause.'.'];
        }
        return ['title'=>match($outcome){'not_checked'=>null,'checked'=>isset($check['unread'])?self::words($check)['title'].'.':self::STILL,default=>self::words($check)['title'].'.'},'fallback'=>'Ask staff to check status with the registrar for this unconfirmed request.'];
    }
    /** The one date format these lines use, the staff pages' own: Nov 4, 2026, 1:53 PM PST. */
    private static function at(int $at): string
    { return \Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at($at); }
    /** A lost reply shows its answer step without waiting for a worker turn. Read only.
     * $known: batch-loaded reads for customer lists, the server's 'accounts' and its 'server' with settings. Its domain relation is set.
     * $renewal: the renewal's attempt facts when the page already read them. */
    public static function status(Operation $op, ?array $known = null, ?RenewalAttempt $renewal = null): ?array
    {
        $check = $op->policy['status_check'] ?? null;
        $unresolved = in_array($op->state, OperationEvent::SENT, true);
        if ($unresolved && ($check['outcome'] ?? null) === 'awaiting_answer'
            && in_array($op->action, ['register', 'transfer'], true) && !self::answerAttempt($op)) {
            return ['outcome' => 'unavailable', 'reason' => self::ADOPTION_REFUSED, 'next_at' => null];
        }
        // A check bound to an attempt that no longer reads is not trusted; a check of a settled renewal needs no attempt read.
        if (isset($check['attempt_identity'])) {
            try {
                if ($op->action === 'renew') { $renewal ??= RenewalAttempt::of($op); }
                $same = hash_equals(RegistrarAnswers::identity($op, $renewal), (string) $check['attempt_identity']);
            } catch (DecryptException|\DomainException|\JsonException) { return null; }
            if (!$same) { $check = null; }
        }
        if (($check['reason'] ?? null) === self::ADOPTION_REFUSED) { return $unresolved ? $check : null; }
        if ($check !== null && TransferPolling::applies($op)) { $check['next_at'] = self::nextAt($op); }
        // An Enom lost reply is read before staff ask Enom for a case.
        if ($op->action==='register'&&self::readBeforeAnswer($op->registrar_key)&&in_array($op->state,OperationEvent::UNCONFIRMED,true)
            &&RegistrarAnswers::eligible($op,app(Clock::class)->now())&&!self::attempted($op)) { return ['outcome'=>'not_checked']; }
        if ($op->action !== 'renew' || !in_array($op->state, OperationEvent::UNCONFIRMED, true)
            || isset($op->policy['enom_answer'])) { return $check; }
        try { $renewal ??= RenewalAttempt::of($op); }
        catch (DecryptException) { return null; }
        if ($renewal->readProof() !== null) { return $check; }
        try {
            $now = app(Clock::class)->now();
            if (Operations::claimLive($op, $now, $renewal->attempt())) { return $check; }
            $account = $known === null ? Account::pageOrFail((int) $op->server_id) : $known['accounts']->sole();
            $domain = $op->domain;
            if ($op->account_fingerprint !== $account->account_fingerprint || $op->account_fingerprint !== $domain->account_fingerprint
                || $op->authority_generation !== $domain->authority_generation) { return $check; }
            $attempt = ReconciliationEvidence::attempt($op, $domain, AccountBindings::binding($account), $known['server'] ?? null, $renewal);
            if (self::historyPendingUntil($op,$attempt,$now)!==null) {
                return ($check['outcome'] ?? null)==='awaiting_answer' ? ['outcome'=>'not_checked'] : ($check ?? ['outcome'=>'not_checked']);
            }
            if (self::lostReply($op, $attempt, $now)) {
                if (self::readBeforeAnswer($op->registrar_key) && !self::attempted($op)) { return ['outcome' => 'not_checked']; }
                return [...($check ?? []), ...self::answerFacts($attempt, $renewal->sentAt())];
            }
        } catch (\Throwable) {}
        return $check;
    }
    /** An automatic check of this attempt is still to come, so asking the registrar's support is not needed yet. Read only. */
    public static function scheduled(Operation $op, ?array $known = null, ?RenewalAttempt $renewal = null): bool
    {
        // Most requests have no saved next check; only those pay for the full status read.
        if (!in_array($op->action,['register','renew'],true) || !in_array($op->state,OperationEvent::UNCONFIRMED,true) || SavedCheck::nextAt($op) === null) { return false; }
        $check=self::status($op,$known,$renewal);
        // A deferral by our own limit or sending settings keeps its own cause on the page.
        $outcome=$check['outcome']??null;
        return (in_array($outcome,['checked','scheduled','unavailable'],true)||$outcome==='deferred'&&($check['reason']??null)==='scheduled') && isset($check['next_at']);
    }
    /** The registrar's answer is still due from a planned check inside its normal time, so nobody has a step yet. Staff alerts and both
     * Histories read this one rule. A planned order check proves neither acceptance nor a matching charge. */
    public static function ahead(Operation $op, int $now): bool
    {
        if (!in_array($op->state, OperationEvent::UNCONFIRMED, true)) { return false; }
        try {
            if (ChangeRequest::is($op)) {
                $attempt = $op->managementAttempt();
                $next = $op->funding_basis === 'non_billable_management' && ($attempt?->observations ?? 0) < OperationReconciliation::POLL_LIMIT ? $attempt?->nextRead() : null;
            } elseif ($op->state === 'pending' && match ($op->action) {
                'renew' => in_array($op->safe_code, [null, 'renewal_confirmation_required'], true),
                'register' => in_array($op->safe_code, ['registration_evidence_required', 'reconciliation_required'], true),
                default => false,
            }) {
                $sent = self::acceptedAt($op);
                if ($sent === null) { return false; }
                $next = SavedCheck::exists($op) ? SavedCheck::plannedAt($op) : $sent->getTimestamp();
            } else { return false; }
        } catch (DecryptException) { return false; }
        return $next !== null && $next > $now - RunOperation::LEASE_SECONDS;
    }
    /** The send time of an accepted order with no known charge difference. */
    private static function acceptedAt(Operation $op): ?\DateTimeImmutable
    {
        $renewal = $op->action === 'renew' ? RenewalAttempt::of($op) : null;
        $registration = $renewal ? null : $op->acquisitionAttempt();
        $reply = $registration?->reply();
        $outcome = $renewal ? $renewal->replyOutcome() : $reply['outcome'] ?? null;
        if (!in_array($outcome, [Disposition::Accepted->value, Disposition::Pending->value], true)) { return null; }
        if ($renewal) { return $renewal->sentAt(); }
        $facts = $op->acquisitionAttemptFacts();
        $read = $facts?->purchaseEvidence;
        $charge = $reply['evidence']['charge'] ?? null;
        $cost = $registration->authorizedCost();
        if (!$read || $read->conflict || !$cost || $cost['currency'] !== 'USD' || ($charge && $charge['currency'] !== 'USD')) { return null; }
        foreach ([$charge['amount'] ?? null, $read->order['charged_usd'] ?? null] as $amount) {
            if ($amount !== null && WriteMoney::compare($amount, $cost['amount']) !== 0) { return null; }
        }
        return $facts->sealedAt;
    }
    /** Checks of this attempt have stopped: a read happened and none is scheduled. Staff now record the registrar's answer. */
    public static function stopped(Operation $op): bool
    {
        if (!in_array($op->action,['register','renew'],true) || !in_array($op->state,OperationEvent::UNCONFIRMED,true)) { return false; }
        $check=self::status($op);
        return in_array($check['outcome']??null,['checked','deferred'],true) && !isset($check['next_at']);
    }
    /** Customers wait for our registrar check; recording the answer is a staff task. A page that lists several requests
     * passes each renewal's facts from one RenewalAttempt::loaded() read. */
    public static function forCustomer(Operation $op, ?array $known = null, ?RenewalAttempt $renewal = null): array
    {
        $check = self::status($op, $known, $renewal);
        // Before the first read the customer sees the same pending line; Check status is a staff button.
        if (($check['outcome'] ?? null) === 'not_checked') {
            $sent = $op->action === 'renew' ? ($renewal ?? RenewalAttempt::of($op))->windowStart()
                : ($op->acquisitionAttempt()?->sealed() ? $op->acquisitionAttemptFacts()->sealedAt : null);
            if ($sent !== null) { $check = ['outcome'=>'awaiting_answer','answer_after'=>$sent->modify('+24 hours')->getTimestamp()]; }
        }
        // Once the usual wait is over, the line never names that past day as a deadline still to come.
        if (($check['outcome'] ?? null) === 'awaiting_answer' && self::answerReady($check)) { return self::lateForCustomer($op); }
        if (($check['outcome'] ?? null) !== 'awaiting_answer') { return self::words($check, $op->state === 'succeeded', Reader::Customer); }
        $kind = match ($op->action) { 'transfer' => 'transfer', 'renew' => 'renewal', default => 'registration' };
        $confirming = 'We’re confirming this '.$kind.' with the registrar.';
        // Customers read dates only: the day the wait ends, in Pacific time like the rest of the site.
        $after = 'Contact support if it’s still pending after '.StaffTime::day(StaffTime::local((int)($check['answer_after']??0))).'.';
        // brief: the same facts beside a step the customer still has, without saying there is nothing to do.
        return ['title'=>ucfirst($kind).' pending','body'=>$confirming.' You don’t need to do anything. '.$after,'brief'=>$confirming.' '.$after,'tone'=>'prog'];
    }
    public static function for(Operation $op): array { return self::words(self::status($op), $op->state === 'succeeded'); }
    private static function lateForCustomer(Operation $op): array
    {
        $kind = match ($op->action) { 'transfer' => 'transfer', 'renew' => 'renewal', default => 'registration' };
        $said = 'We’re confirming this '.$kind.' with the registrar. It’s taking longer than usual. Contact support and we’ll check it.';
        return ['title'=>ucfirst($kind).' pending','body'=>$said,'brief'=>$said,'tone'=>'prog','asks'=>true];
    }
}
