<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Action,Query};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimeComposition;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, LiveActivation, NameSiloFeatureSettings, WriteAcceptance, WriteFeatures,
};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{ProfileContactOperations, RegistrationProfiles};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
/** Installed Live assembly. Local construction grants no activation or processing authority. */
final class LiveRuntime
{
    public static function enabled(AccountBinding $binding): bool
    {
        try {
            $evidence=new ActivationEvidence;
            if(!$evidence->enabled($binding,'catalogue')){return false;}
            $evidence->receiptContext($binding);
            return true;
        }catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
    }
    private static function deployment(AccountBinding $binding): array
    {return (new ActivationEvidence)->receiptContext($binding);}
    public static function factory(AccountBinding $binding): \Closure
    {
        if(!self::enabled($binding)){throw new \DomainException('Live NameSilo runtime unavailable.');}
        $bindings=app(AccountBindings::class);$clock=app(Clock::class);
        $revision=$bindings->credentialRevision($binding);$deployment=self::deployment($binding);$settings=NameSiloFeatureSettings::stamp($binding);
        $evidence=new ActivationEvidence;$activation=new LiveActivation($evidence);
        $registrationAccepted=$activation->registrationAccepted($binding);
        return static function(AccountBinding $requested)use($binding,$bindings,$clock,$revision,$deployment,$settings,$evidence,$activation,$registrationAccepted):array {
            $binding->requireMatch($requested);$bindings->requireCredentialRevision($binding,$revision);
            if(!self::enabled($binding)||$deployment!==self::deployment($binding)||$settings!==NameSiloFeatureSettings::stamp($binding)){
                throw new \DomainException('Live NameSilo runtime changed.');
            }
            $current=static function(AccountBinding $b,?string $feature=null)use($binding,$bindings,$revision,$deployment,$settings,$evidence,$activation,$registrationAccepted):bool {
                try {
                    $binding->requireMatch($b);$bindings->requireCredentialRevision($b,$revision);
                    if(!$evidence->enabled($b,$feature??'catalogue')||$settings!==NameSiloFeatureSettings::stamp($b)){return false;}
                    // Read the choices after verifying the retained deployment and credential revision.
                    $registration=$activation->registrationChoice($b,$deployment);
                    return $registration===$registrationAccepted&&match($feature){
                        null=>true,
                        'registration'=>$registration,
                        default=>NameSiloFeatureSettings::stored($b,$feature),
                    };
                }catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
            };
            $credentials=static function(bool $write)use($binding,$bindings,$revision,$deployment,$current):array {
                OperationClaims::outside();
                if(!self::enabled($binding)||$deployment!==self::deployment($binding)){throw new \DomainException('Live NameSilo runtime changed.');}
                if($write){
                    if(!$current($binding)){throw new \DomainException('Live NameSilo acceptance unavailable.');}
                    $bindings->requireProcessing($binding);
                }
                return $bindings->offerCredentials($binding,$revision);
            };
            $acceptsSend=static fn(string $feature,string $command):bool=>match($feature){
                'registration','registration_contact'=>$current($binding,'registration'),
                'transfer','transfer_contact'=>$current($binding,'transfer'),
                'management'=>$command!=='contactAdd'||$current($binding,'management'),
                default=>true,
            };
            $transport=new AdmittedTransport($binding,$credentials,$acceptsSend);
            $exchange=$transport->exchange();
            $profileTransport=new AdmittedTransport($binding,$credentials,$acceptsSend);
            $profiles=new RegistrationProfiles($binding,
                new ProfileContactOperations($binding,new OperationClaims($bindings,$clock),$clock,$profileTransport->reservation,$profileTransport->exchange()));
            $features=new WriteFeatures(registration:$evidence->enabled($binding,'registration')&&$registrationAccepted,
                transfer:NameSiloFeatureSettings::accepted($binding,'transfer'),renewal:NameSiloFeatureSettings::accepted($binding,'renewal'),
                management:NameSiloFeatureSettings::accepted($binding,'management'));
            $check=static fn(AccountBinding $b,bool $lock=false,?Query $query=null):bool=>$current($b,match($query?->action){
                null=>null,Action::Register=>'registration',Action::Transfer=>'transfer',Action::Renew=>'renewal',
            });
            $accepted=new WriteAcceptance($binding,true,true,25,$profiles,$check);
            $renewal=new RenewalAcceptance($binding,true,true,25,localCheck:static fn($b)=>$current($b,'renewal'));
            $registration=new Registration($binding,$profiles,$exchange);$registration->useReservation($transport->reservation);
            $transfer=new Transfer($binding,$profiles,$exchange);$transfer->useReservation($transport->reservation);
            $management=new Management($binding,$exchange,DsRegistryPolicy::DEPLOYMENT_FACTS,$clock);$management->useReservation($transport->reservation);
            $ports=RuntimeComposition::make($binding,$bindings,$clock,$features,$accepted,$renewal,app(TransferPrecheck::class),
                $registration,$transfer,$exchange,$management,$features->management,$profiles,
                observationReader:new ObservationReader($binding,$exchange,records:true),
                managementAcceptanceCheck:static fn($b)=>$current($b,'management'));
            $ports['renewal_writer']->useReservation($transport->reservation);
            return $ports;
        };
    }
    /** Read-only recovery stays available with Orders paused or a withdrawn write receipt. */
    public static function reader(AccountBinding $binding,Clock $clock): \Closure
    {
        if(!self::enabled($binding)){throw new \DomainException('Live NameSilo reader unavailable.');}
        $bindings=app(AccountBindings::class);$deployment=self::deployment($binding);
        return $bindings->nameSiloRuntimeReaderFactory($binding,$clock,static function(AccountBinding $b,string $revision)use($binding,$bindings,$deployment):bool {
            try {
                $binding->requireMatch($b);$bindings->requireCredentialRevision($b,$revision);
                return self::enabled($b)&&$deployment===self::deployment($b);
            }catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
        });
    }
}
