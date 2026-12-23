<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\Models\{Domain,Operation};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\HistoryRecovery;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck;
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountSpendingHolds, Dispatch\Accounts};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Paymenter\Extensions\Servers\Domains\Presentation\{PrivacyVisibility, State};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Staff\Access\{Staff, StaffGrants};
/** Read-only projection, never a settlement or spending-release authority. */
final class PaidUncertainty
{
    public const REQUEST_STATUSES = ['under_review','delayed'];
    /** Paid and the registrar result is not known yet: the request notice title. */
    public static function summary(Operation $op, ?StaffGrants $grants = null): ?string
    {
        $grants ??= Staff::requireView();
        if ($op->funding_basis!=='paid_invoice' || (!in_array($op->state,['pending','uncertain'],true) && Operations::worker($op)===null
            && !in_array($op->safe_code,['transfer_provider_rejected','transfer_needs_action','management_provider_refused'],true))) { return null; }
        return self::title($op);
    }
    public static function notice(Operation $op, array $facts): array
    {
        $stand=isset($facts['outcome'])?RequestFacts::answerState($op):null;
        if ($stand==='checking') {
            $check=$op->policy['status_check'];
            return ['check_label'=>'Next check with '.self::registrar($op),'next_check'=>$check['next_at'],'last_check'=>$check['read_at']??null,
                'title'=>isset($facts['auto_renew'])?'We couldn’t confirm that '.$facts['auto_renew'].'.':self::holdSummary($op),'tone'=>'info','action'=>RequestOffers::statusAction($op)];
        }
        if (isset($facts['auto_renew']) && (!isset($facts['outcome']) || RegistrarCheck::stopped($op))) {
            $sent=isset($facts['outcome']); $off=$facts['auto_renew'];
            return ['title'=>$sent?'Automatic checks stopped. Confirm '.$off.' before checking the renewal status.':'Confirm '.$off.' before releasing the hold. Release queues the renewal for another check.','tone'=>'warning','link'=>'domain',
                'action'=>$sent?RequestOffers::statusAction($op):(RequestOffers::relevant('release',$op)?'release':null),
                'fallback'=>$sent?'Automatic checks stopped. Ask domain staff to confirm '.$off.' and check the renewal status.':'Ask domain staff to release the hold only after confirming '.$off.'.'];
        }
        if ($stand==='unclear') {
            $who=self::registrar($op); $kind=$op->action==='renew'?'renewal':'registration';
            return ['title'=>'Checks stopped without a result, so ask '.$who.' whether it processed this '.$kind.'.','tone'=>'warning','primary'=>'enom_answer',
                'fallback'=>'Checks stopped without a result, so ask staff to record '.$who.'’s answer about this '.$kind.'.'];
        }
        $step=RegistrarCheck::step($op);
        $recover=HistoryRecovery::available($op);
        $notice=['tone'=>'warning','action'=>$recover?HistoryRecovery::NAME:RequestOffers::statusAction($op)];
        if ($recover) { return $notice+['title'=>HistoryRecovery::CAUSE,'fallback'=>'Enom’s reply was lost, so ask domain staff to check its order history.']+($step??[]); }
        if (HistoryRecovery::tooOld($op)&&!in_array(RegistrarCheck::status($op)['outcome']??null,['awaiting_answer','not_checked','deferred'],true)) { return $notice+['title'=>HistoryRecovery::TOO_OLD]; }
        if ($step) { return $notice+$step; }
        if ($check=ManagementCheck::words($op)) {
            return $notice+['management'=>true,'title'=>$check['detail'],'last_check'=>$check['at'],
                'fallback'=>$check['detail']===ManagementCheck::EMAIL?null:'Ask domain staff to check this change with the registrar.'];
        }
        return $notice+['title'=>self::holdSummary($op)??$facts['outcome'],'unconfirmed'=>true,
            'fallback'=>'Ask staff to check status with '.self::registrar($op).' for this unconfirmed request.'];
    }
    /** The notice line for the account-wide spending hold. The hold stops only paid management orders (WHOIS privacy), never
     * registrations, renewals or transfers, so the line says that once. Its time is the account hold's: the oldest request holding it.
     * While WHOIS privacy is not sold the hold stops nothing a customer can order, so there is no line. */
    public static function holdSummary(Operation $op, ?StaffGrants $grants = null): ?string
    {
        $grants ??= Staff::requireView();
        if (!PrivacyVisibility::SHOWN || !AccountSpendingHolds::matches($op)) { return null; }
        return 'Until it is settled, only paid WHOIS privacy orders on this '.self::registrar($op).' account wait'.self::since($op).'.';
    }
    /** When the account hold began: the oldest request on this account that holds it. Every request on the account shows this one time. */
    private static function since(Operation $op): string
    {
        $at = AccountSpendingHolds::query(Operation::where('account_fingerprint', $op->account_fingerprint))
            ->select(['id', 'action', 'transition_revision', 'created_at'])->lazyById()
            ->map(static fn (Operation $order) => StaffReviewHistory::startedAt($order) ?? $order->created_at)->filter()->min()
            ?? StaffReviewHistory::startedAt($op) ?? $op->created_at;
        if ($at===null) { return ''; }
        $time=$at instanceof \DateTimeInterface?$at->getTimestamp():\Illuminate\Support\Carbon::parse((string)$at)->getTimestamp();
        return ' (on hold since '.\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at($time).')';
    }
    /** The account-wide hold, said where staff look first: the Domains list and the registrar account page. Only a hold staff must clear shows:
     * a request still with the registrar clears by itself. One line per account: the job first, as on a held domain's head, then what it holds.
     * The count is the account's paid Under review requests, the rows its link opens. Null with none.
     * A fixed number of reads, however many accounts are held: the held accounts, their Under review counts, then their names. */
    public static function accounts(?int $server=null): ?\Illuminate\Support\HtmlString
    {
        $lines=[];
        foreach (self::holds($server) as $h) { $lines[]=($h['url']?DomainNotices::requestLink($h['url'],$h['label']):e($h['label'])).' '.e(self::line($h)); }
        return $lines?new \Illuminate\Support\HtmlString(implode('<br>',$lines)):null;
    }
    /** The Registrars list Note for a held account: the same step as its banner, so the list never shows the account as clear. */
    public static function accountStep(int $server): ?string
    {
        Staff::requireView();
        $attributes=request()->attributes;$key='domains.paid_uncertainty.holds';
        if(!$attributes->has($key)){$attributes->set($key,self::holds(null));}
        $holds=$attributes->get($key);
        $h=collect($holds)->firstWhere('server_id',$server);
        // A server beyond the bounded snapshot still gets its own checked result.
        if($h===null&&count($holds)===100){$h=self::holds($server)[0]??null;}
        return $h?$h['label'].(PrivacyVisibility::SHOWN?'. Paid WHOIS privacy orders wait.':'. No registrar result yet.'):null;
    }
    /** What a held account's paid orders wait for, as one sentence. @param array{name:string,until:string,count:int} $h */
    public static function line(array $h): string
    {
        return PrivacyVisibility::SHOWN ? 'Paid WHOIS privacy orders on '.$h['name'].' wait until '.$h['until'].'.'
            : ($h['count']===1?'A paid order on '.$h['name'].' has':'Paid orders on '.$h['name'].' have').' no registrar result yet.';
    }
    /** @return list<array{server_id:int,label:string,url:?string,until:string,name:string,count:int,state:State}> State is Checking, or Delayed once the oldest held request is past its normal time. */
    public static function holds(?int $server=null, ?array $off=null): array
    {
        Staff::requireView();
        $off??=OperationQueries::ordersOffAccounts();
        $held=OperationQueries::status(OperationQueries::paidUncertainty(AccountSpendingHolds::query(Operation::query())->when($server!==null,fn($q)=>$q->where('server_id',$server))),self::REQUEST_STATUSES,$off)
            ->selectRaw('server_id, min(id) as first')->groupBy('server_id')->orderBy('server_id')->limit(100)->pluck('first','server_id');
        if ($held->isEmpty()) { return []; }
        $ids=$held->keys()->map(fn($id)=>(int)$id)->all();
        $reviews=OperationQueries::status(OperationQueries::paidUncertainty(OperationResource::getEloquentQuery()->whereIn('domains_operations.server_id',$ids)),self::REQUEST_STATUSES,$off)->toBase()
            ->selectRaw('domains_operations.server_id as server_id, count(*) as total, min(domains_operations.id) as first')->groupBy('domains_operations.server_id')->get()->keyBy('server_id');
        $names=\App\Models\Server::whereIn('id',$ids)->pluck('name','id');
        // The oldest held request per account decides Delayed: one bounded read of the rows already found.
        $firstOps = Operation::whereKey($held->values()->map(fn($id)=>(int)$id)->all())->get()->keyBy('server_id');
        Operation::loadAcquisitionAttempts($firstOps);
        $renewals = RenewalAttempt::loaded($firstOps);
        $out=[];
        foreach ($held as $id=>$oldest) {
            $review=$reviews->get($id);
            // A request the list can't show (an older registration of the domain) is still named, by itself.
            $count=max(1,(int)($review->total??0)); $first=$count===1?((int)($review->first??0) ?: (int)$oldest):0;
            [$label,$url,$until]=$count===1
                ? ['Check request #'.$first,DomainNotices::requestUrl(['request'=>$first]),'it is checked']
                : ['Check '.$count.' requests',RegistrarFacts::requestsUrl((int)$id,[],paidUncertainty:true),'they are checked'];
            $out[]=['server_id'=>(int)$id,'label'=>$label,'url'=>$url,'until'=>$until,'name'=>(string)($names->get($id) ?: 'this registrar account'),'count'=>$count,'state'=>($op=$firstOps->get($id)) !== null && self::waitState($op, $renewals[$op->id] ?? null) === State::Delayed ? State::Delayed : State::Checking];
        }
        return $out;
    }
    /** Read-only urgency. Transfers have their accepted seven-day wait; other sends use their execution lease.
     * An absent start time grants no invented deadline. The link still opens the requests staff can check.
     * A list passes each renewal's attempt facts from one RenewalAttempt::loaded() read; without them a renewal reads its own. */
    public static function waitState(Operation $op, ?RenewalAttempt $renewal = null): State
    {
        $now = app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->getTimestamp();
        $start = StaffReviewHistory::startedAt($op, $renewal)?->getTimestamp();
        $worker = Operations::worker($op, $renewal?->attempt());
        $deadline = $op->action === 'transfer'
            ? \Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling::deadline($op)
            : (($worker ? Operations::workerUntil($worker)->getTimestamp() : null) ?? ($start === null ? null : $start + \Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::LEASE_SECONDS));
        return $deadline !== null && $now >= $deadline ? State::Delayed : State::Checking;
    }
    public static function title(Operation $op): string
    { return self::registrar($op).' has not confirmed this '.(['register'=>'registration','transfer'=>'transfer','renew'=>'renewal'][$op->action]??'change').'.'; }
    public static function registrar(Operation $op): string { return Accounts::displayName($op->registrar_key)??'Registrar'; }
    /** Requests holding paid management changes on this domain's registrar account. */
    public static function for(Domain $d): array
    {
        Staff::requireView();
        return self::rows(AccountSpendingHolds::query(Operation::where('account_fingerprint',$d->account_fingerprint)),fn($op)=>AccountSpendingHolds::matches($op)?'Request #'.$op->id.' unconfirmed':null);
    }
    /** Paid requests on this domain's registrar account whose result is not known. */
    public static function reviews(Domain $d): array
    {
        $grants=Staff::requireView();
        return self::rows(OperationQueries::paidUncertainty(Operation::where('account_fingerprint',$d->account_fingerprint))->whereNotIn('state',['pending','uncertain'])->whereNot(fn($q)=>Operations::whereClaimed($q)),fn($op)=>self::summary($op,$grants)?'Request #'.$op->id.' unconfirmed':null);
    }
    private static function rows(\Illuminate\Database\Eloquent\Builder $query,\Closure $summary): array
    {
        $rows=$query->orderBy('id')->limit(26)->get();$out=$rows->take(25)->map($summary)->filter()->values()->all();
        if($rows->count()>25){$out[]='More requests are under review.';}return $out;
    }
}
