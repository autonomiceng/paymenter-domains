<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Alerts;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\AcquisitionPaymentReviews;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{OperationTerminalProof, RegistrarCheck, SavedReconciliation};
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\WriteMoney;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Renewal\RenewalCode;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt, RenewalRetries};
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility;
use Paymenter\Extensions\Servers\Domains\Management\Changes\{CorrectionProgress, ManagementCorrections, ManagementEvidence};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalOwnership;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{HoldingReadRetry,ReadStates};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffActions;
/** Safe durable staff inbox; expiry/account/generation/obligation distinguish once-only alerts. */
final class ObligationAlerts
{
    public const LABELS=[
        'acquisition_retirement_review'=>'Unpaid order needs review. The name stays reserved.',
        'acquisition_late_money'=>'Payment activity after the order closed. Check the invoice.',
        'native_identity_missing'=>"Customer, order or service missing. The name stays reserved. Don't restore records by hand.",
        'unknown_expiry'=>'Expiry missing. Check it before you contact the customer.',
        'unknown_price'=>'Renewal price missing. Check pricing before you contact the customer.',
        'unknown_cost'=>"Cost missing. Check the registrar account's price.",
        'dispute_recovery'=>'Bank dispute credit could not be applied. Check the dispute invoice and credit history.',
        'refund_repair'=>'Money return needs a check. Review the request, invoice and gateway outcome. Do not return it again. Automatic checks continue.',
        'funds_wait_review'=>'Registrar funds wait ended. Check the request outcome before returning money.',
        'renewal_funds'=>'Renewal needs registrar funds now. Fund the account before the safe expiry deadline; the system retries.',
        'credit_notice_overdue'=>'Account credit notice overdue. Check the credit before you contact the customer.',
        'renewal_unpaid'=>'Unpaid renewal invoice cancelled. Talk to the customer about renewal.',
        'missing_execution'=>'Free renewal request missing. Check before expiry.',
        'missing_obligation'=>'Renewal invoice missing. Check billing before expiry.',
        'imported_renewal_unproven'=>AdoptionRenewalEligibility::STAFF,
        'held_obligation'=>'Renewal on hold. Check the request before expiry.',
        'invalid_invoice'=>'Renewal invoice needs a check: owner, line and due date.',
        'below_cost'=>'Below cost. Billing continues. Check the margin.',
        'observation_review'=>'Sync stopped. Use Resume sync.',
        'departure_review'=>'Not in our registrar account. Renewal billing paused. Check the registrar.',
        'operation_review'=>'Registrar request needs a check. Check the request.',
        'unknown_payment_time'=>'Transfer payment time missing. Check the payment before you send a deadline.',
        'delivery_uncertain'=>'Reminder not confirmed. Check its delivery before you resend.',
        'template_failed'=>'Reminder failed. Check its template and channels.',
        'reminder_failed'=>'Renewal reminder check failed. Check the registrar account.',
    ];
    public const ACTIVE='active';
    public const CLEAR='clear';
    /** The evidence can't be read, so an open alert stays as it is. */
    public const UNKNOWN='unknown';
    private const REVIEW=['operation_review','held_obligation'];
    /** Request price alerts. RenewalReminders also raises unknown_cost for the current cost, without a request. */
    private const PRICE=['below_cost','unknown_cost'];
    private const IN_FLIGHT=['queued','pending'];
    /** Transfers finish within 7 days, and a paid renewal this close to expiry can't wait. */
    private const WAIT_DAYS=7;
    /** Transfer polling backs off to twelve hours, so a full day with no read means reads have stopped. */
    private const READ_STALE_SECONDS=86400;
    /** Shared read scope for the menu, filter and detail list. Only in-flight reviews need encrypted release data.
     * One candidate query, then one caller query; no domain projection or per-request database reads. */
    public static function open(?array $domains=null): \Illuminate\Database\Query\Builder
    {
        $open=DB::table('domains_obligation_alerts')->whereNull('domains_obligation_alerts.resolved_at');
        if ($domains!==null) { $open->whereIn('domains_obligation_alerts.domain_id',$domains); }
        $candidates=(clone $open)->join('domains_operations as review_operation','review_operation.id','=','domains_obligation_alerts.operation_id')
            ->whereColumn('review_operation.domain_id','domains_obligation_alerts.domain_id')
            ->whereIn('domains_obligation_alerts.code',self::REVIEW)->whereIn('review_operation.state',self::IN_FLIGHT)
            ->get(['domains_obligation_alerts.id','domains_obligation_alerts.last_seen','review_operation.state','review_operation.policy']);
        $released=[];
        foreach ($candidates as $row) {
            // Use the model's encrypted-array cast on these two columns only; no model query or relations.
            $op=(new Operation)->setRawAttributes(['state'=>$row->state,'policy'=>$row->policy],true);
            try { if (self::released($op,(int)$row->last_seen)) { $released[]=(int)$row->id; } }
            catch (\Throwable) { /* Unreadable history cannot prove the alert cleared. */ }
        }
        return $open->whereIntegerNotInRaw('domains_obligation_alerts.id',$released);
    }
    public static function key(Domain $d,string $code,?int $operationId=null,?string $identity=null):string
    {
        return hash('sha256',implode(':',[$d->id,$d->account_fingerprint,$d->authority_generation,$d->provider_expires_at?->format('Y-m-d')??'unknown',$operationId??0,$code,$identity??'']));
    }
    public static function record(Domain $d,string $code,int $now,?int $operationId=null,?string $identity=null):string
    {
        if(!isset(self::LABELS[$code])){throw new \InvalidArgumentException('Unknown obligation alert.');}
        $key=self::key($d,$code,$operationId,$identity);
        $q=DB::table('domains_obligation_alerts')->where('alert_key',$key);$old=(clone $q)->first();
        if($old){
            $ack=$code==='acquisition_late_money'&&\Paymenter\Extensions\Servers\Domains\Audit\Audit::used(AcquisitionPaymentReviews::key($old->alert_key));
            $q->update(['last_seen'=>$now,...($ack?[]:['resolved_at'=>null])]);
        }
        else{DB::table('domains_obligation_alerts')->insert(['alert_key'=>$key,'domain_id'=>$d->id,'generation'=>$d->authority_generation,'code'=>$code,
            'operation_id'=>$operationId,'first_seen'=>$now,'last_seen'=>$now]);}
        return $key;
    }
    /** record() for an alert that starts over each time it opens. @return array{string,int} its key and when it opened */
    public static function recordOpening(Domain $d,string $code,int $now):array
    {
        $open=DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code',$code)->whereNull('resolved_at');$since=$open->min('first_seen');
        $key=self::record($d,$code,$now);
        if($since===null){$since=$now;$open->update(['first_seen'=>$now]);}
        return [$key,(int)$since];
    }
    /** A dispute has one stable anchor. Only a retry reopens it or refreshes last_seen. */
    public static function recordDispute(Operation $op, string $key, int $now, bool $retry): void
    {
        DB::table('domains_obligation_alerts')->insertOrIgnore(['alert_key'=>$key,'domain_id'=>$op->domain_id,'generation'=>$op->authority_generation,
            'operation_id'=>$op->id,'code'=>'dispute_recovery','first_seen'=>$now,'last_seen'=>$now]);
        if ($retry) { DB::table('domains_obligation_alerts')->where('alert_key',$key)->update(['resolved_at'=>null,'last_seen'=>$now]); }
    }
    public static function resolveKey(string $key, int $now): void
    { DB::table('domains_obligation_alerts')->where('alert_key',$key)->whereNull('resolved_at')->update(['resolved_at'=>$now]); }

