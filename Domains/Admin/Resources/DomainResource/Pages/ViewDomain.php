<?php
// Adapted from Enom 444f31c ViewDomain, split read-only support; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource\Pages;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Paymenter\Extensions\Servers\Domains\Jobs\SyncDomainRecords;
use Livewire\Attributes\Locked;
use Filament\Forms\Components\{Checkbox, Hidden};
use Paymenter\Extensions\Servers\Domains\Holding\Adoption\{AdoptionCommit, AdoptionMapping, AdoptionRenewalEligibility};
use App\Admin\Resources\{InvoiceResource, OrderResource};
use Paymenter\Extensions\Servers\Domains\Admin\Support\RequestRows;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{RequestFacts, StaffReviewHistory};
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\{DomainResource, OperationResource};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{DepartedPage, DomainRows, Facts, RegistrarRows, Sheet};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{
    AcquisitionActions, AcquisitionPaymentReview, ComplimentaryRenewal, DomainEditActions, HoldingActions, NoticeReview, OperationActions,
};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, OwnedDomains};
use Paymenter\Extensions\Servers\Domains\Storefront\Storefront;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\{DomainDecisions, DomainNote, DomainNotices, DomainSlots, StaffDomainStatus, StaffDomainSync};
use Paymenter\Extensions\Servers\Domains\Holding\History\DomainHistory;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Head,Partial,Row,Value};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{RecordDetailPage,Section};
use Paymenter\Extensions\Servers\Domains\{Contracts\Clock, Presentation\DomainPage, Presentation\DomainSheet, Presentation\Fact, Presentation\Reader, Presentation\RequestStatus, Presentation\State, Presentation\Tone};
use Paymenter\Extensions\Servers\Domains\Models\Domain;
use Paymenter\Extensions\Servers\Domains\Renewal\BillingCalendar;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\{DepartureChecks, HoldingDeparture};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationRecords,ReadProjection};
use Paymenter\Extensions\Servers\Domains\Presentation\RecordFamilies;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** One domain: its own state in the head, then its sections as rows, with Activity beside them and History as a tab.
 * Each notice sits first in the section it concerns, one per section. The page follows a change at its own cadence. */
class ViewDomain extends RecordDetailPage
{
    #[Locked]
    public ?int $syncStarted = null;
    #[Locked]
    public ?int $resumeStarted = null;
    private ?bool $reading = null;

    public function pollManagement(): void
    {
        Staff::requireView();
        if ($this->mountedActions) { $this->skipRender(); return; }
        $this->refreshDomain();
    }

    private function refreshDomain(): void
    {
        // Sample the worker first. If it finishes during this read we get another poll.
        // If it already finished, the refresh below includes its commit, even on the last poll.
        $this->reading = $this->readPending();
        $d = $this->getRecord()->refresh();
        if (!$this->reading) { $this->resumeStarted = null; }
        if (!$this->reading && $this->syncStarted !== null) {
            $this->syncStarted = null;
            $result = SyncDomainRecords::result($d);
            $notice = Notification::make()->title($result['title'] ?? 'Sync not confirmed');
            if (($result['title'] ?? null) === 'Domain synced') { $notice->success(); }
            else { $notice->warning()->body($result['body'] ?? 'Check the queue worker.'); }
            $notice->send();
        }
        $this->edits=$this->facts=$this->domainStatus=$this->families=$this->head=$this->progress=$this->sheet=null;
        $this->notice=$this->underSlots=false;
        $this->redraw();
    }

    public function syncPending(): bool { return $this->reading ?? $this->readPending(); }

    private function readPending(): bool
    {
        $now=app(Clock::class)->now()->getTimestamp();
        if ($this->resumeStarted !== null && $now < $this->resumeStarted + self::FOLLOW_SECONDS) {
            $job=\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork::current($this->getRecord(),true)->first();
            if ($job&&($job->safe_code===null||\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork::reading($job,$now))) { return true; }
        }
        return SyncDomainRecords::pending($this->getRecord());
    }
    /** The changes under way, read once per render like the sheet they feed. */
    private ?array $progress=null;
    private ?DomainSheet $sheet=null;
    public function managementProgress(): array
    { return $this->progress??=\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementProgress::for($this->getRecord()); }
    public function syncRetryAt(): ?int
    {
        try {
            $d=$this->getRecord();
            if(!\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::retryableHold($d)){return null;}
            $read=\Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingReadRetry::status($d);
            return $read['read_stopped']?null:$read['next_read'];
        } catch (\Exception) { return null; }
    }
    /** A change can still block edits long after automatic recovery stops. Bound the page follow. */
    public const FOLLOW_SECONDS=900;
    #[\Livewire\Attributes\Locked]
    public ?int $followStarted=null;
    private function slowSync(int $now): bool
    {
        $start = $this->syncStarted ?? $this->resumeStarted;
        return $start !== null && $now >= $start + 30;
    }

    protected function poll(): ?array
    {
        $pending=array_filter($this->managementProgress(),fn(array $row)=>$row['pending']);
        $now=app(Clock::class)->now()->getTimestamp();
        $this->followStarted=$pending?($this->followStarted??$now):null;
        if ($this->syncStarted !== null || $this->syncPending()) {
            return ['pollManagement', $this->slowSync($now) ? 10 : 2, true];
        }
        if ($pending && $now < $this->followStarted + self::FOLLOW_SECONDS) {
            return ['pollManagement', array_filter($pending,fn(array $row)=>$row['slow']) ? 10 : 2, true];
        }
        $retry=$this->syncRetryAt();
        if ($retry === null || $now >= $retry+self::FOLLOW_SECONDS) { return null; }
        return $retry > $now+60 ? ['pollManagement', 60] : ['pollManagement', 2, true];
    }

