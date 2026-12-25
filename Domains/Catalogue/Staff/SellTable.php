<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Intent,StaffCatalogue,TermSupport};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{NativeCatalogue,PricingRule,RestoreCost};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Admin\Support\StatusMark;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\{Models\OfferRow, Models\Tld, Money\MoneyDisplay};
use Paymenter\Extensions\Servers\Domains\Presentation\{Missing,Reader,State};
use Paymenter\Extensions\Servers\Domains\Staff\Access\{Staff, StaffGrants};
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules;
/** The rows TLDs & pricing shows and what each one says. A row is one TLD with a line per registrar account.
 * Its price and sale state come from its main line: the account that takes new orders, or else the row's own.
 * One request only: a page reads an account once, not per cell. */
final class SellTable
{
    private array $rules=[];
    private ?array $forSaleIds=null;
    private array $steps=[];
    private ?array $saleFacts=null;
    /** @var array<string,list<Tld>> each TLD's lines, in account order */
    private array $lines=[];
    /** @var array<string,Tld> each TLD's main line */
    private array $mains=[];
    private array $figures=[];
    /** @var array<string,?string> */
    private array $limits=[];
    private array $privacy=[];
    private ?\Closure $restore=null;
    private ?\Illuminate\Support\Collection $holders=null;
    private array $productSlugs=[];
    private ?array $savedRead=null;
    private ?array $savedRows=null;
    private ?array $hiddenWarnings=null;
    public const SALES=['register'=>'Registration','renew'=>'Renewal','transfer'=>'Transfer'];
    /** The most left-out TLDs one warning names; it counts the rest. */
    public const WARNING_LIMIT=10;
    private array $filtered=[];
    private ?StaffGrants $grants=null;
    /** Account and settings reads the next-step hints share across Register, Renew and Transfer in this build. */
    private array $hintReads=[];
    /** @param array<int,AccountBinding> $bindings by server
     * @param \Closure():array<OfferRow> $page the rows on screen
     * @param ?\Closure():Builder $warningRows rows kept by search and every filter except For sale, which drops exactly the rows that can't be priced
     * @param array<int,AccountBinding> $accounts every account whose line a row shows, by server */
    public function __construct(private readonly array $bindings,private readonly int $years,private readonly bool $costs,private readonly \Closure $page,private readonly ?StaffCatalogue $catalogue=null,private readonly ?\Closure $warningRows=null,private readonly bool $queueRecovery=true,private readonly array $accounts=[]) {}
    /** The registrar's list plus saved TLDs it no longer has, so a price with no sales row still shows.
     * Those rows stay read-only and carry the negated TLD id: a write here would add a sales row. Hidden TLDs show only when already saved.
     * The cast gives the id number affinity, so SQLite matches Filament's string keys. */
    private function source(): StaffCatalogue
    { return $this->catalogue ?? StaffCatalogue::routed()
        ?? throw new \DomainException(\Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation::MESSAGE); }
    public function rows(?string $focus): Builder { return $this->source()->rows($this->bindings,$focus); }
    /** Rank only matching offers, so each displayed row keeps its own account, prices and record links. */
    public function onePerSuffix(Builder $offers): Builder
    {
        $ranked=$offers->getQuery()->getConnection()->query()->fromSub($offers->toBase(),'candidate')
            ->leftJoin('domains_sales_policies as seller',fn($join)=>$join
                ->on('seller.tld','=','candidate.tld')
                ->on('seller.server_id','=','candidate.server_id')
                ->on('seller.registrar_key','=','candidate.registrar_key')
                ->on('seller.account_fingerprint','=','candidate.account_fingerprint'));
        $wrap=$ranked->getGrammar()->wrap(...);
        $partition=$wrap('candidate.tld');
        $seller=$wrap('seller.id');
        $account=$wrap('candidate.server_id');
        $id=$wrap('candidate.id');
        $ranked->select('candidate.*')->selectRaw("row_number() over (partition by $partition order by case when $seller is null then 1 else 0 end, $account, $id) as suffix_rank");
        return $offers->getModel()->newModelQuery()->fromSub($ranked,'domains_offer_rows')->where('suffix_rank',1);
    }
    /** Use the same sale decision as the TLD status, in bounded pages, before table pagination. */
    public function forSale(Builder $query): Builder
    {
        Staff::requireView();
        // Filament supplies a nested where builder without the table's derived FROM.
        $candidates=$this->source()->rows($this->bindings,null)->addNestedWhereQuery($query->getQuery());
        $key=hash('sha256',$candidates->toSql().serialize($candidates->getBindings()));
        if(!isset($this->forSaleIds[$key])){
            $ids=[];
            foreach($candidates->get(['server_id','tld'])->chunk(500)as$rows){
                array_push($ids,...$this->source()->saleIds($this->tlds($rows->all())));
            }
            $this->forSaleIds[$key]=self::membership($ids);
        }
        [$from,$to,$stride,$index,$bits]=$this->forSaleIds[$key];
        if($bits===''){return $query->whereRaw('1=0');}
        // Each group of 64 ids that holds a member costs one index entry and 16 hex digits, so the statement grows with
        // the members and never with the span between their ids. The entry's place in the index is its place in the bits;
        // a missing group reads the all-zero first record.
        $grammar=$query->getQuery()->getGrammar();$id=$grammar->wrap('id');$width=$stride-1;
        $cat=static fn(string ...$parts)=>$query->getQuery()->getConnection()->getDriverName()==='sqlite'?'('.implode(' || ',$parts).')':'concat('.implode(', ',$parts).')';
        $group=$cat("','",'substr('.$cat("'".str_repeat('0',$width)."'","($id >> 6)").', -'.$width.')',"','");
        $record="((instr(?, $group) + ".($stride-2).') >> '.[8=>3,16=>4,32=>5][$stride].')';
        return $query->whereBetween('id',[$from,$to])
            ->whereRaw("(((instr('0123456789abcdef', substr(?, $record * 16 + (($id & 63) >> 2) + 1, 1)) - 1) >> ($id & 3)) & 1) = 1",[$bits,$index]);
    }
    /** @param list<int> $ids
     * @return array{0:int,1:int,2:int,3:string,4:string} first id, last id, index entry length, the index of 64-id groups and their bits.
     * Entries are a comma and the zero-padded group number, so a search finds only whole entries; entry 0 matches nothing. */
    private static function membership(array $ids): array
    {
        if($ids===[]){return [0,0,0,'',''];}
        $groups=[];
        foreach($ids as $id){$groups[$id>>6][($id&63)>>2]=($groups[$id>>6][($id&63)>>2]??0)|1<<($id&3);}
        ksort($groups);$digits=strlen((string)array_key_last($groups));$stride=$digits<8?8:($digits<16?16:32);
        $index=','.str_repeat('x',$stride-1);$bits=str_repeat('0',16);
        foreach($groups as $group=>$nibbles){
            $index.=','.str_pad((string)$group,$stride-1,'0',STR_PAD_LEFT);
            for($n=0;$n<16;$n++){$bits.=dechex($nibbles[$n]??0);}
        }
        return [min($ids),max($ids),$stride,$index.',',$bits];
    }
    /** The viewer's rights, read once for this table build: a cell or a saved-price read never asks again. */
    private function grants(): StaffGrants { return $this->grants??=Staff::requireView(); }
    public function rule(int $server): array { return $this->rules[$server]??=$this->source()->rule($server); }
    /** The TLD's sale state, and why it is so. The reason and its step are at most two short sentences.
     * @param list<string> $fields shown money cells as action:field; a missing amount there explains itself in the status
     * @return array{label:string,tone:string,why:?string,step:array} */
    public function status(OfferRow $row,array $fields=[]): array
    {
        $main=$this->main($row);$facts=$main===null?[]:$this->facts()[self::key($main)];
        if($main!==null&&!TermSupport::annualBilling($main->tld)&&!$this->offersNothing($main)){return self::twoYears($main->tld);}
        if($main!==null&&$this->offersNothing($main)){
            $elsewhere=collect($this->lines($main))->contains(fn(Tld $line)=>!$this->offersNothing($line));
            return ['label'=>StaffCatalogue::NOT_OFFERED,'tone'=>'gray','why'=>$elsewhere?'Tick .'.$main->tld.' and use Set up sales to choose another registrar.':null,'step'=>[]];
        }
        if(!($facts['acquisition']['register']??false)&&($facts['acquisition']['transfer']??false)){
            return ['label'=>'Transfers only','tone'=>'gray','why'=>'New registrations are off. Transfers and renewals still sell.','step'=>[]];
        }
        $s=$facts['sales']??['label'=>'Not for sale','reason'=>TldFacts::NEEDS_SYNC];$s['tone']=$s['label']==='Not for sale'?'gray':$s['tone'];
        if($s['reason']===null){
            [$why,$step]=$this->cellStep($row,$fields);
            return ['label'=>$s['label'],'tone'=>$s['tone'],'why'=>$why,'step'=>$step];
        }
        // Price or terms updates cannot change the registrar choice.
        $sellerChoice=$s['reason']===TldFacts::NO_SELLER&&($facts['seller']??null)===null||str_starts_with($s['reason'],TldFacts::OTHER_SELLER.' ');
        if($main===null||!$this->grants()->costs||!$this->queueRecovery&&$sellerChoice){
            return ['label'=>$s['label'],'tone'=>$s['tone'],'why'=>self::why($s['reason'],TldFacts::fixText($s['reason'],tld:$main)),'step'=>[]];
        }
        $step=$this->nextStep($main,in_array('register',$facts['intent']['stops']??[],true)&&$this->open($main,'transfer')?'transfer':'register');
        $state=self::progress($step)??$s;
        return ['label'=>$state['label'],'tone'=>$state['tone'],'why'=>self::why($s['reason'],$step['next']),'step'=>$step];
    }
    /** Reasons the next step doesn't repeat, so both show. Every other step names its own cause. */
    private const SAID_FIRST=['Stopped by staff','Not sold by default',TldFacts::NO_SELLER,'Prices not published','Cost out of date','Below cost','Price missing','Over the cost limit',TldFacts::CHECK_ACCOUNT];
    private static function why(string $reason,string|\Illuminate\Contracts\Support\Htmlable $step): string
    {
        $step=trim(html_entity_decode(strip_tags($step instanceof \Illuminate\Contracts\Support\Htmlable?$step->toHtml():$step),ENT_QUOTES|ENT_HTML5));
        return trim($step===''||in_array($reason,self::SAID_FIRST,true)&&!str_starts_with($step,$reason)?rtrim($reason,'.').'. '.$step:$step);
    }
    /** The first shown price or cost that needs something, for a TLD that sells without it. @return array{0:?string,1:array} */
    private function cellStep(OfferRow $row,array $fields): array
    {
        foreach($fields as $name){
            [$action,$field]=explode(':',$name);$cell=$this->cell($row,$action,$field);
            if(!empty($cell['next'])&&empty($cell['unsupported'])){return [self::SALES[$action].': '.self::why('',$cell['next']),$cell];}
        }
        return [null,[]];
    }
    /** Both registrars sell these two years at a time, and we bill one. */
    private static function twoYears(string $tld): array
    { return ['label'=>'2 years minimum','tone'=>'gray','why'=>'.'.$tld." is sold two years at a time and we bill one year at a time, so it can't be sold yet.",'step'=>[]]; }
    public function name(Tld $line): string {return TldFacts::registrar((string)$line->registrar_key);}
    /** What stands on another account's line, or null when it offers the TLD and Sell here can open there. */
    public function other(Tld $line): ?array
    {
        if($this->offersNothing($line)){return ['label'=>StaffCatalogue::NOT_OFFERED,'tone'=>'gray','why'=>null];}
        return TermSupport::annualBilling($line->tld)?null:self::twoYears($line->tld);
    }
    private function open(Tld $line,string $action): bool {return StaffCatalogue::open((string)$line->registrar_key,$line->tld,$action);}
    /** The seller's line of a TLD customers can order now. */
    public function isForSale(Tld $line): bool
    { return $this->sells($line)&&($this->facts()[self::key($line)]['sales']['label']??null)==='For sale'; }
    /** The place of that line among the TLD's lines. */
    public function forSaleAt(OfferRow $row): ?int
    { $at=collect($this->lines($row))->search(fn(Tld $line)=>$this->isForSale($line));return $at===false?null:$at; }
    public function sells(Tld $line): bool {return ($this->facts()[self::key($line)]['seller']??null)===(int)$line->server_id;}
    /** Both the Status and money columns use the staff state and its Filament colour. */
    private static function progress(array $step): ?array
    {
        $state=match($step['state']??null){'checking'=>State::Checking,'running'=>State::Running,default=>null};
        return $state===null?null:['label'=>$state->label(),'tone'=>array_flip(StatusMark::TONES)[$state->tone(Reader::Staff)->value]];
    }
    /** Every line of the rows on screen, read once: its prices, sale state and terms. */
    private function facts(): array
    {
        if($this->saleFacts!==null){return $this->saleFacts;}
        $rows=($this->page)();$names=collect($rows)->pluck('tld')->unique()->all();
        $tlds=$this->tlds(collect(array_keys($this->accounts()))->crossJoin($names)->map(fn(array $pair)=>['server_id'=>$pair[0],'tld'=>$pair[1]])->all())->sortBy('server_id')->values();
        $page=$this->source()->page($tlds,holders:false);
        $this->lines=$tlds->groupBy('tld')->map->all()->all();
        $this->saleFacts=$tlds->mapWithKeys(fn(Tld $t)=>[self::key($t)=>$page[$t->id]])->all();
        // An account whose price list was read has a line for every TLD, also one its list leaves out.
        foreach($this->accounts() as $server=>$account){
            if(!Account::pageOrFail($server)->offer_feed_succeeded_at){continue;}
            foreach($names as $name){
                if(isset($this->saleFacts[$server.':'.$name])){continue;}
                $this->lines[$name][]=(new Tld)->forceFill(['server_id'=>$server,'registrar_key'=>$account->registrarKey,'account_fingerprint'=>$account->fingerprint,'tld'=>$name]);
                $this->saleFacts[$server.':'.$name]=['offers'=>[],'facts'=>null];
            }
        }
        foreach($this->lines as &$lines){usort($lines,static fn(Tld $a,Tld $b)=>$a->server_id<=>$b->server_id);}unset($lines);
        foreach($rows as $row){
            foreach($this->lines[$row->tld]??[] as $line){
                if($line->exists&&$this->sells($line)||!isset($this->mains[$row->tld])&&(int)$line->server_id===(int)$row->server_id){$this->mains[$row->tld]=$line;}
            }
        }
        return $this->saleFacts;
    }
    /** @return array<int,AccountBinding> */
    private function accounts(): array {return $this->accounts+$this->bindings;}
    /** @return list<Tld> one per registrar account that lists this TLD */
    public function lines(OfferRow|Tld $row): array {$this->facts();return $this->lines[$row->tld]??[];}
    public function main(OfferRow $row): ?Tld {$this->facts();return $this->mains[$row->tld]??null;}
    /** One binding-scoped identity read for the supplied account/TLD pairs. */
    private function tlds(array $rows,array $columns=['*']): \Illuminate\Database\Eloquent\Collection
    {
        $pairs=collect($rows)->groupBy('server_id');
        return Tld::where(function($q)use($pairs):void {
            $q->whereRaw('1=0');
            foreach($pairs as $server=>$rows){if(($account=$this->accounts()[$server]??null)!==null){$q->orWhere(fn($one)=>$one->where('server_id',$server)
                ->where('account_fingerprint',$account->fingerprint)->whereIn('tld',$rows->pluck('tld')));}}
        })->get($columns);
    }
    /** The saved TLD behind a row, for its own page. A row nothing is saved for yet has none. */
    public function tldId(OfferRow $row): ?int
    { return collect($this->lines($row))->first(fn(Tld $t)=>(int)$t->server_id===(int)$row->server_id)?->id; }
    public function holders(Tld $line): int
    {
        $this->holders??=Snapshots::holders(collect($this->lines)->flatten(1));
        return $this->holders[self::key($line).':'.$line->account_fingerprint]??0;
    }
    public function isDemo(Tld $line): bool {return $this->facts()[self::key($line)]['demo']??false;}
    public function isTest(Tld $line): bool {return ($this->accounts()[$line->server_id]->environment??null)===Environment::Test;}
    /** What a registrar can't do for the chosen years, in its own terms, or null when it can. */
    public function limit(Tld $line,string $action,?int $years=null): ?string
    {
        if(!$line->exists){return StaffCatalogue::NOT_OFFERED;}
        $key=self::key($line);$years??=$this->years;$at=$key.':'.$action.':'.$years;
        if(!array_key_exists($at,$this->limits)){$facts=$this->facts()[$key];$this->limits[$at]=StaffCatalogue::limit($line->tld,$facts['facts'],$facts['offers'],$action,$years);}
        return $this->limits[$at];
    }
    /** A longer minimum is still an offer, so the 1-year answer holds for every chosen length. */
    public function offersNothing(Tld $line): bool
    {
        foreach(PriceList::ACTIONS as $action=>$unused){if($this->limit($line,$action,1)!==StaffCatalogue::NOT_OFFERED){return false;}}
        return true;
    }
    /** What one registrar's line shows for a sale: its cost and the profit at the TLD's price. Null amounts have none to show.
     * A cost too old to sell on keeps its amount, but earns and compares nothing.
     * @return array{cost:?string,old:bool,profit:?string,below_cost:bool,loses_money:bool} */
    private function figures(OfferRow $row,Tld $line,string $action): array
    { return $this->figures[$action][self::key($line)]??=$this->readFigures($row,$line,$action); }
    private function readFigures(OfferRow $row,Tld $line,string $action): array
    {
        $none=['cost'=>null,'old'=>false,'profit'=>null,'below_cost'=>false,'loses_money'=>false];$main=$this->main($row);
        if($main===null||$this->limit($line,$action)!==null){return $none;}
        $saved=$this->savedRow($main);$price=$this->priced($main,$action)&&$this->open($line,$action)?$saved['prices'][$action]['price']??null:null;
        if($main->is($line)){
            $own=array_intersect_key($saved['prices'][$action]??[],$none)+$none;
            return $price===null?array_intersect_key($own,['cost'=>1,'old'=>1])+$none:$own;
        }
        $cost=($this->facts()[self::key($line)]['offers'][$action.':'.$this->years]??null)?->observation();$current=StaffCatalogue::currentCost($cost);
        return ['cost'=>$cost?->total,'old'=>$cost?->total!==null&&$current===null]
            +($price===null||!isset($saved['fee'])?$none:StaffCatalogue::margin($price,$current,$saved['fee'])+$none);
    }
    /** Whether customers can pay the seller's saved price: not for a sale our rules or staff keep closed beside others that sell. */
    private function priced(Tld $main,string $action): bool
    {
        return !isset($this->savedRow($main)['cause'])&&$this->limit($main,$action)===null&&$this->open($main,$action)&&!$this->stopped($main,$action);
    }
    private function stopped(Tld $main,string $action): bool
    {
        return $action!=='renew'&&$this->isForSale($main)
            &&in_array($this->facts()[self::key($main)]['offers'][$action.':'.$this->years]->decision->reason??null,['staff_stopped','renewal_stopped','staff_term_stopped','seller_changed'],true);
    }
    /** One line's cost or profit cell. The higher of two or more profits wins. A loss is red only where customers can order.
     * @return array{text:?string,tone:?string,hint:?string} */
    public function amount(OfferRow $row,Tld $line,string $action,string $field): array
    {
        if(!$this->grants()->costs){return self::cellOf(null);}
        $figures=$this->figures($row,$line,$action);
        if($figures[$field]===null){return $this->main($row)?->is($line)&&$this->limit($line,$action)===null?$this->cell($row,$action,$field):self::cellOf(null);}
        if($field==='cost'){return self::cellOf(MoneyDisplay::exact($figures['cost'])??$figures['cost'],$figures['old']?'gray':null);}
        $others=array_map(fn(Tld $other)=>$this->figures($row,$other,$action)['profit'],array_values(array_filter($this->lines($row),static fn(Tld $other)=>!$other->is($line))));
        $tone=self::tone($figures['profit'],...$others);
        return self::cellOf(MoneyDisplay::charge($figures['profit']),$tone==='danger'&&!$this->isForSale($line)?null:$tone,self::loss($figures['below_cost'],$figures['loses_money']));
    }
    /** Why a line that shows a cost has no profit, when the last price read is too old. */
    public const OLD='Cost out of date. '.TldFacts::FIXES['Cost out of date'];
    public function oldCost(OfferRow $row,Tld $line,string $action): ?string
    { return $this->grants()->costs&&$this->figures($row,$line,$action)['old']?self::OLD:null; }
    /** Red for a loss, green for the one highest of two or more profits. */
    public static function tone(?string $profit,?string ...$others): ?string
    {
        if($profit===null){return null;}
        if(str_starts_with($profit,'-')){return 'danger';}
        $others=array_map(static fn(string $other)=>round((float)$other,2),array_filter($others,static fn(?string $other)=>$other!==null));
        return $others!==[]&&round((float)$profit,2)>max(0,...$others)?'success':null;
    }
    /** A 1-year registration and two renewals. */
    public function threeYears(Tld $line): ?string
    {
        $offers=$this->facts()[self::key($line)];$sum=0;
        if(!TermSupport::annualBilling($line->tld)){return null;}
        foreach(['register'=>1,'renew'=>2] as $action=>$times){
            $cost=StaffCatalogue::currentCost(($offers['offers'][$action.':1']??null)?->observation());
            if($cost===null||$this->limit($line,$action,1)!==null){return null;}
            $sum+=PricingRule::units($cost,4)*$times;
        }
        return MoneyDisplay::exact(PricingRule::decimal($sum,4));
    }
    public function privacy(Tld $line): ?string
    { return $this->offersNothing($line)?null:(SiteRules::allowsPrivacy($line->registrar_key,$line->tld)&&($this->privacy[$line->registrar_key]??=SiteRules::privacy($line->registrar_key))===SiteRules::INCLUDED?'Included':StaffCatalogue::NOT_OFFERED); }
    public function restoreCost(Tld $line): ?string
    {
        $this->facts();if($this->offersNothing($line)){return null;}
        $this->restore??=RestoreCost::charges(array_keys($this->accounts()),collect(array_keys($this->lines)));
        return ($cost=($this->restore)((int)$line->server_id,$line->tld))===null?null:MoneyDisplay::exact($cost);
    }
    public function renewal(OfferRow $row): ?string
    {
        $main=$this->main($row);$fact=$main===null?null:$this->facts()[self::key($main)];
        return $fact===null?null:TldFacts::priceState($fact,refresh:false)['value'];
    }

