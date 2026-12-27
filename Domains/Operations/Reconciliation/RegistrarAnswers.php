<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Reconciliation;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementPayload;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryInvoices;
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Contract\ReadRefusal, Dispatch\Accounts, Dispatch\CallConsumer, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AttemptEvidence,DateEvidence,ExpiryPrecision,RequestBudget,RequestContext,RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AcquisitionAttempt, AttemptFacts, OperationAttempts, OperationClaims, OperationEvent, Operations,
    OperationWriter, PurchaseFinalAnswer, Transition,
};
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt, RenewalCompletion, RenewalDecision, RenewalProof};
use Paymenter\Extensions\Servers\Domains\Money\Returns\{ReceiptReturns, RefundPayment, Refunds, ReturnOutcome};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferRejections;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
/** An account-specific support answer is evidence, never permission to resend a purchase. */
final class RegistrarAnswers
{
    /** Why a sent purchase may be returned: the registrar says it never processed it. */
    public const NOT_PROCESSED='registrar_not_processed';
    private static ?array $writing=null;
    private const LATER_EXPIRY = 'The registrar now shows a later expiry for this domain, so this renewal can’t be recorded as not processed.';
    private const POSITIVE_PROOF = 'A check saw a charge or a new expiry for this renewal, so it can’t be recorded as not processed.';
    private const READ_UNRESOLVED = 'A status check for this renewal is running or did not finish, so it can’t be recorded as not processed. Record Processed if the registrar confirms it, or ask the registrar to check it.';
    public static function guard(Operation $op): void
    {
        $old=$op->getOriginal('policy')['enom_answer']??null;$new=$op->policy['enom_answer']??null;
        if($old!==$new&&($op->action!=='renew'||$old!==null||self::$writing!==[$op->id,$new])){throw new \DomainException('Registrar answer requires a current audited review.');}
    }
    public static function readable(Operation $op): bool
    {
        try {
            if (AcquisitionAttempt::key($op->action)) {
                $attempt = $op->acquisitionAttempt();
                if ($attempt?->sealed() && $attempt->sealFunding() === null) { return false; }
                return $op->state !== 'rejected' || $op->acquisitionTerminalProof() !== OperationAttempts::UNREADABLE;
            }
            $op->action === 'renew' ? RenewalAttempt::of($op) : $op->managementAttempt();
            return true;
        } catch (DecryptException|\DomainException|\JsonException) { return false; }
    }
    /** Both refund permissions are required for a negative answer, even before returning payment. */
    public static function canRecordNegativeAnswer(?\App\Models\User $staff): bool
    { return $staff !== null && $staff->hasPermission('admin.domains.manage') && $staff->hasPermission('admin.invoices.update'); }
    /** Saved answers, status checks and transfer follow-ups depend on these exact serialized inputs.
     * Purchase reconciliation is excluded from the retained attempt format before hashing.
     * $renewal: the renewal's attempt facts when the caller already read them. */
    public static function identity(Operation $op, ?RenewalAttempt $renewal = null): string
    {
        $purchase = $op->acquisitionAttempt();
        $renewal = $op->action === 'renew' ? ($renewal ?? RenewalAttempt::of($op)) : null;
        $attempt = $renewal?->identity()
            ?? (in_array($op->action, ['register', 'transfer'], true) ? $purchase?->attempt() ?? [] : ['token' => $op->managementAttempt()?->facts?->token]);
        if ($renewal === null) { unset($attempt['reconciliation']); }
        // A retained fingerprint preserves the exact input used for saved answer and read hashes.
        $digest = in_array($op->action, ['register', 'transfer'], true) ? $purchase?->digest()
            : $renewal?->requestDigest();
        return hash('sha256', json_encode([$op->operation_key, $op->account_fingerprint, $op->authority_generation, $attempt, $digest], JSON_THROW_ON_ERROR));
    }
    public static function reviewIdentity(Operation $op): string
    {
        if ($op->action === 'renew') { return self::identity($op); }
        $lock = DB::transactionLevel() > 0;
        try {
            $attempt = PurchaseFinalAnswer::attempt($op, $lock);
            return self::purchaseReviewIdentity($op, $attempt, $attempt ? PurchaseFinalAnswer::latest($attempt, $lock) : null);
        } catch (DecryptException|\JsonException) { return ''; }
    }