    protected static string $resource = DomainResource::class;
    /** Rows that keep their button, blocked, while changes are on hold. */
    private const BLOCKED = ['Transfer lock','Email auth code','Contacts','Nameservers','DNS records'];
    /** The section that says why, when the head doesn't. */
    private const HELD_SECTION = 'DNS';
    /** One request's edits and facts: the head and the rows both read them. */
    private ?array $edits = null;
    private ?array $facts = null;
    private ?array $domainStatus = null;
    private ?array $head = null;
    /** The head notice, read once per request (false: not read yet). Refresh and actions clear it. */
    private array|false|null $notice = false;
    private array|false|null $underSlots = false;
    #[\Livewire\Attributes\Locked]
    public string $complimentaryCostStamp='';
    /** The domain's own state, with its tag. What the state is waiting for opens its section, as a notice. */
    protected function head(): Head
    {
        Staff::requireView(); $d=$this->getRecord();
        $head=Head::make((string)$d->domain,Reader::Staff)->domain()->tag(DemoData::is($d),$test=DomainDecisions::test($d),$test?app(Storefront::class)->testMode():false)
            ->state($this->headState(),'domain-'.$d->id,$this->headState()===State::Redemption?\Paymenter\Extensions\Servers\Domains\Presentation\DomainStatus::REDEMPTION_HELP:null);
        foreach ($this->slots() as $slot=>$fact) { ($fact['url']&&in_array($slot,['invoice','customer'],true)?$head->link($fact['value'],$fact['url'],title:$fact['label']):$head->fact($fact['label'],Fact::names([$fact['value']]),$slot==='due'))->named($slot,$fact['state'],$fact['date']); }
        return $head;
    }
    /** What leads the notice under the head, which the sheet does not say again: the owner's contact step, else the domain's own step past expiry, else a renewal the registrar has not confirmed, with its request.
     * A read that stopped has its notice in DNS and never takes the own step's place. Late money (alone, or with its invoice on a read notice) or a request that holds changes does, and an invoice the
     * customer can pay is the renewal on offer, so then nobody is sent to the registrar to ask. @return ?array{text:string,link:?Action,request?:true} the words and the one link that settles them. request: that link is the request the status names */
    private function underSlots(): ?array
    {
        if ($this->underSlots!==false) { return $this->underSlots; }
        $held=$this->edits()['request']; $notice=$this->notice(); $step=DomainDecisions::statusLine($this->status());
        $own=!$held&&($notice===null||($notice['resume']??false)&&!array_key_exists('invoice',$notice))&&in_array($step,StaffDomainStatus::OWN,true)&&($this->facts()['Open invoice']['action']??null)!=='pay'?$step:null;
        $owner=DomainNote::owner($this->getRecord(),$this->status());
        if ($owner&&$this->verification()||$own) { return $this->underSlots=$owner?$this->ownerStep($owner):['text'=>$own,'link'=>null]; }
        $op=$held||!($id=$this->status()['request'])?null:\Paymenter\Extensions\Servers\Domains\Models\Operation::find($id);
        $url=$op?->action==='renew'&&$op->state==='uncertain'?DomainNotices::requestUrl(['request'=>$op->id]):null;
        if ($url===null&&$owner) { return $this->underSlots=$this->ownerStep($owner); }
        return $this->underSlots=$url===null?null:['text'=>'Renewal under review.','link'=>Sheet::link('under_review','Open request #'.$op->id,$url),'request'=>true];
    }
    /** @param array{text:string,contacts:bool} $owner DomainNote::owner() */
    private function ownerStep(array $owner): array
    { return ['text'=>$owner['text'],'link'=>$owner['contacts']&&($url=DomainNote::contactsUrl($this->getRecord()))?Sheet::link('edit_contacts_now','Edit contacts',$url):null]; }
    /** What the registrar says about the contact email, while the state is about it. */
    private function verification(): array
    { return in_array($this->headState(),[State::ActionRequired,State::Suspended],true)?ObservationRecords::verification($this->getRecord()):[]; }
    /** The slots the head shows (DomainSlots). A domain that left, or may have, keeps only its customer. @return array<string,array> */
    private function slots(): array
    {
        $ours=!$this->departureSuspected()&&DepartedPage::record($this->getRecord())===null;
        return DomainSlots::of($this->getRecord(),$this->facts(),$ours?array_keys($this->sheet()->slots):[],$ours?$this->verification()['due']??null:null);
    }
    /** Each fact's row in the sheet. The other facts are for staff alone and always show. */
    private const ROWS=['Nameservers'=>'nameservers','DNS records'=>'dns','Forwarding'=>'forwarding','DS records'=>'ds','Glue records'=>'glue','Renewal'=>'auto_renew','Contacts'=>'contacts','Transfer lock'=>'lock','WHOIS privacy'=>'privacy','Email auth code'=>'auth_code_email'];
    /** Keys of rows only staff see. */
    private const STAFF_ROWS=['In registrar account'=>'in_account','Registrar auto-renew'=>'registrar_renew','Last sync'=>'last_sync','Registrar'=>'registrar'];
    /** The customer page asks the same class which slots and rows this state shows and what each opens; staff bring their own edits. */
    private function sheet(): DomainSheet
    {
        if ($this->sheet!==null) { return $this->sheet; }
        $this->cacheHoldingActions();$facts=$this->facts();$edits=$this->edits()['rows'];$records=[];
        foreach (array_intersect_key(self::ROWS,$facts+$edits) as $row) { $records[$row]=[]; }
        // Staff's way to the hosting is its service, for those who may open it.
        foreach ($this->familyState()['rows'] as $family) { $records[$family['kind']]=['family'=>$family,'progress'=>DomainDecisions::progress($this->managementProgress(),$family['kind']),'panel'=>isset($family['hosting'])?Facts::serviceUrl($family['hosting']):null]; }
        foreach (array_intersect_key(self::ROWS,$edits) as $label=>$row) { $records[$row]+=['records'=>[],'actions'=>$edits[$label]]; }
        // Only the customer's own Off leaves manual renewal to block.
        if (isset($facts['Renewal'])) { $records['auto_renew']=['actions'=>array_filter(['stop'=>$facts['Renewal']['value']!=='Off'||($facts['Renewal']['ownerOff']??false),'resume'=>true],fn(bool $offered,string $name)=>$offered&&(($this->cachedActions[$name]??null)?->isVisible()??false),ARRAY_FILTER_USE_BOTH)]; }
        return $this->sheet=DomainSheet::of(($this->status()['key']??null)===State::Redemption->value,$records,$facts['Open invoice']??null);
    }
    private function absenceReadAt(): ?int { return HoldingDeparture::absenceAt($this->getRecord()); }
    private function headLine(): array { return $this->head??=DomainNotices::head($this->getRecord(),$this->status(),$this->edits()['request'],$this->notice()); }
    /** The head's step as plain text, so rows and Activity can leave out what it already says. */
    private function said(): ?string
    { $step=$this->headLine()['step']; return $step===null?null:html_entity_decode(strip_tags($step instanceof Htmlable?$step->toHtml():$step),ENT_QUOTES|ENT_HTML5); }
    /** Unreadable evidence has its own notice; it cannot establish a departure finding. */
    private function departureSuspected(): bool
    { try { return isset($this->record)&&DepartureChecks::suspected($this->getRecord()); } catch (\Illuminate\Contracts\Encryption\DecryptException) { return false; } }
    private function edits(): array { return $this->edits??=DomainEditActions::for($this->getRecord()); }
    private function headState(): State { return State::forKey((string)($this->status()['key']??''))??State::UnderReview; }
    private function status(): array { return $this->domainStatus??=DomainDecisions::status($this->getRecord()); }
    private function notice(): ?array { if ($this->notice===false) { $this->notice=DomainNotices::notice($this->getRecord(),$this->familyState()); } return $this->notice; }
    /** The request beside a failed read: the read's notice has its own button, so the request gets its own line in Registration unless the line under the slots links it. */
    private function requestStatus(): ?array
    { return !$this->departureSuspected()&&$this->recordsLate($this->getRecord())&&($this->notice()['resume']??false)&&!$this->edits()['request']&&$this->status()['request']&&!isset($this->underSlots()['request'])?$this->status():null; }
    private function facts(): array
    {
        if ($this->facts!==null) { return $this->facts; }
        $d=$this->getRecord(); $facts=DomainDecisions::for($d,$this->notice(),$this->familyState(),$this->requestStatus()['alert']??null,$this->edits()); $progress=$this->managementProgress();
        if ($this->departureSuspected() || $this->edits()['authCode'] || isset($progress['auth_code_email'])) { $facts['Email auth code']=['value'=>$this->edits()['authCodeRoute']??OwnedDomains::authCodeRoute(OwnedDomains::authCodeRecipient($d)),'sub'=>null,'url'=>null,'tone'=>null,'help'=>null,'demo'=>false]; }
        if ($this->departureSuspected()) {
            // Say which facts came from the absence read and which were kept from the last read while the domain was ours.
            if (isset($facts['In registrar account'])&&($at=$this->absenceReadAt())!==null) { $facts['In registrar account']['value']=Value::fact(Fact::entered('No'),'Last read',Fact::date($at,Reader::Staff)); }
            if (in_array($facts['Transfer lock']['value']??null,['On','Off'],true)) { $facts['Transfer lock']['sub']='Last read while in our registrar account.'; }
            // Staff see where DNS is served, since registrar DNS stops when a transfer completes.
            if (($case=DepartureChecks::staffDnsCase($d))!==null) {
                if (is_array($facts['Nameservers']['value']??null)&&$facts['Nameservers']['value']!==[]) { $facts['Nameservers']=[...$facts['Nameservers'],'value'=>$case[0],'sub'=>trim(implode(', ',$facts['Nameservers']['value']).(is_string($facts['Nameservers']['sub']??null)&&$facts['Nameservers']['sub']!==''?'. '.$facts['Nameservers']['sub']:''))]; }
                if (isset($facts['DNS records'])) { $sub=$facts['DNS records']['sub']??null;
                    $facts['DNS records']['sub']=$sub instanceof Htmlable?new \Illuminate\Support\HtmlString(e($case[1]).' '.$sub->toHtml()):trim($case[1].' '.(string)$sub); }
            }
            // The evidence and the action are in Departure check. The invoice row stays for an invoice that waits.
            if (($facts['Renewal']['value']??null)!==null) {
                $facts['Renewal']['sub']=$why=str_replace(\Paymenter\Extensions\Servers\Domains\Staff\Alerts\ObligationAlerts::LABELS[\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalOwnership::REVIEW],DomainDecisions::SEE_DEPARTURE,(string)$facts['Renewal']['sub']);
                if ($facts['Renewal']['value']!=='Off'||$why===DomainDecisions::SEE_DEPARTURE) { $facts['Renewal']=[...$facts['Renewal'],'tone'=>null,'alert'=>false]; }
            }
            if (($facts['Next invoice']['value']??null)!=='Paused') { unset($facts['Next invoice']); }
            // Rows that confirmation changes say so in their own helper, for staff who may confirm.
            if (\Paymenter\Extensions\Servers\Domains\Admin\Actions\DepartureConfirm::allowed()) { $facts=\Paymenter\Extensions\Servers\Domains\Admin\Actions\DepartureConfirm::pageFacts($d,$facts); } }
        if ($this->edits()['held']) { $facts=DomainDecisions::whileHeld($facts,$this->edits()['first']??null); }
        return $this->facts=DomainDecisions::withProgress($facts,$progress,DomainNotices::headRequest($d,$this->status(),$this->edits()['request'],$this->notice()));
    }
    protected function afterActionCalled(Action $action): void
    {
        parent::afterActionCalled($action);
        if ($action->getName()==='resume_observation') { $this->resumeStarted=app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class)->now()->getTimestamp(); }
        // A new change starts a new follow window.
        $this->followStarted=null;
        $this->refreshDomain();
    }
    public function getBreadcrumbs(): array { return [$this->getResourceUrl()=>'Domains',$this->getTitle()]; }
    protected function actions(): array
    {
        $d=$this->getRecord(); $this->cacheHoldingActions();
        return [...array_filter([($this->cachedActions['restored']??null)?->extraAttributes(['data-domains-key'=>'restored'])]),\Paymenter\Extensions\Servers\Domains\Admin\Actions\DepartureConfirm::action($d),$this->approveComplimentaryCost($d),...(($this->notice()['sync']??false)?[]:[$this->sync_nowAction()]),...AcquisitionActions::make($d),...AcquisitionPaymentReview::actions($d),$this->customerView($d),Sheet::more([ComplimentaryRenewal::complimentaryRenewal($d)])];
    }
    /** Only the current registrar account's rejected purchase can explain this domain. Keep the
     * staff reason here and use the request page's payment facts and permissions. */
    private static function rejection(Domain $d): array
    {
        if (!DomainDecisions::ended($d)) { return []; }
        $op=app(OwnedDomains::class)->operation($d);
        if ($op?->state!=='rejected') { return []; }
        $grants=Staff::requireView();
        $facts=RequestFacts::for($op,$grants,$d);
        $why=$facts['reason']??null;
        $by=$when=null;
        foreach (StaffReviewHistory::rows($op,$grants)??[] as $event) {
            if ($event['event']!==StaffReviewHistory::EVENTS['refund']) { continue; }
            $why=$event['sub'];
            $when=$event['time']?Fact::date(strtotime($event['time']),Reader::Staff):null;
            $by='Cancelled by '.$event['by'].($when?',':'');
        }
        $rows=[Row::make('Reason',Value::fact(Fact::entered($why?:'No reason recorded'),$by,$when))];
        if (!isset($facts['unreadable']) && $grants->costs && array_key_exists('refund',$facts)) {
            $refund=Row::make($facts['refund_label']??'Credit',RequestRows::text($facts['refund'],$facts['refund_sub']??null))->named('refund');
            if (isset($facts['invoice']) && $op->invoice_id && ($url=Facts::invoiceUrl((int)$op->invoice_id))) {
                $refund->actions(Sheet::link('refund_invoice',Facts::invoiceName((int)$op->invoice_id),$url));
            }
            $rows[]=$refund;
        }
        $cost=$grants->costs&&!isset($facts['unreadable'])?($facts['cost']??null):null;
        $line=$cost===null?null:($cost==='Not charged'?'Registrar not charged':'Registrar cost: '.$cost);
        $rows[]=Row::make('Request',RequestRows::text('Request #'.$op->id,$line)->linked(DomainNotices::requestUrl(['request'=>$op->id])));
        if (($order=$d->service?->order) && (int)$order->user_id===(int)Staff::customer($d)[1]?->id && OrderResource::canEdit($order)) {
            $rows[]=Row::make('Order',RequestRows::text('#'.$order->id)->linked(Facts::url(fn()=>OrderResource::getUrl('edit',['record'=>$order]))));
        }
        return $rows;
    }
    /** A held order's Release hold and Cancel and refund, the same actions as its request page. They act on that request,
     * so they sit on its own row under the Registration notice, which keeps its one link. */
    private static function heldOrderRow(Domain $d): ?Row
    {
        $op=$d->operations()->whereIn('action',['register','transfer'])->where('authority_generation',$d->authority_generation)->where('account_fingerprint',$d->account_fingerprint)->where('state','held')->latest('id')->first();
        if(!$op){return null;}
        $op->setRelation('domain',$d);$stamp=\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::stamp($op,$d);
        $actions=array_values(array_filter(OperationActions::make($op,$stamp),fn(Action $a)=>in_array($a->getName(),['release','refund'],true)&&$a->isVisible()));
        if($actions===[]){return null;}
        return Row::make('Held order',Value::fact(\Paymenter\Extensions\Servers\Domains\Presentation\Fact::entered('Request #'.$op->id)))->key('held_order')->actions(...$actions);
    }
    private function approveComplimentaryCost(Domain $d):Action
    {
        $op=null;$message=null;
        if(Staff::can('admin.domains.fund')&&Staff::can('admin.domains.manage')&&Staff::can(Staff::COSTS)){
            foreach($d->operations()->where('state','held')->where('safe_code','registrar_price_increased')->latest('id')->get() as $candidate){
                try{$message=\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryCosts::message($candidate,true);}
                catch(\Throwable){continue;}
                if($message!==null){$op=$candidate;break;}
            }
        }
        return Action::make('approveComplimentaryCost')->label('Approve registrar cost')->color('danger')
            ->visible($op!==null)->modalHeading('Approve registrar cost')->modalDescription($message)
            ->schema([\Filament\Forms\Components\TextInput::make('reason')->label('Reason')->required()->minLength(5)->maxLength(500)
                ->rules(['regex:'.StaffReason::SINGLE_LINE])->validationMessages(['regex'=>'Use one line.'])])
            ->mountUsing(function(?Schema $schema)use($op,$d):void {
                $this->complimentaryCostStamp=\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::stamp($op,$d);
                $schema?->fill();
            })
            ->action(function(array $data)use($op,$d):void {
                try{
                    if(!hash_equals($this->complimentaryCostStamp,\Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview::stamp($op,$d))){throw new \DomainException('The reviewed registrar cost changed.');}
                    \Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryCosts::approve($op->id,Auth::user(),$op->policy['complimentary_cost_review']['amount'],$data['reason'],app(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class));
                    \Filament\Notifications\Notification::make()->success()->title('Registrar cost approved')->send();
                }catch(\Throwable $error){\Filament\Notifications\Notification::make()->danger()->title('Could not approve registrar cost')->body(UnexpectedError::explain($error,'registrar cost approval',$op->id,'Reload the domain and check the current registrar cost and hold.'))->send();}
            });
    }
    /** Named as on the Users page, so a skin that records impersonation sees this one too. */
    private function customerView(Domain $d): Action
    {
        $user=$d->user;
        return Action::make('impersonate')->label('View as customer')->color('gray')
            ->visible(fn()=>$user&&(int)$user->id!==(int)Auth::id()&&Auth::user()?->hasPermission('admin.users.impersonate'))
            ->action(function()use($user,$d):void {
                session()->put('impersonating',$user->id);
                $this->redirect(route('domains.domains.show',$d->id));
            });
    }
    /** Stop and Resume sit on the Renewal row and Confirm restore among the head's buttons. They stay page actions so their dialogs need no row. */
    public function cacheInteractsWithHeaderActions(): void
    {
        parent::cacheInteractsWithHeaderActions();
        $this->cacheHoldingActions();
    }
    /** The infolist first builds during mount, before Filament caches page actions, and its Renewal row draws these. */
    private function cacheHoldingActions(): void
    {
        if (isset($this->cachedActions['stop'])) { return; }
        foreach (HoldingActions::make($this->getRecord()) as $action) { $this->cacheAction(Sheet::button($action)); /* Quiet, like every row button; red only in its confirm. */ }
        // Release hold sits in the Billing notice of the account hold it releases.
        foreach (\Paymenter\Extensions\Servers\Domains\Admin\Actions\AccountMoneyHoldActions::actions($this->getRecord()) as $action) { $this->cacheAction(Sheet::button($action)); }
    }
    public function sync_nowAction(): Action
    {
        // Record reads use registrar calls; Sync now lets staff request them only when needed. Under review it queues the
        // same departure read as Check again, so the two share one pending read.
        return Action::make('sync_now')->label('Sync now')->color('gray')->disabled(fn()=>SyncDomainRecords::pending($this->getRecord()))->visible(fn()=>StaffDomainSync::syncNow($this->getRecord()))
            ->action(function():void {
                if (!Staff::can('admin.domains.manage')) { abort(403); }
                try {
                    $queued=SyncDomainRecords::enqueue((int)\Illuminate\Support\Facades\Auth::id(),$this->getRecord()->refresh(),$this->departureSuspected());
                    if (!$queued) {
                        $minutes=(int)ceil(SyncDomainRecords::UNIQUE_FOR/60);
                        \Filament\Notifications\Notification::make()->info()->title("A sync was already requested. If nothing changes in {$minutes} minutes, press Sync now again. If it still doesn't run, check the queue worker.")->send();
                        return;
                    }
                    $this->syncStarted=app(Clock::class)->now()->getTimestamp();
                    Notification::make()->success()->title('Sync queued')->send();
                } catch (\DomainException $error) { \Filament\Notifications\Notification::make()->warning()->title($error->getMessage())->send(); }
                catch (\Throwable $error) {
                    UnexpectedError::log($error,'sync request',$this->getRecord()->id);
                    \Filament\Notifications\Notification::make()->warning()->title("Couldn't queue sync. Ask your site admin to check the queue worker, then try again.")->send();
                }
            });
    }
    public function check_departureAction(): Action
    { return Sheet::button(Action::make('check_departure')->label('Check again')->visible(fn()=>Staff::can('admin.domains.manage')&&$this->departureSuspected())
        ->disabled(fn()=>SyncDomainRecords::pending($this->getRecord()))->action(function():void{
            Staff::requireView();abort_unless(Staff::can('admin.domains.manage'),403);
            try {
                if (SyncDomainRecords::enqueue((int) Auth::id(), $this->getRecord()->refresh(), true)) {
                    $this->syncStarted = app(Clock::class)->now()->getTimestamp();
                }
            }
            catch(\DomainException $error){\Filament\Notifications\Notification::make()->warning()->title($error->getMessage())->send();}
        })); }
    /** Resume sync sits in the page notice and is mounted as a page action. */
    public function resume_observationAction(): Action
    { return Sheet::button(OperationActions::scheduledReads($this->getRecord())[0]??Action::make('resume_observation')->hidden()); }
    public function notice_reviewAction(): Action
    { return Sheet::button(NoticeReview::action($this->getRecord())); }
    public function confirm_priceAction(): Action
    {
        $d=$this->getRecord();
        return Sheet::button(Action::make('confirm_price')->label('Confirm')->extraAttributes(['aria-label'=>'Confirm standard renewal price'])
            ->visible(fn()=>AdoptionRenewalEligibility::unproven($d) && collect(AdoptionCommit::PERMISSIONS)->every(Staff::can(...)))
            ->modalHeading('Confirm standard renewal price')->modalSubmitActionLabel('Confirm')
            ->schema([Hidden::make('scope')->default(fn()=>AdoptionMapping::stamp(AdoptionRenewalEligibility::scope($d))),
                Checkbox::make('standard_price')->label(fn()=>AdoptionRenewalEligibility::priceLabel($d->domain,showName:true))->accepted()->required()])
            ->action(function(array $data)use($d):void {
                try { app(AdoptionCommit::class)->confirmPrice($d,Auth::user(),$data['scope']); }
                catch (\Throwable $error) {
                    \Filament\Notifications\Notification::make()->danger()->title('Could not confirm the renewal price')
                        ->body(UnexpectedError::explain($error,'renewal price confirmation',$d->id,'Reload the domain and check the registrar account.'))->send();
                }
            }));
    }
    private function standardPrice(Domain $d): Row
    {
        $proof=AdoptionRenewalEligibility::confirmation($d);
        $value=$proof ? Value::fact(Fact::words('Confirmed'),(Fact::entered($proof['name'])?->text ?? 'Staff #'.$proof['actor_id']).' ·',Fact::date($proof['at'],Reader::Staff))
            : Value::state(State::NeedsReview,Reader::Staff);
        $row=Row::make('Standard renewal price',$value);
        $action=$this->getAction('confirm_price',false);
        return $action?->isVisible() ? $row->actions($action) : $row;
    }
    protected function sectionOrder(): array { return ['Departure','DNS','Registration','Billing']; }
    protected function sections(): array
    {
        $this->cacheHoldingActions();
        $d=$this->getRecord(); $edits=$this->edits(); $suspected=$this->departureSuspected(); $late=!$suspected&&$this->recordsLate($d);
        $readNotice=$late&&($this->notice()['resume']??false);
        $requestStatus=$this->requestStatus();
        $facts=DomainDecisions::besideHead($this->facts(),trim($this->said().' '.($edits['paused']??'')));
        // A confirmed departure reads from its saved record; the review's sections and notices no longer apply.
        if (($r=DepartedPage::record($d))!==null) {
            $customer=isset($facts['Customer'])&&!isset($this->slots()['customer'])?$this->row('Customer',$facts['Customer'],$this->side('Customer',$facts['Customer'],$edits,null)):null;
            // Live money, dispute and delivery alerts, and the reminder check, stay beside the saved facts until staff clear them.
            $review=$this->getAction('notice_review',false); $review=$review?->isVisible()?$review:null;
            $alerts=($fact=DepartedPage::alerts($d,$review!==null))===null?null:$this->row('Open alerts',$fact,$review?[$review]:[]);
            // A dispute lost after the departure still holds the account, so Billing keeps its notice and Release hold.
            return DepartedPage::sections($d,$r,$customer,$facts['Service']['url']??null,$alerts,$this->accountHolds($d));
        }
        $read=$this->familyState();
        $readAt=$late?$read['last_complete_at']:$read['at'];
        // Last sync beside a read time that shows the same minute says nothing new.
        if ($readAt&&isset($facts['Last sync']['at'])&&$facts['Last sync']['sub']===null&&$facts['Last sync']['value']===\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at((int)strtotime($readAt))) { unset($facts['Last sync']); }
        if ($readNotice&&in_array($facts['Last sync']['value']??null,[null,'Read stopped',StaffDomainSync::COULDNT_READ],true)) { unset($facts['Last sync']); }
        if (!DomainDecisions::ended($d)&&!$read['last_complete_at']&&!$read['read_failed']&&!$read['cancelled_without_records']) {
            foreach (self::READ_FACTS as $label) {
                if (!isset($facts[$label])||$facts[$label]['value']!==null) { continue; }
                $facts[$label]['value']=\Paymenter\Extensions\Servers\Domains\Presentation\Missing::NOT_READ;
                if (($facts[$label]['sub']??null)===StaffDomainSync::NOT_RETURNED) { $facts[$label]['sub']=null; }
            }
        }
        foreach (self::ROWS as $label=>$row) { if (!$this->sheet()->shows($row)) { unset($facts[$label]); } }
        if (($facts['In registrar account']['value']??null)==='Yes') { unset($facts['In registrar account']); }
        // The account's switch is independent of the customer's instruction. Only a risk of a second renewal needs attention.
        $proof=$read['switches']['auto_renew']??null;
        if (($proof['value']??(($facts['Registrar auto-renew']['value']??null)==='On'))===true) {
            $slot=isset($facts['Renewal'])?'Renewal':'Registrar';
            $at=$proof['at']??$read['last_complete_at']??null;
            $when=$late&&$at?'was on when last read '.\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::day($at):'is on';
            $registrar=\Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts::displayName($d->registrar_key)??'The registrar';
            if (isset($facts[$slot])) { $facts[$slot]['registrarWarning']=Value::warning("Registrar auto-renew $when.", "$registrar could renew and charge us before the customer pays. Turn it off there, then use Sync now."); }
        }
        unset($facts['Registrar auto-renew']);
        // Reminder issues sit on Renewal, then on Open alerts, which they open when neither row exists.
        $review=$this->getAction('notice_review',false); $review=$review?->isVisible()?$review:null;
        if ($review&&!isset($facts['Renewal'])) { $facts['Open alerts']??=['value'=>['A reminder needs a check.'],'sub'=>null,'url'=>null,'tone'=>'warning','help'=>null,'demo'=>false]; }
        $slot=isset($facts['Renewal'])?'Renewal':'Open alerts';
        // Late money's invoice is a second next step beside a read problem. A notice keeps one link, so the invoice gets its own row.
        $paid=$this->notice()['invoice']??null;
        if ($paid&&isset($this->notice()['link'])&&($url=\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::invoiceUrl((int)$paid))) { $facts['Invoice to check']=\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::row(\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::invoiceName((int)$paid),url:$url); }
        foreach (array_keys($this->slots()) as $shown) { unset($facts[DomainSlots::ROWS[$shown]??'']); }
        $placed=array_filter(DomainDecisions::SECTIONS,fn(array $labels)=>array_intersect($labels,array_keys($facts))!==[]);
        // DNS opens the sheet: it also says when the registrar was read.
        $recordsHeld=isset($placed[self::HELD_SECTION]);unset($placed[self::HELD_SECTION]);
        $this->heldNotice=$suspected?null:$this->requestHold($d,$edits['request']);
        $heldIn=$this->heldNotice?null:($recordsHeld?self::HELD_SECTION:array_key_first($placed));
        $items=$this->noticeItems($d,$late,$heldIn);
        // Keep a contact read failure with the registration, away from the DNS records.
        $readSection=($read['failed_family']??null)==='contacts'&&isset($placed['Registration'])?'Registration':self::HELD_SECTION;
        $statusIn=$readNotice?$readSection:(array_key_first($placed)??self::HELD_SECTION);
        if ($requestStatus) {
            [$line,$requestLink]=RegistrarRows::line(DomainNotices::stepHtml($requestStatus,false),'request_status');
            $items['Registration'][]=[State::NeedsReview,$line,$requestLink];
        }
        // What staff have to do about the state stands in the notice under the head. A stopped read and work that runs by itself stay in their section.
        $step=$suspected?[]:$this->statusItems(isset($requestLink)||isset($this->underSlots()['request']),$readNotice);
        [$lead,$step]=$readNotice?[[],$step]:collect($step)->partition(fn(array $item)=>match($item[0]->tone(Reader::Staff)){Tone::Attention,Tone::Failed=>true,Tone::Progress=>false,default=>$this->status()['act']})->map->all()->all();
        $under=$suspected?['text'=>DomainNote::DEPARTURE,'link'=>null]:$this->underSlots();
        $lead=array_map(fn(array $item,int $i)=>$this->leading($i,...$item),$lead=[...($under?[[$this->headState(),$under['text'],$under['link']]]:[]),...$lead],array_keys($lead));
        $items[$statusIn]=[...$step,...($items[$statusIn]??[])];
        if ($suspected) { unset($items[self::HELD_SECTION]); $items['Registration'][]=[State::UnderReview,DepartureChecks::PAUSED,null]; }
        $notices=[];
        foreach ($items as $title=>$list) {
            $readHere=$readNotice&&$title===$readSection;
            // The head names the domain's state, so a notice in that same state gives only its cause, next step and link.
            if (!$readHere&&count($list)===1&&$list[0][0]===$this->headState()&&($line=\Paymenter\Extensions\Servers\Domains\Admin\Support\RegistrarRows::sentence($list[0][1]))!==null) { $notices[$title]=\Paymenter\Extensions\Servers\Domains\Admin\Support\RequestRows::notice($line,null,$list[0][2]); continue; }
            if (($row=DomainRows::notice(strtolower((string)preg_replace('/[^A-Za-z]+/','-',$title)),$list,'domain-'.$d->id.'-'.md5($title),$readHere?$read:null))!==null) { $notices[$title]=$row; } }
        $this->pageNotices=array_values(array_filter([...$lead,$this->heldNotice]));
        if ($suspected && isset($notices['Registration'])) { $notices['Registration']->target(); }
        $this->heldNotice??=($suspected?(isset($placed['Registration'])?($notices['Registration']??null):null):($heldIn!==null&&$edits['note']!==null?($notices[$heldIn]??null):null));
        $records=$this->familyRows($d,$facts,$edits);
        $sections=array_filter([$this->recordFamilies($records,$notices[self::HELD_SECTION]??null)]);
        foreach ($placed as $title=>$labels) {
            $rows=$title==='Registration'?self::rejection($d):[];
            if ($rows) { $labels=['Service',...array_diff($labels,['Service'])]; }
            foreach (array_intersect($labels,array_keys($facts+$records)) as $label) { $rows[]=$records[$label]??$this->row($label,$facts[$label],$this->side($label,$facts[$label],$edits,$label===$slot?$review:null)); }
            if ($title==='Registration' && AdoptionRenewalEligibility::needsStaff($d) && !\Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop::adopted(['domain'=>$d])) { array_unshift($rows,$this->standardPrice($d)); }
            $held=$title==='Registration'?self::heldOrderRow($d):null;
            $sections[]=Section::make($title,[...array_filter([$notices[$title]??null]),...($held?[$held]:[]),...$rows]);
        }
        // An open account hold opens Billing, with Release hold beside it.
        return [...$sections,...(($money=$this->accountHolds($d))===[]?[]:[Section::make('Billing',$money)])];
    }
    /** @return array{0: ?int, 1: ?int} First definite absence and last definite recheck. */
    private static function departureReadTimes(Domain $d, ?int $latest): array
    {
        if ($latest===null) { return [null,null]; }
        $history=$d->observation['departure_reads']??null;
        $reads=is_array($history)?array_filter($history,fn($read)=>is_int($read['at']??null)&&is_bool($read['recheck']??null)):[];
        $last=end($reads);
        // Capture follows the native save, so its history timestamp can fall in the next second.
        if (!$last || !$last['recheck'] || $last['at']<$latest) { return [$latest,null]; }
        foreach (array_reverse($reads) as $read) {
            if (!$read['recheck'] && $read['at']<=$latest && !HoldingReadRetry::ownedAfter($d,$read['at'])) {
                return [$read['at'],$latest];
            }
        }
        // A truncated history can retain a recheck after the first answer's date is gone.
        return [null,$latest];
    }
    private function departureCheck(): array
    {
        $d=$this->getRecord();$check=$d->observation['departure_check']??[];$registry=$check['registry']??[];$read=$d->observation['record_failure']??[];
        $fact=Fact::class;
        $registrar=\Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementNameservers::registrar($d);
        $latest=$this->absenceReadAt(); [$at,$found]=self::departureReadTimes($d,$latest);
        // The head carries the review state once; each read row says what that read found and when.
        $absent='Not in our registrar account';$where=$registrar.($d->server?->name?', '.$d->server->name:'');
        $first=$at?Value::fact($fact::entered($absent),$where.'. Read',$fact::date((int)$at,Reader::Staff)):Value::fact($fact::entered($absent),$where.'.');
        $rechecked=isset($check['at'])&&($check['rechecked']??false);
        $readAt=($read['identity']??null)===ObservationRecords::identity($d)
            &&($read['code']??null)!=='domain_not_in_account'&&is_string($read['at']??null)?(int)strtotime($read['at']):0;
        // A later try that got no answer: a saved failure or an attempt that stopped before saving any read.
        $retried=is_string($d->observation['read_retry']['at']??null)?(int)strtotime($d->observation['read_retry']['at']):0;
        $manual=SyncDomainRecords::latestFailedReadAt($d);
        $tried=max($readAt,$retried,$manual);$tried=$tried>($latest??0)?$tried:null;
        $unclear=Value::state(State::UnderReview,Reader::Staff,$found===null?'The recheck got no answer. The first read is still the latest answer.':'The latest read got no answer.');
        $times=[...($tried?[$fact::date($tried,Reader::Staff,'Last tried')]:[]),...($found?[$fact::date($found,Reader::Staff,'Last found missing')]:[])];
        $scheduled=isset($check['at'])?(int)$check['at']+86400:null;
        $recheck=match(true){
            $scheduled===null&&$tried!==null=>Value::stateAt(State::CouldntRead,Reader::Staff,'Last tried',$fact::date($tried,Reader::Staff))
                ->note('No automatic recheck is scheduled.'),
            $scheduled===null=>Value::fact($fact::entered('Not scheduled'),'No automatic recheck scheduled.'),
            !$rechecked&&$tried!==null=>Value::state(State::Queued,Reader::Staff,'The latest read got no answer.')
                ->detail(...[...$times,$fact::next((int)$scheduled,'Next automatic check')]),
            !$rechecked=>Value::state(State::Queued,Reader::Staff)->next($scheduled,'Next automatic check'),
            $found!==null&&$tried===null=>Value::fact($fact::entered($absent),'Last read',$fact::date($found,Reader::Staff)),
            default=>$times?$unclear->detail(...$times):$unclear};
        $statuses=array_values(array_unique(array_map(fn($status)=>match(strtolower(str_replace(' ','',$status))){'ok'=>'No registry restriction reported.','clienttransferprohibited','servertransferprohibited'=>'Transfers prohibited.','pendingtransfer'=>'Transfer pending.',default=>'Registry status is not recognized.'},$registry['status']??[])));
        // The row says whose registrar the registry lists. Staff compare names only when we can't name this holding's registrar.
        $listed=is_string($registry['registrar']??null)?trim($registry['registrar']):'';$other=DepartureChecks::registryListsOther($d);$ours=DepartureChecks::registryListsOurs($d);
        $lists=match(true){$listed===''=>'No registrar listed',$other=>'Lists another registrar, '.$listed,$ours=>'Lists '.$listed.', our registrar',default=>'Lists '.$listed};
        $found=implode(' ',[...$statuses,...($listed!==''&&!$other&&!$ours?['Compare with '.$registrar.'.']:[])]);
        $registryValue=match($registry['result']??null){'facts'=>isset($registry['at'])?Value::fact($fact::entered($lists),trim($found.' Read'),$fact::date($registry['at'],Reader::Staff)):Value::fact($fact::entered($lists),$found!==''?$found:null),
            'not_registered'=>Value::fact($fact::entered('Not registered')),null=>Value::state(State::NotReadYet,Reader::Staff),default=>Value::state(State::CouldntRead,Reader::Staff,'The public registry got no clear answer.')};
        // The next step stays after the automatic recheck: only a person can look at the registrar and settle it (phase B).
        $step=Row::make('Departure check',Value::fact($fact::entered('Next step: look for the domain at '.$registrar),'Then use Check again on the Recheck row.'))
            ->actions(Sheet::link('departure_registrar',\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::OPEN,\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::url(fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::accountUrl((int)$d->server_id))));
        // Staff who may confirm see the first blocking line here, or the confirm step; it describes the muted head action.
        if (\Paymenter\Extensions\Servers\Domains\Admin\Actions\DepartureConfirm::allowed()) {
            $block=\Paymenter\Extensions\Servers\Domains\Admin\Actions\DepartureConfirm::preview($d)['block'];
            if ($block!==null) {
                [$state,$text,$links]=\Paymenter\Extensions\Servers\Domains\Admin\Actions\DepartureConfirm::line($block,$d);
                $step=Row::make('Departure check',Value::state($state,Reader::Staff,$text))->actions(...array_map(fn($l)=>Sheet::link(...$l),$links));
            } else {
                $step=Row::make('Departure check',Value::fact($fact::entered('Next step: check '.$registrar.', then confirm transferred away'),"Rows that say “on confirm” show what Confirm changes. Confirming can't be undone."))
                    ->actions(Sheet::link('departure_registrar',\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::OPEN,\Paymenter\Extensions\Servers\Domains\Admin\Support\Facts::url(fn()=>\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::accountUrl((int)$d->server_id))));
            }
        }
        // Name carries the re-entry fact, so it stays on the page when a block replaces the step.
        $outcome=\Paymenter\Extensions\Servers\Domains\Admin\Actions\DepartureConfirm::allowed()?array_values(array_filter(array_intersect_key(\Paymenter\Extensions\Servers\Domains\Admin\Actions\DepartureConfirm::rows($d),['name'=>1,'email'=>1]))):[];
        return [$step->key('row-departure-next-step'),Row::make('First read',$first)->key('row-first-read'),Row::make('Recheck',$recheck)->actions($this->cachedActions['check_departure']??$this->check_departureAction()),Row::make('Public registry',$registryValue),...$outcome];
    }
    /** The rail: what happened to the domain. A title opens its request. */
    protected function rail(): array
    {
        $d=$this->getRecord();
        $entries=array_map(static function(array $entry): array {
            $invoice=$entry['invoice'];
            return [...$entry,'url'=>$entry['request']===null?null:Facts::url(static fn()=>OperationResource::getUrl('view',['record'=>$entry['request']])),
                'invoice'=>$invoice===null?null:[$invoice->number?:'Proforma #'.$invoice->id,InvoiceResource::canEdit($invoice)?Facts::url(static fn()=>InvoiceResource::getUrl('edit',['record'=>$invoice->id])):null]];
        },DomainHistory::entries($d,$this->edits()['reads']??DomainStateInputs::one($d),Reader::Staff));
        if ($entries===[]&&!$d->operations()->exists()) { return []; }
        $url=Facts::requestsUrl((int)$d->id);
        return [Section::make('History',[Partial::make('domains::components.history',['entries'=>$entries,'shown'=>8,'staff'=>true])])
            ->link(Sheet::button(Action::make('registrar_requests')->label('Registrar requests')->url($url)->visible($url!==null)))];
    }
    /** Every open account hold in Billing, the first as its notice, each with Release hold when this reader may release it. @return list<Row> */
    private function accountHolds(Domain $d): array
    { return \Paymenter\Extensions\Servers\Domains\Admin\Actions\AccountMoneyHoldActions::notices($d,fn(string $name)=>($a=$this->cachedActions[$name]??null)?->isVisible()?$a:null); }
    /** The notice that says why changes are held, so the rows it blocks point to it. */
    private ?Row $heldNotice=null;
    /** One line of the notice under the head. The head already has the domain's own state, so only another one is named here. */
    private function leading(int $i, State $state, mixed $text, ?Action $link): ?Row
    {
        if (($line=RegistrarRows::sentence($text))===null) { return null; }
        $link=$link===null?null:Sheet::button($link);
        return $state===$this->headState()?Row::noticeText('status-'.$i,Value::fact(Fact::entered($line)),$link):Row::notice('status-'.$i,Value::state($state,Reader::Staff,$line,'domain-'.$this->getRecord()->id.'-status-'.$i),$link);
    }
    /** The request that holds changes, in its own word: Checking or Delayed while its checks are scheduled, Under review once
     * staff must record the registrar's answer. Names both held sections and links the request. */
    private function requestHold(Domain $d, ?int $request): ?Row
    {
        $op=$request===null?null:\Paymenter\Extensions\Servers\Domains\Models\Operation::find($request);
        if ($op===null) { return null; }
        $op->setRelation('domain',$d);
        $url=\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices::requestUrl(['request'=>$op->id]);
        $link=$url?Sheet::go('held_request','Open request #'.$op->id,$url):null;
        $what=['renew'=>'the renewal','register'=>'the registration','transfer'=>'the transfer'][$op->action]??'request #'.$op->id;
        $who=\Paymenter\Extensions\Servers\Domains\Staff\Requests\PaidUncertainty::registrar($op);
        $held='DNS and registration changes wait until ';
        $stand=\Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestFacts::answerState($op); $next=null;
        if ($stand==='checking') {
            $next=\Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::status($op)['next_at']??null;
            $state=\Paymenter\Extensions\Servers\Domains\Staff\Requests\PaidUncertainty::waitState($op);
            $line=$held.$who.' confirms '.$what.'.';
        } elseif ($stand!==null) { $state=State::UnderReview; $line=$held.$who.'’s answer on '.$what.' is recorded.'; }
        else { $state=State::UnderReview; $line=$held.'request #'.$op->id.' is checked.'; }
        // The next check is a time, so it goes on the staff line under the reason, not in it.
        $value=Value::state($state,Reader::Staff,$line,'domain-'.$d->id.'-hold');
        return Row::notice('request-hold',$next?$value->next((int)$next,'Next request check'):$value,$link);
    }
    /** What the domain's state waits for: the notice's cause and links, else the hold, else the status step unless the line under the slots says it. A change the page stopped following says so here too.
     * $readNotice: the read notice's title is its own item, so DomainRows::notice puts a failed read's cause in its place alone. @return list<array{0:State,1:mixed,2:?Action}> */
    private function statusItems(bool $requestLinked, bool $readNotice=false): array
    {
        $d=$this->getRecord(); $status=$this->status(); $notice=$this->notice(); $held=$this->edits()['request'];
        $word=$this->headState();
        $items=[];
        if ($notice!==null) {
            $request=DomainNotices::headRequest($d,$status,$held,$notice);
            if (($notice['resume']??false)&&$request&&!$held&&!$requestLinked) { $notice['action']=['label'=>'Check request #'.$request,'url'=>\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices::requestUrl(['request'=>$request])]; }
            if ($d->adoptionPending() && Staff::can(Staff::ADOPT_PREVIEW)) {
                $notice['action'] ??= ['label'=>'Import domains','url'=>DomainResource::getUrl('adopt')];
            }
            $links=array_values(array_filter([$notice['action']??null,$notice['link']??null],fn(?array $l)=>$l!==null&&($l['url']??null)!==null));
            if (($next=DomainDecisions::nextStep($notice['title']??null))!==null) { $notice['title']=$next; }
            $state=match($notice['tone']??null){'danger'=>$next!==null?State::CouldntRead:State::Failed,'warning'=>$word->tone(Reader::Staff)===\Paymenter\Extensions\Servers\Domains\Presentation\Tone::Attention?$word:State::NeedsReview,default=>$word};
            $action=($notice['sync']??false)?Sheet::button($this->getAction('sync_now',false)):(isset($links[0])?Sheet::link('notice_link',$links[0]['label'],$links[0]['url']):null);
            if ($notice['restart']??false) {
                $resume=$this->getAction('resume_observation',false);
                if ($resume?->isVisible()) { $action=$resume; }
                else { $notice['body']=trim(($notice['body']??'').' '.StaffDomainSync::restart($d,false)); }
            }
            $state=($notice['resume']??false)?($this->familyState()['notice']??$state):$state;
            if (!$readNotice) { $items[]=[$state,implode(' ',array_filter([$notice['title']??null,$notice['body']??null])),$action]; }
            else { $rest=trim((string)($notice['body']??'')); $items[]=[$state,(string)($notice['title']??''),$rest===''?$action:null]; if ($rest!=='') { $items[]=[$state,$rest,$action]; } }
        } elseif ($held===null&&!isset($this->underSlots()['request'])) {
            $step=$this->headLine()['step']; $due=$this->facts()['Next invoice']['due']??null;
            if ($due&&$step===RequestStatus::earlyRenewal($due)||in_array(DomainDecisions::statusLine($status),StaffDomainStatus::OWN,true)) { $step=null; }
            if ($step!==null) { [$line,$link]=RegistrarRows::line($step,'status_link'); if ($line!==null) { $items[]=[$word,$line,$link]; } }
        }
        return $items;
    }
    /** Section-specific notices. @return array<string,list<array{0:State,1:mixed,2:?Action}>> */
    private function noticeItems(Domain $d, bool $late, ?string $heldIn): array
    {
        // Nothing is left to change on a domain that ended, so it says no hold.
        $out=[]; $edits=$this->edits(); $heldIn=DomainDecisions::ended($d)?null:$heldIn;
        if(Staff::can('admin.domains.fund')||Staff::can(Staff::COSTS)){foreach($d->operations()->where('state','held')->get() as $op){
            try{if($message=\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryCosts::message($op,Staff::can(Staff::COSTS)&&Staff::can('admin.domains.fund')&&Staff::can('admin.domains.manage'))){
                if(!Staff::can(Staff::COSTS)){$message='Registrar cost approval is needed. Ask staff with access to domain costs to review it.';}
                $out['Registration'][]=[State::ActionRequired,$message,null];
            }}
            catch(\Throwable){$out['Registration'][]=[State::CouldntRead,'Registrar cost details are unavailable.',null];}
        }}
        $sync=SyncDomainRecords::result($d);
        if (!$late&&$sync!==null&&!in_array($sync['title'],['Domain synced','Sync retry scheduled'],true)){
            $out[self::HELD_SECTION][]=[State::NeedsReview,trim($sync['title'].'. '.RegistrarRows::sentence($sync['body']??null)),null];
        }
        $syncing=$this->syncPending();
        $progress=$syncing?($this->slowSync(app(Clock::class)->now()->getTimestamp())?'Sync is taking longer than usual.':'Sync in progress.'):($this->syncRetryAt()!==null?'Sync will retry automatically.':null);
        if ($progress!==null) { $out[self::HELD_SECTION][]=[$syncing?State::Checking:State::Queued,$progress,null]; }
        if ($heldIn!==null&&$edits['note']!==null&&(!$late||$edits['note']!==DomainEditActions::HELD)) {
            // A plain note is text: the notice escapes it once when it draws it.
            [$line,$link]=RegistrarRows::line($edits['note'],'held');
            $out[$heldIn][]=[State::UnderReview,$line,$link];
        }
        // The account's switch is off: its own word, the step, and the page that holds the switch.
        if ($heldIn!==null&&($edits['paused']??null)!==null) { $out[$heldIn][]=[State::OrdersPaused,$edits['paused'],($url=$this->facts()['Registrar']['url']??null)?Sheet::link('paused_account',\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::OPEN,$url):null]; }
        return $out;
    }
    /** Facts that come from the registrar read. */
    private const READ_FACTS=['Contacts','Nameservers','Glue records','DNS records','In registrar account','Transfer lock','WHOIS privacy','Email auth code','Registrar auto-renew'];
    private function recordsLate(Domain $d): bool
    { return !DomainDecisions::ended($d)&&$this->familyState()['notice']!==null; }
    /** DNS: when the registrar was read, any departure check, then its rows. Null for a cancelled order with nothing at the registrar to show. @param array<string,Row> $records */
    private function recordFamilies(array $records, ?Row $notice): ?Section
    {
        $state=$this->familyState();
        $head=Partial::make('domains::management.record-families',['recordFamilies'=>$state,'staff'=>true,'headOnly'=>true,'readScheduling'=>!DomainDecisions::ended($this->getRecord()),'summarised'=>$this->recordsLate($this->getRecord()),'departure'=>$this->departureSuspected()],'record-families-head');
        $rows=array_filter($records,fn(string $label)=>in_array($label,DomainDecisions::SECTIONS[self::HELD_SECTION],true)&&$this->sheet()->shows(self::ROWS[$label]),ARRAY_FILTER_USE_KEY);
        if (($state['cancelled_without_records']??false)&&!$notice&&!$rows) { return null; }
        return Section::make(self::HELD_SECTION,[...($notice?[$notice]:[]),$head,...($this->departureSuspected()?$this->departureCheck():[]),...array_values($rows)]);
    }
    /** One row per registrar record family, by label: its saved values, its DNSSEC state, its read state and its edit buttons. @return array<string,Row> */
    private function familyRows(Domain $d, array $facts, array $edits): array
    {
        $state=$this->familyState();$rows=[];
        // Nothing is at the registrar yet: the head says so once, with no row per record.
        if (($state['not_at_registrar']??null)!==null) { return []; }
        $own=array_intersect_key($facts,array_flip([...DomainDecisions::SECTIONS[self::HELD_SECTION],'Contacts']));$own['DS records']=\Paymenter\Extensions\Servers\Domains\Presentation\DsState::staff($d,$state['initial_read_pending']);
        foreach (($state['cancelled_without_records']??false)?[]:$state['rows'] as $family) {
            // The settings family has no value of its own: its rows are the settings, each with the day it was last confirmed.
            if (in_array($family['kind'],['srv','flags'],true)) { continue; }
            $label=$family['label'];$fact=$own[$label]??null;
            $rows[$label]=$this->familyRow($family,$fact,$fact!==null&&$label!=='DS records'?$this->side($label,$fact,$edits,null):[]);
        }
        foreach (array_diff_key($own,$rows) as $label=>$fact) { $rows[$label]=$this->row($label,$fact,$label==='DS records'?[]:$this->side($label,$fact,$edits,null)); }
        return array_replace(array_intersect_key(array_flip(DomainDecisions::SECTIONS[self::HELD_SECTION]),$rows),$rows);
    }
    /** One registrar records read per render, shared by the records section and the Last sync row. */
    private ?array $families=null;
    private function familyState(): array
    { return $this->families??=RecordFamilies::read($this->getRecord(),app(Clock::class)->now()); }
    /** The read times the records head says (record-families partial), which the rows below then leave out. */
    private function shownReads(): array { return [$this->recordsLate($this->getRecord())?null:$this->familyState()['at'],$this->familyState()['last_complete_at']]; }
    /** A family row: the saved value with the family's read state under it when the read is not complete. */
    private function familyRow(array $family, ?array $fact, array $side): Row
    {
        if ($family['kind']==='contacts' && $family['state']==='complete' && !$family['read_failed']
            && ($missing=\Paymenter\Extensions\Servers\Domains\Management\Contacts\SavedContacts::missing($this->getRecord()))) {
            $fact['value']=Value::state(State::ActionRequired,Reader::Staff,\Paymenter\Extensions\Servers\Domains\Presentation\MissingContacts::text($missing));
        }
        if ($family['moving']??false) { return DomainRows::row($family['label'],['value'=>Value::state(State::Checking,Reader::Staff)])->named('dns'); }
        // With nothing saved yet, a read on its way says Checking, as the customer's row does. Saved data that can't be read keeps its next step, and a change that failed keeps its text.
        $checking=in_array($fact['value']??null,[null,\Paymenter\Extensions\Servers\Domains\Presentation\Missing::NOT_READ],true)&&!in_array($fact['sub']??null,[DomainDecisions::CHECK_KEY,DomainDecisions::LATER],true)&&empty($fact['stopped'])&&DomainRows::family($family)->waits();
        // DNS records have a line per place (RecordFamilies::lines), as the customer's row has. The registrar's line counts what it keeps unused while that count is current, and its Edit says where. A fact without a count says why under its name. A domain we are checking keeps its own words.
        $unused=in_array($family['host']??null,['ours','hosting','other'],true)&&!$this->departureSuspected();
        $under=$unused?(isset($fact['saved'])&&!$this->familyState()['read_overdue']?$fact['total']:null):($fact['total']??$fact['sub']??null);
        $lines=$this->departureSuspected()?[]:RecordFamilies::lines($family,$under);
        if ($fact===null||$checking||$family['read_failed']||$unused||$lines||($family['state']==='unsupported'&&!isset($fact['progress'])&&!isset($fact['saved']))) {
            foreach ($lines as &$line) {
                if ($line['key']==='ours') { $line['control']=$this->hostingLink(); }
                if ($line['key']==='registrar'&&$unused) { foreach ($side as $action) { if ($action->getLabel()==='Edit') { $action->label((($fact['saved']??null)===0?'Add':'Edit').' at '.$line['name']); } } }
            }
            return $this->row($family['label'],['value'=>DomainRows::family($family,$this->shownReads()),'progress'=>$fact['progress']??null,'unused'=>$unused,'lines'=>$lines],$side);
        }
        if ($family['kind']==='dns'&&$family['state']==='complete') { $fact['asOf']=$family['at']; }
        if (($fact['asOf']??null)===$this->familyState()['at']) { unset($fact['asOf']); }
        if ($family['limited']??false) { return $this->row($family['label'],[...$fact,'value'=>DomainRows::family($family,$this->shownReads())],$side); }
        $row=$this->row($family['label'],$family['state']==='complete'?[...$fact,'read'=>'complete']:$fact,$side);
        if (!in_array($family['state'],['complete','unknown'],true)&&!isset($fact['progress'])&&!isset($fact['saved'])&&!in_array($fact['tone']??null,['danger','warning'],true)) { $row->result(DomainRows::family($family,$this->shownReads())); }
        return $row;
    }
    /** A row's actions: its edits or its link. Renewal draws the page's own actions. @return list<Action> */
    private function side(string $label, array $fact, array $edits, ?Action $review): array
    {
        if ($label==='Renewal') {
            $name=$this->sheet()->action('auto_renew');
            return [...($name===null?[]:[$this->cachedActions[$name]]),...($review?[$review]:[])];
        }
        if ($label==='Open alerts') { return $review?[$review]:[]; }
        if ($this->departureSuspected()&&in_array($label,['Transfer lock','Email auth code','Contacts','Nameservers'],true)) { $this->blocked[$label]=true; return [Sheet::button(Action::make('paused_'.md5($label))->label(self::blockedLabel($label,$fact)))]; }
        $side=array_map(fn(Action $action)=>in_array($action->getLabel(),['Edit','Change'],true)?Sheet::edit($action,$label):Sheet::button($action),$this->sheet()->action(self::ROWS[$label]??'')!==null?$edits['rows'][$label]??[]:[]);
        if (in_array($label,['Contacts','DNS records'],true)) {
            foreach ($side as $edit) {
                $url=Facts::url(fn()=>DomainResource::getUrl('settings',['record'=>$this->getRecord(),'kind'=>substr($edit->getName(),5)]));
                if ($url) { $edit->url($url); }
            }
        }
        if ($side===[]&&$edits['held']&&in_array($label,self::BLOCKED,true)) { $side[]=Sheet::button(Action::make('held_'.md5($label))->label(self::blockedLabel($label,$fact))); $this->blocked[$label]=true; }
        if ($fact['url']&&isset(DomainDecisions::LINKS[$label])&&!in_array($label,['Service','Registrar'],true)) { $side[]=Sheet::button(Sheet::link('open_'.md5($label),'View',$fact['url']))->extraAttributes(['aria-label'=>DomainDecisions::LINKS[$label]]); }
        return $side;
    }
    /** Rows whose button stays, blocked, while changes are held. */
    private array $blocked=[];
    /** A blocked button keeps the label the real one would have. */
    public static function blockedLabel(string $label, array $fact): string
    { return match ($label) { 'Transfer lock'=>DomainEditActions::lockLabel(['On'=>true,'Off'=>false][$fact['value']]??null),'Email auth code'=>'Email code',default=>'Edit' }; }
    /** Row keys whose words differ on the page: they read as the customer's rows do. */
    private const SHOWN=['DS records'=>'DNSSEC','Renewal'=>'Auto-renew','Email auth code'=>'Auth code'];
    private function row(string $label, array $fact, array $side): Row
    {
        $waiting=$fact['progress']['waiting']??false;
        $key=['Transfer lock'=>'locked','WHOIS privacy'=>'privacy','Registrar auto-renew'=>'auto_renew'][$label]??null;
        if ($key) { $fact['confirmed']=$this->familyState()['switches'][$key]??null; $fact['shownReads']=$this->shownReads(); }
        $name=self::ROWS[$label]??self::STAFF_ROWS[$label]??(array_search($label,DomainSlots::ROWS,true)?:null);
        $stopped=$name==='dns'&&$this->departureSuspected()&&\Paymenter\Extensions\Servers\Domains\Admin\Actions\DepartureConfirm::allowed()?DepartureChecks::dnsStopped($this->getRecord()):null;
        if ($stopped!==null) { $stopped.=" Confirm doesn't change DNS."; }
        if ($name==='dns' && ($stopped!==null || $waiting || !$side || isset($this->blocked[$label]))) {
            try { $proof=ReadProjection::confirmed($this->getRecord(),app(Clock::class)->now()); }
            catch (\Illuminate\Contracts\Encryption\DecryptException) { $proof=[]; }
            $section=['inventory'=>$proof['dns']['value']??[],'unavailable'=>true,'historical_at'=>$this->familyState()['read_failed']?($proof['dns']['at']??null):null];
            $inventory=RecordFamilies::dnsInventory($section,$proof['srv']['value']??[]);
            if ($inventory) {
                $reason=$this->departureSuspected()?'No longer in this registrar account':null;
                $count=count($inventory);
                if ($reason!==null&&!($fact['unused']??false)) {
                    $line=$count.($count===1?' record':' records').' · '.$reason;$old=$fact['value'];
                    $fact['value']=$old instanceof Value?Value::fact(Fact::words($line),$old->sub,$old->subAt):$line;
                }
                $view=Sheet::button(Action::make('view_dns')->label('View')->extraAttributes(['aria-label'=>'View '.$label])->modalHeading('Last confirmed DNS records')->modalDescription($stopped)->modalSubmitAction(false)->modalCancelActionLabel('Close')
                    ->modalContent(function()use($section,$inventory){ Staff::requireView(); return view('domains::management.dns-inventory',compact('section','inventory')); }));
                return DomainRows::row($label,$fact,[$view],besideAction:true)->named($name,'view_dns');
            }
        }
        $row=DomainRows::row($label,$fact,$side,$label==='Open invoice'?DomainSlots::invoiceLabel($fact):$fact['label']??self::SHOWN[$label]??null)->named($name,$name===null?null:$this->sheet()->action($name));
        if ($this->departureSuspected()) { if (in_array($label,['Nameservers','Contacts'],true)) { return $row->blocked('Paused while we check this domain.'); }
            // Phase B: nothing serves registrar DNS once the registry lists another registrar, so Edit is muted.
            if ($stopped!==null) { return $row->blocked($stopped); } if ($label==='Renewal'&&($this->cachedActions['resume']??null)?->isVisible()) { return $row->blocked('Auto-renew can turn on once this domain is back in our registrar account.'); } }
        if (($this->blocked[$label]??false)) {
            if ($this->heldNotice!==null) { $row->blockedBy($this->heldNotice); } else { $row->blocked((string)$this->edits()['held']); }
        }
        return $row;
    }
    /** Staff's way to the hosting that keeps the domain's DNS, for those who may open its service: the control panel the customer gets, or the service itself when it has none or is suspended. */
    private function hostingLink(): ?\Illuminate\Contracts\Support\Htmlable
    {
        $hosting=$this->familyState()['hosting']??null;
        if ($hosting===null||($service=Facts::serviceUrl($hosting->id))===null) { return null; }
        $panel=RecordFamilies::panel($hosting);
        return Sheet::button(($panel['external']??false)?Sheet::link('control_panel',$panel['label'],$panel['sign_in']??$panel['url'],true)->postToUrl(isset($panel['sign_in']))->extraAttributes(isset($panel['sign_in'])?['formtarget'=>'_blank']:[]):Sheet::link('view_hosting','View hosting',$service));
    }
}
