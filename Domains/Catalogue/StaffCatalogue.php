<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue;
use Paymenter\Extensions\Servers\Domains\Staff\Access\StaffGrants;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRule, PricingRules};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\{NextSteps, PriceList, Snapshots, TldFacts, TldTerms};

use App\Models\Server;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Offers;
use Paymenter\Extensions\Servers\Domains\Models\{Account,OfferRow,Tld};
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferTerms;

/** Bounded Staff snapshots over bound identities; recovery only hints the existing read queue. */
final class StaffCatalogue
{
    public static function routed(): ?self { return CallerRouting::resolve(self::class); }
    /** Staff stops that Start selling can lift. */
    public const ACCOUNT_BATCH = 350;
    /** Endings whose offers a sales summary loads at once. Each can bring about twenty price rows, so the batch bounds the memory. */
    public const SALES_BATCH = 100;
    public const STARTS=['staff_stopped','staff_term_stopped','renewal_stopped'];
    public function __construct(private readonly CallerPorts $ports,private readonly Clock $clock,private readonly ?OfferWork $work=null,private readonly ?\Closure $readable=null) {}
    public function readable(AccountBinding $b,bool $requireFeed=true): bool
    {
        Staff::requireView();
        return AccountPageReads::get(__METHOD__, $b->fingerprint.':'.(int) $requireFeed,
            fn () => $this->readable!==null&&($this->readable)($b,$requireFeed));
    }
    public function progress(int $server): array
    {
        Staff::requireView();
        return $this->work?->status(AccountBindings::binding(Account::pageOrFail($server)))??['state'=>'idle'];
    }
    /** Staff-only recovery hints. Scoped sales views may also enqueue on the retained worker.
     * @param ?array $once account and settings reads (binding, readable, queue status and sync, pricing defaults) shared by
     * every action of one table build. The caller owns it for one request; this routed catalogue never keeps it. */
    public function nextSteps(Collection $tlds,array $rows,string $action,int $term,?array &$once=null,bool $queueRecovery=true): array
    {
        Staff::requireView();$out=[];$once??=[];
        $steps=new NextSteps($this,$this->clock,$this->work);
        foreach($tlds as $t){$key=$t->server_id.':'.$t->tld;$out[$key]=$steps->next($t,$rows[$key]['offers']??[],$action,$term,$once,$queueRecovery);}
        return $out;
    }
    /** Derive safe recovery text before cost-bearing offers are removed from the public staff page DTO. */
    public function recovery(Collection $tlds,string $action,int $term): array
    {
        $page=$this->snapshots($tlds);$rows=[];
        foreach($tlds as $t){$rows[$t->server_id.':'.$t->tld]=$page[$t->id];}
        return $this->nextSteps($tlds,$rows,$action,$term);
    }
    /** The row's pricing rule. The business default and card fee are read once per call; if either can't be read,
     * each row reads them itself so its own rule still decides. */
    public static function ruleOnce(Tld $t,array &$once): array
    {
        if(!array_key_exists('pricing',$once)){
            try{$fee=CardFee::read();$once['pricing']=[(new PricingRules)->defaultRule(false,$fee),$fee];}catch(\DomainException|\InvalidArgumentException){$once['pricing']=null;}
        }
        return $once['pricing']===null?Pricing::rule($t):Pricing::rule($t,...$once['pricing']);
    }
    /** Each offer's saved cost, keyed by action and term. */
    public static function costs(array $offers): array
    {
        $costs=[];foreach($offers as $offer){if($c=$offer->observation()){$costs[$c->key()]=$c;}}
        return $costs;
    }
    /** Form preview uses the same staff evidence as publishing. */
    public function preview(Tld $t,array $rule): array
    {
        $out=[];$offers=$this->snapshots(collect([$t]))[$t->id]['offers'];$costs=self::costs($offers);$now=$this->clock->now();$quotes=[];
        foreach($offers as $key=>$offer){$d=$offer->decision;$cost=$offer->observation();if($cost===null){continue;}
            $new=Retail::quote($cost,$rule,$costs);
            // Publication preserves contractual annual renewal retail without a fresh positive quote.
            if($d->action==='renew'&&$d->term===1&&($new===null||PricingRule::units($new,2)<1||!$cost->fresh($now))){$new=OfferState::money($t->catalogue_retained_annual_retail,2);}
            $quotes[$key]=$new;
        }
        $published=array_filter($quotes,static fn($q)=>$q!==null&&PricingRule::units($q,2)>=1);
        foreach($offers as $key=>$offer){$d=$offer->decision;$cost=$offer->observation();if($cost===null){continue;}
            $new=$quotes[$key];$total=$cost->total;
            $renewal=$d->action==='renew';
            $renewalShortfall=$renewal&&$new!==null&&$total!==null&&!PricingRule::covers($new,$total);
            $out[]=['action'=>$d->action,'term'=>$d->term,'cost'=>$total,'current'=>$offer->staffRetail(),'new'=>$new,'synced'=>$cost->fresh($now),
                'hold'=>$renewal?null:$offer->afterPublishing($published,$now),'alert'=>$renewalShortfall?'below_cost':null];
        }
        return $out;
    }
    public function rows(array $bindings,?string $focus): \Illuminate\Database\Eloquent\Builder
    {
        $costs=Staff::requireView()->costs;
        $q=TldFacts::bound(DB::table('domains_tlds'))->where(function($q)use($bindings):void {
            foreach($bindings as $b){$q->orWhere(fn($q)=>$q->where('domains_tlds.server_id',$b->serverId)->where('domains_tlds.account_fingerprint',$b->fingerprint));}
            if(!$bindings){$q->whereRaw('1=0');}
        });
        $cost=DB::table('domains_prices')->where('action','register')->where('term',1)->where('currency','USD');
        $q->leftJoinSub($cost,'p',fn($j)=>$j->on('p.server_id','=','domains_tlds.server_id')->on('p.tld','=','domains_tlds.tld')->on('p.account_fingerprint','=','domains_tlds.account_fingerprint'));
        $intent="case when json_valid(domains_tlds.catalogue_intent) then domains_tlds.catalogue_intent else null end";
        $extract='p.wholesale';
        $q->select('domains_tlds.id','domains_tlds.server_id','domains_tlds.registrar_key','domains_tlds.account_fingerprint','domains_tlds.tld')
            ->selectRaw('null as renew_cost,null as transfer_cost,null as high_cost,null as prices,null as read_at,1 as listed')
            ->selectRaw("case json_extract($intent, '$.sell') when true then 'sell' when false then 'skip' else null end as choice")
            ->selectRaw("json_extract($intent, '$.longest') as longest,json_extract($intent, '$.transfers') as transfer")
            ->selectRaw(($costs?'case when p.cost_enabled = 1 then cast('.$extract.' as decimal(18,4)) else null end':'null').' as register_cost');
        return OfferRow::query()->fromSub($q,'domains_offer_rows')->when($focus!==null,fn($q)=>$q->where('tld',$focus));
    }
    public function restorable(Tld $t): array
    {
        $facts=$this->page(collect([$t]))[$t->id]['facts'];
        $safe=$facts&&$facts->fresh($this->clock->now())&&$facts->safeRenewal()&&$facts->supports('renew',1);
        $sells=fn(string $action):bool=>$safe&&$facts->saleInputs($t->registrar_key,$t->tld,$action);
        return ['register'=>$sells('register')?($facts->terms['register']??[]):[],'transfer'=>$sells('transfer')&&$facts->supports('transfer',1)];
    }
    /** Desired term limit stays saved, including inheritance. Current support only gates availability. */
    public function start(Tld $t): array
    {
        Staff::requireView();
        return self::startFor($t,OfferState::decode($t->catalogue_intent),OfferState::decode(Account::where('server_id',$t->server_id)->sole()->catalogue_defaults),
            OfferState::facts($t->catalogue_facts),$this->clock->now(),DB::table('domains_sales_policies')->where('tld',$t->tld)->first());
    }
    public static function startFor(Tld $t,array $raw,array $d,?Facts $facts,\DateTimeImmutable $now,?object $policy): array
    {
        $years=(int)($raw['longest']??$d['defaultLongest']??1);
        $actions=self::startActions($t,$raw,$d,$policy);
        return ['years'=>$years,'actions'=>$actions,'checking'=>!$facts||!$facts->fresh($now),
            'block'=>$actions===[]?null:OfferTerms::termsBlock($facts,(string)$t->registrar_key,$t->tld,
                in_array('register',$actions,true),$years,in_array('transfer',$actions,true),$now)];
    }
    /** Resume the selected seller's actions with its independent transfer restrictions. */
    public static function startActions(Tld $t,array $raw,array $d,?object $policy): array
    {
        if($policy===null||!TldTerms::matches($t,(array)$policy)){return [];}
        return array_keys(array_filter([
            'register'=>(bool)$policy->register_enabled,
            'transfer'=>$policy->transfer_enabled&&Intent::transfersOn($raw,$d),
        ]));
    }
    public function setting(Tld $t,string $key): bool|int
    {
        Staff::requireView();
        try{$raw=OfferState::decode($t->catalogue_intent);$d=OfferState::decode(Account::pageOrFail((int)$t->server_id)->catalogue_defaults);}
        catch(\Throwable){return in_array($key,['min_years','max_years'],true)?1:false;}
        return match($key){'min_years'=>1,'max_years'=>(int)($raw['longest']??$d['defaultLongest']??1),
            'enabled'=>($raw['sell']??$d['defaultSell']??true)&&($raw['stops']??[])!==['register','renew','transfer'],
            default=>($key==='renew'||!($raw['salesPaused']??false))&&!in_array($key,$raw['stops']??[],true)&&($key!=='transfer'||Intent::transfersOn($raw,$d))};
    }
    public function own(Tld $t): ?bool {Staff::requireView();try{return Pricing::hasOwn($t);}catch(\JsonException|\TypeError){return null;}}
    public function rule(int $server): array
    {
        $grants=Staff::requireView();$d=OfferState::decode(Account::where('server_id',$server)->sole()->catalogue_defaults);
        $i=new Intent(...array_intersect_key($d,get_object_vars(new Intent)));
        return ['mode'=>$i->defaultSell?'except':'only','max_cost'=>$grants->costs?$i->maxAnnualCost:null,'years'=>$i->defaultLongest,'transfers'=>$i->defaultTransfers];
    }
    /** The saved defaults one by one for the form, so one bad value leaves the others to keep. Unreadable values are left out;
     * a missing value reads as the built-in default. The cost limit is left out for staff without Costs. */
    public function ruleFields(int $server): array
    {
        $grants=Staff::requireView();
        try{$d=OfferState::decode(Account::where('server_id',$server)->sole()->catalogue_defaults);}catch(\JsonException|\TypeError){return [];}
        $d+=get_object_vars(new Intent);$fields=[];
        if(is_bool($d['defaultSell'])){$fields['mode']=$d['defaultSell']?'except':'only';}
        if(is_int($d['defaultLongest'])&&TermSupport::valid($d['defaultLongest'])){$fields['years']=$d['defaultLongest'];}
        if(is_bool($d['defaultTransfers'])){$fields['transfers']=$d['defaultTransfers'];}
        if($grants->costs&&($d['maxAnnualCost']===null||is_string($d['maxAnnualCost'])&&PricingRule::wholesale($d['maxAnnualCost'])!==null)){$fields['max_cost']=$d['maxAnnualCost'];}
        return $fields;
    }
    public function pricing(int $server,?Tld $t=null): array
    {
        Staff::requireView();return Pricing::rule($t);
    }
    public function fee(int $server): array
    {Staff::requireView();return CardFee::read();}
    /** Sale filtering needs eligibility only, not page prices, queue history or holder counts. Each ending is reduced to that as it is evaluated.
     * Each load is capped at the reader's 500 identities. Results live in the caller's request only. */
    public function saleIds(Collection $tlds): array
    {
        Staff::requireView();if($tlds->count()>500){throw new \DomainException('Sale filter exceeds 500 rows.');}
        if($tlds->isEmpty()){return [];}
        $accounts=Account::whereIn('server_id',$tlds->pluck('server_id'))->get()->keyBy('server_id');$queries=[];
        foreach($tlds->groupBy('server_id')as$server=>$rows){$queries[]=new Query(AccountBindings::binding($accounts[$server]),$rows->pluck('tld')->all(),'register');}
        $byIdentity=$tlds->keyBy(static fn(Tld $t)=>$t->server_id.':'.$t->tld);$sold=[];
        $this->ports->displayBatch($queries,Context::Staff,static function(AccountBinding $b,string $name,array $offers)use($byIdentity,&$sold):void {
            $key=$b->serverId.':'.$name;$sold[$key]=in_array(true,self::storefront($byIdentity[$key],$offers),true);
        });
        $ids=[];$once=[];
        foreach($byIdentity as $key=>$t){
            try{self::ruleOnce($t,$once);}catch(\Throwable){continue;}
            if($sold[$key]){$ids[]=(int)$t->id;}
        }
        return $ids;
    }
    /** The storefront's rule (AcquisitionOffers::display): a registration or transfer sells only with a current annual
     * renewal on the same account, and a transfer only where checkout takes one. Staff "For sale" follows it, so both agree.
     * @return array{register:bool,transfer:bool} the actions the storefront offers */
    public static function storefront(Tld $t,array $offers): array
    {
        $renewal=isset($offers['renew:1'])&&$offers['renew:1']->decision->available;$sold=['register'=>false,'transfer'=>false];
        foreach($offers as$offer){if($renewal&&isset($sold[$offer->decision->action])&&$offer->decision->available){$sold[$offer->decision->action]=true;}}
        return ['register'=>$sold['register'],'transfer'=>$sold['transfer']&&self::open((string)$t->registrar_key,$t->tld,'transfer')];
    }
    /** Same evaluator and observation evidence as the public adapter. A list that hides its Domains column leaves the counts out. */
    public function page(Collection $tlds,bool $holders=true): array { return $this->pageFor($tlds,Staff::requireView(),$holders); }
    /** One account's sales by TLD id, shared by its status and checklist. */
    public function saleSnapshots(AccountBinding $binding): array
    {
        $sales = [];
        Tld::where('server_id', $binding->serverId)->where('account_fingerprint', $binding->fingerprint)
            ->chunkById(self::SALES_BATCH, function ($rows) use (&$sales): void {
                $sales += $this->accountSales($rows);
            });
        return $sales;
    }
    /** Account-wide summaries only need the sales decisions. The caller loads SALES_BATCH endings at a time. */
    public function accountSales(Collection $tlds): array
    {
        return (new Snapshots($this->ports, $this->clock))->load($tlds, Staff::requireView(), salesOnly: true);
    }
    /** One rights read covers the page: snapshot costs and the offers left for staff without costs. */
    private function pageFor(Collection $tlds,StaffGrants $grants,bool $holders=true): array
    {
        $out=[];
        foreach($tlds->chunk(self::ACCOUNT_BATCH) as $chunk){$out+=(new Snapshots($this->ports,$this->clock))->load($chunk,$grants,holders:$holders);}
        if(!$grants->costs){foreach($out as &$row){$row['offers']=[];}}
        return $out;
    }
    private function snapshots(Collection $tlds,?StaffGrants $grants=null): array
    { return (new Snapshots($this->ports,$this->clock))->load($tlds,$grants??Staff::requireView()); }
    public const NOT_OFFERED='Not offered';
    /** False where our own rules keep a sale closed at every registrar, whatever it charges. */
    public static function open(string $registrar,string $tld,string $action): bool
    { return TermSupport::annualBilling($tld)&&($action!=='transfer'||Offers::transferEnding($registrar,$tld)); }
    /** The registrar's own terms for one action when they leave out this many years, or null when it offers them. */
    public static function limit(string $tld,?Facts $facts,array $offers,string $action,int $years): ?string
    {
        $all=TermSupport::publicYears($action);$now=app(Clock::class)->now();
        // A refusal counts while it is current. After that the price read decides again.
        $cost=static fn(int $n)=>($offers[$action.':'.$n]??null)?->observation();$refused=static fn(int $n)=>$cost($n)?->enabled===false&&$cost($n)->fresh($now);
        // We bill these one year at a time, so their saved terms are empty by our rule. Only a refusal is the registrar's.
        if(!TermSupport::annualBilling($tld)){return $refused($years)?self::NOT_OFFERED:null;}
        $terms=$facts?->terms[$action]??(in_array($years,$all,true)?null:$all);
        if($terms===null||in_array($years,$terms,true)){
            if(!$refused($years)){return null;}
            $terms=array_values(array_filter($all,static fn(int $n)=>$cost($n)?->enabled===true));
        }
        if($terms===[]){return self::NOT_OFFERED;}
        $say=static fn(int $n,string $word)=>$n.($n===1?' year ':' years ').$word;
        return match(true){count($terms)===1&&$terms[0]===1=>$say(1,'only'),min($terms)>$years=>$say(min($terms),'minimum'),max($terms)<$years=>$say(max($terms),'maximum'),default=>self::NOT_OFFERED};
    }
    /** The cost to compare registrars and count profit on, or null once the last price read is too old to sell on. */
    public static function currentCost(?Cost $cost): ?string
    { return $cost?->fresh(app(Clock::class)->now())?$cost->total:null; }
    /** TLDs that another account can sell for less than the one that takes new orders, for one action or any.
     * @param array<int,\Paymenter\Extensions\Servers\Domains\Data\AccountBinding> $bindings @return list<string> */
    public function cheaperElsewhere(array $bindings,int $years,?string $action): array
    {
        abort_unless(Staff::requireView()->costs,403);
        $actions=$action===null?array_keys(PriceList::ACTIONS):[$action];
        // The database narrows the list to a lower saved cost; the terms below decide as each row's own line does.
        $pairs=DB::table('domains_prices as other')
            ->join('domains_sales_policies as policy','policy.tld','=','other.tld')
            ->join('domains_prices as own',fn($join)=>$join->on('own.tld','=','other.tld')->on('own.server_id','=','policy.server_id')
                ->on('own.account_fingerprint','=','policy.account_fingerprint')->on('own.action','=','other.action')->on('own.term','=','other.term')->on('own.currency','=','other.currency'))
            ->whereIn('other.server_id',array_keys($bindings))->whereIn('other.account_fingerprint',array_map(fn($b)=>$b->fingerprint,array_values($bindings)))
            ->whereColumn('other.server_id','!=','own.server_id')->where(['other.term'=>$years,'other.currency'=>'USD','other.cost_enabled'=>true,'own.cost_enabled'=>true])
            ->whereIn('other.action',$actions)->whereColumn('other.wholesale','<','own.wholesale')
            ->get(['other.tld','other.action','other.server_id','own.server_id as seller_id','other.id','own.id as own_id']);
        // An old cost never wins, and nothing wins against one.
        if(($freshness=CatalogueFreshness::readable())===null){return [];}$current=[];
        foreach(OfferState::query('domains_prices')->whereIn('id',$pairs->pluck('id')->merge($pairs->pluck('own_id'))->unique())->get() as $p){
            $cost=OfferState::savedCost($p);$current[$p->id]=$cost!==null&&self::currentCost($freshness->cost($cost))!==null;
        }
        $pairs=$pairs->filter(static fn($p)=>$current[$p->id]&&$current[$p->own_id]);
        $facts=TldFacts::bound(Tld::query()->whereIn('tld',$pairs->pluck('tld')->unique()))->get(['server_id','tld','catalogue_facts'])
            ->mapWithKeys(fn(Tld $t)=>[$t->server_id.':'.$t->tld=>OfferState::savedFacts($t->catalogue_facts)]);
        return $pairs->filter(fn($p)=>$facts->has($p->server_id.':'.$p->tld)&&self::open($bindings[$p->server_id]->registrarKey,$p->tld,$p->action)&&self::limit($p->tld,$facts[$p->server_id.':'.$p->tld],[],$p->action,$years)===null
            &&self::limit($p->tld,$facts[$p->seller_id.':'.$p->tld]??null,[],$p->action,$years)===null)->pluck('tld')->unique()->values()->all();
    }
    /** One sale's estimated profit after the card fee, and whether it loses money.
     * @return array{profit:?string,below_cost:bool,loses_money:bool} */
    public static function margin(?string $price,?string $cost,array $fee): array
    {
        $profit=$price!==null&&$cost!==null?CardFee::profit($price,$cost,$fee):null;
        return ['profit'=>$profit,'below_cost'=>$profit!==null&&!PricingRule::covers($price,$cost),'loses_money'=>$profit!==null&&str_starts_with($profit,'-')];
    }
    /** Shared settings are validated independently so a bad default cannot hide a valid own rule. */
    private static function pricingState(): array
    {
        try{$fee=CardFee::read();}catch(\DomainException|\InvalidArgumentException){$fee=null;}
        try{$default=(new PricingRules)->defaultRule(false,$fee??CardFee::NONE);}catch(\DomainException|\InvalidArgumentException){$default=null;}
        return ['fee'=>$fee,'default'=>$default];
    }
    private static function pricingCause(Tld $t,array $state,bool $unreadable=false): ?string
    {
        if($state['fee']===null){return 'card_fee';}
        if($unreadable){return 'unreadable';}
        try{$own=Pricing::hasOwn($t);if(!$own&&$state['default']===null){return 'default_rule';}
            Pricing::rule($t,$state['default'],$state['fee']);return null;
        }catch(\DomainException|\InvalidArgumentException){return 'custom_rule';}
    }
    /** Validates saved settings without loading every off-page offer and price.
     * @param iterable<Tld> $tlds @return \Generator<int,array{Tld,string}> each omitted TLD and why */
    public function omissionCauses(iterable $tlds): \Generator
    {
        abort_unless(Staff::requireView()->costs,403);$state=self::pricingState();
        foreach($tlds as $t){
            // Bad account defaults are not a pricing omission: the row's status names them.
            try{OfferState::decode($t->catalogue_intent);OfferState::intent($t,[]);$unreadable=false;}
            catch(\Throwable){$unreadable=true;}
            if(($cause=self::pricingCause($t,$state,$unreadable))!==null){yield [$t,$cause];}
        }
    }
    /** Readable saved costs for one term, by TLD id and action:term, from rows bound to the TLD's current account.
     * For staff figures only, when a TLD has no offers to read them from; never a sale decision. */
    private static function boundCosts(Collection $tlds,int $years): array
    {
        $out=[];$freshness=CatalogueFreshness::readable();
        foreach($tlds->groupBy('server_id') as $id=>$rows){
            $a=Account::where('server_id',$id)->sole();
            $bound=$rows->filter(fn($t)=>$t->account_fingerprint===$a->account_fingerprint&&$t->registrar_key===$a->registrar_key)->keyBy('tld');
            if($bound->isEmpty()){continue;}
            foreach(OfferState::query('domains_prices')->where('server_id',$id)->whereIn('tld',$bound->keys()->all())->where('term',$years)->where('currency','USD')
                ->where('account_fingerprint',$a->account_fingerprint)->where('registrar_key',$a->registrar_key)->orderBy('id')->get() as $p){
                $cost=OfferState::savedCost($p);
                if($cost===null||$cost->action!==$p->action||$cost->term!==(int)$p->term){continue;}
                $out[(int)$bound[$p->tld]->id][$cost->key()]=$freshness?->cost($cost)??$cost;
            }
        }
        return $out;
    }
    /** The matrix/CSV contract uses the exact same page snapshots, chunked without an unbounded SQL IN.
     * @param ?array $read page() of these TLDs, from a table that already has it */
    public function matrix(Collection $tlds,int $years,string $filter='all',?array $read=null): array
    {
        $grants=Staff::requireView();abort_unless($grants->costs,403);$rows=[];$accounts=[];$skipped=[];$warnings=[];
        $state=self::pricingState();$fee=$state['fee'];$default=$state['default'];
        foreach($tlds->chunk(100) as $chunk){$page=$read??$this->pageFor($chunk,$grants,false);$bound=null;
            foreach($chunk as $t){$s=$page[$t->id];$id=(int)$t->server_id;$own=$s['own'];
                if($filter==='default'&&$own===true||$filter==='own'&&$own===false){continue;}
                $name=$accounts[$id]??=Server::whereKey($id)->value('name');
                $identity=['id'=>(int)$t->id,'tld'=>'.'.$t->tld,'server_id'=>$id,'account'=>$name,'years'=>$years,'pricing'=>match($own){true=>'Custom',false=>'Default',null=>null},'currency'=>'USD'];
                if(($cause=self::pricingCause($t,$state,$s['unreadable']))!==null){
                    $skipped[]=[...$identity,'cause'=>$cause];$key=in_array($cause,['custom_rule','unreadable'],true)?$id.':'.$t->tld:$cause;
                    $warnings[$key]??=['server_id'=>$id,'account'=>$name,'cause'=>$cause,'tlds'=>[]];
                    if(!in_array('.'.$t->tld,$warnings[$key]['tlds'],true)){$warnings[$key]['tlds'][]='.'. $t->tld;}
                    continue;
                }
                $rule=Pricing::rule($t,$default,$fee);
                $row=[...$identity,'prices'=>[],
                    'formula'=>'Price = '.PricingRule::describe($rule).($rule['mode']==='fixed'?', times years.':', per year, times years.'),'fee'=>$fee];$below=$loss=false;
                foreach(PriceList::ACTIONS as $action=>$unused){$offer=$s['offers'][$action.':'.$years]??null;$price=$offer?->staffRetail();
                    // A TLD with no offers to read, such as under bad account defaults, still shows its saved costs and losses. Sales stay closed.
                    $cost=$s['offers']!==[]||$action==='transfer'&&$years!==1?$offer?->observation()
                        :(($bound??=self::boundCosts($chunk,$years))[(int)$t->id][$action.':'.$years]??null);
                    if($action==='renew'&&$years===1){$price=OfferState::money($t->catalogue_retained_annual_retail,2);}
                    $current=self::currentCost($cost);$cost=$cost?->total;$old=$cost!==null&&$current===null;
                    ['profit'=>$profit,'below_cost'=>$under,'loses_money'=>$loses]=self::margin($price,$current,$fee);$below|=$under;$loss|=$loses;
                    $row['prices'][$action]=['price'=>$price,'cost'=>$cost,'profit'=>$profit,'revision'=>$offer?->decision->revision->offer,'below_cost'=>$under,'loses_money'=>$loses,'old'=>$old,
                        'status'=>$price===null?($action==='transfer'&&!($s['intent']['transfers']??$s['defaults']['defaultTransfers']??false)?PriceList::TRANSFERS_OFF:'Missing'):($cost===null?'Cost missing':($old?'Cost out of date':($under?'Below cost':($loses?'Loses money after card fee':''))))];}
                if($filter==='below_cost'&&!$below||$filter==='loses_money'&&!$loss){continue;}$rows[]=$row;
            }
        }
        return ['rows'=>$rows,'skipped'=>$skipped,'warnings'=>array_values($warnings),'accounts'=>$accounts,'years'=>$years];
    }
}
