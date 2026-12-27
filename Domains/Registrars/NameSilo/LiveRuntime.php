<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{AccountBindings, LiveActivation};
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
        $bindings=app(AccountBindings::class);
        $revision=$bindings->credentialRevision($binding);$deployment=self::deployment($binding);
        $evidence=new ActivationEvidence;$activation=new LiveActivation($evidence);
        $current=static function(AccountBinding $b,?string $feature=null)use($binding,$bindings,$revision,$deployment,$evidence,$activation):bool {
            try {
                $binding->requireMatch($b);$bindings->requireCredentialRevision($b,$revision);
                if(!$evidence->enabled($b,$feature??'catalogue')||$deployment!==self::deployment($b)){return false;}
                // Every feature needs the approval, read after the credential revision, and a transfer its own gate, so one withdrawn during the check still stops the send.
                return $activation->accepts($b,(string)$feature);
            }catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
        };
        $requireRuntime=static function(bool $write)use($binding,$deployment,$current):void {
            if(!self::enabled($binding)||$deployment!==self::deployment($binding)){throw new \DomainException('Live NameSilo runtime changed.');}
            if($write&&!$current($binding)){throw new \DomainException('Live NameSilo acceptance unavailable.');}
        };
        $acceptsSend=static fn(string $feature,string $command):bool=>match($feature){
            'registration','registration_contact'=>$current($binding,'registration'),
            'transfer','transfer_contact'=>$current($binding,'transfer'),
            'management'=>$command!=='contactAdd'||$current($binding,'management'),
            default=>true,
        };
        return static function(AccountBinding $requested)use($binding,$bindings,$revision,$evidence,$activation,$requireRuntime,$current,$acceptsSend):array {
            $binding->requireMatch($requested);$bindings->requireCredentialRevision($binding,$revision);$requireRuntime(false);
            $registers=$evidence->enabled($binding,'registration')&&$activation->current($binding);
            return WriteRuntime::ports($binding,$bindings,$revision,$registers,$requireRuntime,$current,$acceptsSend,static fn(AccountBinding $b):bool=>$current($b,'management'));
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
