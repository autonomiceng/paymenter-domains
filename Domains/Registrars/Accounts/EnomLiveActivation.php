<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use App\Models\{Server,User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Catalogue\OfferReadiness;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Environment};
use Paymenter\Extensions\Servers\Domains\Catalogue\Pricing\PricingRule;
use Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
use Paymenter\Extensions\Servers\Domains\Storefront\StorefrontCatalogueCache;
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalBillingSettings;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLiveCalls;
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\{EnomTestRenewal, EnomTestTransfer};
use Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts\EnomLive;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\StaffSettingsReview;
/** Local activation only. Provider evidence comes from reviewed deployment input, never a staff checkbox or TEST defaults. */
final class EnomLiveActivation
{
    public const KEY=LiveActivation::KEY;
    public const FEATURES=LiveActivation::FEATURES;
    private const PRICE_MISSING='Costs and prices Missing. Check the enabled TLDs, registrar and last price update on the TLD list.';
    public static function defaults(Account $a): array
    {
        $b=AccountBindings::binding($a);$out=[];
        foreach(self::FEATURES as $feature){$out[$feature]=self::featureEnabled($b,$feature);}
        // Suggest transfers only for an unreviewed account. A saved Off (including an old
        // activation that left transfer unsaved) must never become On merely by reopening Activate.
        $key=$b->registrarKey==='namesilo'?SettingsInventory::namesilo('transfer'):EnomLive::key($b,EnomTestTransfer::KEY);
        if(self::engine($a)->receipt($a)!==[]||Server::findOrFail($b->serverId)->settings()->where('key',$key)->exists()){
            $out['transfer']=$out['transfer']&&EnomTestTransfer::stored($b);
        }
        return $out;
    }
    public static function featureEnabled(AccountBinding $b,string $feature): bool
    {return $b->registrarKey==='namesilo'?NameSiloFeatureSettings::enabled($b,$feature):EnomLive::enabled($b,$feature);}
    private static function engine(AccountBinding|Account $b): LiveActivation
    {return new LiveActivation(($b instanceof Account?$b->registrar_key:$b->registrarKey)==='namesilo'?new \Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\ActivationEvidence:new \Paymenter\Extensions\Servers\Domains\Registrars\Enom\ActivationEvidence);}
    public static function stamp(Account $a,bool $balance=false): string
    {
        $stamp=self::engine($a)->stamp($a,$balance);$offers=OfferReadiness::routed();
        return $offers?hash('sha256',json_encode([$stamp,$offers->stamp($a)],JSON_THROW_ON_ERROR)):$stamp;
    }
    public static function requireHistory(HistoryAcceptance $h): void {self::engine($h->binding)->requireHistory($h);}
    public static function current(AccountBinding $b): bool {return self::engine($b)->current($b);}
    public static function registrationAccepted(AccountBinding $b): bool {return self::engine($b)->registrationAccepted($b);}
    public static function enabling(Account $a,array $features): array
    {
        $b=AccountBindings::binding($a);
        return self::engine($b)->enabling($a,$features,['registration'=>(self::engine($a)->receipt($a)['registration']??false)===true,
            'renewal'=>EnomTestRenewal::stored($b),'management'=>EnomTestManagement::stored($b),'transfer'=>EnomTestTransfer::stored($b)]);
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

    public static function requireReady(Account $a,array $features): void
    {if($problems=self::problems($a,$features)){throw new \DomainException(implode("\n",$problems));}}
    /** Called by the existing feature writers too, so calling one directly cannot replace activation with verified=true. */
    public static function requireFeature(StaffSettingsReview $r,AccountBinding $b,string $feature): void
    {
        if($b->environment!==Environment::Live){return;}
        if($r->action!=='activate'&&!self::current($b)){throw new \DomainException('Activate live sales first. Open the registrar account to see what is missing.');}
        self::requireReady(Account::where('server_id',$b->serverId)->sole(),[$feature=>true]);
        if(in_array($feature,['renewal','transfer'],true)){
            $engine=self::engine($b);HistoryAcceptances::saveLocked($engine->history($b,$engine->evidence($b),$feature));
        }
    }
    public static function review(StaffSettingsReview $r,array $data): void
    {
        if($r->action!=='activate'||$r->tldId!==null||($data['confirmed']??null)!==true){throw new \DomainException('Confirm Activate on the registrar account.');}
        $features=[];foreach(self::FEATURES as $feature){if(!is_bool($data[$feature]??null)){throw new \DomainException('Choose the Live features to activate.');}$features[$feature]=$data[$feature];}
        $r->input($features);
        $r->local(static function()use($r,$features):void {
            $a=Account::where('server_id',$r->serverId)->sole();$b=AccountBindings::binding($a);
            if(!in_array($b->registrarKey,['enom','namesilo'],true)||$b->environment!==Environment::Live){throw new \DomainException('Live registrar account required.');}
            $engine=self::engine($b);$enabling=self::enabling($a,$features);$receipt=$engine->receipt($a);
            if($enabling){
                self::requireReady($a,$enabling);$e=$engine->evidence($b);
                $receipt=$engine->receiptFor($b);
                if($enabling['registration']??false){HistoryAcceptances::saveLocked($engine->history($b,$e,'registration'));}
            }
            $settings=RegistrarRegistry::settings($b);
            foreach(['renewal','management','transfer'] as $feature){
                if(!$features[$feature]&&!$settings->switch($feature)['on']){continue;}
                if(!User::findOrFail($r->actorId)->hasPermission(StaffSettingsReview::permission('live_'.$feature))){throw new \DomainException(StaffSettingsReview::STAFF_REQUIRED);}
                if(!$features[$feature]||isset($enabling[$feature])){$settings->review($feature,$r,['accept'=>$features[$feature],'verified'=>true]);}
            }
            $s=Server::findOrFail($r->serverId)->settings()->firstOrNew(['key'=>self::KEY]);
            $s->encrypted=true;$s->type='string';$s->value=json_encode([...$receipt,'registration'=>$features['registration']],JSON_THROW_ON_ERROR);$s->save();
            StorefrontCatalogueCache::invalidateAfterCommit();
            if($enabling){app(AccountBindings::class)->setProcessing($r->serverId,true,static function($server,$account):void {app(AccountBindings::class)->requireReadableLocked($server,$account);});}
        });
    }
    public static function summary(Account $a,?array $features=null): array
    {
        $features??=self::defaults($a);$b=AccountBindings::binding($a);$balance=self::engine($a)->balance($a);$details=[];
        $details[]=implode(', ',array_map(static fn($feature)=>ucfirst($feature).' '.($features[$feature]?'On':'Off'),self::FEATURES)).'.';
        $details[]='Account '.$b->fingerprint.', site '.($a->live_site??'Missing: verify the API connection').'.';
        $provider=$a->registrar_key==='namesilo'?'NameSilo':'Enom';
        $limits=$provider==='Enom'?EnomLiveCalls::facts($b):'Our daily call and spending limits are set by your site admin.';
        $amount=\Paymenter\Extensions\Servers\Domains\Money\MoneyDisplay::exact($balance?->amount,$balance?->currency??'USD');
        $details[]='Balance '.($amount??'Missing: use Check balance').'. '.$limits;
        $billing=RenewalBillingSettings::read((int)$a->server_id);
        $details[]='Renewal invoices '.$billing['issue_days'].' days before expiry, due '.$billing['due_days'].' days before. Renewals also enable scheduled invoices and customer early renewals.'.($provider==='Enom'?' Late renewal has a separate account switch.':'');
        try{$review=self::priceReview($a,$features);}catch(\DomainException $e){
            $missing=(($features['registration']??false)||($features['transfer']??false))
                ? self::PRICE_MISSING : $e->getMessage();
            $review=['costs'=>[],'failures'=>[],'missing'=>$missing];
        }
        $costs=$review['costs'];
        $counts=['register'=>0,'transfer'=>0,'renew'=>0];$min=$max=null;$exceptions=[];
        foreach($costs as $row){
            $counts[$row['action']]++;
            foreach(array_filter([$row['cost'],$row['renewCost']],static fn($cost)=>$cost!==null) as $cost){
                $units=PricingRule::units($cost);$min=$min===null?$units:min($min,$units);$max=$max===null?$units:max($max,$units);
            }
            if($row['note']!==null){$exceptions[$row['tld']]=['tld'=>$row['tld'],'note'=>$row['note']];}
        }
        return ['text'=>'Activate the selected Live features. '.$provider.' takes domain costs from this account’s balance.',
            'help'=>implode("\n",$details),'costs'=>$costs,'counts'=>$counts,'tlds'=>count(array_unique(array_column($costs,'tld'))),
            'range'=>$min===null?null:[PricingRule::decimal($min,4),PricingRule::decimal($max,4)],'exceptions'=>array_values($exceptions),'failures'=>$review['failures'],
            'missing'=>self::problems($a,$features,$review)];
    }
}
