<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\Accounts;
use Paymenter\Extensions\Servers\Domains\Staff\Settings\SettingsInventory;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarFactories;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Models\Account;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Accounts, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\SandboxEnrollment;
/** Explicit local OTE enrollment, never a provider-confirmed identity verifier. */
final class NameSiloSandbox
{
    public const KEY=SettingsInventory::SANDBOX_ENROLLMENT;
    public const PREFIX='namesilo-ote-enrollment:';
    public static function enabled(): bool {return config('domains.namesilo_sandbox_enrollment.enabled',false)===true;}
    public static function enrolled(Account $a): bool
    {try{$identity=$a->stable_identity;return is_string($identity)&&str_starts_with($identity,self::PREFIX);}catch(\Exception){return false;}}
    public static function bootstrap(RegistrarRegistry $registry): bool
    {
        if(!self::enabled()){return false;}
        // Explicit provider compositions use RegistrarFactories::install instead of this OTE opt-in.
        $registry->register('namesilo',RegistrarRegistry::CREDENTIAL_KEYS['namesilo'],new NameSilo\AccountVerifier,static fn()=>throw new \DomainException('Domain reads require separate deployment composition.'),
            static function(AccountBinding $binding,#[\SensitiveParameter] array $credentials): NameSilo\Driver {
                self::requireEnrollment($binding,$credentials);
                return new NameSilo\Driver(new NameSilo\Client($binding,$credentials['api_key']),[]);
            },true, readerEnvironment: Environment::Test);
        return true;
    }
    public static function requireTest(Environment $environment): void
    {if(!self::enabled()||$environment!==Environment::Test){throw new \DomainException(SandboxEnrollment::UNAVAILABLE);}}
    public static function requireEnrollment(AccountBinding $binding,#[\SensitiveParameter] array $credentials): void
    {
        self::requireTest($binding->environment);
        if($binding->registrarKey!=='namesilo'){throw new \DomainException(SandboxEnrollment::UNAVAILABLE);}
        $account=Account::where('server_id',$binding->serverId)->firstOrFail();
        $actual=new AccountBinding($account->registrar_key,(int)$account->server_id,Environment::from($account->environment),$account->stable_identity);
        $binding->requireMatch($actual);
        $server=\App\Models\Server::whereKey($binding->serverId)->where('extension','Domains')->where('enabled',true)->firstOrFail();
        $setting=$server->settings()->where('key',self::KEY)->first();
        if(!$setting||!$setting->encrypted||!is_string($setting->value)||$setting->value===''){
            throw new \DomainException(SandboxEnrollment::UNAVAILABLE);
        }
        $facts=json_decode($setting->value,true,8,JSON_THROW_ON_ERROR);
        self::validate($account,$facts,$credentials);
    }
    public static function facts(int $server,#[\SensitiveParameter] string $label,#[\SensitiveParameter] array $credentials): array
    {
        if(array_keys($credentials)!==['api_key']||!is_string($credentials['api_key'])||$credentials['api_key']===''
            ||strlen($credentials['api_key'])>256||preg_match('/[\x00-\x20\x7f]/',$credentials['api_key'])
            ||$label!==trim($label)||$label===''||strlen($label)>128||!mb_check_encoding($label,'UTF-8')
            ||preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u',$label)||str_contains($label,$credentials['api_key'])){
            throw new \DomainException(SandboxEnrollment::INVALID_INPUT);
        }
        return ['contract'=>'namesilo_ote_enrollment_v1','enrollment_id'=>bin2hex(random_bytes(16)),'server_id'=>$server,
            'label'=>$label,'key_fingerprint'=>hash('sha256',$credentials['api_key']),
            'provider_confirmed_account'=>false,'authenticated_ote_key'=>true];
    }
    public static function identity(#[\SensitiveParameter] array $facts): string
    {return self::PREFIX.hash('sha256',json_encode($facts,JSON_THROW_ON_ERROR));}
    public static function checkKey(#[\SensitiveParameter] array $credentials): void
    {
        Accounts::checkNameSiloSandboxKey($credentials);
    }
    public static function validate(Account $a,#[\SensitiveParameter] array $facts,#[\SensitiveParameter] array $credentials): void
    {
        self::requireTest(Environment::from($a->environment));
        self::validateRetained($a,$facts,$credentials);
    }
    /** Retained continuity is independent of the retired balance-only deployment opt-in. */
    public static function validateRetained(Account $a,#[\SensitiveParameter] array $facts,#[\SensitiveParameter] array $credentials): void
    {
        self::validateLineage($a,$facts);
        if(!hash_equals($facts['key_fingerprint'],hash('sha256',$credentials['api_key']))){
            throw new \DomainException('Sandbox enrollment changed.');
        }
    }
    /** Original enrollment stays immutable after current local facts take over credential continuity. */
    public static function validateLineage(Account $a,#[\SensitiveParameter] array $facts): void
    {
        if($a->registrar_key!=='namesilo'||$a->environment!==Environment::Test->value||($facts['contract']??null)!=='namesilo_ote_enrollment_v1'
            ||($facts['server_id']??null)!==(int)$a->server_id||($facts['provider_confirmed_account']??null)!==false
            ||($facts['authenticated_ote_key']??null)!==true||!hash_equals($a->stable_identity,self::identity($facts))
            ||!is_string($facts['key_fingerprint']??null)||!preg_match('/^[a-f0-9]{64}$/D',$facts['key_fingerprint'])){
            throw new \DomainException('Sandbox enrollment changed.');
        }
    }
}
