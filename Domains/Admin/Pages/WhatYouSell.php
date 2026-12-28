<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Pages;
use Filament\Actions\{Action,BulkAction};
use Filament\Forms\Components\{Radio,Select,TextInput,Toggle};
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\{Schema,Components\Callout,Components\EmbeddedTable,Components\Html};
use Filament\Tables\Columns\{ColumnGroup,TextColumn};
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\{Filter,SelectFilter};
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\{Auth,Blade};
use Illuminate\Support\HtmlString;
use Livewire\Attributes\{Locked,Url};
use Paymenter\Extensions\Servers\Domains\{Admin\Resources\TldResource, Catalogue\TermSupport};
use Paymenter\Extensions\Servers\Domains\Admin\Support\{
    CatalogueSalesNotice, HelpHint, LineColumn, Sheet, StatusMark, TableColumns,
};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\{SellHere,SettingsActions};
use Paymenter\Extensions\Servers\Domains\Admin\Actions\SettingsRefusals;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{PriceList, SellTable, TldFacts, TldTerms};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Access\{Staff, StaffGrants};
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Admin\Resources\TldResource\Pages\SetUpSales;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\{Row,Value};
use Paymenter\Extensions\Servers\Domains\Presentation\{AccountStatus,Fact,Reader,State};
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\CanonicalName;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Domain,OfferRow,Tld};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview as Review;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;
use Paymenter\Extensions\Servers\Domains\Support\DemoData;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** One row per TLD, with a line for each registrar account that lists it. */
class WhatYouSell extends Page implements HasTable
{
    use \Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\Concerns\FollowsPrices;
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
    #[Url] public ?int $account=null;
    #[Url] public ?string $tld=null;
    #[Url] public int $years=1;
    #[Url(as:'search')] public $tableSearch='';
    #[Url(as:'sort')] public ?string $tableSort=null;
    #[Url(as:'filters')] public ?array $tableFilters=null;
    public string $newEnding='';
    #[Locked] public string $reviewStamp='';
    /** The open Sell here dialog: each price choice with its amounts and review. */
    #[Locked] public array $move=[];
    /** One request only, so a long list stays out of the page state. */
    private ?SellTable $reads=null;
    /** True only while warningQuery() builds its query. */
    private bool $warningCandidates=false;
    private ?array $accountNames=null;
    private ?array $allBindings=null;
    private array $rights=[];
    public static function canAccess(): bool {return Staff::can();}
    public static function salesUrl(array $parameters = []): string
    {
        if (blank($parameters['tld'] ?? null)) {
            $parameters['filters']['for_sale'] ??= ['isActive' => 1];
        }
        $parameters['account'] ??= '';
        return TldResource::getUrl('index', $parameters);
    }

