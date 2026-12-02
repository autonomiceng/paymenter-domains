<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Pricing;

use App\Models\Server;
use Illuminate\Support\Facades\{DB, Log};
use Paymenter\Extensions\Servers\Domains\Catalogue\{CatalogueActivation, Edit, OfferState, Pricing, StaffCommands, Writer};
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Tld};
use Paymenter\Extensions\Servers\Domains\Services\{AccountBindings, BusinessSetting, CardFee, PricingRule, PricingRules, StaffSettingsReview, StorefrontCatalogueCache};

/** One global review saves once; each account then publishes independently, matching the legacy F51 result. */
final class DefaultPricing
{
    public function __construct(private readonly Writer $writer, private readonly Clock $clock, private readonly ?\Closure $current) {}

    public function publish(StaffSettingsReview $review, array $rule, array $fee): array
    {
        if(DB::transactionLevel()!==0||$review->action!=='default_pricing'||$review->serverId!==StaffSettingsReview::ALL_ACCOUNTS||$review->tldId!==null){throw new \DomainException('Business-wide pricing review required.');}
        $rule=PricingRule::validate($rule);
        if($rule['mode']==='fixed'){throw new \InvalidArgumentException('Set an own price on each TLD instead.');}
        $targets=DB::transaction(fn():array=>$this->save($review,$rule,$fee));
        $summary=['published'=>0,'failed'=>[],'skipped'=>[]];
        foreach(Account::orderBy('server_id')->get() as $a){
            $server=Server::find($a->server_id);$name=$server?->name??'Server #'.$a->server_id;
            if(!$server?->enabled){$summary['skipped'][]=$name;continue;}
            try{foreach($targets[$a->server_id]??[] as $target){$this->republish($a,$target,$name,$summary);}}
            catch(\Throwable $error){
                $summary['failed'][$name.' #'.$a->server_id]??=[];
                Log::warning('Domains default pricing account failed.',['server_id'=>(int)$a->server_id,'exception_class'=>$error::class]);
            }
        }
        try{$review->finish('publication_completed',$summary);}
        catch(\Throwable $error){$summary['audit_failed']=true;Log::warning('Domains pricing publication outcome audit failed.',['action'=>$review->action,'exception_class'=>$error::class]);}
        return $summary;
    }

    /** Save the rule and fee once, then mark each offer the change affects. */
    private function save(StaffSettingsReview $review, array $rule, array $fee): array
    {
        $review->lockActor();$review->lockAccounts();
        if($this->current){($this->current)();}else{CatalogueActivation::active(CatalogueActivation::generation());}
        $review->check(false,static fn()=>StaffCommands::stamp(StaffSettingsReview::ALL_ACCOUNTS));
        // A fee-only edit cannot change an ordinary default's retail calculation or publication authority.
        try{$prior=(new PricingRules)->defaultRule(true,CardFee::NONE);}
        catch(\DomainException|\InvalidArgumentException){$prior=null;}
        $ruleChanged=$prior!==PricingRule::validate([...$rule,'card_fee'=>CardFee::NONE]);
        try{$priorFee=CardFee::read(true);}
        catch(\DomainException|\InvalidArgumentException){$priorFee=null;}
        $feeChanged=$priorFee!==$fee;
        BusinessSetting::saveLocked(PricingRules::KEY,$rule);
        BusinessSetting::saveLocked(CardFee::KEY,$fee);
        $targets=[];$accounts=Account::orderBy('server_id')->lockForUpdate()->get()->keyBy('server_id');
        $tlds=Tld::orderBy('id')->lockForUpdate()->get();
        $policies=DB::table('domains_sales_policies')->whereIn('tld',$tlds->pluck('tld')->unique())->orderBy('tld')->get()->keyBy('tld');
        foreach($tlds as $t){
            $a=$accounts[$t->server_id]??null;
            if($a===null||$t->account_fingerprint!==$a->account_fingerprint||$t->registrar_key!==$a->registrar_key){continue;}
            // Read the saved rule independently of the new fee; unreadable rules keep their TLD warning.
            try{$own=Pricing::own($t);
                if($own!==null){PricingRule::validate([...$own,'card_fee'=>CardFee::NONE]);}}
            catch(\DomainException|\InvalidArgumentException){continue;}
            if($own!==null&&$own['mode']!=='markup_fee_percent'){continue;}
            $feeMode=($own??$rule)['mode']==='markup_fee_percent';
            if(!self::pending($t,$a,$policies->get($t->tld))&&!($own===null&&$ruleChanged)&&!($feeMode&&$feeChanged)){continue;}
            $targets[$t->server_id][]=['id'=>(int)$t->id,'pricing'=>['own'=>$own,'rule'=>Pricing::rule($t,$rule,$fee)]];
            // Failed publications must not leave old prices purchasable after the shared rule changes.
            $t->increment('catalogue_revision');
        }
        StorefrontCatalogueCache::invalidateAfterCommit();$review->record();return $targets;
    }

    /** Discovery invalidates the offer revision before publication. A failed turn remains pending. */
    private static function pending(Tld $t, Account $a, ?object $policy): bool
    {
        try{
            $published=OfferState::published($t->catalogue_published_revision);
            return $published===null||!$published->matches(
                OfferState::revision($t,OfferState::decode($a->catalogue_defaults),$policy));
        }
        catch(\JsonException|\TypeError){return true;}
    }

    /** Publish one target under current costs; a rule switched since discovery is no longer this save's target. */
    private function republish(Account $a, array $target, string $name, array &$summary): void
    {
        $id=$target['id'];$t=Tld::findOrFail($id);
        try{
            if(!Pricing::matchesPublication($t,$target['pricing'])){return;}
            $b=AccountBindings::binding($a);
            $this->writer->apply(Edit::republish($b,$t->tld,$target['pricing']),
                OfferState::revision($t,OfferState::decode($a->catalogue_defaults),DB::table('domains_sales_policies')->where('tld',$t->tld)->first()));
            $summary['published']++;
        }catch(\Throwable $error){
            try{if(!Pricing::matchesPublication(Tld::findOrFail($id),$target['pricing'])){return;}}
            catch(\Throwable){/* Preserve the original publication failure when current pricing cannot be read. */}
            $summary['failed'][$name.' #'.$a->server_id][]='.'.$t->tld;
            if(!$error instanceof \DomainException){Log::warning('Domains default pricing publish failed.',['tld'=>$t->tld,'exception_class'=>$error::class]);}
        }
    }
}
