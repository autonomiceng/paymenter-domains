<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Holdings;
use Filament\Actions\Action;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{DepartureConfirm, DomainEditActions};
use Paymenter\Extensions\Servers\Domains\Admin\Resources\DomainResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\{Facts, RegistrarRows, Sheet};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ContactCheck, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck;
use Paymenter\Extensions\Servers\Domains\Presentation\{DomainPage, DomainStatus, Fact, Reader, RecordFamilies, RequestStatus, StaffTime, State, Tone};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{PaidUncertainty, RequestFacts};
/** What a domain waits for, line by line, each with the one link that settles it. This is the only place that decides it: the domain
 * page (notice()) and a host's page about the service (said()) give the same text. */
final class PageNotice
{
    public const NEXT='Next request check';
    private array|false|null $own=false;
    private ?array $head=null;
    /** The page's values, each read once per request. $facts: its rows, read only when a line asks about an invoice. $action: its buttons by name, absent away from the page. */
    public function __construct(private readonly Domain $d, private readonly array $status, private readonly array $edits, private readonly ?array $notice,
        private readonly array $records, private readonly \Closure $facts, private readonly ?\Closure $action=null) {}
    /** The notice away from the domain page. */
    private static function away(Domain $d): self
    {
        $records=RecordFamilies::read($d,app(Clock::class)->now()); $notice=DomainNotices::notice($d,$records); $edits=DomainEditActions::for($d);
        // A read that is late or tries again runs by itself, so only the money beside it asks for staff.
        if (($notice['resume']??false)&&(($notice['retry']??false)||$records['notice']!==State::Failed)) { $notice=DomainNotices::paymentNotice($d); }
        // This one links the service, where the reader is.
        if (($notice['title']??null)===DomainNotices::NEAR_DUE) { unset($notice['action']); }
        return new self($d,DomainDecisions::status($d),$edits,$notice,$records,fn()=>DomainDecisions::for($d,$notice,$records,null,$edits));
    }
    /** The notice for a host's page, with its first link. The domain page has a stopped read and the request beside it in their sections, so here they follow while nothing before them has a link. Null while nobody has to act.
     * @return ?array{text:string,link:?array{label:string,url:string}} */
    public static function said(Domain $d): ?array
    {
        $page=self::away($d); $lines=$page->lines(); $said=self::together($lines);
        foreach ($page->sectionLines() as $line) { if (isset($said['action'])) { break; } $said=self::together($lines=[...$lines,$line]); }
        if ($said===null) { return null; }
        $action=$said['action']; $text=$said['text'];
        if ($next=$said['next']) { $text.=' '.self::NEXT.' '.$next->text.'.'; }
        return ['text'=>$text,'link'=>$action===null?null:['label'=>(string)$action->getLabel(),'url'=>(string)$action->getUrl()]];
    }
    /** The first action takes priority. A scheduled check keeps its time beside another step.
     * @return ?array{text:string,action:?Action,next:?Fact} */
    public function notice(): ?array { return self::together($this->lines()); }
    /** @param list<array{0:State,1:mixed,2:?Action,3?:?int}> $lines */
    private static function together(array $lines): ?array
    {
        $text=[]; $action=$next=null;
        foreach ($lines as $line) {
            $words=trim(html_entity_decode(strip_tags((string)RegistrarRows::sentence($line[1])),ENT_QUOTES|ENT_HTML5));
            if ($words==='') { continue; }
            $text[]=$words;
            $action??=$line[2];
            if (isset($line[3])) {
                $next=Fact::next($line[3]);
                if (!$next->instant) { $text[]=self::NEXT.' '.lcfirst($next->text).'.'; $next=null; }
            }
        }
        return $text===[]?null:['text'=>implode(' ',$text),'action'=>$action,'next'=>$next];
    }
    /** What the notice is made of, in order. A hold whose checks still run asks nobody to act, so it is not a notice of its own. @return list<array{0:State,1:mixed,2:?Action,3?:?int}> */
    private function lines(): array
    {
        $own=$this->own(); $hold=$this->hold()??$this->waiting();
        $lines=[...($own?[[$this->state(),$own['text'],$own['link']]]:[]),...$this->steps(isset($this->requestLine()[2]))['page']];
        return $hold&&($lines||$this->asks($hold[0]))?[...$lines,$hold]:$lines;
    }
    /** Without an expiry date the open request that waits for staff is the way to one, even while it holds no changes. One still running is not. @return ?array{0:State,1:string,2:?Action} */
    private function waiting(): ?array
    {
        if ($this->status['step']!==StaffDomainStatus::NO_EXPIRY||$this->suspected()) { return null; }
        $op=$this->d->operations()->withAcquisitionStep()->whereIn('state',[...StaffDomainStatus::MOVING,'held','uncertain'])->latest('id')->first();
        if ($op===null||($line=RequestFacts::status($op,d:$this->d))['tone']!=='warning') { return null; }
        $url=DomainNotices::requestUrl(['request'=>$op->id]);
        return [State::UnderReview,$line['reason']??RequestStatus::UNCONFIRMED,$url?Sheet::go('waiting_request','Check request #'.$op->id,$url):null];
    }
    /** @return list<array{0:State,1:mixed,2:?Action}> */
    private function sectionLines(): array
    {
        $request=$this->requestLine(); $section=$this->steps(isset($request[2]))['section'];
        if (!$this->readStopped()) { return [...($request?[$request]:[]),...array_values(array_filter($section,fn(array $line)=>$this->asks($line[0])))]; }
        $words=implode(' ',array_map(fn(array $line)=>(string)RegistrarRows::sentence($line[1]),$section));
        $read=[$this->state(),(str_starts_with($words,'Sync stopped')?'':'Sync stopped. ').$words,last($section)[2]];
        // The page has another open alert on its own row.
        $alert=!$request&&!$this->hold()&&!$this->reminderOnRow()&&$this->status['act']&&!in_array($this->status['alert'],[null,'observation_review','acquisition_late_money'],true)?[[$this->state(),$this->status['step'],null]]:[];
        return [...($request?[$request]:[]),...$alert,$read];
    }
    /** During contact verification a failed reminder stays beside its review action on Auto-renew. */
    private function reminderOnRow(): bool
    { return isset($this->status['owner'])&&in_array($this->status['alert'],['template_failed','reminder_failed'],true); }
    public function state(): State { return State::forKey((string)($this->status['key']??''))??State::UnderReview; }
    private function suspected(): bool { return DomainNote::suspected($this->d)===true; }
    public function late(): bool { return !DomainDecisions::ended($this->d)&&$this->records['notice']!==null; }
    /** A read that stopped. Its notice stands in the section of what couldn't be read. */
    public function readStopped(): bool { return !$this->suspected()&&$this->late()&&($this->notice['resume']??false); }
    /** Whether a line in this state asks staff to act. Work that runs by itself does not. */
    private function asks(State $state): bool
    { return match($state->tone(Reader::Staff)){Tone::Attention,Tone::Failed=>true,Tone::Progress=>false,default=>(bool)$this->status['act']}; }
    public function head(): array { return $this->head??=DomainNotices::head($this->d,$this->status,$this->edits['request'],$this->notice); }
    /** What leads, which the sheet does not say again: a suspected departure, else the owner's contact step, else the domain's own step past expiry, else a renewal the registrar has not confirmed, with its request.
     * A read that stopped never takes the own step's place. Late money (alone, or with its invoice on a read notice) does, and an invoice the
     * customer can pay is the renewal on offer, so then nobody is sent to the registrar to ask. @return ?array{text:string,link:?Action,request?:true} the words and the one link that settles them. request: that link is the request the status names */
    public function own(): ?array
    {
        if ($this->own!==false) { return $this->own; }
        if ($this->suspected()) { return $this->own=['text'=>DomainNote::DEPARTURE,'link'=>$this->departure()]; }
        $held=$this->edits['request']; $notice=$this->notice; $step=DomainDecisions::statusLine($this->status);
        $past=($notice===null||($notice['resume']??false)&&!array_key_exists('invoice',$notice))&&in_array($step,StaffDomainStatus::OWN,true)&&(($this->facts)()['Open invoice']['action']??null)!=='pay'?$step:null;
        $owner=$this->owner();
        if ($owner&&$this->verification()||$past) { return $this->own=$owner??['text'=>$past,'link'=>null]; }
        $op=$held||!($id=$this->status['request'])?null:Operation::find($id);
        $url=$op?->action==='renew'&&$op->state==='uncertain'?DomainNotices::requestUrl(['request'=>$op->id]):null;
        if ($url===null&&$owner) { return $this->own=$owner; }
        return $this->own=$url===null?null:['text'=>'Renewal under review.','link'=>Sheet::link('under_review','Check request #'.$op->id,$url),'request'=>true];
    }
    /** The button that settles a suspected departure on its page: ask the registrar again, then confirm. */
    private function departure(): ?Action
    {
        $action=$this->action?->__invoke(DepartureConfirm::ready($this->d)?'confirm_departure':'check_departure');
        return $action?->isVisible()?$action:null;
    }
    /** The owner's contact step for staff to pass on, by its deadline, with the contact form when new details settle it. @return ?array{text:string,link:?Action} */
    private function owner(): ?array
    {
        // A registrar suspension can have no cause we know, and still say whom to ask.
        $check=$this->verification(); $owner=$this->status['owner']??null;
        $text=DomainPage::verification($check,Reader::Staff)??($owner===null?null:StaffDomainStatus::sentence($owner));
        if ($text===null) { return null; }
        if ($due=StaffTime::day($check['due']??null)) { $text=rtrim($text,'.').' before '.$due.'.'; }
        $contacts=(ContactCheck::of($check)===ContactCheck::UpdateContacts||$owner===DomainStatus::STATES['contacts_incomplete'][1])&&!empty($this->edits['rows']['Contacts']);
        $url=$contacts?Facts::url(fn()=>DomainResource::getUrl('settings',['record'=>$this->d,'kind'=>'contacts'])):null;
        return ['text'=>$text,'link'=>$url===null?null:Sheet::link('edit_contacts_now','Edit contacts',$url)];
    }
    /** What the registrar says about the contact email, while the state is about it. */
    public function verification(): array
    { return in_array($this->state(),[State::ActionRequired,State::Suspended],true)?ObservationRecords::verification($this->d):[]; }
    /** The request beside a stopped read: the read's notice has its own button, so the request gets its own line unless the leading line links it. */
    public function request(): ?array
    { return $this->readStopped()&&!$this->edits['request']&&$this->status['request']&&!isset($this->own()['request'])?$this->status:null; }
    /** @return ?array{0:State,1:mixed,2:?Action} */
    public function requestLine(): ?array
    { return ($status=$this->request())===null?null:[State::NeedsReview,...RegistrarRows::line(DomainNotices::stepHtml($status,false),'request_status')]; }
    /** The request that holds changes: Checking inside its normal time, else a job for staff. Names both held sections and links the request. @return ?array{0:State,1:string,2:?Action,3:?int} the last is its next check */
    public function hold(): ?array
    {
        if ($this->suspected()||($id=$this->edits['request'])===null||($op=Operation::find($id))===null) { return null; }
        $op->setRelation('domain',$this->d);
        $url=DomainNotices::requestUrl(['request'=>$op->id]);
        $link=$url?Sheet::go('held_request','Check request #'.$op->id,$url):null;
        if (RequestFacts::answerState($op)==='checking'&&($state=PaidUncertainty::waitState($op))===State::Checking) {
            $what=['renew'=>'the renewal','register'=>'the registration','transfer'=>'the transfer'][$op->action]??'request #'.$op->id;
            return [$state,'DNS and registration changes wait until '.PaidUncertainty::registrar($op).' confirms '.$what.'.',$link,RegistrarCheck::status($op)['next_at']??null];
        }
        return [State::UnderReview,'DNS and registration changes wait for request #'.$op->id.'.',$link,null];
    }
    /** What the domain's state waits for. What staff have to do stands in the page's notice; a stopped read and work that runs by itself stay in their section.
     * $requestLinked: another line already links the request the status names. @return array{page:list<array{0:State,1:mixed,2:?Action}>,section:list<array{0:State,1:mixed,2:?Action}>} */
    public function steps(bool $requestLinked): array
    {
        if ($this->suspected()) { return ['page'=>[],'section'=>[]]; }
        $steps=$this->step($requestLinked||isset($this->own()['request']));
        if ($this->readStopped()) { return ['page'=>[],'section'=>$steps]; }
        [$page,$section]=collect($steps)->partition(fn(array $line)=>$this->asks($line[0]))->map(fn($lines)=>$lines->values()->all())->all();
        return compact('page','section');
    }
    /** The notice's cause and links, else the hold, else the status step unless the leading line says it. A change the page stopped following says so here too.
     * A stopped read's title is its own item, so DomainRows::notice puts a failed read's cause in its place alone. @return list<array{0:State,1:mixed,2:?Action}> */
    private function step(bool $requestLinked): array
    {
        $d=$this->d; $status=$this->status; $notice=$this->notice; $held=$this->edits['request']; $word=$this->state();
        if ($notice===null) {
            if (isset($this->own()['request'])||$this->reminderOnRow()) { return []; }
            // The hold follows with its request, so the domain's own reason stands before it.
            $step=$held===null?$this->head()['step']:($status['act']?DomainNotices::stepHtml($status,false):null); $due=($this->facts)()['Next invoice']['due']??null;
            if ($step===null||$due&&$step===RequestStatus::earlyRenewal($due)||in_array(DomainDecisions::statusLine($status),StaffDomainStatus::OWN,true)) { return []; }
            [$line,$link]=RegistrarRows::line($step,'status_link');
            return $line===null?[]:[[$word,$line,$link]];
        }
        $request=DomainNotices::headRequest($d,$status,$held,$notice);
        if (($notice['resume']??false)&&$request&&!$held&&!$requestLinked) { $notice['action']=['label'=>'Check request #'.$request,'url'=>DomainNotices::requestUrl(['request'=>$request])]; }
        if ($d->adoptionPending() && Staff::can(Staff::ADOPT_PREVIEW)) { $notice['action'] ??= ['label'=>'Import domains','url'=>DomainResource::getUrl('adopt')]; }
        $links=array_values(array_filter([$notice['action']??null,$notice['link']??null],fn(?array $l)=>$l!==null&&($l['url']??null)!==null));
        if (($next=DomainDecisions::nextStep($notice['title']??null))!==null) { $notice['title']=$next; }
        $state=match($notice['tone']??null){'danger'=>$next!==null?State::CouldntRead:State::Failed,'warning'=>$word->tone(Reader::Staff)===Tone::Attention?$word:State::NeedsReview,default=>$word};
        $action=($notice['sync']??false)&&$this->action?Sheet::button(($this->action)('sync_now')):(isset($links[0])?Sheet::link('notice_link',$links[0]['label'],$links[0]['url']):null);
        if ($this->action===null) { if (($notice['sync']??false)||($notice['restart']??false)) { $notice['body']=trim(($notice['body']??'').' '.StaffDomainSync::stoppedStep($d,' on the domain')); } }
        elseif ($notice['restart']??false) {
            $resume=($this->action)('resume_observation');
            if ($resume?->isVisible()) { $action=$resume; }
            else { $notice['body']=trim(($notice['body']??'').' '.StaffDomainSync::restart($d,false)); }
        }
        if ($notice['resume']??false) { $state=$this->records['notice']??$state; }
        $rest=trim((string)($notice['body']??''));
        return $this->readStopped()?[[$state,(string)($notice['title']??''),$rest===''?$action:null],...($rest===''?[]:[[$state,$rest,$action]])]
            :[[$state,implode(' ',array_filter([$notice['title']??null,$notice['body']??null])),$action]];
    }
}
