<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom\Accounts;
use Paymenter\Extensions\Servers\Domains\Data\AccountBinding;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalAcceptance;
/** Renewal sends at Enom. Catalogue renewal-safe acceptance remains mandatory. */
final class EnomTestRenewal
{
    public static function enabled(AccountBinding $b): bool { return (new Accounts($b))->purchaseEnabled('renewal'); }
    public static function accepted(AccountBinding $b): bool { return (new Accounts($b))->purchaseAccepted('renewal'); }
    public static function acceptance(AccountBinding $b): RenewalAcceptance
    { return new RenewalAcceptance($b,true,true,\Paymenter\Extensions\Servers\Domains\Jobs\RunOperation::REQUEST_SECONDS,localCheck:static fn(AccountBinding $current):bool=>$b->matches($current)&&self::accepted($current)); }
}
