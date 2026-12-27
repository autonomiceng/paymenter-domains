<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\NameSilo;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
/** Built-in OTE composition. Construction is local; every physical send rechecks the saved revision. */
final class TestRuntime
{
    public static function enabled(AccountBinding $binding,?string $feature=null): bool
    {
        try {
            ActivationEvidence::testAccount($binding);
            return $feature===null||in_array($feature,['registration','transfer','renewal','management'],true);
        }catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
    }
    public static function factory(AccountBinding $binding): \Closure
    {
        if(!self::enabled($binding)){throw new \DomainException('TEST NameSilo runtime unavailable.');}
        $bindings=app(AccountBindings::class);$revision=$bindings->credentialRevision($binding);
        $current=static function(AccountBinding $b,?string $feature=null)use($binding,$bindings,$revision):bool {
            try {$binding->requireMatch($b);$bindings->requireCredentialRevision($binding,$revision);return self::enabled($b,$feature);}
            catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
        };
        $requireRuntime=static function()use($binding):void {
            if(!self::enabled($binding)){throw new \DomainException('TEST NameSilo runtime unavailable.');}
        };
        return static function(AccountBinding $requested)use($binding,$bindings,$revision,$requireRuntime,$current):array {
            $binding->requireMatch($requested);$bindings->requireCredentialRevision($binding,$revision);
            return WriteRuntime::ports($binding,$bindings,$revision,self::enabled($binding,'registration'),$requireRuntime,$current);
        };
    }
    public static function reader(AccountBinding $binding,Clock $clock): \Closure
    {
        $bindings=app(AccountBindings::class);
        return $bindings->nameSiloRuntimeReaderFactory($binding,$clock,static function(AccountBinding $b,string $revision)use($bindings):bool {
            try{$bindings->requireCredentialRevision($b,$revision);return self::enabled($b);}catch(\PDOException $error){throw $error;}catch(\Exception){return false;}
        });
    }
}
