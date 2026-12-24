<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferReadiness;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Storefront\StorefrontCatalogueCache;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomTestRenewal;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
/** The Live approval both registrars share. Proof comes from the site's dated answers, never a staff checkbox or TEST defaults. */
final class EnomLiveActivation
{
    public const KEY=LiveActivation::KEY;
    public const FEATURES=LiveActivation::FEATURES;
    public static function featureEnabled(AccountBinding $b,string $feature): bool
    {return $b->registrarKey==='namesilo'?NameSiloFeatureSettings::enabled($b,$feature):EnomLive::enabled($b,$feature);}
    public static function engine(AccountBinding|Account $b): LiveActivation
    {return new LiveActivation(($b instanceof Account?$b->registrar_key:$b->registrarKey)==='namesilo'?new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ActivationEvidence:new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ActivationEvidence);}
    public static function requireHistory(HistoryAcceptance $h): void {self::engine($h->binding)->requireHistory($h);}
    public static function current(AccountBinding $b): bool {return self::engine($b)->current($b);}
    public static function stands(AccountBinding $b): bool {return self::engine($b)->stands($b);}
    /** Whether a Live feature may send. Transfers are checked against their own dated answer each time; stopping registrations is the switch's job. */
    public static function accepts(AccountBinding $b,string $feature): bool
    {
        if(!self::current($b)||$feature!=='transfer'){return self::current($b);}
        try{$engine=self::engine($b);$engine->history($b,$engine->evidence($b),'transfer');return true;}catch(\DomainException){return false;}
    }
    public static function problems(Account $a,array $features,?array $projection=null): array
    {
        return self::engine($a)->problems($a,$features,static function()use($a,$features,$projection):void {
            $review=$projection??self::priceReview($a,$features);
            if($review['missing']!==null){throw new \DomainException($review['missing']);}
        });
    }
    private static function priceReview(Account $a,array $features): array
    {
        $offers=OfferReadiness::routed()??throw new \DomainException(FreshInstallation::MESSAGE);
        return $offers->review($a,$features,DB::transactionLevel()>0);
    }

    /** What stops the switch with no call needed: a copied site, then the site's entry and limits for the account. The switch
     * asks before it reads the balance, and again under the lock. */
    public static function requireSiteEntry(Account $a): void
    {
        if(($copy=LiveActivation::copyStops($a))!==null){throw new \DomainException($copy);}
        $b=AccountBindings::binding($a);self::engine($b)->limits($b);
    }
    public static function requireReady(Account $a,array $features): void
    {if($problems=self::problems($a,$features)){throw new \DomainException(implode("\n",$problems));}}
    /** The feature writers call this, so a feature cannot go on at a Live account whose requests were never approved. */
    public static function requireFeature(StaffSettingsReview $r,AccountBinding $b,string $feature): void
    {
        if($b->environment!==Environment::Live){return;}
        if(!self::current($b)){throw new \DomainException('Turn Registrar requests on first.');}
        self::requireReady(Account::where('server_id',$b->serverId)->sole(),[$feature=>true]);
        if(in_array($feature,['renewal','transfer'],true)){
            $engine=self::engine($b);HistoryAcceptances::saveLocked($engine->history($b,$engine->evidence($b),$feature));
        }
    }
    public static function charges(Account $a,bool $transfers): string
    {$b=AccountBindings::binding($a);return self::engine($b)->charges($b,$transfers&&self::featureEnabled($b,'transfer'));}
    /** What the switch may turn on: registrations where the site allows them, and renewals already approved. */
    public static function features(AccountBinding $b): array
    {return ['registration'=>self::featureEnabled($b,'registration'),'renewal'=>EnomTestRenewal::stored($b)];}
    /** Turning requests on is the approval. The caller holds the account and saves On in the same transaction. */
    public static function approve(Account $a): void
    {
        self::requireSiteEntry($a);$b=AccountBindings::binding($a);$engine=self::engine($b);self::requireReady($a,$features=self::features($b));
        if($features['registration']){HistoryAcceptances::saveLocked($engine->history($b,$engine->evidence($b),'registration'));}
        $s=Server::findOrFail($b->serverId)->settings()->firstOrNew(['key'=>self::KEY]);
        $s->encrypted=true;$s->type='string';$s->value=json_encode($engine->receiptFor($b),JSON_THROW_ON_ERROR);$s->save();
        StorefrontCatalogueCache::invalidateAfterCommit();
    }
}
