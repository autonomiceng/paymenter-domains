<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Operations\Reconciliation;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationEvent, Operations};
use Paymenter\Extensions\Servers\Domains\Registrars\{Contract\HistoryScan, Dispatch\Profiles};
use Paymenter\Extensions\Servers\Domains\Data\AttemptEvidence;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
/** A lost Enom reply whose reads ran out before an accepted history contract could finish its scan reads again, once per
 * contract revision. Reads only: it never sends, refunds or changes the sealed attempt. */
final class HistoryResumption
{
    public const REASON = 'history_contract_changed';
    /** Called under the operation's read locks before its read limit check. True when the read count was reset. */
    public static function apply(Operation $op, AttemptEvidence $attempt, \DateTimeImmutable $now): bool
    {
        if (($policy = self::policy($op, $attempt, $now)) === null) { return false; }
        Operations::apply($op, OperationEvent::Note, ['policy' => $policy]); return true;
    }
    public static function policy(Operation $op, AttemptEvidence $attempt, \DateTimeImmutable $now): ?array
    {
        $renew = $op->action === 'renew'; $policy = $op->policy ?? [];
        $polls = (int)($renew ? ($policy['renewal_polls'] ?? 0) : ($policy['reconciliation']['polls'] ?? 0));
        if (!in_array($op->action, ['register', 'renew'], true) || !Profiles::of($attempt->binding->registrarKey)?->replyNamesOrder
            || $polls < OperationReconciliation::POLL_LIMIT || !$attempt->replyLost() || $attempt->executionFacts !== null
            || ($renew ? RenewalAttempt::of($op)->readProof() !== null : $op->acquisitionAttempt()?->reconciliation() !== null) || !($attempt->historyAcceptance?->covers($attempt, $now) ?? false)) { return null; }
        $revision = HistoryScan::revision($attempt->historyAcceptance);
        if (($policy['history_resumption']['revision'] ?? null) === $revision) { return null; }
        $policy['history_resumption'] = ['revision' => $revision, 'reason' => self::REASON, 'at' => $now->format(DATE_ATOM), 'prior_polls' => $polls];
        if ($renew) { $policy['renewal_polls'] = 0; } else { $policy['reconciliation']['polls'] = 0; }
        return $policy;
    }
}
