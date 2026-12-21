<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registrars\Enom;
use Paymenter\Extensions\Servers\Domains\Data\{AccountBinding, Action};
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\TestCatalogue;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance;
/** A lost Register or Renew reply is settled from Enom's order history, so staff need not ask Enom support for a found order.
 * Measured on the Enom TEST account on Nov 14, 2026: 135 orders back to Oct 12 (33 days) listed on stable pages, each with a
 * complete detail. 30 days keeps a margin. TEST deployments only; Live keeps its dated activation evidence. */
final class TestOrderHistory
{
    public const TIMEZONE = 'America/Los_Angeles', LAG = 60, RETENTION = 2592000;
    public static function acceptance(AccountBinding $binding, Action $action): ?HistoryAcceptance
    {
        if (!in_array($action, [Action::Register, Action::Renew], true) || !TestCatalogue::testDeployment($binding)) { return null; }
        return new HistoryAcceptance($binding, self::TIMEZONE, self::LAG, self::RETENTION, 'enom_'.($action === Action::Renew ? 'renewal' : 'registration').'_v1');
    }
}
