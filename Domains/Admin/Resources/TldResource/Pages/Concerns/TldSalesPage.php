<?php
// Enom 444f31c TLD pricing layout; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\Concerns;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\TldHistory;
use Filament\Actions\Action;
use Filament\Navigation\NavigationItem;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Sheet;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsActions;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsRefusals;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{TldFacts, TldRegistrar};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\{RegistrarFacts, StaffSettingsReview as Review};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Head;
use Paymenter\Extensions\Servers\Domains\{Money\MoneyDisplay, Presentation\Reader, Presentation\State};
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferTerms;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** What both TLD tabs share: the sales actions, the head and the tab bar. The Overview and History pages each keep their own body. */
trait TldSalesPage
{
    use \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\Concerns\FollowsPrices;
    public string $reviewStamp='';
    /** Page names for the shared settings actions. Default pricing is edited in Domains > Settings, and saving prices publishes them. */
    private const LABELS=['seller'=>'Change registrar','override'=>'Edit prices'];
    public function mount(int|string $record): void
    {parent::mount($record);$this->reviewStamp=\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::stamp((int)$this->getRecord()->server_id,(int)$this->getRecord()->id);}
    protected function afterActionCalled(Action $action): void
    {
        parent::afterActionCalled($action);
        if($action->getName()==='seller'){
            $t=$this->getRecord();$seller=TldFacts::sellerId($t->tld);
            $target=$seller===null?null:\Paymenter\Extensions\Servers\Domains\Models\Tld::where('tld',$t->tld)->where('server_id',$seller)->value('id');
            if($target!==null&&(int)$target!==(int)$t->id){$this->redirect(TldResource::getUrl('view',['record'=>$target]));return;}
        }
        $this->refreshPrices();
    }
    protected function refreshPrices(): void
    {
        // Writers load their own models. Rebuild the page so the next change needs no reload.
        $t=$this->getRecord()->refresh();$this->reviewStamp=\Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview::stamp((int)$t->server_id,(int)$t->id);
        $this->sales=null;$this->snap=null;$this->start=null;$this->registrarChoices=null;$this->redraw();
    }
    /** @return array<string,Action> */
    private function settings(): array
    {
        $out=[];
        foreach(SettingsActions::make((int)$this->getRecord()->server_id,(int)$this->getRecord()->id,$this->reviewStamp) as $action){
            $label=self::LABELS[$action->getName()]??null;
            $out[$action->getName()]=$label?$action->label($label)->modalHeading($action->getName()==='override'?'Edit .'.$this->getRecord()->tld.' prices':$label)
                ->stickyModalFooter()->modalFooterActionsAlignment(\Filament\Support\Enums\Alignment::End):$action;
        }
        return $out;
    }
    /** The head: the sales state once, and the one action that makes the TLD sellable as the primary button. A registrar
     * fix sits on the Registrar for new orders row on pages that render it, and Start selling waits in More while it can't run. */
    private function tldActions(bool $sellerRow=false): array
    {
        $fix=$this->headFix();$start=$this->startSellingAction()->color($fix===null?'primary':'gray');$blocked=$this->sales()['reason']===TldFacts::NO_SELLER;
        // Every sales action is always registered; visibility picks the one that shows.
        return [...($blocked?[]:[$start]),$this->settings()['override']->color($fix==='override'?'primary':'gray'),
            Sheet::more([$sellerRow&&$fix==='seller'?null:$this->sellerAction(),$blocked?$start:null,$this->stopSellingAction()])];
    }
    /** The registrar choice, named for what it does now. The page keeps it, so the row button and More open one dialog. */
    public function sellerAction(): Action
    {
        $verb=match(true){$this->registrarBlocked()&&$this->snap()['seller']===null=>'Registrar choices',$this->sales()['reason']===TldFacts::NO_SELLER=>'Choose registrar',default=>'Change registrar'};
        return $this->settings()['seller']->label($verb)->modalHeading(fn(Action $action)=>($does=$action->getModalSubmitActionLabel()).($does===SettingsActions::REMOVE_SELLER?'?':''));
    }
    /** @return array{label:string,tone:string,reason:?string,invalid:bool,kind:?string} */
    private function sales(): array
    {
        if(!isset($this->sales)){$t=$this->getRecord();$snapshot=$this->snap();$this->sales=[...$snapshot['sales'],'invalid'=>(bool)($snapshot['invalid_rule']??false),'kind'=>$snapshot['invalid_rule_kind']??null];}
        return $this->sales;
    }
    private ?array $sales=null;private ?array $snap=null;
    private function snap(): array {return $this->snap??=TldFacts::pageSnapshot($this->getRecord(),Staff::requireView());}
    /** The fix that holds the primary spot: none while Start selling lifts a staff stop. */
    private function headFix(): ?string
    {
        if($this->staffStop()){return null;}
        $fix=$this->fix();
        if($fix==='seller'&&(!$this->registrarAlternative()||!TldFacts::canChangeSeller())){return null;}
        return $fix;
    }
    private ?array $registrarChoices=null;
    private function registrarChoices(): array
    {return $this->registrarChoices??=TldRegistrar::choices((int)$this->getRecord()->id);}
    private function registrarAlternative(): bool
    {
        return TldRegistrar::selectable($this->registrarChoices(),$this->snap()['seller']??null);
    }
    private function registrarBlocked(): bool
    {return $this->fix()==='seller'&&!$this->registrarAlternative();}
    /** Which head button fixes the reason a TLD is not for sale, when it is on this page. */
    private function fix(): ?string
    {
        $s=$this->sales();
        if($s['label']==='For sale'){return null;}
        // Edit prices can't repair the account's defaults or settings it can't read; the reason names where to.
        if($s['invalid']&&in_array($s['kind'],['account_defaults','unreadable'],true)){return null;}
        if($s['invalid']||in_array($s['reason'],['Below cost','Price missing','Prices not published'],true)){return 'override';}
        return in_array($s['reason'],[TldFacts::NO_SELLER,'Not offered by this registrar'],true)
            ||TldFacts::unsupported($s['reason'])?'seller':null;
    }
    /** Browser tabs keep the account, so two accounts' pages for one TLD never share a title. */
    protected function browserTitle(): ?string {$a=$this->account();return $a===null?null:'.'.$this->getRecord()->tld.' on '.$a;}
    /** The head: the TLD, its sales state, and the link that names where the reason is fixed. The reason itself is the
     * Sales notice, so the head says only the state. */
    protected function head(): Head
    {
        $t=$this->getRecord();$s=$this->sales();$reason=(string)$s['reason'];$a=$this->account();
        // Only the account for new orders is named in the title: on another account's row the name would read as the
        // registrar. That row names its account beside the state, so Not for sale reads as this account's state only.
        $selling=$a!==null&&($this->snap()['seller']??null)===(int)$t->server_id;
        $head=Head::make('.'.$t->tld.($selling?' on '.$a:''),Reader::Staff)->tag((bool)($this->snap()['demo']??false),false)
            ->state($this->saleState(),'tld-'.$t->id);
        if(!$this->snap()['unreadable']){$head->fact('Terms',\Paymenter\Extensions\Servers\Domains\Presentation\Fact::entered(TldFacts::terms($t)));}
        if($a!==null&&!$selling){$head->fact('Registrar account',\Paymenter\Extensions\Servers\Domains\Presentation\Fact::entered($a));}
        if($s['label']==='For sale'||$this->staffStop()){return $head;}
        if($url=$this->accountFix()??($reason===TldFacts::SALES_OFF?RegistrarFacts::accountUrl((int)$t->server_id,'sales'):null)){return $head->link(RegistrarFacts::OPEN,$url);}
        return $reason==='Over the cost limit'?$head->link('Change it in TLDs & pricing',\Paymenter\Extensions\Servers\Domains\Admin\Pages\WhatYouSell::salesUrl(['account'=>$t->server_id])):$head;
    }
    /** The account page, when the reason it isn't for sale is fixed there. The head links it once: no sentence under Sales and no second link on the account's own section. */
    protected function accountFix(): ?string
    { $s=$this->sales();return $s['label']!=='For sale'&&!$this->staffStop()&&$s['reason']===TldFacts::CHECK_ACCOUNT?RegistrarFacts::accountUrl((int)$this->getRecord()->server_id):null; }
    private function saleState(): State
    {
        $sales = $this->sales();

        return match (true) {
            $sales['label'] === 'For sale' => State::ForSale,
            $this->snap()['checking_sales'] ?? false => State::Checking,
            default => State::NotForSale,
        };
    }