    private static function purchaseReviewIdentity(Operation $op, ?AttemptFacts $attempt, ?PurchaseFinalAnswer $prior): string
    {
        return hash('sha256', json_encode([self::identity($op), $attempt?->token, $attempt?->purchaseEvidence->revision,
            $attempt?->readUnresolved, $attempt?->readToken, $attempt?->readUntil?->format(DATE_ATOM), $prior?->id], JSON_THROW_ON_ERROR));
    }

    public static function correction(Operation $op, ?AttemptFacts $attempt = null, ?PurchaseFinalAnswer $prior = null, ?array $money = null): bool
    {
        if ($op->state !== 'rejected' || $op->safe_code !== match ($op->action) {
            'register' => 'refund_approved', 'transfer' => TransferRejections::CODE, default => null,
        }) { return false; }
        $lock = DB::transactionLevel() > 0;
        try {
            if ($op->returnDecided()) {
                if ($op->returnTo() !== 'original_payment') { return false; }
                $first = ReceiptReturns::firstOnly($op, $money ?? InvoiceMoney::project((int) $op->invoice_id));
                if (ReturnOutcome::of($op, $first)->pending() === 0) { return false; }
            }
            $attempt ??= PurchaseFinalAnswer::attempt($op, $lock);
            $prior ??= $attempt ? PurchaseFinalAnswer::latest($attempt, $lock) : null;
        } catch (DecryptException|\JsonException|\DomainException) { return false; }
        return $prior?->belongsTo($op) && $prior->revision !== $attempt->purchaseEvidence->revision
            && !PurchaseFinalAnswer::contradictsFinality($op, $op->domain, $attempt, $lock);
    }

    /** Why a completed Enom transfer takes no rejection, and the next step. Only an open request can still be checked. */
    public static function completedTransfer(Operation $op, ?AttemptFacts $facts): ?string
    {
        if (!$facts || !PurchaseFinalAnswer::transferCompleted($op, $facts)) { return null; }
        return Accounts::displayName($op->registrar_key).' shows this transfer completed, so '
            .($op->state === 'rejected' ? 'ask your site admin to review this closed request.' : 'check its status instead of recording a rejection.');
    }

    /** A transfer Enom shows completed under its own number, whose order the checks could not prove. Staff can then name the order. */
    public static function unprovedTransfer(Operation $op): bool
    {
        if ($op->action !== 'transfer' || !in_array($op->state, OperationEvent::UNCONFIRMED, true) || $op->provider_order_id !== null
            || Operations::worker($op) !== null) { return false; }
        try {
            $facts = PurchaseFinalAnswer::attempt($op, DB::transactionLevel() > 0); $attempt = $op->acquisitionAttempt();
            return $facts && $attempt?->facts->token == $facts->token && PurchaseFinalAnswer::transferCompleted($op, $facts)
                && $attempt->answer() === null && $attempt->reconciliation() === null;
        } catch (DecryptException|\JsonException|\DomainException) { return false; }
    }

