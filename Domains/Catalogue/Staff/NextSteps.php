<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{Facts, OfferState, Retail, StaffCatalogue};
use Paymenter\Extensions\Servers\Domains\Catalogue\Feed\OfferWork;
use Paymenter\Extensions\Servers\Domains\Catalogue\Publication\OfferTerms;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Admin\{Pages\WhatYouSell, Support\Sheet};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Operations\Work\RuntimeReason;
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Dispatch\Accounts};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\RequestOrigin;
use Paymenter\Extensions\Servers\Domains\Models\{Account,Tld};

/** The staff next step for one TLD action and term. Recovery only hints the existing read queue. */
final class NextSteps
{
    private const TERM_NOT_OFFERED="Registrar doesn't offer this term.";
    private const NAMES=['register'=>'registration','renew'=>'renewal','transfer'=>'transfer'];
    public function __construct(private readonly StaffCatalogue $catalogue,private readonly Clock $clock,private readonly ?OfferWork $work=null) {}
    public static function stoppedTerm(string $action,array &$once): string
    {return ($action==='transfer'?'Transfers are off. ':'Registration is limited to shorter terms. ').($once['edit_terms']??=WhatYouSell::editStep());}
    public function next(Tld $t,array $offers,string $action,int $term,array &$once,bool $queueRecovery): array
    {
        $offer=$offers[$action.':'.$term]??null;$reason=$offer?->decision->reason;$now=$this->clock->now();
        if(!$offers){return self::missing('Check saved settings on .'.$t->tld.'.');}
        if($reason==='account_unavailable'){
            // New sales off never stops a renewal, so a renewal that waits here needs the account's own setup.
            $off=$action!=='renew'&&($once['sales_off'][$t->server_id]??=Accounts::salesStop(Account::pageOrFail((int)$t->server_id))===RuntimeReason::SalesOff);
            return $off?self::missing(TldFacts::SALES_OFF.'. '.TldFacts::FIXES[TldFacts::SALES_OFF],'account'):self::setup((int)$t->server_id,$once);
        }
        try{$rule=StaffCatalogue::ruleOnce($t,$once);}catch(\DomainException|\InvalidArgumentException){return self::missing(TldFacts::ruleProblem([]));}
        if($reason==='staff_term_stopped'){return self::step('off',self::stoppedTerm($action,$once),'tld');}
        if(in_array($reason,StaffCatalogue::STARTS,true)){return $this->stopped($t,$action,$once);}
        // Account reads and queue hints are per account, so the rows of one page share them.
        $server=(int)$t->server_id;
        $binding=static function()use($server,&$once){return $once['binding'][$server]??=AccountBindings::binding(Account::pageOrFail($server));};
        $readable=function($b)use($server,&$once):bool {return $once['readable'][$server]??=$this->catalogue->readable($b);};
        if($reason==='publication_pending'&&$this->work){return $this->publication($t->tld,$binding,$server,$once,$queueRecovery,$now);}
        try{$facts=OfferState::facts($t->catalogue_facts);}catch(\Throwable){return self::missing('Check saved settings on .'.$t->tld.'.');}
        $human=null;
        if(!$facts||!$facts->fresh($now)){
            [$step,$human]=$this->terms($t,$binding,$readable,$server,$once,$queueRecovery,$now);
            if($step!==null){return $step;}
        }
        $expiredRefusal=static function(string $key)use($offers,$now):bool {
            $cost=($offers[$key]??null)?->observation();
            return $cost!==null&&!$cost->enabled&&!$cost->fresh($now);
        };
        if($facts?->fresh($now)&&!$facts->supports($action, $term)&&!$expiredRefusal($action.':'.$term)){return self::notOffered($t,$action);}
        if($facts?->fresh($now)&&!$facts->supports('renew', 1)&&!$expiredRefusal('renew:1')){return self::step('off','This registrar does not offer annual renewal for this TLD.');}
        if($reason==='unsupported_facts'){$human=self::missing(self::unsupportedNext($t,$once,$facts),'tld');}
        $cost=$this->costs($t,$offers,$action,$term,$rule,$binding,$readable,$server,$once,$queueRecovery,$now);
        if($cost!==null){return $cost;}
        if($human!==null){return $human;}
        return match($reason){
            'seller_changed'=>($once['seller_rights']??=TldFacts::canChangeSeller())?self::missing(self::sellerStep($t,$action,$once)):self::missing(TldFacts::ASK_SELLER,null),
            'below_cost'=>self::missing('Raise the price in Edit prices on .'.$t->tld.'.'),
            'cost_limit'=>self::missing('Change the cost limit under TLD defaults in TLDs & pricing.',null),
            'unpublished_price'=>self::missing('Set a positive '.self::NAMES[$action].' price in Edit prices on .'.$t->tld.'.'),
            default=>self::step('ready',''),
        };
    }
    /** A staff stop: Start selling lifts it unless the seller or the registrar terms block it. */
    private function stopped(Tld $t,string $action,array &$once): array
    {
        try{
            $defaults=$once['defaults'][$t->server_id]??=OfferState::decode(Account::pageOrFail((int)$t->server_id)->catalogue_defaults);
            $start=StaffCatalogue::startFor($t,OfferState::decode($t->catalogue_intent),$defaults,OfferState::facts($t->catalogue_facts),$this->clock->now(),self::policies($once)[$t->tld]??null);
        }catch(\Throwable){return self::missing('Check saved settings on .'.$t->tld.'.');}
        if($start['actions']===[]||$action!=='renew'&&!in_array($action,$start['actions'],true)){
            return ($once['seller_rights']??=TldFacts::canChangeSeller())
                ?self::step('off',self::sellerStep($t,$action,$once),'tld'):self::step('off',TldFacts::ASK_SELLER);
        }
        return match($start['block']){null=>self::step('off','Use Start selling on .'.$t->tld.'.','tld'),
            'unsupported_facts'=>self::missing(self::unsupportedNext($t,$once),'tld'),
            default=>self::unsupported()};
    }
    private static function notOffered(Tld $t,string $action): array
    {
        return self::unsupported($action==='transfer'?TldRegistrar::transferRefusal($t->tld):null);
    }
    private function publication(string $tld,\Closure $binding,int $server,array &$once,bool $queueRecovery,\DateTimeImmutable $now): array
    {
        if(!isset($once['publication'][$server])){
            $once['publication'][$server]=$this->work->status($binding());
        }
        $status=OfferWork::statusForEnding($once['publication'][$server],$tld);
        // Local publication has its own schedule, independently of the feed date.
        unset($status['due_at']);
        return $queueRecovery||!empty($status['local_failure'])?self::waiting($status,$now):self::missing('Prices will be published automatically.');
    }
    /** @return array{0:?array,1:?array} a step to return now, or a step to show unless a cost step comes first */
    private function terms(Tld $t,\Closure $binding,\Closure $readable,int $server,array &$once,bool $queueRecovery,\DateTimeImmutable $now): array
    {
        if(!$this->work||!$readable($b=$binding())){return [self::setup($server,$once),null];}
        if($queueRecovery){$this->work->requestFacts($b,$t->tld);}
        $status=$once['terms'][$server][$t->tld]??=$this->work->status($b,$t->tld);
        if(!$queueRecovery&&$status['state']==='unknown'){return [null,self::missing('Registrar terms not read yet.')];}
        if($status['state']==='unsupported'){return [null,self::missing('Ask the registrar to confirm terms for .'.$t->tld.'.',null)];}
        return [self::waiting($status,$now),null];
    }
    /** The first needed cost that is missing, old or refused, with the read that would fix it. */
    private function costs(Tld $t,array $offers,string $action,int $term,array $rule,\Closure $binding,\Closure $readable,int $server,array &$once,bool $queueRecovery,\DateTimeImmutable $now): ?array
    {
        $costs=StaffCatalogue::costs($offers);
        foreach(Retail::terms($action,$term) as [$needed,$years]){
            $key=$needed.':'.$years;
            $cost=$offers[$key]??null;$observation=$cost?->observation();
            if($observation&&$observation->fresh($now)&&!$observation->enabled){return self::notOffered($t,$needed);}
            if(!$observation||!$observation->fresh($now)||$cost->staffRetail()===null){
                if($observation?->fresh($now)){
                    $quote=Retail::quote($observation,$rule,$costs);
                    if($quote===null||PricingRule::units($quote,2)<1){return self::missing('Set a positive '.self::NAMES[$observation->action].' price in Edit prices on .'.$t->tld.'.');}
                }
                if(!$this->work||!$readable($b=$binding())){return self::setup($server,$once);}
                $status=$once['synced'][$server]??$once['status'][$server]??=$this->work->status($b);
                $status=OfferWork::statusForEnding($status,$t->tld);
                if(!empty($status['local_failure'])){return self::waiting($status,$now,feedWait:true);}
                if(!$observation&&($status['succeeded_at']??0)>$now->getTimestamp()-86400&&empty($status['remaining'])&&self::readSinceSelected($t,(int)$status['succeeded_at'],$once)){
                    [$needed,$years]=explode(':',$key);$name=self::NAMES[$needed];
                    $at=\Paymenter\Extensions\Servers\Domains\Presentation\StaffTime::at((int)$status['succeeded_at']);
                    return self::missing('The registrar lists no '.$years.'-year '.$name.' cost. Prices updated '.$at.'.',null);
                }
                if(!$queueRecovery){
                    if(!empty($status['failure'])){return self::missing(TldFacts::syncCause($status['failure']).'.','account')+['accountFailure'=>true];}
                    return isset($status['due_at'])||in_array($status['state'],['queued','running','retrying'],true)
                        ?self::waiting($status,$now,feedWait:true):self::missing('No current registrar cost for this term.');
                }
                if(!isset($once['synced'][$server])){$this->work->sync($b,RequestOrigin::Background);$once['synced'][$server]=$this->work->status($b);}
                return self::waiting(OfferWork::statusForEnding($once['synced'][$server],$t->tld),$now,feedWait:true);
            }
        }
        return null;
    }
    private static function step(string $state,string|HtmlString $next,?string $open=null): array { return compact('state','next','open'); }
    private static function missing(string $next,?string $open='tld'): array { return self::step('missing',$next,$open); }
    /** The account's own setup stops the row. A list says this once for the account, above its rows. */
    private static function setup(int $server,array &$once): array
    { return self::missing($once['account'][$server]??=TldFacts::setupStep($server),'account')+['setup'=>true]; }
    /** A term the registrar doesn't offer. A staff Off stays its own state. */
    private static function unsupported(?string $next=null): array { return self::step('off',$next??self::TERM_NOT_OFFERED)+['unsupported'=>true]; }
    private static function waiting(array $s,\DateTimeImmutable $now,bool $feedWait=false): array
    {
        if(!empty($s['local_failure'])){
            $retry=$s['publication_retry_at']??null;
            $next=$retry!==null&&$retry>$now->getTimestamp()
                ?new HtmlString(TldFacts::PUBLICATION_RETRY.'. '.Sheet::moment($retry,'Next publication try')->toHtml().'.')
                :TldFacts::PUBLICATION_RETRY.'. Publication retries automatically.';
            return self::step('checking',$next);
        }
        if($feedWait&&isset($s['succeeded_at'])&&!empty($s['remaining'])){
            return self::step('running','Applying saved prices.')+['feedWait'=>true];
        }
        $scheduled=isset($s['due_at'])&&$s['due_at']>=$now->getTimestamp()&&empty($s['remaining']);
        return self::step('checking',$scheduled?self::nextCheck((int)$s['due_at']):'Registrar check queued.')+($feedWait?['feedWait'=>true]:[]);
    }
    /** The next step for a registrar requirement checkout can't meet: name it and its fix. */
    private static function unsupportedNext(Tld $t,array &$once,?Facts $facts=null): string
    {
        if($facts===null){try{$facts=OfferState::facts($t->catalogue_facts);}catch(\Throwable){$facts=null;}}
        $cause=OfferTerms::unsupportedCause($facts,(string)$t->registrar_key,(string)$t->tld);
        if($cause===TldFacts::UNSUPPORTED[0]){return 'Checkout can’t collect the required details. Another registrar is needed.';}
        $reason=TldFacts::unmet($cause);
        // One read says which TLDs another account lists, so only those look for another registrar.
        $shared=$once['shared']??=\Illuminate\Support\Facades\DB::table('domains_tlds')->groupBy('tld')->havingRaw('count(*)>1')->pluck('tld','tld')->all();
        return $reason.' for .'.$t->tld.'. '.(isset($shared[$t->tld])?TldFacts::fixText($reason,tld: $t):TldRegistrar::none((self::policies($once)[$t->tld]??null)?->server_id!==null));
    }
    /** When the queued read runs, in the viewer's time zone like the other staff times. */
    private static function nextCheck(int $at): HtmlString
    { return new HtmlString(Sheet::moment($at,'Next check')->toHtml().'.'); }
    /** An absent cost is the registrar's answer only when the feed was read after this TLD's seller was last saved. */
    private static function readSinceSelected(Tld $t,int $succeededAt,array &$once): bool
    {
        $saved=(self::policies($once)[$t->tld]??null)?->updated_at;
        return TldFacts::feedConfirmed(['selected_at'=>$saved?\Carbon\CarbonImmutable::parse($saved)->getTimestamp():null,'succeeded_at'=>$succeededAt]);
    }
    /** One read of who takes new orders serves every row on the page. */
    private static function policies(array &$once): array
    { return $once['policies']??=\Illuminate\Support\Facades\DB::table('domains_sales_policies')->get()->keyBy('tld')->all(); }
    /** This account is already the chosen registrar but its seller row has the action off: name that switch. */
    private static function sellerStep(Tld $t,string $action,array &$once): string
    {
        $p=self::policies($once)[$t->tld]??null;
        $chosen=$p&&(int)$p->server_id===(int)$t->server_id&&$p->account_fingerprint===$t->account_fingerprint&&$p->registrar_key===$t->registrar_key;
        return $chosen&&in_array($action,['register','transfer'],true)&&!$p->{$action.'_enabled'}
            ?'Allow '.($action==='register'?'registrations':'transfers').' in More → Change registrar on .'.$t->tld.'.'
            :'Choose the registrar in More on .'.$t->tld.'.';
    }
}