    public static function resolveDomain(int $domain, array $codes, int $now): void
    { DB::table('domains_obligation_alerts')->where('domain_id',$domain)->whereIn('code',$codes)->whereNull('resolved_at')->update(['resolved_at'=>$now]); }

    private static function forOperation(int $operation, array $codes): \Illuminate\Database\Query\Builder
    { return DB::table('domains_obligation_alerts')->where('operation_id',$operation)->whereIn('code',$codes)->whereNull('resolved_at'); }

    public static function hasOpen(int $operation, array $codes): bool
    { return self::forOperation($operation,$codes)->exists(); }

    public static function resolveOperation(int $operation, array $codes, int $now): void
    { self::forOperation($operation,$codes)->update(['resolved_at'=>$now]); }

    public static function resolveRenewalFunds(int $server, int $now): void
    {
        DB::table('domains_obligation_alerts')->where('code','renewal_funds')->whereNull('resolved_at')
            ->whereIn('operation_id',Operation::select('id')->where('server_id',$server)->where('action','renew')->whereIn('state',['pending','uncertain','succeeded','rejected']))
            ->update(['resolved_at'=>$now]);
    }
    public static function resolveOpenIds(array $ids, int $now): int
    { return DB::table('domains_obligation_alerts')->whereIn('id',$ids)->whereNull('resolved_at')->update(['resolved_at'=>$now]); }

