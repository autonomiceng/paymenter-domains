<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Accounts;
/** Closed diagnostics only; never attach a provider exception or response. */
final class IdentityRefused extends \DomainException
{
    public const CREDENTIALS_REFUSED='identity_credentials_refused';
    public const UNAVAILABLE='identity_unavailable';
    public const ENVIRONMENT_REFUSED='identity_environment_refused';
    public const ACCOUNT_CHANGED='identity_account_changed';
    public const NAMESILO_UNAVAILABLE='namesilo_identity_unavailable';
    public function __construct(public readonly string $reason)
    {
        if (!in_array($reason, [self::CREDENTIALS_REFUSED, self::UNAVAILABLE, self::ENVIRONMENT_REFUSED,
            self::ACCOUNT_CHANGED, self::NAMESILO_UNAVAILABLE], true)) { throw new \LogicException('Invalid identity refusal.'); }
        parent::__construct($reason);
    }
}
