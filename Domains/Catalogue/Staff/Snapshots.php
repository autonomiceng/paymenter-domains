<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{CallerPorts, Context, Facts, Intent, OfferState, Pricing, Query, StaffCatalogue};
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferTerms;
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;

use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason;
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Dispatch\Accounts};
use Paymenter\Extensions\Servers\Domains\Staff\Access\StaffGrants;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\{Models\Account, Models\Domain, Models\Tld, Money\MoneyDisplay};

/** One staff table page of TLD snapshots over bound identities: prices, sales state, seller and refresh. */
final class Snapshots
{
    public function __construct(private readonly CallerPorts $ports,private readonly Clock $clock) {}
    public function load(Collection $tlds,StaffGrants $grants, bool $salesOnly = false, bool $holders = true): array
    {
        if($tlds->count()>StaffCatalogue::ACCOUNT_BATCH){throw new \DomainException('Staff page exceeds its row limit.');}
        if($tlds->isEmpty()){return [];}
        $accounts=Account::whereIn('server_id',$tlds->pluck('server_id'))->get()->keyBy('server_id');$queries=[];
        foreach($tlds->groupBy('server_id') as $server=>$rows){$queries[]=new Query(AccountBindings::binding($accounts[$server]),$rows->pluck('tld')->all(),'register');}
        $accountNames=[];
        $holders=$holders&&!$salesOnly?self::holders($tlds):[];
        $byIdentity = $tlds->keyBy(fn (Tld $t) => $t->server_id.':'.$t->tld);
        $out=[];$pricingOnce=[];$defaultsOnce=[];
        // Reduce each ending to its page row while the offer batch is evaluated. Account summaries
        // keep just the sales data, so they do not retain hundreds of endings' full offer graphs.
        $this->ports->displayBatch($queries, Context::Staff, function (AccountBinding $b, string $name, array $offers, ?object $policy) use (
            $byIdentity, $accounts, $holders, $grants, $salesOnly, &$out, &$pricingOnce, &$defaultsOnce, &$accountNames
        ): void {
            $t = $byIdentity[$b->serverId.':'.$name];
            [$d,$badDefaults]=$defaultsOnce[$t->server_id]??=self::accountDefaults($accounts[$t->server_id]);
            $out[$t->id]=$this->row($t,$d,$badDefaults,$offers,$policy,$salesOnly,
                (int)($holders[$t->server_id.':'.$t->tld.':'.$t->account_fingerprint]??0),$accounts[$t->server_id],$grants,$pricingOnce,$accountNames);
        });
        $out = array_replace(array_fill_keys($tlds->pluck('id')->all(), null), $out);
        return $out;
    }
    /** Domains held at each account, by server, TLD and account identity. */
    public static function holders(Collection $tlds): Collection
    {
        return Domain::whereIn('server_id',$tlds->pluck('server_id'))->whereIn('tld',$tlds->pluck('tld'))->whereNotNull('reservation_name')
            ->selectRaw('server_id,tld,account_fingerprint,count(*) as holders')->groupBy('server_id','tld','account_fingerprint')->get()
            ->mapWithKeys(fn($r)=>[$r->server_id.':'.$r->tld.':'.$r->account_fingerprint=>(int)$r->holders]);
    }
    private function row(Tld $t,array $d,bool $badDefaults,array $offers,?object $policy,bool $salesOnly,int $holders,
        Account $account,StaffGrants $grants,array &$pricingOnce,array &$accountNames): array
    {
        ['raw'=>$raw,'own'=>$own,'unreadable'=>$unreadable,'invalidRule'=>$invalidRule,'ruleKind'=>$ruleKind,'holderRenewal'=>$holderRenewal]
            =self::rule($t,$d,$badDefaults,$pricingOnce);
        $all=$unreadable?[]:$offers;
        // The account status only needs to know if any term has a cost observation.
        $prices=$salesOnly?[]:$this->prices($t,$all,$invalidRule,$holderRenewal,$grants);
        $synced=$salesOnly?collect($all)->contains(fn($offer)=>$offer->observation()!==null):collect($prices)->contains('synced',true);
        [$chosen,$reason,$sold,$facts,$stopped]=$this->sales($t,$all,$raw,$d,$policy,$unreadable);
        $selected=!$unreadable&&OfferState::sold($t,$d,$policy);
        $chosen=$invalidRule?null:$chosen;
        [$label,$refreshed,$alternate]=self::label($t,$reason,$stopped,$facts,$selected,$unreadable,$synced,$account,$policy,$accountNames);
        $error=['invalid_rule_kind'=>$ruleKind];
        $sales=['selected'=>$selected,'own'=>$own,'acquisition'=>$sold,
            'sales'=>['label'=>$chosen?'For sale':'Not for sale','tone'=>$chosen?'success':(!$invalidRule&&TldFacts::unsupported($label)?'warning':'gray'),'reason'=>$chosen?null:($invalidRule?TldFacts::ruleProblem($error):$label)]];
        if($salesOnly){return $sales;}
        $pricing = match (true) {
            $unreadable => 'Pricing unreadable',
            !$own => 'Default pricing',
            ($raw['pricing_rule']['mode'] ?? null) === 'fixed' => 'Fixed price',
            default => 'Custom markup',
        };
        return [...$sales,'alternate'=>$alternate,'invalid_rule'=>$invalidRule,...$error,'refresh'=>$refreshed,'prices'=>$prices,
            'checking_sales'=>!$chosen&&!$invalidRule&&$selected&&$label===TldFacts::TERMS_CHECKING,
            'seller'=>isset($policy->server_id)?(int)$policy->server_id:null,'holders'=>$holders,
            'demo'=>\Paymenter\Extensions\Servers\Domains\Support\DemoData::is($account),'intent'=>array_intersect_key(get_object_vars($unreadable?new Intent:OfferState::intent($t,$badDefaults?[]:$d)),array_flip(['sell','longest','transfers','stops','defaultTransfers','salesPaused'])),'defaults'=>self::publicDefaults($d,$grants->costs),'bad_defaults'=>$badDefaults,
            'unreadable'=>$unreadable,'pricing'=>$pricing,'offers'=>$all,'facts'=>$facts];
    }
    /** The row's saved settings and whether its pricing rule can be used. */
    private static function rule(Tld $t,array $d,bool $badDefaults,array &$pricingOnce): array
    {
        $unreadable=false;$own=null;
        try{
            $raw=OfferState::decode($t->catalogue_intent);
            $own=isset($raw['pricing_rule']);
            OfferState::intent($t,$badDefaults?[]:$d);
        }catch(\Throwable){$raw=[];$unreadable=true;}
        $invalidRule=$unreadable;
        $ruleKind=$unreadable?'unreadable':(!$own?'default':match($raw['pricing_rule']['mode']??null){'fixed'=>'fixed','markup_amount','markup_percent','markup_fee_percent'=>'markup',default=>'pricing'});
        if(!$unreadable){try{StaffCatalogue::ruleOnce($t,$pricingOnce);}catch(\Throwable){$invalidRule=true;}}
        // Bad account defaults stop sales, but this TLD's own settings and its holders' renewal price stay readable.
        $holderRenewal=!$invalidRule&&$badDefaults?OfferState::money($t->catalogue_retained_annual_retail,2):null;
        if(!$invalidRule&&$badDefaults){$invalidRule=true;$ruleKind='account_defaults';}
        return compact('raw','own','unreadable','invalidRule','ruleKind','holderRenewal');
    }
    private function prices(Tld $t,array $all,bool $invalidRule,?string $holderRenewal,StaffGrants $grants): array
    {
        $prices=[];
        if($holderRenewal!==null&&!isset($all['renew:1'])){$prices[]=['action'=>'renew','term'=>1,'retail'=>MoneyDisplay::charge($holderRenewal),'flags'=>[],'synced'=>false,'observed'=>null,...($grants->costs?['cost'=>null]:[])];}
        foreach($all as $offer){$decision=$offer->decision;$cost=$offer->observation();$flags=[];
            if($decision->reason!==null){$flags[]=$decision->reason;}
            if($cost!==null&&!$cost->enabled){$flags[]='not_offered';}
            if(!$cost||$cost->total===null){$flags[]='cost_missing';}
            if(!$cost?->fresh($this->clock->now())){$flags[]='cost_old';}
            $retail=$invalidRule?null:$offer->staffRetail();
            if($decision->action==='renew'&&$decision->term===1&&$holderRenewal!==null){$retail=$holderRenewal;}
            $prices[]=['action'=>$decision->action,'term'=>$decision->term,'retail'=>$retail===null?null:MoneyDisplay::charge($retail),
                'flags'=>$flags,'synced'=>$cost!==null,'observed'=>$cost?->observedAt,
                ...($grants->costs?['cost'=>$cost?->total===null?null:MoneyDisplay::exact($cost->total)]:[])];
        }
        return $prices;
    }
    /** @return array{0:mixed,1:?string,2:array,3:?Facts,4:bool} the offer for sale, why not, what the storefront sells,
     * the saved terms, and whether staff stopped it */
    private function sales(Tld $t,array $all,array $raw,array $d,?object $policy,bool $unreadable): array
    {
        $register=collect($all)->first(fn($o)=>$o->decision->action==='register'&&$o->decision->available);
        // A transfer that checkout refuses is no sale, whatever the registrar charges.
        $transfer=StaffCatalogue::open((string)$t->registrar_key,$t->tld,'transfer')?$all['transfer:1']??null:null;$chosen=$register??($transfer?->decision->available?$transfer:null);
        $transferOnly=$policy!==null&&TldTerms::matches($t,(array)$policy)&&!$policy->register_enabled&&$policy->transfer_enabled;
        $reason=($transfer!==null&&($transferOnly||in_array('register',$raw['stops']??[],true))
            ?$transfer->decision->reason:($all['register:1']->decision->reason??null))??'unknown_facts';
        // Staff can sell it, but the storefront can't: name what it waits for instead of saying For sale.
        $sold=StaffCatalogue::storefront($t,$all);
        if($chosen!==null&&!in_array(true,$sold,true)){
            $renewal=$all['renew:1']??null;$chosen=null;
            $reason=$renewal?->decision->reason??'account_unavailable';
        }
        try{$facts=OfferState::facts($t->catalogue_facts);}catch(\Throwable){$facts=null;}
        // One state for the TLD list and its page: a stop that Start selling can't lift names the terms block, and
        // a TLD the account doesn't sell by default says so.
        // Without a staff stop, a terms reason means the TLD is set to sell and its head offers Stop selling: say so.
        $stopped=in_array($reason,StaffCatalogue::STARTS,true);
        if(!$unreadable&&$stopped){
            if(($block=StaffCatalogue::startFor($t,$raw,$d,$facts,$this->clock->now(),$policy)['block'])!==null){$reason=$block;}
            elseif($reason==='staff_stopped'&&($raw['sell']??null)===null&&!($d['defaultSell']??true)&&($raw['stops']??[])===[]){$reason='not_sold_by_default';}
        }
        return [$chosen,$reason,$sold,$facts,$stopped];
    }
    /** @return array{0:string,1:array,2:bool} Sales status, price refresh and whether another account takes new orders. */
    private static function label(Tld $t,?string $reason,bool $stopped,?Facts $facts,bool $selected,bool $unreadable,
        bool $synced,Account $queue,?object $policy,array &$accountNames): array
    {
        $label=match($reason){'staff_stopped','staff_term_stopped','renewal_stopped'=>'Stopped by staff','not_sold_by_default'=>'Not sold by default','seller_changed'=>TldFacts::NO_SELLER,'publication_pending'=>'Prices not published','stale_price'=>'Cost out of date','below_cost'=>'Below cost','unknown_price'=>'Cost missing','unknown_facts','stale_facts'=>TldFacts::TERMS_CHECKING,'unsupported_facts'=>TldFacts::unmet(OfferTerms::unsupportedCause($facts,(string)$t->registrar_key,(string)$t->tld),!$stopped),'unsupported_term','provider_disabled'=>'Not offered by this registrar','unpublished_price'=>'Price missing','account_unavailable'=>Accounts::salesStop($queue)===RuntimeReason::SalesOff?TldFacts::SALES_OFF:TldFacts::CHECK_ACCOUNT,'cost_limit'=>'Over the cost limit',default=>'Check TLD settings'};
        if(!$selected&&!isset($policy->server_id)){$label=TldFacts::NO_SELLER;}
        // Another account takes this TLD's new orders: name it, so each account's page for one TLD tells the same story.
        $other=!$unreadable&&isset($policy->server_id)&&(int)$policy->server_id!==(int)$t->server_id?(int)$policy->server_id:null;
        $otherSeller=static function()use(&$accountNames,$other):string{return TldFacts::OTHER_SELLER.' '.($accountNames[$other]??=(string)(\App\Models\Server::whereKey($other)->value('name')?:'another registrar account'));};
        if($other!==null&&$reason==='seller_changed'){$label=$otherSeller();}
        if($queue->account_fingerprint!==$t->account_fingerprint){$queue=null;}
        $work=$queue?OfferState::decode($queue->offer_work):[];
        // A terms read that failed says so, instead of checking with no end. The next try is in the row's refresh.
        if(!$unreadable&&in_array($reason,['unknown_facts','stale_facts'],true)&&$label===TldFacts::TERMS_CHECKING){
            $check=$work['facts'][$t->tld]??[];
            if(!empty($check['failure'])){$label=TldFacts::TERMS_FAILED;}
        }
        // Only seller-policy writes establish selection time; pricing revisions do not.
        $selectedAt=$policy?->updated_at;
        try{$selectedAt=$selectedAt?\Carbon\CarbonImmutable::parse($selectedAt)->getTimestamp():null;}catch(\Throwable){$selectedAt=null;}
        $publicationFailure=OfferWork::publicationFailure($work, $t->tld);
        $refreshed=['succeeded_at'=>$queue->offer_feed_succeeded_at??null,'due_at'=>$work['feed_due']??null,
            'failure'=>$queue->offer_feed_failure??null,'failed_at'=>$queue->offer_feed_failed_at??null,'selected_at'=>$selectedAt,
            'publishing'=>!empty($work['pending']),
            'publication_failed'=>$publicationFailure!==[],
            'publication_retry_at'=>$publicationFailure['publication_retry_at']??null];
        $confirmed=TldFacts::feedConfirmed($refreshed);
        if(!$unreadable&&!$synced&&($selected||isset($policy->server_id))){
            if($refreshed['publication_failed']){$label=TldFacts::PUBLICATION_RETRY;}
            elseif($refreshed['publishing']){$label=TldFacts::APPLYING_PRICES;}
            elseif($confirmed){$label="Not in the registrar's price feed; not for sale";}
            // Keep an account-unavailable status. A first read failure cannot establish a missing feed entry.
            elseif($label!==TldFacts::SALES_OFF&&($reason==='account_unavailable'||$refreshed['failure'])){$label=TldFacts::CHECK_ACCOUNT;}
        }
        // This account can't take new orders anyway, so its own account check is not why the TLD isn't sold here.
        if($other!==null&&in_array($label,[TldFacts::CHECK_ACCOUNT,TldFacts::SALES_OFF],true)){$label=$otherSeller();}
        return [$label,$refreshed,$other!==null];
    }
    /** @return array{0:array,1:bool} the account's saved defaults, and whether they fail their own checks.
     * Bad defaults are the account's problem, never a TLD pricing error. */
    private static function accountDefaults(Account $account): array
    {
        try{$d=OfferState::decode($account->catalogue_defaults);OfferState::intent((object)['catalogue_intent'=>null],$d);return [$d,false];}
        catch(\Throwable){return [isset($d)&&is_array($d)?$d:[],true];}
    }
    private static function publicDefaults(array $d,bool $costs): array
    {unset($d['card_fee'],$d['pricing_rule'],$d['_history']);if(!$costs){unset($d['maxAnnualCost']);}return $d;}
}