    /** NoticeReviews has already locked the specific open row and checked its review ticket. */
    public static function resolveReviewed(int $id, int $now): void
    { DB::table('domains_obligation_alerts')->where('id',$id)->update(['resolved_at'=>$now]); }

    public static function retained(array $l,int $now):array
    {
        $d=$l['domain'];$keys=[];
        if (($key=RenewalOwnership::review($d,$now))!==null) { $keys[]=$key; }
        // Active records the alert; unknown keeps its open rows as they are, including rows keyed at an earlier expiry; clear lets finish() resolve them.
        $keep=static function(string $state,string $code,?int $operationId=null)use($d,$now,&$keys):void {
            if($state===self::ACTIVE){$keys[]=self::record($d,$code,$now,$operationId);}
            elseif($state===self::UNKNOWN){
                $open=DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->where('code',$code)->whereNull('resolved_at');
                array_push($keys,...($operationId===null?$open->whereNull('operation_id'):$open->where('operation_id',$operationId))->pluck('alert_key')->all());
            }
        };
        foreach($l['operations'] as $op){
            if($op->account_fingerprint!==$d->account_fingerprint||$op->authority_generation!==$d->authority_generation){continue;}
            foreach(self::PRICE as $code){$keep(self::price($op,$d,$code),$code,(int)$op->id);}
            $keep(self::review($op,$l['operations'],$d,$now),$op->action==='renew'&&$op->state==='held'?'held_obligation':'operation_review',(int)$op->id);
        }
        if($d->status!=='departed'&&!RenewalOwnership::blocked($d)){$keep(self::observation($d),'observation_review');}
        return $keys;
    }
    /** The request's saved price evaluation, for one price alert code. The sweep, the domain page and the request Cost row read this one check. */
    public static function price(Operation $op,Domain $d,string $code):string
    {
        try{
            $p=$op->policy??[];
            if($op->action!=='renew'||!isset($p['price'])||$op->account_fingerprint!==$d->account_fingerprint||$op->authority_generation!==$d->authority_generation){return self::CLEAR;}
            // Retained retail is informational; RenewalReminders checks current cost independently.
            $saved=$p['price']['staff_alert']??null;
            // Completed losses still matter; other finished requests incurred no renewal margin.
            $closed=$op->state!=='succeeded'&&in_array($op->state,RequestStatus::FINISHED,true);
            $raised=$saved==='below_cost'?$code==='below_cost'&&!$closed
                :$code==='unknown_cost'&&$saved!=='retained_renewal'&&($saved!==null||($p['price']['retained']??false));
            return $raised?self::ACTIVE:self::CLEAR;
        }catch(\Throwable){return self::UNKNOWN;}
    }
    /** A transfer the registrar took as pending, on its read schedule with no worker left. */
    public static function sentTransfer(Operation $op): bool
    { return $op->action==='transfer'&&$op->state==='pending'&&\Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations::worker($op)===null; }
    /** A sent transfer staff must check: its reads failed, went stale or stopped, or its wait ran out. review(), outdated() and the staff step (StaffDomainStatus) read this one rule. */
    public static function sentTransferReview(Operation $op,Domain $d,int $now):bool
    { return self::sentTransfer($op)&&!self::waiting($op,$d,$now); }
    /** Whether a request needs a staff check: held or unconfirmed, a sent transfer whose reads ended, or a saved result that still needs a person, unless it is a wait the system clears by itself. */
    public static function review(Operation $op,Collection $operations,Domain $d,int $now,?RenewalAttempt $renewal=null):string
    {
        try{
            // Read before flagged()'s conservative fallback so unknown evidence retains the original alert keys.
            $op->getAttribute('policy');
            return self::sentTransferReview($op,$d,$now)||!self::waiting($op,$d,$now,$renewal)&&(RequestStatus::needsStaff($op->state,$op->safe_code)||self::flagged($op,$operations,$d))?self::ACTIVE:self::CLEAR;
        }
        catch(\Throwable){return self::UNKNOWN;}
    }
    /** Sync stopped for this holding's current identity and needs staff (ReadState::needsStaff). A stop that reads again daily by itself raises
     * nothing and closes an open alert. $reads: the page's read states (StaffDomainInputs), else the domain reads its own. */
    public static function observation(Domain $d, ?ReadStates $reads=null):string
    {
        $read=$reads?$reads->of($d):ReadStates::read($d);return !$read->readable?self::UNKNOWN:($read->needsStaff()?self::ACTIVE:self::CLEAR);
    }
    /** Waits the system clears by itself, so no one has a step to take yet. The request keeps every fact, and when the wait
     * runs out the next inspection raises the same alert. Anything unproven alerts: an uncertain transfer may not have been accepted.
     * A transfer wait is quiet only while its reads work and will continue: a failed read, a stale one or stopped checks alert.
     * An unsent change the runtime tries again is quiet until its tries run out. RegistrarCheck::ahead times accepted orders from the send and changes by their planned reads. */
    private static function waiting(Operation $op,Domain $d,int $now,?RenewalAttempt $renewal=null):bool
    {
        if(BalanceRetries::waitingForDailyLimit($op)||ManagementEvidence::recoverable($op)||RegistrarCheck::ahead($op,$now,$renewal)){return true;}
        $window=self::WAIT_DAYS*86400;
        if($op->action==='renew'){
            return $op->state==='queued'&&in_array($op->safe_code,[RenewalCode::Rate->value,RenewalCode::Repeat->value,RenewalCode::Reads->value],true)
                &&($op->policy['renewal_execution']['read_tries']??0)<RenewalRetries::ALERT_TRY&&$d->provider_expires_at?->getTimestamp()>$now+$window;
        }
        $read=SavedReconciliation::readAt($op)??TransferPolling::start($op);
        $first=TransferPolling::firstPoll($op);
        return in_array($op->state,OperationEvent::UNCONFIRMED,true)&&$op->safe_code==='reconciliation_required'
            &&(TransferPolling::expected($op)||$first)&&$now<TransferPolling::deadline($op)
            &&!SavedReconciliation::readFailed($op)&&$read>$now-self::READ_STALE_SECONDS
            &&(SavedReconciliation::transferStatus($op)==='pending'||$first);
    }
    /** Narrows a request query to what outdated() reads of its $operations: the alerts' own requests, and for a completed registration
     * the finished changes that can have corrected it. The rest of a domain's history stays in the database. @param list<int> $requests */
    public static function evidence(Builder $q,array $requests):void
    {
        // Plain ids, not a subquery: MariaDB then uses an index, or sees that nothing can match, instead of reading every request.
        $registered=$requests?Operation::whereIn('id',$requests)->where('action','register')->where('state','succeeded')->pluck('domain_id')->all():[];
        $q->whereIn('id',$requests)->orWhere(fn($q)=>$q->where('state','succeeded')->whereIn('action',array_keys(CorrectionProgress::SECTIONS))->whereIn('domain_id',$registered));
    }
    /** Existing detail-only cleanups that need additional encrypted evidence. Releases are already removed by open().
     * Anything we can't read stays live. $reads: as observation(). */
    public static function outdated(object $alert,?Operation $op,Collection $operations,Domain $d,?ReadStates $reads=null,?\Closure $moneyFor=null):bool
    {
        if($alert->code===RenewalOwnership::REVIEW){try{return !HoldingReadRetry::absent($d);}catch(\Exception){return false;}}
        if($alert->code==='observation_review'){return self::observation($d,$reads)===self::CLEAR;}
        if(!$op){return false;}
        if(in_array($alert->code,self::PRICE,true)){return self::price($op,$d,$alert->code)===self::CLEAR;}
        if(in_array($alert->code,self::REVIEW,true)&&self::settledRenewal($op,$d,$moneyFor)&&!self::flagged($op,$operations,$d,$moneyFor)){return true;}
        // A wait the system clears by itself is clear in review() too, so the next inspection resolves this row.
        if(in_array($alert->code,self::REVIEW,true)){try{if(self::waiting($op,$d,app(Clock::class)->now()->getTimestamp())){return true;}}catch(\Throwable){}}
        // A sent transfer's alert stays while review() raises it.
        if(in_array($alert->code,self::REVIEW,true)&&self::sentTransfer($op)){return self::review($op,$operations,$d,app(Clock::class)->now()->getTimestamp())===self::CLEAR;}
        // A refusal before sending (dispatch, balance or claim checks) records a review alert. Once the request is sent and inside the registrar's
        // normal wait it is In progress, so that alert is outdated; an unconfirmed result records a fresh one (retained()).
        if(in_array($alert->code,self::REVIEW,true)&&($op->state==='pending'||Operations::worker($op)!==null)){try{if(!self::flagged($op,$operations,$d,$moneyFor)){return true;}}catch(\Throwable){}}
        // An ended domain whose request provably never went out and whose money is settled has nothing left to check: the order is over.
        if(in_array($alert->code,self::REVIEW,true)&&in_array($d->status,['cancelled','registration_rejected','transfer_rejected'],true)){
            try{if(($op->returnDecided()||$op->funding_basis!=='paid_invoice')&&OperationTerminalProof::safe($op,$d)){return true;}}catch(\Throwable){}
        }
        try{return in_array($alert->code,self::REVIEW,true)&&($op->state==='succeeded'&&!self::flagged($op,$operations,$d,$moneyFor)||ManagementEvidence::recoverable($op));}
        catch(\Exception){return false;}
    }
    /** A request that succeeds, or that staff mark as failed, closes its own alert now: a paused sync runs no inspection, and the Open alerts filter reads the row.
     * Runs inside the writer's save, so it reads its own Domain and leaves the writer's loaded relation alone. */
    public static function settle(Operation $op):void
    {
        if(($op->state!=='succeeded'&&!ManagementEvidence::staffFailed($op))||!$op->wasChanged('state')){return;}
        $open=DB::table('domains_obligation_alerts')->where('operation_id',$op->id)->whereIn('code',self::REVIEW)->whereNull('resolved_at');
        if(!$open->exists()||!($d=Domain::find($op->domain_id))||self::flagged($op,$d->operations()->get(),$d)){return;}
        $open->update(['resolved_at'=>app(Clock::class)->now()->getTimestamp()]);
    }
    /** The saved result still needs a person: a charge difference, a low margin or a registration correction with no confirmed fix. */
    private static function flagged(Operation $op,Collection $operations,Domain $d,?\Closure $moneyFor=null):bool
    {
        try {
            $p=$op->policy??[];
            return SavedReconciliation::alertsStaff($op)&&!self::corrected($op,$operations,$d)||($p['renewal_execution']['staff_alert']??false)&&!self::settledRenewal($op,$d,$moneyFor);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) { return true; }
    }
    /** A saved result whose charge still needs a person after a departure: the registrar charged more than the authorized
     * amount, or in another currency, whatever the saved reason says (a below-cost reason can hide an overcharge). A
     * charge within the authorized amount is booked margin, and a departure leaves no renewal to reprice. A finished
     * renewal saves its review under renewal_execution and its authorized charge on the seal, a reconciled request both
     * on the request. With no retained charges the reason decides. Unreadable evidence keeps it. */
    public static function moneyReview(Operation $op): bool
    {
        try {
            $e=$op->policy['renewal_execution']??[];
            $reconciled=SavedReconciliation::alertsStaff($op); $renewed=(bool)($e['staff_alert']??false);
            if(!$reconciled&&!$renewed){return false;}
            $sealed=$op->action==='renew'?RenewalAttempt::of($op)->authorizedCost():null;
            $authorized=$op->action==='renew'?($sealed?['amount'=>$sealed->amount,'currency'=>$sealed->currency]:null):(in_array($op->action,['register','transfer'],true)?$op->acquisitionAttempt()?->authorizedCost():null);
            $actual=$op->cost['actual']??null;
            if(!is_array($authorized)||!is_array($actual)){return $reconciled&&SavedReconciliation::reason($op)==='actual_charge_changed'
                ||$renewed&&in_array($e['reason']??null,['actual_cost_overrun','actual_charge_changed'],true);}
            if(($authorized['currency']??null)!==($actual['currency']??null)){return true;}
            return WriteMoney::compare((string)$actual['amount'],(string)$authorized['amount'])>0;
        } catch (\Throwable) { return true; }
    }
    /** Historical renewal uncertainty clears only with current terminal proof and a settled invoice. */
    public static function settledRenewal(Operation $op,Domain $d,?\Closure $moneyFor=null): bool
    {
        try{return $op->action==='renew'&&OperationTerminalProof::safe($op,$d)&&$op->invoice_id!==null
            &&InvoiceMoney::settled(($moneyFor??InvoiceMoney::project(...))((int)$op->invoice_id));}
        catch(\Exception){return false;}
    }
    /** Every section the registration flagged was fixed by a successful, confirmed request. The saved flag itself never changes. */
    private static function corrected(Operation $op,Collection $operations,Domain $d):bool
    {
        if($op->action!=='register'||$op->state!=='succeeded'||SavedReconciliation::reason($op)!=='correction_required'){return false;}
        $sections=RegistrationDns::corrections($op,SavedReconciliation::observedCorrections($op));
        foreach($sections as $section){
            if(!$operations->contains(fn(Operation $peer)=>$peer->state==='succeeded'&&($peer->policy['management']['correction_link']['section']??null)===$section
                &&ManagementCorrections::resolvedFor($peer,$op,$d))){return false;}
        }
        return $sections!==[];
    }
    /** Staff's latest action was a release, the request is moving, and no check has raised the alert since. */
    private static function released(Operation $op,int $lastSeen):bool
    {
        $at=StaffActions::releasedAt($op);
        return in_array($op->state,self::IN_FLIGHT,true)&&$at!==null&&$lastSeen<$at;
    }
    /** Resolve only after a successful, complete inspection, retaining all historical rows. */
    public static function finish(Domain $d,array $active,int $now):void
    {
        $q=DB::table('domains_obligation_alerts')->where('domain_id',$d->id)->whereNull('resolved_at')->whereNotIn('code',['dispute_recovery','refund_repair','funds_wait_review','renewal_funds','template_failed','acquisition_retirement_review','acquisition_late_money']);
        if($active){$q->whereNotIn('alert_key',$active);}$q->update(['resolved_at'=>$now]);
    }
}
