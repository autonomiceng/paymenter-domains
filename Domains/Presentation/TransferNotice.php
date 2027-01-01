<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Presentation;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\SavedReconciliation;
use Paymenter\Extensions\Servers\Domains\Transfer\Execution\TransferPolling;
/** Customer-safe reason and next step, shared with staff. Staff controls are added by the staff projection. */
final class TransferNotice
{
    // Shown on the auth code page while the code can still be changed, and flashed after a save.
    public const CODE_SAVED='Auth code saved.';
    /** The saved auth code line for an owned domain's transfer facts, or null before a code is saved. */
    public static function saved(array $transfer): ?string
    {
        if (!($transfer['received'] ?? false)) { return null; }
        return ($transfer['open'] ?? false) && !($transfer['paid'] ?? false) ? 'Auth code saved. The transfer starts after the invoice is paid.' : self::CODE_SAVED;
    }
    /** The transfer page's line once its auth code can't change. The old registrar asks the owner only after the new one has the transfer under way. */
    public static function sent(array $transfer): ?string
    {
        $notice=$transfer['notice']??null;
        if (($notice['body']??'')!=='') { return $notice['title'].' '.$notice['body']; }
        if ($notice===null&&$transfer['phase']!=='pending') { return null; }
        return self::title('transfer_pending').match($notice['approval']??null) {
            true=>' If your current registrar emails the domain owner to approve the transfer, follow the link in the email.',
            false=>' We’re checking it with the registrar.', null=>''};
    }
    public static function title(?string $reason): string
    {
        return match($reason){
            'transfer_pending','transfer_read_deferred'=>'Transfer pending.',
            'transfer_needs_action'=>'Old registrar needs an update.',
            'transfer_deadline_passed'=>'Transfer not finished.',
            'transfer_authority_changed'=>'Transfer details changed.',
            'transfer_charge_unexpected'=>'Transfer payment needs a check.',
            'transfer_status_unavailable'=>'Transfer status could not be checked.',
            'transfer_completion_unconfirmed'=>'Transfer completion needs a check.',
            default=>'Transfer needs a check.'};
    }
    private static function deadline(Operation $op, int $now): array
    {
        $title = self::title('transfer_deadline_passed');
        return TransferPolling::followupScheduled($op, $now)
            ? ['title'=>$title,'body'=>'We’re checking it with the registrar.','tone'=>'warning','contact'=>false]
            : ['title'=>$title,'body'=>'Contact support. We’ll check the transfer status.','tone'=>'warning'];
    }

    public static function for(Operation $op,int $now): ?array
    {
        if(!TransferPolling::applies($op)){return null;}
        $reason=SavedReconciliation::reason($op);
        if($reason==='transfer_rejection_unreconciled'){
            return ['title'=>'Registrar rejected the transfer.','body'=>'Final result and fee need a check. Contact support. Don’t start another transfer.','tone'=>'warning'];
        }
        if($reason==='transfer_deadline_passed'||TransferPolling::retryingFailedRead($op, $now)){
            if (SavedReconciliation::transferStatus($op) === 'needs_action') {
                $privacy = SavedReconciliation::privacyBlocked($op) ? ' Turn off WHOIS privacy there.' : '';
                return ['title'=>self::title('transfer_deadline_passed'),'body'=>'Check approval, the domain lock and auth code at your old registrar.'.$privacy,
                    'tone'=>'warning','contact'=>false];
            }
            return self::deadline($op, $now);
        }
        if(TransferPolling::expected($op)&&SavedReconciliation::transferStatus($op)==='needs_action'){
            $privacy=SavedReconciliation::privacyBlocked($op)?' Turn off WHOIS privacy there.':'';
            return ['title'=>self::title('transfer_needs_action'),'body'=>'Check approval, the domain lock and auth code at your old registrar.'.$privacy,'tone'=>'warning'];
        }
        if(SavedReconciliation::alertsStaff($op)&&!TransferPolling::expected($op)){
            return ['title'=>self::title($reason),'body'=>'Contact support to check this transfer. Don’t start another transfer.','tone'=>'warning'];
        }
        if(TransferPolling::expired($op,$now)&&!SavedReconciliation::finalCheckDone($op)){
            return self::deadline($op, $now);
        }
        if($reason==='transfer_read_deferred'||TransferPolling::expected($op)){
            return ['title'=>self::title('transfer_pending'),'body'=>'','tone'=>'info','approval'=>TransferPolling::expected($op)];
        }
        return null;
    }
}
