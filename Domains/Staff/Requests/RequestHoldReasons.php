<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Admin\Actions\OperationActions;
use Paymenter\Extensions\Servers\Domains\Admin\Support\ListNote;
use Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryCosts;
use Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\{ContactProfileHold, ContactStepRetries};
use Paymenter\Extensions\Servers\Domains\Staff\Release\HeldRelease;
/** Local recovery guidance shared by the notice and its release button. No registrar reads or write authority. */
final class RequestHoldReasons
{
    public const ORDERS_FIRST='Turn Orders on for this registrar first.';
    /** The hold's destination and its prerequisite. */
    public static function for(Operation $op): array
    {
        $account=RequestReads::account($op)['account'];
        $staff=['step'=>'review the saved order'];
        $registrar=['link'=>'registrars','link_label'=>'Open account'];
        $orders=['link'=>'registrars','link_label'=>'Go to Orders switch'];
        $domain=['link'=>'domain'];
        $outcome=$domain+['step'=>'check the original result at the registrar','blocked'=>'Check the original registrar result before retrying.'];
        $connection=$registrar+['step'=>'check the registrar account connection'];
        $settings=$domain+['step'=>'check the domain settings'];
        $profile=ContactProfileHold::CODE===$op->safe_code?ContactProfileHold::releaseBlocked($op):null;
        $stop=HeldRelease::stopped($op,$account);
        $fix=match($stop??$op->safe_code){
            'staff_review_required'=>$account?->processing_enabled&&OperationActions::relevant('release',$op)?self::staffHold($op):$staff+['cause'=>''],
            'new_account_review_required'=>['blocked'=>NewAccountLimits::read()===null?NewAccountLimits::UNREADABLE:null],
            'pre_send_interrupted','renewal_term_refused','registry_details_unsupported','acquisition_definitely_unsent'=>OperationActions::relevant('release',$op)?$staff:$outcome,
            'processing','processing_off'=>$account?->processing_enabled?$staff:$orders,
            'funding','balance','registrar_balance_insufficient_or_unknown','registrar_balance_insufficient'=>['link'=>'registrars','link_label'=>'Go to balance','line'=>BalanceRetries::MESSAGE,'fallback'=>'The registrar balance is too low, so ask billing staff to add funds and release the hold.'],
            'awaiting_acceptance','write_disabled','write_acceptance_required','renewal_acceptance_required','late_renewal_paused','grace_capability_unaccepted'=>
                ['feature'=>true,'link'=>'registrars','link_label'=>'Go to System checks','line'=>'Ask the site administrator to enable this request type on the registrar account.'],
            'authority','renewal_authority_invalid','renewal_binding_changed','claim_authority_invalid','seal_authority_invalid',
            'configuration_unavailable','configuration_unverified','transfer_setup_review_required','enom_test_transfer_setup_required','enom_test_setup_required',
            'binding_mismatch','account_unavailable'=>$connection,
            'registrar_refused_account'=>$registrar+['line'=>'Check the registrar account and API key before releasing the hold.','fallback'=>'Ask domain staff to check the registrar account and API key before releasing the hold.'],
            'registrar_refused_funds'=>['link'=>'registrars','link_label'=>'Go to balance','line'=>'Check the registrar balance and add funds if needed before releasing the hold.','fallback'=>'Ask billing staff to check the registrar balance and add funds if needed before releasing the hold.'],
            'namesilo_account_guard'=>$connection+['cause'=>'We could not verify the NameSilo account'],
            'registration_authority_changed'=>$connection+['cause'=>'The registrar account changed during the request'],
            'contact_details_required','registration_correction_required','registration_evidence_required'=>$domain+['line'=>'Ask the customer to complete the missing details on the order page.'],
            ContactProfileHold::CODE=>['cause'=>'NameSilo did not confirm the contact that passed our checks']+match(true){
                in_array($profile,[ContactProfileHold::RETRY_UNANSWERED,ContactProfileHold::RETRIED_UNANSWERED],true)=>['blocked'=>$profile],
                $profile===null&&ContactProfileHold::unsent($op,retry:true)=>['step'=>'check the saved contact details'],
                default=>$registrar+['step'=>'check contact creation for this NameSilo account','blocked'=>$profile]},
            'invoice_unpaid','renewal_invoice_unpaid','balance_retry_funding_changed'=>['link'=>'invoice','line'=>'Check the invoice for missing payments or pending returns.','invoice_fallback'=>'Ask billing staff to check the invoice for missing payments or pending returns.'],
            'renewal_funding_or_authority'=>$settings+['cause'=>'The renewal settings changed'],
            'automatic_spend_paused','renewal_spend_paused','renewal_anchor_changed','balance_retry_authority_changed','balance_retry_setup_changed','nameservers_required'=>$settings,
            'cost','renewal_cost_unconfirmed','registrar_price_missing'=>$registrar+['line'=>'Ask domain staff to check the missing price with the registrar.','fallback'=>'Ask domain staff to check the missing price with the registrar before releasing the hold.'],
            'registrar_price_increased','renewal_cost_overrun'=>$domain+['line'=>'Check the spending limit on the domain because the registrar price exceeds it.'],
            'reads','registrar_read_failed','renewal_reads_unavailable','read_failed','read_exception','read_deadline','read_no_evidence','usd_balance_required','enom_test_transfer_usd_balance_required'=>['step'=>'check the registrar account'],
            'write_rate_limited','renewal_rate_limited','enom_test_call_cap','enom_test_transfer_call_cap','enom_test_management_call_cap','enom_test_renewal_call_cap'=>
                $registrar+['line'=>'Ask the site administrator '.(Labels::requestStatus($op)['reason']===Labels::NOT_SENT_TO_ENOM?'why the request wasn’t sent to Enom.':'to check why our request limit stopped this order.')],
            'owner','provider_membership_unconfirmed','domain_not_in_account'=>$registrar+['step'=>'verify the domain belongs to this registrar account'],
            'provider_auto_renew_unconfirmed','renewal_state_unconfirmed','state','target_changed'=>$domain+['step'=>'check the domain at the registrar'],
            'name_unavailable','premium_name'=>$domain,
            'order_not_supported','term','renewal_restore_refused'=>$domain+['line'=>'Review cancellation on the domain page because this order is unsupported.','blocked'=>'Cancel this unsupported order on the domain page.'],
            'prior_attempt','reconciliation_required','renewal_prior_outcome_unresolved','management_unconfirmed','renewal_confirmation_required','renewal_definitely_unsent','management_definitely_unsent'=>$outcome,
            default=>$domain+['step'=>'check the request history on the domain page','blocked'=>'Review the request history on the domain page before retrying.'],
        };
        if (ComplimentaryCosts::awaitingApproval($op)) { $fix=$domain+['blocked'=>'Registrar cost needs approval on the domain page.']; }
        // A contact retry still ahead also waits only for Orders; staff Release keeps its own refusal.
        if ((!isset($fix['blocked']) || $fix['blocked']===$profile) && $account && $op->state==='held' && ContactStepRetries::waitsForOrders($op,(bool)$account->processing_enabled)) {
            $fix=$orders+['blocked'=>$fix['blocked']??self::ORDERS_FIRST];
        }
        if (isset($fix['feature']) && $account) {
            $feature=match($op->action){'register'=>'registration','transfer'=>'transfer','renew'=>'renewal',default=>'management'};
            $test=$account->environment==='test';
            $key=$op->registrar_key==='namesilo'?'domains.namesilo_'.($test?'test':'live').'.'.$feature:'domains.'.($test?'enom_writes':'enom_live').'.'.$feature;
            if(config($key,$op->registrar_key==='namesilo'&&$test)!==true){
                $fix['blocked']='Ask the site administrator to enable this request type on the site.';
            } elseif (!isset($fix['blocked']) && $op->safe_code==='write_disabled' && $feature==='registration'
                && $op->registrar_key==='namesilo' && $account->environment==='live' && Accounts::nameSiloLiveContactCreationDisabled($feature)) {
                $fix['link']=$fix['link_label']=null;
                $fix['blocked']='Ask the site administrator to turn on Management in the NameSilo Live site configuration.';
            }
            $fix['line']=$fix['blocked']??$fix['line'];
        }
        return $fix+['link'=>null,'link_label'=>null,'blocked'=>null,'cause'=>$stop===null?null:ListNote::clause(Labels::reason($stop))];
    }
    /** Who held it, when the history kept the name, and the control that queues it. The worker still checks before it sends. */
    private static function staffHold(Operation $op): array
    {
        $by=Labels::staffHold($op);
        return ['line'=>($by===null?'':$by.'. ').'Release hold to queue it.','fallback'=>($by===null?'Ask':$by.', so ask').' domain staff to release the hold.'];
    }
    public static function notice(array $recovery,?string $reason,bool $handoff): array
    {
        if (!isset($recovery['step'])) { return ['title'=>$recovery['line']??null,'invoice_fallback'=>$recovery['invoice_fallback']??null,'fallback'=>$handoff?($recovery['fallback']??null):null]; }
        $cause=$recovery['cause']??ListNote::clause($reason);
        $prefix=$cause?$cause.', so ':''; $step=$recovery['step'];
        return ['title'=>ucfirst($prefix.$step).'.','fallback'=>$handoff?ucfirst($prefix.'ask domain staff to '.$step).' before releasing the hold.':null];
    }
    public static function releaseBlocked(Operation $op): ?string
    {return $op->state==='held'?self::for($op)['blocked']:null;}
}
