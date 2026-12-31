<?php
// Enom 444f31c request review layout; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource\Pages;
use App\Admin\Resources\OrderResource;
use Filament\Actions\Action;
use Illuminate\Contracts\Encryption\DecryptException;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource, OperationResource};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{Facts, ListNote, RequestRows, Sheet, SupportDetails};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{EnomAnswerAction, HistoryRecovery, OperationActions};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\{RegistrarAnswers, SavedCheck, SavedReconciliation};
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head, Row, Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{RecordDetailPage, Section};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\{RenewalAttempt, RenewalProof};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{
    Labels, OperationQueries, PaidUncertainty, RequestFacts, RequestNotice, RequestOffers, RequestReads, StaffReviewHistory, TransferChecks,
};
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Missing, Reader, RequestStatus, State};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{RegistrarFacts, StaffSettingsReview};
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
/** A registrar request: its notice and facts in the sheet, its history on the rail. */
class ViewOperation extends RecordDetailPage
{
    protected static string $resource=OperationResource::class;
    /** The notice takes priority over More. */
    private const MORE=['approve_charge','hold','disposition','refund','credit','replacement'];
    protected function head(): Head
    {
        Staff::requireView(); $op=$this->getRecord();
        $domain=$op->domain;
        try { $test=$domain!==null&&DomainDecisions::test($domain); } catch (DecryptException) { $test=false; }
        $head=Head::make(Labels::action($op->action).' request #'.$op->id,Reader::Staff)->tag(OperationResource::demo($op),$test)
            ->state(RequestRows::state(RequestFacts::status($op,true,$op->domain),$op),'request-'.$op->id);
        if ($op->action==='auth_code_email' && $op->state==='rejected' && $op->safe_code===ManagementEvidence::STAFF_FAILED) {
            $name=PaidUncertainty::registrar($op);
            $head->detail($name.' didn’t confirm the email. Ask the customer if it arrived.');
        }
        if ($this->checkStarted !== null && app(Clock::class)->now()->getTimestamp() >= $this->checkStarted + 120) {
            $head->detail('This request is taking longer than usual.');
        }
        return $head;
    }
    public function getBreadcrumbs(): array { return [$this->getResourceUrl()=>'Registrar requests',$this->getTitle()]; }
    #[\Livewire\Attributes\Locked]
    public string $reviewStamp='';
    #[\Livewire\Attributes\Locked]
    public string $answerStamp='';
    #[\Livewire\Attributes\Locked]
    public string $answerIdentity='';
    /** The page reads its request's account and release facts once per render (RequestReads). */
    public function getRecord(): Operation { $op=parent::getRecord(); RequestReads::page($op); return $op; }
    public function mount(int|string $record): void
    { parent::mount($record); $this->stamp($this->getRecord()); }
    /** Filament may discard a stale dialog during action restoration, before the confirm call. */
    private ?string $restoredActionName = null;
    public function hydrate(): void
    {
        parent::hydrate();
        $name = $this->mountedActions[0]['name'] ?? null;
        $this->restoredActionName = is_string($name) ? $name : null;
    }
    private function stamp(Operation $op): void
    {
        $this->reviewStamp=StaffOperationReview::stamp($op,$op->domain);
        // A settings review requires readable evidence on this request.
        $this->answerIdentity=RegistrarAnswers::eligible($op,app(Clock::class)->now())?RegistrarAnswers::reviewIdentity($op):'';
        $this->answerStamp=$this->answerIdentity===''?'':StaffSettingsReview::stamp((int)$op->server_id,null);
    }
    /** A hidden action unmounts in silence, so an old click is answered here, before Filament drops it. */
    public function mountAction(string $name, array $arguments=[], array $context=[]): mixed
    {
        if ($this->changed($name)) { OperationActions::stale($name,$this->getRecord())->send(); $this->reloadRequest(); return null; }
        return parent::mountAction($name,$arguments,$context);
    }
    /** A dialog opened before the change would do nothing on confirm, so its confirm closes it with the same answer. */
    public function callMountedAction(array $arguments=[]): mixed
    {
        $name=$this->mountedActions[0]['name']??$this->restoredActionName;
        $this->restoredActionName = null;
        if (is_string($name)&&$this->changed($name)) {
            do { $this->unmountAction(false); } while ($this->mountedActions!==[]);
            OperationActions::stale($name,$this->getRecord())->send(); $this->reloadRequest(); return null;
        }
        return parent::callMountedAction($arguments);
    }
    private function changed(string $name): bool
    {
        if ($name !== 'enom_answer' && !isset(StaffOperationReview::ACTIONS[$name])) { return false; }
        RequestReads::renew(); $op=$this->getRecord()->refresh();
        if ($name === 'enom_answer') {
            return $this->answerIdentity === '' || !RegistrarAnswers::eligible($op, app(Clock::class)->now())
                || !hash_equals($this->answerIdentity, RegistrarAnswers::reviewIdentity($op));
        }
        return !hash_equals($this->reviewStamp,StaffOperationReview::stamp($op,$op->domain))||!RequestOffers::relevant($name,$op);
    }
    #[\Livewire\Attributes\Locked]
    public ?int $checkStarted = null;

