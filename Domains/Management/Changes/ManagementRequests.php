<?php
// Adapted from Enom 444f31c DomainOperations/DomainManager; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;

use App\Models\User;
use Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol;
use Paymenter\Extensions\Servers\Domains\Data\{RequestBudget, RequestContext, RequestOrigin};
use Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\{AuthCodeRecipient, SavedContacts};
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Operations\Work\{EntryDeadline, RuntimeIneligible, RuntimeReason};
use Paymenter\Extensions\Servers\Domains\Registrars\{Accounts\AccountBindings, Dispatch\CallConsumer};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\ReadDeferred;
use Paymenter\Extensions\Servers\Domains\Registrars\SendFailure;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ObservationRecords;
use Paymenter\Extensions\Servers\Domains\Management\Records\OwnerRecords;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;

use Paymenter\Extensions\Servers\Domains\Operations\Authority\{OperationClaims, Operations};
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
trait ManagementRequests
{
    public function checkNameservers(User $actor, Domain $d, ManagementProtocol $driver): void
    {
        $l = HoldingLocks::page($d, (int)$actor->id);
        $this->authority($l, (int)$actor->id, 'nameservers', $driver, advisory:true);
        $this->peers($l, action:'nameservers');
        CheckedNameservers::requireFree($l);
    }

