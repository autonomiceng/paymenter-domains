<?php
// Adapted from Enom 444f31c DomainOperations/DomainManager; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\{Profiles, RegistrarRegistry};
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Servers\Domains\Management\Records\GlueRecords;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\AuthCodeRecipient;
use Paymenter\Extensions\Servers\Domains\Contracts\{Clock, ManagementProtocol};
use Paymenter\Extensions\Servers\Domains\Data\{Disposition, PrivacyMode, RequestBudget, RequestContext, RequestOrigin, Support};
use Paymenter\Extensions\Servers\Domains\Holding\Observation\ContactCheck;
use Paymenter\Extensions\Servers\Domains\Holding\Retention\DepartureChecks;
use Paymenter\Extensions\Servers\Domains\Installation\Runtime\Runtime;
use Paymenter\Extensions\Servers\Domains\Operations\WriteHeld;
use Paymenter\Extensions\Servers\Domains\Operations\Work\EntryDeadline;
use Paymenter\Extensions\Servers\Domains\Registrars\Accounts\{
    AccountBindings, WriteAcceptance, WriteFeatures,
};
use Paymenter\Extensions\Servers\Domains\Registrars\Contract\{CallRefused, ReadDeferred};
use Paymenter\Extensions\Servers\Domains\Support\AccountPageReads;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;
use Paymenter\Extensions\Servers\Domains\Models\{Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{
    AttemptToken, OperationAttempts, OperationClaims, OperationEvent, Operations, ReadToken,
};
use Paymenter\Extensions\Servers\Domains\Presentation\DsState;
use Paymenter\Extensions\Servers\Domains\Registration\Execution\RegistrationDns;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAttempt;
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingLocks;
use Paymenter\Extensions\Servers\Domains\Renewal\Execution\RenewalAuthority;
use Paymenter\Extensions\Servers\Domains\Renewal\Cycle\RenewalStop;
use Paymenter\Extensions\Servers\Domains\Support\UnexpectedError;
/** Engine boundary. All reads/writes outside locks; every request owns one durable attempt. */
final class DomainManagement
{
    use ManagementRequests, ManagementReadback;

    public const MANAGEMENT_CALLS = 10;

    /** available() refused because the account's own switch for these changes is Off. */
    public const SWITCH_OFF = 'switch';
    public const PRIOR_UNRESOLVED='Prior operation unresolved.';
    public const LIFECYCLE_HELD='Management lifecycle held.';
    public const PERMISSION_REQUIRED='Management permission required.';
    public const UNSUPPORTED='Management capability unsupported.';
    private readonly ManagementAuthority $attempts;
    private ?ManagementGrant $grant = null;
    private ?ManagementGrant $receiptGrant = null;
    private ?int $slot = null;
    public function __construct(private readonly AccountBindings $bindings, private readonly Clock $clock,
        private readonly WriteFeatures $features = new WriteFeatures, private readonly bool $accepted = false,
        private readonly int $intervalSeconds = 25, private readonly ?\Closure $localCheck = null) { $this->attempts = new ManagementAuthority($clock); }
    public static function capability(string $action): string
    {
        if (!in_array($action, ['nameservers', 'contacts', 'contact_profile', 'lock', 'dns', 'srv', 'auto_renew_off', 'forwarding','auth_code_email', 'ds_add', 'ds_delete',
            'glue_add', 'glue_update', 'glue_delete', 'privacy_enable', 'privacy_disable'], true)) { throw new \DomainException('Unsupported management action.'); }
        return ManagementProgress::setting($action);
    }
    public function run(int $id, ManagementProtocol $driver, RequestOrigin $origin = RequestOrigin::Interactive, ?int $seconds = null): Operation
    {
        $limit = $origin === RequestOrigin::Background ? EntryDeadline::BACKGROUND_SECONDS : EntryDeadline::INTERACTIVE_SECONDS;
        $seconds = max(1, min($limit, $seconds ?? $limit));
        if (!ManagementSequence::prepare($id, $this, $driver, $origin, $this->clock->now(), $seconds)) { return Operation::findOrFail($id); }
        try {
            $op = Operation::findOrFail($id);
            return $driver->withinReservation($op, fn (int $refusals) =>
                EntryDeadline::run($this->clock, fn ($deadline) => $this->runEntered($id, $driver, $origin, $deadline, $refusals), $seconds));
        } catch (WriteHeld $e) {
            return $e->reason === 'write_acceptance_required' ? Operation::findOrFail($id) : throw $e;
        }
    }
    private function runEntered(int $id, ManagementProtocol $driver, RequestOrigin $origin, \DateTimeImmutable $deadline, int $refusals): Operation
    {
        OperationClaims::outside(); $op = Operation::findOrFail($id);
        $seed = $op->domain()->firstOrFail();
        if (ManagementEvidence::recoverable($op)) { $op = $this->recoverAttempt($seed, $id, expire: false); }
        if(!ChangeRequest::is($op)){throw new \DomainException('Not a management operation.');}
        if (Operations::claimEnded($op, $this->clock->now())) {
            return $this->recoverAttempt($seed, $id, expire: true);
        }
        if (!in_array($op->state, OperationEvent::CLAIMABLE, true) || ($op->managementAttempt()?->recorded() && !ManagementEvidence::retryable($op))) { return $op; }
        if ($op->funding_basis !== 'non_billable_management' || $op->invoice_id !== null) { return $op; }
        $token = $read = null;
        try {
            [$r, $stamp, $token] = $this->locked($seed, $id, $driver, function ($l, $op): array {
                $this->features->requireManagement();
                if (!$this->accepted || $this->intervalSeconds < 25 || $this->intervalSeconds > 86400) { throw new \DomainException('Management acceptance required.'); }
                $this->peers($l, $op->id, $op->policy['management']['correction'] ?? null, $op->action);
                if (!ManagementEvidence::retryable($op) && ($op->payload??[]) !== ($op->policy['management']['input']??null)) { throw new \DomainException('Management desired state changed.'); }
                if (($op->managementAttempt()?->recorded() && !ManagementEvidence::retryable($op)) || !in_array($op->state, OperationEvent::CLAIMABLE, true)) { throw new \DomainException('Management attempt already exists.'); }
                if(Cache::has('domains-write-slot:'.$op->account_fingerprint)){throw new WriteHeld('write_rate_limited');}
                $now = $this->clock->now(); $until = $now->modify('+360 seconds');
                $token = $this->attempts->claim($op, $until);
                Operations::apply($op, OperationEvent::Claim, ['payload'=>$op->policy['management']['input']]);
                // The delegation gates preparation. Once sent, a later switch must not prevent readback.
                $request = $this->descriptor($op, $l, $op->policy['management']['checked_dns']['nameservers'] ?? null);
                return [$request, HoldingLocks::take($l['domain'], (int)$op->authorized_by)['stamp'], $token];
            });
            $ctx = new RequestContext($r->binding, self::consumer($op), $origin, $deadline, new RequestBudget(self::MANAGEMENT_CALLS), $this->clock, Runtime::limiter());
            $driver->preparedRecords();
            // Older requests have no confirmed address. Nothing has been compared or sent.
            if ($r->action === 'auth_code_email' && empty($r->payload()['recipient_digest'])) {
                throw new ManagementStopped(AuthCodeRecipient::UNCHECKED);
            }
            try {
                $prepared = $driver->prepare($r, $ctx);
            } catch (ManagementStopped|ReadDeferred|WriteHeld $error) {
                throw $error;
            } catch (\DomainException|\RuntimeException $error) {
                if ($r->action !== 'auth_code_email' || $error instanceof CallRefused && $error->limit !== null) { throw $error; }
                UnexpectedError::log($error, 'customer change', $id);
                throw new ManagementStopped(AuthCodeRecipient::UNREAD);
            }
            $records = $driver->preparedRecords();
            [$r, $stamp, $evidence] = $this->locked($seed, $id, $driver, function ($l, $op) use ($prepared, $driver, $stamp, $records, $token): array {
                if (isset($op->policy['management']['checked_dns'])) { CheckedDnsChange::requireHolding($l['domain'], $op->policy['management']['checked_dns'], (int)$op->authorized_by); }
                if ($l['stamp'] !== $stamp) { throw new \DomainException('Management authority changed during preparation.'); }
                if (!self::holds($op, $token, false)) { throw new \DomainException('Management claim changed.'); }
                $this->peers($l, $op->id, $op->policy['management']['correction'] ?? null, $op->action); $this->features->requireManagement();
                // A DS record may have been read since the form. A correction brings back the order's own nameservers, so it is no switch.
                if ($op->action === 'nameservers' && !isset($op->policy['management']['correction'])
                    && OwnerNameservers::refusal($l['domain'], ChangeRequest::nameservers($op) ?: (Profiles::of($op->registrar_key)?->nameservers??Profiles::FALLBACK_HOSTS))) { throw new ManagementStopped('nameservers_ds'); }
                $driver->requireFrozen($op->action, $op->policy['management']['input'] ?? null, $prepared);
                GlueRecords::prepared($l['domain'],$records,$this->clock->now());
                Operations::apply($op, OperationEvent::Note, ['payload' => $prepared]);
                return [$this->descriptor($op, $l), HoldingLocks::take($l['domain'], (int)$op->authorized_by)['stamp'], self::evidence($l['domain'])];
            });
            $this->grant = new ManagementGrant($r, $ctx, $driver, $stamp, $seed, $id, $token);
            try { $result = $driver->perform($r, $ctx, $this); }
            finally {
                $read = $this->receiptGrant?->read; $slot = $this->slot;
                $this->grant = $this->receiptGrant = $this->slot = null;
            }
            if (!$read) { throw new \DomainException('Management send was not sealed.'); }
            $done = $this->finish($seed, $id, $driver, $result, $read, evidence: $evidence);
            // These changes cost nothing, so once the registrar's answer is recorded the account's next write may start. Without a clear answer the slot runs its full time.
            if ($slot && in_array($done->state, ['succeeded', 'rejected'], true)) { WriteAcceptance::free($done->account_fingerprint, $slot); }
            return $done;
        } catch (\Throwable $error) {
            UnexpectedError::log($error, 'customer change', $id);
            return $this->stopWorker($seed, $id, $driver, $token, $read, $error, $refusals);
        }
    }

    private function recoverAttempt(Domain $seed, int $id, bool $expire): Operation
    {
        return FreshTransaction::run(function () use ($seed, $id, $expire): Operation {
            $op = HoldingLocks::take($seed)['operations']->firstWhere('id', $id);
            if ($expire && Operations::claimEnded($op, $this->clock->now())) {
                $facts = $op->managementAttempt()?->facts;
                if ($facts?->reading($this->clock->now())) { return $op; }
                if ($facts?->current && !$facts->sealed()) { $this->attempts->stop($op, $facts->token); }
                Operations::apply($op, OperationEvent::Expire, ['safe_code'=>'management_unconfirmed'],
                    $facts?->sealed() ? 'uncertain' : 'held');
                ManagementEvidence::finishExhausted($op, $this->clock->now());
            } elseif (!$expire && ManagementEvidence::recoverable($op)) {
                $history = $op->managementAttempt()->deferrals;
                $last = max($history ? new \DateTimeImmutable(end($history)) : null, $op->managementAttemptFacts()?->claimedAt);
                if ($last && $last <= $this->clock->now()->modify('-15 minutes')) {
                    $this->attempts->restoreDeferred($op);
                    Operations::apply($op, OperationEvent::Release, ['safe_code'=>'management_deferred']);
                }
            }
            return $op;
        });
    }

    private function stopWorker(Domain $seed, int $id, ManagementProtocol $driver, ?AttemptToken $token,
        ?ReadToken $read, \Throwable $error, int $refusals): Operation
    {
        return FreshTransaction::run(function () use ($seed, $id, $driver, $token, $read, $error, $refusals): Operation {
            $l = HoldingLocks::take($seed); $op = $l['operations']->firstWhere('id', $id);
            if (!$op) { throw new \DomainException('Management unavailable.'); }
            if ($read && !$this->attempts->close($read)) { return $op; }
            $facts = $token ? OperationAttempts::attempt($token, true) : null;
            // Revoked before the claim. A later grant must not revive this approval or close another worker's attempt.
            if (!$token && $error instanceof ManagementStopped && isset($op->policy['management']['checked_dns'])
                && in_array($op->state, OperationEvent::CLAIMABLE, true) && ManagementEvidence::idle($op)) {
                Operations::apply($op, OperationEvent::Close, ['safe_code'=>$error->reason, 'completed_at'=>$this->clock->now()]);
                return $op;
            }
            if (!$token || !self::holds($op, $token, $facts?->sealed() ?? false) || (!$read && $facts->sealed())) { return $op; }

            $sealed = $facts->sealed();
            $refusal = $driver->sendRefusal($op, AccountBindings::binding($l['account']), $sealed, $error, $refusals);
            if ($refusal !== null) {
                // Nothing left our server and this request never sends again, so it ends here, and so does the request it is a step of.
                $this->attempts->stop($op, $token, refusal: $refusal); $now = $this->clock->now();
                Operations::apply($op, OperationEvent::Close, ['safe_code'=>$refusal === 'unsent' ? 'management_definitely_unsent' : 'enom_test_management_call_cap',
                    'completed_at'=>$now, 'policy'=>[...$op->policy, 'send_refusal'=>ManagementProtocol::refusalCause($error)]]);
                ManagementSequence::end($op, $l['operations'], $now);
                return $op;
            }

            // Our own call limit or busy slot is no failed try: the change stays queued.
            $busy = !$sealed && ($error instanceof ReadDeferred || $error instanceof WriteHeld && $error->reason === 'write_rate_limited');
            $this->attempts->stop($op, $token);
            if (!$sealed && $error instanceof ManagementStopped) {
                GlueRecords::prepared($l['domain'], $driver->preparedRecords(), $this->clock->now());
                Operations::apply($op, OperationEvent::Close, ['safe_code'=>$error->reason, 'completed_at'=>$this->clock->now()]);
                return $op;
            }
            Operations::apply($op, $sealed ? OperationEvent::Reply : OperationEvent::Defer, ['safe_code'=>$busy ? 'management_deferred' : 'management_unconfirmed'],
                $sealed ? 'uncertain' : ($busy ? 'queued' : 'held'));
            ManagementEvidence::finishExhausted($op, $this->clock->now());
            return $op;
        });
    }
    public function consume(ManagementRequest $r, RequestContext $ctx, ManagementProtocol $driver): void
    {
        $g = $this->grant; $this->grant = null;
        if (!$g?->matches($r, $ctx, $driver)) { throw new \DomainException('No live management grant.'); }
        $read = $this->locked($g->seed, $g->operationId, $driver, function ($l, $op) use ($g, $ctx, $r, $driver): ReadToken {
            $this->features->requireManagement(); $this->peers($l, $op->id, $op->policy['management']['correction'] ?? null, $op->action);
            if (isset($op->policy['management']['checked_dns'])) { CheckedDnsChange::requireHolding($l['domain'], $op->policy['management']['checked_dns'], (int)$op->authorized_by); }
            if (!$this->accepted || $l['stamp'] !== $g->stamp || $ctx->deadline < $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify('+25 seconds')
                || !self::holds($op, $g->attempt, false)) { throw new \DomainException('Management authority changed.'); }
            $driver->requireAtSeal($r, $ctx);
            // An email our own check stopped never left, so it starts no wait. One whose reply was lost may have left, and does.
            if($op->action==='auth_code_email'){foreach($l['operations'] as $peer){$m=$peer->managementAttempt();$at=$m?->sealedAt();if($peer->id!==$op->id&&$peer->action===$op->action&&$at!==null&&!$m->unsent&&!$m->testUnsent&&$at>$this->clock->now()->modify('-10 minutes')){throw new \DomainException(ManagementProgress::EMAIL_COOLING);}}}
            if(!($this->slot=WriteAcceptance::slot($op->account_fingerprint,$this->intervalSeconds))){throw new WriteHeld('write_rate_limited');}
            $read = $this->attempts->seal($op, $g->attempt, $ctx);
            $seen = $projection = $l['domain']->observation ?? [];
            if (RegistrarRegistry::retainsDiscovery($op->registrar_key) && ManagementProgress::setting($op->action) === 'glue') { $projection['discovery_due']['glue'] = true; }
            // From here on the registrar may send its verification link to another address, whatever the reply says.
            if (isset($projection['facts']['verification']) && self::movesVerification($op)) {
                $projection['facts']['verification'] = ContactCheck::stale($projection['facts']['verification']);
            }
            if ($projection !== $seen) { $l['domain']->update(['observation'=>$projection]); }
            return $read;
        });
        $this->receiptGrant = $g->sealed($read);
    }
    public function acknowledge(ManagementRequest $r, RequestContext $ctx, ManagementProtocol $driver, array $facts): void
    {
        $g=$this->receiptGrant;
        if (!$g?->read || !$g->matches($r, $ctx, $driver)){throw new \DomainException('No live acknowledgement grant.');}
        $this->locked($g->seed, $g->operationId, $driver,function($l,$op)use($facts,$g):void{
            if((!self::holds($op,$g->read->attempt,true)&&$op->state!=='uncertain')||!$op->managementAttempt()?->sealed()||$op->managementAttempt()->ack!==[]){throw new \DomainException('Acknowledgement unavailable.');}
            $valid=$op->action==='auth_code_email' && $facts===['email_accepted'=>true];
            // NameSilo is the only accepted durable profile creator; no generic inventory acknowledgement.
            if($op->action==='contact_profile'&&Profiles::of($op->registrar_key)?->profileFirst){$valid=count($facts)===1&&is_string($facts['profile_id']??null)&&preg_match('/^[1-9][0-9]{0,19}$/D',$facts['profile_id']);}
            if($op->action==='dns' && ManagementSequence::index($op->policy['management'] ?? null)!==null) { $valid=count($facts)===1 && is_string($facts['record_id']??null) && preg_match('/^[a-zA-Z0-9]{1,128}$/D',$facts['record_id']); }
            if(in_array($op->action,['dns','ds_add','ds_delete'],true) && ManagementSequence::index($op->policy['management'] ?? null)!==null && $facts===['refused'=>true]) { $valid=true; }
            if (in_array($op->action,['privacy_enable','privacy_disable'],true) && $facts===['refused'=>true]) { $valid=true; }
            if ($op->action==='forwarding' && $facts===['refused'=>true]) { $valid=true; }
            if(!$valid){throw new \DomainException('Invalid management acknowledgement.');}
            $this->attempts->acknowledge($op, $g->read, $facts);
        }, authorize: false);
    }
    /** This worker still holds its own attempt, before or after the seal. */
    private static function holds(Operation $op, AttemptToken $token, bool $sealed): bool
    { return ($worker = Operations::worker($op)) !== null && $worker->token == $token && $worker->sealed() === $sealed; }
    private function descriptor(Operation $op, array $l, ?array $approvedNameservers = null): ManagementRequest
    { return new ManagementRequest(AccountBindings::binding($l['account']), $op->operation_key, $l['domain']->domain, $op->action, $op->payload ?? [], $l['domain']->provider_domain_id,$op->managementAttempt()?->ack['order_id']??null,$op->managementAttempt()?->ack['profile_id']??null, (int) $l['domain']->id, ManagementSequence::context($op,$l),
        $approvedNameservers, $op->policy['management']['checked_dns']['switch'] ?? null); }
    private function locked(Domain $seed, int $id, ManagementProtocol $driver, \Closure $use, bool $authorize = true): mixed
    {
        return FreshTransaction::run(function () use ($seed, $id, $driver, $use, $authorize): mixed {
            $actor = Operation::findOrFail($id)->authorized_by; $l = HoldingLocks::take($seed, $actor);
            $op = $l['operations']->firstWhere('id', $id);
            if (!$op || !ChangeRequest::is($op) || $op->authority_generation !== $l['domain']->authority_generation
                || $op->account_fingerprint !== $l['domain']->account_fingerprint || $op->service_id !== $l['domain']->service_id
                || $op->registrar_key !== $l['domain']->registrar_key || $op->server_id !== $l['domain']->server_id) { throw new \DomainException('Management binding changed.'); }
            if ($authorize) {
                if (isset($op->policy['management']['checked_dns']) && (int)$op->authorized_by !== (int)$l['user']->id) {
                    ChangeAccess::permission($l['staff']);
                }
                if (isset($op->policy['management']['checked_dns']['switch'])) { CheckedNameservers::requireFree($l, $id); }
                ManagementSequence::requireCurrent($l, $op); $this->authority($l, (int)$op->authorized_by, $op->action, $driver, $op->policy['management']['correction'] ?? null);
                if (isset($op->policy['management']['correction'])) { ManagementCorrections::require($l, $op->action, $op->policy['management']['input'], $op->policy['management']['correction']); } } return $use($l, $op);
        });
    }
    private function authority(array $l, int $actor, string $action, ManagementProtocol $driver, ?string $correction = null, bool $advisory = false): void
    {
        $d = $l['domain']; $b = AccountBindings::binding($l['account']);
        if(DepartureChecks::suspected($d)&&in_array($action,DepartureChecks::REGISTRAR,true)){throw new \DomainException(DepartureChecks::PAUSED);}
        if (in_array($action, ['dns', 'srv'], true) && ($stopped = DepartureChecks::dnsStopped($d)) !== null) {
            throw new \DomainException($stopped);
        }
        if($this->localCheck&&($this->localCheck)($b)!==true){throw new ManagementDeferred('Management acceptance required.');}
        $driver->requireChange($b, $action, $correction !== null);
        if ($actor !== (int) $l['service']->user_id && ($action==='forwarding' || !$l['staff'] || !$l['staff']->hasPermission('admin.domains.manage'))) { throw new \DomainException(self::PERMISSION_REQUIRED); }
        if (!$driver->bindsTo($b) || !$driver->capabilities()->binding->matches($b)
            || $driver->capabilities()->get(self::capability($action))->support !== Support::Supported) { throw new \DomainException(self::UNSUPPORTED); }
        if (self::capability($action)==='privacy' && (!\Paymenter\Extensions\Servers\Domains\Staff\Settings\SiteRules::allowsPrivacy($b->registrarKey,$d->tld??'')
            || $correction!==null && $action==='privacy_disable'
            || $correction===null && Profiles::of($b->registrarKey)?->privacy===PrivacyMode::Free && !\Paymenter\Extensions\Servers\Domains\Holding\Customer\OwnedDomains::offersPrivacy($d,$b->registrarKey))) {
            throw new \DomainException(self::UNSUPPORTED);
        }
        // Nobody signs the registrar's own DNS, so a DS record would take the domain offline there. Removing one stays possible.
        if ($action === 'ds_add' && RegistrationDns::unsigned($d)) { throw new \DomainException(DsState::UNSIGNED); }
        if($advisory){AccountPageReads::get(__METHOD__,$b->fingerprint,function()use($b):bool{$this->bindings->requireProcessing($b);return true;});}
        else { $this->bindings->requireProcessingLocked($l['server'], $l['account']); }
        if ((($d->status !== 'active' || $l['service']->status !== 'active') && !ManagementCorrections::pending($l, $action, $correction)) || RenewalStop::blocksExisting($l)
            || ($d->renewal_policy['automatic_spend_paused'] ?? false)) { throw new \DomainException(self::LIFECYCLE_HELD); }
    }
    private function peers(array $l, ?int $except = null, ?string $correction = null, ?string $action = null): void
    { if ($this->unresolved($l, $except, $correction, $action) !== null) { throw new ManagementDeferred(self::PRIOR_UNRESOLVED); } }
    /** Changes an unconfirmed auth code email can't affect: the email goes to the registrant, and these leave the registrant,
     * the transfer lock and the code alone. Contacts, the lock, privacy and another email still wait for it. */
    private const BESIDE_EMAIL=['nameservers','forwarding','dns','srv','ds_add','ds_delete','glue_add','glue_update','glue_delete'];
    /** A sent auth code email whose acceptance is unknown. It is never resent or marked sent; it only stops holding unrelated changes. */
    private static function unconfirmedEmail(Operation $op): bool
    { return $op->action==='auth_code_email'&&$op->state==='uncertain'&&($op->managementAttempt()?->sealed()??false); }
    /** An open renewal with nothing recorded on its attempt rows holds no registrar change; rows that no longer read hold it. */
    private static function renewalUntouched(Operation $op): bool
    { try { return RenewalAttempt::of($op)->untouched(); } catch (\Illuminate\Contracts\Encryption\DecryptException) { return false; } }
    /** A renewal the registrar took, waiting for its confirmation. The renewal's check, settlement and recovery read only the order, its charge,
     * the owner, the expiry and the registrar's own auto-renew, which a change can only turn off, as the check wants it. Nothing there reads DNS,
     * contacts, the transfer lock, WHOIS privacy or the code, so it holds no change. A send still running, unknown or failed holds them all. */
    private static function renewalAccepted(Operation $op): bool
    {
        if($op->action!=='renew'||$op->state!=='pending'){return false;}
        try { return in_array(RenewalAttempt::of($op)->replyOutcome(),[Disposition::Accepted->value,Disposition::Pending->value],true); }
        catch (\Illuminate\Contracts\Encryption\DecryptException) { return false; }
    }
    private function unresolved(array $l, ?int $except = null, ?string $correction = null, ?string $action = null): ?Operation
    {
        $b = AccountBindings::binding($l['account']);
        $order = $action === 'auto_renew_off' && $correction !== null ? $l['operations']->firstWhere('operation_key', $correction) : null;
        $paidRenewal = $order?->action === 'renew' && $order->funding_basis === 'paid_invoice' && $order->state === 'pending';
        foreach ($l['operations'] as $op) {
            // A change sent during the renewal wait cannot affect the registrar auto-renew check needed for settlement.
            if ($paidRenewal && $op->action !== $action && $op->state === 'uncertain' && ChangeRequest::is($op)
                && $op->funding_basis === 'non_billable_management' && $op->managementAttempt()?->sealed()) { continue; }
            if ($correction !== null && $op->operation_key === $correction && ManagementCorrections::pending($l, $action ?? '', $correction)) { continue; }
            if($op->id!==$except&&$op->action==='renew'&&in_array($op->state,OperationEvent::UNSENT,true)&&self::renewalUntouched($op)){continue;}
            if(self::renewalAccepted($op)){continue;}
            if (in_array($action,['lock','auth_code_email'],true) && in_array($op->action,['privacy_enable','privacy_disable'],true)) { continue; }
            if(in_array($action,self::BESIDE_EMAIL,true)&&self::unconfirmedEmail($op)){continue;}
            if ($op->id !== $except && !ManagementEvidence::resolved($op, $l['domain']) && !RenewalAuthority::resolved($op, $l['domain'], $b)) { return $op; }
        }
        return null;
    }
}