    /** The saved prices for this view. Staff without costs never read them. */
    public function saved(): array
    {
        if(!$this->grants()->costs){return ['rows'=>[],'skipped'=>[],'warnings'=>[]];}
        if($this->savedRead!==null){return $this->savedRead;}
        $this->facts();
        return $this->savedRead=$this->costs?$this->source()->matrix(collect($this->mains)->values(),$this->years,read:collect($this->mains)->mapWithKeys(fn(Tld $t)=>[$t->id=>$this->saleFacts[self::key($t)]])->all()):['rows'=>[],'skipped'=>[],'warnings'=>[]];
    }
    /** Left-out TLDs the page does not show, without loading their offer/price snapshots: on other pages, or dropped by For sale.
     * Reads identities in bounded chunks, names at most WARNING_LIMIT and counts the rest.
     * @return array{count:int,rows:list<array{id:int,tld:string,cause:string}>,causes:list<string>} */
    public function hiddenWarnings(): array
    {
        if(!$this->grants()->costs||!$this->costs||$this->warningRows===null){return ['count'=>0,'rows'=>[],'causes'=>[]];}
        if($this->hiddenWarnings!==null){return $this->hiddenWarnings;}
        $this->facts();$count=0;$rows=[];$causes=[];
        Tld::whereIn('id',($this->warningRows)()->select('id'))
            ->select(['id','server_id','tld','catalogue_intent'])
            ->chunkById(500,function($chunk)use(&$count,&$rows,&$causes):void {
                $hidden=$chunk->reject(fn(Tld $t)=>($this->mains[$t->tld]??null)?->id===$t->id)->keyBy(fn(Tld $t)=>$t->server_id.':'.$t->tld);
                foreach($this->source()->omissionCauses($hidden) as $key=>$cause){
                    $count++;$causes[$cause]=true;
                    if(count($rows)<self::WARNING_LIMIT){$rows[]=['id'=>(int)$hidden[$key]->id,'tld'=>'.'.$hidden[$key]->tld,'cause'=>$cause];}
                }
            });
        return $this->hiddenWarnings=['count'=>$count,'rows'=>$rows,'causes'=>array_keys($causes)];
    }
    /** The shared setting that can't be read and its fix, when every cause is one, or null when a TLD's own pricing needs fixing.
     * @param list<string> $causes */
    public static function sharedCause(array $causes): ?string
    {
        if($causes===[]||array_diff($causes,['card_fee','default_rule'])!==[]){return null;}
        return match(true){count($causes)===2=>"Default pricing and the card fee can't be read. Edit default pricing in Domains > Settings.",$causes===['card_fee']=>"The card fee can't be read. Edit default pricing in Domains > Settings.",default=>TldFacts::DEFAULT_FIX};
    }
    /** @return list<string> why a price filter left rows out */
    public function leftOutCauses(string $filter): array {return array_values(array_unique(array_column($this->kept($filter)['skipped'],'cause')));}
    private function savedRow(Tld $row): ?array
    {
        $this->savedRows??=collect([...$this->saved()['rows'],...$this->saved()['skipped']])->keyBy(fn(array $r)=>$r['server_id'].':'.ltrim($r['tld'],'.'))->all();
        return $this->savedRows[self::key($row)]??null;
    }
    private function kept(string $filter): array {return $this->filtered[$filter]??=app(PriceList::class)->read($this->years,$filter);}
    /** Keeps the TLDs whose shown price matches: the seller's, or any account's when nobody sells the TLD.
     * Warning candidates also keep the TLDs the filter left out, so their warning stays when other rows match. */
    public function only(Builder $query,string $filter,bool $leftOut=false): Builder
    {
        $read=$this->kept($filter);$sellers=DB::table('domains_sales_policies')->pluck('server_id','tld');
        return $query->whereIn('tld',collect([...$read['rows'],...($leftOut?$read['skipped']:[])])
            ->filter(static fn(array $r)=>(int)($sellers[ltrim($r['tld'],'.')]??$r['server_id'])===$r['server_id'])->map(static fn(array $r)=>ltrim($r['tld'],'.'))->unique()->values()->all());
    }
    /** Keeps the TLDs another account can sell for less, at the chosen years. */
    public function cheaperElsewhere(Builder $query,string $action): Builder
    { return $query->whereIn('tld',$this->source()->cheaperElsewhere($this->accounts(),$this->years,isset(PriceList::ACTIONS[$action])?$action:null)); }
    /** Left-out rows are why a price filter is empty only when they are all it had to read: the filter's own rows, or every row when it filters on amounts. */
    public function leftOutExplains(string $filter): bool
    {
        return $this->kept($filter)['skipped']!==[]&&(in_array($filter,['default','own'],true)||$this->kept('all')['rows']===[]);
    }
    public function pricing(OfferRow $row): ?string {return ($main=$this->main($row))===null?null:$this->facts()[self::key($main)]['pricing'];}
    public function terms(Tld $row): ?string
    {
        if(!$row->exists){return null;}
        // An account whose defaults can't be read has no default to show.
        $facts=$this->facts()[self::key($row)];$longest=$facts['intent']['longest']??null;
        $years=$longest??($facts['bad_defaults']??false?null:$facts['defaults']['defaultLongest']??1);
        return $years===null?null:'Up to '.$years.' '.($years===1?'year':'years').($longest===null?', default':'');
    }
    /** The main line's price or cost cell. A saved price wins, even one a failed publish left on an old rule: its loss stays red and Below cost reads this same price.
     * @return array{text:?string,tone:?string,hint:?string,next?:string|\Illuminate\Support\HtmlString} */
    public function cell(OfferRow $row,string $action,string $field): array
    {
        $main=$this->main($row);
        if(!$this->grants()->costs||$main===null||$this->limit($main,$action)!==null){return self::cellOf(null);}
        $saved=$this->savedRow($main);
        if(isset($saved['cause'])){return self::cellOf('Left out','gray',"Its pricing can't be read. See the alert above.");}
        $value=$saved['prices'][$action][$field]??null;
        if(!$this->open($main,$action)){return self::cellOf($field==='cost'&&$value!==null?MoneyDisplay::exact($value)??$value:null);}
        if($field!=='cost'&&$this->stopped($main,$action)){return $field==='price'?self::cellOf('Off','gray'):self::cellOf(null);}
        if($value!==null){return self::cellOf($field==='cost'?MoneyDisplay::exact($value)??$value:MoneyDisplay::charge($value));}
        $sold=$this->sold($main,$action);
        if($sold==='off'||($saved['prices'][$action]['status']??null)===PriceList::TRANSFERS_OFF){return $field==='price'?self::cellOf('Off','gray'):self::cellOf(null);}
        if($field==='profit'){return self::cellOf(null);}
        $step=$this->nextStep($main,$action);
        if($field==='price'&&$action!=='renew'&&$step['state']!=='off'&&!$this->canPublishPrice($main,$action)){return self::cellOf(null);}
        if($field==='cost'&&$this->retainedRenewal($main,$action)&&self::progress($step)===null&&($step['open']??null)!=='account'){
            $step=['state'=>'missing','next'=>'No current registrar cost for annual renewal.','open'=>null];
        }
        if($step['unsupported']??false){return [...self::cellOf(null),...$step];}
        if($step['state']==='off'){return [...self::cellOf('Off','gray'),...$step];}
        if(($state=self::progress($step))!==null){return [...self::cellOf($state['label'],$state['tone']),...$step];}
        return [...self::cellOf(Missing::LABEL,Missing::COLOR),...$step,'next'=>$step['next']?:'Open Edit prices on the TLD page.'];
    }

