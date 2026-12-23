<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAttempt,OperationAttempts,StepKey};
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, EnomLiveActivation, EnomTestManagement, TestCatalogue, WriteAcceptance, WriteFeatures,
};
/** Built-in deployment policy. Staff owns catalogue acceptance and processing. */
final class EnomTestRegistration
{
    public static function enabled(AccountBinding $binding): bool
    { return EnomLive::enabled($binding,'registration') || (self::deploymentEnabled() && TestCatalogue::testDeployment($binding) && TestCatalogue::enabled($binding)); }
    public static function runtimeEnabled(AccountBinding $binding): bool
    {
        return $binding->registrarKey === 'enom' && (self::enabled($binding) || EnomTestRenewal::enabled($binding)
            || EnomTestManagement::enabled($binding) || EnomTestTransfer::enabled($binding) || self::recoveryEnabled($binding));
    }
    /** New sales need the selected Live acceptance; enabled() also serves retained-attempt reads. */
    public static function sellable(AccountBinding $binding): bool
    { return self::enabled($binding)&&(!EnomLive::deployment($binding)||EnomLiveActivation::registrationAccepted($binding)); }
    /** Catalogue authority can observe a retained sealed attempt after every write opt-in is removed. */
    public static function recoveryEnabled(AccountBinding $binding): bool
    {
        if(!TestCatalogue::enabled($binding)){return false;}
        $open=Operation::where('server_id',$binding->serverId)->where('account_fingerprint',$binding->fingerprint)->whereIn('state',['pending','uncertain']);
        // Renewals and purchases read seals from the ledger.
        if(OperationAttempts::sealedMany((clone $open)->where('action','renew')->pluck('id')->all(),StepKey::renew())!==[]){return true;}
        foreach($open->where('action','!=','renew')->cursor() as $op){
            try {
                if (AcquisitionAttempt::key($op->action) ? $op->acquisitionAttempt()?->sealed() : $op->managementAttempt()?->sealed()) { return true; }
            } catch (\PDOException $error) { throw $error; } catch (\Throwable) { continue; }
        }
        return false;
    }
    public static function deploymentEnabled(): bool
    { return config('domains.enom_writes.registration')===true && config('domains.enom_identity.environment')==='test' && config('domains.enom_catalogue.enabled')===true || config('domains.enom_identity.environment')==='live' && config('domains.enom_live.registration')===true; }
    public static function applies(Operation $operation): bool
    {
        return $operation->registrar_key === 'enom' && match ($operation->action) {
            'register' => self::deploymentEnabled() && in_array($operation->state, ['queued', 'waiting'], true),
            'transfer' => EnomTestTransfer::deploymentEnabled() && in_array($operation->state, ['queued', 'waiting'], true),
            default => false,
        };
    }
    public static function reason(): string
    {
        return config('domains.enom_writes.registration')!==true?'TEST registration is off in deployment configuration.'
            :(config('domains.enom_identity.environment')!=='test'?'TEST registration refused: the deployment identity environment is not test. Live and unset environments cannot use TEST registration.'
                :(config('domains.enom_catalogue.enabled')!==true?'TEST registration refused: the deployment TEST catalogue is off.'
                    :'Deployment allows TEST registration. The account needs at least one TLD saved under What you sell, processing on, and enough registrar funds. The worker checks the balance before sending.'));
    }
    /** Local predicates are checked before the worker claim; provider availability still uses the normal preflight. */
    public static function localHoldReason(AccountBinding $binding, Operation $op): ?string
    {
        if(!in_array($op->action,['register','transfer'],true)||$op->registrar_key!=='enom'||!($op->action==='transfer'?EnomTestTransfer::accepted($binding):self::enabled($binding))){return $op->action==='transfer'?'enom_test_transfer_setup_required':'enom_test_setup_required';}
        if($op->action==='register'&&!self::sellable($binding)){return 'write_acceptance_required';}
        $protocol=\Paymenter\Extensions\Servers\Domains\Registrars\Enom\RuntimeFactory::registrationAcceptance($binding);
        if(!$protocol['batch_route']||$protocol['interval_seconds']<25||!self::protocolEvidence($binding,$protocol)){return 'write_acceptance_required';}
        try {
            $caps=\Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::routed();
            $domain=\Paymenter\Extensions\Servers\Domains\Models\Domain::findOrFail($op->domain_id);
            if ($caps) { $caps->requireOrder($binding,$domain->tld,$op->action,(int)$op->term,nameservers:$op->payload['nameservers']??[]); return null; }
            return 'write_acceptance_required';
        } catch(WriteHeld $held){return $held->reason;}
        catch(\PDOException $error){throw $error;}catch(\Throwable){return 'write_acceptance_required';}
    }
    /** The worker would buy this name once released. Local facts only. */
    public static function releaseSends(Operation $op,?\Paymenter\Extensions\Servers\Domains\Models\Account $account): bool
    {
        if (BalanceRetries::candidate($op) || !$account?->processing_enabled) { return false; }
        $queued=clone $op; $queued->state='queued';
        try { return self::applies($queued) && self::localHoldReason(AccountBindings::binding($account), $op) === null; }
        catch (\Exception) { return false; }
    }
    /** Build account-bound ports without decrypting credentials or sending provider requests. */
    public static function factory(AccountBinding $binding): \Closure
    {
        if (!self::runtimeEnabled($binding)) { throw new \DomainException(self::reason()); }
        // Preflight reads and validates USD funds immediately before the seal.
        // Acceptance uses this environment's endpoint and the shared worker request interval.
        $protocolAcceptance=\Paymenter\Extensions\Servers\Domains\Registrars\Enom\RuntimeFactory::registrationAcceptance($binding);
        if(!$protocolAcceptance['batch_route']||$protocolAcceptance['interval_seconds']<25){throw new \DomainException('TEST registration acceptance evidence is unavailable.');}
        $protocolProbe=static fn(AccountBinding $current,bool $lock,?\Paymenter\Extensions\Servers\Domains\Data\Query $query=null):bool=>$binding->matches($current)&&self::protocolEvidence($current,$protocolAcceptance)&&($query?->action!==\Paymenter\Extensions\Servers\Domains\Data\Action::Transfer||EnomTestTransfer::accepted($current));
        return app(AccountBindings::class)->enomRuntimeFactory($binding,app(Clock::class),new WriteFeatures(registration:self::sellable($binding),transfer:EnomTestTransfer::enabled($binding),renewal:EnomTestRenewal::enabled($binding),management:EnomTestManagement::enabled($binding)),
            new WriteAcceptance($binding,true,$protocolAcceptance['batch_route'],$protocolAcceptance['interval_seconds'],null,$protocolProbe),
            EnomTestRenewal::enabled($binding)?EnomTestRenewal::acceptance($binding):new RenewalAcceptance($binding),app(TransferPrecheck::class),EnomTestManagement::enabled($binding),true);
    }
    private static function protocolEvidence(AccountBinding $binding,array $protocol): bool
    {
        if($binding->registrarKey!=='enom'||$binding->environment!==\Paymenter\Extensions\Servers\Domains\Data\Environment::Test&&!EnomLive::enabled($binding,'catalogue')){return false;}
        if($binding->environment===\Paymenter\Extensions\Servers\Domains\Data\Environment::Live&&!EnomLiveActivation::current($binding)){return false;}
        try {
            return \Paymenter\Extensions\Servers\Domains\Catalogue\Capabilities::routed() !== null
                && \Paymenter\Extensions\Servers\Domains\Registrars\Enom\RuntimeFactory::acceptsRegistrationProtocol($binding, $protocol);
        } catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
    }
}