    protected function afterActionCalled(Action $action): void
    {
        parent::afterActionCalled($action);
        $this->getRecord()->refresh();
        $this->checkStarted = $this->awaitingWorker() ? app(Clock::class)->now()->getTimestamp() : null;
        $this->reloadRequest();
    }

    /** Follow the work this action started, not later scheduled checks of a pending transfer. */
    private function awaitingWorker(): bool
    {
        $op = $this->getRecord();
        if ($op->state === 'queued') { return !OperationQueries::ordersOff($op); }
        if (!in_array($op->state, ['pending', 'uncertain'], true)) { return false; }
        $clock = app(Clock::class);
        if (StaffOperationReview::liveLease($op, $clock)) { return true; }
        if ($op->action === 'transfer') {
            $check = TransferChecks::transferChecks($op);
            return ($check['manual_queued'] ?? false) || ($check['checking'] ?? false);
        }
        // Booking the read replaces Scheduled before the registrar has answered.
        if (SavedCheck::outcome($op) === 'scheduled') { return true; }
        return $op->action === 'renew' ? RenewalProof::running($op, $clock->now())
            : ($op->acquisitionAttemptFacts()?->reading($clock->now()) ?? false);
    }

    protected function poll(): ?array
    {
        if ($this->checkStarted === null) { return null; }
        $elapsed = app(Clock::class)->now()->getTimestamp() - $this->checkStarted;
        // A registrar can take hours, so an open page keeps asking after 15 minutes: once a minute, and rarely while its tab is hidden.
        return $elapsed >= 900 ? ['pollRequest', 60] : ['pollRequest', $elapsed >= 120 ? 10 : 2, true];
    }