    /** Read-only owner affordances use the same current predicates; this grants no request/send authority. $refused says why, when it can: SWITCH_OFF, the id of the request in the way, or the engine's refusal. */
    public function available(User $actor, Domain $seed, ManagementProtocol $driver, array $actions, int|string|null &$refused = null): array
    {
        if (!$actions) { return []; }
        try {
            $l=HoldingLocks::page($seed,(int)$actor->id);
            $binding = AccountBindings::binding($l['account']);
            if (($this->localCheck && ($this->localCheck)($binding) !== true) || !$driver->acceptsChanges($binding)) { $refused = self::SWITCH_OFF; return []; }
            $blocked = $this->unresolved($l);
            if ($blocked !== null) { $refused = (int)$blocked->id; }
            return array_values(array_filter($actions,function($action)use($l,$actor,$driver,$blocked,&$refused):bool {
                if ($blocked !== null && $this->unresolved($l, action:$action) !== null || !self::forwardFree($l['domain'],$action)) { return false; }
                try { $this->authority($l,(int)$actor->id,$action,$driver,advisory:true); }
                // Orders off holds every action, so it is the reason over another action's own refusal; a request in the way stays first.
                catch (\Throwable $refusal) { if(!is_int($refused)&&$refusal instanceof RuntimeIneligible&&$refusal->reason===RuntimeReason::ProcessingOff){$refused=$refusal->getMessage();} $refused??=$refusal->getMessage(); return false; }
                return $action !== 'auth_code_email' || !$this->emailCooling($l);
            }));
        } catch (\Exception $error) { UnexpectedError::log($error, 'change check', (int)$seed->id); $refused ??= $error->getMessage(); return []; }
    }
    private function emailCooling(array $l): bool
    { return $l['operations']->contains(fn($op)=>$op->action==='auth_code_email'&&($op->safe_code===AuthCodeRecipient::DIFFERENT||in_array($op->state,['queued','succeeded','uncertain'],true)||Operations::worker($op)!==null)&&ManagementProgress::emailAgain($op)>$this->clock->now()); }
    public function request(User $actor, int $id, string $action, #[\SensitiveParameter] array $payload, string $nonce,
        ManagementProtocol $driver, string $reason = 'owner_request', ?string $correction = null, ?array $recordIdentity = null, ?string $contactsDigest = null, ?string $observedDigest = null, ?CheckedDnsChange $checked = null): Operation
    {
        return EntryDeadline::run($this->clock, fn ($deadline) => $this->requestEntered($actor, $id, $action, $payload, $nonce, $driver, $reason, $correction, $recordIdentity, $deadline, $contactsDigest, $observedDigest, $checked), EntryDeadline::INTERACTIVE_SECONDS);
    }
    private function requestEntered(User $actor, int $id, string $action, #[\SensitiveParameter] array $payload, string $nonce,
        ManagementProtocol $driver, string $reason, ?string $correction, ?array $recordIdentity, \DateTimeImmutable $deadline, ?string $contactsDigest, ?string $observedDigest, ?CheckedDnsChange $checked): Operation
    {
        OperationClaims::outside(); self::capability($action);
        if (!preg_match('/^[a-f0-9]{64}$/D', $nonce) || !in_array($reason,['owner_request','staff_correction'],true)) { throw new \DomainException('Invalid management request identity.'); }
        $seed = Domain::findOrFail($id);
        if ($checked && ($action !== $checked->action() || $correction !== null || $payload !== $checked->input())) { throw new ManagementStopped('invalid_preview'); }
        $key = $checked ? (new ChangeReference((int)$seed->user_id, $nonce))->operationKey : 'manage:'.$id.':'.$nonce;
        [$plan, $sequenceStamp, $existing] = $this->planRequest($driver, $seed, $actor, $action, $payload, $key, $deadline, $correction, $checked);
        if ($existing) { return $existing; }
        return FreshTransaction::run(function () use ($seed, $actor, $action, $payload, $key, $driver, $reason, $correction, $recordIdentity, $plan, $checked, $sequenceStamp, $contactsDigest, $observedDigest): Operation {
            $l = HoldingLocks::take($seed, (int) $actor->id); $d = $l['domain'];
            if ($checked && ($existing = $checked->existing($l, (int)$actor->id, $key))) { return $existing; }
            $this->authority($l, (int) $actor->id, $action, $driver, correction: $correction);
            if ($checked && $action === 'nameservers') { CheckedNameservers::requireFree($l); }
            if ($action === 'contacts' && (($contactsDigest !== null && !hash_equals(SavedContacts::contactsFormDigest($d, $l['operations']), $contactsDigest))
                || ($observedDigest !== null && !hash_equals(SavedContacts::observedDigest(SavedContacts::incompleteContacts($d)), $observedDigest)))) {
                throw new OwnerFormStale;
            }
            if ($sequenceStamp !== null && $sequenceStamp !== $l['stamp']) {
                if ($checked) { throw new ManagementStopped('records_changed'); }
                throw new \DomainException('Management changed while reading inventory.');
            }
            if ($recordIdentity!==null && $recordIdentity!==[ObservationRecords::identity($d),OwnerRecords::forDomain($d)[$action.'_digest']??null]) { throw new \DomainException(ManagementForms::RECORDS_REQUIRED); }
            $clean = $driver->validate($action, $payload, $d->domain);
            $clean = $driver->freeze($key, $d->domain, $action, $clean, (int) $d->id);
            if ($action === 'auth_code_email') {
                $recipient = AuthCodeRecipient::for($d, SavedContacts::contacts($d, $l['operations']), $l['user']);
                $clean = $recipient->approve($d, $payload, (int)$actor->id !== (int)$d->user_id);
            }
            $checked?->requireCurrent($d, $clean, (int)$actor->id);
            if ($correction !== null) { ManagementCorrections::require($l, $action, $clean, $correction); }
            $old = $l['operations']->firstWhere('operation_key', $key);
            if ($old) {
                if (($old->policy['management']['correction'] ?? null) !== $correction || $old->action !== $action || (int)$old->authorized_by !== (int) $actor->id || ManagementSequence::replayInput($old->policy['management'] ?? null) !== $clean) { throw new \DomainException('Management key reused.'); }
                return $old;
            }
            $this->recordsFree($d,$action,$correction);
            if ($checked) { $checked->requirePlan($plan, $driver->prerequisite($action, $clean)); }
            // The domain lock serializes both actors, and a new choice replaces unsent ones for the same setting.
            $configuration=ManagementSequence::configuration($l);
            $pending=$l['operations']->sortByDesc('id')->filter(fn($peer)=>in_array($action,['lock','nameservers','contacts','contact_profile','dns','srv','auth_code_email'],true)
                && ChangeRequest::is($peer) && ManagementSequence::parentKey($peer->policy['management'] ?? null)===null && ManagementProgress::setting($peer->action)===ManagementProgress::setting($action)
                && $peer->authority_generation===$d->authority_generation && $peer->account_fingerprint===$d->account_fingerprint
                && (ManagementProgress::pending($peer,$d) || ManagementSequence::unsent($peer,$l['operations'],$configuration)));
            if ($checked && $pending->isNotEmpty()) { throw new ManagementStopped('earlier_request'); }
            // A claimed/sealed write owns the setting, even if a newer unsent choice is queued.
            $unsent=fn($peer)=>!ManagementSequence::started($peer,$l['operations']) && ManagementEvidence::idle($peer) && !$peer->invoice_id && !$peer->managementAttempt()?->sealed();
            $keep=$pending->first(fn($peer)=>!$unsent($peer))
                ?? $pending->first(static fn($peer)=>$peer->action===$action && !ManagementSequence::unsent($peer,$l['operations'],$configuration)
                    && ManagementSequence::replayInput($peer->policy['management'])===$clean);
            foreach ($pending as $peer) {
                if ($peer->id===$keep?->id || !$unsent($peer)) { continue; }
                ManagementSequence::retirePrerequisite($peer,$l['operations'],(int)$actor->id,$this->clock->now());
                $at = $this->clock->now();
                ManagementAuthority::retire($peer, ['actor_id'=>(int)$actor->id, 'at'=>$at->format(DATE_ATOM)], $at);
            }
            if ($keep) { return $keep; }

            $this->peers($l, correction: $correction, action: $action);
            if ($action === 'auth_code_email' && $this->emailCooling($l)) { throw new \DomainException(ManagementProgress::EMAIL_COOLING); }
            $policy = ['management' => ['actor_id' => (int) $actor->id, 'reason' => (int)$actor->id===(int)$l['service']->user_id?'owner_request':'staff_correction', 'input' => $clean,
                'at' => $this->clock->now()->format(DATE_ATOM), 'generation' => $d->authority_generation, ...self::from($d, $action, $clean, $l['operations']), ...($correction !== null ? ['correction' => $correction, 'correction_link' => CorrectionProgress::link($l, $correction, $action)] : [])]];
            if ($checked) { $policy['management']['checked_dns'] = $checked->checks; }
            if ($checked?->record) { $policy['management']['checked_record'] = $checked->record; }
            $data = ['domain_id' => $d->id, 'service_id' => $d->service_id, 'server_id' => $d->server_id, 'registrar_key' => $d->registrar_key,
                'account_fingerprint' => $d->account_fingerprint, 'authority_generation' => $d->authority_generation, 'authorized_by' => (int) $actor->id,
                'operation_key' => $key, 'action' => $action, 'term' => 1, 'funding_basis' => 'non_billable_management', 'state' => 'queued', 'payload' => $clean, 'policy' => $policy];
            return ManagementSequence::create($data, $checked ? null : $driver->prerequisite($action, $clean), $plan);
        });
    }
    /** What a change replaces, for history: the nameservers the registrar last confirmed, so support can put them back, or the names of the contact fields that change, never a value. */
    private static function from(Domain $d, string $action, #[\SensitiveParameter] array $input, \Illuminate\Support\Collection $operations): array
    {
        if ($action === 'contacts') {
            $saved = SavedContacts::contacts($d, $operations); $saved = $input['role'] === 'all' ? array_values($saved) : array_filter([$saved[$input['role']] ?? null]);
            $fields = array_keys(array_filter($input['contact'], static fn ($value, $field) => array_filter($saved, static fn ($old) => ($old[$field] ?? '') !== $value) !== [], ARRAY_FILTER_USE_BOTH));
            return $fields ? ['fields' => $fields] : [];
        }
        $now = $action === 'nameservers' ? OwnedDomains::storedNameservers($d) : null;
        return $now ? ['from' => $now] : [];
    }
    /** A DNS or SRV save is a whole list, made before the one under way changes it, so it waits for that one. It waits for a nameserver change too, which decides whether the list is in use. Both panels ask the same before they offer an edit. */
    private function recordsFree(Domain $d, string $action, ?string $correction): void
    {
        $progress = ManagementProgress::for($d);
        $waits = in_array($action, ['dns', 'srv'], true) && (($progress['dns']['pending'] ?? false) || ($progress['nameservers']['pending'] ?? false));
        if ($correction === null && ($waits || !self::forwardFree($d, $action))) { throw new ManagementDeferred(DomainManagement::PRIOR_UNRESOLVED); }
    }
    /** A forward under way sets the nameservers and the records it needs, so these wait for it, on the pages and for a form opened before it. */
    private static function forwardFree(Domain $d, string $action): bool
    { return !in_array($action, ['nameservers', 'dns', 'srv', 'forwarding'], true) || !(ManagementProgress::for($d)['forwarding']['pending'] ?? false); }
    private function planRequest(ManagementProtocol $driver, Domain $seed, User $actor, string $action,
        #[\SensitiveParameter] array $payload, string $key, \DateTimeImmutable $deadline, ?string $correction, ?CheckedDnsChange $checked): array
    {
        $plan=null;$sequenceStamp=null;
        if ($driver->sequences($action)) {
            if ($correction!==null) { throw new \DomainException('Sequenced correction unsupported.'); }
            [$input,$sequenceStamp,$binding,$configuration,$existing,$confirmed]=FreshTransaction::run(function()use($seed,$actor,$action,$payload,$key,$driver,$checked):array {
                $l=HoldingLocks::take($seed,(int)$actor->id);
                if ($checked && ($existing = $checked->existing($l, (int)$actor->id, $key))) { return [null,null,null,null,$existing,[]]; }
                $this->authority($l,(int)$actor->id,$action,$driver);
                $input=$driver->validate($action,$payload,$l['domain']->domain);
                $input=$driver->freeze($key,$l['domain']->domain,$action,$input,(int)$seed->id);
                $checked?->requireCurrent($l['domain'], $input, (int)$actor->id);
                $old=$l['operations']->firstWhere('operation_key',$key);
                if ($old && ($old->action!==$action || (int)$old->authorized_by!==(int)$actor->id
                    || ManagementSequence::intent($old->policy['management'] ?? null)!==$input)) { throw new \DomainException('Management key reused.'); }
                if (!$old) { $this->recordsFree($l['domain'],$action,null); }
                $configuration=ManagementSequence::configuration($l);
                return [$input,$l['stamp'],AccountBindings::binding($l['account']),$configuration,$old,ManagementSequence::confirmed($l,$action,$input,$configuration)];
            });
            if ($existing) { return [null, null, $existing]; }
            $r=new ManagementRequest($binding,$key,$seed->domain,$action,$input,$seed->provider_domain_id,domainId:(int)$seed->id,
                sequence:$confirmed?['confirmed'=>$confirmed]:null, approvedNameservers:$checked?->checks['nameservers'] ?? null);
            $consumer=(int)$actor->id===(int)$seed->user_id?CallConsumer::CustomerManagement:CallConsumer::StaffManagement;
            $context=new RequestContext($binding,$consumer,RequestOrigin::Interactive,$deadline,new RequestBudget(10),$this->clock,Runtime::limiter());
            try { $plan=$driver->plan($r,$context); }
            // The plan only reads. A read the registrar did not answer (SendFailure), or answered with a reply nobody could read, sent nothing and passes by itself: the form asks for another try, and the log keeps the kind.
            catch (\RuntimeException $error) {
                if (!$error->getPrevious() instanceof SendFailure && $error->getMessage()!==ManagementProtocol::RESPONSE_UNAVAILABLE) { throw $error; }
                UnexpectedError::log($error,'request plan',(int)$seed->id); throw new ReadDeferred('Registrar read unanswered.');
            }
            $plan['configuration']=$configuration;
        }
        return [$plan, $sequenceStamp, null];
    }

    public function retire(User $actor,int $id): Operation
    {
        OperationClaims::outside();$seed=Operation::findOrFail($id)->domain()->firstOrFail();
        return FreshTransaction::run(function()use($actor,$id,$seed):Operation{
            $l=HoldingLocks::take($seed,(int)$actor->id);$op=$l['operations']->firstWhere('id',$id);
            if((int)$actor->id!==(int)$l['service']->user_id&&(!$l['staff']||!$l['staff']->hasPermission('admin.domains.manage'))){throw new \DomainException(DomainManagement::PERMISSION_REQUIRED);}
            if(!$op||$op->invoice_id||ManagementSequence::started($op,$l['operations'])||!ManagementEvidence::resolved($op,$l['domain'])||!ManagementEvidence::idle($op)){throw new \DomainException('Management retirement unavailable.');}
            if($op->managementAttempt()?->terminal!==null){return $op;}
            $at=$this->clock->now();$terminal=['actor_id'=>(int)$actor->id,'at'=>$at->format(DATE_ATOM)];
            ManagementSequence::retirePrerequisite($op,$l['operations'],(int)$actor->id,$at);
            ManagementAuthority::retire($op, $terminal, $at);
            return $op;
        });
    }
}
