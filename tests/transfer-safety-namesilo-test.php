<?php
// NameSilo transfer safety: statuses that need action and refusal evidence; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
$fixtureTransferRegistrars = ['namesilo'];
require __DIR__.'/Support/transfer-completion-namesilo-fixture.php';
require_once __DIR__.'/Support/fixture-cases.php';
$cases = [];
// Synthetic NameSilo transfer evidence
$cases['statuses'] = static function () use (&$submitted, &$prepare, &$binding, &$restore, &$clock, &$observe, &$state, &$statuses, &$status, &$op, &$rejected, &$r, &$reconcile, &$refunds, &$nativeBeforeReplay, &$calls, &$engine): void {
    $submitted = $prepare('held-status');
    \Paymenter\Extensions\Servers\Domains\Registrars\Accounts\HistoryAcceptances::save(
        new \Paymenter\Extensions\Servers\Domains\Registrars\Contract\HistoryAcceptance($binding, 'America/Los_Angeles', 0, 8 * 86400, 'namesilo_transfer_v1')
    );
    $restore = nativeRegistrarCheckpoint($clock, $observe, $state);
    $statuses = ['Domain is Locked', 'Transfer Rejected'];
    foreach ($statuses as $status) {
        $restore();
        $op = $submitted->fresh();
        $rejected = $status === 'Transfer Rejected';
        $observe->status = $status;
        $observe->fault = 'reject';
        $r = $reconcile->run($op->id);
        same($rejected?'uncertain':'pending',$r->state,'Needs-action is distinct from unproved final rejection');
        same($rejected?'reconciliation_required':'transfer_needs_action',$r->safe_code,'Safe staff outcome retained'); expect($r->policy['reconciliation']['staff_alert'],'Staff alert retained');
        same(null,$r->acquisitionTerminalProof() ?: null,'A status alone never proves transfer finality');
        same(null,$refunds->creditRejected($r->id),'Unproved finality never grants credit');
        expect(\Paymenter\Extensions\Servers\Domains\Holding\Identity\DomainReservations::held($r->domain->domain), 'The original order still holds the name');
        same(null,MoneyFacts::returnOf($r->fresh()),'Sent outcomes never credit'); same($r->domain->domain,$r->domain->fresh()->reservation_name,'Reservation retained');
        $nativeBeforeReplay = nativeFinancialSnapshot($r);
        $calls=$state->calls; $engine->execute($r->id); same($calls,$state->calls,'Sent needs-action never replays');
        same($nativeBeforeReplay, nativeFinancialSnapshot($r), 'Replay preserves native/financial state');
        if (!$rejected) {
            $clock->instant=$clock->now()->modify('+12 hours'); $observe->status='unknown'; $r=$reconcile->run($r->id); same('transfer_status_unavailable',$r->policy['reconciliation']['reason'],'Unknown read surfaces a check failure');
            same(null,$r->completed_at,'Needs-action remains nonterminal'); $observe->fault=''; $observe->status='Transfer Completed';
            $clock->instant=$clock->now()->modify('+12 hours'); same('succeeded',$reconcile->run($r->id)->state,'Held transfer can complete through fresh read-only proof');
        }
    }
    echo "NameSilo transfer status safety passed\n";
};
// Native NameSilo transfer safety
$cases['refusals'] = static function () use (&$unresolved): void {
    $unresolved([
        'retention', 'baseline', 'nullexpiry', 'pending', 'expiration', 'badexpiry',
        'reversed', 'race', 'needsowned', 'needscharge', 'sealedprivacy', 'rejectowned', 'rejectcharge', 'unknown',
    ]);
    echo "NameSilo transfer refusal evidence passed\n";
};
nativeFixtureCases($cases, compact('clock', 'state', 'observe', 'claims', 'reconcile', 'readBindings', 'registry', 'rdap'));
$nativeSuccessful = true;
