<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Actions;
use Filament\Actions\Action;
use Filament\Forms\Components\{Hidden,Placeholder,Radio,Textarea};
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Facades\{Auth,Log};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource,OperationResource};
use Paymenter\Extensions\Servers\Domains\{Admin\Support\Panel\Row, Admin\Support\Panel\Value, Money\MoneyDisplay};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Presentation\State;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Facts;
use Paymenter\Extensions\Servers\Domains\Money\{InvoiceMoney, MoneyDecisions};
use Paymenter\Extensions\Servers\Domains\Money\Native\MoneyOutcome;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\{DepartureBlocked, DepartureChecks, HoldingDeparture};
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\StaffHoldingReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingNativeIdentity;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
/** Confirm transferred away: the head action, its blocking line and its dialog. Facts are read-only previews; the
 * confirmation checks them all again. */
final class DepartureConfirm
{
    public const LABEL='Confirm transferred away';
    private const CHANGED='This domain changed. Reload the page and try again.';
    private const FAILURES=[
        StaffHoldingReview::STAFF_REQUIRED=>"You don't have permission to confirm a departure.",
        StaffReason::REQUIRED=>'Enter a staff note (5 to 500 characters).',
        HoldingDeparture::REASON_MISSING=>'Choose a reason.',
        StaffHoldingReview::CHANGED=>self::CHANGED,
        StaffSettingsReview::KEY_USED=>self::CHANGED,HoldingNativeIdentity::AUTHORITY_CHANGED=>self::CHANGED,
        StaffHoldingReview::HISTORY_FULL=>'History for this domain is full. Ask your site admin.',
        InvoiceMoney::OWNER_CHANGED=>InvoiceMoney::OWNER_CHANGED,
    ];
    /** Staff who may confirm and see the action. */
    public static function allowed(): bool
    { return Staff::can('admin.domains.manage')&&Staff::can(HoldingDeparture::PERMISSION); }
    /** @return array{block:?array,close:list<int>,credit:list<int>,kept:list<int>,card_minor:array<int,int>,credit_minor:array<int,int>} */
    public static function preview(Domain $d): array
    {
        // One read per loaded record: a page render asks several times, a new request loads a new record.
        static $cache=null;$cache??=new \WeakMap;
        return $cache[$d]??=HoldingDeparture::preview($d,app(Clock::class)->now()->getTimestamp());
    }
    /** The blocking line: its state word, sentence and record links. @return array{0:State,1:string,2:list<array{0:string,1:string,2:?string}>} */
    public static function line(array $block,Domain $d): array
    {
        $invoice=$block['invoice']===null?'the renewal invoice':self::invoice($block['invoice']);
        $request=$block['operation']===null?null:'Request #'.$block['operation'];
        $hold=$block['hold_domain']===null?null:Domain::whereKey($block['hold_domain'])->value('domain');
        $owner=trim((string)($d->user?->name??''))?:'The customer';
        [$state,$text]=match($block['line']){
            HoldingDeparture::UNREADABLE=>[State::CouldntRead,"The payment records for {$invoice} couldn't be read. Reopen this page to read them again. This clears when they read."],
            HoldingDeparture::OWNER_HOLD=>[State::NeedsReview,$owner."'s account is on hold.".($hold?" Use Release hold in Billing.":'')],
            HoldingDeparture::DISPUTE=>[State::NeedsReview,"A payment on {$invoice} is in a bank dispute. This clears when the dispute closes."],
            HoldingDeparture::OVERDRAWN=>[State::NeedsReview,"{$invoice} has paid out more in refunds and disputes than it received. After a lost dispute, unused returned account credit is taken back automatically. Confirm stays blocked while money is owed".($hold?" or the account is on hold; the hold on {$hold} shows what is owed.":'.')],
            HoldingDeparture::RETURN_SENDING=>[State::Checking,"A refund on {$invoice} is still being sent. This clears when it finishes."],
            HoldingDeparture::PAYMENT_PROCESSING=>[State::Checking,"A payment on {$invoice} is still processing. This clears when it finishes."],
            HoldingDeparture::AT_REGISTRAR=>[State::Checking,"The renewal on {$invoice}".($request?", {$request},":'')." is still at the registrar. This clears when the registrar answers."],
            HoldingDeparture::RENEWAL_REVIEW=>[State::NeedsReview,"The records for the renewal on {$invoice} don't agree, so it can't be closed safely.".($request?" See {$request}.":'')." This clears when they agree."],
            default=>[State::NeedsReview,'Last registrar read is older than 24 hours. Use Check again on the Recheck row.'],
        };
        $links=[];
        if($block['invoice']!==null){$links[]=['departure_invoice','Open '.self::invoice($block['invoice']),Facts::invoiceUrl($block['invoice'])];}
        if($request){$links[]=['departure_request','Open '.$request,Facts::url(fn()=>OperationResource::getUrl('view',['record'=>$block['operation']]))];}
        if($block['hold_domain']!==null&&$block['hold_domain']!==(int)$d->id){$links[]=['departure_hold','Open '.$hold,Facts::url(fn()=>DomainResource::getUrl('view',['record'=>$block['hold_domain']]))];}
        return [$state,$text,$links];
    }
    /** The invoice name as the Next invoice row shows it. */
    public static function invoice(int $id): string
    { $name=Facts::invoiceName($id); return ctype_digit($name)?'Invoice #'.$name:$name; }
    public static function action(Domain $d): Action
    {
        $suspected=static function()use($d):bool{try{return DepartureChecks::suspected($d);}catch(\Exception){return false;}};
        return Action::make('confirm_departure')->label(self::LABEL)->color('primary')
            ->visible(fn()=>self::allowed()&&$suspected())
            // Muted, focusable and described by the Departure check row while a line blocks it.
            ->disabled(fn()=>self::preview($d)['block']!==null)
            ->tooltip(fn()=>($b=self::preview($d)['block'])?self::line($b,$d)[1]:null)
            ->modalHeading(self::LABEL)->modalDescription(fn()=>new HtmlString('<span class="domains-mono">'.e($d->domain).'</span> '.e('is not in our registrar account.')))->modalSubmitActionLabel(self::LABEL)->modalWidth('2xl')
            // Cancel then Confirm, right-aligned from 640px; stacked on phones with Confirm on top (staff-styles, mock 06).
            ->modalFooterActionsAlignment(\Filament\Support\Enums\Alignment::End)
            ->modalSubmitAction(fn(Action $action)=>$action->color('danger'))
            ->schema(fn()=>[
                Hidden::make('review_key')->default(fn()=>StaffHoldingReview::ticket((int)Auth::id(),(int)$d->id,HoldingDeparture::ACTION,
                    StaffHoldingReview::stamp(HoldingLocks::take($d,advisory:true)),app(Clock::class))),
                self::reason($d),
                // The helper sits under the label, before the field, so it is read before typing (mock 06).
                Textarea::make('note')->label('Staff note (required)')->required()->markAsRequired(false)->minLength(5)->maxLength(500)->rows(2)
                    ->extraInputAttributes(['aria-describedby'=>'domains-departure-note-help-'.$d->id])
                    ->belowLabel(Text::make('Only staff see it. Say how you know the domain moved.')->extraAttributes(['id'=>'domains-departure-note-help-'.$d->id]))
                    ->rules(['regex:'.StaffReason::SINGLE_LINE])->validationMessages(['regex'=>'Use one line.']),
                Placeholder::make('outcome')->label('When you confirm')->content(fn($get)=>self::outcome($d,$get('reason'))),
            ])
            ->action(function(array $data,Action $action,$livewire)use($d):void{
                $actor=Auth::user();
                $result=$actor instanceof \App\Models\User?app(HoldingDeparture::class)->confirm($actor,(int)$d->id,(string)($data['review_key']??''),(string)($data['reason']??''),trim((string)($data['note']??''))):null;
                if($result?->outcome===MoneyOutcome::Applied){
                    Notification::make()->success()->title('Domain confirmed transferred away')->send();
                    $livewire->redirect(DomainResource::getUrl('view',['record'=>$d->id]));return;
                }
                $error=$result?->error;
                $message=match(true){
                    $result?->outcome===MoneyOutcome::Deferred=>MoneyDecisions::BUSY,
                    $error instanceof DepartureBlocked=>self::line($error->block,$d)[1],
                    $error instanceof \DomainException=>self::FAILURES[$error->getMessage()]??null,
                    default=>null};
                if($message===null){Log::warning('Domains departure confirmation failed.',['domain_id'=>$d->id,'exception_class'=>$error?$error::class:null]);$message='Reload the page and try again.';}
                // The dialog stays open with the line, and nothing was confirmed.
                Notification::make()->danger()->title("Couldn't confirm")->body($message)->send();
                $action->halt();
            });
    }
    /** The reason choice. The public registry's answer, already on the page, sits under the label so staff read it
     * before choosing; nothing is picked for them. */
    private static function reason(Domain $d): Radio
    {
        $radio=Radio::make('reason')->label('Reason')->required()->markAsRequired(false)->live()->options(array_map(fn($r)=>rtrim($r,'.'),HoldingDeparture::REASONS));
        $listed=trim((string)($d->observation['departure_check']['registry']['registrar']??''));
        $evidence=match(true){
            DepartureChecks::registryListsOther($d)=>'The public registry lists another registrar, '.rtrim($listed,'.').'.',
            DepartureChecks::registryListsOurs($d)=>'The public registry still lists our registrar. Check our registrar account before confirming.',
            default=>null};
        return $evidence===null?$radio:$radio->belowLabel(Text::make($evidence));
    }
    /** What the departure means for this domain's DNS records, by where they are served and the reason staff picked.
     * Until a reason is picked, and on the page, the words hold for every reason: a transfer, a move to another account
     * and a deletion end differently. Null when there is nothing to add, as for other nameservers. */
    private static function dnsOutcome(Domain $d,?string $reason=null): ?string
    {
        return match(DepartureChecks::dnsCase($d)){
            'registrar'=>match($reason){
                'other_registrar'=>DepartureChecks::registryListsOther($d)?'Its records stopped working when the transfer completed.':'Its records stop working when the transfer completes.',
                'deleted'=>'Its records stopped working when the domain was deleted.',
                default=>'Its records work only while the domain is with our registrar.'},
            default=>null};
    }
    /** What confirmation changes, from the read-only preview: one short list, each item also on the page, then the
     * one warning. The DNS item and the email subject follow the reason once staff pick one. */
    private static function outcome(Domain $d,?string $reason=null): HtmlString
    {
        $p=self::preview($d);$items=[];$b=fn(string $s)=>'<strong>'.e($s).'</strong>';
        foreach($p['close'] as $id){
            $op=$d->operations()->whereKey($id)->first();if(!$op){continue;}
            $items[]=$b(self::invoice((int)$op->invoice_id)).e(' is cancelled, an unpaid renewal of '.MoneyDisplay::charge((string)$op->amount).'.');
        }
        foreach($p['credit_minor'] as $invoice=>$minor){$items[]=str_replace('%s',$b(self::invoice((int)$invoice)),e(self::confirming('%s',$p['card_minor'][$invoice],$minor)));}
        $items[]=$b('Service #'.$d->service_id).e(' is cancelled.');
        $items[]=e('This store will release the name.');
        $items[]=e(implode(' ',array_filter(["Confirm doesn't change DNS.",DepartureChecks::staffDnsCase($d)[1]??null,self::dnsOutcome($d,$reason)])));
        $owner=self::owner($d);
        if(($subject=self::subject($d,$reason))!==null){$items[]=e($owner.' gets one email, “'.$subject.'”.');}
        return new HtmlString('<ul class="domains-list">'.implode('',array_map(fn($l)=>'<li>'.$l.'</li>',$items)).'</ul>'
            .'<p class="domains-space">'.$b("This can't be undone.").e(' If the domain comes back, import it as a new domain.').'</p>');
    }
    /** What confirming does to a paid renewal: a payment already returned in full only loses its invoice. */
    private static function confirming(string $invoice,int $card,int $credit): string
    {
        $parts=array_filter(['cancels '.$invoice,$card>0?'starts a '.MoneyDisplay::charge($card).' refund to the original payment method':null,
            $credit>0?'adds '.MoneyDisplay::charge($credit).' to account credit':null]);$last=array_pop($parts);
        return 'Confirming '.($parts===[]?'':implode(', ',$parts).' and ').$last.'.';
    }
    /** The departure email's subject for the picked reason, from its saved template; null when it won't send. */
    public static function subject(Domain $d,?string $reason): ?string
    {
        try{
            $t=\App\Models\NotificationTemplate::where('key','domains_domain_departed')->first();
            if(!$t||!$t->enabled||$d->user===null||config('settings.mail_disable')){return null;}
            // The same mail checks the departure email reserves with: a customer who turned the email off gets none.
            if(!$t->isEnabledForPreference($d->user->notificationsPreferences()->where('notification_template_id',$t->id)->first(),'mail')){return null;}
            return trim(\Illuminate\View\Compilers\BladeCompiler::render((string)$t->subject,['domain'=>$d->domain,'deleted'=>$reason==='deleted','company'=>\Paymenter\Extensions\Servers\Domains\Dns\CompanyLabels::company()]));
        }catch(\Throwable){return null;}
    }
    /** The customer's name as the Billing Customer row shows it. */
    private static function owner(Domain $d): string
    { $u=$d->user; return $u?(trim($u->first_name.' '.$u->last_name)?:(string)$u->email):'The customer'; }
    /** The page rows confirmation changes, each saying "on confirm" in its own helper (mock 05, 05b). Read-only. */
    public static function pageFacts(Domain $d,array $facts): array
    {
        $p=self::preview($d);
        $closed=array_map(fn($id)=>(int)$d->operations()->whereKey($id)->value('invoice_id'),$p['close']);
        $outcome=static function(int $invoice)use($closed,$p):?string{
            if(isset($p['credit_minor'][$invoice])){return self::confirming('the invoice',$p['card_minor'][$invoice],$p['credit_minor'][$invoice]);}
            return in_array($invoice,$closed,true)?'Cancelled on confirm.':null;
        };
        // The row names its invoice first (DomainDecisions); the outcome follows the due date, before the link.
        $next=$facts['Next invoice']['sub']??null;$shown=null;$html=$next instanceof Htmlable?$next->toHtml():e((string)$next);
        foreach([...$closed,...array_keys($p['credit_minor'])] as $invoice){
            if(str_starts_with($html,e(self::invoice($invoice).','))){$shown=$invoice;break;}
        }
        if($shown!==null&&($line=$outcome($shown))!==null){
            [$said,$link]=[...explode(' <a ',$html,2),null];
            $facts['Next invoice']['sub']=new HtmlString($said.' '.e($line).($link===null?'':' <a '.$link));
        }
        // A paid renewal that bought nothing has no open invoice for the row, so the row names it with its outcome.
        foreach($p['credit_minor'] as $invoice=>$minor){
            if($invoice===$shown){continue;}
            if(($facts['Open invoice']['value']??null)===Facts::invoiceName((int)$invoice)){unset($facts['Open invoice']);}
            $url=Facts::invoiceUrl((int)$invoice);$name=self::invoice((int)$invoice);
            $paid=\App\Models\Invoice::find($invoice);
            $total=$paid ? MoneyDisplay::charge((string)$paid->total, $paid->currency_code) : '';
            $rest=($total!==''?', '.$total:'').', paid renewal, not completed. '.$outcome((int)$invoice);
            $facts['Next invoice']=[...($facts['Next invoice']??Facts::row('Paused')),'value'=>'Paused',
                'sub'=>new HtmlString(e($name.$rest).($url?' <a class="fi-link domains-link" href="'.e($url).'">Open invoice</a>':''))];
            break;
        }
        if(isset($facts['Service'])&&($facts['Service']['value']??null)!==null){$facts['Service']['sub']='Service #'.$d->service_id.'. Cancelled on confirm.';}
        // Muted DNS records say it in their reason instead (ViewDomain::row).
        if(isset($facts['DNS records'])&&DepartureChecks::dnsStopped($d)===null){$sub=$facts['DNS records']['sub']??null;$add=trim((string)self::dnsOutcome($d)." Confirm doesn't change DNS.");
            $facts['DNS records']['sub']=$sub instanceof Htmlable?new HtmlString($sub->toHtml().' '.e($add)):trim((string)$sub.' '.$add);}
        return $facts;
    }
    public static function rows(Domain $d): array
    {
        $fact=\Paymenter\Extensions\Servers\Domains\Presentation\Fact::class;
        // Email: only when the departure email will send (its saved template is on), as the dialog line says.
        $email=self::subject($d,null)===null?null:Row::make('Email',Value::fact($fact::entered('One email to '.self::owner($d).' on confirm'),
            'Its subject follows the reason you pick.'.(DepartureChecks::dnsCase($d)==='registrar'?' It includes the step to set up DNS at the new host.':'')));
        return ['name'=>Row::make('Name',Value::fact($fact::entered('Released on confirm'),'If the domain comes back, import it as a new domain.')),
            'email'=>$email];
    }
}
