<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\NewAccountLimits;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\Accounts;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\RequestReads;
use Paymenter\Extensions\Servers\Domains\Services\{BalanceRetries,ComplimentaryCosts,ContactProfileHold,ContactStepRetries};
/** Local recovery guidance shared by the notice and its release button. No registrar reads or write authority. */
final class RequestHoldReasons
{
    public const ORDERS_FIRST='Turn Orders on for this registrar first.';
    /** The hold's destination and its prerequisite. Only a release step needs a handoff. */
    public static function for(Operation $op): array
    {
        $account=RequestReads::account($op)['account'];
        $staff=[null,null,'review the saved order'];
        $orders=$account?->processing_enabled?$staff:['registrars','Go to Orders switch'];
        $outcome=['domain',null,'check the original result at the registrar',null,'Check the original registrar result before retrying.'];
        $profile=ContactProfileHold::CODE===$op->safe_code?ContactProfileHold::releaseBlocked($op):null;
        $fix=match($op->safe_code){
            'staff_review_required'=>$staff,
            'new_account_review_required'=>[null,null,null,null,NewAccountLimits::read()===null?NewAccountLimits::UNREADABLE:null],
            'pre_send_interrupted','renewal_term_refused','registry_details_unsupported','acquisition_definitely_unsent'=>OperationActions::relevant('release',$op)?$staff:$outcome,
            'processing','processing_off'=>$orders,
            'funding','balance','registrar_balance_insufficient_or_unknown','registrar_balance_insufficient'=>['registrars','Go to balance',null,BalanceRetries::MESSAGE],
            'awaiting_acceptance','write_disabled','write_acceptance_required','renewal_acceptance_required','late_renewal_paused','grace_capability_unaccepted'=>
                ['registrars','Go to System checks',null,'Ask the site administrator to enable this request type on the registrar account.'],
            'authority','renewal_authority_invalid','renewal_binding_changed','claim_authority_invalid','seal_authority_invalid','registration_authority_changed',
            'configuration_unavailable','configuration_unverified','transfer_setup_review_required','enom_test_transfer_setup_required','enom_test_setup_required',
            'namesilo_account_guard','binding_mismatch','account_unavailable'=>['registrars','Open account','check the registrar account connection'],
            'contact_details_required','registration_correction_required','registration_evidence_required'=>['domain',null,null,'Ask the customer to complete the missing details on the order page.'],
            ContactProfileHold::CODE=>$profile===null&&ContactProfileHold::unsent($op,retry:true)?[null,null,'check the saved contact details']:['registrars','Open account','check contact creation for this NameSilo account',null,$profile],
            'invoice_unpaid','renewal_invoice_unpaid','balance_retry_funding_changed'=>['invoice',null,null,'Check the invoice for missing payments or pending returns.'],
            'renewal_funding_or_authority','automatic_spend_paused','renewal_spend_paused','renewal_anchor_changed','balance_retry_authority_changed','balance_retry_setup_changed','nameservers_required'=>['domain',null,'check the domain settings'],
            'cost','renewal_cost_unconfirmed','registrar_price_missing'=>['registrars','Open account',null,'Check the registrar account for the missing price.'],
            'registrar_price_increased','renewal_cost_overrun'=>['domain',null,null,'Check the spending limit on the domain because the registrar price increased.'],
            'reads','registrar_read_failed','renewal_reads_unavailable','read_failed','read_exception','read_deadline','read_no_evidence','usd_balance_required','enom_test_transfer_usd_balance_required'=>[null,null,'check the registrar account'],
            'write_rate_limited','renewal_rate_limited','enom_test_call_cap','enom_test_transfer_call_cap','enom_test_management_call_cap','enom_test_renewal_call_cap'=>
                ['registrars','Open account',null,'Ask the site administrator to check the registrar request limit that stopped this order.'],
            'owner','provider_membership_unconfirmed','domain_not_in_account'=>['registrars','Open account','verify the domain belongs to this registrar account'],
            'provider_auto_renew_unconfirmed','renewal_state_unconfirmed','state','target_changed'=>['domain',null,'check the domain at the registrar'],
            'name_unavailable','premium_name'=>['domain',null],
            'order_not_supported','term','renewal_restore_refused'=>['domain',null,null,'Review cancellation on the domain page because this order is not supported.','Cancel this unsupported order on the domain page.'],
            'prior_attempt','reconciliation_required','renewal_prior_outcome_unresolved','management_unconfirmed','renewal_confirmation_required','renewal_definitely_unsent','management_definitely_unsent'=>$outcome,
            default=>['domain',null,null,$op->safe_code==='transfer_not_registered'?'Check the domain at the registry because it could not be found.':'Check the request history for the missing hold reason.','Review the request history on the domain page before retrying.'],
        };
        [$link,$label,$step,$line,$blocked]=$fix+[null,null,null,null,null];
        if(ComplimentaryCosts::awaitingApproval($op)){$blocked='Registrar cost needs approval on the domain page.';}
        if($blocked===null&&$account!==null&&$op->state==='held'&&ContactStepRetries::waitsForOrders($op,(bool)$account->processing_enabled)){
            [$link,$label]=$orders;$blocked=self::ORDERS_FIRST;
        }
        if($label==='Go to System checks'&&$account){
            $feature=match($op->action){'register'=>'registration','transfer'=>'transfer','renew'=>'renewal',default=>'management'};
            $test=$account->environment==='test';
            $key=$op->registrar_key==='namesilo'?'domains.namesilo_'.($test?'test':'live').'.'.$feature:'domains.'.($test?'enom_writes':'enom_live').'.'.$feature;
            if(config($key,$op->registrar_key==='namesilo'&&$test)!==true){
                $blocked='Ask the site administrator to enable this request type on the site.';
            } elseif ($blocked===null && $op->safe_code==='write_disabled' && $feature==='registration'
                && $op->registrar_key==='namesilo' && $account->environment==='live' && Accounts::nameSiloLiveContactCreationDisabled($feature)) {
                $link=$label=null;
                $blocked='Ask the site administrator to turn on Management in the NameSilo Live site configuration.';
            }
            $line=$blocked??$line;
        }
        return compact('link','blocked','step','line')+['link_label'=>$label];
    }
    public static function notice(Operation $op,array $recovery,?string $reason): array
    {
        if (!($step=$recovery['step'])) { return ['title'=>$recovery['line']]; }
        $cause=match(true){
            $op->safe_code===ContactProfileHold::CODE=>'NameSilo did not confirm the contact that passed our checks',
            $op->safe_code==='staff_review_required'=>null,
            $op->safe_code==='namesilo_account_guard'=>'We could not verify the NameSilo account',
            $op->safe_code==='renewal_funding_or_authority'=>'The renewal settings changed',
            $op->safe_code==='registration_authority_changed'=>'The registrar account changed during the request',
            default=>ListNote::clause($reason),
        };
        $prefix=$cause?$cause.', so ':'';
        return ['title'=>ucfirst($prefix.$step).'.','fallback'=>ucfirst($prefix.'ask domain staff to '.$step).'.'];
    }
    public static function releaseBlocked(Operation $op): ?string
    {return $op->state==='held'?self::for($op)['blocked']:null;}
}