    public static function capturedReference(Operation $op): ?string
    {
        if (!Profiles::of($op->registrar_key)?->replyNamesOrder || $op->action !== 'register' || !self::readable($op)) { return null; }
        $attempt = $op->acquisitionAttempt();
        $reply = $attempt?->reply()['evidence'] ?? [];
        $id = $reply['evidence']['registration']['orderReference'] ?? null;
        return $attempt?->sealed()
            && ($reply['execution']['disposition'] ?? null) === 'unknown' && ($reply['execution']['send_state'] ?? null) === 'sent'
            && is_string($id) && preg_match('/^[1-9][0-9]{0,19}$/D', $id) ? $id : null;
    }
    public static function eligible(Operation $op, \DateTimeImmutable $now, ?array $money = null): bool
    {
        if (!Accounts::known($op->registrar_key)) { return false; }
        try {
            if ($op->action === 'transfer') { return TransferRejections::eligible($op, $money) || self::unprovedTransfer($op); }
            if ($op->action === 'register') {
                if (self::correction($op, money: $money)) { return true; }
                $facts = PurchaseFinalAnswer::attempt($op, DB::transactionLevel() > 0);
                $attempt = $op->acquisitionAttempt();
                if (!$facts || !$attempt || $attempt->facts->token != $facts->token) { return false; }
                $sentAt = $facts->sealedAt;
                $accepted = isset($attempt->decision()['evidence']['registration']);
                $answered = $attempt->answer() !== null;
                $settled = $attempt->reconciliation() !== null;
            } elseif ($op->action === 'renew') {
                $attempt = RenewalAttempt::of($op);
                $sentAt = $attempt->sentAt();
                $accepted = $attempt->acceptance() !== null;
                $answered = isset($op->policy['enom_answer']);
                $settled = $attempt->readProof() !== null;
            } else { return false; }
            return $sentAt !== null && $sentAt <= $now->modify('-24 hours') && !$answered && !$settled
                && in_array($op->state, OperationEvent::UNCONFIRMED, true)
                && !Operations::claimLive($op, $now)
                && ((($op->provider_order_id === null || $op->provider_order_id === self::capturedReference($op))
                    && (Profiles::of($op->registrar_key)?->replyNamesOrder === false || !$accepted)) || self::stoppedOrder($op));
        } catch (DecryptException|\JsonException|\DomainException) { return false; }
    }
    /** Staff ask the registrar only after the system has read this exact attempt, unless there is nothing to read. */
    public static function readFirst(Operation $op,AttemptEvidence $attempt,\DateTimeImmutable $now): bool
    {return $op->action==='transfer'||RegistrarCheck::unreadable($op,$attempt,$now)||RegistrarCheck::attempted($op);}
    /** The staff page offers the answer under the same rule the writer repeats under its locks. */
    public static function ready(Operation $op,\DateTimeImmutable $now): bool
    {
        if(!self::eligible($op,$now)){return false;}
        try{
            $d=$op->domain()->firstOrFail();
            $attempt=ReconciliationEvidence::attempt($op,$d,AccountBindings::binding(Account::where('server_id',$op->server_id)->sole()));
            return $op->state === 'rejected' || self::readFirst($op, $attempt, $now);
        }
        catch(\Exception){return false;}
    }
    /** A sent Enom renewal that kept Enom's order number, with no proof or charge, whose checks stopped at the limit. Staff
     * then record either answer. A staff restart resets the count, so the answer waits for checks to stop again. */
    public static function stoppedOrder(Operation $op): bool
    {
        if(!Profiles::of($op->registrar_key)?->replyNamesOrder||$op->action!=='renew'){return false;}
        // The request's own columns first, so a list of finished renewals reads no attempt facts.
        $id=$op->provider_order_id;
        if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||isset($op->cost['actual'])||$op->confirmed_expires_at!==null
            ||(int)($op->policy['renewal_polls']??0)<OperationReconciliation::POLL_LIMIT){return false;}
        try{$a=RenewalAttempt::of($op);}catch(\Illuminate\Contracts\Encryption\DecryptException){return false;}
        $reply=$a->reply();
        return $a->orderReference()===$id&&($reply['send_state']??null)==='sent'
            &&in_array($reply['disposition']??null,['accepted','accepted_with_discrepancy'],true)
            &&$a->readProof()===null&&!RenewalCompletion::capturedChargeHeld($op);
    }
    /** A check of this renewal attempt saw a matching charge or a later expiry, or the domain already shows one. Not processed is then refused. */
    public static function renewalProof(Operation $op,Domain $d,?RenewalAttempt $attempt=null): bool
    {
        // The attempt's before-expiry for a renewal is its base expiry (ReconciliationEvidence::attempt).
        $before=$op->base_expires_at?->format('Y-m-d');
        $attempt??=RenewalAttempt::of($op);
        return $before===null||isset($op->cost['actual'])||$attempt->readProof()!==null||$op->confirmed_expires_at!==null||RenewalCompletion::capturedChargeHeld($op)
            ||$attempt->observed()
            ||($d->provider_expires_at!==null&&$d->provider_expires_at->format('Y-m-d')>$before);
    }
    /** The fresh domain and expiry replies must agree on the account and complete in time. */
    private static function requireUnrenewed(AttemptEvidence $attempt, Clock $clock, \DateTimeImmutable $deadline, RenewalProof $proof): void
    {
        $name = $attempt->query->name; $binding = $attempt->binding;
        $ctx = null; $info = null; $expiryAnswered = false; $finishedInTime = false;
        try {
            $ctx = new RequestContext($binding, CallConsumer::Staff, RequestOrigin::Interactive, $deadline, new RequestBudget(4), $clock, Runtime::limiter(), true);
            $ctx->observe($proof->saw(...));
            $reader = app(AccountBindings::class)->reader($binding->serverId);
            $reader->readRenewalDomain($name, $ctx);
            $info = $ctx->highestExpiry(); $expiryAnswered = $reader->confirmRenewalExpiry($name, $ctx);
            $finishedInTime = $clock->now() < $deadline;
        } catch (\PDOException $error) { throw $error; }
        catch (\Throwable) { /* An earlier positive reply still rules out a return. */ }
        $refusal = RenewalDecision::negativeRead($binding, $name, $attempt->beforeExpiry?->value,
            $info, $ctx?->highestExpiry(), $expiryAnswered, $finishedInTime);
        if ($refusal === 'advanced') { throw new \DomainException(self::LATER_EXPIRY); }
        if ($refusal !== null) {
            throw new \DomainException('The registrar could not confirm the domain’s expiry just now, so this can’t be recorded as not processed yet. Try again later.');
        }
    }

    /** Possible results and their required evidence, before staff permissions. The writer passes its locked attempt. */
    public static function results(Operation $op, ?AttemptFacts $facts, bool $correction, ?RenewalAttempt $renewal = null): array
    {
        if ((!$facts && $op->action !== 'renew') || !self::readable($op)) { return []; }
        $transfer = $op->action === 'transfer';
        $results = $correction || ($transfer && !self::unprovedTransfer($op)) ? [] : ['accepted'=>['confirmed'=>$transfer ? 'you completed this transfer' : 'you processed this request',
            'order_reference'=>'order number', ...(Profiles::of($op->registrar_key)?->replyNamesOrder === false ? ['processed_at'=>'processing time with its UTC offset'] : []), 'evidence'=>'']];
        if ($results && ($match = $op->provider_order_id ?? self::capturedReference($op)) !== null) { $results['accepted']['match'] = $match; }
        if ($op->action === 'renew') {
            $renewal ??= RenewalAttempt::of($op);
            if ((!self::stoppedOrder($op) && ($op->provider_order_id !== null || $renewal->acceptance() !== null || ($renewal->reply()['send_state'] ?? null) === 'sent'))
                || self::renewalProof($op, $op->domain, $renewal)) { return $results; }
        } elseif (PurchaseFinalAnswer::contradictsFinality($op, $op->domain, $facts, DB::transactionLevel() > 0)
            || (!$transfer && (isset($op->cost['actual']) || ($op->acquisitionAttempt()?->reply()['evidence']['execution']['send_state'] ?? null) === 'sent'))) { return $results; }
        $fields = $transfer ? [...TransferRejections::references($op->registrar_key), ...TransferRejections::AMOUNTS,
            TransferRejections::FINAL=>'the rejection is final and this transfer cannot complete later'] : [];
        if ($transfer && ($match = TransferRejections::reference($op, $facts->purchaseEvidence)) !== null) { $fields['match'] = $match; }
        if ($results) { $results['accepted']['confirmed'] = 'whether '.$results['accepted']['confirmed']; }
        $final = $transfer ? '' : 'this request did not '.($op->action === 'renew' ? 'renew' : 'register').' the domain, incurred no charge and cannot complete later';
        if ($facts?->purchaseEvidence->conflict) { $fields['all_orders_reviewed'] = 'you checked all matching orders'; }
        if (!$transfer || !isset($fields['all_orders_reviewed'])) { $fields['confirmed'] = $final; }
        $fields['evidence'] = '';
        if ($facts && PurchaseFinalAnswer::needsExplanation($op, $facts, $correction)) {
            $cite = PurchaseFinalAnswer::billingReferenceToCite($op, $facts);
            $fields['case_reference'] = 'case number';
            $fields['evidence'] = ($correction ? 'an updated explanation' : 'an explanation').' of the earlier checks'.($cite ? ' citing order '.$cite : '');
        }
        $results[$transfer ? 'transfer_rejected' : 'not_processed'] = $fields;
        return $results;
    }

    public static function record(StaffSettingsReview $review,array $input,\DateTimeImmutable $now): void
    {
        OperationClaims::outside();
        if($review->action!=='enom_answer'||$review->tldId!==null){throw new \DomainException('Registrar answer review required.');}
        $chosen=Operation::findOrFail((int)($input['operation_id']??0));$seed=$chosen->domain()->firstOrFail();
        $id = ($input['outcome'] ?? null) === 'not_processed' && $chosen->action === 'renew'
            ? self::recordRenewalRefund($seed, $review, $input, $now)
            : (($input['outcome'] ?? null) === 'accepted' && $chosen->action === 'transfer'
                ? self::recordTransferOrder($seed, $review, $input, $now)
                : self::saveAnswer($seed, $review, $input, $now));
        if (($chosen->action === 'renew' || $chosen->funding_basis === 'complimentary')
            && in_array($input['outcome'] ?? null, ['not_processed', 'transfer_rejected'], true)) {
            app(Refunds::class)->creditRejected($id);
        }
    }

    private static function recordRenewalRefund(Domain $seed, StaffSettingsReview $review, array $input, \DateTimeImmutable $now): int
    {
        $clock = app(Clock::class);
        $capture = FreshTransaction::run(static function () use ($seed, $review, $input, $now, $clock): ?array {
            [$op, $d, $attempt] = self::reviewedAnswer($seed, $review, $input, $now, admitting: true);
            $instant = $clock->now();
            if (self::renewalProof($op, $d)) { return null; }
            if (RenewalProof::claimed($op)) { throw new \DomainException(self::READ_UNRESOLVED); }
            $deadline = $instant->modify('+30 seconds');
            return [$attempt, $deadline, RenewalProof::open($op, $attempt, $deadline, $clock)];
        });
        if ($capture === null) { throw new \DomainException(self::POSITIVE_PROOF); }
        [$attempt, $deadline, $proof] = $capture;
        try { self::requireUnrenewed($attempt, $clock, $deadline, $proof); }
        catch (\Throwable $error) { $failure = $error; }

        try { $proof->requireSaved(); }
        catch (\RuntimeException) { throw new \DomainException(self::LATER_EXPIRY); }

        try {
            if (isset($failure)) { throw $failure; }
            return $id = self::saveAnswer($seed, $review, $input, $now, $proof);
        } finally {
            if (!isset($id)) { $proof->release(); }
        }
    }

    /** An answer is saved once, so a mistyped number must be refused here: the registrar's own records have to prove it first. */
    private static function recordTransferOrder(Domain $seed, StaffSettingsReview $review, array $input, \DateTimeImmutable $now): int
    {
        $clock = app(Clock::class);
        $attempt = FreshTransaction::run(static fn () => self::reviewedAnswer($seed, $review, $input, $now, admitting: true)[2])
            ->withStaffOrder($reference = trim((string) $input['order_reference']));
        $context = new RequestContext($attempt->binding, CallConsumer::Staff, RequestOrigin::Interactive,
            $clock->now()->modify('+30 seconds'), new RequestBudget(12), $clock, Runtime::limiter());
        try { $facts = app(AccountBindings::class)->reader($attempt->binding->serverId)->reconcile($attempt, $context)->result()->evidence(); }
        catch (ReadRefusal) { throw new \DomainException(Accounts::displayName($attempt->binding->registrarKey).'’s order details are unavailable. Try again in a minute.'); }
        if (ReconciliationEvidence::completion($attempt, $facts, $clock->now()) === null) {
            throw new \DomainException('We couldn’t match '.Accounts::displayName($attempt->binding->registrarKey).' order '.$reference.' to this transfer. Check the number and try again.');
        }
        return self::saveAnswer($seed, $review, $input, $now);
    }

    /** Validate the staff request under the holding locks both before the read and at the final decision. */
    private static function reviewedAnswer(Domain $seed, StaffSettingsReview $review, array $input, \DateTimeImmutable $now, bool $admitting = false): array
    {
        $l=HoldingLocks::take($seed,$review->actorId);$review->lockActor();$review->check(consume: !$admitting);
        $op=$l['operations']->firstWhere('id',(int)($input['operation_id']??0));$d=$l['domain'];
        if(!$op||$op->server_id!==$review->serverId
            ||$op->account_fingerprint!==$l['account']->account_fingerprint||$op->account_fingerprint!==$d->account_fingerprint
            ||$op->authority_generation!==$d->authority_generation){throw new \DomainException(StaffOperationReview::CHANGED);}
        app(AccountBindings::class)->requireReadableLocked($l['server'],$l['account']);
        $op->setRelation('domain', $d);
        // Correction reads the locked ledger; unreadable return evidence refuses the answer.
        $money = $op->returnDecided() ? InvoiceMoney::load($l, (int) $op->invoice_id) : null;
        $outcome = $input['outcome'] ?? null;
        $purchase = $op->action !== 'renew';
        $facts = $purchase ? PurchaseFinalAnswer::attempt($op, true) : null;
        try { $prior = $facts ? PurchaseFinalAnswer::latest($facts, true) : null; }
        catch (DecryptException|\JsonException) { throw new \DomainException(StaffOperationReview::CHANGED); }
        if ($outcome === 'transfer_rejected' && ($completed = self::completedTransfer($op, $facts)) !== null) { throw new \DomainException($completed); }
        $now = $purchase ? app(Clock::class)->now() : $now;
        $identity = $purchase ? self::purchaseReviewIdentity($op, $facts, $prior) : self::identity($op);
        if (($purchase && !$facts) || !self::eligible($op, $now, $money) || ($input['attempt_hash'] ?? null) !== $identity
            || ($purchase && $op->state === 'rejected' && $prior && ($prior->answer['outcome'] ?? null) !== $outcome)) {
            throw new \DomainException(StaffOperationReview::CHANGED);
        }
        $attempt=ReconciliationEvidence::attempt($op,$d,AccountBindings::binding($l['account']));
        // A renewal with Enom's order number, once its checks stopped: staff record whether Enom processed it.
        $unproven=self::stoppedOrder($op);
        if(!$unproven&&$op->action!=='transfer'&&($attempt->providerReference!==null||$attempt->executionFacts!==null)&&!$attempt->executionFacts?->capturedUnknown()
            &&!(Profiles::of($op->registrar_key)?->replyNamesOrder===false&&$attempt->providerReference===null)){throw new \DomainException('This request already has a registrar order. Check that order instead.');}
        if(!$prior&&!self::readFirst($op,$attempt,$now)){throw new \DomainException('Use Check status to read this attempt first, then record the registrar’s answer.');}
        $reference=trim((string)($input['order_reference']??''));
        if ($attempt->executionFacts?->capturedUnknown() && ($outcome !== 'accepted' || $reference !== $attempt->providerReference)) { throw new \DomainException('Use the exact saved registrar order number and its accepted outcome.'); }
        $credit=$unproven&&$outcome==='not_processed';
        $required = is_string($outcome) ? self::results($op, $facts, $prior !== null)[$outcome] ?? [] : [];
        if (!$required && $outcome === 'not_processed' && $op->action !== 'transfer') {
            throw new \DomainException($op->action === 'renew' && self::renewalProof($op, $d) ? self::POSITIVE_PROOF
                : 'This answer conflicts with the saved registrar result. Ask the registrar to check it.');
        }
        $case=trim((string)($input['case_reference']??''))===''?null:ManagementPayload::text($input['case_reference'],128);
        $evidence=ManagementPayload::text($input['evidence']??null,2000);
        if (($input['confirmed']??false)!==true || ($op->action==='transfer' && $outcome!=='accepted' ? !isset($required[TransferRejections::FINAL]) : !$required)
            ||(isset($required['order_reference'])?!preg_match('/^[1-9][0-9]{0,19}$/D',$reference):$reference!=='')){
            throw new \DomainException('Record the registrar’s final answer for this account and attempt.');}
        if($op->provider_order_id!==null&&!$credit&&$reference!==$op->provider_order_id){throw new \DomainException('Registrar order number differs from the saved result.');}
        $answer=['identity'=>self::identity($op),'operation_key'=>$op->operation_key,'fingerprint'=>$op->account_fingerprint,
            'generation'=>$op->authority_generation,'actor_id'=>$review->actorId,'at'=>$now->format(DATE_ATOM),
            'outcome'=>$outcome,'order_reference'=>$reference?:null,'case_reference'=>$case,'evidence'=>$evidence,...($credit?['unproven_order'=>$op->provider_order_id]:[]),'account'=>self::account($op)];
        if(isset($required['processed_at'])){
            try{$date=self::processedAt((string) ($input['processed_at'] ?? ''));}
            catch(\Exception){throw new \DomainException('Record the exact order processing time with its UTC offset, confirmed by the registrar.');}
            if(new \DateTimeImmutable($date->value)<$attempt->windowStart||new \DateTimeImmutable($date->value)>$attempt->windowEnd){throw new \DomainException('The order processing time differs from this attempt.');}
            $answer['processed_at']=$date->value;
        }
        if($outcome==='transfer_rejected'){$answer=[...$answer,...TransferRejections::evidence($op,$l,$input,$required,$money)];}
        if($outcome==='not_processed'){
            if(!self::canRecordNegativeAnswer($l['staff'])){throw new \DomainException('Refund permission required.');}
            if($op->funding_basis==='complimentary'){ComplimentaryInvoices::require($op,$l);}else{RefundPayment::requireSent($op,$l);}
        }
        return [$op, $d, $attempt, $answer, $facts, $prior, $now];
    }

    private static function saveAnswer(Domain $seed, StaffSettingsReview $review, array $input, \DateTimeImmutable $now,
        ?RenewalProof $read = null): int
    {
        return FreshTransaction::run(function () use ($seed, $review, $input, $now, $read): int {
            [$op, $d, $attempt, $answer, $facts, $prior, $now] = self::reviewedAnswer($seed, $review, $input, $now);
            $outcome = $answer['outcome']; $case = $answer['case_reference'];
            $transfer = $outcome === 'transfer_rejected'; $credit = isset($answer['unproven_order']);
            if ($outcome === 'not_processed' && $op->action === 'renew') {
                if (self::renewalProof($op, $d)) { throw new \DomainException(self::POSITIVE_PROOF); }
                if (!$read?->allowsAnswer($op, $attempt->binding)) { throw new \DomainException(self::READ_UNRESOLVED); }
                // The audited negative proof is appended on the exact sealed attempt, in the transaction that authorizes the return.
                if (!$read->answerLocked($op, $answer)) { throw new \DomainException(self::POSITIVE_PROOF); }
                $read->releaseLocked($op);
            }
            $finalId = null;
            if ($facts) {
                $writer = new OperationWriter(app(Clock::class));
                if ($outcome === 'accepted') {
                    if ($writer->recordAcquisitionAnswer($facts->token, $answer) !== Transition::Applied) {
                        throw new \DomainException(StaffOperationReview::CHANGED);
                    }
                    $op->reloadAcquisitionAttempt();
                } else {
                    $reviewed = $facts->purchaseEvidence->revision;
                    $facts = $writer->fencePurchaseReader($facts) ?? throw new \DomainException(StaffOperationReview::CHANGED);
                    self::requirePurchaseFinality($op, $d, $facts, $answer, $prior, ($input['all_orders_reviewed'] ?? null) === true);
                    $finalId = $writer->recordPurchaseFinalAnswer($facts, $reviewed, $prior, $answer)
                        ?? throw new \DomainException(StaffOperationReview::CHANGED);
                }
            }
            $policy = $op->action === 'renew' ? [...$op->policy, 'enom_answer' => $answer] : ($op->policy ?? []);
            if($transfer){$policy['reconciliation']['staff_alert']=false;$policy['reconciliation']['reason']=TransferRejections::CODE;}
            if($outcome==='accepted'){$policy['renewal_polls']=0;$policy['reconciliation']['polls']=0;}
            // The next worker round settles the transfer on the order staff named.
            if($outcome==='accepted'&&$op->action==='transfer'){$policy['reconciliation']['manual_check']=true;$policy['reconciliation']['next_at']=0;}
            if (($op->action === 'renew' || $op->funding_basis === 'complimentary') && ($transfer || $outcome === 'not_processed')
                && ($prior === null || $op->closeAuthority(true) === null)) {
                $reason = $transfer ? TransferRejections::CODE : self::NOT_PROCESSED;
                if (OperationWriter::at($now)->recordCloseAuthority((int) $op->id, ['actor_id' => $review->actorId, 'reason' => $reason,
                    'operation_key' => $op->operation_key, 'generation' => $op->authority_generation]) !== Transition::Applied) {
                    throw new \DomainException(StaffOperationReview::CHANGED);
                }
            }
            self::$writing=[$op->id,$answer];
            try{
                $changes = ['policy'=>$policy,
                ...($transfer?['safe_code'=>TransferRejections::CODE,'completed_at'=>$op->completed_at ?? $now]:[]),
                // The order number stays in the attempt and the answer; the request no longer claims an order, so the existing refund path applies.
                ...($credit?['provider_order_id'=>null]:[]),
                ...($outcome==='not_processed'?['safe_code'=>'refund_approved']:[])];
                if ($transfer) { TransferRejections::saveFee($op, $changes, $answer, $prior); }
                else { Operations::apply($op, $outcome==='not_processed' ? OperationEvent::Close : OperationEvent::Note, $changes); }
            }finally{self::$writing=null;}
            if ($transfer) {
                $d->update(['status'=>'transfer_rejected']);
                TransferInputs::clearTerminalCode($op);
            }
            if ($outcome === 'accepted') { RegistrarCheck::resumed($op, $now->getTimestamp()); }
            $review->input(['operation_id'=>$op->id,'attempt_hash'=>$answer['identity'],'outcome'=>$outcome,'case_reference'=>$case]);
            $review->record(outcome: $finalId === null ? null : ['purchase_answer_id' => $finalId]);return (int)$op->id;
        });
    }
    private static function requirePurchaseFinality(Operation $op, Domain $d, AttemptFacts $facts, array &$answer,
        ?PurchaseFinalAnswer $prior, bool $allOrdersReviewed): void
    {
        $evidence = $facts->purchaseEvidence;
        if ($evidence->conflict && $allOrdersReviewed) { $answer['all_orders_reviewed'] = true; }
        if (!PurchaseFinalAnswer::reviewCovers($op, $facts, $answer, $prior !== null)) {
            throw new \DomainException('Record the case number and explain how the registrar resolved the earlier checks.');
        }
        $answer['billing_reference'] = $evidence->order['reference'] ?? null;
        $cite = PurchaseFinalAnswer::billingReferenceToCite($op, $facts);
        if (PurchaseFinalAnswer::contradictsFinality($op, $d, $facts, true)
            || ($cite !== null && !preg_match('/(?<![A-Za-z0-9_.:-])'.preg_quote($cite, '/').'(?![A-Za-z0-9_.:-])/', $answer['evidence']))
            || ($prior !== null && $answer['evidence'] === ($prior->answer['evidence'] ?? null))
            || ($op->action === 'transfer' && !TransferRejections::matchesAccounting($op, $evidence, $answer))) {
            throw new \DomainException('This answer conflicts with the saved registrar result. Ask the registrar to check it.');
        }
    }

    /** Recorded on every answer. An answer saved before both registrars recorded it reads without it. */
    private static function account(Operation $op): array
    { return ['registrar' => $op->registrar_key, 'server_id' => $op->server_id, 'domain_id' => $op->domain_id, 'service_id' => $op->service_id]; }

    public static function processedAt(string $value): DateEvidence
    {
        return new DateEvidence($value, ExpiryPrecision::Instant, 'namesilo_support_order',
            (new \DateTimeImmutable($value))->getTimezone()->getName());
    }

    /** The answer for the current holding: the request's own answer, still on the same holding and generation. */
    public static function answer(Operation $op,Domain $d): ?array
    {
        $a=self::retained($op);
        return $a!==null&&$op->domain_id===$d->id&&$op->service_id===$d->service_id&&$op->server_id===$d->server_id&&$op->registrar_key===$d->registrar_key
            &&($a['fingerprint']??null)===$d->account_fingerprint&&($a['generation']??null)===$d->authority_generation?$a:null;
    }
    /** The answer saved on the request, checked against the request alone; history reads it after the holding changes. */
    public static function retained(Operation $op): ?array
    {
        $a = $op->action === 'renew' ? ($op->policy['enom_answer'] ?? null) : $op->acquisitionAttempt()?->answer();
        if ($op->action !== 'renew' && ($a['outcome'] ?? null) !== 'accepted') { return null; }
        return is_array($a)&&self::readable($op)&&Accounts::known($op->registrar_key)&&in_array($op->action,['register','renew','transfer'],true)
            &&($a['identity']??null)===self::identity($op)&&($a['operation_key']??null)===$op->operation_key
            &&in_array($a['account']??null,[null,self::account($op)],true)&&is_int($a['actor_id']??null)&&$a['actor_id']>0?$a:null;
    }
    /** Not processed for a renewal with Enom's order number: its payment returns as account credit, never to the card.
     * Without a holding, the request's retained answer says whether that was chosen. */
    public static function creditOnly(Operation $op,?Domain $d=null): bool
    {$a=$d?self::answer($op,$d):self::retained($op);return ($a['outcome']??null)==='not_processed'&&is_string($a['unproven_order']??null);}
    public static function unprocessed(Operation $op,Domain $d): bool
    {return (self::answer($op,$d)['outcome']??null)==='not_processed'&&$op->provider_order_id===null&&$op->confirmed_expires_at===null;}
}
