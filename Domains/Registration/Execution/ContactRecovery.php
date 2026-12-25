<?php
// Adapted from Enom 444f31c RegistrationSetup recovery; MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Registration\Execution;
use Paymenter\Extensions\Servers\Domains\Money\Native\HoldingNativeLocks;
use Paymenter\Extensions\Servers\Domains\Money\Native\InvoiceFunding;

use App\Models\{Product, Server, Service, User};
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\Domains\Contracts\Clock;
use Paymenter\Extensions\Servers\Domains\Models\{Account, Domain, Operation};
use Paymenter\Extensions\Servers\Domains\Operations\Authority\{AcquisitionAdmission, AcquisitionAttempt, AcquisitionResult, OperationAttempts, OperationSchema, OperationWriter, PurchaseSendState, OperationEvent, Operations, StepKey, Transition};
use Paymenter\Extensions\Servers\Domains\Holding\Identity\HoldingNativeIdentity;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffReason;
use Paymenter\Extensions\Servers\Domains\Transfer\Input\TransferInputs;
use Paymenter\Extensions\Servers\Domains\Staff\Requests\StaffOperationReview;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\{ContactDetails, ContactValidation};
use Paymenter\Extensions\Servers\Domains\Registration\Checkout\{ContactSetup, RegistryInputs};
use Paymenter\Extensions\Servers\Domains\Storefront\Checkout\OrderContact;
use Paymenter\Extensions\Servers\Domains\Support\FreshTransaction;

/** Local contact-only recovery. Never sends, refunds, releases a name or reinterprets a provider result. */
final class ContactRecovery
{
    private const READMISSION = 'contact_readmission';
    private const DISPOSITION = 'contact_disposition';
    private const READMISSION_LIMIT = 10;
    public const OWNER_CHANGED='Contact ownership changed.';
    public const UNAVAILABLE='Contact recovery unavailable.';
    public const INPUTS_REVIEW='Saved transfer inputs require review.';
    public const LIMIT_REACHED='Contact recovery limit reached.';
    public const MAYBE_SENT='This request is not proven unsent.';

    /** Each audited contact readmission, oldest first. */
    public static function readmissions(Operation $op, bool $lock = false): array
    {
        return DB::table(OperationSchema::EVIDENCE)->where(['operation_id' => $op->id, 'attempt_id' => null, 'kind' => self::READMISSION])
            ->when($lock, fn ($q) => $q->lockForUpdate())->orderBy('id')->pluck('evidence')
            ->map(static fn (string $row): array => OperationAttempts::decodeEvidence($row))->all();
    }

    /** The audited closure of a proven unsent contact change, if staff recorded one. */
    public static function disposition(Operation $op): ?array
    { return OperationAttempts::evidence((int) $op->id, null, self::DISPOSITION)['evidence'] ?? null; }

    /** Payment/engine hook only; failed validation preserves the exact encrypted desired state. */
    public static function hold(int $operationId): Operation
    {
        $hint = Operation::findOrFail($operationId); $ownerId = Domain::findOrFail($hint->domain_id)->user_id;
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Contact hold owns its transaction.'); }
        return FreshTransaction::run(static function () use ($hint, $ownerId): Operation {
            User::whereKey($ownerId)->lockForUpdate()->firstOrFail();
            $funding = InvoiceFunding::lock($hint->invoice_id);
            [$domain, $operations] = self::lock($hint, $funding); $op = $operations->firstWhere('id', $hint->id);
            self::paidIdentity($funding, $op, $domain); self::unsent($op);
            if (!in_array($op->action, ['register', 'transfer'], true) || !in_array($op->state, ['waiting', 'queued', 'held'], true)
                || ($op->state === 'held' && !in_array($op->safe_code, ['contact_details_required', 'registry_details_unsupported'], true))
                || $domain->status !== ($op->action === 'register' ? 'registration_pending' : 'transfer_pending')
                || $domain->provider_domain_id !== null || $domain->provider_expires_at !== null) {
                throw new \DomainException('Contact hold unavailable.');
            }
            try {
                // Unsupported frozen registry inputs cannot be repaired by replacing contacts.
                RegistryInputs::validate($op->registrar_key, $domain->tld,
                    $op->payload['registry_schema'] ?? null, $op->payload['registry'] ?? null, $op->action);
                ContactDetails::validate($op->registrar_key, $op->payload['contacts'] ?? null);
                if (($op->payload['setup_required'] ?? null) === false && ($op->payload['registry_supported'] ?? null) === true) { return $op; }
                $code = 'contact_details_required';
            }
            catch (ContactValidation) { $code = 'contact_details_required'; }
            catch (\DomainException) { $code = 'registry_details_unsupported'; }
            if ($op->state !== 'held' || $op->safe_code !== $code) {
                ContactSetup::recoveryWrite(static fn () => Operations::apply($op, OperationEvent::Hold, ['safe_code' => $code]));
                AcquisitionResult::schedule($op, null, null);
            }
            return $op;
        });
    }

