<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Catalogue\Staff;
use Paymenter\Extensions\Servers\Domains\Catalogue\{OfferState, StaffCatalogue, TermSupport};

use Paymenter\Extensions\Servers\Domains\Models\{Account,Tld};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\{CardFee, PricingRules};
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsWrites;

/** What the staff settings dialogs read from the installed catalogue. */
final class SettingsCatalogue
{
    /** The TLD's saved pricing rule, or the business default without a card fee. */
    public static function savedRule(int $server,?Tld $t): array
    { return $t ? self::catalogue()->pricing($server,$t) : (new PricingRules)->defaultRule(fee:CardFee::NONE); }
    /** Which saved rule the TLD has, so an unreadable one can be named. */
    public static function ruleKind(Tld $t): string
    {
        $intent=OfferState::decode($t->catalogue_intent);
        return !isset($intent['pricing_rule'])?'default':match($intent['pricing_rule']['mode']??null){'fixed'=>'fixed','markup_percent','markup_amount','markup_fee_percent'=>'markup',default=>'pricing'};
    }
    public static function usesDefault(?int $tld): bool
    { return self::catalogue()->own(Tld::findOrFail($tld)) === false; }
    /** How many TLDs for sale follow Default pricing, across every registrar account. */
    public static function followers(): int
    {
        $catalogue=StaffCatalogue::routed();$names=[];
        if($catalogue!==null){TldFacts::bound(Tld::query())->chunkById(StaffCatalogue::SALES_BATCH,static function($rows)use($catalogue,&$names):void {
            $sold=array_flip($catalogue->saleIds($rows));
            foreach($rows as $t){if(isset($sold[(int)$t->id])&&$catalogue->own($t)===false){$names[$t->tld]=true;}}
        });}
        return count($names);
    }
    public static function setting(?int $tld,string $key): bool|int
    { return self::catalogue()->setting(Tld::findOrFail($tld),$key); }
    /** Sync needs an account whose price list we can read. */
    public static function syncReadable(?Account $account): bool
    {
        try{return $account!==null&&StaffCatalogue::routed()?->readable(AccountBindings::binding($account));}
        catch(\Exception){return false;}
    }
    public static function queueSync(int $actor,int $server,string $key): void
    {
        app(StaffSettingsWrites::class)->run(new StaffSettingsReview($actor,$server,null,'import',$key,''),[]);
    }
    /** Each sold term's cost, current price and the price saving would publish. */
    public static function preview(Tld $t,array $rule): array
    { return self::catalogue()->preview($t,$rule); }
    /** What the saved account terms allow for one TLD, with its current bounds; null when unreadable. */
    public static function allowedTerms(int $server,?int $tld): ?array
    {
        try{
            $account=Account::pageOrFail($server);$t=Tld::findOrFail($tld);
            $catalogue=self::catalogue();
            $safe=$catalogue->restorable($t);$register=$safe['register'];
            $max=max(TermSupport::MIN_YEARS,$catalogue->setting($t,'max_years'),...$register);
            return ['ending'=>$t->tld,'register'=>$register,'max'=>$max,'register_allowed'=>$register!==[],'transfer_allowed'=>$safe['transfer']];
        }catch(\Exception){return null;}
    }

    private static function catalogue(): StaffCatalogue
    { return StaffCatalogue::routed() ?? throw new \DomainException(FreshInstallation::MESSAGE); }
}
