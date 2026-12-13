<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Pages;
use Filament\Actions\{Action,BulkAction};
use Filament\Forms\Components\{Radio,Select,TagsInput,TextInput,Toggle};
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\{Schema,Components\Callout,Components\EmbeddedTable,Components\Html};
use Filament\Tables\Columns\{ColumnGroup,TextColumn};
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\{Filter,SelectFilter};
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\{Auth,Blade,Log};
use Illuminate\Support\HtmlString;
use Livewire\Attributes\{Locked,Url};
use Paymenter\Extensions\Servers\Domains\{Admin\Resources\TldResource, Catalogue\TermSupport};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{CatalogueSalesNotice,HelpHint,SellTable,SettingsActions,Sheet,StaffGrants,StaffTabs,StatusMark,TldFacts,TldTerms};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\SetUpSales;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Row,Value};
use Paymenter\Extensions\Servers\Domains\Presentation\{AccountStatus,Fact,Reader,State};
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,OfferRow};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings,EndingChoices,PriceList};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Services\Storefront;
use Paymenter\Extensions\Servers\Domains\Storefront\Search\SuggestedEndings;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferTerms;
/** Both catalogue views use the same account price table and saved settings. */
class WhatYouSell extends Page implements HasTable
{
    use InteractsWithTable {
        handleTableFilterUpdates as private filamentFilterUpdates;
        getFilteredTableQuery as private filteredOffers;
    }
    private const KEEP='keep';
    protected \Filament\Support\Enums\Width|string|null $maxContentWidth = Sheet::WIDTH;
    /** One save reviews at most this many TLDs. */
    private const MOST=25;
    /** The account choice that reads every account. The sales setup page picks its own target account. */
    public const ALL=0;
    protected static string|\BackedEnum|null $navigationIcon='heroicon-o-check-circle';
    protected static string|\UnitEnum|null $navigationGroup='Domains';
    protected static bool $shouldRegisterNavigation=false;
    protected static ?string $title='TLDs & pricing';
    protected static bool $isDiscovered = false; // Registered at the TLD resource index.
    protected string $view='domains::admin.what-you-sell';
    protected static ?\Filament\Pages\Enums\SubNavigationPosition $subNavigationPosition=\Filament\Pages\Enums\SubNavigationPosition::Top;
    public function getSubNavigation(): array
    {
        $filters=$this->tableFilters??[];
        unset($filters['for_sale']);
        return StaffTabs::tldCatalogue($this->switchedOn('for_sale')?'For sale':'All TLDs',array_filter([
            'account'=>$this->account,'tld'=>$this->tld,'years'=>$this->years()===1?null:$this->years(),
            'search'=>$this->getTableSearch()!==''||$this->tld!==null?$this->getTableSearch():null,
            'filters'=>$filters?:null,'sort'=>$this->tableSort,
        ],static fn($value)=>$value!==null));
    }
    public function getTitle(): string {return ($this->switchedOn('for_sale')?'For sale':'All TLDs').' - TLDs & pricing';}
    public function getHeading(): string {return 'TLDs & pricing';}
    #[Url] public ?int $account=null;
    #[Url] public ?string $tld=null;
    #[Url] public int $years=1;
    #[Url(as:'search')] public $tableSearch='';
    #[Url(as:'sort')] public ?string $tableSort=null;
    #[Url(as:'filters')] public ?array $tableFilters=null;
    public string $newEnding='';
    #[Locked] public string $reviewStamp='';
    /** One request only, so a long list stays out of the page state. */
    private ?SellTable $reads=null;
    /** True only while warningQuery() builds its query. */
    private bool $warningCandidates=false;
    private ?array $accountNames=null;
    private array $rights=[];
    public static function canAccess(): bool {return Staff::can();}
    public static function getNavigationLabel(): string {return 'What you sell';}
    public static function salesUrl(array $parameters = []): string
    {
        if (blank($parameters['tld'] ?? null)) {
            $parameters['filters']['for_sale'] ??= ['isActive' => 1];
        }
        $parameters['account'] ??= '';
        return TldResource::getUrl('index', $parameters);
    }

