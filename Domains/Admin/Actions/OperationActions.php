<?php
// Enom444f31c operation action layout; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainQueries;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{
    ManagementCheck, PaidUncertainty, RequestFacts, RequestHoldReasons, RequestOffers, RequestReads, StaffActions, StaffReviewHistory, TransferChecks,
};
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryCosts;
use Paymenter\Extensions\Servers\Domains\Operations\{OperationFailure, OperationRefused};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactProfileHold;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Filament\Actions\Action;
use Filament\Forms\Components\{Hidden,Textarea};
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\{Auth,Log};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\{Models\Account, Models\Domain, Models\Operation, Money\MoneyDisplay};
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffSyncReview;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomSales;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, RegistrarDown};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns;
use Paymenter\Extensions\Servers\Domains\Renewal\{Cycle\RenewalStop, Execution\RenewalReplacements};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationRecords, ObservationWork};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Staff\Access\{Staff, StaffGrants};
final class OperationActions
{
    /** Toast titles: each action's history word. */
    public const DONE=StaffReviewHistory::EVENTS+['recheck'=>'Request reviewed'];
    /** Money actions ask for a reason. Check status, Resume sync, Put on hold and Release hold run on click with the action name as the
     * recorded reason; every action still uses a one-use ticket bound to the page's review stamp, so a stale second click is refused.
     * Release hold asks first when it sends a purchase right away. */
    private const REASON=['refund','credit','replacement','approve_charge','mark_failed'];
    public static function make(Operation $op,string $stamp): array
    {
        $out=[];
        foreach(StaffOperationReview::ACTIONS as $name=>$label){
            // Releasing a contact hold copies the account details in, so the button says that.
            $contactRecovery=$name==='release'&&$op->safe_code==='contact_details_required';
            if($contactRecovery){$label='Use updated account details';}
            if($readback=$name==='release'&&ContactProfileHold::awaitingReadback($op)){$label='Check now';}
            $confirmDomain=$name==='release'&&$op->safe_code==='new_account_review_required';
            if($confirmDomain){$label='Confirm '.$op->domain->domain;}
            // A release after failed registrar reads sends the order that was never sent, so the button says that.
            $retry=$name==='release'&&!$readback&&RequestOffers::readRetry($op);
            if($retry){$label='Retry '.RequestOffers::KIND[$op->action];}
            $firstRefund=$name==='credit'&&RequestOffers::firstTransferRefund($op);
            if($firstRefund){$label='Refund payment';}
            $complimentaryClosure=$name==='credit'&&$op->funding_basis==='complimentary';
            if($complimentaryClosure){$label='Close order';}
            $ticket=fn()=>StaffOperationReview::ticket((int)Auth::id(),(int)$op->domain_id,(int)$op->id,$name,$stamp,app(Clock::class));
            $button=in_array($name,['recheck','resume_reads'],true)&&TransferChecks::delayedTransfer($op)?'Check now':$label;
            $action=Action::make($name)->label($button)->color($name==='refund'?'danger':'gray')
                ->visible(function()use($firstRefund,$name,$op){
                    if($firstRefund){
                        try{StaffOperationReview::requirePermission(Staff::viewer(Auth::user()),$name,$op);return true;}
                        catch(StaffReviewRefused){return false;}
                    }
                    return Staff::can(StaffOperationReview::permission($name))&&RequestOffers::relevant($name,$op);
                });
            if(in_array($name,[...self::REASON,'disposition'],true)){
                $action->requiresConfirmation()->modalHeading($name==='disposition'?$label:$label.'?')->modalSubmitActionLabel($label)->modalWidth('lg')
                    ->modalDescription($complimentaryClosure?'Closes this complimentary order and its service. Nothing is charged or credited.':match($firstRefund?'refund':$name){
                        'refund'=>fn()=>self::refundWords($op),'replacement'=>fn()=>trim(self::description($name).' '.RenewalReplacements::next(RenewalStop::offReason(RenewalStop::read($op->domain)))),
                        default=>self::description($name)});
                // A destructive confirm is red wherever the action is shown, including as a notice button. Filament passes the
                // confirm button only as $action; any other name gets this action itself, whose button reopens the dialog.
                if($name==='refund'||$firstRefund){$action->modalCancelActionLabel($firstRefund?'Cancel':'Keep order')->modalSubmitAction(fn(Action $action)=>$action->color('danger'));}
            }
            // Every release starts paid work again, so each one asks first and says what it starts.
            if($name==='release'){
                $account=!$contactRecovery&&$op->state==='held'?RequestReads::account($op)['account']:null;
                // A held complimentary cost comes back on release, so release sends nothing until the cost is approved.
                $sends=!$confirmDomain&&EnomSales::releaseSends($op,$account)&&!ComplimentaryCosts::awaitingApproval($op)?self::sendWords($op,$account):null;
                $action->disabled(fn()=>RequestHoldReasons::releaseBlocked($op)!==null)->tooltip(fn()=>RequestHoldReasons::releaseBlocked($op));
                [$heading,$submit,$description]=self::releaseConfirmation($op,$account,$sends,$contactRecovery);
                if($retry){$submit=$label;$heading=$heading==='Release hold?'?$label.'?':$heading;}
                $action->requiresConfirmation()->modalIcon($readback?'heroicon-o-magnifying-glass':null)->modalHeading($heading)->modalSubmitActionLabel($submit)->modalWidth('lg')->modalDescription($description);
            }
            if(in_array($name,[...self::REASON,'release'],true)){
                $fields=[Hidden::make('review_key')->default($ticket)];
                if(in_array($name,self::REASON,true)){
                    $fields[]=Textarea::make('reason')->label('Reason')->required()->minLength(5)->maxLength(500)->rows(3)
                        ->rules(['regex:'.StaffReason::SINGLE_LINE])->validationMessages(['regex'=>'Use one line.']);
                }
                $action->schema($fields);
            }
            $out[]=$action->action(function(array $data)use($op,$name,$label,$ticket){
                try { $actor=Auth::user(); if(!$actor instanceof \App\Models\User){throw new \DomainException('Staff required.');}
                    $reason=in_array($name,self::REASON,true)?trim((string)($data['reason']??'')):$label;
                    app(StaffOperations::class)->run($actor,(int)$op->domain_id,(int)$op->id,$name,(string)($data['review_key']??($name==='release'?'':$ticket())),$reason);
                    $saved=$op->fresh();
                    $check=$name!=='recheck'?null:(in_array($op->action,['register','transfer','renew'],true)?\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::for($saved):ManagementCheck::words($saved));
                    $notification=Notification::make();
                    $check&&$check['title']!=='Registrar checked'?$notification->warning():$notification->success();
                    // The toast says the saved action as History and the bell say it.
                    $entry=rescue(fn()=>StaffActions::latest($saved, $name),null,false);
                    $notification->title($check['title']??($entry?StaffReviewHistory::event($saved,$entry):self::DONE[$name]))
                        ->body($check['body']??RenewalReplacements::next($entry['auto_renew_off']??null))->send();
                }catch(StaffReviewRefused $error){
                    ($error->getMessage()===StaffOperationReview::CHANGED?self::stale($name,$op->fresh()):Notification::make()->danger()->persistent()->title(self::FAILED)->body($error->getMessage()))->send();
                }catch(\Throwable $error){
                    $code=OperationFailure::code($error);
                    Log::warning('Domains staff operation refused.',['reason'=>$code,'action'=>$name,'operation_id'=>(int)$op->id]);
                    $why=$error instanceof OperationRefused?$error->getMessage():(OperationFailure::known($error)?->message() ?? 'Reload the page and try again. Ref '.$code.'.');
                    $cancelled=null;
                    try{$cancelled=$name==='refund'?self::refundPending($op->fresh(),$code,$error instanceof OperationRefused?$why:null):null;}catch(\Throwable){}
                    if($error instanceof LoginRefused){$why=RegistrarFacts::refusedLoginHelp((int)$op->server_id);}
                    if($error instanceof RegistrarDown){$why=RegistrarFacts::notAnsweringHelp((int)$op->server_id,'check');}
                    // A failure stays on screen until staff close it.
                    ($cancelled??Notification::make()->danger()->title(self::FAILED)->body($why))->persistent()->send();}
            });
        }
        return $out;
    }
    /** What release sends, in the words staff see. */
    private static function sendWords(Operation $op, Account $account): string
    { return ($account->environment==='live'?'':'test ').($op->action==='transfer'?'transfer':'purchase'); }
    public static function releaseConfirmation(Operation $op, ?Account $account, ?string $sends, bool $contactRecovery): array
    {
        if ($op->safe_code==='new_account_review_required') {
            $label='Confirm '.$op->domain->domain;
            return [$label.'?',$label,'Queues this domain to send to '.PaidUncertainty::registrar($op).' when ready.'];
        }
        if ($sends!==null) { return ['Send to Enom now?','Release and send',"Sends the {$sends} to Enom within a few minutes. This can't be taken back."]; }
        $registrar=PaidUncertainty::registrar($op);
        $kind=$account&&in_array($op->action,['register','transfer','renew'],true)?self::queueWords($op,$account):'request';
        // Contact recovery queues a registration, but a transfer stays held for its own release review (ContactRecovery).
        if ($contactRecovery) { return ['Use updated account details?','Use updated account details',$op->action==='transfer'
            ?"Copies the customer's current account details into this request. The transfer stays on hold for a separate release review. If the auth code deadline has passed, it cannot be released."
            :"Copies the customer's current account details into this request and releases the hold. The {$kind} then goes to {$registrar}."]; }
        if ($account&&ComplimentaryCosts::awaitingApproval($op)) { return ['Release hold?','Release hold','Retries the price check. The '.$kind.' holds again while the registrar cost is above the usual.']; }
        if (ContactProfileHold::awaitingReadback($op)) { return ['Check contact now?','Check now','A match resumes registration checks.']; }
        // A paid order held at its contact step goes as the customer's order; say what the registrar charges.
        $cost=$op->safe_code===ContactProfileHold::CODE&&StaffGrants::current()->costs&&is_numeric($op->cost['estimated']??null)
            ?MoneyDisplay::exact((string)$op->cost['estimated'], (string)($op->cost['currency']??'USD')):null;
        $cost=$cost===null?'':' '.$registrar.' charges about '.$cost.' from the registrar balance.';
        if ($account?->processing_enabled) { return ['Send to '.$registrar.' now?','Release and send',"Queues the {$kind} to send to {$registrar}, usually within a few minutes.{$cost} Once sent, it can't be taken back."]; }
        return ['Release hold?','Release hold','Queues the '.$kind.'. Nothing goes to '.$registrar.' while Registrar requests are off for this account.'];
    }
    /** What release queues: the request type, marked test on a test account. */
    private static function queueWords(Operation $op, Account $account): string
    { return ($account->environment==='live'?'':'test ').RequestOffers::KIND[$op->action]; }
    public const FAILED="Couldn't update request";
    /** An old click: says what already happened. The page reloads after it. */
    public static function stale(string $action,Operation $op): Notification
    {
        return Notification::make()->warning()->title(match(true){
            $action==='release'&&$op->state!=='held'=>'Hold already released',$action==='hold'&&$op->state==='held'=>'Already on hold',default=>'This request changed'})
            ->body('Nothing was done.');
    }
    /** Domain recovery reuses the current request's bound, audited review ticket. Any domain can stop syncing, so one with no request is reviewed on the domain. */
    public static function scheduledReads(Domain $d): array
    {
        $op=DomainQueries::operations($d)->orderByDesc('id')->first(); if(!$op){return [self::resumeOnDomain($d)];}
        foreach(self::make($op,StaffOperationReview::stamp($op,$d)) as $action){
            if($action->getName()==='resume_observation'){
                return [$action->disabled(fn()=>ObservationWork::resumeBlocked($d)!==null)->tooltip(fn()=>ObservationWork::resumeBlocked($d))->visible(fn()=>Staff::can(StaffOperationReview::permission('resume_observation'))
                    &&StaffOperationReview::historyAvailable($op,'resume_observation')&&!StaffOperationReview::liveLease($op,app(Clock::class))&&!DomainDecisions::ended($d)&&ObservationRecords::stopped($d)&&ObservationWork::currentId($d)!==null)];
            }
        }
        return [];
    }
    /** The same writer as a request's Resume sync, audited in the domain's own history. */
    private static function resumeOnDomain(Domain $d): Action
    {
        $name='resume_observation';
        return Action::make($name)->label(StaffOperationReview::ACTIONS[$name])->color('gray')
            ->disabled(fn()=>ObservationWork::resumeBlocked($d)!==null)->tooltip(fn()=>ObservationWork::resumeBlocked($d))
            ->visible(fn()=>Staff::can(StaffOperationReview::permission($name))&&StaffSyncReview::historyAvailable($d)&&!DomainDecisions::ended($d)&&ObservationRecords::stopped($d)&&ObservationWork::currentId($d)!==null)
            ->action(function()use($d,$name):void {
                try { $actor=Auth::user(); $id=ObservationWork::currentId($d); if(!$actor instanceof \App\Models\User||$id===null){throw new \DomainException('Staff required.');}
                    app(ObservationWork::class)->resume($id,'staff_review',new StaffSyncReview((int)$actor->id,(int)$d->id,StaffSyncReview::stamp($d->fresh()),StaffOperationReview::ACTIONS[$name],app(Clock::class)));
                    Notification::make()->success()->title(self::DONE[$name])->send();
                }catch(\Throwable $error){
                    Log::warning('Domains sync resume refused.',['reason'=>OperationFailure::code($error),'domain_id'=>(int)$d->id]);
                    Notification::make()->danger()->title("Couldn't resume sync")->body($error instanceof StaffReviewRefused?$error->getMessage():'Reload the page and try again.')->send();}
            });
    }
    /** Cancel and refund names the amount the refund will post (ReceiptReturns::closingRefund), else what is left of the payment. */
    public static function refundWords(Operation $op): string
    {
        $order=in_array($op->action,['register','transfer'],true); $minor=ReceiptReturns::closingRefund($op);
        // One desktop line (P-LAY-14): what ends and the amount. The action shows only while nothing was bought, so just an open contact step adds a line.
        return 'Cancels '.($order?'the order':'this request')
            .' and refunds '.($minor>0?MoneyDisplay::charge($minor):'what is left of the payment').'.'
            .(ContactProfileHold::awaitingReadback($op)?' NameSilo received the contact but never received the registration.':
                (ContactProfileHold::unanswered($op)?' '.ContactProfileHold::UNANSWERED_REFUND:''));
    }
    /** Cancel and refund commits the cancel before any money moves. When the refund then fails, say both facts and the
     * retry, which reuses the same refund. Null when the cancel did not commit or the refund has finished. */
    public static function refundPending(?Operation $op,string $code,?string $detail=null): ?Notification
    {
        if($op?->state!=='rejected'||$op->closeAuthority()===null){return null;}
        try{$settled=ReceiptReturns::settled($op);}catch(\Throwable){$settled=false;}
        try{if($settled&&\Paymenter\Extensions\Servers\Domains\Money\InvoiceMoney::project((int)$op->invoice_id)['N']>=0){return null;}}catch(\Throwable){}
        $ended=in_array($op->action,['register','transfer'],true)?'The order and its service are cancelled.':'The request is cancelled.';
        // The open question is the invoice money, not the finished refund.
        if($settled){return Notification::make()->warning()->title('Refund finished, invoice needs a check')
            ->body($ended.' The invoice payments are short or couldn’t be read. Check them.');}
        $where=$op->returnDecided()?" The payment provider hasn't confirmed the refund.":($detail===null?" The refund hasn't gone through (ref {$code}).":" ".$detail);
        return Notification::make()->warning()->title('Cancelled, refund not finished')
            ->body($ended.$where.(ReceiptReturns::plans($op)?'':' Use Retry refund. It won’t refund twice.'));
    }
    /** The confirmation text for each action that opens one. */
    public static function description(string $action): ?string
    {
        return match($action){
            'approve_charge'=>'Approves the registrar’s charge and completes this renewal. Spending stays paused.',
            'disposition'=>'Records the final result. Nothing is sent or credited.',
            'mark_failed'=>'This closes the request without sending anything to the registrar. The change may already have taken effect.',
            'credit'=>'Checks the payment return again using the same refund request.',
            'replacement'=>RenewalReplacements::CONFIRM,
            default=>null,
        };
    }
}
