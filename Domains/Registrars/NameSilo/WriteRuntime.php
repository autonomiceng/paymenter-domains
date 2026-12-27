<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Action,Query};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\RuntimeComposition;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationClaims;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings,WriteAcceptance,WriteFeatures};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{ProfileContactOperations,RegistrationProfiles};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferPrecheck;
/** Assembles every NameSilo port that sends, for TestRuntime and LiveRuntime. They own the checks; a port added here reaches both. */
final class WriteRuntime
{
    /** `$registers` is the environment's own answer to whether the account may take registrations as the ports are built.
     * `$requireRuntime(bool $write)` throws the environment's own refusal before each send reads the key.
     * `$current(AccountBinding, ?string $feature)` says whether the account may still use a feature.
     * Live alone passes `$acceptsSend`, asked as a reserved write leaves, and `$manages`, asked before a domain change. */
    public static function ports(AccountBinding $binding,AccountBindings $bindings,string $revision,bool $registers,\Closure $requireRuntime,\Closure $current,
        ?\Closure $acceptsSend=null,?\Closure $manages=null): array
    {
        $clock=app(Clock::class);$accounts=new Accounts($binding);
        $credentials=static function(bool $write)use($binding,$bindings,$revision,$requireRuntime):array {
            OperationClaims::outside();$requireRuntime($write);
            if($write){$bindings->requireProcessing($binding);}
            return $bindings->offerCredentials($binding,$revision);
        };
        $transport=new AdmittedTransport($binding,$credentials,$acceptsSend);$exchange=$transport->exchange();
        // The order's contact is created inside the purchase's registration or transfer scope, so it needs its own send grant.
        $profileTransport=new AdmittedTransport($binding,$credentials,$acceptsSend);
        $profiles=new RegistrationProfiles($binding,
            new ProfileContactOperations($binding,new OperationClaims($bindings,$clock),$clock,$profileTransport->reservation,$profileTransport->exchange()));
        $features=new WriteFeatures(registration:$registers,transfer:$accounts->featureAccepted('transfer'),
            renewal:$accounts->featureAccepted('renewal'),management:$accounts->featureAccepted('management'));
        $accepted=new WriteAcceptance($binding,true,true,25,$profiles,
            static fn(AccountBinding $b,bool $lock=false,?Query $query=null):bool=>$current($b,match($query?->action){
                null=>null,Action::Register=>'registration',Action::Transfer=>'transfer',Action::Renew=>'renewal',
            }));
        $renewal=new RenewalAcceptance($binding,true,true,25,localCheck:static fn(AccountBinding $b):bool=>$current($b,'renewal'));
        $registration=new Registration($binding,$profiles,$exchange);$registration->useReservation($transport->reservation);
        $transfer=new Transfer($binding,$profiles,$exchange);$transfer->useReservation($transport->reservation);
        $management=new Management($binding,$exchange);$management->useReservation($transport->reservation);
        $ports=RuntimeComposition::make($binding,$bindings,$clock,$features,$accepted,$renewal,app(TransferPrecheck::class),
            $registration,$transfer,$exchange,$management,$features->management,$profiles,
            observationReader:new ObservationReader($binding,$exchange,records:true),managementAcceptanceCheck:$manages);
        $ports['renewal_writer']->useReservation($transport->reservation);
        return $ports;
    }
}
