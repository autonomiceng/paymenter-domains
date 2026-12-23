<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Dispatch;

use Paymenter\Extensions\Servers\Domains\Registrars\Contract\RegistrarProfile;
use Paymenter\Extensions\Servers\Domains\Registrars\{Enom, NameSilo};

final class Profiles
{
    /** Bounds and display fallbacks for a missing key. They never authorize an operation. */
    public const MAX_NAMESERVERS = NameSilo\Api\PurchaseMapping::MAX_NAMESERVERS;
    public const FALLBACK_HOSTS = NameSilo\Dns::DEFAULT_NAMESERVERS;
    public const FALLBACK_SOURCE = NameSilo\Profile::SOURCE;

    public static function of(?string $key): ?RegistrarProfile
    {
        static $profiles;
        $profiles ??= ['enom' => Enom\Profile::facts(), 'namesilo' => NameSilo\Profile::facts()];
        return $profiles[$key] ?? null;
    }
}
