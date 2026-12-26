<?php
// MIT, Copyright (c) 2026 Autonomic Engineering. Render the real owner DTO/partial and staff projection.
declare(strict_types=1);
require __DIR__.'/Support/transfer-completion-namesilo-fixture.php';
require __DIR__.'/Support/owner-pages.php';
use Paymenter\Extensions\Servers\Domains\Staff\Requests\TransferChecks;
$op=$prepare('shared-message');app()->instance(\Paymenter\Extensions\Servers\Domains\Contracts\Clock::class,$clock);
foreach([
    ['pending','reconciliation_required','transfer_pending','pending','keep checking'],
    ['pending','transfer_needs_action','transfer_needs_action','needs_action','old registrar'],
    ['pending','reconciliation_required','transfer_deadline_passed','pending','support'],
] as [$stateName,$safe,$reason,$status,$words]){
    if ($reason === 'transfer_deadline_passed') {
        $clock->instant = new DateTimeImmutable('@'.Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling::deadline($op));
    }
    $now=$clock->now()->getTimestamp();
    $times=$reason!=='transfer_deadline_passed'?['read_at'=>$now-600,'next_at'=>$now+3600]:[];
    $op->update(['state'=>$stateName,'safe_code'=>$safe,'policy'=>[...$op->policy,'reconciliation'=>[...$times,'reason'=>$reason,'transfer_status'=>$status,'staff_alert'=>$reason!=='transfer_pending','final_check'=>$reason==='transfer_deadline_passed'?'done':null]]]);
    if ($times) { $op->update(['policy'=>\Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferFollowup::record($op,$op->policy,$times['read_at'],$status)]); }
    $dto=$owners->present($op->domain->fresh(),false);
    $html=view('domains::management.transfer-code',['domain'=>$dto,'keys'=>[]])->render();
    $text=html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8');
    expect(str_contains(strtolower($text),$words),'Customer receives the actual transfer reason and next step: '.$reason);
    if ($status==='needs_action') {
        same(TransferChecks::OLD_REGISTRAR_FIX,TransferChecks::transferChecks($op)['customer_action'],'Staff send the general checklist to the customer');
        expect(!str_contains($text,'WHOIS privacy'),'A needs-action outcome without a specific cause keeps the general checklist');
    }
    $checks=TransferChecks::transferChecks($op);
    if ($times) { same(array_values($times),[$checks['last_at'],$checks['next_at']],'The read and retry are independent of the transfer notice: '.$reason); }
    else { expect($checks['next_reason']!==null && $checks['next_at']===null,'An overdue transfer gives the reason checks stopped'); }
    if($reason==='transfer_deadline_passed'){expect(!str_contains($text,'don’t need to do anything')&&!str_contains($text,'nothing you need to do'),'Expired transfer never tells its owner no action is needed');}
}
$op->update(['state'=>'uncertain','safe_code'=>'reconciliation_required','policy'=>[...$op->policy,'reconciliation'=>['reason'=>'transfer_rejection_unreconciled','transfer_status'=>'rejected','staff_alert'=>true]]]);
$dto=$owners->present($op->domain->fresh(),false);
same(['tone'=>'warn','text'=>'Registrar rejected the transfer. Final result and fee need a check. Contact support. Don’t start another transfer.','action'=>\Paymenter\Extensions\Servers\Domains\Presentation\Missing::ticket('/tickets/create')],
    \Paymenter\Extensions\Servers\Domains\Presentation\DomainPage::notice($dto,'/tickets/create'),'The main domain page asks for support while a rejected transfer needs finality and fee review');
echo "Transfer checks and customer steps agree on the transfer condition.\n";$nativeSuccessful=true;
