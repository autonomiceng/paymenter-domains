<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding,Environment};
use Paymenter\Extensions\Servers\Domains\Registrars\NameSilo\{ActivationEvidence,TestRuntime};
/** What the site composes for a NameSilo account, and whether the account may use it. No provider sends or identity claims. */
final class NameSiloFeatureSettings
{
    public static function enabled(AccountBinding $b,string $feature): bool
    {
        return AccountPageReads::get(__METHOD__, $b->fingerprint.':'.$feature,
            fn () => $b->environment===Environment::Test?TestRuntime::enabled($b,$feature):(new ActivationEvidence)->enabled($b,$feature));
    }
    public static function accepted(AccountBinding $b,string $feature): bool
    {return self::enabled($b,$feature)&&($b->environment===Environment::Test||EnomLiveActivation::accepts($b,$feature));}
}