    public function mount(): void
    {
        AccountPageReads::begin();Staff::requireView();
        if ($this->account===null&&!request()->query->has('account')) {$this->account=self::ALL;}
        $this->tableSearch=is_scalar($this->tableSearch)?(string)$this->tableSearch:'';
        if ($this->tableSearch===''&&!request()->query->has('search')) {$this->tableSearch=$this->tld??'';}
        $this->keepChoices();
        $this->reload();
        $return = session()->pull(SetUpSales::RETURN_SELECTION);
        if (($return['actor'] ?? null) === (int) Auth::id() && SetUpSales::canAccess()) {
            $this->selectedTableRecords = array_map('strval', $return['ids']);
        }
    }
    /** The open Sell here dialog holds costs and profits, so it goes with the right to see them. */
    public function hydrate(): void {Staff::requireView();if($this->move!==[]&&!SellHere::allowed()){$this->move=[];}}
    /** Account and staff checks are read once while the page is drawn, as on the pages of RendersType: the first load
     * goes on with the reads its mount began, and a later request reads for its drawing afresh, after its action. */
    public function rendering(): void {AccountPageReads::open();}
    public function rendered(): void {AccountPageReads::end();}
    public function exception(): void {AccountPageReads::end();}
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
    public static function editStep(string $action='Tick the TLD in TLDs & pricing and use Edit selected.',string ...$extra): string
    {return StaffGrants::step($action,Staff::VIEW,...self::editRights(),...$extra);}
    private function mayEdit(): bool {return collect(self::editRights())->every(fn($p)=>$this->may($p));}
    public function canEdit(): bool {return $this->account!==self::ALL&&$this->mayEdit();}
    private function canSync(): bool
    {return $this->may(Staff::POLICY)&&$this->may(Review::permission('import'))&&($binding=$this->binding())!==null&&$this->catalogue()->readable($binding);}
    private function binding(): ?AccountBinding {return $this->account?$this->bindingOf($this->account):null;}
    private function bindingOf(int $server): ?AccountBinding
    {
        try{return AccountBindings::binding(Account::pageOrFail($server));}catch(\Exception){return null;}
    }
    /** @return array<int,AccountBinding> every account that can have a line in a row */
    private function allBindings(): array
    { return $this->allBindings??=collect(array_keys($this->accounts()))->mapWithKeys(fn(int $id)=>[$id=>$this->bindingOf($id)])->filter()->all(); }
    /** @return array<int,AccountBinding> the accounts whose TLDs this view lists */
    private function bindings(): array
    {
        return $this->account===self::ALL?$this->allBindings():array_filter([(int)$this->account=>$this->binding()]);
    }
    /** Years are a cost view: staff without costs stay on the page they had. */
    public function years(): int {return $this->canSeeCosts()?$this->years:1;}
    /** Accounts with a price reader get their list from it; the rest type each TLD. */
    public function readable(): bool {return ($binding=$this->binding())!==null&&$this->catalogue()->readable($binding,requireFeed:false);}
    /** Enom reads with its catalogue switched off are off on purpose, so only a reader that should exist asks for attention. */
    private function readerNeedsAttention(?AccountBinding $binding=null): bool
    {
        $binding??=$this->binding();
        return $binding!==null&&!$this->catalogue()->readable($binding);
    }
    private function readerReason(int $server): string
    {
        $status=app(AccountBindings::class)->configurationStatus($server);
        // Verified credentials are not the cause; say what failed instead.
        return AccountStatus::for($status)['reason']
            ??($status==='matched'?'Its credentials are verified, but its price list could not be read.':'Its saved credentials could not be verified.');
    }
    protected function catalogue(): ?\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue
    {return \Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::routed() ?? throw new \DomainException(\Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation::MESSAGE);}
    private function reads(): SellTable
    {
        return $this->reads??=new SellTable(
            $this->bindings(),$this->years(),$this->canSeeCosts(),fn()=>$this->getTableRecords()->items(),
            $this->catalogue(),fn()=>$this->warningQuery(),
            queueRecovery:!$this->priceRefresh&&$this->account!==self::ALL&&$this->switchedOn('for_sale'),accounts:$this->allBindings(),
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
    private bool $priceRefresh=false;
    protected function refreshPrices(): void
    {
        $this->priceRefresh=true;
        $this->reload();
    }
    private function reload(): void
    {
        $this->reads=$this->feeds=$this->fields=$this->allBindings=null;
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
        $this->newEnding='';
        $this->write(['choices'=>[$ending=>'sell']]);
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
            UnexpectedError::log($error,'TLDs for sale save',$server);
            if($error instanceof \DomainException&&$error->getMessage()===Review::CHANGED){$this->reload();}
            Notification::make()->danger()->title("Couldn't save")->body(SettingsRefusals::refusal($error,'acceptance',[],$server))->send();
            return;
        }
        $this->reload();
        $saved=array_keys($summary['rows']??[]);
        if(($summary['failed']??[])===[]){
            Notification::make()->success()->title('Saved')->body(self::savedText($sell,$saved))
                ->actions([Action::make('open_account')->label(\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::OPEN)->link()->url(RegistrarAccount::getUrl(['account'=>$server]))])->send();
        }elseif($saved!==[]){
            Notification::make()->warning()->title('Partly saved')->body(self::savedText($sell,$saved).' Other TLDs were not saved. See the errors below.')->send();
        }
        // One message per reason, naming its TLDs, so a large refusal stays readable.
        $reasons=[];
        foreach($summary['failures']??[] as $ending=>$message){$reasons[$message][]='.'.$ending;}
        foreach($reasons as $message=>$endings){Notification::make()->danger()->persistent()->title("Couldn't save")->body(Fact::names($endings)->text.': '.SettingsRefusals::refusal(new \DomainException($message),'acceptance',[],$server))->send();}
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
            'rule'=>$names.' now follow'.(count($saved)===1?'s':'').' TLD defaults.',
            default=>'Saved the choices for '.$names.'.',
        };
    }
    /** The same fill the schedule runs. Sends reads only, keeps the last good rows if one fails. */
    public function syncNow(): void
    {
        if(!$this->canSync()){return;}
        try{$actor=(int)Auth::id();$server=(int)$this->account;
            SettingsActions::syncPrices($server,Review::ticket($actor,$server,null,'import',$this->reviewStamp),$this);
        }catch(\Throwable $error){
            Notification::make()->danger()->title("Couldn't start sync")->body(UnexpectedError::explain($error,'price sync request',$server,'Check the registrar account under Registrars, then try again.'))->send();
        }
    }
    private static function tooMany(): string
    {return 'Edit selected saves '.self::MOST.' or fewer at a time. To sell every TLD you have not set yourself, use TLD defaults.';}
    /** The dialog names the TLDs it saves, so a selection the filter hides can't change unseen. */
    private static function selection(\Illuminate\Support\Collection $records): ?string
    {
        $count=$records->count();if($count<2){return null;}
        if($count>self::MOST){return self::tooMany();}
        // Edit is scoped to one account. A selection can span pages, so count its domains together.
        $holders=Domain::where($records->first()->only(['server_id','account_fingerprint']))->whereNotNull('reservation_name')
            ->whereIn('tld',$records->pluck('tld'))->groupBy('tld')->selectRaw('tld, count(*) as holders')->pluck('holders','tld');
        $names=$records->sortByDesc(fn(OfferRow $row)=>$holders[$row->tld]??0)->map(fn(OfferRow $row)=>'.'.$row->tld)->values()->all();
        return Fact::lines($names)->text;
    }
    /** Filament puts Save first in a form dialog; these read Cancel, then Save. */
    private static function cancelFirst(): \Closure
    { return fn(Action $action)=>[$action->getModalCancelAction(),$action->getModalSubmitAction()]; }
    protected function getHeaderActions(): array
    {
        $bindings=$this->bindings();
        if($bindings===[]){return [];}
        $all=fn()=>$this->account===self::ALL;$blocked=fn()=>$all()?['aria-disabled'=>'true','aria-description'=>'Choose one account to edit.']:[];
        // The head holds Sync prices and More; the rules for the whole store are in Domains > Settings.
        $sync=$all()?SettingsActions::syncMenu(array_keys($bindings))
            :[Action::make('sync_now')->label('Sync prices')->color('gray')->visible(fn()=>$this->canSync())->action(fn()=>$this->syncNow())];
        return [...$sync,Sheet::more([
            Action::make('rule')->label('TLD defaults')->color('gray')->visible(fn()=>$this->mayEdit()&&($all()||$this->binding()!==null))->disabled($all)->tooltip(fn()=>$blocked()['aria-description']??null)->extraAttributes($blocked)->modalSubmitActionLabel('Save terms')->modalFooterActions(self::cancelFirst())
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
            Action::make('csv')->label('Download CSV')->color('gray')->visible(fn()=>$this->canSeeCosts())->action(fn()=>$this->downloadCsv()),
            Action::make('domain_settings')->label('Default pricing')->color('gray')->visible(fn()=>DomainSettings::canAccess())->url(fn()=>DomainSettings::at(DomainSettings::PRICING)),
        ])];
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
                $components[]=Callout::make("Can't read prices from ".$name)->warning()->columnSpanFull()
                    ->description($this->readerReason($server))
                    ->footer($button(\Paymenter\Extensions\Servers\Domains\Staff\Settings\RegistrarFacts::OPEN,RegistrarAccount::getUrl(['account'=>$server])));
            }
            if($progress['state']==='retrying'||!empty($progress['failure'])){
                $cause=isset($progress['failure'])?TldFacts::currentCause($server,$progress['failure']).'. ':'';
                $scope=['account'=>$server];
                if($this->switchedOn('for_sale')){$scope['filters']=['for_sale'=>['isActive'=>1]];}
                $components[]=Callout::make($all?'Prices for '.$name.' are out of date':'Prices are out of date')->warning()->columnSpanFull()
                    ->description(new HtmlString(e($cause).(!isset($progress['succeeded_at'])?'No prices have been read yet.':Sheet::moment((int)$progress['succeeded_at'],'Last successful update')->toHtml().'.')
                        .(isset($progress['due_at'])?' '.Sheet::moment((int)$progress['due_at'],'Next update')->toHtml().'.':'')))
                    ->footer($all&&!$readerFailed?$button('Show this account',TldResource::getUrl('index',$scope)):null);
            }elseif(!$readerFailed&&isset($this->table)&&($feed=$this->feeds()[$server]??null)){
                $components[]=Html::make(StatusMark::line($feed['tone'],$name.' prices: '.State::from($feed['state'])->label(),'sell-feed-'.$server,$feed['next']));
            }
        }
        // Account notices are available before Filament boots the table. Row notices need its columns and records.
        if(!isset($this->table)){return $schema->components($components);}
        $saved=$this->savedPrices();$pricing=DomainSettings::at(DomainSettings::PRICING);
        foreach($saved['warnings'] as $warning){
            $one=$warning['cause']==='custom_rule'&&count($warning['tlds'])===1?collect($saved['skipped'])->first(fn($row)=>$row['server_id']===$warning['server_id']&&$row['tld']===$warning['tlds'][0]):null;
            $tlds=$warning['tlds'];
            $heading=$warning['cause']==='default_rule'?'Default pricing can’t be read'
                :(count($tlds)===1?'Prices left out for '.$tlds[0]:'Prices left out for '.count($tlds).' TLDs');
            $components[]=Callout::make($heading)->warning()->columnSpanFull()
                ->description(new HtmlString(view('domains::admin.sell-note',['warning'=>$warning])->render()))
                ->footer($one!==null?$button('Open '.$one['tld'],TldResource::getUrl('view',['record'=>$one['id']]))
                    :(SellTable::sharedCause([$warning['cause']])!==null&&$pricing!==null?$button('Edit default pricing',$pricing):null));
        }
        // An empty Show filter's own message already names the left-out TLDs and their fix.
        $explained=$this->show()!==null&&$this->getTableRecords()->isEmpty()&&$this->emptyHeading()===self::LEFT_OUT;
        if(!$explained&&($hidden=$this->reads()->hiddenWarnings())['count']>0){
            $count=$hidden['count'];$one=$count===1;$shared=SellTable::sharedCause($hidden['causes']);
            $said=$shared!==null&&array_diff($hidden['causes'],array_column($saved['warnings'],'cause'))===[];
            // With For sale or Show on, a left-out TLD may be off this list as well as on another page.
            $where=($one?'It is':'They are').($this->switchedOn('for_sale')||$this->show()!==null?' not shown on this page.':' on another page of this list.');
            $fix=$shared===null?'Open '.($one?'it':'each one').' to fix the pricing.':($said?'':$shared);
            $more=$count-count($hidden['rows']);
            $heading=$one?'Prices left out for '.$hidden['rows'][0]['tld']:'Prices left out for '.number_format($count).($saved['warnings']===[]?'':' more').' TLDs';
            $open=static fn(array $row)=>Sheet::link('open-omitted-'.$row['id'],'Open '.$row['tld'],TldResource::getUrl('view',['record'=>$row['id']]));
            $reason=trim($where.' '.$fix);
            $rows=[Row::notice('hidden-prices',Value::state(State::NeedsReview,Reader::Staff,$reason),$shared===null?($one?$open($hidden['rows'][0]):null):($pricing===null||$said?null:Sheet::link('open-default-pricing','Edit default pricing',$pricing)))];
            if($shared===null&&!$one){
                foreach($hidden['rows'] as $row){$rows[]=Row::make('TLD',Value::fact(Fact::names([$row['tld']])))->key('omitted-'.$row['id'])->actions($open($row));}
                if($more>0){$rows[]=Row::make('More TLDs',Value::fact(Fact::count($more)));}
            }
            $components[]=Sheet::single([Sheet::section($heading,$rows)]);

        }
        return $schema->components([...$components,EmbeddedTable::make()]);
    }
    private function emptyHeading(): string
    {
        if(!$this->otherNarrowing()){
            return $this->switchedOn('for_sale')&&$this->reads()->rows(null)->exists()?'No TLDs are for sale.':'No prices yet.';
        }
        $only=$this->show()!==null&&!$this->hasTableSearch()&&!$this->otherFilters();
        return $only&&$this->reads()->leftOutExplains($this->show())?self::LEFT_OUT:'No TLDs match.';
    }
    private const LEFT_OUT='No prices to show. Some TLDs are left out.';
    private function focused(): bool {return $this->tld!==null&&$this->getTableSearch()===$this->tld;}
    private function switchedOn(string $filter): bool {return (bool)($this->getTableFilterState($filter)['isActive']??false);}
    private function otherFilters(): bool
    {
        return $this->switchedOn('country')||filled($this->getTableFilterState('cheaper')['value']??null)||$this->switchedOn('no_cost')||$this->switchedOn('needs_attention')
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
            return ($restore!==''?$restore.' ':'').($shared===null?($restore!==''?"For the other TLDs, clear filters, then open each one and use Edit prices.":"Their pricing can't be read. Clear filters, then open each one and use Edit prices."):$shared);
        }
        if($this->otherNarrowing()){return null;}
        if($this->emptyHeading()==='No TLDs are for sale.'){return 'Clear filters to see every TLD.';}
        return $this->readerNeedsAttention()?'No prices have been read from this account.':'Prices appear after the first update.';
    }
    private ?array $fields=null;
    private ?array $feeds=null;
    /** @return list<string> the main line's shown price and cost cells, as action:field */
    private function moneyFields(): array
    {
        if($this->fields!==null){return $this->fields;}
        $shown=$this->getTable()->getVisibleColumns();$this->fields=[];
        foreach(array_keys(SellTable::SALES) as $action){foreach(['price','cost'] as $field){if(isset($shown[$action.'_'.$field])){$this->fields[]=$action.':'.$field;}}}
        return $this->fields;
    }
    /** A wait on the price feed shows once per account above the list. @return array<int,array> */
    private function feeds(): array
    {
        if($this->feeds!==null){return $this->feeds;}
        $this->feeds=[];
        foreach($this->getTableRecords()->items() as $row){
            if(($main=$this->reads()->main($row))===null||isset($this->feeds[$main->server_id])){continue;}
            $cells=[$this->reads()->status($row,$this->moneyFields())['step'],...array_map(fn(string $field)=>$this->reads()->cell($row,...explode(':',$field)),$this->moneyFields())];
            $wait=collect($cells)->first(static fn(array $cell)=>!empty($cell['feedWait'])&&empty($cell['sellerChoice'])&&empty($cell['accountFailure'])&&empty($cell['setup']));
            if($wait!==null){$this->feeds[(int)$main->server_id]=$wait+['tone'=>'gray'];}
        }
        return $this->feeds;
    }
    /** A search or filter is why rows are gone, so the way back is to clear it, not to read prices again. */
    private function narrowed(): bool {return $this->otherNarrowing()||$this->switchedOn('for_sale');}
    /** A column whose cells show one line per registrar account. */
    private function lines(string $name,string $label,\Closure $line): LineColumn
    {
        return LineColumn::make($name)->label($label)->marked(fn(OfferRow $record)=>$this->reads()->sellerAt($record))
            ->state(fn(OfferRow $record)=>array_map(fn(Tld $tld)=>$line($record,$tld),$this->reads()->lines($record)));
    }
    private static function amount(array $cell): string|HtmlString|null
    {
        if($cell['text']===null||$cell['tone']===null&&$cell['hint']===null){return $cell['text'];}
        $hint=$cell['hint']===null?'':' x-tooltip="{content:'.e(\Illuminate\Support\Js::from($cell['hint'])).',theme:$store.theme}"';
        return new HtmlString('<span class="domains-amount-'.e($cell['tone']??'plain').'"'.$hint.'>'.e($cell['text']).'</span>');
    }
    /** Label the first visible amount of each kind, even when staff hide a column. */
    private function amountKeys(string $action,string $field): \Closure
    {
        return function(OfferRow $record)use($action,$field): array {
            $visible=$this->getTable()->getVisibleColumns();
            return array_map(function(Tld $line)use($record,$visible,$action,$field): bool {
                foreach(array_keys(SellTable::SALES) as $sale){
                    if(isset($visible[$sale.'_'.$field])&&$this->reads()->limit($line,$sale)===null&&$this->reads()->amount($record,$line,$sale,$field)['text']!==null){return $sale===$action;}
                }
                return false;
            },$this->reads()->lines($record));
        };
    }
    private const PROFIT_HELP='Profit is the price shown minus each registrar’s cost and the estimated card fee. Green marks higher profit at that price. Switching can change the price. Red marks a loss.';
    /** Cost, Price and Profit for one sale. A registrar that can't do it says so in the middle one. */
    private function moneyGroup(string $action): ColumnGroup
    {
        $column=fn(LineColumn $column)=>$column->alignEnd()->extraHeaderAttributes(['class'=>'domains-sell-'.$action])->extraCellAttributes(['class'=>'domains-sell-'.$action.' domains-sell-'.str($column->getName())->after('_')])
            ->visible(fn()=>$this->canSeeCosts())->toggleable();
        $amount=function(string $field)use($action):\Closure {
            return function(OfferRow $record,Tld $line)use($action,$field){
                if($this->reads()->offersNothing($line)){return null;}
                $shown=array_values(array_filter(['cost','price','profit'],fn(string $name)=>isset($this->getTable()->getVisibleColumns()[$action.'_'.$name])));
                if(($limit=$this->reads()->limit($line,$action))!==null){return $field===$shown[intdiv(count($shown),2)]?new HtmlString('<span class="domains-amount-limit">'.e($limit).'</span>'):null;}
                // The price stands with the registrar that sells the TLD, or would.
                if($field==='price'){return $this->reads()->main($record)?->is($line)?self::amount($this->reads()->cell($record,$action,'price')):null;}
                $amount=self::amount($this->reads()->amount($record,$line,$action,$field));
                // An old cost says so where its profit would stand.
                return $field===end($shown)&&($why=$this->reads()->oldCost($record,$line,$action))!==null?HelpHint::beside((string)$amount,$why):$amount;
            };
        };
        return ColumnGroup::make(SellTable::SALES[$action],[
            $column($this->lines($action.'_cost','Cost',$amount('cost'))->phoneKeys($this->amountKeys($action,'cost')))->sortable(condition:fn()=>$action==='register'&&$this->years()===1,query:fn(Builder $query,string $direction)=>$query->orderBy('register_cost',$direction)),
            $column($this->lines($action.'_price','Price',$amount('price')))->headerTooltip($action==='register'?'Saved price for the chosen years. It can still appear when sales are off. '.self::PROFIT_HELP:null),
            $column($this->lines($action.'_profit','Profit',$amount('profit'))->phoneKeys($this->amountKeys($action,'profit')))->headerTooltip($action==='register'?self::PROFIT_HELP:null),
        ])->extraHeaderAttributes(['class'=>'domains-sell-'.$action]);
    }
    /** One registrar's place in the Status column: the TLD's sale state, or the mark that moves its new orders there. */
    private function statusLine(OfferRow $record,Tld $line): HtmlString
    {
        $state=$this->reads()->main($record)?->is($line)?$this->reads()->status($record,$this->moneyFields()):$this->reads()->other($line);
        if($state===null){return $this->sellMark($line);}
        $badge=$this->badges[$state['tone'].':'.$state['label']]??=view('filament::components.badge',['color'=>$state['tone'],'size'=>'sm','slot'=>new HtmlString(e($state['label']))])->render();
        $url=match($state['step']['open']??null){'tld'=>TldResource::getUrl('view',['record'=>$line->id]),'account'=>RegistrarAccount::getUrl(['account'=>$line->server_id]),default=>null};
        if($url!==null){$badge='<a href="'.e($url).'">'.$badge.'</a>';}
        $html='<span class="domains-sell-state" '.(new \Illuminate\View\ComponentAttributeBag(StatusMark::attributes($state['tone'],'sell-'.SellTable::key($line))))->toHtml().'>'.$badge.'</span>';
        return ($state['why']??null)===null?new HtmlString($html):HelpHint::beside($html,$state['why'],'Why .'.$line->tld.' is '.lcfirst($state['label']));
    }
    private ?bool $maySell=null;
    /** Each status is drawn once a page. @var array<string,string> */
    private array $badges=[];
    /** Only staff who can move orders get a button. */
    private function sellMark(Tld $line): HtmlString
    {
        $mark='<svg viewBox="0 0 16 18" aria-hidden="true"><path d="M8 1 15 5v8l-7 4-7-4V5z"/></svg>';
        if(!($this->maySell??=SellHere::allowed())){return new HtmlString('<span class="domains-sell-mark">'.$mark.'<span class="domains-sr">Not the registrar for new orders</span></span>');}
        return new HtmlString('<button type="button" class="domains-sell-mark" aria-label="Sell .'.e($line->tld).' at '.e($this->reads()->name($line)).'" wire:click="mountAction(\'sellHere\','
            .e(\Illuminate\Support\Js::from(['tld'=>$line->tld,'server'=>(int)$line->server_id])).')"><span>Sell here</span></button>');
    }
    public function sellHereAction(): Action {return SellHere::action();}
    /** Another registrar sells a TLD now, so its row reads afresh. */
    public function movedOrders(): void {$this->move=[];$this->reload();}
    /** Bulk edit's fields. With one TLD they say what that TLD has now, since this is also how a single row is edited. */
    private function editFields(OfferRow|null $one): array
    {
        $rule=$one===null?null:$this->reads()->rule((int)$one->server_id);$longest=($one?->longest?:null)??$rule['years']??null;$transfer=$one?->transfer??$rule['transfers']??null;
        // A saved null term reads back as 0: no own term, so the default applies.
        $tld=$one===null?null:Tld::where('server_id',$one->server_id)->where('tld',$one->tld)->first();
        if($tld!==null){
            try{$transfer=\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::savedTransfers($tld,$rule);}
            catch(\JsonException|\TypeError){$transfer=null;} // Leave unreadable intent unchanged; the save still refuses it.
        }
        $readiness=$one===null?[]:\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::termReadiness($this->bindingOf((int)$one->server_id),$one->tld);
        $years=TermSupport::years();
        $keep=static fn(?string $now)=>[self::KEEP=>$now===null?'Leave as is':'Leave as is ('.$now.')'];
        return [
            Select::make('choice')->label('Sell')->inlineLabel()->required()->selectablePlaceholder(false)->default(self::KEEP)->options([self::KEEP=>'Leave as is','rule'=>'Use the default rule','sell'=>'Sell','skip'=>"Don't sell"])
                ->hintAction(HelpHint::make($one===null?'Use the default rule clears Sell or Don’t sell for these TLDs. Cost limits and each row’s terms still apply.':'Use the default rule clears Sell or Don’t sell for this TLD. Cost limits and its terms still apply.')),
            Select::make('longest')->label('Longest term')->inlineLabel()->required()->selectablePlaceholder(false)->default(self::KEEP)
                ->options($keep($longest===null?null:$longest.' '.($longest===1?'year':'years'))+array_map(fn(int $y)=>$y.' '.($y===1?'year':'years'),array_combine($years,$years))),
            Select::make('transfer')->label('Transfers')->inlineLabel()->required()->selectablePlaceholder(false)->default(self::KEEP)->options($keep($transfer===null?null:($transfer?'On':'Off'))+['on'=>'On','off'=>'Off']),
            ...($tld!==null?[Html::make(fn()=>view('domains::admin.term-prices',['prices'=>\Paymenter\Extensions\Servers\Domains\Staff\Settings\AccountChecklist::termPrices($tld),'refresh'=>\Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts::snapshot($tld)['refresh']??[]]))]:[]),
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
        if ($all) { $query->whereKeyNot($keys); } else { $query->whereKey($keys); }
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
            ->emptyStateActions([Action::make('clear')->label(fn()=>$this->show()!==null||$this->otherFilters()||$this->switchedOn('for_sale')?'Clear filters':'Clear search')->color('gray')
                ->visible(fn()=>$this->narrowed()&&!$this->focused())->action(function():void {$this->removeTableFilters();$this->resetTableSearch();})])
            // The heading and its next step read as one line, so the empty state's Clear filters is the one clear button.
            ->filtersRemoveAllAction(fn(Action $action)=>$action->hidden(fn()=>$this->getTableRecords()->isEmpty()))
            ->columnManagerColumns(2)->columnManagerWidth(\Filament\Support\Enums\Width::Small)
            // Merged, so the panel skin's table class stays and this head matches every other table.
            ->extraAttributes(['class'=>'domains-sell-table'],merge:true)
            ->filters([
                Filter::make('for_sale')->label('For sale')->query(fn($query)=>$this->reads()->forSale($query)),
                Filter::make('country')->label('Country TLDs')->query(fn($query)=>$query->where(fn($q)=>$q->where('tld','like','__')->orWhere('tld','like','%.__'))),
                Filter::make('no_cost')->label('No cost yet')->query(fn($query)=>$query->whereNull('register_cost')),
                SelectFilter::make('registrar_key')->label('Registrar')->options(Accounts::NAMES),
                SelectFilter::make('server_id')->label('Registrar account')->options(fn()=>$this->accounts()),
                Filter::make('needs_attention')->label('Terms need attention')->query(function($query){
                    $account=filter_var($this->getTableFilterState('server_id')['value']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:$this->account;
                    return $query->whereIn('id',TldTerms::summary($account?:null)['attention']);
                }),
                SelectFilter::make('cheaper')->label('Cheaper elsewhere')->visible($costs)->options(['any'=>'Any',...SellTable::SALES])
                    ->query(fn($query,array $data)=>blank($data['value']??null)?$query:$this->reads()->cheaperElsewhere($query,(string)$data['value'])),
                SelectFilter::make('show')->label('Show')->placeholder(PriceList::FILTERS['all'])->visible($costs)->options(array_diff_key(PriceList::FILTERS,['all'=>true]))
                    ->indicateUsing(fn(array $state)=>($value=self::showFilter($state['value']??null))===null?null:PriceList::FILTERS[$value])
                    ->query(fn($query,array $data)=>($value=self::showFilter($data['value']??null))===null?$query:$this->reads()->only($query,$value,$this->warningCandidates)),
            ])
            ->columns([
                TableColumns::identity(TextColumn::make('tld')->label('TLD')->extraCellAttributes(['class'=>'domains-sell-pin'])->extraHeaderAttributes(['class'=>'domains-sell-pin'])->fontFamily('mono')->sortable()->formatStateUsing(fn(string $state)=>'.'.$state)
                    ->url(fn(OfferRow $record) => $this->detailUrl($record)),fn(OfferRow $record) => $this->detailUrl($record))
                    ->searchable(query:fn($query,string $search)=>$query->where('tld','like','%'.strtolower(ltrim(trim($search),'.')).'%')),
                $this->lines('registrar','Registrar',fn(OfferRow $record,Tld $line)=>$this->reads()->name($line))->toggleable(),
                $this->lines('status','Status',fn(OfferRow $record,Tld $line)=>$this->statusLine($record,$line))->disabledClick()->toggleable(),
                ...array_map(fn(string $action)=>$this->moneyGroup($action),array_keys(SellTable::SALES)),
                TextColumn::make('renewal')->label('Renewal price')->visible(fn()=>!$this->canSeeCosts())->alignEnd()->extraCellAttributes(['data-label'=>'Renewal price'])
                    ->state(fn(OfferRow $record)=>$this->reads()->renewal($record)),
                $this->lines('account_name','Registrar account',fn(OfferRow $record,Tld $line)=>new HtmlString(e($this->accounts()[(int)$line->server_id]??'').DemoData::label($this->reads()->isDemo($line),$this->reads()->isTest($line),inline:true)))->extraCellAttributes(['class'=>'domains-sell-more'])->toggleable(isToggledHiddenByDefault:true),
                $this->lines('holders','Domains',fn(OfferRow $record,Tld $line)=>Fact::count($this->reads()->holders($line))->text)->alignEnd()->extraCellAttributes(['class'=>'domains-sell-more'])->toggleable(isToggledHiddenByDefault:true),
                $this->lines('terms','Terms',fn(OfferRow $record,Tld $line)=>$this->reads()->terms($line))->extraCellAttributes(['class'=>'domains-sell-more'])->toggleable(isToggledHiddenByDefault:true),
                LineColumn::make('pricing')->label('Pricing')->visible($costs)->extraCellAttributes(['class'=>'domains-sell-more'])->toggleable(isToggledHiddenByDefault:true)->state(fn(OfferRow $record)=>[$this->reads()->pricing($record)]),
                $this->lines('three_years','3-year cost',fn(OfferRow $record,Tld $line)=>$this->reads()->threeYears($line))->alignEnd()->visible($costs)->extraCellAttributes(['class'=>'domains-sell-more'])->toggleable(isToggledHiddenByDefault:true),
                $this->lines('restore_cost','Restore cost',fn(OfferRow $record,Tld $line)=>$this->reads()->restoreCost($line))->alignEnd()->visible($costs)->extraCellAttributes(['class'=>'domains-sell-more'])->toggleable(isToggledHiddenByDefault:true),
                $this->lines('privacy','WHOIS privacy',fn(OfferRow $record,Tld $line)=>$this->reads()->privacy($line))->extraCellAttributes(['class'=>'domains-sell-more'])->toggleable(isToggledHiddenByDefault:true),
            ])
            ->currentSelectionLivewireProperty('selectedTableRecords')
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
                    ->action(fn(array $data,$records)=>$this->bulkEdit($data,$records->pluck('tld')->all())),
            ]);
    }
}
