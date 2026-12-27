<?php
// Adapted from Enom 444f31c DomainOperations/DomainManager; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;

use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{CallConsumer, RegistrarRegistry};
use Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol;
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Operations\Work\EntryDeadline;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\AccountBindings;
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{LoginRefused, ReadDeferred};
use Paymenter\Extensions\Servers\Domains\Registration\Execution\ProfileContactOperations;
use Paymenter\Extensions\Servers\Domains\Staff\Alerts\RequestAlerts;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\{ObservationProjection, ObservationRecords};
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, ReadToken};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\OperationEvent;
use Paymenter\Extensions\Servers\Domains\Operations\Authority\Operations;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\{StaffOperationReview, StaffOperationWrites};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReviewRefused;

trait ManagementReadback
{
    /** The registrar checks the registrant's address, or the address privacy puts in its place. */
    private static function movesVerification(Operation $op): bool
    {
        return in_array($op->action,['privacy_enable','privacy_disable'],true)
            || $op->action==='contacts' && in_array($op->payload['role']??null,['registrant','all'],true);
    }
    /** Who a change is for: the purchase it corrects, the customer who asked, or staff. */
    private static function consumer(Operation $op, bool $reviewed = false): CallConsumer
    {
        if ($reviewed) { return CallConsumer::StaffManagement; }
        $corrects = $op->policy['management']['correction'] ?? null;
        $action = $corrects === null ? null : Operation::where('domain_id', $op->domain_id)->where('operation_key', $corrects)->value('action');
        if ($action !== null) { return CallConsumer::operation($action); }
        return ($op->policy['management']['reason'] ?? null) === 'owner_request' ? CallConsumer::CustomerManagement : CallConsumer::StaffManagement;
    }
    /** Explicit read-only reconciliation. Never calls prepare or perform, and cannot retry a write/email. */
    public function reconcile(int $id, ManagementProtocol $driver): Operation
    {
        return EntryDeadline::run($this->clock, fn ($deadline) => $this->reconcileEntered($id, $driver, $deadline), EntryDeadline::INTERACTIVE_SECONDS);
    }
    /** A staff recheck: it needs a current, one-use staff review. */
    public function reconcileReviewed(int $id, ManagementProtocol|\Closure $driver, StaffOperationReview $review): Operation
    {
        $op=Operation::findOrFail($id);
        if($review->operationId!==$id || $review->domainId!==$op->domain_id || $review->action!=='recheck'){
            throw new \DomainException('Management review does not match.');
        }
        return EntryDeadline::run($this->clock, fn($deadline)=>$review->read(
            function()use($id,$driver,$deadline){
                try{return $this->reconcileEntered($id,$driver instanceof \Closure ? $driver() : $driver,$deadline,true);}
                catch(StaffReviewRefused|LoginRefused $error){throw $error;}
                catch(ReadDeferred $error){throw new StaffReviewRefused('Status checks for this account are busy. Try Check status again in 15 minutes. Automatic checks continue.');}
                catch(\Throwable $error){throw new StaffReviewRefused('The registrar did not return a usable status. Try Check status again in 15 minutes. Automatic checks continue.');}
            }),EntryDeadline::INTERACTIVE_SECONDS);
    }
    /** Shared state/send eligibility for a staff offer and the locked reader; this grants no read or retry. */
    public static function canReconcile(Operation $op, \DateTimeImmutable $now): bool
    {
        return !Operations::claimLive($op, $now)
            &&($op->state==='uncertain'||Operations::worker($op)!==null)&&$op->managementAttempt()?->sealed();
    }
    private function reconcileEntered(int $id, ManagementProtocol $driver, \DateTimeImmutable $deadline, bool $reviewed=false): Operation
    {
        OperationClaims::outside(); $op = Operation::findOrFail($id); $seed = $op->domain()->firstOrFail();
        $read = $this->locked($seed, $id, $driver, function ($l, $op) use ($driver, $reviewed, $deadline): ?array {
            if (!self::canReconcile($op, $this->clock->now())) { return null; }
            if (!$reviewed && ManagementEvidence::emailOver($op, $this->clock->now()) && StaffOperationWrites::failable($op)) {
                StaffOperationWrites::markFailed($op, $l, $this->clock->now(), null);
                return null;
            }
            $b = AccountBindings::binding($l['account']);
            if (!$driver->bindsTo($b)) { throw new \DomainException('Read binding changed.'); }
            try { $this->bindings->requireReadableLocked($l['server'], $l['account']); }
            catch (\Throwable $error) {
                if ($reviewed) { throw new StaffReviewRefused('The registrar account cannot be read. Check its connection settings and try Check status again.'); }
                throw $error;
            }
            $token = $this->attempts->reserve($op, $deadline, $reviewed);
            if (!$token) { return null; }
            $op->reloadManagementAttempt();
            return [$this->descriptor($op, $l), HoldingLocks::take($l['domain'], (int) $op->authorized_by)['stamp'], $token];
        }, authorize: false);
        if ($read === null) {
            if ($reviewed) { throw new StaffReviewRefused('A status read cannot run for this request now. Reload the page and try again.'); }
            return Operation::findOrFail($id);
        }
        [$r, $stamp, $token] = $read;
        try {
            $ctx = new RequestContext($r->binding, self::consumer($op, $reviewed), RequestOrigin::Background, $deadline, new RequestBudget(10), $this->clock, Runtime::limiter());
            return $this->finish($seed, $id, $driver, $driver->observe($r, $ctx), $token, $stamp);
        }
        catch (\Throwable $error) {
            FreshTransaction::run(function () use ($id, $token): void {
                $op = Operation::whereKey($id)->lockForUpdate()->firstOrFail();
                $this->attempts->close($token);
                RequestAlerts::readback($op);
            });
            if ($reviewed) { throw $error; }
            return Operation::findOrFail($id);
        }
    }
    /** Sealing changes the operation rows, so a write's readback compares only the saved record evidence it started from. */
    private static function evidence(Domain $d): string
    { return hash('sha256', json_encode($d->observation['records'] ?? null, JSON_THROW_ON_ERROR)); }
    private function finish(Domain $seed, int $id, ManagementProtocol $driver, ManagementResult $result, ReadToken $read, ?string $stamp = null, ?string $evidence = null): Operation
    {
        return $this->locked($seed, $id, $driver, function ($l, $op) use ($result, $stamp, $driver, $evidence, $read): Operation {
            if(($op->state!=='uncertain'&&Operations::worker($op)===null)||!$op->managementAttempt()?->sealed()){throw new \DomainException('Management readback no longer applicable.');}
            if ($stamp !== null && $l['stamp'] !== $stamp) { throw new \DomainException('Management changed during readback.'); }
            // After an expired write lease, a scheduled read may save newer records before this readback finishes.
            $newer = $evidence !== null && self::evidence($l['domain']) !== $evidence;
            $facts = $result->facts(); $ack = $op->managementAttempt()?->ack ?? [];
            if ($op->action === 'contact_profile' && $ack === [] && $result->confirmed) { $this->attempts->acknowledge($op, $read, $ack = ['profile_id'=>$facts['profile_id']]); }
            $email=$op->action==='auth_code_email'&&($ack['email_accepted']??null)===true&&($result->confirmed||$result->emailAccepted); $confirmed=$result->confirmed&&$op->action!=='auth_code_email';
            $ok = ($confirmed || $email) && ($op->action!=='contact_profile'||isset($ack['profile_id']));
            if ($ok && $op->action === 'contact_profile') {
                if (($facts['profile_id'] ?? null) !== $ack['profile_id']) { throw new \DomainException('Profile readback identity changed.'); }
                ProfileContactOperations::retainId($op, AccountBindings::binding($l['account']), $ack['profile_id']);
                unset($facts['profile_id']); // The original acknowledgement already retains the ID.
            }
            $projection=$l['domain']->observation??[]; $sequence=($projection['management_sequence']??0)+1;
            $entry = ['sequence'=>$sequence,'operation_key' => $op->operation_key, 'generation' => $op->authority_generation, 'action' => $op->action,
                'at' => $this->clock->now()->format(DATE_ATOM), 'correction_link' => $op->policy['management']['correction_link'] ?? null, 'confirmed' => $confirmed, 'email_accepted' => $email, 'facts' => $facts];
            $privacy=in_array($op->action,['privacy_enable','privacy_disable'],true);
            $refused=!$confirmed&&!$email&&($privacy
                ? ($result->refused||($ack['refused']??false)) && ($facts['enabled']??null)===($op->action==='privacy_disable')
                : $result->refused);
            if ($op->action==='forwarding' && !$confirmed && ($ack['refused']??false)) { $refused=$facts['unchanged']??false; }
            $terminal=$refused&&$op->funding_basis==='non_billable_management';
            // A refused DNS or DS step comes with the complete list, still as it was, so no saved list is out of date.
            $same=$refused&&isset($facts['sequence_preimage']);
            // A newer saved inventory stays the record source: this older confirmed read keeps its history but ranks no higher than it.
            if (($newer || $same) && in_array($op->action,['forwarding','dns','srv','ds_add','ds_delete','glue_add','glue_update','glue_delete'],true) && ($inventory=ObservationRecords::current($l['domain']))!==null) { $entry['sequence']=min($sequence,$inventory['sequence']); }
            $recovery=$op->managementAttempt()?->recovery;
            if(!$recovery&&count($op->managementAttempt()?->reads ?? [])>=20){throw new \DomainException('Management read budget exhausted.');}
            $proof = $recovery ? [...$entry, 'recovery_number'=>$recovery['number']] : $entry;
            $this->attempts->finish($op, $read, $proof, $refused, $ok ? 'succeeded' : ($terminal ? 'rejected' : null));
            Operations::apply($op, OperationEvent::Reply, [
                'safe_code' => $email ? 'auth_email_accepted' : ($ok ? 'readback_confirmed' : ($refused?$result->reason??'management_provider_refused':'management_unconfirmed')),
                'completed_at' => ($ok||$terminal) ? $this->clock->now() : null], $ok ? 'succeeded' : ($terminal ? 'rejected' : 'uncertain'));
            if ($terminal) { ManagementSequence::end($op, $l['operations'], $this->clock->now()); }
            $known = $ok && $confirmed && ManagementEvidence::resolved($op,$l['domain']);
            if ($known && $privacy) {
                $l['domain']->renewal_policy=[...($l['domain']->renewal_policy??[]),'privacy'=>$op->action==='privacy_enable'];
            }
            if ($known || $privacy && $terminal) {
                // The change may have met the requirement, but only a fresh registrar check can lift a suspension.
                if ($known && isset($projection['facts']['verification']) && self::movesVerification($op)) {
                    $projection['facts']['verification']=['required'=>null,'suspension'=>$projection['facts']['verification']['suspension']??null];
                }
                $section = ManagementProgress::setting($op->action);
                if (in_array($section, ['nameservers','lock','privacy'], true)) { $projection['sections'][$section]=ObservationProjection::section($l['domain'],$entry); }
            }
            // Keep the latest per-host result (including deletion) after its operation leaves the history window, and the address that ended a change.
            if (($known || $refused && $result->reason!==null) && in_array($op->action,['glue_add','glue_update','glue_delete'],true) && is_string($facts['host']??null) && $facts['host']!=='') {
                $projection['record_reads'][$facts['host']]=['identity'=>ObservationRecords::identity($l['domain']),...$entry];
            }
            $discovery = !$refused && RegistrarRegistry::retainsDiscovery($op->registrar_key)
                && in_array($op->action, ['glue_add','glue_update','glue_delete','contacts'], true) ? ManagementProgress::setting($op->action) : null;
            if ($discovery !== null) { $projection['discovery_due'][$discovery] = true; }
            if (!$newer && isset($facts['forwarding'],$projection['records']) && ObservationRecords::current($l['domain'])) {
                $projection['records']['settings']['flags']['facts']['forwarding']=$facts['forwarding'];
            }
            // A read ranked below the newer inventory is not a later read.
            $projection['management_sequence']=max($projection['management_sequence']??0,$entry['sequence']); $l['domain']->update(['observation'=>$projection]);
            if ($discovery !== null) {
                \Paymenter\Extensions\Servers\Domains\Holding\Observation\HoldingObservationWork::expedite($l['domain'], $this->clock->now());
            }
            if (($op->action==='dns' || ($op->action==='forwarding' && isset($facts['records']))) && ($ok && $confirmed || $same) && !$newer && ManagementEvidence::resolved($op,$l['domain'])) {
                ObservationRecords::saveDnsReadback($l['domain'],$facts,$this->clock->now(),$driver->observationCapabilities());
            }
            RequestAlerts::readback($op);
            return $op;
        }, authorize: false);
    }
}
