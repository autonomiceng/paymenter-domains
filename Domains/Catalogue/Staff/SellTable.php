<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\Intent;
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\NativeCatalogue;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\{EndingChoices, OfferTerms};
use Paymenter\Extensions\Servers\Domains\Admin\Support\StatusMark;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\{Models\OfferRow, Models\Tld, Money\MoneyDisplay};
use Paymenter\Extensions\Servers\Domains\Presentation\{Missing,Reader,State};
use Paymenter\Extensions\Servers\Domains\Staff\Access\{Staff, StaffGrants};
/** The rows TLDs & pricing shows and what each one says. One request only: a page reads an account once, not per cell. */
final class SellTable
{
    private array $rules=[];
    private ?array $forSaleIds=null;
    private array $steps=[];
    private ?array $saleFacts=null;
    private array $rowTlds=[];
    private array $productSlugs=[];
    private ?array $savedRead=null;
    private ?array $savedRows=null;
    private ?array $hiddenWarnings=null;
    /** The most left-out TLDs one warning names; it counts the rest. */
    public const WARNING_LIMIT=10;
    private array $filtered=[];
    private ?StaffGrants $grants=null;
    /** Account and settings reads the next-step hints share across Register, Renew and Transfer in this build. */
    private array $hintReads=[];
    /** @param array<int,AccountBinding> $bindings by server
     * @param \Closure():array<OfferRow> $page the rows on screen
     * @param ?\Closure():Builder $warningRows rows kept by search and every filter except For sale, which drops exactly the rows that can't be priced */
    public function __construct(private readonly array $bindings,private readonly int $years,private readonly bool $costs,private readonly \Closure $page,private readonly ?\Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue $catalogue=null,private readonly ?\Closure $warningRows=null,private readonly bool $queueRecovery=true) {}
    /** The registrar's list plus saved TLDs it no longer has, so a price with no sales row still shows.
     * Those rows stay read-only and carry the negated TLD id: a write here would add a sales row. Hidden TLDs show only when already saved.
     * The cast gives the id number affinity, so SQLite matches Filament's string keys. */
    private function source(): \Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue
    { return $this->catalogue ?? \Paymenter\Extensions\Servers\Domains\Catalogue\StaffCatalogue::routed()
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
    /** Why this row can't be saved, or null when it can. */
    public function blocked(OfferRow $row): ?string { return EndingChoices::hidden($row->tld)?OfferTerms::HIDDEN:null; }
    /** @return array{label:string,tone:string,next?:string|\Illuminate\Support\HtmlString,open?:?string,sellerChoice?:bool,feedWait?:bool,accountFailure?:bool,state?:string} */
    public function status(OfferRow $row): array
    {
        $facts=$this->facts()[self::key($row)]??[];
        if(!($facts['acquisition']['register']??false)&&($facts['acquisition']['transfer']??false)){return ['label'=>'Renewals and transfers only','tone'=>'gray'];}
        $s=$facts['sales']??['label'=>'Not for sale','tone'=>'gray','reason'=>TldFacts::NEEDS_SYNC];
        if($s['reason']===null){return ['label'=>$s['label'],'tone'=>$s['tone']];}
        // The linked record explains the seller choice, and price or terms updates cannot change it. Unlinked rows keep the reason.
        $sellerChoice=$s['reason']===TldFacts::NO_SELLER&&($facts['seller']??null)===null||str_starts_with($s['reason'],TldFacts::OTHER_SELLER.' ');
        if(!$this->grants()->costs||!$this->queueRecovery&&$sellerChoice){
            return ['label'=>$s['label'],'tone'=>$s['tone'],'next'=>$s['reason'],'sellerChoice'=>$sellerChoice&&$this->grants()->costs,'open'=>$this->grants()->costs?'tld':null];
        }
        $action=in_array('register',$facts['intent']['stops']??[],true)?'transfer':'register';
        $step=$this->nextStep($row,$action);
        $state=self::progress($step)??$s;
        return ['label'=>$state['label'],'tone'=>$state['tone'],'next'=>$step['next']?:$s['reason']]+$step;
    }
    /** Both the Status and money columns use the staff state and its Filament colour. */
    private static function progress(array $step): ?array
    {
        $state=match($step['state']??null){'checking'=>State::Checking,'running'=>State::Running,default=>null};
        return $state===null?null:['label'=>$state->label(),'tone'=>array_flip(StatusMark::TONES)[$state->tone(Reader::Staff)->value]];
    }
    /** Sale state for the rows on screen, read once. Null when no prices are saved for it yet. */

    private function facts(): array
    {
        if($this->saleFacts!==null){return $this->saleFacts;}
        $tlds=$this->tlds(($this->page)());
        $this->rowTlds=$tlds->keyBy(fn(Tld $t)=>$t->server_id.':'.$t->tld)->all();$page=$this->source()->page($tlds);
        return $this->saleFacts=$tlds->mapWithKeys(fn(Tld $t)=>[$t->server_id.':'.$t->tld=>$page[$t->id]])->all();
    }
    /** One binding-scoped identity read for the supplied account/TLD pairs. */
    private function tlds(array $rows,array $columns=['*']): \Illuminate\Database\Eloquent\Collection
    {
        $pairs=collect($rows)->groupBy('server_id');
        return Tld::where(function($q)use($pairs):void {
            $q->whereRaw('1=0');
            foreach($pairs as $server=>$rows){if(isset($this->bindings[$server])){$q->orWhere(fn($one)=>$one->where('server_id',$server)
                ->where('account_fingerprint',$this->bindings[$server]->fingerprint)->whereIn('tld',$rows->pluck('tld')));}}
        })->get($columns);
    }
    /** The saved TLD behind a row, for its own page. A row nothing is saved for yet has none. */
    public function tldId(OfferRow $row): ?int
    {
        $this->facts();$tld=$this->rowTlds[self::key($row)]??null;
        return $tld===null?null:(int)$tld->id;
    }
    public function holders(OfferRow $row): int {return $this->facts()[self::key($row)]['holders']??0;}
    public function isDemo(OfferRow $row): bool {return $this->facts()[self::key($row)]['demo']??false;}
    public function isTest(OfferRow $row): bool {return ($this->bindings[$row->server_id]->environment??null)===Environment::Test;}
    public function renewal(OfferRow $row): ?string
    {
        $fact=$this->facts()[self::key($row)]??null;
        return $fact===null?null:TldFacts::priceState($fact,refresh:false)['value'];
    }

    /** The saved prices for this view. Staff without costs never read them. */
    public function saved(): array
    {
        if(!$this->grants()->costs){return ['rows'=>[],'skipped'=>[],'warnings'=>[]];}
        if($this->savedRead!==null){return $this->savedRead;}
        $this->facts();
        return $this->savedRead=$this->costs?$this->source()->matrix(collect($this->rowTlds),$this->years):['rows'=>[],'skipped'=>[],'warnings'=>[]];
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
                $hidden=$chunk->reject(fn(Tld $t)=>isset($this->rowTlds[$t->server_id.':'.$t->tld]))->keyBy(fn(Tld $t)=>$t->server_id.':'.$t->tld);
                foreach($this->source()->omissionCauses($hidden) as $key=>$cause){
                    $count++;$causes[$cause]=true;
                    if(count($rows)<self::WARNING_LIMIT){$rows[]=['id'=>(int)$hidden[$key]->id,'tld'=>'.'.$hidden[$key]->tld,'cause'=>$cause];}
                }
            });
        return $this->hiddenWarnings=['count'=>$count,'rows'=>$rows,'causes'=>array_keys($causes)];
    }
    /** The shared setting that can't be read, when every cause is one, or null when a TLD's own pricing needs fixing.
     * @param list<string> $causes */
    public static function sharedCause(array $causes): ?string
    {
        if($causes===[]||array_diff($causes,['card_fee','default_rule'])!==[]){return null;}
        return match(true){count($causes)===2=>"Default pricing and the card fee can't be read.",$causes===['card_fee']=>"The card fee can't be read.",default=>"Default pricing can't be read."};
    }
    /** @return list<string> why a price filter left rows out */
    public function leftOutCauses(string $filter): array {return array_values(array_unique(array_column($this->kept($filter)['skipped'],'cause')));}
    public function scope(): ?int {return count($this->bindings)===1?array_key_first($this->bindings):null;}
    private function savedRow(OfferRow $row): ?array
    {
        $this->savedRows??=collect([...$this->saved()['rows'],...$this->saved()['skipped']])->keyBy(fn(array $r)=>$r['server_id'].':'.ltrim($r['tld'],'.'))->all();
        return $this->savedRows[self::key($row)]??null;
    }
    private function kept(string $filter): array {return $this->filtered[$filter]??=app(PriceList::class)->read($this->years,$filter,$this->scope());}
    /** Applies the same price filter to each offer in the table and CSV.
     * Warning candidates also keep the TLDs the filter left out, so their warning stays when other rows match. */
    public function only(Builder $query,string $filter,bool $leftOut=false): Builder
    {
        $read=$this->kept($filter);
        $kept=collect([...$read['rows'],...($leftOut?$read['skipped']:[])])->groupBy('server_id');
        return $kept->isEmpty()?$query->whereRaw('1=0'):$query->where(function($any)use($kept){
            foreach($kept as $server=>$rows){$any->orWhere(fn($one)=>$one->where('server_id',$server)->whereIn('tld',$rows->map(fn(array $r)=>ltrim($r['tld'],'.'))->all()));}
        });
    }
    /** Left-out rows are why a price filter is empty only when they are all it had to read: the filter's own rows, or every row when it filters on amounts. */
    public function leftOutExplains(string $filter): bool
    {
        return $this->kept($filter)['skipped']!==[]&&(in_array($filter,['default','own'],true)||$this->kept('all')['rows']===[]);
    }
    public function pricing(OfferRow $row): string {return $this->savedRow($row)['pricing']??'Default';}
    public function terms(OfferRow $row): string
    {
        $this->facts();$longest=$this->saleFacts[self::key($row)]['intent']['longest']??null;
        $years=$longest??$this->rule((int)$row->server_id)['years'];
        return 'Up to '.$years.' '.($years===1?'year':'years').($longest===null?', default':'');
    }
    /** One money cell. A saved price wins, even one a failed publish left on an old rule: its loss stays red and Below cost reads this same price.
     * @return array{text:?string,tone:?string,hint:?string,mark:bool} */
    public function cell(OfferRow $row,string $action,string $field): array
    {
        if(!$this->grants()->costs){return self::cellOf(null);}
        $saved=$this->savedRow($row);
        if(isset($saved['cause'])){return self::marked('Left out','gray',"Its pricing can't be read. See the alert above.");}
        $sold=$this->sold($row,$action);
        $step=$field!=='profit'&&$sold!=='off'&&($saved['prices'][$action][$field]??null)===null?$this->nextStep($row,$action):[];
        if($field==='price'&&$action!=='renew'&&$step&&$step['state']!=='off'&&!$this->canPublishPrice($row,$action)){return self::cellOf(null);}
        if($field==='cost'&&($saved['prices'][$action]['cost']??null)===null&&$this->retainedRenewal($row,$action)
            &&self::progress($step)===null&&($step['open']??null)!=='account'){
            $step=['state'=>'missing','next'=>'No current registrar cost for annual renewal.','open'=>null];
        }
        return $this->savedCell($saved['prices'][$action]??null,$field,$sold,$step);
    }

    /** Projection creates products only for the chosen seller, but still updates an earlier seller's products. */
    private function canPublishPrice(OfferRow $row,string $action): bool
    {
        $key=self::key($row);$facts=$this->facts()[$key];
        if($facts['seller']===(int)$row->server_id||($facts['offers'][$action.':'.$this->years]->decision->reason??null)!=='seller_changed'){return true;}
        $this->productSlugs[$action]??=DB::table('products')->whereIn('slug',
            array_map(static fn(Tld $t)=>NativeCatalogue::slug($t,$action),$this->rowTlds))->pluck('slug','slug')->all();
        return isset($this->productSlugs[$action][NativeCatalogue::slug($this->rowTlds[$key],$action)]);
    }
    /** Saved prices win: a price stays on screen even if its term has stopped selling. */
    private function savedCell(?array $saved,string $field,string $sold,array $step): array
    {
        $value=$saved[$field]??null;$loss=self::loss($saved['below_cost']??false,$saved['loses_money']??false);
        if ($value !== null) {
            $text = $field === 'cost' ? (MoneyDisplay::exact($value) ?? $value) : MoneyDisplay::charge($value);
            return $field === 'profit' ? self::cellOf($text, $loss === null ? null : 'danger', $loss) : self::cellOf($text);
        }
        if($sold==='off'||($saved['status']??null)===PriceList::TRANSFERS_OFF){return self::marked('Off','gray');}
        if($field==='profit'){return self::cellOf(null);}
        if($step['unsupported']??false){return $field==='price'?self::marked(State::NotSupported->label(),'gray',$step['next']):self::cellOf(null);}
        if(($step['state']??null)==='off'){return [...self::marked('Off','gray'),...$step];}
        if(($state=self::progress($step))!==null){
            return [...self::marked($state['label'],$state['tone']),...$step];
        }
        return [...self::marked(Missing::LABEL,Missing::COLOR,$step['next']?:'Open Edit prices on the TLD page.'),...$step];
    }
    private function nextStep(OfferRow $row,string $action): array
    {
        $key=self::key($row);$facts=$this->facts()[$key]??[];
        // A TLD override cannot repair a shared setting.
        if(($facts['invalid_rule']??false)&&($facts['invalid_rule_kind']??null)==='default'){
            return ['state'=>'missing','next'=>'Default pricing unavailable.','open'=>null];
        }
        if(in_array($facts['invalid_rule_kind']??null,['account_defaults','unreadable'],true)){return ['state'=>'missing','next'=>TldFacts::ruleProblem($facts),'open'=>null];}
        $this->steps[$action]??=$this->source()->nextSteps(collect($this->rowTlds),$this->facts(),$action,$this->years,$this->hintReads,$this->queueRecovery);
        return $this->steps[$action][$key];
    }
    /** Sale intent controls absent cells; saved values still win in savedCell(). */
    private function sold(OfferRow $row,string $action): string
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

    private function retainedRenewal(OfferRow $row,string $action): bool
    {
        $retained=$this->savedRow($row)['prices']['renew']['price']??null;
        return $action==='renew'&&$this->years===1&&$retained!==null
            &&\Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule::minor($retained)>0;
    }

    /** Display amounts include the dollar sign. The CSV keeps bare amounts. */
    private static function cellOf(?string $text,?string $tone=null,?string $hint=null): array {return ['text'=>$text,'tone'=>$tone,'hint'=>$hint,'mark'=>false];}
    private static function marked(string $text,string $tone,?string $hint=null): array {return ['text'=>$text,'tone'=>$tone,'hint'=>$hint,'mark'=>true];}
    private static function loss(bool $below,bool $loses): ?string {return $below?'This price is below registrar cost.':($loses?'This price loses money after the card fee.':null);}
    public static function key(OfferRow $row): string {return $row->server_id.':'.$row->tld;}
}