    public function mount(bool $allTlds=false): void
    {
        Staff::requireView();
        if ($allTlds) {
            if ($this->account===null&&!request()->query->has('account')) {$this->account=self::ALL;}
            $this->tableFilters['for_sale']??=['isActive'=>false];
        }
        $this->tableSearch=is_scalar($this->tableSearch)?(string)$this->tableSearch:'';
        if ($this->tableSearch===''&&!request()->query->has('search')) {$this->tableSearch=$this->tld??'';}
        $this->keepChoices();
        $this->reload();
        $return = session()->pull(SetUpSales::RETURN_SELECTION);
        if (($return['actor'] ?? null) === (int) Auth::id() && SetUpSales::canAccess()) {
            $this->selectedTableRecords = array_map('strval', $return['ids']);
        }
    }
    public function hydrate(): void {Staff::requireView();}
    /** This page reads its rows before Filament applies a filter change, so the change starts a fresh list. Otherwise the
     * table keeps the old rows while Select all counts the new filter's rows. */
    protected function handleTableFilterUpdates(): void {$this->filamentFilterUpdates();$this->reload();}
    public function updatedAccount(): void {$this->startList();}
    public function updatedYears(): void {$this->startList();}
    /** An address or a stale form can name anything, so a choice stays one this page offers. */
    private function keepChoices(): void
    {
        $ids=array_keys($this->accounts());$this->years=min(TermSupport::MAX_YEARS,max(TermSupport::MIN_YEARS,$this->years));
        if(!in_array($this->account,$ids,true)&&!($this->account===self::ALL&&count($ids)>1)){$this->account=$ids[0]??null;}
    }
    /** Another account or term is another list: the old page and ticks don't carry over. */
    private function startList(): void
    {
        $this->keepChoices();$this->getTable()->flushCachedVisibleColumns();$this->resetPage();$this->deselectAllTableRecords();$this->reload();
    }
    /** @return array<int,string> connected accounts by server, named as on Registrars */
    public function accounts(): array
    {
        if($this->accountNames!==null){return $this->accountNames;}
        $names=\App\Models\Server::where('extension','Domains')->pluck('name','id');
        return $this->accountNames=Account::orderBy('server_id')->pluck('server_id')->mapWithKeys(fn($id)=>[(int)$id=>(string)($names[$id]??'Registrar account #'.$id)])->all();
    }
    /** Each row asks, so a request checks a right once. The next request checks again, and a save rechecks under its locks. */
    private function may(string $permission): bool {return $this->rights[$permission]??=Staff::can($permission);}
    public function canSeeCosts(): bool {return $this->may(Staff::COSTS);}
    /** Rights behind Edit terms; the page and refusals elsewhere ask the same list. */
    private static function editRights(): array {return [Staff::POLICY,Review::permission('acceptance')];}
    public static function editStep(string $action='Tick the ending in What you sell and use Edit selected.',string ...$extra): string
    {return StaffGrants::step($action,Staff::VIEW,...self::editRights(),...$extra);}
    private function mayEdit(): bool {return collect(self::editRights())->every(fn($p)=>$this->may($p));}
    public function canEdit(): bool {return $this->account!==self::ALL&&$this->mayEdit();}
    private function canSync(): bool
    {return $this->may(Staff::POLICY)&&$this->may(Review::permission('import'))&&($binding=$this->binding())!==null&&$this->catalogue()->readable($binding);}
    private function binding(): ?AccountBinding {return $this->account?$this->bindingOf($this->account):null;}
    private function bindingOf(int $server): ?AccountBinding
    {
        try{return AccountBindings::binding(Account::where('server_id',$server)->sole());}catch(\Exception){return null;}
    }
    /** @return array<int,AccountBinding> the accounts this view reads */
    private function bindings(): array
    {
        $servers=$this->account===self::ALL?array_keys($this->accounts()):array_filter([$this->account]);
        return collect($servers)->mapWithKeys(fn(int $id)=>[$id=>$this->bindingOf($id)])->filter()->all();
    }
    /** Years are a cost view: staff without costs stay on the page they had. */
    public function years(): int {return $this->canSeeCosts()?$this->years:1;}
    /** Accounts with a price reader get their list from it; the rest type each TLD. */
    public function readable(): bool {return ($binding=$this->binding())!==null&&$this->catalogue()->readable($binding,requireFeed:false);}
    /** Enom reads with its catalogue switched off are off on purpose, so only a reader that should exist asks for attention. */
    private function readerNeedsAttention(?AccountBinding $binding=null): bool
    {
        $binding??=$this->binding();
        return $binding!==null&&Offers::catalogueExpected($binding)&&!$this->catalogue()->readable($binding);
    }
    private function readerReason(int $server): string
    {
        $status=app(AccountBindings::class)->configurationStatus($server);
        // Verified credentials are not the cause; say what failed instead.
        return AccountStatus::for($status)['reason']
            ??($status==='matched'?'Its credentials are verified, but its price list could not be read.':'Its saved credentials could not be verified.');
    }
    protected function catalogue(): ?\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue
    {return \Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::routed() ?? throw new \DomainException(\Paymenter\Extensions\Servers\Domains\Services\FreshInstallation::MESSAGE);}
    private function reads(): SellTable
    {
        return $this->reads??=new SellTable(
            $this->bindings(),$this->years(),$this->canSeeCosts(),fn()=>$this->getTableRecords()->items(),
            $this->catalogue(),fn()=>$this->warningQuery(),
            queueRecovery:$this->account!==self::ALL&&$this->switchedOn('for_sale'),
        );
    }
    public function getFilteredTableQuery(): ?Builder
    {
        $offers=$this->filteredOffers();
        return $offers!==null&&$this->account===self::ALL?$this->reads()->onePerSuffix($offers):$offers;
    }
    /** Search and the other filters narrow pricing warnings with the table. For sale does not: it drops exactly the rows that can't be priced.
     * Show still narrows them, but keeps the TLDs it left out because their pricing can't be read. */
    private function warningQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $filters=is_array($this->tableFilters)?$this->tableFilters:[];$this->tableFilters=[...$filters,'for_sale'=>['isActive'=>false]];$this->warningCandidates=true;
        try{return $this->getFilteredTableQuery();}finally{$this->tableFilters=$filters;$this->warningCandidates=false;}
    }
    private function reload(): void
    {
        $this->reads=$this->reasons=null;
        // All accounts only reads: its table shows the same rows without saving them.
        $this->reviewStamp=$this->account?\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCommands::stamp($this->account):'';
        $this->flushCachedTableRecords();
    }
    /** Accounts with nothing to list still need a way to name a TLD. */
    public function addEnding(): void
    {
        if(!$this->canEdit()){return;}
        $ending=strtolower(ltrim(trim($this->newEnding),'.'));
        try{CanonicalName::parse('example.'.$ending,[$ending]);}
        catch(\Throwable){Notification::make()->danger()->title("That isn't a TLD")->body('Type it like .com or com.')->send();return;}
        if(EndingChoices::hidden($ending)){Notification::make()->danger()->title("Couldn't add it")->body(SettingsActions::refusal(new \DomainException(OfferTerms::HIDDEN),'acceptance'))->send();return;}
        $this->newEnding='';$this->write(['choices'=>[$ending=>'sell']]);
    }
    /** One save for the selection. Fields left as they are stay out of it, so each row keeps what it had. */
    private function bulkEdit(array $data,array $tlds): void
    {
        if(count($tlds)>self::MOST){Notification::make()->danger()->persistent()->title('Nothing was saved')->body('You selected '.count($tlds).' TLDs. '.self::tooMany())->send();return;}
        $terms=[...(($data['longest']??self::KEEP)===self::KEEP?[]:['longest'=>(int)$data['longest']]),...($data['transfer']===self::KEEP?[]:['transfer'=>$data['transfer']==='on'])];
        $sell=[...($data['choice']===self::KEEP?[]:['choices'=>array_fill_keys($tlds,$data['choice']==='rule'?null:$data['choice'])]),...($terms===[]?[]:['terms'=>array_fill_keys($tlds,$terms)])];
        if($sell===[]){Notification::make()->title('No changes')->send();return;}
        $this->write($sell);
    }
    /** Every save goes through the guarded acceptance write. It never spends and never turns sales on. */
    private function write(array $sell): void
    {
        if(!$this->canEdit()){return;}
        $server=(int)$this->account;$actor=(int)Auth::id();
        try{$summary=app(StaffSettingsWrites::class)->run(new Review($actor,$server,null,'acceptance',Review::ticket($actor,$server,null,'acceptance',$this->reviewStamp),''),['sell'=>$sell]);}
        catch(\Throwable $error){
            if(!$error instanceof \DomainException&&!$error instanceof \InvalidArgumentException){Log::warning('Domains what you sell save failed.',['exception_class'=>$error::class]);}
            $stale=$error instanceof \DomainException&&$error->getMessage()===Review::CHANGED;
            if($stale){$this->reload();}
            Notification::make()->danger()->title("Couldn't save")->body($stale?'Someone else changed this account. Check the list and try again.':SettingsActions::refusal($error,'acceptance',[],$server))->send();
            return;
        }
        $this->reload();
        $saved=array_keys($summary['rows']??[]);
        if(($summary['failed']??[])===[]){
            Notification::make()->success()->title('Saved')->body(self::savedText($sell,$saved))
                ->actions([Action::make('open_account')->label('Open registrar account')->link()->url(RegistrarAccount::getUrl(['account'=>$server]))])->send();
        }elseif($saved!==[]){
            Notification::make()->warning()->title('Partly saved')->body(self::savedText($sell,$saved).' Other TLDs were not saved. See the errors below.')->send();
        }
        // One message per reason, naming its TLDs, so a large refusal stays readable.
        $reasons=[];
        foreach($summary['failures']??[] as $ending=>$message){$reasons[$message][]='.'.$ending;}
        foreach($reasons as $message=>$endings){Notification::make()->danger()->persistent()->title("Couldn't save")->body(Fact::names($endings)->text.': '.SettingsActions::refusal(new \DomainException($message),'acceptance',[],$server))->send();}
    }
    /** What the save did, said for the TLDs it saved. */
    private static function savedText(array $sell,array $saved): string
    {
        if(isset($sell['rule'])){
            return $sell['rule']['mode']==='only'
                ?'Only TLDs set to Sell are sold. Others that sold by default stop now.'
                :'TLDs you have not set yourself go on sale as their prices are published. TLDs for sale now stay on sale.';
        }
        $names=Fact::names(array_map(static fn($ending)=>'.'.$ending,$saved))?->text;
        $choices=array_intersect_key($sell['choices']??[],array_flip($saved));
        $choice=count(array_unique(array_map(static fn($c)=>$c??'rule',$choices)))===1?(reset($choices)??'rule'):null;
        if($choices===[]){return 'Saved the terms for '.$names.'.';}
        return match($choice){
            'sell'=>$names.' go'.(count($saved)===1?'es':'').' on sale once '.(count($saved)===1?'its':'their').' registrar terms and prices are checked and orders are on.',
            'skip'=>$names.(count($saved)===1?' is':' are').' no longer for sale.',
            'rule'=>$names.' now follow'.(count($saved)===1?'s':'').' Default for new TLDs.',
            default=>'Saved the choices for '.$names.'.',
        };
    }
    /** The same fill the schedule runs. Sends reads only, keeps the last good rows if one fails. */
    public function syncNow(): void
    {
        if(!$this->canSync()){return;}
        try{$actor=(int)Auth::id();$server=(int)$this->account;
            app(StaffSettingsWrites::class)->run(new Review($actor,$server,null,'import',Review::ticket($actor,$server,null,'import',$this->reviewStamp),''),[]);
        }catch(\Throwable){
            Notification::make()->danger()->title("Couldn't start sync")->body('Check the registrar account under Registrars, then try again.')->send();return;
        }
        Notification::make()->success()->title('Price sync queued')->body('You can keep working. Sync progress shows on this page.')->send();
    }
    private static function tooMany(): string
    {return 'Edit selected saves '.self::MOST.' or fewer at a time. To sell every TLD you have not set yourself, use Default for new TLDs.';}
    /** The dialog names the TLDs it saves, so a selection the filter hides can't change unseen. */
    private static function selection(\Illuminate\Support\Collection $records): ?string
    {
        $count=$records->count();if($count<2){return null;}
        if($count>self::MOST){return self::tooMany();}
        // Edit is scoped to one account. A selection can span pages, so count its domains together.
        $holders=Domain::where($records->first()->only(['server_id','account_fingerprint']))->whereNotNull('reservation_name')
            ->whereIn('tld',$records->pluck('tld'))->groupBy('tld')->selectRaw('tld, count(*) as holders')->pluck('holders','tld');
        $names=$records->sortByDesc(fn(OfferRow $row)=>$holders[$row->tld]??0)->map(fn(OfferRow $row)=>'.'.$row->tld)->values()->all();
        return Fact::names($names)->text;
    }
    /** Filament puts Save first in a form dialog; these read Cancel, then Save. */
    private static function cancelFirst(): \Closure
    { return fn(Action $action)=>[$action->getModalCancelAction(),$action->getModalSubmitAction()]; }
    protected function getHeaderActions(): array
    {
        $bindings=$this->bindings();
        if($bindings===[]){return [];}
        $all=fn()=>$this->account===self::ALL;$blocked=fn()=>$all()?['aria-disabled'=>'true','aria-description'=>'Choose one account to edit.']:[];
        $sync=$all()
            ?array_map(fn(int $server)=>SettingsActions::syncAll($server,true),array_keys($bindings))
            :[Action::make('sync_now')->label('Sync prices')->color('gray')->visible(fn()=>$this->canSync())->action(fn()=>$this->syncNow())];
        return [
            ...$sync,
            SettingsActions::defaultPricing(),
            SettingsActions::newAccountLimits(),
            Action::make('rule')->label('Default for new TLDs')->color('gray')->visible(fn()=>$this->mayEdit()&&($all()||$this->binding()!==null))->disabled($all)->tooltip(fn()=>$blocked()['aria-description']??null)->extraAttributes($blocked)->modalSubmitActionLabel('Save terms')->modalFooterActions(self::cancelFirst())
                // A saved default that can't be read opens empty, and the readable ones stay; saving replaces them whole.
                ->fillForm(function():array {try{$rule=$this->catalogue()->ruleFields((int)$this->account);}catch(\DomainException){return [];}return [...$rule,...(isset($rule['mode'])?['sell_new'=>$rule['mode']==='only'?'no':'yes']:[])];})->schema(fn()=>[
                    Radio::make('sell_new')->label('Sell new TLDs')->required()->inline()->options(['yes'=>'Yes','no'=>'No'])
                        ->hintAction(HelpHint::make("For every TLD you have not set yourself, including ones the registrar adds later. Yes: they sell, unless the row is set to Don't sell. No: only rows set to Sell are sold. To change rows, tick them and use Edit selected.")),
                    // Staff without Costs don't see the limit; their save keeps the saved one.
                    TextInput::make('max_cost')->label('Cost limit')->numeric()->minValue(0)->prefix('$')->visible(fn()=>$this->canSeeCosts())
                        ->hintAction(HelpHint::make('Skips a TLD when its register or renew cost, whichever is higher, is above this. Premium is per name, not per TLD: those names are checked at checkout.')),
                    TextInput::make('years')->label('Longest term')->integer()->required()->minValue(TermSupport::MIN_YEARS)->maxValue(TermSupport::MAX_YEARS)->suffix('years'),
                    Toggle::make('transfers')->label('Transfers'),
                ])->action(function(array $data):void {
                    $this->write(['rule'=>['mode'=>$data['sell_new']==='yes'?'except':'only','max_cost'=>$data['max_cost']??null,'years'=>(int)($data['years']??1),'transfers'=>(bool)$data['transfers']]]);
                }),
            // One list for the whole store: the TLDs Register a domain checks after the typed name, in this order.
            Action::make('suggested_endings')->label('Search suggestions')->color('gray')->visible(fn()=>$this->mayEdit())->modalSubmitActionLabel('Save')->modalFooterActions(self::cancelFirst())
                ->fillForm(fn():array=>['endings'=>array_map(static fn(string $ending)=>'.'.$ending,SuggestedEndings::saved())])
                ->schema(fn()=>[TagsInput::make('endings')->label('TLDs')->reorderable()->placeholder('.net')
                    ->suggestions(fn()=>array_map(static fn(array $row)=>'.'.$row['tld'],array_filter(rescue(fn()=>app(Storefront::class)->endings(),[],false),static fn(array $row)=>$row['terms']!==[])))])
                ->action(function(array $data,Action $action):void{
                    try{SuggestedEndings::save($data['endings']??[]);}
                    catch(\InvalidArgumentException $error){Notification::make()->danger()->title("Couldn't save")->body($error->getMessage())->send();$action->halt();}
                    Notification::make()->success()->title('Saved')->send();
                }),
            Action::make('csv')->label('Download CSV')->color('gray')->visible(fn()=>$this->canSeeCosts())->action(fn()=>$this->downloadCsv()),
        ];
    }
    /** Export every account offer in the selected years, search, filters and exact focus. */
    public function downloadCsv(): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $years=$this->years();
        $offers=$this->filteredOffers()->get(['server_id','tld'])->map(SellTable::key(...))->all();
        $csv=app(PriceList::class)->csv($years,$this->show()??'all',$this->account===self::ALL?null:$this->account,$offers);
        return response()->streamDownload(static function()use($csv):void{echo $csv;},'domain-prices-'.$years.'-'.($years===1?'year':'years').'.csv',['Content-Type'=>'text/csv; charset=UTF-8']);
    }
    /** The saved read the panel and the left-out warning show. Empty for staff without costs. */
    public function savedPrices(): array {return $this->reads()->saved();}
    private function show(): ?string {return $this->canSeeCosts()?self::showFilter($this->getTableFilterState('show')['value']??null):null;}
    /** A saved Show value this page no longer offers reads as no Show filter, so the page still opens. */
    private static function showFilter(mixed $value): ?string {return is_string($value)&&$value!=='all'&&isset(PriceList::FILTERS[$value])?$value:null;}
    public function content(Schema $schema): Schema
    {
        Staff::requireView();$components=CatalogueSalesNotice::components();
        if($this->bindings()===[]){
            return $schema->components([($components[0]??Callout::make('Connect a registrar account first')->warning()->columnSpanFull())
                ->footer(new HtmlString(Blade::render('<x-filament::button tag="a" :href="$url" color="gray" size="sm">Open Registrars</x-filament::button>',['url'=>RegistrarSetup::getUrl()])))]);
        }
        $all=$this->account===self::ALL;$button=static fn(string $label,string $url)=>new HtmlString(Blade::render('<x-filament::button tag="a" :href="$url" color="gray" size="sm">{{ $label }}</x-filament::button>',['url'=>$url,'label'=>$label]));
        // All accounts warns for each account that needs it, by name, with a way to that account.
        foreach($all?$this->bindings():array_filter([(int)$this->account=>$this->binding()]) as $server=>$binding){
            $name=$this->accounts()[$server]??'Registrar account #'.$server;
            $progress=$this->catalogue()->progress($binding->serverId);
            $readerFailed=$this->readerNeedsAttention($binding);
            if($readerFailed){
                $components[]=Offers::balanceOnly($server)
                    ?Callout::make($name.' only reports the balance on this Test connection')->warning()->columnSpanFull()
                    :Callout::make("Can't read prices from ".$name)->warning()->columnSpanFull()
                        ->description($this->readerReason($server))
                        ->footer($button('Open registrar account',RegistrarAccount::getUrl(['account'=>$server])));
            }
            if($progress['state']==='retrying'||!empty($progress['failure'])){
                $cause=isset($progress['failure'])?TldFacts::currentCause($server,$progress['failure']).'. ':'';
                $scope=['account'=>$server];
                if($this->switchedOn('for_sale')){$scope['filters']=['for_sale'=>['isActive'=>1]];}
                $components[]=Callout::make($all?'Prices for '.$name.' are out of date':'Prices are out of date')->warning()->columnSpanFull()
                    ->description(new HtmlString(e($cause).(!isset($progress['succeeded_at'])?'No prices have been read yet.':Sheet::moment((int)$progress['succeeded_at'],'Prices updated')->toHtml().'.')
                        .(isset($progress['due_at'])?' '.Sheet::moment((int)$progress['due_at'],'Next update')->toHtml().'.':'')))
                    ->footer($all&&!$readerFailed?$button('Show this account',TldResource::getUrl('index',$scope)):null);
            }
        }
        // Account notices are available before Filament boots the table. Row notices need its columns and records.
        if(!isset($this->table)){return $schema->components($components);}
        $saved=$this->savedPrices();
        foreach($saved['warnings'] as $warning){
            $one=$warning['cause']==='custom_rule'&&count($warning['tlds'])===1?collect($saved['skipped'])->first(fn($row)=>$row['server_id']===$warning['server_id']&&$row['tld']===$warning['tlds'][0]):null;
            $tlds=$warning['tlds'];
            $components[]=Callout::make(count($tlds)===1?'Prices left out for '.$tlds[0]:'Prices left out for '.count($tlds).' TLDs')->warning()->columnSpanFull()
                ->description(new HtmlString(view('domains::admin.sell-note',['warning'=>$warning])->render()))
                ->footer($one===null?null:$button('Open '.$one['tld'],TldResource::getUrl('view',['record'=>$one['id']])));
        }
        // An empty Show filter's own message already names the left-out TLDs and their fix.
        $explained=$this->show()!==null&&$this->getTableRecords()->isEmpty()&&$this->emptyHeading()===self::LEFT_OUT;
        if(!$explained&&($hidden=$this->reads()->hiddenWarnings())['count']>0){
            $count=$hidden['count'];$one=$count===1;$shared=SellTable::sharedCause($hidden['causes']);
            $said=$shared!==null&&array_diff($hidden['causes'],array_column($saved['warnings'],'cause'))===[];
            // With For sale or Show on, a left-out TLD may be off this list as well as on another page.
            $where=($one?'It is':'They are').($this->switchedOn('for_sale')||$this->show()!==null?' not shown on this page.':' on another page of this list.');
            $fix=$shared===null?'Open '.($one?'it':'each one').' to fix the pricing.':($said?'':$shared.' Fix it in Default pricing at the top of this page.');
            $more=$count-count($hidden['rows']);
            $heading=$one?'Prices left out for '.$hidden['rows'][0]['tld']:'Prices left out for '.number_format($count).($saved['warnings']===[]?'':' more').' TLDs';
            $open=static fn(array $row)=>Sheet::link('open-omitted-'.$row['id'],'Open '.$row['tld'],TldResource::getUrl('view',['record'=>$row['id']]));
            $reason=trim($where.' '.$fix);
            $rows=[Row::notice('hidden-prices',Value::state(State::NeedsReview,Reader::Staff,$reason),$shared===null&&$one?$open($hidden['rows'][0]):null)];
            if($shared===null&&!$one){
                foreach($hidden['rows'] as $row){$rows[]=Row::make('TLD',Value::fact(Fact::names([$row['tld']])))->key('omitted-'.$row['id'])->actions($open($row));}
                if($more>0){$rows[]=Row::make('More TLDs',Value::fact(Fact::count($more)));}
            }
            $components[]=Sheet::single([Sheet::section($heading,$rows)]);

        }
        return $schema->components([...$components,...$this->reasons()['notices'],EmbeddedTable::make()]);
    }
    private function emptyHeading(): string
    {
        if(!$this->otherNarrowing()){
            return $this->switchedOn('for_sale')&&$this->reads()->rows(null)->exists()?'No TLDs are for sale.':'No prices yet.';
        }
        if($this->forSaleHides()){return self::NOT_FOR_SALE;}
        $only=$this->show()!==null&&!$this->hasTableSearch()&&!$this->otherFilters();
        return $only&&$this->reads()->leftOutExplains($this->show())?self::LEFT_OUT:'No TLDs match.';
    }
    private const LEFT_OUT='No prices to show. Some TLDs are left out.';
    private const NOT_FOR_SALE='No TLDs for sale match.';
    /** For sale alone hides what the search finds, so turning it off, with the search kept, shows those TLDs. */
    private function forSaleHides(): bool
    {return $this->switchedOn('for_sale')&&$this->show()===null&&$this->getTableRecords()->isEmpty()&&$this->warningQuery()->exists();}
    private function focused(): bool {return $this->tld!==null&&$this->getTableSearch()===$this->tld;}
    private function switchedOn(string $filter): bool {return (bool)($this->getTableFilterState($filter)['isActive']??false);}
    private function otherFilters(): bool
    {
        return $this->switchedOn('country')||$this->switchedOn('no_cost')||$this->switchedOn('needs_attention')
            ||filled($this->getTableFilterState('server_id')['value']??null)||filled($this->getTableFilterState('registrar_key')['value']??null);
    }
    private function otherNarrowing(): bool {return $this->hasTableSearch()||$this->show()!==null||$this->otherFilters();}
    private function emptyDescription(): ?string
    {
        if($this->focused()){return 'No prices are saved for this TLD.';}
        if($this->emptyHeading()===self::LEFT_OUT){
            $causes=$this->reads()->leftOutCauses((string)$this->show());
            $restore=in_array('unreadable',$causes,true)?"Their saved settings can't be read. Ask your site admin to restore them from a backup.":'';
            $repairable=array_values(array_diff($causes,['unreadable']));
            if($restore!==''&&$repairable===[]){return $restore;}
            $shared=SellTable::sharedCause($repairable);
            return ($restore!==''?$restore.' ':'').($shared===null?($restore!==''?"For the other TLDs, clear filters, then open each one and use Edit prices.":"Their pricing can't be read. Clear filters, then open each one and use Edit prices."):$shared.' Fix it in Default pricing at the top of this page.');
        }
        if($this->emptyHeading()===self::NOT_FOR_SALE){return 'Matching TLDs are not for sale. Turn off For sale to see them.';}
        if($this->otherNarrowing()){return null;}
        if($this->emptyHeading()==='No TLDs are for sale.'){return 'Clear filters to see every TLD.';}
        return $this->readerNeedsAttention()?'No prices have been read from this account.':'Prices appear after the first update.';
    }
    private ?array $reasons=null;
    /** Share reasons across the visible TLDs. Within a row prefer Status, then Price, then Cost. */
    private function reasons(): array
    {
        if($this->reasons!==null){return $this->reasons;}
        $unique=$groups=$states=$notices=[];
        $visible=$this->getTable()->getVisibleColumns();
        $rows=$this->getTableRecords()->items();
        foreach($rows as $row){
            $cells=isset($visible['status'])?['status'=>$this->reads()->status($row)]:[];
            foreach(array_keys(PriceList::ACTIONS) as $action){
                foreach(['price','cost'] as $field){
                    $column=$action.'_'.$field;
                    if(isset($visible[$column])){$cells[$column]=$this->reads()->cell($row,$action,$field);}
                }
            }
            foreach($cells as $column=>$cell){
                if(empty($cell['next'])){continue;}
                $groups[(string)$cell['next']][SellTable::key($row)]??=[$column,$cell,$row->server_id];
                $states[$cell['label']??$cell['text']][$row->server_id]=true;
            }
        }
        foreach($groups as $group){
            [$column,$cell]=reset($group);
            $label=$cell['label']??$cell['text'];
            $check=$label===State::Checking->label();
            if(count($group)===1&&!$check){$unique[array_key_first($group)][$column]=$cell['next'];continue;}
            // Price checks belong to accounts. Other reasons need names only to distinguish the same state elsewhere.
            $servers=array_flip(array_column($group,2));
            $names=$check||array_diff_key($states[$label],$servers)?implode(', ',array_intersect_key($this->accounts(),$servers)):'';
            $heading=$check?$names.': '.$label:$label.' ('.count($group).' TLDs on this page'.($names===''?'':', '.$names).')';
            $notices[]=Html::make(StatusMark::line($cell['tone'],$heading,'sell-'.array_key_first($group).'-'.$column,$cell['next']));
        }
        return $this->reasons=compact('unique','notices');
    }
    /** A search or filter is why rows are gone, so the way back is to clear it, not to read prices again. */
    private function narrowed(): bool {return $this->otherNarrowing()||$this->switchedOn('for_sale');}
    /** Cost, Price and Profit for one sale. Renew and Transfer start off so the page stays one screen wide. */
    private function moneyGroup(string $action): ColumnGroup
    {
        $cell=fn(OfferRow $record,string $field)=>$this->reads()->cell($record,$action,$field);
        $column=fn(string $field,string|\Closure $label)=>TextColumn::make($action.'_'.$field)->label($label)->alignEnd()->extraHeaderAttributes(['class'=>'domains-sell-'.$action])->extraCellAttributes(['class'=>'domains-sell-'.$action])->visible(fn()=>$this->canSeeCosts())->toggleable(isToggledHiddenByDefault:$action!=='register')
            ->description(fn(OfferRow $record)=>$this->reasons()['unique'][SellTable::key($record)][$action.'_'.$field]??null)
            ->url(fn(OfferRow $record)=>match($cell($record,$field)['open']??null){'tld'=>TldResource::getUrl('view',['record'=>$this->reads()->tldId($record)]),'account'=>RegistrarAccount::getUrl(['account'=>$record->server_id]),default=>null})
            ->state(fn(OfferRow $record)=>$cell($record,$field)['text'])->color(fn(OfferRow $record)=>$cell($record,$field)['tone'])->tooltip(fn(OfferRow $record)=>$cell($record,$field)['hint'])
            ->badge(fn(OfferRow $record)=>$cell($record,$field)['mark'])->extraAttributes(function(OfferRow $record)use($cell,$field,$action){
                $value=$cell($record,$field);
                return $value['mark']?StatusMark::attributes($value['tone'],'sell-'.SellTable::key($record).'-'.$action.'-'.$field):[];
            });
        return ColumnGroup::make(PriceList::ACTIONS[$action],[
            $column('cost',$action==='register'?fn()=>$this->years().'-year cost':'Cost')->sortable(fn()=>$action==='register'&&$this->years()===1),
            $column('price','Price')->headerTooltip('The saved customer price for the selected term. It can differ from the current rule.'),
            $column('profit','Profit')->headerTooltip('Estimated profit is the saved price minus registrar cost and the card fee. The fixed fee applies once per payment.'),
        ])->alignCenter();
    }
    /** Bulk edit's fields. With one TLD they say what that TLD has now, since this is also how a single row is edited. */
    private function editFields(OfferRow|null $one): array
    {
        $rule=$one===null?null:$this->reads()->rule((int)$one->server_id);$longest=($one?->longest?:null)??$rule['years']??null;$transfer=$one?->transfer??$rule['transfers']??null;
        // A saved null term reads back as 0: no own term, so the default applies.
        $tld=$one===null?null:\Paymenter\Extensions\Servers\Domains\Models\Tld::where('server_id',$one->server_id)->where('tld',$one->tld)->first();
        if($tld!==null){
            try{$transfer=\Paymenter\Extensions\Servers\Domains\Admin\Support\AccountChecklist::savedTransfers($tld,$rule);}
            catch(\JsonException|\TypeError){$transfer=null;} // Leave unreadable intent unchanged; the save still refuses it.
        }
        $readiness=$one===null?[]:\Paymenter\Extensions\Servers\Domains\Admin\Support\AccountChecklist::termReadiness($this->bindingOf((int)$one->server_id),$one->tld);
        $years=TermSupport::years();
        $keep=static fn(?string $now)=>[self::KEEP=>$now===null?'Leave as is':'Leave as is ('.$now.')'];
        return [
            Select::make('choice')->label('Sell')->inlineLabel()->required()->selectablePlaceholder(false)->default(self::KEEP)->options([self::KEEP=>'Leave as is','rule'=>'Use the default rule','sell'=>'Sell','skip'=>"Don't sell"])
                ->hintAction(HelpHint::make($one===null?'Use the default rule clears Sell or Don’t sell for these TLDs. Cost limits and each row’s terms still apply.':'Use the default rule clears Sell or Don’t sell for this TLD. Cost limits and its terms still apply.')),
            Select::make('longest')->label('Longest term')->inlineLabel()->required()->selectablePlaceholder(false)->default(self::KEEP)
                ->options($keep($longest===null?null:$longest.' '.($longest===1?'year':'years'))+array_map(fn(int $y)=>$y.' '.($y===1?'year':'years'),array_combine($years,$years))),
            Select::make('transfer')->label('Transfers')->inlineLabel()->required()->selectablePlaceholder(false)->default(self::KEEP)->options($keep($transfer===null?null:($transfer?'On':'Off'))+['on'=>'On','off'=>'Off']),
            ...($tld!==null?[Html::make(fn()=>view('domains::admin.term-prices',['prices'=>\Paymenter\Extensions\Servers\Domains\Admin\Support\AccountChecklist::termPrices($tld),'refresh'=>\Paymenter\Extensions\Servers\Domains\Admin\Support\TldFacts::snapshot($tld)['refresh']??[]]))]:[]),
            ...($readiness?[Html::make(fn()=>view('domains::admin.term-readiness',['readiness'=>$readiness]))]:[]),
        ];
    }
    private function detailUrl(OfferRow $record): ?string
    {
        $id = $this->reads()->tldId($record);
        return $id === null ? null : TldResource::getUrl('view', ['record' => $id]);
    }
    /** Resolve the exact displayed rows before leaving the catalogue, including Select all with exclusions. */
    private function salesSetupSelection(): array
    {
        $all = $this->isTrackingDeselectedTableRecords;
        $keys = $all ? $this->deselectedTableRecords : $this->selectedTableRecords;
        if (!$all && (count($keys) > SetUpSales::MAX_TLDS || !$keys)) {
            throw new \DomainException('Select 1 to 25 TLDs to set up sales.');
        }
        foreach ($keys as $key) {
            if (!is_int($key) && !is_string($key)) {
                throw new \DomainException('The selection changed. Select the TLDs again.');
            }
        }
        $query = $this->getFilteredTableQuery();
        if ($all) {
            // Hidden endings do not have selection controls, so they do not count toward the batch limit.
            $query->whereNotIn('tld', EndingChoices::hiddenList())->whereKeyNot($keys);
        } else {
            $query->whereKey($keys);
        }
        $records = $query->limit(SetUpSales::MAX_TLDS + 1)->get();
        if ($records->count() > SetUpSales::MAX_TLDS) {
            throw new \DomainException('Select 1 to 25 TLDs to set up sales.');
        }
        $selected = [];
        foreach ($records as $record) {
            if ($this->getTable()->isRecordSelectable($record)) {
                $selected[(string) $record->getKey()] = $record;
            }
        }
        if (!$all && array_diff($keys, array_keys($selected))) {
            throw new \DomainException('The selection changed. Select the TLDs again.');
        }
        return $selected;
    }
    public function table(Table $table): Table
    {
        $costs=fn()=>$this->canSeeCosts();
        return $table->query(fn()=>$this->reads()->rows($this->focused()?$this->tld:null))
            ->recordUrl(fn(OfferRow $record) => $this->detailUrl($record))
            // The explicit TLD link is the keyboard stop. Other cells use native record links.
            ->extraRecordLinkAttributes(['tabindex' => '-1'], merge: true)
            ->defaultSort('tld')->paginated([25,50,100])->defaultPaginationPageOption(25)->searchPlaceholder('Search TLDs')
            ->emptyStateHeading(fn()=>$this->emptyHeading())
            ->emptyStateDescription(fn()=>$this->emptyDescription())
            ->emptyStateActions([Action::make('show_not_for_sale')->label('Turn off For sale')->color('gray')
                ->visible(fn()=>$this->emptyHeading()===self::NOT_FOR_SALE)->action(fn()=>$this->removeTableFilter('for_sale')),
                Action::make('clear')->label(fn()=>$this->show()!==null||$this->otherFilters()||$this->switchedOn('for_sale')?'Clear filters':'Clear search')->color('gray')
                ->visible(fn()=>$this->narrowed()&&!$this->focused())->action(function():void {$this->removeTableFilters();$this->resetTableSearch();})])
            // The heading and its next step read as one line (DESIGN.md P-TBL-10), so the empty state's Clear filters is the one clear button.
            ->filtersRemoveAllAction(fn(Action $action)=>$action->hidden(fn()=>$this->getTableRecords()->isEmpty()))
            // Merged, so the panel skin's table class stays and this head matches every other table.
            ->extraAttributes(['class'=>'domains-sell-table'],merge:true)
            ->filters([
                Filter::make('for_sale')->label('For sale')->default(fn()=>$this->tld===null)->query(fn($query)=>$this->reads()->forSale($query)),
                Filter::make('country')->label('Country TLDs')->query(fn($query)=>$query->where(fn($q)=>$q->where('tld','like','__')->orWhere('tld','like','%.__'))),
                Filter::make('no_cost')->label('No cost yet')->query(fn($query)=>$query->whereNull('register_cost')),
                SelectFilter::make('registrar_key')->label('Registrar')->options(['enom'=>'Enom','namesilo'=>'NameSilo']),
                SelectFilter::make('server_id')->label('Registrar account')->options(fn()=>$this->accounts()),
                Filter::make('needs_attention')->label('Terms need attention')->query(function($query){
                    $account=filter_var($this->getTableFilterState('server_id')['value']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:$this->account;
                    return $query->whereIn('id',TldTerms::summary($account?:null)['attention']);
                }),
                SelectFilter::make('show')->label('Show')->placeholder(PriceList::FILTERS['all'])->visible($costs)->options(array_diff_key(PriceList::FILTERS,['all'=>true]))
                    ->indicateUsing(fn(array $state)=>($value=self::showFilter($state['value']??null))===null?null:PriceList::FILTERS[$value])
                    ->query(fn($query,array $data)=>($value=self::showFilter($data['value']??null))===null?$query:$this->reads()->only($query,$value,$this->warningCandidates)),
            ])
            ->columns([
                TextColumn::make('tld')->label('TLD')->extraCellAttributes(['class'=>'domains-sell-pin'])->extraHeaderAttributes(['class'=>'domains-sell-pin'])->weight('medium')->fontFamily('mono')->sortable()->formatStateUsing(fn(string $state)=>'.'.$state)
                    ->url(fn(OfferRow $record) => $this->detailUrl($record))->color(fn(OfferRow $record)=>$this->reads()->tldId($record)===null?null:'primary')
                    ->searchable(query:fn($query,string $search)=>$query->where('tld','like','%'.strtolower(ltrim(trim($search),'.')).'%')),
                TextColumn::make('status')->label('Status')->extraHeaderAttributes(['class'=>'domains-sell-status'])->extraCellAttributes(['class'=>'domains-sell-status'])->badge()->state(fn(OfferRow $record)=>$this->reads()->status($record)['label'])
                    ->color(fn(OfferRow $record)=>$this->reads()->status($record)['tone'])->extraAttributes(fn(OfferRow $record)=>StatusMark::attributes($this->reads()->status($record)['tone'],'sell-'.$record->server_id.'-'.$record->tld))
                    // Recovery is visible for every tone, including staff who cannot edit.
                    ->description(fn(OfferRow $record)=>$this->reasons()['unique'][SellTable::key($record)]['status']??null)
                    ->tooltip(fn(OfferRow $record)=>$this->canEdit()?$this->reads()->blocked($record):null)
                    ->url(fn(OfferRow $record)=>match($this->reads()->status($record)['open']??null){'tld'=>TldResource::getUrl('view',['record'=>$this->reads()->tldId($record)]),'account'=>RegistrarAccount::getUrl(['account'=>$record->server_id]),default=>null}),
                ...array_map(fn(string $action)=>$this->moneyGroup($action),array_keys(PriceList::ACTIONS)),
                TextColumn::make('renewal')->label('Renewal price')->visible(fn()=>!$this->canSeeCosts())->alignEnd()
                    ->state(fn(OfferRow $record)=>$this->reads()->renewal($record)),
                TextColumn::make('account_name')->label('Registrar account')->state(fn(OfferRow $record)=>$this->accounts()[(int)$record->server_id]??null)
                    ->suffix(fn(OfferRow $record)=>DemoData::label($this->reads()->isDemo($record),$this->reads()->isTest($record),inline:true)),
                TextColumn::make('holders')->label('Domains')->alignEnd()->state(fn(OfferRow $record)=>Fact::count($this->reads()->holders($record))->text),
                TextColumn::make('terms')->label('Terms')->toggleable(isToggledHiddenByDefault:true)->state(fn(OfferRow $record)=>$this->reads()->terms($record)),
                TextColumn::make('pricing')->label('Pricing')->visible($costs)->toggleable(isToggledHiddenByDefault:true)->state(fn(OfferRow $record)=>$this->reads()->pricing($record)),
            ])
            ->currentSelectionLivewireProperty('selectedTableRecords')
            ->checkIfRecordIsSelectableUsing(fn(OfferRow $record)=>$this->reads()->blocked($record)===null)
            ->toolbarActions([
                // The table counts the selection in the browser, so the button reads it there. Select all works with filters.
                BulkAction::make('set_up_sales')->label(new HtmlString('Set up sales for <span x-text="getSelectedRecordsCount()"></span> selected'))
                    ->visible(SetUpSales::canAccess(...))->extraAttributes(SetUpSales::openerAttributes())
                    ->action(function (): void {
                        abort_unless(SetUpSales::canAccess(), 403);
                        try {
                            $origin = TldResource::getUrl('index', array_filter([
                                'account' => $this->account, 'tld' => $this->tld, 'years' => $this->years(),
                                'search' => $this->getTableSearch(), 'filters' => $this->tableFilters, 'sort' => $this->tableSort,
                                $this->getTablePaginationPageName() => $this->getTablePage(),
                            ], static fn($value) => $value !== null));
                            $this->redirect(SetUpSales::selectionUrl($this->salesSetupSelection(), $this->account, $origin));
                        } catch (\DomainException $error) {
                            Notification::make()->warning()->title($error->getMessage())->send();
                        }
                    }),
                BulkAction::make('edit')->label(new HtmlString('Edit <span x-text="getSelectedRecordsCount()"></span> selected'))->visible(fn()=>$this->canEdit())->deselectRecordsAfterCompletion()
                    ->modalHeading(fn($records)=>$records->count()===1?'Edit terms: .'.$records->first()->tld:'Edit '.$records->count().' TLDs')->modalSubmitActionLabel('Save terms')->modalFooterActionsAlignment(\Filament\Support\Enums\Alignment::End)->modalWidth('3xl')
                    ->modalDescription(fn($records)=>self::selection($records))
                    ->modalSubmitAction(fn(Action $action,$records)=>$records->count()>self::MOST?$action->disabled()->extraAttributes(['aria-disabled'=>'true']):$action)
                    ->schema(fn($records)=>$this->editFields($records->count()===1?$records->first():null))
                    ->action(fn(array $data,$records)=>$this->bulkEdit($data,$records->filter(fn(OfferRow $record)=>$this->reads()->blocked($record)===null)->pluck('tld')->all())),
            ]);
    }
}
