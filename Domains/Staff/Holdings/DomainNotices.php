<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\AcquisitionPaymentReview;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{Facts, StatusMark};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationWork;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{Labels, RequestFacts};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\OperationResource;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalReplacements;
use Paymenter\Extensions\Servers\Domains\Presentation\RequestStatus;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
/** The staff domain page head: the most urgent notice, its links, and request links in status text. Request-local; never cache across actors. */
final class DomainNotices
{
    /** The request a status step names, when this panel can open it. */
    public static function requestUrl(array $status): ?string
    { return $status['request']?Facts::url(fn()=>OperationResource::getUrl('view',['record'=>$status['request']])):null; }
    /** The status line, with its "Check request #N." as a link and a mark when staff have a job here. */
    public static function stepHtml(array $status, bool $mark=true): string|HtmlString|null
    {
        $line=DomainDecisions::statusLine($status); $label='Check request #'.$status['request']; $check=$label.'.'; $url=self::requestUrl($status);
        if ($line===null) { return null; }
        $linked=$url&&str_ends_with($line,$check);
        if (!$linked&&!($status['act']&&$mark)) { return $line; }
        $html=new HtmlString($linked?e(substr($line,0,-strlen($check))).self::requestLink($url,$label).'.':e($line));
        return $status['act']&&$mark?StatusMark::act($html):$html;
    }
    /** The head of a domain a request is holding: the link first, then what it holds, said once for the page. */
    public static function holdHtml(int $request, bool $mark=true): HtmlString
    {
        $url=self::requestUrl(['request'=>$request]); $label='Check request #'.$request;
        $html=new HtmlString(($url?self::requestLink($url,$label):e($label)).' Changes are on hold until it is checked.');
        return $mark?StatusMark::act($html):$html;
    }
    /** A row's words with its "Check request #N" as a link, when this panel can open it. */
    public static function linkRequest(string|HtmlString $words, int $request): string|HtmlString
    {
        $url=self::requestUrl(['request'=>$request]); $label='Check request #'.$request;
        if (!$url) { return $words; }
        return new HtmlString(str_replace($label,self::requestLink($url,$label),$words instanceof HtmlString?$words->toHtml():e($words)));
    }
    /** The page's one status line: the notice, else the hold, else the status step, under one mark.
     * Active can't stay green over a stopped sync or rows that need work. An amber or red state is already the mark, so its words get none of their own.
     * $held is the request holding changes. It comes first, then the request the status names, and no request names none.
     * @return array{tone:string,step:string|HtmlString|null} */
    public static function head(Domain $d, array $status, ?int $held=null, array|false|null $notice=false): array
    {
        if ($notice===false) { $notice=self::notice($d); }
        // A daily retry is a job with its own row, not the domain's state (P-JOB-1), so the head keeps its own word and step.
        if ($notice['retry']??false) { $notice=self::paymentNotice($d); }
        $request=self::headRequest($d,$status,$held,$notice);
        // A stopped read names its request beside any invoice link late money added: staff need both.
        if (($notice['resume']??false)&&$request) { $notice['action']=['label'=>'Check request #'.$request,'url'=>self::requestUrl(['request'=>$request])]; }
        // A danger notice, such as unreadable saved data, is red whatever the status says. Otherwise the mark keeps its
        // word's tone: unread rows say so in their own rows, so they don't turn a green Active amber.
        $tone=match(true) { ($notice['tone']??null)==='danger'=>'danger',$status['tone']==='success'&&($notice['resume']??false)=>'warning',default=>$status['tone'] };
        $mark=!in_array($tone,['warning','danger'],true);
        $step=match(true) { $notice!==null=>self::noticeHtml($notice,$mark),$held!==null=>self::holdHtml($held,$mark),default=>self::stepHtml($status,$mark) };
        return ['tone'=>$tone,'step'=>$step];
    }
    /** The one request the head names, or null. A notice names one only beside Resume sync. Rows name no other (withProgress). */
    public static function headRequest(Domain $d, array $status, ?int $held=null, array|false|null $notice=false): ?int
    {
        if ($notice===false) { $notice=self::notice($d); }
        return $notice===null||($notice['resume']??false)?$held??$status['request']??(ObservationWork::resumeBlocked($d)!==null?$d->latestAcquisition?->id:null):null;
    }
    /** A notice in the head line: its words, then its links. */
    private static function noticeHtml(array $notice, bool $mark): HtmlString
    {
        $links=array_filter([$notice['action']??null,$notice['link']??null],fn(?array $link)=>$link!==null&&$link['url']!==null);
        $html=new HtmlString(e(implode(' ',array_filter([$notice['title'],$notice['body']??null]))).implode('',array_map(fn(array $link)=>' '.self::requestLink($link['url'],$link['label']).'.',$links)));
        return $mark?StatusMark::act($html):$html;
    }
    /** A link to a request, in the text around it. */
    public static function requestLink(string $url, string $label): string
    { return '<a class="fi-link domains-link" href="'.e($url).'">'.e($label).'</a>'; }
    /** A Note cell is already the link, since a table row can't hold another one. Its step leads, so a cut note still shows it,
     * and just has to look like a link. */
    public static function noteStep(string $note, array $status): string|HtmlString
    {
        $label='Check request #'.$status['request']; $check=$label.'.';
        if (!self::requestUrl($status)||!str_ends_with($note,$check)) { return $note; }
        return new HtmlString('<span class="domains-link">'.e($label).'</span>. '.e(rtrim(substr($note,0,-strlen($check)))));
    }
    /** The most urgent cause and its fix, said in the head line. */
    public static function notice(Domain $d, ?array $records=null): ?array
    {
        Staff::requireView();
        try { $d->observation; $d->renewal_policy; $d->snapshot; } catch (\Throwable $error) { return ['title'=>DomainDecisions::unreadable($error,(int)$d->id),'tone'=>'danger']; }
        $op=$d->latestAcquisition;
        if(DomainDecisions::unconfirmedRegistration($d)&&$op){
            // Sent and still inside the registrar's normal wait: the request reads In progress, so the head keeps the status step (Registration in progress).
            if($op->state==='pending'){return null;}
            // Unreadable request data still names the request, so staff can open it.
            try { $facts=RequestFacts::for($op); } catch (\Throwable $error) { $facts=['unreadable'=>DomainDecisions::unreadable($error,(int)$op->id)]; }
            $unreadable=$facts['unreadable']??null;
            return ['title'=>'Registration not confirmed by the registrar.','body'=>$unreadable??$facts['registrar_reply']??null,'tone'=>$unreadable?'danger':'warning',
                'action'=>['label'=>'Check request #'.$op->id,'url'=>Facts::url(fn()=>OperationResource::getUrl('view',['record'=>$op->id]))]];
        }
        $read=$records??\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::status($d);
        // A read problem leads the head, but late money and its invoice stay beside it: staff resolve both.
        $payment=self::paymentNotice($d);
        $withPayment=static fn(array $notice):array=>$payment===null?$notice:[...$notice,
            'body'=>trim(($notice['body']??'').' '.implode(' ',array_filter([$payment['title'],$payment['body']??null]))),
            'tone'=>$payment['tone']==='danger'?'danger':$notice['tone'],'link'=>$payment['action']??null,'invoice'=>$payment['invoice']??null];
        if (!DomainDecisions::ended($d)&&$read['read_code']==='domain_not_in_account') {
            $name=\App\Models\Server::whereKey($d->server_id)->value('name');
            return $withPayment(['title'=>'Domain is not in the registrar account.','tone'=>'warning',
                'body'=>(is_string($name)&&trim($name)!==''?'Assigned account: '.trim($name).'. Register or transfer the domain there. ':'Register or transfer the domain into the assigned registrar account. ')
                    .(DomainDecisions::syncNow($d)?'Then use Sync now.':'Ask staff who can sync this domain.'),
                'action'=>['label'=>'Open registrar account','url'=>Facts::url(fn()=>RegistrarFacts::accountUrl((int)$d->server_id))]]);
        }
        // Sync cannot run until a pending import is confirmed, so the import notice comes first.
        if ($d->adoptionPending()) {
            return ['title'=>'Imported without purchase records. Check open invoices.','tone'=>'warning'];
        }
        if (!DomainDecisions::ended($d)) {
            $hold=DomainDecisions::hold($d,$records);
            if ($hold||(($records['notice']??null)&&DomainDecisions::registered($d))) {
                if (($waits=ObservationWork::resumeBlocked($d))!==null) { return $withPayment(['title'=>$waits,'tone'=>'info','resume'=>true]); }
                $sync=DomainDecisions::syncNow($d)&&empty($hold['directed']);
                // Restart steps are only for stops that need staff. A read that retries by itself, quickly or daily, needs none: its notice says
                // what failed, with the next check as its own time, at the top of Registrar records, with Sync now as the faster way.
                $retry=empty($hold['directed'])&&!empty($read['read_retry_at']);
                $restart=!$sync&&($hold['stopped']??false)&&empty($hold['directed'])&&!$retry;
                return $withPayment(['title'=>$hold['text']??$read['read_cause'],'tone'=>'warning','resume'=>true,'sync'=>$sync,'retry'=>$retry,
                    'restart'=>$restart,'body'=>$restart&&!$records?DomainDecisions::restart($d):null]);
            }
        }
        if ($payment!==null) { return $payment; }
        if ($d->provenance==='adopted'&&($d->observation['adoption_review']['near_due']??false)===true&&!RenewalStop::stopped(RenewalStop::read($d))) {
            return ['title'=>'Imported after the invoice date. No renewal invoice was issued.','tone'=>'warning',
                'action'=>['label'=>'Open service','url'=>Facts::url(fn()=>\App\Admin\Resources\ServiceResource::getUrl('edit',['record'=>$d->service_id]))]];
        }
        if (!DomainDecisions::account($d)) { return ['title'=>DomainDecisions::NO_ACCOUNT,'tone'=>'warning']; }
        $op=$d->latestAcquisition;
        // The sweep's review check: a wait the system clears by itself, such as a transfer still pending at the registrar, asks nothing of staff.
        $approval=$op&&RequestStatus::readsAs($op->state,$op->safe_code)==='needs_review';
        if ($op&&(RequestStatus::needsStaff($op->state,$op->safe_code)||ObligationAlerts::sentTransfer($op))&&in_array($d->status,StaffDomainStatus::ACQUIRING,true)
            &&ObligationAlerts::review($op,$d->operations()->get(),$d,app(Clock::class)->now()->getTimestamp())!==ObligationAlerts::CLEAR) {
            // A Live account's send check hold names its saved cause, as the request does.
            $cause=rtrim(preg_replace('/^Not sent: /','',(string)(str_ends_with((string)$op->safe_code,'_call_cap')?Labels::requestStatus($op)['reason']:Labels::reason($op->safe_code,$op->funding_basis==='complimentary'))),'.');
            $title=$cause===Labels::NOT_SENT_TO_ENOM?Labels::action($op->action).' '.lcfirst($cause).'.':(in_array($op->safe_code,\Paymenter\Extensions\Servers\Domains\Data\ResultReason::REFUSED_HOLDS,true)?$cause.'.':Labels::action($op->action).($op->state==='held'?' not sent'.($cause===''?'':': '.(preg_match('/\A(?:Enom|NameSilo)\b/',$cause)?$cause:lcfirst($cause))).'.':' not confirmed by the registrar.'));
            // The transfer was sent: the fix is with the old registrar.
            if ($approval) { $title=Labels::action($op->action).' sent: '.lcfirst($cause).'. '.RequestFacts::OLD_REGISTRAR_FIX; }
            // A held order's cause reads as its request Review says it.
            try{$title=RequestFacts::readyMessage($op)??RequestFacts::heldCause($op)??$title;}catch(\Throwable){}
            // An order waiting only for Orders names the one fix, the registrar's Orders switch.
            try{$orders=\Paymenter\Extensions\Servers\Domains\Registration\Execution\ContactStepRetries::waitsForOrders($op);}catch(\Throwable){$orders=false;}
            return ['title'=>$title,'tone'=>'warning','action'=>$orders
                ?['label'=>'Open registrar','url'=>Facts::url(fn()=>RegistrarFacts::accountUrl((int)$op->server_id,'orders'))]
                :['label'=>'Check request #'.$op->id,'url'=>Facts::url(fn()=>OperationResource::getUrl('view',['record'=>$op->id]))]];
        }
        return null;
    }
    /** Money that reached closed or refunded debt, with its invoice. */
    private static function paymentNotice(Domain $d): ?array
    {
        if (AcquisitionPaymentReview::count($d)>0) {
            $invoice=DB::table('domains_obligation_alerts as a')->join('domains_operations as o','o.id','=','a.operation_id')->where('a.domain_id',$d->id)
                ->where('a.code','acquisition_late_money')->whereNull('a.resolved_at')->orderByDesc('a.id')->value('o.invoice_id');
            return ['title'=>'Payment activity after the order closed.','body'=>'Check the invoice and payments before contacting the customer.','tone'=>'warning',
                'action'=>self::invoiceAction($invoice),'invoice'=>$invoice?(int)$invoice:null];
        }
        try {
            if (RenewalReplacements::activity($d)) {
                $invoice=$d->operations()->where('action','renew')->get()->first(fn(Operation $op)=>RenewalReplacements::recorded($op->policy))?->invoice_id;
                return ['title'=>'Payment received after credit. Check the invoice.','tone'=>'warning','action'=>self::invoiceAction($invoice),'invoice'=>$invoice?(int)$invoice:null];
            }
        } catch (\Throwable $error) { return ['title'=>DomainDecisions::unreadable($error,(int)$d->id),'tone'=>'danger']; }
        return null;
    }
    private static function invoiceAction(mixed $invoice): ?array
    { return ($url=$invoice?Facts::invoiceUrl((int)$invoice):null)?['label'=>'Open invoice','url'=>$url]:null; }
}
