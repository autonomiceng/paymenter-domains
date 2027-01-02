<?php
// Adapted from Enom 444f31c Admin/Support/Labels; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Staff\Requests;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Holding\Customer\{DomainStateInputs, DomainStates};
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalCycles;
use Paymenter\Extensions\Servers\Domains\Presentation\{DsState, RequestStatus, State, TransferNotice};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\UnpaidAcquisitionProof;
use Paymenter\Extensions\Servers\Domains\Operations\Reconciliation\SavedReconciliation;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Facts;
use Paymenter\Extensions\Servers\Domains\Catalogue\Staff\TldFacts;
use Paymenter\Extensions\Servers\Domains\Management\Changes\ManagementEvidence;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\AuthCodeRecipient;
use Paymenter\Extensions\Servers\Domains\Money\Allocations\FundsWaits;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainDecisions;
use Paymenter\Extensions\Servers\Domains\Staff\Access\{Staff, StaffGrants};
final class Labels
{
    public const ACCEPTANCE_RECHECK='Not sent: checking this order again';
    /** Saved request status and cause. RequestFacts::reason adds what is true now. $ordersOff: Orders are off for this request's account. */
    public static function requestStatus(\Paymenter\Extensions\Servers\Domains\Models\Operation $op, bool $ordersOff=false, ?StaffGrants $grants=null): array
    {
        $status=RequestStatus::for(RequestStatus::readsAs($op->state,$op->safe_code,$ordersOff));
        if (self::paymentProcessing($op)) {
            $status=['label'=>State::PaymentProcessing->label(),'tone'=>'info','reason'=>RequestStatus::PROCESSING,'open_invoice'=>['id'=>(int)$op->invoice_id,'due'=>null]];
        }
        elseif ($op->safe_code===null && ($due=RenewalCycles::early($op))!==null) {
            // An unreadable registrar observation leaves the invoice's saved due day in place.
            $pay=$op->domain ? rescue(static fn() => DomainStates::requestPayment($op,$op->domain,app(Clock::class)->now(),$op->listedRenewal)) : null;
            $closes=$pay['early_close_at']??null;$why=$pay['why']??null;
            // A renewal on hold names no day to pay by, so the reason for a waiting payment stands.
            if (in_array($why,[null,'unread','needs_review'],true)) {
                $status['open_invoice']=['id'=>(int)$op->invoice_id,'due'=>$closes===null?$due:null];
                $status['reason']=RequestStatus::earlyRenewal($due,$closes,$pay['closing']??false);
            }
        }
        if ($op->safe_code!==null && isset(RequestStatus::STATES[$op->state])) { $status['reason']=self::operationReason($op,$grants); }
        return $status;
    }
    /** The customer's payment was sent and has not cleared. Lists load these payments first (OperationQueries::loadUnpaid). */
    public static function paymentProcessing(\Paymenter\Extensions\Servers\Domains\Models\Operation $op): bool
    { return $op->safe_code===null&&$op->state==='waiting'&&$op->invoice?->status==='pending'&&DomainStateInputs::processing($op->invoice->transactions,$op->invoice); }
    public static function action(?string $value): string
    {
        return ['register'=>'Registration','transfer'=>'Transfer','renew'=>'Renewal','nameservers'=>'Nameservers',
            'contacts'=>'Contacts','contact_profile'=>'Contacts','lock'=>'Transfer lock','auto_renew_off'=>'Turn off registrar auto-renew',
            'auth_code_email'=>'Auth code',
            'forwarding'=>'Forwarding','privacy_enable'=>'WHOIS privacy on','privacy_disable'=>'WHOIS privacy off','dns'=>'DNS records','srv'=>'SRV record',
            'ds_add'=>'Add DNSSEC record','ds_delete'=>'Remove DNSSEC record','glue_add'=>'Add glue record',
            'glue_update'=>'Change glue record','glue_delete'=>'Remove glue record'][$value] ?? 'Other';
    }
    /** A refused change: no reason is saved, so it says what staff can do next. */
    public static function refused(?string $action=null): string
    {
        return match($action){
            'nameservers'=>RequestStatus::NAMESERVERS_REFUSED,
            'auth_code_email'=>'The registrar did not send the code. Ask the customer to try again, or send it at the registrar.',
            default=>RequestStatus::REFUSED.' Ask the customer to try again, or make the change at the registrar.',
        };
    }
    public static function operationReason(\Paymenter\Extensions\Servers\Domains\Models\Operation $op, ?StaffGrants $grants=null): ?string
    {
        if (($late=RenewalCycles::lateNote($op))!==null) { return $late; }
        if(RequestFacts::quietRegistrationDns($op)){
            return \Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns::pending($op,$op->domain)?'Domain registered. Chosen nameservers not confirmed':null;
        }
        if ($op->action==='auth_code_email' && $op->safe_code==='management_staff_failed') { return 'Email not confirmed'; }
        if ($op->safe_code==='management_provider_refused') { return self::refused($op->action); }
        // What the switch waits for now, as the customer's row says it.
        if ($op->safe_code==='nameservers_ds') {
            try{$wait=DsState::nameserversWait($op->domain);}
            catch(\Illuminate\Contracts\Encryption\DecryptException){return DomainDecisions::UNREADABLE;}
            return RequestStatus::UNSENT.' '.($wait===null?'The customer can try again.':DsState::waitText($wait,true));
        }
        if ($op->safe_code==='management_retired') {
            $actor=$op->managementAttempt()?->terminal['actor_id']??null;
            return $actor===null ? 'Cancelled' : 'Cancelled by '.((int)$actor===(int)$op->domain->user_id?'customer':'staff');
        }
        if($op->action==='renew'&&$op->state==='succeeded'){
            try{$approved=isset($op->policy['captured_charge_approval']);}
            catch(\Illuminate\Contracts\Encryption\DecryptException){return DomainDecisions::UNREADABLE;}
            if($approved){return 'Captured registrar charge approved by staff';}
        }
        // These codes outlive the send, so "Not sent" would be false once the registrar has the order. Corrections are staff's only once it is registered.
        if ($op->state!=='held'&&in_array($op->safe_code,['registration_correction_required','registration_evidence_required'],true)) {
            return $op->state==='succeeded' ? 'Still to fix: '.self::corrections($op) : 'Sent. Waiting for the registrar charge.';
        }
        // Money can still arrive after the order closes, so "not paid" may no longer be true.
        if ($op->safe_code===UnpaidAcquisitionProof::CODE) {
            if (!UnpaidAcquisitionProof::neverPaid($op)) { return 'Order cancelled: payment recorded'; }
            if (\App\Models\InvoiceTransaction::where('invoice_id',$op->invoice_id)->exists()) { return 'Order cancelled: payment attempted'; }
        }
        if (\Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::acceptanceHold($op)&&\Paymenter\Extensions\Servers\Domains\Operations\Work\BalanceRetries::pending($op)) { return self::ACCEPTANCE_RECHECK; }
        // The domain page notice names one step for this hold. The reason names the same one, not Cancel or Release hold.
        if ($op->funding_basis==='complimentary'&&$op->safe_code==='registrar_price_increased') {
            $grants??=StaffGrants::orNone();$costs=$grants->costs;
            try { $need=\Paymenter\Extensions\Servers\Domains\Money\Complimentary\ComplimentaryCosts::need($op,$grants->approveCosts); }
            catch (\Throwable $error) { return DomainDecisions::unreadable($error,(int)$op->id); }
            if ($need!==null) { return $costs?$need:'Needs approval: registrar price increased. Ask staff with access to domain costs to review it.'; }
        }
        if (($held=self::staffHold($op))!==null) { return $held; }
        // The approval alone proves no return, so a finished card refund is named by its result.
        if ($op->safe_code==='refund_approved'&&(\Paymenter\Extensions\Servers\Domains\Money\Returns\ReceiptReturns::status($op)[0]??null)==='refunded') { return 'Refunded'; }
        $reason=self::reason($op->safe_code,$op->funding_basis==='complimentary');
        if ($op->state==='queued'&&$op->safe_code==='renewal_binding_changed') { return $reason.', so another check is queued.'; }
        if($op->registrar_key==='enom'&&$reason===self::reason('enom_test_call_cap')){
            $cache=app('request')->attributes;$key='domains.account.environment.'.$op->server_id;
            if(!$cache->has($key)){$cache->set($key,\Paymenter\Extensions\Servers\Domains\Models\Account::where('server_id',$op->server_id)->value('environment'));}
            if($cache->get($key)==='live'){
                try{$cause=$op->policy['renewal_execution']['send_refusal']??$op->policy['send_refusal']??null;}catch(\Illuminate\Contracts\Encryption\DecryptException){return DomainDecisions::UNREADABLE;}
                return $cause==='over_limit'?'Not sent: our daily call cap reached':self::NOT_SENT_TO_ENOM;
            }
        }
        return $reason===RequestStatus::UNCONFIRMED?(ManagementEvidence::outcome($op)??$reason):$reason;
    }
    /** "Put on hold by <name>" for a staff hold whose history saved a name; null otherwise. The request reason and the domain header both read it. */
    public static function staffHold(\Paymenter\Extensions\Servers\Domains\Models\Operation $op): ?string
    { return $op->state==='held'&&$op->safe_code==='staff_review_required'&&($by=self::holdActor($op))!==null?'Put on hold by '.$by:null; }
    /** The stored display name on the latest hold in the request's staff history. Like StaffReviewHistory, actor_id is never resolved for display. */
    private static function holdActor(\Paymenter\Extensions\Servers\Domains\Models\Operation $op): ?string
    {
        try { $name=StaffActions::latest($op, 'hold')['actor_name']??null; } catch (\Throwable) { return null; }
        return is_string($name)&&trim($name)!==''?trim($name):null;
    }
    /** Details the registrar did not take as ordered, from the attempt and later reads. */
    public static function corrections(\Paymenter\Extensions\Servers\Domains\Models\Operation $op): string
    {
        try { $kinds=[...RegistrationDns::corrections($op),...SavedReconciliation::observedCorrections($op)]; }
        catch (\Throwable) { $kinds=[]; }
        $names=['nameservers'=>'nameservers','contacts'=>'contact details','auto_renew'=>'auto-renew','privacy'=>'WHOIS privacy'];
        return implode(', ',array_values(array_unique(array_filter(array_map(fn($kind)=>is_string($kind)?($names[$kind]??null):null,$kinds))))) ?: 'registrar details';
    }
    public const NOT_SENT_TO_ENOM='Not sent to Enom';
    private const FEATURE_OFF='Not sent. Check registrar account.';
    /** One short reason line: the cause, then the next step when staff have one. Held requests start "Not sent:". Null means an internal code with no line.
     * Unknown codes read Missing (see unknownReason). */
    public static function reason(?string $value, bool $complimentary=false, bool $refundAction=false): ?string
    {
        $funding = $complimentary ? 'Complimentary. ' : '';
        $cancel=$refundAction?'':($complimentary?' Cancel.':' Cancel and refund.');
        $map=['new_account_review_required'=>'Awaiting domain confirmation','staff_review_required'=>'Put on hold by staff','contact_details_required'=>'Contact details needed','transfer_code_required'=>'Auth code needed',
            'transfer_code_timeout'=>'Auth code deadline passed','transfer_not_registered'=>'Domain not found at registry',
            'transfer_authority_changed'=>TransferNotice::title($value),
            'transfer_charge_unexpected'=>TransferNotice::title($value),
            'transfer_completion_unconfirmed'=>TransferNotice::title($value),
            'transfer_deadline_passed'=>TransferNotice::title($value),
            'transfer_pending'=>TransferNotice::title($value),
            'transfer_read_deferred'=>TransferNotice::title($value),
            'transfer_status_unavailable'=>TransferNotice::title($value),
            'transfer_followup_unproven'=>'We couldn’t confirm that the transfer is still pending',
            'transfer_followup_expired'=>'The 14-day check window ended',
            'transfer_followup_window_complete'=>'Next check falls outside the 14 days',
            'transfer_needs_action'=>'Old registrar needs approval','registration_provider_rejected'=>'Registrar rejected the registration','transfer_provider_rejected'=>'Registrar rejected the transfer','transfer_fee_absorbed'=>'Registrar rejected the transfer',
            'stale_claim'=>RequestStatus::UNCONFIRMED,'poll_limit_reached'=>'Status checks stopped. Use Check status.',
            'read_unavailable'=>'Status check failed','budget_exhausted'=>'Status check failed','superseded'=>'Replaced by a newer request',
            'healthy_pending'=>'Waiting for old registrar','refreshed'=>null,'unresolved'=>'Status check failed',
            'acquisition_definitely_unsent'=>RequestStatus::UNSENT,'management_definitely_unsent'=>RequestStatus::UNSENT,
            'registrar_refused_account'=>'Registrar refused the order: account or API key problem','registrar_refused_funds'=>'Registrar refused the order: low registrar balance',
            'registrar_refused_restoration'=>'Registrar refused the renewal: domain in redemption',
            'renewal_definitely_unsent'=>'Renewal not sent','renewal_confirmation_required'=>RequestStatus::UNCONFIRMED,
            'captured_charge_approved'=>'Captured registrar charge approved by staff',
            'awaiting_unique_charge'=>'Registrar has not confirmed the charge','refund_approved'=>'Refund approved',
            'authority'=>'Not sent: registrar account changed',
            'reads'=>'Status check failed','cost'=>'Not sent: cost missing','funding'=>'Not sent: low registrar balance','renewal_invoice_unpaid'=>'Not sent: renewal invoice not paid. Check the invoice.','renewal_spend_paused'=>'Not sent: orders paused for this domain',
            'processing'=>'Not sent: Registrar requests off','state'=>'Not sent: domain status changed','owner'=>'Not sent: domain not in registrar account',
            'renewal_admitted'=>null,'renewal_authority_invalid'=>'Not sent: registrar account changed',
            'renewal_anchor_changed'=>'Not sent: expiry date changed','renewal_prior_outcome_unresolved'=>RequestStatus::UNCONFIRMED,
            'automatic_spend_paused'=>'Not sent: orders paused for this domain','renewal_acceptance_required'=>self::FEATURE_OFF,
            'renewal_rate_limited'=>'Not sent: our request limit reached. Try later.','renewal_repeat_wait'=>\Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalRepeatWait::STAFF,'renewal_binding_changed'=>'The renewal check didn’t finish',
            'renewal_reads_unavailable'=>'Status check failed','provider_membership_unconfirmed'=>'Not sent: domain not in registrar account',
            'provider_auto_renew_unconfirmed'=>'Not sent: registrar auto-renew may be on','renewal_restore_refused'=>'Not sent: domain in redemption',
            'renewal_state_unconfirmed'=>RequestStatus::UNCONFIRMED,'renewal_term_refused'=>'Not sent: term not supported',
            'late_renewal_paused'=>'Not sent: Late renewal Off for this account','grace_capability_unaccepted'=>'Not sent: domain already expired','renewal_cost_unconfirmed'=>'Not sent: cost missing',
            'registrar_balance_insufficient_or_unknown'=>'Not sent: low registrar balance',
            'invoice_unpaid'=>'Not sent: payment needs review. Check the invoice and pending returns',
            'payment_review_required'=>'Payment records need review. Check the invoice',
            'balance_retry_funding_changed'=>'Not sent: payment records need review. Check the invoice',
            'balance_retry_authority_changed'=>'Not sent: order or registrar account changed. Check the order',
            'balance_retry_setup_changed'=>'Not sent: saved domain details need review. Check the order',
            'reconciliation_required'=>RequestStatus::UNCONFIRMED,'prior_attempt'=>RequestStatus::UNCONFIRMED,
            'namesilo_account_guard'=>"Paused: couldn't confirm the NameSilo account. Open the account and check its API connection.",
            'pre_send_interrupted'=>RequestStatus::UNCONFIRMED,'claim_authority_invalid'=>'Not sent: registrar account changed',
            'seal_authority_invalid'=>'Not sent: registrar account changed','registration_authority_changed'=>'Sent. Registrar account changed before it finished',
            'registration_correction_required'=>'Not sent: contact details need fixing','registration_evidence_required'=>'Not sent: contact details need fixing',
            'transfer_setup_review_required'=>'Not sent: registrar account not set up',
            FundsWaits::RENEWAL_CLOSED=>'Closed before it was sent to the registrar',
            'renewal_cancelled_unpaid'=>'Renewal cancelled: not paid','management_retired'=>'Cancelled','management_staff_failed'=>'Marked as failed',
            'management_preparation_failed'=>RequestStatus::UNSENT.' Preparation failed. The customer can try again.',
            'management_unconfirmed'=>RequestStatus::UNCONFIRMED,'management_provider_refused'=>self::refused(),
            AuthCodeRecipient::DIFFERENT=>AuthCodeRecipient::CHANGED,
            AuthCodeRecipient::UNREAD=>AuthCodeRecipient::CHECK,
            AuthCodeRecipient::UNCHECKED=>AuthCodeRecipient::RETRY,
            'nameservers_ds'=>RequestStatus::UNSENT.' '.DsState::REMOVE_STAFF,
            'ds_unsigned'=>RequestStatus::UNSENT.' '.DsState::UNSIGNED,
            'glue_host_exists'=>'Nothing changed. This host already exists. The customer can edit the record.',
            'glue_host_gone'=>'Nothing changed. The registrar no longer lists this host. The customer can add it.',
            'management_deferred'=>null,'readback_confirmed'=>null,
            'auth_email_accepted'=>null,'actual_charge_changed'=>'Registrar charged a different amount',
            'contact_profile_proof_required'=>"Not sent: couldn't confirm the order's contact at NameSilo. The customer's details passed our checks.",'write_disabled'=>self::FEATURE_OFF,
            'above_spend_limit'=>'This order costs more than the daily spending limit',
            'enom_test_transfer_call_cap'=>'Not sent: stopped by our test send check','enom_test_call_cap'=>'Not sent: stopped by our test send check','enom_test_management_call_cap'=>'Not sent: stopped by our test send check','enom_test_renewal_call_cap'=>'Not sent: stopped by our test send check',
            'enom_test_reconciliation_call_cap'=>RequestStatus::UNCONFIRMED,'enom_test_transfer_reconciliation_call_cap'=>RequestStatus::UNCONFIRMED,
            'enom_test_reconciliation_send_guard'=>'Status check paused: Enom sends are off',
            'enom_test_transfer_setup_required'=>'Not sent: registrar account not set up','enom_test_setup_required'=>'Not sent: registrar account not set up',
            'enom_test_transfer_usd_balance_required'=>'Not sent: registrar balance needs another check','usd_balance_required'=>'Not sent: registrar balance needs another check',
            'configuration_unavailable'=>"Not sent: couldn't load the registrar account's settings",
            'daily_call_limit'=>$funding.'Not sent: our daily call limit was reached',
            'daily_spend_limit'=>$funding.'Not sent: our daily spending limit was reached',
            'write_rate_limited'=>'Not sent: our request limit reached. Try later.','write_acceptance_required'=>self::FEATURE_OFF,
            'nameservers_required'=>'Not sent: nameservers missing','name_unavailable'=>'Not sent: name not available.' . $cancel,
            'premium_name'=>'Not sent: premium names not supported.' . $cancel,'order_not_supported'=>'Not sent: registrar does not support this order.' . $cancel,
            'registrar_price_missing'=>'Not sent: registrar price missing','registrar_read_failed'=>"Not sent: couldn't read from the registrar",
            'registrar_balance_insufficient'=>'Not sent: registrar balance is too low. Add funds.','registry_details_unsupported'=>'Not sent: registry needs extra details',
            'renewal_funding_or_authority'=>'Not sent: renewal settings changed. Check the domain.','renewal_cost_overrun'=>'Not sent: cost above limit',
            'target_changed'=>'Not sent: domain status changed','term'=>'Not sent: term not supported','balance'=>'Not sent: low registrar balance',
            'cancelled'=>'Cancelled','departed'=>'Domain no longer managed here','acquisition_cancelled_unpaid'=>'Order was unpaid','registration_adopted'=>'Imported','imported_renewal_unproven'=>\Paymenter\Extensions\Servers\Domains\Holding\Adoption\AdoptionRenewalEligibility::STAFF,
            'ready'=>null,
            'expiry_unknown'=>'Expiry missing at the registry','no_coverage'=>'No public registry for this TLD',
            'not_registered'=>'No registry record found','deadline'=>'Public check timed out',
            'read_deferred'=>'Check delayed. It runs again later.','departure_registry'=>'Public registry check queued','departure_recheck'=>'Registrar recheck queued',
            'srv'=>'SRV records',
            'resolver_failed'=>'DNS resolver failed','invalid_answer'=>'DNS answer invalid','ambiguous_empty'=>'DNS answer incomplete',
            'registrar_price_increased'=>'Not sent: registrar price above the order’s limit. Cancel'.($complimentary?'':' and refund').', or release once it falls.',
            'actual_cost_overrun'=>'Registrar cost is above the spending limit.','below_cost'=>'Registrar cost exceeds retail price',
            'confirmed'=>'Confirmed','correction_required'=>'Corrections needed','original_attempt_unresolved'=>'First try has no result yet.',
            'resumed'=>'Status checks resumed','transfer_rejection_contradiction'=>'Registrar says rejected, our records disagree.',
            'transfer_status_contradiction'=>'Registrar status differs from our records.','transfer_rejection_unreconciled'=>'Transfer rejection not confirmed',
            'late_retired_payment'=>'Paid after the order closed.','terminal_unsent'=>'Request closed without sending',
            'processing_off'=>'Registrar requests off','sales_off'=>'New sales off','billing_off'=>'No renewal invoice. Check registrar account.','missing_anchor'=>'Expiry missing. Check the domain.',
            'offline_provenance'=>'Demo order, no real invoice.','no_invoice_authority'=>'No invoice linked to this request.',
            'outside_billing_calendar'=>'Outside the renewal invoice dates','lifecycle_not_ready'=>'Domain not ready for renewal. Check the domain.',
            'database_failure'=>'Database error. Try again.','native_record_missing'=>'Paymenter record missing. Check the order.',
            'guard_refused'=>'Blocked by a safety check.','invalid_input'=>'Invalid input','invariant_failed'=>'Saved records disagree. Check at the registrar.',
            'producer_failed'=>'Background job failed','acquisition_provider_evidence'=>'Registrar result unclear. Check at the registrar.',
            'no_eligible_paid_line'=>'No paid invoice line for this order.','original_invoice_missing'=>'Original invoice missing. Check the order.',
            'domain_not_in_account'=>'Domain not found in the registrar account',
            'read_failed'=>"Couldn't read from the registrar.",'transport_unavailable'=>"Couldn't reach the registrar.",'response_unavailable'=>"Couldn't read the registrar's reply.",'read_exception'=>"Couldn't read from the registrar.",'read_deadline'=>"Registrar didn't answer in time",
            'read_no_evidence'=>'Registrar sent no answer.','read_identity_changed'=>'Domain or account changed during the check.',
            'account_unavailable'=>'Registrar account not found','binding_mismatch'=>'Request does not match this registrar account.',
            'configuration_unverified'=>'Registrar account not checked yet.','encryption_unavailable'=>"Can't read saved credentials. Ask your site admin to check the encryption key.",'storage_unavailable'=>'Database error. Try again.',
            'catalogue_activation_required'=>\Paymenter\Extensions\Servers\Domains\Installation\FreshInstallation::STAFF,
            'catalogue_call_capacity'=>self::priceSync('catalogue_call_capacity'),
            'catalogue_reader_unavailable'=>self::priceSync('catalogue_reader_unavailable'),'catalogue_acceptance_unavailable'=>self::priceSync('catalogue_acceptance_unavailable'),
            'catalogue_acceptance_changed'=>self::priceSync('catalogue_acceptance_changed'),'catalogue_evidence_missing'=>self::priceSync('catalogue_evidence_missing'),
            'catalogue_evidence_invalid'=>self::priceSync('catalogue_evidence_invalid'),'catalogue_import_failed'=>self::priceSync('catalogue_import_failed'),'catalogue_interrupted'=>self::priceSync('catalogue_interrupted'),
            'awaiting_acceptance'=>self::FEATURE_OFF,
            'unverified'=>RequestStatus::UNCONFIRMED,'unsent'=>'Not sent to the registrar','acknowledged'=>'Registrar accepted the request',
            'fallback'=>'Registrar returned an unexpected result','proven_rejected'=>'Registrar rejected the request',
            'unsupported'=>'Registrar does not support this request','authority_changed'=>'Renewal settings changed. Check the domain.'];
        if (is_string($value) && array_key_exists($value, $map)) { return $map[$value]; }
        return self::unknownReason($value);
    }
    /** A failed price sync and its one cause, in the words the TLD pages use. */
    private static function priceSync(string $code): string { return 'Price sync failed: '.lcfirst(TldFacts::CAUSES[$code]); }
    /** Missing, plus the code when it is a safe snake_case code, so staff can report it. Other strings never echo. */
    private static function unknownReason(?string $value): string
    {
        $code=is_string($value) && strlen($value) <= 64 && preg_match('/^[a-z][a-z0-9]*(?:_[a-z0-9]+)*$/D', $value) ? ' ('.$value.')' : '';
        return \Paymenter\Extensions\Servers\Domains\Presentation\Missing::LABEL.$code.'. Check the request history.';
    }
    public static function flag(mixed $value): string { return Facts::flag($value,'Yes','No')??'Missing'; }
}