    public function pollRequest(): void
    {
        Staff::requireView();
        // An open confirmation must keep the revision staff saw when they opened it.
        if ($this->checkStarted === null || $this->mountedActions) { $this->skipRender(); return; }
        // The last refresh must follow the worker's release of its read or send.
        if (!$this->awaitingWorker()) { $this->checkStarted = null; }
        $this->reloadRequest();
    }
    private function reloadRequest(): void
    {
        // Writers load their own locked models. Rebuild every snapshot, including after a caught partial failure.
        RequestReads::renew(); $this->stamp($this->getRecord()->refresh());
        $this->review=null; $this->redraw();
    }
    /** The same projection places the action in the sheet or in More. Rebuilt after each action. */
    private ?array $review=null;
    private ?array $history=null;
    private function review(Operation $op): array
    {
        return $this->review??=[$facts=RequestFacts::for($op,renewal:self::renewal($op)),RequestNotice::for($op,$facts)];
    }
    protected function actions(): array
    {
        Staff::requireView(); $op=$this->getRecord();
        [, $notice]=$this->review($op); $more=array_diff(self::MORE,[$notice['action']??null,$notice['payment_action']??null]);
        $actions=array_filter($this->operationActions(),fn(Action $a)=>in_array($a->getName(),$more,true));
        return [Sheet::more($actions)];
    }
    public function creditAction(): Action { return $this->pageAction('credit'); }
    public function refundAction(): Action { return $this->pageAction('refund'); }
    public function approve_chargeAction(): Action { return $this->pageAction('approve_charge'); }
    public function recheckAction(): Action { return $this->pageAction('recheck'); }
    public function resume_readsAction(): Action { return $this->pageAction('resume_reads'); }
    public function releaseAction(): Action { return $this->pageAction('release'); }
    public function history_recoveryAction(): Action { return HistoryRecovery::action($this->getRecord()); }
    public function enom_answerAction(): Action { return EnomAnswerAction::make($op=$this->getRecord(),$this->answerStamp,self::renewal($op),$this->answerIdentity); }
    /** A free change's final result, on the reply row where a paid one records the registrar support answer. */
    public function mark_failedAction(): Action { return $this->pageAction('mark_failed'); }
    private function pageAction(string $name): Action
    { return array_values(array_filter($this->operationActions(),fn(Action $a)=>$a->getName()===$name))[0]; }
    private function operationActions(): array { return OperationActions::make($this->getRecord(),$this->reviewStamp); }
    protected function sections(): array
    {
        $op=$this->getRecord(); $grants=Staff::requireView(); [$facts,$notice]=$this->review($op);
        $request=[]; $payment=[];
        $events=StaffReviewHistory::rows($op,$grants);
        $this->history=$events===null?null:StaffReviewHistory::timeline($op,$events,self::renewal($op));
        $transferChecks=($facts['unreadable']??false)?null:TransferChecks::transferChecks($op);
        $state=RequestRows::state($status=RequestFacts::status($op,true,$op->domain),$op);
        $answer=$this->getAction('enom_answer',false); $answers=(bool)$answer?->isVisible();
        // Support needs the request's facts for the ticket, so whoever can record the answer can copy them.
        $copy=$answers?SupportDetails::action($op)->label('Copy details')->extraAttributes(['aria-label'=>SupportDetails::LABEL],merge:true):null;
        $fail=$this->getAction('mark_failed',false); $fail=$fail?->isVisible()?Sheet::button($fail):null;
        $accountLabel=($notice['link']??null)==='registrars'?($notice['link_label']??RegistrarFacts::OPEN):RegistrarFacts::OPEN;
        $action=isset($notice['action'])?$this->getAction($notice['action'],false):null;
        $delayed=$transferChecks && TransferChecks::delayedTransfer($op);
        $waiting=$transferChecks && in_array($notice['action']??null,['recheck','resume_reads'],true) && ($transferChecks['manual_queued'] || $transferChecks['checking']
            || ($delayed && ($notice['action']??null)==='recheck' && $transferChecks['next_at']!==null && !$transferChecks['due']));
        $lead=!$waiting && $action?->isVisible()?Sheet::button($action,in_array($notice['action'],['refund','credit'],true)?'danger':'gray'):null;
        $check=null;
        if (!$lead && in_array($notice['action']??null,[HistoryRecovery::NAME,'approve_charge'],true) && ($read=RequestOffers::statusAction($op))) {
            $statusAction=$this->getAction($read,false);
            if ($statusAction?->isVisible()) { $check=Sheet::button($statusAction); }
        }
        if ($answers && !$delayed && (($notice['primary']??null)==='enom_answer' || !$lead)) {
            $answers=false; $check=$lead; $lead=Sheet::button($answer);
        }
        // Two ways out of one problem stand together on its notice.
        $beside=null;
        if ($notice['beside']??false) { $beside=$check; $check=null; }
        // Unreadable facts render their warning without another invoice lookup.
        $invoiceUrl=!($facts['unreadable']??false)&&isset($facts['invoice'])&&$op->invoice_id?Facts::invoiceUrl((int)$op->invoice_id):null;
        if (!$invoiceUrl && isset($notice['invoice_fallback'])) { $notice['title']=$notice['invoice_fallback']; }
        // The Refund row below already says what an approved refund became.
        $review=$this->reviewRows($op,$notice,$transferChecks,$lead,$state,$op->safe_code==='refund_approved'&&$grants->costs&&isset($facts['refund'])?null:$status['reason'],$beside);
        if (!$review && $lead) { $check=$lead; }
        $account=RequestReads::account($op);
        $domain = $op->domain;
        [$name, $customer] = Staff::customer($domain);
        $email = $customer?->email;
        $customerUrl = $customer ? Facts::customerUrl($customer) : null;
        $domainUrl=$domain?Facts::url(fn()=>DomainResource::getUrl('view',['record'=>$op->domain_id])):null;
        $accountUrl=Facts::url(fn()=>RegistrarFacts::accountUrl((int)$op->server_id,RequestFacts::SWITCH_LINKS[$accountLabel]??null));
        $domainValue = RequestRows::text($domain?->domain, cause: 'Domain not found.');
        if ($domain !== null) {
            try {
                $tag = DemoData::label(DemoData::is($domain), $test = DomainDecisions::test($domain), inline: true, store: $test ? app(Storefront::class)->testMode() : false);
                if (trim($tag->toHtml()) !== '') { $domainValue = $domainValue->tagged($tag); }
            } catch (DecryptException) {
                // An unreadable snapshot cannot establish whether this is an offline fixture.
            }
        }
        $request[]=Row::make('Domain', $domainValue->linked($domainUrl));
        $name ??= $domain?->user_id ? Staff::customerNumber((int) $domain->user_id) : null;
        $request[]=Row::make('Customer',RequestRows::text($name,$name===$email?null:$email,'Customer account not found.')->linked($customerUrl));
        $request[]=Row::make('Registrar account',RequestRows::text($account['value'],$account['sub'])->linked($accountUrl));
        // History opens with Request created and its time, so the sheet says it only when History can't be read.
        if ($this->history===null) { $request[]=Row::make('Created',RequestRows::time($op->created_at,Missing::NO_TIME)); }
        // A renewal waiting out Enom's repeat refusal goes at a fixed time; the notice says why, this row says when.
        if (($goes=\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRepeatWait::until($op))!==null) { $review[]=Row::make('Goes to registrar',RequestRows::time($goes,Missing::NO_TIME)); }
        if (!($facts['unreadable']??false)) {
            if (isset($facts['read_failure']) && ($failed = RequestRows::failedCheck($facts['read_failure']))) {
                $review[] = $failed;
            }
            $reply=$facts['registrar_reply']??$facts['send_failure']??null;
            if ($reply!==null||$answers||$check!==null||$copy!==null||$fail!==null||($facts['renewal_acknowledged']??false)||RequestFacts::answerState($op)==='unclear') {
                $row=Row::make('Registrar reply',$reply === null ? self::noReply($op, $facts['renewal_acknowledged'] ?? false) : RequestRows::text($reply));
                // The notice holds what settles the request, so copying the ticket details sits here, on the registrar's reply.
                $replyActs=array_values(array_filter([$answers?Sheet::button($answer):$check,$fail,$copy]));
                // A finished request with no reply saved has nothing left to wait for.
                if ($reply!==null||$replyActs!==[]||$op->state!=='succeeded') { $review[]=$replyActs===[]?$row:$row->actions(...$replyActs); }
            }
            if (array_key_exists('invoice',$facts)) {
                $refund=isset($notice['payment_action'])?$this->getAction($notice['payment_action'],false):null;
                $payment[]=self::linked(Row::make('Invoice',RequestRows::invoice($facts['invoice'],$facts['invoice_state']??null,$facts['invoice_sub'])),
                    'Open invoice',$invoiceUrl,$refund?->isVisible()?Sheet::button($refund,'danger'):null);
            }
            if (in_array($op->action,['register','transfer'],true) && ($order=$domain?->service?->order) && (int) $order->user_id===(int) $customer?->id && OrderResource::canEdit($order)) {
                $payment[]=self::linked(Row::make('Order',RequestRows::text('Order #'.$order->id)),'Open order',Facts::url(fn()=>OrderResource::getUrl('edit',['record'=>$order])));
            }
            // A refund or dispute on this invoice means money we no longer hold, so staff must look.
            if (isset($facts['payment_reversed'])) {
                $words=$facts['payment_reversed']['words'];
                // The account hold a lost dispute opened is released on the domain page, so the row says so and links there; once
                // released it is a plain fact with when and by whom.
                $hold=$facts['payment_reversed']['hold']??null; $holdUrl=null;
                if (($hold['state']??null)==='open') {
                    $bill=$hold['bill_invoice_id'];
                    $words=rtrim((string)$words).' Customer’s account on hold.'.($bill?' '.Facts::invoiceName($bill).' is unpaid.':'');
                    $holdUrl=Facts::url(fn()=>DomainResource::getUrl('view',['record'=>$domain->id]).'#'.\Paymenter\Extensions\Servers\Domains\Admin\Actions\AccountMoneyHoldActions::ANCHOR);
                }
                $paymentRow=Row::make('Payment',$words===null?RequestRows::text(null,cause:'Could not read refunds and disputes. Check the invoice payments.')
                    :($facts['payment_reversed']['act']?Value::state(State::NeedsReview,Reader::Staff,RequestRows::sentence($words))
                        :RequestRows::text($words,($hold['state']??null)==='released'?'Account hold released '.\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at($hold['at']).($hold['by']?', by '.$hold['by']:'').'.':null)));
                $payment[]=self::linked($paymentRow,'Go to account hold',$holdUrl);
            }
            if (array_key_exists('cost',$facts)) { $payment[]=Row::make('Registrar cost',RequestRows::text($facts['cost'],$facts['cost_sub'])); }
            if (array_key_exists('auth_code',$facts)) {
                $row=Row::make('Auth code',RequestRows::text($facts['auth_code']??$facts['auth_code_sub']));
                $request[]=is_string($email)&&filter_var($email,FILTER_VALIDATE_EMAIL)
                    ?$row->actions(Sheet::link('email_customer','Email customer','mailto:'.$email)):$row;
            }
            if ($grants->costs && array_key_exists('refund',$facts)) {
                $fix=isset($facts['refund_fix'])&&$facts['refund_fix']!==($notice['action']??null)?$this->getAction($facts['refund_fix'],false):null;
                $row=Row::make($facts['refund_label']??'Credit',RequestRows::text($facts['refund'],$facts['refund_sub']??null));
                $payment[]=$fix?->isVisible()?$row->actions(Sheet::button($fix)):$row;
            }
        } elseif ($check!==null) { $review[]=Row::make('Registrar reply',RequestRows::text(null,cause:DomainDecisions::nextStep($facts['unreadable'])))->actions($check); }
        $retryOnly=isset($notice['next_try']) && !$lead && !$transferChecks && count($review)===1 && Section::isNotice($review[0]);
        return [
            ...($review===[]?[]:[$retryOnly?Section::notice($review[0]):Section::make($transferChecks!==null?'Registrar checks':'Review',$review)]),
            Section::body('request',$request),
            ...($payment===[]?[]:[Section::make('Payment',$payment)]),
        ];
    }
    /** Choose one line after the sheet's controls, schedule and History are known. */
    private function reviewRows(Operation $op, ?array $notice, ?array $checks, ?Action $lead, State $state, ?string $reason, ?Action $beside = null): array
    {
        $review=[];
        $last=$checks['last_at']??$notice['last_check']??null;
        $result=$checks['last_result']??null;
        $handoff=isset($notice['fallback']) && (!$lead || $lead->getName()!==($notice['primary']??$notice['action']??null));
        $line=$handoff?$notice['fallback']:($notice['title']??null);
        $due=null;
        foreach (['next_check'=>'Next check','answer_after'=>'Record answer after','next_try'=>'Next automatic retry'] as $key=>$label) {
            if (isset($notice[$key])) { $due=[$label,$notice[$key]]; break; }
        }
        if (isset($notice['transfer'])) {
            $cause=$checks['checking']||$checks['manual_queued']?null:($checks['next_reason']??$line);
            $line=$checks['customer_action']??($cause && !$lead?rtrim($cause,'.').', so ask domain staff to check with '.PaidUncertainty::registrar($op).'.':$cause);
        } elseif (isset($notice['unconfirmed'],$checks['next_at'])) {
            $line=null;
        } elseif (!$notice) {
            if ($lead) { $line='Ask '.PaidUncertainty::registrar($op).' support to check this unconfirmed order.'; }
            elseif ($state===State::Unpaid && $op->safe_code===null && ($day=Fact::day($invoiceDue=RenewalCycles::early($op)))) {
                if ($reason===RequestStatus::earlyRenewal($invoiceDue)) { $review[]=Row::make('Due',Value::fact($day)); }
                else { $line=$reason; }
            } elseif (!$checks) { $line=RequestFacts::detailReason($op,$reason,$this->history!==null); }
        }
        // A queued manual check has no saved time; the scheduler only treats it as due now, so its row says Queued.
        if ($checks && !$due && !$checks['checking'] && !$checks['manual_queued'] && $checks['next_at']!==null && ($lead || $checks['due'])) {
            $due=['Next check',$checks['next_at']];
        }
        // Compare the whole reason, never a handoff or a step that follows it. Keep the schedule independently.
        $cause=isset($notice['unconfirmed'])?RequestStatus::UNCONFIRMED:rtrim($line??'','.');
        foreach (array_reverse($this->history??[],true) as $i=>$event) {
            if (!$handoff && ($cause===$event['event'] || $event['by']==='System' && $cause===ListNote::clause($event['sub']))) { $line=null; }
            if ($last===null || ($event['read']??null)!==$last) { continue; }
            if (isset($notice['management']) && !$handoff) { $this->history[$i]['event']='Status check'; }
            $last=null;
        }
        if ($last!==null && $handoff && isset($notice['management'])) { $result=$notice['title']; }
        if ($line!==null || $due!==null) { $review[]=RequestRows::notice($line,$due,$beside,$lead); }
        // A failed read on its automatic retry: its tries so far, and since when.
        if (isset($notice['read_tries'])) {
            $review[]=Row::make('Tries',Value::fact(Fact::count($notice['read_tries']),'Since',Fact::date($notice['failing_since'],Reader::Staff)));
        }
        if ($last!==null) { $review[]=Row::make('Last check',Value::fact(Fact::date($last,Reader::Staff),$result)); }
        elseif ($checks && $checks['last_at']===null) {
            $review[]=Row::make('Last check',$result===null?Value::state(State::NotReadYet,Reader::Staff):RequestRows::text($result));
        }
        if ($checks && !$due) {
            $next=Row::make('Next check',match(true){
                $checks['checking']=>Value::state(State::Checking,Reader::Staff),
                $checks['manual_queued']=>Value::state(State::Queued,Reader::Staff),
                $checks['next_at']!==null=>Value::fact(Fact::next($checks['next_at'])),
                default=>RequestRows::text('None scheduled'),
            });
            $review[]=$line===null && $lead?$next->actions($lead):$next;
        }
        return $review;
    }
    /** A renewal's attempt facts, read once by each part of the page that shows them: sections, rail and answer.
     * Null when the record no longer decrypts, so each part reads it again under its own unreadable-data boundary. */
    private static function renewal(Operation $op): ?RenewalAttempt
    {
        if ($op->action!=='renew') { return null; }
        try { return RenewalAttempt::of($op); } catch (\Exception) { return null; }
    }
    /** The rail: what happened, newest first. Each step shows its own outcome; the request's state is in the page head. */
    protected function rail(): array
    {
        $rows=$this->history;
        if ($rows===null) { return [Section::make('History',[],'History could not be read.')]; }
        $steps=array_reverse($rows);
        if ($steps===[]) { return [Section::make('History',[],'No history yet.')]; }
        return [Section::make('History',[RequestRows::trace($steps)])];
    }
    public static function checksMade(int $n, ?string $last): ?string
    { return implode(' ',array_filter([$n>0?$n.' '.($n===1?'check':'checks').'.':null,$last?'Last check '.$last.'.':null]))?:null; }
    /** What the stopped checks found before staff record the registrar's answer. */
    private static function noReply(Operation $op, bool $acknowledged): Value
    {
        $check=\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::status($op)??[];
        $last=isset($check['read_at'])?\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at((int)$check['read_at']):null;
        return match (RequestFacts::answerState($op)) {
            'unclear'=>RequestRows::text('No clear answer',self::checksMade((int)($op->action==='renew'?($op->policy['renewal_polls']??0):(SavedReconciliation::polls($op)??0)),$last)),
            // A renewal can be acknowledged without an order number or a confirmed charge.
            default=>($check['outcome']??null)==='awaiting_answer'
                ? RequestRows::text($acknowledged ? 'Acknowledged' : 'No confirmation')
                : Value::state(State::NotReadYet,Reader::Staff),
        };
    }
    /** A row whose value names a record gets the link to it. */
    private static function linked(Row $row, string $label, ?string $url, ?Action $extra=null): Row
    {
        $link=$url===null?null:Sheet::link('open_'.substr(md5($label.$row->getKey(false)),0,8),$label,$url);
        return $row->actions(...array_filter([$link,$extra]));
    }
}