    /** Why the TLD is not for sale, as the sentence the Sales notice says. Null while it is for sale. */
    private function saleReason(): ?string
    {
        $s=$this->sales();$reason=(string)$s['reason'];
        if($s['label']==='For sale'){return null;}
        if($this->staffStop()){return rtrim($reason,'.').'.';}
        if($this->registrarBlocked()){
            return rtrim($reason,'.').'. '.TldRegistrar::none(TldRegistrar::selectable($this->registrarChoices()));
        }
        if($this->fix()==='seller'&&$reason!==TldFacts::NO_SELLER&&!TldFacts::canChangeSeller()){
            return rtrim($reason,'.').'. '.TldFacts::ASK_SELLER;
        }
        // The head's link to the account is that step. Staff who can't open the account still read it here.
        if($reason===TldFacts::CHECK_ACCOUNT&&$this->accountFix()!==null){$reason='';}
        if(($this->snap()['selected']??false)&&!\Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldTerms::read($this->getRecord())&&!str_contains($reason,'registrar terms')){
            return ($reason===''?'':rtrim($reason,'.').'. ').(\Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldTerms::stale($this->getRecord())
                ?'Registrar terms are out of date.':"Registrar terms couldn't be read.");
        }
        return match($reason){
            ''=>null,
            // The Registrar for new orders row below gives the next step, so the notice only says why.
            TldFacts::NO_SELLER=>TldFacts::NO_SELLER.'.',
            TldFacts::SALES_OFF=>TldFacts::SALES_OFF.'. '.TldFacts::FIXES[TldFacts::SALES_OFF],
            default=>str_starts_with($reason,TldFacts::OTHER_SELLER.' ')?$reason.'. This account keeps its existing domains.':rtrim($reason,'.').'.'};
    }
    /** Sales reasons for a stop that Start selling lifts. */
    private const STAFF_STOPS=['Stopped by staff','Not sold by default'];
    /** Not for sale because of a stop Start selling lifts: staff stopped it or its renewals, or it isn't sold by
     * default. */
    private function staffStop(): bool
    {return in_array($this->sales()['reason'],self::STAFF_STOPS,true)&&$this->canStart();}
    private function mayChangeSales(): bool
    {return Staff::can(Staff::POLICY)&&Staff::can(Review::permission('tld_settings'));}
    /** A stop that Start selling can lift. */
    private function canStart(): bool {return $this->mayChangeSales()&&($this->start()['can']??false);}
    /** What Start selling saves (StaffCatalogue::start), and whether something it lifts is stopped. Read once per
     * saved sales state, so a refreshed record reads again. An unreadable TLD can't start. */
    private function start(): array
    {
        $t=$this->getRecord();$key=md5((string)$t->catalogue_intent.'|'.(string)$t->catalogue_facts);
        if(($this->start[0]??null)!==$key){
            try{
                $catalogue=StaffCatalogue::routed()??throw new \DomainException(\Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation::MESSAGE);
                $start=$catalogue->start($t);$on=static fn(string $key):bool=>(bool)$catalogue->setting($t,$key);
                $stopped=!$on('enabled')||!$on('renew')||array_filter($start['actions'],static fn(string $action):bool=>!$on($action))!==[];
                $start['can']=$stopped&&$start['actions']!==[]&&$start['block']===null;
            }catch(\Throwable){$start=['can'=>false,'actions'=>[]];}
            $this->start=[$key,$start];
        }
        return $this->start[1];
    }
    private ?array $start=null;
    /** Resume new orders admitted by the selected registrar. The TLD's own renewal stop clears too. */
    public function startSellingAction(): Action
    {
        $t=$this->getRecord();$server=(int)$t->server_id;$id=(int)$t->id;
        return Action::make('start_selling')->label('Start selling')->color('primary')->requiresConfirmation()->icon(null)->modalIcon('heroicon-o-play-circle')
            ->modalHeading('Start selling .'.$t->tld.'?')->modalSubmitActionLabel('Start selling')
            ->modalDescription(fn()=>$this->startDescription())
            // A saved price account is not a registrar choice. Staff must choose where new orders go.
            ->disabled(fn():bool=>$this->sales()['reason']===TldFacts::NO_SELLER)
            ->extraAttributes(fn():array=>$this->sales()['reason']===TldFacts::NO_SELLER?['aria-disabled'=>'true']:[])
            ->visible(fn():bool=>$this->canStart()||$this->mayChangeSales()&&$this->sales()['reason']===TldFacts::NO_SELLER)
            ->schema([Hidden::make('review_key')->default(fn()=>Review::ticket((int)auth()->id(),$server,$id,'tld_settings',$this->reviewStamp))])
            ->action(function(array $data)use($server,$id):void {
                $input=[];
                try{
                    $t=$this->getRecord()->fresh();
                    if((TldFacts::snapshot($t)['seller']??null)===null){Notification::make()->warning()->title('Choose a registrar for new orders.')->send();return;}
                    $start=(StaffCatalogue::routed()??throw new \DomainException(\Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation::MESSAGE))->start($t);
                    if($start['actions']===[]){throw new \DomainException('No acquisition actions to resume.');}
                    if($start['block']!==null){throw new \DomainException(OfferTerms::WIDENING_REQUIRED);}
                    $input=['min_years'=>1,'max_years'=>$start['years'],'sales'=>'start','verified'=>true];
                    app(StaffSettingsWrites::class)->run(new Review((int)auth()->id(),$server,$id,'tld_settings',(string)($data['review_key']??''),'Started selling from the TLD page.'),$input);
                    Notification::make()->success()->title('Change recorded')->body($this->keptTransferStop())->send();
                }catch(\Throwable $error){UnexpectedError::log($error,'start selling',$id);SettingsRefusals::refused($error,'tld_settings',$input,$server,$id)->send();}
            });
    }
    /** Start selling keeps a separate transfer stop. Say so, and name who can allow transfers in Change registrar. */
    private function keptTransferStop(): ?string
    {
        try{$stops=\Paymenter\Extensions\Servers\Domains\Catalogue\OfferState::decode($this->getRecord()->fresh()->catalogue_intent)['stops']??[];}
        catch(\Throwable){return null;}
        if(!is_array($stops)||!in_array('transfer',$stops,true)){return null;}
        return 'Transfers stay off. '.($this->settings()['seller']->isVisible()?'Allow them in More → Change registrar.':'Ask staff who can change the registrar.');
    }
    private function startDescription(): ?string
    {
        $actions=$this->start()['actions'];
        $orders=match($actions){
            ['register','transfer']=>'registrations and transfers',
            ['register']=>'registrations',
            ['transfer']=>'transfers',
            default=>null,
        };
        return $orders===null?null:'New '.$orders.' are set to sell once all availability checks pass, including registrar terms.'
            .$this->salePricesText($actions);
    }
    /** Annual retail prices for the actions this confirmation restores. */
    private function salePricesText(array $actions): string
    {
        $prices=collect($this->snap()['prices']??[]);
        $rows=[];
        foreach([...$actions,'renew'] as $action){
            $retail=$prices->first(fn($p)=>$p['action']===$action&&$p['term']===1)['retail']??null;
            if($retail!==null){$rows[]=ucfirst($action).' '.($action==='transfer'?$retail:MoneyDisplay::perYear($retail));}
        }
        return $rows?' Prices: '.implode(', ',$rows).'.':'';
    }
    /** Stops new registrations and transfers. Domains customers already have keep renewing. Only the acquisition pause changes,
     * so the TLD's transfer and term choices wait for Start selling. */
    public function stopSellingAction(): Action
    {
        $t=$this->getRecord();$server=(int)$t->server_id;$id=(int)$t->id;
        return Action::make('stop_selling')->label('Stop selling')->color('danger')->requiresConfirmation()->modalIcon('heroicon-o-stop-circle')
            ->modalHeading('Stop selling .'.$t->tld.'?')->modalSubmitActionLabel('Stop selling')
            ->modalDescription('New registrations and transfers stop at once. Existing .'.$t->tld.' domains keep renewing.')
            ->visible(function()use($t):bool {
                if(!$this->mayChangeSales()||($catalogue=StaffCatalogue::routed())===null){return false;}
                return $catalogue->setting($t,'enabled')&&($catalogue->setting($t,'register')||$catalogue->setting($t,'transfer'));
            })
            ->schema([Hidden::make('review_key')->default(fn()=>Review::ticket((int)auth()->id(),$server,$id,'tld_settings',$this->reviewStamp))])
            ->action(function(array $data)use($server,$id):void {
                $input=[];
                try{
                    $input=['min_years'=>1,'sales'=>'stop','verified'=>true];
                    app(StaffSettingsWrites::class)->run(new Review((int)auth()->id(),$server,$id,'tld_settings',(string)($data['review_key']??''),'Stopped selling from the TLD page.'),$input);
                    Notification::make()->success()->title('Change recorded')->send();
                }catch(\Throwable $error){UnexpectedError::log($error,'stop selling',$id);SettingsRefusals::refused($error,'tld_settings',$input,$server,$id)->send();}
            });
    }
    public function overrideAction(): Action {return $this->settings()['override'];}
    public function syncPricesAction(): Action {return SettingsActions::syncAll((int)$this->getRecord()->server_id,tld:(string)$this->getRecord()->tld)->name('syncPrices');}
    private ?string $accountName=null;private bool $accountRead=false;
    /** A TLD has a page on each registrar account that offers it. Then the page names its account, so two pages never
     * share one title. */
    private function account(): ?string
    {
        if($this->accountRead){return $this->accountName;}
        $t=$this->getRecord();$this->accountRead=true;$rows=TldFacts::accountRows($t);
        if(!$rows->contains(static fn($r)=>(int)$r->server_id!==(int)$t->server_id)){return $this->accountName=null;}
        $name=$rows->firstWhere('server_id',$t->server_id)?->server?->name??\App\Models\Server::whereKey($t->server_id)->value('name');
        return $this->accountName=(string)($name?:'')?:null;
    }
    /** @return list<NavigationItem> */
    public function getSubNavigation(): array
    {
        $id=['record'=>$this->getRecord()];$history=$this instanceof TldHistory;
        return [NavigationItem::make('Overview')->url(TldResource::getUrl('view',$id))->isActiveWhen(fn()=>!$history),
            NavigationItem::make('History')->url(TldResource::getUrl('history',$id))->isActiveWhen(fn()=>$history)];
    }
    public function getBreadcrumbs(): array {return [$this->getResourceUrl()=>'TLDs & pricing',$this->head()->title];}
}
