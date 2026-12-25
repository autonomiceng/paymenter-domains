<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Staff can read a transfer once its automatic window has closed.
declare(strict_types=1);
require __DIR__.'/Support/transfer-completion-namesilo-fixture.php';
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestOffers;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
// Workers missed the entire automatic window, including the final check.
require_once __DIR__.'/Support/staff-panel.php';
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperations;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\OperationReconciliation;
app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class, $clock);
app()->instance(OperationReconciliation::class, $reconcile);
$op = $prepare('missed-final-check');
$staff = staffUser(['admin.domains.view', 'admin.domains.operations.resume_reads']);
Illuminate\Support\Facades\Auth::setUser($staff);
$clock->instant = new DateTimeImmutable('@'.TransferPolling::cutoff($op));
$r = $reconcile->run($op->id);
same([], $observe->calls, 'Restart at cutoff cannot backfill a missed final check');
same([false, true], [RequestOffers::relevant('recheck', $r), RequestOffers::relevant('resume_reads', $r)],
    'Staff can request an audited read after the automatic window expires');
$ticket = StaffOperationReview::ticket($staff->id, $r->domain_id, $r->id, 'resume_reads', StaffOperationReview::stamp($r, $r->domain), $clock);
(new StaffOperations($clock))->run($staff, $r->domain_id, $r->id, 'resume_reads', $ticket, 'Review overdue transfer');
$resumed = $r->fresh();
same([true, null, TransferPolling::schedule($resumed, $clock->now()->getTimestamp())['next_read_at']],
    [TransferPolling::applies($resumed), $resumed->policy['status_check']['next_at'] ?? null, \Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\RegistrarCheck::nextAt($resumed)],
    'A staff resume of a watched transfer keeps one next read time, its read schedule');
$observe->status = 'Pending at Registry';
$observe->fault = 'reject';
$r = $reconcile->run($r->id);
expect(in_array('checkTransferStatus', $observe->calls, true), 'The authorized read reaches the registrar');
same('resume_reads', $r->policy['staff_actions'][0]['action'], 'The staff action was recorded');
same(1, count($r->policy['reconciliation_resumptions']), 'The staff read consumes one resumption');
same(null, TransferPolling::schedule($r, $clock->now()->getTimestamp())['next_read_at'], 'Manual recovery leaves the automatic window closed');
echo "Staff can resume reads after the automatic window.\n";$nativeSuccessful=true;