    /** Projection creates products only for the chosen seller, but still updates an earlier seller's products. */
    private function canPublishPrice(Tld $row,string $action): bool
    {
        $key=self::key($row);$facts=$this->facts()[$key];
        if($facts['seller']===(int)$row->server_id||($facts['offers'][$action.':'.$this->years]->decision->reason??null)!=='seller_changed'){return true;}
        $this->productSlugs[$action]??=DB::table('products')->whereIn('slug',
            array_map(static fn(Tld $t)=>NativeCatalogue::slug($t,$action),array_values($this->mains)))->pluck('slug','slug')->all();
        return isset($this->productSlugs[$action][NativeCatalogue::slug($row,$action)]);
    }
    private function nextStep(Tld $row,string $action): array
    {
        $key=self::key($row);$facts=$this->facts()[$key]??[];
        // A TLD override cannot repair a shared setting.
        if(($facts['invalid_rule']??false)&&($facts['invalid_rule_kind']??null)==='default'){
            return ['state'=>'missing','next'=>TldFacts::DEFAULT_FIX,'open'=>null];
        }
        if(in_array($facts['invalid_rule_kind']??null,['account_defaults','unreadable'],true)){return ['state'=>'missing','next'=>TldFacts::ruleProblem($facts),'open'=>null];}
        $this->steps[$action]??=$this->source()->nextSteps(collect($this->mains)->values(),$this->facts(),$action,$this->years,$this->hintReads,$this->queueRecovery);
        return $this->steps[$action][$key];
    }
    /** Sale intent controls absent cells; saved values still win in savedCell(). */
    private function sold(Tld $row,string $action): string
    {
        $facts=$this->facts()[self::key($row)]??[];$intent=$facts['intent']??[];$defaults=$facts['defaults']??[];
        // Contractual annual holder renewals survive sale stops; their missing cost still needs repair.
        if($this->retainedRenewal($row,$action)){return 'sold';}
        if(!($intent['sell']??$defaults['defaultSell']??true)||in_array($action,$intent['stops']??[],true)
            ||$action==='register'&&$this->years>($intent['longest']??$defaults['defaultLongest']??1)
            ||$action==='transfer'&&!Intent::transfersOn($intent,$defaults)){return 'off';}
        $reason=$facts['offers'][$action.':'.$this->years]->decision->reason??null;
        return in_array($reason,['staff_stopped','staff_term_stopped','renewal_stopped'],true)?'off':'sold';
    }

    private function retainedRenewal(Tld $row,string $action): bool
    {
        $retained=$this->savedRow($row)['prices']['renew']['price']??null;
        return $action==='renew'&&$this->years===1&&$retained!==null
            &&PricingRule::minor($retained)>0;
    }

    /** Display amounts include the dollar sign. The CSV keeps bare amounts. */
    private static function cellOf(?string $text,?string $tone=null,?string $hint=null): array {return ['text'=>$text,'tone'=>$tone,'hint'=>$hint];}
    private static function loss(bool $below,bool $loses): ?string {return $below?'This price is below registrar cost.':($loses?'This price loses money after the card fee.':null);}
    public static function key(OfferRow|Tld $row): string {return $row->server_id.':'.$row->tld;}
}
