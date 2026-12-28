<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use App\Models\Server;
use Paymenter\Extensions\Servers\Domains\Contracts\LiveActivationEvidence;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, AccountFacts, LocalAccountEnrollment};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\SiteSettingMissing;
/** Local Live evidence for LiveActivation and the NameSilo feature switches. It never calls the provider. */
final class ActivationEvidence implements LiveActivationEvidence
{
    public function __construct(private readonly ?AccountFacts $facts=null) {}
    /** TEST accepts only the authenticated local lineage, never a Live account or an OTE label. */
    public static function testAccount(AccountBinding $binding): Account
    {
        if($binding->registrarKey!=='namesilo'||$binding->environment!==Environment::Test
            ||config('domains.namesilo_account.environment')!=='test'){throw new \DomainException('TEST NameSilo account required.');}
        return AccountPageReads::get(__METHOD__, $binding->fingerprint, static function () use ($binding): Account {
            $account=Account::where('server_id',$binding->serverId)->sole();
            $binding->requireMatch(AccountBindings::binding($account));
            app(AccountBindings::class)->credentialRevision($binding);
            return $account;
        });
    }
    public function deployment(AccountBinding $binding): bool
    {return $binding->registrarKey==='namesilo'&&$binding->environment===Environment::Live&&config('domains.namesilo_account.environment')==='live';}
    public function site(): string
    {
        try{return AccountBindings::site();}catch(\DomainException){throw new \DomainException('Live NameSilo site unavailable.');}
    }
    /** @return array{Account,array} The enabled server's account on this Live site and its entry in the site's list. */
    public function siteAccount(AccountBinding $binding): array
    {
        $site=$this->site();$account=($this->facts?->accounts??Account::query())->where('server_id',$binding->serverId)->sole();
        $binding->requireMatch(AccountBindings::binding($account));
        ($this->facts?->servers??Server::query())->where('id',$binding->serverId)->where('extension','Domains')->where('enabled',true)->sole();
        $rows=config('domains.namesilo_live.accounts',[]);$row=is_array($rows)?collect($rows)->firstWhere('fingerprint','===',$binding->fingerprint):null; // Listed by the Live account ID the page shows.
        if(($account->live_site??$site)!==$site){throw new \DomainException('Live NameSilo account unavailable.');}
        if(!is_array($row)){throw SiteSettingMissing::unlisted('namesilo');}
        return [$account,$row];
    }
    public function account(AccountBinding $binding): array
    {
        if(!$this->deployment($binding)){throw new \DomainException('Live NameSilo account required.');}
        [$account,$row]=$this->siteAccount($binding);
        if(!LocalAccountEnrollment::enrolled($account)){throw new \DomainException('Live NameSilo account unavailable.');}
        app(AccountBindings::class)->credentialRevision($binding,facts:$this->facts); // Refuses a key that is not the verified one.
        return $row;
    }
    public function enabled(AccountBinding $binding,string $feature): bool
    {
        if(!in_array($feature,['catalogue','registration','transfer','renewal','management'],true)){return false;}
        try{$this->account($binding);return true;}catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
    }
    public function label(): string {return 'NameSilo';}
    private static function settings(): array {return [config('domains.namesilo_live'),config('domains.namesilo_account.environment')];}
    public function requireControls(array $evidence): void
    {
        foreach(['reject_invalid_contacts','restore_disabled','auto_replenishment_disabled'] as $control){
            if(($evidence['portal_controls'][$control]??null)!==true){
                throw SiteSettingMissing::reply('namesilo',$this->label(),'account settings');
            }
        }
    }
    /** NameSilo never says whose key it is, so the approval names the saved key's revision. */
    public function login(AccountBinding $binding): string
    {$this->receiptContext($binding);return app(AccountBindings::class)->credentialRevision($binding,facts:$this->facts);}
    /** The site's settings a running Live runtime was built under. */
    public function receiptContext(AccountBinding $binding): array
    {
        $this->account($binding);
        return ['deployment'=>hash('sha256',json_encode(self::settings(),JSON_THROW_ON_ERROR))];
    }
}