    public static function replace(User $actor, int $operationId, string $reason, ?StaffOperationReview $review = null, ?Clock $clock = null): Operation
    { return self::replaceUsing($actor, $operationId, $reason, $review, $clock); }

    /** Inline owner form enters only through the same paid-identity, permission and proven-unsent locks. */
    public static function replaceDetails(User $actor, int $operationId, #[\SensitiveParameter] array $contact, bool $saveAccount = false): Operation
    { return self::replaceUsing($actor, $operationId, 'owner_corrected_order_details', null, null, $contact, $saveAccount); }

    public static function retryAccount(int $operationId, Clock $clock): void
    {
        $op=Operation::findOrFail($operationId);
        if($op->action!=='register'||$op->state!=='held'||$op->safe_code!=='contact_details_required'){return;}
        $owner=User::find($op->domain?->user_id);
        if(!$owner){return;}
        try{self::replaceUsing($owner,$operationId,'Account details completed',clock:$clock,automatic:true);}
        catch(\DomainException){ /* Invalid details or changed financial authority keep the original hold. */ }
    }

    private static function replaceUsing(User $actor, int $operationId, string $reason, ?StaffOperationReview $review = null,
        ?Clock $clock = null, #[\SensitiveParameter] ?array $contact = null, bool $saveAccount = false, bool $automatic = false): Operation
    {
        self::reason($reason);
        $clock ??= app(Clock::class);
        if ($review && ($review->action !== 'release' || $review->operationId !== $operationId || $review->actorId !== (int) $actor->id)) {
            throw new \LogicException('Contact review does not match recovery.');
        }
        $hint = Operation::findOrFail($operationId); $ownerId = Domain::findOrFail($hint->domain_id)->user_id;
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Contact recovery owns its transaction.'); }
        return FreshTransaction::run(static function () use ($actor, $hint, $ownerId, $reason, $review, $clock, $contact, $saveAccount, $automatic): Operation {
            $users = User::whereKey([$actor->id, $ownerId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $currentActor = $users->get($actor->id); $owner = $users->get($ownerId);
            if (!$currentActor || !$owner || ((int) $actor->id !== (int) $ownerId && !$currentActor->hasPermission('admin.domains.manage'))) {
                throw new \DomainException(self::UNAVAILABLE);
            }
            if ($review) { $currentActor->setRelation('role', $currentActor->role()->lockForUpdate()->first()); }
            $funding = InvoiceFunding::lock($hint->invoice_id);
            [$domain, $operations] = self::lock($hint, $funding);
            $locked = ['staff' => $currentActor, 'domain' => $domain, 'operations' => $operations];
            $review?->check($locked);
            $op = $operations->firstWhere('id', $hint->id);
            $facts=$funding->initialFacts($domain)+['operations'=>$operations,'user'=>$owner];
            $now = $clock->now();
            $contacts=self::requireReplacement($op,$facts,$contact===null?ContactDetails::collect($owner):OrderContact::roles($contact),$now);
            $payload=$op->payload??[];
            $payload['contacts'] = $contacts; $payload['setup_required'] = false; $payload['setup_fields'] = []; $payload['registry_supported'] = true;
            // The first worker will validate the corrected details and start its acquisition clock.
            $readmitted = null;
            $correction = static function (\DateTimeImmutable $at) use ($op, $payload, &$readmitted): array {
                $readmitted = $at;
                return ['payload' => $payload, 'safe_code' => $op->action === 'register' ? null : 'transfer_setup_review_required'];
            };
            $previous = $op->safe_code; $count = count(self::readmissions($op, true));
            ContactSetup::recoveryWrite(static fn () => AcquisitionResult::admit($op, AcquisitionAdmission::ContactCorrection,
                null, $clock, $correction))->requireApplied();
            $entry = ['actor_id' => $automatic ? null : (int) $actor->id, ...($automatic ? ['source' => 'account_automatic'] : []),
                'owner_id' => (int) $ownerId, 'reason' => $reason, 'at' => $readmitted->format(DATE_ATOM), 'previous_code' => $previous,
                ...($contact === null ? [] : ['source' => 'order_form', 'saved_account' => $saveAccount])];
            // requireReplacement refused a full history under these locks; the ordinal makes a concurrent copy fail.
            if (!OperationWriter::at($readmitted)->recordContact((int) $op->id, self::READMISSION, $entry, self::READMISSION.':'.($count + 1))) {
                throw new \DomainException(self::LIMIT_REACHED);
            }
            $review?->record($locked);
            if ($contact !== null && $saveAccount) { OrderContact::saveAccount($owner, $contacts['registrant']); }
            return $op;
        });
    }

    /** Pure preflight shared by the read-only offer and the locked contact writer. */
    public static function requireReplacement(Operation $op,array $l,array $ownerContacts,\DateTimeImmutable $now): array
    {
        $domain=$l['domain'];
        if((int)$l['user']->id!==(int)$domain->user_id){throw new \DomainException(self::OWNER_CHANGED);}
        InvoiceFunding::requireInitialFacts($op,$l);
        self::identity($op,$domain,$l['service'],$l['product']);self::unsent($op);
        if (!in_array($op->action, ['register', 'transfer'], true) || $op->state !== 'held' || $op->safe_code !== 'contact_details_required'
            || $domain->status !== ($op->action === 'register' ? 'registration_pending' : 'transfer_pending')
            || $domain->provider_domain_id !== null || $domain->provider_expires_at !== null
            || $l['operations']->contains(static fn ($peer) => $peer->id !== $op->id && $peer->state !== 'rejected')) {
            throw new \DomainException(self::UNAVAILABLE);
        }
        if ($op->action === 'transfer') {
            if (!TransferInputs::contactsEditable($op, $now)) { throw new \DomainException(self::INPUTS_REVIEW); }
        }
        if(count(self::readmissions($op))>=self::READMISSION_LIMIT){throw new \DomainException(self::LIMIT_REACHED);}
        $contacts=ContactDetails::validate($op->registrar_key,$ownerContacts);
        RegistryInputs::validate($op->registrar_key,$domain->tld,$op->payload['registry_schema']??null,$op->payload['registry']??null,$op->action);
        return $contacts;
    }

    /** Contacts are non-billable. A proven-unsent management request can close with an audit, never credit. */
    public static function closeUnsent(User $staff, int $operationId, string $reason): Operation
    {
        self::reason($reason); $hint = Operation::findOrFail($operationId);
        if (DB::transactionLevel() !== 0) { throw new \LogicException('Contact disposition owns its transaction.'); }
        return DB::transaction(static function () use ($staff, $hint, $reason): Operation {
            $actor = User::whereKey($staff->id)->lockForUpdate()->firstOrFail();
            if (!$actor->hasPermission('admin.domains.manage')) { throw new \DomainException('Contact disposition unavailable.'); }
            // Native prefix precedes account/domain/operation locks. No invoice exists for this action.
            [$orders, $services] = HoldingNativeLocks::lockServices([(int) $hint->service_id]);
            $service = $services->firstWhere('id', $hint->service_id) ?? throw new \DomainException('Missing native service.');
            $order = $orders->firstWhere('id', $service->order_id);
            if (!$order || (int) $order->user_id !== (int) $service->user_id) { throw new \DomainException(HoldingNativeIdentity::AUTHORITY_CHANGED); }
            $product = $service->product()->lockForUpdate()->firstOrFail();
            [$domain, $operations] = self::lock($hint); $op = $operations->firstWhere('id', $hint->id);
            self::identity($op, $domain, $service, $product); self::unsent($op);
            if ($op->action !== 'contacts' || $op->state !== 'held' || $op->funding_basis !== 'non_billable_management'
                || $op->invoice_id !== null || $op->invoice_item_id !== null || (int) $op->term !== 1 || $op->moneyRecorded()) { throw new \DomainException('Contact disposition unavailable.'); }
            $at = now()->toImmutable();
            if (!OperationWriter::at($at)->recordContact((int) $op->id, self::DISPOSITION, ['actor_id' => (int) $actor->id, 'reason' => $reason,
                'at' => $at->toIso8601String(), 'outcome' => 'definitely_unsent', 'financial' => 'non_refundable'], self::DISPOSITION)) {
                throw new \DomainException('Contact disposition already recorded.');
            }
            ContactSetup::recoveryWrite(static fn () => Operations::apply($op, OperationEvent::Close, ['safe_code' => 'contacts_closed_unsent',
                'completed_at' => $at]));
            return $op;
        });
    }

    /** Internal refund disposition, after the financial service's locked proof and permission checks: the held request closes with its close authority. */
    public static function financialDisposition(Operation $op, array $authority, \DateTimeImmutable $now): void
    {
        if (DB::transactionLevel() !== 1 || $op->state !== 'held'
            || OperationWriter::at($now)->recordCloseAuthority((int) $op->id, $authority) !== Transition::Applied) {
            throw new \DomainException('Invalid financial disposition.');
        }
        ContactSetup::recoveryWrite(static fn () => Operations::apply($op, OperationEvent::Close, ['safe_code' => 'refund_approved']));
    }

    private static function lock(Operation $hint, ?InvoiceFunding $funding = null): array
    {
        $server = Server::whereKey($hint->server_id)->lockForUpdate()->firstOrFail();
        $account = Account::where('server_id', $server->id)->lockForUpdate()->firstOrFail();
        if ($server->extension !== 'Domains' || $hint->account_fingerprint !== $account->account_fingerprint
            || $hint->registrar_key !== $account->registrar_key) { throw new \DomainException('Contact account changed.'); }
        $domain = Domain::whereKey($hint->domain_id)->lockForUpdate()->firstOrFail();
        $operations = $domain->operations()->orderBy('id')->lockForUpdate()->get();
        foreach ($operations as $op) { $op->setRelation('domain', $domain); }
        $funding?->lockPayments();
        return [$domain, $operations];
    }

    private static function paidIdentity(InvoiceFunding $funding, Operation $op, Domain $domain): void
    {
        $funding->requireInitial($op, $domain);
        // requireInitial proves these exact rows are ALREADY held by the full native prefix.
        // Repeat their current locking reads; an earlier permission read may have opened an old read view.
        $service = Service::whereKey($op->service_id)->lockForUpdate()->firstOrFail();
        self::identity($op, $domain, $service, $service->product()->lockForUpdate()->firstOrFail());
    }

    private static function identity(Operation $op, Domain $domain, Service $service, Product $product): void
    {
        if ($op->authority_generation < 1 || $op->authority_generation !== $domain->authority_generation
            || $op->domain_id !== $domain->id || $op->service_id !== $domain->service_id || (int) $service->id !== (int) $op->service_id
            || (int) $product->id !== (int) $service->product_id || $op->server_id !== $domain->server_id
            || $op->registrar_key !== $domain->registrar_key || $op->account_fingerprint !== $domain->account_fingerprint
            || $domain->reservation_name !== $domain->domain || (int) $service->user_id !== (int) $domain->user_id
            || (int) $product->server_id !== (int) $domain->server_id || !$domain->billing_managed
            || $service->currency_code !== 'USD' || !in_array($service->status, [Service::STATUS_PENDING, Service::STATUS_ACTIVE], true)) {
            throw new \DomainException(self::OWNER_CHANGED);
        }
    }

    /** Read-only form eligibility uses the same evidence check as the locked writer. */
    public static function provenUnsent(Operation $op): bool
    {
        try { self::unsent($op); return true; }
        catch (\DomainException) { return false; }
    }

    private static function unsent(Operation $op): void
    {
        if (AcquisitionAttempt::key($op->action)) {
            if ($op->completed_at !== null || $op->returnDecided()
                || OperationAttempts::purchaseSend($op)->state !== PurchaseSendState::NeverClaimed) {
                throw new \DomainException(self::MAYBE_SENT);
            }
            return;
        }
        if ($op->completed_at !== null || Operations::worker($op) !== null
            || ($op->action === 'renew' && OperationAttempts::sealed((int) $op->id, StepKey::renew()) !== null)
            || $op->provider_order_id !== null || $op->confirmed_expires_at !== null
            || array_key_exists('execution', $op->cost ?? []) || array_key_exists('actual', $op->cost ?? [])
            || array_key_exists('dispatch_attempted_at', $op->policy ?? [])
            || $op->returnDecided()
            || $op->managementAttempt()?->recorded()) {
            throw new \DomainException(self::MAYBE_SENT);
        }
    }

    private static function reason(string $reason): void
    {
        StaffReason::require($reason);
    }
}
